// Node-native JSDOM tests for Admin web parity: Field Service Meetings,
// Shepherding & Group Visits, and Connect links (avoids Vitest discovery).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { countRequests } from './support/open-requests.mjs';

const fsmFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-field-service-meetings-v1.json', import.meta.url),
	'utf8'
));
const shepFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-shepherding-v1.json', import.meta.url),
	'utf8'
));
const visitsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-group-visits-v1.json', import.meta.url),
	'utf8'
));
const connectFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url),
	'utf8'
));

const origin = 'https://example.test';
const deviceId = 'admin-ops-parity-device-1';
const PDF_BYTES = new TextEncoder().encode('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n');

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

/** The core of a page opened before [names] were added to it. */
async function writeCoreWithout(names, to) {
	let core = readFileSync(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8');
	for (const name of names) {
		assert.ok(core.includes(`export function ${name}(`), name);
		core = core.replace(`export function ${name}(`, `function ${name}(`);
	}
	await writeFile(to, core, 'utf8');
}

async function loadAdminWebApp(t, coreWithout = []) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-ops-parity-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		writeCoreWithout(coreWithout, join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	// The core the shell itself loaded, for a test that needs the one both dialogs share.
	return { admin, loadCore: () => import(pathToFileURL(join(directory, 'core')).href) };
}

async function mountOpsShell(t, { scopes, wpRole, fetchHandler, shared = [], coreWithout = [] }) {
	const { admin, loadCore } = await loadAdminWebApp(t, coreWithout);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-admin-panel" hidden>
			<header><button id="clm-admin-back" type="button" hidden><span>More</span></button><h1 id="clm-admin-title"></h1><p id="clm-admin-status"></p><button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button><button id="clm-admin-refresh" type="button"></button></header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });
	const navMock = {
		share: async (payload) => { shared.push(payload); },
		canShare: () => true,
		clipboard: { writeText: async () => {} },
	};
	const open = countRequests(t);
	const previous = new Map();
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Element: dom.window.Element,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		navigator: navMock,
		fetch: open.counted(async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const body = options.body ? JSON.parse(String(options.body)) : null;
			return fetchHandler({ route, method: options.method || 'GET', query: Object.fromEntries(parsed.searchParams.entries()), body });
		}),
	};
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
	const messages = [];
	const shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.228',
		helpers: { showMessage: (txt) => messages.push(txt) },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	});
	t.after(async () => {
		try {
			globalThis.document = dom.window.document;
			globalThis.HTMLElement = dom.window.HTMLElement;
			globalThis.CustomEvent = dom.window.CustomEvent;
			shell.unmount();
			// What is still being asked is answered while the page's globals are there.
			await open.ended();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});
	return {
		dom,
		shell,
		messages,
		loadCore,
		content: dom.window.document.querySelector('#clm-admin-content'),
		nav: dom.window.document.querySelector('#clm-admin-nav'),
		button: (text) => [...dom.window.document.querySelectorAll('button')].find((b) => b.textContent === text),
		wpRole,
	};
}

test('Admin Field Service Meetings loads bundle, cancels/restores dates, retires arrangement, and exports PDF', async (t) => {
	const liveBundle = structuredClone(fsmFixture.bundle);
	liveBundle.arrangements.push({
		id: 'fsm-arr-whole',
		rowVersion: 1,
		groupId: 0,
		groupName: 'Whole congregation',
		weekday: 7,
		startTime: '09:00',
		locationLabel: 'Hall',
		conductorParticipantId: null,
		conductorName: null,
		conductorRotation: [],
		rotationStartDate: null,
		zoomUrl: null,
		locationNotes: null,
		type: 'midweek',
		repeat: 'weekly',
		monthWeek: null,
	});
	liveBundle.meetings[0].conductorAway = true;
	const calls = [];
	const shared = [];
	const harness = await mountOpsShell(t, {
		scopes: ['schedule:read', 'field-service:read', 'field-service:write'],
		wpRole: 'clm_group_overseer',
		shared,
		fetchHandler: async ({ route, method, query, body }) => {
			calls.push({ route, method, query, body });
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: ['schedule:read', 'field-service:read', 'field-service:write'],
					wpRole: 'clm_group_overseer',
					wpRoleLabel: 'Group Overseer',
					isAdministrator: false,
					participant: null,
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'field-service-meetings' && method === 'GET') {
				return json(liveBundle);
			}
			if (route === 'field-service-meetings/dates' && method === 'PUT') {
				if (body.status === 'cancelled') {
					liveBundle.meetings[0].status = 'cancelled';
					liveBundle.meetings[0].overrideId = 'fsm-ovr-new';
					liveBundle.meetings[0].rowVersion = 1;
				}
				return json({ ok: true });
			}
			if (route === 'field-service-meetings/dates/fsm-ovr-1/delete' && method === 'POST') {
				liveBundle.meetings = liveBundle.meetings.filter((m) => m.overrideId !== 'fsm-ovr-1');
				return json({ success: true });
			}
			if (route === 'field-service-meetings/arrangements/fsm-arr-sat-1/delete' && method === 'POST') {
				liveBundle.arrangements = liveBundle.arrangements.filter((a) => a.id !== 'fsm-arr-sat-1');
				return json({ success: true });
			}
			if (route === 'field-service-meetings/schedule-pdf' && method === 'GET') {
				return new Response(PDF_BYTES, {
					headers: {
						'Content-Type': 'application/pdf',
						'Content-Disposition': `attachment; filename="${fsmFixture.schedulePdf.fileNameOneMonth}"`,
					},
				});
			}
			return json({}, 404);
		},
	});

	await harness.shell.showTab('field-service-meetings');
	await waitFor(() => harness.content.textContent.includes('Repeating meetings'), 'field service meetings drawn');
	const getCall = calls.find((c) => c.route === 'field-service-meetings' && c.method === 'GET');
	assert.equal(getCall.query.wholeCongregation, '1');
	assert.equal(getCall.query.monthly, '1');
	assert.ok(harness.content.textContent.includes(fsmFixture.wording.awayBadge));
	assert.ok(harness.content.textContent.includes('For the whole congregation. Only the Coordinator, Service Overseer or Secretary can change it.'));

	// Restore cancelled repeating date where detailsChanged is false via /delete.
	harness.button('Restore this date').click();
	await waitFor(() => harness.button('Restore date') !== undefined, 'restore dialog opened');
	harness.button('Restore date').click();
	await waitFor(() => calls.some((c) => c.route === 'field-service-meetings/dates/fsm-ovr-1/delete' && c.body.rowVersion === 2), 'delete-restore sent');
	// The page waits until the change is saved and the list loaded again.
	await waitFor(() => harness.button('Cancel this date')?.disabled === false, 'restore saved');

	// Cancel scheduled date.
	harness.button('Cancel this date').click();
	await waitFor(() => [...harness.dom.window.document.querySelectorAll('.clm-admin-dialog button')].some((b) => b.textContent === 'Cancel this date'), 'cancel confirm');
	[...harness.dom.window.document.querySelectorAll('.clm-admin-dialog button')].find((b) => b.textContent === 'Cancel this date').click();
	await waitFor(() => calls.some((c) => c.route === 'field-service-meetings/dates' && c.body.status === 'cancelled'), 'cancel sent');
	await waitFor(() => harness.button('Retire')?.disabled === false, 'cancel saved');

	// Retire arrangement.
	harness.button('Retire').click();
	await waitFor(() => harness.button('Retire weekly meeting') !== undefined, 'retire confirm');
	harness.button('Retire weekly meeting').click();
	await waitFor(() => calls.some((c) => c.route === 'field-service-meetings/arrangements/fsm-arr-sat-1/delete' && c.body.rowVersion === 3), 'retire sent');
	await waitFor(() => harness.button('Export PDF')?.disabled === false, 'retire saved');

	// Export schedule PDF.
	harness.button('Export PDF').click();
	await waitFor(() => harness.button('Share PDF') !== undefined, 'export dialog opened');
	harness.button('Share PDF').click();
	await waitFor(() => shared.length === 1, 'schedule PDF shared');
});

