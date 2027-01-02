<?php

declare(strict_types=1);

use CLM\OverseerSuite\Domain\Territory_Map_Cards;
use PHPUnit\Framework\TestCase;

final class TerritoryAdminUiTest extends TestCase {
	private string $source;
	private string $styles;

	protected function setUp(): void {
		$this->source = (string) file_get_contents(dirname(__DIR__) . '/assets/admin-app.js');
		$this->styles = (string) file_get_contents(dirname(__DIR__) . '/assets/admin.css');
	}

	public function test_allocation_stays_visible_while_issue_picker_excludes_unavailable_territories(): void {
		$screen = $this->methodSource('renderTerritories');

		self::assertStringContainsString('function availableTerritories(territories, overviewStatuses)', $this->source);
		self::assertStringContainsString('.filter((status) => status.isCurrentlyAssigned)', $this->source);
		self::assertStringContainsString(".map((status) => String(status.territory?.id || ''))", $this->source);
		self::assertStringContainsString("territory.status === 'active' && !territory.isException && territoryHasServiceGroupAllocation(territory) && !openTerritoryIds.has(String(territory.id))", $this->source);
		self::assertStringContainsString('availableTerritories(territories, overviewStatuses)', $this->source);
		self::assertStringContainsString("const canAssignAllocation = territories.some((territory) => territory.status === 'active'", $screen);
		self::assertStringContainsString('&& !territory.isException', $screen);
		self::assertStringContainsString('&& territoryAllocationIsEditable(territory, groups, boundaryAccess)', $screen);
		self::assertStringContainsString("text: 'Assign or issue'", $screen);
		self::assertStringContainsString("title: 'Set group responsibility'", $screen);
		self::assertStringContainsString("title: 'Record Field Service handover'", $screen);
		self::assertStringContainsString('No active territories assigned to a service group are available.', $this->source);
	}

	public function test_territory_allocation_picker_and_purpose_controls_cover_every_requested_choice(): void {
		$dialog = $this->methodSource('territoryDialog');
		$allocationDialog = $this->methodSource('territoryAllocationDialog');
		$allocationPayload = $this->methodSource('territoryAllocationPayload');
		$screen = $this->methodSource('renderTerritories');
		$export = $this->methodSource('exportTerritoryMapCards');
		$toolbar = $this->methodSource('territoryMapCardsToolbar');

		self::assertStringContainsString("const territoryUnassignedGroupLabel = 'Unassigned (default)'", $this->source);
		$options = $this->methodSource('territoryAllocationOptions');
		self::assertStringContainsString("['unassigned', territoryUnassignedGroupLabel]", $options);
		self::assertStringContainsString('.filter((group) => group.active !== false', $options);
		self::assertStringContainsString("[`group:\${group.id}`, group.label || `Group \${group.id}`]", $options);
		self::assertStringContainsString("['circuit_overseer', 'Circuit Overseer']", $options);
		self::assertStringContainsString("['midweek_group', 'Midweek Group']", $options);
		self::assertLessThan(strpos($options, "['midweek_group', 'Midweek Group']"), strpos($options, "['circuit_overseer', 'Circuit Overseer']"));
		self::assertStringContainsString('inactive — choose another responsible party', $options);
		self::assertStringContainsString("{ disabled: true }", $options);
		self::assertStringContainsString("field('Responsible', allocationSelect)", $dialog);
		self::assertStringContainsString("field('Purpose', purposeSelect)", $dialog);
		self::assertStringContainsString("field('Assigned date', schedule.assignedDateInput)", $dialog);
		self::assertStringContainsString("field('Estimated completion date (optional)', schedule.estimatedCompletionDateInput)", $dialog);
		self::assertStringContainsString("field('Work status', workStatus.statusSelect)", $dialog);
		self::assertStringContainsString("field('Completion date', workStatus.dateCompletedInput)", $dialog);
		self::assertStringContainsString('territoryAllocationValue(row)', $dialog);
		self::assertStringContainsString('territoryAllocationPayload(form.elements.allocationTarget.value)', $dialog);
		self::assertStringContainsString('territoryPurposePayload(form.elements.allocationPurpose.value)', $dialog);
		self::assertStringContainsString('const allocationChanged = !row', $dialog);
		self::assertStringContainsString('form.elements.allocationTarget.value !== initialAllocationValue', $dialog);
		self::assertStringContainsString('form.elements.allocationPurpose.value !== initialPurpose', $dialog);
		self::assertStringContainsString('allocationReadOnly || !allocationChanged', $dialog);
		self::assertStringContainsString('territoryExpectedAllocationRevisionPayload(row)', $dialog);
		self::assertStringContainsString("const staticScope = !row && !congregationAccess ? { groupId: allocation.allocationGroupId } : {};", $dialog);
		self::assertStringNotContainsString('hasAssignmentHistory', $dialog);
		self::assertStringContainsString("return { allocationType: 'service_group', allocationGroupId: groupId }", $allocationPayload);
		self::assertStringContainsString('return { allocationType: selected, allocationGroupId: null }', $allocationPayload);
		self::assertStringNotContainsString('groupId:', $allocationPayload);
		self::assertStringContainsString("['field_service', 'Field Service']", $this->source);
		self::assertStringContainsString("['convention_campaign', 'Convention Campaign']", $this->source);
		self::assertStringContainsString("['memorial_campaign', 'Memorial Campaign']", $this->source);
		self::assertStringContainsString("select('allocationPurpose', territoryPurposeDefinitions", $this->source);
		self::assertStringNotContainsString("input[name=\"forRegularMinistry\"]", $this->source);
		self::assertStringContainsString("openDialog('Assign territory'", $allocationDialog);
		self::assertStringContainsString("method: 'PATCH'", $allocationDialog);
		self::assertStringContainsString("field('Responsible', allocationSelect)", $allocationDialog);
		self::assertStringContainsString("field('Purpose', purposeSelect)", $allocationDialog);
		self::assertStringContainsString("field('Assigned date', schedule.assignedDateInput)", $allocationDialog);
		self::assertStringContainsString("field('Work status', workStatus.statusSelect)", $allocationDialog);
		self::assertStringContainsString("field('Completion date', workStatus.dateCompletedInput)", $allocationDialog);
		self::assertStringContainsString('...schedule.payload()', $allocationDialog);
		self::assertStringContainsString('...territoryExpectedAllocationRevisionPayload(territory)', $allocationDialog);
		self::assertStringContainsString("return { expectedAllocationRevision: revision }", $this->methodSource('territoryExpectedAllocationRevisionPayload'));
		self::assertStringNotContainsString('hasAssignmentHistory', $allocationDialog);
		self::assertStringContainsString('!territoryAllocationIsEditable(territory, groups, congregationAccess)', $allocationDialog);
		self::assertStringContainsString('allocationSelect.disabled = unavailable', $allocationDialog);
		self::assertStringContainsString('outside your access and cannot be changed', $allocationDialog);
		self::assertStringContainsString('allocationSelect.addEventListener(\'change\', syncPurposeAvailability)', $allocationDialog);
		self::assertStringContainsString('territoryAllocationTracking(territory, groupNames, today)', $screen);
		self::assertStringContainsString('territoryPurposeBadge(territory)', $screen);
		self::assertStringContainsString('territoryPurposeBadge(assignment)', $screen);
		self::assertStringContainsString("['#', 'Locality', 'Assigned to', 'Purpose', 'Service year', 'Assigned', 'Completed', { label: 'Actions', srOnly: true }]", $screen);
		self::assertStringContainsString("marker.setAttribute('aria-label', `Purpose: \${label}`)", $this->methodSource('territoryPurposeBadge'));
		self::assertStringContainsString('.clm-territory-purpose {', $this->styles);
		self::assertStringContainsString('.clm-territory-allocation-dates {', $this->styles);
		self::assertStringNotContainsString('.clm-territory-purpose-fieldset', $this->styles);
		self::assertStringContainsString("button('Edit territory'", $screen);
		self::assertStringContainsString('territoryHasServiceGroupAllocation(territory)', $this->methodSource('availableTerritories'));
		self::assertStringNotContainsString('allocationType', $export);
		self::assertStringContainsString('scope = { allocationGroupId: responsibleGroupId }', $export);
		self::assertStringContainsString('if (selected.length !== 1)', $export);
		self::assertStringNotContainsString('These cards are stored in separate collections', $export);
		self::assertStringContainsString("node('details', { class: 'clm-territory-map-export-options' }", $toolbar);
		self::assertStringContainsString("node('summary', { class: 'button clm-territory-map-export-toggle' }", $toolbar);
		self::assertStringContainsString("class: 'clm-territory-map-export-chevron', 'aria-hidden': 'true'", $toolbar);
		self::assertStringContainsString("field('Group batch export', groupPicker)", $toolbar);
		self::assertStringContainsString('All-card and group PDFs include active, non-exception territories', $toolbar);
	}

	public function test_each_editable_active_card_has_a_direct_accessible_assignment_action(): void {
		$screen = $this->methodSource('renderTerritories');

		self::assertStringContainsString("const allocationAction = territory.status === 'active'", $screen);
		self::assertStringContainsString('&& !territory.isException', $screen);
		self::assertStringContainsString('&& territoryAllocationIsEditable(territory, groups, boundaryAccess)', $screen);
		self::assertStringContainsString("? territoryContextualAction(button('Assign territory', () => territoryAllocationDialog({", $screen);
		self::assertStringContainsString('congregationAccess: boundaryAccess, territoryId: territory.id, today', $screen);
		$contextual = $this->methodSource('territoryContextualAction');
		self::assertStringContainsString("control.setAttribute('aria-label', label)", $contextual);
		self::assertStringContainsString('control.title = label', $contextual);
		self::assertStringContainsString('const canAssignAllocation = territories.some((territory)', $screen);
		self::assertStringContainsString("title: 'Set group responsibility'", $screen);
	}

	public function test_assignment_history_separates_allocation_cycles_from_issued_territories(): void {
		$screen = $this->methodSource('renderTerritories');
		$rows   = $this->methodSource('territoryAllocationHistoryRows');

		self::assertStringNotContainsString('const allocationHistoryLimit = 100;', $screen);
		self::assertStringContainsString("api('territory-allocation-cycles?includeHistory=1&historyOffset=0')", $screen);
		self::assertStringNotContainsString('historyLimit=', $screen);
		self::assertStringContainsString('territoryAllocationHistoryRows(cycles, groupNames)', $screen);
		self::assertStringContainsString("node('h3', { id: 'clm-territory-allocation-history-heading', text: 'Allocation history' })", $screen);
		self::assertStringContainsString("['Record', '#', 'Locality', 'Responsible', 'Purpose', 'Assigned', 'Status']", $screen);
		self::assertStringContainsString("node('h3', { id: 'clm-territory-issued-history-heading', text: 'Issued-territory history' })", $screen);
		self::assertStringNotContainsString('Responsibility allocations and Field Service handovers are recorded separately below.', $screen);
		self::assertStringContainsString('No issued-territory handovers have been recorded.', $screen);
		self::assertStringContainsString("cycle.current ? 'Current allocation' : 'Past allocation'", $rows);
		self::assertStringContainsString('territoryProgressResponsibleLabel(cycle, groupNames)', $rows);
		self::assertStringContainsString('territoryPurposeBadge(cycle)', $rows);
		self::assertStringContainsString('territoryProgressStatusLabel(status)', $rows);
		self::assertStringContainsString('historyPagination.historyHasMore === true', $screen);
		self::assertStringContainsString('Open Territory Progress for older allocation history.', $screen);
	}

	public function test_visible_assignment_history_uses_the_bounded_default_scope(): void {
		self::assertStringContainsString("api('territory-assignments')", $this->source);
		self::assertStringContainsString('Showing service year ${overview.serviceYear', $this->source);
		self::assertStringContainsString('plus any older handovers still in progress.', $this->source);
	}

