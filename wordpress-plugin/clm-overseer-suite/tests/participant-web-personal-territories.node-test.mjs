// Run with: node --test wordpress-plugin/clm-overseer-suite/tests/participant-web-personal-territories.node-test.mjs
// A publisher's own territory cards (GET/POST my-territories), on the page as WordPress serves it.

import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { performance } from 'node:perf_hooks';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const origin = 'https://example.test';
const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const servantFixture = fixture('mobile-territory-servant-v1.json');
const personalFixture = fixture('mobile-personal-territories-v1.json');
const noCards = { ...personalFixture.list, cards: [], requests: [] };

/** The page as WordPress serves it (templates/participant-web-app.php), without the script. */
function shellMarkup() {
	const template = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
	const values = {
		rest_root: `${origin}/wp-json/clm-mobile/v1/`,
		app_url: `${origin}/clm/app/`,
		service_worker_url: `${origin}/clm/app/service-worker`,
		version: '0.1.229',
	};
	return template.slice(template.indexOf('<body>') + 6, template.indexOf('</body>'))
		.replace(/<\?php\s+esc_(?:html|attr)_e\(\s*'((?:[^'\\]|\\.)*)',\s*'clm-overseer-suite'\s*\);\s*\?>/g, (_, text) => text.replace(/\\'/g, "'"))
		.replace(/<\?php\s+echo\s+esc_(?:url|attr)\(\s*\$(\w+)\s*\);\s*\?>/g, (_, name) => values[name] ?? '')
		.replace(/<\?php[\s\S]*?\?>/g, '')
		.replace(/<script[\s\S]*?<\/script>/g, '');
}

/** The browser's IndexedDB as the shell uses it, in memory. */
function createIndexedDb(initialRecord) {
	const databases = new Map();
	const store = (dbName, storeName) => {
		if (!databases.has(dbName)) databases.set(dbName, new Map());
		const stores = databases.get(dbName);
		if (!stores.has(storeName)) stores.set(storeName, new Map());
		return stores.get(storeName);
	};
	store('clm-participant-web-v1', 'state').set('connection', initialRecord);
	const database = (dbName) => ({
		close() {},
		createObjectStore(name) {
			store(dbName, name);
		},
		objectStoreNames: { contains: (name) => databases.get(dbName)?.has(name) ?? false },
		transaction(storeName) {
			const records = store(dbName, storeName);
			let finished = false;
			const transaction = {
				oncomplete: null,
				onerror: null,
				onabort: null,
				objectStore() {
					const finish = () => {
						if (finished) return;
						finished = true;
						queueMicrotask(() => queueMicrotask(() => transaction.oncomplete?.()));
					};
					const read = (value) => {
						const request = { result: undefined, onsuccess: null, onerror: null };
						queueMicrotask(() => {
							request.result = value();
							request.onsuccess?.();
							finish();
						});
						return request;
					};
					return {
						clear() {
							records.clear();
							finish();
						},
						delete(key) {
							records.delete(key);
							finish();
						},
						get: (key) => read(() => records.get(key)),
						getAllKeys: () => read(() => [...records.keys()]),
						put(value, key) {
							records.set(key, value);
							finish();
						},
					};
				},
			};
			return transaction;
		},
	});
	return {
		open(dbName) {
			const existed = databases.has(dbName);
			const request = { result: null, onblocked: null, onerror: null, onsuccess: null, onupgradeneeded: null };
			queueMicrotask(() => {
				request.result = database(dbName);
				if (!existed) request.onupgradeneeded?.();
				request.onsuccess?.();
			});
			return request;
		},
		/** The records of one store, as saved. */
		records: (dbName, storeName) => store(dbName, storeName),
		setConnection(record) {
			store('clm-participant-web-v1', 'state').set('connection', record);
		},
	};
}

