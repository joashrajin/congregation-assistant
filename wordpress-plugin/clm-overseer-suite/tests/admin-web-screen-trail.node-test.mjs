// Unit and integration tests for the Admin Web unified screen trail.
// The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test, { after } from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const cards = fixture('mobile-overview-meeting-cards-v1.json');
const numbers = fixture('mobile-admin-overview-v1.json');
const requestsFixture = fixture('mobile-publisher-requests-v1.json');
const attendanceEntry = fixture('mobile-attendance-entry-v1.json');
const territoryServantFixture = fixture('mobile-territory-servant-v1.json');

async function loadAdminWebApp() {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-screen-trail-'));
	after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

const admin = await loadAdminWebApp();

/* ------------------------------------------------------------------ */
/* Pure ScreenTrail helper tests                                       */
/* ------------------------------------------------------------------ */

test('screen trail helpers build, unwind, and guard against removed or promoted tabs', () => {
	const fullTabs = [
		{ id: 'overview', label: 'Overview' },
		{ id: 'schedule', label: 'Schedule' },
		{ id: 'territory', label: 'Maps' },
		{ id: 'ops:directory', label: 'Directory' },
		{ id: 'requests', label: 'Requests' },
		{ id: 'ops:field-service', label: 'Field service' },
		{ id: 'ops:attendance', label: 'Attendance' },
	];

	// Single-hop from Overview.
	const t1 = admin.pushScreenTrail([], 'requests', 'overview', 'need:requests');
	assert.deepEqual(t1, [{ screen: 'requests', from: 'overview', controlKey: 'need:requests' }]);
	assert.deepEqual(admin.screenTrailOpenerStep(t1, 'requests', fullTabs), {
		screen: 'requests',
		from: 'overview',
		controlKey: 'need:requests',
	});
	assert.equal(admin.screenTrailFromMore(t1, 'requests', fullTabs), false);

	// Multi-hop Overview -> Requests -> Schedule preserves Overview origin.
	const t2 = admin.pushScreenTrail(t1, 'schedule', 'requests');
	assert.deepEqual(t2, [
		{ screen: 'requests', from: 'overview', controlKey: 'need:requests' },
		{ screen: 'schedule', from: 'requests', controlKey: null },
	]);
	assert.deepEqual(admin.screenTrailOpenerStep(t2, 'schedule', fullTabs), {
		screen: 'schedule',
		from: 'requests',
		controlKey: null,
	});
	assert.equal(admin.screenTrailOpenerStep(t2, 'requests', fullTabs), null);

	// Popping one step unwinds to Requests -> Overview.
	const popped = admin.popScreenTrail(t2);
	assert.deepEqual(popped, t1);
	assert.deepEqual(admin.screenTrailOpenerStep(popped, 'requests', fullTabs), {
		screen: 'requests',
		from: 'overview',
		controlKey: 'need:requests',
	});
	assert.deepEqual(admin.popScreenTrail(popped), []);
	assert.deepEqual(admin.popScreenTrail([]), []);

	// Opening from More starts anew and checks slot:more membership.
	const fromMore = admin.pushScreenTrail(t2, 'ops:field-service', null);
	assert.deepEqual(fromMore, [{ screen: 'ops:field-service', from: null, controlKey: null }]);
	assert.equal(admin.screenTrailFromMore(fromMore, 'ops:field-service', fullTabs), true);
	assert.equal(admin.screenTrailOpenerStep(fromMore, 'ops:field-service', fullTabs), null);

	// Scope refresh promoting ops:field-service from More into the direct bottom bar invalidates fromMore.
	const promotedTabs = [
		{ id: 'overview', label: 'Overview' },
		{ id: 'schedule', label: 'Schedule' },
		{ id: 'ops:field-service', label: 'Field service' },
	];
	assert.equal(admin.screenTrailFromMore(fromMore, 'ops:field-service', promotedTabs), false);

	// Scope refresh removing the opener tab hides Back via screenTrailOpenerStep.
	const withoutRequests = fullTabs.filter((tab) => tab.id !== 'requests');
	assert.equal(admin.screenTrailOpenerStep(t2, 'schedule', withoutRequests), null);

	// Self-loop is ignored.
	assert.deepEqual(admin.pushScreenTrail(t1, 'requests', 'requests'), []);
});

/* ------------------------------------------------------------------ */
/* Integration tests with mounted Admin Web shell                      */
/* ------------------------------------------------------------------ */

const origin = 'https://example.test';
const deviceId = 'admin-trail-device';
const ALL_SCOPES = [
	'schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap',
	'service-schedule:candidates', 'service-schedule:swap',
	'public-talks:candidates', 'public-talks:swap',
	'support-roster:candidates', 'support-roster:swap',
	'field-service:read', 'field-service:write',
	'attendance:read', 'attendance:write',
	'territories:cards:read', 'territories:request', 'territories:complete', 'territories:manage',
	'participants:read', 'participants:write', 'emergency:read',
];

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

async function waitFor(predicate, description) {
	const started = performance.now();
	while (!predicate()) {
		if (performance.now() - started > 20_000) {
			const label = typeof description === 'function' ? description() : description;
			throw new Error(`Timed out waiting for ${label}.`);
		}
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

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
			items: [],
		},
		selfService: {
			today: '2030-01-08',
			awayDates: true,
			noticeMinDays: 1,
			reasonMaxLength: 200,
			noticeTargets: {},
			notices: [],
		},
	};
}

