#!/usr/bin/env php
<?php
/**
 * Fill a dedicated demo site with a fictional congregation for app-store review and screenshots.
 *
 * Run it through WP-CLI on the demo site only, never on a real congregation's site:
 *
 *     CLM_DEMO_REVIEWER_PASSWORD='…' wp eval-file wp-demo-site-seed.php --user=<administrator>
 *
 * (On WordPress.com, where WP-CLI has no --user, set CLM_DEMO_OPERATOR=<administrator> instead.)
 *
 * The site's wp-config.php must define CLM_DEMO_SITE as true, and the first run needs a site with
 * no participants yet, plus HTTPS addresses and pretty permalinks. Every run is safe to repeat: it
 * creates only what is missing, restores demo people and groups a reviewer switched off, keeps
 * using the combined group when a reviewer combined demo groups,
 * switches the privacy notice off again when a reviewer switched it on,
 * gives the featured publisher back their Bible readings, tops the midweek and weekend schedules
 * up to ten weeks ahead, fills any empty upcoming slots, and publishes the months of these schedules, so a weekly
 * cron run keeps the demo current for reviewers. Only the support roster of a month that starts six weeks or more
 * from now stays a draft, so there is one to publish. The Kingdom Hall is shared with a second fictional congregation, and the next 13 weeks of hall
 * cleaning and gardening are filled where nobody planned them. Two public witnessing places have a weekly shift, with
 * someone booked and places left for the featured publisher. Last month gets field service reports when it has none,
 * with four left missing. The notice board gets three notices when none is showing. It writes through the plugin's own domain services as a dedicated Coordinator
 * account, so every record passes the same validation, scope, and audit rules as the console.
 *
 * @package CLM_Overseer_Suite
 */

// WP-CLI eval-file executes after bootstrap, so strict_types cannot be declared.
use CLM\OverseerSuite\Access;
use CLM\OverseerSuite\Capabilities;
use CLM\OverseerSuite\Domain\Announcements;
use CLM\OverseerSuite\Domain\Congregation_Profile;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Field_Service;
use CLM\OverseerSuite\Domain\Groups;
use CLM\OverseerSuite\Domain\Hall_Duties;
use CLM\OverseerSuite\Domain\Participants;
use CLM\OverseerSuite\Domain\Privacy_Notice;
use CLM\OverseerSuite\Domain\Public_Talk_Away;
use CLM\OverseerSuite\Domain\Public_Talk_Outline_Seed;
use CLM\OverseerSuite\Domain\Public_Talk_Outlines;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Public_Witnessing;
use CLM\OverseerSuite\Domain\Schedule;
use CLM\OverseerSuite\Domain\Schedule_Drafts;
use CLM\OverseerSuite\Domain\Settings;
use CLM\OverseerSuite\Domain\Support_Roster;
use CLM\OverseerSuite\Domain\Watchtower_Conductors;
use CLM\OverseerSuite\Installer;
use CLM\OverseerSuite\Workbook_Parser;

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI-only diagnostic before WordPress is available.
	fwrite( STDERR, "Run this demo seed through WP-CLI.\n" );
	exit( 2 );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';

/** Stop with a stable diagnostic. */
$fail = static function ( string $message ): never {
	WP_CLI::error( 'Demo seed stopped: ' . $message );
};

$seeded_option   = 'clm_demo_site_seeded';
$seeder_login    = 'clm-demo-seeder';
$reviewer_login  = (string) getenv( 'CLM_DEMO_REVIEWER_LOGIN' );
$reviewer_login  = '' === $reviewer_login ? 'play-reviewer' : $reviewer_login;
$reviewer_secret = (string) getenv( 'CLM_DEMO_REVIEWER_PASSWORD' );
$weeks_ahead     = 10;
$congregation    = 'Riverside Demo Congregation';
$hall_neighbour  = 'Lakeside Demo Congregation';
$hall_weeks      = 13;

if ( ! defined( 'CLM_DEMO_SITE' ) || true !== constant( 'CLM_DEMO_SITE' ) ) {
	$fail( "add define( 'CLM_DEMO_SITE', true ); to this demo site's wp-config.php first. Never set it on a real congregation's site." );
}
if ( ! is_plugin_active( 'clm-overseer-suite/clm-overseer-suite.php' ) ) {
	$fail( 'Congregation Assistant is not active on this site.' );
}
if ( 1 !== preg_match( '/\A[a-z0-9][a-z0-9._-]{2,59}\z/', $reviewer_login ) || $seeder_login === $reviewer_login ) {
	$fail( "CLM_DEMO_REVIEWER_LOGIN must be 3-60 lowercase letters, digits, dots, dashes or underscores, and not $seeder_login." );
}
if ( '' !== $reviewer_secret && strlen( $reviewer_secret ) < 16 ) {
	$fail( 'CLM_DEMO_REVIEWER_PASSWORD must be at least 16 characters.' );
}

// WP-CLI on WordPress.com has no --user flag, so the administrator can also be named in CLM_DEMO_OPERATOR.
$operator_id    = get_current_user_id();
$operator_login = (string) getenv( 'CLM_DEMO_OPERATOR' );
if ( $operator_id <= 0 && '' !== $operator_login ) {
	$operator    = get_user_by( 'login', $operator_login );
	$operator_id = $operator instanceof WP_User ? (int) $operator->ID : 0;
}
if ( $operator_id <= 0 || ! user_can( $operator_id, 'manage_options' ) ) {
	$fail( 'run it as a WordPress administrator: add --user=<administrator>, or set CLM_DEMO_OPERATOR=<administrator> where WP-CLI has no --user (WordPress.com).' );
}

