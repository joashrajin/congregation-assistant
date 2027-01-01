// Node-native JSDOM tests (the filename keeps them out of Vitest) of the participant shell's
// Shepherding for active elders (plugin 0.1.235): Date TBD calls are asked for, the view ends
// when access ends, a save or Mark done is sent once, a call changed meanwhile is loaded again,
// a call that visits the elder himself is said and loaded again without ending Shepherding,
// a failed load says so, and the status is drawn as a badge.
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

const origin = 'https://example.test';
const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const territoryFixture = fixture('mobile-territory-servant-v1.json');
const shepFixture = fixture('mobile-shepherding-v1.json');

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

async function waitFor(predicate, description) {
	const deadline = performance.now() + 20_000;
	while (!predicate()) {
		if (performance.now() >= deadline) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

const assignments = {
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

/**
 * The shell connected as an active elder (GET me's canManageShepherding), on the Overview.
 * answer(request) answers a signed request ({route, method, query, body}); undefined falls
 * back to the usual reads. me() is GET me's answer at the time.
 */
async function openShell(t, { answer = () => undefined, me = () => ({ canManageShepherding: true }), prefix }) {
	const dom = new JSDOM(`<!doctype html><html><body>${shellMarkup()}</body></html>`, { url: `${origin}/clm/app/` });
	const doc = dom.window.document;
	const indexedDb = createIndexedDb(await connectedRecord());
	const requests = [];
	const browserNavigator = { standalone: true };
	const globals = {
		crypto: webcrypto,
		document: doc,
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const request = {
				route,
				method: options.method || 'GET',
				query: Object.fromEntries(parsed.searchParams.entries()),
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
					...me(),
				});
			}
			if (route === 'assignments') return json(assignments);
			if (route === 'messages') return json({ messages: [] });
			if (route === 'hall-duties') return json({}, 404);
			if (route === 'territory-servant') return json(territoryFixture.notServant);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'shepherding-calls' && request.method === 'GET') return json(shepFixture.bundle);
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
		// After a save the app says so and then reads the list again: that must end before its globals go.
		await waitFor(() => doc.querySelector('.clm-participant-shell').getAttribute('aria-busy') !== 'true', 'the app to finish');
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
	const message = doc.querySelector('#clm-app-toast-text');
	const subtitle = doc.querySelector('#clm-participant-subtitle');
	await waitFor(() => subtitle.textContent.includes('Updated'), 'the Overview to load');
	const content = doc.querySelector('#clm-shepherding-content');
	const card = (title) => [...content.querySelectorAll('.clm-app-card:not([hidden])')].find((node) => node.querySelector('h2')?.textContent === title);
	const dialog = () => doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]');
	return {
		dom,
		doc,
		message,
		subtitle,
		requests,
		content,
		card,
		dialog,
		cardButton: (title, text) => buttonNamed(card(title), text),
		gets: () => requests.filter((r) => r.route === 'shepherding-calls' && r.method === 'GET'),
		puts: () => requests.filter((r) => r.route === 'shepherding-calls' && r.method === 'PUT'),
		refresh: () => doc.querySelector('#clm-refresh').click(),
		openShepherding: async () => {
			doc.querySelector('[data-clm-view="more"]').click();
			moreItem(doc, 'Shepherding').click();
			await waitFor(() => content.querySelector('.clm-app-card') !== null || content.textContent.includes('could not be loaded'), 'Shepherding to load');
		},
	};
}

function moreItem(doc, label) {
	return [...doc.querySelectorAll('#clm-more-content .clm-more-item')]
		.find((item) => item.querySelector('.clm-more-item-label')?.textContent === label) ?? null;
}

function buttonNamed(root, text) {
	return root ? ([...root.querySelectorAll('button')].find((button) => button.textContent === text) ?? null) : null;
}

const TBD_TITLE = 'Dora Publisher and Sam Publisher';

test('Shepherding asks for the Date TBD calls with undated=1 and lists them', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-shep-undated-' });
	await shell.openShepherding();
	assert.deepEqual(shell.gets().map((r) => r.query), [{ undated: '1' }]);
	assert.ok(shell.card(TBD_TITLE), 'the Date TBD call is listed');
});

test('the status is a badge the stylesheet styles', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-shep-badge-' });
	await shell.openShepherding();
	buttonNamed(shell.content, 'All').click();
	const badge = (title) => shell.card(title).querySelector('.clm-assignment-badges > span');
	assert.equal(badge('Eve Publisher').className, 'clm-badge clm-badge--info');
	assert.equal(badge('Eve Publisher').textContent, 'Completed');
	assert.equal(badge('Dora Publisher').className, 'clm-badge');
	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	for (const name of ['.clm-assignment-badges', '.clm-badge', '.clm-badge--info', '.clm-badge--review', '.clm-badge--cancelled']) {
		assert.ok(css.includes(`${name} {`), `${name} is styled`);
	}
});

test('when a refresh says he no longer manages shepherding, the calls leave the page and Shepherding goes from More', async (t) => {
	let elder = true;
	const shell = await openShell(t, { prefix: 'clm-shep-ended-', me: () => ({ canManageShepherding: elder }) });
	await shell.openShepherding();
	assert.ok(shell.card('Dora Publisher'));
	// Back on More, whose Refresh refreshes the Overview and asks GET me again.
	shell.doc.querySelector('[data-clm-view="more"]').click();
	elder = false;
	shell.subtitle.textContent = '';
	shell.refresh();
	await waitFor(() => shell.subtitle.textContent.includes('Updated'), 'the refresh to finish');
	assert.equal(shell.content.children.length, 0, 'the calls and their notes are gone');
	assert.equal(shell.doc.querySelector('#clm-more-content').hidden, false, 'More stays open');
	assert.equal(moreItem(shell.doc, 'Shepherding'), null);
	assert.ok(moreItem(shell.doc, 'Settings'));
	assert.equal(shell.doc.querySelector('[data-clm-view="more"]').getAttribute('aria-current'), 'page');
});

