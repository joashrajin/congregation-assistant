// Node-native JSDOM tests of the web app's Shepherding calls with Date TBD, two visitors and
// several visited publishers (plugin 0.1.232): the bundle and the Overview's GET /assignments ask
// for undated calls only with a core that reads them, Mark done only on dated calls, a TBD call stays planned or postponed, a
// call saved before two visitors were required can still be moved, unticking Date TBD gives the
// call its own date back, and the shell still saves through a core from before 0.1.232.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { coreWithoutSharedUiBuilders, SHARED_UI_BUILDER_EXPORTS } from './support/older-core.mjs';

const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const shepFixture = fixture('mobile-shepherding-v1.json');
const visitsFixture = fixture('mobile-group-visits-v1.json');
const scheduleFixture = fixture('mobile-schedule-v2.json');

const origin = 'https://example.test';
const deviceId = 'admin-shepherding-tbd-device';

/*
 * A page opened before plugin 0.1.232 keeps that ./core while the newer shell is loaded. This
 * stands in for it: everything as now, except none of the shared UI builders (core-current.mjs
 * is today's core without them, see support/older-core.mjs), no groupShepherdingHouseholds or last visits, a
 * parser that refuses a call with no date (and gives calls no households), and the save builder
 * as 0.1.231 had it (shortened): one dated call, one publisher.
 */
const OLDER_CORE = `
import * as current from './core-current.mjs';
export * from './core-current.mjs';
export const groupShepherdingHouseholds = undefined;
export const parseShepherdingOverview = undefined;
export const shepherdingOverviewView = undefined;
export function parseShepherdingBundle(raw) {
	for (const call of (raw && Array.isArray(raw.calls)) ? raw.calls : []) {
		if (typeof call?.visitDate !== 'string') throw new Error('Invalid shepherding visit date.');
	}
	const parsed = current.parseShepherdingBundle(raw);
	return { ...parsed, calls: parsed.calls.map(({ households, ...call }) => call) };
}
export function buildShepherdingCallSavePayload(draft, original = null) {
	if (!/^\\d{4}-\\d{2}-\\d{2}$/.test(String(draft.visitDate ?? ''))) return { error: 'Choose the date of the visit.', payload: null };
	if (!draft.householdParticipantId) return { error: 'Choose who is visited.', payload: null };
	const visitorIds = [...new Set((draft.visitorIds || []).filter(Boolean))];
	if (visitorIds.length < 1) return { error: 'Choose at least one brother to go.', payload: null };
	if (visitorIds.length > 6) return { error: 'Choose up to 6 brothers.', payload: null };
	const notes = (draft.notes || '').trim();
	if (!original) {
		return { error: null, payload: { visitDate: draft.visitDate, householdParticipantId: draft.householdParticipantId, status: draft.status, visitorParticipantIds: visitorIds, notes } };
	}
	const payload = { id: original.id, rowVersion: original.rowVersion };
	let changed = false;
	if (draft.visitDate !== original.visitDate) { payload.visitDate = draft.visitDate; changed = true; }
	if (draft.householdParticipantId !== original.householdParticipantId) { payload.householdParticipantId = draft.householdParticipantId; changed = true; }
	if (draft.status !== original.status) { payload.status = draft.status; changed = true; }
	const stored = new Set(original.visitors.map((v) => v.participantId));
	if (visitorIds.length !== stored.size || visitorIds.some((id) => !stored.has(id))) { payload.visitorParticipantIds = visitorIds; changed = true; }
	if (notes !== (original.notes || '').trim()) { payload.notes = notes || null; changed = true; }
	return { error: null, payload: changed ? payload : null };
}
`;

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

