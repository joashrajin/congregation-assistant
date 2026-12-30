// Node-native tests for Milestone 3 Web Push notifications:
// Service Worker push/notificationclick handlers and Admin Settings Notifications card.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import vm from 'node:vm';
import { JSDOM } from 'jsdom';
import { coreWithoutSharedUiBuilders } from './support/older-core.mjs';

const origin = 'https://example.test';
const deviceId = 'admin-push-device';

/** [olderCore]: the core of a page opened before the shared UI builders moved into it (see support/older-core.mjs). */
async function loadAdminModule(t, olderCore = false) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-push-'));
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

test('service worker push without words shows the fixed text of its kind, and a tap opens or focuses the app', async () => {
	const swSource = readFileSync(new URL('../assets/participant-service-worker.js', import.meta.url), 'utf8');
	const listeners = new Map();
	const shown = [];
	const focused = [];
	const opened = [];
	let existingClients = [];

	const context = {
		URL,
		caches: {
			open: async () => ({ put: async () => {}, match: async () => undefined }),
			keys: async () => [],
			delete: async () => true,
		},
		fetch: async () => new Response(''),
		self: null,
	};
	context.self = {
		location: { origin, href: `${origin}/clm/app/service-worker` },
		registration: {
			scope: `${origin}/clm/app/`,
			showNotification: async (title, options) => {
				shown.push({ title, options });
			},
		},
		clients: {
			claim: async () => {},
			matchAll: async () => existingClients,
			openWindow: async (url) => {
				opened.push(url);
				return { url };
			},
		},
		skipWaiting: async () => {},
		addEventListener(type, fn) {
			listeners.set(type, fn);
		},
	};
	vm.runInNewContext(swSource, context);

	const firePush = async (jsonFn) => {
		const waited = [];
		listeners.get('push')({
			data: jsonFn ? { json: jsonFn } : null,
			waitUntil: (p) => waited.push(p),
		});
		await Promise.all(waited);
	};

	await firePush(() => ({ type: 'message', tag: 'clm-message', url: '/clm/app/' }));
	await firePush(() => ({ type: 'assignment', tag: 'clm-assignment', url: '/clm/app/' }));
	await firePush(() => ({ type: 'inbox', tag: 'clm-inbox', url: '/clm/app/#inbox' }));
	await firePush(() => ({ type: 'test', tag: 'clm-test', url: '/clm/app/' }));
	await firePush(() => {
		throw new SyntaxError('Bad payload');
	});

	assert.equal(shown.length, 5);
	assert.equal(shown[0].options.body, 'New notice on the notice board. Open the app to read it.');
	assert.equal(shown[1].options.body, 'You have an upcoming assignment. Open the app to view details.');
	assert.equal(shown[2].options.body, 'You have new updates in your inbox. Open the app to view them.');
	assert.equal(shown[3].options.body, 'Notifications are working on this device.');
	assert.equal(shown[4].options.body, 'Open Congregation Assistant to check for updates.');
	// A second notice of a kind takes the place of an unread one; it must still sound and show a banner.
	assert.deepEqual(shown.map((entry) => entry.options.renotify), [true, true, true, true, true]);
	assert.deepEqual(shown.map((entry) => entry.options.tag), ['clm-message', 'clm-assignment', 'clm-inbox', 'clm-test', 'clm-update']);

	// notificationclick closes notification and focuses open app window when present.
	let closed = false;
	const posted = [];
	existingClients = [
		{
			url: `${origin}/clm/app/`,
			focus: async () => {
				focused.push('focused');
			},
			postMessage: (msg) => {
				posted.push(msg);
			},
		},
	];
	let clickWait = [];
	listeners.get('notificationclick')({
		notification: { data: { type: 'inbox' }, close: () => { closed = true; } },
		waitUntil: (p) => clickWait.push(p),
	});
	await Promise.all(clickWait);
	assert.equal(closed, true);
	assert.deepEqual(focused, ['focused']);
	assert.deepEqual(posted.map((entry) => entry.type), ['clm-open-inbox']);
	assert.deepEqual(opened, []);

	// notificationclick opens /clm/app/#inbox for inbox pushes when no app window is open.
	existingClients = [];
	clickWait = [];
	listeners.get('notificationclick')({
		notification: { data: { type: 'inbox' }, close() {} },
		waitUntil: (p) => clickWait.push(p),
	});
	await Promise.all(clickWait);
	assert.deepEqual(opened, [`${origin}/clm/app/#inbox`]);
});