/** A saved participant connection, its login encrypted as the shell keeps it. */
async function connectedRecord(deviceId = 'new-device') {
	const signingKeys = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const storageKey = await webcrypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
	const session = {
		deviceId,
		mode: 'participant',
		scopes: ['session:self', 'assignments:self'],
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const iv = webcrypto.getRandomValues(new Uint8Array(12));
	const ciphertext = await webcrypto.subtle.encrypt(
		{
			name: 'AES-GCM',
			iv,
			additionalData: new TextEncoder().encode(`clm-participant-web-session-v1\u0000${origin}\u0000${deviceId}`),
			tagLength: 128,
		},
		storageKey,
		new TextEncoder().encode(JSON.stringify(session))
	);
	return {
		schema: 1,
		state: 'connected',
		origin,
		deviceId,
		privateKey: signingKeys.privateKey,
		storageKey,
		publicKeySpki: Buffer.from(await webcrypto.subtle.exportKey('spki', signingKeys.publicKey)).toString('base64'),
		sessionEnvelope: {
			iv: Buffer.from(iv).toString('base64url'),
			ciphertext: Buffer.from(ciphertext).toString('base64url'),
		},
		sessionVersion: 1,
		refreshStartedAt: null,
		refreshOwner: null,
		refreshLeaseUntil: 0,
		connectionOwner: 'new-owner',
		enrollmentStartedAt: null,
		enrollmentOwner: null,
		enrollmentLeaseUntil: 0,
	};
}

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

async function waitFor(predicate, description) {
	const deadline = performance.now() + 20_000;
	while (!predicate()) {
		if (performance.now() >= deadline) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function assignmentsAnswer() {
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
			revision: 'b'.repeat(64),
			items: [],
		},
	};
}

/**
 * The shell on the page, connected, for a publisher whose congregation gives cards to publishers.
 * answer(request) answers a signed request ({route, method, body}); undefined falls back to the
 * usual reads, where GET my-territories is the fixture's list. With settled false it answers as
 * soon as the Overview shows, before the territory lists have.
 */
async function openShell(t, { answer = () => undefined, prefix, settled = true }) {
	const dom = new JSDOM(`<!doctype html><html><body>${shellMarkup()}</body></html>`, { url: `${origin}/clm/app/` });
	const doc = dom.window.document;
	const indexedDb = createIndexedDb(await connectedRecord());
	const requests = [];
	const { counted, ended } = countRequests(t);
	const browserNavigator = { standalone: true };
	const blobUrls = { createObjectURL: () => 'blob:map', revokeObjectURL() {} };
	const globals = {
		crypto: webcrypto,
		document: doc,
		fetch: counted(async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const request = {
				route,
				method: options.method || 'GET',
				body: options.body ? JSON.parse(String(options.body)) : null,
			};
			requests.push(request);
			const answered = await answer(request);
			if (answered !== undefined) return answered;
			if (route === 'me') {
				return json({
					deviceId: 'new-device',
					mode: 'participant',
					scopes: ['session:self', 'assignments:self'],
					participant: { participantId: 'participant-1', displayName: 'Thandi Test' },
					personalTerritories: true,
				});
			}
			if (route === 'assignments') return json(assignmentsAnswer());
			if (route === 'messages') return json({ messages: [] });
			if (route === 'hall-duties') return json({}, 404);
			if (route === 'territory-servant') return json(servantFixture.notServant);
			if (route === 'my-territories') return json(personalFixture.list);
			if (route === 'my-territories/terr-1') return json(personalFixture.card);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			throw new Error(`Unexpected request: ${request.method} ${route}`);
		}),
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLElement: dom.window.HTMLElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		indexedDB: indexedDb,
		navigator: browserNavigator,
		window: {
			addEventListener() {},
			clearTimeout,
			confirm: () => true,
			crypto: webcrypto,
			indexedDB: indexedDb,
			localStorage: dom.window.localStorage,
			location: new URL(`${origin}/clm/app/`),
			matchMedia: () => ({ matches: true }),
			navigator: browserNavigator,
			scrollTo() {},
			sessionStorage: dom.window.sessionStorage,
			setTimeout,
		},
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, value, writable: true });
	}
	const urlBefore = { create: URL.createObjectURL, revoke: URL.revokeObjectURL };
	URL.createObjectURL = blobUrls.createObjectURL;
	URL.revokeObjectURL = blobUrls.revokeObjectURL;
	const directory = await mkdtemp(join(tmpdir(), prefix));
	t.after(async () => {
		await ended();
		URL.createObjectURL = urlBefore.create;
		URL.revokeObjectURL = urlBefore.revoke;
		for (const [name, descriptor] of previous) {
			if (descriptor === null) delete globalThis[name];
			else Object.defineProperty(globalThis, name, descriptor);
		}
		await rm(directory, { force: true, recursive: true });
		dom.window.close();
	});
	await Promise.all([
		copyFile(new URL('../assets/participant-web-app.mjs', import.meta.url), join(directory, 'participant-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	await import(pathToFileURL(join(directory, 'participant-web-app.mjs')).href);
	const subtitle = doc.querySelector('#clm-participant-subtitle');
	await waitFor(() => subtitle.textContent.includes('Updated'), 'the Overview to load');
	const content = doc.querySelector('#clm-territories-content');
	const nav = doc.querySelector('#clm-territories-nav');
	const moreNav = doc.querySelector('#clm-more-nav');
	const said = () => `${doc.querySelector('#clm-app-message').textContent} ${doc.querySelector('#clm-app-toast-text').textContent}`;
	const writes = () => requests.filter((request) => request.method === 'POST');
	const reads = (route) => requests.filter((request) => request.method === 'GET' && request.route === route).length;
	if (settled) {
		await waitFor(
			() => reads('territory-servant') >= 1 && reads('my-territories') >= 1 && (nav.hidden || content.children.length > 0),
			'the initial territories load to settle'
		);
		await ended();
	}
	return { dom, doc, indexedDb, content, nav, moreNav, said, requests, writes, reads, subtitle, ended };
}

function buttonNamed(root, text) {
	return [...root.querySelectorAll('button')].find((button) => button.textContent === text) ?? null;
}

/** Territories, the fixture's card opened, and its Return form showing. */
async function openReturnForm(shell) {
	shell.nav.click();
	await waitFor(() => buttonNamed(shell.content, 'Open card') !== null, 'the card list');
	buttonNamed(shell.content, 'Open card').click();
	await waitFor(() => buttonNamed(shell.content, 'Return card') !== null, 'the open card');
	buttonNamed(shell.content, 'Return card').click();
	assert.deepEqual(shell.writes(), [], 'clicking Return card never submits on the first click');
	const date = shell.content.querySelector('input[type="date"]');
	assert.ok(date, 'the Return form asks for a date');
	const confirm = buttonNamed(shell.content, 'Confirm return');
	const cancel = buttonNamed(shell.content, 'Cancel');
	assert.ok(confirm, 'the Return form has a Confirm return button');
	assert.ok(cancel, 'the Return form has a Cancel button');
	return { date, confirm, cancel };
}

test('Return card with no date, or a date after today, says so and the button works again', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-personal-territory-date-' });
	const { date, confirm } = await openReturnForm(shell);
	assert.equal(date.value, '2030-04-10');
	date.value = '';
	confirm.click();
	await waitFor(() => shell.said().includes('Choose a date.'), 'the missing date to be said');
	assert.equal(confirm.disabled, false);
	date.value = '2030-04-11';
	confirm.click();
	await waitFor(() => shell.said().includes('The date cannot be after today.'), 'the late date to be said');
	assert.equal(confirm.disabled, false);
	assert.deepEqual(shell.writes(), []);

	date.value = '2030-04-10';
	confirm.click();
	await waitFor(() => shell.writes().length === 1, 'the return to be sent');
	assert.deepEqual(shell.writes()[0], { route: 'my-territories/terr-1/return', method: 'POST', body: personalFixture.returnRequestBody });
});

test('a card with no saved map tells the publisher to ask the territory servant, not to use WordPress', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-personal-territory-no-map-' });
	await openReturnForm(shell);
	await waitFor(() => shell.content.textContent.includes('This card has no map yet. Ask the territory servant.'), 'the no-map sentence');
	assert.equal(shell.content.textContent.includes('WordPress'), false);
});

test('a return WordPress refuses because the card is already returned loads the list again and closes the card', async (t) => {
	let returned = false;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-stale-',
		answer: ({ route, method }) => {
			if (method === 'POST' && route === 'my-territories/terr-1/return') {
				returned = true;
				return json({ code: 'clm_not_found', message: 'Territory card not found.' }, 404);
			}
			if (route === 'my-territories' && returned) return json(noCards);
			return undefined;
		},
	});
	const { confirm } = await openReturnForm(shell);
	const listReads = shell.reads('my-territories');
	confirm.click();
	await waitFor(() => shell.said().includes('This card is no longer checked out to you. The list was refreshed.'), 'the refusal to be explained');
	assert.equal(shell.reads('my-territories'), listReads + 1);
	assert.equal(shell.content.querySelector('input[type="date"]'), null);
	assert.equal(buttonNamed(shell.content, 'Return card'), null);
	assert.ok(shell.content.textContent.includes('You do not have any personal territory cards checked out right now.'));
	assert.equal(shell.said().includes('Territory card not found.'), false);
});

test('a request sent twice shows the one already waiting', async (t) => {
	let asked = false;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-request-',
		answer: ({ route, method }) => {
			if (method === 'POST' && route === 'my-territories/requests') {
				asked = true;
				return json({ code: 'clm_request_exists', message: 'You already have an open territory request waiting for approval.' }, 409);
			}
			if (route === 'my-territories') return json(asked ? personalFixture.list : { ...personalFixture.list, requests: [] });
			return undefined;
		},
	});
	shell.nav.click();
	await waitFor(() => buttonNamed(shell.content, 'Request a personal territory') !== null, 'the request button');
	assert.equal(shell.content.textContent.includes('Pending'), false);
	buttonNamed(shell.content, 'Request a personal territory').click();
	buttonNamed(shell.content, 'Send request').click();
	await waitFor(() => shell.said().includes('A request from you is already waiting for an answer. The list was refreshed.'), 'the waiting request to be said');
	assert.ok(shell.content.textContent.includes('Pending'));
});

test('opening My territories with an open request hides Request a personal territory and shows the pending-request status card', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-personal-territory-open-request-' });
	shell.nav.click();
	await waitFor(() => buttonNamed(shell.content, 'Open card') !== null, 'the card list');
	assert.equal(buttonNamed(shell.content, 'Request a personal territory'), null, 'request button is hidden when an open request exists');
	assert.match(shell.content.textContent, /Your request for a personal territory is waiting for an answer\./);
	assert.match(shell.content.textContent, /Pending — Near home/);
	assert.deepEqual(shell.writes(), []);
});

test('Cancel in the two-step return form returns to step 1 without submitting', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-personal-territory-cancel-return-' });
	const { cancel } = await openReturnForm(shell);
	cancel.click();
	assert.ok(buttonNamed(shell.content, 'Return card'), 'Return card button is restored');
	assert.equal(buttonNamed(shell.content, 'Confirm return'), null, 'Confirm return is hidden');
	assert.deepEqual(shell.writes(), []);
});

test('opening a personal card with a saved S-12 map verifies JPEG bytes and renders the map and highlighted roads', async (t) => {
	const jpeg = new Uint8Array(64);
	jpeg.set([0xff, 0xd8], 0);
	jpeg.set([0xff, 0xd9], 62);
	const revision = Buffer.from(await webcrypto.subtle.digest('SHA-256', jpeg)).toString('hex');
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-verified-map-',
		answer: ({ route }) => {
			if (route === 'my-territories/terr-1') {
				return json({
					...personalFixture.card,
					hasPreview: true,
					mapCard: { ...servantFixture.card.mapCard, byteSize: jpeg.length, revision },
					highlightedRoads: ['Oakridge Ave', 'Maple Ln', 'Cedar Ct'],
				});
			}
			if (route === 'my-territories/terr-1/preview') {
				return new Response(jpeg.slice(), { headers: { 'Content-Type': 'image/jpeg' } });
			}
			return undefined;
		},
	});
	shell.nav.click();
	await waitFor(() => buttonNamed(shell.content, 'Open card') !== null, 'the card list');
	buttonNamed(shell.content, 'Open card').click();
	await waitFor(() => shell.content.querySelector('img.clm-territory-map') !== null, 'the verified S-12 map image');
	const img = shell.content.querySelector('img.clm-territory-map');
	assert.equal(img.src, 'blob:map');
	assert.equal(img.alt, 'Map of territory 10');
	const roads = [...shell.content.querySelectorAll('.clm-territory-roads li')].map((li) => li.textContent);
	assert.deepEqual(roads, ['Oakridge Ave', 'Maple Ln', 'Cedar Ct']);
});

