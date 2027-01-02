<?php
/**
 * Plain words for the entries of the Audit Log.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the codes the audit log keeps (action, object type and outcome) into
 * the words and the categories the Audit Log page shows.
 *
 * Every action the plugin records has its label here: AuditLabelsTest collects
 * the actions from the source code and fails when one is missing.
 */
final class Audit_Labels {
	/** The category of everything that belongs to no other one. */
	private const OTHER = 'system';

	/**
	 * Start of the action code => category. The first that fits counts, so a
	 * narrower start stands before a wider one.
	 *
	 * @var array<string,string>
	 */
	private const CATEGORY_PREFIXES = array(
		'mobile.'                     => 'mobile',
		'web_push.'                   => 'mobile',
		'emergency.deletion_request.' => 'privacy',
		'privacy.'                    => 'privacy',
		'privacy_notice.'             => 'privacy',
		'access.'                     => 'security',
		'crypto.'                     => 'security',
		'public_form.'                => 'security',
		'report_delegate.'            => 'security',
		'sensitive.'                  => 'security',
		'special_assignments.'        => 'security',
		'group.'                      => 'groups',
		'group_visits.'               => 'groups',
		'participant.'                => 'participants',
		'publisher_record.'           => 'participants',
		'auxiliary_pioneer.'          => 'participants',
		'pioneer_hours.'              => 'participants',
		'shepherding.'                => 'participants',
		'emergency.'                  => 'emergency',
		'emergency_info_request.'     => 'emergency',
		'schedule.'                   => 'schedule',
		'assignment_notice.'          => 'schedule',
		'attendance.'                 => 'schedule',
		'event.'                      => 'schedule',
		'hall_duties.'                => 'schedule',
		'maintenance.'                => 'schedule',
		'private_media.maintenance_'  => 'schedule',
		'memorial_attendance.'        => 'schedule',
		'schedule_draft.'             => 'schedule',
		'service_schedule.'           => 'schedule',
		'support.'                    => 'schedule',
		'watchtower_conductor.'       => 'schedule',
		'analysis_report.'            => 'field_service',
		'branch_report.'              => 'field_service',
		'field_service.'              => 'field_service',
		'field_service_meeting.'      => 'field_service',
		'field_service_meetings.'     => 'field_service',
		'public_witnessing.'          => 'field_service',
		'statistics.'                 => 'field_service',
		'private_media.announcement_' => 'notices',
		'announcement.'               => 'notices',
		'private_media.download'      => 'talks',
		'private_media.upload'        => 'talks',
		'public_talks.'               => 'talks',
		'talk.'                       => 'talks',
		'territory.'                  => 'territories',
		'settings.'                   => 'settings',
	);

	/**
	 * Choice in the outcome filter => the codes it stands for.
	 *
	 * @var array<string,list<string>>
	 */
	private const OUTCOMES = array(
		'success'  => array( 'success', 'no_change' ),
		'started'  => array( 'started' ),
		'failure'  => array( 'failure', 'error' ),
		'rejected' => array( 'rejected' ),
	);

	/**
	 * Cached category labels keyed by locale.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static array $category_labels_cache = array();

	/**
	 * Cached action labels keyed by locale.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static array $action_labels_cache = array();

	/**
	 * Cached object type labels keyed by locale.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static array $object_labels_cache = array();

	/**
	 * Cached outcome labels keyed by locale.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static array $outcome_labels_cache = array();

	/** Drop the per-request label caches (tests and locale/gettext overrides). */
	public static function clear_cache(): void {
		self::$category_labels_cache = array();
		self::$action_labels_cache   = array();
		self::$object_labels_cache   = array();
		self::$outcome_labels_cache  = array();
	}

	/**
	 * The words for one entry.
	 *
	 * @param string $action      Action code.
	 * @param string $object_type Object type code.
	 * @param string $outcome     Outcome code.
	 * @return array{actionLabel:string,category:string,categoryLabel:string,objectLabel:string,outcomeLabel:string}
	 */
	public static function describe( string $action, string $object_type, string $outcome ): array {
		$category = self::category( $action );
		return array(
			'actionLabel'   => self::action_label( $action ),
			'category'      => $category,
			'categoryLabel' => self::category_labels()[ $category ],
			'objectLabel'   => self::object_label( $object_type ),
			'outcomeLabel'  => self::outcome_label( $outcome ),
		);
	}

	/**
	 * The categories for the filter, in order.
	 *
	 * @return list<array{value:string,label:string}>
	 */
	public static function category_options(): array {
		$options = array();
		foreach ( self::category_labels() as $value => $label ) {
			$options[] = array(
				'value' => $value,
				'label' => $label,
			);
		}
		return $options;
	}

	/**
	 * The outcomes for the filter, in order.
	 *
	 * @return list<array{value:string,label:string}>
	 */
	public static function outcome_options(): array {
		return array_map(
			static fn ( string $outcome ): array => array(
				'value' => $outcome,
				'label' => self::outcome_label( $outcome ),
			),
			array_keys( self::OUTCOMES )
		);
	}

	/**
	 * The outcome codes of one choice in the filter, or of all of them.
	 *
	 * @param string|null $choice Choice of outcome_options(), or null for all.
	 * @return list<string>
	 */
	public static function outcome_codes( ?string $choice = null ): array {
		return null === $choice ? array_merge( ...array_values( self::OUTCOMES ) ) : ( self::OUTCOMES[ $choice ] ?? array() );
	}

	/**
	 * The category of an action.
	 *
	 * @param string $action Action code.
	 */
	public static function category( string $action ): string {
		foreach ( self::CATEGORY_PREFIXES as $prefix => $category ) {
			if ( str_starts_with( $action, $prefix ) ) {
				return $category;
			}
		}
		return self::OTHER;
	}

	/**
	 * What a search word is looked for in, for an action: the words the page
	 * shows for it, and its code.
	 *
	 * @param string $action Action code.
	 */
	public static function action_search_text( string $action ): string {
		return self::fold( self::action_label( $action ) . ' ' . self::category_labels()[ self::category( $action ) ] . ' ' . $action );
	}

	/**
	 * What a search word is looked for in, for an object type.
	 *
	 * @param string $object_type Object type code.
	 */
	public static function object_search_text( string $object_type ): string {
		return self::fold( self::object_label( $object_type ) . ' ' . $object_type );
	}

	/**
	 * What a search word is looked for in, for an outcome.
	 *
	 * @param string $outcome Outcome code.
	 */
	public static function outcome_search_text( string $outcome ): string {
		return self::fold( self::outcome_label( $outcome ) . ' ' . $outcome );
	}

	/**
	 * Text to compare a search with: small letters without accents, so that
	 * "zoe" also finds "Zoë".
	 *
	 * @param string $text Any text.
	 */
	public static function fold( string $text ): string {
		return mb_strtolower( remove_accents( $text ), 'UTF-8' );
	}

	/**
	 * The label of an action.
	 *
	 * @param string $action Action code.
	 */
	private static function action_label( string $action ): string {
		return self::action_labels()[ $action ] ?? self::words( $action );
	}

	/**
	 * The label of an object type.
	 *
	 * @param string $object_type Object type code.
	 */
	private static function object_label( string $object_type ): string {
		return self::object_labels()[ $object_type ] ?? self::words( $object_type );
	}

	/**
	 * The label of an outcome.
	 *
	 * @param string $outcome Outcome code.
	 */
	private static function outcome_label( string $outcome ): string {
		return self::outcome_labels()[ $outcome ] ?? self::words( $outcome );
	}