test('from Shepherding itself, a refresh that ends it goes back to the Overview', async (t) => {
	let elder = true;
	const shell = await openShell(t, {
		prefix: 'clm-shep-ended-open-',
		me: () => ({ canManageShepherding: elder }),
		answer: ({ route }) => (route === 'shepherding-calls' && !elder
			? json({ code: 'shepherding_forbidden', message: 'Only active elders can manage shepherding calls.' }, 403)
			: undefined),
	});
	await shell.openShepherding();
	elder = false;
	shell.refresh();
	await waitFor(() => shell.content.hidden, 'Shepherding to close');
	assert.equal(shell.content.children.length, 0, 'the calls and their notes are gone');
	assert.equal(shell.doc.querySelector('#clm-overview-content').hidden, false, 'back on the Overview');
	assert.equal(shell.doc.querySelector('[data-clm-view="overview"]').getAttribute('aria-current'), 'page');
	shell.doc.querySelector('[data-clm-view="more"]').click();
	assert.equal(moreItem(shell.doc, 'Shepherding'), null);
});

test('a second tap on Save call while the first is on its way sends one call', async (t) => {
	let release;
	const held = new Promise((resolve) => { release = resolve; });
	const shell = await openShell(t, {
		prefix: 'clm-shep-double-save-',
		answer: async ({ route, method }) => {
			if (route === 'shepherding-calls' && method === 'PUT') {
				await held;
				return json(shepFixture.bundle.calls[0]);
			}
			return undefined;
		},
	});
	await shell.openShepherding();
	buttonNamed(shell.content, 'Add shepherding call').click();
	const dialog = shell.dialog();
	const tick = (value) => {
		const box = dialog.querySelector(`input[type="checkbox"][value="${value}"]`);
		box.checked = true;
		box.dispatchEvent(new shell.dom.window.Event('change', { bubbles: true }));
	};
	const bundle = shepFixture.bundle;
	tick(bundle.households[0].id);
	const visitors = bundle.visitors.filter((v) => v.id !== bundle.households[0].id);
	const elder = visitors.find((v) => v.appointment === 'elder');
	tick(elder.id);
	tick(visitors.find((v) => v.id !== elder.id).id);
	const save = buttonNamed(dialog, 'Save call');
	save.click();
	await waitFor(() => shell.puts().length === 1, 'the call to be sent');
	assert.equal(save.disabled, true, 'Save call is off while it is sent');
	save.click();
	save.dispatchEvent(new shell.dom.window.MouseEvent('click'));
	release();
	await waitFor(() => shell.message.textContent === 'Shepherding call saved.', 'the save');
	assert.equal(shell.puts().length, 1, 'one call is sent');
});

test('a second tap on Mark done while the first is on its way sends one change', async (t) => {
	let release;
	const held = new Promise((resolve) => { release = resolve; });
	const shell = await openShell(t, {
		prefix: 'clm-shep-double-done-',
		answer: async ({ route, method }) => {
			if (route === 'shepherding-calls' && method === 'PUT') {
				await held;
				return json(shepFixture.bundle.calls[0]);
			}
			return undefined;
		},
	});
	await shell.openShepherding();
	const done = shell.cardButton('Dora Publisher', 'Mark done');
	done.click();
	await waitFor(() => shell.puts().length === 1, 'the change to be sent');
	assert.equal(done.disabled, true, 'Mark done is off while it is sent');
	done.dispatchEvent(new shell.dom.window.MouseEvent('click'));
	release();
	await waitFor(() => shell.message.textContent === 'Shepherding call marked done.', 'the change');
	assert.equal(shell.puts().length, 1, 'one change is sent');
});

test('a call someone else changed first is loaded again, so the next try uses the latest version', async (t) => {
	const fresh = structuredClone(shepFixture.bundle);
	fresh.calls[0].rowVersion = 3;
	let changed = false;
	const shell = await openShell(t, {
		prefix: 'clm-shep-stale-',
		answer: ({ route, method, body }) => {
			if (route === 'shepherding-calls' && method === 'GET' && changed) return json(fresh);
			if (route === 'shepherding-calls' && method === 'PUT') {
				if (body.rowVersion !== 3) {
					changed = true;
					return json({ code: 'stale_row', message: 'Someone else changed this. Refresh and try again.' }, 409);
				}
				return json(fresh.calls[0]);
			}
			return undefined;
		},
	});
	await shell.openShepherding();
	shell.cardButton('Dora Publisher', 'Mark done').click();
	await waitFor(() => shell.message.textContent.startsWith('Someone else changed this call first.'), 'the refusal');
	assert.equal(shell.message.textContent, 'Someone else changed this call first. The list now shows the latest.');
	assert.equal(shell.gets().length, 2, 'the list was loaded again');

	shell.cardButton('Dora Publisher', 'Edit').click();
	const notes = shell.dialog().querySelector('textarea');
	notes.value = 'Bring the brochure.';
	notes.dispatchEvent(new shell.dom.window.Event('input', { bubbles: true }));
	buttonNamed(shell.dialog(), 'Save call').click();
	await waitFor(() => shell.message.textContent === 'Shepherding call saved.', 'the save with the latest version');
	assert.equal(shell.puts().at(-1).body.rowVersion, 3);
});

const OWN_CALL = 'Another elder must arrange a call that visits you or your family.';

test('a call that visits the elder himself is said and the list loaded again, and he keeps Shepherding', async (t) => {
	// WordPress leaves out the calls that visit him once it knows: shep-call-1 here.
	const without = structuredClone(shepFixture.bundle);
	without.calls = without.calls.filter((call) => call.id !== 'shep-call-1');
	let refused = false;
	const shell = await openShell(t, {
		prefix: 'clm-shep-own-call-',
		answer: ({ route, method }) => {
			if (route === 'shepherding-calls' && method === 'GET' && refused) return json(without);
			if (route === 'shepherding-calls' && method === 'PUT') {
				refused = true;
				return json({ code: 'clm_shepherding_own_call', message: OWN_CALL }, 409);
			}
			return undefined;
		},
	});
	await shell.openShepherding();
	shell.cardButton('Dora Publisher', 'Edit').click();
	const notes = shell.dialog().querySelector('textarea');
	notes.value = 'Bring the brochure.';
	notes.dispatchEvent(new shell.dom.window.Event('input', { bubbles: true }));
	buttonNamed(shell.dialog(), 'Save call').click();
	await waitFor(() => shell.message.textContent === OWN_CALL, 'WordPress\'s words');
	assert.equal(shell.dialog(), null, 'the editor is closed');
	assert.equal(shell.gets().length, 2, 'the list was loaded again');
	assert.equal(shell.card('Dora Publisher'), undefined, 'the call that visits him is gone');
	assert.ok(shell.card(TBD_TITLE), 'the other calls are still shown');
	assert.equal(shell.doc.querySelector('#clm-shepherding-content').hidden, false, 'still on Shepherding');
	assert.equal(shell.doc.querySelector('[data-clm-view="more"]').hidden, false, 'More is still offered');
	shell.doc.querySelector('[data-clm-view="more"]').click();
	assert.ok(moreItem(shell.doc, 'Shepherding'), 'Shepherding is still in More');
});

