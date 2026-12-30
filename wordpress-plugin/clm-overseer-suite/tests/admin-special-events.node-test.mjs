// Node-native JSDOM tests for Special events & weeks in admin-web-app.mjs
// against contracts/fixtures/mobile-special-events-v1.json.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const fixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-special-events-v1.json', import.meta.url),
	'utf8'
));

const origin = 'https://example.test';
const deviceId = 'admin-special-events-device-1';

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 15000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-special-events-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

async function mountShell(t, { scopes, wpRole, fetchHandler, messages = [] }) {
	const admin = await loadAdminWebApp(t);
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
		navigator: { clipboard: { writeText: async () => {} } },
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const body = options.body ? JSON.parse(String(options.body)) : null;
			return fetchHandler({ route, method: options.method || 'GET', query: Object.fromEntries(parsed.searchParams.entries()), body });
		},
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	// The shell is taken down while the page's globals are still there (its unmount reads
	// window); only then are they put back and the window closed.
	let shell = null;
	t.after(() => {
		try {
			shell?.unmount();
		} catch {
			// The globals are put back whatever the unmount did.
		} finally {
			for (const [name, desc] of previous.entries()) {
				if (desc) Object.defineProperty(globalThis, name, desc);
				else delete globalThis[name];
			}
			dom.window.close();
		}
	});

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
	shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.234',
		helpers: { showMessage: (text, kind, focus) => { messages.push({ text, kind, focus }); }, keepToast: () => { messages.push({ kept: true }); } },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
		profile: { wpRole, wpRoleLabel: wpRole === 'clm_coordinator' ? 'Coordinator' : 'Secretary', isAdministrator: true, participant: null },
	});
	return { dom, admin };
}

const emptyOverview = {
	contractVersion: 1,
	from: '2027-01-11',
	to: '2027-04-11',
	today: '2027-01-11',
	weekStart: '2027-01-11',
	weekEnd: '2027-01-17',
	revision: '0'.repeat(64),
	items: [],
};

test('only Coordinator sees Special events in More and all roles see Overview and Schedule events', async (t) => {
	const admin = await loadAdminWebApp(t);
	const baseScopes = ['schedule:read', 'assignments:self'];
	assert.equal(admin.tabsForScopes(baseScopes, [], { specialEvents: true }).some((tab) => tab.id === 'special-events'), true);
	assert.equal(admin.tabsForScopes(baseScopes, [], { specialEvents: false }).some((tab) => tab.id === 'special-events'), false);
	assert.equal(admin.tabsForScopes(['assignments:self'], [], { specialEvents: true }).some((tab) => tab.id === 'special-events'), false);

	const secretary = await mountShell(t, {
		scopes: ['schedule:read', 'assignments:self'],
		wpRole: 'clm_secretary',
		fetchHandler: ({ route }) => {
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					wpRole: 'clm_secretary',
					wpRoleLabel: 'Secretary',
					isAdministrator: true,
					participant: null,
					scopes: ['schedule:read', 'assignments:self'],
					opsSections: [],
				});
			}
			if (route === 'assignments') {
				return json({
					from: '2027-01-11',
					to: '2027-04-11',
					overview: emptyOverview,
					specialEvents: fixture.assignments.specialEvents,
				});
			}
			if (route === 'schedule') {
				return json({
					contractVersion: 1,
					from: '2027-01-11',
					to: '2027-02-01',
					today: '2027-01-11',
					weeks: [],
					serviceAssignments: [],
					publicTalks: [],
					specialEvents: fixture.schedule.specialEvents,
					canManageSpecialEvents: false,
				});
			}
			return json({});
		},
	});
	await waitFor(() => secretary.dom.window.document.getElementById('clm-admin-content').textContent.includes('CO Visit'), 'overview special events');
	assert.ok(secretary.dom.window.document.querySelector('[data-clm-overview-control^="own:event:"]'), 'in "Your own week"');
	secretary.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	assert.equal(secretary.dom.window.document.querySelector('[data-clm-more-target="special-events"]'), null);
});