	/**
	 * Active locale key for per-request label map caching.
	 */
	private static function current_locale(): string {
		if ( function_exists( 'determine_locale' ) ) {
			$locale = (string) determine_locale();
			if ( '' !== $locale ) {
				return $locale;
			}
		}
		if ( function_exists( 'get_locale' ) ) {
			$locale = (string) get_locale();
			if ( '' !== $locale ) {
				return $locale;
			}
		}
		return 'default';
	}

	/**
	 * The labels of all known outcomes.
	 *
	 * @return array<string,string>
	 */
	private static function outcome_labels(): array {
		$locale = self::current_locale();
		if ( ! isset( self::$outcome_labels_cache[ $locale ] ) ) {
			$failed                                = __( 'Failed', 'clm-overseer-suite' );
			self::$outcome_labels_cache[ $locale ] = array(
				'success'   => __( 'Done', 'clm-overseer-suite' ),
				'started'   => __( 'Started', 'clm-overseer-suite' ),
				'failure'   => $failed,
				'error'     => $failed,
				'no_change' => __( 'Nothing to change', 'clm-overseer-suite' ),
				'rejected'  => __( 'Refused', 'clm-overseer-suite' ),
			);
		}
		return self::$outcome_labels_cache[ $locale ];
	}

	/**
	 * A code as words, for one without a label: an entry of an older version.
	 *
	 * @param string $code Code with dots and underscores.
	 */
	private static function words( string $code ): string {
		return ucfirst( trim( (string) preg_replace( '/[._:-]+/', ' ', $code ) ) );
	}

	/**
	 * The categories, in the order of the filter.
	 *
	 * @return array<string,string>
	 */
	private static function category_labels(): array {
		$locale = self::current_locale();
		if ( ! isset( self::$category_labels_cache[ $locale ] ) ) {
			self::$category_labels_cache[ $locale ] = array(
				'mobile'        => __( 'Mobile App', 'clm-overseer-suite' ),
				'participants'  => __( 'Participants', 'clm-overseer-suite' ),
				'groups'        => __( 'Groups', 'clm-overseer-suite' ),
				'schedule'      => __( 'Meetings & Duties', 'clm-overseer-suite' ),
				'talks'         => __( 'Public Talks', 'clm-overseer-suite' ),
				'field_service' => __( 'Field Service & Reports', 'clm-overseer-suite' ),
				'territories'   => __( 'Territories', 'clm-overseer-suite' ),
				'notices'       => __( 'Notice Board', 'clm-overseer-suite' ),
				'emergency'     => __( 'Emergency', 'clm-overseer-suite' ),
				'privacy'       => __( 'Privacy', 'clm-overseer-suite' ),
				'security'      => __( 'Security & Access', 'clm-overseer-suite' ),
				'settings'      => __( 'Settings', 'clm-overseer-suite' ),
				self::OTHER     => __( 'System', 'clm-overseer-suite' ),
			);
		}
		return self::$category_labels_cache[ $locale ];
	}

