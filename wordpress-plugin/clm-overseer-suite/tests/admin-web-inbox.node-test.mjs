// Node-native tests for the administrator shell's Inbox: one GET /inbox at a
// time, the unread count in the Inbox button's label, and focus kept in place.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const origin = 'https://example.test';
const deviceId = 'admin-inbox-device';
const SCOPES = ['schedule:read', 'assignments:self'];
// The inbox contract shared with the plugin and Android.
const inboxFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-inbox-v1.json', import.meta.url),
	'utf8'
)).inbox;
const requestNotices = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-inbox-v1.json', import.meta.url),
	'utf8'
)).requestNotices;
const publisherRequestsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-publisher-requests-v1.json', import.meta.url),
	'utf8'
));
const personalFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-personal-territories-v1.json', import.meta.url),
	'utf8'
));
const servantFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-territory-servant-v1.json', import.meta.url),
	'utf8'
));

async function loadAdmin(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-web-inbox-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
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

/**
 * Chrome and WebKit move the focus to <body> when the focused button is
 * disabled; jsdom keeps it there. Do as the browsers do.
 */
function blurButtonsWhenDisabled(window) {
	const proto = window.HTMLButtonElement.prototype;
	const descriptor = Object.getOwnPropertyDescriptor(proto, 'disabled');
	Object.defineProperty(proto, 'disabled', {
		configurable: true,
		get() {
			return descriptor.get.call(this);
		},
		set(value) {
			// jsdom will not blur a button that is already disabled.
			if (value && this.ownerDocument.activeElement === this) this.blur();
			descriptor.set.call(this, value);
		},
	});
}

/**
 * Mount the shell with an Inbox button; `hash` is the address's fragment ("#inbox" from an alert).
 * `answer(route, method, body)` may answer a request (or a promise of one) instead of the stock answer.
 */
async function mountInboxShell(t, { hash = '', answer = () => undefined, scopes = SCOPES } = {}) {
	const admin = await loadAdmin(t);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" class="clm-topbar-back" type="button" hidden><svg aria-hidden="true"></svg><span>More</span></button>
				<div class="clm-topbar-heading">
					<h1 id="clm-admin-title" class="clm-topbar-title">Congregation Assistant</h1>
					<p id="clm-admin-status" class="clm-topbar-sub"></p>
				</div>
				<button id="clm-admin-inbox-btn" class="clm-topbar-inbox" type="button" aria-label="Inbox" hidden>
					<span id="clm-admin-inbox-badge" class="clm-topbar-badge" hidden></span>
					<span class="clm-sr-only">Inbox</span>
				</button>
				<button id="clm-admin-refresh" class="clm-topbar-refresh" type="button">Refresh section</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden>
				<button id="clm-admin-disconnect" type="button">Disconnect this device</button>
			</section>
			<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/${hash}` });
	dom.window.scrollTo = () => {};
	blurButtonsWhenDisabled(dom.window);
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const requests = [];
	const open = countRequests(t);
	// What the shell posts in the page's shared notice.
	const messages = [];
	let inbox = structuredClone(inboxFixture);
	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		MutationObserver: dom.window.MutationObserver,
		CustomEvent: dom.window.CustomEvent,
		navigator: {},
		fetch: open.counted(async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const method = options.method || 'GET';
			requests.push({ route, method });
			const special = await answer(route, method, options.body ? JSON.parse(String(options.body)) : null);
			if (special !== undefined) return special;
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
					wpRole: 'clm_coordinator',
					wpRoleLabel: null,
					isAdministrator: false,
				});
			}
			if (route === 'territory-servant') return json({ isTerritoryServant: false });
			if (route === 'messages') return json({ messages: [], canSend: false, version: 'v1' });
			if (route === 'assignments') {
				return json({
					from: '2030-01-01',
					to: '2030-04-30',
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-10T08:00:00+02:00',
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
			if (route === 'inbox') return json(inbox);
			if (route === 'inbox/read-all' && method === 'POST') {
				inbox = {
					...inbox,
					items: inbox.items.map((item) => ({ ...item, readAt: item.readAt ?? '2026-12-02T09:00:00Z' })),
					unreadCount: 0,
					version: 'c'.repeat(32),
				};
				return json(inbox);
			}
			if (route.startsWith('inbox/') && route.endsWith('/read') && method === 'POST') return json(inbox);
			// Anything else a section asks for is not part of these tests.
			return json({ code: 'rest_no_route', message: 'Not here.' }, 404);
		}),
	};
	const previous = new Map();
	for (const [key, value] of Object.entries(globals)) {
		previous.set(key, Object.getOwnPropertyDescriptor(globalThis, key));
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	let mounted = null;
	t.after(async () => {
		try {
			mounted?.unmount();
			// What is still being asked is answered on this page, and not taken for the next test's.
			await open.ended();
		} finally {
			for (const [key, descriptor] of previous.entries()) {
				if (descriptor) Object.defineProperty(globalThis, key, descriptor);
				else delete globalThis[key];
			}
			dom.window.close();
		}
	});
	const session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const doc = dom.window.document;
	mounted = await admin.mountAdminShell({
		root: doc.querySelector('.clm-participant-shell'),
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.224',
		helpers: { showMessage: (text, kind, focus) => messages.push({ text, kind, focus: Boolean(focus) }) },
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => false,
	});
	const content = doc.querySelector('#clm-admin-content');
	const rows = () => [...content.querySelectorAll('[data-clm-inbox-id]')];
	return {
		doc,
		content,
		rows,
		title: doc.querySelector('#clm-admin-title'),
		back: doc.querySelector('#clm-admin-back'),
		requests,
		messages,
		nav: (label) => [...doc.querySelectorAll('#clm-admin-nav button')].find((button) => button.textContent === label),
		inboxButton: doc.querySelector('#clm-admin-inbox-btn'),
		badge: doc.querySelector('#clm-admin-inbox-badge'),
		refresh: doc.querySelector('#clm-admin-refresh'),
		inboxReads: () => requests.filter((request) => request.method === 'GET' && request.route === 'inbox'),
		markAll: () => content.querySelector('[data-clm-inbox-mark-all]'),
		summary: () => content.querySelector('[data-clm-inbox-summary]'),
		/** Waits until nothing asked of WordPress is still on its way, or about to be asked. */
		settled: open.ended,
	};
}

test('the Inbox button\'s label carries the unread count that its badge shows', async (t) => {
	const template = readFileSync(
		new URL('../templates/participant-web-app.php', import.meta.url),
		'utf8'
	);
	assert.match(
		template,
		/<span id="clm-admin-inbox-badge" class="clm-topbar-badge" aria-hidden="true" hidden><\/span>/
	);

	const shell = await mountInboxShell(t);
	await waitFor(() => shell.badge.textContent === '3', 'the inbox badge');
	assert.equal(shell.inboxButton.hidden, false);
	assert.equal(shell.badge.getAttribute('aria-hidden'), 'true');
	assert.equal(shell.inboxButton.getAttribute('aria-label'), 'Inbox, 3 unread updates');

	shell.inboxButton.click();
	await waitFor(() => shell.markAll() !== null, 'the inbox');
	shell.markAll().click();
	await waitFor(() => shell.badge.hidden === true, 'all marked read');
	assert.equal(shell.badge.getAttribute('aria-hidden'), 'true');
	assert.equal(shell.inboxButton.getAttribute('aria-label'), 'Inbox');
});

test('the Inbox badge hides 99+ overflow text from assistive technology while keeping exact count in aria-label', async (t) => {
	const shell = await mountInboxShell(t, {
		answer: (route) => (route === 'inbox' ? json({ ...structuredClone(inboxFixture), unreadCount: 105 }) : undefined),
	});
	await waitFor(() => shell.badge.textContent === '99+', 'the overflow inbox badge');
	assert.equal(shell.inboxButton.hidden, false);
	assert.equal(shell.badge.hidden, false);
	assert.equal(shell.badge.getAttribute('aria-hidden'), 'true');
	assert.equal(shell.inboxButton.getAttribute('aria-label'), 'Inbox, 105 unread updates');
});

test('opened from a report reminder, the shell opens the person\'s own report', async (t) => {
	const shell = await mountInboxShell(t, { hash: '#report' });
	await waitFor(() => shell.doc.querySelector('.clm-ops-dialog-overlay') !== null, 'the report dialog');
	assert.match(shell.doc.querySelector('.clm-ops-dialog-overlay h2').textContent, /My field service report/);
	await waitFor(() => shell.requests.some((request) => request.route === 'reports'), 'the report read');
});

test('opened from an inbox alert, the shell reads the inbox once, and opening it again soon reads nothing', async (t) => {
	const shell = await mountInboxShell(t, { hash: '#inbox' });
	await waitFor(() => shell.rows().length === 4, 'the inbox shown');
	await shell.settled();
	assert.equal(shell.inboxReads().length, 1, 'the start-up read is the only one');

	shell.inboxButton.click();
	await shell.settled();
	assert.equal(shell.rows().length, 4);
	assert.equal(shell.inboxReads().length, 1, 'a copy that has just arrived is shown as it is');

	// Refresh on the Inbox always asks again.
	shell.refresh.click();
	await waitFor(() => shell.inboxReads().length === 2, 'the inbox refresh');
});

test('the Inbox keeps the focus where it was when it is drawn again, marked read, or a row is opened', async (t) => {
	const shell = await mountInboxShell(t);
	await waitFor(() => shell.badge.textContent === '3', 'the inbox badge');
	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 4 && !shell.refresh.disabled, 'the inbox rows');

	// An inbox alert while it is open, once the copy is stale: read again and
	// drawn again, with the shell not busy.
	const realNow = Date.now.bind(Date);
	t.mock.method(Date, 'now', () => realNow() + 60_000);
	const third = shell.rows()[2];
	third.focus();
	assert.equal(shell.doc.activeElement, third);
	shell.doc.defaultView.location.hash = '#inbox';
	await waitFor(() => shell.inboxReads().length === 2 && shell.rows()[2] !== third, 'the inbox drawn again');
	assert.equal(shell.doc.activeElement, shell.rows()[2], 'the same row has the focus again');
	assert.equal(shell.doc.activeElement.dataset.clmInboxId, third.dataset.clmInboxId);

	// Mark all read takes its own button away: the summary line takes the focus,
	// although the busy shell disabled the button (and so took its focus) first.
	assert.equal(shell.markAll().className, 'clm-button');
	shell.markAll().focus();
	shell.markAll().click();
	assert.equal(shell.markAll().disabled, true, 'the shell is busy');
	assert.equal(shell.doc.activeElement, shell.doc.body, 'the disabled button lost the focus');
	await waitFor(() => shell.markAll() === null, 'all marked read');
	assert.equal(shell.summary().textContent, 'All caught up');
	assert.equal(shell.doc.activeElement, shell.summary());

	// Opening a row closes the Inbox: the section's title takes the focus.
	const row = shell.rows()[1];
	row.focus();
	row.click();
	assert.equal(shell.doc.activeElement, shell.title);
	assert.notEqual(shell.title.textContent, 'Inbox');
});

test('while the Inbox is open the back button says Back, and says More again once it closes', async (t) => {
	const shell = await mountInboxShell(t);
	await waitFor(() => shell.badge.textContent === '3', 'the inbox badge');
	const label = () => shell.back.querySelector('span').textContent;
	assert.equal(shell.back.hidden, true);
	assert.equal(label(), 'More');

	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 4, 'the inbox');
	assert.equal(shell.back.hidden, false);
	assert.equal(label(), 'Back', 'it returns to the section before the Inbox, not to More');

	shell.back.click();
	await waitFor(() => shell.title.textContent !== 'Inbox', 'the section before the Inbox');
	assert.equal(shell.back.hidden, true);
	assert.equal(label(), 'More');
});

test('a section that answers after an inbox alert opened the Inbox leaves the Inbox on screen', async (t) => {
	let holdOverview = false;
	let releaseOverview = null;
	const shell = await mountInboxShell(t, {
		// Held, then given the stock answer.
		answer: (route) => (route === 'assignments' && holdOverview
			? new Promise((resolve) => {
				releaseOverview = resolve;
			}).then(() => undefined)
			: undefined),
	});
	await waitFor(() => shell.badge.textContent === '3' && !shell.refresh.disabled, 'the Overview and the inbox badge');
	// Refresh reloads the Overview, and its answer is held back.
	holdOverview = true;
	shell.refresh.click();
	await waitFor(() => typeof releaseOverview === 'function', 'the Overview read');
	// An inbox alert is tapped while the Overview loads (its buttons are disabled then).
	shell.doc.defaultView.location.hash = '#inbox';
	await waitFor(() => shell.rows().length === 4, 'the inbox');
	const posted = shell.messages.length;
	releaseOverview();
	await waitFor(() => !shell.refresh.disabled, 'the Overview load to finish');
	await shell.settled();
	assert.equal(shell.title.textContent, 'Inbox');
	assert.equal(shell.rows().length, 4, 'the Overview did not draw over the Inbox');
	assert.equal(shell.content.querySelector('.clm-glance-card'), null);
	assert.deepEqual(
		shell.messages.slice(posted).map((entry) => entry.text).filter((text) => text !== ''),
		[],
		'the Inbox does not say "Overview updated."'
	);
});

test('a section load that fails after an inbox alert opened the Inbox posts no error and leaves the focus in the Inbox', async (t) => {
	let holdOverview = false;
	let releaseOverview = null;
	const shell = await mountInboxShell(t, {
		// Held, then refused.
		answer: (route) => (route === 'assignments' && holdOverview
			? new Promise((resolve) => {
				releaseOverview = resolve;
			}).then(() => json({ code: 'clm_internal_error', message: 'The overview broke.' }, 500))
			: undefined),
	});
	await waitFor(() => shell.badge.textContent === '3' && !shell.refresh.disabled, 'the Overview and the inbox badge');
	holdOverview = true;
	shell.refresh.click();
	await waitFor(() => typeof releaseOverview === 'function', 'the Overview read');
	shell.doc.defaultView.location.hash = '#inbox';
	await waitFor(() => shell.rows().length === 4, 'the inbox');
	// The person is reading an Inbox row when the Overview's answer comes.
	const row = shell.rows()[0];
	row.focus();
	assert.equal(shell.doc.activeElement, row);
	const posted = shell.messages.length;
	releaseOverview();
	await waitFor(() => shell.requests.filter((request) => request.route === 'assignments').length >= 2, 'the Overview read to be answered');
	await shell.settled();
	assert.equal(shell.title.textContent, 'Inbox');
	assert.equal(shell.rows().length, 4);
	assert.deepEqual(
		shell.messages.slice(posted).filter((entry) => entry.kind === 'error' || entry.focus),
		[],
		'no error about the Overview is posted on the Inbox, nor does anything take the focus'
	);
	// The Inbox may have been read again meanwhile and drawn anew: the same row, then, has the focus.
	assert.equal(shell.doc.activeElement, shell.rows()[0], 'the focus stays on the Inbox row');
	assert.equal(shell.doc.activeElement.dataset.clmInboxId, row.dataset.clmInboxId);
});

test('an inbox alert closes a section dialog open on the page, so it does not cover the Inbox', async (t) => {
	const shell = await mountInboxShell(t);
	await waitFor(() => shell.badge.textContent === '3' && !shell.refresh.disabled, 'the inbox badge');
	// As Directory and the other sections open theirs: on the page itself, outside the shell.
	const sectionDialog = shell.doc.createElement('div');
	sectionDialog.className = 'clm-ops-dialog-overlay';
	shell.doc.body.append(sectionDialog);
	shell.doc.documentElement.classList.add('clm-dialog-open');
	shell.doc.defaultView.location.hash = '#inbox';
	await waitFor(() => shell.rows().length === 4, 'the inbox');
	assert.equal(shell.doc.querySelector('.clm-ops-dialog-overlay'), null);
	assert.equal(shell.doc.documentElement.classList.contains('clm-dialog-open'), false);
});

test('a section still loading when an inbox alert opens the Inbox leaves no "Loading…" on it', async (t) => {
	const heldReads = [];
	const shell = await mountInboxShell(t, {
		// Held, then given no schedule: its error is not posted on the Inbox either.
		answer: (route) => (route === 'schedule'
			? new Promise((resolve) => {
				heldReads.push(resolve);
			}).then(() => json({ code: 'clm_internal_error', message: 'The schedule broke.' }, 500))
			: undefined),
	});
	await waitFor(() => shell.badge.textContent === '3' && !shell.refresh.disabled, 'the Overview and the inbox badge');
	shell.nav('Schedule').click();
	await waitFor(() => heldReads.length === 2, 'the schedule read for the Overview and by the Schedule');
	assert.equal(shell.messages.at(-1).text, 'Loading schedule…');
	shell.doc.defaultView.location.hash = '#inbox';
	await waitFor(() => shell.rows().length === 4, 'the inbox');
	assert.equal(shell.messages.at(-1).text, '', 'the Inbox does not say "Loading schedule…"');
	for (const release of heldReads) release();
	await waitFor(() => !shell.refresh.disabled, 'the schedule load to finish');
	await shell.settled();
	assert.equal(shell.title.textContent, 'Inbox');
	assert.equal(shell.messages.at(-1).text, '');
});

test('an inbox alert leaves a section dialog that is saving, which says how the save went', async (t) => {
	const shell = await mountInboxShell(t);
	await waitFor(() => shell.badge.textContent === '3' && !shell.refresh.disabled, 'the inbox badge');
	// As Directory marks its publisher dialog while the save is on its way.
	const sectionDialog = shell.doc.createElement('div');
	sectionDialog.className = 'clm-ops-dialog-overlay';
	sectionDialog.setAttribute('data-clm-saving', '');
	shell.doc.body.append(sectionDialog);
	shell.doc.documentElement.classList.add('clm-dialog-open');
	shell.doc.defaultView.location.hash = '#inbox';
	await shell.settled();
	assert.equal(shell.doc.body.contains(sectionDialog), true);
	assert.equal(shell.doc.documentElement.classList.contains('clm-dialog-open'), true);
	assert.notEqual(shell.title.textContent, 'Inbox');
	assert.equal(shell.rows().length, 0);

	// The save answers (here, refused): the dialog stays to say so, and the Inbox waits.
	sectionDialog.removeAttribute('data-clm-saving');
	await shell.settled();
	assert.notEqual(shell.title.textContent, 'Inbox');
	// The person closes the dialog: the alert they tapped now opens the Inbox.
	sectionDialog.remove();
	await waitFor(() => shell.rows().length === 4, 'the inbox after the dialog closed');
	assert.equal(shell.title.textContent, 'Inbox');
});

test('Back from an Inbox opened from More returns to More', async (t) => {
	// Six sections: the bar has a More slot.
	const shell = await mountInboxShell(t, { scopes: [...SCOPES, 'territories:cards:read'] });
	await waitFor(() => shell.badge.textContent === '3' && !shell.refresh.disabled, 'the Overview and the inbox badge');
	shell.nav('More').click();
	assert.equal(shell.title.textContent, 'More');
	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 4, 'the inbox');
	assert.equal(shell.back.hidden, false);
	// An alert while it is open still goes back to More.
	const realNow = Date.now.bind(Date);
	t.mock.method(Date, 'now', () => realNow() + 60_000);
	shell.doc.defaultView.location.hash = '#inbox';
	await waitFor(() => shell.inboxReads().length === 2 && !shell.refresh.disabled, 'the inbox read again');

	shell.back.click();
	assert.equal(shell.title.textContent, 'More');
	assert.ok(shell.content.querySelector('.clm-more-item'));

	// From a section, Back still returns to that section.
	shell.content.querySelector('[data-clm-more-target="settings"]').click();
	await waitFor(() => shell.title.textContent === 'Settings', 'Settings');
	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 4, 'the inbox again');
	shell.back.click();
	await waitFor(() => shell.title.textContent === 'Settings', 'Settings again');
});

function extractCssCustomProperties(block) {
	const tokens = new Map();
	for (const match of block.matchAll(/(--[a-z0-9-]+)\s*:\s*([^;]+);/gi)) {
		tokens.set(match[1], match[2].trim());
	}
	return tokens;
}

function relativeLuminance(hex) {
	const clean = hex.trim().replace(/^#/, '');
	assert.match(clean, /^[0-9a-f]{6}$/i, `Expected 6-digit hex color, got ${hex}`);
	const [r, g, b] = [0, 2, 4].map((offset) => {
		const srgb = parseInt(clean.slice(offset, offset + 2), 16) / 255;
		return srgb <= 0.04045 ? srgb / 12.92 : ((srgb + 0.055) / 1.055) ** 2.4;
	});
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrastRatio(foreground, background) {
	const lighter = Math.max(relativeLuminance(foreground), relativeLuminance(background));
	const darker = Math.min(relativeLuminance(foreground), relativeLuminance(background));
	return (lighter + 0.05) / (darker + 0.05);
}

test('inbox unread badges pair --clm-app-error with --clm-app-on-error above 4.5:1 contrast in light and dark modes', () => {
	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');

	const lightRootMatch = css.match(/^:root\s*\{([^}]+)\}/m);
	assert.ok(lightRootMatch, 'expected top-level :root block in participant-web-app.css');
	const lightTokens = extractCssCustomProperties(lightRootMatch[1]);

	const darkMediaMatch = css.match(/@media\s*\(\s*prefers-color-scheme:\s*dark\s*\)\s*\{\s*:root\s*\{([^}]+)\}/);
	assert.ok(darkMediaMatch, 'expected dark-mode :root block in participant-web-app.css');
	const darkTokens = new Map([...lightTokens, ...extractCssCustomProperties(darkMediaMatch[1])]);

	const badgeRuleMatch = css.match(/\.clm-topbar-badge\s*\{([^}]+)\}/);
	assert.ok(badgeRuleMatch, 'expected a .clm-topbar-badge rule');
	const badgeRule = badgeRuleMatch[1];

	const bgMatch = badgeRule.match(/background:\s*var\((--[a-z0-9-]+)\)\s*;/i);
	const fgMatch = badgeRule.match(/color:\s*var\((--[a-z0-9-]+)\)\s*;/i);
	assert.ok(bgMatch, 'badge background must use a CSS custom property token');
	assert.ok(fgMatch, 'badge color must use a paired CSS custom property token');
	assert.equal(bgMatch[1], '--clm-app-error');
	assert.equal(fgMatch[1], '--clm-app-on-error');
	assert.match(badgeRule, /border:\s*1px\s+solid\s+transparent\s*;/i, 'badge should preserve its outline in forced-colors mode');

	const lightContrast = contrastRatio(lightTokens.get(fgMatch[1]), lightTokens.get(bgMatch[1]));
	const darkContrast = contrastRatio(darkTokens.get(fgMatch[1]), darkTokens.get(bgMatch[1]));

	assert.ok(lightContrast >= 4.5, `light-mode badge contrast ${lightContrast.toFixed(2)}:1 must be >= 4.5:1`);
	assert.ok(darkContrast >= 4.5, `dark-mode badge contrast ${darkContrast.toFixed(2)}:1 must be >= 4.5:1`);
});

/** An Inbox with one territory reminder of `kind`, and GET me for a linked administrator. */
function territoryAlertAnswers(kind, { personalTerritories = false, servant = false } = {}) {
	const item = {
		...inboxFixture.items[1],
		id: 'notif-territory-1',
		kind,
		category: 'territory',
		title: 'Territory card overdue',
		body: 'Territory 10 (Oak Ridge) was assigned on 2030-01-05 and reached its 120-day due date (2030-05-05). Please return it when finished.',
		occurrenceDate: '2030-05-05',
		readAt: null,
	};
	const inbox = { ...inboxFixture, items: [item], unreadCount: 1 };
	return (route) => {
		if (route === 'inbox' || route === `inbox/${item.id}/read`) return json(inbox);
		if (route === 'me') {
			return json({
				deviceId,
				mode: 'admin',
				scopes: SCOPES,
				participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
				wpRole: 'clm_coordinator',
				wpRoleLabel: null,
				isAdministrator: false,
				...(personalTerritories ? { personalTerritories: true } : {}),
			});
		}
		if (route === 'territory-servant' && servant) return json(servantFixture.servant);
		return undefined;
	};
}

const dialogOf = (shell) => shell.doc.querySelector('.clm-ops-dialog-overlay');
const buttonIn = (root, text) => [...root.querySelectorAll('button')].find((button) => button.textContent === text);

test('a reminder about the administrator\'s own territory card opens My territory cards, where it can be returned', async (t) => {
	const stock = territoryAlertAnswers('territory_overdue', { personalTerritories: true });
	const writes = [];
	let returned = false;
	const shell = await mountInboxShell(t, {
		answer: (route, method, body) => {
			if (route === 'my-territories') return json(returned ? { ...personalFixture.list, cards: [] } : personalFixture.list);
			if (route === 'my-territories/terr-1') return json(personalFixture.card);
			if (route === 'my-territories/terr-1/return' && method === 'POST') {
				writes.push(body);
				returned = true;
				return json(personalFixture.returned);
			}
			return stock(route);
		},
	});
	await waitFor(() => shell.badge.textContent === '1', 'the inbox badge');
	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 1, 'the reminder');
	shell.rows()[0].click();
	await waitFor(() => dialogOf(shell)?.textContent.includes('Territory 10 \u00B7 Oak Ridge'), 'the own cards');
	const dialog = dialogOf(shell);
	assert.equal(dialog.querySelector('h2').textContent, 'My territory cards');
	assert.match(dialog.textContent, /Due soon \u00B7 due 5 May 2030/);
	assert.match(dialog.textContent, /Your request for a personal territory is waiting for an answer\./);

	// Step 1: Open card, then click Return card to reveal the date picker and Confirm return.
	buttonIn(dialog, 'Open card').click();
	await waitFor(() => buttonIn(dialog, 'Return card') !== undefined, 'the card detail view');
	buttonIn(dialog, 'Return card').click();
	assert.deepEqual(writes, [], 'Return card never submits on the first click');
	const date = dialog.querySelector('input[type="date"]');
	assert.deepEqual([date.value, date.min, date.max, date.required], ['2030-04-10', '2030-01-05', '2030-04-10', true]);
	assert.ok(buttonIn(dialog, 'Cancel'), 'two-step return provides a Cancel action');
	buttonIn(dialog, 'Confirm return').click();
	await waitFor(() => dialog.textContent.includes('You do not have any personal territory cards checked out right now.'), 'the list after the return');
	assert.deepEqual(writes, [personalFixture.returnRequestBody]);
	assert.ok(shell.messages.some((entry) => entry.text === 'Territory 10 returned. Thank you.'));
	// The same page is under More -> For you for any other day.
	buttonIn(dialog, 'Close').click();
	shell.doc.querySelector('[data-clm-admin-view="slot:more"]').click();
	assert.ok(shell.content.querySelector('[data-clm-more-target="my-territories"]'));
});

test('a card already returned elsewhere is taken off My territory cards, with the reason', async (t) => {
	const stock = territoryAlertAnswers('territory_due_soon', { personalTerritories: true });
	let refused = false;
	const shell = await mountInboxShell(t, {
		answer: (route, method) => {
			if (route === 'my-territories') return json(refused ? { ...personalFixture.list, cards: [] } : personalFixture.list);
			if (route === 'my-territories/terr-1') return json(personalFixture.card);
			if (route === 'my-territories/terr-1/return' && method === 'POST') {
				refused = true;
				return json({ code: 'clm_not_found', message: 'Territory card not found.' }, 404);
			}
			return stock(route);
		},
	});
	shell.doc.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => shell.content.querySelector('[data-clm-more-target="my-territories"]') !== null, 'the More row');
	shell.content.querySelector('[data-clm-more-target="my-territories"]').click();
	await waitFor(() => dialogOf(shell)?.querySelector('[data-clm-own-territory="terr-1"]'), 'the own card');
	buttonIn(dialogOf(shell), 'Open card').click();
	await waitFor(() => buttonIn(dialogOf(shell), 'Return card') !== undefined, 'the card detail view');
	buttonIn(dialogOf(shell), 'Return card').click();
	buttonIn(dialogOf(shell), 'Confirm return').click();
	await waitFor(() => dialogOf(shell).textContent.includes('This card is no longer checked out to you. The list was refreshed.'), 'the reason');
	assert.equal(dialogOf(shell).querySelector('[data-clm-own-territory]'), null);
});

test('a territory reminder opens the Territory tab for a territory servant, and no page of their own for anyone else', async (t) => {
	const servant = await mountInboxShell(t, { answer: territoryAlertAnswers('territory_holder_left', { servant: true }) });
	await waitFor(() => servant.badge.textContent === '1', 'the inbox badge');
	servant.inboxButton.click();
	await waitFor(() => servant.rows().length === 1, 'the reminder');
	servant.rows()[0].click();
	await waitFor(() => servant.content.textContent.includes('All territory cards'), 'the territory servant\'s list');
	assert.equal(dialogOf(servant), null);
});

test('without cards of their own, a territory reminder opens the Overview and no dialog', async (t) => {
	const shell = await mountInboxShell(t, { answer: territoryAlertAnswers('territory_overdue') });
	await waitFor(() => shell.badge.textContent === '1', 'the inbox badge');
	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 1, 'the reminder');
	shell.rows()[0].click();
	await waitFor(() => shell.rows().length === 0, 'the Overview');
	await shell.settled();
	assert.equal(dialogOf(shell), null);
	assert.equal(shell.content.querySelector('[data-clm-overview-own-territories]'), null);
	assert.equal(shell.requests.some((request) => request.route.startsWith('my-territories')), false);
});

const SCHEDULER_SCOPES = [...SCOPES, 'schedule:candidates', 'schedule:swap', 'service-schedule:candidates', 'service-schedule:swap'];

/** An Inbox with the notices the people who answer requests get; `gone` answers opening one with 404. */
function requestAnswers({ servant = false, gone = false } = {}) {
	let inbox = { ...inboxFixture, items: requestNotices.items, unreadCount: requestNotices.unreadCount };
	return (route, method) => {
		if (route === 'inbox') return json(inbox);
		if (route.startsWith('inbox/') && method === 'POST') {
			if (gone) {
				inbox = { ...inbox, items: [], unreadCount: 0, version: 'e'.repeat(32) };
				return json({ code: 'clm_not_found', message: 'Notification not found.' }, 404);
			}
			return undefined;
		}
		if (route === 'assignment-notices') return json(publisherRequestsFixture.requests);
		if (route === 'territory-servant' && servant) return json(servantFixture.servant);
		return undefined;
	};
}

test('a notice about a publisher\'s request opens Requests, read again, on a device that answers them', async (t) => {
	const shell = await mountInboxShell(t, { answer: requestAnswers(), scopes: SCHEDULER_SCOPES });
	await waitFor(() => shell.badge.textContent === '2', 'the inbox badge');
	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 2, 'both notices');
	assert.match(shell.rows()[0].textContent, /Midweek meeting.*A publisher can\u2019t do a part.*Ada Example can\u2019t do Bible Reading \(Student\) on Thu 24 Jan 2030\./s);
	shell.rows()[0].click();
	await waitFor(() => shell.title.textContent === 'Requests' && shell.content.textContent.includes('Night shift'), 'the Requests list');
	const marked = () => shell.requests.filter((request) => request.method === 'POST' && request.route === `inbox/${requestNotices.items[0].id}/read`).length;
	await waitFor(() => marked() > 0, 'the notice marked as read');
	await shell.settled();
	assert.equal(shell.requests.filter((request) => request.method === 'GET' && request.route === 'assignment-notices').length, 1);
	assert.equal(marked(), 1);
});

test('a notice about a territory request opens Card requests at the top of Territory for whoever answers them', async (t) => {
	const shell = await mountInboxShell(t, { answer: requestAnswers({ servant: true }) });
	await waitFor(() => shell.badge.textContent === '2', 'the inbox badge');
	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 2, 'both notices');
	const loads = () => shell.requests.filter((request) => request.route === 'territory-servant').length;
	const before = loads();
	shell.rows()[1].click();
	await waitFor(() => shell.content.textContent.includes('Need a card for Saturday'), 'the card requests');
	assert.equal(loads(), before + 1, 'the list is read again, as the request came after the last read');
	const headings = [...shell.content.querySelectorAll('h2, h3')].map((heading) => heading.textContent);
	assert.equal(headings[1], 'Card requests', headings.join(' | '));
	assert.equal(dialogOf(shell), null);
});

test('after Mark handled, or a refusal that the notice is gone, the Inbox badge follows', async (t) => {
	for (const status of [200, 409]) {
		await t.test(status === 200 ? 'handled here' : 'handled meanwhile', async (t) => {
			let inbox = { ...inboxFixture, items: requestNotices.items, unreadCount: requestNotices.unreadCount };
			const answers = requestAnswers();
			const shell = await mountInboxShell(t, {
				scopes: SCHEDULER_SCOPES,
				answer: (route, method) => {
					if (route === 'inbox') return json(inbox);
					if (/^assignment-notices\/[^/]+\/handled$/.test(route) && method === 'POST') {
						// WordPress deletes the notices about it that nobody has read, his own too.
						inbox = { ...inbox, items: inbox.items.slice(1), unreadCount: 1, version: 'e'.repeat(32) };
						return status === 200
							? json({ ...publisherRequestsFixture.requests, publisherNotices: [] })
							: json({ code: 'clm_notice_handled', message: 'This notice was already handled.' }, 409);
					}
					return answers(route, method);
				},
			});
			await waitFor(() => shell.badge.textContent === '2', 'the inbox badge');
			// Straight to Requests, without opening the Inbox.
			shell.nav('More').click();
			const requestsRow = () => [...shell.content.querySelectorAll('button')].find((button) => button.textContent.startsWith('Requests'));
			await waitFor(() => requestsRow() !== undefined, 'More');
			requestsRow().click();
			const handle = () => buttonIn(shell.content, 'Mark handled');
			await waitFor(() => handle() !== undefined && !handle().disabled, 'the Requests list');
			const reads = shell.inboxReads().length;
			handle().click();
			await waitFor(() => shell.badge.textContent === '1', 'the badge to follow');
			assert.equal(shell.inboxButton.getAttribute('aria-label'), 'Inbox, 1 unread update');
			await shell.settled();
			assert.equal(shell.inboxReads().length, reads + 1);
		});
	}
});

test('declining a card request takes its notice off the Inbox badge', async (t) => {
	let inbox = { ...inboxFixture, items: requestNotices.items, unreadCount: requestNotices.unreadCount };
	const answers = requestAnswers({ servant: true });
	const shell = await mountInboxShell(t, {
		answer: (route, method) => {
			// Also what marking it read answers: this Inbox keeps counting both.
			if (route.startsWith('inbox')) return json(inbox);
			if (route === 'territory-servant/requests/req-1/decline' && method === 'POST') {
				inbox = { ...inbox, items: inbox.items.slice(0, 1), unreadCount: 1, version: 'e'.repeat(32) };
				return json(servantFixture.declineResponse);
			}
			return answers(route, method);
		},
	});
	await waitFor(() => shell.badge.textContent === '2', 'the inbox badge');
	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 2, 'both notices');
	shell.rows()[1].click();
	await waitFor(() => buttonIn(shell.content, 'Decline') !== undefined && !buttonIn(shell.content, 'Decline').disabled, 'the card requests');
	assert.equal(shell.badge.textContent, '2');
	buttonIn(shell.content, 'Decline').click();
	await waitFor(() => dialogOf(shell) !== null, 'the question');
	buttonIn(dialogOf(shell), 'Decline request').click();
	await waitFor(() => shell.badge.textContent === '1', 'the badge to follow');
});

for (const [kind, what] of [['notice_proposal', 'a notice waits for approval'], ['notice_approved', 'the own notice was approved'], ['notice_declined', 'the own notice was not approved']]) {
	test(`an update that ${what} opens the Notice board, read again`, async (t) => {
		const item = { ...requestNotices.items[0], kind, category: 'notice_board' };
		const inbox = { ...inboxFixture, items: [item], unreadCount: 1 };
		const shell = await mountInboxShell(t, {
			answer: (route) => {
				if (route.startsWith('inbox')) return json(inbox);
				if (route === 'messages') return json({ messages: [], canSend: false, version: 'a'.repeat(64) });
				return undefined;
			},
		});
		await waitFor(() => shell.badge.textContent === '1', 'the inbox badge');
		const reads = () => shell.requests.filter((request) => request.method === 'GET' && request.route === 'messages').length;
		// Only while it is on the page: with the Inbox open, the Overview no longer asks for them.
		await waitFor(() => reads() === 1, 'the Overview\'s own look at the notices');
		shell.inboxButton.click();
		await waitFor(() => shell.rows().length === 1, 'the update');
		assert.equal(shell.rows()[0].querySelector('.clm-inbox-category').textContent, 'Notice board');
		const before = reads();
		shell.rows()[0].click();
		await waitFor(() => shell.title.textContent === 'Notice board' && shell.content.textContent.includes('No notices are showing.'), 'the Notice board');
		assert.equal(reads(), before + 1);
		await shell.settled();
		assert.equal(shell.requests.filter((request) => request.method === 'POST' && request.route === `inbox/${item.id}/read`).length, 1);
	});
}

test('approving a notice takes the update that it waits off the Inbox badge', async (t) => {
	const { approver } = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-notice-proposals-v1.json', import.meta.url), 'utf8'));
	const item = { ...requestNotices.items[0], kind: 'notice_proposal', category: 'notice_board' };
	let inbox = { ...inboxFixture, items: [item], unreadCount: 1 };
	const shell = await mountInboxShell(t, {
		answer: (route, method) => {
			if (route === 'inbox') return json(inbox);
			if (route === 'messages') return json({ messages: [], canSend: true, canApprove: true, version: 'a'.repeat(64) });
			if (route === 'messages/proposals') return json(approver);
			if (route === `messages/proposals/${approver.waiting[0].id}/approve` && method === 'POST') {
				inbox = { ...inbox, items: [], unreadCount: 0, version: 'e'.repeat(32) };
				return json({ ...approver, waiting: approver.waiting.slice(1) });
			}
			return undefined;
		},
	});
	await waitFor(() => shell.badge.textContent === '1', 'the inbox badge');
	// Straight to the Notice board, without opening the Inbox.
	shell.nav('More').click();
	shell.content.querySelector('[data-clm-more-target="messages"]').click();
	await waitFor(() => buttonIn(shell.content, 'Approve') !== undefined, 'what waits');
	buttonIn(shell.content, 'Approve').click();
	buttonIn(dialogOf(shell), 'Approve').click();
	await waitFor(() => shell.badge.hidden === true, 'the badge to go');
	await shell.settled();
});

test('on a device that cannot answer a request its notice opens the Overview, and one answered meanwhile leaves the Inbox', async (t) => {
	// A linked account that schedules nothing and is no territory servant.
	const shell = await mountInboxShell(t, { answer: requestAnswers({ gone: true }) });
	await waitFor(() => shell.badge.textContent === '2', 'the inbox badge');
	for (const index of [0, 1]) {
		shell.inboxButton.click();
		await waitFor(() => shell.rows().length === (index === 0 ? 2 : 0), 'the inbox');
		if (index === 1) break;
		shell.rows()[index].click();
		await waitFor(() => shell.rows().length === 0, 'the Overview');
		assert.notEqual(shell.title.textContent, 'Inbox');
		assert.equal(dialogOf(shell), null);
		// WordPress no longer has it: the Inbox is read again and the badge goes.
		await waitFor(() => shell.badge.hidden === true, 'the badge to go');
	}
});

test('a kind of update this app does not know still shows, and opens the Overview', async (t) => {
	const item = { ...requestNotices.items[1], kind: 'hall_request', category: 'hall' };
	const shell = await mountInboxShell(t, {
		answer: (route) => (route === 'inbox' ? json({ ...inboxFixture, items: [item], unreadCount: 1 }) : undefined),
	});
	await waitFor(() => shell.badge.textContent === '1', 'the inbox badge');
	shell.inboxButton.click();
	await waitFor(() => shell.rows().length === 1, 'the unknown update');
	assert.equal(shell.rows()[0].querySelector('.clm-inbox-category').textContent, 'Update');
	shell.rows()[0].click();
	await waitFor(() => shell.rows().length === 0, 'the Overview');
	assert.equal(dialogOf(shell), null);
});
