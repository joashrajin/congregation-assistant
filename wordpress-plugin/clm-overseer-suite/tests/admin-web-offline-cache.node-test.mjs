// Node-native tests for Milestone 2 offline caching in the admin web shell
// and the static app-shell Service Worker cache allowlist.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import vm from 'node:vm';
import { JSDOM } from 'jsdom';

const origin = 'https://example.test';
const deviceId = 'admin-offline-device';
const JPEG_BYTES = new Uint8Array([0xff, 0xd8, 0xff, 0xe0, 0x00, 0x10, 0x4a, 0x46, 0x49, 0x46, 0x00, 0x01, 0xff, 0xd9]);
const JPEG_REVISION = createHash('sha256').update(JPEG_BYTES).digest('hex');
const scheduleFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-schedule-v2.json', import.meta.url),
	'utf8'
));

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

async function loadAdminModule(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-offline-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

function createOfflineHelper({ initialEnabled = true } = {}) {
	let enabled = initialEnabled;
	const snapshots = new Map();
	const maps = new Map();
	const calls = { savedSnapshots: [], loadedSnapshots: [], retainedMaps: [], clearedSnapshots: 0, clearedMaps: 0, clearedAll: 0, pruned: [] };

	return {
		calls,
		snapshots,
		maps,
		api: {
			isEnabled: () => enabled,
			setEnabled: async (next) => {
				enabled = Boolean(next);
				if (!enabled) {
					// As the real store does: turning it off erases the copy and the maps.
					snapshots.clear();
					maps.clear();
					calls.clearedAll += 1;
				}
				return enabled;
			},
			saveSnapshot: async (kind, raw) => {
				if (!enabled) return false;
				snapshots.set(kind, { raw: structuredClone(raw), savedAt: Date.now() - 10_000 });
				calls.savedSnapshots.push(kind);
				return true;
			},
			loadSnapshot: async (kind) => {
				calls.loadedSnapshots.push(kind);
				return enabled ? (snapshots.get(kind) ?? null) : null;
			},
			clearSnapshots: async () => {
				snapshots.clear();
				calls.clearedSnapshots += 1;
			},
			saveMap: async (detail, jpegBytes) => {
				if (!enabled) return false;
				maps.set(detail.territoryId, {
					detail: structuredClone(detail),
					savedAt: Date.now() - 10_000,
					jpegBytes: new Uint8Array(jpegBytes),
				});
				return true;
			},
			loadMap: async (territoryId) => {
				const entry = maps.get(territoryId);
				if (!entry) return null;
				return {
					detail: structuredClone(entry.detail),
					savedAt: entry.savedAt,
					jpegBytes: new Uint8Array(entry.jpegBytes),
				};
			},
			listMaps: async () => [...maps.values()].map((entry) => ({
				detail: structuredClone(entry.detail),
				savedAt: entry.savedAt,
			})),
			retainMaps: async (allowedIds) => {
				calls.retainedMaps.push([...allowedIds]);
				const allowed = new Set(allowedIds);
				for (const id of [...maps.keys()]) {
					if (!allowed.has(id)) maps.delete(id);
				}
				return [...maps.values()].map((e) => ({ detail: e.detail, savedAt: e.savedAt }));
			},
			clearMaps: async () => {
				maps.clear();
				calls.clearedMaps += 1;
			},
			stats: async () => ({
				snapshotBytes: snapshots.size * 1024,
				mapBytes: [...maps.values()].reduce((sum, entry) => sum + entry.jpegBytes.byteLength, 0),
				mapCount: maps.size,
			}),
			pruneForScopes: async (scopes, isServant) => {
				calls.pruned.push({ scopes: [...scopes], isServant });
			},
			clearAll: async () => {
				snapshots.clear();
				maps.clear();
				calls.clearedAll += 1;
			},
			formatBytes: (bytes) => `${Math.max(1, Math.round(bytes / 1024))} KB`,
			formatSavedCopyTime: () => '10:00',
			shouldFallbackToOffline: (error) => {
				const status = error && typeof error === 'object' ? Number(error.status) : 0;
				return !(status === 401 || status === 403 || status === 400);
			},
		},
	};
}

function sampleOverviewPayload() {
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
					title: 'Midweek Bible Reading',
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

function sampleSchedulePayload() {
	return structuredClone(scheduleFixture);
}

function sampleTerritoryPortfolio(cards) {
	return {
		contractVersion: 1,
		congregationName: 'Central Congregation',
		accessMode: 'allocated',
		groups: [{ id: 1, label: 'Group 1' }],
		cards,
	};
}

async function mountWithOffline(t, { offlineHelper, fetchHandler, scopes = ['schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap', 'territories:cards:read', 'territories:complete'], storedOwnWeekOpen = null, messages = null }) {
	const admin = await loadAdminModule(t);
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

	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	dom.window.scrollTo = () => {};
	// What this device's storage already holds for "See all" in "Your own week".
	if (storedOwnWeekOpen !== null) dom.window.localStorage.setItem('clm-app-overview-later-open', storedOwnWeekOpen);
	const previousUrls = [];
	const blobUrlApi = {
		createObjectURL: (blob) => {
			const url = `blob:test-${previousUrls.length + 1}-${blob.size}`;
			previousUrls.push(url);
			return url;
		},
		revokeObjectURL: () => {},
	};

	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		CustomEvent: dom.window.CustomEvent,
		URL: Object.assign(URL, blobUrlApi),
		navigator: {},
		fetch: fetchHandler,
	};
	const previous = new Map();
	for (const [k, v] of Object.entries(globals)) {
		previous.set(k, Object.getOwnPropertyDescriptor(globalThis, k) ?? null);
		Object.defineProperty(globalThis, k, { configurable: true, writable: true, value: v });
	}
	t.after(() => {
		for (const [k, d] of previous) {
			if (d) Object.defineProperty(globalThis, k, d);
			else delete globalThis[k];
		}
		dom.window.close();
	});

	const session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};

	const root = dom.window.document.querySelector('.clm-participant-shell');
	const shell = await admin.mountAdminShell({
		root,
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.215',
		helpers: {
			// Each page message as [text, kind], when the test keeps them.
			showMessage: (text, kind) => messages?.push([text, kind]),
			offline: offlineHelper.api,
		},
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => {},
	});

	const doc = dom.window.document;
	return {
		shell,
		doc,
		content: doc.querySelector('#clm-admin-content'),
		storage: dom.window.localStorage,
		navLabels: () => [...doc.querySelectorAll('#clm-admin-nav button')].map((b) => b.textContent),
		clickNav: (label) => [...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent === label).click(),
		refresh: () => doc.querySelector('#clm-admin-refresh').click(),
		dialogButton: (label) => [...doc.querySelectorAll('.clm-admin-dialog button')].find((b) => b.textContent === label),
		async openSettings() {
			[...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent === 'More').click();
			await waitFor(() => Boolean(doc.querySelector('button[data-clm-more-target="settings"]')), 'Settings in the More menu');
			doc.querySelector('button[data-clm-more-target="settings"]').click();
			await waitFor(() => doc.querySelector('#clm-admin-content').textContent.includes('Storage and offline copy'), 'the Settings storage card');
		},
	};
}

// The sample, with six more of the person's assignments further ahead, the last one cancelled.
function longOverviewPayload() {
	const payload = sampleOverviewPayload();
	const [first] = payload.overview.items;
	payload.overview.items.push(...[1, 2, 3, 4, 5, 6].map((week) => ({
		...first,
		id: `meeting:later-${week}:reader`,
		occurrenceDate: `2030-02-0${week}`,
		bucket: 'upcoming',
		status: week === 6 ? 'cancelled' : first.status,
		title: `Bible Reading ${week}`,
	})));
	return payload;
}