async function loadAdminWebApp(t, olderCore) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-shepherding-tbd-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	const core = new URL('../assets/participant-web-core-v1.mjs', import.meta.url);
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		olderCore
			? Promise.all([
				writeFile(join(directory, 'core-current.mjs'), await coreWithoutSharedUiBuilders(), 'utf8'),
				writeFile(join(directory, 'core'), OLDER_CORE, 'utf8'),
			])
			: copyFile(core, join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

/** The Coordinator's administrator shell on Shepherding; [handler] answers the calls' routes. */
async function openShepherding(t, handler, { olderCore = false, scopes = ['schedule:read'], me = {}, schedule = null } = {}) {
	const admin = await loadAdminWebApp(t, olderCore);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-admin-panel" hidden>
			<header><button id="clm-admin-back" type="button" hidden><span>More</span></button><h1 id="clm-admin-title"></h1><p id="clm-admin-status"></p><button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button><button id="clm-admin-refresh" type="button"></button></header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });
	const calls = [];
	const previous = new Map();
	const globals = {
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
		navigator: { clipboard: { writeText: async () => {} } },
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const body = options.body ? JSON.parse(String(options.body)) : null;
			const method = options.method || 'GET';
			const query = Object.fromEntries(parsed.searchParams.entries());
			calls.push({ route, method, query, body });
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: null,
					canManageShepherding: true,
					...me,
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return schedule ? json(schedule) : json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
			return (await handler({ route, method, query, body })) ?? json({}, 404);
		},
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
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
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.232',
		helpers: { showMessage: () => {} },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	});
	t.after(() => {
		try {
			globalThis.document = dom.window.document;
			globalThis.HTMLElement = dom.window.HTMLElement;
			globalThis.CustomEvent = dom.window.CustomEvent;
			shell.unmount();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const dialog = () => doc.querySelector('.clm-admin-dialog');
	const within = (root, text) => (root ? [...root.querySelectorAll('button')].find((b) => b.textContent === text && !b.hidden) : undefined);
	const idle = () => [...doc.querySelectorAll('#clm-admin-nav button')].every((button) => !button.disabled);
	await shell.showTab('shepherding');
	await waitFor(() => idle() && content.querySelector('.clm-app-card') !== null, 'shepherding drawn');
	const card = (title) => [...content.querySelectorAll('.clm-app-card:not([hidden])')].find((node) => node.querySelector('.clm-assignment-title')?.textContent === title);
	return {
		calls,
		content,
		dialog,
		idle,
		card,
		cardButton: (title, text) => within(card(title), text),
		pageButton: (text) => within(content, text),
		dialogButton: (text) => within(dialog(), text),
		field: (label) => {
			const wrap = [...(dialog()?.querySelectorAll('label.clm-app-field') ?? [])]
				.find((node) => node.querySelector('span')?.textContent === label);
			return wrap?.querySelector('input, select, textarea') ?? null;
		},
		dateInput: () => dialog()?.querySelector('input[type="date"]') ?? null,
		tbdBox: () => dialog()?.querySelector('input[name="visitDateTbd"]') ?? null,
		box: (list, id) => dialog()?.querySelector(`.${list} input[value="${id}"]`) ?? null,
		dialogError: () => {
			const problem = dialog()?.querySelector('.clm-app-notice--error[role="alert"]');
			return problem && !problem.hidden ? problem.textContent : '';
		},
		set: (control, value, kind = control.tagName === 'SELECT' ? 'change' : 'input') => {
			control.value = value;
			control.dispatchEvent(new dom.window.Event(kind, { bubbles: true }));
		},
		puts: () => calls.filter((c) => c.route === 'shepherding-calls' && c.method === 'PUT').map((c) => c.body),
		gets: () => calls.filter((c) => c.route === 'shepherding-calls' && c.method === 'GET'),
		assignmentGets: () => calls.filter((c) => c.route === 'assignments' && c.method === 'GET'),
		showTab: (id) => shell.showTab(id),
	};
}

/** Answers the calls with [bundle] and saves every PUT as the call it names. */
function answering(bundle) {
	return ({ route, method, body }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(bundle);
		if (route === 'shepherding-calls' && method === 'PUT') {
			return json(bundle.calls.find((call) => call.id === body.id) ?? bundle.calls[0]);
		}
		return null;
	};
}

const TBD_TITLE = 'Dora Publisher and Sam Publisher';
const DATE_REQUIRED = 'Choose the visit date before marking the call done or cancelled.';

test('asks for the Date TBD calls with undated=1, and offers Mark done only on a dated call', async (t) => {
	const harness = await openShepherding(t, answering(structuredClone(shepFixture.bundle)));
	assert.deepEqual(harness.gets().map((c) => c.query), [{ undated: '1' }]);
	assert.ok(harness.card(TBD_TITLE), 'the Date TBD call is listed');
	assert.equal(harness.cardButton(TBD_TITLE, 'Mark done'), undefined, 'a TBD call is given its date before it is marked done');
	assert.ok(harness.cardButton(TBD_TITLE, 'Edit'));
	assert.ok(harness.cardButton('Dora Publisher', 'Mark done'), 'a dated planned call can be marked done');
});

test('a Date TBD call cannot be saved as completed or cancelled', async (t) => {
	const harness = await openShepherding(t, answering(structuredClone(shepFixture.bundle)));
	for (const status of ['completed', 'cancelled']) {
		harness.cardButton(TBD_TITLE, 'Edit').click();
		await waitFor(() => harness.field('Status') !== null, 'call editor opened');
		assert.equal(harness.tbdBox().checked, true);
		harness.set(harness.field('Status'), status);
		harness.dialogButton('Save call').click();
		await waitFor(() => harness.dialogError() !== '', 'the refusal');
		assert.equal(harness.dialogError(), DATE_REQUIRED);
		assert.deepEqual(harness.puts(), []);

		// With a date it may be.
		harness.tbdBox().click();
		harness.set(harness.dateInput(), '2027-01-10');
		harness.dialogButton('Save call').click();
		await waitFor(() => harness.puts().length === 1 && harness.idle(), 'the save');
		assert.deepEqual(harness.puts()[0], { id: 'shep-call-3', rowVersion: 1, visitDate: '2027-01-10', status });
		harness.calls.length = 0;
		await waitFor(() => harness.dialog() === null && harness.card(TBD_TITLE), 'the list again');
	}
});

test('unticking Date TBD gives the call its own date back, never today', async (t) => {
	const harness = await openShepherding(t, answering(structuredClone(shepFixture.bundle)));
	harness.cardButton('Dora Publisher', 'Edit').click();
	await waitFor(() => harness.field('Status') !== null, 'call editor opened');
	assert.equal(harness.dateInput().value, '2027-01-14');
	harness.tbdBox().click();
	assert.equal(harness.dateInput().value, '');
	assert.equal(harness.dateInput().disabled, true);
	harness.tbdBox().click();
	assert.equal(harness.dateInput().disabled, false);
	assert.equal(harness.dateInput().value, '2027-01-14', 'the stored date, not today (2027-01-11)');
	harness.set(harness.field('Notes (optional, encrypted)'), 'Bring two brochures');
	harness.dialogButton('Save call').click();
	await waitFor(() => harness.puts().length === 1 && harness.idle(), 'the save');
	assert.deepEqual(harness.puts()[0], { id: 'shep-call-1', rowVersion: 2, notes: 'Bring two brochures' });
	await waitFor(() => harness.dialog() === null, 'editor closed');

	// A call with no date yet gets today's.
	harness.cardButton(TBD_TITLE, 'Edit').click();
	await waitFor(() => harness.field('Status') !== null, 'TBD call editor opened');
	harness.tbdBox().click();
	assert.equal(harness.dateInput().value, shepFixture.bundle.today);
});

test('a call saved with one brother moves to another date or to Date TBD without choosing two', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	// shep-call-2 (Carl Elder alone, from before two were required), still to be done.
	bundle.calls[1].status = 'postponed';
	const harness = await openShepherding(t, answering(bundle));
	harness.pageButton('All').click();
	await waitFor(() => harness.card('Eve Publisher') !== undefined, 'all calls');
	harness.cardButton('Eve Publisher', 'Edit').click();
	await waitFor(() => harness.field('Status') !== null, 'call editor opened');
	harness.set(harness.dateInput(), '2027-02-01');
	harness.dialogButton('Save call').click();
	await waitFor(() => harness.puts().length === 1 && harness.idle(), 'the moved call');
	assert.deepEqual(harness.puts()[0], { id: 'shep-call-2', rowVersion: 1, visitDate: '2027-02-01' });
	await waitFor(() => harness.dialog() === null, 'editor closed');

	harness.pageButton('All').click();
	await waitFor(() => harness.card('Eve Publisher') !== undefined, 'all calls again');
	harness.cardButton('Eve Publisher', 'Edit').click();
	await waitFor(() => harness.field('Status') !== null, 'call editor opened again');
	harness.tbdBox().click();
	harness.dialogButton('Save call').click();
	await waitFor(() => harness.puts().length === 2 && harness.idle(), 'the call set to Date TBD');
	assert.deepEqual(harness.puts()[1], { id: 'shep-call-2', rowVersion: 1, visitDate: null });
	await waitFor(() => harness.dialog() === null, 'editor closed again');

	// Changing who goes still needs exactly two.
	harness.pageButton('All').click();
	await waitFor(() => harness.card('Eve Publisher') !== undefined, 'all calls a third time');
	harness.cardButton('Eve Publisher', 'Edit').click();
	await waitFor(() => harness.field('Status') !== null, 'call editor opened a third time');
	harness.box('clm-visitor-list', 'participant-elder-1').click();
	harness.box('clm-visitor-list', 'participant-servant-2').click();
	harness.dialogButton('Save call').click();
	await waitFor(() => harness.dialogError() !== '', 'the count refusal');
	assert.equal(harness.dialogError(), 'Choose two visiting brothers.');
	assert.equal(harness.puts().length, 2);
});

test('the stand-in older core lacks exactly the shared UI builders, so the tests below draw with the shell\'s own copies', async (t) => {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-older-core-exports-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'today.mjs')),
		writeFile(join(directory, 'older.mjs'), await coreWithoutSharedUiBuilders(), 'utf8'),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const today = Object.keys(await import(pathToFileURL(join(directory, 'today.mjs')).href));
	const older = new Set(Object.keys(await import(pathToFileURL(join(directory, 'older.mjs')).href)));
	assert.deepEqual(today.filter((name) => !older.has(name)).sort(), [...SHARED_UI_BUILDER_EXPORTS].sort());
	assert.equal(older.size, today.length - SHARED_UI_BUILDER_EXPORTS.length, 'nothing else is missing or added');
});

