// Node-native JSDOM tests for the administrator web app's side of Pioneer hours and
// applications for auxiliary pioneer service (plugin 0.1.240): Requests for the Coordinator,
// the Secretary and the Service Overseer (even with no swap scope), Approve and Not approved,
// the count on More, and the person's own sections beside My report.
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
const auxiliary = fixture('mobile-auxiliary-pioneer-v1.json');
const hours = fixture('mobile-pioneer-hours-v1.json');
const selfReports = fixture('mobile-self-reports-v1.json');
const scheduleFixture = fixture('mobile-schedule-v2.json');
const requestsFixture = fixture('mobile-publisher-requests-v1.json');
const adminSource = readFileSync(new URL('../assets/admin-web-app.mjs', import.meta.url), 'utf8');

const origin = 'https://example.test';
const deviceId = 'admin-device-auxiliary-1';
// A Secretary who schedules nothing: no swap scope, so no publisher notices.
const SECRETARY_SCOPES = [
	'schedule:read',
	'assignments:self',
	'field-service:read',
	'field-service:write',
	'attendance:read',
	'attendance:write',
	'participants:read',
	'participants:write',
	'emergency:read',
];
// The Coordinator schedules the midweek meeting too (canonical order, as WordPress sends them).
const COORDINATOR_SCOPES = [
	'schedule:read',
	'assignments:self',
	'schedule:candidates',
	'schedule:swap',
	'field-service:read',
	'field-service:write',
	'participants:read',
	'emergency:read',
];

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

const refusal = (entry) => json(entry.body, entry.status);

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

async function loadAdminWebApp(t, olderCore = false) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-auxiliary-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		olderCore
			? writeFile(join(directory, 'core'), await coreWithoutSharedUiBuilders(), 'utf8')
			: copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

function me(scopes, extra = {}) {
	return {
		deviceId,
		mode: 'admin',
		scopes,
		wpRole: 'clm_secretary',
		wpRoleLabel: 'Secretary',
		isAdministrator: false,
		participant: { participantId: 'p-sam', displayName: 'Sam Mokoena' },
		...extra,
	};
}

function emptyOverview() {
	return {
		from: '2026-12-11',
		to: '2027-04-30',
		overview: {
			contractVersion: 1,
			generatedAt: '2026-12-13T08:30:00+02:00',
			from: '2026-12-11',
			to: '2027-04-30',
			today: '2026-12-13',
			weekStart: '2026-12-07',
			weekEnd: '2026-12-13',
			timezone: 'Africa/Johannesburg',
			revision: 'b'.repeat(64),
			items: [],
		},
	};
}

/**
 * The shell mounted for [profile]. [answer] may answer any request first; the rest get
 * stock answers. Every request is kept in `calls`.
 */
async function mountShell(t, { profile, answer = () => undefined, olderCore = false }) {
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
	const calls = [];
	const open = countRequests(t);
	const respond = async (url, options) => {
		const parsed = new URL(String(url));
		const call = {
			route: parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, ''),
			method: options.method || 'GET',
			query: Object.fromEntries(parsed.searchParams.entries()),
			body: options.body ? JSON.parse(String(options.body)) : null,
		};
		calls.push(call);
		const special = await answer(call);
		if (special !== undefined) return special;
		if (call.route === 'me') return json(profile);
		if (call.route === 'territory-servant') return json({}, 404);
		if (call.route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
		if (call.route === 'assignments') return json(emptyOverview());
		if (call.route === 'schedule') return json(structuredClone(scheduleFixture));
		if (call.route === 'auxiliary-pioneer/applications') return json(auxiliary.applications);
		return json({ code: 'rest_no_route', message: 'No route was found.', data: { status: 404 } }, 404);
	};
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
		fetch: open.counted((url, options = {}) => respond(url, options)),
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
		scopes: profile.scopes,
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const shell = await admin.mountAdminShell({
		root: dom.window.document.querySelector('.clm-participant-shell'),
		deviceId,
		privateKey: keyPair.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.240',
		helpers: {
			element: (tag, cls, text = '') => {
				const el = dom.window.document.createElement(tag);
				if (cls) el.className = cls;
				if (text) el.textContent = text;
				return el;
			},
			showMessage: (text) => messages.push(text),
		},
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	});
	t.after(async () => {
		try {
			shell.unmount();
			// A request still on its way, or being signed, is answered while the page's globals are
			// still there: taken away under it, its callback would run with no window (and a later
			// request would go to the real network, or be counted in the next test).
			await open.ended();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});
	const document = dom.window.document;
	const content = document.querySelector('#clm-admin-content');
	return {
		admin,
		dom,
		calls,
		messages,
		content,
		nav: document.querySelector('#clm-admin-nav'),
		back: document.querySelector('#clm-admin-back'),
		title: document.querySelector('#clm-admin-title'),
		dialog: () => document.querySelector('.clm-admin-dialog'),
		button: (text, root = document) => [...root.querySelectorAll('button')].find((b) => b.textContent === text),
		clickNav: (label) => [...document.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes(label)).click(),
		navLabels: () => [...document.querySelectorAll('#clm-admin-nav button')].map((b) => b.textContent.trim()),
		async openMore() {
			[...document.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('More')).click();
			await waitFor(() => content.querySelector('.clm-more-groups') !== null, 'More');
		},
		moreRow: (id) => content.querySelector(`[data-clm-more-target="${id}"]`),
		async openRequests() {
			await this.openMore();
			this.moreRow('requests').click();
			await waitFor(() => content.querySelector('[data-clm-auxiliary-applications]') !== null, 'the applications');
		},
		applications: (which) => content.querySelector(`[data-clm-auxiliary-applications="${which}"]`),
		routes: (prefix) => calls.filter((call) => call.route.startsWith(prefix)),
	};
}

test('Requests is a tab for an account that answers applications, whatever its scopes', async (t) => {
	const { tabsForScopes, requiredScopeForPath } = await loadAdminWebApp(t);
	const ids = (scopes, flags) => tabsForScopes(scopes, [], flags).map((tab) => tab.id);
	assert.equal(ids(SECRETARY_SCOPES, { publisherRequests: true }).includes('requests'), true);
	assert.equal(ids(SECRETARY_SCOPES, {}).includes('requests'), false);
	assert.equal(ids(['session:self'], { publisherRequests: true }).includes('requests'), false, 'never without schedule:read');

	// The writes are checked before they are sent, by the scope the contract names.
	assert.deepEqual(requiredScopeForPath('auxiliary-pioneer/applications/app-1/approve'), [auxiliary.scopes.approver]);
	assert.deepEqual(requiredScopeForPath('/auxiliary-pioneer/applications/app-1/decline'), [auxiliary.scopes.approver]);
	assert.deepEqual(requiredScopeForPath('auxiliary-pioneer'), [auxiliary.scopes.publisher]);
	assert.deepEqual(requiredScopeForPath('auxiliary-pioneer/app-1/withdraw'), [auxiliary.scopes.publisher]);
	assert.deepEqual(requiredScopeForPath(`/pioneer-hours/${hours.saveRequest.date}`), [hours.scope]);
	assert.equal(requiredScopeForPath('auxiliary-pioneer/applications'), null, 'a read is not pre-checked');
	assert.equal(requiredScopeForPath('pioneer-hours'), null);
});

test('no scope was added for either feature, and the new core helpers are read through the namespace', () => {
	assert.doesNotMatch(adminSource, /"[a-z-]*(?:pioneer|auxiliary|hours)[a-z-]*:[a-z:-]+"/);
	const named = adminSource.slice(adminSource.indexOf('import {'), adminSource.indexOf('} from "./core";'));
	assert.doesNotMatch(named, /[Aa]uxiliary|[Pp]ioneer/);
	assert.match(adminSource, /newerCoreFunction\("parseAuxiliaryPioneerApplications"\)/);
	assert.match(adminSource, /newerCoreFunction\("auxiliaryPioneerAnswerLabel"\)/);
	// Everything they hold goes when the connection does.
	const clear = adminSource.slice(adminSource.indexOf('function clearSensitiveState()'), adminSource.indexOf('updateAdminInboxBadge();\n\t}', adminSource.indexOf('function clearSensitiveState()')));
	for (const reset of ['state.auxiliaryApplications = null;', 'state.auxiliaryOpenCount = null;', 'state.auxiliaryGeneration += 1;', 'state.ownSection = null;', 'state.ownSectionGeneration += 1;', 'state.auxiliaryPioneerRefused = false;', 'state.pioneerHoursRefused = false;']) {
		assert.ok(clear.includes(reset), reset);
	}
});

test('a Secretary with no swap scope gets Requests for the applications only, and answers one', async (t) => {
	let lists = structuredClone(auxiliary.applications);
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { canDecideAuxiliaryPioneer: true }),
		answer: ({ route, method }) => {
			if (route === 'auxiliary-pioneer/applications') return json(lists);
			if (route === 'auxiliary-pioneer/applications/app-sipho-jan/approve' && method === 'POST') {
				lists = structuredClone(auxiliary.approveResponseOneMonth);
				return json(auxiliary.approveResponseOneMonth);
			}
			return undefined;
		},
	});
	// Nothing about the applications is read at start-up.
	assert.equal(harness.routes('auxiliary-pioneer').length, 0);
	await harness.openMore();
	const row = harness.moreRow('requests');
	assert.ok(row, 'Requests shows without a swap scope');
	assert.equal(row.querySelector('.clm-more-status'), null, 'neither a count nor "None" before anything said how many');
	row.click();
	await waitFor(() => harness.applications('open') !== null, 'the applications');

	// The notices route would refuse this device: it is never asked.
	assert.equal(harness.routes('assignment-notices').length, 0);
	const open = harness.applications('open');
	assert.equal(open.querySelector('h2').textContent, 'Auxiliary pioneer applications (2)');
	const cards = [...open.querySelectorAll('[data-clm-auxiliary-application]')];
	assert.deepEqual(cards.map((card) => card.querySelector('h3').textContent), ['Sipho Zulu', 'Anele Dube']);
	assert.ok(cards[0].textContent.includes('Auxiliary pioneer in January 2027'));
	assert.ok(cards[0].textContent.includes('Group 1'));
	assert.equal(cards[0].textContent.includes('continuously'), false);
	assert.ok(cards[1].textContent.includes('Wishes to serve continuously, until further notice'));
	assert.deepEqual([...cards[0].querySelectorAll('button')].map((b) => b.textContent), [auxiliary.wording.approve, auxiliary.wording.decline]);
	const recent = harness.applications('recent');
	assert.equal(recent.querySelector('h2').textContent, 'Answered in the last 60 days');
	assert.ok(recent.textContent.includes('Not approved'));
	assert.ok(recent.textContent.includes('By Sam Mokoena'));
	// Nothing of the publisher notices shows on this device.
	assert.equal(harness.content.querySelector('.clm-request-summary'), null);
	assert.equal(harness.content.textContent.includes('can’t do this part'), false);

	// Approve asks first.
	harness.button(auxiliary.wording.approve, cards[0]).click();
	const dialog = harness.dialog();
	assert.equal(dialog.querySelector('h2').textContent, 'Approve this application?');
	assert.ok(dialog.textContent.includes('Sipho Zulu, January 2027. They will be told it was approved.'));
	assert.equal(harness.routes('auxiliary-pioneer/applications/').length, 0, 'nothing is sent on the first tap');
	harness.button(auxiliary.wording.approve, dialog).click();
	await waitFor(() => harness.messages.includes('Approved: Sipho Zulu, January 2027.'), 'the answer');
	const sent = harness.routes('auxiliary-pioneer/applications/');
	assert.deepEqual(sent.map(({ route, method, body }) => ({ route, method, body })), [
		{ route: 'auxiliary-pioneer/applications/app-sipho-jan/approve', method: 'POST', body: {} },
	]);
	assert.equal(harness.dialog(), null);
	assert.equal(harness.applications('open').querySelector('h2').textContent, 'Auxiliary pioneer applications (0)');
	assert.ok(harness.applications('open').textContent.includes('No applications are waiting for an answer.'));
	assert.ok(harness.applications('recent').textContent.includes('Sipho Zulu'));
});

