// Node-native harness for the administrator shell's "Your own week", whose rows open the
// Schedule tab at their own row; the filename intentionally avoids Vitest discovery.
// admin-web-app.mjs imports the extensionless "./core" URL the plugin serves, so both
// modules are copied into a temporary ES-module directory, and the shell runs in a
// jsdom page. The schedule is the shared contract fixture; the Overview ids name its
// rows the way WordPress builds them (Mobile::self_assignment_overview).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const schedule = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-schedule-v2.json', import.meta.url),
	'utf8'
));
const origin = 'https://example.test';
const deviceId = 'admin-device-1';
// A Coordinator's device: the schedule rows carry their Change buttons too.
const SCOPES = [
	'schedule:read',
	'assignments:self',
	'schedule:candidates',
	'schedule:swap',
	'service-schedule:candidates',
	'service-schedule:swap',
	'public-talks:candidates',
	'public-talks:swap',
	'support-roster:candidates',
	'support-roster:swap',
];
const REVISION = 'b'.repeat(64);

function overviewItem(id, type, occurrenceDate, title, role, roleLabel) {
	return {
		id,
		occurrenceDate,
		type,
		title,
		role,
		roleLabel,
		status: 'active',
		contextLabel: null,
		previousDate: null,
		rescheduled: false,
		circuitVisit: false,
		bucket: occurrenceDate === '2030-01-07' ? 'today' : 'thisWeek',
		revision: REVISION,
	};
}

// The fixture's week meets on 8 January with its weekend on the 12th, the public
// talk is on the 12th, and the service duty on the 7th (today).
const ITEMS = [
	overviewItem('service:service-fixture-1', 'service', '2030-01-07', 'Weekday field service host', 'weekday_group_lead', 'Weekday field service host'),
	overviewItem('meeting:assignment-what-would-you-say', 'meeting_part', '2030-01-08', 'What Would You Say?', 'speaker', 'Speaker'),
	overviewItem('meeting:assignment-closing-prayer', 'meeting_part', '2030-01-08', 'Closing Prayer', 'prayer', 'Prayer'),
	overviewItem('support:support-fixture-1:midweek', 'support', '2030-01-08', 'Welcome attendant', 'hallAttendant', 'Welcome attendant'),
	// Its part was removed from the schedule after the Overview loaded.
	overviewItem('meeting:assignment-removed', 'meeting_part', '2030-01-08', 'Bible Reading', 'reader', 'Reader'),
	overviewItem('support:support-fixture-1:weekend', 'support', '2030-01-12', 'Welcome attendant', 'hallAttendant', 'Welcome attendant'),
	overviewItem('talk:talk-fixture-1:speaker', 'public_talk', '2030-01-12', 'A Hope for the Future', 'speaker', 'Speaker'),
	overviewItem('talk:talk-fixture-1:chairman', 'public_talk', '2030-01-12', 'A Hope for the Future', 'chairman', 'Chairman'),
	overviewItem('talk:talk-fixture-1:watchtower_reader', 'public_talk', '2030-01-12', 'A Hope for the Future', 'watchtower_reader', 'Watchtower reader'),
];

const OVERVIEW = {
	from: '2030-01-05',
	to: '2030-04-30',
	overview: {
		contractVersion: 1,
		from: '2030-01-05',
		to: '2030-04-30',
		today: '2030-01-07',
		weekStart: '2030-01-07',
		weekEnd: '2030-01-13',
		timezone: 'Africa/Johannesburg',
		revision: REVISION,
		items: ITEMS,
	},
};

/** The shell, linked against today's core or, given its source, another one. */
async function loadAdminWebApp(t, coreSource = null) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-web-overview-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		coreSource === null
			? copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core'))
			: writeFile(join(directory, 'core'), coreSource, 'utf8'),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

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

