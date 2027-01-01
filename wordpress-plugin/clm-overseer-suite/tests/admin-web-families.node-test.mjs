// Node-native JSDOM tests (the filename keeps them out of Vitest) for the Families section of
// the administrator web app, on the contract it shares with the plugin and the Android app
// (contracts/fixtures/mobile-families-v1.json, since plugin 0.1.336): the list by service
// group, and adding, changing and deleting a family without ever reading an emergency record.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { JSDOM } from 'jsdom';
import { parseFamilies, parseFamilyDetail, renderOpsSection } from '../assets/admin-web-ops.mjs';

const fixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-families-v1.json', import.meta.url), 'utf8'));
const STYLES = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
const [sample, example] = fixture.families.families;
const SHAPE = /WordPress sent the families in an unexpected form\./;

/** GET /emergency-participants: who can be a member. The former member of the fixture is not in it. */
const participants = {
	participants: [
		{ id: example.members[0].participantId, groupId: 1, firstName: 'Alex', lastName: 'Example', active: true },
		{ id: example.members[1].participantId, groupId: 1, firstName: 'Jordan', lastName: 'Example', active: true },
		{ id: 'a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2009', groupId: 1, firstName: 'Robin', lastName: 'Sample', active: true },
	],
};

function setupDom(t) {
	const dom = new JSDOM('<!doctype html><html><body><div id="root"></div></body></html>', { url: 'https://example.test' });
	const globals = { window: dom.window, document: dom.window.document, Event: dom.window.Event };
	const previous = new Map(Object.keys(globals).map((name) => [name, Object.getOwnPropertyDescriptor(globalThis, name)]));
	for (const [name, value] of Object.entries(globals)) Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
	t.after(() => {
		for (const [name, descriptor] of previous) {
			if (descriptor) Object.defineProperty(globalThis, name, descriptor);
			else delete globalThis[name];
		}
		dom.window.close();
	});
	return dom.window.document;
}

const flush = (ms = 10) => new Promise((resolve) => setTimeout(resolve, ms));
const refused = (message, status = 409) => Object.assign(new Error(message), { status });

/** The section on the page, with WordPress's answers by "METHOD /path"; answers can be changed later. */
async function openFamilies(t, { answers = {}, scopes = ['emergency:read'], profile = { wpRole: 'clm_secretary' }, helpers = {} } = {}) {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const calls = [];
	const messages = [];
	const opened = [];
	let reload = null;
	const known = {
		'GET /families': () => structuredClone(fixture.families),
		'GET /emergency-participants': () => structuredClone(participants),
		[`GET /families/${example.id}`]: () => structuredClone(fixture.familyDetail),
		...answers,
	};
	const ctx = {
		scopes,
		profile,
		request: async (method, path, options = {}) => {
			calls.push({ method, path, body: options.body });
			const answer = known[`${method} ${path}`];
			if (!answer) throw new Error(`Unexpected request: ${method} ${path}`);
			return answer(options);
		},
		registerReload: (fn) => { reload = fn; },
		helpers: {
			showMessage: (text, kind) => messages.push({ text, kind }),
			openSection: (name) => opened.push(name),
			...helpers,
		},
	};
	await renderOpsSection('families', root, ctx);
	return {
		doc,
		root,
		calls,
		messages,
		opened,
		known,
		reload: (options) => reload(options),
		sent: () => calls.filter((call) => call.method !== 'GET'),
		list: () => root.querySelector('.clm-ops-list'),
		card: (name) => [...root.querySelectorAll('.clm-ops-list .clm-ops-card')].find((card) => card.querySelector('h4').textContent === name),
		dialog: () => doc.querySelector('.clm-ops-dialog-overlay [role="dialog"]'),
	};
}

const button = (scope, text) => [...scope.querySelectorAll('button')].find((node) => node.textContent === text) ?? null;
const field = (dialog, label) => [...dialog.querySelectorAll('label.clm-ops-field')]
	.find((node) => node.querySelector('.clm-ops-field-label').textContent.startsWith(label))
	.querySelector('input, select, textarea');
const checkbox = (scope, label) => [...scope.querySelectorAll('label.clm-ops-check')]
	.find((node) => node.textContent === label)?.querySelector('input') ?? null;