test('a Secretary with no swap scope and no flag has no Requests', async (t) => {
	const harness = await mountShell(t, { profile: me(SECRETARY_SCOPES) });
	await harness.openMore();
	assert.equal(harness.moreRow('requests'), null);
	assert.equal(harness.routes('auxiliary-pioneer').length, 0);
});

test('the applications come first above the publisher notices, and More counts both', async (t) => {
	let lists = structuredClone(auxiliary.applications);
	const harness = await mountShell(t, {
		profile: me(COORDINATOR_SCOPES, { wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', canDecideAuxiliaryPioneer: true }),
		answer: ({ route, method }) => {
			if (route === 'schedule') {
				return json({
					...structuredClone(scheduleFixture),
					...auxiliary.scheduleApprover,
					publisherNotices: [structuredClone(requestsFixture.requests.publisherNotices[0])],
				});
			}
			if (route === 'assignment-notices' && method === 'GET') return json(requestsFixture.requests);
			if (route === 'auxiliary-pioneer/applications') return json(lists);
			if (route.endsWith('/decline') && method === 'POST') {
				lists = structuredClone(auxiliary.declineResponse);
				return json(auxiliary.declineResponse);
			}
			if (route.endsWith('/approve') && method === 'POST') return refusal(auxiliary.refusals.notOpen);
			return undefined;
		},
	});
	// Once the schedule has loaded, More counts its notices and the applications it says are waiting.
	await harness.openMore();
	const status = () => harness.moreRow('requests').querySelector('.clm-more-status');
	await waitFor(() => status() !== null, 'the count');
	assert.equal(status().textContent, '3 waiting');
	assert.ok(status().classList.contains('clm-more-status--amber'));
	assert.equal(harness.moreRow('requests').getAttribute('aria-label'), 'Requests, 3 waiting');

	harness.moreRow('requests').click();
	await waitFor(() => harness.content.textContent.includes('Ada Example') && harness.applications('open') !== null, 'both lists');
	assert.equal(harness.content.children[0], harness.applications('open'), 'the applications come first');
	assert.ok(harness.content.querySelector('.clm-request-summary').textContent.includes('3 open requests'), 'the summary is about the notices');

	// Not approved asks first, and the applicant's answer says who answered.
	const anele = harness.content.querySelector(`[data-clm-auxiliary-application="${auxiliary.declineResponse.application.id}"]`);
	harness.button(auxiliary.wording.decline, anele).click();
	assert.equal(harness.dialog().querySelector('h2').textContent, 'Answer “Not approved”?');
	assert.ok(harness.dialog().textContent.includes('Anele Dube, January 2027. They will be told it was not approved.'));
	harness.button(auxiliary.wording.decline, harness.dialog()).click();
	await waitFor(() => harness.messages.includes('Not approved: Anele Dube, January 2027.'), 'the answer');
	assert.equal(harness.applications('open').querySelector('h2').textContent, 'Auxiliary pioneer applications (1)');
	assert.ok(harness.content.textContent.includes('Ada Example'), 'the notices stay');

	// Answered by someone else meanwhile: the list is read again and WordPress's words shown.
	const before = harness.routes('auxiliary-pioneer/applications').filter((call) => call.method === 'GET').length;
	const sipho = harness.content.querySelector('[data-clm-auxiliary-application="app-sipho-jan"]');
	harness.button(auxiliary.wording.approve, sipho).click();
	harness.button(auxiliary.wording.approve, harness.dialog()).click();
	await waitFor(() => harness.messages.includes(auxiliary.refusals.notOpen.body.message), 'the refusal');
	assert.equal(harness.routes('auxiliary-pioneer/applications').filter((call) => call.method === 'GET').length, before + 1);
	assert.equal(harness.dialog(), null);
});

test('More says how many requests wait in full, on screen and to a screen reader alike', async (t) => {
	const harness = await mountShell(t, {
		profile: me(COORDINATOR_SCOPES, { wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', canDecideAuxiliaryPioneer: true }),
		answer: ({ route }) => {
			if (route === 'schedule') {
				return json({
					...structuredClone(scheduleFixture),
					...auxiliary.scheduleApprover,
					auxiliaryPioneerOpenCount: 104,
					publisherNotices: [structuredClone(requestsFixture.requests.publisherNotices[0])],
				});
			}
			return undefined;
		},
	});
	await harness.openMore();
	const row = () => harness.moreRow('requests');
	await waitFor(() => row().querySelector('.clm-more-status') !== null, 'the count');
	assert.equal(row().querySelector('.clm-more-status').textContent, '105 waiting');
	assert.equal(row().getAttribute('aria-label'), 'Requests, 105 waiting');
});

// The continuous application, waiting, for the month each answer is about.
const waitingFor = (answer) => {
	const lists = structuredClone(auxiliary.applications);
	const open = lists.open.find((entry) => entry.id === answer.application.id);
	open.year = answer.application.year;
	open.month = answer.application.month;
	return lists;
};
const pendingSentence = (name, month) => auxiliary.wording.continuousPending.replace('{name}', name).replace('{month}', month);

for (const [name, answer, said] of [
	// A month still to come: nothing is ticked until it starts, and the answer says so.
	['when the month starts', auxiliary.approveResponse, `Approved: Anele Dube, January 2027. ${pendingSentence('Anele Dube', 'January 2027')}`],
	['ticked', auxiliary.approveResponseContinuousSet, 'Approved: Anele Dube, December 2026. Continuous auxiliary pioneer is now ticked on the record.'],
	['not ticked', auxiliary.approveResponseContinuousNotSet, 'Approved: Anele Dube, December 2026. Continuous auxiliary pioneer could not be ticked on the record. Set it in WordPress.'],
]) {
	test(`approving a continuous application says what happens to the record (${name})`, async (t) => {
		const harness = await mountShell(t, {
			profile: me(SECRETARY_SCOPES, { canDecideAuxiliaryPioneer: true }),
			answer: ({ route, method }) => {
				if (route === 'auxiliary-pioneer/applications') return json(waitingFor(answer));
				return route.endsWith('/approve') && method === 'POST' ? json(answer) : undefined;
			},
		});
		await harness.openRequests();
		const card = harness.content.querySelector(`[data-clm-auxiliary-application="${answer.application.id}"]`);
		harness.button(auxiliary.wording.approve, card).click();
		// The question says the record is ticked only for a month that has started (by this
		// device's date, as on Android); for one still to come, that it will be when it starts.
		const { year, month: monthNumber } = answer.application;
		const month = monthNumber === 1 ? 'January 2027' : 'December 2026';
		const now = new Date();
		const started = year < now.getFullYear() || (year === now.getFullYear() && monthNumber <= now.getMonth() + 1);
		const question = harness.dialog().textContent;
		assert.ok(question.includes(started
			? `Anele Dube, ${month}. They asked to serve continuously, so Continuous auxiliary pioneer is ticked on their record. They will be told it was approved.`
			: `Anele Dube, ${month}. They asked to serve continuously, so “Continuous auxiliary pioneer” will be ticked on their record when ${month} starts. They will be told it was approved.`), question);
		harness.button(auxiliary.wording.approve, harness.dialog()).click();
		await waitFor(() => harness.messages.includes(said), said);
		// Exactly one of the three is said.
		const about = harness.messages.filter((text) => text.startsWith('Approved: Anele Dube'));
		assert.deepEqual([...new Set(about)], [said]);
	});
}

test('the answer says exactly one of pending, ticked and not ticked, as the contract sends them', () => {
	assert.equal(auxiliary.approveResponse.continuousPending, true);
	assert.equal('continuousSet' in auxiliary.approveResponse, false);
	assert.equal(auxiliary.approveResponseContinuousSet.continuousSet, true);
	assert.equal('continuousPending' in auxiliary.approveResponseContinuousSet, false);
	assert.equal(auxiliary.approveResponseContinuousNotSet.continuousSet, false);
	assert.equal(pendingSentence('Anele Dube', 'January 2027'), '“Continuous auxiliary pioneer” will be ticked on Anele Dube’s record when January 2027 starts.');
});

test('the question before approving promises the tick only for a month that has started', async (t) => {
	// The device's date is the fixture's 13 December 2026 here, whatever today is.
	const RealDate = Date;
	const fixed = new RealDate(2026, 11, 13, 9, 0, 0);
	class FixedDate extends RealDate {
		constructor(...args) {
			super(...(args.length ? args : [fixed.getTime()]));
		}
		static now() {
			return fixed.getTime();
		}
	}
	const lists = structuredClone(auxiliary.applications);
	lists.open.push({ ...structuredClone(lists.open.find((entry) => entry.continuous)), id: 'app-december', year: 2026, month: 12 });
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { canDecideAuxiliaryPioneer: true }),
		answer: ({ route }) => (route === 'auxiliary-pioneer/applications' ? json(lists) : undefined),
	});
	await harness.openRequests();
	globalThis.Date = FixedDate;
	t.after(() => { globalThis.Date = RealDate; });
	try {
		const ask = (id) => {
			harness.button(auxiliary.wording.approve, harness.content.querySelector(`[data-clm-auxiliary-application="${id}"]`)).click();
			const text = harness.dialog().textContent;
			harness.button('Close', harness.dialog()).click();
			return text;
		};
		// January 2027 has not started on 13 December 2026: nothing is ticked by approving.
		const january = ask(auxiliary.approveResponse.application.id);
		assert.ok(january.includes('so “Continuous auxiliary pioneer” will be ticked on their record when January 2027 starts. They will be told it was approved.'), january);
		assert.equal(january.includes('is ticked on their record'), false);
		// December 2026 has: approving ticks it.
		const december = ask('app-december');
		assert.ok(december.includes('so Continuous auxiliary pioneer is ticked on their record. They will be told it was approved.'), december);
		// One that did not ask for it says nothing about the record.
		assert.equal(ask('app-sipho-jan').includes('ticked'), false);
	} finally {
		globalThis.Date = RealDate;
	}
});

for (const [name, entry] of [
	['no longer a current publisher', auxiliary.refusals.approveNotActive],
	['not baptized', auxiliary.refusals.approveNotBaptized],
	['now a pioneer', auxiliary.refusals.approveAlreadyPioneer],
	['the month is over', auxiliary.refusals.monthPassed],
]) {
	test(`an application that can no longer be approved says why in WordPress's words, and can still be answered Not approved (${name})`, async (t) => {
		let lists = structuredClone(auxiliary.applications);
		const harness = await mountShell(t, {
			profile: me(SECRETARY_SCOPES, { canDecideAuxiliaryPioneer: true }),
			answer: ({ route, method }) => {
				if (route === 'auxiliary-pioneer/applications') return json(lists);
				if (route.endsWith('/approve') && method === 'POST') return refusal(entry);
				if (route.endsWith('/decline') && method === 'POST') {
					lists = structuredClone(auxiliary.declineResponse);
					return json(auxiliary.declineResponse);
				}
				return undefined;
			},
		});
		assert.equal(entry.status, 409);
		await harness.openRequests();
		const id = auxiliary.declineResponse.application.id;
		const card = () => harness.content.querySelector(`[data-clm-auxiliary-application="${id}"]`);
		const reads = () => harness.routes('auxiliary-pioneer/applications').filter((call) => call.method === 'GET').length;
		const before = reads();
		harness.button(auxiliary.wording.approve, card()).click();
		harness.button(auxiliary.wording.approve, harness.dialog()).click();
		await waitFor(() => harness.messages.includes(entry.body.message), 'the refusal');
		assert.equal(harness.dialog(), null);
		assert.equal(reads(), before + 1, 'the list is read again');
		// Nothing about this account or device changed: GET me is not asked, and Requests stays.
		assert.equal(harness.messages.some((text) => text.includes('Your responsibilities changed')), false);
		assert.ok(card(), 'the application still waits');
		harness.button(auxiliary.wording.decline, card()).click();
		harness.button(auxiliary.wording.decline, harness.dialog()).click();
		await waitFor(() => harness.messages.includes('Not approved: Anele Dube, January 2027.'), 'the answer');
		assert.equal(card(), null);
	});
}

test('an approver\'s own application shows that another approver must answer it, with no buttons, and still counts', async (t) => {
	const lists = structuredClone(auxiliary.applications);
	lists.open[1] = structuredClone(auxiliary.applicationsOwnItem);
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { canDecideAuxiliaryPioneer: true }),
		answer: ({ route }) => (route === 'auxiliary-pioneer/applications' ? json(lists) : undefined),
	});
	await harness.openRequests();
	const open = harness.applications('open');
	assert.equal(open.querySelector('h2').textContent, 'Auxiliary pioneer applications (2)', 'it still counts');
	const own = open.querySelector(`[data-clm-auxiliary-application="${auxiliary.applicationsOwnItem.id}"]`);
	assert.ok(own.textContent.includes('Sam Mokoena'));
	assert.deepEqual([...own.querySelectorAll('button')], [], 'neither button');
	assert.equal(own.querySelector('[data-clm-auxiliary-own]').textContent, auxiliary.wording.ownApplication);
	assert.equal(auxiliary.wording.ownApplication, 'Another approver must answer your own application.');
	assert.equal(auxiliary.wording.ownApplication, auxiliary.refusals.ownApplication.body.message);
	// Someone else's keeps both buttons.
	const other = open.querySelector('[data-clm-auxiliary-application="app-sipho-jan"]');
	assert.deepEqual([...other.querySelectorAll('button')].map((b) => b.textContent), [auxiliary.wording.approve, auxiliary.wording.decline]);
	assert.equal(other.querySelector('[data-clm-auxiliary-own]'), null);
	await harness.openMore();
	assert.equal(harness.moreRow('requests').querySelector('.clm-more-status').textContent, '2 waiting');
});

