// Node-native check; the filename intentionally avoids Vitest discovery.
// The WordPress console: the Watchtower conductor, and the weekend of a circuit
// overseer's visit, on Public Talks, in the talk dialog, in Settings and in the
// event dialog.
import assert from 'node:assert/strict';
import test from 'node:test';
import { deferred, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const visit = { eventId: 'visit-1', label: 'Circuit Overseer visit', overseerName: 'Tomas Berg', publicTalkTitle: null, concludingTalkTitle: 'Keep Strong', closingSongNumber: null, watchtowerMinutes: 30, talkId: null };
const byHimself = { participantId: 'ben', name: 'Ben Regular', regular: true, needed: false, reason: null, version: 'v1' };
const needed = { participantId: null, name: null, regular: true, needed: true, reason: 'Ben Regular is away that day.', version: 'v2' };
const talk = (id, date, extra = {}) => ({ id, date, title: 'A Talk', isLocal: false, speakerName: 'Carlos Visitor', status: 'planned', rowVersion: 3, displacedByVisit: false, weekendCancelled: false, ...extra });
const people = [
	{ id: 'ben', name: 'Ben Regular', regular: true, duty: null, onSupportRoster: false },
	{ id: 'abe', name: 'Abe Elder', regular: false, duty: null, onSupportRoster: true },
	{ id: 'cal', name: 'Cal Elder', regular: false, duty: 'chairman', onSupportRoster: false },
	{ id: 'dov', name: 'Dov Elder', regular: false, duty: null, givesPublicTalk: true, onSupportRoster: false }
];

/** The Public Talks page; 2027-01-03 and later Sundays are ahead of the site's date. */
async function talksPage(t, { weekends = [], enabled = true, talks = [], fail = false, save = null, chairmen = [{ id: 'cal', name: 'Cal Elder' }, { id: 'abe', name: 'Abe Elder' }] } = {}) {
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true, clm_manage_meeting_program: true },
		siteDate: '2026-12-26',
		answer(request) {
			if (request.path === 'talks') return request.method === 'POST' ? json({ id: 'talk-new' }, 201) : json({ talks });
			if (request.path === 'weekend-meetings') return fail ? restError('clm_internal', 'No.', 500) : json({ conductorsEnabled: enabled, weekends });
			if (request.path === 'watchtower-conductor/candidates') {
				const date = request.query?.date || '';
				return json({ date, conductor: weekends.find((weekend) => weekend.date === date)?.conductor || byHimself, regularName: 'Ben Regular', candidates: people });
			}
			if (request.path === 'watchtower-conductor') return save ? save(request) : json(byHimself);
			if (request.path === 'talk-assignment-candidates') return json({ localSpeakers: [{ id: 'ben', name: 'Ben Regular', alsoConductsWatchtower: true }], sundayChairmen: chairmen, watchtowerReaders: [], hospitalityHosts: [], hospitalityGroups: [] });
			if (request.path === 'public-talk-outlines') return json({ outlines: [], repeatWeeks: 26 });
			const match = talks.find((item) => request.path === `talks/${item.id}`);
			return match ? json(request.method === 'PUT' ? { id: match.id } : match) : null;
		}
	});
	await waitFor(() => page.hasButton('Add talk'), 'the talks');
	return page;
}
const text = (page) => page.window.document.getElementById('clm-overseer-app').textContent;
const submit = (page) => page.dialog().querySelector('form').dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
const conductorSelect = (page) => page.dialog()?.querySelector('.clm-watchtower-conductor:not([hidden]) select');

test('without a regular conductor nothing about a conductor shows, on the page or in the talk dialog', async (t) => {
	const page = await talksPage(t, { enabled: false, talks: [talk('t1', '2027-01-03')], weekends: [] });
	assert.doesNotMatch(text(page), /conductor/i);
	page.button('Edit').click();
	await waitFor(() => page.dialog(), 'the talk dialog');
	assert.equal(conductorSelect(page), null);
	assert.ok(!page.requests.some((request) => request.path.startsWith('watchtower-conductor')));
});

