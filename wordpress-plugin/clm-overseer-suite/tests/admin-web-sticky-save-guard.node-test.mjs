// Node-native tests for the sticky save bar, live dirty count, beforeunload guard,
// and shared navigation confirmation modal in Field Service and Meeting Attendance.
import assert from 'node:assert/strict';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const origin = 'https://example.test';
const deviceId = 'admin-dirty-guard-device';

async function loadModules(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-dirty-guard-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const ops = await import(pathToFileURL(join(directory, 'admin-ops')).href);
	return { admin, ops };
}

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function flush() {
	return new Promise((resolve) => setTimeout(resolve, 0));
}

function sampleFieldService(month = 11, year = 2026) {
	return {
		month,
		year,
		groups: [
			{ id: 1, label: 'Group 1' },
			{ id: 2, label: 'Group 2' },
		],
		reports: [
			{
				id: 'r-1',
				participantId: 'p-1',
				groupId: 1,
				participant: { firstName: 'David', lastName: 'Morales' },
				ministry: true,
				bibleStudies: 1,
				hours: '',
				pioneerAux: false,
				remarks: '',
				pioneerStatus: 'none',
				participantActive: true,
				canEdit: true,
			},
			{
				id: null,
				participantId: 'p-2',
				groupId: 2,
				participant: { firstName: 'Elena', lastName: 'Park' },
				ministry: false,
				bibleStudies: 0,
				hours: '',
				pioneerAux: false,
				remarks: '',
				pioneerStatus: 'none',
				participantActive: true,
				canEdit: true,
			},
		],
	};
}

function sampleAttendance(month = 11, year = 2026) {
	return {
		month,
		year,
		meetings: [
			{
				kind: 'midweek',
				weekStart: '2026-11-02',
				date: '2026-11-04',
				attendance: 95,
				inPersonAttendance: 95,
				onlineAttendance: null,
				skipped: false,
				manualSkip: false,
				skipReason: '',
				automaticSkip: false,
				automaticReason: '',
				circuitVisit: false,
			},
			{
				kind: 'weekend',
				weekStart: '2026-11-02',
				date: '2026-11-08',
				attendance: null,
				inPersonAttendance: null,
				onlineAttendance: null,
				skipped: false,
				manualSkip: false,
				skipReason: '',
				automaticSkip: false,
				automaticReason: '',
				circuitVisit: false,
			},
		],
	};
}

const ADMIN_SCOPES = [
	'schedule:read',
	'assignments:self',
	'field-service:read',
	'field-service:write',
	'attendance:read',
	'attendance:write',
	'participants:read',
];

