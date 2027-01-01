<?php
/**
 * Maintenance task cards: library, yearly plan, KHC & Assistant appointment, assignments,
 * collaborative checklists, helper requests, and filled-in PDF export.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Domain;

use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Maintenance_Card_Export;
use CLM\OverseerSuite\Private_Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates the yearly maintenance plan of the Kingdom Hall. The plan starts
 * empty: the congregation writes its own task cards or reads in PDF files of its
 * own choice.
 *
 * Who may do what:
 * - Coordinator or Secretary (exact congregation-wide role covering every
 *   active group) chooses up to one Kingdom Hall Contact (KHC) and one
 *   optional Assistant, and has full management access.
 * - The active KHC and Assistant manage cards, assignments, helper requests,
 *   and portal recording in WordPress (if linked) and in the mobile/web apps
 *   (no WordPress login required).
 * - Both the main assignee and assigned team helpers (plus managers) can view
 *   a card, tick checklist items (locked per-item merge), and view/download
 *   the original and filled-in PDFs.
 * - Only the main assignee (and managers) may submit final completion.
 * - Only the main assignee may submit helper requests. Elder / Ministerial
 *   Servant main assignees (and managers) get a name-only publisher picker;
 *   every other publisher is refused /candidates and requestedParticipantIds
 *   with 403 and submits a plain-text request instead.
 * - After a card is reported done only a manager can still change its ticks.
 *
 * A planned month that was not done stays on the Due list, marked overdue, until
 * the card is done or a manager skips the month, also when somebody has the card. `plan_settled_month` of a card
 * is the last month that needs nothing more: months before the card was added,
 * while it was archived or while another congregation had it never count.
 *
 * Contract: contracts/fixtures/mobile-maintenance-v1.json.
 */
final class Maintenance {
	public const CONTACTS_SETTING_KEY   = 'maintenanceContacts';
	public const DUE_NOTIFIED_MONTH_KEY = 'maintenanceDueNotifiedMonth';
	public const CONTACTS_PURPOSE       = 'maintenance.contacts';
	public const INSTRUCTIONS_PURPOSE   = 'maintenance.instructions_note';
	public const REPAIR_NOTES_PURPOSE   = 'maintenance.repair_notes';
	public const REQUEST_NOTE_PURPOSE   = 'maintenance.request_note';
	public const RETENTION_MONTHS       = 18;
	public const MAX_CARDS              = 100;
	public const MAX_ASSIGNMENTS        = 500;
	public const MAX_HELPERS            = 20;
	public const MAX_REQUESTED_HELPERS  = 15;
	public const MAX_OPEN_REQUESTS      = 5;
	public const MAX_IMPORT_BATCH       = 40;
	public const MAX_REMINDERS          = 40;
	public const MAX_SECTIONS           = 25;
	public const MAX_ITEMS_PER_SECTION  = 60;
	public const MAX_NOTES_PER_SECTION  = 10;
	public const MAX_NOTE_CHARS         = 4000;
	public const MAX_REQUEST_NOTE_CHARS = 1000;
	public const MAX_INSTRUCTIONS_CHARS = 1000;
	public const MAX_DURATION_MINUTES   = 10080;
	public const MAX_VOLUNTEERS         = 100;
	/** As many as the column holds: 60 times YYYY-MM and a comma. */
	private const MAX_SKIPPED_MONTHS = 60;

	public const STATUS_ASSIGNED    = 'assigned';
	public const STATUS_IN_PROGRESS = 'in_progress';
	public const STATUS_COMPLETED   = 'completed';
	public const STATUS_RECORDED    = 'recorded';
	public const STATUS_CANCELLED   = 'cancelled';

	public const REQUEST_OPEN     = 'open';
	public const REQUEST_HANDLED  = 'handled';
	public const REQUEST_DECLINED = 'declined';

	/** What contacts() answers when nobody is chosen; also for people who have no task card. */
	private const NO_CONTACTS = array(
		'khcId'           => null,
		'khcName'         => null,
		'khcActive'       => false,
		'assistantId'     => null,
		'assistantName'   => null,
		'assistantActive' => false,
		'updatedAt'       => null,
	);

	/**
	 * Category keys and display labels, in alphabetical order.
	 *
	 * @var array<string,string>
	 */
	public const CATEGORIES = array(
		'building'   => 'Building',
		'civil'      => 'Civil',
		'electrical' => 'Electrical',
		'equipment'  => 'Equipment',
		'general'    => 'General',
		'mechanical' => 'Mechanical',
		'security'   => 'Security',
		'technical'  => 'Technical',
	);

	// ------------------------------------------------------------------
	// Authorization & roles.
	// ------------------------------------------------------------------

	/**
	 * Whether a WordPress user is a Coordinator or Secretary covering every active group.
	 *
	 * @param \WP_User $user WordPress user.
	 */
	public static function is_coordinator_or_secretary_user( \WP_User $user ): bool {
		if ( $user->ID <= 0 ) {
			return false;
		}
		$role = Capabilities::exact_congregation_wide_role( $user );
		if ( ! in_array( $role, array( Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY ), true ) ) {
			return false;
		}
		try {
			$assigned = Access::verified_user_groups( (int) $user->ID );
			$active   = Access::verified_active_group_ids();
		} catch ( \RuntimeException ) {
			return false;
		}
		return array() !== $active && array() === array_diff( $active, $assigned );
	}

	/** Whether the current WordPress user may choose KHC & Assistant. */
	public static function current_user_can_choose_contacts(): bool {
		$user = wp_get_current_user();
		return $user instanceof \WP_User && self::is_coordinator_or_secretary_user( $user );
	}

	/**
	 * Whether the current WordPress user may manage Maintenance Task Cards.
	 *
	 * @throws \RuntimeException When the account link or contacts cannot be read safely.
	 */
	public static function current_user_can_manage_wp(): bool {
		$user = wp_get_current_user();
		if ( ! $user instanceof \WP_User || $user->ID <= 0 ) {
			return false;
		}
		if ( self::is_coordinator_or_secretary_user( $user ) ) {
			return true;
		}
		$pid = self::linked_participant_id( (int) $user->ID );
		return '' !== $pid && self::is_active_contact( $pid );
	}

	/**
	 * Admin screen permission callback for Maintenance Task Cards.
	 *
	 * @return bool|\WP_Error
	 */
	public static function screen_permission(): bool|\WP_Error {
		$permission = Access::permission( Capabilities::ACCESS_CONSOLE );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		try {
			return self::current_user_can_manage_wp()
				? true
				: new \WP_Error(
					'clm_forbidden',
					__( 'Only the Coordinator, Secretary, Kingdom Hall Contact, or Assistant can manage maintenance task cards.', 'clm-overseer-suite' ),
					array( 'status' => 403 )
				);
		} catch ( \RuntimeException ) {
			return new \WP_Error(
				'clm_unavailable',
				__( 'Maintenance access could not be checked safely.', 'clm-overseer-suite' ),
				array( 'status' => 503 )
			);
		}
	}

	/**
	 * Resolve mobile actor context from a verified mobile device row.
	 *
	 * @param array<string,mixed> $device Authenticated mobile device row.
	 * @return array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool}
	 */
	public static function mobile_actor( array $device ): array {
		$mode           = (string) ( $device['mode'] ?? '' );
		$participant_id = trim( (string) ( $device['participant_id'] ?? '' ) );
		$wp_user_id     = (int) ( $device['wp_user_id'] ?? 0 );
		$is_manager     = false;

		if ( 'admin' === $mode && $wp_user_id > 0 ) {
			$user = get_user_by( 'id', $wp_user_id );
			if ( $user instanceof \WP_User && self::is_coordinator_or_secretary_user( $user ) ) {
				$is_manager = true;
			}
		}
		if ( ! $is_manager && '' !== $participant_id && self::is_active_contact( $participant_id ) ) {
			$is_manager = true;
		}
		$can_pick = $is_manager || ( '' !== $participant_id && self::is_elder_or_ms( $participant_id ) );
		return array(
			'participantId'  => $participant_id,
			'wpUserId'       => $wp_user_id,
			'isManager'      => $is_manager,
			'canPickHelpers' => $can_pick,
		);
	}

	/**
	 * Build WordPress actor context.
	 *
	 * @return array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool}
	 */
	public static function wp_actor(): array {
		$user_id        = get_current_user_id();
		$participant_id = $user_id > 0 ? self::linked_participant_id( $user_id ) : '';
		$is_manager     = self::current_user_can_manage_wp();
		return array(
			'participantId'  => $participant_id,
			'wpUserId'       => $user_id,
			'isManager'      => $is_manager,
			'canPickHelpers' => $is_manager,
		);
	}

	/**
	 * Whether a participant has any maintenance access worth surfacing in GET /me.
	 *
	 * @param array<string,mixed> $device Authenticated mobile device row.
	 */
	public static function has_mobile_access( array $device ): bool {
		$actor = self::mobile_actor( $device );
		if ( $actor['isManager'] ) {
			return true;
		}
		if ( '' === $actor['participantId'] ) {
			return false;
		}
		return self::participant_has_assignments( $actor['participantId'] );
	}

	/**
	 * Read the participant ID linked to a WordPress account via get_var().
	 *
	 * @param int $user_id WordPress user ID.
	 * @throws \RuntimeException When the account link cannot be read safely.
	 */
	private static function linked_participant_id( int $user_id ): string {
		global $wpdb;
		Db::clear_error();
		$participant_id = $wpdb->get_var(
			$wpdb->prepare( 'SELECT participant_id FROM %i WHERE wp_user_id = %d LIMIT 1', Tables::name( 'user_links' ), $user_id )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The account link could not be read safely.' );
		}
		return is_string( $participant_id ) ? trim( $participant_id ) : '';
	}

	/**
	 * Live check: is the participant currently the active KHC or Assistant?
	 *
	 * @param string $participant_id Publisher ID.
	 */
	public static function is_active_contact( string $participant_id ): bool {
		$participant_id = trim( $participant_id );
		if ( '' === $participant_id ) {
			return false;
		}
		return in_array( $participant_id, self::active_contact_ids(), true );
	}