test('a weekend that needs a conductor says why, and another one can be chosen for it', async (t) => {
	const page = await talksPage(t, { talks: [talk('t1', '2027-01-03')], weekends: [{ date: '2027-01-03', circuitVisit: null, conductor: needed }] });
	assert.match(text(page), /Conductor needed/);
	assert.match(text(page), /Ben Regular is away that day\./);
	page.button('Choose a conductor').click();
	await waitFor(() => conductorSelect(page), 'the conductors');
	const control = conductorSelect(page);
	assert.deepEqual([...control.options].map((option) => option.textContent), [
		'Ben Regular — regular conductor',
		'Abe Elder — on the support roster that day',
		'Cal Elder — weekend chairman that day',
		'Dov Elder — gives the public talk that day'
	]);
	page.set(control, 'cal');
	assert.match(page.dialog().textContent, /Cal Elder is the weekend chairman that day, so he cannot also conduct the Watchtower study\./);
	page.set(control, 'abe');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual([page.writes()[0].method, page.writes()[0].path, page.writes()[0].body], ['PUT', 'watchtower-conductor', { date: '2027-01-03', participantId: 'abe', expectedVersion: 'v2' }]);
});

test('the talk dialog sends the conductor only when he was changed', async (t) => {
	const page = await talksPage(t, { talks: [talk('t1', '2027-01-03')], weekends: [{ date: '2027-01-03', circuitVisit: null, conductor: byHimself }] });
	page.button('Edit').click();
	await waitFor(() => conductorSelect(page), 'the conductors');
	assert.equal(page.dialog().querySelector('select[name="speakerParticipantId"] option[value="ben"]').textContent, 'Ben Regular — conducts the Watchtower study that day');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the first save');
	assert.ok(!Object.hasOwn(page.writes()[0].body, 'conductorParticipantId'));
	await waitFor(() => !page.dialog() && page.hasButton('Edit'), 'the talks again');
	page.button('Edit').click();
	await waitFor(() => conductorSelect(page), 'the conductors again');
	page.set(conductorSelect(page), 'abe');
	page.set(page.dialog().querySelector('select[name="chairmanParticipantId"]'), 'abe');
	assert.match(page.dialog().querySelector('.clm-watchtower-conductor').textContent, /Abe Elder is the weekend chairman that day/);
	page.set(page.dialog().querySelector('select[name="chairmanParticipantId"]'), 'cal');
	submit(page);
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.equal(page.writes()[1].body.conductorParticipantId, 'abe');
});

test('the conductor and the chairman change places in one save of the talk dialog', async (t) => {
	const regular = { id: 'ben', name: 'Ben Regular', conductsWatchtower: true };
	const page = await talksPage(t, {
		talks: [talk('t1', '2027-01-03', { chairmanParticipantId: 'cal', chairmanName: 'Cal Elder' })],
		weekends: [{ date: '2027-01-03', circuitVisit: null, conductor: byHimself }],
		chairmen: [{ id: 'cal', name: 'Cal Elder' }, regular]
	});
	page.button('Edit').click();
	await waitFor(() => conductorSelect(page), 'the conductors');
	const chairman = page.dialog().querySelector('select[name="chairmanParticipantId"]');
	const conductor = [...chairman.options].find((option) => option.value === 'ben');
	assert.equal(conductor.textContent, 'Ben Regular — conducts the Watchtower study that day');
	assert.equal(conductor.disabled, false, 'somebody else may be chosen to conduct in the same save');
	page.set(chairman, 'ben');
	page.set(conductorSelect(page), 'cal');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual([page.writes()[0].body.chairmanParticipantId, page.writes()[0].body.conductorParticipantId], ['ben', 'cal']);
});

test('a visit weekend shows the circuit overseer’s programme and keeps the planned talk, with a warning to move it', async (t) => {
	const page = await talksPage(t, {
		talks: [talk('t1', '2027-01-10', { displacedByVisit: true })],
		weekends: [{ date: '2027-01-10', circuitVisit: visit, conductor: byHimself }]
	});
	const card = page.window.document.querySelector('.clm-visit-weekend').textContent;
	assert.match(card, /Title to be announced — Tomas Berg/);
	assert.match(card, /30 minutes — Ben Regular/);
	assert.match(card, /Keep Strong — Tomas Berg/);
	assert.match(card, /so move the planned talk to another date\. Its chairman and reader move with it, so choose them again for the visit weekend\. If it is the circuit overseer’s own talk, change its speaker to “Circuit overseer” instead\./);
	assert.ok(!page.hasButton('Choose chairman and reader'), 'one talk a weekend: the planned one goes first');
	assert.match(text(page), /Circuit Overseer visit: move this talk/);
	assert.doesNotMatch(text(page), /null/, 'a part of the page that isn’t shown leaves no word behind');
	assert.ok(page.hasButton('Edit') && page.hasButton('Delete'), 'the planned talk can still be changed');
});

