<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Db;
use CLM\OverseerSuite\Domain\Domain_Error;
use CLM\OverseerSuite\Domain\Public_Talks;
use CLM\OverseerSuite\Domain\Security;
use CLM\OverseerSuite\Crypto;
use CLM\OverseerSuite\Public_Forms;
use PHPUnit\Framework\TestCase;

final class PublicTalksLifecycleTest extends TestCase {
	private mixed $originalWpdb;
	private string $originalTimezone;
	private string $originalNow;
	private int $originalCurrentUserId;
	/** @var array<int,WP_User> */
	private array $originalUsers;
	/** @var array<string,mixed> */
	private array $originalOptions;
	/** @var array<int,WP_Post> */
	private array $originalPosts;
	private string $originalPrivacyPolicyUrl;
	private string $originalSessionToken;

	/** @var array<string,mixed> */
	private array $originalFilters = array();

	protected function setUp(): void {
		$this->originalWpdb = $GLOBALS['wpdb'];
		// These tests cover the speaker-invitation workflow, which is off by default.
		$this->originalFilters = $GLOBALS['clm_test_filters'] ?? array();
		add_filter('clm_overseer_speaker_invites_enabled', static fn(): bool => true);
		$this->originalTimezone = (string) $GLOBALS['clm_test_timezone'];
		$this->originalNow = (string) $GLOBALS['clm_test_now'];
		$this->originalCurrentUserId = (int) $GLOBALS['clm_test_current_user_id'];
		$this->originalUsers = (array) $GLOBALS['clm_test_users'];
		$this->originalOptions = (array) $GLOBALS['clm_test_options'];
		$this->originalPosts = (array) $GLOBALS['clm_test_posts'];
		$this->originalPrivacyPolicyUrl = (string) $GLOBALS['clm_test_privacy_policy_url'];
		$this->originalSessionToken = (string) $GLOBALS['clm_test_session_token'];
		$GLOBALS['clm_test_timezone'] = 'UTC';
	}

	protected function tearDown(): void {
		$GLOBALS['clm_test_filters'] = $this->originalFilters;
		$GLOBALS['wpdb'] = $this->originalWpdb;
		$GLOBALS['clm_test_timezone'] = $this->originalTimezone;
		$GLOBALS['clm_test_now'] = $this->originalNow;
		$GLOBALS['clm_test_current_user_id'] = $this->originalCurrentUserId;
		$GLOBALS['clm_test_users'] = $this->originalUsers;
		$GLOBALS['clm_test_options'] = $this->originalOptions;
		$GLOBALS['clm_test_posts'] = $this->originalPosts;
		$GLOBALS['clm_test_privacy_policy_url'] = $this->originalPrivacyPolicyUrl;
		$GLOBALS['clm_test_session_token'] = $this->originalSessionToken;
	}

	public function test_date_only_update_resets_schedule_identity_but_preserves_speaker_and_media_state(): void {
		$original = $this->confirmedTalkRow();
		$wpdb = $this->installUpdateDatabase($original);

		Public_Talks::update('talk-1', array('date' => '2030-04-17'));

		self::assertSame('2030-04-17', $wpdb->talkRow['date']);
		self::assertSame('planned', $wpdb->talkRow['status']);
		foreach (
			array(
				'confirmation_encrypted',
				'confirmation_key_id',
				'confirmation_received_at',
				'confirmed_at',
				'confirmation_review_status',
				'confirmation_reviewed_at',
				'confirmation_reviewed_by',
				'reminded7_at',
				'reminded1_at',
			) as $field
		) {
			self::assertNull($wpdb->talkRow[$field], $field . ' should be cleared after rescheduling.');
		}
		foreach (array('speaker_payload_encrypted', 'speaker_email_encrypted', 'has_media', 'hospitality', 'media_id') as $field) {
			self::assertSame($original[$field], $wpdb->talkRow[$field], $field . ' should survive a date-only update.');
		}
		self::assertSame(
			array(
				'speakerName' => 'Alice Speaker',
				'speakerCongregation' => 'North Congregation',
				'speakerEmail' => 'alice@example.test',
				'mediaNotes' => 'Use the saved presentation.',
				'notes' => 'Private speaker note.',
			),
			Security::decrypt_json((string) $wpdb->talkRow['speaker_payload_encrypted'], 'talk.speaker', 'talk-1', null)
		);
		self::assertTrue($wpdb->queried('UPDATE wp_clm_public_talk_invites SET disabled = 1'));
		self::assertTrue($wpdb->queried("DELETE FROM wp_clm_public_sessions WHERE purpose = 'talk'"));
		self::assertSame(array('talk_id' => 'talk-1'), $wpdb->deletes[0]['where']);
		self::assertFalse($wpdb->queried('wp_clm_private_media'));
	}

	public function test_same_date_unrelated_update_preserves_schedule_identity_state(): void {
		$original = $this->confirmedTalkRow();
		$wpdb = $this->installUpdateDatabase($original);

		Public_Talks::update('talk-1', array('title' => 'Updated title'));

		self::assertSame('Updated title', $wpdb->talkRow['title']);
		foreach (
			array(
				'status',
				'confirmation_encrypted',
				'confirmation_key_id',
				'confirmation_received_at',
				'confirmed_at',
				'confirmation_review_status',
				'confirmation_reviewed_at',
				'confirmation_reviewed_by',
				'reminded7_at',
				'reminded1_at',
				'speaker_payload_encrypted',
				'speaker_email_encrypted',
				'has_media',
				'hospitality',
				'media_id',
			) as $field
		) {
			self::assertSame($original[$field], $wpdb->talkRow[$field], $field . ' should survive an unrelated update.');
		}
		self::assertFalse($wpdb->queried('UPDATE wp_clm_public_talk_invites SET disabled = 1'));
		self::assertFalse($wpdb->queried("DELETE FROM wp_clm_public_sessions WHERE purpose = 'talk'"));
		self::assertSame(array(), $wpdb->deletes);
	}

