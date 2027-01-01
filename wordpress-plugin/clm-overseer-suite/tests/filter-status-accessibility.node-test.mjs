// Node-native JSDOM tests for the shared debounced filter-status helper
// (WCAG 2.2 SC 4.1.3 Status Messages / Technique ARIA22) across Participant Web App,
// Administrator Web App, and WordPress Admin Console views.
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
const PARTICIPANT_APP_MJS = readFileSync(new URL('../assets/participant-web-app.mjs', import.meta.url), 'utf8');
const ADMIN_WEB_APP_MJS = readFileSync(new URL('../assets/admin-web-app.mjs', import.meta.url), 'utf8');
const FAMILIES_FIXTURE = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-families-v1.json', import.meta.url), 'utf8'));
const SHEPHERDING_OVERVIEW_FIXTURE = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-shepherding-overview-v1.json', import.meta.url), 'utf8'));
const WITNESSING_FIXTURE = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-public-witnessing-v1.json', import.meta.url), 'utf8'));

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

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
	t.after(() => {
		for (const [name, descriptor] of previous) {
			if (descriptor) Object.defineProperty(globalThis, name, descriptor);
			else delete globalThis[name];
		}
		dom.window.close();
	});
	return dom;
}

function assertPoliteStatusNode(node, label) {
	assert.ok(node, `${label}: status node should exist`);
	assert.equal(node.tagName, 'P', `${label}: status node should be a <p>`);
	assert.equal(node.getAttribute('role'), 'status', `${label}: role="status"`);
	assert.equal(node.getAttribute('aria-live'), 'polite', `${label}: aria-live="polite"`);
	assert.equal(node.getAttribute('aria-atomic'), 'true', `${label}: aria-atomic="true"`);
}

test('createFilterStatusRegion mounts ARIA22 attributes, debounces rapid input, skips duplicates, and cancels cleanly', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;

	assert.ok(FILTER_STATUS_DEBOUNCE_MS >= 250 && FILTER_STATUS_DEBOUNCE_MS <= 300);

	const hidden = createFilterStatusRegion(doc, { debounceMs: 30 });
	assertPoliteStatusNode(hidden.node, 'sr-only helper');
	assert.ok(hidden.node.classList.contains('clm-sr-only'));
	assert.equal(hidden.node.textContent, '');
	doc.body.append(hidden.node);

	// Rapid debounced updates coalesce into a single settled announcement.
	hidden.announceDebounced('5 matches.');
	hidden.announceDebounced('2 matches.');
	hidden.announceDebounced('1 match.');
	assert.equal(hidden.node.textContent, '', 'should not update before debounce window');
	await sleep(50);
	assert.equal(hidden.node.textContent, '1 match.');

	// Immediate announcement cancels pending debounce and writes right away.
	hidden.announceDebounced('stale');
	hidden.announceNow('3 items shown.');
	assert.equal(hidden.node.textContent, '3 items shown.');
	await sleep(50);
	assert.equal(hidden.node.textContent, '3 items shown.');

	// Cancel stops a pending debounced write.
	hidden.announceDebounced('should not write');
	hidden.cancel();
	await sleep(50);
	assert.equal(hidden.node.textContent, '3 items shown.');

	// Detached node does not write after unmount.
	hidden.announceDebounced('after detach');
	hidden.node.remove();
	await sleep(50);
	assert.equal(hidden.node.textContent, '3 items shown.');

	// Visible variant omits .clm-sr-only and accepts a custom className.
	const visible = createFilterStatusRegion(doc, { visible: true, className: 'clm-ops-message' });
	assertPoliteStatusNode(visible.node, 'visible helper');
	assert.equal(visible.node.className, 'clm-ops-message');
	visible.announceNow('2 families');
	assert.equal(visible.node.textContent, '2 families');
	visible.clear();
	assert.equal(visible.node.textContent, '');
});

