// Node-native check; the filename intentionally avoids Vitest discovery.
// The WordPress console: a livestream from the branch office instead of a public
// talk, in the talk dialog and in the list of talks.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';

const talk = { id: 't1', kind: 'talk', date: '2027-01-10', title: 'A Talk', talkNumber: 12, isLocal: false, speakerName: 'Carlos Visitor', speakerCongregation: 'Hollybank', chairmanParticipantId: 'cal', chairmanName: 'Cal Elder', notes: 'Bring the long cable.', status: 'confirmed', rowVersion: 3 };
const livestream = {
	id: 't2', kind: 'livestream', date: '2027-01-17', title: 'Special program', talkNumber: null, isLocal: false, speakerName: '', status: 'planned', rowVersion: 5, notes: '',
	openingPrayerParticipantId: 'abe', openingPrayerName: 'Abe Example', closingPrayerParticipantId: 'gone', closingPrayerName: 'Gus Sample', draftRoles: ['closingPrayer']
};

async function talksPage(t, talks, { candidatesFail = () => false } = {}) {
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true },
		siteDate: '2026-12-26',
		answer(request) {
			if (request.path === 'talks') return request.method === 'POST' ? json({ id: 'talk-new' }, 201) : json({ talks });
			if (request.path === 'weekend-meetings') return json({ conductorsEnabled: false, weekends: [] });
			if (request.path === 'talk-assignment-candidates') {
				if (candidatesFail()) return json({ code: 'offline', message: 'No connection.' }, 503);
				return json({
					localSpeakers: [{ id: 'ben', name: 'Ben Speaker' }], sundayChairmen: [{ id: 'cal', name: 'Cal Elder' }], watchtowerReaders: [], hospitalityHosts: [], hospitalityGroups: [],
					weekendPrayers: [{ id: 'abe', name: 'Abe Example', onSupportRoster: true }, { id: 'ben', name: 'Ben Speaker' }]
				});
			}
			if (request.path === 'public-talk-outlines') return json({ outlines: [], repeatWeeks: 26 });
			const match = talks.find((item) => request.path === `talks/${item.id}`);
			return match ? json(request.method === 'GET' ? match : { id: match.id }) : null;
		}
	});
	await waitFor(() => page.hasButton('Add talk'), 'the talks');
	return page;
}

const submit = (page) => page.dialog().querySelector('form').dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
const kind = (page) => page.dialog().querySelector('select[name="kind"]');
const field = (page, label) => [...page.dialog().querySelectorAll('label')].find((entry) => entry.querySelector('span')?.textContent === label && !entry.closest('fieldset:disabled'))?.querySelector('input,select,textarea');
const optionTexts = (control) => [...control.options].map((option) => option.textContent);
/** What a screen shows of the dialog: nothing of a part that is switched off. */
const shown = (page) => {
	const copy = page.dialog().cloneNode(true);
	for (const hidden of copy.querySelectorAll('[hidden]')) hidden.remove();
	return copy.textContent;
};

test('a new livestream asks only for a title and two prayers, and sends only those', async (t) => {
	const page = await talksPage(t, []);
	page.button('Add talk').click();
	await waitFor(() => page.dialog(), 'the dialog');
	assert.deepEqual(optionTexts(kind(page)), ['Public talk', 'Branch programme (livestream or recording)']);
	assert.doesNotMatch(shown(page), /prayer/i, 'a talk has no prayers to choose');
	page.set(field(page, 'Date'), '2027-01-10');
	page.set(kind(page), 'livestream');
	assert.match(shown(page), /Left empty, it is called like the special event of that day\./);
	assert.deepEqual(
		[...page.dialog().querySelectorAll('label > span:first-child')].filter((label) => !label.closest('[hidden]')).map((label) => label.textContent),
		['Programme', 'Date', 'Status', 'Title', 'Opening prayer', 'Closing prayer', 'Notes']
	);
	assert.equal([...page.dialog().querySelectorAll('[required]')].filter((control) => !control.matches(':disabled')).map((control) => control.name).join(), 'date', 'nothing hidden stops the save');
	const [opening, closing] = [field(page, 'Opening prayer'), field(page, 'Closing prayer')];
	await waitFor(() => !opening.hasAttribute('aria-busy') && !opening.disabled, 'the brothers for prayer on that date');
	assert.deepEqual(optionTexts(opening), ['Unassigned', 'Abe Example — on the support roster this Sunday', 'Ben Speaker']);
	page.set(opening, 'abe');
	assert.deepEqual(optionTexts(closing), ['Unassigned', 'Ben Speaker'], 'one brother cannot have both prayers');
	page.set(closing, 'ben');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	const { method, path, body } = page.writes()[0];
	assert.deepEqual([method, path], ['POST', 'talks']);
	assert.deepEqual(body, { kind: 'livestream', date: '2027-01-10', status: 'planned', title: '', openingPrayerParticipantId: 'abe', closingPrayerParticipantId: 'ben', notes: '' });
});