for (const action of ['approve', 'decline']) {
	test(`WordPress refusing an approver's own application says so in its words, and nothing about the device changes (${action})`, async (t) => {
		// The list was read before the account was linked to the applicant: the buttons still show.
		let lists = structuredClone(auxiliary.applications);
		const own = structuredClone(auxiliary.applications);
		own.open[1].own = true;
		const harness = await mountShell(t, {
			profile: me(SECRETARY_SCOPES, { canDecideAuxiliaryPioneer: true }),
			answer: ({ route, method }) => {
				if (route === 'auxiliary-pioneer/applications') return json(lists);
				if (route.endsWith(`/${action}`) && method === 'POST') {
					lists = own;
					return refusal(auxiliary.refusals.ownApplication);
				}
				return undefined;
			},
		});
		assert.equal(auxiliary.refusals.ownApplication.status, 403);
		await harness.openRequests();
		const id = auxiliary.applications.open[1].id;
		const card = () => harness.content.querySelector(`[data-clm-auxiliary-application="${id}"]`);
		const label = action === 'approve' ? auxiliary.wording.approve : auxiliary.wording.decline;
		const meBefore = harness.routes('me').length;
		harness.button(label, card()).click();
		harness.button(label, harness.dialog()).click();
		await waitFor(() => harness.messages.includes(auxiliary.refusals.ownApplication.body.message), 'the refusal');
		assert.equal(harness.dialog(), null);
		// Not taken for a change of scopes or of the account's role.
		assert.equal(harness.routes('me').length, meBefore);
		assert.equal(harness.messages.some((text) => text.includes('Your responsibilities changed') || text.includes('not allowed')), false);
		// The list read again says so in place of the buttons, and Requests stays.
		await waitFor(() => card()?.querySelector('[data-clm-auxiliary-own]') !== null, 'the own application');
		assert.deepEqual([...card().querySelectorAll('button')], []);
		await harness.openMore();
		assert.ok(harness.moreRow('requests'));
	});
}