function siteDate(value) {
	return new Intl.DateTimeFormat(undefined, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' })
		.format(new Date(`${value}T12:00:00Z`));
}

/** The device's own date, as the web app reads it. */
function localIsoDate(date) {
	return [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
}

function addDays(isoDate, days) {
	const [year, month, day] = isoDate.split('-').map(Number);
	return new Date(Date.UTC(year, month - 1, day + days)).toISOString().slice(0, 10);
}

/**
 * The Overview and the Schedule ask WordPress, which applies the range exactly, for
 * two days back to 106 days ahead, so today's and tomorrow's assignments are in it.
 * A minute ago is allowed too, in case the test crossed midnight.
 */
function assertScheduleRange(query) {
	const days = [new Date(), new Date(Date.now() - 60000)].map(localIsoDate);
	assert.ok(
		days.some((today) => query.from === addDays(today, -2) && query.to === addDays(today, 106)),
		`${query.route} asked for ${query.from} to ${query.to}`
	);
}

/**
 * Mount the shell with the Overview open. `scheduleAnswer` may replace the answer to
 * GET schedule; `reducedMotion` is what (prefers-reduced-motion: reduce) answers;
 * `routes` answers other requests by route, given the request's method, query and body.
 * Scrolls and the page's timers are recorded rather than run.
 * The Overview reads the schedule, the numbers and the hall plan once it is drawn. That first
 * schedule is the fixture's, and what those reads asked is taken off the counts, so that they
 * and `scheduleAnswer` begin with what a test does. `settle: false` leaves out the wait for them.
 */
async function mountShell(t, { scheduleAnswer = () => null, reducedMotion = false, routes = {}, scopes = SCOPES, coreSource = null, prepareWindow = null, refreshConnection = null, connectionEnded = undefined, settle = true } = {}) {
	const admin = await loadAdminWebApp(t, coreSource);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<nav id="clm-admin-nav"></nav>
			<p id="clm-admin-status"></p>
			<button id="clm-admin-refresh" type="button">Refresh section</button>
			<button id="clm-admin-disconnect" type="button">Disconnect this device</button>
			<div id="clm-admin-content"></div>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	const window = dom.window;
	// jsdom has neither scrolling nor media queries.
	const scrolls = [];
	window.Element.prototype.scrollIntoView = function scrollIntoView(options) {
		scrolls.push({ node: this, options });
	};
	// The whole page's scrolls: a tab opening at its top, or the page sent there.
	const pageScrolls = [];
	window.scrollTo = (...args) => {
		pageScrolls.push(args);
	};
	window.matchMedia = (query) => ({ media: query, matches: reducedMotion && query === '(prefers-reduced-motion: reduce)' });
	// For example what this device's storage already holds, as after a reload.
	prepareWindow?.(window);
	const timers = [];
	window.setTimeout = (callback, delay) => {
		timers.push({ callback, delay, cleared: false });
		return timers.length;
	};
	window.clearTimeout = (id) => {
		if (timers[id - 1]) timers[id - 1].cleared = true;
	};
	const calls = { schedule: 0, overview: 0, ranges: [], requests: [] };
	let opening = true;
	const open = countRequests(t);
	const globals = {
		document: window.document,
		window,
		HTMLElement: window.HTMLElement,
		HTMLButtonElement: window.HTMLButtonElement,
		CustomEvent: window.CustomEvent,
		navigator: {},
		fetch: open.counted((url, options = {}) => answer(url, options)),
	};
	const answer = async (url, options) => {
		const parsed = new URL(String(url));
		const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
		if (Object.hasOwn(routes, route)) {
			const request = {
				route,
				method: options.method,
				query: Object.fromEntries(parsed.searchParams),
				body: options.body === undefined ? null : JSON.parse(options.body),
			};
			calls.requests.push(request);
			return routes[route](request);
		}
		if (route === 'assignments' || route === 'schedule') {
			calls.ranges.push({ route, from: parsed.searchParams.get('from'), to: parsed.searchParams.get('to') });
		}
		if (route === 'me') {
			return json({
				deviceId,
				mode: 'admin',
				scopes,
				participant: { participantId: 'participant-chairman', displayName: 'Alex Example' },
				wpRole: 'clm_coordinator',
				wpRoleLabel: null,
				isAdministrator: false,
			});
		}
		if (route === 'territory-servant') return json({ code: 'rest_no_route', message: 'No route.' }, 404);
		if (route === 'assignments') {
			calls.overview += 1;
			return json(OVERVIEW);
		}
		if (route === 'schedule') {
			if (opening) return json(schedule);
			calls.schedule += 1;
			return (await scheduleAnswer(calls.schedule)) ?? json(schedule);
		}
		// A plugin without the numbers, and no hall plan.
		if (route === 'overview/admin' || route === 'hall-duties') return json({ code: 'rest_no_route', message: 'No route.' }, 404);
		throw new Error(`Unexpected administrator web request: ${route}`);
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	t.after(async () => {
		try {
			// Its last reads would otherwise reach the next test's WordPress.
			await open.ended();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});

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
	await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: 'test',
		helpers: { showMessage: (text) => messages.push(text) },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: refreshConnection ?? (async () => session),
		disconnect: async () => {},
		connectionEnded,
	});
	const document = window.document;
	const content = document.querySelector('#clm-admin-content');
	const nav = document.querySelector('#clm-admin-nav');
	const shell = {
		admin,
		calls,
		content,
		document,
		messages,
		nav,
		pageScrolls,
		scrolls,
		timers,
		tabs: () => [...nav.querySelectorAll('button')].map((button) => button.textContent),
		openTab: (label) => [...nav.querySelectorAll('button')].find((button) => button.textContent === label).click(),
		/** Taps Refresh, which is switched off while a section still loads. */
		async refresh() {
			const button = document.querySelector('#clm-admin-refresh');
			await waitFor(() => !button.disabled, 'the refresh button');
			button.click();
		},
		focused: () => document.activeElement,
		panel: document.querySelector('#clm-admin-panel'),
		toast: () => document.querySelector('[data-clm-admin-toast]'),
		anchors: anchorsOf,
		highlighted: () => [...content.querySelectorAll('.clm-schedule-highlight')],
		/** The rows of "Your own week", once "See all" shows every one. */
		ownRows: () => {
			const all = content.querySelector('[data-clm-overview-control="own-week-all"]');
			if (all?.textContent === 'See all') all.click();
			return [...content.querySelectorAll('[data-clm-overview-control^="own:"]')];
		},
		ownRow: (item) => shell.ownRows().find((row) => row.dataset.clmOverviewControl === `own:part:${item.id}`),
		dialog: () => window.document.querySelector('.clm-admin-dialog'),
		/** "See schedule" in the dialog of the item's row. */
		seeSchedule: (item) => {
			shell.ownRow(item).click();
			const { title, line } = shownAs(item);
			const named = [title];
			if (line !== title) named.push(line);
			named.push(siteDate(item.occurrenceDate));
			const label = `See schedule: ${named.join(', ')}`;
			return [...shell.dialog().querySelectorAll('button')].find((button) => button.getAttribute('aria-label') === label);
		},
		/** Waits until nothing asked of WordPress is still on its way, or about to be asked. */
		settled: () => open.ended(),
		async openOverview() {
			if (content.querySelector(OVERVIEW_HEADER) === null) {
				shell.openTab('Overview');
				await waitFor(() => content.querySelector(OVERVIEW_HEADER) !== null, 'the Overview');
				await shell.settled();
			}
		},
	};
	await waitFor(() => content.querySelector(OVERVIEW_HEADER) !== null, 'the Overview');
	if (settle) await shell.settled();
	opening = false;
	return shell;
}

// The Overview's header, or the card in its place on a page that still holds an older core.
const OVERVIEW_HEADER = '.clm-hero, .clm-glance-card';

const item = (id) => ITEMS.find((entry) => entry.id === id);

/** What a row and its dialog call an assignment: another duty of a public talk goes by the duty, with the talk under it. */
function shownAs({ type, role, title, roleLabel }) {
	return type === 'public_talk' && role !== 'speaker'
		? { title: roleLabel, line: `Public talk: ${title}` }
		: { title, line: roleLabel };
}

/** The schedule ids a row answers to: one, or a support role's for each of its meetings. */
function anchorsOf(node) {
	return String(node?.dataset?.clmScheduleAnchor ?? '').split(' ');
}

test('every row of "Your own week" opens a dialog with "See schedule", under a name of its own', async (t) => {
	const shell = await mountShell(t);
	assert.deepEqual(shell.tabs(), ['Overview', 'Schedule', 'More']);
	// Opening the Overview reads the assignments and then the schedule, from two days back.
	assert.equal(shell.calls.overview, 1);
	assert.deepEqual(shell.calls.ranges.map(({ route }) => route), ['assignments', 'schedule']);
	for (const range of shell.calls.ranges) assertScheduleRange(range);

	const rows = shell.ownRows();
	assert.equal(rows.length, ITEMS.length);
	const names = rows.map((row) => row.getAttribute('aria-label'));
	assert.equal(new Set(names).size, names.length, 'each row names its own assignment');
	const labels = [];
	for (const entry of ITEMS) {
		const row = shell.ownRow(entry);
		assert.ok(row.getAttribute('aria-label').startsWith(`${shownAs(entry).title}, Your part`), entry.id);
		const show = shell.seeSchedule(entry);
		assert.equal(show.textContent, 'See schedule');
		assert.equal(show.type, 'button');
		assert.equal(shell.dialog().querySelector('h2').textContent, shownAs(entry).title);
		const line = shell.dialog().querySelector('.clm-assignment-role')?.textContent ?? shownAs(entry).title;
		assert.equal(line, shownAs(entry).line);
		labels.push(show.getAttribute('aria-label'));
		[...shell.dialog().querySelectorAll('button')].find((button) => button.textContent === 'Close').click();
		assert.equal(shell.dialog(), null);
		assert.equal(shell.focused(), row, 'the row has the focus again');
	}
	assert.equal(new Set(labels).size, labels.length, 'and so does each button');
	assert.equal(labels.at(-1), `See schedule: Watchtower reader, Public talk: A Hope for the Future, ${siteDate('2030-01-12')}`);
	assert.equal(shell.calls.schedule, 0, 'nothing was read for it');
});

test('another duty of a public talk without a title goes by the duty alone, on the row and in its dialog', async (t) => {
	const chairman = overviewItem('talk:talk-untitled:chairman', 'public_talk', '2030-01-12', 'Public talk', 'chairman', 'Chairman');
	const shell = await mountShell(t, {
		routes: { assignments: () => json({ ...OVERVIEW, overview: { ...OVERVIEW.overview, items: [...ITEMS, chairman] } }) },
	});
	const row = shell.ownRow(chairman);
	assert.equal(row.querySelector('.clm-row-title').textContent, 'Chairman');
	row.click();
	assert.equal(shell.dialog().querySelector('h2').textContent, 'Chairman');
	assert.equal(shell.dialog().querySelector('.clm-assignment-role'), null);
	assert.equal(/Public talk:/.test(row.textContent + shell.dialog().textContent), false);
});

test('the dialog of the next public talk names its speaker once, and asks about the person\'s own part in it', async (t) => {
	const chairman = ITEMS.find(({ id }) => id === 'talk:talk-fixture-1:chairman');
	const talk = { id: 'talk-fixture-1', date: chairman.occurrenceDate, talkNumber: 12, title: chairman.title, speakerName: 'Taylor Example', isLocal: true, hospitality: { canOffer: false, arranged: false, mine: false, groups: [] } };
	for (const [isLocal, speakerName, line] of [[true, 'Taylor Example', null], [false, 'Taylor Example', 'Visiting speaker'], [true, '', 'Speaker to be announced']]) {
		const shell = await mountShell(t, {
			routes: {
				assignments: () => json({
					...OVERVIEW,
					overview: { ...OVERVIEW.overview, items: [chairman] },
					nextPublicTalk: { ...talk, isLocal, speakerName },
					selfService: { today: '2030-01-07', awayDates: true, noticeMinDays: 5, reasonMaxLength: 200, notices: [], noticeTargets: { [chairman.id]: { until: '2030-01-11' } } },
				}),
			},
		});
		shell.ownRows()[0].click();
		assert.equal(shell.dialog().querySelector('h2').textContent, speakerName ? 'Public talk: Taylor Example' : 'Public talk');
		assert.equal(shell.dialog().querySelector('.clm-public-talk-speaker')?.textContent ?? null, line);
		[...shell.dialog().querySelectorAll('button')].find((button) => button.textContent === 'Can\u2019t do this part?').click();
		assert.ok(shell.dialog().querySelector('p').textContent.startsWith(`Chairman (Public talk: ${chairman.title}) on `), shell.dialog().querySelector('p').textContent);
	}
});

test('each kind of row in "Your own week" opens the schedule at its own row, focused and highlighted', async (t) => {
	const shell = await mountShell(t);
	const expectations = [
		{
			id: 'service:service-fixture-1',
			check: (row) => {
				assert.equal(row.tagName, 'SECTION');
				assert.ok(row.classList.contains('clm-app-card'));
				assert.ok(row.textContent.includes('Weekday field service host'));
				assert.ok(row.textContent.includes('Assigned to: Morgan Example'));
				assertNotOwnRow(row);
			},
		},
		{
			// This device's own person (GET me) holds it: the row starts with the "You" chip.
			id: 'meeting:assignment-what-would-you-say',
			check: (row) => {
				assert.equal(row.parentElement.querySelector('h3').textContent, 'What Would You Say?');
				assertOwnRow(row);
				const chip = row.firstElementChild;
				assert.ok(chip.classList.contains('clm-schedule-you-chip'));
				assert.ok(row.textContent.slice(chip.textContent.length).startsWith('SpeakerCurrently assigned: Alex Example'));
				assert.equal(row.querySelector('button'), null, 'Change button stays hidden until Edit mode is turned on');
			},
		},
		{
			id: 'meeting:assignment-closing-prayer',
			check: (row) => {
				assert.equal(row.parentElement.querySelector('h3').textContent, 'Closing Prayer');
				assertNotOwnRow(row);
				assert.ok(row.textContent.startsWith('PrayerCurrently assigned: Samuel Example'));
			},
		},
		{
			id: 'support:support-fixture-1:midweek',
			check: (row) => assertSupportTeamRow(row),
		},
		{
			// The same role at the weekend meeting: the same, single row.
			id: 'support:support-fixture-1:weekend',
			check: (row) => assertSupportTeamRow(row),
		},
		{
			id: 'talk:talk-fixture-1:speaker',
			check: (row) => {
				assert.ok(row.textContent.startsWith('SpeakerTaylor Example'));
				assertNotOwnRow(row);
			},
		},
		{
			id: 'talk:talk-fixture-1:chairman',
			check: (row) => assert.ok(row.textContent.startsWith('ChairmanRiley Example')),
		},
		{
			id: 'talk:talk-fixture-1:watchtower_reader',
			check: (row) => {
				assert.ok(row.textContent.startsWith('Watchtower readerJamie Example'));
				assert.ok(row.parentElement.textContent.includes('Talk 12 — A Hope for the Future'));
			},
		},
	];
	for (const expected of expectations) {
		await t.test(expected.id, async () => {
			await shell.openOverview();
			const loads = shell.calls.schedule;
			shell.seeSchedule(item(expected.id)).click();
			await waitFor(() => shell.anchors(shell.focused()).includes(expected.id), `the row for ${expected.id}`);
			assert.equal(shell.calls.schedule, loads + 1, 'the Schedule tab loads the schedule again');
			assert.equal(shell.calls.ranges.at(-1).route, 'schedule');
			assertScheduleRange(shell.calls.ranges.at(-1));
			assert.equal(shell.nav.querySelector('[aria-current="page"]').textContent, 'Schedule');

			const row = shell.focused();
			assert.ok(shell.content.contains(row));
			assert.equal(row.getAttribute('tabindex'), '-1');
			assert.deepEqual(shell.highlighted(), [row]);
			assert.deepEqual(shell.scrolls.at(-1), { node: row, options: { block: 'center', behavior: 'smooth' } });
			expected.check(row);

			// The highlight goes after about 3 seconds; the row keeps the focus.
			const timer = shell.timers.at(-1);
			assert.equal(timer.delay, shell.admin.SCHEDULE_HIGHLIGHT_MS);
			assert.equal(timer.delay, 3000);
			timer.callback();
			assert.deepEqual(shell.highlighted(), []);
			assert.equal(shell.focused(), row);
		});
	}
	// Only the row the Overview names is ever highlighted or made focusable.
	assert.equal(shell.content.querySelectorAll('[tabindex]').length, 1);
	// Every load, two for the Overview and one for the Schedule, asked for the same dates.
	assert.equal(shell.calls.ranges.length, 3 * expectations.length);
	for (const range of shell.calls.ranges) assertScheduleRange(range);
});

test('a hospitality host\'s row on the Overview opens the schedule at the talk\'s hospitality', async (t) => {
	const hosting = overviewItem('talk:talk-visiting:hospitality_host', 'public_talk', '2030-01-12', 'Is There a Creator?', 'hospitality_host', 'Hospitality host');
	const cases = [
		{
			name: 'a device that manages public talks, which names the host',
			hospitality: { canOffer: true, arranged: true, mine: true, hostName: 'Alex Example' },
			line: 'Hospitality is arranged: Alex Example.',
			button: 'Withdraw my offer',
		},
		{
			name: 'any other device, which learns only that it is its own person',
			hospitality: { canOffer: true, arranged: true, mine: true },
			line: 'You are providing hospitality. Thank you!',
			button: 'Withdraw my offer',
		},
		{
			name: 'a host taken off since the Overview loaded',
			hospitality: { canOffer: true, arranged: false, mine: false, hostName: null },
			line: 'No hospitality offer yet.',
			button: 'Provide hospitality',
		},
	];
	for (const expected of cases) {
		await t.test(expected.name, async (step) => {
			const shell = await mountShell(step, {
				routes: {
					assignments: () => json({ ...OVERVIEW, overview: { ...OVERVIEW.overview, items: [...ITEMS, hosting] } }),
				},
				scheduleAnswer: () => json({
					...schedule,
					publicTalks: [...schedule.publicTalks, {
						...schedule.publicTalks[0],
						id: 'talk-visiting',
						title: hosting.title,
						isLocal: false,
						speakerName: 'Vic Visitor',
						speakerParticipantId: null,
						hospitality: expected.hospitality,
					}],
				}),
			});
			shell.seeSchedule(hosting).click();
			await waitFor(() => shell.highlighted().length === 1 || shell.content.querySelector('.clm-schedule-missing') !== null, 'the schedule');
			assert.equal(shell.content.querySelector('.clm-schedule-missing'), null);
			const row = shell.focused();
			assert.deepEqual(shell.anchors(row), [hosting.id]);
			assert.deepEqual(shell.highlighted(), [row]);
			assert.deepEqual(shell.scrolls.at(-1), { node: row, options: { block: 'center', behavior: 'smooth' } });
			assert.equal(row.querySelector('p').textContent, expected.line);
			assert.equal(row.querySelector('button').textContent, expected.button);
			assert.ok(row.closest('section').textContent.includes(hosting.title));
			// A local talk has no host, so it has no such row.
			assert.equal(shell.content.querySelectorAll('[data-clm-schedule-anchor$=":hospitality_host"]').length, 1);
		});
	}
});

test('a row that is no longer on the schedule leaves the schedule at its top, saying so', async (t) => {
	const shell = await mountShell(t);
	shell.pageScrolls.length = 0;
	shell.seeSchedule(item('meeting:assignment-removed')).click();
	await waitFor(() => shell.focused()?.classList?.contains('clm-schedule-missing') === true, 'the note');
	assert.equal(shell.calls.schedule, 1);
	assert.equal(shell.nav.querySelector('[aria-current="page"]').textContent, 'Schedule');

	// The note is the first thing on the schedule, and VoiceOver reads it.
	const note = shell.focused();
	assert.equal(shell.content.firstElementChild, note);
	assert.equal(note.tagName, 'P');
	assert.equal(note.className, 'clm-app-notice clm-schedule-missing');
	assert.equal(note.getAttribute('tabindex'), '-1');
	assert.equal(note.textContent, 'That assignment is no longer on the schedule. It may have changed since the Overview loaded.');
	assert.ok(shell.content.textContent.includes('What Would You Say?'), 'the schedule is shown under it');
	assert.deepEqual(shell.highlighted(), []);
	assert.equal(shell.content.querySelectorAll('[tabindex]').length, 1);
	// The page itself goes to its top, where the note is: the tab bar is fixed to the
	// bottom of the screen, so bringing that into view would move nothing.
	assert.deepEqual(shell.pageScrolls, [[{ top: 0, behavior: 'smooth' }]]);
	assert.deepEqual(shell.scrolls, []);
	assert.deepEqual(shell.timers, []);

	// The note belongs to that one tap: the next load of the schedule drops it.
	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 2 && shell.content.querySelector('.clm-schedule-missing') === null, 'the reload');
	assert.ok(shell.content.textContent.includes('What Would You Say?'));
});

test('with Reduce Motion on, the schedule jumps to the row instead of gliding', async (t) => {
	const shell = await mountShell(t, { reducedMotion: true });
	shell.seeSchedule(item('talk:talk-fixture-1:chairman')).click();
	await waitFor(() => shell.anchors(shell.focused()).includes('talk:talk-fixture-1:chairman'), 'the chairman row');
	assert.deepEqual(shell.scrolls, [{ node: shell.focused(), options: { block: 'center', behavior: 'auto' } }]);
	assert.equal(shell.highlighted().length, 1);
});

test('a second row replaces the first highlight and its timer', async (t) => {
	const shell = await mountShell(t);
	shell.seeSchedule(item('support:support-fixture-1:midweek')).click();
	await waitFor(() => shell.anchors(shell.focused()).includes('support:support-fixture-1:midweek'), 'the support row');
	const first = shell.focused();
	await shell.openOverview();
	shell.seeSchedule(item('talk:talk-fixture-1:chairman')).click();
	await waitFor(() => shell.anchors(shell.focused()).includes('talk:talk-fixture-1:chairman'), 'the chairman row');
	assert.equal(shell.timers.length, 2);
	assert.equal(shell.timers[0].cleared, true);
	assert.equal(shell.timers[1].cleared, false);
	assert.equal(first.classList.contains('clm-schedule-highlight'), false);
	assert.deepEqual(shell.highlighted(), [shell.focused()]);
});

test('both meetings of a support role open at its one row, highlighted afresh each time', async (t) => {
	const shell = await mountShell(t);
	shell.seeSchedule(item('support:support-fixture-1:weekend')).click();
	await waitFor(() => shell.anchors(shell.focused()).includes('support:support-fixture-1:weekend'), 'the support row');
	assertSupportTeamRow(shell.focused());
	// Straight on to the same role's midweek meeting, while the row is still highlighted:
	// the schedule loads again, and its one row for the role is highlighted on a fresh timer.
	await shell.openOverview();
	shell.seeSchedule(item('support:support-fixture-1:midweek')).click();
	await waitFor(() => shell.calls.schedule === 3 && shell.highlighted().length === 1, 'the second opening');
	const row = shell.focused();
	assertSupportTeamRow(row);
	assert.deepEqual(shell.highlighted(), [row]);
	assert.equal(shell.timers.at(-2).cleared, true);
	assert.equal(shell.timers.at(-1).cleared, false);
	assert.equal(shell.timers.at(-1).delay, 3000);
	const editSwitch = shell.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	assert.ok(editSwitch);
	editSwitch.checked = true;
	editSwitch.dispatchEvent(new shell.content.ownerDocument.defaultView.Event('change', { bubbles: true }));
	assertSupportTeamRow(shell.content.querySelector('[data-clm-schedule-anchor^="support:"]'), { editMode: true });
});

/** The week's support team, shown once in its card: the fixture's one role, for both meetings. */
function assertSupportTeamRow(row, { editMode = false } = {}) {
	assert.equal(row.tagName, 'DIV');
	assert.deepEqual(anchorsOf(row), ['support:support-fixture-1:midweek', 'support:support-fixture-1:weekend']);
	assert.ok(row.textContent.startsWith('Welcome attendant: Jordan Example'));
	// A role for both meetings says nothing more.
	assert.equal(row.textContent.includes(' only'), false);
	assert.equal(row.querySelector('button')?.textContent, editMode ? 'Change welcome attendant' : undefined);
	let heading = row.previousElementSibling;
	while (heading && heading.tagName !== 'H3') heading = heading.previousElementSibling;
	assert.equal(heading.textContent, 'Support team');
	const card = row.closest('section');
	assert.equal([...card.querySelectorAll('h3')].filter((node) => node.textContent === 'Support team').length, 1);
	assert.equal([...card.querySelectorAll('[data-clm-schedule-anchor^="support:"]')].length, 1);
	assertNotOwnRow(row);
}

/**
 * A row or card this device's own person holds: tinted, with one "You" chip that VoiceOver
 * reads as "Your assignment", and no name of its own (a named div or section is noise, and
 * a named section is a landmark).
 */
function assertOwnRow(row) {
	assert.ok(row.classList.contains('clm-schedule-own'));
	const chips = row.querySelectorAll('.clm-schedule-you-chip');
	assert.equal(chips.length, 1);
	const shown = chips[0].querySelector('[aria-hidden="true"]');
	assert.equal(shown.textContent, 'You');
	assert.equal(chips[0].querySelector('.clm-sr-only').textContent, 'Your assignment');
	assert.equal(row.hasAttribute('aria-label'), false);
}

function assertNotOwnRow(row) {
	assert.equal(row.classList.contains('clm-schedule-own'), false);
	assert.equal(row.querySelector('.clm-schedule-you-chip'), null);
	assert.equal(row.hasAttribute('aria-label'), false);
}


test('a schedule that fails to load keeps the error in front and opens no row', async (t) => {
	const shell = await mountShell(t, {
		scheduleAnswer: () => json({ code: 'internal_error', message: 'The schedule is resting.' }, 503),
	});
	shell.seeSchedule(item('meeting:assignment-what-would-you-say')).click();
	await waitFor(() => shell.calls.schedule === 1 && shell.messages.includes('The schedule is resting.'), 'the error');
	// Let the click's handler finish.
	await shell.settled();
	assert.equal(shell.focused(), shell.document.body);
	assert.deepEqual(shell.highlighted(), []);
	assert.deepEqual(shell.scrolls, []);
	assert.deepEqual(shell.timers, []);
});

test('disconnecting while a row is highlighted ends the highlight', async (t) => {
	const shell = await mountShell(t);
	shell.seeSchedule(item('service:service-fixture-1')).click();
	await waitFor(() => shell.focused()?.dataset?.clmScheduleAnchor === 'service:service-fixture-1', 'the service card');
	const row = shell.focused();
	shell.document.querySelector('#clm-admin-disconnect').click();
	await waitFor(() => shell.content.childElementCount === 0, 'the disconnect');
	assert.equal(shell.timers.at(-1).cleared, true);
	assert.equal(row.classList.contains('clm-schedule-highlight'), false);
});

test('only the rows this device\'s own person holds, by participant id, are marked "You"', async (t) => {
	// GET me says this device is participant-chairman's. Give them a support role, a talk
	// duty and the service duty too, keeping the other people's names on those rows.
	const me = 'participant-chairman';
	const week = schedule.weeks[0];
	const heldByMe = {
		...schedule,
		weeks: [{
			...week,
			supportAssignments: week.supportAssignments.map((row) => (row.id === 'support-fixture-1' ? { ...row, participantId: me } : row)),
		}],
		publicTalks: schedule.publicTalks.map((talk) => ({ ...talk, chairmanParticipantId: me })),
		serviceAssignments: schedule.serviceAssignments.map((duty) => ({ ...duty, participantId: me })),
	};
	const shell = await mountShell(t, { scheduleAnswer: () => json(heldByMe) });
	await openScheduleTab(shell, 1);

	const own = [...shell.content.querySelectorAll('.clm-schedule-own')];
	assert.deepEqual(own.map((row) => row.dataset.clmScheduleAnchor).sort(), [
		'meeting:assignment-chairman',
		'meeting:assignment-concluding-chairman',
		'meeting:assignment-opening-chairman',
		'meeting:assignment-what-would-you-say',
		'service:service-fixture-1',
		'support:support-fixture-1:midweek support:support-fixture-1:weekend',
		'talk:talk-fixture-1:chairman',
	]);
	for (const row of own) assertOwnRow(row);
	for (const row of shell.content.querySelectorAll('[data-clm-schedule-anchor]:not(.clm-schedule-own)')) {
		assertNotOwnRow(row);
	}
	assert.equal(shell.content.querySelectorAll('.clm-schedule-you-chip').length, own.length);
	// A row starts with its chip; a service card keeps its heading first, the chip after it.
	const support = own.find((row) => row.dataset.clmScheduleAnchor.startsWith('support:'));
	assert.ok(support.firstElementChild.classList.contains('clm-schedule-you-chip'));
	assert.ok(support.textContent.slice(support.firstElementChild.textContent.length).startsWith('Welcome attendant: Jordan Example'));
	const talk = own.find((row) => row.dataset.clmScheduleAnchor.startsWith('talk:'));
	assert.ok(talk.firstElementChild.classList.contains('clm-schedule-you-chip'));
	const service = own.find((row) => row.dataset.clmScheduleAnchor.startsWith('service:'));
	assert.equal(service.tagName, 'SECTION');
	assert.ok(service.classList.contains('clm-app-card'), 'the card keeps its own padding and corners');
	const chip = service.querySelector('.clm-schedule-you-chip');
	assert.equal(chip.previousElementSibling.tagName, 'H3');
	assert.equal(chip.nextElementSibling.textContent, 'Assigned to: Morgan Example');
	// Only buttons are named: no row, card or section gets an aria-label.
	for (const named of shell.content.querySelectorAll('[aria-label]')) assert.equal(named.tagName, 'BUTTON');
});

/** The fixture's week with a role for each meeting alone, besides its role for both. */
function scheduleWithOneMeetingRoles(changes = {}) {
	const week = schedule.weeks[0];
	return {
		...schedule,
		weeks: [{
			...week,
			...changes,
			supportAssignments: [
				...week.supportAssignments,
				{ id: 'support-sound', role: 'sound', roleLabel: 'Sound', meetingScope: 'midweek', participantId: 'participant-sound', displayName: 'Sam Sound' },
				{ id: 'support-platform', role: 'platform', roleLabel: 'Platform', meetingScope: 'weekend', participantId: 'participant-platform', displayName: 'Pat Platform' },
			],
		}],
	};
}

async function openScheduleTab(shell, loads, { editMode = true } = {}) {
	shell.openTab('Schedule');
	await waitFor(
		() => shell.calls.schedule === loads && shell.content.querySelector('[data-clm-schedule-anchor^="support:"]') !== null,
		'the schedule'
	);
	if (editMode) {
		const toggle = shell.content.querySelector('[data-clm-schedule-edit-mode="1"]');
		if (toggle && !toggle.checked) {
			toggle.checked = true;
			toggle.dispatchEvent(new shell.document.defaultView.Event('change', { bubbles: true }));
		}
	}
}

/** What WordPress sends for a cancelled week's support: nobody new, but a kept role can be cleared. */
const CANCELLED_SUPPORT = {
	canEdit: false,
	canClear: true,
	actionReasonCode: 'support_week_cancelled',
	actionReason: 'This meeting week is cancelled. Existing support assignments can be cleared, but nobody new can be assigned.',
};

test('the week shows its support team once, and a role for one meeting says which', async (t) => {
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json([
			scheduleWithOneMeetingRoles(),
			scheduleWithOneMeetingRoles({ cancelled: true, canEdit: false, supportPolicy: CANCELLED_SUPPORT }),
			// A congregation whose weekend meeting comes earlier in the week than its midweek one.
			scheduleWithOneMeetingRoles({ weekendDate: '2030-01-06', sundayDate: '2030-01-06' }),
		][load - 1]),
	});
	await openScheduleTab(shell, 1);
	const rows = () => [...shell.content.querySelectorAll('[data-clm-schedule-anchor^="support:"]')];
	const card = rows()[0].closest('section');
	assert.equal(card.querySelector('h2').textContent, siteDate('2030-01-08'));
	const headings = [...card.querySelectorAll('h3.clm-section-title')].map((heading) => heading.textContent);
	assert.deepEqual(headings.filter((text) => /support team/i.test(text)), ['Support team', 'Copy support team message']);
	const heading = [...card.querySelectorAll('h3')].find((node) => node.textContent === 'Support team');
	assert.equal(heading.nextElementSibling.textContent, `Meeting dates: ${siteDate('2030-01-08')} and ${siteDate('2030-01-12')}`);

	// Each role once, in WordPress's order; a role for one meeting answers to that meeting's duty only.
	assert.deepEqual(rows().map((row) => row.querySelector('p').textContent), [
		'Welcome attendant: Jordan Example',
		'Sound: Sam Sound',
		'Platform: Pat Platform',
	]);
	assert.deepEqual(rows().map(anchorsOf), [
		['support:support-fixture-1:midweek', 'support:support-fixture-1:weekend'],
		['support:support-sound:midweek'],
		['support:support-platform:weekend'],
	]);
	assert.deepEqual(rows().map((row) => row.querySelector('.clm-help')?.textContent ?? null), [
		null,
		'Thursday meeting only',
		'Saturday meeting only',
	]);
	// The Coordinator's device can change every role, each from its one row.
	assert.deepEqual(rows().map((row) => row.querySelector('button')?.textContent), [
		'Change welcome attendant',
		'Change sound',
		'Change platform',
	]);
	// The week's message is still copied below the team.
	assert.ok(card.textContent.includes('Copy all sections'));

	// A cancelled week keeps its team on view, says so and why, and offers only to clear each role.
	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 2 && shell.content.textContent.includes('Meetings cancelled'), 'the cancelled week');
	assert.equal(rows().length, 3);
	assert.deepEqual(rows().map((row) => row.querySelector('button')?.textContent), [
		'Clear welcome attendant',
		'Clear sound',
		'Clear platform',
	]);
	const cancelled = [...shell.content.querySelectorAll('h3')].find((node) => node.textContent === 'Support team');
	assert.equal(cancelled.nextElementSibling.nextElementSibling.textContent, 'Meetings cancelled');
	assert.equal(cancelled.nextElementSibling.nextElementSibling.nextElementSibling.textContent, CANCELLED_SUPPORT.actionReason);

	// The meeting dates come in the order they fall, as the Android app gives them.
	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 3 && !shell.content.textContent.includes('Meetings cancelled'), 'the third load');
	const reordered = [...shell.content.querySelectorAll('h3')].find((node) => node.textContent === 'Support team');
	assert.equal(reordered.nextElementSibling.textContent, `Meeting dates: ${siteDate('2030-01-06')} and ${siteDate('2030-01-08')}`);
});