test('the saved Overview draws "Your own week" the same way offline: five rows, and all of them as this device left it', async (t) => {
	const offlineHelper = createOfflineHelper();
	let isOffline = false;
	const fetchHandler = async (url) => {
		if (isOffline) throw new TypeError('Failed to fetch');
		const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
		if (route === 'me') {
			return json({
				deviceId,
				mode: 'admin',
				scopes: ['schedule:read', 'assignments:self'],
				participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
				wpRole: 'clm_coordinator',
				wpRoleLabel: null,
				isAdministrator: false,
			});
		}
		if (route === 'territory-servant') return json({}, 404);
		if (route === 'assignments') return json(longOverviewPayload());
		throw new Error(`Unexpected request: ${route}`);
	};
	const rows = (view) => [...view.content.querySelectorAll('[data-clm-overview-control^="own:"]')];
	const seeAll = (view) => view.content.querySelector('[data-clm-overview-control="own-week-all"]');

	const online = await mountWithOffline(t, { offlineHelper, fetchHandler, scopes: ['schedule:read', 'assignments:self'] });
	await waitFor(() => offlineHelper.calls.savedSnapshots.includes('assignments'), 'overview snapshot saved');
	assert.equal(rows(online).length, 5);
	assert.equal(seeAll(online).textContent, 'See all');
	online.shell.unmount();

	isOffline = true;
	const offline = await mountWithOffline(t, { offlineHelper, fetchHandler, scopes: ['schedule:read', 'assignments:self'] });
	assert.ok(offline.content.querySelector('.clm-hero > .clm-offline-banner--hero:first-child'), 'offline overview banner rendered');
	assert.equal(rows(offline).length, 5);
	seeAll(offline).click();
	assert.equal(rows(offline).length, 7);
	assert.ok(rows(offline).at(-1).textContent.includes('Cancelled'), 'a cancelled one is listed too');
	assert.equal(offline.storage.getItem('clm-app-overview-later-open'), '1');
	offline.shell.unmount();

	// After a reload, still offline, it opens as it was left.
	const reopened = await mountWithOffline(t, { offlineHelper, fetchHandler, scopes: ['schedule:read', 'assignments:self'], storedOwnWeekOpen: '1' });
	assert.ok(reopened.content.querySelector('.clm-offline-banner'));
	assert.equal(rows(reopened).length, 7);
	assert.equal(seeAll(reopened).textContent, 'Show less');
});

test('admin shell caches overview and schedule online and boots read-only offline with zero swap buttons', async (t) => {
	const offlineHelper = createOfflineHelper();
	let isOffline = false;
	const territoryCards = [
		{
			territoryId: 'terr-1',
			number: 1,
			locality: 'Hollybank',
			allocationType: 'service_group',
			allocationPurpose: 'field_service',
			responsibleLabel: 'Group 1',
			assignedDate: '2029-09-01',
			estimatedCompletionDate: null,
			hasPreview: true,
		},
		{
			territoryId: 'terr-2',
			number: 2,
			locality: 'Westbrook',
			allocationType: 'service_group',
			allocationPurpose: 'field_service',
			responsibleLabel: 'Group 1',
			assignedDate: '2029-09-01',
			estimatedCompletionDate: null,
			hasPreview: false,
		},
	];
	let currentCards = territoryCards;

	const fetchHandler = async (url) => {
		if (isOffline) throw new TypeError('Failed to fetch');
		const parsed = new URL(String(url));
		const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
		if (route === 'me') {
			return json({
				deviceId,
				mode: 'admin',
				scopes: ['schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap', 'territories:cards:read', 'territories:complete'],
				participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
				wpRole: 'clm_coordinator',
				wpRoleLabel: null,
				isAdministrator: false,
			});
		}
		if (route === 'territory-servant') return json({}, 404);
		if (route === 'assignments') return json(sampleOverviewPayload());
		if (route === 'schedule') return json(sampleSchedulePayload());
		if (route === 'territory-cards') return json(sampleTerritoryPortfolio(currentCards));
		if (route === 'territory-cards/terr-1') {
			return json({
				territoryId: 'terr-1',
				number: 1,
				locality: 'Hollybank',
				allocationType: 'service_group',
				allocationPurpose: 'field_service',
				responsibleLabel: 'Group 1',
				assignedDate: '2029-09-01',
				estimatedCompletionDate: null,
				hasPreview: true,
				highlightedRoads: ['Main Street'],
				mapCard: {
					capturedAt: '2029-09-01 10:00:00',
					revision: JPEG_REVISION,
					byteSize: JPEG_BYTES.byteLength,
					width: 1600,
					height: 800,
				},
			});
		}
		if (route === 'territory-cards/terr-1/preview') {
			return new Response(JPEG_BYTES, { status: 200, headers: { 'Content-Type': 'image/jpeg' } });
		}
		throw new Error(`Unexpected request: ${route}`);
	};

	const online = await mountWithOffline(t, { offlineHelper, fetchHandler });
	await waitFor(() => offlineHelper.calls.savedSnapshots.includes('assignments'), 'overview snapshot saved');

	// Schedule online -> saves schedule snapshot and shows swap buttons.
	online.clickNav('Schedule');
	await waitFor(() => offlineHelper.calls.savedSnapshots.includes('schedule'), 'schedule snapshot saved');
	assert.ok(online.content.querySelectorAll('button').length > 0, 'online schedule allows swaps');

	// Territory online -> batch download maps for offline use.
	online.clickNav('Maps');
	await waitFor(() => online.content.textContent.includes('Save maps for offline use'), 'offline map download button');
	const saveMapsBtn = [...online.content.querySelectorAll('button')].find((b) => b.textContent === 'Save maps for offline use');
	saveMapsBtn.click();
	await waitFor(() => online.content.textContent.includes('Saved 1 map for offline viewing'), 'territory map batch saved');

	// Settings storage card controls work cleanly (reached via More menu when > 5 tabs exist).
	online.clickNav('More');
	await waitFor(
		() => Boolean(online.content.querySelector('button[data-clm-more-target="settings"]')),
		'Settings button inside More menu'
	);
	online.content.querySelector('button[data-clm-more-target="settings"]').click();
	await waitFor(() => online.content.textContent.includes('Storage and offline copy'), 'settings storage card');
	assert.ok(online.content.querySelector('.clm-storage-toggle input[type="checkbox"]').checked);
	online.shell.unmount();

	// Now go completely offline and boot a fresh admin shell.
	isOffline = true;
	const offline = await mountWithOffline(t, { offlineHelper, fetchHandler });
	assert.ok(offline.content.querySelector('.clm-offline-banner'), 'offline overview banner rendered');
	assert.ok(offline.content.textContent.includes('Midweek Bible Reading'));

	offline.clickNav('Schedule');
	await waitFor(() => offline.content.textContent.includes('Riverside Congregation') || offline.content.textContent.includes('Chairman'), 'cached schedule rendered');
	assert.ok(offline.content.querySelector('.clm-offline-banner'), 'offline schedule banner rendered');
	const swapOrEditButtons = [...offline.content.querySelectorAll('button')].filter(
		(b) => !b.textContent.startsWith('Copy ') && !b.classList.contains('clm-schedule-week-button')
	);
	assert.equal(swapOrEditButtons.length, 0, 'cached schedule MUST hide all swap/edit buttons');

	offline.clickNav('Maps');
	await waitFor(() => offline.content.textContent.includes('Downloaded territory cards'), 'offline territory list rendered');
	const openMapBtn = [...offline.content.querySelectorAll('button')].find((b) => b.textContent === 'Open saved map');
	openMapBtn.click();
	await waitFor(() => offline.content.querySelector('img') !== null, 'offline territory JPEG rendered');
	assert.equal(
		[...offline.content.querySelectorAll('button')].some((b) => b.textContent === 'Mark complete'),
		false,
		'offline territory detail hides Mark complete button'
	);
	offline.shell.unmount();

	// Reconnect with returned territory removed -> retainMaps prunes stale map.
	isOffline = false;
	currentCards = [];
	const reconnected = await mountWithOffline(t, { offlineHelper, fetchHandler });
	reconnected.clickNav('Maps');
	await waitFor(() => offlineHelper.calls.retainedMaps.length >= 2, 'retainMaps invoked on reconnect');
	const stats = await offlineHelper.api.stats();
	assert.equal(stats.mapCount, 0, 'returned territory map pruned on reconnect');

	// Verify Settings Clear saved copy works.
	reconnected.clickNav('More');
	await waitFor(
		() => Boolean(reconnected.content.querySelector('button[data-clm-more-target="settings"]')),
		'Settings button inside More menu (reconnected)'
	);
	reconnected.content.querySelector('button[data-clm-more-target="settings"]').click();
	await waitFor(() => reconnected.content.textContent.includes('Clear saved copy'), 'settings Clear saved copy button');
	[...reconnected.content.querySelectorAll('button')].find((b) => b.textContent === 'Clear saved copy').click();
	// It asks first; nothing is erased until the dialog's own button is pressed.
	assert.equal(offlineHelper.calls.clearedSnapshots, 0);
	assert.ok(offlineHelper.snapshots.size > 0);
	reconnected.dialogButton('Clear saved copy').click();
	await waitFor(() => offlineHelper.calls.clearedSnapshots >= 1, 'clearSnapshots invoked');
	assert.equal(reconnected.doc.querySelector('.clm-admin-dialog'), null);
	reconnected.shell.unmount();
});

