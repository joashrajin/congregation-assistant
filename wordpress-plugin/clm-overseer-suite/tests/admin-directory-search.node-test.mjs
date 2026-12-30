import assert from 'node:assert/strict';
import test from 'node:test';
import { deferred, json, startConsole, waitFor } from './admin-console-harness.mjs';

function flushAnnouncer() {
	return new Promise((resolve) => setTimeout(resolve, 15));
}

function typeIn(app, input, value) {
	input.focus();
	input.value = value;
	input.dispatchEvent(new app.window.Event('input', { bubbles: true }));
}

function chooseSelect(app, control, value) {
	control.value = value;
	control.dispatchEvent(new app.window.Event('change', { bubbles: true }));
}

const sampleGroups = [
	{ id: 1, label: 'Group 1 - Central', active: true },
	{ id: 2, label: 'Group 2 - North', active: true }
];

const sampleParticipants = [
	{
		id: 101,
		firstName: 'Elena',
		lastName: 'García',
		gender: 'F',
		groupId: 2,
		groupLabel: 'Group 2 - North',
		active: true,
		isBaptized: true,
		pioneerStatus: 'regular',
		rating: 3,
		recommendationPercentage: 100
	},
	{
		id: 102,
		firstName: 'Mateo',
		lastName: 'Garcia',
		gender: 'M',
		groupId: 2,
		groupLabel: 'Group 2 - North',
		active: false,
		isBaptized: true,
		pioneerStatus: 'none',
		rating: 2,
		recommendationPercentage: 100
	},
	{
		id: 103,
		firstName: 'Sofía',
		lastName: 'Álvarez',
		gender: 'F',
		groupId: 1,
		groupLabel: 'Group 1 - Central',
		active: true,
		isBaptized: true,
		pioneerStatus: 'none',
		rating: 2,
		recommendationPercentage: 100
	}
];

test('Participants management view: diacritic-insensitive search, combined filters, focus preservation, bulk safety, and Clear filters recovery', async (t) => {
	const bulkHold = deferred();
	const app = startConsole(t, {
		module: 'participants',
		siteDate: '2026-12-21',
		caps: { clm_manage_group_members: true },
		answer(request) {
			if (request.path === 'participants') return json({ participants: sampleParticipants, total: sampleParticipants.length });
			if (request.path === 'me') return json({ groups: sampleGroups });
			if (request.path === 'participants/bulk' && request.method === 'POST') {
				return bulkHold.promise.then(() => json({ updated: 1 }));
			}
			return null;
		}
	});

	await waitFor(() => app.mount.querySelectorAll('.clm-participant-table tbody tr').length === 3, 'participants table');

	const searchInput = app.mount.querySelector('input[name="participantSearch"]');
	const groupSelect = app.mount.querySelector('select[name="participantGroupFilter"]');
	const statusSelect = app.mount.querySelector('select[name="participantStatusFilter"]');
	const summary = app.mount.querySelector('.clm-directory-filter-summary');
	const announcer = app.document.getElementById('clm-overseer-announcer');

	assert.ok(searchInput, 'search input is rendered');
	assert.equal(summary.textContent, 'Showing 3 participants');
	assert.equal(app.mount.querySelector('.clm-directory-clear-filters').hidden, true);

	// Select one participant, then filter: bulk selection must clear safely.
	const firstCheckbox = app.mount.querySelector('.clm-participant-table tbody input[type="checkbox"]');
	firstCheckbox.click();
	assert.match(app.mount.querySelector('.clm-bulk-status').textContent, /1 participant selected/);

	// Type trimmed, diacritic-less query and verify focus stays inside searchInput.
	typeIn(app, searchInput, '  garcia  ');
	assert.equal(app.document.activeElement, searchInput, 'focus remains in search input on keystroke');
	assert.equal(app.mount.querySelectorAll('.clm-participant-table tbody tr').length, 2);
	assert.equal(summary.textContent, 'Showing 2 of 3 participants');
	assert.equal(app.mount.querySelector('.clm-directory-clear-filters').hidden, false);
	assert.match(app.mount.querySelector('.clm-bulk-status').textContent, /No participants selected/);
	await flushAnnouncer();
	assert.equal(announcer.textContent, '2 participants shown.');

	// Combine with status filter -> 1 active Garcia (Elena García).
	chooseSelect(app, statusSelect, 'active');
	assert.equal(app.mount.querySelectorAll('.clm-participant-table tbody tr').length, 1);
	assert.match(app.mount.querySelector('.clm-participant-table tbody').textContent, /Elena García/);

	// Combine with mismatched group filter -> 0 rows and filter-accurate empty state (not hardcoded group-only string).
	chooseSelect(app, groupSelect, '1');
	const emptyCard = app.mount.querySelector('.clm-card.clm-empty');
	assert.ok(emptyCard, 'empty state card is shown');
	assert.doesNotMatch(emptyCard.textContent, /No participants match this group filter\./);
	assert.match(emptyCard.textContent, /No participants match the current search and filters\./);
	await flushAnnouncer();
	assert.equal(announcer.textContent, 'No participants match this filter.');

	// Click Clear filters inside the empty card -> restores all 3 rows and announces count.
	app.button('Clear filters', emptyCard).click();
	assert.equal(searchInput.value, '');
	assert.equal(groupSelect.value, '');
	assert.equal(statusSelect.value, '');
	assert.equal(app.mount.querySelectorAll('.clm-participant-table tbody tr').length, 3);
	assert.equal(summary.textContent, 'Showing 3 participants');
	assert.equal(app.document.activeElement, searchInput);
	await flushAnnouncer();
	assert.equal(announcer.textContent, '3 participants shown.');

	// Verify bulkBusy disables search and filter controls while bulk update is in flight.
	app.mount.querySelector('.clm-participant-table tbody input[type="checkbox"]').click();
	chooseSelect(app, app.mount.querySelector('select[name="participantBulkAction"]'), 'deactivate');
	app.button('Apply', app.mount).click();
	await waitFor(() => searchInput.disabled === true, 'search input disabled during bulk update');
	assert.equal(groupSelect.disabled, true);
	assert.equal(statusSelect.disabled, true);
	bulkHold.resolve();
	await waitFor(() => app.mount.querySelector('input[name="participantSearch"]')?.disabled === false, 'controls re-enabled after bulk update');
});