test('Mark done on a call that visits him has its own words when WordPress sends none, never "Only active elders"', async (t) => {
	let refused = false;
	const shell = await openShell(t, {
		prefix: 'clm-shep-own-call-done-',
		answer: ({ route, method }) => {
			if (route === 'shepherding-calls' && method === 'PUT') {
				refused = true;
				return json({ code: 'shepherding_own_call', message: '' }, 409);
			}
			return undefined;
		},
	});
	await shell.openShepherding();
	shell.cardButton('Dora Publisher', 'Mark done').click();
	await waitFor(() => refused && shell.gets().length === 2 && shell.message.textContent === OWN_CALL, 'the refusal and the reload');
	assert.ok(shell.card('Dora Publisher'), 'Shepherding is still shown');
	assert.equal(shell.message.textContent.includes('Only active elders'), false);
});

test('a load that fails says so on the page, not "Loading"', async (t) => {
	const shell = await openShell(t, {
		prefix: 'clm-shep-load-failed-',
		answer: ({ route }) => (route === 'shepherding-calls'
			? json({ code: 'internal_error', message: 'Shepherding calls could not be read safely.' }, 500)
			: undefined),
	});
	await shell.openShepherding();
	assert.equal(shell.content.querySelector('[role="alert"]')?.textContent, 'Shepherding calls could not be loaded. Check your connection and try again.');
	assert.ok(buttonNamed(shell.content, 'Try again'), 'inline Try again button is shown');
	assert.equal(shell.content.textContent.includes('Loading'), false);
});

test('the shepherding dialog names each field once: no nested labels, the date read once, the households one group', async (t) => {
	const shell = await openShell(t, { prefix: 'clm-shep-labels-' });
	await shell.openShepherding();
	buttonNamed(shell.content, 'Add shepherding call').click();
	const dlg = shell.dialog();
	assert.ok(dlg, 'dialog opened');
	assert.equal(dlg.querySelectorAll('label label').length, 0, 'no nested labels');

	const dateInput = dlg.querySelector('input[type="date"]');
	assert.equal(dateInput.labels.length, 1);
	assert.equal(dateInput.labels[0].textContent.trim(), 'Visit date');
	// "Visit date" is on the page once, as the date's own label: no group around it says it again.
	assert.equal(dateInput.closest('fieldset'), null);
	assert.equal([...dlg.querySelectorAll('span, legend')].filter((node) => node.textContent === 'Visit date').length, 1);
	assert.equal(dlg.querySelector('.clm-sr-only:not([role="status"])'), null);

	const tbdCb = dateInput.labels[0].parentElement.querySelector('input[type="checkbox"]');
	assert.equal(tbdCb.labels.length, 1);
	assert.equal(tbdCb.labels[0].textContent.trim(), 'Date TBD (set a date later)');
	assert.equal(tbdCb.labels[0].parentElement, dateInput.labels[0].parentElement, 'beside the date, not inside its label');
	tbdCb.labels[0].click();
	assert.equal(tbdCb.checked, true);
	assert.equal(dateInput.disabled, true);

	const search = dlg.querySelector('input[type="search"]');
	assert.equal(search.labels.length, 1);
	assert.equal(search.labels[0].textContent.trim(), 'Filter publishers or families');
	const group = search.closest('fieldset');
	assert.equal(group.className, 'clm-app-fieldset');
	assert.equal(group.firstElementChild?.tagName, 'LEGEND');
	assert.equal(group.querySelector(':scope > legend')?.textContent, 'Publishers / families visited (sorted by surname)');
	assert.ok(group.querySelectorAll('.clm-household-list input[type="checkbox"]').length > 0, 'the tick boxes are in the group');

	const visitorList = dlg.querySelector('.clm-visitor-list');
	const visitorGroup = visitorList.closest('fieldset');
	assert.ok(visitorGroup, 'visiting brothers checkboxes sit inside a fieldset');
	assert.equal(visitorGroup.className, 'clm-app-fieldset');
	assert.equal(visitorGroup.firstElementChild?.tagName, 'LEGEND');
	assert.equal(visitorGroup.firstElementChild?.textContent, 'Visiting brothers (2, at least one elder)');
	assert.ok(visitorGroup.querySelectorAll('.clm-visitor-list input[type="checkbox"]').length > 0);

	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	assert.match(css, /\.clm-app-fieldset \{[^}]*border: 0;[^}]*min-width: 0;/);
});

test('the outline search has a label, and its placeholder says what to type', async (t) => {
	const shell = await openShell(t, {
		prefix: 'clm-outline-label-',
		answer: ({ route, method }) => {
			if (route === 'assignments') return json({ ...assignments, selfService: { publicTalkOutlines: { enabled: true, approved: true } } });
			if (route === 'my-public-talk-outlines' && method === 'GET') {
				return json({
					outlines: [
						{ id: 'out-1', number: 1, title: 'How Well Do You Know God?', active: true },
						{ id: 'out-2', number: 2, title: 'Will You Be a Survivor?', active: true },
					],
					selected: [],
					pending: null,
				});
			}
			return undefined;
		},
	});
	shell.doc.querySelector('[data-clm-view="more"]').click();
	moreItem(shell.doc, 'Talk outlines').click();
	await waitFor(() => shell.doc.querySelector('input[type="search"]') !== null, 'the outline chooser');
	assert.equal(shell.doc.querySelector('#clm-participant-title').textContent, 'Talk outlines');
	const filter = shell.doc.querySelector('input[type="search"]');
	assert.equal(filter.labels.length, 1);
	assert.equal(filter.labels[0].textContent, 'Search outlines');
	assert.equal(filter.placeholder, 'Number or title');
	// Still filters by number and by title.
	const rows = () => [...shell.doc.querySelectorAll('input[data-outline-id]')].filter((box) => !box.closest('label').hidden).map((box) => box.dataset.outlineId);
	for (const [typed, shown] of [['2.', ['out-2']], ['know god', ['out-1']], ['', ['out-1', 'out-2']]]) {
		filter.value = typed;
		filter.dispatchEvent(new shell.dom.window.Event('input', { bubbles: true }));
		assert.deepEqual(rows(), shown);
	}
});

