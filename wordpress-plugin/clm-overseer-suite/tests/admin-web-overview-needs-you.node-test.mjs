// The administrator shell's Overview and More: "Needs you", this week's meetings and what More says
// beside its rows. The filename intentionally avoids Vitest discovery. The counting rules and their
// cases are the fixtures the Android tests read too.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test, { after } from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { siteTimeText } from '../assets/participant-web-core-v1.mjs';
import { coreWithoutSharedUiBuilders } from './support/older-core.mjs';
import { countRequests } from './support/open-requests.mjs';

const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const cards = fixture('mobile-overview-meeting-cards-v1.json');
const numbers = fixture('mobile-admin-overview-v1.json');
const hallDuties = fixture('mobile-hall-duties-v2.json');
const pioneerHours = fixture('mobile-pioneer-hours-v1.json');
const comingUp = fixture('mobile-overview-coming-up-v1.json');
const attendanceEntry = fixture('mobile-attendance-entry-v1.json');
const moreOrder = fixture('more-order-v1.json');

/** [olderCore]: the core of a page opened before the Overview and More were drawn from it (see support/older-core.mjs). */
async function loadAdminWebApp(olderCore = false) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-needs-you-'));
	after(() => rm(directory, { recursive: true, force: true }));
	const core = new URL('../assets/participant-web-core-v1.mjs', import.meta.url);
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		olderCore
			? writeFile(join(directory, 'core'), await coreWithoutSharedUiBuilders(), 'utf8')
			: copyFile(core, join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}
const admin = await loadAdminWebApp();

for (const entry of cards.cases) {
	test(`meeting cards: ${entry.name ?? entry.case ?? entry.id}`, () => {
		const schedule = admin.parseAdminSchedule({ ...cards.schedules[entry.schedule], ...entry.replace });
		const summary = admin.meetingFillSummary(schedule, entry.today);
		const { week, openParts, needsYou } = summary;
		assert.deepEqual({
			week,
			openParts,
			needsYou,
			// What a row's button changes is this app's own object, not part of the shared cases.
			cards: summary.cards.map((card) => ({
				...card,
				rows: card.rows.map((row) => Object.fromEntries(Object.entries(row).filter(([name]) => name !== 'target'))),
			})),
		}, entry.expected);
	});
}

test('the numbers are read block by block, and a block WordPress left out is not zero', () => {
	const { administrator, groupOverseer, neitherReportsNorAttendance, nothingReadable } = numbers;
	for (const answer of [administrator, numbers.nothingToDo, groupOverseer, neitherReportsNorAttendance, nothingReadable]) {
		const { reports = null, attendance = null, notices = null } = answer;
		// How many notices wait for approval is said only to who approves them: null, not zero, for the others.
		assert.deepEqual(structuredClone(admin.parseAdminNumbers(answer)), { reports, attendance, notices: notices && { waiting: null, ...notices } });
	}
	const { reports, attendance, notices } = administrator;
	for (const broken of [
		null,
		[],
		{ ...administrator, contractVersion: 2 },
		{ ...administrator, reports: { ...reports, received: -1 } },
		{ ...administrator, reports: { ...reports, expected: '79' } },
		{ ...administrator, reports: { ...reports, month: 13 } },
		{ ...administrator, attendance: { ...attendance, latestDate: 'yesterday' } },
		{ ...administrator, notices: {} },
		{ ...administrator, notices: { ...notices, waiting: -1 } },
	]) {
		assert.throws(() => admin.parseAdminNumbers(broken), /The overview numbers are invalid/);
	}
});

test('what waits is counted in kinds, and nothing waits only when every number is there', () => {
	const answered = (kind, count) => ({ kind, count, read: 'answered' });
	assert.deepEqual(structuredClone(admin.adminNeeds([answered('requests', 5), answered('reports', 0), answered('openParts', 6)])), {
		needs: [{ kind: 'requests', count: 5 }, { kind: 'openParts', count: 6 }],
		known: 'all',
	});
	assert.deepEqual(structuredClone(admin.adminNeeds([answered('requests', 0)])), { needs: [], known: 'all' });
	assert.equal(admin.adminNeeds([answered('requests', 0), { kind: 'reports', count: null, read: 'loading' }]).known, 'checking');
	assert.equal(admin.adminNeeds([answered('requests', 0), { kind: 'reports', count: null, read: 'failed' }]).known, 'some');
	// A block WordPress did not send although this account should have it.
	assert.equal(admin.adminNeeds([answered('requests', 0), answered('reports', null)]).known, 'some');
	// Read before, but not the last time: still shown, and not all of it is known.
	assert.deepEqual(structuredClone(admin.adminNeeds([{ kind: 'reports', count: 18, read: 'failed' }])), {
		needs: [{ kind: 'reports', count: 18 }],
		known: 'some',
	});
});

/* ------------------------------------------------------------------ */
/* The page                                                            */

const origin = 'https://example.test';
const deviceId = 'admin-needs-you-device';
const COORDINATOR = [
	'schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap', 'service-schedule:candidates', 'service-schedule:swap',
	'public-talks:candidates', 'public-talks:swap', 'support-roster:candidates', 'support-roster:swap', 'field-service:read', 'field-service:write',
	'attendance:read', 'attendance:write', 'territories:cards:read', 'territories:request', 'territories:complete', 'territories:manage',
	'participants:read', 'participants:write', 'emergency:read',
];
const unlinked = (scopes) => scopes.filter((scope) => scope !== 'assignments:self');

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

const busy = () => json({ code: 'clm_unavailable', message: 'WordPress is busy.' }, 503);
/** The administrator's numbers while no notice waits for approval. */
const nobodyWaits = { ...numbers.administrator, notices: { ...numbers.administrator.notices, waiting: 0 } };
const noRoute = () => json({ code: 'rest_no_route', message: 'No route was found.' }, 404);

function deferred() {
	let resolve;
	const promise = new Promise((done) => { resolve = done; });
	return { promise, resolve };
}