test('Participants availability view and read-only view support live search, filtering, and Clear filters recovery', async (t) => {
	// 1) Availability view
	const availabilityApp = startConsole(t, {
		module: 'participants',
		siteDate: '2026-12-21',
		caps: { clm_manage_group_members: true },
		answer(request) {
			if (request.path === 'participants') return json({ participants: sampleParticipants, total: sampleParticipants.length });
			if (request.path === 'participants/availability') {
				return json({
					participants: sampleParticipants.map((row) => ({ ...row, awayPeriods: [], availabilityReadable: true })),
					total: sampleParticipants.length
				});
			}
			if (request.path === 'ui-preferences') return json({ siteDate: '2026-12-21' });
			if (request.path === 'me') return json({ groups: sampleGroups });
			return null;
		}
	});

	await waitFor(() => availabilityApp.mount.querySelectorAll('.clm-participant-table tbody tr').length === 3, 'initial participants');
	availabilityApp.button('Dates & availability', availabilityApp.mount).click();
	await waitFor(() => availabilityApp.mount.querySelectorAll('.clm-participant-availability-table tbody tr').length === 3, 'availability table');

	const availSearch = availabilityApp.mount.querySelector('input[name="participantSearch"]');
	typeIn(availabilityApp, availSearch, 'alvarez');
	assert.equal(availabilityApp.document.activeElement, availSearch);
	assert.equal(availabilityApp.mount.querySelectorAll('.clm-participant-availability-table tbody tr').length, 1);
	assert.match(availabilityApp.mount.querySelector('.clm-participant-availability-table tbody').textContent, /Sofía Álvarez/);

	typeIn(availabilityApp, availSearch, 'nobody-here');
	const availEmpty = availabilityApp.mount.querySelector('.clm-card.clm-empty');
	assert.ok(availEmpty);
	availabilityApp.button('Clear filters', availEmpty).click();
	assert.equal(availabilityApp.mount.querySelectorAll('.clm-participant-availability-table tbody tr').length, 3);

	// 2) Read-only view (!canManage)
	const readOnlyApp = startConsole(t, {
		module: 'participants',
		siteDate: '2026-12-21',
		caps: {},
		answer(request) {
			if (request.path === 'participants') return json({ participants: sampleParticipants, total: sampleParticipants.length });
			if (request.path === 'me') return json({ groups: sampleGroups });
			return null;
		}
	});

	await waitFor(() => readOnlyApp.mount.querySelectorAll('.clm-table tbody tr').length === 3, 'read-only participants table');
	const roSearch = readOnlyApp.mount.querySelector('input[name="participantSearch"]');
	typeIn(readOnlyApp, roSearch, 'elena');
	assert.equal(readOnlyApp.document.activeElement, roSearch);
	assert.equal(readOnlyApp.mount.querySelectorAll('.clm-table tbody tr').length, 1);
	assert.match(readOnlyApp.mount.querySelector('.clm-table tbody').textContent, /Elena García/);
	readOnlyApp.button('Clear filters', readOnlyApp.mount).click();
	assert.equal(readOnlyApp.mount.querySelectorAll('.clm-table tbody tr').length, 3);
});

