import test from 'node:test';
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const origin = 'https://clm.example.test';
const deviceId = '66666666-6666-4666-8666-666666666666';

const attendanceGraphFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-attendance-graphs-v1.json', import.meta.url), 'utf8'));
const attendanceEntryFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-attendance-entry-v1.json', import.meta.url), 'utf8'));
const inboxFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-inbox-v1.json', import.meta.url), 'utf8'));

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function deferred() {
	let resolve;
	let reject;
	const promise = new Promise((res, rej) => {
		resolve = res;
		reject = rej;
	});
	return { promise, resolve, reject };
}

async function waitFor(predicate, label, timeoutMs = 20_000) {
	const deadline = Date.now() + timeoutMs;
	while (Date.now() < deadline) {
		if (predicate()) return;
		await new Promise((resolve) => setTimeout(resolve, 10));
	}
	throw new Error(`Timed out waiting for ${label}.`);
}

function useGlobals(map) {
	const prior = new Map();
	for (const [key, value] of Object.entries(map)) {
		prior.set(key, Object.getOwnPropertyDescriptor(globalThis, key));
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	return () => {
		for (const [key, descriptor] of prior.entries()) {
			if (descriptor) Object.defineProperty(globalThis, key, descriptor);
			else delete globalThis[key];
		}
	};
}

async function loadAdmin(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-topbar-refresh-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const [admin, ops] = await Promise.all([
		import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href),
		import(pathToFileURL(join(directory, 'admin-ops')).href),
	]);
	return { admin, ops };
}

function inlineRefreshButtons(root) {
	return [...root.querySelectorAll('.clm-ops-toolbar button, .clm-ops-graph-toolbar button')]
		.filter((button) => button.textContent.trim() === 'Refresh');
}

function buttonNamed(root, label) {
	return [...root.querySelectorAll('button')].find((button) => button.textContent.trim() === label);
}

const ALL_OPS_SCOPES = [
	'schedule:read',
	'assignments:self',
	'public-talks:candidates',
	'public-talks:swap',
	'field-service:read',
	'field-service:write',
	'attendance:read',
	'attendance:write',
	'participants:read',
	'participants:write',
	'emergency:read',
];

/**
 * A refresh in place says what it read without a note, and the top bar shows when: the
 * words go to the page (here, as the shell runs without the page's announcer).
 */
function saidUpdated(harness, text) {
	const last = harness.messages.at(-1);
	return last?.text === text && last.kind === 'success' && / \u00b7 Updated /.test(harness.statusEl.textContent);
}

/** The note that the section shows what was loaded earlier: a warning, which stays until dismissed. */
function saidShowingEarlier(harness) {
	const last = harness.messages.at(-1);
	const toast = harness.dom.window.document.querySelector('#clm-app-toast');
	return last?.kind === 'warning'
		&& /shows what was loaded earlier\. Changes need a connection\.$/.test(last.text)
		&& toast?.hidden === false
		&& toast.querySelector('.clm-app-toast-text').textContent === last.text
		&& toast.querySelector('.clm-app-toast-dismiss').hidden === false;
}

async function mountAdminHarness(t, { scopes = ALL_OPS_SCOPES, answer = () => undefined } = {}) {
	const { admin, ops } = await loadAdmin(t);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell clm-app-shell">
		<section id="clm-admin-panel" hidden>
			<header>
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h1 id="clm-admin-title"></h1>
				<p id="clm-admin-status" role="status" aria-live="polite"></p>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" type="button" aria-label="Refresh section"></button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button">Disconnect</button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });

	const calls = [];
	const busyLog = [];
	const messages = [];
	const open = countRequests(t);

	const restore = useGlobals({
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Element: dom.window.Element,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		MutationObserver: dom.window.MutationObserver,
		navigator: { onLine: true, share: async () => {}, canShare: () => true, clipboard: { writeText: async () => {} } },
		fetch: open.counted(async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const method = options.method || 'GET';
			const query = Object.fromEntries(parsed.searchParams.entries());
			const body = options.body ? JSON.parse(String(options.body)) : null;
			calls.push({ route, method, query, body });
			const special = await answer({ route, method, query, body });
			if (special !== undefined) return special;
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: { participantId: 'p-1', displayName: 'Ruth Moyo' },
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'inbox') return json(inboxFixture);
			if (route === 'reports') return json({ people: [] });
			if (route === 'assignments') {
				return json({
					from: '2026-11-01',
					to: '2027-02-01',
					overview: {
						contractVersion: 1,
						generatedAt: '2026-11-15T08:00:00Z',
						from: '2026-11-01',
						to: '2027-02-01',
						today: '2026-11-15',
						weekStart: '2026-11-09',
						weekEnd: '2026-11-15',
						timezone: 'UTC',
						revision: 'a'.repeat(64),
						counts: { today: 0, thisWeek: 0, upcoming: 0 },
						items: [],
					},
				});
			}
			return json({ code: 'rest_no_route', message: 'Not here.' }, 404);
		}),
	});

	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	let session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};

	const rootEl = dom.window.document.querySelector('.clm-participant-shell');
	const shell = await admin.mountAdminShell({
		root: rootEl,
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		getSession: () => session,
		setSession: (next) => {
			session = next;
		},
		setBusy: (busy) => {
			busyLog.push(busy);
			rootEl.setAttribute('aria-busy', busy ? 'true' : 'false');
		},
		helpers: {
			element: (tag, className, text) => {
				const node = dom.window.document.createElement(tag);
				if (className) node.className = className;
				if (text !== undefined) node.textContent = text;
				return node;
			},
			showMessage: (text, kind) => messages.push({ text, kind }),
		},
	});

	t.after(async () => {
		try {
			shell.unmount();
			await open.ended();
		} finally {
			restore();
			dom.window.close();
		}
	});

	const gets = (route) => calls.filter((c) => c.method === 'GET' && c.route === route);
	// The Overview reads the schedule as well, once it is up. Asked for after a test has begun to
	// count, that read would pass for one of the section the test opened.
	await waitFor(() => gets('schedule').length === 1, 'the schedule asked for by the Overview');

	return {
		dom,
		shell,
		ops,
		calls,
		busyLog,
		messages,
		content: dom.window.document.querySelector('#clm-admin-content'),
		statusEl: dom.window.document.querySelector('#clm-admin-status'),
		refreshBtn: dom.window.document.querySelector('#clm-admin-refresh'),
		rootEl,
		gets,
		/** Nothing is on its way to WordPress any more. */
		ended: () => open.ended(),
	};
}

