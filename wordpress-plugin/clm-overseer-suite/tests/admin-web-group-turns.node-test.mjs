// Groups that take turns on a Cart Witnessing meeting, in the administrator web app: "Whose turn",
// the coming dates, the form and one date's form, against the contract
// (contracts/fixtures/mobile-field-service-meetings-v1.json, groupTurns and wording.groupTurns).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { assertLabelInName } from './support/label-in-name-guard.mjs';
import { coreWithoutSharedUiBuilders } from './support/older-core.mjs';

const contract = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-field-service-meetings-v1.json', import.meta.url), 'utf8'));
const { groupTurns: turns } = contract;
const { requests } = turns;
const ID = turns.arrangement.id;
const DATES = 'field-service-meetings/dates';
const FORM = 'field-service-meetings/arrangements';
const origin = 'https://example.test';
const deviceId = 'admin-group-turns-device';
const scopes = ['schedule:read', 'field-service:read', 'field-service:write'];
const NOT_REFRESHED = 'The list could not be refreshed. Tap the refresh button at the top to see the latest list.';
const CHANGED_FIRST = 'Someone else changed this first. The list now shows the latest.';

/** One of the contract's sentences with its places filled in. */
const words = (key, values = {}) => contract.wording.groupTurns[key]
	.replace(/\{(\w+)\}/g, (whole, name) => ({ week: 'week', ...values })[name] ?? whole);
