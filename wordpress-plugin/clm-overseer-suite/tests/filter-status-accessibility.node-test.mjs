// What a screen reader is told after a filter changed a list (WCAG 2.2 SC 4.1.3), in the web app, its
// administrator sections and the WordPress console. The clock is the test's own: nothing waits for real time.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { JSDOM } from 'jsdom';
import {
	createFilterStatusRegion,
	createPublicWitnessingView,
	FILTER_STATUS_DEBOUNCE_MS,
	parseShepherdingOverview,
	shepherdingHouseholdPicker,
	shepherdingOverviewView,
} from '../assets/participant-web-core-v1.mjs';
import { renderOpsSection } from '../assets/admin-web-ops.mjs';

const ADMIN_APP_JS = readFileSync(new URL('../assets/admin-app.js', import.meta.url), 'utf8');
const contractFixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const FAMILIES = contractFixture('mobile-families-v1.json').families;
const SHEPHERDING_OVERVIEW = contractFixture('mobile-shepherding-overview-v1.json').overview;
const WITNESSING = contractFixture('mobile-public-witnessing-v1.json').list;

/** Lets answers that are ready arrive; timers stay where they are. */
const settle = async () => {
	for (let turn = 0; turn < 5; turn += 1) await new Promise((resolve) => setImmediate(resolve));
};

function setupGlobals(t, html = '<!doctype html><html><body><div id="root"></div></body></html>') {
	const dom = new JSDOM(html, { url: 'https://example.test/wp-admin/admin.php?page=clm-shepherding' });
	const globals = {
		window: dom.window,
		document: dom.window.document,
		Event: dom.window.Event,
		MouseEvent: dom.window.MouseEvent,
		KeyboardEvent: dom.window.KeyboardEvent,
		HTMLElement: dom.window.HTMLElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		Node: dom.window.Node,
		Element: dom.window.Element,
		MutationObserver: dom.window.MutationObserver,
	};
	const previous = new Map(Object.keys(globals).map((name) => [name, Object.getOwnPropertyDescriptor(globalThis, name)]));
	for (const [name, value] of Object.entries(globals)) {
		Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
	}
	t.mock.timers.enable({ apis: ['setTimeout'] });
	t.after(() => {
		for (const [name, descriptor] of previous) {
			if (descriptor) Object.defineProperty(globalThis, name, descriptor);
			else delete globalThis[name];
		}
		dom.window.close();
	});
	return dom;
}

/** Types into a search field, as one key press. */
function type(dom, field, text) {
	field.value = text;
	field.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
}

function choose(dom, select, value) {
	select.value = value;
	select.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
}

/** Every text that came into a line, in order: what is read out. */
function heard(dom, node) {
	const texts = [];
	const observer = new dom.window.MutationObserver(() => { if (node.textContent) texts.push(node.textContent); });
	observer.observe(node, { childList: true, characterData: true, subtree: true });
	return texts;
}

const pause = async (t) => {
	t.mock.timers.tick(FILTER_STATUS_DEBOUNCE_MS);
	await settle();
};

function assertHiddenStatus(node) {
	assert.equal(node.className, 'clm-sr-only', 'nobody sees it');
	assert.equal(node.getAttribute('role'), 'status');
	assert.equal(node.getAttribute('aria-live'), 'polite');
	assert.equal(node.getAttribute('aria-atomic'), 'true');
	assert.equal(node.textContent, '', 'it is there before it says anything');
}

test('the result is said once, when typing stops', async (t) => {
	const dom = setupGlobals(t);
	const status = createFilterStatusRegion(dom.window.document);
	assertHiddenStatus(status.node);
	dom.window.document.body.append(status.node);
	const said = heard(dom, status.node);
	const count = (number, typed) => status.announceCount(number, 'outline', 'outlines', 'No outlines match.', typed);

	count(12, true);
	t.mock.timers.tick(FILTER_STATUS_DEBOUNCE_MS - 1);
	count(3, true);
	t.mock.timers.tick(FILTER_STATUS_DEBOUNCE_MS - 1);
	await settle();
	assert.deepEqual(said, [], 'nothing while typing goes on');
	await pause(t);
	assert.deepEqual(said, ['3 outlines match.']);

	count(3, true);
	await pause(t);
	assert.equal(said.length, 1, 'the same result is not said again');

	count(1, true);
	await pause(t);
	count(0, true);
	await pause(t);
	count(12, false);
	await pause(t);
	count(1, false);
	await pause(t);
	// Another choice that shows as many is still answered.
	count(1, false);
	await pause(t);
	assert.deepEqual(said.slice(1), ['1 outline matches.', 'No outlines match.', '12 outlines shown.', '1 outline shown.', '1 outline shown.']);

	count(5, true);
	status.clear();
	await pause(t);
	assert.equal(status.node.textContent, '', 'clear takes back what was said and what was waiting');

	count(5, true);
	status.node.remove();
	await pause(t);
	assert.equal(status.node.textContent, '', 'a page that is gone says nothing');
});