	public function test_edit_territory_uses_saved_s12_geometry_read_only_without_patching_it(): void {
		$panel       = $this->methodSource('territorySavedMapCardGeometryPanel');
		$unavailable = $this->methodSource('territoryUnavailableMapCardGeometryPanel');
		$dialog      = $this->methodSource('territoryDialog');
		$open        = $this->methodSource('editTerritory');
		$map_editor  = $this->methodSource('editTerritoryMapCard');

		self::assertStringContainsString('Array.isArray(metadata.boundarySections)', $panel);
		self::assertStringContainsString("territoryMapBoundarySections(boundaryInput, 'Saved S-12 card boundary');", $panel);
		self::assertStringContainsString('const boundarySections = boundaryInput.map((section, index) => territoryMapPoints(', $panel);
		self::assertStringContainsString(').map((point) => ({ ...point })))', $panel);
		self::assertStringContainsString('territoryMapHighlights(Array.isArray(metadata.highlights)', $panel);
		self::assertStringContainsString('coordinates: highlight.points.map', $panel);
		self::assertStringContainsString("button('Edit S-12 card', (event) => onEdit(event.currentTarget, editStatus)", $panel);
		self::assertStringContainsString("class: 'clm-territory-saved-map-geometry-status'", $panel);
		self::assertStringContainsString('assignedTerritoryCoordinateDetails(', $panel);
		self::assertStringContainsString('every saved S-12 boundary section and highlighted road', $panel);
		self::assertStringContainsString('complete boundary sections are read-only here', $panel);

		self::assertStringContainsString('mapCardState = null', $dialog);
		self::assertStringContainsString("mapCardState?.status === 'loaded'", $dialog);
		self::assertStringContainsString('territorySavedMapCardGeometryPanel(row, savedMapCard', $dialog);
		self::assertStringContainsString('JSON.stringify(formJson(dialogHandle.form)) !== initialFormState', $dialog);
		self::assertStringContainsString("message: 'Discard unsaved territory detail changes and open the S-12 card editor?'", $dialog);
		self::assertStringContainsString("control.setAttribute('aria-busy', 'true')", $dialog);
		self::assertStringContainsString("control.setAttribute('aria-disabled', 'true')", $dialog);
		self::assertStringContainsString("if (control.getAttribute('aria-busy') === 'true') return;", $dialog);
		self::assertStringContainsString("status.textContent = 'Opening the S-12 card editor…'", $dialog);
		self::assertStringContainsString('await editTerritoryMapCard(row, refresh, {', $dialog);
		self::assertStringContainsString('isActive: () => control.isConnected && Boolean(dialogHandle?.form.isConnected)', $dialog);
		self::assertStringContainsString('if (!control.isConnected || !dialogHandle?.form.isConnected) return false;', $dialog);
		self::assertStringContainsString('JSON.stringify(formJson(dialogHandle.form)) !== transitionFormState', $dialog);
		self::assertStringContainsString('dialogHandle.close(false);', $dialog);
		self::assertStringContainsString('if (opened === false) restoreTransition(transitionMessage);', $dialog);
		self::assertStringContainsString('for (const action of actionButtons) action.disabled = true;', $dialog);
		self::assertStringContainsString("control.removeAttribute('aria-disabled')", $dialog);
		self::assertStringContainsString("control.removeAttribute('aria-busy')", $dialog);
		self::assertStringContainsString("status.setAttribute('role', message ? 'alert' : 'status')", $dialog);
		self::assertStringContainsString("mapCardState?.status === 'unavailable'", $dialog);
		self::assertStringContainsString('territoryUnavailableMapCardGeometryPanel()', $dialog);
		self::assertStringContainsString('const protectedMapGeometry = savedMapGeometry || unavailableMapGeometry;', $dialog);
		self::assertStringContainsString('const geometry = protectedMapGeometry ? null : territoryGeometryEditor({', $dialog);
		self::assertStringContainsString('protectedMapGeometry || geometry.element', $dialog);
		self::assertStringContainsString('const geometryValues = geometry ? geometry.read() : null;', $dialog);
		self::assertStringContainsString('...(geometryValues ? {', $dialog);
		self::assertStringContainsString('coordinates: geometryValues.coordinates', $dialog);
		self::assertStringContainsString('highlightedRoads: geometryValues.highlightedRoads', $dialog);
		self::assertStringContainsString('initialFormState = JSON.stringify(formJson(dialogHandle.form));', $dialog);

		self::assertStringContainsString('const [detailResult, mapCardResult] = await Promise.allSettled([', $open);
		self::assertStringContainsString('getTerritoryMapCard(summary.id, false)', $open);
		self::assertStringContainsString("if (detailResult.status === 'rejected') throw detailResult.reason;", $open);
		self::assertStringContainsString("mapCardResult.status === 'fulfilled'", $open);
		self::assertStringContainsString("{ status: 'unavailable' }", $open);
		self::assertStringContainsString('territoryDialog(detailResult.value, groups, renderTerritories, congregationAccess, mapCardState, today, currentCycle)', $open);

		self::assertStringContainsString('S-12 boundary temporarily unavailable', $unavailable);
		self::assertStringContainsString('this form will not submit or replace any boundary or highlighted-road data', $unavailable);

		self::assertStringContainsString('options = {}', $map_editor);
		self::assertStringContainsString("if (typeof options.isActive === 'function' && options.isActive() === false) return false;", $map_editor);
		self::assertStringContainsString("if (typeof options.beforeOpen === 'function' && options.beforeOpen() === false) return false;", $map_editor);
		self::assertStringContainsString('return true;', $map_editor);
		$editor_position      = strpos($map_editor, 'const editor = territoryMapCardEditor(');
		$before_open_position = strpos($map_editor, "if (typeof options.beforeOpen === 'function' && options.beforeOpen() === false) return false;");
		$dialog_position      = strpos($map_editor, 'dialogHandle = openDialog(');
		self::assertIsInt($editor_position);
		self::assertIsInt($before_open_position);
		self::assertIsInt($dialog_position);
		self::assertGreaterThan($editor_position, $before_open_position, 'The old dialog must remain open until the S-12 editor has loaded successfully.');
		self::assertLessThan($dialog_position, $before_open_position, 'The old dialog must close immediately before the S-12 editor dialog opens.');
	}

	public function test_boundaries_drawn_column_saves_an_accessible_checklist_without_reloading(): void {
		$control = $this->methodSource('territoryBoundariesDrawnControl');
		$screen = $this->methodSource('renderTerritories');

		self::assertStringContainsString("'Boundaries drawn'", $screen);
		self::assertStringContainsString('territoryBoundariesDrawnControl(territory)', $screen);
		self::assertStringContainsString("'aria-label': `Boundaries drawn for \${territoryLabel}`", $control);
		self::assertStringContainsString("method: 'PATCH'", $control);
		self::assertStringContainsString('body: JSON.stringify({ boundariesDrawn: next })', $control);
		self::assertStringContainsString('control.disabled = true;', $control);
		self::assertStringContainsString("control.setAttribute('aria-busy', 'true')", $control);
		self::assertStringContainsString('territory.boundariesDrawn = Boolean(updated.boundariesDrawn);', $control);
		self::assertStringContainsString('control.checked = previous;', $control);
		self::assertStringContainsString("notice(`\${territoryLabel} boundaries status was not saved.", $control);
		self::assertStringContainsString("control.removeAttribute('aria-busy')", $control);
		self::assertStringNotContainsString('renderTerritories()', $control);
		self::assertStringContainsString('.clm-territory-check', $this->styles);
		self::assertStringContainsString('.clm-territory-check-status', $this->styles);
	}

	public function test_territory_admin_uses_a_compact_scoped_layout_without_the_long_disclosure(): void {
		$screen = $this->methodSource('renderTerritories');

		self::assertStringContainsString("mount.replaceChildren(div({ class: 'clm-territory-admin' }", $screen);
		self::assertStringContainsString("class: 'clm-grid clm-territory-admin-stats'", $screen);
		self::assertSame(4, substr_count($screen, "class: 'clm-territory-admin-section'"));
		self::assertStringContainsString("class: 'clm-territory-admin-section-header'", $screen);
		self::assertStringContainsString("id: 'clm-territory-list-heading'", $screen);
		self::assertStringContainsString("id: 'clm-territory-requests-heading'", $screen);
		self::assertStringContainsString("id: 'clm-territory-history-heading'", $screen);
		self::assertStringContainsString("id: 'clm-territory-boundary-heading'", $screen);
		self::assertStringNotContainsString('Territory geometry stays encrypted inside this WordPress installation.', $screen);
		self::assertStringContainsString('.clm-territory-admin {', $this->styles);
		self::assertStringContainsString('.clm-territory-admin-stats {', $this->styles);
		self::assertStringContainsString('.clm-territory-admin-section-header {', $this->styles);
		self::assertStringContainsString('.clm-territory-admin-section > .clm-territory-map-source {', $this->styles);
		self::assertMatchesRegularExpression('/\\.clm-territory-admin-stats\\s*\\{[^}]*gap:\s*8px;/s', $this->styles);
		self::assertMatchesRegularExpression('/\\.clm-territory-map-card-toolbar-controls\\s*\\{[^}]*grid-template-columns:\s*minmax\\(0, 1fr\\);/s', $this->styles);
		self::assertMatchesRegularExpression('/\.clm-territory-map-export-options\s*\{[^}]*min-width:\s*150px;/s', $this->styles);
		self::assertMatchesRegularExpression('/\.clm-territory-map-export-options\[open\]\s*\{[^}]*min-width:\s*min\(430px, 100%\);[^}]*max-width:\s*430px;/s', $this->styles);
		self::assertMatchesRegularExpression('/\.clm-territory-map-export-options > \.clm-territory-map-export-toggle\s*\{[^}]*display:\s*flex;[^}]*justify-content:\s*space-between;[^}]*min-height:\s*40px;/s', $this->styles);
		self::assertMatchesRegularExpression('/\.clm-territory-map-export-panel\s*\{[^}]*display:\s*grid;[^}]*width:\s*min\(430px, 100%\);[^}]*min-width:\s*min\(360px, calc\(100vw - 80px\)\);/s', $this->styles);
		self::assertMatchesRegularExpression('/\.clm-territory-map-export-chevron\s*\{[^}]*border-right:\s*2px solid currentcolor;[^}]*border-bottom:\s*2px solid currentcolor;/s', $this->styles);
		self::assertStringNotContainsString('.clm-territory-map-export-toggle::after', $this->styles);
		self::assertMatchesRegularExpression('/@media \\(max-width:\s*782px\\)\\s*\\{.*?\\.clm-territory-admin-stats\\s*\\{[^}]*grid-template-columns:\s*repeat\\(2, minmax\\(0, 1fr\\)\\);/s', $this->styles);
		self::assertMatchesRegularExpression('/@media \\(max-width:\s*782px\\)\\s*\\{.*?\\.clm-territory-admin-section-header\\s*\\{[^}]*flex-direction:\s*column;/s', $this->styles);
		self::assertMatchesRegularExpression('/@media \\(max-width:\s*782px\\)\\s*\\{.*?\\.clm-territory-map-export-options,[^{]*\\{[^}]*width:\s*100%;[^}]*min-width:\s*0;[^}]*max-width:\s*none;/s', $this->styles);
		self::assertMatchesRegularExpression('/@media \\(max-width:\s*782px\\)\\s*\\{.*?\\.clm-territory-map-export-panel\\s*\\{[^}]*width:\s*100%;[^}]*min-width:\s*0;/s', $this->styles);
		self::assertMatchesRegularExpression('/@media \\(max-width:\s*782px\\)\\s*\\{.*?\\.clm-territory-map-card-toolbar \\.clm-field,[^{]*\\{[^}]*width:\s*100%;/s', $this->styles);
		self::assertMatchesRegularExpression('/@media \\(min-width:\s*783px\\) and \\(max-width:\s*1100px\\)\\s*\\{.*?\\.clm-territory-map-card-toolbar-controls\\s*\\{[^}]*grid-template-columns:\s*minmax\\(0, 1fr\\);/s', $this->styles);
	}

	public function test_congregation_boundary_is_shared_instead_of_group_selectable(): void {
		$dialog = $this->methodSource('territoryBoundaryDialog');
		$loader = $this->methodSource('territoryBoundaryDataForScreen');
		$screen = $this->methodSource('renderTerritories');

		self::assertStringContainsString('function territoryBoundaryDialog(row, refresh)', $dialog);
		self::assertStringNotContainsString("field('Service group'", $dialog);
		self::assertStringNotContainsString('groupId:', $dialog);
		self::assertStringContainsString('applies to the whole congregation, including every app group', $dialog);
		self::assertStringContainsString("api('territory-boundaries')", $loader);
		self::assertStringContainsString("error?.status === 403 && error?.code === 'clm_congregation_scope_required'", $loader);
		self::assertStringContainsString('return { allowed: false, data: { boundaries: [] } };', $loader);
		self::assertStringContainsString('throw error;', $loader);
		self::assertStringContainsString('territoryBoundaryDataForScreen()', $screen);
		self::assertStringContainsString('const boundaryAccess = boundaryResult.allowed;', $screen);
		self::assertStringContainsString("if (territoryAdminSubTab === 'boundary' && boundaryAccess)", $screen);
		self::assertStringContainsString("!boundaries.length ? div({ class: 'clm-actions clm-actions-compact' }, [button('Add congregation boundary'", $screen);
		self::assertStringContainsString("id: 'clm-territory-boundary-heading', text: 'Congregation boundary'", $screen);
		self::assertStringContainsString('The congregation boundary is shared across every app group.', $screen);
		self::assertStringContainsString("table(['Name', 'Updated', { label: 'Actions', srOnly: true }]", $screen);
		self::assertStringNotContainsString("table(['Name', 'Group', 'Updated',", $screen);
	}

