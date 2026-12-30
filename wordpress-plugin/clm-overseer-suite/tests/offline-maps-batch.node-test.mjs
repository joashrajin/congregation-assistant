// Saving territory maps for offline use a few at a time, in the participant
// and administrator web apps: the pool is bounded, every finished map is
// listed straight away (so closing the page part-way loses nothing), and a
// refresh that prunes a returned territory is not undone by the batch.
import assert from 'node:assert/strict';
import { createHash, webcrypto } from 'node:crypto';
import { copyFile, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import {
	OFFLINE_MAP_BATCH_CONCURRENCY,
	OFFLINE_MAP_BATCH_LIMIT,
	runBoundedWorkerPool,
} from '../assets/participant-web-core-v1.mjs';

const origin = 'https://example.test';
const deviceId = 'offline-batch-device';

function makeJpeg(seed) {
	return new Uint8Array([
		0xff, 0xd8, 0xff, 0xe0, 0x00, 0x10, 0x4a, 0x46,
		0x49, 0x46, 0x00, 0x01, seed & 0xff, (seed >> 8) & 0xff, 0xff, 0xd9,
	]);
}

function sha256Hex(bytes) {
	return createHash('sha256').update(bytes).digest('hex');
}

function jsonResponse(body, status = 200) {
	return new Response(JSON.stringify(body), {
		status,
		headers: { 'Content-Type': 'application/json' },
	});
}

function delay(ms) {
	return new Promise((resolve) => setTimeout(resolve, ms));
}

async function waitFor(predicate, description, timeoutMs = 20_000) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > timeoutMs) {
			const label = typeof description === 'function' ? description() : description;
			throw new Error(`Timed out waiting for ${label}.`);
		}
		await delay(5);
	}
}

/**
 * Lets the first [count] callers go on only once all of them have come: on a busy machine requests
 * are signed too slowly to be seen in flight together otherwise.
 */
function together(count) {
	let come = 0;
	let release = () => {};
	const all = new Promise((resolve) => { release = resolve; });
	return () => {
		come += 1;
		if (come === count) release();
		return all;
	};
}

/** Twenty maps, one after another, take long on a busy machine, so each is waited for by itself. */
async function waitForEach(total, done, description) {
	for (let number = 1; number <= total; number += 1) {
		await waitFor(() => done() >= number, `${description} ${number} of ${total}`);
	}
}

function makeTerritoryCardSummary(index) {
	return {
		territoryId: `terr-${index}`,
		number: index,
		locality: `Zone ${index}`,
		allocationType: 'service_group',
		allocationPurpose: 'field_service',
		responsibleLabel: 'North Group',
		assignedDate: '2026-10-01',
		estimatedCompletionDate: null,
		hasPreview: true,
	};
}

function makeTerritoryCardDetail(index, jpegBytes, revision, responsibleLabel = 'North Group') {
	return {
		territoryId: `terr-${index}`,
		number: index,
		locality: `Zone ${index}`,
		allocationType: 'service_group',
		allocationPurpose: 'field_service',
		responsibleLabel,
		assignedDate: '2026-10-01',
		estimatedCompletionDate: null,
		mapCard: {
			revision,
			byteSize: jpegBytes.byteLength,
			width: 1600,
			height: 800,
			capturedAt: '2026-09-30 10:00:00',
		},
		highlightedRoads: [`Road ${index}`],
	};
}

test('runBoundedWorkerPool runs at most three at a time and stops starting items after an error', async () => {
	assert.equal(OFFLINE_MAP_BATCH_CONCURRENCY, 3);
	assert.equal(OFFLINE_MAP_BATCH_LIMIT, 20);

	const items = Array.from({ length: 20 }, (_, i) => i + 1);
	let inFlight = 0;
	let maxInFlight = 0;
	const done = [];
	const okOutcome = await runBoundedWorkerPool(
		items,
		async (item) => {
			inFlight += 1;
			if (inFlight > maxInFlight) maxInFlight = inFlight;
			try {
				await delay(5);
				return item % 2 === 0;
			} finally {
				inFlight -= 1;
			}
		},
		{ concurrency: OFFLINE_MAP_BATCH_CONCURRENCY, onItemDone: (info) => done.push(info) }
	);
	assert.deepEqual(okOutcome, { completed: 20, stopped: false, error: null });
	assert.equal(maxInFlight, 3);
	assert.equal(done.length, 20);
	assert.equal(done.filter((info) => info.result).length, 10);
	assert.equal(done.at(-1).completed, 20);
	assert.equal(done.at(-1).total, 20);

	// An error stops new items; the ones in flight finish before the pool returns.
	let started = 0;
	let running = 0;
	const finished = [];
	const failed = await runBoundedWorkerPool(
		items,
		async (item) => {
			started += 1;
			running += 1;
			try {
				if (item === 5) {
					const error = new Error('Rate limited');
					error.status = 429;
					throw error;
				}
				await delay(10);
				finished.push(item);
				return true;
			} finally {
				running -= 1;
			}
		},
		{ concurrency: OFFLINE_MAP_BATCH_CONCURRENCY }
	);
	assert.equal(failed.stopped, true);
	assert.equal(failed.error?.status, 429);
	assert.equal(running, 0, 'nothing is still in flight when the pool returns');
	assert.ok(started < 20, `expected an early stop, started ${started}`);
	assert.equal(failed.completed, finished.length);

	// shouldStop ends the run without an error.
	let seen = 0;
	const stopped = await runBoundedWorkerPool(items, async () => { seen += 1; }, { concurrency: 2, shouldStop: () => seen >= 4 });
	assert.equal(stopped.stopped, true);
	assert.equal(stopped.error, null);
	assert.ok(seen >= 4 && seen <= 5, `expected to stop near 4, ran ${seen}`);

	assert.deepEqual(await runBoundedWorkerPool([], async () => true), { completed: 0, stopped: false, error: null });
});