// The plugin refuses to issue pairing codes without HTTPS addresses and pretty
// permalinks, so a site without them is useless to reviewers: stop before
// writing anything. The stored options are read because home_url() would
// report https once this script presents its session as HTTPS below.
if ( 'https' !== wp_parse_url( (string) get_option( 'home' ), PHP_URL_SCHEME ) || 'https' !== wp_parse_url( (string) get_option( 'siteurl' ), PHP_URL_SCHEME ) ) {
	$fail( 'the WordPress Address and Site Address must both use https:// before the app can pair.' );
}
if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
	$fail( 'choose a non-plain permalink structure under Settings > Permalinks before the app can pair.' );
}

global $wpdb;
$participants_table = Installer::table( 'participants' );
$groups_table       = Installer::table( 'groups' );
$scopes_table       = Installer::table( 'overseer_groups' );

// A first run must start from an empty congregation, so a mistaken constant
// cannot mix fictional people into a real roster. The marker is written before
// anything else, so a first run that stops halfway can simply be run again.
if ( 'yes' !== get_option( $seeded_option, '' ) ) {
	$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $participants_table ) );
	if ( 0 !== $existing ) {
		$fail( 'this site already has participants. Seed only a new, empty demo site.' );
	}
	update_option( $seeded_option, 'yes', false );
}

// The domain services require a secure, signed-in browser session. Present
// one for the seeding account the same way the WordPress smoke tests do, and
// end it when the script exits, whether it finished or stopped.
$_SERVER['HTTPS']       = 'on';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

/** Make the following calls run as one signed-in browser session of a user. */
$sign_in = static function ( int $user_id ) use ( $fail ): void {
	$user = get_user_by( 'id', $user_id );
	if ( ! $user instanceof WP_User ) {
		$fail( 'the seeding account could not be loaded.' );
	}
	$expiration = time() + HOUR_IN_SECONDS;
	$sessions   = WP_Session_Tokens::get_instance( $user_id );
	$token      = $sessions->create( $expiration );
	register_shutdown_function( static fn() => $sessions->destroy( $token ) );
	wp_set_current_user( $user_id );
	$_COOKIE[ (string) constant( 'LOGGED_IN_COOKIE' ) ] = wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token );
};

/**
 * Create a WordPress account if it is missing and keep its plugin role exact.
 *
 * An existing administrator is never touched: setting the exact role would
 * remove their administrator role.
 *
 * @param string       $login    Account login.
 * @param string       $role     Plugin role slug.
 * @param list<string> $profile  The role's fixed capability profile.
 * @param string|null  $password Password for a new account, or null for a random one.
 * @return int Account ID.
 */
$ensure_account = static function ( string $login, string $role, array $profile, ?string $password ) use ( $fail ): int {
	$user = get_user_by( 'login', $login );
	if ( $user instanceof WP_User ) {
		$user_id = (int) $user->ID;
		if ( user_can( $user, 'manage_options' ) ) {
			$fail( "$login is a WordPress administrator. Choose another login for the demo account." );
		}
	} else {
		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => $password ?? wp_generate_password( 40 ),
				'user_email'   => $login . '@example.org',
				'display_name' => $login,
				'role'         => $role,
			)
		);
		if ( ! is_int( $user_id ) ) {
			$fail( "the $login account could not be created." );
		}
	}
	if ( ! Access::persist_exact_user_access_state( $user_id, array(), array( $role ), $profile ) ) {
		$fail( "the $login account's role could not be stored exactly." );
	}
	return $user_id;
};

/**
 * Fictional people. Flags: E elder, S ministerial servant, B other brother, P sister.
 * The featured publisher is the one reviewers pair as; they get the Bible reading every other week.
 */
$roster   = array(
	'North'   => array(
		array( 'Marcus', 'Bennett', 'E' ),
		array( 'Daniel', 'Reyes', 'E' ),
		array( 'Samuel', 'Okoro', 'S' ),
		array( 'Jordan', 'Ellis', 'B' ),
		array( 'Leo', 'Fischer', 'B' ),
		array( 'Grace', 'Bennett', 'P' ),
		array( 'Amelia', 'Reyes', 'P' ),
		array( 'Priya', 'Nair', 'P' ),
		array( 'Hannah', 'Ellis', 'P' ),
	),
	'Central' => array(
		array( 'Thomas', 'Whitfield', 'E' ),
		array( 'Andre', 'Silva', 'S' ),
		array( 'Kenji', 'Watanabe', 'S' ),
		array( 'Noah', 'Adeyemi', 'B' ),
		array( 'Sofia', 'Silva', 'P' ),
		array( 'Ruth', 'Whitfield', 'P' ),
		array( 'Mei', 'Watanabe', 'P' ),
		array( 'Chloe', 'Adeyemi', 'P' ),
		array( 'Isabel', 'Moreno', 'P' ),
	),
	'South'   => array(
		array( 'Victor', 'Lindqvist', 'E' ),
		array( 'Elijah', 'Brooks', 'S' ),
		array( 'Mateo', 'Alvarez', 'B' ),
		array( 'Owen', 'Clarke', 'B' ),
		array( 'Naomi', 'Lindqvist', 'P' ),
		array( 'Lucia', 'Alvarez', 'P' ),
		array( 'Esther', 'Brooks', 'P' ),
		array( 'Abigail', 'Clarke', 'P' ),
		array( 'Zoe', 'Hart', 'P' ),
	),
);
$featured = 'Jordan Ellis';

