<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Every file that reads or writes names of the schedules has been looked at
 * with drafts in mind.
 *
 * A name that waits to be published (Domain\Schedule_Drafts) is for whoever
 * plans a schedule and for nobody else. A new reader fails this test. Before
 * you add it to a list here, find out who gets what it reads:
 *
 * - A publisher, or a message to one: leave out rows with is_draft, and the
 *   names of a talk in its draft_roles.
 * - Whoever plans a schedule: give the name, and mark it as a draft.
 * - A check for clashes, history or a clean-up: every name counts, waiting or
 *   not. Make sure that what it says to a publisher does not give one away.
 */
final class ScheduleDraftsCensusTest extends TestCase {
	/** The tables with names that can wait. A host waits with the talk's draft_roles. */
	private const NAMES = array( 'assignments', 'support_assignments', 'service_schedule_assignments', 'public_talks', 'watchtower_conductors', 'public_talk_hosts' );

	private const PLANNERS = 'planners only';
	private const ALL      = 'counts every name on purpose';

	/**
	 * Files of which something reaches a publisher, by function. A function
	 * that filters waiting names says where and with what: `function: code`.
	 */
	private const REACH_PUBLISHERS = array(
		'includes/Domain/Assignment_Notices.php'      => array(
			'own_part'          => 'own_part: is_draft',
			'rows_by_id'        => self::PLANNERS,
			'holder_rows_by_id' => self::PLANNERS,
		),
		'includes/Domain/Away_Self_Service.php'       => array(
			'clashes' => 'clashes: is_draft = 0',
		),
		'includes/Domain/Public_Talk_Hospitality.php' => array(
			'hosts'                  => 'hosts_by_talk: role_waits',
			'offer_settings'         => 'states: role_waits',
			'state_for_talk'         => 'states: role_waits',
			'save_offer'             => 'save_offer: role_waits',
			'withdraw'               => 'withdraw: role_waits',
			'lock_talk'              => 'withdraw: role_waits',
			'assign'                 => self::PLANNERS,
			'assign_in_transaction'  => self::PLANNERS,
			'clear'                  => self::PLANNERS,
			'clear_in_transaction'   => self::PLANNERS,
			'host_participant_id'    => self::PLANNERS,
			'delete_for_participant' => self::ALL,
			'release_for_talk'       => self::ALL,
			'purge_retention'        => self::ALL,
		),
		'includes/Domain/Watchtower_Conductors.php'   => array(
			'week_rows'                 => 'for_dates: is_draft',
			'talk_duties'               => 'talk_duties: role_waits',
			'planned_dates'             => 'planned_dates: is_hidden_from_publishers',
			// The regular conductor is a setting, and never a draft.
			'regular_rows'              => self::ALL,
			'save_regular_locked'       => self::PLANNERS,
			'choose_in_transaction'     => self::PLANNERS,
			'publish_drafts'            => self::PLANNERS,
			'waiting_rows'              => self::PLANNERS,
			'chosen_not_held'           => 'chosen_not_held: is_draft',
			'local_speakers'            => self::PLANNERS,
			'duties_from'               => self::ALL,
			'duty_dates_without_choice' => self::ALL,
			'release'                   => self::ALL,
		),
		'includes/Domain/Weekend_Meetings.php'        => array(
			'overseer_talks' => 'overseer_talks: role_waits',
		),
		'includes/Jobs.php'                           => array(
			'send_due_talk_reminders' => 'due_talks: draft_roles',
			// Marks a message that was sent.
			'finish_message'          => self::ALL,
			// Only asks whether the table is there.
			'run_daily'               => self::ALL,
		),
		'includes/Mobile.php'                         => array(
			'schedule'                     => 'schedule: published_rows',
			'service_schedule'             => 'service_schedule: published_rows',
			'public_talk_schedule'         => 'public_talk_schedule: is_hidden_from_publishers',
			'self_meeting_assignment_rows' => 'self_meeting_assignment_rows: published_rows',
			'self_support_assignment_rows' => 'self_support_assignment_rows: published_rows',
			'assert_public_talk_date_free' => self::PLANNERS,
		),
		'includes/Web_Push.php'                       => array(
			'upcoming_assigned_participants' => 'upcoming_assigned_participants: is_draft = 0',
		),
	);