test('Admin Field Service Meetings uses sequential headings and contextual aria-labels on every card button', async (t) => {
	const liveBundle = structuredClone(fsmFixture.bundle);
	const baseArr = liveBundle.arrangements[0];
	const baseMeeting = liveBundle.meetings[0];
	// Add a second repeating arrangement in another type group to test multiple h3/h4 groups.
	liveBundle.arrangements.push({
		...baseArr,
		id: 'fsm-arr-afternoon',
		groupName: 'Group 2',
		startTime: '10:30',
		type: 'afternoon_witnessing',
	});
	// Ensure upcoming meetings cover scheduled repeating, changed repeating, cancelled repeating,
	// scheduled one-off, and cancelled one-off.
	liveBundle.meetings = [
		{
			...baseMeeting,
			key: 'fsm-m-sched',
			date: '2027-01-16',
			startTime: '09:00',
			repeat: 'weekly',
			status: 'scheduled',
			changed: false,
			overrideId: null,
		},
		{
			...baseMeeting,
			key: 'fsm-m-changed',
			date: '2027-01-23',
			startTime: '09:30',
			repeat: 'weekly',
			status: 'scheduled',
			changed: true,
			overrideId: 'fsm-ovr-changed',
			rowVersion: 2,
		},
		{
			...baseMeeting,
			key: 'fsm-m-cancelled',
			date: '2027-01-30',
			startTime: '09:00',
			repeat: 'weekly',
			status: 'cancelled',
			changed: false,
			overrideId: 'fsm-ovr-cancelled',
			rowVersion: 2,
		},
		{
			...baseMeeting,
			key: 'fsm-m-oneoff-sched',
			arrangementId: null,
			date: '2027-02-02',
			startTime: '14:00',
			repeat: 'once',
			status: 'scheduled',
			changed: false,
			overrideId: 'fsm-ovr-oneoff-1',
			rowVersion: 1,
		},
		{
			...baseMeeting,
			key: 'fsm-m-oneoff-cancelled',
			arrangementId: null,
			date: '2027-02-05',
			startTime: '15:00',
			repeat: 'once',
			status: 'cancelled',
			changed: false,
			overrideId: 'fsm-ovr-oneoff-2',
			rowVersion: 1,
		},
	];

	let emptyState = false;
	const harness = await mountOpsShell(t, {
		scopes: ['schedule:read', 'field-service:read', 'field-service:write'],
		wpRole: 'clm_group_overseer',
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: ['schedule:read', 'field-service:read', 'field-service:write'],
					wpRole: 'clm_group_overseer',
					wpRoleLabel: 'Group Overseer',
					isAdministrator: false,
					participant: null,
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'field-service-meetings' && method === 'GET') {
				if (emptyState) {
					return json({ ...liveBundle, arrangements: [], meetings: [] });
				}
				return json(liveBundle);
			}
			return json({}, 404);
		},
	});

	const assertNoSkippedHeadings = () => {
		const headings = [...harness.dom.window.document.querySelectorAll('#clm-admin-panel h1, #clm-admin-content h2, #clm-admin-content h3, #clm-admin-content h4, #clm-admin-content h5, #clm-admin-content h6')];
		assert.ok(headings.length >= 3, 'expected rendered headings');
		assert.equal(headings[0].tagName, 'H1');
		for (let i = 1; i < headings.length; i += 1) {
			const prev = Number(headings[i - 1].tagName.slice(1));
			const curr = Number(headings[i].tagName.slice(1));
			assert.ok(curr <= prev + 1, `heading level jumped from H${prev} (${headings[i - 1].textContent}) to H${curr} (${headings[i].textContent})`);
		}
	};

	await harness.shell.showTab('field-service-meetings');
	await waitFor(() => harness.content.textContent.includes('Repeating meetings'), 'field service meetings drawn');

	// Verify sequential heading hierarchy.
	assertNoSkippedHeadings();
	const sectionHeadings = [...harness.content.querySelectorAll('.clm-section-title')];
	assert.deepEqual(
		sectionHeadings.map((el) => [el.tagName, el.textContent]),
		[['H2', 'Repeating meetings'], ['H2', 'Next 6 weeks']]
	);
	const typeHeadings = [...harness.content.querySelectorAll('.clm-schedule-part-section')];
	assert.equal(typeHeadings.length, 3);
	for (const el of typeHeadings) {
		assert.equal(el.tagName, 'H3');
	}
	const cards = [...harness.content.querySelectorAll('article.clm-app-card')];
	const nextSixWeeksHeading = sectionHeadings[1];
	const repeatingCards = cards.filter((card) => (card.compareDocumentPosition(nextSixWeeksHeading) & harness.dom.window.Node.DOCUMENT_POSITION_FOLLOWING) !== 0);
	const upcomingCards = cards.filter((card) => (nextSixWeeksHeading.compareDocumentPosition(card) & harness.dom.window.Node.DOCUMENT_POSITION_FOLLOWING) !== 0);
	assert.equal(repeatingCards.length, liveBundle.arrangements.length);
	assert.equal(upcomingCards.length, liveBundle.meetings.length);
	for (const card of repeatingCards) {
		const title = card.querySelector('.clm-assignment-title');
		assert.equal(title?.tagName, 'H4');
	}
	for (const card of upcomingCards) {
		const title = card.querySelector('.clm-assignment-title');
		assert.equal(title?.tagName, 'H3');
	}

	// Verify every per-card action button has a contextual aria-label starting with its visible text.
	const seenVisibleTexts = new Set();
	for (const card of cards) {
		const titleText = card.querySelector('.clm-assignment-title')?.textContent ?? '';
		const groupText = (card.querySelector('p.clm-help')?.textContent ?? '').trim();
		const buttons = [...card.querySelectorAll('button')];
		assert.ok(buttons.length > 0, `expected action buttons on card "${titleText}"`);
		for (const btn of buttons) {
			const visible = btn.textContent ?? '';
			const ariaLabel = btn.getAttribute('aria-label');
			seenVisibleTexts.add(visible);
			const expected = groupText ? `${visible}: ${titleText}, ${groupText}` : `${visible}: ${titleText}`;
			assert.equal(ariaLabel, expected);
			assert.ok(!ariaLabel.endsWith(','), `aria-label should not end with a trailing comma: ${ariaLabel}`);
		}
	}
	for (const expectedAction of ['Edit', 'Retire', 'Change this date', 'Cancel this date', 'Back to weekly', 'Restore this date', 'Restore', 'Delete']) {
		assert.ok(seenVisibleTexts.has(expectedAction), `expected to verify button "${expectedAction}"`);
	}

	// Verify empty states keep h2 and h3 headings without skipped levels.
	emptyState = true;
	harness.dom.window.document.querySelector('#clm-admin-refresh').click();
	await waitFor(() => harness.content.textContent.includes('No meetings in the next 6 weeks.'), 'empty state drawn');
	assertNoSkippedHeadings();
	assert.deepEqual(
		[...harness.content.querySelectorAll('.clm-section-title')].map((el) => [el.tagName, el.textContent]),
		[['H2', 'Repeating meetings'], ['H2', 'Next 6 weeks']]
	);
	assert.deepEqual(
		[...harness.content.querySelectorAll('.clm-schedule-part-section')].map((el) => el.tagName),
		['H3', 'H3', 'H3']
	);
});

test('Admin Change overseer: choose the date, then the brother; only that is sent, and a date changed meanwhile is shown as it is now', async (t) => {
	const words = fsmFixture.wording.changeOverseer;
	const { request, order } = fsmFixture.changeOverseer;
	const names = { 'participant-elder-1': 'Alan Elder', 'participant-servant-2': 'Ben Servant', 'participant-elder-6': 'Finn Elder', 'participant-elder-3': 'Carl Elder' };
	const live = structuredClone(fsmFixture.bundle);
	const [saturday] = live.meetings;
	live.candidates.push({ id: 'participant-elder-6', displayName: 'Finn Elder', groupId: 2, appointment: 'elder' });
	Object.assign(live.arrangements[0], {
		conductorParticipantId: null,
		conductorName: null,
		conductorRotation: order.rotation.map((participantId) => ({ participantId, name: names[participantId] })),
		rotationStartDate: order.rotationStartDate,
	});
	live.meetings = order.dates.map((date, index) => ({
		...saturday,
		key: `fsm-arr-sat-1|${date}`,
		date,
		conductorParticipantId: order.before[index],
		conductorName: names[order.before[index]],
		conductorFromRotation: true,
		conductorAway: date === request.date,
	}));
	live.meetings.push(
		{ ...live.meetings[5], key: 'fsm-arr-sat-1|2027-02-27', date: '2027-02-27', status: 'cancelled', overrideId: 'fsm-ovr-7', rowVersion: 1 },
		{ ...fsmFixture.bundle.meetings[1] },
		{ ...saturday, key: 'cart|2027-01-16', arrangementId: 'fsm-cart-1', type: 'cart_witnessing', conductorParticipantId: null, conductorName: null, startTime: '11:00' }
	);
	const puts = [];
	const harness = await mountOpsShell(t, {
		scopes: ['schedule:read', 'field-service:read', 'field-service:write'],
		wpRole: 'clm_coordinator',
		fetchHandler: async ({ route, method, body }) => {
			if (route === 'me') return json({ deviceId, mode: 'admin', scopes: ['schedule:read', 'field-service:read', 'field-service:write'], wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false, participant: null });
			if (route === 'field-service-meetings' && method === 'GET') return json(live);
			if (route === 'field-service-meetings/dates' && method === 'PUT') {
				puts.push(body);
				const stored = live.meetings.find((meeting) => meeting.date === request.date);
				if (puts.length === 1) {
					// Someone else changed that date's time first.
					Object.assign(stored, { overrideId: 'fsm-ovr-1', rowVersion: 2, changed: true, startTime: '09:00' });
					return json({ code: 'clm_stale_row', message: 'Changed', data: { status: 409 } }, 409);
				}
				Object.assign(stored, { rowVersion: 3, conductorParticipantId: body.conductorParticipantId, conductorName: names[body.conductorParticipantId], conductorFromRotation: false, conductorAway: false });
				return json({ ok: true });
			}
			return json({}, 404);
		},
	});
	const core = await harness.loadCore();
	const { awayBadge, ...said } = core.FIELD_SERVICE_OVERSEER_WORDING;
	assert.deepEqual(said, words, 'the contract\u2019s wording, word for word');
	assert.equal(awayBadge, fsmFixture.wording.awayBadge);

	await harness.shell.showTab('field-service-meetings');
	await waitFor(() => harness.content.textContent.includes('Repeating meetings'), 'the meetings');
	const overseerButtons = () => [...harness.content.querySelectorAll('button')].filter((entry) => entry.textContent === words.button);
	// The repeating meeting, its six dates and the one-off: not the cancelled date, nor Cart Witnessing.
	assert.equal(overseerButtons().length, 8);
	assert.ok(overseerButtons().every((entry) => entry.getAttribute('aria-label').startsWith(`${words.button}: `)));

	overseerButtons()[0].click();
	const dialog = () => harness.dom.window.document.querySelector('.clm-admin-dialog');
	await waitFor(() => dialog() !== null, 'the dialog');
	const select = (name) => dialog().querySelector(`[data-clm-${name}]`);
	const choose = (control, value) => {
		control.value = value;
		control.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	};
	assert.equal(select('fsm-overseer-date').options.length, order.dates.length);
	assert.match(select('fsm-overseer-date').options[1].textContent, / \u2014 Ben Servant \(away\)$/);
	assert.ok(dialog().textContent.includes(words.explanationRotation));
	choose(select('fsm-overseer-date'), `fsm-arr-sat-1|${request.date}`);
	assert.ok(dialog().textContent.includes('Now: Ben Servant, who is away that day'));
	assert.ok(![...select('fsm-overseer').options].some((option) => option.value === 'participant-servant-2'), 'the brother who has the date is not offered');

	harness.button('Save').click();
	assert.equal(puts.length, 0, 'nothing is sent without a brother');
	choose(select('fsm-overseer'), request.conductorParticipantId);
	harness.button('Save').click();
	await waitFor(() => puts.length === 1 && harness.button('Save')?.disabled === false, 'the refused save');
	assert.deepEqual(puts[0], request);
	assert.ok(dialog() !== null, 'the dialog stays, on the date as it is now');
	assert.equal(select('fsm-overseer').value, request.conductorParticipantId, 'the brother chosen is kept');
	harness.button('Save').click();
	await waitFor(() => puts.length === 2 && dialog() === null, 'the save');
	assert.deepEqual(puts[1], fsmFixture.changeOverseer.requestStored);
	assert.ok(harness.messages.some((text) => /^Carl Elder takes the meeting on /.test(text)));
	assert.deepEqual(live.meetings.slice(0, 6).map((meeting) => meeting.conductorParticipantId), order.after);

	// The one-off: no date to choose, and its own explanation.
	await waitFor(() => overseerButtons().at(-1)?.disabled === false, 'the list again');
	overseerButtons().find((entry) => entry.getAttribute('aria-label').includes('18:00')).click();
	assert.equal(select('fsm-overseer-date'), null);
	assert.ok(dialog().textContent.includes(words.explanationOneOff));
});