function makeScheduleWithExtraOpenParts() {
	const base = structuredClone(cards.schedules.coordinator);
	// Remove this week's public talk while keeping later weeks' talks so "No public talk entered yet" renders.
	const week = base.weeks[0];
	base.canManagePublicTalks = true;
	base.publicTalks = base.publicTalks.filter((talk) => talk.date !== week.weekendDate);
	const templatePart = week.parts[0];
	const openSlot = (id, title) => ({
		...structuredClone(templatePart),
		id,
		title,
		assignmentSlots: [{
			...structuredClone(templatePart.assignmentSlots[0]),
			slotId: `${id}-slot`,
			assignment: null,
		}],
	});
	week.parts.push(
		openSlot('open-extra-1', 'Extra part 1'),
		openSlot('open-extra-2', 'Extra part 2'),
		openSlot('open-extra-3', 'Extra part 3'),
		openSlot('open-extra-4', 'Extra part 4')
	);
	return base;
}

async function mountTrailShell(t, { scopes = ALL_SCOPES, answers = {} } = {}) {
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" class="clm-topbar-back" type="button" hidden><svg aria-hidden="true"></svg><span>More</span></button>
				<div class="clm-topbar-heading">
					<h1 id="clm-admin-title"></h1>
					<p id="clm-admin-status"></p>
				</div>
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
	window.Element.prototype.scrollIntoView = () => {};
	window.matchMedia = () => ({ matches: false });

	const defaultSchedule = makeScheduleWithExtraOpenParts();
	const defaultRequests = structuredClone(requestsFixture.requests);
	const defaultTerritory = { congregationName: 'Central', territories: [], groups: [{ id: 'g-1', name: 'Group 1' }] };
	const defaultFieldService = {
		period: { year: 2029, month: 12 },
		groups: [{ id: 'g-1', name: 'Group 1' }],
		publishers: [{ id: 'p-1', displayName: 'Ada Example', groupId: 'g-1', reported: false, hours: null, bibleStudies: null, remarks: '' }],
	};
	const defaultTalkDetails = {
		contractVersion: 1,
		canManage: true,
		talks: [],
		outlines: [],
		speakers: [],
	};
	const defaultMessages = { messages: [] };
	const defaultServant = structuredClone(territoryServantFixture.servant);

	const stock = {
		me: () => json({
			deviceId,
			mode: 'admin',
			scopes,
			participant: { participantId: 'p-avery', displayName: 'Avery Example' },
			wpRole: 'clm_coordinator',
			wpRoleLabel: 'Coordinator',
			isAdministrator: false,
		}),
		assignments: () => json(ownAssignments()),
		inbox: () => json({ items: [], unreadCount: 0, version: 'e'.repeat(64) }),
		schedule: () => json(defaultSchedule),
		'overview/admin': () => json(numbers.administrator),
		'hall-duties': () => json({ code: 'rest_no_route', message: 'Not found' }, 404),
		'territory-servant': () => json(defaultServant),
		'assignment-notices': () => json(defaultRequests),
		territories: () => json(defaultTerritory),
		'territory-requests': () => json({ groups: [], requests: [] }),
		'field-service': () => json(defaultFieldService),
		attendance: () => json(structuredClone(attendanceEntry.elderMonth)),
		'public-talks': () => json(defaultTalkDetails),
		messages: () => json(defaultMessages),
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
		HashChangeEvent: window.HashChangeEvent,
		MutationObserver: window.MutationObserver,
		navigator: {},
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const call = {
				route: parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, ''),
				method: options.method ?? 'GET',
				query: Object.fromEntries(parsed.searchParams),
				body: options.body === undefined ? null : JSON.parse(options.body),
			};
			return (await answers[call.route]?.(call)) ?? (await stock[call.route]?.(call)) ?? json({ code: 'rest_no_route', message: 'Not found' }, 404);
		},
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
	const mounted = await admin.mountAdminShell({
		root: document.querySelector('.clm-participant-shell'),
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: 'test',
		helpers: { showMessage: () => {} },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => {},
	});

	t.after(() => {
		mounted.unmount();
		for (const [name, desc] of previous.entries()) {
			if (desc) Object.defineProperty(globalThis, name, desc);
			else delete globalThis[name];
		}
		dom.window.close();
	});

	const back = document.querySelector('#clm-admin-back');
	const title = document.querySelector('#clm-admin-title');
	const content = document.querySelector('#clm-admin-content');
	const nav = document.querySelector('#clm-admin-nav');
	const inboxButton = document.querySelector('#clm-admin-inbox-btn');
	const refreshButton = document.querySelector('#clm-admin-refresh');

	const shell = {
		window,
		doc: document,
		back,
		backLabel: () => back.querySelector('span').textContent,
		title,
		content,
		nav,
		inboxButton,
		refreshButton,
		control: (key) => content.querySelector(`[data-clm-overview-control="${key}"]`),
		navButton: (label) => [...nav.querySelectorAll('button')].find((btn) => btn.textContent === label),
	};

	await waitFor(
		() => shell.control('need:requests') !== null
			&& shell.control('need:attendance') !== null
			&& shell.control('add-talk:weekend') !== null
			&& !shell.refreshButton.disabled,
		'Overview loaded'
	);
	return shell;
}