async function waitFor(predicate, description) {
	// Not the clock of the page, which a test may hold still.
	const started = performance.now();
	while (!predicate()) {
		if (performance.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

/** A date as the page writes it, in this machine's language. */
function friendly(iso, options = {}) {
	return new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'long', timeZone: 'UTC', ...options }).format(new Date(`${iso}T12:00:00Z`));
}

/** What GET assignments answers for somebody with one part this week. */
function ownAssignments() {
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
				title: 'Opening prayer',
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

/** The hall plan of the fixture, moved to this week. */
function hallPlan() {
	const plan = structuredClone(hallDuties.plan);
	const [first] = plan.weeks;
	return { ...plan, from: '2030-01-07', thisWeek: '2030-01-07', weeks: [{ ...first, weekStart: '2030-01-07' }] };
}

/** The page's offline store, in memory. */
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

/** What this device remembers for the Overview, as the page's own store hands it over (participant-web-app). */
function marksStore() {
	let saved = null;
	return {
		load: async () => structuredClone(saved),
		save: async (next) => { saved = structuredClone(next); },
		forget: async () => { saved = null; },
		current: () => structuredClone(saved),
	};
}

/** GET messages?board=1 with these notices, each { id, title, ... }. */
const noticesAnswer = (...notices) => () => json({
	messages: notices.map((over) => ({ ...fixture('mobile-overview-notices-v1.json').notices.memorial, ...over })),
	canSend: true,
	version: 'a'.repeat(64),
});

/**
 * The shell mounted for a Coordinator, unless `scopes` and `wpRole` say otherwise. `answers` names
 * what a route answers instead of the stock answer; `net.offline` takes the connection away.
 * `overviewMarks` is the page's store for what the device remembers (see marksStore); null on a page
 * opened before an update, which leaves it to localStorage.
 * `helpers` are more of the page's own, such as its toast.
 */
async function mountShell(t, { scopes = COORDINATOR, wpRole = 'clm_coordinator', me = {}, answers = {}, offline = null, net = {}, olderCore = false, overviewMarks = null, helpers = {} } = {}) {
	const module = olderCore ? await loadAdminWebApp(true) : admin;
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h1 id="clm-admin-title"></h1><p id="clm-admin-status"></p>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" type="button"></button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	const { window } = dom;
	const { document } = window;
	window.scrollTo = () => {};
	const scrolls = [];
	window.Element.prototype.scrollIntoView = function scrollIntoView(options) {
		scrolls.push({ node: this, options });
	};
	window.matchMedia = () => ({ matches: false });
	const calls = [];
	const open = countRequests(t);
	let underWay = 0;
	let mostAtOnce = 0;
	const linked = scopes.includes('assignments:self');
	const stock = {
		me: () => json({
			deviceId,
			mode: 'admin',
			scopes,
			participant: linked ? { participantId: 'p-avery', displayName: 'Avery Example' } : null,
			wpRole,
			wpRoleLabel: null,
			isAdministrator: false,
			...me,
		}),
		'territory-servant': noRoute,
		assignments: () => json(ownAssignments()),
		inbox: () => json({ items: [], unreadCount: 0, version: 'e'.repeat(64) }),
		schedule: () => json(cards.schedules.coordinator),
		'overview/admin': () => json(numbers.administrator),
		'hall-duties': () => json(hallPlan()),
	};
	const respond = async (call) => {
		if (net.offline) throw new TypeError('Failed to fetch');
		return ((await answers[call.route]?.(call)) ?? (await stock[call.route]?.(call))) ?? noRoute();
	};
	const globals = {
		window,
		document,
		HTMLElement: window.HTMLElement,
		HTMLButtonElement: window.HTMLButtonElement,
		HTMLInputElement: window.HTMLInputElement,
		HTMLSelectElement: window.HTMLSelectElement,
		HTMLTextAreaElement: window.HTMLTextAreaElement,
		CustomEvent: window.CustomEvent,
		Event: window.Event,
		MutationObserver: window.MutationObserver,
		navigator: {},
		fetch: open.counted(async (url, options = {}) => {
			const parsed = new URL(String(url));
			const call = {
				route: parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, ''),
				method: options.method ?? 'GET',
				query: Object.fromEntries(parsed.searchParams),
				body: options.body === undefined ? null : JSON.parse(options.body),
			};
			calls.push(call);
			underWay += 1;
			mostAtOnce = Math.max(mostAtOnce, underWay);
			try {
				return await respond(call);
			} finally {
				underWay -= 1;
			}
		}),
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	let session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const messages = [];
	const mounted = await module.mountAdminShell({
		root: document.querySelector('.clm-participant-shell'),
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: 'test',
		helpers: { showMessage: (text) => messages.push(text), offline, ...(overviewMarks ? { overviewMarks } : {}), ...helpers },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => {},
	});
	const content = document.querySelector('#clm-admin-content');
	let closed = false;
	const shell = {
		calls,
		/** Takes the shell down before the test ends, so that another can be mounted. */
		close() {
			if (!closed) mounted.unmount();
			closed = true;
		},
		content,
		document,
		messages,
		scrolls,
		window,
		bell: document.querySelector('#clm-admin-inbox-btn'),
		title: () => document.querySelector('#clm-admin-title').textContent,
		tabs: () => [...document.querySelectorAll('#clm-admin-nav button')].map((button) => button.textContent),
		openTab: (label) => [...document.querySelectorAll('#clm-admin-nav button')].find((button) => button.textContent === label).click(),
		refresh: () => document.querySelector('#clm-admin-refresh').click(),
		routes: () => calls.map(({ route }) => route),
		mostAtOnce: () => mostAtOnce,
		hero: () => [...content.querySelector('.clm-hero').querySelectorAll('p, h2')].map((node) => node.textContent),
		headings: () => [...content.querySelectorAll('h2.clm-section-title, .clm-overview-section h2')].map((node) => node.textContent),
		control: (key) => content.querySelector(`[data-clm-overview-control="${key}"]`),
		/** The notices at the top as [what it is, title]. */
		top: () => [...content.querySelectorAll('.clm-top-notice')]
			.map((card) => ['.clm-top-notice-kind', '.clm-top-notice-title'].map((part) => card.querySelector(part).textContent)),
		/** The rows under "Needs you" as [tile, title, line]. */
		needs: () => [...content.querySelectorAll('[data-clm-overview-control^="need:"]')]
			.map((row) => ['.clm-row-tile', '.clm-row-title', '.clm-row-line'].map((part) => row.querySelector(part)?.textContent)),
		/** What stands beside the heading of the meetings: "6 open parts", or null when nothing is open. */
		openParts: () => content.querySelector('.clm-overview-note--amber')?.textContent ?? null,
		/** What More says: { target: status or null }. */
		more: () => Object.fromEntries([...content.querySelectorAll('[data-clm-more-target]')]
			.map((row) => [row.dataset.clmMoreTarget, row.querySelector('.clm-more-status')?.textContent ?? null])),
		dialog: () => document.querySelector('.clm-admin-dialog'),
		dialogButton: (text) => [...(document.querySelector('.clm-admin-dialog')?.querySelectorAll('button') ?? [])].find((button) => (text instanceof RegExp ? text.test(button.textContent) : button.textContent === text)),
		/** Waits until nothing asked of WordPress is still on its way, or about to be asked. */
		settled: open.ended,
	};
	t.after(async () => {
		try {
			shell.close();
			await open.ended();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			window.close();
		}
	});
	return shell;
}

/** The Overview just opened is on the page, and the buttons are on again: both wait for the person's own week. */
const overviewUp = (shell) => waitFor(
	() => shell.content.querySelector('.clm-hero') !== null && !shell.document.querySelector('#clm-admin-refresh').disabled,
	'the Overview'
);

/** What was asked since [from], without what goes beside it: GET me, and the Inbox for the bell's number. */
function inTurn(shell, from) {
	return shell.routes().slice(from).filter((route) => !['me', 'inbox'].includes(route));
}

test('the Overview says what waits, what is open in the meetings and what is the person\'s own', async (t) => {
	const shell = await mountShell(t);
	await shell.settled();
	assert.deepEqual(shell.hero(), ['Needs you', '5 things to sort out', 'Thursday’s meeting is in 2 days']);
	assert.deepEqual(shell.needs(), [
		['6', 'Requests', 'From publishers'],
		['1', 'Notices to approve', '1 waiting'],
		['18', 'Reports missing', 'December: 61 of 79 are in'],
		['1', 'Attendance to enter', friendly('2030-01-06', { weekday: 'long' })],
	]);
	assert.deepEqual(shell.headings(), ['This week’s meetings', 'Your own week']);
	const [midweek, weekend] = shell.content.querySelectorAll('.clm-meeting-card');
	assert.equal(midweek.querySelector('h3').textContent, 'Thursday meeting');
	// When it is and what is open; how many parts are filled is not said, in words or as a bar.
	assert.deepEqual([...midweek.children].map((node) => node.localName), ['h3', 'p', 'ul', 'button']);
	assert.equal(midweek.querySelector('.clm-meeting-line').textContent, `${friendly('2030-01-10')}, in 2 days`);
	assert.equal(shell.content.querySelector('progress'), null);
	assert.doesNotMatch(shell.content.textContent, /filled/i);
	assert.equal(weekend.querySelector('h3').textContent, 'Saturday meeting');
	assert.ok(weekend.textContent.includes('Peter Lang visiting'));
	assert.equal(shell.openParts(), '6 open parts');
	assert.ok(shell.control('own:part:meeting:w1-prayer-main-prayer'));

	// Every control says where it belongs: no two read the same to a screen reader.
	const names = [...shell.content.querySelectorAll('button')].map((button) => button.getAttribute('aria-label') ?? button.textContent);
	assert.deepEqual(names.filter((name, index) => names.indexOf(name) !== index), []);
	assert.ok(names.includes('Replace Leo Fischer, Bible Reading, Thursday meeting'));
	assert.ok(names.includes('Choose Watchtower reader, Saturday meeting'));
});

test('a start reads what opens the page first, then the schedule, the numbers and the hall plan in bounded waves', async (t) => {
	const held = { schedule: deferred(), 'overview/admin': deferred(), 'hall-duties': deferred() };
	const hold = (route) => async () => { await held[route].promise; };
	const shell = await mountShell(t, { answers: Object.fromEntries(Object.keys(held).map((route) => [route, hold(route)])) });
	assert.deepEqual(shell.routes().slice(0, 3).sort(), ['assignments', 'me', 'territory-servant']);
	assert.deepEqual(shell.hero().slice(0, 2), ['Needs you', 'Checking what needs you…'], 'nothing is said to wait, or not to, before it is known');
	assert.deepEqual(shell.needs(), []);
	assert.ok(shell.control('own:part:meeting:w1-prayer-main-prayer'), 'the page is up meanwhile');
	const asked = (route) => shell.routes().filter((entry) => entry === route).length;
	// Boot keeps overview concurrency to 2 alongside the quiet Inbox check (<= 3 in flight).
	await waitFor(() => asked('schedule') === 1 && asked('overview/admin') === 1, 'the first wave (schedule and numbers)');
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(asked('hall-duties'), 0, 'the hall plan waits for wave 2 within the 3-request boot budget');
	held.schedule.resolve();
	await waitFor(() => asked('hall-duties') === 1, 'the hall plan');
	await waitFor(() => shell.hero()[1] === '2 things to sort out', 'schedule counts drawn');
	assert.equal(shell.hero()[2], 'Checking what needs you…');
	held['overview/admin'].resolve();
	await waitFor(() => shell.hero()[1] === '5 things to sort out', 'numbers counts drawn');
	held['hall-duties'].resolve();
	await shell.settled();
	assert.ok(shell.mostAtOnce() <= 3, 'at most three requests at once');
	assert.equal(asked('schedule'), 1);
});

test('nothing waiting is said only when everything answered', async (t) => {
	const quiet = {
		...cards.schedules.coordinator,
		today: '2030-02-18',
		publisherNotices: [],
		auxiliaryPioneerOpenCount: 0,
	};
	const answers = {
		schedule: () => json(quiet),
		assignments: () => {
			const own = ownAssignments();
			Object.assign(own, { from: '2030-02-16', to: '2030-05-31' });
			Object.assign(own.overview, { from: '2030-02-16', to: '2030-05-31', today: '2030-02-18', weekStart: '2030-02-18', weekEnd: '2030-02-24', items: [] });
			return json(own);
		},
		'overview/admin': () => json(numbers.nothingToDo),
	};
	const all = await mountShell(t, { answers });
	await all.settled();
	assert.equal(all.hero()[1], 'Nothing waiting');
	assert.deepEqual(all.needs(), []);
	// A meeting with nothing open is its day and its date.
	assert.equal(all.openParts(), null);
	assert.deepEqual(
		[...all.content.querySelectorAll('.clm-meeting-card')].map((card) => [...card.children].map((node) => node.textContent)),
		[['Thursday meeting', `${friendly('2030-02-21')}, in 3 days`], ['Saturday meeting', `${friendly('2030-02-23')}, in 5 days`]]
	);
	all.openTab('More');
	assert.equal(all.more().requests, 'None waiting');
	assert.equal(all.more()['ops:attendance'], null, 'nothing to enter needs no words');
	assert.equal(all.more().messages, 'None up now');
	all.close();

	// The same day without the numbers: what is missing is not zero.
	const some = await mountShell(t, { answers: { ...answers, 'overview/admin': busy } });
	await some.settled();
	assert.equal(some.hero()[1], 'Some numbers could not be loaded.');
	some.openTab('More');
	await some.settled();
	assert.equal(some.more().messages, null);
	assert.equal(some.more()['ops:field-service'], null);
	some.close();

	// An account that should have the reports, and an answer without them.
	const without = await mountShell(t, { answers: { ...answers, 'overview/admin': () => json(numbers.neitherReportsNorAttendance) } });
	await without.settled();
	assert.equal(without.hero()[1], 'Some numbers could not be loaded.');
	without.close();

	// A plugin that has no such numbers yet: those rows are not there, and nothing is missing.
	const older = await mountShell(t, { answers: { ...answers, 'overview/admin': noRoute } });
	await older.settled();
	assert.equal(older.hero()[1], 'Nothing waiting');
	older.openTab('More');
	assert.equal(older.more().messages, null);
	assert.equal(older.more()['ops:field-service'], null);
});

test('without the schedule or the numbers the page stands, and no number is made up', async (t) => {
	const shell = await mountShell(t, { answers: { schedule: busy, 'overview/admin': busy, 'hall-duties': busy } });
	await shell.settled();
	assert.equal(shell.hero()[1], 'Some numbers could not be loaded.');
	assert.deepEqual(shell.needs(), []);
	assert.ok(shell.content.textContent.includes('This week’s meetings could not be loaded. Check your connection and try again.'));
	assert.equal(shell.content.textContent.includes('The schedule isn’t available yet.'), false);
	assert.ok(shell.control('retry:schedule'));
	assert.ok(shell.control('retry:hero'));
	assert.equal(shell.content.querySelector('.clm-meeting-card'), null);
	assert.ok(shell.control('own:part:meeting:w1-prayer-main-prayer'));
	assert.doesNotMatch(shell.content.textContent, /\b0\b|Nothing waiting|None/);
	shell.openTab('More');
	await shell.settled();
	const { 'emergency-info': family, ...sections } = shell.more();
	assert.equal(family, 'Your family');
	assert.deepEqual(Object.values(sections).filter((status) => status !== null), []);
});

test('an account linked to no publisher has the same Overview without a week of its own, and asks for none', async (t) => {
	const shell = await mountShell(t, { scopes: unlinked(COORDINATOR) });
	await shell.settled();
	assert.equal(shell.hero()[1], '5 things to sort out');
	assert.deepEqual(shell.headings(), ['This week’s meetings']);
	assert.equal(shell.bell.hidden, true, 'no bell');
	assert.equal(shell.routes().includes('assignments'), false);
	assert.equal(shell.routes().includes('inbox'), false);
	shell.openTab('More');
	assert.deepEqual([...shell.content.querySelectorAll('.clm-more-heading')].map((node) => node.textContent), ['Meetings', 'Field service', 'Congregation', 'This app']);
	assert.equal('away-dates' in shell.more(), false);
	assert.equal('emergency-info' in shell.more(), false);
	shell.openTab('Overview');
	shell.refresh();
	await shell.settled();
	assert.equal(shell.routes().includes('assignments'), false, 'nor on Refresh');
});

test('More lists every section without a slot once, in its group, with how things stand', async (t) => {
	const shell = await mountShell(t, {
		me: { pioneerHours: true, canManageShepherding: true, canDecideAuxiliaryPioneer: true },
		answers: { 'pioneer-hours': () => json(pioneerHours.overview) },
	});
	await shell.settled();
	assert.deepEqual(shell.tabs(), ['Overview', 'Schedule', 'Maps', 'People', 'More']);
	shell.openTab('More');
	await shell.settled();
	const groups = [...shell.content.querySelectorAll('.clm-more-group')].map((group) => [
		group.querySelector('h2').textContent,
		[...group.querySelectorAll('.clm-more-item')].map((row) => [row.querySelector('.clm-more-item-label'), row.querySelector('.clm-more-status')].map((node) => node?.textContent ?? '').join(': ').replace(/: $/, '')),
	]);
	const pioneer = groups[3][1].find((row) => row.startsWith('Pioneer hours'));
	assert.deepEqual(groups, [
		['Meetings', ['Requests: 6 waiting', `Public talks: ${friendly('2030-01-12')}`, 'Attendance: To enter', `Special events: ${friendly('2030-01-15')}`]],
		['Field service', ['Reports: 61 of 79 in', 'Field service meetings']],
		['Congregation', ['Notice board: 1 waiting', 'Hall cleaning: Group 1', 'Shepherding']],
		['For you', ['My report', 'Away dates', 'Talk outlines', pioneer, 'Emergency info: Your family']],
		['This app', ['Connect phones', 'Settings']],
	]);
	const text = shell.content.textContent;
	for (const name of ['Leo Fischer', 'Peter Lang', 'Avery Example', 'Morgan Example', 'Riley Example', 'Blake Example']) {
		assert.equal(text.includes(name), false, `${name} is not named on More`);
	}
	for (const row of shell.content.querySelectorAll('.clm-more-item')) {
		const status = row.querySelector('.clm-more-status')?.textContent;
		assert.equal(row.getAttribute('aria-label'), status ? `${row.querySelector('.clm-more-item-label').textContent}, ${status}` : null);
	}
});

test('whoever signs in, the bar has at most five slots with More last, and every other section is a row of More', async (t) => {
	const servantFixture = fixture('mobile-territory-servant-v1.json');
	const roles = [
		['clm_coordinator', COORDINATOR],
		['clm_service_overseer', [
			'schedule:read', 'assignments:self', 'service-schedule:candidates', 'service-schedule:swap', 'field-service:read', 'field-service:write',
			'territories:cards:read', 'territories:request', 'territories:complete', 'territories:manage', 'participants:read',
		]],
		['clm_secretary', [
			'schedule:read', 'assignments:self', 'field-service:read', 'field-service:write', 'attendance:read', 'attendance:write', 'participants:read', 'participants:write', 'emergency:read',
		]],
		['clm_secretary', ['schedule:read']],
		['clm_group_overseer', ['schedule:read', 'assignments:self', 'public-talks:candidates', 'public-talks:swap']],
		['clm_group_overseer', ['session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write']],
	];
	for (const [wpRole, scopes] of roles) {
		for (const servant of [false, true]) {
			const shell = await mountShell(t, {
				scopes,
				wpRole,
				answers: {
					'territory-cards': () => json({ ...servantFixture.servant.portfolio, accessMode: 'allocated' }),
					...(servant ? { 'territory-servant': () => json(servantFixture.servant) } : {}),
				},
			});
			await shell.settled();
			const bar = shell.tabs();
			const who = `${wpRole} ${scopes.length}${servant ? ', territory servant' : ''}: ${bar.join(', ')}`;
			assert.ok(bar.length <= 5, who);
			assert.equal(bar.at(-1), 'More', who);
			assert.equal(bar[0], scopes.includes('schedule:read') ? 'Overview' : 'Service', who);
			if (servant) assert.ok(bar.includes('Maps'), who);
			shell.openTab('More');
			await shell.settled();
			const rows = Object.keys(shell.more());
			assert.equal(new Set(rows).size, rows.length, who);
			for (const target of ['messages', 'hall', 'settings', ...(scopes.includes('attendance:read') ? ['ops:attendance'] : [])]) {
				assert.ok(rows.includes(target), `${target} for ${who}`);
			}
			// Field service has a slot or a row, never both and never neither.
			assert.equal(rows.includes('ops:field-service'), scopes.includes('field-service:read') && !bar.includes('Service'), who);
			shell.close();
		}
	}
});

test('the names for a midweek part say when each had it last, and how often with the same partner', async (t) => {
	const history = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-outline-and-part-history-v1.json', import.meta.url), 'utf8'));
	let answer = history.candidates;
	const shell = await mountShell(t, { answers: { 'parts/w1-reading/candidates': () => json(answer) } });
	await shell.settled();
	const open = async () => {
		shell.control('choose:midweek:part:w1-reading:main:student').click();
		await waitFor(() => shell.document.querySelector('input[name="clm-swap-candidate"]') !== null, 'who can do it');
		return shell.document.querySelector('.clm-admin-dialog');
	};
	/** What is under a name, as a screen reader reads it with the name. */
	const under = (dialog, id) => (dialog.querySelector(`input[value="${id}"]`).getAttribute('aria-describedby') || '')
		.split(' ').filter(Boolean).map((note) => shell.document.getElementById(note).textContent);
	let dialog = await open();
	assert.deepEqual(under(dialog, 'p-miriam'), ['Had an assignment last week', ...history.candidateLines['p-miriam']]);
	for (const id of ['p-hannah', 'p-rachel', 'p-lea']) assert.deepEqual(under(dialog, id), history.candidateLines[id]);
	assert.ok(dialog.textContent.includes(history.candidateHelp.withPartner));
	shell.dialogButton('Close').click();

	// Nobody has the other half yet: nothing is said about a partner.
	answer = { candidates: history.candidates.candidates.map((candidate) => ({ ...candidate, lastPairedWithCounterpartDate: null, counterpartPairCount: null, counterpartName: null })) };
	dialog = await open();
	assert.ok(dialog.textContent.includes(history.candidateHelp.withoutPartner));
	assert.deepEqual(under(dialog, 'p-rachel'), []);
	shell.dialogButton('Close').click();

	// Any other duty, and a plugin older than 0.1.316, sends none of it: nothing to explain.
	answer = { candidates: [{ id: 'p-noah', displayName: 'Noah Example', workedPreviousWeek: true }] };
	dialog = await open();
	assert.deepEqual(under(dialog, 'p-noah'), ['Had an assignment last week']);
	assert.ok(!dialog.textContent.includes('six months'));
});

test('Replace on the Overview changes the part there: the cards are drawn again, the focus comes back, and Undo waits on the Schedule', async (t) => {
	let saved = false;
	const shell = await mountShell(t, {
		answers: {
			schedule: () => {
				const schedule = structuredClone(cards.schedules.coordinator);
				if (saved) schedule.publisherNotices = schedule.publisherNotices.filter((notice) => notice.id !== 'notice-1');
				return json(schedule);
			},
			'parts/w1-reading/candidates': () => json({ candidates: [{ id: 'p-leo', displayName: 'Leo Fischer' }, { id: 'p-noah', displayName: 'Noah Example' }] }),
			'assignment-slots': () => {
				saved = true;
				return json({ success: true, undo: { weekId: 'w1', revisionId: 'rev-1', stateToken: 'b'.repeat(64) } });
			},
		},
	});
	await shell.settled();
	const key = 'choose:midweek:part:w1-reading:main:student';
	assert.equal(shell.control(key).textContent, 'Replace');
	const schedules = shell.routes().filter((route) => route === 'schedule').length;
	shell.control(key).click();
	await waitFor(() => shell.document.querySelector('input[name="clm-swap-candidate"][value="p-noah"]') !== null, 'who can do it');
	shell.document.querySelector('input[name="clm-swap-candidate"][value="p-noah"]').click();
	shell.dialogButton('Review change').click();
	await waitFor(() => shell.dialogButton(/^Save /) !== undefined, 'the review step');
	shell.dialogButton(/^Save /).click();
	await waitFor(() => shell.messages.includes('Change saved. Undo is on the Schedule.'), 'the saved change');
	await shell.settled();
	assert.equal(shell.calls.filter(({ route, method }) => route === 'assignment-slots' && method === 'PUT').length, 1);
	assert.equal(shell.routes().filter((route) => route === 'schedule').length, schedules + 1, 'the schedule is read again once');
	assert.equal(shell.title(), 'Overview', 'the person stays where they were');
	// What a screen reader was told when the page opened has the old number, so it is told again.
	assert.equal(shell.messages.at(-1), 'Overview updated. 5 things to sort out.');
	assert.equal(shell.control(key), null, 'the part is no longer open');
	assert.equal(shell.openParts(), '5 open parts');
	assert.equal(shell.hero()[1], '5 things to sort out');
	// The part went from the card, so its meeting takes the focus.
	assert.equal(shell.document.activeElement.id, 'clm-meeting-midweek');

	shell.openTab('Schedule');
	await waitFor(() => shell.content.querySelector('[data-clm-schedule-undo="1"]') !== null, 'the Undo banner');
	// The Undo is here, so the banner does not say where it is.
	assert.ok(shell.content.querySelector('[data-clm-schedule-undo="1"]').textContent.startsWith('Change saved.Undo'));
});

test('a change saved on the Overview without an Undo does not send anyone to look for one', async (t) => {
	const shell = await mountShell(t, {
		answers: {
			'parts/w1-reading/candidates': () => json({ candidates: [{ id: 'p-noah', displayName: 'Noah Example' }] }),
			'assignment-slots': () => json({ success: true }),
		},
	});
	await shell.settled();
	shell.control('choose:midweek:part:w1-reading:main:student').click();
	await waitFor(() => shell.document.querySelector('input[name="clm-swap-candidate"]') !== null, 'who can do it');
	shell.document.querySelector('input[name="clm-swap-candidate"]').click();
	shell.dialogButton('Review change').click();
	shell.dialogButton('Save change').click();
	await waitFor(() => shell.messages.includes('Change saved.'), 'the saved change');
	await shell.settled();
	assert.equal(shell.messages.some((text) => text.includes('Undo is on the Schedule.')), false);
});

test('a change that is saved while the schedule cannot be read again says so, and does not call the page updated', async (t) => {
	let saved = false;
	const shell = await mountShell(t, {
		answers: {
			schedule: () => (saved ? json({ code: 'server_error', message: 'Not now.' }, 500) : json(cards.schedules.coordinator)),
			'parts/w1-reading/candidates': () => json({ candidates: [{ id: 'p-noah', displayName: 'Noah Example' }] }),
			'assignment-slots': () => {
				saved = true;
				return json({ success: true });
			},
		},
	});
	await shell.settled();
	const before = shell.messages.filter((text) => text.startsWith('Overview updated.')).length;
	shell.control('choose:midweek:part:w1-reading:main:student').click();
	await waitFor(() => shell.document.querySelector('input[name="clm-swap-candidate"]') !== null, 'who can do it');
	shell.document.querySelector('input[name="clm-swap-candidate"]').click();
	shell.dialogButton('Review change').click();
	shell.dialogButton('Save change').click();
	await waitFor(() => shell.messages.some((text) => text.startsWith('Change saved.')), 'the saved change');
	await shell.settled();
	assert.match(shell.messages.at(-1), /^Change saved\. The schedule could not be loaded again\./);
	assert.equal(shell.messages.filter((text) => text.startsWith('Overview updated.')).length, before);
});

test('a part somebody else changed first is said in the dialog, and closing it goes back to the row on the fresh card', async (t) => {
	let taken = false;
	const shell = await mountShell(t, {
		answers: {
			schedule: () => {
				const schedule = structuredClone(cards.schedules.coordinator);
				if (taken) schedule.publisherNotices = schedule.publisherNotices.filter((notice) => notice.id !== 'notice-1');
				return json(schedule);
			},
			'parts/w1-study/candidates': () => json({ candidates: [{ id: 'p-noah', displayName: 'Noah Example' }] }),
			'assignment-slots': () => {
				taken = true;
				return json({ code: 'clm_stale_assignment', message: 'Someone else changed this assignment.' }, 409);
			},
		},
	});
	await shell.settled();
	const key = 'choose:midweek:part:w1-study:main:reader';
	assert.equal(shell.control(key).textContent, 'Choose');
	shell.control(key).click();
	await waitFor(() => shell.document.querySelector('input[name="clm-swap-candidate"]') !== null, 'who can do it');
	shell.document.querySelector('input[name="clm-swap-candidate"]').click();
	shell.dialogButton('Review change').click();
	await waitFor(() => shell.dialogButton(/^Save /) !== undefined, 'the review step');
	shell.dialogButton(/^Save /).click();
	await waitFor(() => shell.dialog()?.textContent.includes('Close this to see the latest list.') === true, 'what went wrong');
	assert.equal(shell.openParts(), '5 open parts', 'the card behind it is the latest');
	await shell.settled();
	shell.dialogButton('Close').click();
	assert.equal(shell.dialog(), null);
	assert.equal(shell.document.activeElement, shell.control(key), 'the focus is on the same row of the new card');
});

test('a saved copy shows how things stood, without a button to change them', async (t) => {
	for (const scopes of [COORDINATOR, unlinked(COORDINATOR)]) {
		const offline = offlineStore();
		const net = { offline: false };
		const online = await mountShell(t, { scopes, offline, net });
		await online.settled();
		assert.ok(online.content.querySelector('.clm-pill'), 'a part can be chosen for');

		// The connection goes, and Refresh is tapped.
		net.offline = true;
		online.refresh();
		await waitFor(() => online.content.querySelector('.clm-offline-banner') !== null, 'the saved copy');
		await online.settled();
		assert.equal(online.content.querySelector('.clm-pill'), null, 'no Choose or Replace');
		const note = online.content.querySelector('.clm-offline-banner');
		assert.equal(note.textContent, 'Saved copy from 10:00');
		assert.equal(note, online.content.querySelector('.clm-hero').firstElementChild, 'one slim line in the header');
		assert.ok(online.content.querySelector('.clm-meeting-card'), 'the meetings are still there');
		online.close();

		// Started without a connection.
		const started = await mountShell(t, { scopes, offline, net });
		await waitFor(() => started.content.querySelector('.clm-meeting-card') !== null, 'the saved meetings');
		assert.ok(started.content.querySelector('.clm-offline-banner'));
		assert.equal(started.content.querySelector('.clm-pill'), null);
		assert.notEqual(started.hero()[1], 'Nothing waiting');

		// Refresh with the connection back brings everything back.
		net.offline = false;
		started.refresh();
		await waitFor(() => started.content.querySelector('.clm-offline-banner') === null && started.content.querySelector('.clm-pill') !== null, 'the live Overview');
		await started.settled();
		assert.equal(started.hero()[1], '5 things to sort out');
		started.close();
	}
});

test('Attendance opened from "Needs you" shows the month that lacks one', async (t) => {
	const shell = await mountShell(t, {
		answers: {
			'overview/admin': () => json({ ...numbers.administrator, attendance: { toEnter: 2, latestDate: '2029-12-30', latestWeekStart: '2029-12-24' } }),
			attendance: ({ query }) => json({ month: Number(query.month), year: Number(query.year), meetings: [] }),
		},
	});
	await shell.settled();
	const row = () => shell.control('need:attendance');
	assert.equal(row().querySelector('.clm-row-line').textContent, `2 meetings, latest ${friendly('2029-12-30', { weekday: 'long' })}`);
	row().click();
	await waitFor(() => shell.calls.some(({ route }) => route === 'attendance'), 'the month asked for');
	const { query } = shell.calls.find(({ route }) => route === 'attendance');
	assert.deepEqual([query.year, query.month], ['2029', '12']);
	await shell.settled();

	// Opened from More it starts, as always, at the month now.
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="ops:attendance"]').click();
	await waitFor(() => shell.calls.filter(({ route }) => route === 'attendance').length === 2, 'the month now');
	assert.notDeepEqual(shell.calls.filter(({ route }) => route === 'attendance')[1].query, query);
});

test('Attendance opened from "Needs you" is at the meeting to enter, once, and its save bar rests on the bar in view', async (t) => {
	const meeting = (kind, date, attendance) => ({
		kind, weekStart: '2029-12-24', date, attendance, skipped: false, manualSkip: false, skipReason: null,
		automaticSkip: false, automaticReason: null, circuitVisit: false,
	});
	const shell = await mountShell(t, {
		answers: {
			'overview/admin': () => json({ ...numbers.administrator, attendance: { toEnter: 1, latestDate: '2029-12-30', latestWeekStart: '2029-12-24' } }),
			attendance: ({ query }) => json({
				month: Number(query.month),
				year: Number(query.year),
				meetings: Number(query.month) === 12
					? [meeting('midweek', '2029-12-06', 80), meeting('midweek', '2029-12-27', 81), meeting('weekend', '2029-12-30', null)]
					: [],
			}),
		},
	});
	await shell.settled();
	shell.control('need:attendance').click();
	await waitFor(() => shell.scrolls.length > 0, 'the meeting');
	const [{ node: card, options }] = shell.scrolls;
	assert.ok(card.matches('.clm-ops-card'));
	assert.equal(card.querySelector('.clm-ops-card-date').textContent, 'Sunday, 30 December 2029');
	assert.deepEqual(options, { block: 'start' });
	const title = card.querySelector('.clm-ops-card-title');
	assert.equal(shell.document.activeElement, title, 'a screen reader is there too');

	// The publishers' bar is in the page as well, hidden, and has no height.
	const publishersBar = shell.document.createElement('nav');
	publishersBar.className = 'clm-bottom-nav';
	shell.document.body.prepend(publishersBar);
	const bar = shell.document.querySelector('#clm-admin-nav');
	bar.classList.add('clm-bottom-nav');
	Object.defineProperty(bar, 'offsetHeight', { value: 74 });
	const field = card.querySelector('input[type="text"]');
	field.value = '88';
	field.dispatchEvent(new shell.window.Event('input', { bubbles: true }));
	assert.ok(shell.content.querySelector('.clm-ops-sticky-bar'));
	assert.equal(shell.document.documentElement.style.getPropertyValue('--clm-bottom-nav-height'), '74px');
	field.value = '';
	field.dispatchEvent(new shell.window.Event('input', { bubbles: true }));

	// Read again, or another month and back: the page is where the person left it.
	const months = () => shell.calls.filter(({ route }) => route === 'attendance').map(({ query }) => query.month);
	const press = (text) => [...shell.content.querySelectorAll('button')].find((button) => button.textContent === text).click();
	shell.refresh();
	await waitFor(() => months().length === 2, 'the month again');
	await shell.settled();
	press('Previous');
	await waitFor(() => months().length === 3, 'the month before');
	await shell.settled();
	press('Next');
	await waitFor(() => months().length === 4, 'the month again');
	await shell.settled();
	assert.deepEqual(months(), ['12', '12', '11', '12']);
	assert.equal(shell.scrolls.length, 1);
});

test('"Reports missing" opens Reports at who is missing, once; the Reports row of More opens everyone', async (t) => {
	const report = (id, firstName, sent) => ({
		participantId: id, groupId: 1, participant: { firstName, lastName: 'Example' }, participantActive: true, pioneerStatus: 'publisher',
		id: sent ? `report-${id}` : null, ministry: sent, bibleStudies: 0, hours: null, pioneerAux: false, remarks: '',
	});
	const shell = await mountShell(t, {
		answers: {
			'field-service': () => json({
				month: 12, year: 2029, groups: [{ id: 1, label: 'Group 1' }],
				reports: [report('p1', 'Alex', true), report('p2', 'Jordan', false), report('p3', 'Casey', true)],
			}),
		},
	});
	const filter = () => shell.content.querySelector('[data-clm-fs-status][aria-pressed="true"]');
	const listed = () => ['Alex Example', 'Jordan Example', 'Casey Example'].filter((name) => shell.content.querySelector('.clm-ops-list').textContent.includes(name));
	await shell.settled();
	shell.control('need:reports').click();
	await waitFor(() => shell.content.querySelector('.clm-ops-list .clm-ops-card') !== null, 'the reports');
	assert.equal(filter().textContent, 'Missing (1)');
	assert.deepEqual(listed(), ['Jordan Example']);
	assert.equal(shell.document.activeElement, filter());
	assert.equal(shell.scrolls.length, 1);
	assert.ok(shell.scrolls[0].node.contains(filter()));
	assert.deepEqual(shell.scrolls[0].options, { block: 'start' });

	shell.refresh();
	await shell.settled();
	assert.equal(shell.scrolls.length, 1, 'not again at a Refresh');

	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="ops:field-service"]').click();
	await waitFor(() => filter() !== null, 'the reports from More');
	await shell.settled();
	assert.equal(filter().textContent, 'All (3)');
	assert.deepEqual(listed(), ['Alex Example', 'Jordan Example', 'Casey Example']);
	assert.equal(shell.scrolls.length, 1);
});

