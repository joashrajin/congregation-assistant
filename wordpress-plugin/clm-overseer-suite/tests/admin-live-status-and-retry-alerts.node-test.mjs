import assert from 'node:assert/strict';
import test from 'node:test';
import { json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

test('Publisher Notices renders inlineRetryNotice on load failure and recovers on Try again', async (t) => {
	let noticeCalls = 0;
	let failNotices = true;

	const consolePage = startConsole(t, {
		module: 'dashboard',
		config: {
			canSeePublisherNotices: true,
			congregationProfile: { midweekMeetingDay: 'thursday', weekendMeetingDay: 'sunday' }
		},
		answer: ({ path }) => {
			if (path === 'me') {
				return json({
					groups: [{ id: 1, label: 'North' }],
					stats: {
						participants: 12,
						weeks: 4,
						privacyRequests: 0,
						talks: 2,
						territoriesInProgress: 1
					}
				});
			}
			if (path === 'assignment-notices') {
				noticeCalls += 1;
				if (failNotices) {
					return restError('clm_unavailable', 'Notices temporarily unavailable.', 503);
				}
				return json({
					notices: [
						{
							id: 'notice-1',
							kind: 'midweek',
							date: '2030-04-11',
							part: 'Bible Reading',
							role: 'Student',
							participantName: 'Alex Mercer',
							reason: 'Travelling',
							sentAt: '2030-04-01 08:00:00'
						}
					]
				});
			}
			return null;
		}
	});

	await waitFor(
		() => consolePage.mount.querySelector('.clm-publisher-notices .clm-inline-retry') !== null,
		'publisher notices inline retry alert'
	);
	const panel = consolePage.mount.querySelector('.clm-publisher-notices');
	const alert = panel.querySelector('.clm-inline-retry');
	assert.equal(alert.getAttribute('role'), 'alert');
	assert.equal(alert.getAttribute('aria-live'), 'assertive');
	assert.equal(alert.getAttribute('aria-atomic'), 'true');
	assert.match(alert.textContent, /Notices from publishers could not be loaded\./);
	assert.equal(noticeCalls, 1);

	// Failing again leaves the person on the new Try again button.
	consolePage.button('Try again', alert).focus();
	consolePage.button('Try again', alert).click();
	await waitFor(
		() => !alert.isConnected && consolePage.document.activeElement === panel.querySelector('.clm-inline-retry button'),
		'focus on Try again after a second failure'
	);
	assert.equal(noticeCalls, 2);

	failNotices = false;
	consolePage.button('Try again', panel).click();

	await waitFor(
		() => panel.querySelector('.clm-inline-retry') === null && panel.textContent.includes('Alex Mercer'),
		'publisher notices recovery after retry'
	);
	assert.equal(noticeCalls, 3);
	await waitFor(() => consolePage.document.activeElement === panel.querySelector('h2'), 'focus on the notices heading');
});

test('Mobile Pairing renders inlineRetryNotice for failed connect links and waiting codes and reloads on Try again', async (t) => {
	let failConnectLinks = true;
	let failPairings = true;
	let failDevices = false;
	let connectLinkCalls = 0;
	let pairingCalls = 0;

	const consolePage = startConsole(t, {
		module: 'mobile',
		config: {
			canManageConnectLinks: true,
			canListPairingCodes: true
		},
		answer: ({ path }) => {
			if (path === 'mobile/devices') {
				if (failDevices) return restError('clm_offline', 'Devices offline.', 503);
				return json({ devices: [] });
			}
			if (path === 'mobile/connect-links') {
				connectLinkCalls += 1;
				if (failConnectLinks) {
					return restError('clm_offline', 'Connect links offline.', 503);
				}
				return json({ people: [], links: [] });
			}
			if (path === 'mobile/pairings') {
				pairingCalls += 1;
				if (failPairings) {
					return restError('clm_offline', 'Pairings offline.', 503);
				}
				return json({ codes: [] });
			}
			return null;
		}
	});

	await waitFor(
		() => consolePage.mount.querySelector('.clm-pairing-codes .clm-inline-retry') !== null
			&& consolePage.mount.querySelector('.clm-connect-links .clm-inline-retry') !== null,
		'mobile pairing inline retry alerts'
	);

	const pairingAlert = consolePage.mount.querySelector('.clm-pairing-codes .clm-inline-retry');
	const connectAlert = consolePage.mount.querySelector('.clm-connect-links .clm-inline-retry');
	for (const alert of [pairingAlert, connectAlert]) {
		assert.equal(alert.getAttribute('role'), 'alert');
		assert.equal(alert.getAttribute('aria-live'), 'assertive');
		assert.equal(alert.getAttribute('aria-atomic'), 'true');
		assert.ok(consolePage.hasButton('Try again', alert));
	}
	assert.match(pairingAlert.textContent, /Waiting one-time codes could not be loaded\. Pairings offline\./);
	assert.match(connectAlert.textContent, /Connect links could not be loaded\. Connect links offline\./);
	assert.equal(pairingCalls, 1);
	assert.equal(connectLinkCalls, 1);

	// The whole page fails on the retry: nobody's device was disconnected, so nothing says so.
	failDevices = true;
	consolePage.button('Try again', connectAlert).click();
	await waitFor(() => consolePage.mount.textContent.includes('Devices offline.'), 'the page error after a failed retry');
	assert.doesNotMatch(consolePage.mount.textContent, /disconnected/);

	failDevices = false;
	failConnectLinks = false;
	failPairings = false;
	const callsBefore = { pairingCalls, connectLinkCalls };
	consolePage.button('Try again').click();

	await waitFor(
		() => consolePage.mount.querySelector('.clm-inline-retry') === null
			&& consolePage.mount.textContent.includes('No one-time codes are waiting to be used.')
			&& consolePage.mount.textContent.includes('No links or codes in the last day.'),
		'mobile pairing recovery after Try again'
	);
	assert.equal(pairingCalls, callsBefore.pairingCalls + 1);
	assert.equal(connectLinkCalls, callsBefore.connectLinkCalls + 1);
});

test('Public Talks Add and Edit dialogs show inlineRetryNotice when outlines fail, preserve manual inputs, and restore Outline selector on Try again', async (t) => {
	let failOutlines = true;
	let outlineCalls = 0;
	const saved = [];

	const talk = {
		id: 'talk-1',
		date: '2030-04-07',
		talkNumber: 42,
		title: 'Existing talk title',
		isLocal: true,
		speakerParticipantId: 'speaker-1',
		speakerName: 'Speaker One',
		speakerCongregation: '',
		songNumber: 15,
		outlineId: 'outline-2',
		customOutline: false,
		hasMedia: false,
		mediaNotes: '',
		hospitality: false,
		chairmanParticipantId: null,
		watchtowerReaderParticipantId: null,
		status: 'confirmed',
		rowVersion: 3,
		hospitalityGroupIds: [],
		hospitalityGroups: []
	};
	const candidates = {
		localSpeakers: [{ id: 'speaker-1', firstName: 'Speaker', lastName: 'One', groupLabel: 'North' }],
		sundayChairmen: [],
		watchtowerReaders: [],
		hospitalityHosts: [],
		hospitalityGroups: []
	};
	const outlines = [
		{ id: 'outline-1', number: 1, title: 'How Well Do You Know God?', active: true },
		{ id: 'outline-2', number: 42, title: 'How the Kingdom of God Affects You', active: true }
	];

	const consolePage = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true },
		config: {
			congregationProfile: { midweekMeetingDay: 'thursday', weekendMeetingDay: 'sunday' }
		},
		answer: ({ path, method, body }) => {
			if (path === 'talks/talk-1' && method === 'PUT') {
				saved.push(body);
				return json({ ...talk, rowVersion: 4 });
			}
			if (path === 'talks') return json({ talks: [talk] });
			if (path === 'talks/talk-1') return json(talk);
			if (path === 'talk-assignment-candidates') return json(candidates);
			if (path === 'public-talk-outlines') {
				outlineCalls += 1;
				if (failOutlines) {
					return restError('clm_outlines_unavailable', 'Outlines service unavailable.', 503);
				}
				return json({ outlines });
			}
			return null;
		}
	});

	await waitFor(() => consolePage.hasButton('Add talk'), 'talks view to load');

	// 1. Add public talk dialog
	consolePage.button('Add talk').click();
	await waitFor(() => Boolean(consolePage.dialog()?.querySelector('.clm-inline-retry')), 'add talk outline retry alert');

	let dialog = consolePage.dialog();
	let alert = dialog.querySelector('.clm-inline-retry');
	const titleRow = dialog.querySelector('.clm-talk-title-row');
	assert.equal(alert.getAttribute('role'), 'alert');
	assert.equal(alert.getAttribute('aria-live'), 'assertive');
	assert.equal(alert.getAttribute('aria-atomic'), 'true');
	assert.match(alert.textContent, /Public talk outlines could not be loaded\. Outlines service unavailable\./);
	assert.equal(dialog.querySelector('select[name="outlineId"]'), null);
	// Alert is placed above the title row inside the Talk section.
	assert.ok((alert.compareDocumentPosition(titleRow) & consolePage.window.Node.DOCUMENT_POSITION_FOLLOWING) !== 0);

	// Manual number, title, and song remain usable and survive retry.
	const numberInput = dialog.querySelector('input[name="talkNumber"]');
	const titleInput = dialog.querySelector('input[name="title"]');
	const songInput = dialog.querySelector('input[name="songNumber"]');
	consolePage.set(numberInput, '99');
	consolePage.set(titleInput, 'Manual Talk Title');
	consolePage.set(songInput, '120');

	failOutlines = false;
	consolePage.button('Try again', alert).focus();
	consolePage.button('Try again', alert).click();
	await waitFor(() => dialog.querySelector('select[name="outlineId"]') !== null, 'outline selector restored in add dialog');

	assert.equal(dialog.querySelector('.clm-inline-retry'), null);
	assert.equal(dialog.querySelector('input[name="talkNumber"]').value, '99');
	assert.equal(dialog.querySelector('input[name="title"]').value, 'Manual Talk Title');
	assert.equal(dialog.querySelector('input[name="songNumber"]').value, '120');
	assert.ok(dialog.querySelector('input[name="customOutline"]') !== null);
	assert.equal(consolePage.document.activeElement, dialog.querySelector('select[name="outlineId"]'));
	assert.equal(outlineCalls, 2);

	consolePage.button('Cancel', dialog).click();
	await waitFor(() => consolePage.dialog() === null, 'add talk dialog closed');

	// 2. Edit public talk dialog
	failOutlines = true;
	consolePage.button('Edit').click();
	await waitFor(() => Boolean(consolePage.dialog()?.querySelector('.clm-inline-retry')), 'edit talk outline retry alert');

	dialog = consolePage.dialog();
	alert = dialog.querySelector('.clm-inline-retry');
	assert.equal(alert.getAttribute('role'), 'alert');
	assert.equal(dialog.querySelector('input[name="title"]').value, 'Existing talk title');
	consolePage.set(dialog.querySelector('input[name="title"]'), 'Edited manual title');

	failOutlines = false;
	consolePage.button('Try again', alert).click();
	await waitFor(() => dialog.querySelector('select[name="outlineId"]') !== null, 'outline selector restored in edit dialog');

	assert.equal(dialog.querySelector('.clm-inline-retry'), null);
	// Saving with the talk's outline chosen would put the outline's title over the typed one.
	assert.equal(dialog.querySelector('select[name="outlineId"]').value, '');
	assert.equal(dialog.querySelector('input[name="title"]').value, 'Edited manual title');
	assert.equal(outlineCalls, 4);
	consolePage.button('Update', dialog).click();
	await waitFor(() => saved.length === 1, 'the edited talk to be saved');
	assert.equal(saved[0].title, 'Edited manual title');
	assert.ok(!saved[0].outlineId, 'no outline is sent over a typed title');
	await waitFor(() => consolePage.dialog() === null, 'edit talk dialog closed');

	// 3. Nothing typed: the talk keeps its outline, and someone who moved on keeps the focus.
	failOutlines = true;
	consolePage.button('Edit').click();
	await waitFor(() => Boolean(consolePage.dialog()?.querySelector('.clm-inline-retry')), 'edit talk outline retry alert again');
	dialog = consolePage.dialog();
	failOutlines = false;
	consolePage.button('Try again', dialog.querySelector('.clm-inline-retry')).click();
	const songBox = dialog.querySelector('input[name="songNumber"]');
	songBox.focus();
	await waitFor(() => dialog.querySelector('select[name="outlineId"]') !== null, 'outline selector restored without typing');
	assert.equal(dialog.querySelector('select[name="outlineId"]').value, 'outline-2');
	assert.equal(consolePage.document.activeElement, songBox);
});