test('with no connection, a return, a request and an unsaved card say so in the app\'s own words', async (t) => {
	let offline = false;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-offline-',
		answer: ({ route }) => {
			if (offline && route.startsWith('my-territories')) throw new TypeError('Load failed');
			if (route === 'my-territories') return json({ ...personalFixture.list, requests: [] });
			return undefined;
		},
	});
	const { confirm } = await openReturnForm(shell);
	offline = true;
	confirm.click();
	await waitFor(() => shell.said().includes('You are offline. The card may not have been returned; try again when you are connected.'), 'the offline return');
	assert.equal(confirm.disabled, false);
	assert.ok(buttonNamed(shell.content, 'Confirm return'), 'the card stays open');

	buttonNamed(shell.content, 'Back to my territories').click();
	buttonNamed(shell.content, 'Request a personal territory').click();
	buttonNamed(shell.content, 'Send request').click();
	await waitFor(() => shell.said().includes('You are offline. Your request may not have been sent; try again when you are connected.'), 'the offline request');

	buttonNamed(shell.content, 'Open card').click();
	await waitFor(() => shell.content.textContent.includes('You are offline, and this card is not saved on this device.'), 'the offline card');
	assert.equal(`${shell.said()} ${shell.content.textContent}`.includes('Load failed'), false);
});

test('a participant WordPress refuses the page gets no Maps tab until a refresh is answered', async (t) => {
	let refused = true;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-refused-',
		answer: ({ route }) => {
			if (route === 'my-territories' && refused) {
				return json({ code: 'clm_publisher_inactive', message: 'Your publisher record is no longer active.' }, 403);
			}
			return undefined;
		},
	});
	const visibleTabs = () => [...shell.doc.querySelectorAll('.clm-bottom-nav button[data-clm-view]')]
		.filter((btn) => !btn.hidden)
		.map((btn) => btn.dataset.clmView);
	assert.deepEqual(visibleTabs(), ['overview', 'schedule', 'report', 'more']);
	assert.equal(shell.reads('my-territories'), 1);

	// A refresh that is answered puts Maps in the bar, beside More: never in it, and never six.
	refused = false;
	shell.doc.querySelector('#clm-refresh').click();
	await waitFor(() => shell.nav.hidden === false, 'the Maps tab');
	assert.deepEqual(visibleTabs(), ['overview', 'schedule', 'report', 'territories', 'more']);
	assert.equal(shell.nav.querySelector('.clm-bottom-nav-label').textContent, 'Maps');
	shell.moreNav.click();
	assert.equal(shell.doc.querySelector('#clm-more-content [data-clm-more-target="territories"]'), null);
	shell.nav.click();
	assert.equal(shell.content.hidden, false);
	assert.equal(shell.doc.querySelector('#clm-participant-title').textContent, 'Maps');
	assert.equal(shell.doc.querySelector('#clm-participant-back').hidden, true, 'not one of More\'s pages');
});

test('someone who stops being the territory servant keeps the saved maps of the cards they hold themselves', async (t) => {
	const jpeg = new Uint8Array(64);
	jpeg.set([0xff, 0xd8], 0);
	jpeg.set([0xff, 0xd9], 62);
	const revision = Buffer.from(await webcrypto.subtle.digest('SHA-256', jpeg)).toString('hex');
	const mapCard = { ...servantFixture.card.mapCard, byteSize: jpeg.length, revision };
	// The territory servant's list has every card, the one this person holds (terr-1) among them.
	const servantState = {
		...servantFixture.servant,
		portfolio: {
			...servantFixture.servant.portfolio,
			cards: servantFixture.servant.portfolio.cards.map((card) => ({ ...card, hasPreview: card.territoryId === 'terr-1' || card.territoryId === 'terr-2' })),
		},
	};
	let servant = true;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-maps-',
		answer: ({ route }) => {
			if (route === 'territory-servant') return json(servantState);
			const card = /^territory-servant\/cards\/(terr-[12])$/.exec(route);
			// His tick was removed in WordPress: the next thing he asks for as the servant is refused.
			if (card && !servant) return json({ code: 'clm_territory_servant_required', message: 'Only a territory servant can do this.' }, servantFixture.errors.notServant.status);
			if (card) return json({ ...servantFixture.card, territoryId: card[1], mapCard });
			if (/^territory-servant\/cards\/terr-[12]\/preview$/.test(route)) {
				return new Response(jpeg.slice(), { headers: { 'Content-Type': 'image/jpeg' } });
			}
			return undefined;
		},
	});
	const maps = shell.indexedDb.records('clm-participant-offline-v1', 'maps');
	shell.nav.click();
	await waitFor(() => buttonNamed(shell.content, 'Save maps for offline use') !== null, 'the lists');
	buttonNamed(shell.content, 'Save maps for offline use').click();
	await waitFor(() => maps.has('map:terr-1') && maps.has('map:terr-2'), 'both maps to be saved');

	servant = false;
	const servantCard = [...shell.content.querySelectorAll('article')].find((article) => article.textContent.includes('Westbrook'));
	buttonNamed(servantCard, 'Open card').click();
	await waitFor(() => shell.said().includes('This device can no longer manage territories.'), 'the servant tools to go');
	await waitFor(() => !maps.has('map:terr-2'), 'the map only the territory servant may see to go');
	await new Promise((resolve) => setTimeout(resolve, 50));
	assert.equal(maps.has('map:terr-1'), true, 'the map of the card still held is kept');
	assert.ok(buttonNamed(shell.content, 'Open card'), 'the own card is still listed');
});

/** An answer that waits until release() is called. */
function heldAnswer() {
	let release;
	const released = new Promise((resolve) => {
		release = resolve;
	});
	return { released, release };
}

/** Long enough for an answer that has arrived to be taken in, when it must change nothing. */
async function settle() {
	await new Promise((resolve) => setTimeout(resolve, 60));
}

/** The territory servant's state with some of its cards changed ({ 'terr-3': { locality: 'Knoll Heights' } }). */
function servantWithCards(changes, extra = {}) {
	return {
		...servantFixture.servant,
		portfolio: {
			...servantFixture.servant.portfolio,
			cards: servantFixture.servant.portfolio.cards.map((card) => ({ ...card, ...changes[card.territoryId] })),
		},
		...extra,
	};
}

const secondCard = { ...personalFixture.list.cards[0], assignmentId: 'asg-11', territoryId: 'terr-11', number: 11, locality: 'Second Ridge' };
const twoCards = { ...personalFixture.list, cards: [...personalFixture.list.cards, secondCard] };

function articleNamed(root, title) {
	return [...root.querySelectorAll('article')].find((article) => article.querySelector('h3')?.textContent === title) ?? null;
}

/** Refresh, and wait until its territory answers have been taken in. */
async function refreshTerritories(shell) {
	const before = [shell.reads('territory-servant'), shell.reads('my-territories')];
	shell.doc.querySelector('#clm-refresh').click();
	await waitFor(
		() => shell.reads('territory-servant') > before[0] && shell.reads('my-territories') > before[1],
		'the refresh to read the territory lists'
	);
	await shell.ended();
}