$student_parts = array(
	'isApprovedConversation'      => true,
	'isApprovedFollowUp'          => true,
	'isApprovedMakingDisciples'   => true,
	'isApprovedExplainingBeliefs' => true,
);
$brother_parts = $student_parts + array(
	'isApprovedPrayer'           => true,
	'isApprovedBibleReading'     => true,
	'isApprovedHallAttendant'    => true,
	'isApprovedParkingAttendant' => true,
	'isApprovedRovingMic'        => true,
	'isApprovedSoundControl'     => true,
);
$servant_parts = $brother_parts + array(
	'isMinisterialServant'       => true,
	'isApprovedReader'           => true,
	'isApprovedWatchtowerReader' => true,
	'isApprovedPublicSpeaker'    => true,
	'isApprovedGems'             => true,
	'isApprovedTalk'             => true,
	'isApprovedPlatform'         => true,
);
$elder_parts   = array(
	'isElder'                    => true,
	'isApprovedPrayer'           => true,
	'isApprovedChairman'         => true,
	'isApprovedSundayChairman'   => true,
	'isApprovedTreasures'        => true,
	'isApprovedGems'             => true,
	'isApprovedTalk'             => true,
	'isApprovedLocalNeeds'       => true,
	'isApprovedCBS'              => true,
	'isApprovedWhatWouldYouSay'  => true,
	'isApprovedWatchtowerReader' => true,
	'isApprovedPublicSpeaker'    => true,
);
$profiles      = array(
	'E' => array( 'M', 5, $elder_parts ),
	'S' => array( 'M', 4, $servant_parts ),
	'B' => array( 'M', 3, $brother_parts ),
	'P' => array( 'F', 3, $student_parts ),
);

$treasures_titles = array(
	'Wisdom That Protects Us',
	'Trust That Leads to Peace',
	'Words That Build Up',
	'Guarding Our Heart',
	'The Value of Good Counsel',
	'Generosity Brings Joy',
	'Patience in Hard Times',
	'Humility Before Honor',
	'Honest in Small Things',
	'Friends Who Help Us Stay Strong',
);
$living_titles    = array(
	'Showing Kindness to Our Neighbors',
	'Keeping a Balanced Schedule',
	'Helping Newer Ones Feel at Home',
	'Using Our Time Wisely',
	'Caring for Older Ones',
	'Staying Calm Under Pressure',
	'Preparing Our Meeting Comments',
	'Making Good Friends',
	'Teaching Our Children by Example',
	'Planning Ahead for the Ministry',
);
$talk_titles      = array(
	'Why Kindness Still Matters',
	'Finding Real Peace in a Busy World',
	'How Good Habits Shape Our Future',
	'Is It Possible to Be Truly Content?',
	'What Makes a Family Strong',
	'Hope That Helps Us Endure',
	'Learning to Forgive',
	'The Benefits of Honest Speech',
	'Making Wise Decisions',
	'Friendship That Lasts',
);
$visiting         = array(
	array( 'Daniel Okafor', 'Hillside Demo Congregation' ),
	array( 'Peter Lang', 'Lakeview Demo Congregation' ),
	array( 'Ravi Menon', 'Westbrook Demo Congregation' ),
);

$counts = array(
	'groups'       => 0,
	'participants' => 0,
	'restored'     => 0,
	'weeks'        => 0,
	'assignments'  => 0,
	'talks'        => 0,
	'support'      => 0,
	'published'    => 0,
	'hall'         => 0,
	'witnessing'   => 0,
	'reports'      => 0,
	'notices'      => 0,
);

// Every write runs as the seeding Coordinator, never as the administrator who
// started the script, so that account's first-run setup and sessions are untouched.
// The reviewer is a Coordinator too: Play's App access form requires the sign-in details to
// give full access to every feature, including the Administrator connection's controls.
$seeder_id       = $ensure_account( $seeder_login, Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults(), null );
$reviewer_is_new = ! get_user_by( 'login', $reviewer_login ) instanceof WP_User;
$reviewer_id     = $ensure_account( $reviewer_login, Capabilities::ROLE_COORDINATOR, Capabilities::coordinator_defaults(), '' === $reviewer_secret ? null : $reviewer_secret );
if ( '' !== $reviewer_secret ) {
	$reviewer = get_user_by( 'id', $reviewer_id );
	if ( $reviewer instanceof WP_User && ! wp_check_password( $reviewer_secret, $reviewer->user_pass, $reviewer_id ) ) {
		// The plugin treats a password change as an identity change: it revokes the
		// account's unused pairing codes and its Administrator phones. Participant
		// phones that already paired keep working.
		wp_set_password( $reviewer_secret, $reviewer_id );
		WP_CLI::line( "Updated the $reviewer_login password. Its unused pairing codes and Administrator phones were revoked; paired Participant phones keep working." );
	}
}
// The name under the notices: an elder of this congregation, not the account's login.
if ( get_userdata( $seeder_id )->display_name === $seeder_login ) {
	wp_update_user(
		array(
			'ID'           => $seeder_id,
			'display_name' => 'Thomas Whitfield',
		)
	);
}
$sign_in( $seeder_id );