test('Field service: no inline Refresh button; topbar refresh preserves month, group filter, status filter, unsaved edits, spins icon, and updates #clm-admin-status', async (t) => {
	let version = 1;
	const harness = await mountAdminHarness(t, {
		answer: ({ route, method, query }) => {
			if (route === 'field-service' && method === 'GET') {
				const month = Number(query.month || 12);
				const year = Number(query.year || 2026);
				return json({
					month,
					year,
					groups: [
						{ id: 1, label: 'Group 1 — North' },
						{ id: 2, label: 'Group 2 — South' },
					],
					reports: [
						{
							id: null,
							participantId: 'p-hannah',
							groupId: 1,
							participant: { firstName: 'Hannah', lastName: 'Miller' },
							ministry: false,
							bibleStudies: 0,
							hours: null,
							pioneerAux: false,
							remarks: '',
							pioneerStatus: 'none',
							participantActive: true,
							canEdit: true,
						},
						{
							id: 'r-daniel',
							participantId: 'p-daniel',
							groupId: 1,
							participant: { firstName: 'Daniel', lastName: 'Rivera' },
							ministry: true,
							bibleStudies: version,
							hours: null,
							pioneerAux: false,
							remarks: '',
							pioneerStatus: 'none',
							participantActive: true,
							canEdit: true,
						},
						{
							id: null,
							participantId: 'p-claire',
							groupId: 2,
							participant: { firstName: 'Claire', lastName: 'Adams' },
							ministry: false,
							bibleStudies: 0,
							hours: null,
							pioneerAux: false,
							remarks: '',
							pioneerStatus: 'none',
							participantActive: true,
							canEdit: true,
						},
					],
				});
			}
			return undefined;
		},
	});

	await harness.shell.showTab('ops:field-service');
	assert.equal(inlineRefreshButtons(harness.content).length, 0, 'zero inline Refresh buttons in Field service');

	// Step to November 2026, select Group 1, filter to Missing, and enter unsaved draft studies for Hannah.
	const initialReads = harness.gets('field-service').length;
	buttonNamed(harness.content, 'Previous').click();
	await waitFor(
		() => harness.gets('field-service').length === initialReads + 1
			&& harness.content.querySelector('.clm-ops-period')?.textContent === 'November 2026'
			&& harness.content.querySelector('.clm-ops-list .clm-ops-card input[type="text"]') !== null,
		'November 2026 loaded'
	);

	const groupSelect = harness.content.querySelector('select[aria-label="Filter field-service reports by group"]');
	groupSelect.value = '1';
	groupSelect.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));

	const missingBtn = [...harness.content.querySelectorAll('[aria-label="Field-service report status filter"] button')]
		.find((b) => b.textContent.startsWith('Missing'));
	missingBtn.click();

	const hannahStudies = [...harness.content.querySelectorAll('.clm-ops-list .clm-ops-card input[type="text"]')][1];
	hannahStudies.value = '3';
	hannahStudies.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));

	const readsBefore = harness.gets('field-service').length;
	harness.busyLog.length = 0;
	version = 2;

	harness.refreshBtn.click();
	await waitFor(() => harness.gets('field-service').length === readsBefore + 1, 'in-place Field service reload');
	await waitFor(() => saidUpdated(harness, 'November 2026 updated.'), '#clm-admin-status updated');

	assert.equal(harness.gets('field-service').at(-1).query.month, '11');
	assert.equal(harness.gets('field-service').at(-1).query.year, '2026');
	assert.equal(harness.content.querySelector('.clm-ops-period').textContent, 'November 2026');
	assert.equal(harness.content.querySelector('select[aria-label="Filter field-service reports by group"]').value, '1');
	const activeStatusBtn = [...harness.content.querySelectorAll('[aria-label="Field-service report status filter"] button')]
		.find((b) => b.getAttribute('aria-pressed') === 'true');
	assert.ok(activeStatusBtn.textContent.startsWith('Missing'), 'Missing status filter preserved');
	assert.equal([...harness.content.querySelectorAll('.clm-ops-list .clm-ops-card input[type="text"]')][1].value, '3', 'unsaved draft edits preserved');
	assert.deepEqual(harness.busyLog, [true, false], 'topbar busy spinner toggled');
	assert.equal(inlineRefreshButtons(harness.content).length, 0);
});

