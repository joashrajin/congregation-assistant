// Node-native JSDOM tests (the filename keeps them out of Vitest) for fixes from the review of
// the web app parity PRs (#447 to #450) in the participant shell: its dialogs (Away dates,
// "Can't do this part?", Family emergency info) and the Report view's hours.
import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { performance } from 'node:perf_hooks';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

import { SELF_EMERGENCY_ADDRESS_FIELDS, SELF_EMERGENCY_FIELDS } from '../assets/participant-web-core-v1.mjs';

const origin = 'https://example.test';
const itemId = 'meeting:part-self-1';
const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const territoryFixture = fixture('mobile-territory-servant-v1.json');
const emergencyFixture = fixture('mobile-self-emergency-info-v1.json');
const reportsFixture = fixture('mobile-self-reports-v1.json');

/** The page as WordPress serves it (templates/participant-web-app.php), without the script. */
function shellMarkup() {
	const template = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
	const values = {
		rest_root: `${origin}/wp-json/clm-mobile/v1/`,
		app_url: `${origin}/clm/app/`,
		service_worker_url: `${origin}/clm/app/service-worker`,
		version: '0.1.229',
	};
	return template.slice(template.indexOf('<body>') + 6, template.indexOf('</body>'))
		.replace(/<\?php\s+esc_(?:html|attr)_e\(\s*'((?:[^'\\]|\\.)*)',\s*'clm-overseer-suite'\s*\);\s*\?>/g, (_, text) => text.replace(/\\'/g, "'"))
		.replace(/<\?php\s+echo\s+esc_(?:url|attr)\(\s*\$(\w+)\s*\);\s*\?>/g, (_, name) => values[name] ?? '')
		.replace(/<\?php[\s\S]*?\?>/g, '')
		.replace(/<script[\s\S]*?<\/script>/g, '');
}

