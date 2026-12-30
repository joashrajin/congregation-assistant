// Node-native check; the filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';

const use = (talkId, date, given, speakerName = null) => ({ talkId, date, given, speakerName });
const outlines = [
	{
		id: 'out-1',
		number: 12,
		title: 'God Respects Authority',
		active: true,
		// Newest first, as WordPress sends them.
		uses: [use('talk-may', '2027-05-16', false), use('talk-oct', '2026-10-04', true, 'Carlos Visitor'), use('talk-old', '2025-02-02', true)]
	},
	{ id: 'out-2', number: 18, title: 'Make Jehovah Your Stronghold', active: true, uses: [use('talk-2', '2026-11-15', true, 'Ada Elder')] },
	{ id: 'out-3', number: 25, title: 'Resist the Spirit of the World', active: true, uses: [] },
	{ id: 'out-4', number: 99, title: 'Legacy Outline', active: false, uses: [] }
];
const candidates = { localSpeakers: [{ id: 'ada', name: 'Ada Elder', available: true }], sundayChairmen: [], watchtowerReaders: [], hospitalityHosts: [], hospitalityGroups: [] };

/** Opens the talk dialog: for a new talk, or to edit `talk`. */
async function openTalk(t, { talk = null, repeatWeeks = 26, catalogue = outlines } = {}) {
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true },
		siteDate: '2026-12-20',
		answer(request) {
			if (request.path === 'talks') return request.method === 'POST' ? json({ id: 'talk-new' }, 201) : json({ talks: talk ? [talk] : [] });
			if (request.path === `talks/${talk?.id}`) return json(talk);
			if (request.path === 'talk-assignment-candidates') return json(candidates);
			if (request.path === 'public-talk-outlines') return json({ outlines: catalogue, repeatWeeks });
			return null;
		}
	});
	const open = talk ? 'Edit' : 'Add talk';
	await waitFor(() => page.hasButton(open), 'the talks');
	page.button(open).click();
	await waitFor(() => page.dialog()?.querySelector('select[name="outlineId"]'), 'the talk dialog');
	const dialog = page.dialog();
	const outline = dialog.querySelector('select[name="outlineId"]');
	const date = dialog.querySelector('input[name="date"]');
	const note = () => dialog.querySelector('[role="status"] .clm-outline-repeat-warning')?.textContent || '';
	return {
		page,
		dialog,
		outline,
		note,
		labels: () => [...outline.options].map((option) => option.textContent),
		choose(outlineId, day) {
			page.set(date, day);
			page.set(outline, outlineId);
			return note();
		}
	};
}

test('an outline says when it was last given here and when it is planned, or that there is no record', async (t) => {
	const { labels } = await openTalk(t);
	assert.deepEqual(labels(), [
		'No catalogue outline',
		'12. God Respects Authority — last given here 04 Oct 2026, planned here 16 May 2027',
		'18. Make Jehovah Your Stronghold — last given here 15 Nov 2026',
		'25. Resist the Spirit of the World — no record of it here'
	]);
});

test('the warning names the talk nearest to the chosen date, before it or after it, and the talk can still be saved', async (t) => {
	const { page, dialog, choose } = await openTalk(t);
	const rest = 'That is less than 26 weeks from this talk. You can still save it.';
	assert.equal(choose('out-1', '2026-12-27'), `Outline 12 was given here on 04 Oct 2026 by Carlos Visitor. ${rest}`);
	assert.equal(choose('out-1', '2027-03-07'), `Outline 12 is also planned here for 16 May 2027. ${rest}`);
	assert.equal(choose('out-1', '2027-11-14'), '', 'exactly 26 weeks after the planned one');
	assert.equal(choose('out-1', '2027-11-07'), `Outline 12 is also planned here for 16 May 2027. ${rest}`);
	// An earlier repeat counts too, not only the last one.
	assert.equal(choose('out-1', '2025-04-06'), `Outline 12 was given here on 02 Feb 2025. ${rest}`);
	assert.equal(choose('out-3', '2026-12-27'), '');
	assert.equal(choose('', '2026-12-27'), '');

	choose('out-1', '2026-12-27');
	await waitFor(() => !dialog.querySelector('select[name="speakerParticipantId"]')?.hasAttribute('aria-busy'), 'the brothers for that date');
	page.set(dialog.querySelector('select[name="speakerParticipantId"]'), 'ada');
	dialog.querySelector('form').dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => page.writes().some((request) => request.method === 'POST' && request.path === 'talks'), 'the talk to be saved');
	const { body } = page.writes().find((request) => request.path === 'talks');
	assert.deepEqual([body.outlineId, body.date], ['out-1', '2026-12-27']);
});