async function loadAdminModule(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-batch-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

/**
 * A stand-in for the participant app's offline helper. With `legacy`, it is the
 * helper of a page opened before this update: no refreshMapDetail, and a
 * saveMap that reads the list, waits, then writes the list back without taking
 * turns, so overlapping saves would lose each other's cards.
 */
function createTrackedAdminOfflineHelper({ legacy = false, eraseCount = true } = {}) {
	const maps = new Map();
	let index = [];
	let erased = 0;
	const stats = {
		saveCalls: 0,
		refreshCalls: 0,
		savesInFlight: 0,
		maxSavesInFlight: 0,
		clearAllCalls: 0,
		savedBuffers: [],
	};
	const listed = () => index.map((entry) => ({ detail: structuredClone(entry.detail), savedAt: entry.savedAt }));

	const api = {
		isEnabled: () => true,
		setEnabled: async () => true,
		saveSnapshot: async () => true,
		loadSnapshot: async () => null,
		clearSnapshots: async () => {},
		saveMap: async (detail, jpegBytes, erasedAt) => {
			stats.saveCalls += 1;
			// As the real helper: a save of a run that began before an erase is refused.
			if (Number.isInteger(erasedAt) && erasedAt !== erased) return false;
			stats.savesInFlight += 1;
			if (stats.savesInFlight > stats.maxSavesInFlight) stats.maxSavesInFlight = stats.savesInFlight;
			try {
				stats.savedBuffers.push(jpegBytes);
				const entry = { detail: structuredClone(detail), savedAt: Date.now() };
				if (legacy) {
					const read = index.filter((item) => item.detail.territoryId !== detail.territoryId);
					await delay(3);
					maps.set(detail.territoryId, { ...entry, jpegBytes: new Uint8Array(jpegBytes) });
					index = [...read, entry];
				} else {
					maps.set(detail.territoryId, { ...entry, jpegBytes: new Uint8Array(jpegBytes) });
					index = [...index.filter((item) => item.detail.territoryId !== detail.territoryId), entry];
				}
				return true;
			} finally {
				stats.savesInFlight -= 1;
			}
		},
		loadMap: async (territoryId) => maps.get(territoryId) ?? null,
		listMaps: async () => listed(),
		retainMaps: async () => listed(),
		clearMaps: async () => { erased += 1; maps.clear(); index = []; },
		stats: async () => ({ snapshotBytes: 0, mapBytes: maps.size * 16, mapCount: maps.size }),
		pruneForScopes: async () => {},
		clearAll: async () => {
			stats.clearAllCalls += 1;
			maps.clear();
			index = [];
		},
		formatBytes: (bytes) => `${Math.max(1, Math.round(bytes / 1024))} KB`,
		formatSavedCopyTime: () => '10:00',
		shouldFallbackToOffline: (error) => {
			const status = error && typeof error === 'object' ? Number(error.status) : 0;
			return !(status === 401 || status === 403 || status === 400);
		},
	};
	if (!legacy && eraseCount) api.mapsErasedCount = () => erased;
	if (!legacy) {
		api.refreshMapDetail = async (detail, erasedAt) => {
			stats.refreshCalls += 1;
			if (Number.isInteger(erasedAt) && erasedAt !== erased) return false;
			const saved = index.find((entry) => entry.detail.territoryId === detail.territoryId);
			if (!saved || !maps.has(detail.territoryId) || saved.detail.mapCard?.revision !== detail.mapCard?.revision) return false;
			index = index.map((entry) => (entry === saved ? { detail: structuredClone(detail), savedAt: Date.now() } : entry));
			return true;
		};
	}

	return { api, maps, stats, listedIds: () => index.map((entry) => entry.detail.territoryId), clear: () => { maps.clear(); index = []; } };
}

async function mountAdminTerritoryShell(t, { offlineHelper, fetchHandler }) {
	const admin = await loadAdminModule(t);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" type="button" hidden>More</button>
				<div class="clm-topbar-heading">
					<h2 id="clm-admin-title"></h2>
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

	const keys = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	dom.window.scrollTo = () => {};
	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		CustomEvent: dom.window.CustomEvent,
		navigator: {},
		fetch: fetchHandler,
	};
	const previous = new Map();
	for (const [k, v] of Object.entries(globals)) {
		previous.set(k, Object.getOwnPropertyDescriptor(globalThis, k) ?? null);
		Object.defineProperty(globalThis, k, { configurable: true, writable: true, value: v });
	}
	let shellRef = null;
	t.after(() => {
		try {
			shellRef?.unmount();
		} finally {
			for (const [k, d] of previous) {
				if (d) Object.defineProperty(globalThis, k, d);
				else delete globalThis[k];
			}
			dom.window.close();
		}
	});

	const session = {
		deviceId,
		mode: 'admin',
		scopes: ['schedule:read', 'assignments:self', 'territories:cards:read'],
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
		appVersion: '0.1.247',
		helpers: {
			showMessage: () => {},
			offline: offlineHelper.api,
		},
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => {},
	});
	shellRef = shell;
	return { dom, shell };
}

async function openAdminTerritory(t, offlineHelper) {
	const cards = Array.from({ length: 20 }, (_, i) => makeTerritoryCardSummary(i + 1));
	const jpegs = new Map(cards.map((c) => {
		const bytes = makeJpeg(c.number);
		return [c.territoryId, { bytes, revision: sha256Hex(bytes) }];
	}));

	let inFlight = 0;
	let maxInFlight = 0;
	let metadataRequests = 0;
	let previewRequests = 0;
	let responsibleLabel = 'North Group';
	let failOnCard = null;
	let failStatus = 429;
	const hooks = { onDetailRequest: null };

	const { dom } = await mountAdminTerritoryShell(t, {
		offlineHelper,
		fetchHandler: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return jsonResponse({
					deviceId,
					mode: 'admin',
					wpRole: 'clm_service_overseer',
					wpRoleLabel: 'Service Overseer',
					isAdministrator: true,
					participant: null,
					scopes: ['territories:cards:read'],
					opsSections: [],
				});
			}
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'inbox') return jsonResponse({ items: [] });
			if (route === 'territory-cards') {
				return jsonResponse({
					contractVersion: 1,
					congregationName: 'Central Congregation',
					accessMode: 'allocated',
					groups: [{ id: 1, label: 'Group 1' }],
					cards,
				});
			}
			const detailMatch = /^territory-cards\/(terr-\d+)$/.exec(route);
			if (detailMatch) {
				inFlight += 1;
				if (inFlight > maxInFlight) maxInFlight = inFlight;
				metadataRequests += 1;
				try {
					await delay(12);
					const id = detailMatch[1];
					await hooks.onDetailRequest?.(id);
					if (failOnCard === id) {
						return jsonResponse({ code: 'err', message: `Failed ${failStatus}` }, failStatus);
					}
					const idx = Number(id.slice(5));
					const { bytes, revision } = jpegs.get(id);
					return jsonResponse(makeTerritoryCardDetail(idx, bytes, revision, responsibleLabel));
				} finally {
					inFlight -= 1;
				}
			}
			const previewMatch = /^territory-cards\/(terr-\d+)\/preview$/.exec(route);
			if (previewMatch) {
				inFlight += 1;
				if (inFlight > maxInFlight) maxInFlight = inFlight;
				previewRequests += 1;
				try {
					await delay(12);
					const { bytes } = jpegs.get(previewMatch[1]);
					return new Response(bytes, { status: 200, headers: { 'Content-Type': 'image/jpeg' } });
				} finally {
					inFlight -= 1;
				}
			}
			return jsonResponse({});
		},
	});

	const doc = dom.window.document;
	await waitFor(
		() => [...doc.querySelectorAll('#clm-admin-nav button')].some((b) => b.textContent === 'Maps'),
		'Maps nav tab'
	);
	[...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent === 'Maps').click();
	await waitFor(
		() => [...doc.querySelectorAll('button')].some((b) => b.textContent.includes('Save maps')),
		'Save maps button'
	);

	const press = () => [...doc.querySelectorAll('button')].find((b) => b.textContent.includes('Save maps')).click();
	return {
		doc,
		hooks,
		press,
		counts: () => ({ maxInFlight, metadataRequests, previewRequests }),
		resetCounts: () => { maxInFlight = 0; metadataRequests = 0; previewRequests = 0; },
		setResponsibleLabel: (label) => { responsibleLabel = label; },
		failCard: (territoryId, status) => { failOnCard = territoryId; failStatus = status; },
	};
}