test('the bell counts again at a Refresh of the Overview and of More, and once the connection is back after a start without one', async (t) => {
	const offline = offlineStore();
	const net = { offline: false };
	let unread = 2;
	const answers = { inbox: () => json({ items: [], unreadCount: unread, version: 'e'.repeat(64) }) };
	const shell = await mountShell(t, { offline, net, answers });
	const badge = (page) => (page.document.querySelector('#clm-admin-inbox-badge').hidden ? null : page.document.querySelector('#clm-admin-inbox-badge').textContent);
	await shell.settled();
	assert.equal(badge(shell), '2');
	unread = 3;
	shell.refresh();
	await shell.settled();
	assert.equal(badge(shell), '3');
	shell.openTab('More');
	unread = 4;
	shell.refresh();
	await shell.settled();
	assert.equal(badge(shell), '4');
	assert.ok(shell.mostAtOnce() <= 4, `${shell.mostAtOnce()} requests at once`);
	shell.close();

	net.offline = true;
	const started = await mountShell(t, { offline, net, answers });
	await waitFor(() => started.content.querySelector('.clm-offline-banner') !== null, 'the saved copy');
	await started.settled();
	assert.equal(badge(started), null, 'nothing is known of it');
	net.offline = false;
	started.refresh();
	await waitFor(() => badge(started) === '4', 'the number');
	await started.settled();
});

test('without a connection More says why most of it is missing, and a section that cannot be read says what it needs', async (t) => {
	const offline = offlineStore();
	const net = { offline: false };
	const online = await mountShell(t, { offline, net });
	await online.settled();
	online.openTab('More');
	assert.equal(online.content.querySelector('.clm-offline-banner'), null);
	online.close();

	net.offline = true;
	const shell = await mountShell(t, { offline, net });
	await waitFor(() => shell.content.querySelector('.clm-offline-banner') !== null, 'the saved copy');
	await shell.settled();
	shell.openTab('More');
	const note = shell.content.firstElementChild;
	assert.ok(note.matches('.clm-offline-banner'));
	assert.deepEqual([...note.children].map((node) => node.textContent), ['You are offline', 'Some sections are not shown. Reconnect and refresh to see everything.']);
	for (const [target, title] of [['messages', 'Notice board'], ['hall', 'Hall cleaning']]) {
		shell.openTab('More');
		shell.content.querySelector(`[data-clm-more-target="${target}"]`).click();
		await waitFor(() => shell.title() === title && shell.content.textContent !== '', title);
		await shell.settled();
		assert.equal(shell.content.querySelector('.clm-load-error-alert[role="alert"]')?.textContent, 'This needs a connection.');
		assert.equal(shell.content.querySelector('button[data-clm-retry="1"]')?.textContent, 'Try again');
	}

	net.offline = false;
	shell.openTab('More');
	shell.refresh();
	await waitFor(() => shell.content.querySelector('.clm-offline-banner') === null, 'More with everything');
	assert.ok('requests' in shell.more());
	await shell.settled();
});

test('an error of WordPress itself is not called a missing connection', async (t) => {
	const failed = () => json({ code: 'internal_server_error', message: 'Something went wrong.' }, 500);
	const shell = await mountShell(t, { answers: { messages: failed } });
	await shell.settled();
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="messages"]').click();
	await waitFor(() => shell.messages.includes('Something went wrong.'), 'what went wrong');
	assert.equal(shell.content.textContent.includes('This needs a connection.'), false);
});

test('the dots of More are as heavy as the other icons look, and Requests has an icon of its own', async (t) => {
	const shell = await mountShell(t);
	await shell.settled();
	const weights = Object.fromEntries([...shell.document.querySelectorAll('#clm-admin-nav button')]
		.map((button) => [button.textContent, button.querySelector('path').getAttribute('stroke-width')]));
	assert.deepEqual(weights, { Overview: '2', Schedule: '2', Maps: '2', People: '2', More: '3.6' });
	shell.openTab('More');
	const icons = [...shell.content.querySelectorAll('[data-clm-more-target]')]
		.map((row) => [row.dataset.clmMoreTarget, [...row.querySelectorAll('path')].map((path) => path.getAttribute('d')).join(' ')]);
	const drawn = Object.fromEntries(icons);
	assert.ok(drawn.requests);
	assert.deepEqual(icons.filter(([, path]) => path === drawn.requests).map(([target]) => target), ['requests']);
	assert.ok(drawn['emergency-info'], 'the warning triangle stays with Emergency info');
});

// Attendance without a scope of it: what GET me says of the person decides, and says again at each Refresh.
const GROUP_OVERSEER = ['schedule:read', 'assignments:self'];
const ELDER = { canViewAttendance: true, canEditAttendance: true, attendanceEntry: null };
const NEITHER = { canViewAttendance: false, canEditAttendance: false, attendanceEntry: null };

/** A Group Overseer's page, whose GET me says what `site.access` holds then, and waits for `site.held`. */
async function mountGroupOverseer(t, access, answers = {}) {
	const site = { access, held: null };
	const shell = await mountShell(t, {
		scopes: GROUP_OVERSEER,
		wpRole: 'clm_group_overseer',
		answers: {
			me: async () => {
				await site.held;
				return json({
					deviceId,
					mode: 'admin',
					scopes: GROUP_OVERSEER,
					participant: { participantId: 'p-avery', displayName: 'Avery Example' },
					wpRole: 'clm_group_overseer',
					wpRoleLabel: null,
					isAdministrator: false,
					...site.access,
				});
			},
			attendance: ({ query }) => json(query.month
				? { month: Number(query.month), year: Number(query.year), meetings: [] }
				: attendanceEntry.attendantMonth),
			...answers,
		},
	});
	await shell.settled();
	return { ...shell, site };
}

test('an elder without an attendance scope has "Attendance to enter" too, and an attendant\'s few days are not in it', async (t) => {
	const shell = await mountGroupOverseer(t, ELDER);
	assert.ok(shell.needs().some(([, title]) => title === 'Attendance to enter'));
	shell.openTab('More');
	await shell.settled();
	assert.equal(shell.more()['ops:attendance'], 'To enter');

	// Refresh finds an attendant now, for whom WordPress sends no such number.
	shell.openTab('Overview');
	await shell.settled();
	const held = deferred();
	shell.site.held = held.promise;
	shell.site.access = attendanceEntry.attendantProfile;
	const { attendance, ...withoutAttendance } = numbers.administrator;
	assert.ok(attendance);
	const from = shell.calls.length;
	shell.refresh();
	await waitFor(() => shell.routes().slice(from).includes('hall-duties'), 'the rest of the Overview');
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.ok(shell.control('need:attendance'));
	held.resolve();
	await waitFor(() => shell.control('need:attendance') === null, 'the row to go with GET me, though nothing else is read after it');
	assert.equal(shell.hero().includes('Some numbers could not be loaded.'), false);
	assert.deepEqual(structuredClone(admin.parseAdminNumbers(withoutAttendance)).attendance, null);
});

test('More has Attendance as soon as GET me allows it, and nothing opened from More goes with it', async (t) => {
	const shell = await mountGroupOverseer(t, NEITHER);
	shell.openTab('More');
	await shell.settled();
	assert.equal('ops:attendance' in shell.more(), false);
	// GET me is the last to answer: nothing after it draws More again.
	const refreshHeld = async (access) => {
		const held = deferred();
		shell.site.held = held.promise;
		shell.site.access = access;
		const from = shell.calls.length;
		shell.refresh();
		await waitFor(() => shell.routes().slice(from).includes('hall-duties'), 'the rest of More');
		await new Promise((resolve) => setTimeout(resolve, 30));
		return held;
	};
	(await refreshHeld(ELDER)).resolve();
	await waitFor(() => 'ops:attendance' in shell.more(), 'the row');
	await shell.settled();

	// The Inbox was opened meanwhile: it stays.
	const held = await refreshHeld(NEITHER);
	shell.bell.click();
	await waitFor(() => shell.title() === 'Inbox', 'the Inbox');
	held.resolve();
	await shell.settled();
	assert.equal(shell.title(), 'Inbox');
	shell.openTab('More');
	assert.equal('ops:attendance' in shell.more(), false);
	await shell.settled();
});

test('Pioneer hours opened from More stay when GET me changes what the section behind them is', async (t) => {
	const shell = await mountGroupOverseer(t, { ...ELDER, pioneerHours: true }, { 'pioneer-hours': () => json(pioneerHours.overview) });
	shell.openTab('More');
	await shell.settled();
	shell.content.querySelector('[data-clm-more-target="ops:attendance"]').click();
	await shell.settled();
	shell.openTab('More');
	await shell.settled();
	shell.content.querySelector('[data-clm-more-target="pioneer-hours"]').click();
	await waitFor(() => shell.content.querySelector('[data-clm-own-section-open]') !== null, 'Pioneer hours');
	await shell.settled();
	shell.site.access = { ...attendanceEntry.attendantProfile, pioneerHours: true };
	const profiles = shell.routes().filter((route) => route === 'me').length;
	shell.refresh();
	await waitFor(() => shell.routes().filter((route) => route === 'me').length > profiles, 'GET me');
	await shell.settled();
	assert.ok(shell.content.querySelector('[data-clm-own-section-open]'), 'still there');
	assert.equal(shell.messages.some((text) => text.startsWith('Your responsibilities changed')), false);
});

test('More takes this month\'s hours and the own week although GET me of the same Refresh answered first', async (t) => {
	let held = null;
	const later = (answer) => async () => {
		if (held === null) return busy();
		await held.promise;
		return answer();
	};
	const shell = await mountGroupOverseer(t, { ...ELDER, pioneerHours: true }, {
		'pioneer-hours': later(() => json(pioneerHours.overview)),
		assignments: later(() => json(ownAssignments())),
	});
	shell.openTab('More');
	await shell.settled();
	assert.equal(shell.more()['pioneer-hours'], null);
	assert.equal('away-dates' in shell.more(), false);

	held = deferred();
	const from = shell.calls.length;
	shell.refresh();
	const asked = () => shell.routes().slice(from);
	await waitFor(() => ['me', 'pioneer-hours', 'assignments'].every((route) => asked().includes(route)), 'the three requests');
	await new Promise((resolve) => setTimeout(resolve, 30));
	held.resolve();
	await shell.settled();
	assert.ok(shell.more()['pioneer-hours'], 'this month\'s hours');
	assert.ok('away-dates' in shell.more(), 'and the rows that come with the own week');
});

test('Refresh reads the same again on the Overview and on More, and More says it anew', async (t) => {
	let answer = numbers.administrator;
	const shell = await mountShell(t, { answers: { 'overview/admin': () => json(answer) } });
	await shell.settled();
	// GET me goes beside it, for a privacy notice that may wait, and the Inbox, for the bell's number.
	const since = (from) => inTurn(shell, from);
	let from = shell.calls.length;
	shell.refresh();
	await shell.settled();
	assert.deepEqual(since(from).sort(), ['assignments', 'hall-duties', 'messages', 'overview/admin', 'reports', 'schedule']);
	assert.equal(shell.routes().slice(from).filter((route) => route === 'inbox').length, 1);

	shell.openTab('More');
	await shell.settled();
	assert.equal(shell.more()['ops:field-service'], '61 of 79 in');
	const row = () => shell.content.querySelector('[data-clm-more-target="ops:field-service"]');
	row().focus();
	answer = numbers.nothingToDo;
	from = shell.calls.length;
	shell.refresh();
	await waitFor(() => shell.more()['ops:field-service'] === '79 of 79 in', 'the new number');
	await shell.settled();
	assert.deepEqual(since(from).sort(), ['hall-duties', 'overview/admin', 'schedule']);
	assert.equal(shell.document.activeElement, row(), 'the row keeps the focus');
	assert.equal(shell.more()['ops:attendance'], null);
});

test('a section opened meanwhile is not drawn over, and an answer that comes after a change of page is kept', async (t) => {
	const held = deferred();
	const shell = await mountShell(t, { answers: { 'overview/admin': async () => { await held.promise; } } });
	await waitFor(() => shell.routes().includes('overview/admin'), 'the numbers asked for');
	shell.openTab('Schedule');
	await waitFor(() => shell.content.querySelector('.clm-schedule-week-bar') !== null, 'the schedule');
	held.resolve();
	await shell.settled();
	assert.ok(shell.content.querySelector('.clm-schedule-week-bar'), 'the schedule stays');
	assert.equal(shell.content.querySelector('.clm-hero'), null);
	shell.openTab('More');
	assert.equal(shell.more()['ops:field-service'], '61 of 79 in');
});

test('a page that still holds an older core shows what waits and every section, as plain lists', async (t) => {
	const shell = await mountShell(t, { olderCore: true });
	await shell.settled();
	assert.equal(shell.content.querySelector('.clm-hero'), null);
	const glance = shell.content.querySelector('.clm-glance-card');
	assert.ok(glance.textContent.includes('4 things to sort out'));
	assert.ok(shell.content.textContent.includes('Opening prayer'));
	assert.deepEqual(shell.tabs(), ['Overview', 'Schedule', 'Maps', 'People', 'More']);
	shell.openTab('More');
	const labels = [...shell.content.querySelectorAll('.clm-more-item-label')].map((node) => node.textContent);
	assert.ok(labels.includes('Requests, 6 waiting'));
	assert.ok(labels.includes('Reports, 61 of 79 in'));
	assert.ok(labels.includes('Settings'));
	shell.content.querySelector('[data-clm-more-target="settings"]').click();
	await waitFor(() => shell.title() === 'Settings', 'Settings');
});

test('a duty for both meetings that is open at one says which other meeting the choice changes: on the row, in the button\'s name and before it is saved', async (t) => {
	const also = 'Also changes the Thursday meeting';
	const shell = await mountShell(t, {
		answers: {
			'support-roster/candidates': () => json({ candidates: [{ id: 'p-riley', displayName: 'Riley Example' }, { id: 'p-noah', displayName: 'Noah Example' }] }),
		},
	});
	await shell.settled();
	const row = shell.control('part:weekend:support:platform');
	assert.deepEqual([...row.querySelectorAll('span')].map((node) => node.textContent), ['Platform', 'Riley Example can’t do it', also]);
	assert.equal(row.getAttribute('aria-label'), `Platform, Riley Example can’t do it, ${also}, Saturday meeting, see schedule`);
	const replace = shell.control('choose:weekend:support:platform');
	assert.equal(replace.getAttribute('aria-label'), `Replace Riley Example, Platform, Saturday meeting, ${also}`);
	// Open at both meetings it says so already, and a duty of one meeting changes no other.
	assert.equal(shell.content.textContent.split(also).length, 2);
	assert.ok(shell.control('part:midweek:support:hallAttendant') === null || !shell.control('part:midweek:support:hallAttendant').textContent.includes('Also changes'));

	replace.click();
	const chooseNoah = async () => {
		await waitFor(() => shell.document.querySelector('input[name="clm-swap-candidate"][value="p-noah"]') !== null, 'who can do it');
		shell.document.querySelector('input[name="clm-swap-candidate"][value="p-noah"]').click();
	};
	const says = (line) => [...shell.dialog().querySelectorAll('p')].some((node) => node.textContent.split('\n').includes(line));
	await chooseNoah();
	assert.ok(says(also), 'beside who has it now');
	shell.dialogButton('Review change').click();
	await waitFor(() => shell.dialogButton(/^Save /) !== undefined, 'the review step');
	assert.ok(says(`${also}.`));
	shell.document.dispatchEvent(new shell.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
	assert.equal(shell.dialog(), null);

	// One choice for a duty that is open at both meetings fills both.
	assert.ok(shell.control('part:weekend:support:hallAttendant').textContent.includes('Both meetings'));
	shell.control('choose:weekend:support:hallAttendant').click();
	await chooseNoah();
	assert.ok(says('Fills both meetings'));
	shell.dialogButton('Review change').click();
	await waitFor(() => shell.dialogButton(/^Save /) !== undefined, 'the review step');
	assert.ok(says('Fills both meetings.'));
	shell.close();

	// An account that may only look has no button, and so no such words.
	const looking = await mountShell(t, { scopes: ['schedule:read'], wpRole: 'clm_service_overseer', answers: { schedule: () => json(cards.schedules.serviceOverseer) } });
	await looking.settled();
	assert.ok(looking.content.querySelector('.clm-meeting-card'));
	assert.equal(looking.content.textContent.includes('Also changes'), false);
});

test('"Your own week" shows at first what the Android app shows too: the next part and the own rows of this week always', async (t) => {
	t.mock.timers.enable({ apis: ['Date'], now: new Date('2027-01-12T10:00:00Z') });
	const kinds = {
		part: 'part', talk: 'talk', hallDuty: 'hallDuty', fieldServiceMeeting: 'meeting', witnessingShift: 'witnessing', specialEvent: 'event', groupVisit: 'groupVisit', shepherdingVisit: 'visit',
	};
	const mine = comingUp.cases.filter((entry) => entry.page === 'administrator');
	assert.ok(mine.length > 0);
	for (const { name, items, ownGroupId, replace, expected } of mine) {
		const shell = await mountShell(t, {
			answers: {
				assignments: () => json({
					...comingUp.answer,
					...replace,
					overview: { ...comingUp.answer.overview, items: items.map((item) => comingUp.items[item]) },
				}),
				'hall-duties': () => json({ ...comingUp.hallDuties, ownGroupId }),
				schedule: busy,
			},
		});
		await shell.settled();
		const shown = () => [...shell.content.querySelectorAll('[data-clm-overview-control^="own:"]')].map((row) => row.dataset.clmOverviewControl);
		const keys = (rows) => rows.map(({ kind, id }) => `own:${kinds[kind]}:${id}`);
		assert.deepEqual(shown(), keys(expected.rows.filter((row) => row.first)), name);
		const all = shell.control('own-week-all');
		assert.equal(all !== null, expected.seeAll, name);
		if (all) {
			assert.equal(all.textContent, 'See all');
			all.click();
			assert.deepEqual(shown(), keys(expected.rows), name);
			assert.equal(shell.control('own-week-all').textContent, 'Show less');
		}
		for (const { kind, id, title, line } of expected.rows) {
			if (line === undefined) continue;
			const row = shell.control(`own:${kinds[kind]}:${id}`);
			// "{09:30}" is that time as the app writes it.
			const text = line.replace(/\{(\d\d:\d\d)\}/g, (_, time) => siteTimeText(time));
			assert.deepEqual(['.clm-row-title', '.clm-row-line'].map((part) => row.querySelector(part).textContent), [title, text], name);
		}
		shell.close();
	}
});

/* ------------------------------------------------------------------ */
/* What is read, when, and what a late or a failed answer does          */

const territoryServant = fixture('mobile-territory-servant-v1.json');
const selfReports = fixture('mobile-self-reports-v1.json');
const count = (shell, route, method = 'GET') => shell.calls.filter((call) => call.route === route && call.method === method).length;

/** Answers a route with [answer], but not the request [held] is true for before release() is called. */
function heldRoute(answer, held) {
	const gate = deferred();
	let asked = 0;
	const route = async (call) => {
		asked += 1;
		if (held(asked)) await gate.promise;
		return answer(call);
	};
	return { route, release: gate.resolve, asked: () => asked };
}

/** One month of Attendance with one meeting nobody entered yet. */
const attendanceMonth = ({ query }) => {
	const month = String(query.month).padStart(2, '0');
	return json({
		month: Number(query.month),
		year: Number(query.year),
		meetings: [{
			kind: 'midweek', weekStart: `${query.year}-${month}-02`, date: `${query.year}-${month}-05`, attendance: null, skipped: false,
			manualSkip: false, skipReason: null, automaticSkip: false, automaticReason: null, circuitVisit: false,
		}],
	});
};

test('Refresh on the Overview reads the map card requests with the rest, and an answer that comes late leaves the page opened meanwhile alone', async (t) => {
	const servant = heldRoute(() => json(territoryServant.servant), (asked) => asked > 1);
	const shell = await mountShell(t, { answers: { 'territory-servant': servant.route, attendance: attendanceMonth } });
	await shell.settled();
	const from = shell.calls.length;
	shell.refresh();
	await waitFor(() => servant.asked() === 2 && inTurn(shell, from).includes('reports'), 'the card requests and the last of the rest asked for');
	assert.deepEqual(inTurn(shell, from).sort(), ['assignments', 'hall-duties', 'messages', 'overview/admin', 'reports', 'schedule', 'territory-servant'], 'all overview reads once, nothing twice');

	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="ops:attendance"]').click();
	const field = () => shell.content.querySelector('.clm-ops-attendance-record input[type="text"]');
	await waitFor(() => field() !== null, 'the month');
	field().value = '88';
	field().dispatchEvent(new shell.window.Event('input', { bubbles: true }));
	servant.release();
	await shell.settled();
	assert.equal(shell.title(), 'Attendance');
	assert.equal(field()?.value, '88', 'what was typed is still there');
});

test('a Refresh that first asks for the territory servant again does not come back over what was opened meanwhile', async (t) => {
	const servant = heldRoute(busy, (asked) => asked === 2);
	const shell = await mountShell(t, { answers: { 'territory-servant': servant.route } });
	await shell.settled();
	shell.openTab('Schedule');
	await waitFor(() => shell.content.querySelector('.clm-schedule-week-bar') !== null, 'the schedule');
	await shell.settled();
	shell.refresh();
	await waitFor(() => servant.asked() === 2, 'the servant asked for');
	shell.openTab('More');
	servant.release();
	await shell.settled();
	assert.equal(shell.title(), 'More');
	assert.ok(shell.content.querySelector('.clm-more-item'));
});