test('a talk that becomes a livestream says what is removed, and keeps its notes', async (t) => {
	const page = await talksPage(t, [talk]);
	page.button('Edit').click();
	await waitFor(() => page.dialog(), 'the dialog');
	assert.equal(kind(page).value, 'talk');
	page.set(kind(page), 'livestream');
	assert.match(shown(page), /Saving removes the speaker, chairman, Watchtower reader and hospitality of this talk\. Tell a visiting speaker yourself\./);
	const status = page.dialog().querySelector('select[name="status"]');
	assert.equal(status.value, 'planned', 'nobody confirms a branch programme');
	assert.deepEqual([...status.options].filter((option) => !option.disabled).map((option) => option.value), ['planned', 'cancelled']);
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(
		[page.writes()[0].method, page.writes()[0].path, page.writes()[0].body],
		['PUT', 'talks/t1', { kind: 'livestream', date: '2027-01-10', status: 'planned', title: '', openingPrayerParticipantId: null, closingPrayerParticipantId: null, notes: 'Bring the long cable.', expectedVersion: 3 }]
	);
});

test('changing the choice back leaves the talk as it was', async (t) => {
	const page = await talksPage(t, [talk]);
	page.button('Edit').click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.set(kind(page), 'livestream');
	assert.equal(field(page, 'Status').value, 'planned', 'nobody confirms a branch programme');
	page.set(kind(page), 'talk');
	assert.equal(field(page, 'Status').value, 'confirmed');
	assert.doesNotMatch(shown(page), /Saving removes/);
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	const { body } = page.writes()[0];
	assert.deepEqual([body.kind, body.title, body.speakerName, body.chairmanParticipantId, body.notes, body.status], ['talk', 'A Talk', 'Carlos Visitor', 'cal', 'Bring the long cable.', 'confirmed']);
	assert.ok(!Object.keys(body).some((key) => /prayer/i.test(key)));
});

test('a livestream opens with its two brothers, also one who is no longer offered, and can become a talk', async (t) => {
	const page = await talksPage(t, [livestream]);
	page.button('Edit').click();
	await waitFor(() => page.dialog(), 'the dialog');
	assert.equal(page.dialog().querySelector('h2').textContent, 'Edit branch programme');
	assert.equal(kind(page).value, 'livestream');
	assert.equal(field(page, 'Title').value, 'Special program');
	assert.deepEqual([field(page, 'Opening prayer').value, field(page, 'Closing prayer').value], ['abe', 'gone']);
	assert.ok(optionTexts(field(page, 'Closing prayer')).includes('Gus Sample — retained; review eligibility'));
	page.set(field(page, 'Closing prayer'), 'ben');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { kind: 'livestream', date: '2027-01-17', status: 'planned', title: 'Special program', openingPrayerParticipantId: 'abe', closingPrayerParticipantId: 'ben', notes: '', expectedVersion: 5 });

	await waitFor(() => !page.dialog() && page.hasButton('Edit'), 'the talks again');
	page.button('Edit').click();
	await waitFor(() => page.dialog(), 'the dialog again');
	page.set(kind(page), 'talk');
	assert.match(shown(page), /Saving removes the two prayers of this branch programme\./);
	assert.doesNotMatch(shown(page), /Speaker changed/, 'there was no speaker');
	assert.equal(field(page, 'Title').value, '', 'the branch programme’s title is not the talk’s');
	page.set(page.dialog().querySelector('[name="isLocal"]'), '0');
	page.set(page.dialog().querySelector('[name="speakerName"]'), 'Vic Visitor');
	submit(page);
	await waitFor(() => page.writes().length === 2, 'the second save');
	const { body } = page.writes()[1];
	assert.deepEqual([body.kind, body.title, body.speakerName, body.expectedVersion], ['talk', '', 'Vic Visitor', 5]);
});

test('when the brothers for prayer do not load, they can be asked for again', async (t) => {
	let fails = false;
	const page = await talksPage(t, [], { candidatesFail: () => fails });
	page.button('Add talk').click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.set(kind(page), 'livestream');
	fails = true;
	page.set(field(page, 'Date'), '2027-01-10');
	const opening = field(page, 'Opening prayer');
	await waitFor(() => !opening.hasAttribute('aria-busy') && optionTexts(opening).length === 1, 'the failed answer');
	const again = [...page.dialog().querySelectorAll('button')].filter((button) => button.textContent === 'Refresh assignment choices' && !button.matches(':disabled') && !button.closest('[hidden]'));
	assert.equal(again.length, 1);
	fails = false;
	again[0].click();
	await waitFor(() => optionTexts(opening).length === 3, 'the brothers');
});

test('what is entered for the speaker of a talk in place of a livestream stays when his name is corrected', async (t) => {
	const page = await talksPage(t, [livestream]);
	page.button('Edit').click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.set(kind(page), 'talk');
	page.set(field(page, 'Speaker type'), '0');
	page.set(field(page, 'Visiting speaker name'), 'Carlos Visitr');
	const media = page.dialog().querySelector('input[name="hasMedia"]');
	media.click();
	page.set(field(page, 'Visiting speaker name'), 'Carlos Visitor');
	assert.ok(media.checked);
});

test('the list names both prayers and calls nobody unassigned', async (t) => {
	const page = await talksPage(t, [livestream]);
	const row = page.window.document.querySelector('tbody tr').textContent;
	assert.match(row, /Special program/);
	assert.match(row, /Opening prayer: Abe Example/);
	assert.match(row, /Closing prayer: Gus Sample\s*Draft/);
	assert.doesNotMatch(row, /Unassigned|to be announced/);
	page.button('Delete').click();
	await waitFor(() => /Delete branch programme\?/.test(page.window.document.body.textContent), 'the question');
	assert.match(page.window.document.body.textContent, /Permanently delete the branch programme “Special program” and its two prayers\?/);
});