/** The browser's IndexedDB as the shell uses it, in memory. */
function createIndexedDb(initialRecord) {
	const databases = new Map();
	const store = (dbName, storeName) => {
		if (!databases.has(dbName)) databases.set(dbName, new Map());
		const stores = databases.get(dbName);
		if (!stores.has(storeName)) stores.set(storeName, new Map());
		return stores.get(storeName);
	};
	store('clm-participant-web-v1', 'state').set('connection', initialRecord);
	const database = (dbName) => ({
		close() {},
		createObjectStore(name) {
			store(dbName, name);
		},
		objectStoreNames: { contains: (name) => databases.get(dbName)?.has(name) ?? false },
		transaction(storeName) {
			const records = store(dbName, storeName);
			let finished = false;
			const transaction = {
				oncomplete: null,
				onerror: null,
				onabort: null,
				objectStore() {
					const finish = () => {
						if (finished) return;
						finished = true;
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
		setConnection(record) {
			store('clm-participant-web-v1', 'state').set('connection', record);
		},
	};
}

/** A saved participant connection, its login encrypted as the shell keeps it. */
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

/** WordPress's own refusal of a refresh: the device was disconnected there. */
function authFailed() {
	return json({ code: 'clm_mobile_auth_failed', message: 'Mobile authentication failed.' }, 401);
}

function deferred() {
	let resolve;
	const promise = new Promise((done) => {
		resolve = done;
	});
	return { promise, resolve };
}

async function waitFor(predicate, description) {
	const deadline = performance.now() + 20_000;
	while (!predicate()) {
		if (performance.now() >= deadline) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function assignmentsAnswer({ notices = [] } = {}) {
	return {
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
				occurrenceDate: '2030-01-10',
				type: 'meeting_part',
				title: 'Bible reading',
				role: 'reader',
				roleLabel: 'Reader',
				status: 'active',
				contextLabel: null,
				previousDate: null,
				rescheduled: false,
				circuitVisit: false,
				bucket: 'thisWeek',
				revision: 'b'.repeat(64),
			}],
		},
		selfService: {
			today: '2030-01-07',
			awayDates: true,
			noticeMinDays: 3,
			reasonMaxLength: 200,
			noticeTargets: { [itemId]: { until: '2030-01-07' } },
			notices,
		},
	};
}

const awayDates = { today: '2030-01-07', latestStart: '2032-01-07', maxLengthDays: 366, noteMaxLength: 200, canAdd: true, periods: [] };

/**
 * The shell on the page, connected and showing the Overview. answer(request) answers a signed
 * request ({route, method, body, deviceId}); undefined falls back to the usual reads. With
 * serviceWorker, the page has one, and openInbox() is a notification tapped meanwhile.
 */
async function openShell(t, { answer = () => undefined, notices = [], prefix, serviceWorker = false }) {
	const dom = new JSDOM(`<!doctype html><html><body>${shellMarkup()}</body></html>`, { url: `${origin}/clm/app/` });
	const doc = dom.window.document;
	const indexedDb = createIndexedDb(await connectedRecord());
	const requests = [];
	const browserNavigator = { standalone: true };
	const workerMessages = [];
	if (serviceWorker) {
		browserNavigator.serviceWorker = {
			addEventListener(type, handler) {
				if (type === 'message') workerMessages.push(handler);
			},
			ready: Promise.resolve(null),
			register: async () => ({}),
		};
	}
	const globals = {
		crypto: webcrypto,
		document: doc,
		fetch: async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const request = {
				route,
				method: options.method || 'GET',
				body: options.body ? JSON.parse(String(options.body)) : null,
				deviceId: options.headers?.['X-CLM-Device-ID'] ?? null,
			};
			requests.push(request);
			const answered = await answer(request);
			if (answered !== undefined) return answered;
			if (route === 'me') {
				return json({
					deviceId: 'new-device',
					mode: 'participant',
					scopes: ['session:self', 'assignments:self'],
					participant: { participantId: 'participant-1', displayName: 'Thandi Test' },
				});
			}
			if (route === 'assignments') return json(assignmentsAnswer({ notices }));
			if (route === 'messages') return json({ messages: [] });
			if (route === 'hall-duties') return json({}, 404);
			if (route === 'territory-servant') return json(territoryFixture.notServant);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'away-dates') return json(awayDates);
			if (route === 'self-emergency-info') return json(emergencyFixture.response);
			if (route === 'reports') return json(reportsFixture.overview);
			if (route === 'disconnect') return json({ success: true });
			throw new Error(`Unexpected request: ${request.method} ${route}`);
		},
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLElement: dom.window.HTMLElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		indexedDB: indexedDb,
		navigator: browserNavigator,
		window: {
			addEventListener() {},
			clearTimeout,
			confirm: () => true,
			crypto: webcrypto,
			indexedDB: indexedDb,
			localStorage: dom.window.localStorage,
			location: new URL(`${origin}/clm/app/`),
			matchMedia: () => ({ matches: true }),
			navigator: browserNavigator,
			scrollTo() {},
			sessionStorage: dom.window.sessionStorage,
			setTimeout,
		},
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, value, writable: true });
	}
	const directory = await mkdtemp(join(tmpdir(), prefix));
	t.after(async () => {
		for (const [name, descriptor] of previous) {
			if (descriptor === null) delete globalThis[name];
			else Object.defineProperty(globalThis, name, descriptor);
		}
		await rm(directory, { force: true, recursive: true });
		dom.window.close();
	});
	await Promise.all([
		copyFile(new URL('../assets/participant-web-app.mjs', import.meta.url), join(directory, 'participant-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	await import(pathToFileURL(join(directory, 'participant-web-app.mjs')).href);
	const message = doc.querySelector('#clm-app-message');
	const subtitle = doc.querySelector('#clm-participant-subtitle');
	const toastText = doc.querySelector('#clm-app-toast-text');
	await waitFor(() => subtitle.textContent.includes('Updated'), 'the Overview to load');
	// What the service worker posts when a notification is tapped while the app is open.
	const openInbox = () => {
		assert.ok(workerMessages.length > 0, 'the shell listens to its service worker');
		for (const handler of workerMessages) handler({ data: { type: 'clm-open-inbox' } });
	};
	return { dom, doc, indexedDb, message, subtitle, toastText, openInbox, requests };
}

function buttonNamed(root, text) {
	return [...root.querySelectorAll('button')].find((button) => button.textContent === text) ?? null;
}

function openDialog(doc) {
	return doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
}

function dialogNotice(dialog) {
	return dialog.querySelector('.clm-app-notice[tabindex="-1"]');
}

function submit(dom, form) {
	form.dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
}

function inputLabelled(dialog, label, within = dialog) {
	const wrap = [...within.querySelectorAll('label.clm-app-field')].find((node) => node.firstChild?.textContent === label);
	assert.ok(wrap, `a box labelled ${label}`);
	return wrap.querySelector('input, textarea');
}

/** Opens More and gives one of its rows, by its data-clm-more-target. */
function rowOfMore(shell, target) {
	shell.doc.querySelector('[data-clm-view="more"]').click();
	const row = shell.doc.querySelector(`#clm-more-content [data-clm-more-target="${target}"]`);
	assert.ok(row, `More has ${target}`);
	return row;
}

async function openEmergencyDialog(shell) {
	rowOfMore(shell, 'emergency-info').click();
	await waitFor(() => !openDialog(shell.doc)?.textContent.includes('Loading family emergency info'), 'the family record to load');
	return openDialog(shell.doc);
}

test('Away dates starts at its heading, says inside itself that the dates were saved, and Close goes back to Away dates', async (t) => {
	const shell = await openShell(t, {
		prefix: 'clm-w4-away-focus-',
		answer: ({ route, method, body }) => (route === 'away-dates' && method === 'POST'
			? json({ ...awayDates, periods: [{ key: 'c'.repeat(64), start: body.start, end: body.end, days: body.days, note: body.note, addedInApp: true }] })
			: undefined),
	});
	const away = rowOfMore(shell, 'away-dates');
	away.focus();
	away.click();
	const dialog = openDialog(shell.doc);
	assert.ok(dialog, 'the Away dates dialog opened');
	assert.equal(shell.doc.activeElement, dialog.querySelector('h2'), 'VoiceOver and the keyboard start at the heading');
	assert.equal(shell.doc.activeElement.textContent, 'Away dates');

	await waitFor(() => buttonNamed(dialog, 'Save away dates') !== null, 'the away dates to load');
	submit(shell.dom, dialog.querySelector('form'));
	await waitFor(() => dialogNotice(dialog).textContent === 'Away dates saved.', 'the save to be confirmed');
	const notice = dialogNotice(dialog);
	assert.equal(notice.getAttribute('role'), 'status');
	assert.equal(notice.className, 'clm-app-notice clm-app-notice--success');
	assert.equal(shell.doc.activeElement, notice, 'the focus stays inside the dialog');
	assert.notEqual(shell.toastText.textContent, 'Away dates saved.', 'nothing is said behind the backdrop');

	buttonNamed(dialog, 'Close').click();
	assert.equal(openDialog(shell.doc), null);
	// More may have been drawn again meanwhile (a status came in): the row that took its place.
	assert.equal(shell.doc.activeElement?.dataset.clmMoreTarget, 'away-dates', 'Close gives the focus back to Away dates');
});

test('Away dates saves immediately with non-blocking clash warning and opens Can’t do this part? for eligible clashes', async (t) => {
	const shell = await openShell(t, {
		prefix: 'clm-w4-away-clashes-',
		answer: ({ route, method, body }) => {
			if (route === 'away-dates' && method === 'POST') {
				return json({
					...awayDates,
					periods: [{ key: 'd'.repeat(64), start: body.start, end: body.end, days: body.days, note: body.note, addedInApp: true }],
					clashes: [
						{
							date: '2030-01-13',
							label: 'Chairman',
							noticeTarget: 'talk:t-1:chairman',
							canNotify: true,
							alreadyNotified: false,
							isHospitalityHost: false,
						},
						{
							date: '2030-01-13',
							label: 'Hospitality host',
							noticeTarget: null,
							canNotify: false,
							alreadyNotified: false,
							isHospitalityHost: true,
						},
					],
				});
			}
			if (route === 'assignment-notices' && method === 'POST') {
				return json({
					notices: [{ id: 'n-1', target: body.target, date: '2030-01-13', status: 'sent', sentAt: '2030-01-07T09:00:00Z', withdrawUntil: '2030-01-06' }],
				});
			}
			return undefined;
		},
	});
	rowOfMore(shell, 'away-dates').click();
	const dialog = openDialog(shell.doc);
	await waitFor(() => buttonNamed(dialog, 'Save away dates') !== null, 'the away dates form to load');
	assert.ok(dialog.textContent.includes('Add the days you’ll be away so planners avoid giving you new parts then. Any parts you already have stay yours until a planner replaces you.'));

	submit(shell.dom, dialog.querySelector('form'));
	await waitFor(() => dialogNotice(dialog).textContent === 'Away dates saved.', 'the save confirmation');
	const clashPanel = dialog.querySelector('[data-clm-away-clashes="true"]');
	assert.ok(clashPanel, 'non-blocking clash warning panel is rendered below save confirmation');
	assert.ok(clashPanel.textContent.includes('Parts already assigned on these dates'));
	assert.ok(clashPanel.textContent.includes('You still have these parts on your away dates until a planner replaces you. Saving your dates does not tell the planner. For each part you can’t do, tap “Can’t do this part?”.'));
	assert.equal(shell.doc.activeElement, clashPanel.querySelector('h3'), 'the dialog goes on at the warning');
	assert.ok(clashPanel.textContent.includes('If you can’t host the visiting speaker, withdraw your hospitality on that talk.'));

	const cantDoBtn = clashPanel.querySelector('[data-clm-away-clash-target="talk:t-1:chairman"]');
	assert.ok(cantDoBtn, 'Can’t do this part? button is shown for eligible clash');
	assert.equal(cantDoBtn.textContent, 'Can’t do this part?');
	cantDoBtn.click();

	const noticeDialog = openDialog(shell.doc);
	assert.equal(noticeDialog.querySelector('h2').textContent, 'Can’t do this part?');
	noticeDialog.querySelector('textarea').value = 'Family trip';
	submit(shell.dom, noticeDialog.querySelector('form'));
	await waitFor(
		() => shell.requests.some((request) => request.route === 'assignment-notices' && request.method === 'POST' && request.body.target === 'talk:t-1:chairman' && request.body.reason === 'Family trip'),
		'notice sent via Assignment_Notices::send'
	);
});

test('Can’t do this part? from the away dates comes back to the parts that are left, once sent, closed or refused', async (t) => {
	const clash = (label, noticeTarget) => ({ date: '2030-01-13', label, noticeTarget, canNotify: true, alreadyNotified: false, isHospitalityHost: false });
	const shell = await openShell(t, {
		prefix: 'clm-w4-away-back-',
		answer: ({ route, method, body }) => {
			if (route === 'away-dates' && method === 'POST') {
				return json({
					...awayDates,
					periods: [{ key: 'd'.repeat(64), start: body.start, end: body.end, days: body.days, note: body.note, addedInApp: true }],
					clashes: [clash('Chairman', 'talk:t-1:chairman'), clash('Hall attendant', 'support:s-1:weekend'), clash('Closing prayer', 'talk:t-1:closing_prayer')],
				});
			}
			if (route === 'assignment-notices' && method === 'POST') {
				if (body.target === 'support:s-1:weekend') return json({ code: 'clm_notice_part_not_found', message: 'This part is no longer yours.' }, 404);
				return json({
					notices: [{ id: 'n-1', target: body.target, date: '2030-01-13', status: 'sent', sentAt: '2030-01-07T09:00:00Z', withdrawUntil: '2030-01-06' }],
				});
			}
			return undefined;
		},
	});
	rowOfMore(shell, 'away-dates').click();
	await waitFor(() => buttonNamed(openDialog(shell.doc), 'Save away dates') !== null, 'the away dates form to load');
	submit(shell.dom, openDialog(shell.doc).querySelector('form'));
	const panel = () => openDialog(shell.doc)?.querySelector('[data-clm-away-clashes="true"]') ?? null;
	const rows = () => [...panel().querySelectorAll('.clm-away-clash-row')].map((row) => [
		row.querySelector('strong').textContent.split(' — ')[1],
		row.lastElementChild.textContent,
	]);
	const ask = (target) => panel().querySelector(`[data-clm-away-clash-target="${target}"]`).click();
	await waitFor(() => panel() !== null, 'the parts');
	const cantDo = 'Can’t do this part?';
	assert.deepEqual(rows(), [['Chairman', cantDo], ['Hall attendant', cantDo], ['Closing prayer', cantDo]]);

	// The wrong one: closed again.
	ask('talk:t-1:closing_prayer');
	assert.equal(openDialog(shell.doc).querySelector('h2').textContent, cantDo);
	buttonNamed(openDialog(shell.doc), 'Close').click();
	assert.equal(openDialog(shell.doc).querySelector('h2').textContent, 'Away dates');
	assert.equal(rows().length, 3);
	assert.equal(shell.doc.activeElement, panel().querySelector('h3'));
	assert.ok(openDialog(shell.doc).querySelector('.clm-away-list'), 'with the dates saved');

	// Sent: the others are still there to do.
	ask('talk:t-1:chairman');
	submit(shell.dom, openDialog(shell.doc).querySelector('form'));
	await waitFor(() => panel() !== null, 'the away dates again');
	assert.deepEqual(rows(), [['Chairman', 'Notice already sent.'], ['Hall attendant', cantDo], ['Closing prayer', cantDo]]);
	assert.equal(dialogNotice(openDialog(shell.doc)).textContent, 'Notice sent to the scheduler.');
	assert.equal(shell.doc.activeElement, dialogNotice(openDialog(shell.doc)));

	// Somebody else has it now: WordPress says so, and it is not in the list any more.
	ask('support:s-1:weekend');
	submit(shell.dom, openDialog(shell.doc).querySelector('form'));
	await waitFor(() => dialogNotice(openDialog(shell.doc))?.textContent === 'This part is no longer yours.', 'the refusal');
	buttonNamed(openDialog(shell.doc), 'Close').click();
	assert.deepEqual(rows(), [['Chairman', 'Notice already sent.'], ['Closing prayer', cantDo]]);

	// Closed for good, the focus is back where it all began.
	buttonNamed(openDialog(shell.doc), 'Close').click();
	assert.equal(openDialog(shell.doc), null);
	assert.equal(shell.doc.activeElement?.dataset.clmMoreTarget, 'away-dates');
});

test('the parts away dates cover stay after another save or a removal, refused or not, until no dates cover them', async (t) => {
	const clash = (date, label, noticeTarget) => ({ date, label, noticeTarget, canNotify: true, alreadyNotified: false, isHospitalityHost: false });
	const period = (letter, start, end) => ({ key: letter.repeat(64), start, end, days: 'both', note: '', addedInApp: true });
	const january = period('d', '2030-01-08', '2030-01-14');
	const february = period('e', '2030-02-01', '2030-02-05');
	const words = 'These away dates aren’t saved any more.';
	const refusal = json({ code: 'clm_away_period_not_yours', message: words }, 409);
	const saves = [
		json({ ...awayDates, periods: [january], clashes: [clash('2030-01-13', 'Chairman', 'talk:t-1:chairman'), clash('2030-01-13', 'Hall attendant', 'support:s-1:weekend')] }),
		refusal.clone(),
		json({ ...awayDates, periods: [january, february], clashes: [clash('2030-02-03', 'Closing prayer', 'talk:t-4:closing_prayer')] }),
	];
	const removals = [refusal.clone(), json({ ...awayDates, periods: [february] })];
	const shell = await openShell(t, {
		prefix: 'clm-w4-away-kept-',
		answer: ({ route, method, body }) => {
			if (route === 'away-dates' && method === 'POST') return saves.shift();
			if (route === 'away-dates/remove') return removals.shift();
			if (route === 'assignment-notices' && method === 'POST') {
				return json({
					notices: [{ id: 'n-1', target: body.target, date: '2030-01-13', status: 'sent', sentAt: '2030-01-07T09:00:00Z', withdrawUntil: '2030-01-06' }],
				});
			}
			return undefined;
		},
	});
	const dialog = () => openDialog(shell.doc);
	const rows = () => [...dialog().querySelectorAll('.clm-away-clash-row')].map((row) => [
		row.querySelector('strong').textContent.split(' — ')[1],
		row.lastElementChild.textContent,
	]);
	const said = (text) => waitFor(() => dialogNotice(dialog())?.textContent === text && !buttonNamed(dialog(), 'Close').disabled, text);
	const save = () => submit(shell.dom, dialog().querySelector('form'));
	const remove = () => {
		buttonNamed(dialog(), 'Remove').click();
		buttonNamed(dialog(), 'Remove away dates').click();
	};
	const cantDo = 'Can’t do this part?';
	rowOfMore(shell, 'away-dates').click();
	await waitFor(() => buttonNamed(dialog(), 'Save away dates') !== null, 'the away dates form to load');
	save();
	await said('Away dates saved.');
	assert.deepEqual(rows(), [['Chairman', cantDo], ['Hall attendant', cantDo]]);

	save();
	await said(words);
	assert.deepEqual(rows(), [['Chairman', cantDo], ['Hall attendant', cantDo]], 'after a save that was refused');
	remove();
	await said(words);
	assert.deepEqual(rows(), [['Chairman', cantDo], ['Hall attendant', cantDo]], 'after a removal that was refused');

	// The buttons still work, and what was sent stays sent.
	dialog().querySelector('[data-clm-away-clash-target="talk:t-1:chairman"]').click();
	submit(shell.dom, dialog().querySelector('form'));
	await said('Notice sent to the scheduler.');
	save();
	await said('Away dates saved.');
	assert.deepEqual(rows(), [['Chairman', 'Notice already sent.'], ['Hall attendant', cantDo], ['Closing prayer', cantDo]]);

	remove();
	await said('Away dates removed.');
	assert.deepEqual(rows(), [['Closing prayer', cantDo]], 'only what the other dates cover');
});

test('while a notice is being sent its dialog cannot be closed, and it starts at its heading', async (t) => {
	const answer = deferred();
	const shell = await openShell(t, {
		prefix: 'clm-w4-notice-saving-',
		answer: ({ route, method }) => (route === 'assignment-notices' && method === 'POST' ? answer.promise : undefined),
	});
	buttonNamed(shell.doc, 'Can’t do this part?').click();
	const dialog = openDialog(shell.doc);
	assert.equal(shell.doc.activeElement, dialog.querySelector('h2'));
	submit(shell.dom, dialog.querySelector('form'));
	await waitFor(() => shell.requests.some((request) => request.route === 'assignment-notices'), 'the notice to be sent');

	const close = buttonNamed(dialog, 'Close');
	assert.equal(close.disabled, true, 'Close is off while it is sent');
	shell.doc.dispatchEvent(new shell.dom.window.KeyboardEvent('keydown', { key: 'Escape' }));
	dialog.parentElement.dispatchEvent(new shell.dom.window.MouseEvent('click', { bubbles: true }));
	assert.equal(openDialog(shell.doc), dialog, 'Escape and a tap outside do nothing meanwhile');

	answer.resolve(json({ notices: [{ id: 'notice-1', target: itemId, date: '2030-01-10', status: 'sent', sentAt: '2030-01-07T09:00:00Z', withdrawUntil: '2030-01-10' }] }, 201));
	await waitFor(() => shell.toastText.textContent === 'Notice sent to the scheduler.', 'the notice to be confirmed');
	assert.equal(openDialog(shell.doc), null);
	assert.ok(buttonNamed(shell.doc, 'I can do it after all'));

	// The note took the focus: it does not leave by itself from under it, and closing it
	// does not drop the focus to the top of the page.
	const toast = shell.doc.querySelector('#clm-app-toast');
	assert.equal(shell.doc.activeElement, toast);
	await new Promise((resolve) => setTimeout(resolve, 5200));
	assert.equal(toast.hidden, false);
	toast.click();
	assert.equal(toast.hidden, true);
	assert.notEqual(shell.doc.activeElement, shell.doc.body);
	assert.notEqual(shell.doc.activeElement, toast);
});

for (const [name, steps] of [
	['Away dates', {
		route: 'away-dates',
		saved: 'Away dates saved.',
		async open(shell) {
			const opener = rowOfMore(shell, 'away-dates');
			opener.click();
			const dialog = openDialog(shell.doc);
			await waitFor(() => buttonNamed(dialog, 'Save away dates') !== null, 'the away dates to load');
			return { dialog, opener };
		},
		answer: (body) => json({ ...awayDates, periods: [{ key: 'c'.repeat(64), start: body.start, end: body.end, days: body.days, note: body.note, addedInApp: true }] }),
	}],
	['the family record', {
		route: 'self-emergency-info',
		saved: 'Family emergency info saved.',
		async open(shell) {
			const dialog = await openEmergencyDialog(shell);
			return { dialog, opener: shell.doc.querySelector('[data-clm-more-target="emergency-info"]') };
		},
		answer: () => json(emergencyFixture.response),
	}],
]) {
	test(`a notification tapped while ${name} is saved leaves its dialog open, to say the change was saved`, async (t) => {
		const answer = deferred();
		let sent = null;
		const shell = await openShell(t, {
			prefix: 'clm-w4-saving-stays-',
			serviceWorker: true,
			answer: ({ route, method, body }) => {
				if (route !== steps.route || method === 'GET') return undefined;
				sent = body;
				return answer.promise;
			},
		});
		const { dialog, opener } = await steps.open(shell);
		submit(shell.dom, dialog.querySelector('form'));
		await waitFor(() => sent !== null, 'the change to be sent');

		// Its button behind the backdrop (the keyboard can reach it) opens nothing meanwhile.
		opener.click();
		assert.equal(openDialog(shell.doc), dialog);
		shell.openInbox();
		assert.equal(shell.doc.querySelector('#clm-inbox-content').hidden, false, 'the Inbox opens behind it');
		assert.equal(openDialog(shell.doc), dialog, 'the dialog stays while the change is saved');
		assert.equal(buttonNamed(dialog, 'Close').disabled, true);

		answer.resolve(steps.answer(sent));
		await waitFor(() => dialogNotice(dialog).textContent === steps.saved, 'the change to be confirmed');
		assert.equal(openDialog(shell.doc), dialog);
		assert.equal(shell.doc.activeElement, dialogNotice(dialog));
		assert.equal(shell.requests.filter((request) => request.route === steps.route && request.method !== 'GET').length, 1);
		buttonNamed(dialog, 'Close').click();
		assert.equal(openDialog(shell.doc), null);

		// With nothing being saved, a tapped notification closes the dialog, as before.
		await steps.open(shell);
		shell.openInbox();
		assert.equal(openDialog(shell.doc), null);
		assert.equal(shell.doc.querySelector('#clm-inbox-content').hidden, false);
	});
}

test('while one Away dates change is on its way, the others wait for its answer, as on Android', async (t) => {
	const periods = ['d', 'e'].map((letter, index) => ({
		key: letter.repeat(64),
		start: `2030-02-0${index + 1}`,
		end: `2030-02-0${index + 1}`,
		days: 'both',
		note: '',
		addedInApp: true,
	}));
	const answers = new Map(periods.map((period) => [period.key, deferred()]));
	const shell = await openShell(t, {
		prefix: 'clm-w4-two-removals-',
		serviceWorker: true,
		answer: ({ route, method, body }) => {
			if (route === 'away-dates' && method === 'GET') return json({ ...awayDates, periods });
			if (route === 'away-dates/remove') return answers.get(body.key).promise;
			if (route === 'away-dates' && method === 'POST') return json({ ...awayDates, periods });
			return undefined;
		},
	});
	const changes = () => shell.requests.filter((request) => request.method === 'POST' && request.route.startsWith('away-dates'));
	const removeButtons = () => [...dialog.querySelectorAll('button')].filter((button) => button.textContent === 'Remove');
	rowOfMore(shell, 'away-dates').click();
	const dialog = openDialog(shell.doc);
	await waitFor(() => removeButtons().length === 2, 'both periods to load');
	const [first, second] = removeButtons();
	first.click();
	buttonNamed(dialog, 'Remove away dates').click();
	await waitFor(() => changes().length === 1, 'the first removal to be sent');

	// Each answer redraws the whole list, so a second change meanwhile could leave an older
	// list showing, or a Remove for dates already going.
	assert.equal(second.disabled, true, 'the other Remove waits');
	assert.equal(buttonNamed(dialog, 'Save away dates').disabled, true, 'Save waits');
	assert.equal(buttonNamed(dialog, 'Close').disabled, true, 'Close waits');
	second.click();
	submit(shell.dom, dialog.querySelector('form'));
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(changes().length, 1, 'nothing else is sent while the first is on its way');
	shell.openInbox();
	shell.doc.dispatchEvent(new shell.dom.window.KeyboardEvent('keydown', { key: 'Escape' }));
	assert.equal(openDialog(shell.doc), dialog, 'a tapped notification or Escape leaves it open meanwhile');

	answers.get(periods[0].key).resolve(json({ ...awayDates, periods: [periods[1]] }));
	await waitFor(() => dialogNotice(dialog).textContent === 'Away dates removed.', 'the first removal to be confirmed');
	const left = removeButtons();
	assert.equal(left.length, 1, 'the list shows what WordPress answered');
	assert.equal(left[0].disabled, false, 'with the answer in, the redrawn Remove is on');
	assert.equal(buttonNamed(dialog, 'Save away dates').disabled, false, 'and Save');
	assert.equal(buttonNamed(dialog, 'Close').disabled, false, 'and Close');

	dialogNotice(dialog).textContent = '';
	left[0].click();
	buttonNamed(dialog, 'Remove away dates').click();
	await waitFor(() => changes().length === 2, 'the second removal to be sent');
	assert.deepEqual(changes()[1].body, { key: periods[1].key });
	answers.get(periods[1].key).resolve(json({ ...awayDates, periods: [] }));
	await waitFor(() => dialogNotice(dialog).textContent === 'Away dates removed.', 'the second removal to be confirmed');
	assert.equal(removeButtons().length, 0);
	assert.equal(buttonNamed(dialog, 'Close').disabled, false, 'with nothing on its way, Close is on again');
	shell.openInbox();
	assert.equal(openDialog(shell.doc), null, 'and a tapped notification closes it, as before');
});

test('a notice answer that arrives after a disconnect brings nothing back and leaves the disconnect result', async (t) => {
	const answer = deferred();
	const shell = await openShell(t, {
		prefix: 'clm-w4-notice-late-',
		answer: ({ route, method }) => (route === 'assignment-notices' && method === 'POST' ? answer.promise : undefined),
	});
	buttonNamed(shell.doc, 'Can’t do this part?').click();
	submit(shell.dom, openDialog(shell.doc).querySelector('form'));
	await waitFor(() => shell.requests.some((request) => request.route === 'assignment-notices'), 'the notice to be sent');

	shell.doc.querySelector('#clm-disconnect').click();
	buttonNamed(openDialog(shell.doc), 'Disconnect').click();
	await waitFor(() => shell.message.textContent === 'This web app has been disconnected.', 'the disconnect');
	answer.resolve(json({ notices: [{ id: 'notice-1', target: itemId, date: '2030-01-10', status: 'sent', sentAt: '2030-01-07T09:00:00Z', withdrawUntil: '2030-01-10' }] }, 201));
	await new Promise((resolve) => setTimeout(resolve, 50));

	assert.equal(shell.message.textContent, 'This web app has been disconnected.');
	assert.equal(openDialog(shell.doc), null);
	assert.equal(shell.doc.querySelector('#clm-overview-content').children.length, 0, 'no view comes back');
	assert.equal(shell.doc.querySelector('#clm-connected-panel').hidden, true);
});

for (const [name, steps] of [
	['loading Away dates', async (shell) => {
		rowOfMore(shell, 'away-dates').click();
	}],
	['telling the scheduler', async (shell) => {
		buttonNamed(shell.doc, 'Can’t do this part?').click();
		submit(shell.dom, openDialog(shell.doc).querySelector('form'));
	}],
	['saying "I can do it after all"', async (shell) => {
		buttonNamed(shell.doc, 'I can do it after all').click();
		buttonNamed(openDialog(shell.doc), 'Withdraw notice').click();
	}],
]) {
	test(`${name} after WordPress ended the connection removes every view and offers Reset`, async (t) => {
		const shell = await openShell(t, {
			prefix: 'clm-w4-ended-',
			notices: name.startsWith('saying')
				? [{ id: 'notice-1', target: itemId, date: '2030-01-10', status: 'sent', sentAt: '2030-01-07T09:00:00Z', withdrawUntil: '2030-01-10' }]
				: [],
			answer: ({ route }) => {
				if (route === 'token/refresh') return authFailed();
				if (route === 'away-dates' || route.startsWith('assignment-notices')) return json({ code: 'clm_mobile_auth_failed', message: 'Mobile authentication failed.' }, 401);
				return undefined;
			},
		});
		await steps(shell);
		// Until now only the dialog (or the page's message) said so, and every view stayed.
		await waitFor(
			() => shell.requests.some((request) => request.route === 'token/refresh') && shell.message.textContent !== 'Refreshing your assignments…'
				&& (shell.doc.querySelector('#clm-connection-recovery').hidden === false || /no longer accepts/.test(shell.doc.body.textContent)),
			'WordPress\'s refusal to be shown'
		);
		assert.equal(shell.doc.querySelector('#clm-connection-recovery').hidden, false, 'Reset is offered');
		assert.equal(openDialog(shell.doc), null, 'the dialog goes with the views');
		assert.equal(shell.doc.querySelector('#clm-overview-content').children.length, 0);
		assert.equal(shell.doc.querySelector('#clm-connected-panel').hidden, true);
		assert.match(shell.message.textContent, /^WordPress no longer accepts this device/);
	});
}

test('a self-service request is signed by the connection shown, never by one another tab saved since', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-w4-device-' });
	shell.indexedDb.setConnection(await connectedRecord('other-device'));
	rowOfMore(shell, 'away-dates').click();
	const dialog = openDialog(shell.doc);
	// The reason is in the dialog's own error card, with Try again.
	const reason = () => dialog.querySelector('.clm-load-error-alert');
	await waitFor(
		() => reason() !== null || buttonNamed(dialog, 'Save away dates') !== null,
		'the away dates, or the reason they were not asked for'
	);
	assert.equal(reason()?.textContent, 'The connection changed before the request could be sent.');
	assert.ok(buttonNamed(dialog, 'Try again'));
	assert.deepEqual(shell.requests.filter((request) => request.route === 'away-dates'), []);
	assert.ok(shell.requests.every((request) => request.deviceId === 'new-device'));
});

for (const hasRecord of [true, false]) {
	test(`a family member who is not the primary contact is told ${hasRecord ? 'a record is on file' : 'there is no record yet'}, with no empty boxes`, async (t) => {
		const shell = await openShell(t, {
			prefix: 'clm-w4-not-primary-',
			answer: ({ route }) => (route === 'self-emergency-info' ? json({ ...emergencyFixture.responseNotPrimary, hasRecord }) : undefined),
		});
		const dialog = await openEmergencyDialog(shell);
		const notice = dialog.querySelector('.clm-dialog-stack .clm-app-notice');
		assert.equal(
			notice.textContent,
			`Only your family’s primary contact can see and change this. Your family has ${hasRecord ? 'a record on file' : 'no record on file yet'}.`
		);
		assert.equal(dialog.querySelector('dl, dd, form'), null);
		assert.doesNotMatch(dialog.textContent, /—/);
		assert.match(dialog.textContent, /Moyo family/);
	});
}

test('the family record says when it was updated in this device\'s time, and sends WordPress\'s own value back', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-w4-updated-' });
	const dialog = await openEmergencyDialog(shell);
	const header = dialog.querySelector('.clm-dialog-stack > .clm-help');
	const local = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
		.format(new Date(Date.UTC(2026, 2, 30, 10, 0, 0)));
	assert.equal(header.textContent, `Moyo family · Updated ${local}`);
	assert.doesNotMatch(dialog.textContent, /2026-03-30 10:00:00/);

	submit(shell.dom, dialog.querySelector('form'));
	await waitFor(() => shell.requests.some((request) => request.route === 'self-emergency-info' && request.method === 'PUT'), 'the save');
	const put = shell.requests.find((request) => request.route === 'self-emergency-info' && request.method === 'PUT');
	assert.equal(put.body.expectedUpdatedAt, emergencyFixture.response.updatedAt);
	assert.equal(put.deviceId, 'new-device');
});

test('the family form requires and limits each box as WordPress does, and names a missing one before sending', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-w4-emergency-form-' });
	const dialog = await openEmergencyDialog(shell);
	const [current, emergency] = dialog.querySelectorAll('fieldset');
	const boxes = [
		...Object.entries(SELF_EMERGENCY_FIELDS).map(([, rule]) => [rule, inputLabelled(dialog, rule.label)]),
		...[current, emergency].flatMap((fieldset) => SELF_EMERGENCY_ADDRESS_FIELDS.map((rule) => [rule, inputLabelled(dialog, rule.label, fieldset)])),
	];
	assert.equal(boxes.length, 24);
	for (const [rule, box] of boxes) {
		assert.equal(box.maxLength, rule.max, rule.label);
		assert.equal(box.required, rule.required === true, rule.label);
	}
	assert.equal(dialog.querySelectorAll('input:required').length, 10);

	inputLabelled(dialog, 'Street address', current).value = '';
	submit(shell.dom, dialog.querySelector('form'));
	await waitFor(() => dialogNotice(dialog).textContent !== '', 'the missing box to be named');
	assert.equal(dialogNotice(dialog).textContent, 'Enter the street address under Current address.');
	assert.equal(shell.doc.activeElement, dialogNotice(dialog));
	assert.deepEqual(shell.requests.filter((request) => request.method === 'PUT'), []);
});

test('the family form\'s limits are the ones WordPress\'s Emergency::overseer_payload() applies', () => {
	const source = readFileSync(new URL('../includes/Domain/Emergency.php', import.meta.url), 'utf8');
	const start = source.indexOf('private static function overseer_payload(');
	const body = source.slice(start, source.indexOf('private static function', start + 10));
	const rules = new Map();
	for (const [, key, kind, max, required] of body.matchAll(/'(\w+)'\s*=>\s*Input::(text|textarea)\(\s*\$\w+\['\w+'\]\s*\?\?\s*'',\s*(\d+),[^,)]*(,\s*true)?\s*\)/g)) {
		rules.set(key, { max: Number(max), required: required !== undefined, multiline: kind === 'textarea' });
	}
	const emailMax = Number(/function email\([\s\S]*?Input::text\(\s*\$value,\s*(\d+)/.exec(source)[1]);
	for (const [key, rule] of Object.entries(SELF_EMERGENCY_FIELDS)) {
		const php = rule.email ? { max: emailMax, required: false, multiline: false } : rules.get(key);
		assert.ok(php, `WordPress checks ${key}`);
		assert.deepEqual({ max: rule.max, required: rule.required === true, multiline: rule.multiline === true }, php, key);
		if (rule.email) assert.match(body, new RegExp(`'${key}'\\s*=>\\s*self::email\\(`));
	}
	for (const rule of SELF_EMERGENCY_ADDRESS_FIELDS) {
		assert.deepEqual({ max: rule.max, required: rule.required === true, multiline: false }, rules.get(rule.key), rule.key);
	}
});

test('My report takes hours in hundredths, so a saved 12.3 can be sent again', async (t) => {
	const overview = structuredClone(reportsFixture.overview);
	overview.people[0].reports[0].report.hours = 12.3;
	const shell = await openShell(t, {
		prefix: 'clm-w4-report-hours-',
		answer: ({ route, method }) => (route === 'reports' && method === 'GET' ? json(overview) : undefined),
	});
	shell.doc.querySelector('[data-clm-view="report"]').click();
	await waitFor(() => shell.toastText.textContent === 'Report form ready.', 'the Report view');
	const hours = shell.doc.querySelector('#clm-report-p-ruth-2026-10-hours');
	assert.equal(hours.value, '12.3');
	assert.equal(hours.step, '0.01');
	assert.equal(hours.validity.valid, true, 'a saved 12.3 is not refused');
	hours.value = '7.1';
	assert.equal(hours.validity.valid, true);
	hours.value = '12.345';
	assert.equal(hours.validity.stepMismatch, true, 'more than two decimals, which WordPress refuses, still are');
});