test('Directory: no inline Refresh button; topbar refresh preserves search text and group filter', async (t) => {
	let extraName = 'Initial';
	const harness = await mountAdminHarness(t, {
		answer: ({ route, method }) => {
			if (route === 'participants' && method === 'GET') {
				return json({
					groups: [
						{ id: 1, label: 'Group 1' },
						{ id: 2, label: 'Group 2' },
					],
					participants: [
						{ id: 'p-1', firstName: 'Alice', lastName: 'Miller', groupId: 1 },
						{ id: 'p-2', firstName: 'Bob', lastName: 'Miller', groupId: 2 },
						{ id: 'p-3', firstName: extraName, lastName: 'Miller', groupId: 2 },
					],
				});
			}
			return undefined;
		},
	});

	await harness.shell.showTab('ops:directory');
	assert.equal(inlineRefreshButtons(harness.content).length, 0, 'zero inline Refresh buttons in Directory');

	const search = harness.content.querySelector('input[aria-label="Search publishers"]');
	search.value = 'Miller';
	search.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));

	const groupFilter = harness.content.querySelector('select[aria-label="Filter by group"]');
	groupFilter.value = '2';
	groupFilter.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));

	const readsBefore = harness.gets('participants').length;
	extraName = 'Updated';
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('participants').length === readsBefore + 1, 'Directory reload');
	// The first load said the same words: these are the reload's once it is over.
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');
	await waitFor(() => saidUpdated(harness, 'Directory updated.'), 'Directory status update');

	assert.equal(harness.content.querySelector('input[aria-label="Search publishers"]').value, 'Miller');
	assert.equal(harness.content.querySelector('select[aria-label="Filter by group"]').value, '2');
	const visibleNames = Array.from(harness.content.querySelectorAll('.clm-ops-list .clm-ops-card:not([hidden]) .clm-ops-card-title')).map((el) => el.textContent);
	assert.ok(visibleNames.includes('Updated Miller'), 'fresh server data rendered');
	assert.ok(!visibleNames.includes('Alice Miller'), 'group filter still excludes Group 1');
});

test('Emergency: no inline Refresh button; topbar refresh preserves group filter and active Deletion requests sub-view', async (t) => {
	let requestCount = 1;
	const harness = await mountAdminHarness(t, {
		answer: ({ route, method }) => {
			if (route === 'emergency-families' && method === 'GET') {
				return json({
					canManageEmergency: true,
					groups: [
						{ id: 1, label: 'Group 1' },
						{ id: 2, label: 'Group 2' },
					],
					families: [
						{ id: 10, name: 'Miller Family', groupId: 1, memberCount: 2, hasRecord: true },
						{ id: 20, name: 'Rivera Family', groupId: 2, memberCount: 3, hasRecord: true },
					],
				});
			}
			if (route === 'emergency-deletion-requests' && method === 'GET') {
				return json({
					requests: Array.from({ length: requestCount }, (_, idx) => ({
						id: idx + 1,
						familyId: 20,
						groupId: 2,
						requestedAt: `2026-11-${15 + idx}T10:00:00Z`,
					})),
				});
			}
			return undefined;
		},
	});

	await harness.shell.showTab('ops:emergency');
	assert.equal(inlineRefreshButtons(harness.content).length, 0, 'zero inline Refresh buttons in Emergency');

	const groupSelect = harness.content.querySelector('select[aria-label="Filter families by group"]');
	groupSelect.value = '2';
	groupSelect.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));

	buttonNamed(harness.content, 'Deletion requests').click();
	await waitFor(() => harness.gets('emergency-deletion-requests').length === 1, 'initial deletion requests');

	requestCount = 2;
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('emergency-deletion-requests').length === 2, 'reloaded deletion requests');
	// The first load said the same words: these are the reload's once it is over.
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');
	await waitFor(() => saidUpdated(harness, 'Emergency updated.'), 'Emergency status update');

	assert.equal(harness.content.querySelector('select[aria-label="Filter families by group"]').value, '2');
	assert.ok(buttonNamed(harness.content, 'Deletion requests').classList.contains('clm-ops-primary'), 'stayed on Deletion requests sub-view');
	assert.equal(harness.content.querySelector('.clm-ops-list .clm-ops-card') ? harness.content.querySelectorAll('.clm-ops-list .clm-ops-card').length : 0, 2, 'fresh deletion request rendered');
	assert.equal(inlineRefreshButtons(harness.content).length, 0);
});