test('Shepherding filter chips preserve keyboard focus across redraws including empty results', async (t) => {
	const upcomingOnly = {
		...structuredClone(shepFixture.bundle),
		calls: shepFixture.bundle.calls.filter((call) => call.status !== 'completed'),
	};
	const shell = await openShell(t, {
		prefix: 'clm-shep-focus-',
		answer: ({ route, method }) => (route === 'shepherding-calls' && method === 'GET' ? json(upcomingOnly) : undefined),
	});
	await shell.openShepherding();
	const chip = (id) => shell.content.querySelector(`[data-clm-shepherding-filter="${id}"]`);

	// Initial load must not steal focus into the filter bar.
	assert.equal(shell.content.contains(shell.doc.activeElement), false);

	// Completed filter returns an empty state, yet focus stays on the rebuilt Completed chip.
	const completedChip = chip('completed');
	assert.ok(completedChip);
	completedChip.focus();
	completedChip.click();
	const rebuiltCompleted = chip('completed');
	assert.notEqual(rebuiltCompleted, completedChip);
	assert.equal(rebuiltCompleted.getAttribute('aria-pressed'), 'true');
	assert.equal(shell.doc.activeElement, rebuiltCompleted);
	assert.match(shell.content.textContent, /No completed calls in this period\./);

	// Switching to All restores focus to the rebuilt All chip.
	const allChip = chip('all');
	allChip.focus();
	allChip.click();
	const rebuiltAll = chip('all');
	assert.notEqual(rebuiltAll, allChip);
	assert.equal(rebuiltAll.getAttribute('aria-pressed'), 'true');
	assert.equal(shell.doc.activeElement, rebuiltAll);
});

test('a screen reader hears how many calls or outlines a filter shows, and nothing once the page is left', async (t) => {
	const shell = await openShell(t, {
		prefix: 'clm-filter-status-',
		answer: ({ route }) => {
			if (route === 'assignments') return json({ ...assignments, selfService: { publicTalkOutlines: { enabled: true, approved: true } } });
			if (route === 'my-public-talk-outlines') {
				return json({ outlines: [{ id: 'out-1', number: 1, title: 'Outline One', active: true }, { id: 'out-2', number: 2, title: 'Outline Two', active: true }], selected: [], pending: null });
			}
			return undefined;
		},
	});
	const pause = () => t.mock.timers.tick(275);
	await shell.openShepherding();
	const status = shell.content.querySelector('[role="status"]');
	const chip = (id) => shell.content.querySelector(`[data-clm-shepherding-filter="${id}"]`);
	t.mock.timers.enable({ apis: ['setTimeout'] });
	pause();
	assert.equal(status.textContent, '', 'opening the page is no filter');
	chip('all').click();
	assert.equal(shell.content.querySelector('[role="status"]'), status, 'the line was there before its words');
	pause();
	const cards = shell.content.querySelectorAll('.clm-app-card').length;
	assert.ok(cards > 1);
	assert.equal(status.textContent, `${cards} shepherding calls shown.`);
	chip('section-last-visits').click();
	assert.equal(status.textContent, '', 'the calls are no longer shown');
	chip('section-calls').click();
	chip('upcoming').click();
	shell.doc.querySelector('[data-clm-view="more"]').click();
	pause();
	assert.equal(status.textContent, '');
	t.mock.timers.reset();

	moreItem(shell.doc, 'Talk outlines').click();
	await waitFor(() => shell.doc.querySelector('.clm-outlines') !== null, 'the outline chooser');
	const section = shell.doc.querySelector('.clm-outlines');
	const before = section.querySelectorAll('p:not(.clm-sr-only)').length;
	const filter = section.querySelector('input[type="search"]');
	t.mock.timers.enable({ apis: ['setTimeout'] });
	for (const [typed, said] of [['two', '1 outline matches.'], ['zzz', 'No outlines match.'], ['', '2 outlines shown.']]) {
		filter.value = typed;
		filter.dispatchEvent(new shell.dom.window.Event('input', { bubbles: true }));
		pause();
		assert.equal(section.querySelector('[role="status"]').textContent, said);
	}
	assert.equal(section.querySelectorAll('p:not(.clm-sr-only)').length, before, 'no new words in sight');
	t.mock.timers.reset();
});

const overviewFixture = fixture('mobile-shepherding-overview-v1.json');
const elderOverview = { ...overviewFixture.overview, ownFamilyLeftOut: true };
const overviewGets = (shell) => shell.requests.filter((r) => r.route === 'shepherding-calls/overview');
const titles = (shell) => [...shell.content.querySelectorAll('.clm-app-card:not([hidden]) h2')].map((node) => node.textContent);