/** A Field service meetings page for [live], as [wpRole] sees it; [put] answers a saved date. */
async function mountMeetings(t, live, { wpRole = 'clm_coordinator', put = () => json({ ok: true }), get = () => null, coreWithout = [] } = {}) {
	const scopes = ['schedule:read', 'field-service:read', 'field-service:write'];
	const harness = await mountOpsShell(t, {
		scopes,
		wpRole,
		coreWithout,
		fetchHandler: async ({ route, method, body }) => {
			if (route === 'me') return json({ deviceId, mode: 'admin', scopes, wpRole, wpRoleLabel: 'Role', isAdministrator: false, participant: null });
			if (route === 'field-service-meetings' && method === 'GET') return get() ?? json(live);
			if (route === 'field-service-meetings/dates' && method === 'PUT') return put(body);
			return json({}, 404);
		},
	});
	await harness.shell.showTab('field-service-meetings');
	await waitFor(() => harness.content.textContent.includes('Repeating meetings'), 'the meetings');
	const dialog = () => harness.dom.window.document.querySelector('.clm-admin-dialog');
	return {
		...harness,
		dialog,
		overseerButtons: () => [...harness.content.querySelectorAll('button')].filter((entry) => entry.textContent === 'Change overseer'),
		dates: () => [...dialog().querySelector('[data-clm-fsm-overseer-date]').options].map((option) => option.value.split('|')[1]),
		chosenDate: () => dialog().querySelector('[data-clm-fsm-overseer-date]').value.split('|')[1],
		chooseBrother: (id) => {
			const select = dialog().querySelector('[data-clm-fsm-overseer]');
			select.value = id;
			select.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
		},
	};
}

/** The Saturday meeting on each of [dates], as the managing list sends it, each with its own changes. */
function saturdays(dates) {
	const live = structuredClone(fsmFixture.bundle);
	live.meetings = Object.entries(dates).map(([date, own]) => ({ ...live.meetings[0], key: `fsm-arr-sat-1|${date}`, date, ...own }));
	return live;
}

test('Admin Change overseer starts at the first date that has not started, and keeps the date it was opened from', async (t) => {
	const { started, firstOffered } = fsmFixture.changeOverseer.held;
	const live = saturdays(Object.fromEntries(Object.entries(started).map(([date, begun]) => [date, { started: begun }])));
	const puts = [];
	const page = await mountMeetings(t, live, {
		put: (body) => {
			puts.push(body);
			if (puts.length > 1) return json({ ok: true });
			// While it was being changed, someone else changed that date, and its meeting began.
			Object.assign(live.meetings[1], { overrideId: 'fsm-ovr-1', rowVersion: 2, changed: true, started: true });
			return json({ code: 'clm_stale_row', message: 'Changed', data: { status: 409 } }, 409);
		},
	});
	page.overseerButtons()[0].click();
	await waitFor(() => page.dialog() !== null, 'the dialog');
	assert.deepEqual(page.dates(), [firstOffered]);
	page.chooseBrother('participant-elder-3');
	page.button('Save').click();
	await waitFor(() => puts.length === 1 && page.button('Save')?.disabled === false, 'the refused save');
	assert.equal(puts[0].date, firstOffered);
	assert.equal(page.chosenDate(), firstOffered, 'the date being changed stays, though it has begun');
	page.button('Save').click();
	await waitFor(() => puts.length === 2 && page.dialog() === null, 'the save');
	assert.equal(puts[1].overrideId, 'fsm-ovr-1');

	// Opened from this morning's own card, that date is there and chosen.
	live.meetings[1].started = false;
	await page.shell.showTab('field-service-meetings');
	await waitFor(() => page.overseerButtons()[1]?.disabled === false, 'the list again');
	page.overseerButtons()[1].click();
	assert.deepEqual(page.dates(), Object.keys(started));
	assert.equal(page.chosenDate(), Object.keys(started)[0]);
});

test('Admin Change overseer leaves out a date the account may not change', async (t) => {
	// The Coordinator moved the first Saturday to the whole congregation.
	const moved = { groupId: 0, groupName: 'Whole congregation', overrideId: 'fsm-ovr-1', rowVersion: 1, changed: true, detailsChanged: true };
	const live = saturdays({ '2027-01-16': moved, '2027-01-23': {}, '2027-01-30': {} });
	const own = await mountMeetings(t, { ...live, canManageAllGroups: false }, { wpRole: 'clm_group_overseer' });
	own.overseerButtons()[0].click();
	await waitFor(() => own.dialog() !== null, 'the dialog');
	assert.deepEqual(own.dates(), ['2027-01-23', '2027-01-30']);
	assert.equal(own.chosenDate(), '2027-01-23');
});

test('Admin Change overseer on a repeating meeting reads the meetings again, so one that began since is not offered', async (t) => {
	const { started, firstOffered } = fsmFixture.changeOverseer.held;
	const live = saturdays(Object.fromEntries(Object.keys(started).map((date) => [date, { started: false }])));
	let down = false;
	const page = await mountMeetings(t, live, { get: () => (down ? json({ code: 'internal_error', message: 'WordPress is busy.' }, 503) : null) });
	// The list was loaded before the meeting; by now it has begun.
	for (const meeting of live.meetings) meeting.started = started[meeting.date];
	const label = page.overseerButtons()[0].getAttribute('aria-label');
	page.overseerButtons()[0].click();
	await waitFor(() => page.dialog() !== null, 'the dialog');
	assert.deepEqual(page.dates(), [firstOffered]);
	page.button('Close').click();
	assert.equal(page.dialog(), null);
	assert.equal(page.dom.window.document.activeElement.getAttribute('aria-label'), label, 'the focus is back on its button');

	down = true;
	const said = page.messages.length;
	page.overseerButtons()[0].click();
	await waitFor(() => page.messages.slice(said).some((text) => text.includes('WordPress is busy.')), 'the message');
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(page.dialog(), null, 'not the list from before');
});

test('Admin Field service meetings on a page with the core from before Change overseer: no dead button, and Away still says so', async (t) => {
	const live = saturdays({ '2027-01-16': { conductorAway: true } });
	const page = await mountMeetings(t, live, { coreWithout: ['fieldServiceOverseerText', 'fieldServiceOverseerCanChange', 'fieldServiceOverseerDates', 'buildFieldServiceOverseerPayload', 'fieldServiceMeetingForNotice'] });
	const buttonsOf = (card) => [...card.querySelectorAll('button')].map((entry) => entry.textContent);
	const [weekly, date] = page.content.querySelectorAll('article');
	assert.deepEqual(buttonsOf(weekly), ['Edit', 'Retire']);
	assert.deepEqual(buttonsOf(date).slice(0, 1), ['Change this date']);
	assert.equal(page.content.querySelector('.clm-app-notice--warning').textContent, 'Away \u2014 change this date');
});

