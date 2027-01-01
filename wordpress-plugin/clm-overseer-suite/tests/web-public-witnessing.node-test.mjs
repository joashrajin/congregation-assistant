// Run with: node --test wordpress-plugin/clm-overseer-suite/tests/web-public-witnessing.node-test.mjs
// Public witnessing shifts in the iPhone/iPad web app: what ./core reads, the view both
// shells use, and the administrator shell's Public witnessing page.

import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

import {
	createPublicWitnessingView,
	inboxCategoryLabel,
	parseInbox,
	parseOverviewWitnessingShifts,
	parsePublicWitnessing,
	parsePublicWitnessingShift,
	WITNESSING_NAME_SEEN_TEXT,
	witnessingNamesText,
	witnessingPlacesText,
	witnessingShiftsSection,
	witnessingShiftsStatus
} from '../assets/participant-web-core-v1.mjs';
import { countRequests } from './support/open-requests.mjs';

const fixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-public-witnessing-v1.json', import.meta.url), 'utf8'));
const today = fixture.list.today;
const [own, clashing, full, away] = fixture.list.shifts;
const free = fixture.list.shifts.find((shift) => shift.canBook && !shift.away);

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function serverError(code) {
	const answer = fixture.errors.find((error) => error.code === code);
	assert.ok(answer, `${code} is in the contract`);
	return Object.assign(new Error(answer.message), { status: answer.status, code, serverMessage: answer.message });
}

// ---------------------------------------------------------------- what ./core reads

test('every shift of the contract is read, and one that breaks it is left out on its own', () => {
	const read = parsePublicWitnessing(fixture.list);
	assert.equal(read.shifts.length, fixture.list.shifts.length);
	assert.equal(read.lateNoticeHours, fixture.list.lateNoticeHours);
	assert.deepEqual(read.shifts[0].names, ['Daniel Osei']);
	assert.deepEqual(read.shifts[1].names, []);
	assert.equal(parsePublicWitnessingShift({ ...fixture.list.shifts[1], names: null }).names, null, 'a server that does not tell the names');
	assert.equal(read.shifts[1].locationAddress, null, 'no address is no line');

	const broken = [
		{ ...own, shiftId: 'no spaces allowed' },
		{ ...own, date: '2030-02-31' },
		{ ...own, endTime: '25:00' },
		{ ...own, freePlaces: -1 },
		{ ...own, names: 'Daniel Osei' },
		{ ...own, locationName: '' },
		null
	];
	const mixed = parsePublicWitnessing({ ...fixture.list, shifts: [...broken, own, own] });
	assert.equal(mixed.shifts.length, 1, 'a repeated shift is shown once');
	assert.throws(() => parsePublicWitnessing({ shifts: [] }));
	assert.throws(() => parsePublicWitnessing({ today, shifts: null }));
	assert.throws(() => parsePublicWitnessingShift({ ...own, names: undefined }), 'names left out is not "nobody"');
});

test('names are shown only when WordPress sends them, free places always', () => {
	const read = parsePublicWitnessing(fixture.list).shifts;
	assert.equal(witnessingNamesText(read[0]), 'With Daniel Osei');
	assert.equal(witnessingNamesText({ ...read[0], names: [] }), 'Nobody else is booked yet.');
	assert.equal(witnessingNamesText({ ...read[1], names: [] }), '');
	// Should WordPress stop sending names one day, this page shows none.
	assert.equal(witnessingNamesText({ ...read[1], names: null }), '');
	assert.equal(witnessingNamesText({ ...read[1], names: ['Ana Cruz', 'Ben Cole'] }), 'Booked: Ana Cruz, Ben Cole');
	assert.deepEqual([0, 1, 3].map(witnessingPlacesText), ['Full', '1 free place', '3 free places']);
});

test('the Overview takes the person\'s own shifts from today, by date and time', () => {
	const first = fixture.witnessingShifts[0];
	const read = parseOverviewWitnessingShifts({
		witnessingShifts: [
			{ ...first, date: '2030-05-01' },
			{ ...first, shiftId: 'later-that-day', startTime: '15:00', endTime: '16:00' },
			first,
			{ ...first, date: '2030-04-07' },
			{ ...first, shiftId: '' }
		]
	}, today);
	assert.deepEqual(read.map((shift) => `${shift.date} ${shift.startTime}`), ['2030-04-10 09:30', '2030-04-10 15:00', '2030-05-01 09:30']);
	assert.deepEqual(parseOverviewWitnessingShifts({}, today), [], 'an older server sends none');
	assert.deepEqual(parseOverviewWitnessingShifts(null, today), []);
	const { document } = new JSDOM('').window;
	assert.equal(witnessingShiftsSection(document, []), null);
	assert.deepEqual([[], read.slice(0, 1), read].map((shifts) => witnessingShiftsStatus(shifts, today)), ['', '1 shift booked', '3 shifts booked']);
	assert.equal(witnessingShiftsStatus(read, '2030-04-30'), '1 shift booked', 'one that has gone is not counted');
});