// Service groups, by label. A demo group someone switched off is switched back on.
// A demo group someone combined into another group stands for that group from then
// on: the plugin moved its people and schedule there, and it never lets people with
// assignment history change group, so recreating an empty group would help nobody.
$group_ids = array();
foreach ( array_keys( $roster ) as $label ) {
	$group_label = 'Group ' . $label;
	$find_group  = static function () use ( $wpdb, $groups_table, $group_label ): ?array {
		$group = $wpdb->get_row( $wpdb->prepare( 'SELECT id, public_id, active, merged_into_group_id FROM %i WHERE label = %s AND deleted_at IS NULL ORDER BY merged_into_group_id IS NOT NULL, id LIMIT 1', $groups_table, $group_label ), ARRAY_A );
		$hops  = 0;
		while ( is_array( $group ) && null !== $group['merged_into_group_id'] && $hops < 10 ) {
			$group = $wpdb->get_row( $wpdb->prepare( 'SELECT id, public_id, active, merged_into_group_id FROM %i WHERE id = %d AND deleted_at IS NULL', $groups_table, (int) $group['merged_into_group_id'] ), ARRAY_A );
			++$hops;
		}
		return is_array( $group ) && null === $group['merged_into_group_id'] ? $group : null;
	};
	$group       = $find_group();
	if ( null === $group ) {
		Groups::create( array( 'label' => $group_label ) );
		$group = $find_group();
		if ( null === $group ) {
			$fail( "$group_label could not be created." );
		}
		++$counts['groups'];
	} elseif ( 1 !== (int) $group['active'] ) {
		Groups::update( (string) $group['public_id'], array( 'active' => true ) );
		++$counts['restored'];
	}
	$group_ids[ $label ] = (int) $group['id'];

	// Both accounts work congregation-wide, which the plugin models as a scope on every group.
	foreach ( array( $seeder_id, $reviewer_id ) as $user_id ) {
		$scoped = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND group_id = %d AND revoked_at IS NULL', $scopes_table, $user_id, (int) $group['id'] ) );
		if ( 0 === $scoped ) {
			Groups::assign_overseer( (string) $group['public_id'], $user_id );
		}
	}
}
// Scope changes take effect on the next signed-in request.
$sign_in( $seeder_id );

// Congregation name shown in the app header.
if ( Congregation_Profile::congregation_name() !== $congregation ) {
	Settings::put( array( 'congregationName' => $congregation ) );
}

// The reviewer login is a Coordinator, so a reviewer can switch the privacy
// notice on (Congregation Assistant > Privacy Notice). The next reviewer would
// then meet a screen the Play "App access" text does not describe, in place of
// the Overview. It is switched off again here; its text and the records of who
// read it stay. A plugin from before 0.1.239 has no notice.
$notice_switched_off = false;
$notice_left_on      = '';
if ( class_exists( Privacy_Notice::class ) ) {
	try {
		$notice_now = Privacy_Notice::console()['notice'];
		if ( true === $notice_now['enabled'] ) {
			Privacy_Notice::save(
				array(
					'enabled'          => false,
					'text'             => $notice_now['text'],
					'buttonLabel'      => $notice_now['buttonLabel'],
					'askAgain'         => false,
					'expectedRevision' => $notice_now['revision'],
				)
			);
			$notice_switched_off = true;
		}
	} catch ( Domain_Error $notice_error ) {
		// For one, a group a reviewer added that the seeder does not look after.
		$notice_left_on = $notice_error->getMessage();
	}
}

// The Kingdom Hall is shared with a second, fictional congregation, so a reviewer
// sees the cleaning rota with more than one congregation. Its name is kept if a
// reviewer renamed it; it is added again if they removed it.
$hall_listed = Hall_Duties::congregations();
if ( ! in_array( $hall_neighbour, array_column( $hall_listed, 'name' ), true ) && count( $hall_listed ) < Congregation_Profile::MAX_HALL_CONGREGATIONS ) {
	Settings::put(
		array(
			'hallCongregations' => array_merge(
				$hall_listed,
				array(
					array(
						'id'   => null,
						'name' => $hall_neighbour,
					),
				)
			),
		)
	);
	$hall_listed = Hall_Duties::congregations();
}
$hall_neighbour_id = null;
foreach ( $hall_listed as $hall_entry ) {
	if ( $hall_neighbour === $hall_entry['name'] ) {
		$hall_neighbour_id = (int) $hall_entry['id'];
	}
}

// People, matched by name so a reviewer's edits never duplicate them. A demo
// person who was switched off or given a departure date is restored, so the
// featured publisher can always be paired.
$people = array();
foreach ( $roster as $label => $members ) {
	foreach ( $members as [ $first, $last, $kind ] ) {
		[ $gender, $rating, $approvals ] = $profiles[ $kind ];
		$person                          = $wpdb->get_row( $wpdb->prepare( 'SELECT id, active, leave_date FROM %i WHERE first_name = %s AND last_name = %s ORDER BY created_at LIMIT 1', $participants_table, $first, $last ), ARRAY_A );
		if ( null === $person ) {
			$created = Participants::create(
				array(
					'groupId'   => $group_ids[ $label ],
					'firstName' => $first,
					'lastName'  => $last,
					'gender'    => $gender,
					'rating'    => $rating,
				) + $approvals
			);
			$person  = array( 'id' => (string) $created['id'] );
			++$counts['participants'];
		} elseif ( 1 !== (int) $person['active'] || null !== $person['leave_date'] ) {
			Participants::update(
				(string) $person['id'],
				array(
					'active'    => true,
					'leaveDate' => null,
				)
			);
			++$counts['restored'];
		}
		$people[ $first . ' ' . $last ] = (string) $person['id'];
	}
}
$featured_id = $people[ $featured ];