test('the chairman and the reader of a visit weekend are chosen in a focused dialog without unrelated talk fields', async (t) => {
	const page = await talksPage(t, { weekends: [{ date: '2027-01-10', circuitVisit: { ...visit, publicTalkTitle: 'Is God Real?' }, conductor: null }], enabled: false });
	assert.doesNotMatch(text(page), /conductor/i);
	page.button('Choose chairman and reader').click();
	await waitFor(() => page.dialog(), 'the focused visit dialog');
	assert.equal(page.requests.find((request) => request.path === 'talk-assignment-candidates').query.date, '2027-01-10');
	await waitFor(() => page.window.document.activeElement?.name === 'chairmanParticipantId', 'chairman selector focused');
	assert.equal(page.dialog().querySelector('h2').textContent, 'Choose chairman and reader');
	assert.equal(page.dialog().querySelectorAll('input, textarea').length, 0, 'no date, title, speaker, song, media, or notes inputs');
	assert.deepEqual([...page.dialog().querySelectorAll('select')].map((el) => el.name), ['chairmanParticipantId', 'watchtowerReaderParticipantId']);
	const summary = page.dialog().querySelector('.clm-visit-summary').textContent;
	assert.match(summary, /Public talk: Is God Real\?/);
	assert.match(summary, /Speaker: Tomas Berg \(Circuit overseer\)/);
	assert.match(summary, /Watchtower study: 30 minutes$/);
	assert.doesNotMatch(page.dialog().textContent, /conductor/i, 'a congregation without conductors reads nothing of them');
	assert.equal(page.writes().length, 0, 'nothing is made before the dialog is saved');
	page.set(page.dialog().querySelector('select[name="chairmanParticipantId"]'), 'cal');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	const { method, path, body } = page.writes()[0];
	assert.deepEqual([method, path, body.date, body.isLocal, body.speakerName, body.title, body.chairmanParticipantId, body.watchtowerReaderParticipantId], ['POST', 'talks', '2027-01-10', false, 'Circuit overseer', 'Is God Real?', 'cal', null]);
});

test('he is "Circuit overseer" whatever his name, a title over 200 chars displays in full while submitting safely, and his own talk opens in the focused dialog', async (t) => {
	const longTitle = 'x'.repeat(201);
	const page = await talksPage(t, { weekends: [{ date: '2027-01-10', circuitVisit: { ...visit, overseerName: 'y'.repeat(190), publicTalkTitle: longTitle }, conductor: null }] });
	page.button('Choose chairman and reader').click();
	await waitFor(() => page.dialog(), 'the focused visit dialog');
	assert.equal(page.dialog().querySelectorAll('input, textarea').length, 0);
	assert.ok(page.dialog().querySelector('.clm-visit-summary').textContent.includes(longTitle), 'full Special Events title shown in read-only summary');
	page.set(page.dialog().querySelector('select[name="chairmanParticipantId"]'), 'cal');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(
		[page.writes()[0].method, page.writes()[0].path, page.writes()[0].body.speakerName, page.writes()[0].body.title],
		['POST', 'talks', 'Circuit overseer', '']
	);

	const own = await talksPage(t, {
		talks: [talk('t1', '2027-01-10', { displacedByVisit: true }), talk('t2', '2027-01-10', { title: '', speakerName: 'Circuit overseer', chairmanParticipantId: 'cal', rowVersion: 4 })],
		weekends: [{ date: '2027-01-10', circuitVisit: { ...visit, publicTalkTitle: 'Is God Real?', talkId: 't2' }, conductor: null }]
	});
	assert.doesNotMatch(own.window.document.querySelector('.clm-visit-weekend').textContent, /choose them again|If it is/);
	// The table has his title and his name from Special events; the focused dialog edits only chairman and reader.
	const rows = [...own.window.document.querySelectorAll('tbody tr')].map((row) => row.textContent);
	assert.match(rows[0], /A Talk.*Carlos Visitor/);
	assert.match(rows[1], /Is God Real\?.*Tomas Berg/);
	own.button('Choose chairman and reader').click();
	await waitFor(() => own.dialog(), 'his focused dialog');
	assert.ok(own.requests.some((request) => request.path === 'talks/t2'));
	assert.equal(own.dialog().querySelectorAll('input, textarea').length, 0);
	assert.equal(own.dialog().querySelector('select[name="chairmanParticipantId"]').value, 'cal');
	own.set(own.dialog().querySelector('select[name="chairmanParticipantId"]'), 'abe');
	submit(own);
	await waitFor(() => own.writes().length === 1, 'the update');
	assert.deepEqual(
		[own.writes()[0].method, own.writes()[0].path, own.writes()[0].body],
		['PUT', 'talks/t2', { chairmanParticipantId: 'abe', watchtowerReaderParticipantId: null, expectedVersion: 4 }]
	);
});

