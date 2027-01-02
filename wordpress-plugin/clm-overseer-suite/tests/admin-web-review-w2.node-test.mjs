// Node-native JSDOM tests for the review of the web app's Field service meetings, Shepherding,
// Group visits and Connect (#448): the rotation a save sends, saves reported once WordPress has
// them, editors after someone else's change, previews and PDFs only for what is chosen, the busy
// page while a confirmed change is sent, answers that come after an alert opened the Inbox, the
// card of a link that no longer works, and the switchers' and badges' looks.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { buildFieldServiceArrangementSavePayload, parseFieldServiceMeetingsBundle } from '../assets/participant-web-core-v1.mjs';

const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const fsmFixture = fixture('mobile-field-service-meetings-v1.json');
const shepFixture = fixture('mobile-shepherding-v1.json');
const visitsFixture = fixture('mobile-group-visits-v1.json');
const connectFixture = fixture('mobile-connect-links-v1.json');
const styles = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');

const origin = 'https://example.test';
const deviceId = 'admin-review-w2-device';
const PDF_BYTES = new TextEncoder().encode('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n');
const EDITED_MEANWHILE = 'Someone else changed this meanwhile. Their changes are now shown here, and what you typed is kept. Check it before you save.';
const NOT_REFRESHED = 'The list could not be refreshed. Tap the refresh button at the top to see the latest list.';

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function refusal(status, code, message) {
	return json({ code: `clm_${code}`, message, data: { status } }, status);
}

