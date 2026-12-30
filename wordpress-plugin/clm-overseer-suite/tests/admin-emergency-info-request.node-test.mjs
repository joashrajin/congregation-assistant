// The Emergency info request card on the Emergency screen of the WordPress
// console (assets/admin-app.js, plugin 0.1.336): switching it on and off, the
// text, asking everyone again, and how to reach who has not answered.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const stale = () => restError('clm_emergency_info_request_out_of_date', 'The emergency info request was changed.', 409);
const saved = 'Please look at your details.';
const family = (id, name, next, more = {}) => ({
	familyId: id, name, groupId: 1, groupLabel: 'Group 1', hasRecord: next === 'done', recordUpdatedAt: next === 'done' ? '2030-01-08 09:00:00' : null,
	completed: next === 'done', next, hasActiveInvite: false, primaryContactName: null, contact: null, ...more
});
const families = [
	family('f-done', 'Done family', 'done', { primaryContactName: 'Dora Example' }),
	family('f-app', 'App family', 'app', {
		primaryContactName: 'Alex Example',
		contact: { participantId: 'p-1', name: 'Alex Example', role: 'primary', platform: 'android', appVersionLabel: '0.99.0' }
	}),
	family('f-reporter', 'Reporter family', 'app', {
		primaryContactName: 'Pat Example',
		contact: { participantId: 'p-2', name: 'Jordan Example', role: 'reporter', platform: 'web', appVersionLabel: 'Not opened since the last update' }
	}),
	family('f-link', 'Link family', 'link', { primaryContactName: 'Lee Example' }),
	family('f-invited', 'Invited family', 'link', { primaryContactName: 'Ivy Example', hasActiveInvite: true }),
	family('f-nobody', 'New family', 'link'),
	family('f-overseer', 'Typed family', 'overseer', { hasRecord: true, recordUpdatedAt: '2029-01-01 09:00:00', primaryContactName: 'Olga Example' })
];
const state = (request = {}, more = {}) => ({
	request: { enabled: false, message: saved, revision: 0, requestedAt: '', version: 'v0', ...request },
	defaultMessage: saved,
	limits: { messageMaxLength: 480 },
	canSave: true,
	families,
	unassignedCount: 0,
	counts: { total: 7, completed: 1, app: 2, link: 3, overseer: 1 },
	...more
});
const on = (request = {}, more = {}) => state({ enabled: true, revision: 1, requestedAt: '2030-01-07 08:00:00', version: 'v1', ...request }, more);

/** Opens the Emergency screen; `loads` are the answers of GET, the last one repeats. `put` answers a save. */
async function open(t, loads, { put = () => json(on({}, { notified: 2 })), manage = true } = {}) {
	const queue = [...loads];
	const page = startConsole(t, {
		module: 'emergency',
		caps: { clm_view_emergency: true, clm_manage_emergency: manage },
		config: { navigation: { families: { hub: 'people', page: 'clm-overseer-people', tab: 'families' }, emergency: { hub: 'care', page: 'clm-overseer-care', tab: 'emergency' } } },
		answer: (request) => {
			const call = `${request.method} ${request.path}`;
			if (call === 'GET emergency/info-request') {
				const next = queue.length > 1 ? queue.shift() : queue[0];
				return typeof next === 'function' ? next() : json(next);
			}
			if (call === 'PUT emergency/info-request') return put(request);
			if (call === 'GET emergency/families') return json(families.map((item) => ({ id: item.familyId, groupId: 1, name: item.name, memberCount: 1, hasRecord: item.hasRecord, hasActiveInvite: item.hasActiveInvite })));
			if (call === 'GET emergency/families/f-link') return json({ id: 'f-link', groupId: 1, name: 'Link family', notes: null, members: [], record: null, invites: [] });
			if (call === 'PATCH emergency/families/f-link') return json({ id: 'f-link' });
			if (call === 'GET groups') return json([{ id: 1, label: 'Group 1', active: true }]);
			if (call === 'GET emergency/participants' || call === 'GET emergency/deletion-requests') return manage ? json([]) : restError('clm_forbidden', 'Not allowed.', 403);
			return null;
		}
	});
	await waitFor(() => page.mount.querySelector('.clm-emergency-family-list table'), 'the Emergency screen');
	return page;
}