// Official outlines, a few linked to the fictional elders and ministerial servants,
// three visiting speakers, and one away talk. Repeated runs do not replace outlines
// a reviewer has already assigned.
Public_Talk_Outline_Seed::seed();
$demo_outlines    = array_values( Public_Talk_Outlines::active_by_number() );
$demo_outline_ids = array_map( static fn( array $outline ): string => $outline['id'], $demo_outlines );
$demo_index       = 0;
foreach ( $roster as $members ) {
	foreach ( $members as [ $first, $last, $kind ] ) {
		if ( ! in_array( $kind, array( 'E', 'S' ), true ) ) {
			continue;
		}
		$speaker_id = $people[ $first . ' ' . $last ];
		if ( array() !== Public_Talk_Outlines::participant_outline_ids( $speaker_id ) || array() === $demo_outline_ids ) {
			continue;
		}
		$slice = array();
		for ( $pick = 0; $pick < 4; $pick++ ) {
			$slice[] = $demo_outline_ids[ ( $demo_index + $pick * 11 ) % count( $demo_outline_ids ) ];
		}
		Public_Talk_Outlines::save_speaker(
			$speaker_id,
			array(
				'approved'   => true,
				'outlineIds' => $slice,
			)
		);
		++$demo_index;
	}
}
if ( array() === Public_Talk_Outlines::bundle()['visitingSpeakers'] && array() !== $demo_outline_ids ) {
	foreach ( $visiting as $offset => [ $visitor_name, $visitor_congregation ] ) {
		Public_Talk_Outlines::create_visiting(
			array(
				'name'         => $visitor_name,
				'congregation' => $visitor_congregation,
				'contact'      => '',
				'outlineIds'   => array( $demo_outline_ids[ ( $offset * 17 ) % max( 1, count( $demo_outline_ids ) ) ] ),
			)
		);
	}
}
if ( array() === Public_Talk_Away::list() && isset( $people['Marcus Bennett'] ) && array() !== $demo_outline_ids ) {
	$away_on = current_datetime()->modify( 'next Sunday' )->format( 'Y-m-d' );
	try {
		Public_Talk_Away::create(
			array(
				'date'          => $away_on,
				'participantId' => $people['Marcus Bennett'],
				'outlineId'     => $demo_outline_ids[0],
				'destination'   => 'Hillside Demo Congregation',
				'notes'         => 'Demo weekend away.',
			)
		);
	} catch ( Domain_Error $away_conflict ) {
		// A local duty on that Sunday is left as it is.
		unset( $away_conflict );
	}
}

// The regular Watchtower conductor: the last elder of the list. A later run leaves
// whoever is chosen by then, also nobody.
if ( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Installer::table( 'watchtower_conductors' ) ) ) ) {
	$demo_elders = array();
	foreach ( $roster as $members ) {
		foreach ( $members as [ $first, $last, $kind ] ) {
			if ( 'E' === $kind ) {
				$demo_elders[] = $people[ $first . ' ' . $last ];
			}
		}
	}
	Watchtower_Conductors::save_regular(
		array(
			'participantId' => end( $demo_elders ),
			// He may already be the chairman of a talk from an earlier run.
			'allowNeeded'   => true,
		)
	);
}

