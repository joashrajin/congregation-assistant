<?php
/**
 * Authenticated CLM REST route registry.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

namespace CLM\OverseerSuite\Rest;

use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Schedule_Importer;
use CLM\OverseerSuite\Domain\Analysis;
use CLM\OverseerSuite\Domain\Analysis_Report;
use CLM\OverseerSuite\Domain\Announcements;
use CLM\OverseerSuite\Domain\Emergency;
use CLM\OverseerSuite\Domain\Emergency_Info_Request;
use CLM\OverseerSuite\Domain\Events;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Field_Service_Meetings;
use CLM\OverseerSuite\Domain\Group_Builder;
use CLM\OverseerSuite\Domain\Group_Visits;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Hall_Duties;
use CLM\OverseerSuite\Domain\Assignment_Notices;
use CLM\OverseerSuite\Domain\Auxiliary_Pioneer;
use CLM\OverseerSuite\Domain\Branch_Report;
use CLM\OverseerSuite\Domain\Input;
use CLM\OverseerSuite\Domain\Maintenance;
use CLM\OverseerSuite\Domain\Meeting_Attendance;
use CLM\OverseerSuite\Domain\Memorial_Attendance;
use CLM\OverseerSuite\Domain\Notice_Proposals;
use CLM\OverseerSuite\Domain\Participant_Import;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Privacy_Notice;
use CLM\OverseerSuite\Domain\Publisher_Records;
use CLM\OverseerSuite\Domain\Report_Delegates;
use CLM\OverseerSuite\Domain\Congregation_Statistics;
use CLM\OverseerSuite\Domain\Public_Talk_Autofill;
use CLM\OverseerSuite\Domain\Public_Talk_Away;
use CLM\OverseerSuite\Domain\Public_Talk_Import;
use CLM\OverseerSuite\Domain\Public_Talk_Outlines;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Public_Witnessing;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Service_Schedule;
use CLM\OverseerSuite\Domain\Shepherding_Calls;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Support_Digests;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Domain\Territories;
use CLM\OverseerSuite\Domain\Territory_Allocation_Cycles;
use CLM\OverseerSuite\Domain\Territory_Assignment_Record;
use CLM\OverseerSuite\Domain\Territory_Map_Cards;
use CLM\OverseerSuite\Domain\Territory_Map_Source;
use CLM\OverseerSuite\Domain\Territory_Road_Lookup;
use CLM\OverseerSuite\Domain\Territory_Servants;
use CLM\OverseerSuite\Domain\Watchtower_Conductors;
use CLM\OverseerSuite\Domain\Weekend_Meetings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


/** Registers capability-gated REST endpoints for authenticated modules. */
final class Routes {
	/** REST namespace. */
	private const NS = 'clm/v1';

	/** Bootstrap integration point. */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** Register every authenticated plugin route. */
	public static function routes(): void {
		// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WordPress supplies a request object to every REST callback, including parameterless endpoints.
		// Current user and scope.
		self::route( '/me', 'GET', 'clm_access_console', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::me() ) );