test('Public witnessing answers a filter, not the page being opened or read again', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;
	const container = doc.getElementById('root');
	const view = createPublicWitnessingView({
		doc,
		container,
		request: async () => structuredClone(WITNESSING),
		confirm: () => {},
		say: () => {},
		failed: () => false,
		notApproved: () => {},
	});
	await view.load();
	const status = container.querySelector('[role="status"]');
	assertHiddenStatus(status);
	const said = heard(dom, status);
	await pause(t);
	assert.deepEqual(said, []);

	const filter = (id) => container.querySelector(`button[data-clm-pw-filter="${id}"]`);
	filter('mine').click();
	assert.equal(container.querySelector('[role="status"]'), status, 'the line stays on the page while the list is drawn anew');
	assert.equal(container.querySelectorAll('.clm-ops-segmented').length, 1, 'and what was there goes');
	await pause(t);
	filter('free').click();
	await pause(t);
	const free = WITNESSING.shifts.filter((shift) => shift.canBook).length;
	assert.deepEqual(said, ['1 shift shown.', `${free} shifts shown.`]);

	await view.load({ quiet: true });
	await pause(t);
	assert.equal(said.length, 2);
	assert.equal(status.textContent, '', 'no count of an older list is left behind');

	filter('mine').click();
	view.clear();
	await pause(t);
	assert.equal(said.length, 2);
	assert.equal(container.childNodes.length, 0);
});

test('the household picker counts who matches, not who is ticked and stays in sight', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;
	const person = (id, displayName) => ({ id, displayName, groupName: 'Group 1', lastName: displayName.split(' ')[1] });
	const picker = shepherdingHouseholdPicker(doc, {
		sections: [
			{ kind: 'single', entry: person('p1', 'Alan Elder') },
			{ kind: 'family', label: 'Sample family', members: [person('p2', 'Dora Publisher'), person('p3', 'Sam Publisher')] },
		],
		selectedIds: ['p1'],
	});
	doc.body.append(picker);
	const status = picker.querySelector('[role="status"]');
	assertHiddenStatus(status);
	const said = heard(dom, status);
	const search = picker.querySelector('input[type="search"]');

	for (const text of ['sample', 'dora', 'zzz', '']) {
		type(dom, search, text);
		await pause(t);
	}
	assert.deepEqual(said, ['2 publishers match.', '1 publisher matches.', 'No publishers or families match.', '3 publishers shown.']);

	const box = picker.querySelectorAll('input[type="checkbox"]')[0];
	box.click();
	await pause(t);
	assert.equal(said.length, 4, 'ticking somebody is no search');

	type(dom, search, 'dora');
	picker.clmClearFilterStatus();
	await pause(t);
	assert.equal(said.length, 4, 'a dialog that closed says nothing more');
});

test('Last visits: the count line says a group, the hidden line everything else, never both', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;
	const view = shepherdingOverviewView(doc, {
		overview: parseShepherdingOverview(SHEPHERDING_OVERVIEW),
		filters: { view: 'due', group: null, query: '' },
		onAddCall: () => {},
	});
	doc.body.append(view);
	const [count, status, ...more] = view.querySelectorAll('[role="status"]');
	assert.equal(more.length, 0);
	assertHiddenStatus(status);
	const counted = heard(dom, count);
	const said = heard(dom, status);
	await pause(t);
	assert.deepEqual([counted, said], [[], []]);

	[...view.querySelectorAll('button')].find((button) => button.textContent === 'Everyone').click();
	await pause(t);
	assert.deepEqual(said, ['4 publishers shown.']);

	const group = view.querySelector('select');
	const search = view.querySelector('input[type="search"]');
	choose(dom, group, '1');
	await pause(t);
	assert.equal(counted.length, 1);
	assert.equal(said.length, 1, 'the count line has said it');

	type(dom, search, 'dora');
	await pause(t);
	type(dom, search, 'zzz');
	await pause(t);
	assert.deepEqual(said.slice(1), ['1 publisher matches.', 'No publishers match.']);
	assert.equal(counted.length, 1);

	view.clmShowOverview(parseShepherdingOverview(SHEPHERDING_OVERVIEW));
	await pause(t);
	assert.deepEqual([counted.length, said.length], [1, 3], 'a refresh without a change is silent');
});