test('the count on More follows the newest answer, the schedule\'s after a visit to Requests', async (t) => {
	let waiting = structuredClone(auxiliary.applications);
	let notices = [];
	const harness = await mountShell(t, {
		profile: me(COORDINATOR_SCOPES, { wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', canDecideAuxiliaryPioneer: true }),
		answer: ({ route, method }) => {
			if (route === 'schedule') {
				return json({
					...structuredClone(scheduleFixture),
					canDecideAuxiliaryPioneer: true,
					auxiliaryPioneerOpenCount: waiting.open.length,
					publisherNotices: structuredClone(notices),
				});
			}
			if (route === 'assignment-notices' && method === 'GET') return json({ ...structuredClone(requestsFixture.requests), publisherNotices: [] });
			if (route === 'auxiliary-pioneer/applications') return json(waiting);
			return undefined;
		},
	});
	const count = async () => {
		await harness.openMore();
		return harness.moreRow('requests').querySelector('.clm-more-status')?.textContent ?? null;
	};
	const refreshSchedule = async () => {
		harness.clickNav('Schedule');
		const before = harness.routes('schedule').length;
		const said = harness.messages.length;
		await waitFor(() => !harness.content.querySelector('.clm-more-groups'), 'the schedule shown');
		if (harness.routes('schedule').length === before) harness.dom.window.document.querySelector('#clm-admin-refresh').click();
		await waitFor(() => harness.routes('schedule').length > before, 'the schedule read');
		// The answer was taken in (its counts with it) once the page says so; not a pause, which
		// a busy machine outlasts.
		await waitFor(() => harness.messages.slice(said).includes('Schedule updated.'), 'the schedule answer taken in');
	};

	// Requests in the morning: nothing waits.
	waiting = { ...structuredClone(auxiliary.applications), open: [] };
	await harness.openRequests();
	assert.equal(harness.applications('open').querySelector('h2').textContent, 'Auxiliary pioneer applications (0)');
	assert.equal(await count(), 'None waiting');

	// A publisher applies and another cannot do a part; the schedule read later says so.
	waiting = structuredClone(auxiliary.applications);
	notices = [structuredClone(requestsFixture.requests.publisherNotices[0])];
	await refreshSchedule();
	assert.equal(await count(), '3 waiting', 'two applications and one notice, by the schedule');

	// Both answered elsewhere: the next schedule answer takes them off the row again.
	waiting = { ...structuredClone(auxiliary.applications), open: [] };
	notices = [];
	await refreshSchedule();
	assert.equal(await count(), 'None waiting');
});

test('Pioneer hours cannot be opened over Field service while its list still loads', async (t) => {
	let release;
	const held = new Promise((resolve) => { release = resolve; });
	// Whatever happens below, the list is answered before the shell is taken down (the hooks
	// run in the order they were added, so this one comes before the shell's own).
	t.after(() => release());
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { pioneerHours: true }),
		answer: async ({ route, method }) => {
			if (route === 'pioneer-hours' && method === 'GET') return json(hours.overview);
			if (route === 'field-service' && method === 'GET') {
				await held;
				return json({ code: 'clm_field_service_failed', message: 'The reports could not be read.', data: { status: 500 } }, 500);
			}
			return undefined;
		},
	});
	harness.clickNav('Service');
	await waitFor(() => harness.content.querySelector('[data-clm-own-section="pioneer-hours"]') !== null, 'the My report card');
	// The card is drawn before the section asks for its list (the request is signed first), so
	// the request is waited for too: only then is the list known to be loading and not yet read.
	await waitFor(() => harness.routes('field-service').length > 0, 'the list asked for');
	const open = harness.content.querySelector('[data-clm-own-section="pioneer-hours"]');
	// The list has not answered: the button waits with the rest of the section.
	assert.equal(harness.routes('field-service').length, 1);
	assert.equal(open.disabled, true);
	open.click();
	assert.equal(harness.content.querySelector('[data-clm-own-section-open]'), null);
	assert.equal(harness.routes('pioneer-hours').length, 0);

	// Once the list answered (here it failed), the button works, and Pioneer hours is not
	// wiped or spoken over by that load.
	release();
	await waitFor(() => harness.content.querySelector('[data-clm-own-section="pioneer-hours"]')?.disabled === false, 'the button turned on');
	harness.content.querySelector('[data-clm-own-section="pioneer-hours"]').click();
	await waitFor(() => harness.content.querySelector('.clm-pioneer-grid') !== null, 'the hours');
	assert.equal(harness.content.children[0].textContent, 'Back to Field service');
	assert.equal(harness.messages.at(-1).includes('Field service updated'), false);
});

test('Requests goes when WordPress says the account no longer answers applications', async (t) => {
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { canDecideAuxiliaryPioneer: true }),
		answer: ({ route }) => (route === 'auxiliary-pioneer/applications' ? refusal(auxiliary.refusals.forbidden) : undefined),
	});
	await harness.openMore();
	harness.moreRow('requests').click();
	await waitFor(() => harness.content.textContent.includes(auxiliary.refusals.forbidden.body.message), 'the refusal');
	assert.equal(harness.content.querySelector('[data-clm-auxiliary-application]'), null);
	await harness.openMore();
	assert.equal(harness.moreRow('requests'), null);
});

test('an alert about a waiting application opens Requests', async (t) => {
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { canDecideAuxiliaryPioneer: true }),
		answer: ({ route }) => (route === 'inbox' || route.startsWith('inbox/')
			? json({ items: [auxiliary.inbox.waiting], unreadCount: 1, version: 'a'.repeat(64) })
			: undefined),
	});
	harness.dom.window.document.querySelector('#clm-admin-inbox-btn').click();
	await waitFor(() => harness.content.querySelector('[data-clm-inbox-id="notif-auxiliary-waiting"]') !== null, 'the inbox row');
	const row = harness.content.querySelector('[data-clm-inbox-id="notif-auxiliary-waiting"]');
	assert.ok(row.textContent.includes('Auxiliary pioneer'));
	row.click();
	await waitFor(() => harness.applications('open') !== null, 'Requests');
	assert.equal(harness.title.textContent, 'Requests');
});