const newerList = 'There is a newer list. Cancel or send the open form to see it.';
const cardsLoading = 'Loading your territory cards…';
const cardsNotLoaded = 'Your territory cards could not be loaded. Tap Refresh assignments to try again.';

/** The note at the bottom of the screen; "" while none shows. */
function noteShown(shell) {
	const toast = shell.doc.querySelector('#clm-app-toast');
	return toast.hidden ? '' : shell.doc.querySelector('#clm-app-toast-text').textContent;
}

test('a refresh that changes nothing in Territories draws nothing there again', async (t) => {
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-unchanged-',
		answer: ({ route }) => (route === 'territory-servant' ? json(servantFixture.servant) : undefined),
	});
	shell.nav.click();
	const drawn = [...shell.content.children];
	assert.ok(drawn.length > 1, 'the own cards and the servant tools show');
	await refreshTerritories(shell);
	assert.deepEqual([...shell.content.children].map((node, index) => node === drawn[index]), drawn.map(() => true));
});

test('a refresh leaves an open Give out form as it is, and its new list shows once the form is closed', async (t) => {
	let refreshed = false;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-form-kept-',
		answer: ({ route }) => {
			if (route === 'territory-servant') return json(refreshed ? servantWithCards({ 'terr-3': { locality: 'Knoll Heights' } }) : servantFixture.servant);
			if (route === 'territory-servant/cards/terr-3') {
				return json({ ...servantFixture.card, territoryId: 'terr-3', number: 3, locality: 'Knoll', hasPreview: false, mapCard: null, highlightedRoads: [] });
			}
			return undefined;
		},
	});
	shell.nav.click();
	buttonNamed([...shell.content.querySelectorAll('article')].filter((article) => article.textContent.includes('Knoll')).at(-1), 'Open card').click();
	buttonNamed(shell.content, 'Give out').click();
	const form = shell.content.querySelector('.clm-territory-form');
	const name = form.querySelector('input[type="text"]');
	form.querySelector('select').value = 'circuit_overseer';
	name.value = 'Brother Visiting';

	refreshed = true;
	await refreshTerritories(shell);
	assert.equal(shell.content.querySelector('.clm-territory-form'), form, 'the form is still the one being filled in');
	assert.equal(shell.content.contains(name), true);
	assert.equal(name.value, 'Brother Visiting');
	assert.equal(shell.content.textContent.includes('Knoll Heights'), false);

	buttonNamed(form, 'Cancel').click();
	assert.equal(shell.content.querySelector('.clm-territory-form'), null);
	assert.ok(shell.content.textContent.includes('Territory 3 · Knoll Heights'), 'the new list shows');
	assert.ok(buttonNamed(shell.content, 'Give out'), 'the card is still open');
});

test('showing one type of card hides the others and leaves an open form as it is', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-territory-type-filter-', answer: ({ route }) => (route === 'territory-servant' ? json(servantFixture.servant) : undefined) });
	shell.nav.click();
	const chips = () => [...shell.content.querySelectorAll('.clm-territory-types button')];
	const status = () => shell.content.querySelector('.clm-territory-types [role="status"]');
	const cards = () => [...shell.content.querySelectorAll('article')].filter((article) => buttonNamed(article, 'Open card') && !article.hidden && !article.closest('[aria-labelledby="clm-personal-territories-title"]'));
	await waitFor(() => chips().length > 0, 'the servant list');
	assert.deepEqual(chips().map((chip) => chip.textContent), ['All 4', 'House-to-house 3', 'Business 1']);
	assert.equal(status().className, 'clm-sr-only');
	assert.equal(status().getAttribute('aria-live'), 'polite');
	assert.equal(status().getAttribute('aria-atomic'), 'true');
	assert.equal(status().textContent, '');
	assert.equal([...shell.content.querySelectorAll('.clm-territory-badge-row')].some((row) => row.textContent === 'Business'), true);

	const request = [...shell.content.querySelectorAll('article')].find((article) => article.textContent.startsWith('Any free card'));
	buttonNamed(request, 'Approve').click();
	const form = shell.content.querySelector('.clm-territory-form');
	assert.deepEqual([...form.querySelector('select').options].map((option) => option.textContent), ['Territory 3 · Knoll · Business']);

	chips()[2].click();
	assert.deepEqual(cards().map((card) => card.querySelector('h3').textContent).filter((title) => title !== 'Territory 10 · Oak Ridge'), ['Territory 3 · Knoll']);
	assert.equal(chips()[2].getAttribute('aria-pressed'), 'true');
	assert.equal(status().textContent, '1 Business territory shown.');
	assert.equal(shell.content.querySelector('.clm-territory-form'), form, 'the form is still the one being filled in');

	// Clicking the already active chip stays silent.
	status().textContent = '';
	chips()[2].click();
	assert.equal(status().textContent, '');

	chips()[1].click();
	assert.equal(status().textContent, '3 House-to-house territories shown.');

	chips()[0].click();
	assert.equal(cards().length >= 4, true);
	assert.equal(status().textContent, '4 territories shown.');
});

test('an own card that is not house-to-house says so, in the list and when it is open', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-own-card-type-' });
	shell.nav.click();
	await waitFor(() => buttonNamed(shell.content, 'Open card') !== null, 'the card list');
	assert.match(shell.content.querySelector('article .clm-territory-badge-row').textContent, /^Letter writing/);
	buttonNamed(shell.content, 'Open card').click();
	await waitFor(() => buttonNamed(shell.content, 'Return card') !== null, 'the card');
	assert.match(shell.content.querySelector('.clm-territory-badge-row').textContent, /^Letter writing/);
});

test('a form still open keeps the new list back until it is closed too', async (t) => {
	let refreshed = false;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-two-forms-',
		answer: ({ route }) => {
			if (route === 'territory-servant') return json(servantFixture.servant);
			if (route === 'my-territories') return json(refreshed ? twoCards : { ...personalFixture.list, requests: [] });
			return undefined;
		},
	});
	shell.nav.click();
	buttonNamed(shell.content, 'Request a personal territory').click();
	buttonNamed(shell.content, 'Decline').click();
	const [request, decline] = shell.content.querySelectorAll('.clm-territory-form');
	const note = request.querySelector('input[type="text"]');
	note.value = 'Near the school';

	refreshed = true;
	await refreshTerritories(shell);
	buttonNamed(decline, 'Cancel').click();
	assert.equal(shell.content.contains(note), true, 'the other form is left as it is');
	assert.equal(note.value, 'Near the school');
	assert.equal(articleNamed(shell.content, 'Territory 11 · Second Ridge'), null);
	assert.equal(noteShown(shell), newerList, 'the other form still keeps it back');

	buttonNamed(request, 'Cancel').click();
	assert.ok(articleNamed(shell.content, 'Territory 11 · Second Ridge'), 'the new card shows');
	assert.equal(noteShown(shell), '');
});

test('a newer list kept back by an open form is said while Territories shows, until it is drawn', async (t) => {
	const oneCard = { ...personalFixture.list, requests: [] };
	let list = oneCard;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-kept-back-said-',
		answer: ({ route }) => (route === 'my-territories' ? json(list) : undefined),
	});
	const toast = shell.doc.querySelector('#clm-app-toast');
	const overview = shell.doc.querySelector('[data-clm-view="overview"]');
	shell.nav.click();
	buttonNamed(shell.content, 'Request a personal territory').click();
	const field = shell.content.querySelector('.clm-territory-form input[type="text"]');
	assert.equal(shell.doc.activeElement, field);
	await refreshTerritories(shell);
	assert.equal(noteShown(shell), '', 'the same list is no news');

	list = twoCards;
	for (const refresh of ['first', 'second']) {
		await refreshTerritories(shell);
		assert.equal(articleNamed(shell.content, 'Territory 11 · Second Ridge'), null);
		assert.equal(noteShown(shell), newerList, `the ${refresh} refresh says so`);
	}
	assert.equal(toast.getAttribute('role'), 'status', 'it is read out');
	assert.equal(toast.getAttribute('aria-live'), 'polite');
	assert.equal(shell.doc.activeElement, field, 'the form keeps the focus');

	// It is about the form in Territories, so only there; and there each time it is opened.
	overview.click();
	assert.equal(noteShown(shell), '');
	await refreshTerritories(shell);
	assert.equal(noteShown(shell), '');
	shell.nav.click();
	assert.equal(noteShown(shell), newerList);

	// WordPress has the list on the page again: nothing is kept back any more.
	list = oneCard;
	await refreshTerritories(shell);
	assert.equal(noteShown(shell), '');

	list = twoCards;
	await refreshTerritories(shell);
	assert.equal(noteShown(shell), newerList);
	buttonNamed(shell.content.querySelector('.clm-territory-form'), 'Cancel').click();
	assert.ok(articleNamed(shell.content, 'Territory 11 · Second Ridge'), 'the new card shows');
	assert.equal(noteShown(shell), '', 'and the note is gone');
});