		// Groups and explicit overseer mappings.
		self::route( '/groups', 'GET', 'clm_access_console', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Groups::all( '1' === $r->get_param( 'deleteChecks' ) ) ) );
		self::route( '/groups/participant-rosters', 'GET', 'clm_view_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Groups::participant_rosters() ) );
		self::route( '/groups/builder', 'GET', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Group_Builder::get() ) );
		self::route(
			'/groups/builder',
			'PUT',
			'clm_manage_group_members',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Group_Builder::save( Controller::body( $r, array( 'assignments', 'leadership', 'retiredGroupIds', 'expectedVersion', 'expectedLiveRevision' ), 524288 ) ) )
		);
		self::route(
			'/groups/builder/push',
			'POST',
			'clm_manage_group_members',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Group_Builder::push( Controller::body( $r, array( 'expectedVersion', 'confirm', 'applyLeadership', 'applyRetirements' ), 4096 ) ) )
		);
		self::route(
			'/groups/builder',
			'DELETE',
			'clm_manage_group_members',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Group_Builder::discard(
					Controller::body( $r, array( 'expectedVersion', 'confirm' ), 4096 )
				)
			)
		);
		self::route( '/groups', 'POST', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Groups::create( Controller::body( $r, array( 'label', 'active' ), 4096 ) ), 201 ) );
		self::route(
			'/groups/order',
			'PUT',
			'clm_manage_access',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Groups::reorder( Controller::body( $r, array( 'publicIds' ), 65536 ) );
					return array( 'success' => true );
				}
			)
		);
		self::route( '/groups/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_access_console', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Groups::by_public_id( (string) $r['id'] ) ) );
		self::route( '/groups/(?P<id>[A-Za-z0-9_-]{1,64})', 'PATCH', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Groups::update( (string) $r['id'], Controller::body( $r, array( 'label', 'active', 'overseerParticipantId', 'assistantParticipantId', 'expectedUpdatedAt', 'expectedOverseerParticipantId', 'expectedAssistantParticipantId', 'expectedActive' ), 4096 ) ) ) );
		self::route(
			'/groups/(?P<id>[A-Za-z0-9_-]{1,64})/combine',
			'POST',
			'clm_manage_access',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Groups::combine(
					(string) $r['id'],
					Controller::body( $r, array( 'targetPublicId', 'confirmed', 'expectedSourceUpdatedAt', 'expectedTargetUpdatedAt' ), 4096 )
				)
			)
		);
		self::route(
			'/groups/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_access',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Groups::delete( (string) $r['id'] );
					return array( 'success' => true );
				}
			)
		);
		self::route(
			'/groups/(?P<id>[A-Za-z0-9_-]{1,64})/unused',
			'DELETE',
			'clm_manage_access',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Groups::delete_unused( (string) $r['id'] );
					return array( 'success' => true );
				}
			)
		);
		self::route( '/groups/(?P<id>[A-Za-z0-9_-]{1,64})/overseers', 'GET', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Groups::overseers( (string) $r['id'] ) ) );
		self::route(
			'/groups/(?P<id>[A-Za-z0-9_-]{1,64})/overseers',
			'POST',
			'clm_manage_access',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					$b = Controller::body( $r, array( 'userId' ), 2048 );
					Groups::assign_overseer( (string) $r['id'], (int) ( $b['userId'] ?? 0 ) );
					return array( 'success' => true );
				},
				201
			)
		);
		self::route(
			'/groups/(?P<id>[A-Za-z0-9_-]{1,64})/overseers/(?P<user_id>\d+)',
			'DELETE',
			'clm_manage_access',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Groups::revoke_overseer( (string) $r['id'], (int) $r['user_id'] );
					return array( 'success' => true );
				}
			)
		);

		// Participants and field service.
		self::route(
			'/participants',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn() => Participants::list(
					array(
						'groupId'   => $r->get_param( 'groupId' ),
						'directory' => filter_var( $r->get_param( 'directory' ), FILTER_VALIDATE_BOOLEAN ),
						'limit'     => self::param_or_default( $r, 'limit', 200 ),
						'offset'    => self::param_or_default( $r, 'offset', 0 ),
					)
				)
			)
		);
		self::route( '/participants', 'POST', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Participants::create( Controller::body( $r, self::participant_fields(), 32768 ) ), 201 ) );
		self::route(
			'/participants/import',
			'POST',
			'clm_manage_group_members',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Participant_Import::handle(
						Controller::body(
							$r,
							array( 'csv', 'mode', 'conflictPolicy', 'createMissingGroups', 'expectedSha256' ),
							262144
						)
					);
				}
			),
			array(),
			false
		);
		self::route(
			'/participants/availability',
			'GET',
			'clm_view_group_members',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn() => Participants::availability_list(
					array(
						'limit'  => self::param_or_default( $r, 'limit', 200 ),
						'offset' => self::param_or_default( $r, 'offset', 0 ),
					)
				)
			)
		);
		self::route( '/participants/directory', 'GET', 'clm_access_console', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::participant_directory() ) );
		self::route( '/emergency/participants', 'GET', 'clm_manage_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::emergency_participant_directory() ) );
		self::route( '/publisher-records', 'GET', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Publisher_Records::list( (int) ( $r->get_param( 'serviceYear' ) ?? Publisher_Records::current_service_year() ), null === $r->get_param( 'groupId' ) || '' === $r->get_param( 'groupId' ) ? null : (int) $r->get_param( 'groupId' ) ) ) );
		self::route( '/publisher-records/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Publisher_Records::card( (string) $r['id'], (int) ( $r->get_param( 'serviceYear' ) ?? Publisher_Records::current_service_year() ) ) ) );
		self::route( '/publisher-records/(?P<id>[A-Za-z0-9_-]{1,64})', 'PUT', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Publisher_Records::save( (string) $r['id'], Controller::body( $r, array( 'serviceYear', 'months' ), 32768 ) ) ) );
		self::route( '/attendance', 'GET', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Meeting_Attendance::month( (int) $r->get_param( 'month' ), (int) $r->get_param( 'year' ) ) ) );
		self::route( '/attendance', 'PUT', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Meeting_Attendance::save( Controller::body( $r, array( 'month', 'year', 'meetings' ), 32768 ) ) ) );
		self::route( '/attendance/memorial', 'GET', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Memorial_Attendance::get( (int) $r->get_param( 'year' ), Memorial_Attendance::may_write_partakers( wp_get_current_user() ) ) ) );
		self::route( '/attendance/memorial', 'PUT', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Memorial_Attendance::save( Controller::body( $r, array( 'year', 'date', 'inPersonAttendance', 'onlineAttendance', 'partakers', 'expected' ), 4096 ), Memorial_Attendance::may_write_partakers( wp_get_current_user() ) ) ) );
		self::route( '/analysis-report', 'GET', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Analysis_Report::get( (int) ( $r->get_param( 'serviceYear' ) ?? Publisher_Records::current_service_year() - 1 ) ) ) );
		self::route( '/analysis-report', 'PUT', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Analysis_Report::save( Controller::body( $r, array( 'serviceYear', 'overrides', 'congregationNumber', 'congregationName', 'acceptAssistance', 'secretaryName', 'dateSubmitted' ), 8192 ) ) ) );
		self::route( '/branch-report', 'GET', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Branch_Report::get( null === $r->get_param( 'month' ) ? null : (int) $r->get_param( 'month' ), null === $r->get_param( 'year' ) ? null : (int) $r->get_param( 'year' ) ) ) );
		self::route( '/branch-report/sent', 'POST', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Branch_Report::send( Controller::body( $r, array( 'month', 'year', 'reports' ), 131072 ) ) ) );
		self::route( '/branch-report/reopen', 'POST', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Branch_Report::reopen( Controller::body( $r, array( 'month', 'year' ), 4096 ) ) ) );
		// The Service Overseer too: Congregation_Statistics checks the role and every active group.
		self::route( '/statistics', 'GET', 'clm_manage_field_service', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Congregation_Statistics::get( (int) ( $r->get_param( 'serviceYear' ) ?? Publisher_Records::current_service_year() ) ) ) );
		self::route( '/report-delegates', 'GET', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => array( 'delegates' => Report_Delegates::list() ) ) );
		self::route( '/report-delegates', 'POST', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => array( 'delegates' => Report_Delegates::create( Controller::body( $r, array( 'delegateId', 'subjectId' ), 4096 ) ) ), 201 ) );
		self::route( '/report-delegates/(?P<id>[A-Za-z0-9_-]{1,64})', 'DELETE', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => array( 'delegates' => Report_Delegates::revoke( (string) $r['id'] ) ) ) );
		// Hall cleaning and gardening: the Coordinator (support roster) and
		// publishers ticked as cleaning coordinators whose account is linked.
		$hall_duties_editor = static fn(): bool => Hall_Duties::current_user_can_edit();
		self::route(
			'/hall-duties',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Hall_Duties::plan( $r->get_param( 'from' ), $r->get_param( 'weeks' ) ) + array(
					'viewLink'          => \CLM\OverseerSuite\Hall_Rota_Link::status(),
					'canManageViewLink' => \CLM\OverseerSuite\Hall_Rota_Link::current_user_can_manage(),
				)
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $hall_duties_editor )
		);
		self::route(
			'/hall-duties',
			'PUT',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					if ( ! Hall_Duties::current_user_can_edit() ) {
						throw new \CLM\OverseerSuite\Domain\Domain_Error( 'Only the Coordinator and cleaning coordinators can plan hall cleaning.', 403, 'forbidden' );
					}
					return array( 'saved' => Hall_Duties::save( Controller::body( $r, array( 'weeks' ), 65536 ) ) );
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $hall_duties_editor )
		);
		// The rotation helper: fill unplanned weeks with a repeating pattern.
		self::route(
			'/hall-duties/fill',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					if ( ! Hall_Duties::current_user_can_edit() ) {
						throw new \CLM\OverseerSuite\Domain\Domain_Error( 'Only the Coordinator and cleaning coordinators can plan hall cleaning.', 403, 'forbidden' );
					}
					return array( 'filled' => Hall_Duties::fill( Controller::body( $r, array( 'from', 'weeks', 'duties', 'pattern' ), 8192 ) ) );
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $hall_duties_editor )
		);
		// The rota as a PDF (congregation names only), base64 in JSON for the
		// screen to save; the bytes are never stored.
		self::route(
			'/hall-duties/rota-pdf',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					$export = \CLM\OverseerSuite\Hall_Rota_Export::build( $r->get_param( 'from' ), $r->get_param( 'weeks' ) );
					Security::require_audit( 'hall_duties.rota_pdf', 'hall_duties', 'rota', null, 'success', array( 'weeks' => $export['count'] ) );
					return array(
						'fileName' => $export['filename'],
						'mimeType' => $export['mime'],
						'pdf'      => base64_encode( $export['bytes'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PDF bytes carried in JSON, not code obfuscation.
					);
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $hall_duties_editor )
		);
		// The view-only link: only the Coordinator turns it on, renews or turns it off.
		self::route(
			'/hall-duties/view-link',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function (): array {
					Security::require_browser_session();
					return \CLM\OverseerSuite\Hall_Rota_Link::renew();
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $hall_duties_editor )
		);
		self::route(
			'/hall-duties/view-link',
			'DELETE',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function (): array {
					Security::require_browser_session();
					\CLM\OverseerSuite\Hall_Rota_Link::turn_off();
					return array( 'viewLink' => null );
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $hall_duties_editor )
		);
		// "Can't do this part" notices from publishers. Each kind shows only to
		// those who schedule it; Assignment_Notices checks per kind.
		$notice_viewer = static fn(): bool => Assignment_Notices::current_user_manages_any();
		self::route(
			'/assignment-notices',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function (): array {
					Security::require_browser_session();
					return array( 'notices' => Assignment_Notices::open_for( array( Assignment_Notices::class, 'current_user_manages' ) ) );
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $notice_viewer )
		);
		self::route(
			'/assignment-notices/(?P<id>[A-Za-z0-9_-]{1,64})/handled',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					Assignment_Notices::mark_handled( (string) $r['id'], array( Assignment_Notices::class, 'current_user_manages' ) );
					return array( 'notices' => Assignment_Notices::open_for( array( Assignment_Notices::class, 'current_user_manages' ) ) );
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $notice_viewer )
		);
		// Names that wait to be published, and Publish (since plugin 0.1.329),
		// for whoever plans at least one of the four schedules.
		// Schedule_Drafts checks the one that is asked for.
		$schedule_planner = static fn(): bool => array() !== Schedule_Drafts::manageable_kinds();
		self::route(
			'/schedule-drafts',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return null === $r->get_param( 'kind' ) && null === $r->get_param( 'month' )
						? array( 'drafts' => Schedule_Drafts::overview( Schedule_Drafts::manageable_kinds() ) )
						: Schedule_Drafts::detail( $r->get_param( 'kind' ), $r->get_param( 'month' ) );
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $schedule_planner )
		);
		self::route(
			'/schedule-drafts/publish',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Schedule_Drafts::publish( Controller::body( $r, array( 'kind', 'month', 'expectedToken' ), 2048 ) );
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $schedule_planner )
		);
		// Applications for auxiliary pioneer service (since plugin 0.1.240),
		// answered by the Coordinator, Secretary or Service Overseer: the same
		// lists and answers the administrator apps get. Auxiliary_Pioneer reads
		// the account's exact role again on every call.
		$auxiliary_pioneer_decider = static fn(): bool|\WP_Error => Auxiliary_Pioneer::browser_permission();
		self::route(
			'/auxiliary-pioneer/applications',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function (): array {
					Security::require_browser_session();
					return Auxiliary_Pioneer::applications();
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $auxiliary_pioneer_decider )
		);
		self::route(
			'/auxiliary-pioneer/applications/(?P<id>[A-Za-z0-9_-]{1,64})/approve',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Auxiliary_Pioneer::decide( (string) $r['id'], true );
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $auxiliary_pioneer_decider )
		);
		self::route(
			'/auxiliary-pioneer/applications/(?P<id>[A-Za-z0-9_-]{1,64})/decline',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Auxiliary_Pioneer::decide( (string) $r['id'], false );
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $auxiliary_pioneer_decider )
		);
		self::route( '/attendance/service-year', 'GET', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Meeting_Attendance::service_year( (int) ( $r->get_param( 'serviceYear' ) ?? Publisher_Records::current_service_year() ) ) ) );
		self::route( '/participants/bulk', 'POST', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Participants::bulk( Controller::body( $r, array( 'ids', 'operation', 'patch' ), 32768 ) ) ) );
		self::route( '/participants/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_access_console', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Participants::get( (string) $r['id'] ) ) );
		self::route(
			'/participants/(?P<id>[A-Za-z0-9_-]{1,64})/departure-readiness',
			'GET',
			'clm_manage_group_members',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Participants::departure_readiness(
					(string) $r['id'],
					is_string( $r->get_param( 'leaveDate' ) ) ? (string) $r->get_param( 'leaveDate' ) : null
				)
			)
		);
		self::route( '/participants/(?P<id>[A-Za-z0-9_-]{1,64})', 'PUT, PATCH', 'clm_manage_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Participants::update( (string) $r['id'], Controller::body( $r, self::participant_fields( true ), 32768 ) ) ) );
		// The Coordinator and the Service Overseer tick "Territory servant" in
		// Edit participant. The Service Overseer does not edit other fields, so
		// the tick has its own route; it is checked again under the access lock.
		self::route(
			'/participants/(?P<id>[A-Za-z0-9_-]{1,64})/territory-servant',
			'PUT',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Participants::set_territory_servant( (string) $r['id'], Controller::body( $r, array( 'isTerritoryServant' ), 1024 ) )
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', static fn(): bool => Territory_Servants::current_user_can_choose() )
		);
		self::route(
			'/participants/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_group_members',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Participants::delete( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);

		// Congregation-wide service-overseer schedule. Candidate group ownership is
		// re-derived under row locks by the domain service on every write.
		self::route(
			'/service-schedule',
			'GET',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					// Resolve month and year from one timestamp so a request landing
					// exactly on a New Year midnight cannot read month from the old
					// year and year from the new one.
					$default = explode( '-', (string) wp_date( 'n-Y' ) );
					return Service_Schedule::month(
						(int) ( null === $r->get_param( 'month' ) ? ( $default[0] ?? '1' ) : $r->get_param( 'month' ) ),
						(int) ( null === $r->get_param( 'year' ) ? ( $default[1] ?? '1970' ) : $r->get_param( 'year' ) )
					);
				}
			)
		);
		self::route(
			'/service-schedule',
			'PUT',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Service_Schedule::put(
					Controller::body( $r, array( 'kind', 'date', 'groupId', 'participantId', 'expectedVersion', 'expectedToken', 'clear' ), 8192 )
				)
			)
		);
		self::route(
			'/service-schedule/archive',
			'PUT',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					$body = Controller::body( $r, array( 'month', 'archived' ), 4096 );
					return Settings::update_service_schedule_archive(
						(string) ( $body['month'] ?? '' ),
						self::required_boolean( $body, 'archived' )
					);
				}
			)
		);
		self::route(
			'/service-schedule/revisions',
			'GET',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Service_Schedule::month_revisions(
					(int) $r->get_param( 'month' ),
					(int) $r->get_param( 'year' )
				)
			)
		);
		self::route(
			'/service-schedule/revisions/(?P<id>[A-Za-z0-9_-]{1,64})/restore',
			'POST',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Service_Schedule::restore_month_revision(
					(string) $r['id'],
					Controller::body( $r, array( 'expectedToken' ), 2048 )
				)
			)
		);
		self::route( '/field-service', 'GET', 'clm_manage_field_service', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Field_Service::mark_remindable( Field_Service::list( (int) $r->get_param( 'month' ), (int) $r->get_param( 'year' ), null === $r->get_param( 'groupId' ) ? null : (int) $r->get_param( 'groupId' ) ), (int) $r->get_param( 'month' ), (int) $r->get_param( 'year' ), Field_Service::current_user_participant_id() ) ) );
		self::route(
			'/field-service',
			'PUT',
			'clm_manage_field_service',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				$b = Controller::body( $r, array( 'month', 'year', 'reports' ), 262144 );
				return Field_Service::put( (int) ( $b['month'] ?? 0 ), (int) ( $b['year'] ?? 0 ), $b['reports'] ?? array() );
				}
			)
		);
		self::route(
			'/field-service/remind',
			'POST',
			'clm_manage_field_service',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					$b = Controller::body( $r, array( 'month', 'year', 'participantIds' ), 65536 );
					return Field_Service::remind( (int) ( $b['month'] ?? 0 ), (int) ( $b['year'] ?? 0 ), is_array( $b['participantIds'] ?? null ) ? $b['participantIds'] : array() );
				}
			)
		);

		// Meetings for field service and shepherding calls (since plugin
		// 0.1.204): the same bundles and bodies as the phone routes, from a
		// WordPress browser session. The domain classes recheck the capability
		// read fresh, and the groups for field service.
		self::route(
			'/field-service-meetings',
			'GET',
			Capabilities::MANAGE_FIELD_SERVICE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Field_Service_Meetings::bundle( $r->get_param( 'from' ), $r->get_param( 'to' ), $r->get_param( 'wholeCongregation' ), $r->get_param( 'monthly' ), $r->get_param( 'groupTurns' ) );
				}
			)
		);
		self::route(
			'/field-service-meetings/arrangements',
			'PUT',
			Capabilities::MANAGE_FIELD_SERVICE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Field_Service_Meetings::save_arrangement( Controller::body( $r, Field_Service_Meetings::ARRANGEMENT_KEYS, 16384 ) );
				}
			)
		);
		self::route(
			'/field-service-meetings/arrangements/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			Capabilities::MANAGE_FIELD_SERVICE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					Field_Service_Meetings::retire_arrangement( (string) $r['id'], Controller::body( $r, array( 'rowVersion' ), 1024 ) );
					return array( 'success' => true );
				}
			),
			Controller::id_arg()
		);
		self::route(
			'/field-service-meetings/dates',
			'PUT',
			Capabilities::MANAGE_FIELD_SERVICE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Field_Service_Meetings::save_date( Controller::body( $r, Field_Service_Meetings::DATE_KEYS, 16384 ) );
				}
			)
		);
		self::route(
			'/field-service-meetings/dates/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			Capabilities::MANAGE_FIELD_SERVICE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					Field_Service_Meetings::remove_date( (string) $r['id'], Controller::body( $r, Field_Service_Meetings::REMOVE_DATE_KEYS, 1024 ) );
					return array( 'success' => true );
				}
			),
			Controller::id_arg()
		);
		// The coming meetings of one to three months as a PDF (since plugin
		// 0.1.219), carried in JSON as the other console PDFs are. It lists
		// what this account's page lists and never a date before today.
		self::route(
			'/field-service-meetings/schedule-pdf',
			'GET',
			Capabilities::MANAGE_FIELD_SERVICE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					$month       = Input::integer( $r->get_param( 'month' ), 1, 12, 'month' );
					$year        = Input::integer( $r->get_param( 'year' ), 2000, 2200, 'year' );
					$months_text = $r->get_param( 'months' );
					$months      = null === $months_text || '' === $months_text ? 1 : Input::integer( $months_text, 1, 3, 'months' );
					$export      = \CLM\OverseerSuite\Field_Service_Meeting_Schedule_Export::build( $month, $year, $months );
					Security::require_audit(
						'field_service_meetings.schedule_pdf',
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
					return array(
						'fileName' => $export['filename'],
						'mimeType' => $export['mime'],
						'pdf'      => base64_encode( $export['bytes'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PDF bytes carried in JSON, not code obfuscation.
					);
				}
			)
		);
		self::route(
			'/shepherding-calls',
			'GET',
			Capabilities::MANAGE_SHEPHERDING,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					// Calls with no date only with undated=1: pages from before 0.1.232 cannot read them.
					return Shepherding_Calls::bundle( $r->get_param( 'from' ), $r->get_param( 'to' ), $r->get_param( 'undated' ) );
				}
			)
		);
		// When each publisher was last visited (since 0.1.323), read when that view is opened.
		self::route(
			'/shepherding-calls/overview',
			'GET',
			Capabilities::MANAGE_SHEPHERDING,
			static fn() => Controller::run(
				static function (): array {
					Security::require_browser_session();
					return Shepherding_Calls::overview();
				}
			)
		);
		self::route(
			'/shepherding-calls/skips/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT',
			Capabilities::MANAGE_SHEPHERDING,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Shepherding_Calls::set_skip( (string) $r['id'], Controller::body( $r, Shepherding_Calls::SKIP_KEYS, 1024 ) );
				}
			),
			Controller::id_arg()
		);
		self::route(
			'/shepherding-calls',
			'PUT',
			Capabilities::MANAGE_SHEPHERDING,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Shepherding_Calls::save( Controller::body( $r, Shepherding_Calls::SAVE_KEYS, 32768 ) );
				}
			)
		);
		self::route(
			'/shepherding-calls/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			Capabilities::MANAGE_SHEPHERDING,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					Shepherding_Calls::delete( (string) $r['id'], Controller::body( $r, array( 'rowVersion' ), 1024 ) );
					return array( 'success' => true );
				}
			),
			Controller::id_arg()
		);
		// Service Overseer group visits (since plugin 0.1.206): managed by
		// Coordinators and Service Overseers holding every active group.
		$group_visits_permission = static fn(): bool|\WP_Error => Group_Visits::browser_permission();
		self::route(
			'/group-visits',
			'GET',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Group_Visits::bundle( $r->get_param( 'from' ), $r->get_param( 'to' ) );
				}
			),
			array(),
			null,
			$group_visits_permission
		);
		self::route(
			'/group-visits',
			'PUT',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Group_Visits::save( Controller::body( $r, Group_Visits::SAVE_KEYS, 32768 ) );
				}
			),
			array(),
			null,
			$group_visits_permission
		);
		self::route(
			'/group-visits/generate',
			'POST',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Group_Visits::generate( Controller::body( $r, Group_Visits::GENERATE_KEYS, 8192 ) );
				}
			),
			array(),
			null,
			$group_visits_permission
		);
		self::route(
			'/group-visits/(?P<id>[A-Za-z0-9_-]{1,64})/delete',
			'POST',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					Group_Visits::delete( (string) $r['id'], Controller::body( $r, array( 'rowVersion' ), 1024 ) );
					return array( 'success' => true );
				}
			),
			Controller::id_arg(),
			null,
			$group_visits_permission
		);
		self::route(
			'/group-visits/schedule-pdf',
			'GET',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					$export = \CLM\OverseerSuite\Group_Visits_Export::build( $r->get_param( 'from' ), $r->get_param( 'to' ) );
					Security::require_audit(
						'group_visits.schedule_pdf',
						'service_overseer_group_visit',
						hash( 'sha256', $export['from'] . '|' . $export['to'] ),
						null,
						'success',
						array(
							'record_count' => $export['count'],
							'byte_size'    => strlen( $export['bytes'] ),
						)
					);
					return array(
						'fileName' => $export['filename'],
						'mimeType' => $export['mime'],
						'pdf'      => base64_encode( $export['bytes'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PDF bytes carried in JSON, not code obfuscation.
					);
				}
			),
			array(),
			null,
			$group_visits_permission
		);

		// Meeting schedule.
		self::route( '/weeks', 'GET', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::weeks( null === $r->get_param( 'month' ) ? null : (int) $r->get_param( 'month' ), null === $r->get_param( 'year' ) ? null : (int) $r->get_param( 'year' ) ) ) );
		self::route( '/weeks', 'POST', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::create_week( Controller::body( $r, array( 'weekDate', 'bibleReading', 'month', 'year' ), 8192 ) ), 201 ) );
		self::route( '/schedule/months', 'GET', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Schedule::comparison_months() ) );
		self::route(
			'/schedule/compare',
			'GET',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Schedule::compare_months(
					(string) $r->get_param( 'left' ),
					(string) $r->get_param( 'right' )
				)
			)
		);
		self::route(
			'/schedule/archive',
			'PUT',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					$body = Controller::body( $r, array( 'month', 'archived' ), 4096 );
					return Settings::update_schedule_archive(
						(string) ( $body['month'] ?? '' ),
						self::required_boolean( $body, 'archived' )
					);
				}
			)
		);
		self::route(
			'/schedule/revisions',
			'GET',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Schedule::month_revisions(
					(int) $r->get_param( 'month' ),
					(int) $r->get_param( 'year' )
				)
			)
		);
		self::route(
			'/schedule/auto-assign',
			'POST',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Schedule::auto_assign_month(
					Controller::body( $r, array( 'month', 'year', 'expectedToken' ), 4096 )
				)
			)
		);
		self::route(
			'/schedule/reset',
			'POST',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Schedule::reset_month_assignments(
					Controller::body( $r, array( 'month', 'year', 'expectedToken' ), 4096 )
				)
			)
		);
		self::route(
			'/schedule/revisions/(?P<id>[A-Za-z0-9_-]{1,64})/restore',
			'POST',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Schedule::restore_month_revision(
					(string) $r['id'],
					Controller::body( $r, array( 'expectedToken' ), 2048 )
				)
			)
		);
		// Preview may parse a workbook before any write. The commit path performs
		// its own fresh access check under the provisioning mutex immediately
		// before persistence, so do not hold the global mutex while parsing.
		self::route( '/schedule/import', 'POST', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Schedule_Importer::handle( $r ) ), array(), false );
		self::route( '/weeks/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::week( (string) $r['id'] ) ) );
		self::route(
			'/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions',
			'GET',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Schedule::week_revisions( (string) $r['id'] )
			)
		);
		self::route(
			'/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/revisions/(?P<revision_id>[A-Za-z0-9_-]{1,64})/restore',
			'POST',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Schedule::restore_week_revision(
					(string) $r['id'],
					(string) $r['revision_id'],
					Controller::body( $r, array( 'expectedToken' ), 2048 )
				)
			)
		);
		self::route( '/weeks/(?P<id>[A-Za-z0-9_-]{1,64})', 'PATCH', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::update_week( (string) $r['id'], Controller::body( $r, array( 'weekDate', 'bibleReading', 'month', 'year' ), 8192 ) ) ) );
		self::route(
			'/weeks/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Schedule::delete_week( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);
		self::route( '/weeks/(?P<id>[A-Za-z0-9_-]{1,64})/auto-assign', 'POST', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::revisioned_auto_assign( (string) $r['id'] ) ) );
		self::route( '/parts', 'POST', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::create_part( Controller::body( $r, self::part_fields(), 16384 ) ), 201 ) );
		self::route(
			'/parts/(?P<id>[A-Za-z0-9_-]{1,64})/eligible',
			'GET',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => array(
					'candidates' => Schedule::eligible_candidates(
						(string) $r['id'],
						(string) ( $r->get_param( 'role' ) ?? '' ),
						null === $r->get_param( 'includeSameWeekConflicts' )
							? false
							: Input::boolean( $r->get_param( 'includeSameWeekConflicts' ), 'includeSameWeekConflicts' ),
						null === $r->get_param( 'classroom' ) || '' === $r->get_param( 'classroom' )
							? 'main'
							: (string) $r->get_param( 'classroom' )
					),
				)
			)
		);
		self::route( '/parts/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::part( (string) $r['id'] ) ) );
		self::route( '/parts/(?P<id>[A-Za-z0-9_-]{1,64})', 'PATCH', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::update_part( (string) $r['id'], Controller::body( $r, self::part_fields(), 16384 ) ) ) );
		self::route(
			'/parts/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Schedule::delete_part( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);
		self::route( '/assignments', 'POST', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::revisioned_create_assignment( Controller::body( $r, array( 'meetingPartId', 'participantId', 'role', 'classroom', 'allowSameWeekConflict', 'sameWeekConflictToken' ), 4096 ) ), 201 ) );
		self::route(
			'/assignments',
			'PUT',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Oversight::upsert_assignment(
					Controller::body(
						$r,
						array( 'meetingPartId', 'participantId', 'role', 'classroom', 'expectedAssignmentId', 'expectedParticipantId', 'allowSameWeekConflict', 'sameWeekConflictToken' ),
						4096
					)
				)
			)
		);
		self::route( '/assignments/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::assignment( (string) $r['id'] ) ) );
		self::route( '/assignments/(?P<id>[A-Za-z0-9_-]{1,64})', 'PATCH', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Schedule::revisioned_update_assignment( (string) $r['id'], Controller::body( $r, array( 'participantId', 'allowSameWeekConflict', 'sameWeekConflictToken' ), 2048 ) ) ) );
		self::route(
			'/assignments/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Schedule::revisioned_delete_assignment( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);

		// Support and events.
		self::route( '/support', 'GET', 'clm_manage_support_roster', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Support_Roster::list( null === $r->get_param( 'month' ) ? null : (int) $r->get_param( 'month' ), null === $r->get_param( 'year' ) ? null : (int) $r->get_param( 'year' ) ) ) );
		self::route(
			'/support/candidates',
			'GET',
			'clm_manage_support_roster',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Support_Roster::admin_month_candidates(
					(int) $r->get_param( 'month' ),
					(int) $r->get_param( 'year' )
				)
			)
		);
		self::route( '/support', 'PUT', 'clm_manage_support_roster', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Support_Roster::set( Controller::body( $r, array( 'meetingWeekId', 'role', 'participantId', 'expectedToken' ), 4096 ) ) ) );
		self::route(
			'/support/revisions',
			'GET',
			'clm_manage_support_roster',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Support_Roster::month_revisions(
					(int) $r->get_param( 'month' ),
					(int) $r->get_param( 'year' )
				)
			)
		);
		self::route(
			'/support/reset-auto-fill',
			'POST',
			'clm_manage_support_roster',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Support_Roster::reset_auto_fill(
					Controller::body( $r, array( 'month', 'year', 'expectedToken' ), 4096 )
				)
			)
		);
		self::route(
			'/support/revisions/(?P<id>[A-Za-z0-9_-]{1,64})/restore',
			'POST',
			'clm_manage_support_roster',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Support_Roster::restore_month_revision(
					(string) $r['id'],
					Controller::body( $r, array( 'expectedToken' ), 2048 )
				)
			)
		);
		self::route(
			'/support/archive',
			'PUT',
			'clm_manage_support_roster',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					$body = Controller::body( $r, array( 'month', 'archived' ), 4096 );
					return Settings::update_support_archive(
						(string) ( $body['month'] ?? '' ),
						self::required_boolean( $body, 'archived' )
					);
				}
			)
		);
		self::route( '/support/digests/preview', 'POST', 'clm_manage_support_roster', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Support_Digests::preview( Controller::body( $r, array( 'weekId', 'sections' ), 4096 ) ) ), array(), false );
		self::route(
			'/support/auto-assign',
			'POST',
			'clm_manage_support_roster',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Support_Roster::revisioned_auto_assign(
					Controller::body(
						$r,
						array( 'month', 'year', 'weekIds', 'allowHistorical', 'expectedToken' ),
						16384
					)
				)
			)
		);
		self::route( '/events', 'GET', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Events::list() ) );
		self::route( '/events', 'POST', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Events::create( Controller::body( $r, array( 'type', 'label', 'startDate', 'endDate', 'notes', 'circuitOverseerName', 'serviceTalkTitle', 'closingSongNumber', 'publicTalkTitle', 'concludingTalkTitle', 'weekendClosingSongNumber', 'cancelsMidweek', 'cancelsWeekend' ), 16384 ) ), 201 ) );
		self::route( '/events/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Events::get( (string) $r['id'] ) ) );
		self::route( '/events/(?P<id>[A-Za-z0-9_-]{1,64})', 'PATCH', 'clm_manage_meeting_program', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Events::update( (string) $r['id'], Controller::body( $r, array( 'type', 'label', 'startDate', 'endDate', 'notes', 'circuitOverseerName', 'serviceTalkTitle', 'closingSongNumber', 'publicTalkTitle', 'concludingTalkTitle', 'weekendClosingSongNumber', 'cancelsMidweek', 'cancelsWeekend' ), 16384 ) ) ) );
		self::route(
			'/events/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_meeting_program',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Events::delete( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);

		// Public-talk administration. Public submissions live in Public_Forms.
		self::route( '/talks', 'GET', 'clm_manage_public_talks', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::talks() ) );
		// The circuit overseer's weekend programme and who conducts the Watchtower study.
		self::route(
			'/weekend-meetings',
			'GET',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Weekend_Meetings::console( $r->get_param( 'from' ), $r->get_param( 'to' ) )
			)
		);
		self::route(
			'/watchtower-conductor/candidates',
			'GET',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Watchtower_Conductors::candidates( (string) $r->get_param( 'date' ) ) )
		);
		self::route(
			'/watchtower-conductor',
			'PUT',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Watchtower_Conductors::choose_for_console( Controller::body( $r, array( 'date', 'participantId', 'expectedVersion' ), 1024 ) ) )
		);
		self::route(
			'/talk-assignment-candidates',
			'GET',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Talks::assignment_candidates(
					null === $r->get_param( 'date' ) ? null : (string) $r->get_param( 'date' ),
					null === $r->get_param( 'talkId' ) ? null : (string) $r->get_param( 'talkId' )
				)
			)
		);
		self::route(
			'/talks',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				return Public_Talks::create( Controller::body( $r, self::talk_fields(), 32768 ) );
				},
				201
			)
		);
		self::route(
			'/talks/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				$talk = Public_Talks::get( (string) $r['id'] );
				Security::require_audit( 'talk.reveal', 'public_talk', (string) $talk['id'] );
				return $talk;
				}
			)
		);
		self::route(
			'/talks/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT, PATCH',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				return Public_Talks::update( (string) $r['id'], Controller::body( $r, self::talk_fields( true ), 32768 ) );
				}
			)
		);
		self::route(
			'/talks/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				Public_Talks::delete( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);
		self::route(
			'/talks/(?P<id>[A-Za-z0-9_-]{1,64})/invites',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				return Public_Talks::issue_invite( (string) $r['id'], Controller::body( $r, array( 'expiresAt' ), 2048 ) );
				},
				201
			)
		);
		self::route(
			'/talk-invites/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				Public_Talks::revoke_invite( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);
		self::route( '/talk-confirmations', 'GET', 'clm_manage_public_talks', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Public_Talks::confirmations( null === $r->get_param( 'talkId' ) ? null : (string) $r->get_param( 'talkId' ) ) ) );
		self::route( '/talk-confirmations/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_manage_public_talks', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Public_Talks::confirmation( (string) $r['id'] ) ) );
		self::route( '/public-talk-programme', 'GET', 'clm_manage_public_talks', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Public_Talk_Outlines::bundle() + array( 'awayTalks' => Public_Talk_Away::list() ) ) );
		self::route(
			'/public-talk-outlines',
			'GET',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => array(
					'outlines'    => Public_Talk_Outlines::list_outlines_with_uses(),
					'repeatWeeks' => Public_Talk_Outlines::repeat_weeks(),
				)
			)
		);
		self::route(
			'/public-talk-outlines',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Outlines::create_outline( Controller::body( $r, array( 'number', 'title' ), 4096 ) );
				},
				201
			)
		);
		self::route(
			'/public-talk-outlines/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Outlines::update_outline( (string) $r['id'], Controller::body( $r, array( 'number', 'title', 'active' ), 4096 ) );
				}
			)
		);
		self::route(
			'/public-talk-speakers/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Outlines::save_speaker( (string) $r['id'], Controller::body( $r, array( 'approved', 'outlineIds' ), 16384 ) );
				}
			)
		);
		self::route(
			'/public-talk-visiting-speakers',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Outlines::create_visiting( Controller::body( $r, array( 'name', 'congregation', 'contact', 'outlineIds' ), 16384 ) );
				},
				201
			)
		);
		self::route(
			'/public-talk-visiting-speakers/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Outlines::update_visiting( (string) $r['id'], Controller::body( $r, array( 'name', 'congregation', 'contact', 'active', 'outlineIds' ), 16384 ) );
				}
			)
		);
		self::route(
			'/public-talk-away/schedule-pdf',
			'GET',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					$export = \CLM\OverseerSuite\Public_Talk_Away_Export::build( $r->get_param( 'from' ), $r->get_param( 'to' ) );
					Security::require_audit(
						'public_talks.away_schedule_pdf',
						'public_talk_away',
						hash( 'sha256', $export['from'] . '|' . $export['to'] ),
						null,
						'success',
						array(
							'record_count' => $export['count'],
							'byte_size'    => strlen( $export['bytes'] ),
						)
					);
					return array(
						'fileName' => $export['filename'],
						'mimeType' => $export['mime'],
						'pdf'      => base64_encode( $export['bytes'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PDF bytes carried in JSON, not code obfuscation.
					);
				}
			)
		);
		self::route(
			'/public-talk-away',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Away::create( Controller::body( $r, array( 'date', 'participantId', 'outlineId', 'customOutline', 'customTitle', 'title', 'destination', 'notes' ), 8192 ) );
				},
				201
			)
		);
		self::route(
			'/public-talk-away/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Away::update( (string) $r['id'], Controller::body( $r, array( 'date', 'participantId', 'outlineId', 'customOutline', 'customTitle', 'title', 'destination', 'notes', 'expectedVersion' ), 8192 ) );
				}
			)
		);
		self::route(
			'/public-talk-away/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					Public_Talk_Away::delete( (string) $r['id'] );
					return array( 'success' => true );
				}
			)
		);
		self::route(
			'/public-talk-auto-fill/preview',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Autofill::preview( Controller::body( $r, array( 'from', 'weeks', 'repeatWeeks', 'replaceUnlocked' ), 4096 ) );
				}
			)
		);
		self::route(
			'/public-talk-auto-fill/apply',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Autofill::apply( Controller::body( $r, array( 'from', 'weeks', 'repeatWeeks', 'replaceUnlocked', 'proposals' ), 65536 ) );
				}
			)
		);
		self::route(
			'/public-talk-import',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					return Public_Talk_Import::handle( Controller::body( $r, array( 'csv', 'mode', 'conflictPolicy' ), 262144 ) );
				}
			)
		);
		self::route(
			'/public-talk-outline-suggestions/setting',
			'PUT',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					$body = Controller::body( $r, array( 'enabled' ), 1024 );
					return Public_Talk_Outlines::set_suggestions_enabled( Input::boolean( $body['enabled'] ?? null, 'enabled' ) );
				}
			)
		);
		self::route(
			'/public-talk-outline-suggestions/(?P<id>[A-Za-z0-9_-]{1,64})/review',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Security::require_browser_session();
					$body = Controller::body( $r, array( 'decision' ), 1024 );
					return Public_Talk_Outlines::review_suggestion( (string) $r['id'], (string) ( $body['decision'] ?? '' ) );
				}
			)
		);
		self::route(
			'/talk-confirmations/(?P<id>[A-Za-z0-9_-]{1,64})/review',
			'POST',
			'clm_manage_public_talks',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				$b = Controller::body( $r, array( 'decision' ), 2048 );
				return Public_Talks::review_confirmation( (string) $r['id'], (string) ( $b['decision'] ?? '' ) );
				}
			)
		);

		// Emergency administration; detail routes enforce browser-session access in-domain.
		self::route( '/families', 'GET', 'clm_manage_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::list_family_directory( null === $r->get_param( 'groupId' ) ? null : (int) $r->get_param( 'groupId' ) ) ) );
		self::route( '/families/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_manage_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::get_directory_family( (string) $r['id'] ) ) );
		self::route( '/emergency/info-request', 'GET', 'clm_view_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency_Info_Request::console() ) );
		self::route( '/emergency/info-request', 'PUT', 'clm_manage_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency_Info_Request::save( Controller::body( $r, array( 'enabled', 'message', 'askAgain', 'expectedVersion' ), 8192 ) ) ) );
		self::route( '/emergency/families', 'GET', 'clm_view_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::list_families( null === $r->get_param( 'groupId' ) ? null : (int) $r->get_param( 'groupId' ) ) ) );
		self::route( '/emergency/families', 'POST', 'clm_manage_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::create_family( Controller::body( $r, array( 'groupId', 'name', 'notes', 'members' ), 65536 ) ), 201 ) );
		self::route( '/emergency/families/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_view_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::get_family( (string) $r['id'] ) ) );
		self::route( '/emergency/families/(?P<id>[A-Za-z0-9_-]{1,64})', 'PATCH', 'clm_manage_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::update_family( (string) $r['id'], Controller::body( $r, array( 'groupId', 'name', 'notes', 'members', 'expectedUpdatedAt' ), 65536 ) ) ) );
		self::route(
			'/emergency/families/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_emergency',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Emergency::delete_family( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);
		self::route( '/emergency/families/(?P<id>[A-Za-z0-9_-]{1,64})/record', 'PUT', 'clm_manage_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::upsert_record( (string) $r['id'], Controller::body( $r, array( 'payload', 'expectedUpdatedAt' ), 131072 ) ) ) );
		self::route( '/emergency/records/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_view_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::reveal_record( (string) $r['id'] ) ) );
		self::route(
			'/emergency/records/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_emergency',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Emergency::delete_record( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);
		self::route(
			'/emergency/families/(?P<id>[A-Za-z0-9_-]{1,64})/invites',
			'POST',
			'clm_manage_emergency',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				return Emergency::issue_invite( (string) $r['id'], Controller::body( $r, array( 'label', 'expiresAt', 'maxUses' ), 4096 ) );
				},
				201
			)
		);
		self::route(
			'/emergency/invites/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_emergency',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				Emergency::revoke_invite( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);
		self::route( '/emergency/deletion-requests', 'GET', 'clm_manage_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::deletion_requests( null === $r->get_param( 'groupId' ) ? null : (int) $r->get_param( 'groupId' ) ) ) );
		self::route( '/emergency/deletion-requests/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_manage_emergency', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Emergency::reveal_deletion_request( (string) $r['id'] ) ) );
		self::route(
			'/emergency/deletion-requests/(?P<id>[A-Za-z0-9_-]{1,64})/resolve',
			'POST',
			'clm_manage_emergency',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					$b = Controller::body( $r, array( 'deleteRecord' ), 2048 );
					return Emergency::resolve_deletion_request( (string) $r['id'], self::required_boolean( $b, 'deleteRecord' ) );
				}
			)
		);

		// Consolidated territory administration.
		$assigned_territory_permission = Controller::permission_with(
			Capabilities::ACCESS_CONSOLE,
			static fn( \WP_REST_Request $r ): bool|\WP_Error => Territories::assigned_cards_permission()
		);
		self::route(
			'/territories/assigned',
			'GET',
			Capabilities::ACCESS_CONSOLE,
			static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Territories::assigned_cards() ),
			array(),
			false,
			$assigned_territory_permission
		);
		self::route(
			'/territories/assigned/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			Capabilities::ACCESS_CONSOLE,
			static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Territories::assigned_card( (string) $r['id'] ) ),
			array(),
			false,
			$assigned_territory_permission
		);
		self::route( '/territories', 'GET', 'clm_manage_territories', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Territories::list() ) );
		self::route(
			'/territories',
			'POST',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				return Territories::create( Controller::body( $r, self::territory_fields(), 1048576 ) );
				},
				201
			)
		);
		self::route(
			'/territories/overview',
			'GET',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn() => Territories::overview(
					null === $r->get_param( 'includeRecentlyCompleted' )
						? false
						: Input::boolean( $r->get_param( 'includeRecentlyCompleted' ), 'includeRecentlyCompleted' )
				)
			)
		);
		self::route( '/territories/overseers', 'GET', 'clm_manage_territories', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::territory_overseers() ) );
		self::route(
			'/territory-allocation-cycles',
			'GET',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Territory_Allocation_Cycles::dashboard(
					null === $r->get_param( 'territoryId' ) ? null : (string) $r->get_param( 'territoryId' ),
					null === $r->get_param( 'includeHistory' ) ? false : Input::boolean( $r->get_param( 'includeHistory' ), 'includeHistory' ),
					null === $r->get_param( 'historyOffset' )
						? 0
						: Input::integer( $r->get_param( 'historyOffset' ), 0, 2147483647, 'historyOffset' ),
					null === $r->get_param( 'historyLimit' )
						? Territory_Allocation_Cycles::HISTORY_DEFAULT_LIMIT
						: Input::integer(
							$r->get_param( 'historyLimit' ),
							1,
							Territory_Allocation_Cycles::HISTORY_MAX_LIMIT,
							'historyLimit'
						)
				)
			)
		);
		self::route(
			'/territory-allocation-cycles/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Territory_Allocation_Cycles::detail( (string) $r['id'] ) )
		);
		self::route(
			'/territory-allocation-cycles/(?P<id>[A-Za-z0-9_-]{1,64})/progress',
			'PUT',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Territory_Allocation_Cycles::update_progress(
					(string) $r['id'],
					Controller::body( $r, array( 'expectedVersion', 'sourceRevision', 'workedRoadIds', 'partialRoadIds' ), Territory_Allocation_Cycles::REST_BODY_MAX_BYTES )
				)
			)
		);
		self::route(
			'/territory-allocation-cycles/(?P<id>[A-Za-z0-9_-]{1,64})/refresh-source',
			'POST',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Territory_Allocation_Cycles::refresh_source(
					(string) $r['id'],
					Controller::body( $r, array( 'expectedVersion', 'sourceRevision', 'targetSourceRevision' ), 4096 )
				)
			)
		);
		self::route(
			'/territory-allocation-cycles/(?P<id>[A-Za-z0-9_-]{1,64})/complete',
			'POST',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Territory_Allocation_Cycles::complete(
					(string) $r['id'],
					Controller::body( $r, array( 'expectedVersion', 'dateCompleted', 'confirmIncomplete', 'sourceRevision' ), 4096 )
				)
			)
		);
		self::route(
			'/territory-allocation-cycles/(?P<id>[A-Za-z0-9_-]{1,64})/reopen',
			'POST',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Territory_Allocation_Cycles::reopen(
					(string) $r['id'],
					Controller::body( $r, array( 'expectedVersion' ), 2048 )
				)
			)
		);
		self::route(
			'/territories/map-source/parse',
			'POST',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Territory_Map_Source::parse(
					Controller::body( $r, array( 'fileName', 'dataUrl' ), Territory_Map_Source::REST_BODY_MAX_BYTES )
				)
			),
			array(),
			false
		);
		self::route(
			'/territories/map-card-boundaries',
			'GET',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => array( 'items' => Territory_Map_Cards::boundary_references() )
			)
		);
		self::route(
			'/territories/(?P<id>[A-Za-z0-9_-]{1,64})/road-lookup',
			'POST',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Territory_Road_Lookup::lookup(
					(string) $r['id'],
					Controller::body( $r, array( 'bounds' ), Territory_Road_Lookup::REST_BODY_MAX_BYTES )
				)
			),
			array(),
			false
		);
		self::route(
			'/territories/(?P<id>[A-Za-z0-9_-]{1,64})/map-card',
			'GET',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Territory_Map_Cards::get( (string) $r['id'] ) )
		);
		self::route(
			'/territories/(?P<id>[A-Za-z0-9_-]{1,64})/map-card',
			'PUT',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Territory_Map_Cards::put(
					(string) $r['id'],
					Controller::body( $r, array( 'renderedImageDataUrl', 'editorMetadata', 'rendererRevision' ), Territory_Map_Cards::REST_BODY_MAX_BYTES )
				)
			)
		);
		self::route(
			'/territories/(?P<id>[A-Za-z0-9_-]{1,64})/map-card',
			'DELETE',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					Territory_Map_Cards::delete( (string) $r['id'] );
					return array( 'success' => true );
				}
			)
		);
		self::route(
			'/territories/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				$territory = Territories::get( (string) $r['id'] );
				$group_id  = null === $territory['groupId'] ? null : (int) $territory['groupId'];
				Security::require_audit( 'territory.reveal', 'territory', (string) $territory['id'], $group_id );
				return $territory;
				}
			)
		);
		self::route(
			'/territories/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				return Territories::update( (string) $r['id'], Controller::body( $r, self::territory_fields(), 1048576 ) );
				}
			)
		);
		self::route(
			'/territories/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				Territories::delete( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);
		self::route( '/territory-assignments', 'GET', 'clm_manage_territories', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Territories::assignments( null === $r->get_param( 'serviceYear' ) ? null : (string) $r->get_param( 'serviceYear' ), null === $r->get_param( 'territoryId' ) ? null : (string) $r->get_param( 'territoryId' ) ) ) );
		self::route( '/territory-record', 'GET', 'clm_manage_territories', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Territory_Assignment_Record::get( (int) ( $r->get_param( 'serviceYear' ) ?? Territory_Assignment_Record::current_service_year() ) ) ) );
		self::route( '/territory-requests', 'GET', 'clm_manage_territories', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Territories::list_requests( null === $r->get_param( 'groupId' ) ? null : (int) $r->get_param( 'groupId' ), null === $r->get_param( 'status' ) ? null : (string) $r->get_param( 'status' ) ) ) );
		self::route(
			'/territory-requests/(?P<id>[A-Za-z0-9_-]{1,64})/approve',
			'POST',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Territories::approve_request( (string) $r['id'], Controller::body( $r, array( 'territoryId', 'assigneeType', 'overseerUserId', 'circuitOverseerName', 'participantId', 'serviceYear', 'dateAssigned' ), 4096 ) ) )
		);
		self::route(
			'/territory-requests/(?P<id>[A-Za-z0-9_-]{1,64})/decline',
			'POST',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
					return array( 'request' => Territories::decline_request( (string) $r['id'] ) );
				}
			)
		);
		self::route( '/territory-publishers', 'GET', 'clm_manage_territories', static fn() => Controller::run( static fn(): array => array( 'publishers' => Territories::servant_publishers() ) ) );
		self::route( '/territory-assignments', 'POST', 'clm_manage_territories', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Territories::create_assignment( Controller::body( $r, array( 'territoryId', 'assigneeType', 'overseerUserId', 'circuitOverseerName', 'participantId', 'serviceYear', 'dateAssigned' ), 4096 ) ), 201 ) );
		self::route( '/territory-assignments/(?P<id>[A-Za-z0-9_-]{1,64})', 'GET', 'clm_manage_territories', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Territories::assignment( (string) $r['id'] ) ) );
		self::route( '/territory-assignments/(?P<id>[A-Za-z0-9_-]{1,64})', 'PATCH', 'clm_manage_territories', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Territories::update_assignment( (string) $r['id'], Controller::body( $r, array( 'assigneeType', 'overseerUserId', 'circuitOverseerName', 'participantId', 'dateAssigned', 'dateCompleted' ), 4096 ) ) ) );
		self::route(
			'/territory-assignments/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Territories::delete_assignment( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);
		self::route( '/territory-boundaries', 'GET', 'clm_manage_territories', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::territory_boundary_summaries() ) );
		self::route(
			'/territory-boundaries',
			'POST',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				return Territories::create_boundary( Controller::body( $r, array( 'name', 'coordinates' ), 524288 ) );
				},
				201
			)
		);
		self::route(
			'/territory-boundaries/(?P<id>[A-Za-z0-9_-]{1,64})',
			'GET',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				$boundary = Territories::boundary( (string) $r['id'] );
				Security::require_audit( 'territory.boundary.reveal', 'congregation_boundary', (string) $boundary['id'], null );
				return $boundary;
				}
			)
		);
		self::route(
			'/territory-boundaries/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				return Territories::update_boundary( (string) $r['id'], Controller::body( $r, array( 'name', 'coordinates' ), 524288 ) );
				}
			)
		);
		self::route(
			'/territory-boundaries/(?P<id>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_manage_territories',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r ): array {
				Security::require_browser_session();
				Territories::delete_boundary( (string) $r['id'] );
				return array( 'success' => true );
				}
			)
		);

		self::route( '/analysis', 'GET', 'clm_view_group_members', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Analysis::summary( (int) ( $r->get_param( 'windowMonths' ) ? $r->get_param( 'windowMonths' ) : 6 ) ) ) );
		self::route( '/ui-preferences', 'GET', 'clm_access_console', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Settings::ui_preferences() ) );
		self::route(
			'/settings',
			'GET',
			'clm_manage_security',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function (): array {
				Security::require_browser_session();
				$settings = Settings::get();
				Security::require_audit( 'settings.reveal', 'settings', 'global' );
				return $settings;
				}
			)
		);
		self::route( '/settings/assignment-rotations', 'PUT', 'clm_manage_security', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Settings::put_assignment_rotations( Controller::body( $r, array( 'chairmanOrder', 'cbsConductorOrder', 'counselorOrder', 'expectedRevision' ), 32768 ) ) ) );
		self::route( '/settings', 'PUT', 'clm_manage_security', static fn( \WP_REST_Request $r ) => Controller::run( static fn() => Settings::put( Controller::body( $r, array( 'congregationName', 'circuitOverseerName', 'classroomCount', 'partTypeMinRatings', 'supportDefaultMonth', 'supportSecurityContact', 'supportSecurityPhone', 'supportSoundContact', 'supportSoundPhone', 'showPreviousMonthInline', 'scheduleArchivedMonths', 'emergencyConsentVersion', 'participantRetentionDays', 'auditRetentionDays', 'mailMetadataRetentionDays', 'inviteRetentionDays', 'importMetadataRetentionDays', 'talkRemindersEnabled', 'supportDigestEnabled', 'supportDigestRecipientUserId', 'supportDigestHour', 'supportDigestSections', 'reportRemindersEnabled', 'reportReminderDays', 'reportReminderHour', 'requestNotices', 'midweekMeetingDay', 'circuitVisitMeetingDay', 'weekendMeetingDay', 'midweekStartTime', 'defaultCountry', 'supportRoles', 'supportSectionLabels', 'serviceScheduleKinds', 'serviceCartDay', 'talkReminderLeadDays', 'supportDigestLeadDays', 'territoryServiceYearStartMonth', 'cancellingEventTypes', 'hallCongregations', 'territoryMapDefaultView' ), 65536 ) ) ) );
		// The regular Watchtower conductor. He is not one of the general settings:
		// saving him checks the coming chairmen, and may be refused.
		self::route( '/settings/watchtower-conductor', 'GET', 'clm_manage_security', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Watchtower_Conductors::settings() ) );
		self::route( '/settings/watchtower-conductor', 'PUT', 'clm_manage_security', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Watchtower_Conductors::save_regular( Controller::body( $r, array( 'participantId', 'expectedParticipantId', 'allowNeeded' ), 1024 ) ) ) );
		// The privacy notice people confirm reading in the apps. The Secretary
		// writes it and does not hold clm_manage_security, so it has its own
		// routes behind the capability for publisher records.
		self::route( '/privacy-notice', 'GET', Privacy_Notice::CAPABILITY, static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Privacy_Notice::console() ) );
		self::route( '/privacy-notice', 'PUT', Privacy_Notice::CAPABILITY, static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Privacy_Notice::save( Controller::body( $r, array( 'enabled', 'text', 'buttonLabel', 'askAgain', 'expectedRevision' ), 32768 ) ) ) );
		// The Congregation Notice Board. The Coordinator and Secretary run it. The
		// Service Overseer opens it, and sends notices and changes for their
		// approval; every change below checks again who makes it.
		$board_permission = Controller::permission_with( 'clm_access_console', array( Announcements::class, 'screen_permission' ) );
		self::route( '/announcements', 'GET', 'clm_access_console', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Announcements::console() ), array(), false, $board_permission );
		self::route(
			'/announcements',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Announcements::admin_create(
					wp_get_current_user(),
					Controller::body( $r, array( 'title', 'body', 'category', 'isPinned', 'expiryDays', 'isStanding', 'audienceType', 'audienceGroupId', 'attachments' ), 15728640 )
				),
				201
			),
			array(),
			true,
			$board_permission
		);
		self::route(
			'/announcements/proposals',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Announcements::admin_propose( wp_get_current_user(), Controller::body( $r, Notice_Proposals::INPUT_KEYS, 15728640 ) ),
				201
			),
			array(),
			true,
			$board_permission
		);
		self::route(
			'/announcements/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/withdraw',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Announcements::admin_withdraw( wp_get_current_user(), (string) $r['id'] ) ),
			Controller::id_arg(),
			true,
			$board_permission
		);
		self::route(
			'/announcements/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/approve',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Announcements::admin_decide( wp_get_current_user(), (string) $r['id'], true, null, Controller::optional_body( $r, array( 'attachmentIds' ), 4096 )['attachmentIds'] ?? null ) ),
			Controller::id_arg(),
			true,
			$board_permission
		);
		self::route(
			'/announcements/proposals/(?P<id>[A-Za-z0-9_-]{1,64})/decline',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Announcements::admin_decide( wp_get_current_user(), (string) $r['id'], false, Controller::optional_body( $r, array( 'note' ), 4096 )['note'] ?? null ) ),
			Controller::id_arg(),
			true,
			$board_permission
		);
		self::route(
			'/announcements/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Announcements::admin_update(
					wp_get_current_user(),
					(string) $r['id'],
					Controller::body( $r, array( 'title', 'body', 'category', 'isPinned', 'expiryDays', 'isStanding', 'audienceType', 'audienceGroupId', 'revision' ), 32768 )
				)
			),
			Controller::id_arg(),
			true,
			$board_permission
		);
		self::route(
			'/announcements/(?P<id>[A-Za-z0-9_-]{1,64})/pin',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Announcements::admin_pin(
					wp_get_current_user(),
					(string) $r['id'],
					Controller::body( $r, array( 'pinned' ), 256 )
				)
			),
			Controller::id_arg(),
			true,
			$board_permission
		);
		self::route(
			'/announcements/(?P<id>[A-Za-z0-9_-]{1,64})/turn-off',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Announcements::admin_turn_off( wp_get_current_user(), (string) $r['id'] )
			),
			Controller::id_arg(),
			true,
			$board_permission
		);
		self::route(
			'/announcements/(?P<id>[A-Za-z0-9_-]{1,64})/attachments',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Announcements::admin_upload_attachment(
					wp_get_current_user(),
					(string) $r['id'],
					Controller::body( $r, array( 'fileName', 'mimeType', 'contentBase64', 'revision' ), 12582912 )
				),
				201
			),
			Controller::id_arg(),
			true,
			$board_permission
		);
		self::route(
			'/announcements/(?P<id>[A-Za-z0-9_-]{1,64})/attachments/(?P<mediaId>[A-Za-z0-9_-]{1,64})',
			'DELETE',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Announcements::admin_delete_attachment(
					wp_get_current_user(),
					(string) $r['id'],
					(string) $r['mediaId']
				)
			),
			array_merge(
				Controller::id_arg(),
				array(
					'mediaId' => array(
						'required'          => true,
						'validate_callback' => static fn( mixed $value ): bool => is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $value ),
					),
				)
			),
			true,
			$board_permission
		);
		self::route(
			'/audit',
			'GET',
			'clm_view_audit',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Oversight::audit(
					(int) ( $r->get_param( 'per_page' ) ? $r->get_param( 'per_page' ) : 50 ),
					(int) ( $r->get_param( 'page' ) ? $r->get_param( 'page' ) : 1 ),
					array(
						'q'        => $r->get_param( 'q' ),
						'category' => $r->get_param( 'category' ),
						'group_id' => $r->get_param( 'group_id' ),
						'outcome'  => $r->get_param( 'outcome' ),
						'from'     => $r->get_param( 'from' ),
					)
				)
			)
		);
		self::route( '/access/groups', 'GET', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::access_groups() ) );
		self::route( '/access/users', 'GET', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::access_users() ) );
		self::route( '/access/participants', 'GET', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::linkable_participants() ) );
		self::route( '/access/users/(?P<user_id>\d+)/participant-link', 'PUT', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::update_participant_link( (int) $r['user_id'], Controller::body( $r, array( 'participantId', 'expectedRevision' ), 2048 ) ) ) );
		self::route( '/access/users/(?P<user_id>\d+)', 'PUT', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::update_access( (int) $r['user_id'], Controller::body( $r, array( 'groups', 'capabilities', 'roles' ), 32768 ) ) ) );
		self::route( '/access/special-assignments', 'GET', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::special_assignments() ) );
		self::route( '/access/users/(?P<user_id>\d+)/special-assignment', 'PUT', 'clm_manage_access', static fn( \WP_REST_Request $r ) => Controller::run( static fn(): array => Oversight::update_special_assignment( (int) $r['user_id'], Controller::body( $r, array( 'assignment', 'assigned' ), 2048 ) ) ) );

		// Public witnessing: locations, shifts, their dates, and who is booked. A
		// change that touches bookings answers with a question first.
		self::route(
			'/public-witnessing',
			'GET',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Witnessing::bundle( $r->get_param( 'from' ), $r->get_param( 'to' ) )
			)
		);
		self::route(
			'/public-witnessing/locations',
			'POST',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Witnessing::create_location(
					Controller::body( $r, array( 'name', 'address', 'notes' ), 8192 )
				),
				201
			)
		);
		self::route(
			'/public-witnessing/locations/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Witnessing::update_location(
					(string) $r['id'],
					Controller::body( $r, array( 'rowVersion', 'name', 'address', 'notes', 'active', 'questionToken' ), 8192 )
				)
			),
			Controller::id_arg()
		);
		self::route(
			'/public-witnessing/shifts',
			'POST',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Witnessing::create_shift(
					Controller::body( $r, array( 'locationId', 'recurrence', 'weekday', 'date', 'startTime', 'endTime', 'capacity', 'groupId', 'notes', 'questionToken' ), 8192 )
				)
			)
		);
		self::route(
			'/public-witnessing/shifts/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Witnessing::update_shift(
					(string) $r['id'],
					Controller::body( $r, array( 'rowVersion', 'startTime', 'endTime', 'capacity', 'groupId', 'notes', 'ended', 'questionToken' ), 8192 )
				)
			),
			Controller::id_arg()
		);
		self::route(
			'/public-witnessing/people/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PUT',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Witnessing::set_approval(
					(string) $r['id'],
					Controller::body( $r, array( 'approved', 'questionToken' ), 1024 )
				)
			),
			Controller::id_arg()
		);
		self::route(
			'/public-witnessing/shifts/(?P<id>[A-Za-z0-9_-]{1,64})/dates',
			'POST',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Witnessing::set_date_cancelled(
					(string) $r['id'],
					Controller::body( $r, array( 'rowVersion', 'date', 'cancelled', 'questionToken' ), 8192 )
				)
			),
			Controller::id_arg()
		);
		self::route(
			'/public-witnessing/shifts/(?P<id>[A-Za-z0-9_-]{1,64})/people',
			'POST',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Witnessing::assign(
					(string) $r['id'],
					Controller::body( $r, array( 'date', 'participantId' ), 8192 )
				)
			),
			Controller::id_arg()
		);
		self::route(
			'/public-witnessing/shifts/(?P<id>[A-Za-z0-9_-]{1,64})/people/remove',
			'POST',
			Capabilities::MANAGE_SERVICE_SCHEDULE,
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Public_Witnessing::remove(
					(string) $r['id'],
					Controller::body( $r, array( 'date', 'participantId' ), 8192 )
				)
			),
			Controller::id_arg()
		);
		// Maintenance: the yearly plan, its task cards and who works on them.
		$maintenance_manager = static fn (): bool|\WP_Error => Maintenance::screen_permission();
		$maintenance_chooser = static fn (): bool => Maintenance::current_user_can_choose_contacts();
		$maintenance_pdf     = static function ( array $export, string $audit_action, string $object_id ): array {
			Security::require_audit( $audit_action, 'maintenance', $object_id, null, 'success', array( 'byte_size' => strlen( $export['bytes'] ) ) );
			return array(
				'fileName' => $export['filename'],
				'mimeType' => $export['mime'],
				'pdf'      => base64_encode( $export['bytes'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PDF bytes carried in JSON, not code obfuscation.
			);
		};
		self::route(
			'/maintenance',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::console(
					is_numeric( $r->get_param( 'year' ) ) ? (int) $r->get_param( 'year' ) : null
				)
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/contacts',
			'PUT',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::save_contacts(
					Controller::body( $r, array( 'khcId', 'assistantId', 'expectedUpdatedAt' ), 2048, true )
				)
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_chooser )
		);
		self::route(
			'/maintenance/cards',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::save_card(
					Controller::body( $r, array( 'code', 'title', 'category', 'frequencyMonths', 'scheduledMonths', 'isHighRisk', 'congregationId', 'reminders', 'checklist', 'active' ), 131072 ),
					null,
					Maintenance::wp_actor()
				),
				201
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/cards/import',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::import_cards_batch(
					Controller::body( $r, array( 'cards' ), 12 * 1024 * 1024 ),
					Maintenance::wp_actor()
				)
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/cards/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::save_card(
					Controller::body( $r, array( 'code', 'title', 'category', 'frequencyMonths', 'scheduledMonths', 'isHighRisk', 'congregationId', 'reminders', 'checklist', 'active', 'rowVersion' ), 131072 ),
					(string) $r['id'],
					Maintenance::wp_actor()
				)
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/cards/(?P<id>[A-Za-z0-9_-]{1,64})/archive',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::set_card_active( (string) $r['id'], false, Maintenance::wp_actor() )
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/cards/(?P<id>[A-Za-z0-9_-]{1,64})/restore',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::set_card_active( (string) $r['id'], true, Maintenance::wp_actor() )
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/cards/(?P<id>[A-Za-z0-9_-]{1,64})/skip-month',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::skip_month(
					(string) $r['id'],
					Controller::body( $r, array( 'month', 'rowVersion' ), 1024 ),
					Maintenance::wp_actor()
				)
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/cards/(?P<id>[A-Za-z0-9_-]{1,64})/pdf',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => $maintenance_pdf(
					Maintenance::read_card_pdf( (string) $r['id'], Maintenance::wp_actor() ),
					'maintenance.card_pdf',
					(string) $r['id']
				)
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/assignments',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::create_assignment(
					Controller::body( $r, array( 'cardId', 'mainAssigneeId', 'congregationId', 'helperIds', 'dueDate', 'scheduledMonth', 'instructionsNote' ), 8192 ),
					Maintenance::wp_actor()
				),
				201
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})',
			'PATCH',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::update_assignment(
					(string) $r['id'],
					Controller::body( $r, array( 'mainAssigneeId', 'congregationId', 'helperIds', 'dueDate', 'scheduledMonth', 'instructionsNote', 'rowVersion' ), 8192 ),
					Maintenance::wp_actor()
				)
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/checklist',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::update_checklist_item(
					(string) $r['id'],
					Controller::body( $r, array( 'itemId', 'status' ), 2048 ),
					Maintenance::wp_actor()
				)
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/complete',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::submit_completion(
					(string) $r['id'],
					Controller::body( $r, array( 'completedDate', 'durationMinutes', 'volunteerCount', 'repairNotes', 'rowVersion' ), 16384 ),
					Maintenance::wp_actor()
				)
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/record',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::mark_recorded( (string) $r['id'], Maintenance::wp_actor() )
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/cancel',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::cancel_assignment(
					(string) $r['id'],
					Maintenance::wp_actor(),
					Controller::optional_body( $r, array( 'rowVersion' ), 1024 )
				)
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/assignments/(?P<id>[A-Za-z0-9_-]{1,64})/pdf',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => $maintenance_pdf(
					Maintenance::read_assignment_pdf( (string) $r['id'], Maintenance::wp_actor() ),
					'maintenance.assignment_pdf',
					(string) $r['id']
				)
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/helper-requests/(?P<id>[A-Za-z0-9_-]{1,64})/handle',
			'POST',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::handle_helper_request(
					(string) $r['id'],
					Controller::body( $r, array( 'decision', 'addHelperIds' ), 4096 ),
					Maintenance::wp_actor()
				)
			),
			Controller::id_arg(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/yearly-schedule',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::yearly_schedule(
					is_numeric( $r->get_param( 'year' ) ) ? (int) $r->get_param( 'year' ) : (int) current_datetime()->format( 'Y' ),
					Maintenance::wp_actor()
				)
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/yearly-schedule/pdf',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static function () use ( $r, $maintenance_pdf ): array {
					$year = is_numeric( $r->get_param( 'year' ) ) ? (int) $r->get_param( 'year' ) : (int) current_datetime()->format( 'Y' );
					return $maintenance_pdf(
						Maintenance::yearly_schedule_pdf( $year, Maintenance::wp_actor() ),
						'maintenance.yearly_schedule_pdf',
						(string) $year
					);
				}
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		self::route(
			'/maintenance/candidates',
			'GET',
			'clm_access_console',
			static fn( \WP_REST_Request $r ) => Controller::run(
				static fn(): array => Maintenance::candidates( Maintenance::wp_actor() )
			),
			array(),
			null,
			Controller::permission_with( 'clm_access_console', $maintenance_manager )
		);
		// phpcs:enable Generic.CodeAnalysis.UnusedFunctionParameter.Found
	}

	/**
	 * Register one authenticated REST route.
	 *
	 * @param string              $path       Route path.
	 * @param string|string[]     $methods    Accepted HTTP methods.
	 * @param string              $capability Required CLM capability.
	 * @param callable            $callback   REST callback.
	 * @param array<string,mixed> $args       WordPress argument schema.
	 * @param bool|null           $serialize  Whether to require a fresh access
	 *                                        check under the provisioning mutex.
	 * @param callable|null       $permission Optional authoritative permission callback.
	 */
	private static function route(
		string $path,
		string|array $methods,
		string $capability,
		callable $callback,
		array $args = array(),
		?bool $serialize = null,
		?callable $permission = null
	): void {
		$serialize = null === $serialize ? self::is_mutation_method( $methods ) : $serialize;
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $methods,
				'callback'            => $serialize ? Controller::fresh_mutation( $capability, $callback ) : $callback,
				'permission_callback' => $permission ?? Controller::permission( $capability ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Whether a route method list can change server state.
	 *
	 * @param string|string[] $methods WordPress method declaration.
	 */
	private static function is_mutation_method( string|array $methods ): bool {
		$values = is_array( $methods ) ? $methods : preg_split( '/[\s,|]+/', $methods, -1, PREG_SPLIT_NO_EMPTY );
		$values = is_array( $values ) ? $values : array();
		$values = array_map( static fn( mixed $method ): string => strtoupper( trim( (string) $method ) ), $values );
		return array() !== array_intersect( array( 'POST', 'PUT', 'PATCH', 'DELETE' ), $values );
	}

	/**
	 * Return a query parameter without replacing valid falsy values.
	 *
	 * @param \WP_REST_Request $request  REST request.
	 * @param string           $name     Parameter name.
	 * @param mixed            $fallback Default used only when the parameter is absent.
	 */
	private static function param_or_default( \WP_REST_Request $request, string $name, mixed $fallback ): mixed {
		$value = $request->get_param( $name );
		return null === $value ? $fallback : $value;
	}

	/**
	 * Return accepted participant input fields.
	 *
	 * @param bool $updating Whether update-only repair intent is accepted.
	 * @return string[] Field names.
	 */
	private static function participant_fields( bool $updating = false ): array {
		$fields = array( 'groupId', 'firstName', 'lastName', 'gender', 'rating', 'isApprovedPrayer', 'isApprovedChairman', 'isApprovedSundayChairman', 'isApprovedTreasures', 'isApprovedGems', 'isApprovedReader', 'isApprovedWatchtowerReader', 'isApprovedBibleReading', 'isApprovedConversation', 'isApprovedFollowUp', 'isApprovedWhatWouldYouSay', 'isApprovedCounselor', 'isApprovedTalk', 'isApprovedExplainingBeliefs', 'isApprovedMakingDisciples', 'isApprovedLocalNeeds', 'isApprovedCBS', 'notes', 'active', 'isBaptized', 'isExcludedFromMeetingParts', 'recommendationPercentage', 'isElder', 'isMinisterialServant', 'isApprovedPublicSpeaker', 'isApprovedHallAttendant', 'isApprovedParkingAttendant', 'isApprovedSoundControl', 'isApprovedPlatform', 'isApprovedRovingMic', 'isApprovedPublicWitnessing', 'joinDate', 'leaveDate', 'awayPeriods', 'pioneerStatus', 'isContinuousAuxiliary', 'isCleaningCoordinator', 'isTerritoryServant', 'dateOfBirth', 'baptismDate', 'hope', 'isDeaf', 'isBlind', 'isIncarcerated' );
		if ( $updating ) {
			$fields[] = 'repairAvailability';
			$fields[] = 'resetUnreadablePrivatePayload';
			$fields[] = 'expectedAwayPeriodsVersion';
		}
		return $fields;
	}

	/**
	 * Return accepted meeting-part input fields.
	 *
	 * @return string[] Field names.
	 */
	private static function part_fields(): array {
		return array( 'meetingWeekId', 'section', 'partNumber', 'title', 'duration', 'partType', 'requiresAssistant', 'minRating', 'songNumber', 'delegated', 'startTimeOverride', 'isPlaceholder', 'studyPoint' );
	}

	/**
	 * Return accepted public-talk input fields.
	 *
	 * @param bool $updating Whether the update-only version precondition is accepted.
	 * @return string[] Field names.
	 */
	private static function talk_fields( bool $updating = false ): array {
		$fields = array( 'date', 'talkNumber', 'title', 'speakerName', 'speakerCongregation', 'isLocal', 'speakerParticipantId', 'chairmanParticipantId', 'watchtowerReaderParticipantId', 'kind', 'openingPrayerParticipantId', 'closingPrayerParticipantId', 'songNumber', 'hasMedia', 'mediaNotes', 'hospitality', 'hospitalityGroupIds', 'status', 'notes', 'speakerEmail', 'outlineId', 'customOutline', 'visitingSpeakerId', 'hospitalityHostId', 'conductorParticipantId' );
		if ( $updating ) {
			$fields[] = 'expectedVersion';
		}
		return $fields;
	}

	/**
	 * Return accepted territory input fields.
	 *
	 * @return string[] Field names.
	 */
	private static function territory_fields(): array {
		return array( 'groupId', 'allocationType', 'allocationGroupId', 'allocationPurpose', 'allocationAssignedDate', 'allocationEstimatedCompletionDate', 'expectedAllocationRevision', 'number', 'locality', 'territoryType', 'coordinates', 'highlightedRoads', 'status', 'isException', 'boundariesDrawn', 'exceptionReason', 'notes' );
	}

	/**
	 * Read a required JSON boolean without accepting truthy text.
	 *
	 * @param array<string,mixed> $body  Request body.
	 * @param string              $field Required field name.
	 * @throws \CLM\OverseerSuite\Domain\Domain_Error When the value is absent or not boolean.
	 */
	private static function required_boolean( array $body, string $field ): bool {
		return Input::boolean( $body[ $field ] ?? null, $field );
	}
}