function territoryCard(number, extra = {}) {
	return {
		territoryId: `terr-${number}`,
		number,
		locality: 'Hollybank',
		allocationType: 'service_group',
		allocationPurpose: 'field_service',
		responsibleLabel: 'Group 1',
		assignedDate: '2029-09-01',
		estimatedCompletionDate: null,
		hasPreview: true,
		...extra,
	};
}

function territoryCardDetail(card) {
	return {
		...card,
		highlightedRoads: ['Main Street'],
		mapCard: {
			capturedAt: '2029-09-01 10:00:00',
			revision: JPEG_REVISION,
			byteSize: JPEG_BYTES.byteLength,
			width: 1600,
			height: 800,
		},
	};
}

const DEFAULT_SCOPES = ['schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap', 'territories:cards:read', 'territories:complete'];

/**
 * WordPress for an administrator device. `net.offline` cuts the connection;
 * every route asked for is added to `net.requests`.
 */
function adminFetch(net, { meScopes = DEFAULT_SCOPES, cards = [], servant = () => json({}, 404), routes = {} } = {}) {
	net.requests = [];
	return async (url) => {
		const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
		net.requests.push(route);
		if (net.offline) throw new TypeError('Failed to fetch');
		if (Object.hasOwn(routes, route)) return routes[route]();
		if (route === 'me') {
			return json({
				deviceId,
				mode: 'admin',
				scopes: meScopes,
				participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
				wpRole: 'clm_coordinator',
				wpRoleLabel: null,
				isAdministrator: false,
			});
		}
		if (route === 'territory-servant') return servant();
		if (route === 'assignments') return json(sampleOverviewPayload());
		if (route === 'schedule') return json(sampleSchedulePayload());
		if (route === 'territory-cards') return json(sampleTerritoryPortfolio(cards));
		const card = cards.find((entry) => route === `territory-cards/${entry.territoryId}` || route === `territory-cards/${entry.territoryId}/preview`);
		if (card && route.endsWith('/preview')) {
			return new Response(JPEG_BYTES, { status: 200, headers: { 'Content-Type': 'image/jpeg' } });
		}
		if (card) return json(territoryCardDetail(card));
		throw new Error(`Unexpected request: ${route}`);
	};
}

function buttonNamed(root, label) {
	return [...root.querySelectorAll('button')].find((button) => button.textContent === label);
}

test('a start without a connection restores the last profile WordPress sent, and its sections', async (t) => {
	const offlineHelper = createOfflineHelper();
	const net = { offline: false };
	// WordPress has since taken the territory duties away: /me lists fewer scopes than the pairing.
	const fetchHandler = adminFetch(net, { meScopes: ['schedule:read', 'assignments:self'] });
	const online = await mountWithOffline(t, { offlineHelper, fetchHandler });
	await waitFor(() => offlineHelper.snapshots.has('participant'), 'the saved profile');
	const saved = offlineHelper.snapshots.get('participant').raw;
	assert.equal(saved.mode, 'admin');
	assert.deepEqual(saved.scopes, ['schedule:read', 'assignments:self']);
	assert.deepEqual(saved.participant, { participantId: 'p-1', displayName: 'Jordan Overseer' });
	online.shell.unmount();

	net.offline = true;
	const offline = await mountWithOffline(t, { offlineHelper, fetchHandler });
	assert.deepEqual(offline.shell.getScopes(), ['schedule:read', 'assignments:self']);
	assert.equal(offline.navLabels().includes('Maps'), false, 'the last /me decides the sections, not the pairing');
	await offline.openSettings();
	assert.ok(offline.content.textContent.includes('Signed in as Coordinator.'));
	assert.ok(offline.content.textContent.includes('Linked to Jordan Overseer.'));
	offline.shell.unmount();
});

test('after a start without a connection, Refresh loads the other sections once WordPress answers', async (t) => {
	const offlineHelper = createOfflineHelper();
	const net = { offline: false };
	const scopes = ['schedule:read', 'assignments:self', 'participants:read'];
	const fetchHandler = adminFetch(net, { meScopes: scopes });
	const online = await mountWithOffline(t, { offlineHelper, fetchHandler, scopes });
	await waitFor(() => offlineHelper.snapshots.has('assignments'), 'the saved overview');
	assert.ok(online.navLabels().includes('Directory'));
	online.shell.unmount();

	net.offline = true;
	net.requests.length = 0;
	const shell = await mountWithOffline(t, { offlineHelper, fetchHandler, scopes });
	assert.equal(shell.navLabels().includes('Directory'), false, 'only the saved sections while offline');
	assert.ok(shell.content.querySelector('.clm-offline-banner'));
	assert.equal(shell.navLabels().includes('Maps'), false, 'the failed territory-servant read adds no Territory while offline');

	// Still offline: Refresh keeps the saved sections and says nothing is wrong.
	net.requests.length = 0;
	shell.refresh();
	await waitFor(() => net.requests.includes('assignments'), 'the overview asked for again');
	await waitFor(() => Boolean(shell.content.querySelector('.clm-offline-banner')), 'the saved overview again');
	assert.equal(shell.navLabels().includes('Directory'), false);

	// Back online: the same button brings the rest.
	net.offline = false;
	net.requests.length = 0;
	shell.refresh();
	await waitFor(() => shell.navLabels().includes('Directory'), 'the Directory section');
	assert.ok(net.requests.includes('me'));
	assert.ok(net.requests.includes('territory-servant'));
	await waitFor(() => shell.content.querySelector('.clm-offline-banner') === null && shell.content.textContent.includes('Midweek Bible Reading'), 'the live overview');
	shell.shell.unmount();
});

test('the students\' slips are shown but never kept in the saved copy', async (t) => {
	const offlineHelper = createOfflineHelper();
	const slip = {
		weekId: 'week-slip',
		partId: 'part-slip',
		partNumber: 4,
		title: 'Starting a Conversation',
		classroom: 'main',
		classroomLabel: 'Main hall',
		studentName: 'Sis Amy Student',
		assistantName: null,
		month: 1,
		year: 2030,
		message: 'Name: Sis Amy Student',
		fingerprint: 'ab12',
	};
	const answer = sampleSchedulePayload();
	for (const week of answer.weeks) week.studentSlips = [slip];
	const net = { offline: false };
	const shell = await mountWithOffline(t, { offlineHelper, fetchHandler: adminFetch(net, { routes: { schedule: () => json(answer) } }) });
	await waitFor(() => offlineHelper.snapshots.has('schedule'), 'the saved schedule');
	const { raw } = offlineHelper.snapshots.get('schedule');
	assert.equal(JSON.stringify(raw).includes('Amy Student'), false);
	assert.deepEqual(raw, sampleSchedulePayload(), 'the rest is kept as it was sent');
	shell.clickNav('Schedule');
	await waitFor(() => shell.content.textContent.includes('Student assignment slips (S-89)'), 'the slips on the page');
	assert.ok(shell.content.textContent.includes('Sis Amy Student'));
	shell.shell.unmount();
});

test('Save maps saves the cards not saved yet first, twenty at a time', async (t) => {
	const offlineHelper = createOfflineHelper();
	const net = { offline: false };
	const cards = Array.from({ length: 25 }, (_, index) => territoryCard(index + 1));
	const shell = await mountWithOffline(t, { offlineHelper, fetchHandler: adminFetch(net, { cards }) });
	shell.clickNav('Maps');
	await waitFor(() => Boolean(buttonNamed(shell.content, 'Save maps for offline use')), 'the Save maps button');
	assert.ok(shell.content.textContent.includes('Saves 20 S-12 maps at a time'));

	buttonNamed(shell.content, 'Save maps for offline use').click();
	await waitFor(() => shell.content.textContent.includes('Saved 20 maps for offline viewing.'), 'the first twenty');
	assert.equal(offlineHelper.maps.size, 20);

	buttonNamed(shell.content, 'Save maps for offline use').click();
	await waitFor(() => shell.content.textContent.includes('Saved 5 maps for offline viewing.'), 'the other five');
	assert.equal(offlineHelper.maps.size, 25);
	assert.ok(offlineHelper.maps.has('terr-25'));
	shell.shell.unmount();
});