test('Admin Change overseer groups away brothers in a disabled optgroup and clears away selection on date switch with zero extra requests', async (t) => {
	let gets = 0;
	const live = saturdays({ '2027-01-16': {}, '2027-01-23': {} });
	live.candidates[1].awayDates = ['2027-01-16'];
	live.candidates[2].awayDates = ['2027-01-23'];
	const page = await mountMeetings(t, live, {
		get: () => {
			gets += 1;
			return json(live);
		},
	});
	page.overseerButtons()[0].click();
	await waitFor(() => page.dialog() !== null, 'the dialog');
	const getsBeforeSwitch = gets;
	const overseerSelect = () => page.dialog().querySelector('[data-clm-fsm-overseer]');
	const awayGroup = () => [...overseerSelect().querySelectorAll('optgroup')].find((g) => g.label === 'Away on this date');
	assert.ok(awayGroup(), 'disabled Away on this date optgroup is rendered');
	assert.equal(awayGroup().disabled, true);
	assert.deepEqual(
		[...awayGroup().querySelectorAll('option')].map((o) => [o.value, o.disabled, o.textContent]),
		[['participant-servant-2', true, 'Ben Servant (away)']]
	);
	// Choose Carl Elder on 2027-01-16, then switch to 2027-01-23 where he is away.
	page.chooseBrother('participant-elder-3');
	assert.equal(overseerSelect().value, 'participant-elder-3');
	const dateSelect = page.dialog().querySelector('[data-clm-fsm-overseer-date]');
	dateSelect.value = 'fsm-arr-sat-1|2027-01-23';
	dateSelect.dispatchEvent(new page.dom.window.Event('change', { bubbles: true }));
	assert.equal(gets, getsBeforeSwitch, 'date switching makes zero extra API calls');
	assert.equal(overseerSelect().value, '', 'selection is cleared when brother is away on new date');
	assert.deepEqual(
		[...awayGroup().querySelectorAll('option')].map((o) => [o.value, o.disabled, o.textContent]),
		[['participant-elder-3', true, 'Carl Elder (away)']]
	);
	const benOpt = [...overseerSelect().options].find((o) => o.value === 'participant-servant-2');
	assert.equal(benOpt.disabled, false);
	assert.equal(benOpt.textContent, 'Ben Servant');
});

test('Admin Requests Change overseer shows inline notice when target meeting is cancelled, started, or outside the 6-week window', async (t) => {
	const live = saturdays({
		'2027-01-16': { status: 'cancelled' },
		'2027-01-23': { started: true },
	});
	const scopes = ['schedule:read', 'schedule:candidates', 'schedule:swap', 'field-service:read', 'field-service:write'];
	const notices = [
		{ id: 'n-cancelled', kind: 'field_service', target: 'fsm:fsm-arr-sat-1:2027-01-16', date: '2027-01-16', participantId: 'participant-elder-1', participantName: 'Alan Elder', part: 'Field service meeting — Group 1, 08:30', role: '', reason: 'Away', sentAt: '2027-01-11T09:00:00Z' },
		{ id: 'n-started', kind: 'field_service', target: 'fsm:fsm-arr-sat-1:2027-01-23', date: '2027-01-23', participantId: 'participant-elder-1', participantName: 'Alan Elder', part: 'Field service meeting — Group 1, 08:30', role: '', reason: 'Away', sentAt: '2027-01-11T09:00:00Z' },
		{ id: 'n-outside', kind: 'field_service', target: 'fsm:fsm-arr-sat-1:2027-06-05', date: '2027-06-05', participantId: 'participant-elder-1', participantName: 'Alan Elder', part: 'Field service meeting — Group 1, 08:30', role: '', reason: 'Away', sentAt: '2027-01-11T09:00:00Z' },
	];
	const harness = await mountOpsShell(t, {
		scopes,
		wpRole: 'clm_coordinator',
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') return json({ deviceId, mode: 'admin', scopes, wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false, participant: null });
			if (route === 'assignment-notices' && method === 'GET') return json({ contractVersion: 1, kinds: ['field_service'], handledDays: 30, publisherNotices: notices, handledNotices: [] });
			if (route === 'field-service-meetings' && method === 'GET') return json(live);
			return json({}, 404);
		},
	});
	const clickNotice = async (index, expected) => {
		await harness.shell.showTab('requests');
		await waitFor(() => [...harness.content.querySelectorAll('button')].filter((b) => b.textContent === 'Change overseer').length === 3, 'request buttons');
		const before = harness.messages.length;
		[...harness.content.querySelectorAll('button')].filter((b) => b.textContent === 'Change overseer')[index].click();
		await waitFor(() => harness.messages.slice(before).some((m) => m.includes(expected)), `notice: ${expected}`);
		assert.equal(harness.dom.window.document.querySelector('.clm-admin-dialog'), null);
	};
	await clickNotice(0, 'cancelled');
	await clickNotice(1, 'already started');
	await clickNotice(2, 'outside the next six weeks');
});

test('Admin Shepherding: Coordinator sees Calls + Group visits, Service Overseer sees Group visits only without calling /shepherding-calls', async (t) => {
	const coordCalls = [];
	const shepState = structuredClone(shepFixture.bundle);
	const gvState = structuredClone(visitsFixture.bundle);
	const coord = await mountOpsShell(t, {
		scopes: ['schedule:read'],
		wpRole: 'clm_coordinator',
		fetchHandler: async ({ route, method, body }) => {
			coordCalls.push({ route, method, body });
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes: ['schedule:read'], wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'shepherding-calls' && method === 'GET') return json(shepState);
			if (route === 'shepherding-calls' && method === 'PUT') {
				const target = shepState.calls.find((c) => c.id === body.id) || shepState.calls[0];
				target.status = body.status || target.status;
				target.rowVersion += 1;
				return json(target);
			}
			if (route === 'group-visits' && method === 'GET') return json(gvState);
			if (route === 'group-visits/generate' && method === 'POST') return json(visitsFixture.generate.response);
			return json({}, 404);
		},
	});

	await coord.shell.showTab('shepherding');
	await waitFor(() => coord.content.textContent.includes('Dora Publisher'), 'shepherding calls loaded');
	coord.button('Mark done').click();
	await waitFor(() => coordCalls.some((c) => c.route === 'shepherding-calls' && c.method === 'PUT' && c.body.status === 'completed'), 'call marked done');
	await waitFor(() => coord.button('Group visits')?.disabled === false, 'mark done saved');

	// Switch to Group visits & preview schedule generation.
	coord.button('Group visits').click();
	await waitFor(() => coord.content.textContent.includes('Group 4'), 'group visits loaded');
	coord.button('Generate schedule').click();
	await waitFor(() => coord.button('Preview schedule') !== undefined, 'generate dialog');
	coord.button('Preview schedule').click();
	await waitFor(() => coord.dom.window.document.querySelector('.clm-admin-dialog')?.textContent.includes('Circuit Assembly'), 'preview shown');
	coord.button('Close').click();

	// Service Overseer never calls shepherding-calls.
	const soCalls = [];
	const so = await mountOpsShell(t, {
		scopes: ['schedule:read'],
		wpRole: 'clm_service_overseer',
		fetchHandler: async ({ route, method }) => {
			soCalls.push({ route, method });
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes: ['schedule:read'], wpRole: 'clm_service_overseer', wpRoleLabel: 'Service Overseer', isAdministrator: false, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'group-visits' && method === 'GET') return json(gvState);
			return json({}, 404);
		},
	});
	await so.shell.showTab('shepherding');
	await waitFor(() => so.content.textContent.includes('Group 4'), 'Service Overseer group visits loaded');
	assert.equal(soCalls.some((c) => c.route.startsWith('shepherding-calls')), false);
});

