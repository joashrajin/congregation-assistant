// Territory reload parallelism: independent REST reads go out together in one round trip,
// while error priority, offline saved-map fallback, scope checks, servant removal, and
// stale-response guards behave as before.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const servantFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-territory-servant-v1.json', import.meta.url),
	'utf8'
));

const origin = 'https://example.test';
const deviceId = 'admin-territory-parallel-device';

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function deferred() {
	let resolve;
	let reject;
	const promise = new Promise((res, rej) => {
		resolve = res;
		reject = rej;
	});
	return { promise, resolve, reject };
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function sampleMePayload({ scopes, wpRole = 'clm_group_overseer' }) {
	return {
		deviceId,
		mode: 'admin',
		scopes,
		participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
		wpRole,
		wpRoleLabel: null,
		isAdministrator: false,
	};
}

function samplePortfolioPayload(locality = 'Hollybank') {
	return {
		...structuredClone(servantFixture.servant.portfolio),
		accessMode: 'allocated',
		cards: [
			{
				...structuredClone(servantFixture.servant.portfolio.cards[0]),
				locality,
			},
		],
	};
}

function sampleServantPayload(locality = 'Hollybank') {
	const payload = structuredClone(servantFixture.servant);
	payload.portfolio.cards[0].locality = locality;
	return payload;
}

function sampleRequestsPayload() {
	return {
		groups: [{ id: 1, label: 'Group 1' }],
		requests: [],
	};
}

function offlineStore({ maps = [] } = {}) {
	const saved = new Map();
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

function createAdminDom() {
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell" data-rest-root="${origin}/wp-json/clm-mobile/v1/" data-app-url="${origin}/clm/app/" data-app-version="0.1.329">
		<header class="clm-app-header"><h1>My assignments</h1></header>
		<p id="clm-app-message" role="status"></p>
		<section id="clm-pairing-panel" hidden><form id="clm-pairing-form"><input id="clm-pairing-code" /></form></section>
		<section id="clm-connection-recovery" hidden><button id="clm-reset-unusable-connection" type="button">Reset</button></section>
		<section id="clm-connected-panel" hidden><div id="clm-overview-content"></div><button id="clm-disconnect" type="button">Disconnect</button></section>
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" class="clm-topbar-back" type="button" hidden><span>More</span></button>
				<div class="clm-topbar-heading">
					<h1 id="clm-admin-title" class="clm-topbar-title">Congregation Assistant</h1>
					<p id="clm-admin-status" class="clm-topbar-sub"></p>
				</div>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" class="clm-topbar-refresh" type="button">Refresh section</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden>
				<button id="clm-admin-disconnect" type="button">Disconnect this device</button>
			</section>
			<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.matchMedia = (query) => ({ matches: query === '(display-mode: standalone)', addEventListener() {}, removeEventListener() {} });
	return dom;
}

async function createTempAdminDir(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-territory-parallel-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return directory;
}

async function mountShell(t, answer, { scopes, offline = null } = {}) {
	const directory = await createTempAdminDir(t);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const dom = createAdminDom();
	const requests = [];
	const inFlight = new Set();
	const flight = { now: 0, most: 0 };
	const messages = [];
	const open = countRequests(t);

	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Element: dom.window.Element,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		navigator: { standalone: true },
		fetch: open.counted(async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const entry = { route, method: options.method || 'GET' };
			requests.push(entry);
			inFlight.add(entry);
			flight.now += 1;
			flight.most = Math.max(flight.most, flight.now);
			try {
				const reply = await answer(route, { method: entry.method });
				if (reply) return reply;
				if (route === 'overview/admin' || route === 'hall-duties' || route === 'inbox') {
					return json({ code: 'rest_no_route', message: 'No route.' }, 404);
				}
				if (route === 'schedule') return json({ code: 'unavailable', message: 'Not in this test.' }, 503);
				throw new Error(`Unexpected request: ${route}`);
			} finally {
				inFlight.delete(entry);
				flight.now -= 1;
			}
		}),
	};

	const previous = new Map();
	for (const [key, value] of Object.entries(globals)) {
		previous.set(key, Object.getOwnPropertyDescriptor(globalThis, key));
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}

	let shell = null;
	t.after(async () => {
		try {
			shell?.unmount();
			await open.ended();
		} finally {
			for (const [key, descriptor] of previous.entries()) {
				if (descriptor) Object.defineProperty(globalThis, key, descriptor);
				else delete globalThis[key];
			}
			dom.window.close();
		}
	});

	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	let session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};

	shell = await admin.mountAdminShell({
		root: dom.window.document.querySelector('.clm-participant-shell'),
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.329',
		helpers: { showMessage: (text) => messages.push(text), ...(offline ? { offline } : {}) },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
	});

	return {
		shell,
		requests,
		messages,
		flight,
		inFlightRoutes: () => [...inFlight].map((entry) => entry.route),
		resetStats: () => {
			requests.length = 0;
			flight.most = flight.now;
		},
		routes: () => requests.map((entry) => entry.route),
		count: (route) => requests.filter((entry) => entry.route === route).length,
		tabs: () => [...dom.window.document.querySelectorAll('#clm-admin-nav button')].map((button) => button.textContent),
		content: () => dom.window.document.querySelector('#clm-admin-content').textContent,
		ended: () => open.ended(),
	};
}