test('Attendance: no inline Refresh buttons; topbar refresh preserves Record month and Graph sub-views', async (t) => {
	const harness = await mountAdminHarness(t, {
		answer: ({ route, method, query }) => {
			if (route === 'attendance' && method === 'GET') {
				return json({
					month: Number(query.month),
					year: Number(query.year),
					meetings: [
						{ kind: 'midweek', weekStart: '2026-10-05', date: '2026-10-08', attendance: 85, skipped: false },
					],
				});
			}
			if (route === 'attendance/service-year' && method === 'GET') {
				return json(structuredClone(attendanceGraphFixture.serviceYear));
			}
			if (route === 'attendance/recent' && method === 'GET') {
				return json(structuredClone(attendanceGraphFixture.recent));
			}
			return undefined;
		},
	});

	await harness.shell.showTab('ops:attendance');
	assert.equal(inlineRefreshButtons(harness.content).length, 0, 'zero inline Refresh buttons in Attendance Record + Graph');

	// Step Record month back once, then refresh via topbar.
	buttonNamed(harness.content, 'Previous').click();
	await waitFor(() => harness.gets('attendance').length === 2, 'stepped month');
	const steppedPeriod = harness.content.querySelector('.clm-ops-period').textContent;

	harness.refreshBtn.click();
	await waitFor(() => harness.gets('attendance').length === 3, 'in-place Record reload');
	assert.equal(harness.content.querySelector('.clm-ops-period').textContent, steppedPeriod, 'Record month preserved');
	// The buttons on the page are off until a refresh is over.
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');

	// Switch to Graph -> Monthly averages, refresh via topbar.
	buttonNamed(harness.content, 'Graph').click();
	await waitFor(() => harness.gets('attendance/service-year').length === 1, 'initial Monthly averages');

	const recordCallsBefore = harness.gets('attendance').length;
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('attendance/service-year').length === 2, 'in-place Monthly averages reload');
	assert.equal(harness.gets('attendance').length, recordCallsBefore, 'did not reload hidden Record view');
	assert.equal(buttonNamed(harness.content, 'Graph').getAttribute('aria-pressed'), 'true', 'stayed on Graph view');
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');

	// Switch to Every meeting, refresh via topbar.
	buttonNamed(harness.content, 'Every meeting').click();
	await waitFor(() => harness.gets('attendance/recent').length === 1, 'initial Every meeting');
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('attendance/recent').length === 2, 'in-place Every meeting reload');
	assert.equal(buttonNamed(harness.content, 'Every meeting').getAttribute('aria-pressed'), 'true', 'stayed on Every meeting');
	assert.equal(inlineRefreshButtons(harness.content).length, 0);
});

test('Public talks: no inline Refresh buttons; topbar refresh preserves Schedule, Away talks (with filter), and Programme sub-views; Try again stays on error', async (t) => {
	let programmeFails = false;
	let awayDestination = 'North Congregation';
	const harness = await mountAdminHarness(t, {
		answer: ({ route, method }) => {
			if (route === 'schedule' && method === 'GET') {
				return json({
					from: '2026-11-01',
					to: '2027-01-30',
					today: '2026-11-15',
					publicTalks: [],
				});
			}
			if (route === 'public-talk-programme' && method === 'GET') {
				if (programmeFails) {
					return json({ code: 'server_error', message: 'Programme temporarily unavailable.' }, 500);
				}
				return json({
					awayTalks: [
						{ id: 'aw-1', date: '2026-10-01', speakerName: 'Past Speaker', talkNumber: 12, title: 'Past Talk', destination: awayDestination },
					],
					speakers: [],
					outlines: [],
					visitingSpeakers: [],
				});
			}
			return undefined;
		},
	});

	await harness.shell.showTab('ops:talk-details');
	assert.equal(inlineRefreshButtons(harness.content).length, 0, 'zero inline Refresh buttons in Public talks Schedule');

	// Refresh Schedule in place.
	const scheduleBefore = harness.gets('schedule').length;
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('schedule').length === scheduleBefore + 1, 'in-place Schedule reload');
	// The buttons on the page are off until a refresh is over.
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');

	// Switch to Away talks, select All filter, verify no inline Refresh, refresh in place.
	buttonNamed(harness.content, 'Away talks').click();
	await waitFor(() => harness.gets('public-talk-programme').length === 1, 'initial Away talks load');
	assert.equal(inlineRefreshButtons(harness.content).length, 0, 'zero inline Refresh buttons in Away talks');

	await waitFor(() => buttonNamed(harness.content, 'All') !== undefined, 'the away talks drawn');
	buttonNamed(harness.content, 'All').click();
	await waitFor(() => harness.content.textContent.includes('North Congregation'), 'All away talks shown');

	awayDestination = 'East Congregation';
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('public-talk-programme').length === 2, 'in-place Away talks reload');
	await waitFor(() => harness.content.textContent.includes('East Congregation'), 'updated away talk shown');
	assert.equal(buttonNamed(harness.content, 'Away talks').getAttribute('aria-pressed'), 'true', 'stayed on Away talks');
	assert.equal(buttonNamed(harness.content, 'All').getAttribute('aria-pressed'), 'true', 'kept All filter');
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');

	// Switch to Programme, refresh in place; also verify Try again button appears on error.
	buttonNamed(harness.content, 'Programme').click();
	programmeFails = true;
	harness.refreshBtn.click();
	await waitFor(() => buttonNamed(harness.content, 'Try again') !== undefined, 'Try again button preserved on error');
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');
	programmeFails = false;
	buttonNamed(harness.content, 'Try again').click();
	await waitFor(() => harness.gets('public-talk-programme').length === 4, 'Try again reloaded programme');
	assert.equal(buttonNamed(harness.content, 'Programme').getAttribute('aria-pressed'), 'true', 'stayed on Programme');
});