test('Administrator web app saves three maps at a time, lists each as it arrives, skips unchanged maps and stops on 429 and 401', async (t) => {
	const offlineHelper = createTrackedAdminOfflineHelper();
	const page = await openAdminTerritory(t, offlineHelper);
	const text = () => page.doc.getElementById('clm-admin-content').textContent;

	// 1. First press: 20 maps, three requests in flight and never more.
	page.hooks.onDetailRequest = together(3);
	page.press();
	await waitFor(() => text().includes('Saved 20 maps for offline viewing.'), '20 admin maps saved');
	let counts = page.counts();
	assert.equal(counts.maxInFlight, 3);
	assert.equal(counts.metadataRequests, 20);
	assert.equal(counts.previewRequests, 20);
	assert.equal(offlineHelper.stats.saveCalls, 20);
	assert.equal(offlineHelper.maps.size, 20);
	assert.equal(offlineHelper.listedIds().length, 20);
	assert.ok(
		offlineHelper.stats.savedBuffers.every((buf) => buf.every((byte) => byte === 0)),
		'every plaintext JPEG buffer is zeroed after its save'
	);

	// 2. All saved and unchanged: details are renewed, no map is downloaded again.
	page.resetCounts();
	page.setResponsibleLabel('South Group');
	page.press();
	await waitFor(() => offlineHelper.stats.refreshCalls === 40, 'refresh pass');
	await waitFor(() => text().includes('Saved 20 maps for offline viewing.'), 'refresh pass message');
	counts = page.counts();
	assert.equal(counts.metadataRequests, 20);
	assert.equal(counts.previewRequests, 0);
	assert.equal(offlineHelper.stats.saveCalls, 20);
	assert.equal(offlineHelper.maps.get('terr-1').detail.responsibleLabel, 'North Group');
	assert.equal((await offlineHelper.api.listMaps()).find((entry) => entry.detail.territoryId === 'terr-1').detail.responsibleLabel, 'South Group');

	// 3. A 429 stops the run; the maps saved before it stay saved and listed.
	offlineHelper.clear();
	page.resetCounts();
	page.failCard('terr-6', 429);
	page.press();
	await waitFor(() => text().includes('Failed 429') || /429|Too many|try again/i.test(text()), 'the 429 message');
	counts = page.counts();
	assert.ok(counts.metadataRequests < 20, `expected an early stop on 429, saw ${counts.metadataRequests} requests`);
	assert.ok(offlineHelper.maps.size > 0, 'maps finished before the 429 are kept');
	assert.equal(offlineHelper.maps.has('terr-6'), false);
	assert.deepEqual(offlineHelper.listedIds().sort(), [...offlineHelper.maps.keys()].sort());

	// 4. A 401 erases the saved maps, and no map in flight is saved afterwards.
	offlineHelper.clear();
	page.failCard('terr-4', 401);
	page.press();
	await waitFor(() => offlineHelper.stats.clearAllCalls >= 1, 'clearAll on 401');
	await delay(80);
	assert.equal(offlineHelper.maps.size, 0);
	assert.deepEqual(offlineHelper.listedIds(), []);
});

test('Administrator web app with an older offline helper saves one map at a time and always downloads, so every saved map is listed', async (t) => {
	const offlineHelper = createTrackedAdminOfflineHelper({ legacy: true });
	const page = await openAdminTerritory(t, offlineHelper);
	const text = () => page.doc.getElementById('clm-admin-content').textContent;

	page.press();
	await waitForEach(20, () => offlineHelper.stats.saveCalls, 'save');
	await waitFor(() => text().includes('Saved 20 maps for offline viewing.'), '20 admin maps saved the old way');
	assert.equal(page.counts().maxInFlight, 1);
	assert.equal(offlineHelper.stats.maxSavesInFlight, 1);
	assert.equal(offlineHelper.maps.size, 20);
	assert.equal(offlineHelper.listedIds().length, 20, 'the list holds every saved map');

	// The refresh pass downloads and saves every map again, as before the update.
	page.resetCounts();
	page.press();
	await waitForEach(20, () => offlineHelper.stats.saveCalls - 20, 'second save');
	await waitFor(() => offlineHelper.stats.saveCalls === 40, 'second pass saves');
	await waitFor(() => text().includes('Saved 20 maps for offline viewing.'), 'second pass message');
	assert.equal(page.counts().previewRequests, 20);
	assert.equal(page.counts().maxInFlight, 1);
	assert.equal(offlineHelper.listedIds().length, 20);
});