	public function test_stale_expected_version_rejects_update_before_any_talk_write_or_reset(): void {
		$original = $this->confirmedTalkRow();
		$wpdb = $this->installUpdateDatabase($original);

		try {
			Public_Talks::update('talk-1', array('title' => 'Stale title', 'expectedVersion' => 6));
			self::fail('A stale public-talk edit should be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('version_conflict', $error->error_code());
		}

		self::assertSame($original, $wpdb->talkRow);
		self::assertSame(array(), $wpdb->updates);
		self::assertSame(array(), $wpdb->deletes);
		self::assertFalse($wpdb->queried('UPDATE wp_clm_public_talk_invites SET disabled = 1'));
	}

	public function test_public_confirmation_submission_advances_the_aggregate_version_and_rejects_a_stale_editor(): void {
		$original = $this->confirmedTalkRow();
		$original['status'] = 'invited';
		$original['confirmation_encrypted'] = null;
		$original['confirmation_review_status'] = null;
		$wpdb = $this->installUpdateDatabase($original);
		$service = new Public_Forms(new Crypto());
		$persist = new ReflectionMethod(Public_Forms::class, 'persist_talk_confirmation');

		$result = $persist->invoke(
			$service,
			array(
				'talkNumber' => 12,
				'title' => 'Submitted title',
				'songNumber' => 34,
				'hasMedia' => false,
				'hospitality' => false,
				'mediaNotes' => '',
				'notes' => '',
			),
			(object) array(
				'id' => 'session-1',
				'invite_id' => 'invite-1',
				'target_id' => 'talk-1',
				'group_id' => null,
			)
		);

		self::assertSame(array('talk_id' => 'talk-1'), $result);
		self::assertSame(8, $wpdb->talkRow['row_version']);
		self::assertSame('pending', $wpdb->talkRow['confirmation_review_status']);
		self::assertCount(1, $wpdb->updatesContainingVersion());
		self::assertSame(7, $wpdb->updatesContainingVersion()[0]['where']['row_version']);
		$this->assertStaleEditorRejected($wpdb, 7);
	}

	public function test_public_confirmation_submission_rejects_an_exhausted_version_before_media_or_talk_writes(): void {
		$original = $this->confirmedTalkRow();
		$original['status'] = 'invited';
		$original['row_version'] = 4294967295;
		$wpdb = $this->installUpdateDatabase($original);
		$service = new Public_Forms(new Crypto());
		$persist = new ReflectionMethod(Public_Forms::class, 'persist_talk_confirmation');

		try {
			$persist->invoke(
				$service,
				array('hasMedia' => false),
				(object) array(
					'id' => 'session-1',
					'invite_id' => 'invite-1',
					'target_id' => 'talk-1',
					'group_id' => null,
				)
			);
			self::fail('An exhausted public-talk version must reject the public submission.');
		} catch (RuntimeException $error) {
			self::assertSame('talk-version-exhausted', $error->getMessage());
		}

		self::assertSame($original, $wpdb->talkRow);
		self::assertSame(array(), $wpdb->updates);
		self::assertFalse($wpdb->queried('wp_clm_private_media'));
	}

	public function test_both_confirmation_review_decisions_advance_the_aggregate_version_once_and_reject_a_stale_editor(): void {
		foreach (array('accepted', 'rejected') as $decision) {
			$original = $this->confirmedTalkRow();
			$original['status'] = 'invited';
			$original['confirmation_review_status'] = 'pending';
			$original['confirmation_reviewed_at'] = null;
			$original['confirmation_reviewed_by'] = null;
			$original['confirmation_encrypted'] = Security::encrypt_json(
				array(
					'talkNumber' => 12,
					'title' => 'Reviewed title',
					'songNumber' => 34,
					'hasMedia' => false,
					'hospitality' => false,
				),
				'talk_confirmation',
				'talk-1',
				null
			);
			$wpdb = $this->installUpdateDatabase($original);

			$result = Public_Talks::review_confirmation('talk-1', $decision);

			self::assertSame($decision, $result['status']);
			self::assertSame(8, $wpdb->talkRow['row_version']);
			self::assertSame($decision, $wpdb->talkRow['confirmation_review_status']);
			self::assertCount(1, $wpdb->updatesContainingVersion(), $decision . ' should advance the aggregate version exactly once.');
			$this->assertStaleEditorRejected($wpdb, 7);
		}
	}

	public function test_confirmation_review_rejects_an_exhausted_version_before_tombstoning_or_review_writes(): void {
		$original = $this->confirmedTalkRow();
		$original['status'] = 'invited';
		$original['row_version'] = 4294967295;
		$original['confirmation_review_status'] = 'pending';
		$wpdb = $this->installUpdateDatabase($original);

		try {
			Public_Talks::review_confirmation('talk-1', 'rejected');
			self::fail('An exhausted public-talk version must reject confirmation review.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('version_exhausted', $error->error_code());
		}

		self::assertSame($original, $wpdb->talkRow);
		self::assertSame(array(), $wpdb->updates);
		self::assertFalse($wpdb->queried('wp_clm_private_media'));
	}

	public function test_cancelled_reschedule_stays_cancelled_while_resetting_schedule_identity(): void {
		$original = $this->confirmedTalkRow();
		$original['status'] = 'cancelled';
		$wpdb = $this->installUpdateDatabase($original);

		Public_Talks::update('talk-1', array('date' => '2030-04-17'));

		self::assertSame('cancelled', $wpdb->talkRow['status']);
		foreach (
			array(
				'confirmation_encrypted',
				'confirmation_key_id',
				'confirmation_received_at',
				'confirmed_at',
				'confirmation_review_status',
				'confirmation_reviewed_at',
				'confirmation_reviewed_by',
				'reminded7_at',
				'reminded1_at',
			) as $field
		) {
			self::assertNull($wpdb->talkRow[$field], $field . ' should be cleared after rescheduling.');
		}
		foreach (array('speaker_payload_encrypted', 'speaker_email_encrypted', 'has_media', 'hospitality', 'media_id') as $field) {
			self::assertSame($original[$field], $wpdb->talkRow[$field], $field . ' should survive a cancelled reschedule.');
		}
		self::assertTrue($wpdb->queried('UPDATE wp_clm_public_talk_invites SET disabled = 1'));
		self::assertTrue($wpdb->queried("DELETE FROM wp_clm_public_sessions WHERE purpose = 'talk'"));
		self::assertSame(array('talk_id' => 'talk-1'), $wpdb->deletes[0]['where']);
		self::assertFalse($wpdb->queried('wp_clm_private_media'));
	}

	private function assertStaleEditorRejected(PublicTalksLifecycleWpdb $wpdb, int $expectedVersion): void {
		$updatesBefore = count($wpdb->updates);
		try {
			Public_Talks::update('talk-1', array('title' => 'Stale editor title', 'expectedVersion' => $expectedVersion));
			self::fail('A stale editor should not overwrite a newer public-talk aggregate.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('version_conflict', $error->error_code());
		}
		self::assertCount($updatesBefore, $wpdb->updates);
	}

	/** @return array<string,mixed> */
	private function confirmedTalkRow(): array {
		$private = array(
			'speakerName' => 'Alice Speaker',
			'speakerCongregation' => 'North Congregation',
			'speakerEmail' => 'alice@example.test',
			'mediaNotes' => 'Use the saved presentation.',
			'notes' => 'Private speaker note.',
		);

		return array(
			'id' => 'talk-1',
			'date' => '2030-04-10',
			'title' => 'Original title',
			'talk_number' => 12,
			'song_number' => 34,
			'is_local' => 0,
			'speaker_participant_id' => null,
			'chairman_participant_id' => null,
			'watchtower_reader_participant_id' => null,
			'status' => 'confirmed',
			'row_version' => 7,
			'speaker_payload_encrypted' => Security::encrypt_json($private, 'talk.speaker', 'talk-1', null),
			'speaker_email_encrypted' => 'speaker-email-envelope',
			'has_media' => 1,
			'hospitality' => 1,
			'media_id' => 'media-1',
			'confirmation_encrypted' => 'confirmation-envelope',
			'confirmation_key_id' => 'confirmation-key',
			'confirmation_received_at' => '2030-04-01 08:00:00',
			'confirmed_at' => '2030-04-01 09:00:00',
			'confirmation_review_status' => 'approved',
			'confirmation_reviewed_at' => '2030-04-01 10:00:00',
			'confirmation_reviewed_by' => 42,
			'reminded7_at' => '2030-04-03 08:00:00',
			'reminded1_at' => '2030-04-09 08:00:00',
			'created_at' => '2030-03-01 08:00:00',
			'updated_at' => '2030-04-01 10:00:00',
		);
	}

	/** @param array<string,mixed> $row */
	private function installUpdateDatabase(array $row): PublicTalksLifecycleWpdb {
		$wpdb = new PublicTalksLifecycleWpdb($row);
		$GLOBALS['wpdb'] = $wpdb;
		$GLOBALS['clm_test_current_user_id'] = 4242;
		$GLOBALS['clm_test_users'][4242] = new WP_User(4242, array(), array('clm_manage_public_talks' => true));
		$GLOBALS['clm_test_session_token'] = 'public-talk-lifecycle-session';
		return $wpdb;
	}

	public function test_date_or_non_public_status_invalidates_existing_public_access(): void {
		$transition = new ReflectionMethod(Public_Talks::class, 'schedule_transition');
		$current = array('date' => '2030-04-10', 'status' => 'invited');

		self::assertSame(
			array('date_changed' => false, 'speaker_identity_changed' => false, 'next_status' => 'invited', 'invalidate_public_access' => false),
			$transition->invoke(null, $current, array())
		);
		self::assertSame(
			array('date_changed' => true, 'speaker_identity_changed' => false, 'next_status' => 'planned', 'invalidate_public_access' => true),
			$transition->invoke(null, $current, array('date' => '2030-04-11'))
		);
		self::assertSame(
			array('date_changed' => true, 'speaker_identity_changed' => false, 'next_status' => 'planned', 'invalidate_public_access' => true),
			$transition->invoke(null, array('date' => '2030-04-10', 'status' => 'confirmed'), array('date' => '2030-04-11'))
		);
		self::assertSame(
			array('date_changed' => false, 'speaker_identity_changed' => false, 'next_status' => 'planned', 'invalidate_public_access' => true),
			$transition->invoke(null, $current, array('status' => 'planned'))
		);
	}

	public function test_linked_local_speaker_replacement_invalidates_existing_public_access(): void {
		$transition = new ReflectionMethod(Public_Talks::class, 'schedule_transition');
		$current = array(
			'date' => '2030-04-10',
			'status' => 'confirmed',
			'is_local' => 1,
			'speaker_participant_id' => 'participant-a',
		);

		$result = $transition->invoke(
			null,
			$current,
			array('speaker_participant_id' => 'participant-b'),
			array('speakerParticipantId' => 'participant-b')
		);

		self::assertTrue($result['invalidate_public_access']);
		self::assertTrue($result['speaker_identity_changed']);
		self::assertSame('planned', $result['next_status']);
	}

	public function test_switching_between_local_and_visiting_speakers_invalidates_existing_public_access(): void {
		$transition = new ReflectionMethod(Public_Talks::class, 'schedule_transition');
		$local = array(
			'date' => '2030-04-10',
			'status' => 'invited',
			'is_local' => 1,
			'speaker_participant_id' => 'participant-a',
		);
		$visiting = array(
			'date' => '2030-04-10',
			'status' => 'invited',
			'is_local' => 0,
			'speaker_participant_id' => null,
		);

		$to_visiting = $transition->invoke(null, $local, array('is_local' => 0, 'speaker_participant_id' => null), array('isLocal' => false));
		$to_local = $transition->invoke(null, $visiting, array('is_local' => 1, 'speaker_participant_id' => 'participant-a'), array('isLocal' => true));

		self::assertTrue($to_visiting['invalidate_public_access']);
		self::assertTrue($to_local['invalidate_public_access']);
		self::assertSame('planned', $to_visiting['next_status']);
		self::assertSame('planned', $to_local['next_status']);
	}

	public function test_visiting_speaker_identity_or_email_change_invalidates_existing_public_access(): void {
		$transition = new ReflectionMethod(Public_Talks::class, 'schedule_transition');
		$current = array('date' => '2030-04-10', 'status' => 'confirmed', 'is_local' => 0, 'speaker_participant_id' => null);
		$current_private = array(
			'speakerName' => 'Alice Speaker',
			'speakerCongregation' => 'North Congregation',
			'speakerEmail' => 'alice@example.test',
		);

		$name_changed = $current_private;
		$name_changed['speakerName'] = 'Bob Speaker';
		$email_changed = $current_private;
		$email_changed['speakerEmail'] = 'bob@example.test';

		$name_result = $transition->invoke(null, $current, array(), array('speakerName' => 'Bob Speaker'), $current_private, $name_changed);
		$email_result = $transition->invoke(null, $current, array(), array('speakerEmail' => 'bob@example.test'), $current_private, $email_changed);

		self::assertTrue($name_result['invalidate_public_access']);
		self::assertTrue($email_result['invalidate_public_access']);
		self::assertSame('planned', $name_result['next_status']);
		self::assertSame('planned', $email_result['next_status']);
	}

	public function test_unrelated_talk_edit_preserves_existing_public_access(): void {
		$transition = new ReflectionMethod(Public_Talks::class, 'schedule_transition');
		$current = array(
			'date' => '2030-04-10',
			'status' => 'confirmed',
			'is_local' => 0,
			'speaker_participant_id' => null,
		);

		$result = $transition->invoke(null, $current, array('title' => 'Updated title'), array('title' => 'Updated title'));

		self::assertFalse($result['invalidate_public_access']);
		self::assertFalse($result['speaker_identity_changed']);
	}

	public function test_speaker_replacement_clears_stale_email_but_keeps_a_distinct_new_address(): void {
		$sanitize = new ReflectionMethod(Public_Talks::class, 'speaker_replacement_private_values');
		$current = array('speakerEmail' => 'speaker-a@example.test', 'mediaNotes' => 'Old media note', 'notes' => 'Old speaker note');

		$omitted = $sanitize->invoke(null, $current, $current);
		$replacement = $sanitize->invoke(
			null,
			$current,
			array('speakerEmail' => 'speaker-b@example.test', 'mediaNotes' => 'New media note', 'notes' => 'New speaker note')
		);

		self::assertSame('', $omitted['speakerEmail']);
		self::assertSame('', $omitted['mediaNotes']);
		self::assertSame('', $omitted['notes']);
		self::assertSame('speaker-b@example.test', $replacement['speakerEmail']);
		self::assertSame('New media note', $replacement['mediaNotes']);
		self::assertSame('New speaker note', $replacement['notes']);
	}

	public function test_speaker_replacement_keeps_media_and_hospitality_entered_for_the_new_speaker(): void {
		// Left alone, the previous speaker's media and hospitality are cleared.
		$wpdb = $this->installUpdateDatabase($this->confirmedTalkRow());
		Public_Talks::update('talk-1', array('speakerName' => 'Bob Visitor', 'speakerCongregation' => 'South Congregation'));
		self::assertSame(0, (int) $wpdb->talkRow['has_media']);
		self::assertSame(0, (int) $wpdb->talkRow['hospitality']);

		// Entered with the new speaker in the same save (by hand, now that
		// speakers no longer confirm through a link), they are kept.
		$wpdb = $this->installUpdateDatabase($this->confirmedTalkRow());
		Public_Talks::update(
			'talk-1',
			array('speakerName' => 'Bob Visitor', 'speakerCongregation' => 'South Congregation', 'hasMedia' => true, 'hospitality' => true)
		);
		self::assertSame(1, (int) $wpdb->talkRow['has_media']);
		self::assertSame(1, (int) $wpdb->talkRow['hospitality']);
		self::assertSame('planned', $wpdb->talkRow['status']);
		self::assertNull($wpdb->talkRow['confirmation_encrypted']);
	}

	public function test_a_new_speaker_or_a_cancellation_releases_the_hospitality_offer_but_a_new_date_does_not(): void {
		$release = array('table' => 'wp_clm_public_talk_hosts', 'where' => array('talk_id' => 'talk-1'));

		$wpdb = $this->installUpdateDatabase($this->confirmedTalkRow());
		Public_Talks::update('talk-1', array('speakerName' => 'Bob Visitor', 'speakerCongregation' => 'South Congregation'));
		self::assertContains($release, $wpdb->deletes, 'A new speaker releases the offer made for the previous one.');

		$wpdb = $this->installUpdateDatabase($this->confirmedTalkRow());
		Public_Talks::update('talk-1', array('status' => 'cancelled'));
		self::assertContains($release, $wpdb->deletes, 'A cancelled talk releases its offer.');

		$wpdb = $this->installUpdateDatabase($this->confirmedTalkRow());
		Public_Talks::update('talk-1', array('date' => '2030-04-17'));
		self::assertNotContains($release, $wpdb->deletes, 'The same speaker on a new date keeps the offer; the host can withdraw.');
	}

	public function test_a_corrected_visiting_speaker_keeps_the_private_notes(): void {
		$notes = static fn( PublicTalksLifecycleWpdb $wpdb ): string => Security::decrypt_json((string) $wpdb->talkRow['speaker_payload_encrypted'], 'talk.speaker', 'talk-1', null)['notes'];

		// The form in WordPress always sends the notes it shows.
		$wpdb = $this->installUpdateDatabase($this->confirmedTalkRow());
		Public_Talks::update('talk-1', array('speakerName' => 'Alicia Speaker', 'speakerCongregation' => 'North Congregation', 'notes' => 'Private speaker note.'));
		self::assertSame('Private speaker note.', $notes($wpdb), 'What the form shows is what is saved.');

		// A phone does not show the notes, so it sends none.
		$wpdb = $this->installUpdateDatabase($this->confirmedTalkRow());
		Public_Talks::update('talk-1', array('isLocal' => false, 'speakerName' => 'Alice Speaker', 'speakerCongregation' => 'Northern Congregation'));
		self::assertSame('Private speaker note.', $notes($wpdb), 'A phone does not erase notes that it cannot show.');

		$wpdb = $this->installUpdateDatabase($this->confirmedTalkRow());
		Public_Talks::update('talk-1', array('speakerName' => 'Bob Visitor', 'notes' => ''));
		self::assertSame('', $notes($wpdb), 'Notes that were emptied are gone.');
	}

	public function test_speaker_replacement_resets_reminders_and_all_confirmation_identity_state(): void {
		$reset = new ReflectionMethod(Public_Talks::class, 'speaker_replacement_reset_values');

		self::assertSame(
			array(
				'status' => 'planned',
				'confirmation_encrypted' => null,
				'confirmation_key_id' => null,
				'confirmation_received_at' => null,
				'confirmed_at' => null,
				'confirmation_review_status' => null,
				'confirmation_reviewed_at' => null,
				'confirmation_reviewed_by' => null,
				'has_media' => 0,
				'hospitality' => 0,
				'speaker_email_encrypted' => null,
				'reminded7_at' => null,
				'reminded1_at' => null,
			),
			$reset->invoke(null, 'planned')
		);
	}

	public function test_date_change_reset_clears_only_confirmation_identity_state(): void {
		$reset = new ReflectionMethod(Public_Talks::class, 'confirmation_reset_values');

		self::assertSame(
			array(
				'status' => 'planned',
				'confirmation_encrypted' => null,
				'confirmation_key_id' => null,
				'confirmation_received_at' => null,
				'confirmed_at' => null,
				'confirmation_review_status' => null,
				'confirmation_reviewed_at' => null,
				'confirmation_reviewed_by' => null,
			),
			$reset->invoke(null, 'planned')
		);
	}

	public function test_update_applies_confirmation_reset_for_any_schedule_identity_change(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/includes/Domain/Public_Talks.php');
		$transition = strpos($source, '$transition = self::schedule_transition');
		$reset = strpos($source, "if ( \$transition['date_changed'] || \$transition['speaker_identity_changed'] )", $transition);
		$write = strpos($source, 'Db::assert_write( $wpdb->update', $reset);

		self::assertNotFalse($transition);
		self::assertNotFalse($reset);
		self::assertNotFalse($write);
		self::assertLessThan($reset, $transition);
		self::assertLessThan($write, $reset);
		self::assertStringContainsString('self::confirmation_reset_values( $transition[\'next_status\'] )', substr($source, $reset, $write - $reset));
	}

	public function test_invite_expiry_uses_end_of_day_in_site_timezone(): void {
		$GLOBALS['clm_test_timezone'] = 'Pacific/Kiritimati';
		$expiry = new ReflectionMethod(Public_Talks::class, 'invite_expiry_utc');

		self::assertSame('2030-04-10 09:59:59', $expiry->invoke(null, '2030-04-10'));
	}

	public function test_invite_uses_the_locked_rescheduled_date_instead_of_the_preflight_snapshot(): void {
		$preflight = $this->confirmedTalkRow();
		$preflight['date'] = '2030-04-20';
		$preflight['status'] = 'planned';
		$locked = $preflight;
		$locked['date'] = '2030-04-10';
		$locked['row_version'] = 8;
		$wpdb = $this->installUpdateDatabase($preflight);
		$wpdb->lockedTalkRow = $locked;
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] = 731;
		$GLOBALS['clm_test_posts'][731] = new WP_Post(731);
		$GLOBALS['clm_test_now'] = '2030-04-01 08:00:00';

		$result = Public_Talks::issue_invite('talk-1', array());

		$invite = $wpdb->insertFor('wp_clm_public_talk_invites');
		self::assertSame('2030-04-10', $result['expiresAt']);
		self::assertSame('2030-04-10 23:59:59', $invite['expires_at']);
		self::assertTrue($wpdb->queried('SELECT date,kind,status,row_version FROM wp_clm_public_talks'));
	}

	public function test_invite_rejects_an_explicit_expiry_beyond_the_locked_rescheduled_date(): void {
		$preflight = $this->confirmedTalkRow();
		$preflight['date'] = '2030-04-20';
		$preflight['status'] = 'planned';
		$locked = $preflight;
		$locked['date'] = '2030-04-10';
		$wpdb = $this->installUpdateDatabase($preflight);
		$wpdb->lockedTalkRow = $locked;
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] = 731;
		$GLOBALS['clm_test_posts'][731] = new WP_Post(731);
		$GLOBALS['clm_test_now'] = '2030-04-01 08:00:00';

		try {
			Public_Talks::issue_invite('talk-1', array('expiresAt' => '2030-04-20'));
			self::fail('An expiry after the locked talk date should be rejected.');
		} catch (Domain_Error $error) {
			self::assertSame(400, $error->status());
			self::assertSame('invalid_expiry', $error->error_code());
		}

		self::assertSame(array(), array_values(array_filter(
			$wpdb->inserts,
			static fn(array $insert): bool => 'wp_clm_public_talk_invites' === $insert['table']
		)));
	}

	public function test_invite_issuance_advances_the_aggregate_version_and_rejects_a_stale_editor(): void {
		$original = $this->confirmedTalkRow();
		$wpdb = $this->installUpdateDatabase($original);
		$wpdb->lockedTalkRow = $original;
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] = 731;
		$GLOBALS['clm_test_posts'][731] = new WP_Post(731);
		$GLOBALS['clm_test_now'] = '2030-04-01 08:00:00';

		Public_Talks::issue_invite('talk-1', array());

		self::assertSame(8, $wpdb->talkRow['row_version']);
		self::assertSame('confirmed', $wpdb->talkRow['status']);
		self::assertCount(1, $wpdb->updatesContainingVersion());
		$this->assertStaleEditorRejected($wpdb, 7);
	}