test('Field Service Reports announces empty filter transition once and updates saveBarStatus politely without redundant writes', async (t) => {
	const reports = [
		{
			id: 'report-1',
			participantId: 'participant-1',
			groupId: 1,
			participant: { firstName: 'Alice', lastName: 'Adams' },
			month: 8,
			year: 2026,
			ministry: false,
			bibleStudies: 0,
			hours: null,
			pioneerAux: false,
			remarks: null
		},
		{
			id: 'report-2',
			participantId: 'participant-2',
			groupId: 1,
			participant: { firstName: 'Brian', lastName: 'Baker' },
			month: 8,
			year: 2026,
			ministry: false,
			bibleStudies: 0,
			hours: null,
			pioneerAux: false,
			remarks: null
		}
	];

	const consolePage = startConsole(t, {
		module: 'field-service',
		caps: { clm_manage_field_service: true },
		answer: ({ path }) => {
			if (path === 'ui-preferences') return json({ siteDate: '2026-08-15' });
			if (path === 'groups') return json({ groups: [{ id: 1, label: 'North', active: true }] });
			if (path === 'field-service') return json({ reports });
			return null;
		}
	});

	await waitFor(
		() => consolePage.mount.querySelectorAll('input[name$="_participantId"]').length === 2,
		'field service reports table to render'
	);

	const announcer = consolePage.document.getElementById('clm-overseer-announcer');
	const emptyNotice = consolePage.mount.querySelector('.clm-field-service-filter-empty');
	const saveBarStatus = consolePage.mount.querySelector('.clm-settings-save-status');
	const filterInput = consolePage.mount.querySelector('.clm-field-service-search');

	// The announcer reads it, so it is not a live region too.
	assert.equal(emptyNotice.hasAttribute('role'), false);
	assert.equal(emptyNotice.hasAttribute('aria-live'), false);
	assert.equal(emptyNotice.hidden, true);

	assert.equal(saveBarStatus.getAttribute('role'), 'status');
	assert.equal(saveBarStatus.getAttribute('aria-live'), 'polite');
	assert.equal(saveBarStatus.getAttribute('aria-atomic'), 'true');
	assert.equal(saveBarStatus.textContent, 'All changes saved');

	// Track announcer mutations to verify zero-match speaks once, not on every extra keystroke.
	const announcements = [];
	const announcerObserver = new consolePage.window.MutationObserver(() => {
		const text = announcer.textContent.trim();
		if (text) announcements.push(text);
	});
	announcerObserver.observe(announcer, { childList: true, characterData: true, subtree: true });
	t.after(() => announcerObserver.disconnect());

	consolePage.set(filterInput, 'zzz');
	assert.equal(emptyNotice.hidden, false);
	await waitFor(() => announcements.length === 1, 'empty filter announcement');
	assert.equal(announcements[0], 'No publishers match the current filter.');

	// Additional keystrokes while staying at zero matches must not re-announce.
	consolePage.set(filterInput, 'zzzz');
	await new Promise((resolve) => setTimeout(resolve, 25));
	assert.equal(announcements.length, 1);

	// Returning to matches hides notice; filtering to zero again announces once more.
	consolePage.set(filterInput, '');
	assert.equal(emptyNotice.hidden, true);
	consolePage.set(filterInput, 'nope');
	assert.equal(emptyNotice.hidden, false);
	await waitFor(() => announcements.length === 2, 'second empty filter announcement after recovery');
	assert.equal(announcements[1], 'No publishers match the current filter.');
	consolePage.set(filterInput, '');

	// Track saveBarStatus mutations to verify identical unsaved counts do not rewrite textContent.
	let statusWrites = 0;
	const statusObserver = new consolePage.window.MutationObserver(() => {
		statusWrites += 1;
	});
	statusObserver.observe(saveBarStatus, { childList: true, characterData: true, subtree: true });
	t.after(() => statusObserver.disconnect());

	const remarks0 = consolePage.mount.querySelector('input[name="r0_remarks"]');
	remarks0.focus();
	consolePage.set(remarks0, 'A');
	await new Promise((resolve) => setTimeout(resolve, 10));
	assert.equal(saveBarStatus.textContent, '1 unsaved change');
	assert.equal(consolePage.document.activeElement, remarks0);
	assert.equal(statusWrites, 1);

	// Typing more in the same row keeps count at 1 and must not rewrite saveBarStatus.textContent.
	consolePage.set(remarks0, 'AB');
	consolePage.set(remarks0, 'ABC');
	await new Promise((resolve) => setTimeout(resolve, 10));
	assert.equal(saveBarStatus.textContent, '1 unsaved change');
	assert.equal(statusWrites, 1);

	// Editing a second row changes the message to 2 unsaved changes.
	const remarks1 = consolePage.mount.querySelector('input[name="r1_remarks"]');
	remarks1.focus();
	consolePage.set(remarks1, 'Note');
	await new Promise((resolve) => setTimeout(resolve, 10));
	assert.equal(saveBarStatus.textContent, '2 unsaved changes');
	assert.equal(consolePage.document.activeElement, remarks1);
	assert.equal(statusWrites, 2);
});