test('Administrator web app closed mid-batch starts no more maps and keeps the ones already saved and listed', async (t) => {
	const cards = Array.from({ length: 20 }, (_, i) => makeTerritoryCardSummary(i + 1));
	const jpegs = new Map(cards.map((c) => {
		const bytes = makeJpeg(c.number);
		return [c.territoryId, { bytes, revision: sha256Hex(bytes) }];
	}));
	const offlineHelper = createTrackedAdminOfflineHelper();
	const { dom: dom2, shell: shell2 } = await mountAdminTerritoryShell(t, {
		offlineHelper,
		fetchHandler: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return jsonResponse({
					deviceId,
					mode: 'admin',
					wpRole: 'clm_service_overseer',
					wpRoleLabel: 'Service Overseer',
					isAdministrator: true,
					participant: null,
					scopes: ['schedule:read', 'assignments:self', 'territories:cards:read'],
					opsSections: [],
				});
			}
			if (route === 'assignments') {
				return jsonResponse({
					from: '2030-01-01',
					to: '2030-04-30',
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-10T08:00:00+02:00',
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
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'inbox') return jsonResponse({ items: [] });
			if (route === 'territory-cards') {
				return jsonResponse({
					contractVersion: 1,
					congregationName: 'Central Congregation',
					accessMode: 'allocated',
					groups: [{ id: 1, label: 'Group 1' }],
					cards,
				});
			}
			const detailMatch = /^territory-cards\/(terr-\d+)$/.exec(route);
			if (detailMatch) {
				await delay(15);
				const idx = Number(detailMatch[1].slice(5));
				const { bytes, revision } = jpegs.get(detailMatch[1]);
				return jsonResponse(makeTerritoryCardDetail(idx, bytes, revision));
			}
			const previewMatch = /^territory-cards\/(terr-\d+)\/preview$/.exec(route);
			if (previewMatch) {
				await delay(15);
				if (previewMatch[1] === 'terr-2') {
					shell2.unmount();
				}
				const { bytes } = jpegs.get(previewMatch[1]);
				return new Response(bytes, { status: 200, headers: { 'Content-Type': 'image/jpeg' } });
			}
			return jsonResponse({});
		},
	});
	const doc2 = dom2.window.document;
	await waitFor(
		() => [...doc2.querySelectorAll('#clm-admin-nav button')].some((b) => b.textContent === 'Maps'),
		'Maps nav tab on second shell'
	);
	[...doc2.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent === 'Maps').click();
	await waitFor(
		() => [...doc2.querySelectorAll('button')].some((b) => b.textContent.includes('Save maps')),
		'Save maps button on second shell'
	);
	[...doc2.querySelectorAll('button')].find((b) => b.textContent.includes('Save maps')).click();
	await waitFor(() => offlineHelper.maps.size > 0, 'a map saved before the page closed');
	await delay(200);
	assert.ok(offlineHelper.maps.size < 20, `expected the run to stop early, saved ${offlineHelper.maps.size}`);
	assert.deepEqual(offlineHelper.listedIds().sort(), [...offlineHelper.maps.keys()].sort());
});

test('Administrator web app: Delete downloaded maps during a run stops it, saves nothing more and does not say the maps were saved', async (t) => {
	const offlineHelper = createTrackedAdminOfflineHelper();
	const page = await openAdminTerritory(t, offlineHelper);
	const text = () => page.doc.getElementById('clm-admin-content').textContent;
	const saving = () => [...page.doc.querySelectorAll('button')].some((b) => b.textContent === 'Saving maps…');

	page.press();
	await waitFor(() => offlineHelper.maps.size >= 3, 'three maps saved');
	// What More > Delete downloaded maps calls once it is confirmed.
	await offlineHelper.api.clearMaps();
	await waitFor(() => !saving() && text().includes('Save maps for offline use'), 'the run to end');
	await delay(60);

	assert.ok(page.counts().metadataRequests < 20, `expected the run to stop, saw ${page.counts().metadataRequests} requests`);
	assert.equal(offlineHelper.maps.size, 0, 'no map is saved after the delete');
	assert.deepEqual(offlineHelper.listedIds(), []);
	assert.match(text(), /Saving stopped: the downloaded maps were deleted\./);
	assert.doesNotMatch(text(), /Saved \d+ maps? for offline viewing/);

	// The next press starts afresh and saves all twenty.
	page.press();
	await waitFor(() => text().includes('Saved 20 maps for offline viewing.'), '20 maps saved after the delete');
	assert.equal(offlineHelper.maps.size, 20);
});