test('Congregation Records (S-21) filters publishers client-side without extra REST calls and resets cleanly', async (t) => {
	const recordsByGroup = {
		all: [
			{ id: 101, firstName: 'Elena', lastName: 'García', groupId: 2, active: true, isBaptized: true, pioneerStatus: 'regular', reportedMonths: 12, totalHours: 600 },
			{ id: 103, firstName: 'Sofía', lastName: 'Álvarez', groupId: 1, active: true, isBaptized: true, pioneerStatus: 'none', reportedMonths: 10, totalHours: 0 }
		],
		'1': [
			{ id: 103, firstName: 'Sofía', lastName: 'Álvarez', groupId: 1, active: true, isBaptized: true, pioneerStatus: 'none', reportedMonths: 10, totalHours: 0 }
		]
	};
	const app = startConsole(t, {
		module: 'records',
		config: { canManageCongregationRecords: true },
		answer(request) {
			if (request.path === 'ui-preferences') return json({ siteDate: '2026-12-21' });
			if (request.path === 'groups') return json({ groups: sampleGroups });
			if (request.path === 'publisher-records') {
				const list = request.query.groupId ? (recordsByGroup[request.query.groupId] || []) : recordsByGroup.all;
				return json({ records: list });
			}
			return null;
		}
	});

	await waitFor(() => app.mount.querySelectorAll('.clm-records-list tbody tr').length === 2, 'records table');
	const initialFetchCount = app.requests.length;

	const searchInput = app.mount.querySelector('input[name="recordsSearch"]');
	const announcer = app.document.getElementById('clm-overseer-announcer');

	typeIn(app, searchInput, 'garcia');
	assert.equal(app.document.activeElement, searchInput, 'focus remains in records search input');
	assert.equal(app.requests.length, initialFetchCount, 'typing does not trigger new REST calls');
	assert.equal(app.mount.querySelectorAll('.clm-records-list tbody tr').length, 1);
	assert.match(app.mount.querySelector('.clm-records-list tbody').textContent, /Elena García/);
	await flushAnnouncer();
	assert.equal(announcer.textContent, '1 publisher shown.');

	// Empty search result + Clear filters recovery without extra REST calls.
	typeIn(app, searchInput, 'nonexistent');
	const emptyCard = app.mount.querySelector('.clm-card.clm-empty');
	assert.ok(emptyCard);
	assert.match(emptyCard.textContent, /No publishers match the current search and filters\./);
	app.button('Clear filters', emptyCard).click();
	assert.equal(app.requests.length, initialFetchCount, 'clearing search-only filter triggers no REST calls');
	assert.equal(app.mount.querySelectorAll('.clm-records-list tbody tr').length, 2);
	await flushAnnouncer();
	assert.equal(announcer.textContent, '2 publishers shown.');

	// Narrowing Group and then clicking Clear filters restores all groups.
	chooseSelect(app, app.mount.querySelector('select[name="recordsGroupFilter"]'), '1');
	await waitFor(() => app.mount.querySelectorAll('.clm-records-list tbody tr').length === 1, 'filtered group records');
	app.button('Clear filters', app.mount).click();
	await waitFor(() => app.mount.querySelectorAll('.clm-records-list tbody tr').length === 2, 'restored all group records');
});

