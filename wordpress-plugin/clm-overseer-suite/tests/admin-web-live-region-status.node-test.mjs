// Node-native JSDOM tests for WCAG 2.2 SC 4.1.3 status messages: the PDF export
// dialogs, the debounced publisher directory count, and the Revoke dialog's hint.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

import { renderOpsSection } from '../assets/admin-web-ops.mjs';

const connectFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url),
	'utf8'
));

const origin = 'https://example.test';
const deviceId = 'admin-live-region-device-1';
const PDF_BYTES = new TextEncoder().encode('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n');

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function delay(ms) {
	return new Promise((resolve) => setTimeout(resolve, ms));
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await delay(5);
	}
}

function assertPoliteLiveRegion(node, label) {
	assert.ok(node, `${label} should exist`);
	assert.equal(node.getAttribute('role'), 'status', `${label} must have role="status"`);
	assert.equal(node.getAttribute('aria-live'), 'polite', `${label} must have aria-live="polite"`);
	assert.equal(node.getAttribute('aria-atomic'), 'true', `${label} must have aria-atomic="true"`);
}

function installDom(t, html = '<!doctype html><body><div id="root"></div></body>', extraGlobals = {}) {
	const dom = new JSDOM(html, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });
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
		Node: dom.window.Node,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		File: dom.window.File,
		MutationObserver: dom.window.MutationObserver,
		...extraGlobals,
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	t.after(() => {
		for (const [name, descriptor] of previous.entries()) {
			if (descriptor) Object.defineProperty(globalThis, name, descriptor);
			else delete globalThis[name];
		}
		dom.window.close();
	});
	return dom;
}

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-live-region-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

test('Public Talk Schedule PDF and Away Talks PDF dialogs render mounted polite live regions and announce progress and completion', async (t) => {
	const shared = [];
	let resolvePdf = null;
	const dom = installDom(t, '<!doctype html><body><div id="root"></div></body>', {
		navigator: {
			share: async (payload) => { shared.push(payload); },
			canShare: () => true,
		},
	});
	const container = dom.window.document.getElementById('root');

	const ctx = {
		scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
		request: async (method, path) => {
			if (path === '/schedule' || path === '/public-talks') {
				return {
					today: '2026-12-18',
					from: '2026-12-01',
					to: '2027-02-28',
					publicTalks: [],
					talks: [],
					groups: [],
				};
			}
			if (path === '/public-talk-programme' || path === '/public-talks/programme') {
				return {
					today: '2026-12-18',
					outlines: [],
					visitingSpeakers: [],
					awayTalks: [],
					localSpeakers: [],
				};
			}
			return {};
		},
		requestPdf: () => new Promise((resolve) => {
			resolvePdf = resolve;
		}),
	};

	await renderOpsSection('talk-details', container, ctx);

	// 1. Public Talk Schedule PDF dialog
	const scheduleExportBtn = [...container.querySelectorAll('button')].find((b) => b.textContent === 'Export PDF');
	assert.ok(scheduleExportBtn, 'Schedule Export PDF button should render');
	scheduleExportBtn.click();

	const scheduleDialog = dom.window.document.querySelector('[role="dialog"]');
	assert.ok(scheduleDialog, 'Schedule PDF dialog should open');
	const scheduleStatus = scheduleDialog.querySelector('p.clm-ops-message');
	assertPoliteLiveRegion(scheduleStatus, 'Public Talk Schedule PDF status');
	assert.equal(scheduleStatus.isConnected, true, 'status must be mounted before dynamic writes');
	assert.equal(scheduleStatus.textContent, '');

	const scheduleShareBtn = [...scheduleDialog.querySelectorAll('button')].find((b) => b.textContent === 'Share PDF');
	scheduleShareBtn.focus();
	scheduleShareBtn.click();
	assert.equal(scheduleStatus.textContent, 'Preparing PDF…');
	resolvePdf({ bytes: new Uint8Array(PDF_BYTES), filename: 'clm-public-talks-2026-12.pdf' });
	await waitFor(() => scheduleStatus.textContent === 'The PDF was handed to the share sheet.', 'schedule PDF share outcome');
	assert.equal(shared.length, 1);

	const scheduleCloseBtn = [...scheduleDialog.querySelectorAll('button')].find((b) => b.textContent === 'Close');
	scheduleCloseBtn.click();
	assert.equal(dom.window.document.querySelector('[role="dialog"]'), null);

	// 2. Away Talks PDF dialog
	const awayTabBtn = [...container.querySelectorAll('button')].find((b) => b.textContent === 'Away talks');
	assert.ok(awayTabBtn, 'Away talks view switch button should render');
	awayTabBtn.click();
	await waitFor(() => [...container.querySelectorAll('button')].some((b) => b.textContent === 'Add away talk'), 'away talks view rendered');

	const awayExportBtn = [...container.querySelectorAll('button')].find((b) => b.textContent === 'Export PDF' && !b.closest('[hidden]'));
	assert.ok(awayExportBtn, 'Away talks Export PDF button should render');
	awayExportBtn.click();

	const awayDialog = dom.window.document.querySelector('[role="dialog"]');
	assert.ok(awayDialog, 'Away talks PDF dialog should open');
	const awayStatus = awayDialog.querySelector('p.clm-ops-message');
	assertPoliteLiveRegion(awayStatus, 'Away Talks PDF status');
	assert.equal(awayStatus.isConnected, true);
	assert.equal(awayStatus.textContent, '');

	const awayShareBtn = [...awayDialog.querySelectorAll('button')].find((b) => b.textContent === 'Share PDF');
	awayShareBtn.click();
	assert.equal(awayStatus.textContent, 'Preparing PDF…');
	resolvePdf({ bytes: new Uint8Array(PDF_BYTES), filename: 'clm-away-talks-2026-12.pdf' });
	await waitFor(() => awayStatus.textContent === 'The PDF was handed to the share sheet.', 'away PDF share outcome');
	assert.equal(shared.length, 2);
});