/** Mount the administrator shell with `webPush` as the page's Notifications helpers. */
async function mountWithPush(t, { webPush, showMessage = () => {}, connectionEnded = undefined, scopes = ['schedule:read', 'assignments:self'], routes = null, offline = null, hash = '', serviceWorker = null, olderCore = false }) {
	const admin = await loadAdminModule(t, olderCore);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" type="button" hidden>More</button>
				<div class="clm-topbar-heading">
					<h1 id="clm-admin-title"></h1>
					<p id="clm-admin-status"></p>
				</div>
				<button id="clm-admin-refresh" type="button">Refresh section</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden>
				<button id="clm-admin-disconnect" type="button">Disconnect</button>
			</section>
			<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/${hash}` });

	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	dom.window.scrollTo = () => {};

	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		CustomEvent: dom.window.CustomEvent,
		navigator: serviceWorker ? { serviceWorker } : {},
		fetch: async (url, options) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const answer = routes ? await routes(route, options) : null;
			if (answer) return answer;
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					participant: { participantId: 'p-1', displayName: 'Sam Overseer' },
					wpRole: 'clm_coordinator',
					wpRoleLabel: null,
					isAdministrator: false,
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'assignments') {
				return json({
					from: '2030-01-01',
					to: '2030-04-30',
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-10T08:30:00+02:00',
						timezone: 'Africa/Johannesburg',
						from: '2030-01-01',
						to: '2030-04-30',
						today: '2030-01-10',
						weekStart: '2030-01-07',
						weekEnd: '2030-01-13',
						revision: 'a'.repeat(64),
						items: [],
					},
				});
			}
			throw new Error(`Unexpected route: ${route}`);
		},
	};
	const previous = new Map();
	for (const [k, v] of Object.entries(globals)) {
		previous.set(k, Object.getOwnPropertyDescriptor(globalThis, k) ?? null);
		Object.defineProperty(globalThis, k, { configurable: true, writable: true, value: v });
	}
	let mounted = null;
	t.after(() => {
		try { mounted?.unmount(); } catch { /* JSDOM cross-realm Event during multi-mount teardown */ }
		for (const [k, d] of previous) {
			if (d) Object.defineProperty(globalThis, k, d);
			else delete globalThis[k];
		}
		dom.window.close();
	});

	const session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};

	const root = dom.window.document.querySelector('.clm-participant-shell');
	mounted = await admin.mountAdminShell({
		root,
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.218',
		helpers: { showMessage, webPush, ...(offline ? { offline } : {}) },
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => {},
		connectionEnded,
	});
	return dom;
}

function openSettingsTab(doc) {
	const direct = [...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('Settings'));
	if (direct) {
		direct.click();
		return;
	}
	[...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('More')).click();
	doc.querySelector('[data-clm-more-target="settings"]').click();
}

/**
 * Runs [body] as two tests: on today's core, and on the core of a page opened before the shared
 * UI builders moved into it, where the shell draws the card with its own copies.
 */
function testOnBothCores(name, body) {
	test(name, (t) => body(t, false));
	test(`${name}, also with a core from before the shared UI builders`, (t) => body(t, true));
}

testOnBothCores('admin Settings renders interactive Notifications card and invokes webPush lifecycle helpers', async (t, olderCore) => {
	const pushCalls = { enabled: 0, prefs: [], test: 0, disabled: 0 };
	// What the next call does instead of succeeding; each is used once.
	const pushFailures = { enable: null, prefs: null, test: null, disable: null };
	let permission = 'default';
	let holdPrefs = null;
	const shownMessages = [];
	const failOnce = (name) => {
		const error = pushFailures[name];
		pushFailures[name] = null;
		if (error) throw error;
	};
	let pushState = {
		vapidPublicKey: 'B' + 'A'.repeat(86),
		subscribed: false,
		notifyMessages: true,
		notifyAssignments: true,
		notifyInbox: true,
	};
	const webPush = {
		isSupported: () => true,
		isStandalone: () => true,
		permission: () => permission,
		getStatus: async () => ({ ...pushState }),
		enable: async () => {
			pushCalls.enabled += 1;
			failOnce('enable');
			pushState = { ...pushState, subscribed: true };
			return { ...pushState };
		},
		updatePreferences: async ({ notifyMessages, notifyAssignments, notifyInbox = true }) => {
			pushCalls.prefs.push({ notifyMessages, notifyAssignments, notifyInbox });
			if (holdPrefs) await holdPrefs;
			failOnce('prefs');
			pushState = { ...pushState, notifyMessages, notifyAssignments, notifyInbox };
			return { ...pushState };
		},
		disable: async () => {
			pushCalls.disabled += 1;
			failOnce('disable');
			pushState = { ...pushState, subscribed: false };
			return { ...pushState };
		},
		sendTest: async () => {
			pushCalls.test += 1;
			failOnce('test');
			return { sent: true, status: 'sent' };
		},
	};

	const dom = await mountWithPush(t, { webPush, olderCore, showMessage: (text, kind) => shownMessages.push({ text, kind }) });

	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	openSettingsTab(doc);

	const enableButton = () => content.querySelector('button[data-clm-push-enable="1"]');
	const messagesBox = () => content.querySelector('input[data-clm-push-messages="1"]');
	const assignmentsBox = () => content.querySelector('input[data-clm-push-assignments="1"]');
	const lastMessage = () => shownMessages[shownMessages.length - 1];
	const toggle = (box) => {
		box.checked = !box.checked;
		box.dispatchEvent(new dom.window.Event('change'));
	};

	await waitFor(() => Boolean(enableButton()), 'Enable notifications button');

	// The permission question was closed without an answer: the button stays, to ask again.
	pushFailures.enable = new Error('Notifications were not allowed. Tap Enable notifications to try again.');
	enableButton().click();
	await waitFor(() => lastMessage()?.kind === 'error', 'the not-allowed message');
	assert.equal(lastMessage().text, 'Notifications were not allowed. Tap Enable notifications to try again.');
	assert.ok(enableButton(), 'Enable is still offered after a closed question');

	enableButton().click();
	await waitFor(() => Boolean(messagesBox()), 'Subscribed toggles rendered');
	assert.equal(pushCalls.enabled, 2);
	// The Enable button is gone; the focus moves to the control that took its place.
	assert.equal(doc.activeElement, messagesBox());

	const msgToggle = messagesBox();
	msgToggle.focus();
	toggle(msgToggle);
	await waitFor(() => lastMessage()?.text === 'Notification preferences saved.', 'preference saved');
	assert.deepEqual(pushCalls.prefs[0], { notifyMessages: false, notifyAssignments: true, notifyInbox: true });
	// The tick box that was used is still the one on the page, and still has the focus.
	assert.equal(messagesBox(), msgToggle);
	assert.equal(doc.activeElement, msgToggle);
	assert.equal(msgToggle.checked, false);

	// A save that fails puts the box back to what WordPress still has.
	pushFailures.prefs = new Error('You are offline.');
	toggle(assignmentsBox());
	await waitFor(() => lastMessage()?.text === 'You are offline.', 'the failed save message');
	assert.equal(lastMessage().kind, 'error');
	assert.equal(assignmentsBox().checked, true, 'the failed change is undone');
	assert.equal(messagesBox().checked, false);

	// Two quick changes are sent one after the other, and the boxes end as the person left them.
	let releasePrefs;
	holdPrefs = new Promise((resolve) => { releasePrefs = resolve; });
	const sentBefore = pushCalls.prefs.length;
	toggle(messagesBox());
	toggle(assignmentsBox());
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(pushCalls.prefs.length, sentBefore + 1, 'the second change waits for the first save');
	holdPrefs = null;
	releasePrefs();
	await waitFor(() => pushCalls.prefs.length === sentBefore + 2 && lastMessage()?.text === 'Notification preferences saved.', 'both saves');
	assert.deepEqual(pushCalls.prefs.slice(-2), [
		{ notifyMessages: true, notifyAssignments: true, notifyInbox: true },
		{ notifyMessages: true, notifyAssignments: false, notifyInbox: true },
	]);
	assert.equal(messagesBox().checked, true);
	assert.equal(assignmentsBox().checked, false);

	content.querySelector('button[data-clm-push-test="1"]').click();
	await waitFor(() => pushCalls.test === 1, 'test push sent');

	// Turning off fails (WordPress could not be reached): the card still says on, so it can be tapped again.
	pushFailures.disable = new Error('You are offline.');
	content.querySelector('button[data-clm-push-disable="1"]').click();
	await waitFor(() => pushCalls.disabled === 1 && lastMessage()?.text === 'You are offline.', 'the failed turn-off message');
	assert.ok(content.querySelector('button[data-clm-push-disable="1"]'));
	assert.equal(enableButton(), null);

	content.querySelector('button[data-clm-push-disable="1"]').click();
	await waitFor(() => pushCalls.disabled === 2 && Boolean(enableButton()), 'disabled state restored');
	assert.equal(doc.activeElement, enableButton(), 'the focus moves to Enable notifications');

	// A test that fails because WordPress removed a subscription that stopped working shows the card as off.
	enableButton().click();
	await waitFor(() => Boolean(messagesBox()), 'notifications on again');
	pushFailures.test = new Error('Notifications stopped working on this device. Enable notifications again.');
	pushState = { ...pushState, subscribed: false };
	content.querySelector('button[data-clm-push-test="1"]').click();
	await waitFor(() => Boolean(enableButton()), 'the card to show notifications are off');
	assert.equal(lastMessage().text, 'Notifications stopped working on this device. Enable notifications again.');

	// The device says no: the dead Enable button gives way to how to allow notifications.
	pushFailures.enable = new Error('Notifications are blocked for this app. Re-enable them in your device Settings app under Notifications.');
	enableButton().click();
	permission = 'denied';
	await waitFor(() => enableButton() === null, 'the Enable button to go');
	assert.match(content.textContent, /Notifications are blocked for this app\. Re-enable them in your device Settings app under Notifications\./);
});

/** What the page's helpers reject with once WordPress refused the refresh (or another tab ended the connection). */
function connectionEndedError() {
	return Object.assign(new Error('WordPress no longer accepts this device.'), {
		status: 401,
		code: 'local_connection_ended',
		connectionEnded: true,
	});
}

test('a Notifications card that finds the connection ended takes the shell down at once', async (t) => {
	const ended = connectionEndedError();
	const endings = [];
	const shownMessages = [];
	const webPush = {
		isSupported: () => true,
		isStandalone: () => true,
		permission: () => 'default',
		getStatus: async () => {
			throw ended;
		},
	};
	const dom = await mountWithPush(t, {
		webPush,
		showMessage: (text) => shownMessages.push(text),
		connectionEnded: (error) => {
			endings.push(error);
		},
	});
	const doc = dom.window.document;
	const panel = doc.querySelector('#clm-admin-panel');
	const content = doc.querySelector('#clm-admin-content');
	assert.equal(panel.hidden, false);
	openSettingsTab(doc);
	await waitFor(() => endings.length === 1, 'the page to be told');
	assert.equal(endings[0], ended);
	assert.equal(panel.hidden, true);
	assert.equal(content.childElementCount, 0);
	assert.equal(doc.querySelector('#clm-admin-nav').childElementCount, 0);
	// The card does not add "unavailable right now" after the page's own explanation.
	await new Promise((resolve) => setTimeout(resolve, 10));
	assert.doesNotMatch(content.textContent, /unavailable right now/);
	assert.deepEqual(shownMessages.filter((text) => /notification/i.test(text)), []);
});

test('Notifications buttons that find the connection ended take the shell down, and other failures do not', async (t) => {
	const endings = [];
	const shownMessages = [];
	let enableFailure = new Error('Notifications were not allowed. Tap Enable notifications to try again.');
	const webPush = {
		isSupported: () => true,
		isStandalone: () => true,
		permission: () => 'default',
		getStatus: async () => ({ vapidPublicKey: 'B' + 'A'.repeat(86), subscribed: false, notifyMessages: true, notifyAssignments: true }),
		enable: async () => {
			throw enableFailure;
		},
	};
	const dom = await mountWithPush(t, {
		webPush,
		showMessage: (text, kind) => shownMessages.push({ text, kind }),
		connectionEnded: (error) => {
			endings.push(error);
		},
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const enableButton = () => content.querySelector('button[data-clm-push-enable="1"]');
	openSettingsTab(doc);
	await waitFor(() => Boolean(enableButton()), 'Enable notifications button');

	enableButton().click();
	await waitFor(() => shownMessages.at(-1)?.kind === 'error', 'the not-allowed message');
	assert.deepEqual(endings, []);
	assert.equal(doc.querySelector('#clm-admin-panel').hidden, false);

	enableFailure = connectionEndedError();
	enableButton().click();
	await waitFor(() => endings.length === 1, 'the page to be told');
	assert.equal(endings[0], enableFailure);
	assert.equal(doc.querySelector('#clm-admin-panel').hidden, true);
	assert.equal(content.childElementCount, 0);
});

/**
 * The page's Notifications helpers as an administrator shell gets them, with the notifications
 * card's. `startup` (what startupOffer answers) and `step` (what offerStepNow says) can be changed
 * through the returned `device`. `device.hold`, a promise, makes the next startupOffer answer what
 * it would have said when called only once that promise settles (`device.held` says it was called).
 */
function offerWebPush(startup) {
	const calls = { startup: 0, rechecks: 0, enabled: [], dismissed: 0 };
	const device = { startup, step: startup === 'offer' ? 'offer' : 'none' };
	let subscribed = false;
	const webPush = {
		isSupported: () => true,
		isStandalone: () => true,
		permission: () => 'default',
		getStatus: async () => ({ vapidPublicKey: 'B' + 'A'.repeat(86), subscribed, notifyMessages: true, notifyAssignments: true, notifyInbox: true }),
		enable: async (kinds) => {
			calls.enabled.push(kinds);
			subscribed = true;
			return { vapidPublicKey: 'B' + 'A'.repeat(86), subscribed, ...kinds };
		},
		dismissOffer: () => {
			calls.dismissed += 1;
		},
		offerStepNow: () => device.step,
		startupOffer: async ({ recheck = false } = {}) => {
			if (recheck) calls.rechecks += 1;
			else calls.startup += 1;
			const answer = device.startup;
			if (device.hold) {
				const gate = device.hold;
				device.hold = null;
				device.held = true;
				await gate;
			}
			return answer;
		},
	};
	return { webPush, calls, device };
}

/** The administrator shell's page goes to the background and comes back to the front. */
function leaveAndComeBack(dom, whileAway = () => {}) {
	const doc = dom.window.document;
	let state = 'hidden';
	Object.defineProperty(doc, 'visibilityState', { configurable: true, get: () => state });
	doc.dispatchEvent(new dom.window.Event('visibilitychange'));
	whileAway();
	state = 'visible';
	doc.dispatchEvent(new dom.window.Event('visibilitychange'));
}

testOnBothCores('the administrator shell offers notifications at the top of its first section, and one tap turns every kind on', async (t, olderCore) => {
	const { webPush, calls } = offerWebPush('offer');
	const shownMessages = [];
	const dom = await mountWithPush(t, { webPush, olderCore, showMessage: (text, kind, focus) => shownMessages.push({ text, kind, focus }) });
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const card = () => content.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => Boolean(card()), 'the Turn on notifications card');
	assert.equal(calls.startup, 1);
	// With a core from before the Overview's header, the page has none.
	assert.equal(content.children[olderCore ? 0 : 1], card(), 'the card comes first, right under the header of the Overview');
	const heading = card().querySelector('h2');
	assert.equal(heading.textContent, 'Notifications');
	assert.equal(card().getAttribute('aria-labelledby'), heading.id);
	const turnOn = card().querySelector('button[data-clm-notification-offer-enable="1"]');
	const notNow = card().querySelector('button[data-clm-notification-offer-later="1"]');
	assert.equal(turnOn.textContent, 'Turn on notifications');
	assert.equal(turnOn.type, 'button');
	assert.equal(notNow.textContent, 'Not now');
	assert.ok(!card().contains(doc.activeElement), 'the card does not take the focus');
	await waitFor(() => shownMessages.some((entry) => entry.text.startsWith('Overview updated.')), 'everything on the Overview');

	// Refreshing the section keeps the card at its top.
	doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => shownMessages.filter((entry) => entry.text.startsWith('Overview updated.')).length === 2, 'the refreshed Overview');
	assert.equal(content.children[olderCore ? 0 : 1], card());

	turnOn.click();
	// From the tap itself, as iOS requires for its question.
	assert.deepEqual(calls.enabled, [{ notifyMessages: true, notifyAssignments: true, notifyInbox: true, notifyReports: true }]);
	await waitFor(() => card() === null, 'the card to go');
	assert.equal(calls.dismissed, 0);
	assert.deepEqual(shownMessages.at(-1), {
		text: 'Notifications are on for this device. You can choose which alerts you get in Settings.',
		kind: 'success',
		focus: false,
	});
	assert.equal(doc.activeElement.id, 'clm-admin-title', 'a note that has the focus never goes by itself');

	// Another section and back: the card does not come back.
	openSettingsTab(doc);
	[...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('Overview')).click();
	await waitFor(() => shownMessages.filter((entry) => entry.text.startsWith('Overview updated.')).length === 3, 'the Overview again');
	assert.equal(card(), null);
});

testOnBothCores('Not now on the administrator shell remembers the answer through the page', async (t, olderCore) => {
	const { webPush, calls } = offerWebPush('offer');
	const shownMessages = [];
	const dom = await mountWithPush(t, { webPush, olderCore, showMessage: (text, kind) => shownMessages.push({ text, kind }) });
	const content = dom.window.document.querySelector('#clm-admin-content');
	const card = () => content.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => Boolean(card()), 'the Turn on notifications card');
	card().querySelector('button[data-clm-notification-offer-later="1"]').click();
	assert.equal(card(), null);
	assert.equal(calls.dismissed, 1);
	assert.deepEqual(calls.enabled, []);
	assert.equal(shownMessages.at(-1).text, 'You can turn on notifications later in Settings.');
	assert.equal(dom.window.document.activeElement.id, 'clm-admin-title');
});

testOnBothCores('Not now or Turn on tapped while a look on coming back is still waiting keeps the administrator card away', async (t, olderCore) => {
	for (const answer of ['Not now', 'Turn on notifications']) {
		await t.test(answer, async (st) => {
			const { webPush, calls, device } = offerWebPush('offer');
			const shownMessages = [];
			const dom = await mountWithPush(st, { webPush, olderCore, showMessage: (text) => shownMessages.push(text) });
			const content = dom.window.document.querySelector('#clm-admin-content');
			const card = () => content.querySelector('[data-clm-notification-offer="1"]');
			await waitFor(() => Boolean(card()), 'the Turn on notifications card');
			let release = () => {};
			device.hold = new Promise((resolve) => {
				release = resolve;
			});
			// Back in front with the card on screen: the page looks again, slowly, and will say "offer".
			leaveAndComeBack(dom);
			await waitFor(() => device.held === true, 'the look to start');
			if (answer === 'Not now') {
				card().querySelector('button[data-clm-notification-offer-later="1"]').click();
				assert.equal(calls.dismissed, 1);
			} else {
				card().querySelector('button[data-clm-notification-offer-enable="1"]').click();
				await waitFor(() => shownMessages.at(-1)?.startsWith('Notifications are on for this device'), 'the turned-on message');
			}
			assert.equal(card(), null, 'the card goes');
			release();
			await new Promise((resolve) => setTimeout(resolve, 20));
			assert.equal(card(), null, 'the out-of-date answer does not bring the card back');
			assert.equal(calls.rechecks, 1);
		});
	}
});

testOnBothCores("Don't Allow on the device's question from the administrator card rests it as Not now does", async (t, olderCore) => {
	const { webPush, calls } = offerWebPush('offer');
	webPush.enable = async () => {
		throw Object.assign(new Error('Notifications are blocked for this app.'), { code: 'notifications_blocked' });
	};
	const shownMessages = [];
	const dom = await mountWithPush(t, { webPush, olderCore, showMessage: (text, kind) => shownMessages.push({ text, kind }) });
	const content = dom.window.document.querySelector('#clm-admin-content');
	const card = () => content.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => Boolean(card()), 'the Turn on notifications card');
	card().querySelector('button[data-clm-notification-offer-enable="1"]').click();
	await waitFor(() => card() === null, 'the card to go');
	assert.equal(calls.dismissed, 1);
	assert.deepEqual(shownMessages.at(-1), { text: 'Notifications are blocked for this app.', kind: 'error' });
});

testOnBothCores('the administrator Settings says when the congregation has not turned report reminders on', async (t, olderCore) => {
	const offLine = 'Your congregation has not turned on report reminders, so none are sent for now.';
	for (const [name, extra, expected] of [
		['switched off', { reportRemindersAvailable: false }, offLine],
		['switched on', { reportRemindersAvailable: true }, null],
		['an answer without the key', {}, null],
	]) {
		const status = { vapidPublicKey: 'B' + 'A'.repeat(86), subscribed: true, notifyMessages: true, notifyAssignments: true, notifyInbox: true, notifyReports: true, ...extra };
		const webPush = {
			isSupported: () => true,
			isStandalone: () => true,
			permission: () => 'granted',
			getStatus: async () => ({ ...status }),
		};
		const dom = await mountWithPush(t, { webPush, olderCore, showMessage: () => {} });
		const doc = dom.window.document;
		const content = doc.querySelector('#clm-admin-content');
		openSettingsTab(doc);
		await waitFor(() => Boolean(content.querySelector('input[data-clm-push-reports="1"]')), `the report tick box (${name})`);
		// The device's choice is shown as it is stored either way.
		assert.equal(content.querySelector('input[data-clm-push-reports="1"]').checked, true, name);
		const note = content.querySelector('[data-clm-push-reports-off="1"]');
		assert.equal(note ? note.textContent : null, expected, name);
	}
});

testOnBothCores('turning them on in the administrator Settings takes the card away', async (t, olderCore) => {
	const { webPush, calls } = offerWebPush('offer');
	const shownMessages = [];
	const dom = await mountWithPush(t, { webPush, olderCore, showMessage: (text) => shownMessages.push(text) });
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const card = () => doc.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => Boolean(card()), 'the Turn on notifications card');
	await waitFor(() => shownMessages.some((text) => text.startsWith('Overview updated.')), 'everything on the Overview');
	openSettingsTab(doc);
	await waitFor(() => Boolean(content.querySelector('button[data-clm-push-enable="1"]')), 'Enable notifications in Settings');
	content.querySelector('button[data-clm-push-enable="1"]').click();
	await waitFor(() => Boolean(content.querySelector('input[data-clm-push-messages="1"]')), 'notifications on');
	assert.equal(calls.enabled.length, 1);
	[...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('Overview')).click();
	await waitFor(() => shownMessages.filter((text) => text.startsWith('Overview updated.')).length === 2, 'the Overview again');
	assert.equal(card(), null);
});

testOnBothCores('no card on the administrator shell when the page says there is nothing to offer, or predates the card', async (t, olderCore) => {
	for (const [name, startup] of [['nothing to offer', 'none'], ['turned on without asking', 'enabled']]) {
		await t.test(name, async (st) => {
			const { webPush, calls } = offerWebPush(startup);
			const dom = await mountWithPush(st, { webPush, olderCore });
			await waitFor(() => calls.startup === 1, 'the page to be asked');
			await new Promise((resolve) => setTimeout(resolve, 20));
			assert.equal(dom.window.document.querySelector('[data-clm-notification-offer="1"]'), null);
			assert.deepEqual(calls.enabled, []);
		});
	}
	await t.test('a page from before the card', async (st) => {
		const { webPush, calls } = offerWebPush('offer');
		delete webPush.startupOffer;
		const dom = await mountWithPush(st, { webPush, olderCore });
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.equal(dom.window.document.querySelector('[data-clm-notification-offer="1"]'), null);
		assert.equal(calls.startup, 0);
	});
});

testOnBothCores('blocked notifications get the card that says how to allow them, and coming back allowed shows the one-tap card', async (t, olderCore) => {
	const { webPush, calls, device } = offerWebPush('blocked');
	device.step = 'blocked';
	const shownMessages = [];
	const dom = await mountWithPush(t, { webPush, olderCore, showMessage: (text, kind, focus) => shownMessages.push({ text, kind, focus }) });
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const card = () => content.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => card()?.dataset.clmNotificationOfferKind === 'blocked', 'the blocked card');
	const place = olderCore ? 0 : 1;
	assert.equal(content.children[place], card());
	assert.match(card().textContent, /Notifications are blocked for this app/);
	assert.deepEqual([...card().querySelectorAll('ol li')].map((item) => item.textContent).slice(0, 3), [
		'Open the Settings app on this iPhone or iPad.',
		'Tap Notifications, then Cong. Assistant (or the name you gave this app on your Home Screen).',
		'Turn on Allow Notifications.',
	]);
	assert.deepEqual([...card().querySelectorAll('button')].map((button) => button.textContent), ['Not now']);
	assert.ok(!card().contains(doc.activeElement));

	// Back still blocked: the same card stays, and nothing new is asked of WordPress.
	const blocked = card();
	leaveAndComeBack(dom);
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(card(), blocked);

	// Back with them allowed: the one-tap card, at the top, without asking or subscribing.
	leaveAndComeBack(dom, () => {
		device.step = 'check';
		device.startup = 'offer';
	});
	await waitFor(() => card()?.dataset.clmNotificationOfferKind === 'offer', 'the Turn on notifications card');
	assert.equal(content.children[place], card());
	assert.deepEqual(calls.enabled, []);
	assert.equal(calls.startup, 1);
	card().querySelector('button[data-clm-notification-offer-enable="1"]').click();
	assert.deepEqual(calls.enabled, [{ notifyMessages: true, notifyAssignments: true, notifyInbox: true, notifyReports: true }]);
	await waitFor(() => card() === null, 'the card to go');
});

testOnBothCores('Not now on the blocked card rests it through the page', async (t, olderCore) => {
	const { webPush, calls, device } = offerWebPush('blocked');
	device.step = 'blocked';
	const shownMessages = [];
	const dom = await mountWithPush(t, { webPush, olderCore, showMessage: (text, kind) => shownMessages.push({ text, kind }) });
	const content = dom.window.document.querySelector('#clm-admin-content');
	const card = () => content.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => Boolean(card()), 'the blocked card');
	card().querySelector('button[data-clm-notification-offer-later="1"]').click();
	assert.equal(card(), null);
	assert.equal(calls.dismissed, 1);
	assert.deepEqual(calls.enabled, []);
	assert.equal(shownMessages.at(-1).text, 'You can allow notifications later in the Settings app on this device.');
	// Resting now: coming back with nothing changed looks no further.
	device.step = 'none';
	device.startup = 'none';
	const rechecks = calls.rechecks;
	leaveAndComeBack(dom);
	leaveAndComeBack(dom);
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.ok(calls.rechecks <= rechecks + 1, 'at most one look after the rest began');
	assert.equal(card(), null);
});

test('the administrator card never goes over a saved schedule shown while offline', async (t) => {
	const scheduleFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-schedule-v2.json', import.meta.url), 'utf8'));
	let offlineNow = false;
	const snapshots = new Map();
	const offline = {
		isEnabled: () => true,
		saveSnapshot: async (kind, raw) => {
			snapshots.set(kind, { raw: structuredClone(raw), savedAt: Date.now() - 10_000 });
			return true;
		},
		loadSnapshot: async (kind) => snapshots.get(kind) ?? null,
		listMaps: async () => [],
		pruneForScopes: async () => {},
		clearAll: async () => snapshots.clear(),
		formatSavedCopyTime: () => '10:00',
		shouldFallbackToOffline: (error) => {
			const status = error && typeof error === 'object' ? Number(error.status) : 0;
			return !(status === 401 || status === 403 || status === 400);
		},
	};
	const { webPush } = offerWebPush('offer');
	const shownMessages = [];
	const dom = await mountWithPush(t, {
		webPush,
		scopes: ['schedule:read'],
		offline,
		showMessage: (text) => shownMessages.push(text),
		routes: async (route) => {
			if (route === 'schedule') {
				if (offlineNow) throw new TypeError('Failed to fetch');
				return json(structuredClone(scheduleFixture));
			}
			return null;
		},
	});
	const content = dom.window.document.querySelector('#clm-admin-content');
	const card = () => dom.window.document.querySelector('[data-clm-notification-offer="1"]');
	// The first section: the Overview, which shows the schedule too.
	await waitFor(() => Boolean(card()), 'the Turn on notifications card');
	const shown = card();
	assert.equal(content.children[1], shown, 'right under the header of the Overview');
	await waitFor(() => snapshots.has('schedule'), 'the saved schedule');

	offlineNow = true;
	dom.window.document.querySelector('#clm-admin-refresh').click();
	await waitFor(() => card() === null, 'the saved schedule');
	assert.equal(content.querySelector('.clm-hero > .clm-offline-banner--hero').textContent, 'Saved copy from 10:00');
	assert.equal(card(), null, 'the card is not over the saved schedule');

	// Back online, the card is back in its place.
	offlineNow = false;
	dom.window.document.querySelector('#clm-admin-refresh').click();
	await waitFor(() => card() !== null, 'the card over the live schedule');
	assert.equal(content.children[1], card());
	assert.equal(content.querySelector('.clm-offline-banner'), null);
});

test('the administrator card stays under the header of the Overview when a saved change draws the section again', async (t) => {
	const scheduleFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-schedule-v2.json', import.meta.url), 'utf8'));
	// This week has no chairman yet.
	scheduleFixture.today = '2030-01-07';
	scheduleFixture.weeks[0].parts[0].assignments = [];
	scheduleFixture.weeks[0].parts[0].assignmentSlots[0].assignment = null;
	const { webPush } = offerWebPush('offer');
	const shownMessages = [];
	const dom = await mountWithPush(t, {
		webPush,
		scopes: ['schedule:read', 'schedule:candidates', 'schedule:swap'],
		showMessage: (text) => shownMessages.push(text),
		routes: async (route) => {
			if (route === 'schedule') return json(structuredClone(scheduleFixture));
			if (route === 'parts/part-chairman/candidates') return json({ candidates: [{ id: 'participant-blake', displayName: 'Blake Example' }] });
			if (route === 'assignment-slots') return json({ saved: true });
			return null;
		},
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const card = () => doc.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => Boolean(card()), 'the Turn on notifications card');
	const shown = card();
	assert.equal(content.children[1], shown, 'right under the header');

	const choose = () => content.querySelector('[data-clm-overview-control^="choose:midweek:"]');
	await waitFor(() => choose() !== null, 'the part nobody has');
	choose().click();
	const dialogButton = (text) => [...doc.querySelectorAll('.clm-admin-dialog button')].find((b) => b.textContent === text);
	await waitFor(() => doc.querySelector('input[name="clm-swap-candidate"]') !== null, 'who can do it');
	doc.querySelector('input[name="clm-swap-candidate"]').click();
	dialogButton('Review change').click();
	await waitFor(() => dialogButton('Save change') !== undefined, 'the review step');
	dialogButton('Save change').click();
	await waitFor(() => shownMessages.includes('Change saved.'), 'the saved change');
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(card(), shown, 'the same card');
	assert.equal(content.children[1], shown, 'still right under the header');
});

test('the administrator card stands under the notices of the Overview, and neither is moved by the next draw', async (t) => {
	const { webPush } = offerWebPush('offer');
	const memorial = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-overview-notices-v1.json', import.meta.url), 'utf8')).notices.memorial;
	const dom = await mountWithPush(t, {
		webPush,
		routes: async (route) => (route === 'messages' ? json({ messages: [memorial], canSend: false, version: 'a'.repeat(64) }) : null),
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const card = () => doc.querySelector('[data-clm-notification-offer="1"]');
	const notices = () => content.querySelector(':scope > .clm-top-notices');
	await waitFor(() => card() !== null && notices() !== null, 'the card and the notice');
	const stood = [content.querySelector(':scope > .clm-hero'), notices(), card()];
	assert.deepEqual([...content.children].slice(0, 3), stood, 'header, notices, card');
	const moved = [];
	const observer = new dom.window.MutationObserver((records) => {
		for (const { addedNodes } of records) moved.push(...addedNodes);
	});
	observer.observe(content, { childList: true });
	doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => !doc.querySelector('#clm-admin-refresh').disabled, 'the Refresh');
	await new Promise((resolve) => setTimeout(resolve, 50));
	assert.deepEqual([...content.children].slice(0, 3), stood);
	assert.equal(moved.some((node) => stood.includes(node)), false, 'a tap on them is not lost');
	observer.disconnect();
});

test('the administrator card comes back to the top of a Territory-first shell on Back from a card', async (t) => {
	const territoryFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-territory-servant-v1.json', import.meta.url), 'utf8'));
	const { webPush } = offerWebPush('offer');
	const dom = await mountWithPush(t, {
		webPush,
		// A Group Overseer's territory-only device: Territory is the first section.
		scopes: ['session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write'],
		routes: async (route) => {
			if (route === 'territory-cards') return json(structuredClone(territoryFixture.servant.portfolio));
			if (route === 'territory-cards/terr-2') {
				return json({ ...structuredClone(territoryFixture.card), territoryId: 'terr-2', number: 2, locality: 'Westbrook', hasPreview: false, mapCard: null });
			}
			if (route === 'territory-requests') return json({ groups: [], requests: [] });
			return null;
		},
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const card = () => doc.querySelector('[data-clm-notification-offer="1"]');
	const button = (label) => [...content.querySelectorAll('button')].find((b) => b.textContent === label);
	await waitFor(() => Boolean(card()), 'the Turn on notifications card');
	const shown = card();
	assert.equal(content.firstElementChild, shown, 'at the top of the territory cards');

	button('View card details').click();
	await waitFor(() => Boolean(button('Back to territory cards')), 'the card\'s details');
	button('Back to territory cards').click();
	assert.equal(card(), shown, 'the same card');
	assert.equal(content.firstElementChild, shown, 'back at the top of the territory cards');
});

test('the administrator card offered on Messages after an offline start stays at its top when a send or Turn off draws it again', async (t) => {
	const shownMessage = { id: 'msg-1', body: 'Hall cleaning on Saturday.', authorName: 'Sam Overseer', createdAt: '2030-01-10T08:00:00+02:00', expiresAt: '2030-01-17T08:00:00+02:00', mine: true };
	let showing = [shownMessage];
	let offlineNow = true;
	const asked = [];
	const posts = [];
	const offline = {
		isEnabled: () => true,
		saveSnapshot: async () => true,
		loadSnapshot: async () => null,
		listMaps: async () => [],
		pruneForScopes: async () => {},
		clearAll: async () => {},
		formatSavedCopyTime: () => '10:00',
		shouldFallbackToOffline: (error) => !(error && [400, 401, 403].includes(Number(error.status))),
	};
	const { webPush } = offerWebPush('offer');
	const shownMessages = [];
	const dom = await mountWithPush(t, {
		webPush,
		scopes: ['schedule:read'],
		offline,
		showMessage: (text) => shownMessages.push(text),
		routes: async (route) => {
			asked.push(route);
			if (offlineNow) throw new TypeError('Failed to fetch');
			if (route === 'schedule') return json({ code: 'unavailable', message: 'Not in this test.' }, 503);
			// GET and the send's POST both answer the messages showing.
			if (route === 'messages') return json({ messages: showing, canSend: true });
			if (route === 'messages/msg-1/turn-off') {
				posts.push(route);
				showing = [];
				return json({ messages: showing, canSend: true });
			}
			return null;
		},
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const card = () => doc.querySelector('[data-clm-notification-offer="1"]');
	const confirm = (label) => [...doc.querySelector('.clm-admin-dialog').querySelectorAll('button')].find((b) => b.textContent === label).click();
	// Started offline, he opens Messages, then Refresh once connected: the card is offered there.
	const more = () => [...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('More'));
	await waitFor(() => more() !== undefined, 'the sections');
	more().click();
	content.querySelector('[data-clm-more-target="messages"]').click();
	// The top bar waits for what a section loads.
	await waitFor(() => asked.includes('messages') && !doc.querySelector('#clm-admin-refresh').disabled, 'Messages without a connection');
	assert.equal(card(), null);
	offlineNow = false;
	doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => Boolean(card()) && Boolean([...content.querySelectorAll('button')].find((b) => b.textContent === 'Post notice')), 'the card on Messages');
	const shown = card();
	assert.equal(content.firstElementChild, shown, 'at the top of Messages');

	content.querySelector('.clm-notice-form input').value = 'Saturday';
	content.querySelector('textarea').value = 'Field service at 9.';
	[...content.querySelectorAll('button')].find((b) => b.textContent === 'Post notice').click();
	confirm('Post');
	await waitFor(() => shownMessages.includes('Notice posted.'), 'the message to be sent');
	assert.equal(card(), shown, 'the same card after a send');
	assert.equal(content.firstElementChild, shown, 'still at the top of Messages');

	[...content.querySelectorAll('button')].find((b) => b.textContent === 'Turn off').click();
	confirm('Turn off');
	await waitFor(() => shownMessages.includes('Notice turned off.'), 'the message to be turned off');
	assert.deepEqual(posts, ['messages/msg-1/turn-off']);
	assert.equal(card(), shown, 'the same card after Turn off');
	assert.equal(content.firstElementChild, shown, 'still at the top of Messages');
});

testOnBothCores("Don't Allow from the administrator Settings' Enable notifications rests the card as from the card", async (t, olderCore) => {
	const { webPush, calls, device } = offerWebPush('offer');
	webPush.enable = async () => {
		device.step = 'none';
		throw Object.assign(new Error('Notifications are blocked for this app.'), { code: 'notifications_blocked' });
	};
	const shownMessages = [];
	const dom = await mountWithPush(t, { webPush, olderCore, showMessage: (text) => shownMessages.push(text) });
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const card = () => doc.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => Boolean(card()), 'the Turn on notifications card');
	await waitFor(() => shownMessages.some((text) => text.startsWith('Overview updated.')), 'everything on the Overview');
	openSettingsTab(doc);
	await waitFor(() => Boolean(content.querySelector('button[data-clm-push-enable="1"]')), 'Enable notifications in Settings');
	content.querySelector('button[data-clm-push-enable="1"]').click();
	await waitFor(() => shownMessages.includes('Notifications are blocked for this app.'), 'the refusal');
	assert.equal(calls.dismissed, 1, 'the 7-day rest starts');
	assert.equal(card(), null);

	// Back to the first section, and back in front: no card.
	[...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent.includes('Overview')).click();
	await waitFor(() => shownMessages.filter((text) => text.startsWith('Overview updated.')).length === 2, 'the Overview again');
	device.startup = 'none';
	leaveAndComeBack(dom);
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(card(), null);
});

test('on a computer or Android the administrator\'s blocked card gives the browser\'s steps', async (t) => {
	const { webPush, device } = offerWebPush('blocked');
	device.step = 'blocked';
	webPush.isAppleDevice = () => false;
	const shownMessages = [];
	const dom = await mountWithPush(t, { webPush, showMessage: (text) => shownMessages.push(text) });
	const content = dom.window.document.querySelector('#clm-admin-content');
	const card = () => content.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => card()?.dataset.clmNotificationOfferKind === 'blocked', 'the blocked card');
	assert.deepEqual([...card().querySelectorAll('ol li')].map((item) => item.textContent), [
		'Open this browser’s settings for this site (Site settings, or Permissions).',
		'Set Notifications to Allow.',
		'Come back to this app and tap Turn on notifications.',
	]);
	assert.doesNotMatch(card().textContent, /iPhone or iPad/);
	card().querySelector('button[data-clm-notification-offer-later="1"]').click();
	assert.equal(shownMessages.at(-1), 'You can allow notifications later in this browser’s settings for this site.');
});

test('service worker shows the words of a notice, and the fixed text of its kind for whatever is missing or not text', async () => {
	const swSource = readFileSync(new URL('../assets/participant-service-worker.js', import.meta.url), 'utf8');
	const listeners = new Map();
	const shown = [];
	new Function('self', swSource)({
		location: { origin, href: `${origin}/clm/app/service-worker` },
		registration: { scope: `${origin}/clm/app/`, showNotification: async (title, options) => { shown.push([title, options.body, options.tag, options.data.type]); } },
		clients: {},
		addEventListener: (name, fn) => { listeners.set(name, fn); },
	});
	const push = async (payload) => {
		const waited = [];
		listeners.get('push')({ data: { json: () => payload }, waitUntil: (promise) => waited.push(promise) });
		await Promise.all(waited);
		return shown.at(-1);
	};
	const name = 'Congregation Assistant';
	const inboxText = 'You have new updates in your inbox. Open the app to view them.';

	assert.deepEqual(
		await push({ type: 'inbox', tag: 'clm-inbox', url: '/clm/app/', title: 'New assignment', body: 'Bible Reading on Thu 4 Feb 2027.' }),
		['New assignment', 'Bible Reading on Thu 4 Feb 2027.', 'clm-inbox', 'inbox']
	);
	// Each part on its own line.
	assert.equal((await push({ type: 'inbox', title: '2 new assignments', body: 'Bible Reading on Thu 4 Feb 2027.\nHall attendant on Thu 11 Feb 2027.' }))[1].split('\n').length, 2);
	// A notice: its title, and what a tap does.
	assert.deepEqual(await push({ type: 'message', title: 'Big clean of the Kingdom Hall' }), ['Big clean of the Kingdom Hall', 'New notice on the notice board. Open the app to read it.', 'clm-message:Big clean of the Kingdom Hall', 'message']);
	// An older plugin sends no words; anything that is not text counts as none.
	for (const words of [{}, { title: '', body: '' }, { title: '  ', body: 'Only a text' }, { title: { text: 'x' }, body: ['y'] }, { title: 5, body: 6 }, { title: null, body: null }]) {
		assert.deepEqual(await push({ type: 'inbox', ...words }), [name, inboxText, 'clm-inbox', 'inbox'], JSON.stringify(words));
	}
	// A kind this worker does not know shows none of its words.
	assert.deepEqual(await push({ type: 'other', title: 'Unknown', body: 'Unknown' }), [name, 'Open Congregation Assistant to check for updates.', 'clm-update', 'fallback']);
	assert.equal((await push({ type: 'inbox', title: 'New assignment', body: 'x'.repeat(5000) }))[1].length, 1000);
});

test('service worker shows static generic copy for report_reminder and routes clicks to Field Service', async () => {
	const swSource = readFileSync(new URL('../assets/participant-service-worker.js', import.meta.url), 'utf8');
	const listeners = new Map();
	const shown = [];
	const openedUrls = [];
	const postedMessages = [];
	let matchedClients = [];
	const scopeUrl = 'https://congregation.example/clm/app/';
	const swSelf = {
		location: { origin: 'https://congregation.example', href: `${scopeUrl}sw` },
		registration: {
			scope: scopeUrl,
			showNotification: async (title, options) => {
				shown.push({ title, options });
			},
		},
		clients: {
			matchAll: async () => matchedClients,
			openWindow: async (url) => {
				openedUrls.push(url);
				return { url };
			},
		},
		addEventListener: (name, fn) => {
			listeners.set(name, fn);
		},
	};
	new Function('self', swSource)(swSelf);

	const pushHandler = listeners.get('push');
	const clickHandler = listeners.get('notificationclick');
	assert.equal(typeof pushHandler, 'function');
	assert.equal(typeof clickHandler, 'function');

	let pending = null;
	pushHandler({
		data: { json: () => ({ type: 'report_reminder', tag: 'clm-report_reminder', url: '/clm/app/' }) },
		waitUntil: (promise) => { pending = promise; },
	});
	await pending;
	assert.equal(shown.length, 1);
	assert.equal(shown[0].title, 'Congregation Assistant');
	assert.equal(shown[0].options.tag, 'clm-report_reminder');
	assert.equal(shown[0].options.body, 'Reminder to submit your monthly field service report. Open the app to report.');
	assert.equal(shown[0].options.data.type, 'report_reminder');

	// Clicking when no window is open opens `${scopeUrl}#report`.
	matchedClients = [];
	pending = null;
	clickHandler({
		notification: { data: { type: 'report_reminder' }, close: () => {} },
		waitUntil: (promise) => { pending = promise; },
	});
	await pending;
	assert.deepEqual(openedUrls, [`${scopeUrl}#report`]);

	// Clicking when a window is open focuses it and posts `{ type: 'clm-open-report' }`.
	matchedClients = [{
		url: scopeUrl,
		focus: async function () { return this; },
		postMessage: (msg) => { postedMessages.push(msg); },
	}];
	pending = null;
	clickHandler({
		notification: { data: { type: 'report_reminder' }, close: () => {} },
		waitUntil: (promise) => { pending = promise; },
	});
	await pending;
	assert.deepEqual(postedMessages, [{ type: 'clm-open-report' }]);
});