test('a schedule read that fails after a newer one answered leaves the live schedule, not the saved copy', async (t) => {
	const offline = offlineStore();
	const gate = deferred();
	let asked = 0;
	const shell = await mountShell(t, {
		offline,
		answers: {
			schedule: async () => {
				asked += 1;
				if (asked !== 1) return json(cards.schedules.coordinator);
				await gate.promise;
				throw new TypeError('Failed to fetch');
			},
		},
	});
	await waitFor(() => asked === 1, 'the schedule for the Overview');
	shell.openTab('Schedule');
	await waitFor(() => shell.content.querySelector('.clm-schedule-week-bar') !== null, 'the schedule');
	gate.resolve();
	await shell.settled();
	[...shell.content.querySelectorAll('button')].find((button) => /next week/i.test(button.getAttribute('aria-label') ?? button.textContent)).click();
	assert.equal(shell.content.querySelector('.clm-offline-banner'), null);
	shell.openTab('Overview');
	await shell.settled();
	assert.equal(shell.content.querySelector('.clm-offline-banner'), null);
	assert.ok(shell.content.querySelector('.clm-pill'), 'a part can be chosen for');
});

test('the saved schedule is not taken when WordPress answers while it is being looked up', async (t) => {
	const offline = offlineStore();
	await offline.saveSnapshot('schedule', cards.schedules.coordinator);
	const { loadSnapshot } = offline;
	const lookup = deferred();
	let looked = 0;
	offline.loadSnapshot = async (kind) => {
		if (kind !== 'schedule') return loadSnapshot(kind);
		looked += 1;
		await lookup.promise;
		return loadSnapshot(kind);
	};
	let asked = 0;
	const third = deferred();
	const shell = await mountShell(t, {
		offline,
		answers: {
			schedule: async () => {
				asked += 1;
				if (asked === 1) throw new TypeError('Failed to fetch');
				if (asked === 3) await third.promise;
				return json(cards.schedules.coordinator);
			},
		},
	});
	await waitFor(() => looked === 1, 'the saved copy looked up');
	shell.openTab('Schedule');
	await waitFor(() => shell.content.querySelector('.clm-schedule-week-bar') !== null, 'the schedule');
	lookup.resolve();
	await shell.settled();
	shell.openTab('Overview');
	await waitFor(() => asked === 3, 'the schedule asked for once more');
	await waitFor(() => shell.content.querySelector('.clm-meeting-card') !== null, 'the meetings');
	assert.equal(shell.content.querySelector('.clm-offline-banner'), null, 'drawn from what WordPress answered');
	third.resolve();
	await shell.settled();
});

test('when WordPress answers but not with the person\'s own week, only that is a saved copy and the rest works', async (t) => {
	const offline = offlineStore();
	let fails = false;
	const shell = await mountShell(t, {
		offline,
		answers: { assignments: () => (fails ? json({ code: 'internal_server_error', message: 'Something went wrong.' }, 500) : json(ownAssignments())) },
	});
	await shell.settled();
	const pills = shell.content.querySelectorAll('.clm-pill').length;
	assert.ok(pills > 0);
	fails = true;
	const from = shell.calls.length;
	shell.refresh();
	await shell.settled();
	assert.deepEqual(inTurn(shell, from).sort(), ['assignments', 'hall-duties', 'messages', 'overview/admin', 'reports', 'schedule']);
	assert.equal(shell.content.querySelector('.clm-offline-banner'), null, 'the page is not a saved copy');
	assert.equal(shell.content.querySelectorAll('.clm-pill').length, pills, 'parts can be chosen for');
	assert.equal(shell.hero()[1], '5 things to sort out');
	assert.equal(shell.hero().includes('Some numbers could not be loaded.'), false);
	assert.ok(shell.control('own:part:meeting:w1-prayer-main-prayer'), 'the saved week is there');
	const line = 'Your own week could not be loaded. Showing the saved copy (10:00).';
	assert.ok([...shell.content.querySelectorAll('p')].some((node) => node.textContent === line));
	assert.equal(shell.messages.at(-1), line);
	shell.openTab('More');
	assert.ok('my-report' in shell.more(), 'My report needs only WordPress');
	assert.equal('outlines' in shell.more(), false, 'what a saved copy says may be over');

	fails = false;
	shell.openTab('Overview');
	shell.refresh();
	await shell.settled();
	assert.equal(shell.content.textContent.includes('saved copy'), false);
	shell.openTab('More');
	assert.ok('outlines' in shell.more());
});

test('a talk is in "Your own week" for hospitality still to offer only while that can be offered', async (t) => {
	const offline = offlineStore();
	const net = { offline: false };
	const talk = comingUp.cases.map(({ replace }) => replace?.nextPublicTalk).find((entry) => entry?.isLocal === false);
	let changes = { hospitality: { canOffer: true, arranged: false, mine: false, groups: [] } };
	const shell = await mountShell(t, {
		offline,
		net,
		answers: { assignments: () => json({ ...ownAssignments(), nextPublicTalk: { ...talk, date: '2030-01-12', ...changes } }) },
	});
	await shell.settled();
	const row = () => shell.control(`own:talk:${talk.id}`);
	assert.ok(row());
	net.offline = true;
	shell.refresh();
	await shell.settled();
	assert.ok(shell.control('own:part:meeting:w1-prayer-main-prayer'), 'the saved week is there');
	assert.equal(row(), null);

	// Their own hospitality is theirs in the saved copy too.
	net.offline = false;
	changes = { hospitality: { canOffer: false, arranged: true, mine: true, groups: [] } };
	shell.refresh();
	await shell.settled();
	net.offline = true;
	shell.refresh();
	await shell.settled();
	assert.ok(row());

	// As on Android, a talk that a speaker of our own gives now needs none.
	net.offline = false;
	changes.isLocal = true;
	shell.refresh();
	await shell.settled();
	assert.equal(row(), null);
});

test('a dialog opened from More gives the focus back to its row, though More was drawn again meanwhile', async (t) => {
	const numbersAnswer = heldRoute(() => json(numbers.administrator), () => true);
	const shell = await mountShell(t, { answers: { 'overview/admin': numbersAnswer.route } });
	await waitFor(() => numbersAnswer.asked() === 1, 'the numbers asked for');
	shell.openTab('More');
	const row = () => shell.content.querySelector('[data-clm-more-target="emergency-info"]');
	const before = row();
	before.click();
	await waitFor(() => shell.dialog() !== null, 'the dialog');
	numbersAnswer.release();
	await waitFor(() => shell.more().messages === '1 waiting', 'the numbers on More');
	assert.notEqual(row(), before, 'the row is a new one');
	shell.dialogButton('Close').click();
	assert.equal(shell.document.activeElement, row());
	await shell.settled();
});

test('a date changed in Special events is read again for More, and none is shown until it is', async (t) => {
	const day = (iso) => friendly(iso);
	const schedule = structuredClone(cards.schedules.coordinator);
	const again = heldRoute(() => json(schedule), (asked) => asked > 1);
	const shell = await mountShell(t, {
		me: { canManageSpecialEvents: true },
		answers: { schedule: again.route, 'special-events': () => json({ today: '2030-01-08', events: [] }) },
	});
	await shell.settled();
	shell.openTab('More');
	assert.equal(shell.more()['special-events'], day('2030-01-15'));
	shell.content.querySelector('[data-clm-more-target="special-events"]').click();
	await waitFor(() => count(shell, 'special-events') === 1, 'Special events');
	await shell.settled();
	schedule.specialEvents = [{ id: 'event-9', type: 'assembly', label: 'Circuit assembly', startDate: '2030-01-19', endDate: '2030-01-19' }];
	shell.openTab('More');
	await waitFor(() => again.asked() === 2, 'the schedule read again');
	assert.equal(shell.more()['special-events'], null, 'not the old date');
	assert.equal(shell.more()['ops:talk-details'], null);
	assert.equal(shell.more().requests, '6 waiting', 'nothing else goes');

	// The Overview's cards come from the same answer.
	shell.openTab('Overview');
	await overviewUp(shell);
	await waitFor(() => again.asked() === 3, 'the schedule read for the Overview');
	assert.ok(shell.hero().includes('Checking what needs you…'));
	again.release();
	await shell.settled();
	assert.equal(shell.hero().includes('Checking what needs you…'), false);
	shell.openTab('More');
	await shell.settled();
	assert.equal(shell.more()['special-events'], day('2030-01-19'));
	assert.equal(again.asked(), 3, 'read once for each page that was opened, and not again');
});

test('numbers asked for before a change was saved are asked for again, by the run that is under way', async (t) => {
	let answer = numbers.administrator;
	const schedule = heldRoute(() => json(cards.schedules.coordinator), () => true);
	const plan = heldRoute(() => json(hallPlan()), () => true);
	const shell = await mountShell(t, {
		answers: { schedule: schedule.route, 'overview/admin': () => json(answer), 'hall-duties': plan.route, attendance: attendanceMonth },
	});
	await waitFor(() => schedule.asked() === 1, 'the schedule asked for');
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="ops:attendance"]').click();
	await waitFor(() => shell.content.querySelector('.clm-ops-attendance-record input[type="text"]') !== null, 'the month');
	// The numbers are read while Attendance is open, then a count is saved; the hall plan is still on its way.
	schedule.release();
	await waitFor(() => plan.asked() === 1, 'the hall plan asked for');
	answer = numbers.nothingToDo;
	shell.openTab('More');
	assert.equal(shell.more()['ops:attendance'], 'To enter');
	assert.equal(count(shell, 'overview/admin'), 1);
	plan.release();
	await waitFor(() => shell.more()['ops:attendance'] === null, 'the new numbers');
	await shell.settled();
	assert.equal(count(shell, 'overview/admin'), 2);
	assert.equal(count(shell, 'schedule'), 1);
	assert.ok(shell.mostAtOnce() <= 3);
	// Opened again without anything new: nothing more to read.
	shell.openTab('More');
	await shell.settled();
	assert.equal(count(shell, 'overview/admin'), 2);
});

test('a schedule without the notices is one whose notices could not be read, not nothing waiting', async (t) => {
	const schedule = structuredClone(cards.schedules.coordinator);
	delete schedule.publisherNotices;
	const held = heldRoute(() => json(numbers.administrator), () => true);
	// Only the schedule is this account's work, so no other number is still on its way.
	const scopes = COORDINATOR.filter((scope) => /^(assignments|schedule):/.test(scope));
	const shell = await mountShell(t, { scopes, answers: { schedule: () => json(schedule), 'overview/admin': held.route } });
	await waitFor(() => held.asked() === 1, 'the numbers asked for');
	assert.ok(shell.hero().includes('Checking what needs you…'), 'not known before the numbers are in either');
	held.release();
	await shell.settled();
	assert.ok(shell.hero().includes('Some numbers could not be loaded.'));
	assert.equal(shell.needs().some(([, title]) => title === 'Requests'), false);
	assert.equal(shell.content.querySelectorAll('.clm-meeting-card').length, 2, 'the cards still draw');
	shell.openTab('More');
	await shell.settled();
	assert.equal(shell.more().requests, null);
	shell.close();

	// A plugin from before those numbers never sent the notices to everybody: nothing is missing.
	const older = await mountShell(t, { scopes, answers: { schedule: () => json(schedule), 'overview/admin': noRoute } });
	await older.settled();
	assert.equal(older.hero().includes('Some numbers could not be loaded.'), false);
});

test('Requests keeps the number it has just read when an older schedule answer comes in after it', async (t) => {
	const requests = fixture('mobile-publisher-requests-v1.json').requests;
	const schedule = heldRoute(() => json(cards.schedules.coordinator), () => true);
	const shell = await mountShell(t, { answers: { schedule: schedule.route, 'assignment-notices': () => json(requests) } });
	await waitFor(() => schedule.asked() === 1, 'the schedule asked for');
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="requests"]').click();
	await waitFor(() => shell.content.textContent.includes(`${requests.publisherNotices.length} open requests`), 'Requests');
	schedule.release();
	await shell.settled();
	shell.openTab('More');
	// The three notices Requests lists and the one application, not the five notices from before.
	assert.equal(requests.publisherNotices.length, 3);
	assert.equal(shell.more().requests, '4 waiting');
	await shell.settled();
});

test('More brings back the rows that came with the own week when that failed before, and says so when it could not', async (t) => {
	let fails = true;
	const shell = await mountShell(t, { answers: { assignments: () => (fails ? busy() : json(ownAssignments())) } });
	await shell.settled();
	shell.openTab('More');
	await shell.settled();
	assert.equal('away-dates' in shell.more(), false);
	shell.refresh();
	await waitFor(() => shell.messages.includes('Some of More could not be loaded.'), 'what is missing');
	assert.equal(shell.messages.includes('More updated.'), false);

	fails = false;
	const from = shell.calls.length;
	shell.refresh();
	await waitFor(() => shell.messages.includes('More updated.'), 'More updated');
	assert.deepEqual(inTurn(shell, from).sort(), ['assignments', 'hall-duties', 'overview/admin', 'schedule']);
	assert.ok('away-dates' in shell.more());
	assert.ok('outlines' in shell.more());
	shell.openTab('Overview');
	assert.equal(shell.content.textContent.includes('Your own week could not be loaded.'), false);
	await shell.settled();
});

test('the question about a part names its role in brackets only where that says more', async (t) => {
	for (const [title, line] of [['Closing prayer', 'Closing prayer (Prayer) on'], ['Prayer', 'Prayer on']]) {
		const target = 'meeting:w1-prayer-main-prayer';
		const shell = await mountShell(t, {
			answers: {
				assignments: () => {
					const answer = ownAssignments();
					Object.assign(answer.overview.items[0], { title });
					answer.selfService.noticeTargets = { [target]: { until: '2030-01-09' } };
					return json(answer);
				},
			},
		});
		await shell.settled();
		shell.control(`own:part:${target}`).click();
		shell.dialogButton('Can’t do this part?').click();
		assert.ok(shell.dialog().querySelector('p').textContent.startsWith(line), shell.dialog().querySelector('p').textContent);
		shell.close();
	}
});

test('the question before a notice is taken back names the role in brackets only where that says more, too', async (t) => {
	for (const [title, line] of [['Closing prayer', 'you can do Closing prayer (Prayer) on'], ['Prayer', 'you can do Prayer on']]) {
		const target = 'meeting:w1-prayer-main-prayer';
		const shell = await mountShell(t, {
			answers: {
				assignments: () => {
					const answer = ownAssignments();
					Object.assign(answer.overview.items[0], { title });
					answer.selfService.noticeTargets = { [target]: { until: '2030-01-09' } };
					answer.selfService.notices = [{ id: 'own-notice-1', target, date: '2030-01-10', status: 'sent', sentAt: '2030-01-08T09:00:00Z', withdrawUntil: '2030-01-10' }];
					return json(answer);
				},
			},
		});
		await shell.settled();
		shell.control(`own:part:${target}`).click();
		shell.dialogButton('I can do it after all').click();
		assert.ok(shell.dialog().textContent.includes(line), shell.dialog().textContent);
	}
});

test('a notice about the own part, and taking it back, are counted at once', async (t) => {
	const target = 'meeting:w1-closing-prayer-main-prayer';
	const own = (status) => ({ id: 'own-notice-1', target, date: '2030-01-10', status, sentAt: '2030-01-08T09:00:00Z', withdrawUntil: '2030-01-10' });
	let sent = false;
	const shell = await mountShell(t, {
		answers: {
			assignments: () => {
				const answer = ownAssignments();
				Object.assign(answer.overview.items[0], { id: target, title: 'Closing prayer' });
				answer.selfService.noticeTargets = { [target]: { until: '2030-01-09' } };
				return json(answer);
			},
			'assignment-notices': () => { sent = true; return json({ notices: [own('sent')] }); },
			'assignment-notices/own-notice-1/withdraw': () => { sent = false; return json({ notices: [own('withdrawn')] }); },
			schedule: () => {
				const schedule = structuredClone(cards.schedules.coordinator);
				if (sent) schedule.publisherNotices.push({ ...schedule.publisherNotices[0], id: 'own-notice-1', target, participantId: 'p-avery', participantName: 'Avery Example', part: 'Closing Prayer', role: '' });
				return json(schedule);
			},
		},
	});
	await shell.settled();
	const key = `own:part:${target}`;
	const standing = () => [shell.needs()[0][0], shell.openParts()];
	assert.deepEqual(standing(), ['6', '6 open parts']);
	shell.control(key).click();
	shell.dialogButton('Can’t do this part?').click();
	shell.dialog().querySelector('form').dispatchEvent(new shell.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => shell.messages.includes('Notice sent to the scheduler.'), 'the notice sent');
	const reads = count(shell, 'overview/admin');
	const focused = shell.document.activeElement;
	await waitFor(() => standing()[0] === '7', 'one more request');
	await shell.settled();
	assert.deepEqual(standing(), ['7', '7 open parts']);
	assert.equal(shell.document.activeElement, focused, 'the focus stays');
	assert.equal(count(shell, 'schedule'), 2);
	assert.equal(count(shell, 'overview/admin'), reads, 'only what the notice changes');

	shell.control(key).click();
	shell.dialogButton('I can do it after all').click();
	shell.dialogButton('I can do it after all').click();
	await waitFor(() => shell.messages.includes('Notice withdrawn.'), 'the notice withdrawn');
	await waitFor(() => standing()[0] === '6', 'one request less');
	await shell.settled();
	assert.deepEqual(standing(), ['6', '6 open parts']);
});

test('a report sent from the Overview To do is counted there', async (t) => {
	let answer = numbers.administrator;
	const shell = await mountShell(t, {
		answers: {
			'overview/admin': () => json(answer),
			reports: ({ method }) => {
				if (method === 'PUT') answer = { ...answer, reports: { ...answer.reports, received: answer.reports.received + 1 } };
				return json(selfReports.overview);
			},
		},
	});
	await shell.settled();
	const missing = () => shell.needs().find(([, title]) => title === 'Reports missing')?.[0];
	assert.equal(missing(), '18');
	shell.control('report').click();
	await waitFor(() => shell.dialog()?.querySelector('form') !== null && shell.dialog() !== null, 'the report');
	const from = shell.calls.length;
	shell.dialog().querySelector('form').dispatchEvent(new shell.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => missing() === '17', 'one report less');
	await shell.settled();
	assert.deepEqual(shell.calls.slice(from).map(({ method, route }) => `${method} ${route}`), ['PUT reports', 'GET overview/admin']);
	assert.ok(shell.dialog().contains(shell.document.activeElement) || shell.document.activeElement === shell.document.body, 'the dialog keeps the focus');
});

const MISSING = 'Some numbers could not be loaded.';
const openMore = (shell, target) => {
	shell.openTab('More');
	shell.content.querySelector(`[data-clm-more-target="${target}"]`).click();
};

const noticeBoard = {
	messages: [{
		id: 'n-1', title: 'Accounts', body: 'The accounts were read.', category: 'accounts', isPinned: false, isStanding: false, audienceType: 'all', audienceGroupId: null,
		audienceLabel: 'All publishers', authorName: 'Avery Example', createdAt: '2030-01-08 08:00:00', updatedAt: null, expiresAt: '2030-01-22 08:00:00', mine: true, attachments: [],
	}],
	canSend: true,
	version: 'a'.repeat(64),
	groups: [],
	attachmentsEnabled: false,
};
const saveCount = async (shell) => {
	const field = () => shell.content.querySelector('.clm-ops-attendance-record input[type="text"]');
	await waitFor(() => field() !== null, 'the month');
	field().value = '88';
	field().dispatchEvent(new shell.window.Event('input', { bubbles: true }));
	const button = (text) => [...shell.content.querySelectorAll('button')].find((node) => node.textContent === text);
	button('Save attendance').click();
	button('Confirm save').click();
	await waitFor(() => shell.messages.includes('Attendance saved.'), 'the count saved');
	await shell.settled();
};
const turnOffNotice = async (shell) => {
	openMore(shell, 'messages');
	const button = () => [...shell.content.querySelectorAll('button')].find((node) => node.textContent === 'Turn off');
	await waitFor(() => button() !== undefined, 'the notice board');
	button().click();
	shell.dialogButton('Turn off').click();
};

test('a number that was changed here is not shown as it was while it cannot be read again', async (t) => {
	let fails = false;
	const shell = await mountShell(t, {
		answers: {
			'overview/admin': () => (fails ? busy() : json(nobodyWaits)),
			attendance: (call) => (call.method === 'PUT' ? json({ saved: 1 }) : attendanceMonth(call)),
			messages: () => json(noticeBoard),
			'messages/n-1/turn-off': () => json({ ...noticeBoard, messages: [] }),
		},
	});
	await shell.settled();
	shell.openTab('More');
	const status = (...targets) => targets.map((target) => shell.more()[target]);
	assert.deepEqual(status('ops:attendance', 'ops:field-service', 'messages'), ['To enter', '61 of 79 in', '3 up now']);

	fails = true;
	openMore(shell, 'ops:attendance');
	await saveCount(shell);
	shell.openTab('More');
	assert.equal(shell.more()['ops:attendance'], null, 'not while it is asked for either');
	await shell.settled();
	assert.deepEqual(status('ops:attendance', 'ops:field-service', 'messages'), [null, '61 of 79 in', '3 up now'], 'what was not changed stays');

	await turnOffNotice(shell);
	await waitFor(() => shell.content.querySelector('.clm-empty-state') !== null, 'the notice turned off');
	shell.openTab('More');
	await shell.settled();
	assert.deepEqual(status('ops:attendance', 'ops:field-service', 'messages'), [null, '61 of 79 in', null]);

	shell.openTab('Overview');
	await shell.settled();
	assert.deepEqual(shell.needs().map(([, title]) => title), ['Requests', 'Reports missing']);
	assert.ok(shell.hero().includes(MISSING));

	fails = false;
	shell.openTab('More');
	await shell.settled();
	assert.deepEqual(status('ops:attendance', 'ops:field-service', 'messages'), ['To enter', '61 of 79 in', '3 up now'], 'as WordPress says it now');
	shell.openTab('Overview');
	await shell.settled();
	assert.equal(shell.hero().includes(MISSING), false);
	assert.equal(shell.needs().length, 3);
});