test('with a core from before plugin 0.1.232 the shell asks for dated calls only and still saves one publisher', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	// Without undated=1 WordPress sends dated calls only.
	bundle.calls = bundle.calls.filter((call) => call.visitDate !== null);
	const harness = await openShepherding(t, answering(bundle), { olderCore: true });
	assert.deepEqual(harness.gets().map((c) => c.query), [{}], 'no undated=1: that core cannot read a call with no date');
	assert.ok(harness.cardButton('Dora Publisher', 'Mark done'));

	harness.pageButton('Add shepherding call').click();
	await waitFor(() => harness.field('Status') !== null, 'add dialog opened');
	// That core has no shared pickers: the shell draws both lists itself, as before they moved into the core.
	const rows = (list) => [...harness.dialog().querySelectorAll(`.${list} label`)];
	const shown = (list) => rows(list).filter((row) => !row.hidden).map((row) => row.textContent);
	assert.doesNotMatch(harness.dialog().textContent, /out of date/);
	assert.deepEqual(shown('clm-household-list'), ['Dora Publisher — Group 1', 'Eve Publisher — Group 2', 'Sam Publisher — Group 1']);
	assert.deepEqual(shown('clm-visitor-list'), ['Alan Elder (elder)', 'Ben Servant (ministerial servant)', 'Carl Elder (elder)']);
	const legacyVisitorGroup = harness.dialog().querySelector('.clm-visitor-list').closest('fieldset');
	assert.ok(legacyVisitorGroup, 'legacy visiting brothers picker uses a fieldset');
	assert.equal(legacyVisitorGroup.className, 'clm-app-fieldset');
	assert.equal(legacyVisitorGroup.firstElementChild?.tagName, 'LEGEND');
	assert.equal(legacyVisitorGroup.firstElementChild?.textContent, 'Visiting brothers (2, at least one elder)');
	assert.match(legacyVisitorGroup.style.minWidth, /^0(px)?$/);
	const search = harness.dialog().querySelector('.clm-app-fieldset input[type="search"]');
	harness.set(search, 'éve');
	assert.deepEqual(shown('clm-household-list'), ['Eve Publisher — Group 2'], 'the filter ignores accents');
	harness.set(search, '');
	assert.equal(shown('clm-household-list').length, 3);
	harness.box('clm-household-list', 'participant-household-8').click();
	harness.box('clm-visitor-list', 'participant-elder-1').click();
	harness.box('clm-visitor-list', 'participant-elder-3').click();

	// Two publishers, or Date TBD, are more than that core can send: never sent short.
	harness.box('clm-household-list', 'participant-household-9').click();
	harness.dialogButton('Save call').click();
	await waitFor(() => harness.dialogError() !== '', 'the out-of-date refusal');
	assert.match(harness.dialogError(), /This web app is out of date\. Close it completely and reopen it/);
	harness.box('clm-household-list', 'participant-household-9').click();
	harness.tbdBox().click();
	harness.dialogButton('Save call').click();
	await waitFor(() => /out of date/.test(harness.dialogError()), 'the TBD refusal');
	assert.deepEqual(harness.puts(), []);

	harness.tbdBox().click();
	harness.dialogButton('Save call').click();
	await waitFor(() => harness.puts().length === 1 && harness.idle(), 'the save');
	assert.deepEqual(harness.puts()[0], {
		visitDate: shepFixture.bundle.today,
		householdParticipantId: 'participant-household-8',
		status: 'planned',
		visitorParticipantIds: ['participant-elder-1', 'participant-elder-3'],
		notes: '',
	});
	await waitFor(() => harness.dialog() === null, 'editor closed');

	// An edit that changes the publisher sends it as that core does.
	harness.cardButton('Dora Publisher', 'Edit').click();
	await waitFor(() => harness.field('Status') !== null, 'edit dialog opened');
	harness.box('clm-household-list', 'participant-household-9').click();
	harness.box('clm-household-list', 'participant-household-8').click();
	harness.dialogButton('Save call').click();
	await waitFor(() => harness.puts().length === 2 && harness.idle(), 'the edit');
	assert.deepEqual(harness.puts()[1], { id: 'shep-call-1', rowVersion: 2, householdParticipantId: 'participant-household-8' });
});

