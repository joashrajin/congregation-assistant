import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const origin = 'https://example.test';
const servantFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-territory-servant-v1.json', import.meta.url),
	'utf8'
));
const personalFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-personal-territories-v1.json', import.meta.url),
	'utf8'
));
const shepFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-shepherding-v1.json', import.meta.url),
	'utf8'
));
const attendanceFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-attendance-entry-v1.json', import.meta.url),
	'utf8'
));
const witnessingFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-public-witnessing-v1.json', import.meta.url),
	'utf8'
));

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
		transaction(storeNames) {
			const defaultStoreName = Array.isArray(storeNames) ? storeNames[0] : storeNames;
			let completed = false;
			const transaction = {
				error: null,
				onabort: null,
				oncomplete: null,
				onerror: null,
				objectStore(name = defaultStoreName) {
					const records = store(dbName, name);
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
						getAll: () => read(() => [...records.values()]),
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

async function waitFor(predicate, description) {
	const deadline = performance.now() + 20_000;
	while (!predicate()) {
		if (performance.now() >= deadline) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

/** GET /assignments for somebody with nothing coming up. */
function nothingAssigned() {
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
			items: [],
		},
	};
}

async function openParticipantShell(t, {
	prefix,
	me = {},
	assignments = null,
	answer = () => undefined,
}) {
	const dom = new JSDOM(`<!doctype html><html><body>${shellMarkup()}</body></html>`, { url: `${origin}/clm/app/` });
	const doc = dom.window.document;
	const indexedDb = createIndexedDb(await connectedRecord());
	const requests = [];
	const { counted, ended } = countRequests(t);
	const browserNavigator = { standalone: true };
	const globals = {
		crypto: webcrypto,
		document: doc,
		fetch: counted(async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const request = {
				route,
				method: options.method || 'GET',
				body: options.body ? JSON.parse(String(options.body)) : null,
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
					personalTerritories: false,
					canManageShepherding: false,
					...me,
				});
			}
			if (route === 'assignments') {
				return json(assignments || nothingAssigned());
			}
			if (route === 'messages') return json({ messages: [] });
			if (route === 'hall-duties') return json({}, 404);
			if (route === 'territory-servant') return json(servantFixture.notServant);
			if (route === 'my-territories') return json(personalFixture.list);
			if (route === 'shepherding-calls') return json(shepFixture.bundle);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'reports') return json({}, 404);
			throw new Error(`Unexpected request: ${request.method} ${route}`);
		}),
		CustomEvent: dom.window.CustomEvent,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLElement: dom.window.HTMLElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		indexedDB: indexedDb,
		navigator: browserNavigator,
		window: {
			addEventListener() {},
			removeEventListener() {},
			clearTimeout,
			confirm() {
				throw new Error('window.confirm() must not be called');
			},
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
		await ended();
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
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	await import(pathToFileURL(join(directory, 'participant-web-app.mjs')).href);
	const subtitle = doc.querySelector('#clm-participant-subtitle');
	await waitFor(() => subtitle.textContent.includes('Updated'), 'the Overview to load');
	return { dom, doc, indexedDb, requests, ended };
}

function buttonNamed(root, text) {
	return [...root.querySelectorAll('button')].find((button) => button.textContent === text) ?? null;
}

/** A row of More, by its data-clm-more-target. */
function moreRow(doc, target) {
	return doc.querySelector(`#clm-more-content .clm-more-item[data-clm-more-target="${target}"]`);
}

function openFromMore(doc, target) {
	doc.querySelector('#clm-more-nav').click();
	moreRow(doc, target).click();
}

test('participant-web-app.mjs has zero window.confirm() calls and participant-web-app.css retires the 6-tab 10px override', () => {
	const script = readFileSync(new URL('../assets/participant-web-app.mjs', import.meta.url), 'utf8');
	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	const template = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
	assert.equal(script.includes('window.confirm('), false, 'no window.confirm() calls remain');
	assert.equal(css.includes('font-size: 10px;'), false, 'cramped 6-tab 10px CSS override is removed');
	assert.match(template, /id="clm-participant-back" class="clm-topbar-back"/, 'Participant topbar includes #clm-participant-back');
});

// How wide each title really is was measured in Chrome at 320, 360, 375 and 390 px, at the three text sizes.
test('the title of a page is not cut: it may take two lines, and on a phone the way back to More is only an arrow', () => {
	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	const title = css.match(/^\.clm-topbar-title \{([^}]*)\}/m)[1];
	assert.match(title, /-webkit-line-clamp: 2;/);
	assert.doesNotMatch(title, /nowrap/);
	const phone = css.match(/@media \(max-width: 30rem\) \{\n {2}\.clm-topbar \{[\s\S]*?\n\}/)[0];
	assert.match(phone, /\n {2}\.clm-topbar-back > span \{[^}]*clip: rect\(0 0 0 0\);/, 'at every text size, not only the large ones');
	const template = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
	assert.match(template, /id="clm-participant-back"[^>]*aria-label="<\?php esc_attr_e\( 'Back to More'/, 'whose name still says where it goes');
	// What the focus moves to is not left under a bar with a title of two lines and the line below it.
	const [, heading, padding, ring] = css.match(/--clm-topbar-offset: calc\(max\(52px, ([\d.]+)rem\) \+ ([\d.]+)rem \+ ([\d.]+)rem/).map(Number);
	assert.ok(heading >= 2 * 1.2 * 1.25 + 0.1 + 0.88 * 1.25, `${heading}rem for the heading`);
	assert.ok(padding >= 2 * 0.6 && ring >= 0.4);
});

test('removing an away date confirms inline inside openParticipantAwayDatesDialog without closing the modal', async (t) => {
	let periods = [
		{ key: '1'.repeat(64), start: '2030-02-10', end: '2030-02-12', days: 'both', note: 'Trip', addedInApp: true },
	];
	const shell = await openParticipantShell(t, {
		prefix: 'clm-participant-away-inline-',
		assignments: {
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
			selfService: {
				today: '2030-01-07',
				noticeMinDays: 7,
				reasonMaxLength: 200,
				awayDates: true,
				notices: [],
				noticeTargets: {},
			},
		},
		answer: ({ route, method, body }) => {
			if (route === 'away-dates' && method === 'GET') {
				return json({ today: '2030-01-07', latestStart: '2030-07-07', maxLengthDays: 90, noteMaxLength: 200, canAdd: true, periods });
			}
			if (route === 'away-dates/remove' && method === 'POST') {
				periods = periods.filter((p) => p.key !== body.key);
				return json({ today: '2030-01-07', latestStart: '2030-07-07', maxLengthDays: 90, noteMaxLength: 200, canAdd: true, periods });
			}
			return undefined;
		},
	});

	openFromMore(shell.doc, 'away-dates');

	await waitFor(() => buttonNamed(shell.doc, 'Remove') !== null, 'away dates list to render inside dialog');
	const dialog = shell.doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
	assert.ok(dialog, 'Away dates dialog is open');

	// First tap reveals inline confirmation inside the away-date card without sending a request.
	const removeBtn = buttonNamed(dialog, 'Remove');
	removeBtn.click();
	assert.equal(removeBtn.hidden, true);
	const confirmBox = dialog.querySelector('.clm-away-confirm');
	assert.ok(confirmBox && !confirmBox.hidden, 'inline confirmation block is shown');
	assert.match(confirmBox.textContent, /Remove away dates/);
	assert.equal(shell.requests.some((r) => r.route === 'away-dates/remove'), false);

	// Cancel disarms inline confirmation and restores the Remove button.
	buttonNamed(confirmBox, 'Cancel').click();
	assert.equal(confirmBox.hidden, true);
	assert.equal(removeBtn.hidden, false);

	// Re-arm and confirm removal: stays inside the same modal and updates the list.
	removeBtn.click();
	buttonNamed(confirmBox, 'Remove away dates').click();
	await waitFor(() => shell.requests.some((r) => r.route === 'away-dates/remove'), 'away-dates/remove request');
	await waitFor(() => dialog.textContent.includes('Away dates removed.'), 'in-dialog removal confirmation');
	assert.ok(shell.doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]') === dialog, 'Away dates dialog remains open');
	assert.match(dialog.textContent, /No upcoming away dates are recorded\./);
});

test('Settings Clear saved copy opens an accessible in-app confirmation modal and respects Cancel vs Confirm', async (t) => {
	const shell = await openParticipantShell(t, {
		prefix: 'clm-participant-clear-copy-modal-',
	});

	openFromMore(shell.doc, 'settings');
	await waitFor(() => shell.doc.querySelector('[data-clm-clear-saved-copy]') !== null, 'Clear saved copy button');

	const clearBtn = shell.doc.querySelector('[data-clm-clear-saved-copy]');
	clearBtn.click();
	const dialog = shell.doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
	assert.ok(dialog, 'in-app confirmation modal opens');
	assert.equal(dialog.querySelector('h2')?.textContent, 'Clear saved copy?');
	const confirmBtn = buttonNamed(dialog, 'Clear saved copy');
	assert.ok(confirmBtn?.classList.contains('clm-app-button--danger'), 'confirm button has danger styling');

	// Close dismisses without erasing.
	buttonNamed(dialog, 'Close').click();
	assert.equal(shell.doc.querySelector('.clm-ops-dialog-overlay'), null);
	assert.notEqual(shell.doc.querySelector('#clm-app-toast-text').textContent, 'Saved copy erased.');

	// Confirm erases and closes modal.
	clearBtn.click();
	const dialogAgain = shell.doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
	buttonNamed(dialogAgain, 'Clear saved copy').click();
	await waitFor(() => shell.doc.querySelector('#clm-app-toast-text').textContent === 'Saved copy erased.', 'erased toast');
	assert.equal(shell.doc.querySelector('.clm-ops-dialog-overlay'), null);
});

test('Settings Keep a saved copy asks for confirmation before erasing saved data, restores focus on cancel, and disables immediately when empty', async (t) => {
	const shell = await openParticipantShell(t, {
		prefix: 'clm-participant-disable-offline-modal-',
	});

	openFromMore(shell.doc, 'settings');
	await waitFor(() => shell.doc.querySelector('[data-clm-keep-offline-copy]') !== null, 'Keep offline copy checkbox');
	await waitFor(
		() => shell.doc.querySelector('[data-clm-storage-summary]')?.textContent?.includes('Saved copy:'),
		'saved copy summary'
	);

	const checkbox = shell.doc.querySelector('[data-clm-keep-offline-copy]');
	assert.equal(checkbox.checked, true);

	// Unchecking with saved data keeps checkbox checked and opens danger confirmation dialog.
	checkbox.focus();
	checkbox.checked = false;
	checkbox.dispatchEvent(new shell.dom.window.Event('change', { bubbles: true }));
	await waitFor(() => shell.doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]') !== null, 'disable offline copy dialog');
	assert.equal(checkbox.checked, true, 'checkbox stays checked while dialog is open');

	const dialog = shell.doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
	assert.equal(dialog.querySelector('h2')?.textContent, 'Turn off offline copy?');
	assert.match(dialog.textContent, /Turning off offline copy erases your saved copy \(/);
	assert.match(dialog.textContent, /network connection/);
	const confirmBtn = buttonNamed(dialog, 'Turn off and erase');
	assert.ok(confirmBtn?.classList.contains('clm-app-button--danger'), 'confirm button has danger styling');

	// Cancel closes dialog, keeps checkbox checked, preserves saved data, and restores focus to checkbox.
	buttonNamed(dialog, 'Close').click();
	assert.equal(shell.doc.querySelector('.clm-ops-dialog-overlay'), null);
	assert.equal(checkbox.checked, true, 'checkbox stays checked after cancel');
	assert.equal(shell.doc.activeElement, checkbox, 'focus restored to checkbox after cancel');
	assert.match(shell.doc.querySelector('[data-clm-storage-summary]').textContent, /Saved copy:/);

	// Confirming disables the setting, erases data, updates summary, and shows confirmation toast.
	checkbox.checked = false;
	checkbox.dispatchEvent(new shell.dom.window.Event('change', { bubbles: true }));
	await waitFor(() => shell.doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]') !== null, 'dialog reopened');
	buttonNamed(shell.doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]'), 'Turn off and erase').click();
	await waitFor(
		() => shell.doc.querySelector('#clm-app-toast-text').textContent === 'Offline copy turned off. Saved copy and downloaded maps erased.',
		'erased confirmation toast'
	);
	assert.equal(shell.doc.querySelector('.clm-ops-dialog-overlay'), null);
	assert.equal(checkbox.checked, false, 'checkbox unchecked after confirm');
	await waitFor(
		() => shell.doc.querySelector('[data-clm-storage-summary]').textContent === 'No saved copy yet',
		'storage summary updated to empty'
	);

	// Re-enabling does not show a dialog.
	checkbox.checked = true;
	checkbox.dispatchEvent(new shell.dom.window.Event('change', { bubbles: true }));
	await waitFor(
		() => shell.doc.querySelector('#clm-app-toast-text').textContent === 'Offline copy will update on next refresh.',
		're-enabled toast'
	);
	assert.equal(shell.doc.querySelector('.clm-ops-dialog-overlay'), null, 'no dialog when re-enabling');
	assert.equal(checkbox.checked, true);

	// Disabling when zero saved bytes and zero maps completes immediately without a dialog.
	checkbox.checked = false;
	checkbox.dispatchEvent(new shell.dom.window.Event('change', { bubbles: true }));
	await waitFor(
		() => shell.doc.querySelector('#clm-app-toast-text').textContent === 'Offline copy turned off.',
		'immediate disable toast when empty'
	);
	assert.equal(shell.doc.querySelector('.clm-ops-dialog-overlay'), null, 'no dialog when no data stored');
	assert.equal(checkbox.checked, false);
});

test('an elder\'s bar has Overview, Schedule, Service, Maps and More, and every page of More leads back to it', async (t) => {
	const shell = await openParticipantShell(t, {
		prefix: 'clm-participant-elder-more-chrome-',
		me: {
			canManageShepherding: true,
			canViewAttendance: true,
			canEditAttendance: true,
			personalTerritories: true,
		},
		answer: ({ route }) => (route === 'attendance' ? json(attendanceFixture.elderMonth) : undefined),
	});

	await waitFor(() => shell.doc.querySelector('#clm-territories-nav').hidden === false, 'Maps in the bar');
	const visibleTabs = [...shell.doc.querySelectorAll('.clm-bottom-nav button[data-clm-view]')].filter((btn) => !btn.hidden);
	assert.deepEqual(visibleTabs.map((btn) => btn.dataset.clmView), ['overview', 'schedule', 'report', 'territories', 'more']);
	assert.deepEqual(
		visibleTabs.map((btn) => btn.querySelector('.clm-bottom-nav-label').textContent),
		['Overview', 'Schedule', 'Service', 'Maps', 'More']
	);

	const moreNav = shell.doc.querySelector('#clm-more-nav');
	const backBtn = shell.doc.querySelector('#clm-participant-back');
	assert.equal(backBtn.hidden, true);

	moreNav.click();
	const groups = [...shell.doc.querySelectorAll('#clm-more-content .clm-more-group')];
	assert.deepEqual(groups.map((group) => group.querySelector('h2').textContent), ['Meetings', 'Congregation', 'For you', 'This app']);
	assert.deepEqual(
		groups.map((group) => [...group.querySelectorAll('.clm-more-item-label')].map((label) => label.textContent)),
		[['Attendance'], ['Notice board', 'Shepherding'], ['Emergency info'], ['Reminders', 'Text size', 'Settings']]
	);
	for (const row of shell.doc.querySelectorAll('#clm-more-content .clm-more-item')) {
		assert.ok(row.querySelector('svg.clm-more-icon'), 'leading SVG icon is present');
		assert.ok(row.querySelector('.clm-more-item-chevron'), 'trailing chevron is present');
	}

	assert.equal(moreRow(shell.doc, 'attendance').querySelector('.clm-more-status'), null, 'it says nothing it has not been told');

	for (const target of ['shepherding', 'attendance', 'notices', 'reminders', 'text-size', 'settings']) {
		moreRow(shell.doc, target).click();
		assert.equal(backBtn.hidden, false, `< More back button is visible on ${target}`);
		assert.equal(backBtn.textContent.trim().endsWith('More'), true);
		assert.equal(backBtn.getAttribute('aria-label'), 'Back to More');
		assert.equal(moreNav.getAttribute('aria-current'), 'page', `${target} is one of More's pages`);
		if (target === 'shepherding') {
			await waitFor(() => shell.requests.some((r) => r.route === 'shepherding-calls'), 'shepherding-calls request');
		}
		await new Promise((resolve) => setTimeout(resolve, 20));
		backBtn.click();
		assert.equal(backBtn.hidden, true, `< More back button hides on More menu after leaving ${target}`);
		assert.equal(shell.doc.querySelector('#clm-more-content').hidden, false);
	}
});

test('a confirmed action gives the focus back to the button it was asked from', async (t) => {
	const shell = await openParticipantShell(t, { prefix: 'clm-participant-confirm-focus-' });
	openFromMore(shell.doc, 'settings');
	await waitFor(() => shell.doc.querySelector('[data-clm-clear-saved-copy]') !== null, 'Clear saved copy button');
	const clearBtn = shell.doc.querySelector('[data-clm-clear-saved-copy]');
	clearBtn.focus();
	clearBtn.click();
	const dialog = shell.doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
	assert.ok(dialog.contains(shell.doc.activeElement), 'the confirmation has the focus');
	const confirmBtn = buttonNamed(dialog, 'Clear saved copy');
	confirmBtn.focus();
	confirmBtn.click();
	await waitFor(() => shell.doc.querySelector('.clm-ops-dialog-overlay') === null, 'the confirmation to close');
	assert.equal(shell.doc.activeElement, clearBtn);
});

test('a confirmation the administrator shell takes down lets go of the page behind it', async (t) => {
	const shell = await openParticipantShell(t, { prefix: 'clm-participant-confirm-dismissed-' });
	openFromMore(shell.doc, 'settings');
	await waitFor(() => shell.doc.querySelector('[data-clm-clear-saved-copy]') !== null, 'Clear saved copy button');
	const clearBtn = shell.doc.querySelector('[data-clm-clear-saved-copy]');
	const heldBack = () => shell.doc.querySelectorAll('[inert], [aria-hidden="true"]:not(svg)').length;
	const before = heldBack();
	clearBtn.click();
	const overlay = shell.doc.querySelector('.clm-ops-dialog-overlay');
	assert.ok(overlay, 'the confirmation is open');
	assert.ok(heldBack() > before, 'the page behind it cannot be used meanwhile');

	// As dismissSectionDialogs() in admin-web-app.mjs does when an alert opens the Inbox.
	overlay.dispatchEvent(new shell.dom.window.CustomEvent('clm-ops-dialog-dismiss'));
	overlay.remove();
	assert.equal(heldBack(), before, 'the page can be used again');
	assert.equal(shell.doc.documentElement.classList.contains('clm-dialog-open'), false);

	clearBtn.click();
	assert.ok(shell.doc.querySelector('.clm-ops-dialog-overlay'), 'and it can be asked again');
});

test('the focus is kept when "More" hides its back button and when a refresh draws its list again', async (t) => {
	const shell = await openParticipantShell(t, {
		prefix: 'clm-participant-more-focus-',
		me: { canManageShepherding: true, personalTerritories: true },
	});
	const title = shell.doc.querySelector('#clm-participant-title');
	const backBtn = shell.doc.querySelector('#clm-participant-back');
	const row = (target) => shell.doc.querySelector(`#clm-more-content [data-clm-more-target="${target}"]`);
	shell.doc.querySelector('#clm-more-nav').click();
	row('settings').click();
	backBtn.focus();
	backBtn.click();
	assert.equal(backBtn.hidden, true);
	assert.equal(shell.doc.activeElement, title);

	const settingsRow = row('settings');
	settingsRow.focus();
	const reads = () => shell.requests.filter((request) => request.route === 'me').length;
	const readsBefore = reads();
	shell.doc.querySelector('#clm-refresh').click();
	await waitFor(() => reads() > readsBefore && !row('settings')?.isSameNode(settingsRow), 'the refresh to draw More again');
	assert.equal(shell.doc.activeElement, row('settings'));
});

/** What the bottom bar shows, in its order. */
function barLabels(doc) {
	return [...doc.querySelectorAll('.clm-bottom-nav button[data-clm-view]')]
		.filter((button) => !button.hidden)
		.map((button) => button.querySelector('.clm-bottom-nav-label').textContent);
}

/** The rows of More under a named group, or [] if the group is omitted. */
function moreGroupRows(doc, heading) {
	const group = [...doc.querySelectorAll('#clm-more-content .clm-more-group')]
		.find((node) => node.querySelector('h2').textContent === heading);
	return group ? [...group.querySelectorAll('.clm-more-item-label')].map((label) => label.textContent) : [];
}

/** The rows of More under Congregation, once it was drawn. */
function congregationRows(doc) {
	return moreGroupRows(doc, 'Congregation');
}

/** The rows of More under Meetings, once it was drawn. */
function meetingsRows(doc) {
	return moreGroupRows(doc, 'Meetings');
}

/**
 * The connected shell with Attendance answered; `access` is what GET me adds, and can change.
 * `net.offline` takes the connection away.
 */
async function openAttendanceShell(t, prefix, access, { attendance = null, net = {} } = {}) {
	const shell = await openParticipantShell(t, {
		prefix,
		answer: (request) => {
			if (net.offline) throw new TypeError('Failed to fetch');
			if (request.route === 'me') {
				return json({
					deviceId: 'new-device', mode: 'participant', scopes: ['session:self', 'assignments:self'],
					participant: { participantId: 'participant-1', displayName: 'Thandi Test' }, ...access,
				});
			}
			if (request.route !== 'attendance') return undefined;
			const answered = attendance?.(request);
			if (answered) return answered;
			return json(access.canViewAttendance ? attendanceFixture.elderMonth : attendanceFixture.attendantMonth);
		},
	});
	const content = shell.doc.querySelector('#clm-attendance-content');
	const attendanceRequests = () => shell.requests.filter((request) => request.route === 'attendance');
	const open = async () => {
		shell.doc.querySelector('#clm-more-nav').click();
		shell.doc.querySelector('[data-clm-more-target="attendance"]').click();
		await waitFor(() => content.querySelector('.clm-ops-attendance-counts') !== null, 'the attendance cards');
	};
	const online = () => [...content.querySelectorAll('.clm-ops-card')]
		.find((node) => node.textContent.includes('12 November 2026')).querySelectorAll('.clm-ops-attendance-counts input')[1];
	const type = (value) => {
		online().value = value;
		online().dispatchEvent(new shell.dom.window.Event('input', { bubbles: true }));
	};
	return { ...shell, content, attendanceRequests, open, online, type };
}

test('a hall attendant finds Attendance under More, and what was typed is kept while another view is open', async (t) => {
	const access = { ...attendanceFixture.attendantProfile };
	const shell = await openAttendanceShell(t, 'clm-participant-attendance-', access);
	const { doc, content } = shell;
	// The bar is everyone's: the report is where it was, and Attendance is not in it.
	assert.deepEqual(barLabels(doc), ['Overview', 'Schedule', 'Service', 'More']);
	doc.querySelector('#clm-more-nav').click();
	assert.deepEqual(meetingsRows(doc), ['Attendance']);
	assert.deepEqual(congregationRows(doc), ['Notice board']);
	assert.equal(shell.attendanceRequests().length, 0, 'nothing is asked before the view opens');

	await shell.open();
	assert.equal(content.hidden, false);
	assert.equal(doc.querySelector('#clm-participant-title').textContent, 'Attendance');
	assert.equal(doc.querySelector('#clm-participant-back').hidden, false);
	assert.equal(doc.querySelector('#clm-more-nav').getAttribute('aria-current'), 'page');

	shell.type('7');
	assert.ok(doc.querySelector('.clm-ops-sticky-bar'), 'the bar to save shows');
	doc.querySelector('[data-clm-view="overview"]').click();
	assert.equal(content.hidden, true);
	assert.equal(doc.querySelector('.clm-ops-sticky-bar'), null, 'and goes with the view');
	await shell.open();
	assert.equal(shell.online().value, '7');
	assert.ok(doc.querySelector('.clm-ops-sticky-bar'));
	assert.equal(shell.attendanceRequests().length, 1, 'typed counts are not read over');

	// Refresh asks first.
	doc.querySelector('#clm-refresh').click();
	const dialog = doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
	assert.match(dialog.textContent, /Unsaved changes/);
	[...dialog.querySelectorAll('button')].find((button) => /^Discard/.test(button.textContent)).click();
	await waitFor(() => shell.attendanceRequests().length === 2, 'the read after Discard');
	await waitFor(() => content.querySelector('.clm-ops-attendance-counts') !== null, 'the cards again');
	assert.equal(shell.online().value, '');
	assert.equal(shell.requests.some((request) => /^attendance\//.test(request.route)), false, 'no graph for an attendant');
});

test('Attendance is read anew when an elder becomes an attendant, and the other way round', async (t) => {
	const elder = { canViewAttendance: true, canEditAttendance: true, attendanceEntry: null };
	const access = { ...elder };
	const shell = await openAttendanceShell(t, 'clm-participant-attendance-changed-', access);
	const readAssignments = () => shell.requests.filter((request) => request.route === 'assignments').length;
	const refreshOverview = async () => {
		const before = readAssignments();
		shell.doc.querySelector('[data-clm-view="overview"]').click();
		shell.doc.querySelector('#clm-refresh').click();
		await waitFor(() => readAssignments() > before, 'the refresh');
	};
	await shell.open();
	assert.match(shell.content.textContent, /Hall maintenance|Reason/);
	assert.ok(buttonNamed(shell.content, 'Graph'));

	// No longer an elder, still a hall attendant: the elder's months leave the page at once.
	Object.assign(access, attendanceFixture.attendantProfile);
	await refreshOverview();
	await waitFor(() => shell.content.childElementCount === 0, 'the elder\'s months to go');
	await shell.open();
	assert.ok(!buttonNamed(shell.content, 'Graph'));
	assert.match(shell.content.textContent, /entered by someone else/);
	assert.doesNotMatch(shell.content.textContent, /Reason/);

	Object.assign(access, elder);
	await refreshOverview();
	await waitFor(() => shell.content.childElementCount === 0, 'the attendant\'s list to go');
	await shell.open();
	assert.ok(buttonNamed(shell.content, 'Graph'));
	assert.doesNotMatch(shell.content.textContent, /entered by someone else/);
});

test('Refresh on Attendance finds a changed access too, and asks before typed counts go', async (t) => {
	const elder = { canViewAttendance: true, canEditAttendance: true, attendanceEntry: null };
	const access = { ...elder };
	const shell = await openAttendanceShell(t, 'clm-participant-attendance-refresh-changed-', access);
	const { doc, content } = shell;
	const question = () => doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
	const answer = (name) => [...question().querySelectorAll('button')].find((button) => name.test(button.textContent)).click();
	const refresh = () => doc.querySelector('#clm-refresh').click();
	await shell.open();
	assert.ok(buttonNamed(content, 'Graph'));

	Object.assign(access, { canViewAttendance: false, canEditAttendance: false, attendanceEntry: attendanceFixture.attendantProfile.attendanceEntry });
	refresh();
	await waitFor(() => !buttonNamed(content, 'Graph') && content.querySelector('.clm-ops-attendance-counts') !== null, 'the attendant\'s form');
	assert.equal(content.hidden, false);
	assert.match(content.textContent, /entered by someone else/);

	// An attendant again made an elder, with a count typed: another view finds it out, and what
	// was typed waits for the question.
	shell.type('7');
	Object.assign(access, elder);
	const profiles = () => shell.requests.filter((request) => request.route === 'me').length;
	const before = profiles();
	doc.querySelector('[data-clm-view="overview"]').click();
	refresh();
	await waitFor(() => profiles() > before && doc.querySelector('#clm-refresh').disabled === false, 'the refreshed Overview');
	assert.equal(question(), null, 'nothing is asked over another view');
	assert.equal(shell.online().value, '7');
	doc.querySelector('#clm-more-nav').click();
	doc.querySelector('[data-clm-more-target="attendance"]').click();
	await waitFor(() => question() !== null, 'the question');
	answer(/^Stay/);
	assert.equal(shell.online().value, '7', 'Stay here keeps the count');
	assert.ok(!buttonNamed(content, 'Graph'));

	refresh();
	await waitFor(() => question() !== null, 'the question again');
	answer(/^Discard/);
	await waitFor(() => buttonNamed(content, 'Graph') && content.querySelector('.clm-ops-attendance-counts') !== null, 'the elder\'s form');
	assert.equal(question(), null);

	// All access ended: the page goes, and says why.
	Object.assign(access, { canViewAttendance: false, canEditAttendance: false, attendanceEntry: null });
	refresh();
	await waitFor(() => content.hidden, 'the view to close');
	assert.equal(content.childElementCount, 0);
	doc.querySelector('#clm-more-nav').click();
	assert.deepEqual(congregationRows(doc), ['Notice board'], 'and so does its row on More');
	assert.match(doc.querySelector('#clm-app-toast-text').textContent, /can no longer record meeting attendance/);
});

test('Attendance and Public witnessing share More, and the shifts and names go when a refresh says the approval ended', async (t) => {
	const attendant = { ...attendanceFixture.attendantProfile };
	const access = { ...attendant, publicWitnessing: true };
	const refusal = witnessingFixture.errors.find((error) => error.code === 'clm_public_witnessing_not_approved');
	const shell = await openParticipantShell(t, {
		prefix: 'clm-participant-both-under-more-',
		answer: ({ route }) => {
			if (route === 'me') {
				return json({
					deviceId: 'new-device', mode: 'participant', scopes: ['session:self', 'assignments:self'],
					participant: { participantId: 'participant-1', displayName: 'Thandi Test' }, ...access,
				});
			}
			if (route === 'attendance') return json(attendanceFixture.attendantMonth);
			// The bookings end with the approval.
			if (route === 'assignments') return json({ ...nothingAssigned(), witnessingShifts: access.publicWitnessing ? witnessingFixture.witnessingShifts : [] });
			if (route !== 'public-witnessing') return undefined;
			return access.publicWitnessing ? json(witnessingFixture.list) : json(refusal, refusal.status);
		},
	});
	const { doc } = shell;
	const attendance = doc.querySelector('#clm-attendance-content');
	const shifts = doc.querySelector('#clm-public-witnessing-content');
	const title = () => doc.querySelector('#clm-participant-title').textContent;
	const refresh = () => doc.querySelector('#clm-refresh').click();
	const targets = () => {
		doc.querySelector('#clm-more-nav').click();
		return [...doc.querySelectorAll('#clm-more-content [data-clm-more-target]')].map((row) => row.dataset.clmMoreTarget);
	};
	const openShifts = async () => {
		doc.querySelector('#clm-more-nav').click();
		doc.querySelector('[data-clm-more-target="public-witnessing"]').click();
		await waitFor(() => shifts.textContent.includes('Daniel Osei'), 'the shifts and the names');
	};
	const openAttendance = async () => {
		doc.querySelector('#clm-more-nav').click();
		doc.querySelector('[data-clm-more-target="attendance"]').click();
		await waitFor(() => attendance.querySelector('.clm-ops-attendance-counts') !== null, 'the attendance cards');
	};
	/** The rows of More this is about: the others are there for everyone. */
	const both = () => targets().filter((target) => ['attendance', 'public-witnessing'].includes(target));
	/** The rows of the Overview about a booked shift. */
	const booked = () => [...doc.querySelectorAll('.clm-row')].filter((row) => row.dataset.clmOverviewControl?.startsWith('row-witnessing:')).length;
	assert.equal(booked(), 1);
	assert.deepEqual(both(), ['attendance', 'public-witnessing']);
	for (const [open, panel] of [[openAttendance, attendance], [openShifts, shifts]]) {
		await open();
		assert.equal(panel.hidden, false);
		assert.equal(doc.querySelector('#clm-participant-back').hidden, false, 'the way back to More');
		assert.equal(doc.querySelector('#clm-more-nav').getAttribute('aria-current'), 'page');
	}

	// Refresh on the page itself: WordPress refuses the list.
	access.publicWitnessing = undefined;
	refresh();
	await waitFor(() => title() === 'Overview', 'the page to close');
	assert.equal(shifts.childElementCount, 0);
	assert.equal(shifts.hidden, true);
	assert.deepEqual(both(), ['attendance'], 'Attendance stays');
	assert.equal(booked(), 0);

	// Refresh on the Overview, and Refresh on Attendance: GET me says it, with the page not shown.
	for (const [view, go] of [['the Overview', () => doc.querySelector('[data-clm-view="overview"]').click()], ['Attendance', openAttendance]]) {
		access.publicWitnessing = true;
		doc.querySelector('[data-clm-view="overview"]').click();
		refresh();
		await waitFor(() => targets().includes('public-witnessing'), 'the approval given again');
		await openShifts();
		await go();
		assert.equal(booked(), 1);
		access.publicWitnessing = undefined;
		refresh();
		await waitFor(() => shifts.childElementCount === 0, `the names to go after a refresh on ${view}`);
		await waitFor(() => doc.querySelector('#clm-refresh').disabled === false, 'the refresh to end');
		assert.deepEqual(both(), ['attendance']);
		assert.equal(booked(), 0, `the shift leaves the Overview after a refresh on ${view}`);
	}
});

test('a booking the list shows during a refresh does not come back when that refresh says the approval ended', async (t) => {
	let approved = true;
	let holding = false;
	const held = { me: [], assignments: [], 'public-witnessing': [] };
	const answers = {
		me: () => json({
			deviceId: 'new-device', mode: 'participant', scopes: ['session:self', 'assignments:self'],
			participant: { participantId: 'participant-1', displayName: 'Thandi Test' }, ...(approved ? { publicWitnessing: true } : {}),
		}),
		assignments: () => json({ ...nothingAssigned(), witnessingShifts: [] }),
		// Read while the person was still approved.
		'public-witnessing': () => json(witnessingFixture.list),
	};
	const shell = await openParticipantShell(t, {
		prefix: 'clm-participant-late-booking-',
		answer: ({ route }) => {
			if (!answers[route]) return undefined;
			return holding ? new Promise((resolve) => { held[route].push(() => resolve(answers[route]())); }) : answers[route]();
		},
	});
	const { doc } = shell;
	const booked = () => [...doc.querySelectorAll('.clm-row')].filter((row) => row.dataset.clmOverviewControl?.startsWith('row-witnessing:')).length;
	assert.equal(booked(), 0);
	holding = true;
	doc.querySelector('#clm-more-nav').click();
	doc.querySelector('[data-clm-more-target="public-witnessing"]').click();
	await waitFor(() => held['public-witnessing'].length === 1, 'the list to be asked for');
	doc.querySelector('[data-clm-view="overview"]').click();
	doc.querySelector('#clm-refresh').click();
	await waitFor(() => held.me.length === 1 && held.assignments.length === 1, 'the refresh');
	held['public-witnessing'][0]();
	await waitFor(() => booked() === 1 && held.assignments.length === 2, 'the booking, and the assignments asked for again');
	approved = false;
	held.me[0]();
	held.assignments[0]();
	await waitFor(() => doc.querySelector('#clm-refresh').disabled === false, 'the refresh to end');
	assert.equal(booked(), 0);
	holding = false;
	for (const answer of held.assignments) answer();
	await shell.ended();
	assert.equal(booked(), 0);
});

test('Attendance goes away as soon as WordPress says the person is no longer an attendant', async (t) => {
	const access = { ...attendanceFixture.attendantProfile };
	const shell = await openAttendanceShell(t, 'clm-participant-attendance-ended-', access, {
		attendance: ({ method }) => (method === 'PUT'
			? json({ code: 'clm_forbidden', message: 'Only elders, approved attendants and Congregation Records administrators can record meeting attendance.', data: { status: 403 } }, 403)
			: null),
	});
	await shell.open();
	shell.type('7');
	buttonNamed(shell.content, 'Save attendance').click();
	buttonNamed(shell.content, 'Confirm save').click();
	await waitFor(() => shell.content.hidden, 'the view to close');
	assert.equal(shell.content.childElementCount, 0);
	assert.equal(shell.doc.querySelector('#clm-participant-title').textContent, 'Overview');
	assert.match(shell.doc.querySelector('#clm-app-toast-text').textContent, /can no longer record meeting attendance/);
	shell.doc.querySelector('#clm-more-nav').click();
	assert.deepEqual(congregationRows(shell.doc), ['Notice board']);
});

test('a count somebody else saved first keeps Attendance open with the reason and what was typed', async (t) => {
	const message = 'Someone else changed the attendance of the midweek meeting of 12 November 2026 in the meantime. Refresh to see what is saved now.';
	const shell = await openAttendanceShell(t, 'clm-participant-attendance-conflict-', { ...attendanceFixture.attendantProfile }, {
		attendance: ({ method }) => (method === 'PUT' ? json({ code: 'clm_attendance_changed', message, data: { status: 409 } }, 409) : null),
	});
	await shell.open();
	shell.type('7');
	buttonNamed(shell.content, 'Save attendance').click();
	buttonNamed(shell.content, 'Confirm save').click();
	await waitFor(() => shell.content.textContent.includes(message), 'the reason');
	assert.equal(shell.online().value, '7');
	assert.equal(shell.content.hidden, false);
});

test('an elder sees and edits Attendance as on Android, and a refresh that ends it empties the page', async (t) => {
	const access = { canViewAttendance: true, canEditAttendance: true };
	const shell = await openAttendanceShell(t, 'clm-participant-attendance-elder-', access);
	await shell.open();
	assert.ok(buttonNamed(shell.content, 'Graph'));
	assert.ok(buttonNamed(shell.content, 'Previous'));
	assert.ok(shell.content.querySelector('input[type="checkbox"]'));
	Object.assign(access, { canViewAttendance: false, canEditAttendance: false });
	shell.doc.querySelector('#clm-more-nav').click();
	assert.deepEqual(meetingsRows(shell.doc), ['Attendance']);
	shell.doc.querySelector('#clm-refresh').click();
	await waitFor(() => meetingsRows(shell.doc).length === 0, 'Attendance to go from More');
	assert.equal(shell.content.childElementCount, 0);
});

test('a count typed before the connection was lost is still there after it, and Attendance is not shown over the saved copy', async (t) => {
	const net = {};
	const shell = await openAttendanceShell(t, 'clm-participant-attendance-offline-', { ...attendanceFixture.attendantProfile }, { net });
	const { doc, content } = shell;
	await shell.open();
	shell.type('12');
	const typedIn = shell.online();
	const profiles = () => shell.requests.filter((request) => request.route === 'me').length;
	const refresh = async () => {
		const before = profiles();
		doc.querySelector('#clm-refresh').click();
		await waitFor(() => profiles() > before && doc.querySelector('#clm-refresh').disabled === false, 'the refresh');
	};

	doc.querySelector('[data-clm-view="overview"]').click();
	// The saved copy is written after the Overview shows.
	await shell.ended();
	net.offline = true;
	// The second one comes over the saved copy already.
	for (let count = 0; count < 2; count += 1) {
		await refresh();
		assert.ok(doc.body.textContent.includes('Offline — showing saved copy.'));
		assert.equal(content.hidden, true);
		doc.querySelector('#clm-more-nav').click();
		assert.deepEqual(meetingsRows(doc), [], 'no Meetings group over the saved copy');
		assert.deepEqual(congregationRows(doc), ['Notice board'], 'no row over the saved copy');
	}

	net.offline = false;
	await refresh();
	assert.deepEqual(meetingsRows(doc), ['Attendance']);
	assert.deepEqual(congregationRows(doc), ['Notice board']);
	moreRow(doc, 'attendance').click();
	assert.equal(content.hidden, false);
	assert.equal(shell.online(), typedIn);
	assert.equal(typedIn.value, '12');
});

test('somebody who is neither an elder nor an attendant has no Attendance on More', async (t) => {
	const shell = await openAttendanceShell(t, 'clm-participant-attendance-neither-', {});
	assert.deepEqual(barLabels(shell.doc), ['Overview', 'Schedule', 'Service', 'More']);
	shell.doc.querySelector('#clm-more-nav').click();
	assert.deepEqual(congregationRows(shell.doc), ['Notice board']);
	assert.equal(shell.attendanceRequests().length, 0);
});