test('the four kinds of Inbox item are known, under a name of their own', () => {
	const item = (kind, index) => ({
		id: `w-${index}`, kind, category: 'public_witnessing', title: 'A shift', body: 'It changed.', targetTab: 'field_service',
		occurrenceDate: today, previousDate: null, month: null, year: null, createdAt: '2030-04-08T08:00:00Z', readAt: null
	});
	const kinds = ['assigned', 'changed', 'cancelled', 'late_cancel'].map((kind) => `public_witnessing_${kind}`);
	const inbox = parseInbox({ items: kinds.map(item), unreadCount: 4, version: 'a'.repeat(64) });
	assert.deepEqual(inbox.items.map((entry) => entry.kind), kinds);
	assert.equal(inboxCategoryLabel(inbox.items[0].category), 'Public witnessing');
});

// ---------------------------------------------------------------- the view both shells use

function openView({ list = fixture.list, answer = () => undefined } = {}) {
	const { document } = new JSDOM('<main id="view"></main>').window;
	const container = document.querySelector('#view');
	const seen = { requests: [], questions: [], said: [], own: [], notApproved: [], failed: [] };
	const view = createPublicWitnessingView({
		doc: document,
		container,
		request: async (method, route, body) => {
			seen.requests.push({ method, route, body });
			const special = await answer({ method, route, body, seen });
			if (special !== undefined) return special;
			return method === 'GET' ? list : route.endsWith('/book') ? fixture.booked : fixture.cancelled;
		},
		confirm: (question, proceed) => seen.questions.push({ ...question, proceed }),
		say: (text, kind) => seen.said.push({ text, kind }),
		failed: async (error) => {
			seen.failed.push(error);
			return error.status === 401;
		},
		notApproved: (text) => seen.notApproved.push(text),
		ownShifts: (shifts) => seen.own.push(shifts)
	});
	const button = (shift) => container.querySelector(`[data-clm-pw-shift="${shift.shiftId}|${shift.date}"]`);
	const card = (shift) => button(shift).closest('article');
	const filter = (id) => container.querySelector(`[data-clm-pw-filter="${id}"]`);
	const posts = () => seen.requests.filter((request) => request.method === 'POST');
	return { ...seen, seen, document, container, view, button, card, filter, posts };
}

test('shifts are listed under readable days, each with a button that names it', async () => {
	const page = openView();
	assert.equal(await page.view.load(), true);
	const days = [...page.container.querySelectorAll('h2')].map((heading) => heading.textContent);
	assert.equal(days.length, new Set(fixture.list.shifts.map((shift) => shift.date)).size);
	assert.match(days[0], /April/);
	assert.doesNotMatch(page.container.textContent, /2030-0/);

	const mine = page.card(own);
	assert.match(mine.textContent, /You are booked/);
	assert.match(mine.textContent, /With Daniel Osei/);
	assert.match(mine.textContent, /The key is at the kiosk\./);
	assert.match(page.button(own).getAttribute('aria-label'), /^Cancel my booking.*Station Square/);
	assert.match(page.button(free).getAttribute('aria-label'), /^Book this shift.*Station Square/);
	// Said beside the button that books, and only there.
	assert.equal(page.button(free).previousElementSibling.textContent, WITNESSING_NAME_SEEN_TEXT);
	assert.doesNotMatch(mine.textContent, /will see your name/);

	// Full, or at the time of another shift of theirs: no button, and why.
	assert.equal(page.button(clashing), null);
	assert.equal(page.button(full), null);
	const articles = [...page.container.querySelectorAll('article')];
	assert.match(articles[1].textContent, /Only for North/);
	assert.match(articles[1].textContent, /You have another shift at this time\./);
	assert.match(articles[2].textContent, /Full/);
	assert.match(page.card(away).textContent, /Your away dates include this day\./);
	// As GET /assignments has them: nobody else's name and no notes, since a saved copy can hold them.
	assert.deepEqual(page.seen.own.at(-1), fixture.witnessingShifts);
});