	/**
	 * The labels of all actions the plugin records.
	 *
	 * @return array<string,string>
	 */
	private static function action_labels(): array {
		$locale = self::current_locale();
		if ( isset( self::$action_labels_cache[ $locale ] ) ) {
			return self::$action_labels_cache[ $locale ];
		}
		self::$action_labels_cache[ $locale ] = array(
			// Mobile app.
			'mobile.auth.failed'                           => __( 'Phone sign-in refused', 'clm-overseer-suite' ),
			'mobile.auth.throttled'                        => __( 'Phone sign-ins stopped for a while: too many tries', 'clm-overseer-suite' ),
			'mobile.pairing.create'                        => __( 'Phone pairing code made', 'clm-overseer-suite' ),
			'mobile.pairing.revoke'                        => __( 'Phone pairing code cancelled', 'clm-overseer-suite' ),
			'mobile.pairing.failed'                        => __( 'Phone pairing refused', 'clm-overseer-suite' ),
			'mobile.pairing.throttled'                     => __( 'Phone pairing stopped for a while: too many tries', 'clm-overseer-suite' ),
			'mobile.connect_link.create'                   => __( 'Connect link made', 'clm-overseer-suite' ),
			'mobile.connect_link.redeem'                   => __( 'Connect link used', 'clm-overseer-suite' ),
			'mobile.connect_link.revoke'                   => __( 'Connect link cancelled', 'clm-overseer-suite' ),
			'mobile.device.paired'                         => __( 'Phone connected', 'clm-overseer-suite' ),
			'mobile.device.disconnect'                     => __( 'Phone disconnected by its owner', 'clm-overseer-suite' ),
			'mobile.device.revoke'                         => __( 'Phone disconnected by an administrator', 'clm-overseer-suite' ),
			'mobile.device.clear'                          => __( 'Disconnected phone removed from the list', 'clm-overseer-suite' ),
			'mobile.device.scopes_upgraded'                => __( 'Phone permissions updated', 'clm-overseer-suite' ),
			'mobile.refresh.recovered'                     => __( 'Phone sign-in renewed after a lost answer', 'clm-overseer-suite' ),
			'mobile.refresh.reuse'                         => __( 'Old phone sign-in used again and blocked', 'clm-overseer-suite' ),
			'mobile.emergency.contacts'                    => __( 'Emergency contacts opened on a phone', 'clm-overseer-suite' ),
			'mobile.emergency.list'                        => __( 'Emergency list opened on a phone', 'clm-overseer-suite' ),
			'mobile.emergency.self_confirm'                => __( 'Own emergency information confirmed on a phone', 'clm-overseer-suite' ),
			'mobile.emergency.self_read'                   => __( 'Own emergency information opened on a phone', 'clm-overseer-suite' ),
			'mobile.emergency.self_write'                  => __( 'Own emergency information saved on a phone', 'clm-overseer-suite' ),
			'mobile.families.list'                         => __( 'Families list opened on a phone', 'clm-overseer-suite' ),
			'mobile.participants.list'                     => __( 'Publisher list opened on a phone', 'clm-overseer-suite' ),
			'mobile.field_service.report_pdf'              => __( 'Field service report PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.field_service_meetings.schedule_pdf'   => __( 'Field service meetings PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.group_visits.schedule_pdf'             => __( 'Group visits PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.maintenance.assignment_pdf'            => __( 'Maintenance task PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.maintenance.card_pdf'                  => __( 'Original maintenance card PDF opened on a phone', 'clm-overseer-suite' ),
			'mobile.maintenance.yearly_schedule_pdf'       => __( 'Yearly maintenance plan PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.hall_duties.rota_pdf'                  => __( 'Hall cleaning rota PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.public_talks.schedule_pdf'             => __( 'Public talks PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.public_talks.away_schedule_pdf'        => __( 'Away talks PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.schedule.slip_pdf'                     => __( 'Assignment slip (S-89) PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.publisher_territories.list'            => __( 'Own territory cards opened on a phone', 'clm-overseer-suite' ),
			'mobile.publisher_territories.card'            => __( 'Own territory card opened on a phone', 'clm-overseer-suite' ),
			'mobile.publisher_territories.preview'         => __( 'Own territory map opened on a phone', 'clm-overseer-suite' ),
			'mobile.territory_assignment.complete'         => __( 'Territory marked as completed on a phone', 'clm-overseer-suite' ),
			'mobile.territory_cards.list'                  => __( 'Territory cards listed on a phone', 'clm-overseer-suite' ),
			'mobile.territory_card.reveal'                 => __( 'Territory card opened on a phone', 'clm-overseer-suite' ),
			'mobile.territory_card.preview'                => __( 'Territory map opened on a phone', 'clm-overseer-suite' ),
			'mobile.territory_record.pdf'                  => __( 'Territory record (S-13) PDF made on a phone', 'clm-overseer-suite' ),
			'mobile.territory_servant.state'               => __( 'Territory servant overview opened on a phone', 'clm-overseer-suite' ),
			'mobile.territory_servant.card'                => __( 'Territory card opened by the territory servant on a phone', 'clm-overseer-suite' ),
			'mobile.territory_servant.preview'             => __( 'Territory map opened by the territory servant on a phone', 'clm-overseer-suite' ),
			'web_push.subscribe'                           => __( 'Notifications switched on in the web app', 'clm-overseer-suite' ),
			'web_push.unsubscribe'                         => __( 'Notifications switched off in the web app', 'clm-overseer-suite' ),

			// Privacy.
			'privacy.wordpress_access_erasure_started'     => __( 'Removal of a WordPress user’s access started', 'clm-overseer-suite' ),
			'privacy.wordpress_access_erased'              => __( 'WordPress user’s access removed', 'clm-overseer-suite' ),
			'privacy.wordpress_export'                     => __( 'WordPress user’s personal data exported', 'clm-overseer-suite' ),
			'privacy.support_digest_recipient_cleared'     => __( 'Support roster email recipient removed', 'clm-overseer-suite' ),
			'privacy_notice.read'                          => __( 'Privacy notice marked as read', 'clm-overseer-suite' ),
			'privacy_notice.update'                        => __( 'Privacy notice changed', 'clm-overseer-suite' ),
			'emergency.deletion_request.reveal'            => __( 'Request to delete emergency information opened', 'clm-overseer-suite' ),
			'emergency.deletion_request.resolve'           => __( 'Request to delete emergency information answered', 'clm-overseer-suite' ),
			'emergency.public_deletion_requested'          => __( 'Deletion of emergency information asked for', 'clm-overseer-suite' ),

			// Security and access.
			'access.capabilities_change_started'           => __( 'Change of a user’s access started', 'clm-overseer-suite' ),
			'access.capabilities_updated'                  => __( 'User’s access changed', 'clm-overseer-suite' ),
			'access.capabilities_change_compensated'       => __( 'User’s access put back after a failed change', 'clm-overseer-suite' ),
			'access.groups_directory.view'                 => __( 'Groups opened on Roles & Access', 'clm-overseer-suite' ),
			'access.users_directory.view'                  => __( 'Users opened on Roles & Access', 'clm-overseer-suite' ),
			'access.groups_updated'                        => __( 'User’s groups changed', 'clm-overseer-suite' ),
			'access.participant_link_directory_view'       => __( 'Publisher links opened on Roles & Access', 'clm-overseer-suite' ),
			'access.participant_link_updated'              => __( 'User linked to a publisher, or unlinked', 'clm-overseer-suite' ),
			'access.special_assignment_assigned'           => __( 'Special duty given to a user', 'clm-overseer-suite' ),
			'access.special_assignment_revoked'            => __( 'Special duty taken from a user', 'clm-overseer-suite' ),
			'access.territory_servant_changed'             => __( 'User’s territory servant access changed', 'clm-overseer-suite' ),
			'access.secretary_profile_expanded'            => __( 'Secretary’s access updated by an upgrade', 'clm-overseer-suite' ),
			'access.shepherding_capability_added'          => __( 'Shepherding access added by an upgrade', 'clm-overseer-suite' ),
			'access.role_policy_migration_started'         => __( 'Update of a user’s role started by an upgrade', 'clm-overseer-suite' ),
			'access.role_policy_migrated'                  => __( 'User’s role updated by an upgrade', 'clm-overseer-suite' ),
			'access.role_policy_migration_failed'          => __( 'Update of a user’s role by an upgrade failed', 'clm-overseer-suite' ),
			'access.legacy_bootstrap_scopes_retired'       => __( 'Old first-setup access removed by an upgrade', 'clm-overseer-suite' ),
			'access.user_deleted'                          => __( 'Access ended: WordPress user deleted', 'clm-overseer-suite' ),
			'access.user_removed_from_site'                => __( 'Access ended: user removed from this site', 'clm-overseer-suite' ),
			'special_assignments.view'                     => __( 'Special duties opened', 'clm-overseer-suite' ),
			'report_delegate.create'                       => __( 'Permission to report for someone else given', 'clm-overseer-suite' ),
			'report_delegate.revoke'                       => __( 'Permission to report for someone else taken back', 'clm-overseer-suite' ),
			'sensitive.bootstrap_legacy_binding_started'   => __( 'First-setup sign-in check started', 'clm-overseer-suite' ),
			'sensitive.bootstrap_legacy_bound'             => __( 'First-setup sign-in confirmed', 'clm-overseer-suite' ),
			'sensitive.bootstrap_consumed'                 => __( 'First setup of access finished', 'clm-overseer-suite' ),
			'sensitive.bootstrap_consumption_failed'       => __( 'First setup of access failed', 'clm-overseer-suite' ),
			'crypto.decrypt_failed'                        => __( 'Protected information could not be read', 'clm-overseer-suite' ),
			'public_form.post_commit_listener_failed'      => __( 'Public form: follow-up after saving failed', 'clm-overseer-suite' ),
			'public_form.session_attempt_rollback_failed'  => __( 'Public form: failed try could not be recorded', 'clm-overseer-suite' ),
			'public_form.session_exchange_rejected'        => __( 'Public form: link refused', 'clm-overseer-suite' ),
			'public_form.session_exchange_rollback_failed' => __( 'Public form: opening could not be undone after an error', 'clm-overseer-suite' ),
			'public_form.session_exchange_throttled'       => __( 'Public form: stopped for a while, link tried too often', 'clm-overseer-suite' ),
			'public_form.session_extend_rejected'          => __( 'Public form: more time refused', 'clm-overseer-suite' ),
			'public_form.session_extend_rollback_failed'   => __( 'Public form: more time could not be undone after an error', 'clm-overseer-suite' ),
			'public_form.session_extend_throttled'         => __( 'Public form: stopped for a while, more time asked too often', 'clm-overseer-suite' ),
			'public_form.submission_rejected'              => __( 'Public form: answer refused', 'clm-overseer-suite' ),
			'public_form.submission_rollback_failed'       => __( 'Public form: answer could not be undone after an error', 'clm-overseer-suite' ),
			'public_form.talk_media_rejected'              => __( 'Public form: talk file refused', 'clm-overseer-suite' ),
			'public_form.talk_media_rollback_failed'       => __( 'Public form: talk file could not be undone after an error', 'clm-overseer-suite' ),
			'public_form.unknown'                          => __( 'Public form: request refused', 'clm-overseer-suite' ),

			// Groups.
			'group.create'                                 => __( 'Group added', 'clm-overseer-suite' ),
			'group.update'                                 => __( 'Group changed', 'clm-overseer-suite' ),
			'group.delete'                                 => __( 'Group deleted', 'clm-overseer-suite' ),
			'group.deactivate'                             => __( 'Group deactivated', 'clm-overseer-suite' ),
			'group.combine'                                => __( 'Groups combined', 'clm-overseer-suite' ),
			'group.reorder'                                => __( 'Order of the groups changed', 'clm-overseer-suite' ),
			'group.export'                                 => __( 'Group exported', 'clm-overseer-suite' ),
			'group.overseer.assign'                        => __( 'Group overseer given access', 'clm-overseer-suite' ),
			'group.overseer.revoke'                        => __( 'Group overseer’s access removed', 'clm-overseer-suite' ),
			'group.overseers_directory.view'               => __( 'Group overseers opened', 'clm-overseer-suite' ),
			'group.participant_rosters'                    => __( 'Group lists opened', 'clm-overseer-suite' ),
			'group.builder.read'                           => __( 'Group Builder opened', 'clm-overseer-suite' ),
			'group.builder.save'                           => __( 'Group Builder draft saved', 'clm-overseer-suite' ),
			'group.builder.discard'                        => __( 'Group Builder draft discarded', 'clm-overseer-suite' ),
			'group.builder.push'                           => __( 'Group Builder draft put into use', 'clm-overseer-suite' ),
			'group_visits.schedule_generate'               => __( 'Group visits planned automatically', 'clm-overseer-suite' ),
			'group_visits.schedule_pdf'                    => __( 'Group visits PDF made', 'clm-overseer-suite' ),
			'group_visits.visit_create'                    => __( 'Group visit added', 'clm-overseer-suite' ),
			'group_visits.visit_update'                    => __( 'Group visit changed', 'clm-overseer-suite' ),
			'group_visits.visit_delete'                    => __( 'Group visit deleted', 'clm-overseer-suite' ),

			// Participants.
			'participant.create'                           => __( 'Publisher added', 'clm-overseer-suite' ),
			'participant.update'                           => __( 'Publisher record changed', 'clm-overseer-suite' ),
			'participant.delete'                           => __( 'Publisher deleted', 'clm-overseer-suite' ),
			'participant.import'                           => __( 'Publishers imported', 'clm-overseer-suite' ),
			'participant.list'                             => __( 'Publisher list opened', 'clm-overseer-suite' ),
			'participant.reveal'                           => __( 'Publisher record opened', 'clm-overseer-suite' ),
			'participant.availability_list_sensitive'      => __( 'Away dates of publishers opened', 'clm-overseer-suite' ),
			'participant.availability_repair'              => __( 'Away dates repaired', 'clm-overseer-suite' ),
			'participant.away_self_add'                    => __( 'Own away dates added', 'clm-overseer-suite' ),
			'participant.away_self_remove'                 => __( 'Own away dates removed', 'clm-overseer-suite' ),
			'participant.bulk_update'                      => __( 'Several publishers changed at once', 'clm-overseer-suite' ),
			'participant.bulk_delete'                      => __( 'Several publishers deleted at once', 'clm-overseer-suite' ),
			'participant.bulk_confirm_group'               => __( 'Groups of several publishers confirmed', 'clm-overseer-suite' ),
			'participant.group_confirmation'               => __( 'Publisher’s move to another group confirmed', 'clm-overseer-suite' ),
			'participant.group_leader_changed'             => __( 'Group overseer or assistant changed', 'clm-overseer-suite' ),
			'participant.territory_servant_changed'        => __( 'Territory servant changed', 'clm-overseer-suite' ),
			'participant.territory_servant_migrated'       => __( 'Territory servant carried over by an upgrade', 'clm-overseer-suite' ),
			'publisher_record.reveal'                      => __( 'Publisher’s record card (S-21) opened', 'clm-overseer-suite' ),
			'auxiliary_pioneer.apply'                      => __( 'Auxiliary pioneer application sent', 'clm-overseer-suite' ),
			'auxiliary_pioneer.approve'                    => __( 'Auxiliary pioneer application approved', 'clm-overseer-suite' ),
			'auxiliary_pioneer.decline'                    => __( 'Auxiliary pioneer application not approved', 'clm-overseer-suite' ),
			'auxiliary_pioneer.withdraw'                   => __( 'Auxiliary pioneer application taken back', 'clm-overseer-suite' ),
			'auxiliary_pioneer.lapse'                      => __( 'Auxiliary pioneer application closed without an answer', 'clm-overseer-suite' ),
			'pioneer_hours.save'                           => __( 'Pioneer hours saved', 'clm-overseer-suite' ),
			'pioneer_hours.delete'                         => __( 'Pioneer hours deleted', 'clm-overseer-suite' ),
			'pioneer_hours.goal'                           => __( 'Pioneer’s goal changed', 'clm-overseer-suite' ),
			'pioneer_hours.carry_forward'                  => __( 'Pioneer’s leftover minutes moved to the next month', 'clm-overseer-suite' ),
			'shepherding.call_create'                      => __( 'Shepherding visit recorded', 'clm-overseer-suite' ),
			'shepherding.call_update'                      => __( 'Shepherding visit changed', 'clm-overseer-suite' ),
			'shepherding.call_delete'                      => __( 'Shepherding visit deleted', 'clm-overseer-suite' ),
			'shepherding.visit_skip'                       => __( 'Shepherding visit skipped for now', 'clm-overseer-suite' ),
			'shepherding.visit_skip_undo'                  => __( 'Skipped shepherding visit put back', 'clm-overseer-suite' ),

			// Emergency.
			'emergency.export'                             => __( 'Emergency information exported', 'clm-overseer-suite' ),
			'emergency_info_request.update'                => __( 'Emergency info request changed', 'clm-overseer-suite' ),
			'emergency.family.create'                      => __( 'Emergency family added', 'clm-overseer-suite' ),
			'emergency.family.update'                      => __( 'Emergency family changed', 'clm-overseer-suite' ),
			'emergency.family.delete'                      => __( 'Emergency family deleted', 'clm-overseer-suite' ),
			'emergency.family.reveal'                      => __( 'Emergency family opened', 'clm-overseer-suite' ),
			'emergency.family.group_builder_move'          => __( 'Emergency family moved with its group', 'clm-overseer-suite' ),
			'emergency.invite.issue'                       => __( 'Emergency form link made', 'clm-overseer-suite' ),
			'emergency.invite.revoke'                      => __( 'Emergency form link cancelled', 'clm-overseer-suite' ),
			'emergency.public_record_saved'                => __( 'Emergency form filled in', 'clm-overseer-suite' ),
			'emergency.record.write'                       => __( 'Emergency information saved', 'clm-overseer-suite' ),
			'emergency.record.reveal'                      => __( 'Emergency information opened', 'clm-overseer-suite' ),
			'emergency.record.delete'                      => __( 'Emergency information deleted', 'clm-overseer-suite' ),

			// Meetings and duties.
			'schedule.week.create'                         => __( 'Meeting week added', 'clm-overseer-suite' ),
			'schedule.week.update'                         => __( 'Meeting week changed', 'clm-overseer-suite' ),
			'schedule.week.delete'                         => __( 'Meeting week deleted', 'clm-overseer-suite' ),
			'schedule.week.revision.restore'               => __( 'Earlier version of a meeting week put back', 'clm-overseer-suite' ),
			'schedule.part.create'                         => __( 'Meeting part added', 'clm-overseer-suite' ),
			'schedule.part.update'                         => __( 'Meeting part changed', 'clm-overseer-suite' ),
			'schedule.part.delete'                         => __( 'Meeting part deleted', 'clm-overseer-suite' ),
			'schedule.assignment.create'                   => __( 'Meeting assignment made', 'clm-overseer-suite' ),
			'schedule.assignment.update'                   => __( 'Meeting assignment changed', 'clm-overseer-suite' ),
			'schedule.assignment.delete'                   => __( 'Meeting assignment removed', 'clm-overseer-suite' ),
			'schedule.auto_assign'                         => __( 'Meeting week assigned automatically', 'clm-overseer-suite' ),
			'schedule.month.auto_assign'                   => __( 'Meeting month assigned automatically', 'clm-overseer-suite' ),
			'schedule.month.reset'                         => __( 'Meeting month’s assignments cleared', 'clm-overseer-suite' ),
			'schedule.month.revision.restore'              => __( 'Earlier version of a meeting month put back', 'clm-overseer-suite' ),
			'schedule.month.archive'                       => __( 'Meeting month archived', 'clm-overseer-suite' ),
			'schedule.month.restore'                       => __( 'Meeting month taken out of the archive', 'clm-overseer-suite' ),
			'schedule.import'                              => __( 'Meeting schedule imported', 'clm-overseer-suite' ),
			'schedule.import_parse_failed'                 => __( 'Meeting schedule file could not be read', 'clm-overseer-suite' ),
			'schedule_draft.publish'                       => __( 'Schedule month published', 'clm-overseer-suite' ),
			'assignment_notice.send'                       => __( 'Assignment sent to the publisher', 'clm-overseer-suite' ),
			'assignment_notice.handled'                    => __( 'Answer to an assignment dealt with', 'clm-overseer-suite' ),
			'assignment_notice.withdraw'                   => __( 'Assignment message taken back', 'clm-overseer-suite' ),
			'watchtower_conductor.choose'                  => __( 'Watchtower conductor chosen for one weekend', 'clm-overseer-suite' ),
			'watchtower_conductor.regular'                 => __( 'Regular Watchtower conductor changed', 'clm-overseer-suite' ),
			'event.create'                                 => __( 'Special event added', 'clm-overseer-suite' ),
			'event.update'                                 => __( 'Special event changed', 'clm-overseer-suite' ),
			'event.delete'                                 => __( 'Special event deleted', 'clm-overseer-suite' ),
			'attendance.save'                              => __( 'Meeting attendance saved', 'clm-overseer-suite' ),
			'memorial_attendance.save'                     => __( 'Memorial attendance saved', 'clm-overseer-suite' ),
			'support.assignment.write'                     => __( 'Support roster duty saved', 'clm-overseer-suite' ),
			'support.assignment.delete'                    => __( 'Support roster duty removed', 'clm-overseer-suite' ),
			'support.auto_assign'                          => __( 'Support roster weeks filled automatically', 'clm-overseer-suite' ),
			'support.candidates.list'                      => __( 'Available brothers for the support roster opened', 'clm-overseer-suite' ),
			'support.month.auto_fill'                      => __( 'Support roster month filled automatically', 'clm-overseer-suite' ),
			'support.month.reset_auto_fill'                => __( 'Automatic support roster duties cleared', 'clm-overseer-suite' ),
			'support.month.revision.restore'               => __( 'Earlier version of a support roster month put back', 'clm-overseer-suite' ),
			'support.month.archive'                        => __( 'Support roster month archived', 'clm-overseer-suite' ),
			'support.month.restore'                        => __( 'Support roster month taken out of the archive', 'clm-overseer-suite' ),
			'support.digest_preview'                       => __( 'Support roster email previewed', 'clm-overseer-suite' ),
			'support.digest_accepted'                      => __( 'Support roster email sent', 'clm-overseer-suite' ),
			'support.digest_deferred'                      => __( 'Support roster email put off', 'clm-overseer-suite' ),
			'support.digest_failed'                        => __( 'Support roster email failed', 'clm-overseer-suite' ),
			'support.digest_state_failed'                  => __( 'Support roster email: result could not be saved', 'clm-overseer-suite' ),
			'support.digest_finalized_without_lock'        => __( 'Support roster email: result saved late', 'clm-overseer-suite' ),
			'support.digest_manual_review'                 => __( 'Support roster email: check whether it was sent', 'clm-overseer-suite' ),
			'support.digests_enabled'                      => __( 'Support roster emails switched on', 'clm-overseer-suite' ),
			'support.digests_disabled'                     => __( 'Support roster emails switched off', 'clm-overseer-suite' ),
			'service_schedule.view'                        => __( 'Service schedule opened', 'clm-overseer-suite' ),
			'service_schedule.create'                      => __( 'Service schedule entry added', 'clm-overseer-suite' ),
			'service_schedule.update'                      => __( 'Service schedule entry changed', 'clm-overseer-suite' ),
			'service_schedule.clear'                       => __( 'Service schedule entry cleared', 'clm-overseer-suite' ),
			'service_schedule.clear_noop'                  => __( 'Service schedule entry was already empty', 'clm-overseer-suite' ),
			'service_schedule.month.revision.restore'      => __( 'Earlier version of a service schedule month put back', 'clm-overseer-suite' ),
			'service_schedule.month.archive'               => __( 'Service schedule month archived', 'clm-overseer-suite' ),
			'service_schedule.month.restore'               => __( 'Service schedule month taken out of the archive', 'clm-overseer-suite' ),
			'hall_duties.update'                           => __( 'Hall cleaning rota changed', 'clm-overseer-suite' ),
			'hall_duties.fill'                             => __( 'Hall cleaning rota filled automatically', 'clm-overseer-suite' ),
			'hall_duties.rota_pdf'                         => __( 'Hall cleaning rota PDF made', 'clm-overseer-suite' ),
			'hall_duties.congregation_removed'             => __( 'Congregation removed from the hall cleaning rota', 'clm-overseer-suite' ),
			'hall_duties.congregations_migrated'           => __( 'Hall cleaning congregations carried over by an upgrade', 'clm-overseer-suite' ),
			'hall_duties.view_link_on'                     => __( 'Shared hall rota link switched on', 'clm-overseer-suite' ),
			'hall_duties.view_link_off'                    => __( 'Shared hall rota link switched off', 'clm-overseer-suite' ),
			'hall_duties.view_link_renewed'                => __( 'Shared hall rota link replaced', 'clm-overseer-suite' ),
			'maintenance.contacts_updated'                 => __( 'Kingdom Hall Contact or Assistant changed', 'clm-overseer-suite' ),
			'maintenance.cards_imported'                   => __( 'Maintenance cards imported from PDF', 'clm-overseer-suite' ),
			'maintenance.card_created'                     => __( 'Maintenance card added', 'clm-overseer-suite' ),
			'maintenance.card_updated'                     => __( 'Maintenance card changed', 'clm-overseer-suite' ),
			'maintenance.card_archived'                    => __( 'Maintenance card archived', 'clm-overseer-suite' ),
			'maintenance.card_restored'                    => __( 'Maintenance card restored', 'clm-overseer-suite' ),
			'maintenance.month_skipped'                    => __( 'Month skipped for a maintenance card', 'clm-overseer-suite' ),
			'maintenance.card_pdf'                         => __( 'Original maintenance card PDF opened', 'clm-overseer-suite' ),
			'maintenance.assignment_created'               => __( 'Maintenance task given out', 'clm-overseer-suite' ),
			'maintenance.assignment_updated'               => __( 'Maintenance task changed', 'clm-overseer-suite' ),
			'maintenance.assignment_completed'             => __( 'Maintenance task completed', 'clm-overseer-suite' ),
			'maintenance.assignment_recorded'              => __( 'Maintenance task marked as recorded in the portal', 'clm-overseer-suite' ),
			'maintenance.assignment_cancelled'             => __( 'Maintenance task cancelled', 'clm-overseer-suite' ),
			'maintenance.assignment_pdf'                   => __( 'Maintenance task PDF made', 'clm-overseer-suite' ),
			'maintenance.yearly_schedule_pdf'              => __( 'Yearly maintenance plan PDF made', 'clm-overseer-suite' ),
			'maintenance.helper_requested'                 => __( 'Helpers asked for on a maintenance task', 'clm-overseer-suite' ),
			'maintenance.helper_request_approve'           => __( 'Helpers added to a maintenance task on request', 'clm-overseer-suite' ),
			'maintenance.helper_request_decline'           => __( 'Request for maintenance helpers not approved', 'clm-overseer-suite' ),
			'private_media.maintenance_upload'             => __( 'Original maintenance card PDF uploaded', 'clm-overseer-suite' ),

			// Field service.
			'field_service.write'                          => __( 'Field service report saved', 'clm-overseer-suite' ),
			'field_service.batch_write'                    => __( 'Field service reports saved', 'clm-overseer-suite' ),
			'field_service.delete'                         => __( 'Field service report deleted', 'clm-overseer-suite' ),
			'field_service.list_sensitive'                 => __( 'Field service reports opened', 'clm-overseer-suite' ),
			'field_service.self_report'                    => __( 'Own field service report sent', 'clm-overseer-suite' ),
			'field_service.remind'                         => __( 'Field service report reminder sent', 'clm-overseer-suite' ),
			'field_service_meeting.arrangement_create'     => __( 'Field service meeting added', 'clm-overseer-suite' ),
			'field_service_meeting.arrangement_update'     => __( 'Field service meeting changed', 'clm-overseer-suite' ),
			'field_service_meeting.arrangement_retire'     => __( 'Field service meeting ended', 'clm-overseer-suite' ),
			'field_service_meeting.date_create'            => __( 'Field service meeting date added', 'clm-overseer-suite' ),
			'field_service_meeting.date_update'            => __( 'Field service meeting date changed', 'clm-overseer-suite' ),
			'field_service_meeting.date_remove'            => __( 'Field service meeting date removed', 'clm-overseer-suite' ),
			'field_service_meetings.schedule_pdf'          => __( 'Field service meetings PDF made', 'clm-overseer-suite' ),
			'public_witnessing.location.create'            => __( 'Public witnessing location added', 'clm-overseer-suite' ),
			'public_witnessing.location.update'            => __( 'Public witnessing location changed', 'clm-overseer-suite' ),
			'public_witnessing.location.archive'           => __( 'Public witnessing location archived', 'clm-overseer-suite' ),
			'public_witnessing.location.restore'           => __( 'Public witnessing location put back', 'clm-overseer-suite' ),
			'public_witnessing.shift.create'               => __( 'Public witnessing shift added', 'clm-overseer-suite' ),
			'public_witnessing.shift.update'               => __( 'Public witnessing shift changed', 'clm-overseer-suite' ),
			'public_witnessing.shift.end'                  => __( 'Public witnessing shift ended', 'clm-overseer-suite' ),
			'public_witnessing.shift.cancel_date'          => __( 'Public witnessing shift cancelled for one date', 'clm-overseer-suite' ),
			'public_witnessing.shift.restore_date'         => __( 'Cancelled public witnessing date put back', 'clm-overseer-suite' ),
			'public_witnessing.booking.create'             => __( 'Public witnessing shift booked', 'clm-overseer-suite' ),
			'public_witnessing.booking.assign'             => __( 'Publisher put on a public witnessing shift', 'clm-overseer-suite' ),
			'public_witnessing.booking.cancel'             => __( 'Public witnessing booking cancelled', 'clm-overseer-suite' ),
			'public_witnessing.booking.remove'             => __( 'Public witnessing booking removed', 'clm-overseer-suite' ),
			'public_witnessing.approval.give'              => __( 'Publisher approved for public witnessing', 'clm-overseer-suite' ),
			'public_witnessing.approval.remove'            => __( 'Public witnessing approval taken back', 'clm-overseer-suite' ),
			'branch_report.view'                           => __( 'Branch report (S-1) opened', 'clm-overseer-suite' ),
			'branch_report.sent'                           => __( 'Branch report (S-1) marked as sent', 'clm-overseer-suite' ),
			'branch_report.reopened'                       => __( 'Branch report (S-1) no longer marked as sent', 'clm-overseer-suite' ),
			'analysis_report.save'                         => __( 'Congregation analysis (S-10) saved', 'clm-overseer-suite' ),
			'statistics.view'                              => __( 'Statistics opened', 'clm-overseer-suite' ),

			// Public talks.
			'talk.create'                                  => __( 'Public talk added', 'clm-overseer-suite' ),
			'talk.update'                                  => __( 'Public talk changed', 'clm-overseer-suite' ),
			'talk.delete'                                  => __( 'Public talk deleted', 'clm-overseer-suite' ),
			'talk.reveal'                                  => __( 'Public talk opened', 'clm-overseer-suite' ),
			'talk.import'                                  => __( 'Public talks imported', 'clm-overseer-suite' ),
			'talk.invite.issue'                            => __( 'Speaker’s confirmation link made', 'clm-overseer-suite' ),
			'talk.invite.revoke'                           => __( 'Speaker’s confirmation link cancelled', 'clm-overseer-suite' ),
			'talk.public_confirmation_received'            => __( 'Speaker’s confirmation received', 'clm-overseer-suite' ),
			'talk.confirmation.reveal'                     => __( 'Speaker’s confirmation opened', 'clm-overseer-suite' ),
			'talk.confirmation.review'                     => __( 'Speaker’s confirmation checked', 'clm-overseer-suite' ),
			'talk.reminder_accepted'                       => __( 'Speaker’s reminder email sent', 'clm-overseer-suite' ),
			'talk.reminder_deferred'                       => __( 'Speaker’s reminder email put off', 'clm-overseer-suite' ),
			'talk.reminder_failed'                         => __( 'Speaker’s reminder email failed', 'clm-overseer-suite' ),
			'talk.reminder_state_failed'                   => __( 'Speaker’s reminder email: result could not be saved', 'clm-overseer-suite' ),
			'talk.reminder_finalized_without_lock'         => __( 'Speaker’s reminder email: result saved late', 'clm-overseer-suite' ),
			'talk.reminder_timestamp_failed'               => __( 'Speaker’s reminder email: time could not be saved', 'clm-overseer-suite' ),
			'talk.reminder_manual_review'                  => __( 'Speaker’s reminder email: check whether it was sent', 'clm-overseer-suite' ),
			'talk.reminders_enabled'                       => __( 'Speakers’ reminder emails switched on', 'clm-overseer-suite' ),
			'talk.reminders_disabled'                      => __( 'Speakers’ reminder emails switched off', 'clm-overseer-suite' ),
			'talk.away_create'                             => __( 'Away talk added', 'clm-overseer-suite' ),
			'talk.away_update'                             => __( 'Away talk changed', 'clm-overseer-suite' ),
			'talk.away_delete'                             => __( 'Away talk deleted', 'clm-overseer-suite' ),
			'talk.away_notes_unreadable'                   => __( 'Notes of an away talk could not be read', 'clm-overseer-suite' ),
			'talk.hospitality.assign'                      => __( 'Hospitality for a speaker assigned', 'clm-overseer-suite' ),
			'talk.hospitality.clear'                       => __( 'Hospitality for a speaker cleared', 'clm-overseer-suite' ),
			'talk.hospitality.offer'                       => __( 'Hospitality for a speaker offered', 'clm-overseer-suite' ),
			'talk.hospitality.withdraw'                    => __( 'Offer of hospitality taken back', 'clm-overseer-suite' ),
			'talk.outline_create'                          => __( 'Talk outline added', 'clm-overseer-suite' ),
			'talk.outline_update'                          => __( 'Talk outline changed', 'clm-overseer-suite' ),
			'talk.outline_suggestion'                      => __( 'Talk outline suggested by a speaker', 'clm-overseer-suite' ),
			'talk.outline_suggestion_review'               => __( 'Suggested talk outline answered', 'clm-overseer-suite' ),
			'talk.outline_suggestions'                     => __( 'Talk outline suggestions switched on or off', 'clm-overseer-suite' ),
			'talk.speaker_outlines'                        => __( 'Speaker’s talk outlines changed', 'clm-overseer-suite' ),
			'talk.visiting_speaker_create'                 => __( 'Visiting speaker added', 'clm-overseer-suite' ),
			'talk.visiting_speaker_update'                 => __( 'Visiting speaker changed', 'clm-overseer-suite' ),
			'talk.visiting_contact_unreadable'             => __( 'Contact details of a visiting speaker could not be read', 'clm-overseer-suite' ),
			'public_talks.away_schedule_pdf'               => __( 'Away talks PDF made', 'clm-overseer-suite' ),
			'private_media.uploaded'                       => __( 'Talk file received', 'clm-overseer-suite' ),
			'private_media.upload_replayed'                => __( 'Talk file received again, already saved', 'clm-overseer-suite' ),
			'private_media.download'                       => __( 'Talk file opened', 'clm-overseer-suite' ),
			'private_media.delete_failed'                  => __( 'File could not be deleted', 'clm-overseer-suite' ),
			'private_media.cleanup_failed'                 => __( 'Clean-up of old files failed', 'clm-overseer-suite' ),

			// Territories.
			'territory.create'                             => __( 'Territory added', 'clm-overseer-suite' ),
			'territory.update'                             => __( 'Territory changed', 'clm-overseer-suite' ),
			'territory.delete'                             => __( 'Territory deleted', 'clm-overseer-suite' ),
			'territory.reveal'                             => __( 'Territory opened', 'clm-overseer-suite' ),
			'territory.assignment.create'                  => __( 'Territory given out', 'clm-overseer-suite' ),
			'territory.assignment.update'                  => __( 'Territory assignment changed', 'clm-overseer-suite' ),
			'territory.assignment.delete'                  => __( 'Territory assignment deleted', 'clm-overseer-suite' ),
			'territory.assignment.return'                  => __( 'Territory returned', 'clm-overseer-suite' ),
			'territory.publisher.request.create'           => __( 'Territory asked for by a publisher', 'clm-overseer-suite' ),
			'territory.publisher.return'                   => __( 'Territory returned by a publisher', 'clm-overseer-suite' ),
			'territory.request.create'                     => __( 'Territory asked for', 'clm-overseer-suite' ),
			'territory.request.approve'                    => __( 'Territory request approved', 'clm-overseer-suite' ),
			'territory.request.decline'                    => __( 'Territory request not approved', 'clm-overseer-suite' ),
			'territory.assigned_card.reveal'               => __( 'Assigned territory card opened', 'clm-overseer-suite' ),
			'territory.assigned_map_card.reveal'           => __( 'Map of an assigned territory card opened', 'clm-overseer-suite' ),
			'territory.map_card.reveal'                    => __( 'Territory map card (S-12) opened', 'clm-overseer-suite' ),
			'territory.map_card.update'                    => __( 'Territory map card (S-12) saved', 'clm-overseer-suite' ),
			'territory.map_card.delete'                    => __( 'Territory map card (S-12) deleted', 'clm-overseer-suite' ),
			'territory.map_card.delete_cascade'            => __( 'Territory map card (S-12) deleted with its territory', 'clm-overseer-suite' ),
			'territory.map_card.invalidate_geometry'       => __( 'Territory map card (S-12) removed: the boundary changed', 'clm-overseer-suite' ),
			'territory.map_card.rewrap'                    => __( 'Territory map card (S-12) moved to another group', 'clm-overseer-suite' ),
			'territory.map_card.boundary_references.reveal' => __( 'Neighbouring territory boundaries opened', 'clm-overseer-suite' ),
			'territory.map_card.progress_source.reveal'    => __( 'Roads of a territory map card opened', 'clm-overseer-suite' ),
			'territory.map_source.parse'                   => __( 'Territory map file read', 'clm-overseer-suite' ),
			'territory.boundary.create'                    => __( 'Congregation boundary added', 'clm-overseer-suite' ),
			'territory.boundary.update'                    => __( 'Congregation boundary changed', 'clm-overseer-suite' ),
			'territory.boundary.delete'                    => __( 'Congregation boundary deleted', 'clm-overseer-suite' ),
			'territory.boundary.reveal'                    => __( 'Congregation boundary opened', 'clm-overseer-suite' ),
			'territory.boundary.global_scope_migrate'      => __( 'Congregation boundary carried over by an upgrade', 'clm-overseer-suite' ),
			'territory.allocation_cycle.list'              => __( 'Allocation cycles opened', 'clm-overseer-suite' ),
			'territory.allocation_cycle.create'            => __( 'Allocation cycle started', 'clm-overseer-suite' ),
			'territory.allocation_cycle.schedule_update'   => __( 'Dates of an allocation cycle changed', 'clm-overseer-suite' ),
			'territory.allocation_cycle.complete'          => __( 'Allocation cycle completed', 'clm-overseer-suite' ),
			'territory.allocation_cycle.completion_date_correct' => __( 'Completion date of an allocation cycle corrected', 'clm-overseer-suite' ),
			'territory.allocation_cycle.reopen'            => __( 'Allocation cycle opened again', 'clm-overseer-suite' ),
			'territory.allocation_cycle.cancel'            => __( 'Allocation cycle cancelled', 'clm-overseer-suite' ),
			'territory.allocation_cycle.archive'           => __( 'Allocation cycle archived', 'clm-overseer-suite' ),
			'territory.allocation_cycle.migrate'           => __( 'Allocation cycle carried over by an upgrade', 'clm-overseer-suite' ),
			'territory.progress.reveal'                    => __( 'Territory progress opened', 'clm-overseer-suite' ),
			'territory.progress.update'                    => __( 'Territory progress saved', 'clm-overseer-suite' ),
			'territory.progress.source_refresh'            => __( 'Roads for territory progress updated from the map card', 'clm-overseer-suite' ),

			// Notice Board.
			'announcement.send'                            => __( 'Notice posted', 'clm-overseer-suite' ),
			'announcement.update'                          => __( 'Notice changed', 'clm-overseer-suite' ),
			'announcement.turn_off'                        => __( 'Notice taken down', 'clm-overseer-suite' ),
			'announcement.pin'                             => __( 'Notice pinned', 'clm-overseer-suite' ),
			'announcement.unpin'                           => __( 'Notice unpinned', 'clm-overseer-suite' ),
			'announcement.attachment_add'                  => __( 'File added to a notice', 'clm-overseer-suite' ),
			'announcement.attachment_remove'               => __( 'File removed from a notice', 'clm-overseer-suite' ),
			'announcement.propose'                         => __( 'Notice sent for approval', 'clm-overseer-suite' ),
			'announcement.withdraw'                        => __( 'Notice waiting for approval taken back', 'clm-overseer-suite' ),
			'announcement.approve'                         => __( 'Notice approved', 'clm-overseer-suite' ),
			'announcement.decline'                         => __( 'Notice not approved', 'clm-overseer-suite' ),
			'private_media.announcement_upload'            => __( 'File for a notice uploaded', 'clm-overseer-suite' ),
			'private_media.announcement_download'          => __( 'File of a notice shown or opened', 'clm-overseer-suite' ),

			// Settings.
			'settings.reveal'                              => __( 'Settings opened', 'clm-overseer-suite' ),
			'settings.update'                              => __( 'Settings changed', 'clm-overseer-suite' ),
			'settings.assignment_rotations.update'         => __( 'Assignment rotations changed', 'clm-overseer-suite' ),
			'settings.assignment_rotations.cleanup'        => __( 'Assignment rotations cleaned up', 'clm-overseer-suite' ),
			'settings.decrypt_failed'                      => __( 'Protected setting could not be read', 'clm-overseer-suite' ),

			// System.
			'export.stream'                                => __( 'File exported', 'clm-overseer-suite' ),
			'export.failed'                                => __( 'Export failed', 'clm-overseer-suite' ),
			'hall_bridge_pairing_created'                  => __( 'Hall Bridge pairing code created', 'clm-overseer-suite' ),
			'hall_bridge_peer_linked'                      => __( 'Hall Bridge peer linked', 'clm-overseer-suite' ),
			'hall_bridge_peer_disconnected'                => __( 'Hall Bridge peer disconnected', 'clm-overseer-suite' ),
			'migration.export'                             => __( 'Encrypted migration bundle exported', 'clm-overseer-suite' ),
			'migration.bundle_imported'                    => __( 'Encrypted migration bundle imported', 'clm-overseer-suite' ),
			'migration.import'                             => __( 'Data from the old app imported', 'clm-overseer-suite' ),
			'migration.import.group'                       => __( 'Data from the old app imported for a group', 'clm-overseer-suite' ),
			'plugin.activated'                             => __( 'Plugin activated', 'clm-overseer-suite' ),
			'plugin.activation_failed'                     => __( 'Plugin could not be activated', 'clm-overseer-suite' ),
			'plugin.deactivated'                           => __( 'Plugin deactivated', 'clm-overseer-suite' ),
			'system.internal_error'                        => __( 'Unexpected error in the plugin', 'clm-overseer-suite' ),
		);
		return self::$action_labels_cache[ $locale ];
	}

	/**
	 * The object types whose code does not read well as words.
	 *
	 * @return array<string,string>
	 */
	private static function object_labels(): array {
		$locale = self::current_locale();
		if ( isset( self::$object_labels_cache[ $locale ] ) ) {
			return self::$object_labels_cache[ $locale ];
		}
		self::$object_labels_cache[ $locale ] = array(
			'access_directory'                      => __( 'Roles & Access', 'clm-overseer-suite' ),
			'analysis_report'                       => __( 'Congregation analysis (S-10)', 'clm-overseer-suite' ),
			'announcement'                          => __( 'Notice', 'clm-overseer-suite' ),
			'announcement_proposal'                 => __( 'Notice waiting for approval', 'clm-overseer-suite' ),
			'assignment'                            => __( 'Meeting assignment', 'clm-overseer-suite' ),
			'assignment_notice'                     => __( 'Assignment message', 'clm-overseer-suite' ),
			'branch_report'                         => __( 'Branch report (S-1)', 'clm-overseer-suite' ),
			'congregation_event'                    => __( 'Special event', 'clm-overseer-suite' ),
			'congregation_statistics'               => __( 'Statistics', 'clm-overseer-suite' ),
			'emergency_collection'                  => __( 'Emergency list', 'clm-overseer-suite' ),
			'emergency_deletion_request'            => __( 'Deletion request', 'clm-overseer-suite' ),
			'emergency_invite'                      => __( 'Emergency form link', 'clm-overseer-suite' ),
			'emergency_record'                      => __( 'Emergency information', 'clm-overseer-suite' ),
			'family_collection'                     => __( 'Families', 'clm-overseer-suite' ),
			'field_service_collection'              => __( 'Field service reports', 'clm-overseer-suite' ),
			'field_service_meeting_arrangement'     => __( 'Field service meeting', 'clm-overseer-suite' ),
			'field_service_meeting_schedule'        => __( 'Field service meetings', 'clm-overseer-suite' ),
			'group_builder_plan'                    => __( 'Group Builder draft', 'clm-overseer-suite' ),
			'group_order'                           => __( 'Order of the groups', 'clm-overseer-suite' ),
			'hall_duties'                           => __( 'Hall cleaning rota', 'clm-overseer-suite' ),
			'maintenance'                           => __( 'Maintenance', 'clm-overseer-suite' ),
			'maintenance_assignment'                => __( 'Maintenance task', 'clm-overseer-suite' ),
			'maintenance_card'                      => __( 'Maintenance card', 'clm-overseer-suite' ),
			'maintenance_contacts'                  => __( 'Kingdom Hall Contact', 'clm-overseer-suite' ),
			'maintenance_helper_request'            => __( 'Request for maintenance helpers', 'clm-overseer-suite' ),
			'meeting_week_batch'                    => __( 'Meeting weeks', 'clm-overseer-suite' ),
			'migration'                             => __( 'Import from the old app', 'clm-overseer-suite' ),
			'mobile_device'                         => __( 'Phone', 'clm-overseer-suite' ),
			'mobile_pairing'                        => __( 'Phone pairing', 'clm-overseer-suite' ),
			'mobile_request'                        => __( 'Phone request', 'clm-overseer-suite' ),
			'notification_queue'                    => __( 'Support roster email', 'clm-overseer-suite' ),
			'pairing_exchange'                      => __( 'Phone pairing', 'clm-overseer-suite' ),
			'participant'                           => __( 'Publisher', 'clm-overseer-suite' ),
			'participant_collection'                => __( 'Publisher list', 'clm-overseer-suite' ),
			'private_media'                         => __( 'File', 'clm-overseer-suite' ),
			'public_talk_away'                      => __( 'Away talk', 'clm-overseer-suite' ),
			'public_talk_confirmation'              => __( 'Speaker’s confirmation', 'clm-overseer-suite' ),
			'public_talk_invite'                    => __( 'Speaker’s confirmation link', 'clm-overseer-suite' ),
			'public_talk_outline'                   => __( 'Talk outline', 'clm-overseer-suite' ),
			'public_talk_outline_suggestion'        => __( 'Talk outline suggestion', 'clm-overseer-suite' ),
			'public_talk_visiting_speaker'          => __( 'Visiting speaker', 'clm-overseer-suite' ),
			'reminder_queue'                        => __( 'Speaker’s reminder email', 'clm-overseer-suite' ),
			'report_delegate'                       => __( 'Report for someone else', 'clm-overseer-suite' ),
			'schedule_revision'                     => __( 'Meeting schedule', 'clm-overseer-suite' ),
			'service_overseer_group_visit'          => __( 'Group visit', 'clm-overseer-suite' ),
			'service_schedule_revision'             => __( 'Service schedule', 'clm-overseer-suite' ),
			'shepherding_call'                      => __( 'Shepherding visit', 'clm-overseer-suite' ),
			'shepherding_visit_skip'                => __( 'Shepherding visit', 'clm-overseer-suite' ),
			'support_revision'                      => __( 'Support roster', 'clm-overseer-suite' ),
			'support_week'                          => __( 'Support roster week', 'clm-overseer-suite' ),
			'territory_allocation_cycle'            => __( 'Allocation cycle', 'clm-overseer-suite' ),
			'territory_allocation_cycle_collection' => __( 'Allocation cycles', 'clm-overseer-suite' ),
			'territory_map_card'                    => __( 'Territory map card (S-12)', 'clm-overseer-suite' ),
			'territory_map_card_collection'         => __( 'Territory map cards (S-12)', 'clm-overseer-suite' ),
			'territory_map_source'                  => __( 'Territory map file', 'clm-overseer-suite' ),
			'territory_record'                      => __( 'Territory record (S-13)', 'clm-overseer-suite' ),
			'uploaded_schedule'                     => __( 'Schedule file', 'clm-overseer-suite' ),
			'weekend_meeting'                       => __( 'Weekend meeting', 'clm-overseer-suite' ),
			'wp_session'                            => __( 'WordPress sign-in', 'clm-overseer-suite' ),
			'wp_user'                               => __( 'WordPress user', 'clm-overseer-suite' ),
		);
		return self::$object_labels_cache[ $locale ];
	}
}
