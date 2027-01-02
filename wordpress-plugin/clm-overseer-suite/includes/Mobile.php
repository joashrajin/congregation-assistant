<?php
/**
 * Device-bound mobile enrollment, authentication, and schedule projections.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

use CLM\OverseerSuite\Domain\Announcements;
use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Auxiliary_Pioneer;
use CLM\OverseerSuite\Domain\Away_Self_Service;
use CLM\OverseerSuite\Domain\Branch_Report;
use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Emergency;
use CLM\OverseerSuite\Domain\Emergency_Info_Request;
use CLM\OverseerSuite\Domain\Events;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Field_Service_Meetings;
use CLM\OverseerSuite\Domain\Group_Visits;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Hall_Duties;
use CLM\OverseerSuite\Domain\Maintenance;
use CLM\OverseerSuite\Domain\Meeting_Attendance;
use CLM\OverseerSuite\Domain\Memorial_Attendance;
use CLM\OverseerSuite\Domain\Notice_Proposals;
use CLM\OverseerSuite\Domain\Notifications;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Pioneer_Hours;
use CLM\OverseerSuite\Domain\Privacy_Notice;
use CLM\OverseerSuite\Domain\Public_Talk_Autofill;
use CLM\OverseerSuite\Domain\Public_Talk_Away;
use CLM\OverseerSuite\Domain\Public_Talk_Hospitality;
use CLM\OverseerSuite\Domain\Public_Talk_Import;
use CLM\OverseerSuite\Domain\Public_Talk_Outlines;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Public_Witnessing;
use CLM\OverseerSuite\Domain\Publisher_Records;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Schedule_Period;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Self_Reports;
use CLM\OverseerSuite\Domain\Service_Schedule;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Shepherding_Calls;
use CLM\OverseerSuite\Domain\Special_Assignments;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Support_Roles;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Domain\Tables;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Domain\Territory_Assignment_Record;
use CLM\OverseerSuite\Domain\Territory_Map_Cards;
use CLM\OverseerSuite\Domain\Territory_Servants;
use CLM\OverseerSuite\Domain\Transaction_State_Uncertain;
use CLM\OverseerSuite\Domain\User_Display_Names;
use CLM\OverseerSuite\Domain\User_Links;
use CLM\OverseerSuite\Domain\Watchtower_Conductors;
use CLM\OverseerSuite\Domain\Weekend_Meetings;

defined( 'ABSPATH' ) || exit;

// Native type declarations and the adjacent method summaries document this
// internal protocol service; security failures intentionally share a small set
// of Domain_Error and RuntimeException outcomes.
// phpcs:disable Squiz.Commenting.FunctionComment.MissingParamTag, Squiz.Commenting.FunctionCommentThrowTag.Missing, Squiz.Commenting.FunctionComment.ParamNameNoMatch, Squiz.Commenting.FunctionComment.IncorrectTypeHint

/**
 * Own the deliberately narrow connected-device trust boundary.
 *
 * @phpstan-type PublisherPowers array<string,array{elder:bool,ledGroup:int|null,householdGroup:int|null}>
 * @phpstan-type MobileDeviceStatusContext array{active_groups:list<int>|null,admin_users:array<int,array{valid:bool,session_fingerprints:list<string>,link:array<string,mixed>|null,available_scopes:list<string>}>,admin_targets:array<string,bool>}
 * @phpstan-type MobilePairingBatchContext array{users:array<int,\WP_User>,active_groups:list<int>,user_groups:array<int,list<int>>,links:array<int,array<string,mixed>>,valid_assignments:array<int,array{public_talk_coordinator:bool,territory_servant:bool}>,maker_is_exact_coordinator:bool}
 */
final class Mobile {
	private const SCHEDULE_CONTRACT_VERSION = 2;
	private const MAX_PAIRING_TARGETS       = 200;
	/** First Android version that sends X-CLM-App-Version on signed requests. */
	public const MIN_REPORTED_ANDROID_APP_VERSION = '0.88.0';
	/** First plugin (web app) version that sends X-CLM-App-Version on signed requests. */
	public const MIN_REPORTED_WEB_APP_VERSION = '0.1.319';
	/** First Android version that shows which parts new away dates cover. */
	public const MIN_AWAY_CLASH_ANDROID_APP_VERSION = '0.103.0';
	/** First plugin (web app) version that shows which parts new away dates cover. */
	public const MIN_AWAY_CLASH_WEB_APP_VERSION = '0.1.354';
	private const APP_VERSION_HEADER_PATTERN    = '/^\d{1,4}(\.\d{1,4}){1,3}$/D';
	/**
	 * A one-time code made in WordPress works once, for 24 hours after it is
	 * made, unless it is revoked first (10 minutes before plugin 0.1.220).
	 */
	private const PAIRING_TTL               = 86400;
	private const PAIRING_QR_PAYLOAD_BYTES  = 768;
	private const PAIRING_QR_SVG_BYTES      = 98304;
	private const PAIRING_QR_DATA_URI_BYTES = 131072;
	private const ACCESS_TTL                = 900;
	private const REQUEST_SKEW              = 300;
	private const MAX_RANGE_DAYS            = 120;
	private const ASSIGNMENT_OVERVIEW_LIMIT = 1000;
	private const AUTH_FAILURE_LIMIT        = 60;
	private const PAIR_FAILURE_LIMIT        = 20;
	/** Shown when a web pairing request carries no Sec-Fetch-Site header (Safari before 16.4). */
	public const WEB_BROWSER_TOO_OLD_MESSAGE = 'This browser is too old to connect. On an iPhone or iPad, update to iOS or iPadOS 16.4 or newer in Settings > General > Software Update, then enter the code again. If no update is offered, use another phone, tablet or computer.';
	/**
	 * Short (12-character, 60-bit) web codes one source may still have checked
	 * per failure window once its 20-failure pairing allowance is full. Long
	 * 256-bit codes keep the unbounded check; a short code past both is a 429.
	 * 200 per 15 minutes is 19,200 a day per IPv4 address or IPv6 /64.
	 */
	private const PAIR_SHORT_CODE_OVERFLOW_LIMIT = 200;
	/**
	 * Verified reads (GET and HEAD) one device may make per failure window.
	 * Normal use is mostly cheap reads, so this is above the old combined
	 * ceiling of 120. 480 per 15 minutes is 1,920 an hour.
	 */
	private const AUTHENTICATED_READ_LIMIT = 480;
	/**
	 * Verified writes one device may make per failure window. Stricter than
	 * reads, and stricter than the old combined ceiling, so a stolen device
	 * cannot spend a busy reading session on extra saves. 60 per 15 minutes is
	 * 240 an hour.
	 */
	private const AUTHENTICATED_WRITE_LIMIT = 60;
	/**
	 * Verified token refreshes one device may make per failure window. Kept
	 * apart from writes, so a burst of saves cannot stop the phone renewing its
	 * credentials. A phone refreshes about once per access-token lifetime, so
	 * 20 per 15 minutes (80 an hour) is ample, and still bounds rotations.
	 */
	private const AUTHENTICATED_REFRESH_LIMIT = 20;
	/** What an app from before the notice board accepts: more, or longer, and it refuses the whole list. */
	private const OLDER_APP_MESSAGES      = 10;
	private const OLDER_APP_MESSAGE_CHARS = 500;
	/** Report PDFs one device may prepare per failure window; each is a costly multi-page render. */
	private const REPORT_PDF_LIMIT          = 20;
	private const SLIP_PDF_LIMIT            = 60;
	private const FAILURE_WINDOW            = 900;
	private const FAILURE_LOCK_TIMEOUT      = 3;
	private const SESSION_BINDING_KEY       = 'clm_mobile_binding';
	private const ANDROID_PARTICIPANT_SCOPE = array( 'schedule:read', 'assignments:self' );
	private const WEB_PARTICIPANT_SCOPE     = array( 'session:self', 'assignments:self' );
	private const TERRITORY_CARD_SCOPE      = 'territories:cards:read';
	private const TERRITORY_REQUEST_SCOPE   = 'territories:request';
	private const TERRITORY_COMPLETE_SCOPE  = 'territories:complete';
	private const TERRITORY_MANAGE_SCOPE    = 'territories:manage';
	private const FIELD_SERVICE_READ_SCOPE  = 'field-service:read';
	private const FIELD_SERVICE_WRITE_SCOPE = 'field-service:write';
	private const ATTENDANCE_READ_SCOPE     = 'attendance:read';
	private const ATTENDANCE_WRITE_SCOPE    = 'attendance:write';
	private const PARTICIPANTS_READ_SCOPE   = 'participants:read';
	private const PARTICIPANTS_WRITE_SCOPE  = 'participants:write';
	private const EMERGENCY_READ_SCOPE      = 'emergency:read';
	private const SUPPORT_CANDIDATES_SCOPE  = 'support-roster:candidates';
	private const SUPPORT_SWAP_SCOPE        = 'support-roster:swap';
	/**
	 * The device scope that lets an administrator phone change each kind of
	 * part, and so see and handle its notices from publishers. The capability
	 * each kind needs is Assignment_Notices::KIND_CAPABILITIES.
	 */
	private const NOTICE_KIND_SCOPES = array(
		'midweek'                         => 'schedule:swap',
		'support'                         => self::SUPPORT_SWAP_SCOPE,
		'service'                         => 'service-schedule:swap',
		'public_talk'                     => 'public-talks:swap',
		// Since plugin 0.1.312: the scope that already changes the meetings.
		Assignment_Notices::FIELD_SERVICE => self::FIELD_SERVICE_WRITE_SCOPE,
	);
	/**
	 * The device scope that changes, and so publishes, each schedule that stays
	 * a draft until then. The capability each needs is Schedule_Drafts::CAPABILITIES.
	 */
	private const SCHEDULE_DRAFT_SCOPES = array(
		Schedule_Drafts::MIDWEEK      => 'schedule:swap',
		Schedule_Drafts::SUPPORT      => self::SUPPORT_SWAP_SCOPE,
		Schedule_Drafts::SERVICE      => 'service-schedule:swap',
		Schedule_Drafts::PUBLIC_TALKS => 'public-talks:swap',
	);
	/** What an app from before the drafts reads after a name that waits, when its owner plans a schedule. */
	private const OLDER_APP_DRAFT_SUFFIX = ' (draft)';
	/** What everyone else reads on such an app under the date of a week whose names wait. */
	private const OLDER_APP_WEEK_SUFFIX = ' (names not published yet)';
	/** The administrator phone's list of app connections, GET /devices (since plugin 0.1.188). */
	private const CONNECTIONS_CONTRACT_VERSION = 1;
	/** The administrator phone's Requests screen, GET /assignment-notices (since plugin 0.1.188). */
	private const REQUESTS_CONTRACT_VERSION = 1;
	/**
	 * Exact scope set for a territory-authority Group Overseer device.
	 *
	 * The order is canonical: binding-contract checks compare scope lists
	 * exactly, so issuance and validation must agree on it.
	 */
	private const GROUP_OVERSEER_DEVICE_SCOPES = array(
		'session:self',
		'territories:cards:read',
		'territories:request',
		'territories:complete',
		'field-service:read',
		'field-service:write',
	);
	private const SCHEDULE_CAPABILITIES        = array(
		Capabilities::MANAGE_MEETING_PROGRAM,
		Capabilities::MANAGE_SUPPORT_ROSTER,
		Capabilities::MANAGE_SERVICE_SCHEDULE,
		Capabilities::MANAGE_PUBLIC_TALKS,
	);

	/**
	 * The refresh expiry of every phone and web-app login: it never expires.
	 *
	 * A login lasts until it is disconnected (in WordPress under Mobile App, or
	 * on the device itself) or cut off by a check every request makes again
	 * (the person made inactive, a password change, a lost role or scope, or a
	 * signed reuse of a retired refresh token). It never ends because the device
	 * went unused. The apps still read a refresh expiry, so a login carries the
	 * last time a DATETIME column can hold rather than none. Before schema
	 * 1.0.60 a login ended 30 days after its last renewal.
	 */
	public const LOGIN_NEVER_EXPIRES = '9999-12-31 23:59:59';

	/**
	 * How long a refresh token is remembered after a renewal retires it, so a
	 * signed reuse of it revokes the device. Logins no longer expire, so this
	 * is counted from the retirement; older tokens are refused without
	 * revoking, as a token past its login's expiry was before.
	 */
	private const RETIRED_REFRESH_RETENTION = 30 * DAY_IN_SECONDS;

	/** Disconnected devices read, and at most cleared, per "Clear disconnected devices". */
	private const CLEAR_DISCONNECTED_SCAN_LIMIT = 2000;
	private const CLEAR_DISCONNECTED_BATCH      = 500;

	/**
	 * A connect link works once, for 24 hours after it is made. So does a
	 * one-time code for the iPhone/iPad web app made on the Coordinator's or
	 * Secretary's phone (since plugin 0.1.230), which is stored, counted,
	 * listed and revoked with the links.
	 */
	private const CONNECT_LINK_TTL = 86400;

	/** Waiting (unused, unexpired) links and phone-made web codes one manager may have at once. */
	private const CONNECT_LINK_WAITING_LIMIT = 50;

	private const CONNECT_LINK_LIST_LIMIT = 200;

	/** The hash purpose binding a connect link (or a phone-made web code) to its issuer's account. Never change it: every waiting link would stop working. */
	private const CONNECT_LINK_ISSUER_PURPOSE = 'mobile.connect-link-issuer';

	/**
	 * The hash purpose binding an administrator's link or code made on a phone
	 * (since plugin 0.1.230) to its maker's account and password and to the
	 * phone that made it, so it stops working once that phone is disconnected
	 * (issuer_device_hash()). Never change it: every waiting one would stop
	 * working.
	 */
	private const CONNECT_LINK_DEVICE_ISSUER_PURPOSE = 'mobile.connect-link-issuer-device';

	/** A maker's connected administrator phones read at most, to find the one that made a link. */
	private const MAX_ISSUER_PHONES = 100;

	/**
	 * The congregation roles whose publisher is connected as an administrator
	 * (since plugin 0.1.230). WordPress decides the kind from the person: a
	 * publisher linked (User_Links) to an account holding one of these roles,
	 * that admin_pairing_plan() accepts, gets an administrator code or link;
	 * so does a Group Overseer who coordinates public talks
	 * (administrator_kind_role()). Every other publisher, the old Group
	 * Overseer role included, gets a publisher code or link.
	 */
	private const ADMINISTRATOR_KIND_ROLES = array(
		Capabilities::ROLE_COORDINATOR,
		Capabilities::ROLE_SECRETARY,
		Capabilities::ROLE_SERVICE_OVERSEER,
	);

	/** What a code or link connects as, in people lists, rows and answers (since plugin 0.1.230). */
	private const KIND_PUBLISHER     = 'publisher';
	private const KIND_ADMINISTRATOR = 'administrator';

	/** Why a maker who is not the exact Coordinator may not connect another administrator. */
	private const ANOTHER_ADMINISTRATOR_REASON = "Only the Coordinator can connect another administrator's app.";

	/** Why an administrator web app (iPhone/iPad) may not make an administrator's code or link. */
	private const ADMINISTRATOR_FROM_ANDROID_REASON = "An administrator's code or link is made on an Android administrator phone or on the Mobile App page in WordPress.";

	/** Why only the Coordinator and the Secretary are offered a code or link for an elder's app (see publisher_refusal()). */
	private const ELDER_REASON = "Only the Coordinator or the Secretary can connect an elder's app, because it opens shepherding notes.";

	/** Why a maker without the congregation's emergency records is offered none for a household's contact. */
	private const HOUSEHOLD_CONTACT_REASON = "Only the Coordinator or the Secretary can connect the app of a family's contact, because it opens the family's emergency details.";

	/** Why a maker without a group's field-service reports is offered none for who leads that group. */
	private const GROUP_LEADER_REASON = "Only the Coordinator, the Secretary, the Service Overseer, or the group's overseer can connect this app, because it opens the group's field service reports.";

	/** Account links read at once to decide each listed publisher's kind; a site has one per account at most. */
	private const MAX_ACCOUNT_LINKS = 2000;

	/**
	 * Grant source of a one-time code bound to its maker's account and password
	 * (since plugin 0.1.220). Codes made before have the column default 'code'
	 * and stay bound to the maker's browser session until they expire.
	 */
	private const ACCOUNT_CODE_SOURCE = 'account_code';

	/** The hash purpose binding a one-time code to its maker's account. */
	private const CODE_ISSUER_PURPOSE = 'mobile.code-issuer';

	/** Waiting (unused, unrevoked, unexpired) one-time codes one maker may have at once. */
	private const PAIRING_WAITING_LIMIT = 50;

	private const PAIRING_LIST_LIMIT = 200;

	/**
	 * One-time codes for the iPhone/iPad web app (since plugin 0.1.221) are 12
	 * characters of Crockford base32 (no I, L, O or U): 60 bits, short enough
	 * to type. Android codes and connect links keep 256-bit base64url secrets.
	 */
	private const WEB_CODE_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
	private const WEB_CODE_LENGTH   = 12;

	/** New codes to try when a fresh code's hash is already stored. */
	private const PAIRING_INSERT_ATTEMPTS = 5;

	/** The Android app a connect link opens, and its Play listing for when it is missing. */
	public const ANDROID_PACKAGE   = 'com.congregation_assistant';
	public const ANDROID_STORE_URL = 'https://play.google.com/store/apps/details?id=com.congregation_assistant';

	/**
	 * Authenticated device for the current REST request.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $device = null;

	/**
	 * Hash of the previous refresh token a phone is renewing with, when this
	 * request is a recovery renewal (see authenticate()); null otherwise.
	 *
	 * @var string|null
	 */
	private static ?string $refresh_recovery_hash = null;

	/**
	 * Each REST request's verified device, or the error it got, by request.
	 *
	 * @var \WeakMap<\WP_REST_Request,array<string,mixed>|\WP_Error>|null
	 */
	private static ?\WeakMap $verified_requests = null;

	/**
	 * Raw bytes (a JPEG card or a PDF report) awaiting the REST server's late binary response filter.
	 *
	 * @var string|null
	 */
	private static ?string $binary_response = null;

	/**
	 * Exact REST response authorized to consume the pending bytes once.
	 *
	 * @var \WP_REST_Response|null
	 */
	private static ?\WP_REST_Response $binary_response_owner = null;

	/** Devices hold their own P-256 credentials, so browser logout must not revoke them.
	 *
	 * A browser logout or bulk session destruction no longer revokes paired
	 * phones. Making a pairing code still requires a live, MFA-checked browser
	 * session; the code itself (since plugin 0.1.220) and connect links are
	 * bound to the issuer's account and password, so logout ends neither, while
	 * a code made before 0.1.220 still ends with its maker's session. An
	 * already-paired device stays valid until password change, capability/scope
	 * loss, link change, or explicit revocation under Mobile App. Logging out of
	 * WordPress does not disconnect phones.
	 */
	public static function register(): void {
		add_filter( 'attach_session_information', array( self::class, 'attach_session_binding' ), 10, 2 );
		add_filter( 'rest_pre_serve_request', array( self::class, 'remove_mobile_cors_headers' ), 99, 4 );
		add_action( 'wp_set_password', array( self::class, 'revoke_after_password_change' ), 10, 2 );
	}

	/**
	 * Keep the signed device namespace unavailable to cross-origin scripts.
	 *
	 * WordPress adds permissive REST CORS headers before this late filter. The
	 * participant web app is intentionally same-origin, while native Android
	 * clients do not rely on browser CORS headers.
	 *
	 * @param bool             $served  Whether the response was already served.
	 * @param mixed            $result  REST response value.
	 * @param \WP_REST_Request $request Current REST request.
	 * @param mixed            $server  REST server instance.
	 */
	public static function remove_mobile_cors_headers( bool $served, mixed $result, \WP_REST_Request $request, mixed $server ): bool {
		unset( $server );
		if ( str_starts_with( $request->get_route(), '/clm-mobile/v1/' ) ) {
			foreach (
				array(
					'Access-Control-Allow-Origin',
					'Access-Control-Allow-Credentials',
					'Access-Control-Allow-Methods',
					'Access-Control-Allow-Headers',
					'Access-Control-Expose-Headers',
				) as $header
			) {
				header_remove( $header );
			}
		}
		$bytes                       = self::$binary_response;
		$owner                       = self::$binary_response_owner;
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		if (
			! $served
			&& is_string( $bytes )
			&& 'GET' === $request->get_method()
			&& $result instanceof \WP_REST_Response
			&& $result === $owner
			&& 200 === $result->get_status()
			&& 1 === preg_match( '#^/clm-mobile/v1/(?:territory-cards/[A-Za-z0-9_-]{1,64}/preview|my-territories/[A-Za-z0-9_-]{1,64}/preview|territory-servant/cards/[A-Za-z0-9_-]{1,64}/preview|territory-servant/record|field-service/report|schedule/slip-pdf|public-talks/schedule-pdf|public-talk-away/schedule-pdf|hall-duties/rota-pdf|group-visits/schedule-pdf|field-service-meetings/schedule-pdf|messages/(?:proposals/)?[A-Za-z0-9_-]{1,64}/attachments/[A-Za-z0-9_-]{1,64}|maintenance/assignments/[A-Za-z0-9_-]{1,64}/pdf|maintenance/cards/[A-Za-z0-9_-]{1,64}/pdf|maintenance/yearly-schedule/pdf)$#D', $request->get_route() )
		) {
			echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- authenticated, validated JPEG, PNG, WebP or PDF bytes.
			return true;
		}
		return $served;
	}

	/**
	 * Add an opaque mobile binding while WordPress creates a new session.
	 *
	 * Existing sessions are deliberately never updated: updating one after a
	 * separate read could recreate a session that was concurrently destroyed.
	 *
	 * @param array<string,mixed> $session WordPress session information.
	 * @return array<string,mixed> Session information with an opaque binding.
	 */
	public static function attach_session_binding( array $session, int $user_id ): array {
		unset( $user_id );
		$binding = null;
		try {
			$binding = bin2hex( random_bytes( 32 ) );
		} catch ( \Throwable ) {
			$binding = null;
		}
		if ( is_string( $binding ) ) {
			$session[ self::SESSION_BINDING_KEY ] = $binding;
		}
		return $session;
	}

	/** Revoke mobile access after WordPress changes an administrator password. */
	public static function revoke_after_password_change( string $password, int $user_id ): void {
		unset( $password );
		self::revoke_after_identity_change( $user_id, 'password_change' );
	}

	/**
	 * Create a single-use mobile pairing grant that lasts 24 hours.
	 *
	 * Making a code needs a live, bound WordPress browser session, but the code
	 * is then bound to its maker's account and password, not to that session:
	 * it works once, until it expires or is revoked, while its maker keeps the
	 * same password and the authority that was needed to make it.
	 *
	 * Since plugin 0.1.230 the Mobile App page names only the person and the
	 * device, with mode 'auto', and WordPress decides the kind
	 * (auto_pairing_target()): {mode: 'auto', clientType, participantId} for a
	 * publisher, or {mode: 'auto', clientType, wpUserId} for an administrator
	 * account linked to no listed publisher. The answer then also says the
	 * kind (and an administrator's role). The explicit 'participant' and
	 * 'admin' bodies of older pages still make what they name, and since plugin
	 * 0.1.333 'participant' refuses whom 'auto' refuses (connect_person()).
	 *
	 * @param array<string,mixed> $input Pairing options.
	 * @return array<string,mixed> One-time pairing response.
	 */
	public static function create_pairing( array $input ): array {
		global $wpdb;
		self::require_mobile_admin();
		Security::require_browser_session();
		Input::assert_exact_keys( $input, array( 'mode', 'participantId', 'clientType', 'wpUserId' ), 'pairing' );
		$requested   = Input::enum( $input['mode'] ?? '', array( 'participant', 'admin', 'auto' ), 'mode' );
		$mode        = $requested;
		$client_type = Input::enum( $input['clientType'] ?? 'android', array( 'android', 'web' ), 'clientType' );
		if ( 'participant' === $mode ) {
			self::require_schedule_admin();
		}
		$participant_id = null;
		$wp_user_id     = null;
		$group_id       = null;
		$admin_scopes   = array();
		$target_role    = null;
		$auto_target    = null;
		$created_by     = get_current_user_id();
		// Only a live, bound browser session may make a code, although the code
		// is bound to the maker's account rather than to this session.
		self::current_session_hash( $created_by );
		clean_user_cache( $created_by );
		$creator = get_user_by( 'id', $created_by );
		if ( ! $creator instanceof \WP_User ) {
			throw new Domain_Error( 'Authentication is required.', 401, 'not_authenticated' );
		}
		if ( 'auto' === $mode ) {
			// The person decides the kind, never the page (see auto_pairing_target()).
			$auto_target    = self::auto_pairing_target( $input, $creator );
			$mode           = $auto_target['mode'];
			$participant_id = $auto_target['participantId'];
			$wp_user_id     = $auto_target['wpUserId'];
			$group_id       = $auto_target['groupId'];
			$admin_scopes   = $auto_target['scopes'];
			$target_role    = $auto_target['targetRole'];
		} elseif ( 'participant' === $mode ) {
			if ( array_key_exists( 'wpUserId', $input ) ) {
				throw new Domain_Error( 'wpUserId is valid only for administrator pairing.' );
			}
			$participant = self::connect_participant( $input['participantId'] ?? '' );
			self::refuse_unavailable_person( self::connect_person( $participant['id'], self::linked_account_id( $participant['id'] ), $creator, null ) );
			$participant_id = $participant['id'];
			$group_id       = $participant['groupId'];
		} else {
			if ( array_key_exists( 'participantId', $input ) ) {
				throw new Domain_Error( 'participantId is valid only for participant pairing.' );
			}
			// Administrator web pairings (iPhone/iPad web app) receive the same
			// role-derived scopes as Android. Web exchange additionally requires
			// same-origin requests (see pair()), and every signed request
			// rechecks live capabilities, scopes, and the participant link.
			if ( $created_by < 1 ) {
				throw new Domain_Error( 'Authentication is required.', 401, 'not_authenticated' );
			}
			// The phone belongs to the issuing account unless a Coordinator names
			// another person; either way the plan is computed from the account the
			// phone will act as, never from the issuer.
			$target = get_user_by( 'id', self::pairing_target_user_id( $input, $created_by ) );
			if ( ! $target instanceof \WP_User ) {
				throw new Domain_Error( 'The selected person was not found.', 404, 'not_found' );
			}
			$plan = self::admin_pairing_plan( $target );
			if ( (int) $target->ID !== $created_by && null === $plan['role'] ) {
				// WordPress Administrator recovery is not a congregation responsibility, so
				// nobody can be named for a phone on that basis alone.
				throw new Domain_Error( 'This person has no responsibility that can use the administrator app.', 409, 'pairing_target_unavailable' );
			}
			$wp_user_id     = $plan['userId'];
			$participant_id = $plan['participantId'];
			$group_id       = $plan['groupId'];
			$admin_scopes   = $plan['scopes'];
			$target_role    = $wp_user_id === $created_by ? null : $plan['role'];
		}

		$server = self::pairing_server_url_for_client( $client_type );

		$id          = Input::uuid();
		$new_secret  = static fn(): string => 'web' === $client_type ? self::random_web_code() : self::random_token();
		$secret      = $new_secret();
		$expires_at  = gmdate( 'Y-m-d H:i:s', time() + self::PAIRING_TTL );
		$issuer_hash = self::issuer_account_hash( $creator, $id, self::CODE_ISSUER_PURPOSE );
		$scopes      = 'participant' === $mode
			? ( 'web' === $client_type ? self::WEB_PARTICIPANT_SCOPE : self::ANDROID_PARTICIPANT_SCOPE )
			: $admin_scopes;
		Db::transaction(
			static function () use ( $wpdb, $id, &$secret, $new_secret, $participant_id, $wp_user_id, $mode, $client_type, $scopes, $expires_at, $group_id, $created_by, $issuer_hash, $target_role ): void {
				// Hold the maker's account row, so two requests at once cannot both pass the count.
				$wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d FOR UPDATE', $wpdb->users, $created_by ) );
				// Every waiting code counts, including ones made before plugin
				// 0.1.220; connect links have their own limit.
				$waiting = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM %i WHERE source <> 'link' AND created_by = %d AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at >= %s",
						Tables::name( 'mobile_pairing_grants' ),
						$created_by,
						Input::now()
					)
				);
				if ( (int) $waiting >= self::PAIRING_WAITING_LIMIT ) {
					throw new Domain_Error( 'You have 50 one-time codes waiting to be used. Revoke some on the Mobile App page, or wait for them to expire.', 429, 'rate_limited' );
				}
				// A 60-bit web code can, very rarely, match a stored code's hash.
				// The unique index refuses that insert (InnoDB undoes only the
				// statement, so the transaction and the row lock stay), and a
				// new code is tried; the response carries the code that was stored.
				for ( $attempt = 1; ; ++$attempt ) {
					$inserted = $wpdb->insert(
						Tables::name( 'mobile_pairing_grants' ),
						array(
							'id'                  => $id,
							'token_hash'          => Crypto::token_hash( $secret, 'mobile.pairing' ),
							'participant_id'      => $participant_id,
							'wp_user_id'          => $wp_user_id,
							'issuer_session_hash' => $issuer_hash,
							'mode'                => $mode,
							'client_type'         => $client_type,
							'source'              => self::ACCOUNT_CODE_SOURCE,
							'scopes'              => implode( ' ', $scopes ),
							'expires_at'          => $expires_at,
							'created_by'          => $created_by,
							'created_at'          => Input::now(),
						)
					);
					if ( false !== $inserted || $attempt >= self::PAIRING_INSERT_ATTEMPTS || ! Db::is_duplicate_error( (string) $wpdb->last_error ) ) {
						break;
					}
					$secret = $new_secret();
				}
				Db::assert_write( $inserted );
				Security::require_audit(
					'mobile.pairing.create',
					'mobile_pairing',
					$id,
					$group_id,
					'success',
					array(
						'kind'        => $mode . ':' . $client_type . ( null === $target_role ? '' : ':for_other' ),
						'expires_at'  => $expires_at,
						'count'       => count( $scopes ),
						'target_role' => $target_role,
					)
				);
			}
		);
		// Built after the insert, so it always carries the code that was stored.
		$payload = wp_json_encode(
			array(
				'version'     => 2,
				'server'      => $server,
				'pairingCode' => $secret,
				'mode'        => $mode,
				'clientType'  => $client_type,
			),
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
		if ( ! is_string( $payload ) ) {
			throw new \RuntimeException( 'The mobile pairing payload could not be created.' );
		}
		$qr_data_uri = 'android' === $client_type ? self::pairing_qr_svg_data_uri( $payload ) : null;

		$answer = array(
			'id'                  => $id,
			'mode'                => $mode,
			'clientType'          => $client_type,
			'scopes'              => $scopes,
			'expiresAt'           => $expires_at,
			'pairingCode'         => $secret,
			'pairingPayload'      => $payload,
			'pairingQrSvgDataUri' => $qr_data_uri,
		);
		if ( is_array( $auto_target ) ) {
			// The page shows what WordPress decided; an explicit body's answer is unchanged.
			$answer['kind'] = $auto_target['kind'];
			if ( self::KIND_ADMINISTRATOR === $auto_target['kind'] ) {
				$answer['roleLabel'] = $auto_target['roleLabel'];
			}
		}
		return $answer;
	}

	/**
	 * Decide the code a {mode: 'auto'} request makes (since plugin 0.1.230).
	 *
	 * The request names exactly one person: a publisher (participantId), or an
	 * administrator account (wpUserId) that the Mobile App page lists because it
	 * is linked to no listed publisher. WordPress then decides the kind with the
	 * same rule as connect links (connect_person()):
	 * - a publisher gets a participant code, under the participant rules: a
	 *   schedule administrator who sees the publisher's group, and whom that
	 *   publisher's app would show nothing his own role may not see
	 *   (publisher_refusal());
	 * - an administrator gets an administrator code for that account, with its
	 *   own plan (admin_pairing_plan()): for himself by any maker, for anyone
	 *   else only by the exact Coordinator (403 connect_administrator_forbidden).
	 *   A wpUserId other than the maker's own is refused that way before the
	 *   account is read, so only the Coordinator learns anything about it.
	 *
	 * @param array<string,mixed> $input   The create request.
	 * @param \WP_User            $creator The signed-in maker, freshly read.
	 * @return array{mode:string,participantId:?string,wpUserId:?int,groupId:?int,scopes:list<string>,targetRole:?string,kind:string,roleLabel:?string}
	 * @throws Domain_Error When the person is missing, unusable or not the maker's to connect.
	 */
	private static function auto_pairing_target( array $input, \WP_User $creator ): array {
		$by_participant = array_key_exists( 'participantId', $input );
		if ( array_key_exists( 'wpUserId', $input ) === $by_participant ) {
			throw new Domain_Error( 'Choose one person: a publisher (participantId) or an administrator account (wpUserId).' );
		}
		if ( $by_participant ) {
			$participant = self::connect_participant( $input['participantId'] ?? '' );
			$person      = self::connect_person( $participant['id'], self::linked_account_id( $participant['id'] ), $creator, null );
			if ( self::KIND_ADMINISTRATOR !== $person['kind'] || null === $person['plan'] ) {
				self::require_schedule_admin();
				self::refuse_unavailable_person( $person );
				return array(
					'mode'          => 'participant',
					'participantId' => $participant['id'],
					'wpUserId'      => null,
					'groupId'       => $participant['groupId'],
					'scopes'        => array(),
					'targetRole'    => null,
					'kind'          => self::KIND_PUBLISHER,
					'roleLabel'     => null,
				);
			}
			self::refuse_unavailable_person( $person );
			$plan       = $person['plan'];
			$role_label = $person['roleLabel'];
		} else {
			$account_id = Input::integer( $input['wpUserId'], 1, PHP_INT_MAX, 'wpUserId' );
			// Only the exact Coordinator may name another account, so anyone else
			// is refused before it is read: the answer never says whether it
			// exists, what it holds or whether WordPress would accept it.
			if ( $account_id !== (int) $creator->ID && ! self::is_exact_coordinator( $creator ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed refusal text, serialized as JSON, not rendered as HTML.
				throw new Domain_Error( self::ANOTHER_ADMINISTRATOR_REASON, 403, 'connect_administrator_forbidden' );
			}
			clean_user_cache( $account_id );
			$account = get_user_by( 'id', $account_id );
			if ( ! $account instanceof \WP_User ) {
				throw new Domain_Error( 'The selected person was not found.', 404, 'not_found' );
			}
			$person = self::connect_account( $account, $creator );
			if ( null === $person ) {
				throw new Domain_Error( 'This person has no responsibility that can use the administrator app.', 409, 'pairing_target_unavailable' );
			}
			if ( null === $person['plan'] ) {
				throw $person['error'] ?? new Domain_Error( 'This person has no responsibility that can use the administrator app.', 409, 'pairing_target_unavailable' );
			}
			self::refuse_unavailable_person( $person );
			$plan       = $person['plan'];
			$role_label = $person['roleLabel'];
		}
		return array(
			'mode'          => 'admin',
			'participantId' => $plan['participantId'],
			'wpUserId'      => $plan['userId'],
			'groupId'       => $plan['groupId'],
			'scopes'        => $plan['scopes'],
			'targetRole'    => $plan['userId'] === (int) $creator->ID ? null : $plan['role'],
			'kind'          => self::KIND_ADMINISTRATOR,
			'roleLabel'     => $role_label,
		);
	}

	/**
	 * Resolve whose account an administrator phone will act as.
	 *
	 * Only an exact, congregation-wide Coordinator may name another person. That
	 * is the same authority that can already list and disconnect every
	 * administrator phone, so the grant never exceeds what the issuer controls.
	 *
	 * @param array<string,mixed> $input     Pairing request.
	 * @param int                 $issuer_id Signed-in issuing account.
	 */
	private static function pairing_target_user_id( array $input, int $issuer_id ): int {
		$requested = $input['wpUserId'] ?? null;
		if ( null === $requested ) {
			return $issuer_id;
		}
		$target = Input::integer( $requested, 1, PHP_INT_MAX, 'wpUserId' );
		if ( $target === $issuer_id ) {
			return $issuer_id;
		}
		if ( ! self::current_user_is_operational_access_manager() ) {
			throw new Domain_Error( 'Only a Coordinator can pair a phone for another person.', 403, 'forbidden' );
		}
		return $target;
	}

	/**
	 * Run a read as another account, restoring the signed-in one afterwards.
	 *
	 * @template T
	 * @param int          $user_id  Account whose permissions the callback reads.
	 * @param callable():T $callback Work to run as that account.
	 * @return T
	 */
	private static function as_user( int $user_id, callable $callback ): mixed {
		$previous = get_current_user_id();
		if ( $previous === $user_id ) {
			return $callback();
		}
		clean_user_cache( $user_id );
		wp_set_current_user( $user_id );
		try {
			return $callback();
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/**
	 * Decide exactly what an administrator phone for one account would receive.
	 *
	 * Pairing, connect links and every list of people use the same evaluator
	 * (admin_pairing_plan_from_batch()), so a list can never promise something
	 * creation then refuses or widens. Creation calls this for one account; a
	 * list builds one context for all its accounts
	 * (build_pairing_batch_context()). Either way the account is read again
	 * from the database first.
	 *
	 * @param \WP_User $user Account the phone will act as.
	 * @return array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int}
	 * @throws Domain_Error When the account cannot use the administrator app.
	 */
	private static function admin_pairing_plan( \WP_User $user ): array {
		$user_id = (int) $user->ID;
		$batch   = self::build_pairing_batch_context( array( $user_id ), null );
		if ( ! isset( $batch['users'][ $user_id ] ) ) {
			throw new Domain_Error( 'The selected person was not found.', 404, 'not_found' );
		}
		return self::admin_pairing_plan_from_batch( $user_id, $batch );
	}

	/**
	 * List the people a Coordinator may pair an administrator phone for.
	 *
	 * @return list<array{userId:int,displayName:string,roleLabel:?string,available:bool,reason:?string,linked:bool,scopes:list<string>}>
	 * @throws Domain_Error When the caller may not pair for others or the list is unreasonably long.
	 */
	public static function pairing_targets(): array {
		$maker_id = get_current_user_id();
		if ( $maker_id > 0 ) {
			clean_user_cache( $maker_id );
		}
		$maker         = $maker_id > 0 ? get_user_by( 'id', $maker_id ) : false;
		$active_groups = Access::verified_active_group_ids();
		$maker_groups  = $maker instanceof \WP_User ? Access::verified_user_groups( $maker_id ) : array();
		$maker_context = $maker instanceof \WP_User
			? self::exact_role_access_from_batch( $maker, $active_groups, $maker_groups )
			: null;
		if ( ! is_array( $maker_context ) || Capabilities::ROLE_COORDINATOR !== $maker_context['role'] ) {
			self::require_mobile_admin();
			throw new Domain_Error( 'Only a Coordinator can pair a phone for another person.', 403, 'forbidden' );
		}
		$users = get_users(
			array(
				'blog_id'  => get_current_blog_id(),
				'role__in' => Capabilities::plugin_roles(),
				'exclude'  => array( $maker_id ),
				'orderby'  => 'display_name',
				'order'    => 'ASC',
				'number'   => self::MAX_PAIRING_TARGETS + 1,
			)
		);
		if ( ! is_array( $users ) || count( $users ) > self::MAX_PAIRING_TARGETS ) {
			throw new Domain_Error( 'There are too many accounts to list. Remove unused accounts first.', 409, 'too_many_accounts' );
		}
		$target_ids = array();
		foreach ( $users as $user ) {
			if ( $user instanceof \WP_User ) {
				$target_ids[] = (int) $user->ID;
			}
		}
		// The query above only chooses and orders the accounts; each one is
		// read again for the context, and decided from that fresh read.
		$batch = self::build_pairing_batch_context( $target_ids, $maker, $active_groups, $maker_groups );
		$out   = array();
		foreach ( $target_ids as $user_id ) {
			$user = $batch['users'][ $user_id ] ?? null;
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$entry = array(
				'userId'      => $user_id,
				'displayName' => (string) $user->display_name,
				'roleLabel'   => self::role_label( self::role_slug_for_user( $user ) ),
				'available'   => false,
				'reason'      => null,
				'linked'      => false,
				'scopes'      => array(),
			);
			try {
				$plan               = self::admin_pairing_plan_from_batch( $user_id, $batch );
				$entry['available'] = true;
				$entry['linked']    = null !== $plan['participantId'];
				$entry['scopes']    = $plan['scopes'];
			} catch ( Domain_Error $error ) {
				$entry['reason'] = $error->getMessage();
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * The people the Mobile App page's "Create one-time code" offers (since
	 * plugin 0.1.230), each with the kind WordPress decides for it.
	 *
	 * - people: the active publishers a schedule administrator sees, as the
	 *   connect links list them (connect_people()), and, for an available
	 *   administrator, the scopes its code would carry, so the page can say what
	 *   it can do and check the answer against it.
	 * - accounts: the Coordinator, Secretary and Service Overseer accounts linked
	 *   to no listed publisher, as administrators. The exact Coordinator sees
	 *   every one; anyone else only his own, so no other account is revealed.
	 *   (A Group Overseer who coordinates public talks is always linked, as his
	 *   duty needs, so he is offered as his publisher.)
	 *
	 * @return array{people:list<array<string,mixed>>,accounts:list<array<string,mixed>>}
	 * @throws Domain_Error When the caller may not make codes.
	 */
	public static function pairing_people(): array {
		$maker_id = get_current_user_id();
		if ( $maker_id > 0 ) {
			clean_user_cache( $maker_id );
		}
		$maker         = $maker_id > 0 ? get_user_by( 'id', $maker_id ) : false;
		$active_groups = Access::verified_active_group_ids();
		$maker_groups  = $maker instanceof \WP_User ? Access::verified_user_groups( $maker_id ) : array();
		if ( ! ( $maker instanceof \WP_User && self::user_has_direct_mobile_admin( $maker, $active_groups, $maker_groups ) ) ) {
			self::require_mobile_admin();
		}
		Security::require_browser_session();
		if ( ! $maker instanceof \WP_User ) {
			throw new Domain_Error( 'Authentication is required.', 401, 'not_authenticated' );
		}
		$has_schedule   = self::user_has_direct_schedule_admin( $maker, $active_groups, $maker_groups )
			|| true === self::schedule_admin_permission();
		$visible_groups = $has_schedule && self::user_has_capability( $maker, Capabilities::VIEW_GROUP_MEMBERS )
			? $maker_groups
			: array();
		$directory      = $has_schedule ? self::participant_directory( $visible_groups ) : array();
		$linked         = self::linked_account_ids( array_column( $directory, 'id' ) );
		// An account linked to a listed publisher is offered as that publisher.
		// Only the exact Coordinator is offered other accounts, so only his
		// list reads them; anyone else's list reads only his own account.
		$listed         = array_fill_keys( array_values( $linked ), true );
		$maker_is_coord = self::is_exact_coordinator_from_batch( $maker, $active_groups, $maker_groups );
		$candidate_ids  = $maker_is_coord
			? array_map( static fn ( \WP_User $account ): int => (int) $account->ID, self::administrator_role_accounts() )
			: array( $maker_id );
		// administrator_role_accounts() only chooses and orders the accounts;
		// each one is read again for the context, and decided from that.
		$batch    = self::build_pairing_batch_context(
			array_merge( array_values( $linked ), $candidate_ids ),
			$maker,
			$active_groups,
			$maker_groups
		);
		$people   = self::connect_people( $directory, $maker, null, $linked, true, $batch );
		$accounts = array();
		foreach ( $candidate_ids as $account_id ) {
			$account = $batch['users'][ $account_id ] ?? null;
			if ( isset( $listed[ $account_id ] ) || ! $account instanceof \WP_User ) {
				continue;
			}
			$person = self::connect_account_from_batch( $account_id, $maker, $batch );
			if ( null === $person ) {
				continue;
			}
			$entry = array(
				'userId'      => $account_id,
				'displayName' => (string) $account->display_name,
				'kind'        => self::KIND_ADMINISTRATOR,
				'roleLabel'   => $person['roleLabel'],
				'available'   => $person['available'],
			);
			if ( ! $person['available'] ) {
				$entry['reason'] = $person['reason'];
			} elseif ( null !== $person['plan'] ) {
				$entry['scopes'] = $person['plan']['scopes'];
			}
			$accounts[] = $entry;
		}
		return array(
			'people'   => $people,
			'accounts' => $accounts,
		);
	}

	/**
	 * The Coordinator, Secretary and Service Overseer accounts, by name.
	 *
	 * @return list<\WP_User>
	 * @throws Domain_Error      When there are unreasonably many.
	 * @throws \RuntimeException When the accounts cannot be read safely.
	 */
	private static function administrator_role_accounts(): array {
		global $wpdb;
		$wpdb->last_error = '';
		$users            = get_users(
			array(
				'blog_id'  => get_current_blog_id(),
				'role__in' => self::ADMINISTRATOR_KIND_ROLES,
				'orderby'  => 'display_name',
				'order'    => 'ASC',
				'number'   => self::MAX_PAIRING_TARGETS + 1,
			)
		);
		if ( ! is_array( $users ) || '' !== trim( (string) $wpdb->last_error ) ) {
			throw new \RuntimeException( 'The administrator accounts could not be read safely.' );
		}
		if ( count( $users ) > self::MAX_PAIRING_TARGETS ) {
			throw new Domain_Error( 'There are too many accounts to list. Remove unused accounts first.', 409, 'too_many_accounts' );
		}
		return array_values( array_filter( $users, static fn ( mixed $user ): bool => $user instanceof \WP_User ) );
	}

	/**
	 * The active publisher a code or link is made for, in a group the maker sees.
	 *
	 * @param mixed $participant_id Untrusted publisher ID.
	 * @return array{id:string,groupId:int,name:string}
	 * @throws Domain_Error When the publisher is not active or not the maker's to see.
	 */
	private static function connect_participant( mixed $participant_id ): array {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$row            = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT p.id, p.group_id, p.first_name, p.last_name FROM %i p INNER JOIN %i g ON g.id = p.group_id WHERE p.id = %s AND p.active = 1 AND p.leave_date IS NULL AND g.active = 1 AND g.deleted_at IS NULL',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$participant_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			throw new Domain_Error( 'Active participant not found.', 404, 'not_found' );
		}
		$group_id = (int) $row['group_id'];
		Security::require_group( $group_id, Capabilities::VIEW_GROUP_MEMBERS );
		return array(
			'id'      => $participant_id,
			'groupId' => $group_id,
			'name'    => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
		);
	}

	/**
	 * The account each publisher is linked to (User_Links), for the publishers given.
	 *
	 * A site has at most one link per account, so every link is read at once
	 * and a long list costs one query.
	 *
	 * @param list<string> $participant_ids Publishers to look up.
	 * @return array<string,int> Account ID by publisher ID, for linked publishers only.
	 * @throws \RuntimeException When the links cannot be read safely.
	 */
	private static function linked_account_ids( array $participant_ids ): array {
		global $wpdb;
		if ( array() === $participant_ids ) {
			return array();
		}
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT wp_user_id, participant_id FROM %i WHERE participant_id IS NOT NULL ORDER BY wp_user_id LIMIT %d',
				Tables::name( 'user_links' ),
				self::MAX_ACCOUNT_LINKS + 1
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > self::MAX_ACCOUNT_LINKS ) {
			throw new \RuntimeException( 'The publishers\' account links could not be read safely.' );
		}
		$wanted = array_fill_keys( $participant_ids, true );
		$out    = array();
		foreach ( $rows as $row ) {
			$participant_id = (string) ( $row['participant_id'] ?? '' );
			$account_id     = (int) ( $row['wp_user_id'] ?? 0 );
			if ( '' !== $participant_id && $account_id > 0 && isset( $wanted[ $participant_id ] ) ) {
				$out[ $participant_id ] = $account_id;
			}
		}
		return $out;
	}

	/**
	 * The account one publisher is linked to, or null: one indexed read (a
	 * publisher is linked to one account at most, uniq_participant).
	 *
	 * @throws \RuntimeException When the link cannot be read safely.
	 */
	private static function linked_account_id( string $participant_id ): ?int {
		global $wpdb;
		Db::clear_error();
		$account_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT wp_user_id FROM %i WHERE participant_id = %s LIMIT 1',
				Tables::name( 'user_links' ),
				$participant_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The publisher\'s account link could not be read safely.' );
		}
		$account_id = (int) $account_id;
		return $account_id > 0 ? $account_id : null;
	}

	/**
	 * Decide what a code or link for one publisher is, and whether this maker
	 * may make it (since plugin 0.1.230). WordPress alone decides; clients only
	 * show it.
	 *
	 * - Administrator when the publisher is linked to an account whose
	 *   congregation role is the Coordinator, the Secretary or the Service
	 *   Overseer, or that is a Group Overseer who coordinates public talks
	 *   (administrator_kind_role()), and admin_pairing_plan() accepts that
	 *   account for this same publisher. The code or link then carries that
	 *   account's administrator scopes, plus the publisher's own through the
	 *   link, as a WordPress administrator code does.
	 * - Publisher in every other case, the old Group Overseer role included:
	 *   a group overseer's group reports come through his publisher connection.
	 *
	 * The caller has checked that the maker sees the publisher's group. A
	 * publisher is then available as publisher_refusal() says, an administrator
	 * as administrator_refusal() says.
	 *
	 * @param string                   $participant_id Active publisher the maker sees.
	 * @param int|null                 $account_id     The account linked to it, or null.
	 * @param \WP_User                 $maker          The signed-in maker, freshly read.
	 * @param array<string,mixed>|null $device  The administrator device asking, or null in WordPress.
	 * @return array{kind:string,roleLabel:?string,available:bool,reason:?string,reasonCode:?string,plan:?array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int}}
	 */
	private static function connect_person( string $participant_id, ?int $account_id, \WP_User $maker, ?array $device ): array {
		$batch = self::build_pairing_batch_context( null === $account_id ? array() : array( $account_id ), $maker );
		return self::connect_person_from_batch(
			$participant_id,
			$account_id,
			$maker,
			$device,
			$batch,
			$batch['maker_is_exact_coordinator'] ? array() : self::publisher_powers( $participant_id )
		);
	}

	/**
	 * The decision for a person who is connected as a publisher.
	 *
	 * @param array{code:string,message:string}|null $refusal Why this maker may not (publisher_refusal()), or null when he may.
	 * @return array{kind:string,roleLabel:?string,available:bool,reason:?string,reasonCode:?string,plan:?array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int}}
	 */
	private static function publisher_decision( ?array $refusal ): array {
		return array(
			'kind'       => self::KIND_PUBLISHER,
			'roleLabel'  => null,
			'available'  => null === $refusal,
			'reason'     => null === $refusal ? null : $refusal['message'],
			'reasonCode' => null === $refusal ? null : $refusal['code'],
			'plan'       => null,
		);
	}

	/**
	 * Why this maker may not make a publisher's code or link, or null when he
	 * may (since plugin 0.1.333).
	 *
	 * Whoever holds a code can use it himself, and the app it connects then
	 * opens what that publisher may see, read live on every request, not what
	 * the maker's role allows. So a maker is refused a publisher whose app
	 * opens more than his own role does:
	 * - an elder's opens every shepherding call and its notes, so only the
	 *   Coordinator and the Secretary may, the two who connect the
	 *   congregation's apps (exact_connect_link_role()). The Secretary's own
	 *   role does not open the notes: the congregation decided that he connects
	 *   elders all the same;
	 * - a household contact's opens that household's emergency details, so the
	 *   maker needs the emergency permissions for the household's group;
	 * - a group overseer's or assistant's opens that group's field-service
	 *   reports, so the maker needs the field-service permission for it.
	 * The exact Coordinator may connect everyone, and everyone himself.
	 *
	 * The code is 403 forbidden: apps and pages from before 0.1.333 know it.
	 *
	 * @param string                    $participant_id The publisher.
	 * @param int|null                  $account_id     The account linked to him, or null.
	 * @param \WP_User                  $maker          The signed-in maker, freshly read.
	 * @param MobilePairingBatchContext $batch          The accounts' state (build_pairing_batch_context()).
	 * @param PublisherPowers           $powers publisher_powers() of at least this publisher.
	 * @return array{code:string,message:string}|null
	 */
	private static function publisher_refusal( string $participant_id, ?int $account_id, \WP_User $maker, array $batch, array $powers ): ?array {
		$maker_id = (int) $maker->ID;
		$held     = $powers[ $participant_id ] ?? null;
		if ( null === $held || $batch['maker_is_exact_coordinator'] || $account_id === $maker_id ) {
			return null;
		}
		$groups  = $batch['user_groups'][ $maker_id ] ?? array();
		$may     = static fn ( string $capability, int $group_id ): bool => in_array( $group_id, $groups, true )
			&& self::user_has_capability( $maker, $capability );
		$message = null;
		if ( $held['elder'] && null === Capabilities::exact_connect_link_role( $maker ) ) {
			$message = self::ELDER_REASON;
		} elseif (
			null !== $held['householdGroup']
			&& ! ( $may( Capabilities::VIEW_EMERGENCY, $held['householdGroup'] ) && $may( Capabilities::MANAGE_EMERGENCY, $held['householdGroup'] ) )
		) {
			$message = self::HOUSEHOLD_CONTACT_REASON;
		} elseif ( null !== $held['ledGroup'] && ! $may( Capabilities::MANAGE_FIELD_SERVICE, $held['ledGroup'] ) ) {
			$message = self::GROUP_LEADER_REASON;
		}
		return null === $message
			? null
			: array(
				'code'    => 'forbidden',
				'message' => $message,
			);
	}

	/**
	 * What publishers' own apps open beyond their own details, for
	 * publisher_refusal(): the elder tick (device_elder_participant_id()), the
	 * group he leads (Groups::led_groups()) and the household whose emergency
	 * details he may see and change (Emergency::get_self_emergency_info()).
	 *
	 * One query, for one publisher or for a whole list. Whoever has none of
	 * these is left out. A household in no group is group 0, which no maker has.
	 *
	 * @param string|null $participant_id One publisher, or null for everyone.
	 * @return PublisherPowers By publisher ID.
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function publisher_powers( ?string $participant_id = null ): array {
		global $wpdb;
		$args = array(
			Tables::name( 'participants' ),
			Tables::name( 'groups' ),
			Tables::name( 'emergency_family_members' ),
			Tables::name( 'emergency_families' ),
		);
		$one  = '';
		if ( null !== $participant_id ) {
			$one    = ' AND p.id = %s';
			$args[] = $participant_id;
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $one is a fixed fragment.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain every value.
			$wpdb->prepare(
				"SELECT p.id, p.is_elder, g.id AS led_group_id, f.id AS household_id, f.group_id AS household_group_id
				 FROM %i p
				 LEFT JOIN %i g ON g.id = p.group_id AND (g.primary_participant_id = p.id OR g.assistant_participant_id = p.id)
				 LEFT JOIN %i m ON m.participant_id = p.id AND (m.is_primary_contact = 1 OR m.can_report_for_family = 1)
				 LEFT JOIN %i f ON f.id = m.family_id
				 WHERE (p.is_elder = 1 OR g.id IS NOT NULL OR f.id IS NOT NULL){$one}",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'What the publishers\' apps open could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['id'] ] = array(
				'elder'          => 1 === (int) $row['is_elder'],
				'ledGroup'       => null === $row['led_group_id'] ? null : (int) $row['led_group_id'],
				'householdGroup' => null === $row['household_id'] ? null : (int) $row['household_group_id'],
			);
		}
		return $out;
	}

	/**
	 * Decide what a WordPress code for an administrator account linked to no
	 * listed publisher is (since plugin 0.1.230), as connect_person() does for
	 * a publisher: an administrator with that account's plan, available as
	 * administrator_refusal() says. An account WordPress refuses is listed as
	 * an unavailable administrator, with the refusal's words, as WordPress's
	 * list of people said before (pairing_targets()).
	 *
	 * @param \WP_User $account The account the code would act as.
	 * @param \WP_User $maker   The signed-in maker, freshly read.
	 * @return array{kind:string,roleLabel:?string,available:bool,reason:?string,reasonCode:?string,plan:?array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int},error:?Domain_Error}|null
	 *         Null when the account holds none of the administrator roles.
	 */
	private static function connect_account( \WP_User $account, \WP_User $maker ): ?array {
		$account_id = (int) $account->ID;
		return self::connect_account_from_batch(
			$account_id,
			$maker,
			self::build_pairing_batch_context( array( $account_id ), $maker )
		);
	}

	/**
	 * Refuse a person the maker may not connect, as the decision says.
	 *
	 * @param array{available:bool,reason:?string,reasonCode:?string} $person connect_person()'s decision.
	 * @throws Domain_Error 403 connect_administrator_forbidden for an administrator (403 forbidden from an administrator web app), or 403 forbidden for a publisher (publisher_refusal()).
	 */
	private static function refuse_unavailable_person( array $person ): void {
		if ( true !== $person['available'] ) {
			$message = (string) ( $person['reason'] ?? self::ANOTHER_ADMINISTRATOR_REASON );
			$code    = (string) ( $person['reasonCode'] ?? 'connect_administrator_forbidden' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed refusal text, serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $message, 403, $code );
		}
	}

	/** Whether an account is the exact, congregation-wide Coordinator (see current_user_is_operational_access_manager()). */
	private static function is_exact_coordinator( \WP_User $user ): bool {
		$context = self::exact_role_access_for_user( $user );
		return is_array( $context ) && Capabilities::ROLE_COORDINATOR === $context['role'];
	}

	/**
	 * The people list with each person's kind (since plugin 0.1.230): every
	 * person gets kind and available, an administrator roleLabel, and an
	 * unavailable one reason. Older apps read named keys only.
	 *
	 * @param list<array{id:string,displayName:string,groupLabel:string}> $directory   Active publishers the maker sees.
	 * @param \WP_User                                                    $maker       The signed-in maker, freshly read.
	 * @param array<string,mixed>|null                                    $device      The device asking, or null in WordPress.
	 * @param array<string,int>                                           $linked      Accounts linked to the publishers.
	 * @param bool                                                        $with_scopes Whether an available administrator carries its plan's scopes (WordPress's code list).
	 * @param MobilePairingBatchContext                                   $batch       The linked accounts, read together (build_pairing_batch_context()).
	 * @return list<array<string,mixed>>
	 */
	private static function connect_people( array $directory, \WP_User $maker, ?array $device, array $linked, bool $with_scopes, array $batch ): array {
		$out    = array();
		$powers = array() === $directory || $batch['maker_is_exact_coordinator'] ? array() : self::publisher_powers();
		foreach ( $directory as $person ) {
			$decision = self::connect_person_from_batch( $person['id'], $linked[ $person['id'] ] ?? null, $maker, $device, $batch, $powers );
			$entry    = array(
				'id'          => $person['id'],
				'displayName' => $person['displayName'],
				'groupLabel'  => $person['groupLabel'],
				'kind'        => $decision['kind'],
			);
			if ( self::KIND_ADMINISTRATOR === $decision['kind'] ) {
				$entry['roleLabel'] = $decision['roleLabel'];
			}
			$entry['available'] = $decision['available'];
			if ( ! $decision['available'] ) {
				$entry['reason'] = $decision['reason'];
			} elseif ( $with_scopes && null !== $decision['plan'] ) {
				$entry['scopes'] = $decision['plan']['scopes'];
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Read everything the administrator decisions need for a set of accounts,
	 * in a fixed number of queries however many accounts there are.
	 *
	 * Creation (admin_pairing_plan(), connect_person(), connect_account())
	 * builds this for one account and a list for all of its accounts, and both
	 * then run the same evaluators, so they cannot disagree.
	 *
	 * The result is a plain array that lives only as long as the call that
	 * built it: nothing is kept between calls or requests, it is keyed by
	 * WordPress account ID, and the device asking is never part of it. After a
	 * write, build a new one.
	 *
	 * Every account other than the maker is dropped from WordPress's object
	 * cache and read again, as creation always did, so a list shows the roles
	 * and capabilities the database holds now. That costs one cache purge per
	 * account but no query per account. The maker is the caller's own fresh
	 * read. Group scopes, links and duties are read from the plugin's tables
	 * without any cache.
	 *
	 * @param array<int,int> $account_ids   WordPress accounts to decide for.
	 * @param \WP_User|null  $maker         The signed-in maker, freshly read, or null when no maker is involved.
	 * @param list<int>|null $active_groups Verified active group IDs, when the caller has just read them.
	 * @param list<int>|null $maker_groups  The maker's verified group IDs, when the caller has just read them.
	 * @return MobilePairingBatchContext
	 * @throws \RuntimeException When a read fails.
	 */
	private static function build_pairing_batch_context(
		array $account_ids,
		?\WP_User $maker,
		?array $active_groups = null,
		?array $maker_groups = null
	): array {
		global $wpdb;

		$maker_id = $maker instanceof \WP_User ? (int) $maker->ID : 0;
		$ids      = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $account_ids ),
					static fn ( int $id ): bool => $id > 0
				)
			)
		);
		sort( $ids, SORT_NUMERIC );

		$users = array();
		if ( $maker instanceof \WP_User && $maker_id > 0 ) {
			$users[ $maker_id ] = $maker;
		}
		$other_ids = array_values( array_filter( $ids, static fn ( int $id ): bool => $id !== $maker_id ) );
		foreach ( $other_ids as $id ) {
			clean_user_cache( $id );
		}
		foreach ( array_chunk( $other_ids, 500 ) as $chunk ) {
			$wpdb->last_error = '';
			$loaded           = get_users(
				array(
					'blog_id'     => get_current_blog_id(),
					'include'     => $chunk,
					'number'      => -1,
					'count_total' => false,
				)
			);
			if ( ! is_array( $loaded ) || '' !== trim( (string) $wpdb->last_error ) ) {
				throw new \RuntimeException( 'The accounts could not be read safely.' );
			}
			foreach ( $loaded as $user ) {
				if ( $user instanceof \WP_User && (int) $user->ID > 0 ) {
					$users[ (int) $user->ID ] = $user;
				}
			}
		}

		$active_groups ??= Access::verified_active_group_ids();

		$user_groups = array();
		$group_ids   = $ids;
		if ( $maker_id > 0 ) {
			if ( null !== $maker_groups ) {
				$user_groups[ $maker_id ] = $maker_groups;
			} else {
				$group_ids[] = $maker_id;
			}
		}
		$group_ids = array_values(
			array_unique(
				array_filter( $group_ids, static fn ( int $id ): bool => ! isset( $user_groups[ $id ] ) )
			)
		);
		foreach ( array_chunk( $group_ids, 500 ) as $chunk ) {
			$user_groups += Access::verified_user_groups_for_users( $chunk );
		}

		$links             = array();
		$valid_assignments = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$chunk_links        = User_Links::for_users( $chunk );
			$links             += $chunk_links;
			$valid_assignments += Special_Assignments::valid_assignments_for_users(
				$chunk,
				$active_groups,
				$user_groups,
				$chunk_links
			);
		}

		return array(
			'users'                      => $users,
			'active_groups'              => $active_groups,
			'user_groups'                => $user_groups,
			'links'                      => $links,
			'valid_assignments'          => $valid_assignments,
			'maker_is_exact_coordinator' => $maker instanceof \WP_User
				&& self::is_exact_coordinator_from_batch( $maker, $active_groups, $user_groups[ $maker_id ] ?? array() ),
		);
	}

	/**
	 * Whether the maker's own role or schedule responsibility lets him manage
	 * connected devices, from groups the caller has just read.
	 *
	 * A shortcut for the lists only: true here always means
	 * require_mobile_admin() would pass too. Anything else (a Public Talk
	 * Coordinator or territory servant duty, for example) still goes through
	 * require_mobile_admin().
	 *
	 * @param \WP_User  $user          WordPress account.
	 * @param list<int> $active_groups Verified active group IDs.
	 * @param list<int> $assigned      Verified active group IDs assigned to $user.
	 */
	private static function user_has_direct_mobile_admin( \WP_User $user, array $active_groups, array $assigned ): bool {
		if ( null !== self::exact_role_access_from_batch( $user, $active_groups, $assigned ) ) {
			return true;
		}
		return self::user_has_direct_schedule_admin( $user, $active_groups, $assigned );
	}

	/**
	 * Whether the maker holds a schedule capability of his own in every active
	 * group. True here always means schedule_admin_permission() would pass too.
	 *
	 * @param \WP_User  $user          WordPress account.
	 * @param list<int> $active_groups Verified active group IDs.
	 * @param list<int> $assigned      Verified active group IDs assigned to $user.
	 */
	private static function user_has_direct_schedule_admin( \WP_User $user, array $active_groups, array $assigned ): bool {
		if ( (int) $user->ID <= 0 || array() === $assigned || array() === $active_groups || array() !== array_diff( $active_groups, $assigned ) ) {
			return false;
		}
		foreach ( self::SCHEDULE_CAPABILITIES as $capability ) {
			if ( self::user_has_capability( $user, $capability ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an account is the exact, congregation-wide Coordinator, from groups already read.
	 *
	 * @param \WP_User  $user          WordPress account.
	 * @param list<int> $active_groups Verified active group IDs.
	 * @param list<int> $assigned      Verified active group IDs assigned to $user.
	 */
	private static function is_exact_coordinator_from_batch( \WP_User $user, array $active_groups, array $assigned ): bool {
		$context = self::exact_role_access_from_batch( $user, $active_groups, $assigned );
		return is_array( $context ) && Capabilities::ROLE_COORDINATOR === $context['role'];
	}

	/**
	 * The territory access an account's own fixed role gives, from groups
	 * already read (exact_role_access_for_user() reads them and calls this).
	 *
	 * @param \WP_User  $user          WordPress account.
	 * @param list<int> $active_groups Verified active group IDs.
	 * @param list<int> $assigned      Verified active group IDs assigned to $user.
	 * @return array{role:string,accessMode:string,groupIds:list<int>}|null
	 */
	private static function exact_role_access_from_batch( \WP_User $user, array $active_groups, array $assigned ): ?array {
		$role = Capabilities::exact_mobile_territory_role( $user );
		if ( null === $role ) {
			return null;
		}
		if ( array() === $assigned || array() === $active_groups ) {
			return null;
		}
		if ( Capabilities::ROLE_GROUP_OVERSEER === $role ) {
			return array(
				'role'       => $role,
				'accessMode' => 'allocated',
				'groupIds'   => $assigned,
			);
		}
		if ( $assigned !== $active_groups ) {
			return null;
		}
		return array(
			'role'       => $role,
			'accessMode' => 'all',
			'groupIds'   => $assigned,
		);
	}

	/**
	 * The territory access one account has, as territory_role_access_for_user()
	 * decides it for a signed request, from a context already read.
	 *
	 * @param \WP_User                  $user  WordPress account.
	 * @param MobilePairingBatchContext $batch The accounts' state (build_pairing_batch_context()).
	 * @return array{role:string,accessMode:string,groupIds:list<int>}|null
	 */
	private static function territory_role_access_from_batch( \WP_User $user, array $batch ): ?array {
		$user_id  = (int) $user->ID;
		$assigned = $batch['user_groups'][ $user_id ] ?? array();
		if ( $user_id > 0 && true === ( $batch['valid_assignments'][ $user_id ][ Special_Assignments::TERRITORY_SERVANT ] ?? false ) ) {
			if ( array() === $assigned ) {
				return null;
			}
			return array(
				'role'       => Special_Assignments::TERRITORY_SERVANT,
				'accessMode' => 'all',
				'groupIds'   => $assigned,
			);
		}
		return self::exact_role_access_from_batch( $user, $batch['active_groups'], $assigned );
	}

	/**
	 * Whether one account holds a capability, by the rules of
	 * Access::permission() and Access::user_has(), from a context already read.
	 *
	 * This mirrors those two rule for rule, including both supplementary
	 * duties, although no caller asks about territories today. A rule added
	 * there belongs here too; MobileBackendTest compares the two for every
	 * capability and every kind of account.
	 *
	 * @param \WP_User                                                   $user             WordPress account.
	 * @param string                                                     $capability       Canonical plugin capability.
	 * @param list<int>                                                  $assigned         Verified active group IDs assigned to $user.
	 * @param list<int>                                                  $active_groups    Verified active group IDs.
	 * @param array{public_talk_coordinator:bool,territory_servant:bool} $user_assignments The account's valid supplementary duties.
	 */
	private static function user_has_permission_from_batch(
		\WP_User $user,
		string $capability,
		array $assigned,
		array $active_groups,
		array $user_assignments
	): bool {
		if ( (int) $user->ID <= 0 ) {
			return false;
		}
		$has_cap = self::user_has_capability( $user, $capability );
		if ( ! $has_cap ) {
			if ( Capabilities::MANAGE_PUBLIC_TALKS === $capability ) {
				$has_cap = $user_assignments[ Special_Assignments::TALK_COORDINATOR ];
			} elseif ( Capabilities::MANAGE_TERRITORIES === $capability ) {
				$has_cap = $user_assignments[ Special_Assignments::TERRITORY_SERVANT ];
			}
		}
		if ( ! $has_cap ) {
			return false;
		}
		if ( Capabilities::MANAGE_ACCESS !== $capability && array() === $assigned ) {
			return false;
		}
		if ( Access::is_congregation_wide_capability( $capability ) ) {
			return array() !== $active_groups && array() === array_diff( $active_groups, $assigned );
		}
		return true;
	}

	/**
	 * The scopes an administrator code or link for one account carries.
	 *
	 * Every code and link is made from this, and every list shows it. When the
	 * code is used, admin_scopes() checks it once more as the account itself
	 * and refuses anything this gave that it would not, so the two must hold
	 * the same rules in the same order (MobileBackendTest compares them for
	 * every kind of account).
	 *
	 * @param \WP_User                                                     $user                     WordPress account.
	 * @param bool                                                         $include_self_assignments Whether this account has an active participant link.
	 * @param array{role:string,accessMode:string,groupIds:list<int>}|null $territory_context        The account's territory access.
	 * @param list<int>                                                    $assigned                 Verified active group IDs assigned to $user.
	 * @param list<int>                                                    $active_groups            Verified active group IDs.
	 * @param array{public_talk_coordinator:bool,territory_servant:bool}   $user_assignments         The account's valid supplementary duties.
	 * @return list<string>
	 */
	private static function admin_scopes_from_batch(
		\WP_User $user,
		bool $include_self_assignments,
		?array $territory_context,
		array $assigned,
		array $active_groups,
		array $user_assignments
	): array {
		// Servant group overseers graduate from the territory-only set to a
		// schedule-reading admin set carrying their extra duties.
		$group_overseer = is_array( $territory_context ) && Capabilities::ROLE_GROUP_OVERSEER === $territory_context['role'];
		if (
			$group_overseer
			&& ! $user_assignments[ Special_Assignments::TERRITORY_SERVANT ]
			&& ! $user_assignments[ Special_Assignments::TALK_COORDINATOR ]
		) {
			return self::GROUP_OVERSEER_DEVICE_SCOPES;
		}
		$has    = static fn ( string $capability ): bool => self::user_has_permission_from_batch( $user, $capability, $assigned, $active_groups, $user_assignments );
		$scopes = array( 'schedule:read' );
		if ( $include_self_assignments ) {
			$scopes[] = 'assignments:self';
		}
		if ( $has( Capabilities::MANAGE_MEETING_PROGRAM ) ) {
			$scopes[] = 'schedule:candidates';
			$scopes[] = 'schedule:swap';
		}
		if ( $has( Capabilities::MANAGE_SERVICE_SCHEDULE ) ) {
			$scopes[] = 'service-schedule:candidates';
			$scopes[] = 'service-schedule:swap';
		}
		if ( $has( Capabilities::MANAGE_PUBLIC_TALKS ) ) {
			$scopes[] = 'public-talks:candidates';
			$scopes[] = 'public-talks:swap';
		}
		if ( $has( Capabilities::MANAGE_SUPPORT_ROSTER ) ) {
			$scopes[] = self::SUPPORT_CANDIDATES_SCOPE;
			$scopes[] = self::SUPPORT_SWAP_SCOPE;
		}
		if ( $has( Capabilities::MANAGE_FIELD_SERVICE ) ) {
			$scopes[] = self::FIELD_SERVICE_READ_SCOPE;
			$scopes[] = self::FIELD_SERVICE_WRITE_SCOPE;
			// Attendance follows Congregation Records: field service plus roster management.
			if ( $has( Capabilities::MANAGE_GROUP_MEMBERS ) ) {
				$scopes[] = self::ATTENDANCE_READ_SCOPE;
				$scopes[] = self::ATTENDANCE_WRITE_SCOPE;
			}
		}
		if ( is_array( $territory_context ) ) {
			$scopes[] = self::TERRITORY_CARD_SCOPE;
			$scopes[] = self::TERRITORY_REQUEST_SCOPE;
			$scopes[] = self::TERRITORY_COMPLETE_SCOPE;
			// A Group Overseer here also coordinates public talks: he keeps
			// his groups' cards as before, but never manages territories.
			if ( ! $group_overseer ) {
				$scopes[] = self::TERRITORY_MANAGE_SCOPE;
			}
		}
		if ( $has( Capabilities::VIEW_GROUP_MEMBERS ) ) {
			$scopes[] = self::PARTICIPANTS_READ_SCOPE;
		}
		if ( $has( Capabilities::MANAGE_GROUP_MEMBERS ) ) {
			$scopes[] = self::PARTICIPANTS_WRITE_SCOPE;
		}
		if ( $has( Capabilities::VIEW_EMERGENCY ) ) {
			$scopes[] = self::EMERGENCY_READ_SCOPE;
		}
		return $scopes;
	}

	/**
	 * Decide exactly what an administrator phone for one account would receive
	 * (see admin_pairing_plan()), from a context that holds the account.
	 *
	 * @param int                       $user_id Account the phone will act as.
	 * @param MobilePairingBatchContext $batch   The accounts' state (build_pairing_batch_context()).
	 * @return array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int}
	 * @throws Domain_Error When the account cannot use the administrator app.
	 */
	private static function admin_pairing_plan_from_batch( int $user_id, array $batch ): array {
		$account = $batch['users'][ $user_id ] ?? null;
		if ( ! $account instanceof \WP_User ) {
			throw new Domain_Error( 'The selected person was not found.', 404, 'not_found' );
		}
		$assigned         = $batch['user_groups'][ $user_id ] ?? array();
		$active_groups    = $batch['active_groups'];
		$user_assignments = $batch['valid_assignments'][ $user_id ] ?? array(
			Special_Assignments::TALK_COORDINATOR  => false,
			Special_Assignments::TERRITORY_SERVANT => false,
		);

		// The same test as admin_permission(): a territory role or duty, or any schedule responsibility.
		$territory_context = self::territory_role_access_from_batch( $account, $batch );
		$has_admin_access  = null !== $territory_context;
		if ( ! $has_admin_access ) {
			foreach ( self::SCHEDULE_CAPABILITIES as $capability ) {
				if ( self::user_has_permission_from_batch( $account, $capability, $assigned, $active_groups, $user_assignments ) ) {
					$has_admin_access = true;
					break;
				}
			}
		}
		if ( ! $has_admin_access ) {
			throw new Domain_Error( 'This person has no responsibility that can use the administrator app.', 409, 'pairing_target_unavailable' );
		}

		// As group_overseer_phone_is_territory_only(): such a phone carries no publisher.
		$territory_only = is_array( $territory_context )
			&& Capabilities::ROLE_GROUP_OVERSEER === $territory_context['role']
			&& ! $user_assignments[ Special_Assignments::TERRITORY_SERVANT ]
			&& ! $user_assignments[ Special_Assignments::TALK_COORDINATOR ];
		$link           = $territory_only ? null : ( $batch['links'][ $user_id ] ?? null );
		$participant_id = null;
		$group_id       = null;
		if ( is_array( $link ) ) {
			if ( true !== $link['active'] ) {
				throw new Domain_Error(
					'Unlink or repair the unavailable participant before pairing this administrator phone.',
					409,
					'participant_link_inactive'
				);
			}
			$group_id = (int) $link['groupId'];
			if ( ! in_array( $group_id, $assigned, true ) ) {
				throw new Domain_Error(
					'The linked participant is outside this account’s authorized groups.',
					409,
					'participant_link_scope'
				);
			}
			$participant_id = (string) $link['participantId'];
		}
		return array(
			'userId'        => $user_id,
			'role'          => self::role_slug_for_user( $account ),
			'scopes'        => self::admin_scopes_from_batch(
				$account,
				null !== $participant_id,
				$territory_context,
				$assigned,
				$active_groups,
				$user_assignments
			),
			'participantId' => $participant_id,
			'groupId'       => $group_id,
		);
	}

	/**
	 * The congregation role that makes an account's publisher an administrator,
	 * as the account holds it now, or null:
	 * - the Coordinator, the Secretary or a Service Overseer
	 *   (ADMINISTRATOR_KIND_ROLES);
	 * - a Group Overseer who coordinates public talks (a valid Public Talk
	 *   Coordinator duty, which needs a linked elder or ministerial servant):
	 *   his phone carries the public-talk scopes, which a publisher's
	 *   connection cannot (group_overseer_phone_is_territory_only()). Every
	 *   other Group Overseer is a publisher: his group's reports come through
	 *   his publisher connection.
	 *
	 * @param \WP_User                  $account WordPress account, from the context.
	 * @param MobilePairingBatchContext $batch   The accounts' state (build_pairing_batch_context()).
	 */
	private static function administrator_kind_role( \WP_User $account, array $batch ): ?string {
		$role = self::role_slug_for_user( $account );
		if ( null === $role ) {
			return null;
		}
		if ( in_array( $role, self::ADMINISTRATOR_KIND_ROLES, true ) ) {
			return $role;
		}
		return Capabilities::ROLE_GROUP_OVERSEER === $role
			&& true === ( $batch['valid_assignments'][ (int) $account->ID ][ Special_Assignments::TALK_COORDINATOR ] ?? false )
			? $role
			: null;
	}

	/**
	 * Whether an account holds an administrator role, and the plan for its code.
	 *
	 * @param \WP_User                  $account Account the code or link would act as, from the context.
	 * @param MobilePairingBatchContext $batch   The accounts' state (build_pairing_batch_context()).
	 * @return array{role:string,roleLabel:string,plan:?array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int},error:?Domain_Error}|null
	 *         Null when the account holds none of the administrator roles; a
	 *         null plan, with its error, when admin_pairing_plan_from_batch() refuses it.
	 */
	private static function administrator_account_plan( \WP_User $account, array $batch ): ?array {
		$role = self::administrator_kind_role( $account, $batch );
		if ( null === $role ) {
			return null;
		}
		$plan  = null;
		$error = null;
		try {
			$plan = self::admin_pairing_plan_from_batch( (int) $account->ID, $batch );
		} catch ( Domain_Error $refused ) {
			$error = $refused;
		}
		return array(
			'role'      => $role,
			'roleLabel' => (string) self::role_label( $role ),
			'plan'      => $plan,
			'error'     => $error,
		);
	}

	/**
	 * Why this maker may not make an administrator's code or link, or null when
	 * he may: for himself, or as the exact Coordinator for anyone. From a device
	 * only an Android administrator phone may; the iPhone/iPad administrator
	 * web app's key is not hardware-backed. (It may list and disconnect app
	 * connections: that only ever ends access, and never gives any.)
	 *
	 * @param int                      $account_id                 The administrator's account.
	 * @param \WP_User                 $maker                      The signed-in maker.
	 * @param bool                     $maker_is_exact_coordinator Whether the maker is the exact Coordinator (from the context).
	 * @param array<string,mixed>|null $device                     The device asking, or null in WordPress.
	 * @return array{code:string,message:string}|null
	 */
	private static function administrator_refusal( int $account_id, \WP_User $maker, bool $maker_is_exact_coordinator, ?array $device ): ?array {
		if ( is_array( $device ) && 'android' !== (string) ( $device['platform'] ?? '' ) ) {
			return array(
				'code'    => 'forbidden',
				'message' => self::ADMINISTRATOR_FROM_ANDROID_REASON,
			);
		}
		if ( $account_id === (int) $maker->ID || $maker_is_exact_coordinator ) {
			return null;
		}
		return array(
			'code'    => 'connect_administrator_forbidden',
			'message' => self::ANOTHER_ADMINISTRATOR_REASON,
		);
	}

	/**
	 * Decide what a code or link for one publisher is (see connect_person()),
	 * from a context that holds the linked account.
	 *
	 * @param string                    $participant_id Active publisher the maker sees.
	 * @param int|null                  $account_id     The account linked to it, or null.
	 * @param \WP_User                  $maker          The signed-in maker, freshly read.
	 * @param array<string,mixed>|null  $device         The administrator device asking, or null in WordPress.
	 * @param MobilePairingBatchContext $batch          The accounts' state (build_pairing_batch_context()).
	 * @param PublisherPowers           $powers publisher_powers() of at least this publisher; empty for the exact Coordinator.
	 * @return array{kind:string,roleLabel:?string,available:bool,reason:?string,reasonCode:?string,plan:?array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int}}
	 */
	private static function connect_person_from_batch( string $participant_id, ?int $account_id, \WP_User $maker, ?array $device, array $batch, array $powers ): array {
		$account = null === $account_id || $account_id < 1 ? null : ( $batch['users'][ $account_id ] ?? null );
		if ( ! $account instanceof \WP_User ) {
			return self::publisher_decision( self::publisher_refusal( $participant_id, $account_id, $maker, $batch, $powers ) );
		}
		$administrator = self::administrator_account_plan( $account, $batch );
		if (
			null === $administrator
			|| null === $administrator['plan']
			|| $participant_id !== $administrator['plan']['participantId']
		) {
			return self::publisher_decision( self::publisher_refusal( $participant_id, $account_id, $maker, $batch, $powers ) );
		}
		$refusal = self::administrator_refusal( (int) $account->ID, $maker, $batch['maker_is_exact_coordinator'], $device );
		return array(
			'kind'       => self::KIND_ADMINISTRATOR,
			'roleLabel'  => $administrator['roleLabel'],
			'available'  => null === $refusal,
			'reason'     => null === $refusal ? null : $refusal['message'],
			'reasonCode' => null === $refusal ? null : $refusal['code'],
			'plan'       => $administrator['plan'],
		);
	}

	/**
	 * Decide what a WordPress code for an administrator account is (see
	 * connect_account()), from a context that holds the account.
	 *
	 * @param int                       $account_id The account the code would act as.
	 * @param \WP_User                  $maker      The signed-in maker, freshly read.
	 * @param MobilePairingBatchContext $batch      The accounts' state (build_pairing_batch_context()).
	 * @return array{kind:string,roleLabel:?string,available:bool,reason:?string,reasonCode:?string,plan:?array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int},error:?Domain_Error}|null
	 *         Null when the account is gone or holds none of the administrator roles.
	 */
	private static function connect_account_from_batch( int $account_id, \WP_User $maker, array $batch ): ?array {
		$account       = $batch['users'][ $account_id ] ?? null;
		$administrator = $account instanceof \WP_User ? self::administrator_account_plan( $account, $batch ) : null;
		if ( null === $administrator ) {
			return null;
		}
		if ( null === $administrator['plan'] ) {
			$error = $administrator['error'] ?? new Domain_Error( 'This person has no responsibility that can use the administrator app.', 409, 'pairing_target_unavailable' );
			return array(
				'kind'       => self::KIND_ADMINISTRATOR,
				'roleLabel'  => $administrator['roleLabel'],
				'available'  => false,
				'reason'     => $error->getMessage(),
				'reasonCode' => $error->error_code(),
				'plan'       => null,
				'error'      => $error,
			);
		}
		$refusal = self::administrator_refusal( $account_id, $maker, $batch['maker_is_exact_coordinator'], null );
		return array(
			'kind'       => self::KIND_ADMINISTRATOR,
			'roleLabel'  => $administrator['roleLabel'],
			'available'  => null === $refusal,
			'reason'     => null === $refusal ? null : $refusal['message'],
			'reasonCode' => null === $refusal ? null : $refusal['code'],
			'plan'       => $administrator['plan'],
			'error'      => null,
		);
	}

	/**
	 * Preflight the exact server contract for the selected client.
	 *
	 * Android may connect to a distinct canonical REST origin. The participant
	 * web app is served from WordPress and deliberately permits only its own
	 * HTTPS origin, so reject a split or otherwise unusable configuration before
	 * a one-time grant or its audit record can be created.
	 */
	private static function pairing_server_url_for_client( string $client_type ): string {
		if ( 'web' !== $client_type ) {
			return self::pairing_server_url();
		}
		try {
			Participant_Web_App::app_url();
			return rtrim( Participant_Web_App::rest_root_url(), '/' );
		} catch ( \Throwable $error ) {
			unset( $error );
			throw new Domain_Error(
				'Configure the WordPress Home and Site addresses on one canonical HTTPS origin and enable a non-plain permalink structure before creating a participant web-app connection.',
				409,
				'participant_web_configuration_required'
			);
		}
	}

	/**
	 * Return the exact HTTPS path-style REST root accepted by supported clients.
	 *
	 * Query-style REST URLs produced by plain permalinks cannot be represented
	 * by the strict Android or same-origin web contracts. Reject the site
	 * configuration before a one-time grant is inserted, so the administrator
	 * receives actionable guidance instead of an unusable QR/manual code.
	 */
	private static function pairing_server_url(): string {
		$server = rtrim( rest_url( 'clm-mobile/v1' ), '/' );
		$parts  = wp_parse_url( $server );
		$path   = is_array( $parts ) ? (string) ( $parts['path'] ?? '' ) : '';
		if (
			! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| '' === (string) ( $parts['host'] ?? '' )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| isset( $parts['query'] )
			|| isset( $parts['fragment'] )
			|| rawurldecode( $path ) !== $path
			|| str_contains( '/' . trim( $path, '/' ) . '/', '/./' )
			|| str_contains( '/' . trim( $path, '/' ) . '/', '/../' )
			|| ! str_ends_with( rtrim( $path, '/' ), '/clm-mobile/v1' )
		) {
			throw new Domain_Error(
				'Enable HTTPS and a non-plain WordPress permalink structure before creating an app connection.',
				409,
				'mobile_connection_configuration_required'
			);
		}
		return $server;
	}

	/**
	 * Render a bounded, inert SVG data URI without contacting a QR service.
	 *
	 * Generation is deliberately fail-soft: the exact same pairing payload
	 * remains available through the large manual controls when the optional
	 * image cannot be produced safely.
	 */
	private static function pairing_qr_svg_data_uri( string $payload ): ?string {
		if ( '' === $payload || strlen( $payload ) > self::PAIRING_QR_PAYLOAD_BYTES ) {
			return self::pairing_qr_failure( 'payload_out_of_bounds' );
		}

		try {
			if (
				! class_exists( \SimpleXMLElement::class )
				|| ! class_exists( \Endroid\QrCode\QrCode::class )
				|| ! class_exists( \Endroid\QrCode\Writer\SvgWriter::class )
			) {
				return self::pairing_qr_failure( 'dependency_unavailable' );
			}

			$qr_code  = new \Endroid\QrCode\QrCode(
				data: $payload,
				errorCorrectionLevel: \Endroid\QrCode\ErrorCorrectionLevel::Medium,
				size: 280,
				margin: 20,
				roundBlockSizeMode: \Endroid\QrCode\RoundBlockSizeMode::Margin
			);
			$result   = ( new \Endroid\QrCode\Writer\SvgWriter() )->write(
				$qr_code,
				options: array(
					\Endroid\QrCode\Writer\SvgWriter::WRITER_OPTION_COMPACT => true,
				)
			);
			$data_uri = $result->getDataUri();
		} catch ( \Throwable ) {
			return self::pairing_qr_failure( 'generation_failed' );
		}

		$prefix = 'data:image/svg+xml;base64,';
		if (
			! str_starts_with( $data_uri, $prefix )
			|| strlen( $data_uri ) > self::PAIRING_QR_DATA_URI_BYTES
		) {
			return self::pairing_qr_failure( 'output_out_of_bounds' );
		}
		$encoded = substr( $data_uri, strlen( $prefix ) );
		if ( 1 !== preg_match( '/\A[A-Za-z0-9+\/]+={0,2}\z/', $encoded ) ) {
			return self::pairing_qr_failure( 'output_encoding_invalid' );
		}
		$svg               = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Strictly decoding a bounded image returned by the bundled QR writer.
		$canonical_encoded = is_string( $svg ) ? base64_encode( $svg ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Used only to enforce canonical bounded image encoding.
		if (
			! is_string( $svg )
			|| '' === $svg
			|| strlen( $svg ) > self::PAIRING_QR_SVG_BYTES
			|| ! hash_equals( $canonical_encoded, $encoded )
			|| ! str_starts_with( $svg, '<?xml version="1.0"?>' )
			|| 1 !== substr_count( $svg, '<svg ' )
			|| ! str_contains( $svg, 'width="320px" height="320px" viewBox="0 0 320 320"' )
			|| ! str_contains( $svg, '<rect ' )
			|| ! str_contains( $svg, '<path ' )
			|| ( ! str_ends_with( $svg, '</svg>' ) && ! str_ends_with( $svg, "</svg>\n" ) )
			|| 1 === preg_match( '/(?:<!DOCTYPE|<!ENTITY|<\?xml-stylesheet|<(?:script|style|foreignObject|image|iframe|object|embed|a)\b|\s(?:href|xlink:href|on[a-z]+)\s*=|url\s*\()/i', $svg )
		) {
			return self::pairing_qr_failure( 'output_markup_invalid' );
		}

		return $data_uri;
	}

	/** Record a fixed diagnostic code without ever logging the pairing secret. */
	private static function pairing_qr_failure( string $code ): null {
		try {
			do_action( 'clm_overseer_internal_error', 'mobile_pairing_qr', $code );
		} catch ( \Throwable ) {
			// Pairing must retain its manual fallback even if a listener fails.
			return null;
		}
		return null;
	}

	/**
	 * Return the server address a connect link pairs with.
	 *
	 * Links put only the REST path in the link, so the page and the REST API
	 * must share one HTTPS origin: the website the person sees in the link is
	 * the one the app connects to.
	 *
	 * @throws Domain_Error When the site cannot offer connect links.
	 */
	public static function connect_link_server_url(): string {
		return self::connect_link_urls()['server'];
	}

	/**
	 * Return the connect page, server and REST path for new connect links.
	 *
	 * @return array{page:string,server:string,restPath:string}
	 * @throws Domain_Error When the site cannot offer connect links.
	 */
	private static function connect_link_urls(): array {
		$unavailable = static fn (): Domain_Error => new Domain_Error(
			'Enable HTTPS and a non-plain WordPress permalink structure, with WordPress and its REST API on one address, before creating connect links.',
			409,
			'mobile_connection_configuration_required'
		);
		try {
			$page = Participant_Web_App::connect_url();
		} catch ( \Throwable ) {
			throw $unavailable();
		}
		$server       = self::pairing_server_url();
		$page_parts   = wp_parse_url( $page );
		$server_parts = wp_parse_url( $server );
		$port         = static fn ( array $parts ): int => isset( $parts['port'] ) ? (int) $parts['port'] : 443;
		if (
			! is_array( $page_parts )
			|| ! is_array( $server_parts )
			|| 'https' !== strtolower( (string) ( $page_parts['scheme'] ?? '' ) )
			|| 0 !== strcasecmp( (string) ( $page_parts['host'] ?? '' ), (string) ( $server_parts['host'] ?? '' ) )
			|| $port( $page_parts ) !== $port( $server_parts )
			|| isset( $page_parts['query'] )
			|| isset( $page_parts['fragment'] )
		) {
			throw $unavailable();
		}
		return array(
			'page'     => $page,
			'server'   => $server,
			'restPath' => (string) $server_parts['path'],
		);
	}

	/**
	 * Return the people links can be made for and the links made so far (WordPress).
	 *
	 * @return array{people:list<array<string,mixed>>,links:list<array<string,mixed>>,webCodes:bool}
	 */
	public static function connect_links_overview(): array {
		$maker_id = get_current_user_id();
		if ( $maker_id > 0 ) {
			clean_user_cache( $maker_id );
		}
		$maker         = $maker_id > 0 ? get_user_by( 'id', $maker_id ) : false;
		$active_groups = Access::verified_active_group_ids();
		$maker_groups  = $maker instanceof \WP_User ? Access::verified_user_groups( $maker_id ) : array();
		if ( ! ( $maker instanceof \WP_User && self::user_has_direct_mobile_admin( $maker, $active_groups, $maker_groups ) ) ) {
			self::require_mobile_admin();
		}
		Security::require_browser_session();
		if ( ! $maker instanceof \WP_User || null === Capabilities::exact_connect_link_role( $maker ) ) {
			throw new Domain_Error( 'Only the Coordinator or Secretary can manage connect links.', 403, 'forbidden' );
		}
		return self::connect_links_payload( $maker, null, $active_groups, $maker_groups );
	}

	/**
	 * Create a connect link from WordPress.
	 *
	 * Since plugin 0.1.230 WordPress decides the kind from the person, as for
	 * the phone: a publisher gets a publisher link, an administrator an
	 * administrator link (m=a), and the answer says which, with the same keys
	 * as a new app's (`createdPublisherLink` and `createdAdminLink` in the
	 * connect links fixture).
	 *
	 * The page sends {participantId, clientType: 'android'} since plugin
	 * 0.1.230. A Mobile App page left open across the update still runs the
	 * older page, which sends exactly {participantId} and cannot show an
	 * administrator's link. It is answered as an app before 0.64.0 is: a
	 * publisher gets the old link in its four keys, and an administrator is
	 * refused with 426 administrator_needs_new_app ("reload the page") before
	 * anything is made, so no link is left waiting that nobody was shown.
	 *
	 * An administrator's link is an administrator grant, so, as for "Create
	 * one-time code", only a live, bound browser session may make one.
	 *
	 * @param array<string,mixed> $input Exact {participantId, clientType: 'android'}, or {participantId} from a page before 0.1.230.
	 * @return array<string,string>
	 */
	public static function create_connect_link( array $input ): array {
		self::require_mobile_admin();
		Security::require_browser_session();
		Input::assert_exact_keys( $input, array( 'participantId', 'clientType' ), 'connect link' );
		$new_page = array_key_exists( 'clientType', $input );
		if ( $new_page ) {
			// WordPress makes iPhone/iPad codes under "Create one-time code", never here.
			Input::enum( is_string( $input['clientType'] ) ? $input['clientType'] : '', array( 'android' ), 'clientType' );
		}
		$creator = self::connect_link_manager();
		self::current_session_hash( $creator->ID );
		return self::issue_connect_link( $creator, $input['participantId'] ?? '', 'wp_admin', 'android', $new_page, null );
	}

	/** Revoke a connect link from WordPress. */
	public static function revoke_connect_link( string $id ): void {
		self::require_mobile_admin();
		Security::require_browser_session();
		self::withdraw_connect_link( self::connect_link_manager(), $id, 'wp_admin' );
	}

	/**
	 * Return the connect-link screen for the Coordinator's or Secretary's phone.
	 *
	 * @return array{people:list<array<string,mixed>>,links:list<array<string,mixed>>,webCodes:bool}
	 */
	public static function device_connect_links(): array {
		return self::connect_links_payload( self::device_connect_link_manager(), self::require_device() );
	}

	/**
	 * Create a connect link, or a one-time code for the iPhone/iPad web app,
	 * from the Coordinator's or Secretary's phone.
	 *
	 * The body is exactly {participantId} or {participantId, clientType}.
	 * clientType 'android' makes a connect link and 'web' (since plugin
	 * 0.1.230) a web code. WordPress's own Mobile App page makes web codes
	 * under "Create one-time code" instead.
	 *
	 * Since plugin 0.1.230 WordPress decides the kind from the person
	 * (connect_person()), and a new app sends clientType on every create:
	 * - a publisher gets a publisher link or code, answered with the kind
	 *   (`createdPublisherLink`, `createdWeb`);
	 * - an administrator an administrator link (m=a) or code, answered with the
	 *   kind and the role (`createdAdminLink`, `createdAdminWeb`), made under
	 *   the access lock after the phone and the maker are read again.
	 * Without clientType (an app before 0.64.0) a publisher gets the old link in
	 * its four keys, and an administrator is refused with 426
	 * administrator_needs_new_app: that app cannot pair in administrator mode
	 * from a link. Nothing is made for a refused request.
	 *
	 * @param array<string,mixed> $input Exact {participantId} or {participantId, clientType}.
	 * @return array<string,string>
	 */
	public static function device_create_connect_link( array $input ): array {
		$user = self::device_connect_link_manager();
		Input::assert_exact_keys( $input, array( 'participantId', 'clientType' ), 'connect link' );
		$new_app     = array_key_exists( 'clientType', $input );
		$client_type = $new_app
			? Input::enum( is_string( $input['clientType'] ) ? $input['clientType'] : '', array( 'android', 'web' ), 'clientType' )
			: 'android';
		return self::issue_connect_link( $user, $input['participantId'] ?? '', 'app', $client_type, $new_app, self::require_device() );
	}

	/**
	 * Revoke a connect link or a phone-made web code from the Coordinator's or Secretary's phone.
	 *
	 * @return array{people:list<array<string,mixed>>,links:list<array<string,mixed>>,webCodes:bool}
	 */
	public static function device_revoke_connect_link( string $id ): array {
		$user = self::device_connect_link_manager();
		self::withdraw_connect_link( $user, $id, 'app' );
		return self::connect_links_payload( $user, self::require_device() );
	}

	/**
	 * The signed-in account, when it may make and revoke connect links.
	 *
	 * @throws Domain_Error When the account is not an exact Coordinator or Secretary.
	 */
	private static function connect_link_manager(): \WP_User {
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			clean_user_cache( $user_id );
		}
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( ! $user instanceof \WP_User || null === Capabilities::exact_connect_link_role( $user ) ) {
			throw new Domain_Error( 'Only the Coordinator or Secretary can manage connect links.', 403, 'forbidden' );
		}
		return $user;
	}

	/**
	 * The account behind a signed administrator phone, when it may manage connect links.
	 *
	 * @throws Domain_Error For participant phones and every other role.
	 */
	private static function device_connect_link_manager(): \WP_User {
		self::require_device();
		if ( ! self::mobile_device_is_admin() ) {
			throw new Domain_Error( 'Only the Coordinator or Secretary can manage connect links.', 403, 'forbidden' );
		}
		return self::connect_link_manager();
	}

	/**
	 * People a link may be made for, every link and phone-made web code the
	 * manager may see, and whether the site can serve the web app's codes.
	 *
	 * Clients read a missing webCodes (a plugin before 0.1.230) as false.
	 *
	 * Since plugin 0.1.230 each person carries the kind WordPress decides
	 * (connect_people()) and whether this maker may connect him; each row
	 * carries its kind. Older apps read named keys only.
	 *
	 * @param \WP_User                 $maker         The exact Coordinator or Secretary asking.
	 * @param array<string,mixed>|null $device        The administrator device asking, or null in WordPress.
	 * @param list<int>|null           $active_groups Preloaded active group IDs, when already read.
	 * @param list<int>|null           $maker_groups  Preloaded maker group IDs, when already read.
	 * @return array{people:list<array<string,mixed>>,links:list<array<string,mixed>>,webCodes:bool}
	 */
	private static function connect_links_payload( \WP_User $maker, ?array $device, ?array $active_groups = null, ?array $maker_groups = null ): array {
		$maker_id        = (int) $maker->ID;
		$active_groups ??= Access::verified_active_group_ids();
		$maker_groups  ??= Access::verified_user_groups( $maker_id );
		$groups          = self::user_has_capability( $maker, Capabilities::VIEW_GROUP_MEMBERS ) ? $maker_groups : array();
		$directory       = self::participant_directory( $groups );
		$linked          = self::linked_account_ids( array_column( $directory, 'id' ) );
		$batch           = self::build_pairing_batch_context( array_values( $linked ), $maker, $active_groups, $maker_groups );
		return array(
			'people'   => self::connect_people( $directory, $maker, $device, $linked, false, $batch ),
			'links'    => self::connect_link_rows( $groups, $batch ),
			'webCodes' => self::web_codes_available(),
		);
	}

	/**
	 * Whether a one-time code for the iPhone/iPad web app could be made now.
	 *
	 * The same check a web code passes before it is stored (see
	 * pairing_server_url_for_client()). It never throws: an unusable site
	 * answers false, and the list still loads.
	 */
	private static function web_codes_available(): bool {
		try {
			self::pairing_server_url_for_client( 'web' );
			return true;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Issue one person's single-use, 24-hour connect link, or a one-time code
	 * for the iPhone/iPad web app.
	 *
	 * Either is an ordinary pairing grant with source 'link', made by the same
	 * people under the same rules: the same 50-waiting limit, the same issuer
	 * binding (CONNECT_LINK_ISSUER_PURPOSE) and the same 24 hours. Using it ends
	 * in exactly the pairing a one-time code gives: the device makes its own
	 * key, and the grant stops working once used.
	 *
	 * - 'android': a link to the connect page that carries a 256-bit code
	 *   after "#". An app before 0.64.0 checks the answer's four keys exactly.
	 * - 'web' (since plugin 0.1.230): a 12-character code for the web app and
	 *   the web app's address. The Android app cannot use it. The web app can
	 *   also use a publisher's link, but never an administrator's (see
	 *   is_cross_platform_connect_link_grant()).
	 *
	 * Since plugin 0.1.230 the person decides the kind (connect_person()): a
	 * publisher gets a participant grant, an administrator an administrator
	 * grant with his own plan's scopes (issue_administrator_connect_link()). A
	 * person the maker may not connect is refused with 403, and an administrator
	 * asked for by an app before 0.64.0 or a page before 0.1.230 ($new_client
	 * false) with 426 administrator_needs_new_app; nothing is stored or
	 * audited then. From a
	 * device, an administrator's grant is made under the access lock, after
	 * the device, the maker and the person are read again ($rechecked), and is
	 * bound to that device too: it stops working once the device is
	 * disconnected (issuer_device_hash()). A grant made on a device is audited
	 * with the device's ID.
	 *
	 * @param \WP_User                 $creator        The exact Coordinator or Secretary making it.
	 * @param mixed                    $participant_id The publisher it connects as.
	 * @param string                   $source         Where it was made, for the audit: 'wp_admin' or 'app'.
	 * @param string                   $client_type    'android' or 'web'.
	 * @param bool                     $new_client     Whether the client reads the kind (a page or an app that sent clientType).
	 * @param array<string,mixed>|null $device         The administrator device asking, or null in WordPress.
	 * @param bool                     $rechecked      Whether this runs under the access lock after a fresh read.
	 * @return array<string,string> The link or the code, shown once.
	 */
	private static function issue_connect_link( \WP_User $creator, mixed $participant_id, string $source, string $client_type, bool $new_client, ?array $device, bool $rechecked = false ): array {
		$participant = self::connect_participant( $participant_id );
		$person      = self::connect_person( $participant['id'], self::linked_account_id( $participant['id'] ), $creator, $device );
		$device_id   = is_array( $device ) ? (string) ( $device['id'] ?? '' ) : null;
		if ( self::KIND_ADMINISTRATOR !== $person['kind'] || null === $person['plan'] ) {
			self::refuse_unavailable_person( $person );
			return self::issue_publisher_connect_link( $creator, $participant, $source, $client_type, $new_client, $device_id );
		}
		self::refuse_unavailable_person( $person );
		if ( ! $new_client ) {
			$name    = '' === $participant['name'] ? 'this person' : $participant['name'];
			$message = 'wp_admin' === $source
				? sprintf( "WordPress was updated since this page loaded. Reload the page, then create %s's link again.", $name )
				: sprintf( "Update the app, or make %s's code on the Mobile App page in WordPress.", $name );
			// 426, not 409: apps before 0.64.0 show any 426 as "update the app" but an unknown 409 as "The schedule changed".
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( $message, 426, 'administrator_needs_new_app' );
		}
		if ( is_array( $device ) && ! $rechecked ) {
			// An administrator's grant needs no browser session, so the phone's
			// own authority stands in for one: read the phone, its account's
			// role and the person's plan again under the lock a role or duty
			// change takes, as WordPress does for its codes.
			$fresh_participant_id = $participant['id'];
			return Access::with_provisioning_lock(
				static function () use ( $fresh_participant_id, $source, $client_type ): array {
					self::require_device_still_connected();
					return self::issue_connect_link( self::device_connect_link_manager(), $fresh_participant_id, $source, $client_type, true, self::require_device(), true );
				}
			);
		}
		return self::issue_administrator_connect_link( $creator, $participant, $person, $source, $client_type, $device_id );
	}

	/**
	 * Store a publisher's link or web code and shape its answer.
	 *
	 * @param \WP_User                                 $creator     The maker.
	 * @param array{id:string,groupId:int,name:string} $participant The publisher.
	 * @param string                                   $source      'wp_admin' or 'app'.
	 * @param string                                   $client_type 'android' or 'web'.
	 * @param bool                                     $new_client  Whether the answer carries clientType and kind.
	 * @param string|null                              $device_id   The administrator device making it, or null in WordPress.
	 * @return array<string,string>
	 */
	private static function issue_publisher_connect_link( \WP_User $creator, array $participant, string $source, string $client_type, bool $new_client, ?string $device_id ): array {
		// The site is checked before anything is stored or audited.
		if ( 'web' === $client_type ) {
			$app_url = self::web_code_app_url();
			$grant   = self::store_connect_link_grant( $creator, $participant['id'], $participant['groupId'], $source, 'web', null, $device_id );
			return array(
				'id'              => $grant['id'],
				'clientType'      => 'web',
				'kind'            => self::KIND_PUBLISHER,
				'code'            => $grant['secret'],
				'appUrl'          => $app_url,
				'expiresAt'       => $grant['expiresAt'],
				'participantName' => $participant['name'],
			);
		}
		$urls   = self::connect_link_urls();
		$grant  = self::store_connect_link_grant( $creator, $participant['id'], $participant['groupId'], $source, 'android', null, $device_id );
		$answer = array(
			'id'              => $grant['id'],
			'url'             => $urls['page'] . '#c=' . $grant['secret'] . '&r=' . rawurlencode( $urls['restPath'] ),
			'expiresAt'       => $grant['expiresAt'],
			'participantName' => $participant['name'],
		);
		if ( $new_client ) {
			$answer['clientType'] = 'android';
			$answer['kind']       = self::KIND_PUBLISHER;
		}
		return $answer;
	}

	/**
	 * Store an administrator's link or web code and shape its answer (since plugin 0.1.230).
	 *
	 * The grant is an administrator grant, as a WordPress administrator code
	 * is: mode 'admin', the account the device will act as (wp_user_id), its
	 * linked publisher and exactly its plan's scopes, computed from that
	 * account and never from the maker. It is stored, counted, listed and
	 * revoked as a connect link (source 'link'). The link's fragment adds m=a,
	 * so the connect page asks the Android app to pair in administrator mode.
	 * Made on a phone, it is bound to that phone as well (issuer_device_hash()).
	 *
	 * @param \WP_User                                                                                                             $creator     The maker, allowed to connect this administrator.
	 * @param array{id:string,groupId:int,name:string}                                                                             $participant The administrator's linked publisher.
	 * @param array{roleLabel:?string,plan:?array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int}} $person connect_person()'s decision.
	 * @param string                                                                                                               $source      'wp_admin' or 'app'.
	 * @param string                                                                                                               $client_type 'android' or 'web'.
	 * @param string|null                                                                                                          $device_id   The administrator phone making it, or null in WordPress.
	 * @return array<string,string>
	 */
	private static function issue_administrator_connect_link( \WP_User $creator, array $participant, array $person, string $source, string $client_type, ?string $device_id ): array {
		$plan = $person['plan'];
		if ( null === $plan || $participant['id'] !== $plan['participantId'] ) {
			throw new \LogicException( 'An administrator link needs the plan for its own publisher.' );
		}
		$role_label = (string) $person['roleLabel'];
		if ( 'web' === $client_type ) {
			$app_url = self::web_code_app_url();
			$grant   = self::store_connect_link_grant( $creator, $participant['id'], $participant['groupId'], $source, 'web', $plan, $device_id );
			return array(
				'id'              => $grant['id'],
				'clientType'      => 'web',
				'kind'            => self::KIND_ADMINISTRATOR,
				'roleLabel'       => $role_label,
				'code'            => $grant['secret'],
				'appUrl'          => $app_url,
				'expiresAt'       => $grant['expiresAt'],
				'participantName' => $participant['name'],
			);
		}
		$urls  = self::connect_link_urls();
		$grant = self::store_connect_link_grant( $creator, $participant['id'], $participant['groupId'], $source, 'android', $plan, $device_id );
		return array(
			'id'              => $grant['id'],
			'url'             => $urls['page'] . '#c=' . $grant['secret'] . '&r=' . rawurlencode( $urls['restPath'] ) . '&m=a',
			'expiresAt'       => $grant['expiresAt'],
			'participantName' => $participant['name'],
			'clientType'      => 'android',
			'kind'            => self::KIND_ADMINISTRATOR,
			'roleLabel'       => $role_label,
		);
	}

	/**
	 * The web app's address, where a web code is entered.
	 *
	 * @throws Domain_Error 409 participant_web_configuration_required when the
	 *                      site cannot serve the web app, as for a web code
	 *                      made in WordPress.
	 */
	private static function web_code_app_url(): string {
		self::pairing_server_url_for_client( 'web' );
		return Participant_Web_App::app_url();
	}

	/**
	 * Store and audit one waiting link or web code, under the manager's 50-waiting limit.
	 *
	 * With an administrator's plan (since plugin 0.1.230) the grant is an
	 * administrator grant for the plan's account and scopes, audited as
	 * WordPress audits its administrator codes: kind `admin:<client>` with
	 * `:for_other` when the account is not the maker's, the scope count and
	 * the account's role when it is someone else's.
	 *
	 * Made on a phone, the audit names the phone (deviceId), and an
	 * administrator's grant is bound to that phone as well as to the maker's
	 * account and password (issuer_device_hash()), so a lost phone's
	 * administrator links and codes end when it is disconnected. Every other
	 * grant keeps the account binding (issuer_account_hash()).
	 *
	 * @param \WP_User                                                                                   $creator        The manager making it.
	 * @param string                                                                                     $participant_id The publisher it connects as.
	 * @param int                                                                                        $group_id       The publisher's group.
	 * @param string                                                                                     $source         'wp_admin' or 'app'.
	 * @param string                                                                                     $client_type    'android' or 'web'.
	 * @param array{userId:int,role:?string,scopes:list<string>,participantId:?string,groupId:?int}|null $admin_plan The administrator's plan, or null for a publisher.
	 * @param string|null                                                                                $device_id  The administrator device making it, or null in WordPress.
	 * @return array{id:string,secret:string,expiresAt:string} The stored grant and its code.
	 * @throws \LogicException When a device is named without its ID.
	 */
	private static function store_connect_link_grant( \WP_User $creator, string $participant_id, int $group_id, string $source, string $client_type, ?array $admin_plan = null, ?string $device_id = null ): array {
		global $wpdb;
		if ( '' === $device_id ) {
			throw new \LogicException( 'A link made on a device needs that device\'s ID.' );
		}
		$web         = 'web' === $client_type;
		$id          = Input::uuid();
		$new_secret  = static fn (): string => $web ? self::random_web_code() : self::random_token();
		$secret      = $new_secret();
		$created_by  = (int) $creator->ID;
		$expires_at  = gmdate( 'Y-m-d H:i:s', time() + self::CONNECT_LINK_TTL );
		$issuer_hash = null !== $admin_plan && null !== $device_id
			? self::issuer_device_hash( $creator, $id, $device_id )
			: self::issuer_account_hash( $creator, $id, self::CONNECT_LINK_ISSUER_PURPOSE );
		if ( null === $admin_plan ) {
			$mode       = 'participant';
			$wp_user_id = null;
			$scopes     = $web ? self::WEB_PARTICIPANT_SCOPE : self::ANDROID_PARTICIPANT_SCOPE;
			$audit      = array(
				'kind'       => 'participant:' . $client_type . ':link',
				'source'     => $source,
				'expires_at' => $expires_at,
			);
		} else {
			$mode        = 'admin';
			$wp_user_id  = $admin_plan['userId'];
			$scopes      = $admin_plan['scopes'];
			$target_role = $wp_user_id === $created_by ? null : $admin_plan['role'];
			$audit       = array(
				'kind'        => 'admin:' . $client_type . ( null === $target_role ? '' : ':for_other' ),
				'source'      => $source,
				'expires_at'  => $expires_at,
				'count'       => count( $scopes ),
				'target_role' => $target_role,
			);
		}
		if ( null !== $device_id ) {
			// Which phone made it, so a lost phone's links and codes can be found.
			$audit['deviceId'] = $device_id;
		}
		Db::transaction(
			static function () use ( $wpdb, $id, &$secret, $new_secret, $participant_id, $group_id, $created_by, $expires_at, $issuer_hash, $client_type, $scopes, $mode, $wp_user_id, $audit ): void {
				// Hold the manager's account row, so two requests at once cannot both pass the count.
				$wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID = %d FOR UPDATE', $wpdb->users, $created_by ) );
				// Links and phone-made web codes count together; WordPress's
				// own one-time codes have their own limit (create_pairing()).
				$waiting = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM %i WHERE source = 'link' AND created_by = %d AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at >= %s",
						Tables::name( 'mobile_pairing_grants' ),
						$created_by,
						Input::now()
					)
				);
				if ( (int) $waiting >= self::CONNECT_LINK_WAITING_LIMIT ) {
					throw new Domain_Error( 'You have 50 links and codes waiting to be used. Revoke some, or wait for them to expire.', 429, 'rate_limited' );
				}
				// A 60-bit web code can, very rarely, match a stored code's hash.
				// The unique index refuses that insert and a new code is tried, as
				// create_pairing() does; the answer carries the code that was stored.
				for ( $attempt = 1; ; ++$attempt ) {
					$inserted = $wpdb->insert(
						Tables::name( 'mobile_pairing_grants' ),
						array(
							'id'                  => $id,
							'token_hash'          => Crypto::token_hash( $secret, 'mobile.pairing' ),
							'participant_id'      => $participant_id,
							'wp_user_id'          => $wp_user_id,
							'issuer_session_hash' => $issuer_hash,
							'mode'                => $mode,
							'client_type'         => $client_type,
							'source'              => 'link',
							'scopes'              => implode( ' ', $scopes ),
							'expires_at'          => $expires_at,
							'created_by'          => $created_by,
							'created_at'          => Input::now(),
						)
					);
					if ( false !== $inserted || $attempt >= self::PAIRING_INSERT_ATTEMPTS || ! Db::is_duplicate_error( (string) $wpdb->last_error ) ) {
						break;
					}
					$secret = $new_secret();
				}
				Db::assert_write( $inserted );
				Security::require_audit( 'mobile.connect_link.create', 'mobile_pairing', $id, $group_id, 'success', $audit );
			}
		);
		return array(
			'id'        => $id,
			'secret'    => $secret,
			'expiresAt' => $expires_at,
		);
	}

	/**
	 * Revoke one unused connect link, or phone-made web code, the manager may see.
	 *
	 * Every kind is revoked the same way (since plugin 0.1.230 a link or code
	 * may be an administrator's): revoking only ever stops a waiting grant.
	 */
	private static function withdraw_connect_link( \WP_User $user, string $id, string $source ): void {
		global $wpdb;
		$id      = Input::id( $id );
		$user_id = (int) $user->ID;
		Db::transaction(
			static function () use ( $wpdb, $id, $user_id, $source ): void {
				$row      = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT g.id, g.source, g.mode, g.client_type, g.wp_user_id, g.created_by, g.consumed_at, g.revoked_at, p.group_id FROM %i g LEFT JOIN %i p ON p.id = g.participant_id WHERE g.id = %s FOR UPDATE',
						Tables::name( 'mobile_pairing_grants' ),
						Tables::name( 'participants' ),
						$id
					),
					ARRAY_A
				);
				$group_id = is_array( $row ) && ! empty( $row['group_id'] ) ? (int) $row['group_id'] : 0;
				if (
					! is_array( $row )
					|| 'link' !== (string) ( $row['source'] ?? '' )
					|| $group_id < 1
					|| ! Security::can_group( $group_id, Capabilities::VIEW_GROUP_MEMBERS )
				) {
					throw new Domain_Error( 'Connect link not found.', 404, 'not_found' );
				}
				$web = 'web' === (string) ( $row['client_type'] ?? '' );
				if ( ! empty( $row['consumed_at'] ) ) {
					// WordPress's Mobile App page lists devices under Connected
					// devices, as the web app does; the phone's More > Connect under
					// App connections.
					if ( 'app' === $source ) {
						throw new Domain_Error(
							$web
								? 'This code was already used. To remove that iPhone or iPad, disconnect it under App connections on your phone, or under Connected devices in the web app or WordPress.'
								: 'This link was already used. To remove that device, disconnect it under App connections on your phone, or under Connected devices in the web app or WordPress.',
							409,
							'connect_link_used'
						);
					}
					throw new Domain_Error(
						$web
							? 'This code was already used. To remove that iPhone or iPad, disconnect it under Connected devices.'
							: 'This link was already used. To remove that device, disconnect it under Connected devices.',
						409,
						'connect_link_used'
					);
				}
				if ( ! empty( $row['revoked_at'] ) ) {
					return;
				}
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'mobile_pairing_grants' ),
						array(
							'revoked_at' => Input::now(),
							'revoked_by' => $user_id,
						),
						array( 'id' => $id )
					)
				);
				Security::require_audit(
					'mobile.connect_link.revoke',
					'mobile_pairing',
					$id,
					$group_id,
					'success',
					array(
						'kind'   => self::connect_link_kind( $row ),
						'source' => $source,
					)
				);
			}
		);
	}

	/**
	 * Audit kind of a connect link or phone-made code: `participant:<client>:link`
	 * for a publisher's, or, since plugin 0.1.230, an administrator's as
	 * WordPress's administrator codes are audited (`admin:<client>`, plus
	 * `:for_other` when it is not the maker's own; see code_kind()).
	 *
	 * @param array<string,mixed> $row                Stored grant.
	 * @param string|null         $redeeming_platform Redeeming client platform, when audited on redemption.
	 */
	private static function connect_link_kind( array $row, ?string $redeeming_platform = null ): string {
		$client_source = null !== $redeeming_platform ? $redeeming_platform : (string) ( $row['client_type'] ?? '' );
		$client        = 'web' === $client_source ? 'web' : 'android';
		if ( 'admin' === (string) ( $row['mode'] ?? '' ) ) {
			return self::code_kind(
				array(
					'mode'        => 'admin',
					'client_type' => $client,
					'wp_user_id'  => $row['wp_user_id'] ?? 0,
					'created_by'  => $row['created_by'] ?? 0,
				)
			);
		}
		return 'participant:' . $client . ':link';
	}

	/**
	 * List connect links and phone-made web codes, newest first, without their secrets.
	 *
	 * Links leave the table when the hourly clean-up removes expired grants,
	 * so this shows the links of roughly the last day. Each row says which
	 * app it is for (clientType 'android' or 'web', since plugin 0.1.230);
	 * clients read a missing clientType as 'android'. Since plugin 0.1.230
	 * each row also says its kind, from the grant's mode ('administrator' or
	 * 'publisher'), and an administrator's row the administrator's role its
	 * account holds now (roleLabel), when it still holds one (see
	 * user_role_labels()).
	 *
	 * @param list<int>                 $group_ids Groups whose participants the manager may see.
	 * @param MobilePairingBatchContext $batch     The list's context (build_pairing_batch_context()).
	 * @return list<array<string,mixed>>
	 */
	private static function connect_link_rows( array $group_ids, array $batch ): array {
		global $wpdb;
		if ( array() === $group_ids ) {
			return array();
		}
		// Filter by group in the query, so the limit counts only links this
		// manager may see; the check below stays as a second guard.
		$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$args         = array_merge(
			array( Tables::name( 'mobile_pairing_grants' ), Tables::name( 'participants' ), Tables::name( 'groups' ) ),
			$group_ids,
			array( self::CONNECT_LINK_LIST_LIMIT )
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group-scope values.
			$wpdb->prepare(
				"SELECT g.id, g.participant_id, g.mode, g.client_type, g.wp_user_id, g.created_by, g.created_at, g.expires_at, g.consumed_at, g.revoked_at, g.revoked_by,
					p.first_name, p.last_name, p.group_id, gr.label AS group_label
				 FROM %i g
				 INNER JOIN %i p ON p.id = g.participant_id
				 LEFT JOIN %i gr ON gr.id = p.group_id
				 WHERE g.source = 'link' AND p.group_id IN ($placeholders)
				 ORDER BY g.created_at DESC, g.id DESC LIMIT %d",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The connect links could not be read safely.' );
		}
		$visible     = array_values(
			array_filter(
				$rows,
				static fn ( array $row ): bool => ! empty( $row['group_id'] ) && in_array( (int) $row['group_id'], $group_ids, true )
			)
		);
		$names       = User_Display_Names::by_ids(
			array_merge(
				array_map( static fn ( array $row ): int => (int) ( $row['created_by'] ?? 0 ), $visible ),
				array_map( static fn ( array $row ): int => (int) ( $row['revoked_by'] ?? 0 ), $visible )
			)
		);
		$role_labels = self::user_role_labels(
			array_map(
				static fn ( array $row ): int => 'admin' === (string) ( $row['mode'] ?? '' ) ? (int) ( $row['wp_user_id'] ?? 0 ) : 0,
				$visible
			),
			$batch
		);
		$now         = Input::now();
		return array_map(
			static function ( array $row ) use ( $names, $role_labels, $now ): array {
				$status = match ( true ) {
					! empty( $row['consumed_at'] ) => 'used',
					! empty( $row['revoked_at'] ) => 'revoked',
					(string) $row['expires_at'] < $now => 'expired',
					default => 'waiting',
				};
				$revoked_by = (int) ( $row['revoked_by'] ?? 0 );
				$admin      = 'admin' === (string) ( $row['mode'] ?? '' );
				$out        = array(
					'id'              => (string) $row['id'],
					'participantId'   => (string) $row['participant_id'],
					'participantName' => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
					'groupLabel'      => (string) ( $row['group_label'] ?? '' ),
					'createdByName'   => $names[ (int) $row['created_by'] ] ?? null,
					'createdAt'       => (string) $row['created_at'],
					'expiresAt'       => (string) $row['expires_at'],
					'usedAt'          => empty( $row['consumed_at'] ) ? null : (string) $row['consumed_at'],
					'revokedAt'       => empty( $row['revoked_at'] ) ? null : (string) $row['revoked_at'],
					'revokedByName'   => $revoked_by > 0 ? ( $names[ $revoked_by ] ?? null ) : null,
					'status'          => $status,
					'clientType'      => 'web' === (string) ( $row['client_type'] ?? '' ) ? 'web' : 'android',
					'kind'            => $admin ? self::KIND_ADMINISTRATOR : self::KIND_PUBLISHER,
				);
				$role_label = $admin ? ( $role_labels[ (int) ( $row['wp_user_id'] ?? 0 ) ] ?? null ) : null;
				if ( null !== $role_label ) {
					$out['roleLabel'] = $role_label;
				}
				return $out;
			},
			$visible
		);
	}

	/**
	 * The administrator role label of a few accounts, as they hold it now.
	 *
	 * Only an administrator's role (administrator_kind_role()) is
	 * named: an account that has since become, say, a Group Overseer gets no
	 * label, as its link can no longer connect it as an administrator anyway.
	 *
	 * Accounts the list's context does not hold (a link made for someone who
	 * is no longer linked to a listed publisher) are read together in a second
	 * context. The label is only shown, so an unreadable account gets none.
	 *
	 * @param list<int>                 $user_ids Account IDs; zero and repeats are ignored.
	 * @param MobilePairingBatchContext $batch    The list's context (build_pairing_batch_context()).
	 * @return array<int,string> Labels by account, for accounts that hold an administrator's role.
	 */
	private static function user_role_labels( array $user_ids, array $batch ): array {
		$ids     = array_values( array_unique( array_filter( $user_ids, static fn ( int $id ): bool => $id > 0 ) ) );
		$missing = array_values(
			array_filter( $ids, static fn ( int $id ): bool => ! array_key_exists( $id, $batch['valid_assignments'] ) )
		);
		$extra   = null;
		if ( array() !== $missing ) {
			try {
				$extra = self::build_pairing_batch_context( $missing, null, $batch['active_groups'] );
			} catch ( \Throwable ) {
				$extra = null;
			}
		}
		$labels = array();
		foreach ( $ids as $id ) {
			$context = array_key_exists( $id, $batch['valid_assignments'] ) ? $batch : $extra;
			$user    = is_array( $context ) ? ( $context['users'][ $id ] ?? null ) : null;
			$label   = $user instanceof \WP_User ? self::role_label( self::administrator_kind_role( $user, $context ) ) : null;
			if ( null !== $label ) {
				$labels[ $id ] = $label;
			}
		}
		return $labels;
	}

	/**
	 * Bind a connect link or a one-time code to its issuer's account and current password.
	 *
	 * Both outlive the issuer's browser session (and a phone has none), so
	 * changing the issuer's password ends every link and code they made, as it
	 * ends their sessions. The JSON layout and the link purpose must never
	 * change, or every waiting link would stop working.
	 *
	 * @param \WP_User $creator  The issuer.
	 * @param string   $grant_id The grant's ID, so every hash is unique.
	 * @param string   $purpose  CONNECT_LINK_ISSUER_PURPOSE or CODE_ISSUER_PURPOSE.
	 */
	private static function issuer_account_hash( \WP_User $creator, string $grant_id, string $purpose ): string {
		$encoded = wp_json_encode(
			array(
				'grantId'      => $grant_id,
				'passwordHash' => (string) $creator->user_pass,
				'userId'       => (int) $creator->ID,
			),
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'The pairing grant could not be bound to its issuer.' );
		}
		return Crypto::token_hash( $encoded, $purpose );
	}

	/**
	 * Bind an administrator's link or code made on a phone (since plugin
	 * 0.1.230) to its maker's account and password, as issuer_account_hash()
	 * does, and to the phone that made it.
	 *
	 * A phone needs no WordPress sign-in to make one, so its authority ends
	 * with the phone: once that phone is disconnected, by anyone and in any
	 * way, nothing it made for an administrator connects any more
	 * (issuing_phone_is_connected()). The grant stores only this hash, so no
	 * schema change is needed. The JSON layout and the purpose must never
	 * change, or every waiting one would stop working.
	 *
	 * @param \WP_User $creator   The issuer.
	 * @param string   $grant_id  The grant's ID, so every hash is unique.
	 * @param string   $device_id The issuer's administrator phone that made it.
	 */
	private static function issuer_device_hash( \WP_User $creator, string $grant_id, string $device_id ): string {
		$encoded = wp_json_encode(
			array(
				'deviceId'     => $device_id,
				'grantId'      => $grant_id,
				'passwordHash' => (string) $creator->user_pass,
				'userId'       => (int) $creator->ID,
			),
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		);
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'The pairing grant could not be bound to its issuer\'s phone.' );
		}
		return Crypto::token_hash( $encoded, self::CONNECT_LINK_DEVICE_ISSUER_PURPOSE );
	}

	/**
	 * Whether an administrator's link or code was made on one of its maker's
	 * administrator Android phones that is still connected (since plugin
	 * 0.1.230): its binding names that phone (issuer_device_hash()). Only an
	 * Android administrator phone makes one, so only those are read.
	 *
	 * @param \WP_User $creator  The maker, freshly read.
	 * @param string   $grant_id The grant's ID.
	 * @param string   $expected The grant's stored binding.
	 * @throws \RuntimeException When the maker's phones cannot be read safely.
	 */
	private static function issuing_phone_is_connected( \WP_User $creator, string $grant_id, string $expected ): bool {
		global $wpdb;
		Db::clear_error();
		$device_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE wp_user_id = %d AND mode = 'admin' AND platform = 'android' AND revoked_at IS NULL AND refresh_expires_at >= %s ORDER BY created_at DESC, id LIMIT %d",
				Tables::name( 'mobile_devices' ),
				(int) $creator->ID,
				Input::now(),
				self::MAX_ISSUER_PHONES
			)
		);
		if ( Db::has_error() || ! is_array( $device_ids ) ) {
			throw new \RuntimeException( 'The maker\'s phones could not be read safely.' );
		}
		foreach ( $device_ids as $device_id ) {
			if ( hash_equals( $expected, self::issuer_device_hash( $creator, $grant_id, (string) $device_id ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a locked account-bound grant's issuer may still let it connect.
	 *
	 * The issuer must still exist with the same password and still hold the
	 * authority that was needed to make the grant:
	 * - a connect link, or a web code made on the Coordinator's or Secretary's
	 *   phone (both source 'link'): an exact Coordinator or Secretary who
	 *   still sees the participant's group and may still connect him
	 *   (issuer_may_connect_publisher());
	 * - an administrator's link or code (source 'link' and mode 'admin', since
	 *   plugin 0.1.230): the same, and, as for an administrator code, still the
	 *   exact Coordinator when it is for another person, or still a mobile
	 *   administrator when it is the issuer's own; one made on a phone also
	 *   needs that phone to be still connected (issuer_device_hash());
	 * - a participant code: a schedule administrator who may still see the
	 *   participant's current group and may still connect him;
	 * - an administrator code for another person: still the exact Coordinator;
	 * - an administrator code for the issuer: still a mobile administrator.
	 *
	 * Runs before assert_grant_target_active(), which changes the current user.
	 * Any failure, including an exception, is false.
	 *
	 * @param array<string,mixed> $grant Stored, locked pairing grant.
	 */
	private static function issuer_account_is_valid( array $grant ): bool {
		$source     = (string) ( $grant['source'] ?? '' );
		$link       = 'link' === $source;
		$creator_id = (int) ( $grant['created_by'] ?? 0 );
		$expected   = (string) ( $grant['issuer_session_hash'] ?? '' );
		$mode       = (string) ( $grant['mode'] ?? '' );
		if (
			$creator_id < 1
			|| ( ! $link && self::ACCOUNT_CODE_SOURCE !== $source )
			|| ( $link && ( ! in_array( $mode, array( 'participant', 'admin' ), true ) || ! in_array( (string) ( $grant['client_type'] ?? '' ), array( 'android', 'web' ), true ) ) )
			|| 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $expected )
		) {
			return false;
		}
		try {
			clean_user_cache( $creator_id );
			$creator = get_user_by( 'id', $creator_id );
			if ( ! $creator instanceof \WP_User ) {
				return false;
			}
			$grant_id = (string) ( $grant['id'] ?? '' );
			// WordPress binds a grant to its maker's account and password. An
			// administrator's link or code made on a phone is bound to that
			// phone as well, and connects only while the phone does.
			if (
				! hash_equals( $expected, self::issuer_account_hash( $creator, $grant_id, $link ? self::CONNECT_LINK_ISSUER_PURPOSE : self::CODE_ISSUER_PURPOSE ) )
				&& ! ( $link && 'admin' === $mode && self::issuing_phone_is_connected( $creator, $grant_id, $expected ) )
			) {
				return false;
			}
			if ( $link ) {
				$group_id = self::grant_participant_group( $grant );
				if (
					null === Capabilities::exact_connect_link_role( $creator )
					|| $group_id < 1
					|| ! in_array( $group_id, Access::user_groups( $creator_id ), true )
				) {
					return false;
				}
				if ( 'participant' === $mode ) {
					return self::issuer_may_connect_publisher( $creator, $grant );
				}
				// An administrator's link or code: the authority an
				// administrator code needs too.
				if ( (int) ( $grant['wp_user_id'] ?? 0 ) !== $creator_id ) {
					return self::is_exact_coordinator( $creator );
				}
				Access::refresh_user_group_cache( $creator_id );
				return true === self::as_user( $creator_id, static fn (): bool => true === self::admin_permission() );
			}
			if ( 'participant' === $mode ) {
				$group_id = self::grant_participant_group( $grant );
				if ( $group_id < 1 ) {
					return false;
				}
				// The issuer's scopes are read afresh: a role change made outside
				// this request must not hide behind a cached group list.
				Access::refresh_user_group_cache( $creator_id );
				return true === self::as_user(
					$creator_id,
					static fn (): bool => true === self::schedule_admin_permission()
						&& Security::can_group( $group_id, Capabilities::VIEW_GROUP_MEMBERS )
				) && self::issuer_may_connect_publisher( $creator, $grant );
			}
			if ( 'admin' !== $mode ) {
				return false;
			}
			if ( (int) ( $grant['wp_user_id'] ?? 0 ) !== $creator_id ) {
				$context = self::exact_role_access_for_user( $creator );
				return is_array( $context ) && Capabilities::ROLE_COORDINATOR === $context['role'];
			}
			Access::refresh_user_group_cache( $creator_id );
			return true === self::as_user( $creator_id, static fn (): bool => true === self::admin_permission() );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Whether a publisher grant's maker could still make it (since plugin
	 * 0.1.333), as connect_person() decides now: a code or link waiting from
	 * before that version, or made before the publisher became an elder, a
	 * household's contact or an administrator, connects nobody its maker may
	 * no longer connect.
	 *
	 * @param \WP_User            $creator The maker, freshly read.
	 * @param array<string,mixed> $grant   Stored publisher grant.
	 */
	private static function issuer_may_connect_publisher( \WP_User $creator, array $grant ): bool {
		$participant_id = (string) ( $grant['participant_id'] ?? '' );
		return '' !== $participant_id
			&& self::connect_person( $participant_id, self::linked_account_id( $participant_id ), $creator, null )['available'];
	}

	/**
	 * The current group of a grant's participant, whether or not it is active (0 when none).
	 *
	 * @param array<string,mixed> $grant Stored pairing grant.
	 */
	private static function grant_participant_group( array $grant ): int {
		global $wpdb;
		$participant = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT p.id, p.group_id FROM %i p INNER JOIN %i g ON g.id = p.group_id WHERE p.id = %s',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				(string) ( $grant['participant_id'] ?? '' )
			),
			ARRAY_A
		);
		return is_array( $participant ) ? (int) ( $participant['group_id'] ?? 0 ) : 0;
	}

	/**
	 * Return the one-time codes still waiting to be used that the signed-in
	 * account may see, for WordPress's Mobile App page (never a phone).
	 *
	 * @return array{codes:list<array<string,mixed>>}
	 */
	public static function waiting_pairing_codes(): array {
		self::require_mobile_admin();
		Security::require_browser_session();
		return array( 'codes' => self::waiting_code_rows() );
	}

	/**
	 * Revoke one waiting one-time code from WordPress's Mobile App page.
	 *
	 * Its maker may revoke it, and so may anyone who manages such codes now:
	 * for a participant code a schedule administrator who sees the
	 * participant's group; for an administrator code the exact Coordinator or
	 * the person the phone is for. Others get 404, so the code is not revealed.
	 */
	public static function revoke_pairing_code( string $id ): void {
		global $wpdb;
		self::require_mobile_admin();
		Security::require_browser_session();
		$id               = Input::id( $id );
		$user_id          = get_current_user_id();
		$may_participants = true === self::schedule_admin_permission();
		$may_all_admin    = self::current_user_is_operational_access_manager();
		Db::transaction(
			static function () use ( $wpdb, $id, $user_id, $may_participants, $may_all_admin ): void {
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT g.id, g.source, g.mode, g.client_type, g.wp_user_id, g.created_by, g.consumed_at, g.revoked_at, g.expires_at, p.group_id FROM %i g LEFT JOIN %i p ON p.id = g.participant_id WHERE g.id = %s FOR UPDATE',
						Tables::name( 'mobile_pairing_grants' ),
						Tables::name( 'participants' ),
						$id
					),
					ARRAY_A
				);
				if (
					! is_array( $row )
					|| 'link' === (string) ( $row['source'] ?? '' )
					|| ! self::may_manage_code_row( $row, $user_id, $may_participants, $may_all_admin )
				) {
					throw new Domain_Error( 'One-time code not found.', 404, 'not_found' );
				}
				if ( ! empty( $row['consumed_at'] ) ) {
					throw new Domain_Error( 'This code was already used. To remove that phone, disconnect it under Connected devices.', 409, 'pairing_used' );
				}
				if ( ! empty( $row['revoked_at'] ) || (string) ( $row['expires_at'] ?? '' ) < Input::now() ) {
					// Nothing left to stop.
					return;
				}
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'mobile_pairing_grants' ),
						array(
							'revoked_at' => Input::now(),
							'revoked_by' => $user_id,
						),
						array( 'id' => $id )
					)
				);
				$group_id = empty( $row['group_id'] ) ? null : (int) $row['group_id'];
				Security::require_audit(
					'mobile.pairing.revoke',
					'mobile_pairing',
					$id,
					$group_id,
					'success',
					array(
						'kind'   => self::code_kind( $row ),
						'source' => 'wp_admin',
					)
				);
			}
		);
	}

	/**
	 * Audit kind of a code: mode:client, plus :for_other for a Coordinator's
	 * administrator code for someone else (as on mobile.pairing.create).
	 *
	 * @param array<string,mixed> $row Stored pairing grant.
	 */
	private static function code_kind( array $row ): string {
		$mode      = (string) ( $row['mode'] ?? '' );
		$for_other = 'admin' === $mode && (int) ( $row['wp_user_id'] ?? 0 ) !== (int) ( $row['created_by'] ?? 0 );
		return $mode . ':' . (string) ( $row['client_type'] ?? '' ) . ( $for_other ? ':for_other' : '' );
	}

	/**
	 * Whether the signed-in account may see and revoke one waiting code.
	 *
	 * @param array<string,mixed> $row              Stored grant with the participant's group_id.
	 * @param int                 $user_id          Signed-in account.
	 * @param bool                $may_participants Whether the account is a schedule administrator.
	 * @param bool                $may_all_admin    Whether the account is the exact Coordinator.
	 */
	private static function may_manage_code_row( array $row, int $user_id, bool $may_participants, bool $may_all_admin ): bool {
		if ( $user_id > 0 && (int) ( $row['created_by'] ?? 0 ) === $user_id ) {
			return true;
		}
		if ( 'participant' === (string) ( $row['mode'] ?? '' ) ) {
			return $may_participants
				&& ! empty( $row['group_id'] )
				&& Security::can_group( (int) $row['group_id'], Capabilities::VIEW_GROUP_MEMBERS );
		}
		return 'admin' === (string) ( $row['mode'] ?? '' )
			&& ( $may_all_admin || ( $user_id > 0 && (int) ( $row['wp_user_id'] ?? 0 ) === $user_id ) );
	}

	/**
	 * List waiting one-time codes, newest first, without their secrets.
	 *
	 * Codes leave the list once used, revoked or expired, so this shows the
	 * codes of at most the last day. Connect links (source 'link') are never
	 * included: they have their own list, and the phone's More > Connect.
	 *
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the codes cannot be read safely.
	 */
	private static function waiting_code_rows(): array {
		global $wpdb;
		$user_id          = get_current_user_id();
		$may_participants = true === self::schedule_admin_permission();
		$may_all_admin    = self::current_user_is_operational_access_manager();
		$group_ids        = $may_participants ? self::participant_admin_groups() : array();
		$conditions       = array( 'g.created_by = %d' );
		$scope_args       = array( $user_id );
		if ( array() !== $group_ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
			$conditions[] = "(g.mode = 'participant' AND p.group_id IN ($placeholders))";
			$scope_args   = array_merge( $scope_args, $group_ids );
		}
		if ( $may_all_admin ) {
			$conditions[] = "g.mode = 'admin'";
		} else {
			$conditions[] = "(g.mode = 'admin' AND g.wp_user_id = %d)";
			$scope_args[] = $user_id;
		}
		$where = implode( ' OR ', $conditions );
		$args  = array_merge(
			array( Tables::name( 'mobile_pairing_grants' ), Tables::name( 'participants' ), Tables::name( 'groups' ), Input::now() ),
			$scope_args,
			array( self::PAIRING_LIST_LIMIT )
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated fragments contain only fixed clauses and a generated list of %d placeholders.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated scope values.
			$wpdb->prepare(
				"SELECT g.id, g.source, g.mode, g.client_type, g.participant_id, g.wp_user_id, g.created_by, g.created_at, g.expires_at,
					p.first_name, p.last_name, p.group_id, gr.label AS group_label
				 FROM %i g
				 LEFT JOIN %i p ON p.id = g.participant_id
				 LEFT JOIN %i gr ON gr.id = p.group_id
				 WHERE g.source <> 'link' AND g.consumed_at IS NULL AND g.revoked_at IS NULL AND g.expires_at >= %s AND ($where)
				 ORDER BY g.created_at DESC, g.id DESC LIMIT %d",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The waiting one-time codes could not be read safely.' );
		}
		$visible = array_values(
			array_filter(
				$rows,
				static fn ( array $row ): bool => 'link' !== (string) ( $row['source'] ?? '' )
					&& self::may_manage_code_row( $row, $user_id, $may_participants, $may_all_admin )
			)
		);
		$names   = User_Display_Names::by_ids(
			array_merge(
				array_map( static fn ( array $row ): int => (int) ( $row['created_by'] ?? 0 ), $visible ),
				array_map( static fn ( array $row ): int => (int) ( $row['wp_user_id'] ?? 0 ), $visible )
			)
		);
		return array_map(
			static function ( array $row ) use ( $names, $group_ids ): array {
				$participant = 'participant' === (string) $row['mode'];
				$person_id   = (int) ( $row['wp_user_id'] ?? 0 );
				// The maker always sees his own code, but the participant's group is
				// read live: show it only while the caller may still see that group.
				$group_label = $participant && in_array( (int) ( $row['group_id'] ?? 0 ), $group_ids, true )
					? (string) ( $row['group_label'] ?? '' )
					: '';
				return array(
					'id'              => (string) $row['id'],
					'mode'            => (string) $row['mode'],
					'clientType'      => (string) $row['client_type'],
					'participantName' => $participant ? trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ) : null,
					'personName'      => $participant ? null : ( $names[ $person_id ] ?? null ),
					'groupLabel'      => $participant ? $group_label : null,
					'forOther'        => ! $participant && (int) ( $row['created_by'] ?? 0 ) !== $person_id,
					'createdByName'   => $names[ (int) ( $row['created_by'] ?? 0 ) ] ?? null,
					'createdAt'       => (string) $row['created_at'],
					'expiresAt'       => (string) $row['expires_at'],
				);
			},
			$visible
		);
	}

	/**
	 * Return devices manageable by the current authorized device administrator.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function devices(): array {
		self::require_mobile_admin();
		Security::require_browser_session();
		return self::manageable_devices();
	}

	/**
	 * GET /devices from an administrator phone or web app: every app connection its
	 * account may manage, as WordPress's Mobile App page lists them for that
	 * account (since plugin 0.1.188; the web app since 0.1.345). It sees less of each device than
	 * WordPress: no scopes, account ids or credential times.
	 *
	 * @return array{contractVersion:int,devices:list<array<string,mixed>>}
	 */
	public static function device_connections(): array {
		$device = self::device_connection_manager();
		return self::connections_payload( (string) $device['id'] );
	}

	/**
	 * POST /devices/{id}/revoke from an administrator phone or web app: disconnect
	 * one app connection, exactly as WordPress's Disconnect does, with the same fresh
	 * recheck of the account under the access lock. The device making the
	 * request is refused: Settings > Disconnect is the way to disconnect it.
	 *
	 * @param string $id Device identifier.
	 * @return array{contractVersion:int,devices:list<array<string,mixed>>}|\WP_Error The connections after the change.
	 * @throws Domain_Error When the phone may not manage connections or names itself.
	 */
	public static function device_revoke_connection( string $id ): array|\WP_Error {
		$device = self::device_connection_manager();
		$id     = Input::id( $id );
		if ( $id === (string) $device['id'] ) {
			throw new Domain_Error( 'This is the phone you are using. To disconnect it, use Settings > Disconnect.', 409, 'current_device' );
		}
		return self::with_fresh_admin_access(
			static function () use ( $device, $id ): array {
				self::require_device_still_connected();
				self::revoke_device_row( $id, 'app', (string) $device['id'] );
				return self::connections_payload( (string) $device['id'] );
			}
		);
	}

	/**
	 * The signed administrator device (an Android phone, or since plugin 0.1.345
	 * the web app), when its account may manage connected devices as on
	 * WordPress's Mobile App page. The web app's browser key is not
	 * hardware-backed, but a connection can only be ended here, never made.
	 *
	 * @return array<string,mixed> The authenticated device.
	 * @throws Domain_Error For participant devices and accounts WordPress refuses.
	 */
	private static function device_connection_manager(): array {
		$device = self::require_device();
		if ( 'admin' !== (string) ( $device['mode'] ?? '' ) ) {
			throw new Domain_Error( 'Only an administrator device can manage app connections.', 403, 'forbidden' );
		}
		self::require_mobile_admin();
		return $device;
	}

	/**
	 * The phone's projection of the devices its account may manage.
	 *
	 * @param string $this_device_id The phone asking, marked so it can't be revoked from its own list.
	 * @return array{contractVersion:int,devices:list<array<string,mixed>>}
	 */
	private static function connections_payload( string $this_device_id ): array {
		return array(
			'contractVersion' => self::CONNECTIONS_CONTRACT_VERSION,
			'devices'         => array_map(
				static fn( array $device ): array => array(
					'id'               => (string) $device['id'],
					'mode'             => (string) $device['mode'],
					'platform'         => (string) $device['platform'],
					'deviceName'       => (string) $device['deviceName'],
					'participantName'  => $device['participantName'],
					'ownerName'        => $device['ownerName'],
					'pairedByName'     => $device['pairedByName'],
					'lastSeenAt'       => $device['lastSeenAt'],
					'connectionStatus' => (string) $device['connectionStatus'],
					'thisDevice'       => (string) $device['id'] === $this_device_id,
				),
				self::manageable_devices()
			),
		);
	}

	/**
	 * Devices the current account may manage, newest first: WordPress's
	 * Mobile App page and an administrator phone's Connect screen both list
	 * these. Callers check the account first.
	 *
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the devices cannot be read safely.
	 */
	private static function manageable_devices(): array {
		global $wpdb;
		$may_manage_participant_devices = true === self::schedule_admin_permission();
		$may_manage_all_admin_devices   = self::current_user_is_operational_access_manager();
		$group_ids                      = $may_manage_participant_devices ? self::participant_admin_groups() : array();
		$conditions                     = array();
		$arguments                      = array( Tables::name( 'mobile_devices' ), Tables::name( 'participants' ), Tables::name( 'groups' ) );
		$group_where                    = '';
		if ( array() !== $group_ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
			$group_where  = "(d.mode = 'participant' AND p.group_id IN ($placeholders))";
			$arguments    = array_merge( $arguments, $group_ids );
			$conditions[] = $group_where;
		}
		if ( $may_manage_all_admin_devices ) {
			$conditions[] = "d.mode = 'admin'";
		} else {
			$conditions[] = "(d.mode = 'admin' AND d.wp_user_id = %d)";
			$arguments[]  = get_current_user_id();
		}
		$where = implode( ' OR ', $conditions );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated fragments contain only fixed clauses and a generated list of %d placeholders.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group-scope values and optional current user.
			$wpdb->prepare(
				"SELECT d.id, d.participant_id, d.wp_user_id, d.issuer_session_hash, d.mode, d.scopes, d.device_name, d.platform, d.app_version, d.created_by, d.created_at, d.last_seen_at, d.access_expires_at, d.refresh_expires_at, d.revoked_at,
					p.group_id, p.first_name, p.last_name, p.active AS participant_active, p.leave_date AS participant_leave_date,
					g.active AS participant_group_active, g.deleted_at AS participant_group_deleted_at
				 FROM %i d
				 LEFT JOIN %i p ON p.id = d.participant_id
				 LEFT JOIN %i g ON g.id = p.group_id
				 WHERE ($where)
				 ORDER BY d.created_at DESC LIMIT 501",
				...$arguments
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 500 ) {
			throw new \RuntimeException( 'The mobile device list could not be read safely.' );
		}
		$out            = array();
		$status_context = array(
			'active_groups' => null,
			'admin_users'   => array(),
			'admin_targets' => array(),
		);
		$visible        = array_values(
			array_filter(
				$rows,
				static fn( array $row ): bool => self::may_manage_device_row( $row, $may_manage_participant_devices, $may_manage_all_admin_devices )
			)
		);
		$names          = self::account_names( $visible );
		foreach ( $visible as $row ) {
			$out[] = self::shape_device( $row, $status_context, $names );
		}
		return $out;
	}

	/**
	 * Return the minimal active-participant directory needed to create a pairing.
	 *
	 * @return list<array{id:string,displayName:string,groupLabel:string}>
	 */
	public static function pairing_participants(): array {
		self::require_schedule_admin();
		Security::require_browser_session();
		return self::participant_directory( self::participant_admin_groups() );
	}

	/**
	 * List active participants in the given groups, for choosing whom to connect.
	 *
	 * @param list<int> $group_ids Groups the current account may see.
	 * @return list<array{id:string,displayName:string,groupLabel:string}>
	 */
	private static function participant_directory( array $group_ids ): array {
		global $wpdb;
		if ( array() === $group_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $group_ids ), '%d' ) );
		$args         = array_merge( array( Tables::name( 'participants' ), Tables::name( 'groups' ) ), $group_ids );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Variadic arguments contain the generated group-scope values.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interpolated value is a generated list of %d placeholders.
				"SELECT p.id,p.first_name,p.last_name,g.label AS group_label
				 FROM %i p INNER JOIN %i g ON g.id = p.group_id
				 WHERE p.active = 1 AND p.leave_date IS NULL AND g.active = 1 AND g.deleted_at IS NULL
				 AND p.group_id IN ($placeholders)
				 ORDER BY p.last_name,p.first_name,p.id LIMIT 2001",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 2000 ) {
			throw new \RuntimeException( 'The mobile pairing participant list could not be read safely.' );
		}
		return array_map(
			static fn( array $row ): array => array(
				'id'          => (string) $row['id'],
				'displayName' => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
				'groupLabel'  => (string) $row['group_label'],
			),
			$rows
		);
	}

	/** Revoke a mobile device and both of its credentials. */
	public static function revoke_device( string $id ): void {
		self::require_mobile_admin();
		Security::require_browser_session();
		self::revoke_device_row( Input::id( $id ), 'wp_admin' );
	}

	/**
	 * Revoke one device the current account may manage: WordPress's Disconnect
	 * and an administrator phone's Connect screen both end here.
	 *
	 * @param string      $id        Validated device identifier.
	 * @param string      $source    Where the revoke came from, for the audit log: 'wp_admin' or 'app'.
	 * @param string|null $by_device The administrator phone that asked, audited as deviceId.
	 * @throws Domain_Error When the device is missing or not the account's to manage.
	 */
	private static function revoke_device_row( string $id, string $source, ?string $by_device = null ): void {
		global $wpdb;
		$metadata = null === $by_device ? array( 'source' => $source ) : array(
			'source'   => $source,
			'deviceId' => $by_device,
		);
		Db::transaction(
			static function () use ( $wpdb, $id, $metadata ): void {
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT d.*, p.group_id FROM %i d LEFT JOIN %i p ON p.id = d.participant_id WHERE d.id = %s FOR UPDATE',
						Tables::name( 'mobile_devices' ),
						Tables::name( 'participants' ),
						$id
					),
					ARRAY_A
				);
				if ( ! is_array( $row ) ) {
					throw new Domain_Error( 'Device not found.', 404, 'not_found' );
				}
				if ( ! self::may_manage_device_row( $row ) ) {
					throw new Domain_Error( 'You are not allowed to revoke this device.', 403, 'forbidden' );
				}
				// Already disconnected: who did it and when stay as they were, and
				// nothing more is audited, as for a connect link revoked twice.
				if ( ! empty( $row['revoked_at'] ) ) {
					return;
				}
				$now = Input::now();
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'mobile_devices' ),
						array(
							'revoked_at' => $now,
							'revoked_by' => get_current_user_id(),
							'updated_at' => $now,
						),
						array( 'id' => $id )
					)
				);
				Security::require_audit( 'mobile.device.revoke', 'mobile_device', $id, empty( $row['group_id'] ) ? null : (int) $row['group_id'], 'success', $metadata );
			}
		);
		Web_Push::delete_subscription( $id, false );
		self::clear_inbox_check_token( $id );
	}

	/**
	 * Remove disconnected phones that can never connect again from the device list.
	 *
	 * Only revoked devices and devices whose refresh credential has expired are
	 * removed, and only those the caller may also disconnect. A device that
	 * "Needs attention" is still unexpired and could recover, so it stays until
	 * someone disconnects it. Each removal is audited; the pairing grant that
	 * created the device stays as history.
	 *
	 * The candidates are read without locks: FOR UPDATE over this OR condition
	 * would scan and lock every device row, stalling connected phones' requests
	 * until the deletes commit. Each delete instead re-checks that its device
	 * is still disconnected, which locks only that row. Up to 500 devices go
	 * per call; the list then shows how many remain.
	 *
	 * @return array{cleared:int}
	 * @throws \RuntimeException When the devices cannot be read or removed safely.
	 */
	public static function clear_disconnected_devices(): array {
		global $wpdb;
		self::require_mobile_admin();
		Security::require_browser_session();
		$may_manage_participant_devices = true === self::schedule_admin_permission();
		$may_manage_all_admin_devices   = self::current_user_is_operational_access_manager();
		$now                            = Input::now();
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT d.id, d.mode, d.wp_user_id, d.revoked_at, p.group_id
				 FROM %i d LEFT JOIN %i p ON p.id = d.participant_id
				 WHERE d.revoked_at IS NOT NULL OR d.refresh_expires_at < %s
				 ORDER BY d.created_at, d.id LIMIT %d',
				Tables::name( 'mobile_devices' ),
				Tables::name( 'participants' ),
				$now,
				self::CLEAR_DISCONNECTED_SCAN_LIMIT
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Disconnected mobile devices could not be read safely.' );
		}
		$clearable = array_slice(
			array_values(
				array_filter(
					$rows,
					static fn( array $row ): bool => self::may_manage_device_row( $row, $may_manage_participant_devices, $may_manage_all_admin_devices )
				)
			),
			0,
			self::CLEAR_DISCONNECTED_BATCH
		);
		$cleared   = 0;
		Db::transaction(
			static function () use ( $wpdb, $clearable, $now, &$cleared ): void {
				foreach ( $clearable as $row ) {
					$id = (string) $row['id'];
					// Still disconnected? A device can't reconnect once revoked or expired, but check under the row lock anyway.
					$deleted = Db::assert_write(
						$wpdb->query(
							$wpdb->prepare(
								'DELETE FROM %i WHERE id = %s AND (revoked_at IS NOT NULL OR refresh_expires_at < %s)',
								Tables::name( 'mobile_devices' ),
								$id,
								$now
							)
						),
						'The mobile device could not be removed.'
					);
					if ( 1 !== $deleted ) {
						continue;
					}
					Db::assert_write( $wpdb->delete( Tables::name( 'mobile_request_nonces' ), array( 'device_id' => $id ), array( '%s' ) ), 'Mobile replay state could not be removed.' );
					Db::assert_write( $wpdb->delete( Tables::name( 'mobile_refresh_tokens' ), array( 'device_id' => $id ), array( '%s' ) ), 'Mobile refresh history could not be removed.' );
					Security::require_audit(
						'mobile.device.clear',
						'mobile_device',
						$id,
						empty( $row['group_id'] ) ? null : (int) $row['group_id'],
						'success',
						array( 'status' => empty( $row['revoked_at'] ) ? 'expired' : 'revoked' )
					);
					++$cleared;
				}
			}
		);
		Web_Push::purge_orphaned();
		return array( 'cleared' => $cleared );
	}

	/** Revoke all devices bound to a participant after deactivation or departure. */
	public static function revoke_participant_devices( string $participant_id ): void {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		$now            = Input::now();
		$result         = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %s, updated_at = %s WHERE participant_id = %s AND revoked_at IS NULL',
				Tables::name( 'mobile_devices' ),
				$now,
				$now,
				$participant_id
			)
		);
		if ( false === $result ) {
			throw new \RuntimeException( 'Participant mobile devices could not be revoked.' );
		}
		Web_Push::purge_orphaned();
	}

	/** Revoke all administrator pairings and devices after an access-state change. */
	public static function revoke_user_devices( int $user_id ): void {
		global $wpdb;
		if ( $user_id < 1 ) {
			return;
		}
		$now = Input::now();
		Db::transaction(
			static function () use ( $wpdb, $user_id, $now ): void {
				Db::assert_write(
					$wpdb->query(
						$wpdb->prepare(
							'UPDATE %i SET revoked_at = %s WHERE (wp_user_id = %d OR created_by = %d) AND consumed_at IS NULL AND revoked_at IS NULL',
							Tables::name( 'mobile_pairing_grants' ),
							$now,
							$user_id,
							$user_id
						)
					),
					'Administrator mobile pairings could not be revoked.'
				);
				Db::assert_write(
					$wpdb->query(
						$wpdb->prepare(
							'UPDATE %i SET revoked_at = %s, updated_at = %s WHERE wp_user_id = %d AND revoked_at IS NULL',
							Tables::name( 'mobile_devices' ),
							$now,
							$now,
							$user_id
						)
					),
					'Administrator mobile devices could not be revoked.'
				);
			}
		);
		Web_Push::purge_orphaned();
	}

	/**
	 * Revoke only administrator grants/devices after an identity-link change.
	 *
	 * Participant grants issued by the same operator remain valid because their
	 * target identity is independent from the operator's own account link.
	 */
	public static function revoke_admin_user_devices( int $user_id ): void {
		global $wpdb;
		if ( $user_id < 1 ) {
			return;
		}
		$now                   = Input::now();
		$territory_only_scopes = implode( ' ', self::GROUP_OVERSEER_DEVICE_SCOPES );
		Db::transaction(
			static function () use ( $wpdb, $user_id, $now, $territory_only_scopes ): void {
				Db::assert_write(
					$wpdb->query(
						$wpdb->prepare(
							"UPDATE %i SET revoked_at = %s
							 WHERE mode = 'admin' AND wp_user_id = %d
							 AND (scopes IS NULL OR scopes <> %s)
							 AND consumed_at IS NULL AND revoked_at IS NULL",
							Tables::name( 'mobile_pairing_grants' ),
							$now,
							$user_id,
							$territory_only_scopes
						)
					),
					'Administrator mobile pairings could not be revoked after the participant link changed.'
				);
				Db::assert_write(
					$wpdb->query(
						$wpdb->prepare(
							"UPDATE %i SET revoked_at = %s, updated_at = %s
							 WHERE mode = 'admin' AND wp_user_id = %d
							 AND (scopes IS NULL OR scopes <> %s) AND revoked_at IS NULL",
							Tables::name( 'mobile_devices' ),
							$now,
							$now,
							$user_id,
							$territory_only_scopes
						)
					),
					'Administrator mobile devices could not be revoked after the participant link changed.'
				);
			}
		);
		Web_Push::purge_orphaned();
	}

	/** Best-effort lifecycle hook that must not break WordPress logout/reset. */
	private static function revoke_after_identity_change( int $user_id, string $reason ): void {
		try {
			self::revoke_user_devices( $user_id );
		} catch ( \Throwable $error ) {
			do_action( 'clm_overseer_internal_error', 'mobile_identity_revocation', $reason );
		}
	}

	/** Remove short-lived device material when an unreferenced participant is deleted. */
	public static function delete_participant_device_data( string $participant_id ): void {
		global $wpdb;
		$participant_id = Input::id( $participant_id, 'participantId' );
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'DELETE n FROM %i n INNER JOIN %i d ON d.id = n.device_id WHERE d.participant_id = %s',
					Tables::name( 'mobile_request_nonces' ),
					Tables::name( 'mobile_devices' ),
					$participant_id
				)
			),
			'Participant mobile replay state could not be removed.'
		);
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'DELETE r FROM %i r INNER JOIN %i d ON d.id = r.device_id WHERE d.participant_id = %s',
					Tables::name( 'mobile_refresh_tokens' ),
					Tables::name( 'mobile_devices' ),
					$participant_id
				)
			),
			'Participant mobile refresh history could not be removed.'
		);
		Db::assert_write( $wpdb->delete( Tables::name( 'mobile_pairing_grants' ), array( 'participant_id' => $participant_id ) ), 'Participant mobile pairings could not be removed.' );
		Db::assert_write( $wpdb->delete( Tables::name( 'mobile_devices' ), array( 'participant_id' => $participant_id ) ), 'Participant mobile devices could not be removed.' );
		Web_Push::purge_orphaned();
	}

	/**
	 * Exchange a pairing secret for device-bound access and refresh credentials.
	 *
	 * @param array<string,mixed> $input Enrollment request.
	 * @return array<string,mixed>
	 */
	public static function pair( array $input, ?\WP_REST_Request $request = null ): array {
		$key         = self::failure_key( 'pair' );
		$reservation = self::reserve_failure_budget( $key, self::PAIR_FAILURE_LIMIT );
		if ( null === $reservation ) {
			self::audit_failure( 'mobile.pairing.throttled', 'pairing_exchange', $key, 429, 'rate_limited' );
			throw new Domain_Error( 'Too many pairing attempts. Wait before trying again.', 429, 'rate_limited' );
		}
		$overflow_key         = self::failure_key( 'pair-short-overflow' );
		$overflow_reservation = null;
		if ( false === $reservation ) {
			// A full allowance still lets a real code through (a congregation can
			// share one address). A long 256-bit code is always checked; a short
			// 60-bit web code is checked only while the source's second, larger
			// ceiling has room, so guessing stays bounded. See the guessing bound
			// in docs/PRIVACY-SECURITY.md.
			$pairing_code = self::pairing_code_or_null( $input['pairingCode'] ?? null );
			if ( null !== $pairing_code && self::is_short_pairing_code( $pairing_code ) ) {
				$overflow_reservation = self::reserve_rolling_budget( $overflow_key, self::PAIR_SHORT_CODE_OVERFLOW_LIMIT );
				if ( ! is_string( $overflow_reservation ) ) {
					$pairing_code = null;
				}
			}
			if ( null === $pairing_code || ! self::pairing_grant_is_available( $pairing_code ) ) {
				self::audit_failure( 'mobile.pairing.throttled', 'pairing_exchange', $key, 429, 'rate_limited' );
				throw new Domain_Error( 'Too many pairing attempts. Wait before trying again.', 429, 'rate_limited' );
			}
		}
		try {
			$response = self::pair_unchecked( $input, $request );
			if ( is_string( $reservation ) ) {
				self::release_failure_reservation( $key, $reservation, self::PAIR_FAILURE_LIMIT );
			}
			if ( is_string( $overflow_reservation ) ) {
				self::release_failure_reservation( $overflow_key, $overflow_reservation, self::PAIR_SHORT_CODE_OVERFLOW_LIMIT );
			}
			return $response;
		} catch ( Domain_Error $error ) {
			self::audit_failure( 'mobile.pairing.failed', 'pairing_exchange', $key, $error->status(), $error->error_code() );
			throw $error;
		} catch ( \Throwable $error ) {
			self::audit_failure( 'mobile.pairing.failed', 'pairing_exchange', $key, 500, 'internal_error' );
			throw $error;
		}
	}

	/**
	 * Perform a pairing exchange after public-endpoint abuse controls pass.
	 *
	 * @param array<string,mixed> $input Enrollment request.
	 * @return array<string,mixed> Device credentials and granted scopes.
	 */
	private static function pair_unchecked( array $input, ?\WP_REST_Request $request ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'pairingCode', 'pairingVersion', 'mode', 'publicKey', 'deviceName', 'platform', 'appVersion' ), 'pairing request' );
		if (
			! array_key_exists( 'pairingVersion', $input )
			|| 2 !== $input['pairingVersion']
			|| ! array_key_exists( 'mode', $input )
		) {
			throw new Domain_Error( 'Update the app before using this pairing code.', 426, 'mobile_client_update_required' );
		}
		$expected_mode = Input::enum( $input['mode'], array( 'participant', 'admin' ), 'mode' );
		$pairing_code  = self::pairing_code_or_null( $input['pairingCode'] ?? null );
		if ( null === $pairing_code ) {
			throw new Domain_Error( 'Invalid pairingCode.', 401, 'invalid_pairing' );
		}
		$public_key  = self::public_key( $input['publicKey'] ?? '' );
		$device_name = Input::text( $input['deviceName'] ?? '', 120, 'deviceName', true );
		$platform    = Input::enum( $input['platform'] ?? '', array( 'android', 'web' ), 'platform' );
		$app_version = Input::text( $input['appVersion'] ?? '', 40, 'appVersion', true );
		if ( 'web' === $platform ) {
			self::assert_web_request_same_origin( $request, true, true );
		}
		$device_id   = Input::uuid();
		$access      = self::random_token();
		$refresh     = self::random_token();
		$now         = Input::now();
		$access_end  = gmdate( 'Y-m-d H:i:s', time() + self::ACCESS_TTL );
		$refresh_end = self::LOGIN_NEVER_EXPIRES;

		$grant = Db::transaction(
			static function () use ( $wpdb, $pairing_code, $expected_mode, $public_key, $device_name, $platform, $app_version, $device_id, $access, $refresh, $now, $access_end, $refresh_end ): array {
				$grant = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT * FROM %i WHERE token_hash = %s FOR UPDATE',
						Tables::name( 'mobile_pairing_grants' ),
						Crypto::token_hash( $pairing_code, 'mobile.pairing' )
					),
					ARRAY_A
				);
				if ( ! is_array( $grant ) || ! empty( $grant['revoked_at'] ) || ! empty( $grant['consumed_at'] ) || (string) $grant['expires_at'] < $now ) {
					throw new Domain_Error( 'The pairing code is invalid or expired.', 401, 'invalid_pairing' );
				}
				$resolved_scopes = self::assert_pairing_grant_contract( $grant, $expected_mode, $platform );
				$grant['scopes'] = implode( ' ', $resolved_scopes );
				$source          = (string) ( $grant['source'] ?? 'code' );
				$connect_link    = 'link' === $source;
				// Connect links and codes made since plugin 0.1.220 outlive the
				// issuer's browser session and are bound to the issuer's account;
				// a code made before needs its issuer's browser session to be live.
				if (
					$connect_link || self::ACCOUNT_CODE_SOURCE === $source
						? ! self::issuer_account_is_valid( $grant )
						: ! self::issuer_session_is_active( (int) $grant['created_by'], $grant['issuer_session_hash'] ?? null )
				) {
					throw new Domain_Error( 'The pairing code is invalid or expired.', 401, 'invalid_pairing' );
				}
				self::assert_grant_target_active( $grant );
				$inserted = $wpdb->insert(
					Tables::name( 'mobile_devices' ),
					array(
						'id'                     => $device_id,
						'participant_id'         => $grant['participant_id'],
						'wp_user_id'             => $grant['wp_user_id'],
						'issuer_session_hash'    => $grant['issuer_session_hash'],
						'mode'                   => $grant['mode'],
						'scopes'                 => $grant['scopes'],
						'public_key_der'         => $public_key,
						'public_key_fingerprint' => hash( 'sha256', self::base64_der_decode( $public_key ) ),
						'access_token_hash'      => Crypto::token_hash( $access, 'mobile.access' ),
						'access_expires_at'      => $access_end,
						'refresh_token_hash'     => Crypto::token_hash( $refresh, 'mobile.refresh' ),
						'refresh_expires_at'     => $refresh_end,
						'device_name'            => $device_name,
						'platform'               => $platform,
						'app_version'            => $app_version,
						'created_by'             => (int) $grant['created_by'],
						'created_at'             => $now,
						'updated_at'             => $now,
					)
				);
				if ( false === $inserted ) {
					if ( Db::is_duplicate_error( (string) $wpdb->last_error ) ) {
						throw new Domain_Error( 'This device key is already paired. Create a new device key before pairing again.', 409, 'device_already_paired' );
					}
					throw new \RuntimeException( 'The mobile device could not be paired.' );
				}
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'mobile_pairing_grants' ),
						array(
							'consumed_at'           => $now,
							'consumed_by_device_id' => $device_id,
						),
						array( 'id' => $grant['id'] )
					)
				);
				if ( false === Audit::log(
					'mobile.device.paired',
					'mobile_device',
					$device_id,
					null,
					'success',
					array(
						'kind'  => (string) $grant['mode'],
						'count' => count( $resolved_scopes ),
					),
					(int) $grant['created_by']
				) ) {
					throw new \RuntimeException( 'The security audit trail is unavailable.' );
				}
				// The participant's group, as on the create and revoke entries.
				$link_group = $connect_link ? (int) $wpdb->get_var(
					$wpdb->prepare( 'SELECT group_id FROM %i WHERE id = %s', Tables::name( 'participants' ), (string) ( $grant['participant_id'] ?? '' ) )
				) : 0;
				// A link or a phone-made web code, a publisher's or (since plugin
				// 0.1.230) an administrator's; the grant contract above already
				// verified its mode and platform. The entry names the app that used
				// it, so a publisher's link made as "android" may be used as "web".
				if ( $connect_link && false === Audit::log(
					'mobile.connect_link.redeem',
					'mobile_pairing',
					(string) $grant['id'],
					$link_group > 0 ? $link_group : null,
					'success',
					array( 'kind' => self::connect_link_kind( $grant, $platform ) ),
					(int) $grant['created_by']
				) ) {
					throw new \RuntimeException( 'The security audit trail is unavailable.' );
				}
				return $grant;
			}
		);

		return self::credential_response( $device_id, $access, $refresh, $access_end, $refresh_end, (string) $grant['mode'], self::scopes( (string) $grant['scopes'] ) );
	}

	/**
	 * Rotate access and refresh credentials after a signed refresh request.
	 *
	 * @return array<string,mixed>
	 */
	public static function refresh(): array {
		global $wpdb;
		$device   = self::require_device();
		$old_hash = (string) $device['refresh_token_hash'];
		// A recovery renewal presents the previous token; the unused current
		// one is retired in its place and the previous one stays recoverable.
		$presented   = self::$refresh_recovery_hash ?? $old_hash;
		$recovering  = null !== self::$refresh_recovery_hash;
		$access      = self::random_token();
		$refresh     = self::random_token();
		$now         = Input::now();
		$access_end  = gmdate( 'Y-m-d H:i:s', time() + self::ACCESS_TTL );
		$refresh_end = self::LOGIN_NEVER_EXPIRES;
		try {
			$reuse_detected = Db::transaction(
				static function () use ( $wpdb, $device, $old_hash, $presented, $recovering, $access, $refresh, $now, $access_end, $refresh_end ): bool {
					Db::clear_error();
					$current = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s FOR UPDATE', Tables::name( 'mobile_devices' ), $device['id'] ), ARRAY_A );
					self::require_auth_read();
					if ( ! is_array( $current ) || ! empty( $current['revoked_at'] ) || (string) $current['refresh_expires_at'] < $now ) {
						throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
					}
					// Recheck the recovery under the row lock: the new login may have
					// been used, or another renewal may have won, since authentication.
					if ( $recovering && ! self::refresh_recovery_open( $current, $presented, $now ) ) {
						self::revoke_refresh_reuse( $current, $now );
						return true;
					}
					if ( ! hash_equals( $old_hash, (string) $current['refresh_token_hash'] ) ) {
						// A phone that waited too long for its first renewal sends it
						// again, and the first one was stored just now. Nobody has
						// used that login yet, so the next try is an ordinary recovery.
						// Not "not rotated": the apps read that as proof that their
						// token is still the current one.
						if ( self::refresh_recovery_open( $current, $presented, $now ) ) {
							throw new Domain_Error(
								'Another renewal of this login was just stored. Wait a moment, then try again.',
								503,
								'mobile_auth_unavailable'
							);
						}
						Db::clear_error();
						$retired_expiry = $wpdb->get_var(
							$wpdb->prepare(
								'SELECT expires_at FROM %i WHERE token_hash = %s AND device_id = %s',
								Tables::name( 'mobile_refresh_tokens' ),
								$old_hash,
								$device['id']
							)
						);
						self::require_auth_read();
						if ( ! is_string( $retired_expiry ) || '' === $retired_expiry ) {
							throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
						}
						// A second request can authenticate immediately before another
						// request rotates the same one-use credential. Recheck under the
						// device-row lock and revoke the winning family before returning.
						self::revoke_refresh_reuse( $current, $now );
						return true;
					}
					$retired = $wpdb->insert(
						Tables::name( 'mobile_refresh_tokens' ),
						array(
							'token_hash' => $old_hash,
							'device_id'  => $device['id'],
							'expires_at' => gmdate( 'Y-m-d H:i:s', time() + self::RETIRED_REFRESH_RETENTION ),
							'retired_at' => $now,
						)
					);
					// The token is still the current one, so a row that is there
					// already comes from a renewal that a dropped connection cut in
					// half. It must not stop every renewal after it.
					if ( false !== $retired || ! Db::last_error_is_duplicate() ) {
						Db::assert_write( $retired, 'The prior mobile refresh credential could not be retired.' );
					}
					// Until the new login is first used, the token this renewal was
					// made with may renew once more (see authenticate()). Like the
					// login, that has no time limit: a phone that lost the answer and
					// then lay unused for months still renews. A recovery renewal
					// keeps the window it was given instead of opening a new one.
					$recovery_until = $recovering
						? (string) $current['refresh_recovery_until']
						: self::LOGIN_NEVER_EXPIRES;
					Db::assert_write(
						$wpdb->update(
							Tables::name( 'mobile_devices' ),
							array(
								'access_token_hash'      => Crypto::token_hash( $access, 'mobile.access' ),
								'access_expires_at'      => $access_end,
								'refresh_token_hash'     => Crypto::token_hash( $refresh, 'mobile.refresh' ),
								'refresh_expires_at'     => $refresh_end,
								'previous_refresh_token_hash' => $presented,
								'refresh_recovery_until' => $recovery_until,
								'updated_at'             => $now,
							),
							array( 'id' => $device['id'] )
						)
					);
					if ( $recovering ) {
						Security::require_audit( 'mobile.refresh.recovered', 'mobile_device', (string) $device['id'], null );
					}
					return false;
				}
			);
		} catch ( Transaction_State_Uncertain $error ) {
			throw $error;
		} catch ( Domain_Error $error ) {
			throw $error;
		} catch ( \Throwable $error ) {
			if ( self::refresh_credential_remains_current( (string) $device['id'], $old_hash, $now ) ) {
				do_action( 'clm_overseer_internal_error', 'mobile_refresh_not_rotated', get_class( $error ) );
				throw new Domain_Error(
					'The server did not rotate this refresh credential. Wait briefly, then try again.',
					503,
					'mobile_refresh_not_rotated'
				);
			}
			throw $error;
		}
		if ( $reuse_detected ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		$scopes = self::maybe_upgrade_device_scopes_on_refresh( $device );
		return self::credential_response( (string) $device['id'], $access, $refresh, $access_end, $refresh_end, (string) $device['mode'], $scopes );
	}

	/**
	 * Additively widen stored device scopes when current authority allows more.
	 *
	 * The device keeps its P-256 key: only the server-derived scope set grows,
	 * and only when every stored scope is still granted plus at least one new
	 * scope is now available. Shrinks never apply silently; the per-request
	 * capability recheck fails closed and the device shows inactive until the
	 * operator re-pairs. Upgrades are audited without tokens or names.
	 *
	 * @param array<string,mixed> $device Authenticated device row (pre-rotation read).
	 * @return list<string> Scopes to return for the rotated credential.
	 */
	private static function maybe_upgrade_device_scopes_on_refresh( array $device ): array {
		global $wpdb;
		$stored = self::scopes( (string) ( $device['scopes'] ?? '' ) );
		if ( 'admin' !== (string) ( $device['mode'] ?? '' ) ) {
			return $stored;
		}
		$user_id = (int) ( $device['wp_user_id'] ?? 0 );
		if ( $user_id < 1 ) {
			return $stored;
		}
		$status_context = array(
			'active_groups' => null,
			'admin_users'   => array(),
			'admin_targets' => array(),
		);
		try {
			$status_context['admin_users'][ $user_id ] = self::admin_device_user_state( $user_id, $status_context );
		} catch ( \Throwable ) {
			return $stored;
		}
		$user_state = $status_context['admin_users'][ $user_id ];
		if ( true !== $user_state['valid'] ) {
			return $stored;
		}
		$available = $user_state['available_scopes'];
		if ( array() === array_diff( $stored, $available ) && array() !== array_diff( $available, $stored ) ) {
			$candidate                = $device;
			$candidate['scopes']      = implode( ' ', $available );
			$stored_participant_id    = empty( $device['participant_id'] ) ? null : (string) $device['participant_id'];
			$candidate_participant_id = $stored_participant_id;
			// A device paired before its account link can only gain
			// `assignments:self` together with the current active link, adopted
			// atomically here. The adoption gate re-verifies the live link, so
			// changed, removed, or inactive links still fail closed.
			if ( null === $stored_participant_id && in_array( 'assignments:self', $available, true ) ) {
				$link = $user_state['link'];
				if ( ! is_array( $link ) || true !== ( $link['active'] ?? null ) ) {
					return $stored;
				}
				$link_participant_id = (string) ( $link['participantId'] ?? '' );
				if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $link_participant_id )
					|| true !== User_Links::admin_binding_state( $user_id, $link_participant_id )['matches'] ) {
					return $stored;
				}
				$candidate_participant_id    = $link_participant_id;
				$candidate['participant_id'] = $link_participant_id;
			}
			if ( ! self::binding_contract_is_valid( $candidate, 'admin', (string) ( $device['platform'] ?? '' ), $available ) ) {
				return $stored;
			}
			$now = Input::now();
			try {
				Db::transaction(
					static function () use ( $wpdb, $device, $available, $now, $candidate_participant_id ): void {
						Db::assert_write(
							$wpdb->update(
								Tables::name( 'mobile_devices' ),
								array(
									'scopes'         => implode( ' ', $available ),
									'participant_id' => $candidate_participant_id,
									'updated_at'     => $now,
								),
								array( 'id' => $device['id'] )
							)
						);
						if ( false === Audit::log( 'mobile.device.scopes_upgraded', 'mobile_device', (string) $device['id'], null, 'success', array(), (int) $device['wp_user_id'] ) ) {
							throw new \RuntimeException( 'The security audit trail is unavailable.' );
						}
					}
				);
			} catch ( \Throwable ) {
				return $stored;
			}
			return $available;
		}
		return $stored;
	}

	/**
	 * Prove that a failed refresh transaction left its one-use token current.
	 *
	 * A generic 5xx remains rotation-ambiguous. Only this post-failure
	 * authoritative row check permits clients to clear their durable refresh
	 * journal and retry the existing token.
	 */
	private static function refresh_credential_remains_current( string $device_id, string $old_hash, string $now ): bool {
		global $wpdb;
		Db::clear_error();
		$current = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT refresh_token_hash, refresh_expires_at, revoked_at FROM %i WHERE id = %s',
				Tables::name( 'mobile_devices' ),
				$device_id
			),
			ARRAY_A
		);
		return ! Db::has_error()
			&& is_array( $current )
			&& empty( $current['revoked_at'] )
			&& (string) ( $current['refresh_expires_at'] ?? '' ) >= $now
			&& hash_equals( $old_hash, (string) ( $current['refresh_token_hash'] ?? '' ) );
	}

	/** Revoke the currently authenticated device. */
	public static function disconnect(): void {
		global $wpdb;
		$device = self::require_device();
		$now    = Input::now();
		Db::transaction(
			static function () use ( $wpdb, $device, $now ): void {
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'mobile_devices' ),
						array(
							'revoked_at' => $now,
							'updated_at' => $now,
						),
						array( 'id' => $device['id'] )
					)
				);
				if ( false === Audit::log( 'mobile.device.disconnect', 'mobile_device', (string) $device['id'], null, 'success', array(), empty( $device['wp_user_id'] ) ? null : (int) $device['wp_user_id'] ) ) {
					throw new \RuntimeException( 'The security audit trail is unavailable.' );
				}
			}
		);
		Web_Push::delete_subscription( (string) $device['id'], false );
		self::clear_inbox_check_token( (string) $device['id'] );
	}

	/**
	 * Return the least identifying useful description of the current binding.
	 *
	 * @return array<string,mixed>
	 */
	public static function me(): array {
		global $wpdb;
		$device   = self::require_device();
		$identity = array(
			'participantId' => null,
			'displayName'   => null,
		);
		if ( ! empty( $device['participant_id'] ) ) {
			Db::clear_error();
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, first_name, last_name FROM %i WHERE id = %s', Tables::name( 'participants' ), $device['participant_id'] ), ARRAY_A );
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The linked mobile participant could not be read safely.' );
			}
			if ( is_array( $row ) ) {
				$identity = array(
					'participantId' => (string) $row['id'],
					'displayName'   => trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] ),
				);
			}
		}
		try {
			$can_view_attendance = self::device_can_read_attendance( $device );
			$can_edit_attendance = self::device_can_write_attendance( $device );
			$attendance_entry    = ! $can_view_attendance && ! $can_edit_attendance && self::device_is_attendant( $device );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_me', 'attendance_access_unreadable' );
			$can_view_attendance = false;
			$can_edit_attendance = false;
			$attendance_entry    = false;
		}
		try {
			$can_manage_shepherding = self::device_can_manage_shepherding( $device );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_me', 'shepherding_access_unreadable' );
			$can_manage_shepherding = false;
		}
		$answer = array(
			'deviceId'             => (string) $device['id'],
			'mode'                 => (string) $device['mode'],
			'scopes'               => self::scopes( (string) $device['scopes'] ),
			'participant'          => $identity,
			'accessExpiresAt'      => (string) $device['access_expires_at'],
			'refreshExpiresAt'     => (string) $device['refresh_expires_at'],
			'wpRole'               => self::mobile_display_role_slug(),
			'wpRoleLabel'          => self::mobile_display_role_label(),
			'isAdministrator'      => self::mobile_is_administrator(),
			'canViewAttendance'    => $can_view_attendance,
			'canEditAttendance'    => $can_edit_attendance,
			'canManageShepherding' => $can_manage_shepherding,
		);
		// Only for a hall attendant or sound operator without the fuller access
		// above (since plugin 0.1.307): the days whose counts they may enter.
		// The two flags stay false for them, because an app from before that
		// version would show a screen that saves only totals.
		if ( $attendance_entry ) {
			$answer['attendanceEntry'] = Meeting_Attendance::entry_window();
		}
		// Only on a publisher connection whose publisher leads a group (since plugin 0.1.226).
		$group_leader = self::group_leader_profile( $device );
		if ( null !== $group_leader ) {
			$answer['groupLeader'] = $group_leader;
		}
		// Only while the congregation's privacy notice is on and this device's
		// person has not confirmed reading its current revision (since plugin
		// 0.1.239). Left out otherwise, never null. A notice that cannot be
		// read is left out too: it must never stop the app from loading.
		try {
			$privacy_notice = Privacy_Notice::pending_for_participant( (string) ( $identity['participantId'] ?? '' ) );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_me', 'privacy_notice_unreadable' );
			$privacy_notice = null;
		}
		if ( null !== $privacy_notice ) {
			$answer['privacyNotice'] = $privacy_notice;
		}
		// Only while a congregation-wide emergency info request is on and this
		// family has not saved or confirmed since it was asked (since plugin
		// 0.1.336). Left out otherwise, never null, and also when it cannot
		// be read, as the notice above.
		try {
			$emergency_request = Emergency_Info_Request::pending_for_participant( (string) ( $identity['participantId'] ?? '' ) );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_me', 'emergency_info_request_unreadable' );
			$emergency_request = null;
		}
		if ( null !== $emergency_request ) {
			$answer['emergencyInfoRequest'] = $emergency_request;
		}
		// `pioneerHours` only for a current regular pioneer (since plugin
		// 0.1.240): the apps then show "Pioneer hours". `pioneerHoursAuxiliary`
		// (since plugin 0.1.269) only for a publisher who is not a pioneer and
		// has an approved auxiliary pioneer month, or a month that still holds
		// their own time, in this or the previous service year. It is a key of
		// its own because apps from before 0.1.269 show the regular pioneer's
		// log whenever they see `pioneerHours` and cannot read the auxiliary
		// answer. `pioneerHoursTotals` (since schema 1.0.86) only for a special
		// pioneer or a field missionary, for the same reason: their answer has
		// no goal. Never two of them; each is left out otherwise, never false,
		// and left out when it cannot be read; GET /pioneer-hours checks again.
		try {
			$pioneer_hours = Pioneer_Hours::access_mode( (string) ( $identity['participantId'] ?? '' ) );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_me', 'pioneer_hours_unreadable' );
			$pioneer_hours = null;
		}
		if ( 'regular' === $pioneer_hours ) {
			$answer['pioneerHours'] = true;
		} elseif ( 'auxiliary' === $pioneer_hours ) {
			$answer['pioneerHoursAuxiliary'] = true;
		} elseif ( 'totals' === $pioneer_hours ) {
			$answer['pioneerHoursTotals'] = true;
		}
		// Active publishers can view, request, and return personal S-12 territory cards (since plugin 0.1.290).
		if ( '' !== (string) ( $identity['participantId'] ?? '' ) && Territories::personal_territories_in_use() ) {
			$answer['personalTerritories'] = true;
		}
		// Only for a current publisher approved for public witnessing (since plugin
		// 0.1.308): the apps then show it. Left out otherwise, never false, and
		// left out when it cannot be read; GET /public-witnessing checks again.
		if ( '' !== (string) ( $identity['participantId'] ?? '' ) ) {
			try {
				if ( Public_Witnessing::is_participant_approved( (string) $identity['participantId'] ) ) {
					$answer['publicWitnessing'] = true;
				}
			} catch ( \Throwable ) {
				do_action( 'clm_overseer_internal_error', 'mobile_me', 'public_witnessing_unreadable' );
			}
		}
		// Only when the device's publisher is on a maintenance task card or manages
		// maintenance (KHC, Assistant, Coordinator, Secretary). Omitted otherwise.
		try {
			if ( Maintenance::has_mobile_access( $device ) ) {
				$answer['maintenance'] = true;
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_me', 'maintenance_unreadable' );
		}
		// Only on an administrator device whose account answers auxiliary
		// pioneer applications (since plugin 0.1.240): the apps then show
		// Requests with that section. Left out otherwise, never false.
		if ( self::device_decides_auxiliary_pioneer_or_false( $device ) ) {
			$answer['canDecideAuxiliaryPioneer'] = true;
		}
		return $answer;
	}

	/**
	 * Record that this device's person has read the privacy notice.
	 *
	 * Any connected device may send it; a device with no person is refused.
	 *
	 * @param array<string,mixed> $input Exactly `revision`.
	 * @return array{acknowledged:true,revision:int}
	 */
	public static function acknowledge_privacy_notice( array $input ): array {
		return self::as_connected_device( static fn(): array => Privacy_Notice::acknowledge( self::require_device(), $input ) );
	}

	/**
	 * What a group overseer's or assistant's publisher connection may do with
	 * his group's field-service reports (since plugin 0.1.226), read live.
	 *
	 * Null (so `groupLeader` is left out of GET /me, never null or empty)
	 * when the publisher leads no group and on every administrator device.
	 * When leadership cannot be read, GET /me fails with 500 like the
	 * field-service routes: an answer without `groupLeader` would tell the
	 * apps he no longer leads, and they would drop the group section and the
	 * reports he typed. The apps show the group's reports only while it is
	 * there; the server checks again on every field-service request.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 * @return array{groups:list<array{id:int,label:string,role:string}>,canReadReports:bool,canEnterMissingReports:bool}|null
	 * @throws \RuntimeException When leadership cannot be read.
	 */
	private static function group_leader_profile( array $device ): ?array {
		$groups = self::device_led_groups( $device );
		if ( array() === $groups ) {
			return null;
		}
		return array(
			'groups'                 => $groups,
			'canReadReports'         => true,
			'canEnterMissingReports' => true,
		);
	}

	/**
	 * Return the current device owner's plugin role slug for display only.
	 *
	 * Authorization still uses capabilities and scopes; this value only lets
	 * native apps label Coordinator / Service Overseer / Secretary /
	 * Group Overseer instead of a generic administrator string. Participant
	 * devices always receive null: their requests never replace the ambient
	 * WordPress user, so reading roles there could leak another account.
	 *
	 * @return string|null Plugin role slug, or null for participant devices.
	 */
	private static function mobile_display_role_slug(): ?string {
		if ( ! self::mobile_device_is_admin() ) {
			return null;
		}
		$user = wp_get_current_user();
		return $user instanceof \WP_User ? self::role_slug_for_user( $user ) : null;
	}

	/** First Congregation Assistant role held by one explicit account. */
	private static function role_slug_for_user( \WP_User $user ): ?string {
		foreach ( Capabilities::plugin_roles() as $role ) {
			if ( in_array( $role, array_map( 'strval', $user->roles ), true ) ) {
				return $role;
			}
		}
		return null;
	}

	/**
	 * Return the translated display label for the current device owner's role.
	 *
	 * @return string|null Translated role label, or null when unavailable.
	 */
	private static function mobile_display_role_label(): ?string {
		return self::mobile_device_is_admin() ? self::role_label( self::mobile_display_role_slug() ) : null;
	}

	/** Translated label for one Congregation Assistant role slug. */
	private static function role_label( ?string $slug ): ?string {
		return match ( $slug ) {
			Capabilities::ROLE_COORDINATOR => __( 'Coordinator', 'clm-overseer-suite' ),
			Capabilities::ROLE_SERVICE_OVERSEER => __( 'Service Overseer', 'clm-overseer-suite' ),
			Capabilities::ROLE_SECRETARY => __( 'Secretary', 'clm-overseer-suite' ),
			Capabilities::ROLE_GROUP_OVERSEER => __( 'Group Overseer', 'clm-overseer-suite' ),
			default => null,
		};
	}

	/**
	 * Whether the authenticated device is an administrator binding.
	 *
	 * The me() endpoint runs after permission() installs the signed-device
	 * row, so this reflects the device's own mode rather than any ambient
	 * cookie user.
	 */
	private static function mobile_device_is_admin(): bool {
		$device = self::$device;
		return is_array( $device ) && 'admin' === (string) ( $device['mode'] ?? '' );
	}

	/**
	 * Whether the current device owner holds WordPress Administrator recovery.
	 */
	private static function mobile_is_administrator(): bool {
		if ( ! self::mobile_device_is_admin() ) {
			return false;
		}
		$user = wp_get_current_user();
		if ( ! $user instanceof \WP_User ) {
			return false;
		}
		return in_array( 'administrator', array_map( 'strval', $user->roles ), true );
	}

	/**
	 * Return the current device's read-only territory-card portfolio.
	 *
	 * @return array{contractVersion:int,congregationName:string,accessMode:string,cards:list<array<string,mixed>>}
	 */
	public static function territory_cards(): array {
		$device            = self::require_device();
		$context           = self::territory_card_access_context( $device );
		$cards             = Territory_Map_Cards::mobile_cards( $context['accessMode'], $context['groupIds'] );
		$congregation_name = Congregation_Profile::congregation_name();
		Security::require_audit(
			'mobile.territory_cards.list',
			'mobile_device',
			(string) $device['id'],
			null,
			'success',
			array(
				'access_mode' => $context['accessMode'],
				'card_count'  => count( $cards ),
			)
		);
		return array(
			'contractVersion'  => 1,
			'congregationName' => $congregation_name,
			'accessMode'       => $context['accessMode'],
			'groups'           => self::mobile_group_labels( $context['groupIds'] ),
			'cards'            => $cards,
		);
	}

	/**
	 * Resolve active group labels for mobile group pickers.
	 *
	 * Only labels cross the boundary; every write still rechecks the
	 * authoritative group scope server-side.
	 *
	 * @param list<int> $group_ids Authoritative group identifiers.
	 * @return list<array{id:int,label:string}>
	 */
	private static function mobile_group_labels( array $group_ids ): array {
		return Groups::active_labels( $group_ids );
	}

	/**
	 * Return one metadata-only territory card after a fresh allocation query.
	 *
	 * @return array<string,mixed>
	 */
	public static function territory_card( string $territory_id ): array {
		$device       = self::require_device();
		$context      = self::territory_card_access_context( $device );
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$card         = Territory_Map_Cards::mobile_card( $territory_id, $context['accessMode'], $context['groupIds'] );
		Security::require_audit(
			'mobile.territory_card.reveal',
			'territory',
			$territory_id,
			null,
			'success',
			array(
				'access_mode' => $context['accessMode'],
				'available'   => null !== $card['mapCard'],
			)
		);
		return $card;
	}

	/**
	 * Prepare one raw no-store JPEG response after fresh role and allocation checks.
	 *
	 * @return \WP_REST_Response Response served by remove_mobile_cors_headers().
	 */
	public static function territory_card_preview( string $territory_id ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		$context                     = self::territory_card_access_context( $device );
		$territory_id                = Input::id( $territory_id, 'territoryId' );
		$preview                     = Territory_Map_Cards::mobile_card_preview( $territory_id, $context['accessMode'], $context['groupIds'] );
		Security::require_audit(
			'mobile.territory_card.preview',
			'territory_map_card',
			$territory_id,
			null,
			'success',
			array(
				'access_mode' => $context['accessMode'],
				'byte_size'   => $preview['byteSize'],
				'revision'    => $preview['revision'],
			)
		);
		$response = new \WP_REST_Response( null, 200 );
		$response->header( 'Content-Type', 'image/jpeg' );
		$response->header( 'Content-Length', (string) $preview['byteSize'] );
		$response->header( 'Content-Disposition', 'inline; filename="territory-card-' . $territory_id . '.jpg"' );
		$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'X-CLM-Territory-Revision', $preview['revision'] );
		self::$binary_response       = $preview['bytes'];
		self::$binary_response_owner = $response;
		return $response;
	}

	/**
	 * Return one month of field-service reports for the device's groups.
	 *
	 * Also says which person the phone belongs to and their group, so the
	 * app can open on that group and keep the other groups one tap away.
	 * Without a month and year it returns the latest month whose reports are
	 * due (Self_Reports::latest_due_period(), last month in the
	 * site's time zone), which the staff screens open on; the answer's
	 * `month` and `year` say which month that is. Older apps always send both.
	 * `canManageFieldServiceMeetings` repeats GET /schedule's flag (absent
	 * before plugin 0.1.204, read as false) for the territory-only Group
	 * Overseer phones, which hold field-service:read/write but never read
	 * /schedule; the apps OR the two.
	 * Inactive publishers (Active off, no leave date) with no report for the
	 * month are listed only when the request asks (includeInactive=1, since
	 * plugin 0.1.223): apps before 0.61.0 show no Inactive label and would
	 * show them as ordinary publishers who have not reported.
	 *
	 * Since plugin 0.1.226 a group overseer or assistant overseer reads his
	 * group's month on his ordinary publisher connection (the route also
	 * accepts assignments:self; see group_leader_path()). Then `groups` lists
	 * only the groups he leads, `groupLeaderAccess` is true, and each row's
	 * `canEdit` is true only where no report is saved, in last month or this
	 * month (site time); every row of any other month is read-only. On the administrator
	 * path every row's `canEdit` is true (the existing rules still apply when
	 * saving). Older apps ignore both keys. `canRemind` (since plugin 0.1.333) is on
	 * the rows remind_field_service() can remind, and only there.
	 *
	 * @param mixed $month_input            Requested calendar month, or null with no year for the latest due month.
	 * @param mixed $year_input             Requested calendar year, or null with no month for the latest due month.
	 * @param mixed $group_input            Optional group filter.
	 * @param mixed $include_inactive_input "1" to add inactive publishers who have not reported.
	 * @return array<string,mixed>
	 */
	public static function field_service( mixed $month_input = null, mixed $year_input = null, mixed $group_input = null, mixed $include_inactive_input = null ): array {
		global $wpdb;
		$device = self::require_device();
		if ( ( null === $month_input || '' === $month_input ) && ( null === $year_input || '' === $year_input ) ) {
			$latest_due = Self_Reports::latest_due_period();
			$month      = $latest_due['month'];
			$year       = $latest_due['year'];
		} else {
			$month = Input::integer( $month_input, 1, 12, 'month' );
			$year  = Input::integer( $year_input, 2000, 2200, 'year' );
		}
		$group_id = null === $group_input || '' === $group_input ? null : Input::integer( $group_input, 1, 65535, 'groupId' );
		$inactive = true === $include_inactive_input || 1 === $include_inactive_input || '1' === $include_inactive_input || 'true' === $include_inactive_input;
		$leader   = self::group_leader_path( $device, self::FIELD_SERVICE_READ_SCOPE );
		if ( null !== $leader ) {
			return Field_Service::as_device_leader(
				(string) $device['id'],
				(string) $device['participant_id'],
				$leader,
				static function () use ( $device, $month, $year, $group_id, $inactive, $leader ): array {
					$reports = Field_Service::list( $month, $year, $group_id, true, null, false, $inactive );
					// He fills in only a report nobody has saved, and only for last month
					// or this month (site time), as a publisher's own app sends.
					$open = Self_Reports::is_open_period( $month, $year );
					foreach ( $reports as $index => $report ) {
						$reports[ $index ]['canEdit'] = $open && null === ( $report['id'] ?? null );
					}
					$reports   = Field_Service::mark_remindable( $reports, $month, $year, (string) $device['participant_id'] );
					$own_group = self::device_participant_group_id( $device );
					return array(
						'month'                         => $month,
						'year'                          => $year,
						'reports'                       => $reports,
						'groups'                        => self::mobile_group_labels( array_keys( $leader ) ),
						'ownParticipantId'              => (string) $device['participant_id'],
						'ownGroupId'                    => $own_group,
						'canManageFieldServiceMeetings' => false,
						'groupLeaderAccess'             => true,
					);
				}
			);
		}
		$reports = Field_Service::list( $month, $year, $group_id, true, null, false, $inactive );
		$reports = array_map( static fn( array $report ): array => $report + array( 'canEdit' => true ), $reports );
		$own_id  = empty( $device['participant_id'] ) ? null : (string) $device['participant_id'];
		$own     = null;
		if ( null !== $own_id ) {
			Db::clear_error();
			$own = $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE id = %s', Tables::name( 'participants' ), $own_id ) );
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The phone\'s publisher could not be read safely.' );
			}
		}
		$reports = Field_Service::mark_remindable( $reports, $month, $year, $own_id );
		$answer  = array(
			'month'            => $month,
			'year'             => $year,
			'reports'          => $reports,
			'groups'           => self::mobile_group_labels( Security::current_user_groups() ),
			'ownParticipantId' => $own_id,
			'ownGroupId'       => null === $own || '' === $own ? null : (int) $own,
		);
		// The same flag as GET /schedule's, for phones that never read /schedule.
		$answer['canManageFieldServiceMeetings'] = self::device_can_manage( $device, self::FIELD_SERVICE_WRITE_SCOPE, Capabilities::MANAGE_FIELD_SERVICE );
		// One sentence for the "Monthly summary (S-1)" card of the whole congregation:
		// the late reports this S-1 also counts, or that it was sent. Left out when
		// there is nothing to say or it cannot be read; the month must still load.
		if ( null === $group_id ) {
			try {
				$branch_report = Branch_Report::card( $month, $year );
			} catch ( \Throwable ) {
				do_action( 'clm_overseer_internal_error', 'field_service', 'branch_report_unreadable' );
				$branch_report = null;
			}
			if ( null !== $branch_report ) {
				$answer['branchReport'] = $branch_report;
			}
		}
		return $answer;
	}

	/**
	 * Prepare one month of saved field-service reports as a printable PDF.
	 *
	 * Same scope as the Field service list (field-service:read) and the same
	 * server-side rule: Field_Service::list() requires the field-service
	 * capability in every group it reads, so a phone sees no more in the PDF
	 * than on its Field service screen. No new device scope exists for this.
	 * A group leader's publisher device (since plugin 0.1.226) gets exactly
	 * the groups he leads, as on his Field service screen.
	 *
	 * @param mixed $month_input Requested calendar month.
	 * @param mixed $year_input  Requested calendar year.
	 * @param mixed $group_input Optional single group; every authorized group when omitted.
	 * @return \WP_REST_Response Response served by remove_mobile_cors_headers().
	 */
	public static function field_service_report_pdf( mixed $month_input = null, mixed $year_input = null, mixed $group_input = null ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		$month                       = Input::integer( $month_input, 1, 12, 'month' );
		$year                        = Input::integer( $year_input, 2000, 2200, 'year' );
		$group_id                    = null === $group_input || '' === $group_input ? null : Input::integer( $group_input, 1, 65535, 'groupId' );
		$leader                      = self::group_leader_path( $device, self::FIELD_SERVICE_READ_SCOPE );
		if ( null !== $leader && null !== $group_id && ! isset( $leader[ $group_id ] ) ) {
			// Refused before the allowance is spent; Field_Service::list() would refuse it too.
			throw new Domain_Error( 'You can only see and fill in reports for a group you lead.', 403, 'group_leader_outside_group' );
		}
		// A multi-page render is far costlier than a JSON read, so it has its own small
		// per-device allowance on top of the general request ceiling.
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device['id'] ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several report PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$build    = static fn(): array => Field_Service_Sheet_Export::build( $month, $year, $group_id, true );
		$export   = null === $leader ? $build() : Field_Service::as_device_leader( (string) $device['id'], (string) $device['participant_id'], $leader, $build );
		$metadata = array(
			'period'       => sprintf( '%04d-%02d', $year, $month ),
			'selection'    => null === $group_id ? 'all' : 'group',
			'record_count' => $export['count'],
			'byte_size'    => strlen( $export['bytes'] ),
		);
		if ( null !== $leader ) {
			$metadata += self::group_leader_audit_metadata( $device, $leader, null === $group_id ? array_keys( $leader ) : array( $group_id ) );
		}
		Security::require_audit(
			'mobile.field_service.report_pdf',
			'field_service_collection',
			hash( 'sha256', sprintf( '%04d-%02d', $year, $month ) . '|' . ( null === $group_id ? 'all' : (string) $group_id ) ),
			$group_id,
			'success',
			$metadata
		);
		return self::pdf_attachment( $export );
	}

	/**
	 * A built PDF as a private, uncached download. The bytes are held back until
	 * remove_mobile_cors_headers() serves them once, for this response only.
	 *
	 * @param array{mime:string,filename:string,bytes:string} $export Built PDF.
	 */
	private static function pdf_attachment( array $export ): \WP_REST_Response {
		$response = new \WP_REST_Response( null, 200 );
		$response->header( 'Content-Type', $export['mime'] );
		$response->header( 'Content-Length', (string) strlen( $export['bytes'] ) );
		$response->header( 'Content-Disposition', 'attachment; filename="' . $export['filename'] . '"' );
		$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		self::$binary_response       = $export['bytes'];
		self::$binary_response_owner = $response;
		return $response;
	}

	/**
	 * Stream a single-page S-89 student assignment slip PDF for an authorized
	 * whole-congregation midweek administrator device.
	 *
	 * @param mixed $month_input     Schedule month (1..12).
	 * @param mixed $year_input      Schedule year (2000..2200).
	 * @param mixed $week_id_input   Meeting week identifier.
	 * @param mixed $part_id_input   Meeting part identifier.
	 * @param mixed $classroom_input Classroom key (`main`, `aux_1`, `aux_2`).
	 * @param mixed $fingerprint_input The `fingerprint` of the slip the phone shows; left out by one without it.
	 * @throws Domain_Error When authorization, scope, input, or rate limit fails, or the slip has changed.
	 * @throws \RuntimeException When the PDF cannot be built.
	 */
	public static function schedule_slip_pdf(
		mixed $month_input = null,
		mixed $year_input = null,
		mixed $week_id_input = null,
		mixed $part_id_input = null,
		mixed $classroom_input = null,
		mixed $fingerprint_input = null
	): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		if ( 'admin' !== ( $device['mode'] ?? '' ) || ! self::device_can_manage( $device, 'schedule:swap', Capabilities::MANAGE_MEETING_PROGRAM ) ) {
			throw new Domain_Error( 'This device is not allowed to export student assignment slips.', 403, 'forbidden' );
		}
		Security::require_fresh_cap( Capabilities::MANAGE_MEETING_PROGRAM );
		$group_ids = array();
		try {
			$all_groups = Security::can_all_active_groups( Capabilities::MANAGE_MEETING_PROGRAM );
			if ( $all_groups ) {
				$group_ids          = Access::verified_active_group_ids();
				$assigned_group_ids = Access::verified_user_groups( get_current_user_id() );
				$all_groups         = array() !== $group_ids && array() === array_diff( $group_ids, $assigned_group_ids );
			}
		} catch ( \Throwable ) {
			throw new Domain_Error( 'The export authorization could not be verified.', 503, 'export_unavailable' );
		}
		if ( ! $all_groups ) {
			throw new Domain_Error( 'Single-slip PDF exports require whole-congregation meeting program access.', 403, 'congregation_scope_required' );
		}
		$month     = Input::integer( $month_input, 1, 12, 'month' );
		$year      = Input::integer( $year_input, 2000, 2200, 'year' );
		$week_id   = Input::id( $week_id_input, 'weekId' );
		$part_id   = Input::id( $part_id_input, 'partId' );
		$classroom = is_string( $classroom_input ) ? trim( $classroom_input ) : '';
		if ( ! in_array( $classroom, Schedule::CLASSROOMS, true ) ) {
			throw new Domain_Error( 'Choose a valid classroom.', 400, 'invalid_classroom' );
		}
		$fingerprint = is_string( $fingerprint_input ) ? trim( $fingerprint_input ) : '';
		// One slip is one student's part, so a month has dozens: more of them than of whole reports, and counted apart.
		$budget_key = 'clm_mobile_slip_pdf_' . substr( Crypto::token_hash( (string) $device['id'], 'mobile.slip-pdf-requests' ), 0, 40 );
		if ( ! is_string( self::reserve_rolling_budget( $budget_key, self::SLIP_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		try {
			$export = Schedule_Export::build_single_slip( $group_ids, $month, $year, $week_id, $part_id, $classroom, true, $fingerprint );
		} catch ( \RuntimeException $error ) {
			if ( Schedule_Export::SLIP_CHANGED === $error->getCode() ) {
				throw new Domain_Error( 'This part has changed. Refresh the schedule and try again.', 409, 'slip_changed' );
			}
			throw $error;
		}
		Security::require_audit(
			'mobile.schedule.slip_pdf',
			'meeting_part',
			hash( 'sha256', sprintf( '%04d-%02d|%s|%s|%s', $year, $month, $week_id, $part_id, $classroom ) ),
			null,
			'success',
			array(
				'period'       => sprintf( '%04d-%02d', $year, $month ),
				'classroom'    => $classroom,
				'record_count' => $export['count'],
				'byte_size'    => strlen( $export['bytes'] ),
			)
		);
		return self::pdf_attachment( $export );
	}

	/**
	 * Stream the public talk schedule for one to three months as a PDF, the
	 * same one WordPress's Public Talks export makes.
	 *
	 * The route's `public-talks:swap` scope already rechecks the live public-talk
	 * capability (a valid Public Talk Coordinator duty counts), and
	 * Public_Talks::between() checks it again before reading the talks.
	 *
	 * @param mixed $month_input  First calendar month.
	 * @param mixed $year_input   Year of the first month.
	 * @param mixed $months_input How many months, 1 to 3; one when left out.
	 */
	public static function public_talk_schedule_pdf( mixed $month_input = null, mixed $year_input = null, mixed $months_input = null ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		$month                       = Input::integer( $month_input, 1, 12, 'month' );
		$year                        = Input::integer( $year_input, 2000, 2200, 'year' );
		$months                      = null === $months_input || '' === $months_input ? 1 : Input::integer( $months_input, 1, 3, 'months' );
		// The same small per-device allowance as the field-service report PDF.
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device['id'] ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$export = Public_Talk_Schedule_Export::build( $month, $year, $months );
		Security::require_audit(
			'mobile.public_talks.schedule_pdf',
			'public_talk_schedule',
			hash( 'sha256', sprintf( '%04d-%02d', $year, $month ) . '|' . $months ),
			null,
			'success',
			array(
				'period'       => sprintf( '%04d-%02d', $year, $month ),
				'months'       => $months,
				'record_count' => $export['count'],
				'byte_size'    => strlen( $export['bytes'] ),
			)
		);
		return self::pdf_attachment( $export );
	}

	/**
	 * Stream the away public talks schedule for a date range as a PDF, matching
	 * WordPress's Public Talks > Away talks export. Never includes private notes.
	 *
	 * @param mixed $from First date (Y-m-d); site today when omitted.
	 * @param mixed $to   Last date (Y-m-d); 365 days after $from when omitted.
	 * @throws Domain_Error When the caller lacks permission, the range is invalid, or the PDF rate limit is reached.
	 */
	public static function away_talk_schedule_pdf( mixed $from = null, mixed $to = null ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device['id'] ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$export = Public_Talk_Away_Export::build( $from, $to );
		Security::require_audit(
			'mobile.public_talks.away_schedule_pdf',
			'public_talk_away',
			hash( 'sha256', $export['from'] . '|' . $export['to'] ),
			null,
			'success',
			array(
				'record_count' => $export['count'],
				'byte_size'    => strlen( $export['bytes'] ),
			)
		);
		return self::pdf_attachment( $export );
	}

	/**
	 * Save or clear a bounded batch of monthly field-service reports.
	 *
	 * A group leader's publisher device (since plugin 0.1.226) only fills in
	 * reports nobody has saved, in the groups he leads (Field_Service::put()
	 * under as_device_leader()). His leadership and the phone are read again
	 * under the access lock that a change of leadership also takes.
	 *
	 * @param array<string,mixed> $input Exact month, year, and report batch.
	 * @return array<string,mixed>
	 */
	public static function save_field_service( array $input ): array {
		$device = self::require_device();
		$leader = self::group_leader_path( $device, self::FIELD_SERVICE_WRITE_SCOPE );
		Input::assert_exact_keys( $input, array( 'month', 'year', 'reports' ), 'field-service batch' );
		$month   = Input::integer( $input['month'] ?? 0, 1, 12, 'month' );
		$year    = Input::integer( $input['year'] ?? 0, 2000, 2200, 'year' );
		$reports = Input::array( $input['reports'] ?? array(), 250, 'reports' );
		if ( null === $leader ) {
			return Field_Service::put( $month, $year, $reports, true );
		}
		return self::as_connected_device(
			static function () use ( $month, $year, $reports ): array {
				$device = self::require_device();
				$leader = self::group_leader_path( $device, self::FIELD_SERVICE_WRITE_SCOPE );
				if ( null === $leader ) {
					// group_leader_path() refuses everything but an administrator device, which never gets here.
					throw new Domain_Error( 'Only a group\'s overseer or assistant overseer can do this.', 403, 'group_leader_required' );
				}
				return Field_Service::as_device_leader(
					(string) $device['id'],
					(string) $device['participant_id'],
					$leader,
					static fn(): array => Field_Service::put( $month, $year, $reports, true )
				);
			}
		);
	}

	/**
	 * Remind publishers of the report that is due and not in yet (since plugin 0.1.333).
	 *
	 * Mirrors save_field_service(): an administrator device with field-service:write
	 * runs within its WordPress account's group scope, while a group overseer or
	 * assistant on a publisher device runs under as_connected_device() and
	 * Field_Service::as_device_leader() so leadership is re-verified live.
	 *
	 * @param array<string,mixed> $input Exact month, year, and participantIds list.
	 * @return array<string,mixed>
	 */
	public static function remind_field_service( array $input ): array {
		$device = self::require_device();
		$leader = self::group_leader_path( $device, self::FIELD_SERVICE_WRITE_SCOPE );
		Input::assert_exact_keys( $input, array( 'month', 'year', 'participantIds' ), 'field-service reminder' );
		$month           = Input::integer( $input['month'] ?? 0, 1, 12, 'month' );
		$year            = Input::integer( $input['year'] ?? 0, 2000, 2200, 'year' );
		$participant_ids = Input::array( $input['participantIds'] ?? array(), 250, 'participantIds' );
		if ( null === $leader ) {
			$own_id = empty( $device['participant_id'] ) ? null : (string) $device['participant_id'];
			return Field_Service::remind( $month, $year, $participant_ids, true, $own_id );
		}
		return self::as_connected_device(
			static function () use ( $month, $year, $participant_ids ): array {
				$device = self::require_device();
				$leader = self::group_leader_path( $device, self::FIELD_SERVICE_WRITE_SCOPE );
				if ( null === $leader ) {
					throw new Domain_Error( 'Only a group\'s overseer or assistant overseer can do this.', 403, 'group_leader_required' );
				}
				return Field_Service::as_device_leader(
					(string) $device['id'],
					(string) $device['participant_id'],
					$leader,
					static fn(): array => Field_Service::remind( $month, $year, $participant_ids, true )
				);
			}
		);
	}

	/**
	 * Choose the administrator or the group-leader path for a field-service request.
	 *
	 * The field-service routes accept their own scope first and then
	 * assignments:self (since plugin 0.1.226), so a request can arrive here
	 * with either:
	 * - an administrator device holding the route's field-service scope took
	 *   the existing path, and authentication already rechecked its account's
	 *   clm_manage_field_service: null, nothing changes;
	 * - an administrator device that matched only assignments:self is refused
	 *   (403 group_leader_required), never run through its account's groups;
	 * - a publisher device is let through only while its publisher leads a
	 *   group now (Groups::led_groups(), read live on every request); it never
	 *   holds a field-service scope (its scopes are pinned).
	 * When leadership cannot be read, Groups::led_groups() throws, so the
	 * route answers 500: never a 403 that would tell the apps he no longer leads.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 * @param string              $scope  The route's field-service scope.
	 * @return array<int,string>|null Null for the administrator path, otherwise led group ID => overseer or assistant.
	 * @throws Domain_Error When the device may not use the route.
	 */
	private static function group_leader_path( array $device, string $scope ): ?array {
		if ( 'admin' === (string) ( $device['mode'] ?? '' ) ) {
			if ( in_array( $scope, self::scopes( (string) ( $device['scopes'] ?? '' ) ), true ) ) {
				return null;
			}
			throw new Domain_Error( 'Only a group\'s overseer or assistant overseer can do this.', 403, 'group_leader_required' );
		}
		$roles = self::device_led_group_roles( $device );
		if ( array() === $roles ) {
			throw new Domain_Error( 'Only a group\'s overseer or assistant overseer can do this.', 403, 'group_leader_required' );
		}
		return $roles;
	}

	/**
	 * The groups a publisher device's publisher leads now, read live.
	 *
	 * Administrator devices lead nothing here: they keep the WordPress
	 * account's groups and capability.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 * @return list<array{id:int,label:string,role:string}>
	 * @throws \RuntimeException When leadership cannot be read.
	 */
	private static function device_led_groups( array $device ): array {
		$participant_id = (string) ( $device['participant_id'] ?? '' );
		if ( 'participant' !== (string) ( $device['mode'] ?? '' ) || '' === $participant_id ) {
			return array();
		}
		return Groups::led_groups( $participant_id );
	}

	/**
	 * Led group ID => overseer or assistant for a publisher device.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 * @return array<int,string>
	 */
	private static function device_led_group_roles( array $device ): array {
		$roles = array();
		foreach ( self::device_led_groups( $device ) as $group ) {
			$roles[ $group['id'] ] = $group['role'];
		}
		return $roles;
	}

	/**
	 * Audit metadata naming a group leader's device and role.
	 *
	 * @param array<string,mixed> $device    Authenticated device row.
	 * @param array<int,string>   $roles     Led group ID => role.
	 * @param array<int,int>      $group_ids Groups the event covers.
	 * @return array<string,mixed>
	 */
	private static function group_leader_audit_metadata( array $device, array $roles, array $group_ids ): array {
		$covered = array();
		foreach ( $group_ids as $group_id ) {
			if ( isset( $roles[ $group_id ] ) ) {
				$covered[] = $roles[ $group_id ];
			}
		}
		$covered = array_values( array_unique( $covered ) );
		return array(
			'deviceId'   => (string) $device['id'],
			'leaderRole' => implode( '/', $covered ),
		);
	}

	/**
	 * The current group of a device's publisher, or null.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 * @throws \RuntimeException When the publisher cannot be read safely.
	 */
	private static function device_participant_group_id( array $device ): ?int {
		global $wpdb;
		$participant_id = (string) ( $device['participant_id'] ?? '' );
		if ( '' === $participant_id ) {
			return null;
		}
		Db::clear_error();
		$own = $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE id = %s', Tables::name( 'participants' ), $participant_id ) );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The phone\'s publisher could not be read safely.' );
		}
		return null === $own || '' === $own ? null : (int) $own;
	}

	/**
	 * Read one month of midweek and weekend meeting attendance for the phone.
	 *
	 * `graphs` (since plugin 0.1.181) tells the app this plugin also answers
	 * the two attendance graph routes, and `split` (since plugin 0.1.307) that
	 * it keeps the counts in person and online; an older plugin leaves them out,
	 * and the app hides the graph and shows one box for everyone. A hall
	 * attendant or sound operator gets `graphs: false` and `attendanceEntry`,
	 * the days whose meetings are answered at all.
	 *
	 * @param mixed $month_input Calendar month.
	 * @param mixed $year_input  Calendar year.
	 * @return array<string,mixed>
	 */
	public static function attendance( mixed $month_input = null, mixed $year_input = null ): array {
		$month = Input::integer( $month_input, 1, 12, 'month' );
		$year  = Input::integer( $year_input, 2000, 2200, 'year' );
		$read  = static fn(): array => Meeting_Attendance::month( $month, $year );

		$device = self::require_device();
		if ( self::device_is_attendant_only( $device, self::ATTENDANCE_READ_SCOPE ) ) {
			return Meeting_Attendance::as_mobile_device( (string) $device['id'], $read, self::device_publisher_id( $device ), true )
				+ self::attendance_extras( true, $month, $year );
		}
		return self::run_attendance_read( $read ) + self::attendance_extras( false, $month, $year );
	}

	/**
	 * Record, skip, or clear a bounded batch of meetings in one month.
	 *
	 * Answers the month as attendance() does. An elder's and an attendant's
	 * rights are read again under the access lock.
	 *
	 * @param array<string,mixed> $input Exact month, year, and meetings values.
	 * @return array<string,mixed>
	 * @throws Domain_Error When this device may not record attendance.
	 */
	public static function save_attendance( array $input ): array {
		return self::run_attendance_write(
			static function ( bool $attendant ) use ( $input ): array {
				$saved = Meeting_Attendance::save( $input, true );
				return $saved + self::attendance_extras( $attendant, $saved['month'], $saved['year'] );
			}
		);
	}

	/**
	 * One year's attendance and partakers at the Memorial, and the years before.
	 *
	 * For the people attendance() answers; an attendant only gets this and last
	 * week's Memorial, without earlier years or the number of partakers.
	 *
	 * @param mixed $year_input Calendar year.
	 * @return array<string,mixed>
	 */
	public static function memorial_attendance( mixed $year_input = null ): array {
		$year   = null === $year_input || '' === $year_input ? null : Input::integer( $year_input, 2000, 2200, 'year' );
		$read   = static fn(): array => Memorial_Attendance::get( $year, self::may_write_partakers() );
		$device = self::require_device();
		return self::device_is_attendant_only( $device, self::ATTENDANCE_READ_SCOPE )
			? Meeting_Attendance::as_mobile_device( (string) $device['id'], $read, self::device_publisher_id( $device ), true )
			: self::run_attendance_read( $read );
	}

	/**
	 * Save one year's attendance and partakers at the Memorial.
	 *
	 * @param array<string,mixed> $input Exact year, date, counts and expected values.
	 * @return array<string,mixed>
	 * @throws Domain_Error When this device may not record attendance.
	 */
	public static function save_memorial_attendance( array $input ): array {
		return self::run_attendance_write( static fn(): array => Memorial_Attendance::save( $input, self::may_write_partakers(), true ) );
	}

	/** Whether this is the administrator phone of an account that enters the number of partakers. */
	private static function may_write_partakers(): bool {
		return self::mobile_device_is_admin() && Memorial_Attendance::may_write_partakers( wp_get_current_user() );
	}

	/**
	 * Run an attendance save for whoever may record attendance on this device.
	 *
	 * @param callable(bool): array<string,mixed> $save Callback saving, given whether only an attendant's rights apply.
	 * @return array<string,mixed>
	 * @throws Domain_Error When this device may not record attendance.
	 */
	private static function run_attendance_write( callable $save ): array {
		$device = self::require_device();
		if ( ! self::device_is_active_elder( $device ) && ! self::device_is_attendant_only( $device, self::ATTENDANCE_WRITE_SCOPE ) ) {
			if ( ! self::device_has_attendance_scope( $device, self::ATTENDANCE_WRITE_SCOPE ) ) {
				throw new Domain_Error( 'Only elders, approved attendants and Congregation Records administrators can record meeting attendance.', 403, 'forbidden' );
			}
			return $save( false );
		}
		return self::as_connected_device(
			static function () use ( $save ): array {
				$current   = self::require_device();
				$attendant = ! self::device_can_write_attendance( $current );
				if ( $attendant && ! self::device_is_attendant( $current ) ) {
					throw new Domain_Error( 'Only elders, approved attendants and Congregation Records administrators can record meeting attendance.', 403, 'forbidden' );
				}
				return Meeting_Attendance::as_mobile_device(
					(string) $current['id'],
					static fn(): array => $save( $attendant ),
					self::device_publisher_id( $current ),
					$attendant
				);
			}
		);
	}

	/**
	 * What the month answer says beside its meetings (see attendance()).
	 *
	 * `memorial` (since schema 1.0.85) tells an app that it may offer the
	 * Memorial's own figures, and its date. Left out, never null, in every month
	 * but the Memorial's own, before the Monday of its week (since plugin
	 * 0.1.327), for an attendant outside those days and when it cannot be read:
	 * the month's meetings must not wait for it.
	 *
	 * @param bool $attendant Whether only an attendant's rights apply.
	 * @param int  $month     Calendar month.
	 * @param int  $year      Calendar year.
	 * @return array<string,mixed>
	 */
	private static function attendance_extras( bool $attendant, int $month, int $year ): array {
		$extras = array(
			'graphs' => ! $attendant,
			'split'  => true,
		);
		try {
			$memorial = Memorial_Attendance::for_month( $month, $year, $attendant );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_attendance', 'memorial_unreadable' );
			$memorial = null;
		}
		if ( null !== $memorial ) {
			$extras['memorial'] = $memorial;
		}
		return $attendant ? $extras + array( 'attendanceEntry' => Meeting_Attendance::entry_window() ) : $extras;
	}

	/**
	 * One service year's monthly attendance averages (S-88), for the graph.
	 *
	 * Exactly what WordPress's Meeting attendance page reads, plus
	 * `currentServiceYear` (the congregation's, from the site's today) so the
	 * phone can offer that year and the five before it without its own clock.
	 *
	 * @param mixed $service_year_input Service year (September of N-1 through August of N); the current one when omitted.
	 * @return array<string,mixed>
	 */
	public static function attendance_service_year( mixed $service_year_input = null ): array {
		return self::run_attendance_read(
			static function () use ( $service_year_input ): array {
				$current = Publisher_Records::current_service_year();
				$year    = null === $service_year_input || '' === $service_year_input
					? $current
					: Input::integer( $service_year_input, 2000, 2200, 'serviceYear' );
				return Meeting_Attendance::service_year( $year ) + array( 'currentServiceYear' => $current );
			}
		);
	}

	/**
	 * Every meeting's headcount over the last 12 months, for the graph.
	 *
	 * One answer serves the phone's 3, 6 and 12 month views.
	 *
	 * @return array<string,mixed>
	 */
	public static function attendance_recent(): array {
		return self::run_attendance_read( static fn(): array => Meeting_Attendance::recent() );
	}

	/**
	 * Whether this device belongs to a current active elder in an active group.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_is_active_elder( array $device ): bool {
		return null !== self::device_elder_participant_id( $device );
	}

	/**
	 * The publisher id of the current active elder this device belongs to:
	 * the device's own publisher, or on an administrator device the account's
	 * linked publisher. Null when that publisher is not a current active elder.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_elder_participant_id( array $device ): ?string {
		$participant_id = self::device_publisher_id( $device );
		return null !== $participant_id && Meeting_Attendance::participant_is_elder( $participant_id ) ? $participant_id : null;
	}

	/**
	 * The publisher behind a device: its own, or on an administrator device the
	 * account's linked publisher.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_publisher_id( array $device ): ?string {
		$participant_id = (string) ( $device['participant_id'] ?? '' );
		if ( '' !== $participant_id ) {
			return $participant_id;
		}
		$user_id = (int) ( $device['wp_user_id'] ?? 0 );
		return 'admin' === (string) ( $device['mode'] ?? '' ) && $user_id > 0
			? Meeting_Attendance::linked_participant_id( $user_id )
			: null;
	}

	/**
	 * Whether this device belongs to a current hall attendant or sound operator.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_is_attendant( array $device ): bool {
		$participant_id = self::device_publisher_id( $device );
		return null !== $participant_id && Meeting_Attendance::participant_is_attendant( $participant_id );
	}

	/**
	 * Whether a device has an attendant's rights and nothing more.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 * @param string              $scope  attendance:read or attendance:write, which would give more.
	 */
	private static function device_is_attendant_only( array $device, string $scope ): bool {
		return ! self::device_is_active_elder( $device )
			&& ! ( self::device_has_attendance_scope( $device, $scope ) && Meeting_Attendance::current_user_has_access() )
			&& self::device_is_attendant( $device );
	}

	/**
	 * Whether this administrator device holds the given attendance scope.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 * @param string              $scope  attendance:read or attendance:write.
	 */
	private static function device_has_attendance_scope( array $device, string $scope ): bool {
		return 'admin' === (string) ( $device['mode'] ?? '' )
			&& in_array( $scope, self::scopes( (string) ( $device['scopes'] ?? '' ) ), true );
	}

	/**
	 * Whether this device may view meeting attendance (Congregation Records admin or active elder).
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_can_read_attendance( array $device ): bool {
		return ( self::device_has_attendance_scope( $device, self::ATTENDANCE_READ_SCOPE ) && Meeting_Attendance::current_user_has_access() )
			|| self::device_is_active_elder( $device );
	}

	/**
	 * Whether this device may record meeting attendance (Congregation Records admin or active elder).
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_can_write_attendance( array $device ): bool {
		return ( self::device_has_attendance_scope( $device, self::ATTENDANCE_WRITE_SCOPE ) && Meeting_Attendance::current_user_has_access() )
			|| self::device_is_active_elder( $device );
	}

	/**
	 * Run an attendance read for an active elder or a Congregation Records admin.
	 *
	 * @template T
	 * @param callable(): T $read Callback invoking Meeting_Attendance.
	 * @return T
	 * @throws Domain_Error When this device may not view attendance.
	 */
	private static function run_attendance_read( callable $read ): mixed {
		$device = self::require_device();
		if ( self::device_is_active_elder( $device ) ) {
			return Meeting_Attendance::as_mobile_device( (string) $device['id'], $read );
		}
		if ( self::device_has_attendance_scope( $device, self::ATTENDANCE_READ_SCOPE ) ) {
			return $read();
		}
		throw new Domain_Error( 'Only elders and Congregation Records administrators can view meeting attendance.', 403, 'forbidden' );
	}

	/**
	 * List the device groups' territory requests for the mobile app.
	 *
	 * @return array<string,mixed>
	 */
	public static function territory_requests(): array {
		$device = self::require_device();
		unset( $device );
		$user_id = get_current_user_id();
		$groups  = $user_id > 0 ? Access::verified_user_groups( $user_id ) : array();
		return array(
			'groups'   => self::mobile_group_labels( $groups ),
			'requests' => Territories::mobile_requests(),
			'cards'    => Territories::mobile_request_cards(),
		);
	}

	/**
	 * File one territory-card request from the mobile app.
	 *
	 * @param array<string,mixed> $input Exact request values.
	 * @return array<string,mixed>
	 */
	public static function create_territory_request( array $input ): array {
		$device = self::require_device();
		unset( $device );
		return array( 'request' => Territories::mobile_create_request( $input ) );
	}

	/**
	 * Complete the caller's open assignment for one territory.
	 *
	 * @param string              $territory_id Territory identifier.
	 * @param array<string,mixed> $input        Exact completion values.
	 * @return array<string,mixed>
	 */
	public static function complete_territory_card( string $territory_id, array $input ): array {
		$device = self::require_device();
		unset( $device );
		return array( 'assignment' => Territories::mobile_complete_assignment( $territory_id, $input ) );
	}

	/**
	 * Approve one open territory request from a manager device.
	 *
	 * @param string              $id    Request identifier.
	 * @param array<string,mixed> $input Optional assignee and date overrides.
	 * @return array<string,mixed>
	 */
	public static function approve_territory_request( string $id, array $input ): array {
		$device = self::require_device();
		unset( $device );
		return array( 'assignment' => self::mobile_assignment( Territories::mobile_approve_request( $id, $input ) ) );
	}

	/**
	 * An assignment as answered to a phone. An app installed before plugin
	 * 0.1.290 may be approving a publisher's request or returning a publisher's
	 * card, so the holder is named as `overseer` (see
	 * Territories::mobile_holder_type()).
	 *
	 * @param array<string,mixed> $assignment Assignment projection.
	 * @return array<string,mixed>
	 */
	private static function mobile_assignment( array $assignment ): array {
		if ( isset( $assignment['assigneeType'] ) ) {
			$assignment['assigneeType'] = Territories::mobile_holder_type( (string) $assignment['assigneeType'] );
		}
		return $assignment;
	}

	/**
	 * Decline one open territory request from a manager device.
	 *
	 * @param string $id Request identifier.
	 * @return array<string,mixed>
	 */
	public static function decline_territory_request( string $id ): array {
		$device = self::require_device();
		unset( $device );
		return array( 'request' => Territories::decline_request( $id ) );
	}

	/**
	 * GET /territory-servant: the territory servant tools, or just "not a servant".
	 *
	 * Every phone and web app asks (schedule:read or session:self); the
	 * server decides from the live tick each time, so unticking someone, or
	 * their leaving, stops the tools on their next request. A servant gets
	 * every card exactly as GET /territory-cards lists them for the whole
	 * congregation, who holds each card, and the card requests.
	 *
	 * @return array<string,mixed>
	 */
	public static function territory_servant_state(): array {
		$device = self::require_device();
		if ( ! self::device_is_territory_servant( $device ) ) {
			return array(
				'contractVersion'    => 1,
				'isTerritoryServant' => false,
			);
		}
		$device_id = (string) $device['id'];
		$groups    = Access::verified_active_group_ids();
		$state     = Territories::as_device_servant(
			$device_id,
			static function () use ( $groups ): array {
				$cards = Territory_Map_Cards::mobile_cards( 'all', $groups );
				return array(
					'cards'      => $cards,
					'cardStates' => Territories::servant_card_states( array_map( static fn( array $card ): string => (string) $card['territoryId'], $cards ) ),
					'requests'   => Territories::servant_requests(),
					'publishers' => Territories::servant_publishers(),
				);
			}
		);
		$current   = Territory_Assignment_Record::current_service_year();
		Security::require_audit(
			'mobile.territory_servant.state',
			'mobile_device',
			$device_id,
			null,
			'success',
			array(
				'deviceId'   => $device_id,
				'card_count' => count( $state['cards'] ),
				'count'      => count( $state['requests'] ),
			)
		);
		$payload = array(
			'contractVersion'    => 1,
			'isTerritoryServant' => true,
			'today'              => current_datetime()->format( 'Y-m-d' ),
			'currentServiceYear' => $current,
			'recordServiceYears' => range( $current, $current - 5 ),
			// Request times are UTC; clients show them as site dates in this zone.
			'timeZone'           => wp_timezone_string(),
			'portfolio'          => array(
				'contractVersion'  => 1,
				'congregationName' => Congregation_Profile::congregation_name(),
				'accessMode'       => 'all',
				'groups'           => self::mobile_group_labels( $groups ),
				'cards'            => $state['cards'],
			),
			'cardStates'         => $state['cardStates'],
			'requests'           => $state['requests'],
		);
		if ( array() !== $state['publishers'] ) {
			$payload['publishers'] = $state['publishers'];
		}
		return $payload;
	}

	/**
	 * GET /territory-servant/cards/{id}: one card, as GET /territory-cards/{id} shows it to the Coordinator.
	 *
	 * @param string $territory_id Territory identifier.
	 * @return array<string,mixed>
	 */
	public static function territory_servant_card( string $territory_id ): array {
		$device       = self::require_territory_servant_device();
		$device_id    = (string) $device['id'];
		$territory_id = Input::id( $territory_id, 'territoryId' );
		$card         = Territory_Map_Cards::mobile_card( $territory_id, 'all', Access::verified_active_group_ids() );
		Security::require_audit(
			'mobile.territory_servant.card',
			'territory',
			$territory_id,
			null,
			'success',
			array(
				'deviceId'    => $device_id,
				'access_mode' => 'all',
				'available'   => null !== $card['mapCard'],
			)
		);
		return $card;
	}

	/**
	 * GET /territory-servant/cards/{id}/preview: the card's S-12 picture, as GET /territory-cards/{id}/preview serves it.
	 *
	 * @param string $territory_id Territory identifier.
	 * @return \WP_REST_Response Response served by remove_mobile_cors_headers().
	 */
	public static function territory_servant_card_preview( string $territory_id ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_territory_servant_device();
		$device_id                   = (string) $device['id'];
		$territory_id                = Input::id( $territory_id, 'territoryId' );
		$preview                     = Territory_Map_Cards::mobile_card_preview( $territory_id, 'all', Access::verified_active_group_ids() );
		Security::require_audit(
			'mobile.territory_servant.preview',
			'territory_map_card',
			$territory_id,
			null,
			'success',
			array(
				'deviceId'    => $device_id,
				'access_mode' => 'all',
				'byte_size'   => $preview['byteSize'],
				'revision'    => $preview['revision'],
			)
		);
		$response = new \WP_REST_Response( null, 200 );
		$response->header( 'Content-Type', 'image/jpeg' );
		$response->header( 'Content-Length', (string) $preview['byteSize'] );
		$response->header( 'Content-Disposition', 'inline; filename="territory-card-' . $territory_id . '.jpg"' );
		$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'X-CLM-Territory-Revision', $preview['revision'] );
		self::$binary_response       = $preview['bytes'];
		self::$binary_response_owner = $response;
		return $response;
	}

	/**
	 * POST /territory-servant/cards/{id}/issue: give a card out to its group or the circuit overseer.
	 *
	 * @param string              $territory_id Territory identifier.
	 * @param array<string,mixed> $input        assigneeType, circuitOverseerName and dateAssigned.
	 * @return array{assignment:array<string,mixed>}
	 */
	public static function territory_servant_issue( string $territory_id, array $input ): array {
		return array( 'assignment' => self::as_territory_servant( static fn(): array => Territories::issue_card( $territory_id, $input ) ) );
	}

	/**
	 * POST /territory-servant/cards/{id}/return: mark the card's open assignment returned.
	 *
	 * @param string              $territory_id Territory identifier.
	 * @param array<string,mixed> $input        dateCompleted.
	 * @return array{assignment:array<string,mixed>}
	 */
	public static function territory_servant_return( string $territory_id, array $input ): array {
		return array( 'assignment' => self::mobile_assignment( self::as_territory_servant( static fn(): array => Territories::return_card( $territory_id, $input ) ) ) );
	}

	/**
	 * POST /territory-servant/requests/{id}/approve: give out the requested card, or a chosen free card of the group.
	 *
	 * @param string              $id    Request identifier.
	 * @param array<string,mixed> $input assigneeType, circuitOverseerName, dateAssigned and territoryId.
	 * @return array{assignment:array<string,mixed>}
	 */
	public static function territory_servant_approve( string $id, array $input ): array {
		return array( 'assignment' => self::mobile_assignment( self::as_territory_servant( static fn(): array => Territories::servant_approve_request( $id, $input ) ) ) );
	}

	/**
	 * POST /territory-servant/requests/{id}/decline: decline an open request, as WordPress does.
	 *
	 * @param string $id Request identifier.
	 * @return array{request:array<string,mixed>}
	 */
	public static function territory_servant_decline( string $id ): array {
		return array( 'request' => self::as_territory_servant( static fn(): array => Territories::decline_request( $id ) ) );
	}

	/**
	 * GET /my-territories: list open personal territory cards and requests for
	 * the authenticated active participant.
	 *
	 * @return array<string,mixed>
	 */
	public static function my_territories(): array {
		$device         = self::require_device();
		$participant_id = self::require_personal_territory_participant( $device );
		$device_id      = (string) $device['id'];
		$result         = Territories::participant_cards( $participant_id );
		$requests       = Territories::participant_requests( $participant_id );
		// Every refresh asks, so only an answer that shows something is recorded.
		if ( array() !== $result['cards'] || array() !== $requests ) {
			Security::require_audit(
				'mobile.publisher_territories.list',
				'mobile_device',
				$device_id,
				$result['groupId'],
				'success',
				array(
					'deviceId'      => $device_id,
					'participantId' => $participant_id,
					'card_count'    => count( $result['cards'] ),
					'request_count' => count( $requests ),
				)
			);
		}
		return array(
			'contractVersion' => 1,
			'today'           => current_datetime()->format( 'Y-m-d' ),
			'timeZone'        => wp_timezone_string(),
			'groupId'         => $result['groupId'],
			'cards'           => $result['cards'],
			'requests'        => $requests,
		);
	}

	/**
	 * GET /my-territories/{id}: minimized metadata + saved S-12 map reference
	 * and highlighted road names for one open personal card owned by the caller.
	 *
	 * @param string $territory_id Territory identifier.
	 * @return array<string,mixed>
	 */
	public static function my_territory_card( string $territory_id ): array {
		$device         = self::require_device();
		$participant_id = self::require_personal_territory_participant( $device );
		$device_id      = (string) $device['id'];
		$territory_id   = Input::id( $territory_id, 'territoryId' );
		$result         = Territories::participant_card( $participant_id, $territory_id );
		$card           = $result['card'];
		Security::require_audit(
			'mobile.publisher_territories.card',
			'territory',
			$territory_id,
			$result['groupId'],
			'success',
			array(
				'deviceId'      => $device_id,
				'participantId' => $participant_id,
				'available'     => null !== ( $card['mapCard'] ?? null ),
			)
		);
		return $card;
	}

	/**
	 * GET /my-territories/{id}/preview: decrypted S-12 JPEG for one open
	 * personal card owned by the authenticated publisher.
	 *
	 * @param string $territory_id Territory identifier.
	 * @return \WP_REST_Response
	 */
	public static function my_territory_card_preview( string $territory_id ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		$participant_id              = self::require_personal_territory_participant( $device );
		$device_id                   = (string) $device['id'];
		$territory_id                = Input::id( $territory_id, 'territoryId' );
		$result                      = Territories::participant_card_preview( $participant_id, $territory_id );
		$preview                     = $result['preview'];
		Security::require_audit(
			'mobile.publisher_territories.preview',
			'territory_map_card',
			$territory_id,
			$result['groupId'],
			'success',
			array(
				'deviceId'      => $device_id,
				'participantId' => $participant_id,
				'byte_size'     => $preview['byteSize'],
				'revision'      => $preview['revision'],
			)
		);
		$response = new \WP_REST_Response( null, 200 );
		$response->header( 'Content-Type', 'image/jpeg' );
		$response->header( 'Content-Length', (string) $preview['byteSize'] );
		$response->header( 'Content-Disposition', 'inline; filename="territory-card-' . $territory_id . '.jpg"' );
		$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'X-CLM-Territory-Revision', $preview['revision'] );
		self::$binary_response       = $preview['bytes'];
		self::$binary_response_owner = $response;
		return $response;
	}

	/**
	 * POST /my-territories/{id}/return: mark an owned personal card returned.
	 *
	 * @param string              $territory_id Territory identifier.
	 * @param array<string,mixed> $input        Optional dateCompleted.
	 * @return array{assignment:array<string,mixed>}
	 */
	public static function my_territory_return( string $territory_id, array $input ): array {
		$device         = self::require_device();
		$participant_id = self::require_personal_territory_participant( $device );
		$device_id      = (string) $device['id'];
		return array(
			'assignment' => Territories::participant_return_card( $participant_id, $device_id, $territory_id, $input ),
		);
	}

	/**
	 * POST /my-territories/requests: submit a personal territory request.
	 *
	 * @param array<string,mixed> $input Optional note.
	 * @return array{request:array<string,mixed>}
	 */
	public static function my_territory_create_request( array $input ): array {
		$device         = self::require_device();
		$participant_id = self::require_personal_territory_participant( $device );
		$device_id      = (string) $device['id'];
		return array(
			'request' => Territories::participant_create_request( $participant_id, $device_id, $input ),
		);
	}

	/**
	 * Resolve the active participant ID for a connected device using personal territory routes.
	 *
	 * Works for both ordinary publisher connections and linked administrator devices.
	 *
	 * @param array<string,mixed> $device Verified device row.
	 * @return string Active participant ID.
	 * @throws Domain_Error When the device has no linked active publisher.
	 */
	private static function require_personal_territory_participant( array $device ): string {
		$participant_id = trim( (string) ( $device['participant_id'] ?? '' ) );
		if ( '' === $participant_id && 'admin' === (string) ( $device['mode'] ?? '' ) ) {
			$wp_user_id = (int) ( $device['wp_user_id'] ?? 0 );
			if ( $wp_user_id > 0 ) {
				$link           = User_Links::active_for_user( $wp_user_id );
				$participant_id = is_array( $link ) ? trim( (string) ( $link['participantId'] ?? '' ) ) : '';
			}
		}
		if ( '' === $participant_id ) {
			throw new Domain_Error( 'Personal territories require a linked publisher record.', 403, 'publisher_required' );
		}
		if ( ! Territories::personal_territories_in_use() ) {
			throw new Domain_Error( 'This congregation does not give territory cards to publishers.', 403, 'personal_territories_off' );
		}
		return $participant_id;
	}

	/**
	 * GET /territory-servant/record: the S-13 Territory Assignment Record PDF, as WordPress exports it.
	 *
	 * A record too long for a phone (more than
	 * Territory_Record_Export::MAX_PHONE_PAGES pages) is refused before
	 * anything else; then the same per-device PDF allowance as the other phone
	 * PDFs is spent before anything is drawn.
	 *
	 * @param mixed $service_year_input Service year; the current one when empty.
	 * @return \WP_REST_Response Response served by remove_mobile_cors_headers().
	 */
	public static function territory_servant_record( mixed $service_year_input = null ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_territory_servant_device();
		$device_id                   = (string) $device['id'];
		$service_year                = null === $service_year_input || '' === $service_year_input
			? Territory_Assignment_Record::current_service_year()
			: Input::integer( $service_year_input, 2000, 2200, 'serviceYear' );
		// Read and measure first: a record refused as too long spends no PDF allowance.
		$record = Territory_Record_Export::record( $service_year, Territory_Record_Export::MAX_PHONE_PAGES );
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( $device_id ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$export = Territory_Record_Export::render( $record, $service_year );
		Security::require_audit(
			'mobile.territory_record.pdf',
			'territory_record',
			hash( 'sha256', 'service-year|' . $service_year ),
			null,
			'success',
			array(
				'deviceId'     => $device_id,
				'year'         => $service_year,
				'record_count' => $export['count'],
				'byte_size'    => strlen( $export['bytes'] ),
			)
		);
		return self::pdf_attachment( $export );
	}

	/**
	 * Whether a signed device belongs to a territory servant, read live.
	 *
	 * In order:
	 * 1. an administrator phone that manages territories (territories:manage)
	 *    whose account still holds clm_manage_territories in every active
	 *    group: the Coordinator, the Service Overseer, or a WordPress-login
	 *    territory servant;
	 * 2. a device bound to a publisher who is ticked "Territory servant"
	 *    (active, not departed, in an active group);
	 * 3. an administrator phone without a publisher of its own (a Group
	 *    Overseer's territory-only phone) whose account's active linked
	 *    publisher is ticked, as hall cleaning does.
	 *
	 * @param array<string,mixed> $device Signed device row.
	 * @throws \RuntimeException When the tick or the account cannot be read safely.
	 */
	public static function device_is_territory_servant( array $device ): bool {
		if (
			self::device_can_manage( $device, self::TERRITORY_MANAGE_SCOPE, Capabilities::MANAGE_TERRITORIES )
			&& Security::can_all_active_groups( Capabilities::MANAGE_TERRITORIES )
		) {
			return true;
		}
		$participant_id = (string) ( $device['participant_id'] ?? '' );
		if ( '' !== $participant_id ) {
			return Territory_Servants::participant_is_servant( $participant_id );
		}
		$user_id = (int) ( $device['wp_user_id'] ?? 0 );
		return 'admin' === (string) ( $device['mode'] ?? '' )
			&& $user_id > 0
			&& Territory_Servants::linked_participant_is_servant( $user_id );
	}

	/**
	 * Require that this request's device belongs to a territory servant.
	 *
	 * @return array<string,mixed> The device.
	 * @throws Domain_Error When it does not.
	 */
	private static function require_territory_servant_device(): array {
		$device = self::require_device();
		if ( ! self::device_is_territory_servant( $device ) ) {
			throw new Domain_Error( 'Only territory servants can do this.', 403, 'territory_servant_required' );
		}
		return $device;
	}

	/**
	 * Run a territory servant's change under the access lock.
	 *
	 * The device and the tick are read again under the lock, which an
	 * unticking or a departure also takes, so a request that waited for it
	 * never writes for a phone that is no longer a servant's or connected.
	 *
	 * @template T
	 * @param callable(): T $write The change, run through Territories::as_device_servant().
	 * @return T
	 */
	private static function as_territory_servant( callable $write ): mixed {
		self::require_territory_servant_device();
		return self::as_connected_device(
			static function () use ( $write ): mixed {
				$device = self::require_territory_servant_device();
				return Territories::as_device_servant( (string) $device['id'], $write );
			}
		);
	}

	/**
	 * List basic-eligible support candidates for one week and role.
	 *
	 * @param mixed $week_input  Meeting-week identifier.
	 * @param mixed $role_input  Configured support-role identifier.
	 * @return array<string,mixed>
	 */
	public static function support_candidates( mixed $week_input = null, mixed $role_input = null ): array {
		$device = self::require_device();
		unset( $device );
		$week_id = Input::id( $week_input, 'meetingWeekId' );
		$role    = (string) ( $role_input ?? '' );
		return array(
			'candidates' => Support_Roster::mobile_support_candidates( $week_id, $role ),
		);
	}

	/**
	 * Assign, replace, or clear one support-roster slot from a device.
	 *
	 * @param array<string,mixed> $input Exact slot values with an expected holder.
	 * @return array<string,mixed>
	 */
	public static function swap_support( array $input ): array {
		$device = self::require_device();
		unset( $device );
		Input::assert_exact_keys( $input, array( 'meetingWeekId', 'role', 'participantId', 'expectedParticipantId' ), 'support assignment' );
		return array(
			'assignment' => Support_Roster::set( $input ),
		);
	}

	/**
	 * Return the current-publisher directory for the device's groups.
	 *
	 * Current means active and not past the last day: the leave date is the
	 * inclusive last day in site time, as everywhere else in the plugin.
	 * Names and group membership only: assignment eligibility, contact
	 * details, and history stay in WordPress.
	 *
	 * @return array<string,mixed>
	 */
	public static function participants(): array {
		$device    = self::require_device();
		$can_edit  = in_array( self::PARTICIPANTS_WRITE_SCOPE, self::scopes( (string) ( $device['scopes'] ?? '' ) ), true );
		$user_id   = get_current_user_id();
		$groups    = $user_id > 0 ? Access::verified_user_groups( $user_id ) : array();
		$directory = Participants::list( array( 'directory' => true ) );
		Security::require_audit(
			'mobile.participants.list',
			'participant_collection',
			hash( 'sha256', implode( '|', $groups ) ),
			null,
			'success',
			array( 'count' => count( $directory ) )
		);
		// Send only names and groups. Devices that may edit the roster also
		// receive gender, so an edit can round-trip it instead of guessing.
		$participants = array_map(
			static function ( array $row ) use ( $can_edit ): array {
				$out = array(
					'id'        => $row['id'] ?? null,
					'groupId'   => $row['groupId'] ?? null,
					'firstName' => $row['firstName'] ?? null,
					'lastName'  => $row['lastName'] ?? null,
				);
				if ( $can_edit ) {
					$out['gender'] = $row['gender'] ?? null;
				}
				return $out;
			},
			$directory
		);
		return array(
			'groups'       => self::mobile_group_labels( $groups ),
			'participants' => $participants,
		);
	}

	/**
	 * Return emergency family summaries for the device's groups.
	 *
	 * Summaries only. canManageEmergency says whether this device may also
	 * use the emergency management routes (see as_emergency_manager()).
	 *
	 * @return array<string,mixed>
	 */
	public static function emergency_families(): array {
		$device   = self::require_device();
		$user_id  = get_current_user_id();
		$groups   = $user_id > 0 ? Access::verified_user_groups( $user_id ) : array();
		$families = Emergency::list_families();
		Security::require_audit(
			'mobile.emergency.list',
			'emergency_collection',
			hash( 'sha256', implode( '|', $groups ) ),
			null,
			'success',
			array( 'count' => count( $families ) )
		);
		return array(
			'canManageEmergency' => self::device_can_manage( $device, self::EMERGENCY_READ_SCOPE, Capabilities::MANAGE_EMERGENCY ),
			'groups'             => self::mobile_group_labels( $groups ),
			'families'           => $families,
		);
	}

	/**
	 * Return the families of the Families tab with their members, by group.
	 *
	 * Contract: contracts/fixtures/mobile-families-v1.json. None of the
	 * /families answers reads an emergency record or invitation; those stay
	 * under /emergency-families (since plugin 0.1.336).
	 *
	 * @return array{groups:list<array{id:int,label:string}>,families:list<array<string,mixed>>}
	 */
	public static function list_families(): array {
		return self::as_emergency_manager(
			static function (): array {
				$groups   = Emergency::directory_family_groups();
				$families = Emergency::list_family_directory();
				Security::require_audit(
					'mobile.families.list',
					'family_collection',
					hash( 'sha256', implode( '|', $groups ) ),
					null,
					'success',
					array( 'count' => count( $families ) )
				);
				return array(
					'groups'   => Groups::active_labels( $groups, true ),
					'families' => $families,
				);
			}
		);
	}

	/**
	 * Return one family with its notes for the Families tab.
	 *
	 * @param string $id Family identifier.
	 * @return array<string,mixed>
	 */
	public static function get_family( string $id ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::get_directory_family( $id ) );
	}

	/**
	 * Add a family from the Families tab.
	 *
	 * @param array<string,mixed> $input Family payload.
	 * @return array<string,mixed> The new family with its notes.
	 */
	public static function create_family( array $input ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::create_directory_family( $input ) );
	}

	/**
	 * Change a family from the Families tab.
	 *
	 * @param string              $id    Family identifier.
	 * @param array<string,mixed> $input Changed family values.
	 * @return array<string,mixed> The family with its notes.
	 */
	public static function update_family( string $id, array $input ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::update_directory_family( $id, $input ) );
	}

	/**
	 * Run an emergency read/write operation for a verified administrator device
	 * holding emergency:read whose live account holds clm_manage_emergency.
	 *
	 * @param callable $operation Operation to run under the provisioning lock.
	 * @return mixed Callback result.
	 * @throws Domain_Error When this device may not manage emergency records.
	 */
	private static function as_emergency_manager( callable $operation ): mixed {
		self::require_device_management( self::EMERGENCY_READ_SCOPE, Capabilities::MANAGE_EMERGENCY );
		return self::as_connected_device(
			static function () use ( $operation ): mixed {
				$current = self::require_device();
				if (
					! self::device_can_manage( $current, self::EMERGENCY_READ_SCOPE, Capabilities::MANAGE_EMERGENCY )
					|| true !== Access::refresh_current_user_permission( Capabilities::MANAGE_EMERGENCY )
				) {
					throw new Domain_Error( 'You are not allowed to manage emergency records.', 403, 'forbidden' );
				}
				return Emergency::as_mobile_device( (string) $current['id'], $operation );
			}
		);
	}

	/**
	 * Return participants across the user's authorized groups for family linking.
	 *
	 * @return array{participants:array<int,array{id:string,groupId:int,firstName:string,lastName:string,active:bool}>}
	 */
	public static function emergency_participants(): array {
		return self::as_emergency_manager(
			static fn(): array => array(
				'participants' => Rest\Oversight::emergency_participant_directory(),
			)
		);
	}

	/**
	 * Return full details (members, record summary, invites) for one family.
	 *
	 * @param string $id Family identifier.
	 * @return array<string,mixed>
	 */
	public static function emergency_family( string $id ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::get_family( $id ) );
	}

	/**
	 * Create an emergency family.
	 *
	 * @param array<string,mixed> $input Family payload.
	 * @return array<string,mixed>
	 */
	public static function create_emergency_family( array $input ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::create_family( $input ) );
	}

	/**
	 * Update an emergency family.
	 *
	 * @param string              $id    Family identifier.
	 * @param array<string,mixed> $input Changed family values.
	 * @return array<string,mixed>
	 */
	public static function update_emergency_family( string $id, array $input ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::update_family( $id, $input ) );
	}

	/**
	 * Delete an emergency family and dependent records.
	 *
	 * @param string $id Family identifier.
	 * @return array{success:true}
	 */
	public static function delete_emergency_family( string $id ): array {
		return self::as_emergency_manager(
			static function () use ( $id ): array {
				Emergency::delete_family( $id );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * Save or update a family's encrypted emergency record.
	 *
	 * @param string              $family_id Family identifier.
	 * @param array<string,mixed> $input     Record payload container.
	 * @return array<string,mixed>
	 */
	public static function upsert_emergency_record( string $family_id, array $input ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::upsert_record( $family_id, $input ) );
	}

	/**
	 * Decrypt and return one emergency record.
	 *
	 * @param string $id Record identifier.
	 * @return array<string,mixed>
	 */
	public static function reveal_emergency_record( string $id ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::reveal_record( $id ) );
	}

	/**
	 * Delete one emergency record.
	 *
	 * @param string $id Record identifier.
	 * @return array{success:true}
	 */
	public static function delete_emergency_record( string $id ): array {
		return self::as_emergency_manager(
			static function () use ( $id ): array {
				Emergency::delete_record( $id );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * Issue a household self-service emergency invite link.
	 *
	 * @param string              $family_id Family identifier.
	 * @param array<string,mixed> $input     Invite options.
	 * @return array<string,mixed>
	 */
	public static function issue_emergency_invite( string $family_id, array $input ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::issue_invite( $family_id, $input ) );
	}

	/**
	 * Revoke an emergency invite link.
	 *
	 * @param string $id Invite identifier.
	 * @return array{success:true}
	 */
	public static function revoke_emergency_invite( string $id ): array {
		return self::as_emergency_manager(
			static function () use ( $id ): array {
				Emergency::revoke_invite( $id );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * List emergency deletion requests across the user's groups.
	 *
	 * @return array{requests:array<int,array<string,mixed>>}
	 */
	public static function emergency_deletion_requests(): array {
		return self::as_emergency_manager(
			static fn(): array => array(
				'requests' => Emergency::deletion_requests(),
			)
		);
	}

	/**
	 * Decrypt and return one emergency deletion request.
	 *
	 * @param string $id Request identifier.
	 * @return array<string,mixed>
	 */
	public static function reveal_emergency_deletion_request( string $id ): array {
		return self::as_emergency_manager( static fn(): array => Emergency::reveal_deletion_request( $id ) );
	}

	/**
	 * Resolve an emergency deletion request (optionally deleting the record).
	 *
	 * @param string              $id    Request identifier.
	 * @param array<string,mixed> $input Request body with deleteRecord boolean.
	 * @return array<string,mixed>
	 */
	public static function resolve_emergency_deletion_request( string $id, array $input ): array {
		return self::as_emergency_manager(
			static fn(): array => Emergency::resolve_deletion_request( $id, ! empty( $input['deleteRecord'] ) )
		);
	}

	/**
	 * Return one family's emergency contacts, read-only, for the phone.
	 *
	 * @param string $family_id Family identifier from the route.
	 * @return array<string,mixed>
	 */
	public static function emergency_contacts( string $family_id ): array {
		$device = self::require_device();
		unset( $device );
		return Emergency::mobile_contacts( $family_id );
	}

	/**
	 * Return the signed device's own publisher emergency record info.
	 *
	 * @return array<string,mixed>
	 */
	public static function self_emergency_info(): array {
		return Emergency::get_self_emergency_info( self::device_participant_id() );
	}

	/**
	 * Save or update the signed device's own publisher emergency record.
	 *
	 * @param array<string,mixed> $input Emergency payload.
	 * @return array<string,mixed>
	 */
	public static function submit_self_emergency_info( array $input ): array {
		return Emergency::save_self_emergency_info( self::device_participant_id(), $input );
	}

	/**
	 * Confirm that the family's existing emergency details are still up to date.
	 *
	 * @param array<string,mixed> $input Body containing expectedUpdatedAt.
	 * @return array{confirmed:true,familyId:string,updatedAt:string}
	 */
	public static function confirm_self_emergency_info( array $input ): array {
		return Emergency::confirm_self_emergency_info( self::device_participant_id(), $input );
	}

	/**
	 * Create one publisher from a manager device.
	 *
	 * Names, group, and gender only; appointments, ratings, dates, and
	 * private data stay WordPress-only. Since plugin 0.1.178 neither the
	 * Android app nor the iPhone admin web app offers this; it stays for
	 * older apps.
	 *
	 * @param array<string,mixed> $input Exact publisher values.
	 * @return array<string,mixed>
	 */
	public static function create_participant( array $input ): array {
		$device = self::require_device();
		unset( $device );
		Input::assert_exact_keys( $input, array( 'firstName', 'lastName', 'groupId', 'gender' ), 'participant' );
		return array(
			'participant' => Participants::create(
				array(
					'firstName' => $input['firstName'] ?? '',
					'lastName'  => $input['lastName'] ?? '',
					'groupId'   => $input['groupId'] ?? 0,
					'gender'    => $input['gender'] ?? '',
				),
				true
			),
		);
	}

	/**
	 * Update one publisher's names or group from a manager device.
	 *
	 * Gender is changed only in WordPress (since plugin 0.1.178). Older apps
	 * send the stored gender back with every edit, so an unchanged one is
	 * ignored; a different one is refused with 403 `gender_wordpress_only`.
	 * Participants::update() decides this under the publisher's row lock.
	 *
	 * @param string              $id    Participant identifier.
	 * @param array<string,mixed> $input Exact publisher values.
	 * @return array<string,mixed>
	 */
	public static function update_participant( string $id, array $input ): array {
		$device = self::require_device();
		unset( $device );
		Input::assert_exact_keys( $input, array( 'firstName', 'lastName', 'groupId', 'gender' ), 'participant' );
		$values = array();
		foreach ( array( 'firstName', 'lastName', 'groupId', 'gender' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$values[ $key ] = $input[ $key ];
			}
		}
		if ( array() === $values ) {
			throw new Domain_Error( 'No participant fields were supplied.', 422, 'empty_update' );
		}
		return array(
			'participant' => Participants::update( Input::id( $id, 'participantId' ), $values, true ),
		);
	}

	/**
	 * Return a minimized, date-bounded schedule projection.
	 *
	 * @param mixed $from_input Requested start date.
	 * @param mixed $to_input   Requested end date.
	 * @param mixed $classrooms Exactly '1' from an app that knows auxiliary
	 *                          classrooms. An older one would show their slots
	 *                          without a room and save into the main hall, so
	 *                          it gets only the filled ones, read-only and with
	 *                          the room beside the name.
	 * @param mixed $slips      Exactly '1' from an app that leaves the S-89
	 *                          slips out of its saved copy. An older one would
	 *                          keep them on the phone, so it is sent none.
	 * @param mixed $meetings   Exactly '1' from an app that knows that an event
	 *                          can cancel one of a week's two meetings. An older
	 *                          one only knows a whole week as cancelled, so it
	 *                          reads the cancelled meeting in the week's text.
	 * @param mixed $drafts     Exactly '1' from an app that knows that names can
	 *                          wait to be published. An older one reads it in
	 *                          the names and in the week's text.
	 * @return array<string,mixed>
	 */
	public static function schedule( mixed $from_input = null, mixed $to_input = null, mixed $classrooms = null, mixed $slips = null, mixed $meetings = null, mixed $drafts = null ): array {
		global $wpdb;
		$device                    = self::require_device();
		[$from, $to]               = self::date_range( $from_input, $to_input );
		$planned_schedules         = self::planned_schedules( $device );
		$sees_drafts               = array() !== $planned_schedules;
		$can_manage_schedule       = in_array( Schedule_Drafts::MIDWEEK, $planned_schedules, true );
		$can_manage_support        = in_array( Schedule_Drafts::SUPPORT, $planned_schedules, true );
		$can_manage_service        = in_array( Schedule_Drafts::SERVICE, $planned_schedules, true );
		$can_manage_public_talks   = in_array( Schedule_Drafts::PUBLIC_TALKS, $planned_schedules, true );
		$service_assignments       = self::service_schedule( $from, $to, $can_manage_service, null, 0, $sees_drafts );
		$public_talks              = self::with_hospitality(
			self::public_talk_schedule( $from, $to, $can_manage_public_talks, null, false, $sees_drafts ),
			empty( $device['participant_id'] ) ? null : (string) $device['participant_id'],
			$can_manage_public_talks,
			$sees_drafts
		);
		$profile                   = Congregation_Profile::values();
		$site_now                  = current_datetime();
		$terminology               = self::schedule_terminology( $profile );
		$support_roles             = self::support_role_metadata();
		$service_kinds             = self::service_kind_metadata( $profile );
		$archived_months           = array_fill_keys( self::schedule_archived_months(), true );
		[$weeks, $calendar_states] = self::schedule_weeks_in_range( $from, $to, true );
		foreach ( $weeks as $index => $week ) {
			$weeks[ $index ]['_policy'] = self::meeting_week_action_policy( $week, $week['_calendar'], $can_manage_schedule, $archived_months );
		}
		// The support roster's own archive and authority, apart from the meeting programme's.
		$support_policies    = Support_Roster::mobile_week_policies( $weeks, $calendar_states, $can_manage_support );
		$parts               = array();
		$assignments         = array();
		$support_assignments = array();
		if ( array() !== $weeks ) {
			$week_ids        = array_map( static fn( array $week ): string => (string) $week['id'], $weeks );
			$placeholders    = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
			$part_args       = array_merge( array( Tables::name( 'meeting_parts' ) ), $week_ids );
			$assignment_args = array_merge( array( Tables::name( 'assignments' ), Tables::name( 'meeting_parts' ), Tables::name( 'participants' ) ), $week_ids );
			$support_args    = array_merge( array( Tables::name( 'support_assignments' ), Tables::name( 'participants' ) ), $week_ids );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholder list with validated database IDs.
			Db::clear_error();
			$parts = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM %i WHERE meeting_week_id IN ($placeholders) ORDER BY meeting_week_id, part_number, id LIMIT 3001", ...$part_args ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $parts ) || count( $parts ) > 3000 ) {
				throw new \RuntimeException( 'The mobile schedule detail could not be read safely.' );
			}
			$assignments = $wpdb->get_results(
				$wpdb->prepare( "SELECT a.id, a.meeting_part_id, a.participant_id, a.role, a.classroom, a.is_draft, a.created_at, p.first_name, p.last_name, p.gender FROM %i a INNER JOIN %i mp ON mp.id = a.meeting_part_id INNER JOIN %i p ON p.id = a.participant_id WHERE mp.meeting_week_id IN ($placeholders) ORDER BY mp.meeting_week_id, mp.part_number, a.classroom, a.role, a.id LIMIT 3001", ...$assignment_args ),
				ARRAY_A
			);
			if ( Db::has_error() || ! is_array( $assignments ) || count( $assignments ) > 3000 ) {
				throw new \RuntimeException( 'The mobile schedule detail could not be read safely.' );
			}
			$support_assignments = $wpdb->get_results(
				$wpdb->prepare( "SELECT sa.id,sa.meeting_week_id,sa.role,sa.participant_id,sa.is_draft,p.first_name,p.last_name FROM %i sa INNER JOIN %i p ON p.id = sa.participant_id WHERE sa.meeting_week_id IN ($placeholders) ORDER BY sa.meeting_week_id,sa.role,sa.id LIMIT 3001", ...$support_args ),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( Db::has_error() || ! is_array( $support_assignments ) || count( $support_assignments ) > 3000 ) {
				throw new \RuntimeException( 'The mobile schedule detail could not be read safely.' );
			}
		}
		if ( ! $sees_drafts ) {
			$assignments         = self::published_rows( $assignments );
			$support_assignments = self::published_rows( $support_assignments );
		}
		$assignments_by_part     = array();
		$slip_names_by_part_room = array();
		$waiting_assignments     = array();
		foreach ( $assignments as $assignment ) {
			if ( ! empty( $assignment['is_draft'] ) ) {
				$waiting_assignments[ (string) $assignment['id'] ] = true;
			}
			$classroom = (string) ( $assignment['classroom'] ?? 'main' );
			$assignments_by_part[ (string) $assignment['meeting_part_id'] ][] = array(
				'id'            => (string) $assignment['id'],
				'role'          => (string) $assignment['role'],
				'classroom'     => $classroom,
				'participantId' => (string) $assignment['participant_id'],
				'displayName'   => trim( (string) $assignment['first_name'] . ' ' . (string) $assignment['last_name'] ),
			);
			$slip_names_by_part_room[ (string) $assignment['meeting_part_id'] ][ $classroom ][ (string) $assignment['role'] ] = array(
				'firstName' => (string) $assignment['first_name'],
				'lastName'  => (string) $assignment['last_name'],
				'gender'    => (string) ( $assignment['gender'] ?? '' ),
				'draft'     => ! empty( $assignment['is_draft'] ),
			);
		}
		$parts_by_week = array();
		foreach ( $parts as $part ) {
			$part_assignments                                     = $assignments_by_part[ (string) $part['id'] ] ?? array();
			$parts_by_week[ (string) $part['meeting_week_id'] ][] = array(
				'id'                => (string) $part['id'],
				'section'           => (string) $part['section'],
				'partNumber'        => (int) $part['part_number'],
				'title'             => (string) $part['title'],
				'duration'          => null === $part['duration'] ? null : (int) $part['duration'],
				'partType'          => (string) $part['part_type'],
				'requiresAssistant' => ! empty( $part['requires_assistant'] ),
				'delegated'         => ! empty( $part['delegated'] ),
				'songNumber'        => null === $part['song_number'] ? null : (int) $part['song_number'],
				'startTimeOverride' => $part['start_time_override'],
				'assignments'       => $part_assignments,
			);
		}
		$stored_support_roles = array_map( static fn( array $assignment ): string => (string) $assignment['role'], $support_assignments );
		$support_labels       = Support_Roles::roster_labels( array_values( array_unique( $stored_support_roles ) ) );
		$support_by_week      = array();
		$support_names        = array();
		$support_waiting      = array();
		// Same gate as the WordPress weekly assignment message preview.
		$can_copy_support = array() !== $weeks
			&& $can_manage_support
			&& Support_Digests::current_user_may_copy();
		foreach ( $support_assignments as $assignment ) {
			$role       = (string) $assignment['role'];
			$definition = Support_Roles::definition( $role );
			$support_names[ (string) $assignment['meeting_week_id'] ][ $role ] = trim( (string) $assignment['first_name'] . ' ' . (string) $assignment['last_name'] );
			$support_row = array(
				'id'            => (string) $assignment['id'],
				'role'          => $role,
				'roleLabel'     => (string) ( $support_labels[ $role ] ?? $role . ' (removed from configuration)' ),
				'meetingScope'  => is_array( $definition ) ? (string) $definition['meetingScope'] : 'both',
				// A role disabled or removed in settings takes no new name, but its holder can be
				// cleared, as on the Support Roster page; absent before plugin 0.1.191.
				'roleEnabled'   => Support_Roles::is_enabled( $role ),
				'participantId' => (string) $assignment['participant_id'],
				'displayName'   => trim( (string) $assignment['first_name'] . ' ' . (string) $assignment['last_name'] ),
			);
			if ( ! empty( $assignment['is_draft'] ) ) {
				$support_row['draft'] = true;
				$support_waiting[ (string) $assignment['meeting_week_id'] ][] = $role;
			}
			$support_by_week[ (string) $assignment['meeting_week_id'] ][] = $support_row;
		}
		$classroom_count          = Settings::classroom_count();
		$congregation_name        = Congregation_Profile::congregation_name();
		$knows_classrooms         = '1' === $classrooms;
		$can_export_student_slips = false;
		if ( '1' === $slips && 'admin' === ( $device['mode'] ?? '' ) && $can_manage_schedule ) {
			try {
				$can_export_student_slips = Security::can_all_active_groups( Capabilities::MANAGE_MEETING_PROGRAM );
			} catch ( \Throwable ) {
				$can_export_student_slips = false;
			}
		}
		$out = array();
		foreach ( $weeks as $week ) {
			$id                      = (string) $week['id'];
			$calendar                = $week['_calendar'];
			$week_parts              = Schedule_Export::canonical_part_order(
				Schedule::project_circuit_visit_parts(
					$parts_by_week[ $id ] ?? array(),
					is_array( $calendar['circuitVisitProgram'] ?? null ) ? $calendar['circuitVisitProgram'] : null
				)
			);
			$policy                  = $week['_policy'];
			$midweek_cancelled       = true === $calendar['midweekCancelled'];
			$week_has_counselor_part = false;
			// Without the draft marks: publishing changes who sees a name, not the programme.
			$version_parts = $week_parts;
			foreach ( $week_parts as $candidate_part ) {
				if ( 'counselor' === (string) ( $candidate_part['partType'] ?? '' ) ) {
					$week_has_counselor_part = true;
					break;
				}
			}
			foreach ( $week_parts as &$part ) {
				$part['assignments'] = array_map(
					static fn( array $assignment ): array => isset( $waiting_assignments[ $assignment['id'] ] ) ? $assignment + array( 'draft' => true ) : $assignment,
					$part['assignments']
				);
				if ( ! $knows_classrooms ) {
					$part['assignments'] = self::assignments_with_room_names( $part['assignments'] );
				}
				$part['assignmentSlots'] = self::assignment_slots( $part, $policy, $classroom_count, $week_has_counselor_part, $knows_classrooms );
			}
			unset( $part );
			$week_payload = array(
				'id'                 => $id,
				'weekDate'           => (string) $week['week_date'],
				'bibleReading'       => (string) $week['bible_reading'],
				'nominalMeetingDate' => (string) $calendar['nominalMeeting'],
				'meetingDate'        => (string) $calendar['meeting'],
				'weekendDate'        => (string) $calendar['weekend'],
				'sundayDate'         => (string) $calendar['sunday'],
				// Neither meeting is held. Since schema 1.0.85 the next two say it for each.
				'cancelled'          => true === $calendar['cancelled'],
				'midweekCancelled'   => $midweek_cancelled,
				'weekendCancelled'   => true === $calendar['weekendCancelled'],
				'circuitVisit'       => true === $calendar['circuitVisit'],
				'rescheduled'        => true === $calendar['rescheduled'],
				'scheduleMonth'      => $policy['scheduleMonth'],
				'archived'           => $policy['archived'],
				'readOnly'           => $policy['readOnly'],
				'canEdit'            => $policy['canEdit'],
				'canClear'           => $policy['canClear'],
				'actionReasonCode'   => $policy['actionReasonCode'],
				'actionReason'       => $policy['actionReason'],
				'rowVersion'         => self::schedule_row_version( $week, $calendar, $version_parts ),
				'parts'              => $week_parts,
				'supportAssignments' => $support_by_week[ $id ] ?? array(),
				// The support roster's own rules; absent before plugin 0.1.191.
				'supportPolicy'      => $support_policies[ $id ],
				'supportCopy'        => $can_copy_support
					? Support_Digests::copy_blocks( $week, $calendar, $support_names[ $id ] ?? array(), $support_waiting[ $id ] ?? array() )
					: null,
			);
			if ( $can_export_student_slips && ! $midweek_cancelled ) {
				$slip_year  = (int) ( $week['year'] ?? 0 );
				$slip_month = (int) ( $week['month'] ?? 0 );
				if ( is_string( $policy['scheduleMonth'] ?? null ) && 1 === preg_match( '/^(\d{4})-(\d{2})$/', (string) $policy['scheduleMonth'], $period_match ) ) {
					$slip_year  = (int) $period_match[1];
					$slip_month = (int) $period_match[2];
				}
				$week_payload['studentSlips'] = Schedule_Export::student_slips_for_week(
					$id,
					$version_parts,
					$slip_names_by_part_room,
					(string) $calendar['meeting'],
					$congregation_name,
					$classroom_count,
					$slip_month,
					$slip_year
				);
			}
			$out[] = '1' === $meetings ? $week_payload : self::week_for_older_apps( $week_payload, $calendar );
		}
		$schedule = array(
			'contractVersion'      => self::SCHEDULE_CONTRACT_VERSION,
			'congregationName'     => Congregation_Profile::congregation_name(),
			'classroomCount'       => $classroom_count,
			'from'                 => $from,
			'to'                   => $to,
			'today'                => $site_now->format( 'Y-m-d' ),
			'timezone'             => $site_now->getTimezone()->getName(),
			'terminology'          => $terminology,
			'supportRoles'         => $support_roles,
			'serviceKinds'         => $service_kinds,
			'canManagePublicTalks' => $can_manage_public_talks,
			// The schedule PDF (GET /public-talks/schedule-pdf); absent before plugin 0.1.182.
			'canExportPublicTalks' => $can_manage_public_talks,
			'weeks'                => $out,
			'serviceAssignments'   => $service_assignments,
			'publicTalks'          => $public_talks,
			// The circuit overseer's weekend programme and the Watchtower
			// conductor (since plugin 0.1.325). Whoever manages the talks also
			// gets the weekends that still need a conductor.
			'weekends'             => Weekend_Meetings::between( $from, $to, $can_manage_public_talks, $sees_drafts ),
			// Months whose names wait to be published (since plugin 0.1.329): an
			// empty place in one says Not published yet.
			'unpublishedMonths'    => Schedule_Drafts::unpublished_months( $from, $to ),
		);
		if ( $sees_drafts ) {
			$schedule['drafts'] = Schedule_Drafts::overview( $planned_schedules, Schedule_Drafts::month_of( $from ), substr( $to, 0, 7 ), true );
		}
		// Outlines, speakers, auto-fill and import (GET /public-talk-programme); absent before plugin 0.1.201.
		$schedule['canManagePublicTalkProgramme'] = $can_manage_public_talks;
		// Meetings for field service and shepherding calls have their own
		// bundles; /schedule only says whether this phone may manage them
		// (absent before plugin 0.1.204, read as false). No new scope: the
		// routes recheck the account's capability on every call.
		$schedule['canManageFieldServiceMeetings'] = self::device_can_manage( $device, self::FIELD_SERVICE_WRITE_SCOPE, Capabilities::MANAGE_FIELD_SERVICE );
		// Stays Coordinator-only: Android before 0.67.0 and older web pages show
		// Delete on every call when this is true. Elders who are not the
		// Coordinator are told by GET /me canManageShepherding (since 0.1.235),
		// which new clients OR with this flag.
		$schedule['canManageShepherding'] = self::device_can_delete_shepherding( $device );
		// Service Overseer group visits (since plugin 0.1.206): Coordinators
		// and Service Overseers schedule and export them under schedule:read.
		// A check that fails leaves the flag off rather than the schedule
		// unloaded; every group-visit route checks again anyway.
		try {
			$schedule['canManageGroupVisits'] = self::device_can_manage_group_visits( $device );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_schedule', 'group_visits_access_unreadable' );
			$schedule['canManageGroupVisits'] = false;
		}
		// The groups a talk editor may name for hospitality (since plugin 0.1.192).
		if ( $can_manage_public_talks ) {
			$schedule['hospitalityGroupChoices'] = Groups::labels_and_choices()['choices'];
		}
		return '1' === $drafts ? $schedule : self::drafts_for_older_apps( $schedule, $sees_drafts );
	}

	/**
	 * The meeting weeks whose midweek or weekend meeting falls in a date range,
	 * in calendar order, each with its operational calendar state in `_calendar`
	 * and whether its midweek meeting is in the range in `_meeting_in_range`.
	 * GET /schedule and GET /assignments both resolve their weeks here, so the
	 * two cannot disagree about which weeks a range holds.
	 *
	 * Weeks are read by stored year, one year either side of the range: the
	 * stored month is not authoritative (the real dates come from the week
	 * label) and an older row can be stored under the year before or after its
	 * own (Schedule_Period::storage_year_window()), so a narrower window could
	 * miss a week. Only the weeks that overlap the range go through the event
	 * calendar; a circuit visit moves a meeting inside its own week.
	 *
	 * @param string $from      First date (Y-m-d).
	 * @param string $to        Last date (Y-m-d).
	 * @param bool   $full_rows Whether to read every week column (GET /schedule)
	 *                          or only those the dates need.
	 * @return array{0:list<array<string,mixed>>,1:array<string,array<string,mixed>>} The weeks, and the calendar state by week ID of every week that overlaps the range.
	 * @throws \RuntimeException When the weeks cannot be read safely or an in-range week has duplicate circuit-visit events.
	 */
	private static function schedule_weeks_in_range( string $from, string $to, bool $full_rows ): array {
		global $wpdb;
		$from_year = (int) substr( $from, 0, 4 ) - 1;
		$to_year   = (int) substr( $to, 0, 4 ) + 1;
		Db::clear_error();
		$week_rows = $full_rows
			? $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE year BETWEEN %d AND %d ORDER BY year, month, week_date LIMIT 1001', Tables::name( 'meeting_weeks' ), $from_year, $to_year ),
				ARRAY_A
			)
			: $wpdb->get_results(
				$wpdb->prepare( 'SELECT id, week_date, month, year FROM %i WHERE year BETWEEN %d AND %d ORDER BY year, month, week_date LIMIT 1001', Tables::name( 'meeting_weeks' ), $from_year, $to_year ),
				ARRAY_A
			);
		if ( Db::has_error() || ! is_array( $week_rows ) || count( $week_rows ) > 1000 ) {
			throw new \RuntimeException( 'The mobile schedule could not be read safely.' );
		}
		$sorted_weeks  = Schedule::sort_week_rows( $week_rows );
		$nominal_dates = array();
		foreach ( $sorted_weeks as $week ) {
			$dates = Support_Digests::resolved_dates( $week );
			if ( null !== $dates && $dates['end'] >= $from && $dates['start'] <= $to ) {
				$nominal_dates[ (string) $week['id'] ] = $dates;
			}
		}
		$calendar_states = Support_Digests::operational_week_states( $nominal_dates );
		$weeks           = array();
		foreach ( $sorted_weeks as $week ) {
			$id               = (string) $week['id'];
			$calendar         = $calendar_states[ $id ] ?? null;
			$meeting_in_range = null !== $calendar && self::date_in_range( (string) $calendar['meeting'], $from, $to );
			$weekend_in_range = null !== $calendar && self::date_in_range( (string) $calendar['weekend'], $from, $to );
			if ( null === $calendar || ( ! $meeting_in_range && ! $weekend_in_range ) ) {
				continue;
			}
			if ( true === ( $calendar['circuitVisitConflict'] ?? false ) ) {
				throw new \RuntimeException( 'Resolve the duplicate circuit-visit events for this meeting week before syncing its schedule.' );
			}
			$week['_calendar']         = $calendar;
			$week['_meeting_in_range'] = $meeting_in_range;
			$weeks[]                   = $week;
		}
		return array( $weeks, $calendar_states );
	}

	/**
	 * A week with one cancelled meeting, for an app that only knows whole weeks as cancelled.
	 *
	 * Calling the week cancelled would hide a meeting that is held, so the text
	 * under its date says which one is not. The programme of a cancelled midweek
	 * meeting is left out: such an app would show it as if it were held.
	 *
	 * @param array<string,mixed> $payload  Mobile week projection.
	 * @param array<string,mixed> $calendar Operational calendar state.
	 * @return array<string,mixed>
	 */
	private static function week_for_older_apps( array $payload, array $calendar ): array {
		if ( $payload['midweekCancelled'] === $payload['weekendCancelled'] ) {
			return $payload;
		}
		if ( $payload['midweekCancelled'] ) {
			$payload['parts']        = array();
			$payload['bibleReading'] = 'No midweek meeting this week: ' . (string) ( $calendar['midweekCancellingLabels'][0] ?? 'special event' );
			return $payload;
		}
		$payload['bibleReading'] = trim(
			$payload['bibleReading'] . ' (no weekend meeting this week: ' . (string) ( $calendar['weekendCancellingLabels'][0] ?? 'special event' ) . ')'
		);
		return $payload;
	}

	/**
	 * A schedule with names that wait to be published, for an app that shows no draft marks.
	 *
	 * Whoever plans a schedule reads it beside each name that waits: the names
	 * are the only fields every older app and web page shows. Everyone else got
	 * no such name, so the text under the week's date says why the parts are empty.
	 *
	 * @param array<string,mixed> $schedule    GET /schedule for an app that knows drafts.
	 * @param bool                $sees_drafts Whether the phone gets the names that wait.
	 * @return array<string,mixed>
	 */
	private static function drafts_for_older_apps( array $schedule, bool $sees_drafts ): array {
		if ( ! $sees_drafts ) {
			foreach ( $schedule['weeks'] as &$week ) {
				if ( array() !== $week['parts'] && ! $week['midweekCancelled'] && in_array( $week['scheduleMonth'], $schedule['unpublishedMonths'][ Schedule_Drafts::MIDWEEK ], true ) ) {
					$week['bibleReading'] .= self::OLDER_APP_WEEK_SUFFIX;
				}
			}
			unset( $week );
			return $schedule;
		}
		$mark = static function ( ?array $row, string $name ): ?array {
			if ( null !== $row && ! empty( $row['draft'] ) ) {
				$row[ $name ] .= self::OLDER_APP_DRAFT_SUFFIX;
			}
			return $row;
		};
		foreach ( $schedule['weeks'] as &$week ) {
			foreach ( $week['parts'] as &$part ) {
				$part['assignments'] = array_map( static fn( array $assignment ): ?array => $mark( $assignment, 'displayName' ), $part['assignments'] );
				foreach ( $part['assignmentSlots'] as &$slot ) {
					$slot['assignment'] = $mark( $slot['assignment'], 'displayName' );
				}
				unset( $slot );
			}
			unset( $part );
			$week['supportAssignments'] = array_map( static fn( array $assignment ): ?array => $mark( $assignment, 'displayName' ), $week['supportAssignments'] );
		}
		unset( $week );
		foreach ( $schedule['serviceAssignments'] as &$assignment ) {
			// A cart duty is a whole group's and names nobody.
			$assignment = $mark( $assignment, null === $assignment['participantName'] ? 'groupLabel' : 'participantName' );
		}
		unset( $assignment );
		foreach ( $schedule['publicTalks'] as &$talk ) {
			foreach (
				array(
					'speaker'          => 'speakerName',
					'chairman'         => 'chairmanName',
					'watchtowerReader' => 'watchtowerReaderName',
				) as $role => $name
			) {
				if ( in_array( $role, $talk['draftRoles'] ?? array(), true ) && '' !== (string) $talk[ $name ] ) {
					$talk[ $name ] .= self::OLDER_APP_DRAFT_SUFFIX;
				}
			}
			if ( in_array( 'host', $talk['draftRoles'] ?? array(), true ) && '' !== (string) ( $talk['hospitality']['hostName'] ?? '' ) ) {
				$talk['hospitality']['hostName'] .= self::OLDER_APP_DRAFT_SUFFIX;
			}
		}
		unset( $talk );
		foreach ( $schedule['weekends'] as &$weekend ) {
			$weekend['conductor'] = $mark( $weekend['conductor'], 'name' );
		}
		unset( $weekend );
		return $schedule;
	}

	/**
	 * Derive a mobile schedule revision from public operational state only.
	 *
	 * Event notes are private coordinator metadata. They neither change the
	 * programme nor belong in a value observable by a paired mobile client.
	 * Keeping an explicit allowlist also prevents future event metadata from
	 * silently becoming part of this revision oracle.
	 *
	 * @param array<string,mixed>       $week    Meeting-week row.
	 * @param array<string,mixed>       $calendar Validated operational calendar state.
	 * @param list<array<string,mixed>> $parts   Public projected parts before assignment-slot controls are added.
	 */
	private static function schedule_row_version( array $week, array $calendar, array $parts ): string {
		$circuit_program = null;
		if ( is_array( $calendar['circuitVisitProgram'] ?? null ) ) {
			$program         = $calendar['circuitVisitProgram'];
			$circuit_program = array(
				'id'                  => $program['id'] ?? null,
				'type'                => $program['type'] ?? null,
				'label'               => $program['label'] ?? null,
				'startDate'           => $program['startDate'] ?? null,
				'endDate'             => $program['endDate'] ?? null,
				'weekStart'           => $program['weekStart'] ?? null,
				'weekEnd'             => $program['weekEnd'] ?? null,
				'nominalMeetingDate'  => $program['nominalMeetingDate'] ?? null,
				'meetingDate'         => $program['meetingDate'] ?? null,
				'circuitOverseerName' => $program['circuitOverseerName'] ?? null,
				'serviceTalkTitle'    => $program['serviceTalkTitle'] ?? null,
				'closingSongNumber'   => $program['closingSongNumber'] ?? null,
			);
		}

		$public_calendar = array(
			'start'                => $calendar['start'] ?? null,
			'end'                  => $calendar['end'] ?? null,
			'nominalMeeting'       => $calendar['nominalMeeting'] ?? null,
			'meeting'              => $calendar['meeting'] ?? null,
			'effectiveMeeting'     => $calendar['effectiveMeeting'] ?? null,
			'weekend'              => $calendar['weekend'] ?? null,
			'sunday'               => $calendar['sunday'] ?? null,
			'cancelled'            => true === ( $calendar['cancelled'] ?? false ),
			'circuitVisit'         => true === ( $calendar['circuitVisit'] ?? false ),
			'circuitVisitConflict' => true === ( $calendar['circuitVisitConflict'] ?? false ),
			'rescheduled'          => true === ( $calendar['rescheduled'] ?? false ),
			'circuitVisitProgram'  => $circuit_program,
		);
		// Only when it is the one meeting cancelled (a cancelled midweek meeting
		// shows as no effective date): every other week keeps its revision.
		if ( true === ( $calendar['weekendCancelled'] ?? false ) && true !== ( $calendar['cancelled'] ?? false ) ) {
			$public_calendar['weekendCancelled'] = true;
		}
		$encoded = wp_json_encode(
			array( $week['updated_at'] ?? null, $public_calendar, $parts ),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'The mobile schedule revision could not be encoded safely.' );
		}
		return hash( 'sha256', $encoded );
	}

	/**
	 * Return date-bounded, public operational service assignments: all of them,
	 * or, for GET /assignments, only one publisher's own and his group's
	 * cart-group duties.
	 *
	 * @param string      $from           First date (Y-m-d).
	 * @param string      $to             Last date (Y-m-d).
	 * @param bool        $can_manage     Whether this device may manage service assignments.
	 * @param string|null $participant_id Only this publisher's assignments, when given.
	 * @param int         $group_id       With a publisher: also this group's cart-group duties.
	 * @param bool        $with_drafts    Whether to add those that wait to be published.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When service assignments cannot be read safely.
	 */
	private static function service_schedule( string $from, string $to, bool $can_manage, ?string $participant_id = null, int $group_id = 0, bool $with_drafts = false ): array {
		global $wpdb;
		$args      = array( Tables::name( 'service_schedule_assignments' ), Tables::name( 'groups' ), Tables::name( 'participants' ), $from, $to );
		$scope_sql = '';
		if ( null !== $participant_id ) {
			$scope_sql = 'AND (a.participant_id = %s OR (a.kind = %s AND a.group_id = %d))';
			array_push( $args, $participant_id, Service_Schedule::CART_GROUP, $group_id );
		}
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A fixed optional condition with its own placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id,a.kind,a.slot_key,a.assignment_date,a.group_id,a.participant_id,a.row_version,a.is_draft,
				 g.label AS group_label,g.active AS group_active,g.deleted_at AS group_deleted_at,
				 p.group_id AS participant_group_id,p.first_name,p.last_name,p.active AS participant_active,p.is_elder,p.is_ministerial_servant,
				 p.join_date,p.leave_date,p.away_periods,p.private_payload_encrypted
				 FROM %i a INNER JOIN %i g ON g.id = a.group_id
				 LEFT JOIN %i p ON p.id = a.participant_id
				 WHERE a.assignment_date BETWEEN %s AND %s $scope_sql
				 ORDER BY a.assignment_date,a.kind,a.id LIMIT 1001",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 1000 ) {
			throw new \RuntimeException( 'The mobile service schedule could not be read safely.' );
		}
		return Service_Schedule::mobile_projections( $with_drafts ? $rows : self::published_rows( $rows ), $can_manage );
	}

	/**
	 * The names that everybody sees, of rows some of which wait to be published.
	 *
	 * @param array $rows Rows with is_draft of one of the schedules.
	 * @phpstan-param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	private static function published_rows( array $rows ): array {
		return array_values( array_filter( $rows, static fn( array $row ): bool => empty( $row['is_draft'] ) ) );
	}

	/**
	 * Return date-bounded public-talk programme details without private speaker
	 * data: every talk, or, for GET /assignments, only the talks one publisher
	 * has a part in, or only the first talk that is not cancelled.
	 *
	 * A talk whose weekend meeting an event cancels is not taking place. Whoever
	 * manages the talks still gets it, marked `weekendCancelled`, so that it can
	 * be moved. Its own people get it as a cancelled part, which no app counts as
	 * a next part or reminds of. Everyone else's schedule leaves it out: the week
	 * and the event say that there is no weekend meeting.
	 *
	 * On the weekend of a circuit overseer's visit he gives the talk. Whoever
	 * manages the talks still gets the planned one, marked `displacedByVisit`, so
	 * that it can be moved. Everyone else gets his talk in its place, with the chairman
	 * and the reader, so that no app names a speaker who does not speak. Its own
	 * people get their own talk; self_assignments() cancels the speaker's part.
	 *
	 * Without $with_drafts the names that wait to be published are empty, and a
	 * talk of which nothing is published is left out. Only the next talk is still
	 * given then, with `speaker` in its draftRoles, so that nobody takes a later
	 * one for the next.
	 *
	 * @param string      $from           First date (Y-m-d).
	 * @param string      $to             Last date (Y-m-d).
	 * @param bool        $manager        Whether the phone manages public talks.
	 * @param string|null $participant_id Only talks this publisher speaks at, chairs or reads at, and livestreams he prays at, when given.
	 * @param bool        $next_only      Only the first talk in the range that is not cancelled.
	 * @param bool        $with_drafts    Whether to give the names that wait to be published.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When public talks cannot be read safely.
	 */
	private static function public_talk_schedule( string $from, string $to, bool $manager = false, ?string $participant_id = null, bool $next_only = false, bool $with_drafts = false ): array {
		global $wpdb;
		$args      = array( Tables::name( 'public_talks' ), ...array_fill( 0, 5, Tables::name( 'participants' ) ), ...array( $from, $to ) );
		$scope_sql = '';
		if ( null !== $participant_id ) {
			$scope_sql .= ' AND (t.speaker_participant_id = %s OR t.chairman_participant_id = %s OR t.watchtower_reader_participant_id = %s OR t.opening_prayer_participant_id = %s OR t.closing_prayer_participant_id = %s OR (t.is_local = 0 AND EXISTS (SELECT 1 FROM %i host WHERE host.talk_id = t.id AND host.participant_id = %s)))';
			array_push( $args, ...array_fill( 0, 5, $participant_id ), ...array( Tables::name( 'public_talk_hosts' ), $participant_id ) );
		}
		if ( $next_only ) {
			$scope_sql .= ' AND t.status <> %s';
			$args[]     = 'cancelled';
		}
		$args[] = 1001;
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed optional conditions with their own placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.*,speaker.first_name AS linked_speaker_first_name,speaker.last_name AS linked_speaker_last_name,
				 chairman.first_name AS chairman_first_name,chairman.last_name AS chairman_last_name,
				 reader.first_name AS watchtower_reader_first_name,reader.last_name AS watchtower_reader_last_name,
				 opening.first_name AS opening_prayer_first_name,opening.last_name AS opening_prayer_last_name,
				 closing.first_name AS closing_prayer_first_name,closing.last_name AS closing_prayer_last_name
				 FROM %i t
				 LEFT JOIN %i speaker ON speaker.id = t.speaker_participant_id
				 LEFT JOIN %i chairman ON chairman.id = t.chairman_participant_id
				 LEFT JOIN %i reader ON reader.id = t.watchtower_reader_participant_id
				 LEFT JOIN %i opening ON opening.id = t.opening_prayer_participant_id
				 LEFT JOIN %i closing ON closing.id = t.closing_prayer_participant_id
				 WHERE t.date BETWEEN %s AND %s$scope_sql ORDER BY t.date,t.created_at,t.id LIMIT %d",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 1000 ) {
			throw new \RuntimeException( 'The mobile public-talk schedule could not be read safely.' );
		}
		$dates   = array_map( 'strval', array_column( $rows, 'date' ) );
		$without = Public_Talks::dates_without_meeting( $dates );
		$visits  = Weekend_Meetings::visits( $dates, $with_drafts );
		if ( $next_only || ( ! $manager && null === $participant_id ) ) {
			$rows = array_values( array_filter( $rows, static fn( array $row ): bool => ! isset( $without[ (string) $row['date'] ] ) ) );
		}
		// Beside the circuit overseer's own talk, one that has to be moved would show him twice.
		if ( $next_only || ( ! $manager && null === $participant_id ) ) {
			$rows = array_values( array_filter( $rows, static fn( array $row ): bool => in_array( $visits[ (string) $row['date'] ]['talkId'] ?? null, array( null, (string) $row['id'] ), true ) ) );
		}
		if ( ! $with_drafts ) {
			$rows   = self::with_published_hosts( $rows );
			$hidden = array_filter( $rows, static fn( array $row ): bool => Public_Talks::is_hidden_from_publishers( $row ) );
			if ( $next_only ) {
				// On the weekend of a visit he speaks, whatever waits there: next_public_talk() names him.
				$hidden = array_filter( $hidden, static fn( array $row ): bool => isset( $visits[ (string) $row['date'] ] ) );
			}
			$rows = array_values( array_diff_key( $rows, $hidden ) );
		}
		if ( $next_only ) {
			$rows = array_slice( $rows, 0, 1 );
		}
		// A cancelled talk would hide that the circuit overseer speaks that day.
		if ( ! $manager && null === $participant_id ) {
			$rows = array_values( array_filter( $rows, static fn( array $row ): bool => 'cancelled' !== (string) $row['status'] || ! isset( $visits[ (string) $row['date'] ] ) ) );
		}
		return array_map(
			static function ( array $row ) use ( $manager, $without, $visits, $participant_id, $next_only, $with_drafts ): array {
				$talk              = Public_Talks::mobile_projection( $row, $manager, $with_drafts );
				$weekend_cancelled = isset( $without[ (string) $row['date'] ] );
				$visit             = $visits[ (string) $row['date'] ] ?? null;
				if ( $manager ) {
					$talk['weekendCancelled'] = $weekend_cancelled;
					$talk['displacedByVisit'] = Weekend_Meetings::displaces( $visit, $talk );
				} elseif ( $weekend_cancelled ) {
					$talk['status'] = 'cancelled';
				}
				return null !== $visit && ( $next_only || ( ! $manager && null === $participant_id ) )
					? self::visit_talk( $talk, $visit )
					: $talk;
			},
			$rows
		);
	}

	/**
	 * Talks whose speaker waits to be published, each with its host when
	 * everybody may know him: then the talk is not hidden from publishers.
	 *
	 * @param array $rows Talk rows.
	 * @phpstan-param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When the hosts cannot be read safely.
	 */
	private static function with_published_hosts( array $rows ): array {
		$waiting = array_filter( $rows, static fn( array $row ): bool => Public_Talks::role_waits( $row, 'speaker' ) );
		$hosts   = array() === $waiting ? array() : Public_Talk_Hospitality::hosts_by_talk( array_map( 'strval', array_column( $waiting, 'id' ) ) );
		return array_map(
			static function ( array $row ) use ( $hosts ): array {
				$host = $hosts[ (string) $row['id'] ]['participantId'] ?? null;
				return null === $host ? $row : array( 'hospitality_host_participant_id' => $host ) + $row;
			},
			$rows
		);
	}

	/**
	 * A planned talk on the weekend of a visit, as it takes place: the circuit
	 * overseer speaks, and the chairman and the reader keep their parts.
	 *
	 * @param array<string,mixed> $talk  Mobile talk projection.
	 * @param array<string,mixed> $visit One Weekend_Meetings::visits() entry.
	 * @return array<string,mixed>
	 */
	private static function visit_talk( array $talk, array $visit ): array {
		if ( isset( $talk['status'] ) && Weekend_Meetings::displaces( $visit, $talk ) ) {
			// Somebody may host the speaker whose talk has to be moved, but nobody
			// the circuit overseer. with_hospitality() keeps what stands here.
			$talk['hospitality'] = array(
				'canOffer' => false,
				'arranged' => false,
				'mine'     => false,
			);
		}
		// That he speaks is known from the event, whether or not the planned talk is published.
		if ( isset( $talk['draftRoles'] ) ) {
			$talk['draftRoles'] = array_values( array_diff( $talk['draftRoles'], array( 'speaker' ) ) );
			if ( array() === $talk['draftRoles'] ) {
				unset( $talk['draftRoles'] );
			}
		}
		return array_merge(
			$talk,
			array(
				'talkNumber'           => null,
				'title'                => $visit['publicTalkTitle'] ?? Weekend_Meetings::TITLE_TO_BE_ANNOUNCED,
				'speakerName'          => $visit['overseerName'] ?? 'Circuit overseer',
				'isLocal'              => false,
				'speakerParticipantId' => null,
				// The song of a talk that has to be moved is not his.
				'songNumber'           => ( $talk['id'] ?? null ) === $visit['talkId'] ? $talk['songNumber'] : null,
			)
		);
	}

	/**
	 * Recheck whether the current binding may advertise one mutation family.
	 *
	 * Signed write routes repeat the same capability check; this projection check
	 * only keeps stale or view-only controls out of the app.
	 *
	 * @param array<string,mixed> $device     Current authenticated mobile device.
	 * @param string              $scope      Required stored mobile scope.
	 * @param string              $capability Current WordPress capability.
	 */
	private static function device_can_manage( array $device, string $scope, string $capability ): bool {
		return 'admin' === (string) ( $device['mode'] ?? '' )
			&& in_array( $scope, self::scopes( (string) ( $device['scopes'] ?? '' ) ), true )
			&& true === Access::permission( $capability );
	}

	/**
	 * Whether a phone gets the names that wait to be published.
	 *
	 * Whoever plans at least one of the four schedules sees the names of all
	 * four, marked as a draft. Nobody else learns that a name is there.
	 *
	 * @param array<string,mixed> $device Current authenticated mobile device.
	 */
	public static function sees_drafts( array $device ): bool {
		return array() !== self::planned_schedules( $device );
	}

	/**
	 * Which of the four schedules that stay a draft until they are published
	 * this phone plans, and so publishes.
	 *
	 * @param array<string,mixed> $device Current authenticated mobile device.
	 * @return list<string> In the order of Schedule_Drafts::CAPABILITIES.
	 */
	private static function planned_schedules( array $device ): array {
		return array_values(
			array_filter(
				array_keys( Schedule_Drafts::CAPABILITIES ),
				static fn( string $kind ): bool => self::device_can_manage( $device, self::SCHEDULE_DRAFT_SCOPES[ $kind ], Schedule_Drafts::CAPABILITIES[ $kind ] )
			)
		);
	}

	/**
	 * Return public, configured meeting terminology for accessible client labels.
	 *
	 * @param array<string,mixed> $profile Validated congregation profile.
	 * @return array<string,string>
	 */
	private static function schedule_terminology( array $profile ): array {
		$midweek_day       = (string) $profile['midweekMeetingDay'];
		$weekend_day       = (string) $profile['weekendMeetingDay'];
		$midweek_day_label = Congregation_Profile::weekday_label( $midweek_day );
		$weekend_day_label = Congregation_Profile::weekday_label( $weekend_day );
		return array(
			'midweekMeetingDay'      => $midweek_day,
			'midweekMeetingDayLabel' => $midweek_day_label,
			'midweekMeetingLabel'    => $midweek_day_label . ' meeting',
			'weekendMeetingDay'      => $weekend_day,
			'weekendMeetingDayLabel' => $weekend_day_label,
			'weekendMeetingLabel'    => $weekend_day_label . ' meeting',
			'publicTalkLabel'        => 'Public talk',
		);
	}

	/**
	 * Return only display metadata for configured support roles.
	 *
	 * @return array<string,array{label:string,enabled:bool,meetingScope:string}>
	 */
	private static function support_role_metadata(): array {
		$out = array();
		foreach ( Support_Roles::all() as $role => $definition ) {
			$out[ $role ] = array(
				'label'        => (string) $definition['label'],
				'enabled'      => true === $definition['enabled'],
				'meetingScope' => (string) $definition['meetingScope'],
			);
		}
		return $out;
	}

	/**
	 * Return only display metadata for configured service schedule kinds.
	 *
	 * @param array<string,mixed> $profile Validated congregation profile.
	 * @return array<string,array{label:string,enabled:bool}>
	 */
	private static function service_kind_metadata( array $profile ): array {
		$definitions = $profile['serviceScheduleKinds'] ?? null;
		if ( ! is_array( $definitions ) ) {
			throw new \RuntimeException( 'The service schedule kind configuration is invalid.' );
		}
		$out = array();
		foreach ( $definitions as $kind => $definition ) {
			if ( ! is_string( $kind ) || ! is_array( $definition ) || ! isset( $definition['label'], $definition['enabled'] ) ) {
				throw new \RuntimeException( 'The service schedule kind configuration is invalid.' );
			}
			$out[ $kind ] = array(
				'label'   => (string) $definition['label'],
				'enabled' => true === $definition['enabled'],
			);
		}
		return $out;
	}

	/**
	 * Read validated archived schedule months without widening participant access
	 * to the console settings endpoint.
	 *
	 * @return list<string> Sorted YYYY-MM schedule periods.
	 */
	private static function schedule_archived_months(): array {
		return Settings::archived_months( 'scheduleArchivedMonths' );
	}

	/**
	 * Project the exact server-side edit policy for one meeting week.
	 *
	 * Cancelled weeks still permit clearing a stale assignment. Archived weeks and
	 * view-only devices permit neither creation, replacement, nor clearing.
	 *
	 * @param array<string,mixed> $week            Stored meeting-week row.
	 * @param array<string,mixed> $calendar        Operational calendar state.
	 * @param bool                $can_manage      Current meeting-program authority.
	 * @param array<string,bool>  $archived_months Archived period lookup.
	 * @return array{scheduleMonth:?string,archived:bool,readOnly:bool,canEdit:bool,canClear:bool,actionReasonCode:?string,actionReason:?string}
	 */
	private static function meeting_week_action_policy( array $week, array $calendar, bool $can_manage, array $archived_months ): array {
		$period      = Schedule_Period::for_week( $week );
		$period_key  = null === $period ? null : (string) $period['key'];
		$archived    = null !== $period_key && isset( $archived_months[ $period_key ] );
		$cancelled   = true === ( $calendar['midweekCancelled'] ?? false );
		$read_only   = ! $can_manage || $archived || null === $period_key;
		$can_edit    = ! $read_only && ! $cancelled;
		$can_clear   = ! $read_only;
		$reason_code = null;
		$reason      = null;
		if ( ! $can_manage ) {
			$reason_code = 'device_read_only';
			$reason      = 'This connected device has view-only access to meeting assignments.';
		} elseif ( null === $period_key ) {
			$reason_code = 'week_date_unresolved';
			$reason      = 'This meeting week cannot be changed until its date is resolved.';
		} elseif ( $archived ) {
			$reason_code = 'schedule_month_archived';
			$reason      = Schedule::ARCHIVED_MONTH_MESSAGE;
		} elseif ( $cancelled ) {
			$reason_code = 'schedule_week_cancelled';
			$reason      = true === ( $calendar['cancelled'] ?? false )
				? 'This meeting week is cancelled. Existing assignments can be cleared, but nobody new can be assigned.'
				: 'The midweek meeting is cancelled this week. Existing assignments can be cleared, but nobody new can be assigned.';
		}
		return array(
			'scheduleMonth'    => $period_key,
			'archived'         => $archived,
			'readOnly'         => $read_only,
			'canEdit'          => $can_edit,
			'canClear'         => $can_clear,
			'actionReasonCode' => $reason_code,
			'actionReason'     => $reason,
		);
	}

	/**
	 * Put the auxiliary classroom beside each name, for an app that shows no room.
	 *
	 * The name is the only field every older app and web page shows.
	 *
	 * @param list<array<string,mixed>> $assignments Mobile assignment projections of one part.
	 * @return list<array<string,mixed>>
	 */
	private static function assignments_with_room_names( array $assignments ): array {
		return array_map(
			static function ( array $assignment ): array {
				if ( 'main' !== $assignment['classroom'] ) {
					$assignment['displayName'] .= ' (' . Schedule::classroom_label( $assignment['classroom'] ) . ')';
				}
				return $assignment;
			},
			$assignments
		);
	}

	/**
	 * Project authoritative mutable roles, including empty assignment slots.
	 *
	 * @param array<string,mixed> $part                    Mobile part projection.
	 * @param array<string,mixed> $policy                  Week action policy.
	 * @param int                 $classroom_count         Configured classroom count.
	 * @param bool                $week_has_counselor_part Whether the week has a dedicated counselor part.
	 * @param bool                $knows_classrooms        Whether the app sends the classroom when it saves. Without
	 *                                                     it, auxiliary slots are left out when empty and read-only
	 *                                                     when filled.
	 * @return list<array<string,mixed>>
	 */
	private static function assignment_slots( array $part, array $policy, int $classroom_count = 1, bool $week_has_counselor_part = false, bool $knows_classrooms = true ): array {
		if ( 'serviceTalk' === ( $part['circuitVisitRole'] ?? null ) ) {
			return array();
		}
		$assignments_by_slot = array();
		foreach ( $part['assignments'] as $assignment ) {
			$classroom = (string) ( $assignment['classroom'] ?? 'main' );
			$role      = (string) $assignment['role'];
			$assignments_by_slot[ $classroom . '|' . $role ] = $assignment;
		}
		$delegated         = true === ( $part['delegated'] ?? false );
		$delegated_message = 'This part is delegated to another authorized overseer. Existing assignments can be cleared, but nobody new can be assigned.';
		$slots             = Schedule::slots_for_part(
			array(
				'part_type'          => (string) $part['partType'],
				'section'            => (string) ( $part['section'] ?? '' ),
				'requires_assistant' => true === $part['requiresAssistant'] ? 1 : 0,
			),
			$classroom_count,
			$week_has_counselor_part
		);
		$out               = array();
		foreach ( $slots as $slot ) {
			$role                     = $slot['role'];
			$classroom                = $slot['classroom'];
			$slot_key                 = $classroom . '|' . $role;
			$assignment               = $assignments_by_slot[ $slot_key ] ?? null;
			$delegated_policy_applies = $delegated && true === $policy['canClear'];
			unset( $assignments_by_slot[ $slot_key ] );
			if ( 'main' !== $classroom && ! $knows_classrooms ) {
				if ( is_array( $assignment ) ) {
					$out[] = self::older_app_classroom_slot( $assignment, $policy );
				}
				continue;
			}
			$out[] = array(
				'role'             => $role,
				'classroom'        => $classroom,
				'assignment'       => $assignment,
				'canChange'        => ! $delegated && true === $policy['canEdit'],
				'canClear'         => is_array( $assignment ) && true === $policy['canClear'],
				'actionReasonCode' => $delegated_policy_applies ? 'part_delegated' : $policy['actionReasonCode'],
				'actionReason'     => $delegated_policy_applies ? $delegated_message : $policy['actionReason'],
			);
		}
		foreach ( $assignments_by_slot as $assignment ) {
			$role       = (string) $assignment['role'];
			$classroom  = (string) ( $assignment['classroom'] ?? 'main' );
			$is_derived = 'chairman' === $role
				&& in_array( (string) $part['partType'], Schedule::CHAIRMAN_DERIVED_TYPES, true );
			// An app that knows only the main hall could not say which classroom to clear.
			$can_clear = ! $is_derived && true === $policy['canClear'] && ( $knows_classrooms || 'main' === $classroom );
			$out[]     = array(
				'role'             => $role,
				'classroom'        => $classroom,
				'assignment'       => $assignment,
				'canChange'        => false,
				'canClear'         => $can_clear,
				'actionReasonCode' => $is_derived ? 'derived_assignment' : 'assignment_read_only',
				'actionReason'     => match ( true ) {
					$is_derived => 'This assignment follows the meeting chairman automatically.',
					$can_clear => 'This is no longer part of the schedule. The name can only be cleared.',
					default => 'This saved assignment cannot be changed from the app.',
				},
			);
		}
		return $out;
	}

	/**
	 * One filled auxiliary classroom slot for an app that knows only the main hall.
	 *
	 * @param array<string,mixed> $assignment Mobile assignment projection.
	 * @param array<string,mixed> $policy     Week action policy.
	 * @return array<string,mixed>
	 */
	private static function older_app_classroom_slot( array $assignment, array $policy ): array {
		$may_change = true === $policy['canEdit'] || true === $policy['canClear'];
		return array(
			'role'             => (string) $assignment['role'],
			'classroom'        => (string) $assignment['classroom'],
			'assignment'       => $assignment,
			'canChange'        => false,
			'canClear'         => false,
			'actionReasonCode' => $may_change ? 'assignment_read_only' : $policy['actionReasonCode'],
			'actionReason'     => $may_change
				? 'This assignment is in ' . Schedule::classroom_label( (string) $assignment['classroom'] ) . '. Update the app, or reload the page, to change it.'
				: $policy['actionReason'],
		);
	}

	/** Return a stable plain-language meeting assignment role label. */
	private static function assignment_role_label( string $role ): string {
		return match ( $role ) {
			'speaker' => 'Speaker',
			'student' => 'Student',
			'assistant' => 'Assistant',
			'reader' => 'Reader',
			'conductor' => 'Conductor',
			'chairman' => 'Chairman',
			'counselor' => 'Auxiliary Classroom Counselor',
			'prayer' => 'Prayer',
			default => $role,
		};
	}

	/** Return a stable plain-language weekend programme role label. */
	private static function public_talk_role_label( string $role ): string {
		return match ( $role ) {
			'speaker' => 'Speaker',
			'chairman' => 'Chairman',
			'watchtower_reader' => 'Watchtower reader',
			'opening_prayer' => 'Opening prayer',
			'closing_prayer' => 'Closing prayer',
			Watchtower_Conductors::ROLE => Watchtower_Conductors::LABEL,
			'hospitality_host' => 'Hospitality host',
			default => $role,
		};
	}

	/** Whether one strict ISO date falls inside an inclusive validated range. */
	private static function date_in_range( string $date, string $from, string $to ): bool {
		return $date >= $from && $date <= $to;
	}

	/**
	 * Whether one support duty applies to a meeting date inside the request.
	 *
	 * @param array<string,mixed> $week       Mobile week projection.
	 * @param array<string,mixed> $assignment Mobile support-assignment projection.
	 */
	private static function support_assignment_in_range( array $week, array $assignment, string $from, string $to ): bool {
		$meeting_in_range = self::date_in_range( (string) $week['meetingDate'], $from, $to );
		$weekend_in_range = self::date_in_range( (string) $week['weekendDate'], $from, $to );
		return match ( (string) ( $assignment['meetingScope'] ?? 'both' ) ) {
			'midweek' => $meeting_in_range,
			'weekend' => $weekend_in_range,
			default => $meeting_in_range || $weekend_in_range,
		};
	}

	/**
	 * Return the Notice Board notices showing now for this device's audience.
	 *
	 * Apps from before the notice board refuse their whole list when one
	 * message is longer than 500 characters or an eleventh shows, so they get
	 * a list they can read; see messages_for_older_apps().
	 *
	 * `canSend` says that this account changes the board at once. Someone who
	 * sends notices for approval has `canPropose`, and who approves them has
	 * `canApprove` (since plugin 0.1.322); each is there only when true. So is
	 * `textOptional` for both of them (since plugin 0.1.330): a notice with a
	 * file needs no text. For `noText` see with_app_text().
	 *
	 * @param mixed $board Exactly '1' from an app that knows the notice board.
	 * @return array<string,mixed>
	 */
	public static function messages( mixed $board = null ): array {
		$device    = self::require_device();
		$user      = self::mobile_device_is_admin() ? wp_get_current_user() : null;
		$user_id   = $user instanceof \WP_User ? (int) $user->ID : 0;
		$publisher = (string) ( $device['participant_id'] ?? '' );
		$can_send  = $user instanceof \WP_User && Announcements::can_send( $user );
		$context   = self::message_audience_context( $device, $user );
		// Read before the notices: a change in between makes the phone read again, never miss it.
		$version = Announcements::version();
		$active  = Announcements::active( $context );
		if ( '1' !== $board ) {
			return array(
				'messages' => self::messages_for_older_apps( $active, $user_id ),
				'canSend'  => $can_send,
				'version'  => $version,
			);
		}

		$response = array(
			'messages' => array_map(
				static fn( array $message ): array => array(
					'id'              => $message['id'],
					'body'            => $message['body'],
					'authorName'      => $message['authorName'],
					'createdAt'       => $message['createdAt'],
					'expiresAt'       => $message['expiresAt'] ?? Announcements::STANDING_EXPIRES_AT_FALLBACK,
					'mine'            => ( $user_id > 0 && $message['authorUserId'] === $user_id )
						|| ( '' !== $publisher && $message['authorParticipantId'] === $publisher ),
					'title'           => $message['title'],
					'category'        => $message['category'],
					'isPinned'        => $message['isPinned'],
					'isStanding'      => $message['isStanding'],
					'audienceType'    => $message['audienceType'],
					'audienceGroupId' => $message['audienceGroupId'],
					'audienceLabel'   => $message['audienceLabel'],
					'updatedAt'       => $message['updatedAt'],
					'attachments'     => $message['attachments'],
				) + ( $can_send ? array( 'revision' => $message['revision'] ) : array() ),
				$active
			),
			'canSend'  => $can_send,
			'version'  => $version,
		);

		$response['messages'] = array_map( array( self::class, 'with_app_text' ), $response['messages'] );
		if ( self::may_propose_notices( $context, $can_send ) ) {
			$response['canPropose']   = true;
			$response['textOptional'] = true;
		}
		if ( $can_send ) {
			$response['canApprove']   = true;
			$response['textOptional'] = true;
			$response['groups']       = Announcements::audience_groups();
			$response                += self::notice_file_limits();
		}
		return $response;
	}

	/**
	 * Which files this device may send with a notice.
	 *
	 * @return array{attachmentsEnabled:bool,attachmentsSetupMessage:string,attachmentMaxBytes:int,attachmentMaxTotalBytes:int,maxAttachments:int,acceptedAttachmentTypes:list<string>}
	 */
	private static function notice_file_limits(): array {
		$media = Private_Media::announcement_configuration();
		return array(
			'attachmentsEnabled'      => $media['enabled'],
			'attachmentsSetupMessage' => $media['enabled'] ? '' : 'Files can’t be added yet. WordPress, Notice Board, says what the site still needs.',
			'attachmentMaxBytes'      => $media['maxBytes'],
			'attachmentMaxTotalBytes' => $media['maxTotalBytes'],
			'maxAttachments'          => $media['maxAttachments'],
			'acceptedAttachmentTypes' => $media['acceptedTypes'],
		);
	}

	/**
	 * A notice, or what waits to become one, as the apps read its text. An app
	 * from before plugin 0.1.330 refuses its whole list for one without a text,
	 * so a notice that is only a title and a file says where to look, and
	 * `noText` tells newer apps that nobody wrote that.
	 *
	 * @param array<string,mixed> $notice With its `body`.
	 * @return array<string,mixed>
	 */
	private static function with_app_text( array $notice ): array {
		return '' !== $notice['body'] ? $notice : array_replace(
			$notice,
			array(
				'body'   => Announcements::FILE_ONLY_TEXT,
				'noText' => true,
			)
		);
	}

	/**
	 * The notices as an app from before the notice board can show them: at most
	 * ten, of at most 500 characters, with the title in the text and a line
	 * that says what only an updated app shows.
	 *
	 * An elders notice says only that there is one: those apps put the text of
	 * every message in the phone's notification.
	 *
	 * @param list<array<string,mixed>> $active  Notices for this device, pinned first.
	 * @param int                       $user_id Administrator device's account, or 0.
	 * @return list<array{id:string,body:string,authorName:string,createdAt:string,expiresAt:string,mine:bool}>
	 */
	private static function messages_for_older_apps( array $active, int $user_id ): array {
		$shown = array_slice( $active, 0, self::OLDER_APP_MESSAGES );
		$more  = count( $active ) - count( $shown );
		$last  = count( $shown ) - 1;
		return array_map(
			static function ( array $message, int $index ) use ( $more, $last, $user_id ): array {
				$title = (string) $message['title'];
				$body  = (string) $message['body'];
				// No line break is added: older administrator web apps refuse a message with one.
				$text  = implode( ': ', array_filter( array( $title, $body ), static fn( string $words ): bool => '' !== $words ) );
				$files = count( $message['attachments'] );
				$notes = array();
				if ( 'elders' === $message['audienceType'] ) {
					$text    = 'There is a notice for the elders.';
					$notes[] = 'read it';
				} elseif ( self::utf16_length( $text ) > self::OLDER_APP_MESSAGE_CHARS ) {
					$notes[] = 'read the rest';
				}
				if ( $files > 0 && 'elders' !== $message['audienceType'] ) {
					$notes[] = 1 === $files ? 'open its file' : "open its $files files";
				}
				if ( $more > 0 && $index === $last ) {
					$notes[] = 1 === $more ? 'see 1 more notice' : "see $more more notices";
				}
				$end = array() !== $notes ? ' (Update the app to ' . implode( ' and ', $notes ) . '.)' : '';
				if ( self::utf16_length( $text . $end ) > self::OLDER_APP_MESSAGE_CHARS ) {
					if ( '' === $end ) {
						$end = ' (Update the app to read the rest.)';
					}
					$room = self::OLDER_APP_MESSAGE_CHARS - self::utf16_length( $end ) - 1;
					$text = mb_substr( $text, 0, $room, 'UTF-8' );
					while ( self::utf16_length( $text ) > $room ) {
						$text = mb_substr( $text, 0, -1, 'UTF-8' );
					}
					$text = rtrim( $text ) . '…';
				}
				return array(
					'id'         => (string) $message['id'],
					'body'       => $text . $end,
					'authorName' => (string) $message['authorName'],
					'createdAt'  => (string) $message['createdAt'],
					'expiresAt'  => (string) ( $message['expiresAt'] ?? Announcements::STANDING_EXPIRES_AT_FALLBACK ),
					'mine'       => $user_id > 0 && $message['authorUserId'] === $user_id,
				);
			},
			$shown,
			array_keys( $shown )
		);
	}

	/**
	 * Length as the web apps count it. Never less than Android's count of code points.
	 *
	 * @param string $text Valid UTF-8 text.
	 */
	private static function utf16_length( string $text ): int {
		return intdiv( strlen( (string) mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' ) ), 2 );
	}

	/**
	 * Send a Notice Board notice from an administrator device.
	 *
	 * Accepts either { body }, as apps from before the notice board send it, or
	 * the structured fields with up to three files. When a file is refused
	 * nothing is posted.
	 *
	 * @param array<string,mixed> $input Notice payload.
	 * @param mixed               $board See messages().
	 * @return array<string,mixed>
	 */
	public static function send_message( array $input, mixed $board = null ): array {
		$user = self::message_sender();
		self::assert_allowed_message_keys(
			$input,
			array( 'body', 'title', 'category', 'isPinned', 'expiryDays', 'isStanding', 'audienceType', 'audienceGroupId', 'attachments' ),
			'message'
		);
		Announcements::send(
			$user,
			$input['body'] ?? '',
			array(
				'title'           => $input['title'] ?? '',
				'category'        => $input['category'] ?? 'general',
				'isPinned'        => $input['isPinned'] ?? false,
				'expiryDays'      => $input['expiryDays'] ?? Announcements::LIFETIME_DAYS,
				'isStanding'      => $input['isStanding'] ?? false,
				'audienceType'    => $input['audienceType'] ?? 'all',
				'audienceGroupId' => $input['audienceGroupId'] ?? null,
				'attachments'     => $input['attachments'] ?? array(),
				'requireTitle'    => array( 'body' ) !== array_keys( $input ),
			)
		);
		return self::messages( $board );
	}

	/**
	 * Update an active Notice Board notice from an administrator device.
	 *
	 * @param string              $id    Notice identifier.
	 * @param array<string,mixed> $input Fields to update, with the notice's `revision` from the list.
	 * @return array<string,mixed>
	 */
	public static function update_message( string $id, array $input ): array {
		$user = self::message_sender();
		self::assert_allowed_message_keys(
			$input,
			array( 'title', 'body', 'category', 'isPinned', 'expiryDays', 'isStanding', 'audienceType', 'audienceGroupId', 'revision' ),
			'message'
		);
		Announcements::update( $user, $id, $input );
		return self::messages( '1' );
	}

	/**
	 * Pin or unpin an active Notice Board notice from an administrator device.
	 *
	 * @param string              $id    Notice identifier.
	 * @param array<string,mixed> $input Payload containing boolean `pinned`.
	 * @return array<string,mixed>
	 * @throws Domain_Error When `pinned` is missing or not boolean.
	 */
	public static function set_message_pinned( string $id, array $input ): array {
		$user = self::message_sender();
		Input::assert_exact_keys( $input, array( 'pinned' ), 'message pin' );
		if ( ! is_bool( $input['pinned'] ?? null ) ) {
			throw new Domain_Error( 'Pinned state must be true or false.', 400, 'invalid_flag' );
		}
		Announcements::set_pinned( $user, $id, $input['pinned'] );
		return self::messages( '1' );
	}

	/**
	 * Upload an encrypted attachment to an active notice from an administrator device.
	 *
	 * @param string              $id    Notice identifier.
	 * @param array<string,mixed> $input Attachment payload `{ fileName, mimeType, contentBase64, revision }`.
	 * @return array<string,mixed>
	 */
	public static function upload_message_attachment( string $id, array $input ): array {
		Announcements::add_attachment( self::message_sender(), $id, $input );
		return self::messages( '1' );
	}

	/**
	 * Delete an attachment from an active notice from an administrator device.
	 *
	 * @param string $id       Notice identifier.
	 * @param string $media_id Attachment identifier.
	 * @return array<string,mixed>
	 */
	public static function delete_message_attachment( string $id, string $media_id ): array {
		Announcements::remove_attachment( self::message_sender(), $id, $media_id );
		return self::messages( '1' );
	}

	/**
	 * Stream an authenticated, audience-checked notice attachment download.
	 *
	 * @param string $id       Notice identifier.
	 * @param string $media_id Attachment identifier.
	 * @throws Domain_Error When this device is not in the notice's audience.
	 */
	public static function download_message_attachment( string $id, string $media_id ): \WP_REST_Response {
		$device           = self::require_device();
		$user             = self::mobile_device_is_admin() ? wp_get_current_user() : null;
		$audience_context = self::message_audience_context( $device, $user );
		$notice           = Input::id( $id, 'id' );
		$media            = Input::id( $media_id, 'mediaId' );
		if ( ! Announcements::can_access_notice( $notice, $audience_context ) ) {
			throw new Domain_Error( 'That notice attachment is unavailable.', 404, 'not_found' );
		}
		return self::notice_file_response( static fn (): array => Private_Media::read_announcement_attachment( $notice, $media ) );
	}

	/**
	 * The answer that streams a notice's file.
	 *
	 * @param callable $read Reads the file, for a device that may read it.
	 * @phpstan-param callable():array{id:string,fileName:string,mimeType:string,byteSize:int,bytes:string} $read
	 * @throws Domain_Error When this device may not read it.
	 * @throws \RuntimeException When the file cannot be read; answered as a Domain_Error.
	 */
	private static function notice_file_response( callable $read ): \WP_REST_Response {
		try {
			$file = $read();
		} catch ( Domain_Error $error ) {
			throw $error;
		} catch ( \RuntimeException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain_Error is serialized as JSON.
			throw Announcements::attachment_error( $error );
		}
		$response = new \WP_REST_Response( null, 200 );
		foreach ( Private_Media::download_headers( $file['fileName'], $file['mimeType'], $file['byteSize'] ) as $header => $value ) {
			$response->header( $header, $value );
		}
		self::$binary_response       = $file['bytes'];
		self::$binary_response_owner = $response;
		return $response;
	}

	/**
	 * Turn off one congregation message from an administrator device.
	 *
	 * @param string $id    Message identifier.
	 * @param mixed  $board See messages().
	 * @return array<string,mixed>
	 */
	public static function turn_off_message( string $id, mixed $board = null ): array {
		Announcements::turn_off( self::message_sender(), $id );
		return self::messages( $board );
	}

	/**
	 * Whether a device sends notices for approval: an elder's, from their own
	 * phone or from their account's, and the Service Overseer's. It is the rule
	 * for reading the elders' notices, without those who post at once.
	 *
	 * @param array{canManage:bool,isElder:bool,isMinisterialServant:bool,isPioneer:bool,groupId:int|null} $context  The device's audiences.
	 * @param bool                                                                                         $can_send Whether its account posts at once.
	 */
	private static function may_propose_notices( array $context, bool $can_send ): bool {
		return ! $can_send && ( $context['isElder'] || $context['canManage'] );
	}

	/**
	 * What waits for approval on the Notice Board, and what was answered in the
	 * last 30 days (since plugin 0.1.322): the elder's own, or everybody's for
	 * the Coordinator and Secretary.
	 *
	 * It is a list of its own. GET /messages never holds one of these, and its
	 * version does not change with them.
	 *
	 * @return array<string,mixed>
	 * @throws Domain_Error When this device neither sends nor approves notices.
	 */
	public static function notice_proposals(): array {
		$rights = self::notice_rights();
		if ( ! $rights['canPropose'] && ! $rights['canApprove'] ) {
			throw self::notice_proposals_forbidden();
		}
		return self::notice_proposals_for( $rights );
	}

	/**
	 * That list for a device whose rights were read.
	 *
	 * @param array{device:array<string,mixed>,user:\WP_User|null,context:array{canManage:bool,isElder:bool,isMinisterialServant:bool,isPioneer:bool,groupId:int|null},canPropose:bool,canApprove:bool} $rights See notice_rights().
	 * @return array<string,mixed>
	 */
	private static function notice_proposals_for( array $rights ): array {
		$answer = Notice_Proposals::answer( $rights['context'], self::notice_author( $rights ), $rights['canPropose'], $rights['canApprove'] );
		foreach ( array( 'waiting', 'answered' ) as $list ) {
			$answer[ $list ] = array_map(
				static function ( array $sent ): array {
					// An approved one comes without its text.
					$sent = isset( $sent['body'] ) ? self::with_app_text( $sent ) : $sent;
					return isset( $sent['current'] ) ? array_replace( $sent, array( 'current' => self::with_app_text( $sent['current'] ) ) ) : $sent;
				},
				$answer[ $list ]
			);
		}
		// Only for who sends: with these an app knows that a new notice may bring files.
		return $answer + ( $rights['canPropose'] ? self::notice_file_limits() : array() );
	}

	/**
	 * Stream a file of a notice that waits for approval or was not approved, to
	 * its author and to who approves (since plugin 0.1.330).
	 *
	 * @param string $id       Identifier of what waits.
	 * @param string $media_id File identifier.
	 */
	public static function download_proposal_attachment( string $id, string $media_id ): \WP_REST_Response {
		$rights = self::notice_rights();
		return self::notice_file_response( static fn (): array => Notice_Proposals::read_file( self::notice_author( $rights ), $rights['canApprove'], $id, $media_id ) );
	}

	/**
	 * Send a new notice, or a change to one, for approval.
	 *
	 * Who may is read again under the access lock: someone who stopped being an
	 * elder a moment ago sends nothing.
	 *
	 * @param array<string,mixed> $input See Notice_Proposals::INPUT_KEYS.
	 * @return array<string,mixed> The list after it.
	 * @throws Domain_Error When this device does not send notices for approval, or a field is not valid.
	 */
	public static function propose_notice( array $input ): array {
		self::require_device();
		return self::as_connected_device(
			static function () use ( $input ): array {
				$rights = self::notice_rights();
				if ( $rights['canApprove'] ) {
					throw new Domain_Error( 'This account posts on the notice board itself.', 403, 'forbidden' );
				}
				if ( ! $rights['canPropose'] ) {
					throw self::notice_proposals_forbidden();
				}
				Notice_Proposals::create( self::notice_author( $rights ), $rights['context'], $input );
				return self::notice_proposals_for( $rights );
			}
		);
	}

	/**
	 * Take back one's own notice that waits. Someone who is no longer an elder
	 * still may, so that nothing of theirs is posted against their will.
	 *
	 * @param string $id Identifier of what waits.
	 * @return array<string,mixed> The list after it.
	 */
	public static function withdraw_notice( string $id ): array {
		self::require_device();
		return self::as_connected_device(
			static function () use ( $id ): array {
				$rights = self::notice_rights();
				Notice_Proposals::withdraw( self::notice_author( $rights ), $id );
				return self::notice_proposals_for( $rights );
			}
		);
	}

	/**
	 * Approve or decline what an elder sent, from the Coordinator's or
	 * Secretary's administrator phone.
	 *
	 * @param string $id      Identifier of what waits.
	 * @param bool   $approve True to approve, false to decline.
	 * @param mixed  $note    The reason for declining, as it was sent.
	 * @param mixed  $files   The files that were shown with it, for approving.
	 * @return array<string,mixed> The list after it.
	 * @throws Domain_Error When this account does not approve notices, or it no longer waits.
	 */
	public static function decide_notice( string $id, bool $approve, mixed $note = null, mixed $files = null ): array {
		self::require_device();
		return self::as_connected_device(
			static function () use ( $id, $approve, $note, $files ): array {
				$rights = self::notice_rights();
				if ( null === $rights['user'] || ! $rights['canApprove'] ) {
					throw new Domain_Error( 'Only the Coordinator or Secretary can approve notices.', 403, 'forbidden' );
				}
				Notice_Proposals::decide( $rights['user'], $id, $approve, $note, $files );
				return self::notice_proposals_for( $rights );
			}
		);
	}

	/**
	 * What this device may do on the notice board beside reading it.
	 *
	 * @return array{device:array<string,mixed>,user:\WP_User|null,context:array{canManage:bool,isElder:bool,isMinisterialServant:bool,isPioneer:bool,groupId:int|null},canPropose:bool,canApprove:bool}
	 */
	private static function notice_rights(): array {
		$device      = self::require_device();
		$user        = self::mobile_device_is_admin() ? wp_get_current_user() : null;
		$user        = $user instanceof \WP_User && $user->ID > 0 ? $user : null;
		$context     = self::message_audience_context( $device, $user );
		$can_approve = null !== $user && Announcements::can_send( $user );
		return array(
			'device'     => $device,
			'user'       => $user,
			'context'    => $context,
			'canPropose' => self::may_propose_notices( $context, $can_approve ),
			'canApprove' => $can_approve,
		);
	}

	/**
	 * Who writes from this device: the account of an administrator phone, or the phone's publisher.
	 *
	 * @param array<string,mixed> $rights See notice_rights().
	 * @phpstan-param array{device:array<string,mixed>,user:\WP_User|null,...} $rights
	 * @return array{participantId:string|null,userId:int|null,name:string}
	 */
	private static function notice_author( array $rights ): array {
		return null !== $rights['user']
			? Announcements::author( $rights['user'] )
			: Notice_Proposals::publisher_author( (string) ( $rights['device']['participant_id'] ?? '' ) );
	}

	/** The refusal for whoever neither sends nor approves notices. */
	private static function notice_proposals_forbidden(): Domain_Error {
		return new Domain_Error( 'Only elders can send notices for the notice board.', 403, 'forbidden' );
	}

	/**
	 * Return the opaque messages version for the phones' background check.
	 *
	 * Unauthenticated on purpose: a phone checks it every 15 minutes, and a
	 * signed request would renew its one-use credentials each time. It is the
	 * value that comes with the list, for every phone and audience.
	 *
	 * @return array{version:string}
	 */
	public static function messages_version(): array {
		return array( 'version' => Announcements::version() );
	}

	/**
	 * Resolve audience context for the current authenticated mobile device.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 * @param \WP_User|null       $user   Admin WordPress user when in admin mode.
	 * @return array{canManage:bool,isElder:bool,isMinisterialServant:bool,isPioneer:bool,groupId:int|null}
	 */
	private static function message_audience_context( array $device, ?\WP_User $user ): array {
		$participant_id = isset( $device['participant_id'] ) && is_string( $device['participant_id'] ) ? trim( $device['participant_id'] ) : null;
		return Announcements::audience_context_for_participant( '' !== (string) $participant_id ? $participant_id : null, $user );
	}

	/**
	 * Reject any keys outside the allowed set for a message payload.
	 *
	 * @param array<string,mixed> $value   Submitted payload.
	 * @param string[]            $allowed Allowed key names.
	 * @param string              $field   Field context for error message.
	 * @throws Domain_Error When unexpected keys are present.
	 */
	private static function assert_allowed_message_keys( array $value, array $allowed, string $field ): void {
		$unexpected = array_diff( array_keys( $value ), $allowed );
		if ( array() !== $unexpected ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain_Error is serialized as JSON.
			throw new Domain_Error( sprintf( 'Unexpected %s fields.', $field ), 400, 'invalid_payload' );
		}
	}

	/**
	 * Return the linked participant's notification inbox, unread count, and
	 * per-device background version check token.
	 *
	 * @return array{
	 *   items:list<array<string,mixed>>,
	 *   unreadCount:int,
	 *   version:string,
	 *   versionToken:?string
	 * }
	 * @throws Domain_Error When the device is not linked to a participant.
	 */
	public static function inbox(): array {
		$device               = self::require_device();
		$participant_id       = self::device_participant_id();
		$list                 = Notifications::list_for_participant( $participant_id );
		$list['versionToken'] = self::ensure_inbox_check_token( $device );
		return $list;
	}

	/**
	 * Mark one notification in the calling participant's inbox as read.
	 *
	 * @param string $id Notification identifier.
	 * @return array{
	 *   items:list<array<string,mixed>>,
	 *   unreadCount:int,
	 *   version:string,
	 *   versionToken:?string
	 * }
	 */
	public static function mark_inbox_read( string $id ): array {
		$device               = self::require_device();
		$participant_id       = self::device_participant_id();
		$list                 = Notifications::mark_read( $participant_id, $id );
		$list['versionToken'] = self::ensure_inbox_check_token( $device );
		return $list;
	}

	/**
	 * Mark all unread notifications in the calling participant's inbox as read.
	 *
	 * @return array{
	 *   items:list<array<string,mixed>>,
	 *   unreadCount:int,
	 *   version:string,
	 *   versionToken:?string
	 * }
	 */
	public static function mark_all_inbox_read(): array {
		$device               = self::require_device();
		$participant_id       = self::device_participant_id();
		$list                 = Notifications::mark_all_read( $participant_id );
		$list['versionToken'] = self::ensure_inbox_check_token( $device );
		return $list;
	}

	/**
	 * Unsigned lightweight inbox version check for background Android workers.
	 *
	 * Accepts an opaque per-device 64-char hex `token` and returns only an
	 * opaque version hash (`""` when the token is unknown, revoked, or expired).
	 *
	 * @param array<string,mixed> $input Body containing `token`.
	 * @return array{version:string}
	 */
	public static function inbox_version( array $input ): array {
		global $wpdb;
		Input::assert_exact_keys( $input, array( 'token' ), 'inbox version' );
		$token = is_string( $input['token'] ?? null ) ? trim( $input['token'] ) : '';
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return array( 'version' => '' );
		}
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) ) {
			return array( 'version' => '' );
		}
		try {
			$token_hash = Crypto::token_hash( $token, 'mobile.inbox-check' );
		} catch ( \Throwable ) {
			return array( 'version' => '' );
		}
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT participant_id FROM %i WHERE inbox_check_token = %s AND revoked_at IS NULL AND refresh_expires_at >= %s LIMIT 1',
				Tables::name( 'mobile_devices' ),
				$token_hash,
				Input::now()
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $row ) ) {
			return array( 'version' => '' );
		}
		$participant_id = trim( (string) ( $row['participant_id'] ?? '' ) );
		if ( '' === $participant_id ) {
			return array( 'version' => '' );
		}
		return array( 'version' => Notifications::version_for_participant( $participant_id ) );
	}

	/**
	 * Return the device's inbox check token, storing only its keyed hash.
	 *
	 * The token is derived from the device ID with the site's token key, so
	 * every signed inbox answer gives the same value until the device is
	 * disconnected (a phone's cached copy never goes stale) and nothing in the
	 * database alone can be presented to POST /inbox/version. The column holds
	 * Crypto::token_hash( token, 'mobile.inbox-check' ), as the access and
	 * refresh credentials hold theirs.
	 *
	 * @param array<string,mixed> $device Authenticated mobile device row.
	 */
	private static function ensure_inbox_check_token( array $device ): ?string {
		global $wpdb;
		$device_id = (string) ( $device['id'] ?? '' );
		if ( '' === $device_id || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
			return null;
		}
		try {
			$token  = Crypto::token_hash( $device_id, 'mobile.inbox-check-token' );
			$stored = Crypto::token_hash( $token, 'mobile.inbox-check' );
			if ( hash_equals( $stored, (string) ( $device['inbox_check_token'] ?? '' ) ) ) {
				return $token;
			}
			Db::clear_error();
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET inbox_check_token = %s WHERE id = %s',
					Tables::name( 'mobile_devices' ),
					$stored,
					$device_id
				)
			);
			if ( false === $updated || Db::has_error() ) {
				return null;
			}
			return $token;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** Clear the device's background inbox check token on disconnect or revocation. */
	private static function clear_inbox_check_token( string $device_id ): void {
		global $wpdb;
		if ( '' === $device_id || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
			return;
		}
		try {
			Db::clear_error();
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET inbox_check_token = NULL WHERE id = %s',
					Tables::name( 'mobile_devices' ),
					$device_id
				)
			);
		} catch ( \Throwable $e ) {
			// Best-effort cleanup; ignore when running against partial test mocks.
			unset( $e );
		}
	}

	/**
	 * Return Web Push subscription status and VAPID application server key for this device.
	 *
	 * @return array{
	 *   vapidPublicKey:string,
	 *   subscribed:bool,
	 *   notifyMessages:bool,
	 *   notifyAssignments:bool,
	 *   notifyInbox:bool,
	 *   notifyReports:bool,
	 *   reportRemindersAvailable:bool
	 * }
	 */
	public static function web_push_status(): array {
		$device = self::require_device();
		return Web_Push::status_for_device( (string) $device['id'] );
	}

	/**
	 * Save or update the current device's encrypted Web Push subscription.
	 *
	 * @param array<string,mixed> $input Validated JSON body keys.
	 * @return array{
	 *   vapidPublicKey:string,
	 *   subscribed:bool,
	 *   notifyMessages:bool,
	 *   notifyAssignments:bool,
	 *   notifyInbox:bool,
	 *   notifyReports:bool,
	 *   reportRemindersAvailable:bool
	 * }
	 */
	public static function save_web_push_subscription( array $input ): array {
		$device = self::require_device();
		return Web_Push::save_subscription( (string) $device['id'], $input );
	}

	/** Remove the current device's stored Web Push subscription. */
	public static function delete_web_push_subscription(): void {
		$device = self::require_device();
		Web_Push::delete_subscription( (string) $device['id'], true );
	}

	/**
	 * Send one generic test push notification to the calling device.
	 *
	 * @return array{sent:bool,status:string}
	 */
	public static function send_test_web_push(): array {
		$device = self::require_device();
		return Web_Push::send_test( (string) $device['id'] );
	}

	/**
	 * The WordPress account behind the signed administrator device.
	 *
	 * @throws Domain_Error When the device is a participant device.
	 */
	private static function message_sender(): \WP_User {
		self::require_device();
		$user = self::mobile_device_is_admin() ? wp_get_current_user() : null;
		if ( ! $user instanceof \WP_User || $user->ID < 1 ) {
			throw Announcements::not_a_sender();
		}
		return $user;
	}

	/**
	 * Return the monthly report form for the device's publisher and the people it reports for.
	 *
	 * @return array<string,mixed>
	 */
	public static function self_reports(): array {
		return self::with_reminder_schedule( Self_Reports::overview( self::device_participant_id() ) );
	}

	/**
	 * Send one monthly report from the device.
	 *
	 * @param array<string,mixed> $input Exact report values.
	 * @return array<string,mixed> Updated report form.
	 */
	public static function submit_self_report( array $input ): array {
		return self::with_reminder_schedule( Self_Reports::submit( self::device_participant_id(), $input ) );
	}

	/**
	 * Add the congregation's monthly report reminder settings to a reports answer
	 * (since plugin 0.1.289), for the Android app's own reminder.
	 *
	 * @param array<string,mixed> $overview Self_Reports::overview().
	 * @return array<string,mixed>
	 */
	private static function with_reminder_schedule( array $overview ): array {
		$overview['reminderSchedule'] = Domain\Settings::report_reminder_config();
		return $overview;
	}

	/**
	 * GET /pioneer-hours: one service year of the device's own pioneer hours
	 * (since plugin 0.1.240). A regular pioneer always gets the same answer.
	 * Anyone else is told only that they are not eligible, unless the request
	 * carries `auxiliary=1` (since plugin 0.1.269): then an auxiliary pioneer
	 * gets the auxiliary answer. Apps from before 0.1.269 cannot read that
	 * answer and never send the parameter. `totals=1` (since schema 1.0.86) is
	 * the same for the answer without a goal of a special pioneer or a field
	 * missionary.
	 *
	 * @param mixed $service_year_input Service year; the current one when omitted.
	 * @param mixed $auxiliary          Exactly '1' when the client can read the auxiliary answer.
	 * @param mixed $totals             Exactly '1' when the client can read the answer without a goal.
	 * @return array<string,mixed>
	 */
	public static function pioneer_hours( mixed $service_year_input = null, mixed $auxiliary = null, mixed $totals = null ): array {
		return Pioneer_Hours::overview( self::device_participant_id(), $service_year_input, '1' === $auxiliary, '1' === $totals );
	}

	/**
	 * PUT /pioneer-hours/{date}: save one day of the device's own pioneer hours.
	 *
	 * @param string              $date  The day, Y-m-d.
	 * @param array<string,mixed> $input `minutes`, `creditMinutes` and `note`, and `creditKind` when there is credit time.
	 * @return array<string,mixed> The changed month and the service year's totals.
	 */
	public static function save_pioneer_hours( string $date, array $input ): array {
		return self::as_connected_device( static fn(): array => Pioneer_Hours::save( self::device_participant_id(), $date, $input ) );
	}

	/**
	 * DELETE /pioneer-hours/{date}: delete one day of the device's own pioneer hours.
	 *
	 * @param string $date The day, Y-m-d.
	 * @return array<string,mixed> The changed month and the service year's totals.
	 */
	public static function delete_pioneer_hours( string $date ): array {
		return self::as_connected_device( static fn(): array => Pioneer_Hours::delete( self::device_participant_id(), $date ) );
	}

	/**
	 * PUT /pioneer-hours/goal/{period}: choose the monthly goal (15 or 30 hours)
	 * for one approved auxiliary pioneer month (since plugin 0.1.269).
	 *
	 * @param string              $period The month, Y-m.
	 * @param array<string,mixed> $input  Exactly `goalHours`.
	 * @return array<string,mixed> The changed month and the service year's totals.
	 */
	public static function save_pioneer_hours_goal( string $period, array $input ): array {
		return self::as_connected_device( static fn(): array => Pioneer_Hours::save_month_goal( self::device_participant_id(), $period, $input ) );
	}

	/**
	 * POST /pioneer-hours/carry-forward: carry leftover minutes from a month to the 1st of the next month.
	 *
	 * @param array<string,mixed> $input `year` and `month`, and `separateCredit` true from an app that reports credit hours in their own box.
	 * @return array<string,mixed> The changed target month, service year totals, `carriedMinutes`, and `targetDate`.
	 */
	public static function carry_forward_pioneer_hours( array $input ): array {
		Input::assert_exact_keys( $input, Pioneer_Hours::CARRY_FORWARD_INPUT_KEYS, 'pioneer hours carry-forward' );
		if ( ! array_key_exists( 'year', $input ) || ! array_key_exists( 'month', $input ) || ! is_int( $input['year'] ) || ! is_int( $input['month'] ) ) {
			throw new Domain_Error( 'year and month must be whole numbers.' );
		}
		$year     = Input::integer( $input['year'], 2000, 2200, 'year' );
		$month    = Input::integer( $input['month'], 1, 12, 'month' );
		$separate = Input::boolean( $input['separateCredit'] ?? false, 'separateCredit' );
		return self::as_connected_device( static fn(): array => Pioneer_Hours::carry_forward( self::device_participant_id(), $year, $month, $separate ) );
	}

	/**
	 * GET /auxiliary-pioneer: the device's own application form for auxiliary
	 * pioneer service (since plugin 0.1.240).
	 *
	 * @return array<string,mixed>
	 */
	public static function auxiliary_pioneer(): array {
		return Auxiliary_Pioneer::overview( self::device_participant_id() );
	}

	/**
	 * POST /auxiliary-pioneer: apply for one offered month.
	 *
	 * @param array<string,mixed> $input Exactly `year`, `month`, `continuous` and `declared`.
	 * @return array<string,mixed> The form after the change, with the `application`.
	 */
	public static function apply_auxiliary_pioneer( array $input ): array {
		return self::as_connected_device( static fn(): array => Auxiliary_Pioneer::apply( self::device_participant_id(), $input ) );
	}

	/**
	 * POST /auxiliary-pioneer/{id}/withdraw: withdraw one's own waiting application.
	 *
	 * @param string $application_id Application identifier.
	 * @return array<string,mixed> The form after the change, with the `application`.
	 */
	public static function withdraw_auxiliary_pioneer( string $application_id ): array {
		return self::as_connected_device( static fn(): array => Auxiliary_Pioneer::withdraw( self::device_participant_id(), $application_id ) );
	}

	/**
	 * GET /auxiliary-pioneer/applications: the applications waiting for an
	 * answer and those answered lately, on an administrator device whose
	 * account is the Coordinator, Secretary or Service Overseer.
	 *
	 * @return array<string,mixed>
	 */
	public static function auxiliary_pioneer_applications(): array {
		self::require_auxiliary_pioneer_device();
		return Auxiliary_Pioneer::applications();
	}

	/**
	 * POST /auxiliary-pioneer/applications/{id}/approve or /decline.
	 *
	 * The phone and the account are read again under the access lock, as for
	 * the phone's other changes.
	 *
	 * @param string $application_id Application identifier.
	 * @param bool   $approve        True to approve, false to decline.
	 * @return array<string,mixed> The lists after the change, with the `application`.
	 */
	public static function decide_auxiliary_pioneer( string $application_id, bool $approve ): array {
		self::require_auxiliary_pioneer_device();
		return Access::with_provisioning_lock(
			static function () use ( $application_id, $approve ): array {
				self::require_device_still_connected();
				self::require_auxiliary_pioneer_device();
				return Auxiliary_Pioneer::decide( $application_id, $approve );
			}
		);
	}

	/**
	 * Whether an administrator phone's account answers auxiliary pioneer applications.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_can_decide_auxiliary_pioneer( array $device ): bool {
		return 'admin' === (string) ( $device['mode'] ?? '' )
			&& in_array( 'schedule:read', self::scopes( (string) ( $device['scopes'] ?? '' ) ), true )
			&& Auxiliary_Pioneer::can_decide_current_user();
	}

	/**
	 * The same, for the flags on GET /me and GET /schedule: a check that
	 * fails leaves the flag off rather than the answer unloaded. Every
	 * application route checks again.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_decides_auxiliary_pioneer_or_false( array $device ): bool {
		try {
			return self::device_can_decide_auxiliary_pioneer( $device );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_auxiliary_pioneer', 'access_unreadable' );
			return false;
		}
	}

	/**
	 * Require an administrator phone whose account answers auxiliary pioneer applications.
	 *
	 * @throws Domain_Error When this phone may not (403 auxiliary_pioneer_forbidden).
	 */
	private static function require_auxiliary_pioneer_device(): void {
		if ( ! self::device_can_decide_auxiliary_pioneer( self::require_device() ) ) {
			throw new Domain_Error( 'Only the Coordinator, Secretary or Service Overseer can answer auxiliary pioneer applications.', 403, 'auxiliary_pioneer_forbidden' );
		}
	}

	/**
	 * Return the participant bound to the signed device.
	 *
	 * @throws Domain_Error When the device is not linked to a participant.
	 */
	private static function device_participant_id(): string {
		$device = self::require_device();
		if ( empty( $device['participant_id'] ) ) {
			throw new Domain_Error( 'This device is not linked to a participant.', 403, 'participant_required' );
		}
		return (string) $device['participant_id'];
	}

	/**
	 * Return only the current participant's assignments.
	 *
	 * Reads only this publisher's rows (and, for a circuit-visit week, that one
	 * week's parts) rather than the whole congregation's schedule. The answer
	 * without compact=1 is the one older apps have always had; a test rebuilds
	 * it from schedule() and compares the two.
	 *
	 * A part that waits to be published is in none of the lists, also not for
	 * whoever plans the schedule: this is what the publisher has to do.
	 *
	 * @param mixed $from    Requested start date.
	 * @param mixed $to      Requested end date.
	 * @param mixed $undated '1' to add the shepherding visits with no date
	 *                       (Date TBD) to shepherdingVisits; since plugin
	 *                       0.1.232, as older clients cannot read them.
	 * @param mixed $compact Exactly '1' to leave out the five older lists
	 *                       (assignments, supportAssignments, serviceAssignments,
	 *                       publicTalkAssignments, awayTalkAssignments) that
	 *                       overview replaces; since plugin 0.1.260. Any other
	 *                       value keeps them.
	 * @return array<string,mixed>
	 */
	public static function self_assignments( mixed $from = null, mixed $to = null, mixed $undated = null, mixed $compact = null ): array {
		global $wpdb;
		$device = self::require_device();
		if ( empty( $device['participant_id'] ) ) {
			throw new Domain_Error( 'This device is not linked to a participant.', 403, 'participant_required' );
		}
		$participant_id          = (string) $device['participant_id'];
		[$range_from, $range_to] = self::date_range( $from, $to );
		$participant             = $wpdb->get_row( $wpdb->prepare( 'SELECT group_id FROM %i WHERE id = %s', Tables::name( 'participants' ), $participant_id ), ARRAY_A );
		if ( ! is_array( $participant ) || (int) ( $participant['group_id'] ?? 0 ) < 1 ) {
			throw new Domain_Error( 'This device is not linked to an active participant.', 403, 'participant_required' );
		}
		$group_id                = (int) $participant['group_id'];
		$can_manage_service      = self::device_can_manage( $device, 'service-schedule:swap', Capabilities::MANAGE_SERVICE_SCHEDULE );
		$can_manage_public_talks = self::device_can_manage( $device, 'public-talks:swap', Capabilities::MANAGE_PUBLIC_TALKS );
		$profile                 = Congregation_Profile::values();
		$site_now                = current_datetime();
		$today                   = $site_now->format( 'Y-m-d' );
		$terminology             = self::schedule_terminology( $profile );
		$support_roles           = self::support_role_metadata();
		$service_kinds           = self::service_kind_metadata( $profile );
		[$weeks]                 = self::schedule_weeks_in_range( $range_from, $range_to, false );
		$week_ids                = array_map( static fn( array $week ): string => (string) $week['id'], $weeks );
		$midweek_week_ids        = array();
		foreach ( $weeks as $week ) {
			if ( true === $week['_meeting_in_range'] ) {
				$midweek_week_ids[] = (string) $week['id'];
			}
		}

		$meeting_rows = self::self_meeting_assignment_rows( $participant_id, $midweek_week_ids );
		$support_rows = self::self_support_assignment_rows( $participant_id, $week_ids );

		$meeting_by_week = array();
		foreach ( $meeting_rows as $row ) {
			$meeting_by_week[ (string) $row['meeting_week_id'] ][] = $row;
		}
		$stored_support_roles = array_map( static fn( array $row ): string => (string) $row['role'], $support_rows );
		$support_labels       = Support_Roles::roster_labels( array_values( array_unique( $stored_support_roles ) ) );
		$support_by_week      = array();
		foreach ( $support_rows as $row ) {
			$role       = (string) $row['role'];
			$definition = Support_Roles::definition( $role );
			$support_by_week[ (string) $row['meeting_week_id'] ][] = array(
				'id'           => (string) $row['id'],
				'role'         => $role,
				'roleLabel'    => (string) ( $support_labels[ $role ] ?? $role . ' (removed from configuration)' ),
				'meetingScope' => is_array( $definition ) ? (string) $definition['meetingScope'] : 'both',
			);
		}

		$out              = array();
		$overview_meeting = array();
		$support          = array();
		foreach ( $weeks as $week ) {
			$id       = (string) $week['id'];
			$calendar = $week['_calendar'];
			// A circuit-visit week is always projected, in range for its weekend
			// only or without a part of this publisher's, so a stored template
			// the projection cannot use fails this read for every device, as it
			// does GET /schedule, and not only for the brothers it would move.
			$projected_entries = self::self_week_meeting_entries(
				$id,
				$meeting_by_week[ $id ] ?? array(),
				is_array( $calendar['circuitVisitProgram'] ?? null ) ? $calendar['circuitVisitProgram'] : null
			);
			foreach ( true === $week['_meeting_in_range'] ? $projected_entries : array() as $entry ) {
				$self_assignment = array(
					'weekId'             => $id,
					'weekDate'           => (string) $week['week_date'],
					'nominalMeetingDate' => (string) $calendar['nominalMeeting'],
					'meetingDate'        => (string) $calendar['meeting'],
					'cancelled'          => true === $calendar['midweekCancelled'],
					'circuitVisit'       => true === $calendar['circuitVisit'],
					'rescheduled'        => true === $calendar['rescheduled'],
					'partId'             => (string) $entry['partId'],
					'section'            => (string) $entry['section'],
					'partNumber'         => (int) $entry['partNumber'],
					'title'              => Schedule::assignment_title( (string) $entry['role'], (string) $entry['title'] ),
					'role'               => (string) $entry['role'],
					'roleLabel'          => self::assignment_role_label( (string) $entry['role'] ),
					'classroom'          => (string) $entry['classroom'],
					'classroomLabel'     => Schedule::classroom_label( (string) $entry['classroom'] ),
					'assignmentId'       => (string) $entry['assignmentId'],
				);
				// What the student works on. The assistant's own answer does not have it.
				if ( null !== $entry['studyPoint'] ) {
					$self_assignment['studyPoint'] = $entry['studyPoint'];
				}
				$out[]           = $self_assignment;
				$is_derived_role = 'chairman' === (string) $entry['role']
					&& in_array( (string) $entry['partType'], Schedule::CHAIRMAN_DERIVED_TYPES, true );
				if ( ! $is_derived_role ) {
					$overview_meeting[] = $self_assignment;
				}
			}
			$week_dates = array(
				'meetingDate' => (string) $calendar['meeting'],
				'weekendDate' => (string) $calendar['weekend'],
			);
			foreach ( $support_by_week[ $id ] ?? array() as $assignment ) {
				if ( ! self::support_assignment_in_range( $week_dates, $assignment, $range_from, $range_to ) ) {
					continue;
				}
				$support[] = array(
					'assignmentId'       => $assignment['id'],
					'weekId'             => $id,
					'weekDate'           => (string) $week['week_date'],
					'nominalMeetingDate' => (string) $calendar['nominalMeeting'],
					'meetingDate'        => (string) $calendar['meeting'],
					'weekendDate'        => (string) $calendar['weekend'],
					'sundayDate'         => (string) $calendar['sunday'],
					// None of this duty's meetings is held; the next two say it for each.
					'cancelled'          => null === Support_Digests::held_scope( (string) $assignment['meetingScope'], $calendar ),
					'midweekCancelled'   => true === $calendar['midweekCancelled'],
					'weekendCancelled'   => true === $calendar['weekendCancelled'],
					'circuitVisit'       => true === $calendar['circuitVisit'],
					'rescheduled'        => true === $calendar['rescheduled'],
					'role'               => $assignment['role'],
					'roleLabel'          => $assignment['roleLabel'],
					'meetingScope'       => $assignment['meetingScope'],
				);
			}
		}

		$service          = self::service_schedule( $range_from, $range_to, $can_manage_service, $participant_id, $group_id );
		$own_public_talks = self::public_talk_schedule( $range_from, $range_to, false, $participant_id );
		$own_talk_hosts   = array() === $own_public_talks
			? array()
			: Public_Talk_Hospitality::hosts_by_talk( array_map( static fn( array $talk ): string => (string) $talk['id'], $own_public_talks ) );
		$talks            = array();
		$overview_talks   = array();
		$visits           = Weekend_Meetings::visits( Weekend_Meetings::dates_between( $range_from, $range_to ) );
		foreach ( $own_public_talks as $talk ) {
			$talk_id = (string) $talk['id'];
			// The circuit overseer speaks: the speaker and his host have no part
			// that weekend, and the chairman and the reader serve at his talk.
			$visit     = $visits[ (string) $talk['date'] ] ?? null;
			$held_talk = null === $visit
				// The title for older apps names both who pray; his own part says only what it is.
				? ( isset( $talk['livestream'] ) ? array( 'title' => $talk['livestream']['title'] ) + $talk : $talk )
				: array( 'title' => $visit['publicTalkTitle'] ?? '' ) + self::visit_talk( $talk, $visit );
			$displaced = Weekend_Meetings::displaces( $visit, $talk );
			$shown     = static fn( string $talk_role ): array => ! $displaced || ! in_array( $talk_role, array( 'speaker', 'hospitality_host' ), true )
				? $held_talk
				: array( 'status' => 'cancelled' ) + $talk;
			$is_host   = empty( $talk['isLocal'] ) && (string) ( $own_talk_hosts[ $talk_id ]['participantId'] ?? '' ) === $participant_id;
			$role      = match ( $participant_id ) {
				(string) ( $talk['speakerParticipantId'] ?? '' ) => 'speaker',
				(string) ( $talk['chairmanParticipantId'] ?? '' ) => 'chairman',
				(string) ( $talk['watchtowerReaderParticipantId'] ?? '' ) => 'watchtower_reader',
				(string) ( $talk['livestream']['openingPrayerParticipantId'] ?? '' ) => 'opening_prayer',
				(string) ( $talk['livestream']['closingPrayerParticipantId'] ?? '' ) => 'closing_prayer',
				default => null,
			};
			if ( null !== $role ) {
				$talks[] = array(
					'talkId'     => $talk['id'],
					'date'       => $talk['date'],
					'talkNumber' => $shown( $role )['talkNumber'],
					'title'      => $shown( $role )['title'],
					'status'     => $shown( $role )['status'],
					'role'       => $role,
					'roleLabel'  => self::public_talk_role_label( $role ),
				);
			}
			if ( $is_host ) {
				$talks[] = array(
					'talkId'     => $talk['id'],
					'date'       => $talk['date'],
					'talkNumber' => $shown( 'hospitality_host' )['talkNumber'],
					'title'      => $shown( 'hospitality_host' )['title'],
					'status'     => $shown( 'hospitality_host' )['status'],
					'role'       => 'hospitality_host',
					'roleLabel'  => self::public_talk_role_label( 'hospitality_host' ),
				);
			}
			foreach (
				array(
					'speaker'           => 'speakerParticipantId',
					'chairman'          => 'chairmanParticipantId',
					'watchtower_reader' => 'watchtowerReaderParticipantId',
					'opening_prayer'    => 'openingPrayerParticipantId',
					'closing_prayer'    => 'closingPrayerParticipantId',
				) as $talk_role => $participant_field
			) {
				if ( (string) ( $talk[ $participant_field ] ?? $talk['livestream'][ $participant_field ] ?? '' ) !== $participant_id ) {
					continue;
				}
				$overview_talks[] = array(
					'talkId'     => $talk['id'],
					'date'       => $talk['date'],
					'talkNumber' => $shown( $talk_role )['talkNumber'],
					'title'      => $shown( $talk_role )['title'],
					'status'     => $shown( $talk_role )['status'],
					'role'       => $talk_role,
					'roleLabel'  => self::public_talk_role_label( $talk_role ),
				);
			}
			if ( $is_host ) {
				$overview_talks[] = array(
					'talkId'     => $talk['id'],
					'date'       => $talk['date'],
					'talkNumber' => $shown( 'hospitality_host' )['talkNumber'],
					'title'      => $shown( 'hospitality_host' )['title'],
					'status'     => $shown( 'hospitality_host' )['status'],
					'role'       => 'hospitality_host',
					'roleLabel'  => self::public_talk_role_label( 'hospitality_host' ),
				);
			}
		}
		// The Watchtower conductor has a weekend, not a talk: its date is his id.
		foreach ( Watchtower_Conductors::dates_for( $participant_id, $range_from, $range_to ) as $date ) {
			$overview_talks[] = array(
				'talkId'     => $date,
				'date'       => $date,
				'talkNumber' => null,
				'title'      => isset( $visits[ $date ] )
					? sprintf( 'Watchtower study (%d minutes)', Weekend_Meetings::VISIT_WATCHTOWER_MINUTES )
					: 'Watchtower study',
				'status'     => 'planned',
				'role'       => Watchtower_Conductors::ROLE,
				'roleLabel'  => self::public_talk_role_label( Watchtower_Conductors::ROLE ),
			);
		}
		// The congregation's next talk: the first one from today that is not
		// cancelled, with the hospitality of that one talk only. In a visit it is
		// the circuit overseer's, whether or not a talk was planned. None while
		// that talk waits to be published.
		$next_public_talk = $today > $range_to ? null : self::next_public_talk(
			self::with_hospitality(
				self::public_talk_schedule( max( $today, $range_from ), $range_to, $can_manage_public_talks, null, true ),
				$participant_id,
				$can_manage_public_talks
			),
			$today,
			array_filter( $visits, static fn( string $date ): bool => $date >= $today, ARRAY_FILTER_USE_KEY )
		);
		$away_talks       = self::own_away_public_talks( $participant_id, $range_from, $range_to );
		$overview         = self::self_assignment_overview(
			$range_from,
			$range_to,
			$terminology,
			$overview_meeting,
			$support,
			$service,
			$overview_talks,
			$away_talks
		);
		$response         = array(
			'contractVersion' => self::SCHEDULE_CONTRACT_VERSION,
			'from'            => $range_from,
			'to'              => $range_to,
			'terminology'     => $terminology,
			'supportRoles'    => $support_roles,
			'serviceKinds'    => $service_kinds,
		);
		if ( '1' !== $compact ) {
			$response += array(
				'assignments'           => $out,
				'supportAssignments'    => $support,
				'serviceAssignments'    => $service,
				'publicTalkAssignments' => $talks,
				// Since plugin 0.1.208: away talks this brother gives at other congregations.
				'awayTalkAssignments'   => $away_talks,
			);
		}
		$field_service_meetings = self::own_field_service_meetings( $participant_id, $group_id, $today );
		return $response + array(
			'overview'             => $overview,
			// Everyone sees the congregation's next public talk, assigned or not.
			'nextPublicTalk'       => $next_public_talk,
			// Since plugin 0.1.204: the publisher's own group's meetings for
			// field service (with the whole congregation's since 0.1.207; which
			// of them he conducts since 0.1.310, and those in other groups
			// since 0.1.312), and the shepherding calls he goes on as a visitor.
			'fieldServiceMeetings' => $field_service_meetings,
			'shepherdingVisits'    => self::own_shepherding_visits( $participant_id, $today, $range_to, '1' === $undated ),
			// Since plugin 0.1.206: upcoming Service Overseer group visits for
			// the publisher's group (and all groups for Service Overseer / Secretary).
			'groupVisits'          => self::own_group_visits( $participant_id, $group_id, $today, $device ),
			// Since plugin 0.1.234: upcoming congregation special events (without notes).
			'specialEvents'        => self::own_special_events( $today ),
			// Since plugin 0.1.308: the publisher's own public witnessing shifts,
			// for the Overview and the reminders the phone makes itself.
			'witnessingShifts'     => self::own_public_witnessing_shifts( $participant_id, $today ),
		) + self::self_service_summary( $participant_id, $overview, $field_service_meetings );
	}

	/**
	 * Query only the device publisher's published midweek meeting assignments within the bounded weeks.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param array  $week_ids       Meeting week IDs whose midweek meeting falls in range.
	 * @phpstan-param list<string> $week_ids
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When assignments cannot be read safely.
	 */
	private static function self_meeting_assignment_rows( string $participant_id, array $week_ids ): array {
		global $wpdb;
		if ( array() === $week_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		$args         = array_merge(
			array( Tables::name( 'assignments' ), Tables::name( 'meeting_parts' ), $participant_id ),
			$week_ids
		);
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholder list with validated database IDs.
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.meeting_part_id, a.participant_id, a.role, a.classroom, a.is_draft,
				        mp.meeting_week_id, mp.section, mp.part_number, mp.title, mp.part_type, mp.study_point
				 FROM %i a
				 INNER JOIN %i mp ON mp.id = a.meeting_part_id
				 WHERE a.participant_id = %s
				   AND mp.meeting_week_id IN ($placeholders)
				 ORDER BY mp.meeting_week_id, mp.part_number, mp.id, a.classroom, a.role, a.id LIMIT 3001",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The mobile schedule detail could not be read safely.' );
		}
		return self::published_rows( $rows );
	}

	/**
	 * One week's midweek assignments of the device's publisher, as GET /schedule
	 * shows their parts.
	 *
	 * An ordinary week returns the publisher's rows as stored and reads nothing
	 * else. A circuit-visit week reads that one week's parts and runs
	 * Schedule::project_circuit_visit_parts() over them, the same projection as
	 * GET /schedule, so there is no second rule here about which parts a
	 * circuit visit changes.
	 *
	 * @param string                   $week_id         Meeting week ID.
	 * @param array                    $rows            The publisher's joined assignment/part rows for this week.
	 * @param array<string,mixed>|null $circuit_program Circuit-visit event snapshot, if any.
	 * @phpstan-param list<array<string,mixed>> $rows
	 * @return list<array{partId:string,section:string,partNumber:int,title:string,partType:string,role:string,classroom:string,assignmentId:string,studyPoint:string|null}>
	 * @throws \RuntimeException When a circuit-visit week's stored parts cannot be read or projected safely.
	 */
	private static function self_week_meeting_entries( string $week_id, array $rows, ?array $circuit_program ): array {
		if ( null === $circuit_program ) {
			$entries = array();
			foreach ( $rows as $row ) {
				$entries[] = array(
					'partId'       => (string) $row['meeting_part_id'],
					'section'      => (string) $row['section'],
					'partNumber'   => (int) $row['part_number'],
					'title'        => (string) $row['title'],
					'partType'     => (string) $row['part_type'],
					'role'         => (string) $row['role'],
					'classroom'    => (string) ( $row['classroom'] ?? 'main' ),
					'assignmentId' => (string) $row['id'],
					'studyPoint'   => self::own_study_point( (string) $row['role'], $row['study_point'] ?? null ),
				);
			}
			return $entries;
		}

		global $wpdb;
		Db::clear_error();
		$part_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, section, part_number, title, duration, part_type, requires_assistant, delegated, song_number, start_time_override, study_point
				 FROM %i WHERE meeting_week_id = %s ORDER BY part_number, id LIMIT 101',
				Tables::name( 'meeting_parts' ),
				$week_id
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $part_rows ) || count( $part_rows ) > 100 ) {
			throw new \RuntimeException( 'The mobile schedule detail could not be read safely.' );
		}
		$assignments_by_part = array();
		foreach ( $rows as $row ) {
			$assignments_by_part[ (string) $row['meeting_part_id'] ][] = array(
				'id'        => (string) $row['id'],
				'role'      => (string) $row['role'],
				'classroom' => (string) ( $row['classroom'] ?? 'main' ),
			);
		}
		$shaped_parts = array();
		foreach ( $part_rows as $part ) {
			$part_id        = (string) $part['id'];
			$shaped_parts[] = array(
				'id'                => $part_id,
				'section'           => (string) $part['section'],
				'partNumber'        => (int) $part['part_number'],
				'title'             => (string) $part['title'],
				'duration'          => null === ( $part['duration'] ?? null ) ? null : (int) $part['duration'],
				'partType'          => (string) $part['part_type'],
				'requiresAssistant' => ! empty( $part['requires_assistant'] ),
				'delegated'         => ! empty( $part['delegated'] ),
				'songNumber'        => null === ( $part['song_number'] ?? null ) ? null : (int) $part['song_number'],
				'startTimeOverride' => $part['start_time_override'] ?? null,
				'studyPoint'        => $part['study_point'] ?? null,
				'assignments'       => $assignments_by_part[ $part_id ] ?? array(),
			);
		}
		$projected = Schedule_Export::canonical_part_order(
			Schedule::project_circuit_visit_parts( $shaped_parts, $circuit_program )
		);
		$entries   = array();
		foreach ( $projected as $part ) {
			foreach ( $part['assignments'] as $assignment ) {
				$entries[] = array(
					'partId'       => (string) $part['id'],
					'section'      => (string) $part['section'],
					'partNumber'   => (int) $part['partNumber'],
					'title'        => (string) $part['title'],
					'partType'     => (string) $part['partType'],
					'role'         => (string) $assignment['role'],
					'classroom'    => (string) ( $assignment['classroom'] ?? 'main' ),
					'assignmentId' => (string) $assignment['id'],
					'studyPoint'   => self::own_study_point( (string) $assignment['role'], $part['studyPoint'] ?? null ),
				);
			}
		}
		return $entries;
	}

	/**
	 * The study point of a part for the person who gives it, or null. It is what
	 * the student works on, so an assistant is not shown the student's.
	 *
	 * @param string $role        The person's own role in the part.
	 * @param mixed  $study_point Stored study point.
	 */
	private static function own_study_point( string $role, mixed $study_point ): ?string {
		return 'assistant' === $role || ! is_string( $study_point ) || '' === $study_point ? null : $study_point;
	}

	/**
	 * Query only the device publisher's published support assignments within the bounded weeks.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param array  $week_ids       Meeting week IDs in range.
	 * @phpstan-param list<string> $week_ids
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When support assignments cannot be read safely.
	 */
	private static function self_support_assignment_rows( string $participant_id, array $week_ids ): array {
		global $wpdb;
		if ( array() === $week_ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $week_ids ), '%s' ) );
		$args         = array_merge(
			array( Tables::name( 'support_assignments' ), $participant_id ),
			$week_ids
		);
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholder list with validated database IDs.
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sa.id, sa.meeting_week_id, sa.role, sa.participant_id, sa.is_draft
				 FROM %i sa
				 WHERE sa.participant_id = %s
				   AND sa.meeting_week_id IN ($placeholders)
				 ORDER BY sa.meeting_week_id, sa.role, sa.id LIMIT 3001",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) || count( $rows ) > 3000 ) {
			throw new \RuntimeException( 'The mobile schedule detail could not be read safely.' );
		}
		return self::published_rows( $rows );
	}

	/**
	 * Away talks this brother is scheduled to give at other congregations in the
	 * requested range, without private overseer notes. A read failure leaves the
	 * list empty so the rest of the assignments still load.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param string $from           First day of the assignments range.
	 * @param string $to             Last day of the assignments range.
	 * @return list<array<string,mixed>>
	 */
	private static function own_away_public_talks( string $participant_id, string $from, string $to ): array {
		try {
			return Public_Talk_Away::for_participant_between( $participant_id, $from, $to );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_assignments', 'away_public_talks_unreadable' );
			return array();
		}
	}

	/**
	 * The publisher's own group's meetings for field service for the Overview,
	 * each with whether he conducts it, and those he conducts in other groups.
	 * A read that fails leaves the list empty, so the assignments still load.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param int    $group_id       Their group.
	 * @param string $today          The congregation's today.
	 * @return list<array<string,mixed>>
	 */
	private static function own_field_service_meetings( string $participant_id, int $group_id, string $today ): array {
		try {
			return Field_Service_Meetings::overview_for_group( $group_id, $today, $participant_id );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_assignments', 'field_service_meetings_unreadable' );
			return array();
		}
	}

	/**
	 * The shepherding calls the publisher goes on as a visitor, from today to
	 * the end of the assignments range, without notes; the Date TBD ones too
	 * only for a client that asks (undated=1). A read that fails leaves the
	 * list empty, so the assignments still load.
	 *
	 * @param string $participant_id  The device's publisher.
	 * @param string $today           The congregation's today.
	 * @param string $to              Last day of the assignments range.
	 * @param bool   $include_undated Whether to add the visits with no date.
	 * @return list<array<string,mixed>>
	 */
	private static function own_shepherding_visits( string $participant_id, string $today, string $to, bool $include_undated = false ): array {
		try {
			return Shepherding_Calls::visits_for_visitor( $participant_id, $today, $to, $include_undated );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_assignments', 'shepherding_visits_unreadable' );
			return array();
		}
	}

	/**
	 * Upcoming Service Overseer group visits for the publisher's Overview,
	 * without notes. A read that fails leaves the list empty so assignments
	 * still load.
	 *
	 * @param string              $participant_id The device's publisher.
	 * @param int                 $group_id       The publisher's own group.
	 * @param string              $today          The congregation's today.
	 * @param array<string,mixed> $device         Authenticated device row.
	 * @return list<array<string,mixed>>
	 */
	private static function own_group_visits( string $participant_id, int $group_id, string $today, array $device ): array {
		try {
			$wp_user_id = 'admin' === (string) ( $device['mode'] ?? '' ) && ! empty( $device['wp_user_id'] )
				? (int) $device['wp_user_id']
				: null;
			return Group_Visits::overview_for_participant( $participant_id, $group_id, $today, $wp_user_id );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_assignments', 'group_visits_unreadable' );
			return array();
		}
	}

	/**
	 * The publisher's own public witnessing shifts that are not over. A read
	 * that fails leaves the list empty, so the assignments still load.
	 *
	 * @param string $participant_id The device's publisher.
	 * @param string $today          The congregation's today.
	 * @return list<array<string,mixed>>
	 */
	private static function own_public_witnessing_shifts( string $participant_id, string $today ): array {
		try {
			return Public_Witnessing::own_shifts( $participant_id, $today );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_assignments', 'public_witnessing_unreadable' );
			return array();
		}
	}

	/**
	 * Public special events overlapping the schedule window, without notes.
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 * @return list<array{id:string,type:string,label:string,startDate:string,endDate:string,cancelsMidweek:bool,cancelsWeekend:bool}>
	 */
	private static function schedule_special_events( string $from, string $to ): array {
		try {
			return Events::public_events_between( $from, $to, 60 );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_schedule', 'special_events_unreadable' );
			return array();
		}
	}

	/**
	 * Public special events coming in the next 180 days, without notes.
	 *
	 * @param string $today Congregation today (Y-m-d).
	 * @return list<array{id:string,type:string,label:string,startDate:string,endDate:string,cancelsMidweek:bool,cancelsWeekend:bool}>
	 */
	private static function own_special_events( string $today ): array {
		try {
			$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $today, new \DateTimeZone( 'UTC' ) );
			if ( false === $dt ) {
				return array();
			}
			return Events::public_events_between( $today, $dt->modify( '+180 days' )->format( 'Y-m-d' ), 24 );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_assignments', 'special_events_unreadable' );
			return array();
		}
	}

	/**
	 * What the publisher can do from the app about their own away dates and
	 * parts (since plugin 0.1.177). An older plugin leaves `selfService` out,
	 * and the app then hides both features. When the notices can't be read
	 * the block is left out too, so the assignments still load.
	 *
	 * @param string                         $participant_id         The device's publisher.
	 * @param array<string,mixed>            $overview               The assignment overview.
	 * @param array<int,array<string,mixed>> $field_service_meetings The Overview's meetings for field service.
	 * @return array<string,mixed> `selfService`, or nothing.
	 */
	private static function self_service_summary( string $participant_id, array $overview, array $field_service_meetings = array() ): array {
		$today = Input::today();
		try {
			$notices = Assignment_Notices::own( $participant_id )['notices'];
		} catch ( \RuntimeException ) {
			do_action( 'clm_overseer_internal_error', 'mobile_self_service', 'notices_unreadable' );
			return array();
		}
		return array(
			'selfService' => array(
				'today'              => $today,
				'awayDates'          => true,
				'noticeMinDays'      => Assignment_Notices::MIN_DAYS_NOTICE,
				'reasonMaxLength'    => Assignment_Notices::MAX_REASON_LENGTH,
				// Overview item id, or a field service meeting's noticeTarget => the last day a notice can be sent for it.
				'noticeTargets'      => (object) (
					Assignment_Notices::overview_targets( is_array( $overview['items'] ?? null ) ? $overview['items'] : array(), $today )
					+ Assignment_Notices::field_service_targets( $field_service_meetings )
				),
				'notices'            => $notices,
				'publicTalkOutlines' => self::public_talk_outline_flags( $participant_id ),
			),
		);
	}

	// phpcs:disable Generic.Commenting.DocComment.MissingShort
	/**
	 * Whether this publisher may suggest public-talk outlines. The catalogue
	 * itself is a separate request, and only when both flags are true.
	 *
	 * @return array{enabled:bool,approved:bool}
	 */
	private static function public_talk_outline_flags( string $participant_id ): array {
		$enabled = Public_Talk_Outlines::suggestions_enabled();
		if ( ! $enabled ) {
			return array(
				'enabled'  => false,
				'approved' => false,
			);
		}
		try {
			$approved = Public_Talk_Outlines::is_approved( $participant_id );
		} catch ( \Throwable ) {
			$approved = false;
		}
		return array(
			'enabled'  => true,
			'approved' => $approved,
		);
	}

	/**
	 * The overseer's outlines, speakers, away talks, and pending suggestions.
	 *
	 * @return array<string,mixed>
	 */
	public static function public_talk_programme(): array {
		Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );
		return Db::read_snapshot(
			static fn(): array => Public_Talk_Outlines::bundle( true ) + array( 'awayTalks' => Public_Talk_Away::list() )
		);
	}

	/**
	 * @param array<string,mixed> $input Outline fields.
	 * @return array<string,mixed>
	 */
	public static function create_public_talk_outline( array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Outlines::create_outline( $input ) );
	}

	/**
	 * @param array<string,mixed> $input Outline fields.
	 * @return array<string,mixed>
	 */
	public static function update_public_talk_outline( string $id, array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Outlines::update_outline( $id, $input ) );
	}

	/**
	 * @param array<string,mixed> $input Approval and outline ids.
	 * @return array<string,mixed>
	 */
	public static function save_public_talk_speaker( string $id, array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Outlines::save_speaker( $id, $input ) );
	}

	/**
	 * @param array<string,mixed> $input Visiting speaker fields.
	 * @return array<string,mixed>
	 */
	public static function create_visiting_speaker( array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Outlines::create_visiting( $input ) );
	}

	/**
	 * @param array<string,mixed> $input Visiting speaker fields.
	 * @return array<string,mixed>
	 */
	public static function update_visiting_speaker( string $id, array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Outlines::update_visiting( $id, $input ) );
	}

	/**
	 * @param array<string,mixed> $input Away talk fields.
	 * @return array<string,mixed>
	 */
	public static function create_away_talk( array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Away::create( $input ) );
	}

	/**
	 * @param array<string,mixed> $input Away talk fields.
	 * @return array<string,mixed>
	 */
	public static function update_away_talk( string $id, array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Away::update( $id, $input ) );
	}

	/**
	 * @return array{success:true}
	 */
	public static function delete_away_talk( string $id ): array {
		return self::as_public_talk_manager(
			static function () use ( $id ): array {
				Public_Talk_Away::delete( $id );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * @param array<string,mixed> $input Auto-fill options.
	 * @return array<string,mixed>
	 */
	public static function preview_public_talk_autofill( array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Autofill::preview( $input ) );
	}

	/**
	 * @param array<string,mixed> $input Confirmed auto-fill plan.
	 * @return array<string,mixed>
	 */
	public static function apply_public_talk_autofill( array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Autofill::apply( $input ) );
	}

	/**
	 * @param array<string,mixed> $input CSV import.
	 * @return array<string,mixed>
	 */
	public static function import_public_talks( array $input ): array {
		return self::as_public_talk_manager( static fn(): array => Public_Talk_Import::handle( $input ) );
	}

	/**
	 * @param array<string,mixed> $input enabled.
	 * @return array{enabled:bool}
	 */
	public static function set_outline_suggestions_enabled( array $input ): array {
		return self::as_public_talk_manager(
			static fn(): array => Public_Talk_Outlines::set_suggestions_enabled( Input::boolean( $input['enabled'] ?? null, 'enabled' ) )
		);
	}

	/**
	 * @param array<string,mixed> $input decision.
	 * @return array<string,mixed>
	 */
	public static function review_outline_suggestion( string $id, array $input ): array {
		return self::as_public_talk_manager(
			static fn(): array => Public_Talk_Outlines::review_suggestion( $id, (string) ( $input['decision'] ?? '' ) )
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function own_public_talk_outlines(): array {
		return self::as_connected_device(
			static fn(): array => Public_Talk_Outlines::own( self::device_participant_id() )
		);
	}

	/**
	 * @param array<string,mixed> $input outlineIds.
	 * @return array<string,mixed>
	 */
	public static function submit_own_public_talk_outlines( array $input ): array {
		return self::as_connected_device(
			static function () use ( $input ): array {
				$ids = $input['outlineIds'] ?? null;
				if ( ! is_array( $ids ) ) {
					throw new Domain_Error( 'outlineIds must be a list.', 400, 'invalid_outline_ids' );
				}
				return Public_Talk_Outlines::submit_own( self::device_participant_id(), $ids );
			}
		);
	}

	/**
	 * Run an overseer change once the phone is still allowed to manage talks.
	 *
	 * @template T
	 * @param callable():T $callback Domain write.
	 * @return T
	 */
	// phpcs:enable Generic.Commenting.DocComment.MissingShort

	/**
	 * Run an overseer change once the phone may still manage public talks.
	 *
	 * @template T
	 * @param callable():T $callback Domain work.
	 * @return T
	 */
	private static function as_public_talk_manager( callable $callback ): mixed {
		return Access::with_provisioning_lock(
			static function () use ( $callback ) {
				Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );
				return $callback();
			}
		);
	}

	/**
	 * The publisher's current and upcoming away dates.
	 *
	 * @return array<string,mixed>
	 */
	public static function away_dates(): array {
		return Away_Self_Service::overview( self::device_participant_id() );
	}

	/**
	 * Add one away period from the publisher's phone.
	 *
	 * An app, or a page opened before an update, that can't show the parts the
	 * dates cover is refused when there are any, as before: it would only say
	 * that the dates were saved.
	 *
	 * @param array<string,mixed> $input Exactly start, end, days and note.
	 * @return array<string,mixed> The away dates after the change.
	 */
	public static function add_away_date( array $input ): array {
		return self::as_connected_device( static fn(): array => Away_Self_Service::add( self::device_participant_id(), $input, self::device_shows_away_clashes() ) );
	}

	/** Whether the connected app shows the `clashes` of an away-dates answer, by the version it reports. */
	private static function device_shows_away_clashes(): bool {
		$minimum = match ( (string) ( self::$device['platform'] ?? '' ) ) {
			'android' => self::MIN_AWAY_CLASH_ANDROID_APP_VERSION,
			'web'     => self::MIN_AWAY_CLASH_WEB_APP_VERSION,
			default   => null,
		};
		// A test build adds "-local-debug" to its version.
		return null !== $minimum
			&& 1 === preg_match( '/^\d{1,4}(?:\.\d{1,4}){1,3}(?=-|$)/D', (string) ( self::$device['app_version'] ?? '' ), $version )
			&& version_compare( $version[0], $minimum, '>=' );
	}

	/**
	 * Remove one away period the publisher added in the app.
	 *
	 * @param array<string,mixed> $input Exactly `key`.
	 * @return array<string,mixed> The away dates after the change.
	 */
	public static function remove_away_date( array $input ): array {
		return self::as_connected_device( static fn(): array => Away_Self_Service::remove( self::device_participant_id(), $input ) );
	}

	/**
	 * Tell whoever schedules a part that the publisher can't do it.
	 *
	 * @param array<string,mixed> $input Exactly `target` and `reason`.
	 * @return array<string,mixed> The publisher's notices after the change.
	 */
	public static function send_assignment_notice( array $input ): array {
		return self::as_connected_device( static fn(): array => Assignment_Notices::send( self::device_participant_id(), $input ) );
	}

	/**
	 * Withdraw one of the publisher's open notices.
	 *
	 * @param string $notice_id Notice identifier.
	 * @return array<string,mixed> The publisher's notices after the change.
	 */
	public static function withdraw_assignment_notice( string $notice_id ): array {
		return self::as_connected_device( static fn(): array => Assignment_Notices::withdraw( self::device_participant_id(), $notice_id ) );
	}

	/**
	 * Run a publisher's own change under the access lock, once the phone is
	 * known to be still connected.
	 *
	 * Authentication read the phone and its publisher before the lock, and
	 * deactivating a publisher revokes their phones under that lock, so a
	 * request that waited for it must not write for a phone revoked meanwhile.
	 * The publisher's row is checked again under the lock by the change itself.
	 *
	 * @template T
	 * @param callable(): T $write The change.
	 * @return T
	 */
	private static function as_connected_device( callable $write ): mixed {
		return Access::with_provisioning_lock(
			static function () use ( $write ): mixed {
				self::require_device_still_connected();
				return $write();
			}
		);
	}

	/**
	 * Mark a notice handled from an administrator phone whose account
	 * schedules that kind of part.
	 *
	 * The phone and the account's permission are read again under the access
	 * lock, as for the phone's other schedule changes. A phone with no scope
	 * to change any kind of part is refused before any notice is read.
	 *
	 * @param string $notice_id Notice identifier.
	 * @return array{publisherNotices:list<array<string,mixed>>} The open notices after the change.
	 * @throws Domain_Error When the phone may not handle notices.
	 */
	public static function handle_assignment_notice( string $notice_id ): array {
		$device = self::require_device();
		$scoped = array_filter(
			array_keys( self::NOTICE_KIND_SCOPES ),
			static fn( string $kind ): bool => self::device_has_notice_kind_scope( $device, $kind )
		);
		if ( array() === $scoped ) {
			throw new Domain_Error( 'You are not allowed to perform this action.', 403, 'forbidden' );
		}
		return Access::with_provisioning_lock(
			static function () use ( $device, $notice_id ): array {
				self::require_device_still_connected();
				$fresh = static fn( string $kind ): bool => self::device_has_notice_kind_scope( $device, $kind )
					&& true === Access::refresh_current_user_permission( Assignment_Notices::KIND_CAPABILITIES[ $kind ] )
					&& Assignment_Notices::covers_kind( $kind );
				Assignment_Notices::mark_handled( $notice_id, $fresh );
				$kinds = Assignment_Notices::managed_kinds( static fn( string $kind ): bool => self::device_manages_notice_kind( $device, $kind ) );
				return array( 'publisherNotices' => Assignment_Notices::open_for( static fn( string $kind ): bool => in_array( $kind, $kinds, true ) ) );
			}
		);
	}

	/**
	 * GET /assignment-notices from an administrator phone: the Requests
	 * screen's open notices, the same list the schedule carries, and those
	 * marked handled in the last two weeks, for the kinds of part the phone's
	 * account schedules (since plugin 0.1.188).
	 *
	 * Gated like marking a notice handled: a phone with no scope to change any
	 * kind of part is refused before any notice is read, and each kind then
	 * needs that scope and the account's live permission.
	 *
	 * @return array{contractVersion:int,kinds:list<string>,handledDays:int,publisherNotices:list<array<string,mixed>>,handledNotices:list<array<string,mixed>>}
	 * @throws Domain_Error When the phone may not handle notices.
	 */
	public static function publisher_requests(): array {
		$device = self::require_device();
		$scoped = array_filter(
			array_keys( self::NOTICE_KIND_SCOPES ),
			static fn( string $kind ): bool => self::device_has_notice_kind_scope( $device, $kind )
		);
		if ( array() === $scoped ) {
			throw new Domain_Error( 'You are not allowed to perform this action.', 403, 'forbidden' );
		}
		// Each kind's permission is checked once per request.
		$kinds   = Assignment_Notices::managed_kinds( static fn( string $kind ): bool => self::device_manages_notice_kind( $device, $kind ) );
		$manages = static fn( string $kind ): bool => in_array( $kind, $kinds, true );
		return array(
			'contractVersion'  => self::REQUESTS_CONTRACT_VERSION,
			'kinds'            => $kinds,
			'handledDays'      => Assignment_Notices::HANDLED_HISTORY_DAYS,
			'publisherNotices' => Assignment_Notices::open_for( $manages ),
			'handledNotices'   => Assignment_Notices::recently_handled_for( $manages ),
		);
	}

	/**
	 * GET /schedule: the schedule, plus open notices from publishers for the
	 * kinds of part this phone's account schedules (since plugin 0.1.177).
	 *
	 * @param mixed $from_input Requested start date.
	 * @param mixed $to_input   Requested end date.
	 * @param mixed $classrooms '1' from an app that knows auxiliary classrooms; see schedule().
	 * @param mixed $slips      '1' from an app that never keeps the S-89 slips; see schedule().
	 * @param mixed $meetings   '1' from an app that knows that one of a week's meetings can be cancelled; see schedule().
	 * @param mixed $drafts     '1' from an app that knows that names can wait to be published; see schedule().
	 * @return array<string,mixed>
	 */
	public static function schedule_response( mixed $from_input = null, mixed $to_input = null, mixed $classrooms = null, mixed $slips = null, mixed $meetings = null, mixed $drafts = null ): array {
		if ( ! self::device_may_read_schedule( self::require_device() ) ) {
			throw new Domain_Error( 'This device is not allowed to perform that action.', 403, 'mobile_scope_forbidden' );
		}
		$schedule = self::schedule( $from_input, $to_input, $classrooms, $slips, $meetings, $drafts );
		// Congregation special events (since plugin 0.1.234): public dates and
		// titles for everyone on the Schedule; only the Coordinator manages them.
		// Read here, not in schedule(), so GET /assignments reads them once.
		$schedule['specialEvents']          = self::schedule_special_events( (string) $schedule['from'], (string) $schedule['to'] );
		$schedule['canManageSpecialEvents'] = self::device_can_manage_special_events( self::require_device() );
		$notices                            = self::publisher_notices( self::require_device() );
		if ( null !== $notices ) {
			$schedule['publisherNotices'] = $notices;
		}
		// Auxiliary pioneer applications (since plugin 0.1.240): only for an
		// account that answers them, with how many are waiting, so the apps
		// show Requests and its count without another request. Left out
		// otherwise, and when they cannot be read: the schedule still loads.
		if ( self::device_decides_auxiliary_pioneer_or_false( self::require_device() ) ) {
			$schedule['canDecideAuxiliaryPioneer'] = true;
			try {
				$schedule['auxiliaryPioneerOpenCount'] = Auxiliary_Pioneer::open_count();
			} catch ( \Throwable ) {
				do_action( 'clm_overseer_internal_error', 'mobile_schedule', 'auxiliary_pioneer_count_unreadable' );
			}
		}
		return $schedule;
	}

	/**
	 * GET /schedule-drafts from an administrator phone (since plugin 0.1.329):
	 * every coming month in which names wait to be published, of the schedules
	 * its account plans. With a schedule and a month: that month, with the names.
	 *
	 * No new scope, which would cut off the logins of older apps: schedule:read
	 * is on publishers' phones too, so the phone must also be able to change the
	 * schedule it asks for.
	 *
	 * @param mixed $kind  One of the four schedules, or null for all of them.
	 * @param mixed $month Month (YYYY-MM), or null.
	 * @return array<string,mixed> `drafts`, or Schedule_Drafts::detail().
	 * @throws Domain_Error When this is not an administrator's phone, or it does not plan this schedule.
	 */
	public static function schedule_drafts( mixed $kind = null, mixed $month = null ): array {
		$device = self::require_device();
		if ( 'admin' !== (string) ( $device['mode'] ?? '' ) ) {
			throw new Domain_Error( 'You are not allowed to perform this action.', 403, 'forbidden' );
		}
		if ( null === $kind && null === $month ) {
			return array( 'drafts' => Schedule_Drafts::overview( self::planned_schedules( $device ) ) );
		}
		self::require_planned_schedule( $kind );
		return Schedule_Drafts::detail( $kind, $month );
	}

	/**
	 * Publish one month of one schedule from an administrator phone that plans it.
	 *
	 * @param array<string,mixed> $input Exactly kind, month and expectedToken.
	 * @return array<string,mixed> Schedule_Drafts::publish().
	 * @throws Domain_Error When the phone does not plan this schedule, the draft changed or nothing waits.
	 */
	public static function publish_schedule_draft( array $input ): array {
		self::assert_all_keys( $input, array( 'kind', 'month', 'expectedToken' ), 'Publish' );
		self::require_planned_schedule( $input['kind'] );
		// It can't be undone, so the phone is checked again under the lock.
		return self::as_connected_device( static fn(): array => Schedule_Drafts::publish( $input ) );
	}

	/**
	 * Require a phone that plans one of the schedules that stay a draft until they are published.
	 *
	 * @param mixed $kind Candidate schedule.
	 * @throws Domain_Error When it is none of the four, or the phone may not change it.
	 */
	private static function require_planned_schedule( mixed $kind ): void {
		$kind = Input::enum( $kind, array_keys( Schedule_Drafts::CAPABILITIES ), 'kind' );
		self::require_device_management( self::SCHEDULE_DRAFT_SCOPES[ $kind ], Schedule_Drafts::CAPABILITIES[ $kind ] );
	}

	/**
	 * GET /overview/admin: the numbers an administrator's Overview and More
	 * screens show, so a phone need not read whole lists, with their names and
	 * audit records, to say "61 of 79 in".
	 *
	 * Numbers and dates only: no names and no IDs. Each block is there only when
	 * the account may have it now. One that cannot be read is left out and
	 * noted, so a phone never takes it for zero, and the others still arrive.
	 *
	 * @return array{contractVersion:int,today:string,reports?:array{month:int,year:int,received:int,expected:int},attendance?:array{toEnter:int,latestDate:string|null,latestWeekStart:string|null},notices?:array{showing:int,waiting?:int}}
	 * @throws Domain_Error When this is not an administrator's device.
	 */
	public static function admin_overview(): array {
		$device = self::require_device();
		if ( 'admin' !== (string) ( $device['mode'] ?? '' ) ) {
			throw new Domain_Error( 'This device is not allowed to perform that action.', 403, 'mobile_scope_forbidden' );
		}
		$overview = array(
			'contractVersion' => 1,
			'today'           => Input::today(),
		);
		try {
			$reports = self::overview_reports( $device );
			if ( null !== $reports ) {
				$overview['reports'] = $reports;
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_admin_overview', 'reports_unreadable' );
		}
		try {
			$attendance = self::overview_attendance( $device );
			if ( null !== $attendance ) {
				$overview['attendance'] = $attendance;
			}
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_admin_overview', 'attendance_unreadable' );
		}
		try {
			// What the Notice board shows this person: GET /messages reads the same list.
			$rights  = self::notice_rights();
			$notices = array( 'showing' => count( Announcements::active( $rights['context'] ) ) );
			if ( $rights['canApprove'] ) {
				// Only for who can answer them; the others read their own in GET /messages/proposals.
				// Unreadable, it takes the block with it: without `waiting` it would look like nothing to answer.
				$notices['waiting'] = Notice_Proposals::waiting_count();
			}
			$overview['notices'] = $notices;
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'mobile_admin_overview', 'notices_unreadable' );
		}
		return $overview;
	}

	/**
	 * How many field service reports of the month now due are in, or null when
	 * this account does not manage field service.
	 *
	 * @param array<string,mixed> $device Current authenticated mobile device.
	 * @return array{month:int,year:int,received:int,expected:int}|null
	 */
	private static function overview_reports( array $device ): ?array {
		if ( ! self::device_can_manage( $device, self::FIELD_SERVICE_READ_SCOPE, Capabilities::MANAGE_FIELD_SERVICE ) ) {
			return null;
		}
		$period = Self_Reports::latest_due_period();
		return $period + Field_Service::month_progress( $period['month'], $period['year'] );
	}

	/**
	 * The meetings whose attendance this device could still enter, or null when
	 * it may not. The refusal of the attendance screens' own read decides, so
	 * this follows whatever they allow.
	 *
	 * @param array<string,mixed> $device Current authenticated mobile device.
	 * @return array{toEnter:int,latestDate:string|null,latestWeekStart:string|null}|null
	 */
	private static function overview_attendance( array $device ): ?array {
		if ( ! self::device_can_write_attendance( $device ) ) {
			return null;
		}
		try {
			return self::run_attendance_read( static fn(): array => Meeting_Attendance::to_enter() );
		} catch ( Domain_Error ) {
			return null;
		}
	}

	/**
	 * Whether a device may read GET /schedule.
	 *
	 * The route also accepts session:self (since plugin 0.1.221) so the
	 * participant web app can show the read-only schedule an Android
	 * participant sees. That scope is held by other logins too, so only a
	 * device holding schedule:read, or a participant web device with exactly
	 * the web participant scope set, may read it. A territory-only Group
	 * Overseer device (Android or web) may not.
	 *
	 * @param array<string,mixed> $device Current authenticated mobile device.
	 */
	private static function device_may_read_schedule( array $device ): bool {
		$scopes = self::scopes( (string) ( $device['scopes'] ?? '' ) );
		if ( in_array( 'schedule:read', $scopes, true ) ) {
			return true;
		}
		return 'participant' === (string) ( $device['mode'] ?? '' )
			&& 'web' === (string) ( $device['platform'] ?? '' )
			&& self::WEB_PARTICIPANT_SCOPE === $scopes;
	}

	/**
	 * Open notices this device may see; null when its account schedules no
	 * kind of part, or when they can't be read (the schedule still loads).
	 *
	 * @param array<string,mixed> $device Current authenticated mobile device.
	 * @return list<array<string,mixed>>|null
	 */
	private static function publisher_notices( array $device ): ?array {
		// Each kind's permission is checked once per request.
		$kinds = Assignment_Notices::managed_kinds( static fn( string $kind ): bool => self::device_manages_notice_kind( $device, $kind ) );
		if ( array() === $kinds ) {
			return null;
		}
		try {
			return Assignment_Notices::open_for( static fn( string $kind ): bool => in_array( $kind, $kinds, true ) );
		} catch ( \RuntimeException ) {
			do_action( 'clm_overseer_internal_error', 'mobile_publisher_notices', 'notices_unreadable' );
			return null;
		}
	}

	/**
	 * Whether an administrator device may see and handle one kind of notice:
	 * the same scope and capability that let it change that kind of part.
	 *
	 * @param array<string,mixed> $device Current authenticated mobile device.
	 * @param string              $kind   Notice kind.
	 */
	private static function device_manages_notice_kind( array $device, string $kind ): bool {
		return isset( self::NOTICE_KIND_SCOPES[ $kind ], Assignment_Notices::KIND_CAPABILITIES[ $kind ] )
			&& self::device_can_manage( $device, self::NOTICE_KIND_SCOPES[ $kind ], Assignment_Notices::KIND_CAPABILITIES[ $kind ] )
			&& Assignment_Notices::covers_kind( $kind );
	}

	/**
	 * Whether an administrator device holds the scope to change one kind of
	 * part, before any permission is checked.
	 *
	 * @param array<string,mixed> $device Current authenticated mobile device.
	 * @param string              $kind   Notice kind.
	 */
	private static function device_has_notice_kind_scope( array $device, string $kind ): bool {
		return isset( self::NOTICE_KIND_SCOPES[ $kind ], Assignment_Notices::KIND_CAPABILITIES[ $kind ] )
			&& 'admin' === (string) ( $device['mode'] ?? '' )
			&& in_array( self::NOTICE_KIND_SCOPES[ $kind ], self::scopes( (string) ( $device['scopes'] ?? '' ) ), true );
	}

	/**
	 * The congregation's next public talk from today, without cancelled ones.
	 *
	 * @param list<array<string,mixed>>         $talks  Schedule talks, soonest first, with hospitality.
	 * @param string                            $today  Site date.
	 * @param array<string,array<string,mixed>> $visits Weekend_Meetings::visits() from today on.
	 * @return array<string,mixed>|null
	 */
	private static function next_public_talk( array $talks, string $today, array $visits = array() ): ?array {
		$visit_date = array_key_first( $visits );
		if ( null !== $visit_date && ( array() === $talks || $visit_date < (string) $talks[0]['date'] ) ) {
			$talks = array(
				self::visit_talk(
					array(
						'id'     => substr( 'visit-' . $visits[ $visit_date ]['eventId'], 0, 64 ),
						'date'   => $visit_date,
						'status' => 'planned',
					),
					$visits[ $visit_date ]
				),
			);
		}
		foreach ( $talks as $talk ) {
			if ( 'cancelled' === $talk['status'] || (string) $talk['date'] < $today ) {
				continue;
			}
			if ( in_array( 'speaker', $talk['draftRoles'] ?? array(), true ) ) {
				return null;
			}
			return array(
				'id'          => $talk['id'],
				'date'        => $talk['date'],
				'talkNumber'  => $talk['talkNumber'],
				'title'       => $talk['title'],
				'speakerName' => $talk['speakerName'],
				'isLocal'     => $talk['isLocal'],
				'hospitality' => $talk['hospitality'],
			) + ( isset( $talk['livestream'] ) ? array( 'livestream' => $talk['livestream'] ) : array() );
		}
		return null;
	}

	/**
	 * Add each talk's hospitality, as this device's publisher sees it.
	 *
	 * @param list<array<string,mixed>> $talks          Mobile talk projections.
	 * @param string|null               $participant_id The device's publisher, when linked.
	 * @param bool                      $manager        Whether the device manages public talks.
	 * @param bool                      $with_drafts    Whether it gets a host who waits to be published.
	 * @return list<array<string,mixed>>
	 */
	private static function with_hospitality( array $talks, ?string $participant_id, bool $manager, bool $with_drafts = false ): array {
		$states = Public_Talk_Hospitality::states( $talks, $participant_id, $manager, $with_drafts );
		$hosts  = $manager && array() !== $talks
			? Public_Talk_Hospitality::hosts_by_talk( array_map( static fn( array $talk ): string => (string) $talk['id'], $talks ), $with_drafts )
			: array();
		return array_map(
			static function ( array $talk ) use ( $states, $hosts, $manager ): array {
				$id    = (string) $talk['id'];
				$extra = array( 'hospitality' => $states[ $id ] );
				if ( $manager ) {
					$extra['hospitalityHostId'] = isset( $hosts[ $id ] ) ? $hosts[ $id ]['participantId'] : null;
				}
				return $talk + $extra;
			},
			$talks
		);
	}

	/**
	 * Offer, or withdraw this publisher's offer, to host a visiting speaker.
	 *
	 * @param string              $talk_id Talk identifier.
	 * @param array<string,mixed> $input   Exactly `offer` (true to offer, false to withdraw).
	 * @return array<string,mixed> The talk's hospitality as this device now sees it.
	 * @throws Domain_Error When the request is invalid or someone else already offered.
	 */
	public static function public_talk_hospitality( string $talk_id, array $input ): array {
		self::assert_all_keys( $input, array( 'offer' ), 'hospitality' );
		if ( ! is_bool( $input['offer'] ) ) {
			throw new Domain_Error( 'offer is invalid.', 400, 'invalid_offer' );
		}
		$participant_id = self::device_participant_id();
		$talk_id        = Input::id( $talk_id, 'talkId' );
		if ( $input['offer'] ) {
			Public_Talk_Hospitality::offer( $participant_id, $talk_id );
		} else {
			Public_Talk_Hospitality::withdraw( $participant_id, $talk_id );
		}
		$device  = self::require_device();
		$manager = self::device_can_manage( $device, 'public-talks:swap', Capabilities::MANAGE_PUBLIC_TALKS );
		return Public_Talk_Hospitality::state_for_talk( $talk_id, $participant_id, $manager, self::sees_drafts( $device ) );
	}

	/**
	 * The public witnessing shifts the device's publisher may book.
	 *
	 * @return array<string,mixed>
	 * @throws Domain_Error When the publisher is not approved for public witnessing.
	 */
	public static function public_witnessing(): array {
		return Public_Witnessing::publisher_bundle( self::device_participant_id() );
	}

	/**
	 * Book a public witnessing shift for the device's publisher.
	 *
	 * @param string              $shift_id Shift identifier.
	 * @param array<string,mixed> $input    {date, awayConfirmed?}.
	 * @return array<string,mixed> The shift as the publisher sees it now.
	 * @throws Domain_Error When the shift cannot be booked.
	 */
	public static function book_public_witnessing( string $shift_id, array $input ): array {
		$participant_id = self::device_participant_id();
		return self::as_connected_device( static fn (): array => Public_Witnessing::book( $participant_id, $shift_id, $input ) );
	}

	/**
	 * Cancel the device's publisher's own public witnessing booking.
	 *
	 * @param string              $shift_id Shift identifier.
	 * @param array<string,mixed> $input    {date}.
	 * @return array<string,mixed> The shift as the publisher sees it now, or null when they no longer do.
	 * @throws Domain_Error When the shift has started.
	 */
	public static function cancel_public_witnessing( string $shift_id, array $input ): array {
		$participant_id = self::device_participant_id();
		return self::as_connected_device( static fn (): array => Public_Witnessing::cancel( $participant_id, $shift_id, $input ) );
	}

	/**
	 * Maintenance task cards overview for the signed-in device (manager or assigned publisher).
	 *
	 * @return array<string,mixed>
	 */
	public static function maintenance_overview(): array {
		return self::as_connected_device( static fn (): array => Maintenance::mobile_overview( self::require_device() ) );
	}

	/**
	 * Name-only active publishers for maintenance pickers (managers or Elder/MS main assignee only).
	 *
	 * @param mixed $assignment_id Optional assignment ID scoping Elder/MS check.
	 * @return array<string,mixed>
	 */
	public static function maintenance_candidates( mixed $assignment_id = null ): array {
		$aid = is_string( $assignment_id ) && '' !== trim( $assignment_id ) ? trim( $assignment_id ) : null;
		return self::as_connected_device(
			static fn (): array => Maintenance::candidates( Maintenance::mobile_actor( self::require_device() ), $aid )
		);
	}

	/**
	 * Create a maintenance task assignment (KHC, Assistant, Coordinator, or Secretary).
	 *
	 * @param array<string,mixed> $input Assignment payload.
	 * @return array<string,mixed>
	 */
	public static function create_maintenance_assignment( array $input ): array {
		return self::as_connected_device(
			static fn (): array => Maintenance::create_assignment( $input, Maintenance::mobile_actor( self::require_device() ) )
		);
	}

	/**
	 * Update a maintenance task assignment (manager only).
	 *
	 * @param string              $assignment_id Assignment ID.
	 * @param array<string,mixed> $input         Updated fields.
	 * @return array<string,mixed>
	 */
	public static function update_maintenance_assignment( string $assignment_id, array $input ): array {
		return self::as_connected_device(
			static fn (): array => Maintenance::update_assignment( $assignment_id, $input, Maintenance::mobile_actor( self::require_device() ) )
		);
	}

	/**
	 * Tick, mark N/A, or clear one checklist item (main assignee, helper, or manager).
	 *
	 * @param string              $assignment_id Assignment ID.
	 * @param array<string,mixed> $input         {itemId, status}.
	 * @return array<string,mixed>
	 */
	public static function update_maintenance_checklist( string $assignment_id, array $input ): array {
		return self::as_connected_device(
			static fn (): array => Maintenance::update_checklist_item( $assignment_id, $input, Maintenance::mobile_actor( self::require_device() ) )
		);
	}

	/**
	 * Submit final task completion (main assignee or manager only).
	 *
	 * @param string              $assignment_id Assignment ID.
	 * @param array<string,mixed> $input         Completion fields.
	 * @return array<string,mixed>
	 */
	public static function complete_maintenance_assignment( string $assignment_id, array $input ): array {
		return self::as_connected_device(
			static fn (): array => Maintenance::submit_completion( $assignment_id, $input, Maintenance::mobile_actor( self::require_device() ) )
		);
	}

	/**
	 * Mark a completed task card as recorded in the portal (manager only).
	 *
	 * @param string $assignment_id Assignment ID.
	 * @return array<string,mixed>
	 */
	public static function record_maintenance_assignment( string $assignment_id ): array {
		return self::as_connected_device(
			static fn (): array => Maintenance::mark_recorded( $assignment_id, Maintenance::mobile_actor( self::require_device() ) )
		);
	}

	/**
	 * Cancel a maintenance task assignment (manager only).
	 *
	 * @param string              $assignment_id Assignment ID.
	 * @param array<string,mixed> $input         {rowVersion?}.
	 * @return array<string,mixed>
	 */
	public static function cancel_maintenance_assignment( string $assignment_id, array $input = array() ): array {
		return self::as_connected_device(
			static fn (): array => Maintenance::cancel_assignment( $assignment_id, Maintenance::mobile_actor( self::require_device() ), $input )
		);
	}

	/**
	 * Request helpers for an active task card (main assignee only; Elder/MS picker gated).
	 *
	 * @param string              $assignment_id Assignment ID.
	 * @param array<string,mixed> $input         {requestedParticipantIds?, note?}.
	 * @return array<string,mixed>
	 */
	public static function create_maintenance_helper_request( string $assignment_id, array $input ): array {
		return self::as_connected_device(
			static fn (): array => Maintenance::create_helper_request( $assignment_id, $input, Maintenance::mobile_actor( self::require_device() ) )
		);
	}

	/**
	 * Skip the month a maintenance task card is waiting for (manager only).
	 *
	 * @param string              $card_id Card ID.
	 * @param array<string,mixed> $input   {month, rowVersion?}.
	 * @return array<string,mixed>
	 */
	public static function skip_maintenance_month( string $card_id, array $input ): array {
		return self::as_connected_device(
			static fn (): array => Maintenance::skip_month( $card_id, $input, Maintenance::mobile_actor( self::require_device() ) )
		);
	}

	/**
	 * Approve or decline a helper request (manager only).
	 *
	 * @param string              $request_id Helper request ID.
	 * @param array<string,mixed> $input      {decision, addHelperIds?}.
	 * @return array<string,mixed>
	 */
	public static function handle_maintenance_helper_request( string $request_id, array $input ): array {
		return self::as_connected_device(
			static fn (): array => Maintenance::handle_helper_request( $request_id, $input, Maintenance::mobile_actor( self::require_device() ) )
		);
	}

	/**
	 * Filled-in task card PDF for one assignment (manager, main assignee, or helper).
	 *
	 * @param string $assignment_id Assignment ID.
	 */
	public static function maintenance_assignment_pdf( string $assignment_id ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device['id'] ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$export = Maintenance::read_assignment_pdf( $assignment_id, Maintenance::mobile_actor( $device ) );
		Security::require_audit( 'mobile.maintenance.assignment_pdf', 'maintenance', $assignment_id, null, 'success', array( 'byte_size' => strlen( $export['bytes'] ) ) );
		return self::pdf_attachment( $export );
	}

	/**
	 * Original encrypted task card PDF (manager or assigned member).
	 *
	 * @param string $card_id Card ID.
	 */
	public static function maintenance_card_pdf( string $card_id ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device['id'] ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$export = Maintenance::read_card_pdf( $card_id, Maintenance::mobile_actor( $device ) );
		Security::require_audit( 'mobile.maintenance.card_pdf', 'maintenance', $card_id, null, 'success', array( 'byte_size' => strlen( $export['bytes'] ) ) );
		return self::pdf_attachment( $export );
	}

	/**
	 * Yearly maintenance plan PDF (manager only).
	 *
	 * @param mixed $year Optional year.
	 */
	public static function maintenance_yearly_schedule_pdf( mixed $year = null ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device['id'] ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$target_year = is_numeric( $year ) ? (int) $year : (int) current_datetime()->format( 'Y' );
		$export      = Maintenance::yearly_schedule_pdf( $target_year, Maintenance::mobile_actor( $device ) );
		Security::require_audit( 'mobile.maintenance.yearly_schedule_pdf', 'maintenance', (string) $target_year, null, 'success', array( 'byte_size' => strlen( $export['bytes'] ) ) );
		return self::pdf_attachment( $export );
	}

	/**
	 * Meetings for field service as the manager screens show them. Uses the
	 * existing field-service:read scope (a new scope would erase older apps'
	 * pairings); the domain rechecks clm_manage_field_service, read fresh, and
	 * lists only the account's own groups, with the whole congregation's
	 * meetings when the app asks for them (app 0.47.0 and later), monthly
	 * meetings when it asks for those (app 0.59.0 and later) and meetings whose
	 * groups take turns when it asks for those (app 0.98.0 and later).
	 *
	 * @param mixed $from    First date; today when empty.
	 * @param mixed $to      Last date; six weeks on when empty.
	 * @param mixed $whole   "1" to include whole-congregation meetings (groupId 0).
	 * @param mixed $monthly "1" to include monthly meetings.
	 * @param mixed $turns   "1" to include meetings whose groups take turns.
	 * @return array<string,mixed>
	 */
	public static function field_service_meetings( mixed $from = null, mixed $to = null, mixed $whole = null, mixed $monthly = null, mixed $turns = null ): array {
		self::require_device_management( self::FIELD_SERVICE_READ_SCOPE, Capabilities::MANAGE_FIELD_SERVICE );
		return Field_Service_Meetings::bundle( $from, $to, $whole, $monthly, $turns );
	}

	/**
	 * Stream the coming meetings for field service of one to three months as
	 * a PDF, the one WordPress's Field Service Meetings page downloads.
	 *
	 * The existing field-service:read scope (a new scope would erase older
	 * apps' pairings); the account's clm_manage_field_service is read fresh
	 * here and again by Field_Service_Meetings::for_export(), which lists the
	 * account's own groups and the whole congregation's meetings. The period
	 * is checked before the phone's PDF allowance is spent, so a past month
	 * costs nothing.
	 *
	 * @param mixed $month_input  First calendar month.
	 * @param mixed $year_input   Year of the first month.
	 * @param mixed $months_input How many months, 1 to 3; one when left out.
	 * @throws Domain_Error When this phone may not manage field service meetings, the period is invalid or past, or the PDF allowance is used up.
	 */
	public static function field_service_meeting_schedule_pdf( mixed $month_input = null, mixed $year_input = null, mixed $months_input = null ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		if ( ! self::device_can_manage( $device, self::FIELD_SERVICE_READ_SCOPE, Capabilities::MANAGE_FIELD_SERVICE ) ) {
			throw new Domain_Error( 'You are not allowed to perform this action.', 403, 'forbidden' );
		}
		$month  = Input::integer( $month_input, 1, 12, 'month' );
		$year   = Input::integer( $year_input, 2000, 2200, 'year' );
		$months = null === $months_input || '' === $months_input ? 1 : Input::integer( $months_input, 1, 3, 'months' );
		Field_Service_Meeting_Schedule_Export::period( $month, $year, $months );
		// The same small per-device allowance as the other PDFs.
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device['id'] ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$export = Field_Service_Meeting_Schedule_Export::build( $month, $year, $months );
		Security::require_audit(
			'mobile.field_service_meetings.schedule_pdf',
			'field_service_meeting_schedule',
			hash( 'sha256', sprintf( '%04d-%02d', $year, $month ) . '|' . $months ),
			null,
			'success',
			array(
				'period'       => sprintf( '%04d-%02d', $year, $month ),
				'record_count' => $export['count'],
				'byte_size'    => strlen( $export['bytes'] ),
			)
		);
		return self::pdf_attachment( $export );
	}

	/**
	 * Add or change a repeating meeting for field service.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> The saved arrangement.
	 */
	public static function save_field_service_meeting_arrangement( array $input ): array {
		self::require_device_management( self::FIELD_SERVICE_WRITE_SCOPE, Capabilities::MANAGE_FIELD_SERVICE );
		return Access::with_provisioning_lock(
			static function () use ( $input ): array {
				// A change of weekday or of the monthly pattern removes the
				// meeting's coming stored dates for good, so recheck the phone
				// under the lock (as retiring does).
				self::require_device_still_connected();
				return Field_Service_Meetings::save_arrangement( $input );
			}
		);
	}

	/**
	 * Retire a repeating meeting for field service.
	 *
	 * @param string              $id    Arrangement id.
	 * @param array<string,mixed> $input Request body with rowVersion.
	 * @return array{success:true}
	 */
	public static function retire_field_service_meeting_arrangement( string $id, array $input ): array {
		self::require_device_management( self::FIELD_SERVICE_WRITE_SCOPE, Capabilities::MANAGE_FIELD_SERVICE );
		return Access::with_provisioning_lock(
			static function () use ( $id, $input ): array {
				// Retiring removes the meeting and its stored dates for good, so
				// recheck the phone under the lock (as delete_public_talk does).
				self::require_device_still_connected();
				Field_Service_Meetings::retire_arrangement( $id, $input );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * Change or cancel one date, or add a one-off meeting for field service.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> The saved meeting.
	 */
	public static function save_field_service_meeting_date( array $input ): array {
		self::require_device_management( self::FIELD_SERVICE_WRITE_SCOPE, Capabilities::MANAGE_FIELD_SERVICE );
		return Field_Service_Meetings::save_date( $input );
	}

	/**
	 * Remove a stored date: the repeating meeting comes back, a one-off goes.
	 *
	 * @param string              $id    Dated row id (overrideId).
	 * @param array<string,mixed> $input Request body with rowVersion.
	 * @return array{success:true}
	 */
	public static function remove_field_service_meeting_date( string $id, array $input ): array {
		self::require_device_management( self::FIELD_SERVICE_WRITE_SCOPE, Capabilities::MANAGE_FIELD_SERVICE );
		return Access::with_provisioning_lock(
			static function () use ( $id, $input ): array {
				// A removed change or one-off cannot be brought back: recheck the
				// phone under the lock.
				self::require_device_still_connected();
				Field_Service_Meetings::remove_date( $id, $input );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * Shepherding calls for the managing bundle. The route needs only
	 * schedule:read (no new scope), so this allows an administrator phone
	 * alone; Shepherding_Calls rechecks clm_manage_shepherding, read fresh.
	 *
	 * @param mixed $from    First date; 365 days ago when empty.
	 * @param mixed $to      Last date; 180 days on when empty.
	 * @param mixed $undated '1' to include the calls with no date (Date TBD),
	 *                       which apps from before 0.1.232 cannot read.
	 * @return array<string,mixed>
	 */
	public static function shepherding_calls( mixed $from = null, mixed $to = null, mixed $undated = null ): array {
		$device = self::require_shepherding_device();
		if ( self::device_can_delete_shepherding( $device ) ) {
			return Shepherding_Calls::bundle( $from, $to, $undated );
		}
		return self::as_shepherding_elder( static fn(): array => Shepherding_Calls::bundle( $from, $to, $undated ) );
	}

	/**
	 * When each publisher was last visited (since 0.1.323): the same phones
	 * and checks as shepherding_calls(). An elder's answer leaves out himself,
	 * his family and every call that visits any of them.
	 *
	 * @return array<string,mixed>
	 */
	public static function shepherding_overview(): array {
		$device = self::require_shepherding_device();
		if ( self::device_can_delete_shepherding( $device ) ) {
			return Shepherding_Calls::overview();
		}
		return self::as_shepherding_elder( static fn(): array => Shepherding_Calls::overview() );
	}

	/**
	 * Skip a publisher who is due, or undo that (since 0.1.323): the same
	 * phones and checks as shepherding_overview(), and only for a publisher
	 * that answer lists.
	 *
	 * @param string              $participant_id Publisher id.
	 * @param array<string,mixed> $input          Request body.
	 * @return array<string,mixed> The overview after it.
	 */
	public static function skip_shepherding_visit( string $participant_id, array $input ): array {
		$device = self::require_shepherding_device();
		if ( self::device_can_delete_shepherding( $device ) ) {
			return Shepherding_Calls::set_skip( $participant_id, $input );
		}
		return self::as_shepherding_elder( static fn(): array => Shepherding_Calls::set_skip( $participant_id, $input ) );
	}

	/**
	 * Add or change a shepherding call.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> The saved call.
	 */
	public static function save_shepherding_call( array $input ): array {
		$device = self::require_shepherding_device();
		if ( self::device_can_delete_shepherding( $device ) ) {
			return Shepherding_Calls::save( $input );
		}
		return self::as_shepherding_elder( static fn(): array => Shepherding_Calls::save( $input ) );
	}

	/**
	 * Run a Shepherding read or save for an elder who is not the Coordinator.
	 *
	 * Under the access lock the phone must still be connected and its
	 * publisher still a current active elder. The elder never sees, adds or
	 * changes a call that visits him or his Emergency family.
	 *
	 * @template T
	 * @param callable(): T $operation The read or save.
	 * @return T
	 * @throws Domain_Error When the phone is no longer an active elder's (403 shepherding_forbidden).
	 */
	private static function as_shepherding_elder( callable $operation ): mixed {
		return self::as_connected_device(
			static function () use ( $operation ): mixed {
				$current        = self::require_device();
				$participant_id = self::device_elder_participant_id( $current );
				if ( null === $participant_id ) {
					throw new Domain_Error( 'Only elders can manage shepherding calls.', 403, 'shepherding_forbidden' );
				}
				return Shepherding_Calls::as_mobile_device( (string) $current['id'], $participant_id, $operation );
			}
		);
	}

	/**
	 * Delete a shepherding call (Coordinator only).
	 *
	 * @param string              $id    Call id.
	 * @param array<string,mixed> $input Request body with rowVersion.
	 * @return array{success:true}
	 */
	public static function delete_shepherding_call( string $id, array $input ): array {
		if ( ! self::device_can_delete_shepherding( self::require_device() ) ) {
			throw new Domain_Error( 'Only the Coordinator can delete shepherding calls.', 403, 'shepherding_forbidden' );
		}
		return Access::with_provisioning_lock(
			static function () use ( $id, $input ): array {
				// A delete can't be undone, so recheck the phone under the lock.
				self::require_device_still_connected();
				Shepherding_Calls::delete( $id, $input );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * Whether a connected device is a Coordinator device permitted to delete shepherding calls.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_can_delete_shepherding( array $device ): bool {
		return self::device_can_manage( $device, 'schedule:read', Capabilities::MANAGE_SHEPHERDING );
	}

	/**
	 * Whether a connected device may open Shepherding and add/edit calls (Coordinator or active elder).
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_can_manage_shepherding( array $device ): bool {
		return self::device_can_delete_shepherding( $device ) || self::device_is_active_elder( $device );
	}

	/**
	 * Require a connected phone belonging to the Coordinator or an active elder.
	 *
	 * @return array<string,mixed> The authenticated device row.
	 * @throws Domain_Error When this phone may not (403 shepherding_forbidden).
	 */
	private static function require_shepherding_device(): array {
		$device = self::require_device();
		if ( ! self::device_can_manage_shepherding( $device ) ) {
			throw new Domain_Error( 'Only elders can manage shepherding calls.', 403, 'shepherding_forbidden' );
		}
		return $device;
	}

	/**
	 * Service Overseer group visits for the managing bundle. The route needs
	 * only schedule:read (no new scope); Group_Visits rechecks exact
	 * Coordinator or Service Overseer access on every call.
	 *
	 * @param mixed $from First date; 365 days ago when empty.
	 * @param mixed $to   Last date; 550 days on when empty.
	 * @return array<string,mixed>
	 */
	public static function group_visits( mixed $from = null, mixed $to = null ): array {
		self::require_group_visits_device();
		return Group_Visits::bundle( $from, $to );
	}

	/**
	 * Add or change a Service Overseer group visit.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> The saved visit.
	 */
	public static function save_group_visit( array $input ): array {
		self::require_group_visits_device();
		return Group_Visits::save( $input );
	}

	/**
	 * Preview or save a future rotation of Service Overseer group visits.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed>
	 */
	public static function generate_group_visits( array $input ): array {
		self::require_group_visits_device();
		return Group_Visits::generate( $input );
	}

	/**
	 * Delete a Service Overseer group visit.
	 *
	 * @param string              $id    Visit id.
	 * @param array<string,mixed> $input Request body with rowVersion.
	 * @return array{success:true}
	 */
	public static function delete_group_visit( string $id, array $input ): array {
		self::require_group_visits_device();
		return Access::with_provisioning_lock(
			static function () use ( $id, $input ): array {
				self::require_device_still_connected();
				Group_Visits::delete( $id, $input );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * Printable notice-board PDF of Service Overseer group visits.
	 *
	 * @param mixed $from First date (Y-m-d), today when absent.
	 * @param mixed $to   Last date (Y-m-d), 550 days ahead when absent.
	 * @throws Domain_Error When this phone may not export group visits or exceeds the PDF rate limit.
	 */
	public static function group_visits_schedule_pdf( mixed $from = null, mixed $to = null ): \WP_REST_Response {
		$device = self::require_device();
		if ( ! self::device_can_manage_group_visits( $device ) ) {
			throw new Domain_Error( 'Only the Coordinator or Service Overseer can manage group visits.', 403, 'group_visits_forbidden' );
		}
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device['id'] ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$export = Group_Visits_Export::build( $from, $to );
		Security::require_audit(
			'mobile.group_visits.schedule_pdf',
			'service_overseer_group_visit',
			hash( 'sha256', $export['from'] . '|' . $export['to'] ),
			null,
			'success',
			array(
				'record_count' => $export['count'],
				'byte_size'    => strlen( $export['bytes'] ),
			)
		);
		return self::pdf_attachment( $export );
	}

	/**
	 * Whether an administrator phone may manage Service Overseer group visits.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_can_manage_group_visits( array $device ): bool {
		return 'admin' === (string) ( $device['mode'] ?? '' )
			&& in_array( 'schedule:read', self::scopes( (string) ( $device['scopes'] ?? '' ) ), true )
			&& Group_Visits::can_manage_current_user();
	}

	/**
	 * Require an administrator phone whose account may manage group visits.
	 *
	 * @throws Domain_Error When this phone may not (403 group_visits_forbidden).
	 */
	private static function require_group_visits_device(): void {
		if ( ! self::device_can_manage_group_visits( self::require_device() ) ) {
			throw new Domain_Error( 'Only the Coordinator or Service Overseer can manage group visits.', 403, 'group_visits_forbidden' );
		}
	}

	/**
	 * Congregation special events and weeks (since plugin 0.1.234), Coordinator-only.
	 *
	 * `cancellingTypes` (since schema 1.0.85) are the types whose events cancel both
	 * meetings unless the event says otherwise: what a form offers for a new event,
	 * and how an app knows that this server takes the choice at all.
	 *
	 * @return array{today:string,events:list<array<string,mixed>>,cancellingTypes:list<string>,weekendProgramme:true}
	 */
	public static function special_events(): array {
		self::require_special_events_device();
		$today = Input::today();
		return array(
			'today'            => $today,
			'events'           => Events::list_for_mobile( $today ),
			'cancellingTypes'  => Events::cancelling_types(),
			// A circuit visit has its weekend programme (since plugin 0.1.325): an
			// app offers those fields only to a server that takes them.
			'weekendProgramme' => true,
		);
	}

	/**
	 * Add a congregation special event from a Coordinator device.
	 *
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> Created event.
	 */
	public static function create_special_event( array $input ): array {
		self::require_special_events_device();
		return Events::create( $input );
	}

	/**
	 * Update a congregation special event from a Coordinator device.
	 *
	 * @param string              $id    Event id.
	 * @param array<string,mixed> $input Request body.
	 * @return array<string,mixed> Updated event.
	 */
	public static function update_special_event( string $id, array $input ): array {
		self::require_special_events_device();
		return Events::update( $id, $input );
	}

	/**
	 * Delete a congregation special event from a Coordinator device.
	 *
	 * @param string $id Event id.
	 * @return array{success:true}
	 */
	public static function delete_special_event( string $id ): array {
		self::require_special_events_device();
		return Access::with_provisioning_lock(
			static function () use ( $id ): array {
				self::require_device_still_connected();
				Events::delete_for_mobile( $id );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * Whether a connected phone belongs to a Coordinator who can manage special events.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 */
	private static function device_can_manage_special_events( array $device ): bool {
		return self::device_can_manage( $device, 'schedule:read', Capabilities::MANAGE_SHEPHERDING )
			&& true === Access::permission( Capabilities::MANAGE_MEETING_PROGRAM );
	}

	/**
	 * Require an administrator phone whose account is Coordinator.
	 *
	 * @throws Domain_Error When this phone may not (403 special_events_forbidden).
	 */
	private static function require_special_events_device(): void {
		if ( ! self::device_can_manage_special_events( self::require_device() ) ) {
			throw new Domain_Error( 'Only the Coordinator can manage special events.', 403, 'special_events_forbidden' );
		}
	}

	/**
	 * The hall cleaning and gardening plan, as every connected device sees it.
	 *
	 * Everyone gets the plan and their own group, so the Overview can say when
	 * their group cleans. `canEdit` tells the app whether to offer changes.
	 *
	 * @param mixed $from  Any date in the first week; this week when empty.
	 * @param mixed $weeks Number of weeks; 26 when empty.
	 * @return array<string,mixed>
	 */
	public static function hall_duties( mixed $from = null, mixed $weeks = null ): array {
		global $wpdb;
		$device    = self::require_device();
		$own_group = null;
		if ( ! empty( $device['participant_id'] ) ) {
			// A publisher past the last day (inclusive, site time) has no group here
			// any more, even while the Active tick is still on.
			Db::clear_error();
			$group = $wpdb->get_var(
				$wpdb->prepare( 'SELECT group_id FROM %i WHERE id = %s AND active = 1 AND (leave_date IS NULL OR leave_date >= %s)', Tables::name( 'participants' ), (string) $device['participant_id'], Input::today() )
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'The linked mobile participant could not be read safely.' );
			}
			$own_group = null === $group || (int) $group < 1 ? null : (int) $group;
		}
		return array(
			'canEdit'    => self::device_can_edit_hall_duties( $device ),
			'ownGroupId' => $own_group,
		) + Hall_Duties::plan( $from, $weeks );
	}

	/**
	 * Save some weeks of the hall cleaning plan from a phone or the web app.
	 *
	 * @param array<string,mixed> $input Exactly `weeks`.
	 * @return array<string,mixed> The plan from this week, as hall_duties() returns it.
	 * @throws Domain_Error When this device may not change the plan.
	 */
	public static function save_hall_duties( array $input ): array {
		if ( ! self::device_can_edit_hall_duties( self::require_device() ) ) {
			throw new Domain_Error( 'Only the Coordinator and cleaning coordinators can plan hall cleaning.', 403, 'forbidden' );
		}
		Hall_Duties::save( $input );
		return self::hall_duties();
	}

	/**
	 * The rotation helper from a phone or the web app: fill a run of
	 * unplanned weeks with a repeating pattern of groups and congregations.
	 *
	 * @param array<string,mixed> $input Exactly `from`, `weeks`, `duties` and `pattern`; see Hall_Duties::fill().
	 * @return array<string,mixed> The plan from the run's first week, as hall_duties() returns it, plus `filled`.
	 * @throws Domain_Error When this device may not change the plan.
	 */
	public static function fill_hall_duties( array $input ): array {
		if ( ! self::device_can_edit_hall_duties( self::require_device() ) ) {
			throw new Domain_Error( 'Only the Coordinator and cleaning coordinators can plan hall cleaning.', 403, 'forbidden' );
		}
		$filled = Hall_Duties::fill( $input );
		return array( 'filled' => $filled ) + self::hall_duties( $input['from'] ?? null );
	}

	/**
	 * The hall rota as a PDF (congregation names only), for the Coordinator's
	 * and cleaning coordinators' phones to share with the other congregations.
	 *
	 * @param mixed $from  Any date in the first week; this week when empty.
	 * @param mixed $weeks Number of weeks, 1 to 60; 26 when empty.
	 * @throws Domain_Error When this device may not plan hall cleaning, or has prepared several PDFs already.
	 */
	public static function hall_rota_pdf( mixed $from = null, mixed $weeks = null ): \WP_REST_Response {
		self::$binary_response       = null;
		self::$binary_response_owner = null;
		$device                      = self::require_device();
		if ( ! self::device_can_edit_hall_duties( $device ) ) {
			throw new Domain_Error( 'Only the Coordinator and cleaning coordinators can plan hall cleaning.', 403, 'forbidden' );
		}
		// The same small per-device allowance as the other PDFs.
		if ( ! is_string( self::reserve_rolling_budget( self::report_pdf_request_key( (string) $device['id'] ), self::REPORT_PDF_LIMIT ) ) ) {
			throw new Domain_Error( 'This phone has prepared several PDFs already. Wait a few minutes before preparing another.', 429, 'rate_limited' );
		}
		$export = Hall_Rota_Export::build( $from, $weeks );
		Security::require_audit(
			'mobile.hall_duties.rota_pdf',
			'hall_duties',
			'rota',
			null,
			'success',
			array(
				'weeks'     => $export['count'],
				'byte_size' => strlen( $export['bytes'] ),
			)
		);
		return self::pdf_attachment( $export );
	}

	/**
	 * The hall rota for whoever holds its view-only link. Unsigned: the key
	 * in the body is the only credential, and the answer names congregations
	 * and dates only. Never cached or indexed.
	 *
	 * @param array<string,mixed> $input Exactly `key`.
	 */
	public static function hall_rota_view( array $input ): \WP_REST_Response {
		$response = new \WP_REST_Response( Hall_Rota_Link::view( $input ), 200 );
		$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		return $response;
	}

	/**
	 * The Coordinator's phone (support roster) or a cleaning coordinator's device.
	 *
	 * A device bound to a publisher goes by that publisher. An administrator
	 * phone without one (a Group Overseer's territory-only phone never has
	 * one) goes by its account's publisher link, as WordPress does.
	 *
	 * @param array<string,mixed> $device Signed device row.
	 */
	private static function device_can_edit_hall_duties( array $device ): bool {
		if ( self::device_can_manage( $device, self::SUPPORT_SWAP_SCOPE, Capabilities::MANAGE_SUPPORT_ROSTER ) ) {
			return true;
		}
		$participant_id = (string) ( $device['participant_id'] ?? '' );
		if ( '' !== $participant_id ) {
			return Hall_Duties::participant_is_coordinator( $participant_id );
		}
		$user_id = (int) ( $device['wp_user_id'] ?? 0 );
		return 'admin' === (string) ( $device['mode'] ?? '' )
			&& $user_id > 0
			&& Hall_Duties::linked_participant_is_coordinator( $user_id );
	}

	/**
	 * Build one privacy-minimized, occurrence-based assignment overview.
	 *
	 * The overview contains no participant/device identifiers or names. Android
	 * can use it for local reminder scheduling without receiving another person's
	 * directory data or any server-generated notification copy. The signed API
	 * remains no-store; any future encrypted client cache needs a separate review.
	 *
	 * @param string                    $from          Inclusive response start.
	 * @param string                    $to            Inclusive response end.
	 * @param array<string,string>      $terminology   Public meeting labels.
	 * @param list<array<string,mixed>> $meeting      Own non-derived meeting duties.
	 * @param list<array<string,mixed>> $support      Own support duties.
	 * @param list<array<string,mixed>> $service      Own/group service duties.
	 * @param list<array<string,mixed>> $public_talks Own public-talk duties.
	 * @param list<array<string,mixed>> $away_talks   Away public talks at other congregations.
	 * @return array<string,mixed>
	 */
	private static function self_assignment_overview(
		string $from,
		string $to,
		array $terminology,
		array $meeting,
		array $support,
		array $service,
		array $public_talks,
		array $away_talks = array()
	): array {
		$now        = current_datetime();
		$today      = $now->format( 'Y-m-d' );
		$week_start = $now->modify( sprintf( '-%d days', (int) $now->format( 'N' ) - 1 ) )->format( 'Y-m-d' );
		$week_end   = ( new \DateTimeImmutable( $week_start, $now->getTimezone() ) )->modify( '+6 days' )->format( 'Y-m-d' );
		$timezone   = $now->getTimezone()->getName();
		$items      = array();

		foreach ( $meeting as $assignment ) {
			$midweek_context = (string) ( $terminology['midweekMeetingLabel'] ?? 'Midweek meeting' );
			$classroom       = (string) ( $assignment['classroom'] ?? 'main' );
			if ( 'main' !== $classroom ) {
				$midweek_context .= ' · ' . Schedule::classroom_label( $classroom );
			}
			$item = self::assignment_overview_item(
				'meeting:' . (string) $assignment['assignmentId'],
				'meeting_part',
				(string) $assignment['meetingDate'],
				(string) $assignment['title'],
				(string) $assignment['role'],
				(string) $assignment['roleLabel'],
				true === $assignment['cancelled'] ? 'cancelled' : 'active',
				$midweek_context,
				$today,
				$week_start,
				$week_end,
				array(
					'rescheduled'  => true === ( $assignment['rescheduled'] ?? false ),
					'circuitVisit' => true === ( $assignment['circuitVisit'] ?? false ),
					'previousDate' => true === ( $assignment['rescheduled'] ?? false )
						&& (string) $assignment['nominalMeetingDate'] !== (string) $assignment['meetingDate']
							? (string) $assignment['nominalMeetingDate']
							: null,
				)
			);
			// Outside the item's revision, which stands for the assignment itself.
			if ( isset( $assignment['studyPoint'] ) ) {
				$item['studyPoint'] = $assignment['studyPoint'];
			}
			$items[] = $item;
		}

		foreach ( $support as $assignment ) {
			$scope       = (string) ( $assignment['meetingScope'] ?? 'both' );
			$occurrences = array();
			if ( in_array( $scope, array( 'midweek', 'both' ), true ) ) {
				$occurrences['midweek'] = array(
					'date'  => (string) $assignment['meetingDate'],
					'label' => (string) ( $terminology['midweekMeetingLabel'] ?? 'Midweek meeting' ),
				);
			}
			if ( in_array( $scope, array( 'weekend', 'both' ), true ) ) {
				$occurrences['weekend'] = array(
					'date'  => (string) $assignment['weekendDate'],
					'label' => (string) ( $terminology['weekendMeetingLabel'] ?? 'Weekend meeting' ),
				);
			}
			foreach ( $occurrences as $occurrence => $details ) {
				if ( ! self::date_in_range( $details['date'], $from, $to ) ) {
					continue;
				}
				$is_midweek  = 'midweek' === $occurrence;
				$rescheduled = $is_midweek && true === ( $assignment['rescheduled'] ?? false );
				$cancelled   = $assignment[ $occurrence . 'Cancelled' ] ?? $assignment['cancelled'];
				// He does this duty at the week's other meeting, which is held.
				if ( true === $cancelled && true !== $assignment['cancelled'] ) {
					continue;
				}
				$items[] = self::assignment_overview_item(
					'support:' . (string) $assignment['assignmentId'] . ':' . $occurrence,
					'support',
					$details['date'],
					(string) $assignment['roleLabel'],
					(string) $assignment['role'],
					(string) $assignment['roleLabel'],
					true === $cancelled ? 'cancelled' : 'active',
					$details['label'],
					$today,
					$week_start,
					$week_end,
					array(
						'rescheduled'  => $rescheduled,
						'circuitVisit' => $is_midweek && true === ( $assignment['circuitVisit'] ?? false ),
						'previousDate' => $rescheduled
							&& (string) $assignment['nominalMeetingDate'] !== (string) $assignment['meetingDate']
								? (string) $assignment['nominalMeetingDate']
								: null,
					)
				);
			}
		}

		foreach ( $service as $assignment ) {
			$status  = true === ( $assignment['needsReview'] ?? false ) ? 'needs_review' : 'active';
			$items[] = self::assignment_overview_item(
				'service:' . (string) $assignment['id'],
				'service',
				(string) $assignment['date'],
				(string) $assignment['kindLabel'],
				(string) $assignment['kind'],
				(string) $assignment['kindLabel'],
				$status,
				(string) $assignment['groupLabel'],
				$today,
				$week_start,
				$week_end
			);
		}

		foreach ( $public_talks as $assignment ) {
			$title = trim( (string) $assignment['title'] );
			if ( '' === $title ) {
				$title = (string) ( $terminology['publicTalkLabel'] ?? 'Public talk' );
			}
			$items[] = self::assignment_overview_item(
				'talk:' . (string) $assignment['talkId'] . ':' . (string) $assignment['role'],
				'public_talk',
				(string) $assignment['date'],
				$title,
				(string) $assignment['role'],
				(string) $assignment['roleLabel'],
				'cancelled' === (string) $assignment['status'] ? 'cancelled' : 'active',
				(string) ( $terminology['weekendMeetingLabel'] ?? 'Weekend meeting' ),
				$today,
				$week_start,
				$week_end
			);
		}

		foreach ( $away_talks as $away ) {
			$raw_title   = trim( (string) ( $away['title'] ?? '' ) );
			$talk_number = $away['talkNumber'] ?? null;
			if ( is_int( $talk_number ) && '' !== $raw_title ) {
				$title = sprintf( 'No. %d · %s', $talk_number, $raw_title );
			} elseif ( is_int( $talk_number ) ) {
				$title = sprintf( 'Talk No. %d', $talk_number );
			} elseif ( '' !== $raw_title ) {
				$title = $raw_title;
			} else {
				$title = 'Away public talk';
			}
			$destination = trim( (string) ( $away['destination'] ?? '' ) );
			$role_label  = '' !== $destination ? 'Away speaker · ' . $destination : 'Away speaker';
			$items[]     = self::assignment_overview_item(
				'away-talk:' . (string) $away['id'],
				'public_talk',
				(string) $away['date'],
				$title,
				'away_speaker',
				$role_label,
				'active',
				null,
				$today,
				$week_start,
				$week_end
			);
		}
		if ( count( $items ) > self::ASSIGNMENT_OVERVIEW_LIMIT ) {
			throw new \RuntimeException( 'The participant assignment overview is too large.' );
		}

		usort(
			$items,
			static fn( array $left, array $right ): int => array(
				$left['occurrenceDate'],
				$left['type'],
				$left['title'],
				$left['id'],
			) <=> array(
				$right['occurrenceDate'],
				$right['type'],
				$right['title'],
				$right['id'],
			)
		);
		$counts = array(
			'today'       => 0,
			'restOfWeek'  => 0,
			'thisWeek'    => 0,
			'upcoming'    => 0,
			'past'        => 0,
			'cancelled'   => 0,
			'needsReview' => 0,
			'total'       => count( $items ),
		);
		foreach ( $items as $item ) {
			if ( 'cancelled' === $item['status'] ) {
				++$counts['cancelled'];
				continue;
			}
			if ( 'needs_review' === $item['status'] ) {
				++$counts['needsReview'];
				continue;
			}
			$bucket = (string) $item['bucket'];
			if ( 'today' === $bucket ) {
				++$counts['today'];
				++$counts['thisWeek'];
			} elseif ( 'thisWeek' === $bucket ) {
				++$counts['restOfWeek'];
				++$counts['thisWeek'];
			} else {
				++$counts[ $bucket ];
			}
		}
		$revision_source = array_map(
			static fn( array $item ): array => array(
				'id'       => $item['id'],
				'revision' => $item['revision'],
			),
			$items
		);
		$revision        = hash(
			'sha256',
			wp_json_encode(
				array(
					'contractVersion' => 1,
					'from'            => $from,
					'to'              => $to,
					'timezone'        => $timezone,
					'items'           => $revision_source,
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
			)
		);
		return array(
			'contractVersion' => 1,
			'generatedAt'     => $now->format( DATE_RFC3339 ),
			'timezone'        => $timezone,
			'from'            => $from,
			'to'              => $to,
			'today'           => $today,
			'weekStart'       => $week_start,
			'weekEnd'         => $week_end,
			'revision'        => $revision,
			'counts'          => $counts,
			'items'           => $items,
		);
	}

	/**
	 * Shape one own-assignment occurrence and derive its stable content revision.
	 *
	 * @param array<string,mixed> $occurrence_context Reschedule/event display state.
	 * @return array<string,mixed>
	 */
	private static function assignment_overview_item(
		string $id,
		string $type,
		string $occurrence_date,
		string $title,
		string $role,
		string $role_label,
		string $status,
		?string $meeting_label,
		string $today,
		string $week_start,
		string $week_end,
		array $occurrence_context = array()
	): array {
		$bucket = match ( true ) {
			$occurrence_date === $today => 'today',
			$occurrence_date > $today && $occurrence_date <= $week_end => 'thisWeek',
			$occurrence_date > $week_end => 'upcoming',
			default => 'past',
		};
		$item             = array(
			'id'             => $id,
			'occurrenceDate' => $occurrence_date,
			'type'           => $type,
			'title'          => $title,
			'role'           => $role,
			'roleLabel'      => $role_label,
			'status'         => $status,
			'contextLabel'   => $meeting_label,
			'rescheduled'    => true === ( $occurrence_context['rescheduled'] ?? false ),
			'circuitVisit'   => true === ( $occurrence_context['circuitVisit'] ?? false ),
			'previousDate'   => is_string( $occurrence_context['previousDate'] ?? null )
				? $occurrence_context['previousDate']
				: null,
			'bucket'         => $bucket,
		);
		$item['revision'] = hash(
			'sha256',
			wp_json_encode(
				$item,
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
			)
		);
		return $item;
	}

	/**
	 * Return an extra-minimized candidate list for one admin swap.
	 *
	 * @param string      $part_id                     Meeting-part identifier.
	 * @param string      $role                        Assignment role.
	 * @param bool        $include_same_week_conflicts Include otherwise eligible candidates who require reviewed override state.
	 * @param string|null $classroom                   Classroom identifier; an older app sends none and means the main hall.
	 * @return list<array<string,mixed>>
	 */
	public static function candidates( string $part_id, string $role, bool $include_same_week_conflicts = false, ?string $classroom = null ): array {
		return array_map(
			static fn( array $row ): array => array(
				'id'                            => (string) $row['id'],
				'displayName'                   => trim( (string) $row['firstName'] . ' ' . (string) $row['lastName'] ),
				'workedPreviousWeek'            => (bool) $row['workedPreviousWeek'],
				'sameWeekConflict'              => (bool) ( $row['sameWeekConflict'] ?? false ),
				'sameWeekConflictToken'         => empty( $row['sameWeekConflictToken'] ) ? null : (string) $row['sameWeekConflictToken'],
				// The six months before this meeting (since plugin 0.1.316); a null count: nobody has the other half yet.
				'lastAssignedForPartType'       => $row['lastAssignedForPartType'],
				'lastPairedWithCounterpartDate' => $row['lastPairedWithCounterpartDate'],
				'counterpartPairCount'          => $row['counterpartPairCount'],
				'counterpartName'               => $row['counterpartName'],
			),
			Schedule::eligible_candidates( $part_id, $role, $include_same_week_conflicts, $classroom ?? 'main' )
		);
	}

	/**
	 * Apply one last-minute assignment change with an explicit stale-write guard.
	 *
	 * @param array<string,mixed>      $input   Slot and expected-state fields.
	 * @param array<string,mixed>|null $receipt Receives the week checkpoint that undoes this change.
	 * @return array<string,mixed>|null
	 */
	public static function swap( array $input, ?array &$receipt = null ): ?array {
		Input::assert_exact_keys( $input, array( 'meetingPartId', 'role', 'classroom', 'participantId', 'expectedAssignmentId', 'expectedParticipantId', 'allowSameWeekConflict', 'sameWeekConflictToken' ), 'swap' );
		if ( ! array_key_exists( 'expectedAssignmentId', $input ) || ! array_key_exists( 'expectedParticipantId', $input ) ) {
			throw new Domain_Error( 'Expected assignment state is required.', 409, 'expected_state_required' );
		}
		$participant = $input['participantId'] ?? null;
		$result      = null === $participant || '' === $participant
			? Schedule::revisioned_clear_mobile_assignment_slot( $input, $receipt )
			: Schedule::revisioned_set_assignment_slot( $input, $receipt );
		if ( null === $result ) {
			return null;
		}
		$assignment = array(
			'id'            => (string) $result['id'],
			'meetingPartId' => (string) $result['meetingPartId'],
			'participantId' => (string) $result['participantId'],
			'role'          => (string) $result['role'],
			'classroom'     => (string) ( $result['classroom'] ?? 'main' ),
			'displayName'   => trim( (string) ( $result['participant']['firstName'] ?? '' ) . ' ' . (string) ( $result['participant']['lastName'] ?? '' ) ),
		);
		// The name waits to be published, as in GET /schedule.
		if ( ! empty( $result['draft'] ) ) {
			$assignment['draft'] = true;
		}
		return $assignment;
	}

	/**
	 * Return a minimized eligible replacement list for one service slot.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function service_candidates( string $kind, mixed $date_input ): array {
		$kind = Input::enum(
			$kind,
			array( Service_Schedule::CART_GROUP, Service_Schedule::WEEKDAY_GROUP_LEAD, Service_Schedule::FIRST_WEEK_AFTERNOON_LEAD ),
			'kind'
		);
		$date = Input::date( $date_input, 'date' );
		if ( null === $date ) {
			throw new Domain_Error( 'A service assignment date is required.' );
		}
		if ( Service_Schedule::CART_GROUP === $kind ) {
			$calendar = new \DateTimeImmutable( $date, new \DateTimeZone( 'UTC' ) );
			$month    = Service_Schedule::month( (int) $calendar->format( 'n' ), (int) $calendar->format( 'Y' ) );
			return array_map(
				static fn( array $group ): array => array(
					'id'                 => (string) $group['id'],
					'displayName'        => (string) $group['label'],
					'groupId'            => (int) $group['id'],
					'workedPreviousWeek' => false,
				),
				$month['groups']
			);
		}
		return array_map(
			static fn( array $candidate ): array => array(
				'id'                 => (string) $candidate['id'],
				'displayName'        => (string) $candidate['name'],
				'groupId'            => (int) $candidate['groupId'],
				'workedPreviousWeek' => false,
			),
			Service_Schedule::eligible_candidates_for_date( $kind, $date )
		);
	}

	/**
	 * Apply one version-guarded service-schedule replacement or clear.
	 *
	 * @param array<string,mixed> $input Exact slot and optimistic-version fields.
	 * @return array<string,mixed>
	 */
	public static function swap_service( array $input ): array {
		Input::assert_exact_keys( $input, array( 'kind', 'date', 'groupId', 'participantId', 'expectedVersion', 'expectedToken', 'clear' ), 'service schedule swap' );
		return Service_Schedule::put( $input );
	}

	/**
	 * Return the saved assignment versions for one meeting week.
	 *
	 * @param string $week_id Meeting-week identifier from the route.
	 * @return array<string,mixed>
	 */
	public static function week_revisions( string $week_id ): array {
		self::require_device_management( 'schedule:swap', Capabilities::MANAGE_MEETING_PROGRAM );
		return Schedule::week_revisions( $week_id );
	}

	/**
	 * Restore one meeting week to a saved version from a signed admin device.
	 *
	 * @param string              $week_id     Meeting-week identifier from the route.
	 * @param string              $revision_id Saved version identifier from the route.
	 * @param array<string,mixed> $input       Expected current week state token.
	 * @return array<string,mixed>
	 */
	public static function restore_week_revision( string $week_id, string $revision_id, array $input ): array {
		self::require_device_management( 'schedule:swap', Capabilities::MANAGE_MEETING_PROGRAM );
		Input::assert_exact_keys( $input, array( 'expectedToken' ), 'week revision restore request' );
		return Schedule::restore_mobile_week_revision( $week_id, $revision_id, $input );
	}

	/**
	 * Return the saved versions of one service-schedule month.
	 *
	 * @param mixed $month Calendar month query value.
	 * @param mixed $year  Calendar year query value.
	 * @return array<string,mixed>
	 */
	public static function service_revisions( mixed $month, mixed $year ): array {
		self::require_device_management( 'service-schedule:swap', Capabilities::MANAGE_SERVICE_SCHEDULE );
		return Service_Schedule::month_revisions(
			Input::integer( $month, 1, 12, 'month' ),
			Input::integer( $year, 2000, 2200, 'year' )
		);
	}

	/**
	 * Restore one service-schedule month to a saved version from a signed admin device.
	 *
	 * @param string              $revision_id Saved version identifier from the route.
	 * @param array<string,mixed> $input       Expected current month state token.
	 * @return array<string,mixed>
	 */
	public static function restore_service_revision( string $revision_id, array $input ): array {
		self::require_device_management( 'service-schedule:swap', Capabilities::MANAGE_SERVICE_SCHEDULE );
		return Service_Schedule::restore_mobile_month_revision( $revision_id, $input );
	}

	/**
	 * Return the saved versions of one support-roster month.
	 *
	 * @param mixed $month Calendar month query value.
	 * @param mixed $year  Calendar year query value.
	 * @return array<string,mixed>
	 */
	public static function support_revisions( mixed $month, mixed $year ): array {
		self::require_device_management( self::SUPPORT_SWAP_SCOPE, Capabilities::MANAGE_SUPPORT_ROSTER );
		return Support_Roster::month_revisions(
			Input::integer( $month, 1, 12, 'month' ),
			Input::integer( $year, 2000, 2200, 'year' )
		);
	}

	/**
	 * Restore one support-roster month to a saved version from a signed admin device.
	 *
	 * @param string              $revision_id Saved version identifier from the route.
	 * @param array<string,mixed> $input       Expected current month state token.
	 * @return array<string,mixed>
	 */
	public static function restore_support_revision( string $revision_id, array $input ): array {
		self::require_device_management( self::SUPPORT_SWAP_SCOPE, Capabilities::MANAGE_SUPPORT_ROSTER );
		Input::assert_exact_keys( $input, array( 'expectedToken' ), 'support revision restore request' );
		return Support_Roster::restore_mobile_month_revision( $revision_id, $input );
	}

	/**
	 * Return eligible replacements for one live public-talk duty.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function public_talk_candidates( string $talk_id, string $role ): array {
		$talk_id = Input::id( $talk_id, 'talkId' );
		$role    = Input::enum( $role, array_keys( self::PUBLIC_TALK_ROLE_FIELDS ), 'role' );
		$talk    = Public_Talks::get( $talk_id );
		if ( 'cancelled' === (string) $talk['status'] ) {
			throw new Domain_Error( 'A cancelled public talk cannot be changed from the app.', 409, 'talk_cancelled' );
		}
		self::assert_public_talk_has_role( $talk, $role );
		// A local speaker may step in for a visiting one, so speaker choices are offered for both.
		$sets = Public_Talks::assignment_candidates( (string) $talk['date'], $talk_id );
		$key  = match ( $role ) {
			'speaker' => 'localSpeakers',
			'chairman' => 'sundayChairmen',
			'watchtower_reader' => 'watchtowerReaders',
			default => 'weekendPrayers',
		};
		return array_map(
			array( self::class, 'public_talk_candidate_projection' ),
			self::filter_public_talk_candidates( $talk, $role, $sets[ $key ] )
		);
	}

	/** The field with whoever has each role of a talk or a livestream. */
	private const PUBLIC_TALK_ROLE_FIELDS = array(
		'speaker'           => 'speakerParticipantId',
		'chairman'          => 'chairmanParticipantId',
		'watchtower_reader' => 'watchtowerReaderParticipantId',
		'opening_prayer'    => 'openingPrayerParticipantId',
		'closing_prayer'    => 'closingPrayerParticipantId',
	);

	/**
	 * Refuse a speaker, chairman or reader for a livestream, which an app older
	 * than livestreams asks for, and a prayer for a talk.
	 *
	 * @param array<string,mixed> $talk Public_Talks::get().
	 * @param string              $role Role asked for.
	 * @throws Domain_Error When this weekend has no such role.
	 */
	private static function assert_public_talk_has_role( array $talk, string $role ): void {
		$prayer = in_array( $role, array( 'opening_prayer', 'closing_prayer' ), true );
		if ( Public_Talks::is_livestream( $talk ) && ! $prayer ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plugin-owned text; the exception is serialized as JSON.
			throw new Domain_Error( Public_Talks::LIVESTREAM_HAS_PRAYERS_ONLY, 409, 'talk_assignment_conflict' );
		}
		if ( $prayer && ! Public_Talks::is_livestream( $talk ) ) {
			throw new Domain_Error( 'That weekend has a public talk again, and no branch programme. Refresh and try again.', 409, 'talk_assignment_conflict' );
		}
	}

	/**
	 * Remove people already holding another duty on the same public talk.
	 *
	 * The domain candidate query excludes the current talk from its date-wide
	 * reservation scan so the current holder remains selectable. Mobile must
	 * therefore remove only the other role holders before showing choices.
	 *
	 * @param array<string,mixed>       $talk       Current public-talk projection.
	 * @param string                    $role       Requested compatibility role.
	 * @param list<array<string,mixed>> $candidates Domain candidate projections.
	 * @return list<array<string,mixed>>
	 */
	private static function filter_public_talk_candidates( array $talk, string $role, array $candidates ): array {
		$current_field = self::PUBLIC_TALK_ROLE_FIELDS[ $role ] ?? null;
		$excluded      = array();
		foreach ( self::PUBLIC_TALK_ROLE_FIELDS as $field ) {
			if ( $field === $current_field || empty( $talk[ $field ] ) ) {
				continue;
			}
			$excluded[ (string) $talk[ $field ] ] = true;
		}
		return array_values(
			array_filter(
				$candidates,
				static fn( array $candidate ): bool => ! isset( $excluded[ (string) $candidate['id'] ] )
			)
		);
	}

	/**
	 * Project only fields needed to choose a public-talk replacement.
	 *
	 * @param array<string,mixed> $candidate Domain candidate projection.
	 * @return array{id:string,displayName:string,workedPreviousWeek:bool,onSupportRoster:bool,conductsWatchtower:bool,alsoConductsWatchtower:bool,lastAssignedDate?:?string,lastAssignedForRole?:?string,recentCount?:int,weekendDutyNextWeek?:bool}
	 */
	private static function public_talk_candidate_projection( array $candidate ): array {
		return array(
			'id'                     => (string) $candidate['id'],
			'displayName'            => (string) $candidate['name'],
			'workedPreviousWeek'     => false,
			// He may take the duty; the phone notes that the support roster needs changing.
			'onSupportRoster'        => true === ( $candidate['onSupportRoster'] ?? false ),
			// He conducts the Watchtower study that day, so he is refused as
			// chairman or reader until another conductor is chosen (since plugin 0.1.325).
			'conductsWatchtower'     => true === ( $candidate['conductsWatchtower'] ?? false ),
			// He may give the local public talk as well; the phone only says so.
			'alsoConductsWatchtower' => true === ( $candidate['alsoConductsWatchtower'] ?? false ),
			// His weekend duties before and after that date, as Public_Talks::assignment_candidates() has them.
		) + array_intersect_key( $candidate, array_flip( array( 'lastAssignedDate', 'lastAssignedForRole', 'recentCount', 'weekendDutyNextWeek' ) ) );
	}

	/**
	 * Who may conduct the Watchtower study on one weekend, and who does now.
	 *
	 * @param mixed $date The weekend meeting's date.
	 * @return array{date:string,conductor:array<string,mixed>,regularName:?string,candidates:list<array{id:string,displayName:string,regular:bool,duty:?string,givesPublicTalk:bool,onSupportRoster:bool}>}
	 */
	public static function watchtower_conductor_candidates( mixed $date ): array {
		$choices               = Watchtower_Conductors::candidates( (string) Input::date( $date, 'date' ) );
		$choices['candidates'] = array_map(
			static fn( array $candidate ): array => array(
				'id'              => $candidate['id'],
				'displayName'     => $candidate['name'],
				'regular'         => $candidate['regular'],
				'duty'            => $candidate['duty'],
				// He may do both; the phone only says so.
				'givesPublicTalk' => $candidate['givesPublicTalk'],
				'onSupportRoster' => $candidate['onSupportRoster'],
			),
			$choices['candidates']
		);
		return $choices;
	}

	/**
	 * Choose who conducts on one weekend from an administrator phone.
	 *
	 * @param array<string,mixed> $input Exactly date, participantId (null for the regular conductor) and expectedVersion.
	 * @return array<string,mixed> The weekend's conductor now, as `weekends` of GET /schedule shows it.
	 */
	public static function choose_watchtower_conductor( array $input ): array {
		self::assert_all_keys( $input, array( 'date', 'participantId', 'expectedVersion' ), 'Watchtower conductor' );
		$date    = (string) Input::date( $input['date'], 'date' );
		$chosen  = $input['participantId'];
		$chosen  = null === $chosen || '' === $chosen ? null : Input::id( $chosen, 'participantId' );
		$version = Input::text( $input['expectedVersion'], 64, 'expectedVersion', true );
		return Access::with_provisioning_lock(
			static function () use ( $date, $chosen, $version ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );
				return Watchtower_Conductors::choose( $date, $chosen, $version );
			}
		);
	}

	/**
	 * Every field an administrator phone sends when it changes a talk's
	 * details. hospitalityGroupIds is sent since app 0.37.0; hospitalityHostId
	 * is optional so older apps leave the current host unchanged.
	 */
	public const PUBLIC_TALK_DETAIL_KEYS = array( 'talkNumber', 'title', 'songNumber', 'speaker', 'hasMedia', 'speakerStays', 'hospitalityGroupIds', 'hospitalityHostId', 'expectedVersion' );

	/** What a phone sends for a livestream from the branch office besides its title, and the date or version (since plugin 0.1.337). */
	public const PUBLIC_TALK_LIVESTREAM_KEYS = array( 'kind', 'openingPrayerParticipantId', 'closingPrayerParticipantId' );

	/**
	 * Change a public talk's details from an administrator phone: its number,
	 * title and song (any of which may still be unknown), a visiting speaker's
	 * name and congregation, whether the speaker brings media or stays for
	 * hospitality, and which groups may offer hospitality. Visiting speakers
	 * are entered by hand; nothing is emailed.
	 *
	 * @param string              $talk_id Talk identifier.
	 * @param array<string,mixed> $input   Exact detail and version fields.
	 * @return array<string,mixed> The talk as an administrator phone shows it.
	 */
	public static function update_public_talk_details( string $talk_id, array $input ): array {
		return Access::with_provisioning_lock(
			static function () use ( $talk_id, $input ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );
				return self::update_public_talk_details_locked( $talk_id, $input );
			}
		);
	}

	/**
	 * Apply a public-talk detail change after fresh access has been established.
	 *
	 * @param string              $talk_id Talk identifier.
	 * @param array<string,mixed> $input   Exact detail and version fields.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the talk is cancelled or a field is invalid.
	 */
	private static function update_public_talk_details_locked( string $talk_id, array $input ): array {
		$talk_id = Input::id( $talk_id, 'talkId' );
		$updated = Public_Talks::update( $talk_id, self::public_talk_detail_update( Public_Talks::get( $talk_id ), $input ) );
		return self::managed_public_talk( (string) $updated['id'], (string) $updated['date'] );
	}

	/**
	 * Translate an administrator phone's detail change into a talk update.
	 *
	 * @param array<string,mixed> $current The talk as it is now.
	 * @param array<string,mixed> $input   Exact detail and version fields.
	 * @return array<string,mixed> Input for Public_Talks::update().
	 * @throws Domain_Error When the talk is cancelled or a field is invalid.
	 */
	private static function public_talk_detail_update( array $current, array $input ): array {
		if ( array_key_exists( 'kind', $input ) ) {
			return self::livestream_input( $input, 'expectedVersion', $current );
		}
		$has_host = array_key_exists( 'hospitalityHostId', $input );
		// An app older than 0.37.0 leaves the hospitality groups and host as they are.
		$input += array(
			'hospitalityGroupIds' => null,
			'hospitalityHostId'   => null,
		);
		self::assert_all_keys( $input, self::PUBLIC_TALK_DETAIL_KEYS, 'public talk details' );
		if ( 'cancelled' === (string) ( $current['status'] ?? '' ) ) {
			throw new Domain_Error( 'A cancelled public talk cannot be changed from the app.', 409, 'talk_cancelled' );
		}
		if ( Public_Talks::is_livestream( $current ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plugin-owned text; the exception is serialized as JSON.
			throw new Domain_Error( Public_Talks::LIVESTREAM_HAS_PRAYERS_ONLY, 409, 'talk_assignment_conflict' );
		}
		$update = array(
			'talkNumber'      => $input['talkNumber'],
			'title'           => $input['title'],
			'songNumber'      => $input['songNumber'],
			'hasMedia'        => $input['hasMedia'],
			'hospitality'     => $input['speakerStays'],
			'expectedVersion' => $input['expectedVersion'],
		);
		if ( null !== $input['hospitalityGroupIds'] ) {
			$update['hospitalityGroupIds'] = $input['hospitalityGroupIds'];
		}
		if ( $has_host ) {
			$update['hospitalityHostId'] = null === $input['hospitalityHostId'] || '' === $input['hospitalityHostId']
				? null
				: Input::id( $input['hospitalityHostId'], 'hospitalityHostId' );
		}
		// A visiting speaker replaces a local one; the link to the local participant is dropped.
		return array_merge( $update, self::visiting_speaker_fields( $input['speaker'] ) ?? array() );
	}

	/**
	 * A livestream from the branch office as an administrator phone adds or
	 * changes it, or makes of a talk (since plugin 0.1.337): exactly kind, title,
	 * the two brothers who pray, and the date of a new one or the version of one
	 * that is changed. A phone makes no talk of a livestream: it deletes the
	 * livestream and adds the talk.
	 *
	 * @param array<string,mixed>      $input   Request fields.
	 * @param string                   $of      date or expectedVersion.
	 * @param array<string,mixed>|null $current The talk as it is now, or null for a new one.
	 * @return array<string,mixed> Input for Public_Talks::create() or update().
	 * @throws Domain_Error When the talk is cancelled or a field is invalid.
	 */
	private static function livestream_input( array $input, string $of, ?array $current = null ): array {
		Input::enum( $input['kind'], array( Public_Talks::LIVESTREAM ), 'kind' );
		self::assert_all_keys( $input, array( ...self::PUBLIC_TALK_LIVESTREAM_KEYS, 'title', $of ), 'livestream' );
		if ( 'cancelled' === (string) ( $current['status'] ?? '' ) ) {
			throw new Domain_Error( 'A cancelled public talk cannot be changed from the app.', 409, 'talk_cancelled' );
		}
		foreach ( array( 'openingPrayerParticipantId', 'closingPrayerParticipantId' ) as $field ) {
			$input[ $field ] = null === $input[ $field ] || '' === $input[ $field ] ? null : Input::id( $input[ $field ], $field );
		}
		return $input;
	}

	/**
	 * A visiting speaker entered by hand, as talk fields, or null for none.
	 *
	 * @param mixed $speaker Null, or exactly `{name, congregation}`.
	 * @return array{isLocal:false,speakerName:string,speakerCongregation:string}|null
	 * @throws Domain_Error When the speaker is malformed or has no name.
	 */
	private static function visiting_speaker_fields( mixed $speaker ): ?array {
		if ( null === $speaker ) {
			return null;
		}
		if ( ! is_array( $speaker ) || array_is_list( $speaker ) ) {
			throw new Domain_Error( 'speaker is invalid.', 400, 'invalid_speaker' );
		}
		self::assert_all_keys( $speaker, array( 'name', 'congregation' ), 'visiting speaker' );
		$name = $speaker['name'];
		if ( is_string( $name ) && str_ends_with( rtrim( $name ), self::OLDER_APP_DRAFT_SUFFIX ) ) {
			// An older app fills in the name it was shown, with the mark of drafts_for_older_apps() on it.
			$name = substr( rtrim( $name ), 0, -strlen( self::OLDER_APP_DRAFT_SUFFIX ) );
		}
		$name = Input::text( $name, 120, 'speaker name' );
		if ( '' === $name ) {
			throw new Domain_Error( "Enter the visiting speaker's name.", 400, 'speaker_name_required' );
		}
		return array(
			'isLocal'             => false,
			'speakerName'         => $name,
			'speakerCongregation' => Input::text( $speaker['congregation'], 120, 'speaker congregation' ),
		);
	}

	/** The keys an administrator phone sends to add a public talk (hospitalityGroupIds since app 0.37.0, hospitalityHostId optional). */
	public const PUBLIC_TALK_CREATE_KEYS = array( 'date', 'talkNumber', 'title', 'songNumber', 'speakerParticipantId', 'speaker', 'hasMedia', 'speakerStays', 'chairmanParticipantId', 'watchtowerReaderParticipantId', 'hospitalityGroupIds', 'hospitalityHostId' );

	/** Keys app 0.18.2 does not send: the chairman and reader, chosen since app 0.19.0. */
	private const PUBLIC_TALK_CREATE_OPTIONAL_KEYS = array( 'chairmanParticipantId', 'watchtowerReaderParticipantId' );

	/**
	 * Add a public talk from an administrator phone that manages public talks.
	 *
	 * A local speaker is chosen afterwards in the schedule, as for any talk;
	 * a visiting speaker is entered by hand. One talk per date: a date that
	 * already has a talk (not cancelled) is refused, so two phones adding the
	 * same Sunday cannot both succeed.
	 *
	 * @param array<string,mixed> $input Exactly PUBLIC_TALK_CREATE_KEYS.
	 * @return array<string,mixed> The new talk, as the phone's schedule shows it.
	 */
	public static function create_public_talk( array $input ): array {
		return Access::with_provisioning_lock(
			static function () use ( $input ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );
				$create = self::public_talk_create_input( $input );
				self::assert_public_talk_date_free( (string) $create['date'] );
				$talk = Public_Talks::create( $create );
				return self::managed_public_talk( (string) $talk['id'], (string) $talk['date'] );
			}
		);
	}

	/** The field an administrator phone sends to delete a public talk. */
	public const PUBLIC_TALK_DELETE_KEYS = array( 'expectedVersion' );

	/**
	 * Delete a public talk from an administrator phone that manages public
	 * talks, as WordPress's Delete does: its invitations, reminder history,
	 * hospitality offer and private media go with it. The phone sends the
	 * version it showed, so a talk changed since then is not deleted unseen.
	 *
	 * @param string              $talk_id Talk identifier.
	 * @param array<string,mixed> $input   Exactly PUBLIC_TALK_DELETE_KEYS.
	 * @return array{success:true}
	 */
	public static function delete_public_talk( string $talk_id, array $input ): array {
		return Access::with_provisioning_lock(
			static function () use ( $talk_id, $input ): array {
				// A delete can't be undone, so recheck the phone under the lock.
				self::require_device_still_connected();
				Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );
				Public_Talks::delete( Input::id( $talk_id, 'talkId' ), self::public_talk_delete_version( $input ) );
				return array( 'success' => true );
			}
		);
	}

	/**
	 * The talk version a phone showed when it asked to delete the talk.
	 *
	 * @param array<string,mixed> $input Exactly PUBLIC_TALK_DELETE_KEYS.
	 * @throws Domain_Error When the field is missing, unknown or not a version.
	 */
	private static function public_talk_delete_version( array $input ): int {
		self::assert_all_keys( $input, self::PUBLIC_TALK_DELETE_KEYS, 'public talk deletion' );
		return Input::integer( $input['expectedVersion'], 1, 4294967295, 'expectedVersion' );
	}

	/**
	 * Translate an administrator phone's new talk into Public_Talks::create() input.
	 *
	 * @param array<string,mixed> $input Exactly PUBLIC_TALK_CREATE_KEYS.
	 * @return array<string,mixed>
	 * @throws Domain_Error When a field is invalid or the date has passed.
	 */
	private static function public_talk_create_input( array $input ): array {
		if ( array_key_exists( 'kind', $input ) ) {
			$livestream = self::livestream_input( $input, 'date' );
			return array(
				'date'   => self::new_public_talk_date( $livestream['date'] ),
				'status' => 'planned',
			) + $livestream;
		}
		$input += array_fill_keys( self::PUBLIC_TALK_CREATE_OPTIONAL_KEYS, null ) + array(
			'hospitalityGroupIds' => null,
			'hospitalityHostId'   => null,
		);
		self::assert_all_keys( $input, self::PUBLIC_TALK_CREATE_KEYS, 'public talk' );
		$date   = self::new_public_talk_date( $input['date'] );
		$create = array(
			'date'        => $date,
			'talkNumber'  => $input['talkNumber'],
			'title'       => $input['title'],
			'songNumber'  => $input['songNumber'],
			'hasMedia'    => $input['hasMedia'],
			'hospitality' => $input['speakerStays'],
			'status'      => 'planned',
		);
		// The Sunday chairman and Watchtower reader are optional; Public_Talks checks them.
		foreach ( self::PUBLIC_TALK_CREATE_OPTIONAL_KEYS as $role_key ) {
			if ( null !== $input[ $role_key ] && '' !== $input[ $role_key ] ) {
				$create[ $role_key ] = Input::id( $input[ $role_key ], $role_key );
			}
		}
		$visiting = self::visiting_speaker_fields( $input['speaker'] );
		// A talk has either a visiting speaker entered by hand or a local one
		// chosen from the eligible brothers (Public_Talks rechecks eligibility).
		if ( null !== $visiting ) {
			if ( null !== $input['speakerParticipantId'] ) {
				throw new Domain_Error( 'Choose a local speaker or enter a visiting one, not both.', 400, 'invalid_speaker' );
			}
			// Which groups may offer hospitality; Public_Talks checks they are active.
			if ( null !== $input['hospitalityGroupIds'] ) {
				$create['hospitalityGroupIds'] = $input['hospitalityGroupIds'];
			}
			if ( null !== $input['hospitalityHostId'] && '' !== $input['hospitalityHostId'] ) {
				$create['hospitalityHostId'] = Input::id( $input['hospitalityHostId'], 'hospitalityHostId' );
			}
			return array_merge( $create, $visiting );
		}
		if ( null === $input['speakerParticipantId'] || '' === $input['speakerParticipantId'] ) {
			throw new Domain_Error( 'Choose the local speaker, or enter a visiting speaker.', 400, 'local_speaker_required' );
		}
		return $create + array(
			'isLocal'              => true,
			'speakerParticipantId' => Input::id( $input['speakerParticipantId'], 'speakerParticipantId' ),
		);
	}

	/**
	 * The date of a talk or livestream that a phone adds: today or later.
	 *
	 * @param mixed $value Request value.
	 * @throws Domain_Error When the date is invalid or has passed.
	 */
	private static function new_public_talk_date( mixed $value ): string {
		$date = (string) Input::date( $value, 'date' );
		if ( $date < current_datetime()->format( 'Y-m-d' ) ) {
			throw new Domain_Error( 'Choose today or a later date.', 400, 'talk_date_past' );
		}
		return $date;
	}

	/**
	 * Who may give, chair and read at a new talk on one date.
	 *
	 * The same rules as WordPress's talk dialog: the phone's groups, available
	 * that day, without another public-talk duty that date. A brother on that
	 * Sunday's support roster is included and marked. `candidates` holds the
	 * speakers, the only list app 0.18.2 reads.
	 *
	 * @param mixed $date    The talk's date.
	 * @param mixed $talk_id A talk of that date that a livestream takes the place of, so that its own parts keep nobody out; null for a new one.
	 * @return array{candidates:list<array<string,mixed>>,chairmen:list<array<string,mixed>>,readers:list<array<string,mixed>>,prayers:list<array<string,mixed>>,hospitalityHosts:list<array<string,mixed>>}
	 */
	public static function public_talk_people_for_date( mixed $date, mixed $talk_id = null ): array {
		$date       = (string) Input::date( $date, 'date' );
		$candidates = Public_Talks::assignment_candidates( $date, null === $talk_id ? null : Input::id( $talk_id, 'talkId' ) );
		$project    = static fn( array $choices ): array => array_map( array( self::class, 'public_talk_candidate_projection' ), $choices );
		return array(
			'candidates'       => $project( $candidates['localSpeakers'] ),
			'chairmen'         => $project( $candidates['sundayChairmen'] ),
			'readers'          => $project( $candidates['watchtowerReaders'] ),
			// Since plugin 0.1.337: who may pray at a livestream.
			'prayers'          => $project( $candidates['weekendPrayers'] ),
			'hospitalityHosts' => $project( $candidates['hospitalityHosts'] ),
		);
	}

	/**
	 * Refuse a date that already has a public talk that is not cancelled.
	 *
	 * @param string $date Talk date.
	 * @throws Domain_Error When the date is taken.
	 * @throws \RuntimeException When talks cannot be read safely.
	 */
	private static function assert_public_talk_date_free( string $date ): void {
		global $wpdb;
		Db::clear_error();
		$taken = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM %i WHERE date = %s AND status <> 'cancelled' LIMIT 1", Tables::name( 'public_talks' ), $date )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Public talks could not be read safely.' );
		}
		if ( null !== $taken ) {
			throw new Domain_Error( 'This date already has a public talk. Edit that talk instead.', 409, 'talk_date_taken' );
		}
	}

	/**
	 * Require exactly these fields: none unknown and none missing.
	 *
	 * @param array<string,mixed> $value  Decoded request object.
	 * @param list<string>        $keys   Every field the object must have.
	 * @param string              $field  Name used in the error.
	 * @throws Domain_Error When a field is unknown or missing.
	 */
	private static function assert_all_keys( array $value, array $keys, string $field ): void {
		Input::assert_exact_keys( $value, $keys, $field );
		$missing = array_diff( $keys, array_keys( $value ) );
		if ( $missing ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain validation exceptions are serialized as JSON, not rendered as HTML.
			throw new Domain_Error( sprintf( '%s is missing a field: %s.', $field, (string) reset( $missing ) ) );
		}
	}

	/**
	 * One talk as an administrator phone that manages public talks shows it.
	 *
	 * @param string $talk_id Talk identifier.
	 * @param string $date    The talk's date.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When the saved talk cannot be read back.
	 */
	private static function managed_public_talk( string $talk_id, string $date ): array {
		foreach ( self::public_talk_schedule( $date, $date, true, null, false, true ) as $talk ) {
			if ( $talk_id === $talk['id'] ) {
				return $talk;
			}
		}
		throw new \RuntimeException( 'The saved public talk could not be read back.' );
	}

	/**
	 * Apply one version-guarded weekend speaker, chairman, reader or prayer change.
	 *
	 * @param array<string,mixed> $input Exact duty, participant, and optimistic-version fields.
	 * @return array<string,mixed>
	 */
	public static function swap_public_talk( string $talk_id, array $input ): array {
		return Access::with_provisioning_lock(
			static function () use ( $talk_id, $input ): array {
				Security::require_fresh_cap( Capabilities::MANAGE_PUBLIC_TALKS );
				return self::swap_public_talk_locked( $talk_id, $input );
			}
		);
	}

	/**
	 * Apply a public-talk swap after fresh access has been established.
	 *
	 * @param string              $talk_id Talk identifier.
	 * @param array<string,mixed> $input   Exact slot and version fields.
	 * @return array<string,mixed>
	 */
	private static function swap_public_talk_locked( string $talk_id, array $input ): array {
		Input::assert_exact_keys( $input, array( 'role', 'participantId', 'expectedVersion' ), 'public talk swap' );
		$role           = Input::enum( $input['role'] ?? '', array_keys( self::PUBLIC_TALK_ROLE_FIELDS ), 'role' );
		$participant    = $input['participantId'] ?? null;
		$participant_id = null === $participant || '' === $participant ? null : Input::id( $participant, 'participantId' );
		$talk_id        = Input::id( $talk_id, 'talkId' );
		$current        = Public_Talks::get( $talk_id );
		if ( 'cancelled' === (string) $current['status'] ) {
			throw new Domain_Error( 'A cancelled public talk cannot be changed from the app.', 409, 'talk_cancelled' );
		}
		self::assert_public_talk_has_role( $current, $role );
		if ( 'speaker' === $role && null === $participant_id ) {
			throw new Domain_Error( 'A local public-talk speaker cannot be cleared.', 409, 'speaker_required' );
		}
		$field  = self::PUBLIC_TALK_ROLE_FIELDS[ $role ];
		$change = array(
			$field            => $participant_id,
			'expectedVersion' => $input['expectedVersion'] ?? null,
		);
		if ( 'speaker' === $role && empty( $current['isLocal'] ) ) {
			// A local speaker steps in for a visiting one.
			$change['isLocal'] = true;
		}
		$talk                     = Public_Talks::update( $talk_id, $change );
		$persisted_participant_id = $talk[ $field ] ?? null;
		$name                     = match ( $role ) {
			'speaker' => $talk['speakerName'] ?? null,
			'chairman' => $talk['chairmanName'] ?? null,
			'watchtower_reader' => $talk['watchtowerReaderName'] ?? null,
			'opening_prayer' => $talk['openingPrayerName'] ?? null,
			default => $talk['closingPrayerName'] ?? null,
		};
		return array(
			'talkId'        => (string) $talk['id'],
			'role'          => $role,
			'participantId' => null === $persisted_participant_id ? null : (string) $persisted_participant_id,
			'displayName'   => null === $name ? null : (string) $name,
			'rowVersion'    => (int) $talk['rowVersion'],
		);
	}

	/**
	 * Build a WordPress REST permission callback for a signed device request.
	 *
	 * @param string|list<string> $scope One required scope or an allowed set.
	 */
	public static function permission( string|array $scope, bool $refresh = false ): callable {
		return static function ( \WP_REST_Request $request ) use ( $scope, $refresh ): bool|\WP_Error {
			// After the response is built, WordPress asks every handler of the
			// matched route again to fill the Allow header (rest_send_allow_header()).
			// Answer from the verification this request already had, so one
			// request is counted against the device's limit and nonce-checked
			// once, not two or three times.
			self::$verified_requests ??= new \WeakMap();
			if ( isset( self::$verified_requests[ $request ] ) ) {
				$verified = self::$verified_requests[ $request ];
				if ( $verified instanceof \WP_Error ) {
					return $verified;
				}
				return self::device_has_scope( $verified, $scope )
					? true
					: new \WP_Error( 'clm_mobile_scope_forbidden', __( 'This device is not allowed to perform that action.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
			}
			$result = self::verify_signed_request( $request, $scope, $refresh );
			if ( $result instanceof \WP_Error ) {
				self::$verified_requests[ $request ] = $result;
			} elseif ( true === $result && is_array( self::$device ) ) {
				self::$verified_requests[ $request ] = self::$device;
			}
			return $result;
		};
	}

	/**
	 * Whether a verified device holds one required scope or one of an allowed set.
	 *
	 * @param array<string,mixed> $device Verified device row.
	 * @param string|list<string> $scope  Required scope or allowed set.
	 */
	private static function device_has_scope( array $device, string|array $scope ): bool {
		$granted = self::scopes( (string) ( $device['scopes'] ?? '' ) );
		foreach ( is_array( $scope ) ? $scope : array( $scope ) as $required ) {
			if ( is_string( $required ) && in_array( $required, $granted, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Verify one signed device request against the throttles, then authenticate it.
	 *
	 * @param \WP_REST_Request    $request The REST request.
	 * @param string|list<string> $scope   One required scope or an allowed set.
	 * @param bool                $refresh Whether the bearer is a refresh credential.
	 */
	private static function verify_signed_request( \WP_REST_Request $request, string|array $scope, bool $refresh ): bool|\WP_Error {
		$key                            = self::failure_key( 'auth' );
		$reservation                    = self::reserve_failure_budget( $key, self::AUTH_FAILURE_LIMIT );
		$release_reservation_on_failure = false;
		if ( null === $reservation ) {
			self::audit_failure( 'mobile.auth.throttled', 'mobile_request', $key, 429, 'rate_limited', $request );
			return new \WP_Error( 'clm_rate_limited', __( 'Too many mobile authentication attempts. Wait before trying again.', 'clm-overseer-suite' ), array( 'status' => 429 ) );
		}
		try {
			self::authenticate( $request, $scope, $refresh, $release_reservation_on_failure );
			if ( is_string( $reservation ) ) {
				self::release_failure_reservation( $key, $reservation, self::AUTH_FAILURE_LIMIT );
			}
			return true;
		} catch ( Domain_Error $error ) {
			if ( $release_reservation_on_failure && is_string( $reservation ) ) {
				self::release_failure_reservation( $key, $reservation, self::AUTH_FAILURE_LIMIT );
			}
			if ( false === $reservation && ! $release_reservation_on_failure ) {
				self::audit_failure( 'mobile.auth.throttled', 'mobile_request', $key, 429, 'rate_limited', $request );
				return new \WP_Error( 'clm_rate_limited', __( 'Too many mobile authentication attempts. Wait before trying again.', 'clm-overseer-suite' ), array( 'status' => 429 ) );
			}
			self::audit_failure( 'mobile.auth.failed', 'mobile_request', $key, $error->status(), $error->error_code(), $request );
			return new \WP_Error( 'clm_' . $error->error_code(), $error->getMessage(), array( 'status' => $error->status() ) );
		} catch ( \Throwable $error ) {
			// The check itself failed, for example because the database did not
			// answer. That says nothing about the phone, and the apps erase
			// their login on a 401 mobile_auth_failed to a renewal, so this is
			// a 503 of its own. The request is refused all the same.
			if ( $release_reservation_on_failure && is_string( $reservation ) ) {
				self::release_failure_reservation( $key, $reservation, self::AUTH_FAILURE_LIMIT );
			}
			if ( false === $reservation && ! $release_reservation_on_failure ) {
				self::audit_failure( 'mobile.auth.throttled', 'mobile_request', $key, 429, 'rate_limited', $request );
				return new \WP_Error( 'clm_rate_limited', __( 'Too many mobile authentication attempts. Wait before trying again.', 'clm-overseer-suite' ), array( 'status' => 429 ) );
			}
			do_action( 'clm_overseer_internal_error', 'mobile_auth_unavailable', Internal_Error_Log::source( $error ) );
			return new \WP_Error( 'clm_mobile_auth_unavailable', __( 'The website could not check this device right now. Wait a moment, then try again.', 'clm-overseer-suite' ), array( 'status' => 503 ) );
		}
	}

	/** Require HTTPS for the unauthenticated pairing exchange. */
	public static function public_permission( \WP_REST_Request $request ): bool|\WP_Error {
		unset( $request );
		if ( Security_Hardening::request_is_https() || Security_Hardening::insecure_local_development_allowed() ) {
			return true;
		}
		return new \WP_Error( 'clm_https_required', __( 'Mobile pairing is available only over HTTPS.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
	}

	/**
	 * Canonical byte string signed by Android Keystore.
	 *
	 * @param string              $method    HTTP method.
	 * @param string              $route     WordPress REST route.
	 * @param array<string,mixed> $query     Parsed query parameters.
	 * @param string              $body      Exact request-body bytes.
	 * @param string              $timestamp Request Unix timestamp.
	 * @param string              $nonce     One-use client nonce.
	 * @param string              $token     Presented bearer credential.
	 * @return string Canonical bytes to sign.
	 */
	public static function canonical_request( string $method, string $route, array $query, string $body, string $timestamp, string $nonce, string $token ): string {
		$query = self::canonical_value( $query );
		return implode(
			"\n",
			array(
				'CLM-MOBILE-V1',
				strtoupper( $method ),
				$route,
				// Query parameters form a string-keyed object, so the top-level
				// container is always serialized as a JSON object. Casting is
				// required because PHP cannot otherwise distinguish an empty array
				// from an empty object, and a signed client encodes an empty query
				// as {} rather than [].
				wp_json_encode( (object) $query, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
				hash( 'sha256', $body ),
				$timestamp,
				$nonce,
				hash( 'sha256', $token ),
			)
		);
	}

	/** Delete expired replay markers and old mobile credentials in bounded batches. */
	public static function purge_expired(): void {
		global $wpdb;
		$now    = Input::now();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		self::run_all_cleanup_tasks(
			array(
				static function () use ( $wpdb, $now ): void {
					Db::clear_error();
					Db::assert_write(
						$wpdb->query(
							$wpdb->prepare(
								'DELETE FROM %i WHERE expires_at < %s ORDER BY expires_at,nonce_hash LIMIT 5000',
								Tables::name( 'mobile_request_nonces' ),
								$now
							)
						),
						'Expired mobile replay markers could not be removed.'
					);
				},
				static function () use ( $wpdb, $now ): void {
					Db::clear_error();
					Db::assert_write(
						$wpdb->query(
							$wpdb->prepare(
								'DELETE FROM %i WHERE expires_at < %s ORDER BY expires_at,token_hash LIMIT 5000',
								Tables::name( 'mobile_refresh_tokens' ),
								$now
							)
						),
						'Expired mobile refresh history could not be removed.'
					);
				},
				static function () use ( $wpdb, $now ): void {
					Db::clear_error();
					Db::assert_write(
						$wpdb->query(
							$wpdb->prepare(
								'DELETE FROM %i WHERE expires_at < %s AND created_at < %s ORDER BY expires_at,id LIMIT 1000',
								Tables::name( 'mobile_pairing_grants' ),
								$now,
								gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS )
							)
						),
						'Expired mobile pairing grants could not be removed.'
					);
				},
				static function () use ( $wpdb, $cutoff ): void {
					Db::clear_error();
					Db::assert_write(
						$wpdb->query(
							$wpdb->prepare(
								'DELETE FROM %i WHERE revoked_at IS NOT NULL AND updated_at < %s ORDER BY revoked_at,updated_at,id LIMIT 500',
								Tables::name( 'mobile_devices' ),
								$cutoff
							)
						),
						'Revoked mobile devices could not be removed.'
					);
				},
				static function () use ( $wpdb, $now, $cutoff ): void {
					Db::clear_error();
					Db::assert_write(
						$wpdb->query(
							$wpdb->prepare(
								'DELETE FROM %i WHERE revoked_at IS NULL AND refresh_expires_at < %s AND updated_at < %s ORDER BY refresh_expires_at,updated_at,id LIMIT 500',
								Tables::name( 'mobile_devices' ),
								$now,
								$cutoff
							)
						),
						'Expired mobile devices could not be removed.'
					);
				},
			)
		);
	}

	/**
	 * Attempt every independent cleanup and rethrow the first observed failure.
	 *
	 * @param list<callable():void> $tasks Bounded cleanup callbacks.
	 */
	private static function run_all_cleanup_tasks( array $tasks ): void {
		$first_error = null;
		foreach ( $tasks as $task ) {
			try {
				$task();
			} catch ( \Throwable $error ) {
				$first_error ??= $error;
			}
		}
		if ( $first_error instanceof \Throwable ) {
			throw $first_error;
		}
	}

	/**
	 * Authenticate token, signature, target state, timestamp, and one-use nonce.
	 *
	 * @param string|list<string> $scope                          One required scope or an allowed set.
	 * @param bool                $release_reservation_on_failure Set after a known current
	 *                                                            credential proves possession
	 *                                                            and nonce freshness.
	 */
	private static function authenticate( \WP_REST_Request $request, string|array $scope, bool $refresh, bool &$release_reservation_on_failure ): void {
		global $wpdb;
		self::$device                   = null;
		self::$refresh_recovery_hash    = null;
		$release_reservation_on_failure = false;
		if ( ! Security_Hardening::request_is_https() && ! Security_Hardening::insecure_local_development_allowed() ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		$authorization = trim( (string) $request->get_header( 'authorization' ) );
		if ( 1 !== preg_match( '/^Bearer ([A-Za-z0-9_-]{43})$/', $authorization, $match ) ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		$token     = $match[1];
		$device_id = Input::id( $request->get_header( 'x-clm-device-id' ), 'device ID' );
		$timestamp = trim( (string) $request->get_header( 'x-clm-timestamp' ) );
		$nonce     = trim( (string) $request->get_header( 'x-clm-nonce' ) );
		$signature = trim( (string) $request->get_header( 'x-clm-signature' ) );
		if ( ! preg_match( '/^\d{10}$/', $timestamp ) || abs( time() - (int) $timestamp ) > self::REQUEST_SKEW || ! preg_match( '/^[A-Za-z0-9_-]{22,86}$/', $nonce ) || ! preg_match( '/^[A-Za-z0-9_-]{80,120}$/', $signature ) ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		$purpose    = $refresh ? 'mobile.refresh' : 'mobile.access';
		$token_hash = Crypto::token_hash( $token, $purpose );
		$sql        = $refresh
			? $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', Tables::name( 'mobile_devices' ), $device_id )
			: $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s AND access_token_hash = %s', Tables::name( 'mobile_devices' ), $device_id, $token_hash );
		Db::clear_error();
		$row = $wpdb->get_row(
			$sql, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both fixed query branches are prepared directly above.
			ARRAY_A
		);
		self::require_auth_read();
		$now         = Input::now();
		$token_state = 'current';
		$expires_at  = is_array( $row ) ? (string) $row[ $refresh ? 'refresh_expires_at' : 'access_expires_at' ] : '';
		if ( $refresh && is_array( $row ) && ! hash_equals( (string) $row['refresh_token_hash'], $token_hash ) ) {
			// The answer to the last renewal never reached the phone, so it
			// renews again with the token it still holds. Allowed only for the
			// token that renewal retired, and only while the login it issued
			// has never been used; any other reuse still revokes the device.
			// The device row alone decides this: the window can outlast the
			// token's retired-history row (RETIRED_REFRESH_RETENTION).
			if ( self::refresh_recovery_open( $row, $token_hash, $now ) ) {
				$token_state = 'recovery';
				$expires_at  = (string) $row['refresh_recovery_until'];
			} else {
				Db::clear_error();
				$retired_expiry = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT expires_at FROM %i WHERE token_hash = %s AND device_id = %s',
						Tables::name( 'mobile_refresh_tokens' ),
						$token_hash,
						$device_id
					)
				);
				self::require_auth_read();
				$token_state = is_string( $retired_expiry ) && '' !== $retired_expiry ? 'retired' : 'invalid';
				$expires_at  = is_string( $retired_expiry ) ? $retired_expiry : '';
			}
		}
		if ( ! is_array( $row ) || 'invalid' === $token_state ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		self::assert_stored_device_contract( $row );
		if ( 'web' === (string) $row['platform'] ) {
			self::assert_web_request_same_origin( $request, false, false );
		}
		try {
			$canonical = self::canonical_request( $request->get_method(), $request->get_route(), $request->get_query_params(), $request->get_body(), $timestamp, $nonce, $token );
		} catch ( \JsonException ) {
			// Text that is not UTF-8 cannot have been signed: a refusal, not a
			// server problem, and the same answer as for an unknown token.
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		$signature_bytes = self::base64url_decode( $signature );
		$key             = openssl_pkey_get_public( self::pem( (string) $row['public_key_der'] ) );
		if ( false === $key || 1 !== openssl_verify( $canonical, $signature_bytes, $key, OPENSSL_ALGO_SHA256 ) ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		// A verified current or retired device credential must never consume the
		// shared NAT failure allowance. Reads, writes and token refreshes have
		// separate rolling ceilings, each retained for every attempt of its class,
		// including replay and lifecycle denial.
		$release_reservation_on_failure = true;
		$request_class                  = self::authenticated_request_class( $request, $refresh );
		$request_limit                  = match ( $request_class ) {
			'read'    => self::AUTHENTICATED_READ_LIMIT,
			'refresh' => self::AUTHENTICATED_REFRESH_LIMIT,
			default   => self::AUTHENTICATED_WRITE_LIMIT,
		};
		$request_key         = self::authenticated_device_request_key( (string) $row['id'], $request_class );
		$request_reservation = self::reserve_rolling_budget( $request_key, $request_limit );
		if ( ! is_string( $request_reservation ) ) {
			throw new Domain_Error( 'Too many requests from this connected device. Wait before trying again.', 429, 'rate_limited' );
		}
		$device_failure_key = null;
		$device_reservation = null;
		if ( 'current' === $token_state || 'recovery' === $token_state ) {
			$device_failure_key = self::authenticated_device_failure_key( (string) $row['id'] );
			$device_reservation = self::reserve_failure_budget( $device_failure_key, self::AUTH_FAILURE_LIMIT );
			if ( ! is_string( $device_reservation ) ) {
				throw new Domain_Error( 'Too many failed requests from this connected device. Wait before trying again.', 429, 'rate_limited' );
			}
		}
		// A check that the database could not finish says nothing about the
		// phone, so it must not use up what the phone may do once it is well.
		$give_back  = static function () use ( $request_key, $request_reservation, $request_limit, $device_failure_key, $device_reservation ): void {
			self::release_failure_reservation( $request_key, $request_reservation, $request_limit );
			if ( is_string( $device_failure_key ) && is_string( $device_reservation ) ) {
				self::release_failure_reservation( $device_failure_key, $device_reservation, self::AUTH_FAILURE_LIMIT );
			}
		};
		$connection = Db::connection();
		try {
			Db::clear_error();
			$inserted = $wpdb->insert(
				Tables::name( 'mobile_request_nonces' ),
				array(
					'nonce_hash' => Crypto::token_hash( $device_id . "\0" . $nonce, 'mobile.nonce' ),
					'device_id'  => $device_id,
					// A future timestamp remains acceptable for REQUEST_SKEW after
					// receipt. Keep its nonce for that entire signature-validity
					// interval so cleanup can never reopen a replay window.
					'expires_at' => gmdate( 'Y-m-d H:i:s', max( time(), (int) $timestamp ) + self::REQUEST_SKEW ),
					'created_at' => $now,
				)
			);
		} catch ( \Throwable $error ) {
			$give_back();
			throw $error;
		}
		if ( false === $inserted ) {
			// Read the cause first: releasing the reservation runs queries too.
			// After a dropped connection wpdb sends the row again, and then the
			// one that is there already can be this request's own.
			$replayed = Db::last_error_is_duplicate() && ! Db::connection_was_replaced( $connection );
			if ( ! $replayed ) {
				$give_back();
				throw new \RuntimeException( 'The one-use request number could not be stored.' );
			}
			if ( is_string( $device_failure_key ) && is_string( $device_reservation ) ) {
				self::release_failure_reservation( $device_failure_key, $device_reservation, self::AUTH_FAILURE_LIMIT );
			}
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		if ( ! empty( $row['revoked_at'] ) || $expires_at < $now ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		$required_scopes = is_array( $scope ) ? array_values( $scope ) : array( $scope );
		$granted_scopes  = self::scopes( (string) $row['scopes'] );
		$matched_scope   = null;
		foreach ( $required_scopes as $required_scope ) {
			if ( is_string( $required_scope ) && in_array( $required_scope, $granted_scopes, true ) ) {
				$matched_scope = $required_scope;
				break;
			}
		}
		if ( null === $matched_scope ) {
			throw new Domain_Error( 'This device is not allowed to perform that action.', 403, 'mobile_scope_forbidden' );
		}
		if ( 'retired' === $token_state ) {
			self::revoke_refresh_reuse( $row, $now );
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		$previous_user_id     = get_current_user_id();
		$activity             = array( 'last_seen_at' => $now );
		$reported_app_version = $request->get_header( 'x-clm-app-version' );
		if (
			is_string( $reported_app_version )
			&& 1 === preg_match( self::APP_VERSION_HEADER_PATTERN, $reported_app_version )
			&& (string) ( $row['app_version'] ?? '' ) !== $reported_app_version
		) {
			$activity['app_version'] = $reported_app_version;
		}
		if ( 'current' === $token_state ) {
			// The phone holds the current login, so the previous refresh token
			// can never be needed again.
			$activity['previous_refresh_token_hash'] = null;
			$activity['refresh_recovery_until']      = null;
		}
		try {
			self::assert_device_target_active( $row, $matched_scope );
			// Only for the login that was read above. A renewal may have replaced
			// it since; the window in which a phone that lost the answer to that
			// renewal may ask again must then stay open.
			Db::assert_write(
				$wpdb->update(
					Tables::name( 'mobile_devices' ),
					$activity,
					array(
						'id'                 => $device_id,
						'refresh_token_hash' => (string) $row['refresh_token_hash'],
					)
				),
				'The mobile device activity timestamp could not be saved.'
			);
		} catch ( \Throwable $error ) {
			if ( 'admin' === (string) $row['mode'] ) {
				wp_set_current_user( $previous_user_id );
			}
			if ( ! $error instanceof Domain_Error ) {
				$give_back();
			}
			throw $error;
		}
		if ( isset( $activity['app_version'] ) ) {
			$row['app_version'] = $activity['app_version'];
		}
		if ( is_string( $device_failure_key ) && is_string( $device_reservation ) ) {
			self::release_failure_reservation( $device_failure_key, $device_reservation, self::AUTH_FAILURE_LIMIT );
		}
		self::$device                = $row;
		self::$refresh_recovery_hash = 'recovery' === $token_state ? $token_hash : null;
	}

	/**
	 * Whether a phone may renew with this previous refresh token.
	 *
	 * @param array<string,mixed> $row        Stored device row.
	 * @param string              $token_hash Hash of the presented refresh token.
	 * @param string              $now        Current UTC time.
	 */
	private static function refresh_recovery_open( array $row, string $token_hash, string $now ): bool {
		$previous = (string) ( $row['previous_refresh_token_hash'] ?? '' );
		$until    = (string) ( $row['refresh_recovery_until'] ?? '' );
		return '' !== $previous
			&& hash_equals( $previous, $token_hash )
			&& '' !== $until
			&& $until >= $now;
	}

	/**
	 * Revoke a device after a valid signature proves reuse of a rotated token.
	 *
	 * @param array<string,mixed> $row Stored device row.
	 */
	private static function revoke_refresh_reuse( array $row, string $now ): void {
		global $wpdb;
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'mobile_devices' ),
				array(
					'revoked_at' => $now,
					'updated_at' => $now,
				),
				array( 'id' => $row['id'] )
			),
			'The mobile device could not be revoked after refresh-token reuse.'
		);
		try {
			Audit::log( 'mobile.refresh.reuse', 'mobile_device', (string) $row['id'], null, 'failure', array( 'error_code' => 'refresh_token_reuse' ), empty( $row['wp_user_id'] ) ? null : (int) $row['wp_user_id'] );
		} catch ( \Throwable ) {
			// Revocation is authoritative even when the best-effort audit sink is down.
			return;
		}
	}

	/**
	 * Stop a login check whose last read failed.
	 *
	 * An empty result of a failed read looks like a login that was removed.
	 *
	 * @throws \RuntimeException When the last database read failed.
	 */
	private static function require_auth_read(): void {
		if ( Db::has_error() || Db::is_unavailable() ) {
			throw new \RuntimeException( 'The mobile login could not be read safely.' );
		}
	}

	/**
	 * Revalidate a participant or WordPress administrator binding, and refuse
	 * only on what the database really says.
	 *
	 * An administrator's check runs many reads, in WordPress itself too, and a
	 * failed one reads as an account without rights. So a refusal counts only
	 * when no read failed, and when a second look without anything remembered
	 * from before says the same. Errors of other plugins' own queries, which
	 * their hooks can add to the check, do not count.
	 *
	 * @param array<string,mixed> $row Stored device row.
	 * @throws Domain_Error      When the person or account may no longer use the device.
	 * @throws \RuntimeException When that could not be read.
	 */
	private static function assert_device_target_active( array $row, string $scope ): void {
		global $wpdb;
		$looks  = 'participant' === $row['mode'] ? 1 : 2;
		$tables = array( $wpdb->prefix . 'clm_' );
		foreach ( array( 'users', 'usermeta', 'options' ) as $table ) {
			$tables[] = (string) ( $wpdb->$table ?? '' );
		}
		$errors_before = Db::error_count( $tables );
		for ( $look = 1; $look <= $looks; ++$look ) {
			try {
				self::check_device_target( $row, $scope );
				return;
			} catch ( Domain_Error $refusal ) {
				if ( Db::is_unavailable() || Db::error_count( $tables ) !== $errors_before ) {
					throw new \RuntimeException( 'The mobile device account could not be read safely.' );
				}
				if ( $look === $looks ) {
					throw $refusal;
				}
				Access::forget_cached_account( (int) $row['wp_user_id'] );
			}
		}
	}

	/**
	 * Check a participant or WordPress administrator binding once.
	 *
	 * @param array<string,mixed> $row Stored device row.
	 */
	private static function check_device_target( array $row, string $scope ): void {
		global $wpdb;
		if ( 'participant' === $row['mode'] ) {
			Db::clear_error();
			$active = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT p.id FROM %i p INNER JOIN %i g ON g.id = p.group_id WHERE p.id = %s AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s) AND g.active = 1 AND g.deleted_at IS NULL',
					Tables::name( 'participants' ),
					Tables::name( 'groups' ),
					$row['participant_id'],
					current_datetime()->format( 'Y-m-d' )
				)
			);
			self::require_auth_read();
			if ( (string) $row['participant_id'] !== (string) $active ) {
				throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
			}
			return;
		}
		$user_id = (int) $row['wp_user_id'];
		if ( $user_id < 1 ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		// Paired devices carry their own rotating P-256 credentials, so a browser
		// logout must not invalidate them here. Password changes revoke via the
		// wp_set_password hook; capability, scope, link, and explicit revocation
		// are rechecked below on every request.
		wp_set_current_user( $user_id );
		$stored_scopes    = self::scopes( (string) ( $row['scopes'] ?? '' ) );
		$territory_device = in_array( self::TERRITORY_CARD_SCOPE, $stored_scopes, true );
		$territory_only   = self::GROUP_OVERSEER_DEVICE_SCOPES === $stored_scopes;
		if ( $territory_only && in_array( $scope, self::GROUP_OVERSEER_DEVICE_SCOPES, true ) ) {
			clean_user_cache( $user_id );
			$user    = get_user_by( 'id', $user_id );
			$context = $user instanceof \WP_User ? self::territory_device_access_for_user( $user, $stored_scopes ) : null;
			if ( ! is_array( $context ) ) {
				throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
			}
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace the installed signed-device identity with the same freshly loaded user after cache invalidation.
			$GLOBALS['current_user'] = $user;
			$capability              = self::capability_for_scope( $scope );
			if ( null !== $capability && true !== Access::permission( $capability ) ) {
				throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
			}
			return;
		}
		$stored_participant_id = empty( $row['participant_id'] ) ? null : (string) $row['participant_id'];
		$binding               = User_Links::admin_binding_state( $user_id, $stored_participant_id );
		if ( ! self::admin_link_state_allows_scope( $binding['link'] ?? null, $stored_participant_id, $scope, $stored_scopes, $user_id ) ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		if (
			is_array( $binding['link'] )
			&& ! in_array( (int) $binding['link']['groupId'], Access::user_groups( $user_id ), true )
		) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		if ( $territory_device && in_array( $scope, array( self::TERRITORY_CARD_SCOPE, self::TERRITORY_REQUEST_SCOPE, self::TERRITORY_COMPLETE_SCOPE, self::TERRITORY_MANAGE_SCOPE, 'session:self' ), true ) ) {
			clean_user_cache( $user_id );
			$user    = get_user_by( 'id', $user_id );
			$context = $user instanceof \WP_User ? self::territory_device_access_for_user( $user, $stored_scopes ) : null;
			if ( ! is_array( $context ) ) {
				throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
			}
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace the installed signed-device identity with the same freshly loaded user after cache invalidation.
			$GLOBALS['current_user'] = $user;
			return;
		}
		$capability = self::capability_for_scope( $scope );
		$result     = null === $capability ? self::admin_permission() : Access::permission( $capability );
		if ( true !== $result ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
	}

	/**
	 * Require browser-generated same-origin metadata for a web client.
	 *
	 * Native clients cannot use a web pairing grant, so accepting absent fetch
	 * metadata would weaken the deliberate browser boundary without improving
	 * Android compatibility.
	 *
	 * A pairing request with no Sec-Fetch-Site header at all comes from a
	 * browser too old to send it (Safari before iOS and iPadOS 16.4), so it is
	 * told to update rather than that the code is wrong. The grant row is not
	 * read here, so a well-formed code gets this answer whether it is real or
	 * not, and is not used up; the attempt still counts against the source's
	 * pairing allowance like any refusal (see pair()). It is a 400
	 * invalid_request, which every web app version already settles and shows.
	 */
	private static function assert_web_request_same_origin( ?\WP_REST_Request $request, bool $origin_required, bool $pairing ): void {
		$failed = static function () use ( $pairing ): never {
			if ( $pairing ) {
				throw new Domain_Error( 'The pairing code is invalid or expired.', 401, 'invalid_pairing' );
			}
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		};
		if ( ! $request instanceof \WP_REST_Request ) {
			$failed();
		}
		$fetch_site = strtolower( trim( (string) $request->get_header( 'sec-fetch-site' ) ) );
		if ( $pairing && '' === $fetch_site ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed plain-text constant, sent as a JSON REST error message.
			throw new Domain_Error( self::WEB_BROWSER_TOO_OLD_MESSAGE, 400, 'invalid_request' );
		}
		if ( 'same-origin' !== $fetch_site ) {
			$failed();
		}

		$origin = trim( (string) $request->get_header( 'origin' ) );
		if ( '' === $origin ) {
			if ( $origin_required ) {
				$failed();
			}
			return;
		}

		$expected = wp_parse_url( home_url( '/' ) );
		$actual   = wp_parse_url( $origin );
		$port     = static fn ( array $parts ): int => isset( $parts['port'] )
			? (int) $parts['port']
			: ( 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) ? 443 : 80 );
		if (
			! is_array( $expected )
			|| ! is_array( $actual )
			|| ! in_array( strtolower( (string) ( $actual['scheme'] ?? '' ) ), array( 'http', 'https' ), true )
			|| 0 !== strcasecmp( (string) ( $expected['scheme'] ?? '' ), (string) ( $actual['scheme'] ?? '' ) )
			|| 0 !== strcasecmp( (string) ( $expected['host'] ?? '' ), (string) ( $actual['host'] ?? '' ) )
			|| $port( $expected ) !== $port( $actual )
			|| isset( $actual['user'] )
			|| isset( $actual['pass'] )
			|| isset( $actual['path'] )
			|| isset( $actual['query'] )
			|| isset( $actual['fragment'] )
		) {
			$failed();
		}
	}

	/**
	 * Whether a stored pairing grant is a publisher's connect link, which the
	 * iPhone/iPad web app may use as well as the Android app.
	 *
	 * An administrator's link stays with the Android app: it is made for a phone
	 * that the app checks for a screen lock and whose key the hardware keeps,
	 * and a browser has neither. An administrator's iPhone or iPad is connected
	 * with a web code, which its maker chose for that device. A 12-character web
	 * code stays with the web app, and WordPress's Android code with Android.
	 *
	 * @param array<string,mixed> $grant Stored pairing grant.
	 */
	private static function is_cross_platform_connect_link_grant( array $grant ): bool {
		return 'link' === (string) ( $grant['source'] ?? '' )
			&& 'participant' === (string) ( $grant['mode'] ?? '' )
			&& 'android' === (string) ( $grant['client_type'] ?? '' );
	}

	/**
	 * Resolve device scopes at redemption time for the redeeming client platform.
	 *
	 * Participant grants receive the platform's canonical participant scope set
	 * (ANDROID_PARTICIPANT_SCOPE or WEB_PARTICIPANT_SCOPE). Administrator grants
	 * keep their administrator plan scopes unchanged.
	 *
	 * @param string       $mode          Grant mode ('participant' or 'admin').
	 * @param string       $platform      Redeeming client platform ('android' or 'web').
	 * @param list<string> $stored_scopes Stored grant scopes.
	 * @return list<string>
	 */
	private static function resolve_pairing_grant_scopes( string $mode, string $platform, array $stored_scopes ): array {
		if ( 'participant' !== $mode ) {
			return $stored_scopes;
		}
		return 'web' === $platform ? self::WEB_PARTICIPANT_SCOPE : self::ANDROID_PARTICIPANT_SCOPE;
	}

	/**
	 * Validate a pairing grant's mode, platform, and scope contract before device
	 * insertion, returning the resolved scopes for the redeeming client platform.
	 *
	 * @param array<string,mixed> $grant         Stored pairing grant.
	 * @param string              $expected_mode Mode declared by the client.
	 * @param string              $platform      Client platform declared by the client.
	 * @return list<string> Resolved device scopes.
	 */
	private static function assert_pairing_grant_contract( array $grant, string $expected_mode, string $platform ): array {
		$mode          = (string) ( $grant['mode'] ?? '' );
		$client_type   = (string) ( $grant['client_type'] ?? '' );
		$stored_scopes = self::scopes( (string) ( $grant['scopes'] ?? '' ) );
		$platform_ok   = hash_equals( $platform, $client_type )
			|| ( self::is_cross_platform_connect_link_grant( $grant ) && in_array( $platform, array( 'android', 'web' ), true ) );
		if (
			! hash_equals( $expected_mode, $mode )
			|| ! $platform_ok
			|| ! self::binding_contract_is_valid( $grant, $mode, $client_type, $stored_scopes )
		) {
			throw new Domain_Error( 'The pairing code is invalid or expired.', 401, 'invalid_pairing' );
		}
		$resolved_scopes = self::resolve_pairing_grant_scopes( $mode, $platform, $stored_scopes );
		if ( ! self::binding_contract_is_valid( $grant, $mode, $platform, $resolved_scopes ) ) {
			throw new Domain_Error( 'The pairing code is invalid or expired.', 401, 'invalid_pairing' );
		}
		return $resolved_scopes;
	}

	/**
	 * Reject a corrupted device row before signature replay state is inserted.
	 *
	 * @param array<string,mixed> $row Stored mobile device row.
	 */
	private static function assert_stored_device_contract( array $row ): void {
		$mode     = (string) ( $row['mode'] ?? '' );
		$platform = (string) ( $row['platform'] ?? '' );
		$scopes   = self::scopes( (string) ( $row['scopes'] ?? '' ) );
		if ( ! self::binding_contract_is_valid( $row, $mode, $platform, $scopes ) ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
	}

	/**
	 * Validate the only supported client, mode, identity, and scope combinations.
	 *
	 * @param array<string,mixed> $row         Grant or device row.
	 * @param string              $mode        Stored binding mode.
	 * @param string              $client_type Stored grant client type or device platform.
	 * @param list<string>        $scopes      Stored scopes.
	 */
	private static function binding_contract_is_valid( array $row, string $mode, string $client_type, array $scopes ): bool {
		$participant_id = $row['participant_id'] ?? null;
		$wp_user_id     = (int) ( $row['wp_user_id'] ?? 0 );
		$created_by     = (int) ( $row['created_by'] ?? 0 );
		$issuer_hash    = (string) ( $row['issuer_session_hash'] ?? '' );
		$participant    = is_string( $participant_id )
			&& 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $participant_id );
		$bound_issuer   = 1 === preg_match( '/^[a-f0-9]{64}$/', $issuer_hash );

		if ( 'participant' === $mode ) {
			$expected_scopes = match ( $client_type ) {
				'android' => self::ANDROID_PARTICIPANT_SCOPE,
				'web' => self::WEB_PARTICIPANT_SCOPE,
				default => null,
			};
			return is_array( $expected_scopes )
				&& $participant
				&& 0 === $wp_user_id
				&& $created_by > 0
				&& $bound_issuer
				&& $expected_scopes === $scopes;
		}

		$territory_only       = self::GROUP_OVERSEER_DEVICE_SCOPES === $scopes;
		$has_self_assignments = in_array( 'assignments:self', $scopes, true );
		return 'admin' === $mode
			&& in_array( $client_type, array( 'android', 'web' ), true )
			&& ( $territory_only ? null === $participant_id : $participant === $has_self_assignments )
			&& $wp_user_id > 0
			// A Coordinator may issue the phone for another account, so the issuer
			// is recorded separately from the account the phone acts as.
			&& $created_by > 0
			&& $bound_issuer
			&& self::admin_scope_contract_is_valid( $scopes );
	}

	/**
	 * Accept only canonical administrator scope sets generated by admin_scopes().
	 *
	 * @param list<string> $scopes Stored administrator scopes.
	 */
	private static function admin_scope_contract_is_valid( array $scopes ): bool {
		if ( self::GROUP_OVERSEER_DEVICE_SCOPES === $scopes ) {
			return true;
		}
		$allowed = array(
			'schedule:read',
			'assignments:self',
			'schedule:candidates',
			'schedule:swap',
			'service-schedule:candidates',
			'service-schedule:swap',
			'public-talks:candidates',
			'public-talks:swap',
			self::SUPPORT_CANDIDATES_SCOPE,
			self::SUPPORT_SWAP_SCOPE,
			self::FIELD_SERVICE_READ_SCOPE,
			self::FIELD_SERVICE_WRITE_SCOPE,
			self::ATTENDANCE_READ_SCOPE,
			self::ATTENDANCE_WRITE_SCOPE,
			self::TERRITORY_CARD_SCOPE,
			self::TERRITORY_REQUEST_SCOPE,
			self::TERRITORY_COMPLETE_SCOPE,
			self::TERRITORY_MANAGE_SCOPE,
			self::PARTICIPANTS_READ_SCOPE,
			self::PARTICIPANTS_WRITE_SCOPE,
			self::EMERGENCY_READ_SCOPE,
		);
		if (
			array() === $scopes
			|| 'schedule:read' !== $scopes[0]
			|| count( $scopes ) !== count( array_unique( $scopes ) )
			|| array() !== array_diff( $scopes, $allowed )
		) {
			return false;
		}
		foreach (
			array(
				array( 'schedule:candidates', 'schedule:swap' ),
				array( 'service-schedule:candidates', 'service-schedule:swap' ),
				array( 'public-talks:candidates', 'public-talks:swap' ),
				array( self::SUPPORT_CANDIDATES_SCOPE, self::SUPPORT_SWAP_SCOPE ),
				array( self::ATTENDANCE_READ_SCOPE, self::ATTENDANCE_WRITE_SCOPE ),
			) as $pair
		) {
			if ( in_array( $pair[0], $scopes, true ) !== in_array( $pair[1], $scopes, true ) ) {
				return false;
			}
		}
		return array_values( array_intersect( $allowed, $scopes ) ) === $scopes;
	}

	/**
	 * Check the target while a pairing grant is locked.
	 *
	 * @param array<string,mixed> $grant Stored pairing grant.
	 */
	private static function assert_grant_target_active( array $grant ): void {
		global $wpdb;
		if ( 'participant' === $grant['mode'] ) {
			$active = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT p.id FROM %i p INNER JOIN %i g ON g.id = p.group_id WHERE p.id = %s AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s) AND g.active = 1 AND g.deleted_at IS NULL FOR UPDATE',
					Tables::name( 'participants' ),
					Tables::name( 'groups' ),
					$grant['participant_id'],
					current_datetime()->format( 'Y-m-d' )
				)
			);
			if ( (string) $grant['participant_id'] !== (string) $active ) {
				throw new Domain_Error( 'The pairing target is no longer active.', 409, 'pairing_target_inactive' );
			}
			return;
		}
		$user_id = (int) $grant['wp_user_id'];
		if ( $user_id > 0 ) {
			clean_user_cache( $user_id );
		}
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( ! $user instanceof \WP_User ) {
			throw new Domain_Error( 'The pairing target is no longer active.', 409, 'pairing_target_inactive' );
		}
		wp_set_current_user( $user_id );
		$granted        = self::scopes( (string) $grant['scopes'] );
		$territory_only = self::GROUP_OVERSEER_DEVICE_SCOPES === $granted;
		if ( $territory_only ) {
			if ( ! is_array( self::territory_device_access_for_user( $user, $granted ) ) ) {
				throw new Domain_Error( 'The pairing target is no longer active.', 409, 'pairing_target_inactive' );
			}
			return;
		}

		$stored_participant_id = empty( $grant['participant_id'] ) ? null : (string) $grant['participant_id'];
		$binding               = User_Links::admin_binding_state( $user_id, $stored_participant_id );
		if (
			true !== $binding['matches']
			|| (
				is_array( $binding['link'] )
				&& ! in_array( (int) $binding['link']['groupId'], Access::user_groups( $user_id ), true )
			)
			|| true !== self::admin_permission()
			|| array_diff( $granted, self::admin_scopes( is_array( $binding['link'] ) ) )
		) {
			throw new Domain_Error( 'The pairing target is no longer active.', 409, 'pairing_target_inactive' );
		}
	}

	/** Fingerprint the exact current WordPress session without storing its token. */
	private static function current_session_hash( int $user_id ): string {
		$token = wp_get_session_token();
		$user  = get_user_by( 'id', $user_id );
		if ( $user_id < 1 || '' === $token || ! $user instanceof \WP_User ) {
			throw new Domain_Error( 'A valid WordPress browser session is required.', 403, 'cookie_session_required' );
		}
		try {
			$manager = \WP_Session_Tokens::get_instance( $user_id );
			$session = $manager->get( $token );
			if ( ! is_array( $session ) || ! self::session_record_is_active( $session ) ) {
				throw new \RuntimeException( 'The current WordPress session is not active and bound.' );
			}
			$hash = self::session_fingerprint( $session, $user );
		} catch ( \Throwable $error ) {
			$hash = null;
		}
		if ( ! is_string( $hash ) ) {
			throw new Domain_Error( 'Sign out of WordPress and sign in again before creating a mobile pairing.', 403, 'cookie_session_required' );
		}
		return $hash;
	}

	/**
	 * Check an indexed one-time grant when a shared source bucket is full.
	 *
	 * A valid secret may continue to its normal row-locked exchange, while
	 * rotating invalid guesses remain a generic 429 without public-key parsing.
	 */
	private static function pairing_grant_is_available( string $pairing_code ): bool {
		global $wpdb;
		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE token_hash = %s AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at >= %s',
				Tables::name( 'mobile_pairing_grants' ),
				Crypto::token_hash( $pairing_code, 'mobile.pairing' ),
				Input::now()
			)
		);
		return is_string( $id ) && '' !== $id;
	}

	/** Whether an issuing WordPress session and password generation remain live. */
	private static function issuer_session_is_active( int $user_id, mixed $expected_hash ): bool {
		if ( $user_id < 1 || ! is_string( $expected_hash ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $expected_hash ) ) {
			return false;
		}
		try {
			foreach ( self::active_issuer_session_fingerprints( $user_id ) as $fingerprint ) {
				if ( hash_equals( $expected_hash, $fingerprint ) ) {
					return true;
				}
			}
		} catch ( \Throwable $error ) {
			return false;
		}
		return false;
	}

	/**
	 * Fingerprint every currently active issuing session for one explicit user.
	 *
	 * @param int           $user_id WordPress user ID.
	 * @param \WP_User|null $user    Optional already-loaded user object.
	 * @return list<string>
	 */
	private static function active_issuer_session_fingerprints( int $user_id, ?\WP_User $user = null ): array {
		if ( $user_id < 1 ) {
			return array();
		}
		$user = $user ?? get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			return array();
		}
		$sessions = \WP_Session_Tokens::get_instance( $user_id )->get_all();
		if ( ! is_array( $sessions ) ) {
			return array();
		}

		$fingerprints = array();
		foreach ( $sessions as $session ) {
			$fingerprint = is_array( $session ) && self::session_record_is_active( $session )
				? self::session_fingerprint( $session, $user )
				: null;
			if ( is_string( $fingerprint ) ) {
				$fingerprints[] = $fingerprint;
			}
		}
		return array_values( array_unique( $fingerprints ) );
	}

	/**
	 * Fail closed on stale or malformed data from any WordPress session manager.
	 *
	 * @param array<string,mixed> $session WordPress session metadata.
	 */
	private static function session_record_is_active( array $session ): bool {
		$expiration = $session['expiration'] ?? null;
		if ( is_string( $expiration ) && ctype_digit( $expiration ) ) {
			$expiration = (int) $expiration;
		}
		return is_int( $expiration ) && $expiration >= time();
	}

	/**
	 * Build one stable HMAC from the opaque session binding and password hash.
	 *
	 * @param array<string,mixed> $session WordPress session metadata.
	 */
	private static function session_fingerprint( array $session, \WP_User $user ): ?string {
		try {
			$binding = $session[ self::SESSION_BINDING_KEY ] ?? null;
			if ( ! is_string( $binding ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $binding ) ) {
				return null;
			}
			$encoded = wp_json_encode(
				array(
					'binding'      => $binding,
					'passwordHash' => (string) $user->user_pass,
					'userId'       => (int) $user->ID,
				),
				JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
			);
			if ( ! is_string( $encoded ) ) {
				return null;
			}
			return Crypto::token_hash( $encoded, 'mobile.wp-session' );
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/** Validate a DER-encoded P-256 SubjectPublicKeyInfo value. */
	private static function public_key( mixed $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		// DER is protocol data, never executable PHP.
		$der = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $der || strlen( $der ) < 80 || strlen( $der ) > 200 ) {
			throw new Domain_Error( 'publicKey must be a base64-encoded P-256 public key.' );
		}
		$key     = openssl_pkey_get_public( self::pem( $value ) );
		$details = false === $key ? false : openssl_pkey_get_details( $key );
		$curve   = is_array( $details ) ? (string) ( $details['ec']['curve_name'] ?? '' ) : '';
		if ( ! is_array( $details ) || OPENSSL_KEYTYPE_EC !== (int) $details['type'] || 256 !== (int) $details['bits'] || ! in_array( $curve, array( 'prime256v1', 'secp256r1' ), true ) ) {
			throw new Domain_Error( 'publicKey must be a P-256 public key.' );
		}
		$canonical_base64 = preg_replace( '/-----[^-]+-----|\s+/', '', (string) ( $details['key'] ?? '' ) );
		$canonical_der    = is_string( $canonical_base64 ) ? base64_decode( $canonical_base64, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Strictly decoding OpenSSL's canonical SubjectPublicKeyInfo.
		if ( ! is_string( $canonical_der ) || ! hash_equals( $canonical_der, $der ) ) {
			// OpenSSL accepts trailing bytes after a valid SPKI. Reject them so one
			// physical key cannot acquire multiple stored fingerprints.
			throw new Domain_Error( 'publicKey must use canonical P-256 encoding.' );
		}
		return base64_encode( $canonical_der ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical DER transport encoding.
	}

	/** Convert base64 DER to a PEM public-key block. */
	private static function pem( string $base64_der ): string {
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( $base64_der, 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	/**
	 * Return and validate a date interval.
	 *
	 * @param mixed $from_input Requested start date.
	 * @param mixed $to_input   Requested end date.
	 * @return array{0:string,1:string}
	 */
	private static function date_range( mixed $from_input, mixed $to_input ): array {
		$now       = current_datetime();
		$from      = Input::date( null === $from_input || '' === $from_input ? $now->format( 'Y-m-d' ) : $from_input, 'from' );
		$to        = Input::date( null === $to_input || '' === $to_input ? $now->modify( '+90 days' )->format( 'Y-m-d' ) : $to_input, 'to' );
		$from_date = new \DateTimeImmutable( (string) $from, new \DateTimeZone( 'UTC' ) );
		$to_date   = new \DateTimeImmutable( (string) $to, new \DateTimeZone( 'UTC' ) );
		if ( $to_date < $from_date || (int) $from_date->diff( $to_date )->days > self::MAX_RANGE_DAYS ) {
			throw new Domain_Error( 'The schedule range must be chronological and no longer than 120 days.' );
		}
		return array( $from, $to );
	}

	/**
	 * Whether the current administrator can manage a stored device.
	 *
	 * @param array<string,mixed> $row                            Stored device row.
	 * @param bool|null           $may_manage_participant_devices Cached independent schedule authority.
	 * @param bool|null           $may_manage_all_admin_devices   Cached exact operational access authority.
	 */
	private static function may_manage_device_row(
		array $row,
		?bool $may_manage_participant_devices = null,
		?bool $may_manage_all_admin_devices = null
	): bool {
		$may_manage_participant_devices ??= true === self::schedule_admin_permission();
		$may_manage_all_admin_devices   ??= self::current_user_is_operational_access_manager();
		if ( 'participant' === (string) $row['mode'] ) {
			return ! empty( $row['group_id'] )
				&& $may_manage_participant_devices
				&& Security::can_group( (int) $row['group_id'], Capabilities::VIEW_GROUP_MEMBERS );
		}
		return get_current_user_id() === (int) $row['wp_user_id'] || $may_manage_all_admin_devices;
	}

	/**
	 * Whether the browser actor is the exact congregation-wide access manager.
	 *
	 * WordPress Administrator recovery deliberately remains outside operational
	 * Congregation Assistant authority, so its inherited MANAGE_ACCESS grant must
	 * never widen a Group Overseer's connected-device directory.
	 */
	private static function current_user_is_operational_access_manager(): bool {
		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return false;
		}
		clean_user_cache( $user_id );
		$user = get_user_by( 'id', $user_id );
		// The role itself, not the territory access it gives: a Coordinator whose
		// own publisher is ticked as territory servant is still the Coordinator.
		$context = $user instanceof \WP_User ? self::exact_role_access_for_user( $user ) : null;
		return is_array( $context ) && Capabilities::ROLE_COORDINATOR === $context['role'];
	}

	/**
	 * Return groups in which the current schedule administrator may view people.
	 *
	 * @return list<int> Authorized active group identifiers.
	 */
	private static function participant_admin_groups(): array {
		return array_values(
			array_filter(
				Security::current_user_groups(),
				static fn( int $group_id ): bool => Security::can_group( $group_id, Capabilities::VIEW_GROUP_MEMBERS )
			)
		);
	}

	/** Allow a WordPress-side enrollment/device route to an eligible device administrator. */
	public static function admin_permission(): bool|\WP_Error {
		try {
			$user = wp_get_current_user();
			if ( $user instanceof \WP_User && null !== self::territory_role_access_for_user( $user ) ) {
				return true;
			}
		} catch ( \Throwable $error ) {
			unset( $error );
			// Schedule-only devices retain their established authorization path.
		}
		return self::schedule_admin_permission();
	}

	/**
	 * Return the current browser account's server-verified territory-card mode.
	 *
	 * The admin client uses this fixed projection only to describe and validate a
	 * one-time grant. It must not reconstruct operational roles from effective
	 * capabilities because WordPress Administrator recovery is intentionally
	 * orthogonal to the selected Congregation Assistant role.
	 */
	public static function territory_pairing_access_mode(): ?string {
		$user = wp_get_current_user();
		if ( ! $user instanceof \WP_User ) {
			return null;
		}
		$context = self::territory_role_access_for_user( $user );
		return is_array( $context ) ? $context['accessMode'] : null;
	}

	/** Allow participant-directory routes only to a schedule administrator. */
	public static function schedule_admin_permission(): bool|\WP_Error {
		$first_error = null;
		foreach ( self::SCHEDULE_CAPABILITIES as $capability ) {
			$result = Access::permission( $capability );
			if ( true === $result ) {
				return true;
			}
			if ( null === $first_error && is_wp_error( $result ) ) {
				$first_error = $result;
			}
		}
		return $first_error instanceof \WP_Error
			? $first_error
			: new \WP_Error( 'clm_forbidden', __( 'You do not have permission to manage mobile schedules.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
	}

	/**
	 * Serialize a WordPress-side mobile mutation with access provisioning and
	 * recheck every accepted scheduling responsibility after acquiring the lock.
	 *
	 * @template T
	 * @param callable():T $callback Authorized mutation.
	 * @return T|\WP_Error Callback result or a fresh authorization error.
	 */
	public static function with_fresh_admin_access( callable $callback ): mixed {
		return Access::with_provisioning_lock(
			static function () use ( $callback ): mixed {
				$permission = self::fresh_admin_permission();
				if ( is_wp_error( $permission ) ) {
					return $permission;
				}
				return $callback();
			}
		);
	}

	/** Recheck every capability accepted by the WordPress mobile console. */
	private static function fresh_admin_permission(): bool|\WP_Error {
		try {
			$user_id = get_current_user_id();
			clean_user_cache( $user_id );
			$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
			if ( $user instanceof \WP_User && null !== self::territory_role_access_for_user( $user ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The provisioning-lock recheck replaces the request identity with the same freshly loaded user.
				$GLOBALS['current_user'] = $user;
				return true;
			}
		} catch ( \Throwable $error ) {
			unset( $error );
			// Schedule-only devices retain their established authorization path.
		}
		$first_error = null;
		foreach ( self::SCHEDULE_CAPABILITIES as $capability ) {
			$result = Access::refresh_current_user_permission( $capability );
			if ( true === $result ) {
				return true;
			}
			if ( null === $first_error && is_wp_error( $result ) ) {
				$first_error = $result;
			}
		}
		return $first_error instanceof \WP_Error
			? $first_error
			: new \WP_Error( 'clm_forbidden', __( 'You do not have permission to manage connected devices.', 'clm-overseer-suite' ), array( 'status' => 403 ) );
	}

	/** Require one current device-administration responsibility. */
	private static function require_mobile_admin(): void {
		if ( true !== self::admin_permission() ) {
			throw new Domain_Error( 'You do not have permission to manage connected devices.', 403, 'forbidden' );
		}
	}

	/** Require at least one authoritative schedule responsibility. */
	private static function require_schedule_admin(): void {
		foreach ( self::SCHEDULE_CAPABILITIES as $capability ) {
			if ( true === Access::permission( $capability ) ) {
				return;
			}
		}
		throw new Domain_Error( 'You do not have permission to manage mobile schedules.', 403, 'forbidden' );
	}

	/**
	 * Derive the exact read-only territory authority for one fixed-profile user.
	 *
	 * @return array{role:string,accessMode:string,groupIds:list<int>}|null
	 */
	private static function territory_role_access_for_user( \WP_User $user ): ?array {
		$user_id = (int) $user->ID;
		// Territory servants coordinate every group like a Service Overseer,
		// even when their fixed role (for example secretary or group
		// overseer) carries no territory responsibility of its own.
		if ( $user_id > 0 && Special_Assignments::user_has_valid_assignment( $user_id, Special_Assignments::TERRITORY_SERVANT ) ) {
			try {
				$assigned = Access::verified_user_groups( $user_id );
			} catch ( \Throwable ) {
				return null;
			}
			if ( array() === $assigned ) {
				return null;
			}
			return array(
				'role'       => Special_Assignments::TERRITORY_SERVANT,
				'accessMode' => 'all',
				'groupIds'   => $assigned,
			);
		}
		return self::exact_role_access_for_user( $user );
	}

	/**
	 * The territory access an account's own fixed role gives, ignoring the
	 * territory servant tick: an exact Coordinator or Service Overseer with
	 * every active group, or an exact Group Overseer with his groups.
	 *
	 * @param \WP_User $user WordPress account.
	 * @return array{role:string,accessMode:string,groupIds:list<int>}|null
	 */
	private static function exact_role_access_for_user( \WP_User $user ): ?array {
		if ( null === Capabilities::exact_mobile_territory_role( $user ) ) {
			return null;
		}
		$assigned = Access::verified_user_groups( (int) $user->ID );
		return self::exact_role_access_from_batch( $user, Access::verified_active_group_ids(), $assigned );
	}

	/**
	 * Recheck the current signed device's role and authoritative group scope.
	 *
	 * @param array<string,mixed> $device Authenticated device row.
	 * @return array{role:string,accessMode:string,groupIds:list<int>}
	 */
	private static function territory_card_access_context( array $device ): array {
		$scopes = self::scopes( (string) ( $device['scopes'] ?? '' ) );
		if (
			'admin' !== (string) ( $device['mode'] ?? '' )
			|| ! in_array( self::TERRITORY_CARD_SCOPE, $scopes, true )
		) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		$user_id = (int) ( $device['wp_user_id'] ?? 0 );
		if ( $user_id > 0 ) {
			clean_user_cache( $user_id );
		}
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( ! $user instanceof \WP_User || get_current_user_id() !== $user_id ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		$context = self::territory_device_access_for_user( $user, $scopes );
		if ( ! is_array( $context ) ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		return $context;
	}

	/**
	 * Match a live exact role to the immutable scope contract issued at pairing.
	 *
	 * @param \WP_User     $user   Freshly loaded device owner.
	 * @param list<string> $scopes Stored canonical device scopes.
	 * @return array{role:string,accessMode:string,groupIds:list<int>}|null
	 */
	private static function territory_device_access_for_user( \WP_User $user, array $scopes ): ?array {
		if ( ! in_array( self::TERRITORY_CARD_SCOPE, $scopes, true ) ) {
			return null;
		}
		$context        = self::territory_role_access_for_user( $user );
		$territory_only = self::GROUP_OVERSEER_DEVICE_SCOPES === $scopes;
		if ( ! is_array( $context ) ) {
			return null;
		}
		if ( Capabilities::ROLE_GROUP_OVERSEER === $context['role'] ) {
			if ( $territory_only ) {
				return $context;
			}
			// A Group Overseer who coordinates public talks reads his groups'
			// cards on a schedule-reading phone that never manages territories.
			// While the duty lapses (a new group, a cleared office) the cards
			// stop, and they work again once it is valid; no new pairing.
			return ! self::group_overseer_phone_is_territory_only( (int) $user->ID, $context['role'] )
				&& in_array( 'schedule:read', $scopes, true )
				&& ! in_array( self::TERRITORY_MANAGE_SCOPE, $scopes, true )
				&& self::admin_scope_contract_is_valid( $scopes )
					? $context
					: null;
		}
		return ! $territory_only
			&& in_array( 'schedule:read', $scopes, true )
			&& self::admin_scope_contract_is_valid( $scopes )
				? $context
				: null;
	}

	/**
	 * Derive fixed device scopes from the signed-in administrator's current responsibilities.
	 *
	 * Used when a code or link is used, as the account it was made for: the
	 * stored scopes must all still be here. They were made by
	 * admin_scopes_from_batch(), which holds the same rules in the same order
	 * for an account that is not signed in; change both together
	 * (MobileBackendTest compares them for every kind of account).
	 *
	 * @param bool $include_self_assignments Whether this account has an active participant link.
	 * @return list<string>
	 */
	private static function admin_scopes( bool $include_self_assignments = false ): array {
		$user              = wp_get_current_user();
		$territory_context = $user instanceof \WP_User ? self::territory_role_access_for_user( $user ) : null;
		// Servant group overseers graduate from the territory-only set to a
		// schedule-reading admin set carrying their extra duties.
		$group_overseer = is_array( $territory_context ) && Capabilities::ROLE_GROUP_OVERSEER === $territory_context['role'];
		if ( $group_overseer && self::group_overseer_phone_is_territory_only( get_current_user_id(), $territory_context['role'] ) ) {
			return self::GROUP_OVERSEER_DEVICE_SCOPES;
		}
		$scopes = array( 'schedule:read' );
		if ( $include_self_assignments ) {
			$scopes[] = 'assignments:self';
		}
		if ( true === Access::permission( Capabilities::MANAGE_MEETING_PROGRAM ) ) {
			$scopes[] = 'schedule:candidates';
			$scopes[] = 'schedule:swap';
		}
		if ( true === Access::permission( Capabilities::MANAGE_SERVICE_SCHEDULE ) ) {
			$scopes[] = 'service-schedule:candidates';
			$scopes[] = 'service-schedule:swap';
		}
		if ( true === Access::permission( Capabilities::MANAGE_PUBLIC_TALKS ) ) {
			$scopes[] = 'public-talks:candidates';
			$scopes[] = 'public-talks:swap';
		}
		if ( true === Access::permission( Capabilities::MANAGE_SUPPORT_ROSTER ) ) {
			$scopes[] = self::SUPPORT_CANDIDATES_SCOPE;
			$scopes[] = self::SUPPORT_SWAP_SCOPE;
		}
		if ( true === Access::permission( Capabilities::MANAGE_FIELD_SERVICE ) ) {
			$scopes[] = self::FIELD_SERVICE_READ_SCOPE;
			$scopes[] = self::FIELD_SERVICE_WRITE_SCOPE;
			// Attendance follows Congregation Records: field service plus roster management.
			if ( true === Access::permission( Capabilities::MANAGE_GROUP_MEMBERS ) ) {
				$scopes[] = self::ATTENDANCE_READ_SCOPE;
				$scopes[] = self::ATTENDANCE_WRITE_SCOPE;
			}
		}
		if ( is_array( $territory_context ) ) {
			$scopes[] = self::TERRITORY_CARD_SCOPE;
			$scopes[] = self::TERRITORY_REQUEST_SCOPE;
			$scopes[] = self::TERRITORY_COMPLETE_SCOPE;
			// A Group Overseer here also coordinates public talks: he keeps
			// his groups' cards as before, but never manages territories.
			if ( ! $group_overseer ) {
				$scopes[] = self::TERRITORY_MANAGE_SCOPE;
			}
		}
		if ( true === Access::permission( Capabilities::VIEW_GROUP_MEMBERS ) ) {
			$scopes[] = self::PARTICIPANTS_READ_SCOPE;
		}
		if ( true === Access::permission( Capabilities::MANAGE_GROUP_MEMBERS ) ) {
			$scopes[] = self::PARTICIPANTS_WRITE_SCOPE;
		}
		if ( true === Access::permission( Capabilities::VIEW_EMERGENCY ) ) {
			$scopes[] = self::EMERGENCY_READ_SCOPE;
		}
		return $scopes;
	}

	/**
	 * Whether a Group Overseer's administrator phone carries only the
	 * territory set (GROUP_OVERSEER_DEVICE_SCOPES), with no publisher of its own.
	 *
	 * A servant duty graduates it to a schedule-reading set like any other
	 * administrator's. A territory servant's role already reads as
	 * congregation-wide (territory_role_access_for_user()), so only a Group
	 * Overseer who coordinates public talks reaches the second check here.
	 *
	 * @param int    $user_id WordPress user the phone acts as.
	 * @param string $role    Territory role from territory_role_access_for_user()
	 *                        or Capabilities::exact_mobile_territory_role().
	 */
	private static function group_overseer_phone_is_territory_only( int $user_id, string $role ): bool {
		return Capabilities::ROLE_GROUP_OVERSEER === $role
			&& ! Special_Assignments::user_has_valid_assignment( $user_id, Special_Assignments::TERRITORY_SERVANT )
			&& ! Special_Assignments::user_has_valid_assignment( $user_id, Special_Assignments::TALK_COORDINATOR );
	}

	/** Map a device action to the WordPress responsibility rechecked at request time. */
	private static function capability_for_scope( string $scope ): ?string {
		if ( self::FIELD_SERVICE_READ_SCOPE === $scope || self::FIELD_SERVICE_WRITE_SCOPE === $scope ) {
			return Capabilities::MANAGE_FIELD_SERVICE;
		}
		if ( self::SUPPORT_CANDIDATES_SCOPE === $scope || self::SUPPORT_SWAP_SCOPE === $scope ) {
			return Capabilities::MANAGE_SUPPORT_ROSTER;
		}
		if ( self::ATTENDANCE_READ_SCOPE === $scope || self::ATTENDANCE_WRITE_SCOPE === $scope ) {
			return Capabilities::MANAGE_GROUP_MEMBERS;
		}
		if ( self::PARTICIPANTS_READ_SCOPE === $scope ) {
			return Capabilities::VIEW_GROUP_MEMBERS;
		}
		if ( self::PARTICIPANTS_WRITE_SCOPE === $scope ) {
			return Capabilities::MANAGE_GROUP_MEMBERS;
		}
		if ( self::EMERGENCY_READ_SCOPE === $scope ) {
			return Capabilities::VIEW_EMERGENCY;
		}
		return match ( $scope ) {
			'schedule:candidates', 'schedule:swap' => Capabilities::MANAGE_MEETING_PROGRAM,
			'service-schedule:candidates', 'service-schedule:swap' => Capabilities::MANAGE_SERVICE_SCHEDULE,
			'public-talks:candidates', 'public-talks:swap' => Capabilities::MANAGE_PUBLIC_TALKS,
			default => null,
		};
	}

	/**
	 * Whether a stored refresh expiry is that of a login that never expires.
	 *
	 * @param mixed $refresh_expires_at A mobile_devices.refresh_expires_at value.
	 */
	public static function login_never_expires( mixed $refresh_expires_at ): bool {
		return is_string( $refresh_expires_at ) && self::LOGIN_NEVER_EXPIRES === $refresh_expires_at;
	}

	/**
	 * Display label for a stored mobile device app version.
	 *
	 * Devices paired before the X-CLM-App-Version header was added keep the
	 * version from pairing day, so values below each platform's first reporting
	 * release must not be shown as if they were current.
	 */
	public static function app_version_label( string $platform, string $app_version ): string {
		if ( 1 !== preg_match( self::APP_VERSION_HEADER_PATTERN, $app_version ) ) {
			return 'Unknown';
		}
		if ( 'android' === $platform ) {
			return version_compare( $app_version, self::MIN_REPORTED_ANDROID_APP_VERSION, '>=' )
				? $app_version
				: 'Older than ' . self::MIN_REPORTED_ANDROID_APP_VERSION;
		}
		if ( 'web' === $platform ) {
			return version_compare( $app_version, self::MIN_REPORTED_WEB_APP_VERSION, '>=' )
				? $app_version
				: 'Not opened since the last update';
		}
		return 'Unknown';
	}

	/**
	 * Shape a stored device without returning keys or credential hashes.
	 *
	 * @param array<string,mixed>       $row            Stored device row.
	 * @param MobileDeviceStatusContext $status_context Request-local status reads.
	 * @param array<int,string>         $names          Display names of the accounts that own or issued these devices.
	 * @return array<string,mixed>
	 */
	private static function shape_device( array $row, array &$status_context, array $names = array() ): array {
		return array(
			'id'               => (string) $row['id'],
			'mode'             => (string) $row['mode'],
			'participantId'    => empty( $row['participant_id'] ) ? null : (string) $row['participant_id'],
			'participantName'  => empty( $row['participant_id'] ) ? null : trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
			'wpUserId'         => empty( $row['wp_user_id'] ) ? null : (int) $row['wp_user_id'],
			'ownerName'        => 'admin' === (string) $row['mode'] ? ( $names[ (int) ( $row['wp_user_id'] ?? 0 ) ] ?? null ) : null,
			'pairedByName'     => 'admin' === (string) $row['mode'] && (int) ( $row['created_by'] ?? 0 ) !== (int) ( $row['wp_user_id'] ?? 0 )
				? ( $names[ (int) ( $row['created_by'] ?? 0 ) ] ?? null )
				: null,
			'scopes'           => self::scopes( (string) $row['scopes'] ),
			'deviceName'       => (string) $row['device_name'],
			'platform'         => (string) $row['platform'],
			'appVersion'       => (string) $row['app_version'],
			'appVersionLabel'  => self::app_version_label( (string) $row['platform'], (string) $row['app_version'] ),
			'createdAt'        => (string) $row['created_at'],
			'lastSeenAt'       => $row['last_seen_at'],
			'accessExpiresAt'  => (string) $row['access_expires_at'],
			// Null for a login that never expires, so the list says so.
			'refreshExpiresAt' => self::login_never_expires( $row['refresh_expires_at'] ?? null ) ? null : (string) $row['refresh_expires_at'],
			'revokedAt'        => $row['revoked_at'],
			'connectionStatus' => self::device_connection_status( $row, null, $status_context ),
		);
	}

	/**
	 * Read the display names of every account behind the listed administrator devices in one query.
	 *
	 * @param list<array<string,mixed>> $rows Visible device rows.
	 * @return array<int,string> Display name by WordPress user ID.
	 */
	private static function account_names( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( 'admin' !== (string) $row['mode'] ) {
				continue;
			}
			$ids[] = (int) ( $row['wp_user_id'] ?? 0 );
			$ids[] = (int) ( $row['created_by'] ?? 0 );
		}
		return User_Display_Names::by_ids( $ids );
	}

	/**
	 * Return the server-authoritative connection state shown in WordPress.
	 *
	 * @param array<string,mixed>               $row            Stored device row.
	 * @param string|null                       $now            Optional deterministic UTC database time.
	 * @param MobileDeviceStatusContext|array{} $status_context Optional shared request-local status reads.
	 * @param-out MobileDeviceStatusContext $status_context Populated request-local status reads.
	 * @throws \RuntimeException When administrator target state cannot be read safely.
	 */
	private static function device_connection_status( array $row, ?string $now = null, array &$status_context = array() ): string {
		if ( array() === $status_context ) {
			$status_context = array(
				'active_groups' => null,
				'admin_users'   => array(),
				'admin_targets' => array(),
			);
		}
		return self::device_connection_status_in_context( $row, $now, $status_context );
	}

	/**
	 * Return effective status while sharing bounded reads inside one directory.
	 *
	 * @param array<string,mixed>       $row            Stored device row.
	 * @param string|null               $now            Optional UTC database time.
	 * @param MobileDeviceStatusContext $status_context Request-local status reads.
	 */
	private static function device_connection_status_in_context( array $row, ?string $now, array &$status_context ): string {
		if ( ! empty( $row['revoked_at'] ) ) {
			return 'revoked';
		}
		$expires_at        = (string) ( $row['refresh_expires_at'] ?? '' );
		$now               = $now ?? Input::now();
		$timestamp         = static function ( string $value ): ?int {
			$parsed = strtotime( $value . ' UTC' );
			return is_int( $parsed ) && gmdate( 'Y-m-d H:i:s', $parsed ) === $value ? $parsed : null;
		};
		$expires_timestamp = $timestamp( $expires_at );
		$now_timestamp     = $timestamp( $now );
		if ( null === $expires_timestamp || null === $now_timestamp ) {
			return 'expired';
		}
		if ( $expires_timestamp < $now_timestamp ) {
			return 'expired';
		}
		return self::device_target_is_active( $row, $status_context, $now_timestamp ) ? 'connected' : 'inactive';
	}

	/**
	 * Check whether an unexpired device still has a usable target and contract.
	 *
	 * This list projection never installs another WordPress user or consults a
	 * current-user permission helper. Signed-request authorization remains the
	 * authoritative boundary; this mirrors the complete stored function contract
	 * so Connected means every function assigned at pairing remains available.
	 *
	 * @param array<string,mixed>       $row            Stored device row.
	 * @param MobileDeviceStatusContext $status_context Request-local status reads.
	 * @param int|null                  $now_timestamp  Status clock; null uses the current time.
	 */
	private static function device_target_is_active( array $row, array &$status_context, ?int $now_timestamp = null ): bool {
		$mode     = (string) ( $row['mode'] ?? '' );
		$platform = (string) ( $row['platform'] ?? '' );
		$scopes   = self::scopes( (string) ( $row['scopes'] ?? '' ) );
		if ( ! self::binding_contract_is_valid( $row, $mode, $platform, $scopes ) ) {
			return false;
		}

		if ( 'participant' === $mode ) {
			// leave_date is a congregation calendar date, so compare in site time.
			$today = null === $now_timestamp
				? current_datetime()->format( 'Y-m-d' )
				: wp_date( 'Y-m-d', $now_timestamp );

			$leave_date = $row['participant_leave_date'] ?? null;
			$leave_ok   = null === $leave_date
				|| ( is_string( $leave_date ) && substr( $leave_date, 0, 10 ) >= $today );
			return 1 === (int) ( $row['participant_active'] ?? 0 )
				&& $leave_ok
				&& 1 === (int) ( $row['participant_group_active'] ?? 0 )
				&& empty( $row['participant_group_deleted_at'] );
		}

		return self::admin_device_target_is_active( $row, $scopes, $status_context );
	}

	/**
	 * Recheck an administrator device without changing the request identity.
	 *
	 * @param array<string,mixed>       $row            Stored administrator device row.
	 * @param list<string>              $scopes         Canonical stored device scopes.
	 * @param MobileDeviceStatusContext $status_context Request-local status reads.
	 */
	private static function admin_device_target_is_active( array $row, array $scopes, array &$status_context ): bool {
		$target_key = self::admin_device_target_cache_key( $row, $scopes );
		if ( array_key_exists( $target_key, $status_context['admin_targets'] ) ) {
			return $status_context['admin_targets'][ $target_key ];
		}

		$user_id = (int) ( $row['wp_user_id'] ?? 0 );
		if ( self::GROUP_OVERSEER_DEVICE_SCOPES === $scopes ) {
			// Requests from a territory-only phone pass on the territory-only
			// rule alone (assert_device_target_active), even when a talk duty
			// would pair a schedule set today, so list it by that same rule.
			$result = self::territory_only_device_is_active( $user_id, $scopes );
			$status_context['admin_targets'][ $target_key ] = $result;
			return $result;
		}
		if ( ! array_key_exists( $user_id, $status_context['admin_users'] ) ) {
			$status_context['admin_users'][ $user_id ] = self::admin_device_user_state( $user_id, $status_context );
		}
		$user_state            = $status_context['admin_users'][ $user_id ];
		$stored_participant_id = empty( $row['participant_id'] ) ? null : (string) $row['participant_id'];
		// Issuer session hashes remain stored for audit (which browser session
		// minted the device) but no longer gate liveness: browser logout must
		// not disconnect phones. Password, capability, scope, link, and explicit
		// revocation are the live signals.
		$result = $user_state['valid']
			&& self::admin_link_state_allows_scope( $user_state['link'], $stored_participant_id, null, $scopes, $user_id )
			&& array() === array_diff( $scopes, $user_state['available_scopes'] );
		$status_context['admin_targets'][ $target_key ] = $result;
		return $result;
	}

	/**
	 * Whether a territory-only phone still passes the rule its requests use.
	 *
	 * @param int          $user_id Device owner.
	 * @param list<string> $scopes  Stored canonical scopes: the territory-only set.
	 */
	private static function territory_only_device_is_active( int $user_id, array $scopes ): bool {
		if ( $user_id < 1 ) {
			return false;
		}
		clean_user_cache( $user_id );
		$user = get_user_by( 'id', $user_id );
		return $user instanceof \WP_User && is_array( self::territory_device_access_for_user( $user, $scopes ) );
	}

	/**
	 * Read session, link, group, and capability state once per admin user.
	 *
	 * @param int                       $user_id         Administrator WordPress user ID.
	 * @param MobileDeviceStatusContext $status_context Request-local status reads.
	 * @return array{valid:bool,session_fingerprints:list<string>,link:array<string,mixed>|null,available_scopes:list<string>}
	 */
	private static function admin_device_user_state( int $user_id, array &$status_context ): array {
		if ( $user_id > 0 ) {
			clean_user_cache( $user_id );
		}
		$user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
		if ( ! $user instanceof \WP_User ) {
			return array(
				'valid'                => false,
				'session_fingerprints' => array(),
				'link'                 => null,
				'available_scopes'     => array(),
			);
		}

		try {
			$session_fingerprints = self::active_issuer_session_fingerprints( $user_id, $user );
		} catch ( \Throwable ) {
			$session_fingerprints = array();
		}
		$link            = User_Links::for_user( $user_id );
		$assigned_groups = Access::verified_user_groups( $user_id );
		if ( null === $status_context['active_groups'] ) {
			$status_context['active_groups'] = Access::verified_active_group_ids();
		}
		$active_groups  = $status_context['active_groups'];
		$territory_role = Capabilities::exact_mobile_territory_role( $user );
		// A Group Overseer with a servant duty pairs like any other
		// administrator, with his participant link and every active group.
		$group_device = null !== $territory_role && self::group_overseer_phone_is_territory_only( $user_id, $territory_role );
		if ( $group_device ) {
			// Territory-only Group Overseer devices deliberately have no participant
			// binding, even when the WordPress account has an unrelated app link.
			$link = null;
		}
		if (
			array() === $assigned_groups
			|| array() === $active_groups
			|| ( ! $group_device && $assigned_groups !== $active_groups )
			|| (
				is_array( $link )
				&& true === $link['active']
				&& ! in_array( (int) $link['groupId'], $assigned_groups, true )
			)
		) {
			return array(
				'valid'                => false,
				'session_fingerprints' => $session_fingerprints,
				'link'                 => $link,
				'available_scopes'     => array(),
			);
		}

		$available_scopes = self::admin_scopes_for_user( $user, is_array( $link ) && true === $link['active'] );
		return array(
			'valid'                => array() !== $available_scopes,
			'session_fingerprints' => $session_fingerprints,
			'link'                 => $link,
			'available_scopes'     => $available_scopes,
		);
	}

	/**
	 * Whether a stored admin identity may use one scope under the current link.
	 *
	 * An exact link match always passes. A device paired before its account
	 * received a participant link (stored null) keeps its non-self scopes so
	 * the next refresh can adopt the link and widen scopes atomically; it can
	 * never use `assignments:self` until that adoption persists. Any other
	 * mismatch — link change, removal, or deactivation — still fails closed.
	 *
	 * @param array<string,mixed>|null $link                  Current cached participant link.
	 * @param string|null              $stored_participant_id Participant ID snapshotted on the device.
	 * @param string|null              $scope                 Scope under test, or null for status display.
	 * @param list<string>             $stored_scopes         Canonical stored device scopes.
	 */
	private static function admin_link_state_allows_scope( ?array $link, ?string $stored_participant_id, ?string $scope, array $stored_scopes, int $user_id ): bool {
		if ( self::stored_admin_binding_matches( $link, $stored_participant_id ) ) {
			return true;
		}
		if ( null !== $stored_participant_id
			|| ! is_array( $link )
			|| true !== ( $link['active'] ?? null )
			|| in_array( 'assignments:self', $stored_scopes, true )
			|| 'assignments:self' === $scope
			|| ! in_array( (int) ( $link['groupId'] ?? 0 ), Access::user_groups( $user_id ), true ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Match one stored admin identity against a current cached participant link.
	 *
	 * @param array<string,mixed>|null $link Current cached participant link.
	 */
	private static function stored_admin_binding_matches( ?array $link, ?string $stored_participant_id ): bool {
		if ( null === $link ) {
			return null === $stored_participant_id;
		}
		if ( true !== $link['active'] || null === $stored_participant_id ) {
			return false;
		}
		return hash_equals( (string) $link['participantId'], $stored_participant_id );
	}

	/**
	 * Build a collision-safe key from every stored admin contract discriminator.
	 *
	 * @param array<string,mixed> $row    Stored administrator device row.
	 * @param list<string>        $scopes Canonical stored device scopes.
	 */
	private static function admin_device_target_cache_key( array $row, array $scopes ): string {
		$participant = null === ( $row['participant_id'] ?? null )
			? 'null'
			: 'string:' . (string) $row['participant_id'];
		return hash(
			'sha256',
			implode(
				"\n",
				array(
					(string) ( $row['mode'] ?? '' ),
					(string) ( $row['platform'] ?? '' ),
					(string) ( $row['wp_user_id'] ?? '' ),
					(string) ( $row['created_by'] ?? '' ),
					$participant,
					(string) ( $row['issuer_session_hash'] ?? '' ),
					implode( ' ', $scopes ),
				)
			)
		);
	}

	/**
	 * Derive administrator scopes from one explicit user without global mutation.
	 *
	 * The caller has already verified that this user's scopes cover every active
	 * group, which is required by each congregation-wide schedule capability.
	 *
	 * @param \WP_User $user                     User whose capabilities are read.
	 * @param bool     $include_self_assignments Whether the active link is usable.
	 * @return list<string>
	 */
	private static function admin_scopes_for_user( \WP_User $user, bool $include_self_assignments ): array {
		$capabilities = array(
			Capabilities::MANAGE_MEETING_PROGRAM  => array( 'schedule:candidates', 'schedule:swap' ),
			Capabilities::MANAGE_SERVICE_SCHEDULE => array( 'service-schedule:candidates', 'service-schedule:swap' ),
			Capabilities::MANAGE_PUBLIC_TALKS     => array( 'public-talks:candidates', 'public-talks:swap' ),
			Capabilities::MANAGE_SUPPORT_ROSTER   => array( self::SUPPORT_CANDIDATES_SCOPE, self::SUPPORT_SWAP_SCOPE ),
		);
		$available    = array();
		foreach ( self::SCHEDULE_CAPABILITIES as $capability ) {
			if ( self::user_has_capability( $user, $capability ) ) {
				$available[] = $capability;
			}
		}
		// Supplementary duties ride on the same scope strings as the
		// Coordinator-held responsibilities, so older phones keep working.
		$talk_servant      = Special_Assignments::user_has_valid_assignment( (int) $user->ID, Special_Assignments::TALK_COORDINATOR );
		$territory_servant = Special_Assignments::user_has_valid_assignment( (int) $user->ID, Special_Assignments::TERRITORY_SERVANT );
		if ( $talk_servant && ! in_array( Capabilities::MANAGE_PUBLIC_TALKS, $available, true ) ) {
			$available[] = Capabilities::MANAGE_PUBLIC_TALKS;
		}
		$has_schedule_access = array() !== $available || $territory_servant;
		$scopes              = array();
		if ( $has_schedule_access ) {
			$scopes[] = 'schedule:read';
			if ( $include_self_assignments ) {
				$scopes[] = 'assignments:self';
			}
			foreach ( $capabilities as $capability => $capability_scopes ) {
				if ( in_array( $capability, $available, true ) ) {
					$scopes = array_merge( $scopes, $capability_scopes );
				}
			}
			if ( self::user_has_capability( $user, Capabilities::MANAGE_FIELD_SERVICE ) ) {
				$scopes[] = self::FIELD_SERVICE_READ_SCOPE;
				$scopes[] = self::FIELD_SERVICE_WRITE_SCOPE;
				if ( self::user_has_capability( $user, Capabilities::MANAGE_GROUP_MEMBERS ) ) {
					$scopes[] = self::ATTENDANCE_READ_SCOPE;
					$scopes[] = self::ATTENDANCE_WRITE_SCOPE;
				}
			}
		}
		$territory_role = Capabilities::exact_mobile_territory_role( $user );
		if ( null !== $territory_role && self::group_overseer_phone_is_territory_only( (int) $user->ID, $territory_role ) ) {
			// Group Overseers hold no schedule responsibilities, so their
			// device carries exactly the canonical territory-authority set.
			// Roster and emergency browsing stay on schedule-holding
			// devices; group publishers already appear by name in the
			// field-service month this device can read and write.
			$scopes = array_merge( $scopes, self::GROUP_OVERSEER_DEVICE_SCOPES );
		} elseif ( Capabilities::ROLE_GROUP_OVERSEER === $territory_role && ! $territory_servant ) {
			// A Group Overseer who coordinates public talks keeps his groups'
			// cards on his schedule-reading phone, without managing territories.
			$scopes[] = self::TERRITORY_CARD_SCOPE;
			$scopes[] = self::TERRITORY_REQUEST_SCOPE;
			$scopes[] = self::TERRITORY_COMPLETE_SCOPE;
		} elseif ( $territory_servant || in_array( $territory_role, array( Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SERVICE_OVERSEER ), true ) ) {
			$scopes[] = self::TERRITORY_CARD_SCOPE;
			$scopes[] = self::TERRITORY_REQUEST_SCOPE;
			$scopes[] = self::TERRITORY_COMPLETE_SCOPE;
			$scopes[] = self::TERRITORY_MANAGE_SCOPE;
		}
		if ( $has_schedule_access ) {
			if ( self::user_has_capability( $user, Capabilities::VIEW_GROUP_MEMBERS ) ) {
				$scopes[] = self::PARTICIPANTS_READ_SCOPE;
			}
			if ( self::user_has_capability( $user, Capabilities::MANAGE_GROUP_MEMBERS ) ) {
				$scopes[] = self::PARTICIPANTS_WRITE_SCOPE;
			}
			if ( self::user_has_capability( $user, Capabilities::VIEW_EMERGENCY ) ) {
				$scopes[] = self::EMERGENCY_READ_SCOPE;
			}
		}
		return array_values( array_unique( $scopes ) );
	}

	/** Check a canonical capability and temporary aliases on one explicit user. */
	private static function user_has_capability( \WP_User $user, string $capability ): bool {
		if ( user_can( $user, $capability ) ) {
			return true;
		}
		foreach ( Capabilities::aliases_for( $capability ) as $legacy ) {
			if ( user_can( $user, $legacy ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shape a one-time credential response.
	 *
	 * @param string       $device_id  Device identifier.
	 * @param string       $access     Raw access token.
	 * @param string       $refresh    Raw refresh token.
	 * @param string       $access_end Access expiry.
	 * @param string       $refresh_end Refresh expiry.
	 * @param string       $mode       Binding mode.
	 * @param list<string> $scopes     Granted scopes.
	 * @return array<string,mixed>
	 */
	private static function credential_response( string $device_id, string $access, string $refresh, string $access_end, string $refresh_end, string $mode, array $scopes ): array {
		return array(
			'deviceId'         => $device_id,
			'mode'             => $mode,
			'scopes'           => $scopes,
			'accessToken'      => $access,
			'accessExpiresAt'  => $access_end,
			'refreshToken'     => $refresh,
			'refreshExpiresAt' => $refresh_end,
		);
	}

	/**
	 * Return the authenticated request device.
	 *
	 * @return array<string,mixed>
	 */
	private static function require_device(): array {
		if ( null === self::$device ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		return self::$device;
	}

	/**
	 * Read the request's phone again and require that it is still connected.
	 *
	 * Authentication read the device before the provisioning lock was taken,
	 * and a duty change revokes the account's phones while it holds that lock.
	 *
	 * @throws Domain_Error      When the phone was revoked in the meantime.
	 * @throws \RuntimeException When the device cannot be read safely.
	 */
	private static function require_device_still_connected(): void {
		global $wpdb;
		$device = self::require_device();
		Db::clear_error();
		$current = $wpdb->get_row(
			$wpdb->prepare( 'SELECT revoked_at FROM %i WHERE id = %s', Tables::name( 'mobile_devices' ), (string) ( $device['id'] ?? '' ) ),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The mobile device could not be read safely.' );
		}
		if ( ! is_array( $current ) || ! empty( $current['revoked_at'] ) ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
	}

	/**
	 * Require an administrator device holding a schedule scope and its live capability.
	 *
	 * @param string $scope      Device scope that also permits changes from the app.
	 * @param string $capability WordPress capability behind that scope.
	 * @throws Domain_Error When the device or its WordPress account may not manage that schedule.
	 */
	private static function require_device_management( string $scope, string $capability ): void {
		if ( ! self::device_can_manage( self::require_device(), $scope, $capability ) ) {
			throw new Domain_Error( 'You are not allowed to perform this action.', 403, 'forbidden' );
		}
	}

	/**
	 * Normalize a stored space-separated scope set.
	 *
	 * @return list<string>
	 */
	private static function scopes( string $value ): array {
		return array_values( array_filter( explode( ' ', $value ), static fn( string $scope ): bool => '' !== $scope ) );
	}

	/** Generate a 256-bit base64url credential. */
	private static function random_token(): string {
		return Base64Url::encode( random_bytes( 32 ) );
	}

	/**
	 * Generate a 12-character Crockford base32 web-app code (60 bits).
	 *
	 * PHP's random_int() is a CSPRNG and draws each of the 32 characters
	 * without modulo bias.
	 */
	private static function random_web_code(): string {
		$code = '';
		for ( $i = 0; $i < self::WEB_CODE_LENGTH; ++$i ) {
			$code .= self::WEB_CODE_ALPHABET[ random_int( 0, 31 ) ];
		}
		return $code;
	}

	/**
	 * Read a one-time code the way it was hashed when it was made.
	 *
	 * A 43-character base64url code (Android, connect links, and web codes
	 * made before plugin 0.1.221) is used exactly as given apart from spaces
	 * and invisible format marks (Unicode Cf, such as the direction marks a
	 * messaging app may add; since plugin 0.1.231): it is case-sensitive and
	 * may contain "-" or "_". Anything else is read as a 12-character web
	 * code, Crockford style: case does not matter, spaces, invisible marks and
	 * dashes are ignored, and O reads as 0 and I or L as 1. The
	 * web app's normalizePairingCode() does the same, and both are checked
	 * against contracts/fixtures/mobile-web-pairing-codes-v1.json.
	 *
	 * @return string|null The canonical code, or null when it cannot be one.
	 */
	private static function pairing_code_or_null( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > 64 ) {
			return null;
		}
		// Spaces of any kind, including no-break spaces, and invisible format
		// marks (direction marks, zero-width spaces) a messaging app may add.
		$value = preg_replace( '/[\s\p{Z}\p{Cf}]+/u', '', $value );
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $value ) ) {
			return $value;
		}
		// Dashes of any kind, including a pasted non-breaking hyphen or minus sign.
		$compact = preg_replace( '/[\p{Pd}\x{2212}]+/u', '', $value );
		if ( ! is_string( $compact ) ) {
			return null;
		}
		$code = strtr( strtoupper( $compact ), 'OIL', '011' );
		return 1 === preg_match( '/^[0-9A-HJKMNP-TV-Z]{12}$/', $code ) ? $code : null;
	}

	/** Whether a canonical code from pairing_code_or_null() is a 12-character web code. */
	private static function is_short_pairing_code( string $pairing_code ): bool {
		return 12 === strlen( $pairing_code );
	}

	/** Decode unpadded base64url with strict alphabet and padding. */
	private static function base64url_decode( string $value ): string {
		$decoded = Base64Url::decode( $value );
		if ( false === $decoded ) {
			throw new Domain_Error( 'Mobile authentication failed.', 401, 'mobile_auth_failed' );
		}
		return $decoded;
	}

	/** Strictly decode already validated SubjectPublicKeyInfo transport data. */
	private static function base64_der_decode( string $value ): string {
		$decoded = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Public-key DER transport decoding.
		if ( false === $decoded ) {
			throw new Domain_Error( 'publicKey must be valid base64.' );
		}
		return $decoded;
	}

	/**
	 * Build a non-identifying, source-bound key for one public mobile endpoint.
	 *
	 * Pairing codes and device IDs are attacker-controlled, so including them in
	 * this key would let a caller create a fresh counter for every request.
	 */
	private static function failure_key( string $kind ): string {
		$source = Security_Hardening::abuse_control_source();
		return 'clm_mobile_' . $kind . '_' . substr(
			Crypto::token_hash( $kind . "\0" . $source, 'mobile.source-failures' ),
			0,
			40
		);
	}

	/**
	 * Build a private bucket only after a stored device proves key possession.
	 *
	 * This key is never derived from an unverified request identifier, which
	 * prevents callers from creating unbounded durable bucket names.
	 */
	private static function authenticated_device_failure_key( string $device_id ): string {
		return 'clm_mobile_auth_device_' . substr(
			Crypto::token_hash( $device_id, 'mobile.auth-device-failures' ),
			0,
			40
		);
	}

	/**
	 * Whether a verified request spends the read, write or refresh allowance.
	 *
	 * Token refresh has its own allowance, so saves cannot use up the phone's
	 * ability to renew its credentials. GET and HEAD are reads. Every other
	 * method is a write.
	 *
	 * @return 'read'|'write'|'refresh'
	 */
	private static function authenticated_request_class( \WP_REST_Request $request, bool $refresh ): string {
		if ( $refresh ) {
			return 'refresh';
		}
		$method = strtoupper( (string) $request->get_method() );
		return 'GET' === $method || 'HEAD' === $method ? 'read' : 'write';
	}

	/**
	 * Build a private read, write or refresh bucket after a stored device proves possession.
	 *
	 * The three HMAC domains stay distinct from each other and from the
	 * device's lifecycle-failure allowance, so no class can fill another's
	 * allowance.
	 *
	 * @param 'read'|'write'|'refresh' $budget Read, write or refresh allowance.
	 */
	private static function authenticated_device_request_key( string $device_id, string $budget ): string {
		if ( ! in_array( $budget, array( 'read', 'write', 'refresh' ), true ) ) {
			throw new \InvalidArgumentException( 'The authenticated request class is invalid.' );
		}
		return 'clm_mobile_auth_' . $budget . '_' . substr(
			Crypto::token_hash( $device_id, 'mobile.auth-device-' . $budget ),
			0,
			40
		);
	}

	/** Build the private per-device bucket that limits report PDF renders. */
	private static function report_pdf_request_key( string $device_id ): string {
		return 'clm_mobile_report_pdf_' . substr(
			Crypto::token_hash( $device_id, 'mobile.report-pdf-requests' ),
			0,
			40
		);
	}

	/**
	 * Atomically reserve one source-bound attempt before authenticating it.
	 *
	 * Each failure ages out independently after the fixed rolling window. A
	 * successful request releases its exact reservation, so it cannot erase a
	 * concurrent failure from the same network source.
	 *
	 * @return string|false|null Opaque reservation ID, false when full, or null
	 *                           when the abuse-control store is unavailable.
	 */
	private static function reserve_failure_budget( string $key, int $limit ): string|false|null {
		return self::reserve_rolling_budget( $key, $limit );
	}

	/**
	 * Atomically retain one attempt in a fixed rolling abuse-control window.
	 *
	 * Callers release in-flight failure reservations after success. The
	 * authenticated per-device read and write ceilings intentionally retain
	 * every reservation until it ages out.
	 *
	 * @return string|false|null Opaque reservation ID, false when full, or null
	 *                           when the abuse-control store is unavailable.
	 */
	private static function reserve_rolling_budget( string $key, int $limit ): string|false|null {
		try {
			return Abuse_Control_Store::reserve(
				'mobile',
				$key,
				$limit,
				self::FAILURE_WINDOW,
				self::REQUEST_SKEW,
				self::FAILURE_LOCK_TIMEOUT
			);
		} catch ( \Throwable ) {
			self::report_abuse_control_error( 'reservation_failed' );
			return null;
		}
	}

	/** Release only the current successful request's source-bound reservation. */
	private static function release_failure_reservation( string $key, string $reservation, int $limit ): void {
		try {
			Abuse_Control_Store::release(
				'mobile',
				$key,
				$reservation,
				$limit,
				self::FAILURE_WINDOW,
				self::REQUEST_SKEW,
				self::FAILURE_LOCK_TIMEOUT
			);
		} catch ( \Throwable ) {
			self::report_abuse_control_error( 'reservation_release_failed' );
		}
	}

	/** Report one fixed abuse-control failure without affecting REST status. */
	private static function report_abuse_control_error( string $code ): void {
		try {
			do_action( 'clm_overseer_internal_error', 'mobile_abuse_control', $code );
		} catch ( \Throwable ) {
			return;
		}
	}

	/** Append a best-effort, privacy-safe public mobile failure event. */
	private static function audit_failure( string $action, string $object_type, string $key, int $status, string $code, ?\WP_REST_Request $request = null ): void {
		$audit_key = 'clm_mobile_audit_' . substr( hash( 'sha256', $action . "\0" . $key ), 0, 40 );
		try {
			$claimed = is_string(
				Abuse_Control_Store::reserve(
					'mobile',
					'audit:' . $audit_key,
					1,
					self::FAILURE_WINDOW,
					self::REQUEST_SKEW,
					self::FAILURE_LOCK_TIMEOUT
				)
			);
		} catch ( \Throwable ) {
			self::report_abuse_control_error( 'audit_claim_failed' );
			return;
		}
		if ( ! $claimed ) {
			return;
		}
		try {
			$metadata = array(
				'error_code'  => $code,
				'http_status' => $status,
			);
			if ( $request instanceof \WP_REST_Request ) {
				$metadata['method'] = $request->get_method();
				$metadata['route']  = $request->get_route();
			}
			Audit::log( $action, $object_type, substr( hash( 'sha256', $key ), 0, 32 ), null, 'failure', $metadata );
		} catch ( \Throwable ) {
			// Authentication failures must retain their original status even if the
			// best-effort audit sink is temporarily unavailable.
			return;
		}
	}

	/** Recursively sort object keys while preserving JSON list order. */
	private static function canonical_value( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return is_scalar( $value ) || null === $value ? $value : (string) $value;
		}
		if ( array_is_list( $value ) ) {
			return array_map( array( self::class, 'canonical_value' ), $value );
		}
		ksort( $value, SORT_STRING );
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::canonical_value( $item );
		}
		return $value;
	}
}