function pdf(filename) {
	return new Response(PDF_BYTES, {
		headers: { 'Content-Type': 'application/pdf', 'Content-Disposition': `attachment; filename="${filename}"` },
	});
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

/** A weekly Saturday meeting whose two brothers take turns, the first turn 5 Dec 2026. */
function rotatingBundle() {
	const bundle = structuredClone(fsmFixture.bundle);
	Object.assign(bundle.arrangements[0], {
		conductorParticipantId: null,
		conductorName: null,
		conductorRotation: [
			{ participantId: 'participant-elder-1', name: 'Alan Elder' },
			{ participantId: 'participant-servant-2', name: 'Ben Servant' },
		],
		rotationStartDate: '2026-12-05',
	});
	return bundle;
}

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-review-w2-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

/**
 * The administrator shell with [wpRole], answering /me, the territory servant and the schedule
 * itself; [handler] answers everything else ({ route, method, query, body }).
 */
async function mountShell(t, { scopes = ['schedule:read'], wpRole, wpRoleLabel, handler, share = null }) {
	const admin = await loadAdminWebApp(t);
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
	const shared = [];
	const calls = [];
	const navMock = {
		share: async (payload) => {
			if (share) await share(payload);
			shared.push(payload);
		},
		canShare: () => true,
		clipboard: { writeText: async () => {} },
	};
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
		navigator: navMock,
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const body = options.body ? JSON.parse(String(options.body)) : null;
			const method = options.method || 'GET';
			const query = Object.fromEntries(parsed.searchParams.entries());
			calls.push({ route, method, query, body });
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes, wpRole, wpRoleLabel, isAdministrator: false, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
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
	const messages = [];
	// The same, with how each was posted.
	const notices = [];
	const shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.229',
		helpers: {
			showMessage: (text, kind, focus) => {
				messages.push(text);
				notices.push({ text, kind, focus: Boolean(focus) });
			},
		},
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
	const dialog = () => doc.querySelector('.clm-admin-dialog');
	const within = (root, text) => (root ? [...root.querySelectorAll('button')].find((b) => b.textContent === text && !b.hidden) : undefined);
	return {
		dom,
		shell,
		calls,
		shared,
		messages,
		notices,
		content: doc.querySelector('#clm-admin-content'),
		title: () => doc.querySelector('#clm-admin-title')?.textContent ?? '',
		dialog,
		toast: () => doc.querySelector('[data-clm-admin-toast] .clm-app-toast-text'),
		/** A button on the page itself, behind any dialog. */
		pageButton: (text) => within(doc.querySelector('#clm-admin-content'), text),
		dialogButton: (text) => within(dialog(), text),
		/** The open dialog's control under [label]. */
		field: (label) => {
			const wrap = [...(dialog()?.querySelectorAll('label.clm-app-field') ?? [])]
				.find((node) => node.querySelector('span')?.textContent === label);
			return wrap?.querySelector('input, select, textarea') ?? null;
		},
		dialogError: () => {
			const problem = dialog()?.querySelector('.clm-app-notice--error[role="alert"]');
			return problem && !problem.hidden ? problem.textContent : '';
		},
		set: (control, value, kind = control.tagName === 'SELECT' ? 'change' : 'input') => {
			control.value = value;
			control.dispatchEvent(new dom.window.Event(kind, { bubbles: true }));
		},
		idle: () => [...doc.querySelectorAll('#clm-admin-nav button')].every((button) => !button.disabled),
	};
}

const fsmScopes = ['schedule:read', 'field-service:read', 'field-service:write'];

async function openFsm(t, handler, options = {}) {
	const harness = await mountShell(t, { scopes: fsmScopes, wpRole: 'clm_group_overseer', wpRoleLabel: 'Group Overseer', handler, ...options });
	await harness.shell.showTab('field-service-meetings');
	await waitFor(() => harness.content.textContent.includes('Repeating meetings') && harness.idle(), 'field service meetings drawn');
	return harness;
}

async function openShepherding(t, handler, wpRole = 'clm_coordinator') {
	const harness = await mountShell(t, { wpRole, wpRoleLabel: 'Coordinator', handler });
	await harness.shell.showTab('shepherding');
	await waitFor(() => harness.idle() && harness.content.querySelector('.clm-app-card') !== null, 'shepherding drawn');
	return harness;
}

/* ------------------------------------------------------------------ */
/* K7: the rotation an arrangement save sends.                         */
/* ------------------------------------------------------------------ */

test('an arrangement save keeps the brother due next: the stored first turn goes with a changed list, nothing with a moved day', () => {
	const arrangement = parseFieldServiceMeetingsBundle(rotatingBundle()).arrangements[0];
	const draft = (changes) => ({
		groupId: 1,
		weekday: 6,
		startTime: '08:30',
		locationLabel: 'Kingdom Hall',
		conductorParticipantId: null,
		zoomUrl: '',
		locationNotes: 'Use the back entrance',
		takesTurns: true,
		conductorRotation: ['participant-elder-1', 'participant-servant-2'],
		rotationStartDate: '2026-12-05',
		type: 'midweek',
		repeat: 'weekly',
		monthWeek: 1,
		...changes,
	});
	const save = (changes) => buildFieldServiceArrangementSavePayload(draft(changes), arrangement);
	const head = { id: 'fsm-arr-sat-1', rowVersion: 3 };

	// Nothing changed: nothing to send.
	assert.deepEqual(save({}), { error: null, payload: null });
	// A brother added on the same day: the list with the first turn as shown (the stored one),
	// so WordPress turns the list and the brother due next stays next.
	assert.deepEqual(save({ conductorRotation: ['participant-elder-1', 'participant-servant-2', 'participant-elder-3'] }).payload, {
		...head,
		conductorRotation: ['participant-elder-1', 'participant-servant-2', 'participant-elder-3'],
		rotationStartDate: '2026-12-05',
	});
	// The same with a first turn still ahead: it stays where the form showed it.
	const ahead = { ...arrangement, rotationStartDate: '2027-01-16' };
	assert.deepEqual(buildFieldServiceArrangementSavePayload(draft({
		rotationStartDate: '2027-01-16',
		conductorRotation: ['participant-servant-2', 'participant-elder-1'],
	}), ahead).payload, {
		...head,
		conductorRotation: ['participant-servant-2', 'participant-elder-1'],
		rotationStartDate: '2027-01-16',
	});
	// Another day, weekly to monthly, or another week, with the first turn left unchosen: only
	// the pattern, so WordPress moves the first turn and keeps the brother due next.
	assert.deepEqual(save({ weekday: 7, rotationStartDate: null }).payload, { ...head, weekday: 7 });
	assert.deepEqual(save({ repeat: 'monthly', monthWeek: 1, rotationStartDate: null }).payload, { ...head, repeat: 'monthly', monthWeek: 1 });
	const monthly = { ...arrangement, repeat: 'monthly', monthWeek: 1, rotationStartDate: '2027-01-02' };
	assert.deepEqual(buildFieldServiceArrangementSavePayload(draft({ repeat: 'monthly', monthWeek: 2, rotationStartDate: null }), monthly).payload, {
		...head,
		repeat: 'monthly',
		monthWeek: 2,
	});
	// A first turn chosen for the new day goes with the list, as chosen.
	assert.deepEqual(save({ weekday: 7, rotationStartDate: '2027-01-17' }).payload, {
		...head,
		weekday: 7,
		conductorRotation: ['participant-elder-1', 'participant-servant-2'],
		rotationStartDate: '2027-01-17',
	});
	// A new list on a new day with no first turn chosen: the list, from the next meeting.
	assert.deepEqual(save({ weekday: 7, rotationStartDate: null, conductorRotation: ['participant-servant-2', 'participant-elder-1'] }).payload, {
		...head,
		weekday: 7,
		conductorRotation: ['participant-servant-2', 'participant-elder-1'],
	});
	// Another first turn on the same day: sent with the list.
	assert.deepEqual(save({ rotationStartDate: '2027-01-16' }).payload, {
		...head,
		conductorRotation: ['participant-elder-1', 'participant-servant-2'],
		rotationStartDate: '2027-01-16',
	});
});

test('the arrangement editor clears the first turn on another day, brings it back on the same one, and keeps it when a brother is added', async (t) => {
	const bundle = rotatingBundle();
	const puts = [];
	const harness = await openFsm(t, ({ route, method, body }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		if (route === 'field-service-meetings/arrangements' && method === 'PUT') {
			puts.push(body);
			return json({ ok: true });
		}
		return null;
	});

	harness.pageButton('Edit').click();
	await waitFor(() => harness.field('Day') !== null, 'editor opened');
	const firstTurn = () => harness.field('First turn date (optional)');
	assert.equal(firstTurn().value, '2026-12-05');
	// Sunday: the form shows the next Sunday, which WordPress takes; Saturday again: the stored date.
	harness.set(harness.field('Day'), '7');
	assert.equal(firstTurn().value, '2027-01-17');
	harness.set(harness.field('Day'), '6');
	assert.equal(firstTurn().value, '2026-12-05');
	harness.dialogButton('Save meeting').click();
	await waitFor(() => harness.dialog() === null, 'nothing to save');
	assert.deepEqual(puts, []);

	harness.pageButton('Edit').click();
	await waitFor(() => harness.field('Day') !== null, 'editor opened again');
	harness.set(harness.field('Day'), '7');
	harness.dialogButton('Save meeting').click();
	await waitFor(() => puts.length === 1 && harness.idle(), 'day saved');
	assert.deepEqual(puts[0], { id: 'fsm-arr-sat-1', rowVersion: 3, weekday: 7 });

	harness.pageButton('Edit').click();
	await waitFor(() => harness.field('Day') !== null, 'editor opened a third time');
	const add = [...harness.dialog().querySelectorAll('select')].find((select) => select.options[0]?.textContent === 'Add a brother…');
	harness.set(add, 'participant-elder-3');
	harness.dialogButton('Save meeting').click();
	await waitFor(() => puts.length === 2 && harness.idle(), 'brother added');
	assert.deepEqual(puts[1], {
		id: 'fsm-arr-sat-1',
		rowVersion: 3,
		conductorRotation: ['participant-elder-1', 'participant-servant-2', 'participant-elder-3'],
		rotationStartDate: '2026-12-05',
	});
});

/* ------------------------------------------------------------------ */
/* K10: a saved change is reported as saved, even when the reload fails. */
/* ------------------------------------------------------------------ */

test('a saved meeting is reported as saved when the list cannot be loaded again, and is not sent twice', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	let saved = false;
	const harness = await openFsm(t, ({ route, method }) => {
		if (route === 'field-service-meetings' && method === 'GET') {
			return saved ? json({ code: 'internal_error', message: 'Database busy.' }, 503) : json(bundle);
		}
		if (route === 'field-service-meetings/arrangements' && method === 'PUT') {
			saved = true;
			return json({ ok: true });
		}
		return null;
	});

	harness.pageButton('Edit').click();
	await waitFor(() => harness.field('Place') !== null, 'editor opened');
	harness.set(harness.field('Place'), 'Kingdom Hall, side room');
	harness.dialogButton('Save meeting').click();
	await waitFor(() => saved && harness.idle(), 'saved and settled');

	assert.equal(harness.dialog(), null, 'the editor closed');
	assert.equal(harness.toast().textContent, `Weekly meeting saved. ${NOT_REFRESHED}`);
	assert.ok(harness.messages.includes('Weekly meeting saved.'));
	assert.ok(harness.messages.includes(`Weekly meeting saved. ${NOT_REFRESHED}`));
	assert.equal(harness.messages.some((text) => text.includes('could not be saved') || text === 'Database busy.'), false);
	assert.equal(harness.calls.filter((c) => c.route === 'field-service-meetings/arrangements').length, 1);
	// The list as shown stays.
	assert.ok(harness.content.textContent.includes('Repeating meetings'));
});