test('Meeting Attendance announces no-op saves via shared announcer without duplicate live regions or focus changes, and retracts on follow-up edit', async (t) => {
	const consolePage = startConsole(t, {
		module: 'records',
		siteDate: '2026-11-15',
		config: { canManageCongregationRecords: true },
		answer: ({ method, path }) => {
			if (path === 'ui-preferences') return json({ siteDate: '2026-11-15' });
			if (path === 'attendance' && method === 'GET') {
				return json({
					meetings: [
						{
							date: '2026-11-05',
							weekStart: '2026-11-02',
							kind: 'midweek',
							attendance: 80,
							inPersonAttendance: 71,
							onlineAttendance: 9,
							onlineExpected: true,
							manualSkip: false,
							skipReason: ''
						}
					]
				});
			}
			if (path === 'attendance/service-year') return json({ months: [], averageAttendanceMonth: {} });
			return json({});
		}
	});

	await waitFor(() => consolePage.hasButton('Meeting attendance (S-88)'), 'records page');
	consolePage.button('Meeting attendance (S-88)').click();
	await waitFor(() => consolePage.mount.querySelector('[name="a0_inPerson"]') !== null, 'attendance form');

	const announcer = consolePage.document.getElementById('clm-overseer-announcer');
	const form = consolePage.mount.querySelector('form.clm-attendance-form');
	const saveButton = consolePage.button('Save attendance');
	assert.equal(form.querySelector('[role="status"]'), null, 'attendance visual status banner must not carry role="status"');
	assert.equal(form.querySelector('[aria-live]'), null, 'attendance visual status banner must not carry aria-live');

	const announcements = [];
	const observer = new consolePage.window.MutationObserver(() => {
		const text = announcer.textContent.trim();
		if (text) announcements.push(text);
	});
	observer.observe(announcer, { childList: true, characterData: true, subtree: true });
	t.after(() => observer.disconnect());

	saveButton.focus();
	saveButton.click();
	await waitFor(() => announcements.includes('No attendance changes need saving.'), 'no-op attendance announcement');

	assert.equal(consolePage.document.activeElement, saveButton, 'focus must stay on Save button');
	assert.match(form.textContent, /No attendance changes need saving\./);
	assert.equal(consolePage.writes().length, 0);

	// Follow-up edit clears the visual banner and retracts the announcement.
	const inPerson = form.querySelector('[name="a0_inPerson"]');
	consolePage.set(inPerson, '72');
	assert.doesNotMatch(form.textContent, /No attendance changes need saving\./);
	assert.equal(announcer.textContent, '');
});

