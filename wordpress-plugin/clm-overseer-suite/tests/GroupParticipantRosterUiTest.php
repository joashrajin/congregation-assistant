<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class GroupParticipantRosterUiTest extends TestCase {
	private string $source;
	private string $styles;
	private string $groups;
	private string $domain;

	protected function setUp(): void {
		$plugin       = dirname( __DIR__ );
		$this->source = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		$this->styles = (string) file_get_contents( $plugin . '/assets/admin.css' );
		$this->groups = $this->section( 'function groupParticipantRoster', 'function participantFrequencyValue' );
		$this->domain = (string) file_get_contents( $plugin . '/includes/Domain/Groups.php' );
	}

	public function test_groups_load_the_authorized_participant_projection_with_the_group_collection(): void {
		self::assertStringContainsString("api('groups?deleteChecks=1')", $this->groups);
		self::assertStringContainsString("api('groups/participant-rosters')", $this->groups);
		self::assertStringContainsString('The group list is still available.', $this->groups);
		self::assertStringNotContainsString('loadAllParticipantSummaries()', $this->groups);
		self::assertStringContainsString( 'groupCollection(groups, canManage, renderGroups, false, participants)', $this->groups );
		self::assertStringContainsString( 'Participant rosters are restricted to your authorized groups.', $this->groups );
		self::assertStringContainsString( 'if (config.canManageGroupBuilder === true)', $this->groups );
		self::assertStringContainsString( "button('Group builder', () => renderGroupBuilder().catch(fail), true)", $this->groups );
		self::assertStringContainsString( "api('groups/builder/push'", $this->source );
	}

	public function test_each_group_card_has_a_numbered_roster_and_clear_member_markers(): void {
		self::assertStringContainsString( "node('ol', { class: 'clm-group-participant-list' })", $this->groups );
		self::assertStringContainsString( "String(participant?.groupId ?? '') === String(group.id)", $this->groups );
		self::assertStringContainsString( "text: fullName(participant) || 'Unnamed participant'", $this->groups );
		self::assertStringContainsString( "badge('Elder')", $this->groups );
		self::assertStringContainsString( "badge('Ministerial servant')", $this->groups );
		self::assertStringContainsString( "badge('Group overseer', 'active')", $this->groups );
		self::assertStringContainsString( "badge('Group assistant')", $this->groups );
		self::assertStringContainsString( "participant.isBaptized === false", $this->groups );
		self::assertStringContainsString( "badge('Unbaptized publisher', 'pending')", $this->groups );
		self::assertStringContainsString( "badge('Review group', 'pending')", $this->groups );
		self::assertStringContainsString( 'participantMembershipState(participant, today)', $this->groups );
		self::assertStringContainsString( "['inactive', 'departure-overdue', 'departed'].includes(membership.phase)", $this->groups );
		self::assertStringContainsString( "label: 'Departure overdue'", $this->source );
		self::assertStringContainsString( "label: 'Departed'", $this->source );
		self::assertStringContainsString( 'is_ministerial_servant,join_date,leave_date', $this->domain );
		self::assertStringContainsString( "'joinDate'", $this->domain );
		self::assertStringContainsString( "'leaveDate'", $this->domain );
		self::assertStringContainsString( 'No participants are assigned to this group.', $this->groups );
		self::assertStringNotContainsString( 'innerHTML', $this->groups );
	}

	public function test_notice_board_export_is_explicitly_gated_and_binds_an_effective_date(): void {
		self::assertStringContainsString( 'if (config.canExportGroupRoster === true)', $this->groups );
		self::assertStringContainsString( "button('Export notice-board PDF', groupRosterExportDialog, true)", $this->groups );
		self::assertStringContainsString( "button('Export all for elders', () => groupRosterExportDialog('elders'), true)", $this->groups );
		self::assertStringContainsString( "input('effectiveDate', participantSiteDate(config.siteDate) || today, 'date', { required: true })", $this->source );
		self::assertStringContainsString( "type: eldersCopy ? 'group-roster-elders-pdf' : 'group-roster-pdf'", $this->source );
		self::assertStringContainsString( 'People whose last day is before the selected effective date and retired groups are excluded', $this->source );
		self::assertStringContainsString( "'month', 'year', 'months', 'effective_date', 'territory_ids', 'builder_version', 'builder_revision', '_wpnonce'", $this->source );
	}

	public function test_saved_builder_draft_export_is_explicitly_gated_and_version_bound(): void {
		self::assertStringContainsString( 'if (config.canExportGroupRoster === true && config.canManageGroupBuilder === true)', $this->groups );
		self::assertStringContainsString( "button('Download draft roster', () => groupBuilderDraftRosterExportDialog().catch(fail), true)", $this->groups );
		self::assertStringContainsString( "body: JSON.stringify({ type: 'group-roster-builder-draft-pdf', builderVersion, builderRevision, effectiveDate })", $this->source );
		self::assertStringContainsString( "'builder_version'", $this->source );
		self::assertStringContainsString( "'builder_revision'", $this->source );
		self::assertStringContainsString( 'Inactive participants who have not departed are included.', $this->source );
		self::assertStringContainsString( 'Groups staged for retirement are omitted.', $this->source );
		self::assertStringContainsString( 'DRAFT — NOT LIVE', $this->source );
		self::assertStringContainsString( "draftRosterButton.setAttribute('aria-disabled', 'true')", $this->source );
		self::assertStringContainsString( "draftRosterButton.setAttribute('aria-describedby', draftRosterReasonId)", $this->source );
	}

	public function test_rosters_span_the_card_and_collapse_to_one_column_on_small_screens(): void {
		self::assertMatchesRegularExpression(
			'/\.clm-group-roster\s*\{[^}]*grid-column:\s*1\s*\/\s*-1;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-group-participant-list\s*\{[^}]*grid-template-columns:\s*repeat\(auto-fit,\s*minmax\(250px,\s*1fr\)\);/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/@media\s*\(max-width:\s*782px\)[\s\S]*\.clm-group-participant-list\s*\{[^}]*grid-template-columns:\s*1fr;/s',
			$this->styles
		);
	}

	public function test_participant_markers_wrap_without_squeezing_the_name_to_one_character_per_line(): void {
		self::assertMatchesRegularExpression(
			'/\.clm-group-participant-entry\s*\{[^}]*display:\s*flex;[^}]*flex-wrap:\s*wrap;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-group-participant-name\s*\{[^}]*flex:\s*1\s+1\s+120px;[^}]*overflow-wrap:\s*break-word;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-group-participant-markers\s*\{[^}]*flex:\s*0\s+1\s+auto;[^}]*max-width:\s*100%;[^}]*margin-left:\s*auto;/s',
			$this->styles
		);
	}

	public function test_primary_combine_action_uses_a_high_contrast_destructive_palette(): void {
		self::assertStringContainsString(
			"handle.form.querySelector('.clm-actions button')?.classList.add('clm-button-danger')",
			$this->source
		);
		self::assertMatchesRegularExpression(
			'/\.button\.button-primary\.clm-button-danger\s*\{[^}]*border-color:\s*var\(--clm-danger\)\s*!important;[^}]*color:\s*#fff\s*!important;[^}]*background:\s*var\(--clm-danger\)\s*!important;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.button\.button-primary\.clm-button-danger:hover,\s*\.button\.button-primary\.clm-button-danger:focus\s*\{[^}]*color:\s*#fff\s*!important;[^}]*background:\s*#8a2424\s*!important;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.button\.button-primary\.clm-button-danger:focus\s*\{[^}]*box-shadow:\s*0 0 0 1px #fff,\s*0 0 0 3px #8a2424;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.button\.button-primary\.clm-button-danger:active\s*\{[^}]*color:\s*#fff\s*!important;[^}]*background:\s*#691b1b\s*!important;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.button\.button-primary\.clm-button-danger:disabled,\s*\.button\.button-primary\.clm-button-danger\[disabled\]\s*\{[^}]*border-color:\s*#8c8f94\s*!important;[^}]*color:\s*#50575e\s*!important;[^}]*background:\s*#dcdcde\s*!important;/s',
			$this->styles
		);
		self::assertStringContainsString(
			'.clm-button-danger:not(.button-primary)',
			$this->styles
		);
	}

	public function test_destructive_button_color_pairs_meet_wcag_contrast_thresholds(): void {
		self::assertSame( 1, preg_match( '/--clm-danger:\s*(#[0-9a-f]{6});/i', $this->styles, $danger_color ) );
		self::assertGreaterThanOrEqual( 4.5, $this->contrast_ratio( '#ffffff', $danger_color[1] ) );
		self::assertGreaterThanOrEqual( 4.5, $this->contrast_ratio( '#ffffff', '#8a2424' ) );
		self::assertGreaterThanOrEqual( 4.5, $this->contrast_ratio( '#ffffff', '#691b1b' ) );
		self::assertGreaterThanOrEqual( 4.5, $this->contrast_ratio( '#50575e', '#dcdcde' ) );
		self::assertGreaterThanOrEqual( 3.0, $this->contrast_ratio( '#8a2424', '#ffffff' ) );
	}

	public function test_inactive_rows_and_builder_buttons_avoid_opacity_and_meet_wcag_contrast_thresholds(): void {
		self::assertSame( 1, preg_match( '/--clm-bg:\s*(#[0-9a-f]{6});/i', $this->styles, $bg_token ) );
		self::assertSame( 1, preg_match( '/--clm-text:\s*(#[0-9a-f]{6});/i', $this->styles, $text_token ) );
		self::assertSame( 1, preg_match( '/--clm-muted:\s*(#[0-9a-f]{6});/i', $this->styles, $muted_token ) );

		self::assertSame(
			1,
			preg_match( '/\.clm-group-participant-list\s+li\.is-inactive\s*\{([^}]*)\}/s', $this->styles, $roster_inactive )
		);
		self::assertStringNotContainsString( 'opacity', $roster_inactive[1] );
		self::assertMatchesRegularExpression( '/background:\s*var\(--clm-bg\);/', $roster_inactive[1] );
		self::assertSame( 1, preg_match( '/border-bottom:\s*1px\s+dashed\s+(#[0-9a-f]{6});/i', $roster_inactive[1], $roster_border ) );
		self::assertSame( 1, preg_match( '/(?<![-\w])color:\s*(#[0-9a-f]{6});/i', $roster_inactive[1], $roster_color ) );

		self::assertSame(
			1,
			preg_match( '/\.clm-group-builder-person\.is-inactive\s*\{([^}]*)\}/s', $this->styles, $builder_inactive )
		);
		self::assertStringNotContainsString( 'opacity', $builder_inactive[1] );
		self::assertMatchesRegularExpression( '/background:\s*var\(--clm-bg\);/', $builder_inactive[1] );
		self::assertMatchesRegularExpression( '/border-style:\s*dashed;/', $builder_inactive[1] );
		self::assertSame( 1, preg_match( '/border-color:\s*(#[0-9a-f]{6});/i', $builder_inactive[1], $builder_border ) );
		self::assertSame( 1, preg_match( '/(?<![-\w])color:\s*(#[0-9a-f]{6});/i', $builder_inactive[1], $builder_color ) );

		$inactive_pos = strpos( $this->styles, '.clm-group-builder-person.is-inactive' );
		$selected_pos = strpos( $this->styles, '.clm-group-builder-person.is-selected' );
		$conflict_pos = strpos( $this->styles, '.clm-group-builder-person.has-conflict' );
		self::assertNotFalse( $inactive_pos );
		self::assertNotFalse( $selected_pos );
		self::assertNotFalse( $conflict_pos );
		self::assertLessThan( $selected_pos, $inactive_pos );
		self::assertLessThan( $conflict_pos, $inactive_pos );

		self::assertSame( 1, preg_match( '/\.clm-badge\s*\{([^}]*)\}/s', $this->styles, $badge_base ) );
		self::assertMatchesRegularExpression( '/color:\s*var\(--clm-text\);/', $badge_base[1] );
		self::assertSame( 1, preg_match( '/background:\s*(#[0-9a-f]{6});/i', $badge_base[1], $badge_bg ) );

		// Text and marker contrast >= 4.5:1 (WCAG 2.2 SC 1.4.3).
		self::assertGreaterThanOrEqual( 4.5, $this->contrast_ratio( $roster_color[1], $bg_token[1] ) );
		self::assertGreaterThanOrEqual( 4.5, $this->contrast_ratio( $builder_color[1], $bg_token[1] ) );
		self::assertGreaterThanOrEqual( 4.5, $this->contrast_ratio( $muted_token[1], '#ffffff' ) );
		self::assertGreaterThanOrEqual( 4.5, $this->contrast_ratio( $muted_token[1], $bg_token[1] ) );
		self::assertGreaterThanOrEqual( 4.5, $this->contrast_ratio( $text_token[1], $badge_bg[1] ) );

		// Dashed border non-text contrast >= 3.0:1 against white and surface background (WCAG 2.2 SC 1.4.11).
		self::assertGreaterThanOrEqual( 3.0, $this->contrast_ratio( $roster_border[1], '#ffffff' ) );
		self::assertGreaterThanOrEqual( 3.0, $this->contrast_ratio( $roster_border[1], $bg_token[1] ) );
		self::assertGreaterThanOrEqual( 3.0, $this->contrast_ratio( $builder_border[1], '#ffffff' ) );
		self::assertGreaterThanOrEqual( 3.0, $this->contrast_ratio( $builder_border[1], $bg_token[1] ) );

		// Status badge variants remain >= 4.5:1 at full opacity inside inactive containers.
		foreach ( array( 'pending', 'sensitive', 'active', 'inactive' ) as $variant ) {
			self::assertSame(
				1,
				preg_match( '/\.clm-badge\.is-' . $variant . '\s*\{([^}]*)\}/s', $this->styles, $variant_rule ),
				'Expected .clm-badge.is-' . $variant . ' rule in admin.css.'
			);
			self::assertSame( 1, preg_match( '/color:\s*(#[0-9a-f]{6});/i', $variant_rule[1], $variant_fg ) );
			self::assertSame( 1, preg_match( '/background:\s*(#[0-9a-f]{6});/i', $variant_rule[1], $variant_bg ) );
			self::assertGreaterThanOrEqual(
				4.5,
				$this->contrast_ratio( $variant_fg[1], $variant_bg[1] ),
				'.clm-badge.is-' . $variant . ' must meet 4.5:1 contrast.'
			);
		}
	}

	public function test_group_reordering_uses_a_compact_svg_grip_with_clear_interaction_states(): void {
		self::assertStringContainsString( "class: 'clm-group-drag-handle'", $this->groups );
		self::assertStringContainsString( 'dragGripIcon()', $this->groups );
		self::assertStringNotContainsString( "text: '⋮⋮'", $this->groups );
		self::assertStringContainsString( '.clm-group-drag-handle:not(.is-disabled):hover', $this->styles );
		self::assertStringContainsString( 'setGroupOrderBusyState(container, true);', $this->source );
		self::assertStringContainsString( "handle.classList.toggle('is-disabled', busy)", $this->source );
		self::assertStringContainsString( "handle.setAttribute('draggable', busy ? 'false' : 'true')", $this->source );
		self::assertStringContainsString( "setGroupOrderBusyState(container, false);", $this->source );
		self::assertStringContainsString( '.clm-group-row.is-dragging .clm-group-drag-handle', $this->styles );
		self::assertMatchesRegularExpression(
			'/\\.clm-group-drag-handle,\\s*\\.clm-rotation-drag-handle\\s*\\{[^}]*border:\\s*1px solid transparent;[^}]*border-radius:\\s*8px;/s',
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

	private function contrast_ratio( string $foreground, string $background ): float {
		$foreground_luminance = $this->relative_luminance( $foreground );
		$background_luminance = $this->relative_luminance( $background );
		$lighter              = max( $foreground_luminance, $background_luminance );
		$darker               = min( $foreground_luminance, $background_luminance );

		return ( $lighter + 0.05 ) / ( $darker + 0.05 );
	}

	private function relative_luminance( string $hex ): float {
		$channels = array_map(
			static function ( string $channel ): float {
				$value = hexdec( $channel ) / 255;
				return $value <= 0.04045 ? $value / 12.92 : ( ( $value + 0.055 ) / 1.055 ) ** 2.4;
			},
			str_split( ltrim( $hex, '#' ), 2 )
		);

		return ( 0.2126 * $channels[0] ) + ( 0.7152 * $channels[1] ) + ( 0.0722 * $channels[2] );
	}
}
