// Node-native tests for Milestone 1 admin navigation grouping, People switcher,
// More menu + Back flow, Settings tab, Text size switcher, and unified Directory.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const origin = 'https://example.test';
const deviceId = 'admin-nav-device';
// The Families section's answers, shared with the plugin's PHPUnit tests and the Android app.
const familiesFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-families-v1.json', import.meta.url), 'utf8'));

async function loadModules(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-web-nav-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const ops = await import(pathToFileURL(join(directory, 'admin-ops')).href);
	return { admin, ops };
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

const FULL_SCOPES = [
	'schedule:read',
	'assignments:self',
	'public-talks:candidates',
	'public-talks:swap',
	'field-service:read',
	'attendance:read',
	'attendance:write',
	'territories:cards:read',
	'participants:read',
	'participants:write',
	'emergency:read',
];

/**
 * Mount the shell. `routes` answers a request by its route instead of the stock answer;
 * `disconnect` stands in for the page's own disconnect().
 */
async function mountFullAdminShell(t, { scopes = FULL_SCOPES, routes = {}, disconnect = async () => {}, wpRole = 'clm_coordinator' } = {}) {
	const { admin, ops } = await loadModules(t);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<header class="clm-app-header"><h1>My assignments</h1></header>
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" class="clm-topbar-back" type="button" hidden>More</button>
				<div class="clm-topbar-heading">
					<h1 id="clm-admin-title" class="clm-topbar-title">Congregation Assistant</h1>
					<p id="clm-admin-status" class="clm-topbar-sub"></p>
				</div>
				<button id="clm-admin-refresh" class="clm-topbar-refresh" type="button">Refresh section</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden>
				<button id="clm-admin-disconnect" type="button">Disconnect this device</button>
			</section>
			<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });

	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	dom.window.scrollTo = () => {};
	let currentTextScale = 'default';
	const scaleChanges = [];
	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		CustomEvent: dom.window.CustomEvent,
		navigator: {},
		fetch: async (url) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (Object.hasOwn(routes, route)) return routes[route]();
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
					wpRole,
					wpRoleLabel: null,
					isAdministrator: false,
				});
			}
			if (route === 'territory-servant') return json({ isTerritoryServant: false });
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
			if (route === 'participants') {
				return json({
					groups: [{ id: 1, label: 'Group 1' }],
					participants: [{ id: 'p-1', groupId: 1, firstName: 'Jordan', lastName: 'Overseer', displayName: 'Jordan Overseer', gender: 'M' }],
				});
			}
			if (route === 'emergency-families') {
				return json({ families: [] });
			}
			if (route === 'families') return json(familiesFixture.families);
			if (route === 'messages') {
				return json({ messages: [], canSend: true, version: 'v1' });
			}
			throw new Error(`Unexpected request: ${route}`);
		},
	};
	// Reads in the background may outlive the test. So the page is taken down first, as on a
	// disconnect, and its last requests end, before the document goes.
	let shell = null;
	let underWay = 0;
	const answerRequest = globals.fetch;
	globals.fetch = async (...request) => {
		underWay += 1;
		try {
			return await answerRequest(...request);
		} finally {
			underWay -= 1;
		}
	};
	const previous = new Map();
	for (const [key, value] of Object.entries(globals)) {
		previous.set(key, Object.getOwnPropertyDescriptor(globalThis, key));
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	t.after(async () => {
		shell?.unmount();
		// Not for ever: a test that failed may have left a request without an answer, and then it
		// must fail and not hang the run.
		const waited = Date.now();
		for (let quiet = 0; quiet < 3 && Date.now() - waited < 2_000; quiet = underWay === 0 ? quiet + 1 : 0) {
			await new Promise((resolve) => setTimeout(resolve, 5));
		}
		for (const [key, descriptor] of previous.entries()) {
			if (descriptor) Object.defineProperty(globalThis, key, descriptor);
			else delete globalThis[key];
		}
		dom.window.close();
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
	const root = dom.window.document.querySelector('.clm-participant-shell');
	shell = await admin.mountAdminShell({
		root,
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.214',
		helpers: {
			showMessage: () => {},
			getTextScale: () => currentTextScale,
			setTextScale: (scale) => {
				currentTextScale = scale;
				scaleChanges.push(scale);
				dom.window.document.documentElement.setAttribute('data-text-scale', scale);
				return scale;
			},
		},
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect,
	});

	const doc = dom.window.document;
	const visibleH1s = () => [...doc.querySelectorAll('h1')].filter((heading) => !heading.closest('[hidden]'));
	return {
		admin,
		ops,
		doc,
		root,
		appHeader: doc.querySelector('.clm-app-header'),
		nav: doc.querySelector('#clm-admin-nav'),
		title: doc.querySelector('#clm-admin-title'),
		visibleH1s,
		back: doc.querySelector('#clm-admin-back'),
		panel: doc.querySelector('#clm-admin-panel'),
		disconnectButton: doc.querySelector('#clm-admin-disconnect'),
		content: doc.querySelector('#clm-admin-content'),
		settingsActions: doc.querySelector('#clm-admin-settings-actions'),
		scaleChanges,
		navLabels: () => [...doc.querySelectorAll('#clm-admin-nav button')].map((b) => b.textContent),
		clickNav: (label) => [...doc.querySelectorAll('#clm-admin-nav button')].find((b) => b.textContent === label).click(),
	};
}

test('opsSectionsForScopes merges redundant roster into directory while keeping legacy roster renderer', async (t) => {
	const { ops } = await loadModules(t);
	const sections = ops.opsSectionsForScopes(FULL_SCOPES);
	assert.ok(sections.includes('directory'));
	assert.ok(!sections.includes('roster'));

	const dom = new JSDOM('<!doctype html><div id="host"></div>');
	t.after(() => dom.window.close());
	const previousDoc = Object.getOwnPropertyDescriptor(globalThis, 'document');
	Object.defineProperty(globalThis, 'document', { value: dom.window.document, configurable: true, writable: true });
	t.after(() => {
		if (previousDoc) Object.defineProperty(globalThis, 'document', previousDoc);
		else delete globalThis.document;
	});
	const host = dom.window.document.querySelector('#host');
	await ops.renderOpsSection('roster', host, {
		scopes: ['participants:read'],
		profile: {},
		request: async () => ({ groups: [], participants: [] }),
		helpers: {},
	});
	assert.ok(host.textContent.includes('Publisher roster'));
});

test('Families is a section only for the Coordinator and the Secretary, in both copies of the list', async (t) => {
	const { admin, ops } = await loadModules(t);
	for (const wpRole of ['clm_coordinator', 'clm_secretary', 'clm_service_overseer', 'clm_group_overseer', null]) {
		const manages = wpRole === 'clm_coordinator' || wpRole === 'clm_secretary';
		for (const sections of [admin.opsSectionsForScopes(FULL_SCOPES, { wpRole }), ops.opsSectionsForScopes(FULL_SCOPES, { wpRole })]) {
			assert.deepEqual(
				sections,
				['field-service', 'directory', ...(manages ? ['families'] : []), 'emergency', 'attendance', 'talk-details'],
				String(wpRole)
			);
		}
		// Without the scope there is nothing to manage.
		assert.deepEqual(admin.opsSectionsForScopes(['participants:read'], { wpRole }), ['directory']);
		assert.deepEqual(ops.opsSectionsForScopes(['participants:read'], { wpRole }), ['directory']);
	}
	assert.ok(!admin.opsSectionsForScopes(FULL_SCOPES).includes('families'), 'nor before GET me has answered');
	assert.ok(!ops.opsSectionsForScopes(FULL_SCOPES).includes('families'));
});

test('the bar has at most five slots, More always last with every section that has no slot', async (t) => {
	const { admin } = await loadModules(t);
	const labels = (tabs) => admin.groupedAdminNavSlots(tabs).map((slot) => slot.label);
	assert.deepEqual(admin.groupedAdminNavSlots([]), []);
	assert.deepEqual(labels(admin.tabsForScopes(['schedule:read'])), ['Overview', 'Schedule', 'More']);

	const full = admin.tabsForScopes(FULL_SCOPES, ['field-service', 'directory', 'families', 'emergency', 'attendance', 'talk-details']);
	const slots = admin.groupedAdminNavSlots(full);
	assert.deepEqual(slots.map((slot) => slot.label), ['Overview', 'Schedule', 'Maps', 'People', 'More']);
	assert.deepEqual(slots[3].tabs.map((tab) => tab.id), ['ops:directory', 'ops:families', 'ops:emergency']);
	assert.ok(slots[4].tabs.some((tab) => tab.id === 'settings'));

	// Service has a slot only where that makes no more than five; else it is a row in More.
	assert.ok(slots[4].tabs.some((tab) => tab.id === 'ops:field-service'));
	const overseer = admin.tabsForScopes(['schedule:read', 'field-service:read', 'field-service:write'], ['field-service']);
	assert.deepEqual(labels(overseer), ['Overview', 'Schedule', 'Service', 'More']);
	const withDirectory = admin.tabsForScopes(['schedule:read', 'field-service:read', 'participants:read'], ['field-service', 'directory']);
	assert.deepEqual(labels(withDirectory), ['Overview', 'Schedule', 'Service', 'Directory', 'More']);

	// Whatever sections an account has: one place for each of them, and no empty slot.
	const servant = { territoryServant: true, publisherRequests: true, fieldServiceMeetings: true, shepherding: true, specialEvents: true, connectPhones: true };
	for (const scopes of [['schedule:read'], ['assignments:self'], ['session:self', 'field-service:read'], FULL_SCOPES]) {
		for (const sections of [[], ['field-service'], ['directory'], ['field-service', 'directory', 'families', 'emergency', 'attendance', 'talk-details']]) {
			for (const options of [{}, servant]) {
				const tabs = admin.tabsForScopes(scopes, sections, options);
				const bar = admin.groupedAdminNavSlots(tabs);
				assert.ok(bar.length <= 5, `${scopes} ${sections}`);
				assert.equal(bar.at(-1).id, 'slot:more');
				assert.ok(bar.slice(0, -1).every((slot) => slot.tabs.length > 0));
				assert.deepEqual(bar.flatMap((slot) => slot.tabs.map((tab) => tab.id)).sort(), tabs.map((tab) => tab.id).sort());
			}
		}
	}
});

test('full admin shell navigates People switcher, More drawer + Back, and Settings text size', async (t) => {
	const shell = await mountFullAdminShell(t);
	assert.ok(shell.root.classList.contains('clm-app-shell--connected'));
	assert.equal(shell.appHeader.hidden, true);
	assert.equal(shell.title.tagName, 'H1');
	assert.deepEqual(shell.visibleH1s(), [shell.title]);
	assert.deepEqual(shell.navLabels(), ['Overview', 'Schedule', 'Maps', 'People', 'More']);
	assert.equal(shell.title.textContent, 'Overview');
	assert.equal(shell.back.hidden, true);
	assert.equal(shell.settingsActions.hidden, true);

	// People slot opens Directory with the Directory | Families | Emergency switcher.
	shell.clickNav('People');
	await waitFor(() => shell.content.textContent.includes('Jordan Overseer'), 'Directory load');
	assert.equal(shell.title.textContent, 'Directory');
	// Each Edit button names its publisher for VoiceOver.
	const edit = [...shell.content.querySelectorAll('button')].find((b) => b.textContent === 'Edit');
	assert.equal(edit.getAttribute('aria-label'), 'Edit Jordan Overseer');
	const switcher = () => shell.content.querySelector('.clm-people-switcher');
	const switchTo = (label) => [...switcher().querySelectorAll('button')].find((b) => b.textContent === label).click();
	assert.deepEqual([...switcher().querySelectorAll('button')].map((b) => b.textContent), ['Directory', 'Families', 'Emergency']);
	// Three words fit a small phone and large text only when each is as wide as it needs (see the stylesheet).
	assert.ok(switcher().classList.contains('clm-ops-segmented--fit'));

	// Families has the switcher too, so there is a way back out of it.
	switchTo('Families');
	await waitFor(() => shell.title.textContent === 'Families' && shell.content.textContent.includes('Example family') && !shell.nav.querySelector('button').disabled, 'Families switch');
	assert.deepEqual(
		[...switcher().querySelectorAll('button')].map((b) => [b.textContent, b.getAttribute('aria-pressed')]),
		[['Directory', 'false'], ['Families', 'true'], ['Emergency', 'false']]
	);
	switchTo('Directory');
	await waitFor(() => shell.title.textContent === 'Directory' && shell.content.textContent.includes('Jordan Overseer') && !shell.nav.querySelector('button').disabled, 'back to Directory');
	switchTo('Families');
	await waitFor(() => shell.title.textContent === 'Families' && shell.content.textContent.includes('Example family') && !shell.nav.querySelector('button').disabled, 'Families again');
	// And a button to Emergency, and one back.
	[...shell.content.querySelectorAll('button')].find((b) => b.textContent === 'Open Emergency').click();
	await waitFor(() => shell.title.textContent === 'Emergency' && shell.content.textContent.includes('Emergency info') && !shell.nav.querySelector('button').disabled, 'Emergency from Families');
	assert.equal(shell.doc.activeElement, shell.title);
	[...shell.content.querySelectorAll('button')].find((b) => b.textContent === 'Open Families').click();
	await waitFor(() => shell.title.textContent === 'Families' && shell.content.textContent.includes('Example family') && !shell.nav.querySelector('button').disabled, 'Families from Emergency');
	assert.equal(shell.doc.activeElement, shell.title);
	switchTo('Emergency');
	await waitFor(
		() => shell.title.textContent === 'Emergency' && shell.content.textContent.includes('Emergency') && !shell.nav.querySelector('button').disabled,
		'Emergency switch'
	);

	// More slot opens the drawer, then opening Messages shows Back -> More.
	shell.clickNav('More');
	assert.equal(shell.title.textContent, 'More');
	assert.equal(shell.back.hidden, true);
	const moreTargets = [...shell.content.querySelectorAll('.clm-more-item')].map((b) => b.dataset.clmMoreTarget);
	assert.ok(moreTargets.includes('messages'));
	assert.ok(moreTargets.includes('settings'));

	shell.content.querySelector('[data-clm-more-target="messages"]').click();
	await waitFor(
		() => shell.title.textContent === 'Notice board' && shell.content.textContent.includes('No notices are showing') && !shell.back.disabled,
		'Messages from More'
	);
	assert.equal(shell.back.hidden, false);
	shell.back.click();
	assert.equal(shell.title.textContent, 'More');
	assert.equal(shell.back.hidden, true);

	// Settings from More shows role, app version, text size switcher, and Disconnect.
	shell.content.querySelector('[data-clm-more-target="settings"]').click();
	assert.equal(shell.title.textContent, 'Settings');
	assert.equal(shell.settingsActions.hidden, false);
	assert.ok(shell.content.textContent.includes('Signed in as Coordinator.'));
	assert.ok(shell.content.textContent.includes('App version 0.1.214'));
	const largeButton = shell.content.querySelector('[data-clm-text-scale="large"]');
	largeButton.focus();
	largeButton.click();
	assert.deepEqual(shell.scaleChanges, ['large']);
	assert.equal(shell.doc.documentElement.getAttribute('data-text-scale'), 'large');
	// The choice is marked in place: the tapped button stays on the page and keeps the focus.
	assert.equal(shell.content.querySelector('[data-clm-text-scale="large"]'), largeButton);
	assert.equal(shell.doc.activeElement, largeButton);
	assert.deepEqual(
		[...shell.content.querySelectorAll('[data-clm-text-scale]')].map((b) => [b.dataset.clmTextScale, b.getAttribute('aria-pressed')]),
		[['small', 'false'], ['default', 'false'], ['large', 'true'], ['extra_large', 'false']]
	);
});

const MORE_ICON = 'M5 12h.01M12 12h.01M19 12h.01';
const iconOf = (button) => button.querySelector('svg path')?.getAttribute('d') ?? null;

test('with few sections, each has an icon of its own in the bar', async (t) => {
	const shell = await mountFullAdminShell(t, {
		scopes: ['schedule:read', 'participants:read'],
		wpRole: 'clm_group_overseer',
		routes: { schedule: () => json({ code: 'internal_error', message: 'The schedule is resting.' }, 503) },
	});
	assert.deepEqual(shell.navLabels(), ['Overview', 'Schedule', 'Directory', 'More']);
	const icons = [...shell.nav.querySelectorAll('button')].map(iconOf);
	assert.equal(icons.pop(), MORE_ICON);
	assert.ok(icons.every((icon) => icon !== null && icon !== MORE_ICON), 'no section borrows the More dots');
	assert.equal(new Set(icons).size, icons.length);
});

test('with many sections, the bar and the More list give each its own icon', async (t) => {
	const shell = await mountFullAdminShell(t);
	const bar = [...shell.nav.querySelectorAll('button')];
	assert.equal(iconOf(bar.at(-1)), MORE_ICON);
	assert.equal(new Set(bar.map(iconOf)).size, bar.length);
	shell.clickNav('More');
	const listed = [...shell.content.querySelectorAll('.clm-more-item')];
	assert.ok(listed.length > 0);
	const listIcons = listed.map(iconOf);
	assert.ok(listIcons.every((icon) => icon !== null && icon !== MORE_ICON));
	assert.equal(new Set(listIcons).size, listIcons.length);
});

test('the People switcher waits for its section to load before it takes a tap', async (t) => {
	let answerDirectory = () => {};
	const requested = [];
	const directory = () => json({
		groups: [{ id: 1, label: 'Group 1' }],
		participants: [{ id: 'p-1', groupId: 1, firstName: 'Jordan', lastName: 'Overseer', displayName: 'Jordan Overseer', gender: 'M' }],
	});
	const shell = await mountFullAdminShell(t, {
		routes: {
			participants: () => {
				requested.push('participants');
				return new Promise((resolve) => {
					answerDirectory = () => resolve(directory());
				});
			},
			'emergency-families': () => {
				requested.push('emergency-families');
				return json({ families: [] });
			},
		},
	});
	shell.clickNav('People');
	await waitFor(() => shell.content.querySelector('.clm-people-switcher') !== null && requested.length === 1, 'the switcher');
	const buttons = () => [...shell.content.querySelectorAll('.clm-people-switcher button')];
	assert.deepEqual(buttons().map((b) => b.disabled), [true, true, true]);
	// A tap now does nothing: no second section starts loading over the first.
	for (const button of buttons()) button.click();
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.deepEqual(requested, ['participants']);
	assert.equal(shell.title.textContent, 'Directory');

	answerDirectory();
	await waitFor(() => shell.content.textContent.includes('Jordan Overseer') && buttons().every((b) => !b.disabled), 'Directory load');
	buttons().find((b) => b.textContent === 'Emergency').click();
	await waitFor(() => shell.title.textContent === 'Emergency' && requested.includes('emergency-families'), 'Emergency switch');
});

test('"Add family" stays off after loading while no group is known, and comes on once one is', async (t) => {
	let answer = () => json({ code: 'internal_error', message: 'The families are resting.' }, 500);
	const shell = await mountFullAdminShell(t, { routes: { families: () => answer() } });
	const button = (text) => [...shell.content.querySelectorAll('button')].find((b) => b.textContent === text);
	// The switcher takes a tap again only when the shell has turned the page's buttons on.
	const loaded = async (text) => {
		await waitFor(() => shell.content.textContent.includes(text) && button('Families')?.disabled === false, text);
	};
	const refresh = () => shell.doc.querySelector('#clm-admin-refresh').click();
	shell.clickNav('People');
	await loaded('Jordan Overseer');
	button('Families').click();
	await loaded('Families unavailable. Refresh to try again.');
	assert.equal(button('Add family').disabled, true, 'the families could not be read');

	answer = () => json({ groups: [], families: [] });
	refresh();
	await loaded('No families yet.');
	assert.equal(button('Add family').disabled, true, 'there is no group');
	button('Add family').click();
	assert.equal(shell.doc.querySelector('[role="dialog"]'), null);

	answer = () => json(familiesFixture.families);
	refresh();
	await loaded('Example family');
	assert.equal(button('Add family').disabled, false);
});

test('an account that only reads emergency contacts has no Families in the People switcher', async (t) => {
	const shell = await mountFullAdminShell(t, { wpRole: 'clm_group_overseer' });
	shell.clickNav('People');
	await waitFor(() => shell.content.textContent.includes('Jordan Overseer'), 'Directory load');
	const labels = () => [...shell.content.querySelectorAll('.clm-people-switcher button')].map((b) => b.textContent);
	assert.deepEqual(labels(), ['Directory', 'Emergency']);
	[...shell.content.querySelectorAll('.clm-people-switcher button')][1].click();
	await waitFor(() => shell.title.textContent === 'Emergency' && shell.content.textContent.includes('Emergency info') && !shell.nav.querySelector('button').disabled, 'Emergency switch');
	assert.ok(![...shell.content.querySelectorAll('button')].some((b) => b.textContent === 'Open Families'));
});

test('cancelling Disconnect keeps the administrator sections; disconnecting takes them away', async (t) => {
	let gone = false;
	let asked = 0;
	const shell = await mountFullAdminShell(t, {
		disconnect: async () => {
			asked += 1;
			return gone;
		},
	});
	shell.clickNav('More');
	shell.content.querySelector('[data-clm-more-target="settings"]').click();
	assert.equal(shell.settingsActions.hidden, false);

	// The person answers Cancel, so the page's disconnect() says the connection stays.
	shell.disconnectButton.click();
	await waitFor(() => asked === 1 && !shell.disconnectButton.disabled, 'the cancelled disconnect');
	assert.equal(shell.panel.hidden, false);
	assert.ok(shell.root.classList.contains('clm-app-shell--connected'));
	assert.equal(shell.appHeader.hidden, true);
	assert.deepEqual(shell.visibleH1s(), [shell.title]);
	assert.deepEqual(shell.navLabels(), ['Overview', 'Schedule', 'Maps', 'People', 'More']);
	assert.equal(shell.title.textContent, 'Settings');
	assert.equal(shell.settingsActions.hidden, false);
	assert.ok(shell.content.textContent.includes('Signed in as Coordinator.'));
	// And the sections still work.
	shell.clickNav('More');
	assert.equal(shell.title.textContent, 'More');

	gone = true;
	shell.content.querySelector('[data-clm-more-target="settings"]').click();
	shell.disconnectButton.click();
	await waitFor(() => asked === 2 && shell.panel.hidden, 'the disconnect');
	assert.ok(!shell.root.classList.contains('clm-app-shell--connected'));
	assert.equal(shell.appHeader.hidden, false);
	assert.deepEqual(shell.visibleH1s().map((heading) => heading.textContent), ['My assignments']);
	assert.deepEqual(shell.navLabels(), []);
	assert.equal(shell.content.textContent, '');
	assert.equal(shell.settingsActions.hidden, true);
});

test('navigation preserves keyboard focus on bottom nav buttons and hands off focus on Back, More, and People transitions', async (t) => {
	const shell = await mountFullAdminShell(t);
	const navButton = (label) => [...shell.nav.querySelectorAll('button')].find((b) => b.textContent === label);

	// Bottom-nav activation rebuilds #clm-admin-nav with replaceChildren() but keeps focus on the matching rebuilt button.
	const peopleButtonBefore = navButton('People');
	peopleButtonBefore.focus();
	assert.equal(shell.doc.activeElement, peopleButtonBefore);
	peopleButtonBefore.click();
	await waitFor(() => shell.content.textContent.includes('Jordan Overseer'), 'Directory load');
	const peopleButtonAfter = navButton('People');
	assert.notEqual(peopleButtonAfter, peopleButtonBefore, 'renderNav() rebuilt the nav button');
	assert.equal(shell.doc.activeElement, peopleButtonAfter, 'focus stays on the matching rebuilt nav button');
	assert.equal(peopleButtonAfter.getAttribute('aria-current'), 'page');

	// People switcher replaces #clm-admin-content; focus hands off to #clm-admin-title.
	const emergencyButton = [...shell.content.querySelectorAll('.clm-people-switcher button')].find((b) => b.textContent === 'Emergency');
	emergencyButton.focus();
	assert.equal(shell.doc.activeElement, emergencyButton);
	emergencyButton.click();
	await waitFor(
		() => shell.title.textContent === 'Emergency' && shell.content.textContent.includes('Emergency') && !shell.nav.querySelector('button').disabled,
		'Emergency switch'
	);
	assert.equal(shell.doc.activeElement, shell.title, 'People switcher hands focus to #clm-admin-title');
	assert.equal(shell.title.getAttribute('tabindex'), '-1');

	// Clicking More from the bottom bar keeps focus on the rebuilt More button.
	const moreButtonBefore = navButton('More');
	moreButtonBefore.focus();
	moreButtonBefore.click();
	assert.equal(shell.title.textContent, 'More');
	const moreButtonAfter = navButton('More');
	assert.notEqual(moreButtonAfter, moreButtonBefore);
	assert.equal(shell.doc.activeElement, moreButtonAfter, 'focus stays on rebuilt More nav button');

	// Activating a More menu item replaces #clm-admin-content and moves focus to #clm-admin-title.
	const messagesItem = shell.content.querySelector('[data-clm-more-target="messages"]');
	messagesItem.focus();
	assert.equal(shell.doc.activeElement, messagesItem);
	messagesItem.click();
	await waitFor(
		() => shell.title.textContent === 'Notice board' && shell.content.textContent.includes('No notices are showing') && !shell.back.disabled,
		'Messages from More'
	);
	assert.equal(shell.back.hidden, false);
	assert.equal(shell.doc.activeElement, shell.title, 'More menu item hands focus to #clm-admin-title');
	assert.equal(shell.title.getAttribute('tabindex'), '-1');

	// Activating #clm-admin-back hides the Back button and hands focus to #clm-admin-title.
	shell.back.focus();
	assert.equal(shell.doc.activeElement, shell.back);
	shell.back.click();
	assert.equal(shell.title.textContent, 'More');
	assert.equal(shell.back.hidden, true);
	assert.equal(shell.doc.activeElement, shell.title, 'hiding focused Back button hands focus to #clm-admin-title');
	assert.equal(shell.title.getAttribute('tabindex'), '-1');

	// Background refresh / renderNav() must not steal focus when activeElement is outside #clm-admin-nav.
	const refreshButton = shell.doc.querySelector('#clm-admin-refresh');
	shell.content.querySelector('[data-clm-more-target="settings"]').click();
	assert.equal(shell.title.textContent, 'Settings');
	refreshButton.focus();
	assert.equal(shell.doc.activeElement, refreshButton);
	refreshButton.click();
	await waitFor(() => !refreshButton.disabled, 'refresh settle');
	assert.equal(shell.doc.activeElement, refreshButton, 'background renderNav() does not steal focus outside nav');
});