const memberCard = (dialog, name) => [...dialog.querySelectorAll('.clm-ops-card')].find((card) => card.querySelector('label').textContent.startsWith(name));

function tick(box, checked) {
	box.checked = checked;
	box.dispatchEvent(new globalThis.Event('change', { bubbles: true }));
}

/** The save button takes a second tap to confirm. */
function twice(node) {
	node.click();
	node.click();
}

/** Never an emergency record, an invitation or a deletion request, whatever was done. */
function assertNoEmergencyRead(calls) {
	const others = calls.filter(({ path }) => !/^\/families(?:\/|$)/.test(path) && path !== '/emergency-participants');
	assert.deepEqual(others, []);
}

test('Families lists each group in the congregation\'s order, with the members of every family and what they are for it', async (t) => {
	const shown = await openFamilies(t);
	assert.deepEqual(shown.calls, [{ method: 'GET', path: '/families', body: undefined }]);
	assert.deepEqual(
		[...shown.list().children].map((node) => (node.tagName === 'H3' ? node.textContent : node.querySelector('h4').textContent)),
		['Group 2', 'Sample family', 'Group 1', 'Example family']
	);
	const members = (name) => [...shown.card(name).querySelectorAll('li')].map((row) => [...row.children].map((node) => node.textContent));
	assert.deepEqual(members('Example family'), [
		['Alex Example', 'Father', 'Primary contact', 'Can send reports'],
		['Jordan Example', 'Daughter'],
	]);
	// Who has left is still a member, and says so.
	assert.deepEqual(members('Sample family'), [['Sam Sample', 'No longer current']]);
	assert.match(shown.card('Sample family').textContent, /No primary contact yet\./);
	assert.doesNotMatch(shown.card('Example family').textContent, /No primary contact yet\./);
	assert.doesNotMatch(shown.root.textContent, /household|emergency record|unavailable/i);
	// Each button's name tells which family it is for.
	assert.deepEqual(
		[...shown.list().querySelectorAll('button')].map((node) => [node.textContent, node.getAttribute('aria-label')]),
		[['Edit', 'Edit Sample family'], ['Delete', 'Delete Sample family'], ['Edit', 'Edit Example family'], ['Delete', 'Delete Example family']]
	);
	// Every class of the cards is in the stylesheet, or they would have no look at all.
	const used = new Set([...shown.root.querySelectorAll('[class]')].flatMap((node) => [...node.classList]));
	assert.deepEqual([...used].filter((name) => !new RegExp(`\\.${name}(?![\\w-])`).test(STYLES)), []);
});

test('the group filter shows one group, and a family of a group that is gone keeps its own heading', async (t) => {
	const gone = { ...structuredClone(example), id: 'fam-gone', name: 'Former group family', groupId: 9, groupLabel: 'Group 9' };
	const shown = await openFamilies(t, {
		answers: { 'GET /families': () => ({ groups: fixture.families.groups, families: [...fixture.families.families, gone] }) },
	});
	const headings = () => [...shown.list().querySelectorAll('h3')].map((node) => node.textContent);
	assert.deepEqual(headings(), ['Group 2', 'Group 1', 'Group 9']);
	const filter = shown.root.querySelector('select[aria-label="Filter families by group"]');
	assert.equal(filter.hidden, false);
	assert.deepEqual([...filter.options].map((option) => option.textContent), ['All groups', 'Group 2', 'Group 1']);
	filter.value = '1';
	filter.dispatchEvent(new globalThis.Event('change'));
	assert.deepEqual(headings(), ['Group 1']);
	assert.ok(shown.card('Example family'));
	assert.equal(shown.card('Sample family'), undefined);
	// The choice stays when the list is read again.
	await shown.reload();
	assert.deepEqual(headings(), ['Group 1']);
});

test('with no families yet the page says so, and not that they could not be read', async (t) => {
	const shown = await openFamilies(t, { answers: { 'GET /families': () => ({ groups: fixture.families.groups, families: [] }) } });
	assert.equal(shown.list().textContent, 'No families yet.');
	assert.equal(button(shown.root, 'Add family').disabled, false);
});

