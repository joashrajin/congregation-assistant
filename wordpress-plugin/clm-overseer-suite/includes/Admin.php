<?php
/**
 * WordPress administration shell for the overseer console.
 *
 * No participant or emergency data is rendered into the page source. The
 * browser retrieves only the current module's authorized projection through
 * nonce-protected REST requests after the page has loaded.
 *
 * @package CLM_Overseer_Suite
 */

namespace CLM\OverseerSuite;

defined( 'ABSPATH' ) || exit;

/** Registers and renders the capability-gated WordPress administration shell. */
final class Admin {
	/** Authenticated AJAX action used to deliver private-console assets. */
	private const ASSET_ACTION = 'clm_overseer_admin_asset';

	/**
	 * Territory map starting view when the congregation has not chosen one:
	 * the whole world at the editor's widest zoom, centred on no congregation.
	 *
	 * @var array{lat:float,lng:float,zoom:int}
	 */
	private const TERRITORY_WORLD_VIEW = array(
		'lat'  => 0.0,
		'lng'  => 0.0,
		'zoom' => 2,
	);

	/**
	 * Module navigation and required capabilities.
	 *
	 * The WordPress capability is the coarse menu gate. Modules with an OR-based
	 * policy may also declare their authoritative runtime permission callback.
	 *
	 * @var array<string,array{title:string,capability:string,permission?:array{class-string,string}}>
	 */
	private const MODULES = array(
		'dashboard'              => array(
			'title'      => 'Overview',
			'capability' => 'clm_access_console',
		),
		'announcements'          => array(
			'title'      => 'Notice Board',
			'capability' => 'clm_access_console',
			'permission' => array( Domain\Announcements::class, 'screen_permission' ),
		),
		'groups'                 => array(
			'title'      => 'Groups',
			'capability' => 'clm_view_group_members',
		),
		'participants'           => array(
			'title'      => 'Participants',
			'capability' => 'clm_view_group_members',
		),
		'families'               => array(
			'title'      => 'Families',
			'capability' => 'clm_manage_emergency',
		),
		'field-service'          => array(
			'title'      => 'Field Service',
			'capability' => 'clm_manage_field_service',
		),
		'field-service-meetings' => array(
			'title'      => 'Field Service Meetings',
			'capability' => 'clm_manage_field_service',
		),
		'shepherding'            => array(
			'title'      => 'Shepherding',
			'capability' => 'clm_manage_shepherding',
			'permission' => array( Domain\Shepherding_Calls::class, 'screen_permission' ),
		),
		'schedule'               => array(
			'title'      => 'Meeting Schedule',
			'capability' => 'clm_manage_meeting_program',
		),
		'support'                => array(
			'title'      => 'Support Roster',
			'capability' => 'clm_manage_support_roster',
		),
		'service-schedule'       => array(
			'title'      => 'Service Schedule',
			'capability' => 'clm_manage_service_schedule',
		),
		'public-witnessing'      => array(
			'title'      => 'Public Witnessing',
			'capability' => 'clm_manage_service_schedule',
		),
		'mobile'                 => array(
			'title'      => 'Mobile App',
			'capability' => 'clm_access_console',
			'permission' => array( Mobile::class, 'admin_permission' ),
		),
		'talks'                  => array(
			'title'      => 'Public Talks',
			'capability' => 'clm_manage_public_talks',
			'permission' => array( Domain\Special_Assignments::class, 'talks_module_permission' ),
		),
		'hall-duties'            => array(
			'title'      => 'Hall Cleaning',
			'capability' => 'clm_access_console',
			'permission' => array( Domain\Hall_Duties::class, 'screen_permission' ),
		),
		'maintenance'            => array(
			'title'      => 'Maintenance',
			'capability' => 'clm_access_console',
			'permission' => array( Domain\Maintenance::class, 'screen_permission' ),
		),
		'emergency'              => array(
			'title'      => 'Emergency',
			'capability' => 'clm_view_emergency',
		),
		'territory-dashboard'    => array(
			'title'      => 'Territory Dashboard',
			'capability' => 'clm_manage_territories',
			'permission' => array( Domain\Special_Assignments::class, 'territory_module_permission' ),
		),
		'territory-progress'     => array(
			'title'      => 'Territory Progress',
			'capability' => 'clm_manage_territories',
			'permission' => array( Domain\Special_Assignments::class, 'territory_module_permission' ),
		),
		'territory-record'       => array(
			'title'      => 'Territory Record (S-13)',
			'capability' => 'clm_manage_territories',
			'permission' => array( Domain\Territory_Assignment_Record::class, 'screen_permission' ),
		),
		'territories'            => array(
			'title'      => 'Territory Admin',
			'capability' => 'clm_access_console',
			'permission' => array( Domain\Territories::class, 'assigned_cards_permission' ),
		),
		'records'                => array(
			'title'      => 'Congregation Records',
			'capability' => 'clm_manage_group_members',
			'permission' => array( Domain\Publisher_Records::class, 'records_permission' ),
		),
		'analysis'               => array(
			'title'      => 'Analysis',
			'capability' => 'clm_view_group_members',
		),
		'statistics'             => array(
			'title'      => 'Statistics',
			'capability' => 'clm_manage_field_service',
			'permission' => array( Domain\Congregation_Statistics::class, 'screen_permission' ),
		),
		'privacy-notice'         => array(
			'title'      => 'Privacy Notice',
			'capability' => Domain\Privacy_Notice::CAPABILITY,
		),
		'settings'               => array(
			'title'      => 'Settings & Privacy',
			'capability' => 'clm_manage_security',
		),
		'audit'                  => array(
			'title'      => 'Audit Log',
			'capability' => 'clm_view_audit',
		),
		'hall-bridge'            => array(
			'title'      => 'Hall Bridge',
			'capability' => Capabilities::MANAGE_SECURITY,
		),
	);

	/**
	 * Domain hubs grouping the operational and access screens into 8 sidebar entries.
	 *
	 * Every tab inside a hub continues to enforce the exact capability and runtime
	 * permission policy defined in MODULES (or MANAGE_ACCESS for the access tab).
	 *
	 * @var array<string,array{page:string,tabs:list<string>}>
	 */
	private const HUBS = array(
		'dashboard'     => array(
			'page' => 'clm-overseer',
			'tabs' => array( 'dashboard', 'announcements' ),
		),
		'people'        => array(
			'page' => 'clm-overseer-people',
			'tabs' => array( 'groups', 'participants', 'families' ),
		),
		'field-service' => array(
			'page' => 'clm-overseer-field-service',
			'tabs' => array( 'field-service', 'field-service-meetings', 'service-schedule', 'public-witnessing' ),
		),
		'meetings'      => array(
			'page' => 'clm-overseer-meetings',
			'tabs' => array( 'schedule', 'talks', 'support', 'hall-duties', 'maintenance' ),
		),
		'territories'   => array(
			'page' => 'clm-overseer-territories',
			'tabs' => array( 'territory-dashboard', 'territory-progress', 'territory-record', 'territories' ),
		),
		'care'          => array(
			'page' => 'clm-overseer-care',
			'tabs' => array( 'shepherding', 'emergency' ),
		),
		'reports'       => array(
			'page' => 'clm-overseer-reports',
			'tabs' => array( 'records', 'analysis', 'statistics' ),
		),
		'privacy'       => array(
			'page' => 'clm-overseer-privacy',
			'tabs' => array( 'privacy-notice', 'settings', 'audit', 'access', 'mobile', 'hall-bridge' ),
		),
	);

