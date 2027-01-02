// Node-native JSDOM tests for Admin Schedule week/edit/undo/history/notices/hospitality,
// Admin Requests tab, and Admin Overview self-service parity; avoids Vitest discovery.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { coreWithoutSharedUiBuilders } from './support/older-core.mjs';
import { countRequests } from './support/open-requests.mjs';

const scheduleFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-schedule-v2.json', import.meta.url),
	'utf8'
));
const requestsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-publisher-requests-v1.json', import.meta.url),
	'utf8'
));
const meetingsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-field-service-meetings-v1.json', import.meta.url),
	'utf8'
));
const inboxFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-inbox-v1.json', import.meta.url),
	'utf8'
));

const origin = 'https://example.test';
const deviceId = 'admin-device-parity-1';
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

/** [olderCore]: the core of a page opened before the shared UI builders moved into it (see support/older-core.mjs). */
async function loadAdminWebApp(t, olderCore = false) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-sched-req-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		olderCore
			? writeFile(join(directory, 'core'), await coreWithoutSharedUiBuilders(), 'utf8')
			: copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

async function mountParityShell(t, { fetchHandler, scopes = SCOPES, olderCore = false }) {
	const admin = await loadAdminWebApp(t, olderCore);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-admin-panel" hidden>
			<header><button id="clm-admin-back" type="button" hidden><span>More</span></button><h1 id="clm-admin-title"></h1><p id="clm-admin-status"></p><button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button><button id="clm-admin-refresh" type="button"></button></header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });
	const open = countRequests(t);
	const previous = new Map();
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Element: dom.window.Element,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		fetch: open.counted(async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const body = options.body ? JSON.parse(String(options.body)) : null;
			return fetchHandler({ route, method: options.method || 'GET', query: Object.fromEntries(parsed.searchParams.entries()), body });
		}),
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	const keyPair = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const messages = [];
	let session = {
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
		privateKey: keyPair.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.227',
		helpers: { element: (tag, cls, text = '') => { const el = dom.window.document.createElement(tag); if (cls) el.className = cls; if (text) el.textContent = text; return el; }, showMessage: (txt) => messages.push(txt) },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	});
	t.after(async () => {
		try {
			shell.unmount();
			// What is still being asked is answered while the page's globals are there.
			await open.ended();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});
	return {
		dom,
		shell,
		messages,
		content: dom.window.document.querySelector('#clm-admin-content'),
		back: dom.window.document.querySelector('#clm-admin-back'),
		nav: dom.window.document.querySelector('#clm-admin-nav'),
		button: (text) => [...dom.window.document.querySelectorAll('button')].find((b) => b.textContent === text),
		clickNav: (label) => [...dom.window.document.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes(label)).click(),
	};
}