test('non-servant reloadTerritory sends territory-servant, territory-cards, and territory-requests concurrently in one round trip', async (t) => {
	const scopes = ['schedule:read', 'territories:cards:read', 'territories:request'];
	let gate = null;
	const mounted = await mountShell(t, async (route) => {
		if (route === 'me') return json(sampleMePayload({ scopes }));
		if (route === 'territory-servant') {
			if (gate) await gate.promise;
			return json(servantFixture.notServant);
		}
		if (route === 'territory-cards') {
			if (gate) await gate.promise;
			return json(samplePortfolioPayload('Westbrook'));
		}
		if (route === 'territory-requests') {
			if (gate) await gate.promise;
			return json(sampleRequestsPayload());
		}
		return null;
	}, { scopes });

	await mounted.ended();
	mounted.resetStats();

	gate = deferred();
	const opened = mounted.shell.showTab('territory');

	await waitFor(
		() => mounted.inFlightRoutes().length === 3,
		'all three Territory reads in flight before any resolves'
	);
	assert.deepEqual(
		mounted.inFlightRoutes().sort(),
		['territory-cards', 'territory-requests', 'territory-servant']
	);
	assert.equal(mounted.flight.most, 3, 'stays within the 3-request mobile edge budget');

	gate.resolve();
	await opened;
	await waitFor(() => mounted.content().includes('Westbrook'), 'rendered Territory portfolio');
	assert.equal(mounted.count('territory-servant'), 1);
	assert.equal(mounted.count('territory-cards'), 1);
	assert.equal(mounted.count('territory-requests'), 1);
	assert.ok(mounted.content().includes('Request a territory card'));
});

test('servant reloadTerritory sends territory-servant and territory-requests concurrently without requesting territory-cards', async (t) => {
	const scopes = ['schedule:read', 'territories:cards:read', 'territories:request'];
	let gate = null;
	const mounted = await mountShell(t, async (route) => {
		if (route === 'me') return json(sampleMePayload({ scopes }));
		if (route === 'territory-servant') {
			if (gate) await gate.promise;
			return json(sampleServantPayload('Knoll'));
		}
		if (route === 'territory-requests') {
			if (gate) await gate.promise;
			return json(sampleRequestsPayload());
		}
		return null;
	}, { scopes });

	await mounted.ended();
	mounted.resetStats();

	gate = deferred();
	const opened = mounted.shell.showTab('territory');

	await waitFor(
		() => mounted.inFlightRoutes().length === 2,
		'both servant Territory reads in flight before either resolves'
	);
	assert.deepEqual(
		mounted.inFlightRoutes().sort(),
		['territory-requests', 'territory-servant']
	);
	assert.equal(mounted.flight.most, 2);
	assert.equal(mounted.count('territory-cards'), 0, 'servant mode must not request territory-cards');

	gate.resolve();
	await opened;
	await waitFor(() => mounted.content().includes('All territory cards'), 'rendered servant list');
	assert.ok(mounted.content().includes('Knoll'));
	assert.equal(mounted.count('territory-servant'), 1);
	assert.equal(mounted.count('territory-requests'), 1);
	assert.equal(mounted.count('territory-cards'), 0);
});