test('Publisher shell groupLeader mode preserves inline Refresh; Roster and My assignments omit inline Refresh when topbarRefresh is true', async (t) => {
	const { ops } = await loadAdmin(t);
	const dom = new JSDOM('<!doctype html><div id="a"></div><div id="b"></div><div id="c"></div>', { url: `${origin}/clm/app/` });
	const restore = useGlobals({
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		navigator: { onLine: true },
	});
	t.after(() => {
		restore();
		dom.window.close();
	});

	// 1. Group leader embedded in publisher shell (no topbarRefresh): keeps inline Refresh.
	const leaderContainer = dom.window.document.querySelector('#a');
	await ops.renderOpsSection('field-service', leaderContainer, {
		scopes: [],
		profile: null,
		groupLeader: true,
		canRead: () => true,
		canWrite: () => false,
		request: async () => ({ month: 11, year: 2026, groups: [{ id: 1, label: 'Group 1' }], reports: [] }),
	});
	assert.equal(inlineRefreshButtons(leaderContainer).length, 1, 'groupLeader retains inline Refresh');

	// 2. Roster with topbarRefresh: omits inline Refresh and registers reload.
	let rosterReload = null;
	let rosterCalls = 0;
	const rosterContainer = dom.window.document.querySelector('#b');
	await ops.renderOpsSection('roster', rosterContainer, {
		scopes: ['participants:read'],
		topbarRefresh: true,
		registerReload: (fn) => { rosterReload = fn; },
		request: async () => {
			rosterCalls += 1;
			return { groups: [{ id: 1, label: 'Group 1' }], participants: [] };
		},
	});
	assert.equal(inlineRefreshButtons(rosterContainer).length, 0, 'Roster omits inline Refresh under admin shell');
	assert.equal(typeof rosterReload, 'function');
	await rosterReload();
	assert.equal(rosterCalls, 2);

	// 3. My assignments with topbarRefresh: omits inline Refresh and registers reload.
	let assignmentsReload = null;
	const assignmentRequests = [];
	const assignmentsContainer = dom.window.document.querySelector('#c');
	await ops.renderOpsSection('my-assignments', assignmentsContainer, {
		scopes: ['assignments:self'],
		topbarRefresh: true,
		registerReload: (fn) => { assignmentsReload = fn; },
		request: async (method, path, options) => {
			assignmentRequests.push({ method, path, query: options && options.query ? options.query : null });
			return { overview: { contractVersion: 1, counts: { today: 0, restOfWeek: 0, upcoming: 0 }, items: [] } };
		},
	});
	assert.equal(inlineRefreshButtons(assignmentsContainer).length, 0, 'My assignments omits inline Refresh under admin shell');
	assert.equal(typeof assignmentsReload, 'function');
	await assignmentsReload();
	assert.equal(assignmentRequests.length, 2);
	const isoDay = /^\d{4}-\d{2}-\d{2}$/;
	for (const req of assignmentRequests) {
		assert.equal(req.method, 'GET');
		assert.equal(req.path, '/assignments');
		assert.deepEqual(Object.keys(req.query).sort(), ['compact', 'from', 'to']);
		assert.equal(req.query.compact, '1');
		assert.match(req.query.from, isoDay);
		assert.match(req.query.to, isoDay);
	}
});

test('In-place reload: ignores stale completion after opening Inbox, preserves offline snapshot on network outage, and falls back to full remount after initial load failure', async (t) => {
	let failNextParticipants = false;
	let heldParticipants = null;
	let initialFailFieldService = true;

	const harness = await mountAdminHarness(t, {
		answer: async ({ route, method }) => {
			if (route === 'participants' && method === 'GET') {
				if (heldParticipants) {
					const gate = heldParticipants;
					heldParticipants = null;
					await gate.promise;
				}
				if (failNextParticipants) {
					throw new TypeError('Failed to fetch');
				}
				return json({
					groups: [{ id: 1, label: 'Group 1' }],
					participants: [{ id: 'p-1', firstName: 'Hannah', lastName: 'Miller', groupId: 1 }],
				});
			}
			if (route === 'field-service' && method === 'GET') {
				if (initialFailFieldService) {
					return json({ code: 'server_error', message: 'Temporary outage.' }, 500);
				}
				return json({
					month: 11,
					year: 2026,
					groups: [{ id: 1, label: 'Group 1' }],
					reports: [
						{
							id: 'r-1',
							participantId: 'p-1',
							groupId: 1,
							participant: { firstName: 'Hannah', lastName: 'Miller' },
							ministry: true,
							bibleStudies: 1,
							hours: null,
							pioneerAux: false,
							remarks: '',
							pioneerStatus: 'none',
							participantActive: true,
							canEdit: true,
						},
					],
				});
			}
			return undefined;
		},
	});

	// 1. Offline snapshot preservation during in-place reload.
	await harness.shell.showTab('ops:directory');
	assert.ok(harness.content.textContent.includes('Hannah Miller'));

	failNextParticipants = true;
	harness.refreshBtn.click();
	await waitFor(() => saidShowingEarlier(harness), 'offline status announced');
	assert.ok(harness.content.textContent.includes('Hannah Miller'), 'previous Directory cards preserved on network outage');
	const visibleErrors = [...harness.content.querySelectorAll('.clm-ops-error')].filter((el) => !el.hidden && el.textContent);
	assert.equal(visibleErrors.length, 0, 'no error panel replaced earlier Directory list');
	failNextParticipants = false;

	// 2. Stale in-flight reload ignored when Inbox opens.
	heldParticipants = deferred();
	const release = heldParticipants;
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('participants').length === 3, 'in-flight Directory reload started');

	harness.dom.window.location.hash = '#inbox';
	harness.dom.window.dispatchEvent(new harness.dom.window.Event('hashchange'));
	await waitFor(() => harness.dom.window.document.querySelector('#clm-admin-title').textContent === 'Inbox', 'Inbox opened');
	const inboxStatus = harness.statusEl.textContent;
	release.resolve();
	await new Promise((resolve) => setTimeout(resolve, 40));
	assert.equal(harness.dom.window.document.querySelector('#clm-admin-title').textContent, 'Inbox');
	assert.equal(harness.statusEl.textContent, inboxStatus, 'late Directory reload did not overwrite Inbox status');

	// 3. Initial mount failure -> topbar refresh falls back to full remount and recovers cleanly.
	await harness.shell.showTab('ops:field-service');
	assert.ok(harness.content.textContent.includes('Reports unavailable.'), 'initial Field service mount failed');

	initialFailFieldService = false;
	harness.refreshBtn.click();
	await waitFor(() => harness.content.textContent.includes('Hannah Miller'), 'full remount recovered Field service');
});