	public function test_assignment_dates_use_the_site_local_overview_date(): void {
		self::assertStringContainsString('const today = siteDate(overview.today);', $this->source);
		self::assertStringContainsString("input('dateAssigned', today, 'date'", $this->source);
		self::assertStringContainsString("input('dateCompleted', today, 'date', { required: true })", $this->source);
		self::assertStringNotContainsString("new Date().toISOString().slice(0, 10)", $this->source);
	}

	public function test_manager_gets_a_focused_territory_dashboard_with_actionable_summaries(): void {
		$dashboard = $this->methodSource('renderTerritoryDashboard');

		self::assertStringContainsString("api('territories/overview?includeRecentlyCompleted=1')", $dashboard);
		self::assertStringContainsString("api('groups')", $dashboard);
		self::assertStringContainsString("listOf(overview, 'recentlyCompleted')", $dashboard);
		self::assertStringContainsString("const groups = listOf(groupData, 'groups')", $dashboard);
		self::assertStringContainsString('function territoryDashboardRow(number, summary, detail)', $this->source);
		self::assertStringContainsString("assignment.assigneeName || assignment.overseerName || 'Assignee unavailable'", $this->source);
		self::assertStringContainsString('function territoryIssueDialog({ territories, overseers, groups, serviceYear, today, refresh })', $this->source);
		self::assertStringContainsString('territoryIssueDialog({ territories: assignable, overseers, groups, serviceYear:', $dashboard);
		self::assertSame(2, substr_count($this->source, 'territoryIssueDialog({ territories: assignable, overseers, groups, serviceYear:'));
		self::assertStringContainsString("territoryDashboardStat('Active territories', stats.active)", $dashboard);
		self::assertStringContainsString("territoryDashboardStat('Needs attention', stats.needsAttention, 'danger')", $dashboard);
		self::assertStringContainsString("territoryDashboardStat('Due soon', stats.dueSoon, 'warning')", $dashboard);
		self::assertStringContainsString("territoryDashboardStat('In progress', stats.inProgress, 'primary')", $dashboard);
		self::assertStringContainsString("territoryDashboardStat('Exceptions', stats.exceptions)", $dashboard);
		self::assertStringContainsString('${stats.coverageEligible ?? 0} eligible Field Service territories covered', $dashboard);
		self::assertStringNotContainsString('${stats.active ?? 0} active territories covered', $dashboard);
		self::assertStringContainsString("assignable.length ? button('Issue a territory'", $dashboard);
		self::assertStringContainsString("territoryManagementLink('Territory Admin', 'Open Territory Admin')", $dashboard);
		self::assertStringContainsString("'No territories currently need attention.'", $dashboard);
		self::assertStringContainsString("'No territories are currently assigned.'", $dashboard);
		self::assertStringContainsString("'No completed territories have been recorded yet.'", $dashboard);

		self::assertStringContainsString("item.status === 'never-worked' || item.status === 'overdue'", $this->source);
		self::assertStringContainsString('.filter((item) => item.isCurrentlyAssigned)', $this->source);
		self::assertStringContainsString('.slice(0, territoryDashboardRowLimit)', $this->source);
		self::assertStringContainsString('function territoryDashboardAllRows(statuses, groupNames)', $this->source);
		self::assertStringContainsString("['#', 'Locality', 'Responsible', 'Coverage', 'Last worked', 'Latest assignee']", $this->source);
		self::assertStringContainsString('siteDateLabel(lastWorked, true)', $this->source);
		self::assertStringContainsString("badge('Never worked', 'inactive')", $this->source);
		self::assertStringContainsString('function territoryDashboardAllCardsDisclosure(statuses, groupNames)', $this->source);
		self::assertStringContainsString("territoryDashboardAllView ? 'Hide all cards' : 'Show all cards'", $this->source);
		self::assertStringContainsString("toggle.setAttribute('aria-expanded', String(territoryDashboardAllView))", $this->source);
		self::assertStringContainsString("toggle.setAttribute('aria-controls', regionId)", $this->source);
		self::assertStringContainsString('hidden: !territoryDashboardAllView', $this->source);
		self::assertStringContainsString('allCards.toggle', $dashboard);
		self::assertStringContainsString('allCards.region', $dashboard);
		self::assertStringContainsString('mount.replaceChildren(...[', $dashboard);
		self::assertStringContainsString('].filter(Boolean));', $dashboard);
		self::assertStringContainsString("'territory-dashboard': renderTerritoryDashboard", $this->source);
		self::assertStringContainsString('.clm-territory-dashboard-stats', $this->styles);
		self::assertStringContainsString('.clm-territory-dashboard-layout', $this->styles);
		self::assertStringContainsString('.clm-territory-dashboard-all', $this->styles);
		self::assertStringContainsString('.clm-territory-last-worked', $this->styles);
		self::assertStringContainsString('.clm-territory-summary-list', $this->styles);
		self::assertStringContainsString('@media (max-width: 782px)', $this->styles);
	}

	public function test_territory_admin_list_leaves_last_worked_history_on_the_dashboard(): void {
		$screen = $this->methodSource('renderTerritories');

		self::assertStringContainsString("table(['#', 'Locality', 'Responsible', 'Purpose', 'Boundaries drawn', 'Work status', 'Field Service coverage', { label: 'Actions', srOnly: true }]", $screen);
		self::assertStringNotContainsString("'Last completed'", $screen);
		self::assertStringNotContainsString("'Last assignee'", $screen);
		self::assertStringNotContainsString('status?.lastCompleted', $screen);
		self::assertStringNotContainsString('status?.lastOverseer', $screen);
		self::assertStringContainsString("['#', 'Locality', 'Responsible', 'Coverage', 'Last worked', 'Latest assignee']", $this->methodSource('territoryDashboardAllCardsDisclosure'));
	}

	public function test_successful_writes_keep_success_feedback_when_only_the_refresh_fails(): void {
		self::assertStringContainsString("async function refreshAfterTerritoryWrite(refresh, successMessage, messageType = 'success')", $this->source);
		self::assertStringContainsString('The saved change is complete, but the current territory view could not reload.', $this->source);
		self::assertStringContainsString("button('Reload territory view'", $this->source);
		self::assertStringContainsString('Reloading the view will not repeat the saved change.', $this->source);
	}

	public function test_assignment_dialog_switches_only_the_active_assignee_control(): void {
		$dialog = $this->methodSource('territoryIssueDialog');
		$assigneeForm = $this->methodSource('territoryAssigneeFormSection');

		self::assertStringContainsString('territoryAssigneeFormSection(', $dialog);
		self::assertStringContainsString("groupField.hidden = type !== 'group'", $assigneeForm);
		self::assertStringContainsString("overseerField.hidden = type !== 'overseer'", $assigneeForm);
		self::assertStringContainsString("circuitField.hidden = type !== 'circuit_overseer'", $assigneeForm);
		self::assertStringContainsString("overseerSelect.disabled = type !== 'overseer'", $assigneeForm);
		self::assertStringContainsString("circuitInput.disabled = type !== 'circuit_overseer'", $assigneeForm);
		self::assertStringContainsString("overseerSelect.required = type === 'overseer'", $assigneeForm);
		self::assertStringContainsString("circuitInput.required = type === 'circuit_overseer'", $assigneeForm);
		self::assertStringContainsString("['group', 'Group (default)']", $assigneeForm);
		self::assertStringContainsString("['overseer', 'Overseer']", $assigneeForm);
		self::assertStringContainsString("['circuit_overseer', 'Circuit overseer']", $assigneeForm);
		self::assertStringContainsString("if (type === 'overseer') payload.overseerUserId", $assigneeForm);
		self::assertStringContainsString("if (type === 'circuit_overseer') payload.circuitOverseerName", $assigneeForm);
		self::assertStringContainsString("node('output', { class: 'clm-territory-group-allocation'", $dialog);
		self::assertMatchesRegularExpression('/\\.clm-field\\[hidden\\]\\s*\\{\\s*display:\s*none;\\s*\\}/', $this->styles);
		self::assertMatchesRegularExpression('/\\.clm-territory-assignee\\s*\\{[^}]*display:\s*flex;[^}]*flex-wrap:\s*wrap;[^}]*gap:\s*6px;/s', $this->styles);
	}