test('what was changed here is not said to be on its way after WordPress refused the schedule', async (t) => {
	let refused = false;
	const shell = await mountShell(t, {
		answers: {
			schedule: () => (refused ? json({ code: 'clm_mobile_scope_forbidden', message: 'This device is not allowed to perform that action.' }, 403) : undefined),
			messages: () => json(noticeBoard),
			attendance: (call) => (call.method === 'PUT' ? json({ saved: 1 }) : attendanceMonth(call)),
		},
	});
	await shell.settled();
	openMore(shell, 'ops:attendance');
	await saveCount(shell);
	refused = true;
	shell.openTab('Overview');
	await shell.settled();
	assert.ok(shell.hero().includes(MISSING));
	assert.equal(shell.hero().includes('Checking what needs you…'), false);
});

test('a report sent from the Overview To do takes its row away until the number is read again', async (t) => {
	const again = heldRoute(busy, () => true);
	let sent = false;
	const shell = await mountShell(t, {
		answers: {
			'overview/admin': (call) => (sent ? again.route(call) : undefined),
			reports: ({ method }) => {
				sent = method === 'PUT';
				return json(selfReports.overview);
			},
		},
	});
	await shell.settled();
	shell.control('report').click();
	await waitFor(() => shell.dialog()?.querySelector('form') !== null && shell.dialog() !== null, 'the report');
	shell.dialog().querySelector('form').dispatchEvent(new shell.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => again.asked() === 1, 'the numbers asked for again');
	const titles = () => shell.needs().map(([, title]) => title);
	assert.deepEqual(titles(), ['Requests', 'Notices to approve', 'Attendance to enter']);
	assert.ok(shell.hero().includes('Checking what needs you…'));
	again.release();
	await shell.settled();
	assert.deepEqual(titles(), ['Requests', 'Notices to approve', 'Attendance to enter'], 'WordPress did not say it');
	assert.ok(shell.hero().includes(MISSING));
});

test('requests are not counted as before when one was sent or answered and the number cannot be read again', async (t) => {
	const target = 'meeting:w1-prayer-main-prayer';
	const applications = fixture('mobile-auxiliary-pioneer-v1.json').applications;
	let fails = false;
	let scheduleFails = true;
	const answers = {
		assignments: () => {
			const answer = ownAssignments();
			answer.selfService.noticeTargets = { [target]: { until: '2030-01-09' } };
			return json(answer);
		},
		'assignment-notices': ({ method }) => {
			if (method === 'GET') return json(fixture('mobile-publisher-requests-v1.json').requests);
			fails = true;
			return json({ notices: [{ id: 'own-notice-1', target, date: '2030-01-10', status: 'sent', sentAt: '2030-01-08T09:00:00Z', withdrawUntil: '2030-01-10' }] });
		},
		schedule: () => (fails && scheduleFails ? busy() : undefined),
		'public-talks/talk-w1/candidates': () => json({ candidates: [{ id: 'p-noah', displayName: 'Noah Example' }] }),
		'public-talks/talk-w1/assignment-slot': () => {
			fails = true;
			return json({ ok: true });
		},
		...Object.fromEntries(cards.schedules.coordinator.publisherNotices.map(({ id }) => [`assignment-notices/${id}/handled`, () => {
			fails = true;
			return json({});
		}])),
		'auxiliary-pioneer/applications': () => (fails ? busy() : json(applications)),
		// Answered by somebody else meanwhile.
		'auxiliary-pioneer/applications/app-sipho-jan/approve': () => {
			fails = true;
			return json({ code: 'clm_auxiliary_pioneer_resolved', message: 'This application was already answered.' }, 409);
		},
	};
	const sent = await mountShell(t, { answers });
	await sent.settled();
	assert.equal(sent.needs()[0][1], 'Requests');
	sent.control(`own:part:${target}`).click();
	sent.dialogButton('Can’t do this part?').click();
	sent.dialog().querySelector('form').dispatchEvent(new sent.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => sent.messages.includes('Notice sent to the scheduler.'), 'the notice sent');
	await waitFor(() => sent.hero().includes(MISSING), 'what could not be loaded');
	await sent.settled();
	assert.equal(sent.needs().some(([, title]) => title === 'Requests'), false);
	assert.ok(sent.hero().includes(MISSING));
	sent.openTab('More');
	assert.equal(sent.more().requests, null);
	await sent.settled();
	sent.close();

	// A part given to somebody else may have been the answer to a notice.
	fails = false;
	const given = await mountShell(t, { answers });
	await given.settled();
	given.control('choose:weekend:talk:talk-w1:watchtower_reader').click();
	await waitFor(() => given.document.querySelector('input[name="clm-swap-candidate"]') !== null, 'who can do it');
	given.document.querySelector('input[name="clm-swap-candidate"]').click();
	given.dialogButton('Review change').click();
	given.dialogButton(/^Save /).click();
	await waitFor(() => fails, 'the change');
	await waitFor(() => given.hero().includes(MISSING), 'what could not be loaded');
	await given.settled();
	assert.equal(given.needs().some(([, title]) => title === 'Requests'), false);
	assert.ok(given.hero().includes(MISSING));
	given.close();

	// Of one marked handled the number is known without it.
	fails = false;
	const handled = await mountShell(t, { answers });
	await handled.settled();
	handled.openTab('Schedule');
	await handled.settled();
	[...handled.content.querySelectorAll('button')].find((node) => node.textContent === 'Mark handled').click();
	handled.dialogButton('Mark handled')?.click();
	await waitFor(() => fails, 'the notice handled');
	await handled.settled();
	handled.openTab('More');
	await handled.settled();
	assert.equal(handled.more().requests, '5 waiting');
	handled.close();

	for (scheduleFails of [true, false]) {
		fails = false;
		const answered = await mountShell(t, { answers });
		await answered.settled();
		openMore(answered, 'requests');
		await waitFor(() => answered.content.querySelector('[data-clm-auxiliary-approve="app-sipho-jan"]') !== null, 'the applications');
		answered.content.querySelector('[data-clm-auxiliary-approve="app-sipho-jan"]').click();
		answered.dialogButton('Approve').click();
		await waitFor(() => fails, 'the answer');
		await answered.settled();
		answered.openTab('More');
		await answered.settled();
		// Without the schedule, which has the number too, only the notices are known.
		assert.equal(answered.more().requests, scheduleFails ? '3 waiting' : '6 waiting');
		answered.openTab('Overview');
		await answered.settled();
		assert.equal(answered.needs()[0][0], scheduleFails ? '3' : '6');
		assert.equal(answered.hero().includes(MISSING), scheduleFails);
		answered.close();
	}
});

test('a talk changed under Talk details may have answered a notice: Requests has no number until the schedule is read again', async (t) => {
	let fails = false;
	const shell = await mountShell(t, {
		answers: {
			schedule: () => (fails ? busy() : undefined),
			'public-talks/talk-w1/details': () => {
				fails = true;
				return json({ ok: true });
			},
		},
	});
	await shell.settled();
	openMore(shell, 'ops:talk-details');
	const edit = () => [...shell.content.querySelectorAll('button')].find((node) => node.textContent === 'Edit talk details');
	await waitFor(() => edit() !== undefined, 'the talks');
	await shell.settled();
	edit().click();
	const button = (text) => [...shell.document.querySelectorAll('.clm-ops-dialog button')].find((node) => node.textContent === text);
	button('Save changes').click();
	button('Confirm').click();
	await waitFor(() => shell.messages.includes('Public talk saved.'), 'the talk saved');
	await shell.settled();
	shell.openTab('More');
	await shell.settled();
	assert.deepEqual([shell.more().requests, shell.more()['ops:talk-details']], [null, null]);
	shell.openTab('Overview');
	await shell.settled();
	assert.equal(shell.needs().some(([, title]) => title === 'Requests'), false);
	assert.ok(shell.hero().includes(MISSING));
	fails = false;
	shell.openTab('More');
	await shell.settled();
	assert.equal(shell.more().requests, '6 waiting');
});

/** How the answer to a change can be missing, and the refusal that says for certain that nothing was changed. */
const LOST = {
	'a timeout at the server': () => json({}, 504),
	'no network after sending': () => { throw new TypeError('Failed to fetch'); },
};
const refusal = () => json({ code: 'clm_invalid_input', message: 'That cannot be done.' }, 400);

test('Mark handled without an answer may have worked: the number goes until the schedule is read again, and a refusal keeps it', async (t) => {
	for (const from of ['schedule', 'requests']) {
		for (const [name, answer] of Object.entries({ ...LOST, refused: refusal })) {
			const kept = name === 'refused';
			const notices = cards.schedules.coordinator.publisherNotices;
			let handled = false;
			const again = heldRoute(() => json({ ...cards.schedules.coordinator, publisherNotices: handled && !kept ? notices.slice(1) : notices }), () => handled);
			const shell = await mountShell(t, {
				answers: {
					schedule: again.route,
					'assignment-notices': () => json({ ...fixture('mobile-publisher-requests-v1.json').requests, publisherNotices: notices }),
					'auxiliary-pioneer/applications': () => json(fixture('mobile-auxiliary-pioneer-v1.json').applications),
					...Object.fromEntries(notices.map(({ id }) => [`assignment-notices/${id}/handled`, () => {
						handled = true;
						return answer();
					}])),
				},
			});
			await shell.settled();
			if (from === 'schedule') shell.openTab('Schedule');
			else openMore(shell, 'requests');
			const button = () => [...shell.content.querySelectorAll('button')].find((node) => node.textContent === 'Mark handled');
			await waitFor(() => button() !== undefined, 'the notices');
			await shell.settled();
			button().click();
			await waitFor(() => handled, 'the notice handled');
			await shell.settled();
			const asked = again.asked();
			shell.openTab('More');
			// Requests lists two applications; the schedule counts one.
			const before = from === 'schedule' ? '6 waiting' : '7 waiting';
			assert.equal(shell.more().requests, kept ? before : null, `${from}, ${name}`);
			if (!kept) await waitFor(() => again.asked() === asked + 1, 'the schedule read again');
			again.release();
			await shell.settled();
			assert.equal(shell.more().requests, kept ? before : '5 waiting', `${from}, ${name}`);
			assert.equal(again.asked(), kept ? asked : asked + 1);
			shell.close();
		}
	}
});

test('an application answered without an answer from WordPress is not counted as before, and a refusal keeps the number', async (t) => {
	for (const [route, button] of [['approve', 'Approve'], ['decline', 'Not approved']]) {
		for (const [name, answer] of Object.entries({ ...LOST, refused: refusal })) {
			const kept = name === 'refused';
			let answered = false;
			const again = heldRoute(() => json({ ...cards.schedules.coordinator, auxiliaryPioneerOpenCount: 0 }), () => answered);
			const shell = await mountShell(t, {
				answers: {
					schedule: (call) => (answered ? again.route(call) : undefined),
					'assignment-notices': () => json(fixture('mobile-publisher-requests-v1.json').requests),
					'auxiliary-pioneer/applications': () => json(fixture('mobile-auxiliary-pioneer-v1.json').applications),
					[`auxiliary-pioneer/applications/app-sipho-jan/${route}`]: () => {
						answered = true;
						return answer();
					},
				},
			});
			await shell.settled();
			openMore(shell, 'requests');
			const choice = () => shell.content.querySelector(`[data-clm-auxiliary-${route}="app-sipho-jan"]`);
			await waitFor(() => choice() !== null, 'the applications');
			await shell.settled();
			choice().click();
			shell.dialogButton(button).click();
			await waitFor(() => answered, 'the answer');
			await shell.settled();
			shell.openTab('More');
			// Of what Requests has just listed, the three notices stay in the number and the two applications go.
			assert.equal(shell.more().requests, kept ? '5 waiting' : '3 waiting', `${button}, ${name}`);
			if (!kept) await waitFor(() => again.asked() === 1, 'the schedule read again');
			again.release();
			await shell.settled();
			assert.equal(shell.more().requests, '5 waiting', `${button}, ${name}`);
			assert.equal(again.asked(), kept ? 0 : 1);
			shell.close();
		}
	}
});

test('a notice of the own, or a change of the schedule, without an answer may have worked: the number goes until the schedule is read again, and a refusal keeps it', async (t) => {
	const target = 'meeting:w1-prayer-main-prayer';
	const receipt = { weekId: 'w1', revisionId: 'rev-1', stateToken: 'b'.repeat(64) };
	const notices = cards.schedules.coordinator.publisherNotices;
	const button = (shell, text) => [...shell.content.querySelectorAll('button')].find((node) => node.textContent === text);
	const giveReading = async (shell) => {
		shell.control('choose:midweek:part:w1-reading:main:student').click();
		await waitFor(() => shell.document.querySelector('input[name="clm-swap-candidate"][value="p-noah"]') !== null, 'who can do it');
		shell.document.querySelector('input[name="clm-swap-candidate"][value="p-noah"]').click();
		shell.dialogButton('Review change').click();
		await waitFor(() => shell.dialogButton(/^Save /) !== undefined, 'the review step');
		shell.dialogButton(/^Save /).click();
	};
	const editMode = (shell) => shell.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	const openSchedule = async (shell) => {
		shell.openTab('Schedule');
		await waitFor(() => editMode(shell) !== null, 'the Schedule');
		await shell.settled();
	};
	// The route that does not answer, what the person's notices are before it, and the way to it.
	const changes = {
		'the notice': ['assignment-notices', [], async (shell) => {
			shell.control(`own:part:${target}`).click();
			shell.dialogButton('Can’t do this part?').click();
			shell.dialog().querySelector('form').dispatchEvent(new shell.window.Event('submit', { bubbles: true, cancelable: true }));
		}],
		'the notice taken back': [
			'assignment-notices/own-notice-1/withdraw',
			[{ id: 'own-notice-1', target, date: '2030-01-10', status: 'sent', sentAt: '2030-01-08T09:00:00Z', withdrawUntil: '2030-01-10' }],
			async (shell) => {
				shell.control(`own:part:${target}`).click();
				shell.dialogButton('I can do it after all').click();
				shell.dialogButton('I can do it after all').click();
			},
		],
		'a part given to somebody else': ['assignment-slots', [], giveReading],
		Undo: ['weeks/w1/revisions/rev-1/restore', [], async (shell) => {
			await giveReading(shell);
			await waitFor(() => shell.messages.includes('Change saved. Undo is on the Schedule.'), 'the saved change');
			await shell.settled();
			await openSchedule(shell);
			button(shell, 'Undo').click();
		}],
		'an earlier version': ['weeks/w1/revisions/rev-0/restore', [], async (shell) => {
			await openSchedule(shell);
			editMode(shell).checked = true;
			editMode(shell).dispatchEvent(new shell.window.Event('change', { bubbles: true }));
			button(shell, 'Change history').click();
			// The week's is the first of them.
			shell.dialog().querySelector('.clm-dialog-stack button')?.click();
			await waitFor(() => shell.dialogButton('Restore this version') !== undefined, 'the versions');
			shell.dialogButton('Restore this version').click();
			shell.dialogButton('Restore version').click();
		}],
	};
	for (const [what, [path, own, change]] of Object.entries(changes)) {
		for (const [name, answer] of Object.entries({ ...LOST, refused: refusal })) {
			const kept = name === 'refused';
			let changed = false;
			const again = heldRoute(() => json({ ...cards.schedules.coordinator, publisherNotices: kept ? notices : notices.slice(1) }), () => changed);
			const shell = await mountShell(t, {
				answers: {
					assignments: () => {
						const week = ownAssignments();
						week.selfService.noticeTargets = { [target]: { until: '2030-01-09' } };
						week.selfService.notices = own;
						return json(week);
					},
					schedule: (call) => (changed ? again.route(call) : undefined),
					'parts/w1-reading/candidates': () => json({ candidates: [{ id: 'p-leo', displayName: 'Leo Fischer' }, { id: 'p-noah', displayName: 'Noah Example' }] }),
					'assignment-slots': () => json({ success: true, undo: receipt }),
					'weeks/w1/revisions': () => json({
						stateToken: 'a'.repeat(64),
						readOnly: false,
						revisions: [{ id: 'rev-0', action: 'swap', actorName: 'Avery Example', createdAt: '2030-01-07 08:00:00', assignmentCount: 18, restorable: true }],
					}),
					[path]: () => {
						changed = true;
						return answer();
					},
				},
			});
			await shell.settled();
			await change(shell);
			await waitFor(() => changed, `${what}, ${name}`);
			await waitFor(() => !shell.document.querySelector('#clm-admin-nav button').disabled, 'the answer');
			shell.dialogButton('Close')?.click();
			shell.openTab('More');
			assert.equal(shell.more().requests, kept ? '6 waiting' : null, `${what}, ${name}`);
			if (!kept) await waitFor(() => again.asked() === 1, 'the schedule read again');
			again.release();
			await shell.settled();
			assert.equal(shell.more().requests, kept ? '6 waiting' : '5 waiting', `${what}, ${name}`);
			assert.equal(again.asked(), kept ? 0 : 1, `${what}, ${name}`);
			shell.close();
		}
	}
});

test('a card request without an answer from WordPress leaves the number of Requests alone', async (t) => {
	const shell = await mountShell(t, {
		answers: {
			'territory-servant': () => json(territoryServant.servant),
			'territory-servant/requests/req-1/decline': () => json({}, 504),
		},
	});
	await shell.settled();
	shell.openTab('Maps');
	await declineRequest(shell);
	await shell.settled();
	shell.dialogButton('Close').click();
	const schedules = count(shell, 'schedule');
	shell.openTab('More');
	assert.equal(shell.more().requests, '6 waiting');
	await shell.settled();
	assert.equal(count(shell, 'schedule'), schedules);
});

test('an own application sent or taken back is counted at once by who answers applications, and a refusal keeps the number', async (t) => {
	const auxiliary = fixture('mobile-auxiliary-pioneer-v1.json');
	const [own] = auxiliary.formWaiting.applications;
	const change = {
		sent: ['auxiliary-pioneer', auxiliary.form, auxiliary.applyResponse, 2, (shell) => {
			shell.content.querySelector('[data-clm-auxiliary-form] input[required]').checked = true;
			shell.content.querySelector('[data-clm-auxiliary-send]').click();
		}],
		'taken back': [`auxiliary-pioneer/${own.id}/withdraw`, auxiliary.formWaiting, auxiliary.withdrawResponse, 0, (shell) => {
			const withdraw = shell.content.querySelector(`[data-clm-auxiliary-application="${own.id}"] button`);
			withdraw.click();
			withdraw.click();
		}],
	};
	for (const [what, [path, form, response, waiting, send]] of Object.entries(change)) {
		for (const [name, answer] of Object.entries({ answered: () => json(response), ...LOST, refused: refusal })) {
			const kept = name === 'refused';
			let changed = false;
			const again = heldRoute(() => json({ ...cards.schedules.coordinator, auxiliaryPioneerOpenCount: waiting }), () => changed);
			const shell = await mountShell(t, {
				answers: {
					schedule: (call) => (changed ? again.route(call) : undefined),
					'auxiliary-pioneer': ({ method }) => {
						if (method === 'GET') return json(form);
						changed = true;
						return answer();
					},
					...(path === 'auxiliary-pioneer' ? {} : { [path]: () => {
						changed = true;
						return answer();
					} }),
				},
			});
			await shell.settled();
			openMore(shell, 'auxiliary-pioneer');
			await waitFor(() => shell.content.querySelector('[data-clm-auxiliary-form], [data-clm-auxiliary-application] button') !== null, 'the form');
			await shell.settled();
			send(shell);
			await waitFor(() => changed, 'the answer');
			shell.openTab('More');
			await waitFor(() => shell.more().requests === (kept ? '6 waiting' : '5 waiting'), `${what}, ${name}`);
			if (!kept) await waitFor(() => again.asked() > 0, 'the schedule read again');
			again.release();
			await shell.settled();
			assert.equal(shell.more().requests, kept ? '6 waiting' : `${5 + waiting} waiting`, `${what}, ${name}`);
			if (kept) assert.equal(again.asked(), 0);
			shell.close();
		}
	}
});

test('More does not say the group from before a change of the hall plan, and reads the plan when it opens', async (t) => {
	let fails = false;
	let plan = hallPlan();
	const shell = await mountShell(t, {
		answers: {
			'hall-duties': ({ method }) => {
				if (method === 'GET') return fails ? busy() : json(plan);
				fails = true;
				plan = { ...plan, weeks: [{ ...plan.weeks[0], cleaning: { groupId: 2, shared: false, label: 'Group 2', congregationId: null } }] };
				return json(plan);
			},
		},
	});
	await shell.settled();
	shell.openTab('More');
	assert.equal(shell.more().hall, 'Group 1');
	openMore(shell, 'hall');
	const change = () => [...shell.content.querySelectorAll('button')].find((node) => node.textContent === 'Change this week');
	await waitFor(() => change() !== undefined, 'the plan');
	change().click();
	shell.dialog().querySelector('select').value = '2';
	shell.dialogButton('Save this week').click();
	await waitFor(() => fails, 'the change');
	await shell.settled();
	shell.openTab('More');
	await shell.settled();
	assert.equal(shell.more().hall, null);
	fails = false;
	shell.openTab('More');
	await shell.settled();
	assert.equal(shell.more().hall, 'Group 2');
});