test('an administrator who is a regular pioneer keeps hours from More -> For you', async (t) => {
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { pioneerHours: true }),
		answer: ({ route, method }) => {
			if (route === 'pioneer-hours' && method === 'GET') return json(hours.overview);
			if (route === `pioneer-hours/${hours.deleteRequest.date}` && method === 'DELETE') return json(hours.deleteResponse);
			return undefined;
		},
	});
	await waitFor(() => harness.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'the Overview');
	assert.equal(harness.routes('pioneer-hours').length, 0, 'nothing is read on Overview');
	harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="pioneer-hours"]') !== null, 'More');
	assert.equal(harness.content.querySelector('[data-clm-more-target="auxiliary-pioneer"]'), null, 'a pioneer does not apply');
	const open = harness.content.querySelector('[data-clm-more-target="pioneer-hours"]');
	assert.equal(open.querySelector('.clm-more-item-label').textContent, 'Pioneer hours');
	assert.ok(harness.content.querySelector('[data-clm-more-target="my-report"]'));
	open.click();
	// It opens on the calendar of the congregation's month, with today as WordPress says it.
	await waitFor(() => harness.content.querySelector('.clm-pioneer-grid') !== null, 'the hours');
	const backToMore = () => harness.dom.window.document.querySelector('#clm-admin-back');
	assert.equal(backToMore().hidden, false);
	assert.ok(harness.content.textContent.includes('September 2026 to August 2027'));
	assert.equal(harness.content.querySelector('.clm-pioneer-calendar-title').textContent, 'December 2026');
	assert.equal(harness.content.querySelector('[aria-current="date"]').getAttribute('data-clm-pioneer-day'), hours.today);
	// After the shell's render the days still to come are not buttons, so nothing turned them on.
	assert.equal(harness.content.querySelectorAll('button[data-clm-pioneer-day]').length, 13);
	assert.equal(harness.content.querySelectorAll('[data-clm-pioneer-day-off]').length, 18);
	assert.deepEqual(
		[...harness.content.querySelectorAll('[aria-label="View"] button')].map((button) => button.textContent),
		Object.values(hours.wording.views)
	);
	harness.button(hours.wording.views.credit).click();
	assert.equal(harness.content.querySelectorAll('[data-clm-pioneer-credit-entry]').length, 2);
	harness.button(hours.wording.views.table).click();
	assert.equal(harness.content.querySelectorAll('[data-clm-pioneer-entry]').length, 2);

	// A write goes through the shell's scope check and the signed client.
	const remove = harness.button('Remove', harness.content.querySelector(`[data-clm-pioneer-entry="${hours.deleteRequest.date}"]`));
	remove.click();
	remove.click();
	await waitFor(() => harness.content.querySelectorAll('[data-clm-pioneer-entry]').length === 1, 'the day removed');
	assert.deepEqual(harness.routes('pioneer-hours').filter(({ method }) => method === 'DELETE').map(({ route, method, body }) => ({ route, method, body })), [
		{ route: `pioneer-hours/${hours.deleteRequest.date}`, method: 'DELETE', body: null },
	]);

	// Refresh reads the hours again, in place.
	const readsBeforeRefresh = harness.routes('pioneer-hours').filter((call) => call.method === 'GET').length;
	harness.dom.window.document.querySelector('#clm-admin-refresh').click();
	await waitFor(() => harness.routes('pioneer-hours').filter((call) => call.method === 'GET').length === readsBeforeRefresh + 1, 'the hours read again');
	await waitFor(() => harness.content.querySelector('.clm-pioneer-grid') !== null, 'the hours again');
	assert.equal(backToMore().hidden, false);

	// Back shows More again.
	backToMore().click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="my-report"]') !== null && harness.content.querySelector('.clm-pioneer-grid') === null, 'More again');
});

test('an administrator who is an approved auxiliary pioneer has both Pioneer hours and the application form', async (t) => {
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { pioneerHoursAuxiliary: true }),
		answer: ({ route, method, query }) => {
			// WordPress gives the auxiliary answer only to a request that asks with auxiliary=1.
			if (route === 'pioneer-hours' && method === 'GET') {
				return json(query.auxiliary === '1' ? hours.auxiliaryOverview : hours.olderClients.readWithoutAuxiliary);
			}
			if (route === `pioneer-hours/goal/${hours.auxiliarySaveGoalRequest.period}` && method === 'PUT') return json(hours.auxiliarySaveGoalResponse);
			if (route === 'auxiliary-pioneer' && method === 'GET') return json(auxiliary.form);
			return undefined;
		},
	});
	await waitFor(() => harness.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'the Overview');
	assert.equal(harness.routes('pioneer-hours').length, 0, 'nothing is read on Overview');
	harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="pioneer-hours"]') !== null, 'More');
	assert.deepEqual(
		[...harness.content.querySelectorAll('[data-clm-more-target="pioneer-hours"], [data-clm-more-target="auxiliary-pioneer"]')].map((button) => [
			button.dataset.clmMoreTarget,
			button.querySelector('.clm-more-item-label').textContent,
		]),
		[['pioneer-hours', 'Pioneer hours'], ['auxiliary-pioneer', 'Auxiliary pioneer']],
	);

	harness.content.querySelector('[data-clm-more-target="pioneer-hours"]').click();
	await waitFor(() => harness.content.querySelector('.clm-pioneer-grid') !== null, 'the hours');
	assert.ok(
		harness.routes('pioneer-hours').length >= 1
		&& harness.routes('pioneer-hours').every(({ route, method, query }) => route === 'pioneer-hours' && method === 'GET' && query.auxiliary === hours.auxiliaryReadRequest.query.auxiliary),
	);
	assert.equal(harness.content.querySelector('.clm-pioneer-summary h3').textContent, 'December 2026');
	assert.ok(harness.content.textContent.includes('6 h of 15 hours'));
	assert.deepEqual(
		[...harness.content.querySelectorAll('[aria-label="View"] button')].map((button) => button.textContent),
		[hours.wording.views.calendar, hours.wording.views.table],
	);

	// The goal goes through the shell's scope check and the signed client, with no query.
	harness.button('30 hours', harness.content.querySelector('[data-clm-pioneer-goal]')).click();
	await waitFor(() => harness.content.textContent.includes('6 h of 30 hours'), 'the goal changed');
	const goal = harness.routes(`pioneer-hours/goal/${hours.auxiliarySaveGoalRequest.period}`);
	assert.deepEqual(goal.map(({ method, query, body }) => ({ method, query, body })), [{ method: 'PUT', query: {}, body: hours.auxiliarySaveGoalRequest.body }]);

	// The application form is still there, to apply for another month.
	harness.dom.window.document.querySelector('#clm-admin-back').click();
	const application = () => harness.content.querySelector('[data-clm-more-target="auxiliary-pioneer"]');
	await waitFor(() => application() !== null && !application().disabled && harness.content.querySelector('.clm-pioneer-grid') === null, 'More again');
	application().click();
	await waitFor(() => harness.content.querySelector('[data-clm-auxiliary-form]') !== null, 'the form');
	assert.ok(harness.content.textContent.includes(auxiliary.wording.title));
});

test('an administrator who is a special pioneer has Pioneer hours without a goal, and credit hours on My report', async (t) => {
	const reports = structuredClone(selfReports.overview);
	const own = reports.people.find((person) => person.isSelf);
	own.pioneerStatus = 'special';
	own.reports = [{ year: 2026, month: 11, due: true, dueFrom: '2026-12-01', report: null }];
	reports.people = [own];
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { pioneerHoursTotals: true }),
		answer: ({ route, query }) => {
			if (route === 'pioneer-hours') return json(query.totals === '1' ? hours.totalsOverview : hours.notEligible);
			if (route === 'reports') return json(reports);
			return undefined;
		},
	});
	const document = harness.dom.window.document;
	await waitFor(() => harness.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'the Overview');
	document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="pioneer-hours"]')?.textContent.includes('6 h, credit 8 h'), 'this month on More');
	assert.equal(harness.content.querySelector('[data-clm-more-target="auxiliary-pioneer"]'), null);
	harness.content.querySelector('[data-clm-more-target="pioneer-hours"]').click();
	await waitFor(() => harness.content.querySelector('[data-clm-pioneer-year]') !== null, 'the hours');
	assert.equal(harness.content.querySelector('[data-clm-pioneer-year]').textContent, 'Hours 16 h 30 min · Credit 8 h');
	assert.ok(harness.routes('pioneer-hours').every(({ query }) => query.totals === '1'));

	document.querySelector('#clm-admin-back').click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="my-report"]') !== null && harness.content.querySelector('.clm-pioneer-grid') === null, 'More again');
	harness.content.querySelector('[data-clm-more-target="my-report"]').click();
	await waitFor(() => document.querySelector('.clm-report-form') !== null, 'the report form');
	const form = document.querySelector('.clm-report-form');
	const box = (label) => [...form.querySelectorAll('label')].find((node) => node.querySelector('span')?.textContent === label).querySelector('input');
	box('Hours').value = '60';
	box('Credit hours (optional)').value = '7.5';
	form.dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	const sent = () => harness.routes('reports').find(({ method }) => method === 'PUT');
	await waitFor(() => sent() !== undefined, 'the report to be sent');
	assert.deepEqual([sent().body.hours, sent().body.creditHours], [60, 7.5]);
});