test('single-hop Overview triage rows and meeting cards show Back to Overview and restore focus on return', async (t) => {
	const shell = await mountTrailShell(t);
	assert.equal(shell.back.hidden, true);

	const cases = [
		{ key: 'need:requests', expectedTitle: 'Requests' },
		{ key: 'need:cardRequests', expectedTitle: 'Maps' },
		{ key: 'need:reports', expectedTitle: 'Field service' },
		{ key: 'need:attendance', expectedTitle: 'Attendance' },
		{ key: 'add-talk:weekend', expectedTitle: 'Public talks' },
		{ key: 'more:midweek', expectedTitle: 'Schedule' },
	];

	for (const { key, expectedTitle } of cases) {
		const trigger = shell.control(key);
		assert.ok(trigger, `Overview control ${key} should exist`);
		trigger.click();
		await waitFor(() => shell.title.textContent === expectedTitle && !shell.back.disabled, `${expectedTitle} opened from ${key}`);
		assert.equal(shell.back.hidden, false, `Back should be visible on ${expectedTitle}`);
		assert.equal(shell.backLabel(), 'Overview');
		assert.equal(shell.back.getAttribute('aria-label'), 'Back to Overview');

		shell.back.click();
		await waitFor(() => shell.title.textContent === 'Overview' && shell.control(key) !== null && !shell.refreshButton.disabled, `returned to Overview from ${expectedTitle}`);
		assert.equal(shell.back.hidden, true);
		assert.equal(shell.doc.activeElement, shell.control(key), `focus restored to ${key}`);
	}

	// Open part row in meeting card -> Schedule -> Back to Overview -> focus restored to part row.
	const partButton = shell.content.querySelector('[data-clm-overview-control^="part:midweek:"]');
	assert.ok(partButton, 'meeting card open part row should exist');
	const partKey = partButton.dataset.clmOverviewControl;
	partButton.click();
	await waitFor(() => shell.title.textContent === 'Schedule' && !shell.back.disabled, 'Schedule opened from meeting part');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.backLabel(), 'Overview');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Overview');

	shell.back.click();
	await waitFor(() => shell.title.textContent === 'Overview' && shell.control(partKey) !== null && !shell.refreshButton.disabled, 'returned to Overview from meeting part');
	assert.equal(shell.back.hidden, true);
	assert.equal(shell.doc.activeElement, shell.control(partKey));
});