test('Admin Schedule defaults Edit mode off, navigates weeks, supports Undo & Change history restore, handles notices & talk hospitality', async (t) => {
	const week2 = structuredClone(scheduleFixture.weeks[0]);
	week2.id = 'week-fixture-2';
	week2.meetingDate = '2030-01-15';
	week2.weekendDate = '2030-01-19';
	week2.nominalMeetingDate = '2030-01-15';
	week2.parts[0].id = 'part-chairman-2';
	week2.parts[0].assignmentSlots[0].assignment.id = 'assignment-chairman-2';

	const talk2 = {
		...structuredClone(scheduleFixture.publicTalks[0]),
		id: 'talk-visiting-1',
		date: '2030-01-12',
		isLocal: false,
		speakerParticipantId: null,
		speakerName: 'Visiting Brother',
		hospitality: {
			arranged: false,
			mine: false,
			canOffer: true,
			hostName: null,
			groups: [],
		},
	};
	const liveSchedule = {
		...structuredClone(scheduleFixture),
		weeks: [structuredClone(scheduleFixture.weeks[0]), week2],
		publicTalks: [talk2],
		publisherNotices: [structuredClone(requestsFixture.requests.publisherNotices[0])],
	};
	liveSchedule.weeks[0].parts[0].assignmentSlots[0].assignment.id = requestsFixture.requests.publisherNotices[0].target.replace('meeting:', '');

	const calls = [];
	const stateToken1 = 'c'.repeat(64);
	const stateToken2 = 'd'.repeat(64);
	const harness = await mountParityShell(t, {
		fetchHandler: async ({ route, method, body }) => {
			calls.push({ route, method, body });
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: SCOPES,
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: { participantId: 'participant-chairman', displayName: 'Alex Example' },
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'assignments') {
				return json({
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
						revision: 'b'.repeat(64),
						items: [],
					},
				});
			}
			if (route === 'schedule') return json(liveSchedule);
			if (route === 'support-roster/candidates') {
				return json({ candidates: [{ id: 'participant-support', displayName: 'Jordan Example' }, { id: 'participant-new', displayName: 'Casey Example' }] });
			}
			if (route === 'support-roster/assignment-slots' && method === 'PUT') {
				return json({ assignment: { revisionId: 'rev-sup-1', stateToken: stateToken1 } });
			}
			if (route === 'weeks/week-fixture-1/revisions') {
				return json({
					stateToken: stateToken1,
					revisions: [{ id: 'rev-wk-1', action: 'before_reassign', actorName: 'Chris Coordinator', createdAt: '2030-01-07 09:00:00', assignmentCount: 5, restorable: true }],
				});
			}
			if (route === 'support-roster/revisions') {
				return json({ stateToken: stateToken1, revisions: [] });
			}
			if (route === 'service-schedule/revisions') {
				return json({ stateToken: stateToken1, revisions: [] });
			}
			if (route === 'support-roster/revisions/rev-sup-1/restore' && method === 'POST') {
				return json({ checkpointRevisionId: 'rev-sup-undo', stateToken: stateToken2 });
			}
			if (route === 'weeks/week-fixture-1/revisions/rev-wk-1/restore' && method === 'POST') {
				return json({ checkpointRevisionId: 'rev-wk-undo', stateToken: stateToken2 });
			}
			if (route === `assignment-notices/${requestsFixture.requests.publisherNotices[0].id}/handled` && method === 'POST') {
				liveSchedule.publisherNotices = [];
				return json({ publisherNotices: [] });
			}
			if (route === 'public-talks/talk-visiting-1/hospitality' && method === 'POST') {
				talk2.hospitality = { ...talk2.hospitality, arranged: body.offer, mine: body.offer, hostName: body.offer ? 'Alex Example' : null };
				return json({ ok: true });
			}
			return json({ message: `Unhandled route ${route}` }, 404);
		},
	});

	harness.clickNav('Schedule');
	await waitFor(() => harness.content.querySelector('.clm-schedule-week-bar') !== null, 'schedule week bar');

	// Week filter shows week 1 only, hides week 2 until Next week is tapped.
	assert.equal(harness.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-chairman-2"]'), null);
	// Edit mode is OFF by default so Change/Assign buttons stay hidden.
	assert.equal(harness.content.querySelector('[data-clm-schedule-edit-mode="1"]')?.checked, false);
	assert.equal(harness.content.querySelector('[data-clm-schedule-anchor^="support:"] button'), null);
	// Notice from publisher renders both at top and inline on row.
	assert.ok(harness.content.querySelector('[data-clm-publisher-notices="1"]'));
	assert.ok(harness.content.textContent.includes('Can’t do this part'));

	// Mark notice handled right from Schedule.
	[...harness.content.querySelector('[data-clm-publisher-notices="1"]').querySelectorAll('button')].find((b) => b.textContent === 'Mark handled').click();
	await waitFor(() => harness.content.querySelector('[data-clm-publisher-notices="1"]') === null, 'publisher notice cleared');

	// Hospitality offer on visiting talk card right from Schedule.
	harness.button('Provide hospitality').click();
	await waitFor(() => harness.dom.window.document.querySelector('.clm-admin-dialog') !== null, 'hospitality confirm');
	[...harness.dom.window.document.querySelectorAll('.clm-admin-dialog button')].find((b) => b.textContent === 'Provide hospitality').click();
	await waitFor(() => calls.some((c) => c.route === 'public-talks/talk-visiting-1/hospitality' && c.body.offer === true), 'hospitality saved');
	// The page waits for the answer before anything else can be pressed.
	await waitFor(() => harness.messages.includes('Hospitality offer recorded. Thank you!'), 'hospitality answered');

	// Toggle Edit mode ON, make support swap, verify Undo banner appears & restores.
	const editSwitch = harness.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	editSwitch.checked = true;
	editSwitch.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	const supportRowBtn = harness.content.querySelector('[data-clm-schedule-anchor^="support:"] button');
	assert.ok(supportRowBtn, 'swap buttons appear when Edit mode is on');
	supportRowBtn.click();
	await waitFor(() => harness.dom.window.document.querySelectorAll('input[type="radio"]').length === 2, 'candidates loaded');
	[...harness.dom.window.document.querySelectorAll('input[type="radio"]')].find((r) => r.value === 'participant-new').click();
	harness.button('Review change').click();
	await waitFor(() => harness.button('Save change') !== undefined, 'review confirm');
	harness.button('Save change').click();
	await waitFor(() => harness.content.querySelector('[data-clm-schedule-undo="1"]') !== null, 'Undo banner shown after swap');

	harness.content.querySelector('[data-clm-schedule-undo="1"] button').click();
	await waitFor(() => calls.some((c) => c.route === 'support-roster/revisions/rev-sup-1/restore' && c.body.expectedToken === stateToken1), 'Undo called restore');
	await waitFor(() => harness.messages.includes('Change undone.'), 'Undo answered');

	// Change history chooser opens, fetches week revisions, and restores version.
	harness.button('Change history').click();
	await waitFor(() => harness.dom.window.document.querySelector('.clm-admin-dialog')?.textContent.includes('Which history?'), 'history chooser');
	[...harness.dom.window.document.querySelectorAll('.clm-admin-dialog button')].find((b) => b.textContent.includes('week of')).click();
	await waitFor(() => harness.dom.window.document.querySelector('.clm-revision-list') !== null, 'week revisions loaded');
	[...harness.dom.window.document.querySelectorAll('.clm-admin-dialog button')].find((b) => b.textContent === 'Restore this version').click();
	await waitFor(() => harness.button('Restore version') !== undefined, 'restore confirm');
	harness.button('Restore version').click();
	await waitFor(() => calls.some((c) => c.route === 'weeks/week-fixture-1/revisions/rev-wk-1/restore'), 'week revision restored');
	await waitFor(() => harness.messages.includes('Earlier schedule version restored.'), 'restore answered');

	// Next week stepper shows week 2's row.
	harness.content.querySelector('[data-clm-schedule-week="next"]').click();
	assert.ok(harness.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-chairman-2"]'));
});