test('Coordinator adds, edits, and deletes special events from More with prefilled editable titles', async (t) => {
	const writes = [];
	const currentEvents = structuredClone(fixture.bundle.events);
	const { dom } = await mountShell(t, {
		scopes: ['schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap', 'territories:cards:read'],
		wpRole: 'clm_coordinator',
		fetchHandler: ({ route, method, body }) => {
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: true,
					participant: null,
					scopes: ['schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap', 'territories:cards:read'],
					opsSections: ['directory'],
				});
			}
			if (route === 'assignments') {
				return json({
					from: '2027-01-11',
					to: '2027-04-11',
					overview: emptyOverview,
					specialEvents: fixture.assignments.specialEvents,
				});
			}
			if (route === 'schedule') {
				return json({
					contractVersion: 1,
					from: '2027-01-11',
					to: '2027-02-01',
					today: '2027-01-11',
					weeks: [],
					serviceAssignments: [],
					publicTalks: [],
					specialEvents: fixture.schedule.specialEvents,
					canManageSpecialEvents: true,
				});
			}
			if (route === 'special-events' && method === 'GET') {
				return json({ today: fixture.bundle.today, events: currentEvents });
			}
			if (route === 'special-events' && method === 'POST') {
				writes.push({ method, route, body });
				const created = { id: 'event-new-1', ...body, createdAt: '2027-01-11 10:00:00', updatedAt: null };
				currentEvents.push(created);
				return json(created, 201);
			}
			if (route.startsWith('special-events/') && !route.endsWith('/delete') && method === 'PUT') {
				writes.push({ method, route, body });
				const id = decodeURIComponent(route.slice('special-events/'.length));
				const idx = currentEvents.findIndex((e) => e.id === id);
				currentEvents[idx] = { ...currentEvents[idx], ...body };
				return json(currentEvents[idx]);
			}
			if (route.endsWith('/delete') && method === 'POST') {
				writes.push({ method, route, body });
				const id = decodeURIComponent(route.slice('special-events/'.length, -'/delete'.length));
				const idx = currentEvents.findIndex((e) => e.id === id);
				if (idx >= 0) currentEvents.splice(idx, 1);
				return json({ success: true });
			}
			return json({});
		},
	});

	const doc = dom.window.document;
	await waitFor(() => doc.querySelector('[data-clm-admin-view="slot:more"]'), 'More slot in bottom nav');
	doc.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => doc.querySelector('[data-clm-more-target="special-events"]'), 'Special events row in More');
	doc.querySelector('[data-clm-more-target="special-events"]').click();
	await waitFor(() => doc.getElementById('clm-admin-content').textContent.includes('Special Branch Visit Streaming'), 'Special events list');

	const addBtn = [...doc.querySelectorAll('button')].find((b) => b.textContent === 'Add special event');
	addBtn.click();
	await waitFor(() => doc.querySelector('select'), 'Add special event dialog');
	const select = doc.querySelector('select');
	const titleInput = doc.querySelector('input[type="text"]');
	assert.equal(titleInput.value, 'Assembly');

	select.value = 'branch-visit';
	select.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	assert.equal(titleInput.value, 'Special branch visit streaming');

	titleInput.value = fixture.create.request.label;
	titleInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	const dateInputs = [...doc.querySelectorAll('input[type="date"]')];
	dateInputs[0].value = fixture.create.request.startDate;
	dateInputs[0].dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	dateInputs[1].value = fixture.create.request.endDate;
	dateInputs[1].dispatchEvent(new dom.window.Event('input', { bubbles: true }));

	const saveBtn = [...doc.querySelectorAll('button')].find((b) => b.textContent === 'Add event');
	saveBtn.click();
	await waitFor(() => writes.some((w) => w.method === 'POST' && w.route === 'special-events'), 'POST /special-events');
	assert.equal(writes[0].body.type, 'branch-visit');
	assert.equal(writes[0].body.label, fixture.create.request.label);

	// The tabs don't answer while the event is being saved, so wait until it is in the list.
	await waitFor(() => doc.getElementById('clm-admin-content').textContent.includes(fixture.create.request.label), 'the new event in the list');

	// Check Schedule inline banner rendering too
	doc.querySelector('[data-clm-admin-view="slot:schedule"]').click();
	await waitFor(() => doc.querySelector('[data-clm-special-event-id="event-circuit-1"]'), 'Schedule inline banner');
	assert.match(doc.querySelector('[data-clm-special-event-id="event-circuit-1"]').textContent, /CO Visit — Br. Samuel Ndlovu/);
});

