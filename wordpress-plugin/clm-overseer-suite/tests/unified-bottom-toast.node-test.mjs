// Node-native JSDOM tests for the unified bottom toast and topbar sync status.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const templateHtml = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
const opsSource = readFileSync(new URL('../assets/admin-web-ops.mjs', import.meta.url), 'utf8');
const fieldServiceFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-group-leader-v1.json', import.meta.url), 'utf8'));
const scheduleFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-schedule-v2.json', import.meta.url), 'utf8'));

const origin = 'https://example.test';
const deviceId = 'unified-toast-device';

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

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-unified-toast-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

async function mountTestAdmin(t, { scopes, handler, showToast = null, hideToast = null, announce = null, interceptTimers = false }) {
	const admin = await loadAdminWebApp(t);
	const dom = new JSDOM(
		`<!doctype html><html lang="en"><body><main id="clm-participant-app" class="clm-app-shell clm-app-shell--connected">
			<header class="clm-app-header"><h1 class="clm-app-title">Congregation Assistant</h1></header>
			<div id="clm-app-message" class="clm-app-notice" role="status" aria-live="polite" tabindex="-1" hidden></div>
			<section id="clm-admin-panel">
				<header class="clm-topbar">
					<div class="clm-topbar-title"><h2 id="clm-admin-title">Congregation</h2><p id="clm-admin-status"></p></div>
					<div class="clm-topbar-actions">
						<button id="clm-admin-refresh" type="button">Refresh</button>
						<button id="clm-admin-disconnect" type="button">Disconnect</button>
					</div>
				</header>
				<section id="clm-admin-content"></section>
				<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav"></nav>
			</section>
			<div id="clm-app-toast" class="clm-app-toast clm-admin-toast" data-clm-admin-toast="1" role="status" aria-live="polite" aria-atomic="true" tabindex="-1" hidden>
				<p id="clm-app-toast-text" class="clm-app-toast-text"></p>
				<button id="clm-app-toast-dismiss" class="clm-app-toast-dismiss" type="button" hidden>Dismiss</button>
			</div>
		</main></body></html>`,
		{ url: `${origin}/congregation-app/` }
	);

	const scheduledTimers = [];
	const clearedTimers = [];
	let nextTimerId = 1;
	const realSetTimeout = dom.window.setTimeout.bind(dom.window);
	const realClearTimeout = dom.window.clearTimeout.bind(dom.window);
	if (interceptTimers) {
		dom.window.setTimeout = (fn, delay, ...args) => {
			if (delay === 5000) {
				const id = nextTimerId++;
				scheduledTimers.push({ id, fn, delay });
				return id;
			}
			return realSetTimeout(fn, delay, ...args);
		};
		dom.window.clearTimeout = (id) => {
			if (scheduledTimers.some((timer) => timer.id === id)) {
				clearedTimers.push(id);
				return;
			}
			realClearTimeout(id);
		};
	}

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
		Node: dom.window.Node,
		navigator: { onLine: true },
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const method = options.method || 'GET';
			const body = options.body ? JSON.parse(String(options.body)) : null;
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes, wpRole: null, wpRoleLabel: null, isAdministrator: true, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json(structuredClone(scheduleFixture.response || scheduleFixture));
			return (await handler({ route, method, body })) ?? json({}, 404);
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

	const helpers = {};
	if (showToast) helpers.showToast = showToast;
	if (hideToast) helpers.hideToast = hideToast;
	if (announce) helpers.announce = announce;
	const mountOptions = {
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.269',
		helpers,
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	};

	const shell = await admin.mountAdminShell(mountOptions);
	t.after(() => {
		try {
			globalThis.window = dom.window;
			globalThis.document = dom.window.document;
			globalThis.HTMLElement = dom.window.HTMLElement;
			globalThis.CustomEvent = dom.window.CustomEvent;
			shell.unmount();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});

	return { dom, doc: dom.window.document, shell, scheduledTimers, clearedTimers };
}

test('template and CSS define the unified bottom toast above .clm-bottom-nav and hide #clm-app-message when connected', () => {
	assert.match(templateHtml, /id="clm-app-toast"[^>]*class="clm-app-toast clm-admin-toast"/);
	assert.match(templateHtml, /id="clm-app-toast"[^>]*role="status"/);
	assert.match(templateHtml, /id="clm-app-toast"[^>]*aria-live="polite"/);
	assert.match(templateHtml, /id="clm-app-toast"[^>]*tabindex="-1"/);
	assert.match(templateHtml, /id="clm-app-toast-text"/);
	assert.match(templateHtml, /id="clm-app-toast-dismiss"[^>]*type="button"[^>]*hidden/);

	assert.match(styles, /\.clm-app-shell--connected\s+#clm-app-message\s*\{\s*display:\s*none;\s*\}/);
	assert.match(styles, /\.clm-app-toast,\s*\.clm-admin-toast\s*\{[\s\S]*position:\s*fixed;/);
	assert.match(styles, /\.clm-app-toast,\s*\.clm-admin-toast\s*\{[\s\S]*bottom:\s*calc\(var\(--clm-bottom-nav-offset\)/);
	assert.match(styles, /env\(safe-area-inset-left\)/);
	assert.match(styles, /env\(safe-area-inset-right\)/);
	assert.doesNotMatch(styles, /--clm-toast-offset/);
	assert.doesNotMatch(styles, /html:has\(\.clm-ops-sticky-bar\)\s*\{/);
	assert.match(
		styles,
		/html:has\(\.clm-ops-sticky-bar:not\(\[hidden\]\)\)\s*\{\s*scroll-padding-bottom:\s*calc\(var\(--clm-bottom-nav-offset\)\s*\+\s*8rem\);\s*\}/
	);
	const toastOnlyRule = /html:has\(\.clm-app-shell--connected\s*>\s*\.clm-app-toast:not\(\[hidden\]\)\)\s*\{\s*scroll-padding-bottom:\s*calc\(var\(--clm-bottom-nav-offset\)\s*\+\s*6rem\);\s*\}/;
	const combinedRule = /html:has\(\.clm-ops-sticky-bar:not\(\[hidden\]\)\):has\(\.clm-app-shell--connected\s*>\s*\.clm-app-toast:not\(\[hidden\]\)\)\s*\{\s*scroll-padding-bottom:\s*calc\(var\(--clm-bottom-nav-offset\)\s*\+\s*(\d+(?:\.\d+)?)rem\);\s*\}/;
	const toastOnlyMatch = toastOnlyRule.exec(styles);
	const combinedMatch = combinedRule.exec(styles);
	assert.ok(toastOnlyMatch, 'toast-only scroll-padding-bottom rule exists');
	assert.ok(combinedMatch, 'combined sticky-bar + toast scroll-padding-bottom rule exists');
	assert.ok(combinedMatch.index > toastOnlyMatch.index, 'combined scroll-padding-bottom rule appears after toast-only rule');
	assert.ok(Number(combinedMatch[1]) >= 14, `combined scroll-padding-bottom adds at least 14rem (got ${combinedMatch[1]}rem)`);
	assert.match(opsSource, /h\.showMessage\(text,\s*'error',\s*\{ quiet: true \}\)/);
});

test('unified admin toast auto-dismisses info/success after 5s and on tap, while error/warning persist with Dismiss button', async (t) => {
	let saveMode = 'ok';
	const { doc, shell, scheduledTimers, clearedTimers } = await mountTestAdmin(t, {
		scopes: ['schedule:read', 'field-service:read', 'field-service:write'],
		interceptTimers: true,
		handler: async ({ route, method }) => {
			if (route === 'field-service' && method === 'GET') {
				const payload = structuredClone(fieldServiceFixture.leaderList);
				payload.groupLeaderAccess = false;
				for (const row of payload.reports) row.canEdit = true;
				return json(payload);
			}
			if (route === 'field-service' && method === 'PUT') {
				if (saveMode === 'error') {
					return json({ code: 'clm_validation_failed', message: 'Field service report could not be saved.' }, 400);
				}
				return json({ saved: 1, month: fieldServiceFixture.leaderList.month, year: fieldServiceFixture.leaderList.year });
			}
			return json({}, 404);
		},
	});

	const toast = doc.getElementById('clm-app-toast');
	const toastText = doc.getElementById('clm-app-toast-text');
	const dismissBtn = doc.getElementById('clm-app-toast-dismiss');
	const status = doc.getElementById('clm-admin-status');

	// Open the Field service ops tab.
	await shell.showTab('ops:field-service');

	// 1. Passive load updates #clm-admin-status without popping a toast.
	await waitFor(() => status.textContent.includes('Updated'), 'admin status Updated text');
	assert.equal(toast.hidden, true, `passive load does not trigger a toast (got: "${toastText.textContent}")`);

	// Wait for the Field service section to render.
	await waitFor(() => doc.querySelector('.clm-ops-error') !== null, 'Field service section rendered');

	// 2. Toggle a publisher row so it is dirty, then trigger a save error -> both .clm-ops-error AND shared error toast appear.
	const checkbox = doc.querySelector('.clm-ops-list .clm-ops-card input[type="checkbox"]:not(:checked)');
	assert.ok(checkbox, 'unchecked publisher ministry checkbox exists');
	checkbox.click();
	saveMode = 'error';
	const saveBtn = [...doc.querySelectorAll('#clm-admin-content button')].find((b) => b.textContent.includes('Save reports'));
	assert.ok(saveBtn, 'Save reports button exists');
	const timersBeforeError = scheduledTimers.length;
	saveBtn.click();
	saveBtn.click();

	await waitFor(() => !toast.hidden && toastText.textContent.length > 0, 'error toast shown');
	const inlineError = doc.querySelector('.clm-ops-error');
	assert.equal(inlineError.hidden, false, '.clm-ops-error remains updated and visible inside the section');
	assert.equal(toastText.textContent, inlineError.textContent, 'shared error toast matches .clm-ops-error text');
	// The section's own alert announces it, once; the note only shows it.
	assert.equal(inlineError.getAttribute('role'), 'alert');
	assert.equal(toast.getAttribute('role'), null);
	assert.equal(toast.getAttribute('aria-live'), 'off');
	assert.equal(dismissBtn.hidden, false, 'error toast shows explicit Dismiss button');
	assert.equal(dismissBtn.textContent, 'Dismiss');
	assert.equal(scheduledTimers.length, timersBeforeError, 'error toast does not schedule an auto-dismiss timer');

	// Tapping the error toast body does NOT dismiss it.
	toast.click();
	assert.equal(toast.hidden, false, 'tapping error toast body keeps it visible');

	// Clicking Dismiss hides the toast while keeping .clm-ops-error visible inside the section.
	dismissBtn.click();
	assert.equal(toast.hidden, true, 'clicking Dismiss hides the error toast');
	assert.equal(inlineError.hidden, false, '.clm-ops-error stays visible after dismissing toast');

	// 3. Successful save triggers a success toast with role="status", hidden Dismiss, 5s auto-dismiss, and tap-to-dismiss.
	saveMode = 'ok';
	const timersBeforeSuccess = scheduledTimers.length;
	saveBtn.click();
	saveBtn.click();
	await waitFor(() => !toast.hidden && toastText.textContent.length > 0, 'success toast shown');
	assert.equal(toast.getAttribute('role'), 'status');
	assert.equal(toast.getAttribute('aria-live'), 'polite');
	assert.equal(dismissBtn.hidden, true, 'success toast hides Dismiss button');
	assert.equal(dismissBtn.textContent, '', 'hidden Dismiss text does not pollute toast textContent');
	assert.equal(scheduledTimers.length, timersBeforeSuccess + 1, 'success toast schedules 5s auto-dismiss');
	assert.equal(scheduledTimers.at(-1).delay, 5000);

	// Tapping the success toast dismisses it immediately and clears the timer.
	const successTimerId = scheduledTimers.at(-1).id;
	toast.click();
	assert.equal(toast.hidden, true, 'tapping success toast dismisses it');
	assert.ok(clearedTimers.includes(successTimerId), 'dismissing clears the scheduled timer');

	// Triggering success again and firing the 5s timer auto-dismisses it.
	// The section reads the month again after a save: wait for it, and change a row to save.
	const saveButton = () => [...doc.querySelectorAll('#clm-admin-content button')].find((b) => b.textContent.includes('Save reports') && !b.disabled);
	const untickedRow = () => doc.querySelector('.clm-ops-list .clm-ops-card input[type="checkbox"]:not(:checked)');
	await waitFor(() => Boolean(saveButton()) && Boolean(untickedRow()), 'the month to be read again');
	untickedRow().click();
	const again = saveButton();
	again.click();
	again.click();
	await waitFor(() => !toast.hidden && toast.className.includes('clm-app-notice--success'), 'second success toast shown');
	scheduledTimers.at(-1).fn();
	assert.equal(toast.hidden, true, '5s timer auto-dismisses success toast');
});

test('the note that a section shows what was loaded earlier stays until it is dismissed or a load succeeds', async (t) => {
	let offline = false;
	const { doc, shell, scheduledTimers } = await mountTestAdmin(t, {
		scopes: ['schedule:read', 'field-service:read', 'field-service:write'],
		interceptTimers: true,
		handler: async ({ route, method }) => {
			if (offline) throw new TypeError('Failed to fetch');
			if (route === 'field-service' && method === 'GET') {
				const payload = structuredClone(fieldServiceFixture.leaderList);
				payload.groupLeaderAccess = false;
				return json(payload);
			}
			return json({}, 404);
		},
	});
	const toast = doc.getElementById('clm-app-toast');
	const toastText = doc.getElementById('clm-app-toast-text');
	const dismissBtn = doc.getElementById('clm-app-toast-dismiss');
	const status = doc.getElementById('clm-admin-status');
	const refresh = () => doc.getElementById('clm-admin-refresh').click();
	const earlier = () => !toast.hidden && /shows what was loaded earlier\. Changes need a connection\.$/.test(toastText.textContent);

	await shell.showTab('ops:field-service');
	await waitFor(() => doc.querySelectorAll('.clm-ops-list .clm-ops-card').length > 0 && status.textContent.includes('Updated'), 'Field service loaded');
	const cards = doc.querySelector('.clm-ops-list').textContent;
	assert.equal(toast.hidden, true);

	// Offline: the top bar's Refresh keeps the cards and says so in a note that stays.
	offline = true;
	const timersBefore = scheduledTimers.length;
	refresh();
	await waitFor(earlier, 'the note about what was loaded earlier');
	assert.equal(doc.querySelector('.clm-ops-list').textContent, cards);
	assert.ok(toast.className.includes('clm-app-notice--warning'));
	// VoiceOver hears it once: the note is the polite live region, and the top bar does not repeat it.
	assert.equal(toast.getAttribute('role'), 'status');
	assert.equal(toast.getAttribute('aria-live'), 'polite');
	assert.doesNotMatch(status.textContent, /offline|earlier/i);
	assert.equal(doc.activeElement === toast, false, 'it does not take the focus');
	assert.equal(dismissBtn.hidden, false);
	assert.equal(dismissBtn.textContent, 'Dismiss');
	assert.equal(scheduledTimers.length, timersBefore, 'no 5-second timer is set for it');
	// A timer left from an earlier note does not take it away, nor does a tap on the note.
	for (const timer of scheduledTimers) timer.fn();
	toast.click();
	assert.ok(earlier(), 'still there');

	// The next load that succeeds takes it away.
	offline = false;
	refresh();
	await waitFor(() => toast.hidden === true, 'the note gone after a load that succeeded');
	assert.equal(toastText.textContent, '');
	assert.match(status.textContent, / · Updated /);

	// Offline again: it is said again, and Dismiss takes it away.
	offline = true;
	refresh();
	await waitFor(earlier, 'the note again');
	dismissBtn.click();
	assert.equal(toast.hidden, true);
	assert.equal(doc.querySelector('.clm-ops-list').textContent, cards, 'the cards stay');

	// Drawn again while offline (the section chosen again): the same note, staying as well.
	await shell.showTab('ops:field-service');
	await waitFor(earlier, 'the note after the section was chosen again');
	assert.ok(toast.className.includes('clm-app-notice--warning'));
	assert.equal(dismissBtn.hidden, false);
	assert.equal(scheduledTimers.length, timersBefore);
});

test('host showToast callback receives non-dialog admin errors while #clm-app-message stays hidden when connected', async (t) => {
	const hostToasts = [];
	const { doc, shell } = await mountTestAdmin(t, {
		scopes: ['schedule:read', 'field-service:read'],
		showToast: (text, kind) => hostToasts.push({ text, kind }),
		hideToast: () => {},
		handler: async ({ route }) => {
			if (route === 'field-service') {
				return json({ code: 'clm_server_error', message: 'Field service unavailable.' }, 500);
			}
			return json({}, 404);
		},
	});

	await shell.showTab('ops:field-service');

	await waitFor(() => hostToasts.some((item) => item.kind === 'error' && item.text.includes('Field service unavailable.')), 'host showToast called for section error');
	assert.equal(doc.getElementById('clm-app-message').hidden, true, '#clm-app-message remains hidden while connected');
});

test('both live regions are on the page from the start, and an empty toast stays in the accessibility tree', () => {
	assert.match(templateHtml, /<p id="clm-app-announcer" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"><\/p>/);
	const hiddenRule = styles.match(/\.clm-app-toast\[hidden\],\s*\.clm-admin-toast\[hidden\]\s*\{([^}]*)\}/);
	assert.ok(hiddenRule);
	assert.match(hiddenRule[1], /display:\s*block !important/);
	assert.match(hiddenRule[1], /clip-path:\s*inset\(50%\)/);
	assert.match(styles, /:has\(> \.clm-app-toast:not\(\[hidden\]\)\)/);
});

test('a hosted shell hands its errors to the note with their focus, and announces a refresh without one', async (t) => {
	const toasts = [];
	const announced = [];
	let fail = false;
	const { shell } = await mountTestAdmin(t, {
		scopes: ['schedule:read', 'field-service:read'],
		showToast: (text, kind, focus, options) => toasts.push({ text, kind, focus, quiet: options?.quiet === true }),
		hideToast: () => {},
		announce: (text) => announced.push(text),
		handler: async ({ route }) => {
			if (route !== 'field-service') return json({}, 404);
			if (fail) return json({ code: 'clm_server_error', message: 'Field service unavailable.' }, 500);
			const payload = structuredClone(fieldServiceFixture.leaderList);
			payload.groupLeaderAccess = false;
			return json(payload);
		},
	});

	await shell.showTab('ops:field-service');
	await waitFor(() => announced.some((text) => /updated\.$/.test(text)), 'the refresh to be announced');
	assert.equal(toasts.length, 0, 'a refresh shows no note');

	fail = true;
	await shell.showTab('ops:field-service');
	await waitFor(() => toasts.length > 0, 'the section error');
	assert.equal(toasts[0].kind, 'error');
	assert.equal(toasts[0].quiet, true, 'the section\'s own alert announces it');
});
