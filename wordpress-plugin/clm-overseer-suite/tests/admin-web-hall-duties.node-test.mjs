// Node-native harness for the administrator shell's Hall cleaning tab; the
// filename intentionally avoids Vitest discovery. admin-web-app.mjs imports the
// extensionless "./core" URL the plugin serves, so both modules are copied into
// a temporary ES-module directory, and the shell runs in a jsdom page.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const fixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-hall-duties-v2.json', import.meta.url),
	'utf8'
));
const origin = 'https://example.test';
const deviceId = 'admin-device-1';

async function loadModules(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-web-hall-'));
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

/**
 * Mount the shell for a Secretary device (schedule:read only, unless `scopes`
 * and `wpRole` say otherwise) whose linked publisher may be a territory
 * servant. `answer` replies to territory requests after GET territory-servant,
 * and `servantAnswer` may replace an answer to GET territory-servant; every
 * request is recorded.
 */
async function mountShell(t, { answer = () => null, share = null, scopes = ['schedule:read'], wpRole = 'clm_secretary' }) {
	const { admin } = await loadModules(t);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<nav id="clm-admin-nav"></nav>
			<p id="clm-admin-status"></p>
			<button id="clm-admin-refresh" type="button">Refresh section</button>
			<button id="clm-admin-disconnect" type="button">Disconnect this device</button>
			<div id="clm-admin-content"></div>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	const shared = [];
	const calls = { servantLoads: 0, writes: [], reads: [] };
	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		CustomEvent: dom.window.CustomEvent,
		navigator: share
			? { canShare: () => true, share: async (data) => { shared.push(data); } }
			: {},
		fetch: async (url, options) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					participant: { participantId: 'p-1', displayName: 'Thandi Test' },
					wpRole,
					wpRoleLabel: null,
					isAdministrator: false,
				});
			}
			if (route === 'schedule') return json({ code: 'unavailable', message: 'Not in this test.' }, 503);
			if (route === 'territory-servant') {
				calls.servantLoads += 1;
				return json({ contractVersion: 1, isTerritoryServant: false });
			}
			if (options.method === 'POST' || options.method === 'PUT') {
				calls.writes.push({ route, body: options.body === undefined ? undefined : JSON.parse(options.body) });
			} else {
				calls.reads.push({ route, query: Object.fromEntries(parsed.searchParams) });
			}
			const reply = await answer(route, { method: options.method, query: Object.fromEntries(parsed.searchParams) });
			if (reply) return reply;
			throw new Error(`Unexpected administrator web request: ${route}`);
		},
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	t.after(() => {
		for (const [name, descriptor] of previous) {
			if (descriptor === null) delete globalThis[name];
			else Object.defineProperty(globalThis, name, descriptor);
		}
		dom.window.close();
	});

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
	await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: 'test',
		helpers: { showMessage: (text) => messages.push(text) },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => {},
	});
	const document = dom.window.document;
	const content = document.querySelector('#clm-admin-content');
	const panel = document.querySelector('#clm-admin-panel');
	return {
		calls,
		content,
		messages,
		panel,
		shared,
		tabs: () => [...document.querySelectorAll('#clm-admin-nav button')].map((button) => button.textContent),
		button: (root, text) => [...root.querySelectorAll('button')].filter((node) => node.textContent === text).at(-1),
		openTab: (label) => [...document.querySelectorAll('#clm-admin-nav button')].find((button) => button.textContent === label).click(),
		refresh: () => document.querySelector('#clm-admin-refresh').click(),
		article: (start) => [...content.querySelectorAll('article')].find((article) => article.textContent.startsWith(start)),
		dialog: () => panel.querySelector('.clm-admin-dialog'),
	};
}


function hallAnswer(extra = () => null) {
	return async (route, request) => {
		if (route === 'hall-duties' && request.method === 'GET') return json(fixture.plan);
		if (route === 'hall-duties' && request.method === 'PUT') return json(fixture.plan);
		if (route === 'hall-duties/fill') return json({ ...fixture.plan, filled: fixture.fill.filled });
		return extra(route, request);
	};
}