test('Emergency Families filters by visible family/group summary, group, and record status without touching unrevealed records', async (t) => {
	const families = [
		{ id: 1, name: 'García Family', groupId: 2, memberCount: 4, hasRecord: true, hasActiveInvite: false, hiddenMedicalNote: 'SECRET-ALLERGY-TOKEN' },
		{ id: 2, name: 'Álvarez Family', groupId: 1, memberCount: 2, hasRecord: false, hasActiveInvite: true, hiddenMedicalNote: 'ANOTHER-SECRET' },
		{ id: 3, name: 'Nkosi Family', groupId: 1, memberCount: 3, hasRecord: false, hasActiveInvite: false }
	];
	const app = startConsole(t, {
		module: 'emergency',
		caps: { clm_manage_emergency: true },
		answer(request) {
			if (request.path === 'emergency/families') return json({ families });
			if (request.path === 'groups') return json({ groups: sampleGroups });
			if (request.path === 'emergency/participants') return json({ participants: sampleParticipants });
			if (request.path === 'emergency/deletion-requests') return json({ requests: [] });
			return null;
		}
	});

	await waitFor(() => app.mount.querySelectorAll('.clm-emergency-family-list tbody tr').length === 3, 'emergency families table');
	const initialFetchCount = app.requests.length;

	const searchInput = app.mount.querySelector('input[name="emergencyFamilySearch"]');
	const groupSelect = app.mount.querySelector('select[name="emergencyGroupFilter"]');
	const recordStatusSelect = app.mount.querySelector('select[name="emergencyRecordStatusFilter"]');
	const announcer = app.document.getElementById('clm-overseer-announcer');

	// Searching for unrevealed/secret payload text must match zero rows and trigger no reveal requests.
	typeIn(app, searchInput, 'SECRET-ALLERGY-TOKEN');
	assert.equal(app.mount.querySelectorAll('.clm-emergency-family-list tbody tr').length, 0);
	assert.equal(app.requests.length, initialFetchCount, 'no reveal requests triggered by search');
	const emptyCard = app.mount.querySelector('.clm-emergency-family-list .clm-card.clm-empty');
	assert.ok(emptyCard);
	app.button('Clear filters', emptyCard).click();
	assert.equal(app.mount.querySelectorAll('.clm-emergency-family-list tbody tr').length, 3);

	// Filter by record status: On file, No record, Invite active.
	chooseSelect(app, recordStatusSelect, 'on-file');
	assert.equal(app.mount.querySelectorAll('.clm-emergency-family-list tbody tr').length, 1);
	assert.match(app.mount.querySelector('.clm-emergency-family-list tbody').textContent, /García Family/);

	chooseSelect(app, recordStatusSelect, 'invite-active');
	assert.equal(app.mount.querySelectorAll('.clm-emergency-family-list tbody tr').length, 1);
	assert.match(app.mount.querySelector('.clm-emergency-family-list tbody').textContent, /Álvarez Family/);

	chooseSelect(app, recordStatusSelect, 'no-record');
	assert.equal(app.mount.querySelectorAll('.clm-emergency-family-list tbody tr').length, 2);

	// Combine with Group filter and family search.
	chooseSelect(app, groupSelect, '1');
	typeIn(app, searchInput, 'nkosi');
	assert.equal(app.document.activeElement, searchInput);
	assert.equal(app.mount.querySelectorAll('.clm-emergency-family-list tbody tr').length, 1);
	assert.match(app.mount.querySelector('.clm-emergency-family-list tbody').textContent, /Nkosi Family/);
	await flushAnnouncer();
	assert.equal(announcer.textContent, '1 family shown.');

	app.button('Clear filters', app.mount).click();
	assert.equal(app.mount.querySelectorAll('.clm-emergency-family-list tbody tr').length, 3);
	await flushAnnouncer();
	assert.equal(announcer.textContent, '3 families shown.');
});