test('with a core from before plugin 0.1.232 a call whose publisher is no longer offered keeps him on a notes edit', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	bundle.calls = bundle.calls.filter((call) => call.visitDate !== null);
	// Dora Publisher (shep-call-1) has left: she is no longer offered to choose.
	bundle.households = bundle.households.filter((h) => h.id !== 'participant-household-9');
	// Ben Servant, who goes on that call, can no longer be chosen either.
	bundle.visitors = bundle.visitors.filter((v) => v.id !== 'participant-servant-2');
	const harness = await openShepherding(t, answering(bundle), { olderCore: true });
	harness.cardButton('Dora Publisher', 'Edit').click();
	await waitFor(() => harness.field('Status') !== null, 'edit dialog opened');
	const stored = harness.box('clm-household-list', 'participant-household-9');
	assert.ok(stored, 'the call\'s own publisher is listed');
	assert.equal(stored.checked, true);
	assert.match(stored.closest('label').textContent, /Dora Publisher \(not eligible now\)/);
	// He is listed first, ticked, so he can be taken off.
	const visitors = [...harness.dialog().querySelectorAll('.clm-visitor-list label')];
	assert.deepEqual(visitors.map((row) => row.textContent), ['Ben Servant (ministerial servant), not eligible now', 'Alan Elder (elder)', 'Carl Elder (elder)']);
	assert.deepEqual(visitors.map((row) => row.querySelector('input').checked), [true, true, false]);
	harness.set(harness.field('Notes (optional, encrypted)'), 'Bring two brochures');
	harness.dialogButton('Save call').click();
	await waitFor(() => (harness.puts().length === 1 || harness.dialogError() !== '') && harness.idle(), 'the save');
	assert.equal(harness.dialogError(), '');
	assert.deepEqual(harness.puts(), [{ id: 'shep-call-1', rowVersion: 2, notes: 'Bring two brochures' }]);
});

test('the Overview asks GET /assignments for the Date TBD visits only with a core that reads them', async (t) => {
	const scopes = ['schedule:read', 'assignments:self'];
	const overviewQuery = async (olderCore) => {
		const bundle = structuredClone(shepFixture.bundle);
		if (olderCore) bundle.calls = bundle.calls.filter((call) => call.visitDate !== null);
		const harness = await openShepherding(t, answering(bundle), { olderCore, scopes });
		await harness.showTab('overview');
		await waitFor(() => harness.assignmentGets().length > 0 && harness.idle(), 'the Overview\'s GET /assignments');
		return harness.assignmentGets().map((c) => c.query);
	};
	const isoDay = /^\d{4}-\d{2}-\d{2}$/;
	const current = await overviewQuery(false);
	for (const query of current) {
		assert.deepEqual(Object.keys(query).sort(), ['compact', 'from', 'to', 'undated']);
		assert.equal(query.compact, '1');
		assert.equal(query.undated, shepFixture.routes.assignments.undatedQuery.value);
		assert.match(query.from, isoDay);
		assert.match(query.to, isoDay);
	}
	// A page that keeps a core from before 0.1.232 drops a visit with no date: dated visits only.
	const older = await overviewQuery(true);
	for (const query of older) {
		assert.deepEqual(Object.keys(query).sort(), ['compact', 'from', 'to'], 'no undated=1 with an older core');
		assert.equal(query.compact, '1');
		assert.match(query.from, isoDay);
		assert.match(query.to, isoDay);
	}
});

test('non-Coordinator active elders see Shepherding, Completed calls, and no Delete button when canDelete is false', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	bundle.canDelete = false;
	const harness = await openShepherding(t, answering(bundle), {
		scopes: ['schedule:read', 'assignments:self'],
		me: {
			wpRole: 'clm_group_overseer',
			wpRoleLabel: 'Group Overseer',
			canManageShepherding: true,
		},
	});
	assert.ok(harness.card('Dora Publisher'), 'upcoming call shown to non-Coordinator elder');
	assert.equal(harness.card('Eve Publisher'), undefined, 'completed call is not in Upcoming');
	assert.equal(harness.cardButton('Dora Publisher', 'Delete'), undefined, 'Delete stays hidden when canDelete is false');

	harness.pageButton('Completed').click();
	await waitFor(() => harness.card('Eve Publisher') !== undefined, 'completed call shown under Completed filter');
	assert.equal(harness.cardButton('Eve Publisher', 'Edit') !== undefined, true, 'elder can still edit completed call');
	assert.equal(harness.cardButton('Eve Publisher', 'Delete'), undefined, 'Delete stays hidden on completed call too');
});

