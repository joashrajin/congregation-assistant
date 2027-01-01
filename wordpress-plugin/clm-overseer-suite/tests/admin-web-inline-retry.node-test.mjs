// Node-native JSDOM integration tests covering inline Try again buttons on initial
// load failure across all 5 main shell sections in admin-web-app.mjs and all 10
// ops views in admin-web-ops.mjs.
import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { renderOpsSection } from '../assets/admin-web-ops.mjs';
import { assertButtonsLabelInName } from './support/label-in-name-guard.mjs';

const origin = 'https://example.test';
const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const territoryFixture = fixture('mobile-territory-servant-v1.json');
const familiesFixture = fixture('mobile-families-v1.json');
const attendanceGraphFixture = fixture('mobile-attendance-graphs-v1.json');
const fsmFixture = fixture('mobile-field-service-meetings-v1.json');

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 15_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 10));
	}
}

function deferred() {
	let resolve;
	let reject;
	const promise = new Promise((res, rej) => {
		resolve = res;
		reject = rej;
	});
	return { promise, resolve, reject };
}

async function mountAdminShell(t, { routes, scopes } = {}) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-inline-retry-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);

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
	</main>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	const keys = await webcrypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);

	const activeScopes = scopes || [
		'schedule:read',
		'assignments:self',
		'schedule:candidates',
		'schedule:swap',
		'field-service:read',
		'field-service:write',
		'attendance:read',
		'attendance:write',
		'territories:cards:read',
		'territories:request',
		'participants:read',
		'emergency:read',
	];

	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		CustomEvent: dom.window.CustomEvent,
		navigator: {},
		fetch: async (url, options) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const custom = routes ? await routes(route, options) : null;
			if (custom) return custom;
			if (route === 'me') {
				return json({
					deviceId: 'admin-inline-retry-dev',
					mode: 'admin',
					scopes: activeScopes,
					participant: { participantId: 'p-1', displayName: 'Jordan Overseer' },
					wpRole: 'clm_coordinator',
					wpRoleLabel: null,
					isAdministrator: true,
					personalTerritories: true,
					fieldServiceMeetings: true,
					hallDuties: true,
				});
			}
			if (route === 'territory-servant') return json(territoryFixture.notServant);
			if (route === 'assignments') {
				return json({
					from: '2030-01-01',
					to: '2030-04-30',
					selfService: { today: '2030-01-10', noticeMinDays: 3, reasonMaxLength: 200, awayDates: true },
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
			if (route === 'messages') return json({ messages: [], canSend: false });
			if (route === 'hall-duties') return json({ canEdit: true, ownGroupId: 1, thisWeek: '2030-01-07', from: '2030-01-07', groups: [], weeks: [] });
			if (route === 'inbox') return json({}, 404);
			if (route === 'assignment-notices') return json({ contractVersion: 1, kinds: ['meeting_part'], handledDays: 14, publisherNotices: [], handledNotices: [] });
			if (route === 'territory-cards') return json({ contractVersion: 1, accessMode: 'all', cards: [] });
			if (route === 'territory-requests') return json({ requests: [], groups: [] });
			if (route === 'field-service-meetings') return json(structuredClone(fsmFixture.bundle));
			if (route === 'auxiliary-pioneer/applications') return json({ applications: [], canDecide: false });
			return json({});
		},
	};
	const saved = {};
	for (const [key, value] of Object.entries(globals)) {
		saved[key] = Object.getOwnPropertyDescriptor(globalThis, key);
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	t.after(() => {
		for (const [key, desc] of Object.entries(saved)) {
			if (desc) Object.defineProperty(globalThis, key, desc);
			else delete globalThis[key];
		}
		dom.window.close();
	});

	const session = {
		deviceId: 'admin-inline-retry-dev',
		mode: 'admin',
		scopes: activeScopes,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const mounted = await admin.mountAdminShell({
		root: dom.window.document.querySelector('.clm-participant-shell'),
		deviceId: 'admin-inline-retry-dev',
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.345',
		helpers: { showMessage: () => {} },
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => {},
	});

	const doc = dom.window.document;
	await waitFor(() => doc.querySelector('#clm-admin-nav [data-clm-admin-view="slot:more"]') !== null && doc.querySelector('#clm-admin-refresh')?.disabled === false, 'admin shell ready');
	return {
		doc,
		content: doc.querySelector('#clm-admin-content'),
		showTab: (id) => mounted.showTab(id),
	};
}

test('all five main shell sections in admin-web-app.mjs render inline Try again on initial load failure, prevent duplicate clicks, and recover', async (t) => {
	const cases = [
		{
			tab: 'requests',
			route: 'assignment-notices',
			errorText: 'Requests backend unavailable.',
			successPayload: {
				contractVersion: 1,
				kinds: ['meeting_part'],
				handledDays: 14,
				publisherNotices: [],
				handledNotices: [],
			},
			expectRecovered: 'No open',
		},
		{
			tab: 'territory',
			route: 'territory-cards',
			errorText: 'Territory service unavailable.',
			successPayload: {
				contractVersion: 1,
				accessMode: 'all',
				cards: [],
			},
			expectRecovered: 'All territory cards',
		},
		{
			tab: 'messages',
			route: 'messages',
			errorText: 'Notice board unavailable.',
			successPayload: {
				messages: [],
				canSend: false,
			},
			expectRecovered: 'No notices are showing.',
		},
		{
			tab: 'hall',
			route: 'hall-duties',
			errorText: 'Hall cleaning unavailable.',
			successPayload: {
				canEdit: false,
				ownGroupId: 1,
				thisWeek: '2030-01-07',
				from: '2030-01-07',
				sharedCongregation: 'Other congregation',
				groups: [{ id: 1, label: 'Group North' }, { id: 2, label: 'Group South' }],
				weeks: [{
					weekStart: '2030-01-07',
					cleaning: null,
					gardening: null,
				}],
			},
			expectRecovered: 'Not planned yet',
		},
		{
			tab: 'field-service-meetings',
			route: 'field-service-meetings',
			errorText: 'Field service meetings unavailable.',
			successPayload: structuredClone(fsmFixture.bundle),
			expectRecovered: fsmFixture.bundle.meetings[0].locationLabel,
		},
	];

	let activeFailRoute = null;
	let activeHoldRoute = null;
	let heldGate = null;
	const calls = new Map();

	const shell = await mountAdminShell(t, {
		routes: async (route) => {
			const entry = cases.find((c) => c.route === route);
			if (!entry) return null;
			calls.set(route, (calls.get(route) || 0) + 1);
			if (activeFailRoute === route) return json({ message: entry.errorText }, 503);
			if (activeHoldRoute === route) {
				heldGate = deferred();
				await heldGate.promise;
				return json(entry.successPayload);
			}
			return null;
		},
	});

	for (const c of cases) {
		activeFailRoute = c.route;
		activeHoldRoute = null;
		heldGate = null;
		calls.set(c.route, 0);

		await shell.showTab(c.tab);
		await waitFor(() => shell.content.querySelector('button[data-clm-retry="1"]') !== null, `${c.tab} inline retry button`);

		const alert = shell.content.querySelector('.clm-load-error-alert[role="alert"]');
		assert.ok(alert, `${c.tab} renders role="alert" error text`);
		assert.equal(alert.textContent, c.errorText);

		const retryBtn = shell.content.querySelector('button[data-clm-retry="1"]');
		assert.equal(retryBtn.type, 'button');
		assert.equal(retryBtn.textContent, 'Try again');
		assert.equal(retryBtn.getAttribute('aria-disabled'), 'false');
		assert.equal(retryBtn.getAttribute('aria-busy'), 'false');
		assertButtonsLabelInName(shell.content);

		const beforeRetry = calls.get(c.route);
		activeFailRoute = null;
		activeHoldRoute = c.route;

		retryBtn.click();
		assert.equal(retryBtn.getAttribute('aria-disabled'), 'true', `${c.tab} marks button aria-disabled while retrying`);
		assert.equal(retryBtn.getAttribute('aria-busy'), 'true', `${c.tab} marks button aria-busy while retrying`);
		assert.equal(retryBtn.textContent, 'Trying again…', `${c.tab} updates label to Trying again…`);

		// Second click while in flight must not trigger a duplicate request.
		retryBtn.click();
		await waitFor(() => heldGate !== null, `${c.tab} held retry request`);
		assert.equal(calls.get(c.route), beforeRetry + 1, `${c.tab} prevents duplicate requests while retrying`);

		activeHoldRoute = null;
		heldGate.resolve();
		await waitFor(() => shell.content.textContent.includes(c.expectRecovered), `${c.tab} recovered content`);
		assert.equal(shell.content.querySelector('button[data-clm-retry="1"]'), null, `${c.tab} clears error card after recovery`);
	}
});

test('Requests 404 keeps the plugin-update notice without rendering a retry button', async (t) => {
	const shell = await mountAdminShell(t, {
		routes: async (route) => {
			if (route === 'assignment-notices') return json({ message: 'Not found' }, 404);
			return null;
		},
	});
	await shell.showTab('requests');
	await waitFor(() => shell.content.textContent.includes('Update the WordPress plugin'), 'Requests 404 notice');
	assert.equal(shell.content.querySelector('button[data-clm-retry="1"]'), null);
});

test('all ten ops views in admin-web-ops.mjs render inline Try again on initial load failure, prevent duplicate clicks, and recover', async (t) => {
	const dom = new JSDOM('<!doctype html><div id="root"></div>', { url: `${origin}/clm/app/` });
	const saved = {};
	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		SVGElement: dom.window.SVGElement,
		navigator: {},
	};
	for (const [key, value] of Object.entries(globals)) {
		saved[key] = Object.getOwnPropertyDescriptor(globalThis, key);
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	t.after(() => {
		for (const [key, desc] of Object.entries(saved)) {
			if (desc) Object.defineProperty(globalThis, key, desc);
			else delete globalThis[key];
		}
		dom.window.close();
	});

	const allScopes = [
		'field-service:read',
		'field-service:write',
		'participants:read',
		'participants:write',
		'families:read',
		'families:write',
		'emergency:read',
		'assignments:self',
		'attendance:read',
		'attendance:write',
		'schedule:read',
		'public-talks:candidates',
	];

	const views = [
		{
			label: 'Reports',
			section: 'field-service',
			targetPath: '/field-service',
			successPayload: {
				year: 2030,
				month: 1,
				groups: [{ id: 1, label: 'Group North' }],
				reports: [{
					id: 'r-1',
					participantId: 'p-1',
					groupId: 1,
					participant: { firstName: 'Hannah', lastName: 'Reports' },
					ministry: true,
					bibleStudies: 1,
					hours: null,
					pioneerAux: false,
					remarks: '',
					pioneerStatus: 'none',
					participantActive: true,
					canEdit: true,
				}],
			},
			expectRecovered: 'Hannah Reports',
		},
		{
			label: 'Directory',
			section: 'directory',
			targetPath: '/participants',
			successPayload: {
				groups: [{ id: 1, label: 'Group North' }],
				participants: [{ id: 'p-1', groupId: 1, firstName: 'Nora', lastName: 'Directory', displayName: 'Nora Directory', gender: 'F' }],
			},
			expectRecovered: 'Nora Directory',
		},
		{
			label: 'Families',
			section: 'families',
			targetPath: '/families',
			successPayload: structuredClone(familiesFixture.families),
			expectRecovered: familiesFixture.families.families[0].name,
		},
		{
			label: 'Emergency info',
			section: 'emergency',
			targetPath: '/emergency-families',
			successPayload: {
				canManageEmergency: true,
				groups: [{ id: 1, label: 'Group North' }],
				families: [{
					id: 1,
					name: 'Rivera Household',
					groupId: 1,
					groupLabel: 'Group North',
					hasRecord: true,
					contacts: [],
				}],
			},
			expectRecovered: 'Rivera Household',
		},
		{
			label: 'Deletion requests',
			section: 'emergency',
			targetPath: '/emergency-deletion-requests',
			beforeFail: async (container) => {
				const btn = [...container.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Deletion requests');
				assert.ok(btn, 'Deletion requests switcher button');
				btn.click();
			},
			extraRoutes: {
				'/emergency-families': () => ({
					canManageEmergency: true,
					groups: [{ id: 1, label: 'Group North' }],
					families: [{ id: 1, name: 'Patel Family', groupId: 1, groupLabel: 'Group North', hasRecord: true }],
				}),
			},
			successPayload: {
				requests: [{ id: 9, familyId: 1, familyName: 'Patel Family', groupId: 1, requestedAt: '2030-01-09' }],
			},
			expectRecovered: 'Patel Family',
		},
		{
			label: 'Roster',
			section: 'roster',
			targetPath: '/participants',
			successPayload: {
				groups: [{ id: 1, label: 'Group North' }],
				participants: [{ id: 'p-2', groupId: 1, firstName: 'Owen', lastName: 'Roster', displayName: 'Owen Roster', gender: 'M' }],
			},
			expectRecovered: 'Owen Roster',
		},
		{
			label: 'My assignments',
			section: 'assignments',
			targetPath: '/assignments',
			successPayload: {
				from: '2030-01-01',
				to: '2030-04-01',
				overview: {
					contractVersion: 1,
					generatedAt: '2030-01-10T08:30:00+02:00',
					timezone: 'Africa/Johannesburg',
					from: '2030-01-01',
					to: '2030-04-01',
					today: '2030-01-10',
					weekStart: '2030-01-07',
					weekEnd: '2030-01-13',
					revision: 'b'.repeat(64),
					items: [{
						id: 'asg-1',
						type: 'meeting_part',
						bucket: 'today',
						occurrenceDate: '2030-01-10',
						title: 'Opening Prayer',
					}],
				},
			},
			expectRecovered: 'Opening Prayer',
		},
		{
			label: 'Attendance',
			section: 'attendance',
			targetPath: '/attendance',
			successPayload: {
				month: 1,
				year: 2030,
				meetings: [{
					kind: 'midweek',
					weekStart: '2030-01-07',
					date: '2030-01-09',
					attendance: 95,
					inPersonAttendance: 80,
					onlineAttendance: 15,
					skipped: false,
					manualSkip: false,
					skipReason: null,
					automaticSkip: false,
					automaticReason: null,
					circuitVisit: false,
					onlineExpected: true,
				}],
			},
			expectRecovered: 'Midweek',
		},
		{
			label: 'Attendance graphs (Monthly averages)',
			section: 'attendance',
			targetPath: '/attendance/service-year',
			beforeFail: async (container) => {
				const graphBtn = [...container.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Graph');
				assert.ok(graphBtn, 'Graph switcher button');
				graphBtn.click();
			},
			extraRoutes: {
				'/attendance': () => ({ month: 1, year: 2030, meetings: [] }),
			},
			successPayload: structuredClone(attendanceGraphFixture.serviceYear),
			expectRecovered: 'Average attendance each month',
			keepsButtonVisibleWhileRetrying: true,
		},
		{
			label: 'Attendance graphs (Every meeting)',
			section: 'attendance',
			targetPath: '/attendance/recent',
			beforeFail: async (container) => {
				const graphBtn = [...container.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Graph');
				graphBtn.click();
				await waitFor(() => [...container.querySelectorAll('button')].some((b) => b.textContent.trim() === 'Every meeting'), 'Every meeting button');
				[...container.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Every meeting').click();
			},
			extraRoutes: {
				'/attendance': () => ({ month: 1, year: 2030, meetings: [] }),
				'/attendance/service-year': () => structuredClone(attendanceGraphFixture.serviceYear),
			},
			successPayload: structuredClone(attendanceGraphFixture.recent),
			expectRecoveredCheck: (el) => el.querySelector('button[data-clm-retry="1"]') === null && el.querySelectorAll('svg').length >= 2,
			keepsButtonVisibleWhileRetrying: true,
		},
		{
			label: 'Public talks schedule',
			section: 'talk-details',
			targetPath: '/schedule',
			successPayload: {
				today: '2030-01-10',
				from: '2030-01-10',
				to: '2030-04-10',
				publicTalks: [{
					id: 'talk-1',
					date: '2030-01-12',
					outlineNumber: 12,
					title: 'Respecting Authority',
					speakerName: 'David Speaker',
					congregation: 'West Congregation',
				}],
			},
			expectRecovered: 'David Speaker',
		},
	];

	for (const v of views) {
		const container = dom.window.document.createElement('div');
		dom.window.document.body.replaceChildren(container);

		let failTarget = true;
		let holdTarget = false;
		let gate = null;
		let targetCalls = 0;

		const request = async (_method, path) => {
			if (path === v.targetPath) {
				targetCalls += 1;
				if (failTarget) {
					const err = new Error(`${v.label} server error.`);
					err.status = 503;
					throw err;
				}
				if (holdTarget) {
					gate = deferred();
					await gate.promise;
				}
				return v.successPayload;
			}
			if (v.extraRoutes && v.extraRoutes[path]) return v.extraRoutes[path]();
			return {};
		};

		await renderOpsSection(v.section, container, {
			scopes: allScopes,
			profile: { wpRole: 'clm_coordinator', canManageEmergency: true, canManageFamilies: true },
			request,
			helpers: {},
		});
		if (v.beforeFail) await v.beforeFail(container);

		await waitFor(() => container.querySelector('button[data-clm-retry="1"]') !== null, `${v.label} retry button`);
		const retryBtn = container.querySelector('button[data-clm-retry="1"]');
		assert.equal(retryBtn.type, 'button', `${v.label} retry button type`);
		assert.equal(retryBtn.textContent, 'Try again', `${v.label} retry button label`);
		assert.equal(retryBtn.getAttribute('aria-disabled'), 'false');
		assert.equal(retryBtn.getAttribute('aria-busy'), 'false');
		assert.ok(retryBtn.classList.contains('clm-load-error-retry'), `${v.label} uses shared retry button styling`);
		assertButtonsLabelInName(container);

		const beforeRetry = targetCalls;
		failTarget = false;
		holdTarget = true;

		retryBtn.click();
		assert.equal(retryBtn.getAttribute('aria-disabled'), 'true', `${v.label} sets aria-disabled while retrying`);
		assert.equal(retryBtn.getAttribute('aria-busy'), 'true', `${v.label} sets aria-busy while retrying`);
		assert.equal(retryBtn.textContent, 'Trying again…', `${v.label} updates label to Trying again…`);

		// Duplicate click on the same button while in flight must be ignored.
		retryBtn.click();
		if (v.keepsButtonVisibleWhileRetrying) {
			assert.ok(retryBtn.isConnected, `${v.label} keeps retry button mounted while busy`);
		}
		await waitFor(() => gate !== null, `${v.label} held retry request`);
		assert.equal(targetCalls, beforeRetry + 1, `${v.label} blocks duplicate retry requests`);

		gate.resolve();
		await waitFor(
			() => (v.expectRecoveredCheck ? v.expectRecoveredCheck(container) : container.textContent.includes(v.expectRecovered)),
			`${v.label} recovered content`
		);
		assert.equal(container.querySelector('button[data-clm-retry="1"]'), null, `${v.label} removes retry button on recovery`);
	}
});
