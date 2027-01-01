import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { NOTIFICATION_OFFER_DISMISSED_KEY, siteTimeText } from '../assets/participant-web-core-v1.mjs';
import { familyRecordSite } from './support/family-record-site.mjs';
import { countRequests } from './support/open-requests.mjs';

/*
 * The Overview (the next part, To do, Coming up) and More with its pages, in
 * the real page of the web app. What Coming up holds and how its rows read is
 * tested in participant-web-overview-coming-up.node-test.mjs.
 */

const origin = 'https://example.test';

function fixture(name) {
	return JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
}

const reportsFixture = fixture('mobile-self-reports-v1.json').overview;
const hallPlan = fixture('mobile-hall-duties-v2.json').plan;
const pioneerFixture = fixture('mobile-pioneer-hours-v1.json');
const scheduleFixture = fixture('mobile-schedule-participant-v1.json');
const moreOrder = fixture('more-order-v1.json');
const groupLeaderFixture = fixture('mobile-group-leader-v1.json');
const servantFixture = fixture('mobile-territory-servant-v1.json');
const shepherdingFixture = fixture('mobile-shepherding-v1.json');
const meetingsFixture = fixture('mobile-field-service-meetings-v1.json');

function shellMarkup() {
	const template = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
	const values = {
		rest_root: `${origin}/wp-json/clm-mobile/v1/`,
		app_url: `${origin}/clm/app/`,
		service_worker_url: `${origin}/clm/app/service-worker`,
		version: '0.1.300',
	};
	return template.slice(template.indexOf('<body>') + 6, template.indexOf('</body>'))
		.replace(/<\?php\s+esc_(?:html|attr)_e\(\s*'((?:[^'\\]|\\.)*)',\s*'clm-overseer-suite'\s*\);\s*\?>/g, (_, text) => text.replace(/\\'/g, "'"))
		.replace(/<\?php\s+echo\s+esc_(?:url|attr)\(\s*\$(\w+)\s*\);\s*\?>/g, (_, name) => values[name] ?? '')
		.replace(/<\?php[\s\S]*?\?>/g, '')
		.replace(/<script[\s\S]*?<\/script>/g, '');
}

function createIndexedDb(initialConnection) {
	const databases = new Map();
	const store = (dbName, storeName) => {
		if (!databases.has(dbName)) databases.set(dbName, new Map());
		const stores = databases.get(dbName);
		if (!stores.has(storeName)) stores.set(storeName, new Map());
		return stores.get(storeName);
	};
	if (initialConnection !== undefined) {
		store('clm-participant-web-v1', 'state').set('connection', initialConnection);
	}
	const database = (dbName) => ({
		close() {},
		objectStoreNames: { contains: (name) => databases.get(dbName)?.has(name) ?? false },
		createObjectStore: (name) => {
			store(dbName, name);
		},
		transaction(storeName) {
			const records = store(dbName, storeName);
			let completed = false;
			const transaction = {
				error: null,
				onabort: null,
				oncomplete: null,
				onerror: null,
				objectStore() {
					const finish = () => {
						if (completed) return;
						completed = true;
						queueMicrotask(() => queueMicrotask(() => transaction.oncomplete?.()));
					};
					const read = (value) => {
						const request = { result: undefined, onsuccess: null, onerror: null };
						queueMicrotask(() => {
							request.result = value();
							request.onsuccess?.();
							finish();
						});
						return request;
					};
					return {
						clear() {
							records.clear();
							finish();
						},
						delete(key) {
							records.delete(key);
							finish();
						},
						get: (key) => read(() => records.get(key)),
						getAllKeys: () => read(() => [...records.keys()]),
						put(value, key) {
							records.set(key, value);
							finish();
						},
					};
				},
			};
			return transaction;
		},
	});
	return {
		open(dbName) {
			const existed = databases.has(dbName);
			const request = { result: null, onblocked: null, onerror: null, onsuccess: null, onupgradeneeded: null };
			queueMicrotask(() => {
				request.result = database(dbName);
				if (!existed) request.onupgradeneeded?.();
				request.onsuccess?.();
			});
			return request;
		},
		records: (dbName, storeName) => store(dbName, storeName),
	};
}

async function connectedRecord(deviceId = 'new-device') {
	const signingKeys = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const storageKey = await webcrypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
	const session = {
		deviceId,
		mode: 'participant',
		scopes: ['session:self', 'assignments:self'],
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-04-10 09:00:00',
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
	return {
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
		sessionVersion: 1,
		refreshStartedAt: null,
		refreshOwner: null,
		refreshLeaseUntil: 0,
		connectionOwner: 'new-owner',
		enrollmentStartedAt: null,
		enrollmentOwner: null,
		enrollmentLeaseUntil: 0,
	};
}

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

/** WordPress's refusal of a device that was disconnected: the one answer to a refresh that ends the connection. */
function authFailed() {
	return json({ code: 'clm_mobile_auth_failed', message: 'Mobile authentication failed.' }, 401);
}

async function waitFor(predicate, description) {
	const deadline = performance.now() + 20_000;
	while (!predicate()) {
		if (performance.now() >= deadline) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

/** Wednesday 9 January 2030, the day of the schedule fixture. */
const TODAY = '2030-01-09';

function part(id, occurrenceDate, title, over = {}) {
	return {
		id,
		occurrenceDate,
		type: 'meeting_part',
		title,
		role: 'student',
		roleLabel: 'Student',
		status: 'active',
		contextLabel: null,
		previousDate: null,
		rescheduled: false,
		circuitVisit: false,
		bucket: occurrenceDate === TODAY ? 'today' : occurrenceDate <= '2030-01-13' ? 'thisWeek' : 'upcoming',
		revision: 'a'.repeat(64),
		...over,
	};
}

function assignmentsAnswer({ items = [], today = TODAY, weekStart = '2030-01-07', weekEnd = '2030-01-13', timezone = 'Africa/Johannesburg', from = '2030-01-01', to = '2030-04-30', selfService } = {}) {
	return {
		from,
		to,
		overview: {
			contractVersion: 1, generatedAt: `${today}T08:30:00Z`, from, to, today, weekStart, weekEnd, timezone, revision: 'b'.repeat(64), items,
		},
		...(selfService ? { selfService: { today, noticeMinDays: 0, reasonMaxLength: 200, awayDates: false, notices: [], noticeTargets: {}, ...selfService } } : {}),
	};
}

function notice(id, title, over = {}) {
	return {
		id,
		title,
		body: `${title} was read.`,
		category: 'general',
		isPinned: false,
		isStanding: false,
		audienceType: 'all',
		audienceGroupId: null,
		audienceLabel: 'All publishers',
		authorName: 'Sam Secretary',
		createdAt: '2029-12-20 09:00:00',
		updatedAt: null,
		expiresAt: '2100-01-01 09:00:00',
		mine: false,
		attachments: [],
		...over,
	};
}

const board = (...messages) => ({ messages, canSend: false, version: 'a'.repeat(32) });

/** Ruth's own report for October is due and not sent; nobody else is on her phone. */
function reportsNotSent() {
	const [ruth] = structuredClone(reportsFixture.people);
	ruth.reports[0].report = null;
	return { ...structuredClone(reportsFixture), people: [ruth] };
}

/**
 * The web app, connected. `answers` has the answer of each route: a body, a Response, or a
 * function of the request that gives one; it may be changed between requests. `notifications`
 * is a browser that has allowed them and has a subscription, `hash` what the address ends with,
 * and `keepCopy` false a device that keeps no saved copy. `ops` has the real sections of ./admin-ops.
 * `loads` false: WordPress does not answer at first, and `quietReports` false: nor are the
 * reports waited for.
 */
async function openApp(t, {
	answers = {}, me = {}, indexedDb = null, deviceId = 'new-device', notifications = false, hash = '', keepCopy = true, storage = {}, ops = false, loads = true, quietReports = loads,
} = {}) {
	const dom = new JSDOM(`<!doctype html><html><body>${shellMarkup()}</body></html>`, { url: `${origin}/clm/app/`, pretendToBeVisual: true });
	const doc = dom.window.document;
	if (!keepCopy) dom.window.localStorage.setItem('clm-app-keep-offline-copy', '0');
	for (const [key, value] of Object.entries(storage)) dom.window.localStorage.setItem(key, value);
	const windowListeners = new Map();
	const workerListeners = [];
	const database = indexedDb ?? createIndexedDb(await connectedRecord(deviceId));
	const requests = [];
	const timers = new Set();
	work = countRequests(t);
	const all = {
		me: {
			deviceId,
			mode: 'participant',
			scopes: ['session:self', 'assignments:self'],
			participant: { participantId: 'participant-self', displayName: 'Thandi Test' },
			personalTerritories: false,
			...me,
		},
		assignments: assignmentsAnswer(),
		messages: board(),
		'hall-duties': () => json({}, 404),
		'territory-servant': servantFixture.notServant,
		inbox: { items: [], unreadCount: 0, version: 'a'.repeat(64) },
		reports: () => json({}, 404),
		'shepherding-calls': shepherdingFixture.bundle,
		...answers,
	};
	const worker = { pushManager: { getSubscription: async () => ({ endpoint: 'https://push.example/1' }) } };
	const browserNavigator = {
		standalone: true,
		...(notifications ? { serviceWorker: { addEventListener: (type, listener) => { if (type === 'message') workerListeners.push(listener); }, register: async () => worker, ready: Promise.resolve(worker) } } : {}),
	};
	const globals = {
		crypto: webcrypto,
		document: doc,
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const request = {
				route: parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, ''),
				query: Object.fromEntries(parsed.searchParams),
				method: options.method || 'GET',
				body: options.body ? JSON.parse(String(options.body)) : null,
			};
			requests.push(request);
			const answer = all[request.route];
			if (answer === undefined) throw new Error(`Unexpected request: ${request.method} ${request.route}`);
			const given = typeof answer === 'function' ? await answer(request) : answer;
			return given instanceof Response ? given : json(given);
		},
		FileReader: dom.window.FileReader,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLElement: dom.window.HTMLElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		indexedDB: database,
		navigator: browserNavigator,
		window: {
			addEventListener: (type, listener) => windowListeners.set(type, listener),
			clearTimeout,
			crypto: webcrypto,
			indexedDB: database,
			localStorage: dom.window.localStorage,
			location: new URL(`${origin}/clm/app/${hash}`),
			matchMedia: () => ({ matches: true }),
			navigator: browserNavigator,
			scrollTo() {},
			sessionStorage: dom.window.sessionStorage,
			setTimeout: (...args) => {
				const timer = setTimeout(...args);
				timers.add(timer);
				return timer;
			},
			...(notifications ? { Notification: { permission: 'granted' }, PushManager: class {} } : {}),
		},
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, value, writable: true });
	}
	const directory = await mkdtemp(join(tmpdir(), 'clm-participant-overview-more-'));
	let closed = false;
	const close = async () => {
		if (closed) return;
		closed = true;
		// What was still being asked is answered before the page goes.
		await settle();
		await waitFor(() => doc.querySelector('.clm-participant-shell').getAttribute('aria-busy') !== 'true', 'the page to be idle');
		await settle();
		// A closed page runs no timers any more, such as the one that ends a highlight.
		timers.forEach(clearTimeout);
		for (const [name, descriptor] of previous) {
			if (descriptor === null) delete globalThis[name];
			else Object.defineProperty(globalThis, name, descriptor);
		}
		await rm(directory, { force: true, recursive: true });
		dom.window.close();
	};
	t.after(close);
	await Promise.all([
		copyFile(new URL('../assets/participant-web-app.mjs', import.meta.url), join(directory, 'participant-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		...(ops ? [copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops'))] : []),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	await import(pathToFileURL(join(directory, 'participant-web-app.mjs')).href);
	const subtitle = doc.querySelector('#clm-participant-subtitle');
	const refreshButton = doc.querySelector('#clm-refresh');
	const reads = (route) => requests.filter((request) => request.method === 'GET' && request.route === route).length;
	const idle = () => subtitle.textContent.includes('Updated') && !refreshButton.disabled;
	const toastText = doc.querySelector('#clm-app-toast-text');
	await waitFor(() => (loads ? idle() : toastText.textContent !== '' && !refreshButton.disabled), 'the Overview to load');
	if (quietReports) await waitFor(() => reads('reports') > 0, 'the quiet reports read');
	await settle();
	const overview = doc.querySelector('#clm-overview-content');
	const more = doc.querySelector('#clm-more-content');
	/** The rows of an Overview section by its heading's id: [title, line], or null when it is not there. */
	const rowsOf = (headingId) => {
		const section = doc.getElementById(headingId)?.closest('section');
		return section ? [...section.querySelectorAll('.clm-row')].map((row) => [
			row.querySelector('.clm-row-title').textContent,
			row.querySelector('.clm-row-line')?.textContent ?? '',
		]) : null;
	};
	const tapRefresh = async () => {
		// Not to be tapped while the page still reads something else, such as the schedule.
		await waitFor(() => !refreshButton.disabled, 'the refresh button');
		refreshButton.click();
	};
	return {
		dom,
		doc,
		all,
		requests,
		reads,
		overview,
		more,
		indexedDb: database,
		close,
		title: () => doc.querySelector('#clm-participant-title').textContent,
		/** A tapped alert, as the service worker hands it to the page that is open. */
		fromWorker: (type) => {
			assert.ok(workerListeners.length > 0, 'the page listens to its service worker');
			for (const listener of workerListeners) listener({ data: { type } });
		},
		/** A tapped alert, as the page's address where the browser opened it from. */
		hashTo: (to) => {
			window.location.hash = to;
			windowListeners.get('hashchange')();
		},
		announced: () => doc.querySelector('#clm-app-announcer').textContent,
		notices: doc.querySelector('#clm-notices-content'),
		said: () => `${doc.querySelector('#clm-app-message').textContent} ${doc.querySelector('#clm-app-toast-text').textContent}`,
		control: (name) => overview.querySelector(`[data-clm-overview-control="${name}"]`),
		toDo: () => rowsOf('clm-to-do-title'),
		/** The notices at the top of the Overview, as [what it is, title]. */
		top: () => [...overview.querySelectorAll('.clm-top-notices > .clm-top-notice')].map((card) => [
			card.querySelector('.clm-top-notice-kind').textContent,
			card.querySelector('.clm-top-notice-title').textContent,
		]),
		comingUp: () => rowsOf('clm-coming-up-title'),
		dialog: () => doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]'),
		marks: () => database.records('clm-participant-web-v1', 'state').get('overview-marks'),
		show: (view) => doc.querySelector(`#clm-connected-panel [data-clm-view="${view}"]`).click(),
		row: (target) => more.querySelector(`[data-clm-more-target="${target}"]`),
		/** More's rows as "label" or "label: status", under each group's title. */
		moreRows: () => Object.fromEntries([...more.querySelectorAll('.clm-more-group')].map((group) => [
			group.querySelector('h2').textContent,
			[...group.querySelectorAll('.clm-more-item')].map((row) => {
				const status = row.querySelector('.clm-more-status')?.textContent ?? '';
				return row.querySelector('.clm-more-item-label').textContent + (status ? `: ${status}` : '');
			}),
		])),
		async open(target) {
			doc.querySelector('#clm-more-nav').click();
			more.querySelector(`[data-clm-more-target="${target}"]`).click();
			await settle();
		},
		tapRefresh,
		async refresh() {
			const before = reads('assignments');
			const reports = reads('reports');
			await tapRefresh();
			await waitFor(() => reads('assignments') > before && idle(), 'the refresh to end');
			if (!doc.querySelector('#clm-report-content').hidden) return;
			await waitFor(() => reads('reports') > reports, 'the quiet reports read');
			await settle();
		},
	};
}

/** What the page opened last is signing or reading. An answer that a test holds back is not in it. */
let work;

/** Waits until the page has drawn every answer that it was given. */
async function settle() {
	await work.ended();
}

function buttonNamed(root, text) {
	return [...root.querySelectorAll('button')].find((button) => button.textContent === text) ?? null;
}

function closeDialog(app) {
	buttonNamed(app.dialog(), 'Close').click();
	assert.equal(app.dialog(), null);
}

test('the header has the next part, or says that nothing is coming up', async (t) => {
	const app = await openApp(t, { answers: { schedule: scheduleFixture } });
	assert.equal(app.overview.children[0].className, 'clm-hero');
	assert.match(app.overview.children[0].textContent, /^Your next partNothing coming up/);
	assert.equal(app.toDo(), null, 'nothing waits, so there is no To do');
	assert.equal(app.comingUp(), null);
	buttonNamed(app.overview, 'See the full schedule').click();
	assert.equal(app.title(), 'Schedule');
	await settle();

	app.show('overview');
	app.all.assignments = assignmentsAnswer({ items: [part('meeting:1', '2030-01-10', 'Bible Reading'), part('meeting:2', '2030-01-17', 'Prayer')] });
	await app.refresh();
	const hero = app.overview.children[0];
	assert.equal(hero.querySelector('.clm-hero-title').textContent, 'Bible Reading');
	assert.match(hero.textContent, /tomorrow/);
	assert.ok(hero.textContent.includes('Student'));
	assert.deepEqual(app.comingUp().map(([title]) => title), ['Prayer'], 'the next part is not in the list again');
});

test('the new notices stand under the header, the pinned ones first, and To do has the report still to be sent', async (t) => {
	const app = await openApp(t, {
		answers: {
			reports: reportsNotSent(),
			messages: board(
				notice('notice-1', 'Accounts'),
				notice('notice-2', 'A letter'),
				notice('notice-3', 'Cleaning day', { isPinned: true }),
				notice('notice-4', 'Assembly')
			),
		},
	});
	assert.deepEqual([...app.overview.children].slice(0, 2).map((node) => node.className), ['clm-hero', 'clm-top-notices']);
	assert.deepEqual(app.top(), [
		['New notice \u00B7 Pinned', 'Cleaning day'],
		['New notice', 'Accounts'],
		['New notice', 'A letter'],
	]);
	assert.deepEqual([...app.overview.querySelectorAll('.clm-top-notice-snippet')].map((node) => node.textContent), ['Accounts was read.', 'A letter was read.'], 'their first words');
	assert.match(app.overview.querySelector('.clm-top-notice-text').textContent, /^From Sam Secretary .+Cleaning day was read\.$/, 'and all of the pinned one');
	assert.deepEqual(app.toDo(), [['October report', 'Not sent yet']]);
	const row = app.control('report');
	assert.equal(row.getAttribute('aria-label'), 'October report: Your report for October 2026 has not been sent yet.');
	// The rest are on the Notice board.
	app.control('notices-all').click();
	assert.equal(app.title(), 'Notice board');
	assert.equal(app.doc.querySelectorAll('#clm-notices-content .clm-message-card').length, 4);

	app.show('overview');
	app.control('report').click();
	assert.equal(app.title(), 'Field service');
	assert.equal(app.doc.activeElement.id, 'clm-participant-title');
});

test('the report row can be hidden until next month, and is remembered on this device', async (t) => {
	const app = await openApp(t, { answers: { reports: reportsNotSent(), messages: board(notice('notice-1', 'Accounts')) } });
	const hide = app.control('report-hide');
	assert.equal(hide.textContent, 'Hide until next month');
	assert.equal(hide.getAttribute('aria-label'), 'Hide until next month: October report');
	hide.focus();
	hide.click();
	assert.equal(app.toDo(), null);
	assert.equal(app.doc.activeElement.id, 'clm-participant-title', 'the focus is not lost with the button');
	await app.refresh();
	assert.equal(app.toDo(), null);
	assert.deepEqual(app.top(), [['New notice', 'Accounts']]);
	assert.deepEqual(app.marks(), { deviceId: 'new-device', openedNotices: [], reportHiddenFor: '2030-01', missingReportsHiddenFor: '', reportDueFor: '2026-10' });
	await app.close();

	const nextMonth = await openApp(t, {
		indexedDb: app.indexedDb,
		answers: {
			reports: reportsNotSent(),
			assignments: assignmentsAnswer({ today: '2030-02-01', weekStart: '2030-01-28', weekEnd: '2030-02-03' }),
		},
	});
	assert.deepEqual(nextMonth.toDo(), [['October report', 'Not sent yet']], 'the month it was hidden for has ended');
});

test('a notice opens where it stands, is gone from the Overview the next time, and is remembered while it shows', async (t) => {
	const messages = board(notice('notice-1', 'Accounts', { audienceType: 'group', audienceGroupId: 4, audienceLabel: 'Group 3' }), notice('notice-2', 'A letter'));
	const app = await openApp(t, { answers: { messages } });
	assert.equal(app.control('notices-all'), null, 'every notice is here already');
	const button = () => app.control('notice-notice-1');
	const text = () => button().closest('.clm-top-notice').querySelector('.clm-top-notice-text')?.textContent ?? null;
	assert.equal(button().getAttribute('aria-expanded'), 'false');
	assert.equal(button().getAttribute('aria-label'), 'New notice, Accounts, Accounts was read.');
	assert.equal(text(), null);
	button().click();
	assert.equal(app.dialog(), null, 'nothing opens over the page');
	assert.equal(button().getAttribute('aria-expanded'), 'true');
	assert.match(text(), /^From Sam Secretary \u00B7 Sent .+ \u00B7 Shown until .+ \u00B7 For: Group 3Accounts was read\.$/);
	assert.deepEqual(app.top(), [['Notice', 'Accounts'], ['New notice', 'A letter']], 'it keeps its place while it is read');
	assert.equal(app.doc.activeElement, button(), 'and it has the focus, though Safari gives a tapped button none');
	await app.refresh();
	assert.equal(button().getAttribute('aria-expanded'), 'true', 'a refresh does not close it');
	button().click();
	assert.equal(text(), null);
	assert.deepEqual(app.top(), [['Notice', 'Accounts'], ['New notice', 'A letter']]);

	app.show('more');
	app.show('overview');
	assert.deepEqual(app.top(), [['New notice', 'A letter']]);
	assert.ok(app.control('notices-all'), 'the way to the one that has left');
	await waitFor(() => app.marks() !== undefined, 'the mark to be saved');
	await app.close();

	// The app opened again on the same phone.
	const again = await openApp(t, { indexedDb: app.indexedDb, answers: { messages } });
	assert.deepEqual(again.top(), [['New notice', 'A letter']]);
	await again.open('notices');
	assert.deepEqual(
		[...again.doc.querySelectorAll('#clm-notices-content .clm-message-title')].map((node) => node.textContent),
		['Accounts', 'A letter']
	);
	// The mark goes with the notice.
	again.all.messages = board(notice('notice-2', 'A letter'));
	await again.refresh();
	assert.deepEqual(again.marks().openedNotices, []);
	await again.close();

	// Another connection starts without them.
	again.indexedDb.records('clm-participant-web-v1', 'state').set('overview-marks', { deviceId: 'new-device', openedNotices: ['notice-2'], reportHiddenFor: '' });
	again.indexedDb.records('clm-participant-web-v1', 'state').set('connection', await connectedRecord('other-device'));
	const other = await openApp(t, { indexedDb: again.indexedDb, deviceId: 'other-device', answers: { messages } });
	assert.deepEqual(other.top(), [['New notice', 'Accounts'], ['New notice', 'A letter']]);
});

test('a pinned notice stays at the top of the Overview until it is unpinned, and a person\'s own is never new', async (t) => {
	const letter = notice('notice-2', 'A letter', { isPinned: true });
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Accounts', { mine: true }), letter) } });
	assert.deepEqual(app.top(), [['New notice \u00B7 Pinned', 'A letter']]);
	app.show('more');
	app.show('overview');
	assert.deepEqual(app.top(), [['Pinned notice', 'A letter']]);
	app.control('notice-notice-2').click();
	assert.equal(app.overview.querySelector('.clm-top-notice-snippet'), null, 'read already: its title is enough');
	app.all.messages = board(notice('notice-1', 'Accounts', { mine: true }), { ...letter, isPinned: false });
	await app.refresh();
	assert.deepEqual(app.top(), [], 'and nothing is left of the section');
	assert.equal(app.overview.querySelector('.clm-top-notices'), null);
});