// The dialog that gives a part to somebody, whatever kind of part it is and wherever it was opened.
// [part] is what the Overview's row calls it; [holder] null where nobody has it yet.
for (const { kind, anchor, button = 0, candidates, part, holder, cleared } of [
	{
		kind: 'a part of the midweek meeting', anchor: 'meeting:assignment-what-would-you-say',
		candidates: 'parts/part-what-would-you-say/candidates', part: 'What Would You Say?', holder: 'Alex Example',
		cleared: 'Alex Example will be removed. The slot will be left empty.',
	},
	{
		kind: 'a field service duty', anchor: 'service:service-fixture-1',
		candidates: 'service-schedule/candidates', part: `Weekday field service host, ${siteDate('2030-01-07')}`, holder: 'Morgan Example',
		cleared: 'Morgan Example will be removed. The slot will be left empty.',
	},
	{
		kind: 'a support role', anchor: 'support:support-fixture-1:midweek support:support-fixture-1:weekend',
		candidates: 'support-roster/candidates', part: 'Welcome attendant', holder: 'Jordan Example',
		cleared: `Jordan Example will be removed for the week of ${siteDate('2030-01-08')}.`,
	},
	{
		kind: 'a duty of the public talk', anchor: 'talk:talk-fixture-1:watchtower_reader',
		candidates: 'public-talks/talk-fixture-1/candidates', part: 'Watchtower reader', holder: 'Jamie Example', cleared: null,
	},
	{
		kind: 'a part nobody has', anchor: 'meeting:assignment-student', button: 1,
		candidates: 'parts/part-demonstration/candidates', part: 'Start a Conversation, Assistant', holder: null, cleared: null,
	},
]) {
	test(`the dialog for ${kind} names the part as the Overview does, and says each step in the same words`, async (t) => {
		const shell = await mountShell(t, {
			routes: { [candidates]: () => json({ candidates: [{ id: 'participant-new', displayName: 'Casey Newname', groupId: 1 }] }) },
		});
		await openScheduleTab(shell, 1);
		const row = shell.content.querySelector(`[data-clm-schedule-anchor="${anchor}"]`);
		// The row under the anchored one is the other person of the same part.
		(button === 0 ? row : row.nextElementSibling).querySelector('button').click();
		const dialogButton = (text) => [...shell.dialog().querySelectorAll('button')].find((node) => node.textContent === text);
		await waitFor(() => shell.dialog()?.querySelector('input[type="radio"]'), 'the names');
		const lines = () => [...shell.dialog().querySelectorAll('h2, h3, p:not(.clm-help)')].map((node) => node.textContent).filter(Boolean);
		assert.deepEqual(lines(), [
			`${holder ? 'Replace' : 'Choose'}: ${part}`,
			`Currently assigned: ${holder ?? 'Nobody yet'}`,
			holder ? 'Choose a replacement' : 'Choose a name',
		]);

		// A name is one line to tap: the radio button and the name are in its label.
		const choice = shell.dialog().querySelector('.clm-choice-card > label.clm-choice');
		assert.deepEqual([...choice.children].map((node) => node.tagName), ['INPUT', 'SPAN']);
		assert.equal(choice.textContent, 'Casey Newname');

		if (cleared) {
			assert.equal(dialogButton('Clear assignment').className, 'clm-app-button--danger');
			dialogButton('Clear assignment').click();
			assert.deepEqual(lines(), [`Clear: ${part}`, cleared]);
			assert.equal(dialogButton('Clear assignment').className, 'clm-app-button--danger');
			dialogButton('Close').click();
			(button === 0 ? row : row.nextElementSibling).querySelector('button').click();
			await waitFor(() => shell.dialog()?.querySelector('input[type="radio"]'), 'the names again');
		} else {
			assert.equal(dialogButton('Clear assignment'), undefined);
		}

		// The one button that goes on is the filled one, in both steps.
		assert.equal(dialogButton('Review change').className, 'clm-button clm-button--primary');
		shell.dialog().querySelector('.clm-choice').click();
		dialogButton('Review change').click();
		assert.deepEqual(lines(), [
			`Review: ${part}`,
			holder ? `Replace ${holder} with Casey Newname?` : 'Assign Casey Newname?',
		]);
		assert.equal(dialogButton('Save change').className, 'clm-button clm-button--primary');
	});
}

// The last duties of the brothers who can have a weekend or a support duty (plugin 0.1.351), as WordPress and Android say them.
for (const { kind, anchor, route, holder } of [
	{ kind: 'weekend', anchor: 'talk:talk-fixture-1:watchtower_reader', route: 'public-talks/talk-fixture-1/candidates', holder: 'Jamie Example' },
	{ kind: 'support', anchor: 'support:support-fixture-1:midweek support:support-fixture-1:weekend', route: 'support-roster/candidates', holder: 'Jordan Example' },
]) {
	test(`the names for a ${kind} duty say when each last had one, in the order of the server, and nothing of whoever has it`, async (t) => {
		const contract = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-recent-duties-v1.json', import.meta.url), 'utf8'))[kind];
		let candidates = contract.answer.candidates.map((candidate) => (candidate.id === contract.currentId ? { ...candidate, displayName: holder } : candidate));
		const shell = await mountShell(t, { routes: { [route]: () => json({ candidates }) } });
		await openScheduleTab(shell, 1);
		const open = async () => {
			shell.content.querySelector(`[data-clm-schedule-anchor="${anchor}"] button`).click();
			await waitFor(() => shell.dialog()?.querySelector('input[type="radio"]'), 'the names');
		};
		/** What a screen reader reads with a name, without what he does that Sunday. */
		const under = (id) => (shell.dialog().querySelector(`input[value="${id}"]`).getAttribute('aria-describedby') || '').split(' ').filter(Boolean)
			.map((note) => shell.document.getElementById(note).textContent).filter((note) => /duty|role/i.test(note));
		await open();
		assert.deepEqual([...shell.dialog().querySelectorAll('input[type="radio"]')].map((radio) => radio.value), candidates.map(({ id }) => id));
		for (const { id } of contract.answer.candidates) assert.deepEqual(under(id), contract.lines[id], id);
		assert.ok(shell.dialog().textContent.includes(contract.help));
		assert.equal(shell.dialog().textContent.includes('On the support roster this Sunday'), kind === 'weekend');
		[...shell.dialog().querySelectorAll('button')].find((node) => node.textContent === 'Close').click();

		// An older plugin sends none of it: nothing is said, and nothing explained.
		candidates = candidates.map(({ id, displayName, groupId = null }) => ({ id, displayName, groupId }));
		await open();
		for (const { id } of contract.answer.candidates) assert.deepEqual(under(id), [], id);
		assert.ok(!shell.dialog().textContent.includes('six months'));
	});
}