	/**
	 * Live check: active, non-departed publisher in an active group who is Elder or Ministerial Servant.
	 *
	 * @param string $participant_id Publisher ID.
	 * @throws \RuntimeException When qualification cannot be read safely.
	 */
	public static function is_elder_or_ms( string $participant_id ): bool {
		global $wpdb;
		$participant_id = trim( $participant_id );
		if ( '' === $participant_id ) {
			return false;
		}
		Db::clear_error();
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT p.is_elder, p.is_ministerial_servant
				 FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE p.id = %s AND p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 LIMIT 1',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				$participant_id,
				Input::today()
			),
			ARRAY_A
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Publisher qualification could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			return false;
		}
		return 1 === (int) ( $row['is_elder'] ?? 0 ) || 1 === (int) ( $row['is_ministerial_servant'] ?? 0 );
	}

	// ------------------------------------------------------------------
	// Kingdom Hall Contact & Assistant.
	// ------------------------------------------------------------------

	/**
	 * Read stored KHC and Assistant, resolving active status and display names live.
	 *
	 * @return array{khcId:?string,khcName:?string,khcActive:bool,assistantId:?string,assistantName:?string,assistantActive:bool,updatedAt:?string}
	 */
	public static function contacts(): array {
		$stored = self::read_raw_contacts();
		$ids    = array_values(
			array_filter(
				array( $stored['khcId'], $stored['assistantId'] ),
				static fn ( ?string $id ): bool => null !== $id && '' !== $id
			)
		);
		$people = self::participants_map( $ids );

		$khc_id     = $stored['khcId'];
		$khc_person = null !== $khc_id ? ( $people[ $khc_id ] ?? null ) : null;
		$khc_active = is_array( $khc_person ) && true === $khc_person['active'];

		$asst_id     = $stored['assistantId'];
		$asst_person = null !== $asst_id ? ( $people[ $asst_id ] ?? null ) : null;
		$asst_active = is_array( $asst_person ) && true === $asst_person['active'];

		return array(
			'khcId'           => $khc_id,
			'khcName'         => is_array( $khc_person ) ? $khc_person['displayName'] : null,
			'khcActive'       => $khc_active,
			'assistantId'     => $asst_id,
			'assistantName'   => is_array( $asst_person ) ? $asst_person['displayName'] : null,
			'assistantActive' => $asst_active,
			'updatedAt'       => $stored['updatedAt'],
		);
	}

	/**
	 * Return currently active KHC and Assistant participant IDs.
	 *
	 * @return list<string>
	 */
	public static function active_contact_ids(): array {
		$stored = self::read_raw_contacts();
		$ids    = array_values(
			array_unique(
				array_filter(
					array( $stored['khcId'], $stored['assistantId'] ),
					static fn ( ?string $id ): bool => null !== $id && '' !== $id
				)
			)
		);
		if ( array() === $ids ) {
			return array();
		}
		$people = self::participants_map( $ids );
		$active = array();
		foreach ( $ids as $id ) {
			if ( isset( $people[ $id ] ) && true === $people[ $id ]['active'] ) {
				$active[] = $id;
			}
		}
		return $active;
	}

	/**
	 * Save the Kingdom Hall Contact and optional Assistant (Coordinator or Secretary only).
	 *
	 * A person that is not sent stays as stored. With expectedUpdatedAt (the
	 * updatedAt the page was loaded with) a change made meanwhile is refused.
	 *
	 * @param array<string,mixed> $input Keys: khcId, assistantId, expectedUpdatedAt.
	 * @return array{khcId:?string,khcName:?string,khcActive:bool,assistantId:?string,assistantName:?string,assistantActive:bool,updatedAt:?string}
	 * @throws Domain_Error When unauthorized or invalid.
	 */
	public static function save_contacts( array $input ): array {
		if ( ! self::current_user_can_choose_contacts() ) {
			throw new Domain_Error( 'Only the Coordinator or Secretary can choose the Kingdom Hall Contact and Assistant.', 403, 'forbidden' );
		}
		$sent = array();
		foreach ( array(
			'khcId'       => 'Kingdom Hall Contact',
			'assistantId' => 'Assistant',
		) as $key => $label ) {
			if ( array_key_exists( $key, $input ) ) {
				$sent[ $key ] = null === $input[ $key ] || '' === $input[ $key ] ? null : Input::id( $input[ $key ], $label );
			}
		}
		$people = self::participants_map( array_values( array_filter( $sent ) ) );
		if ( isset( $sent['khcId'] ) && ! ( $people[ $sent['khcId'] ]['active'] ?? false ) ) {
			throw new Domain_Error( 'The selected Kingdom Hall Contact must be an active publisher.', 422, 'invalid_khc' );
		}
		if ( isset( $sent['assistantId'] ) && ! ( $people[ $sent['assistantId'] ]['active'] ?? false ) ) {
			throw new Domain_Error( 'The selected Assistant must be an active publisher.', 422, 'invalid_assistant' );
		}

		$check_version = array_key_exists( 'expectedUpdatedAt', $input );
		$expected      = $check_version ? Input::expected_updated_at( $input['expectedUpdatedAt'] ) : null;
		Db::transaction(
			static function () use ( $sent, $check_version, $expected ): bool {
				$stored = self::read_raw_contacts( true );
				if ( $check_version && $stored['updatedAt'] !== $expected ) {
					throw new Domain_Error( 'Somebody else changed the Kingdom Hall Contact or the Assistant. Reload and try again.', 409, 'stale_version' );
				}
				$next = array_merge( $stored, $sent );
				if ( null !== $next['khcId'] && $next['khcId'] === $next['assistantId'] ) {
					throw new Domain_Error( 'The Assistant must be a different publisher from the Kingdom Hall Contact.', 422, 'contacts_must_differ' );
				}
				self::write_raw_contacts( $next['khcId'], $next['assistantId'], Input::now_after( $stored['updatedAt'] ), get_current_user_id() );
				return true;
			}
		);
		Security::audit( 'maintenance.contacts_updated', 'maintenance_contacts', 'maintenanceContacts', null, 'success' );
		return self::contacts();
	}

	/**
	 * Active KHC, Assistant, Coordinator, and Secretary participant IDs for helper request alerts.
	 *
	 * @return list<string>
	 */
	public static function helper_request_recipient_ids(): array {
		$ids = self::active_contact_ids();
		try {
			$users    = get_users(
				array(
					'role__in' => array( Capabilities::ROLE_COORDINATOR, Capabilities::ROLE_SECRETARY ),
					'number'   => 200,
				)
			);
			$user_ids = array();
			foreach ( is_array( $users ) ? $users : array() as $user ) {
				if ( $user instanceof \WP_User && self::is_coordinator_or_secretary_user( $user ) ) {
					$user_ids[] = (int) $user->ID;
				}
			}
			if ( array() !== $user_ids ) {
				foreach ( User_Links::for_users( $user_ids ) as $link ) {
					$pid = trim( (string) ( $link['participantId'] ?? '' ) );
					if ( true === ( $link['active'] ?? false ) && '' !== $pid ) {
						$ids[] = $pid;
					}
				}
			}
		} catch ( \Throwable ) {
			// Fall back to active KHC/Assistant if user directory lookup fails.
			do_action( 'clm_overseer_internal_error', 'maintenance', 'helper_request_recipients_partial' );
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids, SORT_STRING );
		return $ids;
	}

	// ------------------------------------------------------------------
	// Publisher name candidates (strictly gated!).
	// ------------------------------------------------------------------

	/**
	 * Return name-only active publishers for pickers.
	 *
	 * Strictly restricted to managers OR active Elders / Ministerial Servants
	 * who are the main assignee on the given assignment (or any active
	 * assignment when $assignment_id is omitted). Every other publisher gets 403.
	 *
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 * @param string|null                                                                 $assignment_id Optional assignment scope.
	 * @return array{candidates:list<array{participantId:string,displayName:string}>}
	 * @throws Domain_Error When forbidden.
	 * @throws \RuntimeException When publishers cannot be read safely.
	 */
	public static function candidates( array $actor, ?string $assignment_id = null ): array {
		if ( ! $actor['isManager'] ) {
			if ( '' === $actor['participantId'] || ! self::is_elder_or_ms( $actor['participantId'] ) ) {
				throw new Domain_Error( 'Only elders, ministerial servants, or maintenance managers can pick publisher names.', 403, 'forbidden' );
			}
			if ( null !== $assignment_id && '' !== $assignment_id ) {
				$row = self::assignment_row( $assignment_id, false );
				if ( null === $row || (string) ( $row['main_assignee_id'] ?? '' ) !== $actor['participantId'] ) {
					throw new Domain_Error( 'You are not the main assignee on this task card.', 403, 'forbidden' );
				}
			} elseif ( ! self::participant_is_active_main_assignee( $actor['participantId'] ) ) {
				throw new Domain_Error( 'You do not have an active maintenance task assignment.', 403, 'forbidden' );
			}
		}

		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.id, p.first_name, p.last_name
				 FROM %i p
				 INNER JOIN %i g ON g.id = p.group_id AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL
				 WHERE p.active = 1 AND (p.leave_date IS NULL OR p.leave_date >= %s)
				 ORDER BY p.last_name ASC, p.first_name ASC
				 LIMIT 1000',
				Tables::name( 'participants' ),
				Tables::name( 'groups' ),
				Input::today()
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Publishers could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'participantId' => (string) $row['id'],
				'displayName'   => self::format_name( (string) ( $row['first_name'] ?? '' ), (string) ( $row['last_name'] ?? '' ) ),
			);
		}
		usort(
			$out,
			static fn ( array $a, array $b ): int => strcasecmp( $a['displayName'], $b['displayName'] )
		);
		return array( 'candidates' => $out );
	}

	// ------------------------------------------------------------------
	// Task card library and PDF import.
	// ------------------------------------------------------------------

	/**
	 * Create or update one maintenance task card.
	 *
	 * @param array<string,mixed>                                                         $input   Card fields.
	 * @param string|null                                                                 $card_id Existing card ID to update, or null to create.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor   Caller identity.
	 * @return array<string,mixed>
	 * @throws Domain_Error When invalid, not found, or stale.
	 * @throws \RuntimeException When card cannot be reloaded.
	 */
	public static function save_card( array $input, ?string $card_id, array $actor ): array {
		self::require_manager( $actor );
		global $wpdb;
		$table = Tables::name( 'maintenance_cards' );

		$title            = Input::text( $input['title'] ?? '', 200, 'Card title', true );
		$code             = self::validate_code( $input['code'] ?? '' );
		$category         = self::validate_category( (string) ( $input['category'] ?? 'general' ) );
		$frequency_months = Input::integer( $input['frequencyMonths'] ?? 12, 1, 60, 'Frequency (months)' );
		$scheduled_months = self::validate_scheduled_months( $input['scheduledMonths'] ?? array() );
		$is_high_risk     = ! empty( $input['isHighRisk'] ) ? 1 : 0;
		$reminders        = self::validate_reminders( $input['reminders'] ?? array() );
		$checklist        = self::validate_checklist( $input['checklist'] ?? array() );
		$active           = array_key_exists( 'active', $input ) ? ( ! empty( $input['active'] ) ? 1 : 0 ) : null;
		$now              = Input::now();

		if ( null === $card_id || '' === $card_id ) {
			$existing = self::card_rows( false );
			if ( count( $existing ) >= self::MAX_CARDS ) {
				throw new Domain_Error( 'Maximum number of maintenance task cards reached.', 422, 'card_limit' );
			}
			$has_cong        = array_key_exists( 'congregationId', $input ) && null !== $input['congregationId'] && '' !== $input['congregationId'];
			$congregation_id = null;
			$id              = Input::uuid();
			Db::transaction(
				static function () use ( $wpdb, $table, $id, $code, $title, $category, $frequency_months, $scheduled_months, $is_high_risk, $input, $has_cong, $reminders, $checklist, $active, $existing, $actor, $now, &$congregation_id ): bool {
					if ( '' !== $code ) {
						self::assert_code_free( self::card_rows( false, true ), $code, null );
					}
					if ( $has_cong ) {
						$congregation_id = self::validate_congregation_id( $input['congregationId'], null, self::locked_congregations() );
					}
					Db::clear_error();
					Db::assert_write(
						$wpdb->insert(
							$table,
							array(
								'id'                 => $id,
								'code'               => $code,
								'title'              => $title,
								'category'           => $category,
								'frequency_months'   => $frequency_months,
								'scheduled_months'   => implode( ',', $scheduled_months ),
								'is_high_risk'       => $is_high_risk,
								'congregation_id'    => $congregation_id,
								'reminders_json'     => wp_json_encode( $reminders, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
								'checklist_json'     => wp_json_encode( $checklist, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
								'source_media_id'    => null,
								'active'             => $active ?? 1,
								'sort_order'         => count( $existing ) + 1,
								'plan_settled_month' => self::add_months( self::current_month(), -1 ),
								'row_version'        => 1,
								'created_by'         => $actor['wpUserId'] > 0 ? $actor['wpUserId'] : null,
								'created_at'         => $now,
								'updated_at'         => $now,
							)
						),
						'Maintenance card could not be created.'
					);
					return true;
				}
			);
			Security::audit( 'maintenance.card_created', 'maintenance_card', $id, null, 'success' );
			$saved = self::card_row( $id );
			if ( null === $saved ) {
				throw new \RuntimeException( 'Maintenance card could not be reloaded.' );
			}
			return self::shape_card( $saved );
		}

		$id               = Input::id( $card_id, 'cardId' );
		$expected_version = isset( $input['rowVersion'] ) ? Input::integer( $input['rowVersion'], 1, 4294967295, 'rowVersion' ) : null;
		$has_cong         = array_key_exists( 'congregationId', $input );
		Db::transaction(
			static function () use ( $wpdb, $table, $id, $code, $title, $category, $frequency_months, $scheduled_months, $is_high_risk, $input, $has_cong, $expected_version, $reminders, $checklist, $active, $now ): bool {
				// All cards are locked before this one, so two people cannot use one code at once.
				$cards   = '' !== $code ? self::card_rows( false, true ) : array();
				$current = self::card_row( $id, true );
				if ( null === $current ) {
					throw new Domain_Error( 'Maintenance task card not found.', 404, 'card_not_found' );
				}
				if ( null !== $expected_version && (int) $current['row_version'] !== $expected_version ) {
					throw new Domain_Error( 'This task card was updated by someone else. Reload and try again.', 409, 'stale_version' );
				}
				self::assert_code_free( $cards, $code, $id );
				// An archived card stays archived unless the page says otherwise.
				$active        ??= (int) ( $current['active'] ?? 1 );
				$stored_cong     = isset( $current['congregation_id'] ) && (int) $current['congregation_id'] > 0 ? (int) $current['congregation_id'] : null;
				$congregation_id = $stored_cong;
				if ( $has_cong ) {
					$raw_cong        = $input['congregationId'];
					$congregation_id = ( null === $raw_cong || '' === $raw_cong )
						? null
						: self::validate_congregation_id( $raw_cong, $stored_cong, self::locked_congregations() );
				}
				Db::clear_error();
				Db::assert_write(
					$wpdb->update(
						$table,
						array(
							'code'               => $code,
							'title'              => $title,
							'category'           => $category,
							'frequency_months'   => $frequency_months,
							'scheduled_months'   => implode( ',', $scheduled_months ),
							'is_high_risk'       => $is_high_risk,
							'congregation_id'    => $congregation_id,
							'reminders_json'     => wp_json_encode( $reminders, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
							'checklist_json'     => wp_json_encode( $checklist, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
							'active'             => $active,
							'plan_settled_month' => self::settled_after_change( $current, $scheduled_months, $frequency_months, 1 === $active, $congregation_id ),
							'row_version'        => (int) $current['row_version'] + 1,
							'updated_at'         => $now,
						),
						array( 'id' => $id )
					),
					'Maintenance card could not be updated.'
				);
				return true;
			}
		);
		Security::audit( 'maintenance.card_updated', 'maintenance_card', $id, null, 'success' );
		$saved = self::card_row( $id );
		if ( null === $saved ) {
			throw new \RuntimeException( 'Maintenance card could not be reloaded.' );
		}
		return self::shape_card( $saved );
	}

	/**
	 * Archive or restore a maintenance task card.
	 *
	 * @param string                                                                      $card_id Card ID.
	 * @param bool                                                                        $active  True to restore, false to archive.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor   Caller identity.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When card cannot be reloaded.
	 */
	public static function set_card_active( string $card_id, bool $active, array $actor ): array {
		self::require_manager( $actor );
		global $wpdb;
		$id = Input::id( $card_id, 'cardId' );
		Db::transaction(
			static function () use ( $wpdb, $id, $active ): bool {
				$current = self::card_row( $id, true );
				if ( null === $current ) {
					throw new Domain_Error( 'Maintenance task card not found.', 404, 'card_not_found' );
				}
				Db::clear_error();
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'maintenance_cards' ),
						array(
							'active'             => $active ? 1 : 0,
							'plan_settled_month' => self::settled_after_change( $current, self::parse_months( (string) ( $current['scheduled_months'] ?? '' ) ), (int) ( $current['frequency_months'] ?? 12 ), $active, (int) ( $current['congregation_id'] ?? 0 ) ),
							'row_version'        => (int) $current['row_version'] + 1,
							'updated_at'         => Input::now(),
						),
						array( 'id' => $id )
					),
					'Maintenance card status could not be updated.'
				);
				return true;
			}
		);
		Security::audit( $active ? 'maintenance.card_restored' : 'maintenance.card_archived', 'maintenance_card', $id, null, 'success' );
		$saved = self::card_row( $id );
		if ( null === $saved ) {
			throw new \RuntimeException( 'Maintenance card could not be reloaded.' );
		}
		return self::shape_card( $saved );
	}

	/**
	 * Skip the oldest month a card is still waiting for (manager only). The card
	 * then waits for its next planned month.
	 *
	 * @param string                                                                      $card_id Card ID.
	 * @param array<string,mixed>                                                         $input   Keys: month (YYYY-MM), rowVersion.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor   Caller identity.
	 * @return array<string,mixed>
	 * @throws Domain_Error When the month is invalid or the card is not waiting for it.
	 * @throws \RuntimeException When card cannot be reloaded.
	 */
	public static function skip_month( string $card_id, array $input, array $actor ): array {
		self::require_manager( $actor );
		$id    = Input::id( $card_id, 'cardId' );
		$month = self::optional_month( $input['month'] ?? null );
		if ( null === $month ) {
			throw new Domain_Error( 'Choose the month to skip.', 422, 'invalid_month' );
		}
		$expected_version = isset( $input['rowVersion'] ) ? Input::integer( $input['rowVersion'], 1, 4294967295, 'rowVersion' ) : null;
		Db::transaction(
			static function () use ( $id, $month, $expected_version ): bool {
				global $wpdb;
				$card = self::card_row( $id, true );
				if ( null === $card ) {
					throw new Domain_Error( 'Maintenance task card not found.', 404, 'card_not_found' );
				}
				$due = self::compute_due_cards( array( $card ), self::plan_rows( $id ), self::current_month() );
				if ( array() === $due || $due[0]['dueMonth'] !== $month ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
					throw new Domain_Error( sprintf( 'This task card is not waiting for %s any more. The newest version is shown now.', self::month_words( $month ) ), 409, 'month_not_due' );
				}
				if ( null !== $expected_version && (int) $card['row_version'] !== $expected_version ) {
					throw new Domain_Error( 'This task card was changed meanwhile. The newest version is shown now.', 409, 'stale_version' );
				}
				Db::clear_error();
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'maintenance_cards' ),
						array(
							'plan_settled_month' => self::settled_through( $card, $month ),
							'skipped_months'     => self::skipped_with( $card, $month ),
							'row_version'        => (int) $card['row_version'] + 1,
							'updated_at'         => Input::now(),
						),
						array( 'id' => $id )
					),
					'The month could not be skipped.'
				);
				return true;
			}
		);
		Security::audit( 'maintenance.month_skipped', 'maintenance_card', $id, null, 'success' );
		$saved = self::card_row( $id );
		if ( null === $saved ) {
			throw new \RuntimeException( 'Maintenance card could not be reloaded.' );
		}
		return self::shape_card( $saved );
	}

	/**
	 * Batch import task cards read by the browser PDF.js importer,
	 * optionally preserving each original PDF encrypted in Private_Media.
	 *
	 * A card with targetCardId replaces that card. One with createNew is always a
	 * card of its own. Both are refused (409 card_exists) when another card has
	 * their code. With neither, import_target() decides. A PDF that can't be kept never stops its
	 * card: pdfNotice says why.
	 *
	 * @param array<string,mixed>                                                         $input Keys: cards (list).
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor Caller identity.
	 * @return array{created:int,updated:int,pdfsStored:int,pdfStorageReady:bool,pdfNotice:?string,results:list<array<string,mixed>>}
	 * @throws Domain_Error When input is invalid or limit exceeded.
	 * @throws Transaction_State_Uncertain When nobody can tell whether a card was saved.
	 * @throws \RuntimeException When a PDF can't be kept (caught internally).
	 * @throws \Throwable When a card can't be written.
	 */
	public static function import_cards_batch( array $input, array $actor ): array {
		self::require_manager( $actor );
		$items = $input['cards'] ?? null;
		if ( ! is_array( $items ) || array() === $items ) {
			throw new Domain_Error( 'No task cards were provided to import.', 422, 'empty_import' );
		}
		if ( count( $items ) > self::MAX_IMPORT_BATCH ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
			throw new Domain_Error( sprintf( 'Import at most %d task cards at a time.', self::MAX_IMPORT_BATCH ), 422, 'import_too_large' );
		}

		// The request is in memory by now: what is left is checked for each PDF when it is stored.
		$media_ready = Private_Media::maintenance_configuration( false )['enabled'];
		$pdf_notices = array();

		$created     = 0;
		$updated     = 0;
		$pdfs_stored = 0;
		$results     = array();
		$now         = Input::now();

		foreach ( $items as $idx => $raw ) {
			if ( ! is_array( $raw ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
				throw new Domain_Error( sprintf( 'Card %d is invalid.', $idx + 1 ), 422, 'invalid_card' );
			}
			$title        = Input::text( $raw['title'] ?? '', 200, 'Card title', true );
			$code         = self::validate_code( $raw['code'] ?? '' );
			$is_high_risk = ! empty( $raw['isHighRisk'] ) ? 1 : 0;
			$reminders    = self::validate_reminders( $raw['reminders'] ?? array() );
			$checklist    = self::validate_checklist( $raw['checklist'] ?? array() );

			$new_id = Input::uuid();
			/**
			 * The card it replaces, as it was when it was saved.
			 *
			 * @var array<string,mixed>|null $target
			 */
			$target = null;

			$pdf_base64 = is_string( $raw['sourcePdfBase64'] ?? null ) ? $raw['sourcePdfBase64'] : '';
			$pdf_name   = is_string( $raw['fileName'] ?? null ) && '' !== trim( $raw['fileName'] ) ? $raw['fileName'] : 'task-card.pdf';

			$pdf_done = false;
			$run      = static function ( string $pdf_bytes ) use (
				$raw,
				$new_id,
				$code,
				$title,
				$is_high_risk,
				$reminders,
				$checklist,
				$actor,
				$now,
				$pdf_name,
				&$target,
				&$pdf_done
			): bool {
				global $wpdb;
				$table = Tables::name( 'maintenance_cards' );
				// The cards as they are now, locked: somebody can have changed one since this import began.
				$cards     = self::card_rows( false, true );
				$target    = self::card_to_import_into( $raw, $cards, $code, $title );
				$is_update = null !== $target;
				$card_id   = null !== $target ? (string) $target['id'] : $new_id;
				if ( ! $is_update && count( $cards ) >= self::MAX_CARDS ) {
					throw new Domain_Error( 'Maximum number of maintenance task cards reached.', 422, 'card_limit' );
				}
				$category         = isset( $raw['category'] ) && '' !== (string) $raw['category']
					? self::validate_category( (string) $raw['category'] )
					: (string) ( $target['category'] ?? 'general' );
				$frequency_months = isset( $raw['frequencyMonths'] )
					? Input::integer( $raw['frequencyMonths'], 1, 60, 'Frequency (months)' )
					: (int) ( $target['frequency_months'] ?? 12 );
				$scheduled_months = array_key_exists( 'scheduledMonths', $raw )
					? self::validate_scheduled_months( $raw['scheduledMonths'] )
					: self::parse_months( (string) ( $target['scheduled_months'] ?? '' ) );

				$media_id = $is_update ? ( $target['source_media_id'] ?? null ) : null;
				if ( '' !== $pdf_bytes ) {
					// This also takes an earlier PDF off the card.
					$media_id = Private_Media::store_maintenance_pdf_in_transaction( $card_id, $actor['wpUserId'], $pdf_name, $pdf_bytes )['id'];
				}
				$pdf_done = true;
				if ( $is_update ) {
					Db::clear_error();
					Db::assert_write(
						$wpdb->update(
							$table,
							array(
								'code'               => '' !== $code ? $code : (string) ( $target['code'] ?? '' ),
								'title'              => $title,
								'category'           => $category,
								'frequency_months'   => $frequency_months,
								'scheduled_months'   => implode( ',', $scheduled_months ),
								'is_high_risk'       => $is_high_risk,
								'reminders_json'     => wp_json_encode( $reminders, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
								'checklist_json'     => wp_json_encode( $checklist, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
								'source_media_id'    => $media_id,
								'active'             => 1,
								'plan_settled_month' => self::settled_after_change( $target, $scheduled_months, $frequency_months, true, (int) ( $target['congregation_id'] ?? 0 ) ),
								'row_version'        => (int) $target['row_version'] + 1,
								'updated_at'         => $now,
							),
							array( 'id' => $card_id )
						),
						'Maintenance card could not be updated during import.'
					);
				} else {
					Db::clear_error();
					Db::assert_write(
						$wpdb->insert(
							$table,
							array(
								'id'                 => $card_id,
								'code'               => $code,
								'title'              => $title,
								'category'           => $category,
								'frequency_months'   => $frequency_months,
								'scheduled_months'   => implode( ',', $scheduled_months ),
								'is_high_risk'       => $is_high_risk,
								'congregation_id'    => null,
								'reminders_json'     => wp_json_encode( $reminders, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
								'checklist_json'     => wp_json_encode( $checklist, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
								'source_media_id'    => $media_id,
								'active'             => 1,
								'sort_order'         => count( $cards ) + 1,
								'plan_settled_month' => self::add_months( self::current_month(), -1 ),
								'row_version'        => 1,
								'created_by'         => $actor['wpUserId'] > 0 ? $actor['wpUserId'] : null,
								'created_at'         => $now,
								'updated_at'         => $now,
							)
						),
						'Maintenance card could not be created during import.'
					);
				}
				return true;
			};

			$pdf_saved   = false;
			$pdf_problem = null;
			if ( '' !== $pdf_base64 ) {
				try {
					if ( ! $media_ready ) {
						throw new \RuntimeException( 'media-storage-not-ready' );
					}
					$pdf_bytes = self::decode_pdf_base64( $pdf_base64 );
					self::with_pdf_file( static fn (): bool => $run( $pdf_bytes ) );
					$pdf_saved = true;
				} catch ( Transaction_State_Uncertain $error ) {
					throw $error;
				} catch ( \Throwable $error ) {
					if ( $pdf_done ) {
						// The PDF was fine: the card itself could not be written.
						throw $error;
					}
					$pdf_problem = self::pdf_problem( $error );
				}
			}
			if ( ! $pdf_saved ) {
				Db::transaction( static fn (): bool => $run( '' ) );
			}

			$is_update = is_array( $target );
			if ( null !== $pdf_problem ) {
				$kept          = $is_update && '' !== (string) ( $target['source_media_id'] ?? '' ) ? ' The earlier PDF stays with the card.' : '';
				$pdf_notices[] = sprintf( '“%1$s” was saved without its PDF: %2$s%3$s', $title, $pdf_problem, $kept );
			}
			if ( $is_update ) {
				++$updated;
			} else {
				++$created;
			}
			if ( $pdf_saved ) {
				++$pdfs_stored;
			}
			$results[] = array(
				'cardId'    => $is_update ? (string) $target['id'] : $new_id,
				'title'     => $title,
				'action'    => $is_update ? 'updated' : 'created',
				'pdfStored' => $pdf_saved,
			);
		}

		Security::audit(
			'maintenance.cards_imported',
			'maintenance_card',
			'batch',
			null,
			'success',
			array(
				'created'    => $created,
				'updated'    => $updated,
				'pdfsStored' => $pdfs_stored,
			)
		);

		return array(
			'created'         => $created,
			'updated'         => $updated,
			'pdfsStored'      => $pdfs_stored,
			'pdfStorageReady' => $media_ready,
			'pdfNotice'       => array() !== $pdf_notices ? implode( ' ', $pdf_notices ) : null,
			'results'         => $results,
		);
	}

	/**
	 * The card that an imported one replaces, or null for a new card.
	 *
	 * @param array<string,mixed>       $raw   The imported card.
	 * @param list<array<string,mixed>> $cards All card rows, locked, active ones first.
	 * @param string                    $code  Its normalized code, or ''.
	 * @param string                    $title Its title.
	 * @return array<string,mixed>|null
	 * @throws Domain_Error When the chosen card is gone, or another card has the code.
	 */
	private static function card_to_import_into( array $raw, array $cards, string $code, string $title ): ?array {
		if ( ! empty( $raw['targetCardId'] ) ) {
			$target_id = Input::id( $raw['targetCardId'], 'targetCardId' );
			$target    = array_column( $cards, null, 'id' )[ $target_id ] ?? null;
			if ( null === $target ) {
				throw new Domain_Error( 'Selected target card was not found.', 404, 'card_not_found' );
			}
			self::assert_code_free( $cards, $code, $target_id, true );
			return $target;
		}
		if ( ! empty( $raw['createNew'] ) ) {
			self::assert_code_free( $cards, $code, null, true );
			return null;
		}
		return self::import_target( $cards, $code, $title );
	}

	/**
	 * Run a transaction that stores a task card's PDF, under the lock for files,
	 * and keep the private folder the same as the database.
	 *
	 * @param callable $work What to do inside the transaction.
	 * @throws \Throwable Whatever $work throws, after the folder was put right.
	 */
	private static function with_pdf_file( callable $work ): void {
		Private_Media::with_site_storage_lock(
			static function () use ( $work ): void {
				try {
					Db::transaction( $work );
				} catch ( Transaction_State_Uncertain $error ) {
					Private_Media::leave_filesystem_changes();
					throw $error;
				} catch ( \Throwable $error ) {
					Private_Media::rollback_filesystem_changes();
					throw $error;
				}
				Private_Media::commit_filesystem_changes();
			}
		);
	}

	/**
	 * Why a task card's PDF could not be kept, in plain words.
	 *
	 * @param \Throwable $error What stopped it.
	 */
	private static function pdf_problem( \Throwable $error ): string {
		return match ( $error->getMessage() ) {
			'media-storage-not-ready'      => 'this site can’t keep PDFs yet.',
			'media-type-invalid', 'media-extension-invalid', 'media-signature-invalid', 'media-name-invalid' => 'the file is damaged or is not a PDF.',
			'media-size-invalid'           => 'it is larger than 4 MB.',
			'media-memory-insufficient'    => 'this site has too little memory for a PDF this large.',
			'media-quota-exceeded'         => 'the space for the PDFs of task cards is full.',
			'media-quota-lock-unavailable' => 'another file was being saved. Import it again in a moment to add the PDF.',
			default                        => 'the file could not be stored. Import it again later to add the PDF.',
		};
	}

	/**
	 * The card an imported one updates: the one with the same code. Only when one
	 * of the two has no code does the same title count.
	 *
	 * @param array<array<string,mixed>> $cards Card rows, active ones first.
	 * @param string                     $code  Normalized code of the imported card, or ''.
	 * @param string                     $title Title of the imported card.
	 * @return array<string,mixed>|null
	 */
	private static function import_target( array $cards, string $code, string $title ): ?array {
		$by_title = null;
		$wanted   = self::normalize_title( $title );
		foreach ( $cards as $card ) {
			$card_code = self::normalize_code( (string) ( $card['code'] ?? '' ) );
			if ( '' !== $code && $card_code === $code ) {
				return $card;
			}
			if ( null === $by_title && '' !== $wanted && ( '' === $code || '' === $card_code ) && self::normalize_title( (string) ( $card['title'] ?? '' ) ) === $wanted ) {
				$by_title = $card;
			}
		}
		return $by_title;
	}

	/**
	 * Refuse a code that another card has, also an archived one or one of another congregation.
	 *
	 * @param array<array<string,mixed>> $cards     All card rows.
	 * @param string                     $code      Normalized code, or '' for none.
	 * @param string|null                $card_id   The card that gets the code, or null for a new one.
	 * @param bool                       $importing Whether the page can offer to replace the other card.
	 * @throws Domain_Error When the code is taken.
	 */
	private static function assert_code_free( array $cards, string $code, ?string $card_id, bool $importing = false ): void {
		$others = array_filter( $cards, static fn ( array $card ): bool => (string) $card['id'] !== $card_id );
		$taken  = '' !== $code ? self::import_target( $others, $code, '' ) : null;
		if ( null !== $taken ) {
			if ( ! $importing ) {
				throw new Domain_Error( 'Another card already has this code. Change the code.', 409, 'card_exists' );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
			throw new Domain_Error( sprintf( 'There is already a task card with the code %1$s: “%2$s”. Choose to replace it, or change the code.', $code, (string) $taken['title'] ), 409, 'card_exists' );
		}
	}

	/**
	 * Read the encrypted original PDF for a task card with live permission checks.
	 *
	 * @param string                                                                      $card_id Card ID.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor   Caller identity.
	 * @return array{mime:string,filename:string,bytes:string}
	 * @throws Domain_Error When forbidden or PDF unavailable.
	 */
	public static function read_card_pdf( string $card_id, array $actor ): array {
		$id   = Input::id( $card_id, 'cardId' );
		$card = self::card_row( $id );
		if ( null === $card ) {
			throw new Domain_Error( 'Maintenance task card not found.', 404, 'card_not_found' );
		}
		if ( ! $actor['isManager'] && ! self::participant_assigned_to_card( $actor['participantId'], $id ) ) {
			throw new Domain_Error( 'You do not have access to this task card PDF.', 403, 'forbidden' );
		}
		$media_id = trim( (string) ( $card['source_media_id'] ?? '' ) );
		if ( '' === $media_id ) {
			throw new Domain_Error( 'No original PDF is stored for this task card.', 404, 'pdf_not_found' );
		}
		try {
			$file = Private_Media::read_maintenance_pdf( $id, $media_id );
		} catch ( \RuntimeException ) {
			throw new Domain_Error( 'The original PDF is currently unavailable.', 404, 'pdf_unavailable' );
		}
		return array(
			'mime'     => 'application/pdf',
			'filename' => $file['fileName'],
			'bytes'    => $file['bytes'],
		);
	}

	// ------------------------------------------------------------------
	// Assignments, collaborative checklist, completion, recording.
	// ------------------------------------------------------------------

	/**
	 * Create a maintenance task card assignment, snapshotting reminders and checklist.
	 *
	 * @param array<string,mixed>                                                         $input Assignment fields.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor Caller identity.
	 * @return array<string,mixed>
	 * @throws Domain_Error When card or assignees are invalid.
	 */
	public static function create_assignment( array $input, array $actor ): array {
		self::require_manager( $actor );
		global $wpdb;

		$card_id    = Input::id( $input['cardId'] ?? '', 'cardId' );
		$has_cong   = array_key_exists( 'congregationId', $input ) && null !== $input['congregationId'] && '' !== $input['congregationId'];
		$main_id    = '';
		$helper_ids = array();
		if ( ! $has_cong ) {
			$main_id    = Input::id( $input['mainAssigneeId'] ?? '', 'mainAssigneeId' );
			$helper_ids = self::validate_helper_ids( $input['helperIds'] ?? array(), $main_id );
			$people     = self::participants_map( array_merge( array( $main_id ), $helper_ids ) );
			if ( ! ( $people[ $main_id ]['active'] ?? false ) ) {
				throw new Domain_Error( 'The main assignee must be an active publisher.', 422, 'invalid_assignee' );
			}
			foreach ( $helper_ids as $hid ) {
				if ( ! ( $people[ $hid ]['active'] ?? false ) ) {
					throw new Domain_Error( 'All team helpers must be active publishers.', 422, 'invalid_helper' );
				}
			}
		}

		$due_date        = self::optional_date( $input['dueDate'] ?? null, 'Due date' );
		$scheduled_month = self::optional_month( $input['scheduledMonth'] ?? null );
		if ( null === $scheduled_month && null !== $due_date ) {
			$scheduled_month = substr( $due_date, 0, 7 );
		}
		if ( null === $scheduled_month ) {
			$scheduled_month = current_datetime()->format( 'Y-m' );
		}
		$note = Input::textarea( $input['instructionsNote'] ?? '', self::MAX_INSTRUCTIONS_CHARS, 'Instructions note' );

		$id              = Input::uuid();
		$now             = Input::now();
		$encrypted_note  = '' !== $note ? Crypto::encrypt( $note, self::INSTRUCTIONS_PURPOSE, $id, null ) : null;
		$congregation_id = null;
		$card_title      = '';

		Db::transaction(
			static function () use ( $wpdb, $id, $card_id, $main_id, $helper_ids, $due_date, $scheduled_month, $encrypted_note, $actor, $now, $input, $has_cong, &$congregation_id, &$card_title ): bool {
				// The card is locked first, so two managers cannot give it out at once.
				$card = self::card_row( $card_id, true );
				if ( null === $card ) {
					throw new Domain_Error( 'Maintenance task card not found.', 404, 'card_not_found' );
				}
				if ( 1 !== (int) ( $card['active'] ?? 1 ) ) {
					throw new Domain_Error( 'This task card is archived. Restore it before you give it to somebody.', 409, 'card_archived' );
				}
				self::assert_month_free( $card_id, $scheduled_month, $actor );
				$snapshot   = array(
					'code'            => (string) ( $card['code'] ?? '' ),
					'title'           => (string) ( $card['title'] ?? '' ),
					'category'        => (string) ( $card['category'] ?? 'general' ),
					'frequencyMonths' => (int) ( $card['frequency_months'] ?? 12 ),
					'isHighRisk'      => 1 === (int) ( $card['is_high_risk'] ?? 0 ),
					'reminders'       => self::decode_json_list( $card['reminders_json'] ?? null ),
					'checklist'       => self::ensure_checklist_ids( self::decode_json_list( $card['checklist_json'] ?? null ) ),
				);
				$card_title = $snapshot['title'];
				if ( $has_cong ) {
					$congregation_id = self::validate_congregation_id( $input['congregationId'], null, self::locked_congregations() );
				}
				Db::clear_error();
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'maintenance_assignments' ),
						array(
							'id'                          => $id,
							'card_id'                     => $card_id,
							'card_snapshot_json'          => wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
							'main_assignee_id'            => $main_id,
							'congregation_id'             => $congregation_id,
							'helper_ids_json'             => wp_json_encode( $helper_ids, JSON_THROW_ON_ERROR ),
							'due_date'                    => $due_date,
							'scheduled_month'             => $scheduled_month,
							'instructions_note'           => $encrypted_note,
							'status'                      => self::STATUS_ASSIGNED,
							'checklist_state_json'        => '{}',
							'completed_date'              => null,
							'duration_minutes'            => null,
							'volunteer_count'             => null,
							'repair_notes'                => null,
							'completed_by_participant_id' => null,
							'completed_at'                => null,
							'recorded_by'                 => null,
							'recorded_by_participant_id'  => null,
							'recorded_at'                 => null,
							'row_version'                 => 1,
							'created_by'                  => $actor['wpUserId'] > 0 ? $actor['wpUserId'] : null,
							'created_by_participant_id'   => '' !== $actor['participantId'] ? $actor['participantId'] : null,
							'created_at'                  => $now,
							'updated_at'                  => $now,
						)
					),
					'Maintenance assignment could not be created.'
				);
				return true;
			}
		);

		Security::audit( 'maintenance.assignment_created', 'maintenance_assignment', $id, null, 'success' );
		if ( null === $congregation_id && '' !== $main_id ) {
			Db::after_commit(
				static fn () => Notifications::record_maintenance_assigned(
					array(
						'assignmentId' => $id,
						'recipientIds' => array( $main_id ),
						'cardTitle'    => $card_title,
						'dueDate'      => $due_date,
						'role'         => 'main',
					)
				)
			);
			if ( array() !== $helper_ids ) {
				Db::after_commit(
					static fn () => Notifications::record_maintenance_assigned(
						array(
							'assignmentId' => $id,
							'recipientIds' => $helper_ids,
							'cardTitle'    => $card_title,
							'dueDate'      => $due_date,
							'role'         => 'helper',
						)
					)
				);
			}
		}

		return self::shaped_assignment_by_id( $id, $actor );
	}

	/**
	 * Refuse a month for which somebody already has the card. What a former publisher still had is cancelled.
	 *
	 * @param string                                                                      $card_id Card ID, locked by the caller.
	 * @param string                                                                      $month   YYYY-MM.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor   Caller identity.
	 * @param string                                                                      $own_id  The assignment that is changed, or ''.
	 * @throws Domain_Error When somebody already has the card for this month.
	 */
	private static function assert_month_free( string $card_id, string $month, array $actor, string $own_id = '' ): void {
		foreach ( self::open_rows( self::plan_rows( $card_id ) ) as $open ) {
			if ( (string) $open['id'] === $own_id ) {
				continue;
			}
			if ( null === $open['holder'] ) {
				// Whoever had it is no longer a current publisher, so this one takes its place.
				self::release_assignment( (string) $open['id'], $actor );
			} elseif ( $open['month'] === $month ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
				throw new Domain_Error( sprintf( '%s already has this task card for %s. Reload, and change or cancel that assignment instead.', $open['holder'], self::month_words( $month ) ), 409, 'already_assigned' );
			}
		}
	}

	/**
	 * The month an assignment is for: its planned month, else that of its due date, else when it was given out.
	 *
	 * @param array<string,mixed> $row Assignment row.
	 */
	private static function assignment_month( array $row ): string {
		$from = array_filter( array( $row['scheduled_month'] ?? '', $row['due_date'] ?? '', $row['created_at'] ?? '' ) );
		return substr( (string) current( $from ), 0, 7 );
	}

	/**
	 * Update team, responsible congregation, due date, scheduled month, or instructions on an assignment (manager only).
	 *
	 * @param string                                                                      $assignment_id Assignment ID.
	 * @param array<string,mixed>                                                         $input         Updated fields.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 * @return array<string,mixed>
	 */
	public static function update_assignment( string $assignment_id, array $input, array $actor ): array {
		self::require_manager( $actor );
		$id = Input::id( $assignment_id, 'assignmentId' );

		$notify_main    = null;
		$notify_helpers = array();
		$removed        = array();
		$card_title     = '';
		$due_date       = null;
		$done           = false;
		// Read before the transaction: what it reads must be as new as its lock on the card.
		$card_id = (string) ( self::assignment_row( $id, false )['card_id'] ?? '' );

		Db::transaction(
			static function () use ( $id, $card_id, $input, $actor, &$notify_main, &$notify_helpers, &$removed, &$card_title, &$due_date, &$done ): bool {
				global $wpdb;
				// The card is locked first, as when it is given out, so two people cannot get one month at once.
				self::card_row( $card_id, true );
				$row = self::assignment_row( $id, true );
				if ( null === $row ) {
					throw new Domain_Error( 'Maintenance assignment not found.', 404, 'assignment_not_found' );
				}
				self::assert_row_version( $row, $input );
				$status = (string) ( $row['status'] ?? self::STATUS_ASSIGNED );
				if ( self::STATUS_RECORDED === $status || self::STATUS_CANCELLED === $status ) {
					throw new Domain_Error( 'Recorded or cancelled assignments cannot be edited.', 409, 'assignment_locked' );
				}
				$done        = self::is_done( $row );
				$old_cong    = isset( $row['congregation_id'] ) && (int) $row['congregation_id'] > 0 ? (int) $row['congregation_id'] : null;
				$old_main    = (string) ( $row['main_assignee_id'] ?? '' );
				$old_helpers = self::string_list( self::decode_json_list( $row['helper_ids_json'] ?? null ) );

				$next_cong = $old_cong;
				if ( array_key_exists( 'congregationId', $input ) ) {
					$raw_cong  = $input['congregationId'];
					$next_cong = ( null === $raw_cong || '' === $raw_cong )
						? null
						: self::validate_congregation_id( $raw_cong, $old_cong, self::locked_congregations() );
				}

				if ( null !== $next_cong ) {
					$main_id    = '';
					$helper_ids = array();
				} else {
					$main_id    = array_key_exists( 'mainAssigneeId', $input )
						? Input::id( $input['mainAssigneeId'], 'mainAssigneeId' )
						: $old_main;
					$helper_ids = array_key_exists( 'helperIds', $input )
						? self::validate_helper_ids( $input['helperIds'], $main_id )
						: array_values( array_diff( $old_helpers, array( $main_id ) ) );

					$people = self::participants_map( array_merge( array( $main_id ), $helper_ids ) );
					if ( ! ( $people[ $main_id ]['active'] ?? false ) ) {
						throw new Domain_Error( 'The main assignee must be an active publisher.', 422, 'invalid_assignee' );
					}
					foreach ( $helper_ids as $hid ) {
						if ( ! ( $people[ $hid ]['active'] ?? false ) ) {
							throw new Domain_Error( 'All team helpers must be active publishers.', 422, 'invalid_helper' );
						}
					}
				}

				$due_date        = array_key_exists( 'dueDate', $input )
					? self::optional_date( $input['dueDate'], 'Due date' )
					: ( is_string( $row['due_date'] ?? null ) && '' !== $row['due_date'] ? (string) $row['due_date'] : null );
				$scheduled_month = array_key_exists( 'scheduledMonth', $input )
					? self::optional_month( $input['scheduledMonth'] )
					: ( is_string( $row['scheduled_month'] ?? null ) ? (string) $row['scheduled_month'] : null );
				$month           = self::assignment_month(
					array(
						'scheduled_month' => $scheduled_month,
						'due_date'        => $due_date,
					) + $row
				);
				if ( self::assignment_month( $row ) !== $month ) {
					self::assert_month_free( $card_id, $month, $actor, $id );
				}
				$encrypted_note = $row['instructions_note'] ?? null;
				if ( array_key_exists( 'instructionsNote', $input ) ) {
					$note           = Input::textarea( $input['instructionsNote'], self::MAX_INSTRUCTIONS_CHARS, 'Instructions note' );
					$encrypted_note = '' !== $note ? Crypto::encrypt( $note, self::INSTRUCTIONS_PURPOSE, $id, null ) : null;
				}

				$snapshot   = self::decode_json_assoc( $row['card_snapshot_json'] ?? null );
				$card_title = (string) ( $snapshot['title'] ?? 'Task card' );
				if ( null === $next_cong && '' !== $main_id && $main_id !== $old_main ) {
					$notify_main = $main_id;
				}
				$notify_helpers = null === $next_cong
					? array_values( array_diff( $helper_ids, $old_helpers, array( $main_id ) ) )
					: array();
				$removed        = array_values( array_unique( array_diff( array( $old_main, ...$old_helpers ), array( '', $main_id ), $helper_ids ) ) );

				Db::clear_error();
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'maintenance_assignments' ),
						array(
							'main_assignee_id'  => $main_id,
							'congregation_id'   => $next_cong,
							'helper_ids_json'   => wp_json_encode( $helper_ids, JSON_THROW_ON_ERROR ),
							'due_date'          => $due_date,
							'scheduled_month'   => $scheduled_month,
							'instructions_note' => $encrypted_note,
							'row_version'       => (int) $row['row_version'] + 1,
							'updated_at'        => Input::now(),
						),
						array( 'id' => $id )
					),
					'Maintenance assignment could not be updated.'
				);
				if ( null !== $next_cong ) {
					// Another congregation chooses its own team.
					self::close_open_requests( $id, $actor );
				}
				return true;
			}
		);

		Security::audit( 'maintenance.assignment_updated', 'maintenance_assignment', $id, null, 'success' );
		// What the Inbox said before goes first, so that it never names two roles for one person.
		$changed = array_values( array_filter( array( ...$removed, $notify_main, ...$notify_helpers ), 'is_string' ) );
		if ( array() !== $changed ) {
			Db::after_commit( static fn () => Notifications::retire_maintenance_assigned( $id, $changed ) );
		}
		if ( $done ) {
			// Nobody has to do anything for it any more.
			return self::shaped_assignment_by_id( $id, $actor );
		}
		if ( array() !== $removed ) {
			Db::after_commit(
				static fn () => Notifications::record_maintenance_removed(
					array(
						'recipientIds' => self::current_people( array_values( array_diff( $removed, array( $actor['participantId'] ) ) ) ),
						'cardTitle'    => $card_title,
						'dueDate'      => $due_date,
					)
				)
			);
		}
		if ( null !== $notify_main ) {
			Db::after_commit(
				static fn () => Notifications::record_maintenance_assigned(
					array(
						'assignmentId' => $id,
						'recipientIds' => array( $notify_main ),
						'cardTitle'    => $card_title,
						'dueDate'      => $due_date,
						'role'         => 'main',
					)
				)
			);
		}
		if ( array() !== $notify_helpers ) {
			Db::after_commit(
				static fn () => Notifications::record_maintenance_assigned(
					array(
						'assignmentId' => $id,
						'recipientIds' => $notify_helpers,
						'cardTitle'    => $card_title,
						'dueDate'      => $due_date,
						'role'         => 'helper',
					)
				)
			);
		}
		return self::shaped_assignment_by_id( $id, $actor );
	}

	/**
	 * Tick, mark N/A, or clear a single checklist item with a locked per-item merge
	 * so concurrent updates from team members never overwrite each other.
	 *
	 * @param string                                                                      $assignment_id Assignment ID.
	 * @param array<string,mixed>                                                         $input         Keys: itemId, status ('done'|'na'|'').
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 * @return array<string,mixed>
	 * @throws Domain_Error When assignment or item is invalid or locked.
	 */
	public static function update_checklist_item( string $assignment_id, array $input, array $actor ): array {
		$id      = Input::id( $assignment_id, 'assignmentId' );
		$item_id = Input::text( $input['itemId'] ?? '', 64, 'Checklist item', true );
		$status  = trim( (string) ( $input['status'] ?? '' ) );
		if ( ! in_array( $status, array( 'done', 'na', '' ), true ) ) {
			throw new Domain_Error( 'Checklist item status must be done, na, or empty.', 422, 'invalid_status' );
		}

		Db::transaction(
			static function () use ( $id, $item_id, $status, $actor ): bool {
				global $wpdb;
				$row = self::assignment_row( $id, true );
				if ( null === $row ) {
					throw new Domain_Error( 'Maintenance assignment not found.', 404, 'assignment_not_found' );
				}
				self::require_assignment_member( $row, $actor );
				$current_status = (string) ( $row['status'] ?? self::STATUS_ASSIGNED );
				if ( self::STATUS_RECORDED === $current_status || self::STATUS_CANCELLED === $current_status ) {
					throw new Domain_Error( 'This assignment is closed and can no longer be ticked.', 409, 'assignment_locked' );
				}
				if ( self::STATUS_COMPLETED === $current_status && ! $actor['isManager'] ) {
					throw new Domain_Error( 'This task card was reported as done, so its ticks can’t be changed any more. Ask the Kingdom Hall Contact if something is wrong.', 409, 'assignment_completed' );
				}

				$snapshot = self::decode_json_assoc( $row['card_snapshot_json'] ?? null );
				$valid_id = false;
				foreach ( is_array( $snapshot['checklist'] ?? null ) ? $snapshot['checklist'] : array() as $section ) {
					if ( ! is_array( $section ) ) {
						continue;
					}
					foreach ( is_array( $section['items'] ?? null ) ? $section['items'] : array() as $item ) {
						if ( is_array( $item ) && (string) ( $item['id'] ?? '' ) === $item_id ) {
							$valid_id = true;
							break 2;
						}
					}
				}
				if ( ! $valid_id ) {
					throw new Domain_Error( 'Checklist item not found on this task card.', 422, 'invalid_item' );
				}

				$state = self::decode_json_assoc( $row['checklist_state_json'] ?? null );
				$now   = Input::now();
				if ( '' === $status ) {
					unset( $state[ $item_id ] );
				} else {
					$state[ $item_id ] = array(
						'status'        => $status,
						'updatedAt'     => $now,
						'participantId' => $actor['participantId'],
					);
				}

				$next_status = $current_status;
				if ( self::STATUS_ASSIGNED === $current_status && array() !== $state ) {
					$next_status = self::STATUS_IN_PROGRESS;
				}
				$encoded_state = array() === $state
					? '{}'
					: wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );

				Db::clear_error();
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'maintenance_assignments' ),
						array(
							'checklist_state_json' => $encoded_state,
							'status'               => $next_status,
							'row_version'          => (int) $row['row_version'] + 1,
							'updated_at'           => $now,
						),
						array( 'id' => $id )
					),
					'Checklist update could not be saved.'
				);
				return true;
			}
		);

		return self::shaped_assignment_by_id( $id, $actor );
	}

	/**
	 * Submit final task completion (main assignee or manager ONLY — helpers get 403).
	 * What became of the card is checked before its rowVersion, so the answer says
	 * that it was cancelled, or that somebody else completed it already.
	 *
	 * @param string                                                                      $assignment_id Assignment ID.
	 * @param array<string,mixed>                                                         $input         Completion fields.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 * @return array<string,mixed>
	 * @throws Domain_Error When forbidden, closed, or invalid.
	 */
	public static function submit_completion( string $assignment_id, array $input, array $actor ): array {
		$id             = Input::id( $assignment_id, 'assignmentId' );
		$completed_date = self::required_date( $input['completedDate'] ?? '', 'Completed date' );
		if ( $completed_date > Input::today() ) {
			throw new Domain_Error( 'The completed date can’t be in the future.', 422, 'completed_in_future' );
		}
		$duration     = isset( $input['durationMinutes'] ) && '' !== $input['durationMinutes']
			? Input::integer( $input['durationMinutes'], 1, self::MAX_DURATION_MINUTES, 'Time to complete (minutes)' )
			: null;
		$volunteers   = isset( $input['volunteerCount'] ) && '' !== $input['volunteerCount']
			? Input::integer( $input['volunteerCount'], 1, self::MAX_VOLUNTEERS, 'Number of volunteers' )
			: null;
		$repair_notes = Input::textarea( $input['repairNotes'] ?? '', self::MAX_NOTE_CHARS, 'Notes and repairs still needed' );

		$card_title = '';
		Db::transaction(
			static function () use ( $id, $input, $completed_date, $duration, $volunteers, $repair_notes, $actor, &$card_title ): bool {
				global $wpdb;
				$row = self::assignment_row( $id, true );
				if ( null === $row ) {
					throw new Domain_Error( 'Maintenance assignment not found.', 404, 'assignment_not_found' );
				}
				if ( ! $actor['isManager'] && ( '' === $actor['participantId'] || (string) ( $row['main_assignee_id'] ?? '' ) !== $actor['participantId'] ) ) {
					throw new Domain_Error( 'Only the main assignee or a maintenance manager can submit final completion.', 403, 'forbidden' );
				}
				$current_status = (string) ( $row['status'] ?? self::STATUS_ASSIGNED );
				self::assert_not_closed( $current_status );
				$completed_by = (string) ( $row['completed_by_participant_id'] ?? '' );
				if ( self::STATUS_COMPLETED === $current_status && ! self::sent_newest_version( $row, $input ) && ( '' === $completed_by || $completed_by !== $actor['participantId'] ) ) {
					throw new Domain_Error( 'Somebody else already reported this task card as done. The newest version is shown now.', 409, 'assignment_completed' );
				}
				self::assert_row_version( $row, $input, true );
				$snapshot   = self::decode_json_assoc( $row['card_snapshot_json'] ?? null );
				$card_title = (string) ( $snapshot['title'] ?? 'Task card' );
				$now        = Input::now();
				$enc_notes  = '' !== $repair_notes ? Crypto::encrypt( $repair_notes, self::REPAIR_NOTES_PURPOSE, $id, null ) : null;

				Db::clear_error();
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'maintenance_assignments' ),
						array(
							'status'                      => self::STATUS_COMPLETED,
							'completed_date'              => $completed_date,
							'duration_minutes'            => $duration,
							'volunteer_count'             => $volunteers,
							'repair_notes'                => $enc_notes,
							'completed_by_participant_id' => '' !== $actor['participantId'] ? $actor['participantId'] : null,
							'completed_at'                => $now,
							'row_version'                 => (int) $row['row_version'] + 1,
							'updated_at'                  => $now,
						),
						array( 'id' => $id )
					),
					'Task card completion could not be saved.'
				);
				self::close_open_requests( $id, $actor );
				return true;
			}
		);

		Security::audit( 'maintenance.assignment_completed', 'maintenance_assignment', $id, null, 'success' );
		$who_id   = $actor['participantId'];
		$who_name = '';
		if ( '' !== $who_id ) {
			$map      = self::participants_map( array( $who_id ) );
			$who_name = (string) ( $map[ $who_id ]['displayName'] ?? '' );
		}
		Db::after_commit(
			static function () use ( $id, $who_id, $who_name, $card_title, $completed_date ): void {
				Notifications::record_maintenance_completed(
					array(
						'assignmentId'  => $id,
						'participantId' => $who_id,
						'name'          => $who_name,
						'cardTitle'     => $card_title,
						'completedDate' => $completed_date,
					),
					static fn (): array => self::active_contact_ids()
				);
			}
		);

		return self::shaped_assignment_by_id( $id, $actor );
	}

	/**
	 * Mark a completed task card as recorded in the portal (manager only).
	 *
	 * @param string                                                                      $assignment_id Assignment ID.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 * @return array<string,mixed>
	 */
	public static function mark_recorded( string $assignment_id, array $actor ): array {
		self::require_manager( $actor );
		$id = Input::id( $assignment_id, 'assignmentId' );
		Db::transaction(
			static function () use ( $id, $actor ): bool {
				global $wpdb;
				$row = self::assignment_row( $id, true );
				if ( null === $row ) {
					throw new Domain_Error( 'Maintenance assignment not found.', 404, 'assignment_not_found' );
				}
				if ( self::STATUS_COMPLETED !== (string) ( $row['status'] ?? '' ) ) {
					throw new Domain_Error( 'Only completed task cards can be marked as recorded.', 409, 'not_completed' );
				}
				$now = Input::now();
				Db::clear_error();
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'maintenance_assignments' ),
						array(
							'status'                     => self::STATUS_RECORDED,
							'recorded_by'                => $actor['wpUserId'] > 0 ? $actor['wpUserId'] : null,
							'recorded_by_participant_id' => '' !== $actor['participantId'] ? $actor['participantId'] : null,
							'recorded_at'                => $now,
							'row_version'                => (int) $row['row_version'] + 1,
							'updated_at'                 => $now,
						),
						array( 'id' => $id )
					),
					'Could not mark assignment as recorded.'
				);
				return true;
			}
		);
		Security::audit( 'maintenance.assignment_recorded', 'maintenance_assignment', $id, null, 'success' );
		return self::shaped_assignment_by_id( $id, $actor );
	}

	/**
	 * Cancel a maintenance assignment (manager only). One that is reported done is
	 * cancelled only with the rowVersion of a page that shows that.
	 *
	 * @param string                                                                      $assignment_id Assignment ID.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 * @param array<string,mixed>                                                         $input         Keys: rowVersion.
	 * @return array<string,mixed>
	 */
	public static function cancel_assignment( string $assignment_id, array $actor, array $input = array() ): array {
		self::require_manager( $actor );
		$id = Input::id( $assignment_id, 'assignmentId' );
		Db::transaction(
			static function () use ( $id, $actor, $input ): bool {
				$row = self::assignment_row( $id, true );
				if ( null === $row ) {
					throw new Domain_Error( 'Maintenance assignment not found.', 404, 'assignment_not_found' );
				}
				$status = (string) ( $row['status'] ?? '' );
				self::assert_not_closed( $status );
				if ( self::STATUS_COMPLETED === $status && ! self::sent_newest_version( $row, $input ) ) {
					throw new Domain_Error( 'This task card was reported as done meanwhile. The newest version is shown now.', 409, 'assignment_completed' );
				}
				self::assert_row_version( $row, $input, true );
				self::write_cancelled( $row, $actor );
				return true;
			}
		);
		Security::audit( 'maintenance.assignment_cancelled', 'maintenance_assignment', $id, null, 'success' );
		return self::shaped_assignment_by_id( $id, $actor );
	}

	/**
	 * Refuse a change to an assignment that is cancelled or recorded in the portal.
	 *
	 * @param string $status Stored status.
	 * @throws Domain_Error When it is closed.
	 */
	private static function assert_not_closed( string $status ): void {
		if ( self::STATUS_CANCELLED === $status ) {
			throw new Domain_Error( 'This assignment was already cancelled. The newest version is shown now.', 409, 'assignment_cancelled' );
		}
		if ( self::STATUS_RECORDED === $status ) {
			throw new Domain_Error( 'This task card was already recorded in the portal, so it can’t be changed any more. The newest version is shown now.', 409, 'assignment_locked' );
		}
	}

	/**
	 * Whether a request comes from a page that shows the assignment as it is now.
	 *
	 * @param array<string,mixed> $row   Locked assignment row.
	 * @param array<string,mixed> $input Request with an optional rowVersion.
	 */
	private static function sent_newest_version( array $row, array $input ): bool {
		return isset( $input['rowVersion'] ) && Input::integer( $input['rowVersion'], 1, 4294967295, 'rowVersion' ) === (int) $row['row_version'];
	}

	/**
	 * Refuse a change made on a page that shows an older state of the assignment.
	 *
	 * @param array<string,mixed> $row       Locked assignment row.
	 * @param array<string,mixed> $input     Request with an optional rowVersion.
	 * @param bool                $refreshes Whether the page reads the assignment again by itself after a refusal.
	 * @throws Domain_Error When the assignment was changed meanwhile.
	 */
	private static function assert_row_version( array $row, array $input, bool $refreshes = false ): void {
		if ( ! isset( $input['rowVersion'] ) || self::sent_newest_version( $row, $input ) ) {
			return;
		}
		if ( $refreshes ) {
			throw new Domain_Error( 'This task card was changed meanwhile. The newest version is shown now.', 409, 'stale_version' );
		}
		throw new Domain_Error( 'This assignment was updated by someone else. Reload and try again.', 409, 'stale_version' );
	}

	/**
	 * Cancel an assignment nobody can finish any more, inside the caller's transaction.
	 *
	 * @param string                                                                      $assignment_id Assignment ID.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 */
	private static function release_assignment( string $assignment_id, array $actor ): void {
		$row = self::assignment_row( $assignment_id, true );
		if ( null !== $row && self::is_open( $row ) ) {
			self::write_cancelled( $row, $actor );
		}
	}

	/**
	 * Store an assignment as cancelled, close its requests and tell its team, inside the caller's transaction.
	 *
	 * @param array<string,mixed>                                                         $row   Locked assignment row.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor Caller identity.
	 */
	private static function write_cancelled( array $row, array $actor ): void {
		global $wpdb;
		$id = (string) $row['id'];
		self::close_open_requests( $id, $actor );
		Db::clear_error();
		Db::assert_write(
			$wpdb->update(
				Tables::name( 'maintenance_assignments' ),
				array(
					'status'      => self::STATUS_CANCELLED,
					'row_version' => (int) $row['row_version'] + 1,
					'updated_at'  => Input::now(),
				),
				array( 'id' => $id )
			),
			'Could not cancel assignment.'
		);

		$team     = array_merge( array( (string) ( $row['main_assignee_id'] ?? '' ) ), self::string_list( self::decode_json_list( $row['helper_ids_json'] ?? null ) ) );
		$team     = array_values( array_diff( array_unique( $team ), array( '', $actor['participantId'] ) ) );
		$snapshot = self::decode_json_assoc( $row['card_snapshot_json'] ?? null );
		$title    = (string) ( $snapshot['title'] ?? 'Task card' );
		$due_date = is_string( $row['due_date'] ?? null ) && '' !== $row['due_date'] ? $row['due_date'] : null;
		Db::after_commit( static fn () => Notifications::retire_maintenance_assigned( $id ) );
		Db::after_commit(
			static fn () => Notifications::record_maintenance_cancelled(
				array(
					'recipientIds' => self::current_people( $team ),
					'cardTitle'    => $title,
					'dueDate'      => $due_date,
				)
			)
		);
	}

	/**
	 * Build the filled-in task card PDF for an assignment.
	 * Accessible to managers, the main assignee, and team helpers.
	 *
	 * @param string                                                                      $assignment_id Assignment ID.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 * @return array{mime:string,filename:string,bytes:string}
	 * @throws Domain_Error When assignment is not found or forbidden.
	 */
	public static function read_assignment_pdf( string $assignment_id, array $actor ): array {
		$id  = Input::id( $assignment_id, 'assignmentId' );
		$row = self::assignment_row( $id, false );
		if ( null === $row ) {
			throw new Domain_Error( 'Maintenance assignment not found.', 404, 'assignment_not_found' );
		}
		self::require_assignment_member( $row, $actor );
		if ( ! $actor['isManager'] && self::STATUS_CANCELLED === (string) $row['status'] ) {
			throw new Domain_Error( 'This task card was taken back, so it can’t be opened any more.', 403, 'forbidden' );
		}
		$shaped = self::shape_assignment( $row, self::load_assignment_names( array( $row ) ), array(), $actor );
		return Maintenance_Card_Export::build_assignment_pdf( $shaped );
	}

	// ------------------------------------------------------------------
	// Helper requests (strictly gated for Elder / MS / manager pickers).
	// ------------------------------------------------------------------

	/**
	 * Submit a helper request on an assignment (main assignee ONLY).
	 *
	 * @param string                                                                      $assignment_id Assignment ID.
	 * @param array<string,mixed>                                                         $input         Keys: requestedParticipantIds, note.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 * @return array<string,mixed>
	 * @throws Domain_Error When forbidden or input is invalid.
	 */
	public static function create_helper_request( string $assignment_id, array $input, array $actor ): array {
		$id            = Input::id( $assignment_id, 'assignmentId' );
		$requested_raw = $input['requestedParticipantIds'] ?? array();
		if ( ! is_array( $requested_raw ) ) {
			throw new Domain_Error( 'Requested helpers must be a list.', 422, 'invalid_requested_helpers' );
		}
		$requested_ids = array();
		foreach ( $requested_raw as $raw_id ) {
			$requested_ids[] = Input::id( $raw_id, 'requestedParticipantId' );
		}
		$requested_ids = array_values( array_unique( $requested_ids ) );
		if ( count( $requested_ids ) > self::MAX_REQUESTED_HELPERS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
			throw new Domain_Error( sprintf( 'Request at most %d helpers at a time.', self::MAX_REQUESTED_HELPERS ), 422, 'too_many_helpers' );
		}
		$note = Input::textarea( $input['note'] ?? '', self::MAX_REQUEST_NOTE_CHARS, 'Helper request note' );

		if ( array() !== $requested_ids ) {
			$can_pick = $actor['isManager'] || ( '' !== $actor['participantId'] && self::is_elder_or_ms( $actor['participantId'] ) );
			if ( ! $can_pick ) {
				throw new Domain_Error( 'Only elders, ministerial servants, or maintenance managers can pick publisher names. Describe who you need in the text box instead.', 403, 'forbidden' );
			}
			$people = self::participants_map( $requested_ids );
			foreach ( $requested_ids as $rid ) {
				if ( ! ( $people[ $rid ]['active'] ?? false ) ) {
					throw new Domain_Error( 'Every requested helper must be an active publisher.', 422, 'invalid_helper' );
				}
			}
		}
		if ( array() === $requested_ids && '' === $note ) {
			throw new Domain_Error( 'Pick helpers or write a note describing who you need.', 422, 'empty_helper_request' );
		}

		$req_id = Input::uuid();
		$row    = Db::transaction(
			static function () use ( $id, $req_id, $requested_ids, $note, $actor ): array {
				global $wpdb;
				$row = self::assignment_row( $id, true );
				if ( null === $row ) {
					throw new Domain_Error( 'Maintenance assignment not found.', 404, 'assignment_not_found' );
				}
				if ( '' === $actor['participantId'] || (string) ( $row['main_assignee_id'] ?? '' ) !== $actor['participantId'] ) {
					throw new Domain_Error( 'Only the main assignee can request helpers for this task card.', 403, 'forbidden' );
				}
				$status = (string) ( $row['status'] ?? '' );
				if ( ! in_array( $status, array( self::STATUS_ASSIGNED, self::STATUS_IN_PROGRESS ), true ) ) {
					throw new Domain_Error( 'Helpers can only be requested for an active task card.', 409, 'assignment_locked' );
				}
				$waiting = array_filter(
					self::helper_requests_for_assignments( array( $id ) )[ $id ] ?? array(),
					static fn ( array $request ): bool => self::REQUEST_OPEN === (string) ( $request['status'] ?? '' )
				);
				if ( count( $waiting ) >= self::MAX_OPEN_REQUESTS ) {
					throw new Domain_Error( 'Your earlier helper requests for this task card are still waiting for an answer.', 409, 'too_many_requests_open' );
				}
				Db::clear_error();
				Db::assert_write(
					$wpdb->insert(
						Tables::name( 'maintenance_helper_requests' ),
						array(
							'id'                          => $req_id,
							'assignment_id'               => $id,
							'requested_by_participant_id' => $actor['participantId'],
							'requested_participant_ids_json' => wp_json_encode( $requested_ids, JSON_THROW_ON_ERROR ),
							'request_note'                => '' !== $note ? Crypto::encrypt( $note, self::REQUEST_NOTE_PURPOSE, $req_id, null ) : null,
							'status'                      => self::REQUEST_OPEN,
							'handled_by'                  => null,
							'handled_by_participant_id'   => null,
							'handled_at'                  => null,
							'created_at'                  => Input::now(),
						)
					),
					'Helper request could not be saved.'
				);
				return $row;
			}
		);

		Security::audit( 'maintenance.helper_requested', 'maintenance_helper_request', $req_id, null, 'success' );
		$snapshot     = self::decode_json_assoc( $row['card_snapshot_json'] ?? null );
		$card_title   = (string) ( $snapshot['title'] ?? 'Task card' );
		$requester_id = $actor['participantId'];
		Db::after_commit(
			static function () use ( $id, $req_id, $requester_id, $card_title ): void {
				Notifications::record_maintenance_helper_request(
					$req_id,
					static function () use ( $id, $req_id, $requester_id, $card_title ): ?array {
						$current = self::helper_request_row( $req_id );
						if ( null === $current || self::REQUEST_OPEN !== (string) ( $current['status'] ?? '' ) ) {
							return null;
						}
						$map = self::participants_map( array( $requester_id ) );
						return array(
							'assignmentId'  => $id,
							'participantId' => $requester_id,
							'name'          => (string) ( $map[ $requester_id ]['displayName'] ?? '' ),
							'cardTitle'     => $card_title,
							'recipients'    => self::helper_request_recipient_ids(),
						);
					}
				);
			}
		);

		return self::shaped_assignment_by_id( $id, $actor );
	}

	/**
	 * Handle or decline an open helper request (manager only).
	 * Approving adds any specified helper IDs (or the request's picked IDs) to the assignment team.
	 *
	 * @param string                                                                      $request_id Request ID.
	 * @param array<string,mixed>                                                         $input      Keys: decision ('approve'|'decline'), addHelperIds.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor      Caller identity.
	 * @return array<string,mixed>
	 * @throws Domain_Error When request is missing, handled, or invalid.
	 */
	public static function handle_helper_request( string $request_id, array $input, array $actor ): array {
		self::require_manager( $actor );
		$req_id   = Input::id( $request_id, 'requestId' );
		$decision = trim( (string) ( $input['decision'] ?? 'approve' ) );
		if ( ! in_array( $decision, array( 'approve', 'decline' ), true ) ) {
			throw new Domain_Error( 'Decision must be approve or decline.', 422, 'invalid_decision' );
		}

		$assignment_id = '';
		$requester_id  = '';
		$added_helpers = array();
		$card_title    = '';
		$due_date      = null;

		Db::transaction(
			static function () use ( $req_id, $decision, $input, $actor, &$assignment_id, &$requester_id, &$added_helpers, &$card_title, &$due_date ): bool {
				global $wpdb;
				// The assignment is locked before its requests, as everywhere else.
				$assignment_id = (string) ( self::helper_request_row( $req_id )['assignment_id'] ?? '' );
				$assignment    = '' !== $assignment_id ? self::assignment_row( $assignment_id, true ) : null;
				$req           = self::helper_request_row( $req_id, true );
				if ( null === $req ) {
					throw new Domain_Error( 'Helper request not found.', 404, 'request_not_found' );
				}
				if ( self::REQUEST_OPEN !== (string) ( $req['status'] ?? '' ) ) {
					throw new Domain_Error( 'This helper request has already been handled.', 409, 'already_handled' );
				}
				if ( null === $assignment ) {
					throw new Domain_Error( 'Maintenance assignment not found.', 404, 'assignment_not_found' );
				}
				$now          = Input::now();
				$requester_id = (string) ( $req['requested_by_participant_id'] ?? '' );
				$snapshot     = self::decode_json_assoc( $assignment['card_snapshot_json'] ?? null );
				$card_title   = (string) ( $snapshot['title'] ?? 'Task card' );
				$due_date     = is_string( $assignment['due_date'] ?? null ) && '' !== $assignment['due_date'] ? (string) $assignment['due_date'] : null;

				if ( 'approve' === $decision ) {
					if (
						! in_array( (string) ( $assignment['status'] ?? '' ), array( self::STATUS_ASSIGNED, self::STATUS_IN_PROGRESS ), true )
						|| (int) ( $assignment['congregation_id'] ?? 0 ) > 0
					) {
						throw new Domain_Error( 'Helpers can only be added to a task card our congregation is still working on.', 409, 'assignment_locked' );
					}
					$main_id      = (string) ( $assignment['main_assignee_id'] ?? '' );
					$existing     = self::string_list( self::decode_json_list( $assignment['helper_ids_json'] ?? null ) );
					$to_add_input = array_key_exists( 'addHelperIds', $input )
						? $input['addHelperIds']
						: self::decode_json_list( $req['requested_participant_ids_json'] ?? null );
					$to_add       = self::validate_helper_ids( $to_add_input, $main_id );
					if ( array() !== $to_add ) {
						$people = self::participants_map( $to_add );
						foreach ( $to_add as $hid ) {
							if ( ! ( $people[ $hid ]['active'] ?? false ) ) {
								throw new Domain_Error( 'All added helpers must be active publishers.', 422, 'invalid_helper' );
							}
						}
					}
					$merged        = array_values( array_unique( array_merge( $existing, $to_add ) ) );
					$added_helpers = array_values( array_diff( $merged, $existing ) );
					if ( count( $merged ) > self::MAX_HELPERS ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
						throw new Domain_Error( sprintf( 'A task team can have at most %d helpers.', self::MAX_HELPERS ), 422, 'too_many_helpers' );
					}

					Db::clear_error();
					Db::assert_write(
						$wpdb->update(
							Tables::name( 'maintenance_assignments' ),
							array(
								'helper_ids_json' => wp_json_encode( $merged, JSON_THROW_ON_ERROR ),
								'row_version'     => (int) $assignment['row_version'] + 1,
								'updated_at'      => $now,
							),
							array( 'id' => $assignment_id )
						),
						'Could not add helpers to assignment.'
					);
				}

				Db::clear_error();
				Db::assert_write(
					$wpdb->update(
						Tables::name( 'maintenance_helper_requests' ),
						array(
							'status'                    => 'approve' === $decision ? self::REQUEST_HANDLED : self::REQUEST_DECLINED,
							'handled_by'                => $actor['wpUserId'] > 0 ? $actor['wpUserId'] : null,
							'handled_by_participant_id' => '' !== $actor['participantId'] ? $actor['participantId'] : null,
							'handled_at'                => $now,
						),
						array( 'id' => $req_id )
					),
					'Could not update helper request.'
				);
				Request_Notices::request_closed( Notifications::MAINTENANCE_HELPER_REQUEST, $req_id );
				return true;
			}
		);

		Security::audit( 'maintenance.helper_request_' . $decision, 'maintenance_helper_request', $req_id, null, 'success' );
		if ( array() !== $added_helpers ) {
			Db::after_commit(
				static function () use ( $assignment_id, $added_helpers, $card_title, $due_date ): void {
					Notifications::record_maintenance_assigned(
						array(
							'assignmentId' => $assignment_id,
							'recipientIds' => $added_helpers,
							'cardTitle'    => $card_title,
							'dueDate'      => $due_date,
							'role'         => 'helper',
						)
					);
				}
			);
		}
		if ( '' !== $requester_id && $requester_id !== $actor['participantId'] ) {
			Db::after_commit(
				static fn () => Notifications::record_maintenance_request_answer(
					array(
						'assignmentId'  => $assignment_id,
						'participantId' => $requester_id,
						'cardTitle'     => $card_title,
						'approved'      => 'approve' === $decision,
						'helpersAdded'  => array() !== $added_helpers,
					)
				)
			);
		}
		return self::shaped_assignment_by_id( $assignment_id, $actor );
	}

	/**
	 * Which of some helper requests still wait for an answer.
	 *
	 * @param string[] $ids Request identifiers.
	 * @return list<string>
	 * @throws \RuntimeException When the requests cannot be read safely.
	 */
	public static function open_request_ids( array $ids ): array {
		global $wpdb;
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		Db::clear_error();
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The arguments include one %s per id.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one %s per id.
				"SELECT id FROM %i WHERE status = 'open' AND id IN ($placeholders)",
				Tables::name( 'maintenance_helper_requests' ),
				...array_values( $ids )
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Helper requests could not be read safely.' );
		}
		return array_map( static fn ( array $row ): string => (string) ( $row['id'] ?? '' ), array_values( $rows ) );
	}

	/**
	 * Close what still waits for an answer on a task card that no longer needs
	 * helpers, inside the caller's transaction.
	 *
	 * @param string                                                                      $assignment_id Assignment ID.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor         Caller identity.
	 */
	private static function close_open_requests( string $assignment_id, array $actor ): void {
		global $wpdb;
		foreach ( self::helper_requests_for_assignments( array( $assignment_id ) )[ $assignment_id ] ?? array() as $request ) {
			if ( self::REQUEST_OPEN !== (string) ( $request['status'] ?? '' ) ) {
				continue;
			}
			$request_id = (string) $request['id'];
			Db::clear_error();
			Db::assert_write(
				$wpdb->update(
					Tables::name( 'maintenance_helper_requests' ),
					array(
						'status'                    => self::REQUEST_DECLINED,
						'handled_by'                => $actor['wpUserId'] > 0 ? $actor['wpUserId'] : null,
						'handled_by_participant_id' => '' !== $actor['participantId'] ? $actor['participantId'] : null,
						'handled_at'                => Input::now(),
					),
					array( 'id' => $request_id )
				),
				'Could not close the helper requests.'
			);
			Request_Notices::request_closed( Notifications::MAINTENANCE_HELPER_REQUEST, $request_id );
		}
	}

	// ------------------------------------------------------------------
	// Console, Mobile Overview, Yearly Schedule & PDF.
	// ------------------------------------------------------------------

	/**
	 * Full WordPress Maintenance console payload.
	 *
	 * @param int|null $year Optional schedule year.
	 * @return array<string,mixed>
	 * @throws Domain_Error When caller cannot manage maintenance.
	 */
	public static function console( ?int $year = null ): array {
		$actor = self::wp_actor();
		if ( ! $actor['isManager'] ) {
			throw new Domain_Error( 'Only the Coordinator, Secretary, Kingdom Hall Contact, or Assistant can view maintenance management.', 403, 'forbidden' );
		}
		$now_year    = (int) current_datetime()->format( 'Y' );
		$target_year = null !== $year && $year >= 2020 && $year <= 2100 ? $year : $now_year;
		$year_month  = current_datetime()->format( 'Y-m' );

		$congregations = self::congregations_list();
		$cong_names    = self::congregations_map( $congregations );
		$cards         = self::card_rows( false );
		$assignments   = self::assignment_rows( self::MAX_ASSIGNMENTS );
		$requests      = self::helper_requests_for_assignments( array_column( $assignments, 'id' ) );
		$names         = self::load_assignment_names( $assignments, $requests );
		$due_cards     = self::compute_due_cards( $cards, self::plan_rows(), $year_month );

		$card_has_pdf = array();
		foreach ( $cards as $card ) {
			$card_has_pdf[ (string) $card['id'] ] = '' !== trim( (string) ( $card['source_media_id'] ?? '' ) );
		}
		$shaped_assignments = array();
		foreach ( $assignments as $row ) {
			$aid                  = (string) $row['id'];
			$shaped_assignments[] = self::shape_assignment( $row, $names, $requests[ $aid ] ?? array(), $actor, $card_has_pdf, $cong_names );
		}
		$open_requests = array();
		foreach ( $requests as $aid => $list ) {
			foreach ( $list as $req ) {
				if ( self::REQUEST_OPEN === (string) ( $req['status'] ?? '' ) ) {
					$open_requests[] = self::shape_helper_request( $req, $names );
				}
			}
		}

		$media_cfg = Private_Media::maintenance_configuration();
		return array(
			'year'              => $target_year,
			'today'             => current_datetime()->format( 'Y-m-d' ),
			'currentMonth'      => $year_month,
			'canChooseContacts' => self::current_user_can_choose_contacts(),
			'contacts'          => self::contacts(),
			'categories'        => self::categories_list(),
			'congregations'     => $congregations,
			'pdfStorageReady'   => true === ( $media_cfg['enabled'] ?? false ),
			'cards'             => array_map( static fn ( array $c ): array => self::shape_card( $c, $cong_names ), $cards ),
			'dueCards'          => $due_cards,
			'assignments'       => $shaped_assignments,
			'openRequests'      => $open_requests,
			'yearlySchedule'    => self::build_yearly_schedule( $target_year, $cards, $assignments, $names, $cong_names ),
			'candidates'        => self::candidates( $actor )['candidates'],
		);
	}

	/**
	 * Mobile / web app overview for either a manager or a publisher assigned to cards.
	 *
	 * @param array<string,mixed> $device Authenticated mobile device row.
	 * @return array<string,mixed>
	 */
	public static function mobile_overview( array $device ): array {
		$actor         = self::mobile_actor( $device );
		$year_month    = current_datetime()->format( 'Y-m' );
		$congregations = self::congregations_list();
		$cong_names    = self::congregations_map( $congregations );

		$cards        = self::card_rows( true );
		$card_has_pdf = array();
		foreach ( $cards as $card ) {
			$card_has_pdf[ (string) $card['id'] ] = '' !== trim( (string) ( $card['source_media_id'] ?? '' ) );
		}
		$assignments = $actor['isManager']
			? self::merge_assignment_rows( self::assignment_rows( 200 ), self::assignments_for_participant( $actor['participantId'] ) )
			: self::assignments_for_participant( $actor['participantId'] );
		$requests    = self::helper_requests_for_assignments( array_column( $assignments, 'id' ) );
		$names       = self::load_assignment_names( $assignments, $requests );

		$my_assignments      = array();
		$managed_assignments = array();
		foreach ( $assignments as $row ) {
			$aid    = (string) $row['id'];
			$shaped = self::shape_assignment( $row, $names, $requests[ $aid ] ?? array(), $actor, $card_has_pdf, $cong_names );
			if ( $actor['isManager'] ) {
				$managed_assignments[] = $shaped;
			}
			if ( self::STATUS_CANCELLED !== (string) $row['status'] && self::is_assignment_member( $row, $actor['participantId'] ) ) {
				$my_assignments[] = $shaped;
			}
		}

		$due_cards     = array();
		$open_requests = array();
		if ( $actor['isManager'] ) {
			$due_cards = self::compute_due_cards( $cards, self::plan_rows(), $year_month );
			foreach ( $requests as $list ) {
				foreach ( $list as $req ) {
					if ( self::REQUEST_OPEN === (string) ( $req['status'] ?? '' ) ) {
						$open_requests[] = self::shape_helper_request( $req, $names );
					}
				}
			}
		}

		return array(
			'currentMonth'       => $year_month,
			'isManager'          => $actor['isManager'],
			'canPickHelperNames' => $actor['canPickHelpers'],
			'contacts'           => $actor['isManager'] || array() !== $my_assignments ? self::contacts() : self::NO_CONTACTS,
			'categories'         => self::categories_list(),
			'congregations'      => $actor['isManager'] ? $congregations : array(),
			'myAssignments'      => $my_assignments,
			'dueCards'           => $due_cards,
			'managedAssignments' => $managed_assignments,
			'openRequests'       => $open_requests,
			'cards'              => $actor['isManager'] ? array_map( static fn ( array $c ): array => self::shape_card( $c, $cong_names ), $cards ) : array(),
		);
	}

	/**
	 * Build the yearly plan for a given year.
	 *
	 * @param int                                                                         $year  Four-digit year.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor Caller identity.
	 * @return array<string,mixed>
	 */
	public static function yearly_schedule( int $year, array $actor ): array {
		self::require_manager( $actor );
		$target_year = max( 2020, min( 2100, $year ) );
		$cards       = self::card_rows( true );
		$assignments = self::assignment_rows( self::MAX_ASSIGNMENTS );
		$names       = self::load_assignment_names( $assignments );
		return self::build_yearly_schedule( $target_year, $cards, $assignments, $names );
	}

	/**
	 * Build the yearly plan PDF.
	 *
	 * @param int                                                                         $year  Four-digit year.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor Caller identity.
	 * @return array{mime:string,filename:string,bytes:string}
	 */
	public static function yearly_schedule_pdf( int $year, array $actor ): array {
		$schedule                 = self::yearly_schedule( $year, $actor );
		$schedule['congregation'] = self::congregation_name();
		return Maintenance_Card_Export::build_yearly_schedule_pdf( $schedule );
	}

	// ------------------------------------------------------------------
	// Daily jobs & participant deletion.
	// ------------------------------------------------------------------

	/**
	 * Send at most one monthly Inbox nudge to active KHC & Assistant listing
	 * how many task cards are due, overdue ones included.
	 */
	public static function send_due_reminders(): int {
		$recipients = self::active_contact_ids();
		if ( array() === $recipients ) {
			return 0;
		}
		$now        = current_datetime();
		$year_month = $now->format( 'Y-m' );
		if ( self::read_due_notified_month() === $year_month ) {
			return 0;
		}
		$due = self::compute_due_cards( self::card_rows( true ), self::plan_rows(), $year_month );
		if ( array() === $due ) {
			return 0;
		}
		self::write_due_notified_month( $year_month );
		$due_count   = count( $due );
		$overdue     = count( array_filter( array_column( $due, 'overdue' ) ) );
		$month_label = $now->format( 'F Y' );
		$anchor_date = $now->format( 'Y-m-d' );
		Db::after_commit(
			static fn () => Notifications::record_maintenance_due(
				$recipients,
				$due_count,
				$month_label,
				$anchor_date,
				$overdue
			)
		);
		return count( $due );
	}

	/**
	 * Purge finished and cancelled assignments and their helper requests after 18 months.
	 *
	 * @throws \RuntimeException When they cannot be read or removed safely.
	 */
	public static function purge_retention(): int {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-' . self::RETENTION_MONTHS . ' months' ) );
		$a_tbl  = Tables::name( 'maintenance_assignments' );
		$r_tbl  = Tables::name( 'maintenance_helper_requests' );

		Db::clear_error();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE status IN ('completed', 'recorded', 'cancelled') AND updated_at < %s LIMIT 500",
				$a_tbl,
				$cutoff
			)
		);
		if ( Db::has_error() || ! is_array( $ids ) ) {
			throw new \RuntimeException( 'Old maintenance assignments could not be read safely.' );
		}
		$deleted = 0;
		foreach ( $ids as $aid ) {
			$aid      = (string) $aid;
			$deleted += Db::transaction(
				static function () use ( $wpdb, $r_tbl, $a_tbl, $aid ): int {
					self::remember_done_month( $aid );
					Db::clear_error();
					Db::assert_write( $wpdb->delete( $r_tbl, array( 'assignment_id' => $aid ) ), 'Old helper requests could not be removed.' );
					$removed = $wpdb->delete( $a_tbl, array( 'id' => $aid ) );
					Db::assert_write( $removed, 'An old maintenance assignment could not be removed.' );
					return (int) $removed;
				}
			);
		}
		return $deleted;
	}

	/**
	 * Remove a deleted publisher from the contacts, teams, requests and
	 * checklists. Runs inside the transaction that deletes the publisher, so a
	 * step that fails keeps the publisher instead of leaving a trace behind.
	 *
	 * @param string $participant_id Deleted publisher ID.
	 * @throws \RuntimeException When a reference cannot be read or removed safely.
	 */
	public static function delete_for_participant( string $participant_id ): void {
		$pid = trim( $participant_id );
		if ( '' === $pid ) {
			return;
		}
		global $wpdb;

		$stored = self::read_raw_contacts( true );
		$khc    = $stored['khcId'] === $pid ? null : $stored['khcId'];
		$asst   = $stored['assistantId'] === $pid ? null : $stored['assistantId'];
		if ( $khc !== $stored['khcId'] || $asst !== $stored['assistantId'] ) {
			self::write_raw_contacts( $khc, $asst, Input::now_after( $stored['updatedAt'] ), 0 );
		}

		$r_tbl = Tables::name( 'maintenance_helper_requests' );
		$a_tbl = Tables::name( 'maintenance_assignments' );
		$like  = '%' . $wpdb->esc_like( $pid ) . '%';
		$error = 'The publisher could not be removed from the maintenance task cards.';

		// Nobody has their open cards now: cancelled, so that each is due again.
		Db::clear_error();
		$open = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE main_assignee_id = %s AND status IN ('assigned', 'in_progress')", $a_tbl, $pid ) );
		if ( Db::has_error() || ! is_array( $open ) ) {
			throw new \RuntimeException( 'Maintenance assignments could not be read safely.' );
		}
		foreach ( $open as $assignment_id ) {
			self::release_assignment(
				(string) $assignment_id,
				array(
					'participantId'  => '',
					'wpUserId'       => 0,
					'isManager'      => true,
					'canPickHelpers' => false,
				)
			);
		}

		// The requests this publisher made, and their name in requests by others.
		Db::clear_error();
		$requests = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, requested_by_participant_id, requested_participant_ids_json FROM %i WHERE requested_by_participant_id = %s OR requested_participant_ids_json LIKE %s', $r_tbl, $pid, $like ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $requests ) ) {
			throw new \RuntimeException( 'Helper requests could not be read safely.' );
		}
		foreach ( $requests as $request ) {
			$request_id = (string) $request['id'];
			if ( (string) $request['requested_by_participant_id'] === $pid ) {
				Db::assert_write( $wpdb->delete( $r_tbl, array( 'id' => $request_id ) ), $error );
				Request_Notices::request_closed( Notifications::MAINTENANCE_HELPER_REQUEST, $request_id );
				continue;
			}
			$list = self::string_list( self::decode_json_list( $request['requested_participant_ids_json'] ?? null ) );
			$next = array_values( array_diff( $list, array( $pid ) ) );
			if ( $next !== $list ) {
				Db::assert_write( $wpdb->update( $r_tbl, array( 'requested_participant_ids_json' => wp_json_encode( $next, JSON_THROW_ON_ERROR ) ), array( 'id' => $request_id ) ), $error );
			}
		}

		// Teams, and who ticked each item.
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, helper_ids_json, checklist_state_json FROM %i WHERE helper_ids_json LIKE %s OR checklist_state_json LIKE %s', $a_tbl, $like, $like ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Maintenance assignments could not be read safely.' );
		}
		foreach ( $rows as $row ) {
			$changes = array();
			$list    = self::string_list( self::decode_json_list( $row['helper_ids_json'] ?? null ) );
			$next    = array_values( array_diff( $list, array( $pid ) ) );
			if ( $next !== $list ) {
				$changes['helper_ids_json'] = wp_json_encode( $next, JSON_THROW_ON_ERROR );
			}
			$state   = self::decode_json_assoc( $row['checklist_state_json'] ?? null );
			$cleared = $state;
			foreach ( $cleared as $item_id => $item ) {
				if ( is_array( $item ) && ( $item['participantId'] ?? null ) === $pid ) {
					$cleared[ $item_id ]['participantId'] = '';
				}
			}
			if ( $cleared !== $state ) {
				$changes['checklist_state_json'] = wp_json_encode( $cleared, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
			}
			if ( array() !== $changes ) {
				Db::assert_write( $wpdb->update( $a_tbl, $changes, array( 'id' => (string) $row['id'] ) ), $error );
			}
		}

		$statements = array(
			$wpdb->prepare( 'UPDATE %i SET handled_by_participant_id = NULL WHERE handled_by_participant_id = %s', $r_tbl, $pid ),
			$wpdb->prepare( "UPDATE %i SET main_assignee_id = '' WHERE main_assignee_id = %s", $a_tbl, $pid ),
			$wpdb->prepare( 'UPDATE %i SET completed_by_participant_id = NULL WHERE completed_by_participant_id = %s', $a_tbl, $pid ),
			$wpdb->prepare( 'UPDATE %i SET recorded_by_participant_id = NULL WHERE recorded_by_participant_id = %s', $a_tbl, $pid ),
			$wpdb->prepare( 'UPDATE %i SET created_by_participant_id = NULL WHERE created_by_participant_id = %s', $a_tbl, $pid ),
		);
		foreach ( $statements as $statement ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every statement above is prepared.
			Db::assert_write( $wpdb->query( $statement ), $error );
		}
	}

	// ------------------------------------------------------------------
	// Internal helpers.
	// ------------------------------------------------------------------

	/**
	 * Ensure caller is a maintenance manager.
	 *
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor Caller identity.
	 * @throws Domain_Error When forbidden.
	 */
	private static function require_manager( array $actor ): void {
		if ( ! $actor['isManager'] ) {
			throw new Domain_Error( 'Only the Coordinator, Secretary, Kingdom Hall Contact, or Assistant can perform this action.', 403, 'forbidden' );
		}
	}

	/**
	 * Ensure caller is a manager, main assignee, or helper on an assignment row.
	 *
	 * @param array<string,mixed>                                                         $row   Assignment DB row.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor Caller identity.
	 * @throws Domain_Error When forbidden.
	 */
	private static function require_assignment_member( array $row, array $actor ): void {
		if ( $actor['isManager'] ) {
			return;
		}
		if ( '' !== $actor['participantId'] && self::is_assignment_member( $row, $actor['participantId'] ) ) {
			return;
		}
		throw new Domain_Error( 'You do not have access to this maintenance task card.', 403, 'forbidden' );
	}

	/**
	 * Whether a participant is the main assignee or a helper on an assignment row.
	 *
	 * @param array<string,mixed> $row            Assignment DB row.
	 * @param string              $participant_id Publisher ID.
	 */
	private static function is_assignment_member( array $row, string $participant_id ): bool {
		if ( '' === $participant_id ) {
			return false;
		}
		if ( (string) ( $row['main_assignee_id'] ?? '' ) === $participant_id ) {
			return true;
		}
		$helpers = self::string_list( self::decode_json_list( $row['helper_ids_json'] ?? null ) );
		return in_array( $participant_id, $helpers, true );
	}

	/**
	 * Return categories in display order for JSON payloads.
	 *
	 * @return list<array{key:string,label:string}>
	 */
	private static function categories_list(): array {
		$out = array();
		foreach ( self::CATEGORIES as $key => $label ) {
			$out[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}
		return $out;
	}

	/**
	 * Shape one card DB row for JSON responses.
	 *
	 * @param array<string,mixed>    $row        Card DB row.
	 * @param array<int,string>|null $cong_names Optional congregation ID -> name map.
	 * @return array<string,mixed>
	 */
	private static function shape_card( array $row, ?array $cong_names = null ): array {
		$media_id = trim( (string) ( $row['source_media_id'] ?? '' ) );
		$cong_id  = isset( $row['congregation_id'] ) && (int) $row['congregation_id'] > 0 ? (int) $row['congregation_id'] : null;
		$cong_map = null !== $cong_names ? $cong_names : self::congregations_map();
		return array(
			'id'               => (string) $row['id'],
			'code'             => (string) ( $row['code'] ?? '' ),
			'title'            => (string) ( $row['title'] ?? '' ),
			'category'         => (string) ( $row['category'] ?? 'general' ),
			'categoryLabel'    => self::CATEGORIES[ (string) ( $row['category'] ?? 'general' ) ] ?? 'General',
			'frequencyMonths'  => (int) ( $row['frequency_months'] ?? 12 ),
			'scheduledMonths'  => self::parse_months( (string) ( $row['scheduled_months'] ?? '' ) ),
			'isHighRisk'       => 1 === (int) ( $row['is_high_risk'] ?? 0 ),
			'congregationId'   => $cong_id,
			'congregationName' => null !== $cong_id ? ( $cong_map[ $cong_id ] ?? 'Other congregation' ) : null,
			'reminders'        => self::decode_json_list( $row['reminders_json'] ?? null ),
			'checklist'        => self::ensure_checklist_ids( self::decode_json_list( $row['checklist_json'] ?? null ) ),
			'hasSourcePdf'     => '' !== $media_id,
			'active'           => 1 === (int) ( $row['active'] ?? 1 ),
			'sortOrder'        => (int) ( $row['sort_order'] ?? 0 ),
			'rowVersion'       => (int) ( $row['row_version'] ?? 1 ),
			'updatedAt'        => (string) ( $row['updated_at'] ?? '' ),
		);
	}

	/**
	 * Shape one assignment DB row for JSON responses.
	 *
	 * @param array<string,mixed>                                                         $row          Assignment row.
	 * @param array<string,string>                                                        $names        Participant ID -> display name map.
	 * @param list<array<string,mixed>>                                                   $requests     Helper request rows for this assignment.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor        Caller identity.
	 * @param array<string,bool>                                                          $card_has_pdf Optional cardId => hasSourcePdf map.
	 * @param array<int,string>|null                                                      $cong_names   Optional congregation ID -> name map.
	 * @return array<string,mixed>
	 */
	private static function shape_assignment( array $row, array $names, array $requests, array $actor, array $card_has_pdf = array(), ?array $cong_names = null ): array {
		$id         = (string) $row['id'];
		$snapshot   = self::decode_json_assoc( $row['card_snapshot_json'] ?? null );
		$cong_id    = isset( $row['congregation_id'] ) && (int) $row['congregation_id'] > 0 ? (int) $row['congregation_id'] : null;
		$cong_map   = null !== $cong_names ? $cong_names : self::congregations_map();
		$cong_name  = null !== $cong_id ? ( $cong_map[ $cong_id ] ?? 'Other congregation' ) : null;
		$main_id    = null !== $cong_id ? '' : (string) ( $row['main_assignee_id'] ?? '' );
		$helper_ids = null !== $cong_id ? array() : self::string_list( self::decode_json_list( $row['helper_ids_json'] ?? null ) );
		$helpers    = array();
		foreach ( $helper_ids as $hid ) {
			$helpers[] = array(
				'participantId' => $hid,
				'displayName'   => $names[ $hid ] ?? 'Removed publisher',
			);
		}
		$checklist = self::ensure_checklist_ids( is_array( $snapshot['checklist'] ?? null ) ? $snapshot['checklist'] : array() );
		$state     = self::decode_json_assoc( $row['checklist_state_json'] ?? null );
		$total     = 0;
		$ticked    = 0;
		foreach ( $checklist as $section ) {
			foreach ( is_array( $section['items'] ?? null ) ? $section['items'] : array() as $item ) {
				if ( is_array( $item ) && '' !== (string) ( $item['id'] ?? '' ) ) {
					++$total;
					$iid = (string) $item['id'];
					if ( isset( $state[ $iid ] ) ) {
						++$ticked;
					}
				}
			}
		}

		$enc_inst   = $row['instructions_note'] ?? null;
		$enc_repair = $row['repair_notes'] ?? null;
		$inst_note  = is_string( $enc_inst ) && '' !== $enc_inst ? self::safe_decrypt( $enc_inst, self::INSTRUCTIONS_PURPOSE, $id ) : '';
		$rep_notes  = is_string( $enc_repair ) && '' !== $enc_repair ? self::safe_decrypt( $enc_repair, self::REPAIR_NOTES_PURPOSE, $id ) : '';

		$card_id = (string) ( $row['card_id'] ?? '' );
		if ( array_key_exists( $card_id, $card_has_pdf ) ) {
			$has_src_pdf = $card_has_pdf[ $card_id ];
		} else {
			$card_row    = '' !== $card_id ? self::card_row( $card_id ) : null;
			$has_src_pdf = is_array( $card_row ) && '' !== trim( (string) ( $card_row['source_media_id'] ?? '' ) );
		}
		$is_main     = null === $cong_id && '' !== $actor['participantId'] && $main_id === $actor['participantId'];
		$status      = (string) ( $row['status'] ?? self::STATUS_ASSIGNED );
		$is_open     = in_array( $status, array( self::STATUS_ASSIGNED, self::STATUS_IN_PROGRESS ), true );
		$shaped_reqs = array_map(
			static fn ( array $req ): array => self::shape_helper_request( $req, $names ),
			// The names somebody asked for are for that publisher and the managers only.
			$actor['isManager'] ? $requests : array_values(
				array_filter(
					$requests,
					static fn ( array $req ): bool => '' !== $actor['participantId'] && (string) ( $req['requested_by_participant_id'] ?? '' ) === $actor['participantId']
				)
			)
		);

		return array(
			'id'               => $id,
			'cardId'           => $card_id,
			'cardCode'         => (string) ( $snapshot['code'] ?? '' ),
			'cardTitle'        => (string) ( $snapshot['title'] ?? 'Task card' ),
			'category'         => (string) ( $snapshot['category'] ?? 'general' ),
			'frequencyMonths'  => (int) ( $snapshot['frequencyMonths'] ?? 12 ),
			'isHighRisk'       => ! empty( $snapshot['isHighRisk'] ),
			'reminders'        => is_array( $snapshot['reminders'] ?? null ) ? array_values( $snapshot['reminders'] ) : array(),
			'checklist'        => $checklist,
			'checklistState'   => (object) $state,
			'progressTicked'   => $ticked,
			'progressTotal'    => $total,
			'hasSourcePdf'     => $has_src_pdf,
			'mainAssigneeId'   => $main_id,
			'mainAssigneeName' => null !== $cong_name ? $cong_name : ( '' !== $main_id ? ( $names[ $main_id ] ?? 'Removed publisher' ) : 'Removed publisher' ),
			'congregationId'   => $cong_id,
			'congregationName' => $cong_name,
			'helpers'          => $helpers,
			'dueDate'          => is_string( $row['due_date'] ?? null ) && '' !== $row['due_date'] ? (string) $row['due_date'] : null,
			'scheduledMonth'   => is_string( $row['scheduled_month'] ?? null ) && '' !== $row['scheduled_month'] ? (string) $row['scheduled_month'] : null,
			'instructionsNote' => $inst_note,
			'status'           => $status,
			'completedDate'    => is_string( $row['completed_date'] ?? null ) && '' !== $row['completed_date'] ? (string) $row['completed_date'] : null,
			'durationMinutes'  => isset( $row['duration_minutes'] ) ? (int) $row['duration_minutes'] : null,
			'volunteerCount'   => isset( $row['volunteer_count'] ) ? (int) $row['volunteer_count'] : null,
			'repairNotes'      => $rep_notes,
			'completedAt'      => is_string( $row['completed_at'] ?? null ) && '' !== $row['completed_at'] ? (string) $row['completed_at'] : null,
			'recordedAt'       => is_string( $row['recorded_at'] ?? null ) && '' !== $row['recorded_at'] ? (string) $row['recorded_at'] : null,
			'canTickChecklist' => $actor['isManager']
				? ! in_array( $status, array( self::STATUS_RECORDED, self::STATUS_CANCELLED ), true )
				: $is_open && ( $is_main || in_array( $actor['participantId'], $helper_ids, true ) ),
			'canComplete'      => ( $actor['isManager'] || $is_main ) && ! in_array( $status, array( self::STATUS_RECORDED, self::STATUS_CANCELLED ), true ),
			'canRequestHelp'   => $is_main && $is_open,
			'canRecord'        => $actor['isManager'] && self::STATUS_COMPLETED === $status,
			'helperRequests'   => $shaped_reqs,
			'rowVersion'       => (int) ( $row['row_version'] ?? 1 ),
			'createdAt'        => (string) ( $row['created_at'] ?? '' ),
			'updatedAt'        => (string) ( $row['updated_at'] ?? '' ),
		);
	}

	/**
	 * Shape one helper request DB row.
	 *
	 * @param array<string,mixed>  $req   Helper request row.
	 * @param array<string,string> $names Participant ID -> display name map.
	 * @return array<string,mixed>
	 */
	private static function shape_helper_request( array $req, array $names ): array {
		$rid     = (string) $req['id'];
		$by_id   = (string) ( $req['requested_by_participant_id'] ?? '' );
		$req_ids = self::string_list( self::decode_json_list( $req['requested_participant_ids_json'] ?? null ) );
		$picked  = array();
		foreach ( $req_ids as $pid ) {
			$picked[] = array(
				'participantId' => $pid,
				'displayName'   => $names[ $pid ] ?? 'Removed publisher',
			);
		}
		$enc_note = $req['request_note'] ?? null;
		$note     = is_string( $enc_note ) && '' !== $enc_note ? self::safe_decrypt( $enc_note, self::REQUEST_NOTE_PURPOSE, $rid ) : '';
		return array(
			'id'              => $rid,
			'assignmentId'    => (string) ( $req['assignment_id'] ?? '' ),
			'requestedById'   => $by_id,
			'requestedByName' => $names[ $by_id ] ?? 'Removed publisher',
			'requestedPeople' => $picked,
			'note'            => $note,
			'status'          => (string) ( $req['status'] ?? self::REQUEST_OPEN ),
			'handledAt'       => is_string( $req['handled_at'] ?? null ) && '' !== $req['handled_at'] ? (string) $req['handled_at'] : null,
			'createdAt'       => (string) ( $req['created_at'] ?? '' ),
		);
	}

	/**
	 * Load one assignment and shape it for the caller.
	 *
	 * @param string                                                                      $id    Assignment ID.
	 * @param array{participantId:string,wpUserId:int,isManager:bool,canPickHelpers:bool} $actor Caller identity.
	 * @return array<string,mixed>
	 * @throws \RuntimeException When assignment cannot be reloaded.
	 */
	private static function shaped_assignment_by_id( string $id, array $actor ): array {
		$row = self::assignment_row( $id, false );
		if ( null === $row ) {
			throw new \RuntimeException( 'Maintenance assignment could not be reloaded.' );
		}
		$requests = self::helper_requests_for_assignments( array( $id ) );
		$names    = self::load_assignment_names( array( $row ), $requests );
		return self::shape_assignment( $row, $names, $requests[ $id ] ?? array(), $actor );
	}

	/**
	 * Build the yearly plan.
	 *
	 * @param int                       $year        Four-digit year.
	 * @param list<array<string,mixed>> $cards       Card rows.
	 * @param list<array<string,mixed>> $assignments Assignment rows.
	 * @param array<string,string>      $names       Participant ID -> display name.
	 * @param array<int,string>|null    $cong_names  Optional congregation ID -> name map.
	 * @return array<string,mixed>
	 */
	private static function build_yearly_schedule( int $year, array $cards, array $assignments, array $names, ?array $cong_names = null ): array {
		$cong_map    = null !== $cong_names ? $cong_names : self::congregations_map();
		$year_prefix = $year . '-';
		$by_card     = array();
		foreach ( $assignments as $a ) {
			$status = (string) ( $a['status'] ?? '' );
			if ( self::STATUS_CANCELLED === $status ) {
				continue;
			}
			$cid = (string) ( $a['card_id'] ?? '' );
			$ym  = (string) ( $a['scheduled_month'] ?? '' );
			if ( '' === $ym && is_string( $a['completed_date'] ?? null ) && '' !== $a['completed_date'] ) {
				$ym = substr( (string) $a['completed_date'], 0, 7 );
			}
			if ( '' === $ym && is_string( $a['due_date'] ?? null ) && '' !== $a['due_date'] ) {
				$ym = substr( (string) $a['due_date'], 0, 7 );
			}
			if ( str_starts_with( $ym, $year_prefix ) ) {
				$month = (int) substr( $ym, 5, 2 );
				if ( $month >= 1 && $month <= 12 ) {
					$by_card[ $cid ]['months'][ $month ] = self::merge_month_status( $by_card[ $cid ]['months'][ $month ] ?? '', $status );
				}
			}
			if ( in_array( $status, array( self::STATUS_ASSIGNED, self::STATUS_IN_PROGRESS ), true ) && ! isset( $by_card[ $cid ]['assignee'] ) ) {
				$asg_cong_id                 = isset( $a['congregation_id'] ) && (int) $a['congregation_id'] > 0 ? (int) $a['congregation_id'] : null;
				$main_id                     = (string) ( $a['main_assignee_id'] ?? '' );
				$by_card[ $cid ]['assignee'] = null !== $asg_cong_id
					? ( $cong_map[ $asg_cong_id ] ?? 'Other congregation' )
					: ( $names[ $main_id ] ?? '' );
			}
		}

		$grouped = array();
		foreach ( array_keys( self::CATEGORIES ) as $cat ) {
			$grouped[ $cat ] = array();
		}
		foreach ( $cards as $card ) {
			if ( 1 !== (int) ( $card['active'] ?? 1 ) ) {
				continue;
			}
			$cid            = (string) $card['id'];
			$cat            = isset( self::CATEGORIES[ (string) $card['category'] ] ) ? (string) $card['category'] : 'general';
			$card_cong_id   = isset( $card['congregation_id'] ) && (int) $card['congregation_id'] > 0 ? (int) $card['congregation_id'] : null;
			$card_cong_name = null !== $card_cong_id ? ( $cong_map[ $card_cong_id ] ?? 'Other congregation' ) : null;
			$assignee_name  = (string) ( $by_card[ $cid ]['assignee'] ?? '' );
			if ( '' === $assignee_name && null !== $card_cong_name ) {
				$assignee_name = $card_cong_name;
			}
			$grouped[ $cat ][] = array(
				'cardId'              => $cid,
				'code'                => (string) ( $card['code'] ?? '' ),
				'title'               => (string) ( $card['title'] ?? '' ),
				'frequencyMonths'     => (int) ( $card['frequency_months'] ?? 12 ),
				'scheduledMonths'     => self::parse_months( (string) ( $card['scheduled_months'] ?? '' ) ),
				'isHighRisk'          => 1 === (int) ( $card['is_high_risk'] ?? 0 ),
				'congregationId'      => $card_cong_id,
				'congregationName'    => $card_cong_name,
				'currentAssigneeName' => $assignee_name,
				'monthStates'         => (object) ( $by_card[ $cid ]['months'] ?? array() ),
				'skippedMonths'       => array_values( array_diff( self::skipped_in( $card, $year ), array_keys( $by_card[ $cid ]['months'] ?? array() ) ) ),
			);
		}

		$categories = array();
		foreach ( self::CATEGORIES as $key => $label ) {
			$categories[] = array(
				'key'   => $key,
				'label' => $label,
				'cards' => $grouped[ $key ],
			);
		}
		return array(
			'year'       => $year,
			'categories' => $categories,
		);
	}

	/**
	 * The active cards of our congregation that still have to be done: planned for
	 * the target month, or for an earlier month and not done since. An overdue card
	 * stays until it is done, with who has it. One that is due this month is left
	 * out when somebody has it. An assignment for a later turn of the card changes
	 * nothing. Cards another congregation at the hall looks after are left out. The
	 * oldest come first.
	 *
	 * @param list<array<string,mixed>> $cards      Card rows.
	 * @param list<array<string,mixed>> $plan_rows  Rows of plan_rows().
	 * @param string                    $year_month YYYY-MM.
	 * @return list<array<string,mixed>>
	 */
	private static function compute_due_cards( array $cards, array $plan_rows, string $year_month ): array {
		$by_card = array();
		foreach ( $plan_rows as $row ) {
			$by_card[ (string) $row['card_id'] ][] = $row;
		}
		$held = array();
		foreach ( self::open_rows( $plan_rows ) as $row ) {
			if ( null !== $row['holder'] ) {
				$held[ (string) $row['card_id'] ][] = $row;
			}
		}
		$due = array();
		foreach ( $cards as $card ) {
			if ( ! self::is_ours( $card ) ) {
				continue;
			}
			$cid       = (string) $card['id'];
			$rows      = $by_card[ $cid ] ?? array();
			$due_month = self::due_month( $card, $rows, $year_month );
			if ( null === $due_month ) {
				continue;
			}
			$holding = self::holding_row( $card, $held[ $cid ] ?? array(), $due_month, $year_month );
			if ( null !== $holding && $due_month === $year_month ) {
				continue;
			}
			$last_completed = '';
			foreach ( $rows as $row ) {
				if ( self::is_done( $row ) && is_string( $row['completed_date'] ?? null ) ) {
					$last_completed = self::later_month( $last_completed, substr( $row['completed_date'], 0, 7 ) );
				}
			}
			$due[] = array(
				'cardId'          => $cid,
				'code'            => (string) ( $card['code'] ?? '' ),
				'title'           => (string) ( $card['title'] ?? '' ),
				'category'        => (string) ( $card['category'] ?? 'general' ),
				'categoryLabel'   => self::CATEGORIES[ (string) ( $card['category'] ?? 'general' ) ] ?? 'General',
				'frequencyMonths' => max( 1, (int) ( $card['frequency_months'] ?? 12 ) ),
				'isHighRisk'      => 1 === (int) ( $card['is_high_risk'] ?? 0 ),
				'scheduledMonth'  => $year_month,
				'overdue'         => $due_month < $year_month,
				'dueMonth'        => $due_month,
				'lastCompleted'   => '' !== $last_completed ? $last_completed : null,
				'assignedTo'      => $holding['holder'] ?? null,
				'assignmentId'    => null !== $holding ? (string) $holding['id'] : null,
			);
		}
		usort(
			$due,
			static fn ( array $a, array $b ): int => strcmp( $a['dueMonth'], $b['dueMonth'] )
		);
		return $due;
	}

	/**
	 * The newest assignment that covers the month a card waits for. One for a month
	 * before it, or for the next planned month after the target month, does not.
	 *
	 * @param array<string,mixed>       $card       Card row.
	 * @param list<array<string,mixed>> $held       This card's rows of open_rows() that somebody has.
	 * @param string                    $due_month  The month the card waits for (YYYY-MM).
	 * @param string                    $year_month The target month (YYYY-MM).
	 * @return array<string,mixed>|null
	 */
	private static function holding_row( array $card, array $held, string $due_month, string $year_month ): ?array {
		$planned = self::parse_months( (string) ( $card['scheduled_months'] ?? '' ) );
		$next    = self::add_months( $year_month, 1 );
		while ( array() !== $planned && ! in_array( (int) substr( $next, 5, 2 ), $planned, true ) ) {
			$next = self::add_months( $next, 1 );
		}
		$found = null;
		foreach ( $held as $row ) {
			if (
				( array() === $planned || ( $row['month'] >= $due_month && $row['month'] < $next ) )
				&& ( null === $found || $row['month'] > $found['month'] )
			) {
				$found = $row;
			}
		}
		return $found;
	}

	/**
	 * The assignments among some plan_rows() that are not done yet, each with the
	 * month it is for and who has it. Nobody has it (null) when the publisher is no
	 * longer a current one.
	 *
	 * @param list<array<string,mixed>> $plan_rows Rows of plan_rows().
	 * @return list<array<string,mixed>> The rows, with `month` (YYYY-MM) and `holder` (string or null).
	 */
	private static function open_rows( array $plan_rows ): array {
		$open   = array_values( array_filter( $plan_rows, self::is_open( ... ) ) );
		$people = self::participants_map( array_map( static fn ( array $row ): string => (string) ( $row['main_assignee_id'] ?? '' ), $open ) );
		$halls  = array() !== array_filter( array_column( $open, 'congregation_id' ) ) ? self::congregations_map() : array();
		foreach ( $open as $index => $row ) {
			$cong_id = (int) ( $row['congregation_id'] ?? 0 );
			$person  = $people[ (string) ( $row['main_assignee_id'] ?? '' ) ] ?? null;
			if ( $cong_id > 0 ) {
				$holder = $halls[ $cong_id ] ?? 'Other congregation';
			} else {
				$holder = true === ( $person['active'] ?? false ) ? $person['displayName'] : null;
			}
			$open[ $index ]['month']  = self::assignment_month( $row );
			$open[ $index ]['holder'] = $holder;
		}
		return $open;
	}

	/**
	 * Whether an assignment is not done yet.
	 *
	 * @param array<string,mixed> $row Assignment row.
	 */
	private static function is_open( array $row ): bool {
		return in_array( (string) ( $row['status'] ?? '' ), array( self::STATUS_ASSIGNED, self::STATUS_IN_PROGRESS ), true );
	}

	/**
	 * The oldest month up to the target month a card still waits for, or null.
	 *
	 * With planned months, doing the card settles its month and every month
	 * before it, and the months after it too when the card comes round less than
	 * once a year. Without them, the card is due so many months after it was last
	 * done, and at once when it never was.
	 *
	 * @param array<string,mixed>       $card       Card row.
	 * @param list<array<string,mixed>> $plan_rows  This card's rows of plan_rows().
	 * @param string                    $year_month YYYY-MM.
	 */
	private static function due_month( array $card, array $plan_rows, string $year_month ): ?string {
		$settled = self::settled_month( $card );
		foreach ( $plan_rows as $row ) {
			$done = self::is_done( $row ) ? self::done_month( $card, $row ) : '';
			if ( '' !== $done ) {
				$settled = self::later_month( $settled, self::settled_through( $card, $done ) );
			}
		}
		$planned = self::parse_months( (string) ( $card['scheduled_months'] ?? '' ) );
		for ( $month = self::add_months( $settled, 1 ); $month <= $year_month; $month = self::add_months( $month, 1 ) ) {
			if ( array() === $planned || in_array( (int) substr( $month, 5, 2 ), $planned, true ) ) {
				return $month;
			}
		}
		return null;
	}

	/**
	 * Whether our congregation looks after an active card.
	 *
	 * @param array<string,mixed> $card Card row.
	 */
	private static function is_ours( array $card ): bool {
		return 1 === (int) ( $card['active'] ?? 1 ) && (int) ( $card['congregation_id'] ?? 0 ) < 1;
	}

	/**
	 * Whether an assignment was reported done.
	 *
	 * @param array<string,mixed> $row Assignment row.
	 */
	private static function is_done( array $row ): bool {
		return in_array( (string) ( $row['status'] ?? '' ), array( self::STATUS_COMPLETED, self::STATUS_RECORDED ), true );
	}

	/**
	 * The month an assignment was done for (YYYY-MM), or '' when it is not known.
	 *
	 * @param array<string,mixed> $card Card row.
	 * @param array<string,mixed> $row  Assignment row that is done.
	 */
	private static function done_month( array $card, array $row ): string {
		$scheduled = (string) ( $row['scheduled_month'] ?? '' );
		$completed = substr( (string) ( $row['completed_date'] ?? '' ), 0, 7 );
		if ( array() === self::parse_months( (string) ( $card['scheduled_months'] ?? '' ) ) ) {
			return self::later_month( $scheduled, $completed );
		}
		return '' !== $scheduled ? $scheduled : $completed;
	}

	/**
	 * The last month that needs nothing more once a card was done or skipped for a month.
	 *
	 * A card with planned months and a frequency above a year waits that long after
	 * the planned month nearest to the one it was done for.
	 *
	 * @param array<string,mixed> $card  Card row.
	 * @param string              $month YYYY-MM.
	 */
	private static function settled_through( array $card, string $month ): string {
		$planned   = self::parse_months( (string) ( $card['scheduled_months'] ?? '' ) );
		$frequency = max( 1, (int) ( $card['frequency_months'] ?? 12 ) );
		if ( array() === $planned ) {
			return self::add_months( $month, $frequency - 1 );
		}
		if ( $frequency <= 12 ) {
			return $month;
		}
		for ( $apart = 0; $apart <= 6; $apart++ ) {
			foreach ( array( -$apart, $apart ) as $step ) {
				$turn = self::add_months( $month, $step );
				if ( in_array( (int) substr( $turn, 5, 2 ), $planned, true ) ) {
					return self::later_month( $month, self::add_months( $turn, $frequency - 1 ) );
				}
			}
		}
		return $month;
	}

	/**
	 * The last month that needs nothing more by what is stored on the card itself.
	 *
	 * @param array<string,mixed> $card Card row.
	 */
	private static function settled_month( array $card ): string {
		$stored = (string) ( $card['plan_settled_month'] ?? '' );
		return 1 === preg_match( '/^\d{4}-\d{2}$/', $stored ) ? $stored : self::add_months( self::current_month(), -1 );
	}

	/**
	 * What to store as `skipped_months` when a month is skipped: the newest ones, oldest first.
	 *
	 * @param array<string,mixed> $card  Card row.
	 * @param string              $month YYYY-MM.
	 */
	private static function skipped_with( array $card, string $month ): string {
		$months = array_filter( explode( ',', (string) ( $card['skipped_months'] ?? '' ) ) );
		$months = array_unique( array_merge( $months, array( $month ) ) );
		sort( $months, SORT_STRING );
		return implode( ',', array_slice( $months, -self::MAX_SKIPPED_MONTHS ) );
	}

	/**
	 * The months of a year a manager skipped for a card.
	 *
	 * @param array<string,mixed> $card Card row.
	 * @param int                 $year Four-digit year.
	 * @return list<int> 1-12.
	 */
	private static function skipped_in( array $card, int $year ): array {
		$out = array();
		foreach ( explode( ',', (string) ( $card['skipped_months'] ?? '' ) ) as $month ) {
			if ( str_starts_with( $month, $year . '-' ) ) {
				$out[] = (int) substr( $month, 5, 2 );
			}
		}
		return $out;
	}

	/**
	 * What to store as `plan_settled_month` when a card is changed. The oldest
	 * waiting month that was in the plan and still is stays due. Otherwise a changed
	 * plan, a restored card and a card another congregation hands back owe nothing
	 * from before this month.
	 *
	 * @param array<string,mixed> $before          Card row before the change.
	 * @param array               $planned         Planned months after the change.
	 * @phpstan-param list<int>   $planned
	 * @param int                 $frequency       Frequency in months after the change.
	 * @param bool                $active          Whether the card is active after the change.
	 * @param int|null            $congregation_id Other congregation after the change, if any.
	 */
	private static function settled_after_change( array $before, array $planned, int $frequency, bool $active, ?int $congregation_id ): string {
		$current  = self::current_month();
		$previous = self::add_months( $current, -1 );
		$settled  = self::settled_month( $before );
		if ( ! self::is_ours( $before ) ) {
			return $active && (int) $congregation_id < 1 ? self::later_month( $settled, $previous ) : $settled;
		}
		if (
			implode( ',', $planned ) === (string) ( $before['scheduled_months'] ?? '' )
			&& ( (int) ( $before['frequency_months'] ?? 12 ) === $frequency || ( array() !== $planned && max( $frequency, (int) ( $before['frequency_months'] ?? 12 ) ) <= 12 ) )
		) {
			return $settled;
		}
		$due = self::due_month( $before, self::plan_rows( (string) $before['id'] ), $current );
		if ( null !== $due ) {
			$old = self::parse_months( (string) ( $before['scheduled_months'] ?? '' ) );
			for ( $month = $due; $month <= $current; $month = self::add_months( $month, 1 ) ) {
				$number = (int) substr( $month, 5, 2 );
				if ( array() === $old ? array() === $planned : in_array( $number, $old, true ) && in_array( $number, $planned, true ) ) {
					return self::add_months( $month, -1 );
				}
			}
			return $previous;
		}
		return $settled >= $current ? $current : $previous;
	}

	/**
	 * Keep on the card that it was done, before its old assignment is removed.
	 *
	 * @param string $assignment_id Assignment ID.
	 * @throws \RuntimeException When the card cannot be read or written safely.
	 */
	private static function remember_done_month( string $assignment_id ): void {
		global $wpdb;
		$row = self::assignment_row( $assignment_id, false );
		if ( null === $row || ! self::is_done( $row ) ) {
			return;
		}
		$card = self::card_row( (string) ( $row['card_id'] ?? '' ), true );
		$done = null !== $card ? self::done_month( $card, $row ) : '';
		if ( null === $card || '' === $done ) {
			return;
		}
		$settled = self::settled_through( $card, $done );
		if ( strcmp( $settled, self::settled_month( $card ) ) > 0 ) {
			Db::assert_write(
				$wpdb->update( Tables::name( 'maintenance_cards' ), array( 'plan_settled_month' => $settled ), array( 'id' => (string) $card['id'] ) ),
				'The maintenance plan could not be updated.'
			);
		}
	}

	/**
	 * What the Due list needs to know of every assignment that was not cancelled.
	 * Not limited like the lists on screen: a card done long ago must not look overdue.
	 *
	 * @param string|null $card_id Only this card, or null for all.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When assignments cannot be read safely.
	 */
	private static function plan_rows( ?string $card_id = null ): array {
		global $wpdb;
		$table = Tables::name( 'maintenance_assignments' );
		Db::clear_error();
		$rows = null === $card_id
			? $wpdb->get_results( $wpdb->prepare( "SELECT id, card_id, status, scheduled_month, completed_date, due_date, created_at, main_assignee_id, congregation_id FROM %i WHERE status <> 'cancelled'", $table ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( "SELECT id, card_id, status, scheduled_month, completed_date, due_date, created_at, main_assignee_id, congregation_id FROM %i WHERE status <> 'cancelled' AND card_id = %s", $table, $card_id ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Maintenance assignments could not be read safely.' );
		}
		return array_values( $rows );
	}

	/**
	 * Keep the strongest status for a month of the yearly plan.
	 *
	 * @param string $existing Current status.
	 * @param string $next     Candidate status.
	 */
	private static function merge_month_status( string $existing, string $next ): string {
		$rank = array(
			''                       => 0,
			self::STATUS_ASSIGNED    => 1,
			self::STATUS_IN_PROGRESS => 2,
			self::STATUS_COMPLETED   => 3,
			self::STATUS_RECORDED    => 4,
		);
		return ( $rank[ $next ] ?? 0 ) >= ( $rank[ $existing ] ?? 0 ) ? $next : $existing;
	}

	/** This month in the site's own time zone (YYYY-MM). */
	private static function current_month(): string {
		return current_datetime()->format( 'Y-m' );
	}

	/**
	 * A month in words, for example October 2026.
	 *
	 * @param string $month YYYY-MM.
	 */
	private static function month_words( string $month ): string {
		return ( new \DateTimeImmutable( $month . '-01' ) )->format( 'F Y' );
	}

	/**
	 * The later of two months; '' counts as no month.
	 *
	 * @param string $a YYYY-MM or ''.
	 * @param string $b YYYY-MM or ''.
	 */
	private static function later_month( string $a, string $b ): string {
		return strcmp( $a, $b ) >= 0 ? $a : $b;
	}

	/**
	 * The month a number of months after (or before) another one.
	 *
	 * @param string $month  YYYY-MM.
	 * @param int    $months Months to add; negative to go back.
	 */
	private static function add_months( string $month, int $months ): string {
		$index = (int) substr( $month, 0, 4 ) * 12 + (int) substr( $month, 5, 2 ) - 1 + $months;
		return sprintf( '%04d-%02d', intdiv( $index, 12 ), $index % 12 + 1 );
	}

	// ------------------------------------------------------------------
	// Database & crypto primitives.
	// ------------------------------------------------------------------

	/**
	 * Read raw contact IDs from app_settings.
	 *
	 * @param bool $for_update Acquire row lock inside a transaction.
	 * @return array{khcId:?string,assistantId:?string,updatedAt:?string}
	 * @throws \RuntimeException When the contacts cannot be read safely.
	 */
	private static function read_raw_contacts( bool $for_update = false ): array {
		global $wpdb;
		Db::clear_error();
		$row = $for_update
			? $wpdb->get_row( $wpdb->prepare( 'SELECT setting_value, is_encrypted FROM %i WHERE setting_key = %s LIMIT 1 FOR UPDATE', Tables::name( 'settings' ), self::CONTACTS_SETTING_KEY ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT setting_value, is_encrypted FROM %i WHERE setting_key = %s LIMIT 1', Tables::name( 'settings' ), self::CONTACTS_SETTING_KEY ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The Kingdom Hall Contact could not be read safely.' );
		}
		if ( ! is_array( $row ) ) {
			return array(
				'khcId'       => null,
				'assistantId' => null,
				'updatedAt'   => null,
			);
		}
		$raw = (string) ( $row['setting_value'] ?? '' );
		if ( ! empty( $row['is_encrypted'] ) ) {
			$raw = self::safe_decrypt( $raw, self::CONTACTS_PURPOSE, self::CONTACTS_SETTING_KEY );
		}
		if ( '' === $raw ) {
			return array(
				'khcId'       => null,
				'assistantId' => null,
				'updatedAt'   => null,
			);
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array(
				'khcId'       => null,
				'assistantId' => null,
				'updatedAt'   => null,
			);
		}
		$khc  = isset( $decoded['khcId'] ) && is_string( $decoded['khcId'] ) && '' !== $decoded['khcId'] ? $decoded['khcId'] : null;
		$asst = isset( $decoded['assistantId'] ) && is_string( $decoded['assistantId'] ) && '' !== $decoded['assistantId'] ? $decoded['assistantId'] : null;
		$upd  = isset( $decoded['updatedAt'] ) && is_string( $decoded['updatedAt'] ) && '' !== $decoded['updatedAt'] ? $decoded['updatedAt'] : null;
		return array(
			'khcId'       => $khc,
			'assistantId' => $asst,
			'updatedAt'   => $upd,
		);
	}

	/**
	 * Persist encrypted contact IDs to app_settings.
	 *
	 * @param string|null $khc_id  KHC participant ID.
	 * @param string|null $asst_id Assistant participant ID.
	 * @param string      $now     UTC MySQL timestamp.
	 * @param int         $user_id WP user ID.
	 */
	private static function write_raw_contacts( ?string $khc_id, ?string $asst_id, string $now, int $user_id ): void {
		global $wpdb;
		$encoded   = Settings::stored_json(
			array(
				'khcId'       => $khc_id,
				'assistantId' => $asst_id,
				'updatedAt'   => $now,
			)
		);
		$encrypted = Crypto::encrypt( $encoded, self::CONTACTS_PURPOSE, self::CONTACTS_SETTING_KEY, null );
		Db::clear_error();
		Db::assert_write(
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (setting_key, setting_value, is_encrypted, key_id, updated_at, updated_by)
					 VALUES (%s, %s, 1, %s, %s, %d)
					 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_encrypted = VALUES(is_encrypted), key_id = VALUES(key_id), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)',
					Tables::name( 'settings' ),
					self::CONTACTS_SETTING_KEY,
					$encrypted,
					Crypto::key_id(),
					$now,
					$user_id
				)
			),
			'Maintenance contacts could not be saved.'
		);
	}

	/** Read last YYYY-MM for which due reminders were sent. */
	private static function read_due_notified_month(): string {
		$decoded = self::read_plain_setting( self::DUE_NOTIFIED_MONTH_KEY );
		return is_string( $decoded ) ? $decoded : '';
	}

	/**
	 * Persist YYYY-MM for which due reminders were sent.
	 *
	 * @param string $year_month YYYY-MM.
	 */
	private static function write_due_notified_month( string $year_month ): void {
		self::write_plain_setting( self::DUE_NOTIFIED_MONTH_KEY, $year_month );
	}

	/**
	 * Read an unencrypted JSON-encoded setting from app_settings.
	 *
	 * @param string $setting_key Setting key.
	 */
	private static function read_plain_setting( string $setting_key ): mixed {
		global $wpdb;
		Db::clear_error();
		$val = $wpdb->get_var(
			$wpdb->prepare( 'SELECT setting_value FROM %i WHERE setting_key = %s LIMIT 1', Tables::name( 'settings' ), $setting_key )
		);
		if ( Db::has_error() || ! is_string( $val ) ) {
			return null;
		}
		return json_decode( $val, true );
	}

	/**
	 * Persist an unencrypted JSON-encoded setting using the ASCII encoder.
	 *
	 * @param string $setting_key Setting key.
	 * @param mixed  $value       JSON-serializable value.
	 */
	private static function write_plain_setting( string $setting_key, mixed $value ): void {
		global $wpdb;
		$encoded = Settings::stored_json( $value );
		Db::clear_error();
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (setting_key, setting_value, is_encrypted, key_id, updated_at, updated_by)
				 VALUES (%s, %s, 0, NULL, %s, 0)
				 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
				Tables::name( 'settings' ),
				$setting_key,
				$encoded,
				Input::now()
			)
		);
	}

	/**
	 * Fetch all maintenance cards.
	 *
	 * @param bool $active_only Filter to active cards only.
	 * @param bool $for_update  Lock all cards inside a transaction.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When cards cannot be read safely.
	 */
	private static function card_rows( bool $active_only, bool $for_update = false ): array {
		global $wpdb;
		Db::clear_error();
		$table = Tables::name( 'maintenance_cards' );
		if ( $for_update ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY active DESC, sort_order ASC, title ASC FOR UPDATE', $table ), ARRAY_A );
		} elseif ( $active_only ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE active = 1 ORDER BY sort_order ASC, title ASC LIMIT %d', $table, self::MAX_CARDS ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY active DESC, sort_order ASC, title ASC LIMIT %d', $table, self::MAX_CARDS ), ARRAY_A );
		}
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Maintenance task cards could not be read safely.' );
		}
		return $rows;
	}

	/**
	 * Fetch one card row by ID.
	 *
	 * @param string $card_id    Card ID.
	 * @param bool   $for_update Acquire row lock inside a transaction.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When card cannot be read safely.
	 */
	private static function card_row( string $card_id, bool $for_update = false ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $for_update
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1 FOR UPDATE', Tables::name( 'maintenance_cards' ), $card_id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1', Tables::name( 'maintenance_cards' ), $card_id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Maintenance task card could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Lists of assignments as one, newest first, each assignment once.
	 *
	 * @param list<array<string,mixed>> ...$lists Assignment rows.
	 * @return list<array<string,mixed>>
	 */
	private static function merge_assignment_rows( array ...$lists ): array {
		$rows = array_values( array_column( array_merge( ...$lists ), null, 'id' ) );
		usort( $rows, static fn ( array $a, array $b ): int => strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) ) );
		return $rows;
	}

	/**
	 * Fetch recent assignments, and every older one that is not done yet.
	 *
	 * @param int $limit Max rows, without the older ones.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When assignments cannot be read safely.
	 */
	private static function assignment_rows( int $limit ): array {
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC LIMIT %d', Tables::name( 'maintenance_assignments' ), max( 1, min( self::MAX_ASSIGNMENTS, $limit ) ) ),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Maintenance assignments could not be read safely.' );
		}
		$open = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status IN ('assigned', 'in_progress') ORDER BY created_at DESC", Tables::name( 'maintenance_assignments' ) ), ARRAY_A );
		if ( Db::has_error() || ! is_array( $open ) ) {
			throw new \RuntimeException( 'Maintenance assignments could not be read safely.' );
		}
		return self::merge_assignment_rows( $rows, $open );
	}

	/**
	 * Fetch assignments where the participant is main assignee or helper, without cancelled ones.
	 *
	 * @param string $participant_id Publisher ID.
	 * @return list<array<string,mixed>>
	 * @throws \RuntimeException When assignments cannot be read safely.
	 */
	private static function assignments_for_participant( string $participant_id ): array {
		$pid = trim( $participant_id );
		if ( '' === $pid ) {
			return array();
		}
		global $wpdb;
		Db::clear_error();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status <> 'cancelled' AND (main_assignee_id = %s OR helper_ids_json LIKE %s) ORDER BY created_at DESC LIMIT 200",
				Tables::name( 'maintenance_assignments' ),
				$pid,
				'%' . ( method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $pid ) : addcslashes( $pid, '_%\\' ) ) . '%'
			),
			ARRAY_A
		);
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Maintenance assignments could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( self::is_assignment_member( $row, $pid ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * What somebody who leaves the congregation still has to do for the hall.
	 *
	 * @param string $participant_id Publisher ID.
	 * @return list<string>
	 * @throws \RuntimeException When it cannot be read safely.
	 */
	public static function open_duties( string $participant_id ): array {
		$contacts = self::read_raw_contacts();
		$lines    = array();
		if ( $contacts['khcId'] === $participant_id ) {
			$lines[] = 'Kingdom Hall Contact';
		}
		if ( $contacts['assistantId'] === $participant_id ) {
			$lines[] = 'Assistant of the Kingdom Hall Contact';
		}
		foreach ( self::assignments_for_participant( $participant_id ) as $row ) {
			if ( ! in_array( (string) $row['status'], array( self::STATUS_ASSIGNED, self::STATUS_IN_PROGRESS ), true ) ) {
				continue;
			}
			$title   = (string) ( self::decode_json_assoc( $row['card_snapshot_json'] ?? null )['title'] ?? 'Task card' );
			$lines[] = (string) $row['main_assignee_id'] === $participant_id ? $title : $title . ' (helper)';
		}
		return $lines;
	}

	/**
	 * Check whether a participant has any maintenance assignment that was not cancelled.
	 *
	 * @param string $participant_id Publisher ID.
	 */
	private static function participant_has_assignments( string $participant_id ): bool {
		return array() !== self::assignments_for_participant( $participant_id );
	}

	/**
	 * Check whether a participant is an active main assignee on any open assignment.
	 *
	 * @param string $participant_id Publisher ID.
	 * @throws \RuntimeException When assignment cannot be checked safely.
	 */
	private static function participant_is_active_main_assignee( string $participant_id ): bool {
		global $wpdb;
		Db::clear_error();
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE main_assignee_id = %s AND status IN ('assigned', 'in_progress') LIMIT 1",
				Tables::name( 'maintenance_assignments' ),
				$participant_id
			)
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Maintenance assignment could not be checked safely.' );
		}
		return is_string( $found ) && '' !== $found;
	}

	/**
	 * Check whether a participant is assigned to any task for a given card.
	 *
	 * @param string $participant_id Publisher ID.
	 * @param string $card_id        Card ID.
	 */
	private static function participant_assigned_to_card( string $participant_id, string $card_id ): bool {
		if ( '' === $participant_id ) {
			return false;
		}
		foreach ( self::assignments_for_participant( $participant_id ) as $row ) {
			if ( (string) ( $row['card_id'] ?? '' ) === $card_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fetch one assignment row by ID.
	 *
	 * @param string $assignment_id Assignment ID.
	 * @param bool   $for_update    Acquire row lock inside a transaction.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When assignment cannot be read safely.
	 */
	private static function assignment_row( string $assignment_id, bool $for_update ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $for_update
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1 FOR UPDATE', Tables::name( 'maintenance_assignments' ), $assignment_id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1', Tables::name( 'maintenance_assignments' ), $assignment_id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Maintenance assignment could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Fetch one helper request row by ID.
	 *
	 * @param string $request_id Request ID.
	 * @param bool   $for_update Acquire row lock inside a transaction.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When helper request cannot be read safely.
	 */
	private static function helper_request_row( string $request_id, bool $for_update = false ): ?array {
		global $wpdb;
		Db::clear_error();
		$row = $for_update
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1 FOR UPDATE', Tables::name( 'maintenance_helper_requests' ), $request_id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s LIMIT 1', Tables::name( 'maintenance_helper_requests' ), $request_id ), ARRAY_A );
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'Helper request could not be read safely.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Batch-load helper requests grouped by assignment ID.
	 *
	 * @param array $assignment_ids Assignment IDs.
	 * @phpstan-param list<string> $assignment_ids
	 * @return array<string,list<array<string,mixed>>>
	 * @throws \RuntimeException When helper requests cannot be read safely.
	 */
	private static function helper_requests_for_assignments( array $assignment_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $assignment_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$args         = array_merge( array( Tables::name( 'maintenance_helper_requests' ) ), $ids );
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Bounded generated %s placeholder list.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE assignment_id IN ($placeholders) ORDER BY created_at DESC LIMIT 1000",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Helper requests could not be read safely.' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['assignment_id'] ][] = $row;
		}
		return $out;
	}

	/**
	 * Resolve participant IDs to display name and current active status.
	 *
	 * @param array $ids Participant IDs.
	 * @phpstan-param list<string> $ids
	 * @return array<string,array{displayName:string,active:bool}>
	 * @throws \RuntimeException When participants cannot be read safely.
	 */
	private static function participants_map( array $ids ): array {
		$clean = array_values( array_unique( array_filter( array_map( 'trim', $ids ) ) ) );
		if ( array() === $clean ) {
			return array();
		}
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $clean ), '%s' ) );
		$args         = array_merge(
			array( Tables::name( 'participants' ), Tables::name( 'groups' ) ),
			$clean
		);
		Db::clear_error();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Bounded generated %s placeholder list.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id, p.first_name, p.last_name, p.active, p.leave_date,
				        (g.id IS NOT NULL AND g.active = 1 AND g.deleted_at IS NULL AND g.merged_into_group_id IS NULL) AS group_ok
				 FROM %i p
				 LEFT JOIN %i g ON g.id = p.group_id
				 WHERE p.id IN ($placeholders)",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( Db::has_error() || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Participants could not be read safely.' );
		}
		$today = Input::today();
		$out   = array();
		foreach ( $rows as $row ) {
			$leave                      = is_string( $row['leave_date'] ?? null ) ? trim( $row['leave_date'] ) : '';
			$current                    = 1 === (int) ( $row['active'] ?? 0 )
				&& 1 === (int) ( $row['group_ok'] ?? 0 )
				&& ( '' === $leave || $leave >= $today );
			$out[ (string) $row['id'] ] = array(
				'displayName' => self::format_name( (string) ( $row['first_name'] ?? '' ), (string) ( $row['last_name'] ?? '' ) ),
				'active'      => $current,
			);
		}
		return $out;
	}

	/**
	 * Those of some people who are current publishers.
	 *
	 * @param array $ids Participant IDs.
	 * @phpstan-param list<string> $ids
	 * @return list<string>
	 */
	private static function current_people( array $ids ): array {
		return array_map( 'strval', array_keys( array_filter( self::participants_map( $ids ), static fn ( array $person ): bool => $person['active'] ) ) );
	}

	/**
	 * Load a flat ID -> displayName map for assignments and helper requests.
	 *
	 * @param list<array<string,mixed>>               $assignments Assignment rows.
	 * @param array<string,list<array<string,mixed>>> $requests    Grouped helper requests.
	 * @return array<string,string>
	 */
	private static function load_assignment_names( array $assignments, array $requests = array() ): array {
		$ids = array();
		foreach ( $assignments as $a ) {
			$main = (string) ( $a['main_assignee_id'] ?? '' );
			if ( '' !== $main ) {
				$ids[] = $main;
			}
			foreach ( self::string_list( self::decode_json_list( $a['helper_ids_json'] ?? null ) ) as $hid ) {
				$ids[] = $hid;
			}
		}
		foreach ( $requests as $list ) {
			foreach ( $list as $req ) {
				$by = (string) ( $req['requested_by_participant_id'] ?? '' );
				if ( '' !== $by ) {
					$ids[] = $by;
				}
				foreach ( self::string_list( self::decode_json_list( $req['requested_participant_ids_json'] ?? null ) ) as $pid ) {
					$ids[] = $pid;
				}
			}
		}
		$map = self::participants_map( $ids );
		$out = array();
		foreach ( $map as $pid => $info ) {
			$out[ $pid ] = $info['displayName'];
		}
		return $out;
	}

	/** Read configured congregation name for PDF export header. */
	private static function congregation_name(): string {
		global $wpdb;
		Db::clear_error();
		$val = $wpdb->get_var(
			$wpdb->prepare( 'SELECT setting_value FROM %i WHERE setting_key = %s LIMIT 1', Tables::name( 'settings' ), 'congregationName' )
		);
		if ( Db::has_error() || ! is_string( $val ) ) {
			return '';
		}
		$decoded = json_decode( $val, true );
		return is_string( $decoded ) ? trim( $decoded ) : '';
	}

	/**
	 * Safely decrypt an optional envelope without leaking key errors to users.
	 *
	 * @param string $envelope  Ciphertext envelope.
	 * @param string $purpose   AEAD context.
	 * @param string $record_id AAD record ID.
	 */
	private static function safe_decrypt( string $envelope, string $purpose, string $record_id ): string {
		try {
			return Crypto::decrypt( $envelope, $purpose, $record_id, null );
		} catch ( \Throwable ) {
			do_action( 'clm_overseer_internal_error', 'maintenance', 'decrypt_failed' );
			return '';
		}
	}

	// ------------------------------------------------------------------
	// Validation & normalization helpers.
	// ------------------------------------------------------------------

	/**
	 * Validate a category key.
	 *
	 * @param string $category Untrusted category.
	 * @throws Domain_Error When category is invalid.
	 */
	private static function validate_category( string $category ): string {
		$key = strtolower( trim( $category ) );
		if ( ! isset( self::CATEGORIES[ $key ] ) ) {
			throw new Domain_Error( 'Invalid maintenance category.', 422, 'invalid_category' );
		}
		return $key;
	}

	/**
	 * Validate scheduled months (1..12).
	 *
	 * @param mixed $raw List of month numbers.
	 * @return list<int>
	 */
	private static function validate_scheduled_months( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $value ) {
			$m = is_numeric( $value ) ? (int) $value : 0;
			if ( $m >= 1 && $m <= 12 ) {
				$out[] = $m;
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out, SORT_NUMERIC );
		return $out;
	}

	/**
	 * Parse comma-separated month numbers.
	 *
	 * @param string $raw Comma-separated months.
	 * @return list<int>
	 */
	private static function parse_months( string $raw ): array {
		if ( '' === trim( $raw ) ) {
			return array();
		}
		return self::validate_scheduled_months( explode( ',', $raw ) );
	}

	/**
	 * Validate reminder lines.
	 *
	 * @param mixed $raw List of strings.
	 * @return list<string>
	 */
	private static function validate_reminders( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $line ) {
			$text = Input::text( $line, 500, 'Reminder', false );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}
		self::assert_at_most( $out, self::MAX_REMINDERS, 'A task card can have up to %1$d reminders; this one has %2$d. Shorten the list.' );
		return $out;
	}

	/**
	 * Validate checklist sections and items, ensuring stable item IDs.
	 *
	 * @param mixed $raw List of sections.
	 * @return list<array{heading:string,items:list<array{id:string,text:string}>,notes:list<string>}>
	 */
	private static function validate_checklist( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		$s   = 0;
		foreach ( $raw as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			++$s;
			$heading = Input::text( $section['heading'] ?? 'GENERAL', 160, 'Section heading', false );
			if ( '' === $heading ) {
				$heading = 'GENERAL';
			}
			$items = array();
			$i     = 0;
			$raw_i = is_array( $section['items'] ?? null ) ? $section['items'] : array();
			foreach ( $raw_i as $item ) {
				++$i;
				$text = is_array( $item ) ? Input::text( $item['text'] ?? '', 600, 'Checklist item', false ) : Input::text( $item, 600, 'Checklist item', false );
				if ( '' === $text ) {
					continue;
				}
				$item_id = ( is_array( $item ) && ! empty( $item['id'] ) ) ? Input::text( $item['id'], 64, 'Item ID', false ) : '';
				if ( '' === $item_id || ! preg_match( '/^[A-Za-z0-9_-]+$/', $item_id ) ) {
					$item_id = 's' . $s . '-i' . $i;
				}
				$items[] = array(
					'id'   => $item_id,
					'text' => $text,
				);
			}
			$notes = array();
			$raw_n = is_array( $section['notes'] ?? null ) ? $section['notes'] : array();
			foreach ( $raw_n as $note ) {
				$text = Input::text( $note, 600, 'Section note', false );
				if ( '' !== $text ) {
					$notes[] = $text;
				}
			}
			self::assert_at_most( $items, self::MAX_ITEMS_PER_SECTION, 'The section “%3$s” has %2$d items, and a section can have up to %1$d. Split it with another heading.', $heading );
			self::assert_at_most( $notes, self::MAX_NOTES_PER_SECTION, 'The section “%3$s” has %2$d notes, and a section can have up to %1$d. Put some of them under another heading.', $heading );
			if ( array() !== $items || array() !== $notes ) {
				$out[] = array(
					'heading' => $heading,
					'items'   => $items,
					'notes'   => $notes,
				);
			}
		}
		self::assert_at_most( $out, self::MAX_SECTIONS, 'A checklist can have up to %1$d sections; this one has %2$d. Put some of them together.' );
		return $out;
	}

	/**
	 * Refuse a list that is too long instead of cutting it without a word.
	 *
	 * @param array  $entries What was sent.
	 * @phpstan-param list<mixed> $entries
	 * @param int    $max     The most there can be.
	 * @param string $message Text with the limit (1), the number sent (2) and the heading (3).
	 * @param string $heading Section heading.
	 * @throws Domain_Error When there are too many.
	 */
	private static function assert_at_most( array $entries, int $max, string $message, string $heading = '' ): void {
		if ( count( $entries ) > $max ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
			throw new Domain_Error( sprintf( $message, $max, count( $entries ), $heading ), 422, 'list_too_long' );
		}
	}

	/**
	 * Ensure checklist sections and items all carry stable IDs.
	 *
	 * @param array $sections Raw checklist sections.
	 * @phpstan-param list<mixed> $sections
	 * @return list<array{heading:string,items:list<array{id:string,text:string}>,notes:list<string>}>
	 */
	private static function ensure_checklist_ids( array $sections ): array {
		$out = array();
		$s   = 0;
		foreach ( $sections as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			++$s;
			$items = array();
			$i     = 0;
			foreach ( is_array( $section['items'] ?? null ) ? $section['items'] : array() as $item ) {
				++$i;
				$text = is_array( $item ) ? (string) ( $item['text'] ?? '' ) : (string) $item;
				if ( '' === trim( $text ) ) {
					continue;
				}
				$item_id = is_array( $item ) && '' !== trim( (string) ( $item['id'] ?? '' ) ) ? trim( (string) $item['id'] ) : 's' . $s . '-i' . $i;
				$items[] = array(
					'id'   => $item_id,
					'text' => $text,
				);
			}
			$notes = array();
			foreach ( is_array( $section['notes'] ?? null ) ? $section['notes'] : array() as $n ) {
				$nt = trim( (string) $n );
				if ( '' !== $nt ) {
					$notes[] = $nt;
				}
			}
			$out[] = array(
				'heading' => (string) ( $section['heading'] ?? 'GENERAL' ),
				'items'   => $items,
				'notes'   => $notes,
			);
		}
		return $out;
	}

	/**
	 * Validate helper IDs, deduplicating and excluding the main assignee.
	 *
	 * @param mixed  $raw     Raw list.
	 * @param string $main_id Main assignee ID.
	 * @return list<string>
	 * @throws Domain_Error When too many helpers are supplied.
	 */
	private static function validate_helper_ids( mixed $raw, string $main_id ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $item ) {
			$id = Input::id( $item, 'helperId' );
			if ( $id !== $main_id ) {
				$out[] = $id;
			}
		}
		$out = array_values( array_unique( $out ) );
		if ( count( $out ) > self::MAX_HELPERS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
			throw new Domain_Error( sprintf( 'A task team can have at most %d helpers.', self::MAX_HELPERS ), 422, 'too_many_helpers' );
		}
		return $out;
	}

	/**
	 * Block removing a shared-hall congregation while active maintenance cards or open assignments reference it.
	 * Called by Settings::put() inside its transaction right after Hall_Duties::settle_congregations().
	 *
	 * @param list<array{id:int,name:string}> $kept_congregations Settled list that will be saved.
	 * @throws Domain_Error When a removed congregation still holds maintenance cards or open assignments.
	 * @throws \RuntimeException When maintenance tables cannot be read safely.
	 */
	public static function assert_congregations_removable( array $kept_congregations ): void {
		global $wpdb;
		$kept_ids = array();
		foreach ( $kept_congregations as $entry ) {
			if ( isset( $entry['id'] ) ) {
				$kept_ids[ (int) $entry['id'] ] = true;
			}
		}
		$current = self::congregations_map();
		$removed = array();
		foreach ( $current as $id => $name ) {
			if ( ! isset( $kept_ids[ $id ] ) ) {
				$removed[ $id ] = $name;
			}
		}
		if ( array() === $removed ) {
			return;
		}
		$cards_tbl = Tables::name( 'maintenance_cards' );
		$asg_tbl   = Tables::name( 'maintenance_assignments' );
		foreach ( $removed as $id => $name ) {
			Db::clear_error();
			$card_count = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE congregation_id = %d AND active = 1 FOR UPDATE', $cards_tbl, $id )
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'Maintenance task cards could not be checked safely.' );
			}
			if ( $card_count > 0 ) {
				$message = sprintf(
					'%1$s is still assigned %2$s in Maintenance. Reassign %3$s before removing %1$s.',
					$name,
					1 === $card_count ? '1 task card' : $card_count . ' task cards',
					1 === $card_count ? 'it' : 'them'
				);
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
				throw new Domain_Error( $message, 409, 'hall_congregation_has_maintenance' );
			}
			Db::clear_error();
			$open_count = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE congregation_id = %d AND status IN ('assigned', 'in_progress') FOR UPDATE", $asg_tbl, $id )
			);
			if ( Db::has_error() ) {
				throw new \RuntimeException( 'Maintenance assignments could not be checked safely.' );
			}
			if ( $open_count > 0 ) {
				$message = sprintf(
					'%1$s still has %2$s in Maintenance. Reassign or cancel %3$s before removing %1$s.',
					$name,
					1 === $open_count ? '1 open task assignment' : $open_count . ' open task assignments',
					1 === $open_count ? 'it' : 'them'
				);
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
				throw new Domain_Error( $message, 409, 'hall_congregation_has_maintenance' );
			}
		}
	}

	/**
	 * The other congregations sharing the Kingdom Hall, reusing Settings & Privacy.
	 *
	 * @return list<array{id:int,name:string}>
	 */
	private static function congregations_list(): array {
		return Hall_Duties::congregations();
	}

	/**
	 * Map listed congregation ID -> display name.
	 *
	 * @param list<array{id:int,name:string}>|null $congregations Optional preloaded list.
	 * @return array<int,string>
	 */
	private static function congregations_map( ?array $congregations = null ): array {
		$items = null !== $congregations ? $congregations : self::congregations_list();
		$map   = array();
		foreach ( $items as $entry ) {
			if ( isset( $entry['id'], $entry['name'] ) ) {
				$map[ (int) $entry['id'] ] = (string) $entry['name'];
			}
		}
		return $map;
	}

	/**
	 * Lock hallCongregations inside a transaction so a removed congregation cannot be assigned concurrently.
	 *
	 * @return list<array{id:int,name:string}>
	 * @throws \RuntimeException When the list cannot be read safely.
	 */
	private static function locked_congregations(): array {
		global $wpdb;
		Db::clear_error();
		$wpdb->get_var(
			$wpdb->prepare( 'SELECT setting_key FROM %i WHERE setting_key = %s FOR UPDATE', Tables::name( 'settings' ), 'hallCongregations' )
		);
		if ( Db::has_error() ) {
			throw new \RuntimeException( 'The congregations at the hall could not be read safely.' );
		}
		Congregation_Profile::reset();
		return self::congregations_list();
	}

	/**
	 * Validate a congregationId against the hall's listed congregations (keeping an already-stored removed ID intact).
	 *
	 * @param mixed                                $raw        Untrusted congregationId.
	 * @param int|null                             $stored_id  Currently saved ID, if any.
	 * @param list<array{id:int,name:string}>|null $listed     Optional locked list.
	 * @throws Domain_Error When the congregation ID is invalid.
	 */
	private static function validate_congregation_id( mixed $raw, ?int $stored_id, ?array $listed = null ): ?int {
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		if ( ! is_int( $raw ) && ! ( is_string( $raw ) && ctype_digit( $raw ) ) ) {
			throw new Domain_Error( 'Choose a congregation listed for the hall, or leave it with our congregation.', 400, 'invalid_hall_congregation' );
		}
		$id  = (int) $raw;
		$map = self::congregations_map( $listed );
		if ( $id > 0 && ( isset( $map[ $id ] ) || ( null !== $stored_id && $id === $stored_id ) ) ) {
			return $id;
		}
		throw new Domain_Error( 'Choose a congregation listed for the hall, or leave it with our congregation.', 400, 'invalid_hall_congregation' );
	}

	/**
	 * Validate an optional Y-m-d date.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $field Label.
	 */
	private static function optional_date( mixed $value, string $field ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		return self::required_date( $value, $field );
	}

	/**
	 * Validate a required Y-m-d date.
	 *
	 * @param mixed  $value Raw value.
	 * @param string $field Label.
	 * @throws Domain_Error When date is invalid.
	 */
	private static function required_date( mixed $value, string $field ): string {
		$s = is_string( $value ) ? trim( $value ) : '';
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error message.
			throw new Domain_Error( sprintf( '%s must be a valid YYYY-MM-DD date.', $field ), 422, 'invalid_date' );
		}
		return $s;
	}

	/**
	 * Validate an optional YYYY-MM month.
	 *
	 * @param mixed $value Raw value.
	 * @throws Domain_Error When month is invalid.
	 */
	private static function optional_month( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$s = is_string( $value ) ? trim( $value ) : '';
		if ( ! preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $s ) ) {
			throw new Domain_Error( 'Scheduled month must be YYYY-MM.', 422, 'invalid_month' );
		}
		return $s;
	}

	/**
	 * Decode a base64-encoded PDF. Private_Media checks the file itself.
	 *
	 * @param string $b64 Raw base64 (or data URL).
	 * @throws \RuntimeException When it can't be decoded; see pdf_problem().
	 */
	private static function decode_pdf_base64( string $b64 ): string {
		$clean = trim( $b64 );
		if ( str_contains( $clean, ',' ) && str_starts_with( $clean, 'data:' ) ) {
			$clean = substr( $clean, (int) strpos( $clean, ',' ) + 1 );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding uploaded PDF bytes.
		$bytes = base64_decode( $clean, true );
		if ( false === $bytes || '' === $bytes ) {
			throw new \RuntimeException( 'media-signature-invalid' );
		}
		return $bytes;
	}

	/**
	 * Check a task card code somebody typed or pasted. The column holds ASCII only.
	 *
	 * @param mixed $raw Raw code.
	 * @throws Domain_Error When it is too long or has other characters.
	 */
	private static function validate_code( mixed $raw ): string {
		$code = self::normalize_code( Input::text( $raw, 64, 'Card code', false ) );
		if ( strlen( $code ) > 32 || 1 !== preg_match( '#^[A-Z0-9._/-]*$#D', $code ) ) {
			throw new Domain_Error( 'The card code can have up to 32 characters: letters A to Z, digits, and . - _ /', 422, 'invalid_code' );
		}
		return $code;
	}

	/**
	 * Normalize a task card code (e.g. "e x – 0 1" -> "EX-01"). Word and many PDFs
	 * write a typographic dash.
	 *
	 * @param string $raw Raw code.
	 */
	public static function normalize_code( string $raw ): string {
		$dashes = (string) preg_replace( '/[\x{2010}-\x{2015}\x{2212}\x{FE58}\x{FE63}\x{FF0D}]/u', '-', $raw );
		return strtoupper( (string) preg_replace( '/[\s\p{Z}]+/u', '', $dashes ) );
	}

	/**
	 * Normalize a title for matching imported PDFs to the cards there are.
	 *
	 * @param string $raw Raw title.
	 */
	public static function normalize_title( string $raw ): string {
		$lower = strtolower( trim( $raw ) );
		$lower = str_replace( '&', ' and ', $lower );
		$lower = (string) preg_replace( '/[^a-z0-9]+/', ' ', $lower );
		$words = array_filter( explode( ' ', trim( $lower ) ) );
		$norm  = array();
		foreach ( $words as $w ) {
			$norm[] = ( strlen( $w ) > 3 && str_ends_with( $w, 's' ) ) ? substr( $w, 0, -1 ) : $w;
		}
		return implode( ' ', $norm );
	}

	/**
	 * Format a publisher's display name.
	 *
	 * @param string $first First name.
	 * @param string $last  Last name.
	 */
	private static function format_name( string $first, string $last ): string {
		$name = trim( $first . ' ' . $last );
		return '' !== $name ? $name : 'Publisher';
	}

	/**
	 * Decode a JSON list safely.
	 *
	 * @param mixed $raw JSON string.
	 * @return list<mixed>
	 */
	private static function decode_json_list( mixed $raw ): array {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return array();
		}
		$val = json_decode( $raw, true );
		return is_array( $val ) && array_is_list( $val ) ? $val : array();
	}

	/**
	 * Decode a JSON associative object safely.
	 *
	 * @param mixed $raw JSON string.
	 * @return array<string,mixed>
	 */
	private static function decode_json_assoc( mixed $raw ): array {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return array();
		}
		$val = json_decode( $raw, true );
		return is_array( $val ) ? $val : array();
	}

	/**
	 * Cast a list of values to non-empty trimmed strings.
	 *
	 * @param array $items Raw items.
	 * @phpstan-param list<mixed> $items
	 * @return list<string>
	 */
	private static function string_list( array $items ): array {
		$out = array();
		foreach ( $items as $v ) {
			if ( is_string( $v ) && '' !== trim( $v ) ) {
				$out[] = trim( $v );
			}
		}
		return $out;
	}
}