test('Admin Requests tab lists open & handled notices, jumps to Schedule week, returns via Back, and marks handled', async (t) => {
	const weekLate = structuredClone(scheduleFixture.weeks[0]);
	weekLate.id = 'week-fixture-late';
	weekLate.meetingDate = '2030-01-17';
	weekLate.weekendDate = '2030-01-19';
	weekLate.parts[0].assignmentSlots[0].assignment.id = 'assignment-7';

	const openFeed = structuredClone(requestsFixture.requests);
	const calls = [];
	const harness = await mountParityShell(t, {
		scopes: [...SCOPES, 'participants:read'],
		fetchHandler: async ({ route, method }) => {
			calls.push({ route, method });
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: [...SCOPES, 'participants:read'],
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: null,
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') {
				return json({
					...structuredClone(scheduleFixture),
					weeks: [structuredClone(scheduleFixture.weeks[0]), weekLate],
				});
			}
			if (route === 'assignment-notices' && method === 'GET') return json(openFeed);
			if (route === 'assignment-notices/notice-open-1/handled' && method === 'POST') {
				openFeed.publisherNotices = openFeed.publisherNotices.filter((n) => n.id !== 'notice-open-1');
				return json({ publisherNotices: openFeed.publisherNotices });
			}
			return json({}, 404);
		},
	});

	// With Schedule + People + More, Requests sits inside More.
	harness.clickNav('More');
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="requests"]') !== null, 'Requests in More');
	harness.content.querySelector('[data-clm-more-target="requests"]').click();
	await waitFor(() => harness.content.textContent.includes('Ada Example'), 'Requests feed rendered');
	assert.ok(harness.content.textContent.includes('3 open requests'));
	assert.ok(harness.content.textContent.includes('Handled by Chris Coordinator'));

	// Show in schedule jumps directly to week of 17 Jan 2030 and focuses assignment-7, with Back returning to Requests.
	const showBtns = [...harness.content.querySelectorAll('button')].filter((b) => b.textContent === 'Show in schedule');
	showBtns[0].click();
	await waitFor(() => harness.content.querySelector('[data-clm-schedule-anchor="meeting:assignment-7"]') !== null, 'Schedule jumped to notice week');
	assert.equal(harness.back.hidden, false);
	assert.equal(harness.back.textContent, 'Requests');
	harness.back.click();
	await waitFor(() => harness.content.textContent.includes('Ada Example'), 'Back returned to Requests');

	// Mark handled updates Requests list.
	[...harness.content.querySelectorAll('button')].filter((b) => b.textContent === 'Mark handled')[0].click();
	await waitFor(() => calls.some((c) => c.route === 'assignment-notices/notice-open-1/handled' && c.method === 'POST'), 'Mark handled sent');
	await waitFor(() => harness.content.textContent.includes('2 open requests'), 'Requests count updated');
});

test('Admin Requests: a prayer of a livestream is under Livestream, open and handled, and opens at its row', async (t) => {
	const { planner, noticeTargets } = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-livestream-weekend-v1.json', import.meta.url), 'utf8'));
	const [talk] = scheduleFixture.publicTalks;
	const feed = structuredClone(requestsFixture.requests);
	const prayer = (notice, target, role) => ({ ...notice, kind: 'public_talk', target, date: talk.date, part: 'Special program', role });
	feed.publisherNotices = [prayer(feed.publisherNotices[0], noticeTargets[0], 'Opening prayer')];
	feed.handledNotices = [prayer(feed.handledNotices[0], noticeTargets[1], 'Closing prayer')];
	const scopes = [...SCOPES, 'participants:read'];
	const harness = await mountParityShell(t, {
		scopes,
		fetchHandler: async ({ route }) => {
			if (route === 'me') return json({ deviceId, mode: 'admin', scopes, wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false, participant: null });
			if (route === 'schedule') return json({ ...structuredClone(scheduleFixture), publicTalks: [{ ...planner, date: talk.date }] });
			if (route === 'assignment-notices') return json(feed);
			return json({}, 404);
		},
	});
	harness.clickNav('More');
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="requests"]') !== null, 'Requests in More');
	harness.content.querySelector('[data-clm-more-target="requests"]').click();
	await waitFor(() => harness.content.textContent.includes('1 open request'), 'the requests');
	assert.ok(harness.content.textContent.includes('Branch programme: 1'), harness.content.textContent);
	const cards = [...harness.content.querySelectorAll('article')].map((card) => card.textContent);
	assert.equal(cards.length, 2);
	for (const card of cards) assert.match(card, /^Branch programme \u2022 /);
	assert.equal(harness.content.textContent.includes('Public talk'), false);
	[...harness.content.querySelectorAll('button')].find((button) => button.textContent === 'Show in schedule').click();
	await waitFor(() => harness.content.querySelector(`[data-clm-schedule-anchor="${noticeTargets[0]}"]`) !== null, 'the prayer in the schedule');
});