test('when the families cannot be read the page says why, and never that there are none', async (t) => {
	const shown = await openFamilies(t, { answers: { 'GET /families': () => { throw refused('You cannot manage families.', 403); } } });
	assert.match(shown.root.textContent, /You cannot manage families\./);
	assert.equal(shown.list().querySelector('.clm-ops-message')?.textContent, 'Families unavailable. Refresh to try again.');
	assert.equal(shown.list().querySelector('button[data-clm-retry="1"]')?.textContent, 'Try again');
	assert.doesNotMatch(shown.root.textContent, /No families yet|updated/i);
	assert.equal(button(shown.root, 'Add family').disabled, true, 'the groups are not known yet');
	assert.deepEqual(shown.messages.map((message) => message.kind), ['error']);

	shown.known['GET /families'] = () => structuredClone(fixture.families);
	button(shown.root, 'Refresh').click();
	await flush();
	assert.ok(shown.card('Example family'));
	assert.doesNotMatch(shown.root.textContent, /unavailable|You cannot manage families/);
	assert.equal(button(shown.root, 'Add family').disabled, false);
});

test('a refresh without a connection keeps the list that is there', async (t) => {
	const shown = await openFamilies(t);
	shown.known['GET /families'] = () => { throw Object.assign(new TypeError('Failed to fetch'), { networkFailure: true }); };
	await shown.reload({ preserveOnNetworkError: true });
	assert.ok(shown.card('Example family'));
	assert.doesNotMatch(shown.root.textContent, /unavailable/);
});

test('Add family sends the contract\'s request to /families, and the new family is in the list', async (t) => {
	const shown = await openFamilies(t, {
		answers: {
			'GET /families': () => ({ groups: fixture.families.groups, families: [sample] }),
			'POST /families': () => structuredClone(fixture.familyDetail),
		},
	});
	button(shown.root, 'Add family').click();
	await flush();
	const dialog = shown.dialog();
	assert.equal(dialog.querySelector('h3').textContent, 'Add family');
	assert.doesNotMatch(dialog.textContent, /household/i);
	const body = fixture.familyWriteRequest;
	field(dialog, 'Family name').value = body.name;
	field(dialog, 'Notes').value = body.notes;
	const group = field(dialog, 'Field service group');
	group.value = String(body.groupId);
	group.dispatchEvent(new globalThis.Event('change'));
	for (const [name, member] of [['Example, Alex', body.members[0]], ['Example, Jordan', body.members[1]]]) {
		tick(memberCard(dialog, name).querySelector('input[type="checkbox"]'), true);
		const relationship = field(memberCard(dialog, name), 'Relationship');
		relationship.value = member.relationship;
		relationship.dispatchEvent(new globalThis.Event('input'));
		if (member.canReportForFamily) tick(checkbox(memberCard(dialog, name), 'Can send reports'), true);
		if (member.isPrimaryContact) tick(checkbox(memberCard(dialog, name), 'Primary contact'), true);
	}
	shown.known['GET /families'] = () => structuredClone(fixture.families);
	twice(button(dialog, 'Create family'));
	await flush();
	assert.deepEqual(shown.sent(), [{ method: 'POST', path: '/families', body }]);
	assert.equal(shown.dialog(), null);
	assert.deepEqual(shown.messages, [{ text: 'Created Example family.', kind: 'success' }]);
	assert.ok(shown.card('Example family'));
	assert.equal(shown.doc.activeElement, button(shown.root, 'Add family'));
	assertNoEmergencyRead(shown.calls);
});

test('Edit reads the family with its notes first, so that saving it does not erase them', async (t) => {
	const shown = await openFamilies(t, { answers: { [`PATCH /families/${example.id}`]: () => structuredClone(fixture.familyDetail) } });
	button(shown.card('Example family'), 'Edit').click();
	await flush();
	const dialog = shown.dialog();
	assert.equal(dialog.querySelector('h3').textContent, 'Edit family');
	assert.equal(shown.doc.querySelectorAll('.clm-ops-dialog-overlay').length, 1);
	assert.equal(field(dialog, 'Notes').value, fixture.familyDetail.notes);
	twice(button(dialog, 'Save family'));
	await flush();
	assert.deepEqual(shown.sent(), [{ method: 'PATCH', path: `/families/${example.id}`, body: { ...fixture.familyWriteRequest, expectedUpdatedAt: fixture.familyDetail.updatedAt } }]);
	assert.deepEqual(shown.messages, [{ text: 'Updated Example family.', kind: 'success' }]);
	assert.equal(shown.dialog(), null);
	// The list was drawn again: the focus is on the same family's button of the new one.
	assert.equal(shown.doc.activeElement, button(shown.card('Example family'), 'Edit'));
	assert.ok(shown.doc.activeElement.isConnected);
	assert.equal(shown.calls.filter((call) => call.path === '/families').length, 2);
	assertNoEmergencyRead(shown.calls);
});

