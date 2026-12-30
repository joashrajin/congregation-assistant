<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Android app rejects any server answer whose text is longer than its own limit and then
 * shows a "response invalid" or recovery banner. Its holder/family/report-name limits were 160
 * while the columns behind them hold 190 and 201 characters, so a long but valid name would
 * have broken the whole screen. This ties each Android text limit to the database column (or
 * input rule) that feeds it, and fails when a new Android limit has no such tie.
 */
final class ServerColumnLimitsContractTest extends TestCase {
	private string $installer;
	private string $kotlin;

	protected function setUp(): void {
		$this->installer = (string) file_get_contents( dirname( __DIR__ ) . '/src/Installer.php' );
		$this->kotlin    = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/data/JsonCodec.kt' );
	}

	public function test_each_android_text_limit_holds_the_widest_value_its_server_column_can_store(): void {
		$checks = array(
			'MAX_STORED_NAME_CODE_POINTS'           => array(
				$this->column_width( 'territory_assignments', 'overseer_name' ),
				$this->column_width( 'emergency_families', 'name' ),
			),
			'MAX_TERRITORY_LOCALITY_CODE_POINTS'    => array( $this->column_width( 'territories', 'locality' ) ),
			'MAX_TERRITORY_LABEL_CODE_POINTS'       => array( $this->column_width( 'groups', 'label' ) ),
			'MAX_EXTERNAL_SPEAKER_NAME_CODE_POINTS' => array( $this->column_width( 'public_talks', 'speaker_name' ) ),
			// "First Last": two 100-character names and the space between them.
			'MAX_PARTICIPANT_DISPLAY_NAME_CHARS'    => array( $this->column_width( 'participants', 'first_name' ) + 1 + $this->column_width( 'participants', 'last_name' ) ),
			'MAX_CONGREGATION_NAME_CODE_POINTS'     => array( $this->congregation_name_limit() ),
			'MAX_ATTENDANCE_SKIP_REASON_CODE_POINTS' => array( $this->column_width( 'meeting_attendance', 'skip_reason' ) ),
			// A hall duty shows a group's label or the shared congregation's name.
			'MAX_HALL_DUTY_LABEL_CHARS'             => array( $this->column_width( 'groups', 'label' ), $this->hall_shared_congregation_limit() ),
			// A connect link names the participant's group.
			'MAX_CONNECT_LINK_GROUP_LABEL_CHARS'    => array( $this->column_width( 'groups', 'label' ) ),
			// A talk's hospitality names the groups whose publishers may offer.
			'MAX_HOSPITALITY_GROUP_LABEL_CHARS'     => array( $this->column_width( 'groups', 'label' ) ),
			// The publisher's note on an away period, and the reason in a "can't do this part" notice.
			'MAX_AWAY_NOTE_CODE_POINTS'             => array( \CLM\OverseerSuite\Domain\Participants::MAX_AWAY_NOTE_LENGTH ),
			'MAX_NOTICE_REASON_CHARS'               => array( \CLM\OverseerSuite\Domain\Assignment_Notices::MAX_REASON_LENGTH ),
			// A noticed part is a meeting-part title, or a shorter support-role, service-kind or talk name.
			'MAX_NOTICE_PART_CHARS'                 => array( $this->column_width( 'meeting_parts', 'title' ), $this->column_width( 'public_talks', 'title' ) + strlen( 'No. 65535 ' ) ),
			// A name that waits to be published: who, the part with its role and classroom, and the talk.
			'MAX_DRAFT_TEXT_CODE_POINTS'            => array(
				$this->column_width( 'participants', 'first_name' ) + 1 + $this->column_width( 'participants', 'last_name' ),
				$this->column_width( 'public_talks', 'speaker_name' ),
				$this->column_width( 'meeting_parts', 'title' ) + strlen( ' (Assistant) — ' ) + strlen( \CLM\OverseerSuite\Domain\Schedule::classroom_label( 'aux_2' ) ),
				$this->column_width( 'public_talks', 'title' ) + strlen( 'No. 65535 — ' ),
			),
			// The territory servant tools' timeZone is wp_timezone_string(): a PHP zone name
			// (WordPress saves timezone_string only from this list) or a "+14:00" style offset.
			'MAX_SITE_TIME_ZONE_CHARS'              => array( max( array_map( 'strlen', \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ) ) ), strlen( '+14:00' ) ),
			// More > Connect names each app connection by the name its phone reported when pairing.
			'MAX_DEVICE_NAME_CODE_POINTS'           => array( $this->column_width( 'mobile_devices', 'device_name' ) ),
			// A WordPress account's display_name, a varchar(250) column in wp_users: who made or
			// revoked a connect link, who handled a notice, and an app connection's owner and pairer.
			'MAX_ACCOUNT_DISPLAY_NAME_CHARS'        => array( 250 ),
			// A field service meeting's place, from either meeting table, and its encrypted
			// Zoom details and notes, limited on write.
			'MAX_FIELD_SERVICE_LOCATION_CHARS'      => array(
				$this->column_width( 'field_service_meeting_arrangements', 'location_label' ),
				$this->column_width( 'field_service_meeting_occurrences', 'location_label' ),
				\CLM\OverseerSuite\Domain\Field_Service_Meetings::LOCATION_LABEL_MAX,
			),
			'MAX_FIELD_SERVICE_ZOOM_CHARS'          => array( \CLM\OverseerSuite\Domain\Field_Service_Meetings::ZOOM_URL_MAX ),
			'MAX_FIELD_SERVICE_NOTES_CHARS'         => array( \CLM\OverseerSuite\Domain\Field_Service_Meetings::LOCATION_NOTES_MAX ),
			// A shepherding call's encrypted notes, limited on write.
			'MAX_SHEPHERDING_NOTES_CHARS'           => array( \CLM\OverseerSuite\Domain\Shepherding_Calls::NOTES_MAX ),
			// A Service Overseer group visit's encrypted notes, limited on write.
			'MAX_GROUP_VISIT_NOTES_CHARS'           => array( \CLM\OverseerSuite\Domain\Group_Visits::NOTES_MAX ),
			// Congregation special events (congregation_events varchar columns).
			'MAX_SPECIAL_EVENT_LABEL_CHARS'         => array( $this->column_width( 'congregation_events', 'label' ) ),
			// The kind of each event in the week of a date on which groups take turns.
			'MAX_EVENT_TYPE_CHARS'                  => array( $this->column_width( 'congregation_events', 'type' ) ),
			'MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS' => array( $this->column_width( 'congregation_events', 'circuit_overseer_name' ) ),
			'MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS'  => array( $this->column_width( 'congregation_events', 'service_talk_title' ) ),
			// A day of pioneer hours: its encrypted note, limited on write.
			'MAX_PIONEER_HOURS_NOTE_CODE_POINTS'    => array( \CLM\OverseerSuite\Domain\Pioneer_Hours::NOTE_MAX_LENGTH ),
			// What every family is asked with its emergency information, limited on write.
			'MAX_EMERGENCY_INFO_REQUEST_MESSAGE_CODE_POINTS' => array( \CLM\OverseerSuite\Domain\Emergency_Info_Request::MESSAGE_MAX_LENGTH ),
		);

