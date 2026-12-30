// WordPress console Territories page (assets/admin-app.js): open-ended card
// request approvals only list assignable cards matching the request scope,
// disable approval when none are eligible, and provide inline Try again
// recovery for publisher and open card-request fetch failures.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const GROUPS = [
	{ id: 1, label: 'North Group', active: true },
	{ id: 2, label: 'South Group', active: true }
];

const OVERSEERS = [
	{ id: 10, displayName: 'Brother North', groupIds: [1] },
	{ id: 11, displayName: 'Brother South', groupIds: [2] }
];

const TERRITORIES = [
	{ id: 't-14', number: 14, locality: 'Oak Ridge', status: 'active', isException: false, allocationType: 'service_group', allocationGroupId: 1 },
	{ id: 't-05', number: 5, locality: 'Maple Heights', status: 'active', isException: false, allocationType: 'service_group', allocationGroupId: 1 },
	{ id: 't-19', number: 19, locality: 'Riverbend', status: 'active', isException: false, allocationType: 'service_group', allocationGroupId: 2 },
	{ id: 't-20', number: 20, locality: 'Already Out', status: 'active', isException: false, allocationType: 'service_group', allocationGroupId: 1 },
	{ id: 't-21', number: 21, locality: 'Inactive Card', status: 'inactive', isException: false, allocationType: 'service_group', allocationGroupId: 1 },
	{ id: 't-22', number: 22, locality: 'Exception Card', status: 'active', isException: true, allocationType: 'service_group', allocationGroupId: 1 },
	{ id: 't-23', number: 23, locality: 'Unallocated Card', status: 'active', isException: false, allocationType: 'unassigned', allocationGroupId: null }
];

const OVERVIEW = {
	today: '2026-12-20',
	serviceYear: '2027',
	stats: { active: 6, inProgress: 1, needsAttention: 0, dueSoon: 0, coveredThisServiceYear: 0, coveragePercent: 0 },
	territories: TERRITORIES.map((territory) => ({
		territory,
		status: territory.id === 't-20' ? 'in-progress' : 'never-worked',
		isCurrentlyAssigned: territory.id === 't-20',
		coverageEligible: territory.status === 'active' && !territory.isException
	}))
};

function startTerritories(t, { territories = TERRITORIES, overview = OVERVIEW, requests = [], answer = () => null } = {}) {
	return startConsole(t, {
		module: 'territories',
		caps: { clm_manage_territories: true },
		answer: (request) => {
			const custom = answer(request);
			if (custom) return custom;
			if (request.method === 'GET' && request.path === 'territories') return json({ territories });
			if (request.method === 'GET' && request.path === 'territories/overview') return json(overview);
			if (request.method === 'GET' && request.path === 'territory-assignments') return json({ assignments: [] });
			if (request.method === 'GET' && request.path === 'territory-boundaries') return json({ boundaries: [] });
			if (request.method === 'GET' && request.path === 'groups') return json({ groups: GROUPS });
			if (request.method === 'GET' && request.path === 'territories/overseers') return json({ overseers: OVERSEERS });
			if (request.method === 'GET' && request.path === 'territory-allocation-cycles') return json({ cycles: [], pagination: {} });
			if (request.method === 'GET' && request.path === 'territory-requests') return json({ requests });
			if (request.method === 'GET' && request.path === 'territory-publishers') {
				return json({ publishers: [{ id: 'p-1', name: 'A. Publisher' }, { id: 'p-2', name: 'B. Publisher' }] });
			}
			return null;
		}
	});
}

async function openRequestsSubTab(page) {
	await waitFor(() => [...page.mount.querySelectorAll('.clm-territory-subtab')].some((el) => el.textContent.includes('Card requests')), 'territories screen');
	const requestsTab = [...page.mount.querySelectorAll('.clm-territory-subtab')].find((el) => el.textContent.includes('Card requests'));
	requestsTab.click();
	await waitFor(() => page.mount.querySelector('#clm-territory-requests-heading'), 'Card requests sub-tab');
}

test('open-ended group request lists only active, non-exception, unassigned cards allocated to that group', async (t) => {
	const page = startTerritories(t, {
		requests: [
			{
				id: 'req-group-1',
				groupId: 1,
				territoryId: null,
				territoryNumber: null,
				territoryLocality: null,
				participantId: null,
				requesterName: null,
				note: 'Needed for Saturday group witnessing.',
				createdAt: '2026-12-19 09:00:00'
			}
		]
	});
	await openRequestsSubTab(page);
	page.button('Approve').click();
	await waitFor(() => page.document.querySelector('.clm-dialog'), 'Approve card request dialog');

	const dialog = page.document.querySelector('.clm-dialog');
	const cardSelect = dialog.querySelector('select[name="territoryId"]');
	assert.ok(cardSelect, 'Card to issue select is rendered');
	const optionLabels = [...cardSelect.options].map((option) => [option.value, option.textContent]);
	assert.deepEqual(optionLabels, [
		['', 'Choose a card'],
		['t-14', '#14 · Oak Ridge — North Group'],
		['t-05', '#5 · Maple Heights — North Group']
	]);
	assert.match(dialog.textContent, /Showing 2 available cards allocated to North Group\./);
	assert.equal(page.button('Approve request', dialog).disabled, false);
});

