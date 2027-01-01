// The territory manager dialogs in admin-web-app.mjs (Mark complete and Approve request): the
// native date fields, and the circuit overseer's name, which is shown and sent only when needed.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const fixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-territory-servant-v1.json', import.meta.url),
	'utf8'
));
// Its "today" is the congregation's date, which is not this computer's.
const scheduleFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-schedule-v2.json', import.meta.url),
	'utf8'
));
const origin = 'https://example.test';
const deviceId = 'admin-device-territory-dialogs';
const MANAGER_SCOPES = [
	'schedule:read',
	'territories:cards:read',
	'territories:request',
	'territories:complete',
	'territories:manage',
];

async function loadModules(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-territory-dialogs-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	return { admin };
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

async function mountManagerShell(t) {
	const { admin } = await loadModules(t);
	const dom = new JSDOM(`<!doctype html><body><main class="clm-participant-shell">
		<p id="clm-app-message" role="status" tabindex="-1"></p>
		<section id="clm-admin-panel" hidden>
			<header>
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h1 id="clm-admin-title"></h1>
				<p id="clm-admin-status"></p>
				<button id="clm-admin-refresh" type="button">Refresh section</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main></body>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });

	const writes = [];
	const requestsFixture = {
		contractVersion: 1,
		groups: structuredClone(fixture.servant.portfolio.groups),
		requests: [structuredClone(fixture.servant.requests[1])],
	};

	const cardDetail = {
		...structuredClone(fixture.card),
		territoryId: 'terr-2',
		number: 2,
		locality: 'Westbrook',
		mapCard: null,
		highlightedRoads: [],
	};

	let shell = null;
	let underWay = 0;
	const rawFetch = async (url, options = {}) => {
		const parsed = new URL(String(url));
		const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
		const method = options.method || 'GET';
		if (route === 'me') {
			return json({
				deviceId,
				mode: 'admin',
				scopes: MANAGER_SCOPES,
				participant: { participantId: 'p-1', displayName: 'Kabelo Test' },
				wpRole: 'clm_service_overseer',
				wpRoleLabel: 'Service Overseer',
				isAdministrator: false,
			});
		}
		if (route === 'territory-servant') {
			return json(structuredClone(fixture.notServant));
		}
		if (route === 'territory-cards') {
			return json(structuredClone(fixture.servant.portfolio));
		}
		if (route === 'territory-cards/terr-2') {
			return json(cardDetail);
		}
		if (route === 'territory-requests') {
			return json(requestsFixture);
		}
		if (method === 'POST') {
			writes.push({
				route,
				body: options.body === undefined ? undefined : JSON.parse(String(options.body)),
			});
			return json({ ok: true });
		}
		if (route === 'schedule') return json(structuredClone(scheduleFixture));
		if (route === 'overview/admin' || route === 'hall-duties' || route === 'inbox') {
			return json({ code: 'unavailable', message: 'Not in this test.' }, 503);
		}
		return json({ code: 'not_found', message: `Unhandled ${route}` }, 404);
	};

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
		fetch: async (...args) => {
			underWay += 1;
			try {
				return await rawFetch(...args);
			} finally {
				underWay -= 1;
			}
		},
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	t.after(async () => {
		shell?.unmount();
		for (let quiet = 0; quiet < 3; quiet = underWay === 0 ? quiet + 1 : 0) {
			await new Promise((resolve) => setTimeout(resolve, 5));
		}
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
		scopes: MANAGER_SCOPES,
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const messages = [];
	const doc = dom.window.document;
	shell = await admin.mountAdminShell({
		root: doc.querySelector('.clm-participant-shell'),
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.345',
		helpers: {
			element: (tag, cls, text = '') => {
				const node = doc.createElement(tag);
				if (cls) node.className = cls;
				if (text) node.textContent = text;
				return node;
			},
			showMessage: (text, kind = 'info') => {
				messages.push({ text, kind });
			},
		},
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	});

	// The schedule says which day it is in the congregation.
	for (let quiet = 0; quiet < 3; quiet = underWay === 0 ? quiet + 1 : 0) {
		await new Promise((resolve) => setTimeout(resolve, 5));
	}

	const content = doc.querySelector('#clm-admin-content');
	const dialog = () => doc.querySelector('.clm-admin-dialog');
	return {
		doc,
		content,
		writes,
		messages,
		dialog,
		openTab: (label) => [...doc.querySelectorAll('#clm-admin-nav button')].find((button) => button.textContent.trim() === label).click(),
		button: (root, text) => [...root.querySelectorAll('button')].find((node) => node.textContent.trim() === text),
	};
}

test('Territory Mark complete dialog uses a native date input with a clean label and validates dates', async (t) => {
	const shell = await mountManagerShell(t);
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('Westbrook'), 'territory cards list');

	const cardBtn = shell.content.querySelector('[data-clm-territory-control="card-terr-2"]');
	assert.ok(cardBtn, 'expected card button for terr-2');
	cardBtn.click();
	await waitFor(() => shell.button(shell.content, 'Mark complete'), 'Mark complete button');

	shell.button(shell.content, 'Mark complete').click();
	await waitFor(() => shell.dialog() !== null, 'Mark complete dialog');

	const dialog = shell.dialog();
	const dateLabel = [...dialog.querySelectorAll('label')].find((label) => label.textContent.includes('Completion date'));
	assert.ok(dateLabel, 'expected Completion date label');
	assert.equal(dateLabel.textContent.trim(), 'Completion date');

	const dateInput = dateLabel.querySelector('input');
	assert.ok(dateInput, 'expected completion date input');
	assert.equal(dateInput.type, 'date');
	assert.equal(dateInput.value, scheduleFixture.today, 'starts on the congregation\'s date, not the device\'s');
	assert.equal(dateInput.max, scheduleFixture.today);

	// Empty date is rejected with a plain prompt and sends no POST.
	dateInput.value = '';
	shell.button(dialog, 'Mark complete').click();
	assert.equal(shell.messages.at(-1)?.text, 'Choose a completion date.');
	assert.equal(shell.writes.length, 0);

	// Valid date submits the expected payload.
	dateInput.value = '2030-01-08';
	shell.button(dialog, 'Mark complete').click();
	await waitFor(() => shell.writes.length === 1, 'complete POST');
	assert.deepEqual(shell.writes[0], {
		route: 'territory-cards/terr-2/complete',
		body: { dateCompleted: '2030-01-08' },
	});
});

test('Territory Approve request dialog uses a native date input, hides overseer name by default, and clears stale names', async (t) => {
	const shell = await mountManagerShell(t);
	shell.openTab('Maps');
	await waitFor(() => shell.button(shell.content, 'Approve'), 'Approve button on open request');

	shell.button(shell.content, 'Approve').click();
	await waitFor(() => shell.dialog() !== null, 'Approve request dialog');

	const dialog = shell.dialog();
	const labels = [...dialog.querySelectorAll('label')];
	const nameLabel = labels.find((label) => label.textContent.includes('Circuit overseer name'));
	const dateLabel = labels.find((label) => label.textContent.includes('Date assigned'));
	const radios = [...dialog.querySelectorAll('input[type="radio"]')];
	assert.equal(radios.length, 2, 'expected Service group and Circuit overseer radios');
	const [groupRadio, overseerRadio] = radios;

	assert.ok(nameLabel, 'expected Circuit overseer name label');
	assert.equal(nameLabel.hidden, true, 'Circuit overseer name should be hidden by default');
	assert.ok(dateLabel, 'expected Date assigned label');
	assert.equal(dateLabel.textContent.trim(), 'Date assigned');

	const dateInput = dateLabel.querySelector('input');
	assert.ok(dateInput, 'expected assignment date input');
	assert.equal(dateInput.type, 'date');
	assert.equal(dateInput.value, scheduleFixture.today, 'starts on the congregation\'s date, not the device\'s');

	// Switching to Circuit overseer reveals the name field.
	overseerRadio.checked = true;
	overseerRadio.dispatchEvent(new shell.doc.defaultView.Event('change'));
	assert.equal(nameLabel.hidden, false, 'Circuit overseer name should be visible when Circuit overseer is selected');

	const nameInput = nameLabel.querySelector('input');
	nameInput.value = '  Brother Visiting  ';

	// Switching back to Service group hides the field and ensures stale text is not sent.
	groupRadio.checked = true;
	groupRadio.dispatchEvent(new shell.doc.defaultView.Event('change'));
	assert.equal(nameLabel.hidden, true, 'Circuit overseer name should hide again when Service group is selected');

	// Empty date is rejected with a plain prompt.
	dateInput.value = '';
	shell.button(dialog, 'Approve request').click();
	assert.equal(shell.messages.at(-1)?.text, 'Choose an assignment date.');
	assert.equal(shell.writes.length, 0);

	// A year left half typed is a valid date for the browser, but never what was meant.
	dateInput.value = '0203-01-18';
	assert.equal(dateInput.value, '0203-01-18');
	shell.button(dialog, 'Approve request').click();
	assert.equal(shell.messages.at(-1)?.text, 'Check the year of the assignment date.');
	assert.equal(shell.writes.length, 0);

	// As Service group no circuit overseer is sent at all, whatever was typed: WordPress answers
	// 400 to the field, even empty, with a group (ReminderAndTerritoryRoutesEndToEndTest).
	dateInput.value = '2030-01-18';
	shell.button(dialog, 'Approve request').click();
	await waitFor(() => shell.writes.length === 1, 'group approve POST');
	assert.deepEqual(shell.writes[0], {
		route: 'territory-requests/req-2/approve',
		body: {
			assigneeType: 'group',
			dateAssigned: '2030-01-18',
		},
	});
});

test('Territory Approve request dialog submits trimmed circuitOverseerName when Circuit overseer is selected', async (t) => {
	const shell = await mountManagerShell(t);
	shell.openTab('Maps');
	await waitFor(() => shell.button(shell.content, 'Approve'), 'Approve button on open request');

	shell.button(shell.content, 'Approve').click();
	await waitFor(() => shell.dialog() !== null, 'Approve request dialog');

	const dialog = shell.dialog();
	const [, overseerRadio] = [...dialog.querySelectorAll('input[type="radio"]')];
	const labels = [...dialog.querySelectorAll('label')];
	const nameLabel = labels.find((label) => label.textContent.includes('Circuit overseer name'));
	const dateLabel = labels.find((label) => label.textContent.includes('Date assigned'));

	overseerRadio.checked = true;
	overseerRadio.dispatchEvent(new shell.doc.defaultView.Event('change'));
	assert.equal(nameLabel.hidden, false);

	// The name is needed once its field is shown.
	shell.button(dialog, 'Approve request').click();
	assert.equal(shell.messages.at(-1)?.text, 'Enter the circuit overseer\u2019s name.');
	assert.equal(shell.dialog(), dialog, 'the dialog stays open');
	assert.equal(shell.writes.length, 0);

	nameLabel.querySelector('input').value = '  Brother Visiting  ';
	dateLabel.querySelector('input').value = '2030-01-20';
	shell.button(dialog, 'Approve request').click();

	await waitFor(() => shell.writes.length === 1, 'circuit overseer approve POST');
	assert.deepEqual(shell.writes[0], {
		route: 'territory-requests/req-2/approve',
		body: {
			assigneeType: 'circuit_overseer',
			circuitOverseerName: 'Brother Visiting',
			dateAssigned: '2030-01-20',
		},
	});
});