test('Admin Requests: a brother who can\'t make a field service meeting leads to Change overseer on that date', async (t) => {
	const scopes = [...SCOPES, 'field-service:read', 'field-service:write'];
	const bundle = structuredClone(meetingsFixture.bundle);
	const notice = structuredClone(requestsFixture.requests.publisherNotices[2]);
	notice.target = 'fsm:fsm-arr-sat-1:2027-01-16';
	const puts = [];
	const scheduleReads = [];
	const unread = { ...structuredClone(inboxFixture.requestNotices.items[0]), category: 'field_service', body: 'Alan Elder can\u2019t do Field service meeting.' };
	const harness = await mountParityShell(t, {
		scopes,
		fetchHandler: async ({ route, method, body }) => {
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes, wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false, participant: null });
			}
			if (route === 'assignment-notices' && method === 'GET') return json({ ...structuredClone(requestsFixture.requests), publisherNotices: [notice] });
			// WordPress leaves the notice out of the Inbox too once another brother has the date.
			if (route === 'inbox') return json({ items: puts.length === 0 ? [unread] : [], unreadCount: puts.length === 0 ? 1 : 0, version: (puts.length === 0 ? 'a' : 'b').repeat(64) });
			if (route === 'field-service-meetings' && method === 'GET') return json(bundle);
			if (route === 'field-service-meetings/dates' && method === 'PUT') {
				puts.push(body);
				return json({ ok: true });
			}
			if (route === 'schedule') {
				scheduleReads.push(puts.length);
				// Once another brother has the date, WordPress no longer lists the notice.
				return json({ ...structuredClone(scheduleFixture), canManageFieldServiceMeetings: true, auxiliaryPioneerOpenCount: 0, publisherNotices: puts.length === 0 ? [notice] : [] });
			}
			return json({}, 404);
		},
	});
	const button = (text, root = harness.content) => [...root.querySelectorAll('button')].find((entry) => entry.textContent === text);
	const badge = harness.dom.window.document.querySelector('#clm-admin-inbox-badge');
	await waitFor(() => badge.textContent === '1' && !badge.hidden, 'the bell');
	harness.clickNav('More');
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="requests"]') !== null, 'Requests in More');
	harness.content.querySelector('[data-clm-more-target="requests"]').click();
	await waitFor(() => harness.content.textContent.includes(notice.part), 'the notice');
	assert.ok(harness.content.textContent.includes('Field service meeting: 1'));
	assert.equal(button('Show in schedule'), undefined, 'the schedule does not hold these meetings');

	button('Change overseer').click();
	const dialog = () => harness.dom.window.document.querySelector('.clm-admin-dialog');
	await waitFor(() => dialog() !== null, 'the dialog on that date');
	assert.equal(dialog().querySelector('[data-clm-fsm-overseer-date]').value, bundle.meetings[0].key);
	const brother = dialog().querySelector('[data-clm-fsm-overseer]');
	brother.value = 'participant-elder-3';
	brother.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	button('Save', dialog()).click();
	await waitFor(() => puts.length === 1, 'the save');
	assert.deepEqual(puts[0], { arrangementId: 'fsm-arr-sat-1', date: '2027-01-16', conductorParticipantId: 'participant-elder-3' });

	// The number of open requests is read again: it is not shown as it was before the change.
	const waiting = () => harness.content.querySelector('[data-clm-more-target="requests"] .clm-more-status')?.textContent ?? null;
	await waitFor(() => dialog() === null, 'the dialog to close');
	// The bottom bar waits until the list has loaded again.
	const more = () => [...harness.nav.querySelectorAll('button')].find((entry) => entry.textContent.includes('More'));
	await waitFor(() => more()?.disabled === false, 'the bottom bar');
	more().click();
	await waitFor(() => waiting() !== null, 'More');
	assert.notEqual(waiting(), '1 waiting');
	await waitFor(() => scheduleReads.includes(1), 'the schedule read again after the change');
	await waitFor(() => waiting() === 'None waiting', `no request left, not ${waiting()}`);
	// Neither does the bell go on counting the request.
	await waitFor(() => badge.hidden, 'the bell without a number');
});