// Midweek meetings: this week through $weeks_ahead weeks, in the Meeting Workbook layout the
// importer understands, with invented headings. Weeks whose meeting has already passed are
// left as they are: the plugin refuses to auto-fill a past meeting.
$today      = current_datetime()->setTime( 0, 0 );
$today_iso  = $today->format( 'Y-m-d' );
$monday     = $today->modify( '-' . ( (int) $today->format( 'N' ) - 1 ) . ' days' );
$talk_dates = array_fill_keys( array_map( static fn( array $talk ): string => (string) ( $talk['date'] ?? '' ), Public_Talks::list() ), true );
$upcoming   = array();
// Week IDs by label, loaded once per month. Each label is looked up once, so a
// week created in this run never needs to be added.
$month_weeks = array();
// The months these weeks belong to, and how many weeks from now the first one of each is.
$plan_months = array();
for ( $index = 0; $index < $weeks_ahead; ++$index ) {
	$start  = $monday->modify( '+' . ( 7 * $index ) . ' days' );
	$end    = $start->modify( '+6 days' );
	$serial = (int) floor( $start->getTimestamp() / WEEK_IN_SECONDS );
	$dates  = Congregation_Profile::week_dates( $start->format( 'Y-m-d' ) );
	$label  = $start->format( 'n' ) === $end->format( 'n' )
		? sprintf( '%s %d-%d', strtoupper( $start->format( 'F' ) ), (int) $start->format( 'j' ), (int) $end->format( 'j' ) )
		: sprintf( '%s %d–%s %d', strtoupper( $start->format( 'F' ) ), (int) $start->format( 'j' ), strtoupper( $end->format( 'F' ) ), (int) $end->format( 'j' ) );
	$future = $dates['meeting'] >= $today_iso;

	$plan_months += array( $start->format( 'Y-m' ) => $index );

	$month_key = $start->format( 'Y-n' );
	if ( ! isset( $month_weeks[ $month_key ] ) ) {
		$month_weeks[ $month_key ] = array();
		foreach ( Schedule::weeks( (int) $start->format( 'n' ), (int) $start->format( 'Y' ) ) as $existing_week ) {
			$month_weeks[ $month_key ][ strtoupper( (string) ( $existing_week['weekDate'] ?? '' ) ) ] = (string) $existing_week['id'];
		}
	}
	$week_id = $month_weeks[ $month_key ][ $label ] ?? '';
	if ( '' === $week_id ) {
		$chapter = 1 + ( ( $serial * 3 ) % 28 );
		$songs   = array( 1 + ( $serial * 7 ) % 150, 1 + ( $serial * 11 + 40 ) % 150, 1 + ( $serial * 13 + 80 ) % 150 );
		$text    = implode(
			"\n",
			array(
				$label,
				sprintf( 'PROVERBS %d-%d', $chapter, $chapter + 2 ),
				sprintf( 'Song %d and Prayer', $songs[0] ),
				"TREASURES FROM GOD'S WORD",
				'1. ' . $treasures_titles[ $serial % count( $treasures_titles ) ] . ' (10 min.)',
				'2. Spiritual Gems (10 min.)',
				'3. Bible Reading (4 min.)',
				'APPLY YOURSELF TO THE FIELD MINISTRY',
				'4. Starting a Conversation (3 min.)',
				'5. Following Up (4 min.)',
				0 === $serial % 2 ? '6. Making Disciples (5 min.)' : '6. Explaining Your Beliefs — Talk (5 min.)',
				'LIVING AS CHRISTIANS',
				sprintf( 'Song %d', $songs[1] ),
				'7. ' . $living_titles[ $serial % count( $living_titles ) ] . ' (15 min.)',
				'8. Congregation Bible Study (30 min.)',
				'Concluding Comments (3 min.)',
				sprintf( 'Song %d and Prayer', $songs[2] ),
			)
		);
		$parsed  = Workbook_Parser::parse_text( $text );
		if ( 1 !== count( $parsed ) ) {
			$fail( "the generated $label week could not be parsed." );
		}
		$created = Schedule::create_week(
			array(
				'weekDate'     => $parsed[0]['weekDate'],
				'bibleReading' => $parsed[0]['bibleReading'],
				'month'        => (int) $start->format( 'n' ),
				'year'         => (int) $start->format( 'Y' ),
			)
		);
		$week_id = (string) $created['id'];
		// A week is built completely or not at all, so a later run never skips a half-built week.
		try {
			foreach ( $parsed[0]['parts'] as $part ) {
				Schedule::create_part( array( 'meetingWeekId' => $week_id ) + $part );
			}
		} catch ( Throwable $failure ) {
			Schedule::delete_week( $week_id );
			throw $failure;
		}
		++$counts['weeks'];
	}
	if ( $future ) {
		// The parity comes from the week itself, so every other week is the featured
		// publisher's whichever run creates it.
		$upcoming[ $week_id ] = array(
			'label'    => $label,
			'featured' => 0 === $serial % 2,
		);
	}

	// Weekend public talk: local speakers and visiting speakers in turn, with the
	// chairman and reader chosen from the plugin's own eligible candidates.
	$talk_date = $dates['weekend'];
	if ( $talk_date >= $today_iso && ! isset( $talk_dates[ $talk_date ] ) ) {
		$candidates = Public_Talks::assignment_candidates( $talk_date );
		// The Watchtower conductor is neither the chairman nor the reader that day.
		$conductor_id = (string) ( Watchtower_Conductors::for_dates( array( $talk_date ), true, true )[ $talk_date ]['participantId'] ?? '' );
		$pick         = static function ( array $options, array $taken ) use ( $serial ): string {
			$ids = array_values( array_diff( array_column( $options, 'id' ), $taken ) );
			return array() === $ids ? '' : (string) $ids[ $serial % count( $ids ) ];
		};
		$talk         = array(
			'date'  => $talk_date,
			'title' => $talk_titles[ $serial % count( $talk_titles ) ],
		);
		$speaker_id   = 0 === $serial % 2 ? $pick( $candidates['localSpeakers'], array() ) : '';
		if ( '' !== $speaker_id ) {
			$talk += array(
				'isLocal'              => true,
				'speakerParticipantId' => $speaker_id,
			);
		} else {
			[ $speaker, $from ] = $visiting[ $serial % count( $visiting ) ];
			$talk              += array(
				'isLocal'             => false,
				'speakerName'         => $speaker,
				'speakerCongregation' => $from,
			);
		}
		$chairman_id = $pick( $candidates['sundayChairmen'], array( $speaker_id, $conductor_id ) );
		$reader_id   = $pick( $candidates['watchtowerReaders'], array( $speaker_id, $chairman_id, $conductor_id ) );
		if ( '' !== $chairman_id ) {
			$talk['chairmanParticipantId'] = $chairman_id;
		}
		if ( '' !== $reader_id ) {
			$talk['watchtowerReaderParticipantId'] = $reader_id;
		}
		if ( '' === $chairman_id || '' === $reader_id ) {
			WP_CLI::warning( "$talk_date: no eligible chairman or reader was free for the weekend talk." );
		}
		Public_Talks::create( $talk );
		$talk_dates[ $talk_date ] = true;
		++$counts['talks'];
	}
}