test('returning to Overview falls back to the Overview heading when the originating control is gone', async (t) => {
	let hideRequestsNeed = false;
	const shell = await mountTrailShell(t, {
		answers: {
			schedule: () => {
				const sched = makeScheduleWithExtraOpenParts();
				if (hideRequestsNeed) {
					sched.publisherNotices = [];
					sched.auxiliaryPioneerOpenCount = 0;
				}
				return json(sched);
			},
			'assignment-notices': () => json(hideRequestsNeed
				? { ...structuredClone(requestsFixture.requests), publisherNotices: [] }
				: structuredClone(requestsFixture.requests)),
		},
	});

	shell.control('need:requests').click();
	await waitFor(() => shell.title.textContent === 'Requests' && !shell.back.disabled, 'Requests opened');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Overview');

	// Simulate requests being cleared before returning to Overview.
	hideRequestsNeed = true;
	shell.back.click();
	await waitFor(() => shell.title.textContent === 'Overview' && shell.control('need:requests') === null && !shell.refreshButton.disabled, 'Overview without need:requests');
	assert.equal(shell.back.hidden, true);
	assert.equal(shell.doc.activeElement, shell.title, 'focus falls back to Overview heading');
});

test('multi-hop Overview -> Requests -> Schedule unwinds one step per Back tap without losing Overview origin', async (t) => {
	const shell = await mountTrailShell(t);

	// Step 1: Overview -> Requests
	shell.control('need:requests').click();
	await waitFor(() => shell.title.textContent === 'Requests' && shell.content.textContent.includes('Ada Example') && !shell.back.disabled, 'Requests opened');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.backLabel(), 'Overview');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Overview');

	// Step 2: Requests -> Schedule
	const showInScheduleBtn = [...shell.content.querySelectorAll('button')].find((b) => b.textContent === 'Show in schedule');
	assert.ok(showInScheduleBtn, 'Show in schedule button should exist');
	showInScheduleBtn.click();
	await waitFor(() => shell.title.textContent === 'Schedule' && !shell.back.disabled, 'Schedule opened from Requests');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.backLabel(), 'Requests');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Requests');

	// Back #1: Schedule -> Requests (Overview origin still intact!)
	shell.back.click();
	await waitFor(() => shell.title.textContent === 'Requests' && !shell.back.disabled, 'Back #1 returned to Requests');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.backLabel(), 'Overview');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Overview');

	// Back #2: Requests -> Overview (restores focus to need:requests)
	shell.back.click();
	await waitFor(() => shell.title.textContent === 'Overview' && shell.control('need:requests') !== null && !shell.refreshButton.disabled, 'Back #2 returned to Overview');
	assert.equal(shell.back.hidden, true);
	assert.equal(shell.doc.activeElement, shell.control('need:requests'));
});

