<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ServiceScheduleUiRegressionTest extends TestCase {
	public function test_ui_exposes_three_schedule_types_and_versioned_mutations(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		self::assertStringContainsString("kind: 'cart_group'", $source);
		self::assertStringContainsString("kind: 'weekday_group_lead'", $source);
		self::assertStringContainsString("kind: 'first_week_afternoon_lead'", $source);
		self::assertStringContainsString('expectedVersion: Number(versionControl.value || 0)', $source);
		self::assertStringContainsString('expectedToken: revisionState.stateToken', $source);
		self::assertStringContainsString('dateControl.disabled = true', $source);
		self::assertStringContainsString("await api('service-schedule', { method: 'PUT'", $source);
		self::assertStringContainsString("'service-schedule': renderServiceSchedule", $source);
	}

	public function test_rotation_is_an_overseer_hint_not_a_hard_block(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'function serviceScheduleAdjacentWeekKeys');
		$end = strpos($source, 'async function renderServiceSchedule');
		self::assertIsInt($start);
		self::assertIsInt($end);
		$service = substr($source, $start, $end - $start);
		self::assertStringContainsString('new Map([-7, 7].map((offset)', $service);
		self::assertStringContainsString('Repeating a cart group is allowed.', $service);
		self::assertStringContainsString('Repeating a weekday lead is allowed; review the workload before saving.', $service);
		self::assertStringContainsString('option.disabled = false', $service);
		self::assertStringNotContainsString('consecutive_assignment_conflict', $service);
	}

	public function test_copy_preview_marks_every_missing_week_without_direct_whatsapp_contact(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		self::assertStringContainsString('function serviceScheduleExpectedWeeklySlots(data, kind)', $source);
		self::assertStringContainsString("const assignee = item", $source);
		self::assertStringContainsString(": 'UNASSIGNED'", $source);
		self::assertStringContainsString('Congregation Assistant does not contact any messaging provider directly.', $source);
		self::assertStringNotContainsString('Copy for WhatsApp', $source);
		self::assertStringNotContainsString('innerHTML', substr(
			$source,
			(int) strpos($source, 'function serviceScheduleCard'),
			(int) strpos($source, 'async function copySupportMessage') - (int) strpos($source, 'function serviceScheduleCard')
		));
	}

	public function test_copy_preview_spans_every_iso_week_touching_the_month(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'function serviceScheduleExpectedWeeklySlots');
		$end = strpos($source, 'function defaultServiceScheduleDate');
		self::assertIsInt($start);
		self::assertIsInt($end);
		$helper = substr($source, $start, $end - $start);

		self::assertStringContainsString('date.setUTCDate(date.getUTCDate() - ((date.getUTCDay() || 7) - 1))', $helper);
		self::assertStringContainsString('weeklyEnd.setUTCDate(weeklyEnd.getUTCDate() - ((weeklyEnd.getUTCDay() || 7) - 1) + 7)', $helper);
		self::assertStringContainsString("data.cartDay || congregationProfile.serviceCartDay", $helper);
		self::assertStringContainsString('canonical.setUTCDate(canonical.getUTCDate() + cartDayIndex)', $helper);
		self::assertStringContainsString('while (date < weeklyEnd)', $helper);
	}

	public function test_disabled_kinds_remain_clearable_only_while_saved_assignments_exist(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'function serviceScheduleMessage');
		$end = strpos($source, 'async function copySupportMessage', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$service = substr($source, $start, $end - $start);

		self::assertStringContainsString('definition.enabled || savedKinds.has(definition.kind)', $service);
		self::assertStringContainsString('readOnly ? null : definition.enabled ? form : null', $service);
		self::assertStringContainsString('const canEdit = definition.enabled && assignment.canEdit !== false && !assignmentReadOnly', $service);
		self::assertStringContainsString('canClear ? [canEdit ? edit : null, clear] : [edit]', $service);
		self::assertStringContainsString('Existing saved assignments remain visible and may only be cleared.', $service);
		self::assertStringContainsString("(disabled — saved assignments)", $service);
		self::assertStringNotContainsString('Every Saturday week', $service);
	}

	public function test_first_week_afternoon_default_does_not_follow_the_cart_weekday(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'function defaultServiceScheduleDate');
		$end = strpos($source, 'function serviceScheduleDateLabel', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$helper = substr($source, $start, $end - $start);

		self::assertStringContainsString("if (kind === 'first_week_afternoon_lead') return date.toISOString().slice(0, 10);", $helper);
		self::assertStringContainsString("else if (kind === 'cart_group')", $helper);
	}

	public function test_boundary_edits_filter_exact_date_and_never_silently_replace_the_assignee(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'function serviceScheduleCandidateCoversDate');
		$end = strpos($source, 'function serviceScheduleExpectedWeeklySlots', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$eligibility = substr($source, $start, $end - $start);
		self::assertStringContainsString('candidate.eligibleFrom <= date && candidate.eligibleThrough >= date', $eligibility);

		$start = strpos($source, 'const refreshParticipantOptions');
		$end = strpos($source, 'const refreshCandidateAvailability', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$options = substr($source, $start, $end - $start);
		self::assertStringContainsString('serviceScheduleCandidateCoversDate(candidate, dateControl.value)', $options);
		self::assertStringContainsString('const retainedAssignment =', $options);
		self::assertStringContainsString("selected: 'selected'", $options);
		self::assertStringContainsString('participantControl.value = selectedId', $options);
		self::assertStringContainsString('participantControl.selectedIndex = -1', $options);
		self::assertStringContainsString('currently assigned; choose an eligible replacement', $options);
	}

	public function test_legacy_cart_dates_offer_clear_recovery_without_an_invalid_edit_action(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'const entries = assignments.map((assignment)');
		$end = strpos($source, "return div({ class: 'clm-card clm-service-card'", $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$entries = substr($source, $start, $end - $start);

		self::assertStringContainsString('const canEdit = definition.enabled && assignment.canEdit !== false && !assignmentReadOnly', $entries);
		self::assertStringContainsString('canClear ? [canEdit ? edit : null, clear] : [edit]', $entries);
		self::assertStringContainsString("const clear = button('Clear'", $entries);
		self::assertStringContainsString('Clear it, then create the replacement on the current cart day.', $entries);
	}

	public function test_optional_service_controls_never_append_literal_null_values(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'function serviceScheduleCard');
		$end = strpos($source, 'function serviceScheduleRevisionLabel', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$card = substr($source, $start, $end - $start);

		self::assertStringContainsString('...(participantControl ? [eligibilityLabel] : [])', $card);
		self::assertStringContainsString("...(['cart_group', 'weekday_group_lead'].includes(definition.kind) ? [availabilityLabel] : [])", $card);
		self::assertStringNotContainsString('participantControl ? eligibilityLabel : null', $card);
		self::assertStringNotContainsString("? availabilityLabel : null", $card);
	}

	public function test_weekly_slots_have_one_owner_month_and_adjacent_owners_are_read_only(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'function serviceScheduleOwnerMonth');
		$end = strpos($source, 'function serviceScheduleRevisionLabel', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$service = substr($source, $start, $end - $start);

		self::assertStringContainsString("date.setUTCDate(date.getUTCDate() - ((date.getUTCDay() || 7) - 1))", $service);
		self::assertStringContainsString('const ownerDateBounds = serviceScheduleOwnerDateBounds(definition.kind, period)', $service);
		self::assertStringContainsString('selectedOwnerMonth() === periodKey(period)', $service);
		self::assertStringContainsString('const adjacentOwner = ownerMonth !== periodKey(period)', $service);
		self::assertStringContainsString('assignment.readOnly === true || ownerArchived || adjacentOwner', $service);
		self::assertStringContainsString('shown here only because its ISO week overlaps this month', $service);
	}

	public function test_service_schedule_exposes_archive_revision_restore_and_private_pdf_export(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$dialog_start = strpos($source, 'function openRevisionHistoryDialog');
		$dialog_end = strpos($source, 'function scheduleRevisionHistoryDialog', (int) $dialog_start);
		self::assertIsInt($dialog_start);
		self::assertIsInt($dialog_end);
		$dialog_helper = substr($source, $dialog_start, $dialog_end - $dialog_start);

		$start = strpos($source, 'function serviceScheduleRevisionLabel');
		$end = strpos($source, 'async function copySupportMessage', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$workflow = substr($source, $start, $end - $start);

		self::assertStringContainsString("api('service-schedule/archive'", $workflow);
		self::assertStringContainsString('service-schedule/revisions?month=', $workflow);
		self::assertStringContainsString('service-schedule/revisions/${encodeURIComponent(revisionId)}/restore', $workflow);
		self::assertStringContainsString('openRevisionHistoryDialog({', $workflow);
		self::assertStringContainsString('showActor: true', $workflow);
		self::assertStringContainsString('Change made by ${actor}', $dialog_helper);
		self::assertStringContainsString('archiveMonthButton({', $workflow);
		self::assertStringContainsString('View archived months', $workflow);
		self::assertStringContainsString('Revision history (${revisionCount})', $workflow);
		self::assertStringContainsString("'service-schedule-pdf'", $workflow);
		self::assertStringContainsString('Export PDF schedule', $workflow);
		self::assertStringContainsString('This service schedule is archived and read-only.', $workflow);
	}

	public function test_access_dialog_uses_one_fixed_role_without_editable_extra_capabilities(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'function accessDialog');
		$end = strpos($source, 'const renderers =', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$dialog = substr($source, $start, $end - $start);

		self::assertStringContainsString("type: 'radio', name: 'roleType'", $dialog);
		self::assertStringContainsString("value: 'none'", $dialog);
		self::assertStringContainsString('const selectedRoles = role === \'none\' ? [] : [role]', $dialog);
		self::assertStringContainsString('JSON.stringify({ groups: selectedGroups, roles: selectedRoles })', $dialog);
		self::assertStringNotContainsString('cap_', $dialog);
		self::assertStringNotContainsString('explicitCaps', $dialog);
	}

	public function test_access_dialog_requires_exact_profiles_and_preserves_manual_group_scope(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start  = strpos($source, 'function accessDialog');
		$end    = strpos($source, 'const renderers =', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$dialog = substr($source, $start, $end - $start);

		self::assertStringContainsString('const storedRoleMatches = Boolean(storedRole && roleProfileMatches(user, storedRole))', $dialog);
		self::assertStringContainsString('&& hasExactCongregationScope', $dialog);
		self::assertStringContainsString("const manualGroupIds = new Set(initialRole === 'clm_group_overseer' ? currentGroups : [])", $dialog);
		self::assertStringContainsString('else control.checked = manualGroupIds.has(id)', $dialog);
		self::assertStringContainsString('if (control.checked) manualGroupIds.add(id)', $dialog);
		self::assertStringContainsString('else manualGroupIds.delete(id)', $dialog);
		self::assertStringContainsString('? groups.map((group) => Number(group.id || group.group))', $dialog);
		self::assertStringContainsString(".filter((group) => manualGroupIds.has(String(group.id || group.group)))", $dialog);
		self::assertStringContainsString("'aria-live': 'polite'", $dialog);
		self::assertStringContainsString("role: 'status'", $dialog);
		self::assertStringNotContainsString("currentCaps.has('clm_manage_meeting_program')", $dialog);
		self::assertStringNotContainsString("currentCaps.has('clm_manage_territories')", $dialog);
	}

	public function test_access_directory_flags_capability_drift_and_hidden_recovery_note_stays_hidden(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$css    = (string) file_get_contents(dirname(__DIR__) . '/assets/admin.css');

		self::assertStringContainsString('actualCapabilities.size === expectedCapabilities.size', $source);
		self::assertStringContainsString("actualCapabilities.delete('clm_manage_access')", $source);
		self::assertStringContainsString("role?.profileMismatch ? 'capability review' : ''", $source);
		self::assertStringContainsString('its capabilities do not match that fixed profile', $source);
		self::assertStringContainsString('.clm-role-recovery-note[hidden]', $css);
		self::assertStringContainsString("display: none;", substr($css, (int) strpos($css, '.clm-role-recovery-note[hidden]'), 100));
	}

	public function test_congregation_wide_role_selection_assigns_and_locks_every_group(): void {
		$source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$start = strpos($source, 'function accessDialog');
		$end = strpos($source, 'const renderers =', $start);
		self::assertIsInt($start);
		self::assertIsInt($end);
		$dialog = substr($source, $start, $end - $start);

		self::assertStringContainsString("role.slug === 'clm_coordinator'", $dialog);
		self::assertStringContainsString('else if (role.requiresAllGroups) control.checked = true', $dialog);
		self::assertStringContainsString('control.disabled = !role || Boolean(role.requiresAllGroups)', $dialog);
		self::assertStringContainsString('New or reactivated groups are added automatically for healthy accounts', $dialog);
		self::assertStringNotContainsString('must be explicitly added', $dialog);
		self::assertStringNotContainsString('Select full administration', $dialog);
		self::assertStringNotContainsString("role_clm_group_overseer", $dialog);
		self::assertStringContainsString('scope review', $source);
		self::assertStringContainsString('add every active group to restore congregation-wide access', $source);
		self::assertStringContainsString('assign at least one active group to restore operational access', $source);
		self::assertStringContainsString("activeAssignedGroupIds.size === 0", $source);
		self::assertStringContainsString('Access-management recovery', $source);
		self::assertStringContainsString('Boolean(user.hasAccessRecovery)', $source);
		self::assertStringContainsString('const assignedRoles = (user.roles || []).filter((roleSlug) => roleBySlug.has(roleSlug))', $source);
		self::assertStringContainsString('Boolean(assignedRoles.length || (user.groups || []).length', $source);
	}

	public function test_admin_clipboard_helpers_do_not_call_deprecated_exec_command(): void {
		$adminApp = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$adminWebApp = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-web-app.mjs');

		self::assertStringNotContainsString('document.execCommand', $adminApp);
		self::assertStringNotContainsString('document.execCommand', $adminWebApp);
	}
}