test('the focused visit dialog rejects selecting the same brother as both chairman and reader and closes cleanly on 409 conflict', async (t) => {
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true, clm_manage_meeting_program: true },
		siteDate: '2026-12-26',
		answer(request) {
			if (request.path === 'talks' && request.method === 'POST') return restError('clm_talk_date_taken', 'This date already has a public talk.', 409);
			if (request.path === 'talks') return json({ talks: [] });
			if (request.path === 'weekend-meetings') return json({ conductorsEnabled: true, weekends: [{ date: '2027-01-10', circuitVisit: { ...visit, publicTalkTitle: 'Is God Real?' }, conductor: { ...byHimself, draft: true } }] });
			if (request.path === 'talk-assignment-candidates') {
				return json({
					localSpeakers: [],
					sundayChairmen: [{ id: 'cal', name: 'Cal Elder' }, { id: 'ben', name: 'Ben Regular', conductsWatchtower: true }],
					watchtowerReaders: [{ id: 'cal', name: 'Cal Elder' }, { id: 'abe', name: 'Abe Elder' }],
					hospitalityHosts: [],
					hospitalityGroups: []
				});
			}
			return null;
		}
	});
	await waitFor(() => page.hasButton('Choose chairman and reader'), 'the visit');
	page.button('Choose chairman and reader').click();
	await waitFor(() => page.dialog(), 'the focused visit dialog');
	assert.equal(page.dialog().querySelector('select[name="chairmanParticipantId"] option[value="ben"]').disabled, true, 'Watchtower conductor disabled');
	assert.match(page.dialog().textContent, /The conductor cannot also be the weekend chairman or the Watchtower reader that day\./);
	assert.match(page.dialog().querySelector('.clm-visit-summary').textContent, /Conductor: [^·]+ \(draft\)/, 'a name that waits is marked');
	page.set(page.dialog().querySelector('select[name="chairmanParticipantId"]'), 'cal');
	page.set(page.dialog().querySelector('select[name="watchtowerReaderParticipantId"]'), 'cal');
	submit(page);
	await waitFor(() => /different people/i.test(page.dialog()?.textContent || ''), 'duplicate person validation');
	assert.equal(page.writes().length, 0, 'blocked before submission');

	page.set(page.dialog().querySelector('select[name="watchtowerReaderParticipantId"]'), 'abe');
	submit(page);
	await waitFor(() => !page.dialog(), 'dialog closes on 409 conflict');
	assert.match(text(page), /This date already has a public talk\./);
});

test('the button looks again before it opens: his talk may have been made on a phone meanwhile', async (t) => {
	const load = () => ({ talks: [], weekends: [{ date: '2027-01-10', circuitVisit: { ...visit }, conductor: null }] });
	const made = load();
	const page = await talksPage(t, made);
	made.talks.push(talk('t9', '2027-01-10', { speakerName: 'Circuit overseer', chairmanParticipantId: 'cal' }));
	made.weekends[0].circuitVisit.talkId = 't9';
	page.button('Choose chairman and reader').click();
	await waitFor(() => page.dialog(), 'the talk that is there now');
	assert.ok(page.requests.some((request) => request.path === 'talks/t9'));
	assert.equal(page.dialog().querySelector('select[name="chairmanParticipantId"]').value, 'cal');

	// Somebody else's talk: nothing is opened, and the page says to move it.
	const taken = load();
	const other = await talksPage(t, taken);
	taken.talks.push(talk('t8', '2027-01-10', { displacedByVisit: true }));
	other.button('Choose chairman and reader').click();
	await waitFor(() => /This weekend was changed after you opened the page/.test(text(other)), 'the page again');
	assert.equal(other.dialog(), null);
	assert.match(text(other), /Circuit Overseer visit: move this talk/);
	assert.ok(!other.hasButton('Choose chairman and reader'));
});