test('nothing moves away while a notice is read: not a pinned one read before, nor one that newer ones would push out', async (t) => {
	const badges = notice('notice-1', 'Convention badges', { isPinned: true });
	const app = await openApp(t, { answers: { messages: board(badges) } });
	const titles = () => app.top().map(([, title]) => title);
	app.all.messages = board(badges, notice('notice-2', 'Two'), notice('notice-3', 'Three'));
	app.show('more');
	app.show('overview');
	await app.refresh();
	assert.deepEqual(titles(), ['Two', 'Three', 'Convention badges']);
	app.control('notice-notice-1').click();
	assert.deepEqual(titles(), ['Two', 'Three', 'Convention badges'], 'read again where it stands');
	app.control('notice-notice-1').click();
	app.control('notice-notice-3').click();
	app.all.messages = board(badges, notice('notice-5', 'Five'), notice('notice-4', 'Four'), notice('notice-2', 'Two'), notice('notice-3', 'Three'));
	await app.refresh();
	assert.deepEqual(titles(), ['Five', 'Three', 'Convention badges'], 'the open one stays, and so does the pinned one');
	assert.equal(app.control('notice-notice-3').getAttribute('aria-expanded'), 'true');
	app.control('notice-notice-3').click();
	assert.deepEqual(titles(), ['Five', 'Four', 'Convention badges'], 'and makes room once it is closed');
});

test('the pinned notice stands open on every visit, with its files, and a tap closes it for that visit', async (t) => {
	const badges = (over = {}) => notice('notice-1', 'Convention badges', {
		isPinned: true, body: 'Take yours home.', attachments: [{ id: 'file-1', fileName: 'Badge.pdf', mimeType: 'application/pdf', byteSize: 24576 }], ...over,
	});
	const app = await openApp(t, { answers: { messages: board(badges(), notice('notice-2', 'Accounts')) } });
	const button = () => app.control('notice-notice-1');
	const card = () => button().closest('.clm-top-notice');
	const state = () => [app.top()[0][0], button().getAttribute('aria-expanded'), card().className.includes('--new')];
	assert.deepEqual(state(), ['New notice \u00B7 Pinned', 'true', true]);
	assert.match(card().textContent, /From Sam Secretary .+PDF document \(24 KB\)OpenTake yours home\.$/, 'the document before the text');
	assert.ok(card().querySelector('button[aria-label="Open PDF document"]'));
	await waitFor(() => app.marks()?.openedNotices.length === 1, 'it to be read by being shown');
	assert.deepEqual(app.marks().openedNotices.map(([id]) => id), ['notice-1']);
	await app.refresh();
	assert.deepEqual(state(), ['New notice \u00B7 Pinned', 'true', true], 'still the one that was new when the person came');

	button().click();
	assert.deepEqual(state(), ['Pinned notice', 'false', false]);
	assert.equal(card().textContent.includes('Take yours home.'), false);
	await app.refresh();
	assert.deepEqual(state(), ['Pinned notice', 'false', false], 'closed for this visit');
	button().click();
	assert.deepEqual(state(), ['Pinned notice', 'true', false]);
	button().click();
	app.show('more');
	app.show('overview');
	assert.deepEqual(app.top(), [['New notice', 'Accounts'], ['Pinned notice', 'Convention badges']]);
	assert.equal(button().getAttribute('aria-expanded'), 'true', 'open again on the next visit');

	// Corrected while it is closed: new, and open again.
	button().click();
	app.all.messages = board(badges({ body: 'Leave it at the hall.' }), notice('notice-2', 'Accounts'));
	await app.refresh();
	assert.deepEqual(state(), ['New notice \u00B7 Pinned', 'true', true]);
	assert.match(card().textContent, /Leave it at the hall\./);
});

test('a pinned notice is not read while the person is on another page', async (t) => {
	const app = await openApp(t, { answers: { messages: board() } });
	app.show('more');
	app.all.messages = board(notice('notice-1', 'Convention badges', { isPinned: true }));
	await app.refresh();
	assert.deepEqual(app.marks()?.openedNotices ?? [], []);
	app.show('overview');
	assert.deepEqual(app.top(), [['New notice \u00B7 Pinned', 'Convention badges']]);
	assert.equal(app.control('notice-notice-1').getAttribute('aria-expanded'), 'true');
	await waitFor(() => app.marks()?.openedNotices.length === 1, 'it to be read');
	app.show('more');
	app.show('overview');
	assert.deepEqual(app.top(), [['Pinned notice', 'Convention badges']]);
});

/** Hides the page of [app] and brings it back after [minutes]. */
function awayFor(t, app, minutes) {
	const now = Date.now;
	t.after(() => { Date.now = now; });
	const turns = (visibility) => {
		Object.defineProperty(app.doc, 'visibilityState', { configurable: true, get: () => visibility });
		app.doc.dispatchEvent(new app.dom.window.Event('visibilitychange'));
	};
	turns('hidden');
	Date.now = () => now() + minutes * 60_000;
	turns('visible');
	Date.now = now;
}

test('back in the app after half an hour or more, the pinned notice stands open again', async (t) => {
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Convention badges', { isPinned: true }), notice('notice-2', 'Accounts')) } });
	const open = (id) => app.control(`notice-${id}`).getAttribute('aria-expanded');
	app.control('notice-notice-1').click();
	app.control('notice-notice-2').click();
	awayFor(t, app, 29);
	assert.deepEqual([open('notice-1'), open('notice-2')], ['false', 'true'], 'a short look at another app changes nothing');
	awayFor(t, app, 30);
	assert.deepEqual(app.top(), [['Pinned notice', 'Convention badges']]);
	assert.equal(open('notice-1'), 'true');
	// On another page there is nothing to draw, and the Overview is as on any visit.
	app.control('notice-notice-1').click();
	app.show('more');
	awayFor(t, app, 60);
	assert.equal(app.title(), 'More');
	app.show('overview');
	assert.equal(open('notice-1'), 'true');
});

for (const hash of ['#inbox', '#report', '#messages']) {
	test(`the app opened from an alert (${hash}) has not shown the pinned notice yet`, async (t) => {
		const app = await openApp(t, { hash, answers: { messages: board(notice('notice-1', 'Convention badges', { isPinned: true })) } });
		assert.notEqual(app.title(), 'Overview');
		assert.deepEqual(app.marks()?.openedNotices ?? [], []);
		app.show('overview');
		assert.deepEqual(app.top(), [['New notice \u00B7 Pinned', 'Convention badges']]);
		await waitFor(() => app.marks()?.openedNotices.length === 1, 'it to be read');
	});
}

test('an alert tapped while the Overview is open goes to the Notice board with the pinned notice still new', async (t) => {
	const app = await openApp(t, { notifications: true, answers: { messages: board() } });
	app.all.messages = board(notice('notice-1', 'Convention badges', { isPinned: true }));
	app.fromWorker('clm-open-messages');
	await waitFor(() => app.title() === 'Notice board', 'the board');
	await settle();
	assert.deepEqual(app.marks()?.openedNotices ?? [], []);
	app.show('overview');
	assert.deepEqual(app.top(), [['New notice \u00B7 Pinned', 'Convention badges']]);
});

test('a refresh that is refused on another page does not make a pinned notice new again', async (t) => {
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Convention badges', { isPinned: true })) } });
	await waitFor(() => app.marks()?.openedNotices.length === 1, 'it to be read');
	app.show('more');
	const good = app.all.assignments;
	app.all.assignments = () => new Response('<html>Too many requests</html>', { status: 429, headers: { 'Content-Type': 'text/html' } });
	await app.tapRefresh();
	await waitFor(() => app.title() === 'Overview' && !app.doc.querySelector('#clm-refresh').disabled, 'the refresh to fail');
	app.all.assignments = good;
	await app.refresh();
	assert.deepEqual(app.top(), [['Pinned notice', 'Convention badges']]);
});

test('a pinned notice for the elders stays closed until it is tapped', async (t) => {
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Elders\u2019 meeting', { isPinned: true, audienceType: 'elders', audienceLabel: 'Elders', body: 'A private matter.' })) } });
	const button = () => app.control('notice-notice-1');
	assert.deepEqual([app.top()[0][0], button().getAttribute('aria-expanded')], ['New notice \u00B7 Pinned', 'false']);
	assert.equal(app.overview.textContent.includes('private'), false);
	button().click();
	assert.deepEqual([app.top()[0][0], button().getAttribute('aria-expanded')], ['Pinned notice', 'true']);
	app.show('more');
	app.show('overview');
	assert.deepEqual([app.top()[0][0], button().getAttribute('aria-expanded')], ['Pinned notice', 'false']);
});

test('a closed notice for the elders says no word of its text, and its files open from the Overview', async (t) => {
	const app = await openApp(t, {
		answers: { messages: board(notice('notice-1', 'Elders\u2019 meeting', {
			audienceType: 'elders', audienceLabel: 'Elders', body: 'A private matter.',
			attachments: [{ id: 'file-1', fileName: 'Agenda.pdf', mimeType: 'application/pdf', byteSize: 24576 }],
		})) },
	});
	const card = () => app.overview.querySelector('.clm-top-notice');
	assert.equal(card().querySelector('.clm-top-notice-snippet').textContent, 'Elders');
	assert.equal(app.overview.textContent.includes('private'), false);
	assert.equal(app.control('notice-notice-1').getAttribute('aria-label').includes('private'), false);
	app.control('notice-notice-1').click();
	assert.ok(card().textContent.includes('A private matter.'));
	assert.ok(card().textContent.includes('PDF document (24 KB)'));
	assert.ok(buttonNamed(card(), 'Open'));
});

test('a notice that is only a title and a document reads well everywhere, also from the saved copy', async (t) => {
	const { message } = fixture('mobile-notice-board-v1.json').documentOnly;
	const letters = (over = {}) => ({ ...message, mine: false, createdAt: '2029-12-20 09:00:00', expiresAt: '2100-01-01 09:00:00', ...over });
	const pinned = letters({ id: 'notice-4', title: 'Letters', isPinned: true, attachments: ['Letter.pdf', 'Map.pdf', 'List.pdf'].map((fileName, index) => ({ ...message.attachments[0], id: `letter-${index}`, fileName })) });
	const app = await openApp(t, { answers: { messages: board(pinned, letters()) } });
	const nobodyWrote = (root) => assert.equal(root.textContent.includes('See the attached file'), false);
	const paragraphs = (root) => [...root.querySelectorAll('p')].map((node) => node.textContent);

	// Closed it is called by its file; open, the file is there to open and nothing stands for a text.
	const closed = app.control('notice-notice-3');
	assert.equal(closed.querySelector('.clm-top-notice-snippet').textContent, 'PDF document');
	assert.equal(closed.getAttribute('aria-label'), 'New notice, Announcements for January, PDF document');
	const open = app.control('notice-notice-4').closest('.clm-top-notice');
	assert.deepEqual([...open.querySelectorAll('.clm-notice-attachment-row button')].map((button) => button.getAttribute('aria-label')), ['Open PDF document 1', 'Open PDF document 2', 'Open PDF document 3']);
	assert.equal(open.querySelector('.clm-notice-detail-body'), null);
	assert.equal(open.querySelector('.clm-top-notice-text').lastElementChild.className, 'clm-notice-attachments');
	nobodyWrote(app.overview);

	await app.open('notices');
	const cards = () => [...app.notices.querySelectorAll('.clm-message-card')];
	assert.deepEqual(cards().map((card) => card.querySelector('.clm-message-body').textContent), ['3 PDF documents', 'PDF document']);
	buttonNamed(cards()[1], 'Open notice and files').click();
	assert.ok(app.dialog().querySelector('button[aria-label="Open PDF document"]'));
	assert.equal(app.dialog().querySelector('.clm-notice-detail-body'), null);
	assert.equal(paragraphs(app.dialog()).filter((words) => words === '').length, 1, 'only the line for what goes wrong');
	nobodyWrote(app.dialog());
	closeDialog(app);

	// With a text too, the file comes first.
	app.all.messages = board(letters({ body: 'Read it by Sunday.', noText: undefined }));
	await app.refresh();
	buttonNamed(cards()[0], 'Open notice and files').click();
	const files = app.dialog().querySelector('.clm-notice-attachments');
	assert.match(files.previousElementSibling.textContent, /^From Sam Secretary/);
	assert.equal(files.nextElementSibling.textContent, 'Read it by Sunday.');
	closeDialog(app);
	app.all.messages = board(letters());
	await app.refresh();
	await app.close();

	const offline = await openApp(t, { loads: false, indexedDb: app.indexedDb, answers: offlineAnswers });
	await offline.open('notices');
	assert.equal(offline.notices.querySelector('.clm-message-body').textContent, 'PDF document');
	nobodyWrote(offline.doc.body);
});

/** The files of the pinned notice that are saved on the device. */
const savedFiles = (app) => [...app.indexedDb.records('clm-participant-offline-v1', 'snapshots').keys()].filter((key) => key.startsWith('pinned-file:'));
const hallPicture = 'hall picture';
const picture = (id = 'picture-1', over = {}) => ({ id, fileName: 'Hall.jpg', mimeType: 'image/jpeg', byteSize: hallPicture.length, width: 1240, height: 1560, ...over });
const pictureAnswer = () => new Response(hallPicture, { headers: { 'Content-Type': 'image/jpeg' } });
const pinnedNotice = (over = {}) => notice('notice-1', 'Hall cleaning', { isPinned: true, attachments: [picture()], ...over });
const PICTURE = 'messages/notice-1/attachments/picture-1';

test('the picture of the pinned notice is read before the page is drawn, and the next start and the saved copy have it here', async (t) => {
	let arrive = null;
	const assignments = new Promise((resolve) => { arrive = resolve; });
	const answers = {
		messages: board(pinnedNotice(), notice('notice-2', 'Accounts', { attachments: [picture('picture-2')] })),
		[PICTURE]: pictureAnswer,
	};
	const opening = openApp(t, { answers: { ...answers, assignments: () => assignments, [PICTURE]: () => {
		// Only now: it was asked for while the page still waits for the rest.
		arrive(assignmentsAnswer());
		return pictureAnswer();
	} } });
	const app = await opening;
	await waitFor(() => savedFiles(app).length === 1, 'the picture to be saved');
	assert.deepEqual(savedFiles(app), [`pinned-file:${PICTURE}`]);
	assert.equal(app.reads(PICTURE), 1);
	assert.equal(app.requests.some((request) => request.route.includes('picture-2')), false, 'only the pinned notice\'s');
	const record = app.indexedDb.records('clm-participant-offline-v1', 'snapshots').get(`pinned-file:${PICTURE}`);
	assert.equal(Buffer.from(record.envelope.ciphertext, 'base64url').includes(hallPicture), false, 'encrypted');
	await app.close();

	const again = await openApp(t, { indexedDb: app.indexedDb, answers });
	assert.equal(again.reads(PICTURE), 0, 'the same file is not read again');
	assert.deepEqual(savedFiles(again), [`pinned-file:${PICTURE}`]);
	await again.close();

	// Without a connection it is there to open, and nothing says that it is not.
	const offline = await openApp(t, { loads: false, indexedDb: app.indexedDb, answers: offlineAnswers });
	const shared = [];
	navigator.canShare = () => true;
	navigator.share = async ({ files }) => { shared.push(await files[0].text()); };
	const card = offline.control('notice-notice-1').closest('.clm-top-notice');
	assert.equal(card.textContent.includes('not saved'), false);
	buttonNamed(card, 'Open').click();
	await waitFor(() => shared.length === 1, 'the share sheet');
	assert.deepEqual(shared, [hallPicture]);
	assert.equal(offline.requests.some((request) => request.route.includes('attachments')), false);
});

test('the saved picture goes as soon as its notice is not pinned any more, has another file, is for the elders or is gone', async (t) => {
	const changes = {
		unpinned: [pinnedNotice({ isPinned: false })],
		'another file': [pinnedNotice({ attachments: [picture('picture-9')] })],
		'for the elders': [pinnedNotice({ audienceType: 'elders' })],
		'turned off, ended or not for this person any more': [],
		'another one pinned': [pinnedNotice({ isPinned: false }), notice('notice-2', 'Accounts', { isPinned: true })],
	};
	const app = await openApp(t, { answers: { [PICTURE]: pictureAnswer, 'messages/notice-1/attachments/picture-9': () => json({}, 404) } });
	for (const [what, notices] of Object.entries(changes)) {
		app.all.messages = board(pinnedNotice());
		await app.refresh();
		// A file still in memory is not read again, so it is saved here as the next start would.
		await app.close();
		const next = await openApp(t, { indexedDb: app.indexedDb, answers: { messages: board(pinnedNotice()), [PICTURE]: pictureAnswer, 'messages/notice-1/attachments/picture-9': () => json({}, 404) } });
		await waitFor(() => savedFiles(next).length === 1, `the picture to be saved before: ${what}`);
		next.all.messages = board(...notices);
		await next.refresh();
		await waitFor(() => savedFiles(next).length === 0, `the picture to go: ${what}`);
		Object.assign(app, next);
	}
});

test('a notice that ended takes its picture from the saved copy', async (t) => {
	const app = await openApp(t, { answers: { messages: board(pinnedNotice()), [PICTURE]: pictureAnswer } });
	await waitFor(() => savedFiles(app).length === 1, 'the picture to be saved');
	await app.close();
	t.mock.timers.enable({ apis: ['Date'], now: Date.now() });
	const ended = await openApp(t, { answers: { messages: board(pinnedNotice({ expiresAt: new Date(Date.now() + 86400000).toISOString().slice(0, 19).replace('T', ' ') })), [PICTURE]: pictureAnswer }, indexedDb: app.indexedDb });
	await settle();
	await ended.close();
	t.mock.timers.setTime(Date.now() + 2 * 86400000);
	const offline = await openApp(t, { loads: false, indexedDb: app.indexedDb, answers: offlineAnswers });
	await waitFor(() => savedFiles(offline).length === 0, 'the picture to go');
	assert.equal(offline.top().length, 0);
});

test('the saved picture goes with the saved copy, with the connection, and is never kept where none is', async (t) => {
	const answers = { messages: board(pinnedNotice()), [PICTURE]: pictureAnswer };
	const without = await openApp(t, { keepCopy: false, answers });
	await settle();
	assert.equal(without.reads(PICTURE), 1);
	assert.deepEqual(savedFiles(without), []);
	await without.close();

	// WordPress revoked the connection.
	const app = await openApp(t, { answers });
	await waitFor(() => savedFiles(app).length === 1, 'the picture to be saved');
	app.all.assignments = () => json({ code: 'clm_device_revoked', message: 'Revoked.' }, 403);
	await app.tapRefresh();
	await waitFor(() => savedFiles(app).length === 0, 'the picture to go');
	await app.close();

	// Somebody else's connection on the same device cannot use one that was left behind.
	const first = await openApp(t, { answers });
	await waitFor(() => savedFiles(first).length === 1, 'the picture to be saved');
	const left = first.indexedDb.records('clm-participant-offline-v1', 'snapshots').get(`pinned-file:${PICTURE}`);
	await first.close();
	for (const record of [left, { ...left, deviceId: 'other-device' }, { ...left, deviceId: 'other-device', envelope: { iv: 'x' } }]) {
		const database = createIndexedDb(await connectedRecord('other-device'));
		database.records('clm-participant-offline-v1', 'snapshots').set(`pinned-file:${PICTURE}`, record);
		const other = await openApp(t, { indexedDb: database, deviceId: 'other-device', answers });
		await settle();
		assert.equal(other.reads(PICTURE), 1, 'it is read from WordPress');
		await other.close();
	}
});

/** Settings' "Clear saved copy", asked and answered. */
async function clearSavedCopy(app) {
	await app.open('settings');
	await waitFor(() => app.doc.querySelector('[data-clm-clear-saved-copy]') !== null, 'the button');
	app.doc.querySelector('[data-clm-clear-saved-copy]').click();
	await waitFor(() => app.dialog() !== null, 'the question');
	buttonNamed(app.dialog(), 'Clear saved copy').click();
	await waitFor(() => app.said().includes('Saved copy erased.'), 'the copy to be erased');
}

test('a picture that is still on its way when the copy is cleared or the connection ends is not saved after it', async (t) => {
	for (const ends of ['cleared', 'revoked']) {
		let arrive = null;
		const file = new Promise((resolve) => { arrive = resolve; });
		const app = await openApp(t, { answers: { messages: board(pinnedNotice()), [PICTURE]: () => file } });
		await waitFor(() => app.reads(PICTURE) === 1, 'the picture to be asked for');
		if (ends === 'cleared') {
			await clearSavedCopy(app);
		} else {
			for (const route of ['me', 'assignments', 'token/refresh']) app.all[route] = authFailed;
			await app.tapRefresh();
			await waitFor(() => app.doc.querySelector('#clm-connected-panel').hidden, 'the connection to end');
		}
		await settle();
		arrive(pictureAnswer());
		await settle();
		assert.deepEqual(savedFiles(app), [], ends);
		await app.close();
	}
});

test('a picture that is in memory already is saved again once its copy was cleared', async (t) => {
	const app = await openApp(t, { answers: { messages: board(pinnedNotice()), [PICTURE]: pictureAnswer } });
	await waitFor(() => savedFiles(app).length === 1, 'the picture to be saved');
	await clearSavedCopy(app);
	assert.deepEqual(savedFiles(app), []);
	await app.refresh();
	await waitFor(() => savedFiles(app).length === 1, 'the picture to be saved again');
	assert.equal(app.reads(PICTURE), 1, 'without asking WordPress for it again');
});

test('a saved picture keeps up with the rest of the saved copy, and a too old one is not offered', async (t) => {
	const answers = { messages: board(pinnedNotice()), [PICTURE]: pictureAnswer };
	const app = await openApp(t, { answers });
	await waitFor(() => savedFiles(app).length === 1, 'the picture to be saved');
	await app.close();
	const records = app.indexedDb.records('clm-participant-offline-v1', 'snapshots');
	const key = `pinned-file:${PICTURE}`;
	const day = 86400000;
	records.set(key, { ...records.get(key), savedAt: Date.now() - 29 * day });
	const online = await openApp(t, { indexedDb: app.indexedDb, answers });
	await waitFor(() => Date.now() - records.get(key).savedAt < day, 'its new date');
	assert.equal(online.reads(PICTURE), 0);
	await online.close();

	records.set(key, { ...records.get(key), savedAt: Date.now() - 31 * day });
	const offline = await openApp(t, { loads: false, indexedDb: app.indexedDb, answers: offlineAnswers });
	const card = offline.control('notice-notice-1').closest('.clm-top-notice');
	assert.match(card.textContent, /Files are not saved on this device/);
	assert.equal(buttonNamed(card, 'Open'), null);
	assert.deepEqual(savedFiles(offline), []);
});

