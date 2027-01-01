// Node-native harness for the drafts of the schedules in the administrator shell: the Draft badges,
// the card with Publish, its sheet, the Overview and the Inbox; the filename intentionally avoids
// Vitest discovery. admin-web-app.mjs imports the extensionless "./core" URL the plugin serves, so
// both modules are copied into a temporary ES-module directory, and the shell runs in a jsdom page.
// The answers are the shared contract fixtures mobile-schedule-v2.json and mobile-schedule-drafts-v1.json.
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

const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const baseSchedule = fixture('mobile-schedule-v2.json');
const contract = fixture('mobile-schedule-drafts-v1.json');
const inboxFixture = fixture('mobile-inbox-v1.json').inbox;

const origin = 'https://example.test';
const deviceId = 'admin-drafts-device';
const SCOPES = [
	'schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap', 'service-schedule:candidates', 'service-schedule:swap',
	'public-talks:candidates', 'public-talks:swap', 'support-roster:candidates', 'support-roster:swap',
];

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}
const noRoute = () => json({ code: 'rest_no_route', message: 'No route was found.' }, 404);

/** GET schedule for whoever plans the schedules: the names that wait are marked. */
function plannerSchedule(change = () => {}) {
	const schedule = structuredClone(baseSchedule);
	schedule.unpublishedMonths = structuredClone(contract.unpublishedMonths);
	schedule.drafts = structuredClone(contract.drafts);
	const [week] = schedule.weeks;
	week.supportAssignments[0].draft = true;
	const chairman = week.parts.find((part) => part.id === 'part-chairman');
	chairman.assignments[0].draft = true;
	chairman.assignmentSlots[0].assignment.draft = true;
	schedule.publicTalks[0].draftRoles = ['chairman'];
	change(schedule);
	return schedule;
}

/** The same January for an administrator who plans none of the schedules, when nothing of it is published. */
function hiddenSchedule(change = () => {}) {
	const schedule = structuredClone(baseSchedule);
	schedule.canManagePublicTalks = false;
	schedule.unpublishedMonths = { midweek: ['2030-01'], support: ['2030-01'], service: ['2030-01'], publicTalks: ['2030-01'] };
	for (const part of schedule.weeks[0].parts) {
		part.assignments = [];
		for (const slot of part.assignmentSlots) Object.assign(slot, { assignment: null, canChange: false, canClear: false });
	}
	change(schedule);
	return schedule;
}

async function loadAdminWebApp(t, olderCore) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-drafts-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		olderCore
			? writeFile(join(directory, 'core'), await coreWithoutSharedUiBuilders(), 'utf8')
			: copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