test('Admin Requests: Change overseer opens nothing over the message when the meetings can\'t be loaded', async (t) => {
	const scopes = [...SCOPES, 'field-service:read', 'field-service:write'];
	const notice = { ...structuredClone(requestsFixture.requests.publisherNotices[2]), target: 'fsm:fsm-arr-sat-1:2027-01-16' };
	let down = false;
	const harness = await mountParityShell(t, {
		scopes,
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes, wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false, participant: null });
			}
			if (route === 'assignment-notices' && method === 'GET') return json({ ...structuredClone(requestsFixture.requests), publisherNotices: [notice] });
			if (route === 'field-service-meetings' && method === 'GET') return down ? json({ code: 'internal_error', message: 'WordPress is busy.' }, 503) : json(meetingsFixture.bundle);
			if (route === 'schedule') return json({ ...structuredClone(scheduleFixture), canManageFieldServiceMeetings: true, auxiliaryPioneerOpenCount: 0, publisherNotices: [notice] });
			return json({}, 404);
		},
	});
	const button = (text) => [...harness.content.querySelectorAll('button')].find((entry) => entry.textContent === text);
	const dialog = () => harness.dom.window.document.querySelector('.clm-admin-dialog');
	// The meetings were read once, earlier.
	await harness.shell.showTab('field-service-meetings');
	await waitFor(() => harness.content.textContent.includes('Repeating meetings'), 'the meetings');
	await harness.shell.showTab('requests');
	await waitFor(() => button('Change overseer') !== undefined, 'the notice');
	down = true;
	const said = harness.messages.length;
	button('Change overseer').click();
	await waitFor(() => harness.messages.slice(said).some((text) => text.includes('WordPress is busy.')), 'the message');
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(dialog(), null, 'not the list from before');

	// Once they load again, it opens on that date.
	down = false;
	await harness.shell.showTab('requests');
	await waitFor(() => button('Change overseer') !== undefined, 'the notice again');
	button('Change overseer').click();
	await waitFor(() => dialog() !== null, 'the dialog');
});

test('Admin Overview: the conductor of a field service meeting says he can\'t make it, and takes it back', async (t) => {
	const [own, , cancelled, others] = structuredClone(meetingsFixture.assignmentsYouConduct.fieldServiceMeetings);
	const target = own.noticeTarget;
	let notices = [];
	const posts = [];
	const harness = await mountParityShell(t, {
		scopes: ['schedule:read', 'assignments:self'],
		fetchHandler: async ({ route, method, body }) => {
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes: ['schedule:read', 'assignments:self'], wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false, participant: { participantId: 'participant-elder-1', displayName: 'Alan Elder' } });
			}
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'assignments') {
				return json({
					from: '2027-01-09',
					to: '2027-04-30',
					overview: { contractVersion: 1, generatedAt: '2027-01-11T08:30:00+02:00', from: '2027-01-09', to: '2027-04-30', today: '2027-01-11', weekStart: '2027-01-11', weekEnd: '2027-01-17', timezone: 'Africa/Johannesburg', revision: 'b'.repeat(64), items: [] },
					fieldServiceMeetings: [own, cancelled, others],
					selfService: { today: '2027-01-11', awayDates: true, noticeMinDays: 3, reasonMaxLength: 200, noticeTargets: meetingsFixture.cannotMakeIt.noticeTargets, notices },
				});
			}
			if (route === 'assignment-notices' && method === 'POST') {
				posts.push(body);
				notices = [{ id: 'own-notice-1', target, date: own.date, status: 'sent', sentAt: '2027-01-11T09:00:00Z', withdrawUntil: '2027-01-12' }];
				return json({ notices });
			}
			if (route === 'assignment-notices/own-notice-1/withdraw' && method === 'POST') {
				notices = [];
				return json({ notices });
			}
			return json({}, 404);
		},
	});
	const dialog = () => harness.dom.window.document.querySelector('.clm-admin-dialog');
	const button = (text) => [...(dialog()?.querySelectorAll('button') ?? [])].find((entry) => entry.textContent === text) ?? null;
	const row = (meeting) => harness.content.querySelector(`[data-clm-overview-control="own:meeting:${meeting.key}"]`);
	const openRow = async (meeting) => {
		await waitFor(() => row(meeting) !== null && !row(meeting).disabled, `the row of ${meeting.date}`);
		row(meeting).click();
	};
	for (const meeting of [cancelled, others]) {
		await openRow(meeting);
		assert.equal(button('Can\u2019t make it?'), null, `${meeting.date} is not his to answer for`);
		button('Close').click();
	}
	await openRow(own);
	assert.match(dialog().textContent, /You conduct/);
	button('Can\u2019t make it?').click();
	assert.equal(dialog().querySelector('h2').textContent, 'Can\u2019t make it?');
	assert.match(dialog().textContent, /Field service meeting \(Group 1, 08:30\) on /);
	dialog().querySelector('textarea').value = meetingsFixture.cannotMakeIt.request.reason;
	dialog().querySelector('form').dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => dialog() === null, 'the notice to be sent');
	assert.deepEqual(posts, [meetingsFixture.cannotMakeIt.request]);
	await openRow(own);
	assert.match(dialog().textContent, /Notice sent to scheduler\./);
	assert.equal(button('Can\u2019t make it?'), null);
	button('I can do it after all').click();
	assert.equal(dialog().querySelector('h2').textContent, 'Withdraw your notice?');
	button('I can do it after all').click();
	await waitFor(() => dialog() === null, 'the notice to be taken back');
	await openRow(own);
	assert.ok(button('Can\u2019t make it?'));
});