test('Publisher directory count line is a polite live region: debounced while typing, immediate for the group filter, plain count when nobody matches', async (t) => {
	const dom = installDom(t);
	const container = dom.window.document.getElementById('root');

	const directoryPayload = {
		groups: [
			{ id: 1, label: 'Group 1' },
			{ id: 2, label: 'Group 2' },
		],
		participants: [
			{ id: 10, firstName: 'Jordan', lastName: 'Ellis', displayName: 'Jordan Ellis', groupId: 1 },
			{ id: 11, firstName: 'Alex', lastName: 'Mokoena', displayName: 'Alex Mokoena', groupId: 2 },
			{ id: 12, firstName: 'Sam', lastName: 'Taylor', displayName: 'Sam Taylor', groupId: 1 },
		],
	};

	await renderOpsSection('directory', container, {
		scopes: ['participants:read'],
		request: async () => directoryPayload,
	});

	const searchInput = container.querySelector('input[aria-label="Search publishers"]');
	const groupFilter = container.querySelector('select[aria-label="Filter by group"]');
	const countLine = container.querySelector('p.clm-ops-message[role="status"]');
	const list = container.querySelector('.clm-ops-list');
	const guidance = 'Nobody matches. Try a different search or group filter.';
	const guidanceCount = () => [...container.querySelectorAll('p')]
		.filter((p) => p.textContent.includes('Nobody matches')).length;
	const type = (value) => {
		searchInput.value = value;
		searchInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	};

	assertPoliteLiveRegion(countLine, 'Publisher directory countLine');
	assert.equal(countLine.textContent, '3 publishers', 'initial load announces count immediately');
	assert.equal(list.querySelectorAll('.clm-ops-card:not([hidden])').length, 3);

	// From here the debounce runs on a mocked clock, so no assertion depends on a real sleep.
	t.mock.timers.enable({ apis: ['setTimeout'] });

	// Typing repaints the list at once but the count line waits for a pause.
	type('J');
	assert.equal(list.querySelectorAll('.clm-ops-card:not([hidden])').length, 1, 'list repaints immediately on first keystroke');
	assert.equal(countLine.textContent, '3 publishers', 'countLine waits for typing pause');

	t.mock.timers.tick(100);
	type('Jor');
	t.mock.timers.tick(274);
	assert.equal(countLine.textContent, '3 publishers', 'second keystroke resets debounce timer');
	t.mock.timers.tick(1);
	assert.equal(countLine.textContent, '1 publisher', 'count settles 275 ms after the last keystroke');

	// Nobody matches: the count line says only the count; the guidance is shown once, in the list.
	type('zzzz-no-match');
	assert.equal(list.querySelectorAll('.clm-ops-card:not([hidden])').length, 0, 'list empties immediately');
	assert.equal(list.querySelector('p.clm-ops-message').textContent, guidance);
	assert.equal(countLine.textContent, '1 publisher', 'countLine debounces zero-match announcement');
	t.mock.timers.tick(275);
	assert.equal(countLine.textContent, '0 publishers');
	assert.equal(guidanceCount(), 1, 'the guidance sentence is on the page once, not also in the count line');

	// Group filter change updates immediately and cancels any pending search debounce.
	type('');
	assert.equal(countLine.textContent, '0 publishers');
	groupFilter.value = '1';
	groupFilter.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	assert.equal(countLine.textContent, '2 publishers', 'groupFilter change updates countLine immediately');
	t.mock.timers.tick(1000);
	assert.equal(countLine.textContent, '2 publishers', 'cancelled search timer does not overwrite groupFilter count');

	// A count line that has left the page is not written to by a pending timer.
	type('Sam');
	assert.equal(countLine.textContent, '2 publishers');
	container.remove();
	assert.equal(countLine.isConnected, false);
	t.mock.timers.tick(1000);
	assert.equal(countLine.textContent, '2 publishers', 'detached countLine is not updated by pending timer');
});