test('Public Witnessing filter bar keeps one pre-mounted status node and announces chip changes immediately', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;
	const container = doc.getElementById('root');

	const view = createPublicWitnessingView({
		doc,
		container,
		request: async () => structuredClone(WITNESSING_FIXTURE.list),
		confirm: () => {},
		say: () => {},
		failed: () => false,
		notApproved: () => {},
	});

	await view.load();
	const statusNode = container.querySelector('p[role="status"]');
	assertPoliteStatusNode(statusNode, 'Public Witnessing');
	assert.equal(statusNode.textContent, '');

	const freeChip = container.querySelector('button[data-clm-pw-filter="free"]');
	freeChip.click();
	assert.equal(container.querySelector('p[role="status"]'), statusNode, 'same status node stays mounted across filter redraws');
	assert.match(statusNode.textContent, /shift(?:s)? shown\.|There is no shift with a free place you can book\./);
	assert.equal(doc.activeElement?.dataset?.clmPwFilter, 'free', 'focus stays on selected filter chip');

	const mineChip = container.querySelector('button[data-clm-pw-filter="mine"]');
	mineChip.click();
	assert.equal(container.querySelector('p[role="status"]'), statusNode);
	assert.match(statusNode.textContent, /shift(?:s)? shown\.|You have not booked a shift\./);
	assert.equal(doc.activeElement?.dataset?.clmPwFilter, 'mine');
});

test('Shepherding Household Picker mounts polite status inside modal dialog, debounces search, and cancels on close', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;
	const dialog = doc.createElement('div');
	dialog.setAttribute('role', 'dialog');
	dialog.setAttribute('aria-modal', 'true');
	doc.body.append(dialog);

	const picker = shepherdingHouseholdPicker(doc, {
		sections: [
			{ kind: 'single', entry: { id: 'p1', displayName: 'Alex Example', groupName: 'Group 1', lastName: 'Example' } },
			{ kind: 'single', entry: { id: 'p2', displayName: 'Jordan Sample', groupName: 'Group 2', lastName: 'Sample' } },
		],
		selectedIds: [],
	});
	dialog.append(picker);

	const statusNode = dialog.querySelector('p[role="status"]');
	assertPoliteStatusNode(statusNode, 'Shepherding Household Picker');
	assert.ok(dialog.contains(statusNode), 'status node lives inside aria-modal dialog');

	const input = dialog.querySelector('input[type="search"]');
	input.focus();
	input.value = 'Alex';
	input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	assert.equal(doc.activeElement, input, 'focus stays in search input');
	assert.equal(statusNode.textContent, '', 'debounced before window elapses');

	await sleep(FILTER_STATUS_DEBOUNCE_MS + 40);
	assert.equal(statusNode.textContent, '1 publisher matches.');

	input.value = 'zzzzz';
	input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	await sleep(FILTER_STATUS_DEBOUNCE_MS + 40);
	assert.equal(statusNode.textContent, 'No publishers or families match.');

	// Cancelling on dialog close prevents pending writes.
	input.value = 'Jordan';
	input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	picker.clmCancelFilterStatus();
	await sleep(FILTER_STATUS_DEBOUNCE_MS + 40);
	assert.equal(statusNode.textContent, 'No publishers or families match.');
});

test('Shepherding Last Visits (participant-web-core-v1) announces view toggles immediately and search debounced', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;
	const parsed = parseShepherdingOverview(SHEPHERDING_OVERVIEW_FIXTURE.overview);
	const filters = { view: 'due', group: null, query: '' };
	const view = shepherdingOverviewView(doc, {
		overview: parsed,
		filters,
		onAddCall: () => {},
	});
	doc.body.append(view);

	const statusNodes = [...view.querySelectorAll('p[role="status"]')];
	assert.equal(statusNodes.length, 2, 'visible due count + sr-only filter status');
	const [countNode, filterNode] = statusNodes;
	assertPoliteStatusNode(countNode, 'Last Visits visible count');
	assertPoliteStatusNode(filterNode, 'Last Visits filter status');
	assert.ok(!countNode.classList.contains('clm-sr-only'));
	assert.ok(filterNode.classList.contains('clm-sr-only'));

	// Switching view chip announces immediately.
	const everyoneBtn = [...view.querySelectorAll('button')].find((b) => b.textContent === 'Everyone');
	everyoneBtn.focus();
	everyoneBtn.click();
	assert.equal(filterNode.textContent, `${parsed.publishers.length} publishers shown.`);
	assert.equal(doc.activeElement, everyoneBtn);

	// Searching announces debounced while keeping focus in the input.
	const search = view.querySelector('input[type="search"]');
	search.focus();
	search.value = 'no-such-person';
	search.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	assert.equal(doc.activeElement, search);
	await sleep(FILTER_STATUS_DEBOUNCE_MS + 40);
	assert.equal(filterNode.textContent, 'No publishers match.');
});