test('switching Primary contact keeps focus on the toggled checkbox and unchecks the previous one in place', async (t) => {
	const shown = await openFamilies(t, { answers: { [`PATCH /families/${example.id}`]: () => structuredClone(fixture.familyDetail) } });
	button(shown.card('Example family'), 'Edit').click();
	await flush();
	const dialog = shown.dialog();
	const alexCard = memberCard(dialog, 'Example, Alex');
	const jordanCard = memberCard(dialog, 'Example, Jordan');
	const alexPrimary = checkbox(alexCard, 'Primary contact');
	const jordanPrimary = checkbox(jordanCard, 'Primary contact');
	assert.equal(alexPrimary.checked, true);
	assert.equal(jordanPrimary.checked, false);

	jordanPrimary.focus();
	assert.equal(shown.doc.activeElement, jordanPrimary);
	tick(jordanPrimary, true);

	assert.equal(shown.doc.activeElement, jordanPrimary);
	assert.equal(jordanPrimary.isConnected, true);
	assert.equal(jordanPrimary.checked, true);
	assert.equal(alexPrimary.checked, false);

	// Unchecking a primary contact member and re-checking them keeps Primary contact unchecked.
	const jordanMemberCb = jordanCard.querySelector('input[type="checkbox"]');
	tick(jordanMemberCb, false);
	assert.equal(jordanPrimary.checked, false);
	tick(jordanMemberCb, true);
	assert.equal(jordanPrimary.checked, false);

	// Re-selecting Jordan as primary contact keeps focus and saves the updated flag.
	jordanPrimary.focus();
	tick(jordanPrimary, true);
	assert.equal(shown.doc.activeElement, jordanPrimary);
	assert.equal(jordanPrimary.isConnected, true);

	twice(button(dialog, 'Save family'));
	await flush();
	const sentMembers = shown.sent()[0].body.members;
	assert.equal(sentMembers.find((m) => m.participantId === example.members[0].participantId).isPrimaryContact, false);
	assert.equal(sentMembers.find((m) => m.participantId === example.members[1].participantId).isPrimaryContact, true);
});

test('a family that cannot be read is never opened for changing, and the dialog says why', async (t) => {
	const shown = await openFamilies(t, { answers: { [`GET /families/${example.id}`]: () => { throw refused('This family is gone.', 404); } } });
	const edit = button(shown.card('Example family'), 'Edit');
	edit.click();
	assert.match(shown.dialog().textContent, /Loading Example family/);
	await flush();
	assert.match(shown.dialog().querySelector('[role="alert"]').textContent, /^This family is gone\./);
	assert.equal(button(shown.dialog(), 'Save family'), null);
	button(shown.dialog(), 'Close').click();
	assert.equal(shown.dialog(), null);
	assert.equal(shown.doc.activeElement, edit);
	assert.deepEqual(shown.sent(), []);
});

test('Edit closed while the family is still read does not open the form afterwards', async (t) => {
	let answer = null;
	const shown = await openFamilies(t, { answers: { [`GET /families/${example.id}`]: () => new Promise((resolve) => { answer = resolve; }) } });
	button(shown.card('Example family'), 'Edit').click();
	await flush();
	button(shown.dialog(), 'Cancel').click();
	answer(structuredClone(fixture.familyDetail));
	await flush();
	assert.equal(shown.dialog(), null);
});

