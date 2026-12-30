<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class EmergencyAdminUiTest extends TestCase {
	private string $source;

	protected function setUp(): void {
		$this->source = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
	}

	public function test_family_setup_uses_plain_language_and_no_relationship_column(): void {
		$start = strpos( $this->source, 'function emergencyFamilyDialog' );
		$end   = strpos( $this->source, 'async function editEmergencyFamily', $start );
		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$dialog = substr( $this->source, $start, $end - $start );

		self::assertStringContainsString( "openDialog(row ? 'Edit family' : 'Add family'", $dialog );
		self::assertStringContainsString( "['Include', 'Participant', 'Primary contact', 'Can send reports']", $dialog );
		self::assertStringNotContainsString( 'Add emergency family', $this->source );
		self::assertStringNotContainsString( 'Relationship for ${fullName(participant)}', $dialog );
		self::assertStringNotContainsString( "input(`relationship_", $dialog );
	}

	public function test_hidden_legacy_member_relationships_survive_family_edits(): void {
		$start = strpos( $this->source, 'function emergencyFamilyDialog' );
		$end   = strpos( $this->source, 'async function editEmergencyFamily', $start );
		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$dialog = substr( $this->source, $start, $end - $start );

		self::assertStringContainsString( "const relationship = String(current?.relationship || '')", $dialog );
		self::assertStringContainsString( 'relationship: control.relationship', $dialog );
		self::assertStringNotContainsString( 'relationship: control.relationship.value', $dialog );
	}

	public function test_public_form_keeps_the_separate_emergency_contact_relationship(): void {
		$template = (string) file_get_contents( dirname( __DIR__ ) . '/templates/public-form.php' );

		self::assertStringContainsString( "'Relationship (optional)'", $template );
		self::assertStringContainsString( 'name="emergencyContactRelationship"', $template );
	}

	public function test_primary_contact_invite_flow_explains_manual_delivery(): void {
		self::assertStringContainsString( "button('Invite primary contact'", $this->source );
		self::assertStringContainsString( "button('Manage invite'", $this->source );
		self::assertStringContainsString( 'function emergencyPrimaryContact(family)', $this->source );
		self::assertStringContainsString( 'showInvite(result, primaryName, refresh)', $this->source );
		self::assertStringContainsString( 'Creating this invitation does not send an email.', $this->source );
		self::assertStringContainsString( 'No email was sent. Copy or share this one-time link with ${recipient}', $this->source );
		self::assertStringContainsString( "emergencyInvite ? 'Copy invite link' : 'Copy link'", $this->source );
		self::assertStringContainsString( "button('Share invite'", $this->source );
		self::assertStringContainsString( 'it does not send an email automatically.', $this->source );
	}

	public function test_once_only_invite_is_shown_after_the_creator_closes_and_cannot_be_accidentally_dismissed(): void {
		self::assertStringContainsString( 'setTimeout(() => {', $this->source );
		self::assertStringContainsString( 'showInvite(result, primaryName, refresh)', $this->source );
		self::assertStringContainsString( 'Promise.resolve().then(onHandled).catch', $this->source );
		self::assertStringContainsString( '{ hideCancel: true, dismissible: false }', $this->source );
		self::assertStringContainsString( "button('I copied it manually'", $this->source );
		self::assertStringContainsString( 'The link cannot be shown again. Continue only if you copied it.', $this->source );
		self::assertStringContainsString( 'cancelled && (submitting || options.dismissible === false)', $this->source );
	}

	public function test_active_and_expired_invites_have_safe_state_aware_actions(): void {
		self::assertStringContainsString( 'function emergencyInviteIsActive(invite)', $this->source );
		self::assertStringContainsString( "badge('Expired', 'inactive')", $this->source );
		self::assertStringContainsString( 'const revoke = active ?', $this->source );
		self::assertStringContainsString( 'family.hasActiveInvite', $this->source );
		self::assertStringContainsString( "button('Manage invite'", $this->source );
		self::assertStringContainsString( "button('Invite primary contact'", $this->source );
		self::assertStringContainsString( 'Revoke it before creating another link.', $this->source );
	}

	public function test_missing_primary_contact_opens_the_family_editor_without_hiding_invite_history(): void {
		$start = strpos( $this->source, 'async function inviteEmergencyPrimaryContact' );
		$end   = strpos( $this->source, 'function addressFields', $start );
		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$workflow = substr( $this->source, $start, $end - $start );

		self::assertStringContainsString( 'if (!emergencyPrimaryContact(detail))', $workflow );
		self::assertStringContainsString( 'The family editor is open so you can select one.', $workflow );
		self::assertStringContainsString( 'emergencyFamilyDialog(detail, groups, participants, renderEmergency)', $workflow );
		self::assertStringContainsString( 'Existing invitations remain available to review or revoke.', $workflow );
		self::assertStringContainsString( "button('Choose primary contact'", $workflow );
	}

	public function test_public_talks_no_longer_create_speaker_invites_but_the_link_dialog_stays(): void {
		// Visiting speakers are entered by hand; the talk list no longer issues invitations.
		self::assertStringNotContainsString( '.then(showInvite)', $this->source );
		self::assertStringNotContainsString( "button('Create invite'", $this->source );
		// Emergency invitations still use the generic one-time link dialog.
		self::assertStringContainsString( "'This secret link is displayed once. Send it only to the intended person.'", $this->source );
		self::assertStringContainsString( "emergencyInvite ? `Invite ready for \${recipient}` : 'Invitation created'", $this->source );
	}
}