test('an elder who is not the Coordinator keeps Shepherding when the schedule says false (GET me decides)', async (t) => {
	// The schedule's canManageShepherding stays Coordinator-only for older apps; GET me answers for any active elder.
	const schedule = { ...structuredClone(scheduleFixture), canManageShepherding: false };
	const harness = await openShepherding(t, answering(structuredClone(shepFixture.bundle)), {
		me: { wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', canManageShepherding: true },
		schedule,
	});
	await harness.showTab('schedule');
	await waitFor(() => harness.idle() && harness.calls.some((c) => c.route === 'schedule'), 'schedule loaded');
	const before = harness.gets().length;
	await harness.showTab('shepherding');
	await waitFor(() => harness.idle() && harness.card('Dora Publisher') !== undefined, 'shepherding drawn again');
	assert.ok(harness.gets().length > before, 'the calls are asked for again');
	assert.ok(harness.card('Dora Publisher'), 'the calls are still shown');
});

test('a refusal ends Shepherding even though GET me said yes', async (t) => {
	let refuse = false;
	const bundle = structuredClone(shepFixture.bundle);
	const harness = await openShepherding(t, (request) => {
		if (refuse && request.route === 'shepherding-calls') {
			return json({ code: 'shepherding_forbidden', message: 'Only active elders can manage shepherding calls.' }, 403);
		}
		return answering(bundle)(request);
	}, { me: { wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', canManageShepherding: true } });
	refuse = true;
	await harness.showTab('shepherding');
	await waitFor(() => harness.idle() && harness.card('Dora Publisher') === undefined, 'shepherding left');
	const before = harness.gets().length;
	await harness.showTab('shepherding');
	await waitFor(() => harness.idle(), 'settled');
	assert.equal(harness.gets().length, before, 'Shepherding is no longer offered');
});

const OWN_CALL = 'Another elder must arrange a call that visits you or your family.';
const elderMe = { wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', canManageShepherding: true };

test('a call that visits the elder himself closes the editor, loads the list again and says WordPress\'s words, keeping Shepherding', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	bundle.canDelete = false;
	// Once WordPress knows, the call that visits him (shep-call-1) is left out.
	const without = { ...structuredClone(bundle), calls: bundle.calls.filter((call) => call.id !== 'shep-call-1') };
	let refused = false;
	const harness = await openShepherding(t, ({ route, method }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(refused ? without : bundle);
		if (route === 'shepherding-calls' && method === 'PUT') {
			refused = true;
			return json({ code: 'clm_shepherding_own_call', message: OWN_CALL }, 409);
		}
		return null;
	}, { me: elderMe });
	const toast = () => harness.content.ownerDocument.querySelector('.clm-admin-toast');
	harness.cardButton('Dora Publisher', 'Edit').click();
	await waitFor(() => harness.field('Status') !== null, 'call editor opened');
	harness.set(harness.field('Notes (optional, encrypted)'), 'Bring two brochures');
	harness.dialogButton('Save call').click();
	await waitFor(() => harness.puts().length === 1 && harness.gets().length === 2 && harness.idle() && toast()?.hidden === false, 'the refusal and the reload');
	assert.equal(harness.dialog(), null, 'the editor is closed');
	assert.equal(toast().querySelector('.clm-app-toast-text').textContent, OWN_CALL, 'WordPress\'s words, not "The schedule changed"');
	assert.equal(toast().querySelector('.clm-app-toast-dismiss').hidden, false);
	assert.equal(harness.card('Dora Publisher'), undefined, 'the call that visits him is gone');
	assert.ok(harness.card(TBD_TITLE), 'Shepherding is still shown');

	// Still his to arrange: a refresh of Shepherding asks for the calls again.
	const before = harness.gets().length;
	await harness.showTab('shepherding');
	await waitFor(() => harness.idle() && harness.gets().length > before, 'shepherding asked for again');
	assert.ok(harness.card(TBD_TITLE));
});

test('Mark done on a call that visits him has its own words when WordPress sends none', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	const harness = await openShepherding(t, ({ route, method }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(bundle);
		if (route === 'shepherding-calls' && method === 'PUT') return json({ code: 'shepherding_own_call', message: '' }, 409);
		return null;
	}, { me: elderMe });
	const toast = () => harness.content.ownerDocument.querySelector('.clm-admin-toast');
	harness.cardButton('Dora Publisher', 'Mark done').click();
	await waitFor(() => harness.gets().length === 2 && harness.idle() && toast()?.hidden === false, 'the refusal and the reload');
	assert.equal(toast().querySelector('.clm-app-toast-text').textContent, OWN_CALL);
	assert.equal(toast().querySelector('.clm-app-toast-dismiss').hidden, false);
	assert.ok(harness.card('Dora Publisher'), 'Shepherding is still shown');
});

test('a stale row still loads the calls again and says someone else changed it first', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	const harness = await openShepherding(t, ({ route, method }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(bundle);
		if (route === 'shepherding-calls' && method === 'PUT') {
			return json({ code: 'clm_stale_row', message: 'Someone else changed this. Refresh and try again.' }, 409);
		}
		return null;
	}, { me: elderMe });
	const toast = () => harness.content.ownerDocument.querySelector('.clm-admin-toast');
	harness.cardButton('Dora Publisher', 'Mark done').click();
	await waitFor(() => harness.gets().length === 2 && harness.idle() && toast()?.hidden === false, 'the refusal and the reload');
	assert.equal(toast().querySelector('.clm-app-toast-text').textContent, 'Someone else changed this first. The list now shows the latest.');
	assert.equal(toast().querySelector('.clm-app-toast-dismiss').hidden, false);
	assert.ok(harness.card('Dora Publisher'));
});

test('the admin shepherding dialog names each field once: no nested labels, the date read once, the households one group', async (t) => {
	const harness = await openShepherding(t, answering(structuredClone(shepFixture.bundle)));
	harness.pageButton('Add shepherding call').click();
	await waitFor(() => harness.dateInput() !== null, 'call editor opened');

	const dlg = harness.dialog();
	assert.equal(dlg.querySelectorAll('label label').length, 0, 'no nested labels');

	const dateInput = harness.dateInput();
	assert.equal(dateInput.labels.length, 1);
	assert.equal(dateInput.labels[0].textContent.trim(), 'Visit date');
	// "Visit date" is on the page once, as the date's own label: no group around it says it again.
	assert.equal(dateInput.closest('fieldset'), null);
	assert.equal([...dlg.querySelectorAll('span, legend')].filter((node) => node.textContent === 'Visit date').length, 1);
	assert.equal(dlg.querySelector('.clm-sr-only:not([role="status"])'), null);

	const tbdCb = harness.tbdBox();
	assert.equal(tbdCb.labels.length, 1);
	assert.equal(tbdCb.labels[0].textContent.trim(), 'Date TBD (set a date later)');
	assert.equal(tbdCb.labels[0].parentElement, dateInput.labels[0].parentElement, 'beside the date, not inside its label');

	const search = dlg.querySelector('input[type="search"]');
	assert.equal(search.labels.length, 1);
	assert.equal(search.labels[0].textContent.trim(), 'Filter publishers or families');
	const group = search.closest('fieldset');
	assert.equal(group.querySelector(':scope > legend')?.textContent, 'Publishers / families visited (sorted by surname)');
	assert.ok(group.querySelectorAll('.clm-household-list input[type="checkbox"]').length > 0, 'the tick boxes are in the group');
	// A page opened before the update has the older stylesheet: the group carries its own reset.
	assert.equal(group.style.borderWidth, '0px');
	assert.equal(group.style.padding, '0px');
	assert.equal(group.style.margin, '0px');
	assert.equal(group.style.minWidth, '0px');
	assert.equal(group.querySelector(':scope > legend').style.padding, '0px');
});

test('Shepherding and Group visits filter bars preserve keyboard focus across redraws', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	const harness = await openShepherding(t, async ({ route, method }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(bundle);
		if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
		return null;
	});
	const doc = harness.content.ownerDocument;
	const choiceButton = (group, id) => [...harness.content.querySelectorAll('[data-clm-choice-group]')]
		.find((bar) => bar.dataset.clmChoiceGroup === group)
		?.querySelector(`[data-clm-choice-id="${id}"]`) ?? null;

	// Initial load must not steal focus into a choice bar.
	assert.equal(harness.content.contains(doc.activeElement), false);

	// Calls filter buttons keep focus, including when a filter produces an empty list.
	const completedBtn = choiceButton('Shepherding calls to show', 'completed');
	assert.ok(completedBtn);
	completedBtn.focus();
	completedBtn.click();
	const rebuiltCompleted = choiceButton('Shepherding calls to show', 'completed');
	assert.notEqual(rebuiltCompleted, completedBtn);
	assert.equal(rebuiltCompleted.getAttribute('aria-pressed'), 'true');
	assert.equal(doc.activeElement, rebuiltCompleted);

	const pastBtn = choiceButton('Shepherding calls to show', 'past');
	pastBtn.focus();
	pastBtn.click();
	const rebuiltPast = choiceButton('Shepherding calls to show', 'past');
	assert.equal(rebuiltPast.getAttribute('aria-pressed'), 'true');
	assert.equal(doc.activeElement, rebuiltPast);

	// Async switch to Group visits preserves focus on the rebuilt section button when user stays put.
	const visitsSectionBtn = choiceButton('Shepherding sections', 'group-visits');
	assert.ok(visitsSectionBtn);
	visitsSectionBtn.focus();
	visitsSectionBtn.click();
	await waitFor(() => harness.idle() && choiceButton('Group visits to show', 'upcoming') !== null, 'group visits drawn');
	const rebuiltVisitsSectionBtn = choiceButton('Shepherding sections', 'group-visits');
	assert.equal(rebuiltVisitsSectionBtn.getAttribute('aria-pressed'), 'true');
	assert.equal(doc.activeElement, rebuiltVisitsSectionBtn);

	// Group visits filter buttons keep focus, including empty filtered state.
	const visitsPastBtn = choiceButton('Group visits to show', 'past');
	visitsPastBtn.focus();
	visitsPastBtn.click();
	const rebuiltVisitsPast = choiceButton('Group visits to show', 'past');
	assert.notEqual(rebuiltVisitsPast, visitsPastBtn);
	assert.equal(rebuiltVisitsPast.getAttribute('aria-pressed'), 'true');
	assert.equal(doc.activeElement, rebuiltVisitsPast);

	// Cached section switch back to Calls keeps focus on the rebuilt Calls button.
	const callsSectionBtn = choiceButton('Shepherding sections', 'calls');
	callsSectionBtn.focus();
	callsSectionBtn.click();
	const rebuiltCallsSectionBtn = choiceButton('Shepherding sections', 'calls');
	assert.equal(rebuiltCallsSectionBtn.getAttribute('aria-pressed'), 'true');
	assert.equal(doc.activeElement, rebuiltCallsSectionBtn);

	// If the user tabs away during an async fetch, focus stays where they moved it.
	let releaseVisits;
	const visitsGate = new Promise((resolve) => { releaseVisits = resolve; });
	const asyncHarness = await openShepherding(t, async ({ route, method }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(bundle);
		if (route === 'group-visits' && method === 'GET') {
			await visitsGate;
			return json(visitsFixture.bundle);
		}
		return null;
	});
	const asyncDoc = asyncHarness.content.ownerDocument;
	const asyncChoice = (group, id) => [...asyncHarness.content.querySelectorAll('[data-clm-choice-group]')]
		.find((bar) => bar.dataset.clmChoiceGroup === group)
		?.querySelector(`[data-clm-choice-id="${id}"]`) ?? null;
	const asyncVisitsBtn = asyncChoice('Shepherding sections', 'group-visits');
	asyncVisitsBtn.focus();
	asyncVisitsBtn.click();
	const asyncRefresh = asyncDoc.getElementById('clm-admin-refresh');
	asyncRefresh.disabled = false;
	asyncRefresh.focus();
	assert.equal(asyncDoc.activeElement, asyncRefresh);
	releaseVisits();
	await waitFor(() => asyncHarness.idle() && asyncChoice('Group visits to show', 'upcoming') !== null, 'async group visits drawn');
	assert.equal(asyncDoc.activeElement, asyncRefresh);
});

const overviewFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-shepherding-overview-v1.json', import.meta.url), 'utf8'));

test('the last visits in the administrator shell: read on opening, a call added for a publisher, both read again', async (t) => {
	const usual = answering(structuredClone(shepFixture.bundle));
	const harness = await openShepherding(t, (request) => (
		request.route === 'shepherding-calls/overview' ? json(overviewFixture.overview) : usual(request)
	));
	const overviews = () => harness.calls.filter((c) => c.route === 'shepherding-calls/overview').length;
	assert.equal(overviews(), 0);
	harness.pageButton('Last visits').click();
	await waitFor(() => harness.content.textContent.includes(overviewFixture.countText), 'the last visits');
	assert.ok(harness.card('Alan Elder').textContent.includes(overviewFixture.noRecordText));
	assert.doesNotMatch(harness.content.textContent, /are not listed/);
	await waitFor(harness.idle, 'the read to finish');
	harness.cardButton('Dora Publisher', 'Add call').click();
	await waitFor(() => harness.field('Status') !== null, 'the call form');
	assert.equal(harness.box('clm-household-list', 'participant-household-9').checked, true);
	harness.box('clm-visitor-list', 'participant-elder-1').click();
	harness.box('clm-visitor-list', 'participant-servant-2').click();
	harness.dialogButton('Save call').click();
	await waitFor(() => overviews() === 2, 'the last visits read again');
	assert.deepEqual(harness.puts()[0].householdParticipantIds, ['participant-household-9']);
	assert.equal(harness.gets().length, 3, 'the calls are read for the form and again after the save');
	await waitFor(harness.idle, 'the read to finish');
	assert.equal(harness.pageButton('Last visits').getAttribute('aria-pressed'), 'true');
});

test('a publisher added since the calls were read is ticked in the form, with today as its date', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	const overview = structuredClone(overviewFixture.overview);
	const usual = answering(bundle);
	const harness = await openShepherding(t, (request) => (
		request.route === 'shepherding-calls/overview' ? json(overview) : usual(request)
	));
	overview.today = '2027-01-12';
	overview.publishers.unshift({ ...overview.publishers[0], id: 'participant-new-1', displayName: 'Nina New', firstName: 'Nina', lastName: 'New' });
	bundle.today = '2027-01-12';
	bundle.households.push({ ...bundle.households[0], id: 'participant-new-1', displayName: 'Nina New', firstName: 'Nina', lastName: 'New', familyId: null, familyName: null });
	harness.pageButton('Last visits').click();
	await waitFor(() => harness.card('Nina New') !== undefined && harness.idle(), 'the last visits');
	assert.equal(harness.gets().length, 1);
	harness.cardButton('Nina New', 'Add call').click();
	await waitFor(() => harness.field('Status') !== null, 'the call form');
	assert.equal(harness.gets().length, 2);
	assert.equal(harness.box('clm-household-list', 'participant-new-1').checked, true);
	assert.equal(harness.dateInput().value, '2027-01-12');
});