	public function test_invite_issuance_rejects_an_exhausted_version_before_revoking_or_creating_credentials(): void {
		$original = $this->confirmedTalkRow();
		$original['status'] = 'planned';
		$original['row_version'] = 4294967295;
		$wpdb = $this->installUpdateDatabase($original);
		$wpdb->lockedTalkRow = $original;
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] = 731;
		$GLOBALS['clm_test_posts'][731] = new WP_Post(731);
		$GLOBALS['clm_test_now'] = '2030-04-01 08:00:00';

		try {
			Public_Talks::issue_invite('talk-1', array());
			self::fail('An exhausted public-talk version must reject invite issuance.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('version_exhausted', $error->error_code());
		}

		self::assertSame($original, $wpdb->talkRow);
		self::assertSame(array(), $wpdb->updates);
		self::assertSame(array(), $wpdb->inserts);
		self::assertFalse($wpdb->queried('UPDATE wp_clm_public_talk_invites SET disabled = 1'));
	}

	public function test_nobody_is_invited_to_speak_at_a_talk_that_has_become_a_livestream(): void {
		$original = $this->confirmedTalkRow();
		$original['status'] = 'planned';
		$wpdb = $this->installUpdateDatabase($original);
		$wpdb->lockedTalkRow = array('kind' => 'livestream') + $original;
		$GLOBALS['clm_test_privacy_policy_url'] = 'https://example.test/privacy/';
		$GLOBALS['clm_test_options']['wp_page_for_privacy_policy'] = 731;
		$GLOBALS['clm_test_posts'][731] = new WP_Post(731);
		$GLOBALS['clm_test_now'] = '2030-04-01 08:00:00';

		try {
			Public_Talks::issue_invite('talk-1', array());
			self::fail('A livestream has no speaker to invite.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('talk_livestream', $error->error_code());
		}

		self::assertSame($original, $wpdb->talkRow);
		self::assertSame(array(), $wpdb->inserts);
	}

	public function test_public_talk_rest_allowlist_exposes_the_domain_version_guard(): void {
		$routes = (string) file_get_contents(dirname(__DIR__) . '/includes/Rest/Routes.php');
		$start = strpos($routes, 'private static function talk_fields( bool $updating = false )');
		$end = strpos($routes, 'private static function territory_fields()', (int) $start);

		self::assertNotFalse($start);
		self::assertNotFalse($end);
		self::assertStringContainsString("'expectedVersion'", substr($routes, $start, $end - $start));
		self::assertStringContainsString('Public_Talks::create( Controller::body( $r, self::talk_fields(), 32768 ) )', $routes);
		self::assertStringContainsString('Public_Talks::update( (string) $r[\'id\'], Controller::body( $r, self::talk_fields( true ), 32768 ) )', $routes);
	}

	public function test_reschedule_helpers_match_form_lock_order_then_revoke_and_reset(): void {
		$wpdb = new PublicTalksLifecycleWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$lock = new ReflectionMethod(Public_Talks::class, 'lock_public_dependencies');
		$revoke = new ReflectionMethod(Public_Talks::class, 'revoke_stale_public_access');
		$reset = new ReflectionMethod(Public_Talks::class, 'reset_reminder_identity');

		$lock->invoke(null, 'talk-1');
		$revoke->invoke(null, 'talk-1', '2030-04-01 12:00:00');
		$reset->invoke(null, 'talk-1');

		self::assertStringContainsString('FROM wp_clm_public_talk_invites', $wpdb->queries[0]);
		self::assertStringContainsString('FOR UPDATE', $wpdb->queries[0]);
		self::assertStringContainsString('ORDER BY id', $wpdb->queries[0]);
		self::assertStringContainsString('FROM wp_clm_public_sessions', $wpdb->queries[1]);
		self::assertStringContainsString('FOR UPDATE', $wpdb->queries[1]);
		self::assertStringContainsString('ORDER BY id', $wpdb->queries[1]);
		self::assertStringContainsString('SET disabled = 1', $wpdb->queries[2]);
		self::assertStringContainsString('DELETE FROM wp_clm_public_sessions', $wpdb->queries[3]);
		self::assertSame(
			array(
				'table' => 'wp_clm_message_log',
				'where' => array('talk_id' => 'talk-1'),
			),
			$wpdb->deletes[0]
		);
	}

	public function test_talk_delete_wraps_locked_child_cleanup_before_the_parent_work(): void {
		$source = file_get_contents(dirname(__DIR__) . '/includes/Domain/Public_Talks.php');
		self::assertIsString($source);
		$start = strpos($source, 'public static function delete( string $id, ?int $expected_version = null )');
		$end = strpos($source, 'public static function issue_invite', (int) $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$method = substr($source, $start, $end - $start);

		$lock = strpos($method, 'self::lock_delete_dependencies( $id )');
		// A phone's version check reads the talk only after it is locked, and before anything goes.
		$version = strpos($method, 'self::assert_locked_version( $id, $expected_version )');
		$media = strpos($method, 'Private_Media::tombstone_owner_in_transaction');
		$delete = strpos($method, 'self::delete_locked_talk_records( $id )');
		self::assertIsInt($lock);
		self::assertIsInt($version);
		self::assertIsInt($media);
		self::assertIsInt($delete);
		self::assertLessThan($version, $lock);
		self::assertLessThan($media, $version);
		self::assertLessThan($delete, $media);
	}

	public function test_a_locked_talk_at_another_version_is_kept(): void {
		$wpdb = new PublicTalksLifecycleWpdb(array('row_version' => '4'));
		$GLOBALS['wpdb'] = $wpdb;
		$check = new ReflectionMethod(Public_Talks::class, 'assert_locked_version');

		$check->invoke(null, 'talk-1', 4);
		self::assertContains('SELECT row_version FROM wp_clm_public_talks WHERE id = %s', $wpdb->queries);
		try {
			$check->invoke(null, 'talk-1', 3);
			self::fail('A talk changed since the phone showed it must not be deleted.');
		} catch (Domain_Error $error) {
			self::assertSame(409, $error->status());
			self::assertSame('version_conflict', $error->error_code());
		}
		self::assertSame(array(), $wpdb->deletes);

		$GLOBALS['wpdb'] = new PublicTalksLifecycleWpdb();
		try {
			$check->invoke(null, 'talk-1', 4);
			self::fail('An unreadable version must stop the delete.');
		} catch (RuntimeException $error) {
			self::assertSame('The public talk version could not be read safely.', $error->getMessage());
		}
	}

	public function test_delete_lock_failure_rolls_back_before_any_delete(): void {
		$wpdb = new PublicTalksLifecycleWpdb();
		$wpdb->failQueryContaining = 'FROM wp_clm_message_log';
		$GLOBALS['wpdb'] = $wpdb;
		$lock = new ReflectionMethod(Public_Talks::class, 'lock_delete_dependencies');

		try {
			Db::transaction(static function () use ($lock): void {
				$lock->invoke(null, 'talk-1');
			});
			self::fail('Expected the reminder-history lock to fail.');
		} catch (RuntimeException $error) {
			self::assertSame('Talk reminder history could not be locked for deletion.', $error->getMessage());
		}

		self::assertContains('START TRANSACTION', $wpdb->queries);
		self::assertContains('ROLLBACK', $wpdb->queries);
		self::assertNotContains('COMMIT', $wpdb->queries);
		self::assertSame(array(), $wpdb->deletes);
	}

	public function test_locked_delete_cascades_sessions_invites_reminders_then_talk(): void {
		$wpdb = new PublicTalksLifecycleWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$lock = new ReflectionMethod(Public_Talks::class, 'lock_delete_dependencies');
		$delete = new ReflectionMethod(Public_Talks::class, 'delete_locked_talk_records');

		Db::transaction(static function () use ($lock, $delete): void {
			$lock->invoke(null, 'talk-1');
			$delete->invoke(null, 'talk-1');
		});

		self::assertSame(
			array(
				array(
					'table' => 'wp_clm_public_sessions',
					'where' => array('purpose' => 'talk', 'target_id' => 'talk-1'),
				),
				array(
					'table' => 'wp_clm_public_talk_invites',
					'where' => array('talk_id' => 'talk-1'),
				),
				array(
					'table' => 'wp_clm_message_log',
					'where' => array('talk_id' => 'talk-1'),
				),
				array(
					'table' => 'wp_clm_public_talk_hosts',
					'where' => array('talk_id' => 'talk-1'),
				),
				array(
					'table' => 'wp_clm_public_talks',
					'where' => array('id' => 'talk-1'),
				),
			),
			$wpdb->deletes
		);
		self::assertContains('COMMIT', $wpdb->queries);
	}

	public function test_talk_list_selects_the_newest_window_then_restores_chronological_order(): void {
		$source = file_get_contents(dirname(__DIR__) . '/includes/Domain/Public_Talks.php');
		self::assertIsString($source);
		$start = strpos($source, 'public static function list()');
		$end = strpos($source, 'public static function get(', (int) $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$method = substr($source, $start, $end - $start);

		self::assertStringContainsString(
			'ORDER BY t.date DESC, t.created_at DESC, t.id DESC LIMIT 2000',
			$method
		);
		$reverse = strpos($method, 'array_reverse( $rows )');
		$shape = strpos($method, "array_map( array( self::class, 'shape' )");
		self::assertIsInt($reverse);
		self::assertIsInt($shape);
		self::assertLessThan($shape, $reverse);
	}

	public function test_message_log_retention_is_bounded_and_keeps_only_active_inflight_state(): void {
		$wpdb = new PublicTalksLifecycleWpdb();
		$GLOBALS['wpdb'] = $wpdb;

		self::assertSame(1, Public_Talks::purge_message_log_retention(1, 9000));
		self::assertNotEmpty($wpdb->queries);
		$query = $wpdb->queries[0];
		self::assertStringContainsString('DELETE FROM wp_clm_message_log', $query);
		self::assertStringContainsString("state IN ('pending','sent','failed','manual_review')", $query);
		self::assertStringNotContainsString("'sending'", $query);
		self::assertStringContainsString('ORDER BY updated_at,id', $query);
		self::assertEqualsWithDelta(time() - 90 * DAY_IN_SECONDS, strtotime((string) $wpdb->prepared[0]['args'][1]), 2);
		self::assertSame(5000, $wpdb->prepared[0]['args'][2]);
	}

	public function test_message_log_retention_throws_when_the_delete_fails(): void {
		$wpdb = new PublicTalksLifecycleWpdb();
		$wpdb->failQueryContaining = 'DELETE FROM wp_clm_message_log';
		$GLOBALS['wpdb'] = $wpdb;

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Talk reminder history retention could not be completed.');
		Public_Talks::purge_message_log_retention();
	}
}

final class PublicTalksLifecycleWpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 1;
	/** @var array<string,mixed> */
	public array $talkRow;
	/** @var array<string,mixed>|null */
	public ?array $lockedTalkRow = null;
	/** @var list<string> */
	public array $queries = array();
	/** @var list<array{query:string,args:list<mixed>}> */
	public array $prepared = array();
	/** @var list<array{table:string,where:array<string,mixed>}> */
	public array $deletes = array();
	/** @var list<array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public array $updates = array();
	/** @var list<array{table:string,data:array<string,mixed>}> */
	public array $inserts = array();
	public ?string $failQueryContaining = null;

	/** @param array<string,mixed> $talk_row */
	public function __construct(array $talk_row = array()) {
		$this->talkRow = $talk_row;
	}

	public function prepare(string $query, mixed ...$args): string {
		$this->prepared[] = compact('query', 'args');
		if (str_contains($query, '%i')) {
			$identifier = (string) array_shift($args);
			$query = preg_replace('/%i/', $identifier, $query, 1) ?? $query;
		}
		return $query;
	}

	public function query(string $query): int|false {
		$this->queries[] = $query;
		if (null !== $this->failQueryContaining && str_contains($query, $this->failQueryContaining)) {
			$this->last_error = 'Simulated query failure.';
			return false;
		}
		return 1;
	}

	public function get_var(string $query): mixed {
		$this->queries[] = $query;
		if (str_contains($query, 'SELECT DATABASE()')) {
			return 'clm_test';
		}
		if (str_contains($query, 'GET_LOCK(') || str_contains($query, 'RELEASE_LOCK(')) {
			return '1';
		}
		return str_contains($query, 'FROM wp_clm_public_talks') ? 'talk-1' : null;
	}

	/** @return list<int> */
	public function get_col(string $query): array {
		$this->queries[] = $query;
		return str_contains($query, 'wp_clm_groups') || str_contains($query, 'wp_clm_overseer_groups') ? array(1) : array();
	}

	/** @return array<string,mixed>|null */
	public function get_row(string $query, mixed $output = null): ?array {
		unset($output);
		$this->queries[] = $query;
		if (str_contains($query, 'FROM wp_clm_private_media')) {
			return null;
		}
		if (str_contains($query, 'SELECT date,kind,status,row_version FROM wp_clm_public_talks') && null !== $this->lockedTalkRow) {
			return $this->lockedTalkRow;
		}
		return str_contains($query, 'wp_clm_public_talks') && array() !== $this->talkRow ? $this->talkRow : null;
	}

	/** @return list<array<string,mixed>> */
	public function get_results(string $query, mixed $output = null): array {
		unset($output);
		$this->queries[] = $query;
		return array();
	}

	/** @param array<string,mixed> $data */
	public function insert(string $table, array $data, array $format = array()): int|false {
		unset($format);
		$this->queries[] = 'INSERT INTO ' . $table;
		$this->inserts[] = compact('table', 'data');
		$this->insert_id = 1;
		return 1;
	}

	/** @param array<string,mixed> $data @param array<string,mixed> $where */
	public function update(string $table, array $data, array $where, array $format = array(), array $where_format = array()): int|false {
		unset($format, $where_format);
		if (
			'wp_clm_public_talks' === $table
			&& array_key_exists('row_version', $where)
			&& (int) $where['row_version'] !== (int) ($this->talkRow['row_version'] ?? 0)
		) {
			return 0;
		}
		$this->updates[] = compact('table', 'data', 'where');
		if ('wp_clm_public_talks' === $table && (string) ($where['id'] ?? '') === (string) ($this->talkRow['id'] ?? '')) {
			$this->talkRow = array_merge($this->talkRow, $data);
		}
		return 1;
	}

	/** @param array<string,mixed> $where */
	public function delete(string $table, array $where, array $where_format = array()): int|false {
		unset($where_format);
		$this->deletes[] = compact('table', 'where');
		return 1;
	}

	public function queried(string $fragment): bool {
		foreach ($this->queries as $query) {
			if (str_contains($query, $fragment)) {
				return true;
			}
		}
		return false;
	}

	/** @return list<array{table:string,data:array<string,mixed>,where:array<string,mixed>}> */
	public function updatesContainingVersion(): array {
		return array_values(array_filter(
			$this->updates,
			static fn(array $update): bool => array_key_exists('row_version', $update['data'])
		));
	}

	/** @return array<string,mixed> */
	public function insertFor(string $table): array {
		foreach ($this->inserts as $insert) {
			if ($table === $insert['table']) {
				return $insert['data'];
			}
		}
		throw new RuntimeException('Expected insert was not recorded for ' . $table . '.');
	}
}