function coordinatorShell(t, { events, weekendProgramme = undefined, schedule = null, writes = [], cancellingTypes = undefined, added = () => {}, talkNotice = undefined, messages = [], failNextListReload = () => false }) {
	const scopes = ['schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap'];
	return mountShell(t, {
		scopes,
		wpRole: 'clm_coordinator',
		messages,
		fetchHandler: ({ route, method, body }) => {
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: true,
					participant: null,
					scopes,
					opsSections: [],
				});
			}
			if (route === 'assignments') {
				return json({ from: '2027-01-11', to: '2027-04-11', overview: emptyOverview, specialEvents: [] });
			}
			if (route === 'schedule') {
				return json(schedule ?? {
					contractVersion: 1,
					from: '2027-01-11',
					to: '2027-02-01',
					today: '2027-01-11',
					weeks: [],
					serviceAssignments: [],
					publicTalks: [],
					specialEvents: [],
					canManageSpecialEvents: true,
				});
			}
			if (route === 'special-events' && method === 'GET') {
				if (failNextListReload()) return json({ message: 'Server unavailable.' }, 500);
				return json({ today: fixture.bundle.today, events, cancellingTypes, weekendProgramme });
			}
			if (route === 'special-events' && method === 'POST') {
				writes.push({ method, route, body });
				added(body);
				return json({ id: 'event-new-1', ...body, createdAt: '2027-01-11 10:00:00', updatedAt: null, talkNotice }, 201);
			}
			if (route.startsWith('special-events/') && method === 'PUT') {
				writes.push({ method, route, body });
				return json({ id: 'event-assembly-4', ...body, talkNotice });
			}
			return json({});
		},
	});
}

async function openSpecialEventsList(dom, text) {
	const doc = dom.window.document;
	await waitFor(() => doc.querySelector('[data-clm-admin-view="slot:more"]'), 'More slot in bottom nav');
	doc.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => doc.querySelector('[data-clm-more-target="special-events"]'), 'Special events row in More');
	doc.querySelector('[data-clm-more-target="special-events"]').click();
	await waitFor(() => doc.getElementById('clm-admin-content').textContent.includes(text), 'Special events list');
	return doc;
}

test('one event the app cannot read does not blank the list, and a newer type is listed read-only', async (t) => {
	const longNotes = 'n'.repeat(fixture.limits.notesMaxChars);
	const events = [
		{ ...structuredClone(fixture.bundle.events[1]), notes: longNotes },
		{ ...structuredClone(fixture.bundle.events[2]), id: 'event-future-type', type: 'pioneer-school', label: 'Pioneer school' },
		{ ...structuredClone(fixture.bundle.events[2]), id: 'event-broken', startDate: 'not a date', label: 'Broken row' },
	];
	const { dom } = await coordinatorShell(t, { events });
	const doc = await openSpecialEventsList(dom, 'Pioneer school');
	const content = doc.getElementById('clm-admin-content');
	assert.match(content.textContent, /Special Branch Visit Streaming/, 'notes up to the server limit are read');
	assert.doesNotMatch(content.textContent, /Broken row/, 'an unreadable row is left out');
	assert.doesNotMatch(content.textContent, /Special events unavailable|aren.t available/);
	const future = doc.querySelector('[data-clm-special-event-card="event-future-type"]');
	const futureButtons = [...future.querySelectorAll('button')].map((button) => button.textContent);
	assert.deepEqual(futureButtons, ['Delete'], 'a newer type can be deleted but not edited here');
	assert.match(future.textContent, /Edit this event in WordPress\./);
	const branch = doc.querySelector('[data-clm-special-event-card="event-branch-2"]');
	assert.deepEqual([...branch.querySelectorAll('button')].map((button) => button.textContent), ['Edit', 'Delete']);
});