test('when the weekends cannot be loaded the page says so and still lists the talks', async (t) => {
	const page = await talksPage(t, { fail: true, talks: [talk('t1', '2027-01-03')] });
	assert.match(text(page), /could not be loaded\. The talks below are complete\./);
	assert.match(text(page), /Carlos Visitor/);
});

test('the event dialog has the weekend titles and song only for a circuit visit', async (t) => {
	const event = { id: 'visit-1', type: 'circuit-visit', label: 'Circuit Overseer visit', startDate: '2027-01-05', endDate: '2027-01-10', circuitOverseerName: 'Tomas Berg', publicTalkTitle: null, concludingTalkTitle: 'Keep Strong', weekendClosingSongNumber: null };
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true, clm_manage_meeting_program: true },
		siteDate: '2026-12-26',
		answer(request) {
			if (request.path === 'talks') return json({ talks: [] });
			if (request.path === 'weekend-meetings') return json({ conductorsEnabled: false, weekends: [{ date: '2027-01-10', circuitVisit: visit, conductor: null }] });
			if (request.path === 'events/visit-1') return json(event);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Edit visit programme'), 'the visit');
	page.button('Edit visit programme').click();
	await waitFor(() => page.dialog(), 'the event dialog');
	const title = page.dialog().querySelector('input[name="publicTalkTitle"]');
	assert.equal(page.dialog().querySelector('input[name="concludingTalkTitle"]').value, 'Keep Strong');
	page.set(title, 'Is God Real?');
	page.set(page.dialog().querySelector('input[name="weekendClosingSongNumber"]'), '12');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	const { body } = page.writes()[0];
	assert.equal(body.publicTalkTitle, 'Is God Real?');
	assert.equal(body.concludingTalkTitle, 'Keep Strong');
	assert.equal(Number(body.weekendClosingSongNumber), 12);
});

test('conductorDialog disables conflicting chairman and reader options and blocks submitting them', async (t) => {
	const candidatesWithReader = [
		{ id: 'ben', name: 'Ben Regular', regular: true, duty: null, onSupportRoster: false },
		{ id: 'abe', name: 'Abe Elder', regular: false, duty: null, onSupportRoster: false },
		{ id: 'cal', name: 'Cal Elder', regular: false, duty: 'chairman', onSupportRoster: false },
		{ id: 'dan', name: 'Dan Elder', regular: false, duty: 'watchtower_reader', onSupportRoster: false }
	];
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true, clm_manage_meeting_program: true },
		siteDate: '2026-12-26',
		answer(request) {
			if (request.path === 'talks') return json({ talks: [talk('t1', '2027-01-03')] });
			if (request.path === 'weekend-meetings') return json({ conductorsEnabled: true, weekends: [{ date: '2027-01-03', circuitVisit: null, conductor: needed }] });
			if (request.path === 'watchtower-conductor/candidates') {
				return json({ date: '2027-01-03', conductor: needed, regularName: 'Ben Regular', candidates: candidatesWithReader });
			}
			if (request.path === 'watchtower-conductor') return json(byHimself);
			if (request.path === 'talk-assignment-candidates') return json({ localSpeakers: [], sundayChairmen: [], watchtowerReaders: [], hospitalityHosts: [], hospitalityGroups: [] });
			if (request.path === 'public-talk-outlines') return json({ outlines: [], repeatWeeks: 26 });
			return null;
		}
	});
	await waitFor(() => page.hasButton('Choose a conductor'), 'the talks');
	page.button('Choose a conductor').click();
	await waitFor(() => conductorSelect(page), 'the conductors');
	const control = conductorSelect(page);
	const optionByValue = (value) => [...control.options].find((option) => option.value === value);

	assert.equal(optionByValue('abe').disabled, false);
	assert.equal(optionByValue('cal').disabled, true);
	assert.equal(optionByValue('cal').textContent, 'Cal Elder — weekend chairman that day');
	assert.equal(optionByValue('dan').disabled, true);
	assert.equal(optionByValue('dan').textContent, 'Dan Elder — Watchtower reader that day');

	// Even if set programmatically, submission is blocked without calling PUT watchtower-conductor.
	page.set(control, 'dan');
	submit(page);
	await waitFor(() => page.dialog()?.querySelector('.clm-dialog-error'), 'conflict error');
	assert.match(page.dialog().querySelector('.clm-dialog-error').textContent, /Dan Elder is the Watchtower reader that day/);
	assert.equal(page.writes().length, 0);
});

