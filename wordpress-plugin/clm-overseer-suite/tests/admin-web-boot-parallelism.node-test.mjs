// The administrator start: its three reads go out together, and their answers, refusals
// and failures are still handled as when they were sent one after another.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { opsSectionsForScopes as opsModuleSectionsForScopes } from '../assets/admin-web-ops.mjs';
import { PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE } from '../assets/participant-web-core-v1.mjs';
import { countRequests } from './support/open-requests.mjs';

const privacyFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-privacy-notice-v1.json', import.meta.url),
	'utf8'
));
const territoryServantFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-territory-servant-v1.json', import.meta.url),
	'utf8'
));

const origin = 'https://example.test';
const deviceId = 'admin-boot-parallel-device';
const ALL_OPS_SCOPES = [
	'schedule:read',
	'assignments:self',
	'public-talks:candidates',
	'public-talks:swap',
	'field-service:read',
	'attendance:read',
	'attendance:write',
	'territories:cards:read',
	'participants:read',
	'participants:write',
	'emergency:read',
];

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

function sampleOverviewPayload(title = 'Midweek Bible Reading') {
	return {
		from: '2030-01-01',
		to: '2030-04-30',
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
			items: [
				{
					id: 'meeting:one:reader',
					occurrenceDate: '2030-01-10',
					type: 'meeting_part',
					title,
					role: 'reader',
					roleLabel: 'Reader',
					status: 'active',
					contextLabel: null,
					previousDate: null,
					rescheduled: false,
					circuitVisit: false,
					bucket: 'today',
					revision: 'a'.repeat(64),
				},
			],
		},
	};
}

function sampleMePayload({ scopes = ALL_OPS_SCOPES, privacyNotice = undefined } = {}) {
	return {
		deviceId,
		mode: 'admin',
		scopes,
		participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
		wpRole: 'clm_coordinator',
		wpRoleLabel: null,
		isAdministrator: false,
		...(privacyNotice === undefined ? {} : { privacyNotice }),
	};
}