test('a support role is changed once for the week, from its one row', async (t) => {
	const shell = await mountShell(t, {
		routes: {
			'support-roster/candidates': () => json({
				candidates: [
					{ id: 'participant-support', displayName: 'Jordan Example' },
					{ id: 'participant-new', displayName: 'Casey Example' },
				],
			}),
			'support-roster/assignment-slots': () => json({ ok: true }),
		},
	});
	await openScheduleTab(shell, 1);
	const row = shell.content.querySelector('[data-clm-schedule-anchor^="support:support-fixture-1:"]');
	row.querySelector('button').click();
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	await waitFor(() => (dialog()?.querySelectorAll('input[type="radio"]').length ?? 0) === 2, 'the names');
	// The names come for the role in that week: the same people serve at both meetings.
	assert.deepEqual(shell.calls.requests, [{
		route: 'support-roster/candidates',
		method: 'GET',
		query: { weekId: 'week-fixture-1', role: 'hallAttendant' },
		body: null,
	}]);
	assert.equal(dialog().querySelector('h2').textContent, 'Replace: Welcome attendant');
	// Clear is back: the empty role stays listed, so it can be filled again.
	const clear = [...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Clear assignment');
	assert.ok(clear);
	assert.equal(clear.className, 'clm-app-button--danger');
	const casey = [...dialog().querySelectorAll('input[type="radio"]')].find((radio) => radio.value === 'participant-new');
	casey.click();
	[...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Review change').click();
	await waitFor(() => dialog()?.querySelector('h2')?.textContent === 'Review: Welcome attendant', 'the review');
	assert.ok(dialog().textContent.includes('Replace Jordan Example with Casey Example?'));
	[...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Save change').click();
	await waitFor(() => shell.messages.includes('Support change saved.'), 'the saved change');
	assert.deepEqual(shell.calls.requests.at(-1), {
		route: 'support-roster/assignment-slots',
		method: 'PUT',
		query: {},
		body: {
			meetingWeekId: 'week-fixture-1',
			role: 'hallAttendant',
			participantId: 'participant-new',
			expectedParticipantId: 'participant-support',
		},
	});
	// The schedule loads again to show who has it now.
	assert.equal(shell.calls.schedule, 2);
	assert.equal(dialog(), null);
});

test('a dialog covers the page behind it, and a tap outside it closes it only before a name is chosen', async (t) => {
	let answerSave = () => {};
	const shell = await mountShell(t, {
		routes: {
			'support-roster/candidates': () => json({
				candidates: [
					{ id: 'participant-support', displayName: 'Jordan Example' },
					{ id: 'participant-new', displayName: 'Casey Example' },
				],
			}),
			'support-roster/assignment-slots': () => new Promise((resolve) => {
				answerSave = () => resolve(json({ ok: true }));
			}),
		},
	});
	await openScheduleTab(shell, 1);
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	const backdrop = () => shell.document.querySelector('.clm-ops-dialog-overlay');
	// The page behind is kept from scrolling while a dialog is open.
	const pageLocked = () => shell.document.documentElement.classList.contains('clm-dialog-open');
	const dialogButton = (label) => [...dialog().querySelectorAll('button')].find((button) => button.textContent === label);
	const openNames = async () => {
		shell.content.querySelector('[data-clm-schedule-anchor^="support:support-fixture-1:"] button').click();
		await waitFor(() => (dialog()?.querySelectorAll('input[type="radio"]').length ?? 0) === 2, 'the names');
	};

	// The dialog sits in a backdrop that fills the screen, so a tap that misses the
	// dialog lands on the backdrop and never on a button of the page behind.
	assert.equal(pageLocked(), false);
	await openNames();
	assert.equal(dialog().parentElement, backdrop());
	assert.equal(shell.document.querySelectorAll('.clm-ops-dialog-overlay').length, 1);
	assert.equal(pageLocked(), true);
	// A tap inside the dialog is not a tap outside it.
	dialog().click();
	assert.ok(dialog());
	backdrop().click();
	assert.equal(dialog(), null);
	assert.equal(backdrop(), null);
	assert.equal(pageLocked(), false);

	// Once a name is chosen, a stray tap outside keeps the choice.
	await openNames();
	const casey = [...dialog().querySelectorAll('input[type="radio"]')].find((radio) => radio.value === 'participant-new');
	casey.click();
	backdrop().click();
	assert.ok(dialog());
	assert.equal(casey.checked, true);

	// Nor does it close while the change is being saved.
	dialogButton('Review change').click();
	await waitFor(() => dialog()?.querySelector('h2')?.textContent === 'Review: Welcome attendant', 'the review');
	assert.equal(shell.document.querySelectorAll('.clm-ops-dialog-overlay').length, 1);
	assert.equal(pageLocked(), true);
	dialogButton('Save change').click();
	await waitFor(() => shell.calls.requests.at(-1)?.method === 'PUT', 'the save to start');
	assert.equal(dialogButton('Close').disabled, true);
	backdrop().click();
	assert.ok(dialog());
	answerSave();
	await waitFor(() => shell.messages.includes('Support change saved.'), 'the saved change');
	assert.equal(dialog(), null);
	assert.equal(backdrop(), null);
	assert.equal(pageLocked(), false);

	// Opening another section takes the dialog with it.
	await openNames();
	assert.equal(pageLocked(), true);
	shell.openTab('Overview');
	assert.equal(dialog(), null);
	assert.equal(backdrop(), null);
	assert.equal(pageLocked(), false);
	await waitFor(() => shell.content.querySelector('.clm-hero') !== null, 'the Overview');
});

test('what goes wrong while a dialog is open is said inside the dialog, not behind it', async (t) => {
	const refused = 'The support roster is busy. Try again.';
	let saves = 0;
	const shell = await mountShell(t, {
		routes: {
			'support-roster/candidates': () => json({
				candidates: [
					{ id: 'participant-support', displayName: 'Jordan Example' },
					{ id: 'participant-new', displayName: 'Casey Example' },
				],
			}),
			'support-roster/assignment-slots': () => {
				saves += 1;
				return saves === 1 ? json({ code: 'internal_error', message: refused }, 500) : json({ ok: true });
			},
		},
	});
	await openScheduleTab(shell, 1);
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	const dialogButton = (label) => [...dialog().querySelectorAll('button')].find((button) => button.textContent === label);
	// The dialog's own message: an alert just above Close, hidden until something goes wrong.
	const problem = () => dialog().querySelector('[role="alert"]');
	shell.content.querySelector('[data-clm-schedule-anchor^="support:support-fixture-1:"] button').click();
	await waitFor(() => (dialog()?.querySelectorAll('input[type="radio"]').length ?? 0) === 2, 'the names');
	assert.equal(problem().hidden, true);
	assert.equal(problem().textContent, '');
	assert.equal(problem().nextElementSibling, dialogButton('Close'));

	// No name is chosen: the dialog stays open and says so itself, where it can be read.
	dialogButton('Review change').click();
	assert.equal(problem().hidden, false);
	assert.equal(problem().textContent, 'Select one name first.');
	assert.equal(problem().className, 'clm-app-notice clm-app-notice--error');
	// The focus goes to the message in the dialog, not to the page behind it.
	assert.equal(shell.focused(), problem());

	// The review is a new dialog, so the old message is gone.
	[...dialog().querySelectorAll('input[type="radio"]')].find((radio) => radio.value === 'participant-new').click();
	dialogButton('Review change').click();
	await waitFor(() => dialog()?.querySelector('h2')?.textContent === 'Review: Welcome attendant', 'the review');
	assert.equal(problem().hidden, true);

	// A save that fails leaves the review open, with the reason in it.
	dialogButton('Save change').click();
	await waitFor(() => problem()?.textContent === refused, 'the reason in the dialog');
	assert.equal(problem().hidden, false);
	assert.equal(dialog().querySelector('h2').textContent, 'Review: Welcome attendant');
	assert.equal(shell.focused(), problem());
	await waitFor(() => dialogButton('Close').disabled === false, 'the save to end');

	// Saving again works, and a closed dialog leaves no message behind it.
	dialogButton('Save change').click();
	await waitFor(() => shell.messages.includes('Support change saved.'), 'the saved change');
	assert.equal(dialog(), null);
	assert.equal(shell.document.querySelector('[role="alert"]'), null);
});

test('support changes follow the support roster, not the meeting schedule', async (t) => {
	const supportArchived = {
		canEdit: false,
		canClear: false,
		actionReasonCode: 'support_month_archived',
		actionReason: 'The support roster for this month is archived, so nobody can change it. To open it again, go to Support Roster in WordPress, choose View archived months, then Restore month.',
	};
	const scheduleArchived = {
		archived: true,
		readOnly: true,
		canEdit: false,
		canClear: false,
		actionReasonCode: 'schedule_month_archived',
	};
	// The schedule month is archived and the support month is open. Platform is held, but
	// WordPress's settings have since disabled it.
	const openSupport = scheduleWithOneMeetingRoles(scheduleArchived);
	openSupport.weeks[0].supportAssignments = openSupport.weeks[0].supportAssignments.map((row) => (
		row.role === 'platform' ? { ...row, roleEnabled: false } : row
	));
	// The plugin that serves this page always sends a policy; without one nothing changes.
	const withoutPolicy = scheduleWithOneMeetingRoles();
	delete withoutPolicy.weeks[0].supportPolicy;
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json([
			openSupport,
			// The support month is archived, and the schedule month is open.
			scheduleWithOneMeetingRoles({ supportPolicy: supportArchived }),
			withoutPolicy,
		][load - 1]),
	});
	await openScheduleTab(shell, 1);
	const rows = () => [...shell.content.querySelectorAll('[data-clm-schedule-anchor^="support:"]')];
	const buttons = () => rows().map((row) => row.querySelector('button')?.textContent ?? null);
	const supportHeading = () => [...shell.content.querySelectorAll('h3')].find((node) => node.textContent === 'Support team');
	const lockedHint = 'An archived month is locked until it is restored in WordPress, under View archived months.';
	const archivedMeetings = 'This schedule is archived. Restore it in WordPress before making changes.';

	// The meetings can't change and say why; the support roles still can, and the team says nothing.
	// The disabled role takes no new name, so its holder can only be cleared.
	assert.deepEqual([...shell.content.querySelectorAll('.clm-schedule-locked')].map((panel) => [...panel.children].map((line) => line.textContent)), [['January 2030 is locked', archivedMeetings]]);
	assert.ok(shell.content.querySelector('.clm-schedule-edit-bar').textContent.includes(lockedHint));
	assert.deepEqual(buttons(), ['Change welcome attendant', 'Change sound', 'Clear platform']);
	assert.equal(supportHeading().nextElementSibling.nextElementSibling, rows()[0]);
	const clearPlatform = rows()[2].querySelector('button');
	assert.equal(clearPlatform.className, 'clm-app-button--danger');
	assert.equal(clearPlatform.getAttribute('aria-label'), `Clear platform for the week of ${siteDate('2030-01-08')}`);
	assert.equal(rows()[0].querySelector('button').getAttribute('aria-label'), `Change welcome attendant for the week of ${siteDate('2030-01-08')}`);

	// The support month is archived: its meetings can still change, its team can't, and says why.
	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 2 && shell.content.textContent.includes(supportArchived.actionReason), 'the archived support month');
	assert.deepEqual(buttons(), [null, null, null]);
	const panel = supportHeading().nextElementSibling.nextElementSibling;
	assert.equal(panel.className, 'clm-schedule-locked');
	assert.deepEqual([...panel.children].map((line) => line.textContent), ['January 2030 is locked', supportArchived.actionReason]);
	assert.ok(shell.content.querySelectorAll('[data-clm-schedule-anchor^="meeting:"] button').length > 0);

	// Without a support policy, nothing can be changed, whatever the meeting week says.
	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 3 && !shell.content.textContent.includes(supportArchived.actionReason), 'no policy');
	assert.deepEqual(buttons(), [null, null, null]);
	assert.equal(shell.content.querySelector('.clm-schedule-locked'), null);
	assert.ok(!shell.content.querySelector('.clm-schedule-edit-bar').textContent.includes(lockedHint));
});

test('a service duty in an archived month says that it is locked, and only in Edit mode', async (t) => {
	const locked = 'Locked: January 2030 is archived on the Service Schedule page.';
	const actionReason = 'The service schedule for this month is archived, so nobody can change it.';
	const schedule = scheduleWithOneMeetingRoles();
	assert.ok(schedule.serviceAssignments.length > 0);
	schedule.serviceAssignments = schedule.serviceAssignments.map((duty) => ({
		// A Saturday in February whose week began in January, so it belongs to January's schedule.
		...duty, kind: 'cart_group', date: '2030-02-02', ownerMonth: '2030-01', ownerArchived: true, readOnly: true, canEdit: false, canClear: false, actionReasonCode: 'service_schedule_month_archived', actionReason
	}));
	const shell = await mountShell(t, { scheduleAnswer: () => json(schedule) });
	await openScheduleTab(shell, 1, { editMode: false });
	shell.content.querySelector('[data-clm-schedule-week="all"]').click();
	const cards = () => [...shell.content.querySelectorAll('[data-clm-schedule-anchor^="service:"]')];
	const hint = () => shell.content.querySelector('.clm-schedule-edit-bar').textContent.includes('An archived month is locked until it is restored in WordPress, under View archived months.');
	assert.ok(cards().length > 0);
	assert.ok(cards().every((card) => !card.textContent.includes('Locked')));
	assert.equal(hint(), false);
	await openScheduleTab(shell, 1);
	assert.ok(cards().every((card) => card.textContent.includes(locked) && !card.querySelector('button')));
	assert.ok(!shell.content.textContent.includes(actionReason), 'how to restore it stands once, under the switch');
	assert.equal(hint(), true);
});

test('a cancelled week\'s support role is cleared from its one row, with no names to choose', async (t) => {
	const shell = await mountShell(t, {
		scheduleAnswer: () => json(scheduleWithOneMeetingRoles({ cancelled: true, canEdit: false, supportPolicy: CANCELLED_SUPPORT })),
		routes: { 'support-roster/assignment-slots': () => json({ ok: true }) },
	});
	await openScheduleTab(shell, 1);
	const row = shell.content.querySelector('[data-clm-schedule-anchor^="support:support-sound:"]');
	const clear = row.querySelector('button');
	assert.equal(clear.textContent, 'Clear sound');
	// Each week's button, and its confirmation, name the week, so two cancelled weeks can't be confused.
	assert.equal(clear.getAttribute('aria-label'), `Clear sound for the week of ${siteDate('2030-01-08')}`);
	assert.equal(clear.className, 'clm-app-button--danger');
	clear.click();
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	await waitFor(() => dialog()?.querySelector('h2')?.textContent === 'Clear: Sound', 'the confirmation');
	// Nobody new can be given the role this week, so no names are asked for.
	assert.deepEqual(shell.calls.requests, []);
	assert.ok(dialog().textContent.includes(`Sam Sound will be removed for the week of ${siteDate('2030-01-08')}.`));
	[...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Clear assignment').click();
	await waitFor(() => shell.messages.includes('Support assignment cleared.'), 'the cleared role');
	assert.deepEqual(shell.calls.requests, [{
		route: 'support-roster/assignment-slots',
		method: 'PUT',
		query: {},
		body: {
			meetingWeekId: 'week-fixture-1',
			role: 'sound',
			participantId: null,
			expectedParticipantId: 'participant-sound',
		},
	}]);
	// The schedule loads again to show the empty role.
	assert.equal(shell.calls.schedule, 2);
	assert.equal(dialog(), null);
});

/** One held role, two enabled roles nobody holds, and one disabled role nobody holds. */
const CONFIGURED_SUPPORT_ROLES = {
	hallAttendant: { label: 'Welcome attendant', enabled: true, meetingScope: 'both' },
	sound: { label: 'Sound', enabled: true, meetingScope: 'midweek' },
	platform: { label: 'Platform', enabled: false, meetingScope: 'weekend' },
	parking: { label: 'Parking attendant', enabled: true, meetingScope: 'both' },
};

function scheduleWithConfiguredRoles(changes = {}) {
	return {
		...schedule,
		supportRoles: CONFIGURED_SUPPORT_ROLES,
		weeks: [{ ...schedule.weeks[0], ...changes }],
	};
}

const supportLines = (shell) => {
	const heading = [...shell.content.querySelectorAll('h3')].find((node) => node.textContent === 'Support team');
	if (!heading) return [];
	const lines = [];
	for (let node = heading.nextElementSibling; node && node.tagName !== 'H3'; node = node.nextElementSibling) {
		if (node.tagName === 'DIV') lines.push(node);
	}
	return lines;
};

test('an archived support month is named only where a role could be filled', async (t) => {
	const archived = {
		supportAssignments: [],
		supportPolicy: { canEdit: false, canClear: false, actionReasonCode: 'support_month_archived', actionReason: 'The support roster for this month is archived.' },
	};
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json([
			scheduleWithConfiguredRoles(),
			scheduleWithConfiguredRoles(archived),
			// No meeting is held, so nobody could serve in an open month either.
			scheduleWithConfiguredRoles({ ...archived, cancelled: true, canEdit: false }),
			// This congregation has switched every role off.
			{ ...scheduleWithConfiguredRoles(archived), supportRoles: {} },
		][load - 1]),
	});
	await openScheduleTab(shell, 1);
	const shown = () => ({
		panels: shell.content.querySelectorAll('.clm-schedule-locked').length,
		hint: shell.content.querySelector('.clm-schedule-edit-bar').textContent.includes('An archived month is locked'),
	});
	assert.deepEqual(shown(), { panels: 0, hint: false });
	for (const [load, panels] of [[2, 1], [3, 0], [4, 0]]) {
		await shell.refresh();
		await waitFor(() => shell.calls.schedule === load && shown().panels === panels, `load ${load}`);
		assert.deepEqual(shown(), { panels, hint: panels > 0 });
	}
});

test('an editor can assign a support role nobody holds, and then clear one someone does', async (t) => {
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json([
			scheduleWithConfiguredRoles(),
			// Nobody holds a role: the section stays, with only the roles that can be filled.
			scheduleWithConfiguredRoles({ supportAssignments: [] }),
			// The support month is archived, so an empty role is not offered.
			scheduleWithConfiguredRoles({
				supportAssignments: [],
				supportPolicy: {
					canEdit: false,
					canClear: false,
					actionReasonCode: 'support_month_archived',
					actionReason: 'The support roster for this month is archived, so nobody can change it. To open it again, go to Support Roster in WordPress, choose View archived months, then Restore month.',
				},
			}),
			// A cancelled week still lists only the roles someone holds.
			scheduleWithConfiguredRoles({ cancelled: true, canEdit: false, supportPolicy: CANCELLED_SUPPORT }),
		][load - 1]),
		routes: {
			'support-roster/candidates': () => json({
				candidates: [{ id: 'participant-new', displayName: 'Casey Example' }],
			}),
			'support-roster/assignment-slots': () => json({ ok: true }),
		},
	});
	await openScheduleTab(shell, 1);
	const lines = () => supportLines(shell);
	// Held roles first, then each enabled role nobody holds, in the congregation's order.
	// The disabled role never appears: it cannot be filled.
	assert.deepEqual(lines().map((line) => line.querySelector('p').textContent), [
		'Welcome attendant: Jordan Example',
		'Sound: Unassigned',
		'Parking attendant: Unassigned',
	]);
	assert.equal(lines()[1].querySelector('.clm-help')?.textContent, 'Thursday meeting only');
	assert.equal(lines()[2].querySelector('.clm-help'), null);
	assert.deepEqual(lines().map((line) => line.querySelector('button')?.textContent), [
		'Change welcome attendant',
		'Assign sound',
		'Assign parking attendant',
	]);
	assert.equal(
		lines()[1].querySelector('button').getAttribute('aria-label'),
		`Assign sound for the week of ${siteDate('2030-01-08')}`
	);
	// An empty role has no duty id, so the Overview cannot open at it.
	assert.equal(lines()[1].dataset.clmScheduleAnchor, undefined);
	assert.deepEqual(anchorsOf(lines()[0]), ['support:support-fixture-1:midweek', 'support:support-fixture-1:weekend']);

	lines()[1].querySelector('button').click();
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	await waitFor(() => dialog()?.querySelector('h2')?.textContent === 'Choose: Sound', 'the names');
	assert.ok(dialog().textContent.includes('Currently assigned: Nobody yet'));
	assert.equal([...dialog().querySelectorAll('button')].some((button) => button.textContent.startsWith('Clear')), false);
	assert.deepEqual(shell.calls.requests, [{
		route: 'support-roster/candidates',
		method: 'GET',
		query: { weekId: 'week-fixture-1', role: 'sound' },
		body: null,
	}]);
	[...dialog().querySelectorAll('input[type="radio"]')].find((radio) => radio.value === 'participant-new').click();
	[...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Review change').click();
	await waitFor(() => dialog()?.textContent.includes('Assign Casey Example?'), 'the review');
	[...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Save change').click();
	await waitFor(() => shell.messages.includes('Support assignment saved.'), 'the saved assignment');
	assert.deepEqual(shell.calls.requests.at(-1), {
		route: 'support-roster/assignment-slots',
		method: 'PUT',
		query: {},
		body: {
			meetingWeekId: 'week-fixture-1',
			role: 'sound',
			participantId: 'participant-new',
			expectedParticipantId: null,
		},
	});

	// Saving reloads the schedule. With nobody holding a role, the team is still there.
	assert.equal(shell.calls.schedule, 2);
	assert.equal([...shell.content.querySelectorAll('h3')].filter((node) => node.textContent === 'Support team').length, 1);
	assert.deepEqual(lines().map((line) => line.querySelector('p').textContent), [
		'Welcome attendant: Unassigned',
		'Sound: Unassigned',
		'Parking attendant: Unassigned',
	]);
	assert.deepEqual(lines().map((line) => line.querySelector('button')?.textContent), [
		'Assign welcome attendant',
		'Assign sound',
		'Assign parking attendant',
	]);

	// An archived support month lists no empty roles, and says why.
	await shell.refresh();
	await waitFor(
		() => shell.calls.schedule === 3 && !shell.content.textContent.includes('Unassigned'),
		'the archived support month'
	);
	const lockedTeam = [...shell.content.querySelectorAll('h3')].find((node) => node.textContent === 'Support team').nextElementSibling;
	assert.equal(lockedTeam.className, 'clm-schedule-locked');
	assert.equal(lockedTeam.firstElementChild.textContent, 'January 2030 is locked');
	assert.deepEqual(lines(), [lockedTeam], 'nothing else is under the heading');

	// A cancelled week lists the role someone holds, and not the ones nobody does.
	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 4 && shell.content.textContent.includes('Meetings cancelled'), 'the cancelled week');
	assert.deepEqual(lines().map((line) => line.querySelector('p').textContent), ['Welcome attendant: Jordan Example']);
	assert.equal(lines()[0].querySelector('button')?.textContent, 'Clear welcome attendant');
});