test('a refresh of the last visits leaves the name being typed, and shows the newer dates', async (t) => {
	const overview = structuredClone(overviewFixture.overview);
	let release = null;
	const usual = answering(structuredClone(shepFixture.bundle));
	const harness = await openShepherding(t, async (request) => {
		if (request.route !== 'shepherding-calls/overview') return usual(request);
		if (release) await release.promise;
		return json(overview);
	});
	harness.pageButton('Last visits').click();
	await waitFor(() => harness.card('Dora Publisher') !== undefined && harness.idle(), 'the last visits');
	const doc = harness.content.ownerDocument;
	const search = harness.content.querySelector('input[type="search"]');
	release = {};
	release.promise = new Promise((resolve) => { release.done = resolve; });
	overview.publishers[2].lastVisitDate = '2025-12-01';
	overview.publishers[3].groupName = 'Group 10';
	harness.showTab('shepherding');
	search.focus();
	harness.set(search, 'dora');
	release.done();
	await waitFor(() => harness.card('Dora Publisher')?.textContent.includes('1 Dec 2025') && harness.idle(), 'the newer answer');
	assert.equal(harness.content.querySelector('input[type="search"]'), search, 'the same field');
	assert.equal(doc.activeElement, search);
	assert.equal(search.value, 'dora');
	assert.equal(harness.card('Sam Publisher'), undefined, 'still filtered');
	assert.deepEqual([...harness.content.querySelectorAll('select option')].map((option) => option.textContent), ['All groups', 'Group 1', 'Group 10']);
});