test('Publisher directory toggles card visibility in place across keystrokes and group changes for 150 publishers', async (t) => {
	const dom = installDom(t);
	const container = dom.window.document.getElementById('root');
	const groups = [
		{ id: 1, label: 'Group 1' },
		{ id: 2, label: 'Group 2' },
		{ id: 3, label: 'Group 3' },
	];
	const participants = Array.from({ length: 150 }, (_, i) => ({
		id: i + 1,
		firstName: 'Publisher',
		lastName: `Member ${String(i + 1).padStart(3, '0')}`,
		displayName: `Publisher Member ${String(i + 1).padStart(3, '0')}`,
		groupId: (i % 3) + 1,
	}));

	await renderOpsSection('directory', container, {
		scopes: ['participants:read', 'participants:write'],
		request: async () => ({ groups, participants }),
	});

	const list = container.querySelector('.clm-ops-list');
	const searchInput = container.querySelector('input[aria-label="Search publishers"]');
	const groupFilter = container.querySelector('select[aria-label="Filter by group"]');
	const initialCards = Array.from(list.querySelectorAll('.clm-ops-card'));
	const initialEditButtons = initialCards.map((card) => card.querySelector('button'));
	const addButton = Array.from(list.querySelectorAll('button')).find((btn) => btn.textContent === 'Add publisher');
	assert.equal(initialCards.length, 150);
	assert.ok(addButton, 'Add publisher button should render once');

	const queries = ['m', 'me', 'mem', 'member 1', 'member 14', 'member 149', 'zzzz', ''];
	const started = performance.now();
	for (const query of queries) {
		searchInput.value = query;
		searchInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	}
	const elapsedMs = performance.now() - started;

	// Group filter change also toggles visibility in place.
	groupFilter.value = '2';
	groupFilter.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	assert.equal(list.querySelectorAll('.clm-ops-card:not([hidden])').length, 50);

	groupFilter.value = '0';
	groupFilter.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	assert.equal(list.querySelectorAll('.clm-ops-card:not([hidden])').length, 150);

	const finalCards = Array.from(list.querySelectorAll('.clm-ops-card'));
	for (let i = 0; i < initialCards.length; i += 1) {
		assert.equal(finalCards[i], initialCards[i], `directory card ${i} must keep strict DOM identity`);
		assert.equal(finalCards[i].querySelector('button'), initialEditButtons[i], `Edit button ${i} must keep strict DOM identity`);
	}
	const finalAddButton = Array.from(list.querySelectorAll('button')).find((btn) => btn.textContent === 'Add publisher');
	assert.equal(finalAddButton, addButton, 'Add publisher button must keep strict DOM identity');
	assert.ok(elapsedMs < 1000, `8 keystrokes across 150 directory publishers should stay fast (took ${elapsedMs.toFixed(1)} ms)`);
});