test('with one meeting cancelled, a role is offered only for the meeting that is held', async (t) => {
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json([
			scheduleWithConfiguredRoles({ midweekCancelled: true }),
			scheduleWithConfiguredRoles({ weekendCancelled: true }),
		][load - 1]),
	});
	await openScheduleTab(shell, 1);
	const lines = () => supportLines(shell).map((line) => [line.querySelector('p').textContent, line.querySelector('button')?.textContent]);
	// Sound serves at the midweek meeting only, so nobody can be given it this week.
	assert.deepEqual(lines(), [
		['Welcome attendant: Jordan Example', 'Change welcome attendant'],
		['Parking attendant: Unassigned', 'Assign parking attendant'],
	]);
	assert.match(shell.content.textContent, /Midweek meeting cancelled/);
	assert.match(shell.content.textContent, /Meeting date: /);

	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 2 && shell.content.textContent.includes('Weekend meeting cancelled'), 'the week without a weekend meeting');
	assert.deepEqual(lines().map(([, action]) => action), ['Change welcome attendant', 'Assign sound', 'Assign parking attendant']);
	assert.match(shell.content.textContent, /No weekend meeting this week\./);
	assert.doesNotMatch(shell.content.textContent, /Midweek meeting cancelled/);
});

test('a talk whose weekend meeting is cancelled stays in the list of who manages talks, marked, without an offer', async (t) => {
	const hosting = overviewItem('talk:talk-fixture-1:chairman', 'public_talk', '2030-01-12', 'A Hope for the Future', 'chairman', 'Chairman');
	hosting.status = 'cancelled';
	const cancelled = (publicTalks) => {
		const [week] = structuredClone(schedule.weeks);
		return { ...schedule, weeks: [{ ...week, circuitVisit: false, weekendCancelled: true }], publicTalks };
	};
	const talk = {
		...schedule.publicTalks[0],
		isLocal: false,
		speakerName: 'Vic Visitor',
		speakerParticipantId: null,
		weekendCancelled: true,
		hospitality: { canOffer: false, arranged: false, mine: false, hostName: null },
	};
	const shell = await mountShell(t, {
		routes: { assignments: () => json({ ...OVERVIEW, overview: { ...OVERVIEW.overview, items: [hosting] } }) },
		// Then as a device sees it that does not manage talks: WordPress leaves the talk out.
		scheduleAnswer: (load) => json(cancelled(load === 1 ? [talk] : [])),
	});
	await openScheduleTab(shell, 1);
	const card = [...shell.content.querySelectorAll('section')].find((node) => node.textContent.includes('A Hope for the Future'));
	assert.match(card.textContent, /Weekend meeting cancelled/);
	assert.doesNotMatch(card.textContent, /hospitality/i);
	assert.ok([...card.querySelectorAll('button')].some((button) => button.textContent === 'Change chairman'));

	await shell.openOverview();
	shell.seeSchedule(hosting).click();
	await waitFor(() => shell.highlighted().length === 1, 'the week that says so');
	assert.match(shell.highlighted()[0].textContent, /No weekend meeting this week\./);
	assert.equal(shell.content.querySelector('.clm-schedule-missing'), null);
});

test('a cancelled meeting\'s programme is listed only while somebody is assigned in it', async (t) => {
	const cancelled = (keepNames) => {
		const [week] = structuredClone(schedule.weeks);
		if (!keepNames) {
			for (const part of week.parts) {
				part.assignments = [];
				for (const slot of part.assignmentSlots) slot.assignment = null;
			}
		}
		return { ...schedule, weeks: [{ ...week, cancelled: true, midweekCancelled: true, weekendCancelled: true }] };
	};
	const shell = await mountShell(t, { scheduleAnswer: (load) => json(cancelled(load === 1)) });
	await openScheduleTab(shell, 1);
	assert.match(shell.content.textContent, /Midweek and weekend meetings cancelled/);
	assert.match(shell.content.textContent, /What Would You Say\?/);
	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 2 && !shell.content.textContent.includes('What Would You Say?'), 'the empty programme');
	assert.doesNotMatch(shell.content.textContent, /No one is assigned|Bible reading:/);
});

test('clearing from an open week\'s change dialog names the week and leaves the role empty', async (t) => {
	const shell = await mountShell(t, {
		routes: {
			'support-roster/candidates': () => json({
				candidates: [{ id: 'participant-new', displayName: 'Casey Example' }],
			}),
			'support-roster/assignment-slots': () => json({ ok: true }),
		},
	});
	await openScheduleTab(shell, 1);
	shell.content.querySelector('[data-clm-schedule-anchor^="support:support-fixture-1:"] button').click();
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	await waitFor(() => dialog()?.querySelector('h2')?.textContent === 'Replace: Welcome attendant', 'the names');
	[...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Clear assignment').click();
	await waitFor(() => dialog()?.querySelector('h2')?.textContent === 'Clear: Welcome attendant', 'the confirmation');
	assert.ok(dialog().textContent.includes(
		`Jordan Example will be removed for the week of ${siteDate('2030-01-08')}.`
	));
	[...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Clear assignment').click();
	await waitFor(() => shell.messages.includes('Support assignment cleared.'), 'the cleared role');
	assert.deepEqual(shell.calls.requests.at(-1), {
		route: 'support-roster/assignment-slots',
		method: 'PUT',
		query: {},
		body: {
			meetingWeekId: 'week-fixture-1',
			role: 'hallAttendant',
			participantId: null,
			expectedParticipantId: 'participant-support',
		},
	});
});

test('a device that cannot change support is not offered roles nobody holds', async (t) => {
	const shell = await mountShell(t, {
		scopes: ['schedule:read', 'assignments:self'],
		scheduleAnswer: () => json(scheduleWithConfiguredRoles()),
	});
	shell.openTab('Schedule');
	await waitFor(
		() => shell.calls.schedule === 1 && shell.content.textContent.includes('Welcome attendant: Jordan Example'),
		'the schedule'
	);
	assert.equal(shell.content.textContent.includes('Unassigned'), false);
	assert.equal(shell.content.textContent.includes('Platform'), false);
	const lines = supportLines(shell);
	assert.deepEqual(lines.map((line) => line.querySelector('p').textContent), ['Welcome attendant: Jordan Example']);
	assert.equal(lines[0].querySelector('button'), null);
});

// The Overview items of the field service meetings and shepherding contracts, moved into
// this Overview's weeks (today is 7 January 2030). The weekly meeting, the one-off with its
// Zoom link, and the cancelled date.
const meetingsContract = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-field-service-meetings-v1.json', import.meta.url),
	'utf8'
));
const shepherdingContract = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-shepherding-v1.json', import.meta.url),
	'utf8'
));
const [weeklyMeeting, cancelledMeeting] = meetingsContract.assignments.fieldServiceMeetings;
const oneOffMeeting = Object.fromEntries(Object.keys(weeklyMeeting).map((key) => [
	key,
	meetingsContract.bundle.meetings.find((meeting) => meeting.key === 'fsm-one-1')[key],
]));
const OVERVIEW_WITH_EXTRAS = {
	...OVERVIEW,
	fieldServiceMeetings: [
		{ ...weeklyMeeting, date: '2030-01-12' },
		{ ...oneOffMeeting, date: '2030-01-15' },
		{ ...cancelledMeeting, date: '2030-01-19' },
		// Malformed: left out on its own.
		{ ...weeklyMeeting, key: 'fsm-bad|2030-01-13', date: '2030-01-13', startTime: '8:30' },
	],
	shepherdingVisits: shepherdingContract.assignments.shepherdingVisits.map((visit) => ({ ...visit, visitDate: visit.visitDate === null ? null : '2030-01-09' })),
};

test('"Your own week" lists the linked person\'s field service meetings and shepherding visits by their day', async (t) => {
	const shell = await mountShell(t, { routes: { assignments: () => json(OVERVIEW_WITH_EXTRAS) } });
	assert.deepEqual(headingsOf(shell), ['Needs you', 'This week\u2019s meetings', 'Your own week']);
	const rows = shell.ownRows();
	const line = (row) => [...row.querySelectorAll('.clm-row-title, .clm-row-line, .clm-row-flag')].map((node) => node.textContent);
	const ofKind = (kind) => rows.filter((row) => row.dataset.clmOverviewControl.startsWith(`own:${kind}:`));
	assert.equal(rows.length, ITEMS.length + 5, 'the malformed meeting is left out on its own');
	assert.deepEqual(ofKind('meeting').map((row) => line(row)[0]), Array(3).fill('Field service meeting'));
	assert.equal(line(ofKind('meeting')[2]).at(-1), 'Cancelled');
	// One visit is on the 9th; the other has no day yet and comes last.
	assert.deepEqual(ofKind('visit').map((row) => line(row)[0]), ['Visit to Dora Publisher', 'Visit to Dora Publisher and Sam Publisher']);
	assert.ok(line(rows.at(-1))[1].startsWith('No date yet'));

	const opened = (row) => {
		row.click();
		return shell.dialog();
	};
	const [weekly, oneOff, cancelled] = ofKind('meeting').map((row) => row.dataset.clmOverviewControl);
	const again = (key) => shell.content.querySelector(`[data-clm-overview-control="${key}"]`);
	assert.ok(opened(again(weekly)).textContent.includes('Conductor: Alan Elder'));
	assert.ok(shell.dialog().textContent.includes('Kingdom Hall'));
	assert.ok(shell.dialog().textContent.includes('Use the back entrance'));
	const link = opened(again(oneOff)).querySelector('a');
	assert.equal(link.getAttribute('href'), 'https://zoom.example/j/123');
	assert.equal(link.rel, 'noopener noreferrer');
	assert.equal(opened(again(cancelled)).querySelector('.clm-assignment-status').textContent, 'Cancelled');
	assert.equal(shell.dialog().textContent.includes('Alan Elder'), false);
	assert.equal(opened(ofKind('visit')[1]).querySelector('h2').textContent, 'Visit to Dora Publisher and Sam Publisher');
	assert.equal(shell.dialog().querySelector('.clm-assignment-role').textContent, 'With Ben Servant');
	// Only the schedule's own assignments open the schedule.
	assert.deepEqual([...shell.dialog().querySelectorAll('button')].map((button) => button.textContent), ['Close']);
});

// A brother's away talks at other congregations (GET /assignments since plugin 0.1.208).
const awayTalkFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-away-talk-assignments-v1.json', import.meta.url),
	'utf8'
));

test('an away public talk is an "Away public talk", with no "See schedule"', async (t) => {
	const items = awayTalkFixture.response.overview.items;
	const shell = await mountShell(t, { routes: { assignments: () => json(awayTalkFixture.response) } });
	assert.deepEqual(shell.ownRows().map((row) => row.querySelector('.clm-row-title').textContent), items.map((entry) => entry.title));
	for (const entry of items) {
		shell.ownRow(entry).click();
		assert.equal(shell.dialog().querySelector('.clm-assignment-category').textContent, awayTalkFixture.limits.categoryLabel);
		assert.equal(shell.dialog().querySelector('.clm-assignment-role').textContent, entry.roleLabel);
		// The talk is at another congregation, so it is on no schedule row here.
		assert.deepEqual([...shell.dialog().querySelectorAll('button')].map((button) => button.textContent), ['Close']);
	}
});

test('"Your own week" has only the assignments when an older server sends nothing else', async (t) => {
	const shell = await mountShell(t);
	assert.deepEqual(headingsOf(shell), ['Needs you', 'This week\u2019s meetings', 'Your own week']);
	assert.deepEqual(shell.ownRows().map((row) => row.dataset.clmOverviewControl), ITEMS.map((entry) => `own:part:${entry.id}`));
});

/*
 * The browser keeps the ./core a page loaded at the start for as long as the page is open, and
 * loads this shell only once the connection turns out to be an administrator one. So a page
 * opened before an update links the new shell against the core it already holds: the one of
 * plugin 0.1.202, the live release this one replaces. These are that core's exports. The shell
 * may import only these by name; anything newer it reads from the core's namespace and does
 * without when it is missing. Move this list forward only once a newer release is live.
 */
const CORE_EXPORTS_0_1_202 = new Set([
	'CIRCUIT_OVERSEER_NAME_LIMIT', 'HALL_DUTIES', 'HALL_PATTERN_MAX', 'MAX_TERRITORY_MAP_CARD_BYTES',
	'MAX_TERRITORY_RECORD_PDF_BYTES', 'NO_OFFER_AFTER_WITHDRAW_TEXT', 'OWN_GROUP_HOSPITALITY_TEXT', 'bytesToHex',
	'canonicalJson', 'decodeBase64url', 'deliverPdf', 'deviceIsoDate', 'encodeBase64', 'encodeBase64url',
	'enrollmentClaimDecision', 'hallDutyChoice', 'hallDutyOptions', 'hallDutyRequestValue', 'hallFillRequest',
	'hasScope', 'hospitalityGroupsText', 'isDefinitivePairingRejection', 'isJpegBytes', 'isPdfBytes',
	'isS13FileName', 'isTerritoryOnlyDevice', 'isValidIsoDate', 'issuableCardsForGroup', 'matchesConnectedDevice',
	'matchesConnectionRecoveryCandidate', 'normalizePairingCode', 'ownHallDutiesThisWeek', 'ownsConnectedRecord',
	'ownsEnrollmentJournal', 'ownsRefreshJournal', 'parseAssignmentOverview', 'parseCongregationMessages',
	'parseHallDuties', 'parseNextPublicTalk', 'parsePublicTalkHospitality', 'parseSupportCopy',
	'parseTerritoryAssignmentResponse', 'parseTerritoryCard', 'parseTerritoryPortfolio',
	'parseTerritoryRequestResponse', 'parseTerritoryRequests', 'parseTerritoryServantState',
	'participantPairRequestBody', 'participantWebErrorMessage', 'rawP256SignatureToDer', 'refreshFailureSettlement',
	's13FileName', 'settleRefreshFailure', 'shiftIsoDate', 'shortSiteDate', 'siteDateFromUtc',
	'territoryApproveBlocker', 'territoryApproveBody', 'territoryHolderText', 'territoryIssueBody',
	'territoryRecordQuery', 'territoryReturnBody', 'validEnrollmentJournal', 'validateAdminProfile',
	'validateAdminSession', 'validateDisconnectConfirmation', 'validateProfile', 'validateRotatedSession',
	'validateSession', 'withoutInvisibleMarks', 'withoutRefreshJournal',
]);

/** Today's core with only plugin 0.1.202's exports: what such a page still holds, as far as linking goes. */
async function coreOfPlugin0_1_202() {
	const today = await readFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8');
	return today.replace(
		/^export ((?:async )?(?:function|const|let|class) ([A-Za-z0-9_$]+))/gm,
		(whole, declaration, name) => (CORE_EXPORTS_0_1_202.has(name) ? whole : declaration)
	);
}

test('the shell imports by name only what plugin 0.1.202\'s core exported', async (t) => {
	const shell = await readFile(new URL('../assets/admin-web-app.mjs', import.meta.url), 'utf8');
	const named = [...shell.matchAll(/^import \{([^}]*)\} from "\.\/core";/gm)]
		.flatMap((match) => match[1].split(','))
		.map((entry) => entry.trim().split(/\s+as\s+/)[0])
		.filter((name) => name !== '');
	assert.ok(named.includes('validateAdminSession'), 'the named import list was found');
	assert.deepEqual(named.filter((name) => !CORE_EXPORTS_0_1_202.has(name)), []);
	// No other static import from ./core but the namespace one.
	assert.deepEqual(
		[...shell.matchAll(/^import ([^;]*?) from "\.\/core";/gms)].map((match) => match[1].startsWith('{') ? '{…}' : match[1]),
		['{…}', '* as coreNamespace']
	);

	// The stand-in for that core exports exactly what it did, so the next test means something.
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-web-older-core-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		writeFile(join(directory, 'core.mjs'), await coreOfPlugin0_1_202(), 'utf8'),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const older = await import(pathToFileURL(join(directory, 'core.mjs')).href);
	assert.deepEqual(Object.keys(older).sort(), [...CORE_EXPORTS_0_1_202].sort());
});

test('a page opened before the update still opens the shell on its older core, without the newer parts', async (t) => {
	const me = 'participant-chairman';
	const week = schedule.weeks[0];
	const heldByMe = {
		...schedule,
		weeks: [{
			...week,
			supportAssignments: week.supportAssignments.map((row) => (row.id === 'support-fixture-1' ? { ...row, participantId: me } : row)),
		}],
	};
	const shell = await mountShell(t, {
		coreSource: await coreOfPlugin0_1_202(),
		routes: { assignments: () => json(OVERVIEW_WITH_EXTRAS), 'hall-duties': () => json(hallPlan()) },
		scheduleAnswer: () => json(heldByMe),
	});
	// The Overview loads as plain cards; its rows, meetings and visits wait for the newer core.
	assert.deepEqual(headingsOf(shell), ['Needs you', 'Your own week']);
	assert.equal(shell.content.querySelectorAll('article button').length, ITEMS.length);
	assert.ok(shell.content.querySelector('.clm-glance-card').textContent.includes('\u2019s meeting is ') === false, 'no words the older core cannot give');
	// So does the group's hall cleaning, whose plan is then not even asked for.
	await shell.settled();
	assert.equal(shell.calls.requests.filter((request) => request.route === 'hall-duties').length, 0);
	// The schedule works too, only without the "You" chip.
	await openScheduleTab(shell, 1);
	assert.equal(shell.content.querySelectorAll('.clm-schedule-own').length, 0);
	assert.equal(shell.content.querySelectorAll('.clm-schedule-you-chip').length, 0);
	assert.ok(shell.content.textContent.includes('What Would You Say?'));
});