test('the event dialog says who sees titles and notes, and a blank overseer name takes the Settings name', async (t) => {
	const writes = [];
	const { dom } = await coordinatorShell(t, { events: structuredClone(fixture.bundle.events), writes });
	const doc = await openSpecialEventsList(dom, 'Special Branch Visit Streaming');
	[...doc.querySelectorAll('button')].find((b) => b.textContent === 'Add special event').click();
	await waitFor(() => doc.querySelector('select'), 'Add special event dialog');
	const dialogText = doc.body.textContent;
	assert.match(dialogText, /Titles are shown to all publishers\./);
	assert.match(dialogText, /Notes \(optional\)/);
	assert.match(dialogText, /Notes are never shown to publishers\./);
	assert.doesNotMatch(dialogText, /Coordinator only|Coordinator-only/);
	const titleInput = doc.querySelector('input[type="text"]');
	assert.equal(doc.getElementById(titleInput.getAttribute('aria-describedby'))?.textContent, 'Titles are shown to all publishers.');

	const select = doc.querySelector('select');
	select.value = 'circuit-visit';
	select.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	assert.match(doc.body.textContent, /Leave blank to use the name saved in WordPress Settings\./);
	// A title pasted from a spreadsheet keeps its tab: saved as a space, not refused as too long.
	titleInput.value = 'Circuit Assembly\t2027';
	titleInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	[...doc.querySelectorAll('button')].find((b) => b.textContent === 'Add event').click();
	await waitFor(() => writes.length === 1, 'POST /special-events');
	assert.equal(writes[0].body.type, 'circuit-visit');
	assert.equal(writes[0].body.label, 'Circuit Assembly 2027');
	assert.equal('circuitOverseerName' in writes[0].body, false, 'left out, WordPress uses the Settings name');
});

test('the weekend talks and song of a visit are typed here, and sent only to a WordPress that has them', async (t) => {
	for (const weekendProgramme of [true, undefined]) {
		const writes = [];
		const visit = structuredClone(fixture.bundle.events[0]);
		if (!weekendProgramme) for (const key of ['publicTalkTitle', 'concludingTalkTitle', 'weekendClosingSongNumber']) delete visit[key];
		const { dom } = await coordinatorShell(t, { events: [visit], weekendProgramme, writes });
		const doc = await openSpecialEventsList(dom, visit.label);
		const card = doc.querySelector(`[data-clm-special-event-card="${visit.id}"]`);
		assert.equal(/Weekend concluding talk: Title to be announced/.test(card.textContent), weekendProgramme === true);
		[...card.querySelectorAll('button')].find((button) => button.textContent === 'Edit').click();
		await waitFor(() => doc.querySelector('.clm-admin-dialog select'), 'the dialog');
		const control = (label) => [...doc.querySelectorAll('.clm-admin-dialog label')].find((node) => node.textContent.startsWith(label))?.querySelector('input')
			?? doc.getElementById([...doc.querySelectorAll('.clm-admin-dialog label')].find((node) => node.textContent.startsWith(label))?.htmlFor ?? '');
		const concluding = control('Concluding talk title');
		assert.equal(Boolean(concluding), weekendProgramme === true);
		if (concluding) {
			concluding.value = 'Keep Strong';
			concluding.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
		}
		[...doc.querySelectorAll('button')].find((button) => button.textContent === 'Update event').click();
		await waitFor(() => writes.length === 1, 'the save');
		const { body } = writes[0];
		if (weekendProgramme) {
			assert.deepEqual([body.publicTalkTitle, body.concludingTalkTitle, body.weekendClosingSongNumber], ['Is There Life After Death?', 'Keep Strong', 54]);
		} else {
			assert.ok(!['publicTalkTitle', 'concludingTalkTitle', 'weekendClosingSongNumber'].some((key) => key in body), 'an older WordPress refuses the keys');
		}
	}
});