test('Mobile App devices filters within active tab, preserves tab counts, disables inputs while busy, and recovers from empty search', async (t) => {
	const revokeHold = deferred();
	const devices = [
		{ id: 'd1', connectionStatus: 'connected', deviceName: 'Elena Pixel 9', mode: 'participant', participantName: 'Elena García', platform: 'android' },
		{ id: 'd2', connectionStatus: 'connected', deviceName: 'Hall iPad', mode: 'admin', ownerName: 'David Overseer', platform: 'web' },
		{ id: 'd3', connectionStatus: 'revoked', deviceName: 'Old Galaxy', mode: 'participant', participantName: 'Mateo Garcia', platform: 'android', revokedAt: '2026-10-01 00:00:00' }
	];
	const app = startConsole(t, {
		module: 'mobile',
		caps: { clm_manage_mobile_devices: true, clm_manage_access: true },
		answer(request) {
			if (request.path === 'mobile/devices' && request.method === 'GET') return json(devices);
			if (request.path === 'mobile/devices/d1' && request.method === 'DELETE') {
				return revokeHold.promise.then(() => json({ revoked: true }));
			}
			return null;
		}
	});

	await waitFor(() => app.mount.querySelectorAll('#clm-mobile-device-list tbody tr').length === 2, 'mobile devices table');

	const browser = app.mount.querySelector('.clm-mobile-device-browser');
	const tabs = browser.querySelector('.clm-mobile-device-tabs');
	const [connectedTab, disconnectedTab] = tabs.querySelectorAll('button');
	const liveStatus = browser.querySelector('[role="status"]');
	const searchInput = browser.querySelector('input[name="mobileDeviceSearch"]');

	assert.equal(connectedTab.textContent, 'Connected (2)');
	assert.equal(disconnectedTab.textContent, 'Disconnected (1)');

	// Search by publisher name in Connected tab.
	typeIn(app, searchInput, 'garcia');
	assert.equal(app.document.activeElement, searchInput);
	assert.equal(browser.querySelectorAll('#clm-mobile-device-list tbody tr').length, 1);
	assert.match(browser.querySelector('#clm-mobile-device-list tbody').textContent, /Elena Pixel 9/);
	assert.equal(connectedTab.textContent, 'Connected (2)', 'tab count preserves total connected count');
	assert.equal(disconnectedTab.textContent, 'Disconnected (1)', 'tab count preserves total disconnected count');
	assert.equal(liveStatus.textContent, 'Showing 1 of 2 connected devices.');

	// Switch to Disconnected tab: search persists and filters disconnected list.
	disconnectedTab.click();
	assert.equal(browser.querySelectorAll('#clm-mobile-device-list tbody tr').length, 1);
	assert.match(browser.querySelector('#clm-mobile-device-list tbody').textContent, /Old Galaxy/);

	// Search with no match -> Clear filters button restores rows.
	typeIn(app, searchInput, 'no-matching-phone');
	const emptyCard = browser.querySelector('#clm-mobile-device-list .clm-card.clm-empty');
	assert.ok(emptyCard);
	assert.equal(liveStatus.textContent, 'No disconnected devices match this search.');
	app.button('Clear filters', emptyCard).click();
	assert.equal(searchInput.value, '');
	assert.equal(browser.querySelectorAll('#clm-mobile-device-list tbody tr').length, 1);
	assert.equal(liveStatus.textContent, 'Showing 1 disconnected device.');

	// Switch back to Connected and verify disconnect busy state disables search input.
	connectedTab.click();
	const disconnectBtn = browser.querySelector('#clm-mobile-device-list tbody tr button');
	disconnectBtn.click();
	await waitFor(() => searchInput.disabled === true, 'mobile search input disabled while disconnecting');
	assert.equal(connectedTab.disabled, true);
	assert.equal(disconnectedTab.disabled, true);
	revokeHold.resolve();
	await waitFor(() => app.mount.querySelector('input[name="mobileDeviceSearch"]')?.disabled === false, 'mobile search input re-enabled after disconnect');
});