test('the last visits are read when they are opened, and a call can be added for a publisher there', async (t) => {
	const shell = await openShell(t, {
		prefix: 'clm-shep-last-visits-',
		answer: ({ route, method }) => {
			if (route === 'shepherding-calls/overview') return json(elderOverview);
			return route === 'shepherding-calls' && method === 'PUT' ? json(shepFixture.bundle.calls[0]) : undefined;
		},
	});
	await shell.openShepherding();
	assert.equal(overviewGets(shell).length, 0);
	buttonNamed(shell.content, 'Last visits').click();
	await waitFor(() => shell.content.textContent.includes(overviewFixture.countText), 'the last visits');
	assert.deepEqual(titles(shell), ['Alan Elder', 'Sam Publisher', 'Dora Publisher']);
	assert.ok(shell.card('Alan Elder').textContent.includes(overviewFixture.noRecordText));
	assert.equal(shell.card('Alan Elder').querySelector('.clm-badge'), null, 'no record has its own words, not the badge');
	assert.equal(shell.card('Dora Publisher').querySelector('.clm-badge').textContent, 'Due');
	assert.match(shell.card('Dora Publisher').textContent, /Last visit: 10 Jan 2026.*Visit planned: 14 Jan 2027/);
	assert.match(shell.card('Sam Publisher').textContent, /Visit planned: Date TBD/);
	assert.ok(shell.content.textContent.includes(overviewFixture.ownFamilyText));

	buttonNamed(shell.content, 'Everyone').click();
	assert.equal(titles(shell).at(-1), 'Eve Publisher');
	const add = shell.cardButton('Eve Publisher', 'Add call');
	assert.equal(add.getAttribute('aria-label'), 'Add call: Eve Publisher');
	add.click();
	await waitFor(() => shell.dialog() !== null, 'the call form');
	assert.match(shell.dialog().textContent, /Visiting Eve Publisher\./);
	const ticked = () => [...shell.dialog().querySelectorAll('.clm-household-list input:checked')].map((box) => box.value);
	assert.deepEqual(ticked(), ['participant-household-8']);
	for (const id of ['participant-elder-1', 'participant-servant-2']) shell.dialog().querySelector(`.clm-visitor-list input[value="${id}"]`).click();
	buttonNamed(shell.dialog(), 'Save call').click();
	await waitFor(() => overviewGets(shell).length === 2, 'the last visits read again');
	assert.deepEqual(shell.puts()[0].body.householdParticipantIds, ['participant-household-8']);
	await waitFor(() => titles(shell).at(-1) === 'Eve Publisher', 'Everyone is still chosen');
});

test('a refresh keeps the name being typed, and a publisher added since is ticked in the form', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	const overview = structuredClone(elderOverview);
	let gate = null;
	const shell = await openShell(t, {
		prefix: 'clm-shep-last-visits-typing-',
		answer: async ({ route, method }) => {
			if (route === 'shepherding-calls/overview') {
				if (gate) await gate.promise;
				return json(overview);
			}
			return route === 'shepherding-calls' && method === 'GET' ? json(bundle) : undefined;
		},
	});
	await shell.openShepherding();
	const added = { id: 'participant-new-1', displayName: 'Nina New', firstName: 'Nina', lastName: 'New' };
	overview.publishers.unshift({ ...overview.publishers[0], ...added });
	bundle.households.push({ ...bundle.households[0], ...added, familyId: null, familyName: null });
	buttonNamed(shell.content, 'Last visits').click();
	await waitFor(() => titles(shell).length === 4, 'the last visits');

	const search = shell.content.querySelector('input[type="search"]');
	gate = {};
	gate.promise = new Promise((resolve) => { gate.done = resolve; });
	const before = overviewGets(shell).length;
	shell.refresh();
	await waitFor(() => overviewGets(shell).length > before, 'the last visits to be asked for again');
	search.focus();
	search.value = 'dora';
	search.dispatchEvent(new shell.dom.window.Event('input', { bubbles: true }));
	overview.publishers[3].lastVisitDate = '2025-12-01';
	gate.done();
	await waitFor(() => shell.card('Dora Publisher')?.textContent.includes('1 Dec 2025'), 'the newer answer');
	assert.equal(shell.doc.activeElement, search);
	assert.equal(shell.content.querySelector('input[type="search"]').value, 'dora');
	assert.deepEqual(titles(shell), ['Dora Publisher']);
	await waitFor(() => shell.doc.querySelector('.clm-participant-shell').getAttribute('aria-busy') !== 'true', 'the refresh to finish');

	// Added after the calls were last read.
	const later = { ...added, id: 'participant-new-2', displayName: 'Omar Later', firstName: 'Omar', lastName: 'Later' };
	overview.publishers.unshift({ ...overview.publishers[0], ...later });
	bundle.households.push({ ...bundle.households[0], ...later, familyId: null, familyName: null });
	search.value = '';
	search.dispatchEvent(new shell.dom.window.Event('input', { bubbles: true }));
	buttonNamed(shell.content, 'Calls').click();
	buttonNamed(shell.content, 'Last visits').click();
	await waitFor(() => titles(shell).includes('Omar Later'), 'the last visits');
	const reads = shell.gets().length;
	shell.cardButton('Omar Later', 'Add call').click();
	await waitFor(() => shell.dialog() !== null, 'the call form');
	assert.equal(shell.gets().length, reads + 1);
	assert.equal(shell.dialog().querySelector('.clm-household-list input[value="participant-new-2"]').checked, true);
});

test('a refused or failed read of the last visits: access lost ends Shepherding, anything else can be tried again', async (t) => {
	let answer = () => json({ code: 'clm_internal_error', message: 'Not now.' }, 500);
	const shell = await openShell(t, {
		prefix: 'clm-shep-last-visits-fail-',
		answer: ({ route }) => (route === 'shepherding-calls/overview' ? answer() : undefined),
	});
	await shell.openShepherding();
	buttonNamed(shell.content, 'Last visits').click();
	await waitFor(() => shell.content.querySelector('[data-clm-retry]') !== null, 'the error card');
	assert.ok(buttonNamed(shell.content, 'Calls'), 'the calls can still be opened');
	answer = () => json(elderOverview);
	shell.content.querySelector('[data-clm-retry]').click();
	await waitFor(() => titles(shell).length === 3, 'the last visits');
	answer = () => json({ code: 'clm_shepherding_forbidden', message: 'Only elders can manage shepherding calls.' }, 403);
	shell.refresh();
	await waitFor(() => shell.message.textContent === 'Only active elders can manage shepherding calls.', 'access lost');
	assert.equal(shell.content.textContent, '');
});

/** The last visits after the fixture's skip, in the order WordPress then sends. */
function skippedOverview(before = overviewFixture.overview) {
	const { publisherId, publisher, order } = overviewFixture.skip;
	const byId = new Map(before.publishers.map((person) => [person.id, person.id === publisherId ? { ...person, ...publisher } : person]));
	return { ...before, publishers: order.map((id) => byId.get(id)) };
}