test('maps that fail to save while More is open post nothing there, and Territory says so on return', async (t) => {
	const offlineHelper = createOfflineHelper();
	const net = { offline: false };
	const messages = [];
	let releaseCard = null;
	const shell = await mountWithOffline(t, {
		offlineHelper,
		messages,
		fetchHandler: adminFetch(net, {
			cards: [territoryCard(1)],
			routes: {
				'territory-cards/terr-1': () => new Promise((resolve) => {
					releaseCard = resolve;
				}).then(() => json({ code: 'rest_no_route', message: 'The card is gone.' }, 404)),
			},
		}),
	});
	shell.clickNav('Maps');
	await waitFor(() => Boolean(buttonNamed(shell.content, 'Save maps for offline use')), 'the Save maps button');
	buttonNamed(shell.content, 'Save maps for offline use').click();
	await waitFor(() => typeof releaseCard === 'function', 'the first card read');
	// Saving maps leaves the bar usable: the person moves to More meanwhile.
	shell.clickNav('More');
	const item = shell.content.querySelector('.clm-more-item');
	item.focus();
	const posted = messages.length;
	releaseCard();
	await waitFor(() => net.requests.filter((route) => route === 'territory-cards/terr-1').length === 1, 'the card answered');
	await new Promise((resolve) => setTimeout(resolve, 40));
	assert.deepEqual(messages.slice(posted).filter(([, kind]) => kind === 'error'), [], 'no error on More');
	assert.equal(shell.doc.activeElement.dataset.clmMoreTarget, item.dataset.clmMoreTarget, 'the focus stays on More');

	shell.clickNav('Maps');
	await waitFor(() => shell.content.textContent.includes('The card is gone.'), 'the failure on Territory');
	shell.shell.unmount();
});

test('Back from a card opened from its saved map lists the downloaded cards', async (t) => {
	const offlineHelper = createOfflineHelper();
	const net = { offline: false };
	const cards = [territoryCard(1), territoryCard(2)];
	const shell = await mountWithOffline(t, { offlineHelper, fetchHandler: adminFetch(net, { cards }) });
	shell.clickNav('Maps');
	await waitFor(() => Boolean(buttonNamed(shell.content, 'Save maps for offline use')), 'the Save maps button');
	buttonNamed(shell.content, 'Save maps for offline use').click();
	await waitFor(() => shell.content.textContent.includes('Saved 2 maps for offline viewing.'), 'both maps saved');

	// The connection goes while the list is on screen.
	net.offline = true;
	buttonNamed(shell.content, 'Preview card').click();
	await waitFor(() => shell.content.querySelector('img') !== null, 'the saved map');
	assert.ok(shell.content.querySelector('.clm-offline-banner'));
	assert.equal(document.activeElement, shell.content.querySelector('h2'), 'the title of the saved card has the focus');

	buttonNamed(shell.content, 'Back to territory cards').click();
	assert.equal(document.activeElement, buttonNamed(shell.content, 'Open saved map'), 'and then its button in the saved list');
	assert.ok(shell.content.textContent.includes('Downloaded territory cards'));
	assert.equal(shell.content.textContent.includes('No territory maps are saved on this device.'), false);
	assert.equal([...shell.content.querySelectorAll('button')].filter((button) => button.textContent === 'Open saved map').length, 2);
	shell.shell.unmount();
});

test('downloaded maps are kept while the territory servant answer is unknown', async (t) => {
	const scopes = ['schedule:read', 'assignments:self'];
	// WordPress could not say (a passing failure): the maps must not be deleted on a guess.
	const unknown = createOfflineHelper();
	const first = await mountWithOffline(t, {
		offlineHelper: unknown,
		fetchHandler: adminFetch({ offline: false }, { meScopes: scopes, servant: () => json({ code: 'internal_error', message: 'Try again.' }, 500) }),
		scopes,
	});
	assert.equal(unknown.calls.pruned.at(-1).isServant, true);
	first.shell.unmount();

	// A definite answer (no such tools on this site) still clears them.
	const definite = createOfflineHelper();
	const second = await mountWithOffline(t, {
		offlineHelper: definite,
		fetchHandler: adminFetch({ offline: false }, { meScopes: scopes }),
		scopes,
	});
	assert.equal(definite.calls.pruned.at(-1).isServant, false);
	second.shell.unmount();
});

test('turning the saved copy off erases the maps and hides Save maps; deleting maps asks first', async (t) => {
	const offlineHelper = createOfflineHelper();
	const net = { offline: false };
	const cards = [territoryCard(1)];
	const shell = await mountWithOffline(t, { offlineHelper, fetchHandler: adminFetch(net, { cards }) });
	shell.clickNav('Maps');
	await waitFor(() => Boolean(buttonNamed(shell.content, 'Save maps for offline use')), 'the Save maps button');
	buttonNamed(shell.content, 'Save maps for offline use').click();
	await waitFor(() => shell.content.textContent.includes('Saved 1 map for offline viewing.'), 'the map saved');

	await shell.openSettings();
	buttonNamed(shell.content, 'Delete downloaded maps').click();
	assert.equal(offlineHelper.calls.clearedMaps, 0, 'nothing is deleted before the answer');
	assert.equal(offlineHelper.maps.size, 1);
	buttonNamed(shell.doc, 'Close').click();
	assert.equal(offlineHelper.maps.size, 1, 'Close keeps the maps');
	buttonNamed(shell.content, 'Delete downloaded maps').click();
	shell.dialogButton('Delete downloaded maps').click();
	await waitFor(() => offlineHelper.calls.clearedMaps === 1, 'the maps deleted');

	// Save one again, then turn the saved copy off.
	shell.clickNav('Maps');
	await waitFor(() => Boolean(buttonNamed(shell.content, 'Save maps for offline use')), 'the Save maps button again');
	buttonNamed(shell.content, 'Save maps for offline use').click();
	await waitFor(() => offlineHelper.maps.size === 1, 'the map saved again');
	await shell.openSettings();
	const toggle = shell.content.querySelector('.clm-storage-toggle input[type="checkbox"]');
	toggle.checked = false;
	toggle.dispatchEvent(new shell.doc.defaultView.Event('change', { bubbles: true }));
	await waitFor(() => Boolean(shell.doc.querySelector('.clm-admin-dialog')), 'disable offline copy confirmation dialog');
	assert.equal(offlineHelper.calls.clearedAll, 0, 'nothing erased until confirmed');
	shell.dialogButton('Turn off and erase').click();
	await waitFor(() => offlineHelper.calls.clearedAll === 1, 'everything saved erased');
	assert.equal(offlineHelper.maps.size, 0);
	shell.clickNav('Maps');
	await waitFor(() => shell.content.textContent.includes('territory cards'), 'the territory list');
	assert.equal(buttonNamed(shell.content, 'Save maps for offline use'), undefined, 'no Save maps while the saved copy is off');
	shell.shell.unmount();
});

/* ---------------- The app-shell service worker ---------------------- */

const SHELL_HTML = `<!doctype html><html><head>
	<link rel="canonical" href="${origin}/clm/app/">
	<link rel="manifest" href="${origin}/clm/app/manifest">
	<link rel="icon" href="${origin}/wp-content/plugins/clm-overseer-suite/assets/participant-app-icon.svg" type="image/svg+xml">
	<link rel="apple-touch-icon" sizes="180x180" href="${origin}/wp-content/plugins/clm-overseer-suite/assets/participant-app-icon-180.png">
	<link rel="stylesheet" href="${origin}/wp-content/plugins/clm-overseer-suite/assets/participant-web-app.css?ver=0.1.217">
	<link rel="modulepreload" nonce="test-nonce" href="${origin}/clm/app/app">
	<link rel="modulepreload" nonce="test-nonce" href="${origin}/clm/app/core">
	<link rel="stylesheet" href="https://elsewhere.example/assets/participant-web-app.css">
	<link rel="stylesheet" href="${origin}/wp-content/themes/some-theme/style.css">
	</head><body><a href="#clm-participant-content">Skip</a>
	<main data-rest-root="${origin}/wp-json/clm-mobile/v1/"></main>
	<script type="module" src="${origin}/clm/app/app"></script></body></html>`;