test('a talk with a title of its own is saved without the outline, so nothing is said of a repeat', async (t) => {
	const { page, dialog, choose, note } = await openTalk(t);
	const status = dialog.querySelector('.clm-talk-section [role="status"]');
	assert.equal(status.textContent, '', 'the place a screen reader watches is there before there is something to say');
	assert.match(choose('out-1', '2026-12-27'), /^Outline 12 was given here/);
	const custom = dialog.querySelector('input[name="customOutline"]');
	const tick = (checked) => {
		custom.checked = checked;
		custom.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	};
	tick(true);
	assert.equal(note(), '');
	assert.equal(choose('out-1', '2026-12-20'), '', 'also after another date');
	tick(false);
	assert.match(note(), /^Outline 12 was given here/);
	assert.equal(dialog.querySelector('.clm-outline-repeat-warning').parentElement, status);
});

test('the window is the one WordPress sends', async (t) => {
	const { choose } = await openTalk(t, { repeatWeeks: 12 });
	assert.match(choose('out-1', '2026-12-20'), /less than 12 weeks/);
	assert.equal(choose('out-1', '2026-12-27'), '', 'exactly 12 weeks');
});

test('a talk does not warn about itself, also after its date is changed', async (t) => {
	const talk = { id: 'talk-oct', date: '2026-10-04', talkNumber: 12, title: 'God Respects Authority', outlineId: 'out-1', customOutline: false, isLocal: true, speakerParticipantId: 'ada', speakerName: 'Ada Elder', status: 'planned', rowVersion: 1 };
	const { labels, outline, choose } = await openTalk(t, { talk });
	assert.equal(outline.value, 'out-1');
	assert.equal(labels()[1], '12. God Respects Authority — last given here 02 Feb 2025, planned here 16 May 2027');
	assert.equal(choose('out-1', '2026-10-04'), '');
	assert.equal(choose('out-1', '2026-10-11'), '');
	assert.match(choose('out-1', '2027-05-09'), /also planned here for 16 May 2027/);
	assert.match(choose('out-2', '2026-10-04'), /Outline 18 was given here on 15 Nov 2026 by Ada Elder/);
});

test('the words are the ones both apps show', async (t) => {
	const { programme, outlineHistory, repeatNotes } = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-outline-and-part-history-v1.json', import.meta.url), 'utf8'));
	const { labels, choose } = await openTalk(t, { catalogue: programme.outlines, repeatWeeks: programme.repeatWeeks });
	// WordPress writes the day as this browser does ("04 Oct"), and the history after a dash.
	const here = (text) => text.replace(/\b(\d) ([A-Z][a-z]{2} \d{4})/g, '0$1 $2');
	for (const { number, talkId, text } of outlineHistory.filter((entry) => entry.talkId === null && entry.number !== 99)) {
		assert.equal(talkId, null);
		const label = labels().find((option) => option.startsWith(`${number}. `));
		assert.equal(label.split(' — ')[1], here(text.charAt(0).toLowerCase() + text.slice(1)));
	}
	for (const { number, date, text } of repeatNotes.filter((entry) => entry.talkId === null)) {
		assert.equal(choose(`outline-${number}`, date), here(text ?? ''));
	}
});