test('Admin Connect creates a link, clears secret on tab change, and enforces 2-step typed-name revoke alongside /devices', async (t) => {
	const calls = [];
	const liveLinks = structuredClone(connectFixture.overview);
	const harness = await mountOpsShell(t, {
		scopes: ['schedule:read'],
		wpRole: 'clm_secretary',
		fetchHandler: async ({ route, method, body }) => {
			calls.push({ route, method, body });
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes: ['schedule:read'], wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'connect-links' && method === 'GET') return json(liveLinks);
			if (route === 'connect-links' && method === 'POST') return json(connectFixture.created, 201);
			if (route === `connect-links/${liveLinks.links[0].id}/revoke` && method === 'POST') {
				liveLinks.links[0].status = 'revoked';
				liveLinks.links[0].revokedByName = 'Sam Secretary';
				return json(liveLinks);
			}
			return json({}, 404);
		},
	});

	await harness.shell.showTab('connect');
	await waitFor(() => harness.content.textContent.includes('Jordan Ellis'), 'connect links loaded');
	assert.equal(calls.some((c) => c.route === 'devices' && c.method === 'GET'), true);

	// Create link.
	harness.button('Create a link').click();
	await waitFor(() => harness.dom.window.document.querySelector('input[type="radio"]') !== null, 'person dialog opened');
	harness.dom.window.document.querySelector('input[type="radio"]').click();
	harness.button('Create link').click();
	await waitFor(() => harness.content.textContent.includes('Link for Jordan Ellis is ready'), 'one-time link shown');
	assert.equal(calls.find((c) => c.route === 'connect-links' && c.method === 'POST').body.participantId, 'participant-1');

	// Navigating away clears one-time secret link card.
	await harness.shell.showTab('messages').catch(() => {});
	await harness.shell.showTab('connect');
	await waitFor(() => harness.content.textContent.includes('Recent links'), 'returned to connect');
	assert.equal(harness.content.textContent.includes('Link for Jordan Ellis is ready'), false);

	// Revoke requires two warnings and exact typed name match.
	harness.button('Revoke').click();
	await waitFor(() => harness.button('Continue') !== undefined, 'step 1 warning shown');
	harness.button('Continue').click();
	await waitFor(() => harness.button('Revoke link') !== undefined, 'step 2 confirm shown');
	const revokeBtn = harness.button('Revoke link');
	assert.equal(revokeBtn.disabled, true);
	const input = harness.dom.window.document.querySelector('.clm-admin-dialog input[type="text"]');
	input.value = 'Wrong Name';
	input.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
	assert.equal(revokeBtn.disabled, true);
	input.value = '  jordan ellis ';
	input.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
	assert.equal(revokeBtn.disabled, false);
	revokeBtn.click();
	await waitFor(() => calls.some((c) => c.route.endsWith('/revoke') && c.method === 'POST'), 'revoke sent');
	await waitFor(() => harness.content.textContent.includes('Revoked by Sam Secretary'), 'the link shown as revoked');
});