test('My report keeps what is typed in the other forms when one report is sent, and says whose it was', async (t) => {
	let reports = structuredClone(selfReports.overview);
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES),
		answer: ({ route, method, body }) => {
			if (route !== 'reports') return undefined;
			if (method === 'PUT') {
				reports = structuredClone(reports);
				reports.people.find((person) => person.participantId === body.participantId)
					.reports.find((entry) => entry.month === body.month)
					.report = { ...body, creditHours: null, sentBy: 'you', locked: false };
			}
			return json(reports);
		},
	});
	const document = harness.dom.window.document;
	await waitFor(() => harness.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'the Overview');
	document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="my-report"]') !== null, 'More');
	harness.content.querySelector('[data-clm-more-target="my-report"]').click();
	await waitFor(() => document.querySelector('.clm-report-form') !== null, 'the report forms');
	const form = (person, month) => [...document.querySelectorAll('.clm-admin-dialog .clm-app-card')]
		.find((card) => card.querySelector('h3').textContent === person)
		.querySelectorAll('.clm-report-month')[month].querySelector('form');
	const studies = (person, month) => form(person, month).querySelector('input[type="number"]');
	const send = (person, month) => form(person, month).dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	const sent = () => harness.routes('reports').filter(({ method }) => method === 'PUT');
	const own = studies('Your report', 0);
	own.value = '4';
	const family = studies('Anele Moyo', 0);
	family.value = '3';

	send('Your report', 0);
	await waitFor(() => sent().length === 1 && studies('Your report', 0) !== own, 'the own report to be sent');
	assert.equal(studies('Anele Moyo', 0), family, 'the other form is the one that was being filled in');
	assert.equal(family.value, '3');
	assert.equal(studies('Your report', 0).value, '4');
	// Said in the dialog: the page behind it can't be heard.
	const confirmed = () => [...document.querySelectorAll('.clm-admin-dialog .clm-app-notice--success')].map((node) => node.textContent);
	await waitFor(() => confirmed().length === 1, 'the confirmation');
	assert.deepEqual(confirmed(), ['Your report for October 2026 sent.']);

	send('Anele Moyo', 0);
	await waitFor(() => sent().length === 2, 'the other report to be sent');
	assert.deepEqual([sent()[1].body.participantId, sent()[1].body.bibleStudies], ['p-anele', 3]);
});

for (const [label, answerBody] of [
	['is no longer approved', hours.notEligible],
	['gets an answer this page does not know', { ...hours.auxiliaryOverview, mode: 'special' }],
]) {
	test(`Pioneer hours goes, and the application stays, when an auxiliary pioneer ${label}`, async (t) => {
		const harness = await mountShell(t, {
			profile: me(SECRETARY_SCOPES, { pioneerHoursAuxiliary: true }),
			answer: ({ route }) => (route === 'pioneer-hours' ? json(answerBody) : undefined),
		});
		await waitFor(() => harness.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'the Overview');
		harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
		await waitFor(() => harness.content.querySelector('[data-clm-more-target="pioneer-hours"]') !== null, 'More');
		harness.content.querySelector('[data-clm-more-target="pioneer-hours"]').click();
		await waitFor(() => harness.content.textContent.includes('Not available'), 'the plain message');
		assert.equal(harness.content.querySelector('.clm-pioneer-grid'), null);
		assert.equal(harness.content.querySelector('.clm-app-notice--error'), null, 'no error');
		assert.equal(harness.content.querySelector('.clm-ops-section > [role="alert"]').hidden, true, 'no error');
		harness.dom.window.document.querySelector('#clm-admin-back').click();
		await waitFor(() => harness.content.querySelector('[data-clm-more-target="my-report"]') !== null, 'More again');
		assert.deepEqual(
			[...harness.content.querySelectorAll('[data-clm-more-target="pioneer-hours"], [data-clm-more-target="auxiliary-pioneer"]')].map((button) => button.dataset.clmMoreTarget),
			['auxiliary-pioneer'],
		);
	});
}

test('a regular pioneer is offered only Pioneer hours, and never asks with auxiliary=1', async (t) => {
	const regular = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { pioneerHours: true }),
		answer: ({ route, method }) => (route === 'pioneer-hours' && method === 'GET' ? json(hours.overview) : undefined),
	});
	await waitFor(() => regular.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'the Overview');
	regular.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => regular.content.querySelector('[data-clm-more-target="pioneer-hours"]') !== null, 'More');
	assert.deepEqual(
		[...regular.content.querySelectorAll('[data-clm-more-target="pioneer-hours"], [data-clm-more-target="auxiliary-pioneer"]')].map((button) => button.dataset.clmMoreTarget),
		['pioneer-hours'],
	);
	regular.content.querySelector('[data-clm-more-target="pioneer-hours"]').click();
	await waitFor(() => regular.content.querySelector('.clm-pioneer-grid') !== null, 'the hours');
	assert.ok(regular.routes('pioneer-hours').length >= 1 && regular.routes('pioneer-hours').every(({ query }) => Object.keys(query).length === 0));
	assert.equal(regular.content.querySelector('.clm-pioneer-summary'), null);
});

test('a publisher who is neither a regular nor an auxiliary pioneer is offered only the application', async (t) => {
	const neither = await mountShell(t, { profile: me(SECRETARY_SCOPES) });
	await waitFor(() => neither.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'the Overview');
	neither.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => neither.content.querySelector('[data-clm-more-target="auxiliary-pioneer"]') !== null, 'More');
	assert.deepEqual(
		[...neither.content.querySelectorAll('[data-clm-more-target="pioneer-hours"], [data-clm-more-target="auxiliary-pioneer"]')].map((button) => button.dataset.clmMoreTarget),
		['auxiliary-pioneer'],
	);
});

test('a person\'s own sections may send exactly the contract\'s query, and nothing wider', async (t) => {
	const { ownSectionQueryAllowed } = await loadAdminWebApp(t);
	assert.deepEqual(hours.routes.read.query, ['serviceYear', 'auxiliary', 'totals']);
	const read = (query, auxiliaryMode) => ownSectionQueryAllowed('pioneer-hours', 'GET', '/pioneer-hours', query, auxiliaryMode);
	// What the section sends.
	assert.equal(read({}, false), true);
	assert.equal(read(undefined, false), true);
	assert.equal(read({ serviceYear: '2026' }, false), true);
	assert.equal(read(hours.auxiliaryReadRequest.query, true), true);
	assert.equal(read({ serviceYear: '2026', auxiliary: '1' }, true), true);
	// auxiliary=1 only from a section opened for an auxiliary pioneer, and only exactly "1".
	assert.equal(read({ auxiliary: '1' }, false), false);
	for (const value of ['true', '0', '', 1, true, '01', ' 1']) assert.equal(read({ auxiliary: value }, true), false, String(value));
	// totals=1 the same way: only from a section opened for someone with totals and no goal.
	const totalsRead = (query, totalsMode) => ownSectionQueryAllowed('pioneer-hours', 'GET', '/pioneer-hours', query, false, totalsMode);
	assert.equal(totalsRead(hours.totalsReadRequest.query, true), true);
	assert.equal(totalsRead(hours.totalsReadRequest.query, false), false);
	assert.equal(totalsRead({ totals: 'true' }, true), false);
	assert.equal(totalsRead({ auxiliary: '1' }, true), false);
	assert.equal(ownSectionQueryAllowed('pioneer-hours', 'PUT', '/pioneer-hours/2026-12-13', { totals: '1' }, false, true), false);
	// Nothing else, and no other shape of the year.
	assert.equal(read({ auxiliary: '1', participantId: 'p-ruth' }, true), false);
	assert.equal(read({ period: '2026-12' }, true), false);
	for (const value of ['26', '20266', 2026, 'this']) assert.equal(read({ serviceYear: value }, true), false, String(value));
	assert.equal(read([], true), false);
	assert.equal(read('auxiliary=1', true), false);
	// The writes and the application form take no query at all.
	assert.equal(ownSectionQueryAllowed('pioneer-hours', 'PUT', '/pioneer-hours/2026-12-13', {}, true), true);
	assert.equal(ownSectionQueryAllowed('pioneer-hours', 'PUT', '/pioneer-hours/2026-12-13', { auxiliary: '1' }, true), false);
	assert.equal(ownSectionQueryAllowed('pioneer-hours', 'DELETE', '/pioneer-hours/2026-12-13', { auxiliary: '1' }, true), false);
	assert.equal(ownSectionQueryAllowed('pioneer-hours', 'PUT', '/pioneer-hours/goal/2026-12', { auxiliary: '1' }, true), false);
	assert.equal(ownSectionQueryAllowed('auxiliary-pioneer', 'GET', '/auxiliary-pioneer', {}, true), true);
	assert.equal(ownSectionQueryAllowed('auxiliary-pioneer', 'GET', '/auxiliary-pioneer', { auxiliary: '1' }, true), false);
	assert.equal(ownSectionQueryAllowed('auxiliary-pioneer', 'GET', '/pioneer-hours', { auxiliary: '1' }, true), false);
});