test('the hall tab names each congregation week and saves a congregation by its ID', async (t) => {
	const shell = await mountShell(t, { answer: hallAnswer() });
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="hall"]').click();
	await waitFor(() => shell.content.textContent.includes('Fill weeks with a pattern'), 'the hall plan');
	assert.ok(shell.article('Week of').textContent.includes('Gardening: Lakeside Demo Congregation'));
	assert.ok(shell.content.textContent.includes('Cleaning: Group 1 (your group)'));

	const last = [...shell.content.querySelectorAll('article')].at(-1);
	// Every week's button says which week it changes, for VoiceOver.
	const names = [...shell.content.querySelectorAll('article button')].map((button) => button.getAttribute('aria-label'));
	assert.equal(new Set(names).size, names.length);
	assert.ok(names.every((name) => /^Change this week, week of \S/.test(name)));
	shell.button(last, 'Change this week').click();
	const dialog = shell.dialog();
	const [cleaning, gardening] = dialog.querySelectorAll('select');
	assert.deepEqual([...gardening.options].map((option) => [option.value, option.textContent]), [
		['', 'Not planned yet'],
		['1', 'Group 1 (your group)'],
		['2', 'Group 2'],
		['c:1', 'Lakeside Demo Congregation'],
		['c:2', 'Hillview Demo Congregation'],
	]);
	cleaning.value = '2';
	gardening.value = 'c:2';
	shell.button(dialog, 'Save this week').click();
	await waitFor(() => shell.calls.writes.length === 1, 'the save');
	assert.deepEqual(shell.calls.writes, [{ route: 'hall-duties', body: { weeks: [fixture.save.weeks[0]] } }]);
});

test('the rotation helper sends the pattern and the rota PDF names congregations only', async (t) => {
	const pdf = new TextEncoder().encode('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n');
	const shell = await mountShell(t, {
		share: true,
		answer: hallAnswer((route) => (route === 'hall-duties/rota-pdf'
			? new Response(pdf, { headers: { 'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="clm-hall-rota-2026-10-12-26-weeks.pdf"' } })
			: null)),
	});
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="hall"]').click();
	await waitFor(() => shell.content.textContent.includes('Fill weeks with a pattern'), 'the hall plan');

	shell.button(shell.content, 'Fill weeks with a pattern').click();
	const dialog = shell.dialog();
	const [from, weeks, duties, first, second] = dialog.querySelectorAll('select');
	assert.equal(from.value, '2026-10-26');
	weeks.value = '4';
	assert.equal(duties.value, 'both');
	first.value = '2';
	second.value = 'c:1';
	shell.button(dialog, 'Fill unplanned weeks').click();
	await waitFor(() => shell.calls.writes.length === 1, 'the fill');
	assert.deepEqual(shell.calls.writes, [{ route: 'hall-duties/fill', body: fixture.fill.request }]);
	await waitFor(() => shell.messages.includes(`Filled ${fixture.fill.filled} duties. Weeks already planned kept their choice.`), 'the filled note');

	await waitFor(() => shell.button(shell.content, 'Share rota (PDF)') !== undefined, 'the share button');
	shell.button(shell.content, 'Share rota (PDF)').click();
	await waitFor(() => shell.shared.length === 1, 'the share sheet');
	assert.deepEqual(shell.calls.reads.filter((read) => read.route === 'hall-duties/rota-pdf'), [{ route: 'hall-duties/rota-pdf', query: { weeks: '26' } }]);
	assert.match(shell.shared[0].files[0].name, new RegExp(fixture.routes.rotaPdf.fileNamePattern));
});