async function openParticipantTerritories(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-participant-batch-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/participant-web-app.mjs', import.meta.url), join(directory, 'participant-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);

	const storageKey = await webcrypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
	const signingKeys = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);

	const dbMetrics = {
		indexPuts: 0,
		mapPuts: 0,
	};
	// What is on the device each time a map is written: the stored list record
	// and the other maps. Taken in the same step as the write, and the list is
	// only decrypted afterwards (see unlistedAtMapPut), so the result does not
	// depend on how quickly a decryption finishes beside the app's next save.
	let mapPutSnapshots = [];
	const hooks = { onMapPut: null, onDetailRequest: null };
	const storesByDb = new Map();
	function ensureStore(dbName, storeName) {
		if (!storesByDb.has(dbName)) storesByDb.set(dbName, new Map());
		const dbStores = storesByDb.get(dbName);
		if (!dbStores.has(storeName)) dbStores.set(storeName, new Map());
		return dbStores.get(storeName);
	}
	const session = {
		deviceId,
		mode: 'participant',
		scopes: ['session:self', 'assignments:self'],
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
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
	ensureStore('clm-participant-web-v1', 'state').set('connection', {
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
	});

	async function readSavedIndex(record = ensureStore('clm-participant-offline-v1', 'maps').get('index')) {
		if (!record) return [];
		const plain = await webcrypto.subtle.decrypt(
			{
				name: 'AES-GCM',
				iv: Buffer.from(record.envelope.iv, 'base64url'),
				additionalData: new TextEncoder().encode(`clm-participant-web-offline-map-v1\u0000${origin}\u0000${deviceId}\u0000index`),
				tagLength: 128,
			},
			storageKey,
			Buffer.from(record.envelope.ciphertext, 'base64url')
		);
		return JSON.parse(new TextDecoder().decode(plain)).cards;
	}

	const indexedDB = {
		open(dbName) {
			const db = {
				close() {},
				createObjectStore(name) { ensureStore(dbName, name); },
				objectStoreNames: {
					contains(name) { return Boolean(storesByDb.get(dbName)?.has(name)); },
				},
				transaction(storeName) {
					const records = ensureStore(dbName, storeName);
					let scheduled = false;
					const tx = {
						onabort: null,
						oncomplete: null,
						onerror: null,
						objectStore() {
							const finish = () => {
								if (scheduled) return;
								scheduled = true;
								queueMicrotask(() => queueMicrotask(() => tx.oncomplete?.()));
							};
							return {
								clear() { records.clear(); finish(); },
								delete(key) { records.delete(key); finish(); },
								get(key) {
									const req = { result: undefined, onsuccess: null, onerror: null };
									queueMicrotask(() => {
										req.result = records.get(key);
										req.onsuccess?.();
										finish();
									});
									return req;
								},
								getAllKeys() {
									const req = { result: [], onsuccess: null, onerror: null };
									queueMicrotask(() => {
										req.result = [...records.keys()];
										req.onsuccess?.();
										finish();
									});
									return req;
								},
								put(value, key) {
									if (dbName === 'clm-participant-offline-v1' && storeName === 'maps') {
										if (key === 'index') {
											dbMetrics.indexPuts += 1;
										} else if (String(key).startsWith('map:')) {
											dbMetrics.mapPuts += 1;
											mapPutSnapshots.push({
												indexRecord: records.get('index'),
												otherMapIds: [...records.keys()].filter((k) => String(k).startsWith('map:') && k !== key).map((k) => String(k).slice(4)),
											});
											hooks.onMapPut?.(String(key).slice(4));
										}
									}
									records.set(key ?? 'connection', value);
									finish();
								},
							};
						},
					};
					return tx;
				},
			};
			const req = { result: db, onupgradeneeded: null, onsuccess: null, onerror: null };
			queueMicrotask(() => {
				if (!storesByDb.has(dbName)) req.onupgradeneeded?.();
				req.onsuccess?.();
			});
			return req;
		},
	};

	let cards = Array.from({ length: 20 }, (_, i) => makeTerritoryCardSummary(i + 1));
	const jpegs = new Map(cards.map((c) => {
		const bytes = makeJpeg(c.number);
		return [c.territoryId, { bytes, revision: sha256Hex(bytes) }];
	}));

	let inFlight = 0;
	let maxInFlight = 0;
	let metadataRequests = 0;
	let previewRequests = 0;
	let responsibleLabel = 'North Group';
	let failCardId = null;

	const dom = new JSDOM(`<!doctype html>
		<main id="clm-participant-app" class="clm-participant-shell" data-rest-root="${origin}/wp-json/clm-mobile/v1/" data-app-url="${origin}/clm/app/" data-app-version="0.1.247" data-service-worker-url="${origin}/clm/app/service-worker">
			<p id="clm-app-message"></p>
			<section id="clm-install-panel" hidden></section>
			<section id="clm-pairing-panel" hidden><form id="clm-pairing-form"><input name="pairingCode" /></form></section>
			<section id="clm-connected-panel" hidden>
				<h1 id="clm-participant-title"></h1>
				<p id="clm-participant-subtitle"></p>
				<button id="clm-refresh" type="button">Refresh</button>
				<section id="clm-overview-view"><div id="clm-overview-content"></div></section>
				<section id="clm-territories-view" hidden><div id="clm-territories-content"></div></section>
				<section id="clm-settings-view" hidden><div id="clm-settings-content"></div><div id="clm-settings-actions"></div></section>
				<nav>
					<button id="clm-overview-nav" data-clm-view="overview" type="button">Overview</button>
					<button id="clm-territories-nav" data-clm-view="territories" type="button" hidden>Territories</button>
					<button id="clm-settings-nav" data-clm-view="settings" type="button">Settings</button>
				</nav>
			</section>
		</main>`, { url: `${origin}/clm/app/` });

	dom.window.localStorage.setItem('clm-app-keep-offline-copy', '1');
	dom.window.matchMedia = () => ({ matches: true });
	dom.window.scrollTo = () => {};
	Object.defineProperty(dom.window, 'indexedDB', { configurable: true, value: indexedDB });
	Object.defineProperty(dom.window, 'crypto', { configurable: true, value: webcrypto });
	Object.defineProperty(dom.window, 'isSecureContext', { configurable: true, value: true });
	const globals = {
		document: dom.window.document,
		window: dom.window,
		Element: dom.window.Element,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		CustomEvent: dom.window.CustomEvent,
		indexedDB,
		localStorage: dom.window.localStorage,
		navigator: { onLine: true },
		fetch: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return jsonResponse({
					deviceId,
					mode: 'participant',
					participant: { participantId: 'participant-1', displayName: 'Test Servant' },
					scopes: ['session:self', 'assignments:self'],
				});
			}
			if (route === 'assignments') {
				return jsonResponse({
					from: '2030-01-01',
					to: '2030-04-30',
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-10T08:00:00+02:00',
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
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'inbox') return jsonResponse({ items: [] });
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'territory-servant') {
				return jsonResponse({
					contractVersion: 1,
					isTerritoryServant: true,
					today: '2030-01-10',
					currentServiceYear: 2030,
					recordServiceYears: [2030],
					timeZone: 'Africa/Johannesburg',
					portfolio: {
						contractVersion: 1,
						congregationName: 'Central Congregation',
						accessMode: 'all',
						groups: [{ id: 1, label: 'Group 1' }],
						cards,
					},
					cardStates: cards.map((card) => ({
						territoryId: card.territoryId,
						groupId: 1,
						issuable: false,
						holder: { type: 'group', name: 'Group 1', since: '2029-11-02', isYou: false },
					})),
					requests: [],
					circuitOverseerName: '',
				});
			}
			const detailMatch = /^territory-servant\/cards\/(terr-\d+)$/.exec(route);
			if (detailMatch) {
				inFlight += 1;
				if (inFlight > maxInFlight) maxInFlight = inFlight;
				metadataRequests += 1;
				try {
					await delay(12);
					const id = detailMatch[1];
					await hooks.onDetailRequest?.(id);
					if (failCardId === id) {
						return jsonResponse({ code: 'rate_limited', message: 'Too many requests' }, 429);
					}
					const idx = Number(id.slice(5));
					const { bytes, revision } = jpegs.get(id);
					return jsonResponse(makeTerritoryCardDetail(idx, bytes, revision, responsibleLabel));
				} finally {
					inFlight -= 1;
				}
			}
			const previewMatch = /^territory-servant\/cards\/(terr-\d+)\/preview$/.exec(route);
			if (previewMatch) {
				inFlight += 1;
				if (inFlight > maxInFlight) maxInFlight = inFlight;
				previewRequests += 1;
				try {
					await delay(12);
					const { bytes } = jpegs.get(previewMatch[1]);
					return new Response(bytes, { status: 200, headers: { 'Content-Type': 'image/jpeg' } });
				} finally {
					inFlight -= 1;
				}
			}
			return jsonResponse({});
		},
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

	await import(pathToFileURL(join(directory, 'participant-web-app.mjs')).href);
	const doc = dom.window.document;
	await waitFor(
		() => doc.getElementById('clm-participant-subtitle').textContent.includes('Updated'),
		() => `initial load (subtitle="${doc.getElementById('clm-participant-subtitle').textContent}")`
	);
	doc.getElementById('clm-territories-nav').click();
	await waitFor(
		() => [...doc.querySelectorAll('#clm-territories-content button')].some((b) => b.textContent.includes('Save maps for offline use')),
		'Save maps for offline use button'
	);
	await waitFor(
		() => ensureStore('clm-participant-offline-v1', 'snapshots').has('assignments'),
		'startup assignments snapshot'
	);
	await delay(20);

	const mapsStore = ensureStore('clm-participant-offline-v1', 'maps');
	const saveButton = () => [...doc.querySelectorAll('#clm-territories-content button')].find((b) => b.textContent.includes('Save maps for offline use') || b.textContent.includes('Saving maps'));
	return {
		doc,
		dom,
		dbMetrics,
		hooks,
		mapsStore,
		press: () => saveButton().click(),
		saveButton,
		text: () => doc.getElementById('clm-territories-content').textContent,
		savedMapIds: () => [...mapsStore.keys()].filter((key) => String(key).startsWith('map:')).map((key) => String(key).slice(4)).sort(),
		listedIds: async () => (await readSavedIndex()).map((entry) => entry.detail.territoryId).sort(),
		// For each map written: how many other maps were on the device with no
		// entry in the list stored at that moment.
		unlistedAtMapPut: async () => {
			const unlisted = [];
			for (const snapshot of mapPutSnapshots) {
				const listed = new Set((await readSavedIndex(snapshot.indexRecord)).map((entry) => entry.detail.territoryId));
				unlisted.push(snapshot.otherMapIds.filter((id) => !listed.has(id)).length);
			}
			return unlisted;
		},
		readSavedIndex,
		counts: () => ({ maxInFlight, metadataRequests, previewRequests }),
		resetCounts: () => {
			maxInFlight = 0;
			metadataRequests = 0;
			previewRequests = 0;
			dbMetrics.indexPuts = 0;
			dbMetrics.mapPuts = 0;
			mapPutSnapshots = [];
		},
		setResponsibleLabel: (label) => { responsibleLabel = label; },
		failCard: (territoryId) => { failCardId = territoryId; },
		removeCardFromServer: (territoryId) => { cards = cards.filter((card) => card.territoryId !== territoryId); },
		changeMap: (territoryId) => {
			const bytes = makeJpeg(9000 + Number(territoryId.slice(5)));
			jpegs.set(territoryId, { bytes, revision: sha256Hex(bytes) });
		},
	};
}