test('an elder skips a publisher who is due after a question, and undoes it', async (t) => {
	const { skip } = overviewFixture;
	let overview = structuredClone(elderOverview);
	let refusal = null;
	const shell = await openShell(t, {
		prefix: 'clm-shep-skip-',
		answer: ({ route, method, body }) => {
			if (route === 'shepherding-calls/overview') return json(overview);
			if (method !== 'PUT' || !route.startsWith('shepherding-calls/skips/')) return undefined;
			if (refusal) return refusal();
			overview = body.skip ? skippedOverview(elderOverview) : structuredClone(elderOverview);
			return json(overview);
		},
	});
	const sent = () => shell.requests.filter((r) => r.route.startsWith('shepherding-calls/skips/'));
	const ask = async () => {
		shell.cardButton('Sam Publisher', skip.buttonText).focus();
		shell.cardButton('Sam Publisher', skip.buttonText).click();
		await waitFor(() => shell.dialog() !== null, 'the question');
	};
	await shell.openShepherding();
	buttonNamed(shell.content, 'Last visits').click();
	await waitFor(() => shell.content.textContent.includes(overviewFixture.countText), 'the last visits');
	assert.equal(shell.cardButton('Sam Publisher', skip.buttonText).getAttribute('aria-label'), `${skip.buttonText}: Sam Publisher`);
	await ask();
	assert.ok(shell.dialog().textContent.includes(skip.questionTitle) && shell.dialog().textContent.includes(skip.questionText));
	buttonNamed(shell.dialog(), 'Close').click();
	assert.equal(sent().length, 0);
	await ask();
	buttonNamed(shell.dialog(), skip.buttonText).click();
	await waitFor(() => shell.message.textContent === skip.savedText, 'the skip');
	assert.deepEqual(sent().map(({ route, body }) => ({ route, body })), [{ route: `shepherding-calls/skips/${skip.publisherId}`, body: skip.request }]);
	assert.equal(shell.dialog(), null);
	assert.ok(shell.content.textContent.includes(skip.countText));
	assert.deepEqual(titles(shell), ['Alan Elder', 'Dora Publisher']);
	assert.equal(shell.doc.activeElement?.closest('.clm-app-card')?.querySelector('h2')?.textContent, 'Dora Publisher', 'the focus stays in the list');
	assert.equal(overviewGets(shell).length, 1, 'the answer is the new list');

	buttonNamed(shell.content, 'Everyone').click();
	assert.deepEqual(titles(shell), ['Alan Elder', 'Dora Publisher', 'Sam Publisher', 'Eve Publisher']);
	assert.ok(shell.card('Sam Publisher').textContent.includes(skip.skippedText));
	assert.ok(!shell.cardButton('Eve Publisher', skip.buttonText), 'not due, so nothing to skip');
	shell.cardButton('Sam Publisher', skip.undoText).click();
	await waitFor(() => shell.message.textContent === skip.undoneText, 'the skip undone');
	assert.deepEqual(sent()[1].body, skip.undoRequest);
	assert.ok(shell.content.textContent.includes(overviewFixture.countText));

	// Another failure is said in the question, which stays; someone else first reads the list again.
	refusal = () => json({ code: 'clm_internal_error', message: 'Not now.' }, 500);
	await ask();
	buttonNamed(shell.dialog(), skip.buttonText).click();
	await waitFor(() => shell.dialog()?.querySelector('[role="alert"]:not([hidden])')?.textContent, 'the failure');
	overview = skippedOverview(elderOverview);
	refusal = () => json({ code: 'clm_stale_row', message: 'Someone else changed this. Refresh and try again.' }, 409);
	await waitFor(() => !buttonNamed(shell.dialog(), skip.buttonText).disabled, 'the button');
	buttonNamed(shell.dialog(), skip.buttonText).click();
	await waitFor(() => shell.message.textContent === skip.changedText, 'the latest list');
	assert.equal(shell.dialog(), null);
	assert.ok(shell.card('Sam Publisher').textContent.includes(skip.skippedText));
	refusal = () => json({ code: 'clm_shepherding_forbidden', message: 'Only elders can manage shepherding calls.' }, 403);
	shell.cardButton('Sam Publisher', skip.undoText).click();
	await waitFor(() => shell.message.textContent === 'Only active elders can manage shepherding calls.', 'access lost');
	assert.equal(shell.content.textContent, '');
});

test('an answer from a plugin without skips offers none', async (t) => {
	const { skipUntil, ...older } = elderOverview;
	assert.ok(skipUntil);
	older.publishers = older.publishers.map((person) => Object.fromEntries(Object.entries(person).filter(([key]) => key !== 'skippedUntil')));
	const shell = await openShell(t, {
		prefix: 'clm-shep-skip-older-',
		answer: ({ route }) => (route === 'shepherding-calls/overview' ? json(older) : undefined),
	});
	await shell.openShepherding();
	buttonNamed(shell.content, 'Last visits').click();
	await waitFor(() => shell.content.textContent.includes(overviewFixture.countText), 'the last visits');
	assert.doesNotMatch(shell.content.textContent, /skip/i);
});

test('shepherdingOverviewView toggles cards in place, keeps search caret across clmShowOverview, and focuses count when last filtered card is skipped', async () => {
	const core = await import(new URL('../assets/participant-web-core-v1.mjs', import.meta.url));
	const dom = new JSDOM('<!doctype html><html><body></body></html>');
	const doc = dom.window.document;
	const parsed = core.parseShepherdingOverview(overviewFixture.overview);
	const filters = { view: 'due', group: null, query: '' };
	const clicked = [];
	let pendingSkip = null;
	const view = core.shepherdingOverviewView(doc, {
		overview: parsed,
		filters,
		onAddCall: (person) => clicked.push(person.id),
		onSkip: (change) => { pendingSkip = change; },
	});
	doc.body.append(view);

	const list = view.querySelector(':scope > .clm-dialog-stack');
	const empty = view.querySelector(':scope > .clm-empty-state');
	const count = view.querySelector('p[role="status"]');
	const search = view.querySelector('input[type="search"]');
	const initialCards = [...list.querySelectorAll('article.clm-app-card')];
	assert.equal(initialCards.length, parsed.publishers.length);

	let replaceCalls = 0;
	const origReplace = list.replaceChildren.bind(list);
	list.replaceChildren = (...args) => {
		replaceCalls += 1;
		return origReplace(...args);
	};

	// Typing in search toggles hidden in place without replaceChildren or rebuilding listeners.
	search.focus();
	search.value = 'sam';
	search.setSelectionRange(2, 2);
	search.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	assert.equal(replaceCalls, 0);
	assert.deepEqual([...list.querySelectorAll('article.clm-app-card')], initialCards);
	assert.deepEqual(
		[...list.querySelectorAll('article.clm-app-card:not([hidden]) h2')].map((h) => h.textContent),
		['Sam Publisher']
	);
	assert.equal(list.hidden, false);
	assert.equal(empty.hidden, true);
	list.querySelector('article.clm-app-card:not([hidden]) button[data-clm-action="add"]').click();
	assert.deepEqual(clicked, [overviewFixture.skip.publisherId]);

	// clmShowOverview refreshes cards while preserving active search input value and caret.
	search.focus();
	search.setSelectionRange(2, 2);
	view.clmShowOverview(core.parseShepherdingOverview(overviewFixture.overview));
	assert.equal(doc.activeElement, search);
	assert.equal(search.value, 'sam');
	assert.equal(search.selectionStart, 2);
	assert.equal(search.selectionEnd, 2);

	// Skipping the only visible filtered card moves focus to count via clmFocusAfterSkip.
	const skipBtn = list.querySelector('article.clm-app-card:not([hidden]) button[data-clm-action="skip"]');
	skipBtn.focus();
	skipBtn.click();
	assert.ok(pendingSkip);
	view.clmShowOverview(core.parseShepherdingOverview(skippedOverview()));
	view.clmFocusAfterSkip();
	assert.equal(list.hidden, true);
	assert.equal(empty.hidden, false);
	assert.equal(empty.textContent, 'No publishers match.');
	assert.equal(doc.activeElement, count);
	dom.window.close();
});