test('a member who is no longer current stays in the family unless somebody takes them out', async (t) => {
	const detail = { ...structuredClone(sample), notes: null };
	const shown = await openFamilies(t, {
		answers: { [`GET /families/${sample.id}`]: () => detail, [`PATCH /families/${sample.id}`]: () => detail },
	});
	button(shown.card('Sample family'), 'Edit').click();
	await flush();
	const member = memberCard(shown.dialog(), 'Sample, Sam');
	assert.equal(member.querySelector('label').textContent, 'Sample, Sam (no longer current)');
	assert.equal(member.querySelector('input').checked, true);
	twice(button(shown.dialog(), 'Save family'));
	await flush();
	assert.deepEqual(shown.sent()[0].body.members.map(({ participantId }) => participantId), [sample.members[0].participantId]);

	button(shown.card('Sample family'), 'Edit').click();
	await flush();
	tick(memberCard(shown.dialog(), 'Sample, Sam').querySelector('input'), false);
	twice(button(shown.dialog(), 'Save family'));
	await flush();
	assert.deepEqual(shown.sent()[1].body.members, []);
});

test('what WordPress refuses is said in the family form, which keeps what was typed', async (t) => {
	const shown = await openFamilies(t, {
		answers: { [`PATCH /families/${example.id}`]: () => { throw refused('Every family member must belong to the family group.'); } },
	});
	button(shown.card('Example family'), 'Edit').click();
	await flush();
	const dialog = shown.dialog();
	field(dialog, 'Family name').value = '';
	twice(button(dialog, 'Save family'));
	assert.match(dialog.textContent, /Enter a family name\./);
	assert.deepEqual(shown.sent(), []);
	field(dialog, 'Family name').value = 'Typed family';
	twice(button(dialog, 'Save family'));
	await flush();
	assert.equal(shown.dialog(), dialog);
	assert.match(dialog.textContent, /Every family member must belong to the family group\./);
	assert.equal(field(dialog, 'Family name').value, 'Typed family');
	assert.equal(button(dialog, 'Save family').disabled, false);
	assert.deepEqual(shown.messages, []);
});

test('a refused save gives the focus back to the button, never to a field', async (t) => {
	const shown = await openFamilies(t, {
		answers: { [`PATCH /families/${example.id}`]: () => { throw refused('Every family member must belong to the family group.'); } },
	});
	button(shown.card('Example family'), 'Edit').click();
	await flush();
	const dialog = shown.dialog();
	const save = button(dialog, 'Save family');
	save.focus();
	twice(save);
	await flush();
	assert.match(dialog.textContent, /must belong to the family group/);
	assert.equal(shown.doc.activeElement, save);
	// A tap on an iPhone gives the button no focus.
	save.blur();
	twice(save);
	await flush();
	assert.equal(shown.doc.activeElement, shown.doc.body);
});

test('Delete asks first and names what goes too; it stays on Families and the focus is not lost', async (t) => {
	const path = `POST /families/${example.id}/delete`;
	const shown = await openFamilies(t, { answers: { [path]: () => { throw refused('Try again in a moment.', 503); } } });
	const remove = button(shown.card('Example family'), 'Delete');
	remove.click();
	const dialog = shown.dialog();
	assert.ok(dialog, 'the question is on the page');
	assert.equal(dialog.querySelector('h3').textContent, 'Delete Example family?');
	assert.match(dialog.textContent, /This also deletes the family’s emergency record and invitations\..*It cannot be undone\./);
	assert.equal(shown.doc.activeElement, button(dialog, 'Cancel'), 'the harmless choice first');
	button(dialog, 'Cancel').click();
	assert.equal(shown.dialog(), null);
	assert.equal(shown.doc.activeElement, remove);
	assert.deepEqual(shown.sent(), []);

	// Refused: said in the dialog, and it can be tried again.
	remove.click();
	button(shown.dialog(), 'Delete family').click();
	assert.equal(button(shown.dialog(), 'Delete family').disabled, true);
	await flush();
	assert.match(shown.dialog().querySelector('[role="alert"]').textContent, /^Try again in a moment\./);
	assert.equal(button(shown.dialog(), 'Delete family').disabled, false);

	shown.known[path] = () => structuredClone(fixture.familyDelete);
	shown.known['GET /families'] = () => ({ groups: fixture.families.groups, families: [sample] });
	button(shown.dialog(), 'Delete family').click();
	await flush();
	assert.equal(shown.dialog(), null);
	assert.deepEqual(shown.sent().map((call) => `${call.method} ${call.path}`), Array(2).fill(path));
	assert.deepEqual(shown.messages, [{ text: 'Deleted Example family.', kind: 'success' }]);
	assert.equal(shown.card('Example family'), undefined);
	assert.ok(shown.card('Sample family'));
	assert.equal(shown.doc.activeElement, button(shown.root, 'Add family'), 'its own button went with it');
	assertNoEmergencyRead(shown.calls);
});