test('conductorDialog disables Save conductor while switching dates and awaits the latest candidate load', async (t) => {
	const secondDateLoad = deferred();
	const thirdDateLoad = deferred();
	const weekends = [
		{ date: '2027-01-03', circuitVisit: null, conductor: { ...byHimself, version: 'v1' } },
		{ date: '2027-01-10', circuitVisit: null, conductor: { ...byHimself, version: 'v2' } },
		{ date: '2027-01-17', circuitVisit: null, conductor: { ...byHimself, version: 'v3' } }
	];
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true, clm_manage_meeting_program: true },
		siteDate: '2026-12-26',
		answer(request) {
			if (request.path === 'talks') return json({ talks: [talk('t1', '2027-01-03')] });
			if (request.path === 'weekend-meetings') return json({ conductorsEnabled: true, weekends });
			if (request.path === 'watchtower-conductor/candidates') {
				const date = request.query?.date || '';
				if (date === '2027-01-10') {
					return secondDateLoad.promise.then(() => json({ date, conductor: weekends[1].conductor, regularName: 'Ben Regular', candidates: people }));
				}
				if (date === '2027-01-17') {
					return thirdDateLoad.promise.then(() => json({ date, conductor: weekends[2].conductor, regularName: 'Ben Regular', candidates: people }));
				}
				return json({ date, conductor: weekends[0].conductor, regularName: 'Ben Regular', candidates: people });
			}
			if (request.path === 'watchtower-conductor') return json(byHimself);
			if (request.path === 'talk-assignment-candidates') return json({ localSpeakers: [], sundayChairmen: [], watchtowerReaders: [], hospitalityHosts: [], hospitalityGroups: [] });
			if (request.path === 'public-talk-outlines') return json({ outlines: [], repeatWeeks: 26 });
			return null;
		}
	});
	await waitFor(() => page.hasButton('Watchtower conductor'), 'the talks');
	page.button('Watchtower conductor').click();
	await waitFor(() => conductorSelect(page), 'the initial conductors');
	const saveButton = () => [...page.dialog().querySelectorAll('button')].find((btn) => btn.textContent === 'Save conductor');
	await waitFor(() => saveButton()?.disabled === false, 'save enabled after initial load');

	const dateControl = page.dialog().querySelector('select[name="date"]');
	page.set(dateControl, '2027-01-10');
	assert.equal(saveButton().disabled, true, 'save disables while loading new weekend');

	// Switch to a third weekend before the second finishes; resolving the stale second must not re-enable Save.
	page.set(dateControl, '2027-01-17');
	secondDateLoad.resolve();
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(saveButton().disabled, true, 'stale response must not re-enable save');

	thirdDateLoad.resolve();
	await waitFor(() => saveButton()?.disabled === false && conductorSelect(page), 'save enabled after latest load');
	page.set(conductorSelect(page), 'abe');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { date: '2027-01-17', participantId: 'abe', expectedVersion: 'v3' });
});

test('a weekend that already had one man for both warns, and does not stop another change of the talk', async (t) => {
	// WordPress refuses only what a save changes (Public_Talks::settle_conductor()).
	const page = await talksPage(t, { talks: [talk('t1', '2027-01-03', { chairmanParticipantId: 'ben' })], weekends: [{ date: '2027-01-03', circuitVisit: null, conductor: byHimself }] });
	page.button('Edit').click();
	await waitFor(() => conductorSelect(page), 'the conductors');
	const control = conductorSelect(page);
	assert.equal([...control.options].find((option) => option.value === 'cal').disabled, false, 'the chairman stays selectable: he may be replaced in this dialog');
	const chairman = page.dialog().querySelector('select[name="chairmanParticipantId"]');
	if (![...chairman.options].some((option) => option.value === 'ben')) throw new Error('Ben is not offered as the chairman.');
	page.set(chairman, 'ben');
	assert.match(page.dialog().querySelector('.clm-watchtower-conductor').textContent, /Ben Regular is the weekend chairman that day/);
	page.set(page.dialog().querySelector('[name="title"]'), 'Another title');
	submit(page);
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.equal(page.writes()[0].body.title, 'Another title');
	assert.ok(!Object.hasOwn(page.writes()[0].body, 'conductorParticipantId'));
});