test('the filters show free places or the person\'s own shifts, and say when there are none', async () => {
	const page = openView();
	await page.view.load();
	page.filter('mine').click();
	assert.equal(page.container.querySelectorAll('article').length, 1);
	assert.equal(page.document.activeElement, page.filter('mine'), 'the pressed filter keeps the focus');
	assert.equal(page.filter('mine').getAttribute('aria-pressed'), 'true');
	page.filter('free').click();
	assert.equal(page.container.querySelectorAll('article').length, fixture.list.shifts.filter((shift) => shift.canBook).length);

	const none = openView({ list: { ...fixture.list, shifts: [] } });
	await none.view.load();
	assert.match(none.container.textContent, /There are no shifts in the next four weeks\./);
	none.filter('mine').click();
	assert.match(none.container.textContent, /You have not booked a shift\./);
});

test('booking sends the date, says it worked and reads the list again', async () => {
	const page = openView();
	await page.view.load();
	page.button(free).click();
	page.button(free).click();
	await waitFor(() => page.seen.requests.length === 3, 'the list to be read again');
	assert.deepEqual(page.posts(), [{ method: 'POST', route: `public-witnessing/shifts/${free.shiftId}/book`, body: { date: free.date } }]);
	assert.match(page.said[0].text, /^You are booked: Station Square/);
	assert.equal(page.questions.length, 0);
});

test('away dates ask first: known beforehand, or told by WordPress', async () => {
	const page = openView();
	await page.view.load();
	page.button(away).click();
	assert.equal(page.posts().length, 0, 'nothing is sent before the answer');
	assert.match(page.questions[0].body, /Your away dates include this day\. You can still book the shift\./);
	page.questions[0].proceed();
	await waitFor(() => page.posts().length === 1, 'the booking');
	assert.deepEqual(page.posts()[0].body, fixture.awayRequest);

	let refusals = 0;
	const late = openView({
		answer: ({ method, body }) => {
			if (method === 'GET' || body.awayConfirmed) return undefined;
			refusals += 1;
			throw serverError('clm_public_witnessing_away');
		}
	});
	await late.view.load();
	late.button(free).click();
	await waitFor(() => late.questions.length === 1, 'the question');
	assert.equal(refusals, 1);
	assert.equal(late.said.length, 0, 'a question, not an error');
	late.questions[0].proceed();
	await waitFor(() => late.posts().length === 2, 'the booking again');
	assert.deepEqual(late.posts()[1].body, { date: free.date, awayConfirmed: true });
});

test('cancelling always asks, and says who is told when it is late', async () => {
	const page = openView();
	await page.view.load();
	page.button(own).click();
	assert.equal(page.posts().length, 0);
	assert.equal(page.questions[0].title, 'Cancel your booking?');
	assert.doesNotMatch(page.questions[0].body, /Service Overseer/);
	page.questions[0].proceed();
	await waitFor(() => page.said.length === 1, 'the answer');
	assert.deepEqual(page.posts()[0], { method: 'POST', route: `public-witnessing/shifts/${own.shiftId}/cancel`, body: { date: own.date } });
	assert.match(page.said[0].text, /^Your booking is cancelled/);

	const late = openView({ list: { ...fixture.list, shifts: [{ ...own, lateToCancel: true }] } });
	await late.view.load();
	late.button(own).click();
	assert.match(late.questions[0].body, /less than 48 hours\. The Service Overseer and the Coordinator will be told/);
});

test('a shift that is gone after a cancellation leaves the list', async () => {
	const lists = [fixture.list, { ...fixture.list, shifts: [] }];
	const page = openView({ answer: ({ method }) => (method === 'GET' ? lists.shift() : fixture.gone) });
	await page.view.load();
	page.button(own).click();
	page.questions[0].proceed();
	await waitFor(() => page.container.querySelectorAll('article').length === 0, 'the list without it');
	assert.deepEqual(page.seen.own.at(-1), []);
});

test('a refusal shows WordPress\'s own words and reads the list again', async () => {
	const page = openView({
		answer: ({ method }) => {
			if (method === 'GET') return undefined;
			throw serverError('clm_public_witnessing_full');
		}
	});
	await page.view.load();
	page.button(free).click();
	await waitFor(() => page.seen.requests.length === 3, 'the list again');
	assert.deepEqual(page.said, [{ text: 'This shift is full. Someone else took the last place.', kind: 'error' }]);
	assert.equal(page.button(free).disabled, false);
});