test('a file opened on the Overview belongs to its open notice: another one leaves it alone, and closing it ends it', async (t) => {
	const pdf = '%PDF-1.4 plan';
	let arrive = null;
	let asked = 0;
	let refuses = true;
	const shared = [];
	const app = await openApp(t, {
		answers: {
			messages: board(
				notice('notice-1', 'Accounts', { attachments: [{ id: 'file-1', fileName: 'Letter.pdf', mimeType: 'application/pdf', byteSize: pdf.length }] }),
				notice('notice-2', 'A letter')
			),
			'messages/notice-1/attachments/file-1': () => {
				asked += 1;
				return new Promise((resolve) => { arrive = () => resolve(new Response(pdf, { headers: { 'Content-Type': 'application/pdf' } })); });
			},
		},
	});
	navigator.canShare = () => true;
	navigator.share = async ({ files }) => {
		if (refuses) throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
		shared.push(await files[0].text());
	};
	const card = () => app.control('notice-notice-1').closest('.clm-top-notice');
	const file = () => card().querySelector('.clm-notice-attachment-btn');
	app.control('notice-notice-1').click();
	const open = file();
	open.click();
	await waitFor(() => arrive !== null, 'the file to be asked for');
	app.control('notice-notice-2').click();
	assert.equal(file(), open, 'another notice opened meanwhile leaves the button where it is');
	arrive();
	await waitFor(() => open.textContent === 'Tap to open', 'the file');
	assert.match(app.said(), /Tap to open/);
	refuses = false;
	open.click();
	await waitFor(() => shared.length === 1, 'the share sheet');
	assert.deepEqual([shared, asked], [[pdf], 1], 'and it is not downloaded again');

	// Closed while its file loads: nothing opens, and nothing says "Tap to open" without a button.
	arrive = null;
	file().click();
	await waitFor(() => arrive !== null, 'the file to be asked for again');
	app.control('notice-notice-1').click();
	arrive();
	await waitFor(() => open.textContent === 'Open', 'the end of the download');
	assert.deepEqual([shared.length, asked, file()], [1, 2, null]);
	assert.equal(app.said().includes('Tap to open'), false);
	await app.close();
});

test('an open notice shows its picture, which is read once: closed and opened again, and to open it, it is here already', async (t) => {
	const images = [];
	const shared = [];
	let asked = 0;
	const app = await openApp(t, {
		answers: {
			messages: board(notice('notice-1', 'Cleaning', { attachments: [{ id: 'file-1', fileName: 'Screenshot_1.jpg', mimeType: 'image/jpeg', byteSize: 3 }] })),
			'messages/notice-1/attachments/file-1': () => {
				asked += 1;
				return new Response('jpg', { headers: { 'Content-Type': 'image/jpeg' } });
			},
		},
	});
	const { document } = app.dom.window;
	const make = document.createElement.bind(document);
	document.createElement = (tag) => {
		const node = make(tag);
		if (tag === 'img') images.push(node);
		return node;
	};
	navigator.canShare = () => true;
	navigator.share = async ({ files }) => { shared.push([files[0].name, await files[0].text()]); };
	const card = () => app.control('notice-notice-1').closest('.clm-top-notice');
	const shows = async (count) => {
		await waitFor(() => images.length === count, 'the picture');
		images.at(-1).onload();
		await waitFor(() => card().querySelector('.clm-notice-preview img') === images.at(-1), 'the picture on the page');
	};

	assert.equal(asked, 0, 'a closed notice reads nothing');
	app.control('notice-notice-1').click();
	await shows(1);
	assert.equal(card().textContent.includes('Screenshot'), false, 'nowhere its name');
	const open = card().querySelector('.clm-notice-attachment-btn');
	assert.equal(open.getAttribute('aria-label'), 'Open Picture');
	open.click();
	await waitFor(() => shared.length === 1, 'the share sheet');
	assert.deepEqual(shared, [['Screenshot_1.jpg', 'jpg']]);

	app.control('notice-notice-1').click();
	assert.equal(card().querySelector('.clm-notice-preview'), null);
	app.control('notice-notice-1').click();
	await shows(2);
	assert.equal(asked, 1);
	await app.close();
});

test('a picture that finds out that the device was disconnected ends the connection on the page, without a tap', async (t) => {
	const app = await openApp(t, {
		answers: {
			messages: board(notice('notice-1', 'Cleaning', { attachments: [{ id: 'file-1', fileName: 'One.jpg', mimeType: 'image/jpeg', byteSize: 3 }] })),
			'messages/notice-1/attachments/file-1': authFailed,
			'token/refresh': authFailed,
		},
	});
	app.control('notice-notice-1').click();
	await waitFor(() => app.doc.querySelector('#clm-connection-recovery').hidden === false, 'the Reset panel');
	await waitFor(() => app.control('notice-notice-1') === null, 'the Overview to go');
	assert.equal(app.doc.querySelector('#clm-connected-panel').hidden, true);
	await app.close();
});

test('a notice opened on the Notice board is not new on the Overview, and disconnecting forgets it all', async (t) => {
	const app = await openApp(t, {
		answers: { messages: board(notice('notice-1', 'Accounts', { body: 'A long letter. '.repeat(40) })), 'session/revoke': {}, session: {} },
	});
	await app.open('notices');
	const open = buttonNamed(app.doc.querySelector('#clm-notices-content'), 'Read the whole notice');
	open.focus();
	open.click();
	closeDialog(app);
	assert.equal(app.doc.activeElement, open);
	app.show('overview');
	assert.deepEqual(app.top(), []);
	await waitFor(() => app.marks()?.openedNotices.some(([id]) => id === 'notice-1'), 'the mark to be saved');

	app.doc.querySelector('#clm-disconnect').click();
	buttonNamed(app.dialog(), 'Disconnect').click();
	await waitFor(() => app.doc.querySelector('#clm-connected-panel').hidden, 'the disconnect');
	assert.equal(app.marks(), undefined);
});

test('the reports are read once, after the inbox, without a word when they fail, and not over the Service view', async (t) => {
	let reports = () => json({ code: 'clm_internal', message: 'No.' }, 500);
	const app = await openApp(t, { answers: { reports: () => reports() } });
	const routes = app.requests.map((request) => request.route);
	assert.ok(routes.indexOf('reports') > routes.indexOf('inbox'));
	assert.equal(app.reads('reports'), 1);
	assert.equal(app.toDo(), null, 'not known, so nothing is said about it');
	assert.equal(app.said().includes('report'), false);

	reports = reportsNotSent;
	await app.refresh();
	assert.deepEqual(app.toDo(), [['October report', 'Not sent yet']]);

	// Sent on the Service view, or read there: the row follows it.
	reports = () => reportsFixture;
	app.show('report');
	await waitFor(() => app.reads('reports') === 3, 'the Service view\'s own read');
	await settle();
	app.show('overview');
	assert.deepEqual(app.toDo(), [['October report', 'Anele Moyo, not sent yet']]);
	app.show('report');
	await waitFor(() => app.reads('reports') === 4, 'the Service view read again');
	const before = app.reads('assignments');
	await app.tapRefresh();
	await waitFor(() => app.reads('assignments') > before, 'the refresh');
	await settle();
	assert.ok(app.reads('reports') <= 5, 'the refresh of the Service view reads them once, not twice');
});

test('"See schedule" opens the part\'s week with its row marked and focused', async (t) => {
	const items = [part('meeting:assignment-reading', '2030-01-10', 'Bible Reading'), part('service:service-gone', '2030-01-12', 'Cart group', { type: 'service', role: 'cart_group' })];
	const app = await openApp(t, { answers: { assignments: assignmentsAnswer({ items }), schedule: scheduleFixture } });
	const button = app.control('see-schedule');
	assert.match(button.getAttribute('aria-label'), /^See schedule: Bible Reading, /);
	button.click();
	const marked = () => app.doc.querySelector('#clm-schedule-content [data-clm-schedule-anchor].clm-schedule-highlight');
	await waitFor(() => marked() !== null, 'the row to be marked');
	assert.equal(app.title(), 'Schedule');
	assert.ok(marked().dataset.clmScheduleAnchor.split(' ').includes('meeting:assignment-reading'));
	assert.equal(app.doc.activeElement, marked());
	assert.equal(app.reads('schedule'), 1, 'one read');
	// It goes when another page opens.
	app.show('overview');
	assert.equal(marked(), null);

	// Moved to the next week since the Overview was read.
	const [week] = structuredClone(scheduleFixture.weeks);
	app.all.schedule = {
		...scheduleFixture,
		weeks: [{ ...week, weekDate: 'JANUARY 17', nominalMeetingDate: '2030-01-17', meetingDate: '2030-01-17', weekendDate: '2030-01-20', sundayDate: '2030-01-20' }],
	};
	app.control('see-schedule').click();
	await waitFor(() => marked() !== null, 'the row in its new week');
	assert.ok(marked().dataset.clmScheduleAnchor.split(' ').includes('meeting:assignment-reading'));

	// And one that is not on the schedule any more.
	app.show('overview');
	app.control('row-part:service:service-gone').click();
	const inDialog = buttonNamed(app.dialog(), 'See schedule');
	inDialog.click();
	await waitFor(() => app.doc.querySelector('.clm-schedule-missing') !== null, 'the note that it is gone');
	assert.equal(app.dialog(), null);
	assert.equal(app.title(), 'Schedule');
	assert.equal(app.doc.activeElement.textContent, 'That assignment is no longer on the schedule. It may have changed since the Overview loaded.');
	assert.equal(marked(), null);
});

test('"See schedule" of a talk whose weekend meeting is cancelled opens at the card that says so', async (t) => {
	const own = part('talk:talk-fixture-1:chairman', '2030-01-13', 'A Hope for the Future', { type: 'public_talk', role: 'chairman', roleLabel: 'Chairman', status: 'cancelled' });
	const [week] = structuredClone(scheduleFixture.weeks);
	const app = await openApp(t, { answers: {
		assignments: assignmentsAnswer({ items: [own] }),
		schedule: { ...scheduleFixture, publicTalks: [], weeks: [{ ...week, weekendCancelled: true }] },
	} });
	app.control(`row-part:${own.id}`).click();
	buttonNamed(app.dialog(), 'See schedule').click();
	const marked = () => app.doc.querySelector('#clm-schedule-content .clm-schedule-highlight');
	await waitFor(() => marked() !== null, 'the cancelled weekend');
	assert.match(marked().textContent, /Sunday meeting.*Meeting cancelled/s);
	assert.equal(app.doc.querySelector('.clm-schedule-missing'), null);
});

test('the Overview moves on when the app comes back on a later day', async (t) => {
	const day = (days) => new Date(Date.now() + days * 86_400_000).toISOString().slice(0, 10);
	const today = day(0);
	const monday = day(-((new Date(`${today}T00:00:00Z`).getUTCDay() + 6) % 7));
	const weekEnd = new Date(Date.parse(`${monday}T00:00:00Z`) + 6 * 86_400_000).toISOString().slice(0, 10);
	const bucket = (date) => (date === today ? 'today' : date <= weekEnd ? 'thisWeek' : 'upcoming');
	const items = [part('meeting:1', day(0), 'Prayer', { bucket: 'today' }), part('meeting:2', day(2), 'Bible Reading', { bucket: bucket(day(2)) })];
	const app = await openApp(t, {
		answers: { assignments: assignmentsAnswer({ items, today, weekStart: monday, weekEnd, timezone: 'UTC', from: day(-7), to: day(100) }) },
	});
	const hero = () => app.overview.children[0].textContent;
	assert.match(hero(), /Prayer.*, today/);
	const back = () => app.doc.dispatchEvent(new app.dom.window.Event('visibilitychange'));
	const before = app.overview.children[0];
	back();
	assert.equal(app.overview.children[0], before, 'the same day: nothing is drawn again');

	const now = Date.now;
	t.after(() => { Date.now = now; });
	Date.now = () => now() + 86_400_000;
	const reads = app.requests.length;
	back();
	assert.match(hero(), /Bible Reading.*, tomorrow/);
	assert.equal(app.comingUp(), null, 'yesterday\'s part is not coming up');
	assert.equal(app.requests.length, reads, 'nothing is asked of WordPress');
});

test('More has the rows that are this person\'s, with what is known about them, and names nobody', async (t) => {
	const app = await openApp(t);
	app.show('more');
	assert.deepEqual(app.moreRows(), {
		Congregation: ['Notice board: None up now'],
		'For you': ['Emergency info: Your family'],
		'This app': ['Reminders: Off', 'Text size: Default', 'Settings'],
	});
	await app.close();

	const pioneer = { ...pioneerFixture.overview, today: '2026-12-13' };
	const everything = await openApp(t, {
		me: { canManageShepherding: true, pioneerHours: true, personalTerritories: true, maintenance: true },
		answers: {
			'my-territories': fixture('mobile-personal-territories-v1.json').list,
			assignments: assignmentsAnswer({
				today: '2026-10-14', weekStart: '2026-10-12', weekEnd: '2026-10-18', from: '2026-10-01', to: '2027-01-31',
				selfService: { awayDates: true, publicTalkOutlines: { enabled: true, approved: true } },
			}),
			messages: board(notice('notice-1', 'Accounts'), notice('notice-2', 'A letter')),
			'hall-duties': hallPlan,
			'pioneer-hours': pioneer,
		},
	});
	everything.show('more');
	await waitFor(() => everything.reads('pioneer-hours') === 1, 'the pioneer hours');
	await settle();
	const december = pioneer.months.find((month) => month.month === 12);
	assert.deepEqual(everything.moreRows(), {
		Congregation: ['Notice board: 2 up now', 'Hall cleaning: Group 1', 'Maintenance', 'Shepherding'],
		'For you': ['Away dates', 'Talk outlines', `Pioneer hours: ${Math.floor((december.minutes + december.creditMinutes) / 60)} of 50`, 'Emergency info: Your family'],
		'This app': ['Reminders: Off', 'Text size: Default', 'Settings'],
	});
	assert.equal(everything.row('hall-cleaning').getAttribute('aria-label'), 'Hall cleaning, Group 1');
	for (const name of ['Thandi', 'Sam Secretary', 'Dora', 'Carl']) assert.equal(everything.more.textContent.includes(name), false, name);
});

/** Whether [groups] (heading to row titles) has only headings and rows of the contract, in its order. */
function assertMoreOrder(groups) {
	const known = moreOrder.groups.map(({ title }) => title);
	const titles = Object.keys(groups);
	assert.deepEqual(titles, known.filter((title) => titles.includes(title)));
	for (const { title, rows } of moreOrder.groups) {
		if (titles.includes(title)) assert.deepEqual(groups[title], rows.filter((row) => groups[title].includes(row)), title);
	}
}

test('More has the same headings in the same order for everyone, and no Reports row for a group overseer', async (t) => {
	const people = {
		publisher: [{}, ['Notice board', 'Emergency info', 'Reminders', 'Text size', 'Settings']],
		'group overseer': [
			{ groupLeader: groupLeaderFixture.meLeader.groupLeader },
			['Notice board', 'Emergency info', 'Reminders', 'Text size', 'Settings'],
		],
		elder: [
			{ canManageShepherding: true, canViewAttendance: true, canEditAttendance: true, publicWitnessing: true, maintenance: true },
			['Attendance', 'Public witnessing', 'Notice board', 'Maintenance', 'Shepherding', 'Emergency info', 'Reminders', 'Text size', 'Settings'],
		],
	};
	for (const [who, [me, rows]] of Object.entries(people)) {
		const app = await openApp(t, { me });
		app.show('more');
		const groups = Object.fromEntries(Object.entries(app.moreRows()).map(([title, found]) => [title, found.map((row) => row.split(':')[0])]));
		assert.deepEqual(Object.values(groups).flat(), rows, who);
		assertMoreOrder(groups);
		await app.close();
	}
});

test('More says nothing about what WordPress did not answer', async (t) => {
	const failed = () => json({ code: 'clm_internal', message: 'No.' }, 500);
	const app = await openApp(t, { me: { pioneerHours: true }, answers: { messages: failed, 'hall-duties': failed, 'pioneer-hours': failed } });
	app.show('more');
	await waitFor(() => app.reads('pioneer-hours') === 1, 'the pioneer hours');
	await settle();
	assert.deepEqual(app.moreRows()['For you'], ['Pioneer hours', 'Emergency info: Your family']);
	assert.deepEqual(app.moreRows().Congregation, ['Notice board']);
	assert.equal(app.said().includes('No.'), false);
	// No longer a pioneer since the app was opened: the row goes.
	app.all['pioneer-hours'] = () => json({ code: 'pioneer_hours_forbidden', message: 'Only for pioneers.' }, 403);
	app.show('overview');
	app.show('more');
	await waitFor(() => app.row('pioneer-hours') === null, 'the row to go');
});

test('Reminders is On only once WordPress and this browser both say so', async (t) => {
	const status = (subscribed) => ({ vapidPublicKey: 'V'.repeat(87), subscribed, notifyMessages: true, notifyAssignments: true, notifyInbox: true, notifyReports: true });
	const reminders = (app) => app.moreRows()['This app'][0];
	let answer = () => json({ code: 'clm_internal', message: 'No.' }, 500);
	const app = await openApp(t, { notifications: true, answers: { 'web-push/subscription': () => answer() } });
	app.show('more');
	assert.equal(reminders(app), 'Reminders', 'allowed on this phone, but nobody has said yet that they come');
	for (const [subscribed, text] of [[true, 'Reminders: On'], [false, 'Reminders: Off']]) {
		answer = () => status(subscribed);
		await app.open('reminders');
		app.show('more');
		assert.equal(reminders(app), text);
	}
});

test('More asks for itself whether the reminders are on, also in the week after they were turned off', async (t) => {
	const status = (subscribed) => ({ vapidPublicKey: 'V'.repeat(87), subscribed, notifyMessages: true, notifyAssignments: true, notifyInbox: true, notifyReports: true });
	const reminders = (app) => app.moreRows()['This app'][0];
	const asked = (app) => app.reads('web-push/subscription');
	let answer = () => status(false);
	// Turning them off rests the card for 7 days: a start in that time does not ask.
	const app = await openApp(t, { notifications: true, storage: { [NOTIFICATION_OFFER_DISMISSED_KEY]: String(Date.now()) }, answers: { 'web-push/subscription': () => answer() } });
	assert.equal(asked(app), 0);
	app.show('more');
	assert.equal(reminders(app), 'Reminders', 'not known yet');
	await waitFor(() => reminders(app) === 'Reminders: Off', 'the answer');
	assert.equal(asked(app), 1, 'and Settings was never opened');

	app.show('overview');
	answer = () => status(true);
	app.show('more');
	await waitFor(() => reminders(app) === 'Reminders: On', 'the new answer');

	// What was known stays when there is no answer.
	app.show('overview');
	answer = () => json({ code: 'clm_internal', message: 'No.' }, 500);
	app.show('more');
	await waitFor(() => asked(app) === 3, 'the third question');
	await settle();
	assert.equal(reminders(app), 'Reminders: On');
});

test('More takes the private pages away when its question finds that this device was disconnected', async (t) => {
	const app = await openApp(t, {
		notifications: true,
		storage: { [NOTIFICATION_OFFER_DISMISSED_KEY]: String(Date.now()) },
		answers: { 'web-push/subscription': authFailed, 'token/refresh': authFailed },
	});
	assert.notEqual(app.overview.children.length, 0);
	app.show('more');
	await waitFor(() => app.overview.children.length === 0, 'the private pages to go');
	await settle();
	assert.equal(app.doc.querySelector('#clm-connected-panel').hidden, true);
	assert.equal(app.reads('web-push/subscription') <= 2, true, 'it is not asked again and again');
});

test('Reminders and Text size open Settings at their own card, and Pioneer hours its page', async (t) => {
	const app = await openApp(t, { me: { pioneerHours: true }, answers: { 'pioneer-hours': pioneerFixture.overview, reports: reportsFixture } });
	const back = app.doc.querySelector('#clm-participant-back');
	for (const [target, heading] of [['reminders', 'Notifications'], ['text-size', 'Text size']]) {
		await app.open(target);
		assert.equal(app.title(), 'Settings');
		assert.equal(app.doc.activeElement.textContent, heading);
		assert.equal(back.hidden, false);
	}
	app.doc.querySelector('[data-clm-text-scale="large"]').click();
	back.click();
	assert.equal(app.title(), 'More');
	assert.ok(app.moreRows()['This app'].includes('Text size: Large'));

	await app.open('pioneer-hours');
	assert.equal(app.doc.querySelector('#clm-report-content').hidden, false);
	assert.ok(app.doc.querySelector('[data-clm-own-section-open="pioneer-hours"]'));
	assert.equal(back.hidden, false);
	back.click();
	assert.equal(app.title(), 'More');
});

test('the Notice board says when the notices could not be loaded, and Try again reads them alone', async (t) => {
	let answer = () => json({ code: 'clm_internal', message: 'No.' }, 500);
	const app = await openApp(t, { answers: { messages: () => answer() } });
	const page = app.doc.querySelector('#clm-notices-content');
	assert.deepEqual(app.top(), []);
	await app.open('notices');
	assert.ok(page.textContent.includes('Notices could not be loaded'));
	assert.equal(page.textContent.includes('No notices are showing.'), false, 'not known is not "none"');
	const others = app.reads('assignments');
	answer = () => board(notice('notice-1', 'Accounts'));
	page.querySelector('[data-clm-retry="1"]').click();
	await waitFor(() => page.querySelector('.clm-message-card') !== null, 'the notices');
	assert.equal(app.reads('assignments'), others);
	assert.equal(app.doc.activeElement.id, 'clm-participant-title');
	assert.deepEqual(app.top(), [['New notice', 'Accounts']], 'and they are on the Overview');

	// Refresh stays on the board; without notices it says so. A failed one keeps those already there.
	answer = () => board();
	await app.refresh();
	assert.equal(app.title(), 'Notice board');
	assert.equal(page.textContent, 'No notices are showing.');
	answer = () => board(notice('notice-2', 'A letter'));
	await app.refresh();
	answer = () => json({ code: 'clm_internal', message: 'No.' }, 500);
	await app.refresh();
	assert.ok(page.textContent.includes('A letter'));
});

test('hall cleaning is planned on its own page, which goes with the right to plan', async (t) => {
	let plan = hallPlan;
	const saved = [];
	const app = await openApp(t, {
		answers: {
			assignments: assignmentsAnswer({ today: '2026-10-14', weekStart: '2026-10-12', weekEnd: '2026-10-18', from: '2026-10-01', to: '2027-01-31' }),
			'hall-duties': ({ method, body }) => {
				if (method === 'GET') return plan;
				saved.push(body);
				plan = { ...hallPlan, weeks: hallPlan.weeks.map((week, index) => (index === 0 ? { ...week, cleaning: { groupId: 2, shared: false, label: 'Group 2', congregationId: null } } : week)) };
				return plan;
			},
		},
	});
	assert.equal(app.comingUp()[0][0], 'Hall cleaning', 'this person\'s own group cleans this week');
	assert.equal(app.overview.querySelector('select'), null, 'the plan is not on the Overview');
	await app.open('hall-cleaning');
	const page = app.doc.querySelector('#clm-hall-cleaning-content');
	assert.equal(app.title(), 'Hall cleaning');
	const [cleaning] = page.querySelectorAll('.clm-hall-plan-select');
	cleaning.value = [...cleaning.options].find((option) => option.textContent === 'Group 2').value;
	buttonNamed(page, 'Save hall cleaning plan').click();
	await waitFor(() => app.said().includes('Saved 1 week of the hall cleaning plan.'), 'the plan to be saved');
	assert.deepEqual(saved, [{ weeks: [{ weekStart: '2026-10-12', cleaning: 2, gardening: { congregationId: 1 } }] }]);
	assert.equal(app.title(), 'Hall cleaning', 'the page stays');
	assert.equal(app.comingUp(), null, 'and the Overview follows');
	app.show('more');
	assert.ok(app.moreRows().Congregation.includes('Hall cleaning: Group 2'));

	plan = { ...plan, canEdit: false };
	await app.open('hall-cleaning');
	await app.refresh();
	assert.equal(app.title(), 'More');
	assert.equal(app.row('hall-cleaning'), null);
	assert.equal(page.children.length, 0);
});