test('the button goes once WordPress says the person is no longer a regular pioneer', async (t) => {
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { pioneerHours: true }),
		answer: ({ route }) => (route === 'pioneer-hours' ? json(hours.notEligible) : undefined),
	});
	await waitFor(() => harness.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'the Overview');
	harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="pioneer-hours"]') !== null, 'More');
	harness.content.querySelector('[data-clm-more-target="pioneer-hours"]').click();
	await waitFor(() => harness.content.textContent.includes(hours.refusals.notEligible.body.message), 'the refusal');
	harness.dom.window.document.querySelector('#clm-admin-back').click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="my-report"]') !== null, 'More again');
	assert.equal(harness.content.querySelector('[data-clm-more-target="pioneer-hours"]'), null);
	assert.equal(harness.content.querySelector('[data-clm-more-target="auxiliary-pioneer"]'), null);
});

test('an administrator who is not a pioneer applies from More -> For you, and an approved month is ticked in My report', async (t) => {
	const reports = {
		periods: [{ month: 12, year: 2026 }, { month: 1, year: 2027 }],
		people: [{
			participantId: 'p-sam',
			displayName: 'Sam Mokoena',
			isSelf: true,
			pioneerStatus: 'none',
			isContinuousAuxiliary: false,
			reports: [
				{ month: 12, year: 2026, due: false, dueFrom: '2027-01-01', report: null },
				structuredClone(auxiliary.reportsMonth),
			],
		}],
	};
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES),
		answer: ({ route, method }) => {
			if (route === 'reports' && method === 'GET') return json(reports);
			if (route === 'auxiliary-pioneer' && method === 'GET') return json(auxiliary.form);
			if (route === 'auxiliary-pioneer' && method === 'POST') return json(auxiliary.applyResponse, 201);
			return undefined;
		},
	});
	await waitFor(() => harness.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'the Overview');
	harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="my-report"]') !== null, 'More');
	assert.equal(harness.content.querySelector('[data-clm-more-target="pioneer-hours"]'), null);

	// My report: January 2027 was approved, December was not applied for.
	harness.content.querySelector('[data-clm-more-target="my-report"]').click();
	await waitFor(() => harness.dialog()?.querySelectorAll('.clm-report-month').length === 2, 'the report form');
	const ticks = [...harness.dialog().querySelectorAll('.clm-report-month')].map((month) => [...month.querySelectorAll('.clm-report-check')]
		.find((row) => row.textContent.includes('Auxiliary pioneer this month')).querySelector('input').checked);
	assert.deepEqual(ticks, [false, true]);
	harness.button('Close', harness.dialog()).click();

	const apply = harness.content.querySelector('[data-clm-more-target="auxiliary-pioneer"]');
	assert.equal(apply.querySelector('.clm-more-item-label').textContent, 'Auxiliary pioneer');
	apply.click();
	await waitFor(() => harness.content.querySelector('[data-clm-auxiliary-form]') !== null, 'the form');
	assert.ok(harness.content.textContent.includes(auxiliary.wording.title));
	const boxes = [...harness.content.querySelectorAll('[data-clm-auxiliary-form] input[type="checkbox"]')];
	for (const box of boxes) box.checked = true;
	harness.button(auxiliary.wording.send, harness.content).click();
	await waitFor(() => harness.routes('auxiliary-pioneer').some((call) => call.method === 'POST'), 'the application sent');
	assert.deepEqual(harness.routes('auxiliary-pioneer').find((call) => call.method === 'POST').body, auxiliary.applyRequest);
	await waitFor(() => harness.content.textContent.includes(auxiliary.wording.statuses.open), 'waiting');
});

test('an administrator device with no linked publisher is offered neither', async (t) => {
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, { participant: { participantId: null, displayName: null }, canDecideAuxiliaryPioneer: true }),
	});
	await waitFor(() => harness.content.querySelector('[data-clm-overview-part="header"]') !== null, 'the Overview');
	harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => harness.content.querySelector('.clm-more-group') !== null, 'More');
	assert.equal(harness.content.querySelector('[data-clm-more-target="pioneer-hours"]'), null);
	assert.equal(harness.content.querySelector('[data-clm-more-target="auxiliary-pioneer"]'), null);
});

/**
 * "My field service report" as an administrator opens it from More, with November 2026 due for the
 * person and for someone they report for. [log] is what WordPress says the log holds, at each read.
 */
async function openMyReport(t, { flags = { pioneerHours: true }, status = 'regular', credit = true, log = () => json(hours.overview), carry, olderCore = false } = {}) {
	const reports = structuredClone(selfReports.overview);
	const november = () => [{ year: 2026, month: 11, due: true, dueFrom: '2026-12-01', report: null }];
	const own = reports.people.find((person) => person.isSelf);
	Object.assign(own, { pioneerStatus: status, reports: november() });
	if (credit) own.reportsCredit = true;
	else delete own.reportsCredit;
	reports.people = [own, { ...structuredClone(own), participantId: 'p-child', displayName: 'Anele Mokoena', isSelf: false }];
	const harness = await mountShell(t, {
		profile: me(SECRETARY_SCOPES, flags),
		olderCore,
		answer: ({ route, method, query }) => {
			if (route === 'pioneer-hours' && method === 'GET') return query.serviceYear ? log(query) : json(hours.overview);
			if (route === 'pioneer-hours/carry-forward') return carry();
			if (route === 'reports') return json(reports);
			return undefined;
		},
	});
	// An older ./core draws the Overview as plain lists, without parts.
	await waitFor(() => harness.content.querySelector(olderCore ? '.clm-glance-card' : '[data-clm-overview-part="own-week"]') !== null, 'the Overview');
	harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => harness.moreRow('my-report') !== null, 'More');
	harness.moreRow('my-report').click();
	await waitFor(() => harness.dialog()?.querySelectorAll('.clm-report-form').length === 2, 'both report forms');
	const form = harness.dialog().querySelector('.clm-report-form');
	const box = (label) => [...form.querySelectorAll('label')].find((node) => node.querySelector('span')?.textContent === label)?.querySelector('input');
	return {
		harness,
		form,
		hours: box('Hours'),
		credit: box('Credit hours (optional)'),
		fill: form.querySelector('[data-clm-pioneer-prefill]'),
		carry: form.querySelector('[data-clm-pioneer-carry-forward]'),
		note: () => form.querySelector('.clm-report-pioneer-note').textContent,
		reads: () => harness.routes('pioneer-hours').filter(({ method, query }) => method === 'GET' && query.serviceYear).map(({ query }) => query),
	};
}

/** The log of the contract with [minutes] and [creditMinutes] in November 2026. */
function novemberLog(minutes, creditMinutes, overview = hours.overview) {
	const log = structuredClone(overview);
	Object.assign(log.months.find(({ year, month }) => year === 2026 && month === 11), { minutes, creditMinutes });
	return json(log);
}

test('an administrator fills their own report in from the pioneer log, read again at each tap', async (t) => {
	let logged = [630, 450];
	const report = await openMyReport(t, { log: () => novemberLog(...logged) });
	assert.equal(report.harness.dialog().querySelectorAll('[data-clm-pioneer-prefill]').length, 1, 'never for the other person');
	assert.equal(report.fill.textContent, 'Use my pioneer log');
	assert.equal(report.fill.getAttribute('aria-label'), 'Use my pioneer log: for November 2026');
	assert.equal(report.fill.closest('label'), null, 'a tap on the words of the box is not a tap on the button');
	assert.deepEqual(report.reads(), [], 'nothing is read before the tap');
	assert.equal(report.carry.hidden, true);

	report.fill.click();
	await waitFor(() => report.note() !== '', 'the note');
	assert.deepEqual([report.hours.value, report.credit.value], ['10', '7.5']);
	assert.equal(report.note(), 'Filled in 10 hours and 7.5 credit hours from your pioneer log. 30 min left over.');
	assert.equal(report.carry.hidden, false);

	// The log changed on another phone meanwhile.
	logged = [660, 0];
	report.fill.click();
	await waitFor(() => report.hours.value === '11', 'the newer hours');
	assert.equal(report.credit.value, '');
	assert.equal(report.note(), 'Filled in 11 hours from your pioneer log. No credit hours are logged, so that box was emptied.');
	assert.equal(report.carry.hidden, true, 'nothing left over');

	logged = [0, 0];
	report.hours.value = '4';
	report.fill.click();
	await waitFor(() => report.note() === 'No pioneer hours are logged for November 2026.', 'nothing logged');
	assert.equal(report.hours.value, '4', 'what was typed stays');
	assert.deepEqual(report.reads(), Array(3).fill({ serviceYear: '2027' }));
	assert.equal(report.harness.routes('reports').some(({ method }) => method === 'PUT'), false, 'nothing is sent');
});