test('offline saved-map fallback without territories:cards:read never requests territory-cards', async (t) => {
	const scopes = ['schedule:read'];
	const savedMaps = [
		{
			savedAt: Date.now() - 60_000,
			detail: {
				territoryId: 'terr-offline-1',
				number: '12',
				locality: 'Offline Glen',
				responsibleLabel: 'Group 1',
				territoryType: 'house_to_house',
				mapCard: null,
			},
		},
	];
	let online = false;
	const store = offlineStore({ maps: savedMaps });
	await store.saveSnapshot('participant', sampleMePayload({ scopes, wpRole: 'clm_secretary' }));

	const mounted = await mountShell(t, async (route) => {
		if (!online) throw new TypeError('Load failed');
		if (route === 'me') return json(sampleMePayload({ scopes, wpRole: 'clm_secretary' }));
		if (route === 'territory-servant') return json({ code: 'internal_error', message: 'Temporarily down.' }, 503);
		return null;
	}, { scopes, offline: store });

	await mounted.ended();
	assert.ok(mounted.tabs().includes('Maps'), 'saved maps keep the Maps tab available');
	mounted.resetStats();

	online = true;
	await mounted.shell.showTab('territory');
	await waitFor(() => mounted.content().includes('Downloaded territory cards'), 'offline fallback portfolio');
	assert.ok(mounted.content().includes('Offline Glen'));
	assert.equal(mounted.count('territory-servant'), 1);
	assert.equal(mounted.count('territory-cards'), 0, 'must never request territory-cards without scope');
	assert.equal(mounted.count('territory-requests'), 0, 'must never request territory-requests without scope');
});

test('territory_servant_required 403 in servant mode ends servant mode without unhandled rejections', async (t) => {
	const scopes = ['schedule:read', 'territories:request'];
	const unhandled = [];
	const onUnhandled = (reason) => unhandled.push(reason);
	process.on('unhandledRejection', onUnhandled);
	t.after(() => process.off('unhandledRejection', onUnhandled));

	let servantRevoked = false;
	const slowRequests = deferred();
	const mounted = await mountShell(t, async (route) => {
		if (route === 'me') return json(sampleMePayload({ scopes, wpRole: 'clm_secretary' }));
		if (route === 'territory-servant') {
			if (servantRevoked) {
				return json({ code: 'territory_servant_required', message: 'No longer a territory servant.' }, 403);
			}
			return json(sampleServantPayload());
		}
		if (route === 'territory-requests') {
			await slowRequests.promise;
			return json({ code: 'internal_error', message: 'Later failure.' }, 500);
		}
		return null;
	}, { scopes });

	await mounted.ended();
	assert.ok(mounted.tabs().includes('Maps'));
	mounted.resetStats();

	servantRevoked = true;
	await mounted.shell.showTab('territory');
	await waitFor(() => !mounted.tabs().includes('Maps'), 'Maps tab removed after servant removal');

	slowRequests.resolve();
	await mounted.ended();
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.deepEqual(unhandled, [], 'discarded territory-requests failure must not trigger unhandledRejection');
});