test('losing the approval empties the view; no connection keeps the list or offers to try again', async () => {
	const lost = openView({
		answer: ({ method }) => {
			if (method === 'GET') return undefined;
			throw serverError('clm_public_witnessing_not_approved');
		}
	});
	await lost.view.load();
	lost.button(free).click();
	await waitFor(() => lost.notApproved.length === 1, 'the end of the view');
	assert.equal(lost.container.children.length, 0);

	let offline = true;
	const page = openView({
		answer: ({ method }) => {
			if (offline && method === 'GET') throw new Error('Load failed');
			return undefined;
		}
	});
	assert.equal(await page.view.load(), false);
	const retry = page.container.querySelector('[data-clm-retry]');
	assert.ok(retry);
	offline = false;
	retry.click();
	await waitFor(() => page.container.querySelectorAll('article').length > 0, 'the shifts');
	offline = true;
	assert.equal(await page.view.load(), false);
	assert.ok(page.container.querySelectorAll('article').length > 0, 'what was shown stays');
	assert.equal(page.said.at(-1).kind, 'error');
});

test('an answer that comes after the view was cleared is not drawn', async () => {
	let release;
	const page = openView({ answer: () => new Promise((resolve) => { release = () => resolve(fixture.list); }) });
	const loading = page.view.load();
	page.view.clear();
	release();
	assert.equal(await loading, false);
	assert.equal(page.container.children.length, 0);
	assert.equal(page.seen.own.length, 0);
});

// ---------------------------------------------------------------- the administrator shell

const origin = 'https://example.test';
const deviceId = 'admin-witnessing-device';

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function assignments() {
	return {
		from: '2030-04-06',
		to: '2030-07-29',
		witnessingShifts: fixture.witnessingShifts,
		overview: {
			contractVersion: 1, generatedAt: '2030-04-08T08:30:00+02:00', from: '2030-04-06', to: '2030-07-29', today,
			weekStart: '2030-04-08', weekEnd: '2030-04-14', timezone: 'Africa/Johannesburg', revision: 'f'.repeat(64), items: []
		}
	};
}