test('the talk outlines have their own page, whose ticks a refresh leaves alone until they are sent', async (t) => {
	let fail = true;
	const sent = [];
	const app = await openApp(t, {
		answers: {
			assignments: assignmentsAnswer({ selfService: { publicTalkOutlines: { enabled: true, approved: true } } }),
			'my-public-talk-outlines': ({ method, body }) => {
				if (method === 'POST') {
					sent.push(body);
					return {};
				}
				if (fail) return json({ code: 'clm_internal', message: 'No.' }, 503);
				return {
					outlines: [{ id: 'out-1', number: 1, title: 'How Well Do You Know God?', active: true }, { id: 'out-2', number: 2, title: 'Will You Be a Survivor?', active: true }],
					selected: ['out-1'],
					pending: null,
				};
			},
		},
	});
	await app.open('outlines');
	const page = app.doc.querySelector('#clm-outlines-content');
	assert.equal(app.title(), 'Talk outlines');
	await waitFor(() => page.textContent.includes('Outlines could not be loaded'), 'the refusal');
	fail = false;
	page.querySelector('[data-clm-retry="1"]').click();
	const ticks = () => [...page.querySelectorAll('input[data-outline-id]')].map((box) => box.checked);
	await waitFor(() => ticks().length === 2, 'the outlines');
	assert.deepEqual(ticks(), [true, false]);
	page.querySelector('input[data-outline-id="out-2"]').click();
	await app.refresh();
	assert.deepEqual(ticks(), [true, true], 'not sent yet, so it is kept');
	buttonNamed(page, 'Send to the overseer').click();
	await waitFor(() => app.said().includes('Sent. The overseer will accept or reject it.'), 'the list to be sent');
	assert.deepEqual(sent, [{ outlineIds: ['out-1', 'out-2'] }]);
	await app.refresh();
	await waitFor(() => ticks()[1] === false, 'the list as WordPress has it now');
});

test('the bell opens the Inbox and says how much is new', async (t) => {
	const inbox = fixture('mobile-inbox-v1.json').inbox;
	const app = await openApp(t, { answers: { inbox } });
	const bell = app.doc.querySelector('#clm-inbox-btn');
	assert.equal(bell.closest('nav'), null);
	assert.equal(app.doc.querySelector('#clm-inbox-badge').textContent, String(inbox.unreadCount));
	assert.ok(bell.getAttribute('aria-label').startsWith('Inbox'));
	assert.ok(bell.getAttribute('aria-label').includes(String(inbox.unreadCount)));
	bell.click();
	assert.equal(app.title(), 'Inbox');
	assert.equal(bell.getAttribute('aria-current'), 'page');
	assert.equal(app.doc.querySelectorAll('#clm-connected-panel [aria-current="page"]').length, 1);
});

/* What a review of the new Overview and More found. */

const failed = () => json({ code: 'clm_internal', message: 'No.' }, 500);
const noNetwork = () => {
	throw new TypeError('Failed to fetch');
};

/** Holds the answers of a route until the test lets them go. */
function heldAnswers(answer) {
	const waiting = [];
	return {
		answer: (request) => new Promise((resolve) => waiting.push(() => resolve(typeof answer === 'function' ? answer(request) : answer))),
		waiting: () => waiting.length,
		release: () => waiting.splice(0).forEach((go) => go()),
	};
}

/** Ruth's report for the month before the fixture's today, due and not sent yet. */
function decemberReport({ sent = false } = {}) {
	const reports = reportsNotSent();
	reports.people[0].reports = [
		{ ...reports.people[0].reports[0], year: 2029, month: 12, due: true, dueFrom: '2030-01-01', report: sent ? structuredClone(reportsFixture.people[0].reports[0].report) : null },
	];
	return reports;
}