test('open-ended publisher request lists all assignable cards across manageable groups with group names', async (t) => {
	const page = startTerritories(t, {
		requests: [
			{
				id: 'req-pub-1',
				groupId: 1,
				territoryId: null,
				territoryNumber: null,
				territoryLocality: null,
				participantId: 'p-1',
				requesterName: 'M. Alvarez',
				note: 'Any available card please.',
				createdAt: '2026-12-19 10:00:00'
			}
		]
	});
	await openRequestsSubTab(page);
	page.button('Approve').click();
	await waitFor(() => page.document.querySelector('.clm-dialog'), 'Approve card request dialog');

	const dialog = page.document.querySelector('.clm-dialog');
	const cardSelect = dialog.querySelector('select[name="territoryId"]');
	const optionLabels = [...cardSelect.options].map((option) => [option.value, option.textContent]);
	assert.deepEqual(optionLabels, [
		['', 'Choose a card'],
		['t-14', '#14 · Oak Ridge — North Group'],
		['t-05', '#5 · Maple Heights — North Group'],
		['t-19', '#19 · Riverbend — South Group']
	]);
	assert.match(dialog.textContent, /Showing 3 available cards across manageable groups\./);
	assert.equal(page.button('Approve request', dialog).disabled, false);
});

test('zero eligible cards for an open-ended group request shows explanation and disables Approve request', async (t) => {
	const onlySouth = [
		{ id: 't-19', number: 19, locality: 'Riverbend', status: 'active', isException: false, allocationType: 'service_group', allocationGroupId: 2 }
	];
	const page = startTerritories(t, {
		territories: onlySouth,
		overview: {
			...OVERVIEW,
			territories: onlySouth.map((territory) => ({
				territory,
				status: 'never-worked',
				isCurrentlyAssigned: false,
				coverageEligible: true
			}))
		},
		requests: [
			{
				id: 'req-empty-1',
				groupId: 1,
				territoryId: null,
				territoryNumber: null,
				territoryLocality: null,
				participantId: null,
				requesterName: null,
				note: '',
				createdAt: '2026-12-19 11:00:00'
			}
		]
	});
	await openRequestsSubTab(page);
	page.button('Approve').click();
	await waitFor(() => page.document.querySelector('.clm-dialog'), 'Approve card request dialog');

	const dialog = page.document.querySelector('.clm-dialog');
	assert.equal(dialog.querySelector('select[name="territoryId"]'), null, 'no select rendered when zero eligible cards exist');
	const emptyNotice = dialog.querySelector('.clm-inline-empty-notice');
	assert.ok(emptyNotice, 'inline empty-state explanation is rendered');
	assert.match(emptyNotice.textContent, /No active, unassigned cards are currently allocated to North Group/);
	const approveButton = page.button('Approve request', dialog);
	assert.equal(approveButton.disabled, true, 'Approve request button is disabled');
});

test('failed territory-publishers fetch in Approve card request shows inline retry and reloads in place', async (t) => {
	let publisherAttempts = 0;
	const page = startTerritories(t, {
		requests: [
			{
				id: 'req-retry-pub',
				groupId: 1,
				territoryId: null,
				territoryNumber: null,
				territoryLocality: null,
				participantId: null,
				requesterName: null,
				note: 'Saturday witnessing',
				createdAt: '2026-12-19 09:00:00'
			}
		],
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'territory-publishers') {
				publisherAttempts += 1;
				if (publisherAttempts === 1) return restError('clm_network_error', 'Temporary failure', 503);
				return json({ publishers: [{ id: 'p-7', name: 'C. Recovered' }] });
			}
			return null;
		}
	});
	await openRequestsSubTab(page);
	page.button('Approve').click();
	await waitFor(() => page.document.querySelector('.clm-dialog'), 'Approve card request dialog');

	const dialog = page.document.querySelector('.clm-dialog');
	const cardSelect = dialog.querySelector('select[name="territoryId"]');
	cardSelect.value = 't-14';
	const assigneeSelect = dialog.querySelector('select[name="assigneeType"]');
	assigneeSelect.value = 'publisher';
	assigneeSelect.dispatchEvent(new page.window.Event('change', { bubbles: true }));

	await waitFor(() => dialog.querySelector('.clm-inline-retry'), 'inline publisher retry notice');
	const alertBox = dialog.querySelector('.clm-inline-retry');
	assert.equal(alertBox.getAttribute('role'), 'alert');
	assert.equal(alertBox.getAttribute('aria-live'), 'assertive');
	assert.match(alertBox.textContent, /Could not load publishers\./);

	const retryButton = page.button('Try again', alertBox);
	retryButton.click();

	await waitFor(() => !dialog.querySelector('.clm-inline-retry') && [...dialog.querySelector('select[name="participantId"]').options].some((o) => o.value === 'p-7'), 'publishers recovered');
	assert.equal(dialog.isConnected, true, 'dialog stays open after retry');
	assert.equal(cardSelect.value, 't-14', 'selected card is preserved');
	assert.equal(assigneeSelect.value, 'publisher', 'assignee type is preserved');
	assert.equal(publisherAttempts, 2);
});

