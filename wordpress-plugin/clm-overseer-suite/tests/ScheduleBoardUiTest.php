<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ScheduleBoardUiTest extends TestCase {
	private string $client;
	private string $styles;
	private string $board;

	protected function setUp(): void {
		$plugin       = dirname( __DIR__ );
		$this->client = (string) file_get_contents( $plugin . '/assets/admin-app.js' );
		$this->styles = (string) file_get_contents( $plugin . '/assets/admin.css' );
		$start        = strpos( $this->client, 'function createScheduleAssignmentBoard' );
		$end          = strpos( $this->client, 'async function renderWeek', false === $start ? 0 : $start );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$this->board = substr( $this->client, (int) $start, (int) $end - (int) $start );
	}

	public function test_living_video_parts_offer_one_optional_presenter_slot_in_the_board(): void {
		self::assertStringContainsString( "['livingVideo', 'Living video']", $this->client );
		self::assertStringContainsString( "case 'livingVideo':\n\t\t\tcase 'talk':", $this->client );
	}

	public function test_candidate_panel_stays_within_the_viewport_with_one_scrolling_list(): void {
		self::assertMatchesRegularExpression( '/\.clm-schedule-candidates \{[^}]*position: sticky;[^}]*max-height: calc\(100dvh - var\(--clm-schedule-sticky-top\) - 16px\);[^}]*overflow-y: auto;/s', $this->styles );
		self::assertMatchesRegularExpression( '/\.clm-schedule-candidate-list \{[^}]*flex-shrink: 1;[^}]*min-height: 120px;/s', $this->styles );
	}

	public function test_board_loads_only_the_selected_slots_eligible_candidates(): void {
		self::assertStringContainsString('const params = new URLSearchParams({ role: String(slot.role) });', $this->board);
		self::assertStringContainsString('api(`parts/${encodeURIComponent(slot.part.id)}/eligible?${params.toString()}`)', $this->board);
		self::assertStringContainsString( "listOf(candidateData, 'candidates', 'participants')", $this->board );
		self::assertStringContainsString( 'candidate?.assignmentContext', $this->board );
		self::assertStringNotContainsString( "api('participants/directory')", $this->board );
	}

	public function test_middle_song_is_displayed_as_the_first_living_part(): void {
		self::assertStringContainsString( 'function isMiddleSongCandidate(part) {', $this->board );
		self::assertStringContainsString( "part?.section === 'living'", $this->board );
		self::assertStringContainsString( "part?.partType === 'song'", $this->board );
		self::assertStringContainsString( "!/prayer/i.test(String(part?.title || ''))", $this->board );
		self::assertStringContainsString( 'const middleSong = parts.find(isMiddleSongCandidate) || null;', $this->board );
		self::assertStringContainsString( 'return part === middleSong;', $this->board );
		self::assertStringContainsString( 'part.section === section && !isMiddleSong(part)', $this->board );
		self::assertStringContainsString( "return section === 'living'", $this->board );
		self::assertStringContainsString( '? [...parts.filter(isMiddleSong), ...sectionParts]', $this->board );
		self::assertStringNotContainsString( '? [...sectionParts, ...parts.filter(isMiddleSong)]', $this->board );
		self::assertStringContainsString( 'const sectionParts = partsForDisplaySection(section);', $this->board );
		self::assertStringContainsString( "const partNumberLabel = !isMiddleSong(part) && part.partNumber ? `Part \${part.partNumber}` : 'Meeting item';", $this->board );
		$ministry_section = strpos( $this->board, "['ministry', 'Apply Yourself to the Field Ministry']" );
		$living_section   = strpos( $this->board, "['living', 'Living as Christians']" );
		$heading          = strpos( $this->board, "lane.append(node('h3', { text: label }));" );
		$parts_loop       = strpos( $this->board, 'for (const part of sectionParts) {' );
		self::assertNotFalse( $ministry_section );
		self::assertNotFalse( $living_section );
		self::assertLessThan( $living_section, $ministry_section );
		self::assertNotFalse( $heading );
		self::assertNotFalse( $parts_loop );
		self::assertLessThan( $parts_loop, $heading );
	}

	public function test_candidate_context_shows_exact_adjacent_week_parts_accessibly(): void {
		self::assertStringContainsString( "'currentWeek',", $this->board );
		self::assertStringContainsString( "candidate?.sameWeekConflict === true ? 'Already assigned this week' : 'This week'", $this->board );
		self::assertStringContainsString( "'is-current-week'", $this->board );
		self::assertStringContainsString( "['previousWeek', 'Previous week', 'is-previous-week']", $this->board );
		self::assertStringContainsString( "['nextWeek', 'Next week', 'is-next-week']", $this->board );
		self::assertStringContainsString( 'assignmentContextDetail', $this->board );
		self::assertStringContainsString( '`${title} (${role})`', $this->board );
		self::assertStringContainsString( 'class: `clm-schedule-candidate-context-item ${item.stateClass}`', $this->board );
		self::assertStringContainsString( 'const candidateHint = [assignmentContextHint, priorMonth]', $this->board );
		self::assertStringContainsString( 'title: candidateHint || null,', $this->board );
		self::assertStringContainsString( "const candidateAction = selectedSlot?.assignment ? 'Replace' : 'Assign'", $this->board );
		// The spoken name is the words on the button (name, appointment, action, adjacent weeks), then the slot it fills.
		self::assertStringContainsString( "candidateButton.setAttribute('aria-label', accessibleLabel(", $this->board );
		self::assertStringContainsString( 'visibleControlText(candidateButton),', $this->board );
		self::assertStringContainsString( "`as \${slotLabel(selectedSlot)} for \${selectedSlot?.part?.title || 'this part'}`", $this->board );
		self::assertStringNotContainsString( "class: 'screen-reader-text'", $this->board );
		self::assertStringContainsString( "text: candidateAction", $this->board );
		self::assertStringNotContainsString( "text: 'Worked previous week'", $this->board );
		self::assertStringNotContainsString( "detail: 'Assigned'", $this->board );
		self::assertStringContainsString( '.clm-schedule-candidate-context {', $this->styles );
		self::assertStringContainsString( 'flex-wrap: wrap;', $this->styles );
		self::assertStringContainsString( '.clm-schedule-candidate-context-item.is-current-week', $this->styles );
		self::assertStringContainsString( '.clm-schedule-candidate-context-item.is-previous-week', $this->styles );
		self::assertStringContainsString( '.clm-schedule-candidate-context-item.is-next-week', $this->styles );
	}

	public function test_candidate_drawer_can_warn_and_show_same_week_override_candidates_per_slot(): void {
		self::assertStringContainsString("button('Show people with same-week conflicts'", $this->board);
		self::assertStringContainsString("potentialToggle.setAttribute('aria-pressed', 'false')", $this->board);
		self::assertStringContainsString("potentialToggle.setAttribute('aria-controls', candidateListId)", $this->board);
		self::assertStringContainsString("potentialToggle.setAttribute('aria-describedby', potentialHelpId)", $this->board);
		self::assertStringContainsString("title: 'Show additional candidates?'", $this->board);
		self::assertStringContainsString('Giving them this part may create a double assignment.', $this->board);
		self::assertStringContainsString('includeSameWeekConflicts = false;', $this->board);
		self::assertStringContainsString("params.set('includeSameWeekConflicts', '1')", $this->board);
		self::assertStringContainsString('candidate.sameWeekConflict === true', $this->board);
		self::assertStringContainsString("'Already assigned this week'", $this->board);
		self::assertStringContainsString('sameWeekAssignmentSummary(candidate)', $this->board);
		self::assertStringContainsString('This will give them more than one assignment this week. Please review before continuing.', $this->board);
		self::assertStringContainsString('allowSameWeekConflict: candidate.sameWeekConflict === true', $this->board);
		self::assertStringContainsString('? candidate.sameWeekConflictToken', $this->board);
		self::assertStringContainsString('mutationPending || candidateLoadPending', $this->board);
		self::assertStringContainsString('candidates = candidates.filter((candidate) => candidate.sameWeekConflict !== true)', $this->board);
		self::assertStringContainsString('Additional candidates could not be loaded. Standard candidates are still shown.', $this->board);
		self::assertStringContainsString("'aria-labelledby': drawerTitleId", $this->board);
		self::assertStringContainsString('.clm-schedule-potential-controls {', $this->styles);
		self::assertStringContainsString('.clm-schedule-candidate-button.is-same-week-conflict', $this->styles);
	}

	public function test_candidate_drawer_displays_server_supplied_appointment_accessibly_without_using_it_as_the_override_signal(): void {
		self::assertStringContainsString("elder: 'Elder'", $this->board);
		self::assertStringContainsString("ministerialServant: 'Ministerial servant'", $this->board);
		self::assertStringContainsString("class: 'clm-schedule-candidate-appointment'", $this->board);
		self::assertStringContainsString('visibleControlText(candidateButton),', $this->board);
		self::assertStringContainsString('candidate.sameWeekConflict === true', $this->board);
		self::assertStringNotContainsString('candidate.appointment === true', $this->board);
	}

	public function test_auto_assign_result_survives_rerender_and_warns_about_fallbacks(): void {
		self::assertStringContainsString( 'const result = await api(`weeks/${encodeURIComponent(id)}/auto-assign`', $this->client );
		self::assertMatchesRegularExpression( '/await renderWeek\(id\);\s+showAutoAssignResult\(result\);/', $this->client );
		self::assertStringContainsString( 'result?.consecutiveFallbacks', $this->client );
		self::assertStringContainsString( 'if (consecutiveFallbacks > 0)', $this->client );
		self::assertStringContainsString( 'no non-consecutive eligible candidate was available', $this->client );
		self::assertStringContainsString( "'warning'", $this->client );
		self::assertStringContainsString( 'result?.assigned', $this->client );
		self::assertStringContainsString( 'result?.skipped', $this->client );
	}

	public function test_month_screen_exposes_the_complete_import_assign_and_export_workflow(): void {
		self::assertStringContainsString( "text: 'Build this month’s meeting schedule'", $this->client );
		self::assertStringContainsString( "button('Import EPUB workbook'", $this->client );
		self::assertStringContainsString( "accept: '.epub,application/epub+zip'", $this->client );
		self::assertStringNotContainsString( "accept: '.pdf,.epub", $this->client );
		self::assertStringNotContainsString( 'Choose a PDF or EPUB workbook.', $this->client );
		self::assertStringContainsString( 'PDF workbook import is not supported.', $this->client );
		self::assertStringContainsString( "button('Auto-fill this month'", $this->client );
		self::assertStringContainsString( "button('Assign people'", $this->client );
		self::assertStringContainsString( "button('Export S-140 schedule'", $this->client );
		self::assertStringContainsString( "['schedule-pdf', 'S-140 PDF document (.pdf)']", $this->client );
		self::assertStringContainsString( "['schedule-docx', 'S-140 Word document (.docx)']", $this->client );
		self::assertStringContainsString( "['schedule-slips-pdf', 'S-89 assignment slips (.pdf)']", $this->client );
		self::assertStringContainsString( 'Student assignment slips (S-89)', $this->client );
		self::assertStringContainsString( 'await copySupportMessage(preview.value, preview);', $this->client );
		// Every slip has its own button, so each one says which slip it copies.
		self::assertStringContainsString( "copyButton.setAttribute('aria-label', `Copy slip for \${partName}, \${studentLabel}`);", $this->client );
		self::assertStringContainsString( "button('Download PDF'", $this->client );
		self::assertStringContainsString( "button('Share slip'", $this->client );
		self::assertStringContainsString( 'Non-app students only', $this->client );
		self::assertStringContainsString( "button('Copy all shown slips'", $this->client );
		self::assertStringNotContainsString( 'week.scheduleMonth', $this->client, 'GET weeks/{id} has no such field.' );
		self::assertStringContainsString( "type: 'schedule-single-slip-pdf'", $this->client );
		self::assertStringContainsString( 'Data copied or shared leaves WordPress hosting safeguards.', $this->client );
		self::assertStringNotContainsString( "['schedule-html', 'Printable S-140 HTML (.html)']", $this->client );
		self::assertStringContainsString( 'async function autoAssignScheduleMonth(weeks, period, revisionState)', $this->client );
		self::assertStringContainsString( "runScheduleMonthAction(activeButton, 'Auto-filling…', () => api('schedule/auto-assign'", $this->client );
		self::assertStringNotContainsString( 'for (const week of weeks)', $this->client );
		self::assertStringContainsString( 'Existing assignments will be kept', $this->client );
		self::assertStringContainsString( '.clm-schedule-workflow-steps', $this->styles );
	}

	public function test_month_reset_is_explicit_reversible_and_stale_safe(): void {
		self::assertStringContainsString( 'api(`schedule/revisions?month=${encodeURIComponent(displayPeriod.month)}&year=${encodeURIComponent(displayPeriod.year)}`)', $this->client );
		self::assertStringContainsString( "button('Clear this month’s assignments'", $this->client );
		self::assertStringContainsString( 'Number(revisionState.assignmentCount) > 0', $this->client );
		self::assertStringContainsString( 'This removes both auto-filled and manually chosen names.', $this->client );
		self::assertStringContainsString( 'A restorable version will be saved first.', $this->client );
		self::assertStringContainsString( "() => api('schedule/reset'", $this->client );
		self::assertStringContainsString( 'expectedToken: revisionState.stateToken', $this->client );
		self::assertStringContainsString( 'Previous versions (', $this->client );
		self::assertStringContainsString( '() => api(`schedule/revisions/${encodeURIComponent(revisionId)}/restore`', $this->client );
		self::assertStringContainsString( 'It cannot update PDFs, Word files, printed copies, messages, or screenshots already shared.', $this->client );
		self::assertStringContainsString( 'assignment slot${Number(revision.assignmentCount) === 1', $this->client );
		self::assertStringContainsString( 'Empty version restored; all assignment slots are now clear.', $this->client );
		self::assertStringContainsString( 'This saved version already matches the live schedule; nothing changed.', $this->client );
		self::assertStringContainsString( 'data-clm-schedule-month-action', $this->client );
		self::assertStringNotContainsString( 'sensitiveUnlockWasCancelled', $this->client );
		self::assertStringContainsString( '{ hideCancel: true, initialFocus: intro, trackChanges: false }', $this->client );
		self::assertStringContainsString( '.clm-schedule-revision-card', $this->styles );
	}

	public function test_sensitive_actions_use_the_existing_wordpress_session_without_a_secondary_prompt(): void {
		self::assertStringContainsString( "headers.set('X-WP-Nonce', config.nonce || '')", $this->client );
		self::assertStringContainsString( "credentials: 'same-origin'", $this->client );
		self::assertStringContainsString( "() => api('schedule/reset'", $this->client );
		self::assertStringContainsString( "await api('assignments'", $this->board );
		self::assertStringNotContainsString( 'withSensitiveUnlock', $this->client );
		self::assertStringNotContainsString( 'unlockSensitive', $this->client );
		self::assertStringNotContainsString( 'sensitive-unlock', $this->client );
		self::assertStringNotContainsString( 'clm_sensitive_unlock_required', $this->client );
		self::assertStringNotContainsString( 'Local WP Admin password', $this->client );
		self::assertStringNotContainsString( 'local-password', $this->client );
		self::assertStringNotContainsString( 'MFA check', $this->client );
		self::assertMatchesRegularExpression(
			'/function fail\\(error\\) \\{\\s*showError\\(error, \\(\\) => start\\(\\)\\);\\s*\\}/',
			$this->client
		);
		self::assertStringContainsString( "'Sign in again'", $this->client );
		self::assertStringContainsString( 'result?.sessionsRevoked', $this->client );
	}

	public function test_revision_metadata_failure_keeps_the_schedule_visible_and_month_mutations_fail_closed(): void {
		self::assertStringContainsString(
			'let revisionState = { available: false, assignmentCount: 0, stateToken: null, revisions: [] };',
			$this->client
		);
		self::assertMatchesRegularExpression(
			'/if \\(!scheduleArchiveView && displayPeriod\\) \\{\\s*'
			. 'try \\{[\\s\\S]+?schedule\\/revisions[\\s\\S]+?available: true[\\s\\S]+?'
			. '\\} catch \\(error\\) \\{\\s*revisionStateError = error;/',
			$this->client
		);
		self::assertStringContainsString( 'autoFillButton.disabled = !revisionState.available;', $this->client );
		self::assertStringContainsString(
			"if (!revisionState?.available || !/^[a-f0-9]{64}$/.test(String(revisionState.stateToken || '')))",
			$this->client
		);
		self::assertStringContainsString( 'if (revisionState.available && Number(revisionState.assignmentCount) > 0)', $this->client );
		self::assertStringContainsString( 'if (revisionState.available) {', $this->client );
		self::assertStringContainsString( 'Month-wide assignment tools are temporarily unavailable.', $this->client );
		self::assertStringContainsString( "button('Try loading month tools again'", $this->client );
	}

	public function test_month_mutations_block_navigation_and_refresh_only_explicit_stale_states(): void {
		$lock_start = strpos( $this->client, 'async function runScopedMonthAction' );
		$lock_end   = strpos( $this->client, 'async function runScheduleMonthAction', false === $lock_start ? 0 : $lock_start );
		self::assertNotFalse( $lock_start );
		self::assertNotFalse( $lock_end );
		$lock_helper = substr( $this->client, (int) $lock_start, (int) $lock_end - (int) $lock_start );

		$schedule_lock_start = strpos( $this->client, 'async function runScheduleMonthAction' );
		$schedule_lock_end   = strpos( $this->client, 'function openRevisionHistoryDialog', false === $schedule_lock_start ? 0 : $schedule_lock_start );
		self::assertNotFalse( $schedule_lock_start );
		self::assertNotFalse( $schedule_lock_end );
		$schedule_lock = substr( $this->client, (int) $schedule_lock_start, (int) $schedule_lock_end - (int) $schedule_lock_start );

		self::assertStringContainsString( "const staleScheduleActionCodes = new Set(['clm_stale_schedule_month', 'clm_stale_schedule_week', 'clm_stale_revision']);", $this->client );
		self::assertStringContainsString( 'staleScheduleActionCodes.has(error?.code)', $this->client );
		self::assertStringNotContainsString( 'if (error?.status === 409)', $this->client );
		self::assertSame( 2, substr_count( $this->client, 'if (scheduleActionWasStale(error))' ) );
		self::assertSame( 2, substr_count( $this->client, 'isStaleError: scheduleActionWasStale' ) );
		self::assertStringContainsString( 'await refreshAfterStaleScheduleAction(error);', $this->client );

		self::assertStringContainsString( "mount.setAttribute('inert', '');", $lock_helper );
		self::assertStringContainsString( "mount.setAttribute('aria-busy', 'true');", $lock_helper );
		self::assertStringContainsString( 'mount.classList.add(pendingClass);', $lock_helper );
		self::assertStringContainsString( "if (pendingCode) error.code = pendingCode;\n\t\t\tthrow error;", $lock_helper );
		self::assertStringContainsString( 'runScopedMonthAction({', $schedule_lock );
		self::assertStringContainsString( "pendingClass: 'clm-schedule-month-pending'", $schedule_lock );
		self::assertStringContainsString( 'pendingCode: scheduleMonthActionPendingCode', $schedule_lock );
		self::assertStringContainsString( "runScheduleMonthAction(activeButton, archived ? 'Archiving…' : 'Restoring…'", $this->client );
		self::assertStringNotContainsString( 'if (scheduleMonthActionPending) return null;', $this->client );
		self::assertStringContainsString( '#clm-overseer-app.clm-schedule-month-pending', $this->styles );
		self::assertStringContainsString( 'pointer-events: none;', $this->styles );
	}

	public function test_revision_copy_describes_the_noop_checkpoint_condition_accurately(): void {
		self::assertStringContainsString( 'If a restored version differs from the live schedule, the current assignments are saved first', $this->client );
		self::assertStringContainsString( 'If they differ from the live schedule, the current assignments will be saved first.', $this->client );
		self::assertStringNotContainsString( 'Restoring one first saves the current assignments as another version.', $this->client );
		self::assertStringNotContainsString( 'The current assignments will be saved first.`', $this->client );
	}

	public function test_revision_restore_intent_is_consumed_before_the_authenticated_request(): void {
		$dialog_start = strpos( $this->client, 'function openRevisionHistoryDialog' );
		$dialog_end   = strpos( $this->client, 'function scheduleRevisionHistoryDialog', false === $dialog_start ? 0 : $dialog_start );
		self::assertNotFalse( $dialog_start );
		self::assertNotFalse( $dialog_end );
		$dialog_helper = substr( $this->client, (int) $dialog_start, (int) $dialog_end - (int) $dialog_start );

		self::assertStringContainsString( 'form.dataset.restoreRevisionId = revision.id;', $dialog_helper );
		self::assertMatchesRegularExpression(
			'/const revisionId = form\\.dataset\\.restoreRevisionId;\\s*'
			. 'const restoreButton = requestedRestoreButton;\\s*'
			. 'delete form\\.dataset\\.restoreRevisionId;\\s*'
			. 'requestedRestoreButton = null;\\s*'
			. 'if \\(!revisionId \\|\\| !\\(restoreButton instanceof HTMLButtonElement\\)\\) \\{\\s*'
			. 'if \\(lockDuringRestore\\) restorePending = false;\\s*'
			. 'return;\\s*'
			. '\\}[\\s\\S]+?'
			. 'restoreRevision\\(revisionId, restoreButton\\)/',
			$dialog_helper
		);
		self::assertStringContainsString(
			"runScheduleMonthAction(restoreButton, 'Restoring…', () => api(`schedule/revisions/\${encodeURIComponent(revisionId)}/restore`",
			$this->client
		);
		self::assertStringNotContainsString( 'runScheduleMonthAction(requestedRestoreButton', $this->client );
	}

	public function test_week_assignment_history_is_attributed_scoped_and_restored_through_the_nested_endpoint(): void {
		$dialog_start = strpos( $this->client, 'function openRevisionHistoryDialog' );
		$dialog_end   = strpos( $this->client, 'function scheduleRevisionHistoryDialog', false === $dialog_start ? 0 : $dialog_start );
		self::assertNotFalse( $dialog_start );
		self::assertNotFalse( $dialog_end );
		$dialog_helper = substr( $this->client, (int) $dialog_start, (int) $dialog_end - (int) $dialog_start );

		$start = strpos( $this->client, 'function scheduleWeekRevisionHistoryDialog' );
		$end   = strpos( $this->client, 'async function resetScheduleMonth', false === $start ? 0 : $start );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$history = substr( $this->client, (int) $start, (int) $end - (int) $start );

		self::assertStringContainsString( "return String(revision?.actorName || 'System');", $this->client );
		self::assertStringContainsString( 'openRevisionHistoryDialog({', $history );
		self::assertStringContainsString( 'showActor: true', $history );
		self::assertStringContainsString( 'checkRestorable: true', $history );
		self::assertStringContainsString( 'const actor = showActor ? scheduleRevisionActor(revision) : null;', $dialog_helper );
		self::assertStringContainsString( 'p(`Change made by ${actor}`, \'clm-muted\')', $dialog_helper );
		self::assertStringContainsString( 'scheduleRevisionDate(revision.createdAt)', $history );
		self::assertStringContainsString( 'Restoring one changes this week only', $history );
		self::assertStringContainsString( 'Other weeks will not change.', $history );
		self::assertStringContainsString(
			'Assignment history does not undo edits to week details or meeting parts.',
			$history
		);
		self::assertStringContainsString( 'const structureMatches = checkRestorable ? revision?.restorable !== false : true;', $dialog_helper );
		self::assertStringContainsString( 'if (checkRestorable) restoreButton.disabled = !restorable;', $dialog_helper );
		self::assertStringContainsString(
			'api(`weeks/${encodeURIComponent(weekId)}/revisions/${encodeURIComponent(revisionId)}/restore`',
			$history
		);
		self::assertStringContainsString( 'body: JSON.stringify({ expectedToken: revisionState.stateToken })', $history );
		self::assertStringContainsString( 'renderWeek(weekId)', $history );
		self::assertStringNotContainsString( 'renderSchedule()', $history );
		self::assertStringContainsString( '{ hideCancel: true, initialFocus: intro, trackChanges: false }', $dialog_helper );
	}

	public function test_week_assignment_restore_is_single_flight(): void {
		$dialog_start = strpos( $this->client, 'function openRevisionHistoryDialog' );
		$dialog_end   = strpos( $this->client, 'function scheduleRevisionHistoryDialog', false === $dialog_start ? 0 : $dialog_start );
		self::assertNotFalse( $dialog_start );
		self::assertNotFalse( $dialog_end );
		$dialog_helper = substr( $this->client, (int) $dialog_start, (int) $dialog_end - (int) $dialog_start );

		$start = strpos( $this->client, 'function scheduleWeekRevisionHistoryDialog' );
		$end   = strpos( $this->client, 'async function resetScheduleMonth', false === $start ? 0 : $start );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$history = substr( $this->client, (int) $start, (int) $end - (int) $start );

		self::assertStringContainsString( 'lockDuringRestore: true', $history );
		self::assertStringContainsString( 'if (lockDuringRestore && (!restorable || restorePending)) return;', $dialog_helper );
		self::assertStringContainsString( 'if (lockDuringRestore) restorePending = true;', $dialog_helper );
		self::assertStringContainsString( 'restoreButtons.forEach((buttonElement) => {', $dialog_helper );
		self::assertStringContainsString( "history.setAttribute('aria-busy', 'true');", $dialog_helper );
		self::assertStringContainsString( 'restorePending = false;', $dialog_helper );
		self::assertStringContainsString( "history.removeAttribute('aria-busy');", $dialog_helper );
	}

	public function test_week_history_load_failure_keeps_the_assignment_board_visible_and_restore_disabled(): void {
		$start = strpos( $this->client, 'async function renderWeek' );
		$end   = strpos( $this->client, 'function serviceScheduleWeekKey', false === $start ? 0 : $start );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$week = substr( $this->client, (int) $start, (int) $end - (int) $start );

		self::assertStringContainsString( 'api(`weeks/${encodeURIComponent(id)}/revisions`)', $week );
		self::assertStringContainsString( '.catch((error) => ({ data: null, error }))', $week );
		self::assertStringContainsString( '? { ...revisionResult.data, available: true }', $week );
		self::assertStringContainsString( 'historyButton.disabled = !revisionState.available;', $week );
		self::assertStringContainsString(
			'Assignment history could not be loaded. The schedule remains visible',
			$week
		);
		self::assertStringContainsString(
			'createScheduleAssignmentBoard(week, id, preferences.showPreviousMonthInline === true)',
			$week
		);
	}

	public function test_dom_builders_and_week_renderer_omit_null_conditional_children(): void {
		self::assertSame(
			2,
			substr_count( $this->client, 'if (child == null || child === false) continue;' ),
			'HTML and SVG builders must omit absent children instead of rendering their string values.'
		);

		$start = strpos( $this->client, 'async function renderWeek' );
		$end   = strpos( $this->client, 'function serviceScheduleWeekKey', false === $start ? 0 : $start );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$week = substr( $this->client, (int) $start, (int) $end - (int) $start );

		self::assertStringContainsString( "...(cancelledWeek ? [node('p', {", $week );
		self::assertStringContainsString( "...(week.circuitVisit && !cancelledWeek && !week.circuitVisitProgramInvalid ? [node('p', {", $week );
		self::assertStringContainsString( '...(parts.length', $week );
		self::assertStringContainsString( '...(revisionResult.error ? [div(', $week );
		self::assertStringNotContainsString( "cancelledWeek ? node('p', {", $week );
		self::assertStringNotContainsString( "week.circuitVisit && !cancelledWeek ? node('p', {", $week );
	}

	public function test_archived_month_cards_do_not_expose_assignment_or_edit_affordances(): void {
		self::assertStringContainsString( "const weekActions = !scheduleArchiveView ? div({ class: 'clm-schedule-week-actions' }", $this->client );
		self::assertMatchesRegularExpression(
			"/const assignPeopleButton = button\\('Assign people'[\\s\\S]+?const weekActions = !scheduleArchiveView \\?[\\s\\S]+?assignPeopleButton,[\\s\\S]+?text: 'More options'[\\s\\S]+?\\]\\) : null;/",
			$this->client
		);
		self::assertStringContainsString( "scheduleArchiveView ? ' is-read-only' : ''", $this->client );
		self::assertStringContainsString( 'This month is archived and read-only. Restore it before changing assignments', $this->client );
		self::assertStringContainsString( '.clm-schedule-week-card.is-read-only', $this->styles );
	}

	public function test_cancelled_week_disables_only_assignment_opening_and_explains_why(): void {
		self::assertStringContainsString(
			"const assignPeopleButton = button('Assign people', () => renderWeek(week.id).catch(fail));",
			$this->client
		);
		self::assertStringContainsString( 'if (midweekMeetingCancelled(week)) {', $this->client );
		self::assertStringContainsString( 'assignPeopleButton.disabled = true;', $this->client );
		self::assertStringContainsString(
			"assignPeopleButton.setAttribute('aria-label', 'Assign people unavailable: meeting cancelled by congregation event');",
			$this->client
		);
		self::assertStringContainsString(
			"assignPeopleButton.setAttribute('aria-describedby', cancellationStatusId);",
			$this->client
		);
		self::assertStringContainsString(
			"text: `\${cancelledMeetingLabel(week)} — assignments are unavailable for this week.`",
			$this->client
		);
		self::assertStringContainsString(
			"\${midweekMeetingCancelled(week) ? ' is-cancelled' : ''}",
			$this->client
		);
		self::assertMatchesRegularExpression(
			"/const weekActions = !scheduleArchiveView \\?[\\s\\S]+?assignPeopleButton,[\\s\\S]+?node\\('details', \\{ class: 'clm-schedule-week-options' \\}/",
			$this->client
		);
		self::assertStringContainsString( '.clm-schedule-week-card.is-cancelled {', $this->styles );
		self::assertStringContainsString( '.clm-schedule-week-cancelled {', $this->styles );
		self::assertStringContainsString(
			'.clm-schedule-week-card.is-cancelled .clm-schedule-week-actions > .button:disabled {',
			$this->styles
		);
		self::assertStringContainsString( 'opacity: 1;', $this->styles );
	}

	public function test_direct_cancelled_week_detail_is_read_only_except_for_clearing_retained_names(): void {
		self::assertStringContainsString( 'const cancelledWeek = midweekMeetingCancelled(week);', $this->board );
		self::assertStringContainsString( 'const assignmentReadOnly = cancelledWeek || circuitRepairMode;', $this->board );
		self::assertStringContainsString(
			"const board = div({ class: `clm-schedule-board\${cancelledWeek ? ' is-cancelled' : ''}\${assignmentReadOnly ? ' is-read-only' : ''}` });",
			$this->board
		);
		self::assertStringContainsString( 'if (!cancelledWeek && part.circuitVisitManaged !== true) {', $this->board );
		self::assertStringContainsString( 'if (assignmentReadOnly) {', $this->board );
		self::assertStringContainsString( "class: 'clm-assignment-slot is-read-only'", $this->board );
		self::assertStringContainsString(
			"'Retained assignment — use Clear if this name should be removed'",
			$this->board
		);
		self::assertStringContainsString(
			"'No assignment can be added while this meeting is cancelled'",
			$this->board
		);
		self::assertStringContainsString( "record.clear = button('Clear', () => clearAssignment(record), true);", $this->board );
		self::assertStringContainsString(
			"'This meeting is cancelled. Schedule details are read-only; Clear remains available only to remove names retained from before the cancellation.'",
			$this->board
		);
		self::assertStringContainsString(
			"div({ class: 'clm-schedule-layout' }, assignmentReadOnly ? sections : [sections, drawer])",
			$this->board
		);
		self::assertMatchesRegularExpression(
			"/const toolbarActions = \\[[\\s\\S]+?Back to weeks[\\s\\S]+?\\];\\s*const cancelledWeek = midweekMeetingCancelled\\(week\\);\\s*if \\(!cancelledWeek\\) \\{[\\s\\S]+?Add part[\\s\\S]+?Auto-fill assignments/",
			$this->client
		);
		self::assertStringContainsString(
			"'Meeting cancelled — this schedule is read-only. Existing names may still be cleared.'",
			$this->client
		);
		self::assertStringContainsString( '.clm-schedule-board.is-cancelled .clm-schedule-layout,', $this->styles );
		self::assertStringContainsString( '.clm-schedule-board.is-read-only .clm-schedule-layout {', $this->styles );
		self::assertStringContainsString( '.clm-assignment-slot.is-read-only {', $this->styles );
	}

	public function test_circuit_visit_week_shows_the_special_program_without_disabling_assignments(): void {
		self::assertStringContainsString( 'function scheduleMeetingDateLabel(value)', $this->client );
		self::assertStringContainsString(
			"week.rescheduled && !midweekMeetingCancelled(week) ? ' is-rescheduled' : ''",
			$this->client
		);
		self::assertStringContainsString(
			'`Circuit visit — midweek meeting is ${scheduleMeetingDateLabel(week.meetingDate)} and uses the special circuit-visit program.`',
			$this->client
		);
		self::assertStringContainsString(
			'`Circuit visit — this midweek meeting is ${scheduleMeetingDateLabel(week.meetingDate)}. The Bible Study is omitted; Concluding Comments is followed by the Circuit Overseer’s Service Talk, then the closing song and prayer.`',
			$this->client
		);
		self::assertStringContainsString(
			"week.rescheduled && !midweekMeetingCancelled(week) ? badge(`Circuit visit · \${scheduleMeetingDateLabel(week.meetingDate)}`, 'active') : null",
			$this->client
		);
		self::assertStringContainsString(
			"!supportWeekDate(week) && !week.cancelled ? badge('Date needs review', 'sensitive') : null",
			$this->client
		);
		self::assertStringContainsString( '.clm-schedule-week-card.is-rescheduled {', $this->styles );
		self::assertStringContainsString( '.clm-schedule-week-rescheduled {', $this->styles );
		self::assertStringNotContainsString( 'if (week.rescheduled) {' . "\n" . "\t\t\t\tassignPeopleButton.disabled", $this->client );
	}

	public function test_circuit_overseer_service_talk_is_external_read_only_and_has_no_participant_slot(): void {
		self::assertStringContainsString( "part?.circuitVisitRole === 'serviceTalk'", $this->client );
		self::assertStringContainsString( 'const circuitServiceTalk = part.circuitVisitRole === \'serviceTalk\';', $this->board );
		self::assertStringContainsString( "const circuitProgramSettings = ['serviceTalk', 'closingSong'].includes(part.circuitVisitRole);", $this->board );
		self::assertStringContainsString( "text: 'Circuit overseer'", $this->board );
		self::assertStringContainsString( "text: externalSpeakerName || 'Name TBD'", $this->board );
		self::assertStringContainsString( 'This external speaker is saved with the circuit-visit event and is not a service-group participant.', $this->board );
		self::assertStringContainsString( 'if (!cancelledWeek && part.circuitVisitManaged !== true)', $this->board );
		self::assertStringContainsString( '&& !week.circuitVisitConflict', $this->board );
		self::assertStringContainsString( "? 'Edit Service Talk details'", $this->board );
		self::assertStringContainsString( ": 'Edit closing song number';", $this->board );
		self::assertStringContainsString( "text: 'Part settings'", $this->board );
		self::assertStringContainsString( "'data-circuit-visit-part-settings-summary': part.circuitVisitRole", $this->board );
		self::assertStringContainsString( "part.circuitVisitRole === 'closingSong' && part.songNumber == null", $this->board );
		self::assertStringContainsString( "badge('Song number TBD', 'sensitive')", $this->board );
		self::assertStringContainsString( '.clm-schedule-external-speaker {', $this->styles );
	}

	public function test_circuit_visit_retained_bible_study_assignments_are_clear_only(): void {
		self::assertStringContainsString( "const dormantCircuitAssignments = listOf(week, 'dormantCircuitAssignments');", $this->board );
		self::assertStringContainsString( "text: 'Retained Bible Study assignments'", $this->board );
		self::assertStringContainsString( 'these stored assignments will return if the event is removed', $this->board );
		self::assertStringContainsString( 'const clearOnlySlots = [];', $this->board );
		self::assertStringContainsString( 'for (const record of [...slots, ...clearOnlySlots])', $this->board );
		self::assertStringContainsString( 'record.clear = button(`Clear ${name}`', $this->board );
		self::assertStringNotContainsString( 'assignCandidate(record', $this->board );
		self::assertStringContainsString( '.clm-schedule-dormant-assignments {', $this->styles );
	}

	public function test_circuit_program_can_be_edited_from_the_week_and_uses_event_snapshots(): void {
		self::assertStringContainsString( "button('Edit circuit-visit program'", $this->client );
		self::assertStringContainsString( 'function circuitVisitPartDialog(event, role, refresh)', $this->client );
		self::assertStringContainsString( 'async function openCircuitVisitPartEditor(program, role, refresh)', $this->client );
		self::assertStringContainsString( "if (event?.type !== 'circuit-visit')", $this->client );
		self::assertStringContainsString( 'circuitOverseerName: values.circuitOverseerName', $this->client );
		self::assertStringContainsString( 'serviceTalkTitle: values.serviceTalkTitle', $this->client );
		self::assertStringContainsString( 'body: JSON.stringify({ closingSongNumber: values.closingSongNumber })', $this->client );
		self::assertStringContainsString( "row ? (row.circuitOverseerName ?? '') : (congregationProfile.circuitOverseerName ?? '')", $this->client );
		self::assertStringContainsString( "field('Service Talk title', serviceTalkControl)", $this->client );
		self::assertStringContainsString( "field('Closing song number', closingSongControl)", $this->client );
		self::assertStringContainsString( 'These values are saved with this visit so later Settings changes do not rewrite it.', $this->client );
		self::assertStringContainsString( 'Until a closing song number is entered, schedules and exports show “Song TBD and Prayer”.', $this->client );
		self::assertStringContainsString( 'The circuit-visit calendar entry could not provide its special-program details.', $this->client );
	}

	public function test_archiving_returns_to_the_next_active_month_without_rendering_null(): void {
		self::assertMatchesRegularExpression(
			'/if \\(archived\\) \\{\\s*'
			. 'const updatedArchivedMonths = new Set\\([\\s\\S]+?'
			. 'schedulePeriod = firstUnarchivedPeriod\\(shiftPeriod\\(period, 1\\), updatedArchivedMonths, 1\\);\\s*'
			. 'scheduleArchiveView = false;\\s*'
			. 'scheduleArchivePeriod = null;/',
			$this->client
		);
		self::assertMatchesRegularExpression(
			'/if \\(!scheduleArchiveView && archivedMonths\\.has\\(periodKey\\(schedulePeriod\\)\\)\\) \\{\\s*'
			. 'schedulePeriod = firstUnarchivedPeriod\\(shiftPeriod\\(schedulePeriod, 1\\), archivedMonths, 1\\);\\s*'
			. '\\}/',
			$this->client
		);
		self::assertStringNotContainsString(
			"if (!scheduleArchiveView && archivedMonths.has(periodKey(schedulePeriod))) {\n\t\t\tscheduleArchiveView = true;",
			$this->client
		);
		self::assertStringContainsString( '...(scheduleWorkflow ? [scheduleWorkflow] : [])', $this->client );
		self::assertStringNotContainsString( "\n\t\t\tscheduleWorkflow,\n\t\t\tmonthSection,", $this->client );
		self::assertStringContainsString(
			'const previousPeriod = firstUnarchivedPeriod(shiftPeriod(schedulePeriod, -1), archivedMonths, -1);',
			$this->client
		);
		self::assertStringContainsString(
			'const nextPeriod = firstUnarchivedPeriod(shiftPeriod(schedulePeriod, 1), archivedMonths, 1);',
			$this->client
		);
	}

	public function test_active_schedule_offers_loaded_month_comparisons_without_requiring_an_archive(): void {
		self::assertStringContainsString( 'function scheduleComparisonDefaultLeftPeriod(currentPeriod, comparisonPeriods)', $this->client );
		self::assertStringContainsString(
			'return priorPeriods[priorPeriods.length - 1];',
			$this->client
		);
		self::assertStringContainsString( "api('schedule/months')", $this->client );
		self::assertStringContainsString( "listOf(comparisonMonthsResult.data, 'months')", $this->client );
		self::assertStringContainsString( 'comparisonPeriods.length >= 2', $this->client );
		self::assertStringContainsString(
			"button(scheduleCompareView ? 'Close comparison' : 'Compare months'",
			$this->client
		);
		self::assertStringContainsString(
			'scheduleCompareLeftPeriod = scheduleComparisonDefaultLeftPeriod(schedulePeriod, comparisonPeriods);',
			$this->client
		);
		self::assertStringContainsString( 'scheduleCompareRightPeriod = schedulePeriod;', $this->client );
		self::assertStringContainsString(
			'`schedule/compare?left=${encodeURIComponent(left)}&right=${encodeURIComponent(right)}`',
			$this->client
		);
		self::assertStringContainsString( "compareButton.setAttribute('aria-expanded'", $this->client );
		self::assertStringContainsString( "compareButton.setAttribute('aria-controls', 'clm-schedule-comparison')", $this->client );
		self::assertStringContainsString( "scheduleCompareFocusTarget = 'panel';", $this->client );
		self::assertStringContainsString( "scheduleCompareFocusTarget = 'toggle';", $this->client );
		self::assertStringContainsString( "tabindex: '-1', text: 'Compare meeting schedule months'", $this->client );
		self::assertStringContainsString( "compareButton.dataset.clmScheduleCompareToggle = 'true';", $this->client );
		self::assertStringContainsString( "mount.querySelector('#clm-schedule-comparison-heading')", $this->client );
		self::assertStringContainsString( "mount.querySelector('[data-clm-schedule-compare-toggle=\"true\"]')", $this->client );
		self::assertStringContainsString( 'if (compareFocusElement.isConnected) compareFocusElement.focus();', $this->client );
	}

	public function test_month_comparison_is_read_only_and_highlights_people_used_in_both_months(): void {
		self::assertStringContainsString( 'function normalizeScheduleComparison(payload, requestedLeftPeriod, requestedRightPeriod)', $this->client );
		self::assertStringContainsString( "left: normalizeAssignments(participant?.left)", $this->client );
		self::assertStringContainsString( "right: normalizeAssignments(participant?.right)", $this->client );
		self::assertStringContainsString( "field('First month', select('scheduleCompareLeft'", $this->client );
		self::assertStringContainsString( "field('Second month', select('scheduleCompareRight'", $this->client );
		self::assertStringContainsString( "text: 'Compare meeting schedule months'", $this->client );
		self::assertStringContainsString(
			'Cancelled weeks are omitted, and circuit visits use the rescheduled meeting date.',
			$this->client
		);
		self::assertStringContainsString( "badge('Assigned in both months', 'pending')", $this->client );
		self::assertStringContainsString( 'function scheduleComparisonRoleLabel(value)', $this->client );
		self::assertStringContainsString( "speaker: 'Speaker'", $this->client );
		self::assertMatchesRegularExpression( "/function scheduleComparisonRoleLabel\\(value\\) \\{[^}]+counselor: 'Auxiliary Classroom Counselor'/", $this->client );
		self::assertStringContainsString( "class: 'clm-schedule-comparison-assignments'", $this->client );
		self::assertStringContainsString( "comparisonTable.classList.add('clm-schedule-comparison-table')", $this->client );
		self::assertStringContainsString(
			": assignment.weekLabel || 'Date unavailable';",
			$this->client
		);
		self::assertStringContainsString( 'scheduleComparisonAssignmentList(participant.left, comparison.left.label)', $this->client );
		self::assertStringContainsString( 'scheduleComparisonAssignmentList(participant.right, comparison.right.label)', $this->client );
		self::assertStringContainsString( '.clm-schedule-comparison-table .clm-table', $this->styles );
	}

	public function test_month_comparison_failure_does_not_replace_the_schedule(): void {
		self::assertStringContainsString( 'let scheduleComparisonError = null;', $this->client );
		self::assertStringContainsString( 'scheduleComparisonError = error;', $this->client );
		self::assertStringContainsString( "text: 'The month comparison could not be loaded.'", $this->client );
		self::assertStringContainsString( 'The meeting schedule is still available below.', $this->client );
		self::assertMatchesRegularExpression(
			"/button\\('Try comparison again',[\\s\\S]+?scheduleCompareFocusTarget = 'panel';[\\s\\S]+?renderSchedule\\(\\)/",
			$this->client
		);
		self::assertStringContainsString( '...(comparisonPanel ? [comparisonPanel] : [])', $this->client );
		self::assertStringContainsString( "\n\t\t\tmonthSection,\n\t\t\teventsSection", $this->client );
	}

	public function test_month_screen_offers_workbook_import_when_two_or_fewer_weeks_are_loaded(): void {
		self::assertStringContainsString( 'const showProminentWorkbookImport = weeks.length <= 2;', $this->client );
		self::assertStringContainsString( "showProminentWorkbookImport ? node('li', {}, [", $this->client );
		self::assertMatchesRegularExpression(
			"/showProminentWorkbookImport \\? node\\('li',[\\s\\S]+?button\\('Import EPUB workbook',[\\s\\S]+?\\]\\) : null,/",
			$this->client
		);
		self::assertStringContainsString(
			": 'Auto-fill eligible people, then open any week to review or manually move assignments.'",
			$this->client
		);
		self::assertStringContainsString( '`${showProminentWorkbookImport ? \'2\' : \'1\'}. Auto-fill assignments`', $this->client );
		self::assertStringContainsString( '`${showProminentWorkbookImport ? \'3\' : \'2\'}. Review and export`', $this->client );
		self::assertStringContainsString(
			"optionButtons.push(button('Import missing weeks from workbook', scheduleImportDialog, true));",
			$this->client
		);
		self::assertStringContainsString( 'this is an affordance, not a claim', $this->client );
		self::assertStringContainsString( 'grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));', $this->styles );
	}

	public function test_month_screen_trusts_canonical_schedule_period_rows_from_the_api(): void {
		self::assertGreaterThanOrEqual( 2, substr_count( $this->client, "weeks = listOf(data, 'weeks');" ) );
		self::assertStringNotContainsString(
			"periodKey(week) === periodKey(scheduleArchivePeriod)",
			$this->client
		);
		self::assertStringNotContainsString(
			"!archivedMonths.has(periodKey(week))",
			$this->client
		);
	}

	public function test_workbook_import_keeps_existing_dates_and_commits_only_new_weeks(): void {
		self::assertStringContainsString( 'will be kept unchanged. Only the ${newWeekCount} new week', $this->client );
		self::assertStringContainsString( "week.alreadyExists ? 'Already exists — kept unchanged' : 'New — will import'", $this->client );
		self::assertStringContainsString( "body.append('conflictPolicy', conflicts.length ? 'skip-existing' : 'reject')", $this->client );
		self::assertStringContainsString( 'result.firstImportedMonth', $this->client );
		self::assertStringContainsString( 'existing week${skipped === 1', $this->client );
	}

	public function test_month_screen_presents_each_week_as_one_clear_task(): void {
		self::assertStringContainsString( 'class: `clm-schedule-week-card${scheduleArchiveView', $this->client );
		self::assertStringContainsString( "p('Bible reading', 'clm-schedule-week-label')", $this->client );
		self::assertStringContainsString( "button('Assign people', () => renderWeek(week.id).catch(fail))", $this->client );
		self::assertStringContainsString( "text: 'More options'", $this->client );
		self::assertStringContainsString( "button('Edit week details'", $this->client );
		self::assertStringContainsString( "button('Delete this week'", $this->client );
		self::assertStringContainsString( "button('Add a missing week'", $this->client );
		self::assertStringContainsString( "text: 'Month options'", $this->client );
		self::assertStringContainsString( 'Archive ${periodLabel(displayPeriod)}? You can restore it later', $this->client );
		self::assertStringNotContainsString( "table(['Week', 'Reading', 'Workbook', 'Review', '']", $this->client );
		self::assertStringContainsString( '.clm-schedule-week-card', $this->styles );
		self::assertStringContainsString( '.clm-schedule-week-actions > .button', $this->styles );
		self::assertStringContainsString( 'min-height: 46px;', $this->styles );
	}

	public function test_support_roster_offers_pdf_as_its_only_export_format(): void {
		self::assertStringContainsString( "button('Export PDF roster'", $this->client );
		self::assertStringContainsString( "['support-pdf', 'PDF document (.pdf)']", $this->client );
		self::assertStringNotContainsString( "'support-html'", $this->client );
	}

	public function test_candidate_click_assigns_directly_with_keyboard_escape_fallback(): void {
		self::assertStringContainsString( 'onclick: () => assignCandidate(selectedSlot, candidate)', $this->board );
		self::assertStringNotContainsString( "addEventListener('pointerdown'", $this->board );
		self::assertStringNotContainsString( "document.addEventListener('pointermove'", $this->board );
		self::assertStringNotContainsString( 'document.elementFromPoint', $this->board );
		self::assertStringNotContainsString( 'pickedCandidate', $this->board );
		self::assertStringContainsString( "event.key !== 'Escape'", $this->board );
		self::assertStringContainsString( "'aria-pressed'", $this->board );
		self::assertStringContainsString( 'text: candidateAction', $this->board );
		self::assertStringContainsString( "'aria-live': 'polite'", $this->board );
		self::assertStringNotContainsString( 'innerHTML', $this->board );
	}

	public function test_assignment_workflow_separates_people_from_part_structure(): void {
		self::assertStringContainsString( 'Choose a role, then choose a name from the eligible list.', $this->board );
		self::assertStringContainsString( "class: 'clm-schedule-part-settings'", $this->board );
		self::assertStringContainsString( "text: part.isPlaceholder ? 'Review imported part' : 'Part settings'", $this->board );
		self::assertStringContainsString( "button('Edit part details'", $this->board );
		self::assertStringContainsString( "'Delete entire part'", $this->board );
		self::assertStringContainsString( 'These controls change the workbook item, not the person assigned to it.', $this->board );
		self::assertStringContainsString( 'To assign or change a person, close this dialog and use the role on the schedule board.', $this->client );
		self::assertStringContainsString( '.clm-schedule-part-settings', $this->styles );
	}

	public function test_each_assignment_is_one_server_authoritative_put_with_safe_recovery(): void {
		self::assertStringContainsString( 'const proposedAction = slot.assignment', $this->board );
		self::assertStringContainsString( '`Replace ${assignmentName(slot.assignment)} with ${name}', $this->board );
		self::assertStringContainsString( 'message: `${proposedAction}${warning}`', $this->board );
		self::assertStringContainsString( "await api('assignments'", $this->board );
		self::assertStringContainsString( "method: 'PUT'", $this->board );
		self::assertStringContainsString( 'participantId: candidate.id', $this->board );
		self::assertStringContainsString( 'participantId: null', $this->board );
		self::assertStringContainsString( 'const expectedAssignmentId = slot.assignment?.id ?? null;', $this->board );
		self::assertStringContainsString( 'const expectedParticipantId = slot.assignment?.participantId ?? null;', $this->board );
		self::assertStringContainsString( 'const expectedAssignmentId = slot.assignment.id ?? null;', $this->board );
		self::assertStringContainsString( 'const expectedParticipantId = slot.assignment.participantId ?? null;', $this->board );
		self::assertSame( 2, substr_count( $this->board, 'expectedAssignmentId,' ) );
		self::assertSame( 4, substr_count( $this->board, 'expectedParticipantId' ) );
		self::assertStringContainsString( 'await renderWeek(weekId)', $this->board );
		self::assertStringContainsString( "record.clear.classList.add('clm-schedule-clear')", $this->board );
		self::assertStringContainsString( "board.setAttribute('aria-busy'", $this->board );
		self::assertStringContainsString( "mount.querySelectorAll('button, input, select, textarea')", $this->board );
		self::assertStringContainsString( 'lockedControls.set(control, control.disabled)', $this->board );
		self::assertStringContainsString( 'setBoardBusy(false, slot)', $this->board );
		self::assertStringContainsString( 'const partSlots = part.delegated ? [] : slotsForPart(part, boardClassroomCount, boardHasCounselorPart)', $this->board );
	}

	public function test_chairman_cascade_slots_are_read_only_in_the_board(): void {
		self::assertStringContainsString( 'function isChairmanCascadeSlot(part, role)', $this->client );
		self::assertStringContainsString( "['openingComments', 'concludingComments', 'chairmanTalk'].includes(part?.partType)", $this->client );
		self::assertStringContainsString( 'if (isChairmanCascadeSlot(part, role))', $this->board );
		self::assertStringContainsString( 'text: inheritedStatus', $this->board );
		self::assertStringContainsString( "class: 'clm-schedule-role is-derived'", $this->board );
		self::assertStringContainsString( "role: 'note'", $this->board );
		self::assertMatchesRegularExpression(
			'/if \(isChairmanCascadeSlot\(part, role\)\) \{[\s\S]*?continue;\s*\}\s*const slotButton/',
			$this->board
		);
		self::assertStringContainsString( '.clm-assignment-slot.is-derived', $this->styles );
		self::assertStringContainsString( 'button.clm-assignment-slot:hover:not(:disabled)', $this->styles );
		self::assertStringContainsString( 'cursor: default', $this->styles );
	}

	public function test_board_is_responsive_focus_visible_and_reduced_motion_safe(): void {
		self::assertStringContainsString( '.clm-schedule-layout', $this->styles );
		self::assertStringContainsString( '.clm-schedule-sections', $this->styles );
		self::assertStringContainsString( 'button.clm-assignment-slot:focus-visible', $this->styles );
		self::assertStringContainsString( '.clm-schedule-candidate-action', $this->styles );
		self::assertStringContainsString( '.clm-assignment-action', $this->styles );
		self::assertStringContainsString( '.clm-schedule-delegated', $this->styles );
		self::assertStringContainsString( '@media (max-width: 782px)', $this->styles );
		self::assertStringContainsString( '@media (prefers-reduced-motion: reduce)', $this->styles );
	}

	public function test_candidate_names_and_frequency_badges_use_consistent_columns(): void {
		self::assertStringContainsString( "frequencyBadge.classList.add('clm-schedule-candidate-frequency')", $this->board );
		self::assertStringContainsString( "class: 'clm-schedule-candidate-meta'", $this->board );
		self::assertStringContainsString( '.clm-schedule-candidate-button {', $this->styles );
		self::assertStringContainsString( 'grid-template-columns: minmax(0, 1fr) auto;', $this->styles );
		self::assertStringContainsString( '.clm-schedule-candidate-frequency {', $this->styles );
		self::assertStringContainsString( 'min-width: 112px;', $this->styles );
		self::assertStringContainsString( 'overflow-wrap: anywhere;', $this->styles );
	}
}