/** The worker in a sandbox, with a network, Cache Storage and timers the test controls. */
function loadServiceWorker() {
	const swSource = readFileSync(new URL('../assets/participant-service-worker.js', import.meta.url), 'utf8');
	const cacheStore = new Map();
	const listeners = new Map();
	const timers = [];
	// `holds` keeps one address waiting; `statusFor` answers an address with another status.
	const net = {
		online: true,
		hold: null,
		holds: new Map(),
		statusFor: () => 200,
		failPut: false,
		fetched: [],
		serial: 0,
		inFlight: 0,
		mostInFlight: 0,
	};

	const cachesApi = {
		async open(name) {
			if (!cacheStore.has(name)) cacheStore.set(name, new Map());
			const entries = cacheStore.get(name);
			return {
				async put(req, res) {
					if (net.failPut) throw new Error('QuotaExceededError');
					entries.set(typeof req === 'string' ? req : req.url, res);
				},
				async match(req, { ignoreSearch = false } = {}) {
					const key = typeof req === 'string' ? req : req.url;
					if (entries.has(key)) return entries.get(key);
					if (ignoreSearch) {
						const bare = key.split('?')[0];
						for (const [k, v] of entries) {
							if (k.split('?')[0] === bare) return v;
						}
					}
					return undefined;
				},
			};
		},
		async keys() {
			return [...cacheStore.keys()];
		},
		async delete(key) {
			return cacheStore.delete(key);
		},
	};

	const context = {
		URL,
		caches: cachesApi,
		setTimeout: (fn) => timers.push(fn),
		clearTimeout: (id) => {
			if (id) timers[id - 1] = null;
		},
		fetch: async (req) => {
			const url = typeof req === 'string' ? req : req.url;
			net.fetched.push(url);
			net.inFlight += 1;
			net.mostInFlight = Math.max(net.mostInFlight, net.inFlight);
			try {
				await Promise.resolve();
				if (net.hold) await net.hold;
				if (net.holds.has(url)) await net.holds.get(url);
				if (!net.online) throw new TypeError('Network offline');
				const status = net.statusFor(url);
				net.serial += 1;
				return {
					status,
					type: 'basic',
					url,
					serial: net.serial,
					// The hosting provider's refusal is a web page; everything else here is the shell.
					headers: { get: () => 'text/html; charset=UTF-8' },
					clone() {
						return { ...this };
					},
					async text() {
						return url === `${origin}/clm/app/` ? SHELL_HTML : '';
					},
				};
			} finally {
				net.inFlight -= 1;
			}
		},
		self: null,
	};
	context.self = {
		location: { origin, href: `${origin}/clm/app/service-worker` },
		registration: { scope: `${origin}/clm/app/` },
		addEventListener(type, fn) {
			listeners.set(type, fn);
		},
		skipWaiting: async () => {},
		clients: { claim: async () => {} },
	};
	vm.runInNewContext(swSource, context);

	const lifecycle = async (type) => {
		const waited = [];
		listeners.get(type)({ waitUntil: (p) => waited.push(p) });
		await Promise.all(waited);
	};
	return {
		cacheStore,
		net,
		install: () => lifecycle('install'),
		activate: () => lifecycle('activate'),
		/**
		 * A page's GET: the answer (null when the worker leaves it alone) and what it keeps
		 * working on. `client` names the page asking (for a page load, the page it opens).
		 */
		get(url, mode = 'no-cors', client = '') {
			let answer = null;
			const waited = [];
			listeners.get('fetch')({
				request: { method: 'GET', url, mode },
				clientId: mode === 'navigate' ? '' : client,
				resultingClientId: mode === 'navigate' ? client : '',
				respondWith(p) {
					answer = p;
				},
				waitUntil: (p) => waited.push(p),
			});
			return { answer, settled: Promise.all(waited) };
		},
		rawFetch: (request) => {
			let responded = false;
			listeners.get('fetch')({ request, respondWith() { responded = true; }, waitUntil() {} });
			return responded;
		},
		/** Let the time a shell request waits for the network run out. */
		async runTimers() {
			await new Promise((resolve) => setImmediate(resolve));
			for (const fn of timers.splice(0)) fn?.();
		},
		savedSerial: (url) => cacheStore.get('clm-app-shell-v1')?.get(url)?.serial,
	};
}

/** Whether a promise has settled by the time everything already under way has run. */
async function hasSettled(promise) {
	let settled = false;
	promise.then(
		() => {
			settled = true;
		},
		() => {
			settled = true;
		}
	);
	await new Promise((resolve) => setImmediate(resolve));
	return settled;
}

/** A gate that keeps the network waiting until it is opened. */
function gate() {
	let open;
	const closed = new Promise((resolve) => {
		open = resolve;
	});
	return { closed, open };
}

test('service worker caches allowlisted shell assets offline and never touches API or WP routes', async () => {
	const worker = loadServiceWorker();
	await worker.install();
	const shellCache = worker.cacheStore.get('clm-app-shell-v1');
	assert.ok(shellCache.has(`${origin}/clm/app/`));
	assert.ok(shellCache.has(`${origin}/clm/app/app`));
	// Nothing outside the allowlist is saved, whatever the page links to.
	for (const key of shellCache.keys()) {
		assert.equal(key.startsWith(origin), true, key);
		assert.equal(key.includes('/themes/'), false, key);
	}

	// Non-allowlisted URLs MUST NOT call respondWith.
	for (const ignored of [
		{ method: 'GET', url: `${origin}/wp-json/clm-mobile/v1/assignments`, mode: 'cors' },
		{ method: 'GET', url: `${origin}/wp-json/wp/v2/posts`, mode: 'cors' },
		{ method: 'GET', url: `${origin}/wp-admin/admin-ajax.php`, mode: 'same-origin' },
		{ method: 'POST', url: `${origin}/clm/app/app`, mode: 'same-origin' },
		{ method: 'GET', url: 'https://evil.example/clm/app/', mode: 'cors' },
	]) {
		assert.equal(worker.rawFetch(ignored), false, `SW must never intercept ${ignored.method} ${ignored.url}`);
	}

	// Online fetch caches versioned stylesheet; offline fetch falls back with ignoreSearch.
	const online = worker.get(`${origin}/wp-content/plugins/clm-overseer-suite/assets/participant-web-app.css?ver=0.1.215`);
	assert.ok(online.answer);
	await online.answer;
	await online.settled;

	worker.net.online = false;
	const cachedCss = await worker.get(`${origin}/wp-content/plugins/clm-overseer-suite/assets/participant-web-app.css?ver=0.1.216`).answer;
	assert.equal(cachedCss.status, 200);
});

test('service worker install alone saves everything a participant offline start needs and skips admin and admin-ops', async () => {
	const worker = loadServiceWorker();
	await worker.install();
	assert.equal(worker.net.fetched.includes(`${origin}/clm/app/admin`), false, 'a new install must not fetch admin');
	assert.equal(worker.net.fetched.includes(`${origin}/clm/app/admin-ops`), false, 'a new install must not fetch admin-ops');
	const shellCache = worker.cacheStore.get('clm-app-shell-v1');
	assert.equal(shellCache.has(`${origin}/clm/app/admin`), false);
	assert.equal(shellCache.has(`${origin}/clm/app/admin-ops`), false);
	worker.net.online = false;
	const assets = `${origin}/wp-content/plugins/clm-overseer-suite/assets`;
	for (const url of [
		`${origin}/clm/app/app`,
		`${origin}/clm/app/core`,
		`${origin}/clm/app/manifest`,
		`${assets}/participant-web-app.css?ver=0.1.217`,
		`${assets}/participant-app-icon.svg`,
		`${assets}/participant-app-icon-180.png`,
	]) {
		const response = await worker.get(url).answer;
		assert.equal(response.status, 200, url);
		assert.equal(response.url, url, url);
	}
	const page = await worker.get(`${origin}/clm/app/`, 'navigate').answer;
	assert.equal(page.url, `${origin}/clm/app/`);
});