/** A date as the page writes it. */
const day = (iso) => new Intl.DateTimeFormat(undefined, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(`${iso}T12:00:00Z`));

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function refusal(status, code, message) {
	return json({ code: `clm_${code}`, message, data: { status } }, status);
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

/** The bundle of someone who looks after every group, or of Group 1's overseer, with the contract's meeting. */
function turnsBundle({ overseer = false } = {}) {
	const bundle = structuredClone(contract.bundle);
	bundle.arrangements.push(structuredClone(turns.arrangement));
	return Object.assign(bundle, {
		to: turns.bundleQuery.to,
		groupTurnsSupported: true,
		now: turns.now,
		canManageAllGroups: !overseer,
		groups: overseer ? turns.groupOverseer.groups : [1, 2, 3, 4].map((id) => ({ id, name: `Group ${id}` })),
	});
}

/** WordPress's answer: the coming dates are the same dates as "Whose turn" lists. */
function answer(bundle) {
	const dates = bundle.arrangements.flatMap((entry) => entry.groupTurns?.dates ?? []);
	return { ...bundle, meetings: [...bundle.meetings, ...dates.filter((entry) => entry.date <= bundle.to)] };
}

const turnsOf = (bundle) => bundle.arrangements.find((entry) => entry.id === ID).groupTurns;
/** Changes one date of [bundle] as WordPress would have stored it. */
function storeDate(bundle, date, { groupTurn = {}, ...change }) {
	const row = turnsOf(bundle).dates.find((entry) => entry.date === date);
	Object.assign(row, change);
	Object.assign(row.groupTurn, groupTurn);
	return row;
}

async function open(t, bundle, { answers = () => null, olderCore = false } = {}) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-group-turns-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		olderCore
			? coreWithoutSharedUiBuilders().then((core) => writeFile(join(directory, 'core'), core, 'utf8'))
			: copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-admin-panel" hidden>
			<header><button id="clm-admin-back" type="button" hidden><span>More</span></button><h1 id="clm-admin-title"></h1><p id="clm-admin-status"></p><button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button><button id="clm-admin-refresh" type="button"></button></header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	const doc = dom.window.document;
	const scrolledTo = [];
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = function scrollIntoView() { scrolledTo.push(this); };
	dom.window.matchMedia = () => ({ matches: false });
	const calls = [];
	const wpRole = bundle.canManageAllGroups ? 'clm_service_overseer' : 'clm_group_overseer';
	const globals = {
		window: dom.window,
		document: doc,
		...Object.fromEntries(['HTMLElement', 'HTMLButtonElement', 'HTMLInputElement', 'HTMLSelectElement', 'HTMLTextAreaElement', 'Element', 'CustomEvent', 'Event']
			.map((name) => [name, dom.window[name]])),
		navigator: { clipboard: { writeText: async () => {} } },
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const call = {
				route: parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, ''),
				method: options.method || 'GET',
				query: Object.fromEntries(parsed.searchParams.entries()),
				body: options.body ? JSON.parse(String(options.body)) : null,
			};
			calls.push(call);
			if (call.route === 'me') return json({ deviceId, mode: 'admin', scopes, wpRole, wpRoleLabel: wpRole, isAdministrator: false, participant: null });
			if (call.route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			const said = await answers(call);
			if (said) return said;
			return call.route === 'field-service-meetings' ? json(answer(bundle)) : json({}, 404);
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
	const messages = [];
	const shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.334',
		helpers: { showMessage: (text) => messages.push(text) },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	});
	t.after(() => {
		try {
			for (const name of ['document', 'HTMLElement', 'CustomEvent']) globalThis[name] = globals[name];
			shell.unmount();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});
	const content = doc.querySelector('#clm-admin-content');
	const dialog = () => doc.querySelector('.clm-admin-dialog');
	const buttonIn = (root, text) => [...(root?.querySelectorAll('button') ?? [])].find((entry) => entry.textContent === text && !entry.hidden);
	const cardIn = (root, date) => [...(root?.querySelectorAll('article') ?? [])].find((entry) => entry.querySelector('h3')?.textContent.startsWith(`${day(date)} at `));
	const idle = () => [...doc.querySelectorAll('#clm-admin-nav button')].every((entry) => !entry.disabled);
	const page = {
		dom,
		shell,
		calls,
		content,
		messages,
		scrolledTo,
		dialog,
		idle,
		title: () => dialog()?.querySelector('h2')?.textContent ?? '',
		focused: () => doc.activeElement,
		toast: () => doc.querySelector('[data-clm-admin-toast] .clm-app-toast-text')?.textContent ?? '',
		dialogError: () => [...(dialog()?.querySelectorAll('[role="alert"]') ?? [])].filter((entry) => !entry.hidden).map((entry) => entry.textContent).join(' '),
		button: (text) => buttonIn(dialog(), text),
		/** The card among the coming dates of the meeting at the shops: Group 1 meets on the same Saturdays. */
		listed: (date) => [...content.querySelectorAll('article')]
			.find((entry) => entry.querySelector('h3')?.textContent.startsWith(`${day(date)} at `) && entry.textContent.includes(turns.arrangement.locationLabel)),
		/** The date's card in "Whose turn". */
		turn: (date) => cardIn(dialog(), date),
		/** A repeating meeting's card. */
		meeting: (when) => [...content.querySelectorAll('article')].find((entry) => entry.querySelector('h4')?.textContent === when),
		press: (card, text) => buttonIn(card, text).click(),
		buttons: (card) => [...card.querySelectorAll('button')].map((entry) => entry.textContent),
		field: (label) => [...(dialog()?.querySelectorAll('label.clm-app-field') ?? [])]
			.find((entry) => entry.querySelector('span')?.textContent === label)?.querySelector('input, select, textarea') ?? null,
		set: (control, value) => {
			control.value = value;
			control.dispatchEvent(new dom.window.Event(control.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
		},
		choose: (value) => {
			const radio = dialog().querySelector(`input[type="radio"][value="${value}"]`);
			radio.checked = true;
			radio.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
		},
		loads: () => calls.filter((call) => call.route === 'field-service-meetings').length,
		sent: () => calls.filter((call) => call.route.startsWith('field-service-meetings/')),
		openWhoseTurn: () => {
			buttonIn(content, words('button')).click();
			assert.equal(page.title(), words('title'));
		},
		/** "Whose turn" is open again, at [date]: its heading has the focus, with what was saved, or what was [refused] has it. */
		backAt: async (date, about, { refused = false } = {}) => {
			await waitFor(() => idle() && page.title() === words('title'), about);
			const heading = page.turn(date).querySelector('h3');
			const said = page.turn(date).querySelector('.clm-app-notice');
			assert.equal(doc.activeElement, refused ? said : heading, `${about}: at the date`);
			assert.equal(heading.getAttribute('aria-describedby'), refused || !said ? null : said.id, about);
			assert.equal(scrolledTo.at(-1), page.turn(date));
		},
	};
	await shell.showTab('field-service-meetings');
	await waitFor(() => content.textContent.includes('Repeating meetings') && idle(), 'the meetings');
	return page;
}

const text = (node) => [...node.querySelectorAll('p')].map((entry) => entry.textContent);

/* ---------------- What is shown ---------------- */

test('the page asks for the meetings whose groups take turns, and shows the order, who goes next and Whose turn', async (t) => {
	const page = await open(t, turnsBundle());
	const [first, second] = page.calls.filter((call) => call.route === 'field-service-meetings');
	// The page asks from this computer's today first, then from the congregation's.
	assert.deepEqual(second.query, turns.bundleQuery);
	assert.equal(first.query.groupTurns, '1');

	const card = page.meeting('Every Saturday at 09:00');
	assert.deepEqual(text(card), [
		words('line', { groups: 'Group 2, Group 3, Group 4, Group 1' }),
		words('next', { goes: 'Group 2', date: day('2027-01-16') }),
		'Place: Main Road shops',
	]);
	assert.deepEqual(page.buttons(card), [words('button'), 'Edit', 'Retire']);

	page.openWhoseTurn();
	assert.deepEqual(text(page.dialog()).slice(0, 2), ['Every Saturday at 09:00', words('titleHelp')]);
	const cards = [...page.dialog().querySelectorAll('article')];
	assert.equal(cards.length, turns.dateCounts.weekly);
	assert.deepEqual(text(page.turn('2027-01-16')), ['Group 2']);
	assert.deepEqual(text(page.turn('2027-01-23')), ['Group 4', words('chosenNote', { group: 'Group 3', chosen: 'Group 4' })]);
	assert.deepEqual(text(page.turn('2027-02-06')), [words('skippedEvent', { events: 'Assembly with Branch Representative', group: 'Group 1' })]);
	assert.deepEqual(text(page.turn('2027-02-20')), [words('skippedMovesOn', { group: 'Group 2' })]);
	assert.deepEqual(text(page.turn('2027-03-06')), ['Group 3', words('events', { events: 'Circuit Visit Week' })]);
	// Nothing said of an ordinary meeting's date is said here.
	for (const phrase of ['stay as they are.', 'Cancelled', 'Cancel this date', 'Restore this date']) {
		assert.equal(page.dialog().textContent.replace(words('titleHelp'), '').includes(phrase), false, phrase);
		assert.equal(page.listed('2027-02-06').textContent.includes(phrase), false, phrase);
	}
	for (const entry of page.dialog().querySelectorAll('button')) assertLabelInName(entry);
	assert.equal(page.turn('2027-02-06').querySelector('button').getAttribute('aria-label'), `${words('hold')}: ${day('2027-02-06')} at 09:00, Group 1`);
	page.button('Close').click();
	assert.equal(page.dialog(), null);
	assert.equal(page.focused().getAttribute('aria-label'), `${words('button')}: Every Saturday at 09:00, Groups take turns`);
});

test('a skipped date says whether its group goes next time or misses its turn, and an event of that week', async (t) => {
	const bundle = turnsBundle();
	storeDate(bundle, '2027-02-20', { groupTurn: { movesOn: false, events: [{ type: 'other', label: 'Campaign' }, { type: 'circuit-visit', label: 'Circuit Visit Week' }] } });
	const page = await open(t, bundle);
	const lines = [words('skippedMisses', { group: 'Group 2' }), words('events', { events: 'Campaign, Circuit Visit Week' })];
	assert.deepEqual(text(page.listed('2027-02-20')), [...lines, 'Place: Main Road shops']);
	page.openWhoseTurn();
	assert.deepEqual(text(page.turn('2027-02-20')), lines);
});

test('Next passes over a skipped date and one that has started, and a list without groups says to choose them', async (t) => {
	const bundle = turnsBundle();
	storeDate(bundle, '2027-01-16', { started: true });
	storeDate(bundle, '2027-01-23', { status: 'cancelled', groupTurn: { skipped: 'cancelled', movesOn: true } });
	const page = await open(t, bundle);
	assert.ok(text(page.meeting('Every Saturday at 09:00')).includes(words('next', { goes: 'Group 4', date: day('2027-01-30') })));

	const none = turnsBundle();
	Object.assign(turnsOf(none), { groups: [], dates: [] });
	const empty = await open(t, none);
	assert.deepEqual(text(empty.meeting('Every Saturday at 09:00')), [words('none'), 'Place: Main Road shops']);
	empty.openWhoseTurn();
	assert.ok(text(empty.dialog()).includes(words('none')));
});

/** Each state of the contract's table of buttons, as a change of 30 January, an ordinary turn of Group 4. */
const STATES = {
	'skipped is special_week': { status: 'cancelled', groupTurn: { skipped: 'special_week', movesOn: true, specialWeek: true, events: [{ type: 'assembly', label: 'Assembly' }] } },
	'skipped is cancelled': { status: 'cancelled', overrideId: 'fsm-x', rowVersion: 1, changed: true, groupTurn: { skipped: 'cancelled', movesOn: true } },
	'detailsChanged and not specialWeek': { startTime: '09:30', overrideId: 'fsm-x', rowVersion: 1, changed: true, detailsChanged: true },
	'detailsChanged and specialWeek': { startTime: '09:30', overrideId: 'fsm-x', rowVersion: 1, changed: true, detailsChanged: true, groupTurn: { specialWeek: true } },
	'anything else (also a stored date that changes nothing)': { overrideId: 'fsm-x', rowVersion: 1, changed: true, groupTurn: { specialWeek: true } },
};
const LABELS = { change: 'Change this date', skip: words('skip'), hold: words('hold'), undoSkip: words('undo'), back: 'Back to weekly' };
const BADGES = { skipped: [words('skippedBadge')], changed: ['Changed'], null: [] };

test('every state of a date has the contract\u2019s buttons and mark, on Whose turn and among the coming dates alike', async (t) => {
	assert.deepEqual(Object.keys(STATES), turns.buttons.states.map((state) => state.when));
	for (const { when, buttons, badge } of turns.buttons.states) {
		const bundle = turnsBundle();
		storeDate(bundle, '2027-01-30', STATES[when]);
		const page = await open(t, bundle);
		const marks = (card) => [...card.querySelectorAll('.clm-badge')].map((entry) => entry.textContent);
		const labels = buttons.map((name) => LABELS[name]);
		assert.deepEqual(page.buttons(page.listed('2027-01-30')), labels, when);
		assert.deepEqual(marks(page.listed('2027-01-30')), ['Cart Witnessing', 'Weekly', ...BADGES[badge]], when);
		page.openWhoseTurn();
		assert.deepEqual(page.buttons(page.turn('2027-01-30')), labels, when);
		assert.deepEqual(marks(page.turn('2027-01-30')), BADGES[badge], when);
	}
});

test('someone who does not look after every group sees all the turns and can change none', async (t) => {
	const page = await open(t, turnsBundle({ overseer: true }));
	const card = page.meeting('Every Saturday at 09:00');
	assert.ok(text(card).includes(words('line', { groups: 'Group 2, Group 3, Group 4, Group 1' })));
	assert.ok(text(card).includes(words('readOnly')));
	assert.deepEqual(page.buttons(card), [words('button')]);
	for (const date of turns.meetingsInBundle.map((key) => key.split('|')[1])) {
		assert.deepEqual(page.buttons(page.listed(date)), [], date);
		assert.ok(text(page.listed(date)).includes(words('readOnly')), date);
	}
	page.openWhoseTurn();
	assert.deepEqual(page.buttons(page.dialog()), ['Close']);
	assert.ok(text(page.dialog()).includes(words('readOnly')));
	assert.equal(page.dialog().querySelectorAll('article').length, turns.dateCounts.weekly);
	page.button('Close').click();
	// The own group's meeting is changed as before; groups that take turns are not offered.
	assert.deepEqual(page.buttons(page.meeting('Every Saturday at 08:30')), ['Change overseer', 'Edit', 'Retire']);
	page.press(page.content, 'Add a repeating meeting');
	page.set(page.field('Type'), 'cart_witnessing');
	assert.equal(page.field(words('whoGoes')), null);
	assert.ok(page.field('Group'));
});

/* ---------------- Skipping, holding and undoing ---------------- */

test('skipping asks what happens to the turn, sends the contract\u2019s request and opens Whose turn again with the new turns', async (t) => {
	const bundle = turnsBundle();
	const page = await open(t, bundle, {
		answers: ({ route, method, body }) => {
			if (route !== DATES || method !== 'PUT') return null;
			storeDate(bundle, body.date ?? '2027-01-23', {
				status: 'cancelled',
				overrideId: 'fsm-new',
				rowVersion: 1,
				changed: true,
				groupTurn: { skipped: 'cancelled', movesOn: body.turnMovesOn },
			});
			storeDate(bundle, '2027-02-13', { groupId: 4, groupName: 'Group 4', groupTurn: { turnGroupId: 4, turnGroupName: 'Group 4' } });
			return json({ ok: true });
		},
	});
	page.openWhoseTurn();
	page.press(page.turn('2027-01-30'), words('skip'));
	assert.equal(page.title(), words('skipQuestion', { date: day('2027-01-30') }));
	assert.equal(page.dialog().querySelector('legend').textContent, words('skipWho'));
	assert.deepEqual([...page.dialog().querySelectorAll('fieldset label')].map((entry) => entry.textContent), [
		words('skipMoveOn', { group: 'Group 4' }),
		words('skipMiss', { group: 'Group 4' }),
	]);
	assert.equal(page.dialog().querySelector('input[value="moves-on"]').checked, true, 'moving on is the usual answer');
	assert.ok(text(page.dialog()).includes(words('skipSeen', { goes: 'Group 4' })));
	assert.equal(page.dialog().querySelector('input[value="moves-on"]').hasAttribute('aria-describedby'), false, 'no group was chosen for 6 February');
	assert.equal(page.dialog().textContent.includes('was chosen for'), false);
	page.button(words('skip')).click();
	await page.backAt('2027-01-30', 'skipped');
	assert.deepEqual(page.sent().at(-1).body, requests.skipMovesOn.request);
	assert.equal(page.toast(), words('skipDone', { date: day('2027-01-30') }));
	assert.deepEqual(text(page.turn('2027-01-30')), [words('skipDone', { date: day('2027-01-30') }), words('skippedMovesOn', { group: 'Group 4' })]);
	assert.deepEqual(text(page.turn('2027-02-13')), ['Group 4'], 'the new turns');
	assert.deepEqual(page.buttons(page.turn('2027-01-30')), [words('undo')]);
	page.button('Close').click();
	assert.equal(page.focused().textContent, words('button'), 'the list behind was drawn again');

	// From the coming dates: the group misses its turn, and the page stays.
	page.press(page.listed('2027-01-23'), words('skip'));
	page.choose('misses');
	page.button(words('skip')).click();
	await waitFor(() => page.idle() && page.dialog() === null, 'skipped from the list');
	assert.deepEqual(page.sent().at(-1).body, { ...requests.skipStoredDate.request, turnMovesOn: false });
	assert.ok(text(page.listed('2027-01-23')).includes(words('skippedMisses', { group: 'Group 3' })));
});

test('the skip question sends a missed turn and a stored date as the contract does, and names a group chosen for the next date', async (t) => {
	const page = await open(t, turnsBundle(), { answers: ({ route }) => (route === DATES ? json({ ok: true }) : null) });
	page.openWhoseTurn();
	page.press(page.turn('2027-01-30'), words('skip'));
	page.choose('misses');
	page.button(words('skip')).click();
	await page.backAt('2027-01-30', 'missed');
	assert.deepEqual(page.sent().at(-1).body, requests.skipMissesTurn.request);

	// 23 January was given to Group 4: skipped, it is still Group 3's turn that moves on, and Group 4 that sees it cancelled.
	page.press(page.turn('2027-01-23'), words('skip'));
	assert.ok(page.dialog().textContent.includes(words('skipMoveOn', { group: 'Group 3' })));
	assert.ok(page.dialog().textContent.includes(words('skipSeen', { goes: 'Group 4' })));
	page.button(words('skip')).click();
	await page.backAt('2027-01-23', 'a stored date skipped');
	assert.deepEqual(page.sent().at(-1).body, requests.skipStoredDate.request);

	// Before it, on 16 January: Group 2 would not go on the 23rd either.
	page.press(page.turn('2027-01-16'), words('skip'));
	const hint = words('skipChosenNext', { chosen: 'Group 4', date: day('2027-01-23'), group: 'Group 2' });
	const described = page.dialog().querySelector('input[value="moves-on"]').getAttribute('aria-describedby');
	assert.equal(page.dom.window.document.getElementById(described).textContent, hint);
});

test('the skip question says that the next date is skipped as well, when that skip misses the turn', async (t) => {
	const bundle = turnsBundle();
	storeDate(bundle, '2027-02-13', { status: 'cancelled', overrideId: 'fsm-x', rowVersion: 1, changed: true, groupTurn: { skipped: 'cancelled', movesOn: false } });
	const page = await open(t, bundle);
	page.openWhoseTurn();
	page.press(page.turn('2027-01-30'), words('skip'));
	// Not of the 6th, an assembly week: the turn moves on over it.
	const described = page.dialog().querySelector('input[value="moves-on"]').getAttribute('aria-describedby');
	assert.equal(page.dom.window.document.getElementById(described).textContent, words('skipNextMisses', { date: day('2027-02-13'), group: 'Group 4' }));
	assert.equal(page.dialog().querySelector('input[value="misses"]').hasAttribute('aria-describedby'), false);
});

test('holding a skipped week and undoing a skip ask in their own words and send the contract\u2019s requests', async (t) => {
	const cases = [
		{ date: '2027-02-06', goes: 'Group 1', ask: 'holdQuestion', explain: 'holdExplanation', press: 'hold', request: { route: DATES, body: requests.hold.request } },
		{ date: '2027-02-20', goes: 'Group 2', ask: 'undoQuestion', explain: 'undoExplanation', press: 'undo', request: { route: `${DATES}/fsm-turns-date-2/delete`, body: requests.undoSkip.request } },
		// Its own time, a special week, and a turn that was missed: the stored date is kept.
		{ date: '2027-02-20', change: { detailsChanged: true }, goes: 'Group 2', ask: 'undoQuestion', explain: 'undoExplanation', press: 'undo', request: { route: DATES, body: requests.undoSkipKeeping.request } },
		{ date: '2027-02-20', change: { groupTurn: { specialWeek: true, movesOn: false } }, goes: 'Group 2', ask: 'undoQuestion', explain: 'undoExplanationMisses', press: 'undo', request: { route: DATES, body: requests.undoSkipKeeping.request } },
	];
	for (const { date, change = {}, goes, ask, explain, press, request } of cases) {
		const bundle = turnsBundle();
		storeDate(bundle, date, change);
		const page = await open(t, bundle, { answers: ({ route }) => (route.startsWith('field-service-meetings/') ? json({ ok: true }) : null) });
		page.openWhoseTurn();
		page.press(page.turn(date), words(press));
		assert.equal(page.title(), words(ask, { date: day(date) }));
		assert.equal(text(page.dialog())[0], words(explain, { goes }));
		page.button(words(press)).click();
		await page.backAt(date, `${press} ${explain}`);
		const sent = page.sent().at(-1);
		assert.deepEqual({ route: sent.route, body: sent.body }, request);
		assert.equal(page.toast(), words('holdDone', { goes, date: day(date) }));
	}
});

test('Back to weekly removes what was changed for the date, as for any repeating meeting', async (t) => {
	const page = await open(t, turnsBundle(), { answers: ({ route }) => (route.endsWith('/delete') ? json({ ok: true }) : null) });
	page.openWhoseTurn();
	page.press(page.turn('2027-01-23'), 'Back to weekly');
	assert.equal(page.title(), contract.wording.backQuestion.replace('{repeat}', 'weekly'));
	assert.equal(text(page.dialog())[0], contract.wording.backExplanation.replace('{repeat}', 'weekly').replace('{details}', contract.wording.details.cart));
	page.button('Back to weekly').click();
	await page.backAt('2027-01-23', 'back to weekly');
	assert.deepEqual([page.sent().at(-1).route, page.sent().at(-1).body], [`${DATES}/fsm-turns-date-1/delete`, { rowVersion: 1 }]);
});

test('closing a question or a date\u2019s form goes back to Whose turn, at that date, and sends nothing', async (t) => {
	const page = await open(t, turnsBundle());
	const document = page.dom.window.document;
	const escape = () => document.dispatchEvent(new page.dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
	const close = () => page.button('Close').click();
	const tapBeside = () => document.querySelector('.clm-ops-dialog-overlay').click();
	page.openWhoseTurn();
	for (const [date, pressed, leave] of [
		['2027-01-30', words('skip'), close],
		['2027-02-06', words('hold'), escape],
		['2027-02-20', words('undo'), tapBeside],
		['2027-01-23', 'Back to weekly', escape],
		['2027-03-13', 'Change this date', close],
		// Nothing was changed in the form.
		['2027-03-13', 'Change this date', () => page.button('Save date').click()],
	]) {
		page.press(page.turn(date), pressed);
		assert.notEqual(page.title(), words('title'));
		leave();
		await page.backAt(date, `${pressed} closed`);
	}
	assert.deepEqual(page.sent(), []);
	// Whose turn itself just closes.
	escape();
	assert.equal(page.dialog(), null);
	// A question asked from the coming dates goes back to the page.
	page.press(page.listed('2027-01-30'), words('skip'));
	close();
	assert.equal(page.dialog(), null);
});

test('a skip refused because someone else changed the date first opens the new turns, and is not sent again', async (t) => {
	const bundle = turnsBundle();
	const page = await open(t, bundle, {
		answers: ({ route }) => {
			if (route !== DATES) return null;
			storeDate(bundle, '2027-01-30', { groupId: 2, groupName: 'Group 2', overrideId: 'fsm-other', rowVersion: 1, changed: true, detailsChanged: true, groupTurn: { chosen: true } });
			return refusal(409, 'stale_row', 'This date was changed meanwhile.');
		},
	});
	page.openWhoseTurn();
	page.press(page.turn('2027-01-30'), words('skip'));
	page.button(words('skip')).click();
	await page.backAt('2027-01-30', 'the newer turns', { refused: true });
	assert.deepEqual(text(page.turn('2027-01-30')), [CHANGED_FIRST, 'Group 2', words('chosenNote', { group: 'Group 4', chosen: 'Group 2' })]);
	assert.equal(page.sent().length, 1);
});

test('a skip, a hold and an undo of turns that have moved since are refused: the new turns are shown, and nobody is said to go', async (t) => {
	const { status, code } = requests.turnSeenHasChanged;
	const cases = [
		{ date: '2027-01-30', press: 'skip', done: 'skipDone', route: DATES },
		{ date: '2027-02-06', press: 'hold', done: 'holdDone', route: DATES },
		{ date: '2027-02-20', press: 'undo', done: 'holdDone', route: `${DATES}/fsm-turns-date-2/delete` },
		{ date: '2027-02-20', change: { detailsChanged: true }, press: 'undo', done: 'holdDone', route: DATES },
	];
	for (const { date, change = {}, press, done, route } of cases) {
		const bundle = turnsBundle();
		const { groupName, groupTurn: { turnGroupId } } = storeDate(bundle, date, change);
		const page = await open(t, bundle, {
			answers: (call) => {
				if (call.route !== route) return null;
				storeDate(bundle, date, { groupId: 3, groupName: 'Group 3', groupTurn: { turnGroupId: 3, turnGroupName: 'Group 3' } });
				return refusal(status, code, 'Someone else changed this. Refresh and try again.');
			},
		});
		page.openWhoseTurn();
		page.press(page.turn(date), words(press));
		page.button(words(press)).click();
		await page.backAt(date, `${press} refused`, { refused: true });
		assert.equal(page.focused().textContent, CHANGED_FIRST);
		assert.equal(page.toast(), CHANGED_FIRST);
		assert.ok(page.turn(date).textContent.includes('Group 3'), 'the new turns');
		const said = words(done, { date: day(date), goes: groupName });
		assert.equal([page.dialog().textContent, page.content.textContent, ...page.messages].some((entry) => entry.includes(said)), false, said);
		assert.equal(page.sent().length, 1, 'not sent again');
		assert.equal(page.sent()[0].body.turnGroupId, turnGroupId, 'whose turn it was shown to be');
	}
});

test('a note about a date that is no longer listed stands at the top: a refusal has the focus, a saved change goes with the title', async (t) => {
	for (const refused of [true, false]) {
		const bundle = turnsBundle();
		const page = await open(t, bundle, {
			answers: ({ route }) => {
				if (route !== DATES) return null;
				turnsOf(bundle).dates = turnsOf(bundle).dates.filter((entry) => entry.date !== '2027-01-16');
				return refused ? refusal(409, 'stale_row', 'This date was changed meanwhile.') : json({ ok: true });
			},
		});
		page.openWhoseTurn();
		page.press(page.turn('2027-01-16'), words('skip'));
		page.button(words('skip')).click();
		await waitFor(() => page.idle() && page.title() === words('title'), 'the list without the date');
		const title = page.dialog().querySelector('h2');
		const said = page.dialog().querySelector('.clm-app-notice');
		assert.equal(said.textContent, refused ? CHANGED_FIRST : words('skipDone', { date: day('2027-01-16') }));
		assert.equal(page.focused(), refused ? said : title);
		assert.equal(title.getAttribute('aria-describedby'), refused ? null : said.id);
	}
});

test('a refusal is said in the question, which stays open', async (t) => {
	const { message } = requests.dateIsOver;
	const page = await open(t, turnsBundle(), { answers: ({ route }) => (route === DATES ? refusal(400, requests.dateIsOver.code, message) : null) });
	page.openWhoseTurn();
	page.press(page.turn('2027-01-16'), words('skip'));
	page.button(words('skip')).click();
	await waitFor(() => page.idle() && page.dialogError() === message, 'the refusal');
	assert.equal(page.title(), words('skipQuestion', { date: day('2027-01-16') }));
	page.button('Close').click();
	await page.backAt('2027-01-16', 'closed after a refusal');
});

test('a skip that was saved is said to be saved when the list cannot be loaded again, and the old turns are not opened', async (t) => {
	let saved = false;
	const page = await open(t, turnsBundle(), {
		answers: ({ route, method }) => {
			if (route === DATES && method === 'PUT') {
				saved = true;
				return json({ ok: true });
			}
			return saved ? json({ code: 'internal_error', message: 'Database busy.' }, 503) : null;
		},
	});
	page.openWhoseTurn();
	page.press(page.turn('2027-01-30'), words('skip'));
	page.button(words('skip')).click();
	await waitFor(() => saved && page.idle(), 'saved and settled');
	assert.equal(page.dialog(), null);
	assert.equal(page.toast(), `${words('skipDone', { date: day('2027-01-30') })} ${NOT_REFRESHED}`);
	assert.equal(page.messages.some((entry) => entry.includes('could not be saved') || entry === 'Database busy.'), false);
	assert.equal(page.sent().length, 1);
});

/* ---------------- One date's form ---------------- */

test('Change this date offers whoever\u2019s turn it is, then the groups, and sends only what was chosen', async (t) => {
	const page = await open(t, turnsBundle(), { answers: ({ route }) => (route === DATES ? json({ ok: true }) : null) });
	const group = () => page.field(words('groupForDate'));
	page.openWhoseTurn();
	page.press(page.turn('2027-01-30'), 'Change this date');
	assert.equal(text(page.dialog())[0], words('changeExplanation'));
	assert.equal(page.field('Group'), null);
	assert.deepEqual([...group().options].map((option) => option.textContent), [words('whoeversTurn', { group: 'Group 4' }), 'Group 1', 'Group 2', 'Group 3', 'Group 4']);
	assert.equal(group().value, '0');
	page.set(group(), '1');
	page.button('Save date').click();
	await page.backAt('2027-01-30', 'a group chosen');
	assert.deepEqual(page.sent().at(-1).body, requests.chooseGroup.request);

	page.press(page.turn('2027-01-23'), 'Change this date');
	assert.deepEqual([group().value, group().options[0].textContent], ['4', words('whoeversTurn', { group: 'Group 3' })]);
	page.set(group(), '0');
	page.button('Save date').click();
	await page.backAt('2027-01-23', 'whoever\u2019s turn it is');
	assert.deepEqual(page.sent().at(-1).body, requests.whoeversTurn.request);

	// The turn's own group, chosen on purpose, is a change.
	page.press(page.listed('2027-01-30'), 'Change this date');
	page.set(group(), '4');
	page.button('Save date').click();
	await waitFor(() => page.idle() && page.dialog() === null, 'saved from the list');
	assert.deepEqual(page.sent().at(-1).body, { arrangementId: ID, date: '2027-01-30', groupId: 4 });
});

test('a date given back to whoever\u2019s turn it is is no longer stored, and goes on as any other date', async (t) => {
	const bundle = turnsBundle();
	const page = await open(t, bundle, {
		answers: ({ route, body }) => {
			if (route !== DATES) return null;
			if (body.groupId !== 0) return json({ ok: true });
			return json(storeDate(bundle, '2027-01-23', {
				overrideId: null,
				rowVersion: null,
				changed: requests.whoeversTurn.responseChanged,
				detailsChanged: requests.whoeversTurn.responseDetailsChanged,
				groupId: 3,
				groupName: 'Group 3',
				groupTurn: { chosen: false },
			}));
		},
	});
	page.openWhoseTurn();
	page.press(page.turn('2027-01-23'), 'Change this date');
	page.set(page.field(words('groupForDate')), '0');
	page.button('Save date').click();
	await page.backAt('2027-01-23', 'given back');
	assert.deepEqual(text(page.turn('2027-01-23')), ['Date updated.', 'Group 3']);
	assert.deepEqual(page.buttons(page.turn('2027-01-23')), ['Change this date', words('skip')]);
	page.press(page.turn('2027-01-23'), words('skip'));
	page.button(words('skip')).click();
	await page.backAt('2027-01-23', 'skipped after that');
	assert.deepEqual(page.sent().at(-1).body, { arrangementId: ID, date: '2027-01-23', status: 'cancelled', turnMovesOn: true, turnGroupId: 3 });
});

test('a date beyond the six weeks, changed by someone else meanwhile, is found again and saved onto that change', async (t) => {
	const bundle = turnsBundle();
	const date = '2027-03-13';
	const page = await open(t, bundle, {
		answers: ({ route, body }) => {
			if (route !== DATES) return null;
			if (body.overrideId) return json({ ok: true });
			storeDate(bundle, date, { startTime: '10:00', overrideId: 'fsm-other', rowVersion: 1, changed: true, detailsChanged: true });
			return refusal(409, 'stale_row', 'This date was changed meanwhile.');
		},
	});
	assert.equal(page.listed(date), undefined, 'not among the coming dates');
	page.openWhoseTurn();
	page.press(page.turn(date), 'Change this date');
	page.set(page.field('Place'), 'Station');
	page.button('Save date').click();
	await waitFor(() => page.idle() && page.dialogError().includes('what you typed is kept'), 'the newer date in the form');
	assert.equal(page.field('Start time (HH:MM)').value, '10:00');
	assert.equal(page.field('Place').value, 'Station');
	page.button('Save date').click();
	await page.backAt(date, 'saved onto the newer date');
	assert.deepEqual(page.sent().map((call) => call.body), [
		{ arrangementId: ID, date, locationLabel: 'Station' },
		{ overrideId: 'fsm-other', rowVersion: 1, locationLabel: 'Station' },
	]);
});

test('a date that someone else skipped meanwhile is not held by its form: Whose turn shows it skipped', async (t) => {
	const bundle = turnsBundle();
	const page = await open(t, bundle, {
		answers: ({ route }) => {
			if (route !== DATES) return null;
			storeDate(bundle, '2027-01-30', { status: 'cancelled', overrideId: 'fsm-other', rowVersion: 1, changed: true, groupTurn: { skipped: 'cancelled', movesOn: true } });
			return refusal(409, 'stale_row', 'This date was changed meanwhile.');
		},
	});
	page.openWhoseTurn();
	page.press(page.turn('2027-01-30'), 'Change this date');
	page.set(page.field('Place'), 'Station');
	page.button('Save date').click();
	await page.backAt('2027-01-30', 'the skipped date', { refused: true });
	assert.deepEqual(text(page.turn('2027-01-30')), [CHANGED_FIRST, words('skippedMovesOn', { group: 'Group 4' })]);
	assert.equal(page.sent().length, 1);
});

test('a date\u2019s form left with only Close, as the list could not be loaded again, goes back to the page', async (t) => {
	let refused = false;
	const page = await open(t, turnsBundle(), {
		answers: ({ route }) => {
			if (route === DATES) {
				refused = true;
				return refusal(409, 'stale_row', 'This date was changed meanwhile.');
			}
			return refused ? json({ code: 'internal_error', message: 'Database busy.' }, 503) : null;
		},
	});
	page.openWhoseTurn();
	page.press(page.turn('2027-01-30'), 'Change this date');
	page.set(page.field('Place'), 'Station');
	page.button('Save date').click();
	await waitFor(() => refused && page.idle() && page.button('Save date') === undefined, 'only Close left');
	page.button('Close').click();
	assert.equal(page.dialog(), null);
});

/* ---------------- The repeating meeting's form ---------------- */

const order = (page) => [...page.dialog().querySelectorAll('.clm-rotation-row span')].map((entry) => entry.textContent);
const orderButton = (page, label, name) => [...page.dialog().querySelectorAll('.clm-rotation-row button')].find((entry) => entry.getAttribute('aria-label') === `${label}: ${name}`);

test('a new Cart Witnessing meeting: the groups take turns in the order they are put in, from the next date', async (t) => {
	const page = await open(t, turnsBundle(), { answers: ({ route }) => (route === FORM ? json({ ok: true }) : null) });
	page.press(page.content, 'Add a repeating meeting');
	assert.equal(page.field(words('whoGoes')), null, 'only Cart Witnessing has turns');
	page.set(page.field('Type'), 'cart_witnessing');
	assert.deepEqual([...page.field(words('whoGoes')).options].map((option) => option.textContent), [words('oneGroup'), words('takeTurns')]);
	assert.ok(page.field('Group'));
	assert.ok(text(page.dialog()).includes(contract.wording.cartLine));

	page.set(page.field(words('whoGoes')), 'turns');
	assert.equal(page.focused(), page.field(words('whoGoes')), 'the focus stays');
	assert.equal(page.field('Group'), null);
	assert.ok(text(page.dialog()).includes(words('explanation')));
	assert.equal(page.dialog().querySelector('legend').textContent, words('order'));
	assert.deepEqual(order(page), ['1. Group 1', '2. Group 2', '3. Group 3', '4. Group 4'], 'all groups to start with');
	const first = page.field(words('firstTurn'));
	assert.equal(first.value, '2027-01-16');
	assert.equal(page.dom.window.document.getElementById(first.getAttribute('aria-describedby')).textContent, words('firstTurnHelp'));
	assert.equal(orderButton(page, 'Up', '1. Group 1').disabled, true);
	assert.equal(orderButton(page, 'Down', '4. Group 4').disabled, true);
	assert.equal(page.field(words('addGroup')), null, 'nobody is left to add');

	// Group 1 to the end, a place at a time: the focus goes with it, and says where it is.
	for (const [from, to] of [['1. Group 1', 'Down: 2. Group 1'], ['2. Group 1', 'Down: 3. Group 1'], ['3. Group 1', 'Up: 4. Group 1']]) {
		orderButton(page, 'Down', from).click();
		assert.equal(page.focused().getAttribute('aria-label'), to);
	}
	assert.deepEqual(order(page), ['1. Group 2', '2. Group 3', '3. Group 4', '4. Group 1']);
	for (const entry of page.dialog().querySelectorAll('.clm-rotation-row button')) assertLabelInName(entry);
	page.set(page.field('Start time (HH:MM)'), '9:00');
	page.set(page.field('Place'), 'Main Road shops');
	page.button('Add meeting').click();
	await waitFor(() => page.idle() && page.dialog() === null, 'added');
	assert.deepEqual(page.sent().at(-1).body, requests.create.request);
});

test('the form removes and adds groups, and says before sending what is wrong with the list or the first turn', async (t) => {
	const page = await open(t, turnsBundle(), { answers: ({ route }) => (route === FORM ? json({ ok: true }) : null) });
	page.press(page.meeting('Every Saturday at 09:00'), 'Edit');
	assert.equal(page.field(words('whoGoes')).value, 'turns');
	assert.deepEqual(order(page), ['1. Group 2', '2. Group 3', '3. Group 4', '4. Group 1']);
	assert.equal(page.field(words('firstTurn')).value, '2027-01-16');

	orderButton(page, 'Remove', '1. Group 2').click();
	assert.equal(page.focused().getAttribute('aria-label'), 'Remove: 1. Group 3');
	orderButton(page, 'Remove', '1. Group 3').click();
	orderButton(page, 'Remove', '1. Group 4').click();
	page.button('Save meeting').click();
	assert.equal(page.dialogError(), words('listProblem'));
	orderButton(page, 'Remove', '1. Group 1').click();
	const add = () => page.field(words('addGroup'));
	assert.equal(page.focused(), add(), 'nothing is left to remove');
	assert.deepEqual([...add().options].map((option) => option.textContent), ['Choose group', 'Group 1', 'Group 2', 'Group 3', 'Group 4']);
	page.set(add(), '3');
	assert.equal(page.focused(), add());
	page.set(add(), '2');
	page.set(add(), '4');
	page.set(add(), '1');
	assert.equal(add(), null);
	assert.equal(page.focused().getAttribute('aria-label'), 'Remove: 4. Group 1');

	page.set(page.field(words('firstTurn')), '2027-01-17');
	page.button('Save meeting').click();
	assert.equal(page.dialogError(), contract.wording.firstTurnProblem.weekly.replace('{weekday}', 'Saturday'));
	assert.deepEqual(page.sent(), []);
	page.set(page.field(words('firstTurn')), '2027-01-16');
	page.button('Save meeting').click();
	await waitFor(() => page.idle() && page.dialog() === null, 'reordered');
	assert.deepEqual(page.sent().at(-1).body, requests.reorder.request);
});

test('a change of the time alone says nothing of the turns, and another day shows its own first turn', async (t) => {
	const page = await open(t, turnsBundle(), { answers: ({ route }) => (route === FORM ? json({ ok: true }) : null) });
	const edit = () => page.press(page.meeting('Every Saturday at 09:00'), 'Edit');
	const save = async (about) => {
		page.button('Save meeting').click();
		await waitFor(() => page.idle() && page.dialog() === null, about);
		return page.sent().at(-1)?.body ?? null;
	};
	edit();
	assert.equal(await save('nothing changed'), null);
	edit();
	page.set(page.field('Start time (HH:MM)'), '08:30');
	assert.deepEqual(await save('another time'), requests.changeTimeOnly.request);
	edit();
	page.set(page.field('Day'), '7');
	assert.equal(page.field(words('firstTurn')).value, '2027-01-17');
	page.set(page.field('Day'), '6');
	assert.equal(page.field(words('firstTurn')).value, '2027-01-16');
	page.set(page.field('Repeats'), 'monthly');
	page.set(page.field('Week of the month'), '1');
	assert.equal(page.field(words('firstTurn')).value, '2027-02-06');
	assert.ok(text(page.dialog()).includes(words('explanation', { week: 'month' })));
	assert.deepEqual(await save('monthly'), { id: ID, rowVersion: 4, repeat: 'monthly', monthWeek: 1 });
});

test('a first turn chosen for a new pattern is sent, also when it is the day the turns started on before', async (t) => {
	const bundle = turnsBundle();
	Object.assign(bundle.arrangements.find((entry) => entry.id === ID), { repeat: 'monthly', monthWeek: 1 });
	turnsOf(bundle).startDate = '2027-02-06';
	const page = await open(t, bundle, { answers: ({ route }) => (route === FORM ? json({ ok: true }) : null) });
	page.press(page.meeting('First Saturday of the month at 09:00'), 'Edit');
	const first = () => page.field(words('firstTurn'));
	assert.equal(first().value, '2027-02-06');
	page.set(first(), '2027-02-06');
	page.button('Save meeting').click();
	assert.equal(page.dialog(), null);
	assert.deepEqual(page.sent(), [], 'the stored first turn on the stored pattern is no change');

	page.press(page.meeting('First Saturday of the month at 09:00'), 'Edit');
	page.set(page.field('Repeats'), 'weekly');
	assert.equal(first().value, '2027-01-16');
	page.set(first(), '2027-02-06');
	page.button('Save meeting').click();
	await waitFor(() => page.idle() && page.dialog() === null, 'weekly from February');
	assert.deepEqual(page.sent().at(-1).body, { id: ID, rowVersion: 4, repeat: 'weekly', monthWeek: null, groupTurns: [2, 3, 4, 1], groupTurnsStartDate: '2027-02-06' });
});

/** The contract's Saturday 16 January 2027, at 14:00 for the congregation. */
function saturdayAfternoon() {
	return Object.assign(turnsBundle(), { today: turns.formFirstTurn.today, from: turns.formFirstTurn.today, now: '14:00' });
}

test('the first turn of a new meeting follows the time typed: not today once that is past, and the calendar neither', async (t) => {
	const page = await open(t, saturdayAfternoon(), { answers: ({ route }) => (route === FORM ? json({ ok: true }) : null) });
	page.press(page.content, 'Add a repeating meeting');
	const first = () => { const field = page.field(words('firstTurn')); return [field.min, field.value]; };
	const time = () => page.field('Start time (HH:MM)');
	// The brothers' turns stay as they are.
	page.set(page.field('Conductor'), 'turns');
	page.set(time(), '09:00');
	assert.equal(page.field('First turn date (optional)').value, '2027-01-16');

	page.set(page.field('Type'), 'cart_witnessing');
	page.set(page.field(words('whoGoes')), 'turns');
	assert.deepEqual(first(), ['2027-01-17', '2027-01-23']);
	page.set(time(), '15:0');
	page.set(time(), '15:00');
	assert.deepEqual(first(), ['2027-01-16', '2027-01-16']);
	page.set(time(), '14:00');
	assert.deepEqual(first(), ['2027-01-17', '2027-01-23']);
	page.set(page.field('Place'), 'Main Road shops');
	page.button('Add meeting').click();
	await waitFor(() => page.idle() && page.dialog() === null, 'added');
	assert.equal(page.sent().at(-1).body.groupTurnsStartDate, '2027-01-23');

	// A first turn that was chosen stays, whatever the time.
	page.press(page.content, 'Add a repeating meeting');
	page.set(page.field('Type'), 'cart_witnessing');
	page.set(page.field(words('whoGoes')), 'turns');
	page.set(page.field(words('firstTurn')), '2027-01-30');
	page.set(time(), '09:00');
	assert.deepEqual(first(), ['2027-01-17', '2027-01-30']);
});

test('after someone else\u2019s change the list and its first turn stay together, as typed or as they are now', async (t) => {
	const begun = turns.arrangementOnceBegun;
	/** Opens the form in the morning, lets [type] change it, and saves it twice: someone else changed the place first, after the meeting began. */
	const savedTwice = async (type) => {
		const bundle = turnsBundle();
		let refused = false;
		const page = await open(t, bundle, {
			answers: ({ route }) => {
				if (route !== FORM) return null;
				if (refused) return json({ ok: true });
				refused = true;
				const entry = bundle.arrangements.find((row) => row.id === ID);
				Object.assign(entry, { rowVersion: 5, locationLabel: 'Station' });
				Object.assign(entry.groupTurns, { startDate: begun.startDate, groups: begun.groups.map((id) => ({ id, name: `Group ${id}` })) });
				entry.groupTurns.dates[0].started = true;
				Object.assign(bundle, { today: begun.today, from: begun.today, now: begun.now });
				return refusal(409, 'stale_row', 'This meeting was changed meanwhile.');
			},
		});
		page.press(page.meeting('Every Saturday at 09:00'), 'Edit');
		type(page);
		page.button('Save meeting').click();
		await waitFor(() => page.idle() && page.dialogError().includes('what you typed is kept'), 'the newer meeting in the form');
		page.button('Save meeting').click();
		await waitFor(() => page.idle() && page.dialog() === null, 'saved');
		return page.sent().at(-1).body;
	};
	const up = (name) => (page) => [...page.dialog().querySelectorAll('button')].find((entry) => entry.getAttribute('aria-label') === name).click();
	// The list was typed: WordPress knows from its own first turn who has gone since.
	assert.deepEqual(await savedTwice(up('Up: 3. Group 4')), { id: ID, rowVersion: 5, groupTurns: [2, 4, 3, 1], groupTurnsStartDate: '2027-01-16' });
	// Only the first turn was chosen: the group that was at the top then goes on that date.
	assert.deepEqual(await savedTwice((page) => page.set(page.field(words('firstTurn')), '2027-01-30')), { id: ID, rowVersion: 5, groupTurns: [2, 3, 4, 1], groupTurnsStartDate: '2027-01-30' });
	// Neither: both are as they are now, so nothing is said of them.
	assert.deepEqual(await savedTwice((page) => page.set(page.field('Start time (HH:MM)'), '09:30')), { id: ID, rowVersion: 5, startTime: '09:30' });
	// Someone else put the first turn off, or chose another day, before it was over: that is theirs, and only the list is sent as typed.
	const chosen = async (change, startDate) => {
		const bundle = turnsBundle();
		let refused = false;
		const page = await open(t, bundle, {
			answers: ({ route }) => {
				if (route !== FORM) return null;
				if (refused) return json({ ok: true });
				refused = true;
				const entry = bundle.arrangements.find((row) => row.id === ID);
				Object.assign(entry, { rowVersion: 5, ...change });
				Object.assign(entry.groupTurns, { startDate, dates: [] });
				return refusal(409, 'stale_row', 'This meeting was changed meanwhile.');
			},
		});
		page.press(page.meeting('Every Saturday at 09:00'), 'Edit');
		up('Up: 3. Group 4')(page);
		page.button('Save meeting').click();
		await waitFor(() => page.idle() && page.dialogError().includes('what you typed is kept'), 'the newer meeting in the form');
		page.button('Save meeting').click();
		await waitFor(() => page.idle() && page.dialog() === null, 'saved');
		assert.deepEqual(page.sent().at(-1).body, { id: ID, rowVersion: 5, groupTurns: [2, 4, 3, 1], groupTurnsStartDate: startDate });
	};
	await chosen({}, '2027-03-06');
	await chosen({}, '2027-01-23');
	await chosen({ weekday: 7 }, '2027-01-17');
	await chosen({ repeat: 'monthly', monthWeek: 1 }, '2027-02-06');
	// A group was made active or inactive meanwhile: the list as it is now is shown, and what else was typed is kept.
	const groups = begun.groups;
	try {
		begun.groups = [3, 1, 2];
		assert.deepEqual(await savedTwice((page) => {
			up('Up: 3. Group 4')(page);
			page.set(page.field('Start time (HH:MM)'), '09:30');
		}), { id: ID, rowVersion: 5, startTime: '09:30' });
	} finally {
		begun.groups = groups;
	}
});

test('one group\u2019s meeting that is over for today starts to take turns next time', async (t) => {
	const bundle = saturdayAfternoon();
	Object.assign(bundle.arrangements.find((entry) => entry.id === ID), { groupId: 2, groupName: 'Group 2', groupTurns: null });
	bundle.meetings.push({ ...structuredClone(turns.arrangement.groupTurns.dates[0]), groupTurn: null, started: true });
	const page = await open(t, bundle, { answers: ({ route }) => (route === FORM ? json({ ok: true }) : null) });
	page.press(page.meeting('Every Saturday at 09:00'), 'Edit');
	page.set(page.field(words('whoGoes')), 'turns');
	assert.deepEqual([page.field(words('firstTurn')).min, page.field(words('firstTurn')).value], ['2027-01-17', '2027-01-23']);
	page.button('Save meeting').click();
	await waitFor(() => page.idle() && page.dialog() === null, 'turns started');
	assert.deepEqual(page.sent().at(-1).body, { id: ID, rowVersion: 4, groupId: 0, groupTurns: [1, 2, 3, 4], groupTurnsStartDate: '2027-01-23' });
});

test('the turns end with one group, or with another type, and whose meeting it is then is asked', async (t) => {
	const page = await open(t, turnsBundle(), { answers: ({ route }) => (route === FORM ? json({ ok: true }) : null) });
	const save = () => page.button('Save meeting').click();
	page.press(page.meeting('Every Saturday at 09:00'), 'Edit');
	page.set(page.field(words('whoGoes')), 'one');
	assert.deepEqual([page.field('Group').value, page.field('Group').options[0].textContent], ['', 'Choose group']);
	assert.ok(text(page.dialog()).includes(contract.wording.cartLine));
	save();
	assert.equal(page.dialogError(), 'Choose the group.');
	page.set(page.field('Group'), '2');
	save();
	await waitFor(() => page.idle() && page.dialog() === null, 'one group');
	assert.deepEqual(page.sent().at(-1).body, requests.turnOff.request);

	page.press(page.meeting('Every Saturday at 09:00'), 'Edit');
	page.set(page.field('Type'), 'midweek');
	assert.equal(page.field('Group').value, '', 'the whole congregation is not taken by itself');
	save();
	assert.equal(page.dialogError(), 'Choose the group.');
	page.set(page.field('Group'), '0');
	save();
	await waitFor(() => page.idle() && page.dialog() === null, 'another type');
	assert.deepEqual(page.sent().at(-1).body, { id: ID, rowVersion: 4, groupId: 0, type: 'midweek' });
});

test('one group\u2019s Cart Witnessing meeting starts to take turns, and is otherwise as before', async (t) => {
	const bundle = turnsBundle();
	const single = bundle.arrangements.find((entry) => entry.id === ID);
	Object.assign(single, { groupId: 2, groupName: 'Group 2', groupTurns: null });
	bundle.meetings.push({ ...structuredClone(turns.arrangement.groupTurns.dates[0]), groupTurn: null });
	const page = await open(t, bundle, { answers: ({ route }) => (route === FORM ? json({ ok: true }) : null) });
	const card = page.meeting('Every Saturday at 09:00');
	assert.deepEqual(text(card), ['Group 2', 'Place: Main Road shops']);
	assert.deepEqual(page.buttons(card), ['Edit', 'Retire']);
	assert.deepEqual(page.buttons(page.listed('2027-01-16')), ['Change this date', 'Cancel this date']);
	page.press(page.listed('2027-01-16'), 'Change this date');
	assert.ok(page.dialog().textContent.includes('Other weeks stay as they are.'));
	assert.ok(page.field('Group'));
	page.button('Close').click();
	assert.equal(page.dialog(), null);

	page.press(card, 'Edit');
	assert.deepEqual([page.field(words('whoGoes')).value, page.field('Group').value], ['one', '2']);
	page.set(page.field(words('whoGoes')), 'turns');
	page.button('Save meeting').click();
	await waitFor(() => page.idle() && page.dialog() === null, 'turns started');
	assert.deepEqual(page.sent().at(-1).body, { id: ID, rowVersion: 4, groupId: 0, groupTurns: [1, 2, 3, 4], groupTurnsStartDate: '2027-01-16' });
});

/* ---------------- An older ./core ---------------- */

test('a page that still holds an older core does not ask for these meetings and does not offer turns', async (t) => {
	const bundle = turnsBundle();
	// What WordPress answers without groupTurns=1.
	bundle.arrangements = bundle.arrangements.filter((entry) => entry.id !== ID);
	delete bundle.groupTurnsSupported;
	const page = await open(t, bundle, { olderCore: true });
	const asked = page.calls.filter((call) => call.route === 'field-service-meetings');
	assert.ok(asked.length > 0);
	for (const { query } of asked) assert.deepEqual(Object.keys(query).sort(), ['from', 'monthly', 'to', 'wholeCongregation']);
	page.press(page.content, 'Add a repeating meeting');
	page.set(page.field('Type'), 'cart_witnessing');
	assert.equal(page.field(words('whoGoes')), null);
	assert.ok(page.field('Group'));
	page.button('Close').click();
	page.press(page.content, 'Change this date');
	assert.ok(page.field('Group'));
});

/* ---------------- Dialog focus on redraw and conductor picker label ---------------- */

test('the repeating meeting form keeps focus across Type, Repeats, Conductor, and rotation controls, and labels Add a brother', async (t) => {
	const page = await open(t, turnsBundle());
	const control = (name) => [...page.dialog().querySelectorAll('[data-clm-fsm-control]')]
		.find((entry) => entry.dataset.clmFsmControl === name) ?? null;

	page.press(page.content, 'Add a repeating meeting');

	page.set(page.field('Type'), 'cart_witnessing');
	assert.equal(page.focused(), page.field('Type'), 'focus stays on Type after switching to Cart Witnessing');
	page.set(page.field('Type'), 'midweek');
	assert.equal(page.focused(), page.field('Type'), 'focus stays on Type after switching back to Midweek');

	page.set(page.field('Repeats'), 'monthly');
	assert.equal(page.focused(), page.field('Repeats'), 'focus stays on Repeats after switching to Monthly');
	page.set(page.field('Repeats'), 'weekly');
	assert.equal(page.focused(), page.field('Repeats'), 'focus stays on Repeats after switching to Weekly');

	page.set(page.field('Conductor'), 'turns');
	assert.equal(page.focused(), page.field('Conductor'), 'focus stays on Conductor after switching to Brothers take turns');

	const addSelect = page.field('Add a brother');
	assert.ok(addSelect, 'Add a brother select is wrapped in a labeledControl');
	assert.equal(addSelect.labels.length, 1, 'Add a brother select has a programmatic <label> association');
	assert.equal(addSelect.labels[0].querySelector('span')?.textContent, 'Add a brother');
	assert.equal(addSelect.options[0]?.textContent, 'Add a brother\u2026');

	page.set(addSelect, 'participant-elder-1');
	assert.equal(page.focused(), page.field('Add a brother'), 'focus stays on Add a brother while candidates remain');
	page.set(page.field('Add a brother'), 'participant-servant-2');
	assert.equal(page.focused(), page.field('Add a brother'));
	page.set(page.field('Add a brother'), 'participant-elder-3');
	assert.equal(page.field('Add a brother'), null, 'Add a brother disappears when no candidates remain');
	assert.equal(page.focused(), control('conductor-remove-participant-elder-3'), 'focus falls back to newly added row Remove button');

	control('conductor-up-participant-elder-3').click();
	assert.equal(page.focused(), control('conductor-up-participant-elder-3'), 'focus stays on Up while not at top boundary');
	control('conductor-up-participant-elder-3').click();
	assert.equal(control('conductor-up-participant-elder-3').disabled, true);
	assert.equal(page.focused(), control('conductor-down-participant-elder-3'), 'focus falls back to Down at top boundary');

	control('conductor-down-participant-elder-3').click();
	assert.equal(page.focused(), control('conductor-down-participant-elder-3'), 'focus stays on Down while not at bottom boundary');
	control('conductor-down-participant-elder-3').click();
	assert.equal(control('conductor-down-participant-elder-3').disabled, true);
	assert.equal(page.focused(), control('conductor-up-participant-elder-3'), 'focus falls back to Up at bottom boundary');

	control('conductor-remove-participant-elder-1').click();
	assert.equal(page.focused(), control('conductor-remove-participant-servant-2'), 'focus moves to next remaining row Remove button');
	control('conductor-remove-participant-elder-3').click();
	assert.equal(page.focused(), control('conductor-remove-participant-servant-2'), 'removing the last row focuses the previous remaining row Remove button');
	control('conductor-remove-participant-servant-2').click();
	assert.equal(page.focused(), page.field('Add a brother'), 'removing the final row falls back to Add a brother');
});

test('removing the last conductor with no candidates falls back to Conductor, colon IDs are safe, and the one-off date dialog keeps focus on Type', async (t) => {
	const specialA = 'cand:a_1';
	const specialB = 'cand:b_2';
	const bundle = turnsBundle();
	const arrangement = bundle.arrangements.find((entry) => entry.id !== ID);
	arrangement.conductorRotation = [
		{ participantId: specialA, name: 'Special A' },
		{ participantId: specialB, name: 'Special B' },
	];
	arrangement.conductorParticipantId = null;
	bundle.candidates = [];

	const page = await open(t, bundle);
	const control = (name) => [...page.dialog().querySelectorAll('[data-clm-fsm-control]')]
		.find((entry) => entry.dataset.clmFsmControl === name) ?? null;

	page.press(page.meeting('Every Saturday at 08:30'), 'Edit');
	control(`conductor-down-${specialA}`).click();
	assert.equal(page.focused(), control(`conductor-up-${specialA}`), 'special-character participant ID restores focus without selector errors');
	control(`conductor-remove-${specialA}`).click();
	assert.equal(page.focused(), control(`conductor-remove-${specialB}`));
	control(`conductor-remove-${specialB}`).click();
	assert.equal(page.field('Add a brother'), null, 'no candidates remain so Add a brother is absent');
	assert.equal(page.focused(), page.field('Conductor'), 'focus falls back to Conductor when no rows or candidates remain');
	page.button('Close').click();

	page.press(page.content, 'Add a one-off meeting');
	page.set(page.field('Type'), 'cart_witnessing');
	assert.equal(page.focused(), page.field('Type'), 'one-off dialog keeps focus on Type when switching to Cart Witnessing');
	page.set(page.field('Type'), 'afternoon_witnessing');
	assert.equal(page.focused(), page.field('Type'), 'one-off dialog keeps focus on Type when switching to Afternoon Witnessing');
});