test('Mark done is reported as done when the calls cannot be loaded again', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	let saved = false;
	const harness = await openShepherding(t, ({ route, method }) => {
		if (route === 'shepherding-calls' && method === 'GET') {
			return saved ? json({ code: 'internal_error', message: 'Database busy.' }, 503) : json(bundle);
		}
		if (route === 'shepherding-calls' && method === 'PUT') {
			saved = true;
			return json(bundle.calls[0]);
		}
		if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
		return null;
	});

	harness.pageButton('Mark done').click();
	await waitFor(() => saved && harness.idle(), 'marked done and settled');
	assert.equal(harness.toast().textContent, `Shepherding call marked done. ${NOT_REFRESHED}`);
	assert.equal(harness.messages.some((text) => text.includes('could not be updated')), false);
	assert.equal(harness.calls.filter((c) => c.route === 'shepherding-calls' && c.method === 'PUT').length, 1);
});

/* ------------------------------------------------------------------ */
/* K12 and S5: refusals of an editor's save.                           */
/* ------------------------------------------------------------------ */

test('an arrangement editor refused as changed meanwhile moves on to the newer version and keeps what was typed', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	const puts = [];
	const harness = await openFsm(t, ({ route, method, body }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		if (route === 'field-service-meetings/arrangements' && method === 'PUT') {
			puts.push(body);
			if (body.rowVersion !== bundle.arrangements[0].rowVersion) {
				return refusal(409, 'stale_row', 'This meeting was changed by someone else. Refresh and try again.');
			}
			return json({ ok: true });
		}
		return null;
	});

	harness.pageButton('Edit').click();
	await waitFor(() => harness.field('Place') !== null, 'editor opened');
	// Someone else moves the time meanwhile.
	Object.assign(bundle.arrangements[0], { rowVersion: 4, startTime: '09:00' });
	harness.set(harness.field('Place'), 'Kingdom Hall, side room');
	harness.dialogButton('Save meeting').click();
	await waitFor(() => harness.dialogError() === EDITED_MEANWHILE && harness.idle(), 'moved on to the newer version');

	assert.equal(harness.field('Place').value, 'Kingdom Hall, side room', 'what was typed stays');
	assert.equal(harness.field('Start time (HH:MM)').value, '09:00', 'the newer time is shown');
	assert.ok(harness.dialogButton('Save meeting'), 'it can still be saved');
	harness.dialogButton('Save meeting').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'saved against the newer version');
	assert.deepEqual(puts.at(-1), { id: 'fsm-arr-sat-1', rowVersion: 4, locationLabel: 'Kingdom Hall, side room' });
	assert.equal(harness.toast().textContent, 'Weekly meeting saved.');
});

test('an editor that moved on to the newer version and is then closed leaves the page saying the list shows the latest', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	const harness = await openFsm(t, ({ route, method, body }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		if (route === 'field-service-meetings/arrangements' && method === 'PUT') {
			if (body.rowVersion !== bundle.arrangements[0].rowVersion) {
				return refusal(409, 'stale_row', 'This meeting was changed by someone else. Refresh and try again.');
			}
			return json({ ok: true });
		}
		return null;
	});

	harness.pageButton('Edit').click();
	await waitFor(() => harness.field('Day') !== null, 'editor opened');
	harness.set(harness.field('Day'), '7');
	// Someone else moves the time meanwhile.
	Object.assign(bundle.arrangements[0], { rowVersion: 4, startTime: '09:00' });
	harness.dialogButton('Save meeting').click();
	await waitFor(() => harness.dialogError() === EDITED_MEANWHILE && harness.idle(), 'moved on to the newer version');
	const kept = 'Someone else changed this first. The list now shows the latest.';
	assert.deepEqual(harness.notices.at(-1), { text: kept, kind: 'error', focus: false });

	// Closed without saving: what was typed is gone, so the page must not say it is kept.
	harness.dialogButton('Close').click();
	assert.equal(harness.dialog(), null);
	assert.equal(harness.messages.at(-1), kept);
	assert.equal(harness.calls.filter((c) => c.route === 'field-service-meetings/arrangements').length, 1);
});

test('a date editor refused because the date was cancelled meanwhile saves onto that change, as Change and restore', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	const puts = [];
	const harness = await openFsm(t, ({ route, method, body }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		if (route === 'field-service-meetings/dates' && method === 'PUT') {
			puts.push(body);
			if (body.arrangementId) return refusal(409, 'stale_row', 'This date was changed meanwhile.');
			return json({ ok: true });
		}
		return null;
	});

	harness.pageButton('Change this date').click();
	await waitFor(() => harness.field('Start time (HH:MM)') !== null, 'date editor opened');
	// Another manager cancels 16 January meanwhile.
	Object.assign(bundle.meetings[0], { overrideId: 'fsm-ovr-new', rowVersion: 1, status: 'cancelled', changed: true });
	harness.set(harness.field('Start time (HH:MM)'), '09:00');
	harness.dialogButton('Save date').click();
	await waitFor(() => harness.dialogError() === EDITED_MEANWHILE && harness.idle(), 'moved on to the cancelled date');
	assert.equal(harness.field('Start time (HH:MM)').value, '09:00');
	assert.ok(harness.dialog().textContent.includes('It takes place again with what is chosen here'));

	harness.dialogButton('Change and restore').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'restored with the change');
	assert.deepEqual(puts, [
		{ arrangementId: 'fsm-arr-sat-1', date: '2027-01-16', startTime: '09:00' },
		{ overrideId: 'fsm-ovr-new', rowVersion: 1, status: 'scheduled', startTime: '09:00' },
	]);
});

test('a confirm refused as changed meanwhile closes once the list is loaded again, and is not sent again', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	const harness = await openFsm(t, ({ route, method }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		if (route === 'field-service-meetings/arrangements/fsm-arr-sat-1/delete' && method === 'POST') {
			bundle.arrangements[0].rowVersion = 9;
			return refusal(409, 'stale_row', 'This meeting was changed by someone else.');
		}
		return null;
	});

	const loads = () => harness.calls.filter((c) => c.route === 'field-service-meetings' && c.method === 'GET').length;
	const loadedBefore = loads();
	harness.pageButton('Retire').click();
	await waitFor(() => harness.dialogButton('Retire weekly meeting') !== undefined, 'retire confirm');
	harness.dialogButton('Retire weekly meeting').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'confirm closed');
	assert.equal(harness.toast().textContent, 'Someone else changed this first. The list now shows the latest.');
	assert.equal(harness.calls.filter((c) => c.route.endsWith('/delete')).length, 1, 'not sent again');
	assert.equal(loads(), loadedBefore + 1, 'the list was loaded again');
});

test('a call removed by someone else meanwhile closes its editor, as there is nothing left to save onto', async (t) => {
	const calls = structuredClone(shepFixture.bundle);
	const shep = await openShepherding(t, ({ route, method }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(calls);
		if (route === 'shepherding-calls' && method === 'PUT') return refusal(404, 'not_found', 'That shepherding call no longer exists.');
		if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
		return null;
	});
	shep.pageButton('Edit').click();
	await waitFor(() => shep.field('Status') !== null, 'call editor opened');
	calls.calls = calls.calls.filter((c) => c.id !== 'shep-call-3');
	shep.set(shep.field('Status'), 'postponed');
	shep.dialogButton('Save call').click();
	await waitFor(() => shep.dialog() === null && shep.idle(), 'editor closed');
	assert.equal(shep.toast().textContent, 'Someone else changed this first. The list now shows the latest.');
	assert.equal(shep.content.textContent.includes('Sam Publisher'), false);
});