test('Families and Emergency in the administrator web app answer the group filter only', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;
	const open = async (name, answers) => {
		const root = doc.createElement('div');
		doc.body.append(root);
		let reload = null;
		await renderOpsSection(name, root, {
			scopes: ['emergency:read', 'emergency:write'],
			profile: { wpRole: 'clm_secretary' },
			request: async (method, path) => {
				const answer = answers[path];
				if (answer === undefined) throw new Error(`Unexpected ${method} ${path}`);
				if (answer instanceof Error) throw answer;
				return structuredClone(answer);
			},
			registerReload: (callback) => { reload = callback; },
			helpers: { showMessage: () => {} },
		});
		await pause(t);
		const status = root.querySelector('.clm-ops-body > [role="status"]');
		assertHiddenStatus(status);
		return { root, status, said: heard(dom, status), select: () => root.querySelector('select[aria-label="Filter families by group"]'), reload: (options) => reload(options) };
	};

	const families = await open('families', { '/families': FAMILIES });
	choose(dom, families.select(), '2');
	await pause(t);
	choose(dom, families.select(), '0');
	await pause(t);
	assert.deepEqual(families.said, ['1 family shown.', '2 families shown.']);
	await families.reload();
	await pause(t);
	assert.equal(families.said.length, 2);

	const answers = {
		'/emergency-families': {
			canManageEmergency: true,
			groups: [{ id: 1, label: 'Group 1' }, { id: 2, label: 'Group 2' }],
			families: [{ id: 10, name: 'Example', groupId: 1, memberCount: 2, hasRecord: true }],
		},
		'/emergency-deletion-requests': { requests: [] },
	};
	const emergency = await open('emergency', answers);
	const shown = () => [...emergency.root.querySelectorAll('.clm-ops-list > .clm-ops-message')].map((node) => node.textContent);
	assert.deepEqual(shown(), ['1 family'], 'the count people see is in the list, as before');
	choose(dom, emergency.select(), '1');
	await pause(t);
	choose(dom, emergency.select(), '2');
	await pause(t);
	assert.deepEqual(emergency.said, ['1 family shown.', 'No families are recorded for your groups yet.']);
	assert.deepEqual(shown(), ['No families are recorded for your groups yet.']);

	// A refresh that found no connection puts back what was there, the count too.
	choose(dom, emergency.select(), '1');
	await pause(t);
	answers['/emergency-families'] = Object.assign(new Error('offline'), { code: 'local_network_unavailable' });
	await emergency.reload({ preserveOnNetworkError: true });
	assert.deepEqual(shown(), ['1 family']);
});

test('the outline picker of a speaker answers in its dialog and is silent once that closed', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;
	const root = doc.getElementById('root');
	await renderOpsSection('talk-details', root, {
		scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
		profile: { wpRole: 'clm_public_talk_coordinator' },
		request: async (method, path) => {
			if (path === '/public-talk-programme') {
				return {
					outlines: [
						{ id: 'ol-1', number: '1', title: 'How Well Do You Know God?', active: true },
						{ id: 'ol-2', number: '2', title: 'Will You Be a Survivor?', active: true },
					],
					speakers: [{ id: 'sp-1', name: 'Alan Elder', active: true, approved: true, outlineIds: ['ol-1'] }],
					visitingSpeakers: [],
					suggestions: [],
				};
			}
			return { today: '2027-01-01', talks: [], weeks: [], canEdit: true };
		},
		helpers: { showMessage: () => {} },
	});
	await settle();
	const press = async (text) => {
		[...doc.querySelectorAll('button')].find((button) => button.textContent.trim() === text).click();
		await settle();
	};
	await press('Programme');
	await press('Edit outlines');
	const dialog = doc.querySelector('[role="dialog"][aria-modal="true"]');
	const status = dialog.querySelector('[role="status"]:not([data-clm-confirm-status])');
	assertHiddenStatus(status);
	const said = heard(dom, status);
	const search = dialog.querySelector('input[type="search"]');
	for (const text of ['survivor', 'zzz', '']) {
		type(dom, search, text);
		await pause(t);
	}
	assert.deepEqual(said, ['1 outline matches.', 'No outlines match.', '2 outlines shown.']);
	assert.equal(dialog.querySelectorAll('.clm-talk-outline-list p').length, 0, 'no new words in sight');

	type(dom, search, 'survivor');
	await press('Cancel');
	assert.equal(dialog.isConnected, false);
	await pause(t);
	assert.equal(said.length, 3);
	assert.equal(status.textContent, '');
});