test('a failed read of the last visits keeps the row of sections', async (t) => {
	const usual = answering(structuredClone(shepFixture.bundle));
	const harness = await openShepherding(t, (request) => (
		request.route === 'shepherding-calls/overview' ? json({ code: 'clm_internal_error', message: 'Not now.' }, 500) : usual(request)
	));
	harness.pageButton('Last visits').click();
	await waitFor(() => harness.content.textContent.includes('aren\u2019t available yet') && harness.idle(), 'the failure');
	harness.pageButton('Calls').click();
	await waitFor(() => harness.card(TBD_TITLE) !== undefined, 'the calls');
});

test('a page that still holds an older core shows the calls without the last visits', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	bundle.calls = bundle.calls.filter((call) => call.visitDate !== null);
	const harness = await openShepherding(t, answering(bundle), { olderCore: true });
	assert.equal(harness.pageButton('Last visits'), undefined);
});

/** The last visits after the fixture's skip, in the order WordPress then sends. */
function skippedOverview(before = overviewFixture.overview) {
	const { publisherId, publisher, order } = overviewFixture.skip;
	const byId = new Map(before.publishers.map((person) => [person.id, person.id === publisherId ? { ...person, ...publisher } : person]));
	return { ...before, publishers: order.map((id) => byId.get(id)) };
}