test('map card requests are not counted as before when one was answered and they cannot be read again', async (t) => {
	let fails = false;
	const shell = await mountShell(t, {
		answers: {
			'territory-servant': () => (fails ? busy() : json(territoryServant.servant)),
			'territory-servant/requests/req-1/decline': () => {
				fails = true;
				return json(territoryServant.declineResponse);
			},
		},
	});
	await shell.settled();
	const row = () => shell.needs().find(([, title]) => title === 'Map card requests')?.[0] ?? null;
	assert.equal(row(), '2');
	shell.control('need:cardRequests').click();
	const decline = () => [...shell.content.querySelectorAll('button')].find((node) => node.textContent === 'Decline');
	await waitFor(() => decline() !== undefined, 'the requests');
	decline().click();
	shell.dialogButton('Decline request').click();
	await waitFor(() => fails, 'the answer');
	await shell.settled();
	shell.openTab('Overview');
	await shell.settled();
	assert.equal(row(), null);
	assert.ok(shell.hero().includes(MISSING));
	fails = false;
	shell.openTab('Schedule');
	await shell.settled();
	shell.openTab('Overview');
	await shell.settled();
	assert.equal(row(), '2', 'as WordPress says it now');
	assert.equal(shell.hero().includes(MISSING), false);
});

/** What GET territory-servant answers while [open] of its requests still wait. */
const servantWith = (...open) => ({
	...territoryServant.servant,
	requests: territoryServant.servant.requests.map((request) => (request.status !== 'open' || open.includes(request.id)
		? request
		: { ...territoryServant.declineResponse.request, id: request.id })),
});
const cardRequests = (shell) => shell.needs().find(([, title]) => title === 'Map card requests')?.[0] ?? null;
/** The bar waits for what a section loads or saves. */
const barOn = (shell) => waitFor(() => !shell.document.querySelector('#clm-admin-nav button').disabled, 'the bar');
const overviewAgain = async (shell) => {
	shell.openTab('More');
	await shell.settled();
	shell.openTab('Overview');
	await shell.settled();
};
const declineRequest = async (shell) => {
	const decline = () => [...shell.content.querySelectorAll('button')].find((node) => node.textContent === 'Decline');
	await waitFor(() => decline() !== undefined, 'the requests');
	await barOn(shell);
	decline().click();
	shell.dialogButton('Decline request').click();
	await waitFor(() => count(shell, 'territory-servant/requests/req-1/decline', 'POST') === 1, 'the answer');
};

test('an older answer about the map card requests does not bring an answered one back into the count', async (t) => {
	for (const late of [() => json(territoryServant.servant), busy, () => json({}, 404)]) {
		let declined = false;
		const gate = deferred();
		let asked = 0;
		const shell = await mountShell(t, {
			answers: {
				'territory-servant': async () => {
					asked += 1;
					// The one the Refresh on the Overview sent, before the request was answered.
					if (asked === 2) return gate.promise.then(late);
					return json(declined ? servantWith('req-2') : territoryServant.servant);
				},
				'territory-servant/requests/req-1/decline': () => {
					declined = true;
					return json(territoryServant.declineResponse);
				},
			},
		});
		await shell.settled();
		assert.equal(cardRequests(shell), '2');
		shell.refresh();
		await waitFor(() => asked === 2, 'the card requests asked for');
		shell.openTab('Maps');
		await declineRequest(shell);
		await waitFor(() => asked === 4 && shell.messages.includes('Request declined.'), 'the cards read again');
		await barOn(shell);
		const updated = () => shell.messages.filter((text) => text.startsWith('Overview updated.')).length;
		const before = updated();
		shell.openTab('Overview');
		await waitFor(() => updated() > before, 'the Overview read');
		assert.equal(cardRequests(shell), '1');
		// Everything sent later has answered by now.
		gate.resolve();
		await shell.settled();
		await overviewAgain(shell);
		assert.equal(cardRequests(shell), '1');
		assert.equal(shell.hero().includes(MISSING), false);
		assert.ok(shell.tabs().includes('Maps'));
		shell.close();
	}
});

test('an answer about the map card requests from before one was answered says nothing, also when no later one came', async (t) => {
	const gate = deferred();
	let asked = 0;
	let declined = false;
	const shell = await mountShell(t, {
		answers: {
			'territory-servant': async () => {
				asked += 1;
				if (asked === 3) return gate.promise.then(() => json(territoryServant.servant));
				// Maps opened again without a network keeps the cards it had.
				if (asked === 4) throw new TypeError('Failed to fetch');
				return declined ? busy() : json(territoryServant.servant);
			},
			'territory-servant/requests/req-1/decline': () => {
				declined = true;
				return json(territoryServant.declineResponse);
			},
		},
	});
	await shell.settled();
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('Card requests'), 'the cards');
	await shell.settled();
	shell.openTab('Overview');
	await shell.settled();
	shell.refresh();
	await waitFor(() => asked === 3, 'the card requests asked for');
	shell.openTab('Maps');
	await waitFor(() => asked === 4, 'the cards asked for');
	await declineRequest(shell);
	await waitFor(() => asked === 5, 'the cards asked for again');
	await barOn(shell);
	shell.openTab('Overview');
	await waitFor(() => asked === 6 && shell.content.querySelector('.clm-hero') !== null && shell.hero().includes(MISSING), 'what could not be loaded');
	assert.equal(cardRequests(shell), null);
	gate.resolve();
	await shell.settled();
	await overviewAgain(shell);
	assert.equal(cardRequests(shell), null);
	assert.ok(shell.hero().includes(MISSING));
});

/**
 * GET territory-servant while another servant answers one of the two requests, just after this shell
 * sent its second read: the answer to that read still has both, and waits for release().
 */
function secondReadLate() {
	const gate = deferred();
	let asked = 0;
	const route = async () => {
		asked += 1;
		if (asked > 2) return json(servantWith('req-2'));
		if (asked === 2) await gate.promise;
		return json(territoryServant.servant);
	};
	return { route, release: gate.resolve, asked: () => asked };
}

const NO_LONGER_SERVANT = 'This device can no longer manage territories.';

test('an older answer does not bring the territory tools back once Maps was told that the person is no servant now', async (t) => {
	for (const told of [
		() => json(territoryServant.notServant),
		() => json({ code: 'clm_territory_servant_required', message: 'Only a territory servant can do that.' }, 403),
	]) {
		for (const late of [() => json(territoryServant.servant), busy, () => json(territoryServant.notServant)]) {
			const gate = deferred();
			let asked = 0;
			const answers = {
				'territory-servant': async () => {
					asked += 1;
					// The one the Refresh on the Overview sent, before Maps asked.
					if (asked === 2) return gate.promise.then(late);
					return asked === 1 ? json(territoryServant.servant) : told();
				},
			};
			// An account without the scope for territory cards: Maps is there only for a servant.
			const shell = await mountShell(t, { scopes: GROUP_OVERSEER, wpRole: 'clm_group_overseer', answers });
			await shell.settled();
			assert.equal(cardRequests(shell), '2');
			shell.refresh();
			await waitFor(() => asked === 2, 'the card requests asked for');
			shell.openTab('Maps');
			await waitFor(() => !shell.tabs().includes('Maps') && shell.title() === 'Overview', 'Maps to go');
			await waitFor(() => count(shell, 'hall-duties') === 3, 'the Overview read again');
			await barOn(shell);
			gate.resolve();
			await shell.settled();
			await overviewAgain(shell);
			assert.equal(shell.tabs().includes('Maps'), false);
			assert.equal(cardRequests(shell), null);
			assert.equal(shell.hero().includes(MISSING), false);
			assert.equal(asked, 3);
			assert.equal(shell.messages.filter((text) => text === NO_LONGER_SERVANT).length, 1);
			shell.close();
		}
	}
});

test('an answer from before a card was given out or returned does not take the territory tools away', async (t) => {
	for (const [territoryId, open, send, route, answer] of [
		['terr-3', 'Give out', 'Give out', 'issue', territoryServant.issueResponse],
		['terr-1', 'Mark returned', 'Mark returned', 'return', territoryServant.returnResponse],
	]) {
		const gate = deferred();
		let asked = 0;
		const saved = [];
		const card = territoryServant.servant.portfolio.cards.find((entry) => entry.territoryId === territoryId);
		const shell = await mountShell(t, {
			answers: {
				'territory-servant': async () => {
					asked += 1;
					if (asked === 3) return gate.promise.then(() => json(territoryServant.notServant));
					// Maps opened again without a network, and read again after the change, keeps the cards it had.
					if (asked > 3) throw new TypeError('Failed to fetch');
					return json(territoryServant.servant);
				},
				[`territory-servant/cards/${territoryId}`]: () => json({ ...territoryServant.card, ...card, highlightedRoads: [] }),
				[`territory-servant/cards/${territoryId}/${route}`]: () => {
					saved.push(route);
					return json(answer);
				},
			},
		});
		const button = (name) => [...shell.content.querySelectorAll('button')].find((node) => node.textContent === name);
		await shell.settled();
		shell.openTab('Maps');
		await waitFor(() => shell.content.textContent.includes('Card requests'), 'the cards');
		await shell.settled();
		shell.openTab('Overview');
		await shell.settled();
		shell.refresh();
		await waitFor(() => asked === 3, 'the card requests asked for');
		shell.openTab('Maps');
		await waitFor(() => asked === 4, 'the cards asked for');
		await barOn(shell);
		[...shell.content.querySelectorAll('.clm-app-card')].find((node) => node.textContent.includes(`#${card.number} `)).querySelector('button').click();
		await waitFor(() => button(open) !== undefined, 'the card');
		await barOn(shell);
		button(open).click();
		shell.dialogButton(send).click();
		await waitFor(() => saved.length === 1 && asked === 5, 'the change, and the cards asked for again');
		await barOn(shell);
		gate.resolve();
		await shell.settled();
		assert.ok(!shell.messages.includes(NO_LONGER_SERVANT));
		await overviewAgain(shell);
		assert.ok(shell.tabs().includes('Maps'));
		assert.equal(cardRequests(shell), '2');
		shell.close();
	}
});

test('an older answer for the Overview does not take the place of what Maps has read since', async (t) => {
	const servant = secondReadLate();
	const shell = await mountShell(t, { answers: { 'territory-servant': servant.route } });
	await shell.settled();
	shell.refresh();
	await waitFor(() => servant.asked() === 2, 'the card requests asked for');
	shell.openTab('Maps');
	await waitFor(() => servant.asked() === 3 && shell.content.textContent.includes('Card requests'), 'the cards');
	await barOn(shell);
	servant.release();
	await shell.settled();
	await overviewAgain(shell);
	assert.equal(cardRequests(shell), '1');
	assert.equal(servant.asked(), 3);
});

test('an older answer for Maps does not take the place of what the Overview has read since', async (t) => {
	const servant = secondReadLate();
	const shell = await mountShell(t, { answers: { 'territory-servant': servant.route } });
	await shell.settled();
	shell.openTab('Maps');
	await waitFor(() => servant.asked() === 2, 'the cards asked for');
	// The bar waits for the cards; an alert does not.
	shell.window.location.hash = '#assignments';
	shell.window.dispatchEvent(new shell.window.Event('hashchange'));
	await waitFor(() => shell.title() === 'Overview' && shell.content.querySelector('.clm-hero') !== null, 'the Overview');
	await waitFor(() => !shell.document.querySelector('#clm-admin-refresh').disabled, 'the Overview read');
	shell.refresh();
	await waitFor(() => cardRequests(shell) === '1', 'the newer count');
	servant.release();
	await shell.settled();
	await overviewAgain(shell);
	assert.equal(cardRequests(shell), '1');
});

/** The Notice board of who approves, with [waiting] on its list; an answer takes one off it. lose(): the next answer is saved and never arrives. */
function approvalAnswers(waiting) {
	const { approver } = fixture('mobile-notice-proposals-v1.json');
	let list = { ...approver, waiting };
	let lost = false;
	const answer = () => {
		list = { ...list, waiting: list.waiting.slice(1) };
		if (!lost) return json(list);
		lost = false;
		throw new TypeError('Failed to fetch');
	};
	return {
		lose: () => { lost = true; },
		answers: {
			messages: () => json({ ...noticeBoard, canApprove: true }),
			'messages/proposals': () => json(list),
			...Object.fromEntries(waiting.flatMap(({ id }) => ['approve', 'decline'].map((action) => [`messages/proposals/${id}/${action}`, answer]))),
		},
	};
}
const answerFirst = async (shell, label) => {
	const button = () => [...shell.content.querySelectorAll('.clm-notice-proposals button')].find((node) => node.textContent === label);
	await waitFor(() => button() !== undefined, 'what waits');
	button().click();
	shell.dialogButton(label).click();
};

test('notices to approve open the Notice board, and an answer given there is counted at once on the Overview and on More', async (t) => {
	const { waiting } = fixture('mobile-notice-proposals-v1.json').approver;
	const board = approvalAnswers(waiting);
	let counted = { showing: 3, waiting: 2 };
	const again = heldRoute(() => json({ ...numbers.administrator, notices: counted }), (asked) => asked > 1);
	const shell = await mountShell(t, { answers: { ...board.answers, 'overview/admin': again.route } });
	await shell.settled();
	const row = () => shell.needs().find(([, title]) => title === 'Notices to approve') ?? null;
	assert.deepEqual(row(), ['2', 'Notices to approve', '2 waiting']);
	assert.equal(shell.hero()[1], '5 things to sort out');
	shell.control('need:notices').click();
	assert.equal(shell.title(), 'Notice board');

	await answerFirst(shell, 'Approve');
	await waitFor(() => shell.messages.includes('Approved: Hall cleaning.'), 'the first answer');
	await shell.settled();
	shell.openTab('Overview');
	await overviewUp(shell);
	await waitFor(() => again.asked() === 2, 'the numbers asked for again');
	assert.deepEqual(row(), ['1', 'Notices to approve', '1 waiting'], 'before WordPress has counted again');
	assert.equal(shell.hero()[1], '5 things to sort out');
	assert.equal(shell.hero().includes('Checking what needs you…'), false, 'every number is known');
	shell.openTab('More');
	assert.equal(shell.more().messages, '1 waiting');
	assert.ok(shell.content.querySelector('[data-clm-more-target="messages"] .clm-more-status--amber'), 'as urgent as Requests');

	openMore(shell, 'messages');
	await answerFirst(shell, 'Not approved');
	await waitFor(() => shell.messages.includes('Not approved: Letter from the branch.'), 'the second answer');
	shell.openTab('Overview');
	await overviewUp(shell);
	assert.equal(row(), null);
	assert.equal(shell.hero()[1], '4 things to sort out');
	shell.openTab('More');
	assert.equal(shell.more().messages, null, 'how many show now is not known yet');
	// Somebody sent more meanwhile: WordPress has the last word.
	counted = { showing: 4, waiting: 5 };
	again.release();
	await shell.settled();
	assert.equal(shell.more().messages, '5 waiting');
	shell.openTab('Overview');
	await shell.settled();
	assert.deepEqual(row(), ['5', 'Notices to approve', '5 waiting']);
});

test('after Approve without an answer how many wait is not known until it is read again', async (t) => {
	const board = approvalAnswers(fixture('mobile-notice-proposals-v1.json').approver.waiting);
	const again = heldRoute(() => json({ ...numbers.administrator, notices: { showing: 4, waiting: 1 } }), () => true);
	let sent = false;
	const shell = await mountShell(t, { answers: { ...board.answers, 'overview/admin': (call) => (sent ? again.route(call) : undefined) } });
	await shell.settled();
	openMore(shell, 'messages');
	board.lose();
	sent = true;
	await answerFirst(shell, 'Approve');
	await shell.settled();
	assert.equal(shell.messages.some((text) => text.startsWith('Approved')), false);
	const titles = () => shell.needs().map(([, title]) => title);
	shell.openTab('Overview');
	await overviewUp(shell);
	await waitFor(() => again.asked() === 1, 'the numbers asked for again');
	assert.equal(titles().includes('Notices to approve'), false);
	assert.ok(shell.hero().includes('Checking what needs you…'));
	shell.openTab('More');
	assert.equal(shell.more().messages, null);
	again.release();
	await shell.settled();
	assert.equal(shell.more().messages, '1 waiting');
	shell.openTab('Overview');
	await shell.settled();
	assert.ok(titles().includes('Notices to approve'));
});

test('waiting notices are nothing for who does not approve them, and missing only where WordPress could not count them', async (t) => {
	const quiet = { ...cards.schedules.coordinator, publisherNotices: [], auxiliaryPioneerOpenCount: 0 };
	const { notices, ...unreadable } = numbers.administrator;
	for (const [name, answer, setting, missing] of [
		['a group overseer', numbers.groupOverseer, { wpRole: 'clm_group_overseer' }, false],
		['a plugin before 0.1.322', { ...numbers.administrator, notices: { showing: notices.showing } }, {}, false],
		['a count that failed', unreadable, {}, true],
	]) {
		const shell = await mountShell(t, { ...setting, scopes: COORDINATOR.filter((scope) => !scope.startsWith('attendance:')), answers: { schedule: () => json(quiet), 'overview/admin': () => json(answer) } });
		await shell.settled();
		assert.equal(shell.needs().some(([, title]) => title === 'Notices to approve'), false, name);
		assert.equal(shell.hero().includes(MISSING), missing, name);
		shell.openTab('More');
		await shell.settled();
		assert.equal(shell.more().messages, missing ? null : `${answer.notices.showing} up now`, name);
		shell.close();
	}
	// A page opened before the update could not show them: it says nothing about them either.
	const older = await mountShell(t, { olderCore: true });
	await older.settled();
	assert.ok(older.content.querySelector('.clm-glance-card').textContent.includes('4 things to sort out'));
	older.openTab('More');
	assert.ok([...older.content.querySelectorAll('.clm-more-item-label')].some((node) => node.textContent === 'Notice board, 3 up now'));
});

test('how the Overview stands is said once everything is in, for an account with and without a week of its own', async (t) => {
	for (const scopes of [COORDINATOR, unlinked(COORDINATOR)]) {
		const schedule = heldRoute(() => json(cards.schedules.coordinator), () => true);
		const shell = await mountShell(t, { scopes, answers: { schedule: schedule.route } });
		await waitFor(() => schedule.asked() === 1, 'the schedule asked for');
		await new Promise((resolve) => setTimeout(resolve, 20));
		const said = () => shell.messages.filter((text) => /overview updated|numbers could not/i.test(text));
		assert.deepEqual(said(), [], 'not while it is still checking');
		schedule.release();
		await shell.settled();
		assert.deepEqual(said(), ['Overview updated. 5 things to sort out.']);
		shell.close();

		const some = await mountShell(t, { scopes, answers: { 'overview/admin': busy } });
		await some.settled();
		assert.equal(some.messages.at(-1), 'Overview updated. 2 things to sort out. Some numbers could not be loaded.');
		some.close();
	}
});

test('back on the administrator\'s Overview after half an hour or more, the pinned notice stands open again', async (t) => {
	const shell = await mountShell(t, { overviewMarks: marksStore(), answers: { messages: noticesAnswer({ id: 'n-pin', title: 'Convention badges', isPinned: true }) } });
	await shell.settled();
	const doc = shell.document;
	const now = Date.now;
	t.after(() => { Date.now = now; });
	const turns = (visibility) => {
		Object.defineProperty(doc, 'visibilityState', { configurable: true, get: () => visibility });
		doc.dispatchEvent(new doc.defaultView.Event('visibilitychange'));
	};
	const awayFor = (minutes) => {
		turns('hidden');
		Date.now = () => now() + minutes * 60_000;
		turns('visible');
		Date.now = now;
	};
	const open = () => shell.control('notice-n-pin').getAttribute('aria-expanded');
	shell.control('notice-n-pin').click();
	awayFor(29);
	assert.equal(open(), 'false');
	awayFor(30);
	assert.equal(open(), 'true');
	assert.deepEqual(shell.top(), [['Pinned notice', 'Convention badges']]);
	assert.equal(doc.activeElement, shell.control('notice-n-pin'), 'and the focus stays on it');
});

test('a notice that is only a document says so on the Overview, and opens without a text', async (t) => {
	const { message } = fixture('mobile-notice-board-v1.json').documentOnly;
	const messages = noticesAnswer({ ...message, id: 'n-doc', mine: false });
	const shell = await mountShell(t, { overviewMarks: marksStore(), answers: { messages } });
	await shell.settled();
	const button = () => shell.control('notice-n-doc');
	assert.equal(button().getAttribute('aria-label'), 'New notice, Announcements for January, PDF document');
	button().click();
	const card = button().closest('.clm-top-notice');
	assert.ok(card.querySelector('button[aria-label="Open PDF document"]'));
	assert.equal(card.querySelector('.clm-notice-detail-body'), null);
	assert.ok(!card.textContent.includes(message.body), 'nobody wrote that');
});