test('confirmButton has no timer; its own control, Escape, a tap elsewhere, focus leaving and a hidden page take the first tap back, announced inside the dialog', async (t) => {
	const { renderOpsSection } = await import('../assets/admin-web-ops.mjs');
	const dom = new JSDOM('<!doctype html><div id="ops-root"></div>', { url: `${origin}/clm/app/` });
	const previous = new Map();
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Element: dom.window.Element,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		KeyboardEvent: dom.window.KeyboardEvent,
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	t.after(() => {
		for (const [name, descriptor] of previous.entries()) {
			if (descriptor) Object.defineProperty(globalThis, name, descriptor);
			else delete globalThis[name];
		}
		dom.window.close();
	});
	const doc = dom.window.document;
	const fire = (target, type, init) => target.dispatchEvent(new dom.window.Event(type, { bubbles: true, cancelable: true, ...init }));
	const setVisibility = (state) => Object.defineProperty(doc, 'visibilityState', { configurable: true, get: () => state });
	t.after(() => delete doc.visibilityState);

	const container = dom.window.document.getElementById('ops-root');
	const requests = [];
	const rosterCtx = {
		scopes: ['participants:read', 'participants:write'],
		request: async (method, path, opts) => {
			requests.push({ method, path, opts });
			if (method === 'GET' && path === '/participants') {
				return {
					groups: [{ id: 1, label: 'Group 1' }],
					participants: [
						{ id: 10, firstName: 'Jordan', lastName: 'Ellis', displayName: 'Jordan Ellis', groupId: 1, gender: 'M', active: true },
					],
				};
			}
			return { ok: true };
		},
		helpers: { showMessage: () => {} },
	};

	await renderOpsSection('roster', container, rosterCtx);
	await waitFor(() => [...container.querySelectorAll('button')].some((b) => b.textContent === 'Add publisher'), 'roster rendered');

	// Open Add publisher dialog (mountOverlayModal) containing a confirmButton ("Add publisher").
	const openAddBtn = [...container.querySelectorAll('button')].find((b) => b.textContent === 'Add publisher');
	openAddBtn.click();
	await waitFor(() => dom.window.document.querySelector('.clm-ops-dialog-overlay') !== null, 'Add publisher modal opened');

	const dialog = dom.window.document.querySelector('.clm-ops-dialog');
	const modalConfirm = [...dialog.querySelectorAll('button')].find((b) => b.classList.contains('clm-ops-confirm'));
	assert.ok(modalConfirm, 'modal has a confirmButton');
	assert.equal(modalConfirm.textContent, 'Add publisher');
	const statusBeforeArming = dialog.querySelector('[data-clm-confirm-status="1"]');
	assert.ok(statusBeforeArming, 'the dialog has its live region before anything in it is armed');
	assert.equal(statusBeforeArming.textContent, '');

	// 1. Arming stays armed past 8s, 30s, and 5 minutes (no automatic reset).
	t.mock.timers.enable({ apis: ['setTimeout'] });
	t.after(() => t.mock.timers.reset());

	modalConfirm.click();
	assert.equal(modalConfirm.textContent, 'Confirm');
	assert.equal(modalConfirm.classList.contains('clm-ops-confirm-armed'), true);

	// The dialog is aria-modal, so the announcement comes from a live region inside it,
	// one that was there before the button was armed. Nothing is said outside the dialog.
	assert.equal(dialog.getAttribute('aria-modal'), 'true');
	const dialogStatus = dialog.querySelector('[data-clm-confirm-status="1"]');
	assert.equal(dialogStatus, statusBeforeArming, 'the announcement uses the region that was already there');
	assert.equal(dialogStatus.getAttribute('role'), 'status');
	assert.equal(dialogStatus.getAttribute('aria-live'), 'polite');
	assert.equal(dialogStatus.classList.contains('clm-sr-only'), true);
	assert.equal(dialogStatus.textContent, 'Confirm. Activate again to confirm, or activate Don’t add or press Escape to go back.');
	for (const outside of doc.querySelectorAll('[data-clm-confirm-status="1"]')) {
		if (!dialog.contains(outside)) assert.equal(outside.textContent, '', 'nothing is announced outside the modal dialog');
	}

	t.mock.timers.tick(8000);
	assert.equal(modalConfirm.textContent, 'Confirm', 'still armed after 8 seconds');
	t.mock.timers.tick(30000);
	assert.equal(modalConfirm.textContent, 'Confirm', 'still armed after 38 seconds');
	t.mock.timers.tick(300000);
	assert.equal(modalConfirm.textContent, 'Confirm', 'still armed after >5 minutes');
	t.mock.timers.reset();

	// 2. The control that takes the first tap back comes right after the armed button and is
	// not called Cancel: the dialog's own Cancel, which closes the dialog, follows it.
	const backBtn = modalConfirm.nextElementSibling;
	assert.ok(backBtn, 'the control is inserted after the armed button');
	assert.equal(backBtn.classList.contains('clm-ops-confirm-back'), true);
	assert.equal(backBtn.textContent, 'Don’t add');
	assert.equal(backBtn.hasAttribute('aria-label'), false, 'its name is the words that show');
	assert.equal(backBtn.nextElementSibling.textContent, 'Cancel', 'the dialog keeps its own Cancel');
	assert.equal(
		[...dialog.querySelectorAll('button')].filter((b) => b.textContent.trim() === 'Cancel').length,
		1,
		'only one button in the dialog is called Cancel'
	);

	// 3. Focus may move between the armed button and its own control; moving to anything else disarms.
	const firstInput = dialog.querySelector('input');
	modalConfirm.focus();
	backBtn.focus();
	assert.equal(modalConfirm.textContent, 'Confirm', 'focus on its own control keeps it armed');
	modalConfirm.focus();
	assert.equal(modalConfirm.textContent, 'Confirm', 'focus back on the button keeps it armed');
	firstInput.focus();
	assert.equal(modalConfirm.textContent, 'Add publisher', 'focus leaving for a field disarms');
	assert.equal(dialog.querySelector('.clm-ops-confirm-back'), null, 'the control goes when focus leaves');
	assert.equal(doc.activeElement, firstInput, 'the focus stays where the person put it');
	assert.equal(dialogStatus.textContent, 'Add publisher not confirmed.');

	// 3a. focusout that names where the focus goes is enough on its own.
	modalConfirm.click();
	fire(modalConfirm, 'focusout', { relatedTarget: null });
	assert.equal(modalConfirm.textContent, 'Confirm', 'focus leaving for nothing waits for what follows');
	modalConfirm.dispatchEvent(new dom.window.FocusEvent('focusout', { bubbles: true, relatedTarget: modalConfirm.nextElementSibling }));
	assert.equal(modalConfirm.textContent, 'Confirm', 'focus going to its own control keeps it armed');
	modalConfirm.dispatchEvent(new dom.window.FocusEvent('focusout', { bubbles: true, relatedTarget: firstInput }));
	assert.equal(modalConfirm.textContent, 'Add publisher', 'focusout to anything else disarms');

	// 3b. The page is hidden (the phone locks, another app comes to the front): not armed on return.
	modalConfirm.click();
	setVisibility('visible');
	fire(doc, 'visibilitychange');
	assert.equal(modalConfirm.textContent, 'Confirm', 'a page that becomes visible changes nothing');
	setVisibility('hidden');
	fire(doc, 'visibilitychange');
	assert.equal(modalConfirm.textContent, 'Add publisher', 'a hidden page disarms');
	assert.equal(dialog.querySelector('.clm-ops-confirm-back'), null);
	assert.equal(dialogStatus.textContent, '', 'nothing is announced to someone who is away');
	setVisibility('visible');
	fire(doc, 'visibilitychange');
	assert.equal(modalConfirm.textContent, 'Add publisher', 'coming back does not arm it again');

	// 3c. Leaving the page, or another window coming to the front.
	modalConfirm.click();
	dom.window.dispatchEvent(new dom.window.Event('pagehide'));
	assert.equal(modalConfirm.textContent, 'Add publisher', 'pagehide disarms');
	modalConfirm.click();
	dom.window.dispatchEvent(new dom.window.Event('blur'));
	assert.equal(modalConfirm.textContent, 'Add publisher', 'the window losing focus disarms');

	// 3d. A tap on plain text or background sends no click in iOS Safari: the press itself disarms.
	const dialogCancel = [...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Cancel');
	for (const type of ['pointerdown', 'touchstart']) {
		modalConfirm.click();
		assert.equal(modalConfirm.textContent, 'Confirm');
		fire(modalConfirm, type);
		fire(modalConfirm.nextElementSibling, type);
		assert.equal(modalConfirm.textContent, 'Confirm', `${type} on the pair keeps it armed`);
		// A press on another control waits for that control's click, so the row is not
		// redrawn under the finger.
		fire(dialogCancel, type);
		assert.equal(modalConfirm.textContent, 'Confirm', `${type} on another control waits for its click`);
		fire(dialog, type);
		assert.equal(modalConfirm.textContent, 'Add publisher', `${type} on the dialog's background disarms`);
		assert.equal(dialog.querySelector('.clm-ops-confirm-back'), null);
		assert.ok(doc.querySelector('.clm-ops-dialog-overlay'), 'the dialog stays open');
	}
	modalConfirm.click();
	fire(doc.querySelector('.clm-ops-dialog-overlay'), 'pointerdown');
	assert.equal(modalConfirm.textContent, 'Add publisher', 'a press on the backdrop disarms');

	// 3e. Once disarmed, none of these listeners is left behind.
	fire(doc, 'visibilitychange');
	fire(dialog, 'pointerdown');
	assert.equal(modalConfirm.textContent, 'Add publisher');

	// 4. First Escape inside mountOverlayModal disarms without closing the modal and restores focus.
	modalConfirm.click();
	dom.window.document.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
	assert.equal(modalConfirm.textContent, 'Add publisher', 'Escape disarms confirmButton');
	assert.equal(modalConfirm.classList.contains('clm-ops-confirm-armed'), false);
	assert.equal(dialog.querySelector('.clm-ops-confirm-back'), null, 'the control is removed on Escape');
	assert.equal(dom.window.document.activeElement, modalConfirm, 'focus restored to original button on Escape');
	assert.equal(dialogStatus.textContent, 'Add publisher not confirmed.');
	assert.ok(dom.window.document.querySelector('.clm-ops-dialog-overlay'), 'modal stays open on first Escape');

	// 5. Re-arm and disarm with its own control: removes it, restores focus, announces.
	modalConfirm.click();
	const backBtn2 = modalConfirm.nextElementSibling;
	assert.equal(backBtn2.classList.contains('clm-ops-confirm-back'), true);
	backBtn2.focus();
	assert.equal(modalConfirm.textContent, 'Confirm');
	backBtn2.click();
	assert.equal(modalConfirm.textContent, 'Add publisher');
	assert.equal(dialog.querySelector('.clm-ops-confirm-back'), null);
	assert.equal(dom.window.document.activeElement, modalConfirm, 'focus restored to original button');
	assert.equal(dialogStatus.textContent, 'Add publisher not confirmed.');
	assert.ok(dom.window.document.querySelector('.clm-ops-dialog-overlay'), 'the dialog stays open');

	// 6. Re-arm and click an unrelated control: disarms without stealing focus.
	modalConfirm.click();
	assert.equal(modalConfirm.textContent, 'Confirm');
	firstInput.click();
	assert.equal(modalConfirm.textContent, 'Add publisher', 'clicking unrelated control disarms');
	assert.equal(dialog.querySelector('.clm-ops-confirm-back'), null);

	// 7. Re-arm and call programmatic _disarm(): cleans up the control and listeners without error.
	modalConfirm.click();
	assert.ok(dialog.querySelector('.clm-ops-confirm-back'));
	modalConfirm._disarm();
	assert.equal(modalConfirm.textContent, 'Add publisher');
	assert.equal(dialog.querySelector('.clm-ops-confirm-back'), null);

	// 8. Second Escape (when no confirmButton is armed) closes the modal.
	dom.window.document.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
	assert.equal(dom.window.document.querySelector('.clm-ops-dialog-overlay'), null, 'second Escape closes modal');

	// 9. Arming a second confirmButton disarms the first (Public talks suggestions Accept/Reject).
	const talksCtx = {
		scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
		request: async (method, path) => {
			if (method === 'GET' && path === '/schedule') return { publicTalks: [] };
			if (method === 'GET' && path === '/public-talk-programme') {
				return {
					suggestionsEnabled: true,
					suggestions: [
						{ id: 'sug-1', name: 'Brother Daniel Reyes', currentOutlineIds: [], outlineIds: ['42', '85'] },
					],
					outlines: [
						{ id: '42', number: 42, title: 'Outline 42', retired: false },
						{ id: '85', number: 85, title: 'Outline 85', retired: false },
					],
					localSpeakers: [],
					visitingSpeakers: [],
					awayTalks: [],
				};
			}
			return { ok: true };
		},
		helpers: { showMessage: () => {} },
	};
	await renderOpsSection('talk-details', container, talksCtx);
	await waitFor(() => [...container.querySelectorAll('button')].some((b) => b.textContent === 'Programme'), 'talk-details rendered');
	[...container.querySelectorAll('button')].find((b) => b.textContent === 'Programme').click();
	await waitFor(() => [...container.querySelectorAll('button')].some((b) => b.textContent === 'Accept'), 'programme suggestions rendered');

	const acceptBtn = [...container.querySelectorAll('button')].find((b) => b.textContent === 'Accept');
	const rejectBtn = [...container.querySelectorAll('button')].find((b) => b.textContent === 'Reject');
	acceptBtn.click();
	assert.equal(acceptBtn.textContent, 'Confirm accept');
	assert.equal(acceptBtn.nextElementSibling?.classList.contains('clm-ops-confirm-back'), true);
	assert.equal(acceptBtn.nextElementSibling.textContent, 'Don’t accept', 'the control is named from the armed action');
	// Outside a dialog the announcement comes from the live region on the page.
	const pageStatus = [...doc.body.children].find((el) => el.getAttribute('data-clm-confirm-status') === '1');
	assert.ok(pageStatus, 'the page has a status live region');
	assert.equal(pageStatus.textContent, 'Confirm accept. Activate again to confirm, or activate Don’t accept or press Escape to go back.');
	rejectBtn.click();
	assert.equal(acceptBtn.textContent, 'Accept', 'arming Reject disarms Accept');
	assert.equal(acceptBtn.nextElementSibling?.classList.contains('clm-ops-confirm-back'), false);
	assert.equal(rejectBtn.textContent, 'Confirm reject');
	assert.equal(rejectBtn.nextElementSibling?.classList.contains('clm-ops-confirm-back'), true);
	assert.equal(rejectBtn.nextElementSibling.textContent, 'Don’t reject');
	rejectBtn._disarm();
	assert.equal(rejectBtn.textContent, 'Reject');

	// 10. A section's own button left armed is not armed after the phone was locked.
	acceptBtn.click();
	assert.equal(acceptBtn.textContent, 'Confirm accept');
	setVisibility('hidden');
	fire(doc, 'visibilitychange');
	assert.equal(acceptBtn.textContent, 'Accept');
	assert.equal(container.querySelector('.clm-ops-confirm-back'), null);
	setVisibility('visible');
});

test('Admin openDialog and ops mountOverlayModal expose accessible names, trap Tab/Shift+Tab, toggle inert, and restore focus', async (t) => {
	const liveLinks = structuredClone(connectFixture.overview);
	const harness = await mountOpsShell(t, {
		scopes: ['schedule:read', 'participants:read', 'participants:write'],
		wpRole: 'clm_secretary',
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes: ['schedule:read', 'participants:read', 'participants:write'], wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'connect-links' && method === 'GET') return json(liveLinks);
			return json({}, 404);
		},
	});

	await harness.shell.showTab('connect');
	await waitFor(() => harness.content.textContent.includes('Jordan Ellis'), 'connect links loaded');

	const doc = harness.dom.window.document;
	const createBtn = harness.button('Create a link');
	createBtn.focus();
	createBtn.click();
	await waitFor(() => doc.querySelector('.clm-admin-dialog') !== null, 'admin openDialog mounted');

	const dialog = doc.querySelector('.clm-admin-dialog');
	const heading = dialog.querySelector('h2, h3');
	assert.equal(dialog.getAttribute('role'), 'dialog');
	assert.equal(dialog.getAttribute('aria-modal'), 'true');
	assert.ok(heading?.id, 'heading received a generated ID');
	assert.equal(dialog.getAttribute('aria-labelledby'), heading.id);
	assert.equal(harness.content.hasAttribute('inert'), true, 'background content is inert while openDialog is open');

	// Shift+Tab from heading wraps to last button (Close); Tab from Close wraps to first tabbable control.
	const closeBtn = [...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Close');
	doc.dispatchEvent(new harness.dom.window.KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, cancelable: true }));
	assert.equal(doc.activeElement, closeBtn);
	doc.dispatchEvent(new harness.dom.window.KeyboardEvent('keydown', { key: 'Tab', shiftKey: false, cancelable: true }));
	assert.ok(dialog.contains(doc.activeElement) && doc.activeElement !== closeBtn, 'Tab wrapped to first control inside dialog');

	// Escape closes dialog, restores inert, and returns focus to opener.
	doc.dispatchEvent(new harness.dom.window.KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));
	assert.equal(doc.querySelector('.clm-admin-dialog'), null);
	assert.equal(harness.content.hasAttribute('inert'), false);
	assert.equal(doc.activeElement, createBtn);

	// Now test admin-web-ops mountOverlayModal wired via ctx.helpers.mountAccessibleModal.
	const { renderOpsSection } = await import('../assets/admin-web-ops.mjs');
	const { mountAccessibleModal } = await import('../assets/participant-web-core-v1.mjs');
	const opsHost = doc.createElement('div');
	harness.content.replaceChildren(opsHost);
	await renderOpsSection('directory', opsHost, {
		scopes: ['participants:read', 'participants:write'],
		profile: null,
		request: async () => ({
			participants: [],
			groups: [{ id: 1, label: 'Group 1' }],
		}),
		helpers: {
			showMessage: () => {},
			mountAccessibleModal,
		},
	});
	await waitFor(() => [...opsHost.querySelectorAll('button')].some((b) => b.textContent === 'Add publisher'), 'directory Add publisher button');
	const addPubBtn = [...opsHost.querySelectorAll('button')].find((b) => b.textContent === 'Add publisher');
	addPubBtn.focus();
	addPubBtn.click();
	await waitFor(() => doc.querySelector('.clm-ops-dialog') !== null, 'ops modal mounted');

	const opsDialog = doc.querySelector('.clm-ops-dialog');
	const opsOverlay = doc.querySelector('.clm-ops-dialog-overlay');
	const opsHeading = opsDialog.querySelector('.clm-ops-dialog-title');
	const shellMain = doc.querySelector('main.clm-participant-shell');
	assert.equal(opsDialog.getAttribute('role'), 'dialog');
	assert.equal(opsDialog.getAttribute('aria-modal'), 'true');
	assert.ok(opsHeading?.id);
	assert.equal(opsDialog.getAttribute('aria-labelledby'), opsHeading.id);
	assert.equal(shellMain.hasAttribute('inert'), true, 'shell main is inert while ops modal is open');

	// Shift+Tab from first input wraps to last control inside ops dialog.
	const opsCancelBtn = [...opsDialog.querySelectorAll('button')].find((b) => b.textContent === 'Cancel');
	doc.dispatchEvent(new harness.dom.window.KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, cancelable: true }));
	assert.equal(doc.activeElement, opsCancelBtn);

	// Escape closes ops dialog, clears inert, and restores focus to Add publisher.
	doc.dispatchEvent(new harness.dom.window.KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));
	assert.equal(doc.querySelector('.clm-ops-dialog'), null);
	assert.equal(shellMain.hasAttribute('inert'), false);
	assert.equal(doc.activeElement, addPubBtn);

	// clm-ops-dialog-dismiss tears down ops modal and clears inert without restoring focus.
	addPubBtn.click();
	await waitFor(() => doc.querySelector('.clm-ops-dialog-overlay') !== null, 'ops modal reopened');
	const reopenedOverlay = doc.querySelector('.clm-ops-dialog-overlay');
	assert.equal(shellMain.hasAttribute('inert'), true);
	reopenedOverlay.dispatchEvent(new harness.dom.window.CustomEvent('clm-ops-dialog-dismiss'));
	assert.equal(doc.querySelector('.clm-ops-dialog-overlay'), null);
	assert.equal(shellMain.hasAttribute('inert'), false);
	assert.notEqual(doc.activeElement, addPubBtn);
	assert.ok(opsOverlay);

	// An iPhone gives a tapped button no focus, so the search field still has it when the dialog
	// opens. Cancel must not send the focus (and the keyboard) back to the search field.
	const search = opsHost.querySelector('input[type="search"]');
	search.focus();
	addPubBtn.click();
	await waitFor(() => doc.querySelector('.clm-ops-dialog') !== null, 'ops modal opened from a tap');
	let searchFocused = 0;
	search.addEventListener('focus', () => { searchFocused += 1; });
	[...doc.querySelector('.clm-ops-dialog').querySelectorAll('button')].find((b) => b.textContent === 'Cancel').click();
	assert.equal(doc.querySelector('.clm-ops-dialog'), null);
	assert.equal(searchFocused, 0, 'the search field is not given the focus');
	assert.notEqual(doc.activeElement, search);
});

