// Node-native JSDOM integration tests verifying ARIA validation linking across both
// Participant Web App and Administrator Web App shells, plus CSS & module guardrails.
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
const shepFixture = fixture('mobile-shepherding-v1.json');
const reportsFixture = fixture('mobile-self-reports-v1.json');
const emergencyFixture = fixture('mobile-self-emergency-info-v1.json');
const groupVisitsFixture = fixture('mobile-group-visits-v1.json');
const scheduleFixture = fixture('mobile-schedule-v2.json');
const territoryServantFixture = fixture('mobile-territory-servant-v1.json');

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

async function waitFor(predicate, description, diag = null) {
	const deadline = performance.now() + 4_000;
	while (!predicate()) {
		if (performance.now() >= deadline) {
			const extra = typeof diag === 'function' ? `\nState: ${diag()}` : '';
			throw new Error(`Timed out waiting for ${description}.${extra}`);
		}
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function shellMarkup() {
	const template = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
	const values = {
		rest_root: `${origin}/wp-json/clm-mobile/v1/`,
		app_url: `${origin}/clm/app/`,
		service_worker_url: `${origin}/clm/app/service-worker`,
		version: '0.1.345',
	};
	return template.slice(template.indexOf('<body>') + 6, template.indexOf('</body>'))
		.replace(/<\?php\s+esc_(?:html|attr)_e\(\s*'((?:[^'\\]|\\.)*)',\s*'clm-overseer-suite'\s*\);\s*\?>/g, (_, text) => text.replace(/\\'/g, "'"))
		.replace(/<\?php\s+echo\s+esc_(?:url|attr)\(\s*\$(\w+)\s*\);\s*\?>/g, (_, name) => values[name] ?? '')
		.replace(/<\?php[\s\S]*?\?>/g, '')
		.replace(/<script[\s\S]*?<\/script>/g, '');
}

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
		createObjectStore(name) { store(dbName, name); },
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
						clear() { records.clear(); finish(); },
						delete(key) { records.delete(key); finish(); },
						get: (key) => read(() => records.get(key)),
						getAllKeys: () => read(() => [...records.keys()]),
						put(value, key) { records.set(key, value); finish(); },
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
	};
}

async function connectedRecord(deviceId = 'aria-test-device') {
	const signingKeys = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const storageKey = await webcrypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
	const session = {
		deviceId,
		mode: 'participant',
		scopes: ['session:self', 'assignments:self'],
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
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
		connectionOwner: 'aria-owner',
		enrollmentStartedAt: null,
		enrollmentOwner: null,
		enrollmentLeaseUntil: 0,
	};
}