test('new and pinned notices stand under the header of the administrator\'s Overview too, and open there', async (t) => {
	const marks = marksStore();
	const messages = noticesAnswer(
		{ id: 'n-pin', title: 'Convention badges', isPinned: true },
		{ id: 'n-new', title: 'Memorial cleaning', body: 'Meet at the Kingdom Hall at 08:30.', attachments: [{ id: 'f-1', fileName: 'Plan.pdf', mimeType: 'application/pdf', byteSize: 2048 }] },
		{ id: 'n-own', title: 'My own words', mine: true }
	);
	const shell = await mountShell(t, { overviewMarks: marks, answers: { messages } });
	await shell.settled();
	assert.deepEqual(shell.calls.filter(({ route }) => route === 'messages').map(({ query }) => query), [{ board: '1' }]);
	assert.deepEqual([...shell.content.children].slice(0, 3).map((node) => node.dataset.clmOverviewPart), ['header', 'notices', 'needs']);
	assert.deepEqual(shell.top(), [['New notice \u00B7 Pinned', 'Convention badges'], ['New notice', 'Memorial cleaning']], 'and never the person\'s own');
	const button = () => shell.control('notice-n-new');
	assert.equal(button().getAttribute('aria-label'), 'New notice, Memorial cleaning, Meet at the Kingdom Hall at 08:30.');
	button().click();
	const card = () => button().closest('.clm-top-notice');
	assert.equal(shell.dialog(), null);
	assert.match(card().textContent, /From Sam Secretary \u00B7 .*PDF document \(2 KB\).*Meet at the Kingdom Hall at 08:30\.$/, 'the file is above the text');
	assert.ok(card().querySelector('button[aria-label="Open PDF document"]'));
	assert.equal(shell.document.activeElement, button());
	shell.refresh();
	await shell.settled();
	assert.equal(button().getAttribute('aria-expanded'), 'true', 'a Refresh does not close it');
	assert.equal(shell.document.activeElement, button());

	assert.equal(shell.control('notice-n-pin').getAttribute('aria-expanded'), 'true', 'the pinned one stood open already');
	shell.openTab('More');
	shell.openTab('Overview');
	await shell.settled();
	assert.deepEqual(shell.top(), [['Pinned notice', 'Convention badges']], 'read, so only the pinned one stays');
	assert.equal(shell.control('notice-n-pin').getAttribute('aria-expanded'), 'true', 'and open again');
	shell.control('notices-all').click();
	await shell.settled();
	assert.equal(shell.title(), 'Notice board');
	const back = shell.document.querySelector('#clm-admin-back');
	assert.equal(back.hidden, false);
	back.click();
	await waitFor(() => shell.top().length > 0, 'the Overview');
	await shell.settled();
	shell.close();

	const nextStart = await mountShell(t, { overviewMarks: marks, answers: { messages } });
	await nextStart.settled();
	assert.deepEqual(nextStart.top(), [['Pinned notice', 'Convention badges']], 'and at the next start');
	nextStart.close();

	// A ./core from before the update does not draw them, so it asks for none.
	const older = await mountShell(t, { olderCore: true, answers: { messages } });
	await older.settled();
	assert.deepEqual(older.top(), []);
	assert.equal(older.routes().includes('messages'), false);
});

test('the notices can still be opened once the connection is back', async (t) => {
	const net = { offline: false };
	const shell = await mountShell(t, { overviewMarks: marksStore(), offline: offlineStore(), net, answers: { messages: noticesAnswer({ id: 'n-1', title: 'Memorial cleaning' }) } });
	await shell.settled();
	for (const offline of [true, false]) {
		net.offline = offline;
		shell.refresh();
		await waitFor(() => (shell.content.querySelector('.clm-offline-banner') !== null) === offline, offline ? 'the saved copy' : 'the live Overview');
		await shell.settled();
		assert.equal(shell.control('notice-n-1').disabled, false, offline ? 'offline' : 'online again');
	}
	shell.control('notice-n-1').click();
	assert.equal(shell.control('notice-n-1').getAttribute('aria-expanded'), 'true');
});

test('over the saved copy the pinned notice still opens the files that are saved here, and says which are not', async (t) => {
	const net = { offline: false };
	const saved = new Set(['messages/n-1/attachments/f-1']);
	const asked = [];
	const offline = {
		...offlineStore(),
		readAndSavePinnedFiles: async (notices, read) => {
			for (const file of notices[0].attachments) await read(`messages/n-1/attachments/${file.id}`, file).catch(() => null);
			return saved;
		},
		readWithPinnedFiles: async (route) => {
			asked.push(route);
			return new Uint8Array(4);
		},
	};
	const attachments = ['f-1', 'f-2'].map((id) => ({ id, fileName: `${id}.jpg`, mimeType: 'image/jpeg', byteSize: 4 }));
	const shell = await mountShell(t, { overviewMarks: marksStore(), offline, net, answers: { messages: noticesAnswer({ id: 'n-1', title: 'Hall cleaning', isPinned: true, attachments }) } });
	await shell.settled();
	assert.deepEqual(asked, attachments.map(({ id }) => `messages/n-1/attachments/${id}`), 'read as soon as the notice is known');
	const opens = () => [...shell.content.querySelectorAll('[data-clm-notice-control$=":open"]')].map((button) => button.dataset.clmNoticeControl);
	assert.deepEqual(opens(), ['notice:n-1:file:f-1:open', 'notice:n-1:file:f-2:open']);
	net.offline = true;
	shell.refresh();
	await waitFor(() => shell.content.querySelector('.clm-offline-banner') !== null, 'the saved copy');
	await shell.settled();
	assert.deepEqual(opens(), ['notice:n-1:file:f-1:open']);
	assert.match(shell.content.textContent, /Some files are not saved on this device/);
});

test('what was changed on the Notice board shows on the Overview at once, also when it cannot be read again', async (t) => {
	const pinned = { id: 'n-1', title: 'Convention badges', isPinned: true };
	let messages = noticesAnswer(pinned);
	const shell = await mountShell(t, {
		overviewMarks: marksStore(),
		answers: { messages: () => messages(), 'messages/n-1/pin': () => noticesAnswer({ ...pinned, isPinned: false, title: 'Badges' })() },
	});
	await shell.settled();
	shell.control('notice-n-1').click();
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="messages"]').click();
	await shell.settled();
	[...shell.content.querySelectorAll('button')].find((button) => button.textContent === 'Unpin').click();
	await shell.settled();
	messages = busy;
	shell.openTab('Overview');
	await shell.settled();
	assert.deepEqual(shell.top(), [['New notice', 'Badges']]);
});

test('notices that do not come leave the ones that were there, and an account that may not read them has none', async (t) => {
	let messages = noticesAnswer({ id: 'n-1', title: 'Memorial cleaning' });
	const shell = await mountShell(t, { overviewMarks: marksStore(), answers: { messages: () => messages() } });
	await shell.settled();
	assert.deepEqual(shell.top(), [['New notice', 'Memorial cleaning']]);
	messages = busy;
	shell.refresh();
	await shell.settled();
	assert.deepEqual(shell.top(), [['New notice', 'Memorial cleaning']]);
	assert.equal(shell.messages.includes('WordPress is busy.'), false, 'nothing is said about it');
	shell.control('notice-n-1').click();
	messages = () => json({ code: 'insufficient_scope', message: 'Not allowed.' }, 403);
	shell.refresh();
	await shell.settled();
	assert.deepEqual(shell.top(), []);

	// It was a passing refusal: what was opened on this device is still known.
	messages = noticesAnswer({ id: 'n-1', title: 'Memorial cleaning' }, { id: 'n-2', title: 'Accounts' });
	shell.openTab('More');
	shell.openTab('Overview');
	shell.refresh();
	await shell.settled();
	assert.deepEqual(shell.top(), [['New notice', 'Accounts']]);
});

test('a notice that goes while it has the focus hands it to the next one, not to To do at the end of the page', async (t) => {
	const three = [1, 2, 3].map((number) => ({ id: `n-${number}`, title: `Notice ${number}` }));
	let showing = three;
	const shell = await mountShell(t, { overviewMarks: marksStore(), answers: { messages: () => noticesAnswer(...showing)() } });
	await shell.settled();
	shell.control('notice-n-1').click();
	assert.equal(shell.document.activeElement, shell.control('notice-n-1'));
	showing = three.slice(1);
	shell.refresh();
	await shell.settled();
	assert.equal(shell.document.activeElement, shell.control('notice-n-2'));
	showing = [];
	shell.refresh();
	await shell.settled();
	assert.equal(shell.document.activeElement.id, 'clm-admin-title');
});

test('a file opened on the Overview belongs to its open notice: another one leaves it alone, and closing it ends it', async (t) => {
	const pdf = '%PDF-1.4 plan';
	let arrive = null;
	let asked = 0;
	let refuses = true;
	const shared = [];
	const shell = await mountShell(t, {
		overviewMarks: marksStore(),
		answers: {
			messages: noticesAnswer(
				{ id: 'n-1', title: 'Accounts', attachments: [{ id: 'f-1', fileName: 'Letter.pdf', mimeType: 'application/pdf', byteSize: pdf.length }] },
				{ id: 'n-2', title: 'A letter' }
			),
			'messages/n-1/attachments/f-1': () => {
				asked += 1;
				return new Promise((resolve) => { arrive = () => resolve(new Response(pdf, { headers: { 'Content-Type': 'application/pdf' } })); });
			},
		},
	});
	await shell.settled();
	navigator.canShare = () => true;
	navigator.share = async ({ files }) => {
		if (refuses) throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
		shared.push(await files[0].text());
	};
	const file = () => shell.control('notice-n-1').closest('.clm-top-notice').querySelector('.clm-notice-attachment-row button');
	const ready = () => shell.messages.filter((text) => text === 'The file is ready. Tap to open.').length;
	shell.control('notice-n-1').click();
	const open = file();
	open.click();
	await waitFor(() => arrive !== null, 'the file to be asked for');
	shell.control('notice-n-2').click();
	assert.equal(file(), open, 'another notice opened meanwhile leaves the button where it is');
	arrive();
	await waitFor(() => open.textContent === 'Tap to open', 'the file');
	assert.equal(ready(), 1);
	refuses = false;
	open.click();
	await waitFor(() => shared.length === 1, 'the share sheet');
	assert.deepEqual([shared, asked], [[pdf], 1], 'and it is not downloaded again');

	// Closed while its file loads: nothing opens, and nothing says "Tap to open" without a button.
	arrive = null;
	file().click();
	await waitFor(() => arrive !== null, 'the file to be asked for again');
	shell.control('notice-n-1').click();
	arrive();
	await waitFor(() => open.textContent === 'Open', 'the end of the download');
	assert.deepEqual([shared.length, asked, ready(), file()], [1, 2, 1, null]);
});

/** The Overview with the notice n-1 open and a file under it, which the phone's share sheet takes. */
async function mountOpenNoticeWithFile(t, { over = () => ({}), answers = {}, me = {}, file = async () => {} } = {}) {
	const pdf = '%PDF-1.4 plan';
	const attachments = [{ id: 'f-1', fileName: 'Letter.pdf', mimeType: 'application/pdf', byteSize: pdf.length }];
	const shared = [];
	const shell = await mountShell(t, {
		overviewMarks: marksStore(),
		me,
		answers: {
			messages: () => noticesAnswer({ id: 'n-1', title: 'Accounts', attachments, ...over() })(),
			'messages/n-1/attachments/f-1': async () => {
				await file();
				return new Response(pdf, { headers: { 'Content-Type': 'application/pdf' } });
			},
			...answers,
		},
	});
	await shell.settled();
	navigator.canShare = () => true;
	navigator.share = async () => { shared.push(shell.title()); };
	shell.control('notice-n-1').click();
	return { shell, shared, open: () => shell.control('notice-n-1').closest('.clm-top-notice').querySelector('.clm-notice-attachment-row button') };
}

test('a file still opens after a change to its notice that nobody can see on the Overview', async (t) => {
	let over = {};
	const { shell, shared, open } = await mountOpenNoticeWithFile(t, { over: () => over });
	// Another category, and then pinned and unpinned again: the card has the same words.
	for (const change of [{ category: 'letters' }, { category: 'letters', updatedAt: '2030-01-08 07:00:00' }]) {
		over = change;
		shell.refresh();
		await shell.settled();
		const before = shared.length;
		open().click();
		await waitFor(() => shared.length === before + 1, 'the share sheet');
	}
});

test('a file that a notice still loads does not open over Pioneer hours, and the notice is closed on the way back', async (t) => {
	let arrive = null;
	const { shell, shared, open } = await mountOpenNoticeWithFile(t, {
		me: { pioneerHours: true },
		answers: { 'pioneer-hours': () => json(pioneerHours.overview) },
		file: () => new Promise((resolve) => { arrive = resolve; }),
	});
	const button = open();
	button.click();
	await waitFor(() => arrive !== null, 'the file to be asked for');
	shell.openTab('More');
	await waitFor(() => shell.content.querySelector('[data-clm-more-target="pioneer-hours"]') !== null, 'the row');
	shell.content.querySelector('[data-clm-more-target="pioneer-hours"]').click();
	await waitFor(() => shell.content.querySelector('[data-clm-own-section-open]') !== null, 'Pioneer hours');
	arrive();
	await waitFor(() => button.textContent === 'Open', 'the end of the download');
	assert.deepEqual(shared, []);
	shell.openTab('Overview');
	await shell.settled();
	assert.deepEqual(shell.top(), []);
});

test('the Coordinator can hide "Reports missing" until next month; the Secretary, whose work it is, cannot', async (t) => {
	const marks = marksStore();
	const titles = (shell) => shell.needs().map(([, title]) => title);
	const shell = await mountShell(t, { overviewMarks: marks });
	await shell.settled();
	assert.equal(shell.hero()[1], '5 things to sort out');
	const hide = shell.control('hide:reports');
	assert.equal(hide.textContent, 'Hide until next month');
	assert.equal(hide.getAttribute('aria-label'), 'Hide until next month, Reports missing');
	assert.equal(hide.previousElementSibling, shell.control('need:reports'));
	hide.focus();
	hide.click();
	assert.deepEqual(titles(shell), ['Requests', 'Notices to approve', 'Attendance to enter']);
	assert.equal(shell.hero()[1], '4 things to sort out', 'nor is it counted');
	assert.equal(marks.current().missingReportsHiddenFor, '2030-01');
	assert.equal(marks.current().reportHiddenFor, '', 'the person\'s own report is another row');
	assert.equal(shell.messages.at(-1), 'Hidden until next month. You can still see them in More, under Reports.');
	assert.notEqual(shell.document.activeElement, shell.document.body, 'the focus is not lost with the button');
	shell.refresh();
	await shell.settled();
	assert.deepEqual(titles(shell), ['Requests', 'Notices to approve', 'Attendance to enter']);
	shell.openTab('More');
	assert.equal(shell.more()['ops:field-service'], '61 of 79 in');
	shell.close();

	// The month it was hidden for has ended.
	await marks.save({ ...marks.current(), missingReportsHiddenFor: '2029-12' });
	const nextMonth = await mountShell(t, { overviewMarks: marks });
	await nextMonth.settled();
	assert.ok(titles(nextMonth).includes('Reports missing'));
	nextMonth.close();

	await marks.save({ ...marks.current(), missingReportsHiddenFor: '2030-01' });
	const secretary = await mountShell(t, { overviewMarks: marks, wpRole: 'clm_secretary' });
	await secretary.settled();
	assert.ok(titles(secretary).includes('Reports missing'), 'also on a device where another account hid it');
	assert.equal(secretary.control('hide:reports'), null);
	secretary.close();

	// A page opened before an update has no store to hand over: the browser keeps it.
	const older = await mountShell(t);
	await older.settled();
	older.control('hide:reports').click();
	assert.equal(titles(older).includes('Reports missing'), false);
	assert.equal(JSON.parse(older.window.localStorage.getItem('clm-app-overview-marks')).missingReportsHiddenFor, '2030-01');
});

test('where the hidden reports are is said on the screen, not to a screen reader alone', async (t) => {
	const toasts = [];
	const shell = await mountShell(t, { overviewMarks: marksStore(), helpers: { showToast: (text, kind) => toasts.push([text, kind]), announce: () => {} } });
	await shell.settled();
	shell.control('hide:reports').click();
	assert.deepEqual(toasts.at(-1), ['Hidden until next month. You can still see them in More, under Reports.', 'success']);
});

test('an answer that says nothing new leaves the Overview as it is, and what changed is all that is replaced', async (t) => {
	let schedule = structuredClone(cards.schedules.coordinator);
	let answer = numbers.administrator;
	const shell = await mountShell(t, {
		answers: {
			schedule: () => json(schedule),
			'overview/admin': () => json(answer),
			'public-talks/talk-w1/candidates': () => json({ candidates: [{ id: 'p-noah', displayName: 'Noah Example' }] }),
		},
	});
	await shell.settled();
	const parts = () => Object.fromEntries([...shell.content.children].map((node) => [node.dataset.clmOverviewPart, node]));
	const before = parts();
	assert.deepEqual(Object.keys(before), ['header', 'needs', 'meetings', 'own-week']);
	shell.refresh();
	await shell.settled();
	assert.deepEqual(Object.entries(parts()).filter(([name, node]) => node !== before[name]).map(([name]) => name), []);
	assert.equal([...shell.content.querySelectorAll('button')].some((button) => button.disabled), false);

	answer = { ...answer, reports: { ...answer.reports, received: 70 } };
	shell.control('need:reports').focus();
	shell.refresh();
	await shell.settled();
	assert.deepEqual(Object.entries(parts()).filter(([name, node]) => node !== before[name]).map(([name]) => name), ['needs']);
	assert.equal(shell.document.activeElement, shell.control('need:reports'), 'the row keeps the focus');

	// A part that stayed opens what is there now: the talk was changed elsewhere, and the card reads the same.
	schedule = structuredClone(schedule);
	schedule.publicTalks.find((talk) => talk.id === 'talk-w1').rowVersion = 7;
	shell.refresh();
	await shell.settled();
	assert.equal(parts().meetings, before.meetings);
	shell.control('choose:weekend:talk:talk-w1:watchtower_reader').click();
	await waitFor(() => shell.document.querySelector('input[name="clm-swap-candidate"]') !== null, 'who can do it');
	shell.document.querySelector('input[name="clm-swap-candidate"]').click();
	shell.dialogButton('Review change').click();
	shell.dialogButton(/^Save /).click();
	await waitFor(() => shell.calls.some(({ method }) => method === 'PUT'), 'the change sent');
	assert.equal(shell.calls.find(({ method }) => method === 'PUT').body.expectedVersion, 7);
	await shell.settled();
});

test('a schedule WordPress refuses is not kept, and the sections are brought up to date once', async (t) => {
	for (const scopes of [COORDINATOR, unlinked(COORDINATOR)]) {
		let refused = false;
		const shell = await mountShell(t, {
			scopes,
			answers: {
				schedule: () => (refused ? json({ code: 'clm_mobile_scope_forbidden', message: 'This device is not allowed to perform that action.' }, 403) : undefined),
				// Later than the refusal, or the next read would rightly have started before it.
				'overview/admin': () => (refused ? new Promise((resolve) => setTimeout(() => resolve(json(numbers.administrator)), 60)) : undefined),
			},
		});
		await shell.settled();
		refused = true;
		const from = shell.calls.length;
		shell.refresh();
		await shell.settled();
		const words = 'Your responsibilities changed in WordPress. The available sections were updated.';
		assert.equal(shell.messages.filter((text) => text === words).length, 1);
		assert.equal(shell.messages.at(-1), words, 'nothing is said over it');
		assert.equal(shell.content.querySelector('.clm-meeting-card'), null);
		assert.ok(shell.hero().includes('Some numbers could not be loaded.'));
		if (scopes.includes('assignments:self')) {
			assert.equal(shell.routes().slice(from).filter((route) => route === 'hall-duties').length, 0, 'queued reads do not start with the old rights');
		}
		shell.close();
	}
});

/** Sample Notice Board messages with a pinned notice and 4 unread items. */
function sampleBoardMessages() {
	return {
		canSend: true,
		messages: [
			{ id: 'msg-1', title: 'Cleaning roster', body: 'Group 1 cleans Saturday.', category: 'congregation', isPinned: false, authorName: 'Avery Example', createdAt: '2030-01-08 09:00:00', attachments: [] },
			{ id: 'msg-2', title: 'Circuit assembly reminder', body: 'Doors open at 08:30.', category: 'events', isPinned: true, authorName: 'Jordan Overseer', createdAt: '2030-01-09 10:00:00', attachments: [] },
			{ id: 'msg-3', title: 'Field service meeting', body: 'Meet at Kingdom Hall.', category: 'field_service', isPinned: false, authorName: 'Avery Example', createdAt: '2030-01-07 08:00:00', attachments: [] },
			{ id: 'msg-4', title: 'Hall maintenance', body: 'Bring gloves on Sunday.', category: 'congregation', isPinned: false, authorName: 'Sam Helper', createdAt: '2030-01-06 07:00:00', attachments: [] },
		],
	};
}

test('Overview To do renders directly below Your own week with the amber due report, the notices stand under the header, and there are zero static utility buttons', async (t) => {
	const marks = marksStore();
	const shell = await mountShell(t, {
		overviewMarks: marks,
		answers: {
			reports: () => json(selfReports.overview),
			messages: () => json(sampleBoardMessages()),
		},
	});
	await shell.settled();

	// Part order: header, notices, needs, meetings, own-week, to-do — no static actions strip.
	const partNames = [...shell.content.children].map((node) => node.dataset.clmOverviewPart);
	assert.deepEqual(partNames, ['header', 'notices', 'needs', 'meetings', 'own-week', 'to-do']);
	assert.equal(shell.content.querySelector('.clm-overview-actions'), null, 'no static utility strip on Overview');

	const todo = shell.content.querySelector('[data-clm-overview-part="to-do"]');
	assert.equal(todo.querySelector('#clm-to-do-title')?.textContent, 'To do');

	// Due report row is in amber tone with Hide until next month aside button.
	const reportRow = shell.control('report');
	assert.ok(reportRow, 'due report row is rendered');
	assert.ok(reportRow.querySelector('.clm-row-tile--amber'), 'report row uses amber tone');
	const hideBtn = shell.control('report-hide');
	assert.ok(hideBtn, 'Hide until next month button is rendered');
	assert.equal(hideBtn.textContent, 'Hide until next month');

	assert.equal(todo.querySelectorAll('.clm-row').length, 1, 'no notice stands twice on the page');

	// Up to 3 new notices, pinned first, plus See all notices link for the 4th.
	assert.deepEqual(shell.top(), [
		['New notice \u00B7 Pinned', 'Circuit assembly reminder'],
		['New notice', 'Cleaning roster'],
		['New notice', 'Field service meeting'],
	]);
	const seeAll = shell.control('notices-all');
	assert.ok(seeAll, 'See all notices link appears when more than 3 notices exist');
	assert.equal(seeAll.textContent, 'See all notices');

	// Clicking See all notices opens the Notice board tab.
	seeAll.click();
	await waitFor(() => shell.title() === 'Notice board', 'Notice board opened');
});

