<?php
/**
 * Who is told when a request is waiting for an answer.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A publisher's "I can't do this part" notice and a request for a territory
 * card each put one item in the Inbox of the people who can answer them. The
 * congregation chooses in WordPress Settings who is told about each kind.
 *
 * Choosing a role never shows anyone more than they already see: at the time
 * of sending, each account must hold the capability and the groups the request
 * itself is checked against, through the rule the Requests and Territories
 * screens use. A request reaches nobody who could not open and answer it. The
 * person who made it is never told, a person holding two roles is told once,
 * and an account that is not linked to a publisher has no Inbox.
 *
 * Away dates are not here: a publisher adds them to their own record and
 * nobody answers them. Nor are auxiliary pioneer applications, which tell
 * their own approvers (Auxiliary_Pioneer).
 *
 * A notice an elder wrote for the Notice Board goes through here too, but
 * nobody chooses who is told: only the Coordinator and Secretary approve one
 * (Notice_Proposals).
 */
final class Request_Notices {
	/** The settings key that holds the choice. */
	public const SETTING = 'requestNotices';

	public const PUBLISHER_REQUESTS = 'publisherRequests';
	public const TERRITORY_REQUESTS = 'territoryRequests';

	private const COORDINATOR       = 'coordinator';
	private const SERVICE_OVERSEER  = 'serviceOverseer';
	private const TERRITORY_SERVANT = 'territoryServant';

	/**
	 * Who can be chosen for each kind of request, all of them chosen until the
	 * congregation says otherwise. A territory servant can neither open nor
	 * answer a publisher's notice about a part, so is not offered there.
	 */
	public const OFFERED = array(
		self::PUBLISHER_REQUESTS => array( self::COORDINATOR, self::SERVICE_OVERSEER ),
		self::TERRITORY_REQUESTS => array( self::COORDINATOR, self::SERVICE_OVERSEER, self::TERRITORY_SERVANT ),
	);

	/** The choices that are a WordPress account's role. */
	private const ROLES = array(
		self::COORDINATOR      => Capabilities::ROLE_COORDINATOR,
		self::SERVICE_OVERSEER => Capabilities::ROLE_SERVICE_OVERSEER,
	);

	/**
	 * Check a choice sent from Settings.
	 *
	 * @param mixed $value Candidate choice: every kind of request, each with the list of who is told.
	 * @return array<string,list<string>> The choice in the order it is offered.
	 * @throws Domain_Error When a kind is missing or unknown, or someone is chosen who is not offered for it.
	 */
	public static function validate( mixed $value ): array {
		if ( ! is_array( $value ) || array() !== array_diff( array_keys( $value ), array_keys( self::OFFERED ) ) || count( $value ) !== count( self::OFFERED ) ) {
			throw new Domain_Error( 'Request notices must say who is told about publisher requests and about territory requests.', 400, 'invalid_input' );
		}
		$out = array();
		foreach ( self::OFFERED as $row => $offered ) {
			$chosen = $value[ $row ] ?? null;
			if ( ! is_array( $chosen ) || ! array_is_list( $chosen ) ) {
				throw new Domain_Error( 'Request notices must list who is told about each kind of request.', 400, 'invalid_input' );
			}
			foreach ( $chosen as $choice ) {
				if ( ! is_string( $choice ) || ! in_array( $choice, $offered, true ) ) {
					throw new Domain_Error( 'Someone was chosen who cannot be told about this kind of request.', 400, 'invalid_input' );
				}
			}
			$out[ $row ] = array_values( array_intersect( $offered, $chosen ) );
		}
		return $out;
	}