async function bootParticipantShell(t, routes) {
	const dom = new JSDOM(`<!doctype html><html><body>${shellMarkup()}</body></html>`, { url: `${origin}/clm/app/` });
	const doc = dom.window.document;
	const indexedDb = createIndexedDb(await connectedRecord());
	const browserNavigator = { standalone: true, onLine: true };
	const globals = {
		crypto: webcrypto,
		document: doc,
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const method = (options.method || 'GET').toUpperCase();
			const key = `${method} ${route}`;
			if (typeof routes[key] === 'function') return routes[key]();
			if (routes[key]) return json(routes[key]);
			if (routes[route]) return json(routes[route]);
			return json({ code: 'not_found', message: `Unexpected ${key}` }, 404);
		},
		Element: dom.window.Element,
		Event: dom.window.Event,
		CustomEvent: dom.window.CustomEvent,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		Node: dom.window.Node,
		indexedDB: indexedDb,
		localStorage: dom.window.localStorage,
		navigator: browserNavigator,
		performance,
		sessionStorage: dom.window.sessionStorage,
		window: {
			addEventListener() {},
			removeEventListener() {},
			clearTimeout,
			confirm: () => true,
			crypto: webcrypto,
			document: doc,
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
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	const dir = await mkdtemp(join(tmpdir(), 'clm-aria-participant-'));
	t.after(async () => {
		await waitFor(() => doc.querySelector('.clm-participant-shell').getAttribute('aria-busy') !== 'true', 'participant app idle');
		for (const [name, desc] of previous) {
			if (desc === null) delete globalThis[name];
			else Object.defineProperty(globalThis, name, desc);
		}
		await rm(dir, { recursive: true, force: true });
		dom.window.close();
	});
	await Promise.all([
		copyFile(new URL('../assets/participant-web-app.mjs', import.meta.url), join(dir, 'participant-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(dir, 'core')),
		writeFile(join(dir, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	await import(pathToFileURL(join(dir, 'participant-web-app.mjs')).href);
	await waitFor(
		() => doc.querySelector('#clm-participant-subtitle').textContent.includes('Updated'),
		'Overview to load',
		() => JSON.stringify({
			subtitle: doc.querySelector('#clm-participant-subtitle')?.textContent,
			toast: doc.querySelector('#clm-app-toast-text')?.textContent,
			msg: doc.querySelector('#clm-app-message')?.textContent,
			connectedHidden: doc.querySelector('#clm-connected-panel')?.hidden,
		})
	);
	return doc;
}

test('Participant Web App links dialog alerts and inline report alerts via aria-invalid and aria-describedby', async (t) => {
	const reportsOverview = structuredClone(reportsFixture.overview);
	reportsOverview.people[0].pioneerStatus = 'regular';
	reportsOverview.people[0].reportsCredit = true;
	const doc = await bootParticipantShell(t, {
		'GET me': {
			deviceId: 'aria-test-device',
			mode: 'participant',
			scopes: ['session:self', 'assignments:self'],
			participant: { participantId: 'p-self', displayName: 'Sam Sample' },
			canManageShepherding: true,
			canProposeNotices: true,
			canSubmitSelfReports: true,
			hasEmergencyFamily: true,
		},
		'GET inbox': { items: [], unreadCount: 0, version: 'a'.repeat(64) },
		'GET territory-servant': territoryServantFixture.notServant,
		'GET assignments': {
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
		},
		'GET messages': { messages: [], rights: { canSend: false, canPropose: true } },
		'GET messages/proposals': {
			canPropose: true,
			canApprove: false,
			canSend: false,
			groups: [],
			waiting: [],
			answered: [],
		},
		'GET reports': reportsOverview,
		'PUT reports': () => json({ code: 'rate_limited', message: 'Too many requests. Wait a minute.' }, 429),
		'GET self-emergency-info': structuredClone(emergencyFixture.response),
		'GET shepherding-calls': shepFixture.bundle,
	});

	// 1. Field Service Report: inline alert with stable id, preserves existing credit-help token
	doc.querySelector('[data-clm-view="report"]').click();
	await waitFor(() => doc.querySelector('.clm-report-form'), 'field service report form');
	const reportForm = doc.querySelector('.clm-report-form');
	// Without this the browser stops the form itself and nothing below is ever said.
	assert.equal(reportForm.noValidate, true);
	const reportAlert = reportForm.querySelector('[role="alert"]');
	assert.ok(reportAlert.id.endsWith('-error'), 'report inline alert has stable id');

	const creditInput = reportForm.querySelector('input[id$="-credit"]');
	const originalDescribedBy = creditInput.getAttribute('aria-describedby');
	assert.ok(originalDescribedBy && originalDescribedBy.endsWith('-credit-help'));

	creditInput.value = '999';
	reportForm.dispatchEvent(new doc.defaultView.Event('submit', { bubbles: true, cancelable: true }));
	assert.equal(creditInput.getAttribute('aria-invalid'), 'true');
	assert.equal(creditInput.getAttribute('aria-describedby'), `${originalDescribedBy} ${reportAlert.id}`);
	assert.equal(reportAlert.hidden, false);

	creditInput.value = '5';
	creditInput.dispatchEvent(new doc.defaultView.Event('input', { bubbles: true }));
	assert.equal(creditInput.hasAttribute('aria-invalid'), false);
	assert.equal(creditInput.getAttribute('aria-describedby'), originalDescribedBy);

	// Something typed that is no number: the browser gives an empty box, which is not sent as nothing.
	const studiesInput = reportForm.querySelector('input[id$="-studies"]');
	Object.defineProperty(studiesInput, 'validity', { configurable: true, value: { badInput: true } });
	reportForm.dispatchEvent(new doc.defaultView.Event('submit', { bubbles: true, cancelable: true }));
	assert.equal(studiesInput.getAttribute('aria-invalid'), 'true');
	delete studiesInput.validity;

	// WordPress refuses for a reason no box has: said once, outside the form, and no box is marked.
	const hoursInput = reportForm.querySelector('input[id$="-hours"]');
	hoursInput.value = '.5';
	reportForm.dispatchEvent(new doc.defaultView.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => doc.body.textContent.includes('Too many requests'), 'the refusal');
	assert.equal(reportForm.querySelector('[aria-invalid]'), null);
	assert.equal(reportAlert.hidden, true);
	assert.equal(reportAlert.textContent, '');
	await waitFor(() => doc.querySelector('.clm-participant-shell').getAttribute('aria-busy') !== 'true', 'the report answer');

	// 2. Self Emergency Info dialog
	doc.querySelector('[data-clm-view="more"]').click();
	await waitFor(() => [...doc.querySelectorAll('#clm-more-content .clm-more-item')].some((item) => item.textContent.includes('Emergency info')), 'emergency menu item');
	[...doc.querySelectorAll('#clm-more-content .clm-more-item')].find((item) => item.textContent.includes('Emergency info')).click();
	await waitFor(() => doc.querySelector('.clm-admin-dialog form'), 'emergency form');

	const emergencyDialog = doc.querySelector('.clm-admin-dialog');
	const emergencyAlert = emergencyDialog.querySelector('[role="alert"]');
	assert.match(emergencyAlert.id, /^clm-participant-dialog-alert-\d+$/);
	const contactNameInput = emergencyDialog.querySelector('input[type="text"]');
	contactNameInput.value = '   ';
	emergencyDialog.querySelector('form').dispatchEvent(new doc.defaultView.Event('submit', { bubbles: true, cancelable: true }));
	assert.equal(contactNameInput.getAttribute('aria-invalid'), 'true');
	assert.equal(contactNameInput.getAttribute('aria-describedby'), emergencyAlert.id);

	contactNameInput.value = 'Sam Sample';
	contactNameInput.dispatchEvent(new doc.defaultView.Event('input', { bubbles: true }));
	assert.equal(contactNameInput.hasAttribute('aria-invalid'), false);
	assert.equal(contactNameInput.hasAttribute('aria-describedby'), false);
	[...emergencyDialog.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Close').click();

	// 3. Shepherding Call dialog
	[...doc.querySelectorAll('#clm-more-content .clm-more-item')].find((item) => item.textContent.includes('Shepherding')).click();
	await waitFor(() => [...doc.querySelectorAll('button')].some((b) => b.textContent.includes('Add shepherding call')), 'add shepherding button');
	[...doc.querySelectorAll('button')].find((b) => b.textContent.includes('Add shepherding call')).click();
	await waitFor(() => doc.querySelector('.clm-admin-dialog'), 'shepherding dialog');

	const shepDialog = doc.querySelector('.clm-admin-dialog');
	const shepAlert = shepDialog.querySelector('[role="alert"]');
	assert.match(shepAlert.id, /^clm-participant-dialog-alert-\d+$/);
	assert.notEqual(shepAlert.id, emergencyAlert.id);
	const saveCallBtn = [...shepDialog.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Save call');
	const householdFieldset = shepDialog.querySelector('fieldset.clm-app-fieldset');
	saveCallBtn.click();
	assert.equal(householdFieldset.getAttribute('aria-invalid'), 'true');
	assert.equal(householdFieldset.getAttribute('aria-describedby'), shepAlert.id);

	const firstHouseholdCb = householdFieldset.querySelector('input[type="checkbox"]');
	firstHouseholdCb.checked = true;
	firstHouseholdCb.dispatchEvent(new doc.defaultView.Event('change', { bubbles: true }));
	assert.equal(householdFieldset.hasAttribute('aria-invalid'), false);
	assert.equal(householdFieldset.hasAttribute('aria-describedby'), false);

	// A missing date is put right by choosing one, or by "Date TBD".
	const dateInput = shepDialog.querySelector('input[type="date"]');
	const change = (node, type) => node.dispatchEvent(new doc.defaultView.Event(type, { bubbles: true }));
	dateInput.value = '';
	change(dateInput, 'input');
	saveCallBtn.click();
	assert.equal(dateInput.getAttribute('aria-invalid'), 'true');
	const tbd = dateInput.closest('.clm-app-field:not(label)').querySelector('input[type="checkbox"]');
	tbd.checked = true;
	change(tbd, 'change');
	assert.equal(dateInput.hasAttribute('aria-invalid'), false);

	// Closing it takes the mark away with it.
	saveCallBtn.click();
	const marked = shepDialog.querySelector('[aria-invalid]');
	assert.ok(marked);
	[...shepDialog.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Close').click();
	assert.equal(marked.hasAttribute('aria-invalid'), false);
});

test('Administrator Web App links openTerritoryApproveDialog and openGenerateGroupVisitsDialog alerts via ARIA', async (t) => {
	const dir = await mkdtemp(join(tmpdir(), 'clm-aria-admin-'));
	t.after(() => rm(dir, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(dir, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(dir, 'core')),
		writeFile(join(dir, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(dir, 'admin-web-app.mjs')).href);

	const dom = new JSDOM(`<!doctype html><body><main class="clm-participant-shell">
		<p id="clm-app-message" role="status" tabindex="-1"></p>
		<section id="clm-admin-panel" hidden>
			<header><button id="clm-admin-back" type="button" hidden><span>More</span></button><h1 id="clm-admin-title"></h1><p id="clm-admin-status"></p><button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button><button id="clm-admin-refresh" type="button"></button></header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main></body>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });

	const requestsFixture = {
		groups: [{ id: 1, label: 'Group Alpha' }],
		requests: [{
			id: 'req-1',
			status: 'open',
			territoryId: 't-1',
			territoryNumber: 12,
			territoryLocality: 'North Oaks',
			territoryType: 'general',
			groupId: 1,
			note: '',
			createdAt: '2030-01-05 09:00:00',
			updatedAt: '2030-01-05 09:00:00',
			resolvedAt: null,
			participantId: null,
			requesterName: 'Sam Sample',
		}],
	};
	const scopes = ['schedule:read', 'territories:cards:read', 'territories:request', 'territories:manage'];
	const deviceId = 'admin-aria-dev';

	const previous = new Map();
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		HTMLFormElement: dom.window.HTMLFormElement,
		Element: dom.window.Element,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		MutationObserver: dom.window.MutationObserver,
		fetch: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: null,
					canManageGroupVisits: true,
				});
			}
			if (route === 'schedule') {
				return json({ ...structuredClone(scheduleFixture), canManageGroupVisits: true });
			}
			if (route === 'territory-requests') return json(requestsFixture);
			if (route === 'territory-cards') return json({ contractVersion: 1, accessMode: 'all', groups: [{ id: 1, label: 'Group Alpha' }], cards: [] });
			if (route === 'territory-servant') return json(territoryServantFixture.notServant);
			if (route === 'shepherding-calls') return json(structuredClone(shepFixture.bundle));
			if (route === 'group-visits') return json(structuredClone(groupVisitsFixture.bundle));
			if (route === 'overview') return json({ from: '2030-01-01', to: '2030-04-30', overview: { contractVersion: 1, generatedAt: '2030-01-10T08:00:00Z', from: '2030-01-01', to: '2030-04-30', today: '2030-01-10', weekStart: '2030-01-06', weekEnd: '2030-01-12', timezone: 'UTC', revision: 'b'.repeat(64), items: [] } });
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			return json({ items: [] });
		},
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	const doc = dom.window.document;
	const keyPair = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	let session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const shell = await admin.mountAdminShell({
		root: doc.querySelector('.clm-participant-shell'),
		deviceId,
		privateKey: keyPair.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.345',
		helpers: {
			element: (tag, cls, text = '') => {
				const node = doc.createElement(tag);
				if (cls) node.className = cls;
				if (text) node.textContent = text;
				return node;
			},
			showMessage: () => {},
		},
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	});
	t.after(() => {
		try {
			shell.unmount();
		} finally {
			for (const [name, desc] of previous) {
				if (desc === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, desc);
			}
			dom.window.close();
		}
	});

	const panel = doc.querySelector('#clm-admin-panel');
	const openSection = async (target) => {
		const navMatch = [...panel.querySelectorAll('#clm-admin-nav button')].find((b) => b.dataset.clmSection === target || b.textContent.toLowerCase().includes(target));
		if (navMatch) {
			navMatch.click();
			return;
		}
		const more = [...panel.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.trim() === 'More');
		if (more) more.click();
		await waitFor(
			() => [...panel.querySelectorAll('[data-clm-more-target]')].some((b) => b.dataset.clmMoreTarget === target || b.textContent.toLowerCase().includes(target)),
			`more target ${target}`,
			() => JSON.stringify({
				nav: [...panel.querySelectorAll('#clm-admin-nav button')].map((b) => b.textContent.trim()),
				moreTargets: [...panel.querySelectorAll('[data-clm-more-target]')].map((b) => [b.dataset.clmMoreTarget, b.textContent.trim()]),
				content: panel.querySelector('#clm-admin-content')?.textContent?.slice(0, 200),
			})
		);
		[...panel.querySelectorAll('[data-clm-more-target]')].find((b) => b.dataset.clmMoreTarget === target || b.textContent.toLowerCase().includes(target)).click();
	};

	// 1. Territory Requests -> Approve dialog
	await openSection('maps');
	await waitFor(
		() => [...panel.querySelectorAll('button')].some((b) => /requests/i.test(b.textContent) || b.textContent.trim() === 'Approve'),
		'territory view',
		() => JSON.stringify({
			buttons: [...panel.querySelectorAll('button')].map((b) => b.textContent.trim()),
			content: panel.querySelector('#clm-admin-content')?.textContent?.slice(0, 200),
		})
	);
	const reqTab = [...panel.querySelectorAll('button')].find((b) => /requests/i.test(b.textContent));
	if (reqTab) reqTab.click();
	await waitFor(() => [...panel.querySelectorAll('button')].some((b) => b.textContent.trim() === 'Approve'), 'approve request button');
	[...panel.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Approve').click();
	await waitFor(() => panel.querySelector('.clm-admin-dialog'), 'territory approve dialog');

	const approveDialog = panel.querySelector('.clm-admin-dialog');
	const approveAlert = approveDialog.querySelector('[role="alert"]');
	assert.match(approveAlert.id, /^clm-admin-dialog-alert-\d+$/);
	const nameInput = approveDialog.querySelector('input[type="text"]');
	const dateInput = approveDialog.querySelector('input[type="date"]');
	const approveConfirm = [...approveDialog.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Approve request');

	// No date, or a year left half typed -> marks dateInput
	for (const wrong of ['', '0202-01-10']) {
		dateInput.value = wrong;
		approveConfirm.click();
		assert.equal(dateInput.getAttribute('aria-invalid'), 'true');
		assert.equal(dateInput.getAttribute('aria-describedby'), approveAlert.id);
	}

	// Fix date -> clears dateInput
	dateInput.value = '2030-01-10';
	dateInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	assert.equal(dateInput.hasAttribute('aria-invalid'), false);

	// Choose circuit overseer with empty name -> marks nameInput
	const coRadio = approveDialog.querySelectorAll('input[type="radio"]')[1];
	coRadio.checked = true;
	coRadio.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	approveConfirm.click();
	assert.equal(nameInput.getAttribute('aria-invalid'), 'true');
	assert.equal(nameInput.getAttribute('aria-describedby'), approveAlert.id);

	nameInput.value = 'Owen Overseer';
	nameInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	assert.equal(nameInput.hasAttribute('aria-invalid'), false);
	[...approveDialog.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Close').click();

	// 2. Group Visits -> Generate dialog
	await openSection('shepherding');
	await waitFor(() => [...panel.querySelectorAll('button')].some((b) => b.textContent.includes('Group visits') || b.textContent.includes('Generate')), 'group visits tab or button');
	const gvTab = [...panel.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Group visits');
	if (gvTab) gvTab.click();
	await waitFor(() => [...panel.querySelectorAll('button')].some((b) => b.textContent.includes('Generate')), 'generate visits button');
	[...panel.querySelectorAll('button')].find((b) => b.textContent.includes('Generate')).click();
	await waitFor(() => panel.querySelector('.clm-admin-dialog'), 'generate group visits dialog');

	const genDialog = panel.querySelector('.clm-admin-dialog');
	const genAlert = genDialog.querySelector('[role="alert"]');
	assert.match(genAlert.id, /^clm-admin-dialog-alert-\d+$/);
	assert.notEqual(genAlert.id, approveAlert.id);

	const groupList = genDialog.querySelector('.clm-rotation-list').closest('fieldset');
	assert.ok(groupList, 'the groups are a native group');
	assert.equal(genDialog.querySelector('[role="group"]'), null, 'and only one');
	for (const cb of groupList.querySelectorAll('input[type="checkbox"]')) {
		if (cb.checked) {
			cb.checked = false;
			cb.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
		}
	}
	const previewBtn = [...genDialog.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Preview schedule');
	previewBtn.click();
	assert.equal(groupList.getAttribute('aria-invalid'), 'true');
	assert.equal(groupList.getAttribute('aria-describedby'), genAlert.id);

	const firstGroupCb = groupList.querySelector('input[type="checkbox"]');
	firstGroupCb.checked = true;
	firstGroupCb.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	assert.equal(groupList.hasAttribute('aria-invalid'), false);
	assert.equal(groupList.hasAttribute('aria-describedby'), false);
});

test('CSS and module boundary guardrails hold for aria-invalid and lazy-loaded ops', () => {
	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	assert.match(css, /\[aria-invalid="true"\]/, 'CSS defines [aria-invalid="true"] styling');
	assert.doesNotMatch(css, /:has\([^)]*aria-invalid/, 'CSS avoids :has() for aria-invalid');
	for (const [rule] of css.matchAll(/[^{}]*\[aria-invalid="true"\][^{}]*\{[^}]*\}/g)) {
		assert.doesNotMatch(rule, /border(-left)?:|border-width|padding|margin/, 'a mark moves nothing around it');
	}

	// A group is never wider than its dialog, whatever is in it: large text on a narrow phone.
	for (const name of ['clm-app-fieldset', 'clm-emergency-fieldset']) {
		const rule = css.match(new RegExp(`\\n\\.${name} \\{[^}]*\\}`))[0];
		assert.match(rule, /grid-template-columns: minmax\(0, 1fr\);/);
		assert.match(rule, /min-width: 0;/);
	}

	const opsSrc = readFileSync(new URL('../assets/admin-web-ops.mjs', import.meta.url), 'utf8');
	assert.doesNotMatch(opsSrc, /import\s+.*from\s+['"]\.\/participant-web-core-v1\.mjs['"]/, 'admin-web-ops.mjs has no static import from core');
	assert.doesNotMatch(opsSrc, /import\s+.*from\s+['"]\.\/core['"]/, 'admin-web-ops.mjs has no static import from ./core');

	const adminSrc = readFileSync(new URL('../assets/admin-web-app.mjs', import.meta.url), 'utf8');
	const namedImportBlock = adminSrc.slice(adminSrc.indexOf('import {'), adminSrc.indexOf('} from "./core";'));
	assert.doesNotMatch(namedImportBlock, /\bcreateValidationState\b/, 'admin-web-app.mjs reads createValidationState via coreNamespace');
});