test('hall week dialog stays open while saving, keeps selections on failure, and closes on retry or scope error', async (t) => {
	let releaseSave = null;
	let saveAttempt = 0;
	let failMode = 'server';
	const shell = await mountShell(t, {
		answer: async (route, request) => {
			if (route === 'hall-duties' && request.method === 'GET') return json(fixture.plan);
			if (route === 'hall-duties' && request.method === 'PUT') {
				saveAttempt += 1;
				if (releaseSave) {
					const wait = releaseSave;
					releaseSave = null;
					await wait;
				}
				if (saveAttempt === 1 && failMode === 'server') {
					return json({ code: 'clm_unavailable', message: 'WordPress could not save the hall plan.' }, 503);
				}
				if (failMode === 'scope') {
					return json({ code: 'clm_mobile_scope_forbidden', message: 'This device is not allowed to perform that action.' }, 403);
				}
				return json(fixture.plan);
			}
			return null;
		},
	});
	const doc = shell.panel.ownerDocument;
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="hall"]').click();
	await waitFor(() => shell.content.textContent.includes('Fill weeks with a pattern'), 'the hall plan');

	const last = [...shell.content.querySelectorAll('article')].at(-1);
	shell.button(last, 'Change this week').click();
	const dialog = shell.dialog();
	const [cleaning, gardening] = dialog.querySelectorAll('select');
	cleaning.value = '2';
	gardening.value = 'c:2';

	let resolveSave;
	releaseSave = new Promise((resolve) => { resolveSave = resolve; });
	shell.button(dialog, 'Save this week').click();

	await waitFor(() => shell.button(dialog, 'Save this week').disabled, 'in-flight busy state');
	assert.equal(shell.dialog(), dialog, 'dialog stays open while saving');
	assert.equal(cleaning.disabled, true);
	assert.equal(gardening.disabled, true);
	assert.equal(shell.button(dialog, 'Close').disabled, true);

	// Escape and backdrop clicks are blocked while saving.
	doc.dispatchEvent(new doc.defaultView.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
	shell.panel.querySelector('.clm-ops-dialog-overlay').click();
	assert.equal(shell.dialog(), dialog, 'dialog cannot be dismissed while saving');

	resolveSave();
	const alert = dialog.querySelector('[role="alert"]');
	await waitFor(() => !alert.hidden && alert.textContent.includes('WordPress could not save the hall plan.'), 'inline error');
	assert.equal(shell.dialog(), dialog, 'dialog stays open after failed save');
	assert.equal(cleaning.value, '2', 'cleaning selection is preserved');
	assert.equal(gardening.value, 'c:2', 'gardening selection is preserved');
	assert.equal(cleaning.disabled, false);
	assert.equal(gardening.disabled, false);
	assert.equal(shell.button(dialog, 'Save this week').disabled, false);
	assert.equal(shell.button(dialog, 'Close').disabled, false);

	// Retry succeeds and closes the dialog.
	shell.button(dialog, 'Save this week').click();
	await waitFor(() => shell.dialog() === null, 'dialog closed after retry');
	await waitFor(() => shell.messages.includes('Hall cleaning saved.'), 'saved confirmation');

	// Scope error closes the dialog automatically.
	failMode = 'scope';
	const refreshedLast = [...shell.content.querySelectorAll('article')].at(-1);
	shell.button(refreshedLast, 'Change this week').click();
	const secondDialog = shell.dialog();
	shell.button(secondDialog, 'Save this week').click();
	await waitFor(() => shell.dialog() === null, 'dialog closed on scope error');
});

