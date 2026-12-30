import assert from 'node:assert/strict';
import test from 'node:test';
import { deferred, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const filterOptions = {
	groups: [{ value: 'global', label: 'No group' }, { value: '3', label: 'Group 3' }],
	categories: [{ value: 'mobile', label: 'Mobile App' }, { value: 'system', label: 'System' }],
	outcomes: [{ value: 'success', label: 'Done' }, { value: 'failure', label: 'Failed' }]
};
const event = (over = {}) => ({
	id: 'evt-1', createdAt: '2026-12-26 16:14:00', userId: 10, actorName: 'Zoë Bell', groupId: 3, groupLabel: 'Group 3',
	action: 'mobile.device.paired', actionLabel: 'Phone connected', category: 'mobile', categoryLabel: 'Mobile App',
	objectType: 'mobile_device', objectLabel: 'Phone', objectId: 'x', outcome: 'success', outcomeLabel: 'Done', ...over
});
const page = (events, over = {}) => json({ events, page: 1, perPage: 100, hasMore: false, total: events.length, moreThanTotal: false, filterOptions, ...over });

async function open(t, answer = () => page([event()])) {
	const app = startConsole(t, { module: 'audit', caps: { clm_view_audit: true }, siteDate: '2026-12-26', answer: (request) => (request.path === 'audit' ? answer(request) : null) });
	const queries = () => app.requests.filter((request) => request.path === 'audit').map((request) => Object.fromEntries(new URLSearchParams(request.query)));
	const control = (name) => app.mount.querySelector(`[name="${name}"]`);
	return {
		...app,
		queries,
		control,
		text: () => app.mount.querySelector('.clm-audit-results').textContent,
		press: (label) => [...app.mount.querySelectorAll('button')].filter((item) => !item.hidden).find((item) => item.textContent === label).click(),
		type(value) {
			control('auditSearch').focus();
			control('auditSearch').value = value;
			control('auditSearch').dispatchEvent(new app.window.Event('input', { bubbles: true }));
		},
		choose(name, value) {
			control(name).value = value;
			control(name).dispatchEvent(new app.window.Event('change', { bubbles: true }));
		}
	};
}

test('an entry reads as plain words, with its exact time and its code in sight', async (t) => {
	const app = await open(t, () => page([event(), event({ id: 'evt-2', outcome: 'failure', outcomeLabel: 'Failed' })]));
	await waitFor(() => app.mount.querySelector('tbody tr'), 'the entries');
	assert.deepEqual([...app.mount.querySelectorAll('thead th')].map((cell) => cell.textContent), ['Time', 'Person', 'Event', 'Group', 'Result']);
	const cells = [...app.mount.querySelectorAll('tbody tr:first-child td')].map((cell) => cell.textContent);
	assert.match(cells[0], /2026-12-26 16:14:00 UTC$/);
	assert.equal(app.mount.querySelector('time').getAttribute('datetime'), '2026-12-26T16:14:00.000Z');
	assert.deepEqual(cells.slice(1), ['Zoë Bell', 'Phone connectedMobile App · Phonemobile.device.paired', 'Group 3', 'Done']);
	assert.ok(app.mount.querySelector('tbody tr:last-child .clm-badge.is-inactive'));
	assert.equal(app.mount.querySelector('[role="status"]').textContent, 'Showing 1–2 of 2 events');
	assert.equal(app.mount.querySelector('.clm-audit-results [title]'), null, 'nothing is kept in a hover text');
});

test('search and filters go to WordPress together, and Clear filters empties them', async (t) => {
	const app = await open(t, ({ query }) => page(new URLSearchParams(query).get('q') ? [] : [event()]));
	await waitFor(() => app.control('auditGroup').options.length === 3, 'the choices');
	app.choose('auditCategory', 'mobile');
	app.choose('auditGroup', '3');
	app.choose('auditOutcome', 'failure');
	app.choose('auditDateRange', '30');
	assert.equal(app.control('auditSearch').maxLength, 100);
	app.type('Zoë');
	assert.equal(app.document.activeElement, app.control('auditSearch'));
	await waitFor(() => app.text().includes('No audit events fit'), 'the empty answer');
	assert.deepEqual(app.queries().at(-1), { per_page: '100', page: '1', q: 'Zoë', category: 'mobile', group_id: '3', outcome: 'failure', from: '2026-11-27' });
	assert.equal(app.control('auditGroup').value, '3');

	app.press('Clear filters');
	await waitFor(() => app.mount.querySelector('tbody tr'), 'the entries again');
	assert.deepEqual(app.queries().at(-1), { per_page: '100', page: '1' });
	assert.equal(app.control('auditSearch').value, '');
	assert.equal(app.document.activeElement, app.control('auditSearch'));
});

test('typing sends one request, and a choice made meanwhile takes the words along', async (t) => {
	const app = await open(t);
	await waitFor(() => app.mount.querySelector('tbody tr'), 'the entries');
	app.type('z');
	app.type('zo');
	app.type('zoe');
	app.choose('auditOutcome', 'success');
	await new Promise((resolve) => setTimeout(resolve, 400));
	assert.deepEqual(app.queries().slice(1), [{ per_page: '100', page: '1', q: 'zoe', outcome: 'success' }]);
});

test('a failed request stays in the results: the words, the filters and Try again are there', async (t) => {
	let broken = false;
	const app = await open(t, () => (broken ? restError('clm_internal_error', 'The request could not be completed.', 500) : page([event()])));
	await waitFor(() => app.control('auditGroup').options.length === 3, 'the choices');
	broken = true;
	app.choose('auditGroup', '3');
	app.type('bell');
	await waitFor(() => app.queries().length === 3 && app.text().includes('could not be completed'), 'the error');
	assert.equal(app.control('auditSearch').value, 'bell');
	assert.equal(app.control('auditGroup').value, '3');
	assert.equal(app.document.activeElement, app.control('auditSearch'), 'the cursor stays in the search box');
	broken = false;
	app.press('Try again');
	await waitFor(() => app.mount.querySelector('tbody tr'), 'the entries again');
	assert.deepEqual(app.queries().at(-1), { per_page: '100', page: '1', q: 'bell', group_id: '3' });
});

test('the first request can fail and be tried again', async (t) => {
	let count = 0;
	const app = await open(t, () => (++count === 1 ? restError('clm_internal_error', 'No.', 500) : page([event()])));
	await waitFor(() => app.text().includes('Try again'), 'the error');
	assert.ok(app.control('auditSearch'));
	app.press('Try again');
	await waitFor(() => app.mount.querySelector('tbody tr'), 'the entries');
});

test('a late answer or a late failure of an older request changes nothing', async (t) => {
	const older = [deferred(), deferred()];
	let count = 0;
	const app = await open(t, () => {
		count += 1;
		if (count === 2 || count === 3) return older[count - 2].promise;
		return page([event({ actorName: count === 4 ? 'Newest' : 'First' })]);
	});
	await waitFor(() => app.text().includes('First'), 'the entries');
	app.choose('auditCategory', 'mobile');
	app.choose('auditCategory', 'system');
	app.choose('auditCategory', '');
	await waitFor(() => app.text().includes('Newest'), 'the newest answer');
	older[0].resolve(page([event({ actorName: 'Old answer' })]));
	older[1].resolve(restError('clm_internal_error', 'Old failure', 500));
	await new Promise((resolve) => setTimeout(resolve, 50));
	assert.match(app.text(), /Newest/);
	assert.doesNotMatch(app.text(), /Old/);
});

test('pages: the pressed button keeps the focus, and a capped count says so', async (t) => {
	const app = await open(t, ({ query }) => {
		const number = Number(new URLSearchParams(query).get('page'));
		return page([event()], { page: number, hasMore: number < 3, total: 10000, moreThanTotal: true });
	});
	await waitFor(() => app.mount.querySelector('tbody tr'), 'the entries');
	const next = () => [...app.mount.querySelectorAll('button')].find((item) => item.textContent === 'Next');
	next().focus();
	next().click();
	await waitFor(() => app.text().includes('Page 2'), 'page 2');
	assert.equal(app.document.activeElement, next());
	assert.match(app.mount.querySelector('[role="status"]').textContent, /^Showing 101–101 of 10.000\+ events$/);
	next().click();
	await waitFor(() => app.text().includes('Page 3'), 'page 3');
	assert.ok(next().disabled);
	assert.equal(app.document.activeElement, app.mount.querySelector('.clm-audit-results'), 'the focus is not lost on the last page');
});
