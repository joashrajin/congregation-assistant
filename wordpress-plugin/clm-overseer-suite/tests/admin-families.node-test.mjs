// The Families page of the WordPress console (assets/admin-app.js, plugin
// 0.1.336), and the family dialog it shares with the Emergency screen, against
// contracts/fixtures/mobile-families-v1.json: WordPress sends the console the
// same entries as the apps.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import ts from 'typescript';
import { contractFixture, deferred, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';
import { assertButtonsLabelInName } from './support/label-in-name-guard.mjs';

const fixture = contractFixture('mobile-families-v1.json');
const [sample, example] = fixture.families.families;
const [alex, jordan] = example.members;
const notes = fixture.familyDetail.notes;
const navigation = {
	families: { hub: 'people', page: 'clm-overseer-people', tab: 'families' },
	emergency: { hub: 'care', page: 'clm-overseer-care', tab: 'emergency' }
};
const participants = [...sample.members, ...example.members].map((member) => ({
	id: member.participantId,
	groupId: member === sample.members[0] ? sample.groupId : example.groupId,
	firstName: member.firstName,
	lastName: member.lastName,
	active: member.current
}));
const emergencySummary = (family) => ({
	id: family.id, groupId: family.groupId, name: family.name, memberCount: family.memberCount,
	hasRecord: false, recordUpdatedAt: null, hasActiveInvite: false
});
const infoRequest = {
	request: { enabled: false, message: 'Please look at your details.', revision: 0, requestedAt: '', version: 'v0' },
	defaultMessage: 'Please look at your details.', limits: { messageMaxLength: 480 }, canSave: true,
	families: [], unassignedCount: 0, counts: { total: 2, completed: 0, app: 0, link: 2, overseer: 0 }
};

/** The console on one screen, with a server that remembers which families there are. */
function start(t, { module = 'families', families = fixture.families.families, answer = () => null, config = {}, styles = false } = {}) {
	let stored = structuredClone(families);
	const page = startConsole(t, {
		module,
		caps: { clm_view_emergency: true, clm_manage_emergency: true },
		config: { navigation, ...config },
		styles,
		answer: (request) => {
			const own = answer(request);
			if (own) return own;
			const call = `${request.method} ${request.path}`;
			if (call === 'GET families') return json(stored);
			if (call === `GET families/${example.id}`) return json(fixture.familyDetail);
			if (call === 'GET groups') return json(fixture.families.groups.map((group) => ({ ...group, active: true })));
			if (call === 'GET emergency/participants') return json(participants);
			if (call === 'GET emergency/families') return json(stored.map(emergencySummary));
			if (call === `GET emergency/families/${example.id}`) return json({ ...fixture.familyDetail, record: null, invites: [] });
			if (call === 'GET emergency/info-request') return json(infoRequest);
			if (call === 'GET emergency/deletion-requests') return json([]);
			if (request.method === 'DELETE') {
				stored = stored.filter((family) => request.path !== `emergency/families/${family.id}`);
				return json({ success: true });
			}
			if (request.method === 'POST' || request.method === 'PATCH') return json(fixture.familyDetail);
			return null;
		}
	});
	return page;
}

const reads = (page, path) => page.requests.filter((request) => request.method === 'GET' && request.path === path).length;
const cellsOf = (page, name) => {
	const row = [...page.mount.querySelectorAll('.clm-table tbody tr')].find((item) => item.cells[0].textContent === name);
	return row && [...row.cells].map((cell) => cell.textContent.trim());
};
const emergencyRowButton = (page, name, text) => {
	const row = [...page.mount.querySelectorAll('.clm-emergency-family-list tbody tr')].find((item) => item.cells[0].textContent === name);
	return page.button(text, row);
};

test('lists the families by group in the order WordPress sends, with members, primary contact and who can send reports', async (t) => {
	const page = start(t);
	await waitFor(() => cellsOf(page, example.name), 'the families');

	assert.deepEqual([...page.mount.querySelectorAll('h3')].map((heading) => heading.textContent), ['Group 2', 'Group 1'], 'not sorted by name');
	assert.deepEqual(cellsOf(page, example.name).slice(1, 4), ['Alex ExampleJordan Example', 'Alex Example', 'Alex Example']);
	assert.deepEqual(cellsOf(page, sample.name).slice(1, 4), ['Sam Sample Inactive or left', 'Not chosen yet', 'Nobody']);
	assertButtonsLabelInName(page.mount, 'the Families page');

	assert.deepEqual([...new Set(page.requests.map((request) => request.path))].sort(), ['emergency/participants', 'families', 'groups'], 'no emergency record, invitation or request is read');
	const link = [...page.mount.querySelectorAll('a')].find((item) => item.textContent === 'Open Emergency');
	assert.equal(link.getAttribute('href'), '?page=clm-overseer-care&tab=emergency');
	assert.doesNotMatch(page.mount.textContent, /Invite primary contact|null|undefined/);
});

test('someone without the Emergency screen gets no link to it', async (t) => {
	const page = start(t, { config: { navigation: { families: navigation.families } } });
	await waitFor(() => cellsOf(page, example.name), 'the families');
	assert.equal([...page.mount.querySelectorAll('a')].some((item) => item.textContent === 'Open Emergency'), false);
});

test('searches by member and group, and clears again', async (t) => {
	const page = start(t);
	await waitFor(() => cellsOf(page, example.name), 'the families');
	page.set(page.mount.querySelector('input[name="familiesSearch"]'), 'jordan');
	assert.ok(cellsOf(page, example.name));
	assert.equal(cellsOf(page, sample.name), undefined);
	page.set(page.mount.querySelector('select[name="familiesGroupFilter"]'), '2');
	assert.match(page.mount.textContent, /No families match the current search and filters\./);
	page.button('Clear filters', page.mount.querySelector('.clm-empty')).click();
	assert.ok(cellsOf(page, example.name) && cellsOf(page, sample.name));
});

test('says that there are no families only when WordPress says so', async (t) => {
	const held = deferred();
	const page = start(t, { families: [], answer: (request) => (request.path === 'families' ? held.promise : null) });
	await waitFor(() => reads(page, 'families') === 1, 'the request');
	assert.match(page.mount.textContent, /Loading families/);
	assert.doesNotMatch(page.mount.textContent, /no families yet/i);
	held.resolve(json([]));
	await waitFor(() => /There are no families yet\. Choose “Add family”/.test(page.mount.textContent), 'the empty page');
	assert.ok(page.hasButton('Add family'));
});

test('a list that cannot be read is an error with a way to try again, never an empty page', async (t) => {
	for (const refusal of [() => restError('clm_internal_error', 'Families could not be read safely.', 500), () => json({})]) {
		let refuse = true;
		const page = start(t, { answer: (request) => (request.path === 'families' && refuse ? refusal() : null) });
		await waitFor(() => page.hasButton('Try again'), 'the error');
		assert.match(page.mount.textContent, /could not be/);
		assert.doesNotMatch(page.mount.textContent, /no families yet/i);
		refuse = false;
		page.button('Try again').click();
		await waitFor(() => cellsOf(page, example.name), 'the families after trying again');
	}
});

for (const [screen, source, edit] of [
	['families', 'families', (page) => page.button(`Edit family: ${example.name}`)],
	['emergency', 'emergency/families', (page) => emergencyRowButton(page, example.name, 'Edit family')]
]) {
	test(`changing only the name keeps the private notes, on the ${screen} screen`, async (t) => {
		const page = start(t, { module: screen });
		await waitFor(() => cellsOf(page, example.name), 'the families');
		edit(page).click();
		await waitFor(() => page.dialog(), 'the dialog');
		assert.equal(reads(page, `${source}/${example.id}`), 1, 'the family itself is read first');
		const dialog = page.dialog();
		assert.equal(dialog.querySelector('textarea[name="notes"]').value, notes);

		page.set(dialog.querySelector('input[name="name"]'), 'Renamed family');
		page.button('Update family', dialog).click();
		await waitFor(() => /Family updated\./.test(page.mount.textContent), 'the saved message');
		assert.deepEqual(page.writes().map((request) => [request.method, request.path, request.body]), [[
			'PATCH', `emergency/families/${example.id}`,
			{ ...fixture.familyWriteRequest, name: 'Renamed family', notes, expectedUpdatedAt: fixture.familyDetail.updatedAt }
		]]);
		assert.equal(page.dialog(), null);
		assert.equal(reads(page, source), 2, 'the same screen is read again');
		assert.equal(reads(page, screen === 'families' ? 'emergency/families' : 'families'), 0, 'and not the other one');
		if (screen === 'families') assert.equal(reads(page, `emergency/families/${example.id}`), 0, 'the Families page never reveals the family');
	});
}

test('the emergency details are saved as a change to the version that was opened, and a refusal keeps what was typed', async (t) => {
	const address = { line1: '1 Example Street', city: 'Exampleville', country: 'Exampleland' };
	const record = {
		id: 'record-1', familyId: example.id, groupId: 1, source: 'overseer_entry', consentHash: null, updatedAt: '2030-01-09 08:15:00',
		payload: { contactName: 'Alex Example', contactPhone: '+1 555 014 8200', currentAddress: address, emergencyContactName: 'Pat Sample', emergencyContactPhone: '+1 555 014 8201', emergencyAddress: address }
	};
	let stored = record;
	const page = start(t, {
		module: 'emergency',
		answer: (request) => {
			if (request.method === 'PUT') return restError('clm_stale_row', 'The family saved newer emergency details, so nothing was saved.', 409);
			if (request.path === `emergency/families/${example.id}`) return json({ ...fixture.familyDetail, record: stored && { id: stored.id, source: stored.source }, invites: [] });
			if (request.path === 'emergency/records/record-1') return json(stored);
			return null;
		}
	});
	await waitFor(() => cellsOf(page, example.name), 'the families');
	const open = () => emergencyRowButton(page, example.name, 'Add record').click();
	open();
	await waitFor(() => page.dialog(), 'the record');
	page.button('Update manual record', page.dialog()).click();
	await waitFor(() => page.dialog()?.querySelector('input[name="contactPhone"]'), 'the form');
	page.set(page.dialog().querySelector('input[name="contactPhone"]'), '+1 555 014 8299');
	page.button('Update record', page.dialog()).click();
	await waitFor(() => /newer emergency details/.test(page.dialog()?.textContent), 'the refusal');
	assert.equal(page.writes()[0].body.expectedUpdatedAt, record.updatedAt);
	assert.equal(page.dialog().querySelector('input[name="contactPhone"]').value, '+1 555 014 8299');

	stored = null;
	page.button('Cancel', page.dialog()).click();
	await waitFor(() => !page.dialog(), 'the form to close');
	open();
	await waitFor(() => page.dialog()?.querySelector('input[name="contactPhone"]'), 'an empty form');
	for (const [name, value] of Object.entries({ contactName: 'A', contactPhone: '1', emergencyContactName: 'B', emergencyContactPhone: '2', currentLine1: 'x', currentCity: 'x', currentCountry: 'x', emergencyLine1: 'x', emergencyCity: 'x', emergencyCountry: 'x' })) {
		page.set(page.dialog().querySelector(`input[name="${name}"]`), value);
	}
	page.button('Add record', page.dialog()).click();
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.equal(page.writes()[1].body.expectedUpdatedAt, null, 'no record was seen');
});

test('the dialog does not open when the family cannot be read, so nothing can be erased', async (t) => {
	const page = start(t, {
		answer: (request) => (request.path === `families/${example.id}` ? restError('clm_not_found', 'Family not found.', 404) : null)
	});
	await waitFor(() => cellsOf(page, example.name), 'the families');
	page.button(`Edit family: ${example.name}`).click();
	await waitFor(() => /Family not found\./.test(page.mount.textContent), 'the refusal');
	assert.equal(page.dialog(), null);
	assert.ok(cellsOf(page, example.name), 'the list stays');
});

test('the dialog marks who is inactive or has left', async (t) => {
	const page = start(t, {
		answer: (request) => (request.path === 'emergency/participants'
			? json(participants.map((person) => ({ ...person, active: person.id !== jordan.participantId })))
			: null)
	});
	await waitFor(() => cellsOf(page, example.name), 'the families');
	page.button(`Edit family: ${example.name}`).click();
	await waitFor(() => page.dialog(), 'the dialog');
	const names = [...page.dialog().querySelectorAll('.clm-member-list tbody tr:not([hidden])')].map((row) => row.cells[1].textContent);
	assert.deepEqual(names, [`${alex.firstName} ${alex.lastName}`, `${jordan.firstName} ${jordan.lastName}Inactive or left`]);
});

// The participants are read when the page is opened, the family when it is edited.
for (const [way, screen, open] of [
	['Edit family on the families screen', 'families', (page) => page.button(`Edit family: ${example.name}`).click()],
	['Edit family on the emergency screen', 'emergency', (page) => emergencyRowButton(page, example.name, 'Edit family').click()],
	['Invite primary contact', 'emergency', (page) => emergencyRowButton(page, example.name, 'Invite primary contact').click()],
	['Choose primary contact, under Manage invite', 'emergency', async (page) => {
		emergencyRowButton(page, example.name, 'Manage invite').click();
		await waitFor(() => page.dialog() && page.hasButton('Choose primary contact', page.dialog()), 'the invitations');
		page.button('Choose primary contact', page.dialog()).click();
	}]
]) {
	const casey = { ...jordan, id: 'member-casey', participantId: 'casey', firstName: 'Casey', canReportForFamily: true };
	for (const [cause, now, names] of [
		['a member who was added elsewhere', { members: [alex, jordan, casey] }, ['Alex Example', 'Jordan Example', 'Casey Example']],
		['every member of a family that the Group Builder moved', { groupId: sample.groupId }, ['Alex Example', 'Jordan Example', 'Sam Sample']]
	]) {
		test(`${way} shows and keeps ${cause} since the page was opened`, async (t) => {
			const family = { ...fixture.familyDetail, ...now };
			// Only a family without a primary contact gets from its invitation to the family dialog.
			if (!way.startsWith('Edit')) family.members = family.members.map((member) => ({ ...member, isPrimaryContact: false }));
			const invites = way.includes('Manage') ? [{ id: 'invite-1', label: '', expiresAt: '2099-01-01 00:00:00', disabled: false, maxUses: 1, useCount: 0 }] : [];
			const page = start(t, {
				module: screen,
				answer: (request) => {
					if (request.method !== 'GET') return null;
					if (request.path === `families/${example.id}`) return json(family);
					if (request.path === `emergency/families/${example.id}`) return json({ ...family, record: null, invites });
					if (request.path === 'emergency/families') return json(fixture.families.families.map((item) => ({ ...emergencySummary(item), hasActiveInvite: invites.length > 0 })));
					return null;
				}
			});
			await waitFor(() => cellsOf(page, example.name), 'the families');
			await open(page);
			await waitFor(() => page.dialog()?.querySelector('.clm-member-list'), 'the family dialog');
			const dialog = page.dialog();
			const rows = [...dialog.querySelectorAll('.clm-member-list tbody tr:not([hidden])')];
			assert.deepEqual(rows.map((row) => row.cells[1].textContent.replace('Inactive or left', '')), names);
			assert.equal(dialog.querySelector('select[name="groupId"]').value, String(family.groupId));

			page.button('Update family', dialog).click();
			await waitFor(() => page.writes().length === 1, 'the save');
			assert.deepEqual(page.writes()[0].body, {
				groupId: family.groupId,
				name: family.name,
				notes,
				members: family.members.map((member) => ({
					participantId: member.participantId,
					relationship: member.relationship || '',
					isPrimaryContact: member.isPrimaryContact,
					canReportForFamily: member.canReportForFamily
				})),
				expectedUpdatedAt: family.updatedAt
			});
		});
	}
}

test('on a phone a wide table scrolls by itself and widens neither the page nor the dialog', async (t) => {
	const page = start(t, { styles: true });
	const style = (element) => page.window.getComputedStyle(element);
	await waitFor(() => cellsOf(page, example.name), 'the families');
	page.button(`Edit family: ${example.name}`).click();
	await waitFor(() => page.dialog(), 'the dialog');
	const lists = [...page.mount.querySelectorAll('.clm-table')];
	const members = page.dialog().querySelector('.clm-member-list .clm-table');
	assert.ok(lists.length && lists.every((list) => list.querySelector('th .screen-reader-text')), 'the hidden “Actions” heading that widened the page');
	for (const wrap of [...lists, members].map((list) => list.parentElement)) {
		// Hidden text is placed absolutely: outside a positioned box it is not clipped by the scrolling one.
		assert.equal(style(wrap).position, 'relative');
		assert.match(style(wrap).overflowX || style(wrap).overflow, /auto/);
	}
	// A fieldset is as wide as its content unless it is told otherwise.
	assert.match(style(members.closest('fieldset')).minWidth, /^0(px)?$/);
});

for (const [screen, remove, other] of [
	['families', (page) => page.button(`Delete family: ${example.name}`), 'emergency/families'],
	['emergency', (page) => emergencyRowButton(page, example.name, 'Delete family'), 'families']
]) {
	test(`deleting says what goes too, and stays on the ${screen} screen`, async (t) => {
		const page = start(t, { module: screen });
		await waitFor(() => cellsOf(page, example.name), 'the families');
		page.answerConfirm(false);
		remove(page).click();
		await waitFor(() => page.confirms.length === 1, 'the question');
		assert.match(page.confirms[0], /emergency information of Example family, its invitations and its requests to delete information\. It cannot be undone\./);
		assert.deepEqual(page.writes(), []);

		page.answerConfirm(true);
		await waitFor(() => !page.dialog(), 'the question to close');
		remove(page).click();
		await waitFor(() => /Example family is deleted/.test(page.mount.textContent), 'the deleted message');
		assert.deepEqual(page.writes().map((request) => [request.method, request.path]), [['DELETE', `emergency/families/${example.id}`]]);
		assert.equal(cellsOf(page, example.name), undefined);
		assert.ok(cellsOf(page, sample.name), 'the other family is still listed');
		assert.equal(reads(page, other), 0, 'the other screen is not drawn');
		assert.equal(Boolean(page.mount.querySelector('.clm-emergency-family-list')), screen === 'emergency');
	});
}

test('adding names Invite primary contact only on the screen that has it', async (t) => {
	for (const [screen, saved] of [
		['families', /Family added\.(?! Use)/],
		['emergency', /Family added\. Use “Invite primary contact”/]
	]) {
		const page = start(t, { module: screen });
		await waitFor(() => cellsOf(page, example.name), 'the families');
		page.button('Add family').click();
		const dialog = page.dialog();
		page.set(dialog.querySelector('input[name="name"]'), 'New family');
		page.set(dialog.querySelector('select[name="groupId"]'), '1');
		page.button('Add family', dialog).click();
		await waitFor(() => saved.test(page.mount.textContent), `the message on ${screen}`);
		assert.deepEqual(page.writes().map((request) => [request.method, request.path]), [['POST', 'emergency/families']]);
		if (screen === 'families') assert.equal(page.mount.querySelector('.clm-emergency-family-list'), null);
	}
});

test('a family that was added is not added twice when the list cannot be read afterwards', async (t) => {
	let added = false;
	const page = start(t, {
		answer: (request) => {
			added ||= request.method === 'POST';
			return request.path === 'families' && added ? restError('clm_internal_error', 'Try later.', 500) : null;
		}
	});
	await waitFor(() => cellsOf(page, example.name), 'the families');
	page.button('Add family').click();
	const dialog = page.dialog();
	page.set(dialog.querySelector('input[name="name"]'), 'New family');
	page.button('Add family', dialog).click();
	await waitFor(() => /The family was added, but the list could not refresh\. Try later\./.test(page.mount.textContent), 'the refresh error');
	await waitFor(() => !page.dialog(), 'the dialog to close');
	assert.equal(page.writes().length, 1);
	assert.ok(page.hasButton('Try again'));
});

test('an invitation for a family whose record an overseer entered says that the link cannot change it', async (t) => {
	for (const [source, warned] of [['overseer_entry', true], ['legacy_import', true], ['public_form', false], ['publisher_app', false]]) {
		const page = start(t, {
			module: 'emergency',
			answer: (request) => (request.path === `emergency/families/${example.id}`
				? json({ ...fixture.familyDetail, record: { id: 'record-1', source }, invites: [] })
				: null)
		});
		await waitFor(() => cellsOf(page, example.name), 'the families');
		emergencyRowButton(page, example.name, 'Invite primary contact').click();
		await waitFor(() => page.dialog(), 'the invitation');
		assert.equal(/a secure link cannot replace it/.test(page.dialog().textContent), warned, source);
	}
});

test('the console says "family" in every text people read, never "household"', () => {
	const file = new URL('../assets/admin-app.js', import.meta.url);
	const source = ts.createSourceFile('admin-app.js', readFileSync(file, 'utf8'), ts.ScriptTarget.Latest, true, ts.ScriptKind.JS);
	const found = [];
	const visit = (item) => {
		if (ts.isStringLiteralLike(item) || item.kind === ts.SyntaxKind.TemplateHead || item.kind === ts.SyntaxKind.TemplateMiddle || item.kind === ts.SyntaxKind.TemplateTail) {
			// Class names keep their old name.
			const text = item.text.replace(/\bclm-[\w-]+/g, '');
			if (/\bhouseholds?\b/i.test(text)) found.push(text.trim());
		}
		ts.forEachChild(item, visit);
	};
	visit(source);
	assert.deepEqual(found, []);
});