test('non-servant reloadTerritory propagates isScopeError from territory-requests and keeps territory-cards error priority', async (t) => {
	const scopes = ['schedule:read', 'territories:cards:read', 'territories:request'];
	const unhandled = [];
	const onUnhandled = (reason) => unhandled.push(reason);
	process.on('unhandledRejection', onUnhandled);
	t.after(() => process.off('unhandledRejection', onUnhandled));

	let cardsFail = true;
	let meCalls = 0;
	const mounted = await mountShell(t, async (route) => {
		if (route === 'me') {
			meCalls += 1;
			return json(sampleMePayload({ scopes }));
		}
		if (route === 'territory-servant') return json(servantFixture.notServant);
		if (route === 'territory-cards') {
			if (cardsFail) return json({ code: 'internal_error', message: 'Cards backend failed.' }, 500);
			return json(samplePortfolioPayload('Birch'));
		}
		if (route === 'territory-requests') {
			return json({ code: 'clm_scope_required', message: 'Request scope revoked.' }, 403);
		}
		return null;
	}, { scopes });

	await mounted.ended();
	const meCallsAfterBoot = meCalls;

	// First: both territory-cards (500) and territory-requests (403 scope error) fail.
	// territory-cards error must take priority (no handleScopeError / no GET me refresh).
	await mounted.shell.showTab('territory');
	await waitFor(() => mounted.messages.includes('Cards backend failed.'), 'cards error shown');
	assert.equal(meCalls, meCallsAfterBoot, 'cards failure takes priority over requests scope error');

	// Second: territory-cards succeeds, territory-requests fails with 403 scope error.
	// isScopeError must propagate to handleScopeError (which re-syncs GET me).
	cardsFail = false;
	await mounted.shell.showTab('territory');
	await waitFor(() => meCalls > meCallsAfterBoot, 'handleScopeError re-synced scopes via GET me');
	await mounted.ended();
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.deepEqual(unhandled, []);
});

test('servantAnswerIsOld prevents an older slower territory-servant response from overwriting a newer servant reload', async (t) => {
	const scopes = ['schedule:read', 'territories:request'];
	let servantCalls = 0;
	const firstReloadServant = deferred();
	const mounted = await mountShell(t, async (route) => {
		if (route === 'me') return json(sampleMePayload({ scopes, wpRole: 'clm_secretary' }));
		if (route === 'territory-servant') {
			servantCalls += 1;
			if (servantCalls === 1) return json(sampleServantPayload('Initial Boot'));
			if (servantCalls === 2) {
				await firstReloadServant.promise;
				return json(sampleServantPayload('Stale Reload'));
			}
			return json(sampleServantPayload('Fresh Reload'));
		}
		if (route === 'territory-requests') return json(sampleRequestsPayload());
		return null;
	}, { scopes });

	await mounted.ended();
	assert.equal(servantCalls, 1);

	// Start reload #1 (slow GET territory-servant).
	const firstReload = mounted.shell.showTab('territory');
	await waitFor(() => servantCalls === 2, 'first Territory reload in flight');

	// Start reload #2 while reload #1 is still waiting; reload #2 resolves immediately with Fresh Reload.
	await mounted.shell.showTab('territory');
	await waitFor(() => mounted.content().includes('Fresh Reload'), 'newer servant reload rendered');

	// Now let reload #1's older response arrive.
	firstReloadServant.resolve();
	await firstReload;
	await mounted.ended();

	assert.ok(mounted.content().includes('Fresh Reload'), 'newer servant state must remain rendered');
	assert.equal(mounted.content().includes('Stale Reload'), false, 'older servant response must not overwrite newer state');
});

test('a failed read asks again when an earlier read turned servant mode on meanwhile', async (t) => {
	const scopes = ['schedule:read', 'territories:cards:read'];
	let servantCalls = 0;
	const earlier = deferred();
	const later = deferred();
	const mounted = await mountShell(t, async (route) => {
		if (route === 'me') return json(sampleMePayload({ scopes }));
		if (route === 'territory-servant') {
			servantCalls += 1;
			if (servantCalls === 1) return json(servantFixture.notServant);
			if (servantCalls === 2) {
				await earlier.promise;
				return json(sampleServantPayload('Earlier'));
			}
			if (servantCalls === 3) {
				await later.promise;
				return json({ code: 'internal_error', message: 'Temporarily down.' }, 503);
			}
			return json(sampleServantPayload('Asked Again'));
		}
		if (route === 'territory-cards') return json(samplePortfolioPayload('Own Group'));
		return null;
	}, { scopes });
	await mounted.ended();

	const first = mounted.shell.showTab('territory');
	await waitFor(() => servantCalls === 2, 'the earlier reload in flight');
	const second = mounted.shell.showTab('territory');
	await waitFor(() => servantCalls === 3, 'the later reload in flight');
	earlier.resolve();
	await first;
	later.resolve();
	await second;
	await mounted.ended();

	assert.equal(servantCalls, 4, 'the failed read is not used as the answer');
	assert.ok(mounted.content().includes('Asked Again'));
	assert.equal(mounted.messages.includes('Temporarily down.'), false);
});