test('failed territory-publishers fetch in Issue territory shows inline retry and reloads in place', async (t) => {
	let publisherAttempts = 0;
	const page = startTerritories(t, {
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'territory-publishers') {
				publisherAttempts += 1;
				if (publisherAttempts === 1) return restError('clm_network_error', 'Temporary failure', 503);
				return json({ publishers: [{ id: 'p-8', name: 'D. Recovered' }] });
			}
			return null;
		}
	});
	await waitFor(() => page.mount.querySelector('.clm-territory-action-toggle'), 'Assign or issue menu');
	page.mount.querySelector('.clm-territory-action-toggle').click();
	const issueItem = [...page.mount.querySelectorAll('.clm-territory-action-item')].find((el) => el.textContent.includes('Record Field Service handover'));
	issueItem.click();
	await waitFor(() => page.document.querySelector('.clm-dialog'), 'Issue territory dialog');

	const dialog = page.document.querySelector('.clm-dialog');
	const territorySelect = dialog.querySelector('select[name="territoryId"]');
	territorySelect.value = 't-05';
	const assigneeSelect = dialog.querySelector('select[name="assigneeType"]');
	assigneeSelect.value = 'publisher';
	assigneeSelect.dispatchEvent(new page.window.Event('change', { bubbles: true }));

	await waitFor(() => dialog.querySelector('.clm-inline-retry'), 'inline publisher retry notice in Issue territory');
	const retryButton = page.button('Try again', dialog.querySelector('.clm-inline-retry'));
	retryButton.click();

	await waitFor(() => !dialog.querySelector('.clm-inline-retry') && [...dialog.querySelector('select[name="participantId"]').options].some((o) => o.value === 'p-8'), 'publishers recovered in Issue territory');
	assert.equal(dialog.isConnected, true, 'dialog stays open');
	assert.equal(territorySelect.value, 't-05', 'selected territory is preserved');
	assert.equal(assigneeSelect.value, 'publisher', 'assignee type is preserved');
	assert.equal(publisherAttempts, 2);
});

test('failed territory-requests fetch in Card requests sub-tab shows inline retry and reloads table in place', async (t) => {
	let requestAttempts = 0;
	const page = startTerritories(t, {
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'territory-requests') {
				requestAttempts += 1;
				if (requestAttempts === 1) return restError('clm_network_error', 'Database busy', 503);
				return json({
					requests: [
						{
							id: 'req-reloaded-1',
							groupId: 1,
							territoryId: null,
							territoryNumber: null,
							territoryLocality: null,
							participantId: null,
							requesterName: null,
							note: 'Recovered request',
							createdAt: '2026-12-20 08:00:00'
						}
					]
				});
			}
			return null;
		}
	});
	await openRequestsSubTab(page);

	const alertBox = page.mount.querySelector('.clm-inline-retry');
	assert.ok(alertBox, 'inline retry alert rendered in Card requests sub-tab');
	assert.equal(alertBox.getAttribute('role'), 'alert');
	assert.equal(alertBox.getAttribute('aria-live'), 'assertive');
	assert.match(alertBox.textContent, /Card requests could not be loaded: Database busy/);

	const initialTerritoryFetches = page.requests.filter((r) => r.path === 'territories').length;
	page.button('Try again', alertBox).click();

	await waitFor(() => !page.mount.querySelector('.clm-inline-retry') && page.mount.textContent.includes('Recovered request'), 'Card requests table reloaded');
	assert.equal(requestAttempts, 2, 'only re-fetched territory-requests');
	assert.equal(page.requests.filter((r) => r.path === 'territories').length, initialTerritoryFetches, 'did not reload the whole Territories screen');
	const requestsTab = [...page.mount.querySelectorAll('.clm-territory-subtab')].find((el) => el.textContent.includes('Card requests'));
	assert.equal(requestsTab.getAttribute('aria-pressed'), 'true', 'Card requests sub-tab remains active');
	assert.equal(requestsTab.querySelector('.clm-territory-subtab-count')?.textContent, '1', 'sub-tab badge updates to 1');
});
