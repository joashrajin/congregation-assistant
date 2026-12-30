// Node-native JSDOM tests for the last review round of #450: Territory kept for the downloaded
// maps after a start without a connection (servant answer before a Refresh, the saved map's banner,
// and a scope error that must not delete the maps while the servant answer is unknown).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const scheduleFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-schedule-v2.json', import.meta.url),
	'utf8'
));

const origin = 'https://example.test';
const deviceId = 'admin-device-review-w1';

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function refusal(status, code, message) {
	return json({ code, message, data: { status } }, status);
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

const tick = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));

async function loadModules(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-review-territory-'));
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
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const body = options.body ? JSON.parse(String(options.body)) : null;
			const call = { route, method: options.method || 'GET', query: Object.fromEntries(parsed.searchParams.entries()), body };
			calls.push(call);
			return fetchHandler(call);
		},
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
	t.after(() => {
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

const servantFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-territory-servant-v1.json', import.meta.url), 'utf8'));
const SAVED_MAP = {
	detail: { ...structuredClone(servantFixture.card), number: '1' },
	savedAt: Date.now() - 1000,
};

async function mountKept(t, net, { refresh = true, scopes = ['schedule:read', 'assignments:self'] } = {}) {
	const pruned = [];
	const store = offlineStore({
		snapshots: {
			participant: { deviceId, mode: 'admin', scopes, wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false, participant: null },
		},
		maps: [SAVED_MAP],
	});
	const maps = [SAVED_MAP];
	store.listMaps = async () => maps;
	store.pruneForScopes = async (_scopes, keepMaps) => { pruned.push(keepMaps); if (keepMaps === false) maps.length = 0; };
	store.loadMap = async () => ({ detail: SAVED_MAP.detail, savedAt: SAVED_MAP.savedAt, jpegBytes: new Uint8Array([1, 2, 3]) });
	const harness = await mountShell(t, {
		scopes,
		offline: store,
		fetchHandler: async ({ route }) => {
			if (!net.online) throw new TypeError('Load failed');
			if (route === 'me') return meAnswer(net.meScopes || scopes, { wpRole: 'clm_secretary', wpRoleLabel: 'Secretary' });
			if (route === 'territory-servant') {
				if (net.servant === 'fails') return refusal(503, 'clm_unavailable', 'WordPress is busy.');
				if (net.servant === 'servant') return json(structuredClone(servantFixture.servant));
				if (net.servant === 'scope') return refusal(403, 'clm_mobile_scope_forbidden', 'This device is not allowed to perform that action.');
				return refusal(403, 'clm_territory_servant_required', 'Only a territory servant can do this.');
			}
			if (route === 'territory-cards') return refusal(403, 'clm_mobile_scope_forbidden', 'This device is not allowed to perform that action.');
			if (route === 'schedule') return json(liveSchedule());
			if (route === 'assignments') return net.assignments403 ? refusal(403, 'clm_mobile_scope_forbidden', 'no') : json(overviewAnswer());
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'e'.repeat(64) });
			return json({ message: `Unhandled ${route}` }, 404);
		},
	});
	await waitFor(() => harness.navLabels().length > 0, 'the offline start');
	assert.ok(harness.navLabels().includes('Maps'));
	net.online = true;
	if (!refresh) return { harness, pruned };
	const said = harness.messages.length;
	harness.refresh.click();
	await waitFor(() => harness.messages.slice(said).some((entry) => entry.text.startsWith('Overview updated.')), 'refresh');
	await tick();
	return { harness, pruned };
}

test('Territory: a servant answer that arrives before the first Refresh opens the servant tools, not the saved maps', async (t) => {
	const net = { online: false, servant: 'fails' };
	const { harness } = await mountKept(t, net, { refresh: false });
	net.servant = 'servant';
	harness.clickNav('Maps');
	await waitFor(() => harness.lastMessage()?.text === 'Territory cards updated.' || harness.lastMessage()?.text?.startsWith('Showing'), 'territory');
	assert.equal(harness.lastMessage().text, 'Territory cards updated.');
	assert.equal(harness.content.textContent.includes('Downloaded territory cards'), false, 'WordPress said this is a territory servant, yet the saved maps are shown');
});

test('Territory: a saved map opened while only the servant check failed says "Showing saved copy", as its list does', async (t) => {
	const net = { online: false, servant: 'fails' };
	const { harness } = await mountKept(t, net);
	harness.clickNav('Maps');
	await waitFor(() => harness.content.textContent.includes('Downloaded territory cards'), 'maps');
	assert.match(harness.content.querySelector('.clm-offline-banner').textContent, /^Showing saved copy/);
	harness.contentButton('Open saved map').click();
	await waitFor(() => harness.content.textContent.includes('Back to territory cards'), 'detail');
	const banner = harness.content.querySelector('.clm-offline-banner')?.textContent ?? '';
	assert.match(banner, /^Showing saved copy/);
	assert.equal(banner.includes('Offline'), false);
});

test('Territory: a scope error before the first Refresh keeps the downloaded maps while the servant answer is unknown', async (t) => {
	const net = { online: false, servant: 'fails', assignments403: false };
	const { harness, pruned } = await mountKept(t, net, { refresh: false });
	net.assignments403 = true;
	harness.clickNav('Overview');
	await waitFor(() => pruned.length > 0, 'prune');
	await tick(50);
	assert.deepEqual(pruned, [true]);
	net.online = false;
	harness.clickNav('Maps');
	await waitFor(() => harness.content.textContent.includes('Downloaded territory cards'), 'maps still there');
});