/** Connect phones is a row of More. */
async function openConnectPhones(document) {
	const more = () => [...document.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('More'));
	await waitFor(() => more() !== undefined, 'the bar');
	more().click();
	document.querySelector('[data-clm-more-target="connect"]').click();
}

test('Connect-link revoke dialog statusHint is a polite live region and only mutates when match state transitions', async (t) => {
	const admin = await loadAdminWebApp(t);
	const overview = structuredClone(connectFixture.overviewSince0_1_230);
	const dom = installDom(t, `<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-admin-panel" hidden>
			<header>
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h2 id="clm-admin-title"></h2>
				<p id="clm-admin-status"></p>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" type="button"></button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, {
		navigator: {
			share: async () => {},
			canShare: () => true,
			clipboard: { writeText: async () => {} },
		},
		fetch: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					displayName: 'Sam Secretary',
					wpRole: 'clm_secretary',
					wpRoleLabel: 'Secretary',
					isAdministrator: false,
					participant: null,
					scopes: ['schedule:read'],
					contractVersion: 2,
				});
			}
			if (route === 'connect-links') return json(overview);
			return json({});
		},
	});

	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	let session = {
		deviceId,
		mode: 'admin',
		scopes: ['schedule:read'],
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};

	const shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.247',
		helpers: { showMessage: () => {} },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => {},
		connectionEnded: () => {},
	});

	try {
		await openConnectPhones(dom.window.document);
		await waitFor(() => [...dom.window.document.querySelectorAll('#clm-admin-content article')].some((c) => c.textContent.includes('Alex Mokoena')), 'Connect cards loaded');

		const alexCard = [...dom.window.document.querySelectorAll('#clm-admin-content article')]
			.find((card) => card.querySelector('h3')?.textContent === 'Alex Mokoena' && card.textContent.includes('Not used yet'));
		assert.ok(alexCard, 'Alex Mokoena waiting code card should render');
		alexCard.querySelector('button').click();

		await waitFor(() => [...dom.window.document.querySelectorAll('[role="dialog"] button')].some((b) => b.textContent === 'Continue'), 'Revoke step 1');
		[...dom.window.document.querySelectorAll('[role="dialog"] button')].find((b) => b.textContent === 'Continue').click();

		await waitFor(() => dom.window.document.querySelector('[role="dialog"] input[type="text"]') !== null, 'Revoke step 2');
		const dialog = dom.window.document.querySelector('[role="dialog"]');
		const nameInput = dialog.querySelector('input[type="text"]');
		const statusHint = dialog.querySelector('p.clm-help[role="status"]');
		assertPoliteLiveRegion(statusHint, 'Revoke dialog statusHint');
		assert.equal(statusHint.textContent, 'Revoke code stays off until the name matches.');

		const writes = [];
		const protoDesc = Object.getOwnPropertyDescriptor(dom.window.Node.prototype, 'textContent');
		Object.defineProperty(statusHint, 'textContent', {
			configurable: true,
			get() {
				return protoDesc.get.call(this);
			},
			set(value) {
				writes.push(value);
				protoDesc.set.call(this, value);
			},
		});

		nameInput.focus();
		const typeValue = (val) => {
			nameInput.value = val;
			nameInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
		};

		// Repeated unmatched keystrokes do not mutate statusHint.
		typeValue('A');
		typeValue('Al');
		typeValue('Alex');
		assert.deepEqual(writes, [], 'unmatched keystrokes should not mutate statusHint');
		assert.equal(dom.window.document.activeElement, nameInput, 'focus remains in nameInput');

		// Transition to matched mutates once.
		typeValue('Alex Mokoena');
		assert.deepEqual(writes, ['That’s the name.']);
		assert.equal(dom.window.document.activeElement, nameInput);

		// Repeated matched keystrokes do not re-mutate.
		typeValue('  Alex Mokoena  ');
		assert.deepEqual(writes, ['That’s the name.']);

		// Transition back to unmatched mutates once.
		typeValue('Alex Mokoen');
		assert.deepEqual(writes, ['That’s the name.', 'Revoke code stays off until the name matches.']);
		assert.equal(dom.window.document.activeElement, nameInput);
	} finally {
		shell.unmount();
	}
});

test('Create Connect Link person step wraps radios in fieldset/legend and announces debounced search counts in a polite live region', async (t) => {
	const admin = await loadAdminWebApp(t);
	const overview = structuredClone(connectFixture.overviewSince0_1_230);
	overview.people.push({
		id: 'participant-3',
		displayName: 'Sam Taylor',
		groupLabel: 'Group 1',
	});
	const dom = installDom(t, `<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-admin-panel" hidden>
			<header>
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h2 id="clm-admin-title"></h2>
				<p id="clm-admin-status"></p>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" type="button"></button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, {
		navigator: {
			share: async () => {},
			canShare: () => true,
			clipboard: { writeText: async () => {} },
		},
		fetch: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					displayName: 'Sam Secretary',
					wpRole: 'clm_secretary',
					wpRoleLabel: 'Secretary',
					isAdministrator: false,
					participant: null,
					scopes: ['schedule:read'],
					contractVersion: 2,
				});
			}
			if (route === 'connect-links') return json(overview);
			return json({});
		},
	});

	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	let session = {
		deviceId,
		mode: 'admin',
		scopes: ['schedule:read'],
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};

	const shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.247',
		helpers: { showMessage: () => {} },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => {},
		connectionEnded: () => {},
	});

	try {
		await openConnectPhones(dom.window.document);
		await waitFor(() => [...dom.window.document.querySelectorAll('#clm-admin-content button')].some((b) => b.textContent === 'Connect someone'), 'Connect someone button');

		[...dom.window.document.querySelectorAll('#clm-admin-content button')]
			.find((b) => b.textContent === 'Connect someone')
			.click();
		await waitFor(() => dom.window.document.querySelector('[role="dialog"] input[name="clm-connect-link-person"]') !== null, 'Create Connect Link person step');

		const dialog = dom.window.document.querySelector('[role="dialog"]');
		const heading = dialog.querySelector('h2');
		assert.equal(heading?.textContent, 'Who is it for?');

		const fieldset = dialog.querySelector('fieldset.clm-connect-device-choice');
		assert.ok(fieldset, 'person picker should wrap radios in fieldset.clm-connect-device-choice');
		const legend = fieldset.querySelector('legend.clm-sr-only');
		assert.ok(legend, 'fieldset should contain visually hidden legend');
		assert.equal(legend.textContent, heading.textContent, 'legend text should match the h2 prompt');
		const radios = [...fieldset.querySelectorAll('input[type="radio"][name="clm-connect-link-person"]')];
		assert.equal(radios.length, 3, 'all person radios should be inside the fieldset');

		const searchStatus = dialog.querySelector('p.clm-sr-only[role="status"]');
		assertPoliteLiveRegion(searchStatus, 'Create Connect Link searchStatus');
		assert.equal(searchStatus.isConnected, true);
		assert.equal(fieldset.contains(searchStatus), false, 'searchStatus should be mounted outside listContainer/fieldset');
		assert.equal(searchStatus.textContent, '', 'searchStatus starts empty on initial open so it does not interrupt focusHeading');

		const writes = [];
		const protoDesc = Object.getOwnPropertyDescriptor(dom.window.Node.prototype, 'textContent');
		Object.defineProperty(searchStatus, 'textContent', {
			configurable: true,
			get() {
				return protoDesc.get.call(this);
			},
			set(value) {
				writes.push(value);
				protoDesc.set.call(this, value);
			},
		});

		const searchInput = dialog.querySelector('input[type="text"]');
		searchInput.focus();
		const type = (value) => {
			searchInput.value = value;
			searchInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
		};

		t.mock.timers.enable({ apis: ['setTimeout'] });

		// Typing repaints rows immediately while the live region debounces by 275 ms.
		type('J');
		assert.equal(fieldset.querySelectorAll('input[name="clm-connect-link-person"]').length, 1, 'rows repaint immediately');
		assert.equal(searchStatus.textContent, '', 'live region waits for typing pause');
		assert.equal(dom.window.document.activeElement, searchInput, 'focus remains on searchInput');

		t.mock.timers.tick(100);
		type('Jor');
		t.mock.timers.tick(274);
		assert.equal(searchStatus.textContent, '', 'second keystroke resets 275 ms debounce timer');
		t.mock.timers.tick(1);
		assert.equal(searchStatus.textContent, '1 person matches.');
		assert.deepEqual(writes, ['1 person matches.']);
		assert.equal(dom.window.document.activeElement, searchInput);

		// Another keystroke with the same match count does not re-write the live region.
		type('Jord');
		t.mock.timers.tick(275);
		assert.deepEqual(writes, ['1 person matches.'], 'identical count should not re-mutate live region');

		// Empty result announces "No one matches." and keeps the legend intact inside the fieldset.
		type('zzzz-no-match');
		assert.equal(fieldset.querySelectorAll('input[name="clm-connect-link-person"]').length, 0);
		assert.equal(fieldset.querySelector('legend.clm-sr-only')?.textContent, 'Who is it for?', 'legend stays intact when list empties');
		assert.equal(searchStatus.textContent, '1 person matches.');
		t.mock.timers.tick(275);
		assert.equal(searchStatus.textContent, 'No one matches.');
		assert.deepEqual(writes, ['1 person matches.', 'No one matches.']);
		assert.equal(dom.window.document.activeElement, searchInput);

		// Clearing search announces the full plural count.
		type('');
		assert.equal(fieldset.querySelectorAll('input[name="clm-connect-link-person"]').length, 3);
		t.mock.timers.tick(275);
		assert.equal(searchStatus.textContent, '3 people match.');
		assert.deepEqual(writes, ['1 person matches.', 'No one matches.', '3 people match.']);

		// Step change cancels any pending debounce timer so detached status nodes are not mutated.
		type('Jordan');
		const jordanRadio = fieldset.querySelector('input[name="clm-connect-link-person"][value="participant-1"]');
		jordanRadio.checked = true;
		jordanRadio.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
		const nextBtn = [...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Next');
		nextBtn.click();
		assert.equal(searchStatus.isConnected, false, 'old searchStatus detaches on step change');
		t.mock.timers.tick(1000);
		assert.deepEqual(writes, ['1 person matches.', 'No one matches.', '3 people match.'], 'pending timer cancelled on step change');

		// Returning via Back mounts a fresh empty live region and keeps fieldset/legend semantics.
		const backBtn = [...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Back');
		backBtn.click();
		const returnedStatus = dialog.querySelector('p.clm-sr-only[role="status"]');
		assertPoliteLiveRegion(returnedStatus, 'Create Connect Link searchStatus after Back');
		assert.equal(returnedStatus.textContent, '', 'fresh live region stays empty on Back so it does not interrupt focusHeading');

		// Closing the dialog cancels any pending debounce timer so detached nodes are not mutated.
		type('Alex');
		const closeBtn = [...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Close');
		closeBtn.click();
		assert.equal(returnedStatus.isConnected, false);
		t.mock.timers.tick(1000);
		assert.equal(returnedStatus.textContent, '', 'pending timer cancelled on dialog close');
	} finally {
		shell.unmount();
	}
});