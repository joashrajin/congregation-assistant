<?php
/**
 * Roles & Access participant-link UI regression tests.
 *
 * @package CLM_Overseer_Suite
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Protect the explicit account-link workflow and minimized route contract.
 */
final class AccountLinkUiTest extends TestCase {
	/**
	 * The directory is read-only and mutations accept only the link contract.
	 */
	public function test_access_routes_expose_a_minimized_directory_and_strict_link_write_contract(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture source inspection.
		$routes = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Routes.php' );

		self::assertStringContainsString(
			"self::route( '/access/participants', 'GET', 'clm_manage_access'",
			$routes
		);
		self::assertStringContainsString(
			"self::route( '/access/users/(?P<user_id>\\d+)/participant-link', 'PUT', 'clm_manage_access'",
			$routes
		);
		self::assertStringContainsString(
			"Controller::body( \$r, array( 'participantId', 'expectedRevision' ), 2048 )",
			$routes
		);
	}

	/**
	 * Linking stays deliberate, one-to-one, privacy-aware, and revisioned.
	 */
	public function test_access_directory_uses_an_explicit_one_to_one_participant_link_workflow(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture source inspection.
		$client = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		$start  = strpos( $client, 'function participantLinkStatus' );
		$end    = strpos( $client, 'function accessDialog', $start );

		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$linking = substr( $client, $start, $end - $start );

		self::assertStringContainsString( "api('access/participants')", $linking );
		self::assertStringContainsString( '/participant-link`', $linking );
		self::assertStringContainsString( 'expectedRevision: link.revision ?? null', $linking );
		self::assertStringContainsString( 'disabled: linkedToOther || (outsideTargetScope && !isCurrent)', $linking );
		self::assertStringContainsString( 'Linked participant (restricted)', $linking );
		self::assertStringContainsString( 'Keep the current restricted link', $linking );
		self::assertStringContainsString( 'It is never inferred from the account name or email', $linking );
		self::assertStringContainsString( 'grants no WordPress role, group, or record access', $linking );
		self::assertStringContainsString( 'disconnects only administrator app sessions that depend on the link', $linking );
		self::assertStringContainsString( 'Independent territory-only phones stay connected', $linking );
		self::assertStringContainsString( 'disconnect them separately under Mobile App if needed', $linking );
		self::assertStringContainsString( 'result?.rePairRequired === false', $linking );
		self::assertStringContainsString( 'no phone connection changed', $linking );
		self::assertStringContainsString( 'Link-dependent administrator phones were disconnected', $linking );
		self::assertStringContainsString( 'await refreshAfterParticipantLinkWrite(refresh, successMessage)', $linking );
		self::assertStringContainsString( "'Linked participant', 'Special duties', 'Included access'", $linking );
	}

	/**
	 * A committed link is not reported as failed when only the directory reload fails.
	 */
	public function test_committed_link_refresh_failure_closes_with_reload_and_repair_guidance(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture source inspection.
		$client = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		$start  = strpos( $client, 'async function refreshAfterParticipantLinkWrite' );
		$end    = strpos( $client, 'function participantLinkDialog', $start );

		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$refresh = substr( $client, $start, $end - $start );

		self::assertStringContainsString( 'await refresh()', $refresh );
		self::assertStringContainsString( 'notice(successMessage)', $refresh );
		self::assertStringContainsString( '} catch {', $refresh );
		self::assertStringContainsString( 'The Roles & Access list could not refresh.', $refresh );
		self::assertStringContainsString( 'Reload this page before making another access change.', $refresh );
		self::assertStringContainsString( "'warning'", $refresh );
		self::assertStringContainsString( 'return false', $refresh );
		self::assertStringNotContainsString( 'throw', $refresh );
	}

	/**
	 * A current link that the link directory no longer lists stays selected.
	 *
	 * The directory lists only current participants, so someone past their
	 * last day is left out while an account linked to them keeps the link. The
	 * dialog adds that link back as "currently linked but unavailable" and
	 * selects it. Without it the select falls back to its first option, "Not
	 * linked — remove the current link", and saving would remove the link.
	 */
	public function test_link_dialog_keeps_a_current_link_hidden_from_the_directory_selected(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture source inspection.
		$server = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Rest/Oversight.php' );
		$start  = strpos( $server, 'public static function linkable_participants' );
		$end    = strpos( $server, 'public static function update_participant_link', $start );

		self::assertIsInt( $start );
		self::assertIsInt( $end );
		self::assertStringContainsString(
			'AND (p.leave_date IS NULL OR p.leave_date >= %s)',
			substr( $server, $start, $end - $start ),
			'The link directory leaves out people past their last day.'
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture source inspection.
		$client = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );
		$start  = strpos( $client, 'function participantLinkDialog' );
		$end    = strpos( $client, 'function specialAssignmentStatus', $start );

		self::assertIsInt( $start );
		self::assertIsInt( $end );
		$dialog = substr( $client, $start, $end - $start );

		// "Not linked" is preselected only for an account without a link.
		self::assertStringContainsString( "text: link.linked ? 'Not linked — remove the current link' : 'Not linked',", $dialog );
		self::assertStringContainsString( "selected: !link.linked ? 'selected' : null", $dialog );
		self::assertStringContainsString( "const currentParticipantId = link.restricted ? null : String(link.participantId || '');", $dialog );
		self::assertStringContainsString( 'let currentListed = false;', $dialog );

		$listed   = strpos( $dialog, 'if (isCurrent) currentListed = true;' );
		$fallback = strpos( $dialog, 'if (link.linked && !link.restricted && currentParticipantId && !currentListed) {' );
		self::assertIsInt( $listed );
		self::assertIsInt( $fallback );
		self::assertGreaterThan( $listed, $fallback, 'The fallback must run after every listed participant was checked.' );
		$fallback_end = strpos( $dialog, 'const selection = canLink', $fallback );
		self::assertIsInt( $fallback_end );
		$added = substr( $dialog, $fallback, $fallback_end - $fallback );

		self::assertStringContainsString( 'participantControl.append(node(\'option\', {', $added );
		self::assertStringContainsString( 'value: currentParticipantId,', $added );
		self::assertStringContainsString(
			"text: `\${link.displayName || 'Current participant'}\${link.groupLabel ? ` — \${link.groupLabel}` : ''} (currently linked but unavailable)`,",
			$added
		);
		self::assertStringContainsString( "selected: 'selected'", $added );

		// Saving unchanged sends that same participant, which the server keeps
		// as it is (no re-pairing) even after their last day.
		self::assertStringContainsString( "String(form.elements.participantId?.value || '')", $dialog );
		self::assertStringContainsString( "const participantId = rawParticipantId === '' ? null : rawParticipantId;", $dialog );
	}

	/**
	 * Connected administrator devices name a linked participant when disclosed.
	 */
	public function test_connected_admin_device_identifies_its_linked_participant_when_available(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture source inspection.
		$client = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin-app.js' );

		self::assertStringContainsString( 'const adminName = device.ownerName || device.participantName;', $client );
		self::assertStringContainsString( '` · linked to ${device.participantName}`', $client );
		self::assertStringContainsString( "adminName ? `Administrator — \${adminName}` : 'Administrator'", $client );
		self::assertStringContainsString( '(paired by ${device.pairedByName})', $client );
	}
}