test('Coming up starts with five rows and every part of the person\'s own this week, before "See all"', async (t) => {
	const items = [
		part('meeting:next', '2030-01-10', 'Next Part'),
		...['A', 'B', 'C', 'D'].map((name) => part(`meeting:${name}`, '2030-01-11', name)),
		...['E', 'F', 'G'].map((name) => part(`meeting:${name}`, '2030-01-13', name)),
		part('meeting:H', '2030-01-17', 'H'),
		part('meeting:I', '2030-01-24', 'I'),
	];
	const app = await openApp(t, { answers: { assignments: assignmentsAnswer({ items }) } });
	const titles = () => app.comingUp().map(([title]) => title);
	assert.deepEqual(titles(), ['A', 'B', 'C', 'D', 'E', 'F', 'G'], 'two more than five: F and G are his on Sunday');
	const all = app.control('coming-up-all');
	assert.equal(all.textContent, 'See all');
	all.click();
	assert.deepEqual(titles(), ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I']);
	assert.equal(app.control('coming-up-all').textContent, 'Show less');

	// Nothing is left out: no "See all", though there are more than five rows.
	app.control('coming-up-all').click();
	app.all.assignments = assignmentsAnswer({ items: items.slice(0, 8) });
	await app.refresh();
	assert.equal(titles().length, 7);
	assert.equal(app.control('coming-up-all'), null);
});

test('the page shows the header, the first rows and "See all" by the cases the Android app has too', async (t) => {
	const contract = fixture('mobile-overview-coming-up-v1.json');
	const kinds = { part: 'part', talk: 'talk', hallDuty: 'hallDuty', fieldServiceMeeting: 'meeting', witnessingShift: 'witnessing', specialEvent: 'event', groupVisit: 'groupVisit', shepherdingVisit: 'visit' };
	const app = await openApp(t);
	for (const each of contract.cases.filter(({ page }) => page === 'publisher')) {
		app.all.assignments = {
			...contract.answer,
			...each.replace,
			overview: { ...contract.answer.overview, items: each.items.map((name) => contract.items[name]) },
		};
		app.all['hall-duties'] = { ...contract.hallDuties, ownGroupId: each.ownGroupId };
		await app.refresh();
		const hero = app.overview.querySelector('.clm-hero');
		const { header, rows, seeAll, nextPart } = each.expected;
		assert.equal(hero.querySelector('.clm-hero-title').textContent, header.title ?? contract.items[each.items.find((name) => contract.items[name].id === nextPart)].title, each.name);
		assert.ok(hero.textContent.startsWith(header.eyebrow), each.name);
		if (nextPart === null) assert.equal(hero.textContent, `${header.eyebrow}${header.title}${header.line}`, each.name);
		if (header.details !== undefined) {
			// The first line is the day.
			assert.deepEqual([...hero.querySelectorAll('.clm-hero-line')].slice(1).map((line) => line.textContent), [header.details].filter(Boolean), each.name);
		}
		const first = rows.filter((row) => row.first);
		const shown = [...app.overview.querySelectorAll('#clm-coming-up-title')].flatMap((node) => [...node.closest('section').querySelectorAll('.clm-row')]);
		assert.deepEqual(shown.map((row) => row.dataset.clmOverviewControl), first.map(({ kind, id }) => `row-${kinds[kind]}:${id}`), each.name);
		first.forEach(({ title, line }, index) => {
			// A page without a connection to offer hospitality with is the saved copy, not this one.
			// "{09:30}" is that time as the app writes it.
			if (line !== undefined && each.canOffer) assert.deepEqual(app.comingUp()[index], [title, line.replace(/\{(\d\d:\d\d)\}/g, (_, time) => siteTimeText(time))], each.name);
		});
		assert.equal(app.control('coming-up-all') !== null, seeAll, each.name);
	}
});

test('without a part, the header has the hall cleaning of the person\'s group instead of "Nothing is assigned to you"', async (t) => {
	const app = await openApp(t, {
		answers: {
			assignments: assignmentsAnswer({ today: '2026-10-14', weekStart: '2026-10-12', weekEnd: '2026-10-18', from: '2026-10-01', to: '2027-01-31' }),
			'hall-duties': hallPlan,
		},
	});
	const hero = app.overview.querySelector('.clm-hero');
	assert.equal(hero.textContent, 'Coming up for youHall cleaningYour group, this week');
	assert.equal(hero.querySelector('button'), null, 'the schedule does not have it, and it is no part to be replaced in');
	assert.deepEqual(app.comingUp(), [['Hall cleaning', 'Your group, this week']], 'its row stays');
});

test('a corrected notice is new again, and one that was only pinned is not', async (t) => {
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Accounts')) } });
	const openIt = () => {
		app.control('notice-notice-1').click();
		app.show('more');
		app.show('overview');
	};
	openIt();
	assert.deepEqual(app.top(), []);
	app.all.messages = board(notice('notice-1', 'Accounts', { isPinned: true, updatedAt: '2029-12-21 09:00:00' }));
	await app.refresh();
	assert.deepEqual(app.top(), [['Pinned notice', 'Accounts']], 'it says the same');
	app.all.messages = board(notice('notice-1', 'Accounts', { body: 'On Sunday, not Saturday.' }));
	await app.refresh();
	assert.deepEqual(app.top(), [['New notice', 'Accounts']]);
	openIt();
	await app.refresh();
	assert.deepEqual(app.top(), []);
	assert.deepEqual(app.marks().openedNotices.map(([id]) => id), ['notice-1']);
	assert.equal(JSON.stringify(app.marks()).includes('Sunday'), false, 'no word of the notice is kept');
});

test('"Mark as read" on the Notice board takes a short notice from the Overview, and long ones keep their own button', async (t) => {
	const messages = board(
		notice('notice-1', 'Accounts'),
		notice('notice-2', '', { body: 'No heading.' }),
		notice('notice-3', 'A letter', { body: 'A long letter. '.repeat(40) })
	);
	const app = await openApp(t, { answers: { messages } });
	await app.open('notices');
	const cards = () => [...app.notices.querySelectorAll('.clm-message-card')];
	const buttons = () => cards().map((card) => [...card.querySelectorAll('button')].map((button) => button.textContent));
	assert.deepEqual(buttons(), [['Mark as read'], ['Mark as read'], ['Read the whole notice']]);
	const [first, second] = cards();
	assert.deepEqual(
		[first, second].map((card) => card.querySelector('button').getAttribute('aria-label')),
		['Mark as read: Accounts', 'Mark as read: Notice from Sam Secretary'],
		'every button says which notice it is for'
	);
	first.querySelector('button').focus();
	first.querySelector('button').click();
	assert.deepEqual(buttons()[0], []);
	const read = () => cards().map((card) => card.querySelector('.clm-board-read')?.textContent ?? '');
	assert.deepEqual(read(), ['Read', '', ''], 'said on the notice itself, where the button was');
	assert.equal(first.lastElementChild.className, 'clm-board-read');
	assert.equal(app.doc.activeElement, first.querySelector('h2'), 'the notice it was for has the focus');
	assert.equal(app.announced(), 'Marked as read');
	assert.deepEqual(app.top().map(([, title]) => title).sort(), ['A letter', 'Notice from Sam Secretary']);

	// One without a title: its card has the focus.
	second.querySelector('button').click();
	assert.equal(app.doc.activeElement, second);
	await app.refresh();
	assert.deepEqual(buttons(), [[], [], ['Read the whole notice']]);
	assert.deepEqual(read(), ['Read', 'Read', '']);

	// One that is opened says it too, once, under its button.
	for (let times = 0; times < 2; times += 1) {
		buttonNamed(app.notices, 'Read the whole notice').click();
		closeDialog(app);
		assert.deepEqual([...cards()[2].querySelectorAll('.clm-board-read')].map((node) => node.textContent), ['Read']);
	}
	await app.refresh();
	assert.deepEqual(read(), ['Read', 'Read', 'Read']);
	assert.deepEqual(buttons(), [[], [], ['Read the whole notice']], 'and can be opened again');
	await app.close();

	// It is remembered, and works over the saved copy too.
	const offline = await openApp(t, {
		loads: false, indexedDb: app.indexedDb,
		answers: { me: noNetwork, assignments: noNetwork, messages: noNetwork, 'hall-duties': noNetwork },
	});
	assert.deepEqual(offline.top(), []);
	offline.indexedDb.records('clm-participant-web-v1', 'state').delete('overview-marks');
	await offline.close();
	const again = await openApp(t, {
		loads: false, indexedDb: app.indexedDb,
		answers: { me: noNetwork, assignments: noNetwork, messages: noNetwork, 'hall-duties': noNetwork },
	});
	await again.open('notices');
	again.notices.querySelector('.clm-message-card button').click();
	await waitFor(() => again.marks()?.openedNotices.length === 1, 'the mark to be saved');
	assert.equal(again.marks().openedNotices[0][0], 'notice-1');
});

test('after a refresh that failed, the Notice board offers Try again and keeps what was opened', async (t) => {
	const app = await openApp(t, { keepCopy: false, answers: { messages: board(notice('notice-1', 'Accounts'), notice('notice-2', 'A letter')) } });
	app.control('notice-notice-1').click();
	await waitFor(() => app.marks()?.openedNotices.length === 1, 'the mark to be saved');
	app.all.assignments = failed;
	await app.tapRefresh();
	await waitFor(() => app.overview.querySelector('[data-clm-overview-control="overview-retry"]') !== null, 'the refresh to fail');
	assert.equal(app.overview.textContent.includes('Accounts'), false, 'nothing private is left');
	await settle();
	await app.open('notices');
	assert.ok(app.notices.textContent.includes('Notices could not be loaded'));
	assert.equal(app.notices.textContent.includes('Loading notices'), false, 'nothing is on its way');

	const before = app.requests.length;
	app.notices.querySelector('[data-clm-retry="1"]').click();
	await waitFor(() => app.notices.querySelectorAll('.clm-message-card').length === 2, 'the notices');
	assert.deepEqual(app.requests.slice(before).map((request) => request.route), ['messages'], 'the notices alone');
	assert.equal(app.doc.activeElement.id, 'clm-participant-title');
	assert.equal(app.notices.querySelector('[data-clm-overview-control="notice-read-notice-1"]'), null, 'opened before');
	assert.equal(app.marks().openedNotices.length, 1);
	app.all.assignments = assignmentsAnswer();
	await app.refresh();
	app.show('overview');
	assert.deepEqual(app.top(), [['New notice', 'A letter']]);
});

test('notices that could not be refreshed say that they may be old, also those of the saved copy', async (t) => {
	const cards = (app) => app.notices.querySelectorAll('.clm-message-card').length;
	const says = (app) => app.notices.querySelector('.clm-load-error-card h2')?.textContent ?? '';
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Accounts')) } });
	await app.open('notices');
	assert.equal(says(app), '');
	app.all.messages = failed;
	await app.refresh();
	assert.equal(says(app), 'Notices could not be refreshed');
	assert.equal(cards(app), 1);
	app.all.messages = board(notice('notice-1', 'Accounts'), notice('notice-2', 'A letter'));
	app.notices.querySelector('[data-clm-retry="1"]').click();
	await waitFor(() => cards(app) === 2, 'the new notice');
	assert.equal(says(app), '');
	await app.refresh();
	await app.close();

	const { assignments, me } = app.all;
	const later = await openApp(t, {
		loads: false, indexedDb: app.indexedDb,
		answers: { me: noNetwork, assignments: noNetwork, messages: noNetwork, 'hall-duties': noNetwork },
	});
	await later.open('notices');
	assert.equal(says(later), '', 'over the saved copy the page says that it is offline');
	Object.assign(later.all, { me, assignments, messages: failed, 'hall-duties': failed });
	await later.refresh();
	assert.equal(cards(later), 2);
	assert.equal(says(later), 'Notices could not be refreshed');
});

test('a refresh that changes an open notice keeps the focus on it, and one that takes it away gives it to the title', async (t) => {
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Accounts')) } });
	const button = () => app.control('notice-notice-1');
	button().focus();
	button().click();
	app.all.messages = board(notice('notice-1', 'Accounts', { body: 'On Sunday, not Saturday.' }));
	await app.refresh();
	assert.ok(button().closest('.clm-top-notice').textContent.includes('On Sunday, not Saturday.'));
	assert.equal(app.doc.activeElement, button());
	app.all.messages = board();
	await app.refresh();
	assert.deepEqual(app.top(), []);
	assert.equal(app.doc.activeElement.id, 'clm-participant-title');
});

test('a report still due shows at once at the next start, and WordPress then confirms it or takes it away', async (t) => {
	const app = await openApp(t, { answers: { reports: decemberReport() } });
	assert.deepEqual(app.toDo(), [['December report', 'Not sent yet']]);
	await waitFor(() => app.marks()?.reportDueFor === '2029-12', 'the month to be remembered');
	assert.equal(JSON.stringify(app.marks()).includes('Ruth'), false, 'and nobody\'s name');
	await app.close();

	const reports = heldAnswers(decemberReport());
	const again = await openApp(t, { indexedDb: app.indexedDb, answers: { reports: reports.answer } });
	assert.equal(reports.waiting(), 1, 'WordPress has not answered yet');
	assert.deepEqual(again.toDo(), [['December report', 'Not sent yet']]);
	assert.equal(again.control('report-hide').getAttribute('aria-label'), 'Hide until next month: December report');
	reports.release();
	await settle();
	assert.deepEqual(again.toDo(), [['December report', 'Not sent yet']]);
	// Not known is not "sent": the row stays as it was.
	again.all.reports = failed;
	await again.refresh();
	assert.deepEqual(again.toDo(), [['December report', 'Not sent yet']]);
	await again.close();

	// Sent from another device meanwhile.
	const sent = heldAnswers(decemberReport({ sent: true }));
	const last = await openApp(t, { indexedDb: app.indexedDb, answers: { reports: sent.answer } });
	assert.deepEqual(last.toDo(), [['December report', 'Not sent yet']]);
	sent.release();
	await waitFor(() => last.toDo() === null, 'the row to go');
	await waitFor(() => last.marks().reportDueFor === '', 'and to be forgotten');
	await last.close();

	// A month WordPress asks for no longer.
	last.indexedDb.records('clm-participant-web-v1', 'state').set('overview-marks', { deviceId: 'new-device', openedNotices: [], reportHiddenFor: '', reportDueFor: '2029-11' });
	const old = await openApp(t, { indexedDb: app.indexedDb, answers: { reports: failed } });
	assert.equal(old.toDo(), null);
});

test('Pioneer hours opened from More reads no reports; "Back to my report" does', async (t) => {
	const app = await openApp(t, { ops: true, me: { pioneerHours: true }, answers: { 'pioneer-hours': pioneerFixture.overview, reports: reportsFixture } });
	const before = app.reads('reports');
	const report = app.doc.querySelector('#clm-report-content');
	await app.open('pioneer-hours');
	await waitFor(() => buttonNamed(report, 'Add hours') !== null, 'the hours');
	assert.equal(app.reads('reports'), before);
	assert.equal(app.said().includes('report'), false, app.said());
	assert.equal(app.doc.activeElement.id, 'clm-participant-title');
	buttonNamed(report, 'Back to my report').click();
	await waitFor(() => report.querySelector('.clm-report-card') !== null, 'the reports');
	assert.equal(app.reads('reports'), before + 1);
	assert.equal(app.doc.activeElement.dataset.clmOwnSection, 'pioneer-hours', 'the focus stays on its button while they come in');
	await app.close();

	// The saved copy has no Pioneer hours: back to More, and not to a Service page with nothing on it.
	const offline = await openApp(t, { ops: true, me: { pioneerHours: true }, answers: { 'pioneer-hours': pioneerFixture.overview, reports: reportsFixture } });
	await offline.open('pioneer-hours');
	Object.assign(offline.all, { me: noNetwork, assignments: noNetwork, messages: noNetwork, 'hall-duties': noNetwork });
	await offline.tapRefresh();
	await waitFor(() => offline.said().includes('Offline'), 'the saved copy');
	assert.equal(offline.title(), 'More');
	assert.equal(offline.row('pioneer-hours'), null);
});

test('reports that come in, or fail, behind a page or a dialog do not take the focus from it', async (t) => {
	const app = await openApp(t, { ops: true, me: { pioneerHours: true }, answers: { 'pioneer-hours': pioneerFixture.overview, reports: reportsFixture } });
	const report = app.doc.querySelector('#clm-report-content');
	app.show('report');
	await waitFor(() => report.querySelector('.clm-report-card') !== null, 'the reports');
	/** Pioneer hours opened from the Report view while its reports are still on their way. */
	const openHoursOver = async (reports) => {
		app.show('overview');
		app.all.reports = reports.answer;
		app.show('report');
		await waitFor(() => reports.waiting() === 1, 'the reports to be asked for');
		report.querySelector('[data-clm-own-section="pioneer-hours"]').click();
		await waitFor(() => buttonNamed(report, 'Add hours') !== null, 'the hours');
		return buttonNamed(report, 'Add hours');
	};
	const answered = heldAnswers(reportsFixture);
	const button = await openHoursOver(answered);
	button.focus();
	answered.release();
	await waitFor(() => app.said().includes('Report form ready.'), 'the reports to come in');
	assert.equal(app.doc.activeElement, button);

	const refused = heldAnswers(failed);
	(await openHoursOver(refused)).click();
	const date = app.dialog().querySelector('input[type="date"]');
	date.focus();
	refused.release();
	await waitFor(() => app.said().includes('The congregation server'), 'the reports to fail');
	assert.equal(app.doc.activeElement, date);
});

test('an answer about the reports from before one was sent does not take it back', async (t) => {
	const reports = heldAnswers(reportsNotSent());
	let read = () => reportsNotSent();
	const app = await openApp(t, { answers: { reports: (request) => (request.method === 'PUT' ? decemberReport({ sent: true }) : read(request)) } });
	const report = app.doc.querySelector('#clm-report-content');
	app.show('report');
	await waitFor(() => report.querySelector('form') !== null, 'the report form');
	app.show('overview');
	read = reports.answer;
	app.show('report');
	await waitFor(() => reports.waiting() === 1, 'the reports to be asked for again');
	// The form from before is still there, and he sends it.
	report.querySelector('form').dispatchEvent(new app.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => app.said().includes('sent.'), 'the report to be sent');
	reports.release();
	await settle();
	assert.equal(report.textContent.includes('Not sent yet.'), false);
	app.show('overview');
	assert.equal(app.toDo(), null);
});

test('the Hall cleaning page stays, with what was chosen on it, when its plan could not be refreshed', async (t) => {
	const app = await openApp(t, {
		answers: {
			assignments: assignmentsAnswer({ today: '2026-10-14', weekStart: '2026-10-12', weekEnd: '2026-10-18', from: '2026-10-01', to: '2027-01-31' }),
			'hall-duties': hallPlan,
		},
	});
	await app.open('hall-cleaning');
	const page = app.doc.querySelector('#clm-hall-cleaning-content');
	const cleaning = () => page.querySelector('.clm-hall-plan-select');
	const group2 = [...cleaning().options].find((option) => option.textContent === 'Group 2').value;
	cleaning().value = group2;
	for (const answer of [failed, () => json({ code: 'rate_limited', message: 'Wait.' }, 429), noNetwork]) {
		app.all['hall-duties'] = answer;
		await app.refresh();
		assert.equal(app.title(), 'Hall cleaning');
		assert.equal(cleaning().value, group2);
		assert.ok(app.said().includes('The hall cleaning plan could not be refreshed.'));
		assert.deepEqual(app.comingUp(), [['Hall cleaning', 'Your group, this week']], 'nor is it taken from the Overview');
	}
	// Read again: what is not saved yet stays, as the ticks on Talk outlines do.
	app.all['hall-duties'] = hallPlan;
	await app.refresh();
	assert.equal(app.said().trim(), '');
	assert.equal(cleaning().value, group2);
	// With nothing chosen, the plan is drawn as WordPress has it now.
	cleaning().value = '1';
	const [week, ...weeks] = structuredClone(hallPlan.weeks);
	app.all['hall-duties'] = { ...hallPlan, weeks: [{ ...week, cleaning: { groupId: 2, shared: false, label: 'Group 2', congregationId: null } }, ...weeks] };
	await app.refresh();
	assert.equal(cleaning().value, group2);
	// Refused: the plan is not this person's any more.
	app.all['hall-duties'] = () => json({ code: 'hall_duties_forbidden', message: 'No.' }, 403);
	await app.refresh();
	assert.equal(app.title(), 'More');
	assert.equal(app.row('hall-cleaning'), null);
	assert.equal(app.comingUp(), null);
});

test('a refresh keeps the choices on the Hall cleaning page and brings in what was changed elsewhere', async (t) => {
	const planned = (groupId) => ({ groupId, shared: false, label: `Group ${groupId}`, congregationId: null });
	const planWith = (changes) => ({ ...hallPlan, weeks: hallPlan.weeks.map((week) => ({ ...week, ...changes[week.weekStart] })) });
	const saved = [];
	let plan = hallPlan;
	const app = await openApp(t, {
		answers: {
			assignments: assignmentsAnswer({ today: '2026-10-14', weekStart: '2026-10-12', weekEnd: '2026-10-18', from: '2026-10-01', to: '2027-01-31' }),
			'hall-duties': ({ method, body }) => {
				if (method === 'PUT') saved.push(body);
				return plan;
			},
		},
	});
	await app.open('hall-cleaning');
	const page = app.doc.querySelector('#clm-hall-cleaning-content');
	/** Each week's cleaning and gardening. */
	const duties = () => {
		const values = [...page.querySelectorAll('.clm-hall-plan-select')].map((select) => select.value);
		return hallPlan.weeks.map((week, index) => values.slice(index * 2, index * 2 + 2));
	};
	const pattern = () => [...page.querySelectorAll('.clm-hall-fill-select')].map((select) => select.value);
	const select = (week, duty) => page.querySelectorAll('.clm-hall-plan-select')[week * 2 + duty];
	const before = duties();
	assert.deepEqual(before[0], ['1', 'c:1']);

	// Chosen here: this week's cleaning, and a pattern with a third turn.
	select(0, 0).value = '2';
	select(0, 0).focus();
	buttonNamed(page, 'Add a turn').click();
	const turns = [...page.querySelectorAll('.clm-hall-fill-select')];
	turns[0].value = '2026-11-02';
	turns.at(-1).value = '2';
	const chosenPattern = pattern();
	// Changed elsewhere: this week's gardening, and the cleaning of the last week.
	plan = planWith({ '2026-10-12': { gardening: planned(2) }, '2026-11-02': { cleaning: planned(1) } });
	await app.refresh();
	assert.deepEqual(duties(), [['2', '2'], before[1], before[2], ['1', before[3][1]]]);
	assert.deepEqual(pattern(), chosenPattern);
	assert.equal(app.doc.activeElement, select(0, 0), 'the list he was in keeps the focus');
	assert.equal(app.said().trim(), '', 'what he chose was changed nowhere else');
	buttonNamed(page, 'Save hall cleaning plan').click();
	await waitFor(() => app.said().includes('Saved 1 week of the hall cleaning plan.'), 'the plan to be saved');
	assert.deepEqual(saved, [{ weeks: [{ weekStart: '2026-10-12', cleaning: 2, gardening: 2 }] }]);

	// The duty chosen here was changed elsewhere too: the choice stays, and he is told, also later on.
	const clash = 'The plan was also changed elsewhere, and saving will keep what you chose.';
	select(1, 0).value = '1';
	const elsewhere = { '2026-10-19': { cleaning: planned(2) } };
	for (const changes of [elsewhere, elsewhere, { ...elsewhere, '2026-11-02': { cleaning: planned(2) } }]) {
		plan = planWith(changes);
		await app.refresh();
		assert.equal(select(1, 0).value, '1');
		assert.ok(app.said().includes(clash));
	}
	select(1, 0).value = '2';
	await app.refresh();
	assert.equal(app.said().includes(clash), false, 'nothing of the other change would be lost now');
	// Changed elsewhere to the same: there is nothing left to save.
	select(1, 0).value = '1';
	plan = planWith({ '2026-10-19': { cleaning: planned(1) } });
	await app.refresh();
	assert.equal(app.said().includes(clash), false);
	buttonNamed(page, 'Save hall cleaning plan').click();
	assert.ok(app.said().includes('Nothing has changed in the hall cleaning plan.'));
	assert.equal(saved.length, 1);
});

test('a refresh that draws the Hall cleaning page again leaves the focus on the button it was on', async (t) => {
	const planWith = (groupId) => ({ ...hallPlan, weeks: hallPlan.weeks.map((week, index) => (index === 3 ? { ...week, cleaning: { groupId, shared: false, label: `Group ${groupId}`, congregationId: null } } : week)) });
	let plan = hallPlan;
	const app = await openApp(t, {
		answers: {
			assignments: assignmentsAnswer({ today: '2026-10-14', weekStart: '2026-10-12', weekEnd: '2026-10-18', from: '2026-10-01', to: '2027-01-31' }),
			'hall-duties': () => plan,
		},
	});
	await app.open('hall-cleaning');
	const page = app.doc.querySelector('#clm-hall-cleaning-content');
	const names = [...page.querySelectorAll('button')].map((button) => button.textContent);
	assert.equal(names.length, 4);
	assert.ok(names.includes('Save hall cleaning plan'));
	page.querySelector('.clm-hall-plan-select').value = '2';
	for (const [index, name] of names.entries()) {
		const button = buttonNamed(page, name);
		button.focus();
		// Changed elsewhere, so the page is drawn again.
		plan = planWith(1 + (index % 2));
		await app.refresh();
		assert.notEqual(buttonNamed(page, name), button);
		assert.equal(app.doc.activeElement, buttonNamed(page, name), name);
		assert.equal(page.querySelector('.clm-hall-plan-select').value, '2');
	}
});

test('a plan asked for before a change was saved does not take the change back', async (t) => {
	let plan = hallPlan;
	const app = await openApp(t, {
		answers: {
			assignments: assignmentsAnswer({ today: '2026-10-14', weekStart: '2026-10-12', weekEnd: '2026-10-18', from: '2026-10-01', to: '2027-01-31' }),
			'hall-duties': hallPlan,
		},
	});
	await app.open('hall-cleaning');
	const page = app.doc.querySelector('#clm-hall-cleaning-content');
	const cleaning = () => page.querySelector('.clm-hall-plan-select');
	const older = heldAnswers(hallPlan);
	app.all['hall-duties'] = older.answer;
	await app.tapRefresh();
	await waitFor(() => older.waiting() === 1, 'the plan to be asked for');
	plan = { ...hallPlan, weeks: hallPlan.weeks.map((week, index) => (index === 0 ? { ...week, cleaning: { groupId: 2, shared: false, label: 'Group 2', congregationId: null } } : week)) };
	app.all['hall-duties'] = () => plan;
	cleaning().value = '2';
	buttonNamed(page, 'Save hall cleaning plan').click();
	await waitFor(() => app.said().includes('Saved 1 week'), 'the plan to be saved');
	older.release();
	await waitFor(() => !app.doc.querySelector('#clm-refresh').disabled, 'the refresh to end');
	await settle();
	assert.equal(cleaning().value, '2');
	assert.equal(app.comingUp(), null, 'nor does the group\u2019s old week come back to the Overview');
});

test('Settings says what this device keeps, with and without a saved copy', async (t) => {
	const app = await openApp(t);
	await app.open('settings');
	const card = [...app.doc.querySelectorAll('#clm-settings-content .clm-settings-card')]
		.find((node) => node.querySelector('h2')?.textContent === 'Privacy on this device');
	assert.deepEqual([...card.querySelectorAll('p')].slice(0, 2).map((node) => node.textContent), [
		'When enabled, an encrypted copy of your Overview, your notices with the files of the pinned one, the congregation schedule and downloaded territory maps is saved on this device.',
		'Either way, this device remembers which notices you opened, and whether your report was still due or its reminder is hidden, until you disconnect. Everything else stays in memory.',
	]);
});

test('a tapped notice alert opens the Notice board with the notices read again, without loading the page again', async (t) => {
	const app = await openApp(t, {
		notifications: true,
		answers: { messages: board(notice('notice-1', 'Accounts')), schedule: scheduleFixture, 'web-push/subscription': failed },
	});
	const titles = () => [...app.notices.querySelectorAll('.clm-message-title')].map((node) => node.textContent);
	app.show('schedule');
	await waitFor(() => app.reads('schedule') === 1, 'the schedule');
	await settle();
	app.all.messages = board(notice('notice-1', 'Accounts'), notice('notice-2', 'A letter'));
	const before = app.requests.length;
	app.fromWorker('clm-open-messages');
	await waitFor(() => app.title() === 'Notice board', 'the Notice board');
	assert.deepEqual(titles(), ['Accounts', 'A letter']);
	assert.deepEqual(app.requests.slice(before).map((request) => request.route), ['messages']);
	assert.equal(app.doc.activeElement.id, 'clm-participant-title');
	assert.equal(app.said().includes('Loading'), false);

	// With one category chosen on the board, a new one of another category shows all the same.
	app.all.messages = board(notice('notice-1', 'Accounts'), notice('notice-2', 'A letter', { category: 'letters' }));
	app.fromWorker('clm-open-messages');
	await waitFor(() => app.notices.querySelector('[data-clm-overview-control="notices-letters"]'), 'the categories');
	app.notices.querySelector('[data-clm-overview-control="notices-letters"]').click();
	assert.deepEqual(titles(), ['A letter']);
	app.all.messages = board(notice('notice-1', 'Accounts'), notice('notice-2', 'A letter', { category: 'letters' }), notice('notice-3', 'Assembly'));
	app.fromWorker('clm-open-messages');
	await waitFor(() => titles().length > 1, 'all the notices');
	assert.deepEqual(titles(), ['Accounts', 'A letter', 'Assembly']);
	app.all.messages = board(notice('notice-1', 'Accounts'), notice('notice-2', 'A letter'));
	app.fromWorker('clm-open-messages');
	await waitFor(() => titles().length === 2, 'the two notices');

	// The same for the address, and when they cannot be read the board says so.
	app.show('overview');
	app.all.messages = failed;
	app.hashTo('#messages');
	await waitFor(() => app.title() === 'Notice board', 'the Notice board');
	assert.ok(app.notices.textContent.includes('Notices could not be refreshed'));
	assert.deepEqual(titles(), ['Accounts', 'A letter']);
	await app.close();

	// The app opened by the tap: the notices of its first load are new enough.
	const started = await openApp(t, { hash: '#messages', answers: { messages: board(notice('notice-3', 'Assembly')) } });
	assert.equal(started.title(), 'Notice board');
	assert.equal(started.reads('messages'), 1);
});

test('an answer about the notices from before a tapped alert read them does not take the new one away', async (t) => {
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Accounts')) } });
	const titles = () => [...app.notices.querySelectorAll('.clm-message-title')].map((node) => node.textContent);
	const assignments = heldAnswers(app.all.assignments);
	app.all.assignments = assignments.answer;
	// The refresh has the notices from before the new one, and waits for the rest.
	const reads = app.reads('messages');
	await app.tapRefresh();
	await waitFor(() => assignments.waiting() === 1 && app.reads('messages') === reads + 1, 'the refresh to be under way');
	await settle();
	app.all.messages = board(notice('notice-1', 'Accounts'), notice('notice-2', 'A letter'));
	app.hashTo('#messages');
	await waitFor(() => titles().length === 2, 'the new notice');
	buttonNamed(app.notices.querySelectorAll('.clm-message-card')[1], 'Mark as read').click();
	await waitFor(() => app.marks()?.openedNotices.length === 1, 'the mark to be saved');
	app.all.assignments = assignmentsAnswer();
	assignments.release();
	await waitFor(() => !app.doc.querySelector('#clm-refresh').disabled, 'the refresh to end');
	await settle();
	assert.deepEqual(titles(), ['Accounts', 'A letter']);
	assert.deepEqual(app.marks().openedNotices.map(([id]) => id), ['notice-2'], 'and it stays marked as read');
	app.show('overview');
	assert.deepEqual(app.top(), [['New notice', 'Accounts']]);
	await app.close();

	// The other way round, the alert's own look failed: what the refresh had asked for before is taken, and may be old.
	const other = await openApp(t, { answers: { messages: board(notice('notice-1', 'Accounts')) } });
	const older = heldAnswers(board(notice('notice-1', 'Accounts'), notice('notice-3', 'Assembly')));
	other.all.messages = older.answer;
	await other.tapRefresh();
	await waitFor(() => older.waiting() === 1, 'the notices to be asked for');
	other.all.messages = failed;
	other.hashTo('#messages');
	await waitFor(() => other.title() === 'Notice board', 'the Notice board');
	older.release();
	await waitFor(() => other.notices.textContent.includes('Assembly'), 'the notices of the refresh');
	assert.ok(other.notices.textContent.includes('Notices could not be refreshed'));
	await other.close();

	// The saved copy has the newest ones as well.
	const offline = await openApp(t, {
		loads: false, indexedDb: app.indexedDb,
		answers: { me: noNetwork, assignments: noNetwork, messages: noNetwork, 'hall-duties': noNetwork },
	});
	await offline.open('notices');
	assert.deepEqual([...offline.notices.querySelectorAll('.clm-message-title')].map((node) => node.textContent), ['Accounts', 'A letter']);
});

test('a tapped notice alert leaves an open dialog, and what is typed or chosen and not sent, alone', async (t) => {
	const app = await openApp(t, {
		answers: {
			messages: board(notice('notice-1', 'Accounts')),
			reports: reportsNotSent(),
			assignments: assignmentsAnswer({ today: '2026-10-14', weekStart: '2026-10-12', weekEnd: '2026-10-18', from: '2026-10-01', to: '2027-01-31' }),
			'hall-duties': hallPlan,
		},
	});
	const tap = async () => {
		app.hashTo('#messages');
		await settle();
	};
	app.overview.querySelector('[data-clm-overview-control^="row-"]').click();
	const reads = app.reads('messages');
	await tap();
	assert.ok(app.dialog(), 'the dialog is still open');
	assert.equal(app.title(), 'Overview');
	closeDialog(app);

	await app.open('hall-cleaning');
	const choice = app.doc.querySelector('.clm-hall-plan-select');
	const drawn = choice.value;
	choice.value = '2';
	await tap();
	assert.equal(app.title(), 'Hall cleaning');
	assert.equal(choice.value, '2');
	choice.value = drawn;

	app.show('report');
	const report = app.doc.querySelector('#clm-report-content');
	await waitFor(() => report.querySelector('textarea') !== null, 'the report form');
	report.querySelector('textarea').value = 'For the secretary';
	await tap();
	assert.equal(app.title(), 'Field service');
	assert.equal(app.reads('messages'), reads, 'nothing was read for it');
	report.querySelector('textarea').value = '';
	await tap();
	await waitFor(() => app.title() === 'Notice board', 'the Notice board, with nothing typed');

	// He goes on to another page while the notices are read: he stays there.
	app.show('overview');
	const messages = heldAnswers(board(notice('notice-2', 'A letter')));
	app.all.messages = messages.answer;
	app.hashTo('#messages');
	await waitFor(() => messages.waiting() === 1, 'the notices to be asked for');
	app.show('more');
	messages.release();
	await settle();
	assert.equal(app.title(), 'More');
	app.show('overview');
	assert.deepEqual(app.top(), [['New notice', 'A letter']], 'and has the new notice');
});

/* What the look at the real screens found. */

const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
/** What a rule of the stylesheet says; `at` is the start of the media or container query it is in. */
function cssRule(selector, at = '') {
	const indent = at ? '  ' : '';
	const from = at ? css.indexOf(`\n${at} {\n`) : 0;
	assert.ok(from >= 0, at);
	const scope = at ? css.slice(from, css.indexOf('\n}\n', from)) : css;
	const start = scope.indexOf(`\n${indent}${selector.replaceAll('\n', `\n${indent}`)} {\n`);
	assert.ok(start >= 0, `${at} ${selector}`);
	return scope.slice(start, scope.indexOf(`\n${indent}}`, start));
}
const offlineAnswers = { me: noNetwork, assignments: noNetwork, messages: noNetwork, 'hall-duties': noNetwork, inbox: noNetwork, reports: noNetwork };
const UNREACHABLE = 'This device is offline or could not reach WordPress. Check the connection, then try again.';

test('a part in a talk somebody else gives is called by what the person does: in the header, the rows, their labels and dialogs', async (t) => {
	const talkPart = (id, occurrenceDate, title, role, roleLabel) => part(id, occurrenceDate, title, { type: 'public_talk', role, roleLabel, contextLabel: 'Sunday meeting' });
	const app = await openApp(t, {
		answers: {
			assignments: assignmentsAnswer({
				items: [
					talkPart('talk:one:watchtower_reader', '2030-01-13', 'Why Pray?', 'watchtower_reader', 'Watchtower reader'),
					talkPart('talk:two:chairman', '2030-01-20', 'Is There a Creator?', 'chairman', 'Chairman'),
					talkPart('talk:three:chairman', '2030-01-27', 'Public talk', 'chairman', 'Chairman'),
					talkPart('talk:four:speaker', '2030-01-28', 'Who Is God?', 'speaker', 'Speaker'),
					part('support:five', '2030-01-29', 'Sound operator', { type: 'support', role: 'sound', roleLabel: 'Sound operator' }),
				],
				selfService: { noticeTargets: { 'talk:one:watchtower_reader': { until: '2030-01-12' }, 'talk:two:chairman': { until: '2030-01-19' }, 'support:five': { until: '2030-01-28' } } },
			}),
		},
	});
	const hero = app.overview.querySelector('.clm-hero');
	assert.equal(hero.querySelector('.clm-hero-title').textContent, 'Watchtower reader');
	assert.deepEqual([...hero.querySelectorAll('.clm-hero-line')].slice(1).map((line) => line.textContent), ['Public talk: Why Pray?']);
	assert.match(buttonNamed(hero, 'See schedule').getAttribute('aria-label'), /^See schedule: Watchtower reader, /);
	buttonNamed(hero, 'Can\u2019t do this part?').click();
	assert.match(app.dialog().textContent, /Watchtower reader \(Public talk: Why Pray\?\) on /);
	closeDialog(app);

	const firstWords = (rows) => rows.map(([title, line]) => [title, line.split(', ').slice(0, 2).join(', ')]);
	assert.deepEqual(firstWords(app.comingUp()), [
		['Chairman', 'Your part, Public talk: Is There a Creator?'],
		['Chairman', 'Your part'],
		['Who Is God?', 'Your part, Speaker'],
		['Sound operator', 'Your part'],
	]);
	const row = app.control('row-part:talk:two:chairman');
	assert.match(row.getAttribute('aria-label'), /^Chairman, Your part, Public talk: Is There a Creator\?, /);
	row.click();
	assert.equal(app.dialog().querySelector('h2').textContent, 'Chairman');
	assert.ok([...app.dialog().querySelectorAll('.clm-assignment-role')].some((node) => node.textContent === 'Public talk: Is There a Creator?'));
	assert.match(buttonNamed(app.dialog(), 'See schedule').getAttribute('aria-label'), /Chairman/);
	buttonNamed(app.dialog(), 'Can\u2019t do this part?').click();
	assert.match(app.dialog().textContent, /Chairman \(Public talk: Is There a Creator\?\) on /);
	closeDialog(app);

	// A part whose title is its role is named once.
	app.control('row-part:talk:three:chairman').click();
	assert.equal(app.dialog().querySelector('.clm-assignment-role'), null);
	closeDialog(app);
	app.control('row-part:support:five').click();
	buttonNamed(app.dialog(), 'Can\u2019t do this part?').click();
	assert.match(app.dialog().textContent, /Sound operator on /);
	closeDialog(app);
});

test('from the talk\'s own row the question is about the person\'s part, not about the speaker\'s talk', async (t) => {
	const own = part('talk:talk-9:chairman', '2030-01-13', 'Why Pray?', { type: 'public_talk', role: 'chairman', roleLabel: 'Chairman', contextLabel: 'Sunday meeting' });
	const talk = { id: 'talk-9', date: '2030-01-13', talkNumber: 34, title: 'Why Pray?', speakerName: 'Carl Speaker', isLocal: true, hospitality: { canOffer: false, arranged: false, mine: false, groups: [] } };
	const app = await openApp(t, {
		answers: {
			assignments: {
				...assignmentsAnswer({ items: [part('meeting:first', '2030-01-10', 'Bible Reading'), own], selfService: { noticeTargets: { [own.id]: { until: '2030-01-12' } } } }),
				nextPublicTalk: talk,
			},
		},
	});
	app.control('row-talk:talk-9').click();
	assert.equal(app.dialog().querySelector('h2').textContent, 'Public talk: Carl Speaker');
	buttonNamed(app.dialog(), 'Can\u2019t do this part?').click();
	assert.match(app.dialog().textContent, /Chairman \(Public talk: Why Pray\?\) on /);
	closeDialog(app);
});

test('the brother who conducts a field service meeting says from its row that he can\'t make it, and takes it back', async (t) => {
	const { cannotMakeIt, assignmentsYouConduct } = meetingsFixture;
	const { target } = cannotMakeIt.request;
	const [own, , cancelled, others] = assignmentsYouConduct.fieldServiceMeetings;
	const posts = [];
	let notices = [];
	const app = await openApp(t, {
		answers: {
			assignments: () => json({
				...assignmentsAnswer({
					today: '2027-01-11', weekStart: '2027-01-11', weekEnd: '2027-01-17', from: '2027-01-09', to: '2027-04-30',
					selfService: { noticeMinDays: 3, noticeTargets: cannotMakeIt.noticeTargets, notices },
				}),
				fieldServiceMeetings: [own, cancelled, others],
			}),
			'assignment-notices': ({ body }) => {
				posts.push(body);
				notices = [{ id: 'own-notice-1', target, date: own.date, status: 'sent', sentAt: '2027-01-11T09:00:00Z', withdrawUntil: '2027-01-12' }];
				return json({ notices });
			},
			'assignment-notices/own-notice-1/withdraw': () => {
				notices = [];
				return json({ notices });
			},
		},
	});
	const openRow = (meeting) => {
		app.control(`row-meeting:${meeting.key}`).click();
		return app.dialog();
	};
	for (const meeting of [cancelled, others]) {
		assert.equal(buttonNamed(openRow(meeting), 'Can\u2019t make it?'), null, `${meeting.date} is not his to answer for`);
		closeDialog(app);
	}

	const row = openRow(own);
	assert.match(row.textContent, /You conduct/);
	assert.equal(buttonNamed(row, 'Can\u2019t do this part?'), null);
	buttonNamed(row, 'Can\u2019t make it?').click();
	assert.equal(app.dialog().querySelector('h2').textContent, 'Can\u2019t make it?');
	assert.match(app.dialog().textContent, /Field service meeting \(Group 1, 08:30\) on /);
	app.dialog().querySelector('textarea').value = cannotMakeIt.request.reason;
	app.dialog().querySelector('form').dispatchEvent(new app.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => app.dialog() === null, 'the notice to be sent');
	assert.deepEqual(posts, [cannotMakeIt.request]);

	const sent = openRow(own);
	assert.match(sent.textContent, /Notice sent to scheduler\./);
	assert.equal(buttonNamed(sent, 'Can\u2019t make it?'), null);
	buttonNamed(sent, 'I can do it after all').click();
	buttonNamed(app.dialog(), 'Withdraw notice').click();
	await waitFor(() => app.dialog() === null, 'the notice to be taken back');
	assert.ok(buttonNamed(openRow(own), 'Can\u2019t make it?'));
	closeDialog(app);
});

test('the talk\'s dialog does not say its speaker twice, nor a Saturday\'s meeting that it is midweek, and a visit has its year there', async (t) => {
	const talk = (over) => ({ id: 'talk-9', date: '2030-01-13', talkNumber: 34, title: 'Why Pray?', speakerName: 'Carl Speaker', isLocal: true, hospitality: { canOffer: false, arranged: false, mine: false, groups: [] }, ...over });
	const extras = {
		fieldServiceMeetings: [
			{ key: 'fsm-1|2030-01-12', date: '2030-01-12', status: 'scheduled', groupName: 'Group 3', startTime: '09:30', locationLabel: 'Kingdom Hall', conductorName: null, zoomUrl: null, locationNotes: null, type: 'midweek' },
			{ key: 'fsm-2|2030-01-14', date: '2030-01-14', status: 'scheduled', groupName: 'Group 3', startTime: '09:30', locationLabel: 'Kingdom Hall', conductorName: null, zoomUrl: null, locationNotes: null, type: 'cart_witnessing' },
		],
		groupVisits: [{ id: 'visit-1', groupId: 3, groupName: 'Group 3', startDate: '2030-01-19', endDate: '2030-01-20', status: 'planned', forOwnGroup: true, reminders: [] }],
	};
	const app = await openApp(t, { answers: { assignments: { ...assignmentsAnswer(), ...extras, nextPublicTalk: talk() } } });
	const dialogOf = (name) => {
		app.control(name).click();
		const dialog = app.dialog();
		const words = [dialog.querySelector('h2').textContent, ...[...dialog.querySelectorAll('.clm-coming-up-facts > *')].map((node) => node.textContent)];
		closeDialog(app);
		return words;
	};
	const local = dialogOf('row-talk:talk-9');
	assert.equal(local[0], 'Public talk: Carl Speaker');
	assert.ok(local.includes('No. 34 · Why Pray?'));
	assert.equal(local.slice(1).some((words) => /Speaker|visiting/i.test(words)), false);

	assert.equal(dialogOf('row-meeting:fsm-1|2030-01-12').some((words) => words.includes('Midweek')), false);
	assert.ok(dialogOf('row-meeting:fsm-1|2030-01-12').includes('Group 3'));
	assert.ok(dialogOf('row-meeting:fsm-2|2030-01-14').includes('Cart Witnessing · Group 3'));

	assert.deepEqual(app.comingUp().find(([title]) => title === 'Service Overseer visit'), ['Service Overseer visit', 'Group 3, 19–20 January']);
	assert.ok(dialogOf('row-groupVisit:visit-1').some((words) => words.includes('19–20 January 2030')));

	app.all.assignments = { ...assignmentsAnswer(), nextPublicTalk: talk({ isLocal: false }) };
	await app.refresh();
	assert.ok(dialogOf('row-talk:talk-9').includes('Visiting speaker'));
	app.all.assignments = { ...assignmentsAnswer(), nextPublicTalk: talk({ speakerName: '' }) };
	await app.refresh();
	assert.deepEqual(dialogOf('row-talk:talk-9').filter((words) => /talk$|Speaker/.test(words)), ['Public talk', 'Speaker to be announced']);
});

test('Back goes to where the page was opened from: More, or the Overview for its "See all notices"', async (t) => {
	const messages = board(notice('notice-1', 'One'), notice('notice-2', 'Two'), notice('notice-3', 'Three'), notice('notice-4', 'Four'), notice('notice-5', 'Five'));
	const app = await openApp(t, { answers: { messages } });
	const back = app.doc.querySelector('#clm-participant-back');
	const named = () => (back.hidden ? null : [back.getAttribute('aria-label'), back.querySelector('span').textContent]);
	assert.equal(named(), null);
	app.control('notices-all').click();
	assert.equal(app.title(), 'Notice board');
	assert.deepEqual(named(), ['Back to Overview', 'Overview']);
	assert.equal(app.doc.querySelector('#clm-more-nav').getAttribute('aria-current'), 'page', 'it is still one of More\'s pages');
	back.focus();
	back.click();
	assert.equal(app.title(), 'Overview');
	assert.equal(named(), null);
	assert.equal(app.doc.activeElement.id, 'clm-participant-title');

	await app.open('notices');
	assert.deepEqual(named(), ['Back to More', 'More']);
	// The bell keeps the way back that the page had.
	app.show('inbox');
	assert.deepEqual(named(), ['Back to More', 'More']);
	back.click();
	assert.equal(app.title(), 'More');
	app.show('overview');
	app.control('notices-all').click();
	app.show('inbox');
	assert.deepEqual(named(), ['Back to Overview', 'Overview']);
	app.show('schedule');
	assert.equal(named(), null);
	await settle();
	app.show('overview');
	app.show('inbox');
	assert.equal(named(), null, 'the Overview is in the bar');
	await settle();
});

test('the time in the top bar is an extra beside the name, which goes whole where there is no room', async (t) => {
	const app = await openApp(t);
	const subtitle = app.doc.querySelector('#clm-participant-subtitle');
	const [name, extra, ...rest] = subtitle.children;
	assert.equal(rest.length, 0);
	assert.equal(name.textContent, 'Thandi Test');
	assert.equal(extra.className, 'clm-topbar-sub-extra');
	assert.match(extra.textContent, /^ · Updated .+/);
	assert.equal(subtitle.textContent, name.textContent + extra.textContent);
	assert.match(cssRule('.clm-topbar-sub:has(> .clm-topbar-sub-extra)'), /flex-wrap: wrap;\s*max-height: 1\.25em;/);
});

test('the Inbox and Settings have the app\'s own buttons, not the browser\'s grey ones', async (t) => {
	const app = await openApp(t, { notifications: true, answers: { inbox: fixture('mobile-inbox-v1.json').inbox, 'web-push/subscription': { vapidPublicKey: 'V'.repeat(87), subscribed: false, notifyMessages: true, notifyAssignments: true, notifyInbox: true, notifyReports: true } } });
	app.show('inbox');
	assert.ok(buttonNamed(app.doc.querySelector('#clm-inbox-content'), 'Mark all read').classList.contains('clm-button'));
	await settle();
	await app.open('settings');
	const settings = app.doc.querySelector('#clm-settings-content');
	const plain = [...settings.querySelectorAll('button')].filter((button) => !button.classList.contains('clm-button') && !button.closest('[role="group"], [role="radiogroup"]'));
	assert.deepEqual(plain.map((button) => `${button.textContent}: ${button.className}`), []);
	await waitFor(() => buttonNamed(settings, 'Clear saved copy') && buttonNamed(settings, 'Enable notifications'), 'both buttons');
	assert.equal(settings.querySelector('.clm-territory-secondary'), null);
});

test('over the saved copy, More says why rows are missing', async (t) => {
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Accounts')) } });
	app.show('more');
	assert.equal(app.more.querySelector('.clm-offline-banner'), null);
	await waitFor(() => app.indexedDb.records('clm-participant-offline-v1', 'snapshots').size > 0 || app.indexedDb.records('clm-participant-web-v1', 'state').size > 1, 'the saved copy');
	await app.close();

	const offline = await openApp(t, { loads: false, indexedDb: app.indexedDb, answers: offlineAnswers });
	offline.show('more');
	assert.equal(offline.more.children[0].className, 'clm-offline-banner', 'above the rows');
	const note = offline.overview.querySelector('.clm-hero > .clm-offline-banner--hero');
	assert.equal(note, offline.overview.children[0].children[0], 'and on the Overview one slim line at the top of the header');
	assert.match(note.textContent, /^Saved copy from \S.*\d/);
	assert.equal(note.getAttribute('role'), 'status');
	assert.equal(offline.overview.querySelectorAll('.clm-offline-banner').length, 1);
	assert.match(offline.more.children[0].textContent, /^Saved copy.*You are offline\. What needs a connection is not shown\. Reconnect and refresh to see everything\.$/);
	assert.ok(offline.row('settings'));
});

test('without a connection the Inbox says it in the app\'s own words, once, and Try again reads it', async (t) => {
	const app = await openApp(t, { answers: { messages: board(notice('notice-1', 'Accounts')) } });
	await app.close();
	const offline = await openApp(t, { loads: false, indexedDb: app.indexedDb, answers: offlineAnswers });
	const inbox = offline.doc.querySelector('#clm-inbox-content');
	offline.show('inbox');
	await waitFor(() => inbox.querySelector('[data-clm-retry]'), 'Try again');
	assert.equal(inbox.querySelector('h2').textContent, 'Your inbox could not be loaded');
	assert.equal(inbox.querySelector('[role="alert"]').textContent, UNREACHABLE);
	assert.equal(offline.said().includes(UNREACHABLE), false, 'not in a note over it as well');
	await offline.tapRefresh();
	await settle();
	assert.equal(offline.said().includes(UNREACHABLE), false);

	// Still nothing: the button is there again, and keeps the focus.
	const before = offline.reads('inbox');
	inbox.querySelector('[data-clm-retry]').click();
	await waitFor(() => offline.reads('inbox') > before, 'the next try');
	await settle();
	assert.equal(offline.doc.activeElement, inbox.querySelector('[data-clm-retry]'));

	// So it does when the page is opened again and that load fails too, though nobody tapped it.
	offline.show('overview');
	const reads = offline.reads('inbox');
	offline.show('inbox');
	const old = inbox.querySelector('[data-clm-retry]');
	old.focus();
	assert.equal(offline.doc.activeElement, old);
	await waitFor(() => offline.reads('inbox') > reads && inbox.querySelector('[data-clm-retry]') !== old, 'the card drawn again');
	assert.equal(offline.doc.activeElement, inbox.querySelector('[data-clm-retry]'));
	offline.all.inbox = fixture('mobile-inbox-v1.json').inbox;
	inbox.querySelector('[data-clm-retry]').click();
	await waitFor(() => inbox.querySelector('.clm-inbox-item'), 'the Inbox');
	assert.equal(offline.doc.activeElement.id, 'clm-participant-title');
	assert.equal(offline.doc.body.textContent.includes('Failed to fetch'), false);
});

test('both apps say the same without a connection', () => {
	assert.ok(readFileSync(new URL('../assets/admin-web-app.mjs', import.meta.url), 'utf8').includes(`ADMIN_UNREACHABLE_MESSAGE = ${JSON.stringify(UNREACHABLE)}`));
});

test('the title in the top bar, the words of the navy header and the cards start at the page\'s side padding', () => {
	const side = 'max(var(--clm-page-side), env(safe-area-inset-left))';
	assert.match(css, /--clm-page-side: min\(0\.75rem, 14px\);/);
	assert.ok(cssRule('.clm-app-shell--connected').includes(`padding-left: ${side};`));
	const bar = cssRule('.clm-topbar');
	assert.ok(bar.includes(`margin-inline: calc(-1 * ${side});`));
	assert.ok(bar.includes(`padding-left: ${side};`));
	assert.doesNotMatch(cssRule('.clm-topbar', '@media (max-width: 30rem)'), /padding-left|padding:|padding-inline/, 'on a phone too');
	assert.match(cssRule('.clm-hero'), /padding: 0\.35rem 0 1\.5rem;/);
	assert.doesNotMatch(cssRule('.clm-more-heading'), /padding/, 'nor do the headings of More stand further in');
	assert.match(cssRule('.clm-overview-link--below'), /margin: 0\.25rem 0 -0\.5rem -0\.25rem;/);
});

test('with very large text the words of a row go under its tile, and at the usual sizes nothing changes', () => {
	assert.match(cssRule('.clm-row-list,\n.clm-more-card'), /container-type: inline-size;/);
	const large = '@container (max-width: 12rem)';
	assert.match(cssRule('.clm-row,\n.clm-more-card .clm-more-item', large), /flex-wrap: wrap;/);
	assert.match(cssRule('.clm-row-text,\n.clm-more-card .clm-more-item-text', large), /flex: 1 0 100%;\s*order: 1;/);
	assert.match(cssRule('.clm-row::after,\n.clm-more-card .clm-more-item-chevron', large), /margin-left: auto;/);
	assert.match(cssRule('.clm-row-aside', large), /margin-left: 0\.95rem;/);
	// The narrowest phone with the app's own largest text (23.4px) has more than twelve of them.
	assert.ok(320 - 2 * 14 - 2 > 12 * 23.4);

	const badge = cssRule('.clm-topbar-badge');
	assert.match(badge, /min-width: min\(1\.15rem, 24px\);\s*height: min\(1\.15rem, 24px\);/);
	assert.match(badge, /font-size: min\(0\.68rem, 14px\);/);
	assert.match(cssRule('.clm-topbar-icon'), /width: min\(1\.5rem, 32px\);\s*height: min\(1\.5rem, 32px\);/);
	assert.match(cssRule('.clm-inbox-toolbar'), /flex-wrap: wrap;/, '"Mark all read" goes under the count, whole');
	assert.match(cssRule('.clm-ops-attendance-counts'), /minmax\(min\(100%, 8\.5rem\), 1fr\)/);
});

test('rows end with the same arrow on the Overview and on More, and the lines between them start at the tiles', async (t) => {
	assert.match(cssRule('.clm-row::after,\n.clm-more-item-chevron'), /border-top: 0\.14rem solid currentColor;[\s\S]*font-size: 0;/);
	const narrow = '@media (max-width: 22rem)';
	assert.match(cssRule('.clm-row', narrow), /padding-inline: 0\.7rem;/);
	assert.match(cssRule('.clm-row-list > li + li::before', narrow), /right: 0\.7rem;\s*left: 0\.7rem;/);
	const app = await openApp(t);
	app.show('more');
	assert.equal(app.row('settings').querySelector('.clm-more-item-chevron').textContent, '', 'drawn, not a letter');
	// The dots of More are drawn as heavily as the other icons look.
	assert.equal(app.doc.querySelector('#clm-more-nav path').getAttribute('stroke-width'), '3.6');
});

test('an ordinary notice has a quiet edge as wide as a pinned one\'s', () => {
	assert.match(cssRule('.clm-message-card'), /border-inline-start: 4px solid var\(--clm-app-border\);/);
	assert.match(cssRule('.clm-message-card.is-pinned'), /border-inline-start: 4px solid var\(--clm-app-accent\);/);
	assert.match(cssRule('.clm-board-read'), /color: var\(--clm-app-muted\);/);
});

test('Participant Web Overview renders an inline Try again card when load fails without an offline snapshot', async (t) => {
	let failAssignments = true;
	const app = await openApp(t, {
		loads: false,
		answers: {
			assignments: () => (failAssignments ? noNetwork() : assignmentsAnswer()),
		},
	});
	await waitFor(() => app.overview.querySelector('[data-clm-retry]') !== null, 'Overview inline retry button');
	const retryButton = app.overview.querySelector('[data-clm-retry]');
	assert.equal(retryButton.textContent, 'Try again');
	assert.equal(retryButton.dataset.clmOverviewControl, 'overview-retry');
	assert.ok(app.overview.querySelector('[role="alert"]'), 'Overview error card announces alert role');
	assert.ok(app.overview.querySelector('[role="status"]'), 'Overview error card has polite status live region');

	failAssignments = false;
	retryButton.click();
	await waitFor(() => app.overview.querySelector('.clm-hero') !== null, 'Overview assignments after retry');
	assert.equal(app.overview.querySelector('[data-clm-retry]'), null);
	await app.close();

	// Connection-ended 401 keeps overviewContent blank (no retry card).
	const ended = await openApp(t);
	ended.all.me = authFailed;
	ended.all.assignments = authFailed;
	ended.all['token/refresh'] = authFailed;
	await ended.tapRefresh();
	await waitFor(() => ended.doc.querySelector('#clm-connected-panel').hidden === true, 'connection-ended disconnect');
	assert.equal(ended.overview.children.length, 0, 'overviewContent stays blank when connection ended');
	await ended.close();
});

/* Notices an elder sends for approval, on the Notice board (since plugin 0.1.322). */

const proposals = fixture('mobile-notice-proposals-v1.json');
const PROPOSALS = 'messages/proposals';
const BRANCH_LETTER = notice(proposals.sendChange.noticeId, 'Letter from the branch', {
	body: 'Please read the letter.\nIt is about the convention.', category: 'letters', audienceType: 'elders', audienceLabel: 'Elders',
});
const refusal = (status, code, message) => () => json({ code: `clm_${code}`, message }, status);

/**
 * An elder's phone with WordPress behind it: what is sent waits there until it is taken back, and
 * the same id is never there twice. `site.next` is what the next notice sent is answered with: a
 * refusal, or `noNetwork`, which loses the answer to one that was saved.
 */
async function openElderPhone(t, { notices = [BRANCH_LETTER], waiting = [], answered = [], answers = {}, ...options } = {}) {
	const site = { notices, waiting, answered, revision: proposals.sendChange.revision, next: null };
	const list = () => ({ ...proposals.elder, waiting: site.waiting, answered: site.answered, notices: site.notices.map(({ id }) => ({ id, revision: site.revision })) });
	const app = await openApp(t, {
		...options,
		answers: {
			messages: () => ({ ...board(...site.notices), canPropose: true }),
			[PROPOSALS]: ({ method, body }) => {
				if (method === 'GET') return list();
				const next = site.next;
				site.next = null;
				if (next !== null && next !== noNetwork) return next();
				if (!site.waiting.some(({ id }) => id === body.id)) {
					site.waiting = [...site.waiting, {
						...proposals.elder.waiting[0], noticeId: null, ...body, kind: body.noticeId ? 'change' : 'new', audienceLabel: 'All publishers',
						current: body.noticeId ? site.notices.find(({ id }) => id === body.noticeId) : null,
						attachments: (body.attachments ?? []).map((file, index) => ({ ...proposals.withFile.waiting.attachments[0], id: file.id ?? `sent-${index}`, ...(file.id ? {} : { fileName: file.fileName }) })),
						...(body.body ? {} : { body: 'See the attached file.', noText: true }),
					}];
					canTakeBack(body.id);
				}
				if (next === noNetwork) noNetwork();
				return json(list(), 201);
			},
			...answers,
		},
	});
	const canTakeBack = (id) => {
		app.all[`${PROPOSALS}/${id}/withdraw`] = () => {
			site.waiting = site.waiting.filter((item) => item.id !== id);
			return list();
		};
	};
	site.waiting.forEach(({ id }) => canTakeBack(id));
	/** Something here is on its way as long as a button is held back for it. */
	const answeredAll = async () => {
		await waitFor(() => ![...app.notices.querySelectorAll('button'), ...(app.dialog()?.querySelectorAll('button') ?? [])].some((button) => button.disabled), 'the answer');
		await settle();
	};
	/** Does what reads the list, and waits for it. */
	const withList = async (act) => {
		const before = app.reads(PROPOSALS);
		await act();
		await waitFor(() => app.reads(PROPOSALS) > before, 'the list to be read');
		await answeredAll();
	};
	const field = (label) => [...app.dialog().querySelectorAll('label')].find((entry) => entry.textContent.startsWith(label)).querySelector('input, select, textarea');
	return {
		...app,
		site,
		field,
		answeredAll,
		withList,
		openBoard: () => withList(() => app.open('notices')),
		refreshBoard: () => withList(app.refresh),
		write(label, value) {
			field(label).value = value;
			field(label).dispatchEvent(new app.dom.window.Event(field(label).tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
		},
		/** Presses a button of the dialog, or of the Notice board, and waits for what comes of it. */
		async press(label, root = app.dialog() ?? app.notices) {
			const button = buttonNamed(root, label);
			assert.ok(button && !button.closest('[hidden]'), `a button ${label}`);
			button.focus();
			button.click();
			await answeredAll();
		},
		sent: () => app.requests.filter(({ method, route }) => method === 'POST' && route === PROPOSALS).map(({ body }) => body),
		section: () => app.notices.querySelector('[aria-labelledby="clm-notice-proposals-title"]'),
		cards: () => [...app.notices.querySelectorAll('.clm-info-board .clm-message-card')],
	};
}

test('an elder writes a notice on the Notice board, and sees that it waits for approval', async (t) => {
	const app = await openElderPhone(t, { answered: proposals.elder.answered });
	assert.equal(app.reads(PROPOSALS), 0, 'what waits is only for the Notice board');
	await app.openBoard();
	assert.equal(app.reads(PROPOSALS), 1);
	assert.equal(app.section(), null, 'nothing waits');
	const [above, up] = app.notices.children;
	assert.equal(above.querySelector('button').textContent, 'Write a notice');
	assert.ok(up.classList.contains('clm-info-board'));
	assert.match(above.querySelector('details').textContent, /^Answered in the last 30 daysConvention lifts.*Not approved by Sam Secretary/);

	await app.press('Write a notice');
	assert.match(app.dialog().textContent, /The coordinator or secretary reads it first\. Until then only you and they can see it\./);
	await app.press('Send for approval');
	assert.equal(app.dialog().querySelector('[role="alert"]').textContent, 'Write a title first.');
	const words = proposals.sendNew;
	app.write('Title', words.title);
	app.write('Text', words.body);
	app.write('Category', words.category);
	app.write('Who sees it', words.audienceType);
	app.write('Show it', String(words.expiryDays));
	await app.press('Send for approval');
	const [sent] = app.sent();
	assert.match(sent.id, /^[0-9a-f-]{36}$/);
	assert.deepEqual(sent, { ...words, id: sent.id });
	assert.equal(app.dialog(), null);
	assert.ok(app.said().includes('Sent for approval.'));
	assert.equal(app.doc.activeElement.textContent, 'Write a notice');
	assert.equal(app.section().querySelector('h2').textContent, 'Waiting for approval');
	assert.equal(app.section().querySelector('h3').textContent, words.title);

	// It is not on the board yet, nor on the Overview, nor counted in More.
	assert.equal(app.cards().length, 1);
	assert.equal(app.reads(PROPOSALS), 1, 'the answer had the list');
	await app.refreshBoard();
	assert.equal(app.reads(PROPOSALS), 2, 'Refresh reads it again');
	assert.equal(app.section().querySelector('h3').textContent, words.title);
	app.show('more');
	assert.ok(app.moreRows().Congregation.includes('Notice board: 1 up now'));
	app.show('overview');
	assert.equal(app.overview.textContent.includes(words.title), false);
	await app.refresh();
	assert.equal(app.reads(PROPOSALS), 2, 'and only while the Notice board is open');
});

test('a notice whose answer was lost is sent again as the same one', async (t) => {
	const app = await openElderPhone(t);
	await app.openBoard();
	await app.press('Write a notice');
	app.write('Title', 'Hall cleaning');
	app.write('Text', 'We clean the hall on Saturday.');
	app.site.next = noNetwork;
	await app.press('Send for approval');
	assert.match(app.dialog().querySelector('[role="alert"]').textContent, /Your text is still here\. You can send it again: it will be there only once\.$/);
	assert.equal(app.field('Text').value, 'We clean the hall on Saturday.');
	await app.press('Send for approval');
	const [first, second] = app.sent();
	assert.deepEqual(second, first, 'with the same id');
	assert.equal(app.dialog(), null);
	assert.equal(app.section().querySelectorAll('article').length, 1);

	// Another one is another one.
	await app.press('Write a notice');
	assert.equal(app.field('Title').value, '');
	app.write('Title', 'Hall cleaning');
	app.write('Text', 'We clean the hall on Saturday.');
	await app.press('Send for approval');
	assert.notEqual(app.sent()[2].id, first.id);
	assert.equal(app.section().querySelectorAll('article').length, 2);
});

test('"Take back" puts the text back in the form, to be sent as another notice', async (t) => {
	const [mine] = proposals.elder.waiting;
	const app = await openElderPhone(t, { waiting: [mine] });
	await app.openBoard();
	await app.press('Take back');
	assert.ok(app.requests.some(({ method, route, body }) => method === 'POST' && route === `${PROPOSALS}/${mine.id}/withdraw` && body === null));
	assert.equal(app.section(), null, 'it does not wait any more');
	assert.deepEqual(['Title', 'Text', 'Category', 'Who sees it', 'Group', 'Show it'].map((label) => app.field(label).value), [
		mine.title, mine.body, mine.category, mine.audienceType, String(mine.audienceGroupId), String(mine.expiryDays),
	]);
	// Closed without sending it, and gone to another page: the text is still there.
	closeDialog(app);
	app.show('overview');
	await app.openBoard();
	await app.press('Write a notice');
	assert.equal(app.field('Text').value, mine.body);
	await app.press('Send for approval');
	const [{ id, ...words }] = app.sent();
	assert.notEqual(id, mine.id);
	assert.equal(words.body, mine.body);
	assert.equal(app.section().querySelectorAll('article').length, 1);
});

test('a change waits beside the notice, which stays as it is', async (t) => {
	const long = notice('notice-2', 'Accounts', { body: 'A long letter. '.repeat(40), mine: true });
	const app = await openElderPhone(t, { notices: [BRANCH_LETTER, long] });
	await app.openBoard();
	assert.deepEqual(app.cards().map((card) => [...card.querySelectorAll('button')].map((button) => button.textContent)), [
		['Change', 'Mark as read'], ['Read the whole notice', 'Change'],
	]);
	assert.match(buttonNamed(app.cards()[0], 'Change').getAttribute('aria-label'), /^Change.*Letter from the branch/);
	const before = app.requests.length;
	await app.press('Change', app.cards()[0]);
	// The revision first and the text after it: a newer text is then refused, never written over.
	assert.deepEqual(app.requests.slice(before).map(({ method, route }) => `${method} ${route}`), [`GET ${PROPOSALS}`, 'GET messages']);
	assert.match(app.dialog().textContent, /The notice stays as it is until your change is approved\./);
	assert.equal(app.field('Text').value, BRANCH_LETTER.body);
	assert.equal(app.field('Show it').selectedOptions[0].textContent, 'Keep the end date');
	app.write('Text', proposals.sendChange.body);
	await app.press('Send for approval');
	const [sent] = app.sent();
	assert.deepEqual(sent, { ...proposals.sendChange, id: sent.id });
	assert.equal(app.section().querySelector('.clm-message-body').textContent, proposals.sendChange.body);
	assert.equal(app.cards()[0].querySelector('.clm-message-body').textContent, BRANCH_LETTER.body, 'the board has the old text');
	// "Change" makes way until the change is answered or taken back.
	assert.equal(buttonNamed(app.cards()[0], 'Change').hidden, true);
	assert.equal(buttonNamed(app.cards()[1], 'Change').hidden, false);
	assert.equal(app.doc.activeElement.textContent, 'Your change waits for approval.');
	assert.ok(app.cards()[0].contains(app.doc.activeElement));
});

test('an elder sends a notice with its document, opens it while it waits, and keeps it after "Take back"', async (t) => {
	const { send } = proposals.withFile;
	const pdf = Buffer.from(send.attachments[0].contentBase64, 'base64').toString();
	const app = await openElderPhone(t);
	const shared = [];
	let refuses = true;
	navigator.canShare = () => true;
	navigator.share = async ({ files }) => {
		if (refuses) throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
		shared.push(await files[0].text());
	};
	await app.openBoard();
	await app.press('Write a notice');
	app.write('Title', send.title);
	const picker = app.field('Document or picture');
	Object.defineProperty(picker, 'files', { value: [new app.dom.window.File([pdf], 'Invitation.pdf', { type: 'application/pdf' })] });
	picker.dispatchEvent(new app.dom.window.Event('change'));
	await waitFor(() => app.dialog().querySelector('.clm-notice-attachment-row'), 'the file');
	await app.press('Send for approval');
	const [{ id, ...sent }] = app.sent();
	assert.deepEqual({ ...sent, id: send.id }, { ...send, expiryDays: 30 });

	const route = `${PROPOSALS}/${id}/attachments/sent-0`;
	app.all[route] = () => new Response(pdf, { headers: { 'Content-Type': 'application/pdf' } });
	const open = buttonNamed(app.section(), 'Open');
	open.click();
	await waitFor(() => open.textContent === 'Tap to open', 'the file');
	assert.match(app.said(), /Tap to open/);
	refuses = false;
	await app.press('Tap to open', app.section());
	await waitFor(() => shared.length === 1, 'the share sheet');
	assert.deepEqual([shared, app.reads(route)], [[pdf], 1]);

	// In the form what the file has to say is said in the form.
	await app.press('Take back', app.section());
	refuses = true;
	const kept = buttonNamed(app.dialog(), 'Open');
	kept.click();
	await waitFor(() => kept.textContent === 'Tap to open', 'the file in the form');
	assert.match(app.dialog().querySelector('[role="alert"], [role="status"]').textContent, /Tap to open/);
	assert.equal(app.doc.activeElement, kept, 'the button to tap is not scrolled away');
	refuses = false;
	await app.press('Tap to open');
	await waitFor(() => shared.length === 2, 'the share sheet over the form');
	await app.press('Send for approval');
	assert.deepEqual(app.sent()[1], { ...sent, id: app.sent()[1].id, attachments: [{ id: 'sent-0' }] });
	assert.notEqual(app.sent()[1].id, id);
	assert.match(app.section().querySelector('article').textContent, /PDF document \(14 B\).*Only the file, no text/);
});

test('an elder changes a notice that is only a document, without writing a text', async (t) => {
	const { message } = fixture('mobile-notice-board-v1.json').documentOnly;
	const { send } = proposals.documentOnly;
	const letters = { ...message, mine: false, expiresAt: '2100-01-01 09:00:00' };
	const app = await openElderPhone(t, { notices: [letters], answers: { messages: () => ({ ...board(letters), canPropose: true, textOptional: true }) } });
	app.site.revision = send.revision;
	await app.openBoard();
	await app.press('Change', app.cards()[0]);
	assert.equal(app.field('Text (optional)').value, '');
	app.write('Title', send.title);
	await app.press('Send for approval');
	const [sent] = app.sent();
	assert.deepEqual(sent, { ...send, id: sent.id });
	assert.equal(app.dialog(), null);
});

test('a change to a notice that was changed meanwhile is refused, with the text kept and the board read again', async (t) => {
	const app = await openElderPhone(t);
	await app.openBoard();
	await app.press('Change');
	app.write('Text', proposals.sendChange.body);
	const newer = { ...BRANCH_LETTER, body: 'The letter was read.' };
	Object.assign(app.site, { notices: [newer], revision: '2'.repeat(32), next: refusal(409, 'stale_row', 'This notice was changed meanwhile. Read it again first.') });
	const before = app.requests.length;
	await app.press('Send for approval');
	assert.deepEqual(app.requests.slice(before).map(({ method, route }) => `${method} ${route}`), [`POST ${PROPOSALS}`, 'GET messages', `GET ${PROPOSALS}`]);
	assert.equal(app.dialog().querySelector('[role="alert"]').textContent, 'This notice was changed meanwhile. Read it again first.');
	assert.equal(app.field('Text').value, proposals.sendChange.body);
	assert.equal(app.cards()[0].querySelector('.clm-message-body').textContent, newer.body);
	closeDialog(app);
	assert.equal(app.doc.activeElement, buttonNamed(app.cards()[0], 'Change'), 'the button drawn again');

	// Opened again it has both texts, and is sent for the notice as it is now.
	await app.press('Change');
	assert.ok(app.dialog().textContent.includes(newer.body));
	assert.equal(app.field('Text').value, proposals.sendChange.body);
	await app.press('Send for approval');
	assert.deepEqual(app.sent().map(({ revision }) => revision), [proposals.sendChange.revision, '2'.repeat(32)]);
	assert.equal(app.section().querySelectorAll('article').length, 1);
});

test('without the right to send notices the board is as it was, and nothing is asked for', async (t) => {
	const plain = () => board(BRANCH_LETTER);
	const publisher = await openApp(t, { answers: { messages: plain } });
	await publisher.open('notices');
	await publisher.refresh();
	publisher.hashTo('#messages');
	await settle();
	assert.equal(publisher.title(), 'Notice board');
	assert.equal(publisher.requests.some(({ route }) => route.startsWith(PROPOSALS)), false);
	const seen = [...publisher.notices.querySelectorAll('button')].map((button) => button.textContent);
	assert.deepEqual(seen, ['Mark as read']);
	assert.equal(publisher.notices.querySelector('.clm-notice-proposals').hidden, true);
	assert.equal(publisher.notices.querySelector('.clm-notice-proposals').textContent, '');
	await publisher.close();

	// The route is gone again (an older plugin was put back), or the person is no longer an elder.
	for (const gone of [refusal(404, 'rest_no_route', 'No route was found.'), refusal(403, 'forbidden', 'Only elders can send a notice for approval.')]) {
		const app = await openElderPhone(t, { answers: { [PROPOSALS]: gone } });
		await app.openBoard();
		assert.equal(app.notices.querySelector('.clm-notice-proposals').hidden, true);
		assert.equal(buttonNamed(app.cards()[0], 'Change').hidden, true);
		assert.equal(app.cards().length, 1);
		assert.equal(app.said().trim(), '', 'and nothing is said about it');
		await app.close();
	}
});

test('what waits is never kept on this device, and not shown over the saved copy', async (t) => {
	// What is saved is encrypted, so it is read as it is given to be encrypted.
	const kept = [];
	const encrypt = webcrypto.subtle.encrypt;
	t.after(() => { delete webcrypto.subtle.encrypt; });
	webcrypto.subtle.encrypt = function (algorithm, key, data) {
		kept.push(new TextDecoder().decode(data));
		return encrypt.call(webcrypto.subtle, algorithm, key, data);
	};
	const accounts = notice('notice-2', 'Accounts');
	const app = await openElderPhone(t, { notices: [accounts], waiting: [...proposals.elder.waiting, proposals.withFile.waiting], answered: proposals.elder.answered });
	await app.openBoard();
	await app.press('Write a notice');
	app.write('Title', 'Not sent yet');
	app.write('Text', 'Written and not sent.');
	closeDialog(app);
	await app.refreshBoard();
	await waitFor(() => kept.some((text) => text.includes('Accounts was read.')), 'the saved copy of the notices');
	await settle();
	const stores = [['clm-participant-web-v1', 'state'], ['clm-participant-offline-v1', 'snapshots']].flatMap(([name, store]) => [...app.indexedDb.records(name, store)]);
	const everything = JSON.stringify([kept, stores, { ...app.dom.window.localStorage }, { ...app.dom.window.sessionStorage }]);
	for (const words of ['Hall cleaning', 'Bring gloves', 'Invitation.pdf', 'Convention lifts', 'Not sent yet', 'Written and not sent', 'canPropose']) {
		assert.equal(everything.includes(words), false, words);
	}

	// Without a connection it leaves the page; what was typed is back with the connection.
	const online = { ...app.all };
	Object.assign(app.all, offlineAnswers, { [PROPOSALS]: noNetwork });
	const reads = app.reads(PROPOSALS);
	await app.tapRefresh();
	await waitFor(() => app.notices.querySelector('.clm-offline-banner'), 'the saved copy');
	await settle();
	assert.equal(app.notices.textContent.includes('Hall cleaning'), false);
	assert.deepEqual([...app.notices.querySelectorAll('button')].map((button) => button.textContent), ['Mark as read']);
	assert.equal(app.reads(PROPOSALS), reads);
	Object.assign(app.all, online);
	await app.refreshBoard();
	assert.equal(app.section().querySelector('h3').textContent, 'Hall cleaning');
	await app.press('Write a notice');
	assert.equal(app.field('Text').value, 'Written and not sent.');
	closeDialog(app);
	await app.close();

	const offline = await openApp(t, { loads: false, indexedDb: app.indexedDb, answers: offlineAnswers });
	await offline.open('notices');
	assert.ok(offline.notices.textContent.includes('Accounts was read.'));
	assert.deepEqual([...offline.notices.querySelectorAll('button')].map((button) => button.textContent), ['Mark as read']);
});

test('what an elder wrote goes with the connection it was written on', async (t) => {
	const app = await openElderPhone(t, { waiting: proposals.elder.waiting, answers: { 'token/refresh': authFailed } });
	await app.openBoard();
	await app.press('Write a notice');
	app.write('Text', 'Written on the first connection.');

	// Another tab was connected for somebody else, and this one is refreshed with the form open.
	const state = app.indexedDb.records('clm-participant-web-v1', 'state');
	state.set('connection', await connectedRecord('other-device'));
	app.all.me = { ...app.all.me, deviceId: 'other-device', participant: { participantId: 'participant-2', displayName: 'Eli Elder' } };
	app.site.waiting = [];
	await app.refreshBoard();
	assert.equal(app.dialog(), null);
	assert.equal(app.section(), null);
	await app.press('Write a notice');
	assert.equal(app.field('Text').value, '');
	app.write('Text', 'Written on the second connection.');

	// The connection ends: nothing of it is left on the page, nor in the form when there is one again.
	app.site.next = authFailed;
	app.write('Title', 'A title');
	buttonNamed(app.dialog(), 'Send for approval').click();
	await waitFor(() => app.doc.querySelector('#clm-connected-panel').hidden, 'the connection to end');
	assert.equal(app.dialog(), null);
	assert.equal(app.notices.children.length, 0);
	assert.equal(app.doc.body.textContent.includes('Written on'), false);
	state.set('connection', await connectedRecord('other-device'));
	await app.refresh();
	await app.openBoard();
	await app.press('Write a notice');
	assert.equal(app.field('Text').value, '');
});

test('what an elder typed outlives a refresh that failed without a saved copy', async (t) => {
	const app = await openElderPhone(t, { keepCopy: false });
	await app.openBoard();
	await app.press('Write a notice');
	app.write('Text', 'Written before the refresh.');
	closeDialog(app);
	const { assignments } = app.all;
	app.all.assignments = failed;
	await app.tapRefresh();
	await waitFor(() => app.title() === 'Overview', 'the refresh to fail');
	assert.equal(app.doc.body.textContent.includes('Written before'), false);
	app.all.assignments = assignments;
	await app.refresh();
	await app.openBoard();
	await app.press('Write a notice');
	assert.equal(app.field('Text').value, 'Written before the refresh.');
});

test('no form opens with a text that may be old', async (t) => {
	const app = await openElderPhone(t);
	await app.openBoard();
	app.all.messages = failed;
	await app.press('Change');
	assert.equal(app.dialog(), null, 'its revision is newer than the text on the page');
	assert.ok(app.notices.textContent.includes('Notices could not be refreshed'));
	assert.ok(app.said().includes('The notices could not be refreshed. Check your connection and try again.'));
	assert.equal(app.cards()[0].querySelector('.clm-message-body').textContent, BRANCH_LETTER.body);
});

test('the Notice board can be written on when the notices did not load, and a form never opens over another page', async (t) => {
	const app = await openElderPhone(t, { notices: [] });
	const messages = app.all.messages;
	app.all.messages = failed;
	await app.refresh();
	const list = app.all[PROPOSALS];
	app.all[PROPOSALS] = failed;
	await app.openBoard();
	assert.ok(app.notices.textContent.includes('Notices could not be loaded'));
	assert.ok(app.notices.textContent.includes('The notices waiting for approval could not be loaded.'));

	// "Try again" of the notices reads both, each once.
	app.all.messages = messages;
	app.all[PROPOSALS] = list;
	const before = app.requests.length;
	await app.withList(() => app.press('Try again', app.notices.querySelector('.clm-load-error-card')));
	assert.deepEqual(app.requests.slice(before).map(({ route }) => route), ['messages', PROPOSALS]);
	assert.equal(app.doc.activeElement.id, 'clm-participant-title');
	assert.equal(app.notices.textContent, 'Write a noticeNo notices are showing.');

	// The form waits for the list, and the person goes on to the schedule meanwhile.
	app.site.notices = [BRANCH_LETTER];
	await app.refreshBoard();
	const held = heldAnswers(list);
	app.all[PROPOSALS] = held.answer;
	buttonNamed(app.notices, 'Change').click();
	await waitFor(() => held.waiting() === 1, 'the list to be asked for');
	app.show('more');
	held.release();
	await settle();
	assert.equal(app.title(), 'More');
	assert.equal(app.dialog(), null);
});

test('an Inbox notice about a notice for approval opens the Notice board, read again', async (t) => {
	const item = (id, kind, title) => ({
		...fixture('mobile-inbox-v1.json').inbox.items[1], id, kind, category: proposals.inbox.category, title, body: 'On the Notice Board.', occurrenceDate: null, readAt: '2030-01-09T08:00:00Z',
	});
	assert.deepEqual(proposals.inbox.kinds, ['notice_proposal', 'notice_approved', 'notice_declined']);
	const app = await openElderPhone(t, {
		answers: {
			inbox: { items: proposals.inbox.kinds.map((kind) => item(`item-${kind}`, kind, kind)), unreadCount: 0, version: 'a'.repeat(64) },
		},
	});
	for (const [index, kind] of proposals.inbox.kinds.entries()) {
		app.show('inbox');
		await settle();
		const row = app.doc.querySelector(`[data-clm-inbox-id="item-${kind}"]`);
		assert.equal(row.querySelector('.clm-inbox-category').textContent, 'Notice board');
		app.site.notices = [...app.site.notices, notice(`approved-${index}`, `Approved ${index}`)];
		const before = app.requests.length;
		await app.withList(() => row.click());
		assert.deepEqual(app.requests.slice(before).map(({ route }) => route), ['messages', PROPOSALS], 'each is read once');
		assert.equal(app.cards().length, index + 2);
		assert.equal(app.doc.activeElement.id, 'clm-participant-title');
		// The Coordinator's publisher phone cannot approve what waits.
		assert.equal(app.said().includes('This request cannot be answered on this connection.'), kind === 'notice_proposal');
	}
});

const VISIT = { eventId: 'visit-1', label: 'Circuit Overseer visit', overseerName: 'Tomas Berg', publicTalkTitle: null, concludingTalkTitle: 'Keep Strong', closingSongNumber: 54, watchtowerMinutes: 30, talkId: null };
const scheduleText = (app) => [...app.doc.querySelectorAll('#clm-schedule-content .clm-schedule-card')].map((card) => card.textContent);

test('the conductor of the Watchtower study is on the Schedule, and his part on the Overview opens at him', async (t) => {
	const own = part('talk:2030-01-13:watchtower_conductor', '2030-01-13', 'Watchtower study', { type: 'public_talk', role: 'watchtower_conductor', roleLabel: 'Watchtower conductor' });
	const app = await openApp(t, { answers: {
		assignments: assignmentsAnswer({ items: [own] }),
		schedule: { ...scheduleFixture, weekends: [{ date: '2030-01-13', circuitVisit: null, conductor: { participantId: 'participant-self', name: 'Thandi Test' } }] },
	} });
	assert.match(app.overview.textContent, /Watchtower study.*Watchtower conductor/s, 'called by the study, not by a talk');
	assert.doesNotMatch(app.overview.textContent, /Public talk: Watchtower study/);
	app.control('see-schedule').click();
	const marked = () => app.doc.querySelector('#clm-schedule-content .clm-schedule-highlight');
	await waitFor(() => marked() !== null, 'his row');
	assert.equal(marked().dataset.clmScheduleAnchor, 'talk:2030-01-13:watchtower_conductor');
	assert.match(marked().textContent, /Watchtower conductor.*Thandi Test/s);
	const talk = scheduleText(app).find((text) => text.includes('A Hope for the Future'));
	assert.ok(talk.includes('Watchtower conductor'), 'on the card of that weekend\'s talk');
	assert.doesNotMatch(talk, /Concluding talk|Watchtower study/);
	// Another page ends the highlight, and its timer with it.
	app.show('overview');
	assert.equal(marked(), null);
	await app.close();
});

test('a circuit overseer\'s weekend shows his talks, the 30-minute study and the song, with or without a planned talk', async (t) => {
	const weekend = { date: '2030-01-13', circuitVisit: VISIT, conductor: { participantId: 'p-ben', name: 'Ben Regular' } };
	// WordPress sends a publisher the circuit overseer's talk in place of one that has to be moved.
	const his = { ...scheduleFixture.publicTalks[0], title: 'Title to be announced', talkNumber: null, speakerName: 'Tomas Berg', watchtowerReaderParticipantId: null, watchtowerReaderName: null, songNumber: null, hospitality: null };
	for (const publicTalks of [[his], []]) {
		const app = await openApp(t, { answers: { schedule: { ...scheduleFixture, publicTalks, weekends: [weekend] } } });
		app.show('schedule');
		await waitFor(() => scheduleText(app).some((text) => text.includes('Concluding talk')), 'the weekend');
		const card = scheduleText(app).find((text) => text.includes('Concluding talk'));
		for (const words of ['Circuit overseer visit this week.', 'Title to be announced', 'Tomas Berg', '30 minutes', 'Ben Regular', 'Keep Strong — Tomas Berg', 'Song 54']) {
			assert.ok(card.includes(words), `${words} in ${card}`);
		}
		assert.doesNotMatch(card, /Watchtower reader/, 'nobody is named as the reader, and none is needed');
		assert.equal(card.includes('Chairman'), publicTalks.length > 0);
		await app.close();
	}
});

test('a schedule from an older WordPress has no conductor', async (t) => {
	const { weekends, ...older } = scheduleFixture;
	assert.deepEqual(weekends, []);
	const app = await openApp(t, { answers: { schedule: older } });
	app.show('schedule');
	await waitFor(() => scheduleText(app).length > 0, 'the schedule');
	assert.doesNotMatch(app.doc.querySelector('#clm-schedule-content').textContent, /Watchtower conductor/);
	await app.close();
});

test('filtering the notice board by category announces the count without moving focus', async (t) => {
	const app = await openApp(t, {
		hash: '#messages',
		answers: {
			messages: board(
				notice('notice-1', 'Accounts'),
				notice('notice-2', 'Assembly'),
				notice('notice-3', 'A letter', { category: 'letters' })
			),
		},
	});
	const chip = (key) => app.notices.querySelector(`[data-clm-overview-control="notices-${key}"]`);
	await waitFor(() => chip('letters') !== null, 'the category chips');
	assert.doesNotMatch(app.announced(), /notice/i);

	chip('letters').focus();
	chip('letters').click();
	assert.equal(app.announced(), '1 Letters notice shown.');
	assert.equal(app.doc.activeElement, chip('letters'));

	// Clicking the already active category stays silent.
	app.doc.querySelector('#clm-app-announcer').textContent = '';
	chip('letters').click();
	assert.equal(app.announced(), '');
	assert.equal(app.doc.activeElement, chip('letters'));

	chip('general').focus();
	chip('general').click();
	assert.equal(app.announced(), '2 General notices shown.');
	assert.equal(app.doc.activeElement, chip('general'));

	chip('all').focus();
	chip('all').click();
	assert.equal(app.announced(), '3 notices shown.');
	assert.equal(app.doc.activeElement, chip('all'));
	await app.close();
});

/* ------------------------------------------------------------------ */
/* The request to look at the family's emergency information           */
/* (contracts/fixtures/mobile-emergency-info-request-v1.json).         */
/* ------------------------------------------------------------------ */

const emergencyRequestContract = fixture('mobile-emergency-info-request-v1.json');
const emergencyRequest = emergencyRequestContract.me.emergencyInfoRequest;
// The family's record as it was before the request, which it answers for.
const familyRecord = {
	...fixture('mobile-self-emergency-info-v1.json').response,
	updatedAt: emergencyRequestContract.confirmRequest.expectedUpdatedAt,
};
const emergencyInbox = (readAt = null) => ({
	items: [{ id: 'notif-emergency-1', occurrenceDate: null, previousDate: null, month: null, year: null, createdAt: '2030-01-07T08:00:00Z', readAt, ...emergencyRequestContract.inboxItem }],
	unreadCount: readAt ? 0 : 1,
	version: (readAt ? 'b' : 'a').repeat(64),
});

/** The page of somebody whose family is asked; `emergency` has what the tests look at and tap. */
async function openAskedApp(t, { request = emergencyRequest, answers = {}, ...options } = {}) {
	const app = await openApp(t, {
		me: request ? { emergencyInfoRequest: request } : {},
		answers: {
			'self-emergency-info': familyRecord,
			'self-emergency-info/confirm': emergencyRequestContract.confirmResponse,
			...answers,
		},
		...options,
	});
	const card = () => app.overview.querySelector('[data-clm-emergency-request]');
	const shown = (text) => {
		const button = buttonNamed(app.dialog(), text);
		return button && !button.closest('[hidden]') ? button : null;
	};
	return Object.assign(app, {
		card,
		shown,
		phone: () => app.dialog().querySelector('input[type="tel"]'),
		async openCard() {
			card().querySelector('button').click();
			await waitFor(() => app.dialog()?.querySelector('form'), 'the form');
		},
		type(box, value) {
			box.value = value;
			box.dispatchEvent(new app.dom.window.Event('input', { bubbles: true }));
		},
		save: () => app.dialog().querySelector('form').dispatchEvent(new app.dom.window.Event('submit', { bubbles: true, cancelable: true })),
		sent: (method, route) => app.requests.filter((sent) => sent.method === method && sent.route === route),
	});
}

test('the Overview shows the elders\' message about the family\'s emergency info, and its button opens the form', async (t) => {
	const app = await openAskedApp(t);
	const card = app.card();
	assert.ok(card, 'the card is on the Overview');
	assert.equal(card.querySelector('h2').textContent, 'Review family emergency info');
	assert.deepEqual([...card.querySelectorAll('p')].map((node) => node.textContent), [emergencyRequest.message, 'Family: Example family']);
	assert.deepEqual([...card.querySelectorAll('button')].map((node) => node.textContent), ['Review emergency info']);
	const used = new Set([card, ...card.querySelectorAll('[class]')].flatMap((node) => [...node.classList]));
	assert.deepEqual([...used].filter((name) => !new RegExp(`\\.${name}(?![\\w-])`).test(css)), [], 'each class is in the stylesheet');

	await app.openCard();
	assert.equal(app.dialog().querySelector('h2').textContent, 'Family emergency info');
	assert.ok(app.shown('Still up to date'));
	closeDialog(app);
	assert.equal(app.doc.activeElement, app.control('emergency-info-request'));
});

test('"Still up to date" answers for the family: the card and the notice go, and a later save names the new version', async (t) => {
	let app = null;
	app = await openAskedApp(t, {
		answers: {
			// WordPress marks the notice read once the family has answered.
			inbox: () => emergencyInbox(app?.sent('POST', 'self-emergency-info/confirm').length ? '2030-01-07T09:12:44Z' : null),
			'self-emergency-info': (sent) => {
				if (sent.method === 'GET') return familyRecord;
				// WordPress refuses any version but the one its answer to the confirmation named.
				if (sent.body.expectedUpdatedAt !== emergencyRequestContract.confirmResponse.updatedAt) {
					return json({ code: 'clm_stale_row', message: 'Someone else changed this.' }, 409);
				}
				return { ...familyRecord, payload: { ...familyRecord.payload, contactPhone: sent.body.contactPhone }, updatedAt: '2030-01-07 09:20:00' };
			},
		},
	});
	const badge = app.doc.querySelector('#clm-inbox-badge');
	assert.equal(badge.hidden, false);
	await app.openCard();
	app.shown('Still up to date').click();
	await waitFor(() => /confirmed as up to date/.test(app.dialog().textContent), 'the thanks');
	assert.deepEqual(app.sent('POST', 'self-emergency-info/confirm').map((sent) => sent.body), [emergencyRequestContract.confirmRequest]);
	assert.equal(app.card(), null);
	assert.equal(app.shown('Still up to date'), null);
	await settle();
	assert.equal(badge.hidden, true, 'the Inbox was read again');

	app.type(app.phone(), '082 555 0000');
	app.save();
	await waitFor(() => /Family emergency info saved\./.test(app.dialog().textContent), 'the save');
	assert.deepEqual(app.sent('PUT', 'self-emergency-info').map((sent) => sent.body.expectedUpdatedAt), [emergencyRequestContract.confirmResponse.updatedAt]);
	assert.equal(app.phone().value, '082 555 0000');
});

test('"Still up to date" is only offered while nothing in the form was changed', async (t) => {
	const app = await openAskedApp(t);
	await app.openCard();
	const asSaved = app.phone().value;
	app.type(app.phone(), '082 555 0000');
	assert.equal(app.shown('Still up to date'), null, 'a correction is saved, never dropped');
	app.type(app.phone(), asSaved);
	assert.ok(app.shown('Still up to date'));
});

test('a save that failed leaves both buttons of the family form working, and one that did not answers the request', async (t) => {
	let fail = true;
	const app = await openAskedApp(t, {
		answers: {
			'self-emergency-info': (sent) => {
				if (sent.method === 'GET') return familyRecord;
				return fail ? json({ code: 'clm_busy', message: 'Try again in a moment.' }, 503) : { ...familyRecord, updatedAt: '2030-01-07 09:20:00' };
			},
		},
	});
	await app.openCard();
	app.save();
	await waitFor(() => app.dialog().querySelector('.clm-app-notice[tabindex="-1"]').textContent !== '', 'the refusal');
	await settle();
	assert.equal(app.shown('Still up to date').disabled, false);
	assert.equal(app.shown('Save emergency info').disabled, false);
	assert.ok(app.card());

	fail = false;
	app.save();
	await waitFor(() => /Family emergency info saved\./.test(app.dialog().textContent), 'the save');
	assert.equal(app.card(), null);
	assert.equal(app.shown('Still up to date'), null);
});

test('a profile asked for before the family answered does not bring the card back, a new request does', async (t) => {
	const app = await openAskedApp(t);
	const asked = app.all.me;
	let release = null;
	app.all.me = async () => {
		await new Promise((resolve) => { release = resolve; });
		return asked;
	};
	await app.openCard();
	await app.tapRefresh();
	await waitFor(() => release !== null, 'the profile to be asked for');
	app.shown('Still up to date').click();
	await waitFor(() => app.card() === null, 'the card to go');
	release();
	await waitFor(() => !app.doc.querySelector('#clm-refresh').disabled, 'the refresh to end');
	await settle();
	assert.equal(app.card(), null, 'the older answer still named the request');
	closeDialog(app);

	const { emergencyInfoRequest, ...notAsked } = asked;
	app.all.me = notAsked;
	await app.refresh();
	assert.equal(app.card(), null);
	app.all.me = { ...asked, emergencyInfoRequest: { ...emergencyInfoRequest, revision: 3, requestedAt: '2030-01-08 08:00:00', message: 'Please look once more.' } };
	await app.refresh();
	assert.match(app.card().textContent, /Please look once more\./);
});

test('somebody else in the family was first: it is said, and what they saved is shown', async (t) => {
	let answered = false;
	const app = await openAskedApp(t, {
		answers: {
			'self-emergency-info': () => (answered ? { ...familyRecord, updatedAt: '2030-01-07 08:30:00' } : familyRecord),
			'self-emergency-info/confirm': () => {
				answered = true;
				return json({ code: 'clm_stale_row', message: 'Someone else changed this.' }, 409);
			},
		},
	});
	await app.openCard();
	app.shown('Still up to date').click();
	await waitFor(() => /Your family has answered already/.test(app.dialog().textContent), 'the explanation');
	assert.equal(app.card(), null);
	assert.equal(app.shown('Still up to date'), null);
});

test('the Inbox notice about the family\'s emergency info opens the form, also when the request came after the start', async (t) => {
	const app = await openAskedApp(t, { request: null, answers: { inbox: emergencyInbox(), 'inbox/notif-emergency-1/read': emergencyInbox('2030-01-07T09:00:00Z') } });
	assert.equal(app.card(), null);
	app.all.me = { ...app.all.me, emergencyInfoRequest: emergencyRequest };
	app.show('inbox');
	const inbox = app.doc.querySelector('#clm-inbox-content');
	await waitFor(() => inbox.querySelector('.clm-inbox-item'), 'the Inbox');
	assert.equal(inbox.querySelector('.clm-inbox-category').textContent, 'Emergency');
	inbox.querySelector('.clm-inbox-item').click();
	await waitFor(() => app.dialog()?.querySelector('form'), 'the form');
	assert.ok(app.shown('Still up to date'), 'the request was looked up too');
	assert.ok(app.card());
	closeDialog(app);
	assert.ok(app.overview.closest('[hidden]') === null, 'over the Overview');
});

for (const [name, request] of [['no request', null], ['a request that is not the contract\'s', { ...emergencyRequest, revision: '2' }]]) {
	test(`with ${name} the Overview has no emergency info card, and the form nothing to confirm`, async (t) => {
		const app = await openAskedApp(t, { request });
		assert.equal(app.card(), null);
		await app.open('emergency-info');
		await waitFor(() => app.dialog()?.querySelector('form'), 'the form');
		assert.equal(app.shown('Still up to date'), null);
	});
}

test('a family without a record is asked to enter one, and there is nothing to confirm yet', async (t) => {
	const app = await openAskedApp(t, {
		request: { ...emergencyRequest, hasRecord: false },
		answers: { 'self-emergency-info': { ...familyRecord, hasRecord: false, payload: null, updatedAt: null } },
	});
	assert.equal(app.card().querySelector('h2').textContent, 'Enter family emergency info');
	assert.equal(app.control('emergency-info-request').textContent, 'Enter emergency info');
	await app.openCard();
	assert.equal(app.shown('Still up to date'), null);
	assert.ok(app.shown('Save emergency info'));
});

test('over the saved copy nobody is asked for the family\'s emergency info: answering needs WordPress', async (t) => {
	const app = await openAskedApp(t);
	assert.ok(app.card());
	app.all.me = noNetwork;
	app.all.assignments = noNetwork;
	await app.tapRefresh();
	await waitFor(() => app.card() === null, 'the saved copy');
	assert.equal(app.reads('self-emergency-info'), 0);
});

/** The same page with a WordPress that keeps the family's record, and the version of it that a save must name. */
async function openAskedSite(t) {
	const site = familyRecordSite(familyRecord);
	const answer = (sent) => {
		const { body, status } = site.answer(sent);
		return json(body, status);
	};
	const app = await openAskedApp(t, {
		answers: {
			'self-emergency-info': answer,
			'self-emergency-info/confirm': answer,
			inbox: () => emergencyInbox(site.answered ? '2030-01-07T09:12:44Z' : null),
		},
	});
	const badge = app.doc.querySelector('#clm-inbox-badge');
	assert.equal(badge.hidden, false, 'the bell counts the notice');
	return Object.assign(app, {
		site,
		badge,
		notes: () => app.dialog().querySelector('textarea'),
		email: () => app.dialog().querySelector('input[type="email"]'),
		said: () => app.dialog().querySelector('.clm-app-notice[tabindex="-1"]').textContent,
		/** The next request to this route is taken by WordPress, and its answer is lost. */
		loseNextAnswer(route, method) {
			const known = app.all[route];
			app.all[route] = (sent) => {
				if (sent.method !== method) return known(sent);
				app.all[route] = known;
				known(sent);
				return noNetwork();
			};
		},
	});
}

test('a save that went through takes the card and the notice in the bell away', async (t) => {
	const app = await openAskedSite(t);
	await app.openCard();
	app.type(app.phone(), '082 555 0000');
	app.save();
	await waitFor(() => app.said() === 'Family emergency info saved.', 'the save');
	assert.deepEqual(app.site.saves, [familyRecord.updatedAt]);
	assert.equal(app.card(), null);
	await settle();
	assert.equal(app.badge.hidden, true);
});

for (const refreshed of [false, true]) {
	test(`what was typed is saved when somebody else in the family only confirmed the record meanwhile${refreshed ? ', also when a refresh took the card away' : ''}`, async (t) => {
		const app = await openAskedSite(t);
		await app.openCard();
		app.type(app.phone(), '082 555 0000');
		app.type(app.notes(), 'The spare key is at number 9.');
		app.site.confirm();
		if (refreshed) {
			app.all.me = { ...app.all.me, emergencyInfoRequest: undefined };
			await app.refresh();
			assert.equal(app.card(), null);
			assert.equal(app.phone().value, '082 555 0000');
		}
		const confirmed = app.site.record().updatedAt;
		app.save();
		await waitFor(() => app.said() === 'Family emergency info saved.', 'the save');
		assert.deepEqual(app.site.saves, [familyRecord.updatedAt, confirmed], 'sent once more, under the new version');
		assert.equal(app.site.record().payload.contactPhone, '082 555 0000');
		assert.equal(app.site.record().payload.additionalNotes, 'The spare key is at number 9.');
		assert.deepEqual([app.phone().value, app.notes().value], ['082 555 0000', 'The spare key is at number 9.']);
		assert.equal(app.card(), null);
		await settle();
		assert.equal(app.badge.hidden, true, 'the bell no longer counts the notice');
	});
}

test('details that somebody else really changed are never written over: they are shown, and it is said that the typing is gone', async (t) => {
	const app = await openAskedSite(t);
	await app.openCard();
	app.type(app.phone(), '082 555 0000');
	app.site.change({ contactPhone: '082 555 0111' });
	app.save();
	await waitFor(() => app.said() !== '', 'the refusal');
	assert.match(app.said(), /changed meanwhile, so what you typed was not saved\. The form now shows the saved details\./);
	assert.equal(app.phone().value, '082 555 0111');
	assert.deepEqual(app.site.saves, [familyRecord.updatedAt], 'sent once');
	assert.equal(app.site.record().payload.contactPhone, '082 555 0111');
	assert.equal(app.card(), null, 'the family has answered');

	// Typed again, it is saved over what the form shows.
	app.type(app.phone(), '082 555 0000');
	app.save();
	await waitFor(() => app.said() === 'Family emergency info saved.', 'the save');
	assert.equal(app.site.record().payload.contactPhone, '082 555 0000');
});

test('a record that was deleted meanwhile is not saved again by itself, and it is said that the typing is gone', async (t) => {
	const app = await openAskedSite(t);
	await app.openCard();
	app.type(app.phone(), '082 555 0000');
	app.site.remove();
	app.save();
	await waitFor(() => app.said() !== '', 'the refusal');
	assert.equal(app.said(), 'The saved details were deleted meanwhile, so what you typed was not saved. Enter the details again if they are still needed.');
	assert.equal(app.phone().value, '');
	assert.deepEqual(app.site.saves, [familyRecord.updatedAt], 'sent once');
	assert.equal(app.site.record().hasRecord, false);
	assert.ok(app.card(), 'the elders still ask');
});

test('a change typed after a confirmation whose answer was lost is saved', async (t) => {
	const app = await openAskedSite(t);
	await app.openCard();
	app.loseNextAnswer('self-emergency-info/confirm', 'POST');
	app.shown('Still up to date').click();
	await waitFor(() => app.said() !== '', 'the lost answer');
	assert.ok(app.site.answered);

	app.type(app.phone(), '082 555 0000');
	app.save();
	await waitFor(() => app.said() === 'Family emergency info saved.', 'the save');
	assert.equal(app.site.record().payload.contactPhone, '082 555 0000');
	assert.equal(app.phone().value, '082 555 0000');
	assert.equal(app.card(), null);
});

test('a save whose answer was lost is not called unsaved when it is sent again', async (t) => {
	const app = await openAskedSite(t);
	await app.openCard();
	// WordPress keeps both in its own way, and that is no change by somebody else.
	app.type(app.phone(), '082  555 0000');
	app.type(app.email(), 'Family@Example.com');
	app.loseNextAnswer('self-emergency-info', 'PUT');
	app.save();
	await waitFor(() => app.said() !== '', 'the lost answer');
	app.save();
	await waitFor(() => app.said() === 'Family emergency info saved.', 'the save');
	assert.deepEqual([app.phone().value, app.email().value], ['082 555 0000', 'family@example.com']);
	assert.equal(app.card(), null);
	await settle();
	assert.equal(app.badge.hidden, true);
});

test('what is typed after a save whose answer was lost is saved too', async (t) => {
	const app = await openAskedSite(t);
	await app.openCard();
	app.type(app.phone(), '082 555 0000');
	app.loseNextAnswer('self-emergency-info', 'PUT');
	app.save();
	await waitFor(() => app.said() !== '', 'the lost answer');
	app.type(app.notes(), 'The spare key is at number 9.');
	app.save();
	await waitFor(() => app.said() === 'Family emergency info saved.', 'the save');
	assert.equal(app.site.record().payload.contactPhone, '082 555 0000');
	assert.equal(app.site.record().payload.additionalNotes, 'The spare key is at number 9.');
	assert.equal(app.notes().value, 'The spare key is at number 9.');
});

test('"Still up to date" after a save whose answer was lost shows what is saved, not the form as it was', async (t) => {
	const app = await openAskedSite(t);
	await app.openCard();
	const before = app.phone().value;
	app.type(app.phone(), '082 555 0000');
	app.loseNextAnswer('self-emergency-info', 'PUT');
	app.save();
	await waitFor(() => app.said() !== '', 'the lost answer');
	app.type(app.phone(), before);
	app.shown('Still up to date').click();
	await waitFor(() => /This is what is saved now/.test(app.said()), 'the answer');
	assert.equal(app.phone().value, '082 555 0000');
});

test('when the saved record cannot be read after a refusal, the typing stays and Save works again', async (t) => {
	const app = await openAskedSite(t);
	await app.openCard();
	app.type(app.phone(), '082 555 0000');
	app.site.confirm();
	const known = app.all['self-emergency-info'];
	app.all['self-emergency-info'] = (sent) => (sent.method === 'GET' ? noNetwork() : known(sent));
	app.save();
	await waitFor(() => app.said() !== '', 'the refusal');
	assert.equal(app.said(), 'This save did not go through. What you typed is still here. Press Save emergency info again.');
	assert.equal(app.phone().value, '082 555 0000');

	app.all['self-emergency-info'] = known;
	app.save();
	await waitFor(() => app.said() === 'Family emergency info saved.', 'the save');
	assert.equal(app.site.record().payload.contactPhone, '082 555 0000');
});

const maintenanceFixture = fixture('mobile-maintenance-v1.json');
const maintenanceAnswers = { maintenance: maintenanceFixture.overview, 'maintenance/candidates': maintenanceFixture.candidates };

for (const keepCopy of [true, false]) {
	test(`repair notes typed on a task card outlive a refresh that failed, ${keepCopy ? 'over' : 'without'} a saved copy`, async (t) => {
		const app = await openApp(t, { me: { maintenance: true }, answers: maintenanceAnswers, keepCopy });
		const page = app.doc.querySelector('#clm-maintenance-content');
		const notes = () => page.querySelector('[data-clm-maint-key="repair-notes"]');
		await app.open('maintenance');
		page.querySelector('[data-clm-maint-key="open:asg-1"]').click();
		notes().value = 'The example gate squeaks.';
		notes().dispatchEvent(new app.dom.window.Event('input'));
		app.show('overview');
		const { assignments } = app.all;
		app.all.assignments = failed;
		await app.tapRefresh();
		await waitFor(() => page.textContent === '', 'the refresh to fail');
		await settle();
		app.all.assignments = assignments;
		await app.refresh();
		await app.open('maintenance');
		assert.equal(notes().value, 'The example gate squeaks.');

		// WordPress says that he has no card any more: nothing is kept.
		app.all.me = { ...app.all.me, maintenance: false };
		app.show('overview');
		await app.refresh();
		app.all.me = { ...app.all.me, maintenance: true };
		await app.refresh();
		await app.open('maintenance');
		assert.equal(notes(), null);
	});
}

test('the message of somebody\'s first task card opens it, and one that is gone is said to be', async (t) => {
	const item = { ...fixture('mobile-inbox-v1.json').inbox.items[1], id: 'item-task', kind: 'maintenance_assigned', category: 'maintenance', targetTab: 'assignments', title: 'Maintenance task assigned', body: 'Example gate check', occurrenceDate: null, readAt: '2030-01-09T08:00:00Z' };
	const app = await openApp(t, { answers: { ...maintenanceAnswers, inbox: { items: [item], unreadCount: 0, version: 'a'.repeat(64) } } });
	app.show('inbox');
	await settle();
	const row = () => app.doc.querySelector('[data-clm-inbox-id="item-task"]');
	row().click();
	await settle();
	assert.equal(app.title(), 'Inbox');
	assert.ok(app.said().includes('You have no task cards right now.'));
	app.all.me = failed;
	row().click();
	await settle();
	assert.ok(!app.said().includes('You have no task cards right now.'), 'no answer is not a no');
	app.all.me = { deviceId: 'new-device', mode: 'participant', scopes: ['session:self', 'assignments:self'], participant: { participantId: 'participant-self', displayName: 'Thandi Test' }, maintenance: true };
	row().click();
	await settle();
	assert.equal(app.title(), 'Maintenance');
	assert.ok(app.doc.querySelector('#clm-maintenance-content [data-clm-maint-key="open:asg-1"]'));
	assert.ok(!app.said().includes('Loading task cards'));
});

test('a message about a task card opens exactly that card; without the card the list, with a message', async (t) => {
	const item = { ...fixture('mobile-inbox-v1.json').inbox.items[1], id: 'item-task', kind: 'maintenance_assigned', category: 'maintenance', targetTab: 'assignments', title: 'Maintenance task assigned', body: 'Example gate check', occurrenceDate: null, readAt: '2030-01-09T08:00:00Z', assignmentId: 'asg-1' };
	const gone = { ...item, id: 'item-gone', assignmentId: 'asg-gone' };
	const app = await openApp(t, { me: { maintenance: true }, answers: { ...maintenanceAnswers, inbox: { items: [item, gone], unreadCount: 0, version: 'a'.repeat(64) } } });
	const page = app.doc.querySelector('#clm-maintenance-content');
	const press = async (id) => {
		app.show('inbox');
		await settle();
		app.doc.querySelector(`[data-clm-inbox-id="${id}"]`).click();
		await settle();
	};
	await press('item-task');
	assert.equal(app.title(), 'Maintenance');
	assert.equal(app.doc.activeElement.textContent, 'Example gate check (EX-02)');
	assert.ok(page.contains(app.doc.activeElement));
	await press('item-gone');
	assert.ok(page.querySelector('[data-clm-maint-key="open:asg-1"]'));
	assert.ok(app.said().includes('That task card is not here any more.'));
});

test('the Inbox is read again once a helper request is answered', async (t) => {
	const item = { ...fixture('mobile-inbox-v1.json').inbox.items[1], id: 'item-help', kind: 'maintenance_helper_request', category: 'maintenance', targetTab: 'assignments', title: 'Helpers requested', body: 'Example gate check', occurrenceDate: null, readAt: null };
	const app = await openApp(t, {
		me: { maintenance: true },
		answers: { ...maintenanceAnswers, inbox: { items: [item], unreadCount: 1, version: 'a'.repeat(64) }, 'maintenance/helper-requests/req-1/handle': {} },
	});
	await app.open('maintenance');
	const page = app.doc.querySelector('#clm-maintenance-content');
	page.querySelector('[data-clm-maint-key="tab:manage"]').click();
	await settle();
	const before = app.reads('inbox');
	assert.ok(before > 0);
	app.all.inbox = { items: [], unreadCount: 0, version: 'b'.repeat(64) };
	page.querySelector('[data-clm-maint-key="approve:req-1"]').click();
	await waitFor(() => app.reads('inbox') === before + 1, 'the Inbox to be read again');
	await settle();
});