test('Admin Overview renders moved/circuit badges, More has Away dates, and the part has Can\'t do this part? / Withdraw', async (t) => {
	const itemId = 'meeting:a-self-1';
	const state = {
		notices: [],
		periods: [{ key: 'f'.repeat(64), start: '2030-02-01', end: '2030-02-03', days: 'both', note: 'Break', addedInApp: true }],
	};
	const calls = [];
	const harness = await mountParityShell(t, {
		scopes: ['schedule:read', 'assignments:self'],
		fetchHandler: async ({ route, method, body }) => {
			calls.push({ route, method, body });
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: ['schedule:read', 'assignments:self'],
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: { participantId: 'participant-chairman', displayName: 'Alex Example' },
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'assignments') {
				return json({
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
						revision: 'b'.repeat(64),
						items: [{
							id: itemId,
							occurrenceDate: '2030-01-15',
							type: 'meeting_part',
							title: 'Bible reading',
							role: 'reader',
							roleLabel: 'Reader',
							status: 'active',
							contextLabel: null,
							previousDate: '2030-01-16',
							rescheduled: true,
							circuitVisit: true,
							bucket: 'upcoming',
							revision: 'b'.repeat(64),
						}],
					},
					selfService: {
						today: '2030-01-07',
						awayDates: true,
						noticeMinDays: 3,
						reasonMaxLength: 200,
						noticeTargets: { [itemId]: { until: '2030-01-12' } },
						notices: state.notices,
					},
				});
			}
			if (route === 'away-dates' && method === 'GET') {
				return json({ today: '2030-01-07', latestStart: '2032-01-07', maxLengthDays: 366, noteMaxLength: 200, canAdd: true, periods: state.periods });
			}
			if (route === 'away-dates' && method === 'POST') {
				state.periods.push({ key: 'e'.repeat(64), start: body.start, end: body.end, days: body.days, note: body.note, addedInApp: true });
				return json({ today: '2030-01-07', latestStart: '2032-01-07', maxLengthDays: 366, noteMaxLength: 200, canAdd: true, periods: state.periods });
			}
			if (route === 'assignment-notices' && method === 'POST') {
				state.notices = [{ id: 'own-notice-1', target: itemId, date: '2030-01-15', status: 'sent', sentAt: '2030-01-07T09:00:00Z', withdrawUntil: '2030-01-08' }];
				return json({ notices: state.notices });
			}
			if (route === 'assignment-notices/own-notice-1/withdraw' && method === 'POST') {
				state.notices = [];
				return json({ notices: [] });
			}
			return json({}, 404);
		},
	});

	// Open the row to view the part in full & its badges.
	const openPart = async () => {
		harness.clickNav('Overview');
		const row = () => harness.content.querySelector(`[data-clm-overview-control="own:part:${itemId}"]`);
		await waitFor(() => row() !== null && !row().disabled, 'admin overview loaded');
		row().click();
	};
	const openDialog = () => harness.dom.window.document.querySelector('.clm-admin-dialog');
	await openPart();
	assert.ok(openDialog().textContent.includes('Circuit overseer visit.'));
	assert.ok(openDialog().textContent.includes('Moved from'));
	harness.button('Close').click();

	// Away dates dialog adds a period.
	harness.clickNav('More');
	harness.content.querySelector('[data-clm-more-target="away-dates"]').click();
	await waitFor(() => harness.dom.window.document.querySelector('.clm-away-list') !== null, 'away dates dialog loaded');
	const dialog = harness.dom.window.document.querySelector('.clm-admin-dialog');
	dialog.querySelector('textarea').value = 'Work travel';
	dialog.querySelector('form').dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => calls.some((c) => c.route === 'away-dates' && c.method === 'POST' && c.body.note === 'Work travel'), 'away dates posted');
	// Close waits for the answer.
	await waitFor(() => harness.messages.includes('Away dates saved.'), 'away dates answered');
	[...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Close').click();

	// Can't do this part? sends notice, then I can do it after all withdraws it.
	await openPart();
	harness.button('Can’t do this part?').click();
	await waitFor(() => harness.button('Tell the scheduler') !== undefined, 'notice dialog opened');
	harness.dom.window.document.querySelector('.clm-admin-dialog textarea').value = 'Out of town';
	harness.dom.window.document.querySelector('.clm-admin-dialog form').dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => harness.messages.includes('Notice sent to the scheduler.') && openDialog() === null, 'notice answered');
	await openPart();
	await waitFor(() => harness.button('I can do it after all') !== undefined, 'withdraw button appeared');
	harness.button('I can do it after all').click();
	await waitFor(() => harness.dom.window.document.querySelector('.clm-admin-dialog') !== null, 'withdraw confirm');
	[...harness.dom.window.document.querySelectorAll('.clm-admin-dialog button')].find((b) => b.textContent === 'I can do it after all').click();
	await waitFor(() => calls.some((c) => c.route === 'assignment-notices/own-notice-1/withdraw' && c.method === 'POST'), 'notice withdrawn');
});