		foreach ( $checks as $constant => $server_widths ) {
			$android = $this->android_constant( $constant );
			foreach ( $server_widths as $width ) {
				self::assertGreaterThanOrEqual( $width, $android, "Android $constant ($android) is narrower than the server can send ($width)." );
			}
		}
	}

	/**
	 * A new Android limit must be tied to a server column above, or listed here with the
	 * reason it cannot outgrow the server.
	 */
	public function test_every_android_text_limit_is_accounted_for(): void {
		preg_match_all( '/const val (MAX_[A-Z_]+(?:CODE_POINTS|CHARS))\s*=/', $this->kotlin, $found );
		$checked = array(
			'MAX_STORED_NAME_CODE_POINTS',
			'MAX_TERRITORY_LOCALITY_CODE_POINTS',
			'MAX_TERRITORY_LABEL_CODE_POINTS',
			'MAX_EXTERNAL_SPEAKER_NAME_CODE_POINTS',
			'MAX_PARTICIPANT_DISPLAY_NAME_CHARS',
			'MAX_CONGREGATION_NAME_CODE_POINTS',
			'MAX_ATTENDANCE_SKIP_REASON_CODE_POINTS',
			'MAX_HALL_DUTY_LABEL_CHARS',
			'MAX_CONNECT_LINK_GROUP_LABEL_CHARS',
			'MAX_HOSPITALITY_GROUP_LABEL_CHARS',
			'MAX_AWAY_NOTE_CODE_POINTS',
			'MAX_NOTICE_REASON_CHARS',
			'MAX_NOTICE_PART_CHARS',
			'MAX_DRAFT_TEXT_CODE_POINTS',
			'MAX_SITE_TIME_ZONE_CHARS',
			'MAX_DEVICE_NAME_CODE_POINTS',
			'MAX_ACCOUNT_DISPLAY_NAME_CHARS',
			'MAX_FIELD_SERVICE_LOCATION_CHARS',
			'MAX_FIELD_SERVICE_ZOOM_CHARS',
			'MAX_FIELD_SERVICE_NOTES_CHARS',
			'MAX_SHEPHERDING_NOTES_CHARS',
			'MAX_GROUP_VISIT_NOTES_CHARS',
			'MAX_SPECIAL_EVENT_LABEL_CHARS',
			'MAX_EVENT_TYPE_CHARS',
			'MAX_SPECIAL_EVENT_CIRCUIT_OVERSEER_CHARS',
			'MAX_SPECIAL_EVENT_SERVICE_TALK_CHARS',
			'MAX_PIONEER_HOURS_NOTE_CODE_POINTS',
			'MAX_EMERGENCY_INFO_REQUEST_MESSAGE_CODE_POINTS',
		);
		$reasoned = array(
			'MAX_MEETING_KEY_CHARS'              => 'A field service meeting key is a stored id (varchar(64)) or "<arrangement id>|YYYY-MM-DD" (75 characters).',
			// Fixed vocabulary the server picks from, never free text.
			'MAX_CIRCUIT_VISIT_ROLE_CODE_POINTS' => 'circuitVisitRole is one of five fixed identifiers.',
			'MAX_ROLE_LABEL_CHARS'               => 'wpRoleLabel is one of four fixed role names.',
			'MAX_PIONEER_CREDIT_KIND_LABEL_CODE_POINTS' => 'A credit kind label is one of the fixed names in Pioneer_Hours::CREDIT_KINDS; ClientVocabularyContractTest checks each fits, and a longer one is left out of the list, never refused.',
			'MAX_CONDUCTOR_REASON_CHARS'         => 'Watchtower_Conductors::obstacle() picks one of its fixed sentences, with a name of at most 201 characters.',
			// Capped on write to exactly the width the phone accepts.
			'MAX_TERRITORY_ROAD_CODE_POINTS'     => 'Territory_Map_Cards limits highlighted road names to 300 on write.',
			'MAX_FIELD_SERVICE_HOURS_CHARS'      => 'Hours are decimals of at most 999999.99 (9 characters).',
			'MAX_FIELD_SERVICE_REMARKS_CHARS'    => 'Field_Service limits remarks to 1000 on write.',
			'MAX_ATTENDANCE_AUTOMATIC_REASON_CODE_POINTS' => 'The labels of the events cancelling one week, joined; the cap only bounds a hostile answer.',
			// Emergency records are encrypted payloads, limited on write by both entry paths.
			'MAX_EMERGENCY_CONTACT_NAME_CODE_POINTS' => 'Emergency::overseer_payload() and Public_Forms limit contact names to 120 on write.',
			'MAX_EMERGENCY_CONTACT_PHONE_CODE_POINTS' => 'Emergency::overseer_payload() and Public_Forms limit phone numbers to 40 on write.',
			'MAX_CONGREGATION_MESSAGE_TITLE_CHARS'    => 'Announcements::validate_title() refuses titles over MAX_TITLE_CHARS (120), matching announcements.title varchar(120).',
			'MAX_CONGREGATION_MESSAGE_CHARS'          => 'Announcements::send() refuses a body over MAX_BODY_CHARS (4000) after normalizing it; the column is text.',
			'MAX_CONNECT_LINK_URL_CHARS'              => 'Mobile::create_connect_link() builds the link from the site address, a 43-character code and the REST path; the cap only bounds a hostile answer.',
			'MAX_CONGREGATION_MESSAGE_AUTHOR_CHARS'   => 'Announcements::shown_name() cuts the name to 190 characters, the author_name varchar(190) column.',
			'MAX_EMERGENCY_CONTACT_RELATIONSHIP_CODE_POINTS' => 'Emergency::overseer_payload() and Public_Forms limit the relationship to 80 on write.',
			'MAX_CONNECT_REASON_CHARS'                => 'Why a person cannot be connected is a refusal message WordPress writes (Mobile::administrator_refusal() or the Domain_Error of an administrator plan), not stored text; JsonCodec drops a longer reason and keeps the answer.',
			'MAX_SUPPORT_COPY_CHARS'                  => 'Bounds the server-built weekly support message: at most 32 roles of an 80-character label and a 240-character name, plus headers, is about 11,000 characters. An oversized block only hides the copy buttons.',
			'MAX_SHEPHERDING_HOUSEHOLD_SUMMARY_CHARS' => 'Bounds the server-joined householdName summary of up to 20 visited publishers.',
			'MAX_SPECIAL_EVENT_NOTES_CHARS'           => 'The column is text; writes and the Pi migration both stop at Events::NOTES_MAX, which SpecialEventsMobileTest pins to the fixture notesMaxChars that SpecialEventsContractTest pins to this constant.',
		);

		$unaccounted = array_values( array_diff( $found[1], $checked, array_keys( $reasoned ) ) );
		self::assertSame( array(), $unaccounted, 'A new Android text limit needs a server column check or a reason: ' . implode( ', ', $unaccounted ) );
		self::assertGreaterThan( 8, count( $found[1] ), 'The Android limit scan stopped finding constants.' );
	}

	/**
	 * Both clients reject a whole messages answer when one message breaks their limits, so the
	 * web app would show no messages at all and the phone would keep stale ones. Each client
	 * limit must hold the most the server can send.
	 */
	public function test_both_clients_accept_every_congregation_message_the_server_can_send(): void {
		$announcements = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Announcements.php' );
		$web_core      = (string) file_get_contents( dirname( __DIR__ ) . '/assets/participant-web-core-v1.mjs' );
		$server        = array(
			'count'  => $this->php_constant( $announcements, 'MAX_ACTIVE' ),
			'body'   => $this->php_constant( $announcements, 'MAX_BODY_CHARS' ),
			'author' => $this->column_width( 'announcements', 'author_name' ),
		);
		self::assertSame( 1, preg_match( '/mb_substr\(\s*\$name,\s*0,\s*(\d+)/', $announcements, $cut ), 'Announcements::shown_name() moved; update this contract test.' );
		self::assertSame( $server['author'], (int) $cut[1], 'The sender name is cut to a different width than its column.' );
		self::assertSame( $server['author'], $this->column_width( 'announcement_proposals', 'author_name' ), 'A notice that waits for approval holds another width than the notice it becomes.' );

		$clients = array(
			'web app' => array(
				'count'  => $this->js_constant( $web_core, 'MESSAGE_LIMIT' ),
				'body'   => $this->js_constant( $web_core, 'MESSAGE_BODY_LIMIT' ),
				'author' => $this->js_constant( $web_core, 'MESSAGE_AUTHOR_LIMIT' ),
			),
			'Android' => array(
				'count'  => $this->android_constant( 'MAX_CONGREGATION_MESSAGES' ),
				'body'   => $this->android_constant( 'MAX_CONGREGATION_MESSAGE_CHARS' ),
				'author' => $this->android_constant( 'MAX_CONGREGATION_MESSAGE_AUTHOR_CHARS' ),
			),
		);
		foreach ( $clients as $client => $limits ) {
			foreach ( $server as $field => $most ) {
				self::assertGreaterThanOrEqual( $most, $limits[ $field ], "The $client message $field limit ({$limits[ $field ]}) is narrower than the server can send ($most)." );
			}
		}
	}

	/**
	 * The phone's away-date and notice forms take their limits from WordPress's answer, and
	 * the phone rejects an answer whose limit is wider than it can show. So each phone limit
	 * must equal the server's: wider would accept text WordPress refuses, narrower would hide
	 * the feature.
	 */
	public function test_the_away_date_and_notice_limits_match_the_server(): void {
		self::assertSame( \CLM\OverseerSuite\Domain\Participants::MAX_AWAY_NOTE_LENGTH, $this->android_constant( 'MAX_AWAY_NOTE_CODE_POINTS' ) );
		self::assertSame( \CLM\OverseerSuite\Domain\Assignment_Notices::MAX_REASON_LENGTH, $this->android_constant( 'MAX_NOTICE_REASON_CHARS' ) );
		// Array alignment changes with the keys around it, so any spacing matches.
		$away = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Away_Self_Service.php' );
		self::assertMatchesRegularExpression( "/'noteMaxLength'\\s*=> Participants::MAX_AWAY_NOTE_LENGTH,/", $away, 'The away dates answer no longer sends the note limit.' );
		$mobile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Mobile.php' );
		self::assertMatchesRegularExpression( "/'reasonMaxLength'\\s*=> Assignment_Notices::MAX_REASON_LENGTH,/", $mobile, 'The assignments answer no longer sends the reason limit.' );
	}

	/**
	 * The phone refuses a list of away dates or notices longer than it expects, which hides
	 * the whole list, so each count limit must hold the most the server sends. The texts and
	 * the fallbacks for an answer without the notice minimum or a notice's take-back date use
	 * the server's.
	 */
	public function test_the_away_date_and_notice_counts_fit_what_the_server_sends(): void {
		self::assertGreaterThanOrEqual( \CLM\OverseerSuite\Domain\Participants::MAX_AWAY_PERIODS, $this->android_constant( 'MAX_AWAY_PERIODS' ), 'The phone holds fewer away periods than the server keeps.' );
		$notices = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Assignment_Notices.php' );
		self::assertGreaterThanOrEqual( $this->php_constant( $notices, 'LIST_LIMIT' ), $this->android_constant( 'MAX_NOTICES' ), 'The phone holds fewer notices than the server lists.' );
		self::assertSame( \CLM\OverseerSuite\Domain\Assignment_Notices::MIN_DAYS_NOTICE, $this->android_constant( 'DEFAULT_NOTICE_MIN_DAYS' ) );
		// A notice without `withdrawUntil` (an older plugin) can be taken back until this many days before its part.
		self::assertSame( \CLM\OverseerSuite\Domain\Assignment_Notices::MIN_DAYS_WITHDRAW, $this->android_constant( 'DEFAULT_WITHDRAW_MIN_DAYS' ) );
	}

	/** The phone's talk editor refuses exactly what the server would refuse, no more and no less. */
	public function test_the_talk_editor_limits_match_the_server(): void {
		$editor = (string) file_get_contents( dirname( __DIR__, 3 ) . '/android-app/app/src/main/java/za/org/congregationassistant/ui/screens/PublicTalkEditDialog.kt' );
		$talks  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Public_Talks.php' );
		self::assertSame( 1, preg_match( "/\\\$data\\['title'\\] = Input::text\\( \\\$input\\['title'\\] \\?\\? '', (\\d+), 'title' \\)/", $talks, $title ), 'The talk title rule moved.' );
		self::assertSame( 1, preg_match( "/'speakerName'\\s*=> (\\d+),\\s*'speakerCongregation' => (\\d+),/", $talks, $speaker ), 'The visiting speaker rule moved.' );
		self::assertSame( (int) $title[1], $this->kotlin_constant( $editor, 'MAX_TALK_TITLE_CHARS' ) );
		self::assertSame( (int) $speaker[1], $this->kotlin_constant( $editor, 'MAX_VISITING_SPEAKER_CHARS' ) );
		self::assertSame( (int) $speaker[2], $this->kotlin_constant( $editor, 'MAX_VISITING_SPEAKER_CHARS' ) );
	}

	private function kotlin_constant( string $source, string $name ): int {
		self::assertSame( 1, preg_match( '/const val ' . preg_quote( $name, '/' ) . '\s*=\s*([\d_]+)/', $source, $match ), "Android constant $name moved; update this contract test." );
		return (int) str_replace( '_', '', $match[1] );
	}

	private function php_constant( string $source, string $name ): int {
		self::assertSame( 1, preg_match( '/const\s+' . preg_quote( $name, '/' ) . '\s*=\s*([\d_]+)\s*;/', $source, $match ), "Server constant $name moved; update this contract test." );
		return (int) str_replace( '_', '', $match[1] );
	}

	private function js_constant( string $source, string $name ): int {
		self::assertSame( 1, preg_match( '/^const\s+' . preg_quote( $name, '/' ) . '\s*=\s*([\d_]+)\s*;/m', $source, $match ), "Web app constant $name moved; update this contract test." );
		return (int) str_replace( '_', '', $match[1] );
	}

	private function android_constant( string $name ): int {
		self::assertSame( 1, preg_match( '/const val ' . preg_quote( $name, '/' ) . '\s*=\s*([\d_]+)/', $this->kotlin, $match ), "Android constant $name moved; update this contract test." );
		return (int) str_replace( '_', '', $match[1] );
	}

	private function column_width( string $table, string $column ): int {
		self::assertSame( 1, preg_match( '/CREATE TABLE \{\$tables\[\'' . preg_quote( $table, '/' ) . '\'\]\} \((.*?)\) \$collate;/s', $this->installer, $block ), "Table $table moved; update this contract test." );
		self::assertSame( 1, preg_match( '/^\s*' . preg_quote( $column, '/' ) . '\s+(?:var)?char\((\d+)\)/m', $block[1], $width ), "Column $table.$column is not a (var)char column any more." );
		return (int) $width[1];
	}

	private function hall_shared_congregation_limit(): int {
		$profile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Congregation_Profile.php' );
		self::assertSame( 1, preg_match( '/HALL_CONGREGATION_NAME_MAX_CHARS\s*=\s*(\d+);/', $profile, $match ), 'The hall congregation name rule moved; update this contract test.' );
		return (int) $match[1];
	}

	private function congregation_name_limit(): int {
		$profile = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Domain/Congregation_Profile.php' );
		self::assertSame( 1, preg_match( "/'congregationName'\\s*=>\\s*Input::text\\(\\s*\\\$value,\\s*(\\d+)/", $profile, $match ), 'The congregation name rule moved; update this contract test.' );
		return (int) $match[1];
	}
}