async function waitFor(predicate, description) {
	const started = performance.now();
	while (!predicate()) {
		if (performance.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

/**
 * The shell with its Overview open. [answers] are WordPress's, by route, each given { method, query, body };
 * `schedule` is what GET schedule answers unless a test replaces it on `shell.answers`.
 */
async function mountShell(t, { schedule = plannerSchedule(), answers = {}, scopes = SCOPES, olderCore = false } = {}) {
	const admin = await loadAdminWebApp(t, olderCore);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<nav id="clm-admin-nav"></nav>
			<p id="clm-admin-status"></p>
			<button id="clm-admin-inbox-btn" class="clm-topbar-inbox" type="button" aria-label="Inbox" hidden><span id="clm-admin-inbox-badge" class="clm-topbar-badge" hidden></span></button>
			<button id="clm-admin-refresh" type="button">Refresh section</button>
			<button id="clm-admin-disconnect" type="button">Disconnect this device</button>
			<div id="clm-admin-content"></div>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	const { window } = dom;
	window.Element.prototype.scrollIntoView = () => {};
	window.scrollTo = () => {};
	window.matchMedia = (query) => ({ media: query, matches: false });
	window.setTimeout = () => 0;
	window.clearTimeout = () => {};
	const requests = [];
	const open = countRequests(t);
	const current = {
		me: () => json({
			deviceId, mode: 'admin', scopes, participant: { participantId: 'participant-chairman', displayName: 'Alex Example' },
			wpRole: 'clm_coordinator', wpRoleLabel: null, isAdministrator: false,
		}),
		schedule: () => json(schedule),
		assignments: () => json({
			from: '2030-01-07', to: '2030-04-30',
			overview: {
				contractVersion: 1, from: '2030-01-07', to: '2030-04-30', today: '2030-01-09', weekStart: '2030-01-07', weekEnd: '2030-01-13',
				timezone: 'Africa/Johannesburg', revision: 'b'.repeat(64), items: [],
			},
		}),
		...answers,
	};
	const answer = async (url, options = {}) => {
		const parsed = new URL(String(url));
		const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
		const request = {
			route, method: options.method ?? 'GET', query: Object.fromEntries(parsed.searchParams),
			body: options.body === undefined ? null : JSON.parse(options.body),
		};
		requests.push(request);
		return Object.hasOwn(current, route) ? current[route](request) : noRoute();
	};
	const globals = {
		document: window.document, window, HTMLElement: window.HTMLElement, HTMLButtonElement: window.HTMLButtonElement,
		CustomEvent: window.CustomEvent, navigator: {}, fetch: open.counted(answer),
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	t.after(async () => {
		try {
			await open.ended();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			window.close();
		}
	});
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	let session = {
		deviceId, mode: 'admin', scopes, accessToken: 'C'.repeat(43), accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43), refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const messages = [];
	await admin.mountAdminShell({
		deviceId, privateKey: keys.privateKey, restRoot: `${origin}/wp-json/clm-mobile/v1/`, appVersion: 'test',
		helpers: { showMessage: (text) => messages.push(text) },
		setBusy: () => {}, getSession: () => session, setSession: (next) => { session = next; },
		refreshConnection: async () => session, disconnect: async () => {},
	});
	const { document } = window;
	const content = document.querySelector('#clm-admin-content');
	const nav = document.querySelector('#clm-admin-nav');
	const shell = {
		admin, answers: current, content, document, messages, requests, window,
		settled: () => open.ended(),
		asked: (route, method = 'GET') => requests.filter((request) => request.route === route && request.method === method),
		openTab: (label) => [...nav.querySelectorAll('button')].find((button) => button.textContent === label).click(),
		async openSchedule() {
			shell.openTab('Schedule');
			await waitFor(() => content.querySelector('.clm-schedule-week-bar, [data-clm-schedule-week]') !== null, 'the Schedule');
			await shell.settled();
		},
		card: () => content.querySelector('.clm-draft-card'),
		bars: () => [...content.querySelectorAll('.clm-draft-bar')],
		publishButton: (kind, month = '2030-01') => content.querySelector(`[data-clm-draft-publish="${kind}:${month}"]`),
		dialog: () => document.querySelector('.clm-admin-dialog'),
		dialogButton: (label) => [...shell.dialog().querySelectorAll('button')].find((button) => button.textContent === label),
		lines: () => [...content.querySelectorAll('p')].map((node) => node.textContent),
		said: () => [...messages, document.querySelector('[data-clm-admin-toast]')?.textContent ?? ''].join('\n'),
	};
	await waitFor(() => content.querySelector('.clm-hero, .clm-glance-card') !== null, 'the Overview');
	await shell.settled();
	return shell;
}

/** Opens the Publish sheet of the support roster over the Schedule, which answers as the fixture does. */
async function openSupportSheet(t, answers = {}, options = {}) {
	const shell = await mountShell(t, {
		...options,
		answers: {
			'schedule-drafts': () => json(contract.detail),
			'schedule-drafts/publish': () => json(contract.publish.response),
			...answers,
		},
	});
	await shell.openSchedule();
	shell.publishButton('support').click();
	await waitFor(() => shell.dialog() !== null, 'the Publish sheet');
	return shell;
}

/** The schedule once the support roster of January is published. */
const publishedSchedule = () => plannerSchedule((schedule) => {
	schedule.unpublishedMonths.support = ['2030-02'];
	Object.assign(schedule.drafts[1], { published: true, waiting: 0, people: 0, firstDate: null, daysLeft: null, urgent: false });
	delete schedule.weeks[0].supportAssignments[0].draft;
});

test('the Schedule asks for the drafts, marks the names that wait and says which month waits, once', async (t) => {
	const shell = await mountShell(t);
	await shell.openSchedule();
	assert.ok(shell.asked('schedule').every(({ query }) => query.drafts === '1'));

	const badged = [...shell.content.querySelectorAll('p')].filter((line) => line.querySelector('.clm-badge--draft')).map((line) => line.textContent);
	assert.ok(badged.includes('Currently assigned: Alex Example Draft'), badged.join('|'));
	assert.ok(badged.includes('Welcome attendant: Jordan Example Draft'), badged.join('|'));
	assert.ok(badged.some((line) => line.includes('Riley Example')), 'the chairman of the talk');
	assert.equal(badged.some((line) => line.includes('Taylor Example')), false, 'its speaker is published');

	const [midweek, support, ...others] = shell.bars();
	assert.equal(others.length, 0, 'the service schedule is published, and February is another month');
	assert.equal(midweek.querySelector('h2').textContent, 'Midweek schedule Draft');
	assert.ok(midweek.textContent.includes('1 name in January 2030 waits to be published.'));
	assert.equal(midweek.querySelector('button').textContent, 'Publish 1 name\u2026');
	assert.equal(midweek.classList.contains('clm-draft-bar--urgent'), false);
	assert.equal(support.querySelector('h2').textContent, 'Support roster Draft');
	assert.ok(support.textContent.includes('January 2030 is not published yet. 2 names are hidden from publishers.'));
	assert.ok(support.textContent.includes('The first is tomorrow.'));
	assert.ok(support.classList.contains('clm-draft-bar--urgent'));
	const button = shell.publishButton('support');
	assert.equal(button.textContent, 'Publish January\u2026');
	assert.match(button.getAttribute('aria-label'), /^Publish January\u2026.*support roster/);
	// The card stands above the week's names.
	const first = shell.content.querySelector('.clm-assignment-title');
	assert.ok(shell.card().compareDocumentPosition(first) & shell.window.Node.DOCUMENT_POSITION_FOLLOWING);
});

test('months in which nobody was chosen yet share one line without a button', async (t) => {
	const shell = await mountShell(t, {
		schedule: plannerSchedule((schedule) => {
			schedule.unpublishedMonths = { midweek: ['2030-01'], support: ['2030-01'], service: [], publicTalks: [] };
			schedule.drafts = ['midweek', 'support', 'service', 'publicTalks'].map((kind) => ({
				kind, month: '2030-01', published: kind === 'service' || kind === 'publicTalks', publishedAt: null, waiting: 0, people: 0, firstDate: null, daysLeft: null, urgent: false,
			}));
		}),
	});
	await shell.openSchedule();
	const [bar, ...others] = shell.bars();
	assert.equal(others.length, 0);
	assert.equal(bar.querySelector('h2').textContent, 'Midweek schedule and support roster');
	assert.equal(bar.querySelector('p').textContent, 'January 2030 is not published yet. Names you choose stay hidden until you publish.');
	assert.equal(shell.card().querySelector('button'), null);
});

test('an account without the scope of a schedule reads where to publish it', async (t) => {
	const shell = await mountShell(t, { scopes: SCOPES.filter((scope) => !scope.startsWith('support-roster:')) });
	await shell.openSchedule();
	assert.equal(shell.publishButton('support'), null);
	assert.ok(shell.bars()[1].textContent.includes('Publish it in WordPress.'));
	assert.ok(shell.publishButton('midweek'));
});

test('Publish shows grouped callouts above collapsed dates and keeps the sheet open for offline follow-up', async (t) => {
	let publishing = null;
	const shell = await openSupportSheet(t, {
		'schedule-drafts/publish': () => new Promise((resolve) => { publishing = () => resolve(json(contract.publish.response)); }),
	});
	const copied = [];
	const originalClipboard = Object.getOwnPropertyDescriptor(globalThis.navigator, 'clipboard');
	Object.defineProperty(globalThis.navigator, 'clipboard', {
		configurable: true,
		value: { writeText: async (value) => { copied.push(value); } },
	});
	t.after(() => {
		if (originalClipboard) Object.defineProperty(globalThis.navigator, 'clipboard', originalClipboard);
		else delete globalThis.navigator.clipboard;
	});
	assert.deepEqual(shell.asked('schedule-drafts').map(({ query }) => query), [{ kind: 'support', month: '2030-01' }]);
	const dialog = shell.dialog();
	assert.equal(dialog.querySelector('h2').textContent, 'Publish the support roster for January 2030?');
	assert.ok(dialog.textContent.includes('1 person will get a notice, and everyone will see these names.'));
	const warningCallout = dialog.querySelector('.clm-draft-callout--warning');
	assert.ok(warningCallout, 'Needs a look callout');
	assert.equal(warningCallout.querySelector('h3').textContent, 'Needs a look (1)');
	assert.ok(warningCallout.textContent.includes('Robin Example'));
	assert.ok(warningCallout.textContent.includes('Away on this date'));
	const offlineCallout = dialog.querySelector('.clm-draft-callout--offline');
	assert.ok(offlineCallout, 'No app: tell them yourself callout');
	assert.equal(offlineCallout.querySelector('h3').textContent, 'No app: tell them yourself (1)');
	assert.ok(offlineCallout.textContent.includes('Robin Example'));
	offlineCallout.querySelector('.clm-draft-copy-btn').click();
	await waitFor(() => copied.length === 1, 'copy offline list');
	assert.match(copied[0], /^Robin Example — .*\(Welcome attendant\)$/);
	const disclosure = dialog.querySelector('details.clm-draft-disclosure');
	assert.ok(disclosure);
	assert.equal(disclosure.open, false);
	assert.equal(disclosure.querySelector('summary').textContent, 'Show all 2 names by date');
	assert.deepEqual([...disclosure.querySelectorAll('.clm-draft-names li p')].map((line) => line.textContent), [
		'Jordan Example \u2014 Welcome attendant',
		'Robin Example \u2014 Welcome attendant',
		'Away on this date',
		'No app',
	]);
	assert.equal(disclosure.querySelectorAll('h3.clm-draft-date').length, 2, 'two dates');
	assert.ok(shell.dialogButton('Not now'));

	shell.answers.schedule = () => json(publishedSchedule());
	const read = shell.asked('schedule').length;
	const publish = shell.dialogButton('Publish');
	publish.click();
	await waitFor(() => publishing !== null, 'the request to publish');
	assert.equal(publish.textContent, 'Publishing\u2026');
	assert.equal(publish.disabled, true);
	publishing();
	await waitFor(() => shell.dialog()?.querySelector('h2')?.textContent === 'Published', 'Published handoff sheet');
	assert.deepEqual(shell.asked('schedule-drafts/publish', 'POST').map(({ body }) => body), [contract.publish.request]);
	assert.equal(shell.asked('schedule').length, read + 1, 'the schedule is read again before handoff');
	assert.equal(shell.publishButton('support'), null);
	assert.ok(shell.lines().includes('Welcome attendant: Jordan Example'));
	assert.equal(shell.document.activeElement, shell.dialog().querySelector('h2'));
	assert.ok(shell.dialog().textContent.includes('No app: tell them yourself (1)'));
	assert.ok(shell.dialog().textContent.includes('Robin Example'));
	shell.dialogButton('Copy list').click();
	await waitFor(() => copied.length === 2, 'handoff copy');
	shell.dialogButton('Done').click();
	assert.equal(shell.dialog(), null);
	assert.equal(shell.document.activeElement, shell.publishButton('midweek'), 'the next month that waits has the focus');
});

test('"Not now" publishes nothing', async (t) => {
	const shell = await openSupportSheet(t);
	shell.dialogButton('Not now').click();
	assert.equal(shell.dialog(), null);
	assert.equal(shell.asked('schedule-drafts/publish', 'POST').length, 0);
});

test('a draft that changed is shown again before it can be published, and closes immediately when everyone has the app', async (t) => {
	const newToken = '1'.repeat(64);
	const shell = await openSupportSheet(t, {
		'schedule-drafts/publish': ({ body }) => (body.expectedToken === newToken
			? json({ ...contract.publish.response, told: 1, withoutApp: 0, offlineFollowUp: [] })
			: json({ code: 'clm_draft_changed', message: 'The draft changed.' }, 409)),
	});
	shell.answers['schedule-drafts'] = () => json({
		...contract.detail, waiting: 1, people: 1, withoutApp: 0, offlineFollowUp: [], stateToken: newToken, picks: [{ ...contract.detail.picks[0], name: 'Casey Example' }],
	});
	const publish = shell.dialogButton('Publish');
	publish.click();
	await waitFor(() => shell.dialog()?.textContent.includes('Casey Example') === true, 'the new names');
	assert.ok(shell.dialog().textContent.includes('The draft changed. Look at it again.'));
	assert.equal(shell.dialog().textContent.includes('Robin Example'), false);
	assert.equal(shell.dialog().querySelectorAll('li').length, 1);
	await waitFor(() => !publish.disabled, 'Publish again');
	assert.equal(publish.textContent, 'Publish');
	publish.click();
	await waitFor(() => shell.said().includes('Published. 1 person gets a notice.'), 'the message');
	assert.equal(shell.dialog(), null);
	assert.deepEqual(shell.asked('schedule-drafts/publish', 'POST').map(({ body }) => body.expectedToken), [contract.detail.stateToken, newToken]);
});

test('a month somebody else published meanwhile is shown as it is, on the button and on the sheet', async (t) => {
	const shell = await openSupportSheet(t, {
		'schedule-drafts/publish': () => json({ code: 'clm_nothing_to_publish', message: 'Nothing waits.' }, 409),
	});
	shell.answers.schedule = () => json(publishedSchedule());
	shell.dialogButton('Publish').click();
	await waitFor(() => shell.said().includes('It was published already.'), 'the message');
	assert.equal(shell.dialog(), null);
	assert.equal(shell.publishButton('support'), null);

	const other = await mountShell(t, { answers: { 'schedule-drafts': () => json({ ...contract.publish.response, told: undefined }) } });
	await other.openSchedule();
	other.answers.schedule = () => json(publishedSchedule());
	other.publishButton('support').click();
	await waitFor(() => other.said().includes('It was published already.'), 'the message without a sheet');
	assert.equal(other.dialog(), null);
	assert.equal(other.publishButton('support'), null);
});

test('a refusal is said on the sheet, which stays open; an archived month hides Publish and warns', async (t) => {
	const archivedCopy = 'This month is archived. Restore it in WordPress before you publish it.';
	const shell = await openSupportSheet(t, {
		'schedule-drafts/publish': () => json({ code: 'clm_invalid_request', message: 'You cannot publish this schedule right now.' }, 400),
	});
	shell.dialogButton('Publish').click();
	await waitFor(() => shell.dialog()?.textContent.includes('You cannot publish this schedule right now.') || shell.said().includes('You cannot publish this schedule right now.'), 'the reason');
	await waitFor(() => !shell.dialogButton('Publish').disabled, 'the sheet again');
	assert.ok(shell.dialog());

	const raced = await openSupportSheet(t, {
		'schedule-drafts/publish': () => json({ code: 'clm_month_archived', message: 'Restore this month first.' }, 409),
	});
	raced.dialogButton('Publish').click();
	await waitFor(() => raced.dialog().textContent.includes(archivedCopy), 'the archived warning');
	assert.equal(raced.dialogButton('Publish'), undefined);
	assert.equal(raced.document.activeElement, raced.dialog().querySelector('.clm-app-notice--warning'));

	const archived = await openSupportSheet(t, { 'schedule-drafts': () => json({ ...contract.detail, archived: true }) });
	assert.ok(archived.dialog().textContent.includes(archivedCopy));
	assert.equal(archived.dialogButton('Publish'), undefined);
});

test('a concurrent archive during draft_changed removes Publish and focuses the archived warning', async (t) => {
	const archivedCopy = 'This month is archived. Restore it in WordPress before you publish it.';
	const shell = await openSupportSheet(t, {
		'schedule-drafts/publish': () => json({ code: 'clm_draft_changed', message: 'The draft changed.' }, 409),
	});
	shell.answers['schedule-drafts'] = () => json({ ...contract.detail, archived: true });
	shell.dialogButton('Publish').click();
	await waitFor(() => shell.dialog().textContent.includes(archivedCopy), 'the archived warning after draft_changed');
	assert.equal(shell.dialogButton('Publish'), undefined);
	assert.equal(shell.document.activeElement, shell.dialog().querySelector('.clm-app-notice--warning'));
});

test('a timeout after publish verifies via GET schedule-drafts and closes with Published when it went through', async (t) => {
	const shell = await openSupportSheet(t, {
		'schedule-drafts/publish': () => Promise.reject(new TypeError('Failed to fetch')),
	});
	shell.answers['schedule-drafts'] = () => json({ ...contract.publish.response, published: true, waiting: 0, picks: [] });
	shell.answers.schedule = () => json(publishedSchedule());
	const scheduleReads = shell.asked('schedule').length;
	shell.dialogButton('Publish').click();
	await waitFor(() => shell.said().includes('Published.'), 'the verified published notice');
	assert.equal(shell.dialog(), null);
	assert.equal(shell.asked('schedule-drafts/publish', 'POST').length, 1, 'no second automatic POST');
	assert.equal(shell.asked('schedule-drafts', 'GET').length, 2, 'initial load + verification GET');
	assert.equal(shell.asked('schedule').length, scheduleReads + 1, 'active Schedule view refreshes');
	assert.equal(shell.publishButton('support'), null);
});

test('when both publish and verification fail, the sheet shows Check status and refreshes the active Schedule or Public Talks view on dismiss', async (t) => {
	const uncertainCopy = 'WordPress did not answer, so it is not certain that this was published. Check your connection and try again.';
	const shell = await openSupportSheet(t, {
		'schedule-drafts/publish': () => Promise.reject(new TypeError('Network timeout')),
	});
	shell.answers['schedule-drafts'] = () => Promise.reject(new TypeError('Still offline'));
	shell.dialogButton('Publish').click();
	await waitFor(() => shell.dialog()?.textContent.includes(uncertainCopy), 'the uncertain warning');
	assert.ok(shell.dialogButton('Check status'));
	assert.equal(shell.dialogButton('Publish'), undefined);
	assert.equal(shell.document.activeElement, shell.dialog().querySelector('.clm-app-notice--warning'));
	assert.equal(shell.asked('schedule-drafts/publish', 'POST').length, 1);

	// Clicking Check status only performs read-only GET schedule-drafts (never a second POST).
	shell.answers['schedule-drafts'] = () => json({
		...contract.detail,
		stateToken: '2'.repeat(64),
		waiting: 1,
		people: 1,
		picks: [{ ...contract.detail.picks[0], name: 'Morgan Example' }],
	});
	shell.dialogButton('Check status').click();
	await waitFor(() => shell.dialog()?.textContent.includes('Morgan Example'), 'updated draft names');
	assert.equal(shell.asked('schedule-drafts/publish', 'POST').length, 1, 'Check status never sends POST');
	assert.ok(shell.dialogButton('Publish'), 'Publish restored when names still wait');

	// Dismissing after an uncertain outcome refreshes the active Schedule view.
	shell.answers.schedule = () => json(publishedSchedule());
	const scheduleReads = shell.asked('schedule').length;
	shell.dialogButton('Not now').click();
	await waitFor(() => shell.asked('schedule').length === scheduleReads + 1, 'Schedule refresh on dismiss');
	assert.equal(shell.dialog(), null);
	assert.equal(shell.publishButton('support'), null);

	// Also verify active Public Talks view refreshes when dismissing after an uncertain outcome.
	const talksShell = await mountShell(t, {
		schedule: talksSchedule(),
		answers: {
			'schedule-drafts': ({ query }) => json({ ...contract.detail, ...query, picks: contract.talkPicks, waiting: 1, people: 1, firstDate: '2030-02-09', urgent: false }),
			'schedule-drafts/publish': () => json({ code: 'internal_error', message: 'Gateway timeout' }, 504),
		},
	});
	await openTalks(talksShell);
	talksShell.publishButton('publicTalks', '2030-02').click();
	await waitFor(() => talksShell.dialog() !== null, 'the Public Talks Publish sheet');
	talksShell.answers['schedule-drafts'] = () => Promise.reject(new TypeError('Offline'));
	talksShell.dialogButton('Publish').click();
	await waitFor(() => talksShell.dialog()?.textContent.includes(uncertainCopy), 'uncertain banner on Public Talks');
	assert.ok(talksShell.dialogButton('Check status'));
	const talksReads = talksShell.asked('schedule').length;
	talksShell.answers.schedule = () => json(talksSchedule((schedule) => {
		schedule.drafts = [];
		for (const talk of schedule.publicTalks) delete talk.draftRoles;
	}));
	talksShell.dialogButton('Not now').click();
	await waitFor(() => talksShell.asked('schedule').length === talksReads + 1, 'Public Talks refresh on dismiss');
	assert.equal(talksShell.card(), null);
});

test('the focus stays in the Schedule when the sheet is dismissed after an uncertain outcome', async (t) => {
	const shell = await openSupportSheet(t, {
		'schedule-drafts/publish': () => Promise.reject(new TypeError('Network timeout')),
	});
	shell.answers['schedule-drafts'] = () => Promise.reject(new TypeError('Still offline'));
	shell.dialogButton('Publish').click();
	await waitFor(() => shell.dialogButton('Check status') !== undefined, 'the uncertain sheet');
	const scheduleReads = shell.asked('schedule').length;
	shell.dialogButton('Not now').click();
	await waitFor(() => shell.asked('schedule').length === scheduleReads + 1, 'Schedule refresh on dismiss');
	await waitFor(() => shell.document.activeElement === shell.content.querySelector('[data-clm-draft-publish]'), 'the focus on the next month to publish');
});

test('an urgent draft is among the things to do on the Overview and opens the Schedule at its week', async (t) => {
	const shell = await mountShell(t);
	const row = shell.content.querySelector('[data-clm-overview-control="need:draft:support:2030-01"]');
	assert.ok(row, 'the support roster, whose first name is tomorrow');
	assert.ok(row.textContent.includes('Publish the support roster'));
	assert.ok(row.textContent.includes('January 2030: 2 names, the first is tomorrow'));
	assert.equal(shell.content.querySelectorAll('[data-clm-overview-control^="need:draft:"]').length, 1, 'the others are not near');
	row.click();
	await waitFor(() => shell.publishButton('support') !== null, 'the Schedule');
	assert.ok(shell.publishButton('support'));
});

test('the reminder in the inbox opens the Schedule at the week of its first name', async (t) => {
	const item = { ...inboxFixture.items[0], ...contract.inbox, occurrenceDate: '2030-01-10' };
	delete item._comment;
	const shell = await mountShell(t, { answers: { inbox: () => json({ ...inboxFixture, unreadCount: 1, items: [item] }) } });
	await waitFor(() => !shell.document.querySelector('#clm-admin-inbox-btn').hidden, 'the inbox button');
	shell.document.querySelector('#clm-admin-inbox-btn').click();
	const row = () => shell.content.querySelector(`[data-clm-inbox-id="${contract.inbox.id}"]`);
	await waitFor(() => row() !== null, 'the inbox');
	assert.ok(row().textContent.includes(contract.inbox.title));
	(row().closest('button') ?? row().querySelector('button') ?? row()).click();
	await waitFor(() => shell.publishButton('support') !== null, 'the Schedule');
	assert.ok(shell.card());
});

test('an administrator who plans none of the schedules reads that names are not published, once for each section', async (t) => {
	const shell = await mountShell(t, {
		schedule: hiddenSchedule((schedule) => {
			Object.assign(schedule.publicTalks[0], {
				talkNumber: null, title: '', songNumber: null, speakerName: '', speakerParticipantId: null, watchtowerReaderName: null, watchtowerReaderParticipantId: null, draftRoles: ['speaker', 'watchtowerReader'],
			});
		}),
	});
	await shell.openSchedule();
	assert.equal(shell.card(), null);
	assert.equal(shell.content.querySelector('.clm-badge--draft'), null);
	const lines = shell.lines();
	assert.equal(lines.filter((line) => line === 'Names not published yet').length, 1, 'the midweek meeting');
	assert.equal(lines.includes('No one is assigned'), false);
	assert.equal(lines.filter((line) => line === 'Not published yet').length, 2, 'the speaker and the reader');
	assert.ok(lines.includes('Riley Example'), 'the chairman is published');
	assert.equal(shell.content.textContent.includes('Title to be announced'), false);
});

test('a week of which nothing is published says so in one line instead of "No schedule items"', async (t) => {
	const shell = await mountShell(t, {
		schedule: hiddenSchedule((schedule) => {
			schedule.unpublishedMonths.publicTalks = ['2030-01', '2030-02'];
			schedule.unpublishedMonths.service = ['2030-02'];
			schedule.to = '2030-02-28';
		}),
	});
	await shell.openSchedule();
	const next = shell.content.querySelector('[data-clm-schedule-week="next"]');
	for (let week = 0; week < 6 && !shell.lines().some((line) => /^Not published yet: /.test(line)); week += 1) {
		(shell.content.querySelector('[data-clm-schedule-week="next"]') ?? next).click();
		await shell.settled();
	}
	const [line] = shell.lines().filter((text) => /^Not published yet: /.test(text));
	assert.ok(line.includes('public talks'), line);
	assert.equal(shell.lines().includes('No schedule items for this week.'), false);
});

test('in All dates mode, a non-planner administrator sees month-labeled unpublished notices for missing active schedules', async (t) => {
	const shell = await mountShell(t, {
		schedule: hiddenSchedule((schedule) => {
			schedule.to = '2030-03-31';
			schedule.unpublishedMonths = {
				midweek: ['2030-01', '2030-02'],
				support: ['2030-01', '2030-02'],
				service: ['2030-02'],
				publicTalks: ['2030-02'],
			};
			// Congregation does not use the service schedule.
			schedule.serviceAssignments = [];
		}),
	});
	await shell.openSchedule();
	shell.content.querySelector('[data-clm-schedule-week="all"]').click();
	await shell.settled();
	assert.equal(shell.card(), null, 'planner draft bars stay absent');
	const notices = [...shell.content.querySelectorAll('[data-clm-not-published]')].map((node) => ({
		key: node.dataset.clmNotPublished,
		text: node.textContent,
	}));
	assert.deepEqual(
		notices.map(({ key }) => key),
		['midweek:2030-02', 'support:2030-02', 'publicTalks:2030-02'],
		'January already has week cards, service is unused, and February notices surface'
	);
	assert.ok(notices[0].text.includes('The names for February 2030 will show here once they are published.'));
	assert.ok(notices[2].text.includes('The public talks for February 2030 will show here once they are published.'));
});

test('in All dates mode, when all loaded months of an active schedule are unpublished, Admin Web shows the notice instead of an empty state', async (t) => {
	const shell = await mountShell(t, {
		schedule: hiddenSchedule((schedule) => {
			schedule.unpublishedMonths = { midweek: [], support: [], service: ['2030-01'], publicTalks: [] };
			schedule.weeks = [];
			schedule.publicTalks = [];
			schedule.weekends = [];
			schedule.serviceAssignments = [{ ...schedule.serviceAssignments[0], participantId: null, participantName: null }];
		}),
	});
	await shell.openSchedule();
	shell.content.querySelector('[data-clm-schedule-week="all"]').click();
	await shell.settled();
	const notice = shell.content.querySelector('[data-clm-not-published="service:2030-01"]');
	assert.ok(notice);
	assert.ok(notice.textContent.includes('The names for January 2030 will show here once they are published.'));
	assert.equal(shell.lines().includes('No schedules have been added for these dates.'), false);
	assert.equal(shell.lines().includes('No schedule items for this week.'), false);
});

test('meeting cards: a place whose name is not published is not an open part for somebody who is not sent the names', async (t) => {
	const { admin } = await mountShell(t);
	const hidden = admin.meetingFillSummary(admin.parseAdminSchedule(hiddenSchedule()), '2030-01-08');
	assert.equal(hidden.openParts, 0);
	assert.ok(hidden.cards.every((card) => card.rows.length === 0));
	assert.equal(hidden.cards[0].note, 'not_published');
	// For whoever plans it, an empty place is one to fill, published or not.
	const planned = admin.meetingFillSummary(admin.parseAdminSchedule({ ...hiddenSchedule(), drafts: contract.drafts }), '2030-01-08');
	assert.ok(planned.openParts > 0);
});

test('with an older WordPress, or a page that still holds an older core, nothing of the drafts shows', async (t) => {
	const older = await mountShell(t, { schedule: baseSchedule });
	assert.equal(older.content.querySelector('[data-clm-overview-control^="need:draft:"]'), null);
	await older.openSchedule();
	assert.equal(older.content.querySelector('.clm-draft-card, .clm-badge--draft, .clm-schedule-unpublished'), null);

	const page = await mountShell(t, { olderCore: true });
	await page.openSchedule();
	assert.ok(page.asked('schedule').every(({ query }) => !('drafts' in query)), 'WordPress then says it in the names');
	assert.equal(page.content.querySelector('.clm-draft-card, .clm-badge--draft, .clm-schedule-unpublished'), null);
});

/* ------------------------------------------------------------------ */
/* The talk pages                                                      */

/** A schedule whose talks wait: of a published January the speaker, and all of February. */
function talksSchedule(change = () => {}) {
	return plannerSchedule((schedule) => {
		schedule.to = '2030-02-28';
		const [talk] = schedule.publicTalks;
		schedule.publicTalks = [
			{ ...talk, ...contract.plannerTalk, watchtowerReaderName: null, watchtowerReaderParticipantId: null },
			{ ...talk, id: 'talk-2', date: '2030-02-09', speakerName: '', speakerParticipantId: null, chairmanName: 'Alex Example', draftRoles: ['speaker', 'chairman'] },
		];
		delete schedule.publicTalks[0]._comment;
		change(schedule);
	});
}

async function openTalks(shell) {
	const row = () => [...shell.document.querySelectorAll('button')].find((button) => button.textContent.startsWith('Public talks'));
	if (!row()) shell.openTab('More');
	await waitFor(() => row() !== undefined, 'the Public talks row');
	row().click();
	await waitFor(() => shell.content.querySelector('.clm-ops-card-title') !== null, 'the talks');
	await shell.settled();
	return [...shell.content.querySelectorAll('.clm-ops-card')].filter((card) => card.querySelector('.clm-ops-card-title'));
}

test('Public talks marks the names that wait and publishes the month from there', async (t) => {
	const shell = await mountShell(t, {
		schedule: talksSchedule(),
		answers: {
			'schedule-drafts': ({ query }) => json({ ...contract.detail, ...query, picks: contract.talkPicks, waiting: 1, people: 1, withoutApp: 0, firstDate: '2030-02-09', urgent: false }),
			'schedule-drafts/publish': ({ body }) => json({ ...contract.publish.response, ...body, told: 0, withoutApp: 0, offlineFollowUp: [] }),
		},
	});
	const [january, february] = await openTalks(shell);
	assert.equal(shell.asked('schedule').at(-1).query.drafts, '1');
	const lines = (card) => [...card.querySelectorAll('h3, p')].map((line) => line.textContent);
	assert.ok(lines(january).includes('Speaker: Sam Example Draft'), lines(january).join('|'));
	assert.ok(lines(january).includes('Chairman: Alex Example'));
	assert.ok(lines(january).includes('Watchtower reader: Not chosen yet'), 'whoever plans it chooses him');
	assert.match(lines(february).find((line) => line.includes('A Hope for the Future') || line.includes('12')) ?? '', / Draft$/, 'a talk that was chosen without a speaker');
	assert.ok(lines(february).includes('Chairman: Alex Example Draft'));

	assert.deepEqual(shell.bars().map((bar) => bar.querySelector('h2').textContent), ['Public talks Draft'], 'the talks alone');
	shell.publishButton('publicTalks', '2030-02').click();
	await waitFor(() => shell.dialog() !== null, 'the Publish sheet');
	assert.ok(shell.dialog().textContent.includes('Pat Visitor \u2014 Public talk (No. 12 \u2014 Example title)'));
	shell.answers.schedule = () => json(talksSchedule((schedule) => {
		schedule.drafts = [];
		for (const talk of schedule.publicTalks) delete talk.draftRoles;
	}));
	const read = shell.asked('schedule').length;
	shell.dialogButton('Publish').click();
	await waitFor(() => shell.said().includes('Published.'), 'the message');
	await shell.settled();
	assert.equal(shell.asked('schedule').length, read + 1, 'the talks are read again');
	assert.equal(shell.card(), null);
	assert.equal(shell.content.querySelector('.clm-badge--draft'), null);
});

test('Public talks marks a prayer of a livestream that waits', async (t) => {
	const { planner } = fixture('mobile-livestream-weekend-v1.json');
	const shell = await mountShell(t, { schedule: talksSchedule((schedule) => { schedule.publicTalks[0] = { ...planner, date: schedule.publicTalks[0].date }; }) });
	const [livestream] = await openTalks(shell);
	const lines = [...livestream.querySelectorAll('h3, p')].map((line) => line.textContent);
	assert.deepEqual(lines.slice(1), ['Special program', 'Branch programme', 'Opening prayer: Adam Example', 'Closing prayer: Ben Sample Draft']);
});

test('auto-fill says that its names stay a draft, before and after', async (t) => {
	const note = 'The names stay a draft until you publish them.';
	const replaced = 'A speaker whose published talk goes to somebody else is told now. The new speaker waits until you publish.';
	for (const [schedule, waits, replacesTalkId] of [[talksSchedule(), true, 'talk-1'], [talksSchedule(), true, null], [baseSchedule, false, 'talk-1']]) {
		const shell = await mountShell(t, {
			schedule,
			answers: {
				'public-talk-programme': () => json({ outlines: [], speakers: [], visitingSpeakers: [], suggestions: [], awayTalks: [], suggestionsEnabled: false }),
				'public-talk-auto-fill/preview': () => json({ preview: { proposals: [{ date: '2030-01-26', participantName: 'Sam Example', outlineNumber: 1, title: 'Example title', replacesTalkId }], kept: [], unfilled: [] } }),
				'public-talk-auto-fill/apply': () => json({ applied: 1 }),
			},
		});
		await openTalks(shell);
		const button = (label, within = shell.document) => [...within.querySelectorAll('button')].find((entry) => entry.textContent === label);
		button('Programme').click();
		await waitFor(() => button('Auto-fill talks') !== undefined, 'the programme');
		assert.equal(shell.card()?.parentElement.hidden ?? true, true, 'the card belongs to the talks');
		button('Auto-fill talks').click();
		const dialog = () => shell.document.querySelector('.clm-ops-dialog');
		await waitFor(() => dialog() !== null, 'the dialog');
		assert.equal(dialog().textContent.includes(note), waits);
		dialog().querySelector('input[type="date"]').value = '2030-01-26';
		button('Preview auto-fill', dialog()).click();
		await waitFor(() => !button('Apply proposals', dialog()).hidden, 'the preview');
		assert.equal(dialog().textContent.includes(replaced), waits && replacesTalkId !== null);
		button('Apply proposals', dialog()).click();
		button('Confirm apply', dialog()).click();
		await waitFor(() => shell.said().includes('Public talks auto-filled.'), 'the message');
		assert.equal(shell.said().includes(`Public talks auto-filled. ${note}`), waits);
		await shell.settled();
	}
});

test('Public talks for somebody who plans none of the schedules says what is not published, without calling it missing', async (t) => {
	const shell = await mountShell(t, {
		schedule: hiddenSchedule((schedule) => {
			Object.assign(schedule.publicTalks[0], contract.publisherTalk, { watchtowerReaderName: null });
			delete schedule.publicTalks[0]._comment;
			schedule.unpublishedMonths.publicTalks = [];
		}),
	});
	const [card] = await openTalks(shell);
	const lines = [...card.querySelectorAll('h3, p')].map((line) => line.textContent);
	assert.equal(card.querySelector('h3').textContent, 'Not published yet');
	assert.ok(lines.includes('Chairman: Alex Example'));
	assert.ok(lines.includes('Watchtower reader: Not chosen yet'), 'nobody was chosen in a published month');
	assert.equal(lines.some((line) => /^(Speaker:|Needs attention)/.test(line)), false, lines.join('|'));
	assert.equal(shell.card(), null);
});
