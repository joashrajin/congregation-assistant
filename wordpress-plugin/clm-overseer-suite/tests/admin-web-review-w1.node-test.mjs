// Node-native JSDOM tests for the review of the web app parity PRs (#447, #448, #450), lane w1:
// the administrator Schedule (swaps, Undo, Change history, hospitality, notices, focus), Requests,
// the Overview's away dates and notices, the tabs after a start without a connection, and the
// scope check before a write.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const scheduleFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-schedule-v2.json', import.meta.url),
	'utf8'
));
const requestsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-publisher-requests-v1.json', import.meta.url),
	'utf8'
));
const classroomsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-schedule-classrooms-v1.json', import.meta.url),
	'utf8'
));

const origin = 'https://example.test';
const deviceId = 'admin-device-review-w1';
const SWAP_SCOPES = ['schedule:read', 'schedule:candidates', 'schedule:swap'];
// In WordPress's own order, which the shell checks.
const SELF_SWAP_SCOPES = ['schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap'];
const TOKEN_A = 'a'.repeat(64);
const TOKEN_B = 'b'.repeat(64);
const TOKEN_C = 'c'.repeat(64);
const TOKEN_D = 'd'.repeat(64);

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function refusal(status, code, message) {
	return json({ code, message, data: { status } }, status);
}

function deferred() {
	let resolve;
	const promise = new Promise((done) => { resolve = done; });
	return { promise, resolve };
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

const tick = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));

function isoDay(date) {
	return date.toISOString().slice(0, 10);
}

function shiftDay(iso, days) {
	const date = new Date(`${iso}T12:00:00Z`);
	date.setUTCDate(date.getUTCDate() + days);
	return isoDay(date);
}

async function loadModules(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-review-w1-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const core = await import(pathToFileURL(join(directory, 'core')).href);
	return { admin, core };
}

function meAnswer(scopes, { wpRole = 'clm_coordinator', wpRoleLabel = 'Coordinator', participant = null } = {}) {
	return json({ deviceId, mode: 'admin', scopes, wpRole, wpRoleLabel, isAdministrator: false, participant });
}

function overviewAnswer({ items = [], selfService = undefined } = {}) {
	const body = {
		from: '2030-01-05',
		to: '2030-04-30',
		overview: {
			contractVersion: 1,
			generatedAt: '2030-01-07T08:30:00+02:00',
			from: '2030-01-05',
			to: '2030-04-30',
			today: '2030-01-07',
			weekStart: '2030-01-07',
			weekEnd: '2030-01-13',
			timezone: 'Africa/Johannesburg',
			revision: 'f'.repeat(64),
			items,
		},
	};
	if (selfService !== undefined) body.selfService = selfService;
	return body;
}

/** The page's offline store, in memory: the saved copies and the downloaded maps. */
function offlineStore({ snapshots = {}, maps = [] } = {}) {
	const saved = new Map(Object.entries(snapshots).map(([kind, raw]) => [kind, { raw, savedAt: Date.now() - 60_000 }]));
	return {
		isEnabled: () => true,
		setEnabled: async () => true,
		saveSnapshot: async (kind, raw) => { saved.set(kind, { raw: structuredClone(raw), savedAt: Date.now() }); return true; },
		loadSnapshot: async (kind) => saved.get(kind) ?? null,
		clearSnapshots: async () => saved.clear(),
		saveMap: async () => true,
		loadMap: async () => null,
		listMaps: async () => maps,
		retainMaps: async () => maps,
		clearMaps: async () => {},
		stats: async () => ({ snapshotBytes: 0, mapBytes: 0, mapCount: maps.length }),
		pruneForScopes: async () => {},
		clearAll: async () => saved.clear(),
		formatBytes: () => '1 KB',
		formatSavedCopyTime: () => '10:00',
		shouldFallbackToOffline: (error) => {
			const status = error && typeof error === 'object' ? Number(error.status) : 0;
			return !(status === 401 || status === 403 || status === 400);
		},
	};
}