test('Participant web app saves three maps at a time and lists each map before the next is written', async (t) => {
	const page = await openParticipantTerritories(t);
	page.resetCounts();

	// 1. First press: 20 maps, three requests in flight and never more.
	page.hooks.onDetailRequest = together(3);
	page.press();
	await waitForEach(20, () => page.dbMetrics.indexPuts, 'list entry');
	await waitFor(() => page.text().includes('Saved 20 maps for offline use.'), '20 participant maps saved');
	let counts = page.counts();
	assert.equal(counts.maxInFlight, 3);
	assert.equal(counts.metadataRequests, 20);
	assert.equal(counts.previewRequests, 20);
	assert.equal(page.dbMetrics.mapPuts, 20);
	assert.equal(page.dbMetrics.indexPuts, 20, 'the list is written with every map');
	assert.deepEqual(
		await page.unlistedAtMapPut(),
		Array(20).fill(0),
		'no map is written while an earlier one is still missing from the list'
	);
	assert.equal(page.savedMapIds().length, 20);
	assert.deepEqual(await page.listedIds(), page.savedMapIds());

	// 2. All saved and unchanged: 20 detail requests, no map downloaded or rewritten.
	page.resetCounts();
	page.setResponsibleLabel('East Group');
	page.press();
	await waitForEach(20, () => page.dbMetrics.indexPuts, 'list entry');
	await waitFor(() => page.dbMetrics.indexPuts === 20, 'details renewed for 20 maps');
	await waitFor(() => page.text().includes('Saved 20 maps for offline use.'), 'refresh pass message');
	counts = page.counts();
	assert.equal(counts.metadataRequests, 20);
	assert.equal(counts.previewRequests, 0);
	assert.equal(page.dbMetrics.mapPuts, 0);
	assert.ok((await page.readSavedIndex()).every((entry) => entry.detail.responsibleLabel === 'East Group'));

	// 3. A changed map is downloaded again; the others are not.
	page.resetCounts();
	page.changeMap('terr-7');
	page.press();
	await waitForEach(20, () => page.dbMetrics.indexPuts, 'list entry');
	await waitFor(() => page.dbMetrics.indexPuts === 20, 'pass with one changed map');
	await waitFor(() => page.text().includes('Saved 20 maps for offline use.'), 'changed map message');
	assert.equal(page.counts().previewRequests, 1);
	assert.equal(page.dbMetrics.mapPuts, 1);
	assert.deepEqual(await page.unlistedAtMapPut(), [0]);

	// 4. A 429 stops the run; every map saved before it is listed.
	page.mapsStore.clear();
	page.resetCounts();
	page.failCard('terr-6');
	page.press();
	await waitFor(() => !page.saveButton().disabled && page.dbMetrics.mapPuts > 0, 'the run to stop on 429');
	assert.ok(page.counts().metadataRequests < 20, `expected an early stop on 429, saw ${page.counts().metadataRequests} requests`);
	assert.equal(page.savedMapIds().includes('terr-6'), false);
	assert.deepEqual(await page.listedIds(), page.savedMapIds());
	assert.equal(page.dbMetrics.indexPuts, page.dbMetrics.mapPuts);
});