const emptyProgramme = { awayTalks: [], speakers: [], outlines: [], visitingSpeakers: [] };

test('In-place reload offline keeps the deletion requests on screen, not the loading line', async (t) => {
	let offline = false;
	const harness = await mountAdminHarness(t, {
		answer: ({ route }) => {
			if (route === 'emergency-families') {
				return json({ canManageEmergency: true, groups: [{ id: 1, label: 'Group 1' }], families: [] });
			}
			if (route === 'emergency-deletion-requests') {
				if (offline) throw new TypeError('Failed to fetch');
				return json({ requests: [{ id: 1, familyId: null, groupId: 1, requestedAt: '2026-11-15' }] });
			}
			return undefined;
		},
	});

	await harness.shell.showTab('ops:emergency');
	buttonNamed(harness.content, 'Deletion requests').click();
	await waitFor(() => harness.content.textContent.includes('Requested 2026-11-15'), 'the request');

	// The families answer, then the connection drops before the requests do.
	offline = true;
	harness.refreshBtn.click();
	await waitFor(() => saidShowingEarlier(harness), 'offline status');
	assert.ok(harness.content.textContent.includes('Requested 2026-11-15'));
	assert.ok(!harness.content.textContent.includes('Loading'));
});

test('In-place reload: the views not on screen are read again when next shown', async (t) => {
	const harness = await mountAdminHarness(t, {
		answer: ({ route, query }) => {
			if (route === 'schedule') return json({ publicTalks: [] });
			if (route === 'public-talk-programme') return json(emptyProgramme);
			if (route === 'attendance') return json({ month: Number(query.month), year: Number(query.year), meetings: [{ kind: 'midweek', weekStart: '2026-10-05', date: '2026-10-08', attendance: 85 }] });
			if (route === 'attendance/service-year') return json(structuredClone(attendanceGraphFixture.serviceYear));
			if (route === 'attendance/recent') return json(structuredClone(attendanceGraphFixture.recent));
			return undefined;
		},
	});

	await harness.shell.showTab('ops:talk-details');
	buttonNamed(harness.content, 'Away talks').click();
	await waitFor(() => harness.gets('public-talk-programme').length === 1, 'away talks');
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('public-talk-programme').length === 2, 'away talks again');
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');
	const schedules = harness.gets('schedule').length;
	buttonNamed(harness.content, 'Schedule').click();
	await waitFor(() => harness.gets('schedule').length === schedules + 1, 'the schedule read again');
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('schedule').length === schedules + 2, 'the schedule refreshed');
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');
	buttonNamed(harness.content, 'Programme').click();
	await waitFor(() => harness.gets('public-talk-programme').length === 3, 'the programme read again');

	await harness.shell.showTab('ops:attendance');
	buttonNamed(harness.content, 'Graph').click();
	await waitFor(() => harness.gets('attendance/service-year').length === 1, 'averages');
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('attendance/service-year').length === 2, 'averages again');
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');
	buttonNamed(harness.content, 'Record').click();
	await waitFor(() => harness.gets('attendance').length === 2, 'the month read again');

	// Counts typed and not saved are not read over.
	await waitFor(() => harness.content.querySelector('.clm-ops-attendance-record input[type="text"]') !== null, 'the month drawn');
	buttonNamed(harness.content, 'Graph').click();
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('attendance/service-year').length === 3, 'averages a third time');
	await waitFor(() => !harness.refreshBtn.disabled, 'idle');
	const input = harness.content.querySelector('.clm-ops-attendance-record input[type="text"]');
	input.value = '90';
	input.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
	buttonNamed(harness.content, 'Record').click();
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(harness.gets('attendance').length, 2);
	assert.equal(input.value, '90');
});

test('In-place reload: the My report card is read again, and a connection ending meanwhile leaves nothing busy', async (t) => {
	let held = null;
	const harness = await mountAdminHarness(t, {
		answer: async ({ route }) => {
			if (route === 'field-service') {
				if (held) await held.promise;
				return json({ month: 11, year: 2026, groups: [], reports: [] });
			}
			return undefined;
		},
	});
	await harness.shell.showTab('ops:field-service');
	// A first read of the reports, the Overview's or the card's, may still be on its way: counted too
	// early, it would pass for the reload's.
	await waitFor(() => harness.gets('reports').length > 0, 'the My report card read');
	await harness.ended();
	const reads = harness.gets('reports').length;
	held = deferred();
	harness.refreshBtn.click();
	// Both requests are signed before they are sent, so either can reach the network first.
	await waitFor(() => harness.gets('field-service').length === 2 && harness.gets('reports').length === reads + 1, 'reload in flight');
	assert.equal(harness.busyLog.at(-1), true);
	harness.shell.unmount();
	held.resolve();
	await waitFor(() => harness.busyLog.at(-1) === false, 'no longer busy');
});