test('the space above the first card shown is changed for the last visits only, not for every list of cards', () => {
	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	// A stronger or wider sibling rule would put space back between the names of the swap dialog
	// (.clm-choice-card + .clm-choice-card) and above every card that follows a heading.
	assert.match(css, /\n\.clm-app-card \+ \.clm-app-card,\n/);
	assert.doesNotMatch(css, /(?:^|,)\s*\.clm-app-card\S* ~ \.clm-app-card/m);
	assert.match(css, /\n\.clm-last-visits \.clm-app-card:not\(\[hidden\]\) ~ \.clm-app-card \{\s*margin-top: 1rem;/);
});

test('Mark done moves focus to the active filter tab, never to another call that one more Enter would mark', async (t) => {
	const base = structuredClone(shepFixture.bundle);
	const secondCall = {
		...structuredClone(base.calls[0]),
		id: 'shep-call-4',
		visitDate: '2027-01-16',
		householdName: 'Sam Publisher',
		householdParticipantId: 'participant-household-7',
		households: [{ participantId: 'participant-household-7', name: 'Sam Publisher' }],
	};
	const thirdCall = {
		...structuredClone(base.calls[0]),
		id: 'shep-call-5',
		visitDate: '2027-01-18',
		householdName: 'Eve Publisher',
		householdParticipantId: 'participant-household-8',
		households: [{ participantId: 'participant-household-8', name: 'Eve Publisher' }],
	};
	const state = {
		...base,
		// Keep Date TBD call (shep-call-3, no Mark done) plus three dated upcoming calls.
		calls: [base.calls[0], secondCall, thirdCall, base.calls[2]],
	};
	const shell = await openShell(t, {
		prefix: 'clm-shep-done-focus-',
		answer: ({ route, method, body }) => {
			if (route === 'shepherding-calls' && method === 'GET') return json(state);
			if (route === 'shepherding-calls' && method === 'PUT') {
				const target = state.calls.find((call) => call.id === body.id);
				target.status = body.status;
				target.rowVersion += 1;
				return json(target);
			}
			return undefined;
		},
	});
	await shell.openShepherding();

	const upcomingChip = () => shell.content.querySelector('[data-clm-shepherding-filter="upcoming"]');
	// 1. Mark done on the first dated call.
	const firstDone = shell.cardButton('Dora Publisher', 'Mark done');
	assert.equal(firstDone.dataset.clmShepherdingDone, 'shep-call-1');
	firstDone.focus();
	assert.equal(shell.doc.activeElement, firstDone);
	firstDone.click();
	await waitFor(() => shell.card('Dora Publisher') === undefined, 'first call to leave Upcoming');
	assert.equal(shell.doc.activeElement, upcomingChip());

	// 2. Tapped on an iPhone, the button never had the focus: none is moved.
	const lastDone = shell.cardButton('Eve Publisher', 'Mark done');
	shell.doc.activeElement.blur();
	lastDone.click();
	await waitFor(() => shell.card('Eve Publisher') === undefined, 'last call to leave Upcoming');
	assert.equal(shell.doc.activeElement, shell.doc.body);

	// 3. Mark done on the only remaining dated call: the Date TBD card is left.
	const onlyDone = shell.cardButton('Sam Publisher', 'Mark done');
	onlyDone.focus();
	onlyDone.click();
	await waitFor(() => shell.card('Sam Publisher') === undefined, 'final dated call to leave Upcoming');
	assert.ok(shell.card(TBD_TITLE), 'Date TBD card still shown');
	assert.equal(shell.doc.activeElement, upcomingChip());
});

test('Mark done on the only card in an otherwise empty list moves focus to the active filter tab', async (t) => {
	const state = {
		...structuredClone(shepFixture.bundle),
		calls: [structuredClone(shepFixture.bundle.calls[0])],
	};
	const shell = await openShell(t, {
		prefix: 'clm-shep-done-empty-',
		answer: ({ route, method, body }) => {
			if (route === 'shepherding-calls' && method === 'GET') return json(state);
			if (route === 'shepherding-calls' && method === 'PUT') {
				state.calls[0].status = body.status;
				state.calls[0].rowVersion += 1;
				return json(state.calls[0]);
			}
			return undefined;
		},
	});
	await shell.openShepherding();
	const doneBtn = shell.cardButton('Dora Publisher', 'Mark done');
	doneBtn.focus();
	doneBtn.click();
	await waitFor(() => shell.content.textContent.includes('No calls are arranged from today.'), 'empty Upcoming state');
	const upcomingChip = shell.content.querySelector('[data-clm-shepherding-filter="upcoming"]');
	assert.equal(shell.doc.activeElement, upcomingChip);
});

test('Mark done failure preserves error-toast focus and restores focus to originating button on dismiss or body fallback', async (t) => {
	const shell = await openShell(t, {
		prefix: 'clm-shep-done-error-',
		answer: ({ route, method }) => {
			if (route === 'shepherding-calls' && method === 'PUT') {
				return json({ code: 'internal_error', message: 'Could not save the call right now.' }, 500);
			}
			return undefined;
		},
	});
	await shell.openShepherding();
	const doneBtn = shell.cardButton('Dora Publisher', 'Mark done');
	doneBtn.focus();
	doneBtn.click();
	const toast = shell.doc.querySelector('#clm-app-toast');
	await waitFor(() => shell.puts().length === 1 && !doneBtn.disabled && !toast.hidden, 'error toast and re-enabled button');

	// Intentional error-toast focus is preserved, and dismissing the toast returns focus to the originating button.
	assert.equal(shell.doc.activeElement, toast);
	shell.doc.querySelector('#clm-app-toast-dismiss').click();
	assert.equal(shell.doc.activeElement, doneBtn);

	// If focus falls back to document.body (e.g. toast does not take focus), the re-enabled originating button regains focus.
	const origToastFocus = toast.focus.bind(toast);
	toast.focus = () => {};
	try {
		doneBtn.focus();
		doneBtn.click();
		await waitFor(() => !doneBtn.disabled && shell.puts().length === 2, 'second failed request to settle');
		assert.equal(shell.doc.activeElement, doneBtn);
	} finally {
		toast.focus = origToastFocus;
	}
});

test('Mark done does not steal focus when the user moves focus away or switches filters while in flight', async (t) => {
	const base = structuredClone(shepFixture.bundle);
	const secondCall = {
		...structuredClone(base.calls[0]),
		id: 'shep-call-4',
		visitDate: '2027-01-16',
		householdName: 'Sam Publisher',
		householdParticipantId: 'participant-household-7',
		households: [{ participantId: 'participant-household-7', name: 'Sam Publisher' }],
	};
	const state = {
		...base,
		calls: [base.calls[0], secondCall],
	};
	let releasePut = null;
	const shell = await openShell(t, {
		prefix: 'clm-shep-done-inflight-',
		answer: async ({ route, method, body }) => {
			if (route === 'shepherding-calls' && method === 'GET') return json(state);
			if (route === 'shepherding-calls' && method === 'PUT') {
				await new Promise((resolve) => { releasePut = resolve; });
				const target = state.calls.find((call) => call.id === body.id);
				target.status = body.status;
				target.rowVersion += 1;
				return json(target);
			}
			return undefined;
		},
	});
	await shell.openShepherding();

	// 1. User tabs away to a nav button outside shepherdingContent while Mark done is in flight.
	const firstDone = shell.cardButton('Dora Publisher', 'Mark done');
	firstDone.focus();
	firstDone.click();
	await waitFor(() => releasePut !== null, 'first PUT in flight');
	const navBtn = shell.doc.querySelector('[data-clm-view="overview"]');
	navBtn.focus();
	assert.equal(shell.doc.activeElement, navBtn);
	const finishFirst = releasePut;
	releasePut = null;
	finishFirst();
	await waitFor(() => shell.card('Dora Publisher') === undefined, 'first call completed');
	assert.equal(shell.doc.activeElement, navBtn, 'focus outside shepherdingContent is not stolen');

	// 2. User switches to Completed filter while Mark done is in flight -> filter focus stays on Completed chip.
	const secondDone = shell.cardButton('Sam Publisher', 'Mark done');
	secondDone.focus();
	secondDone.click();
	await waitFor(() => releasePut !== null, 'second PUT in flight');
	const completedChip = shell.content.querySelector('[data-clm-shepherding-filter="completed"]');
	completedChip.focus();
	completedChip.click();
	const finishSecond = releasePut;
	releasePut = null;
	finishSecond();
	await waitFor(() => shell.gets().length === 3 && shell.doc.querySelector('.clm-participant-shell').getAttribute('aria-busy') !== 'true', 'second reload to finish');
	assert.equal(shell.doc.activeElement, shell.content.querySelector('[data-clm-shepherding-filter="completed"]'));
});

test('Shepherding Calls and Last visits cards use h2 headings and call actions include household-specific aria-labels', async (t) => {
	const bundle = structuredClone(shepFixture.bundle);
	bundle.canDelete = true;
	const shell = await openShell(t, {
		prefix: 'clm-shep-a11y-',
		answer: ({ route, method }) => {
			if (route === 'shepherding-calls' && method === 'GET') return json(bundle);
			if (route === 'shepherding-calls/overview') return json(elderOverview);
			return undefined;
		},
	});
	await shell.openShepherding();

	assert.equal(shell.content.querySelectorAll('h3').length, 0, 'Calls view should not skip from h1 to h3');
	const doraCard = shell.card('Dora Publisher');
	assert.ok(doraCard);
	const doraHeading = doraCard.querySelector('h2.clm-assignment-title');
	assert.equal(doraHeading?.textContent, 'Dora Publisher');

	const doneBtn = shell.cardButton('Dora Publisher', 'Mark done');
	const editBtn = shell.cardButton('Dora Publisher', 'Edit');
	const deleteBtn = shell.cardButton('Dora Publisher', 'Delete');
	assert.equal(doneBtn?.getAttribute('aria-label'), 'Mark done: Dora Publisher');
	assert.equal(editBtn?.getAttribute('aria-label'), 'Edit: Dora Publisher');
	assert.equal(deleteBtn?.getAttribute('aria-label'), 'Delete: Dora Publisher');

	const tbdCard = shell.card(TBD_TITLE);
	assert.ok(tbdCard?.querySelector('h2.clm-assignment-title'));
	assert.equal(shell.cardButton(TBD_TITLE, 'Edit')?.getAttribute('aria-label'), `Edit: ${TBD_TITLE}`);
	assert.equal(shell.cardButton(TBD_TITLE, 'Delete')?.getAttribute('aria-label'), `Delete: ${TBD_TITLE}`);

	buttonNamed(shell.content, 'Last visits').click();
	await waitFor(() => shell.content.textContent.includes(overviewFixture.countText), 'the last visits');
	assert.equal(shell.content.querySelectorAll('h3').length, 0, 'Last visits view should not skip from h1 to h3');
	assert.ok(shell.card('Alan Elder')?.querySelector('h2.clm-assignment-title'));
});


