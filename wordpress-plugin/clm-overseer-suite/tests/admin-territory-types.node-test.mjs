// WordPress console Territories page (assets/admin-app.js): the type of a card in
// the list, in Add and Edit territory and where a card is chosen.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';

const card = (number, territoryType, extra = {}) => ({
	id: `t-${number}`, number, locality: `Area ${number}`, territoryType, status: 'active', isException: false,
	allocationType: 'service_group', allocationGroupId: 1, allocationPurpose: 'field_service', ...extra
});
const MIXED = [card(1, 'house_to_house'), card(2, 'business'), card(3, 'house_to_house'), card(4, 'letter_writing', { locality: '' })];

function startTerritories(t, territories, { requests = [], assignments = [], cycles = [] } = {}) {
	const current = { territories };
	const writes = [];
	const page = startConsole(t, {
		module: 'territories',
		caps: { clm_manage_territories: true },
		answer: (request) => {
			if (request.method === 'PATCH' || request.method === 'POST') {
				writes.push({ path: request.path, body: request.body });
				return json({ ...current.territories[0] });
			}
			const detail = /^territories\/(t-\d+)$/.exec(request.path);
			if (detail) return json({ ...current.territories.find((territory) => territory.id === detail[1]), coordinates: [], highlightedRoads: [], notes: '', exceptionReason: '' });
			return {
				territories: () => json({ territories: current.territories }),
				'territories/overview': () => json({
					today: '2026-12-20',
					serviceYear: '2027',
					stats: { active: 4, inProgress: 0, needsAttention: 0, dueSoon: 0, coveredThisServiceYear: 0, coveragePercent: 0 },
					territories: current.territories.map((territory) => ({ territory, status: 'never-worked', isCurrentlyAssigned: false, coverageEligible: true }))
				}),
				'territory-assignments': () => json({ assignments }),
				'territory-boundaries': () => json({ boundaries: [] }),
				groups: () => json({ groups: [{ id: 1, label: 'North Group', active: true }] }),
				'territories/overseers': () => json({ overseers: [] }),
				'territory-allocation-cycles': () => json({ cycles, pagination: {} }),
				'territory-requests': () => json({ requests }),
				'territory-publishers': () => json({ publishers: [] })
			}[request.path]?.() ?? null;
		}
	});
	return Object.assign(page, { current, writes });
}

const listSection = (page) => page.mount.querySelector('[aria-labelledby="clm-territory-list-heading"]');
const rows = (page) => [...listSection(page).querySelectorAll('tbody tr')];
const numbers = (page) => rows(page).map((row) => row.cells[0].textContent);
const filters = (page) => [...listSection(page).querySelectorAll('.clm-territory-type-filter button')];
const named = (root, text) => [...root.querySelectorAll('button')].find((button) => button.textContent === text);
const showsList = (page) => waitFor(() => listSection(page) && rows(page).length > 0, 'the territory list');

test('the list marks the cards that are not house-to-house, and shows one type at a time', async (t) => {
	const page = startTerritories(t, MIXED);
	await showsList(page);
	assert.deepEqual(rows(page).map((row) => row.cells[1].textContent), ['Area 1', 'Area 2Business', 'Area 3', 'Letter writing']);
	assert.deepEqual(filters(page).map((button) => [...button.children].map((part) => part.textContent).join(' ')), ['All 4', 'House-to-house 2', 'Business 1', 'Letter writing 1']);

	filters(page)[1].click();
	assert.deepEqual(numbers(page), ['1', '3']);
	assert.deepEqual(filters(page).map((button) => button.getAttribute('aria-pressed')), ['false', 'true', 'false', 'false']);
	assert.equal(listSection(page).querySelector('[role="status"]').textContent, '2 territories shown.');
	filters(page)[2].click();
	assert.deepEqual(numbers(page), ['2']);
	filters(page)[0].click();
	assert.deepEqual(numbers(page), ['1', '2', '3', '4']);
});

test('with one type in use there is no filter and no badge', async (t) => {
	const page = startTerritories(t, [card(1, 'house_to_house'), card(2, 'house_to_house')]);
	await showsList(page);
	assert.deepEqual(filters(page), []);
	assert.deepEqual(rows(page).map((row) => row.cells[1].textContent), ['Area 1', 'Area 2']);
});

test('Edit territory sends the type only when it is changed', async (t) => {
	const page = startTerritories(t, MIXED);
	await showsList(page);
	const edit = async (index) => {
		named(rows(page)[index], 'Edit territory').click();
		await waitFor(() => page.document.querySelector('select[name="territoryType"]'), 'Edit territory');
		return page.document.querySelector('select[name="territoryType"]');
	};
	let type = await edit(1);
	assert.equal(type.closest('label').textContent.startsWith('Territory type'), true);
	assert.deepEqual([...type.options].map((option) => option.textContent), ['House-to-house', 'Business', 'Letter writing']);
	assert.equal(type.value, 'business');
	const save = () => type.form.requestSubmit ? type.form.requestSubmit() : named(type.form, 'Update territory').click();
	save();
	await waitFor(() => page.writes.length === 1, 'the first save');
	assert.equal(page.writes[0].path, 'territories/t-2');
	assert.equal(Object.hasOwn(page.writes[0].body, 'territoryType'), false);

	await waitFor(() => !page.document.querySelector('select[name="territoryType"]') && rows(page).length === 4, 'the list again');
	type = await edit(1);
	type.value = 'letter_writing';
	save();
	await waitFor(() => page.writes.length === 2, 'the second save');
	assert.equal(page.writes[1].body.territoryType, 'letter_writing');
});