test('a group visit editor refused as changed meanwhile, when the visits cannot be loaded, leaves only Close', async (t) => {
	let refused = false;
	const harness = await mountShell(t, {
		wpRole: 'clm_service_overseer',
		wpRoleLabel: 'Service Overseer',
		handler: ({ route, method }) => {
			if (route === 'group-visits' && method === 'GET') {
				return refused ? json({ code: 'internal_error', message: 'Database busy.' }, 503) : json(visitsFixture.bundle);
			}
			if (route === 'group-visits' && method === 'PUT') {
				refused = true;
				return refusal(409, 'stale_row', 'This group visit was changed by someone else.');
			}
			return null;
		},
	});
	await harness.shell.showTab('shepherding');
	await waitFor(() => harness.content.textContent.includes('Group 4') && harness.idle(), 'group visits drawn');

	harness.pageButton('Edit').click();
	await waitFor(() => harness.field('Notes (optional, encrypted)') !== null, 'visit editor opened');
	harness.set(harness.field('Notes (optional, encrypted)'), 'Bring the territory maps');
	harness.dialogButton('Save group visit').click();
	await waitFor(() => refused && harness.idle() && harness.dialogError() !== '', 'refusal shown');

	assert.equal(harness.dialogError(), 'Someone else changed this first. Close this, then tap the refresh button at the top to see the latest list.');
	assert.equal(harness.dialogButton('Save group visit'), undefined, 'nothing can be saved any more');
	assert.ok(harness.dialogButton('Close'));
	assert.equal(harness.field('Notes (optional, encrypted)').value, 'Bring the territory maps', 'what was typed is still shown');
	assert.equal(harness.field('Notes (optional, encrypted)').disabled, true);
	assert.equal(harness.calls.filter((c) => c.route === 'group-visits' && c.method === 'PUT').length, 1);
});

test('a meeting save refused for a group keeps the editor open with WordPress\'s reason', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	const reason = 'A date of this meeting is for the whole congregation. Change that date first.';
	const harness = await openFsm(t, ({ route, method }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		if (route === 'field-service-meetings/arrangements' && method === 'PUT') return refusal(403, 'group_forbidden', reason);
		return null;
	});
	const meCalls = () => harness.calls.filter((c) => c.route === 'me').length;
	const before = meCalls();

	harness.pageButton('Edit').click();
	await waitFor(() => harness.field('Type') !== null, 'editor opened');
	harness.set(harness.field('Type'), 'afternoon_witnessing');
	harness.dialogButton('Save meeting').click();
	await waitFor(() => harness.dialogError() === reason && harness.idle(), 'reason shown');
	assert.equal(harness.field('Type').value, 'afternoon_witnessing', 'what was chosen stays');
	assert.equal(meCalls(), before, 'not taken for changed responsibilities');
	assert.equal(harness.messages.some((text) => text.startsWith('Your responsibilities changed')), false);
});

/* ------------------------------------------------------------------ */
/* K33: the page waits while a confirmed change is sent.               */
/* ------------------------------------------------------------------ */

test('while a confirmed change is sent, Close, Escape, the backdrop and the bottom bar wait', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	const answer = deferred();
	const harness = await openFsm(t, ({ route, method }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		if (route === 'field-service-meetings/arrangements/fsm-arr-sat-1/delete' && method === 'POST') {
			return answer.promise.then(() => {
				bundle.arrangements = [];
				return json({ success: true });
			});
		}
		return null;
	});
	const { document, KeyboardEvent, MouseEvent } = harness.dom.window;

	harness.pageButton('Retire').click();
	await waitFor(() => harness.dialogButton('Retire weekly meeting') !== undefined, 'retire confirm');
	const confirm = harness.dialog();
	harness.dialogButton('Retire weekly meeting').click();
	await waitFor(() => harness.calls.some((c) => c.route.endsWith('/delete')), 'retire sent');

	assert.equal(harness.dialogButton('Close').disabled, true);
	assert.equal([...document.querySelectorAll('#clm-admin-nav button')].every((b) => b.disabled), true);
	document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
	const backdrop = document.querySelector('.clm-ops-dialog-overlay');
	backdrop.dispatchEvent(new MouseEvent('click', { bubbles: true }));
	assert.equal(harness.dialog(), confirm, 'still open while saving');

	answer.resolve();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'retired');
	assert.equal(harness.toast().textContent, 'Weekly meeting retired.');
	assert.ok(harness.content.textContent.includes('None yet.'));
});

/* ------------------------------------------------------------------ */
/* An alert that opens the Inbox while a change is sent.               */
/* ------------------------------------------------------------------ */

const inboxFixture = fixture('mobile-inbox-v1.json').inbox;

/** The Overview and the Inbox, for a device that may read its own assignments. */
function inboxAnswer(route) {
	if (route === 'inbox') return json(inboxFixture);
	if (route === 'messages') return json({ messages: [], canSend: false, version: 'v1' });
	if (route === 'assignments') {
		const range = { from: '2030-01-01', to: '2030-04-30' };
		return json({
			...range,
			overview: {
				contractVersion: 1,
				generatedAt: '2030-01-10T08:00:00+02:00',
				timezone: 'Africa/Johannesburg',
				...range,
				today: '2030-01-10',
				weekStart: '2030-01-07',
				weekEnd: '2030-01-13',
				revision: 'a'.repeat(64),
				items: [],
			},
		});
	}
	return null;
}

/** Opens the Inbox as a tapped alert does (the service worker's message, or an #inbox link). */
async function alertOpensInbox(harness) {
	harness.dom.window.location.hash = '#inbox';
	await waitFor(() => harness.title() === 'Inbox' && harness.content.querySelector('[data-clm-inbox-id]') !== null, 'the Inbox');
}