test('a dialog of the shell and a dialog of a section never make each other inert', async (t) => {
	const liveLinks = structuredClone(connectFixture.overview);
	const scopes = ['schedule:read', 'participants:read', 'participants:write'];
	const harness = await mountOpsShell(t, {
		scopes,
		wpRole: 'clm_secretary',
		fetchHandler: async ({ route, method }) => {
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes, wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'connect-links' && method === 'GET') return json(liveLinks);
			return json({}, 404);
		},
	});
	await harness.shell.showTab('connect');
	await waitFor(() => harness.content.textContent.includes('Jordan Ellis'), 'connect links loaded');
	const doc = harness.dom.window.document;
	const { renderOpsSection } = await import('../assets/admin-web-ops.mjs');
	// One core for both, as on the page: the shell hands the section its own controller.
	const { mountAccessibleModal } = await harness.loadCore();
	// A section's own page, beside the shell's content (as Pioneer hours is drawn over a tab).
	const opsHost = doc.createElement('div');
	harness.content.parentNode.append(opsHost);
	await renderOpsSection('directory', opsHost, {
		scopes: ['participants:read', 'participants:write'],
		profile: null,
		request: async () => ({ participants: [], groups: [{ id: 1, label: 'Group 1' }] }),
		helpers: { showMessage: () => {}, mountAccessibleModal },
	});
	const addPubBtn = () => [...opsHost.querySelectorAll('button')].find((b) => b.textContent === 'Add publisher');
	await waitFor(() => addPubBtn() !== undefined, 'directory Add publisher button');
	const hidden = (node) => node.closest('[inert],[aria-hidden="true"]') !== null;
	const shellDialog = () => doc.querySelector('.clm-admin-dialog');
	const sectionDialog = () => doc.querySelector('.clm-ops-dialog');
	const escape = () => doc.dispatchEvent(new harness.dom.window.KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));

	// The section's dialog (on the page itself) first, then the shell's (in the panel).
	addPubBtn().click();
	await waitFor(() => sectionDialog() !== null, 'section dialog');
	harness.button('Create a link').click();
	await waitFor(() => shellDialog() !== null, 'shell dialog over the section dialog');
	assert.equal(hidden(shellDialog()), false, 'the shell dialog can be used');
	assert.equal(hidden(sectionDialog()), false, 'the section dialog under it is not made inert');
	assert.equal(hidden(opsHost), true, 'the page behind both is inert');
	escape();
	assert.equal(shellDialog(), null, 'Escape closes the one on top');
	assert.equal(hidden(sectionDialog()), false, 'the section dialog can be used again');
	assert.equal(hidden(opsHost), true);
	escape();
	assert.equal(sectionDialog(), null);
	assert.equal(doc.querySelector('[inert]'), null, 'nothing is left inert');

	// The other way round.
	harness.button('Create a link').click();
	await waitFor(() => shellDialog() !== null, 'shell dialog');
	addPubBtn().click();
	await waitFor(() => sectionDialog() !== null, 'section dialog over the shell dialog');
	assert.equal(hidden(sectionDialog()), false, 'the section dialog can be used');
	assert.equal(hidden(shellDialog()), false, 'the shell dialog under it is not made inert');
	assert.equal(hidden(opsHost), true);
	escape();
	assert.equal(sectionDialog(), null, 'Escape closes the one on top');
	assert.equal(hidden(shellDialog()), false, 'the shell dialog can be used again');
	assert.equal(hidden(harness.content), true, 'the page behind it is still inert');
	escape();
	assert.equal(shellDialog(), null);
	assert.equal(doc.querySelector('[inert]'), null, 'nothing is left inert');
});