test('Cancel in the return form shows the newer list it kept back', async (t) => {
	let list = { ...personalFixture.list, requests: [] };
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-return-kept-back-',
		answer: ({ route }) => (route === 'my-territories' ? json(list) : undefined),
	});
	await openReturnForm(shell);
	list = { ...list, cards: list.cards.map((card) => ({ ...card, groupLabel: 'Group 9' })) };
	await refreshTerritories(shell);
	assert.equal(noteShown(shell), newerList);
	assert.equal(shell.content.textContent.includes('Group 9'), false);

	const cancel = buttonNamed(shell.content, 'Cancel');
	cancel.focus();
	cancel.click();
	assert.ok(shell.content.textContent.includes('Group 9'), 'the newer list shows');
	assert.equal(noteShown(shell), '', 'and the note is gone');
	assert.equal(shell.doc.activeElement, buttonNamed(shell.content, 'Return card'));
	assert.deepEqual(shell.writes(), []);
});

test('own cards kept back by a form are said as well when the territory tools could not be refreshed', async (t) => {
	let refreshed = false;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-kept-back-tools-',
		answer: ({ route }) => {
			if (route === 'territory-servant') return refreshed ? json({ code: 'internal_error', message: 'Try again.' }, 500) : json(servantFixture.servant);
			if (route === 'my-territories') return json(refreshed ? twoCards : personalFixture.list);
			return undefined;
		},
	});
	shell.nav.click();
	buttonNamed(shell.content, 'Decline').click();
	refreshed = true;
	await refreshTerritories(shell);
	assert.match(noteShown(shell), /^Updated .+\. The territory tools could not be refreshed, so they show the last list\. There is a newer list\. Cancel or send the open form to see it\.$/);
	buttonNamed(shell.content.querySelector('.clm-territory-form'), 'Cancel').click();
	assert.ok(articleNamed(shell.content, 'Territory 11 · Second Ridge'));
	assert.equal(noteShown(shell), '');
});

test('a list kept back by a form shows when the form is sent, also when the list cannot be loaded again', async (t) => {
	let refreshed = false;
	let offline = false;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-form-sent-',
		answer: ({ route, method }) => {
			if (method === 'POST' && route === 'my-territories/requests') {
				offline = true;
				return json(personalFixture.requested, 201);
			}
			if (method === 'POST' && route.endsWith('/decline')) {
				offline = true;
				return json(servantFixture.declineResponse);
			}
			if (offline && (route === 'my-territories' || route === 'territory-servant')) throw new TypeError('Load failed');
			if (route === 'territory-servant') return json(refreshed ? servantWithCards({ 'terr-4': { locality: 'Greenway East' } }) : servantFixture.servant);
			if (route === 'my-territories') return json(refreshed ? twoCards : { ...personalFixture.list, requests: [] });
			return undefined;
		},
	});
	shell.nav.click();
	buttonNamed(shell.content, 'Request a personal territory').click();
	shell.content.querySelector('.clm-territory-form input[type="text"]').value = 'Near the school';
	refreshed = true;
	await refreshTerritories(shell);
	assert.equal(articleNamed(shell.content, 'Territory 11 · Second Ridge'), null);
	buttonNamed(shell.content, 'Send request').click();
	await waitFor(() => shell.said().includes('Your personal territory request was sent.'), 'the request to be sent');
	assert.deepEqual(shell.writes()[0].body, { note: 'Near the school' });
	assert.ok(articleNamed(shell.content, 'Territory 11 · Second Ridge'), 'the list that came in meanwhile shows');

	// The same for a change by the territory servant.
	offline = false;
	refreshed = false;
	await refreshTerritories(shell);
	buttonNamed(shell.content, 'Decline').click();
	refreshed = true;
	await refreshTerritories(shell);
	assert.equal(articleNamed(shell.content, 'Territory 4 · Greenway East'), null);
	buttonNamed(shell.content.querySelector('.clm-territory-form'), 'Decline').click();
	await waitFor(() => shell.said().includes('Request declined. The list could not be loaded again.'), 'the request to be declined');
	assert.ok(articleNamed(shell.content, 'Territory 4 · Greenway East'));
});

test('an open form does not keep the territory servant tools once WordPress says they ended', async (t) => {
	let servant = true;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-form-ended-',
		answer: ({ route }) => (route === 'territory-servant' && servant ? json(servantFixture.servant) : undefined),
	});
	shell.nav.click();
	buttonNamed(shell.content, 'Decline').click();
	servant = false;
	await refreshTerritories(shell);
	assert.equal(shell.content.querySelector('.clm-territory-form'), null);
	assert.equal(shell.content.textContent.includes('Card requests'), false);
	assert.ok(articleNamed(shell.content, 'Territory 10 · Oak Ridge'), 'the own cards stay');
});

test('Territories opened right after start says the cards are loading and uses the answer already on its way', async (t) => {
	const servantRead = heldAnswer();
	const ownRead = heldAnswer();
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-early-tab-',
		settled: false,
		answer: async ({ route }) => {
			if (route === 'territory-servant') {
				await servantRead.released;
				return json(servantFixture.servant);
			}
			if (route === 'my-territories') {
				await ownRead.released;
				return json({ ...personalFixture.list, requests: [] });
			}
			return undefined;
		},
	});
	await waitFor(() => shell.reads('my-territories') === 1 && shell.reads('territory-servant') === 1, 'the refresh to ask for both lists');
	shell.nav.click();
	assert.equal(shell.content.hidden, false);
	assert.ok(shell.content.textContent.includes(cardsLoading), 'the page is not empty');
	shell.nav.click();
	await settle();
	assert.equal(shell.reads('my-territories'), 1, 'no second read is sent');

	ownRead.release();
	await waitFor(() => articleNamed(shell.content, 'Territory 10 · Oak Ridge') !== null, 'the own cards, before the other list is here');
	assert.equal(shell.content.textContent.includes(cardsLoading), false);
	buttonNamed(shell.content, 'Request a personal territory').click();
	const form = shell.content.querySelector('.clm-territory-form');

	servantRead.release();
	await waitFor(() => noteShown(shell) === newerList, 'the servant tools to wait for the form');
	assert.equal(shell.content.querySelector('.clm-territory-form'), form, 'the form is left as it is');
	buttonNamed(form, 'Cancel').click();
	assert.ok(buttonNamed(shell.content, 'Decline'), 'the servant tools show');
	assert.ok(articleNamed(shell.content, 'Territory 10 · Oak Ridge'));
	assert.equal(shell.reads('my-territories'), 1);
	assert.equal(shell.content.hidden, false);
});

test('Territories opened early is not left while the own cards are still being read', async (t) => {
	const ownRead = heldAnswer();
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-early-stay-',
		settled: false,
		answer: async ({ route }) => {
			if (route === 'my-territories') {
				await ownRead.released;
				return json(personalFixture.list);
			}
			return undefined;
		},
	});
	await waitFor(() => shell.reads('my-territories') === 1, 'the refresh to ask for the own cards');
	shell.nav.click();
	await settle();
	assert.equal(shell.content.hidden, false, 'Territories stays open');
	assert.ok(shell.content.textContent.includes(cardsLoading));
	ownRead.release();
	await waitFor(() => articleNamed(shell.content, 'Territory 10 · Oak Ridge') !== null, 'the own cards');
	assert.equal(shell.content.hidden, false);
});