	/** The other files: nothing in them answers a publisher or writes to one. */
	private const REST = array(
		'includes/Domain/Analysis.php'             => 'counts every name on purpose: meeting parts up to today, for whoever has the WordPress console',
		'includes/Domain/Events.php'               => 'counts every name on purpose: which weeks have names or a talk when an event changes; it names nobody',
		'includes/Domain/Groups.php'               => 'counts every name on purpose: rows that move when two groups become one',
		'includes/Domain/Participants.php'         => 'counts every name on purpose: a waiting duty too is in the way of leaving, moving group and deleting',
		'includes/Domain/Public_Talk_Autofill.php' => 'planners only: whom to choose, so that nobody gets two duties',
		'includes/Domain/Public_Talk_Away.php'     => 'planners only: whether an away speaker has a duty here that day',
		'includes/Domain/Public_Talk_Import.php'   => 'planners only: the talks a file is compared with',
		'includes/Domain/Public_Talk_Outlines.php' => 'planners only: when each outline is given',
		'includes/Domain/Public_Talks.php'         => 'planners only: phones and the web app get mobile_projection(), which filters waiting names',
		'includes/Domain/Schedule.php'             => 'planners only: notices leave out waiting names',
		'includes/Domain/Schedule_Drafts.php'      => 'counts every name on purpose: the upgrade marks the months that have names',
		'includes/Domain/Service_Schedule.php'     => 'planners only: notices leave out waiting names',
		'includes/Domain/Settings.php'             => 'counts every name on purpose: whether a meeting day, a role or a classroom is in use',
		'includes/Domain/Support_Digests.php'      => 'planners only: the digest says that a name is a draft',
		'includes/Domain/Support_Roster.php'       => 'planners only: notices leave out waiting names',
		'includes/Exports.php'                     => 'planners only: the page says that it is a draft',
		'includes/Import_Export.php'               => 'counts every name on purpose: the import by an administrator',
		'includes/Migration_Export.php'            => 'counts every name on purpose: encrypted migration export for administrators with manage_security',
		'includes/Migration_Import.php'            => 'counts every name on purpose: encrypted migration import for administrators with manage_security',
		'includes/Private_Media.php'               => 'counts every name on purpose: the media of a talk, for its speaker and whoever plans the talks',
		'includes/Public_Forms.php'                => 'counts every name on purpose: a speaker who was sent the link of his own talk',
		'includes/Rest/Oversight.php'              => 'planners only: a number of talks',
		'includes/Schedule_Export.php'             => 'planners only: the page says that it is a draft',
		'src/Installer.php'                        => 'counts every name on purpose: the tables themselves and their upgrades',
	);

	public function test_every_file_with_names_of_the_schedules_is_in_the_census(): void {
		$found = array_keys( self::census() );
		$known = array_merge( array_keys( self::REACH_PUBLISHERS ), array_keys( self::REST ) );
		sort( $known );
		self::assertSame( array(), array_values( array_diff( $found, $known ) ), 'These files name a table with names that can wait to be published. Read the note at the top of this test, then add them.' );
		self::assertSame( array(), array_values( array_diff( $known, $found ) ), 'These files no longer name such a table. Take them out of the census.' );
		self::assertSame( $known, array_values( array_unique( $known ) ), 'A file is in one list.' );
	}

	public function test_every_reader_in_a_file_that_reaches_publishers_is_in_the_census(): void {
		$census = self::census();
		foreach ( self::REACH_PUBLISHERS as $file => $functions ) {
			$found = array_keys( $census[ $file ] ?? array() );
			$known = array_keys( $functions );
			self::assertSame( array(), array_values( array_diff( $found, $known ) ), $file . ' has a new reader of names that can wait to be published. Read the note at the top of this test, then add it.' );
			self::assertSame( array(), array_values( array_diff( $known, $found ) ), $file . ' no longer has these readers. Take them out of the census.' );
		}
	}

	public function test_what_reaches_publishers_filters_the_waiting_names(): void {
		foreach ( self::REACH_PUBLISHERS as $file => $functions ) {
			$bodies = self::functions( $file );
			foreach ( $functions as $function => $why ) {
				if ( in_array( $why, array( self::PLANNERS, self::ALL ), true ) ) {
					continue;
				}
				list( $where, $code ) = explode( ': ', $why, 2 );
				self::assertStringContainsString( $code, $bodies[ $where ] ?? '', sprintf( '%s() in %s relies on %s() to leave out waiting names.', $function, $file, $where ) );
			}
		}
		// What the talks of phones and the web app go through.
		$talks = self::functions( 'includes/Domain/Public_Talks.php' );
		self::assertStringContainsString( '$with_drafts', $talks['mobile_projection'] ?? '' );
		self::assertStringContainsString( 'draft_roles', $talks['role_waits'] ?? '' );
	}

	public function test_every_file_in_the_census_says_why_it_is_safe(): void {
		foreach ( self::REST as $file => $why ) {
			self::assertMatchesRegularExpression( '/\A(?:planners only|counts every name on purpose): \S/', $why, $file );
		}
	}