function createAdminDom(hash = '') {
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell" data-rest-root="${origin}/wp-json/clm-mobile/v1/" data-app-url="${origin}/clm/app/" data-app-version="0.1.268">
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
	</main>`, { url: `${origin}/clm/app/${hash}` });
	dom.window.scrollTo = () => {};
	dom.window.matchMedia = (query) => ({ matches: query === '(display-mode: standalone)', addEventListener() {}, removeEventListener() {} });
	return dom;
}

/** Puts the browser's globals in, and away again once the page of [open] has nothing under way. */
function installGlobals(t, dom, open, extra = {}) {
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
		...extra,
	};
	const previous = new Map();
	for (const [key, value] of Object.entries(globals)) {
		previous.set(key, Object.getOwnPropertyDescriptor(globalThis, key));
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	t.after(async () => {
		try {
			// Its last reads would otherwise reach the next test's WordPress.
			await open.ended();
		} finally {
			for (const [key, descriptor] of previous.entries()) {
				if (descriptor) Object.defineProperty(globalThis, key, descriptor);
				else delete globalThis[key];
			}
			dom.window.close();
		}
	});
}

async function createTempAdminDir(t, { opsStub = null } = {}) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-boot-parallel-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	const ops = opsStub === null
		? copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops'))
		: writeFile(join(directory, 'admin-ops'), opsStub, 'utf8');
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
		ops,
	]);
	return directory;
}

/**
 * The shell, mounted against `answer(route, { token, method })`, which returns a Response
 * (or a promise of one). `handover` replaces parts of the handover.
 */
async function mount(t, answer, { scopes = ALL_OPS_SCOPES, opsStub = null, handover = {}, hash = '' } = {}) {
	const directory = await createTempAdminDir(t, { opsStub });
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const dom = createAdminDom(hash);
	const requests = [];
	const flight = { now: 0, most: 0 };
	const open = countRequests(t);
	installGlobals(t, dom, open, {
		fetch: open.counted(async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const token = String(options.headers?.Authorization || '').replace('Bearer ', '');
			requests.push({ route, token });
			flight.now += 1;
			flight.most = Math.max(flight.most, flight.now);
			try {
				return await answer(route, { token, method: options.method || 'GET' });
			} finally {
				flight.now -= 1;
			}
		}),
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
	const mounted = admin.mountAdminShell({
		root: dom.window.document.querySelector('.clm-participant-shell'),
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.289',
		helpers: { showMessage: () => {} },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		...handover,
	});
	mounted.catch(() => {});
	return {
		admin,
		mounted,
		requests,
		flight,
		ended: () => open.ended(),
		doc: dom.window.document,
		routes: () => requests.map((request) => request.route),
		count: (route) => requests.filter((request) => request.route === route).length,
		content: () => dom.window.document.querySelector('#clm-admin-content').textContent,
	};
}

function usual(route, title) {
	if (route === 'me') return json(sampleMePayload());
	if (route === 'territory-servant') return json({ isTerritoryServant: false });
	if (route === 'assignments') return json(sampleOverviewPayload(title));
	if (route === 'inbox') return json({ items: [], unreadCount: 0 });
	throw new Error(`Unexpected request: ${route}`);
}

test('opsSectionsForScopes() matches admin-web-ops.mjs for every set of scopes', async (t) => {
	const directory = await createTempAdminDir(t);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const names = ['field-service:read', 'participants:read', 'emergency:read', 'attendance:read', 'public-talks:candidates', 'unknown:scope'];
	const cases = [undefined, null, 'field-service:read'];
	for (let mask = 0; mask < 2 ** names.length; mask += 1) {
		cases.push(names.filter((_, index) => mask & (1 << index)));
	}
	// Attendance also opens on WordPress's word, for an elder, a hall attendant or a sound operator.
	const profiles = [undefined, null, {}, { canViewAttendance: true }, { attendanceEntry: { from: '2026-11-02', to: '2026-11-15' } }];
	for (const scopes of cases) {
		for (const profile of profiles) {
			assert.deepEqual(admin.opsSectionsForScopes(scopes, profile), opsModuleSectionsForScopes(scopes, profile), JSON.stringify([scopes, profile]));
		}
	}
	assert.deepEqual(admin.opsSectionsForScopes(['schedule:read'], profiles[4]), ['attendance']);
	assert.deepEqual(admin.opsSectionsForScopes(['unknown:scope']), [], 'an unknown scope shows nothing');
});

test('a start that fails leaves nothing of the shell behind that answers the buttons of the page', async (t) => {
	const shell = await mount(t, (route) => (
		route === 'me' ? json({ code: 'clm_broken', message: 'This start is refused.' }, 400) : usual(route)
	));
	await assert.rejects(shell.mounted, /This start is refused\./);
	await shell.ended();
	const sent = shell.requests.length;
	assert.equal(shell.doc.querySelector('#clm-admin-panel').hidden, true);
	// A new connection on the same page mounts a second shell on these same buttons.
	for (const id of ['#clm-admin-inbox-btn', '#clm-admin-refresh', '#clm-admin-back']) shell.doc.querySelector(id).click();
	await new Promise((resolve) => setTimeout(resolve, 50));
	assert.equal(shell.requests.length, sent, 'the old connection asks for nothing more');
	assert.equal(shell.content(), '');
});

test('a start sends GET me, GET territory-servant and GET assignments together, once each', async (t) => {
	let opsImports = 0;
	globalThis.__clmTestOpsImported = () => { opsImports += 1; };
	t.after(() => { delete globalThis.__clmTestOpsImported; });
	const gate = deferred();
	const shell = await mount(t, async (route) => {
		if (route !== 'inbox') await gate.promise;
		return usual(route);
	}, {
		opsStub: 'globalThis.__clmTestOpsImported();\nexport async function renderOpsSection(name, container) { container.textContent = `ops:${name}`; }\n',
	});

	await waitFor(() => shell.requests.length === 3, 'the three reads, none answered yet');
	assert.deepEqual(shell.routes().sort(), ['assignments', 'me', 'territory-servant']);
	gate.resolve();
	const mounted = await shell.mounted;
	assert.equal(shell.count('assignments'), 1);
	assert.equal(shell.count('me'), 1);
	assert.equal(shell.count('territory-servant'), 1);
	assert.ok(shell.content().includes('Midweek Bible Reading'));
	assert.equal(opsImports, 0, './admin-ops is not loaded at a start');
	await mounted.showTab('ops:directory');
	assert.equal(opsImports, 1);
	mounted.unmount();
});

test('a device without assignments:self does not ask for assignments', async (t) => {
	const scopes = ['schedule:read', 'field-service:read'];
	const shell = await mount(t, async (route) => {
		if (route === 'me') return json(sampleMePayload({ scopes }));
		if (route === 'territory-servant') return json({ isTerritoryServant: false });
		if (route.startsWith('field-service')) return json({}, 503);
		throw new Error(`Unexpected request: ${route}`);
	}, { scopes });
	const mounted = await shell.mounted;
	assert.equal(shell.count('assignments'), 0);
	mounted.unmount();
});

test('a privacy notice comes first, and what was read before it is read again', async (t) => {
	let read = false;
	const shell = await mount(t, async (route, { method }) => {
		if (route === 'me') {
			return json(sampleMePayload(read ? {} : { privacyNotice: privacyFixture.mePending.privacyNotice }));
		}
		if (route === PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE && method === 'POST') {
			read = true;
			return json(privacyFixture.acknowledged);
		}
		return usual(route, read ? 'Read After Notice' : 'Read Before Notice');
	});

	await waitFor(() => shell.doc.querySelector('[data-clm-privacy-notice]') !== null, 'privacy notice step');
	assert.equal(shell.doc.querySelector('#clm-admin-panel').hidden, true);
	assert.equal(shell.doc.querySelector('#clm-admin-nav').children.length, 0);
	assert.equal(shell.content(), '');
	shell.doc.querySelector('[data-clm-privacy-notice] .clm-button--primary').click();
	const mounted = await shell.mounted;
	await waitFor(() => shell.content().includes('Read After Notice'), 'what was read after the notice');
	assert.equal(shell.content().includes('Read Before Notice'), false);
	assert.equal(shell.count('assignments'), 2);
	assert.equal(shell.count('territory-servant'), 2);
	mounted.unmount();
});

test('an expired access token on all three reads is renewed once, also by a late refusal', async (t) => {
	const late = deferred();
	let refreshes = 0;
	const fresh = 'C'.repeat(43);
	const shell = await mount(t, async (route, { token }) => {
		if (route !== 'inbox' && token !== fresh) {
			// This refusal arrives only after the refresh the other two asked for is over.
			if (route === 'assignments') await late.promise;
			return json({ code: 'clm_mobile_auth_failed', message: 'Expired.' }, 401);
		}
		return usual(route);
	}, {
		handover: {
			refreshConnection: async () => {
				refreshes += 1;
				setTimeout(() => late.resolve(), 50);
				return {
					deviceId,
					mode: 'admin',
					scopes: ALL_OPS_SCOPES,
					accessToken: fresh,
					accessExpiresAt: '2030-01-10 10:00:00',
					refreshToken: 'D'.repeat(43),
					refreshExpiresAt: '2030-02-10 09:00:00',
				};
			},
		},
	});
	// me and territory-servant share the handover's one refresh in the app (refreshInThisPage);
	// here each call is counted, so at most those two ask.
	const mounted = await shell.mounted;
	assert.ok(refreshes <= 2, `the late refusal asked again (${refreshes} refreshes)`);
	assert.ok(shell.content().includes('Midweek Bible Reading'));
	assert.equal(shell.count('assignments'), 2);
	mounted.unmount();
});

test('a refusal heard while the page is still publishing the renewed sign-in does not renew it again', async (t) => {
	const late = deferred();
	const fresh = 'C'.repeat(43);
	let refreshes = 0;
	let live = {
		deviceId,
		mode: 'admin',
		scopes: ALL_OPS_SCOPES,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	let renewing = null;
	const shell = await mount(t, async (route, { token }) => {
		if (route !== 'inbox' && token !== fresh) {
			// This refusal arrives after WordPress renewed the sign-in, before the page set it.
			if (route === 'assignments') await late.promise;
			return json({ code: 'clm_mobile_auth_failed', message: 'Expired.' }, 401);
		}
		return usual(route);
	}, {
		handover: {
			getSession: () => live,
			setSession: (next) => { live = next; },
			// As the page does it: callers share the renewal while WordPress is asked
			// (refreshInThisPage), then each decrypts the saved record before setting the session.
			refreshConnection: async () => {
				if (!renewing) {
					renewing = (async () => {
						refreshes += 1;
						await new Promise((resolve) => setTimeout(resolve, 5));
						return { ...live, accessToken: fresh, refreshToken: 'D'.repeat(43) };
					})().finally(() => { renewing = null; });
				}
				const renewed = await renewing;
				late.resolve();
				await new Promise((resolve) => setTimeout(resolve, 60));
				live = renewed;
				return live;
			},
		},
	});
	const mounted = await shell.mounted;
	assert.equal(refreshes, 1, 'the late refusal renewed the sign-in again');
	assert.ok(shell.content().includes('Midweek Bible Reading'));
	assert.equal(shell.count('assignments'), 2);
	assert.equal(shell.requests.filter((request) => request.route === 'assignments')[1].token, fresh);
	mounted.unmount();
});

test('a connection WordPress ended is ended once, however many reads hear it', async (t) => {
	const ended = [];
	const refusal = Object.assign(new Error('This device is no longer connected.'), { connectionEnded: true, status: 401 });
	const refreshing = Promise.reject(refusal);
	refreshing.catch(() => {});
	const shell = await mount(t, async () => json({ code: 'clm_mobile_auth_failed', message: 'No.' }, 401), {
		handover: {
			refreshConnection: () => refreshing,
			connectionEnded: async (error) => { ended.push(error); },
		},
	});
	await shell.mounted.catch(() => {});
	await shell.ended();
	assert.equal(ended.length, 1);
	assert.equal(shell.doc.querySelector('#clm-admin-nav').children.length, 0);
	assert.equal(shell.content(), '');
});

test("the hosting provider's refusal is sent again; the plugin's own 429 is not", async (t) => {
	let refused = false;
	const shell = await mount(t, async (route) => {
		if (route === 'assignments' && !refused) {
			refused = true;
			return new Response('<html>429</html>', { status: 429, headers: { 'Content-Type': 'text/html' } });
		}
		if (route === 'territory-servant') return json({ code: 'clm_rate_limited', message: 'Slow down.' }, 429);
		return usual(route);
	});
	const mounted = await shell.mounted;
	assert.equal(shell.count('assignments'), 2);
	assert.equal(shell.count('territory-servant'), 1);
	assert.ok(shell.content().includes('Midweek Bible Reading'));
	mounted.unmount();
});

test('a start with own territory cards, opened from a report reminder, keeps three requests in flight', async (t) => {
	// What main's Overview and reminder routing add to a start: GET me's personalTerritories
	// (My territory cards) and the report a tapped reminder opens.
	const slow = (body) => new Promise((resolve) => setTimeout(() => resolve(json(body)), 15));
	const shell = await mount(t, async (route) => {
		if (route === 'me') return slow({ ...sampleMePayload(), personalTerritories: true });
		if (route === 'territory-servant') return slow({ isTerritoryServant: false });
		if (route === 'assignments') return slow(sampleOverviewPayload());
		if (route === 'inbox') return slow({ items: [], unreadCount: 0 });
		if (route === 'my-territories') return slow({ today: '2030-01-10', cards: [], requests: [] });
		return new Promise((resolve) => setTimeout(() => resolve(json({ code: 'clm_unavailable', message: 'Not now.' }, 503)), 15));
	}, { hash: '#report' });

	await waitFor(() => shell.requests.length === 3, 'the three reads of a start');
	assert.deepEqual(shell.routes().sort(), ['assignments', 'me', 'territory-servant']);
	const mounted = await shell.mounted;
	// The Overview was drawn from the read sent with GET me, and My territory cards is in More.
	assert.equal(shell.count('assignments'), 1);
	assert.equal(shell.count('me'), 1);
	assert.equal(shell.doc.querySelector('[data-clm-overview-own-territories]'), null, 'My territory cards is not a static button on Overview');
	assert.equal(shell.count('my-territories'), 0, 'own cards are read when the dialog is opened, not at a start');
	// The reminder's report opens once the sections are up, after the three reads were answered.
	await waitFor(() => shell.doc.querySelector('.clm-ops-dialog-overlay') !== null, 'the report dialog');
	assert.match(shell.doc.querySelector('.clm-ops-dialog-overlay h2').textContent, /My field service report/);
	[...shell.doc.querySelectorAll('.clm-ops-dialog-overlay button')].find((b) => b.textContent === 'Close')?.click();
	shell.doc.querySelector('[data-clm-admin-view="slot:more"]').click();
	assert.ok(shell.doc.querySelector('[data-clm-more-target="my-territories"]'), 'My territory cards is under More -> For you');
	await waitFor(() => shell.requests.some((request) => request.route.startsWith('reports')), 'the report read');
	const firstAfterStart = shell.routes().findIndex((route) => !['me', 'territory-servant', 'assignments'].includes(route));
	assert.equal(firstAfterStart, 3, 'nothing else is sent before the three reads');
	await waitFor(() => shell.flight.now === 0, 'every request answered');
	assert.ok(shell.flight.most <= 3, `${shell.flight.most} requests were in flight at once`);
	mounted.unmount();
});

function createRecoveryOfflineStub({
	mePayload = sampleMePayload(),
	overviewPayload = sampleOverviewPayload('Cached Offline Reading'),
	maps = [],
	onPrune = null,
} = {}) {
	const snapshots = new Map();
	if (mePayload) snapshots.set('participant', { raw: structuredClone(mePayload), savedAt: Date.now() - 10_000 });
	if (overviewPayload) snapshots.set('assignments', { raw: structuredClone(overviewPayload), savedAt: Date.now() - 10_000 });
	const pruned = [];
	return {
		pruned,
		snapshots,
		api: {
			isEnabled: () => true,
			saveSnapshot: async (kind, raw) => {
				snapshots.set(kind, { raw: structuredClone(raw), savedAt: Date.now() });
				return true;
			},
			loadSnapshot: async (kind) => snapshots.get(kind) ?? null,
			listMaps: async () => maps.map((entry) => ({ detail: structuredClone(entry), savedAt: Date.now() - 10_000 })),
			pruneForScopes: async (scopes, isServant) => {
				pruned.push({ scopes: [...scopes], isServant });
				if (typeof onPrune === 'function') await onPrune(scopes, isServant);
			},
			clearAll: async () => { snapshots.clear(); },
			formatSavedCopyTime: () => '10:00',
			shouldFallbackToOffline: (error) => {
				const status = error && typeof error === 'object' ? Number(error.status) : 0;
				return !(status === 401 || status === 403 || status === 400);
			},
		},
	};
}

test('offline recovery on Overview pipelines me, territory-servant and assignments, and sends 1 servant and 1 inbox GET', async (t) => {
	const offlineStub = createRecoveryOfflineStub();
	let isOffline = true;
	const gate = deferred();
	const shell = await mount(t, async (route) => {
		if (isOffline) throw new TypeError('Failed to fetch');
		if (['me', 'territory-servant', 'assignments'].includes(route)) await gate.promise;
		if (route === 'me') return json(sampleMePayload());
		if (route === 'territory-servant') return json(territoryServantFixture.servant);
		if (route === 'assignments') return json(sampleOverviewPayload('Live Recovered Reading'));
		if (route === 'inbox') return json({ items: [], unreadCount: 0 });
		if (route === 'schedule') return json({ contractVersion: 2, weeks: [] });
		if (route === 'overview/admin') return json({ contractVersion: 1, pendingRequests: 0 });
		if (route === 'messages') return json({ items: [] });
		if (route === 'hall-duties') return json({ weeks: [] });
		if (route === 'reports') return json({ months: [] });
		return json({}, 404);
	}, {
		handover: {
			helpers: { showMessage: () => {}, offline: offlineStub.api },
		},
	});
	const mounted = await shell.mounted;
	await shell.ended();
	assert.ok(shell.content().includes('Cached Offline Reading'));

	// Reconnect and tap Refresh.
	isOffline = false;
	shell.requests.length = 0;
	shell.flight.most = 0;
	shell.doc.querySelector('#clm-admin-refresh').click();

	await waitFor(() => shell.requests.length === 3, 'the three pipelined recovery reads');
	assert.deepEqual(shell.routes().sort(), ['assignments', 'me', 'territory-servant']);
	gate.resolve();

	await waitFor(() => shell.content().includes('Live Recovered Reading'), 'recovered live overview');
	await shell.ended();
	assert.equal(shell.count('me'), 1);
	assert.equal(shell.count('territory-servant'), 1, 'territory-servant is not repeated on Overview recovery');
	assert.equal(shell.count('assignments'), 1);
	assert.equal(shell.count('inbox'), 1, 'inbox is dispatched once per recovery turn');
	assert.ok(shell.flight.most <= 3, `expected <= 3 in-flight requests, saw ${shell.flight.most}`);

	// Subsequent manual Refresh after recovery still refreshes territory-servant for servants.
	shell.doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => shell.count('territory-servant') === 2, 'manual refresh retries territory-servant');
	await shell.ended();
	mounted.unmount();
});

test('a pending privacy notice during offline recovery discards pre-notice speculative reads and re-reads after acknowledgment', async (t) => {
	const offlineStub = createRecoveryOfflineStub();
	let isOffline = true;
	let acknowledged = false;
	const shell = await mount(t, async (route, { method }) => {
		if (isOffline) throw new TypeError('Failed to fetch');
		if (route === 'me') {
			return json(sampleMePayload(acknowledged ? {} : { privacyNotice: privacyFixture.mePending.privacyNotice }));
		}
		if (route === PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE && method === 'POST') {
			acknowledged = true;
			return json(privacyFixture.acknowledged);
		}
		if (route === 'territory-servant') return json(territoryServantFixture.servant);
		if (route === 'assignments') return json(sampleOverviewPayload(acknowledged ? 'Recovered After Notice' : 'Recovered Before Notice'));
		if (route === 'inbox') return json({ items: [], unreadCount: 0 });
		return json({}, 404);
	}, {
		handover: {
			helpers: { showMessage: () => {}, offline: offlineStub.api },
		},
	});
	const mounted = await shell.mounted;
	await shell.ended();

	isOffline = false;
	shell.requests.length = 0;
	shell.doc.querySelector('#clm-admin-refresh').click();

	await waitFor(() => shell.doc.querySelector('[data-clm-privacy-notice]') !== null, 'privacy notice during recovery');
	assert.equal(shell.doc.querySelector('#clm-admin-panel').hidden, true);
	shell.doc.querySelector('[data-clm-privacy-notice] .clm-button--primary').click();

	await waitFor(() => shell.content().includes('Recovered After Notice'), 'post-notice overview');
	await shell.ended();
	assert.equal(shell.content().includes('Recovered Before Notice'), false);
	assert.equal(shell.count('territory-servant'), 2, 'territory-servant re-read after privacy notice');
	assert.equal(shell.count('assignments'), 2, 'assignments re-read after privacy notice');
	assert.equal(shell.count('inbox'), 1);
	mounted.unmount();
});

test('a transient GET territory-servant failure during offline recovery keeps cached maps and retries on the next refresh', async (t) => {
	const scopes = ['schedule:read', 'assignments:self'];
	const offlineStub = createRecoveryOfflineStub({
		mePayload: sampleMePayload({ scopes }),
		maps: [{ territoryId: 'terr-1', number: 1, locality: 'Hillcrest' }],
	});
	let isOffline = true;
	let servantFails = true;
	const shell = await mount(t, async (route) => {
		if (isOffline) throw new TypeError('Failed to fetch');
		if (route === 'me') return json(sampleMePayload({ scopes }));
		if (route === 'territory-servant') {
			return servantFails
				? json({ code: 'internal_error', message: 'Temporary outage.' }, 500)
				: json(territoryServantFixture.notServant);
		}
		if (route === 'assignments') return json(sampleOverviewPayload('Live Overview'));
		if (route === 'inbox') return json({ items: [], unreadCount: 0 });
		return json({}, 404);
	}, {
		scopes,
		handover: {
			helpers: { showMessage: () => {}, offline: offlineStub.api },
		},
	});
	const mounted = await shell.mounted;
	await shell.ended();
	assert.ok(
		[...shell.doc.querySelectorAll('#clm-admin-nav button')].some((b) => b.textContent === 'Maps'),
		'cached maps keep Territory visible while offline'
	);

	// Reconnect while GET territory-servant fails transiently.
	isOffline = false;
	shell.requests.length = 0;
	shell.doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => shell.content().includes('Live Overview'), 'recovered overview');
	await shell.ended();

	assert.equal(shell.count('territory-servant'), 1, 'no immediate duplicate territory-servant retry in the same recovery turn');
	assert.equal(offlineStub.pruned.at(-1).isServant, true, 'cached maps are kept while servant status is unknown');
	assert.ok(
		[...shell.doc.querySelectorAll('#clm-admin-nav button')].some((b) => b.textContent === 'Maps'),
		'Territory tab stays visible while servant status is unknown'
	);

	// Next manual Refresh retries GET territory-servant and clears maps once WordPress answers.
	servantFails = false;
	shell.doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => shell.count('territory-servant') === 2, 'territory-servant retried on next refresh');
	await waitFor(() => offlineStub.pruned.at(-1)?.isServant === false, 'maps pruned once WordPress confirms not a servant');
	await shell.ended();
	mounted.unmount();
});

test('offline recovery while viewing More skips speculative GET assignments and avoids duplicate servant and inbox calls', async (t) => {
	const offlineStub = createRecoveryOfflineStub();
	let isOffline = true;
	const gate = deferred();
	const shell = await mount(t, async (route) => {
		if (isOffline) throw new TypeError('Failed to fetch');
		if (['me', 'territory-servant'].includes(route)) await gate.promise;
		if (route === 'me') return json(sampleMePayload());
		if (route === 'territory-servant') return json(territoryServantFixture.servant);
		if (route === 'assignments') return json(sampleOverviewPayload('Live Own Week'));
		if (route === 'inbox') return json({ items: [], unreadCount: 0 });
		if (route === 'schedule') return json({ contractVersion: 2, weeks: [] });
		if (route === 'overview/admin') return json({ contractVersion: 1, pendingRequests: 0 });
		if (route === 'hall-duties') return json({ weeks: [] });
		return json({}, 404);
	}, {
		handover: {
			helpers: { showMessage: () => {}, offline: offlineStub.api },
		},
	});
	const mounted = await shell.mounted;
	await shell.ended();

	// Open More while still offline.
	[...shell.doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent === 'More').click();
	await waitFor(() => shell.doc.querySelector('[data-clm-more-target]') !== null, 'More screen rendered');

	isOffline = false;
	shell.requests.length = 0;
	shell.flight.most = 0;
	shell.doc.querySelector('#clm-admin-refresh').click();

	// Only me and territory-servant are pipelined; speculative Overview GET assignments is skipped.
	await waitFor(() => shell.requests.length === 2, 'pipelined me and territory-servant on More');
	assert.deepEqual(shell.routes().sort(), ['me', 'territory-servant']);
	gate.resolve();

	await waitFor(() => shell.count('overview/admin') >= 1 && shell.count('inbox') >= 1, 'More feeds and inbox settled');
	await shell.ended();
	assert.equal(shell.count('territory-servant'), 1, 'territory-servant is not repeated on More recovery');
	assert.equal(shell.count('inbox'), 1, 'inbox is not repeated on More recovery');
	assert.ok(shell.flight.most <= 4, `expected <= 4 in-flight requests, saw ${shell.flight.most}`);
	mounted.unmount();
});

test('offline.pruneForScopes() overlaps with permitted Overview reads without blocking Overview startup', async (t) => {
	const initialScopes = ['schedule:read', 'assignments:self', 'territories:cards:read', 'participants:read'];
	const revokedScopes = ['schedule:read', 'assignments:self', 'participants:read'];
	const pruneGate = deferred();
	const offlineStub = createRecoveryOfflineStub({
		mePayload: sampleMePayload({ scopes: initialScopes }),
		onPrune: () => pruneGate.promise,
	});
	let isOffline = true;
	const shell = await mount(t, async (route) => {
		if (isOffline) throw new TypeError('Failed to fetch');
		if (route === 'me') return json(sampleMePayload({ scopes: revokedScopes }));
		if (route === 'territory-servant') return json(territoryServantFixture.notServant);
		if (route === 'assignments') return json(sampleOverviewPayload('Permitted Live Overview'));
		if (route === 'schedule') return json({ contractVersion: 2, weeks: [] });
		if (route === 'overview/admin') return json({ contractVersion: 1, pendingRequests: 0 });
		if (route === 'inbox') return json({ items: [], unreadCount: 0 });
		return json({}, 404);
	}, {
		scopes: initialScopes,
		handover: {
			helpers: { showMessage: () => {}, offline: offlineStub.api },
		},
	});
	const mounted = await shell.mounted;
	await shell.ended();

	isOffline = false;
	shell.requests.length = 0;
	shell.doc.querySelector('#clm-admin-refresh').click();

	// Permitted Overview reads complete even while pruneForScopes() is still pending.
	await waitFor(() => shell.content().includes('Permitted Live Overview'), 'Overview rendered before prune finished');
	await waitFor(() => shell.count('overview/admin') === 1 && shell.count('inbox') === 1, 'permitted reads completed while prune pending');
	assert.equal(offlineStub.pruned.length, 1);
	assert.deepEqual(offlineStub.pruned[0], { scopes: revokedScopes, isServant: false });
	const navLabels = [...shell.doc.querySelectorAll('#clm-admin-nav button')].map((b) => b.textContent);
	assert.equal(navLabels.includes('Maps'), false, 'revoked Maps tab hidden');
	assert.ok(navLabels.includes('Directory'), 'permitted Directory tab visible');

	pruneGate.resolve();
	await shell.ended();
	mounted.unmount();
});