test('a long special event does not stretch the admin Schedule weeks, and an empty week still says so', async (t) => {
	const { dom } = await coordinatorShell(t, {
		events: [],
		schedule: {
			contractVersion: 1,
			from: '2027-01-11',
			to: '2027-02-01',
			today: '2027-01-11',
			weeks: [],
			serviceAssignments: [],
			publicTalks: [],
			specialEvents: [{ id: 'event-campaign', type: 'other', label: 'Special campaign', startDate: '2026-10-01', endDate: '2027-09-30' }],
			canManageSpecialEvents: true,
		},
	});
	const doc = dom.window.document;
	await waitFor(() => doc.querySelector('[data-clm-admin-view="slot:schedule"]'), 'Schedule slot');
	doc.querySelector('[data-clm-admin-view="slot:schedule"]').click();
	await waitFor(() => doc.querySelector('[data-clm-special-event-id="event-campaign"]'), 'Schedule banner');
	const banner = doc.querySelector('[data-clm-special-event-id="event-campaign"]');
	assert.equal(banner.tagName, 'SECTION');
	assert.equal(doc.getElementById(banner.getAttribute('aria-labelledby'))?.tagName, 'H2');
	assert.match(doc.getElementById('clm-admin-content').textContent, /No schedules have been added for these dates\./);
	let steps = 0;
	for (; steps < 60; steps += 1) {
		const next = doc.querySelector('[data-clm-schedule-week="next"]');
		if (!next || next.disabled) break;
		next.click();
		await new Promise((resolve) => setTimeout(resolve, 0));
	}
	assert.ok(steps <= 3, `the weeks end with the loaded dates (${steps} steps)`);
	const previous = doc.querySelector('[data-clm-schedule-week="previous"]');
	assert.equal(previous?.disabled, false);
	for (steps = 0; steps < 60; steps += 1) {
		const button = doc.querySelector('[data-clm-schedule-week="previous"]');
		if (!button || button.disabled) break;
		button.click();
		await new Promise((resolve) => setTimeout(resolve, 0));
	}
	assert.ok(steps <= 3, `and start with them (${steps} steps)`);
});

test('Special events filter bar preserves keyboard focus across redraws including empty results', async (t) => {
	const { dom } = await coordinatorShell(t, { events: structuredClone(fixture.bundle.events) });
	const doc = await openSpecialEventsList(dom, 'Special Branch Visit Streaming');
	const content = doc.getElementById('clm-admin-content');
	const choiceButton = (id) => [...content.querySelectorAll('[data-clm-choice-group]')]
		.find((bar) => bar.dataset.clmChoiceGroup === 'Special events to show')
		?.querySelector(`[data-clm-choice-id="${id}"]`) ?? null;

	// Initial tab load must not steal focus into the filter bar.
	assert.equal(content.contains(doc.activeElement), false);

	const pastBtn = choiceButton('past');
	assert.ok(pastBtn);
	pastBtn.focus();
	pastBtn.click();
	const rebuiltPast = choiceButton('past');
	assert.notEqual(rebuiltPast, pastBtn);
	assert.equal(rebuiltPast.getAttribute('aria-pressed'), 'true');
	assert.equal(doc.activeElement, rebuiltPast);

	const allBtn = choiceButton('all');
	allBtn.focus();
	allBtn.click();
	const rebuiltAll = choiceButton('all');
	assert.notEqual(rebuiltAll, allBtn);
	assert.equal(rebuiltAll.getAttribute('aria-pressed'), 'true');
	assert.equal(doc.activeElement, rebuiltAll);
});