test('Families and Emergency lead to each other', async (t) => {
	const shown = await openFamilies(t);
	button(shown.root, 'Open Emergency').click();
	assert.deepEqual(shown.opened, ['emergency']);

	const emergency = async (profile, helpers) => {
		const root = shown.doc.createElement('div');
		shown.doc.body.append(root);
		await renderOpsSection('emergency', root, {
			scopes: ['emergency:read'],
			profile,
			request: async () => ({ canManageEmergency: true, groups: fixture.families.groups, families: [] }),
			helpers: { showMessage: () => {}, ...helpers },
		});
		return root;
	};
	const openSection = (name) => shown.opened.push(name);
	button(await emergency({ wpRole: 'clm_coordinator' }, { openSection }), 'Open Families').click();
	assert.deepEqual(shown.opened, ['emergency', 'families']);
	// Not for who has no Families, nor in a shell that cannot go there.
	assert.equal(button(await emergency({ wpRole: 'clm_group_overseer' }, { openSection }), 'Open Families'), null);
	assert.equal(button(await emergency({ wpRole: 'clm_coordinator' }, {}), 'Open Families'), null);
});

test('an account that may not manage families reads nothing and is told who can', async (t) => {
	for (const options of [{ profile: { wpRole: 'clm_group_overseer' } }, { scopes: [] }]) {
		const shown = await openFamilies(t, options);
		assert.deepEqual(shown.calls, []);
		assert.match(shown.root.textContent, /Only the Coordinator and the Secretary can manage families\./);
	}
});

test('an answer that is not the contract\'s is refused as a whole', () => {
	assert.deepEqual(parseFamilies(fixture.families).groups, fixture.families.groups);
	assert.deepEqual(parseFamilies(fixture.families).families.map((family) => family.name), ['Sample family', 'Example family']);
	assert.equal(parseFamilyDetail(fixture.familyDetail).notes, fixture.familyDetail.notes);
	assert.equal(parseFamilyDetail({ ...fixture.familyDetail, notes: null }).notes, null);
	for (const raw of [null, [], {}, { groups: [] }, { groups: [], families: {} }, { groups: [{ id: '1', label: 'Group 1' }], families: [] }]) {
		assert.throws(() => parseFamilies(raw), SHAPE);
	}
	const withMember = (change) => ({ ...fixture.families, families: [{ ...example, members: [{ ...example.members[0], ...change }] }] });
	for (const change of [{ current: undefined }, { isPrimaryContact: 1 }, { canReportForFamily: 'yes' }, { participantId: '' }, { firstName: null }, { relationship: 3 }]) {
		assert.throws(() => parseFamilies(withMember(change)), SHAPE, JSON.stringify(change));
	}
	for (const change of [{ id: '' }, { groupId: 0 }, { groupLabel: null }, { name: ' ' }, { members: null }]) {
		assert.throws(() => parseFamilies({ ...fixture.families, families: [{ ...example, ...change }] }), SHAPE, JSON.stringify(change));
	}
	// Notes that did not come along must not be saved as no notes.
	assert.throws(() => parseFamilyDetail(example), SHAPE);
});

test('no text in the web apps says "household": it is a family everywhere', () => {
	for (const name of ['admin-web-ops.mjs', 'admin-web-app.mjs', 'participant-web-app.mjs']) {
		const lines = readFileSync(new URL(`../assets/${name}`, import.meta.url), 'utf8').split('\n');
		// Not the comments, nor the names in the code (data.household, call.householdName, clm-household-list).
		const texts = lines.filter((line) => !/^\s*(?:\*|\/[*/])/.test(line) && /(?:^|[\s"'`])households?(?=[\s"'`,?!’]|\.(?![A-Za-z]))/i.test(line));
		assert.deepEqual(texts, [], name);
	}
});

test('each name in the People switcher is as wide as it needs, so that none breaks in the middle', () => {
	const rule = STYLES.match(/\.clm-ops-segmented--fit button \{([^}]*)\}/);
	assert.match(rule?.[1] ?? '', /min-width: fit-content;/);
});