test('service worker saves admin and admin-ops on demand and then keeps them up to date with the set', async () => {
	const worker = loadServiceWorker();
	await worker.install();
	const admin = `${origin}/clm/app/admin`;
	const adminOps = `${origin}/clm/app/admin-ops`;
	const core = `${origin}/clm/app/core`;

	// A new install skips both admin and admin-ops.
	assert.equal(worker.net.fetched.includes(admin), false);
	assert.equal(worker.net.fetched.includes(adminOps), false);
	assert.equal(worker.savedSerial(admin), undefined);
	assert.equal(worker.savedSerial(adminOps), undefined);

	// Paired admin device imports ./admin and ./admin-ops on demand.
	const adminFetch = worker.get(admin, 'cors', 'admin-page');
	assert.equal((await adminFetch.answer).status, 200);
	await adminFetch.settled;
	const adminOpsFetch = worker.get(adminOps, 'cors', 'admin-page');
	assert.equal((await adminOpsFetch.answer).status, 200);
	await adminOpsFetch.settled;

	const cachedAdminSerial = worker.savedSerial(admin);
	const cachedAdminOpsSerial = worker.savedSerial(adminOps);
	const cachedCoreSerial = worker.savedSerial(core);
	assert.ok(cachedAdminSerial > 0);
	assert.ok(cachedAdminOpsSerial > 0);

	// Subsequent refreshShell() (e.g., SW update) detects cached admin and admin-ops and refreshes them with bounded concurrency.
	worker.net.fetched.length = 0;
	worker.net.mostInFlight = 0;
	await worker.install();
	assert.ok(worker.net.mostInFlight >= 2 && worker.net.mostInFlight <= 3, `expected bounded concurrency 2-3, got ${worker.net.mostInFlight}`);
	assert.equal(worker.net.fetched.includes(admin), true);
	assert.equal(worker.net.fetched.includes(adminOps), true);
	assert.ok(worker.savedSerial(admin) > cachedAdminSerial);
	assert.ok(worker.savedSerial(adminOps) > cachedAdminOpsSerial);
	assert.ok(worker.savedSerial(core) > cachedCoreSerial);

	// If admin-ops fails during a paired-admin refresh, the whole update aborts atomically.
	const beforeFailure = new Map(worker.cacheStore.get('clm-app-shell-v1'));
	worker.net.statusFor = (url) => (url === adminOps ? 503 : 200);
	await worker.install();
	assert.deepEqual(new Map(worker.cacheStore.get('clm-app-shell-v1')), beforeFailure);

	// Cached admin modules remain available offline.
	worker.net.statusFor = () => 200;
	worker.net.online = false;
	assert.equal((await worker.get(admin, 'cors', 'offline-admin').answer).status, 200);
	assert.equal((await worker.get(adminOps, 'cors', 'offline-admin').answer).status, 200);
});

test('a publisher device skips admin-ops until used, then keeps it in step with the core across a plugin update', async () => {
	// A publisher never loads ./admin, and only loads ./admin-ops when opening
	// Pioneer hours, the auxiliary pioneer application or a group overseer's reports.
	const worker = loadServiceWorker();
	await worker.install();
	const shell = `${origin}/clm/app/`;
	const app = `${origin}/clm/app/app`;
	const core = `${origin}/clm/app/core`;
	const admin = `${origin}/clm/app/admin`;
	const adminOps = `${origin}/clm/app/admin-ops`;
	assert.equal(worker.savedSerial(admin), undefined);
	assert.equal(worker.savedSerial(adminOps), undefined);

	// Before admin-ops is opened, a background refresh does not fetch admin or admin-ops.
	worker.net.fetched.length = 0;
	const regularVisit = worker.get(shell, 'navigate', 'regular-publisher');
	await regularVisit.answer;
	await regularVisit.settled;
	assert.equal(worker.net.fetched.includes(admin), false, 'regular publisher refresh must not fetch admin');
	assert.equal(worker.net.fetched.includes(adminOps), false, 'regular publisher refresh must not fetch admin-ops');

	// Once the publisher opens an embedded operations section, ./admin-ops is fetched and cached on demand.
	const opsDemand = worker.get(adminOps, 'cors', 'regular-publisher');
	assert.equal((await opsDemand.answer).status, 200);
	await opsDemand.settled;
	const before = { app: worker.savedSerial(app), core: worker.savedSerial(core), ops: worker.savedSerial(adminOps) };
	assert.ok(before.ops > 0);
	assert.equal(worker.savedSerial(admin), undefined);

	// After a plugin update the page is opened with a weak signal: the saved copy answers immediately.
	const slow = gate();
	worker.net.holds.set(shell, slow.closed);
	worker.net.fetched.length = 0;
	const pageRequest = worker.get(shell, 'navigate', 'publisher-page');
	assert.equal((await pageRequest.answer).serial, worker.savedSerial(shell));
	// That load gets the saved admin-ops, as it gets the saved core.
	assert.equal((await worker.get(adminOps, 'cors', 'publisher-page').answer).serial, before.ops);

	// When the network answers, admin-ops is brought up to date atomically with the script and the core.
	slow.open();
	await pageRequest.settled;
	assert.ok(worker.savedSerial(app) > before.app);
	assert.ok(worker.savedSerial(core) > before.core);
	assert.ok(worker.savedSerial(adminOps) > before.ops, 'admin-ops must not stay older than the core');
	assert.equal(worker.net.fetched.includes(admin), false, 'a publisher device never downloads the administrator script');
	assert.equal(worker.savedSerial(admin), undefined);

	// A failed admin-ops download leaves the whole saved set as it was.
	const kept = new Map(worker.cacheStore.get('clm-app-shell-v1'));
	worker.net.statusFor = (url) => (url === adminOps ? 503 : 200);
	await worker.install();
	assert.deepEqual(new Map(worker.cacheStore.get('clm-app-shell-v1')), kept);
});

test('a device set up before the administrator script became optional keeps all six files up to date', async () => {
	const worker = loadServiceWorker();
	// The older worker saved all six at install, under the same cache name.
	const old = new Map();
	for (const rel of ['', 'app', 'core', 'admin', 'admin-ops', 'manifest']) {
		old.set(`${origin}/clm/app/${rel}`, { status: 200, type: 'basic', url: `${origin}/clm/app/${rel}`, serial: 0 });
	}
	worker.cacheStore.set('clm-app-shell-v1', old);
	await worker.install();
	for (const rel of ['', 'app', 'core', 'admin', 'admin-ops', 'manifest']) {
		assert.ok(worker.savedSerial(`${origin}/clm/app/${rel}`) > 0, rel);
	}
});

test('service worker activate deletes only its own older caches', async () => {
	const worker = loadServiceWorker();
	await worker.install();
	worker.cacheStore.set('another-plugin-offline-pages', new Map([['x', {}]]));
	worker.cacheStore.set('clm-app-shell-v0', new Map([['old', {}]]));
	await worker.activate();
	assert.deepEqual([...worker.cacheStore.keys()].sort(), ['another-plugin-offline-pages', 'clm-app-shell-v1']);
});

test('service worker still answers from the network when an uncached answer cannot be saved', async () => {
	const worker = loadServiceWorker();
	worker.net.failPut = true;
	const request = worker.get(`${origin}/clm/app/app`);
	const response = await request.answer;
	await request.settled;
	assert.equal(response.status, 200, 'the fresh network answer is still returned when cache.put fails');
});

test('service worker answers immediately from the saved shell when the network is silent, and saves the late answer', async () => {
	const worker = loadServiceWorker();
	await worker.install();
	const url = `${origin}/clm/app/app`;
	const saved = worker.cacheStore.get('clm-app-shell-v1').get(url);
	let release;
	worker.net.hold = new Promise((resolve) => {
		release = resolve;
	});
	const request = worker.get(url);
	const response = await request.answer;
	assert.equal(response.serial, saved.serial, 'the saved copy answers immediately without waiting for a timeout');

	release();
	await request.settled;
	assert.ok(worker.cacheStore.get('clm-app-shell-v1').get(url).serial > saved.serial, 'the late network answer replaced the saved copy');

	// With nothing saved, the request simply waits for the network.
	const fresh = loadServiceWorker();
	let releaseFresh;
	fresh.net.hold = new Promise((resolve) => {
		releaseFresh = resolve;
	});
	const first = fresh.get(url);
	assert.equal(await hasSettled(first.answer), false, 'an uncached request waits for the network');
	releaseFresh();
	assert.equal((await first.answer).url, url);
});