test('a card chosen for a request says when it is not house-to-house', async (t) => {
	const page = startTerritories(t, MIXED, {
		requests: [{ id: 'req-1', groupId: 1, territoryId: null, territoryNumber: null, territoryLocality: null, participantId: null, requesterName: null, note: '', status: 'open', createdAt: '2026-12-01 10:00:00' }]
	});
	await showsList(page);
	[...page.mount.querySelectorAll('.clm-territory-subtab')].find((tab) => tab.textContent.includes('Card requests')).click();
	await waitFor(() => named(page.mount, 'Approve'), 'the request');
	named(page.mount, 'Approve').click();
	await waitFor(() => page.document.querySelector('select[name="territoryId"]'), 'Approve card request');
	assert.deepEqual([...page.document.querySelector('select[name="territoryId"]').options].slice(1).map((option) => option.textContent), [
		'#1 · Area 1 — North Group', '#2 · Area 2 · Business — North Group', '#3 · Area 3 — North Group', '#4 · Letter writing — North Group'
	]);
});

test('pending requests and territory history show non-default type badges and keep house-to-house clean', async (t) => {
	const page = startTerritories(t, MIXED, {
		requests: [
			{ id: 'req-biz', groupId: 1, territoryId: 't-2', territoryNumber: 2, territoryLocality: 'Main Street Shops', territoryType: 'business', participantId: null, requesterName: null, note: '', status: 'open', createdAt: '2026-12-01 10:00:00' },
			{ id: 'req-h2h', groupId: 1, territoryId: 't-1', territoryNumber: 1, territoryLocality: 'Oakwood', territoryType: 'house_to_house', participantId: null, requesterName: null, note: '', status: 'open', createdAt: '2026-12-02 10:00:00' },
			{ id: 'req-any', groupId: 1, territoryId: null, territoryNumber: null, territoryLocality: null, territoryType: null, participantId: null, requesterName: null, note: '', status: 'open', createdAt: '2026-12-03 10:00:00' },
		],
		cycles: [
			{ id: 'c-biz', territoryId: 't-2', number: 2, locality: 'Main Street Shops', territoryType: 'business', allocationType: 'service_group', allocationGroupId: 1, allocationPurpose: 'field_service', assignedDate: '2026-11-01', status: 'in_progress', current: true, roadCount: 10, workedRoadCount: 4, partialRoadCount: 0, rowVersion: 1 },
			{ id: 'c-h2h', territoryId: 't-1', number: 1, locality: 'Oakwood', territoryType: 'house_to_house', allocationType: 'service_group', allocationGroupId: 1, allocationPurpose: 'field_service', assignedDate: '2026-10-01', status: 'completed', current: false, roadCount: 10, workedRoadCount: 10, partialRoadCount: 0, rowVersion: 1 },
		],
		assignments: [
			{ id: 'a-lw', territoryId: 't-4', territoryNumber: 4, territoryLocality: 'Pinecrest Apartments', territoryType: 'letter_writing', groupId: 1, allocationPurpose: 'field_service', assigneeType: 'group', overseerUserId: null, overseerName: 'North Group', serviceYear: '2027', dateAssigned: '2026-11-05', dateCompleted: null },
			{ id: 'a-h2h', territoryId: 't-1', territoryNumber: 1, territoryLocality: 'Oakwood', territoryType: 'house_to_house', groupId: 1, allocationPurpose: 'field_service', assigneeType: 'group', overseerUserId: null, overseerName: 'North Group', serviceYear: '2027', dateAssigned: '2026-10-05', dateCompleted: '2026-10-20' },
		],
	});
	await showsList(page);

	[...page.mount.querySelectorAll('.clm-territory-subtab')].find((tab) => tab.textContent.includes('Card requests')).click();
	await waitFor(() => page.mount.querySelectorAll('[aria-labelledby="clm-territory-requests-heading"] tbody tr').length === 3, 'pending requests');
	const requestRows = [...page.mount.querySelectorAll('[aria-labelledby="clm-territory-requests-heading"] tbody tr')];
	assert.equal(requestRows[0].cells[0].querySelector('.clm-badge.clm-territory-type')?.textContent, 'Business');
	assert.equal(requestRows[1].cells[0].querySelector('.clm-badge.clm-territory-type'), null);
	assert.equal(requestRows[1].cells[0].textContent, '#1 · Oakwood');
	assert.equal(requestRows[2].cells[0].querySelector('.clm-badge.clm-territory-type'), null);
	assert.equal(requestRows[2].cells[0].textContent, 'Any available card');

	[...page.mount.querySelectorAll('.clm-territory-subtab')].find((tab) => tab.textContent.includes('History')).click();
	await waitFor(() => page.mount.querySelectorAll('[aria-labelledby="clm-territory-allocation-history-heading"] tbody tr').length === 2, 'allocation history');
	const allocationRows = [...page.mount.querySelectorAll('[aria-labelledby="clm-territory-allocation-history-heading"] tbody tr')];
	assert.equal(allocationRows[0].cells[2].querySelector('.clm-badge.clm-territory-type')?.textContent, 'Business');
	assert.equal(allocationRows[1].cells[2].querySelector('.clm-badge.clm-territory-type'), null);
	assert.equal(allocationRows[1].cells[2].textContent, 'Oakwood');

	const issuedRows = [...page.mount.querySelectorAll('[aria-labelledby="clm-territory-issued-history-heading"] tbody tr')];
	assert.equal(issuedRows[0].cells[1].querySelector('.clm-badge.clm-territory-type')?.textContent, 'Letter writing');
	assert.equal(issuedRows[1].cells[1].querySelector('.clm-badge.clm-territory-type'), null);
	assert.equal(issuedRows[1].cells[1].textContent, 'Oakwood');
});