test('Support Digest dialog mounts separate permanent polite and assertive live regions, re-announces repeated copies, and switches to alert on clipboard error', async (t) => {
	let failClipboard = false;
	const copiedTexts = [];

	const consolePage = startConsole(t, {
		module: 'support',
		styles: true,
		siteDate: '2026-11-15',
		caps: { clm_manage_support_roster: true },
		answer: ({ method, path }) => {
			if (path === 'ui-preferences') return json({ siteDate: '2026-11-15', supportArchivedMonths: [] });
			if (path === 'support') {
				return json({
					weeks: [
						{
							id: 'week-1',
							weekDate: 'November 2–8',
							meetingDate: '2026-11-05',
							assignments: {}
						}
					]
				});
			}
			if (path === 'participants/directory') return json({ participants: [] });
			if (path === 'groups') return json({ groups: [] });
			if (path === 'support/revisions') return json({ revisions: [], assignmentCount: 0, autoFillCount: 0 });
			if (path === 'support/digests/preview' && method === 'POST') {
				return json({
					assigned: 2,
					total: 2,
					complete: true,
					cancelled: false,
					message: 'Combined weekly assignments',
					sections: [
						{ key: 'security', label: 'Attendants', message: 'Attendants assignments' },
						{ key: 'sound', label: 'Sound', message: 'Sound assignments' }
					]
				});
			}
			return null;
		}
	});

	Object.defineProperty(consolePage.window.navigator, 'clipboard', {
		configurable: true,
		value: {
			writeText: async (text) => {
				if (failClipboard) throw new Error('Blocked');
				copiedTexts.push(text);
			}
		}
	});

	await waitFor(() => consolePage.hasButton('Prepare message: weekly assignments for November 2–8'), 'support roster');
	consolePage.button('Prepare message: weekly assignments for November 2–8').click();
	await waitFor(() => consolePage.dialog() !== null, 'support digest dialog');

	const dialog = consolePage.dialog();
	const statusRegion = dialog.querySelector('.clm-dialog-live-status');
	const alertRegion = dialog.querySelector('.clm-dialog-live-alert');
	assert.ok(statusRegion && alertRegion, 'both polite and assertive live regions must be mounted');
	assert.equal(statusRegion.getAttribute('role'), 'status');
	assert.equal(statusRegion.getAttribute('aria-live'), 'polite');
	assert.equal(statusRegion.getAttribute('aria-atomic'), 'true');
	assert.equal(statusRegion.hasAttribute('hidden'), false);
	assert.equal(alertRegion.getAttribute('role'), 'alert');
	assert.equal(alertRegion.getAttribute('aria-live'), 'assertive');
	assert.equal(alertRegion.getAttribute('aria-atomic'), 'true');
	assert.equal(alertRegion.hasAttribute('hidden'), false);

	const emptyStatusStyle = consolePage.window.getComputedStyle(statusRegion);
	const emptyAlertStyle = consolePage.window.getComputedStyle(alertRegion);
	assert.notEqual(emptyStatusStyle.display, 'none', 'mounted status region must not use display: none');
	assert.notEqual(emptyAlertStyle.display, 'none', 'mounted alert region must not use display: none');
	assert.equal(emptyStatusStyle.marginTop, '0px');
	assert.equal(emptyStatusStyle.paddingTop, '0px');

	const attrMutations = [];
	const attrObserver = new consolePage.window.MutationObserver((records) => {
		for (const record of records) {
			if (record.attributeName === 'role' || record.attributeName === 'hidden') {
				attrMutations.push({ target: record.target, attr: record.attributeName });
			}
		}
	});
	attrObserver.observe(statusRegion, { attributes: true });
	attrObserver.observe(alertRegion, { attributes: true });
	t.after(() => attrObserver.disconnect());

	const copyAttendants = consolePage.button('Copy Attendants only', dialog);
	copyAttendants.focus();
	copyAttendants.click();
	await waitFor(() => statusRegion.textContent.includes('Attendants block copied'), 'copy status');
	assert.equal(alertRegion.textContent, '');
	assert.equal(consolePage.document.activeElement, copyAttendants, 'copy success must not move focus');
	assert.deepEqual(copiedTexts, ['Attendants assignments']);

	// Repeating the identical copy clears and re-inserts text on a macrotask.
	const statusHistory = [];
	const textObserver = new consolePage.window.MutationObserver(() => {
		statusHistory.push(statusRegion.textContent);
	});
	textObserver.observe(statusRegion, { childList: true, characterData: true, subtree: true });
	t.after(() => textObserver.disconnect());

	copyAttendants.click();
	await waitFor(
		() => statusHistory.includes('') && statusHistory.at(-1).includes('Attendants block copied'),
		'macrotask re-insertion on repeated copy'
	);

	// Clipboard error writes to the separate alert region and clears the polite status region.
	failClipboard = true;
	consolePage.button('Copy Sound only', dialog).click();
	await waitFor(() => alertRegion.textContent.includes('Automatic clipboard access was blocked.'), 'clipboard alert');
	assert.equal(statusRegion.textContent, '');
	assert.equal(statusRegion.getAttribute('role'), 'status');
	assert.equal(alertRegion.getAttribute('role'), 'alert');
	assert.deepEqual(attrMutations, [], 'live regions must never toggle hidden or mutate role');
});