const card = (page) => [...page.mount.querySelectorAll('.clm-card')].find((item) => item.querySelector('h2')?.textContent === 'Emergency info request');
const box = (page) => card(page).querySelector('input[name="emergencyRequestEnabled"]');
const text = (page) => card(page).querySelector('textarea[name="emergencyRequestMessage"]');
const tick = (page, checked) => {
	box(page).checked = checked;
	box(page).dispatchEvent(new page.window.Event('change', { bubbles: true }));
};
const banners = (page) => [...page.mount.querySelectorAll('[data-clm-notice="true"] p')].map((item) => item.textContent);
const banner = (page) => page.mount.querySelector('[data-clm-notice="true"]')?.textContent || '';
const body = (page) => page.writes()[0]?.body;
const advice = (page) => Object.fromEntries([...card(page).querySelectorAll('details')][0].querySelectorAll('tbody tr').values().map((row) => [row.cells[0].textContent, row.cells[2].textContent]));
const leavingAsks = (page) => !page.window.dispatchEvent(new page.window.Event('beforeunload', { cancelable: true }));

test('switches the request on with what is ticked and typed, and says how many got the notification', async (t) => {
	const page = await open(t, [state()]);
	assert.equal(box(page).type, 'checkbox');
	assert.equal(box(page).checked, false);
	assert.match(card(page).textContent, /The request is off\. Nobody has been asked yet\. Families with emergency information on file: 1 of 7\./);
	assert.match(card(page).textContent, /When you switch it on, the primary contact of each family/);
	assert.equal(page.hasButton('Ask everyone again'), false, 'nobody was asked yet');
	assert.equal(card(page).querySelector('details'), null, 'nobody has to be reached yet');
	assert.equal(leavingAsks(page), false);

	tick(page, true);
	page.set(text(page), 'Look at your family’s details, please.');
	assert.equal(leavingAsks(page), true, 'what is not saved is not lost without a question');
	page.button('Save request').click();
	await waitFor(() => /got a notification/.test(banner(page)), 'the saved message');

	assert.deepEqual(body(page), { enabled: true, message: 'Look at your family’s details, please.', askAgain: false, expectedVersion: 'v0' });
	assert.match(banner(page), /The families are asked\. 2 people got a notification\./);
	assert.match(card(page).textContent, /The request is on\. The families were asked on .*2030.*\. Answered: 1 of 7\./);
	assert.equal(box(page).checked, true);
	assert.equal(leavingAsks(page), false);
	assert.deepEqual(page.requests.filter((request) => request.path === 'emergency/families').length, 1, 'the families below stay as they are');
});

test('says so when nobody got the notification, and nothing about it when nobody was asked', async (t) => {
	const nobody = await open(t, [state()], { put: () => json(on({}, { notified: 0 })) });
	tick(nobody, true);
	nobody.button('Save request').click();
	await waitFor(() => /but nobody got a notification/.test(banner(nobody)), 'the message');

	const onlyText = await open(t, [on()], { put: () => json(on({ message: 'New text.', version: 'v2' }, { notified: 0 })) });
	onlyText.set(text(onlyText), 'New text.');
	onlyText.button('Save request').click();
	await waitFor(() => /The new text is saved\. Nobody gets another notification\./.test(banner(onlyText)), 'the message');

	const off = await open(t, [on()], { put: () => json(state({ revision: 1, requestedAt: '2030-01-07 08:00:00', version: 'v2' }, { notified: 0 })) });
	tick(off, false);
	off.button('Save request').click();
	await waitFor(() => /The request is off\. The apps no longer show it\./.test(banner(off)), 'the message');
	assert.equal(body(off).enabled, false);
	assert.match(card(off).textContent, /The families were last asked on/);
	assert.match(card(off).textContent, /Families that answered before are asked again too\./);
});

test('asks first before everyone is asked again, and says who gets a notification', async (t) => {
	const page = await open(t, [on()], { put: () => json(on({ revision: 2, version: 'v2' }, { notified: 1 })) });
	page.answerConfirm(false);
	page.button('Ask everyone again').click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	assert.match(page.confirms[0], /The primary contact of each family and the members who can send its reports get a new notification, if they have the app\./);
	assert.match(page.confirms[0], /1 family that has already answered is asked again too\./);
	assert.match(page.confirms[0], /A family where nobody has the app gets no notification\. You reach it yourself\./);
	assert.deepEqual(page.writes(), []);

	await waitFor(() => !page.dialog(), 'the question to close');
	page.answerConfirm(true);
	page.button('Ask everyone again').click();
	await waitFor(() => /1 person got a notification\./.test(banner(page)), 'the message');
	assert.deepEqual(body(page), { enabled: true, message: saved, askAgain: true, expectedVersion: 'v1' });

	tick(page, false);
	assert.equal(page.button('Ask everyone again').disabled, true, 'not while the box says off');
	tick(page, true);
	assert.equal(page.button('Ask everyone again').disabled, false);
});