test('In-place reload: a value taken back after an offline refresh stays taken back', async (t) => {
	let offline = false;
	const harness = await mountAdminHarness(t, {
		answer: ({ route }) => {
			if (route !== 'field-service') return undefined;
			if (offline) throw new TypeError('Failed to fetch');
			return json({
				month: 11,
				year: 2026,
				groups: [],
				reports: [{ id: null, participantId: 'p-hannah', participant: { firstName: 'Hannah', lastName: 'Miller' }, canEdit: true, participantActive: true }],
			});
		},
	});
	await harness.shell.showTab('ops:field-service');
	const studies = () => harness.content.querySelector('.clm-ops-list .clm-ops-card input[type="text"]:not([inputmode="decimal"])');
	const studiesBefore = studies().value;
	const box = studies();
	box.value = '3';
	box.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
	offline = true;
	harness.refreshBtn.click();
	await waitFor(() => saidShowingEarlier(harness), 'offline status');
	assert.equal(studies().value, '3');
	studies().value = studiesBefore;
	studies().dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
	offline = false;
	harness.refreshBtn.click();
	await waitFor(() => saidUpdated(harness, 'November 2026 updated.'), 'updated');
	assert.equal(studies().value, studiesBefore);
});

test('A section kept from earlier still says what a later save did', async (t) => {
	let offline = false;
	const harness = await mountAdminHarness(t, {
		answer: ({ route, method, query }) => {
			if (route !== 'attendance') return undefined;
			if (method !== 'GET') return json({});
			if (offline) throw new TypeError('Failed to fetch');
			return json({ month: Number(query.month), year: Number(query.year), meetings: [{ kind: 'midweek', weekStart: '2026-10-05', date: '2026-10-08', attendance: 85 }] });
		},
	});
	await harness.shell.showTab('ops:attendance');
	offline = true;
	// The section chosen again while offline: the earlier one is put back.
	await harness.shell.showTab('ops:attendance');
	offline = false;
	const input = harness.content.querySelector('.clm-ops-attendance-record input[type="text"]');
	input.value = '90';
	buttonNamed(harness.content, 'Save attendance').click();
	buttonNamed(harness.content, 'Confirm save').click();
	await waitFor(() => harness.messages.some((m) => m.text === 'Attendance saved.'), 'the save said');
});

const ELDER_ACCESS = { canViewAttendance: true, canEditAttendance: true, attendanceEntry: null };
const ATTENDANT_ACCESS = attendanceEntryFixture.attendantProfile;
const NO_ACCESS = { canViewAttendance: false, canEditAttendance: false, attendanceEntry: null };

/** A Group Overseer's web app, without an attendance scope: what GET me says of the person decides. */
async function mountGroupOverseer(t, access) {
	const site = { access };
	const scopes = ['schedule:read', 'assignments:self'];
	const harness = await mountAdminHarness(t, {
		scopes,
		answer: async ({ route, method }) => {
			if (route === 'me') {
				await site.holdProfile;
				return json({
					deviceId, mode: 'admin', scopes, wpRole: 'clm_group_overseer', wpRoleLabel: 'Group Overseer', isAdministrator: false,
					participant: { participantId: 'p-1', displayName: 'Ruth Moyo' }, ...site.access,
				});
			}
			if (route !== 'attendance' || method !== 'GET') return undefined;
			if (site.access === NO_ACCESS) {
				await site.holdRefusal;
				return json({ code: 'forbidden', message: 'This device may not see attendance.' }, 403);
			}
			return json(structuredClone(site.access === ELDER_ACCESS ? attendanceEntryFixture.elderMonth : attendanceEntryFixture.attendantMonth));
		},
	});
	const { document } = harness.dom.window;
	const boxes = () => [...harness.content.querySelectorAll('.clm-ops-attendance-counts input')].filter((box) => !box.disabled);
	return {
		...harness,
		site,
		boxes,
		loaded: () => boxes().length > 0,
		type: (value) => {
			boxes()[0].value = value;
			boxes()[0].dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
		},
		title: () => document.querySelector('#clm-admin-title').textContent,
		question: () => document.querySelector('.clm-admin-dialog'),
		answer: (name) => buttonNamed(document.querySelector('.clm-admin-dialog'), name).click(),
		inMenu: () => {
			const more = document.querySelector('[data-clm-admin-view="slot:more"]');
			if (!more) return document.querySelector('[data-clm-admin-view="ops:attendance"]') !== null;
			more.click();
			return harness.content.querySelector('[data-clm-more-target="ops:attendance"]') !== null;
		},
	};
}

/** The elder's form: the month arrows, the graphs, and why a meeting was not held. */
const elderForm = (harness) => harness.loaded()
	&& Boolean(buttonNamed(harness.content, 'Previous') && buttonNamed(harness.content, 'Graph'))
	&& /No meeting held/.test(harness.content.textContent);
/** The attendant's short one, with none of those. */
const attendantForm = (harness) => harness.loaded()
	&& !buttonNamed(harness.content, 'Previous') && !buttonNamed(harness.content, 'Graph')
	&& !/No meeting held/.test(harness.content.textContent);

