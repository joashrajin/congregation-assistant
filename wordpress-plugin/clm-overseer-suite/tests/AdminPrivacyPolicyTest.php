<?php

declare(strict_types=1);

use CLM\OverseerSuite\Admin;
use PHPUnit\Framework\TestCase;

final class AdminPrivacyPolicyTest extends TestCase {
	protected function setUp(): void {
		$GLOBALS['clm_test_privacy_policy_content'] = array();
		$GLOBALS['clm_test_home_url'] = 'https://congregation.wordpress.com';
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_home_url'] = 'https://example.test';
	}

	public function test_policy_guide_discloses_the_wordpress_com_processing_boundary(): void {
		Admin::add_privacy_policy_content();

		self::assertCount(1, $GLOBALS['clm_test_privacy_policy_content']);
		$entry = $GLOBALS['clm_test_privacy_policy_content'][0];
		self::assertSame('Congregation Assistant', $entry['plugin_name']);
		$content = (string) $entry['policy_text'];

		self::assertStringContainsString('privacy-policy-tutorial', $content);
		self::assertStringContainsString('dedicated HTTPS WordPress.com site operated by Automattic', $content);
		self::assertStringContainsString('hosted site content and backups on our behalf', $content);
		self::assertStringContainsString('separately process account, support, service-usage', $content);
		self::assertStringContainsString('United States, European Union, and other locations', $content);
		self::assertStringContainsString('application-layer encryption for selected high-risk fields', $content);
		self::assertStringContainsString('no online service can guarantee absolute security', $content);
		self::assertStringContainsString('authenticated territory-card editor loads only the OpenStreetMap-compatible tiles', $content);
		self::assertStringContainsString('one smallest latitude/longitude bounding rectangle for each drawn boundary section', $content);
		self::assertStringContainsString('exact boundary vertices remain in the browser', $content);
		self::assertStringContainsString('authenticated WordPress endpoint', $content);
		self::assertStringContainsString('without forwarding the browser cookie, nonce, or referrer', $content);
		self::assertStringContainsString('hosting-server network metadata and the bounding rectangles', $content);
		self::assertStringContainsString('Assigned-card views and PDFs use the encrypted saved snapshot', $content);
	}

	public function test_policy_guide_covers_data_rights_retention_and_human_review(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];