test('a change answered after an alert opened the Inbox is still said there, without taking the focus', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	let answer = null;
	const harness = await openFsm(t, ({ route, method }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		if (route === 'field-service-meetings/arrangements' && method === 'PUT') {
			const held = deferred();
			answer = held.resolve;
			return held.promise;
		}
		return inboxAnswer(route);
	}, { scopes: ['schedule:read', 'assignments:self', 'field-service:read', 'field-service:write'] });
	let round = 0;
	/** Saves another place; the Inbox opens while it is sent, then [respond] answers. */
	const saveWhileTheInboxOpens = async (respond, expected) => {
		round += 1;
		harness.pageButton('Edit').click();
		await waitFor(() => harness.field('Place') !== null, 'editor opened');
		harness.set(harness.field('Place'), `Kingdom Hall, room ${round}`);
		answer = null;
		harness.dialogButton('Save meeting').click();
		await waitFor(() => answer !== null, 'save sent');
		await alertOpensInbox(harness);
		assert.equal(harness.dialog(), null, 'the Inbox closed the editor');
		const posted = harness.notices.length;
		answer(respond());
		await waitFor(() => harness.notices.slice(posted).some((notice) => notice.text === expected.text), `"${expected.text}"`);
		assert.deepEqual(harness.notices.slice(posted), [expected]);
		assert.equal(harness.toast().textContent, expected.text);
		assert.equal(harness.title(), 'Inbox', 'the Inbox stays');
		harness.dom.window.location.hash = '';
		await harness.shell.showTab('field-service-meetings');
		await waitFor(() => harness.content.textContent.includes('Repeating meetings') && harness.idle(), 'meetings again');
	};

	await saveWhileTheInboxOpens(
		() => refusal(409, 'conductor_away', 'The conductor is away on that date. Choose another brother.'),
		{ text: 'The meeting could not be saved. The conductor is away on that date. Choose another brother.', kind: 'error', focus: false }
	);
	await saveWhileTheInboxOpens(() => {
		bundle.arrangements[0].rowVersion = 9;
		return refusal(409, 'stale_row', 'This meeting was changed by someone else. Refresh and try again.');
	}, { text: 'The meeting could not be saved. Someone else changed this first. Open Field service meetings again to see the latest list.', kind: 'error', focus: false });
	await saveWhileTheInboxOpens(() => json({ ok: true }), { text: 'Weekly meeting saved.', kind: 'success', focus: false });
	assert.equal(harness.calls.filter((c) => c.route === 'field-service-meetings/arrangements').length, 3, 'nothing sent again');
});

test('a save refused as changed meanwhile after an alert opened the Inbox, with the list not loaded again, says to open the section again', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	let answer = null;
	let listDown = false;
	const harness = await openFsm(t, ({ route, method }) => {
		if (route === 'field-service-meetings' && method === 'GET') {
			return listDown ? json({ code: 'internal_error', message: 'Database busy.' }, 503) : json(bundle);
		}
		if (route === 'field-service-meetings/arrangements' && method === 'PUT') {
			const held = deferred();
			answer = held.resolve;
			return held.promise;
		}
		return inboxAnswer(route);
	}, { scopes: ['schedule:read', 'assignments:self', 'field-service:read', 'field-service:write'] });

	harness.pageButton('Edit').click();
	await waitFor(() => harness.field('Place') !== null, 'editor opened');
	harness.set(harness.field('Place'), 'Kingdom Hall, side room');
	harness.dialogButton('Save meeting').click();
	await waitFor(() => answer !== null, 'save sent');
	await alertOpensInbox(harness);
	const posted = harness.notices.length;
	listDown = true;
	answer(refusal(409, 'stale_row', 'This meeting was changed by someone else. Refresh and try again.'));
	// On the Inbox, the refresh button at the top refreshes the Inbox, not the meetings.
	const text = 'The meeting could not be saved. Someone else changed this first. Open Field service meetings again to see the latest list.';
	await waitFor(() => harness.notices.slice(posted).some((notice) => notice.text === text), 'the refusal said');
	assert.deepEqual(harness.notices.slice(posted), [{ text, kind: 'error', focus: false }]);
	assert.equal(harness.toast().textContent, text);
	assert.equal(harness.title(), 'Inbox');
});

test('Mark done refused as changed meanwhile after an alert opened the Inbox says there that the call was not marked done', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	let answer = null;
	const harness = await mountShell(t, {
		scopes: ['schedule:read', 'assignments:self'],
		wpRole: 'clm_coordinator',
		wpRoleLabel: 'Coordinator',
		handler: ({ route, method }) => {
			if (route === 'shepherding-calls' && method === 'GET') return json(bundle);
			if (route === 'shepherding-calls' && method === 'PUT') {
				const held = deferred();
				answer = held.resolve;
				return held.promise;
			}
			if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
			return inboxAnswer(route);
		},
	});
	await harness.shell.showTab('shepherding');
	await waitFor(() => harness.idle() && harness.content.querySelector('.clm-app-card') !== null, 'shepherding drawn');

	harness.pageButton('Mark done').click();
	await waitFor(() => answer !== null, 'Mark done sent');
	await alertOpensInbox(harness);
	const posted = harness.notices.length;
	answer(refusal(409, 'stale_row', 'This call was changed by someone else. Refresh and try again.'));
	const text = 'The shepherding call could not be updated. Someone else changed this first. Open Shepherding again to see the latest list.';
	await waitFor(() => harness.notices.slice(posted).some((notice) => notice.text === text), 'the refusal said');
	assert.deepEqual(harness.notices.slice(posted), [{ text, kind: 'error', focus: false }]);
	assert.equal(harness.toast().textContent, text);
	assert.equal(harness.title(), 'Inbox');
	assert.equal(harness.calls.filter((c) => c.route === 'shepherding-calls' && c.method === 'PUT').length, 1, 'not sent again');
});

test('a revoke refused after an alert opened the Inbox is still said there, and the card of the link, used meanwhile, goes', async (t) => {
	const overview = structuredClone(connectFixture.overview);
	const linkId = overview.links[0].id;
	let answer = null;
	const harness = await mountShell(t, {
		scopes: ['schedule:read', 'assignments:self'],
		wpRole: 'clm_secretary',
		wpRoleLabel: 'Secretary',
		handler: ({ route, method }) => {
			if (route === 'connect-links' && method === 'GET') return json(overview);
			if (route === 'connect-links' && method === 'POST') return json(connectFixture.created, 201);
			if (route === `connect-links/${linkId}/revoke` && method === 'POST') {
				const held = deferred();
				answer = held.resolve;
				return held.promise;
			}
			return inboxAnswer(route);
		},
	});
	await harness.shell.showTab('connect');
	await waitFor(() => harness.content.textContent.includes('Jordan Ellis') && harness.idle(), 'connect links loaded');
	harness.pageButton('Create a link').click();
	await waitFor(() => harness.dialog()?.querySelector('input[type="radio"]'), 'person chooser');
	harness.dialog().querySelector('input[type="radio"]').click();
	harness.dialogButton('Create link').click();
	await waitFor(() => harness.content.textContent.includes('Link for Jordan Ellis is ready') && harness.idle(), 'link made');

	harness.pageButton('Revoke').click();
	await waitFor(() => harness.dialogButton('Continue') !== undefined, 'warning');
	harness.dialogButton('Continue').click();
	await waitFor(() => harness.dialogButton('Revoke link') !== undefined, 'typed-name step');
	harness.set(harness.dialog().querySelector('input[type="text"]'), 'Jordan Ellis');
	harness.dialogButton('Revoke link').click();
	await waitFor(() => answer !== null, 'revoke sent');
	await alertOpensInbox(harness);
	assert.equal(harness.dialog(), null, 'the Inbox closed the dialog');

	const posted = harness.notices.length;
	// Used on another phone meanwhile.
	Object.assign(overview.links[0], { status: 'used', usedAt: '2030-01-01 12:30:00' });
	answer(refusal(409, 'connect_link_used', 'This link was already used. To remove that device, disconnect it under Connected devices.'));
	const text = 'The connect link could not be revoked. This link was already used. To remove that device, disconnect it under Connected devices.';
	await waitFor(() => harness.notices.slice(posted).some((notice) => notice.text === text), 'the refusal said');
	assert.deepEqual(harness.notices.slice(posted), [{ text, kind: 'error', focus: false }]);
	assert.equal(harness.toast().textContent, text);
	assert.equal(harness.title(), 'Inbox');

	// Back on Connect: the link just made no longer works, so it can't be shared from its card.
	harness.dom.window.location.hash = '';
	await harness.shell.showTab('connect');
	await waitFor(() => harness.content.textContent.includes('Recent links') && harness.idle(), 'connect links again');
	assert.equal(harness.content.textContent.includes('Link for Jordan Ellis is ready'), false);
	assert.equal(harness.pageButton('Share link'), undefined);
	assert.equal(harness.pageButton('Revoke'), undefined, 'nothing left to revoke');
});

