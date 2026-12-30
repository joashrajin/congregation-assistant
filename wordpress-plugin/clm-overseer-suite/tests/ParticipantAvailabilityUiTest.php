<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ParticipantAvailabilityUiTest extends TestCase {
	private string $source;
	private string $styles;
	private string $view;

	protected function setUp(): void {
		$plugin       = dirname( __DIR__ );
		$this->source = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		$this->styles = (string) file_get_contents( $plugin . '/assets/admin.css' );
		$this->view   = $this->section( 'function participantDateLabel', 'function participantDialog' )
			. $this->section( 'async function loadAllParticipantPages', 'async function renderFieldService' );
	}

	public function test_participants_has_an_accessible_dates_view_loaded_with_the_wordpress_session(): void {
		self::assertStringContainsString( "button('Participant list'", $this->view );
		self::assertStringContainsString( "button('Dates & availability'", $this->view );
		self::assertStringContainsString( "role: 'group'", $this->view );
		self::assertStringContainsString( "control.setAttribute('aria-pressed', String(selected))", $this->view );
		self::assertStringContainsString(
			"loadAllParticipantAvailability(),",
			$this->view
		);
		self::assertStringContainsString(
			"api(`\${path}?limit=\${limit}&offset=\${offset}`)",
			$this->view
		);
		self::assertStringContainsString( "'participants/availability'", $this->view );
		self::assertStringContainsString( 'your WordPress login, permissions, and group scope authorize this audited view', $this->view );
		self::assertStringNotContainsString( 'withSensitiveUnlock', $this->view );
	}

	public function test_dates_view_surfaces_membership_away_scope_notes_and_status(): void {
		foreach ( array(
			'Join / leave',
			'Away periods',
			'Joined ',
			'Last day ',
			'Departed',
			'`${meetingDayLabel(\'midweek\')} & ${meetingDayLabel(\'weekend\')}`',
			'Away now',
			'Away upcoming',
			'No away periods',
			'Availability unavailable',
			'Date unavailable',
		) as $label ) {
			self::assertStringContainsString( $label, $this->view );
		}
		self::assertStringContainsString( 'period?.note', $this->view );
		self::assertStringContainsString( "button('Quick edit'", $this->view );
		self::assertStringContainsString( 'participantDateLabel(period?.start)', $this->view );
		self::assertStringContainsString( 'participantMembershipState(row, today)', $this->view );
		self::assertStringContainsString( "phase: 'current'", $this->view );
		self::assertStringContainsString( "participantAwayState(period, today).phase === 'current'", $this->view );
		self::assertStringNotContainsString( "participantAwayState(period, today)[0]", $this->view );
		self::assertStringContainsString( 'row?.availabilityReadable === false', $this->view );
		self::assertStringNotContainsString( 'innerHTML', $this->view );
	}

	public function test_dates_view_avoids_the_summary_fetch_and_fails_closed_without_site_date(): void {
		self::assertStringContainsString(
			'const participantRequest = participantAvailabilityView ? Promise.resolve([]) : loadAllParticipantSummaries();',
			$this->view
		);
		self::assertStringContainsString( 'const today = participantSiteDate(preferences?.siteDate);', $this->view );
		self::assertStringContainsString( "if (!today) return badge('Date unavailable', 'pending');", $this->view );
		self::assertStringContainsString( "if (!today) return { phase: 'unknown', label: 'Date unavailable', kind: 'pending' };", $this->view );
	}

	public function test_dates_view_state_resets_only_when_the_user_returns_to_the_list(): void {
		self::assertStringContainsString( 'let participantAvailabilityView = false;', $this->source );
		self::assertStringContainsString(
			"participantAvailabilityView = false;\n\t\t\trenderParticipants().catch(fail);",
			$this->view
		);
		self::assertStringNotContainsString( 'sensitiveUnlockWasCancelled', $this->view );
		self::assertDoesNotMatchRegularExpression(
			'/participantAvailabilityView\s*=\s*false;\s*await renderParticipants\(\);/',
			$this->view
		);
	}

	public function test_dates_view_has_responsive_table_and_period_styles(): void {
		self::assertMatchesRegularExpression(
			'/\.clm-participant-tabs\s*\{[^}]*flex-wrap:\s*wrap;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-participant-availability-table \.clm-table td\s*\{[^}]*vertical-align:\s*middle;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-away-periods\s*\{[^}]*display:\s*grid;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-table-wrap\s*\{[^}]*overflow-x:\s*auto;/s',
			$this->styles
		);
	}

	private function section( string $start_marker, string $end_marker ): string {
		$start = strpos( $this->source, $start_marker );
		$end   = strpos( $this->source, $end_marker, false === $start ? 0 : $start );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		return substr( $this->source, (int) $start, (int) $end - (int) $start );
	}
}