test('Participant web app: a page closed part-way through keeps every finished map listed and loadable', async (t) => {
	const page = await openParticipantTerritories(t);
	page.resetCounts();

	// The page "closes" as the 8th map is written: keep what is on the device then.
	let atClose = null;
	page.hooks.onMapPut = () => {
		if (page.dbMetrics.mapPuts === 8 && !atClose) {
			atClose = { index: page.mapsStore.get('index'), mapIds: page.savedMapIds() };
		}
	};
	page.press();
	await waitFor(() => atClose !== null, 'the 8th map');
	await waitForEach(20, () => page.dbMetrics.indexPuts, 'list entry');
	await waitFor(() => page.text().includes('Saved 20 maps for offline use.'), 'the batch to finish');

	// Before the 8th map's own list entry, the 7 earlier maps are all listed.
	assert.equal(atClose.mapIds.length, 7);
	const full = page.mapsStore.get('index');
	page.mapsStore.set('index', atClose.index);
	const listedAtClose = (await page.readSavedIndex()).map((entry) => entry.detail.territoryId).sort();
	page.mapsStore.set('index', full);
	assert.deepEqual(listedAtClose, atClose.mapIds);
});

test('Participant web app: a territory returned during a batch is not put back in the saved list', async (t) => {
	const page = await openParticipantTerritories(t);
	page.resetCounts();

	// terr-1 is saved first. While later maps download, a refresh finds it gone from the list.
	let refreshed = false;
	page.hooks.onMapPut = () => {
		if (page.dbMetrics.mapPuts === 6 && !refreshed) {
			refreshed = true;
			page.removeCardFromServer('terr-1');
			page.doc.getElementById('clm-refresh').click();
		}
	};
	page.press();
	await waitFor(() => refreshed, 'the refresh during the batch');
	await waitFor(() => !page.savedMapIds().includes('terr-1'), 'the returned territory to be pruned');
	await waitForEach(20, () => page.dbMetrics.mapPuts, 'map');
	await waitFor(() => page.dbMetrics.mapPuts === 20, 'the batch to finish');
	await waitFor(() => !page.saveButton() || !page.saveButton().disabled, 'the button to come back');
	await delay(30);

	assert.equal(page.savedMapIds().includes('terr-1'), false);
	assert.equal((await page.listedIds()).includes('terr-1'), false, 'the batch did not write the pruned card back');
	assert.deepEqual(await page.listedIds(), page.savedMapIds());
	assert.equal(page.savedMapIds().length, 19);
});

test('Participant web app shows a message when offline storage cannot be opened for Save maps', async (t) => {
	const page = await openParticipantTerritories(t);
	const realOpen = page.dom.window.indexedDB.open;
	page.dom.window.indexedDB.open = (dbName) => {
		if (dbName !== 'clm-participant-offline-v1') return realOpen(dbName);
		const request = { result: null, error: new Error('blocked'), onupgradeneeded: null, onsuccess: null, onerror: null, onblocked: null };
		queueMicrotask(() => request.onerror?.());
		return request;
	};
	t.after(() => { page.dom.window.indexedDB.open = realOpen; });

	page.press();
	await waitFor(() => !page.saveButton().disabled && /could not be (opened|saved)/i.test(page.text()), 'a message after the failed save');
	assert.equal(page.saveButton().textContent, 'Save maps for offline use');
	assert.doesNotMatch(page.text(), /Saving \d+ of/);
});

test('Participant web app: Delete downloaded maps during a run stops it, saves nothing more and does not say the maps were saved', async (t) => {
	const page = await openParticipantTerritories(t);
	page.resetCounts();
	page.doc.getElementById('clm-settings-nav').click();
	await waitFor(() => page.doc.querySelector('[data-clm-delete-offline-maps]'), 'the Delete downloaded maps button');
	page.doc.getElementById('clm-territories-nav').click();

	// Delete is tapped as the 3rd of 20 maps is written.
	let deleted = false;
	page.hooks.onMapPut = () => {
		if (page.dbMetrics.mapPuts === 3 && !deleted) {
			deleted = true;
			page.doc.querySelector('[data-clm-delete-offline-maps]').click();
			const confirmBtn = [...page.doc.querySelectorAll('.clm-ops-dialog-overlay [role="dialog"] button')]
				.find((button) => button.textContent === 'Delete maps');
			assert.ok(confirmBtn, 'in-app confirmation dialog opens for Delete downloaded maps');
			confirmBtn.click();
		}
	};
	page.press();
	await waitFor(() => deleted, 'the delete during the run');
	await waitFor(() => page.doc.getElementById('clm-app-toast-text')?.textContent === 'Downloaded maps deleted.', 'the deleted message');
	await waitFor(() => page.saveButton() && !page.saveButton().disabled, 'the run to end');
	await delay(60);

	assert.equal(page.dbMetrics.mapPuts, 3, 'no map is written after the delete');
	assert.ok(page.counts().metadataRequests < 20, `expected the run to stop, saw ${page.counts().metadataRequests} requests`);
	assert.deepEqual(page.savedMapIds(), []);
	assert.equal(page.mapsStore.has('index'), false);
	assert.match(page.text(), /Saving stopped: the downloaded maps were deleted\./);
	assert.doesNotMatch(page.text(), /Saved \d+ maps? for offline use/);

	// The next press starts afresh and saves all twenty.
	page.hooks.onMapPut = null;
	page.resetCounts();
	page.press();
	await waitForEach(20, () => page.dbMetrics.indexPuts, 'list entry');
	await waitFor(() => page.text().includes('Saved 20 maps for offline use.'), '20 maps saved after the delete');
	assert.equal(page.savedMapIds().length, 20);
	assert.deepEqual(await page.listedIds(), page.savedMapIds());
});