	/**
	 * The congregation's choice, without the Settings capability: the person
	 * whose request is being saved is usually a publisher.
	 *
	 * Nothing saved yet, or a value that cannot be read as a choice, means
	 * everyone offered.
	 *
	 * @return array<string,list<string>>
	 * @throws \RuntimeException When the settings cannot be read, so nobody is told against the choice.
	 */
	public static function chosen(): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT setting_key, setting_value, is_encrypted FROM %i WHERE setting_key IN (%s)', Tables::name( 'settings' ), self::SETTING ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The request notice settings could not be read safely.' );
		}
		$stored = null;
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && self::SETTING === ( $row['setting_key'] ?? null ) && in_array( $row['is_encrypted'] ?? null, array( 0, '0' ), true ) ) {
				$stored = json_decode( (string) ( $row['setting_value'] ?? '' ), true, 8 );
			}
		}
		return self::stored_or_default( $stored );
	}

	/**
	 * A stored choice, or everyone offered when there is none or it is not one.
	 *
	 * @param mixed $stored Decoded setting value.
	 * @return array<string,list<string>>
	 */
	public static function stored_or_default( mixed $stored ): array {
		try {
			return self::validate( $stored );
		} catch ( Domain_Error ) {
			return self::OFFERED;
		}
	}

	/**
	 * How many people each choice would tell now, for the Settings screen, so
	 * a congregation sees when nobody is linked to a publisher record.
	 *
	 * Someone counts for publisher requests when they can answer at least one
	 * kind of part, and for territory requests when they can answer at least
	 * one group's.
	 *
	 * @return array<string,array<string,int>>|null Null when it cannot be read.
	 */
	public static function recipient_counts(): ?array {
		try {
			$out = array();
			foreach ( self::OFFERED as $row => $offered ) {
				$capabilities = self::PUBLISHER_REQUESTS === $row
					? array_values( Assignment_Notices::KIND_CAPABILITIES )
					: array( Capabilities::MANAGE_TERRITORIES );
				// Every kind of part a publisher's request is about needs all active groups.
				foreach ( self::people( $offered, $capabilities, null, self::PUBLISHER_REQUESTS === $row ) as $choice => $people ) {
					$out[ $row ][ $choice ] = count( $people );
				}
			}
			return $out;
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'request_notices', 'recipients_unreadable' );
			return null;
		}
	}

	/**
	 * Tell the people who can answer a publisher's "I can't do this part"
	 * notice, once the transaction saving it commits.
	 *
	 * @param string $notice_id Notice identifier.
	 */
	public static function publisher_request_sent( string $notice_id ): void {
		Db::after_commit(
			static function () use ( $notice_id ): void {
				Notifications::record_publisher_request( $notice_id, static fn (): ?array => self::publisher_request( $notice_id ) );
			}
		);
	}

	/**
	 * Tell the people who can answer a request for a territory card, once the
	 * transaction saving it commits.
	 *
	 * @param string $request_id Request identifier.
	 */
	public static function territory_request_sent( string $request_id ): void {
		Db::after_commit(
			static function () use ( $request_id ): void {
				Notifications::record_territory_request( $request_id, static fn (): ?array => self::territory_request( $request_id ) );
			}
		);
	}

	/**
	 * Tell the Coordinator and Secretary that an elder's notice waits for their
	 * approval, once the transaction saving it commits. As with every request,
	 * somebody past their last day in the congregation is not told.
	 *
	 * @param string $proposal_id Identifier of what waits.
	 */
	public static function notice_proposed( string $proposal_id ): void {
		Db::after_commit(
			static function () use ( $proposal_id ): void {
				Notifications::record_notice_proposal(
					$proposal_id,
					static function () use ( $proposal_id ): ?array {
						$waiting = Notice_Proposals::waiting_for_approvers( $proposal_id );
						return null === $waiting ? null : array( 'recipients' => self::current_publishers( $waiting['recipients'] ) ) + $waiting;
					}
				);
			}
		);
	}

	/**
	 * Take an answered or withdrawn request out of every Inbox where it is
	 * still unread, once the transaction that closed it commits.
	 *
	 * @param string $kind       Notifications::PUBLISHER_REQUEST, ::TERRITORY_REQUEST, ::NOTICE_PROPOSAL or ::MAINTENANCE_HELPER_REQUEST.
	 * @param string $request_id Request identifier.
	 */
	public static function request_closed( string $kind, string $request_id ): void {
		Db::after_commit( static fn () => Notifications::retire_request( $kind, $request_id ) );
	}

	/**
	 * Give unread Inbox items about a public talk's open notices the talk's
	 * new day, once the transaction that moved it commits. The same people keep
	 * the same items, so nobody is alerted again, whatever is chosen by now.
	 *
	 * @param string $talk_id Talk identifier.
	 * @param string $date    The talk's new date.
	 */
	public static function talk_moved( string $talk_id, string $date ): void {
		Db::after_commit( static fn () => Notifications::rewrite_publisher_requests( static fn (): array => Assignment_Notices::open_for_talk( $talk_id, $date ) ) );
	}

	/**
	 * The Coordinator's and Service Overseer's publishers who hold a
	 * capability now, for a notice that is not a request, so the choice in
	 * Settings does not apply to it.
	 *
	 * @param string $capability Capability the account needs.
	 * @param string $except     Publisher it is about, who is not told.
	 * @return list<string>
	 * @throws \RuntimeException When the accounts or publishers cannot be read safely.
	 */
	public static function overseers_who_can( string $capability, string $except ): array {
		return self::told( self::people( array( self::COORDINATOR, self::SERVICE_OVERSEER ), array( $capability ), null ), $except );
	}

	/**
	 * The current publishers linked to an account that holds a congregation-wide
	 * capability now, whatever its role: a public talk coordinator or a secretary
	 * too. For telling whoever plans a schedule that it still waits.
	 *
	 * @param string $capability Capability the account needs.
	 * @return list<string>
	 * @throws \RuntimeException When the accounts or publishers cannot be read safely.
	 */
	public static function who_can( string $capability ): array {
		$users = get_users(
			array(
				'role__in' => Capabilities::plugin_roles(),
				'number'   => 500,
			)
		);
		$users = array_filter( is_array( $users ) ? $users : array(), static fn ( mixed $user ): bool => $user instanceof \WP_User );
		$ids   = array();
		foreach ( User_Links::for_users( Access::accounts_permitted( $users, array( $capability ), null, true ) ) as $link ) {
			if ( true === ( $link['active'] ?? false ) && '' !== (string) ( $link['participantId'] ?? '' ) ) {
				$ids[] = (string) $link['participantId'];
			}
		}
		return self::current_publishers( $ids );
	}

	/**
	 * Which of some requests are still open, and whether the people who answer
	 * them see them now. A publisher's notice is hidden, though open, while
	 * someone else has the part. A request that is not in the answer is closed.
	 *
	 * @param string   $kind Notifications::PUBLISHER_REQUEST, ::TERRITORY_REQUEST, ::NOTICE_PROPOSAL or ::MAINTENANCE_HELPER_REQUEST.
	 * @param string[] $ids  Request identifiers.
	 * @return array<array-key,bool> By request id: true when it waits for an answer, false while it is hidden.
	 * @throws \RuntimeException When the requests cannot be read safely.
	 */
	public static function open_requests( string $kind, array $ids ): array {
		return match ( $kind ) {
			Notifications::TERRITORY_REQUEST => array_fill_keys( Territories::open_request_ids( $ids ), true ),
			Notifications::NOTICE_PROPOSAL   => array_fill_keys( Notice_Proposals::open_ids( $ids ), true ),
			Notifications::MAINTENANCE_HELPER_REQUEST => array_fill_keys( Maintenance::open_request_ids( $ids ), true ),
			default                          => Assignment_Notices::open_held_by_id( $ids ),
		};
	}

	/**
	 * A publisher's notice and who is told about it; null when nobody needs to answer it now.
	 *
	 * @param string $notice_id Notice identifier.
	 * @return array{kind:string,participantId:string,participantName:string,part:string,role:string,date:string,held:bool,recipients:list<string>}|null
	 * @throws \RuntimeException When the notice, the choice or the people cannot be read safely.
	 */
	private static function publisher_request( string $notice_id ): ?array {
		$chosen = self::chosen()[ self::PUBLISHER_REQUESTS ];
		if ( array() === $chosen ) {
			return null;
		}
		$notice = Assignment_Notices::open_by_id( array( $notice_id ) )[ $notice_id ] ?? null;
		if ( null === $notice || ! $notice['held'] ) {
			return null;
		}
		// The same reach as Assignment_Notices::covers_kind().
		$people = self::people( $chosen, array( Assignment_Notices::KIND_CAPABILITIES[ $notice['kind'] ] ), null, Assignment_Notices::FIELD_SERVICE === $notice['kind'] );
		return $notice + array( 'recipients' => self::told( $people, $notice['participantId'] ) );
	}

	/**
	 * A request for a territory card and who is told about it; null once it is answered.
	 *
	 * @param string $request_id Request identifier.
	 * @return array{participantId:string,requesterName:string,groupLabel:string,territoryNumber:int|null,territoryLocality:string,recipients:list<string>}|null
	 * @throws \RuntimeException When the request, the choice or the people cannot be read safely.
	 */
	private static function territory_request( string $request_id ): ?array {
		$chosen = self::chosen()[ self::TERRITORY_REQUESTS ];
		if ( array() === $chosen ) {
			return null;
		}
		$request = Territories::open_request_for_notice( $request_id );
		if ( null === $request ) {
			return null;
		}
		$requester = $request['participantId'];
		if ( '' === $requester && $request['requestedBy'] > 0 ) {
			// A group's request is made from a WordPress account: its publisher asked.
			$requester = (string) ( User_Links::for_user( $request['requestedBy'] )['participantId'] ?? '' );
		}
		$people = self::people( $chosen, array( Capabilities::MANAGE_TERRITORIES ), $request['groupId'] );
		return array(
			'participantId'     => $request['participantId'],
			'requesterName'     => $request['requesterName'],
			'groupLabel'        => $request['groupLabel'],
			'territoryNumber'   => $request['territoryNumber'],
			'territoryLocality' => $request['territoryLocality'],
			'recipients'        => self::told( $people, $requester ),
		);
	}

	/**
	 * Everyone in some choices once, without the person who asked.
	 *
	 * @param array<string,list<string>> $people    Publisher ids by choice.
	 * @param string                     $requester Publisher who made the request; '' when unknown.
	 * @return list<string>
	 */
	private static function told( array $people, string $requester ): array {
		return array_values( array_diff( array_unique( array_merge( ...array_values( $people ) ) ), array( $requester ) ) );
	}

	/**
	 * The current publishers behind each choice who can answer such a request.
	 *
	 * An account is asked for the same capability and groups as when it opens
	 * the request itself (Access::accounts_permitted()). A territory servant
	 * is a tick on the publisher, read live, and answers every group's.
	 *
	 * @param string[] $choices      Choices to read.
	 * @param string[] $capabilities Capabilities of which the account needs one.
	 * @param int|null $group_id     Group whose request it is; null when that does not matter.
	 * @param bool     $every_group  Whether only accounts that hold every active group can answer it.
	 * @return array<string,list<string>> Publisher ids for each choice asked for.
	 * @throws \RuntimeException When the accounts, scopes, links or publishers cannot be read safely.
	 */
	private static function people( array $choices, array $capabilities, ?int $group_id, bool $every_group = false ): array {
		$out   = array_fill_keys( $choices, array() );
		$roles = array_intersect_key( self::ROLES, $out );
		if ( array() !== $roles ) {
			$users = get_users(
				array(
					'role__in' => array_values( $roles ),
					'number'   => 200,
				)
			);
			$users = array_filter( is_array( $users ) ? $users : array(), static fn ( mixed $user ): bool => $user instanceof \WP_User );
			$links = User_Links::for_users( Access::accounts_permitted( $users, $capabilities, $group_id, $every_group ) );
			foreach ( $users as $user ) {
				$link = $links[ (int) $user->ID ] ?? null;
				if ( true !== ( $link['active'] ?? false ) || '' === (string) ( $link['participantId'] ?? '' ) ) {
					continue;
				}
				foreach ( $roles as $choice => $role ) {
					if ( in_array( $role, $user->roles, true ) ) {
						$out[ $choice ][] = (string) $link['participantId'];
					}
				}
			}
		}
		if ( isset( $out[ self::TERRITORY_SERVANT ] ) ) {
			$out[ self::TERRITORY_SERVANT ] = Territory_Servants::active_servant_participant_ids();
		}
		$current = self::current_publishers( array_merge( ...array_values( $out ) ) );
		return array_map( static fn ( array $ids ): array => array_values( array_intersect( array_unique( $ids ), $current ) ), $out );
	}

	/**
	 * Which publishers are active and not past their last day in the congregation.
	 *
	 * @param string[] $ids Publisher ids.
	 * @return list<string>
	 * @throws \RuntimeException When they cannot be read safely.
	 */
	private static function current_publishers( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( $ids ) );
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per id.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per id.
				"SELECT id FROM %i WHERE active = 1 AND (leave_date IS NULL OR leave_date >= %s) AND id IN ($placeholders)",
				Tables::name( 'participants' ),
				current_datetime()->format( 'Y-m-d' ),
				...$ids
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'The people to tell could not be read safely.' );
		}
		return array_map( static fn ( array $row ): string => (string) ( $row['id'] ?? '' ), array_values( $rows ) );
	}
}