// The featured publisher has the Bible reading every other upcoming week, so a phone
// paired as them always has its own assignments. A reading someone else was given is
// handed back. All of these are set before any auto-fill: auto-fill would otherwise
// give the empty slots to others, or give the featured publisher the reading in the
// week before one of theirs, which the plugin's spacing rules then refuse.
foreach ( $upcoming as $week_id => $week_info ) {
	if ( ! $week_info['featured'] ) {
		continue;
	}
	foreach ( Schedule::week( (string) $week_id )['parts'] ?? array() as $week_part ) {
		if ( 'bibleReading' !== ( $week_part['partType'] ?? null ) ) {
			continue;
		}
		$holder = null;
		foreach ( $week_part['assignments'] ?? array() as $assignment ) {
			if ( 'student' === ( $assignment['role'] ?? null ) ) {
				$holder = (string) $assignment['participantId'];
			}
		}
		if ( $featured_id === $holder ) {
			continue;
		}
		try {
			Schedule::set_assignment_slot(
				array(
					'meetingPartId' => (string) $week_part['id'],
					'role'          => 'student',
					'participantId' => $featured_id,
				)
			);
			++$counts['assignments'];
		} catch ( Domain_Error $refusal ) {
			WP_CLI::warning( $week_info['label'] . ": $featured could not take the Bible reading (" . $refusal->getMessage() . ').' );
		}
	}
}

// Every empty upcoming slot, then attendants, sound, platform and microphones.
foreach ( array_keys( $upcoming ) as $week_id ) {
	$result                 = Schedule::auto_assign( (string) $week_id );
	$counts['assignments'] += (int) ( $result['assigned'] ?? 0 );
}
if ( array() !== $upcoming ) {
	$support            = Support_Roster::auto_assign( array_map( 'strval', array_keys( $upcoming ) ) );
	$counts['support'] += (int) ( $support['assigned'] ?? 0 );
}
// Names wait until their month is published, and what auto-fill chose waits every time, so each
// run publishes the months it fills, in all four schedules: also the field service schedule, which
// it leaves empty, so a name a reviewer puts there is seen at once. The roster of a month that is
// six weeks off or more stays a draft, for a reviewer who wants to see one. A plugin from before
// 0.1.329 has no drafts.
if ( class_exists( Schedule_Drafts::class ) ) {
	foreach ( $plan_months as $plan_month => $plan_weeks_off ) {
		foreach ( array_keys( Schedule_Drafts::CAPABILITIES ) as $plan_kind ) {
			if ( Schedule_Drafts::SUPPORT === $plan_kind && $plan_weeks_off >= 6 ) {
				continue;
			}
			try {
				$plan_draft = Schedule_Drafts::detail( $plan_kind, $plan_month );
				if ( 0 < $plan_draft['waiting'] ) {
					Schedule_Drafts::publish(
						array(
							'kind'          => $plan_kind,
							'month'         => $plan_month,
							'expectedToken' => $plan_draft['stateToken'],
						)
					);
				} elseif ( true === $plan_draft['published'] ) {
					continue;
				} else {
					// Publish refuses a month in which nobody waits, so an empty one is marked here.
					$plan_now = gmdate( 'Y-m-d H:i:s' );
					if ( false === $wpdb->query(
						$wpdb->prepare(
							'INSERT INTO %i (kind,month,published_at,published_by,created_at,updated_at) VALUES (%s,%s,%s,%d,%s,%s) ON DUPLICATE KEY UPDATE published_at=COALESCE(published_at,VALUES(published_at)),published_by=COALESCE(published_by,VALUES(published_by)),updated_at=VALUES(updated_at)',
							Installer::table( 'schedule_publications' ),
							$plan_kind,
							$plan_month,
							$plan_now,
							$seeder_id,
							$plan_now,
							$plan_now
						)
					) ) {
						$fail( "the $plan_kind schedule of $plan_month could not be marked as published." );
					}
				}
				++$counts['published'];
			} catch ( Domain_Error $refusal ) {
				// For one, a month a reviewer put in the archive.
				WP_CLI::warning( "The $plan_kind schedule of $plan_month stays a draft (" . $refusal->getMessage() . ').' );
			}
		}
	}
}
// Hall cleaning and gardening for the next weeks: the featured publisher's group
// (North) cleans this week, so its Overview says so, and the groups take turns
// with the neighbouring congregation. Only unplanned duties are filled, so a
// reviewer's own changes stay.
if ( null !== $hall_neighbour_id ) {
	$hall_from     = Hall_Duties::week_start( Hall_Duties::today() )->format( 'Y-m-d' );
	$hall_turn     = array( 'congregationId' => $hall_neighbour_id );
	$hall_patterns = array(
		'cleaning'  => array( $group_ids['North'], $hall_turn, $group_ids['Central'], $hall_turn, $group_ids['South'], $hall_turn ),
		'gardening' => array( $group_ids['Central'], $hall_turn, $group_ids['South'], $hall_turn, $group_ids['North'], $hall_turn ),
	);
	foreach ( $hall_patterns as $hall_duty => $hall_pattern ) {
		$counts['hall'] += Hall_Duties::fill(
			array(
				'from'    => $hall_from,
				'weeks'   => $hall_weeks,
				'duties'  => array( $hall_duty ),
				'pattern' => $hall_pattern,
			)
		);
	}
} else {
	WP_CLI::warning( "$hall_neighbour could not be listed at the hall: four other congregations are listed already." );
}
// Public witnessing: two places with a weekly shift and a few approved people, made once so a
// reviewer's own changes stay. Every run books one person on each coming date nobody has yet; the
// featured publisher is approved and never booked, so a reviewer can book a place on the phone.
$witnessing_people = array( $featured, 'Mei Watanabe', 'Elijah Brooks', 'Naomi Lindqvist' );
if ( array() === Public_Witnessing::bundle()['locations'] ) {
	foreach ( $witnessing_people as $witnessing_name ) {
		Participants::update( $people[ $witnessing_name ], array( 'isApprovedPublicWitnessing' => true ) );
	}
	foreach (
		array(
			array( 'Station Square', '1 Station Road', 2, '09:30', '11:00', 3 ),
			array( 'Market Hall', '20 Market Street', 6, '10:00', '12:00', 2 ),
		) as [ $witnessing_place, $witnessing_address, $witnessing_weekday, $witnessing_start, $witnessing_end, $witnessing_places ]
	) {
		$witnessing_location = Public_Witnessing::create_location(
			array(
				'name'    => $witnessing_place,
				'address' => $witnessing_address,
			)
		);
		Public_Witnessing::create_shift(
			array(
				'locationId' => $witnessing_location['id'],
				'recurrence' => 'weekly',
				'weekday'    => $witnessing_weekday,
				'startTime'  => $witnessing_start,
				'endTime'    => $witnessing_end,
				'capacity'   => $witnessing_places,
			)
		);
	}
}
foreach ( Public_Witnessing::bundle()['dates'] as $witnessing_index => $witnessing_date ) {
	if ( array() !== $witnessing_date['people'] || $witnessing_date['cancelled'] || $witnessing_date['started'] ) {
		continue;
	}
	try {
		Public_Witnessing::assign(
			$witnessing_date['id'],
			array(
				'date'          => $witnessing_date['date'],
				'participantId' => $people[ $witnessing_people[ 1 + $witnessing_index % 3 ] ],
			)
		);
		++$counts['witnessing'];
	} catch ( Domain_Error ) {
		continue; // Away or no longer approved, or a shift a reviewer added for one group.
	}
}
// Last month's field service reports, only while that month has none, so what a reviewer enters
// stays. Four people are left without one: the featured publisher, who then has a report to
// send, and three others the administrator's Overview lists as missing. The featured publisher
// does not count in the check: the app can send a month's report early, and one report a
// reviewer sent must not leave everybody else without one.
$report_month   = new DateTimeImmutable( 'first day of last month', wp_timezone() );
$report_period  = array(
	'month' => (int) $report_month->format( 'n' ),
	'year'  => (int) $report_month->format( 'Y' ),
);
$without_report = array( $featured, 'Leo Fischer', 'Noah Adeyemi', 'Zoe Hart' );
if ( array() === Field_Service::reports_for( array_values( array_diff( $people, array( $featured_id ) ) ), array( $report_period ) ) ) {
	$reports = array();
	foreach ( $roster as $members ) {
		foreach ( $members as $index => [ $first, $last ] ) {
			if ( in_array( "$first $last", $without_report, true ) ) {
				continue;
			}
			$reports[] = array(
				'participantId' => $people[ "$first $last" ],
				'ministry'      => true,
				'bibleStudies'  => 0 === $index % 3 ? 1 : 0,
				'hours'         => null,
				'pioneerAux'    => false,
				'remarks'       => '',
			);
		}
	}
	try {
		$counts['reports'] = Field_Service::put( $report_period['month'], $report_period['year'], $reports )['saved'];
	} catch ( Domain_Error ) {
		$counts['reports'] = 0; // A reviewer gave someone a joining or leaving date.
	}
}
// The notice board: three notices for everyone, only when none is showing, so what a reviewer
// posted or changed stays. They end after a year, and the next run then posts them again.
if ( array() === Announcements::active() ) {
	foreach (
		array(
			array( 'New time for the midweek meeting', 'schedules', 'From next month the midweek meeting starts at 19:00. The weekend meeting stays at 09:30.', true ),
			array( 'Big clean of the Kingdom Hall', 'general', 'All groups are welcome on the last Saturday of the month, from 08:00. Please bring gloves. Tea and sandwiches at 10:30.', false ),
			array( 'Field service reports', 'field_service', "Please send your report in the app by the 6th of each month.\nIf you need help, speak to your group overseer.", false ),
		) as [ $notice_title, $notice_category, $notice_body, $notice_pinned ]
	) {
		Announcements::send(
			wp_get_current_user(),
			$notice_body,
			array(
				'title'        => $notice_title,
				'category'     => $notice_category,
				'isPinned'     => $notice_pinned,
				'expiryDays'   => Announcements::MAX_LIFETIME_DAYS,
				'requireTitle' => true,
			)
		);
		++$counts['notices'];
	}
}
wp_set_current_user( 0 );