test('Public Witnessing says how many shifts a filter leaves, and the page itself announces nothing', async (t) => {
	const bundle = {
		today: '2030-04-08',
		groups: [{ id: 1, label: 'North' }],
		locations: [{ id: 'loc-1', name: 'Station Square', address: '', notes: '', active: true, rowVersion: 1 }],
		weeklyShifts: [],
		people: [],
		notApproved: [],
		dates: [
			{
				id: 's-1', date: '2030-04-10', startTime: '09:30', endTime: '11:00',
				locationId: 'loc-1', locationName: 'Station Square', capacity: 1,
				people: [{ participantId: 'p-1', name: 'Hannah Mercer' }], freePlaces: 0,
				cancelled: false, started: false, weekly: false, rowVersion: 1
			},
			{
				id: 's-2', date: '2030-04-11', startTime: '09:30', endTime: '11:00',
				locationId: 'loc-1', locationName: 'Station Square', capacity: 1,
				people: [{ participantId: 'p-2', name: 'Daniel Osei' }], freePlaces: 0,
				cancelled: false, started: false, weekly: false, rowVersion: 1
			}
		]
	};

	const consolePage = startConsole(t, {
		module: 'public-witnessing',
		caps: { clm_manage_service_schedule: true },
		siteDate: bundle.today,
		answer: ({ path }) => (path === 'public-witnessing' ? json(bundle) : null)
	});

	const announcer = consolePage.document.getElementById('clm-overseer-announcer');
	const initialAnnouncements = [];
	const initialObserver = new consolePage.window.MutationObserver(() => {
		const text = announcer.textContent.trim();
		if (text) initialAnnouncements.push(text);
	});
	initialObserver.observe(announcer, { childList: true, characterData: true, subtree: true });
	t.after(() => initialObserver.disconnect());

	await waitFor(() => consolePage.mount.querySelector('[name="witnessingOnlyFree"]') !== null, 'public witnessing page');
	await new Promise((resolve) => setTimeout(resolve, 25));
	assert.equal(
		initialAnnouncements.some((msg) => /shift|free place/i.test(msg)),
		false,
		'initial render must not fire spurious filter announcements'
	);

	const filterBox = consolePage.mount.querySelector('[name="witnessingOnlyFree"]');
	filterBox.focus();
	filterBox.checked = true;
	filterBox.dispatchEvent(new consolePage.window.Event('change', { bubbles: true }));
	const count = consolePage.mount.querySelector('.clm-witnessing-filter-count');
	assert.equal(count.getAttribute('role'), 'status');
	assert.equal(count.textContent, 'Showing 0 of 2 shifts');
	assert.match(consolePage.mount.textContent, /No shift with a free place in this time\./);
	assert.equal(consolePage.document.activeElement, filterBox, 'focus must stay on filter checkbox');

	filterBox.checked = false;
	filterBox.dispatchEvent(new consolePage.window.Event('change', { bubbles: true }));
	assert.equal(consolePage.mount.querySelector('.clm-witnessing-filter-count'), count, 'the count is the same element, so its change is spoken');
	assert.equal(count.textContent, 'Showing 2 of 2 shifts');
	assert.equal(consolePage.document.activeElement, filterBox);
});