test('a request that was changed by somebody else is not saved over: the new state is shown and the typed text stays', async (t) => {
	const answers = [stale, () => json(on({ revision: 2, version: 'v8' }, { notified: 1 }))];
	const page = await open(t, [on(), state({ message: 'Text of somebody else.', revision: 1, requestedAt: '2030-01-07 08:00:00', version: 'v7' })], { put: () => answers.shift()() });
	page.set(text(page), 'My own text.');
	page.button('Save request').click();
	await waitFor(() => /Nothing was saved/.test(banner(page)), 'the explanation');

	assert.equal(body(page).expectedVersion, 'v1');
	assert.match(banner(page), /because the request was changed after you opened this page\. You now see it as it is\. The text you typed is still in the box\./);
	assert.equal(text(page).value, 'My own text.');
	assert.match(card(page).textContent, /This text is not saved yet\. The saved text is: “Text of somebody else\.”/);
	assert.equal(box(page).checked, false, 'somebody switched it off, and saving again must not switch it on');
	assert.equal(leavingAsks(page), true);

	page.button('Save request').click();
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.deepEqual(page.writes()[1].body, { enabled: false, message: 'My own text.', askAgain: false, expectedVersion: 'v7' });
});

test('the message of a refused save goes with the next try, so it never stands beside the result', async (t) => {
	const failed = () => restError('clm_internal_error', 'It could not be saved.', 500);
	const answers = [failed, failed, stale, () => json(on({ revision: 2, version: 'v8' }, { notified: 3 }))];
	const page = await open(t, [on(), on({ version: 'v7' })], { put: () => answers.shift()() });
	const save = async (name, count) => {
		page.button(name).click();
		await waitFor(() => page.writes().length === count && !card(page).hasAttribute('aria-busy') && banners(page).length, `save ${count}`);
		return banners(page);
	};
	assert.deepEqual(await save('Save request', 1), ['It could not be saved.']);
	assert.deepEqual(await save('Save request', 2), ['It could not be saved.'], 'one message, however often it is tried');
	assert.deepEqual(await save('Save request', 3), ['Nothing was saved, because the request was changed after you opened this page. You now see it as it is. Check it, then save again.']);

	page.answerConfirm(false);
	page.button('Ask everyone again').click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	await waitFor(() => !page.dialog(), 'the question to close');
	assert.match(banner(page), /Nothing was saved/, 'it stays as long as nothing is tried');
	page.answerConfirm(true);
	assert.deepEqual(await save('Ask everyone again', 4), ['The families are asked. 3 people got a notification.']);
});

test('text that nobody typed is replaced by the new text', async (t) => {
	const page = await open(t, [on(), on({ message: 'Text of somebody else.', version: 'v7' })], { put: stale });
	tick(page, false);
	page.button('Save request').click();
	await waitFor(() => /Nothing was saved/.test(banner(page)), 'the explanation');
	assert.equal(text(page).value, 'Text of somebody else.');
	assert.equal(box(page).checked, true);
	assert.doesNotMatch(banner(page), /The text you typed/);
	assert.equal(leavingAsks(page), false);
});

test('another refusal keeps everything in the card and can be tried again', async (t) => {
	const page = await open(t, [state()], { put: () => restError('clm_internal_error', 'It could not be saved.', 500) });
	tick(page, true);
	page.set(text(page), 'My own text.');
	page.button('Save request').click();
	await waitFor(() => /It could not be saved\./.test(banner(page)), 'the refusal');
	assert.equal(text(page).value, 'My own text.');
	assert.equal(box(page).checked, true);
	assert.equal(page.button('Save request').disabled, false);
	assert.equal(text(page).disabled, false);
});

test('typed text stays when a family is changed on the same screen', async (t) => {
	const page = await open(t, [on()]);
	page.set(text(page), 'My own text.');
	tick(page, false);
	const row = [...page.mount.querySelectorAll('.clm-emergency-family-list tbody tr')].find((item) => item.cells[0].textContent === 'Link family');
	page.button('Edit family', row).click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.button('Update family', page.dialog()).click();
	await waitFor(() => /Family updated\./.test(banner(page)), 'the saved family');
	assert.equal(text(page).value, 'My own text.');
	assert.equal(box(page).checked, false);
});