	public function test_group_overseer_gets_a_read_only_view_of_eligible_assigned_cards(): void {
		self::assertStringContainsString('if (!config.caps?.clm_manage_territories)', $this->source);
		self::assertStringContainsString('await renderAssignedTerritories();', $this->source);
		self::assertStringContainsString("api('territories/assigned')", $this->source);
		self::assertStringContainsString('territories/assigned/${encodeURIComponent(summary.assignmentId)}', $this->source);
		self::assertStringContainsString("'View territory card'", $this->source);
		self::assertStringContainsString('Direct assignments to your WordPress account and open group allocations for your assigned groups are shown.', $this->source);
		self::assertStringContainsString("card.assigneeType === 'group' ? 'Group allocation' : 'Assigned directly to you'", $this->source);
		self::assertStringContainsString('const purposeLabel = territoryPurposeLabel(card);', $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString('p(`Purpose: ${purposeLabel}`', $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString('const purposeLabel = territoryPurposeLabel(card);', $this->methodSource('renderAssignedTerritories'));
		self::assertStringContainsString('p(`Purpose: ${purposeLabel}`', $this->methodSource('renderAssignedTerritories'));
		self::assertStringContainsString('function assignedTerritoryDiagram(card)', $this->source);
		self::assertStringContainsString("role: 'img'", $this->source);
		self::assertStringContainsString("'aria-describedby': descriptionId", $this->source);
		self::assertStringContainsString("'aria-details': detailsId", $this->source);
		self::assertStringContainsString('id: descriptionId', $this->source);
		self::assertStringContainsString('const boundaryBounds = coordinates.length', $this->source);
		self::assertStringContainsString('Their complete names and ordered coordinates follow after the diagram.', $this->source);
		self::assertStringNotContainsString("roads.map((road) => road.name).join(', ')", $this->methodSource('assignedTerritoryDiagram'));
		self::assertStringContainsString("'Accessible coordinate details'", $this->source);
		self::assertStringContainsString('JSON.stringify(boundarySections, null, 2)', $this->source);
		self::assertStringContainsString('JSON.stringify(roads, null, 2)', $this->source);
		self::assertStringContainsString('readonly: true', $this->source);
		self::assertStringContainsString('read-only coordinate diagram', $this->source);
		self::assertStringContainsString('function assignedTerritoryCoordinateDetails(card, coordinates, roads, detailsId, coordinateCopy', $this->source);
		self::assertStringContainsString("node('h3', { text: 'Accessible map details' })", $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString('card.mapCard?.boundarySections', $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString('card.mapCard?.boundary', $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString("territoryMapBoundarySections(snapshotBoundaryInput, 'Saved snapshot boundary').sections", $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString('card.mapCard?.highlights', $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString("savedMapCard.setAttribute('aria-details', detailsId)", $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString('exact saved boundary and road coordinates', $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString('current territory geometry below is provided for reference and may differ', $this->methodSource('viewAssignedTerritoryCard'));
		self::assertStringContainsString('if (revealPending) return;', $this->methodSource('renderAssignedTerritories'));
		self::assertStringContainsString("viewButton.setAttribute('aria-busy', 'true')", $this->methodSource('renderAssignedTerritories'));
		self::assertStringContainsString('viewButtons.forEach((item) => { item.disabled = true; });', $this->methodSource('renderAssignedTerritories'));
		self::assertStringContainsString("viewButton.removeAttribute('aria-busy')", $this->methodSource('renderAssignedTerritories'));
		self::assertStringNotContainsString('territoryDialog(null', $this->methodSource('renderAssignedTerritories'));
		self::assertStringNotContainsString('completeTerritoryAssignment', $this->methodSource('renderAssignedTerritories'));
		self::assertStringNotContainsString('deleteTerritory', $this->methodSource('renderAssignedTerritories'));
		self::assertStringContainsString('.clm-assigned-territory-cards', $this->styles);
		self::assertStringContainsString('.clm-assigned-territory-diagram', $this->styles);
		self::assertStringContainsString('.clm-assigned-territory-snapshot-details', $this->styles);
		self::assertStringContainsString('.clm-assigned-territory-coordinate-details textarea[readonly]', $this->styles);
	}

	public function test_map_card_group_export_is_bounded_and_discloses_fallbacks(): void {
		$toolbar = $this->methodSource('territoryMapCardsToolbar');
		$export = $this->methodSource('exportTerritoryMapCards');

		self::assertStringContainsString('territoryMapCardGroupId', $toolbar);
		self::assertStringContainsString('congregationAccess && groupIds.length', $toolbar);
		self::assertStringContainsString('Group batch export requires access to every active group', $toolbar);
		self::assertStringContainsString("node('details', { class: 'clm-territory-map-export-options' }", $toolbar);
		self::assertStringContainsString("node('span', { text: 'Export PDFs' })", $toolbar);
		self::assertStringContainsString("class: 'clm-territory-map-export-chevron', 'aria-hidden': 'true'", $toolbar);
		self::assertStringContainsString("class: 'clm-territory-map-export-panel'", $toolbar);
		self::assertStringContainsString("button('Export active group PDF'", $toolbar);
		self::assertStringContainsString("button('Export all cards PDF'", $toolbar);
		self::assertStringContainsString('congregationAccess ?', $toolbar);
		self::assertStringContainsString('available.length > territoryMapLimits.exportCards', $toolbar);
		self::assertStringContainsString('Export all ${available.length.toLocaleString()} active territory cards?', $toolbar);
		self::assertStringContainsString('selectedGroupTerritories()', $toolbar);
		self::assertStringContainsString('territoryMapLimits.exportCards', $toolbar);
		self::assertStringContainsString('openConfirmDialog(', $toolbar);
		self::assertStringContainsString('without a saved map snapshot will use their current geometry', $toolbar);
		self::assertStringContainsString('neither a snapshot nor geometry will show a no-map notice', $toolbar);
		self::assertStringContainsString('active, non-exception territories', $toolbar);
		self::assertStringContainsString('territoryHasServiceGroupAllocation(territory)', $toolbar);
		self::assertStringContainsString('territoryAllocationGroupId(territory)', $toolbar);
		self::assertStringContainsString('territoryMapLimits.exportCards', $export);
		self::assertStringContainsString('allocationGroupId !== null', $export);
		self::assertStringContainsString('if (congregationBatch)', $export);
		self::assertStringContainsString('scope = { congregationBatch: true }', $export);
		self::assertStringContainsString("territory.status !== 'active' || territory.isException", $export);
		self::assertStringContainsString('no longer assigned to the selected responsible group', $export);
		self::assertStringContainsString('exportTerritoryMapCards(selectedTerritories, groupPicker.value)', $toolbar);
		self::assertStringContainsString('exportTerritoryMapCards(available, null, true)', $toolbar);
		self::assertStringContainsString('territoryMapCardsToolbar(territories, groups, boundaryAccess, boundaries)', $this->source);
		$submit = $this->methodSource('submitAuthorizedExport');
		$validator = $this->methodSource('validateAuthorizedExport');
		self::assertStringContainsString('validateAuthorizedExport(authorized)', $submit);
		self::assertStringContainsString('AUTHORIZED_EXPORT_FIELDS', $validator);
		self::assertMatchesRegularExpression("/const AUTHORIZED_EXPORT_FIELDS = new Set\\(\\[[^\\]]*'allocation_group_id'/s", $this->source);
		self::assertMatchesRegularExpression("/const AUTHORIZED_EXPORT_FIELDS = new Set\\(\\[[^\\]]*'congregation_batch'/s", $this->source);
	}

	public function test_master_map_source_is_managed_once_at_congregation_scope(): void {
		$panel   = $this->methodSource('territoryMapMasterReferencePanel');
		$loader  = $this->methodSource('territoryMapLoadMasterSource');
		$clearer = $this->methodSource('territoryMapClearMasterSource');
		$waiter  = $this->methodSource('territoryMapAwaitMasterSource');
		$editor  = $this->methodSource('territoryMapCardEditor');
		$opener  = $this->methodSource('editTerritoryMapCard');
		$toolbar = $this->methodSource('territoryMapCardsToolbar');
		$screen  = $this->methodSource('renderTerritories');

		self::assertSame(1, substr_count($this->source, "input('territoryMasterMapSourceFile'"));
		self::assertSame(1, substr_count($this->source, "button('Load congregation KML/KMZ'"));
		self::assertSame(1, substr_count($this->source, "button('Clear congregation reference'"));
		self::assertStringContainsString('for the whole congregation', $panel);
		self::assertStringContainsString("api('territories/map-source/parse'", $loader);
		self::assertStringContainsString('territoryMasterMapSource = {', $loader);
		self::assertStringContainsString('const generation = ++territoryMasterMapSourceGeneration;', $loader);
		self::assertStringContainsString('generation !== territoryMasterMapSourceGeneration', $loader);
		self::assertStringContainsString('territoryMasterMapSourcePending = tracked;', $loader);
		self::assertStringContainsString('territoryMasterMapSourceGeneration += 1;', $clearer);
		self::assertStringContainsString('territoryMasterMapSourcePending = null;', $clearer);
		self::assertStringContainsString('const pending = territoryMasterMapSourcePending;', $waiter);
		self::assertStringContainsString('try { await pending; } catch', $waiter);
		self::assertStringContainsString('await territoryMapAwaitMasterSource();', $opener);
		$fetch_position = strpos($opener, 'const [territory, saved, boundaryReferenceResponse] = await Promise.all([');
		$wait_position = strpos($opener, 'await territoryMapAwaitMasterSource();');
		$editor_position = strpos($opener, 'const editor = territoryMapCardEditor(');
		self::assertIsInt($fetch_position);
		self::assertIsInt($wait_position);
		self::assertIsInt($editor_position);
		self::assertGreaterThan($fetch_position, $wait_position, 'The editor wait must follow its data requests so a newly started master load cannot be missed.');
		self::assertLessThan($editor_position, $wait_position, 'The editor must snapshot the master source only after the active load settles.');
		self::assertStringContainsString('territoryMapClearMasterSource();', $panel);
		self::assertStringContainsString('function territoryMapCardsToolbar(territories, groups = [], congregationAccess = false, boundarySummaries = [])', $toolbar);
		self::assertStringNotContainsString('territoryMapMasterReferencePanel()', $toolbar);
		self::assertStringContainsString('territoryMapCardsToolbar(territories, groups, boundaryAccess, boundaries)', $screen);
		self::assertStringContainsString('territoryMapMasterReferencePanel()', $screen);
		$boundary_position = strpos($screen, "id: 'clm-territory-boundary-heading'");
		$reference_position = strpos($screen, 'territoryMapMasterReferencePanel()');
		self::assertIsInt($boundary_position);
		self::assertIsInt($reference_position);
		self::assertGreaterThan($boundary_position, $reference_position, 'The congregation master map reference must follow the congregation boundary.');
		self::assertStringContainsString('.clm-territory-admin-section > .clm-territory-map-source', $this->styles);

		self::assertStringNotContainsString('territoryMasterMapSourceFile', $editor);
		self::assertStringNotContainsString('Load congregation KML/KMZ', $editor);
		self::assertStringNotContainsString('Clear congregation reference', $editor);
		self::assertStringNotContainsString("api('territories/map-source/parse'", $editor);
		self::assertStringContainsString('territoryMasterMapSource.features', $editor);
		self::assertStringContainsString("select('territoryMapSourcePolygon'", $editor);
		self::assertStringContainsString('function useReferencePolygon()', $editor);
		self::assertStringContainsString('Use a congregation reference polygon', $editor);
	}

	public function test_road_lookup_clips_crossing_segments_splits_real_junctions_and_rejects_oversized_results(): void {
		$lookup     = $this->methodSource('findRoads');
		$clip       = $this->methodSource('territoryMapClipPolyline');
		$sections   = $this->methodSource('territoryMapClipPolylineToSections');
		$blocks     = $this->methodSource('territoryMapRoadBlockCandidates');
		$junctions  = $this->methodSource('territoryMapRoadJunctionPoints');
		$splitter   = $this->methodSource('territoryMapSplitPolylineAtJunctions');
		$request    = $this->methodSource('territoryMapBuildRoadLookup');
		$normalizer = $this->methodSource('territoryMapBoundarySectionsWithBounds');

		self::assertStringContainsString('function territoryMapSegmentBoundaryParameters(', $this->source);
		self::assertStringContainsString('territoryMapSegmentBoundaryParameters(start, end, boundary)', $clip);
		self::assertStringContainsString('territoryMapPointInBoundary(midpoint, boundary)', $clip);
		self::assertStringContainsString('boundarySections.flatMap((boundary) => territoryMapClipPolyline(points, boundary))', $sections);
		self::assertStringContainsString('territoryMapClipPolylineToSections(points, boundarySections)', $blocks);
		self::assertStringNotContainsString('points.some((point) => territoryMapPointInBoundary', $lookup);
		self::assertStringContainsString('connectedNodes.size < 3', $junctions);
		self::assertStringContainsString('junctionNodeIds.has(String(nodeIds[index]))', $splitter);
		self::assertStringNotContainsString('.some(', $splitter);
		self::assertStringContainsString('territoryMapSplitPolylineAtJunctions(points, nodeIds, junctionNodeIds)', $blocks);
		self::assertStringContainsString('territoryMapClipPolylineToSections(rawBlock, boundarySections)', $blocks);
		self::assertStringContainsString('territoryMapHighlightGeometryIdentity(legacy)', $blocks);
		self::assertStringContainsString('territoryMapBuildRoadLookup(boundarySections)', $lookup);
		self::assertStringContainsString('territoryMapBoundarySectionsWithBounds(boundarySections', $request);
		self::assertStringContainsString('south: Number(bounds.minLat.toFixed(6))', $normalizer);
		self::assertStringContainsString('east: Number(bounds.maxLng.toFixed(6))', $normalizer);
		self::assertStringNotContainsString('query:', $request);
		self::assertStringContainsString('api(`territories/${encodeURIComponent(territory.id)}/road-lookup`', $lookup);
		self::assertStringContainsString('JSON.stringify({ bounds: lookup.bounds })', $lookup);
		self::assertStringNotContainsString('fetch(mapConfiguration', $lookup);
		self::assertStringNotContainsString('overpassUrl', $this->source);
		self::assertStringContainsString('data.elements.length > territoryMapLimits.highlights', $lookup);
		self::assertStringContainsString('territoryMapLimits.highlightPoints', $lookup);
		self::assertStringContainsString("Object.prototype.hasOwnProperty.call(element || {}, 'nodeIds')", $lookup);
		self::assertStringContainsString('territoryMapRoadBlockCandidates(normalizedElements, boundarySections)', $lookup);
		self::assertStringContainsString('candidates.length >= territoryMapLimits.highlights', $blocks);
	}

	public function test_map_editor_keeps_boundary_sections_separate_for_editing_clipping_and_manual_traces(): void {
		$editor  = $this->methodSource('territoryMapCardEditor');
		$clipper = $this->methodSource('territoryMapClipToBoundarySections');

		self::assertStringContainsString('boundarySections: 20', $this->source);
		self::assertStringContainsString('function territoryMapBoundarySections(values', $this->source);
		self::assertStringContainsString('function territoryMapBoundarySectionIndex(point, boundarySections)', $this->source);
		self::assertStringContainsString('let boundarySections = savedBoundaryResult.sections', $editor);
		self::assertStringContainsString('boundarySections: cloneBoundarySections()', $editor);
		self::assertStringContainsString('boundarySections = previous.boundarySections', $editor);
		self::assertStringContainsString("field('Active boundary section', boundarySectionSelect)", $editor);
		self::assertStringContainsString("button('Add section', addBoundarySection", $editor);
		self::assertStringContainsString("button('Delete selected section', deleteBoundarySection", $editor);
		self::assertStringContainsString('version: fractionalZoom ? 5 : 4', $editor);
		self::assertStringContainsString('boundarySections: source.boundarySections.map', $editor);
		self::assertStringNotContainsString("version: 2", $editor);

		self::assertStringContainsString('territoryMapClipToBoundarySections(context, renderBoundarySections, renderState.view)', $editor);
		self::assertStringContainsString('return twiceArea < 0 ? [...section].reverse() : section;', $clipper);
		self::assertStringContainsString('for (const section of screenSections)', $clipper);
		self::assertStringContainsString('context.closePath();', $clipper);
		self::assertStringContainsString('context.clip();', $clipper);

		self::assertStringContainsString('currentRoadBoundarySectionIndex = traceSectionIndex', $editor);
		self::assertStringContainsString('roadTracePoint(keyboardCenterPosition(), keyboardRoadWayId, currentRoadBoundarySectionIndex)', $editor);
		self::assertStringContainsString('const traceBoundary = boundarySections[currentRoadBoundarySectionIndex] || []', $editor);
		self::assertStringContainsString('territoryMapPointInBoundary(traced.point, traceBoundary)', $editor);
		self::assertStringContainsString('boundarySectionIndex: traceSectionIndex', $editor);
		self::assertStringContainsString('boundarySections[pointerState.boundarySectionIndex] || []', $editor);
	}

	public function test_map_editor_loads_other_saved_boundaries_as_editor_only_reference_overlays(): void {
		$references = $this->methodSource('territoryMapSavedBoundaryReferences');
		$editor = $this->methodSource('territoryMapCardEditor');
		$open = $this->methodSource('editTerritoryMapCard');

		self::assertStringContainsString("api('territories/map-card-boundaries')", $open);
		self::assertStringContainsString('territoryMapSavedBoundaryReferences(boundaryReferenceResponse, territory.id)', $open);
		self::assertStringContainsString('territoryMapCardEditor(territory, saved, savedBoundaryReferences)', $open);
		self::assertStringContainsString('territoryId === currentId', $references);
		self::assertStringContainsString('boundarySections: normalized.sections.map', $references);
		self::assertStringContainsString('const savedBoundaryReferencePoints = savedBoundaryReferences.flatMap', $editor);
		self::assertStringContainsString("button('Fit all saved boundaries'", $editor);
		self::assertStringContainsString('for (const reference of savedBoundaryReferences)', $editor);
		self::assertStringContainsString("stroke: 'rgba(80, 87, 94, .30)'", $editor);
		self::assertStringContainsString('if (editor) {', $editor);
		self::assertStringContainsString('reference-only and are not included in this card’s saved image', $editor);
		self::assertStringContainsString('paintMap(output, renderState, false)', $editor);
		$serializer_start = strpos($editor, 'const serializedMetadata =');
		$serializer_end = strpos($editor, 'async function paintMap(', $serializer_start);
		self::assertNotFalse($serializer_start);
		self::assertNotFalse($serializer_end);
		$serializer = substr($editor, $serializer_start, $serializer_end - $serializer_start);
		self::assertStringContainsString('boundarySections: source.boundarySections.map', $serializer);
		self::assertStringNotContainsString('savedBoundaryReferences', $serializer);
		$paint_start = strpos($editor, 'async function paintMap(');
		$paint_end = strpos($editor, 'function editorRenderState()', $paint_start);
		self::assertNotFalse($paint_start);
		self::assertNotFalse($paint_end);
		$paint = substr($editor, $paint_start, $paint_end - $paint_start);
		$editor_gate = strpos($paint, 'if (editor) {');
		$overlay_loop = strpos($paint, 'for (const reference of savedBoundaryReferences)');
		self::assertIsInt($editor_gate);
		self::assertIsInt($overlay_loop);
		self::assertLessThan($overlay_loop, $editor_gate, 'Saved overlays must stay behind the editor-only paint gate.');
	}

	public function test_full_scale_boundary_explorer_is_lazy_scoped_and_keeps_muted_cards_visible(): void {
		$toolbar  = $this->methodSource('territoryMapCardsToolbar');
		$opener   = $this->methodSource('openTerritoryBoundaryExplorer');
		$model    = $this->methodSource('territoryMapBoundaryExplorerData');
		$explorer = $this->methodSource('territoryBoundaryExplorer');
		$gap_mask = $this->methodSource('territoryMapPaintCoverageGapMask');
		$label_planner = $this->methodSource('territoryMapBoundaryExplorerCardLabelPlacements');

		self::assertStringContainsString("congregationAccess ? button('Explore all boundaries'", $toolbar);
		self::assertStringContainsString('openTerritoryBoundaryExplorer(available, boundarySummaries)', $toolbar);
		self::assertStringNotContainsString("api('territories/map-card-boundaries')", $toolbar, 'Opening the page must not reveal map-card geometry.');
		self::assertStringContainsString("api('territories/map-card-boundaries')", $opener);
		self::assertStringNotContainsString('includeRoadLabels', $opener);
		self::assertStringContainsString("api(`territory-boundaries/", $opener);
		self::assertStringContainsString("'Territory coverage explorer'", $opener);
		self::assertStringContainsString("classList.add('clm-territory-boundary-explorer-dialog')", $opener);
		self::assertStringContainsString("territory?.status === 'active' && !territory?.isException", $model);
		self::assertStringContainsString('territoryMapSavedBoundaryReferences(values)', $model);
		self::assertStringNotContainsString("text: 'Show saved road names'", $explorer);
		self::assertStringNotContainsString('drawRoadLabels(', $explorer);
		self::assertStringNotContainsString('roadNamesShown', $explorer);
		self::assertStringContainsString('territoryMapBoundaryExplorerCardLabelPlacements(', $explorer);
		self::assertStringContainsString('const missing = eligible', $model);
		self::assertStringContainsString('const activeIds = new Set(model.cards.map', $explorer);
		self::assertStringContainsString('territoryMapBoundaryExplorerFitPoints(model.cards, outerPoints)', $explorer);
		self::assertStringContainsString('boundaryReferencePoints + territoryMapLimits.congregationBoundaryPoints', $explorer);
		self::assertStringContainsString("'Muted · still shown in grey'", $explorer);
		self::assertStringContainsString("button('Highlight all'", $explorer);
		self::assertStringContainsString("button('Mute all'", $explorer);
		self::assertStringContainsString("button('Fit all'", $explorer);
		self::assertStringContainsString('const zoomStep = 0.25;', $explorer);
		self::assertSame(2, substr_count($explorer, 'changeZoom(view.zoom + zoomStep)'));
		self::assertSame(2, substr_count($explorer, 'changeZoom(view.zoom - zoomStep)'));
		self::assertStringContainsString('delta < 0 ? zoomStep : -zoomStep', $explorer);
		self::assertStringContainsString('territoryMapZoomLabel(renderState.view.zoom)', $explorer);
		self::assertStringContainsString("setAttribute('aria-label', 'Zoom in one quarter level')", $explorer);
		self::assertStringContainsString("setAttribute('aria-label', 'Zoom out one quarter level')", $explorer);
		self::assertStringContainsString("button('Enter full screen'", $explorer);
		self::assertStringContainsString("button('Export HD PNG'", $explorer);
		self::assertStringContainsString("{ value: 'wide', label: 'Wide · 3,200 × 1,600', width: 3200, height: 1600 }", $explorer);
		self::assertStringContainsString("{ value: 'landscape', label: 'Landscape · 2,800 × 2,000', width: 2800, height: 2000 }", $explorer);
		self::assertStringContainsString("value: 'square', label: 'Square · 2,400 × 2,400', width: 2400, height: 2400", $explorer);
		self::assertStringContainsString('fitZoomStep: 0, fitWidthUse: 0.88, fitHeightUse: 0.81, fitVerticalOffset: 0.05', $explorer);
		self::assertStringContainsString("{ value: 'portrait', label: 'Portrait · 2,000 × 2,800', width: 2000, height: 2800 }", $explorer);
		self::assertStringContainsString("'territoryBoundaryExplorerExportFormat'", $explorer);
		self::assertStringContainsString("text: 'Fit all boundaries in export'", $explorer);
		self::assertStringContainsString('format.fitZoomStep ?? 0.25', $explorer);
		self::assertStringContainsString('format.fitWidthUse', $explorer);
		self::assertStringContainsString('format.fitHeightUse', $explorer);
		self::assertStringContainsString('format.fitVerticalOffset', $explorer);
		self::assertStringContainsString('exportTileCache, true, true', $explorer);
		self::assertStringContainsString('Math.sqrt((width * height) / (initialCanvasWidth * initialCanvasHeight))', $explorer);
		self::assertStringContainsString("text: 'Show card names'", $explorer);
		self::assertStringContainsString("text: 'Highlight possible gaps'", $explorer);
		self::assertStringContainsString("globalCompositeOperation = 'destination-out'", $gap_mask);
		self::assertStringContainsString("fillStyle = '#000'", $gap_mask);
		self::assertStringNotContainsString('lineWidth = 3', $gap_mask);
		self::assertStringContainsString('territoryMapBoundaryExplorerLabelLayout(', $label_planner);
		self::assertStringContainsString('territoryMapRectangleCollisionIndex(reservedRectangles', $label_planner);
		self::assertStringContainsString('renderState.namesShown', $explorer);
		self::assertStringContainsString("fillStyle = 'rgba(255, 255, 255, .78)'", $explorer);
		self::assertStringContainsString('context.strokeText(line.text', $explorer);
		$boundary_paint = strpos($explorer, "\n\t\t\tdrawCongregationBoundary(context, renderState.view");
		$card_paint = strpos($explorer, "\n\t\t\tfor (const placement of cardLabelPlacements)", (int) $boundary_paint);
		self::assertIsInt($boundary_paint);
		self::assertIsInt($card_paint);
		self::assertLessThan($card_paint, $boundary_paint, 'The congregation outline must be painted before opaque card badges.');
		self::assertStringContainsString('zoom: view.zoom + Math.log2(exportScale)', $explorer);
		self::assertStringContainsString('const exportTileCache = new Map()', $explorer);
		self::assertStringContainsString("exportCanvas.toBlob", $explorer);
		self::assertStringContainsString("URL.revokeObjectURL(objectUrl)", $explorer);
		self::assertStringContainsString("document.addEventListener('fullscreenchange', syncFullscreenState)", $explorer);
		self::assertStringContainsString("window.addEventListener('resize', handleViewportResize)", $explorer);
		self::assertStringContainsString("new window.ResizeObserver", $explorer);
		self::assertStringContainsString('stage.getBoundingClientRect()', $explorer);
		self::assertStringContainsString('canvas.width = canvasWidth', $explorer);
		self::assertStringContainsString('Math.min(exportWidth / canvasWidth, exportHeight / canvasHeight)', $explorer);
		self::assertStringContainsString('45_000', $explorer);
		self::assertStringNotContainsString('Amber hatching marks parts of the congregation boundary', $explorer);
		self::assertStringContainsString("const gapUnavailableMessage = outerPoints.length", $explorer);
		self::assertStringContainsString("class: 'clm-territory-boundary-explorer-gap-unavailable'", $explorer);
		self::assertStringContainsString("gapControl.setAttribute('aria-describedby', gapUnavailableId)", $explorer);
		self::assertStringContainsString('No saved S-12 boundary', $explorer);
		self::assertStringContainsString("keyshortcuts: 'ArrowUp ArrowDown ArrowLeft ArrowRight Plus Minus F Home'", $explorer);
		self::assertStringContainsString('territoryMapConfigureCanvasSemantics(node(\'canvas\'', $explorer);
		self::assertStringContainsString("canvas.setAttribute('aria-keyshortcuts', String(options.keyshortcuts))", $this->methodSource('territoryMapConfigureCanvasSemantics'));
		self::assertStringContainsString('territoryMapPanControls({', $explorer);
		self::assertStringContainsString('Shift+Tab to go back to the map buttons, or Tab to leave the map.', $explorer);
		self::assertStringNotContainsString('Tab to move to toolbar controls', $this->source);
		self::assertStringContainsString('territoryMapPaintTiles(', $explorer);
		self::assertStringContainsString('const renderBuffer = document.createElement', $explorer);
		self::assertStringContainsString('const gapMaskBuffer = document.createElement', $explorer);
		self::assertStringContainsString('territoryMapPaintCoverageGapMask(', $explorer);
		self::assertStringContainsString('if (destroyed || renderFrame || renderPending) return;', $explorer);
		self::assertStringContainsString('if (isStale()) return', $explorer);
		self::assertStringContainsString("if (event.key === 'Enter') event.preventDefault();", $explorer);
		self::assertStringContainsString('if (event.ctrlKey || event.metaKey) return;', $explorer);
		self::assertStringContainsString('wheelDelta += territoryMapWheelDelta(', $explorer);
		self::assertStringContainsString('window.clearTimeout(wheelZoomTimer)', $explorer);
		self::assertStringContainsString('window.setTimeout(applyWheelZoom, 120)', $explorer);
		self::assertStringContainsString('territoryMapLimits.congregationBoundaryPoints', $opener);
		self::assertStringContainsString('.clm-territory-boundary-explorer-dialog', $this->styles);
		self::assertStringContainsString('.clm-territory-boundary-explorer-row.is-muted', $this->styles);
		self::assertStringContainsString('.clm-territory-boundary-explorer-gap-unavailable', $this->styles);
		self::assertStringContainsString('.clm-territory-boundary-explorer-legend i.is-gap', $this->styles);
		self::assertDoesNotMatchRegularExpression('/\.clm-territory-boundary-explorer-canvas\s*\{[^}]*aspect-ratio/s', $this->styles);
		self::assertStringContainsString('box-sizing: border-box', $this->styles);
		self::assertStringContainsString('.clm-territory-boundary-explorer-map:fullscreen', $this->styles);
		self::assertMatchesRegularExpression('/\.clm-territory-boundary-explorer-toolbar,\s*\.clm-territory-boundary-explorer-toolbar \*\s*\{[^}]*user-select:\s*none;/s', $this->styles);
		self::assertStringContainsString('@media (max-width: 782px)', $this->styles);
	}

	public function test_map_editor_review_regressions_are_runtime_guarded(): void {
		$runtime_test = dirname(__DIR__) . '/tests/territory-map-editor.node-test.mjs';
		$editor       = $this->methodSource('territoryMapCardEditor');
		$card_view    = $this->methodSource('territoryMapCardView');
		self::assertFileExists($runtime_test);
		self::assertStringContainsString('function territoryMapRoadStyle(', $this->source);
		self::assertStringContainsString('function territoryMapRoadPaintStyle(', $this->source);
		self::assertStringContainsString('function territoryMapDrawLines(', $this->source);
		self::assertStringNotContainsString('function territoryMapDrawRoadLabels(', $this->source);
		self::assertStringContainsString("input('territoryMapRoadColor'", $this->source);
		self::assertStringContainsString("input('territoryMapRoadOpacity'", $this->source);
		self::assertStringContainsString("button('Restore green default'", $this->source);
		self::assertStringContainsString("composite: 'multiply'", $this->methodSource('territoryMapRoadPaintStyle'));
		self::assertStringNotContainsString('dash:', $this->methodSource('territoryMapRoadPaintStyle'));
		self::assertStringContainsString('style.opacity', $this->methodSource('territoryMapDrawLines'));
		self::assertStringContainsString('territoryMapDrawLines(context, roadLines, renderState.view, roadPaintStyle)', $editor);
		self::assertStringNotContainsString('territoryMapDrawRoadLabels(', $editor);
		self::assertStringContainsString('dash: active ? [14, 10] : [10, 10]', $editor);
		self::assertStringContainsString("stroke: active ? '#135e96'", $editor);
		self::assertStringNotContainsString("stroke: '#d84315'", $editor);
		self::assertStringNotContainsString('rgba(255, 235, 59', $editor);
		self::assertStringContainsString('.clm-territory-road-style-controls', $this->styles);
		self::assertStringContainsString('version: fractionalZoom ? 5 : 4', $editor);
		self::assertStringContainsString('boundarySections: source.boundarySections.map', $editor);
		self::assertStringContainsString('rotation: territoryMapRotation(source.view.rotation)', $editor);
		self::assertStringContainsString('roadStyle: normalizedRoadStyle', $editor);
		self::assertStringContainsString("roadColorInput.addEventListener('input', () => applyRoadStyle())", $editor);
		self::assertStringContainsString("roadColorInput.addEventListener('change', () => applyRoadStyle(true))", $editor);
		self::assertStringContainsString("roadOpacityInput.addEventListener('input', () => applyRoadStyle())", $editor);
		self::assertStringContainsString("roadOpacityInput.addEventListener('change', () => applyRoadStyle(true))", $editor);
		self::assertStringContainsString('scheduleRender(message, false, announceChange)', $editor);
		self::assertStringContainsString("const roadOpacityValue = node('span', {", $editor);
		self::assertStringNotContainsString("node('output', {\n\t\t\tclass: 'clm-territory-road-opacity-value'", $editor);
		self::assertStringContainsString('territoryMapPrepareCardPayload(', $editor);
		self::assertStringContainsString('territoryMapInitialHighlights(metadata, existingHighlights)', $editor);
		self::assertStringContainsString('territoryMapRoadBlockCandidates(normalizedElements, boundarySections)', $this->methodSource('findRoads'));
		self::assertStringContainsString('function territoryMapBlockReplacements(', $this->source);
		self::assertStringContainsString('function territoryMapStaleRoadHighlights(', $this->source);
		self::assertStringContainsString('Remove the older changed road highlights first.', $editor);
		self::assertStringContainsString('Existing Worked or Partial marks on a replaced whole road are never copied', $editor);
		self::assertStringContainsString('function territoryMapCandidateSelectionState(', $this->source);
		self::assertStringContainsString('function territoryMapApplyCandidateSelection(', $this->source);
		self::assertStringContainsString('Select all found road blocks', $editor);
		self::assertStringContainsString('selectAllControl.indeterminate = selection.some;', $editor);
		self::assertStringContainsString('nextHighlights = territoryMapApplyCandidateSelection(values, highlights, selecting, boundaryPointCount())', $editor);
		self::assertStringContainsString('pushHistory({ preserveCandidates: true });', $editor);
		self::assertStringContainsString('highlights = nextHighlights.map(cloneHighlight);', $editor);
		self::assertStringContainsString('if (!previous.preserveCandidates) candidates = [];', $editor);
		self::assertStringContainsString('Manually traced and unmatched roads were kept.', $editor);
		self::assertStringContainsString('.clm-territory-road-select-all', $this->styles);
		self::assertStringContainsString('.clm-territory-road-selected-count', $this->styles);
		self::assertStringContainsString('tileCache.delete(url)', $this->methodSource('territoryMapLoadTile'));
		self::assertStringContainsString("button('Retry map tiles'", $this->source);
		self::assertStringContainsString("text: 'Captured: '", $card_view);
		self::assertStringContainsString("String(options.capturePlaceholder || 'Not recorded')", $card_view);
		self::assertStringContainsString("[localityLine, capturedLine, numberLine]", $card_view);
		self::assertStringContainsString("{ compact: true, capturePlaceholder: 'On save' }", $editor);
		self::assertMatchesRegularExpression('/\\.clm-s12-card-meta\\s*\\{[^}]*grid-template-columns:\\s*minmax\\(0, 36fr\\) minmax\\(0, 28fr\\) minmax\\(0, 36fr\\);/s', $this->styles);
		self::assertStringContainsString("button('Delete selected point'", $this->source);
		self::assertStringContainsString("button('Start road at map center'", $this->source);
		self::assertStringContainsString("zoomInput.addEventListener('change'", $this->source);
		self::assertStringNotContainsString("zoomInput.addEventListener('input', () => changeZoom", $this->source);
		self::assertStringContainsString('function territoryMapRotation(', $this->source);
		self::assertStringContainsString('function territoryMapRotateDelta(', $this->source);
		self::assertStringContainsString('function territoryMapUnrotateDelta(', $this->source);
		self::assertStringContainsString('function territoryMapRotatedViewportHalfExtents(', $this->source);
		self::assertStringContainsString('territoryMapRotateDelta(deltaX, projected.y - center.y, view.rotation)', $this->methodSource('territoryMapScreenPoint'));
		self::assertStringContainsString('territoryMapUnrotateDelta(x - (width / 2), y - (height / 2), view.rotation)', $this->methodSource('territoryMapLatLngAt'));
		self::assertStringContainsString('const viewportHalfExtents = territoryMapRotatedViewportHalfExtents(view.rotation, width, height);', $this->methodSource('territoryMapTilePlan'));
		$tile_painter = $this->methodSource('territoryMapPaintTiles');
		self::assertStringContainsString('const tilePlan = territoryMapTilePlan(view, width, height, maximumZoom, preserveLogicalZoom);', $tile_painter);
		self::assertStringContainsString('const zoom = preserveLogicalZoom ? boundedZoom', $this->methodSource('territoryMapTileRenderView'));
		self::assertStringContainsString('context.rotate(rotation * Math.PI / 180);', $tile_painter);
		self::assertStringContainsString('territoryMapPaintTiles(target, renderState.view, mapConfiguration, tileCache)', $editor);
		self::assertStringContainsString('const mapDelta = territoryMapUnrotateDelta(', $editor);
		self::assertStringContainsString("input('territoryMapRotation'", $editor);
		self::assertStringContainsString("button('Rotate left 15°'", $editor);
		self::assertStringContainsString("button('Rotate right 15°'", $editor);
		self::assertStringContainsString("button('North up'", $editor);
		self::assertStringContainsString("field('Card rotation'", $editor);
		self::assertStringContainsString('const captured = editorRenderState();', $this->methodSource('previewCurrent'));
		self::assertStringContainsString('.clm-territory-map-rotation', $this->styles);
		self::assertStringContainsString('.clm-territory-map-source-controls .clm-field', $this->styles);
		self::assertMatchesRegularExpression('/@media \(max-width: 782px\).*?\.clm-territory-road-opacity\s*\{[^}]*flex-direction:\s*column;[^}]*min-width:\s*0;/s', $this->styles);
		self::assertStringContainsString('flex: 0 0 auto;', $this->styles);
		self::assertStringContainsString('tests/*.node-test.mjs', (string) file_get_contents(dirname(__DIR__) . '/bin/release-gate.sh'));
	}

	public function test_map_snapshot_renderer_revision_blocks_stale_pages_and_warns_without_condemning_legacy_cards(): void {
		$configuration = $this->methodSource('territoryMapConfiguration');
		$payload       = $this->methodSource('territoryMapPrepareCardPayload');
		$editor        = $this->methodSource('territoryMapCardEditor');
		$preview       = $this->methodSource('previewTerritoryMapCard');
		$notice        = $this->methodSource('territoryMapSavedRendererNotice');

		self::assertSame(1, preg_match('/\bconst territoryMapRendererRevision = ([1-9][0-9]*);/', $this->source, $revisionMatch));
		self::assertSame(Territory_Map_Cards::RENDERER_REVISION, (int) $revisionMatch[1]);
		self::assertStringContainsString('hardcoded in the bundle', $this->source);
		self::assertStringContainsString('rendererRevision: Number.isInteger(configured.rendererRevision)', $configuration);
		self::assertStringContainsString('territoryMapRequireCurrentRenderer(configuredRendererRevision);', $payload);
		self::assertStringContainsString('rendererRevision: territoryMapRendererRevision', $payload);
		self::assertStringContainsString('configuredRendererRevision = territoryMapConfiguration().rendererRevision', $payload);

		self::assertStringContainsString('const rendererReady = territoryMapRendererMatchesConfiguration(mapConfiguration.rendererRevision);', $editor);
		self::assertStringContainsString('territoryMapRequireCurrentRenderer(mapConfiguration.rendererRevision);', $editor);
		self::assertStringContainsString('previewButton.disabled = !rendererReady;', $editor);
		self::assertStringContainsString('stalePageWarning', $editor);
		self::assertStringContainsString('This page cannot preview or save a replacement snapshot.', $this->source);

		self::assertStringContainsString('territoryMapSavedRendererWarning(record)', $preview);
		self::assertStringContainsString('territoryMapSavedRendererWarning(record)', $this->methodSource('territorySavedMapCardGeometryPanel'));
		self::assertStringContainsString('territoryMapSavedRendererWarning(saved)', $this->methodSource('editTerritoryMapCard'));
		self::assertStringContainsString("if (record?.rendererRevision === territoryMapRendererRevision) return '';", $notice);
		self::assertStringContainsString('does not have verified map-renderer tracking', $notice);
		self::assertStringContainsString('different map renderer', $notice);
		self::assertStringNotContainsString('outdated', $notice);
	}

	public function test_card_framing_exposes_the_zoom_used_by_preview_save_and_pdf(): void {
		$editor = $this->methodSource('territoryMapCardEditor');

		self::assertStringContainsString("text: 'Card framing'", $editor);
		self::assertStringContainsString('Preview, the saved S-12 card, assigned-card views, and PDFs', $editor);
		self::assertStringContainsString("field('Card zoom level', node('span'", $editor);
		self::assertStringContainsString('For more road detail, increase Card zoom level', $editor);
		self::assertStringContainsString("class: 'clm-territory-map-zoom-value'", $editor);
		self::assertStringContainsString("min: 2, max: 19, step: 0.25", $editor);
		self::assertStringContainsString('zoomValue.textContent = `Level ${label}`', $editor);
		self::assertStringContainsString('This is the preview and saved card zoom.', $editor);
		self::assertStringContainsString('syncZoomControl(pendingZoom, true)', $editor);
		self::assertStringContainsString("button('Zoom out ¼ level'", $editor);
		self::assertStringContainsString("button('Zoom in ¼ level'", $editor);
		self::assertStringContainsString('changeZoom(view.zoom + 0.25)', $editor);
		self::assertStringContainsString('changeZoom(view.zoom - 0.25)', $editor);
		self::assertStringContainsString('territoryMapPaintTiles(target, renderState.view, mapConfiguration, tileCache)', $editor);
		self::assertStringContainsString('tileUrl(tile.z, tile.x, tile.y)', $this->methodSource('territoryMapPaintTiles'));
		self::assertStringContainsString('Math.floor(zoom)', $this->methodSource('territoryMapTileRenderView'));
		self::assertStringContainsString("button('Fit territory'", $editor);
		self::assertStringContainsString('territoryMapFitView(territoryPoints, view, territoryMapLimits.boundaryPoints)', $editor);
		self::assertStringContainsString("savedCenter ? 'Restore saved framing' : 'Restore initial framing'", $editor);
		self::assertStringContainsString('const captured = editorRenderState();', $editor);
		self::assertStringContainsString('const image = await renderedImageDataUrl(captured);', $editor);
		self::assertStringContainsString('territoryMapPrepareCardPayload(', $editor);
		self::assertStringContainsString('editorRenderState(),', $editor);
		self::assertStringContainsString('zoom: territoryMapClampZoom(source.view.zoom)', $editor);
		self::assertStringContainsString('.clm-territory-map-framing', $this->styles);
		self::assertStringContainsString('.clm-territory-map-zoom-value', $this->styles);
		self::assertStringContainsString('grid-template-columns: auto minmax(150px, 410px)', $this->styles);
		self::assertMatchesRegularExpression('/@media \(max-width: 782px\).*?\.clm-territory-map-zoom-control\s*\{[^}]*flex-direction:\s*column;/s', $this->styles);
	}

	public function test_map_plotting_workspace_can_enter_and_exit_fullscreen_accessibly(): void {
		$editor = $this->methodSource('territoryMapCardEditor');
		$dialog = $this->methodSource('openDialog');

		self::assertStringContainsString("button('Enter full screen', toggleFullscreen", $editor);
		self::assertStringContainsString("fullscreenButton.setAttribute('aria-controls', plottingWorkspaceId)", $editor);
		self::assertStringContainsString("fullscreenButton.setAttribute('aria-pressed', active ? 'true' : 'false')", $editor);
		self::assertStringContainsString('await plottingWorkspace.requestFullscreen()', $editor);
		self::assertStringContainsString('await document.exitFullscreen()', $editor);
		self::assertStringContainsString("plottingWorkspace.addEventListener('fullscreenchange', syncFullscreenState)", $editor);
		self::assertStringContainsString("canvas.focus({ preventScroll: true })", $editor);
		self::assertStringContainsString("fullscreenButton.focus({ preventScroll: true })", $editor);
		self::assertStringContainsString('Press Escape or use Exit full screen to return.', $editor);
		self::assertStringContainsString("class: 'clm-territory-map-section-controls'", $editor);
		self::assertStringContainsString("field('Active boundary section', boundarySectionSelect)", $editor);
		self::assertStringContainsString("button('Fit selected section'", $editor);
		self::assertStringContainsString('addBoundarySectionButton, deleteBoundarySectionButton, fitBoundarySectionButton', $editor);
		self::assertStringContainsString("plottingWorkspace.addEventListener('keydown'", $editor);
		self::assertStringContainsString('if (document.fullscreenElement === plottingWorkspace)', $editor);
		self::assertStringContainsString('if (event.defaultPrevented) event.stopPropagation()', $editor);
		self::assertStringContainsString('dialog.contains(fullscreenScope)', $dialog);
		self::assertStringContainsString('dialogTabbableElements(focusScope)', $dialog);
		self::assertStringContainsString('document.exitFullscreen().catch', $dialog);
		self::assertStringContainsString('.clm-territory-map-plotting-workspace:fullscreen', $this->styles);
		self::assertStringContainsString('.clm-territory-map-plotting-workspace:fullscreen .clm-territory-map-section-controls', $this->styles);
		self::assertMatchesRegularExpression('/\.clm-territory-map-plotting-workspace:fullscreen \.clm-territory-map-canvas-wrap\s*\{[^}]*position:\s*absolute;/s', $this->styles);
		self::assertMatchesRegularExpression('/@media \(max-width: 900px\), \(max-height: 650px\).*?\.clm-territory-map-plotting-workspace:fullscreen\s*\{[^}]*overflow:\s*auto;/s', $this->styles);
		self::assertMatchesRegularExpression('/@media \(max-width: 900px\), \(max-height: 650px\).*?\.clm-territory-map-zoom,.*?\.clm-territory-map-section-controls\s*\{[^}]*max-height:\s*none;[^}]*overflow:\s*visible;/s', $this->styles);
	}

	public function test_map_source_and_card_limits_match_the_server_without_silent_truncation(): void {
		$reference = $this->methodSource('territoryMapReferenceFeatures');
		$highlights = $this->methodSource('territoryMapHighlights');
		$points = $this->methodSource('territoryMapPoints');

		self::assertStringContainsString('referenceFeatures: 2000', $this->source);
		self::assertStringContainsString('referencePoints: 50000', $this->source);
		self::assertStringContainsString('boundarySections: 20', $this->source);
		self::assertStringContainsString('boundaryPoints: 1000', $this->source);
		self::assertStringContainsString('highlights: 500', $this->source);
		self::assertStringContainsString('highlightPoints: 5000', $this->source);
		self::assertStringContainsString('raw.length > territoryMapLimits.referenceFeatures', $reference);
		self::assertStringContainsString('totalPoints + feature.points.length > territoryMapLimits.referencePoints', $reference);
		self::assertStringContainsString('response.featureCount', $reference);
		self::assertStringContainsString('response.pointCount', $reference);
		self::assertStringNotContainsString('.slice(', $reference);
		self::assertStringContainsString('values.length > territoryMapLimits.highlights', $highlights);
		self::assertStringNotContainsString('.slice(', $highlights);
		self::assertStringContainsString('values.length > limit', $points);
		self::assertStringNotContainsString('.slice(', $points);
		self::assertStringContainsString('Simplify it to ${territoryMapLimits.boundaryPoints.toLocaleString()} points or fewer', $this->methodSource('useReferencePolygon'));
		self::assertStringContainsString('point limit across all boundary sections', $this->methodSource('useReferencePolygon'));
	}

	public function test_geometry_editor_is_visual_local_and_keeps_a_structured_fallback(): void {
		self::assertStringContainsString('function territoryGeometryEditor(options = {})', $this->source);
		self::assertStringContainsString("document.createElementNS('http://www.w3.org/2000/svg'", $this->source);
		self::assertStringContainsString("svgNode(coordinates.length >= 3 ? 'polygon' : 'polyline'", $this->source);
		self::assertStringContainsString("svgNode('polyline'", $this->source);
		self::assertStringContainsString("text: 'Manual JSON fallback'", $this->source);
		self::assertStringContainsString('It does not load map tiles, search addresses, or contact a remote service.', $this->source);
		$start = strpos($this->source, 'function territoryGeometryEditor(options = {})');
		$end = strpos($this->source, 'function siteDate(value)', $start);
		self::assertNotFalse($start);
		self::assertNotFalse($end);
		$editor = substr($this->source, $start, $end - $start);
		self::assertStringNotContainsString('fetch(', $editor);
		self::assertStringNotContainsString('new URL(', $editor);
	}

	public function test_geometry_editor_supports_pointer_and_keyboard_point_management(): void {
		$editor = $this->methodSource('territoryGeometryEditor');
		$markerStart = strpos($editor, "const marker = svgNode('g', {");
		$markerEnd = strpos($editor, "marker.addEventListener('pointerdown'", (int) $markerStart);
		self::assertNotFalse($markerStart);
		self::assertNotFalse($markerEnd);
		$markerBlock = substr($editor, $markerStart, $markerEnd - $markerStart);

		self::assertStringContainsString("marker.addEventListener('pointerdown'", $editor);
		self::assertStringContainsString("ArrowUp: [1, 0]", $editor);
		self::assertStringContainsString("event.key === 'Enter' || event.key === ' '", $editor);
		self::assertStringContainsString("event.key === 'Delete' || event.key === 'Backspace'", $editor);
		self::assertStringContainsString("role: 'button'", $markerBlock);
		self::assertStringContainsString("'aria-roledescription': 'movable point'", $markerBlock);
		self::assertStringNotContainsString("role: 'group'", $markerBlock);
		self::assertStringContainsString("'aria-label': `\${activeLabel()} point \${index + 1}: latitude \${point.lat}, longitude \${point.lng}. Press Enter for numeric controls.`", $markerBlock);
		self::assertStringNotContainsString('movable point ${index + 1}', $markerBlock);
		self::assertStringContainsString("marker.setAttribute('aria-label', `\${activeLabel()} point \${pointIndex + 1}: latitude \${point.lat}, longitude \${point.lng}. Press Enter for numeric controls.`);", $editor);
		self::assertStringNotContainsString('movable point ${pointIndex + 1}', $editor);
		self::assertStringContainsString("class: 'clm-geometry-point-row', role: 'group'", $editor);
		self::assertStringContainsString("'aria-keyshortcuts': 'Enter Space ArrowUp ArrowDown ArrowLeft ArrowRight Delete Backspace'", $markerBlock);
		self::assertStringContainsString("button('Move up'", $editor);
		self::assertStringContainsString("button('Move down'", $editor);
		self::assertStringContainsString("button('Delete'", $editor);
		self::assertStringContainsString("button('Add coordinate'", $editor);
		self::assertStringContainsString('geometryPointPageSize = 50', $this->source);
		self::assertStringContainsString('else draftLat.focus()', $editor);
		self::assertStringContainsString('focusPoint(pointPage * geometryPointPageSize)', $editor);
		self::assertStringContainsString('.clm-geometry-marker-hit', $this->styles);
		self::assertStringContainsString('stroke-width: 36', $this->styles);
		self::assertStringContainsString('pointer-events: stroke', $this->styles);
	}

	public function test_coordinate_validation_is_bounded_and_errors_are_reported_locally(): void {
		self::assertStringContainsString('const decimalCoordinatePattern =', $this->source);
		self::assertStringContainsString("typeof value === 'number'", $this->source);
		self::assertStringContainsString("typeof value === 'string' && decimalCoordinatePattern.test(value.trim())", $this->source);
		self::assertStringContainsString(': Number.NaN', $this->source);
		self::assertStringContainsString('editorCoordinateNumber(value.lat, `${label} latitude`, -90, 90)', $this->source);
		self::assertStringContainsString('editorCoordinateNumber(value.lng, `${label} longitude`, -180, 180)', $this->source);
		self::assertStringNotContainsString('const lat = Number(value.lat)', $this->source);
		self::assertStringNotContainsString('const lng = Number(value.lng)', $this->source);
		self::assertStringContainsString('invalidInput.setCustomValidity(error.message)', $this->source);
		self::assertStringContainsString('manualStatus.textContent = error.message', $this->source);
		self::assertStringContainsString('function mayAddPoint()', $this->source);
		self::assertStringContainsString('const limit = activeRoad >= 0 ? geometryLimits.coordinates : geometryLimits.polygon;', $this->source);
		self::assertStringContainsString('if (limits.maxInputBytes && geometryByteLength(source) > limits.maxInputBytes)', $this->source);
		self::assertStringContainsString('if (limits.maxItems && value.length > limits.maxItems)', $this->source);
		self::assertStringContainsString('if (value.length > maxItems)', $this->source);
		self::assertStringContainsString('maxBytes: geometryLimits.jsonBytes', $this->source);
		self::assertStringContainsString("if (!addMode || suppressCanvasClick || !mayAddPoint()) return;", $this->source);
		self::assertStringContainsString("if (!mayAddPoint()) return;", $this->source);
		self::assertStringContainsString('.clm-geometry-workspace', $this->styles);
		self::assertStringContainsString('touch-action: none', $this->styles);
		self::assertStringContainsString('@media (max-width: 782px)', $this->styles);
	}

	public function test_point_drag_is_throttled_and_a_plain_activation_cannot_move_geometry(): void {
		$start = strpos($this->source, 'function beginPointDrag(event, index, marker, bounds)');
		$end = strpos($this->source, 'function renderCanvas()', $start);
		self::assertNotFalse($start);
		self::assertNotFalse($end);
		$drag = substr($this->source, $start, $end - $start);

		self::assertStringContainsString('const dragThreshold = 4;', $drag);
		self::assertStringContainsString('Math.hypot(moveEvent.clientX - startX, moveEvent.clientY - startY) < dragThreshold', $drag);
		self::assertStringContainsString("const cancelled = 'pointercancel' === finishEvent.type", $drag);
		self::assertStringContainsString('if (dragging && !cancelled)', $drag);
		self::assertStringContainsString('activeCoordinates()[index] = originalPoint', $drag);
		self::assertStringContainsString('window.requestAnimationFrame(flushPoint)', $drag);
		self::assertStringContainsString('updateActiveCanvasGeometry(dragBounds, index)', $drag);
		self::assertSame(1, substr_count($drag, 'syncJson();'));
	}

	public function test_territory_progress_uses_versioned_cycle_and_map_source_writes(): void {
		$screen       = $this->methodSource('renderTerritoryProgress');
		$map          = $this->methodSource('territoryProgressMap');
		$work         = $this->methodSource('territoryAllocationWorkStatusController');
		$apply        = $this->methodSource('territoryApplyAllocationWorkStatus');
		$admin_status = $this->methodSource('territoryAllocationCycleStatus');

		self::assertStringContainsString('includeHistory=1&historyOffset=${historyOffset}', $screen);
		self::assertStringNotContainsString('historyLimit=', $screen);
		self::assertStringContainsString('Number(cycleData?.pagination?.historyLimit)', $screen);
		self::assertStringContainsString("api(`territory-allocation-cycles/\${encodeURIComponent(savingDetail.id)}/progress`", $screen);
		self::assertStringContainsString("api(`territory-allocation-cycles/\${encodeURIComponent(shownDetail.id)}/refresh-source`", $screen);
		self::assertStringContainsString("button('Update roads from latest S-12'", $screen);
		self::assertStringContainsString('targetSourceRevision: comparison.targetSourceRevision', $screen);
		self::assertStringContainsString('Return the affected old roads to Not worked', $screen);
		self::assertStringContainsString('workedRoadIds: progress.workedRoadIds', $screen);
		self::assertStringContainsString('partialRoadIds: progress.partialRoadIds', $screen);
		self::assertStringContainsString('expectedVersion: currentDetail.rowVersion', $screen);
		self::assertStringContainsString('sourceRevision', $screen);
		self::assertStringContainsString("/complete`", $screen);
		self::assertStringContainsString("/reopen`", $screen);
		self::assertStringContainsString("['cancelled', 'Superseded']", $screen);
		self::assertStringContainsString("readOnly: detail.status !== 'in_progress'", $screen);
		self::assertStringContainsString("detail.current && detail.status === 'completed'", $screen);
		self::assertStringContainsString('let progressSavePromise = null;', $screen);
		self::assertStringContainsString('savingMap.setPending(true);', $screen);
		self::assertStringContainsString('const liveState = currentMap ? currentMap.read()', $screen);
		self::assertStringContainsString('updateCycleModel(fresh);', $screen);
		self::assertStringContainsString('detailInteractionMode(fresh) !== detailInteractionMode(savingDetail)', $screen);
		self::assertStringContainsString("select('territoryProgressPurposeFilter'", $screen);
		self::assertStringContainsString('cycleData?.stats?.completedCount', $screen);
		self::assertStringContainsString('pagination.historyHasMore', $screen);
		self::assertStringContainsString("button('Older history'", $screen);
		self::assertStringContainsString('cycle.hasMapCard && !cycle.sourceBound', $admin_status);
		self::assertStringContainsString("'Open to load planned roads'", $admin_status);
		self::assertStringContainsString('cycle.hasMapCard && !cycle.sourceBound && !cycle.sourceHydrated', $screen);
		self::assertStringContainsString('`Partial data: ${roadProgressCounts} / ${totalRoads.toLocaleString()} known;', $screen);
		self::assertStringContainsString('updateCycleModel(detail);', $screen);
		self::assertStringContainsString('disabled: readOnly', $map);
		self::assertStringContainsString('if (readOnly || interactionPending)', $map);
		self::assertStringContainsString('setPending: (pending) =>', $map);
		self::assertStringContainsString("stroke: '#15803d', width: 5, opacity: 0.55, composite: 'multiply'", $map);
		self::assertStringContainsString("stroke: '#b45309', width: 7, dash: [14, 9], opacity: 0.76, composite: 'multiply'", $map);
		self::assertStringContainsString("stroke: '#6d28d9', width: 8, opacity: 0.72, composite: 'multiply'", $map);
		self::assertStringContainsString("role: 'checkbox'", $map);
		self::assertStringContainsString("'aria-checked', progressState === 'partial' ? 'mixed'", $map);
		self::assertStringNotContainsString("stroke: 'rgba(255, 255, 255, .9)', width: 10", $map);
		self::assertStringNotContainsString("stroke: 'rgba(255, 255, 255, .98)', width: 15", $map);
		self::assertStringContainsString('focusedRoadId', $map);
		self::assertStringContainsString('clm-territory-progress-road-callout', $map);
		self::assertStringContainsString("event.key !== 'Tab' || document.fullscreenElement !== workspace", $map);
		self::assertStringContainsString('fullscreenReturnFocus', $map);
		self::assertStringContainsString("['completed', 'Completed']", $work);
		self::assertStringContainsString('dateCompletedInput.required = completed', $work);
		self::assertStringContainsString("assignedDateInput?.addEventListener('change', transition)", $work);
		self::assertStringContainsString('baselineStates', $work);
		self::assertStringContainsString('const changed = () =>', $work);
		self::assertStringContainsString('const expectedCycle = () =>', $work);
		self::assertStringContainsString('const setTrackable = (value', $work);
		self::assertStringContainsString('cycle.id !== expectedCycle.id', $apply);
		self::assertStringContainsString('cycle.rowVersion !== expectedCycle.rowVersion', $apply);
		self::assertStringContainsString('!territoryAllocationCycleIdentityMatches(territoryAllocationCycleIdentity(cycle), expectedIdentity)', $apply);
		self::assertStringContainsString('territoryProgressDetail(await api(', $apply);
		self::assertStringContainsString('confirmIncomplete: Boolean(confirmIncomplete)', $apply);
		self::assertStringContainsString('sourceRevision: cycle.sourceRevision', $apply);
		self::assertStringContainsString('function territoryAllocationCycleToken(', $this->source);
		self::assertStringContainsString('const requiresPostPatchCycle = shouldSyncWorkStatus && (workIdentityChanged || scheduleChanged);', $this->source);
		$completeStart = strpos($apply, "if (desiredStatus === 'completed')");
		$completeEnd   = strpos($apply, "if (cycle.status !== 'completed')", $completeStart);
		self::assertNotFalse($completeStart);
		self::assertNotFalse($completeEnd);
		self::assertStringNotContainsString('/reopen`', substr($apply, $completeStart, $completeEnd - $completeStart));
		self::assertStringContainsString('function territoryValidateWorkCompletionDate(', $this->source);
		self::assertStringContainsString('function territoryConfirmIncompleteWorkCompletion(', $this->source);
		self::assertStringContainsString("form.elements.status.value === 'active'", $this->source);
		self::assertStringContainsString('!form.elements.isException.checked', $this->source);
		self::assertStringContainsString("'territory-progress': renderTerritoryProgress", $this->source);
		self::assertStringContainsString('Not in Field Service rotation', $this->source);
		self::assertStringNotContainsString("'Not tracked'", $this->source);
		self::assertStringContainsString('.clm-territory-progress-layout {', $this->styles);
		self::assertStringContainsString('.clm-territory-progress-map:fullscreen {', $this->styles);
		self::assertStringContainsString('.clm-territory-progress-road-callout {', $this->styles);
		self::assertStringContainsString('.clm-territory-progress-road-row[hidden] {', $this->styles);
		self::assertStringContainsString('.clm-territory-progress-state-control[data-state="partial"] {', $this->styles);
		self::assertStringContainsString('.clm-territory-progress-pagination {', $this->styles);
		self::assertMatchesRegularExpression('/\.clm-territory-progress-source-review-button\s*\{[^}]*max-width:\s*100%;[^}]*height:\s*auto;[^}]*white-space:\s*normal;[^}]*overflow-wrap:\s*anywhere;[^}]*text-align:\s*left;/s', $this->styles);
	}

	public function test_territory_action_menu_items_preserve_a_visible_focus_outline(): void {
		self::assertMatchesRegularExpression(
			'/\.clm-territory-action-item:hover,\s*\.clm-territory-action-item:focus-visible\s*\{([^}]*)\}/s',
			$this->styles,
			'Expected hover/focus-visible rule for territory action menu items.'
		);
		preg_match('/\.clm-territory-action-item:hover,\s*\.clm-territory-action-item:focus-visible\s*\{([^}]*)\}/s', $this->styles, $hoverFocusRule);
		self::assertStringContainsString('background: #f0f6fc;', $hoverFocusRule[1]);
		self::assertStringNotContainsString('outline: none', $hoverFocusRule[1]);

		self::assertMatchesRegularExpression(
			'/(?:^|\n)\.clm-territory-action-item:focus-visible\s*\{[^}]*outline:\s*2px solid var\(--clm-primary\);[^}]*outline-offset:\s*-2px;/s',
			$this->styles
		);
		self::assertDoesNotMatchRegularExpression(
			'/(?:^|\n)\.clm-territory-action-item:focus-visible\s*\{[^}]*outline:\s*none;/s',
			$this->styles
		);
		self::assertDoesNotMatchRegularExpression(
			'/(?:^|\n)\.clm-territory-action-item:focus-visible\s*\{[^}]*box-shadow:\s*inset 2px 0 0 var\(--clm-primary\);/s',
			$this->styles
		);
		self::assertMatchesRegularExpression(
			'/@media\s*\(forced-colors:\s*active\)\s*\{(?:[^{}]|\{[^{}]*\})*\.clm-territory-action-item:focus-visible\s*\{[^}]*outline:\s*2px solid Highlight;[^}]*outline-offset:\s*-2px;/s',
			$this->styles
		);
	}

	public function test_approval_dialog_filters_assignable_cards_and_offers_inline_retries(): void {
		$screen = $this->methodSource('renderTerritories');
		$approveDialog = $this->methodSource('territoryRequestApproveDialog');
		$issueDialog = $this->methodSource('territoryIssueDialog');
		$assigneeForm = $this->methodSource('territoryAssigneeFormSection');
		$publisherField = $this->methodSource('territoryPublisherField');
		$retryHelper = $this->methodSource('inlineRetryNotice');

		self::assertStringContainsString('territories: assignable', $screen);
		self::assertStringContainsString('inlineRetryNotice(', $screen);
		self::assertStringContainsString("api('territory-requests?status=open')", $screen);
		self::assertStringContainsString('String(territoryAllocationGroupId(territory)) === requestGroupId', $approveDialog);
		self::assertStringContainsString('territoryServiceGroupLabel(territoryAllocationGroupId(territory), groupNames)', $approveDialog);
		self::assertStringContainsString('submitDisabled: noEligibleCards', $approveDialog);
		self::assertStringContainsString('territoryAssigneeFormSection(', $approveDialog);
		self::assertStringContainsString('territoryAssigneeFormSection(', $issueDialog);
		self::assertStringContainsString('territoryPublisherField(', $assigneeForm);
		self::assertStringContainsString("inlineRetryNotice('Could not load publishers.'", $publisherField);
		self::assertStringContainsString("role: 'alert'", $retryHelper);
		self::assertStringContainsString("'aria-live': 'assertive'", $retryHelper);
		self::assertStringContainsString('.clm-inline-retry.notice {', $this->styles);
		self::assertStringContainsString('.clm-inline-empty-notice.notice {', $this->styles);
	}

	private function methodSource(string $method): string {
		$start = strpos($this->source, "function {$method}(");
		self::assertNotFalse($start);
		$candidates = array_filter(
			array(
				strpos($this->source, "\n\tfunction ", $start + 10),
				strpos($this->source, "\n\tasync function ", $start + 10),
			),
			static fn (int|false $position): bool => false !== $position
		);
		self::assertNotEmpty($candidates);
		$next = min($candidates);
		return substr($this->source, $start, $next - $start);
	}
}