test('Notice Board category filter announces empty state and visible count while keeping focus on active button', async (t) => {
	const boardState = {
		notices: [
			{
				id: 'n-1', title: 'Accounts', body: 'Report read.', category: 'accounts',
				isPinned: false, isStanding: false, audienceType: 'all', audienceGroupId: null,
				audienceLabel: 'All publishers', authorName: 'Sam', createdAt: '2026-12-01 09:00:00',
				updatedAt: null, revision: 'r-1', expiresAt: '2026-12-15 09:00:00', attachments: []
			},
			{
				id: 'n-2', title: 'Letter', body: 'Branch letter.', category: 'letters',
				isPinned: false, isStanding: false, audienceType: 'all', audienceGroupId: null,
				audienceLabel: 'All publishers', authorName: 'Sam', createdAt: '2026-12-02 09:00:00',
				updatedAt: null, revision: 'r-1', expiresAt: '2026-12-15 09:00:00', attachments: []
			}
		],
		groups: [{ id: 1, label: 'North' }],
		categories: ['general', 'letters', 'accounts'],
		audienceTypes: ['all', 'elders', 'group'],
		limits: { titleMaxLength: 120, bodyMaxLength: 4000, minExpiryDays: 7, maxExpiryDays: 365, maxActive: 50 },
		attachmentsEnabled: true,
		attachmentsSetupMessage: '',
		maxAttachments: 3,
		attachmentMaxBytes: 8 * 1024 * 1024,
		attachmentMaxTotalBytes: 11 * 1024 * 1024
	};

	const consolePage = startConsole(t, {
		module: 'announcements',
		answer: ({ path }) => (path === 'announcements' ? json(boardState) : null)
	});

	const announcer = consolePage.document.getElementById('clm-overseer-announcer');
	const initialAnnouncements = [];
	const initialObserver = new consolePage.window.MutationObserver(() => {
		const text = announcer.textContent.trim();
		if (text) initialAnnouncements.push(text);
	});
	initialObserver.observe(announcer, { childList: true, characterData: true, subtree: true });
	t.after(() => initialObserver.disconnect());

	await waitFor(() => consolePage.hasButton('Post notice'), 'notice board');
	await new Promise((resolve) => setTimeout(resolve, 25));
	assert.equal(
		initialAnnouncements.some((msg) => /notice/i.test(msg)),
		false,
		'initial render must not fire spurious category filter announcements'
	);

	// Empty category announces empty-state message and keeps focus on the pressed button.
	consolePage.button('General').click();
	await waitFor(
		() => announcer.textContent.trim() === 'No notices in this category are showing.',
		'empty category announcement'
	);
	assert.equal(consolePage.document.activeElement.textContent.trim(), 'General');
	assert.equal(consolePage.document.activeElement.getAttribute('aria-pressed'), 'true');

	// Non-empty category announces singular count and keeps focus on the pressed button.
	consolePage.button('Letters').click();
	await waitFor(
		() => announcer.textContent.trim() === 'Showing 1 notice.',
		'single notice count announcement'
	);
	assert.equal(consolePage.document.activeElement.textContent.trim(), 'Letters');
	assert.equal(consolePage.document.activeElement.getAttribute('aria-pressed'), 'true');

	// Returning to All announces plural count and keeps focus on All.
	consolePage.button('All').click();
	await waitFor(
		() => announcer.textContent.trim() === 'Showing 2 notices.',
		'plural notice count announcement'
	);
	assert.equal(consolePage.document.activeElement.textContent.trim(), 'All');
	assert.equal(consolePage.document.activeElement.getAttribute('aria-pressed'), 'true');
});
