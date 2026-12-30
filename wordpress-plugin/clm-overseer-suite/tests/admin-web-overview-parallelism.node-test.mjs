// Bounded parallel fetch waves and coalesced DOM redraws for Overview and More.
// Models admin-web-boot-parallelism.node-test.mjs with deferred fetch responses,
// peak in-flight tracking, and DOM redraw counting.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const cards = fixture('mobile-overview-meeting-cards-v1.json');
const numbers = fixture('mobile-admin-overview-v1.json');
const hallDuties = fixture('mobile-hall-duties-v2.json');
const pioneerHours = fixture('mobile-pioneer-hours-v1.json');
const territoryServant = fixture('mobile-territory-servant-v1.json');

const origin = 'https://example.test';
const deviceId = 'admin-overview-parallel-device';
const COORDINATOR = [
	'schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap',
	'service-schedule:candidates', 'service-schedule:swap', 'public-talks:candidates',
	'public-talks:swap', 'support-roster:candidates', 'support-roster:swap',
	'field-service:read', 'field-service:write', 'attendance:read', 'attendance:write',
	'territories:cards:read', 'territories:request', 'territories:complete', 'territories:manage',
	'participants:read', 'participants:write', 'emergency:read',
];

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

/** An answer that takes no time to read, so that answers let go together are also taken together. */
function readAtOnce(body, status = 200) {
	return Object.assign(json(body, status), { json: async () => body });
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
	const started = performance.now();
	while (!predicate()) {
		if (performance.now() - started > 20_000) {
			const detail = typeof description === 'function' ? description() : description;
			throw new Error(`Timed out waiting for ${detail}.`);
		}
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function sampleAssignments({ title = 'Opening prayer', shiftDate = null } = {}) {
	return {
		from: '2030-01-06',
		to: '2030-04-30',
		overview: {
			contractVersion: 1,
			generatedAt: '2030-01-08T08:30:00+02:00',
			from: '2030-01-06',
			to: '2030-04-30',
			today: '2030-01-08',
			weekStart: '2030-01-07',
			weekEnd: '2030-01-13',
			timezone: 'Africa/Johannesburg',
			revision: 'a'.repeat(64),
			items: [{
				id: 'meeting:w1-prayer-main-prayer',
				occurrenceDate: '2030-01-10',
				type: 'meeting_part',
				title,
				role: 'prayer',
				roleLabel: 'Prayer',
				status: 'active',
				contextLabel: null,
				previousDate: null,
				rescheduled: false,
				circuitVisit: false,
				bucket: 'thisWeek',
				revision: 'a'.repeat(64),
			}],
		},
		...(shiftDate ? {
			witnessingShifts: [{
				id: 'shift-1',
				date: shiftDate,
				startTime: '09:00',
				endTime: '11:00',
				locationName: 'Station Plaza',
				status: 'booked',
			}],
		} : {}),
		selfService: {
			today: '2030-01-08',
			awayDates: true,
			noticeMinDays: 1,
			reasonMaxLength: 200,
			noticeTargets: {},
			notices: [],
			publicTalkOutlines: { enabled: true, approved: true },
		},
	};
}

function sampleHallPlan(label = 'Group 2') {
	const plan = structuredClone(hallDuties.plan);
	const [first] = plan.weeks;
	return {
		...plan,
		from: '2030-01-07',
		thisWeek: '2030-01-07',
		weeks: [{ ...first, weekStart: '2030-01-07', cleaning: { ...(first.cleaning || {}), label } }],
	};
}

function offlineStore() {
	const saved = new Map();
	return {
		isEnabled: () => true,
		saveSnapshot: async (kind, raw) => { saved.set(kind, { raw: structuredClone(raw), savedAt: Date.now() }); return true; },
		loadSnapshot: async (kind) => saved.get(kind) ?? null,
		listMaps: async () => [],
		pruneForScopes: async () => {},
		clearAll: async () => saved.clear(),
		stats: async () => ({ snapshotBytes: 0, mapBytes: 0, mapCount: 0 }),
		formatBytes: () => '1 KB',
		formatSavedCopyTime: () => '10:00',
		shouldFallbackToOffline: (error) => ![400, 401, 403].includes(Number(error?.status)),
	};
}

async function createTempAdminDir(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-overview-parallel-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return directory;
}

async function mount(t, { scopes = COORDINATOR, me = {}, answers = {}, offline = null } = {}) {
	const directory = await createTempAdminDir(t);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell" data-rest-root="${origin}/wp-json/clm-mobile/v1/" data-app-url="${origin}/clm/app/" data-app-version="0.1.319">
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h1 id="clm-admin-title"></h1>
				<p id="clm-admin-status"></p>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" type="button">Refresh</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	const { window } = dom;
	const { document } = window;
	window.scrollTo = () => {};
	window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });

	const content = document.querySelector('#clm-admin-content');
	// Count distinct DOM redraw passes on #clm-admin-content:
	// - drawMore() calls content.replaceChildren(...nodes)
	// - redrawOverview() calls placeOverview() which mutates content children via insertBefore/remove
	let redrawPasses = 0;
	let inRedrawTick = false;
	const markRedrawPass = () => {
		if (inRedrawTick) return;
		inRedrawTick = true;
		redrawPasses += 1;
		queueMicrotask(() => { inRedrawTick = false; });
	};
	const originalReplaceChildren = content.replaceChildren.bind(content);
	content.replaceChildren = (...nodes) => {
		markRedrawPass();
		return originalReplaceChildren(...nodes);
	};
	const originalInsertBefore = content.insertBefore.bind(content);
	content.insertBefore = (node, ref) => {
		markRedrawPass();
		return originalInsertBefore(node, ref);
	};

	const requests = [];
	const flight = { now: 0, most: 0, overviewNow: 0, overviewMost: 0 };
	const OVERVIEW_ROUTES = new Set(['assignments', 'schedule', 'overview/admin', 'hall-duties', 'territory-servant']);
	const messages = [];

	const stock = {
		me: () => json({
			deviceId,
			mode: 'admin',
			scopes,
			participant: scopes.includes('assignments:self') ? { participantId: 'p-1', displayName: 'Jordan Overseer' } : null,
			wpRole: 'clm_coordinator',
			wpRoleLabel: null,
			isAdministrator: false,
			...me,
		}),
		'territory-servant': () => json(territoryServant.servant),
		assignments: () => json(sampleAssignments()),
		inbox: () => json({ items: [], unreadCount: 0, version: 'e'.repeat(64) }),
		schedule: () => json(cards.schedules.coordinator),
		'overview/admin': () => json(numbers.administrator),
		'hall-duties': () => json(sampleHallPlan()),
		'pioneer-hours': () => json(pioneerHours.regular),
	};

	const open = countRequests(t);
	const globals = {
		window,
		document,
		HTMLElement: window.HTMLElement,
		HTMLButtonElement: window.HTMLButtonElement,
		HTMLFormElement: window.HTMLFormElement,
		HTMLInputElement: window.HTMLInputElement,
		HTMLSelectElement: window.HTMLSelectElement,
		HTMLTextAreaElement: window.HTMLTextAreaElement,
		Element: window.Element,
		CustomEvent: window.CustomEvent,
		Event: window.Event,
		navigator: { standalone: true },
		fetch: open.counted(async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			requests.push({ route, method: options.method || 'GET' });
			flight.now += 1;
			flight.most = Math.max(flight.most, flight.now);
			if (OVERVIEW_ROUTES.has(route)) {
				flight.overviewNow += 1;
				flight.overviewMost = Math.max(flight.overviewMost, flight.overviewNow);
			}
			try {
				const custom = answers[route];
				const response = custom ? await custom({ route, method: options.method || 'GET' }) : undefined;
				if (response !== undefined) return response;
				if (stock[route]) return await stock[route]();
				return json({ code: 'rest_no_route', message: 'Not found.' }, 404);
			} finally {
				flight.now -= 1;
				if (OVERVIEW_ROUTES.has(route)) flight.overviewNow -= 1;
			}
		}),
	};
	const previous = new Map();
	for (const [key, value] of Object.entries(globals)) {
		previous.set(key, Object.getOwnPropertyDescriptor(globalThis, key));
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	let mountedShell = null;
	t.after(async () => {
		try {
			if (mountedShell) {
				mountedShell.unmount();
				mountedShell = null;
			}
			await open.ended();
		} finally {
			for (const [key, descriptor] of previous.entries()) {
				if (descriptor) Object.defineProperty(globalThis, key, descriptor);
				else delete globalThis[key];
			}
			window.close();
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
	let busy = false;
	const shell = await admin.mountAdminShell({
		root: document.querySelector('.clm-participant-shell'),
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.319',
		helpers: { showMessage: (text) => { messages.push(text); }, ...(offline ? { offline } : {}) },
		setBusy: (value) => { busy = Boolean(value); },
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
	});
	mountedShell = shell;

	const settled = async () => {
		await open.ended();
		await waitFor(() => !busy, 'the page to have its buttons back');
	};
	await waitFor(() => messages.some((text) => text.startsWith('Overview updated.')), 'initial boot overview standing');
	await settled();

	// The page's buttons are switched off while a section loads.
	const openTab = async (label) => {
		await waitFor(() => !busy, `the page to offer ${label}`);
		const button = [...document.querySelectorAll('#clm-admin-nav button')].find((node) => node.textContent.trim() === label);
		assert.ok(button, `tab "${label}"`);
		button.click();
	};
	const resetMetrics = () => {
		flight.most = 0;
		flight.overviewMost = 0;
		redrawPasses = 0;
	};

	return {
		shell,
		document,
		content,
		requests,
		flight,
		messages,
		settled,
		openTab,
		refresh: async () => {
			await waitFor(() => !busy, 'the refresh button');
			document.querySelector('#clm-admin-refresh').click();
		},
		redrawPasses: () => redrawPasses,
		resetMetrics,
		routesSince: (index) => requests.slice(index).map((r) => r.route),
	};
}

test('Overview 5-request refresh completes in 2 bounded parallel waves with coalesced redraws and one standing announcement', async (t) => {
	let waveMode = false;
	const gates = {};
	const nextPayload = {
		assignments: () => readAtOnce(sampleAssignments({ title: 'Updated Bible Reading' })),
		schedule: () => readAtOnce({ ...cards.schedules.coordinator, publisherNotices: [] }),
		'overview/admin': () => readAtOnce(numbers.nothingToDo),
		'hall-duties': () => readAtOnce(sampleHallPlan('Group 5')),
		'territory-servant': () => readAtOnce({ ...territoryServant.servant, pendingRequestsCount: 3 }),
	};
	const holdRoute = (route) => async () => {
		if (!waveMode) return undefined;
		const gate = deferred();
		gates[route] = gate;
		await gate.promise;
		return nextPayload[route]();
	};

	const app = await mount(t, {
		answers: {
			assignments: holdRoute('assignments'),
			schedule: holdRoute('schedule'),
			'overview/admin': holdRoute('overview/admin'),
			'hall-duties': holdRoute('hall-duties'),
			'territory-servant': holdRoute('territory-servant'),
		},
	});

	waveMode = true;
	app.resetMetrics();
	const messagesBefore = app.messages.length;
	await app.refresh();

	// Wave 1: assignments + 2 overview workers (schedule, overview/admin) = 3 concurrent Overview GETs
	// (+ inbox = 4 total, respecting the 4-request hosting-edge concurrency limit).
	await waitFor(() => Object.keys(gates).length === 3, () => `wave 1 (got: ${JSON.stringify(Object.keys(gates))}, reqs: ${JSON.stringify(app.routesSince(0))})`);
	assert.deepEqual(Object.keys(gates).sort(), ['assignments', 'overview/admin', 'schedule']);
	assert.equal(app.flight.overviewMost, 3, '3 Overview GETs in flight in wave 1');
	assert.ok(app.flight.most <= 4, `peak in-flight ${app.flight.most} exceeds edge budget of 4`);

	// Release Wave 1 together so responses settle in the same wave.
	const wave1 = ['assignments', 'schedule', 'overview/admin'];
	for (const route of wave1) gates[route].resolve();

	// Wave 2: remaining 2 reads (hall-duties, territory-servant).
	await waitFor(() => Object.keys(gates).length === 5, 'wave 2 (remaining 2 Overview GETs)');
	assert.deepEqual(Object.keys(gates).sort(), ['assignments', 'hall-duties', 'overview/admin', 'schedule', 'territory-servant']);
	assert.ok(app.flight.most <= 4, `peak in-flight ${app.flight.most} exceeds edge budget of 4`);

	// Release Wave 2 together.
	gates['hall-duties'].resolve();
	gates['territory-servant'].resolve();
	await app.settled();

	// Coalesced redraws: at most 1 redraw pass per wave (<= 2 total, down from 5).
	assert.ok(app.redrawPasses() <= 2, `expected <= 2 coalesced redraw passes for 2 waves, got ${app.redrawPasses()}`);
	assert.ok(app.content.textContent.includes('Updated Bible Reading'));
	const standingMessages = app.messages.slice(messagesBefore).filter((text) => text.startsWith('Overview updated.'));
	assert.equal(standingMessages.length, 1, 'sayOverviewStanding fires once after the full run');
});

test('More 5-request refresh runs in 2 waves within the 4-request budget and coalesces drawMore', async (t) => {
	let waveMode = false;
	const gates = {};
	const nextPayload = {
		assignments: () => readAtOnce(sampleAssignments({ shiftDate: '2030-01-12' })),
		schedule: () => readAtOnce({ ...cards.schedules.coordinator, publisherNotices: [] }),
		'overview/admin': () => readAtOnce(numbers.nothingToDo),
		'hall-duties': () => readAtOnce(sampleHallPlan('Group 4')),
		'territory-servant': () => readAtOnce({ ...territoryServant.servant, pendingRequestsCount: 2 }),
	};
	const holdRoute = (route) => async () => {
		if (!waveMode) return undefined;
		const gate = deferred();
		gates[route] = gate;
		await gate.promise;
		return nextPayload[route]();
	};

	const app = await mount(t, {
		me: { publicWitnessing: true },
		answers: {
			assignments: holdRoute('assignments'),
			schedule: holdRoute('schedule'),
			'overview/admin': holdRoute('overview/admin'),
			'hall-duties': holdRoute('hall-duties'),
			'territory-servant': holdRoute('territory-servant'),
		},
	});
	await app.openTab('More');
	await app.settled();

	waveMode = true;
	app.resetMetrics();
	await app.refresh();

	// Wave 1 on More (without pioneer-hours): 3 workers + 1 inbox = 4 total.
	await waitFor(() => Object.keys(gates).length === 3, 'More wave 1 (3 concurrent GETs)');
	assert.deepEqual(Object.keys(gates).sort(), ['assignments', 'overview/admin', 'schedule']);
	assert.ok(app.flight.most <= 4, `peak in-flight ${app.flight.most} exceeds edge budget of 4`);

	for (const route of ['assignments', 'schedule', 'overview/admin']) gates[route].resolve();

	// Wave 2: remaining 2 reads.
	await waitFor(() => Object.keys(gates).length === 5, 'More wave 2 (remaining 2 GETs)');
	gates['hall-duties'].resolve();
	gates['territory-servant'].resolve();
	await app.settled();

	assert.ok(app.flight.most <= 4, `peak in-flight ${app.flight.most} exceeds edge budget of 4`);
	assert.ok(app.redrawPasses() <= 2, `expected <= 2 coalesced drawMore passes for 2 waves, got ${app.redrawPasses()}`);
	assert.ok(app.content.textContent.includes('Group 4'));
});

test('More refresh with both inbox and pioneer-hours caps worker concurrency to 2 to stay within 4 in-flight requests', async (t) => {
	let waveMode = false;
	const gates = [];
	const hold = (body) => async () => {
		if (!waveMode) return undefined;
		const gate = deferred();
		gates.push(gate);
		await gate.promise;
		return json(body);
	};

	const app = await mount(t, {
		me: { publicWitnessing: true, pioneerHours: { enabled: true } },
		answers: {
			inbox: hold({ items: [], unreadCount: 1, version: 'f'.repeat(64) }),
			'pioneer-hours': hold(pioneerHours.regular),
			assignments: hold(sampleAssignments({ shiftDate: '2030-01-12' })),
			schedule: hold(cards.schedules.coordinator),
			'overview/admin': hold(numbers.nothingToDo),
			'hall-duties': hold(sampleHallPlan('Group 6')),
			'territory-servant': hold(territoryServant.servant),
		},
	});
	await app.openTab('More');
	await app.settled();

	waveMode = true;
	app.resetMetrics();
	await app.refresh();

	// inbox (1) + pioneer-hours (1) + 2 overview workers = 4 max in flight.
	await waitFor(() => gates.length === 4, '4 concurrent requests (inbox + pioneer + 2 workers)');
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(app.flight.most, 4, 'never exceeds 4 in-flight requests when both inbox and pioneer-hours run');

	waveMode = false;
	for (const gate of gates.splice(0, gates.length)) gate.resolve();
	await app.settled();
	assert.ok(app.flight.most <= 4, `peak in-flight ${app.flight.most} exceeds 4`);
});

test('overlapping refreshes supersede older runs and mid-flight tab switches leave the new tab intact', async (t) => {
	let holdAll = false;
	let scheduleCalls = 0;
	let numbersCalls = 0;
	const firstGates = [];
	const secondGates = [];

	const app = await mount(t, {
		answers: {
			schedule: async () => {
				if (!holdAll) return undefined;
				scheduleCalls += 1;
				const gate = deferred();
				if (scheduleCalls === 1) firstGates.push(gate);
				else secondGates.push(gate);
				await gate.promise;
				return json({
					...cards.schedules.coordinator,
					publisherNotices: scheduleCalls === 1 ? cards.schedules.coordinator.publisherNotices : [],
				});
			},
			'overview/admin': async () => {
				if (!holdAll) return undefined;
				// Counted by itself: which of the two requests of a refresh arrives first is not fixed.
				numbersCalls += 1;
				const first = numbersCalls === 1;
				const gate = deferred();
				(first ? firstGates : secondGates).push(gate);
				await gate.promise;
				return json(first ? numbers.administrator : numbers.nothingToDo);
			},
		},
	});

	holdAll = true;
	await app.refresh();
	await waitFor(() => firstGates.length >= 2, 'first refresh in flight');

	// Trigger a second overlapping refresh before the first finishes.
	await app.refresh();
	await waitFor(() => secondGates.length >= 2, 'second refresh in flight');

	// Resolve the newer refresh first, then the stale older refresh.
	for (const gate of secondGates) gate.resolve();
	await new Promise((resolve) => setTimeout(resolve, 20));
	for (const gate of firstGates) gate.resolve();
	await app.settled();

	// Switch to Schedule while another Overview refresh is in flight.
	firstGates.length = 0;
	secondGates.length = 0;
	scheduleCalls = 0;
	numbersCalls = 0;
	await app.refresh();
	await waitFor(() => firstGates.length >= 1, 'third refresh in flight');
	holdAll = false;
	await app.openTab('Schedule');
	await waitFor(() => app.content.querySelector('.clm-schedule-week-bar') !== null, 'Schedule tab rendered');
	for (const gate of [...firstGates, ...secondGates]) gate.resolve();
	await app.settled();
	assert.ok(app.content.querySelector('.clm-schedule-week-bar'), 'Schedule tab is not overwritten by stale Overview redraw');
});

test('renderOverviewTab preserves offline fallback and 500 error semantics when GET /assignments fails', async (t) => {
	const offline = offlineStore();
	let mode = 'ok';
	const app = await mount(t, {
		offline,
		answers: {
			assignments: async () => {
				if (mode === 'offline') throw new TypeError('Failed to fetch');
				if (mode === '500') return json({ code: 'internal_server_error', message: 'Server error.' }, 500);
				return undefined;
			},
			schedule: async () => {
				if (mode === 'offline') throw new TypeError('Failed to fetch');
				return undefined;
			},
			'overview/admin': async () => {
				if (mode === 'offline') throw new TypeError('Failed to fetch');
				return undefined;
			},
			'hall-duties': async () => {
				if (mode === 'offline') throw new TypeError('Failed to fetch');
				return undefined;
			},
			'territory-servant': async () => {
				if (mode === 'offline') throw new TypeError('Failed to fetch');
				return undefined;
			},
		},
	});

	// 1. Network error -> offline saved copy with offline banner.
	mode = 'offline';
	const beforeOffline = app.messages.length;
	await app.refresh();
	await app.settled();
	assert.ok(app.content.querySelector('.clm-offline-banner'), 'offline banner shown on network failure');
	assert.ok(app.messages.slice(beforeOffline).includes('Showing saved overview while offline.'));

	// 2. 500 server error -> own week saved copy, rest loads from WordPress.
	mode = '500';
	const before500 = app.messages.length;
	await app.refresh();
	await app.settled();
	assert.equal(app.content.querySelector('.clm-offline-banner'), null, 'no offline banner on 500');
	assert.ok(
		app.messages.slice(before500).some((text) => text.startsWith('Your own week could not be loaded. Showing the saved copy')),
		'own-week saved copy warning shown on 500'
	);
});

test('403 scope revocation in readScheduleQuietly clears queued Wave 2 reads and schedule state', async (t) => {
	let revoke = false;
	// The refusal is taken first: another answer before it may rightly start the next read.
	const refusal = deferred();
	const later = async () => {
		if (revoke) await refusal.promise;
		return undefined;
	};
	const app = await mount(t, {
		answers: {
			assignments: later,
			'overview/admin': later,
			schedule: async () => {
				if (!revoke) return undefined;
				setTimeout(refusal.resolve, 0);
				return readAtOnce({ code: 'clm_mobile_scope_forbidden', message: 'This device is not allowed to perform that action.' }, 403);
			},
		},
	});

	revoke = true;
	const from = app.requests.length;
	await app.refresh();
	await app.settled();

	const after = app.routesSince(from);
	assert.equal(after.filter((route) => route === 'hall-duties').length, 0, 'Wave 2 hall-duties is not started after 403');
	assert.equal(after.filter((route) => route === 'territory-servant').length, 0, 'Wave 2 territory-servant is not started after 403');
	assert.equal(app.content.querySelector('.clm-meeting-card'), null, 'meeting cards cleared after schedule 403');
});

test('own week lost while the numbers are still on their way: the header does not wait for them for ever', async (t) => {
	const offline = offlineStore();
	let down = false;
	let numbersAnswer = null;
	const app = await mount(t, {
		offline,
		answers: {
			assignments: async () => {
				if (down) throw new TypeError('Failed to fetch');
				return undefined;
			},
			'overview/admin': async () => (down ? new Promise((resolve) => { numbersAnswer = resolve; }) : undefined),
		},
	});
	down = true;
	await app.refresh();
	await waitFor(() => numbersAnswer !== null && app.messages.at(-1) === 'Showing saved overview while offline.', 'the saved copy');
	assert.doesNotMatch(app.content.textContent, /Checking what needs you/);
	numbersAnswer(json({ code: 'late', message: 'Too late.' }, 500));
	await app.settled();
	assert.doesNotMatch(app.content.textContent, /Checking what needs you/);
});

test('own week and the schedule both fail, the schedule last: the page stops saying that it is loading', async (t) => {
	let down = false;
	let refuseSchedule = null;
	const app = await mount(t, {
		answers: {
			assignments: async () => {
				if (down) throw new TypeError('Failed to fetch');
				return undefined;
			},
			schedule: async () => (down ? new Promise((resolve, reject) => { refuseSchedule = () => reject(new TypeError('Failed to fetch')); }) : undefined),
		},
	});
	down = true;
	await app.refresh();
	await waitFor(() => refuseSchedule !== null && app.flight.now === 1, 'the own week to fail');
	await new Promise((resolve) => setTimeout(resolve, 30));
	const drawn = app.redrawPasses();
	refuseSchedule();
	await app.settled();
	assert.ok(app.redrawPasses() > drawn, 'drawn again with what is known now');
	assert.doesNotMatch(app.content.textContent, /Loading the meeting schedule|Checking what needs you/);
});