	public function test_the_collector_finds_each_way_to_name_a_table(): void {
		$code = <<<'PHP'
			<?php
			abstract class Sample {
				const TAB = 'assignments';
				abstract function without_a_body();
				function name_call() { return Tables::name( 'assignments' ); }
				function table_call() { return $this->table( 'public_talks' ); }
				function in_a_list() { return array( array( 'support_assignments', 'participant_id' ) ); }
				function prefixed() { return $wpdb->prefix . 'clm_public_talks'; }
				function in_sql() { return "SELECT id FROM {$wpdb->prefix}clm_assignments WHERE id = %s"; }
				function closure() { return static fn() => array_map( static function () { return Tables::name( 'public_talk_hosts' ); }, array() ); }
				function a_word() { return array( 'assignments' => 1, 'tab' => 'assignments' ); }
				function other_table() { return Tables::name( 'territory_assignments' ); }
				/** Tables::name( 'public_talks' ) in a comment. */
				function comment() { return null; }
			}
			PHP;
		self::assertSame(
			array( 'name_call', 'table_call', 'in_a_list', 'prefixed', 'in_sql', 'closure' ),
			array_keys( self::readers( self::parse( $code ) ) )
		);
	}

	/**
	 * The functions that name one of the tables, by file.
	 *
	 * @return array<string,array<string,list<string>>> File => function => tables.
	 */
	private static function census(): array {
		static $census = null;
		if ( null !== $census ) {
			return $census;
		}
		$census = array();
		$root   = dirname( __DIR__ ) . '/';
		foreach ( array( 'includes', 'src' ) as $folder ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . $folder, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( 'php' !== $file->getExtension() ) {
					continue;
				}
				$readers = self::readers( self::parse( (string) file_get_contents( $file->getPathname() ) ) );
				if ( array() !== $readers ) {
					$census[ substr( $file->getPathname(), strlen( $root ) ) ] = $readers;
				}
			}
		}
		ksort( $census );
		return $census;
	}

	/**
	 * Which functions name one of the tables, and which. 'assignments' is an
	 * ordinary word too, so it counts only where it is asked for as a table.
	 *
	 * @param array<string,list<\PhpToken>> $functions parse().
	 * @return array<string,list<string>>
	 */
	private static function readers( array $functions ): array {
		$readers = array();
		$prefix  = '/\bclm_(' . implode( '|', self::NAMES ) . ')\b/';
		foreach ( $functions as $function => $tokens ) {
			foreach ( $tokens as $index => $token ) {
				if ( ! $token->is( array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ) ) ) {
					continue;
				}
				$value = trim( $token->text, '\'"' );
				$asked = $index > 1 && '(' === $tokens[ $index - 1 ]->text && in_array( $tokens[ $index - 2 ]->text, array( 'name', 'table' ), true );
				if ( in_array( $value, self::NAMES, true ) && ( 'assignments' !== $value || $asked ) ) {
					$readers[ $function ][] = $value;
				} elseif ( 1 === preg_match( $prefix, $value, $match ) ) {
					$readers[ $function ][] = $match[1];
				}
			}
		}
		return $readers;
	}

	/**
	 * The code of each function of one file, without comments.
	 *
	 * @return array<string,string>
	 */
	private static function functions( string $file ): array {
		return array_map(
			static fn( array $tokens ): string => implode( ' ', array_map( static fn( \PhpToken $token ): string => $token->text, $tokens ) ),
			self::parse( (string) file_get_contents( dirname( __DIR__ ) . '/' . $file ) )
		);
	}

	/**
	 * The tokens of each named function, without comments and spaces. What is
	 * outside them, as a constant is, is filed under an empty name.
	 *
	 * @return array<string,list<\PhpToken>>
	 */
	private static function parse( string $code ): array {
		$tokens    = array_values( array_filter( \PhpToken::tokenize( $code ), static fn( \PhpToken $token ): bool => ! $token->isIgnorable() ) );
		$functions = array();
		$function  = '';
		$depth     = 0;
		$ends_at   = 0;
		foreach ( $tokens as $index => $token ) {
			// A closure in a function belongs to it, and has no name.
			if ( '' === $function && $token->is( T_FUNCTION ) && $tokens[ $index + 1 ]->is( T_STRING ) ) {
				$function = $tokens[ $index + 1 ]->text;
				$ends_at  = $depth;
			}
			$functions[ $function ][] = $token;
			if ( '{' === $token->text || $token->is( array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ) ) ) {
				++$depth;
			} elseif ( '}' === $token->text ) {
				--$depth;
			}
			// It ends with its closing brace, or without a body at the semicolon.
			if ( in_array( $token->text, array( '}', ';' ), true ) && $depth === $ends_at ) {
				$function = '';
			}
		}
		return $functions;
	}
}