test('Territories opened early waits for both lists when WordPress refuses the own cards', async (t) => {
	const servantRead = heldAnswer();
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-early-refused-',
		settled: false,
		answer: async ({ route }) => {
			if (route === 'territory-servant') {
				await servantRead.released;
				return json(servantFixture.servant);
			}
			if (route === 'my-territories') return json({ code: 'clm_publisher_inactive', message: 'Your publisher record is no longer active.' }, 403);
			return undefined;
		},
	});
	await waitFor(() => shell.reads('my-territories') === 1, 'the refresh to ask for the own cards');
	shell.nav.click();
	await settle();
	assert.equal(shell.content.hidden, false, 'Territories stays open');
	servantRead.release();
	await waitFor(() => buttonNamed(shell.content, 'Decline') !== null, 'the servant tools');
	assert.equal(shell.content.hidden, false);
	assert.equal(shell.content.textContent.includes(cardsLoading), false);
	assert.equal(shell.content.textContent.includes('My territories'), false);
});

test('own cards that could not be loaded are said in Territories, and Refresh or opening it again asks for them', async (t) => {
	const firstRead = heldAnswer();
	const secondRead = heldAnswer();
	const thirdRead = heldAnswer();
	let personalReads = 0;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-early-failed-',
		settled: false,
		answer: async ({ route }) => {
			if (route !== 'my-territories') return undefined;
			const read = ++personalReads;
			await [firstRead, secondRead, thirdRead][read - 1].released;
			return read < 3 ? json({ code: 'internal_error', message: 'Try again.' }, 500) : json(personalFixture.list);
		},
	});
	await waitFor(() => shell.reads('my-territories') === 1, 'the refresh to ask for the own cards');
	shell.nav.click();
	firstRead.release();
	await waitFor(() => noteShown(shell) === cardsNotLoaded, 'the failure to be said');
	assert.ok(shell.content.textContent.includes(cardsNotLoaded));
	assert.equal(shell.content.textContent.includes(cardsLoading), false);
	assert.equal(shell.content.hidden, false);

	shell.doc.querySelector('#clm-refresh').click();
	await waitFor(() => shell.reads('my-territories') === 2, 'the refresh to ask for the own cards');
	assert.ok(shell.content.textContent.includes(cardsLoading));
	assert.equal(shell.content.textContent.includes(cardsNotLoaded), false);
	secondRead.release();
	await waitFor(() => noteShown(shell) === cardsNotLoaded, 'the failure to be said again');

	shell.nav.click();
	assert.ok(shell.content.textContent.includes(cardsLoading));
	assert.equal(shell.content.textContent.includes(cardsNotLoaded), false);
	await waitFor(() => shell.reads('my-territories') === 3, 'the tab to ask for the own cards');
	thirdRead.release();
	await waitFor(() => articleNamed(shell.content, 'Territory 10 · Oak Ridge') !== null, 'the own cards');
});

test('a failed read of the own cards says nothing while a refresh is reading them again', async (t) => {
	const tabRead = heldAnswer();
	const refreshRead = heldAnswer();
	let personalReads = 0;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-two-reads-',
		answer: async ({ route }) => {
			if (route !== 'my-territories') return undefined;
			const read = ++personalReads;
			if (read === 2) await tabRead.released;
			if (read <= 2) return json({ code: 'internal_error', message: 'Try again.' }, 500);
			await refreshRead.released;
			return json(personalFixture.list);
		},
	});
	shell.nav.click();
	await waitFor(() => shell.reads('my-territories') === 2, 'the tab to ask for the own cards');
	shell.doc.querySelector('#clm-refresh').click();
	await waitFor(() => shell.reads('my-territories') === 3, 'the refresh to ask for them too');
	tabRead.release();
	await settle();
	assert.equal(noteShown(shell), '');
	assert.ok(shell.content.textContent.includes(cardsLoading));
	refreshRead.release();
	await waitFor(() => articleNamed(shell.content, 'Territory 10 · Oak Ridge') !== null, 'the own cards');
	assert.equal(noteShown(shell), '');
});

test('a card returned while the list cannot be loaded again leaves Territories open, saying so', async (t) => {
	let returned = false;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-returned-no-list-',
		answer: ({ route, method }) => {
			if (method === 'POST' && route === 'my-territories/terr-1/return') {
				returned = true;
				return json(personalFixture.returned);
			}
			if (route === 'my-territories' && returned) return json({ code: 'internal_error', message: 'Try again.' }, 500);
			return undefined;
		},
	});
	const { confirm } = await openReturnForm(shell);
	confirm.click();
	await waitFor(() => shell.said().includes('Territory 10 returned. Thank you.'), 'the return');
	assert.equal(shell.content.hidden, false);
	assert.ok(shell.content.textContent.includes(cardsNotLoaded));
	assert.equal(shell.content.textContent.includes('Oak Ridge'), false);
});

test('own cards asked for by opening Territories leave a form there alone', async (t) => {
	const ownRead = heldAnswer();
	let personalReads = 0;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-own-read-form-',
		answer: async ({ route }) => {
			if (route === 'territory-servant') return json(servantFixture.servant);
			if (route !== 'my-territories') return undefined;
			personalReads += 1;
			if (personalReads === 1) return json({ code: 'internal_error', message: 'Try again.' }, 500);
			await ownRead.released;
			return json(personalFixture.list);
		},
	});
	shell.nav.click();
	await waitFor(() => shell.reads('my-territories') === 2, 'the tab to ask for the own cards');
	buttonNamed(shell.content, 'Decline').click();
	const form = shell.content.querySelector('.clm-territory-form');
	ownRead.release();
	await waitFor(() => noteShown(shell) === newerList, 'the own cards to wait for the form');
	assert.equal(shell.content.querySelector('.clm-territory-form'), form, 'the form is left as it is');
	buttonNamed(form, 'Cancel').click();
	assert.ok(articleNamed(shell.content, 'Territory 10 · Oak Ridge'), 'the own cards show');
	assert.equal(shell.content.hidden, false);
});

test('own cards that are only being read again are not called a newer list', async (t) => {
	const refreshRead = heldAnswer();
	let personalReads = 0;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-no-newer-list-',
		answer: async ({ route }) => {
			if (route === 'territory-servant') return json(servantFixture.servant);
			if (route !== 'my-territories') return undefined;
			personalReads += 1;
			if (personalReads === 3) await refreshRead.released;
			return json({ code: 'internal_error', message: 'Try again.' }, 500);
		},
	});
	shell.nav.click();
	await waitFor(() => noteShown(shell) === cardsNotLoaded, 'the failure to be said');
	buttonNamed(shell.content, 'Decline').click();
	shell.doc.querySelector('#clm-refresh').click();
	await waitFor(() => shell.reads('my-territories') === 3, 'the refresh to ask for the own cards');
	await settle();
	assert.equal(noteShown(shell), '');
	assert.ok(shell.content.querySelector('.clm-territory-form'));
	refreshRead.release();
	await waitFor(() => noteShown(shell) === cardsNotLoaded, 'the failure to be said again');
	assert.ok(shell.content.querySelector('.clm-territory-form'));
});

/** A control in Territories as a person knows it: what it says and, in a list, the card or request it is for. */
function controlName(control) {
	return [control.closest('article')?.querySelector('h3').textContent ?? '', control.getAttribute('aria-label') ?? control.textContent].join(' | ');
}