test('with a core from before the shared UI builders, Away dates under More still lists, adds and removes away dates', async (t) => {
	const removable = { key: 'f'.repeat(64), start: '2030-02-01', end: '2030-02-03', days: 'both', note: 'Break', addedInApp: true };
	const recorded = { start: '2030-03-05', end: '2030-03-05', days: 'midweek', note: null, addedInApp: false };
	let periods = [removable, recorded];
	const away = (canAdd = true) => ({ today: '2030-01-07', latestStart: '2032-01-07', maxLengthDays: 366, noteMaxLength: 200, canAdd, periods });
	const calls = [];
	const harness = await mountParityShell(t, {
		olderCore: true,
		scopes: ['schedule:read', 'assignments:self'],
		fetchHandler: async ({ route, method, body }) => {
			calls.push({ route, method, body });
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: ['schedule:read', 'assignments:self'],
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: { participantId: 'participant-chairman', displayName: 'Alex Example' },
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'assignments') {
				return json({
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
						revision: 'b'.repeat(64),
						items: [],
					},
					selfService: { today: '2030-01-07', awayDates: true, noticeMinDays: 3, reasonMaxLength: 200, noticeTargets: {}, notices: [] },
				});
			}
			if (route === 'away-dates' && method === 'GET') return json(away());
			if (route === 'away-dates' && method === 'POST') {
				periods = [...periods, { key: 'e'.repeat(64), ...body, addedInApp: true }];
				return json(away());
			}
			if (route === 'away-dates/remove' && method === 'POST') {
				periods = periods.filter((period) => period.key !== body.key);
				// The publisher link ended meanwhile: no more can be added.
				return json(away(false));
			}
			return json({}, 404);
		},
	});
	const doc = harness.dom.window.document;
	const dialog = () => doc.querySelector('.clm-admin-dialog');
	const dialogButton = (text) => [...(dialog()?.querySelectorAll('button') ?? [])].find((b) => b.textContent === text);
	const rows = () => [...dialog().querySelectorAll('.clm-away-list article')].map((row) => [...row.children].map((node) => node.textContent));
	const field = (label) => [...dialog().querySelectorAll('label.clm-app-field')]
		.find((node) => node.querySelector('span')?.textContent === label)?.querySelector('input, select, textarea');
	const friendly = (iso) => new Intl.DateTimeFormat(undefined, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' })
		.format(new Date(`${iso}T12:00:00Z`));
	const range = `${friendly('2030-02-01')} – ${friendly('2030-02-03')}`;

	await waitFor(() => harness.content.querySelector('.clm-glance-card') !== null, 'admin overview loaded');
	harness.clickNav('More');
	harness.content.querySelector('[data-clm-more-target="away-dates"]').click();
	await waitFor(() => Boolean(dialog()?.querySelector('.clm-away-list')), 'the away dates dialog');
	assert.ok(dialog().textContent.includes('Add the days you’ll be away so planners avoid giving you new parts then. Any parts you already have stay yours until a planner replaces you.'));
	assert.deepEqual(rows(), [
		[range, 'Both meetings', 'Break', 'Remove'],
		[friendly('2030-03-05'), 'Midweek meeting only', 'Recorded in WordPress.'],
	]);

	// The form to add more, as before.
	assert.equal(dialog().querySelector('form h3').textContent, 'Add away dates');
	const start = field('First day away');
	assert.deepEqual([start.min, start.max, start.value, start.required], ['2030-01-07', '2032-01-07', '2030-01-07', true]);
	const end = field('Last day away');
	assert.deepEqual([end.min, end.value], ['2030-01-07', '2030-01-07']);
	const days = field('Meetings missed');
	assert.deepEqual([...days.options].map((option) => option.textContent), ['Both meetings', 'Midweek meeting only', 'Weekend meeting only']);
	const note = field('Note (optional, up to 200 characters)');
	assert.equal(note.maxLength, 200);
	end.value = '2030-01-09';
	days.value = 'weekend';
	note.value = '  Work travel  ';
	dialog().querySelector('form').dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => harness.messages.includes('Away dates saved.'), 'away dates saved');
	assert.deepEqual(calls.filter((c) => c.route === 'away-dates' && c.method === 'POST').map((c) => c.body), [
		{ start: '2030-01-07', end: '2030-01-09', days: 'weekend', note: 'Work travel' },
	]);
	assert.equal(rows().length, 3, 'the list WordPress answered with');
	assert.deepEqual(rows()[2].slice(1), ['Weekend meeting only', 'Work travel', 'Remove']);

	// Remove asks first, then shows the list WordPress has now.
	dialogButton('Remove').click();
	await waitFor(() => dialogButton('Remove away dates') !== undefined, 'the removal confirmation');
	assert.ok(dialog().textContent.includes(`Remove ${range} (both meetings)?`));
	dialogButton('Remove away dates').click();
	await waitFor(() => harness.messages.includes('Away dates removed.') && Boolean(dialog()?.querySelector('.clm-away-list')), 'the list again');
	assert.deepEqual(calls.filter((c) => c.route === 'away-dates/remove').map((c) => c.body), [{ key: 'f'.repeat(64) }]);
	assert.deepEqual(rows().map((row) => row[1]), ['Midweek meeting only', 'Weekend meeting only']);
	assert.equal(dialog().querySelector('form'), null);
	assert.ok(dialog().textContent.includes('Away dates can only be added for an active publisher link.'));
});