test('skipping in the administrator shell: asked first, drawn from the answer, undone, and refused when someone else was first', async (t) => {
	const { skip } = overviewFixture;
	let overview = structuredClone(overviewFixture.overview);
	let refuse = false;
	const usual = answering(structuredClone(shepFixture.bundle));
	const harness = await openShepherding(t, (request) => {
		if (request.route === 'shepherding-calls/overview') return json(overview);
		if (!request.route.startsWith('shepherding-calls/skips/')) return usual(request);
		if (refuse) return json({ code: 'clm_stale_row', message: 'Someone else changed this. Refresh and try again.' }, 409);
		overview = request.body.skip ? skippedOverview() : structuredClone(overviewFixture.overview);
		return json(overview);
	});
	const doc = harness.content.ownerDocument;
	const sent = () => harness.calls.filter((c) => c.route.startsWith('shepherding-calls/skips/'));
	const reads = () => harness.calls.filter((c) => c.route === 'shepherding-calls/overview').length;
	harness.pageButton('Last visits').click();
	await waitFor(() => harness.content.textContent.includes(overviewFixture.countText) && harness.idle(), 'the last visits');
	harness.cardButton('Sam Publisher', skip.buttonText).focus();
	harness.cardButton('Sam Publisher', skip.buttonText).click();
	await waitFor(() => doc.querySelector('[role="dialog"]') !== null, 'the question');
	const asked = doc.querySelector('[role="dialog"]').textContent;
	assert.ok(asked.includes(skip.questionTitle) && asked.includes(skip.questionText));
	harness.dialogButton(skip.buttonText).click();
	await waitFor(() => harness.content.textContent.includes(skip.countText) && harness.idle(), 'the skipped publisher');
	assert.deepEqual(sent().map(({ method, route, body }) => ({ method, route, body })), [
		{ method: 'PUT', route: `shepherding-calls/skips/${skip.publisherId}`, body: skip.request },
	]);
	assert.equal(reads(), 1, 'the answer is the new list');
	assert.equal(harness.card('Sam Publisher'), undefined);
	assert.equal(doc.activeElement?.closest('.clm-app-card')?.querySelector('h2')?.textContent, 'Dora Publisher', 'the focus stays in the list');

	harness.pageButton('Everyone').click();
	assert.ok(harness.card('Sam Publisher').textContent.includes(skip.skippedText));
	harness.cardButton('Sam Publisher', skip.undoText).focus();
	harness.cardButton('Sam Publisher', skip.undoText).click();
	await waitFor(() => harness.content.textContent.includes(overviewFixture.countText) && harness.idle(), 'due again');
	assert.deepEqual(sent()[1].body, skip.undoRequest);
	assert.equal(doc.activeElement?.getAttribute('aria-label'), `${skip.buttonText}: Sam Publisher`);

	refuse = true;
	overview = skippedOverview();
	harness.cardButton('Sam Publisher', skip.buttonText).click();
	await waitFor(() => doc.querySelector('[role="dialog"]') !== null, 'the question');
	harness.dialogButton(skip.buttonText).click();
	await waitFor(() => harness.content.textContent.includes(skip.countText) && harness.idle(), 'the latest list');
	assert.equal(reads(), 2);
	assert.equal(doc.querySelector('[role="dialog"]'), null);
	assert.ok(doc.body.textContent.includes(skip.changedText));
});

test('last visits search in the administrator shell toggles cards in place and restores focus when skipping in a filtered list', async (t) => {
	const { skip } = overviewFixture;
	let overview = structuredClone(overviewFixture.overview);
	const usual = answering(structuredClone(shepFixture.bundle));
	const harness = await openShepherding(t, (request) => {
		if (request.route === 'shepherding-calls/overview') return json(overview);
		if (request.route.startsWith('shepherding-calls/skips/')) {
			overview = request.body.skip ? skippedOverview() : structuredClone(overviewFixture.overview);
			return json(overview);
		}
		return usual(request);
	});
	const doc = harness.content.ownerDocument;
	harness.pageButton('Last visits').click();
	await waitFor(() => harness.content.textContent.includes(overviewFixture.countText) && harness.idle(), 'the last visits');

	const list = harness.content.querySelector('.clm-last-visits > .clm-dialog-stack');
	const initialCards = [...list.querySelectorAll('.clm-app-card')];
	assert.equal(initialCards.length, overviewFixture.overview.publishers.length);

	let replaceCalls = 0;
	const origReplace = list.replaceChildren.bind(list);
	list.replaceChildren = (...args) => {
		replaceCalls += 1;
		return origReplace(...args);
	};

	const search = harness.content.querySelector('input[type="search"]');
	harness.set(search, 'publisher');
	assert.equal(replaceCalls, 0, 'typing in search does not replace list children');
	assert.deepEqual([...list.querySelectorAll('.clm-app-card')], initialCards, 'card DOM nodes stay in place');
	assert.ok(harness.card('Sam Publisher') && harness.card('Dora Publisher'));
	assert.equal(harness.card('Alan Elder'), undefined);

	// Skip Sam Publisher while filtered to "publisher" (Sam is visible index 0, Dora is visible index 1).
	harness.cardButton('Sam Publisher', skip.buttonText).focus();
	harness.cardButton('Sam Publisher', skip.buttonText).click();
	await waitFor(() => doc.querySelector('[role="dialog"]') !== null, 'the skip question');
	harness.dialogButton(skip.buttonText).click();
	await waitFor(() => harness.content.textContent.includes(skip.countText) && harness.idle(), 'the skipped list');
	assert.equal(harness.card('Sam Publisher'), undefined);
	assert.equal(doc.activeElement?.closest('.clm-app-card')?.querySelector('h2')?.textContent, 'Dora Publisher', 'focus moves to the next visible card in the filtered list');

	// Search with no matches toggles to empty state without replacing list children.
	const afterSkipReplaceCalls = replaceCalls;
	harness.set(search, 'no-such-person');
	assert.equal(replaceCalls, afterSkipReplaceCalls);
	assert.equal(list.hidden, true);
	const empty = harness.content.querySelector('.clm-last-visits > .clm-empty-state');
	assert.equal(empty.hidden, false);
	assert.equal(empty.textContent, 'No publishers match.');
});