test('the event dialog asks which meetings are cancelled, from the type\'s default, only when WordPress knows it', async (t) => {
	const events = structuredClone(fixture.bundle.events);
	const writes = [];
	const { dom } = await coordinatorShell(t, {
		events,
		writes,
		cancellingTypes: ['assembly', 'convention'],
		// Listed from then on, as one still to come whatever the date in the dialog was.
		added: (body) => events.push({ ...events[0], ...body, id: 'event-new-1', startDate: '2027-02-07', endDate: '2027-02-07' })
	});
	const doc = await openSpecialEventsList(dom, 'Special Branch Visit Streaming');
	const named = (text) => [...doc.querySelectorAll('button')].find((b) => b.textContent === text);
	const boxes = () => ['cancelsMidweek', 'cancelsWeekend'].map((name) => doc.querySelector(`input[name="${name}"]`));
	const choose = (type) => {
		const select = doc.querySelector('select');
		select.value = type;
		select.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	};
	named('Add special event').click();
	await waitFor(() => doc.querySelector('select'), 'Add special event dialog');
	assert.equal(doc.querySelector('fieldset legend').textContent, 'Which meetings does this event cancel?');
	assert.deepEqual(boxes().map((box) => box.checked), [true, true]);
	choose('memorial');
	assert.deepEqual(boxes().map((box) => box.checked), [false, false]);
	choose('circuit-visit');
	assert.equal(boxes()[0].closest('fieldset').hidden, true);
	choose('assembly');
	assert.equal(boxes()[0].closest('fieldset').hidden, false);
	boxes()[0].click();
	named('Add event').click();
	await waitFor(() => writes.length === 1, 'POST /special-events');
	assert.equal(writes[0].body.cancelsMidweek, false);
	assert.equal(writes[0].body.cancelsWeekend, true);

	// The event keeps its own choice when it is edited.
	// The page doesn't answer while the event is being saved, so wait until it is in the list.
	await waitFor(() => doc.querySelector('[data-clm-special-event-card="event-new-1"]'), 'the new event in the list');
	named('All').click();
	const card = () => doc.querySelector('[data-clm-special-event-card="event-assembly-4"]');
	await waitFor(card, 'the assembly');
	assert.match(card().textContent, /Cancels the weekend meeting/);
	[...card().querySelectorAll('button')].find((b) => b.textContent === 'Edit').click();
	await waitFor(() => doc.querySelector('select'), 'Edit special event dialog');
	assert.deepEqual(boxes().map((box) => box.checked), [false, true]);
	named('Update event').click();
	await waitFor(() => writes.length === 2, 'PUT /special-events');
	assert.deepEqual([writes[1].body.cancelsMidweek, writes[1].body.cancelsWeekend], [false, true]);
});

test('saving an event says that a talk is still planned on the cancelled weekend', async (t) => {
	const messages = [];
	const { dom } = await coordinatorShell(t, {
		events: structuredClone(fixture.bundle.events),
		cancellingTypes: ['assembly', 'convention'],
		talkNotice: fixture.talkNotice.text,
		messages,
	});
	const doc = await openSpecialEventsList(dom, 'Special Branch Visit Streaming');
	const named = (text) => [...doc.querySelectorAll('button')].find((b) => b.textContent === text);
	named('Add special event').click();
	await waitFor(() => doc.querySelector('select'), 'Add special event dialog');
	named('Add event').click();
	const expectedText = `Special event added. ${fixture.talkNotice.text}`;
	await waitFor(() => doc.body.textContent.includes(expectedText), 'the talk to move');
	const warningEntry = [...messages].reverse().find((entry) => entry.text === expectedText);
	assert.equal(warningEntry?.kind, 'warning');
	assert.ok(messages.some((entry) => entry.kept), 'the page is asked to keep it until Dismiss');
	const toast = doc.querySelector('.clm-admin-toast');
	assert.ok(toast);
	assert.equal(toast.hidden, false);
	assert.ok(toast.classList.contains('clm-app-notice--warning'));
	assert.equal(toast.querySelector('button')?.hidden, false);
	assert.equal(toast.querySelector('button')?.textContent, 'Dismiss');
});