		self::assertStringContainsString('field-service activity', $content);
		self::assertStringContainsString('minor-child', $content);
		self::assertStringContainsString('reviewed legacy imports', $content);
		self::assertStringContainsString('approved retention schedule', $content);
		self::assertStringContainsString('do not automatically locate or erase', $content);
		self::assertStringContainsString('An authorized overseer reviews and controls the final schedule', $content);
		self::assertStringContainsString('[responsible party or information officer', $content);
		self::assertStringContainsString('[name and current official complaint channel of the privacy or data-protection regulator', $content);
		self::assertStringNotContainsString('Information Regulator', $content);
		self::assertStringContainsString('if required information is withheld', $content);
		self::assertStringContainsString('A family’s primary contact, or a family member who is allowed to send the family’s field-service reports, can view and edit', $content);
		self::assertStringContainsString('can also confirm there that the record is still right', $content);
	}

	public function test_policy_guide_does_not_claim_wordpress_com_on_an_unidentified_host(): void {
		$GLOBALS['clm_test_home_url'] = 'https://studio.example.test';
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];

		self::assertStringContainsString('hosted by [name the actual hosting provider and service]', $content);
		self::assertStringContainsString('Do not describe this site as WordPress.com-hosted unless that has been verified', $content);
		self::assertStringNotContainsString('This Congregation Assistant deployment is hosted on a dedicated HTTPS WordPress.com site', $content);
	}

	public function test_policy_guide_describes_the_administrator_web_app(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];

		// The web app can be paired to an administrator account since #310, so the
		// suggested policy must not say it is for participants only.
		self::assertStringNotContainsString('the web app is for participants only', $content);
		self::assertStringContainsString('A participant’s web app has no administrator controls, apart from the territory servant tools', $content);
		self::assertStringContainsString('An administrator can instead pair the web app to a WordPress account; it then gets the same role-limited access as that account’s Android phone.', $content);
		self::assertStringContainsString('A paired WordPress-account device (an Android phone or an administrator web app) can additionally receive eligible candidates', $content);
		self::assertStringContainsString('the Coordinator’s and Service Overseer’s phones and web apps, are the exception', $content);
	}

	public function test_policy_guide_says_which_devices_receive_meetings_and_shepherding_calls(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];

		// Since 0.1.204 devices receive meeting details and, for the Coordinator (and since 0.1.235 every active elder), shepherding notes.
		self::assertStringContainsString('Apart from that S-13 territory record and the shepherding-call notes described below, connected-device interfaces do not provide', $content);
		self::assertStringContainsString('Each publisher’s paired phone or web app receives their own group’s and the whole congregation’s coming meetings, and those they conduct in other groups, including the Zoom link and location notes', $content);
		self::assertStringContainsString('The Coordinator’s paired Android phone or administrator web app, and the paired phone or web app of every current active elder, receive the calls with their notes and, to choose whom to visit, each publisher’s Emergency family name;', $content);
		self::assertStringContainsString('Shepherding calls record which publishers are visited (one or more, such as a family), the visit date (or that it is still to be decided)', $content);
		self::assertStringContainsString('Each visiting brother’s paired phone or web app receives his own coming visits (the date, or that it is still to be decided, the visited publishers’ names, and who else is going, never the notes)', $content);
		self::assertStringContainsString('the names, groups and appointments of all the congregation’s elders and ministerial servants', $content);
	}

	public function test_policy_guide_says_what_the_web_app_keeps_on_the_device(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];

		// Since 0.1.217 the web app keeps a saved copy unless the person turns it off.
		self::assertStringNotContainsString('in memory rather than persistent browser storage', $content);
		self::assertStringNotContainsString('remain in app memory;', $content);
		self::assertStringContainsString('unless the person turns off “Keep a saved copy” in the web app’s Settings, the web app keeps an encrypted copy of the last Overview it loaded', $content);
		self::assertStringContainsString('in the browser’s IndexedDB storage for up to 30 days', $content);
		self::assertStringContainsString('Turning that setting off, disconnecting, or a revoked connection erases the copy and the maps.', $content);
		self::assertStringContainsString('Report details, notices for the elders, the other files of notices, shepherding visits, the directory, attendance, and emergency information stay in memory', $content);
		self::assertStringContainsString('remain in app memory, unless the person chooses to save maps for offline use', $content);
		// Since 0.1.221 the participant web app saves its read-only schedule too, not only in administrator mode.
		self::assertStringContainsString('the last schedule it loaded too', $content);
		self::assertStringNotContainsString('in administrator mode the last schedule too', $content);
	}

	public function test_policy_guide_and_notice_template_say_who_entered_a_count_is_stored(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];
		self::assertStringContainsString( 'We store which publisher entered each count, only so that they can correct their own count', $content );
		self::assertStringContainsString( 'approved hall attendants and sound operators can enter the counts of this week’s and last week’s meetings', $content );

		$template = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__ ) . '/docs/PRIVACY-NOTICE-TEMPLATE.md' ) );
		self::assertStringContainsString( 'which publisher entered a meeting\'s attendance count', $template );
	}

	public function test_policy_guide_says_the_participant_web_app_reads_the_schedule(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];

		// Since 0.1.221 the participant web app shows the read-only schedule an Android participant sees.
		self::assertStringContainsString('a specifically paired same-origin participant web app receives the same minimized schedule (read-only) and that person’s overview', $content);
	}

	public function test_policy_guide_and_notice_template_say_group_overseers_get_their_group_s_reports(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];
		self::assertStringContainsString('apart from the territory servant tools and a group overseer’s group reports described below', $content);
		self::assertStringContainsString('The overseer and assistant overseer named on a group also receive that group’s field-service reports (names, figures, and comments) and the month’s report PDF on their own participant phone or web app', $content);

		// The shipped notice template says the same, so an operator who publishes it is not misled.
		$template = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__ ) . '/docs/PRIVACY-NOTICE-TEMPLATE.md' ) );
		self::assertStringContainsString('let the overseer and assistant overseer named on a group review that group\'s monthly field-service reports and enter a missing one on their own participant phone or web app', $template);
		self::assertStringContainsString('For a group overseer\'s group reports these limits apply only as described below.', $template);
		self::assertStringContainsString('Except for the territory servant tools and a group overseer\'s group reports below, a participant\'s web app has no administrator mode', $template);
		self::assertStringContainsString('The overseer and assistant overseer named on a group also receive that group\'s field-service reports on their own participant phone or web app', $template);
		self::assertStringContainsString('a group overseer\'s participant device receives the reports of the groups he leads', $template);
		self::assertStringNotContainsString('comments the secretary recorded are never sent to a device.', $template);

		// A leader fills in only last month or this month, with no comments, and the
		// secretary's comments on his own report and his family's are not sent to him.
		self::assertStringContainsString('(comments only for reports sent from an app, never the comments a secretary recorded)', $content);
		self::assertStringContainsString('can enter a report, without comments, for a publisher who has none for last month or this month; comments a secretary recorded on their own report, or on the report of someone they may report for, are not sent to them', $content);
		self::assertStringNotContainsString('go to the secretary only', $content);
		self::assertStringContainsString('Comments the secretary recorded on their own report, or on the report of someone they may report for, are not sent to them. They can enter a report, without comments, for a publisher in the group who has none for last month or this month, which is recorded as sent by them.', $template);
		self::assertStringNotContainsString('go to the secretary only', $template);
	}

	public function test_policy_guide_and_notices_say_active_elders_read_shepherding_calls_but_not_their_own(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];

		// Since 0.1.235 every active elder's phone or web app receives the calls and notes, except his own.
		self::assertStringNotContainsString('Only the Coordinator role manages shepherding calls and reads the notes, on the WordPress site and on', $content);
		self::assertStringContainsString('and the paired phone or web app of every current active elder, receive the calls with their notes', $content);
		self::assertStringContainsString('An elder is never sent a call that visits him', $content);
		self::assertStringContainsString('the date of each publisher’s last completed visit and whether one is planned, without the notes, for as long as the calls are kept; what an elder receives leaves out himself and anyone in his Emergency family.', $content);

		self::assertStringContainsString('mark there that a publisher is not due for a visit for 12 months. We store that date and, where an account did it, which one, without a reason;', $content);

		$template = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__ ) . '/docs/PRIVACY-NOTICE-TEMPLATE.md' ) );
		self::assertStringContainsString('Publishers skipped in Last visits until a date | Deleted automatically once that date is over', $template);
		self::assertStringContainsString('every active elder can also read the calls and their notes and add or change calls, but never a call that visits him', $template);
		self::assertStringContainsString('an elder never receives a call that visits him', $template);
		self::assertStringContainsString('without the notes, and what an elder receives leaves out himself and anyone in his Emergency family.', $template);
		self::assertStringContainsString('deleting a completed call removes that visit from Last visits', $template);
		self::assertStringNotContainsString('delete calls that are no longer needed within that year', $template);

		$security = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__ ) . '/docs/PRIVACY-SECURITY.md' ) );
		self::assertStringContainsString('An elder\'s device never receives a call that visits him', $security);
	}

	public function test_policy_guide_and_notice_template_say_when_the_web_app_stores_a_push_subscription(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];

		// Since 0.1.226 the web app offers notifications with a card, and subscribes a new
		// connection by itself when the device already allows notifications: no tap is needed then.
		self::assertStringNotContainsString('When a user explicitly turns on notifications', $content);
		self::assertStringContainsString('The installed iPhone, iPad, or desktop web app offers notifications with a card until they are on.', $content);
		self::assertStringContainsString('stores an encrypted Web Push subscription for that device when the person turns notifications on, or straight after a new connection when the installed web app already has the device’s permission to show notifications', $content);

		$template = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__ ) . '/docs/PRIVACY-NOTICE-TEMPLATE.md' ) );
		self::assertStringNotContainsString('explicitly taps **Enable notifications**', $template);
		self::assertStringNotContainsString('only after the person turns on notifications', $template);
		self::assertStringContainsString('offers notifications with a card until they are on. When the person turns them on, or straight after a new connection when the installed web app already has the device\'s permission to show notifications, WordPress stores that device\'s encrypted Web Push subscription', $template);

		$security = (string) preg_replace( '/\s+/', ' ', (string) file_get_contents( dirname( __DIR__ ) . '/docs/PRIVACY-SECURITY.md' ) );
		self::assertStringNotContainsString('explicitly opts in via **Settings → Notifications**', $security);
		self::assertStringNotContainsString('only after the person turns on notifications in the web app', $security);
		self::assertStringContainsString('or straight after a new connection when the installed web app already has the device\'s permission to show notifications, the browser pushes its subscription', $security);
	}

	/**
	 * The text an administrator copies into the site Privacy Policy names the two kinds of
	 * records plugin 0.1.240 added: what is stored, who can read it and how long it is kept.
	 */
	public function test_policy_guide_and_notice_template_describe_pioneer_hours_and_auxiliary_pioneer_applications(): void {
		Admin::add_privacy_policy_content();
		$content = (string) $GLOBALS['clm_test_privacy_policy_content'][0]['policy_text'];

		// The regular pioneer's own hours log.
		self::assertStringContainsString('A regular pioneer can keep a day-by-day log of their own hours in the Android app or the iPhone/iPad web app.', $content);
		self::assertStringContainsString('For each day we store the hours, the credit hours with the kind of approved assignment they were for, and an optional short note; the note is stored encrypted.', $content);
		self::assertStringContainsString('Only that pioneer’s own connected devices show the log. No overseer, administrator or WordPress screen shows it', $content);
		self::assertStringContainsString('Entries are deleted automatically once they are older than the previous service year (1 September to 31 August), and when the publisher record is deleted.', $content);

		self::assertStringContainsString('A special pioneer or a field missionary can keep the same log, without a goal, under the same rules.', $content);
		self::assertStringContainsString('can also hold their credit hours, which the people who see the report see beside the hours.', $content);

		// Applications for auxiliary pioneer service.
		self::assertStringContainsString('For each application we store who applied, the month, whether they asked to serve continuously, whether it is waiting, approved, not approved or withdrawn, when it was sent and answered, and who answered it. No free text is stored.', $content);
		self::assertStringContainsString('Only the Coordinator, the Secretary and the Service Overseer see and answer applications', $content);
		self::assertStringContainsString('they are sent an alert that names the applicant and the month, and the applicant is told the answer', $content);
		// What a group overseer does see: the approved month on the report row, and nothing else.
		self::assertStringContainsString('the overseer and assistant overseer of their group, and accounts with field-service access to the group) see there that the person is an approved auxiliary pioneer for that month, and nothing else about the application', $content);
		self::assertStringContainsString('Applications are deleted automatically two years after they were answered or withdrawn, and when the publisher record is deleted.', $content);

		// Retention and the limits of WordPress's own tools name both.
		self::assertStringContainsString('A regular or auxiliary pioneer’s own hours log and auxiliary pioneer applications are deleted automatically as described above.', $content);
		// An auxiliary pioneer's log (since plugin 0.1.269): hours, note, the month's goal, and what happens when a month is no longer approved.
		self::assertStringContainsString('An auxiliary pioneer can keep the same log for the months they are approved. For each day we store the hours and an optional short note, which is stored encrypted, and for each month the goal they choose (30 or 15 hours); for continuous auxiliary service we also store the month it began.', $content);
		self::assertStringContainsString('If a month stops being an approved month, the hours already logged for it stay readable in their own app, and they can delete them there.', $content);
		self::assertStringContainsString('do not automatically locate or erase participant, family, field-service, pioneer-hours, auxiliary pioneer application, schedule, public-talk, emergency, or territory records', $content);

		// What the text promises is what the server does.
		self::assertSame(730, (new ReflectionClassConstant(\CLM\OverseerSuite\Domain\Auxiliary_Pioneer::class, 'RETENTION_DAYS'))->getValue());
		$hours = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Pioneer_Hours.php');
		self::assertStringContainsString("'DELETE FROM %i WHERE service_date < %s'", $hours);
		self::assertStringContainsString('note_encrypted', $hours);

		// The shipped notice template lists the same stored data, readers and periods.
		$template = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(dirname(__DIR__) . '/docs/PRIVACY-NOTICE-TEMPLATE.md'));
		self::assertStringContainsString('for a regular pioneer who keeps the hours log in the app: for each day the hours, the credit hours with the kind of approved assignment they were for, and an optional short note, which is stored encrypted;', $template);
		self::assertStringContainsString('for a special pioneer or field missionary who keeps the same log: the same details, kept, shown and deleted in the same way;', $template);
		self::assertStringContainsString('for applications to auxiliary pioneer sent from the app: who applied, the month, whether continuous service was asked for, the answer, when it was sent and answered, and who answered it (no free text);', $template);
		self::assertStringContainsString('A regular pioneer\'s day-by-day hours log is shown only on that pioneer\'s own paired phone or web app', $template);
		self::assertStringContainsString('for an auxiliary pioneer who keeps the hours log in the app: for each day in a month they are approved the hours and an optional short note, which is stored encrypted; the goal they choose for the month (30 or 15 hours); and, for continuous auxiliary service, the month it began;', $template);
		self::assertStringContainsString("| An auxiliary pioneer's own hours log and monthly goals | Deleted automatically once older than the previous service year, and with the publisher's record | `[backup period]` |", $template);
		self::assertStringContainsString('seen and answered only by the Coordinator, the Secretary and the Service Overseer', $template);
		self::assertStringContainsString('including the overseer and assistant overseer of their group, sees there that the person is an approved auxiliary pioneer for that month, and nothing else about the application', $template);
		self::assertStringContainsString('| A regular pioneer\'s own hours log | Deleted automatically once older than the previous service year, and with the publisher\'s record |', $template);
		self::assertStringContainsString('| Auxiliary pioneer applications | Deleted automatically two years after they were answered or withdrawn, and with the publisher\'s record |', $template);
		self::assertStringContainsString('pioneer-hours, auxiliary pioneer application, schedule, public-talk, emergency, or territory records', $template);
	}
}