test('Changing a service duty sends the group of whoever gets it, and no person for a cart group', async (t) => {
	const lead = structuredClone(scheduleFixture.serviceAssignments[0]);
	const cart = {
		...structuredClone(lead),
		id: 'service-fixture-cart',
		kind: 'cart_group',
		kindLabel: 'Cart group',
		slotKey: '2030-W02-cart',
		date: '2030-01-12',
		participantId: null,
		participantName: null,
		version: 5,
	};
	const schedule = { ...structuredClone(scheduleFixture), serviceAssignments: [lead, cart] };
	const names = {
		weekday_group_lead: [
			{ id: 'participant-same', displayName: 'Robin Example', groupId: 1, workedPreviousWeek: false },
			{ id: 'participant-other', displayName: 'Casey Example', groupId: 2, workedPreviousWeek: false },
		],
		cart_group: [
			{ id: '1', displayName: 'Group One', groupId: 1, workedPreviousWeek: false },
			{ id: '2', displayName: 'Group Two', groupId: 2, workedPreviousWeek: false },
		],
	};
	const sent = [];
	const harness = await mountParityShell(t, {
		fetchHandler: async ({ route, method, query, body }) => {
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: SCOPES,
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: null,
				});
			}
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'schedule') return json(schedule);
			if (route === 'service-schedule/candidates') return json({ candidates: names[query.kind] });
			if (route === 'service-schedule/assignment-slots' && method === 'PUT') {
				sent.push(body);
				return json({ success: true });
			}
			return json({ message: `Unhandled route ${route}` }, 404);
		},
	});
	const page = harness.dom.window.document;
	harness.clickNav('Schedule');
	await waitFor(() => harness.content.querySelector('.clm-schedule-week-bar') !== null, 'schedule week bar');
	const editSwitch = harness.content.querySelector('[data-clm-schedule-edit-mode="1"]');
	editSwitch.checked = true;
	editSwitch.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	const open = async (id) => {
		await waitFor(() => harness.content.querySelector(`[data-clm-schedule-anchor="service:${id}"] button:not(:disabled)`) !== null, 'the duty can be changed');
		harness.content.querySelector(`[data-clm-schedule-anchor="service:${id}"] button`).click();
		await waitFor(() => page.querySelectorAll('input[name="clm-swap-candidate"]').length === 2, 'who can do it');
	};
	const choose = async (id, candidate) => {
		const before = sent.length;
		await open(id);
		page.querySelector(`input[name="clm-swap-candidate"][value="${candidate}"]`).click();
		harness.button('Review change').click();
		await waitFor(() => harness.button('Save change') !== undefined, 'the review step');
		harness.button('Save change').click();
		await waitFor(() => sent.length === before + 1 && page.querySelector('.clm-admin-dialog') === null, 'the saved change');
	};

	await choose(lead.id, 'participant-other');
	assert.deepEqual(sent.at(-1), {
		kind: 'weekday_group_lead',
		date: lead.date,
		groupId: 2,
		participantId: 'participant-other',
		expectedVersion: 3,
		clear: false,
		expectedToken: lead.expectedToken,
	});
	await choose(lead.id, 'participant-same');
	assert.equal(sent.at(-1).groupId, 1);

	await choose(cart.id, '2');
	assert.deepEqual(sent.at(-1), {
		kind: 'cart_group',
		date: cart.date,
		groupId: 2,
		participantId: null,
		expectedVersion: 5,
		clear: false,
		expectedToken: cart.expectedToken,
	});

	// Clearing still names the group that has the duty now.
	await open(lead.id);
	harness.button('Clear assignment').click();
	await waitFor(() => page.querySelector('.clm-admin-dialog h2')?.textContent.startsWith('Clear: '), 'the clear question');
	harness.button('Clear assignment').click();
	await waitFor(() => sent.length === 4, 'the cleared duty');
	assert.deepEqual([sent.at(-1).groupId, sent.at(-1).participantId, sent.at(-1).clear], [1, null, true]);
});