/* ---------------- The group's hall cleaning ---------------- */

const HALL_GROUP = { groupId: 1, shared: false, label: 'Group 1', congregationId: null };
const OTHER_GROUP = { groupId: 2, shared: false, label: 'Group 2', congregationId: null };

/** GET hall-duties for a device whose publisher is in group 1: nothing this week, the cleaning next week. */
function hallPlan(overrides = {}) {
	return {
		canEdit: false,
		ownGroupId: 1,
		thisWeek: '2030-01-07',
		from: '2030-01-07',
		sharedCongregation: 'Another congregation (update the app)',
		congregations: [],
		groups: [{ id: 1, label: 'Group 1' }, { id: 2, label: 'Group 2' }],
		weeks: [
			{ weekStart: '2030-01-07', cleaning: OTHER_GROUP, gardening: null },
			{ weekStart: '2030-01-14', cleaning: HALL_GROUP, gardening: OTHER_GROUP },
		],
		...overrides,
	};
}

const headingsOf = (shell) => [...shell.content.querySelectorAll('h2')].map((heading) => heading.textContent);
const hallRow = (shell) => shell.ownRows().find((row) => row.dataset.clmOverviewControl.startsWith('own:hallDuty:')) ?? null;
const hallText = (shell) => {
	const row = hallRow(shell);
	return row && [row.querySelector('.clm-row-title').textContent, row.querySelector('.clm-row-line').textContent];
};

test('an administrator\'s Overview says when their own group cleans the hall, this week or next', async (t) => {
	let plan = hallPlan();
	const shell = await mountShell(t, { routes: { 'hall-duties': () => json(plan) } });
	assert.deepEqual(hallText(shell), ['Hall cleaning', 'Your group, next week']);
	hallRow(shell).click();
	assert.equal(shell.dialog().querySelector('h2').textContent, 'Hall cleaning');
	assert.deepEqual(
		[...shell.dialog().querySelectorAll('.clm-coming-up-facts p')].map((node) => node.textContent),
		['14\u201320 January 2030', 'Your group cleans the hall next week.']
	);
	// The plan as the server sends it, from this week on.
	assert.deepEqual(shell.calls.requests.map(({ route, method, query }) => ({ route, method, query })), [{ route: 'hall-duties', method: 'GET', query: {} }]);

	// Read again with the Overview, so a change of plan shows, and a duty no longer theirs goes.
	plan = hallPlan({ weeks: [{ weekStart: '2030-01-07', cleaning: OTHER_GROUP, gardening: HALL_GROUP }] });
	await shell.refresh();
	await waitFor(() => hallText(shell)?.[0] === 'Gardening', 'the changed plan');
	assert.deepEqual(hallText(shell), ['Gardening', 'Your group, this week']);
	plan = hallPlan({ ownGroupId: null });
	await shell.refresh();
	await waitFor(() => hallText(shell) === null, 'no duty of theirs');
});

test('an administrator\'s Overview left open since the week before says this week once the week has come', async (t) => {
	const shell = await mountShell(t, { routes: { 'hall-duties': () => json(hallPlan()) } });
	const doc = shell.content.ownerDocument;
	Object.defineProperty(doc, 'visibilityState', { configurable: true, get: () => 'visible' });
	const actualNow = Date.now;
	const comeBackAt = (utc) => {
		Date.now = () => Date.parse(utc);
		try {
			doc.dispatchEvent(new doc.defaultView.Event('visibilitychange'));
		} finally {
			Date.now = actualNow;
		}
	};
	const sent = shell.calls.requests.length;
	comeBackAt('2030-01-13T21:59:00Z');
	assert.deepEqual(hallText(shell), ['Hall cleaning', 'Your group, next week']);
	comeBackAt('2030-01-13T22:00:00Z');
	assert.deepEqual(hallText(shell), ['Hall cleaning', 'Your group, this week']);
	comeBackAt('2030-01-21T06:00:00Z');
	assert.equal(hallText(shell), null);
	await shell.settled();
	assert.equal(shell.calls.requests.length, sent, 'nothing is read again for it');
});

test('an administrator\'s Overview shows without waiting for the hall cleaning plan, or without it', async (t) => {
	let answer = null;
	const shell = await mountShell(t, { settle: false, routes: { 'hall-duties': () => new Promise((resolve) => { answer = resolve; }) } });
	// Drawn in full, and its buttons work, while the plan is still on its way.
	await waitFor(() => answer !== null, 'the plan to be asked for');
	assert.deepEqual(headingsOf(shell), ['Needs you', 'This week\u2019s meetings', 'Your own week']);
	assert.equal(shell.ownRows().length, ITEMS.length);
	assert.equal(shell.ownRows().some((row) => row.disabled), false);
	answer(json({ code: 'clm_unavailable', message: 'Not now.' }, 503));
	await shell.settled();
	assert.equal(shell.ownRows().length, ITEMS.length);
	assert.equal(shell.content.textContent.includes('Not now.'), false, 'an extra that failed says nothing');

	// An answer to an older request never replaces a newer one's.
	await shell.refresh();
	await waitFor(() => shell.calls.requests.length === 2, 'the plan asked for again');
	const older = answer;
	await shell.refresh();
	await waitFor(() => shell.calls.requests.length === 3, 'the plan asked for a third time');
	answer(json(hallPlan()));
	await waitFor(() => hallText(shell) !== null, 'the hall cleaning');
	older(json(hallPlan({ ownGroupId: null })));
	await shell.settled();
	assert.deepEqual(hallText(shell), ['Hall cleaning', 'Your group, next week']);
});

/* ---------------- "See all" in "Your own week" ---------------- */

// Named after the Later section it replaced, so what a device chose there still holds.
const OWN_WEEK_KEY = 'clm-app-overview-later-open';

// The parts from the weekend on are two weeks later: an own part of this week shows at once, wherever it stands.
const SPREAD_ITEMS = ITEMS.map((entry) => (
	entry.occurrenceDate < '2030-01-12' ? entry : { ...entry, occurrenceDate: addDays(entry.occurrenceDate, 14), bucket: 'upcoming' }
));
const spread = { assignments: () => json({ ...OVERVIEW, overview: { ...OVERVIEW.overview, items: SPREAD_ITEMS } }) };

const seeAll = (shell) => shell.content.querySelector('[data-clm-overview-control="own-week-all"]');
const shownRows = (shell) => shell.content.querySelectorAll('[data-clm-overview-control^="own:"]').length;

test('"Your own week" starts with five rows, and "See all" shows the rest and stays that way', async (t) => {
	let storage = null;
	const shell = await mountShell(t, { routes: spread, prepareWindow: (window) => { storage = window.localStorage; } });
	assert.equal(shownRows(shell), 5);
	assert.equal(seeAll(shell).tagName, 'BUTTON');
	assert.equal(seeAll(shell).type, 'button');
	assert.equal(seeAll(shell).textContent, 'See all');
	assert.equal(seeAll(shell).getAttribute('aria-label'), 'See all: your own week');
	assert.equal(storage.getItem(OWN_WEEK_KEY), null);

	seeAll(shell).focus();
	seeAll(shell).click();
	assert.equal(shownRows(shell), ITEMS.length);
	assert.equal(seeAll(shell).textContent, 'Show less');
	assert.equal(shell.focused(), seeAll(shell), 'the button keeps the focus');
	assert.equal(storage.getItem(OWN_WEEK_KEY), '1');

	// Back on the Overview, every row is drawn again.
	await openScheduleTab(shell, 1);
	await shell.openOverview();
	assert.equal(shownRows(shell), ITEMS.length);
	seeAll(shell).click();
	assert.equal(shownRows(shell), 5);
	assert.equal(storage.getItem(OWN_WEEK_KEY), '0');
});

test('"See all" is not there when five rows are all there is', async (t) => {
	const few = { ...OVERVIEW, overview: { ...OVERVIEW.overview, items: ITEMS.slice(0, 5) } };
	const shell = await mountShell(t, { routes: { assignments: () => json(few) } });
	assert.equal(shownRows(shell), 5);
	assert.equal(seeAll(shell), null);
});

test('"Your own week" opens as this device last left it after a reload, and storage that throws means five rows', async (t) => {
	await t.test('remembered open', async (st) => {
		const shell = await mountShell(st, { routes: spread, prepareWindow: (window) => window.localStorage.setItem(OWN_WEEK_KEY, '1') });
		assert.equal(shownRows(shell), ITEMS.length);
	});
	await t.test('anything but "1" is closed', async (st) => {
		const shell = await mountShell(st, { routes: spread, prepareWindow: (window) => window.localStorage.setItem(OWN_WEEK_KEY, 'true') });
		assert.equal(shownRows(shell), 5);
	});
	await t.test('storage that throws', async (st) => {
		let reads = 0;
		const shell = await mountShell(st, {
			routes: { assignments: () => { reads += 1; return spread.assignments(); } },
			prepareWindow: (window) => Object.defineProperty(window, 'localStorage', {
				configurable: true,
				get() { throw new window.DOMException('The operation is insecure.', 'SecurityError'); },
			}),
		});
		assert.equal(shownRows(shell), 5);
		seeAll(shell).click();
		assert.equal(shownRows(shell), ITEMS.length);
		// It stays open for the session, when the Overview is drawn again.
		await openScheduleTab(shell, 1);
		await shell.openOverview();
		assert.equal(reads, 2);
		assert.equal(shownRows(shell), ITEMS.length);
	});
});