async function mountAdminShell(t, { publicWitnessing = true, scopes = ['schedule:read', 'assignments:self'], answer = () => undefined, olderCore = false, offline } = {}) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-witnessing-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	const core = readFileSync(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8');
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		// A page opened before this feature keeps the ./core it had, without these functions.
		writeFile(join(directory, 'core'), olderCore
			? core.replace(/^export (function (?:createPublicWitnessingView|parseOverviewWitnessingShifts|witnessingShiftsSection|witnessingShiftsStatus)\b)/gm, '$1')
			: core, 'utf8'),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8')
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const dom = new JSDOM(`<!doctype html><body><main class="clm-participant-shell">
		<p id="clm-app-message" role="status" tabindex="-1"></p>
		<section id="clm-admin-panel" hidden>
			<header>
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h1 id="clm-admin-title"></h1>
				<p id="clm-admin-status"></p>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" type="button"></button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main></body>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });
	const requests = [];
	const messages = [];
	const open = countRequests(t);
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Node: dom.window.Node,
		crypto: webcrypto,
		navigator: { userAgent: 'node-test' },
		fetch: async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const method = options.method || 'GET';
			const body = options.body ? JSON.parse(String(options.body)) : null;
			requests.push({ route, method, body });
			const custom = await answer({ route, method, body });
			if (custom !== undefined) return custom;
			if (route === 'me') {
				return json({
					deviceId, mode: 'admin', scopes, wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false,
					participant: { participantId: 'p-pub1', displayName: 'Sam Publisher' },
					...(publicWitnessing ? { publicWitnessing: true } : {})
				});
			}
			if (route === 'assignments') return json(assignments());
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'public-witnessing') return json(fixture.list);
			if (route.startsWith('public-witnessing/shifts/')) return json(route.endsWith('/book') ? fixture.booked : fixture.cancelled);
			// What else the Overview and More ask for is not there on this site.
			if (['schedule', 'overview/admin', 'hall-duties', 'territory-servant'].includes(route)) return json({ code: 'rest_no_route', message: 'No route.' }, 404);
			throw new Error(`Unexpected request: ${method} ${route}`);
		}
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, value, writable: true });
	}
	t.after(async () => {
		// A redraw or an answer on its way still finds the page.
		await open.ended();
		for (const [name, descriptor] of previous) {
			if (descriptor === null) delete globalThis[name];
			else Object.defineProperty(globalThis, name, descriptor);
		}
		dom.window.close();
	});
	const keyPair = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const session = {
		deviceId, mode: 'admin', scopes,
		accessToken: 'A'.repeat(43), accessExpiresAt: '2030-05-10 09:00:00',
		refreshToken: 'B'.repeat(43), refreshExpiresAt: '2030-06-10 09:00:00'
	};
	const doc = dom.window.document;
	const shell = await admin.mountAdminShell({
		root: doc.querySelector('.clm-participant-shell'),
		deviceId,
		session,
		privateKey: keyPair.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.308',
		helpers: { showMessage: (text, kind = 'info') => messages.push({ text, kind }), ...(offline ? { offline } : {}) },
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => false
	});
	const content = doc.querySelector('#clm-admin-content');
	await waitFor(() => requests.some((request) => request.route === 'assignments') && content.textContent.includes(olderCore ? 'Needs you' : 'Your own week'), 'the Overview');
	const button = (shift) => content.querySelector(`[data-clm-pw-shift="${shift.shiftId}|${shift.date}"]`);
	return { doc, shell, content, requests, messages, button, ended: open.ended, tabs: () => admin.tabsForScopes(scopes, null, { publicWitnessing }).map((tab) => tab.id) };
}

test('an approved administrator books and cancels their own shifts in a tab of its own', async (t) => {
	const page = await mountAdminShell(t);
	assert.ok(page.tabs().includes('public-witnessing'));
	// A row of their own week, and from its dialog to the page.
	const row = () => [...page.content.querySelectorAll('.clm-row')].find((node) => node.textContent.includes('Public witnessing'));
	assert.match(row().textContent, /Station Square/);
	row().click();
	const shown = page.doc.querySelector('.clm-ops-dialog-overlay');
	assert.match(shown.textContent, /1 Rail Road/);
	assert.match(shown.querySelector('.clm-assignment-date .clm-nowrap').textContent, /9:30.*11:00/, 'both times on one line');
	[...shown.querySelectorAll('button')].find((button) => button.textContent === 'See all shifts').click();
	await waitFor(() => page.button(free) !== null, 'the shifts');
	assert.equal(page.doc.querySelector('.clm-ops-dialog-overlay'), null);
	assert.equal(page.doc.querySelector('#clm-admin-title').textContent, 'Public witnessing');

	page.button(free).click();
	await waitFor(() => page.messages.some((message) => message.text.startsWith('You are booked')), 'the booking');
	page.button(own).click();
	const dialog = page.doc.querySelector('.clm-ops-dialog-overlay');
	assert.match(dialog.textContent, /Cancel your booking\?/);
	[...dialog.querySelectorAll('button')].find((button) => button.textContent === 'Cancel my booking').click();
	await waitFor(() => page.messages.some((message) => /cancelled/i.test(message.text)), 'the cancellation');
	assert.equal(page.doc.querySelector('.clm-ops-dialog-overlay'), null);

	// More counts what the page has.
	page.doc.querySelector('[data-clm-admin-view="slot:more"]').click();
	const entry = () => page.content.querySelector('[data-clm-more-target="public-witnessing"]');
	assert.equal(entry().closest('section').querySelector('h2').textContent, 'Field service');
	await waitFor(() => entry().getAttribute('aria-label') === 'Public witnessing, 1 shift booked', 'the count');
});

test('Refresh on More counts the shifts again, and a refusal that comes while More is open takes the row away', async (t) => {
	const refusal = fixture.errors.find((error) => error.code === 'clm_public_witnessing_not_approved');
	let shifts = fixture.witnessingShifts;
	let failing = false;
	let refuse = null;
	const page = await mountAdminShell(t, {
		answer: ({ route }) => {
			if (route === 'assignments') return failing ? json({ code: 'clm_bad_request', message: 'No.' }, 400) : json({ ...assignments(), witnessingShifts: shifts });
			if (route === 'public-witnessing') return json({ ...fixture.list, shifts: fixture.list.shifts.map((shift) => ({ ...shift, booked: false })) });
			if (route.endsWith('/book')) return new Promise((resolve) => { refuse = () => resolve(json(refusal, refusal.status)); });
			return undefined;
		}
	});
	const row = () => page.content.querySelector('[data-clm-more-target="public-witnessing"]');
	const status = () => row()?.getAttribute('aria-label') ?? null;
	const more = () => page.doc.querySelector('[data-clm-admin-view="slot:more"]').click();
	const refresh = () => page.doc.querySelector('#clm-admin-refresh').click();
	more();
	assert.equal(status(), 'Public witnessing, 1 shift booked');
	const second = { ...fixture.witnessingShifts[0], date: '2030-04-17' };
	shifts = [...fixture.witnessingShifts, second];
	refresh();
	await waitFor(() => status() === 'Public witnessing, 2 shifts booked', 'the shift somebody else added');
	// Without an answer the count stays, and More says that a part did not come.
	failing = true;
	shifts = [];
	refresh();
	await waitFor(() => page.messages.some((message) => message.text === 'Some of More could not be loaded.'), 'what went wrong');
	assert.equal(status(), 'Public witnessing, 2 shifts booked');
	failing = false;
	refresh();
	await waitFor(() => row() !== null && status() === null, 'no shift any more');

	row().click();
	await waitFor(() => page.button(free) !== null, 'the shifts');
	page.button(free).click();
	await waitFor(() => refuse !== null, 'the booking to be sent');
	more();
	await waitFor(() => row() !== null, 'More');
	// What More still reads would draw it again too.
	await page.ended();
	refuse();
	await waitFor(() => page.messages.some((message) => message.text === refusal.message), 'why');
	assert.equal(row(), null, 'the row goes with the approval, also for somebody without a booking');
});

test('assignments that the page overtook are saved with the person\'s own shifts, and nobody else\'s name', async (t) => {
	const saved = [];
	let held = null;
	const offline = {
		isEnabled: () => true,
		saveSnapshot: async (kind, raw) => { if (kind === 'assignments') saved.push(structuredClone(raw)); return true; },
		loadSnapshot: async () => null,
		listMaps: async () => [],
		pruneForScopes: async () => {},
		clearAll: async () => {},
		shouldFallbackToOffline: () => false
	};
	let holding = false;
	const page = await mountAdminShell(t, {
		offline,
		answer: ({ route }) => {
			if (route !== 'assignments') return undefined;
			// Before the shift was booked.
			const answer = json({ ...assignments(), witnessingShifts: [] });
			return holding ? new Promise((resolve) => { held = () => resolve(answer); }) : answer;
		}
	});
	page.doc.querySelector('[data-clm-admin-view="slot:more"]').click();
	holding = true;
	page.doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => held !== null, 'the request');
	page.content.querySelector('[data-clm-more-target="public-witnessing"]').click();
	await waitFor(() => page.button(free) !== null, 'the shifts');
	const before = saved.length;
	held();
	await waitFor(() => saved.length > before, 'the saved copy');
	assert.deepEqual(saved.at(-1).witnessingShifts, fixture.witnessingShifts);
	assert.doesNotMatch(JSON.stringify(saved.at(-1)), /Daniel Osei|kiosk|banner/);
});

test('the tab is only for somebody approved whose device has their own assignments, and ends with the approval', async (t) => {
	const refusal = fixture.errors.find((error) => error.code === 'clm_public_witnessing_not_approved');
	const page = await mountAdminShell(t, { answer: ({ route }) => (route === 'public-witnessing' ? json(refusal, refusal.status) : undefined) });
	await page.shell.showTab('public-witnessing');
	await waitFor(() => page.doc.querySelector('#clm-admin-title').textContent === 'Overview', 'the Overview again');
	await waitFor(() => page.messages.some((message) => message.text === refusal.message), 'why');
	await page.shell.showTab('public-witnessing').catch(() => {});
	assert.notEqual(page.doc.querySelector('#clm-admin-title').textContent, 'Public witnessing');
});

test('Refresh takes the shifts and the names away once GET me says the approval ended, also when the list does not answer', async (t) => {
	let approved = true;
	let me = 0;
	let overviewHeld = true;
	const overviews = [];
	const silent = [];
	const page = await mountAdminShell(t, {
		answer: ({ route }) => {
			if (route === 'public-witnessing' && !approved) return new Promise((resolve) => { silent.push(() => resolve(undefined)); });
			if (route === 'assignments' && !approved) return overviewHeld ? new Promise((resolve) => { overviews.push(() => resolve(undefined)); }) : undefined;
			if (route !== 'me') return undefined;
			me += 1;
			return json({
				deviceId, mode: 'admin', scopes: ['schedule:read', 'assignments:self'], wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false,
				participant: { participantId: 'p-pub1', displayName: 'Sam Publisher' }, ...(approved ? { publicWitnessing: true } : {})
			});
		}
	});
	const title = () => page.doc.querySelector('#clm-admin-title').textContent;
	const inMenu = () => {
		const more = page.doc.querySelector('[data-clm-admin-view="slot:more"]');
		if (!more) return page.doc.querySelector('[data-clm-admin-view="public-witnessing"]') !== null;
		more.click();
		return page.content.querySelector('[data-clm-more-target="public-witnessing"]') !== null;
	};
	assert.ok(inMenu());
	await page.shell.showTab('public-witnessing');
	await waitFor(() => page.content.textContent.includes('Daniel Osei'), 'the names');

	// Still approved: the page stays, with the list read again.
	const lists = () => page.requests.filter((request) => request.route === 'public-witnessing').length;
	const before = { lists: lists(), me };
	page.doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => lists() > before.lists && me > before.me && page.content.textContent.includes('Daniel Osei'), 'the list again');
	await waitFor(() => page.doc.querySelector('#clm-admin-refresh').disabled === false, 'the refresh to end');
	assert.equal(title(), 'Public witnessing');

	approved = false;
	page.doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => title() === 'Overview', 'the page to close');
	assert.doesNotMatch(page.content.textContent, /Daniel Osei|Station Square/, 'the names and the shifts go before the Overview has loaded');
	await waitFor(() => overviews.length > 0, 'the Overview to be asked for');
	overviewHeld = false;
	overviews.forEach((answer) => answer());
	await waitFor(() => page.messages.some((message) => /Your responsibilities changed in WordPress/.test(message.text)), 'why');
	assert.equal(inMenu(), false);
	// The silent requests end, so that nothing still waits for its turn after the test.
	for (const answer of silent) answer();
	await page.ended();
});

test('of two Refreshes close together the later answer counts, in whatever order they come', async (t) => {
	for (const order of [[0, 1], [1, 0]]) {
		const held = [];
		let holding = false;
		const page = await mountAdminShell(t, {
			answer: ({ route }) => {
				if (route !== 'me') return undefined;
				const answer = (approved) => json({
					deviceId, mode: 'admin', scopes: ['schedule:read', 'assignments:self'], wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false,
					participant: { participantId: 'p-pub1', displayName: 'Sam Publisher' }, ...(approved ? { publicWitnessing: true } : {})
				});
				if (!holding) return answer(true);
				// Approved when the first Refresh asked, and not any more when the second one did.
				const approved = held.length === 0;
				return new Promise((resolve) => { held.push(() => resolve(answer(approved))); });
			}
		});
		const title = () => page.doc.querySelector('#clm-admin-title').textContent;
		const refresh = page.doc.querySelector('#clm-admin-refresh');
		await page.shell.showTab('public-witnessing');
		await waitFor(() => page.content.textContent.includes('Daniel Osei') && !refresh.disabled, 'the names');
		await page.ended();
		holding = true;
		for (const asked of [1, 2]) {
			await waitFor(() => !refresh.disabled, 'the button');
			refresh.click();
			await waitFor(() => held.length === asked, `GET me ${asked}`);
		}
		await waitFor(() => !refresh.disabled, 'the list again');
		holding = false;
		held[order[0]]();
		await page.ended();
		assert.equal(title(), order[0] === 0 ? 'Public witnessing' : 'Overview');
		held[order[1]]();
		await waitFor(() => title() === 'Overview', 'the page to close');
		await page.ended();
		assert.equal(title(), 'Overview');
		assert.doesNotMatch(page.content.textContent, /Daniel Osei/);
	}
});

test('an administrator who is not approved, or whose page still has the older ./core, has no tab', async (t) => {
	const page = await mountAdminShell(t, { publicWitnessing: false });
	assert.equal(page.tabs().includes('public-witnessing'), false);
	const older = await mountAdminShell(t, { olderCore: true });
	await older.shell.showTab('public-witnessing').catch(() => {});
	assert.equal(older.requests.some((request) => request.route === 'public-witnessing'), false);
	assert.doesNotMatch(older.content.textContent, /Public witnessing/);
});

/* The same shell with Maintenance: what is typed on a task card outlives a Refresh and another section. */

const maintenanceFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-maintenance-v1.json', import.meta.url), 'utf8'));

function maintenanceSite({ maintenance = true } = {}) {
	const site = { maintenance, inbox: [], answers: true };
	site.answer = ({ route, method }) => {
		if (route === 'me') {
			return json({
				deviceId, mode: 'admin', scopes: ['schedule:read', 'assignments:self'], wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false,
				participant: { participantId: 'p-pub1', displayName: 'Sam Publisher' }, ...(site.maintenance ? { maintenance: true } : {})
			});
		}
		if (route === 'inbox') return json({ items: site.inbox, unreadCount: 0, version: 'a'.repeat(64) });
		if (route === 'maintenance/candidates') return json(maintenanceFixture.candidates);
		if (route === 'maintenance' && method === 'GET') return site.answers ? json(maintenanceFixture.overview) : json({ message: 'The database is busy.' }, 500);
		return undefined;
	};
	return site;
}

test('notes typed on a task card stay after Refresh and another section, and go when the access ends', async (t) => {
	const site = maintenanceSite();
	const page = await mountAdminShell(t, { publicWitnessing: false, answer: site.answer });
	const notes = () => page.content.querySelector('[data-clm-maint-key="repair-notes"]');
	const refresh = page.doc.querySelector('#clm-admin-refresh');
	await page.shell.showTab('maintenance');
	page.content.querySelector('[data-clm-maint-key="open:asg-1"]').click();
	notes().value = 'The example gate squeaks.';
	notes().dispatchEvent(new page.doc.defaultView.Event('input'));
	const reads = () => page.requests.filter((request) => request.route === 'maintenance').length;
	const before = reads();
	refresh.click();
	await waitFor(() => reads() > before && !refresh.disabled, 'the cards again');
	assert.equal(notes().value, 'The example gate squeaks.');
	await page.shell.showTab('overview');
	assert.equal(notes(), null);
	site.answers = false;
	await page.shell.showTab('maintenance');
	assert.equal(notes().value, 'The example gate squeaks.');

	site.maintenance = false;
	await waitFor(() => !refresh.disabled, 'the refresh button');
	refresh.click();
	await waitFor(() => page.doc.querySelector('#clm-admin-title').textContent === 'Overview', 'the page to close');
	// The Overview takes its place a moment after the title changes.
	await waitFor(() => page.content.querySelector('.clm-maintenance') === null, 'the cards to go');
	await page.ended();
});

test('the message of somebody\'s first task card opens it in the administrator web app too', async (t) => {
	const site = maintenanceSite({ maintenance: false });
	const page = await mountAdminShell(t, { publicWitnessing: false, answer: site.answer });
	site.inbox = [{
		id: 'm-1', kind: 'maintenance_assigned', category: 'maintenance', title: 'Maintenance task assigned', body: 'Example gate check', targetTab: 'assignments',
		occurrenceDate: null, previousDate: null, month: null, year: null, createdAt: '2030-04-08T09:00:00Z', readAt: '2030-04-08T09:00:00Z'
	}];
	page.doc.querySelector('#clm-admin-inbox-btn').click();
	const row = () => page.content.querySelector('[data-clm-inbox-id="m-1"]');
	await waitFor(() => row() !== null, 'the message');
	row().click();
	await waitFor(() => page.messages.some((message) => message.text.startsWith('There are no task cards to open')), 'the answer without a card');
	site.maintenance = true;
	row().click();
	await waitFor(() => page.content.querySelector('[data-clm-maint-key="open:asg-1"]') !== null, 'the task card');
	assert.equal(page.doc.querySelector('#clm-admin-title').textContent, 'Maintenance');
	await page.ended();
});

test('a message about a task card opens exactly that card in the administrator web app; without the card the list, with a message', async (t) => {
	const site = maintenanceSite();
	const page = await mountAdminShell(t, { publicWitnessing: false, answer: site.answer });
	const item = {
		id: 'm-1', kind: 'maintenance_assigned', category: 'maintenance', title: 'Maintenance task assigned', body: 'Example gate check', targetTab: 'assignments', assignmentId: 'asg-1',
		occurrenceDate: null, previousDate: null, month: null, year: null, createdAt: '2030-04-08T09:00:00Z', readAt: '2030-04-08T09:00:00Z'
	};
	site.inbox = [item, { ...item, id: 'm-2', assignmentId: 'asg-gone' }];
	const press = async (id) => {
		page.doc.querySelector('#clm-admin-inbox-btn').click();
		const row = () => page.content.querySelector(`[data-clm-inbox-id="${id}"]`);
		await waitFor(() => row() !== null, 'the message');
		row().click();
	};
	await press('m-1');
	await waitFor(() => page.doc.activeElement.textContent === 'Example gate check (EX-02)', 'the focus on the card');
	await press('m-2');
	await waitFor(() => page.content.querySelector('[data-clm-maint-key="open:asg-1"]') !== null, 'the list');
	assert.ok(page.messages.some((message) => message.text.startsWith('That task card is not here any more.')));
	await page.ended();
});