test('hall fill dialog preserves multi-turn pattern and Add a turn boundary disabled state after failed save', async (t) => {
	let releaseFill = null;
	let fillAttempt = 0;
	const shell = await mountShell(t, {
		answer: async (route, request) => {
			if (route === 'hall-duties' && request.method === 'GET') return json(fixture.plan);
			if (route === 'hall-duties/fill' && request.method === 'POST') {
				fillAttempt += 1;
				if (releaseFill) {
					const wait = releaseFill;
					releaseFill = null;
					await wait;
				}
				if (fillAttempt <= 2) {
					return json({ code: 'clm_unavailable', message: 'Fill failed on a weak connection.' }, 503);
				}
				return json({ ...fixture.plan, filled: fixture.fill.filled });
			}
			return null;
		},
	});
	const doc = shell.panel.ownerDocument;
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="hall"]').click();
	await waitFor(() => shell.content.textContent.includes('Fill weeks with a pattern'), 'the hall plan');

	shell.button(shell.content, 'Fill weeks with a pattern').click();
	const dialog = shell.dialog();
	const addTurn = shell.button(dialog, 'Add a turn');
	const fillBtn = shell.button(dialog, 'Fill unplanned weeks');
	const [from, weeks, duties, first, second] = dialog.querySelectorAll('select');
	weeks.value = '4';
	duties.value = 'cleaning';
	first.value = '2';
	second.value = 'c:1';

	// First failure while below HALL_PATTERN_MAX: Add a turn re-enables.
	let resolveFill;
	releaseFill = new Promise((resolve) => { resolveFill = resolve; });
	fillBtn.click();
	await waitFor(() => fillBtn.disabled, 'in-flight fill busy state');
	assert.equal(from.disabled, true);
	assert.equal(weeks.disabled, true);
	assert.equal(duties.disabled, true);
	assert.equal(first.disabled, true);
	assert.equal(second.disabled, true);
	assert.equal(addTurn.disabled, true);
	assert.equal(shell.button(dialog, 'Close').disabled, true);
	doc.dispatchEvent(new doc.defaultView.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
	shell.panel.querySelector('.clm-ops-dialog-overlay').click();
	assert.equal(shell.dialog(), dialog);

	resolveFill();
	const alert = dialog.querySelector('[role="alert"]');
	await waitFor(() => !alert.hidden && alert.textContent.includes('Fill failed on a weak connection.'), 'inline fill error');
	assert.equal(shell.dialog(), dialog);
	assert.equal(weeks.value, '4');
	assert.equal(duties.value, 'cleaning');
	assert.equal(first.value, '2');
	assert.equal(second.value, 'c:1');
	assert.equal(addTurn.disabled, false, 'Add a turn re-enables when below the limit');

	// Reach the HALL_PATTERN_MAX boundary and fail again: Add a turn must stay disabled.
	while (!addTurn.disabled) {
		addTurn.click();
	}
	assert.equal(addTurn.disabled, true);
	assert.equal(addTurn.dataset.clmBoundaryDisabled, '1');
	const turnSelects = [...dialog.querySelectorAll('.clm-hall-fill-turns select')];
	turnSelects.at(-1).value = '1';

	fillBtn.click();
	await waitFor(() => fillAttempt === 2 && !fillBtn.disabled, 'second fill failure settled');
	assert.equal(shell.dialog(), dialog);
	assert.equal(addTurn.disabled, true, 'Add a turn stays disabled at the turn limit after a failed save');
	assert.equal(turnSelects.at(-1).value, '1', 'added turn selection stays intact');
	assert.equal(turnSelects.every((picker) => !picker.disabled), true);

	// Third attempt succeeds and closes the dialog.
	fillBtn.click();
	await waitFor(() => shell.dialog() === null, 'dialog closed after fill retry succeeds');
	await waitFor(() => shell.messages.includes(`Filled ${fixture.fill.filled} duties. Weeks already planned kept their choice.`), 'filled confirmation');
});

test('a refused or unanswered hall change says why in the dialog with the focus, is sent once, and its button has the focus after it is saved', async (t) => {
	const refusals = [
		() => json({ code: 'clm_conflict', message: 'The plan was changed.' }, 409),
		() => json({ code: 'clm_validation', message: 'That group is not active.' }, 422),
		() => { throw new TypeError('Failed to fetch'); },
	];
	const shell = await mountShell(t, {
		answer: async (route, { method }) => {
			if (route === 'hall-duties' && method === 'PUT' && refusals.length > 0) return refusals.shift()();
			return hallAnswer()(route, { method });
		},
	});
	const doc = shell.panel.ownerDocument;
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="hall"]').click();
	await waitFor(() => shell.content.textContent.includes('Fill weeks with a pattern'), 'the hall plan');
	const opener = shell.button([...shell.content.querySelectorAll('article')].at(-1), 'Change this week');
	opener.focus();
	opener.click();
	const dialog = shell.dialog();
	dialog.querySelector('select').value = '2';
	const alert = dialog.querySelector('[role="alert"]');
	for (const [index, reason] of ['The plan was changed.', 'That group is not active.', 'could not reach WordPress'].entries()) {
		const save = shell.button(dialog, 'Save this week');
		save.focus();
		save.click();
		save.click();
		await waitFor(() => alert.textContent.includes(reason) && !save.disabled, reason);
		assert.equal(shell.calls.writes.length, index + 1, 'a second press sends nothing');
		assert.equal(shell.dialog(), dialog);
		assert.equal(doc.activeElement, alert);
		assert.equal(dialog.querySelector('select').value, '2');
	}
	shell.button(dialog, 'Save this week').click();
	await waitFor(() => shell.messages.includes('Hall cleaning saved.'), 'the confirmation');
	assert.equal(shell.dialog(), null);
	assert.equal(opener.isConnected, false, 'the plan was drawn again');
	assert.equal(doc.activeElement, shell.button([...shell.content.querySelectorAll('article')].at(-1), 'Change this week'));
	assert.ok([...shell.panel.querySelectorAll('button')].every((button) => !button.disabled), 'no button stays off');
});