async function mountShell(t, { scopes, fetchHandler, offline = null }) {
	const { admin, core } = await loadModules(t);
	const dom = new JSDOM(`<!doctype html><body><main class="clm-participant-shell">
		<p id="clm-app-message" role="status" tabindex="-1"></p>
		<section id="clm-admin-panel" hidden>
			<header><button id="clm-admin-back" type="button" hidden><span>More</span></button><h1 id="clm-admin-title"></h1><p id="clm-admin-status"></p><button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button><button id="clm-admin-refresh" type="button"></button></header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main></body>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });
	const previous = new Map();
	const calls = [];
	const open = countRequests(t);
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		Element: dom.window.Element,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		MutationObserver: dom.window.MutationObserver,
		fetch: open.counted(async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const body = options.body ? JSON.parse(String(options.body)) : null;
			const call = { route, method: options.method || 'GET', query: Object.fromEntries(parsed.searchParams.entries()), body };
			calls.push(call);
			return fetchHandler(call);
		}),
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	const doc = dom.window.document;
	const messageNode = doc.querySelector('#clm-app-message');
	const messages = [];
	const keyPair = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	let session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const shell = await admin.mountAdminShell({
		root: doc.querySelector('.clm-participant-shell'),
		deviceId,
		privateKey: keyPair.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.229',
		helpers: {
			element: (tag, cls, text = '') => {
				const node = doc.createElement(tag);
				if (cls) node.className = cls;
				if (text) node.textContent = text;
				return node;
			},
			// As the page's own message line does: shown, and focused when asked.
			showMessage: (text, kind = 'info', focus = false) => {
				messages.push({ text, kind });
				messageNode.textContent = text;
				if (focus && text) messageNode.focus();
			},
			offline,
		},
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	});
	t.after(async () => {
		// What was still being asked is drawn before the page goes: on a slow computer it would
		// otherwise come after it. A test may leave a question unanswered, so this gives up.
		await Promise.race([open.ended().catch(() => {}), tick(1000)]);
		try {
			shell.unmount();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});
	const content = doc.querySelector('#clm-admin-content');
	const dialog = () => doc.querySelector('.clm-admin-dialog');
	return {
		admin,
		core,
		dom,
		doc,
		calls,
		messages,
		content,
		messageNode,
		back: doc.querySelector('#clm-admin-back'),
		refresh: doc.querySelector('#clm-admin-refresh'),
		dialog,
		lastMessage: () => messages.at(-1) ?? null,
		/** Waits until nothing asked of WordPress is still on its way. */
		ended: open.ended,
		navLabels: () => [...doc.querySelectorAll('#clm-admin-nav button')].map((button) => button.textContent.trim()),
		navButtons: () => [...doc.querySelectorAll('#clm-admin-nav button')],
		clickNav: (label) => [...doc.querySelectorAll('#clm-admin-nav button')].find((button) => button.textContent.trim() === label).click(),
		moreTargets: () => [...doc.querySelectorAll('[data-clm-more-target]')].map((button) => button.dataset.clmMoreTarget),
		contentButton: (text) => [...content.querySelectorAll('button')].find((button) => button.textContent === text),
		dialogButton: (text) => [...(dialog()?.querySelectorAll('button') ?? [])].find((button) => button.textContent === text),
		dialogProblem: () => dialog()?.querySelector('[role="alert"]') ?? null,
		count: (route, method = 'GET') => calls.filter((call) => call.route === route && call.method === method).length,
	};
}

function liveSchedule() {
	return structuredClone(scheduleFixture);
}

/** The shell opens on the Overview: on to the Schedule. */
async function openSchedule(harness) {
	await waitFor(() => harness.navLabels().includes('Schedule'), 'the bar');
	harness.clickNav('Schedule');
	await waitFor(() => harness.content.querySelector('.clm-schedule-week-bar') !== null, 'the schedule');
}

/** A row of the Overview's "Your own week", tapped: it opens in full. */
async function openOwnRow(harness, control) {
	const row = () => harness.content.querySelector(`[data-clm-overview-control="${control}"]`);
	// Drawn while the week is still being read, its rows are off until that is in.
	await waitFor(() => row() !== null && !row().disabled, 'the own week');
	row().click();
	await waitFor(() => harness.dialog() !== null, 'the row in full');
}

/** Edit mode on, then the chairman changed from Alex Example to Blake Example. */
async function swapChairman(harness) {
	const editSwitch = harness.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	editSwitch.checked = true;
	editSwitch.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	harness.contentButton('Change chairman assignment').click();
	await waitFor(() => harness.doc.querySelectorAll('input[name="clm-swap-candidate"]').length === 2, 'chairman candidates');
	const swapRadios = [...harness.doc.querySelectorAll('input[name="clm-swap-candidate"]')];
	const swapFieldset = swapRadios[0].closest('fieldset');
	assert.ok(swapFieldset, 'swap candidate radios sit inside a fieldset');
	assert.equal(swapFieldset.className, 'clm-app-fieldset');
	assert.equal(swapFieldset.firstElementChild?.tagName, 'LEGEND');
	assert.equal(swapFieldset.firstElementChild?.textContent, swapFieldset.closest('.clm-admin-dialog').querySelector('h3').textContent);
	assert.match(swapFieldset.style.minWidth, /^0(px)?$/);
	// Nothing chosen: the group of names is marked until one is.
	harness.dialogButton('Review change').click();
	assert.equal(swapFieldset.getAttribute('aria-invalid'), 'true');
	swapRadios.find((radio) => radio.value === 'participant-blake').click();
	assert.equal(swapFieldset.hasAttribute('aria-invalid'), false);
	harness.dialogButton('Review change').click();
	await waitFor(() => harness.dialogButton('Save change') !== undefined, 'the review step');
	harness.dialogButton('Save change').click();
}

const CHAIRMAN_CANDIDATES = {
	candidates: [
		{ id: 'participant-chairman', displayName: 'Alex Example' },
		{ id: 'participant-blake', displayName: 'Blake Example' },
	],
};

test('K0: a swap and its Undo that WordPress saved stay saved, and the banner offers the next Undo, when the schedule cannot be loaded after them', async (t) => {
	const net = { scheduleFails: false };
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') return meAnswer(SWAP_SCOPES);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') {
				return net.scheduleFails
					? refusal(429, 'clm_rate_limited', 'Too many connection attempts were made. Wait a few minutes, then try again.')
					: json(liveSchedule());
			}
			if (route === 'parts/part-chairman/candidates') return json(CHAIRMAN_CANDIDATES);
			if (route === 'assignment-slots' && method === 'PUT') {
				return json({ success: true, undo: { weekId: 'week-fixture-1', revisionId: 'rev-before-swap', stateToken: TOKEN_A } });
			}
			if (route === 'weeks/week-fixture-1/revisions/rev-before-swap/restore' && method === 'POST') {
				return json({ checkpointRevisionId: 'rev-checkpoint', stateToken: TOKEN_B });
			}
			if (route === 'weeks/week-fixture-1/revisions/rev-checkpoint/restore' && method === 'POST') {
				return json({ checkpointRevisionId: 'rev-checkpoint-2', stateToken: TOKEN_C });
			}
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await openSchedule(harness);

	net.scheduleFails = true;
	await swapChairman(harness);
	await waitFor(() => harness.content.querySelector('[data-clm-schedule-undo="1"]') !== null, 'the Undo banner after the swap');
	assert.equal(harness.lastMessage().kind, 'success', 'the saved swap is not reported as failed');
	assert.match(harness.lastMessage().text, /^Change saved\. The schedule could not be loaded again\./);

	harness.content.querySelector('[data-clm-schedule-undo="1"] button').click();
	await waitFor(() => harness.count('weeks/week-fixture-1/revisions/rev-before-swap/restore', 'POST') === 1, 'the Undo sent');
	await waitFor(() => harness.content.querySelector('[data-clm-schedule-undo="1"]')?.textContent.startsWith('Undid last schedule change.'), 'the banner drawn again');
	assert.equal(harness.lastMessage().kind, 'success', 'the undone change is not reported as failed');
	assert.match(harness.lastMessage().text, /^Change undone\. The schedule could not be loaded again\./);

	// The banner on screen is the one in memory: its Undo sends the checkpoint taken before the undo.
	harness.content.querySelector('[data-clm-schedule-undo="1"] button').click();
	await waitFor(() => harness.count('weeks/week-fixture-1/revisions/rev-checkpoint/restore', 'POST') === 1, 'the second Undo sent');
	const second = harness.calls.find((call) => call.route === 'weeks/week-fixture-1/revisions/rev-checkpoint/restore');
	assert.deepEqual(second.body, { expectedToken: TOKEN_B });
	assert.equal(harness.count('weeks/week-fixture-1/revisions/rev-before-swap/restore', 'POST'), 1, 'the used receipt is never sent again');
	await waitFor(() => harness.messages.filter((said) => said.text.startsWith('Change undone.')).length === 2, 'the second Undo answered');
});

test('K1: an Undo WordPress refuses with a 409 goes away, the schedule is loaded again, and Change history is named', async (t) => {
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') return meAnswer(SWAP_SCOPES);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json(liveSchedule());
			if (route === 'parts/part-chairman/candidates') return json(CHAIRMAN_CANDIDATES);
			if (route === 'assignment-slots' && method === 'PUT') {
				return json({ success: true, undo: { weekId: 'week-fixture-1', revisionId: 'rev-before-swap', stateToken: TOKEN_A } });
			}
			if (route === 'weeks/week-fixture-1/revisions/rev-before-swap/restore') {
				return refusal(409, 'clm_stale_schedule_week', 'This week changed in another window. Reload it before trying again.');
			}
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await openSchedule(harness);
	await swapChairman(harness);
	await waitFor(() => harness.content.querySelector('[data-clm-schedule-undo="1"]') !== null, 'the Undo banner');
	const loadsBefore = harness.count('schedule');

	harness.content.querySelector('[data-clm-schedule-undo="1"] button').click();
	await waitFor(() => harness.lastMessage()?.kind === 'error', 'the refusal said');
	assert.equal(harness.content.querySelector('[data-clm-schedule-undo="1"]'), null, 'an Undo that cannot work is not offered again');
	assert.ok(harness.count('schedule') > loadsBefore, 'the schedule was loaded again');
	assert.match(harness.lastMessage().text, /can’t be undone automatically\. Tap Change history to choose a version\./);
});

for (const [what, code, words] of [
	['that needs a classroom no longer used', 'clm_revision_classroom_closed',
		'This version can’t be restored: it has people in Auxiliary classroom 1, which is no longer used. First set “Midweek classrooms” to 2 under Settings & Privacy in WordPress, or leave this version and assign people again.'],
	['in a month archived since', 'clm_schedule_month_archived',
		'The meeting schedule for this month is archived, so nobody can change it. To open it again, go to Meeting Schedule in WordPress, choose View archived months, then Restore month.'],
]) {
	test(`an Undo ${what} says what WordPress says to do`, async (t) => {
		const harness = await mountShell(t, {
			scopes: SWAP_SCOPES,
			fetchHandler: async ({ route, method }) => {
				if (route === 'me') return meAnswer(SWAP_SCOPES);
				if (route === 'territory-servant') return json({}, 404);
				if (route === 'schedule') return json(liveSchedule());
				if (route === 'parts/part-chairman/candidates') return json(CHAIRMAN_CANDIDATES);
				if (route === 'assignment-slots' && method === 'PUT') {
					return json({ success: true, undo: { weekId: 'week-fixture-1', revisionId: 'rev-before-swap', stateToken: TOKEN_A } });
				}
				if (route === 'weeks/week-fixture-1/revisions/rev-before-swap/restore') return refusal(409, code, words);
				return json({ message: `Unhandled ${route}` }, 404);
			},
		});
		await openSchedule(harness);
		await swapChairman(harness);
		await waitFor(() => harness.content.querySelector('[data-clm-schedule-undo="1"]') !== null, 'the Undo banner');

		harness.content.querySelector('[data-clm-schedule-undo="1"] button').click();
		await waitFor(() => harness.lastMessage()?.kind === 'error', 'the refusal said');
		assert.equal(harness.lastMessage().text, words);
		assert.equal(harness.content.querySelector('[data-clm-schedule-undo="1"]'), null, 'an Undo that cannot work is not offered again');
	});
}

test('K1: a Change history restore refused with a 409 loads the versions again, says why there, and the next try sends the new token', async (t) => {
	const tokens = [TOKEN_C, TOKEN_D];
	let historyLoads = 0;
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: async ({ route, method, body }) => {
			if (route === 'me') return meAnswer(SWAP_SCOPES);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json(liveSchedule());
			if (route === 'weeks/week-fixture-1/revisions' && method === 'GET') {
				const stateToken = tokens[Math.min(historyLoads, tokens.length - 1)];
				historyLoads += 1;
				return json({
					stateToken,
					revisions: [{ id: 'rev-wk-1', action: 'before_reassign', actorName: 'Chris Coordinator', createdAt: '2030-01-07 09:00:00', assignmentCount: 5, restorable: true }],
				});
			}
			if (route === 'weeks/week-fixture-1/revisions/rev-wk-1/restore' && method === 'POST') {
				if (body.expectedToken === TOKEN_C) {
					return refusal(409, 'clm_stale_schedule_week', 'This week changed in another window. Reload it before trying again.');
				}
				return json({ checkpointRevisionId: 'rev-wk-checkpoint', stateToken: TOKEN_B });
			}
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await openSchedule(harness);
	const editSwitch = harness.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	editSwitch.checked = true;
	editSwitch.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));

	harness.contentButton('Change history').click();
	await waitFor(() => harness.dialog()?.querySelector('.clm-revision-list') !== null, 'the versions');
	harness.dialogButton('Restore this version').click();
	await waitFor(() => harness.dialogButton('Restore version') !== undefined, 'the restore step');
	harness.dialogButton('Restore version').click();

	await waitFor(() => historyLoads === 2 && harness.dialog()?.querySelector('.clm-revision-list') !== null, 'the versions loaded again');
	assert.equal(harness.dialogProblem().hidden, false);
	assert.equal(harness.dialogProblem().textContent, 'This week changed in another window. Reload it before trying again.');

	harness.dialogButton('Restore this version').click();
	await waitFor(() => harness.dialogButton('Restore version') !== undefined, 'the restore step again');
	harness.dialogButton('Restore version').click();
	await waitFor(() => harness.lastMessage()?.text === 'Earlier schedule version restored.', 'the restore saved');
	assert.equal(harness.dialog(), null);
	const restores = harness.calls.filter((call) => call.route === 'weeks/week-fixture-1/revisions/rev-wk-1/restore');
	assert.deepEqual(restores.map((call) => call.body.expectedToken), [TOKEN_C, TOKEN_D]);
	assert.ok(harness.content.querySelector('[data-clm-schedule-undo="1"]').textContent.startsWith('Restored earlier version.'));
});

test('K2: clearing a support role nobody new can take (a cancelled week) offers no Undo', async (t) => {
	const scopes = ['schedule:read', 'support-roster:candidates', 'support-roster:swap'];
	const schedule = liveSchedule();
	schedule.weeks[0].cancelled = true;
	schedule.weeks[0].supportPolicy = { canEdit: false, canClear: true, actionReasonCode: 'support_week_cancelled', actionReason: null };
	const harness = await mountShell(t, {
		scopes,
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') return meAnswer(scopes);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json(schedule);
			if (route === 'support-roster/assignment-slots' && method === 'PUT') {
				// What Support_Roster::set answers for a clear: a revision WordPress would refuse to restore.
				return json({ assignment: { success: true, assignment: null, revisionId: 'rev-clear', stateToken: TOKEN_A } });
			}
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await openSchedule(harness);
	const editSwitch = harness.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	editSwitch.checked = true;
	editSwitch.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));

	harness.contentButton('Clear welcome attendant').click();
	await waitFor(() => harness.dialogButton('Clear assignment') !== undefined, 'the clear step');
	harness.dialogButton('Clear assignment').click();
	await waitFor(() => harness.lastMessage()?.text === 'Support assignment cleared.', 'the clear saved');
	assert.equal(harness.count('support-roster/assignment-slots', 'PUT'), 1);
	assert.equal(harness.content.querySelector('[data-clm-schedule-undo="1"]'), null, 'no Undo WordPress would refuse');
});

function requestsFetch({ scopes, wpRole = 'clm_coordinator', schedule = liveSchedule(), feed, onHandled = null, requestsFail = () => false }) {
	return async ({ route, method }) => {
		if (route === 'me') return meAnswer(scopes, { wpRole });
		if (route === 'territory-servant') return json({}, 404);
		if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'e'.repeat(64) });
		if (route === 'assignments') return json(overviewAnswer());
		if (route === 'schedule') return json(schedule);
		if (route === 'assignment-notices' && method === 'GET') {
			return requestsFail() ? refusal(503, 'clm_unavailable', 'WordPress is busy.') : json(feed);
		}
		const handled = /^assignment-notices\/([^/]+)\/handled$/.exec(route);
		if (handled && method === 'POST') {
			feed.publisherNotices = feed.publisherNotices.filter((notice) => notice.id !== handled[1]);
			if (onHandled) onHandled(handled[1]);
			return json({ publisherNotices: feed.publisherNotices });
		}
		return json({ message: `Unhandled ${route}` }, 404);
	};
}

function scheduleWithLateWeek() {
	const schedule = liveSchedule();
	const late = structuredClone(schedule.weeks[0]);
	late.id = 'week-fixture-late';
	late.meetingDate = '2030-01-17';
	late.weekendDate = '2030-01-19';
	late.nominalMeetingDate = '2030-01-17';
	late.parts[0].assignmentSlots[0].assignment.id = 'assignment-7';
	schedule.weeks.push(late);
	return schedule;
}

test('K4: Refresh keeps the Schedule\'s way back to Requests, and Back opens Requests as it was opened from More', async (t) => {
	const scopes = SELF_SWAP_SCOPES;
	const harness = await mountShell(t, {
		scopes,
		fetchHandler: requestsFetch({ scopes, schedule: scheduleWithLateWeek(), feed: structuredClone(requestsFixture.requests) }),
	});
	await waitFor(() => harness.navLabels().includes('More'), 'the grouped bar');
	harness.clickNav('More');
	harness.content.querySelector('[data-clm-more-target="requests"]').click();
	await waitFor(() => harness.content.textContent.includes('Ada Example'), 'Requests');
	harness.contentButton('Show in schedule').click();
	await waitFor(() => harness.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-7"]') !== null, 'the schedule at the request');
	assert.equal(harness.back.hidden, false);
	assert.equal(harness.back.textContent, 'Requests');

	const said = harness.messages.length;
	harness.refresh.click();
	await waitFor(() => harness.messages.slice(said).some((entry) => entry.text === 'Schedule updated.'), 'the schedule refreshed');
	assert.equal(harness.back.hidden, false, 'Refresh keeps the way back');
	assert.equal(harness.back.textContent, 'Requests');

	harness.back.click();
	await waitFor(() => harness.content.textContent.includes('Ada Example'), 'Back on Requests');
	assert.equal(harness.back.hidden, false, 'Requests opened from More keeps its own way back there');
	assert.equal(harness.back.textContent, 'More');
});

test('K4: Back opens Requests as it was opened from the Overview, without a More button', async (t) => {
	const schedule = scheduleWithLateWeek();
	schedule.publisherNotices = structuredClone(requestsFixture.requests.publisherNotices);
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: requestsFetch({
			scopes: SWAP_SCOPES,
			wpRole: 'clm_group_overseer',
			schedule,
			feed: structuredClone(requestsFixture.requests),
		}),
	});
	const row = () => harness.content.querySelector('[data-clm-overview-control="need:requests"]');
	await waitFor(() => row() !== null, 'the requests under Needs you');
	row().click();
	await waitFor(() => harness.content.textContent.includes('Ada Example'), 'Requests');
	assert.equal(harness.back.hidden, false);
	assert.equal(harness.back.textContent, 'Overview');
	harness.contentButton('Show in schedule').click();
	await waitFor(() => harness.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-7"]') !== null, 'the schedule at the request');
	assert.equal(harness.back.textContent, 'Requests');
	harness.back.click();
	await waitFor(() => harness.content.textContent.includes('Ada Example'), 'Back on Requests');
	assert.equal(harness.back.hidden, false, 'Requests opened from Overview keeps its way back to Overview');
	assert.equal(harness.back.textContent, 'Overview', 'no More button for a section that was not opened from More');
});

test('K6: Mark handled from Requests loads no schedule, and a list that cannot be loaded again keeps the rest and says the notice was handled', async (t) => {
	const scopes = SELF_SWAP_SCOPES;
	const feed = structuredClone(requestsFixture.requests);
	let failRequests = false;
	const harness = await mountShell(t, {
		scopes,
		fetchHandler: requestsFetch({
			scopes,
			feed,
			onHandled: () => { failRequests = true; },
			requestsFail: () => failRequests,
		}),
	});
	await waitFor(() => harness.navLabels().includes('More'), 'the grouped bar');
	await waitFor(() => harness.count('schedule') === 1, 'the Overview\'s own read of the schedule');
	harness.clickNav('More');
	harness.content.querySelector('[data-clm-more-target="requests"]').click();
	await waitFor(() => harness.content.textContent.includes('3 open requests'), 'Requests');

	harness.contentButton('Mark handled').click();
	await waitFor(() => harness.count('assignment-notices') === 2, 'Requests asked for again');
	await waitFor(() => harness.lastMessage()?.text.startsWith('Notice marked handled.'), 'the result said');
	assert.equal(harness.count('schedule'), 1, 'no schedule is loaded for Requests');
	assert.equal(harness.lastMessage().kind, 'success');
	assert.equal(harness.lastMessage().text, 'Notice marked handled. The requests could not be loaded again. Tap the refresh button at the top to see the latest.');
	assert.ok(harness.content.textContent.includes('2 open requests'), 'the list stays, less the handled notice');
	assert.equal(harness.content.textContent.includes('Ada Example'), false);
	assert.ok(harness.content.textContent.includes('Ben Example'));
	assert.equal(harness.doc.activeElement, harness.messageNode, 'the words take the focus from the button that went');
});

const SAVED_MAP = {
	detail: { territoryId: 't-1', number: '1', name: 'North', locality: 'North', responsibleLabel: 'Not given out', mapCard: { byteSize: 1000, revision: 1 } },
	savedAt: Date.now() - 1000,
};

test('K14: after a start without a connection, downloaded maps keep Territory when the schedule loads, until a Refresh reaches WordPress', async (t) => {
	const scopes = ['schedule:read', 'assignments:self'];
	const net = { online: false };
	const harness = await mountShell(t, {
		scopes,
		offline: offlineStore({
			snapshots: {
				participant: { deviceId, mode: 'admin', scopes, wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false, participant: null },
			},
			maps: [SAVED_MAP],
		}),
		fetchHandler: async ({ route }) => {
			if (!net.online) throw new TypeError('Load failed');
			if (route === 'me') return meAnswer(scopes, { wpRole: 'clm_secretary', wpRoleLabel: 'Secretary' });
			if (route === 'territory-servant') return refusal(403, 'clm_territory_servant_required', 'Only a territory servant can do this.');
			if (route === 'schedule') return json(liveSchedule());
			if (route === 'assignments') return json(overviewAnswer());
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await waitFor(() => harness.navLabels().length > 0, 'the offline start');
	assert.ok(harness.navLabels().includes('Maps'), 'the downloaded maps have a tab');

	net.online = true;
	harness.clickNav('Schedule');
	await waitFor(() => harness.content.querySelector('.clm-schedule-week-bar') !== null && harness.count('schedule') === 1, 'the schedule from WordPress');
	await tick();
	assert.ok(harness.navLabels().includes('Maps'), 'the schedule loading does not take the maps away');

	// A Refresh that reaches WordPress: its answer about the territory servant decides now.
	harness.refresh.click();
	await waitFor(() => harness.count('territory-servant') === 1, 'the servant answer');
	await waitFor(() => !harness.navLabels().includes('Maps'), 'the tabs WordPress gives');
});

test('K28: offline, the saved schedule opens on this week by the clock, not the week it was saved in', async (t) => {
	const scopes = ['schedule:read'];
	const today = isoDay(new Date());
	const savedToday = shiftDay(today, -14);
	const saved = liveSchedule();
	Object.assign(saved, { today: savedToday, from: shiftDay(savedToday, -2), to: shiftDay(savedToday, 106), timezone: 'UTC' });
	const harness = await mountShell(t, {
		scopes,
		offline: offlineStore({ snapshots: { schedule: saved } }),
		fetchHandler: async ({ route }) => {
			if (route === 'me') return meAnswer(scopes);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') throw new TypeError('Load failed');
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await waitFor(() => harness.navLabels().includes('Schedule'), 'the bar');
	harness.clickNav('Schedule');
	await waitFor(() => harness.content.querySelector('.clm-schedule-week-range') !== null, 'the saved schedule');
	assert.ok(harness.content.querySelector('.clm-offline-banner'));
	const label = harness.content.querySelector('.clm-schedule-week-range').textContent;
	assert.equal(label, harness.core.scheduleWeekRangeLabel(harness.core.scheduleWeekStart(today)));
	assert.notEqual(label, harness.core.scheduleWeekRangeLabel(harness.core.scheduleWeekStart(savedToday)));
	assert.equal(harness.content.querySelector('.clm-schedule-week-label .clm-help').textContent, 'This week');
	assert.equal(harness.contentButton('Back to this week'), undefined);
});

test('K34: the Overview falling back to its saved copy hides no section, and More keeps Family emergency info', async (t) => {
	const scopes = ['schedule:read', 'assignments:self', 'field-service:read', 'field-service:write'];
	const harness = await mountShell(t, {
		scopes,
		offline: offlineStore({ snapshots: { assignments: overviewAnswer() } }),
		fetchHandler: async ({ route }) => {
			if (route === 'me') return meAnswer(scopes);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'e'.repeat(64) });
			if (route === 'assignments') return refusal(503, 'clm_unavailable', 'WordPress is busy.');
			if (route === 'schedule') return json(liveSchedule());
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await waitFor(() => harness.content.textContent.includes('Showing the saved copy'), 'the saved copy of the own week');
	harness.clickNav('Schedule');
	await waitFor(() => harness.content.querySelector('.clm-schedule-week-bar') !== null, 'the schedule from WordPress');
	assert.ok(harness.navLabels().includes('More'), 'the sections still need More');
	harness.clickNav('More');
	for (const id of ['field-service-meetings', 'shepherding', 'connect']) {
		assert.ok(harness.moreTargets().includes(id), `${id} stays under More`);
	}
	assert.ok(harness.moreTargets().includes('emergency-info'), 'Family emergency info stays under More');
});

function hospitalitySchedule() {
	const schedule = liveSchedule();
	schedule.publicTalks = [{
		...structuredClone(scheduleFixture.publicTalks[0]),
		id: 'talk-visiting-1',
		date: '2030-01-12',
		isLocal: false,
		speakerParticipantId: null,
		speakerName: 'Visiting Brother',
		hospitality: { arranged: false, mine: false, canOffer: true, hostName: null, groups: [] },
	}];
	return schedule;
}

test('K33: while a hospitality offer saves, Close, Escape, the backdrop and the bottom bar wait for the answer', async (t) => {
	const scopes = ['schedule:read', 'assignments:self'];
	const pending = deferred();
	const harness = await mountShell(t, {
		scopes,
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') return meAnswer(scopes);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'e'.repeat(64) });
			if (route === 'assignments') return json(overviewAnswer());
			if (route === 'schedule') return json(hospitalitySchedule());
			if (route === 'public-talks/talk-visiting-1/hospitality' && method === 'POST') {
				await pending.promise;
				return json({ ok: true });
			}
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await waitFor(() => harness.navLabels().includes('Schedule'), 'the bar');
	harness.clickNav('Schedule');
	await waitFor(() => harness.contentButton('Provide hospitality') !== undefined, 'the visiting talk');
	harness.contentButton('Provide hospitality').click();
	await waitFor(() => harness.dialogButton('Provide hospitality') !== undefined, 'the confirm step');
	harness.dialogButton('Provide hospitality').click();
	await waitFor(() => harness.count('public-talks/talk-visiting-1/hospitality', 'POST') === 1, 'the offer sent');

	const confirmDialog = harness.dialog();
	assert.equal(harness.dialogButton('Close').disabled, true, 'Close waits for the answer');
	assert.ok(harness.navButtons().every((button) => button.disabled), 'the bottom bar waits too');
	harness.doc.dispatchEvent(new harness.dom.window.KeyboardEvent('keydown', { key: 'Escape' }));
	harness.doc.querySelector('.clm-ops-dialog-overlay').dispatchEvent(new harness.dom.window.MouseEvent('click', { bubbles: true }));
	assert.equal(harness.dialog(), confirmDialog, 'Escape and the backdrop do not close it');

	pending.resolve();
	await waitFor(() => harness.dialog() === null, 'the dialog closed by its answer');
	await waitFor(() => harness.lastMessage()?.text === 'Hospitality offer recorded. Thank you!', 'the offer recorded');
	assert.ok(harness.navButtons().every((button) => !button.disabled));
});

const NOTICE_ITEM_ID = 'meeting:a-self-1';

function selfServiceOverview(awayFirstLoad) {
	return async ({ route, method }) => {
		if (route === 'me') return meAnswer(['schedule:read', 'assignments:self']);
		if (route === 'territory-servant') return json({}, 404);
		if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'e'.repeat(64) });
		if (route === 'schedule') return json(liveSchedule());
		if (route === 'assignments') {
			return json(overviewAnswer({
				items: [{
					id: NOTICE_ITEM_ID,
					occurrenceDate: '2030-01-09',
					type: 'meeting_part',
					title: 'Bible reading',
					role: 'reader',
					roleLabel: 'Reader',
					status: 'active',
					contextLabel: null,
					previousDate: null,
					rescheduled: false,
					circuitVisit: false,
					bucket: 'thisWeek',
					revision: 'f'.repeat(64),
				}],
				selfService: {
					today: '2030-01-07',
					awayDates: true,
					noticeMinDays: 1,
					reasonMaxLength: 200,
					noticeTargets: { [NOTICE_ITEM_ID]: { until: '2030-01-08' } },
					notices: [],
				},
			}));
		}
		if (route === 'away-dates' && method === 'GET') return awayFirstLoad();
		if (route === 'assignment-notices' && method === 'POST') {
			return json({ notices: [{ id: 'own-notice-1', target: NOTICE_ITEM_ID, date: '2030-01-09', status: 'sent', sentAt: '2030-01-07T09:00:00Z', withdrawUntil: '2030-01-08' }] });
		}
		return json({ message: `Unhandled ${route}` }, 404);
	};
}

test('K33: an away dates list that fails after its dialog closed says nothing in the dialog open now, and a notice saving holds Close', async (t) => {
	const awayLoad = deferred();
	const noticeSave = deferred();
	const scopes = ['schedule:read', 'assignments:self'];
	const base = selfServiceOverview(async () => {
		await awayLoad.promise;
		return refusal(503, 'clm_unavailable', 'WordPress is busy.');
	});
	const harness = await mountShell(t, {
		scopes,
		fetchHandler: async (call) => {
			if (call.route === 'assignment-notices' && call.method === 'POST') await noticeSave.promise;
			return base(call);
		},
	});
	await waitFor(() => harness.navLabels().includes('More'), 'the bar');
	harness.clickNav('More');
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="away-dates"]') !== null, 'Away dates under More');
	harness.content.querySelector('[data-clm-more-target="away-dates"]').click();
	await waitFor(() => harness.count('away-dates') === 1, 'the away dates asked for');
	harness.dialogButton('Close').click();
	harness.clickNav('Overview');
	await openOwnRow(harness, `own:part:${NOTICE_ITEM_ID}`);
	harness.dialogButton('Can’t do this part?').click();
	await waitFor(() => harness.dialogButton('Tell the scheduler') !== undefined, 'the notice dialog');
	const noticeDialog = harness.dialog();

	awayLoad.resolve();
	await tick(60);
	assert.equal(harness.dialog(), noticeDialog);
	assert.equal(harness.dialogProblem().hidden, true, 'the closed dialog\'s failure is not said in this one');
	assert.equal(harness.dialogProblem().textContent, '');

	// The Overview behind the dialog draws the bar again with each answer, so it ends first.
	await harness.ended();
	noticeDialog.querySelector('form').dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => harness.count('assignment-notices', 'POST') === 1, 'the notice sent');
	assert.equal(harness.dialogButton('Close').disabled, true, 'Close waits for the answer');
	assert.ok(harness.navButtons().every((button) => button.disabled));
	noticeSave.resolve();
	await waitFor(() => harness.dialog() === null, 'the notice dialog closed by its answer');
	assert.equal(harness.lastMessage().text, 'Notice sent to the scheduler.');
});

test('the parts new away dates cover come first in the dialog with the focus, and are still there after Can’t do this part?', async (t) => {
	const scopes = ['schedule:read', 'assignments:self'];
	const dates = { today: '2030-01-07', periods: [], canAdd: true, maxLengthDays: 366, latestStart: '2032-01-07', noteMaxLength: 200 };
	const clash = (label, noticeTarget) => ({ date: '2030-01-13', label, noticeTarget, canNotify: true, alreadyNotified: false, isHospitalityHost: false });
	const base = selfServiceOverview(async () => json(dates));
	const harness = await mountShell(t, {
		scopes,
		fetchHandler: async (call) => {
			if (call.route === 'away-dates' && call.method === 'POST') {
				return json({
					...dates,
					periods: [{ key: 'd'.repeat(64), start: '2030-01-07', end: '2030-01-20', days: 'both', note: '', addedInApp: true }],
					clashes: [clash('Chairman', 'talk:t-1:chairman'), clash('Bible reading', NOTICE_ITEM_ID)],
				});
			}
			return base(call);
		},
	});
	await waitFor(() => harness.navLabels().includes('More'), 'the bar');
	harness.clickNav('More');
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="away-dates"]') !== null, 'Away dates under More');
	await harness.ended();
	harness.content.querySelector('[data-clm-more-target="away-dates"]').click();
	await waitFor(() => harness.dialogButton('Save away dates') !== undefined, 'the away dates form');
	const submitForm = () => harness.dialog().querySelector('form').dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	submitForm();
	const panel = () => harness.dialog()?.querySelector('[data-clm-away-clashes="true"]') ?? null;
	const rows = () => [...panel().querySelectorAll('.clm-away-clash-row')].map((row) => row.lastElementChild.textContent);
	const cantDo = 'Can’t do this part?';
	await waitFor(() => panel() !== null && harness.dialogButton('Close').disabled === false, 'the parts');
	assert.deepEqual(rows(), [cantDo, cantDo]);
	assert.ok(panel().compareDocumentPosition(harness.dialog().querySelector('.clm-away-list')) & harness.dom.window.Node.DOCUMENT_POSITION_FOLLOWING, 'above the dates');
	await tick();
	assert.equal(harness.doc.activeElement, panel().querySelector('h3'));

	const ask = (target) => panel().querySelector(`[data-clm-away-clash-target="${target}"]`).click();
	ask('talk:t-1:chairman');
	assert.equal(harness.dialog().querySelector('h2').textContent, cantDo);
	harness.dialogButton('Close').click();
	assert.deepEqual(rows(), [cantDo, cantDo], 'closed without sending');
	assert.equal(harness.doc.activeElement, panel().querySelector('h3'));

	ask(NOTICE_ITEM_ID);
	submitForm();
	await waitFor(() => panel() !== null && harness.dialogButton('Close').disabled === false, 'the away dates again');
	assert.deepEqual(rows(), [cantDo, 'Notice already sent.']);
	assert.equal(harness.dialog().querySelector('p.clm-app-notice[tabindex="-1"]').textContent, 'Notice sent to the scheduler.');
	await tick();
	assert.equal(harness.doc.activeElement, panel().querySelector('h3'));

	harness.dialogButton('Close').click();
	assert.equal(harness.dialog(), null);
	assert.equal(harness.doc.activeElement?.dataset.clmMoreTarget, 'away-dates', 'Close goes back to Away dates');
});

test('the parts away dates cover stay after another save or a removal, closed or refused, until no dates cover them', async (t) => {
	const scopes = ['schedule:read', 'assignments:self'];
	const dates = { today: '2030-01-07', periods: [], canAdd: true, maxLengthDays: 366, latestStart: '2032-01-07', noteMaxLength: 200 };
	const clash = (date, label, noticeTarget) => ({ date, label, noticeTarget, canNotify: true, alreadyNotified: false, isHospitalityHost: false });
	const period = (letter, start, end) => ({ key: letter.repeat(64), start, end, days: 'both', note: '', addedInApp: true });
	const january = period('d', '2030-01-08', '2030-01-14');
	const february = period('e', '2030-02-01', '2030-02-05');
	const saves = [
		json({ ...dates, periods: [january], clashes: [clash('2030-01-13', 'Chairman', 'talk:t-1:chairman')] }),
		refusal(503, 'clm_unavailable', 'WordPress is busy.'),
		json({ ...dates, periods: [january, february], clashes: [clash('2030-02-03', 'Closing prayer', 'talk:t-4:closing_prayer')] }),
	];
	const removals = [refusal(503, 'clm_unavailable', 'The dates are busy.'), json({ ...dates, periods: [february] })];
	const base = selfServiceOverview(async () => json(dates));
	const harness = await mountShell(t, {
		scopes,
		fetchHandler: async (call) => {
			if (call.route === 'away-dates' && call.method === 'POST') return saves.shift();
			if (call.route === 'away-dates/remove') return removals.shift();
			return base(call);
		},
	});
	await waitFor(() => harness.navLabels().includes('More'), 'the bar');
	harness.clickNav('More');
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="away-dates"]') !== null, 'Away dates under More');
	await harness.ended();
	harness.content.querySelector('[data-clm-more-target="away-dates"]').click();
	await waitFor(() => harness.dialogButton('Save away dates') !== undefined, 'the away dates form');
	const title = () => harness.dialog()?.querySelector('h2')?.textContent;
	const parts = () => [...harness.dialog().querySelectorAll('.clm-away-clash-row strong')].map((node) => node.textContent.split(' — ')[1]);
	const idle = () => harness.dialogButton('Close')?.disabled === false;
	const save = () => harness.dialog().querySelector('form').dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	save();
	await waitFor(() => parts().length === 1 && idle(), 'the part');
	save();
	await waitFor(() => saves.length === 1 && idle(), 'the refused save');
	assert.deepEqual(parts(), ['Chairman'], 'after a save that was refused');

	// Closed without removing: back at the list, also after a refusal.
	harness.dialogButton('Remove').click();
	assert.equal(title(), 'Remove away dates?');
	harness.dialogButton('Close').click();
	assert.equal(title(), 'Away dates');
	assert.deepEqual(parts(), ['Chairman']);
	harness.dialogButton('Remove').click();
	harness.dialogButton('Remove away dates').click();
	await waitFor(() => removals.length === 1 && idle(), 'the refused removal');
	harness.dialogButton('Close').click();
	assert.deepEqual(parts(), ['Chairman']);

	save();
	await waitFor(() => saves.length === 0 && idle(), 'more dates saved');
	assert.deepEqual(parts(), ['Chairman', 'Closing prayer']);
	harness.dialogButton('Remove').click();
	harness.dialogButton('Remove away dates').click();
	await waitFor(() => title() === 'Away dates' && idle(), 'the list again');
	assert.deepEqual(parts(), ['Closing prayer'], 'only what the other dates cover');
});

test('S7: the Schedule gives the focus back after Edit mode, Dismiss, a week with nothing in it, and Mark handled', async (t) => {
	const scopes = SWAP_SCOPES;
	const schedule = liveSchedule();
	schedule.publisherNotices = [structuredClone(requestsFixture.requests.publisherNotices[0])];
	const harness = await mountShell(t, {
		scopes,
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') return meAnswer(scopes);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json(schedule);
			if (route === 'parts/part-chairman/candidates') return json(CHAIRMAN_CANDIDATES);
			if (route === 'assignment-slots' && method === 'PUT') {
				return json({ success: true, undo: { weekId: 'week-fixture-1', revisionId: 'rev-before-swap', stateToken: TOKEN_A } });
			}
			if (route === 'assignment-notices/notice-open-1/handled' && method === 'POST') {
				schedule.publisherNotices = [];
				return json({ publisherNotices: [] });
			}
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await openSchedule(harness);

	const editSwitch = harness.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	editSwitch.focus();
	editSwitch.checked = true;
	editSwitch.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	const redrawn = harness.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	assert.notEqual(redrawn, editSwitch, 'the switch was drawn again');
	assert.equal(harness.doc.activeElement, redrawn, 'the new switch has the focus');
	assert.equal(redrawn.checked, true);

	harness.contentButton('Change chairman assignment').click();
	await waitFor(() => harness.doc.querySelectorAll('input[name="clm-swap-candidate"]').length === 2, 'chairman candidates');
	[...harness.doc.querySelectorAll('input[name="clm-swap-candidate"]')].find((radio) => radio.value === 'participant-blake').click();
	harness.dialogButton('Review change').click();
	await waitFor(() => harness.dialogButton('Save change') !== undefined, 'the review step');
	harness.dialogButton('Save change').click();
	await waitFor(() => harness.content.querySelector('[data-clm-schedule-undo="1"]') !== null, 'the Undo banner');
	const dismiss = [...harness.content.querySelectorAll('[data-clm-schedule-undo="1"] button')].find((button) => button.textContent === 'Dismiss');
	dismiss.focus();
	dismiss.click();
	assert.equal(harness.content.querySelector('[data-clm-schedule-undo="1"]'), null);
	assert.equal(harness.doc.activeElement, harness.content.querySelector('[data-clm-schedule-edit-mode="1"]'), 'Dismiss leaves the focus on the switch above');

	const handled = harness.content.querySelector('[data-clm-publisher-notices="1"] button');
	handled.focus();
	handled.click();
	await waitFor(() => harness.content.querySelector('[data-clm-publisher-notices="1"]') === null, 'the notice handled');
	await waitFor(() => harness.lastMessage()?.text === 'Notice marked handled.', 'the result said');
	assert.equal(harness.doc.activeElement, harness.messageNode, 'the words take the focus from the button that went');

	// The next week has nothing in it: the drawing ends early, and the focus still stays in the week bar.
	const next = harness.content.querySelector('[data-clm-schedule-week="next"]');
	next.focus();
	next.click();
	assert.ok(harness.content.textContent.includes('No schedule items for this week.'));
	assert.equal(harness.doc.activeElement?.dataset?.clmScheduleWeek, 'next');
});

test('K38: requiredScopeForPath lists the writes checked before they are sent, and an Undo is not sent once the scope is gone', async (t) => {
	const { admin } = await loadModules(t);
	assert.deepEqual(admin.requiredScopeForPath('weeks/w-1/revisions/r-1/restore'), ['schedule:swap']);
	assert.deepEqual(admin.requiredScopeForPath('service-schedule/revisions/r-1/restore'), ['service-schedule:swap']);
	assert.deepEqual(admin.requiredScopeForPath('support-roster/revisions/r-1/restore'), ['support-roster:swap']);
	assert.deepEqual(admin.requiredScopeForPath('assignment-notices/n-1/handled'), ['schedule:read']);
	for (const path of ['public-talks/t-1/hospitality', 'away-dates', 'away-dates/remove', 'assignment-notices', 'assignment-notices/n-1/withdraw']) {
		assert.deepEqual(admin.requiredScopeForPath(path), ['assignments:self'], path);
	}
	for (const path of ['field-service-meetings/arrangements', 'shepherding-calls', 'group-visits/generate', 'connect-links', 'self-emergency-info']) {
		assert.equal(admin.requiredScopeForPath(path), null, path);
	}

	const narrowed = ['schedule:read'];
	let current = SWAP_SCOPES;
	const schedule = liveSchedule();
	schedule.publisherNotices = [structuredClone(requestsFixture.requests.publisherNotices[0])];
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') return meAnswer(current);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json(schedule);
			if (route === 'parts/part-chairman/candidates') return json(CHAIRMAN_CANDIDATES);
			if (route === 'assignment-slots' && method === 'PUT') {
				return json({ success: true, undo: { weekId: 'week-fixture-1', revisionId: 'rev-before-swap', stateToken: TOKEN_A } });
			}
			if (route === 'assignment-notices/notice-open-1/handled') {
				// WordPress took schedule:swap from this device meanwhile.
				current = narrowed;
				return refusal(403, 'clm_mobile_scope_forbidden', 'This device is not allowed to perform that action.');
			}
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await openSchedule(harness);
	await swapChairman(harness);
	await waitFor(() => harness.content.querySelector('[data-clm-schedule-undo="1"]') !== null, 'the Undo banner');
	harness.content.querySelector('[data-clm-publisher-notices="1"] button').click();
	await waitFor(() => harness.lastMessage()?.text.startsWith('Your responsibilities changed'), 'the narrowed scopes picked up');

	harness.content.querySelector('[data-clm-schedule-undo="1"] button').click();
	await tick(60);
	assert.equal(harness.count('weeks/week-fixture-1/revisions/rev-before-swap/restore', 'POST'), 0, 'no Undo is sent without schedule:swap');
	assert.ok(harness.lastMessage().text.startsWith('Your responsibilities changed'));
});

/* The second review of lane w1. */

/** A schedule fetch for one chairman swap whose PUT answers a receipt per swap (rev-1, rev-2 …). */
function undoFetch(restore, { schedule = () => json(liveSchedule()), history = null } = {}) {
	let swaps = 0;
	return async (call) => {
		const { route, method } = call;
		if (route === 'me') return meAnswer(SWAP_SCOPES);
		if (route === 'territory-servant') return json({}, 404);
		if (route === 'schedule') return schedule();
		if (route === 'parts/part-chairman/candidates') return json(CHAIRMAN_CANDIDATES);
		if (route === 'assignment-slots' && method === 'PUT') {
			swaps += 1;
			return json({ success: true, undo: { weekId: 'week-fixture-1', revisionId: `rev-${swaps}`, stateToken: TOKEN_A } });
		}
		if (history && route === 'weeks/week-fixture-1/revisions' && method === 'GET') return history();
		const restoring = /^weeks\/week-fixture-1\/revisions\/([^/]+)\/restore$/.exec(route);
		if (restoring && method === 'POST') return restore(restoring[1], call.body);
		return json({ message: `Unhandled ${route}` }, 404);
	};
}

const editModeSwitch = (harness) => harness.content.querySelector('[data-clm-schedule-edit-mode="1"]');
const undoButton = (harness) => [...harness.content.querySelectorAll('[data-clm-schedule-undo="1"] button')].find((button) => button.textContent === 'Undo');

test('Review w1: while an Undo saves, the Edit mode switch waits with the buttons, so no second Undo is drawn to send', async (t) => {
	const answer = deferred();
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: undoFetch(async (revisionId) => {
			if (revisionId === 'rev-1') await answer.promise;
			return json({ checkpointRevisionId: 'rev-checkpoint', stateToken: TOKEN_B });
		}),
	});
	await openSchedule(harness);
	await swapChairman(harness);
	await waitFor(() => undoButton(harness) !== undefined && !undoButton(harness).disabled, 'the Undo banner');
	assert.equal(editModeSwitch(harness).disabled, false);

	undoButton(harness).click();
	await waitFor(() => harness.count('weeks/week-fixture-1/revisions/rev-1/restore', 'POST') === 1, 'the Undo sent');
	const shown = editModeSwitch(harness);
	assert.equal(shown.disabled, true, 'the switch waits for the answer');
	shown.click();
	assert.equal(shown.checked, true, 'a tap leaves Edit mode on');
	assert.equal(editModeSwitch(harness), shown, 'nothing was drawn again');
	assert.equal(undoButton(harness).disabled, true);

	answer.resolve();
	await waitFor(() => harness.lastMessage()?.text === 'Change undone.', 'the Undo answered');
	assert.equal(editModeSwitch(harness).disabled, false, 'the switch is back');
	assert.equal(harness.count('weeks/week-fixture-1/revisions/rev-1/restore', 'POST'), 1, 'one Undo went out');
});

test('Review w1: a version restored from Change history keeps the Edit mode switch off until the schedule has loaded again', async (t) => {
	let reload = null;
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: undoFetch(
			async () => json({ checkpointRevisionId: 'rev-checkpoint', stateToken: TOKEN_B }),
			{
				schedule: async () => {
					if (reload) await reload.promise;
					return json(liveSchedule());
				},
				history: () => json({
					stateToken: TOKEN_C,
					revisions: [{ id: 'rev-wk-1', action: 'before_reassign', actorName: 'Chris Coordinator', createdAt: '2030-01-07 09:00:00', assignmentCount: 5, restorable: true }],
				}),
			}
		),
	});
	await openSchedule(harness);
	editModeSwitch(harness).checked = true;
	editModeSwitch(harness).dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	harness.contentButton('Change history').click();
	await waitFor(() => harness.dialog()?.querySelector('.clm-revision-list') !== null, 'the versions');
	harness.dialogButton('Restore this version').click();
	await waitFor(() => harness.dialogButton('Restore version') !== undefined, 'the restore step');
	reload = deferred();
	const loads = harness.count('schedule');
	harness.dialogButton('Restore version').click();
	await waitFor(() => harness.dialog() === null && harness.count('schedule') === loads + 1, 'the dialog closed, the schedule asked for');
	const shown = editModeSwitch(harness);
	assert.equal(shown.disabled, true, 'the switch waits for the schedule');
	shown.click();
	assert.equal(shown.checked, true);
	assert.equal(editModeSwitch(harness), shown, 'nothing was drawn again');

	reload.resolve();
	await waitFor(() => harness.lastMessage()?.text === 'Earlier schedule version restored.', 'the restore said');
	assert.equal(editModeSwitch(harness).disabled, false);
	assert.ok(harness.content.querySelector('[data-clm-schedule-undo="1"]').textContent.startsWith('Restored earlier version.'));
});

test('Review w1: an Undo refused after the same Undo was done meanwhile neither takes the next Undo away nor says it failed', async (t) => {
	const first = deferred();
	const second = deferred();
	let sent = 0;
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: undoFetch(async (revisionId) => {
			if (revisionId === 'rev-checkpoint') return json({ checkpointRevisionId: 'rev-checkpoint-2', stateToken: TOKEN_C });
			sent += 1;
			if (sent === 1) {
				await first.promise;
				return json({ checkpointRevisionId: 'rev-checkpoint', stateToken: TOKEN_B });
			}
			await second.promise;
			return refusal(409, 'clm_stale_schedule_week', 'This week changed in another window. Reload it before trying again.');
		}),
	});
	await openSchedule(harness);
	await swapChairman(harness);
	await waitFor(() => undoButton(harness) !== undefined && !undoButton(harness).disabled, 'the Undo banner');
	undoButton(harness).click();
	await waitFor(() => sent === 1, 'the Undo sent');

	// Were the switch turned regardless (it is off while saving), a second Undo of the same receipt goes out.
	const shown = editModeSwitch(harness);
	shown.disabled = false;
	shown.checked = false;
	shown.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	undoButton(harness).click();
	await waitFor(() => sent === 2, 'the same Undo sent again');

	first.resolve();
	await waitFor(() => harness.lastMessage()?.text === 'Change undone.', 'the first Undo done');
	const said = harness.messages.length;
	second.resolve();
	await tick(80);
	assert.deepEqual(harness.messages.slice(said).filter((entry) => entry.kind === 'error'), [], 'the late refusal says nothing failed');
	const banner = harness.content.querySelector('[data-clm-schedule-undo="1"]');
	assert.ok(banner?.textContent.startsWith('Undid last schedule change.'), 'the next Undo is still offered');

	undoButton(harness).click();
	await waitFor(() => harness.count('weeks/week-fixture-1/revisions/rev-checkpoint/restore', 'POST') === 1, 'the next Undo sent');
	const redo = harness.calls.find((call) => call.route === 'weeks/week-fixture-1/revisions/rev-checkpoint/restore');
	assert.deepEqual(redo.body, { expectedToken: TOKEN_B });
});

test('Review w1: an Undo refused with WordPress\'s own 404 says its words, and one without the route asks for the plugin update, as Android', async (t) => {
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: undoFetch(async (revisionId) => (revisionId === 'rev-1'
			? refusal(404, 'clm_not_found', 'Week not found.')
			: refusal(404, 'rest_no_route', 'No route was found matching the URL and request method.'))),
	});
	await openSchedule(harness);

	await swapChairman(harness);
	await waitFor(() => undoButton(harness) !== undefined && !undoButton(harness).disabled, 'the first Undo banner');
	let loads = harness.count('schedule');
	undoButton(harness).click();
	await waitFor(() => harness.lastMessage()?.kind === 'error', 'the first refusal said');
	assert.equal(harness.lastMessage().text, 'Week not found.');
	assert.equal(harness.content.querySelector('[data-clm-schedule-undo="1"]'), null, 'an Undo that cannot work goes');
	assert.ok(harness.count('schedule') > loads, 'the schedule was loaded again');

	await swapChairman(harness);
	await waitFor(() => undoButton(harness) !== undefined && !undoButton(harness).disabled, 'the second Undo banner');
	loads = harness.count('schedule');
	undoButton(harness).click();
	await waitFor(() => harness.lastMessage()?.kind === 'error', 'the second refusal said');
	assert.equal(harness.lastMessage().text, 'Update the WordPress plugin to undo changes from the app. You can still restore the earlier version from the WordPress Schedule page’s history.');
	assert.equal(harness.content.querySelector('[data-clm-schedule-undo="1"]'), null);
	assert.ok(harness.count('schedule') > loads);
});

test('Review w1: Change history says why its versions could not be read or loaded in place of the loading words', async (t) => {
	let answer = 'unreadable';
	const harness = await mountShell(t, {
		scopes: SWAP_SCOPES,
		fetchHandler: undoFetch(async () => json({}, 500), {
			history: () => {
				if (answer === 'gone') return refusal(404, 'clm_not_found', 'Week not found.');
				if (answer === 'no route') return refusal(404, 'rest_no_route', 'No route was found matching the URL and request method.');
				return json({
					stateToken: TOKEN_C,
					revisions: [{ id: 'rev-wk-1', action: 'before_reassign', actorName: 'Chris Coordinator', createdAt: '2030-01-07 09:00:00', assignmentCount: -1, restorable: true }],
				});
			},
		}),
	});
	await openSchedule(harness);
	editModeSwitch(harness).checked = true;
	editModeSwitch(harness).dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));

	const expectations = [
		['unreadable', 'Invalid schedule version assignment count.'],
		['gone', 'Week not found.'],
		['no route', 'Update the WordPress plugin to see change history in the app. The history is still available on the WordPress Schedule page.'],
	];
	for (const [kind, words] of expectations) {
		answer = kind;
		harness.contentButton('Change history').click();
		await waitFor(() => harness.dialogProblem() !== null && harness.dialogProblem().hidden === false, `the ${kind} answer said`);
		assert.equal(harness.dialogProblem().textContent, words, kind);
		assert.equal(harness.dialog().textContent.includes('Loading change history…'), false, `${kind}: no longer loading`);
		assert.equal(harness.dialog().querySelector('.clm-revision-list'), null);
		harness.dialogButton('Close').click();
		assert.equal(harness.dialog(), null);
	}
});

test('Review w1: after a start without a connection, a Refresh whose territory servant answer fails keeps Territory for the maps until WordPress answers', async (t) => {
	const scopes = ['schedule:read', 'assignments:self'];
	const net = { online: false, servant: 'fails' };
	const harness = await mountShell(t, {
		scopes,
		offline: offlineStore({
			snapshots: {
				participant: { deviceId, mode: 'admin', scopes, wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false, participant: null },
			},
			maps: [SAVED_MAP],
		}),
		fetchHandler: async ({ route }) => {
			if (!net.online) throw new TypeError('Load failed');
			if (route === 'me') return meAnswer(scopes, { wpRole: 'clm_secretary', wpRoleLabel: 'Secretary' });
			if (route === 'territory-servant') {
				return net.servant === 'fails'
					? refusal(503, 'clm_unavailable', 'WordPress is busy.')
					: refusal(403, 'clm_territory_servant_required', 'Only a territory servant can do this.');
			}
			if (route === 'schedule') return json(liveSchedule());
			if (route === 'assignments') return json(overviewAnswer());
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'e'.repeat(64) });
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await waitFor(() => harness.navLabels().length > 0, 'the offline start');
	assert.ok(harness.navLabels().includes('Maps'), 'the downloaded maps have a tab');

	net.online = true;
	const said = harness.messages.length;
	harness.refresh.click();
	await waitFor(() => harness.messages.slice(said).some((entry) => entry.text.startsWith('Overview updated.')), 'the Refresh reached WordPress');
	await tick();
	assert.ok(harness.count('territory-servant') >= 1, 'the servant was asked');
	assert.ok(harness.navLabels().includes('Maps'), 'no answer yet: the maps keep Territory');

	net.servant = 'answered';
	const asked = harness.count('territory-servant');
	harness.refresh.click();
	await waitFor(() => harness.count('territory-servant') > asked, 'the servant asked again');
	await waitFor(() => !harness.navLabels().includes('Maps'), 'WordPress\'s answer decides');
});

/** A Secretary without territories:cards:read whose downloaded maps keep Territory after a start without a connection. */
async function mountMapsKeptTerritory(t, net, { refresh = true } = {}) {
	const scopes = ['schedule:read', 'assignments:self'];
	const pruned = [];
	const store = offlineStore({
		snapshots: {
			participant: { deviceId, mode: 'admin', scopes, wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false, participant: null },
		},
		maps: [SAVED_MAP],
	});
	store.pruneForScopes = async (_scopes, keepMaps) => { pruned.push(keepMaps); };
	const harness = await mountShell(t, {
		scopes,
		offline: store,
		fetchHandler: async ({ route }) => {
			if (!net.online) throw new TypeError('Load failed');
			if (route === 'me') return meAnswer(scopes, { wpRole: 'clm_secretary', wpRoleLabel: 'Secretary' });
			if (route === 'territory-servant') {
				return net.servant === 'fails'
					? refusal(503, 'clm_unavailable', 'WordPress is busy.')
					: refusal(403, 'clm_territory_servant_required', 'Only a territory servant can do this.');
			}
			if (route === 'territory-cards') return refusal(403, 'clm_mobile_scope_forbidden', 'This device is not allowed to perform that action.');
			if (route === 'schedule') return json(liveSchedule());
			if (route === 'assignments') return json(overviewAnswer());
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'e'.repeat(64) });
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await waitFor(() => harness.navLabels().length > 0, 'the offline start');
	assert.ok(harness.navLabels().includes('Maps'), 'the downloaded maps have a tab');
	net.online = true;
	if (!refresh) return { harness, pruned };
	const said = harness.messages.length;
	harness.refresh.click();
	await waitFor(() => harness.messages.slice(said).some((entry) => entry.text.startsWith('Overview updated.')), 'the Refresh reached WordPress');
	await tick();
	assert.ok(harness.navLabels().includes('Maps'), 'no servant answer yet: the maps keep Territory');
	return { harness, pruned };
}

test('Review w1 round 3: a "not a servant" answer that comes through Territory\'s own load takes Territory away without asking for the cards', async (t) => {
	const net = { online: false, servant: 'fails' };
	const { harness, pruned } = await mountMapsKeptTerritory(t, net);

	net.servant = 'answered';
	const asked = harness.count('territory-servant');
	harness.clickNav('Maps');
	await waitFor(() => harness.count('territory-servant') > asked, 'the servant asked by Territory');
	await waitFor(() => !harness.navLabels().includes('Maps'), 'WordPress\'s answer takes Territory away');
	await waitFor(() => harness.navButtons().some((button) => button.getAttribute('aria-current') === 'page'), 'the first tab shown');
	assert.equal(harness.count('territory-cards'), 0, 'the cards this device may not read are not asked for');
	assert.equal(harness.navButtons().find((button) => button.getAttribute('aria-current') === 'page').textContent.trim(), 'Overview');
	// The message follows the first tab once the maps are removed, so wait for it.
	await waitFor(() => harness.messages.some((entry) => entry.text === 'This device can no longer manage territories.'), 'the "no longer manage" message');
	assert.equal(harness.messages.some((entry) => entry.text.startsWith('Your responsibilities changed')), false);
	assert.equal(pruned.at(-1), false, 'the maps go with Territory');
});

test('Review w1 round 3: while the servant answer still fails, the kept Territory shows the downloaded maps instead of asking for the cards', async (t) => {
	const net = { online: false, servant: 'fails' };
	const { harness, pruned } = await mountMapsKeptTerritory(t, net);

	const asked = harness.count('territory-servant');
	harness.clickNav('Maps');
	await waitFor(() => harness.count('territory-servant') > asked, 'the servant asked by Territory');
	await waitFor(() => harness.content.textContent.includes('Downloaded territory cards'), 'the downloaded maps');
	assert.equal(harness.count('territory-cards'), 0, 'the cards this device may not read are not asked for');
	assert.ok(harness.content.textContent.includes('#1'), 'the saved map is listed');
	assert.ok(harness.navLabels().includes('Maps'));
	assert.equal(harness.lastMessage().text, 'Showing downloaded territory maps. The territory servant tools could not be checked. Tap the refresh button at the top to try again.');
	assert.equal(pruned.includes(false), false, 'the maps stay on the device');

	// Refresh tries again: once WordPress answers, Territory follows that answer.
	net.servant = 'answered';
	const again = harness.count('territory-servant');
	harness.refresh.click();
	await waitFor(() => harness.count('territory-servant') > again, 'the servant asked again');
	await waitFor(() => !harness.navLabels().includes('Maps'), 'WordPress\'s answer takes Territory away');
	assert.equal(harness.count('territory-cards'), 0);
});

test('Review w1 round 4: a "not a servant" answer from a Refresh on another tab takes the kept maps away with Territory', async (t) => {
	const net = { online: false, servant: 'fails' };
	const { harness, pruned } = await mountMapsKeptTerritory(t, net);
	assert.equal(pruned.includes(false), false, 'no answer yet: the maps stay');

	net.servant = 'answered';
	const asked = harness.count('territory-servant');
	harness.refresh.click();
	await waitFor(() => harness.count('territory-servant') > asked, 'the servant asked again');
	await waitFor(() => !harness.navLabels().includes('Maps'), 'WordPress\'s answer takes Territory away');
	await waitFor(() => pruned.at(-1) === false, 'the maps go with Territory');
});

for (const servant of ['answered', 'fails']) {
	test(`Review w1 round 4: Territory tapped when the connection is back but before a Refresh (territory servant ${servant === 'answered' ? 'answers "not a servant"' : 'fails'}) shows the downloaded maps and never asks for the cards`, async (t) => {
		const net = { online: false, servant: 'fails' };
		const { harness, pruned } = await mountMapsKeptTerritory(t, net, { refresh: false });

		net.servant = servant;
		const asked = harness.count('territory-servant');
		harness.clickNav('Maps');
		await waitFor(() => harness.count('territory-servant') > asked, 'the servant asked by Territory');
		await waitFor(() => harness.content.textContent.includes('Downloaded territory cards'), 'the downloaded maps');
		assert.equal(harness.count('territory-cards'), 0, 'the cards this device may not read are not asked for');
		assert.ok(harness.content.textContent.includes('#1'), 'the saved map is listed');
		assert.ok(harness.navLabels().includes('Maps'), 'until a Refresh reaches WordPress');
		assert.equal(harness.lastMessage().text, 'Showing downloaded territory maps while offline. Tap the refresh button at the top when you are connected again.');
		assert.equal(harness.messages.some((entry) => entry.text.startsWith('Your responsibilities changed')), false);
		assert.equal(pruned.includes(false), false, 'the maps stay on the device');
	});
}

test('Review w1 round 4: while WordPress is reached but the servant answer fails, the downloaded maps do not say the device is offline', async (t) => {
	const net = { online: false, servant: 'fails' };
	const { harness } = await mountMapsKeptTerritory(t, net);

	harness.clickNav('Maps');
	await waitFor(() => harness.content.textContent.includes('Downloaded territory cards'), 'the downloaded maps');
	const banner = harness.content.querySelector('.clm-offline-banner');
	assert.ok(banner, 'the saved-copy banner');
	assert.equal(banner.textContent.includes('Offline'), false, banner.textContent);
	assert.ok(banner.textContent.includes('The territory servant tools could not be checked.'));

	// Offline again: the same maps now say so.
	net.online = false;
	const asked = harness.count('territory-servant');
	harness.refresh.click();
	await waitFor(() => harness.count('territory-servant') > asked && harness.lastMessage().text.includes('while offline'), 'the offline maps');
	assert.ok(harness.content.querySelector('.clm-offline-banner').textContent.startsWith('Offline'));
	assert.equal(harness.count('territory-cards'), 0);
});

/* The midweek meeting's auxiliary classrooms (contracts/fixtures/mobile-schedule-classrooms-v1.json). */

/** The Schedule of the two-classroom fixture in Edit mode; every save answers with an Undo. */
async function mountClassrooms(t, { scopes = SWAP_SCOPES, routes = {} } = {}) {
	const harness = await mountShell(t, {
		scopes,
		fetchHandler: async (call) => {
			const { route, method } = call;
			if (routes[route]) return routes[route](call);
			if (route === 'me') return meAnswer(scopes);
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'assignments') return json(classroomsFixture.counselorAssignments);
			if (route === 'schedule') return json(classroomsFixture.schedule);
			if (/^parts\/[^/]+\/candidates$/.test(route)) return json(CHAIRMAN_CANDIDATES);
			if (route === 'assignment-slots' && method === 'PUT') {
				return json({ success: true, undo: { weekId: 'week-fixture-1', revisionId: 'rev-before-swap', stateToken: TOKEN_A } });
			}
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	if (harness.navLabels().includes('Overview')) harness.clickNav('Schedule');
	await openSchedule(harness);
	const editSwitch = harness.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	editSwitch.checked = true;
	editSwitch.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	return harness;
}

const swapBodies = (harness) => harness.calls.filter((call) => call.route === 'assignment-slots').map((call) => call.body);

test('the Schedule asks for the auxiliary classrooms\' slots, and each of its rows and buttons names its room', async (t) => {
	const harness = await mountClassrooms(t, { scopes: SELF_SWAP_SCOPES });
	const { queryKeys, classroomsQuery, slipsQuery, meetingsQuery, draftsQuery } = classroomsFixture.routes.schedule;
	const { query } = harness.calls.find((call) => call.route === 'schedule');
	assert.deepEqual(Object.keys(query).sort(), [...queryKeys].sort());
	assert.equal(query[classroomsQuery.key], classroomsQuery.value);
	assert.equal(query[slipsQuery.key], slipsQuery.value);
	assert.equal(query[meetingsQuery.key], meetingsQuery.value);
	assert.equal(query[draftsQuery.key], draftsQuery.value);
	assert.equal('classrooms' in harness.calls.find((call) => call.route === 'assignments').query, false);

	const labels = [...harness.content.querySelectorAll('.clm-assignment-category')].map((node) => node.textContent);
	for (const label of [
		'Chairman (Main hall)', 'Counselor (Auxiliary classroom 1)',
		'Student (Main hall)', 'Student (Auxiliary classroom 1)', 'Student (Auxiliary classroom 2)',
		'Speaker (Main hall)', 'Speaker (Auxiliary classroom 1)',
		'Assistant (Main hall)', 'Assistant (Auxiliary classroom 1)',
	]) assert.ok(labels.includes(label), label);
	assert.ok(labels.includes('Speaker'), 'a part only in the main hall names no room');

	const buttons = [...harness.content.querySelectorAll('button')].map((button) => button.textContent);
	assert.ok(buttons.includes('Change speaker (main hall) assignment'));
	assert.ok(buttons.includes('Change speaker (auxiliary classroom 1) assignment'));
	assert.ok(buttons.includes('Assign student (auxiliary classroom 1)'));
	assert.deepEqual(buttons.filter((text) => text.includes('auxiliary classroom 2')), ['Clear student (auxiliary classroom 2) assignment'], 'a name left in a room no longer in use can only be cleared');
});

test('a name left in a classroom no longer in use is cleared there', async (t) => {
	const harness = await mountClassrooms(t);
	harness.contentButton('Clear student (auxiliary classroom 2) assignment').click();
	await waitFor(() => harness.dialog()?.textContent.includes('Clear: Starting a Conversation, Student (Auxiliary classroom 2)'), 'the question');
	assert.ok(harness.dialog().textContent.includes('Morgan Example will be removed'));
	harness.dialogButton('Clear assignment').click();
	await waitFor(() => swapBodies(harness).length === 1, 'the clear sent');
	const left = classroomsFixture.schedule.weeks[0].parts.find((part) => part.id === 'part-demonstration').assignmentSlots.at(-1);
	assert.deepEqual(swapBodies(harness)[0], {
		meetingPartId: 'part-demonstration',
		role: 'student',
		classroom: 'aux_2',
		participantId: null,
		expectedAssignmentId: left.assignment.id,
		expectedParticipantId: left.assignment.participantId,
	});
	await waitFor(() => harness.lastMessage()?.kind === 'success', 'the result');
});

test('a ministry student talk in an auxiliary classroom is assigned there, and its dialog, review and result name the room', async (t) => {
	const harness = await mountClassrooms(t);
	harness.contentButton('Change speaker (auxiliary classroom 1) assignment').click();
	await waitFor(() => harness.doc.querySelectorAll('input[name="clm-swap-candidate"]').length === 2, 'the names');
	const asked = harness.calls.find((call) => call.route === 'parts/part-ministry-talk/candidates').query;
	assert.deepEqual(asked, { role: 'speaker', classroom: 'aux_1', includeSameWeekConflicts: '1' });
	assert.deepEqual(Object.keys(asked).sort(), [...classroomsFixture.routes.candidates.queryKeys].sort());
	assert.ok(harness.dialog().textContent.includes('Replace: Talk (Auxiliary classroom 1)'));
	assert.ok(harness.dialog().textContent.includes('Currently assigned: Riley Example'));

	harness.doc.querySelector('input[value="participant-blake"]').click();
	harness.dialogButton('Review change').click();
	await waitFor(() => harness.dialogButton('Save change') !== undefined, 'the review step');
	assert.ok(harness.dialog().textContent.includes('Review: Talk (Auxiliary classroom 1)Replace Riley Example with Blake Example?'));
	harness.dialogButton('Save change').click();
	await waitFor(() => harness.lastMessage()?.kind === 'success', 'the result');
	assert.equal(harness.lastMessage().text, 'Change saved for Auxiliary classroom 1.');
	assert.ok(harness.content.querySelector('[data-clm-schedule-undo="1"]').textContent.startsWith('Change saved for Auxiliary classroom 1.'));
	const [body] = swapBodies(harness);
	assert.deepEqual(body, {
		meetingPartId: 'part-ministry-talk',
		role: 'speaker',
		classroom: 'aux_1',
		participantId: 'participant-blake',
		expectedAssignmentId: 'assignment-talk-aux-1',
		expectedParticipantId: 'participant-riley',
	});
	assert.ok(Object.keys(body).every((key) => classroomsFixture.routes.swap.bodyKeys.includes(key)));
});

test('clearing an auxiliary classroom\'s name clears that room only, and the main hall is sent without a room', async (t) => {
	const harness = await mountClassrooms(t);
	harness.contentButton('Change speaker (auxiliary classroom 1) assignment').click();
	await waitFor(() => harness.dialogButton('Clear assignment') !== undefined, 'the clear button');
	harness.dialogButton('Clear assignment').click();
	await waitFor(() => harness.dialog()?.textContent.includes('Clear: Talk (Auxiliary classroom 1)'), 'the question');
	harness.dialogButton('Clear assignment').click();
	await waitFor(() => swapBodies(harness).length === 1, 'the clear sent');
	assert.deepEqual(swapBodies(harness)[0], {
		meetingPartId: 'part-ministry-talk',
		role: 'speaker',
		classroom: 'aux_1',
		participantId: null,
		expectedAssignmentId: 'assignment-talk-aux-1',
		expectedParticipantId: 'participant-riley',
	});
	await waitFor(() => harness.lastMessage()?.kind === 'success', 'the result');

	// A plugin from before auxiliary classrooms refuses a key it doesn't know.
	harness.contentButton('Change speaker (main hall) assignment').click();
	await waitFor(() => harness.doc.querySelectorAll('input[name="clm-swap-candidate"]').length === 2, 'the main hall\'s names');
	assert.equal('classroom' in harness.calls.filter((call) => call.route === 'parts/part-ministry-talk/candidates').at(-1).query, false);
	harness.doc.querySelector('input[value="participant-blake"]').click();
	harness.dialogButton('Review change').click();
	await waitFor(() => harness.dialogButton('Save change') !== undefined, 'the review step');
	harness.dialogButton('Save change').click();
	await waitFor(() => swapBodies(harness).length === 2, 'the change sent');
	assert.equal('classroom' in swapBodies(harness)[1], false);
	await waitFor(() => harness.lastMessage()?.text === 'Change saved.', 'the plain result');
});

test('a counselor who may only be cleared is removed as the counselor, not from the chairman\'s part', async (t) => {
	const schedule = structuredClone(classroomsFixture.schedule);
	const counselor = schedule.weeks[0].parts[0].assignmentSlots[1];
	assert.equal(counselor.role, 'counselor');
	counselor.canChange = false;
	const harness = await mountClassrooms(t, { routes: { schedule: () => json(schedule) } });
	harness.contentButton('Clear counselor (auxiliary classroom 1) assignment').click();
	await waitFor(() => harness.dialog() !== null, 'the question');
	assert.ok(harness.dialog().textContent.includes('Clear: Auxiliary Classroom Counselor (Auxiliary classroom 1)Jordan Example will be removed.'));
	harness.dialogButton('Clear assignment').click();
	await waitFor(() => harness.lastMessage()?.text === 'Change saved for Auxiliary classroom 1.', 'the result');
	assert.equal(swapBodies(harness)[0].classroom, 'aux_1');
});

test('a counselor\'s own assignment on the Overview has his title and his room', async (t) => {
	const harness = await mountShell(t, {
		scopes: SELF_SWAP_SCOPES,
		fetchHandler: async ({ route }) => {
			if (route === 'me') return meAnswer(SELF_SWAP_SCOPES);
			if (route === 'assignments') return json(classroomsFixture.counselorAssignments);
			return json({}, 404);
		},
	});
	const [part] = classroomsFixture.counselorAssignments.overview.items;
	await openOwnRow(harness, `own:part:${part.id}`);
	const dialog = harness.dialog();
	assert.equal(dialog.querySelector('h2').textContent, 'Auxiliary Classroom Counselor');
	assert.equal(dialog.querySelector('.clm-assignment-context').textContent, 'Thursday meeting · Auxiliary classroom 1');
	assert.equal(dialog.textContent.includes('Chairman'), false);
	assert.equal(harness.content.textContent.includes('Chairman'), false);
});

test('a student\'s own assignment on an administrator\'s Overview has the study point', async (t) => {
	const harness = await mountShell(t, {
		scopes: SELF_SWAP_SCOPES,
		fetchHandler: async ({ route }) => {
			if (route === 'me') return meAnswer(SELF_SWAP_SCOPES);
			if (route === 'assignments') return json(classroomsFixture.studentAssignments);
			return json({}, 404);
		},
	});
	const [part] = classroomsFixture.studentAssignments.overview.items;
	await openOwnRow(harness, `own:part:${part.id}`);
	assert.deepEqual(
		[...harness.dialog().querySelectorAll('.clm-assignment-context')].map((node) => node.textContent),
		['Thursday meeting · Auxiliary classroom 1', 'Study point: th study 7']
	);
});