/** The page's service worker as the shell hears it: `tap(type)` is the worker's note for a tapped alert. */
function fakeServiceWorker() {
	const listeners = new Set();
	return {
		addEventListener: (type, fn) => {
			if (type === 'message') listeners.add(fn);
		},
		removeEventListener: (type, fn) => {
			if (type === 'message') listeners.delete(fn);
		},
		tap: (type) => {
			for (const fn of [...listeners]) fn({ data: { type } });
		},
		listening: () => listeners.size,
	};
}

function subscribedWebPush(stored = {}) {
	const prefs = [];
	let status = {
		vapidPublicKey: 'B' + 'A'.repeat(86),
		subscribed: true,
		notifyMessages: true,
		notifyAssignments: true,
		notifyInbox: true,
		notifyReports: true,
		reportRemindersAvailable: true,
		...stored,
	};
	const webPush = {
		isSupported: () => true,
		isStandalone: () => true,
		permission: () => 'granted',
		getStatus: async () => ({ ...status }),
		updatePreferences: async (next) => {
			prefs.push({ ...next });
			status = { ...status, ...next };
			return { ...status };
		},
	};
	return { webPush, prefs };
}

const messagesAnswer = () => json({ messages: [], canSend: true });
const heading = (content) => content.querySelector('h2.clm-section-title')?.textContent ?? '';