WP_CLI::success(
	sprintf(
		'Demo site ready. Created %d groups, %d people, %d weeks and %d weekend talks; restored %d; filled %d meeting and %d support slots, %d hall duties and %d public witnessing shifts; published %d schedule months; entered %d reports; posted %d notices.',
		$counts['groups'],
		$counts['participants'],
		$counts['weeks'],
		$counts['talks'],
		$counts['restored'],
		$counts['assignments'],
		$counts['support'],
		$counts['hall'],
		$counts['witnessing'],
		$counts['published'],
		$counts['reports'],
		$counts['notices']
	)
);
if ( $notice_switched_off ) {
	WP_CLI::warning( 'The privacy notice had been switched on (by a reviewer, most likely). It is off again; its text and read records were kept.' );
}
if ( '' !== $notice_left_on ) {
	WP_CLI::warning( "The privacy notice could not be checked or switched off ($notice_left_on). Switch it off under Congregation Assistant > Privacy Notice before a reviewer pairs." );
}
WP_CLI::line( sprintf( 'Reviewer login: %s (Coordinator). Featured publisher for a participant pairing: %s.', $reviewer_login, $featured ) );
if ( $reviewer_is_new && '' === $reviewer_secret ) {
	WP_CLI::warning( "No CLM_DEMO_REVIEWER_PASSWORD was given, so $reviewer_login has a random password. Run again with one before sending it to a reviewer." );
}