test('Participant web app keeps offline maps status mounted as a polite live region and visually hides it only while empty', async (t) => {
	const page = await openParticipantTerritories(t);
	const progress = page.doc.querySelector('.clm-offline-maps-bar .clm-offline-maps-progress');
	assert.ok(progress, 'offline maps progress element is rendered');
	assert.equal(progress.hidden, false, 'empty progress element is not hidden with [hidden]');
	assert.equal(progress.hasAttribute('hidden'), false);
	assert.equal(progress.getAttribute('role'), 'status');
	assert.equal(progress.getAttribute('aria-live'), 'polite');
	assert.equal(progress.getAttribute('aria-atomic'), 'true');
	assert.equal(progress.textContent, '');

	let sawInProgressUnhidden = false;
	page.hooks.onMapPut = () => {
		if (page.dbMetrics.mapPuts === 1) {
			const current = page.doc.querySelector('.clm-offline-maps-bar .clm-offline-maps-progress');
			sawInProgressUnhidden = Boolean(current) && current.hidden === false && /Saving \d+ of 20 maps/.test(current.textContent);
		}
	};
	page.press();
	await waitFor(() => page.text().includes('Saved 20 maps for offline use.'), '20 maps saved');
	assert.equal(sawInProgressUnhidden, true, 'progress stays unhidden while reporting in-progress status');
	assert.equal(progress.hidden, false);
	assert.equal(progress.textContent, 'Saved 20 maps for offline use.');

	// Pressed again: the last run's result is not written, and so not read out, once more.
	const writes = new page.doc.defaultView.MutationObserver(() => {});
	writes.observe(progress, { childList: true, characterData: true, subtree: true });
	page.press();
	assert.equal(page.saveButton().textContent, 'Saving maps…');
	assert.equal(writes.takeRecords().length, 0, 'the last result is not announced again');
	writes.disconnect();
	await waitFor(() => !page.saveButton().disabled, 'the second run');

	const css = await readFile(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	const emptyRuleMatch = css.match(/[^{}]*\.clm-offline-maps-progress:empty[^{}]*\{([^}]*)\}/);
	assert.ok(emptyRuleMatch, 'participant-web-app.css defines a .clm-offline-maps-progress:empty rule');
	const emptyRuleBody = emptyRuleMatch[1];
	assert.doesNotMatch(emptyRuleBody, /display\s*:\s*none/i, '.clm-offline-maps-progress:empty must not use display: none');
	assert.match(emptyRuleBody, /position\s*:\s*absolute/i);
	assert.match(emptyRuleBody, /clip-path\s*:\s*inset\(50%\)/i);
	assert.match(emptyRuleBody, /white-space\s*:\s*nowrap/i);
	assert.match(emptyRuleBody, /border\s*:\s*0/i);
	assert.match(emptyRuleBody, /pointer-events\s*:\s*none/i);

	const barRuleMatch = css.match(/\.clm-offline-maps-bar\s*\{([^}]*)\}/);
	assert.ok(barRuleMatch, 'participant-web-app.css defines .clm-offline-maps-bar');
	assert.match(barRuleMatch[1], /position\s*:\s*relative/i);
});

test('Participant web app restores keyboard focus to Save maps on success, error, and mid-batch redraw without stealing moved focus', async (t) => {
	const page = await openParticipantTerritories(t);
	const { doc } = page;
	doc.getElementById('clm-territories-view').hidden = false;
	const territoriesNav = doc.getElementById('clm-territories-nav');
	await waitFor(() => !territoriesNav.hidden, 'Territories navigation button to become visible');
	territoriesNav.click();
	await waitFor(() => !doc.getElementById('clm-territories-content').hidden, 'Territories view to become active');

	// Helper: focus the Save maps button, click it, and ensure focus is dropped to body
	// when the button is disabled (matching browser behavior if jsdom leaves activeElement).
	function focusAndPress() {
		const button = page.saveButton();
		button.focus();
		assert.equal(doc.activeElement, button);
		button.click();
		assert.equal(button.disabled, true, 'Save maps button disables immediately on click');
		if (doc.activeElement === button) {
			button.blur();
		}
		return button;
	}

	// 1. Success: focus returns to the Save maps button.
	page.resetCounts();
	const firstButton = focusAndPress();
	await waitFor(() => !page.saveButton().disabled && page.text().includes('Saved 20 maps for offline use.'), 'success pass');
	assert.equal(page.saveButton(), firstButton);
	assert.equal(doc.activeElement, firstButton, 'focus returns to Save maps button after success');

	// 2. Error: focus returns to the Save maps button when a batch fails mid-run.
	page.mapsStore.clear();
	page.resetCounts();
	page.failCard('terr-4');
	const errorButton = focusAndPress();
	await waitFor(() => !page.saveButton().disabled && page.dbMetrics.mapPuts > 0, 'error pass');
	assert.equal(doc.activeElement, errorButton, 'focus returns to Save maps button after error');

	// 3. Mid-batch redraw: focus returns to the new connected replacement Save maps button.
	page.failCard(null);
	page.mapsStore.clear();
	page.resetCounts();
	let refreshed = false;
	page.hooks.onMapPut = () => {
		if (page.dbMetrics.mapPuts === 4 && !refreshed) {
			refreshed = true;
			page.removeCardFromServer('terr-20');
			doc.getElementById('clm-refresh').click();
		}
	};
	const beforeRedraw = focusAndPress();
	await waitFor(() => refreshed, 'mid-batch redraw trigger');
	await waitFor(() => page.saveButton() && page.saveButton() !== beforeRedraw, 'replacement Save maps button');
	await waitFor(() => !page.saveButton().disabled && page.text().includes('Saved 20 maps for offline use.'), 'redraw pass completion');
	const afterRedraw = page.saveButton();
	assert.equal(beforeRedraw.isConnected, false, 'original button was detached by redraw');
	assert.equal(afterRedraw.isConnected, true, 'replacement button is connected');
	assert.equal(doc.activeElement, afterRedraw, 'focus returns to replacement Save maps button after mid-batch redraw');

	// 4. Focus moved to another control mid-batch is NOT stolen.
	page.hooks.onMapPut = null;
	page.mapsStore.clear();
	page.resetCounts();
	const otherControl = [...doc.querySelectorAll('#clm-territories-content button')]
		.find((button) => button.textContent === 'Open card');
	assert.ok(otherControl, 'an Open card button exists in Territories');
	let movedFocus = false;
	page.hooks.onMapPut = () => {
		if (page.dbMetrics.mapPuts === 2 && !movedFocus) {
			movedFocus = true;
			otherControl.focus();
		}
	};
	focusAndPress();
	await waitFor(() => movedFocus, 'focus moved mid-batch');
	await waitFor(() => !page.saveButton().disabled && page.dbMetrics.mapPuts === 19, 'pass after focus move');
	assert.equal(doc.activeElement, otherControl, 'focus moved to another control is preserved');

	// 5. Switching away from Territories mid-batch does NOT steal focus back.
	page.hooks.onMapPut = null;
	page.mapsStore.clear();
	page.resetCounts();
	let switchedAway = false;
	page.hooks.onMapPut = () => {
		if (page.dbMetrics.mapPuts === 2 && !switchedAway) {
			switchedAway = true;
			const settingsNav = doc.getElementById('clm-settings-nav');
			settingsNav.focus();
			settingsNav.click();
		}
	};
	focusAndPress();
	await waitFor(() => switchedAway, 'switched away to Settings mid-batch');
	await waitFor(() => !page.saveButton().disabled && page.dbMetrics.mapPuts === 19, 'pass after switching views');
	assert.notEqual(doc.activeElement, page.saveButton(), 'focus is not restored to Territories while another view is active');
});