test('an administrator device linked to a publisher has the same four choices as a publisher device', async (t) => {
	const { webPush, prefs } = subscribedWebPush();
	const dom = await mountWithPush(t, { webPush });
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	openSettingsTab(doc);
	await waitFor(() => Boolean(content.querySelector('[data-clm-push-messages="1"]')), 'the choices');
	for (const key of ['clmPushMessages', 'clmPushAssignments', 'clmPushInbox', 'clmPushReports']) {
		const box = [...content.querySelectorAll('input[type="checkbox"]')].find((entry) => entry.dataset[key] === '1');
		assert.ok(box, key);
		assert.equal(box.checked, true, `${key} starts on`);
	}
	assert.equal(content.querySelector('[data-clm-push-unlinked="1"]'), null);
	assert.match(content.textContent, /your inbox has a new update, or your monthly field service report is due\. An alert can name your new assignment and its date, or the title of a new notice\. Your device’s settings decide what shows while it is locked\./);
	content.querySelector('[data-clm-push-reports="1"]').click();
	await waitFor(() => prefs.length === 1, 'the saved choice');
	assert.deepEqual(prefs[0], { notifyMessages: true, notifyAssignments: true, notifyInbox: true, notifyReports: false });
});

testOnBothCores('an administrator device with no linked publisher is told so, and keeps only the messages choice', async (t, olderCore) => {
	// Stored from a time the account had a publisher: left as they are.
	const { webPush, prefs } = subscribedWebPush({ notifyAssignments: false, notifyReports: false });
	const dom = await mountWithPush(t, {
		webPush,
		olderCore,
		scopes: ['schedule:read'],
		routes: async (route) => (route === 'schedule' ? json({ code: 'unavailable', message: 'Not in this test.' }, 503) : null),
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	openSettingsTab(doc);
	await waitFor(() => Boolean(content.querySelector('[data-clm-push-messages="1"]')), 'the messages choice');
	assert.equal(
		content.querySelector('[data-clm-push-unlinked="1"]').textContent,
		'This device is not linked to a publisher, so it gets no assignment or report reminders, and it has no Inbox.'
	);
	assert.match(content.textContent, /Receive an alert when a new notice is posted on the notice board\./);
	// Its alerts have no words, so nothing is said about any.
	assert.doesNotMatch(content.textContent, /An alert can name/);
	assert.doesNotMatch(content.textContent, /an assignment is due soon/);
	assert.equal(content.querySelector('[data-clm-push-assignments="1"]'), null);
	assert.equal(content.querySelector('[data-clm-push-inbox="1"]'), null);
	assert.equal(content.querySelector('[data-clm-push-reports="1"]'), null);
	assert.ok(content.querySelector('[data-clm-push-test="1"]'), 'Send test notification');
	assert.ok(content.querySelector('[data-clm-push-disable="1"]'), 'Turn off notifications');

	content.querySelector('[data-clm-push-messages="1"]').click();
	await waitFor(() => prefs.length === 1, 'the saved choice');
	assert.deepEqual(prefs[0], { notifyMessages: false, notifyAssignments: false, notifyInbox: true, notifyReports: false });
});

testOnBothCores('the card on an administrator device with no linked publisher offers message alerts only', async (t, olderCore) => {
	const { webPush } = offerWebPush('offer');
	const dom = await mountWithPush(t, {
		webPush,
		olderCore,
		scopes: ['session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write'],
		routes: async (route) => {
			if (route === 'territory-cards') return json({ code: 'unavailable', message: 'Not in this test.' }, 503);
			if (route === 'territory-requests') return json({ groups: [], requests: [] });
			return null;
		},
	});
	const card = () => dom.window.document.querySelector('[data-clm-notification-offer="1"]');
	await waitFor(() => Boolean(card()), 'the Turn on notifications card');
	assert.equal(card().querySelector('p.clm-help').textContent, 'Get an alert on this device for new notices on the notice board.');
	assert.ok(card().querySelector('[data-clm-notification-offer-enable="1"]'));
});

test('a tapped message or assignment alert opens Messages or the Overview in the administrator shell', async (t) => {
	const serviceWorker = fakeServiceWorker();
	let messageReads = 0;
	const { webPush } = offerWebPush('none');
	const dom = await mountWithPush(t, {
		webPush,
		serviceWorker,
		routes: async (route) => {
			if (route === 'messages') {
				messageReads += 1;
				return messagesAnswer();
			}
			if (route === 'inbox') return json({ items: [], unreadCount: 0 });
			return null;
		},
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const field = () => content.querySelector('textarea');
	assert.equal(serviceWorker.listening(), 1);
	assert.equal(messageReads, 0);

	serviceWorker.tap('clm-open-messages');
	await waitFor(() => Boolean(field()), 'Messages');
	assert.equal(heading(content), 'Notice board');
	assert.equal(messageReads, 1);

	// A second alert while Messages is shown reads it again...
	serviceWorker.tap('clm-open-messages');
	await waitFor(() => messageReads === 2 && Boolean(field()), 'Messages read again');
	// ...but never over words being typed.
	field().value = 'Field service at 9.';
	serviceWorker.tap('clm-open-messages');
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(messageReads, 2);
	assert.equal(field().value, 'Field service at 9.');

	// An assignment reminder: the Overview. A note the shell does not know does nothing.
	serviceWorker.tap('constructor');
	serviceWorker.tap('clm-open-assignments');
	await waitFor(() => !field() && doc.querySelector('#clm-admin-title').textContent.includes('Overview'), 'the Overview');
	// The Overview reads the notices too, for To do.
	await waitFor(() => messageReads === 3, 'the notices of To do');

	// The address the worker opens a closed app at works the same way, and is taken off once used.
	dom.window.location.hash = '#messages';
	await waitFor(() => Boolean(field()), 'Messages from the address');
	assert.equal(messageReads, 4);
	assert.equal(dom.window.location.hash, '');
	assert.equal(dom.window.location.pathname, '/clm/app/');
});

/** The administrator shell opened on Messages, with [answers] as the lists WordPress sends, the last one again after that. */
async function mountMessages(t, ...answers) {
	const serviceWorker = fakeServiceWorker();
	const sent = [];
	const said = [];
	const { webPush } = offerWebPush('none');
	const dom = await mountWithPush(t, {
		webPush,
		serviceWorker,
		showMessage: (text) => said.push(text),
		routes: async (route, options) => {
			if (route === 'messages') {
				if (options?.method === 'POST') sent.push(JSON.parse(String(options.body)));
				return json({ messages: answers.length > 1 ? answers.shift() : answers[0], canSend: true });
			}
			if (route === 'inbox') return json({ items: [], unreadCount: 0 });
			return null;
		},
	});
	serviceWorker.tap('clm-open-messages');
	const doc = dom.window.document;
	return { doc, content: doc.querySelector('#clm-admin-content'), sent, said };
}

const congregationMessage = (overrides = {}) => ({
	id: 'msg-1',
	body: 'Hall cleaning on Saturday.',
	authorName: 'Sam Overseer',
	createdAt: '2030-01-10 08:00:00',
	expiresAt: '2030-01-17 08:00:00',
	mine: true,
	...overrides,
});

test('a congregation message with line breaks shows on Messages, as text and with its lines', async (t) => {
	const body = 'Hall cleaning on Saturday.\nBring <b>gloves</b>.\n\nThank you!';
	const { content } = await mountMessages(t, [
		congregationMessage({ body }),
		congregationMessage({ id: 'msg-2', body: 'One line only.' }),
	]);
	await waitFor(() => content.querySelectorAll('article').length === 2, 'both messages');
	const shown = [...content.querySelectorAll('article .clm-message-body')];
	assert.deepEqual(shown.map((line) => line.textContent), [body, 'One line only.']);
	assert.equal(shown[0].childElementCount, 0, 'the message is text, never HTML');

	// The class is what keeps the lines apart on the screen.
	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	assert.match(css, /\n\.clm-message-body \{[^}]*white-space: pre-line;/);
});

test('a notice is posted with its line breaks, and the question before it shows them', async (t) => {
	const text = 'Field service at 9.\nMeet at the hall.\n\nBring water.';
	const { doc, content, sent } = await mountMessages(t, [], [congregationMessage({ title: 'Saturday', body: text })]);
	await waitFor(() => Boolean(content.querySelector('textarea')), 'the notice form');
	content.querySelector('.clm-notice-form input[type="text"]').value = 'Saturday';
	content.querySelector('textarea').value = text;
	[...content.querySelectorAll('button')].find((b) => b.textContent === 'Post notice').click();
	const dialog = doc.querySelector('.clm-admin-dialog');
	const quoted = dialog.querySelector('.clm-message-body');
	assert.equal(quoted?.textContent, `Saturday\n${text}`);
	assert.equal(quoted.childElementCount, 0, 'the notice is text, never HTML');
	[...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Post').click();
	await waitFor(() => content.querySelector('article .clm-message-body')?.textContent === text, 'the posted notice');
	assert.deepEqual(sent.map(({ title, body }) => ({ title, body })), [{ title: 'Saturday', body: text }]);
});

test('Messages still refuses every other control character, and a line break anywhere but in the message', async (t) => {
	for (const bad of [
		{ body: 'tab\there' },
		{ body: 'carriage\rreturn' },
		{ body: 'two\nlines and a\ttab' },
		{ authorName: 'Two\nlines' },
		{ title: 'Two\nlines' },
	]) {
		await t.test(JSON.stringify(bad), async (st) => {
			const { content, said } = await mountMessages(st, [congregationMessage(bad)]);
			const refused = `Invalid administrator response ${bad.authorName ? 'author' : bad.title ? 'title' : 'message'}.`;
			await waitFor(() => said.includes(refused), 'the refusal');
			assert.equal(content.querySelectorAll('article').length, 0);
		});
	}
	// Direction marks and the like are taken out of every answer before it is read, so they never reach the screen.
	await t.test('invisible marks', async (st) => {
		const { content } = await mountMessages(st, [congregationMessage({ body: 'one\u202e line\u2028still\ntwo\u0007' })]);
		await waitFor(() => content.querySelectorAll('article').length === 1, 'the message');
		assert.equal(content.querySelector('article .clm-message-body').textContent, 'one line still\ntwo');
	});
});

test('a message alert tapped while Messages is loading does not draw the section twice', async (t) => {
	const serviceWorker = fakeServiceWorker();
	let held = true;
	const waiting = [];
	const { webPush } = offerWebPush('none');
	const dom = await mountWithPush(t, {
		webPush,
		serviceWorker,
		routes: async (route) => {
			if (route === 'messages') return held ? new Promise((resolve) => waiting.push(() => resolve(messagesAnswer()))) : messagesAnswer();
			if (route === 'inbox') return json({ items: [], unreadCount: 0 });
			return null;
		},
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const title = doc.querySelector('#clm-admin-title');

	// Messages is on screen and its first read has not answered yet.
	serviceWorker.tap('clm-open-messages');
	await waitFor(() => waiting.length === 1, 'the first read of Messages');
	serviceWorker.tap('clm-open-messages');
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(waiting.length, 1, 'a section that is loading is not read a second time');
	waiting.shift()();
	await waitFor(() => content.querySelectorAll('textarea').length > 0, 'Messages');
	assert.equal(content.querySelectorAll('textarea').length, 1);

	// Away to the Overview and back while a read still waits: only the latest draw shows.
	serviceWorker.tap('clm-open-messages');
	await waitFor(() => waiting.length === 1, 'Messages read again');
	serviceWorker.tap('clm-open-assignments');
	await waitFor(() => title.textContent.includes('Overview') && doc.querySelector('#clm-admin-refresh').disabled === false, 'the Overview');
	serviceWorker.tap('clm-open-messages');
	// The Overview may have asked for the notices as well.
	await waitFor(() => waiting.length >= 2, 'Messages read once more');
	held = false;
	for (const answer of waiting.splice(0)) answer();
	await waitFor(() => content.querySelectorAll('textarea').length > 0, 'Messages again');
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(content.querySelectorAll('textarea').length, 1);
	assert.equal(content.querySelectorAll('h2.clm-section-title').length, 1);
	assert.equal(doc.querySelector('#clm-admin-refresh').disabled, false);
});

test('a tapped alert that changes the section puts the focus on its title, and leaves it alone otherwise', async (t) => {
	const serviceWorker = fakeServiceWorker();
	let messageReads = 0;
	const { webPush } = offerWebPush('none');
	const dom = await mountWithPush(t, {
		webPush,
		serviceWorker,
		routes: async (route) => {
			if (route === 'messages') {
				messageReads += 1;
				return messagesAnswer();
			}
			if (route === 'inbox') return json({ items: [], unreadCount: 0 });
			return null;
		},
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const title = doc.querySelector('#clm-admin-title');
	const refresh = doc.querySelector('#clm-admin-refresh');

	// Focus on a control that stays on the page: the section changes, so its title takes it.
	refresh.focus();
	serviceWorker.tap('clm-open-messages');
	await waitFor(() => Boolean(content.querySelector('textarea')) && doc.activeElement === title, 'the focus on the Messages title');
	assert.equal(title.getAttribute('tabindex'), '-1');
	assert.ok(title.textContent.includes('Notice board'));

	// Read again in place with the focus on a control that stays: it is not moved.
	refresh.focus();
	serviceWorker.tap('clm-open-messages');
	await waitFor(() => messageReads === 2 && Boolean(content.querySelector('textarea')) && refresh.disabled === false, 'Messages read again');
	assert.equal(doc.activeElement, refresh);

	// Read again with the focus inside the section: that control goes, so the title takes it.
	content.querySelector('textarea').focus();
	serviceWorker.tap('clm-open-messages');
	await waitFor(() => messageReads === 3 && doc.activeElement === title, 'the focus on the title after the redraw');

	// From inside Messages to the Overview.
	content.querySelector('textarea').focus();
	serviceWorker.tap('clm-open-assignments');
	await waitFor(() => title.textContent.includes('Overview') && doc.activeElement === title, 'the focus on the Overview title');
});

test('an administrator device with no linked publisher opens Messages from a tapped alert, and has no Inbox to open', async (t) => {
	const serviceWorker = fakeServiceWorker();
	const asked = [];
	const { webPush } = offerWebPush('none');
	const dom = await mountWithPush(t, {
		webPush,
		serviceWorker,
		scopes: ['schedule:read'],
		routes: async (route) => {
			asked.push(route);
			if (route === 'schedule') return json({ code: 'unavailable', message: 'Not in this test.' }, 503);
			if (route === 'messages') return messagesAnswer();
			return null;
		},
	});
	const content = dom.window.document.querySelector('#clm-admin-content');
	for (const type of ['clm-open-inbox', 'clm-open-report', 'clm-open-assignments']) serviceWorker.tap(type);
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(asked.includes('inbox'), false);
	assert.equal(asked.includes('reports'), false);
	assert.equal(content.querySelector('textarea'), null, 'Notice board is not open yet');

	serviceWorker.tap('clm-open-messages');
	await waitFor(() => Boolean(content.querySelector('textarea')), 'Messages');
	assert.equal(heading(content), 'Notice board');
});

test('the administrator shell opened by a tap on a message alert starts on Messages', async (t) => {
	const { webPush } = offerWebPush('none');
	let messageReads = 0;
	let boardAsked = null;
	const asked = new Promise((resolve) => { boardAsked = resolve; });
	const dom = await mountWithPush(t, {
		webPush,
		hash: '#messages',
		routes: async (route) => {
			if (route === 'messages') {
				messageReads += 1;
				boardAsked();
				return messagesAnswer();
			}
			// The start reads the Overview first, one thing after another: with a quick answer here it would
			// get to its own notices before the Notice board opens.
			if (route === 'schedule') await asked;
			if (route === 'inbox') return json({ items: [], unreadCount: 0 });
			return null;
		},
	});
	const content = dom.window.document.querySelector('#clm-admin-content');
	await waitFor(() => Boolean(content.querySelector('textarea')), 'Messages');
	assert.equal(messageReads, 1);
	// The address is used once: a reload of the page later starts on the first section.
	assert.equal(dom.window.location.hash, '');
	assert.equal(dom.window.location.href, `${origin}/clm/app/`);
});

test('service worker sends a tapped message or assignment alert to its screen, and a test alert just opens the app', async () => {
	const swSource = readFileSync(new URL('../assets/participant-service-worker.js', import.meta.url), 'utf8');
	const listeners = new Map();
	const openedUrls = [];
	const posted = [];
	let matchedClients = [];
	const scopeUrl = 'https://congregation.example/clm/app/';
	new Function('self', swSource)({
		location: { origin: 'https://congregation.example', href: `${scopeUrl}sw` },
		registration: { scope: scopeUrl, showNotification: async () => {} },
		clients: {
			matchAll: async () => matchedClients,
			openWindow: async (url) => {
				openedUrls.push(url);
				return { url };
			},
		},
		addEventListener: (name, fn) => {
			listeners.set(name, fn);
		},
	});
	const tap = async (type) => {
		let pending = null;
		listeners.get('notificationclick')({
			notification: { data: { type }, close: () => {} },
			waitUntil: (promise) => { pending = promise; },
		});
		await pending;
	};
	for (const type of ['message', 'assignment', 'test', 'constructor', undefined]) await tap(type);
	assert.deepEqual(openedUrls, [`${scopeUrl}#messages`, `${scopeUrl}#assignments`, scopeUrl, scopeUrl, scopeUrl]);

	matchedClients = [{
		url: scopeUrl,
		focus: async function () { return this; },
		postMessage: (msg) => { posted.push(msg); },
	}];
	for (const type of ['message', 'assignment', 'test', 'constructor']) await tap(type);
	assert.deepEqual(posted, [{ type: 'clm-open-messages' }, { type: 'clm-open-assignments' }]);
});