/** The WordPress console on one module, with answer(path) for what it reads. */
async function openConsole(t, settings, answer) {
	const dom = setupGlobals(t, '<!doctype html><html><body><div id="clm-overseer-app"></div></body></html>');
	dom.window.setTimeout = (...args) => globalThis.setTimeout(...args);
	dom.window.clearTimeout = (timer) => globalThis.clearTimeout(timer);
	dom.window.CLM_OVERSEER = { restRoot: 'https://example.test/wp-json/clm/v1/', nonce: 'test-nonce', ...settings };
	dom.window.fetch = async (url) => ({
		ok: true,
		status: 200,
		headers: { get: (name) => (String(name).toLowerCase() === 'content-type' ? 'application/json' : null) },
		json: async () => structuredClone(answer(String(url))),
		text: async () => JSON.stringify(answer(String(url))),
	});
	// Without scripts of its own this window evaluates in Node's scope, where fetch is Node's.
	const nodeFetch = globalThis.fetch;
	globalThis.fetch = dom.window.fetch;
	t.after(() => { globalThis.fetch = nodeFetch; });
	dom.window.eval(ADMIN_APP_JS);
	const mount = dom.window.document.querySelector('#clm-overseer-app');
	return {
		dom,
		mount,
		/** Presses a button as soon as the page has it, and waits for what it opens. */
		press: async (name, opens) => {
			const find = () => [...mount.querySelectorAll('button')].find((button) => name.test(button.textContent.trim()));
			for (const there of [find, () => mount.querySelector(opens)]) {
				for (let turn = 0; !there(); turn += 1) {
					assert.ok(turn < 2000, `${name} or ${opens} never came`);
					t.mock.timers.tick(0);
					await settle();
				}
				if (there === find) find().click();
			}
		},
	};
}

test('the group builder of the WordPress console says how many names match', async (t) => {
	const { dom, mount, press } = await openConsole(t, {
		module: 'groups',
		canManageGroups: true,
		canManageGroupBuilder: true,
		canManageParticipants: true,
		caps: { clm_manage_groups: true, clm_manage_participants: true },
	}, (path) => {
		if (path.includes('groups/builder')) {
			return {
				hasDraft: false,
				version: 0,
				groups: [{ id: 1, label: 'Group 1', active: true }],
				participants: [
					{ id: 101, firstName: 'Alan', lastName: 'Elder', groupId: 1, active: true },
					{ id: 102, firstName: 'Dora', lastName: 'Publisher', groupId: null, active: true },
				],
				assignments: { 101: 1, 102: null },
				leadership: {},
				retiredGroupIds: [],
				conflicts: [],
			};
		}
		if (path.includes('groups/participant-rosters')) return { participants: [] };
		if (path.includes('groups?deleteChecks=1')) return { groups: [{ id: 1, label: 'Group 1', active: true }] };
		return {};
	});
	await press(/group builder/i, 'input[name="groupBuilderFilter"]');
	const status = mount.querySelector('p.clm-sr-only[role="status"]');
	assertHiddenStatus(status);
	const said = heard(dom, status);
	const filter = mount.querySelector('input[name="groupBuilderFilter"]');
	filter.focus();
	type(dom, filter, 'e');
	for (const text of ['dora', 'zzz', '']) {
		type(dom, filter, text);
		await pause(t);
	}
	assert.deepEqual(said, ['1 participant matches.', 'No participants match.', '2 participants shown.']);
	assert.equal(dom.window.document.activeElement, filter);
});

test('Last visits of the WordPress console: the count line says a group, the hidden line everything else', async (t) => {
	const { dom, mount, press } = await openConsole(t, {
		module: 'shepherding',
		siteDate: '2027-01-15',
		caps: { clm_manage_shepherding: true },
	}, (path) => {
		if (path.includes('overview')) return SHEPHERDING_OVERVIEW;
		return path.includes('shepherding') ? { calls: [], households: [], visitors: [], today: '2027-01-15' } : {};
	});
	await press(/^Last visits$/, 'input[name="lastVisitsSearch"]');
	const [count, status, ...more] = mount.querySelectorAll('p[role="status"]');
	assert.equal(more.length, 0);
	assertHiddenStatus(status);
	const counted = heard(dom, count);
	const said = heard(dom, status);
	await press(/^Everyone$/, '#clm-last-visits');
	await pause(t);
	choose(dom, mount.querySelector('select[name="lastVisitsGroup"]'), '0');
	await pause(t);
	type(dom, mount.querySelector('input[name="lastVisitsSearch"]'), 'zzz');
	await pause(t);
	assert.deepEqual(said, ['4 publishers shown.', 'No publishers match.']);
	assert.equal(counted.length, 1);
});