/** Open the welcome attendant's change dialog, pick Casey and go to the review. */
async function reviewSupportChange(shell) {
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	shell.content.querySelector('[data-clm-schedule-anchor^="support:support-fixture-1:"] button').click();
	await waitFor(() => (dialog()?.querySelectorAll('input[type="radio"]').length ?? 0) === 2, 'the names');
	[...dialog().querySelectorAll('input[type="radio"]')].find((radio) => radio.value === 'participant-new').click();
	[...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Review change').click();
	await waitFor(() => dialog()?.querySelector('h2')?.textContent === 'Review: Welcome attendant', 'the review');
	return {
		dialog,
		button: (label) => [...dialog().querySelectorAll('button')].find((button) => button.textContent === label),
		problem: () => dialog().querySelector('[role="alert"]'),
	};
}

const SUPPORT_CANDIDATES = () => json({
	candidates: [
		{ id: 'participant-support', displayName: 'Jordan Example' },
		{ id: 'participant-new', displayName: 'Casey Example' },
	],
});

test('a change someone else made first is explained in the dialog, which then offers only Close', async (t) => {
	const stale = 'Someone changed this assignment first.';
	const shell = await mountShell(t, {
		routes: {
			'support-roster/candidates': SUPPORT_CANDIDATES,
			'support-roster/assignment-slots': () => json({ code: 'clm_stale_assignment', message: stale }, 409),
		},
	});
	await openScheduleTab(shell, 1);
	const review = await reviewSupportChange(shell);
	review.button('Save change').click();
	await waitFor(() => review.problem()?.textContent.startsWith('Someone else changed this first.'), 'the reason in the dialog');
	// Said where the person is looking, not at the top of the page behind the dialog.
	assert.equal(review.problem().textContent, 'Someone else changed this first. Close this to see the latest list.');
	assert.equal(review.problem().hidden, false);
	assert.equal(shell.focused(), review.problem());
	// The schedule behind it was loaded again, and Save cannot be tapped again.
	await waitFor(() => shell.calls.schedule === 2, 'the refreshed schedule');
	await waitFor(() => review.button('Close').disabled === false, 'the save to end');
	assert.equal(review.button('Save change').hidden, true);
	review.button('Close').click();
	assert.equal(review.dialog(), null);
	assert.ok(shell.content.querySelector('[data-clm-schedule-anchor^="support:support-fixture-1:"]'));
});

test('a saved change is confirmed just above the bottom bar, and the note goes by itself', async (t) => {
	const shell = await mountShell(t, {
		routes: {
			'support-roster/candidates': SUPPORT_CANDIDATES,
			'support-roster/assignment-slots': () => json({ ok: true }),
		},
	});
	await openScheduleTab(shell, 1);
	assert.equal(shell.toast().hidden, true);
	const review = await reviewSupportChange(shell);
	review.button('Save change').click();
	await waitFor(() => shell.toast().hidden === false, 'the note');
	assert.equal(shell.toast().textContent, 'Support change saved.');
	// Seen only on a page without the shared note: its page message says it to VoiceOver, once.
	assert.equal(shell.toast().getAttribute('role'), null);
	assert.equal(shell.toast().getAttribute('aria-live'), 'off');
	assert.ok(shell.messages.includes('Support change saved.'));
	const timer = shell.timers.findLast((entry) => entry.delay === 5000 && !entry.cleared);
	assert.ok(timer, 'the note hides itself');
	timer.callback();
	assert.equal(shell.toast().hidden, true);
	assert.equal(shell.toast().textContent, '');
});

test('Escape does not close a dialog while its change is being saved', async (t) => {
	let answerSave = () => {};
	const shell = await mountShell(t, {
		routes: {
			'support-roster/candidates': SUPPORT_CANDIDATES,
			'support-roster/assignment-slots': () => new Promise((resolve) => {
				answerSave = () => resolve(json({ ok: true }));
			}),
		},
	});
	await openScheduleTab(shell, 1);
	const escape = () => shell.document.dispatchEvent(new shell.document.defaultView.KeyboardEvent('keydown', { key: 'Escape' }));
	const review = await reviewSupportChange(shell);
	review.button('Save change').click();
	await waitFor(() => shell.calls.requests.at(-1)?.method === 'PUT', 'the save to start');
	escape();
	assert.ok(review.dialog(), 'the dialog stays while the save is on its way');
	answerSave();
	await waitFor(() => shell.messages.includes('Support change saved.'), 'the saved change');
	assert.equal(review.dialog(), null);

	// When nothing is being saved, Escape closes it as before.
	await reviewSupportChange(shell);
	escape();
	assert.equal(shell.document.querySelector('.clm-admin-dialog'), null);
});

test('a refresh WordPress refuses takes the sections down at once and leaves the page to explain', async (t) => {
	const ended = Object.assign(new Error('WordPress no longer accepts this device.'), {
		status: 401,
		code: 'local_connection_ended',
		connectionEnded: true,
	});
	const endings = [];
	let refused = false;
	const shell = await mountShell(t, {
		scheduleAnswer: () => (refused ? json({ code: 'clm_mobile_auth_failed', message: 'Mobile authentication failed.' }, 401) : null),
		refreshConnection: async () => {
			throw ended;
		},
		connectionEnded: (error) => {
			endings.push(error);
		},
	});
	await openScheduleTab(shell, 1);
	assert.equal(shell.panel.hidden, false);
	const before = shell.messages.length;
	// The administrator revoked this device in WordPress.
	refused = true;
	await shell.refresh();
	await waitFor(() => endings.length === 1, 'the page to be told');
	assert.equal(endings[0], ended);
	assert.equal(shell.panel.hidden, true);
	assert.equal(shell.content.childElementCount, 0);
	assert.equal(shell.nav.childElementCount, 0);
	// The section that was loading adds nothing after the page's own message.
	await new Promise((resolve) => setImmediate(resolve));
	assert.deepEqual(shell.messages.slice(before).filter((text) => text !== 'Loading schedule\u2026'), []);
	// Another refresh asks WordPress nothing more.
	const loads = shell.calls.schedule;
	await shell.refresh();
	await shell.settled();
	assert.equal(shell.calls.schedule, loads);
});

test('swap dialog filters candidates live by name and same-week conflict, preserves selection, and recovers from zero matches', async (t) => {
	const shell = await mountShell(t, {
		routes: {
			'parts/part-what-would-you-say/candidates': () => json({
				candidates: [
					{ id: 'p-1', displayName: 'Zanele Mokoena', groupId: 1, sameWeekConflict: false, workedPreviousWeek: false },
					{ id: 'p-2', displayName: 'Samuel Dlamini', groupId: 1, sameWeekConflict: false, workedPreviousWeek: false, history: { lastOnPart: '2030-01-01', partner: null } },
					{ id: 'p-3', displayName: 'Samson Khumalo', groupId: 1, sameWeekConflict: true, sameWeekConflictToken: 'c'.repeat(64), workedPreviousWeek: false },
					{ id: 'p-4', displayName: 'Sammy Naidoo', groupId: 1, sameWeekConflict: false, workedPreviousWeek: true },
				],
			}),
		},
	});
	await openScheduleTab(shell, 1);
	const row = shell.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-what-would-you-say"]');
	row.querySelector('button').click();
	await waitFor(() => (shell.dialog()?.querySelectorAll('input[type="radio"]').length ?? 0) === 4, 'four candidates');

	const dialog = shell.dialog();
	const searchInput = dialog.querySelector('#clm-swap-search');
	const searchLabel = dialog.querySelector('label[for="clm-swap-search"]');
	const clearBtn = dialog.querySelector('.clm-swap-search-clear');
	const conflictToggle = dialog.querySelector('.clm-swap-conflict-toggle');
	const countNode = dialog.querySelector('.clm-swap-count');
	const selectionNode = dialog.querySelector('.clm-swap-selection');
	const visibleNames = () => [...dialog.querySelectorAll('.clm-choice-card:not([hidden]) .clm-choice span')].map((n) => n.textContent);

	assert.equal(searchLabel.textContent, 'Search eligible participants');
	assert.equal(clearBtn.hidden, true);
	assert.equal(conflictToggle.getAttribute('aria-pressed'), 'false');
	assert.equal(countNode.getAttribute('role'), 'status');
	assert.equal(countNode.getAttribute('aria-live'), 'polite');
	assert.equal(countNode.textContent, 'Showing 4 of 4 names');
	assert.equal(selectionNode.hidden, true);
	assert.deepEqual(visibleNames(), ['Zanele Mokoena', 'Samuel Dlamini', 'Samson Khumalo', 'Sammy Naidoo']);

	// Confirm aria-describedby is preserved on radios with conflict/history notes, then select Samuel Dlamini.
	assert.equal(dialog.querySelector('input[type="radio"][value="p-3"]').getAttribute('aria-describedby'), 'clm-swap-note-2-0');
	assert.equal(dialog.querySelector('input[type="radio"][value="p-4"]').getAttribute('aria-describedby'), 'clm-swap-note-3-0');
	const samuelRadio = dialog.querySelector('input[type="radio"][value="p-2"]');
	samuelRadio.click();
	assert.equal(selectionNode.hidden, false);
	assert.equal(selectionNode.textContent, 'Selected: Samuel Dlamini');

	// Type "sam" in search; updates .clm-assignment-list in place without replacing dialog.
	const DomEvent = shell.document.defaultView.Event;
	searchInput.value = 'sam';
	searchInput.dispatchEvent(new DomEvent('input', { bubbles: true }));
	assert.equal(shell.dialog(), dialog);
	assert.equal(clearBtn.hidden, false);
	assert.equal(countNode.textContent, 'Showing 3 of 4 names');
	assert.deepEqual(visibleNames(), ['Samuel Dlamini', 'Samson Khumalo', 'Sammy Naidoo']);
	assert.equal(dialog.querySelector('input[type="radio"][value="p-2"]').checked, true);

	// Toggle same-week conflict filter; hides Samson Khumalo and updates count.
	conflictToggle.click();
	assert.equal(conflictToggle.getAttribute('aria-pressed'), 'true');
	assert.equal(countNode.textContent, 'Showing 2 of 4 names');
	assert.deepEqual(visibleNames(), ['Samuel Dlamini', 'Sammy Naidoo']);

	// Type a query with zero matches; selection persists and empty-match panel offers Clear filters.
	searchInput.value = 'NoSuchPerson';
	searchInput.dispatchEvent(new DomEvent('input', { bubbles: true }));
	assert.equal(countNode.textContent, 'Showing 0 of 4 names');
	assert.equal(dialog.querySelectorAll('.clm-choice-card:not([hidden])').length, 0);
	// A ticked radio button that is hidden would take the names still shown out of the Tab order.
	assert.equal(dialog.querySelectorAll('[hidden] input[type="radio"]:checked').length, 0);
	assert.ok(dialog.querySelector('.clm-swap-empty-matches:not([hidden])'));
	assert.equal(selectionNode.hidden, false);
	assert.equal(selectionNode.textContent, 'Selected: Samuel Dlamini');

	// Clear filters restores full list without closing dialog.
	dialog.querySelector('.clm-swap-clear-filters').click();
	assert.equal(shell.dialog(), dialog);
	assert.equal(searchInput.value, '');
	assert.equal(clearBtn.hidden, true);
	assert.equal(conflictToggle.getAttribute('aria-pressed'), 'false');
	assert.equal(countNode.textContent, 'Showing 4 of 4 names');
	assert.deepEqual(visibleNames(), ['Zanele Mokoena', 'Samuel Dlamini', 'Samson Khumalo', 'Sammy Naidoo']);
	assert.equal(dialog.querySelector('input[type="radio"][value="p-2"]').checked, true);

	// Hide Samuel Dlamini again via search, then click Review change — selected candidate still opens Review.
	searchInput.value = 'Zanele';
	searchInput.dispatchEvent(new DomEvent('input', { bubbles: true }));
	assert.deepEqual(visibleNames(), ['Zanele Mokoena']);
	assert.equal(selectionNode.textContent, 'Selected: Samuel Dlamini');
	const reviewButton = [...dialog.querySelectorAll('button')].find((n) => n.textContent === 'Review change');
	reviewButton.click();
	assert.ok(shell.dialog().textContent.includes('Replace Alex Example with Samuel Dlamini?'));
});

test('swap dialog reuses candidate card DOM nodes across filters and preserves note IDs', async (t) => {
	const candidates = Array.from({ length: 300 }, (_, index) => ({
		id: `p-${index}`,
		displayName: index === 250 ? 'Samuel Dlamini' : `Participant ${String(index).padStart(3, '0')} Example`,
		groupId: 1,
		sameWeekConflict: index % 5 === 0,
		sameWeekConflictToken: index % 5 === 0 ? 'c'.repeat(64) : null,
		workedPreviousWeek: index % 3 === 0,
		alsoConductsWatchtower: index % 4 === 0,
		lastAssignedForPartType: '2030-01-01',
	}));
	const shell = await mountShell(t, {
		routes: {
			'parts/part-what-would-you-say/candidates': () => json({ candidates }),
		},
	});
	await openScheduleTab(shell, 1);
	const row = shell.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-what-would-you-say"]');
	row.querySelector('button').click();
	await waitFor(() => (shell.dialog()?.querySelectorAll('input[type="radio"]').length ?? 0) === 300, '300 candidates');

	const dialog = shell.dialog();
	const searchInput = dialog.querySelector('#clm-swap-search');
	const conflictToggle = dialog.querySelector('.clm-swap-conflict-toggle');
	const countNode = dialog.querySelector('.clm-swap-count');
	const initialCards = [...dialog.querySelectorAll('.clm-choice-card')];
	const initialRadios = [...dialog.querySelectorAll('input[type="radio"]')];

	assert.equal(initialCards.length, 300);
	assert.equal(dialog.querySelector('.clm-swap-empty-matches:not([hidden])'), null);
	// Candidate 0 has sameWeekConflict (note 0), dutyNote (note 1), and history lastOnPart (note 2).
	assert.equal(initialRadios[0].getAttribute('aria-describedby'), 'clm-swap-note-0-0 clm-swap-note-0-1 clm-swap-note-0-2');
	assert.equal(initialCards[0].querySelectorAll('p')[0].id, 'clm-swap-note-0-0');
	assert.equal(initialCards[0].querySelectorAll('p')[1].id, 'clm-swap-note-0-1');
	assert.equal(initialCards[0].querySelectorAll('p')[2].id, 'clm-swap-note-0-2');
	// Candidate 250 has sameWeekConflict (note 0) and history lastOnPart (note 1).
	assert.equal(initialRadios[250].getAttribute('aria-describedby'), 'clm-swap-note-250-0 clm-swap-note-250-1');

	// Verify O(1) selection class toggle between cards.
	initialRadios[1].click();
	assert.equal(initialCards[1].classList.contains('clm-choice-card--selected'), true);
	initialRadios[250].click();
	assert.equal(initialCards[1].classList.contains('clm-choice-card--selected'), false);
	assert.equal(initialCards[250].classList.contains('clm-choice-card--selected'), true);

	const DomEvent = shell.document.defaultView.Event;
	const queries = ['p', 'pa', 'par', 'part', 'parti', 's', 'sa', 'sam', 'samu', 'samue', 'samuel', '', '0', '01', 'NoSuchPerson', ''];
	let firstEmptyPanel = null;
	for (const query of queries) {
		searchInput.value = query;
		searchInput.dispatchEvent(new DomEvent('input', { bubbles: true }));
		if (query === 'NoSuchPerson') firstEmptyPanel = dialog.querySelector('.clm-swap-empty-matches:not([hidden])');
	}
	conflictToggle.click();
	conflictToggle.click();

	// Verify emptyPanel itself is reused across separate zero-match transitions.
	searchInput.value = 'StillNoMatch';
	searchInput.dispatchEvent(new DomEvent('input', { bubbles: true }));
	assert.ok(firstEmptyPanel);
	assert.equal(dialog.querySelector('.clm-swap-empty-matches:not([hidden])'), firstEmptyPanel);
	searchInput.value = '';
	searchInput.dispatchEvent(new DomEvent('input', { bubbles: true }));

	// All 300 cards and radios must be the exact same DOM nodes (no teardown/recreation).
	const afterCards = [...dialog.querySelectorAll('.clm-choice-card')];
	const afterRadios = [...dialog.querySelectorAll('input[type="radio"]')];
	assert.equal(afterCards.length, 300);
	for (let i = 0; i < 300; i += 1) {
		assert.equal(afterCards[i], initialCards[i], `card ${i} should persist across filters`);
		assert.equal(afterRadios[i], initialRadios[i], `radio ${i} should persist across filters`);
	}
	assert.equal(dialog.querySelector('.clm-swap-empty-matches:not([hidden])'), null);
	assert.equal(countNode.textContent, 'Showing 300 of 300 names');
	assert.equal(initialRadios[250].checked, true);
	assert.equal(initialCards[250].classList.contains('clm-choice-card--selected'), true);
});

test('swap dialog hides conflict toggle when no candidate has a same-week conflict, and hides all filter controls when empty or failed', async (t) => {
	// 1. Candidates without conflicts: search exists, conflict toggle does not.
	const shellNoConflicts = await mountShell(t, {
		routes: {
			'parts/part-what-would-you-say/candidates': () => json({
				candidates: [
					{ id: 'p-1', displayName: 'Samuel Dlamini', groupId: 1, sameWeekConflict: false },
				],
			}),
		},
	});
	await openScheduleTab(shellNoConflicts, 1);
	shellNoConflicts.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-what-would-you-say"] button').click();
	await waitFor(() => shellNoConflicts.dialog()?.querySelector('#clm-swap-search'), 'search input');
	assert.equal(shellNoConflicts.dialog().querySelector('.clm-swap-conflict-toggle'), null);
	assert.equal(shellNoConflicts.dialog().querySelector('.clm-swap-count').textContent, 'Showing 1 of 1 name');

	// 2. Server returns zero candidates: search and conflict controls are hidden.
	const shellEmpty = await mountShell(t, {
		routes: {
			'parts/part-what-would-you-say/candidates': () => json({ candidates: [] }),
		},
	});
	await openScheduleTab(shellEmpty, 1);
	shellEmpty.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-what-would-you-say"] button').click();
	await waitFor(() => shellEmpty.dialog()?.querySelector('.clm-empty-state'), 'server empty state');
	assert.equal(shellEmpty.dialog().querySelector('.clm-swap-controls'), null);
	assert.equal(
		shellEmpty.dialog().querySelector('.clm-empty-state').textContent,
		'No eligible replacements are available for this assignment.',
	);

	// 3. Server returns a load error: search and conflict controls are hidden.
	const shellError = await mountShell(t, {
		routes: {
			'parts/part-what-would-you-say/candidates': () => json({ message: 'Could not reach server.' }, 500),
		},
	});
	await openScheduleTab(shellError, 1);
	shellError.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-what-would-you-say"] button').click();
	await waitFor(() => shellError.dialog()?.querySelector('.clm-app-notice--error'), 'load error');
	assert.equal(shellError.dialog().querySelector('.clm-swap-controls'), null);
});

const VISIT_WEEKEND = { eventId: 'visit-1', label: 'Circuit Overseer visit', overseerName: 'Tomas Berg', publicTalkTitle: null, concludingTalkTitle: null, closingSongNumber: null, watchtowerMinutes: 30, talkId: null };
const WEEKEND_DATE = schedule.publicTalks[0].date;
const CONDUCTOR = { participantId: 'p-ben', name: 'Ben Regular', regular: true, needed: false, reason: null, version: 'version-1' };
const NEEDED = { participantId: null, name: null, regular: true, needed: true, reason: 'Ben Regular is away that day.', version: 'version-2' };
const talkCard = (shell) => [...shell.content.querySelectorAll('section')].find((node) => node.textContent.includes('A Hope for the Future'));

test('whoever manages the talks sees that a conductor is needed, why, and chooses another for that weekend only', async (t) => {
	const shell = await mountShell(t, {
		scheduleAnswer: () => json({ ...schedule, canManagePublicTalks: true, weekends: [{ date: WEEKEND_DATE, circuitVisit: null, conductor: NEEDED }] }),
		routes: {
			'public-talks/conductor-candidates': () => json({
				date: WEEKEND_DATE,
				conductor: NEEDED,
				regularName: 'Ben Regular',
				candidates: [
					{ id: 'p-abe', displayName: 'Abe Elder', regular: false, duty: null, onSupportRoster: false },
					{ id: 'p-cal', displayName: 'Cal Elder', regular: false, duty: 'chairman', onSupportRoster: false },
					{ id: 'p-dov', displayName: 'Dov Elder', regular: false, duty: null, givesPublicTalk: true, onSupportRoster: false },
				],
			}),
			'public-talks/conductor': () => json({ conductor: { ...CONDUCTOR, participantId: 'p-abe', name: 'Abe Elder', regular: false } }),
		},
	});
	await openScheduleTab(shell, 1);
	const row = () => shell.content.querySelector(`[data-clm-schedule-anchor="talk:${WEEKEND_DATE}:watchtower_conductor"]`);
	assert.match(row().textContent, /Watchtower conductor.*Conductor needed.*Ben Regular is away that day\./s);
	assert.ok(talkCard(shell).contains(row()));
	row().querySelector('button').click();
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	await waitFor(() => dialog()?.querySelectorAll('input[type="radio"]').length === 3, 'the names');
	assert.match(dialog().textContent, /Gives the public talk that day/);
	assert.match(dialog().textContent, /Conductor needed\. Ben Regular is away that day\./);
	assert.match(dialog().textContent, /Weekend chairman that day/);
	const radio = (id) => [...dialog().querySelectorAll('input[type="radio"]')].find((node) => node.value === id);
	assert.equal(radio('p-cal').disabled, true, 'the chairman cannot be chosen');
	assert.equal(radio('p-dov').disabled, false, 'the speaker may conduct too');
	radio('p-abe').click();
	const press = (label) => [...dialog().querySelectorAll('button')].find((button) => button.textContent === label).click();
	press('Review change');
	assert.match(dialog().textContent, /Assign Abe Elder\?.*Only for /s);
	press('Save change');
	await waitFor(() => shell.calls.requests.some((request) => request.method === 'PUT'), 'the save');
	const { route, body } = shell.calls.requests.find((request) => request.method === 'PUT');
	assert.deepEqual([route, body], ['public-talks/conductor', { date: WEEKEND_DATE, participantId: 'p-abe', expectedVersion: 'version-2' }]);
});

test('a talk that has to be moved for the circuit overseer\'s visit keeps its card, and his weekend has its own', async (t) => {
	const weekend = { date: WEEKEND_DATE, circuitVisit: VISIT_WEEKEND, conductor: CONDUCTOR };
	const displaced = { ...schedule.publicTalks[0], isLocal: false, displacedByVisit: true, watchtowerReaderParticipantId: null, watchtowerReaderName: null };
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json({ ...schedule, canManagePublicTalks: true, publicTalks: load === 1 ? [displaced] : [], weekends: [weekend] }),
		routes: {
			'public-talks/speakers': () => json({ candidates: [], chairmen: [{ id: 'p-cal', displayName: 'Cal Elder' }, { id: 'p-ben', displayName: 'Ben Regular', conductsWatchtower: true }], readers: [] }),
			'public-talk-programme': () => json({ outlines: [] }),
			'public-talks': () => json({ talk: {} }, 201),
		},
	});
	await openScheduleTab(shell, 1);
	const visitCard = () => [...shell.content.querySelectorAll('section')].find((node) => node.textContent.includes('Concluding talk'));
	assert.match(visitCard().textContent, /Title to be announced.*Tomas Berg.*30 minutes.*Ben Regular.*Closing song.*To be announced/s);
	assert.match(talkCard(shell).textContent, /Circuit Overseer visit: move this talk/);
	assert.doesNotMatch(talkCard(shell).textContent, /Ben Regular|Concluding talk/);
	assert.ok([...talkCard(shell).querySelectorAll('button')].some((button) => button.textContent.includes('chairman')), 'its chairman can still be changed');
	assert.ok(talkCard(shell).textContent.includes('The circuit overseer gives the talk this weekend, so move this talk to another date. Its chairman and reader move with it, so choose them again for the visit weekend. If it is the circuit overseer\u2019s own talk, change its speaker to \u201cCircuit overseer\u201d instead.'));
	const choose = () => [...visitCard().querySelectorAll('button')].find((button) => button.textContent === 'Choose chairman and reader');
	assert.equal(choose(), undefined, 'one talk a weekend: the planned one goes first');

	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 2 && !talkCard(shell), 'the weekend without a talk');
	assert.match(visitCard().textContent, /ChairmanNot assigned/);
	choose().click();
	const dialog = () => shell.document.querySelector('.clm-ops-dialog');
	await waitFor(() => dialog()?.querySelector('option[value="p-cal"]'), 'the focused visit dialog');
	assert.equal(dialog().querySelectorAll('input, textarea').length, 0, 'no unrelated talk or speaker inputs');
	assert.match(dialog().querySelector('.clm-ops-visit-summary').textContent, /Tomas Berg \(Circuit overseer\)/);
	assert.equal(dialog().querySelector('option[value="p-ben"]').disabled, true, 'the conductor cannot be the chairman');
	const chairman = dialog().querySelector('option[value="p-cal"]').parentElement;
	chairman.value = 'p-cal';
	const press = (label) => [...dialog().querySelectorAll('button')].find((button) => button.textContent === label).click();
	press('Save');
	press('Confirm save');
	await waitFor(() => shell.calls.requests.some((request) => request.method === 'POST'), 'the save');
	const { route, body } = shell.calls.requests.find((request) => request.method === 'POST');
	assert.deepEqual([route, body.date, body.speaker, body.chairmanParticipantId, body.watchtowerReaderParticipantId], ['public-talks', WEEKEND_DATE, { name: 'Circuit overseer', congregation: '' }, 'p-cal', null]);
	assert.ok(!Object.hasOwn(body, 'hospitalityGroupIds'));
	await waitFor(() => shell.calls.schedule === 3 && !dialog(), 'the schedule again');
});