test('on the shared modal controller the first Escape only takes an armed first tap back, and a dialog that closes leaves nothing armed', async (t) => {
	const { renderOpsSection } = await import('../assets/admin-web-ops.mjs');
	const dom = new JSDOM('<!doctype html><main id="page"><div id="ops-root"></div></main>', { url: `${origin}/clm/app/` });
	const previous = new Map();
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Element: dom.window.Element,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		KeyboardEvent: dom.window.KeyboardEvent,
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	t.after(() => {
		for (const [name, descriptor] of previous.entries()) {
			if (descriptor) Object.defineProperty(globalThis, name, descriptor);
			else delete globalThis[name];
		}
		dom.window.close();
	});
	const { mountAccessibleModal, dialogTabbableElements } = await import('../assets/participant-web-core-v1.mjs');
	const doc = dom.window.document;
	const page = doc.getElementById('page');
	const container = doc.getElementById('ops-root');
	const fire = (target, type) => target.dispatchEvent(new dom.window.Event(type, { bubbles: true, cancelable: true }));
	const key = (target, name, bubbles = true) => {
		const event = new dom.window.KeyboardEvent('keydown', { key: name, bubbles, cancelable: true });
		target.dispatchEvent(event);
		return event;
	};
	let mounts = 0;
	const ctx = {
		scopes: ['participants:read', 'participants:write'],
		request: async (method, path) => {
			if (method === 'GET' && path === '/participants') {
				return {
					groups: [{ id: 1, label: 'Group 1' }],
					participants: [
						{ id: 10, firstName: 'Jordan', lastName: 'Ellis', displayName: 'Jordan Ellis', groupId: 1, gender: 'M', active: true },
					],
				};
			}
			return { ok: true };
		},
		helpers: {
			showMessage: () => {},
			mountAccessibleModal: (options) => {
				mounts += 1;
				return mountAccessibleModal(options);
			},
		},
	};
	await renderOpsSection('roster', container, ctx);
	const opener = () => [...container.querySelectorAll('button')].find((b) => b.textContent === 'Add publisher');
	await waitFor(() => opener() !== undefined, 'roster rendered');
	const overlayNow = () => doc.querySelector('.clm-ops-dialog-overlay');
	const open = async () => {
		opener().focus();
		opener().click();
		await waitFor(() => overlayNow() !== null, 'Add publisher dialog opened');
		const dialog = doc.querySelector('.clm-ops-dialog');
		return {
			overlay: overlayNow(),
			dialog,
			confirm: [...dialog.querySelectorAll('button')].find((b) => b.classList.contains('clm-ops-confirm')),
			status: dialog.querySelector('[data-clm-confirm-status="1"]'),
		};
	};
	const pageStatuses = () => [...doc.body.children].filter((el) => el.getAttribute('data-clm-confirm-status') === '1');

	// The dialog went through the shared controller: named, modal, the page behind it inert,
	// and its live region is in it before anything is armed.
	let d = await open();
	assert.equal(mounts, 1, 'the dialog is mounted by the shared controller');
	assert.equal(d.dialog.getAttribute('aria-modal'), 'true');
	assert.ok(d.dialog.getAttribute('aria-labelledby'));
	assert.equal(page.hasAttribute('inert'), true, 'the page behind the dialog is inert');
	assert.ok(d.status, 'the live region is in the dialog from the start');
	assert.equal(d.status.parentNode, d.dialog);
	assert.equal(d.status.getAttribute('aria-live'), 'polite');
	assert.equal(d.status.textContent, '');

	// Armed: its own control is one of the dialog's Tab stops, right after the armed button.
	d.confirm.click();
	assert.equal(d.confirm.textContent, 'Confirm');
	const back = d.confirm.nextElementSibling;
	assert.equal(back.classList.contains('clm-ops-confirm-back'), true);
	const stops = dialogTabbableElements(d.dialog);
	assert.equal(stops[stops.indexOf(d.confirm) + 1], back, 'the control is in the Tab trap, after the armed button');
	back.focus();
	assert.equal(key(back, 'Tab').defaultPrevented, false, 'Tab moves on from it as from any control in the dialog');
	assert.equal(d.confirm.textContent, 'Confirm', 'Tab on its own control keeps it armed');
	assert.equal(d.status.textContent, 'Confirm. Activate again to confirm, or activate Don’t add or press Escape to go back.');

	// The first Escape only takes the first tap back. The controller does not see that Escape.
	const first = key(back, 'Escape');
	assert.equal(first.defaultPrevented, true);
	assert.equal(d.confirm.textContent, 'Add publisher', 'the first Escape disarms');
	assert.equal(d.dialog.querySelector('.clm-ops-confirm-back'), null);
	assert.equal(overlayNow(), d.overlay, 'the dialog stays open on the first Escape');
	assert.equal(page.hasAttribute('inert'), true);
	assert.equal(doc.activeElement, d.confirm, 'the focus goes to the button that was armed');
	assert.equal(d.status.textContent, 'Add publisher not confirmed.');

	// The same when the key event is the document's own.
	d.confirm.click();
	key(doc, 'Escape', false);
	assert.equal(d.confirm.textContent, 'Add publisher');
	assert.equal(overlayNow(), d.overlay, 'still open');

	// The next Escape dismisses the dialog, once, and the controller gives the focus back.
	key(d.confirm, 'Escape');
	assert.equal(overlayNow(), null, 'the next Escape closes the dialog');
	assert.equal(page.hasAttribute('inert'), false);
	assert.equal(doc.activeElement, opener(), 'the focus is back on the button that opened it');
	key(doc.body, 'Escape');

	// Closed while armed by the shell (an alert opening the Inbox): disarmed, nothing said,
	// no focus moved by it.
	d = await open();
	d.confirm.click();
	d.confirm.focus();
	assert.equal(d.confirm.textContent, 'Confirm');
	d.overlay.dispatchEvent(new dom.window.CustomEvent('clm-ops-dialog-dismiss'));
	assert.equal(overlayNow(), null);
	assert.equal(d.confirm.textContent, 'Add publisher', 'closing the dialog disarms');
	assert.equal(d.confirm.classList.contains('clm-ops-confirm-armed'), false);
	assert.equal(d.dialog.querySelector('.clm-ops-confirm-back'), null);
	assert.equal(d.status.textContent, '', 'nothing is announced for a dialog that closed');
	for (const line of pageStatuses()) assert.equal(line.textContent, '', 'nor on the page');
	assert.notEqual(doc.activeElement, opener(), 'the focus is not sent to the opener');
	assert.notEqual(doc.activeElement, d.confirm);
	assert.equal(page.hasAttribute('inert'), false);

	// Closed while armed because the overlay was taken off the page: the controller finds
	// that on the next key, and nothing stays armed. Another button can be armed after it.
	d = await open();
	d.confirm.click();
	d.overlay.remove();
	key(doc.body, 'Escape');
	assert.equal(d.confirm.textContent, 'Add publisher', 'a dialog taken off the page leaves nothing armed');
	assert.equal(d.status.textContent, '');
	for (const line of pageStatuses()) assert.equal(line.textContent, '');
	assert.equal(page.hasAttribute('inert'), false);

	// A press on the inert page behind the dialog lands on the page itself (or on <body>):
	// it still takes the first tap back, and the dialog stays open.
	d = await open();
	for (const target of [doc.body, page, container]) {
		d.confirm.click();
		assert.equal(d.confirm.textContent, 'Confirm');
		fire(target, 'pointerdown');
		assert.equal(d.confirm.textContent, 'Add publisher', 'a press outside the dialog disarms');
		assert.equal(overlayNow(), d.overlay, 'and leaves the dialog open');
		assert.equal(d.status.textContent, 'Add publisher not confirmed.');
	}

	// The controller gives the dialog and its heading tabindex="-1" to hold the focus. A tap
	// on them sends no click in iOS Safari, so the press itself takes the first tap back;
	// a press on a real control still waits for that control's click.
	const title = d.dialog.querySelector('.clm-ops-dialog-title');
	assert.equal(d.dialog.getAttribute('tabindex'), '-1');
	for (const target of [d.dialog, title]) {
		d.confirm.click();
		fire(target, 'touchstart');
		assert.equal(d.confirm.textContent, 'Add publisher', 'a press on the dialog or its heading disarms');
		assert.equal(overlayNow(), d.overlay);
	}
	d.confirm.click();
	fire([...d.dialog.querySelectorAll('button')].find((b) => b.textContent === 'Cancel'), 'touchstart');
	assert.equal(d.confirm.textContent, 'Confirm', 'a press on another control waits for its click');

	// A click on the backdrop takes the first tap back and (nothing typed yet) closes the dialog.
	d.overlay.click();
	assert.equal(d.confirm.textContent, 'Add publisher');
	assert.equal(overlayNow(), null);
	assert.equal(page.hasAttribute('inert'), false);
	assert.equal(doc.querySelector('[inert]'), null, 'nothing is left inert');

	// The same on a page whose shell hands the section no controller (an older cached shell).
	await renderOpsSection('roster', container, { ...ctx, helpers: { showMessage: () => {} } });
	await waitFor(() => opener() !== undefined, 'roster rendered again');
	const mountsBefore = mounts;
	d = await open();
	assert.equal(mounts, mountsBefore, 'this dialog did not go through the shared controller');
	assert.equal(d.dialog.getAttribute('aria-modal'), 'true');
	assert.ok(d.status, 'its live region is there from the start too');
	d.confirm.click();
	key(d.confirm, 'Escape');
	assert.equal(d.confirm.textContent, 'Add publisher');
	assert.equal(overlayNow(), d.overlay, 'the first Escape leaves the dialog open');
	d.confirm.click();
	d.confirm.focus();
	d.overlay.dispatchEvent(new dom.window.CustomEvent('clm-ops-dialog-dismiss'));
	assert.equal(overlayNow(), null);
	assert.equal(d.confirm.textContent, 'Add publisher', 'closing the dialog disarms');
	assert.equal(d.dialog.querySelector('.clm-ops-confirm-back'), null);
	assert.equal(d.status.textContent, '');
	for (const line of pageStatuses()) assert.equal(line.textContent, '');
	assert.notEqual(doc.activeElement, opener());
	d = await open();
	key(d.confirm, 'Escape');
	assert.equal(overlayNow(), null, 'with nothing armed Escape closes the dialog');
	assert.equal(doc.activeElement, opener(), 'and the focus is back on the button that opened it');
});