test('Administrator Web Ops Families and Emergency views announce group filter changes immediately', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;

	// 1. Families view
	const familiesRoot = doc.createElement('div');
	doc.body.append(familiesRoot);
	await renderOpsSection('families', familiesRoot, {
		scopes: ['emergency:read'],
		profile: { wpRole: 'clm_secretary' },
		request: async (method, path) => {
			if (method === 'GET' && path === '/families') return structuredClone(FAMILIES_FIXTURE.families);
			throw new Error(`Unexpected ${method} ${path}`);
		},
		helpers: { showMessage: () => {} },
	});
	const famStatus = familiesRoot.querySelector('p[role="status"]');
	assertPoliteStatusNode(famStatus, 'Ops Families');
	const famSelect = familiesRoot.querySelector('select[aria-label="Filter families by group"]');
	assert.ok(famSelect && !famSelect.hidden);
	famSelect.focus();
	famSelect.value = String(FAMILIES_FIXTURE.families.groups[0].id);
	famSelect.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	assert.match(famStatus.textContent, /famil(?:y|ies) shown\.|No families in this group yet\./);
	assert.equal(doc.activeElement, famSelect);

	// 2. Emergency Families view
	const emergencyRoot = doc.createElement('div');
	doc.body.append(emergencyRoot);
	await renderOpsSection('emergency', emergencyRoot, {
		scopes: ['emergency:read', 'emergency:write'],
		profile: { wpRole: 'clm_secretary' },
		request: async (method, path) => {
			if (method === 'GET' && path === '/emergency-families') {
				return {
					canManageEmergency: true,
					groups: [
						{ id: 1, label: 'Group 1' },
						{ id: 2, label: 'Group 2' },
					],
					families: [
						{ id: 10, name: 'Example', groupId: 1, memberCount: 2, hasRecord: true },
					],
				};
			}
			if (method === 'GET' && path === '/emergency-deletion-requests') {
				return { requests: [] };
			}
			throw new Error(`Unexpected ${method} ${path}`);
		},
		helpers: { showMessage: () => {} },
	});
	await sleep(20);
	const emStatus = emergencyRoot.querySelector('p.clm-ops-message[role="status"]');
	assertPoliteStatusNode(emStatus, 'Ops Emergency Families');
	assert.equal(emStatus.textContent, '1 family');
	const emSelect = emergencyRoot.querySelector('select[aria-label="Filter families by group"]');
	assert.ok(emSelect, 'Emergency group filter select should exist');
	emSelect.focus();
	emSelect.value = '2';
	emSelect.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
	assert.equal(emStatus.textContent, 'No families are recorded for your groups yet.');
	assert.equal(doc.activeElement, emSelect);
});