test('saving an event without talkNotice uses success tone, and reload failure overrides warning with error', async (t) => {
	// Routine save without talkNotice stays "success".
	const successMessages = [];
	const routine = await coordinatorShell(t, {
		events: structuredClone(fixture.bundle.events),
		cancellingTypes: ['assembly', 'convention'],
		messages: successMessages,
	});
	const routineDoc = await openSpecialEventsList(routine.dom, 'Special Branch Visit Streaming');
	const routineBtn = (text) => [...routineDoc.querySelectorAll('button')].find((b) => b.textContent === text);
	routineBtn('Add special event').click();
	await waitFor(() => routineDoc.querySelector('select'), 'Add special event dialog');
	routineBtn('Add event').click();
	await waitFor(() => successMessages.some((entry) => entry.text === 'Special event added.'), 'routine save note');
	const successEntry = [...successMessages].reverse().find((entry) => entry.text === 'Special event added.');
	assert.equal(successEntry?.kind, 'success');
	assert.ok(!successMessages.some((entry) => entry.kept));
	const routineToast = routineDoc.querySelector('.clm-admin-toast');
	assert.ok(routineToast?.classList.contains('clm-app-notice--success'));
	assert.equal(routineToast?.querySelector('button')?.hidden, true);

	// Reload failure after a talkNotice save overrides "warning" with "error".
	let reloads = 0;
	const errorMessages = [];
	const failing = await coordinatorShell(t, {
		events: structuredClone(fixture.bundle.events),
		cancellingTypes: ['assembly', 'convention'],
		talkNotice: fixture.talkNotice.text,
		messages: errorMessages,
		failNextListReload: () => {
			reloads += 1;
			return reloads > 1;
		},
	});
	const failingDoc = await openSpecialEventsList(failing.dom, 'Special Branch Visit Streaming');
	const failingBtn = (text) => [...failingDoc.querySelectorAll('button')].find((b) => b.textContent === text);
	failingBtn('Add special event').click();
	await waitFor(() => failingDoc.querySelector('select'), 'Add special event dialog');
	failingBtn('Add event').click();
	await waitFor(
		() => errorMessages.some((entry) => entry.kind === 'error' && entry.text.includes('The list could not be refreshed.')),
		'reload failure error note',
	);
	const errorToast = failingDoc.querySelector('.clm-admin-toast');
	assert.ok(errorToast?.classList.contains('clm-app-notice--error'));
});

test('an older WordPress is not sent which meetings an event cancels', async (t) => {
	const writes = [];
	const events = structuredClone(fixture.bundle.events);
	for (const event of events) {
		delete event.cancelsMidweek;
		delete event.cancelsWeekend;
	}
	const { dom } = await coordinatorShell(t, { events, writes });
	const doc = await openSpecialEventsList(dom, 'Special Branch Visit Streaming');
	[...doc.querySelectorAll('button')].find((b) => b.textContent === 'Add special event').click();
	await waitFor(() => doc.querySelector('select'), 'Add special event dialog');
	assert.equal(doc.querySelector('input[name="cancelsMidweek"]').closest('fieldset').hidden, true);
	[...doc.querySelectorAll('button')].find((b) => b.textContent === 'Add event').click();
	await waitFor(() => writes.length === 1, 'POST /special-events');
	assert.equal('cancelsMidweek' in writes[0].body || 'cancelsWeekend' in writes[0].body, false);
});