test('an away talk says nothing of our hall: another congregation hears it', async (t) => {
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true },
		siteDate: '2026-12-20',
		answer(request) {
			if (request.path === 'talks') return json({ talks: [] });
			if (request.path === 'public-talk-programme') {
				return json({ suggestionsEnabled: false, outlines, speakers: [{ id: 'ada', name: 'Ada Elder', active: true, elder: true, approved: true, outlineIds: [] }], visitingSpeakers: [], suggestions: [], awayTalks: [] });
			}
			return null;
		}
	});
	await waitFor(() => page.hasButton('Away talks'), 'the talks');
	page.button('Away talks').click();
	await waitFor(() => page.hasButton('Add away talk'), 'the away talks');
	page.button('Add away talk').click();
	await waitFor(() => page.dialog()?.querySelector('select[name="outlineId"]'), 'the away talk dialog');
	const labels = [...page.dialog().querySelector('select[name="outlineId"]').options].map((option) => option.textContent);
	assert.equal(labels[1], '12. God Respects Authority');
	assert.equal(page.dialog().querySelector('.clm-outline-repeat-warning'), null);
});

test('outline option labels include a repeat tag for conflicting outlines and update when the date changes', async (t) => {
	const { page, dialog, labels, outline } = await openTalk(t);
	const date = dialog.querySelector('input[name="date"]');
	// Before a date is chosen, no outline is flagged as repeating.
	assert.equal(labels()[1], '12. God Respects Authority — last given here 04 Oct 2026, planned here 16 May 2027');
	assert.equal(labels()[2], '18. Make Jehovah Your Stronghold — last given here 15 Nov 2026');
	assert.equal(labels()[3], '25. Resist the Spirit of the World — no record of it here');

	// Picking a date inside the 26-week window flags both outline 12 and 18 inline before selecting either.
	page.set(date, '2026-12-27');
	assert.equal(labels()[1], '12. God Respects Authority — last given here 04 Oct 2026, planned here 16 May 2027 [Within 26 wks]');
	assert.equal(labels()[2], '18. Make Jehovah Your Stronghold — last given here 15 Nov 2026 [Within 26 wks]');
	assert.equal(labels()[3], '25. Resist the Spirit of the World — no record of it here');

	// Changing to a date inside the planned use of outline 12 only clears outline 18 while keeping outline 12 flagged.
	page.set(date, '2027-07-04');
	assert.equal(labels()[1], '12. God Respects Authority — last given here 04 Oct 2026, planned here 16 May 2027 [Within 26 wks]');
	assert.equal(labels()[2], '18. Make Jehovah Your Stronghold — last given here 15 Nov 2026');

	// Moving beyond 26 weeks from every use clears all tags without losing selection.
	page.set(outline, 'out-1');
	page.set(date, '2028-01-09');
	assert.equal(outline.value, 'out-1');
	assert.equal(labels()[1], '12. God Respects Authority — last given here 04 Oct 2026, planned here 16 May 2027');
});

test('custom repeatWeeks and editing an existing talk apply to inline option tags', async (t) => {
	const talk = { id: 'talk-oct', date: '2026-10-04', talkNumber: 12, title: 'God Respects Authority', outlineId: 'out-1', customOutline: false, isLocal: true, speakerParticipantId: 'ada', speakerName: 'Ada Elder', status: 'planned', rowVersion: 1 };
	const { labels } = await openTalk(t, { talk, repeatWeeks: 12 });
	// Talk itself is excluded, so outline 12 has no conflict on 2026-10-04; outline 18 (2026-11-15) is 6 weeks away.
	assert.equal(labels()[1], '12. God Respects Authority — last given here 02 Feb 2025, planned here 16 May 2027');
	assert.equal(labels()[2], '18. Make Jehovah Your Stronghold — last given here 15 Nov 2026 [Within 12 wks]');
});