for (const client of ['page-1', '']) {
	const named = client ? 'a browser that names the page' : 'a browser that does not name the page';

	test(`service worker: a page loaded from the network waits for the network for its scripts (${named})`, async () => {
		const worker = loadServiceWorker();
		await worker.install();
		const shell = `${origin}/clm/app/`;
		const app = `${origin}/clm/app/app`;
		const core = `${origin}/clm/app/core`;
		const savedApp = worker.savedSerial(app);
		const savedCore = worker.savedSerial(core);

		// When the HTML shell is not cached, the page loads from the network and its scripts follow it.
		worker.cacheStore.get('clm-app-shell-v1').delete(shell);
		const page = await worker.get(shell, 'navigate', client).answer;
		assert.ok(page.serial > savedApp, 'the page came from the network');
		const newApp = await worker.get(app, 'cors', client).answer;
		assert.ok(newApp.serial > savedApp, 'the app script came from the network');

		// The core is slow. A newer app script beside the older saved core would not start.
		const slow = gate();
		worker.net.holds.set(core, slow.closed);
		const coreRequest = worker.get(core, 'cors', client);
		await worker.runTimers();
		assert.equal(await hasSettled(coreRequest.answer), false, 'the saved core does not answer while the network is slow');
		slow.open();
		const newCore = await coreRequest.answer;
		assert.ok(newCore.serial > savedCore, 'the core came from the network too');

		// Only a network that fails, or refuses, falls back to the saved file.
		await coreRequest.settled;
		const refreshed = worker.savedSerial(core);
		worker.net.online = false;
		assert.equal((await worker.get(core, 'cors', client).answer).serial, refreshed);
	});

	test(`service worker: a page opened from the saved copy gets its saved scripts straight away (${named})`, async () => {
		const worker = loadServiceWorker();
		await worker.install();
		const shell = `${origin}/clm/app/`;
		const app = `${origin}/clm/app/app`;
		const core = `${origin}/clm/app/core`;
		const saved = { shell: worker.savedSerial(shell), app: worker.savedSerial(app), core: worker.savedSerial(core) };

		// With a populated cache, the saved copy answers immediately even while the network is held.
		const slow = gate();
		worker.net.holds.set(shell, slow.closed);
		const pageRequest = worker.get(shell, 'navigate', client);
		assert.equal((await pageRequest.answer).serial, saved.shell);
		worker.net.fetched.length = 0;
		assert.equal((await worker.get(app, 'cors', client).answer).serial, saved.app, 'the saved app script, though the network would answer');
		assert.equal((await worker.get(core, 'cors', client).answer).serial, saved.core, 'and the saved core beside it');
		assert.deepEqual(worker.net.fetched, [], 'neither waited for, nor asked, the network');

		// When the page's own request is answered at last, the whole saved set is brought up to date.
		slow.open();
		await pageRequest.settled;
		for (const url of [shell, app, core, `${origin}/clm/app/manifest`]) {
			assert.ok(worker.savedSerial(url) > saved.core, url);
		}
		assert.equal(worker.savedSerial(`${origin}/clm/app/admin`), undefined);
		assert.equal(worker.savedSerial(`${origin}/clm/app/admin-ops`), undefined);
		assert.equal(worker.net.fetched.filter((url) => url === app).length, 1);
		assert.equal(worker.net.fetched.includes(shell), false, 'the page is not asked for a second time');
	});
}

test('service worker install fetches with bounded concurrency and sends a refused file again', async () => {
	const worker = loadServiceWorker();
	const core = `${origin}/clm/app/core`;
	let refusals = 1;
	worker.net.statusFor = (url) => {
		if (url !== core || refusals === 0) return 200;
		refusals -= 1;
		return 429;
	};
	const installing = worker.install();
	// The pause before the refused file is sent again.
	await worker.runTimers();
	await installing;
	assert.ok(worker.net.mostInFlight >= 2 && worker.net.mostInFlight <= 3, `expected bounded concurrency 2-3, got ${worker.net.mostInFlight}`);
	assert.equal(worker.net.fetched.filter((url) => url === core).length, 2);
	const shellCache = worker.cacheStore.get('clm-app-shell-v1');
	for (const rel of ['', 'app', 'core', 'manifest']) {
		assert.equal(shellCache.get(`${origin}/clm/app/${rel}`)?.status, 200, rel);
	}
	assert.equal(shellCache.has(`${origin}/clm/app/admin`), false);
	assert.equal(shellCache.has(`${origin}/clm/app/admin-ops`), false);
});

test('service worker install keeps the saved set when one of its files cannot be fetched', async () => {
	const worker = loadServiceWorker();
	await worker.install();
	const before = new Map(worker.cacheStore.get('clm-app-shell-v1'));

	// Refused twice: nothing is replaced, so no newer app script sits beside the older core.
	const core = `${origin}/clm/app/core`;
	worker.net.statusFor = (url) => (url === core ? 429 : 200);
	const installing = worker.install();
	await worker.runTimers();
	await installing;
	assert.deepEqual(new Map(worker.cacheStore.get('clm-app-shell-v1')), before);

	// The same when the network fails part-way, and the worker is still installed.
	worker.net.statusFor = () => 200;
	const stuck = gate();
	worker.net.holds.set(core, stuck.closed);
	const again = worker.install();
	await new Promise((resolve) => setImmediate(resolve));
	worker.net.online = false;
	stuck.open();
	await again;
	assert.deepEqual(new Map(worker.cacheStore.get('clm-app-shell-v1')), before);
});

test('service worker answers from the saved copy when the server refuses or fails', async () => {
	const worker = loadServiceWorker();
	await worker.install();
	const shell = `${origin}/clm/app/`;
	const core = `${origin}/clm/app/core`;
	const saved = { shell: worker.savedSerial(shell), core: worker.savedSerial(core) };

	// A page loaded from the network whose core is answered 503.
	worker.cacheStore.get('clm-app-shell-v1').delete(shell);
	await worker.get(shell, 'navigate', 'page-1').answer;
	worker.net.statusFor = (url) => (url === core ? 503 : 200);
	const answer = await worker.get(core, 'cors', 'page-1').answer;
	assert.equal(answer.status, 200);
	assert.equal(answer.serial, saved.core);

	// A page the hosting provider refuses opens from the saved copy, scripts included.
	worker.cacheStore.get('clm-app-shell-v1').set(shell, { status: 200, type: 'basic', url: shell, serial: saved.shell });
	worker.net.statusFor = () => 429;
	const pageRequest = worker.get(shell, 'navigate', 'page-2');
	const page = await pageRequest.answer;
	assert.equal(page.status, 200);
	worker.net.fetched.length = 0;
	const script = await worker.get(core, 'cors', 'page-2').answer;
	assert.equal(script.serial, saved.core);
	assert.equal(worker.net.fetched.includes(core), false);
	await worker.runTimers();
	await pageRequest.settled;

	// With nothing saved, the refusal itself is the answer.
	const fresh = loadServiceWorker();
	fresh.net.statusFor = () => 503;
	assert.equal((await fresh.get(core, 'cors', 'page-1').answer).status, 503);
});

const UNREACHABLE = 'This device is offline or could not reach WordPress. Check the connection, then try again.';

test('offline, Territory keeps the cards it loaded and says why, never "Failed to fetch"', async (t) => {
	const offlineHelper = createOfflineHelper();
	const net = { offline: false };
	const messages = [];
	const cards = [territoryCard(7), territoryCard(8, { locality: 'Lowlands' })];
	const shell = await mountWithOffline(t, { offlineHelper, fetchHandler: adminFetch(net, { cards }), messages });

	// Nothing was loaded yet: the section says it needs a connection.
	net.offline = true;
	shell.clickNav('Maps');
	await waitFor(() => shell.content.textContent.includes('Territory cards need a connection.'), 'the offline note');
	assert.deepEqual(messages.at(-1), [UNREACHABLE, 'error']);

	// Loaded while online, then Refresh without a connection: the cards stay.
	net.offline = false;
	shell.refresh();
	await waitFor(() => shell.content.textContent.includes('Lowlands'), 'the cards');
	const loaded = shell.content.textContent;
	net.offline = true;
	shell.refresh();
	await waitFor(() => /loaded earlier/.test(messages.at(-1)?.[0] ?? ''), 'the kept cards');
	// A warning: it stays until it is dismissed or a load succeeds.
	assert.equal(messages.at(-1)[1], 'warning');
	assert.ok(shell.content.textContent.includes('Hollybank'));
	assert.ok(shell.content.textContent.includes('Lowlands'));
	assert.equal(shell.content.textContent, loaded);
	assert.ok(messages.every(([text]) => !/Failed to fetch|Load failed/.test(text)));
	shell.shell.unmount();
});