test('Hide until next month hides the due report across reloads, restores focus, and omits To do when empty or offline', async (t) => {
	const marks = marksStore();
	const offline = offlineStore();
	const net = { offline: false };
	const shell = await mountShell(t, {
		overviewMarks: marks,
		offline,
		net,
		answers: {
			reports: () => json(selfReports.overview),
			messages: () => json({ canSend: true, messages: [] }),
		},
	});
	await shell.settled();
	assert.ok(shell.control('report'), 'due report shown');

	// Clicking Hide until next month removes To do completely and moves focus to title.
	shell.control('report-hide').focus();
	shell.control('report-hide').click();
	assert.equal(shell.content.querySelector('[data-clm-overview-part="to-do"]'), null, 'To do omitted when nothing left');
	assert.equal(shell.document.activeElement.id, 'clm-admin-title', 'focus falls back to Overview title when To do disappears');
	assert.equal(marks.current()?.reportHiddenFor, '2030-01', 'hidden month persisted');
	shell.close();

	// Remounting with the same marks still omits To do.
	const hiddenShell = await mountShell(t, {
		overviewMarks: marks,
		answers: {
			reports: () => json(selfReports.overview),
			messages: () => json({ canSend: true, messages: [] }),
		},
	});
	await hiddenShell.settled();
	assert.equal(hiddenShell.content.querySelector('[data-clm-overview-part="to-do"]'), null, 'report stays hidden across reload');
	hiddenShell.close();

	// When offline / viewing a saved snapshot, To do is omitted even if a report was cached.
	const freshMarks = marksStore();
	const onlineShell = await mountShell(t, {
		overviewMarks: freshMarks,
		offline,
		net,
		answers: {
			reports: () => json(selfReports.overview),
			messages: () => json(sampleBoardMessages()),
		},
	});
	await onlineShell.settled();
	assert.ok(onlineShell.content.querySelector('[data-clm-overview-part="to-do"]'), 'To do shown while online');
	net.offline = true;
	onlineShell.refresh();
	await onlineShell.settled();
	assert.equal(onlineShell.content.querySelector('[data-clm-overview-part="to-do"]'), null, 'To do omitted when viewing saved snapshot offline');
});

test('More -> For you lists all 7 eligible personal utilities in order with zero duplicates and restores focus on dialog close', async (t) => {
	const shell = await mountShell(t, {
		me: { pioneerHoursAuxiliary: true, personalTerritories: true, maintenance: true },
		answers: {
			reports: () => json(selfReports.overview),
			'my-territories': () => json({ contractVersion: 1, today: '2030-01-10', groupId: 1, cards: [], requests: [] }),
		},
	});
	await shell.settled();
	shell.openTab('More');
	await shell.settled();

	const forYouGroup = [...shell.content.querySelectorAll('.clm-more-group')].find((g) => g.querySelector('h2')?.textContent === 'For you');
	assert.ok(forYouGroup, 'For you group exists');
	const items = [...forYouGroup.querySelectorAll('.clm-more-item')].map((row) => [
		row.dataset.clmMoreTarget,
		row.querySelector('.clm-more-item-label')?.textContent,
	]);
	assert.deepEqual(items, [
		['my-report', 'My report'],
		['away-dates', 'Away dates'],
		['outlines', 'Talk outlines'],
		['pioneer-hours', 'Pioneer hours'],
		['auxiliary-pioneer', 'Auxiliary pioneer'],
		['my-territories', 'My territory cards'],
		['emergency-info', 'Emergency info'],
	]);

	// Every row is under its heading of the shared order, in that order.
	const shown = [...shell.content.querySelectorAll('.clm-more-group')].map((group) => ({
		title: group.querySelector('h2').textContent,
		rows: [...group.querySelectorAll('.clm-more-item-label')].map((label) => label.textContent),
	}));
	assert.deepEqual(shown, moreOrder.groups
		.map(({ title, rows }) => ({ title, rows: rows.filter((row) => shown.some((group) => group.rows.includes(row))) }))
		.filter(({ rows }) => rows.length > 0));

	// Zero duplicate targets across the entire More page.
	const allTargets = [...shell.content.querySelectorAll('.clm-more-item')].map((row) => row.dataset.clmMoreTarget);
	assert.equal(new Set(allTargets).size, allTargets.length, 'no duplicate More rows');

	// Opening My report from More -> For you and closing restores focus to the My report row.
	const reportRow = shell.content.querySelector('[data-clm-more-target="my-report"]');
	reportRow.focus();
	reportRow.click();
	await waitFor(() => shell.dialog() !== null, 'My report dialog opened from More');
	shell.dialogButton('Close').click();
	await waitFor(() => shell.dialog() === null, 'My report dialog closed');
	assert.equal(shell.document.activeElement, shell.content.querySelector('[data-clm-more-target="my-report"]'), 'focus restored to More row');
});

test('Overview inline retry cards reload only the failed feed and keep healthy sections intact', async (t) => {
	// 1. Schedule fails while overview/admin and own week load: schedule error card reloads only schedule.
	let scheduleFails = true;
	const pendingSchedule = deferred();
	let holdSchedule = false;
	const shell = await mountShell(t, {
		answers: {
			schedule: () => {
				if (scheduleFails) return busy();
				if (holdSchedule) return pendingSchedule.promise.then(() => json(cards.schedules.coordinator));
				return json(cards.schedules.coordinator);
			},
		},
	});
	await shell.settled();
	assert.ok(shell.content.textContent.includes('This week’s meetings could not be loaded. Check your connection and try again.'));
	assert.equal(shell.content.textContent.includes('The schedule isn’t available yet.'), false);
	assert.ok(shell.control('own:part:meeting:w1-prayer-main-prayer'), 'healthy own-week section stays visible');
	const scheduleRetry = shell.control('retry:schedule');
	assert.ok(scheduleRetry, 'schedule error card has Try again button');
	assert.equal(scheduleRetry.textContent, 'Try again');
	assert.ok(shell.control('retry:hero'), 'hero shows Try again when some numbers could not be loaded');

	scheduleFails = false;
	holdSchedule = true;
	const beforeRetry = shell.calls.length;
	scheduleRetry.focus();
	scheduleRetry.click();
	assert.equal(scheduleRetry.getAttribute('aria-disabled'), 'true', 'button disables while retrying');
	assert.equal(scheduleRetry.getAttribute('aria-busy'), 'true');
	assert.equal(scheduleRetry.textContent, 'Trying again…');
	pendingSchedule.resolve();
	await shell.settled();
	assert.deepEqual(shell.routes().slice(beforeRetry), ['schedule'], 'schedule retry reloads only schedule');
	assert.ok(shell.content.querySelector('.clm-meeting-card'), 'meeting cards replace the error card');
	assert.equal(shell.control('retry:schedule'), null);
	assert.equal(shell.control('retry:hero'), null, 'hero retry disappears once all numbers are known');
	shell.close();

	// 2. Hero Try again reloads failed overview/admin numbers without clearing healthy sections.
	let numbersFail = true;
	const heroShell = await mountShell(t, {
		answers: {
			'overview/admin': () => (numbersFail ? busy() : json(numbers.administrator)),
		},
	});
	await heroShell.settled();
	assert.ok(heroShell.hero().includes('Some numbers could not be loaded.'));
	assert.ok(heroShell.content.querySelector('.clm-meeting-card'), 'healthy meetings stay visible');
	const heroRetry = heroShell.control('retry:hero');
	assert.ok(heroRetry, 'hero shows Try again button');
	numbersFail = false;
	const beforeHeroRetry = heroShell.calls.length;
	heroRetry.click();
	await heroShell.settled();
	assert.deepEqual(heroShell.routes().slice(beforeHeroRetry), ['overview/admin'], 'hero retry reloads only failed numbers feed');
	assert.equal(heroShell.hero().includes('Some numbers could not be loaded.'), false);
	assert.equal(heroShell.control('retry:hero'), null);
	heroShell.close();

	// 3. Own week failure renders embedded retry card and retries only GET /assignments.
	let ownWeekFails = true;
	const ownShell = await mountShell(t, {
		answers: {
			assignments: () => (ownWeekFails ? busy() : json(ownAssignments())),
		},
	});
	await ownShell.settled();
	assert.ok(ownShell.content.querySelector('.clm-meeting-card'), 'healthy meetings stay visible when own week fails');
	assert.ok(ownShell.content.textContent.includes('Your own week could not be loaded. Check your connection and try again.'));
	const ownRetry = ownShell.control('retry:own-week');
	assert.ok(ownRetry, 'own week section renders Try again button');
	ownWeekFails = false;
	const beforeOwnRetry = ownShell.calls.length;
	ownRetry.click();
	await ownShell.settled();
	assert.deepEqual(ownShell.routes().slice(beforeOwnRetry), ['assignments'], 'own week retry reloads only assignments');
	assert.ok(ownShell.control('own:part:meeting:w1-prayer-main-prayer'), 'own week content renders after retry');
	assert.equal(ownShell.control('retry:own-week'), null);
	ownShell.close();

	// 4. Genuinely empty schedule (outside current week) still shows empty-state copy without a load-error card.
	const emptySchedule = structuredClone(cards.schedules.coordinator);
	emptySchedule.from = '2029-12-01';
	emptySchedule.to = '2029-12-31';
	emptySchedule.weeks = [];
	emptySchedule.publicTalks = [];
	const emptyShell = await mountShell(t, {
		answers: { schedule: () => json(emptySchedule) },
	});
	await emptyShell.settled();
	assert.ok(emptyShell.content.textContent.includes('The schedule isn’t available yet.'));
	assert.equal(emptyShell.control('retry:schedule'), null);
	emptyShell.close();
});

test('the shell never has more than four requests in progress, and each is signed when it goes out', async (t) => {
	const slow = (answer) => () => new Promise((resolve) => setTimeout(() => resolve(answer()), 25));
	const shell = await mountShell(t, {
		answers: {
			schedule: slow(() => json(cards.schedules.coordinator)),
			'overview/admin': slow(() => json(numbers.administrator)),
			messages: slow(() => json(sampleBoardMessages())),
			reports: slow(() => json(selfReports.overview)),
		},
	});
	await shell.settled();
	for (let time = 0; time < 3; time += 1) {
		shell.refresh();
		shell.bell.click();
		shell.openTab('Overview');
	}
	await shell.settled();
	assert.ok(shell.mostAtOnce() <= 4, `${shell.mostAtOnce()} at once`);
	assert.ok(shell.control('need:reports'), 'and all of them were answered');
});

test('Back from "See schedule" returns to the row of "Your own week" it was opened from', async (t) => {
	const shell = await mountShell(t);
	await shell.settled();
	const key = shell.content.querySelector('[data-clm-overview-control^="own:part:"]').dataset.clmOverviewControl;
	shell.control(key).click();
	shell.dialogButton('See schedule').click();
	await waitFor(() => shell.title() === 'Schedule', 'the schedule');
	await shell.settled();
	const back = shell.document.querySelector('#clm-admin-back');
	assert.equal(back.hidden, false);
	back.click();
	await waitFor(() => shell.control(key) !== null, 'the Overview');
	await shell.settled();
	assert.equal(shell.document.activeElement, shell.control(key));
});

test('Try again in the header says that it is trying until the answers are in, also once drawn again', async (t) => {
	let down = true;
	let answerNumbers = null;
	const shell = await mountShell(t, {
		answers: {
			'overview/admin': () => (down ? json({ code: 'x', message: 'No.' }, 500) : new Promise((resolve) => { answerNumbers = () => resolve(json(numbers.administrator)); })),
			schedule: () => (down ? json({ code: 'x', message: 'No.' }, 500) : json(cards.schedules.coordinator)),
		},
	});
	await shell.settled();
	down = false;
	shell.control('retry:hero').focus();
	shell.control('retry:hero').click();
	const asked = () => shell.routes().filter((route) => route === 'overview/admin').length;
	await waitFor(() => answerNumbers !== null && shell.content.querySelector('.clm-meeting-card') !== null, 'the schedule, drawn');
	const before = asked();
	const button = shell.control('retry:hero');
	if (button) {
		assert.equal(button.getAttribute('aria-disabled'), 'true');
		assert.equal(button.textContent, 'Trying again…');
		button.click();
	}
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(asked(), before, 'a second press starts nothing');
	answerNumbers();
	await shell.settled();
	assert.equal(shell.control('retry:hero'), null);
	assert.equal(shell.hero()[1], '5 things to sort out');
});

test('Try again in the header brings the live Overview back from the saved copy', async (t) => {
	const offline = offlineStore();
	const net = { offline: false };
	const online = await mountShell(t, { offline, net });
	await online.settled();
	const live = online.hero()[1];

	// The connection goes, Refresh shows the saved copy, and the connection is back.
	net.offline = true;
	online.refresh();
	await waitFor(() => online.content.querySelector('.clm-offline-banner') !== null, 'the saved copy');
	await online.settled();
	online.messages.length = 0;
	online.control('retry:hero').click();
	await waitFor(() => online.messages.length > 1, 'what the press came to');
	await online.settled();
	assert.equal(online.messages.at(-1), 'Showing saved overview while offline.', 'nothing was updated, so it does not say so');
	net.offline = false;
	online.control('retry:hero').click();
	await waitFor(() => online.content.querySelector('.clm-offline-banner') === null, 'the live Overview');
	await online.settled();
	assert.equal(online.hero()[1], live);
	assert.equal(online.control('retry:hero'), null);
	online.close();

	// Started without a connection: the other sections come with it, as with Refresh.
	net.offline = true;
	const started = await mountShell(t, { offline, net });
	await waitFor(() => started.control('retry:hero') !== null, 'the saved copy');
	await started.settled();
	assert.equal(started.tabs().includes('Schedule') && started.tabs().length === online.tabs().length, false);
	started.control('retry:hero').click();
	await started.settled();
	assert.equal(started.control('retry:hero').textContent, 'Try again', 'still no connection: it can be pressed again');
	net.offline = false;
	started.control('retry:hero').click();
	await waitFor(() => started.content.querySelector('.clm-offline-banner') === null, 'the live Overview');
	await started.settled();
	assert.equal(started.hero()[1], live);
	assert.ok(started.routes().includes('me'));
	started.close();
});

test('a control drawn again while the Overview still loads keeps the focus', async (t) => {
	let answer = numbers.administrator;
	let holding = false;
	let release = null;
	const offline = offlineStore();
	const net = { offline: false };
	const options = {
		offline,
		net,
		answers: {
			assignments: () => (holding ? new Promise((resolve) => { release = () => resolve(json(ownAssignments())); }) : undefined),
			'overview/admin': () => json(answer),
		},
	};
	const shell = await mountShell(t, options);
	await shell.settled();
	const row = shell.control('need:reports');
	row.focus();
	holding = true;
	answer = { ...answer, reports: { ...answer.reports, received: 70 } };
	shell.refresh();
	await waitFor(() => release !== null && shell.control('need:reports') !== row, 'the row drawn again');
	assert.equal(shell.document.querySelector('#clm-admin-refresh').disabled, true, 'the page still loads');
	release();
	await shell.settled();
	assert.equal(shell.document.activeElement, shell.control('need:reports'));
	shell.close();

	// "Try again" in the header after a start without a connection goes once the page is live.
	holding = false;
	net.offline = true;
	const started = await mountShell(t, options);
	await waitFor(() => started.control('retry:hero') !== null, 'the saved copy');
	await started.settled();
	net.offline = false;
	holding = true;
	release = null;
	const retry = started.control('retry:hero');
	retry.focus();
	retry.click();
	await waitFor(() => release !== null && !retry.isConnected, 'the header drawn again');
	release();
	await started.settled();
	assert.equal(started.control('retry:hero'), null);
	assert.notEqual(started.document.activeElement, started.document.body);
	assert.ok(started.document.activeElement?.isConnected);
	started.close();
});

test('Try again reads the whole Overview when only the person\'s own week had failed at the start', async (t) => {
	const offline = offlineStore();
	const before = await mountShell(t, { offline });
	await before.settled();
	const hallRow = (shell) => [...shell.content.querySelectorAll('[data-clm-overview-control^="own:hallDuty"]')].length;
	assert.equal(hallRow(before), 1);
	before.close();
	let down = true;
	const shell = await mountShell(t, {
		offline,
		answers: { assignments: () => { if (down) throw new TypeError('Failed to fetch'); return null; } },
	});
	await shell.settled();
	assert.ok(shell.content.querySelector('.clm-offline-banner'));
	down = false;
	shell.control('retry:hero').click();
	await waitFor(() => shell.content.querySelector('.clm-offline-banner') === null, 'the live Overview');
	await shell.settled();
	assert.equal(hallRow(shell), 1, 'the hall cleaning is there again');
	assert.equal(shell.hero()[1], '5 things to sort out');
});

test('after an offline start the header button says that it is trying until the Overview has its answers', async (t) => {
	for (const scopes of [COORDINATOR, unlinked(COORDINATOR)]) {
		const offline = offlineStore();
		const net = { offline: false };
		const online = await mountShell(t, { scopes, offline, net });
		await online.settled();
		online.close();
		net.offline = true;
		const held = deferred();
		const shell = await mountShell(t, { scopes, offline, net, answers: { 'overview/admin': async () => { await held.promise; return null; } } });
		await waitFor(() => shell.control('retry:hero') !== null, 'the saved copy');
		await shell.settled();
		net.offline = false;
		shell.control('retry:hero').click();
		const asked = () => shell.routes().filter((route) => route === 'overview/admin').length;
		await waitFor(() => asked() === 1, 'the numbers asked for');
		await new Promise((resolve) => setTimeout(resolve, 30));
		const button = shell.control('retry:hero');
		if (button) {
			assert.equal(button.textContent, 'Trying again…');
			assert.equal(button.getAttribute('aria-disabled'), 'true');
			button.click();
		}
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.equal(asked(), 1, 'a second press starts nothing');
		held.resolve();
		await shell.settled();
		assert.equal(shell.control('retry:hero'), null);
		shell.close();
	}
});

test('task cards: the Inbox is read again after an answer, the PDF keeps its name, and a cancel asks first', async (t) => {
	const { overview, candidates } = fixture('mobile-maintenance-v1.json');
	const item = { ...fixture('mobile-inbox-v1.json').inbox.items[1], id: 'item-help', kind: 'maintenance_helper_request', category: 'maintenance', targetTab: 'assignments', occurrenceDate: null, readAt: null };
	let waiting = [item];
	const pdf = (headers) => new Response('%PDF-1.4\n% made up\n%%EOF\n', { headers: { 'Content-Type': 'application/pdf', ...headers } });
	const shell = await mountShell(t, {
		me: { maintenance: true },
		answers: {
			maintenance: () => json(overview),
			'maintenance/candidates': () => json(candidates),
			inbox: () => json({ items: waiting, unreadCount: waiting.length, version: 'e'.repeat(64) }),
			'maintenance/helper-requests/req-1/handle': () => { waiting = []; return json({}); },
			'maintenance/cards/card-gate/pdf': () => pdf({ 'Content-Disposition': 'attachment; filename="Example gate check.pdf"' }),
			'maintenance/assignments/asg-1/pdf': () => pdf({}),
			'maintenance/assignments/asg-1/cancel': () => json({ ...overview.managedAssignments[0], status: 'cancelled', rowVersion: 3 }),
		},
	});
	await shell.settled();
	shell.openTab('More');
	shell.content.querySelector('[data-clm-more-target="maintenance"]').click();
	await shell.settled();
	const press = (key) => shell.content.querySelector(`[data-clm-maint-key="${key}"]`).click();
	press('tab:manage');
	await shell.settled();
	const inboxReads = () => shell.routes().filter((route) => route === 'inbox').length;
	const before = inboxReads();
	press('approve:req-1');
	await waitFor(() => inboxReads() === before + 1, 'the Inbox to be read again');
	await shell.settled();

	const names = [];
	shell.document.addEventListener('click', (event) => {
		if (!event.target.download) return;
		event.preventDefault();
		names.push(event.target.download);
	});
	press('open:asg-1');
	press('source-pdf');
	await waitFor(() => names.length === 1, 'the original PDF');
	press('pdf');
	await waitFor(() => names.length === 2, 'the filled-in PDF');
	assert.deepEqual(names, ['Example gate check.pdf', 'task-card.pdf']);

	press('cancel-assignment');
	assert.match(shell.dialog().textContent, /Cancel this task card\?.*Alex Example and the helpers no longer see it\./);
	shell.dialogButton('Cancel assignment').click();
	await shell.settled();
	assert.deepEqual(shell.calls.find(({ route }) => route.endsWith('/cancel')).body, { rowVersion: 2 });
});