async function mountShell(t, { fieldServicePut, attendancePut, fieldServiceGet, attendanceGet, includeToast = false } = {}) {
	const { admin } = await loadModules(t);
	const toastMarkup = includeToast
		? `<div id="clm-app-toast" class="clm-app-toast clm-admin-toast" data-clm-admin-toast="1" role="status" aria-live="polite" aria-atomic="true" tabindex="-1" hidden>
			<p id="clm-app-toast-text" class="clm-app-toast-text"></p>
			<button id="clm-app-toast-dismiss" class="clm-app-toast-dismiss" type="button" hidden>Dismiss</button>
		</div>`
		: '';
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<header class="clm-app-header"><h1>My assignments</h1></header>
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" class="clm-topbar-back" type="button" hidden>More</button>
				<div class="clm-topbar-heading">
					<h1 id="clm-admin-title" class="clm-topbar-title">Congregation Assistant</h1>
					<p id="clm-admin-status" class="clm-topbar-sub"></p>
				</div>
				<button id="clm-admin-inbox-btn" class="clm-topbar-inbox" type="button">Inbox</button>
				<button id="clm-admin-refresh" class="clm-topbar-refresh" type="button">Refresh section</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden>
				<button id="clm-admin-disconnect" type="button">Disconnect this device</button>
			</section>
			<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav"></nav>
		</section>
		${toastMarkup}
	</main>`, { url: `${origin}/clm/app/` });

	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	dom.window.scrollTo = () => {};
	const requests = [];
	const open = countRequests(t);
	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		Event: dom.window.Event,
		CustomEvent: dom.window.CustomEvent,
		navigator: {},
		fetch: open.counted(async (url, init = {}) => {
			const parsed = new URL(String(url));
			const method = String(init.method || 'GET').toUpperCase();
			const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const body = init.body ? JSON.parse(String(init.body)) : null;
			requests.push({ method, route, query: Object.fromEntries(parsed.searchParams.entries()), body });

			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: ADMIN_SCOPES,
					participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
					wpRole: 'clm_secretary',
					wpRoleLabel: null,
					isAdministrator: false,
				});
			}
			if (route === 'territory-servant') return json({ isTerritoryServant: false });
			if (route === 'assignments') {
				return json({
					from: '2026-11-01',
					to: '2027-02-28',
					overview: {
						contractVersion: 1,
						generatedAt: '2026-11-10T08:00:00+02:00',
						timezone: 'Africa/Johannesburg',
						from: '2026-11-01',
						to: '2027-02-28',
						today: '2026-11-10',
						weekStart: '2026-11-09',
						weekEnd: '2026-11-15',
						revision: 'a'.repeat(64),
						items: [],
					},
				});
			}
			if (route === 'inbox') return json({ items: [], unreadCount: 0 });
			if (route === 'reports') return json({ people: [] });
			if (route === 'participants') {
				return json({ groups: [{ id: 1, label: 'Group 1' }], participants: [] });
			}
			if (route === 'field-service' && method === 'GET') {
				if (fieldServiceGet) return fieldServiceGet(parsed.searchParams);
				const m = Number(parsed.searchParams.get('month')) || 11;
				const y = Number(parsed.searchParams.get('year')) || 2026;
				return json(sampleFieldService(m, y));
			}
			if (route === 'field-service' && method === 'PUT') {
				if (fieldServicePut) return fieldServicePut(body);
				return json({ saved: body.reports.length, cleared: 0 });
			}
			if (route === 'attendance' && method === 'GET') {
				if (attendanceGet) return attendanceGet(parsed.searchParams);
				const m = Number(parsed.searchParams.get('month')) || 11;
				const y = Number(parsed.searchParams.get('year')) || 2026;
				return json(sampleAttendance(m, y));
			}
			if (route === 'attendance' && method === 'PUT') {
				if (attendancePut) return attendancePut(body);
				return json({ saved: body.meetings.length });
			}
			return json({});
		}),
	};
	const saved = {};
	for (const [k, v] of Object.entries(globals)) {
		saved[k] = Object.getOwnPropertyDescriptor(globalThis, k);
		Object.defineProperty(globalThis, k, { configurable: true, writable: true, value: v });
	}
	t.after(async () => {
		try {
			await open.ended();
		} finally {
			for (const [k, desc] of Object.entries(saved)) {
				if (desc) Object.defineProperty(globalThis, k, desc);
				else delete globalThis[k];
			}
			dom.window.close();
		}
	});

	const session = {
		deviceId,
		mode: 'admin',
		scopes: ADMIN_SCOPES,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const messages = [];
	const shell = await admin.mountAdminShell({
		root: dom.window.document.querySelector('.clm-participant-shell'),
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.269',
		helpers: {
			showMessage: (text, kind, focus) => {
				messages.push({ text, kind, focus });
			},
			getTextScale: () => 'default',
			setTextScale: () => 'default',
		},
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => true,
	});

	return { dom, doc: dom.window.document, win: dom.window, shell, requests, messages };
}

function findButton(root, label) {
	return [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === label);
}

function dispatchBeforeUnload(win) {
	const ev = new win.Event('beforeunload', { cancelable: true });
	win.dispatchEvent(ev);
	return ev.defaultPrevented;
}

test('Field Service sticky save bar tracks visible + hidden carried edits, reverts cleanly, and guards in-section navigation', async (t) => {
	let putShouldFail = false;
	const { doc, win, shell, requests } = await mountShell(t, {
		fieldServicePut: (body) => {
			if (putShouldFail) return json({ code: 'clm_server_error', message: 'Save failed on server.' }, 500);
			return json({ saved: body.reports.length, cleared: 0 });
		},
	});
	try {
		await shell.showTab('ops:field-service');
		await waitFor(() => doc.querySelectorAll('.clm-ops-list .clm-ops-card').length === 2, 'field service cards');

		// Initially clean: no sticky bar, no unsaved badge, beforeunload not prevented.
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		assert.equal(doc.querySelector('.clm-ops-unsaved-badge'), null);
		assert.equal(dispatchBeforeUnload(win), false);

		// Edit Elena Park (Group 2): sticky bar appears with "1 unsaved change" and Unsaved badge.
		const cards = [...doc.querySelectorAll('.clm-ops-list .clm-ops-card')];
		const davidCard = cards.find((c) => c.textContent.includes('David Morales'));
		const elenaCard = cards.find((c) => c.textContent.includes('Elena Park'));
		const elenaMinistry = elenaCard.querySelector('input[type="checkbox"]');
		elenaMinistry.checked = true;
		elenaMinistry.dispatchEvent(new win.Event('change', { bubbles: true }));

		const bar = doc.querySelector('.clm-ops-sticky-bar');
		assert.ok(bar, 'sticky save bar should mount');
		assert.equal(bar.querySelector('.clm-ops-sticky-bar-count').textContent, '1 unsaved change');
		assert.ok(doc.querySelector('.clm-ops-list').classList.contains('clm-ops-list--has-sticky-bar'));
		assert.ok(elenaCard.querySelector('.clm-ops-unsaved-badge'), 'edited card shows Unsaved badge');
		assert.equal(davidCard.querySelector('.clm-ops-unsaved-badge'), null);
		assert.equal(dispatchBeforeUnload(win), true, 'beforeunload should warn while dirty');

		// Filter to Group 1 (hiding Elena): carried edit keeps dirty count at 1.
		const groupSelect = doc.querySelector('select[aria-label="Filter field-service reports by group"]');
		groupSelect.value = '1';
		groupSelect.dispatchEvent(new win.Event('change', { bubbles: true }));
		assert.equal(doc.querySelectorAll('.clm-ops-list .clm-ops-card:not([hidden])').length, 1);
		assert.equal(doc.querySelector('.clm-ops-sticky-bar-count').textContent, '1 unsaved change');

		// Also edit David Morales (Group 1): dirty count becomes 2 (1 visible + 1 hidden carried).
		const davidStudies = doc.querySelector('.clm-ops-list .clm-ops-card:not([hidden]) input[inputmode="numeric"]');
		davidStudies.value = '3';
		davidStudies.dispatchEvent(new win.Event('input', { bubbles: true }));
		assert.equal(doc.querySelector('.clm-ops-sticky-bar-count').textContent, '2 unsaved changes');

		// Click Previous -> opens confirmation modal instead of loading October.
		const getsBefore = requests.filter((r) => r.method === 'GET' && r.route === 'field-service').length;
		findButton(doc, 'Previous').click();
		const modal = doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
		assert.ok(modal, 'unsaved modal opens on Previous');
		assert.match(modal.textContent, /2 unsaved changes/);

		// Choose "Stay here" -> closes modal, preserves values, no GET triggered.
		findButton(modal, 'Stay here').click();
		assert.equal(doc.querySelector('.clm-ops-dialog-overlay'), null);
		assert.equal(requests.filter((r) => r.method === 'GET' && r.route === 'field-service').length, getsBefore);
		assert.equal(davidStudies.value, '3');

		// Choose "Save and continue" when server fails -> stays on November and shows error.
		putShouldFail = true;
		findButton(doc, 'Previous').click();
		const modalFail = doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
		findButton(modalFail, 'Save and continue').click();
		await waitFor(() => doc.querySelector('.clm-ops-dialog-overlay') === null, 'modal closes after save error');
		assert.equal(doc.querySelector('.clm-ops-period').textContent, 'November 2026');
		assert.equal(doc.querySelector('.clm-ops-error').hidden, false);

		// Choose "Save and continue" when server succeeds -> saves both rows and steps to October 2026.
		putShouldFail = false;
		const putsBefore = requests.filter((r) => r.method === 'PUT' && r.route === 'field-service').length;
		findButton(doc, 'Previous').click();
		const modalOk = doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
		findButton(modalOk, 'Save and continue').click();
		await waitFor(() => doc.querySelector('.clm-ops-period').textContent === 'October 2026', 'stepped to October');
		const puts = requests.filter((r) => r.method === 'PUT' && r.route === 'field-service');
		assert.equal(puts.length, putsBefore + 1);
		assert.equal(puts.at(-1).body.reports.length, 2);
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		assert.equal(dispatchBeforeUnload(win), false);

		// Revert test: edit a checkbox then uncheck it -> sticky bar hides and beforeunload clears.
		await waitFor(() => doc.querySelectorAll('.clm-ops-list .clm-ops-card').length >= 1, 'October cards');
		const firstCheck = doc.querySelector('.clm-ops-list .clm-ops-card input[type="checkbox"]');
		const initialChecked = firstCheck.checked;
		firstCheck.checked = !initialChecked;
		firstCheck.dispatchEvent(new win.Event('change', { bubbles: true }));
		assert.ok(doc.querySelector('.clm-ops-sticky-bar'));
		firstCheck.checked = initialChecked;
		firstCheck.dispatchEvent(new win.Event('change', { bubbles: true }));
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		assert.equal(dispatchBeforeUnload(win), false);

		// Sticky bar Discard button resets edits and hides bar.
		firstCheck.checked = !initialChecked;
		firstCheck.dispatchEvent(new win.Event('change', { bubbles: true }));
		assert.ok(doc.querySelector('.clm-ops-sticky-bar'));
		doc.querySelector('.clm-ops-sticky-discard').click();
		assert.equal(firstCheck.checked, !initialChecked, 'one tap discards nothing');
		doc.querySelector('.clm-ops-sticky-discard').click();
		assert.equal(firstCheck.checked, initialChecked);
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
	} finally {
		shell.unmount();
	}
});

test('Admin shell intercepts bottom tabs, More, Inbox, and topbar Refresh when Field Service or Attendance is dirty', async (t) => {
	const { doc, win, shell, requests } = await mountShell(t);
	try {
		// Navigate to Field Service and dirty one row.
		await shell.showTab('ops:field-service');
		await waitFor(() => doc.querySelectorAll('.clm-ops-list .clm-ops-card').length === 2, 'field service cards');
		const elenaBox = () => [...doc.querySelectorAll('.clm-ops-list .clm-ops-card')]
			.find((c) => c.textContent.includes('Elena Park'))
			?.querySelector('input[type="checkbox"]');
		let checkbox = elenaBox();
		checkbox.checked = true;
		checkbox.dispatchEvent(new win.Event('change', { bubbles: true }));
		assert.ok(doc.querySelector('.clm-ops-sticky-bar'));

		// 1. Topbar Refresh reads the month again in place and puts what was typed back on
		// its row: nothing would be lost, so nothing is asked.
		const fieldServiceGets = () => requests.filter((r) => r.method === 'GET' && r.route === 'field-service').length;
		const getsBeforeRefresh = fieldServiceGets();
		doc.getElementById('clm-admin-refresh').click();
		await waitFor(
			() => fieldServiceGets() === getsBeforeRefresh + 1 && elenaBox() !== undefined && elenaBox() !== checkbox,
			'the month read again in place'
		);
		assert.equal(doc.querySelector('.clm-ops-dialog-overlay'), null, 'no question for a refresh that keeps the changes');
		checkbox = elenaBox();
		assert.equal(checkbox.checked, true, 'the unsaved tick is back on its row');
		assert.equal(doc.querySelector('.clm-ops-sticky-bar-count').textContent, '1 unsaved change');
		assert.equal(dispatchBeforeUnload(win), true);

		// 2. Inbox button opens modal; Stay here keeps edits.
		doc.getElementById('clm-admin-inbox-btn').click();
		await waitFor(() => doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]') !== null, 'modal on Inbox');
		findButton(doc.querySelector('.clm-ops-dialog-overlay'), 'Stay here').click();
		assert.equal(checkbox.checked, true);

		// 3. More button opens modal; Discard changes proceeds to More list and clears beforeunload.
		const moreBtn = doc.querySelector('button[data-clm-admin-view="slot:more"]');
		assert.ok(moreBtn, 'More nav button exists');
		moreBtn.click();
		await waitFor(() => doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]') !== null, 'modal on More');
		findButton(doc.querySelector('.clm-ops-dialog-overlay'), 'Discard changes').click();
		await waitFor(() => doc.querySelector('.clm-more-groups') !== null, 'More section rendered');
		assert.equal(dispatchBeforeUnload(win), false);

		// 4. Open Attendance from More, edit a headcount, test Graph toggle + shell tab switch with Save and continue.
		const attBtn = doc.querySelector('button[data-clm-more-target="ops:attendance"]');
		assert.ok(attBtn, 'Attendance button in More');
		attBtn.click();
		await waitFor(() => doc.querySelectorAll('.clm-ops-attendance-record .clm-ops-card').length === 2, 'attendance cards');

		const countInput = doc.querySelector('.clm-ops-attendance-record input[inputmode="numeric"]');
		countInput.value = '112';
		countInput.dispatchEvent(new win.Event('input', { bubbles: true }));
		assert.equal(doc.querySelector('.clm-ops-sticky-bar-count').textContent, '1 unsaved change');
		assert.equal(dispatchBeforeUnload(win), true);

		// Switching to Graph hides sticky bar but keeps dirty guard active.
		findButton(doc, 'Graph').click();
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		findButton(doc, 'Record').click();
		assert.ok(doc.querySelector('.clm-ops-sticky-bar'));

		// Clicking Back (returns to More) opens modal; Save and continue submits PUT /attendance then opens More.
		const attPutsBefore = requests.filter((r) => r.method === 'PUT' && r.route === 'attendance').length;
		doc.getElementById('clm-admin-back').click();
		await waitFor(() => doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]') !== null, 'modal on Back');
		findButton(doc.querySelector('.clm-ops-dialog-overlay'), 'Save and continue').click();
		await waitFor(() => doc.querySelector('.clm-more-groups') !== null, 'More opened after attendance save');
		await flush();
		const attPuts = requests.filter((r) => r.method === 'PUT' && r.route === 'attendance');
		assert.equal(attPuts.length, attPutsBefore + 1);
		assert.equal(attPuts.at(-1).body.meetings[0].attendance, 112);
		assert.equal(dispatchBeforeUnload(win), false);
	} finally {
		shell.unmount();
		assert.equal(dispatchBeforeUnload(win), false, 'unmount cleans up beforeunload');
	}
});

const moreButton = (doc) => doc.querySelector('button[data-clm-admin-view="slot:more"]');
const openModal = (doc) => doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');

const attendanceCount = (doc) => doc.querySelector('.clm-ops-attendance-record input[inputmode="numeric"]');

async function openAttendance(shell, doc) {
	await shell.showTab('ops:attendance');
	await waitFor(() => doc.querySelectorAll('.clm-ops-attendance-record .clm-ops-card').length === 2, 'attendance cards');
}

function typeAttendance(doc, win, value) {
	const input = attendanceCount(doc);
	input.value = value;
	input.dispatchEvent(new win.Event('input', { bubbles: true }));
	return input;
}

test('the top bar Refresh asks before it reads over unsaved Attendance counts, and never drops them without an answer', async (t) => {
	const { doc, win, shell, requests } = await mountShell(t);
	const gets = () => requests.filter((r) => r.method === 'GET' && r.route === 'attendance').length;
	const puts = () => requests.filter((r) => r.method === 'PUT' && r.route === 'attendance');
	const refresh = () => doc.getElementById('clm-admin-refresh').click();
	try {
		await openAttendance(shell, doc);

		// Nothing typed: Refresh reads the month again in place, without a question.
		let before = gets();
		refresh();
		await waitFor(() => gets() === before + 1 && attendanceCount(doc)?.value === '95', 'a clean in-place reload');
		assert.equal(openModal(doc), null);

		// Typed and not saved: Refresh asks, and Stay here reads nothing and keeps the count.
		let input = typeAttendance(doc, win, '112');
		assert.equal(doc.querySelector('.clm-ops-sticky-bar-count').textContent, '1 unsaved change');
		before = gets();
		refresh();
		await waitFor(() => openModal(doc) !== null, 'the question on Refresh');
		assert.match(openModal(doc).textContent, /1 unsaved change/);
		findButton(openModal(doc), 'Stay here').click();
		await flush();
		await flush();
		assert.equal(gets(), before, 'nothing was read');
		assert.equal(attendanceCount(doc), input, 'the same card is on screen');
		assert.equal(input.value, '112');
		assert.ok(doc.querySelector('.clm-ops-sticky-bar'));

		// Discard changes: the month is read again and shows what WordPress has.
		refresh();
		await waitFor(() => openModal(doc) !== null, 'the question again');
		findButton(openModal(doc), 'Discard changes').click();
		await waitFor(() => gets() === before + 1 && attendanceCount(doc) !== input && attendanceCount(doc)?.value === '95', 'the reload after Discard');
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		assert.equal(dispatchBeforeUnload(win), false);
		assert.equal(puts().length, 0, 'discarding saves nothing');

		// Save and continue: saved first, then read again in place.
		input = typeAttendance(doc, win, '120');
		before = gets();
		refresh();
		await waitFor(() => openModal(doc) !== null, 'the question a third time');
		findButton(openModal(doc), 'Save and continue').click();
		await waitFor(() => puts().length === 1 && gets() === before + 1 && attendanceCount(doc) !== input, 'saved, then read again');
		assert.equal(puts()[0].body.meetings[0].attendance, 120);
		assert.equal(openModal(doc), null);
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		assert.equal(doc.getElementById('clm-admin-content').querySelector('.clm-ops-attendance-record') !== null, true, 'still on Attendance');
	} finally {
		shell.unmount();
	}
});

test('Refresh on the Attendance graph leaves unsaved Record counts alone, and coming back does not read over them', async (t) => {
	const { doc, win, shell, requests } = await mountShell(t);
	const recordGets = () => requests.filter((r) => r.method === 'GET' && r.route === 'attendance').length;
	try {
		await openAttendance(shell, doc);
		const input = typeAttendance(doc, win, '112');
		findButton(doc, 'Graph').click();
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		const recordBefore = recordGets();
		const allBefore = requests.length;

		// The graph is read again; the hidden Record view is not, so there is nothing to ask.
		doc.getElementById('clm-admin-refresh').click();
		await waitFor(() => requests.length > allBefore, 'the graph read again');
		await flush();
		await flush();
		assert.equal(openModal(doc), null, 'no question: the Record view is not read over');
		assert.equal(recordGets(), recordBefore);

		// Back on Record: marked out of date by that Refresh, but unsaved, so it is not read again.
		// The buttons are off until the Refresh has ended, and a click on one does nothing.
		await waitFor(() => !findButton(doc, 'Record').disabled, 'the refresh to end');
		findButton(doc, 'Record').click();
		await flush();
		await flush();
		assert.equal(recordGets(), recordBefore, 'unsaved counts are never read over');
		assert.equal(attendanceCount(doc), input);
		assert.equal(input.value, '112');
		assert.equal(doc.querySelector('.clm-ops-sticky-bar-count').textContent, '1 unsaved change');

		// Leaving the section still asks.
		moreButton(doc).click();
		await waitFor(() => openModal(doc) !== null, 'the question on leaving');
		findButton(openModal(doc), 'Stay here').click();
		assert.equal(input.value, '112');
	} finally {
		shell.unmount();
	}
});

test('the Attendance reload itself never reads over unsaved counts, whoever calls it', async (t) => {
	const { ops } = await loadModules(t);
	const dom = new JSDOM('<!doctype html><div id="section"></div>', { url: `${origin}/clm/app/` });
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		navigator: { onLine: true },
	};
	const saved = {};
	for (const [key, value] of Object.entries(globals)) {
		saved[key] = Object.getOwnPropertyDescriptor(globalThis, key);
		Object.defineProperty(globalThis, key, { configurable: true, writable: true, value });
	}
	t.after(() => {
		for (const [key, descriptor] of Object.entries(saved)) {
			if (descriptor) Object.defineProperty(globalThis, key, descriptor);
			else delete globalThis[key];
		}
		dom.window.close();
	});
	const doc = dom.window.document;
	let reload = null;
	let guard = null;
	let reads = 0;
	await ops.renderOpsSection('attendance', doc.querySelector('#section'), {
		scopes: ['attendance:read', 'attendance:write'],
		topbarRefresh: true,
		registerReload: (fn) => { reload = fn; },
		registerDirtyGuard: (registered) => { guard = registered; },
		request: async (method, path) => {
			if (method === 'GET' && path === '/attendance') {
				reads += 1;
				return sampleAttendance();
			}
			return {};
		},
	});
	assert.equal(reads, 1);
	assert.equal(guard.reloadKeepsChanges(), false, 'a reload of the Record view would read over it');

	// Clean: the reload reads the month again.
	await reload({ preserveOnNetworkError: true });
	assert.equal(reads, 2);

	// Typed after the shell's question was answered (or by any other caller): not read over.
	const input = typeAttendance(doc, dom.window, '112');
	const said = await reload({ preserveOnNetworkError: true });
	assert.equal(reads, 2, 'nothing was read');
	assert.match(said, /unsaved changes/);
	assert.equal(attendanceCount(doc), input);
	assert.equal(input.value, '112');
	assert.equal(guard.getDirtyCount(), 1);

	// On the graph, the Record view is left alone, so its changes are kept through a reload.
	findButton(doc, 'Graph').click();
	assert.equal(guard.reloadKeepsChanges(), true);
	findButton(doc, 'Record').click();
	await flush();
	assert.equal(reads, 2, 'still not read over on coming back');

	// Discarded: the month marked out of date is read when the view is next shown.
	guard.discard();
	assert.equal(guard.getDirtyCount(), 0);
	findButton(doc, 'Graph').click();
	findButton(doc, 'Record').click();
	await waitFor(() => reads === 3, 'the Record view read again once it holds no changes');
});

test('Attendance put back after an offline Refresh still counts and saves what is typed on it', async (t) => {
	let offline = false;
	const { doc, win, shell, requests } = await mountShell(t, {
		attendanceGet: (params) => {
			if (offline) throw new TypeError('Failed to fetch');
			return json(sampleAttendance(Number(params.get('month')) || 11, Number(params.get('year')) || 2026));
		},
	});
	const gets = () => requests.filter((r) => r.method === 'GET' && r.route === 'attendance').length;
	try {
		await openAttendance(shell, doc);
		const shownBefore = attendanceCount(doc);
		offline = true;
		const before = gets();
		doc.getElementById('clm-admin-refresh').click();
		await waitFor(
			() => gets() === before + 1 && attendanceCount(doc) === shownBefore && /shows what was loaded earlier/.test(doc.querySelector('#clm-app-toast .clm-app-toast-text')?.textContent ?? ''),
			'the earlier cards put back'
		);

		// The cards are the ones from before: typing on them is counted, guarded and saved.
		const input = typeAttendance(doc, win, '101');
		assert.equal(doc.querySelector('.clm-ops-sticky-bar-count')?.textContent, '1 unsaved change');
		assert.equal(dispatchBeforeUnload(win), true);
		doc.getElementById('clm-admin-refresh').click();
		await waitFor(() => openModal(doc) !== null, 'the question on Refresh');
		findButton(openModal(doc), 'Stay here').click();
		assert.equal(input.value, '101');
		offline = false;
		doc.querySelector('.clm-ops-sticky-save').click();
		doc.querySelector('.clm-ops-sticky-save').click();
		await waitFor(() => requests.some((r) => r.method === 'PUT' && r.route === 'attendance'), 'the save from the bar');
		assert.equal(requests.find((r) => r.method === 'PUT' && r.route === 'attendance').body.meetings[0].attendance, 101);
	} finally {
		shell.unmount();
	}
});


async function openFieldService(shell, doc) {
	await shell.showTab('ops:field-service');
	await waitFor(() => doc.querySelectorAll('.clm-ops-list .clm-ops-card').length === 2, 'field service cards');
}

function tickElena(doc, win) {
	const card = [...doc.querySelectorAll('.clm-ops-list .clm-ops-card')].find((c) => c.textContent.includes('Elena Park'));
	const box = card.querySelector('input[type="checkbox"]');
	box.checked = true;
	box.dispatchEvent(new win.Event('change', { bubbles: true }));
	return box;
}

test('the leaving question is a described card, and taking it down does not leave the buttons dead', async (t) => {
	const { doc, win, shell } = await mountShell(t);
	try {
		await openFieldService(shell, doc);
		tickElena(doc, win);
		moreButton(doc).click();
		const modal = openModal(doc);
		assert.ok(modal.classList.contains('clm-app-card'), 'the card has a background');
		assert.match(doc.getElementById(modal.getAttribute('aria-describedby')).textContent, /1 unsaved change/);
		// As dismissSectionDialogs does.
		const overlay = modal.closest('.clm-ops-dialog-overlay');
		overlay.dispatchEvent(new win.CustomEvent('clm-ops-dialog-dismiss'));
		overlay.remove();
		await flush();
		moreButton(doc).click();
		assert.ok(openModal(doc), 'the question is asked again');
		findButton(openModal(doc), 'Stay here').click();

		findButton(doc, 'Previous').click();
		const own = openModal(doc).closest('.clm-ops-dialog-overlay');
		own.dispatchEvent(new win.CustomEvent('clm-ops-dialog-dismiss'));
		own.remove();
		await flush();
		findButton(doc, 'Previous').click();
		assert.ok(openModal(doc), 'the month button still asks');
	} finally {
		shell.unmount();
	}
});

test('leaving while a save is unanswered waits for it, and a late failure after disconnect warns of nothing', async (t) => {
	let answer;
	const { doc, win, shell, requests } = await mountShell(t, {
		fieldServicePut: () => new Promise((resolve) => { answer = resolve; }),
	});
	try {
		await openFieldService(shell, doc);
		tickElena(doc, win);
		const bar = doc.querySelector('.clm-ops-sticky-bar');
		bar.querySelector('.clm-ops-sticky-save').click();
		assert.equal(answer, undefined, 'one tap sends nothing');
		bar.querySelector('.clm-ops-sticky-save').click();
		await waitFor(() => answer, 'PUT');
		assert.equal(dispatchBeforeUnload(win), true, 'still warns while the save is on its way');

		moreButton(doc).click();
		const modal = openModal(doc);
		assert.ok(modal, 'leaving mid-save asks');
		assert.equal(findButton(modal, 'Discard changes'), undefined);
		findButton(modal, 'Wait and continue').click();
		assert.equal(requests.filter((r) => r.method === 'PUT').length, 1, 'not sent twice');
		answer(json({ code: 'clm_server_error', message: 'No.' }, 500));
		await waitFor(() => !openModal(doc), 'modal closes');
		assert.equal(doc.querySelector('.clm-more-groups'), null, 'a failed save keeps the section');
		assert.equal(doc.querySelector('.clm-ops-sticky-bar-count').textContent, '1 unsaved change');

		answer = undefined;
		doc.querySelector('.clm-ops-sticky-save').click();
		doc.querySelector('.clm-ops-sticky-save').click();
		await waitFor(() => answer, 'second PUT');
		shell.unmount();
		answer(json({ code: 'clm_server_error', message: 'No.' }, 500));
		for (let i = 0; i < 20; i += 1) await flush();
		assert.equal(dispatchBeforeUnload(win), false);
	} finally {
		shell.unmount();
	}
});

test('Pioneer hours and the application form over Field Service ask first', async (t) => {
	const { doc, win, shell } = await mountShell(t);
	try {
		await openFieldService(shell, doc);
		const own = doc.querySelector('button[data-clm-own-section]');
		if (!own) return t.skip('no own section offered to this profile');
		tickElena(doc, win);
		own.click();
		assert.ok(openModal(doc));
	} finally {
		shell.unmount();
	}
});

test('typing hidden by a filter can still be saved, and CRLF remarks or a hidden skip reason are not changes', async (t) => {
	const data = sampleFieldService();
	data.groups.push({ id: 3, label: 'Group 3' });
	data.reports[0].remarks = 'one\r\ntwo';
	const { doc, win, shell, requests } = await mountShell(t, { fieldServiceGet: () => json(data) });
	try {
		await openFieldService(shell, doc);
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		tickElena(doc, win);
		const select = doc.querySelector('select[aria-label="Filter field-service reports by group"]');
		select.value = '3';
		select.dispatchEvent(new win.Event('change', { bubbles: true }));
		assert.equal(doc.querySelectorAll('.clm-ops-list .clm-ops-card:not([hidden])').length, 0);
		doc.querySelector('.clm-ops-sticky-save').click();
		doc.querySelector('.clm-ops-sticky-save').click();
		await waitFor(() => requests.some((r) => r.method === 'PUT'), 'PUT of the hidden row');
		assert.equal(requests.find((r) => r.method === 'PUT').body.reports[0].participantId, 'p-2');
		// While it is still being saved, leaving asks first.
		await waitFor(() => doc.querySelector('.clm-ops-sticky-bar') === null, 'the save answered');

		await shell.showTab('ops:attendance');
		await waitFor(() => doc.querySelectorAll('.clm-ops-attendance-record .clm-ops-card').length === 2, 'attendance cards');
		const card = doc.querySelectorAll('.clm-ops-attendance-record .clm-ops-card')[1];
		const skip = card.querySelector('input[type="checkbox"]');
		const change = (checked) => { skip.checked = checked; skip.dispatchEvent(new win.Event('change', { bubbles: true })); };
		change(true);
		const reason = [...card.querySelectorAll('input')].find((input) => input !== skip && input.inputMode !== 'numeric');
		reason.value = 'Assembly';
		reason.dispatchEvent(new win.Event('input', { bubbles: true }));
		change(false);
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		assert.equal(dispatchBeforeUnload(win), false);
	} finally {
		shell.unmount();
	}
});

test('an attendance save answered after moving month leaves the new month’s typing alone', async (t) => {
	let answer;
	const { doc, win, shell, requests } = await mountShell(t, {
		attendancePut: () => new Promise((resolve) => { answer = resolve; }),
	});
	try {
		await shell.showTab('ops:attendance');
		const cards = () => doc.querySelectorAll('.clm-ops-attendance-record .clm-ops-card');
		await waitFor(() => cards().length === 2, 'attendance cards');
		const type = (value) => {
			const input = doc.querySelector('.clm-ops-attendance-record input[inputmode="numeric"]');
			input.value = value;
			input.dispatchEvent(new win.Event('input', { bubbles: true }));
			return input;
		};
		type('90');
		doc.querySelector('.clm-ops-sticky-save').click();
		doc.querySelector('.clm-ops-sticky-save').click();
		await waitFor(() => answer, 'PUT');
		const gets = () => requests.filter((r) => r.method === 'GET' && r.route === 'attendance').length;
		const before = gets();
		findButton(doc.querySelector('.clm-ops-attendance-record'), 'Previous').click();
		await waitFor(() => gets() === before + 1 && cards().length === 2, 'October');
		const input = type('77');
		answer(json({ saved: 1 }));
		for (let i = 0; i < 20; i += 1) await flush();
		assert.equal(input.isConnected, true);
		assert.equal(input.value, '77');
		assert.equal(gets(), before + 1);
	} finally {
		shell.unmount();
	}
});

test('the top bar Refresh keeps what was typed on a card the filter hides, unless WordPress has that report differently now', async (t) => {
	let changedElsewhere = false;
	const { doc, win, shell, requests } = await mountShell(t, {
		fieldServiceGet: () => {
			const data = sampleFieldService();
			if (changedElsewhere) Object.assign(data.reports[1], { id: 'r-2', ministry: true, bibleStudies: 2 });
			return json(data);
		},
	});
	try {
		await openFieldService(shell, doc);
		tickElena(doc, win);
		const select = doc.querySelector('select[aria-label="Filter field-service reports by group"]');
		select.value = '1';
		select.dispatchEvent(new win.Event('change', { bubbles: true }));
		const cards = () => doc.querySelectorAll('.clm-ops-list .clm-ops-card:not([hidden])');
		assert.equal(cards().length, 1);
		assert.match(doc.querySelector('.clm-ops-sticky-bar').textContent, /1 unsaved change/);

		const gets = () => requests.filter((r) => r.method === 'GET' && r.route === 'field-service').length;
		const refresh = async () => {
			const before = gets();
			doc.querySelector('#clm-admin-refresh').click();
			await waitFor(() => gets() === before + 1 && cards().length === 1 && !doc.querySelector('.clm-ops-list [data-clm-loading]'), 'the month read again');
			for (let i = 0; i < 5; i += 1) await flush();
		};
		await refresh();
		// Not asked (the reload keeps changes), so the hidden card's typing must still be there.
		assert.equal(openModal(doc), null);
		assert.match(doc.querySelector('.clm-ops-sticky-bar').textContent, /1 unsaved change/);
		assert.equal(dispatchBeforeUnload(win), true);
		// Shown again, the card has it.
		select.value = '2';
		select.dispatchEvent(new win.Event('change', { bubbles: true }));
		const elena = [...cards()].find((c) => c.textContent.includes('Elena Park'));
		assert.equal(elena.querySelector('input[type="checkbox"]').checked, true);

		// Hidden again, and her report is saved from somewhere else meanwhile: what was typed
		// over the old one is not kept to be saved over the new one.
		select.value = '1';
		select.dispatchEvent(new win.Event('change', { bubbles: true }));
		assert.match(doc.querySelector('.clm-ops-sticky-bar').textContent, /1 unsaved change/);
		changedElsewhere = true;
		await refresh();
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		assert.equal(dispatchBeforeUnload(win), false);
		assert.equal(requests.some((r) => r.method === 'PUT'), false);
	} finally {
		shell.unmount();
	}
});

test('an error a section withdraws takes its note by the bottom bar with it', async (t) => {
	const { doc, shell, requests } = await mountShell(t);
	try {
		await openFieldService(shell, doc);
		const toast = () => doc.querySelector('#clm-app-toast');
		const save = findButton(doc.querySelector('.clm-ops-list'), 'Save reports');
		save.click();
		findButton(doc.querySelector('.clm-ops-list'), 'Confirm save').click();
		await waitFor(() => toast() && !toast().hidden, 'the error note');
		assert.match(toast().textContent, /Nothing to save: no report was changed\./);
		const gets = () => requests.filter((r) => r.method === 'GET' && r.route === 'field-service').length;
		const before = gets();
		findButton(doc, 'Next').click();
		await waitFor(() => gets() === before + 1 && doc.querySelectorAll('.clm-ops-list .clm-ops-card').length === 2, 'the next month');
		assert.equal(doc.querySelector('.clm-ops-error').hidden, true);
		assert.equal(toast().hidden, true, 'the note does not go on saying an error the section no longer has');
	} finally {
		shell.unmount();
	}
});

test('Field Service unsaved-changes modal restores focus on Stay, Escape, backdrop click, and save failure, and keeps valid focus after Discard and Save', async (t) => {
	let putShouldFail = false;
	const { doc, win, shell } = await mountShell(t, {
		fieldServicePut: (body) => {
			if (putShouldFail) return json({ code: 'clm_server_error', message: 'Save failed on server.' }, 500);
			return json({ saved: body.reports.length, cleared: 0 });
		},
	});
	try {
		await openFieldService(shell, doc);
		tickElena(doc, win);
		const prevBtn = findButton(doc, 'Previous');
		assert.ok(prevBtn, 'Previous button exists');

		const openFrom = (btn) => {
			btn.focus();
			assert.equal(doc.activeElement, btn);
			btn.click();
			const modal = openModal(doc);
			assert.ok(modal, 'unsaved-changes modal opens');
			assert.equal(doc.activeElement, findButton(modal, 'Stay here'), 'initial focus lands on Stay here');
			return modal;
		};

		// Stay button restores focus to the triggering button.
		let modal = openFrom(prevBtn);
		findButton(modal, 'Stay here').click();
		assert.equal(openModal(doc), null);
		assert.equal(doc.activeElement, prevBtn, 'Stay here restores focus to opener');

		// Escape restores focus to the triggering button.
		openFrom(prevBtn);
		doc.dispatchEvent(new win.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
		assert.equal(openModal(doc), null);
		assert.equal(doc.activeElement, prevBtn, 'Escape restores focus to opener');

		// Backdrop click restores focus to the triggering button.
		modal = openFrom(prevBtn);
		modal.closest('.clm-ops-dialog-overlay').click();
		assert.equal(openModal(doc), null);
		assert.equal(doc.activeElement, prevBtn, 'backdrop click restores focus to opener');

		// Save failure restores focus to the triggering button.
		putShouldFail = true;
		modal = openFrom(prevBtn);
		findButton(modal, 'Save and continue').click();
		await waitFor(() => openModal(doc) === null, 'modal closes after save error');
		assert.equal(doc.activeElement, prevBtn, 'save failure restores focus to opener');

		// Shell dismiss event closes without stealing focus from a newly focused shell control.
		modal = openFrom(prevBtn);
		const inboxBtn = doc.getElementById('clm-admin-inbox-btn');
		inboxBtn.focus();
		modal.closest('.clm-ops-dialog-overlay').dispatchEvent(new win.CustomEvent('clm-ops-dialog-dismiss'));
		assert.equal(openModal(doc), null);
		assert.equal(doc.activeElement, inboxBtn, 'clm-ops-dialog-dismiss does not steal focus back to opener');

		// Discard transitions to October and leaves focus on a valid connected control (not body).
		modal = openFrom(prevBtn);
		findButton(modal, 'Discard changes').click();
		await waitFor(() => doc.querySelector('.clm-ops-period').textContent === 'October 2026', 'stepped to October after discard');
		assert.ok(doc.activeElement && doc.activeElement !== doc.body && doc.activeElement.isConnected, 'focus stays valid after discard');

		// Save transitions to November and leaves focus on a valid connected control (not body).
		await waitFor(() => doc.querySelectorAll('.clm-ops-list .clm-ops-card').length === 2, 'October cards');
		tickElena(doc, win);
		putShouldFail = false;
		const nextBtn = findButton(doc, 'Next');
		modal = openFrom(nextBtn);
		findButton(modal, 'Save and continue').click();
		await waitFor(() => doc.querySelector('.clm-ops-period').textContent === 'November 2026', 'stepped to November after save');
		assert.ok(doc.activeElement && doc.activeElement !== doc.body && doc.activeElement.isConnected, 'focus stays valid after save');
	} finally {
		shell.unmount();
	}
});

test('Meeting Attendance unsaved-changes modal restores focus on Stay, Escape, backdrop click, and save failure, and keeps valid focus after Discard and Save', async (t) => {
	let putShouldFail = false;
	const { doc, win, shell, requests } = await mountShell(t, {
		attendancePut: (body) => {
			if (putShouldFail) return json({ code: 'clm_server_error', message: 'Save failed on server.' }, 500);
			return json({ saved: body.meetings.length });
		},
	});
	const gets = () => requests.filter((r) => r.method === 'GET' && r.route === 'attendance').length;
	try {
		await openAttendance(shell, doc);
		typeAttendance(doc, win, '112');
		const recordRoot = () => doc.querySelector('.clm-ops-attendance-record');
		const initialPeriod = recordRoot().querySelector('.clm-ops-period').textContent;
		const prevBtn = findButton(recordRoot(), 'Previous');
		assert.ok(prevBtn, 'Attendance Previous button exists');

		const openFrom = (btn) => {
			btn.focus();
			assert.equal(doc.activeElement, btn);
			btn.click();
			const modal = openModal(doc);
			assert.ok(modal, 'unsaved-changes modal opens');
			assert.equal(doc.activeElement, findButton(modal, 'Stay here'), 'initial focus lands on Stay here');
			return modal;
		};

		// Stay button restores focus to the triggering button.
		let modal = openFrom(prevBtn);
		findButton(modal, 'Stay here').click();
		assert.equal(openModal(doc), null);
		assert.equal(doc.activeElement, prevBtn, 'Stay here restores focus to opener');

		// Escape restores focus to the triggering button.
		openFrom(prevBtn);
		doc.dispatchEvent(new win.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
		assert.equal(openModal(doc), null);
		assert.equal(doc.activeElement, prevBtn, 'Escape restores focus to opener');

		// Backdrop click restores focus to the triggering button.
		modal = openFrom(prevBtn);
		modal.closest('.clm-ops-dialog-overlay').click();
		assert.equal(openModal(doc), null);
		assert.equal(doc.activeElement, prevBtn, 'backdrop click restores focus to opener');

		// Save failure restores focus to the triggering button.
		putShouldFail = true;
		modal = openFrom(prevBtn);
		findButton(modal, 'Save and continue').click();
		await waitFor(() => openModal(doc) === null, 'modal closes after attendance save error');
		assert.equal(doc.activeElement, prevBtn, 'save failure restores focus to opener');

		// Discard transitions to the previous month and leaves focus on a valid connected control (not body).
		const getsBeforeDiscard = gets();
		modal = openFrom(prevBtn);
		findButton(modal, 'Discard changes').click();
		await waitFor(
			() => gets() === getsBeforeDiscard + 1
				&& recordRoot().querySelector('.clm-ops-period').textContent !== initialPeriod
				&& doc.querySelectorAll('.clm-ops-attendance-record .clm-ops-card').length === 2,
			'stepped to previous month after discard'
		);
		assert.ok(doc.activeElement && doc.activeElement !== doc.body && doc.activeElement.isConnected, 'focus stays valid after discard');

		// Save transitions back to the initial month and leaves focus on a valid connected control (not body).
		typeAttendance(doc, win, '108');
		putShouldFail = false;
		const getsBeforeSave = gets();
		const nextBtn = findButton(recordRoot(), 'Next');
		modal = openFrom(nextBtn);
		findButton(modal, 'Save and continue').click();
		await waitFor(
			() => gets() === getsBeforeSave + 1
				&& recordRoot().querySelector('.clm-ops-period').textContent === initialPeriod
				&& doc.querySelectorAll('.clm-ops-attendance-record .clm-ops-card').length === 2,
			'stepped to next month after save'
		);
		assert.ok(doc.activeElement && doc.activeElement !== doc.body && doc.activeElement.isConnected, 'focus stays valid after save');
	} finally {
		shell.unmount();
	}
});

test('Field Service sticky bar retains focus during in-flight save, blocks busy activation, restores focus, and announces discard', async (t) => {
	let resolvePut = null;
	const { doc, win, shell, requests } = await mountShell(t, {
		includeToast: true,
		fieldServicePut: (body) => new Promise((resolve) => {
			resolvePut = () => resolve(json({ saved: body.reports.length, cleared: 0 }));
		}),
	});
	try {
		await openFieldService(shell, doc);
		const elenaCheckbox = [...doc.querySelectorAll('.clm-ops-list .clm-ops-card')]
			.find((c) => c.textContent.includes('Elena Park'))
			.querySelector('input[type="checkbox"]');
		elenaCheckbox.focus();
		elenaCheckbox.checked = true;
		elenaCheckbox.dispatchEvent(new win.Event('change', { bubbles: true }));

		const bar = doc.querySelector('.clm-ops-sticky-bar');
		const saveBtn = bar.querySelector('.clm-ops-sticky-save');
		const discardBtn = bar.querySelector('.clm-ops-sticky-discard');
		assert.ok(saveBtn && discardBtn, 'sticky bar buttons mounted');

		// Confirm Save with focus on Save button.
		saveBtn.focus();
		assert.equal(doc.activeElement, saveBtn);
		saveBtn.click();
		saveBtn.click();
		await waitFor(() => typeof resolvePut === 'function', 'PUT /field-service in flight');

		// While busy, buttons remain focusable with aria-disabled and aria-busy instead of native disabled.
		assert.equal(saveBtn.disabled, false, 'saveBtn must not use native disabled while busy');
		assert.equal(discardBtn.disabled, false, 'discardBtn must not use native disabled while busy');
		assert.equal(saveBtn.getAttribute('aria-disabled'), 'true');
		assert.equal(saveBtn.getAttribute('aria-busy'), 'true');
		assert.equal(discardBtn.getAttribute('aria-disabled'), 'true');
		assert.equal(discardBtn.getAttribute('aria-busy'), 'true');
		assert.equal(doc.activeElement, saveBtn, 'focus remains on saveBtn during in-flight save');

		// Clicks and keyboard activations while busy are ignored and do not arm or duplicate requests.
		const putsWhileBusy = requests.filter((r) => r.method === 'PUT' && r.route === 'field-service').length;
		saveBtn.click();
		discardBtn.click();
		const enterEv = new win.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
		saveBtn.dispatchEvent(enterEv);
		assert.equal(enterEv.defaultPrevented, true, 'Enter is prevented while busy');
		const spaceEv = new win.KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true });
		discardBtn.dispatchEvent(spaceEv);
		assert.equal(spaceEv.defaultPrevented, true, 'Space is prevented while busy');
		assert.equal(saveBtn.classList.contains('clm-ops-confirm-armed'), false);
		assert.equal(discardBtn.classList.contains('clm-ops-confirm-armed'), false);
		assert.equal(requests.filter((r) => r.method === 'PUT' && r.route === 'field-service').length, putsWhileBusy);

		// Resolve save: bar detaches and reload completes without dropping focus to document.body.
		const getsBefore = requests.filter((r) => r.method === 'GET' && r.route === 'field-service').length;
		resolvePut();
		await waitFor(
			() => doc.querySelector('.clm-ops-sticky-bar') === null
				&& requests.filter((r) => r.method === 'GET' && r.route === 'field-service').length === getsBefore + 1
				&& doc.querySelectorAll('.clm-ops-list .clm-ops-card').length === 2,
			'field service save and reload complete'
		);
		assert.ok(doc.activeElement && doc.activeElement !== doc.body && doc.activeElement.isConnected, 'focus stays valid after save reload');
		assert.equal(doc.activeElement, doc.querySelector('.clm-ops-heading'), 'focus falls back to section heading after card reload');
		assert.equal(doc.activeElement.getAttribute('tabindex'), '-1');

		// Discard restores focus to last focused connected control and announces via polite live region.
		const davidStudies = [...doc.querySelectorAll('.clm-ops-list .clm-ops-card')]
			.find((c) => c.textContent.includes('David Morales'))
			.querySelector('input[inputmode="numeric"]');
		davidStudies.focus();
		davidStudies.value = '4';
		davidStudies.dispatchEvent(new win.Event('input', { bubbles: true }));
		const discard2 = doc.querySelector('.clm-ops-sticky-discard');
		discard2.focus();
		discard2.click();
		discard2.click();
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null, 'sticky bar detaches on discard');
		assert.equal(doc.activeElement, davidStudies, 'focus returns to last focused connected input on discard');
		const toast = doc.querySelector('#clm-app-toast');
		assert.ok(toast && !toast.hidden, 'polite status toast is visible after discard');
		assert.equal(toast.getAttribute('role'), 'status');
		assert.equal(toast.getAttribute('aria-live'), 'polite');
		assert.match(toast.textContent, /Unsaved changes discarded\./);

		// When the previously focused input was detached (filtered out), Discard falls back to section heading.
		const elenaCheckbox2 = [...doc.querySelectorAll('.clm-ops-list .clm-ops-card')]
			.find((c) => c.textContent.includes('Elena Park'))
			.querySelector('input[type="checkbox"]');
		elenaCheckbox2.focus();
		elenaCheckbox2.checked = true;
		elenaCheckbox2.dispatchEvent(new win.Event('change', { bubbles: true }));
		const groupSelect = doc.querySelector('select[aria-label="Filter field-service reports by group"]');
		groupSelect.value = '1';
		groupSelect.dispatchEvent(new win.Event('change', { bubbles: true }));
		assert.notEqual(elenaCheckbox2.closest('[hidden]'), null, 'filtered-out input is hidden');
		const discard3 = doc.querySelector('.clm-ops-sticky-discard');
		discard3.focus();
		discard3.click();
		discard3.click();
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		assert.equal(doc.activeElement, doc.querySelector('.clm-ops-heading'), 'falls back to section heading when tracked input is detached');
		assert.equal(doc.activeElement.getAttribute('tabindex'), '-1');
	} finally {
		shell.unmount();
	}
});

test('Meeting Attendance sticky bar retains focus during save, restores focus on save/discard, and announces discard', async (t) => {
	let resolvePut = null;
	const { doc, win, shell, requests } = await mountShell(t, {
		includeToast: true,
		attendancePut: (body) => new Promise((resolve) => {
			resolvePut = () => resolve(json({ saved: body.meetings.length }));
		}),
	});
	try {
		await openAttendance(shell, doc);
		const input = attendanceCount(doc);
		input.focus();
		input.value = '104';
		input.dispatchEvent(new win.Event('input', { bubbles: true }));

		const bar = doc.querySelector('.clm-ops-sticky-bar');
		const saveBtn = bar.querySelector('.clm-ops-sticky-save');
		const discardBtn = bar.querySelector('.clm-ops-sticky-discard');

		saveBtn.focus();
		saveBtn.click();
		saveBtn.click();
		await waitFor(() => typeof resolvePut === 'function', 'PUT /attendance in flight');

		assert.equal(saveBtn.disabled, false);
		assert.equal(discardBtn.disabled, false);
		assert.equal(saveBtn.getAttribute('aria-disabled'), 'true');
		assert.equal(saveBtn.getAttribute('aria-busy'), 'true');
		assert.equal(discardBtn.getAttribute('aria-disabled'), 'true');
		assert.equal(discardBtn.getAttribute('aria-busy'), 'true');
		assert.equal(doc.activeElement, saveBtn, 'focus remains on saveBtn during attendance save');

		// Busy keyboard/click events are blocked.
		const putsWhileBusy = requests.filter((r) => r.method === 'PUT' && r.route === 'attendance').length;
		saveBtn.click();
		const enterEv = new win.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
		saveBtn.dispatchEvent(enterEv);
		assert.equal(enterEv.defaultPrevented, true);
		assert.equal(requests.filter((r) => r.method === 'PUT' && r.route === 'attendance').length, putsWhileBusy);

		// Resolve save: bar detaches and focus stays valid (never document.body).
		const getsBefore = requests.filter((r) => r.method === 'GET' && r.route === 'attendance').length;
		resolvePut();
		await waitFor(
			() => doc.querySelector('.clm-ops-sticky-bar') === null
				&& requests.filter((r) => r.method === 'GET' && r.route === 'attendance').length === getsBefore + 1
				&& doc.querySelectorAll('.clm-ops-attendance-record .clm-ops-card').length === 2,
			'attendance save and reload complete'
		);
		assert.ok(doc.activeElement && doc.activeElement !== doc.body && doc.activeElement.isConnected, 'focus stays valid after attendance save');
		assert.equal(doc.activeElement, doc.querySelector('.clm-ops-heading'));
		assert.equal(doc.activeElement.getAttribute('tabindex'), '-1');

		// Discard restores focus to last focused attendance input and announces via polite live region.
		const input2 = attendanceCount(doc);
		input2.focus();
		input2.value = '120';
		input2.dispatchEvent(new win.Event('input', { bubbles: true }));
		const discard2 = doc.querySelector('.clm-ops-sticky-discard');
		discard2.focus();
		discard2.click();
		discard2.click();
		assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null);
		assert.equal(doc.activeElement, input2, 'focus returns to attendance input on discard');
		const toast = doc.querySelector('#clm-app-toast');
		assert.ok(toast && !toast.hidden, 'polite status toast is visible after attendance discard');
		assert.equal(toast.getAttribute('role'), 'status');
		assert.equal(toast.getAttribute('aria-live'), 'polite');
		assert.match(toast.textContent, /Unsaved changes discarded\./);
	} finally {
		shell.unmount();
	}
});

test('Save and Discard work again when the bar left the page during a Refresh', async (t) => {
	let elenaSent = false;
	const { doc, win, shell, requests } = await mountShell(t, {
		fieldServiceGet: () => {
			const data = sampleFieldService();
			if (elenaSent) Object.assign(data.reports[1], { id: 'r-2', ministry: true, bibleStudies: 2 });
			return json(data);
		},
	});
	try {
		await openFieldService(shell, doc);
		tickElena(doc, win);
		assert.ok(doc.querySelector('.clm-ops-sticky-bar'));

		// Her report was sent from somewhere else, so the Refresh drops the typing and the bar with it.
		elenaSent = true;
		doc.querySelector('#clm-admin-refresh').click();
		await waitFor(() => doc.querySelector('.clm-ops-sticky-bar') === null, 'the bar to leave the page');
		await waitFor(() => doc.querySelectorAll('.clm-ops-list .clm-ops-card').length === 2, 'the cards read again');
		await waitFor(() => !doc.querySelector('#clm-admin-refresh').disabled, 'the Refresh to end');

		const davidStudies = [...doc.querySelectorAll('.clm-ops-list .clm-ops-card')]
			.find((c) => c.textContent.includes('David Morales'))
			.querySelector('input[inputmode="numeric"]');
		davidStudies.value = '4';
		davidStudies.dispatchEvent(new win.Event('input', { bubbles: true }));
		const saveBtn = doc.querySelector('.clm-ops-sticky-save');
		assert.equal(saveBtn.disabled, false, 'Save is not left disabled');
		assert.equal(doc.querySelector('.clm-ops-sticky-discard').disabled, false, 'Discard is not left disabled');
		saveBtn.click();
		saveBtn.click();
		await waitFor(() => requests.some((r) => r.method === 'PUT' && r.route === 'field-service'), 'the save to be sent');
	} finally {
		shell.unmount();
	}
});

test('syncBottomNavHeightVar measures #clm-admin-nav instead of a hidden participant .clm-bottom-nav', async (t) => {
	const { doc, win, shell } = await mountShell(t);
	try {
		// Insert a hidden participant panel with a .clm-bottom-nav before #clm-admin-panel, matching participant-web-app.php.
		const participantPanel = doc.createElement('section');
		participantPanel.id = 'clm-connected-panel';
		participantPanel.hidden = true;
		const participantNav = doc.createElement('nav');
		participantNav.className = 'clm-app-nav clm-bottom-nav';
		Object.defineProperty(participantNav, 'offsetHeight', { configurable: true, value: 0 });
		participantPanel.appendChild(participantNav);
		const adminPanel = doc.getElementById('clm-admin-panel');
		adminPanel.parentNode.insertBefore(participantPanel, adminPanel);

		const adminNav = doc.getElementById('clm-admin-nav');
		Object.defineProperty(adminNav, 'offsetHeight', { configurable: true, value: 68 });

		await openFieldService(shell, doc);
		tickElena(doc, win);
		assert.ok(doc.querySelector('.clm-ops-sticky-bar'), 'sticky bar mounted');
		assert.equal(
			doc.documentElement.style.getPropertyValue('--clm-bottom-nav-height'),
			'68px',
			'sets --clm-bottom-nav-height from visible #clm-admin-nav'
		);

		// Even if the hidden participant nav reports a non-zero height, its [hidden] ancestor disqualifies it.
		Object.defineProperty(participantNav, 'offsetHeight', { configurable: true, value: 99 });
		Object.defineProperty(adminNav, 'offsetHeight', { configurable: true, value: 72 });
		const davidStudies = [...doc.querySelectorAll('.clm-ops-list .clm-ops-card')]
			.find((c) => c.textContent.includes('David Morales'))
			.querySelector('input[inputmode="numeric"]');
		davidStudies.value = '5';
		davidStudies.dispatchEvent(new win.Event('input', { bubbles: true }));
		assert.equal(
			doc.documentElement.style.getPropertyValue('--clm-bottom-nav-height'),
			'72px',
			'ignores .clm-bottom-nav inside a [hidden] ancestor'
		);
	} finally {
		shell.unmount();
	}
});