	/** Register WordPress hooks. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menus' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		// On admin_menu, not admin_init: WordPress refuses a ?page= that is no longer
		// registered (wp-admin/includes/menu.php) before admin_init ever fires.
		add_action( 'admin_menu', array( self::class, 'redirect_legacy_pages' ) );
		add_action( 'admin_init', array( self::class, 'add_privacy_policy_content' ) );
		add_action( 'wp_ajax_' . self::ASSET_ACTION, array( self::class, 'serve_asset' ) );
		add_action( 'admin_post_clm_hall_bridge_create_pairing', array( self::class, 'handle_hall_bridge_create_pairing' ) );
		add_action( 'admin_post_clm_hall_bridge_link_peer', array( self::class, 'handle_hall_bridge_link_peer' ) );
		add_action( 'admin_post_clm_hall_bridge_disconnect_peer', array( self::class, 'handle_hall_bridge_disconnect_peer' ) );
	}

	/**
	 * Redirect bookmarked legacy ?page=clm-overseer-<slug> URLs to their domain hub and tab.
	 *
	 * Runs on admin_menu, which fires before WordPress checks that the requested page is
	 * registered: the old slugs are not, so a later hook would never be reached.
	 */
	public static function redirect_legacy_pages(): void {
		if ( ! current_user_can( Capabilities::MANAGE_ACCESS ) && ! current_user_can( Capabilities::ACCESS_CONSOLE ) ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation-only value.
		$url  = self::legacy_redirect_url( $page, wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- re-encoded into a same-site redirect only.
		if ( null === $url ) {
			return;
		}
		wp_safe_redirect( $url, 302 );
		exit;
	}

	/**
	 * Resolve a legacy plugin admin page slug to its domain hub redirect URL.
	 *
	 * Returns null when the page is already a hub page, is not a plugin page,
	 * or is the access-recovery setup screen for an unscoped site administrator.
	 *
	 * @param string                  $page  Sanitized ?page= query value.
	 * @param array<int|string,mixed> $query The bookmark's query; everything but page and tab is kept.
	 *                                       The browser itself keeps any #fragment.
	 * @return string|null Redirect destination URL or null when no redirect applies.
	 */
	public static function legacy_redirect_url( string $page, array $query = array() ): ?string {
		if ( '' === $page || ! str_starts_with( $page, 'clm-overseer-' ) ) {
			return null;
		}
		if ( self::is_access_recovery_mode() && 'clm-overseer-access' === $page ) {
			return null;
		}
		foreach ( self::HUBS as $hub_config ) {
			if ( $hub_config['page'] === $page ) {
				return null;
			}
		}
		$legacy_slug = substr( $page, strlen( 'clm-overseer-' ) );
		foreach ( self::HUBS as $hub_config ) {
			if ( in_array( $legacy_slug, $hub_config['tabs'], true ) ) {
				$url = add_query_arg(
					array(
						'page' => $hub_config['page'],
						'tab'  => $legacy_slug,
					),
					admin_url( 'admin.php' )
				);
				unset( $query['page'], $query['tab'] );
				return array() === $query ? $url : $url . '&' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
			}
		}
		return null;
	}

	/** Register only domain hubs the current user has been explicitly granted. */
	public static function register_menus(): void {
		$can_manage_access = current_user_can( Capabilities::MANAGE_ACCESS );
		$can_open_console  = current_user_can( Capabilities::ACCESS_CONSOLE );
		if ( ! $can_manage_access && ! $can_open_console ) {
			return;
		}

		$has_scope     = array() !== Access::current_user_groups();
		$recovery_mode = $can_manage_access && ! $has_scope;
		$menu_cap      = $recovery_mode
			? Capabilities::MANAGE_ACCESS
			: ( $has_scope ? Capabilities::ACCESS_CONSOLE : 'do_not_allow' );

		add_menu_page(
			__( 'Congregation Assistant', 'clm-overseer-suite' ),
			__( 'Congregation Assistant', 'clm-overseer-suite' ),
			$menu_cap,
			'clm-overseer',
			array( self::class, 'render_app' ),
			'dashicons-shield-alt',
			26
		);

		foreach ( self::HUBS as $hub_key => $hub_config ) {
			$page_slug = $hub_config['page'];
			if ( $recovery_mode ) {
				if ( 'dashboard' === $hub_key ) {
					continue;
				}
				if ( ! self::recovery_hub_has_capability( $hub_config['tabs'] ) ) {
					continue;
				}
				$hub_title = self::hub_title( $hub_key );
				add_submenu_page(
					'clm-overseer',
					esc_html( $hub_title ),
					esc_html( $hub_title ),
					Capabilities::MANAGE_ACCESS,
					$page_slug,
					array( self::class, 'render_app' )
				);
				// Keep bookmarked hub URLs recoverable while hiding every
				// operational screen until the manager assigns an active scope.
				remove_submenu_page( 'clm-overseer', $page_slug );
				continue;
			}

			if ( ! $has_scope ) {
				continue;
			}
			$allowed_tabs = self::hub_allowed_tabs( $hub_key );
			if ( array() === $allowed_tabs ) {
				continue;
			}
			$hub_title       = self::hub_title( $hub_key );
			$menu_capability = self::hub_menu_capability( $allowed_tabs );
			add_submenu_page(
				'clm-overseer',
				esc_html( $hub_title ),
				esc_html( $hub_title ),
				$menu_capability,
				$page_slug,
				array( self::class, 'render_app' )
			);
		}

		if ( $recovery_mode ) {
			add_submenu_page(
				'clm-overseer',
				__( 'Roles & Access', 'clm-overseer-suite' ),
				__( 'Set Up Access', 'clm-overseer-suite' ),
				Capabilities::MANAGE_ACCESS,
				'clm-overseer-access',
				array( self::class, 'render_access_app' )
			);

			// A site administrator without operational scope may provision the first
			// overseer from WordPress Users without seeing operational records.
			add_users_page(
				__( 'Congregation Assistant Access', 'clm-overseer-suite' ),
				__( 'Congregation Assistant Access', 'clm-overseer-suite' ),
				Capabilities::MANAGE_ACCESS,
				'clm-overseer-access',
				array( self::class, 'render_access_app' )
			);
		}
	}

	/** Output the inert app mount point. */
	public static function render_app(): void {
		if ( self::is_access_recovery_mode() ) {
			self::render_mount( 'access', __( 'Set Up Congregation Assistant', 'clm-overseer-suite' ) );
			return;
		}
		$hub          = self::current_hub();
		$allowed_tabs = self::hub_allowed_tabs( $hub );
		if ( array() === $allowed_tabs ) {
			wp_die(
				esc_html__( 'You do not have permission to open this Congregation Assistant module.', 'clm-overseer-suite' ),
				esc_html__( 'Access denied', 'clm-overseer-suite' ),
				array( 'response' => 403 )
			);
		}
		$requested_tab = self::requested_tab();
		$hub_tabs      = self::HUBS[ $hub ]['tabs'];
		if ( '' !== $requested_tab && in_array( $requested_tab, $hub_tabs, true ) ) {
			if ( ! in_array( $requested_tab, $allowed_tabs, true ) ) {
				wp_die(
					esc_html__( 'You do not have permission to open this Congregation Assistant module.', 'clm-overseer-suite' ),
					esc_html__( 'Access denied', 'clm-overseer-suite' ),
					array( 'response' => 403 )
				);
			}
			$active_tab = $requested_tab;
		} else {
			$active_tab = self::default_tab( $hub, $allowed_tabs );
		}
		if ( 'hall-bridge' === $active_tab ) {
			self::render_hall_bridge_screen();
			return;
		}
		self::render_mount( $active_tab, self::hub_title( $hub ) );
	}

	/**
	 * The tab a hub URL without an allowed ?tab= opens. A hub that reuses an old page
	 * slug (Field Service, Territory Admin) keeps opening that screen for its bookmarks.
	 *
	 * @param string   $hub          Hub key.
	 * @param string[] $allowed_tabs Non-empty list of permitted tab slugs.
	 */
	private static function default_tab( string $hub, array $allowed_tabs ): string {
		$own = substr( self::HUBS[ $hub ]['page'], strlen( 'clm-overseer-' ) );
		return in_array( $own, $allowed_tabs, true ) ? $own : $allowed_tabs[0];
	}

	/** Output the access-management mount point without granting data access. */
	public static function render_access_app(): void {
		if ( ! current_user_can( 'clm_manage_access' ) ) {
			wp_die( esc_html__( 'You cannot manage Congregation Assistant access.', 'clm-overseer-suite' ), '', array( 'response' => 403 ) );
		}
		self::render_mount( 'access', __( 'Roles & Access', 'clm-overseer-suite' ) );
	}

	/**
	 * Return an extractable translated domain hub title.
	 *
	 * @param string $hub Hub key.
	 * @return string Localized title.
	 */
	private static function hub_title( string $hub ): string {
		return match ( $hub ) {
			'people'        => __( 'People & Groups', 'clm-overseer-suite' ),
			'field-service' => __( 'Field Service', 'clm-overseer-suite' ),
			'meetings'      => __( 'Meetings & Duties', 'clm-overseer-suite' ),
			'territories'   => __( 'Territories', 'clm-overseer-suite' ),
			'care'          => __( 'Care & Emergency', 'clm-overseer-suite' ),
			'reports'       => __( 'Reports & Analysis', 'clm-overseer-suite' ),
			'privacy'       => __( 'Privacy & Access', 'clm-overseer-suite' ),
			default         => __( 'Overview', 'clm-overseer-suite' ),
		};
	}

	/**
	 * Return an extractable translated in-page tab label for a module inside its hub.
	 *
	 * @param string $tab Module or access tab slug.
	 * @return string Localized tab label.
	 */
	private static function tab_title( string $tab ): string {
		return match ( $tab ) {
			'field-service'          => __( 'Monthly Reports', 'clm-overseer-suite' ),
			'field-service-meetings' => __( 'Meetings', 'clm-overseer-suite' ),
			'service-schedule'       => __( 'Service Schedule', 'clm-overseer-suite' ),
			'public-witnessing'      => __( 'Public Witnessing', 'clm-overseer-suite' ),
			'territory-dashboard'    => __( 'Dashboard', 'clm-overseer-suite' ),
			'territory-progress'     => __( 'Progress', 'clm-overseer-suite' ),
			'territory-record'       => __( 'Record (S-13)', 'clm-overseer-suite' ),
			'territories'            => current_user_can( Capabilities::MANAGE_TERRITORIES ) || Domain\Special_Assignments::current_user_has_valid_assignment( Domain\Special_Assignments::TERRITORY_SERVANT )
				? __( 'Admin', 'clm-overseer-suite' )
				: __( 'Assigned Territories', 'clm-overseer-suite' ),
			'access'                 => __( 'Roles & Access', 'clm-overseer-suite' ),
			default                  => self::module_title( $tab ),
		};
	}

	/**
	 * Return an extractable translated module title.
	 *
	 * @param string $module Module slug.
	 * @return string Localized title.
	 */
	private static function module_title( string $module ): string {
		return match ( $module ) {
			'groups' => __( 'Groups', 'clm-overseer-suite' ),
			'participants' => __( 'Participants', 'clm-overseer-suite' ),
			'families' => __( 'Families', 'clm-overseer-suite' ),
			'field-service' => __( 'Field Service', 'clm-overseer-suite' ),
			'field-service-meetings' => __( 'Field Service Meetings', 'clm-overseer-suite' ),
			'shepherding' => __( 'Shepherding', 'clm-overseer-suite' ),
			'schedule' => __( 'Meeting Schedule', 'clm-overseer-suite' ),
			'support' => __( 'Support Roster', 'clm-overseer-suite' ),
			'service-schedule' => __( 'Service Schedule', 'clm-overseer-suite' ),
			'public-witnessing' => __( 'Public Witnessing', 'clm-overseer-suite' ),
			'mobile' => __( 'Mobile App', 'clm-overseer-suite' ),
			'talks' => __( 'Public Talks', 'clm-overseer-suite' ),
			'hall-duties' => __( 'Hall Cleaning', 'clm-overseer-suite' ),
			'maintenance' => __( 'Maintenance', 'clm-overseer-suite' ),
			'emergency' => __( 'Emergency', 'clm-overseer-suite' ),
			'territory-dashboard' => __( 'Territory Dashboard', 'clm-overseer-suite' ),
			'territory-progress' => __( 'Territory Progress', 'clm-overseer-suite' ),
			'territory-record' => __( 'Territory Record (S-13)', 'clm-overseer-suite' ),
			'territories' => current_user_can( Capabilities::MANAGE_TERRITORIES ) || Domain\Special_Assignments::current_user_has_valid_assignment( Domain\Special_Assignments::TERRITORY_SERVANT )
				? __( 'Territory Admin', 'clm-overseer-suite' )
				: __( 'Assigned Territories', 'clm-overseer-suite' ),
			'records' => __( 'Congregation Records', 'clm-overseer-suite' ),
			'analysis' => __( 'Analysis', 'clm-overseer-suite' ),
			'statistics' => __( 'Statistics', 'clm-overseer-suite' ),
			'privacy-notice' => __( 'Privacy Notice', 'clm-overseer-suite' ),
			'settings' => __( 'Settings & Privacy', 'clm-overseer-suite' ),
			'audit' => __( 'Audit Log', 'clm-overseer-suite' ),
			'hall-bridge' => __( 'Hall Bridge', 'clm-overseer-suite' ),
			'announcements' => __( 'Notice Board', 'clm-overseer-suite' ),
			default => __( 'Overview', 'clm-overseer-suite' ),
		};
	}

	/**
	 * Evaluate a module's authoritative runtime permission policy.
	 *
	 * @param array{title:string,capability:string,permission?:array{class-string,string}} $module Module configuration.
	 */
	private static function module_permission( array $module ): bool|\WP_Error {
		$permission = $module['permission'] ?? null;
		return is_callable( $permission ) ? $permission() : Access::permission( $module['capability'] );
	}

	/**
	 * Enqueue self-hosted assets and a non-sensitive client bootstrap.
	 *
	 * @param string $hook_suffix Current admin hook.
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( ! self::is_plugin_screen( $hook_suffix ) ) {
			return;
		}
		if ( 'hall-bridge' === self::current_module() ) {
			return;
		}

		$version   = defined( 'CLM_OVERSEER_SUITE_VERSION' ) ? CLM_OVERSEER_SUITE_VERSION : '0.1.355';
		$asset_url = add_query_arg(
			array(
				'action' => self::ASSET_ACTION,
				// In every address, so a browser never mixes the files of two releases.
				'ver'    => $version,
			),
			admin_url( 'admin-ajax.php' )
		);

		wp_enqueue_style( 'clm-overseer-admin', add_query_arg( 'asset', 'admin.css', $asset_url ), array(), $version );
		wp_enqueue_script( 'clm-overseer-admin', add_query_arg( 'asset', 'admin-app.js', $asset_url ), array(), $version, true );

		$privacy_url = '';
		try {
			$privacy_url = Public_Forms::require_privacy_policy_url();
		} catch ( \Throwable ) {
			// Never place an unsafe or non-canonical policy URL in the client bootstrap.
			$privacy_url = '';
		}
		$participant_web_app_url = '';
		try {
			$participant_web_app_url = Participant_Web_App::app_url();
		} catch ( \Throwable ) {
			// The participant web app is deliberately unavailable without a canonical HTTPS origin.
			$participant_web_app_url = '';
		}
		$mobile_territory_access = null;
		try {
			$mobile_territory_access = Mobile::territory_pairing_access_mode();
		} catch ( \Throwable ) {
			// Pairing stays unavailable rather than guessing an operational role.
			$mobile_territory_access = null;
		}
		$can_manage_connect_links = false;
		try {
			$connect_link_user        = wp_get_current_user();
			$can_manage_connect_links = $connect_link_user instanceof \WP_User
				&& null !== Capabilities::exact_connect_link_role( $connect_link_user );
		} catch ( \Throwable ) {
			// WordPress still refuses every connect-link request from other roles.
			$can_manage_connect_links = false;
		}
		// Everyone who can make one-time codes sees the waiting ones they may revoke.
		$can_list_pairing_codes = false;
		try {
			$can_list_pairing_codes = true === Mobile::admin_permission();
		} catch ( \Throwable ) {
			// WordPress still checks every list and revoke request itself.
			$can_list_pairing_codes = false;
		}
		$special_assignments = array();
		try {
			foreach ( Domain\Special_Assignments::assignments() as $assignment ) {
				if ( Domain\Special_Assignments::current_user_has_valid_assignment( $assignment ) ) {
					$special_assignments[] = $assignment;
				}
			}
		} catch ( \Throwable ) {
			// The pairing-scope preview stays capability-based rather than
			// guessing servant duties.
			$special_assignments = array();
		}
		$can_see_publisher_notices = false;
		try {
			// The same rule as the notices list itself, so the Overview panel shows exactly when the list would.
			$can_see_publisher_notices = Domain\Assignment_Notices::current_user_manages_any();
		} catch ( \Throwable ) {
			$can_see_publisher_notices = false;
		}
		$can_decide_auxiliary_pioneer = false;
		try {
			// The same rule as the applications routes: exactly a Coordinator, Secretary or Service Overseer.
			$can_decide_auxiliary_pioneer = Domain\Auxiliary_Pioneer::can_decide_current_user();
		} catch ( \Throwable ) {
			$can_decide_auxiliary_pioneer = false;
		}

		$user                             = wp_get_current_user();
		$can_approve_notices              = Domain\Announcements::can_send( $user );
		$allow_insecure_local_development = Security_Hardening::insecure_local_development_allowed();
		$profile_readable                 = true;
		$can_export_group_roster          = false;
		$can_manage_group_builder         = false;
		$can_manage_congregation_records  = false;
		try {
			$profile = Domain\Congregation_Profile::values();
		} catch ( \Throwable ) {
			$profile          = Domain\Congregation_Profile::defaults();
			$profile_readable = false;
		}
		try {
			$can_export_group_roster = Domain\Security::can_all_active_groups( Capabilities::EXPORT_GROUP_DATA );
		} catch ( \Throwable ) {
			// Do not expose a congregation-wide download action when complete scope cannot be proven.
			$can_export_group_roster = false;
		}
		try {
			$can_manage_group_builder = Domain\Security::can_all_active_groups( Capabilities::MANAGE_GROUP_MEMBERS );
		} catch ( \Throwable ) {
			// Do not expose congregation-wide membership planning when complete scope cannot be proven.
			$can_manage_group_builder = false;
		}
		try {
			$can_manage_congregation_records = Domain\Security::can_all_active_groups( Capabilities::MANAGE_GROUP_MEMBERS )
				&& Domain\Security::can_all_active_groups( Capabilities::MANAGE_FIELD_SERVICE );
		} catch ( \Throwable ) {
			// Do not offer congregation-wide records or downloads when complete scope cannot be proven.
			$can_manage_congregation_records = false;
		}
		$can_choose_territory_servants = false;
		try {
			$can_choose_territory_servants = Domain\Territory_Servants::current_user_can_choose();
		} catch ( \Throwable ) {
			// The server refuses the change anyway; keep the box locked.
			$can_choose_territory_servants = false;
		}
		$can_manage_group_visits = false;
		try {
			$can_manage_group_visits = Domain\Group_Visits::can_manage_current_user();
		} catch ( \Throwable ) {
			// The server refuses every group-visit request anyway; keep the view hidden.
			$can_manage_group_visits = false;
		}
		$ui_preferences = null;
		if ( current_user_can( Capabilities::ACCESS_CONSOLE ) ) {
			try {
				$ui_preferences = Domain\Settings::ui_preferences();
			} catch ( \Throwable ) {
				// Omit uiPreferences when display settings cannot be read safely so the
				// client falls back to GET /clm/v1/ui-preferences and fails closed.
				$ui_preferences = null;
			}
		}
		$current_hub   = self::current_hub();
		$recovery_mode = self::is_access_recovery_mode();
		$active_module = self::effective_module( self::current_module() );
		$hub_tabs      = $recovery_mode ? array() : self::hub_tab_descriptors( $current_hub );
		$navigation    = $recovery_mode ? array() : self::allowed_navigation_map();
		$data          = array(
			'restRoot'                      => esc_url_raw( rest_url( 'clm/v1/' ) ),
			'nonce'                         => wp_create_nonce( 'wp_rest' ),
			'siteDate'                      => current_datetime()->format( 'Y-m-d' ),
			'module'                        => $active_module,
			'hub'                           => $recovery_mode ? 'access' : $current_hub,
			'hubTitle'                      => $recovery_mode ? __( 'Set Up Congregation Assistant', 'clm-overseer-suite' ) : self::hub_title( $current_hub ),
			'hubTabs'                       => $hub_tabs,
			'navigation'                    => $navigation,
			'locale'                        => determine_locale(),
			'allowInsecureLocalDevelopment' => $allow_insecure_local_development,
			'user'                          => array(
				'id'          => (int) $user->ID,
				'displayName' => $user->display_name,
			),
			'caps'                          => self::current_capabilities(),
			'canExportGroupRoster'          => $can_export_group_roster,
			'canManageGroupBuilder'         => $can_manage_group_builder,
			'canManageCongregationRecords'  => $can_manage_congregation_records,
			'mobileTerritoryAccess'         => $mobile_territory_access,
			'canManageConnectLinks'         => $can_manage_connect_links,
			'canListPairingCodes'           => $can_list_pairing_codes,
			'specialAssignments'            => $special_assignments,
			'canChooseTerritoryServants'    => $can_choose_territory_servants,
			'canManageGroupVisits'          => $can_manage_group_visits,
			'canSeePublisherNotices'        => $can_see_publisher_notices,
			'canDecideAuxiliaryPioneer'     => $can_decide_auxiliary_pioneer,
			'canApproveNotices'             => $can_approve_notices,
			'adminUrl'                      => esc_url_raw( admin_url() ),
			'privacyUrl'                    => esc_url_raw( $privacy_url ),
			'participantWebAppUrl'          => esc_url_raw( $participant_web_app_url ),
			'wordpressComHosted'            => Security_Hardening::wordpress_com_hosted(),
			'territoryMap'                  => self::territory_map_config(),
			'congregationProfile'           => $profile,
			'congregationProfileReadable'   => $profile_readable,
		);
		if ( null !== $ui_preferences ) {
			$data['uiPreferences'] = $ui_preferences;
		}
		$data['maintenanceAssets'] = array(
			'importerUrl'  => add_query_arg( 'asset', 'maintenance-pdf-import.mjs', $asset_url ),
			'pdfJsUrl'     => add_query_arg( 'asset', 'pdfjs/pdf.min.mjs', $asset_url ),
			'pdfWorkerUrl' => add_query_arg( 'asset', 'pdfjs/pdf.worker.min.mjs', $asset_url ),
		);

		wp_add_inline_script(
			'clm-overseer-admin',
			'window.CLM_OVERSEER = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';',
			'before'
		);
	}

	/**
	 * Return the public, non-sensitive map configuration used only by the
	 * authenticated territory-card editor.
	 *
	 * Operators can switch to another OSM-compatible tile provider without
	 * changing the JavaScript bundle. Road-provider details stay on the server;
	 * the browser receives only whether the same-origin relay is available.
	 *
	 * @return array<string,mixed> Validated browser map configuration.
	 */
	private static function territory_map_config(): array {
		$tile_default = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
		$tile_url     = defined( 'CLM_TERRITORY_TILE_URL' )
			? CLM_TERRITORY_TILE_URL
			: $tile_default;
		$tile_url     = is_string( $tile_url ) ? $tile_url : '';
		$tile_url     = apply_filters( 'clm_overseer_territory_tile_url', $tile_url );
		if ( ! is_string( $tile_url ) || ! self::valid_tile_template( $tile_url ) ) {
			$tile_url = '';
		}

		$configured = self::territory_configured_default_view();
		$latitude   = self::bounded_map_number( apply_filters( 'clm_overseer_territory_default_latitude', $configured['lat'] ), -85.0, 85.0, $configured['lat'] );
		$longitude  = self::bounded_map_number( apply_filters( 'clm_overseer_territory_default_longitude', $configured['lng'] ), -180.0, 180.0, $configured['lng'] );
		$zoom       = (int) self::bounded_map_number( apply_filters( 'clm_overseer_territory_default_zoom', $configured['zoom'] ), 2.0, 19.0, (float) $configured['zoom'] );

		return array(
			'tileUrl'             => $tile_url,
			'roadLookupEnabled'   => Domain\Territory_Road_Lookup::available(),
			'rendererRevision'    => Domain\Territory_Map_Cards::RENDERER_REVISION,
			'exportCardLimit'     => Territory_Card_Export::MAX_CARDS,
			'defaultView'         => array(
				'center' => array(
					'lat' => $latitude,
					'lng' => $longitude,
				),
				'zoom'   => $zoom,
			),
			// True when a code-level filter can replace the profile's starting
			// view, so the settings page can warn that its values may not be
			// used and leaves the view to the server after a save.
			'defaultViewFiltered' => self::territory_default_view_filtered(),
			'attributionText'     => '© OpenStreetMap contributors',
			'attributionUrl'      => 'https://www.openstreetmap.org/copyright',
			'printAttribution'    => 'Map data © OpenStreetMap contributors · ODbL · https://www.openstreetmap.org/copyright',
			'reportIssueUrl'      => 'https://www.openstreetmap.org/fixthemap',
		);
	}

	/**
	 * Return the starting view an administrator saved in the congregation
	 * profile, or a whole-world view when none is saved.
	 *
	 * The world view keeps a new congregation from opening over somebody
	 * else's area. An unreadable profile also falls back to it, because the map
	 * still works and the settings page reports the read failure on its own.
	 *
	 * @return array{lat:float,lng:float,zoom:int}
	 */
	private static function territory_configured_default_view(): array {
		try {
			$view = Domain\Congregation_Profile::values()['territoryMapDefaultView'] ?? null;
		} catch ( \Throwable ) {
			$view = null;
		}
		if ( ! is_array( $view ) ) {
			return self::TERRITORY_WORLD_VIEW;
		}
		return array(
			'lat'  => (float) $view['lat'],
			'lng'  => (float) $view['lng'],
			'zoom' => (int) $view['zoom'],
		);
	}

	/**
	 * Whether a code-level filter takes part in the territory map starting view.
	 *
	 * Without one, the saved (or world) view is used exactly. A registered
	 * filter counts even when it currently returns the saved value, because a
	 * filter that pins a constant would otherwise look unfiltered until the
	 * administrator saved a different view and it silently stopped applying.
	 */
	private static function territory_default_view_filtered(): bool {
		foreach ( array( 'latitude', 'longitude', 'zoom' ) as $part ) {
			if ( false !== has_filter( 'clm_overseer_territory_default_' . $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Validate an HTTPS slippy-tile template with one of each placeholder.
	 *
	 * @param string $url Candidate tile URL template.
	 */
	private static function valid_tile_template( string $url ): bool {
		if ( strlen( $url ) > 500 ) {
			return false;
		}
		foreach ( array( '{z}', '{x}', '{y}' ) as $placeholder ) {
			if ( 1 !== substr_count( $url, $placeholder ) ) {
				return false;
			}
		}
		$resolved = str_replace( array( '{z}', '{x}', '{y}' ), '1', $url );
		if ( 1 === preg_match( '/\{[^{}]*\}/', $resolved ) ) {
			return false;
		}
		return self::valid_https_service_url( $resolved );
	}

	/**
	 * Validate a browser service URL without credentials or fragments.
	 *
	 * @param string $url Candidate service URL.
	 */
	private static function valid_https_service_url( string $url ): bool {
		if ( strlen( $url ) > 500 ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		return is_array( $parts )
			&& 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& '' !== (string) ( $parts['host'] ?? '' )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ! isset( $parts['fragment'] );
	}

	/**
	 * Coerce one finite map number into a safe inclusive range.
	 *
	 * @param mixed $value    Candidate numeric value.
	 * @param float $minimum  Inclusive minimum.
	 * @param float $maximum  Inclusive maximum.
	 * @param float $fallback Value returned when the candidate is invalid.
	 */
	private static function bounded_map_number( mixed $value, float $minimum, float $maximum, float $fallback ): float {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		$number = (float) $value;
		return is_finite( $number ) && $number >= $minimum && $number <= $maximum ? $number : $fallback;
	}

	/**
	 * Deliver console assets through authenticated WordPress on hosts that block
	 * versioned static plugin URLs before they reach WordPress.
	 */
	public static function serve_asset(): never {
		self::dispatch_asset();
		exit;
	}

	/** Handle the authenticated console-asset response without terminating the process. */
	private static function dispatch_asset(): void {
		if ( ! current_user_can( Capabilities::MANAGE_ACCESS ) && ! current_user_can( Capabilities::ACCESS_CONSOLE ) ) {
			status_header( 403 );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only static asset lookup protected by wp_ajax_ authentication, capabilities, and an exact allowlist.
		$asset   = isset( $_GET['asset'] ) && is_string( $_GET['asset'] )
			? wp_unslash( $_GET['asset'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Recommended -- Used only as an exact allowlist key on a read-only asset endpoint.
			: '';
		$assets  = array(
			'admin-app.js' => array(
				'file' => dirname( __DIR__ ) . '/assets/admin-app.js',
				'type' => 'application/javascript; charset=UTF-8',
			),
			'admin.css'    => array(
				'file' => dirname( __DIR__ ) . '/assets/admin.css',
				'type' => 'text/css; charset=UTF-8',
			),
		);
		$assets += array(
			'maintenance-pdf-import.mjs' => array(
				'file' => dirname( __DIR__ ) . '/assets/maintenance-pdf-import.mjs',
				'type' => 'application/javascript; charset=UTF-8',
			),
			'pdfjs/pdf.min.mjs'          => array(
				'file' => dirname( __DIR__ ) . '/assets/pdfjs/pdf.min.mjs',
				'type' => 'application/javascript; charset=UTF-8',
			),
			'pdfjs/pdf.worker.min.mjs'   => array(
				'file' => dirname( __DIR__ ) . '/assets/pdfjs/pdf.worker.min.mjs',
				'type' => 'application/javascript; charset=UTF-8',
			),
		);
		if ( ! isset( $assets[ $asset ] ) || ! is_readable( $assets[ $asset ]['file'] ) ) {
			status_header( 404 );
			return;
		}

		$file = $assets[ $asset ]['file'];
		$hash = hash_file( 'sha256', $file );
		if ( false === $hash ) {
			status_header( 500 );
			return;
		}

		$etag = '"' . $hash . '"';
		header( 'ETag: ' . $etag, true );
		header( 'Cache-Control: private, max-age=3600, must-revalidate', true );
		header( 'Vary: Accept-Encoding', true );
		header( 'Cross-Origin-Resource-Policy: same-origin', true );
		send_nosniff_header();

		if ( self::if_none_match_matches( $etag ) ) {
			status_header( 304 );
			return;
		}

		status_header( 200 );
		header( 'Content-Type: ' . $assets[ $asset ]['type'], true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams one plugin-owned file selected by an exact allowlist.
		readfile( $file );
	}

	/**
	 * Return whether the incoming If-None-Match header matches a strong ETag.
	 *
	 * @param string $etag Quoted strong ETag for the current representation.
	 */
	private static function if_none_match_matches( string $etag ): bool {
		if ( ! isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) || ! is_string( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) {
			return false;
		}
		$header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) );
		if ( '' === $header ) {
			return false;
		}
		foreach ( explode( ',', $header ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( '*' === $candidate ) {
				return true;
			}
			if ( str_starts_with( $candidate, 'W/' ) ) {
				$candidate = substr( $candidate, 2 );
			}
			if ( hash_equals( $etag, $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/** Add transparent suggested policy wording to WordPress's policy guide. */
	public static function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( __( 'Congregation Assistant', 'clm-overseer-suite' ), self::privacy_policy_content() );
	}

	/**
	 * Build copy-ready policy text while keeping operator instructions out of copies.
	 *
	 * @return string Sanitized suggested privacy-policy HTML.
	 */
	private static function privacy_policy_content(): string {
		$wordpress_com_hosted = Security_Hardening::wordpress_com_hosted();

		$content  = '<p class="privacy-policy-tutorial"><strong>' . esc_html__( 'Before publishing:', 'clm-overseer-suite' ) . '</strong> ';
		$content .= esc_html__( 'Replace every bracketed item, confirm the actual purposes and lawful bases, approve concrete retention periods, name every enabled provider, and obtain local privacy advice where required. This suggestion does not update or publish the site Privacy Policy automatically.', 'clm-overseer-suite' ) . '</p>';

		$content .= '<h2>' . esc_html__( 'How we use personal information', 'clm-overseer-suite' ) . '</h2>';
		$content .= '<p>' . esc_html__( 'We use Congregation Assistant to administer congregation groups and participants, meeting, support, service-overseer, and field-service schedules, field-service reports, public talks, emergency preparedness, territories, access control, and security review. We use each record only for an approved congregation purpose and on the lawful basis documented by [name of responsible party].', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Depending on the workflow, information may include names and contact details; group and participation status; religious appointment, publisher-record details (date of birth, baptism date, hope, pioneer service, and whether a publisher is deaf, blind, or incarcerated or confined), assignment eligibility, ratings, schedules, attendance or assignment history; service-overseer assignment dates, selected service groups, and assigned elders or ministerial servants; field-service activity; visiting-speaker arrangements and optional media; territory assignments; emergency family, address, relationship, minor-child, third-party contact, optional coordinate and free-text details; WordPress account and permission data; and security/audit metadata. Information comes from authorized overseers, invited families or speakers, WordPress accounts, and reviewed legacy imports. Required and optional fields are identified at collection.', 'clm-overseer-suite' ) . '</p>';

		$content .= '<h2>' . esc_html__( 'Who can access the information', 'clm-overseer-suite' ) . '</h2>';
		$content .= '<p>' . esc_html__( 'Operational access is limited to one accountable Congregation Assistant role per authorized account. Coordinator has every Congregation Assistant capability but does not receive WordPress core Administrator powers; Service Overseer is limited to groups, field service, territories, and the service schedule; Secretary is limited to groups, participant records, field service, group-data export, emergency visibility, management, and export, and the meeting and service schedules; Group Overseer is limited to assigned-group rosters and field service, plus territory-card viewing with card requests and completion for eligible open cards. That assigned-card view exposes direct assignments for the Group Overseer’s WordPress account and group allocations within explicitly assigned groups. For cards in those groups held by another overseer or a circuit overseer, only the card number, locality, holder’s name, and assignment date are shown when requesting a card; private notes, assignment history, and territory-management actions remain unavailable. Congregation-wide roles must be explicitly assigned to every active group. The Coordinator may additionally assign a congregation-wide special duty, Public Talk Coordinator (Sunday public-talk information, only while linked to an active elder or ministerial servant and holding every active group). The Coordinator or Service Overseer may tick a publisher as Territory servant on the publisher record; with or without a WordPress account, that publisher’s phone and the iPhone/iPad web app can then see every territory card and who has it, give cards out to a group or the circuit overseer, mark them returned, answer card requests, and download the S-13 territory record, and a linked WordPress account with every active group manages territories in WordPress too. Each use is audited with the device or account. A duty ends when the tick, link, office, or scope lapses, or when the publisher becomes inactive or leaves; changing a duty disconnects the linked account’s paired phones. Sensitive actions require a current authenticated WordPress browser session, valid request nonce, exact permission, and applicable group scope, and are audited. If site-level MFA is configured, WordPress or its identity provider applies it while establishing the session rather than through a second plugin password prompt. Authorized hosting-provider personnel, the limited site/hosting administrators who can manage code or server secrets, and other software running in the same WordPress process remain inside the technical service boundary.', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If optional connected-device access is enabled, a specifically paired Android participant can receive the minimized schedule and that person’s assignment overview, and can send that person’s monthly field-service report; a specifically paired same-origin participant web app receives the same minimized schedule (read-only) and that person’s overview, and can send the same monthly report. A paired device can also send and read the reports of anyone a Secretary or Coordinator has allowed that participant to report for (for example a parent for a child), which shows that person’s name and their reports for those two months (comments only for reports sent from an app, never the comments a secretary recorded). A participant’s web app has no administrator controls, apart from the territory servant tools and a group overseer’s group reports described below. An administrator can instead pair the web app to a WordPress account; it then gets the same role-limited access as that account’s Android phone. That includes the list of the phones and web apps the account may manage (names, device names and when each was last used), which the web app never saves on the device. Either way, unless the person turns off “Keep a saved copy” in the web app’s Settings, the web app keeps an encrypted copy of the last Overview it loaded (the person’s own assignments, the next public talk, their group’s meetings for field service and group visits, and the text of the notices they see on the notice board, except notices for the elders, with the files of the pinned one), the last schedule it loaded too, and any territory maps the person chooses to save, in the browser’s IndexedDB storage for up to 30 days, so they open without a connection. Turning that setting off, disconnecting, or a revoked connection erases the copy and the maps. Report details, notices for the elders, the other files of notices, shepherding visits, the directory, attendance, and emergency information stay in memory and are not kept in browser storage. A paired WordPress-account device (an Android phone or an administrator web app) can additionally receive eligible candidates and make a capability-scoped last-minute midweek, service, or weekend assignment change. When the fixed territory-authority permission is granted, a Coordinator or Service Overseer can receive minimized allocation metadata for every active non-exception territory, while a Group Overseer receives only current service-group allocations inside that account’s verified active groups. A validated saved S-12 JPEG and its highlighted road names are downloaded only when one card is opened and remain in app memory, unless the person chooses to save maps for offline use, which keeps those maps encrypted on that device; the device receives no boundary coordinates, editor geometry, private notes, exception reason, assignment history, or do-not-call data. Role, group scope, and current allocation are rechecked for each request. A territory servant’s phone or web app, and the Coordinator’s and Service Overseer’s phones and web apps, are the exception: they receive every territory card’s current holder and the card requests, can give cards out, mark them returned, and approve or decline requests, and can download the S-13 territory record PDF, which is the assignment history for a service year with every holder’s name. Each of these actions is audited with the device, and the territory servant tick (or the account’s role) is checked again on every request. The overseer and assistant overseer named on a group also receive that group’s field-service reports (names, figures, and comments) and the month’s report PDF on their own participant phone or web app, and can enter a report, without comments, for a publisher who has none for last month or this month; comments a secretary recorded on their own report, or on the report of someone they may report for, are not sent to them; each read and entry is audited with the device, and their leadership of the group is checked again on every request. Viewing a participant overview, minimized schedule, or territory card does not grant a WordPress administration module or an edit capability excluded from the account’s fixed role. Support duties remain read-only, and visiting-speaker contact, congregation, notes, confirmation, invitation, and media details are omitted. Apart from that S-13 territory record and the shepherding-call notes described below, connected-device interfaces do not provide emergency records (other than a family’s own record, described below), private notes, exports, access-management, or security-setting records; depending on the account’s fixed role they may provide emergency family summaries, field-service reports, and the participant directory. Device binding, client type, fixed permissions, public key, credential/nonce hashes, expiry, revocation, app version, and last-seen time are retained for security. The installed iPhone, iPad, or desktop web app offers notifications with a card until they are on. The plugin stores an encrypted Web Push subscription for that device when the person turns notifications on, or straight after a new connection when the installed web app already has the device’s permission to show notifications, and sends RFC 8291 encrypted notices through the browser vendor’s push service (such as Apple Push Notification service, Google FCM, Mozilla autopush, or Windows WNS). Inside the encryption, which only that device can open, a notice can name the person’s own assignment or public witnessing shift (new, changed or cancelled) with its date, time and place, how many names wait in a schedule the person plans, or the title of a notice on the notice board; about anybody else it says only what kind of update it is. The push service cannot read any of it. The device’s own settings decide whether it shows while the device is locked; expired (`404`/`410`), disconnected, or revoked subscriptions are deleted immediately. The Android app (since 0.77.0) does the same as “Instant alerts”, on by default on phones that have Google Play services and allow the app’s notifications, with a switch in its Settings: the plugin stores the push address Google gives the phone, encrypted, and sends generic notices without any of these words through Google’s push service, which learns this website’s address and that something new arrived for that phone, never what it is or any name. Displayed information remains subject to the device’s lock, operating-system, browser, backup, notification, and local-retention safeguards, and browser-stored keys do not provide the same hardware-backed assurance as Android Keystore.', 'clm-overseer-suite' ) . '</p>';

		$content .= '<p>' . esc_html__( 'Meetings for field service record, for each group or for the whole congregation, the type (Midweek, Cart Witnessing or Afternoon Witnessing), whether it is weekly or monthly, the weekday or date, start time, place, an optional conductor (an elder or ministerial servant) or the brothers who take turns to conduct, and an optional Zoom link and location notes, which are stored encrypted. Accounts with field-service access manage the meetings of their own groups (a Group Overseer only his groups’ meetings; only accounts with every group manage the whole congregation’s) on the WordPress site and on their paired phone or web app; to choose a conductor they see the names, groups and appointments of all the congregation’s elders and ministerial servants. Those accounts can also make a PDF of the coming meetings of their own groups and the whole congregation (dates, times, groups, places and conductors’ names; no Zoom links or notes). Each publisher’s paired phone or web app receives their own group’s and the whole congregation’s coming meetings, and those they conduct in other groups, including the Zoom link and location notes, for their Overview. Shepherding calls record which publishers are visited (one or more, such as a family), the visit date (or that it is still to be decided) and status, the visiting elders and ministerial servants, and optional notes, which are stored encrypted. On the WordPress site only the Coordinator role manages shepherding calls and reads the notes. The Coordinator’s paired Android phone or administrator web app, and the paired phone or web app of every current active elder, receive the calls with their notes and, to choose whom to visit, each publisher’s Emergency family name; they can add and change calls, and only the Coordinator can delete one. An elder is never sent a call that visits him or anyone in his Emergency family, and a change from an elder’s phone is audited with the device. The Coordinator and those elders can also see the date of each publisher’s last completed visit and whether one is planned, without the notes, for as long as the calls are kept; what an elder receives leaves out himself and anyone in his Emergency family. The Coordinator and the elders can mark there that a publisher is not due for a visit for 12 months. We store that date and, where an account did it, which one, without a reason; it is deleted once the date is over or the mark is undone, and with the publisher record. Each visiting brother’s paired phone or web app receives his own coming visits (the date, or that it is still to be decided, the visited publishers’ names, and who else is going, never the notes) for his Overview, and the publisher who is visited is not shown the call.', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Public witnessing shifts record the places (name, address and optional notes, which are stored encrypted), the days, times and number of places, which publishers are approved for public witnessing, and who is booked on which shift. Accounts that manage the service schedule arrange the shifts on the WordPress site and see every booking. A publisher approved for public witnessing books and cancels places on their own paired phone or web app, and sees there the notes and the names of the others booked on each coming shift they could book, until that shift is over; never phone numbers, away dates or anything else about them. The approval is checked again on every request. A booking is deleted 12 months after the shift, and when the publisher record is deleted. The audit log separately records each booking and cancellation with the shift, its date and the publisher’s internal identifier, never the name; those entries stay for the audit log’s own configured period (one year unless changed, at most ten years), also after the booking or the publisher record is deleted.', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Meeting attendance is a number of people, in person and online, without names. The Secretary, the Coordinator and the elders record it, and approved hall attendants and sound operators can enter the counts of this week’s and last week’s meetings on their own paired phone or web app. We store which publisher entered each count, only so that they can correct their own count and not someone else’s. This is not shown to others, and it is removed when their publisher record is deleted; the counts are kept.', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'When the Coordinator or Secretary marks the monthly branch report (S-1) as sent, we store the totals that were sent, when, and which account marked it. For each publisher whose report was counted we also store the month, whether it was counted as a publisher, auxiliary pioneer or regular pioneer, the Bible studies and the hours, so that a late report is counted once and a later change can be shown. Accounts with access to the congregation’s records in every group see this in WordPress; the PDF of the branch report holds totals only and names no publisher. Nothing is sent to the branch by the plugin. Clearing a field-service report that was already counted does not remove these figures; they stay until the publisher record is deleted, or until that S-1 is opened again, which is possible only for the last one sent. A person’s entries are removed when their publisher record is deleted; the totals that were sent are kept.', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'A family’s primary contact, or a family member who is allowed to send the family’s field-service reports, can view and edit that family’s emergency record (contact details, addresses, emergency contact, and notes) on their own paired phone or iPhone/iPad participant web app. Other family members only see whether a record exists, and a publisher who is not in a family cannot create one from a device; the group overseer adds the family. A save from a device is labelled as entered by the publisher in the app, keeps any consent evidence from an earlier invitation form without creating new consent evidence, is refused if someone else changed the record in the meantime, and, like every read, is audited without the record’s content. Consent evidence is never sent to the device. When the congregation asks every family to look at its emergency information, these people get a notification in the app and can also confirm there that the record is still right; the record then keeps the time of that answer, and the responsible overseers see which families have answered.', 'clm-overseer-suite' ) . '</p>';

		$content .= '<p>' . esc_html__( 'If the Secretary or Coordinator switches on the privacy notice, each connected Android app and iPhone/iPad web app shows that notice once and asks the person to confirm that they have read it. For each person we record that they pressed the button, the date and time, which revision of the notice it was, a fingerprint (hash) of its text, and which of their devices it was. This is a record that the notice was read. It is not consent and is not relied on as agreement. The Secretary and Coordinator see who has and has not yet read the notice. A person’s records are removed when their publisher record is deleted.', 'clm-overseer-suite' ) . '</p>';

		$content .= '<p>' . esc_html__( 'A regular pioneer can keep a day-by-day log of their own hours in the Android app or the iPhone/iPad web app. For each day we store the hours, the credit hours with the kind of approved assignment they were for, and an optional short note; the note is stored encrypted. Only that pioneer’s own connected devices show the log. No overseer, administrator or WordPress screen shows it, and it does not change the monthly field-service report. Entries are deleted automatically once they are older than the previous service year (1 September to 31 August), and when the publisher record is deleted.', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'A special pioneer or a field missionary can keep the same log, without a goal, under the same rules. The monthly field-service report of a pioneer or field missionary can also hold their credit hours, which the people who see the report see beside the hours.', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'An auxiliary pioneer can keep the same log for the months they are approved. For each day we store the hours and an optional short note, which is stored encrypted, and for each month the goal they choose (30 or 15 hours); for continuous auxiliary service we also store the month it began. Only that person’s own connected devices show the log and the goal. If a month stops being an approved month, the hours already logged for it stay readable in their own app, and they can delete them there. These entries and goals are deleted automatically by the same rule.', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'A baptized publisher can apply in the Android app or the iPhone/iPad web app to auxiliary pioneer for a month. For each application we store who applied, the month, whether they asked to serve continuously, whether it is waiting, approved, not approved or withdrawn, when it was sent and answered, and who answered it. No free text is stored. Only the Coordinator, the Secretary and the Service Overseer see and answer applications, in WordPress or on their own devices; they are sent an alert that names the applicant and the month, and the applicant is told the answer. Once a month is approved, the people who can already see that person’s field-service report row for that month (the person, anyone allowed to send their report, the overseer and assistant overseer of their group, and accounts with field-service access to the group) see there that the person is an approved auxiliary pioneer for that month, and nothing else about the application. Applications are deleted automatically two years after they were answered or withdrawn, and when the publisher record is deleted.', 'clm-overseer-suite' ) . '</p>';

		$content .= '<h2>' . esc_html__( 'Hosting, providers, and international processing', 'clm-overseer-suite' ) . '</h2>';
		if ( $wordpress_com_hosted ) {
			$content .= '<p>' . esc_html__( 'This Congregation Assistant deployment is hosted on a dedicated HTTPS WordPress.com site operated by Automattic. WordPress.com processes hosted site content and backups on our behalf under its applicable terms and, where executed, its Data Processing Agreement. Automattic may separately process account, support, service-usage, and security or technical information for its own documented service and security purposes under its Privacy Policy. WordPress.com and its approved service providers may process or store information in the United States, European Union, and other locations. [Describe the applicable transfer safeguard and identify the responsible WordPress.com contracting entity.]', 'clm-overseer-suite' ) . '</p>';
		} else {
			$content .= '<p>' . esc_html__( 'This Congregation Assistant deployment is hosted by [name the actual hosting provider and service]. The provider may process hosted site content, backups, and necessary technical or security information. [Describe which processing is performed on our behalf, any provider processing for its own purposes, applicable terms or DPA, locations, subprocessors, retention, transfer safeguards, and the responsible contracting entity.] Do not describe this site as WordPress.com-hosted unless that has been verified.', 'clm-overseer-suite' ) . '</p>';
		}
		$content .= '<p>' . esc_html__( 'Congregation Assistant itself loads no analytics, mapping, geocoding, remote-font, CDN-script, or challenge service on its invitation forms. Its authenticated territory-card editor loads only the OpenStreetMap-compatible tiles visible in the overseer-selected viewport. Only when the overseer requests road lookup, the browser sends one smallest latitude/longitude bounding rectangle for each drawn boundary section to an authenticated WordPress endpoint, which relays those rectangles to the configured Overpass service without forwarding the browser cookie, nonce, or referrer. If the expanded lookup fails transiently, WordPress may relay the same rectangles once more in a named-road-only fallback; exact boundary vertices remain in the browser and returned roads are clipped locally. The tile service receives ordinary browser network metadata and the viewport, while the road service receives ordinary hosting-server network metadata and the bounding rectangles, but neither receives a participant record. Assigned-card views and PDFs use the encrypted saved snapshot without recontacting the services. An overseer authorized for every active group may load one bounded congregation master KML/KMZ reference from the Territory Admin screen for reuse across card editors in the current authenticated browser session. It is parsed without remote links, and its source file and reference layer are not retained after parsing. Name the actual tile and road-data providers, along with any selected mail, backup, security, monitoring, or storage provider: [provider, purpose, data, location, and retention].', 'clm-overseer-suite' ) . '</p>';

		$content .= '<h2>' . esc_html__( 'How we protect information', 'clm-overseer-suite' ) . '</h2>';
		if ( $wordpress_com_hosted ) {
			$content .= '<p>' . esc_html__( 'WordPress.com documents managed safeguards including HTTPS/TLS, automatic platform updates, daily security scanning, firewalling, monitoring, and backup/recovery controls. Congregation Assistant adds least-privilege permissions, group scoping, authenticated-session and request-nonce checks, audit logging, private file handling, and application-layer encryption for selected high-risk fields. Structured information needed for authorization, scheduling, reporting, and uniqueness remains queryable in the WordPress database. These safeguards reduce risk, but no online service can guarantee absolute security.', 'clm-overseer-suite' ) . '</p>';
		} else {
			$content .= '<p>' . esc_html__( '[Describe the verified safeguards supplied by the actual hosting provider.] Congregation Assistant adds least-privilege permissions, group scoping, authenticated-session and request-nonce checks, audit logging, private file handling, and application-layer encryption for selected high-risk fields. Structured information needed for authorization, scheduling, reporting, and uniqueness remains queryable in the WordPress database. These safeguards reduce risk, but no online service can guarantee absolute security.', 'clm-overseer-suite' ) . '</p>';
		}

		$content .= '<h2>' . esc_html__( 'Retention and deletion', 'clm-overseer-suite' ) . '</h2>';
		$content .= '<p>' . esc_html__( 'Short-lived public sessions, mobile replay markers and pairing grants, expired mobile devices, expired invitation metadata, source-free workbook import provenance, orphaned private media, and audit events are cleaned according to configured technical periods. A regular or auxiliary pioneer’s own hours log and auxiliary pioneer applications are deleted automatically as described above. Participant, report, meeting, support, service-overseer, field-service, emergency, talk, territory, and assignment history is reviewed manually against the approved retention schedule: [insert periods and review owner]. Removing a live record may not immediately remove protected backup copies, provider logs, device caches, downloaded exports, or frozen legacy data; those copies follow their own documented erasure schedules.', 'clm-overseer-suite' ) . '</p>';

		$content .= '<h2>' . esc_html__( 'Your choices and rights', 'clm-overseer-suite' ) . '</h2>';
		$content .= '<p>' . esc_html__( 'Providing information through an emergency or visiting-speaker invitation is voluntary. Declining an optional field has no effect beyond that information not being available; if required information is withheld, we may be unable to record or complete the requested emergency-preparedness or speaker-confirmation workflow. Emergency invitation-form submissions record the displayed notice version and explicit consent; overseer-entered and imported operational records may rely on a different documented lawful basis and do not prove agreement to that notice. Subject to applicable law, a person may ask the responsible party to explain the processing and request access, correction, restriction, objection, or deletion. Contact [responsible party or information officer, email, phone, and postal address]. We verify identity and authority before acting, especially for family members, minor children, third-party contacts, and historical records. You may also complain to [name and current official complaint channel of the privacy or data-protection regulator that applies in your jurisdiction]. [Describe any optional internal complaint route without presenting it as a prerequisite or waiver.]', 'clm-overseer-suite' ) . '</p>';
		$content .= '<p>' . esc_html__( 'WordPress email-based export and erasure tools cover an overseer account, its group scopes, and its Congregation Assistant permissions only. They do not automatically locate or erase participant, family, field-service, pioneer-hours, auxiliary pioneer application, schedule, public-talk, emergency, or territory records. Those requests require the responsible party’s separate verified review, and a submitted deletion request is not an immediate deletion.', 'clm-overseer-suite' ) . '</p>';

		$content .= '<h2>' . esc_html__( 'Other people’s information and scheduling assistance', 'clm-overseer-suite' ) . '</h2>';
		$content .= '<p>' . esc_html__( 'A person submitting information about a minor child or emergency contact must be authorized to do so and should tell the other person how their details will be used. Congregation Assistant may rank or suggest meeting and support assignments using approved eligibility, rating, availability, and recent-assignment data. An authorized overseer reviews and controls the final schedule; the tool is not used to make legal or similarly significant automated decisions.', 'clm-overseer-suite' ) . '</p>';

		return wp_kses_post( $content );
	}

	/**
	 * Render the shared app wrapper.
	 *
	 * @param string $module Active module slug.
	 * @param string $title  Module page title.
	 */
	private static function render_mount( string $module, string $title ): void {
		$wrap_class = 'wrap clm-overseer-wrap';
		if ( 'support' === $module ) {
			$wrap_class .= ' clm-overseer-wrap-support';
		}
		?>
		<div class="<?php echo esc_attr( $wrap_class ); ?>">
			<h1><?php echo esc_html( $title ); ?></h1>
			<div class="notice notice-info inline clm-js-required">
				<p><?php esc_html_e( 'Loading the secure overseer console…', 'clm-overseer-suite' ); ?></p>
			</div>
			<div id="clm-overseer-app" data-module="<?php echo esc_attr( $module ); ?>"></div>
			<div id="clm-overseer-announcer" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
			<noscript>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'JavaScript is required for this private console.', 'clm-overseer-suite' ); ?></p></div>
			</noscript>
		</div>
		<?php
	}

	/**
	 * Evaluate whether the current user passes the runtime permission policy for a tab.
	 *
	 * @param string $tab Module or access tab slug.
	 */
	private static function can_open_tab( string $tab ): bool {
		if ( 'access' === $tab ) {
			return current_user_can( Capabilities::MANAGE_ACCESS );
		}
		if ( ! isset( self::MODULES[ $tab ] ) ) {
			return false;
		}
		return true === self::module_permission( self::MODULES[ $tab ] );
	}

	/**
	 * Return the list of tab slugs the current user is permitted to open in a hub.
	 *
	 * @param string $hub Hub key.
	 * @return list<string> Permitted tab slugs in display order.
	 */
	private static function hub_allowed_tabs( string $hub ): array {
		$config = self::HUBS[ $hub ] ?? null;
		if ( null === $config ) {
			return array();
		}
		$allowed = array();
		foreach ( $config['tabs'] as $tab ) {
			if ( self::can_open_tab( $tab ) ) {
				$allowed[] = $tab;
			}
		}
		return $allowed;
	}

	/**
	 * Determine whether a recovery-mode administrator holds the coarse capability for any non-mobile tab in a hub.
	 *
	 * @param string[] $tabs Tab slugs in a hub.
	 */
	private static function recovery_hub_has_capability( array $tabs ): bool {
		foreach ( $tabs as $tab ) {
			if ( 'mobile' === $tab || 'access' === $tab ) {
				continue;
			}
			$module = self::MODULES[ $tab ] ?? null;
			if ( null !== $module && current_user_can( $module['capability'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Choose a WordPress menu capability the current user actually holds for a permitted hub.
	 *
	 * @param string[] $allowed_tabs Non-empty list of permitted tab slugs.
	 */
	private static function hub_menu_capability( array $allowed_tabs ): string {
		foreach ( $allowed_tabs as $tab ) {
			if ( 'access' === $tab && current_user_can( Capabilities::MANAGE_ACCESS ) ) {
				return Capabilities::MANAGE_ACCESS;
			}
			$module = self::MODULES[ $tab ] ?? null;
			if ( null !== $module && current_user_can( $module['capability'] ) ) {
				return $module['capability'];
			}
		}
		return Capabilities::ACCESS_CONSOLE;
	}

	/**
	 * Build non-sensitive tab descriptors for the active domain hub.
	 *
	 * @param string $hub Hub key.
	 * @return list<array{key:string,label:string,page:string}> Permitted hub tabs.
	 */
	private static function hub_tab_descriptors( string $hub ): array {
		$config = self::HUBS[ $hub ] ?? null;
		if ( null === $config ) {
			return array();
		}
		$tabs = array();
		foreach ( self::hub_allowed_tabs( $hub ) as $tab ) {
			$tabs[] = array(
				'key'   => $tab,
				'label' => self::tab_title( $tab ),
				'page'  => $config['page'],
			);
		}
		return $tabs;
	}

	/**
	 * Build a non-sensitive map of every module the current user is permitted to open.
	 *
	 * @return array<string,array{hub:string,page:string,tab:string}> Authorized module routes.
	 */
	private static function allowed_navigation_map(): array {
		$routes = array();
		foreach ( self::HUBS as $hub_key => $hub_config ) {
			foreach ( self::hub_allowed_tabs( $hub_key ) as $tab ) {
				$routes[ $tab ] = array(
					'hub'  => $hub_key,
					'page' => $hub_config['page'],
					'tab'  => $tab,
				);
			}
		}
		return $routes;
	}

	/** Resolve current domain hub from a strict allowlist. */
	private static function current_hub(): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation-only value.
		foreach ( self::HUBS as $hub_key => $hub_config ) {
			if ( $hub_config['page'] === $page ) {
				return $hub_key;
			}
		}
		if ( str_starts_with( $page, 'clm-overseer-' ) ) {
			$slug = substr( $page, strlen( 'clm-overseer-' ) );
			foreach ( self::HUBS as $hub_key => $hub_config ) {
				if ( in_array( $slug, $hub_config['tabs'], true ) ) {
					return $hub_key;
				}
			}
		}
		return 'dashboard';
	}

	/** Read the requested in-page tab query parameter. */
	private static function requested_tab(): string {
		return isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation-only value.
	}

	/** Resolve module from a strict allowlist. */
	private static function current_module(): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation-only value.
		if ( 'clm-overseer-access' === $page ) {
			return 'access';
		}
		$hub = self::current_hub();
		if ( isset( self::HUBS[ $hub ] ) && self::HUBS[ $hub ]['page'] === $page ) {
			$requested = self::requested_tab();
			$allowed   = self::hub_allowed_tabs( $hub );
			if ( '' !== $requested && in_array( $requested, $allowed, true ) ) {
				return $requested;
			}
			return array() === $allowed ? self::HUBS[ $hub ]['tabs'][0] : self::default_tab( $hub, $allowed );
		}
		$prefix = 'clm-overseer-';
		if ( str_starts_with( $page, $prefix ) ) {
			$module = substr( $page, strlen( $prefix ) );
			if ( isset( self::MODULES[ $module ] ) ) {
				return $module;
			}
		}
		return 'dashboard';
	}

	/**
	 * Keep an unscoped access manager inside the non-operational setup console.
	 *
	 * @param string $module Requested module.
	 * @return string Effective client module.
	 */
	private static function effective_module( string $module ): string {
		return self::is_access_recovery_mode() ? 'access' : $module;
	}

	/**
	 * Determine whether the current user needs the access-recovery workflow.
	 *
	 * Access managers may provision groups and overseers without receiving any
	 * operational congregation-record access themselves.
	 */
	private static function is_access_recovery_mode(): bool {
		return current_user_can( Capabilities::MANAGE_ACCESS ) && array() === Access::current_user_groups();
	}

	/**
	 * Return the current user's client-visible CLM capability map.
	 *
	 * @return array<string,bool> Capability decisions.
	 */
	private static function current_capabilities(): array {
		$out = array();
		foreach ( Capabilities::assignable() as $name ) {
			$out[ $name ] = true === Access::permission( $name );
		}
		return $out;
	}

	/**
	 * Determine whether an admin hook belongs to this plugin.
	 *
	 * @param string $hook_suffix Current admin hook.
	 */
	private static function is_plugin_screen( string $hook_suffix ): bool {
		return str_contains( $hook_suffix, 'clm-overseer' );
	}

	/**
	 * Render the server-side Hall Bridge management screen inside Privacy & Access.
	 *
	 * Never displays stored peer secrets or raw pairing tokens after initial
	 * one-time generation.
	 */
	public static function render_hall_bridge_screen(): void {
		self::hall_bridge_require_access();

		$flash_key = self::hall_bridge_flash_key();
		$flash     = get_transient( $flash_key );
		if ( false !== $flash ) {
			delete_transient( $flash_key );
		}

		$peers          = array();
		$pairing        = null;
		$store_error    = '';
		$congregations  = array();
		$congs_readable = true;

		try {
			$peers   = Hall_Bridge::load_peers();
			$pairing = Hall_Bridge::load_pairing();
		} catch ( \RuntimeException ) {
			$store_error = __( 'The Hall Bridge peer or pairing store could not be read. Stored data has not been modified or cleared.', 'clm-overseer-suite' );
		}

		try {
			$raw_congs = Domain\Hall_Duties::congregations();
			foreach ( $raw_congs as $cong ) {
				if ( ! is_array( $cong ) ) {
					continue;
				}
				$id   = isset( $cong['id'] ) && is_numeric( $cong['id'] ) ? (int) $cong['id'] : 0;
				$name = isset( $cong['name'] ) && is_string( $cong['name'] ) ? $cong['name'] : '';
				if ( $id >= 1 && '' !== $name ) {
					$congregations[] = array(
						'id'   => $id,
						'name' => $name,
					);
				}
			}
		} catch ( \Throwable ) {
			$congregations  = array();
			$congs_readable = false;
		}

		$default_hall_name = '';
		try {
			$default_hall_name = Domain\Congregation_Profile::congregation_name();
		} catch ( \Throwable ) {
			$default_hall_name = '';
		}
		$default_host_slug = '' !== $default_hall_name ? Hall_Bridge::slugify_peer_id( $default_hall_name ) : '';

		$post_url = admin_url( 'admin-post.php' );
		$tabs     = self::hub_tab_descriptors( 'privacy' );
		?>
		<div class="wrap clm-overseer-wrap">
			<h1><?php echo esc_html( self::hub_title( 'privacy' ) ); ?></h1>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Privacy and Access tabs', 'clm-overseer-suite' ); ?>">
				<?php foreach ( $tabs as $tab ) : ?>
					<?php
					$tab_url    = add_query_arg(
						array(
							'page' => $tab['page'],
							'tab'  => $tab['key'],
						),
						admin_url( 'admin.php' )
					);
					$tab_active = 'hall-bridge' === $tab['key'];
					?>
					<a
						href="<?php echo esc_url( $tab_url ); ?>"
						class="<?php echo esc_attr( 'nav-tab' . ( $tab_active ? ' nav-tab-active' : '' ) ); ?>"
						<?php echo $tab_active ? 'aria-current="page"' : ''; ?>
					><?php echo esc_html( $tab['label'] ); ?></a>
				<?php endforeach; ?>
			</nav>

			<h2><?php esc_html_e( 'Hall Bridge', 'clm-overseer-suite' ); ?></h2>
			<p><?php esc_html_e( 'Pair congregations sharing a Kingdom Hall so hall-cleaning schedules can sync without sharing personal publisher information.', 'clm-overseer-suite' ); ?></p>

			<?php if ( '' !== $store_error ) : ?>
				<div class="notice notice-error inline" role="alert">
					<p><?php echo esc_html( $store_error ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( is_array( $flash ) && isset( $flash['message'] ) && is_string( $flash['message'] ) && '' !== $flash['message'] ) : ?>
				<?php $notice_type = 'error' === ( $flash['type'] ?? '' ) ? 'notice-error' : 'notice-success'; ?>
				<div class="<?php echo esc_attr( 'notice inline ' . $notice_type ); ?>" role="status">
					<p><?php echo esc_html( $flash['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( is_array( $flash ) && isset( $flash['pairingPayload'] ) && is_string( $flash['pairingPayload'] ) && '' !== $flash['pairingPayload'] ) : ?>
				<div class="card" role="region" aria-labelledby="clm-hb-once-heading">
					<h3 id="clm-hb-once-heading"><?php esc_html_e( 'One-Time Pairing Code', 'clm-overseer-suite' ); ?></h3>
					<p><strong><?php esc_html_e( 'Do not share this publicly.', 'clm-overseer-suite' ); ?></strong> <?php esc_html_e( 'Copy this pairing JSON and give it directly to the partner congregation administrator. It is shown only once.', 'clm-overseer-suite' ); ?></p>
					<?php if ( isset( $flash['expiresAt'] ) && is_string( $flash['expiresAt'] ) && '' !== $flash['expiresAt'] ) : ?>
						<p><?php echo esc_html( sprintf( /* translators: %s: ISO-8601 expiration timestamp */ __( 'Expires at: %s', 'clm-overseer-suite' ), $flash['expiresAt'] ) ); ?></p>
					<?php endif; ?>
					<label for="clm-hb-pairing-payload" class="screen-reader-text"><?php esc_html_e( 'One-time pairing JSON payload', 'clm-overseer-suite' ); ?></label>
					<textarea id="clm-hb-pairing-payload" readonly="readonly" rows="6" class="large-text code"><?php echo esc_textarea( $flash['pairingPayload'] ); ?></textarea>
				</div>
			<?php endif; ?>

			<?php if ( is_array( $pairing ) ) : ?>
				<?php
				$p_expires_at = isset( $pairing['expiresAt'] ) && is_string( $pairing['expiresAt'] ) ? $pairing['expiresAt'] : '';
				$p_expires_ts = '' !== $p_expires_at ? strtotime( $p_expires_at ) : false;
				$p_expired    = false !== $p_expires_ts && $p_expires_ts <= time();
				?>
				<div class="notice notice-info inline">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: hall name, 2: host peer ID, 3: expiration timestamp, 4: status label */
								__( 'Pending pairing code for %1$s (%2$s) — expires %3$s (%4$s).', 'clm-overseer-suite' ),
								isset( $pairing['hallName'] ) && is_string( $pairing['hallName'] ) ? $pairing['hallName'] : '',
								isset( $pairing['hostPeerId'] ) && is_string( $pairing['hostPeerId'] ) ? $pairing['hostPeerId'] : '',
								$p_expires_at,
								$p_expired ? __( 'expired', 'clm-overseer-suite' ) : __( 'active', 'clm-overseer-suite' )
							)
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<h3><?php esc_html_e( 'Generate Pairing Code', 'clm-overseer-suite' ); ?></h3>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="clm_hall_bridge_create_pairing" />
				<?php wp_nonce_field( 'clm_hall_bridge_create_pairing' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="clm-hb-hall-name"><?php esc_html_e( 'Hall name', 'clm-overseer-suite' ); ?></label></th>
						<td><input id="clm-hb-hall-name" name="hall_name" type="text" class="regular-text" required="required" minlength="2" maxlength="120" value="<?php echo esc_attr( $default_hall_name ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="clm-hb-host-peer-id"><?php esc_html_e( 'Host peer ID', 'clm-overseer-suite' ); ?></label></th>
						<td><input id="clm-hb-host-peer-id" name="host_peer_id" type="text" class="regular-text" maxlength="63" value="<?php echo esc_attr( $default_host_slug ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="clm-hb-hall-uid"><?php esc_html_e( 'Hall ID (optional)', 'clm-overseer-suite' ); ?></label></th>
						<td><input id="clm-hb-hall-uid" name="hall_uid" type="text" class="regular-text" maxlength="64" value="" /></td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Generate pairing code', 'clm-overseer-suite' ); ?></button>
				</p>
			</form>

			<h3><?php esc_html_e( 'Paired Congregations', 'clm-overseer-suite' ); ?></h3>
			<?php if ( ! $congs_readable ) : ?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'Hall cleaning congregation list could not be read. Linking is temporarily unavailable.', 'clm-overseer-suite' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( '' !== $store_error ) : ?>
				<p><?php esc_html_e( 'Partner list cannot be displayed until the bridge store error is resolved.', 'clm-overseer-suite' ); ?></p>
			<?php elseif ( array() === $peers ) : ?>
				<p><?php esc_html_e( 'No partner congregations are paired yet.', 'clm-overseer-suite' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Peer ID', 'clm-overseer-suite' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Name', 'clm-overseer-suite' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Role', 'clm-overseer-suite' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Linked Hall Cleaning Congregation', 'clm-overseer-suite' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'clm-overseer-suite' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Paired', 'clm-overseer-suite' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Actions', 'clm-overseer-suite' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $peers as $peer_key => $peer ) : ?>
							<?php
							if ( ! is_array( $peer ) ) {
								continue;
							}
							$peer_id    = isset( $peer['peerId'] ) && is_string( $peer['peerId'] ) && '' !== $peer['peerId'] ? $peer['peerId'] : (string) $peer_key;
							$peer_name  = isset( $peer['name'] ) && is_string( $peer['name'] ) ? $peer['name'] : $peer_id;
							$peer_role  = isset( $peer['role'] ) && is_string( $peer['role'] ) ? $peer['role'] : 'partner';
							$linked_cid = isset( $peer['congregationId'] ) && is_int( $peer['congregationId'] ) && $peer['congregationId'] >= 1 ? $peer['congregationId'] : 0;
							$revoked_at = isset( $peer['revokedAt'] ) && is_string( $peer['revokedAt'] ) && '' !== $peer['revokedAt'] ? $peer['revokedAt'] : '';
							$paired_at  = isset( $peer['pairedAt'] ) && is_string( $peer['pairedAt'] ) ? $peer['pairedAt'] : '';
							$select_id  = 'clm-hb-cong-' . $peer_id;
							?>
							<tr>
								<td><code><?php echo esc_html( $peer_id ); ?></code></td>
								<td><?php echo esc_html( $peer_name ); ?></td>
								<td><?php echo esc_html( $peer_role ); ?></td>
								<td>
									<form method="post" action="<?php echo esc_url( $post_url ); ?>">
										<input type="hidden" name="action" value="clm_hall_bridge_link_peer" />
										<input type="hidden" name="peer_id" value="<?php echo esc_attr( $peer_id ); ?>" />
										<?php wp_nonce_field( 'clm_hall_bridge_link_peer_' . $peer_id ); ?>
										<label for="<?php echo esc_attr( $select_id ); ?>" class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: peer ID */ __( 'Congregation for %s', 'clm-overseer-suite' ), $peer_id ) ); ?></label>
										<select id="<?php echo esc_attr( $select_id ); ?>" name="congregation_id" <?php echo $congs_readable ? '' : 'disabled="disabled"'; ?>>
											<option value=""><?php esc_html_e( '— Not linked —', 'clm-overseer-suite' ); ?></option>
											<?php foreach ( $congregations as $cong ) : ?>
												<option value="<?php echo esc_attr( (string) $cong['id'] ); ?>"<?php echo $linked_cid === $cong['id'] ? ' selected="selected"' : ''; ?>><?php echo esc_html( $cong['name'] ); ?></option>
											<?php endforeach; ?>
										</select>
										<button type="submit" class="button button-small" <?php echo $congs_readable ? '' : 'disabled="disabled"'; ?>><?php esc_html_e( 'Save', 'clm-overseer-suite' ); ?></button>
									</form>
								</td>
								<td><?php echo '' !== $revoked_at ? esc_html__( 'Revoked', 'clm-overseer-suite' ) : esc_html__( 'Active', 'clm-overseer-suite' ); ?></td>
								<td><?php echo esc_html( $paired_at ); ?></td>
								<td>
									<?php if ( '' === $revoked_at ) : ?>
										<form method="post" action="<?php echo esc_url( $post_url ); ?>">
											<input type="hidden" name="action" value="clm_hall_bridge_disconnect_peer" />
											<input type="hidden" name="peer_id" value="<?php echo esc_attr( $peer_id ); ?>" />
											<?php wp_nonce_field( 'clm_hall_bridge_disconnect_peer_' . $peer_id ); ?>
											<button type="submit" class="button button-small button-link-delete"><?php esc_html_e( 'Disconnect', 'clm-overseer-suite' ); ?></button>
										</form>
									<?php else : ?>
										<span><?php echo esc_html( $revoked_at ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Handle POST from the Hall Bridge pairing-code generator form. */
	public static function handle_hall_bridge_create_pairing(): never {
		self::hall_bridge_require_access();
		check_admin_referer( 'clm_hall_bridge_create_pairing' );

		$hall_name    = isset( $_POST['hall_name'] ) && is_string( $_POST['hall_name'] ) ? sanitize_text_field( wp_unslash( $_POST['hall_name'] ) ) : '';
		$host_peer_id = isset( $_POST['host_peer_id'] ) && is_string( $_POST['host_peer_id'] ) ? sanitize_key( wp_unslash( $_POST['host_peer_id'] ) ) : '';
		$hall_uid     = isset( $_POST['hall_uid'] ) && is_string( $_POST['hall_uid'] ) ? sanitize_text_field( wp_unslash( $_POST['hall_uid'] ) ) : '';

		if ( '' === $host_peer_id && '' !== $hall_name ) {
			$host_peer_id = Hall_Bridge::slugify_peer_id( $hall_name );
		}

		try {
			$result = Hall_Bridge::create_pairing_code( $hall_name, $host_peer_id, $hall_uid );
			self::hall_bridge_audit_log( 'hall_bridge_pairing_created', $result['hallUid'], array( 'expiresAt' => $result['expiresAt'] ) );
			self::hall_bridge_set_flash(
				array(
					'type'           => 'success',
					'message'        => __( 'Pairing code created. Copy it now — it will not be shown again.', 'clm-overseer-suite' ),
					'pairingPayload' => $result['pairingPayload'],
					'expiresAt'      => $result['expiresAt'],
				)
			);
		} catch ( \InvalidArgumentException $error ) {
			self::hall_bridge_set_flash(
				array(
					'type'    => 'error',
					'message' => $error->getMessage(),
				)
			);
		} catch ( \Throwable ) {
			self::hall_bridge_set_flash(
				array(
					'type'    => 'error',
					'message' => __( 'Could not create pairing code. Stored data was not modified.', 'clm-overseer-suite' ),
				)
			);
		}

		wp_safe_redirect( self::hall_bridge_url() );
		exit;
	}

	/** Handle POST linking or unlinking a peer's Hall_Duties congregation ID. */
	public static function handle_hall_bridge_link_peer(): never {
		self::hall_bridge_require_access();
		$peer_id = isset( $_POST['peer_id'] ) && is_string( $_POST['peer_id'] ) ? sanitize_key( wp_unslash( $_POST['peer_id'] ) ) : '';
		check_admin_referer( 'clm_hall_bridge_link_peer_' . $peer_id );

		if ( ! Hall_Bridge::is_valid_peer_id( $peer_id ) ) {
			self::hall_bridge_set_flash(
				array(
					'type'    => 'error',
					'message' => __( 'Invalid peer ID.', 'clm-overseer-suite' ),
				)
			);
			wp_safe_redirect( self::hall_bridge_url() );
			exit;
		}

		$raw_cid         = isset( $_POST['congregation_id'] ) && is_string( $_POST['congregation_id'] ) ? trim( wp_unslash( $_POST['congregation_id'] ) ) : '';
		$congregation_id = null;
		if ( '' !== $raw_cid ) {
			$parsed = absint( $raw_cid );
			if ( $parsed < 1 ) {
				self::hall_bridge_set_flash(
					array(
						'type'    => 'error',
						'message' => __( 'Invalid congregation selection.', 'clm-overseer-suite' ),
					)
				);
				wp_safe_redirect( self::hall_bridge_url() );
				exit;
			}
			$valid = false;
			try {
				foreach ( Domain\Hall_Duties::congregations() as $cong ) {
					if ( is_array( $cong ) && isset( $cong['id'] ) && (int) $cong['id'] === $parsed ) {
						$valid = true;
						break;
					}
				}
			} catch ( \Throwable ) {
				$valid = false;
			}
			if ( ! $valid ) {
				self::hall_bridge_set_flash(
					array(
						'type'    => 'error',
						'message' => __( 'Selected congregation was not found in Hall Cleaning settings.', 'clm-overseer-suite' ),
					)
				);
				wp_safe_redirect( self::hall_bridge_url() );
				exit;
			}
			$congregation_id = $parsed;
		}

		try {
			$saved = Hall_Bridge::set_peer_congregation_id( $peer_id, $congregation_id );
			if ( $saved ) {
				self::hall_bridge_audit_log( 'hall_bridge_peer_linked', $peer_id, array( 'cleared' => null === $congregation_id ) );
				self::hall_bridge_set_flash(
					array(
						'type'    => 'success',
						'message' => __( 'Peer congregation link updated.', 'clm-overseer-suite' ),
					)
				);
			} else {
				self::hall_bridge_set_flash(
					array(
						'type'    => 'error',
						'message' => __( 'Could not update peer congregation link.', 'clm-overseer-suite' ),
					)
				);
			}
		} catch ( \RuntimeException ) {
			self::hall_bridge_set_flash(
				array(
					'type'    => 'error',
					'message' => __( 'The Hall Bridge peer store could not be read. Stored data has not been modified.', 'clm-overseer-suite' ),
				)
			);
		}

		wp_safe_redirect( self::hall_bridge_url() );
		exit;
	}

	/** Handle POST revoking/disconnecting a paired Hall Bridge peer. */
	public static function handle_hall_bridge_disconnect_peer(): never {
		self::hall_bridge_require_access();
		$peer_id = isset( $_POST['peer_id'] ) && is_string( $_POST['peer_id'] ) ? sanitize_key( wp_unslash( $_POST['peer_id'] ) ) : '';
		check_admin_referer( 'clm_hall_bridge_disconnect_peer_' . $peer_id );

		if ( ! Hall_Bridge::is_valid_peer_id( $peer_id ) ) {
			self::hall_bridge_set_flash(
				array(
					'type'    => 'error',
					'message' => __( 'Invalid peer ID.', 'clm-overseer-suite' ),
				)
			);
			wp_safe_redirect( self::hall_bridge_url() );
			exit;
		}

		try {
			$revoked = Hall_Bridge::revoke_peer( $peer_id );
			if ( $revoked ) {
				self::hall_bridge_audit_log( 'hall_bridge_peer_disconnected', $peer_id, array( 'status' => 'revoked' ) );
				self::hall_bridge_set_flash(
					array(
						'type'    => 'success',
						'message' => __( 'Partner congregation disconnected.', 'clm-overseer-suite' ),
					)
				);
			} else {
				self::hall_bridge_set_flash(
					array(
						'type'    => 'error',
						'message' => __( 'Partner congregation could not be disconnected.', 'clm-overseer-suite' ),
					)
				);
			}
		} catch ( \RuntimeException ) {
			self::hall_bridge_set_flash(
				array(
					'type'    => 'error',
					'message' => __( 'The Hall Bridge peer store could not be read. Stored data has not been modified.', 'clm-overseer-suite' ),
				)
			);
		}

		wp_safe_redirect( self::hall_bridge_url() );
		exit;
	}

	/** Fail closed unless the request uses HTTPS (or local dev) and the user holds MANAGE_SECURITY. */
	private static function hall_bridge_require_access(): void {
		if ( ! Security_Hardening::request_is_https() && ! Security_Hardening::insecure_local_development_allowed() ) {
			wp_die(
				esc_html__( 'Hall Bridge settings are available only over HTTPS.', 'clm-overseer-suite' ),
				esc_html__( 'HTTPS required', 'clm-overseer-suite' ),
				array( 'response' => 403 )
			);
		}
		if ( true !== Access::permission( Capabilities::MANAGE_SECURITY ) ) {
			wp_die(
				esc_html__( 'You do not have permission to manage Hall Bridge settings.', 'clm-overseer-suite' ),
				esc_html__( 'Access denied', 'clm-overseer-suite' ),
				array( 'response' => 403 )
			);
		}
	}

	/** Return the canonical Hall Bridge admin tab URL. */
	private static function hall_bridge_url(): string {
		return add_query_arg(
			array(
				'page' => self::HUBS['privacy']['page'],
				'tab'  => 'hall-bridge',
			),
			admin_url( 'admin.php' )
		);
	}

	/** Return the per-user transient key used for one-time Hall Bridge notices. */
	private static function hall_bridge_flash_key(): string {
		return 'clm_hb_once_' . get_current_user_id();
	}

	/**
	 * Store a short-lived one-time flash notice for the current admin user.
	 *
	 * @param array<string,string> $flash Notice payload.
	 */
	private static function hall_bridge_set_flash( array $flash ): void {
		set_transient( self::hall_bridge_flash_key(), $flash, 60 );
	}

	/**
	 * Log a Hall Bridge admin action without storing raw tokens or secrets.
	 *
	 * @param string              $action    Audit action identifier.
	 * @param string              $object_id Privacy-safe object identifier.
	 * @param array<string,mixed> $metadata  Allowlisted event metadata.
	 */
	private static function hall_bridge_audit_log( string $action, string $object_id, array $metadata ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		try {
			Audit::log( $action, 'hall_bridge', $object_id, null, 'success', $metadata );
		} catch ( \Throwable ) {
			unset( $action );
		}
	}
}
