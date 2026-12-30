// WordPress console Groups page (assets/admin-app.js): Delete on an inactive
// group that WordPress would refuse is greyed out with the reason, and a
// refused group action is focused so it scrolls into view (plugin 0.1.233).
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const HISTORY = 'This group has congregation records and cannot be deleted. Keep it inactive instead.';

function group(id, label, active, deleteBlockedReason) {
	return {
		id, publicId: `group-${id}`, label, overseerParticipantId: null, assistantParticipantId: null,
		displayOrder: id, active, createdAt: '2026-01-01 10:00:00', updatedAt: '2026-01-01 10:00:00',
		...(deleteBlockedReason === undefined ? {} : { deleteBlockedReason })
	};
}

function open(t, groups, answer = () => null) {
	return startConsole(t, {
		module: 'groups',
		caps: { clm_manage_access: true },
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'groups') return json(groups);
			if (request.method === 'GET' && request.path === 'groups/participant-rosters') return json([]);
			return answer(request);
		}
	});
}

test('an inactive group with history has Delete greyed out with the reason beside it', async (t) => {
	const page = open(t, [group(2, 'Group 1', true, null), group(6, 'Group 5', false, HISTORY), group(7, 'Spare', false, null)]);
	await waitFor(() => page.hasButton('Delete Group 5'), 'groups page');

	const blocked = page.button('Delete Group 5');
	assert.equal(blocked.disabled, true);
	assert.equal(blocked.title, HISTORY);
	const note = page.document.getElementById(blocked.getAttribute('aria-describedby'));
	assert.ok(note, 'the reason is linked to the button');
	assert.equal(note.textContent, `Cannot be deleted: ${HISTORY}`);

	const free = page.button('Delete Spare');
	assert.equal(free.disabled, false);
	assert.equal(free.getAttribute('aria-describedby'), null);
	assert.ok(!page.hasButton('Delete Group 1'), 'an active group has no Delete');
	assert.equal(page.mount.querySelectorAll('.clm-group-delete-note').length, 1);
	const listRead = page.requests.find((request) => request.method === 'GET' && request.path === 'groups');
	assert.deepEqual(listRead.query, { deleteChecks: '1' }, 'only the Groups page asks for the delete checks');
});

test('Roles & access greys out Delete the same way', async (t) => {
	const page = startConsole(t, {
		module: 'access',
		caps: { clm_manage_access: true },
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'access/users') return json({ users: [], availableRoles: [] });
			if (request.method === 'GET' && request.path === 'access/groups') return json({ groups: [group(2, 'Group 1', true, null), group(6, 'Group 5', false, HISTORY)] });
			if (request.method === 'GET' && request.path === 'access/participants') return json([]);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Delete Group 5'), 'roles and access page');
	assert.equal(page.button('Delete Group 5').disabled, true);
	assert.match(page.mount.textContent, /Cannot be deleted: This group has congregation records/);
});

test('a list from an older WordPress without the reason keeps Delete as before', async (t) => {
	const page = open(t, [group(6, 'Group 5', false)]);
	await waitFor(() => page.hasButton('Delete Group 5'), 'groups page');
	assert.equal(page.button('Delete Group 5').disabled, false);
	assert.equal(page.mount.querySelector('.clm-group-delete-note'), null);
});

test('a refused delete is shown focused, so it scrolls into view from a row lower down', async (t) => {
	const page = open(t, [group(6, 'Group 5', false, null)], (request) => {
		if (request.method === 'DELETE' && request.path === 'groups/group-6/unused') {
			return restError('clm_group_not_empty', HISTORY, 409);
		}
		return null;
	});
	await waitFor(() => page.hasButton('Delete Group 5'), 'groups page');
	page.button('Delete Group 5').click();
	await waitFor(() => page.mount.querySelector('.notice-error'), 'the refusal');

	const shown = page.mount.querySelector('.notice-error');
	assert.match(shown.textContent, /congregation records and cannot be deleted/);
	assert.equal(page.document.activeElement, shown, 'the refusal has focus');
	assert.equal(page.confirms.length, 1);
});