test('More-origin multi-hop More -> Requests -> Schedule unwinds to Requests then More', async (t) => {
	const shell = await mountTrailShell(t);

	shell.navButton('More').click();
	await waitFor(() => shell.title.textContent === 'More' && shell.content.querySelector('[data-clm-more-target="requests"]') !== null, 'More opened');
	assert.equal(shell.back.hidden, true);

	shell.content.querySelector('[data-clm-more-target="requests"]').click();
	await waitFor(() => shell.title.textContent === 'Requests' && shell.content.textContent.includes('Ada Example') && !shell.back.disabled, 'Requests from More');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.backLabel(), 'More');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to More');

	const showInScheduleBtn = [...shell.content.querySelectorAll('button')].find((b) => b.textContent === 'Show in schedule');
	showInScheduleBtn.click();
	await waitFor(() => shell.title.textContent === 'Schedule' && !shell.back.disabled, 'Schedule from Requests');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.backLabel(), 'Requests');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Requests');

	shell.back.click();
	await waitFor(() => shell.title.textContent === 'Requests' && !shell.back.disabled, 'Back #1 to Requests');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.backLabel(), 'More');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to More');

	shell.back.click();
	await waitFor(() => shell.title.textContent === 'More', 'Back #2 to More');
	assert.equal(shell.back.hidden, true);
});

test('Inbox overlay over a multi-hop trail restores the underlying screen and full trail on Back', async (t) => {
	const shell = await mountTrailShell(t);

	shell.control('need:requests').click();
	await waitFor(() => shell.title.textContent === 'Requests' && shell.content.textContent.includes('Ada Example') && !shell.back.disabled, 'Requests opened');
	const showInScheduleBtn = [...shell.content.querySelectorAll('button')].find((b) => b.textContent === 'Show in schedule');
	showInScheduleBtn.click();
	await waitFor(() => shell.title.textContent === 'Schedule' && !shell.inboxButton.disabled, 'Schedule opened');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Requests');

	// Open Inbox overlay.
	shell.inboxButton.click();
	await waitFor(() => shell.title.textContent === 'Inbox' && !shell.back.disabled, 'Inbox opened');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.backLabel(), 'Back');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back');

	// Close Inbox via Back -> restores Schedule with Back to Requests intact.
	shell.back.click();
	await waitFor(() => shell.title.textContent === 'Schedule' && !shell.back.disabled, 'Inbox closed back to Schedule');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.backLabel(), 'Requests');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Requests');

	// Trail still unwinds to Requests -> Overview.
	shell.back.click();
	await waitFor(() => shell.title.textContent === 'Requests' && !shell.back.disabled, 'Back to Requests');
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Overview');
});

test('direct bottom-bar navigation and external alert hashes clear the screen trail', async (t) => {
	const shell = await mountTrailShell(t);

	// Deep-link from Overview into Requests, then tap Schedule in bottom bar.
	shell.control('need:requests').click();
	await waitFor(() => shell.title.textContent === 'Requests' && !shell.back.disabled, 'Requests opened');
	assert.equal(shell.back.hidden, false);

	shell.navButton('Schedule').click();
	await waitFor(() => shell.title.textContent === 'Schedule' && !shell.refreshButton.disabled, 'Schedule via bottom bar');
	assert.equal(shell.back.hidden, true, 'direct bottom-bar tap clears trail');

	// Deep-link from Overview into Attendance, then tap More in bottom bar.
	shell.navButton('Overview').click();
	await waitFor(() => shell.control('need:attendance') !== null && !shell.refreshButton.disabled, 'Overview');
	shell.control('need:attendance').click();
	await waitFor(() => shell.title.textContent === 'Attendance' && !shell.back.disabled, 'Attendance opened');
	assert.equal(shell.back.hidden, false);

	shell.navButton('More').click();
	await waitFor(() => shell.title.textContent === 'More', 'More opened');
	assert.equal(shell.back.hidden, true);

	// Deep-link from Overview into Requests, then trigger external #messages alert hash.
	shell.navButton('Overview').click();
	await waitFor(() => shell.control('need:requests') !== null && !shell.refreshButton.disabled, 'Overview again');
	shell.control('need:requests').click();
	await waitFor(() => shell.title.textContent === 'Requests' && !shell.back.disabled, 'Requests opened again');
	assert.equal(shell.back.hidden, false);

	shell.window.location.hash = '#messages';
	shell.window.dispatchEvent(new shell.window.HashChangeEvent('hashchange'));
	await waitFor(() => shell.title.textContent === 'Notice board' && !shell.refreshButton.disabled, 'Notice board opened from alert hash');
	assert.equal(shell.back.hidden, true, 'external alert hash clears trail');
});

