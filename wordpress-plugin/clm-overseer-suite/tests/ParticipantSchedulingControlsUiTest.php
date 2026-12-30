<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ParticipantSchedulingControlsUiTest extends TestCase {
	private string $source;
	private string $styles;
	private string $dialog;
	private string $list;

	protected function setUp(): void {
		$plugin       = dirname( __DIR__ );
		$this->source = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		$this->styles = (string) file_get_contents( $plugin . '/assets/admin.css' );
		$this->dialog = $this->section( 'function participantFrequencyValue', 'async function editParticipant' );
		$this->list   = $this->section( 'async function renderParticipants', 'async function renderFieldService' );
	}

	public function test_experience_rating_is_a_named_five_level_select(): void {
		foreach ( array( '1 — Beginner', '2 — Basic', '3 — Intermediate', '4 — Advanced', '5 — Experienced' ) as $label ) {
			self::assertStringContainsString( $label, $this->source );
		}
		self::assertStringContainsString( "field('Experience rating', select('rating', participantRatingOptions, row?.rating ?? 1, { required: true }))", $this->dialog );
		self::assertStringNotContainsString( "input('rating'", $this->dialog );
		self::assertStringContainsString( 'body.rating = Number(body.rating)', $this->dialog );
	}

	public function test_frequency_presets_cover_meeting_and_support_without_losing_custom_values(): void {
		foreach ( array( 'Never auto-assign (0%)', 'Rarely (25%)', 'Reduced (50%)', 'Often (75%)', 'Normal (100%)' ) as $label ) {
			self::assertStringContainsString( $label, $this->source );
		}
		self::assertStringContainsString( "field('Auto-assignment frequency', select('recommendationPercentage', participantFrequencyOptions(frequency), frequency, { required: true }))", $this->dialog );
		self::assertStringContainsString( 'Existing custom setting (${selected}%)', $this->dialog );
		self::assertStringContainsString( 'automatic meeting-program and support-roster selection', $this->dialog );
		self::assertStringContainsString( 'body.recommendationPercentage = Number(body.recommendationPercentage)', $this->dialog );
		self::assertStringContainsString( 'meeting-program and support-roster auto-assignment frequency', $this->list );
		self::assertStringNotContainsString( "input('recommendationPercentage'", $this->dialog );
	}

	public function test_publisher_record_fields_are_editable_only_for_roster_managers(): void {
		self::assertStringContainsString( "node('legend', { text: 'Publisher record (S-21)' })", $this->dialog );
		foreach ( array( "input('dateOfBirth'", "input('baptismDate'", "select('hope'", "select('pioneerStatus'", "checkbox('isContinuousAuxiliary'", "checkbox('isDeaf'", "checkbox('isBlind'", "checkbox('isIncarcerated'" ) as $control ) {
			self::assertStringContainsString( $control, $this->dialog );
		}
		self::assertStringContainsString( "row.publisherRecordVisible !== false && privateFieldsReadable", $this->dialog );
		self::assertStringContainsString( 'for (const key of participantPublisherRecordPrivateFields) delete body[key];', $this->dialog );
		self::assertStringContainsString( "if (!baptized) pioneerControl.value = 'none';", $this->dialog );
		self::assertStringContainsString( 'continuousAuxiliaryControl.disabled = !baptized || ongoingPioneer;', $this->dialog );
		self::assertStringContainsString( "if (pioneerControl.disabled) body.pioneerStatus = 'none';", $this->dialog );
		self::assertGreaterThanOrEqual( 2, substr_count( $this->list, 'participantPioneerBadge(row)' ), 'Pioneer service is shown to roster viewers and managers alike.' );
		foreach ( array( "['regular', 'Regular pioneer']", "['special', 'Special pioneer']", "['field_missionary', 'Field missionary']", "['other_sheep', 'Other sheep']", "['anointed', 'Anointed']" ) as $option ) {
			self::assertStringContainsString( $option, $this->source );
		}
	}

	public function test_meeting_part_exclusion_is_distinct_from_global_activity(): void {
		self::assertStringContainsString( "checkbox('active', 'Active across Congregation Assistant'", $this->dialog );
		self::assertStringContainsString( 'Active is global.', $this->dialog );
		// Field Service keeps listing an inactive publisher (Active off, no last day) so a returning report can be recorded.
		self::assertStringContainsString( 'Field Service still lists them as Inactive, so a report can be recorded if they start reporting again, until a last day in the congregation is set.', $this->dialog );
		self::assertStringContainsString( "field('Last day in congregation', input('leaveDate'", $this->dialog );
		self::assertStringContainsString( 'date-aware rosters and planning exclude them and show Departure overdue', $this->dialog );
		self::assertStringContainsString( 'opens the move-out checklist before finalizing', $this->dialog );
		self::assertStringContainsString( 'removes them from active-only tools, and changes the status to Departed', $this->dialog );
		self::assertStringContainsString( "checkbox('isExcludedFromMeetingParts', 'Do not use for meeting parts'", $this->dialog );
		self::assertStringContainsString( 'blocks both manual and automatic meeting-part assignments', $this->dialog );
		self::assertStringContainsString( 'or change support-roster, field-service, service-schedule, public-talk, or reporting eligibility', $this->dialog );
	}

	public function test_departure_actions_preserve_history_and_restore_membership_explicitly(): void {
		self::assertStringContainsString( 'function markParticipantDeparted(row)', $this->source );
		self::assertStringNotContainsString( 'completeParticipantDeparture', $this->source );
		self::assertStringContainsString( "JSON.stringify({ active: false, leaveDate })", $this->source );
		self::assertStringContainsString( 'function restoreDepartedParticipant(row)', $this->source );
		self::assertStringContainsString( "JSON.stringify({ active: true, leaveDate: null })", $this->source );
		self::assertStringContainsString( "button('Mark departed'", $this->list );
		self::assertStringContainsString( "button('Restore as active'", $this->list );
		self::assertStringContainsString( 'Departed participants cannot be bulk activated.', $this->list );
		self::assertStringContainsString( "{ label: 'Status', control: statusSelect }", $this->list );
	}

	public function test_baptized_status_defaults_safely_and_is_visible_in_lists_and_bulk_actions(): void {
		self::assertStringContainsString( "checkbox('isBaptized', 'Baptized publisher', row ? row.isBaptized !== false : true)", $this->dialog );
		self::assertStringContainsString( 'Group-list exports mark that person as UBP.', $this->dialog );
		self::assertStringContainsString( "row?.isBaptized === false ? badge('Unbaptized', 'pending') : badge('Baptized', 'active')", $this->dialog );
		self::assertGreaterThanOrEqual( 2, substr_count( $this->list, 'participantBaptismBadge(row)' ) );
		self::assertStringContainsString( "['baptized', 'Mark as baptized']", $this->list );
		self::assertStringContainsString( "['unbaptized', 'Mark as unbaptized']", $this->list );
		self::assertStringContainsString( 'patch = { isBaptized: baptized }', $this->list );
		self::assertStringContainsString( 'Their names will be marked UBP on the group-list export.', $this->list );
	}

	public function test_approved_work_is_split_into_assignment_student_sound_and_security_groups(): void {
		self::assertStringContainsString( "const approvalGroups = () => [", $this->source );
		self::assertStringContainsString( "['Assignments', [", $this->source );
		self::assertStringContainsString( "['Student assignments', [", $this->source );
		self::assertStringContainsString( "['Sound', [", $this->source );
		self::assertStringContainsString( "['Security', [", $this->source );
		$student_start = strpos( $this->source, "['Student assignments', [" );
		$assignments_start = strpos( $this->source, "['Assignments', [" );
		$sound_start   = strpos( $this->source, "['Sound', [", false === $student_start ? 0 : $student_start );
		self::assertNotFalse( $assignments_start );
		self::assertNotFalse( $student_start );
		self::assertNotFalse( $sound_start );
		$assignments_group = substr( $this->source, (int) $assignments_start, (int) $student_start - (int) $assignments_start );
		$student_group = substr( $this->source, (int) $student_start, (int) $sound_start - (int) $student_start );
		self::assertStringContainsString( "['isApprovedWhatWouldYouSay', 'What Would You Say?']", $assignments_group );
		self::assertStringNotContainsString( 'isApprovedWhatWouldYouSay', $student_group );
		foreach ( array( 'isApprovedBibleReading', 'isApprovedConversation', 'isApprovedFollowUp', 'isApprovedMakingDisciples', 'isApprovedExplainingBeliefs', 'isApprovedTalk' ) as $field ) {
			self::assertStringContainsString( $field, $student_group );
		}
		self::assertStringContainsString( "['isApprovedBibleReading', 'Bible Reading']", $student_group );
		self::assertStringContainsString( "['isApprovedTalk', 'Student Talk']", $student_group );
		self::assertStringNotContainsString( '(male only)', $this->source );
		self::assertStringNotContainsString( 'can only be approved for male participants', $this->source );
		self::assertStringContainsString( "['isApprovedSoundControl', 'Sound Control'], ['isApprovedPlatform', 'Platform']", $this->source );
		self::assertStringContainsString( "['isApprovedRovingMic', 'Roving Microphone']", $this->source );
		self::assertStringContainsString( "['isApprovedHallAttendant', 'Hall Attendant']", $this->source );
		self::assertStringContainsString( "['isApprovedParkingAttendant', 'Parking Attendant']", $this->source );
		self::assertStringContainsString( 'approvalGroups().map(([groupLabel, fields])', $this->dialog );
		self::assertStringContainsString( "const maleOnlyApprovalFields = new Set(['isApprovedBibleReading', 'isApprovedTalk'])", $this->source );
		self::assertStringContainsString( "const appointedOnlyApprovalFields = new Set(['isApprovedWhatWouldYouSay', 'isApprovedCounselor'])", $this->source );
		self::assertStringContainsString( "genderControl.addEventListener('change', syncMaleOnlyApprovals)", $this->dialog );
		self::assertStringContainsString( 'if (!male) control.checked = false', $this->dialog );
		self::assertStringContainsString( 'control.disabled = !male', $this->dialog );
		self::assertStringContainsString( "genderControl.value === 'M' && Boolean(elderControl?.checked || ministerialServantControl?.checked)", $this->dialog );
		self::assertStringContainsString( "elderControl?.addEventListener('change', syncAppointedOnlyApprovals)", $this->dialog );
		self::assertStringContainsString( "ministerialServantControl?.addEventListener('change', syncAppointedOnlyApprovals)", $this->dialog );
		self::assertStringContainsString( 'if (!appointed) control.checked = false', $this->dialog );
		self::assertStringContainsString( 'control.disabled = !appointed', $this->dialog );
		self::assertStringNotContainsString( "text: 'Approved assignments'", $this->dialog );
	}

	public function test_away_dates_use_structured_controls_instead_of_raw_json(): void {
		self::assertStringContainsString( 'function participantAwayEditor(initialPeriods, availabilityReadable = true, privateFieldsReadable = true, appAddedFlags = [])', $this->dialog );
		self::assertStringContainsString( 'const awayEditor = participantAwayEditor(', $this->dialog );
		self::assertStringContainsString( 'row ? row.awayPeriods : []', $this->dialog );
		// Periods the publisher added in the app are tagged, and stay four-key objects when saved.
		self::assertStringContainsString( 'row ? row.awayPeriodsAddedInApp : []', $this->dialog );
		self::assertStringContainsString( "addedInApp.has(period) ? badge('Added in the app') : null", $this->dialog );
		// A form opened before the publisher added dates in the app can't remove them.
		self::assertStringContainsString( 'body.expectedAwayPeriodsVersion = row.awayPeriodsVersion;', $this->dialog );
		foreach ( array( 'Away dates', 'Add away period', 'No away dates added', 'Away dates are unavailable', 'From', 'To', 'Applies to', 'Note (optional)', 'Remove' ) as $label ) {
			self::assertStringContainsString( $label, $this->dialog );
		}
		self::assertStringContainsString( 'if (!row || awayEditor.isDirty()) body.awayPeriods = awayEditor.value()', $this->dialog );
		self::assertStringContainsString( "if (row && String(body.notes ?? '') === initialNotes) delete body.notes", $this->dialog );
		self::assertStringNotContainsString( "field('Away periods JSON'", $this->dialog );
		self::assertStringNotContainsString( "jsonArray(form.elements.awayPeriods.value, 'Away periods')", $this->dialog );
		self::assertStringNotContainsString( 'clm-json-editor', $this->dialog );
	}

	public function test_unreadable_private_payload_disables_every_private_control_without_blocking_other_edits(): void {
		self::assertStringContainsString( 'const privateFieldsReadable = row?.privateFieldsReadable !== false', $this->dialog );
		self::assertStringContainsString( 'privateFieldsReadable && row?.availabilityReadable !== false', $this->dialog );
		self::assertStringContainsString( 'disabled: !privateFieldsReadable', $this->dialog );
		self::assertStringContainsString( "'aria-describedby': !privateFieldsReadable ? awayEditor.unavailableId : null", $this->dialog );
		self::assertStringContainsString( 'Private notes and away dates are unavailable', $this->dialog );
		self::assertStringContainsString( 'encrypted private details could not be read safely', $this->dialog );
	}

	public function test_away_editor_preserves_legacy_scope_meaning_and_validates_date_ranges(): void {
		self::assertStringContainsString( "value === 'midweek' || value === 'thursday'", $this->dialog );
		self::assertStringContainsString( "value === 'weekend' || value === 'sunday'", $this->dialog );
		foreach ( array( "['both', 'Both meetings']", "['midweek', `\${meetingDayLabel('midweek')} meeting only`]", "['weekend', `\${meetingDayLabel('weekend')} meeting only`]" ) as $option ) {
			self::assertStringContainsString( $option, $this->dialog );
		}
		self::assertStringNotContainsString( 'max: period.end || null', $this->dialog );
		self::assertStringContainsString( 'min: period.start || null', $this->dialog );
		self::assertStringContainsString( 'if (startControl.value && (!endControl.value || endControl.value < startControl.value)) endControl.value = startControl.value', $this->dialog );
		self::assertStringContainsString( 'const start = participantSiteDate(controls?.start.value ?? period.start)', $this->dialog );
		self::assertStringContainsString( 'if (start > end)', $this->dialog );
		self::assertStringContainsString( 'const noteLength = participantAwayTextLength(note)', $this->dialog );
		self::assertStringNotContainsString( '.slice(0, 200)', $this->dialog );
		self::assertStringNotContainsString( 'maxlength: 200', $this->dialog );
	}

	public function test_away_editor_is_accessible_and_responsive(): void {
		self::assertStringContainsString( "class: 'clm-fieldset clm-away-editor'", $this->dialog );
		self::assertStringContainsString( "role: 'group'", $this->dialog );
		self::assertStringContainsString( "'aria-label': `Away period \${number}`", $this->dialog );
		self::assertStringContainsString( 'removeAction.setAttribute(\'aria-label\', `Remove away period ${number}`)', $this->dialog );
		self::assertStringContainsString( "class: 'clm-sr-only'", $this->dialog );
		self::assertStringContainsString( "changeMessage.setAttribute('aria-atomic', 'true')", $this->dialog );
		self::assertStringContainsString( 'announce(`Away period ${number} removed.`)', $this->dialog );
		self::assertMatchesRegularExpression(
			'/\.clm-away-editor,\s*\.clm-away-editor \*\s*\{[^}]*box-sizing:\s*border-box;/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/\.clm-away-editor-fields\s*\{[^}]*display:\s*grid;[^}]*grid-template-columns:\s*minmax\(135px,/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/@media \(max-width:\s*782px\).*?\.clm-away-editor-fields\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\);/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/@media \(max-width:\s*782px\).*?\.clm-away-editor-remove\.button\s*\{[^}]*min-height:\s*44px;/s',
			$this->styles
		);
	}

	public function test_lists_and_bulk_actions_surface_all_controls(): void {
		self::assertGreaterThanOrEqual( 2, substr_count( $this->list, 'participantFrequencyBadge(row)' ) );
		self::assertGreaterThanOrEqual( 2, substr_count( $this->list, 'participantMeetingPartsBadge(row)' ) );
		self::assertStringContainsString( "badge('Not excluded', 'active')", $this->dialog );
		foreach ( array( 'meeting_parts_exclude', 'meeting_parts_allow', 'frequency_0', 'frequency_25', 'frequency_50', 'frequency_75', 'frequency_100' ) as $action ) {
			self::assertStringContainsString( "['{$action}',", $this->list );
		}
		self::assertStringContainsString( 'patch = { isExcludedFromMeetingParts: excluded }', $this->list );
		self::assertStringContainsString( 'patch = { recommendationPercentage: frequency }', $this->list );
		self::assertStringNotContainsString( 'innerHTML', $this->dialog . $this->list );
	}

	public function test_wider_table_remains_horizontally_scrollable(): void {
		self::assertMatchesRegularExpression( '/\.clm-table-wrap\s*\{[^}]*overflow-x:\s*auto;/s', $this->styles );
	}

	public function test_participant_rows_vertically_center_text_badges_and_actions(): void {
		self::assertMatchesRegularExpression(
			'/\.clm-participant-table \.clm-table td\s*\{[^}]*vertical-align:\s*middle;/s',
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