test('offline, Directory keeps what it showed on Refresh, and a section that cannot load never says it was updated', async (t) => {
	const offlineHelper = createOfflineHelper();
	const net = { offline: false };
	const messages = [];
	const scopes = ['schedule:read', 'assignments:self', 'participants:read'];
	const fetchHandler = adminFetch(net, {
		meScopes: scopes,
		routes: {
			participants: () => json({
				groups: [{ id: 1, label: 'Group 1' }],
				participants: [{ id: 'p-1', groupId: 1, firstName: 'Jordan', lastName: 'Overseer', displayName: 'Jordan Overseer', gender: 'M' }],
			}),
		},
	});
	const shell = await mountWithOffline(t, { offlineHelper, fetchHandler, scopes, messages });

	// Opened for the first time without a connection: its own error, nothing else.
	net.offline = true;
	shell.clickNav('Directory');
	await waitFor(() => shell.content.textContent.includes('Directory unavailable.'), 'the Directory error');
	assert.ok(shell.content.textContent.includes(UNREACHABLE));
	assert.ok(!shell.content.textContent.includes('Failed to fetch'));
	// Said in plain words, without this app's own error code after it.
	assert.ok(!shell.content.textContent.includes('local_'));
	assert.deepEqual(messages.at(-1), [UNREACHABLE, 'error']);
	assert.ok(!messages.some(([text]) => text === 'Directory updated.'));

	// Loaded, then Refresh offline: the list stays, with a note that says why.
	net.offline = false;
	shell.refresh();
	await waitFor(() => messages.at(-1)?.[0] === 'Directory updated.', 'the Directory');
	assert.ok(shell.content.textContent.includes('Jordan Overseer'));
	net.offline = true;
	shell.refresh();
	await waitFor(() => /loaded earlier/.test(messages.at(-1)?.[0] ?? ''), 'the kept Directory');
	assert.ok(shell.content.textContent.includes('Jordan Overseer'));
	assert.ok(!shell.content.textContent.includes('Directory unavailable.'));

	// A section left behind is not brought back: Overview, then Directory offline, shows the error.
	shell.clickNav('Overview');
	await waitFor(() => Boolean(shell.content.querySelector('.clm-offline-banner')), 'the saved Overview');
	await waitFor(() => [...shell.doc.querySelectorAll('#clm-admin-nav button')].every((button) => !button.disabled), 'the Overview to finish');
	shell.clickNav('Directory');
	await waitFor(() => shell.content.textContent.includes('Directory unavailable.'), 'the Directory error again');
	assert.ok(!shell.content.textContent.includes('Jordan Overseer'));
	shell.shell.unmount();
});

test('Admin Settings Keep a saved copy asks for confirmation with saved copy and maps, restores focus on cancel, and disables immediately when empty', async (t) => {
	const offlineHelper = createOfflineHelper();
	await offlineHelper.api.saveSnapshot('overview', { ok: true, payload: 'saved-overview-data' });
	await offlineHelper.api.saveMap({ territoryId: 'terr-1', number: '1', locality: 'Hollybank' }, new Uint8Array([1, 2, 3, 4]));
	await offlineHelper.api.saveMap({ territoryId: 'terr-2', number: '2', locality: 'Lowlands' }, new Uint8Array([5, 6, 7, 8]));
	const net = { offline: false };
	const messages = [];
	const shell = await mountWithOffline(t, {
		offlineHelper,
		fetchHandler: adminFetch(net, { cards: [] }),
		messages,
	});

	shell.clickNav('More');
	await waitFor(() => Boolean(shell.content.querySelector('button[data-clm-more-target="settings"]')), 'Settings row in More');
	shell.content.querySelector('button[data-clm-more-target="settings"]').click();
	await waitFor(() => Boolean(shell.content.querySelector('.clm-storage-toggle input[type="checkbox"]')), 'offline copy checkbox');

	const checkbox = shell.content.querySelector('.clm-storage-toggle input[type="checkbox"]');
	assert.equal(checkbox.checked, true);

	// Unchecking with saved copy and maps keeps checkbox checked and opens danger confirmation dialog.
	checkbox.focus();
	checkbox.checked = false;
	checkbox.dispatchEvent(new shell.doc.defaultView.Event('change', { bubbles: true }));
	await waitFor(() => Boolean(shell.doc.querySelector('.clm-admin-dialog')), 'disable offline copy confirmation dialog');
	assert.equal(checkbox.checked, true, 'checkbox stays checked while dialog is open');
	assert.equal(offlineHelper.api.isEnabled(), true, 'setting stays enabled before confirmation');

	const dialog = shell.doc.querySelector('.clm-admin-dialog');
	assert.equal(dialog.querySelector('h2')?.textContent, 'Turn off offline copy?');
	assert.match(dialog.textContent, /saved copy \(/);
	assert.match(dialog.textContent, /2 downloaded territory maps \(/);
	assert.match(dialog.textContent, /network connection/);
	const confirmBtn = shell.dialogButton('Turn off and erase');
	assert.ok(confirmBtn?.classList.contains('clm-app-button--danger'), 'confirm button has danger styling');

	// Canceling keeps checkbox checked, preserves data, and restores focus to the checkbox.
	shell.dialogButton('Close').click();
	assert.equal(shell.doc.querySelector('.clm-admin-dialog'), null);
	assert.equal(checkbox.checked, true, 'checkbox remains checked after cancel');
	assert.equal(shell.doc.activeElement, checkbox, 'focus returns to checkbox on cancel');
	assert.equal(offlineHelper.api.isEnabled(), true);
	assert.equal((await offlineHelper.api.stats()).mapCount, 2);

	// Confirming disables offline copy, erases snapshots and maps, updates stats, and announces notice.
	checkbox.checked = false;
	checkbox.dispatchEvent(new shell.doc.defaultView.Event('change', { bubbles: true }));
	await waitFor(() => Boolean(shell.doc.querySelector('.clm-admin-dialog')), 'dialog reopened');
	shell.dialogButton('Turn off and erase').click();
	await waitFor(() => offlineHelper.api.isEnabled() === false, 'offline copy disabled');
	await waitFor(() => shell.doc.querySelector('.clm-admin-dialog') === null, 'dialog closed');
	assert.equal(checkbox.checked, false);
	assert.equal((await offlineHelper.api.stats()).snapshotBytes, 0);
	assert.equal((await offlineHelper.api.stats()).mapCount, 0);
	assert.equal(
		messages.at(-1)?.[0],
		'Offline copy turned off. The saved copy and downloaded maps were erased.'
	);

	// Re-enabling works immediately without a dialog.
	checkbox.checked = true;
	checkbox.dispatchEvent(new shell.doc.defaultView.Event('change', { bubbles: true }));
	await waitFor(() => offlineHelper.api.isEnabled() === true, 'offline copy re-enabled');
	assert.equal(shell.doc.querySelector('.clm-admin-dialog'), null);
	assert.equal(checkbox.checked, true);

	// Turning off when 0 bytes and 0 maps are stored completes immediately without a dialog.
	checkbox.checked = false;
	checkbox.dispatchEvent(new shell.doc.defaultView.Event('change', { bubbles: true }));
	await waitFor(() => offlineHelper.api.isEnabled() === false, 'offline copy disabled immediately when empty');
	assert.equal(shell.doc.querySelector('.clm-admin-dialog'), null, 'no dialog when no data is stored');
	assert.equal(checkbox.checked, false);
	assert.equal(messages.at(-1)?.[0], 'Offline copy turned off.');
	shell.shell.unmount();
});