/* ------------------------------------------------------------------ */
/* K13: a PDF kept for a second tap is only for the choice it was made for. */
/* ------------------------------------------------------------------ */

test('the meetings PDF made for one month is not shared after other months are chosen', async (t) => {
	let refuseFirst = true;
	const share = async () => {
		if (refuseFirst) {
			refuseFirst = false;
			throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
		}
	};
	const bundle = structuredClone(fsmFixture.bundle);
	const late = deferred();
	const harness = await openFsm(t, ({ route, method, query }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		if (route === 'field-service-meetings/schedule-pdf') {
			const name = query.months === '1' ? 'clm-field-service-meetings-2027-01.pdf' : `clm-field-service-meetings-2027-01-to-2027-0${query.months}.pdf`;
			return query.months === '2' ? late.promise.then(() => pdf(name)) : pdf(name);
		}
		return null;
	}, { share });
	const pdfRequests = () => harness.calls.filter((c) => c.route === 'field-service-meetings/schedule-pdf');

	harness.pageButton('Export PDF').click();
	await waitFor(() => harness.dialogButton('Share PDF') !== undefined, 'export dialog');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => harness.dialogButton('Tap to share clm-field-service-meetings-2027-01.pdf') !== undefined, 'second tap asked for');

	// Three months: the one-month PDF is gone, and the next tap asks for the three months.
	harness.set(harness.field('Months'), '3');
	assert.ok(harness.dialogButton('Share PDF'));
	assert.equal(harness.dialog().querySelector('[role="status"]').textContent, '');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => harness.shared.length === 1, 'shared');
	assert.equal(harness.shared[0].files[0].name, 'clm-field-service-meetings-2027-01-to-2027-03.pdf');
	assert.deepEqual(pdfRequests().map((c) => c.query.months), ['1', '3']);

	// A PDF still being prepared when other months are chosen is for nothing on screen.
	harness.set(harness.field('Months'), '2');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => pdfRequests().length === 3, 'two months asked for');
	harness.set(harness.field('Months'), '1');
	late.resolve();
	await waitFor(() => harness.dialogButton('Share PDF')?.disabled === false, 'settled');
	assert.equal(harness.shared.length, 1, 'the two-month PDF was not shared');
	assert.ok(harness.dialogButton('Share PDF'), 'and not kept for a tap');
});

test('the group visits PDF made for one range is not shared after other dates are chosen', async (t) => {
	let refuseFirst = true;
	const share = async () => {
		if (refuseFirst) {
			refuseFirst = false;
			throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
		}
	};
	const harness = await mountShell(t, {
		wpRole: 'clm_service_overseer',
		wpRoleLabel: 'Service Overseer',
		share,
		handler: ({ route, method }) => {
			if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
			if (route === 'group-visits/schedule-pdf') return pdf('clm-group-visits-2026-11.pdf');
			return null;
		},
	});
	await harness.shell.showTab('shepherding');
	await waitFor(() => harness.content.textContent.includes('Group 4') && harness.idle(), 'group visits drawn');

	harness.pageButton('Export PDF').click();
	await waitFor(() => harness.dialogButton('Share PDF') !== undefined, 'export dialog');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => harness.dialogButton('Tap to share clm-group-visits-2026-11.pdf') !== undefined, 'second tap asked for');
	harness.set(harness.field('To'), '2026-12-31');
	assert.ok(harness.dialogButton('Share PDF'), 'the kept PDF went with the old range');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => harness.shared.length === 1, 'shared');
	const requests = harness.calls.filter((c) => c.route === 'group-visits/schedule-pdf');
	assert.deepEqual(requests.map((c) => c.query.to), ['2027-11-24', '2026-12-31']);
});

/* ------------------------------------------------------------------ */
/* K8: Save schedule saves only the dates previewed.                   */
/* ------------------------------------------------------------------ */

test('Generate schedule shows and saves a preview only for the choices it was made for', async (t) => {
	const generated = [];
	let slowPreview = null;
	const harness = await openShepherding(t, ({ route, method, body }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(shepFixture.bundle);
		if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
		if (route === 'group-visits/generate' && method === 'POST') {
			generated.push(body);
			const answer = json({ ...visitsFixture.generate.response, saved: body.save });
			return slowPreview ? slowPreview.promise.then(() => answer) : answer;
		}
		return null;
	});

	harness.pageButton('Group visits').click();
	await waitFor(() => harness.content.textContent.includes('Group 4') && harness.idle(), 'group visits drawn');
	harness.pageButton('Generate schedule').click();
	await waitFor(() => harness.dialogButton('Preview schedule') !== undefined, 'generate dialog');
	const groupVisitsFieldset = harness.dialog().querySelector('.clm-rotation-list input[type="checkbox"]').closest('fieldset');
	assert.ok(groupVisitsFieldset, 'service group checkboxes sit inside a fieldset');
	assert.equal(groupVisitsFieldset.className, 'clm-app-fieldset');
	assert.equal(groupVisitsFieldset.firstElementChild?.tagName, 'LEGEND');
	assert.equal(groupVisitsFieldset.firstElementChild?.textContent, 'Groups to visit');
	assert.match(groupVisitsFieldset.style.minWidth, /^0(px)?$/);
	harness.dialogButton('Preview schedule').click();
	await waitFor(() => harness.dialogButton('Save schedule') !== undefined && harness.idle(), 'preview shown');

	// Another count: the preview and its Save go.
	harness.set(harness.field('Visits to schedule (1–24)'), '12');
	assert.equal(harness.dialogButton('Save schedule'), undefined);
	assert.equal(harness.dialog().textContent.includes('Proposed visits'), false);

	// A preview whose choices changed while it was made is not shown.
	slowPreview = deferred();
	harness.dialogButton('Preview schedule').click();
	await waitFor(() => generated.length === 2, 'second preview asked for');
	assert.equal(harness.field('Visits to schedule (1–24)').disabled, true, 'choices wait for the preview');
	harness.set(harness.field('Interval'), 'every_2_weeks');
	slowPreview.resolve();
	await waitFor(() => harness.idle(), 'second preview answered');
	assert.equal(harness.dialogButton('Save schedule'), undefined);
	slowPreview = null;

	harness.dialogButton('Preview schedule').click();
	await waitFor(() => harness.dialogButton('Save schedule') !== undefined && harness.idle(), 'third preview shown');
	harness.dialogButton('Save schedule').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'schedule saved');
	const save = generated.at(-1);
	assert.equal(save.save, true);
	assert.deepEqual({ ...save, save: false }, generated.at(-2), 'the save is the last preview, saved');
	assert.equal(save.count, 12);
	assert.equal(save.interval, 'every_2_weeks');
	assert.equal(harness.toast().textContent, 'Group visit schedule saved.');
});

