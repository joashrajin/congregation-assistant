// Node-native JSDOM integration tests for the shared inline retry component
// across all five Administrator self-service modals, both Participant self-service
// modals, Participant Settings Notifications + Refresh, Schedule, Shepherding,
// and embedded report sections.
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

const origin = 'https://example.test';
const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const territoryFixture = fixture('mobile-territory-servant-v1.json');
const shepFixture = fixture('mobile-shepherding-v1.json');
const selfReportFixture = fixture('mobile-self-reports-v1.json');

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 10));
	}
}

function buttonNamed(root, text) {
	return [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === text);
}

/** Mount Administrator shell in JSDOM with customizable route handler and optional olderCore. */
async function mountAdminShell(t, { routes, scopes = ['schedule:read', 'assignments:self'], olderCore = false, webPush = null, opsSource = null, profileExtra = {} } = {}) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-retry-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		opsSource
			? writeFile(join(directory, 'admin-ops'), opsSource, 'utf8')
			: copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		olderCore
			? writeFile(join(directory, 'core'), await coreWithoutSharedUiBuilders(), 'utf8')
			: copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);

	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" type="button" hidden>More</button>
				<div class="clm-topbar-heading">
					<h1 id="clm-admin-title"></h1>
					<p id="clm-admin-status"></p>
				</div>
				<button id="clm-admin-refresh" type="button">Refresh section</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden>
				<button id="clm-admin-disconnect" type="button">Disconnect</button>
			</section>
			<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	const keys = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);

	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		CustomEvent: dom.window.CustomEvent,
		navigator: {},
		fetch: async (url, options) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const custom = routes ? await routes(route, options) : null;
			if (custom) return custom;
			if (route === 'me') {
				return json({
					deviceId: 'admin-retry-dev',
					mode: 'admin',
					scopes,
					participant: { participantId: 'p-1', displayName: 'Sam Overseer' },
					wpRole: 'clm_coordinator',
					wpRoleLabel: null,
					isAdministrator: false,
					personalTerritories: true,
					...profileExtra,
				});
			}
			if (route === 'territory-servant') return json(territoryFixture.notServant);
			if (route === 'assignments') {
				return json({
					from: '2030-01-01',
					to: '2030-04-30',
					selfService: {
						today: '2030-01-10',
						noticeMinDays: 3,
						reasonMaxLength: 200,
						awayDates: true,
						publicTalkOutlines: { enabled: true, approved: true },
					},
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-10T08:30:00+02:00',
						timezone: 'Africa/Johannesburg',
						from: '2030-01-01',
						to: '2030-04-30',
						today: '2030-01-10',
						weekStart: '2030-01-07',
						weekEnd: '2030-01-13',
						revision: 'a'.repeat(64),
						items: [],
					},
				});
			}
			if (route === 'messages') return json({ messages: [] });
			if (route === 'hall-duties') return json({}, 404);
			if (route === 'inbox') return json({}, 404);
			throw new Error(`Unexpected admin route: ${route}`);
		},
	};
	const saved = {};
	for (const [key, value] of Object.entries(globals)) {
		saved[key] = Object.getOwnPropertyDescriptor(globalThis, key);
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	t.after(() => {
		for (const [key, desc] of Object.entries(saved)) {
			if (desc) Object.defineProperty(globalThis, key, desc);
			else delete globalThis[key];
		}
		dom.window.close();
	});

	const session = {
		deviceId: 'admin-retry-dev',
		mode: 'admin',
		scopes,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	await admin.mountAdminShell({
		root: dom.window.document.querySelector('.clm-participant-shell'),
		deviceId: 'admin-retry-dev',
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.299',
		helpers: { showMessage: () => {}, webPush },
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => {},
	});

	const doc = dom.window.document;
	await waitFor(() => doc.querySelector('#clm-admin-nav [data-clm-admin-view="slot:more"]') !== null && doc.querySelector('#clm-admin-refresh')?.disabled === false, 'admin overview to render');
	return {
		doc,
		dialog: () => doc.querySelector('[role="dialog"]'),
		openFromMore: async (target) => {
			[...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('More')).click();
			const row = () => doc.querySelector(`[data-clm-more-target="${target}"]`);
			await waitFor(() => row() !== null, `${target} under More`);
			row().click();
		},
		openOverview: () => {
			[...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('Overview')).click();
		},
	};
}

/** Mount Participant shell in JSDOM with customizable route handler and optional push support. */
async function mountParticipantShell(t, { routes, pushSupported = false, profileExtra = {}, opsSource = null } = {}) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-participant-retry-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/participant-web-app.mjs', import.meta.url), join(directory, 'participant-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		opsSource !== null
			? writeFile(join(directory, 'admin-ops'), opsSource, 'utf8')
			: copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);

	const template = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
	const values = {
		rest_root: `${origin}/wp-json/clm-mobile/v1/`,
		app_url: `${origin}/clm/app/`,
		service_worker_url: `${origin}/clm/app/service-worker`,
		version: '0.1.299',
	};
	const bodyHtml = template.slice(template.indexOf('<body>') + 6, template.indexOf('</body>'))
		.replace(/<\?php\s+esc_(?:html|attr)_e\(\s*'((?:[^'\\]|\\.)*)',\s*'clm-overseer-suite'\s*\);\s*\?>/g, (_, text) => text.replace(/\\'/g, "'"))
		.replace(/<\?php\s+echo\s+esc_(?:url|attr)\(\s*\$(\w+)\s*\);\s*\?>/g, (_, name) => values[name] ?? '')
		.replace(/<\?php[\s\S]*?\?>/g, '')
		.replace(/<script[\s\S]*?<\/script>/g, '');

	const dom = new JSDOM(`<!doctype html><html><body>${bodyHtml}</body></html>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};

	const signingKeys = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const storageKey = await webcrypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
	const session = {
		deviceId: 'part-retry-dev',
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
			additionalData: new TextEncoder().encode(`clm-participant-web-session-v1\u0000${origin}\u0000part-retry-dev`),
			tagLength: 128,
		},
		storageKey,
		new TextEncoder().encode(JSON.stringify(session))
	);
	const initialRecord = {
		schema: 1,
		state: 'connected',
		origin,
		deviceId: 'part-retry-dev',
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

	const databases = new Map();
	const store = (dbName, storeName) => {
		if (!databases.has(dbName)) databases.set(dbName, new Map());
		const stores = databases.get(dbName);
		if (!stores.has(storeName)) stores.set(storeName, new Map());
		return stores.get(storeName);
	};
	store('clm-participant-web-v1', 'state').set('connection', initialRecord);
	const indexedDB = {
		open(dbName) {
			const existed = databases.has(dbName);
			const request = { result: null, onblocked: null, onerror: null, onsuccess: null, onupgradeneeded: null };
			queueMicrotask(() => {
				request.result = {
					close() {},
					createObjectStore(name) { store(dbName, name); },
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
								const read = (fn) => {
									const req = { result: undefined, onsuccess: null, onerror: null };
									queueMicrotask(() => {
										req.result = fn();
										req.onsuccess?.();
										finish();
									});
									return req;
								};
								return {
									clear() { records.clear(); finish(); },
									delete(k) { records.delete(k); finish(); },
									get: (k) => read(() => records.get(k)),
									getAllKeys: () => read(() => [...records.keys()]),
									put(v, k) { records.set(k, v); finish(); },
								};
							},
						};
						return transaction;
					},
				};
				if (!existed) request.onupgradeneeded?.();
				request.onsuccess?.();
			});
			return request;
		},
	};

	let assignmentCalls = 0;
	const serviceWorker = pushSupported
		? {
			addEventListener() {},
			register: async () => ({ pushManager: { getSubscription: async () => null } }),
			ready: Promise.resolve({ pushManager: { getSubscription: async () => null } }),
		}
		: undefined;
	const browserNavigator = { standalone: true, ...(serviceWorker ? { serviceWorker } : {}) };
	const fakeWindow = {
		addEventListener() {},
		clearTimeout,
		confirm: () => true,
		crypto: webcrypto,
		indexedDB,
		localStorage: dom.window.localStorage,
		location: new URL(`${origin}/clm/app/`),
		matchMedia: () => ({ matches: true }),
		navigator: browserNavigator,
		scrollTo() {},
		sessionStorage: dom.window.sessionStorage,
		setTimeout,
		...(pushSupported ? { Notification: { permission: 'default' }, PushManager: function PushManager() {} } : {}),
	};
	const globals = {
		crypto: webcrypto,
		document: dom.window.document,
		window: fakeWindow,
		navigator: browserNavigator,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		CustomEvent: dom.window.CustomEvent,
		indexedDB,
		localStorage: dom.window.localStorage,
		fetch: async (url, options) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const custom = routes ? await routes(route, options) : null;
			if (custom) return custom;
			if (route === 'me') {
				return json({
					deviceId: 'part-retry-dev',
					mode: 'participant',
					scopes: ['session:self', 'assignments:self'],
					participant: { participantId: 'p-1', displayName: 'Sarah Jenkins' },
					privacyNoticeRequired: false,
					...profileExtra,
				});
			}
			if (route === 'messages') return json({ messages: [] });
			if (route === 'assignments') {
				assignmentCalls += 1;
				return json({
					from: '2030-01-01',
					to: '2030-04-30',
					selfService: {
						today: '2030-01-10',
						noticeMinDays: 3,
						reasonMaxLength: 200,
						awayDates: true,
					},
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-10T08:30:00+02:00',
						timezone: 'Africa/Johannesburg',
						from: '2030-01-01',
						to: '2030-04-30',
						today: '2030-01-10',
						weekStart: '2030-01-07',
						weekEnd: '2030-01-13',
						revision: 'b'.repeat(64),
						items: [],
					},
				});
			}
			if (route === 'hall-duties') return json({}, 404);
			if (route === 'inbox') return json({}, 404);
			if (route === 'territory-servant') return json(territoryFixture.notServant);
			if (route === 'reports') return json(structuredClone(selfReportFixture.overview));
			throw new Error(`Unexpected participant route: ${route}`);
		},
	};
	const saved = {};
	for (const [key, value] of Object.entries(globals)) {
		saved[key] = Object.getOwnPropertyDescriptor(globalThis, key);
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	t.after(() => {
		for (const [key, desc] of Object.entries(saved)) {
			if (desc) Object.defineProperty(globalThis, key, desc);
			else delete globalThis[key];
		}
		dom.window.close();
	});

	await import(pathToFileURL(join(directory, 'participant-web-app.mjs')).href);
	const doc = dom.window.document;
	await waitFor(() => doc.querySelector('#clm-participant-subtitle').textContent.includes('Updated'), 'participant overview to load');
	return {
		doc,
		dialog: () => doc.querySelector('[role="dialog"]'),
		assignmentCalls: () => assignmentCalls,
		openView: (view) => {
			const direct = doc.querySelector(`[data-clm-view="${view}"]`);
			if (direct) {
				direct.click();
				return;
			}
			doc.querySelector('[data-clm-view="more"]').click();
			const moreBtn = [...doc.querySelectorAll('#clm-more-content button')].find((b) => b.textContent.toLowerCase().includes(view));
			moreBtn.click();
		},
		refresh: () => doc.querySelector('#clm-refresh').click(),
	};
}

test('all five Admin self-service modals render inline Try again on load failure, recover on tap, and guard against closed dialogs', async (t) => {
	const cases = [
		{
			name: 'Away dates',
			inMore: 'away-dates',
			route: 'away-dates',
			loadingText: 'Loading your away dates…',
			successPayload: { today: '2030-01-10', latestStart: '2031-01-10', maxLengthDays: 365, noteMaxLength: 200, canAdd: true, periods: [] },
			expectAfterRecovery: 'Add the days you’ll be away so planners avoid giving you new parts then. Any parts you already have stay yours until a planner replaces you.',
		},
		{
			name: 'My territory cards',
			inMore: 'my-territories',
			route: 'my-territories',
			loadingText: 'Loading your territory cards…',
			successPayload: { contractVersion: 1, today: '2030-01-10', groupId: 1, cards: [], requests: [] },
			expectAfterRecovery: 'You do not have any personal territory cards checked out right now.',
		},
		{
			name: 'Family emergency info',
			inMore: 'emergency-info',
			route: 'self-emergency-info',
			loadingText: 'Loading family emergency info…',
			successPayload: { hasFamily: false, canEdit: false, hasRecord: false },
			expectAfterRecovery: 'Your publisher record is not linked to a family yet.',
		},
		{
			name: 'My public talk outlines',
			inMore: 'outlines',
			route: 'my-public-talk-outlines',
			loadingText: 'Loading your outlines…',
			successPayload: { enabled: true, approved: true, outlines: [], selected: [], pending: null },
			expectAfterRecovery: 'No active public talk outlines are available.',
		},
		{
			name: 'My field service report',
			inMore: 'my-report',
			route: 'reports',
			loadingText: 'Loading monthly report form…',
			successPayload: structuredClone(selfReportFixture.overview),
			expectAfterRecovery: 'Your report',
		},
	];

	for (const olderCore of [false, true]) {
		let failRoute = null;
		let holdRoute = null;
		let releaseHeld = null;
		const counts = new Map();
		const admin = await mountAdminShell(t, {
			olderCore,
			routes: async (route) => {
				const entry = cases.find((c) => c.route === route);
				if (!entry) return null;
				counts.set(route, (counts.get(route) || 0) + 1);
				if (failRoute === route) return json({ message: `${entry.name} temporarily unavailable.` }, 503);
				if (holdRoute === route) {
					return new Promise((resolve) => {
						releaseHeld = () => resolve(json(entry.successPayload));
					});
				}
				return json(entry.successPayload);
			},
		});

		for (const c of cases) {
			if (olderCore && c.route !== 'away-dates') continue;
			failRoute = c.route;
			holdRoute = null;
			releaseHeld = null;
			counts.set(c.route, 0);

			if (c.inMore) await admin.openFromMore(c.inMore);
			else buttonNamed(admin.doc, c.button).click();
			await waitFor(() => admin.dialog()?.querySelector('.clm-load-error-alert[role="alert"]') !== null, `${c.name} error alert`);
			const dlg = admin.dialog();
			assert.equal(dlg.querySelector('.clm-load-error-alert[role="alert"]').textContent, `${c.name} temporarily unavailable.`);
			const retryBtn = dlg.querySelector('button[data-clm-retry="1"]');
			assert.equal(retryBtn.textContent, 'Try again');
			assert.equal(retryBtn.disabled, false);
			assert.equal(retryBtn.getAttribute('aria-disabled'), 'false');
			const statusNode = dlg.querySelector('[role="status"]');
			assert.ok(statusNode, `${c.name} mounts persistent role="status" live region`);
			assert.equal(statusNode.getAttribute('aria-live'), 'polite');
			assert.equal(statusNode.getAttribute('aria-atomic'), 'true');
			assert.equal(statusNode.textContent, '');

			// Tap Try again: keeps button focusable with aria-disabled, announces loading text, ignores duplicate tap, recovers on resolve.
			// To do on the Overview reads the reports and notices for itself; those reads have ended first.
			let asked = -1;
			while (asked !== counts.get(c.route)) {
				asked = counts.get(c.route);
				await new Promise((resolve) => setTimeout(resolve, 40));
			}
			failRoute = null;
			holdRoute = c.route;
			retryBtn.focus();
			retryBtn.click();
			assert.equal(retryBtn.disabled, false);
			assert.equal(retryBtn.getAttribute('aria-disabled'), 'true');
			assert.equal(retryBtn.getAttribute('aria-busy'), 'true');
			assert.equal(retryBtn.textContent, 'Trying again…');
			assert.equal(admin.doc.activeElement, retryBtn, `${c.name} keeps focus on retryButton while busy`);
			assert.equal(statusNode.textContent, c.loadingText);
			retryBtn.dispatchEvent(new admin.doc.defaultView.Event('click'));
			await waitFor(() => typeof releaseHeld === 'function', `${c.name} retry request`);
			assert.equal(counts.get(c.route), asked + 1, `${c.name} ignores duplicate click while in flight`);

			releaseHeld();
			await waitFor(() => dlg.textContent.includes(c.expectAfterRecovery), `${c.name} recovery content`);
			assert.equal(dlg.querySelector('.clm-load-error-alert[role="alert"]'), null);
			buttonNamed(dlg, 'Close').click();
			await waitFor(() => admin.dialog() === null, `${c.name} dialog close`);
			if (c.inMore) {
				admin.openOverview();
				await waitFor(() => [...admin.doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('Overview'))?.getAttribute('aria-current') === 'page' && admin.doc.querySelector('#clm-admin-refresh')?.disabled === false, 'return to admin overview');
			}
		}

		// Closed-dialog guard: closing while retry is in flight discards the late response.
		if (!olderCore) {
			failRoute = 'away-dates';
			holdRoute = null;
			releaseHeld = null;
			await admin.openFromMore('away-dates');
			await waitFor(() => admin.dialog()?.querySelector('button[data-clm-retry="1"]') !== null, 'away dates error');
			const retryBtn = admin.dialog().querySelector('button[data-clm-retry="1"]');
			failRoute = null;
			holdRoute = 'away-dates';
			retryBtn.click();
			await waitFor(() => typeof releaseHeld === 'function', 'held away-dates retry');

			const closedOverlay = admin.dialog();
			buttonNamed(closedOverlay, 'Close').click();
			await waitFor(() => admin.dialog() === null, 'dialog closed while retry in flight');
			releaseHeld();
			await new Promise((r) => setTimeout(r, 30));
			assert.equal(admin.dialog(), null, 'late retry response does not reopen or mutate closed dialog');
			assert.equal(closedOverlay.textContent.includes('Add the days you’ll be away'), false, 'late response did not write into detached dialog');
		}
	}
});

test('both Participant async self-service modals render inline Try again, recover on tap, and guard against closed dialogs', async (t) => {
	let failAway = true;
	let holdAway = false;
	let releaseAway = null;
	let awayCalls = 0;

	let failEmergency = true;
	let holdEmergency = false;
	let releaseEmergency = null;
	let emergencyCalls = 0;

	const shell = await mountParticipantShell(t, {
		routes: async (route) => {
			if (route === 'away-dates') {
				awayCalls += 1;
				if (failAway) return json({ message: 'Away dates unavailable.' }, 503);
				if (holdAway) {
					return new Promise((resolve) => {
						releaseAway = () => resolve(json({ today: '2030-01-10', latestStart: '2031-01-10', maxLengthDays: 365, noteMaxLength: 200, canAdd: true, periods: [] }));
					});
				}
				return json({ today: '2030-01-10', latestStart: '2031-01-10', maxLengthDays: 365, noteMaxLength: 200, canAdd: true, periods: [] });
			}
			if (route === 'self-emergency-info') {
				emergencyCalls += 1;
				if (failEmergency) return json({ message: 'Emergency info unavailable.' }, 503);
				if (holdEmergency) {
					return new Promise((resolve) => {
						releaseEmergency = () => resolve(json({ hasFamily: false, canEdit: false, hasRecord: false }));
					});
				}
				return json({ hasFamily: false, canEdit: false, hasRecord: false });
			}
			return null;
		},
	});

	// 1. Participant Away dates modal
	shell.openView('away dates');
	await waitFor(() => shell.dialog()?.querySelector('.clm-load-error-alert[role="alert"]') !== null, 'participant away dates error');
	let dlg = shell.dialog();
	assert.equal(dlg.querySelector('.clm-load-error-alert[role="alert"]').textContent, 'The congregation server could not complete the request. Try again.');
	let retryBtn = dlg.querySelector('button[data-clm-retry="1"]');
	assert.equal(retryBtn.textContent, 'Try again');

	const awayStatus = dlg.querySelector('[role="status"]');
	assert.ok(awayStatus, 'participant away modal mounts persistent role="status"');
	assert.equal(awayStatus.textContent, '');
	failAway = false;
	holdAway = true;
	retryBtn.focus();
	retryBtn.click();
	assert.equal(retryBtn.disabled, false);
	assert.equal(retryBtn.getAttribute('aria-disabled'), 'true');
	assert.equal(shell.doc.activeElement, retryBtn);
	assert.equal(awayStatus.textContent, 'Loading your away dates…');
	await waitFor(() => typeof releaseAway === 'function', 'held participant away retry');
	assert.equal(awayCalls, 2);
	releaseAway();
	await waitFor(() => dlg.textContent.includes('Add the days you’ll be away so planners avoid giving you new parts then. Any parts you already have stay yours until a planner replaces you.'), 'participant away recovery');
	buttonNamed(dlg, 'Close').click();
	await waitFor(() => shell.dialog() === null, 'away modal closed');

	// 2. Participant Emergency modal + stale closed-dialog guard
	shell.openView('emergency info');
	await waitFor(() => shell.dialog()?.querySelector('.clm-load-error-alert[role="alert"]') !== null, 'participant emergency error');
	dlg = shell.dialog();
	assert.equal(dlg.querySelector('.clm-load-error-alert[role="alert"]').textContent, 'The congregation server could not complete the request. Try again.');
	retryBtn = dlg.querySelector('button[data-clm-retry="1"]');

	// Close while retry is in flight -> late response discarded.
	failEmergency = false;
	holdEmergency = true;
	retryBtn.click();
	await waitFor(() => typeof releaseEmergency === 'function', 'held emergency retry');
	assert.equal(emergencyCalls, 2);
	buttonNamed(dlg, 'Close').click();
	await waitFor(() => shell.dialog() === null, 'emergency modal closed');
	releaseEmergency();
	await new Promise((r) => setTimeout(r, 30));
	assert.equal(dlg.textContent.includes('not linked to a family'), false);

	// Re-open and recover cleanly via Try again.
	failEmergency = true;
	holdEmergency = false;
	shell.openView('emergency info');
	await waitFor(() => shell.dialog()?.querySelector('button[data-clm-retry="1"]') !== null, 'emergency error second open');
	dlg = shell.dialog();
	failEmergency = false;
	dlg.querySelector('button[data-clm-retry="1"]').click();
	await waitFor(() => dlg.textContent.includes('Your publisher record is not linked to a family yet.'), 'emergency recovery');
});

test('Settings Notifications card renders inline Try again on getStatus rejection, and both Try again and topbar Refresh retry webPush.getStatus', async (t) => {
	let statusCalls = 0;
	let failStatus = true;

	const shell = await mountParticipantShell(t, {
		pushSupported: true,
		routes: async (route) => {
			if (route === 'web-push/subscription') {
				statusCalls += 1;
				if (failStatus) return json({ message: 'Network offline' }, 503);
				return json({
					vapidPublicKey: 'V'.repeat(87),
					subscribed: false,
					notifyMessages: true,
					notifyAssignments: true,
					notifyInbox: true,
					notifyReports: true,
				});
			}
			return null;
		},
	});
	const assignmentsBefore = shell.assignmentCalls();

	// The first load stays on Overview without rendering hidden Settings or calling getStatus.
	assert.equal(statusCalls, 0, 'first load off Settings does not call getStatus');
	shell.openView('settings');
	await waitFor(() => shell.doc.querySelector('#clm-settings-content [role="alert"]') !== null, 'notifications error card');
	const callsAfterOpen = statusCalls;
	assert.equal(callsAfterOpen, 1);
	const retryBtn = shell.doc.querySelector('#clm-settings-content button[data-clm-retry="1"]');
	assert.equal(retryBtn?.textContent, 'Try again');

	// Topbar Refresh on Settings loads everything again, as on the other views, and the Settings
	// it draws at the end retries getStatus once. The focus stays where the person put it.
	const failedCard = shell.doc.querySelector('#clm-settings-content [role="alert"]');
	const moreNav = shell.doc.querySelector('[data-clm-view="more"]');
	moreNav.focus();
	shell.refresh();
	await waitFor(() => !failedCard.isConnected, 'Settings to be drawn again');
	await waitFor(() => shell.doc.querySelector('#clm-settings-content button[data-clm-retry="1"]') !== null, 'retry button still present after failed Refresh');
	const callsAfterRefresh = statusCalls;
	assert.equal(shell.assignmentCalls(), assignmentsBefore + 1, 'Refresh on Settings loads the assignments again');
	assert.equal(callsAfterRefresh, callsAfterOpen + 1, 'getStatus is retried once');
	assert.equal(shell.doc.activeElement, moreNav, 'the focus did not move');

	// Another view opened before the refresh ends stays as it is, and hidden Settings is not
	// redrawn or checked behind it.
	shell.refresh();
	shell.openView('overview');
	await waitFor(() => !shell.doc.querySelector('#clm-refresh').disabled, 'the refresh to end');
	await new Promise((resolve) => setTimeout(resolve, 50));
	assert.equal(shell.assignmentCalls(), assignmentsBefore + 2);
	assert.equal(statusCalls, callsAfterRefresh, 'refresh finished off Settings does not call getStatus');
	assert.equal(shell.doc.querySelector('#clm-overview-content').hidden, false);
	assert.equal(shell.doc.querySelector('#clm-settings-content').hidden, true);
	shell.openView('settings');
	await waitFor(() => statusCalls === callsAfterRefresh + 1, 'getStatus once Settings is open again');
	await waitFor(() => shell.doc.querySelector('#clm-settings-content button[data-clm-retry="1"]') !== null, 'the error card once Settings is open again');
	const callsBeforeRetry = statusCalls;

	// Inline Try again recovers once getStatus resolves.
	failStatus = false;
	shell.doc.querySelector('#clm-settings-content button[data-clm-retry="1"]').click();
	await waitFor(() => shell.doc.querySelector('#clm-settings-content button[data-clm-push-enable="1"]') !== null, 'notifications recovered via Try again');
	assert.equal(statusCalls, callsBeforeRetry + 1);
	assert.equal(shell.doc.querySelector('#clm-settings-content [role="alert"]'), null);
});

test('Schedule, Shepherding, and embedded own/group report sections render shared inline Try again and recover on tap', async (t) => {
	let failSchedule = true;
	let failShepherding = true;
	let opsCalls = 0;

	const opsSource = `
		export async function renderOpsSection(name, container) {
			globalThis.__clmOpsCalls = (globalThis.__clmOpsCalls || 0) + 1;
			if (globalThis.__clmFailOps) throw new Error(name + ' failed to load.');
			const p = document.createElement('p');
			p.textContent = name + ' loaded ok';
			container.replaceChildren(p);
		}
	`;
	globalThis.__clmFailOps = true;
	globalThis.__clmOpsCalls = 0;
	t.after(() => {
		delete globalThis.__clmFailOps;
		delete globalThis.__clmOpsCalls;
	});

	const shell = await mountParticipantShell(t, {
		opsSource,
		profileExtra: {
			canManageShepherding: true,
			pioneerHours: true,
			groupLeader: {
				groups: [{ id: 1, label: 'Group 1', role: 'overseer' }],
				canReadReports: true,
				canEnterMissingReports: false,
			},
		},
		routes: async (route) => {
			if (route === 'schedule') {
				if (failSchedule) return json({ message: 'Schedule offline' }, 503);
				return json({
					contractVersion: 1,
					generatedAt: '2030-01-10T08:30:00+02:00',
					timezone: 'Africa/Johannesburg',
					from: '2030-01-01',
					to: '2030-04-30',
					today: '2030-01-10',
					weekStart: '2030-01-07',
					weekEnd: '2030-01-13',
					revision: 'c'.repeat(64),
					weeks: [],
				});
			}
			if (route === 'shepherding-calls') {
				if (failShepherding) return json({ message: 'Shepherding offline' }, 503);
				return json(structuredClone(shepFixture.bundle));
			}
			return null;
		},
	});

	// 1. Schedule tab retry
	shell.openView('schedule');
	await waitFor(() => shell.doc.querySelector('#clm-schedule-content button[data-clm-retry="1"]') !== null, 'schedule inline retry');
	failSchedule = false;
	shell.doc.querySelector('#clm-schedule-content button[data-clm-retry="1"]').click();
	await waitFor(() => shell.doc.querySelector('#clm-schedule-content button[data-clm-retry="1"]') === null, 'schedule recovered');

	// 2. Shepherding tab retry
	shell.openView('shepherding');
	await waitFor(() => shell.doc.querySelector('#clm-shepherding-content button[data-clm-retry="1"]') !== null, 'shepherding inline retry');
	failShepherding = false;
	shell.doc.querySelector('#clm-shepherding-content button[data-clm-retry="1"]').click();
	await waitFor(() => shell.doc.querySelector('#clm-shepherding-content button[data-clm-retry="1"]') === null, 'shepherding recovered');

	// 3. Embedded Group reports + Pioneer hours own section retry
	shell.openView('report');
	await waitFor(() => shell.doc.querySelector('.clm-group-reports button[data-clm-retry="1"]') !== null, 'group reports inline retry');
	globalThis.__clmFailOps = false;
	const groupRetryBtn = shell.doc.querySelector('.clm-group-reports button[data-clm-retry="1"]');
	groupRetryBtn.focus();
	groupRetryBtn.click();
	await waitFor(() => shell.doc.querySelector('.clm-group-reports')?.textContent.includes('field-service loaded ok'), 'group reports recovered');
	assert.notEqual(shell.doc.activeElement, shell.doc.body, 'group reports retry restores focus instead of dropping to body');
	assert.ok(shell.doc.querySelector('.clm-group-reports')?.contains(shell.doc.activeElement), 'focus lands inside recovered group reports container');

	globalThis.__clmFailOps = true;
	shell.doc.querySelector('[data-clm-own-section="pioneer-hours"]').click();
	await waitFor(() => shell.doc.querySelector('.clm-own-section button[data-clm-retry="1"]') !== null, 'pioneer hours inline retry');
	opsCalls = globalThis.__clmOpsCalls;
	globalThis.__clmFailOps = false;
	const ownRetryBtn = shell.doc.querySelector('.clm-own-section button[data-clm-retry="1"]');
	ownRetryBtn.focus();
	ownRetryBtn.click();
	await waitFor(() => shell.doc.querySelector('.clm-own-section')?.textContent.includes('pioneer-hours loaded ok'), 'pioneer hours recovered');
	assert.ok(globalThis.__clmOpsCalls > opsCalls);
	assert.notEqual(shell.doc.activeElement, shell.doc.body, 'own section retry restores focus instead of dropping to body');
	assert.ok(shell.doc.querySelector('.clm-own-section-body')?.contains(shell.doc.activeElement), 'focus lands inside recovered own section container');
});

test('Participant drawReportView and Admin mountOwnSection restore focus after retry instead of dropping to document.body', async (t) => {
	// 1. Participant drawReportView: failed retry keeps focus on retryButton; successful retry focuses loaded heading.
	let failReports = true;
	const shell = await mountParticipantShell(t, {
		routes: async (route) => {
			if (route === 'reports') {
				if (failReports) return json({ message: 'Reports offline' }, 503);
				return json(structuredClone(selfReportFixture.overview));
			}
			return null;
		},
	});

	shell.openView('report');
	await waitFor(() => shell.doc.querySelector('#clm-report-content button[data-clm-retry="1"]') !== null, 'report error card');
	const firstRetry = shell.doc.querySelector('#clm-report-content button[data-clm-retry="1"]');
	firstRetry.focus();
	firstRetry.click();
	// The first button stays, and ignores a click, until the second error is drawn.
	const shownRetry = () => shell.doc.querySelector('#clm-report-content button[data-clm-retry="1"]');
	await waitFor(() => shownRetry() !== null && shownRetry() !== firstRetry && shownRetry().getAttribute('aria-disabled') === 'false', 'second report failure');
	const secondRetry = shownRetry();
	assert.notEqual(shell.doc.activeElement, shell.doc.body, 'failed report retry does not drop focus to body');
	assert.ok(
		shell.doc.activeElement === secondRetry || shell.doc.activeElement?.getAttribute?.('role') === 'alert',
		'failed report retry keeps focus on retry button or moves to error alert'
	);

	failReports = false;
	secondRetry.focus();
	secondRetry.click();
	await waitFor(() => shell.doc.querySelector('#clm-report-content button[data-clm-retry="1"]') === null, 'report retry recovery');
	assert.notEqual(shell.doc.activeElement, shell.doc.body, 'successful report retry restores focus instead of dropping to body');
	assert.ok(
		shell.doc.querySelector('#clm-report-content')?.contains(shell.doc.activeElement)
		|| shell.doc.activeElement === shell.doc.querySelector('#clm-participant-title'),
		'focus lands on loaded report heading or view title'
	);

	// 2. Admin mountOwnSection: successful retry focuses loaded section heading or container.
	const opsSource = `
		export async function renderOpsSection(name, container) {
			if (globalThis.__clmFailAdminOwn) throw new Error(name + ' unavailable.');
			const heading = document.createElement('h2');
			heading.textContent = 'Pioneer hours loaded';
			container.replaceChildren(heading);
		}
	`;
	globalThis.__clmFailAdminOwn = true;
	t.after(() => {
		delete globalThis.__clmFailAdminOwn;
	});

	const admin = await mountAdminShell(t, {
		opsSource,
		profileExtra: { pioneerHours: true },
	});
	await admin.openFromMore('pioneer-hours');
	await waitFor(() => admin.doc.querySelector('.clm-own-section-body button[data-clm-retry="1"]') !== null, 'admin own section error');
	const adminRetry = admin.doc.querySelector('.clm-own-section-body button[data-clm-retry="1"]');
	const adminStatus = admin.doc.querySelector('.clm-own-section-body [role="status"]');
	assert.ok(adminStatus, 'admin own section mounts persistent role="status"');
	assert.equal(adminStatus.textContent, '');
	globalThis.__clmFailAdminOwn = false;
	adminRetry.focus();
	adminRetry.click();
	await waitFor(() => admin.doc.querySelector('.clm-own-section-body h2')?.textContent === 'Pioneer hours loaded', 'admin own section recovery');
	assert.notEqual(admin.doc.activeElement, admin.doc.body, 'admin own section retry restores focus instead of dropping to body');
	assert.equal(admin.doc.activeElement, admin.doc.querySelector('.clm-own-section-body h2'), 'focus lands on loaded admin own section heading');
});

test('Attendance section renders shared inline Try again on load failure and recovers on tap', async (t) => {
	const opsSource = `
		export async function renderOpsSection(name, container) {
			globalThis.__clmAttendanceOpsCalls = (globalThis.__clmAttendanceOpsCalls || 0) + 1;
			if (globalThis.__clmFailAttendanceOps) throw new Error(name + ' failed to load.');
			const p = document.createElement('p');
			p.textContent = name + ' loaded ok';
			container.replaceChildren(p);
		}
	`;
	globalThis.__clmFailAttendanceOps = true;
	globalThis.__clmAttendanceOpsCalls = 0;
	t.after(() => {
		delete globalThis.__clmFailAttendanceOps;
		delete globalThis.__clmAttendanceOpsCalls;
	});

	const shell = await mountParticipantShell(t, {
		opsSource,
		profileExtra: {
			canViewAttendance: true,
			canEditAttendance: true,
		},
	});

	shell.doc.querySelector('#clm-more-nav').click();
	await waitFor(() => shell.doc.querySelector('[data-clm-more-target="attendance"]') !== null, 'attendance row under More');
	shell.doc.querySelector('[data-clm-more-target="attendance"]').click();

	await waitFor(() => shell.doc.querySelector('#clm-attendance-content button[data-clm-retry="1"]') !== null, 'attendance inline retry');
	const alert = shell.doc.querySelector('#clm-attendance-content [role="alert"]');
	assert.ok(alert, 'attendance load failure renders an alert');
	assert.match(alert.textContent, /attendance failed to load\./);

	const callsBeforeRetry = globalThis.__clmAttendanceOpsCalls;
	globalThis.__clmFailAttendanceOps = false;
	shell.doc.querySelector('#clm-attendance-content button[data-clm-retry="1"]').click();

	await waitFor(() => shell.doc.querySelector('#clm-attendance-content')?.textContent.includes('attendance loaded ok'), 'attendance recovered');
	assert.ok(globalThis.__clmAttendanceOpsCalls > callsBeforeRetry, 'retry invokes renderOpsSection again');
	assert.equal(shell.doc.querySelector('#clm-attendance-content button[data-clm-retry="1"]'), null);
	assert.equal(shell.doc.querySelector('#clm-attendance-content [role="alert"]'), null);
});