test('a talk somebody else planned for the visit meanwhile is shown instead of a second one', async (t) => {
	const own = { ...schedule.publicTalks[0], isLocal: false, speakerName: 'Circuit overseer' };
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json({ ...schedule, canManagePublicTalks: true, publicTalks: load === 1 ? [] : [own], weekends: [{ date: WEEKEND_DATE, circuitVisit: { ...VISIT_WEEKEND, ...(load === 1 ? {} : { talkId: own.id, publicTalkTitle: own.title }) }, conductor: null }] }),
		routes: {
			'public-talks/speakers': () => json({ candidates: [], chairmen: [{ id: 'p-cal', displayName: 'Cal Elder' }], readers: [] }),
			'public-talk-programme': () => json({ outlines: [] }),
			'public-talks': () => json({ code: 'clm_talk_date_taken', message: 'This date already has a public talk. Edit that talk instead.' }, 409),
		},
	});
	await openScheduleTab(shell, 1);
	const buttons = (root, label) => [...root.querySelectorAll('button')].filter((button) => button.textContent === label);
	buttons(shell.content, 'Choose chairman and reader')[0].click();
	const dialog = () => shell.document.querySelector('.clm-ops-dialog');
	await waitFor(() => dialog()?.querySelector('option[value="p-cal"]'), 'the focused visit dialog');
	buttons(dialog(), 'Save')[0].click();
	buttons(dialog(), 'Confirm save')[0].click();
	await waitFor(() => shell.calls.schedule === 2 && !dialog(), 'the schedule again');
	await waitFor(() => shell.document.body.textContent.includes('This date already has a public talk.'), 'why');
	assert.deepEqual(buttons(shell.content, 'Choose chairman and reader'), []);
	assert.match(talkCard(shell).textContent, /Concluding talk/);
});

test('the circuit overseer\'s own talk is headed with the title and his name from Special events', async (t) => {
	const own = { ...schedule.publicTalks[0], isLocal: false, speakerName: 'Circuit overseer', talkNumber: null, title: '' };
	const shell = await mountShell(t, {
		scheduleAnswer: () => json({ ...schedule, canManagePublicTalks: true, publicTalks: [own], weekends: [{ date: WEEKEND_DATE, circuitVisit: { ...VISIT_WEEKEND, publicTalkTitle: 'Is God Real?', talkId: own.id }, conductor: null }] }),
	});
	await openScheduleTab(shell, 1);
	const card = [...shell.content.querySelectorAll('section')].find((node) => node.textContent.includes('Concluding talk'));
	assert.equal(card.querySelector('h3').textContent, 'Is God Real?');
	assert.match(card.textContent, /SpeakerTomas Berg/);
});

test('an account that only looks, and a WordPress without conductors, get no conductor to change', async (t) => {
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json({ ...schedule, canManagePublicTalks: false, weekends: load === 1 ? [{ date: WEEKEND_DATE, circuitVisit: null, conductor: { participantId: 'p-ben', name: 'Ben Regular' } }] : undefined }),
	});
	await openScheduleTab(shell, 1);
	const row = shell.content.querySelector(`[data-clm-schedule-anchor="talk:${WEEKEND_DATE}:watchtower_conductor"]`);
	assert.match(row.textContent, /Ben Regular/);
	assert.equal(row.querySelector('button'), null);
	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 2 && !shell.content.textContent.includes('Watchtower conductor'), 'the older WordPress');
});

/* ---------------- A livestream from the branch office instead of the talk ---------------- */

const livestreamContract = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-livestream-weekend-v1.json', import.meta.url),
	'utf8'
));
const [OPENING_PRAYER, CLOSING_PRAYER] = livestreamContract.noticeTargets;
// What the row says to an app that shows it as a talk.
const LIVESTREAM_AS_A_TALK = /Not needed|Special program \u00b7|Speaker|Chairman|Watchtower|Public talk|hospitality/i;

/** The contract's livestream on the fixture's weekend, with what [changes] says of its prayers. */
function livestreamRow(changes = {}, row = {}) {
	const { planner } = livestreamContract;
	return { ...planner, date: WEEKEND_DATE, ...row, livestream: { ...planner.livestream, ...changes } };
}
const livestreamCard = (shell) => [...shell.content.querySelectorAll('section')].find((node) => node.querySelector('h3')?.textContent === 'Special program');
const buttonsOf = (root) => [...root.querySelectorAll('button')].map((button) => button.textContent);

test('a livestream has a card with its two prayers, and each can be given to somebody', async (t) => {
	const { slot } = livestreamContract.change;
	const notice = { id: 'notice-1', kind: 'public_talk', target: CLOSING_PRAYER, date: WEEKEND_DATE, participantId: 'p-ben', participantName: 'Ben Sample', part: 'Special program', role: 'Closing prayer', reason: 'Away', sentAt: '2030-01-07T09:00:00Z' };
	const mine = { openingPrayerParticipantId: 'participant-chairman', openingPrayerName: 'Alex Example' };
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json({
			...schedule,
			canManagePublicTalks: true,
			unpublishedMonths: { midweek: [], support: [], service: [], publicTalks: ['2030-01'] },
			drafts: [],
			...(load === 1
				? { publicTalks: [livestreamRow({ ...mine, closingPrayerParticipantId: null, closingPrayerName: null }, { draftRoles: [] })] }
				: { publicTalks: [livestreamRow(mine)], publisherNotices: [notice] }),
		}),
		routes: {
			'public-talks/talk-livestream/candidates': () => json({ candidates: [{ id: 'p-ben', displayName: 'Ben Sample' }, { id: 'p-dan', displayName: 'Dan Sample' }] }),
			'public-talks/talk-livestream/assignment-slot': () => json({ talk: {} }),
		},
	});
	await openScheduleTab(shell, 1);
	const row = (anchor) => livestreamCard(shell).querySelector(`[data-clm-schedule-anchor="${anchor}"]`);
	assert.deepEqual([...livestreamCard(shell).querySelectorAll('p')].map((line) => line.textContent), ['Branch programme', 'Opening prayer', 'Alex Example', 'Closing prayer', 'Not assigned']);
	assert.deepEqual(buttonsOf(livestreamCard(shell)), ['Change opening prayer', 'Assign closing prayer']);
	assertOwnRow(row(OPENING_PRAYER));
	assertNotOwnRow(row(CLOSING_PRAYER));

	row(CLOSING_PRAYER).querySelector('button').click();
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	await waitFor(() => dialog()?.querySelectorAll('input[type="radio"]').length === 2, 'the names');
	assert.equal(shell.calls.requests.find(({ route }) => route.endsWith('/candidates')).query.role, slot.role);
	assert.match(dialog().querySelector('h2').textContent, /Closing prayer/);
	[...dialog().querySelectorAll('input[type="radio"]')].find((radio) => radio.value === slot.participantId).click();
	const press = (label) => [...dialog().querySelectorAll('button')].find((button) => button.textContent === label).click();
	press('Review change');
	press('Save change');
	await waitFor(() => shell.calls.requests.some(({ method }) => method === 'PUT'), 'the save');
	const { route, body } = shell.calls.requests.find(({ method }) => method === 'PUT');
	assert.deepEqual([route, body], ['public-talks/talk-livestream/assignment-slot', slot]);

	// The schedule again: Ben waits to be published, and has already said that he can't.
	await waitFor(() => shell.calls.schedule === 2 && !dialog(), 'the schedule again');
	assert.match(row(CLOSING_PRAYER).textContent, /Ben Sample Draft/);
	assert.match(row(CLOSING_PRAYER).textContent, /Can\u2019t do this part/);
	assert.doesNotMatch(row(OPENING_PRAYER).textContent, /Draft|Can\u2019t do/);
	assert.doesNotMatch(livestreamCard(shell).textContent, LIVESTREAM_AS_A_TALK);
});

test('a livestream names nobody to conduct, and cancelled or only looked at it has no buttons', async (t) => {
	const shell = await mountShell(t, {
		scheduleAnswer: (load) => json({ ...schedule, canManagePublicTalks: load === 1, publicTalks: [livestreamRow({}, { status: load === 1 ? 'cancelled' : 'planned' })] }),
	});
	await openScheduleTab(shell, 1);
	assert.ok(livestreamCard(shell).textContent.includes('Branch programme cancelled'));
	assert.deepEqual(buttonsOf(livestreamCard(shell)), []);
	await shell.refresh();
	await waitFor(() => shell.calls.schedule === 2 && !livestreamCard(shell).textContent.includes('cancelled'), 'the branch programme that is held');
	assert.deepEqual(buttonsOf(livestreamCard(shell)), []);
	assert.doesNotMatch(livestreamCard(shell).textContent, LIVESTREAM_AS_A_TALK);

	// What can be open of it are its prayers, even beside a conductor WordPress would still name.
	const weekend = shell.admin.meetingFillSummary(shell.admin.parseAdminSchedule({
		...schedule,
		canManagePublicTalks: true,
		publicTalks: [livestreamRow({ openingPrayerParticipantId: null, openingPrayerName: null })],
		weekends: [{ date: WEEKEND_DATE, circuitVisit: null, conductor: NEEDED }],
	}), '2030-01-11').cards.find(({ meeting }) => meeting === 'weekend');
	assert.deepEqual(weekend.rows.filter(({ id }) => id.startsWith('talk:')).map(({ id, state }) => [id, state]), [[OPENING_PRAYER, 'empty']]);
	assert.equal(weekend.visitingSpeaker, null);
});

test('one of the prayers can be saved, and no part a talk does not have', async (t) => {
	const admin = await loadAdminWebApp(t);
	assert.deepEqual(admin.buildPublicTalkSwapBody(livestreamContract.change.slot), livestreamContract.change.slot);
	assert.equal(admin.buildPublicTalkSwapBody({ ...livestreamContract.change.slot, role: 'opening_prayer' }).role, 'opening_prayer');
	assert.throws(() => admin.buildPublicTalkSwapBody({ ...livestreamContract.change.slot, role: 'closingPrayer' }), /role is required/);
});

test('the own prayer in "Your own week" opens a dialog about the livestream, and the schedule at its row', async (t) => {
	const prayer = overviewItem(OPENING_PRAYER, 'public_talk', WEEKEND_DATE, livestreamContract.ownPart.title, livestreamContract.ownPart.role, livestreamContract.ownPart.roleLabel);
	const row = livestreamRow({ openingPrayerParticipantId: 'participant-chairman', openingPrayerName: 'Alex Example' });
	const shell = await mountShell(t, {
		scheduleAnswer: () => json({ ...schedule, publicTalks: [row] }),
		routes: {
			assignments: () => json({
				...OVERVIEW,
				overview: { ...OVERVIEW.overview, items: [prayer] },
				nextPublicTalk: { ...row, hospitality: { canOffer: false, arranged: false, mine: false, groups: [] } },
				selfService: { today: '2030-01-07', awayDates: true, noticeMinDays: 5, reasonMaxLength: 200, notices: [], noticeTargets: { [OPENING_PRAYER]: { until: '2030-01-11' } } },
			}),
		},
	});
	const [own, ...others] = shell.ownRows();
	assert.equal(others.length, 0, 'the branch programme and the prayer in it are one row');
	assert.deepEqual(['.clm-row-title', '.clm-row-line'].map((part) => own.querySelector(part).textContent), ['Branch programme', 'Your part, Opening prayer \u00b7 Special program']);
	own.click();
	assert.equal(shell.dialog().querySelector('h2').textContent, 'Branch programme');
	assert.ok(shell.dialog().textContent.includes('Your part: Opening prayer'));
	assert.doesNotMatch(shell.dialog().textContent, LIVESTREAM_AS_A_TALK);
	const press = (start) => [...shell.dialog().querySelectorAll('button')].find((button) => button.textContent.startsWith(start)).click();
	press('See schedule');
	await waitFor(() => shell.anchors(shell.focused()).includes(OPENING_PRAYER), 'the row of the prayer');

	await shell.openOverview();
	shell.ownRows()[0].click();
	press('Can\u2019t do this part?');
	assert.ok(shell.dialog().querySelector('p').textContent.startsWith('Opening prayer (Branch programme: Special program) on '), shell.dialog().querySelector('p').textContent);
});

test('a page that still holds an older core shows the livestream as WordPress words it for older apps', async (t) => {
	const shell = await mountShell(t, { coreSource: await coreOfPlugin0_1_202(), scheduleAnswer: () => json({ ...schedule, publicTalks: [livestreamRow()] }) });
	await openScheduleTab(shell, 1);
	assert.ok(shell.content.textContent.includes(livestreamContract.planner.title));
});

test('More > Public talks chooses a missing Watchtower conductor inline and updates the card in place', async (t) => {
	let assigned = false;
	const shell = await mountShell(t, {
		scheduleAnswer: () => json({
			...schedule,
			canManagePublicTalks: true,
			weekends: [{
				date: WEEKEND_DATE,
				circuitVisit: null,
				conductor: assigned
					? { ...CONDUCTOR, participantId: 'p-abe', name: 'Abe Elder', regular: false }
					: NEEDED,
			}],
		}),
		routes: {
			'public-talks/conductor-candidates': () => json({
				date: WEEKEND_DATE,
				conductor: NEEDED,
				regularName: 'Ben Regular',
				candidates: [
					{ id: 'p-abe', displayName: 'Abe Elder', regular: false, duty: null, onSupportRoster: false },
					{ id: 'p-cal', displayName: 'Cal Elder', regular: false, duty: 'chairman', onSupportRoster: false },
				],
			}),
			'public-talks/conductor': () => {
				assigned = true;
				return json({ conductor: { ...CONDUCTOR, participantId: 'p-abe', name: 'Abe Elder', regular: false } });
			},
		},
	});
	shell.openTab('More');
	await waitFor(
		() => [...shell.content.querySelectorAll('button')].some((button) => button.textContent.includes('Public talks')),
		'More menu with Public talks',
	);
	[...shell.content.querySelectorAll('button')].find((button) => button.textContent.includes('Public talks')).click();
	const chooseButton = () => [...shell.content.querySelectorAll('button')].find((button) => button.textContent === 'Choose Watchtower conductor');
	await waitFor(() => Boolean(chooseButton()), 'inline Choose Watchtower conductor button');
	assert.doesNotMatch(shell.content.textContent, /Choose a conductor on the Schedule\./);
	chooseButton().click();
	const dialog = () => shell.document.querySelector('.clm-admin-dialog');
	await waitFor(() => dialog()?.querySelectorAll('input[type="radio"]').length === 2, 'conductor candidates dialog');
	[...dialog().querySelectorAll('input[type="radio"]')].find((node) => node.value === 'p-abe').click();
	const press = (label) => [...dialog().querySelectorAll('button')].find((button) => button.textContent === label).click();
	press('Review change');
	press('Save change');
	await waitFor(() => shell.calls.requests.some((request) => request.method === 'PUT'), 'conductor save');
	const { route, body } = shell.calls.requests.find((request) => request.method === 'PUT');
	assert.deepEqual([route, body], ['public-talks/conductor', { date: WEEKEND_DATE, participantId: 'p-abe', expectedVersion: 'version-2' }]);
	await waitFor(() => shell.content.textContent.includes('Watchtower conductor: Abe Elder'), 'Public talks card refreshed in place');
	assert.equal(chooseButton(), undefined);
	assert.doesNotMatch(shell.content.textContent, /Conductor needed/);
});