test('dirty-section guard runs before popping the screen trail on Back', async (t) => {
	const shell = await mountTrailShell(t);

	shell.control('need:attendance').click();
	await waitFor(() => shell.title.textContent === 'Attendance' && shell.content.querySelector('input[type="number"], input[inputmode="numeric"]') !== null && !shell.back.disabled, 'Attendance form rendered');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Overview');

	// Dirty the Attendance count input.
	const input = shell.content.querySelector('input[type="number"], input[inputmode="numeric"]');
	input.value = '88';
	input.dispatchEvent(new shell.window.Event('input', { bubbles: true }));

	// Click Back -> dirty guard dialog appears; choose Stay here.
	shell.back.click();
	await waitFor(() => shell.doc.querySelector('.clm-ops-dialog-overlay') !== null, 'dirty guard dialog');
	const stayBtn = [...shell.doc.querySelectorAll('.clm-ops-dialog-overlay button')].find((b) => /stay/i.test(b.textContent));
	assert.ok(stayBtn, 'Stay button should exist');
	stayBtn.click();
	await waitFor(() => shell.doc.querySelector('.clm-ops-dialog-overlay') === null, 'dirty guard closed');

	// Still on Attendance and trail was NOT popped.
	assert.equal(shell.title.textContent, 'Attendance');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Overview');

	// Click Back again -> choose Discard -> returns to Overview and restores focus.
	shell.back.click();
	await waitFor(() => shell.doc.querySelector('.clm-ops-dialog-overlay') !== null, 'dirty guard dialog again');
	const discardBtn = [...shell.doc.querySelectorAll('.clm-ops-dialog-overlay button')].find((b) => /discard/i.test(b.textContent));
	assert.ok(discardBtn, 'Discard button should exist');
	discardBtn.click();
	await waitFor(() => shell.title.textContent === 'Overview' && shell.control('need:attendance') !== null && !shell.refreshButton.disabled, 'returned to Overview after Discard');
	assert.equal(shell.back.hidden, true);
	assert.equal(shell.doc.activeElement, shell.control('need:attendance'));
});

test('scope refresh removing a previously visited opener tab hides Back on the active screen', async (t) => {
	let dropSwapScopes = false;
	const shell = await mountTrailShell(t, {
		answers: {
			me: () => json({
				deviceId,
				mode: 'admin',
				scopes: dropSwapScopes
					? ['schedule:read', 'assignments:self']
					: ALL_SCOPES,
				participant: { participantId: 'p-avery', displayName: 'Avery Example' },
				wpRole: 'clm_coordinator',
				wpRoleLabel: 'Coordinator',
				isAdministrator: false,
			}),
			schedule: () => {
				if (dropSwapScopes) {
					return json({ code: 'clm_mobile_scope_forbidden', message: 'Scopes changed.' }, 403);
				}
				const sched = makeScheduleWithExtraOpenParts();
				sched.canDecideAuxiliaryPioneer = false;
				return json(sched);
			},
		},
	});

	// Overview -> Requests -> Schedule
	shell.control('need:requests').click();
	await waitFor(() => shell.title.textContent === 'Requests' && shell.content.textContent.includes('Ada Example') && !shell.back.disabled, 'Requests opened');
	const showInScheduleBtn = [...shell.content.querySelectorAll('button')].find((b) => b.textContent === 'Show in schedule');
	showInScheduleBtn.click();
	await waitFor(() => shell.title.textContent === 'Schedule' && !shell.refreshButton.disabled, 'Schedule opened');
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.back.getAttribute('aria-label'), 'Back to Requests');

	// Scope refresh drops swap scopes -> Requests tab is removed -> Back hides on Schedule.
	dropSwapScopes = true;
	shell.refreshButton.click();
	await waitFor(
		() => shell.back.hidden === true && !shell.refreshButton.disabled,
		() => `Back hidden after Requests tab removed (back.hidden=${shell.back.hidden}, aria=${shell.back.getAttribute('aria-label')}, nav=${shell.nav.textContent}, disabled=${shell.refreshButton.disabled})`
	);
	assert.equal(shell.title.textContent, 'Schedule');
});