for (const [name, from, to, before, after] of [
	['an elder who is an attendant now', ELDER_ACCESS, ATTENDANT_ACCESS, elderForm, attendantForm],
	['an attendant who is an elder now', ATTENDANT_ACCESS, ELDER_ACCESS, attendantForm, elderForm],
]) {
	test(`Attendance on Refresh: ${name} gets the other form, with one GET me`, async (t) => {
		const harness = await mountGroupOverseer(t, from);
		await harness.shell.showTab('ops:attendance');
		assert.ok(before(harness), 'the form of before');

		harness.site.access = to;
		const profiles = harness.gets('me').length;
		harness.refreshBtn.click();
		await waitFor(() => after(harness), 'the other form');
		assert.equal(harness.gets('me').length, profiles + 1, 'no extra request');
		await waitFor(() => harness.messages.at(-1)?.text.startsWith('Your responsibilities changed in WordPress.'), 'the reason');

		// Nothing changed since: the next Refresh reads the list in place.
		const first = harness.boxes()[0].closest('.clm-ops-attendance-record');
		const reads = harness.gets('attendance').length;
		harness.refreshBtn.click();
		await waitFor(() => harness.gets('attendance').length > reads && after(harness), 'the reload in place');
		assert.equal(harness.boxes()[0].closest('.clm-ops-attendance-record'), first);
	});
}

test('Attendance on Refresh: counts typed and not saved go only after the question, put once', async (t) => {
	const harness = await mountGroupOverseer(t, ELDER_ACCESS);
	await harness.shell.showTab('ops:attendance');
	harness.type('55');
	harness.site.access = ATTENDANT_ACCESS;
	const answered = (count) => waitFor(() => harness.gets('me').length === count, 'GET me');

	const profiles = harness.gets('me').length;
	harness.refreshBtn.click();
	await answered(profiles + 1);
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.match(harness.question().textContent, /Unsaved changes/);
	harness.answer('Stay here');
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(harness.question(), null, 'not asked a second time');
	assert.equal(harness.boxes()[0].value, '55');

	harness.refreshBtn.click();
	await answered(profiles + 2);
	harness.answer('Discard changes');
	await waitFor(() => attendantForm(harness), 'the attendant\'s form');

	// Typed after Refresh was pressed, so Refresh did not ask: the redraw does.
	let release;
	harness.site.holdProfile = new Promise((resolve) => { release = resolve; });
	harness.site.access = ELDER_ACCESS;
	const reads = harness.gets('attendance').length;
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('attendance').length > reads && harness.loaded(), 'the list read in place');
	harness.type('7');
	release();
	await waitFor(() => harness.question() !== null, 'the question');
	assert.equal(harness.boxes()[0].value, '7');
	harness.answer('Discard changes');
	await waitFor(() => elderForm(harness), 'the elder\'s form');
});

test('Attendance on Refresh: with all access ended, its page and its place in the menu go', async (t) => {
	for (const typed of [false, true]) {
		await t.test(typed ? 'after the question about a typed count' : 'at once', async (t) => {
			const harness = await mountGroupOverseer(t, ELDER_ACCESS);
			await harness.shell.showTab('ops:attendance');
			if (typed) harness.type('55');
			harness.site.access = NO_ACCESS;
			harness.refreshBtn.click();
			if (typed) {
				await waitFor(() => harness.question() !== null, 'the question');
				await new Promise((resolve) => setTimeout(resolve, 30));
				assert.equal(harness.boxes()[0].value, '55');
				harness.answer('Discard changes');
			}
			await waitFor(() => harness.title() === 'Overview', 'the first section');
			await waitFor(() => harness.messages.at(-1)?.text.startsWith('Your responsibilities changed in WordPress.'), 'the reason');
			// The Overview's title is up before its page: that waits for the person's own week.
			await waitFor(() => harness.content.querySelector('.clm-ops-attendance-record') === null, 'Attendance gone from the page');
			assert.equal(harness.inMenu(), false);
		});
	}
});

test('Attendance refused by WordPress leaves the menu when the sections are updated', async (t) => {
	const harness = await mountGroupOverseer(t, ATTENDANT_ACCESS);
	await harness.shell.showTab('ops:attendance');
	// The refusal comes first: the GET me of Refresh itself is held back.
	harness.site.access = NO_ACCESS;
	const held = deferred();
	t.after(() => held.resolve());
	const profiles = harness.gets('me').length;
	harness.site.holdProfile = { then: (go) => (harness.gets('me').length === profiles + 1 ? held.promise.then(go) : go()) };
	// It is the first one: the refusal waits until it is sent, and asks for the next.
	harness.site.holdRefusal = waitFor(() => harness.gets('me').length === profiles + 1, 'the GET me of Refresh');
	harness.refreshBtn.click();
	await waitFor(() => harness.messages.at(-1)?.text.startsWith('Your responsibilities changed in WordPress.'), 'the message');
	assert.equal(harness.title(), 'Overview');
	assert.equal(harness.inMenu(), false);
	// Its late answer, older than the one the refusal asked for, changes nothing more.
	const said = harness.messages.length;
	held.resolve();
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(harness.messages.length, said);
	assert.equal(harness.inMenu(), false);
});

test('A Refresh elsewhere brings Attendance to the menu for a new attendant', async (t) => {
	const harness = await mountGroupOverseer(t, NO_ACCESS);
	assert.equal(harness.inMenu(), false);
	await harness.shell.showTab('overview');
	harness.site.access = ATTENDANT_ACCESS;
	const profiles = harness.gets('me').length;
	harness.refreshBtn.click();
	await waitFor(() => harness.gets('me').length > profiles, 'GET me');
	await waitFor(() => harness.inMenu(), 'Attendance in the menu');
	assert.equal(harness.question(), null);
});