/* ------------------------------------------------------------------ */
/* K9: a visitor who can't be chosen now can be taken off the call.    */
/* ------------------------------------------------------------------ */

test('a call\'s visitor who is no longer eligible is listed, ticked, and can be replaced', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	bundle.calls[2].visitors.push({ participantId: 'participant-former-7', name: 'Bob Former', appointment: 'publisher' });
	const puts = [];
	const harness = await openShepherding(t, ({ route, method, body }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(bundle);
		if (route === 'shepherding-calls' && method === 'PUT') {
			puts.push(body);
			return json(bundle.calls[2]);
		}
		if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
		return null;
	});

	harness.pageButton('Edit').click();
	await waitFor(() => harness.dialog()?.querySelector('.clm-visitor-list') !== null && harness.dialog() !== null, 'call editor opened');
	const rows = [...harness.dialog().querySelectorAll('.clm-visitor-list label')];
	assert.deepEqual(rows.map((row) => row.textContent), [
		'Bob Former (publisher), not eligible now',
		'Alan Elder (elder)',
		'Ben Servant (ministerial servant)',
		'Carl Elder (elder)',
	]);
	const box = (id) => harness.dialog().querySelector(`.clm-visitor-list input[value="${id}"]`);
	assert.equal(box('participant-former-7').checked, true);
	box('participant-former-7').click();
	box('participant-servant-2').click();
	box('participant-elder-3').click();
	harness.dialogButton('Save call').click();
	await waitFor(() => puts.length === 1 && harness.idle(), 'call saved');
	assert.deepEqual(puts[0], {
		id: 'shep-call-3',
		rowVersion: 1,
		visitorParticipantIds: ['participant-elder-1', 'participant-elder-3'],
	});
});

/* ------------------------------------------------------------------ */
/* K11: revoking the link just made, or a link used meanwhile.         */
/* ------------------------------------------------------------------ */

test('revoking the link just made takes its card away, and a refused revoke shows the list as it is now', async (t) => {
	const overview = structuredClone(connectFixture.overview);
	const linkId = overview.links[0].id;
	let refuse = false;
	const harness = await mountShell(t, {
		wpRole: 'clm_secretary',
		wpRoleLabel: 'Secretary',
		handler: ({ route, method }) => {
			if (route === 'connect-links' && method === 'GET') return json(overview);
			if (route === 'connect-links' && method === 'POST') return json(connectFixture.created, 201);
			if (route === `connect-links/${linkId}/revoke` && method === 'POST') {
				if (refuse) {
					Object.assign(overview.links[0], { status: 'used', usedAt: '2030-01-01 12:30:00' });
					return refusal(409, 'connect_link_used', 'That link was already used, so there is nothing to revoke.');
				}
				Object.assign(overview.links[0], { status: 'revoked', revokedByName: 'Sam Secretary' });
				return json(overview);
			}
			return null;
		},
	});
	await harness.shell.showTab('connect');
	await waitFor(() => harness.content.textContent.includes('Jordan Ellis') && harness.idle(), 'connect links loaded');
	const typeName = async () => {
		harness.pageButton('Revoke').click();
		await waitFor(() => harness.dialogButton('Continue') !== undefined, 'warning');
		harness.dialogButton('Continue').click();
		await waitFor(() => harness.dialogButton('Revoke link') !== undefined, 'typed-name step');
		harness.set(harness.dialog().querySelector('input[type="text"]'), 'Jordan Ellis');
		harness.dialogButton('Revoke link').click();
	};

	harness.pageButton('Create a link').click();
	await waitFor(() => harness.dialog()?.querySelector('input[type="radio"]'), 'person chooser');
	harness.dialog().querySelector('input[type="radio"]').click();
	harness.dialogButton('Create link').click();
	await waitFor(() => harness.content.textContent.includes('Link for Jordan Ellis is ready') && harness.idle(), 'link made');

	await typeName();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'revoked');
	assert.equal(harness.content.textContent.includes('Link for Jordan Ellis is ready'), false);
	assert.equal(harness.pageButton('Share link'), undefined);
	assert.ok(harness.content.textContent.includes('Revoked by Sam Secretary'));

	// Waiting again, then used on another phone while the dialog is open.
	Object.assign(overview.links[0], { status: 'waiting', revokedByName: null });
	await harness.shell.showTab('connect');
	await waitFor(() => harness.pageButton('Revoke') !== undefined && harness.idle(), 'waiting again');
	refuse = true;
	await typeName();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'dialog closed');
	assert.equal(harness.toast().textContent, 'That link was already used, so there is nothing to revoke.');
	assert.ok(harness.content.textContent.includes('The device is connected.'));
	assert.equal(harness.pageButton('Revoke'), undefined, 'nothing left to revoke');
});