test('the focus stays on the own card when the territory servant tools arrive after the own cards', async (t) => {
	const servantRead = heldAnswer();
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-focus-late-tools-',
		settled: false,
		answer: async ({ route }) => {
			if (route !== 'territory-servant') return undefined;
			await servantRead.released;
			return json(servantFixture.servant);
		},
	});
	shell.nav.click();
	await waitFor(() => buttonNamed(shell.content, 'Open card') !== null, 'the own cards');
	const focused = buttonNamed(shell.content, 'Open card');
	focused.focus();
	assert.equal(shell.doc.activeElement, focused);

	servantRead.release();
	await waitFor(() => buttonNamed(shell.content, 'Decline') !== null, 'the servant tools');
	assert.equal(focused.isConnected, false, 'Territories was drawn again');
	// The servant's list has a card with the same id, further down.
	assert.equal(shell.doc.activeElement, buttonNamed(articleNamed(shell.content, 'Territory 10 · Oak Ridge'), 'Open card'));
});

test('every control in Territories keeps the focus when a newer list is drawn', async (t) => {
	let version = 0;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-focus-kept-',
		answer: ({ route }) => {
			// Each time one of the two lists is a newer one, in turn.
			if (route === 'territory-servant') return json(servantWithCards({ 'terr-4': { locality: `Greenway ${Math.ceil(version / 2)}` } }));
			if (route === 'my-territories') return json({ ...twoCards, requests: [], cards: [twoCards.cards[0], { ...secondCard, locality: `Second Ridge ${Math.floor(version / 2)}` }] });
			if (route === 'territory-servant/cards/terr-3') return json({ ...servantFixture.card, territoryId: 'terr-3', number: 3, hasPreview: false, mapCard: null });
			if (route === 'territory-servant/cards/terr-1') return json({ ...servantFixture.card, hasPreview: false, mapCard: null });
			return undefined;
		},
	});
	const controls = () => [...shell.content.querySelectorAll('button, select, summary')];
	const keepsEach = async (names) => {
		// The two cards whose names change are left out.
		const known = () => controls().filter((control) => !/Greenway|Second Ridge/.test(controlName(control)));
		assert.deepEqual(known().filter((control) => control.tagName === 'BUTTON').map(controlName), names);
		for (let index = 0; index < known().length; index += 1) {
			const focused = known()[index];
			focused.focus();
			version += 1;
			await refreshTerritories(shell);
			await waitFor(() => !focused.isConnected, 'Territories to be drawn again');
			assert.equal(shell.doc.activeElement, known()[index], `${controlName(focused)} keeps the focus`);
		}
	};
	shell.nav.click();
	await keepsEach([
		'Territory 10 · Oak Ridge | Open card: Territory 10 · Oak Ridge',
		' | Request a personal territory',
		'Any free card | Approve',
		'Any free card | Decline',
		'Territory 3 · Knoll · Business | Approve',
		'Territory 3 · Knoll · Business | Decline',
		' | Save maps for offline use',
		' | All 4',
		' | House-to-house 3',
		' | Business 1',
		'Territory 1 · Hollybank | Open card',
		'Territory 2 · Westbrook | Open card',
		'Territory 3 · Knoll | Open card',
		' | Share S-13 PDF',
	]);

	buttonNamed(articleNamed(shell.content, 'Territory 10 · Oak Ridge'), 'Open card').click();
	await keepsEach([' | Back to my territories', ' | Return card: Territory 10 · Oak Ridge']);
	buttonNamed(shell.content, 'Back to my territories').click();
	buttonNamed(articleNamed(shell.content, 'Territory 1 · Hollybank'), 'Open card').click();
	await keepsEach([' | Back to all cards', ' | Mark returned']);
	buttonNamed(shell.content, 'Back to all cards').click();
	const freeCard = [...shell.content.querySelectorAll('article')].filter((article) => article.textContent.includes('Knoll')).at(-1);
	buttonNamed(freeCard, 'Open card').click();
	await keepsEach([' | Back to all cards', ' | Give out']);
});

test('the title takes the focus when the control that had it is gone, and only then', async (t) => {
	let own = twoCards;
	let servant = servantFixture.servant;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-focus-gone-',
		answer: ({ route }) => {
			if (route === 'territory-servant') return json(servant);
			if (route !== 'my-territories') return undefined;
			return own ? json(own) : json({ code: 'clm_publisher_inactive', message: 'Your publisher record is no longer active.' }, 403);
		},
	});
	const title = shell.doc.querySelector('#clm-participant-title');
	shell.nav.click();

	// Someone on another part of the page stays there, whatever goes from the lists.
	shell.moreNav.focus();
	own = personalFixture.list;
	await refreshTerritories(shell);
	await waitFor(() => articleNamed(shell.content, 'Territory 11 · Second Ridge') === null, 'the returned card to go');
	assert.equal(shell.doc.activeElement, shell.moreNav);
	shell.moreNav.blur();
	own = twoCards;
	await refreshTerritories(shell);
	await waitFor(() => articleNamed(shell.content, 'Territory 11 · Second Ridge') !== null, 'the card given out again');
	assert.equal(shell.doc.activeElement, shell.doc.body, 'and nothing takes a focus nobody had set');

	// The card was returned in WordPress.
	buttonNamed(articleNamed(shell.content, 'Territory 11 · Second Ridge'), 'Open card').focus();
	own = personalFixture.list;
	await refreshTerritories(shell);
	await waitFor(() => articleNamed(shell.content, 'Territory 11 · Second Ridge') === null, 'the returned card to go');
	assert.equal(shell.doc.activeElement, title);

	// Another servant answered the request.
	buttonNamed(articleNamed(shell.content, 'Any free card'), 'Approve').focus();
	servant = servantWithCards({}, { requests: servantFixture.servant.requests.slice(1) });
	await refreshTerritories(shell);
	await waitFor(() => articleNamed(shell.content, 'Any free card') === null, 'the answered request to go');
	assert.equal(shell.doc.activeElement, title);

	// The servant tools ended, with the form that was being filled in.
	buttonNamed(shell.content, 'Decline').click();
	assert.ok(shell.content.querySelector('.clm-territory-form').contains(shell.doc.activeElement));
	servant = servantFixture.notServant;
	await refreshTerritories(shell);
	await waitFor(() => shell.content.querySelector('.clm-territory-form') === null, 'the servant tools to go');
	assert.equal(title.textContent, 'Maps');
	assert.equal(shell.doc.activeElement, title);

	// Nothing is left in Territories: the Overview shows.
	buttonNamed(shell.content, 'Open card').focus();
	own = null;
	await refreshTerritories(shell);
	await waitFor(() => title.textContent === 'Overview', 'the Overview');
	assert.equal(shell.doc.activeElement, title);
});

test('an opened card takes the focus to its title, and Back returns to the button of that card', async (t) => {
	let own = twoCards;
	let servant = servantFixture.servant;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-focus-open-back-',
		answer: ({ route }) => {
			if (route === 'territory-servant') return json(servant);
			if (route === 'my-territories') return json(own);
			if (route.startsWith('territory-servant/cards/')) return json({ ...servantFixture.card, hasPreview: false, mapCard: null });
			if (route.startsWith('my-territories/')) return json({ ...personalFixture.card, hasPreview: false, mapCard: null });
			return undefined;
		},
	});
	const scrolled = [];
	shell.dom.window.HTMLElement.prototype.scrollIntoView = function scrollIntoView() {
		scrolled.push(this);
	};
	const active = () => shell.doc.activeElement;
	const cardTitle = () => shell.content.querySelector('h2');
	const openButton = (title) => buttonNamed(articleNamed(shell.content, title), 'Open card');
	shell.nav.click();
	assert.equal(shell.content.contains(active()), false, 'opening Maps itself moves no focus into the list');

	// A card of the person's own, the second one. The servant's list has a card with the id of the first.
	for (const title of ['Territory 11 · Second Ridge', 'Territory 10 · Oak Ridge']) {
		openButton(title).click();
		assert.match(active().textContent, new RegExp(title.split(' · ')[1]));
		assert.equal(active(), cardTitle());
		assert.equal(scrolled.at(-1), cardTitle());
		buttonNamed(shell.content, 'Back to my territories').click();
		assert.equal(active(), openButton(title));
		assert.equal(scrolled.at(-1), openButton(title), 'and it is brought into view');
	}

	// A card of the servant's list, further down.
	openButton('Territory 2 · Westbrook').click();
	assert.equal(active(), cardTitle());
	// The map or a newer list arriving is no reason to move the focus: it stays on the title, or where the person went.
	const before = cardTitle();
	const scrolls = scrolled.length;
	servant = servantWithCards({ 'terr-4': { locality: 'Greenway 2' } });
	await refreshTerritories(shell);
	await waitFor(() => !before.isConnected, 'the card to be drawn again');
	assert.equal(active(), cardTitle());
	shell.moreNav.focus();
	servant = servantWithCards({ 'terr-4': { locality: 'Greenway 3' } });
	const again = cardTitle();
	await refreshTerritories(shell);
	await waitFor(() => !again.isConnected, 'the card to be drawn once more');
	assert.equal(active(), shell.moreNav);
	assert.equal(scrolled.length, scrolls, 'a redraw scrolls nothing');
	buttonNamed(shell.content, 'Back to all cards').click();
	assert.equal(active(), openButton('Territory 2 · Westbrook'));

	// The card went while it was open: the title of the page takes the focus.
	openButton('Territory 11 · Second Ridge').click();
	own = personalFixture.list;
	await refreshTerritories(shell);
	await waitFor(() => articleNamed(shell.content, 'Territory 10 · Oak Ridge') !== null, 'the list without the card');
	assert.equal(active(), shell.doc.querySelector('#clm-participant-title'));
});