test('says for each family that has not answered what to do, with the buttons of its row', async (t) => {
	const page = await open(t, [on({}, { unassignedCount: 2 })]);
	assert.match(card(page).textContent, /How to reach the families that have not answered: 2 in the app, 3 with a secure link, 1 only by asking them\./);
	assert.deepEqual(advice(page), {
		'App family': 'Alex Example can answer in the app (Android, 0.99.0).',
		'Reporter family': 'Jordan Example, who can send the family’s reports, can answer in the app (iPhone or iPad, not opened since the last update).',
		'Link family': 'Lee Example does not have the app. Send a secure link with “Invite primary contact” in the list below.',
		'Invited family': 'Ivy Example already has a secure link. Ask whether it arrived. To send a new one, revoke it first with “Manage invite” in the list below.',
		'New family': 'There is no current primary contact. Choose one with “Edit family” in the list below, or delete the family if everyone has left.',
		'Typed family': 'An overseer entered this information, so a secure link cannot change it. Ask Olga Example, then open “Reveal record” in the list below and save it with “Update manual record”, also when nothing has changed.'
	});
	for (const [name, label] of [['Link family', 'Invite primary contact'], ['Invited family', 'Manage invite'], ['New family', 'Edit family'], ['Typed family', 'Reveal record']]) {
		const row = [...page.mount.querySelectorAll('.clm-emergency-family-list tbody tr')].find((item) => item.cells[0].textContent === name);
		assert.ok(page.hasButton(label, row), `${name} has ${label}`);
	}
	const [waiting, answered] = card(page).querySelectorAll('details');
	assert.equal(waiting.querySelector('summary').textContent, 'Not answered yet (6)');
	assert.equal(waiting.open, true);
	assert.equal(answered.querySelector('summary').textContent, 'Answered (1)');
	assert.equal(answered.open, false);
	assert.match(answered.querySelector('tbody').textContent, /Done family.*2030/);
	assert.match(card(page).textContent, /2 publishers are not in a family yet, so the request does not reach them\. Add them under “Manage families”\./);
	const link = [...page.mount.querySelectorAll('a')].find((item) => item.textContent === 'Manage families');
	assert.equal(link.getAttribute('href'), '?page=clm-overseer-people&tab=families');
});

test('someone who may only view sees the state, without controls or the names of buttons they do not have', async (t) => {
	const page = await open(t, [on({}, { canSave: false, unassignedCount: 1 })], { manage: false });
	assert.match(card(page).textContent, /The request is on\./);
	assert.match(card(page).textContent, /Message shown in the app: “Please look at your details\.”/);
	assert.match(card(page).textContent, /1 publisher is not in a family yet/);
	assert.equal(card(page).querySelector('input, textarea, button'), null);
	assert.equal(advice(page)['Typed family'], 'An overseer entered this information. Somebody has to ask the family and enter the answer.');
	assert.equal(advice(page)['Link family'], 'Lee Example does not have the app.');
	assert.equal(advice(page)['New family'], 'There is no current primary contact.');
	assert.doesNotMatch(
		page.mount.textContent,
		/Invite primary contact|Manage invite|Edit family|Reveal record.*list below|Manage families|Add family|Save request|Ask everyone again|switch it on|null|undefined/
	);
});

test('someone who manages only some groups can reach their families but not change the request', async (t) => {
	const page = await open(t, [on({}, { canSave: false })]);
	assert.equal(card(page).querySelector('input, textarea, button'), null);
	assert.match(card(page).textContent, /Only someone who looks after the emergency information of every group can change this\./);
	assert.match(advice(page)['Link family'], /“Invite primary contact”/);
});

test('a state that cannot be read says so and can be tried again; the families are shown', async (t) => {
	const page = await open(t, [() => restError('clm_internal_error', 'It could not be read.', 500), on()]);
	assert.match(card(page).textContent, /It could not be loaded whether the families are asked for their emergency information\./);
	assert.doesNotMatch(page.mount.textContent, /null|undefined/);
	page.button('Try again', card(page)).click();
	await waitFor(() => box(page), 'the card');
	assert.equal(box(page).checked, true);
	assert.equal(page.requests.filter((request) => request.path === 'emergency/families').length, 1);
});