test('Administrator Web Ops Local Speaker Outlines picker mounts status inside modal, shows zero-match text, and cancels on close', async (t) => {
	const dom = setupGlobals(t);
	const doc = dom.window.document;
	const root = doc.getElementById('root');

	await renderOpsSection('talk-details', root, {
		scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
		profile: { wpRole: 'clm_public_talk_coordinator' },
		request: async (method, path) => {
			if (method === 'GET' && (path === '/public-talks' || path === '/schedule')) {
				return { today: '2027-01-01', talks: [], weeks: [], canEdit: true };
			}
			if (method === 'GET' && path === '/public-talk-programme') {
				return {
					outlines: [
						{ id: 'ol-1', number: '1', title: 'How Well Do You Know God?', active: true },
						{ id: 'ol-2', number: '2', title: 'Will You Be a Survivor?', active: true },
					],
					speakers: [
						{ id: 'sp-1', name: 'Alex Speaker', active: true, approved: true, outlineIds: ['ol-1'] },
					],
					visitingSpeakers: [],
					suggestions: [],
				};
			}
			throw new Error(`Unexpected ${method} ${path}`);
		},
		helpers: { showMessage: () => {} },
	});
	await sleep(20);

	const programmeTab = [...root.querySelectorAll('button')].find((b) => /^Programme$/i.test(b.textContent.trim()));
	assert.ok(programmeTab, 'Programme tab should exist');
	programmeTab.click();
	await sleep(20);
	const editBtn = [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Edit outlines');
	assert.ok(editBtn, 'Local speaker Edit outlines button should exist');
	editBtn.click();

	const dialog = doc.querySelector('[role="dialog"][aria-modal="true"]');
	assert.ok(dialog, 'modal dialog should open');
	const statusNode = dialog.querySelector('p.clm-sr-only[role="status"]:not([data-clm-confirm-status])');
	assertPoliteStatusNode(statusNode, 'Local Speaker Outlines picker');
	assert.ok(dialog.contains(statusNode));

	const searchInput = dialog.querySelector('input[type="search"]');
	searchInput.focus();
	searchInput.value = 'no-match-outline';
	searchInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	assert.equal(doc.activeElement, searchInput);

	const emptyMsg = [...dialog.querySelectorAll('.clm-talk-outline-list p.clm-ops-message')].find((p) => p.textContent === 'No outlines match.');
	assert.ok(emptyMsg && !emptyMsg.hidden, 'visible empty-state message shown when zero outlines match');

	await sleep(FILTER_STATUS_DEBOUNCE_MS + 40);
	assert.equal(statusNode.textContent, 'No outlines match.');

	// Close modal while a timer is pending and ensure no late update happens.
	searchInput.value = 'Survivor';
	searchInput.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
	const cancelBtn = [...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Cancel');
	cancelBtn.click();
	await sleep(FILTER_STATUS_DEBOUNCE_MS + 40);
	assert.equal(statusNode.textContent, 'No outlines match.');
});

test('WordPress Admin Console Group Builder and Shepherding Last Visits announce filter updates politely', async (t) => {
	// 1. Group Builder
	const gbDom = setupGlobals(t, '<!doctype html><html><body><div id="clm-overseer-app"></div></body></html>');
	gbDom.window.CLM_OVERSEER = {
		module: 'groups',
		restRoot: 'https://example.test/wp-json/clm/v1/',
		nonce: 'test-nonce',
		canManageGroups: true,
		canManageGroupBuilder: true,
		canManageParticipants: true,
		caps: { clm_manage_groups: true, clm_manage_participants: true },
	};
	const prevFetch = globalThis.fetch;
	t.after(() => { globalThis.fetch = prevFetch; });
	gbDom.window.fetch = async (url) => {
		const path = String(url);
		const json = (data) => ({
			ok: true,
			status: 200,
			headers: { get: (k) => (String(k).toLowerCase() === 'content-type' ? 'application/json' : null) },
			json: async () => data,
			text: async () => JSON.stringify(data),
		});
		if (path.includes('groups/builder')) {
			return json({
				hasDraft: false,
				version: 0,
				groups: [{ id: 1, label: 'Group 1', active: true }],
				participants: [
					{ id: 101, firstName: 'Alex', lastName: 'Example', groupId: 1, active: true },
					{ id: 102, firstName: 'Jordan', lastName: 'Sample', groupId: null, active: true },
				],
				assignments: { 101: 1, 102: null },
				leadership: {},
				retiredGroupIds: [],
				conflicts: [],
			});
		}
		if (path.includes('groups/participant-rosters')) return json({ participants: [] });
		if (path.includes('groups?deleteChecks=1')) return json({ groups: [{ id: 1, label: 'Group 1', active: true }] });
		return json({});
	};
	globalThis.fetch = gbDom.window.fetch;
	gbDom.window.eval(ADMIN_APP_JS);
	const gbMount = gbDom.window.document.querySelector('#clm-overseer-app');
	for (let i = 0; i < 40; i += 1) {
		const openBuilder = [...gbMount.querySelectorAll('button')].find((b) => /Group builder/i.test(b.textContent));
		if (openBuilder) {
			openBuilder.click();
			break;
		}
		await sleep(15);
	}
	let gbFilter = null;
	for (let i = 0; i < 40; i += 1) {
		gbFilter = gbMount.querySelector('input[name="groupBuilderFilter"]');
		if (gbFilter) break;
		await sleep(15);
	}
	assert.ok(gbFilter, 'Group Builder filter input should render');
	const gbStatus = gbMount.querySelector('p.clm-sr-only[role="status"]');
	assertPoliteStatusNode(gbStatus, 'WP Admin Group Builder');

	gbFilter.focus();
	gbFilter.value = 'Alex';
	gbFilter.dispatchEvent(new gbDom.window.Event('input', { bubbles: true }));
	assert.equal(gbDom.window.document.activeElement, gbFilter);
	await sleep(FILTER_STATUS_DEBOUNCE_MS + 40);
	assert.equal(gbStatus.textContent, '1 participant matches.');

	gbFilter.value = 'no-such-name';
	gbFilter.dispatchEvent(new gbDom.window.Event('input', { bubbles: true }));
	await sleep(FILTER_STATUS_DEBOUNCE_MS + 40);
	assert.equal(gbStatus.textContent, 'No participants match.');

	// 2. Shepherding Last Visits
	const lvDom = setupGlobals(t, '<!doctype html><html><body><div id="clm-overseer-app"></div></body></html>');
	lvDom.window.CLM_OVERSEER = {
		module: 'shepherding',
		restRoot: 'https://example.test/wp-json/clm/v1/',
		nonce: 'test-nonce',
		siteDate: '2027-01-15',
		caps: { clm_manage_shepherding: true },
	};
	lvDom.window.fetch = async (url) => {
		const path = String(url);
		const json = (data) => ({
			ok: true,
			status: 200,
			headers: { get: (k) => (String(k).toLowerCase() === 'content-type' ? 'application/json' : null) },
			json: async () => data,
			text: async () => JSON.stringify(data),
		});
		if (path.includes('overview')) {
			return json(structuredClone(SHEPHERDING_OVERVIEW_FIXTURE.overview));
		}
		if (path.includes('shepherding')) {
			return json({ calls: [], households: [], visitors: [], today: '2027-01-15' });
		}
		return json({});
	};
	globalThis.fetch = lvDom.window.fetch;
	lvDom.window.eval(ADMIN_APP_JS);
	const lvMount = lvDom.window.document.querySelector('#clm-overseer-app');
	for (let i = 0; i < 40; i += 1) {
		const tab = [...lvMount.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Last visits');
		if (tab) {
			tab.click();
			break;
		}
		await sleep(15);
	}
	let lvSearch = null;
	for (let i = 0; i < 40; i += 1) {
		lvSearch = lvMount.querySelector('input[name="lastVisitsSearch"]');
		if (lvSearch) break;
		await sleep(15);
	}
	assert.ok(lvSearch, 'WP Admin Last Visits search input should render');
	const lvStatusNodes = [...lvMount.querySelectorAll('p[role="status"]')];
	assert.equal(lvStatusNodes.length, 2, 'visible due count + sr-only filter status');
	const [lvCount, lvFilterStatus] = lvStatusNodes;
	assertPoliteStatusNode(lvCount, 'WP Admin Last Visits count');
	assertPoliteStatusNode(lvFilterStatus, 'WP Admin Last Visits filter status');

	const everyoneBtn = [...lvMount.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Everyone');
	everyoneBtn.click();
	assert.match(lvFilterStatus.textContent, /publishers shown\.$/);

	lvSearch.focus();
	lvSearch.value = 'no-match-publisher';
	lvSearch.dispatchEvent(new lvDom.window.Event('input', { bubbles: true }));
	assert.equal(lvDom.window.document.activeElement, lvSearch);
	await sleep(FILTER_STATUS_DEBOUNCE_MS + 40);
	assert.equal(lvFilterStatus.textContent, 'No publishers match.');
});

test('Participant Web App and Administrator Web App outline and shepherding views wire createFilterStatusRegion and zero-match empty states', () => {
	assert.match(PARTICIPANT_APP_MJS, /createFilterStatusRegion/);
	assert.match(PARTICIPANT_APP_MJS, /const emptyState = element\("p", "clm-empty-state", "No outlines match\."\);/);
	assert.match(PARTICIPANT_APP_MJS, /const shepherdingCallsFilterStatus = createFilterStatusRegion\(document\);/);
	assert.match(PARTICIPANT_APP_MJS, /shepherdingCallsFilterStatus\.announceNow/);
	assert.match(ADMIN_WEB_APP_MJS, /function makeFilterStatusRegion\(/);
	assert.match(ADMIN_WEB_APP_MJS, /const emptyState = element\("p", "clm-empty-state", "No outlines match\."\);/);
	assert.match(ADMIN_WEB_APP_MJS, /householdField\.clmCancelFilterStatus = \(\) => filterStatus\.cancel\(\);/);
});