test('Back from a card that is not on the list any more goes to the title, and a dialog keeps its focus', async (t) => {
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-focus-back-gone-',
		answer: ({ route }) => (route.startsWith('my-territories/') ? json({ ...personalFixture.card, hasPreview: false, mapCard: null }) : undefined),
	});
	shell.nav.click();
	buttonNamed(shell.content, 'Open card').click();
	const back = buttonNamed(shell.content, 'Back to my territories');
	// Nothing in the list can take the focus.
	const disabled = Object.getOwnPropertyDescriptor(shell.dom.window.HTMLButtonElement.prototype, 'disabled');
	Object.defineProperty(shell.dom.window.HTMLButtonElement.prototype, 'disabled', { configurable: true, get: () => true, set() {} });
	back.dispatchEvent(new shell.dom.window.Event('click'));
	Object.defineProperty(shell.dom.window.HTMLButtonElement.prototype, 'disabled', disabled);
	assert.equal(shell.doc.activeElement, shell.doc.querySelector('#clm-participant-title'));

	const dialog = shell.doc.createElement('div');
	dialog.className = 'clm-ops-dialog-overlay';
	dialog.innerHTML = '<button type="button">In the dialog</button>';
	shell.doc.body.append(dialog);
	dialog.firstElementChild.focus();
	buttonNamed(shell.content, 'Open card').click();
	assert.equal(shell.doc.activeElement, dialog.firstElementChild);
	buttonNamed(shell.content, 'Back to my territories').click();
	assert.equal(shell.doc.activeElement, dialog.firstElementChild);
});

test('the focus is kept as well when an Inbox notice brings the servant tools, or a failed refresh the saved copy', async (t) => {
	const servantRead = heldAnswer();
	const { items, unreadCount } = fixture('mobile-inbox-v1.json').requestNotices;
	let servantReads = 0;
	let offline = false;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-focus-other-ways-',
		answer: async ({ route }) => {
			if (offline) throw new TypeError('Load failed');
			if (route === 'inbox') return json({ items, unreadCount, version: 'a'.repeat(64) });
			if (route.startsWith('inbox/')) return json({ items: [], unreadCount: 0, version: 'b'.repeat(64) });
			// Ticked as territory servant since the page was opened.
			if (route !== 'territory-servant' || ++servantReads === 1) return undefined;
			await servantRead.released;
			return json(servantFixture.servant);
		},
	});
	const openCard = () => buttonNamed(articleNamed(shell.content, 'Territory 10 · Oak Ridge'), 'Open card');
	shell.doc.querySelector('[data-clm-view="inbox"]').click();
	const notice = () => [...shell.doc.querySelectorAll('[data-clm-inbox-id]')].find((row) => row.textContent.includes('Territory 11')) ?? null;
	await waitFor(() => notice() !== null, 'the notice');
	notice().click();
	await waitFor(() => shell.reads('territory-servant') === 2, 'WordPress to be asked');
	shell.nav.click();
	const focused = openCard();
	focused.focus();
	servantRead.release();
	await waitFor(() => buttonNamed(shell.content, 'Decline') !== null, 'the servant tools');
	assert.equal(focused.isConnected, false, 'Territories was drawn again');
	assert.equal(shell.doc.activeElement, openCard());

	offline = true;
	shell.doc.querySelector('#clm-refresh').click();
	await waitFor(() => shell.said().includes('Offline — showing saved copy.'), 'the saved copy');
	assert.equal(shell.doc.querySelector('#clm-participant-title').textContent, 'Overview', 'no maps are saved');
	assert.equal(shell.doc.activeElement, shell.doc.querySelector('#clm-participant-title'));
});

test('Settings opened before the territory answer says so once this person turns out to be a territory servant', async (t) => {
	const servantRead = heldAnswer();
	let servant = true;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-settings-line-',
		settled: false,
		answer: async ({ route }) => {
			if (route !== 'territory-servant') return undefined;
			await servantRead.released;
			return json(servant ? servantFixture.servant : servantFixture.notServant);
		},
	});
	const settings = shell.doc.querySelector('#clm-settings-content');
	const line = () => [...settings.querySelectorAll('p:not([hidden])')].find((node) => node.textContent.startsWith('You are a territory servant')) ?? null;
	shell.moreNav.click();
	shell.doc.querySelector('[data-clm-more-target="settings"]').click();
	await settle();
	assert.equal(line(), null);
	const firstCard = settings.children[0];
	servantRead.release();
	await waitFor(() => line() !== null, 'the line about the territory tools');
	assert.equal(settings.children[0], firstCard, 'Settings is not drawn again');

	// And it goes when WordPress says that has ended.
	servant = false;
	await refreshTerritories(shell);
	assert.equal(line(), null);
	assert.ok(settings.textContent.includes('Secure connection'));
});

test('a background answer from before a return does not bring the card back; the other list still updates', async (t) => {
	const refresh = heldAnswer();
	let personalReads = 0;
	let servantReads = 0;
	const shell = await openShell(t, {
		prefix: 'clm-personal-territory-late-answer-',
		answer: async ({ route, method }) => {
			if (method === 'POST' && route === 'my-territories/terr-1/return') return json(personalFixture.returned);
			if (route === 'my-territories') {
				const read = ++personalReads;
				if (read === 2) await refresh.released;
				return json(read <= 2 ? personalFixture.list : noCards);
			}
			if (route === 'territory-servant') {
				servantReads += 1;
				if (servantReads === 1) return json(servantFixture.servant);
				await refresh.released;
				return json(servantWithCards({ 'terr-4': { locality: 'Greenway East' } }));
			}
			return undefined;
		},
	});
	shell.nav.click();
	shell.doc.querySelector('#clm-refresh').click();
	await waitFor(() => shell.reads('my-territories') === 2 && shell.reads('territory-servant') === 2, 'the refresh to ask for both lists');
	const { confirm } = await openReturnForm(shell);
	confirm.click();
	await waitFor(() => shell.said().includes('Territory 10 returned. Thank you.'), 'the return');
	assert.equal(articleNamed(shell.content, 'Territory 10 · Oak Ridge'), null);

	refresh.release();
	await waitFor(() => articleNamed(shell.content, 'Territory 4 · Greenway East') !== null, 'the servant list from the refresh');
	assert.equal(articleNamed(shell.content, 'Territory 10 · Oak Ridge'), null, 'the returned card stays gone');
	assert.ok(shell.content.textContent.includes('You do not have any personal territory cards checked out right now.'));
});