test('an administrator carries the minutes left over forward from their own report', async (t) => {
	let refuse = true;
	const report = await openMyReport(t, {
		log: () => novemberLog(630, 0),
		carry: () => (refuse ? json({ code: 'clm_internal', message: 'Not now.' }, 500) : json(hours.carryForwardResponse)),
	});
	report.fill.click();
	await waitFor(() => !report.carry.hidden, 'Carry forward');
	assert.equal(report.carry.getAttribute('aria-label'), 'Carry forward: 30 min from November 2026');
	report.carry.click();
	await waitFor(() => report.harness.dialog().textContent.includes('Not now.'), 'the refusal, in the window');
	assert.deepEqual([report.carry.hidden, report.carry.disabled], [false, false]);

	refuse = false;
	report.carry.click();
	await waitFor(() => report.carry.hidden, 'the minutes to be carried');
	assert.equal(report.note(), 'Carried 30 min forward to 1 December 2026.');
	assert.equal(report.harness.dom.window.document.activeElement, report.fill);
	assert.deepEqual(report.harness.routes('pioneer-hours/carry-forward').at(-1).body, { year: 2026, month: 11, separateCredit: true });
	assert.equal(report.hours.value, '10');
});

test('administrator self-report pioneer log buttons preserve focus inside the dialog across success and error', async (t) => {
	let failLog = false;
	let failCarry = false;
	let logGate = null;
	let carryGate = null;
	const report = await openMyReport(t, {
		log: async () => {
			if (logGate) await logGate;
			if (failLog) return json({ code: 'clm_internal', message: 'Log unavailable.' }, 500);
			return novemberLog(630, 0);
		},
		carry: async () => {
			if (carryGate) await carryGate;
			if (failCarry) return json({ code: 'clm_internal', message: 'Carry refused.' }, 500);
			return json(hours.carryForwardResponse);
		},
	});
	const doc = report.harness.dom.window.document;

	// 1. prefillBtn success: simulate browser blurring focused button to document.body while disabled, then verify focus returns to report.fill.
	let releasePrefillSuccess;
	logGate = new Promise((resolve) => { releasePrefillSuccess = resolve; });
	report.fill.focus();
	assert.equal(doc.activeElement, report.fill);
	report.fill.click();
	await waitFor(() => report.fill.disabled === true, 'prefill enters busy state');
	report.fill.blur();
	assert.equal(doc.activeElement, doc.body, 'browser drops focus to body while button is disabled');
	releasePrefillSuccess();
	await waitFor(() => !report.carry.hidden && !report.fill.disabled, 'prefill success finishes');
	assert.equal(doc.activeElement, report.fill, 'focus returns to prefill button inside the modal dialog');

	// 2. prefillBtn error: button is re-enabled and focus moves to the dialog error message rather than document.body.
	failLog = true;
	let releasePrefillError;
	logGate = new Promise((resolve) => { releasePrefillError = resolve; });
	report.fill.focus();
	report.fill.click();
	await waitFor(() => report.fill.disabled === true, 'prefill error enters busy state');
	report.fill.blur();
	assert.equal(doc.activeElement, doc.body);
	releasePrefillError();
	await waitFor(() => report.harness.dialog().textContent.includes('Log unavailable.') && !report.fill.disabled, 'prefill error displayed');
	assert.equal(report.fill.disabled, false);
	assert.ok(report.harness.dialog().contains(doc.activeElement), 'focus stays inside the dialog on prefill error');
	assert.notEqual(doc.activeElement, doc.body);

	// Re-fill so carryBtn is visible again.
	failLog = false;
	logGate = null;
	report.fill.focus();
	report.fill.click();
	await waitFor(() => !report.carry.hidden && !report.fill.disabled, 'carry button shown again');

	// 3. carryBtn error: button is re-enabled and stays visible while dialog error takes focus inside the dialog.
	failCarry = true;
	let releaseCarryError;
	carryGate = new Promise((resolve) => { releaseCarryError = resolve; });
	report.carry.focus();
	assert.equal(doc.activeElement, report.carry);
	report.carry.click();
	await waitFor(() => report.carry.disabled === true, 'carry error enters busy state');
	report.carry.blur();
	assert.equal(doc.activeElement, doc.body);
	releaseCarryError();
	await waitFor(() => report.harness.dialog().textContent.includes('Carry refused.') && !report.carry.disabled, 'carry error displayed');
	assert.deepEqual([report.carry.hidden, report.carry.disabled], [false, false]);
	assert.ok(report.harness.dialog().contains(doc.activeElement), 'focus stays inside the dialog on carry error');
	assert.notEqual(doc.activeElement, doc.body);

	// 4. carryBtn success: hides carryBtn and moves focus to report.fill.
	failCarry = false;
	let releaseCarrySuccess;
	carryGate = new Promise((resolve) => { releaseCarrySuccess = resolve; });
	report.carry.focus();
	report.carry.click();
	await waitFor(() => report.carry.disabled === true, 'carry success enters busy state');
	report.carry.blur();
	assert.equal(doc.activeElement, doc.body);
	releaseCarrySuccess();
	await waitFor(() => report.carry.hidden, 'carry success hides button');
	assert.equal(doc.activeElement, report.fill, 'focus moves to prefill button after carry-forward succeeds');
});

test('a special pioneer\'s own report is filled in from the log asked for with totals=1', async (t) => {
	const special = await openMyReport(t, {
		flags: { pioneerHours: false, pioneerHoursTotals: true },
		status: 'special',
		log: () => novemberLog(600, 0, hours.totalsOverview),
	});
	special.fill.click();
	await waitFor(() => special.hours.value === '10', 'the hours');
	assert.deepEqual(special.reads(), [{ serviceYear: '2027', totals: '1' }]);
});

test('an approved auxiliary pioneer\'s own report is filled in once the month is ticked', async (t) => {
	const auxiliaryPioneer = await openMyReport(t, {
		flags: { pioneerHours: false, pioneerHoursAuxiliary: true },
		status: 'none',
		credit: false,
		log: () => novemberLog(600, 0, hours.auxiliaryOverview),
	});
	const field = auxiliaryPioneer.fill.closest('.clm-report-field');
	assert.equal(field.hidden, true, 'no hours, and no button, before the month is ticked');
	const tick = [...auxiliaryPioneer.form.querySelectorAll('.clm-report-check')].find((row) => row.textContent.includes('Auxiliary pioneer this month')).querySelector('input');
	tick.click();
	assert.equal(field.hidden, false);
	auxiliaryPioneer.fill.click();
	await waitFor(() => auxiliaryPioneer.hours.value === '10', 'the hours');
	assert.deepEqual(auxiliaryPioneer.reads(), [{ serviceYear: '2027', auxiliary: '1' }]);
});

test('a person who keeps no log has no button in their own report', async (t) => {
	const publisher = await openMyReport(t, { flags: { pioneerHours: false }, status: 'none', credit: false });
	assert.equal(publisher.fill, null);
});

test('a page opened before the update, with a ./core without the log button, keeps its report form', async (t) => {
	const older = await openMyReport(t, { olderCore: true });
	assert.equal(older.fill, null);
	assert.ok(older.hours);
});

test('the log button says what went wrong, and goes when WordPress says the person keeps no log', async (t) => {
	let answer = () => json({ code: 'clm_internal', message: 'The site is busy.' }, 500);
	const report = await openMyReport(t, { log: () => answer() });
	report.hours.value = '3';
	report.fill.click();
	await waitFor(() => report.harness.dialog().textContent.includes('The site is busy.'), 'the error');
	assert.equal(report.fill.disabled, false);

	answer = () => json({ code: 'pioneer_hours_forbidden', message: 'You keep no hours here.' }, 403);
	report.fill.click();
	await waitFor(() => report.fill.closest('.clm-report-pioneer-prefill').hidden, 'the button to go');
	assert.equal(report.hours.value, '3');
});
