// Run with: node --test wordpress-plugin/clm-overseer-suite/tests/admin-web-personal-territories.node-test.mjs
// Unified personal territory cards, verified S-12 map previews, two-step return confirmation,
// open-request suppression, and preview object URL cleanup in the Administrator Web App.

import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { coreWithoutSharedUiBuilders } from './support/older-core.mjs';

const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const personalFixture = fixture('mobile-personal-territories-v1.json');
const servantFixture = fixture('mobile-territory-servant-v1.json');

const origin = 'https://example.test';
const deviceId = 'admin-personal-territories-device';
// Coordinator without any territory:* scopes (so no Territory tab exists).
const NON_SERVANT_SCOPES = ['schedule:read', 'assignments:self'];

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

async function makeVerifiedJpeg() {
	const bytes = new Uint8Array(64);
	bytes.set([0xff, 0xd8], 0);
	bytes.set([0xff, 0xd9], 62);
	const revision = Buffer.from(await webcrypto.subtle.digest('SHA-256', bytes)).toString('hex');
	return { bytes, revision, byteSize: bytes.length };
}

function overviewAnswer() {
	return {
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
			items: [],
		},
	};
}

async function mountAdminShell(t, { answer = () => undefined, olderCore = false } = {}) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-personal-territories-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		olderCore
			? writeFile(join(directory, 'core'), await coreWithoutSharedUiBuilders(), 'utf8')
			: copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);

	const dom = new JSDOM(`<!doctype html><body><main class="clm-participant-shell">
		<p id="clm-app-message" role="status" tabindex="-1"></p>
		<section id="clm-admin-panel" hidden>
			<header>
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h1 id="clm-admin-title"></h1>
				<p id="clm-admin-status"></p>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" type="button"></button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main></body>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });

	const createdUrls = [];
	const revokedUrls = [];
	const urlBefore = { create: URL.createObjectURL, revoke: URL.revokeObjectURL };
	URL.createObjectURL = () => {
		const url = `blob:admin-own-map-${createdUrls.length + 1}`;
		createdUrls.push(url);
		return url;
	};
	URL.revokeObjectURL = (url) => {
		revokedUrls.push(url);
	};

	const requests = [];
	const messages = [];
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Node: dom.window.Node,
		crypto: webcrypto,
		navigator: { userAgent: 'node-test' },
		fetch: async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const method = options.method || 'GET';
			const body = options.body ? JSON.parse(String(options.body)) : null;
			requests.push({ route, method, body });
			const custom = await answer({ route, method, body });
			if (custom !== undefined) return custom;
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: NON_SERVANT_SCOPES,
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: { participantId: 'p-pub1', displayName: 'Sam Publisher' },
					personalTerritories: true,
				});
			}
			if (route === 'assignments') return json(overviewAnswer());
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'my-territories') return json(personalFixture.list);
			if (route === 'my-territories/terr-1') return json(personalFixture.card);
			throw new Error(`Unexpected request: ${method} ${route}`);
		},
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, value, writable: true });
	}
	t.after(() => {
		URL.createObjectURL = urlBefore.create;
		URL.revokeObjectURL = urlBefore.revoke;
		for (const [name, descriptor] of previous) {
			if (descriptor === null) delete globalThis[name];
			else Object.defineProperty(globalThis, name, descriptor);
		}
		dom.window.close();
	});

	const keyPair = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const session = {
		deviceId,
		mode: 'admin',
		scopes: NON_SERVANT_SCOPES,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const doc = dom.window.document;
	await admin.mountAdminShell({
		root: doc.querySelector('.clm-participant-shell'),
		deviceId,
		session,
		privateKey: keyPair.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.299',
		helpers: { showMessage: (text, kind = 'info', focus = false) => messages.push({ text, kind, focus: Boolean(focus) }) },
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => false,
	});
	await waitFor(() => doc.querySelector('#clm-admin-nav [data-clm-admin-view="slot:more"]') !== null, 'Overview rendered');
	const dialog = () => doc.querySelector('.clm-ops-dialog-overlay');
	const buttonIn = (root, text) => [...root.querySelectorAll('button')].find((button) => button.textContent === text) ?? null;
	const writes = () => requests.filter((request) => request.method === 'POST');
	const openOwnTerritories = async () => {
		doc.querySelector('[data-clm-admin-view="slot:more"]').click();
		await waitFor(() => doc.querySelector('[data-clm-more-target="my-territories"]') !== null, 'My territory cards under More');
		doc.querySelector('[data-clm-more-target="my-territories"]').click();
	};
	return { doc, dialog, buttonIn, openOwnTerritories, requests, writes, messages, createdUrls, revokedUrls };
}

test('non-servant admin without the territory tab opens a card, views verified S-12 map + roads, and revokes object URLs on close', async (t) => {
	const jpeg = await makeVerifiedJpeg();
	const shell = await mountAdminShell(t, {
		answer: ({ route }) => {
			if (route === 'my-territories/terr-1') {
				return json({
					...personalFixture.card,
					hasPreview: true,
					mapCard: { ...servantFixture.card.mapCard, byteSize: jpeg.byteSize, revision: jpeg.revision },
					highlightedRoads: ['Oakridge Ave', 'Maple Ln', 'Cedar Ct'],
				});
			}
			if (route === 'my-territories/terr-1/preview') {
				return new Response(jpeg.bytes.slice(), { headers: { 'Content-Type': 'image/jpeg' } });
			}
			return undefined;
		},
	});

	// Confirm the administrator has no Territory tab.
	assert.equal(shell.doc.querySelector('#clm-admin-nav button[data-tab="territory"]'), null);

	await shell.openOwnTerritories();
	await waitFor(() => shell.dialog()?.querySelector('[data-clm-own-territory="terr-1"]') !== null, 'own territory card list');
	assert.equal(shell.dialog().textContent.includes('Ask the territory servant for the map of a card.'), false);
	assert.ok(shell.buttonIn(shell.dialog(), 'Open card'));

	// Open card loads GET my-territories/terr-1 and verified GET my-territories/terr-1/preview.
	shell.buttonIn(shell.dialog(), 'Open card').click();
	await waitFor(() => shell.dialog()?.querySelector('img.clm-territory-map') !== null, 'verified S-12 map image');
	const img = shell.dialog().querySelector('img.clm-territory-map');
	assert.equal(img.src, 'blob:admin-own-map-1');
	assert.equal(img.alt, 'Map of territory 10');
	const roads = [...shell.dialog().querySelectorAll('.clm-territory-roads li')].map((li) => li.textContent);
	assert.deepEqual(roads, ['Oakridge Ave', 'Maple Ln', 'Cedar Ct']);
	assert.deepEqual(shell.createdUrls, ['blob:admin-own-map-1']);
	assert.deepEqual(shell.revokedUrls, []);

	// Closing the card via Back to my territories revokes the preview object URL.
	shell.buttonIn(shell.dialog(), 'Back to my territories').click();
	await waitFor(() => shell.buttonIn(shell.dialog(), 'Open card') !== null, 'list view restored');
	assert.deepEqual(shell.revokedUrls, ['blob:admin-own-map-1']);

	// Re-open the card, then close the entire dialog: the second object URL is revoked too.
	shell.buttonIn(shell.dialog(), 'Open card').click();
	await waitFor(() => shell.dialog()?.querySelector('img.clm-territory-map') !== null, 'second S-12 map image');
	assert.deepEqual(shell.createdUrls, ['blob:admin-own-map-1', 'blob:admin-own-map-2']);
	shell.buttonIn(shell.dialog(), 'Close').click();
	await waitFor(() => shell.dialog() === null, 'dialog closed');
	assert.deepEqual(shell.revokedUrls, ['blob:admin-own-map-1', 'blob:admin-own-map-2']);
});

test('admin two-step return flow never submits on first click, supports Cancel, and submits on Confirm return', async (t) => {
	let returned = false;
	const shell = await mountAdminShell(t, {
		answer: ({ route, method }) => {
			if (route === 'my-territories') return json(returned ? { ...personalFixture.list, cards: [] } : personalFixture.list);
			if (route === 'my-territories/terr-1/return' && method === 'POST') {
				returned = true;
				return json(personalFixture.returned);
			}
			return undefined;
		},
	});

	await shell.openOwnTerritories();
	await waitFor(() => shell.buttonIn(shell.dialog(), 'Open card') !== null, 'own card list');
	shell.buttonIn(shell.dialog(), 'Open card').click();
	await waitFor(() => shell.buttonIn(shell.dialog(), 'Return card') !== null, 'card detail');

	// Step 1: clicking Return card never sends POST.
	shell.buttonIn(shell.dialog(), 'Return card').click();
	assert.deepEqual(shell.writes(), []);
	const date = shell.dialog().querySelector('input[type="date"]');
	assert.deepEqual([date.value, date.min, date.max], ['2030-04-10', '2030-01-05', '2030-04-10']);

	// Cancel returns to Step 1 with zero POSTs.
	shell.buttonIn(shell.dialog(), 'Cancel').click();
	assert.ok(shell.buttonIn(shell.dialog(), 'Return card'));
	assert.equal(shell.buttonIn(shell.dialog(), 'Confirm return'), null);
	assert.deepEqual(shell.writes(), []);

	// Step 2: Confirm return sends POST my-territories/terr-1/return.
	shell.buttonIn(shell.dialog(), 'Return card').click();
	shell.buttonIn(shell.dialog(), 'Confirm return').click();
	await waitFor(() => shell.writes().length === 1, 'return POST sent');
	assert.deepEqual(shell.writes()[0], {
		route: 'my-territories/terr-1/return',
		method: 'POST',
		body: personalFixture.returnRequestBody,
	});
});

test('admin: a card returned while the list cannot be read again does not stay with its Return button', async (t) => {
	let returned = false;
	let failing = true;
	const shell = await mountAdminShell(t, {
		answer: ({ route, method }) => {
			if (route === 'my-territories/terr-1/return' && method === 'POST') {
				returned = true;
				return json(personalFixture.returned);
			}
			if (route !== 'my-territories' || !returned) return undefined;
			return failing ? json({ code: 'internal_error', message: 'Please try again.' }, 500) : json({ ...personalFixture.list, cards: [] });
		},
	});
	await shell.openOwnTerritories();
	await waitFor(() => shell.buttonIn(shell.dialog(), 'Open card') !== null, 'own card list');
	shell.buttonIn(shell.dialog(), 'Open card').click();
	shell.buttonIn(shell.dialog(), 'Return card').click();
	shell.buttonIn(shell.dialog(), 'Confirm return').click();
	await waitFor(() => shell.buttonIn(shell.dialog(), 'Try again') !== null, 'the list error');
	assert.equal(shell.buttonIn(shell.dialog(), 'Return card'), null);
	assert.equal(shell.buttonIn(shell.dialog(), 'Confirm return'), null);
	await waitFor(() => shell.messages.at(-1)?.text === 'Territory 10 returned. Thank you.', 'what WordPress answered');

	failing = false;
	shell.buttonIn(shell.dialog(), 'Try again').click();
	await waitFor(() => shell.dialog().textContent.includes('You do not have any personal territory cards checked out right now.'), 'the list read again');
});

test('admin: opening a card and going back move the focus to the heading shown', async (t) => {
	const shell = await mountAdminShell(t);
	await shell.openOwnTerritories();
	await waitFor(() => shell.buttonIn(shell.dialog(), 'Open card') !== null, 'own card list');
	shell.buttonIn(shell.dialog(), 'Open card').focus();
	shell.buttonIn(shell.dialog(), 'Open card').click();
	assert.equal(shell.doc.activeElement, shell.dialog().querySelector('#clm-admin-territory-card-title'));
	shell.buttonIn(shell.dialog(), 'Back to my territories').focus();
	shell.buttonIn(shell.dialog(), 'Back to my territories').click();
	assert.equal(shell.doc.activeElement, shell.dialog().querySelector('h2'));
});

test('admin suppresses Request a personal territory when an open request exists and shows it when none exists', async (t) => {
	let requestsList = personalFixture.list.requests;
	const shell = await mountAdminShell(t, {
		answer: ({ route, method }) => {
			if (route === 'my-territories') return json({ ...personalFixture.list, requests: requestsList });
			if (route === 'my-territories/requests' && method === 'POST') {
				requestsList = personalFixture.list.requests;
				return json(personalFixture.requested, 201);
			}
			return undefined;
		},
	});

	await shell.openOwnTerritories();
	await waitFor(() => shell.dialog()?.textContent.includes('Your request for a personal territory is waiting for an answer.'), 'pending status card');
	assert.match(shell.dialog().textContent, /Pending — Near home/);
	assert.equal(shell.buttonIn(shell.dialog(), 'Request a personal territory'), null);
	shell.buttonIn(shell.dialog(), 'Close').click();

	// With no open request, Request a personal territory is offered and submits cleanly.
	requestsList = [];
	await shell.openOwnTerritories();
	await waitFor(() => shell.buttonIn(shell.dialog(), 'Request a personal territory') !== null, 'request button');
	shell.buttonIn(shell.dialog(), 'Request a personal territory').click();
	const note = shell.dialog().querySelector('input[type="text"]');
	note.value = 'Near home';
	shell.buttonIn(shell.dialog(), 'Send request').click();
	await waitFor(() => shell.writes().length === 1, 'request POST sent');
	assert.deepEqual(shell.writes()[0], {
		route: 'my-territories/requests',
		method: 'POST',
		body: { note: 'Near home' },
	});
	await waitFor(() => shell.dialog().textContent.includes('Your request for a personal territory is waiting for an answer.'), 'pending status card after submit');
	assert.equal(shell.buttonIn(shell.dialog(), 'Request a personal territory'), null);
});

test('admin My territory cards still works against an older core lacking the shared UI builders', async (t) => {
	const jpeg = await makeVerifiedJpeg();
	const shell = await mountAdminShell(t, {
		olderCore: true,
		answer: ({ route }) => {
			if (route === 'my-territories/terr-1') {
				return json({
					...personalFixture.card,
					hasPreview: true,
					mapCard: { ...servantFixture.card.mapCard, byteSize: jpeg.byteSize, revision: jpeg.revision },
					highlightedRoads: ['Oakridge Ave'],
				});
			}
			if (route === 'my-territories/terr-1/preview') {
				return new Response(jpeg.bytes.slice(), { headers: { 'Content-Type': 'image/jpeg' } });
			}
			return undefined;
		},
	});

	await shell.openOwnTerritories();
	await waitFor(() => shell.buttonIn(shell.dialog(), 'Open card') !== null, 'own card list with older core');
	assert.equal(shell.buttonIn(shell.dialog(), 'Request a personal territory'), null);
	shell.buttonIn(shell.dialog(), 'Open card').click();
	await waitFor(() => shell.dialog()?.querySelector('img.clm-territory-map') !== null, 'verified S-12 map with older core');
	shell.buttonIn(shell.dialog(), 'Return card').click();
	assert.deepEqual(shell.writes(), []);
	assert.ok(shell.buttonIn(shell.dialog(), 'Confirm return'));
	assert.ok(shell.buttonIn(shell.dialog(), 'Cancel'));
	shell.buttonIn(shell.dialog(), 'Close').click();
	await waitFor(() => shell.dialog() === null, 'dialog closed');
	assert.deepEqual(shell.revokedUrls, ['blob:admin-own-map-1']);
});