test('a refused revoke keeps the card of the link just made while the link still works, and takes it away once it is used', async (t) => {
	const overview = structuredClone(connectFixture.overview);
	const linkId = overview.links[0].id;
	const used = 'This link was already used. To remove that device, disconnect it under Connected devices.';
	let usedMeanwhile = false;
	const harness = await mountShell(t, {
		wpRole: 'clm_secretary',
		wpRoleLabel: 'Secretary',
		handler: ({ route, method }) => {
			if (route === 'connect-links' && method === 'GET') return json(overview);
			if (route === 'connect-links' && method === 'POST') return json(connectFixture.created, 201);
			if (route === `connect-links/${linkId}/revoke` && method === 'POST') {
				if (!usedMeanwhile) return refusal(400, 'invalid_request', 'Try that again in a moment.');
				Object.assign(overview.links[0], { status: 'used', usedAt: '2030-01-01 12:30:00' });
				return refusal(409, 'connect_link_used', used);
			}
			return null;
		},
	});
	await harness.shell.showTab('connect');
	await waitFor(() => harness.content.textContent.includes('Jordan Ellis') && harness.idle(), 'connect links loaded');
	const typeName = async () => {
		harness.pageButton('Revoke').click();
		await waitFor(() => harness.dialogButton('Continue') !== undefined, 'warning');
		harness.dialogButton('Continue').click();
		await waitFor(() => harness.dialogButton('Revoke link') !== undefined, 'typed-name step');
		harness.set(harness.dialog().querySelector('input[type="text"]'), 'Jordan Ellis');
		harness.dialogButton('Revoke link').click();
	};
	const cardShown = () => harness.content.textContent.includes('Link for Jordan Ellis is ready');

	harness.pageButton('Create a link').click();
	await waitFor(() => harness.dialog()?.querySelector('input[type="radio"]'), 'person chooser');
	harness.dialog().querySelector('input[type="radio"]').click();
	harness.dialogButton('Create link').click();
	await waitFor(() => cardShown() && harness.idle(), 'link made');

	// Refused while the link still works: the dialog says why, and the card stays, to share it.
	await typeName();
	await waitFor(() => harness.dialogError() === 'Try that again in a moment.' && harness.idle(), 'reason shown');
	assert.ok(cardShown());
	harness.dialogButton('Close').click();

	// Used on another phone meanwhile: nothing is left to share.
	usedMeanwhile = true;
	await typeName();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'dialog closed');
	assert.equal(harness.toast().textContent, used);
	assert.equal(cardShown(), false);
	assert.equal(harness.pageButton('Share link'), undefined);
	assert.equal(harness.pageButton('Copy link'), undefined);
	assert.equal(harness.pageButton('Revoke'), undefined, 'nothing left to revoke');
});

/* ------------------------------------------------------------------ */
/* S1 and S4: the switchers say which choice is on; badges and notices have looks. */
/* ------------------------------------------------------------------ */

test('Shepherding\'s switcher and filters mark the chosen button with aria-pressed', async (t) => {
	const harness = await openShepherding(t, ({ route, method }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(shepFixture.bundle);
		if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
		return null;
	});
	const bars = () => [...harness.content.querySelectorAll('[role="group"]')];
	const pressed = (bar) => [...bar.querySelectorAll('button')].filter((b) => b.getAttribute('aria-pressed') === 'true').map((b) => b.textContent);

	assert.deepEqual(bars().map((bar) => bar.getAttribute('aria-label')), ['Shepherding sections', 'Shepherding calls to show']);
	assert.ok(bars().every((bar) => bar.classList.contains('clm-ops-segmented')));
	assert.ok(bars()[1].classList.contains('clm-ops-segmented--fit'));
	assert.deepEqual(pressed(bars()[0]), ['Calls']);
	assert.deepEqual(pressed(bars()[1]), ['Upcoming']);
	assert.equal(harness.content.querySelector('.is-active'), null);

	harness.pageButton('Past').click();
	assert.deepEqual(pressed(bars()[1]), ['Past']);
	assert.equal(bars()[1].querySelector('button').getAttribute('aria-pressed'), 'false');

	harness.pageButton('Group visits').click();
	await waitFor(() => harness.content.textContent.includes('Group 4') && harness.idle(), 'group visits drawn');
	assert.deepEqual(bars().map((bar) => bar.getAttribute('aria-label')), ['Shepherding sections', 'Group visits to show']);
	assert.deepEqual(pressed(bars()[0]), ['Group visits']);
	harness.pageButton('Past').click();
	assert.equal(harness.content.querySelector('.clm-empty-state').textContent, 'No group visits in the last year.');

	// Back on Calls, which kept Past.
	harness.pageButton('Calls').click();
	await waitFor(() => pressed(bars()[0]).join() === 'Calls', 'calls drawn');
	assert.deepEqual(pressed(bars()[1]), ['Past']);
	assert.ok(harness.content.textContent.includes('Eve Publisher'));
	harness.pageButton('Upcoming').click();
	assert.deepEqual(pressed(bars()[1]), ['Upcoming']);
	assert.ok(harness.content.textContent.includes('Dora Publisher'));
});

test('cards show their badges in a row, and every badge and notice class has a style', async (t) => {
	const bundle = structuredClone(fsmFixture.bundle);
	bundle.meetings[0].conductorAway = true;
	const harness = await openFsm(t, ({ route, method }) => {
		if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
		return null;
	});
	const rows = [...harness.content.querySelectorAll('.clm-assignment-badges')];
	assert.equal(rows.length, bundle.meetings.length);
	assert.deepEqual([...rows[2].children].map((badge) => [badge.className, badge.textContent]), [
		['clm-badge clm-badge--info', 'Midweek'],
		['clm-badge clm-badge--info', 'Weekly'],
		['clm-badge clm-badge--cancelled', 'Cancelled'],
	]);
	assert.ok(harness.content.querySelector('.clm-app-notice.clm-app-notice--warning'));

	const shep = await openShepherding(t, ({ route, method }) => {
		if (route === 'shepherding-calls' && method === 'GET') return json(shepFixture.bundle);
		if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
		return null;
	});
	shep.pageButton('All').click();
	const status = [...shep.content.querySelectorAll('.clm-app-card .clm-assignment-badges .clm-badge')].map((badge) => badge.textContent);
	assert.deepEqual(status, ['Planned', 'Completed', 'Planned']);

	const rule = (selector) => new RegExp(`(^|\\n|,\\s*)${selector.replace(/[.[\]"=-]/g, '\\$&')}\\s*[{,]`).test(styles);
	for (const selector of [
		'.clm-assignment-badges',
		'.clm-badge',
		'.clm-badge--info',
		'.clm-badge--review',
		'.clm-badge--cancelled',
		'.clm-app-notice--warning',
		'.clm-ops-segmented--fit button',
	]) {
		assert.ok(rule(selector), `${selector} has a rule`);
	}
	assert.match(styles, /\.clm-app-notice--warning\s*\{[^}]*background:\s*var\(--clm-app-warning-bg\)/);
	assert.match(styles, /\.clm-badge--cancelled\s*\{[^}]*background:\s*var\(--clm-app-error-bg\)/);
	// Next to the rules they belong with, not at the end of the file.
	assert.ok(styles.indexOf('.clm-app-notice--warning {') > styles.indexOf('.clm-app-notice--error {'));
	assert.ok(styles.indexOf('.clm-app-notice--warning {') < styles.indexOf('.clm-messages,'));
	assert.ok(styles.indexOf('.clm-badge {') > styles.indexOf('.clm-ops-badge-on {'));
	assert.ok(styles.indexOf('.clm-ops-segmented--fit button {') > styles.indexOf('.clm-ops-segmented--secondary button[aria-pressed="true"] {'));
	assert.ok(styles.indexOf('.clm-ops-segmented--fit button {') < styles.indexOf('.clm-ops-graph-toolbar {'));
});
