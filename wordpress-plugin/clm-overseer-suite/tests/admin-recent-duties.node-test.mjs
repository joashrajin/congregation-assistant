// Node-native check; the filename intentionally avoids Vitest discovery.
// The WordPress console (assets/admin-app.js): when a brother last had a weekend duty or a support
// duty, on Public Talks and on the Support roster, and who the roster offers for each role. The words
// are the ones of the contract that the web app and Android read too.
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractFixture, deferred, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const contract = contractFixture('mobile-recent-duties-v1.json');
const today = '2026-02-01';
const token = 's'.repeat(64);
const person = (id, firstName, lastName) => ({ id, firstName, lastName, gender: 'M', active: true, groupId: 1 });
// In the directory's order, by last name.
const brothers = [person('p-adam', 'Adam', 'Alpha'), person('p-ben', 'Ben', 'Beta'), person('p-dan', 'Dan', 'Delta'), person('p-eli', 'Eli', 'Echo'), person('p-never', 'Gus', 'Golf')];
const assigned = (id) => ({ id: `a-${id}`, participantId: id, participant: brothers.find((brother) => brother.id === id) });
/** What support/candidates says of one brother. */
const offer = (id, extra = {}) => ({
	id, away: false, sameWeekConflict: false, conflictReason: null, lastAssignedDate: null, lastAssignedForRole: null, recentCount: 0, supportDutyNextWeek: false, ...extra
});
// The brothers of the contract's list, and Eli who has the duty now.
const offers = [
	...contract.support.answer.candidates.map(({ id, lastAssignedDate, lastAssignedForRole, recentCount, supportDutyNextWeek }) => offer(id, { lastAssignedDate, lastAssignedForRole, recentCount, supportDutyNextWeek })),
	offer('p-eli', { lastAssignedDate: '2025-12-04', lastAssignedForRole: '2025-12-04', recentCount: 1 })
];

/** The Support roster of February 2026 with two roles and one week, and `more` weeks after it. `candidates` and `save` answer their requests. */
async function supportPage(t, { candidates = () => json({ weeks: { w1: { platform: offers, usher: offers } } }), save = null, assignments = { platform: assigned('p-eli') }, more = [] } = {}) {
	const page = startConsole(t, {
		module: 'support',
		search: '&month=2026-02',
		caps: { clm_manage_support_roster: true },
		siteDate: today,
		config: { congregationProfile: { supportRoles: {
			platform: { label: 'Platform', enabled: true, meetingScope: 'both' }, usher: { label: 'Usher', enabled: true, meetingScope: 'both' }
		} } },
		answer(request) {
			if (request.path === 'support/candidates') return candidates(request);
			if (request.path === 'ui-preferences') return json({ siteDate: today, supportArchivedMonths: [] });
			if (request.path === 'support' && request.method === 'PUT') {
				if (save) return save(request);
				const { participantId, role } = request.body;
				return json({ success: true, stateToken: token, assignment: participantId ? { id: `a-${role}`, participantId } : null });
			}
			if (request.path === 'support') {
				return json({ weeks: [{
					id: 'w1', weekDate: 'FEBRUARY 2-8', month: 2, year: 2026, meetingDate: '2026-02-05', weekendDate: '2026-02-08', nominalMeetingDate: '2026-02-05',
					cancelled: false, circuitVisit: false, rescheduled: false, circuitVisitLabels: [], cancellingEventLabels: [], assignments
				}, ...more] });
			}
			if (request.path === 'participants/directory') return json({ participants: brothers });
			if (request.path === 'groups') return json({ groups: [{ id: 1, label: 'North', active: true }] });
			if (request.path === 'support/revisions') return json({ assignmentCount: 1, autoFillCount: 1, stateToken: token, revisions: [] });
			return null;
		}
	});
	const picker = (role, week = 'FEBRUARY 2-8') => page.mount.querySelector(`select[aria-label="${role} assignment for ${week}"]`);
	await waitFor(() => picker('Platform'), 'the roster');
	return { ...page, picker };
}
const values = (select) => [...select.options].map((option) => option.value).filter(Boolean);
const textOf = (select, id) => [...select.options].find((option) => option.value === id).textContent;
const closed = (select) => select.selectedOptions[0].textContent;
const notes = (page, select) => (select.getAttribute('aria-describedby') || '').split(' ').filter(Boolean).map((id) => page.document.getElementById(id).textContent);

test('the roster offers the approved brothers in the server’s order and says when each last had a support duty', async (t) => {
	const page = await supportPage(t);
	const platform = page.picker('Platform');
	assert.deepEqual(page.requests.find((request) => request.path === 'support/candidates').query, { month: '2', year: '2026' });
	// Gus Golf is not approved, so WordPress would refuse him.
	assert.deepEqual(values(platform), ['p-dan', 'p-ben', 'p-adam', 'p-eli']);
	for (const { id, displayName } of contract.support.answer.candidates) {
		assert.equal(textOf(platform, id), [displayName, contract.support.lines[id].join(' · ')].filter(Boolean).join(' — '));
	}
	assert.ok(page.mount.textContent.includes(contract.support.help));
});

test('the closed list shows the name alone, also after another one is chosen', async (t) => {
	const page = await supportPage(t);
	const platform = page.picker('Platform');
	assert.equal(closed(platform), 'Eli Echo');
	page.set(platform, 'p-ben');
	assert.equal(closed(platform), 'Ben Beta');
	assert.equal(textOf(platform, 'p-eli'), 'Eli Echo — Last support duty: 4 Dec 2025');
	await waitFor(() => page.writes().length === 1 && !platform.disabled, 'the save');
	assert.equal(closed(platform), 'Ben Beta');
	page.set(platform, '');
	assert.equal(textOf(platform, 'p-ben'), 'Ben Beta — Last support duty: 15 Jan 2026 · Last in this role: 6 Nov 2025');
	await waitFor(() => page.writes().length === 2 && !platform.disabled, 'the second save');
});

test('what speaks against a brother is in the list, and under it once he is chosen', async (t) => {
	const page = await supportPage(t, { candidates: () => json({ weeks: { w1: { platform: [
		offer('p-dan'),
		offer('p-eli', { sameWeekConflict: true, conflictReason: 'Midweek chairman this week' }),
		offer('p-adam', { away: true }),
		offer('p-ben', { sameWeekConflict: true, conflictReason: 'Has a weekend meeting part or an away talk this weekend' })
	] } } }) });
	const platform = page.picker('Platform');
	assert.equal(textOf(platform, 'p-adam'), 'Adam Alpha — Away');
	assert.equal(textOf(platform, 'p-ben'), 'Ben Beta — Has a weekend meeting part or an away talk this weekend');
	assert.deepEqual(notes(page, platform), ['Warning: Midweek chairman this week']);
	page.set(platform, 'p-dan');
	assert.deepEqual(notes(page, platform), []);
	await waitFor(() => !platform.disabled, 'the save');
});

const secondWeek = {
	id: 'w2', weekDate: 'FEBRUARY 9-15', month: 2, year: 2026, meetingDate: '2026-02-12', weekendDate: '2026-02-15', nominalMeetingDate: '2026-02-12',
	cancelled: false, circuitVisit: false, rescheduled: false, circuitVisitLabels: [], cancellingEventLabels: [], assignments: {}
};
const week2 = 'FEBRUARY 9-15';
/**
 * WordPress with both weeks: it keeps each saved name, and support/candidates answers from what is
 * saved: no duty first, then the longest ago; last, whoever has the week's other role.
 */
function roster(first = {}) {
	const saved = { w1: { ...first }, w2: {} };
	const list = (week, role) => ['p-adam', 'p-ben', 'p-dan'].map((id) => {
		const other = Object.entries(saved[week]).some(([name, holder]) => name !== role && holder === id);
		const before = week === 'w2' && Object.values(saved.w1).includes(id) ? '2026-02-05' : null;
		return offer(id, {
			lastAssignedDate: before, lastAssignedForRole: before && saved.w1[role] === id ? before : null,
			supportDutyNextWeek: week === 'w1' && Object.values(saved.w2).includes(id),
			sameWeekConflict: other, conflictReason: other ? 'Has another support duty this week' : null
		});
	}).sort((left, right) => left.sameWeekConflict - right.sameWeekConflict || Number(Boolean(left.lastAssignedDate)) - Number(Boolean(right.lastAssignedDate)));
	return {
		more: [secondWeek],
		assignments: Object.fromEntries(Object.entries(first).map(([role, id]) => [role, assigned(id)])),
		answer: () => ({ weeks: Object.fromEntries(['w1', 'w2'].map((week) => [week, { platform: list(week, 'platform'), usher: list(week, 'usher') }])) }),
		candidates() { return json(this.answer()); },
		save({ body: { meetingWeekId, role, participantId } }) {
			if (participantId) saved[meetingWeekId][role] = participantId;
			else delete saved[meetingWeekId][role];
			return json({ success: true, stateToken: token, assignment: participantId ? { id: `a-${role}`, participantId } : null });
		}
	};
}
const options = (select) => [...select.options].map((option) => option.textContent);
const reads = (page) => page.requests.filter((request) => request.path === 'support/candidates').length;

test('a saved name changes the dates, the order and the notes of the other lists', async (t) => {
	const server = roster();
	const page = await supportPage(t, { more: server.more, assignments: {}, candidates: () => server.candidates(), save: (request) => server.save(request) });
	const [first, second] = [page.picker('Platform'), page.picker('Platform', week2)];
	assert.deepEqual(options(second), ['Unassigned', 'Adam Alpha', 'Ben Beta', 'Dan Delta']);
	page.set(first, 'p-adam');
	await waitFor(() => values(second)[0] === 'p-ben', 'the new order');
	assert.deepEqual(options(second), ['Unassigned', 'Ben Beta', 'Dan Delta', 'Adam Alpha — Last support duty: 5 Feb 2026']);
	assert.equal(second.value, '');
	assert.equal(closed(first), 'Adam Alpha');
	assert.equal(page.picker('Platform'), first, 'the page is not drawn again');
	page.set(second, 'p-dan');
	await waitFor(() => /next week/.test(textOf(first, 'p-dan')), 'the week before');
	assert.equal(textOf(first, 'p-dan'), 'Dan Delta — Has a support duty the next week');
	// Taken out again, his date goes too.
	page.set(first, '');
	await waitFor(() => values(second)[0] === 'p-adam', 'the order without him');
	assert.equal(textOf(second, 'p-adam'), 'Adam Alpha');
	assert.equal(closed(second), 'Dan Delta');
});

test('a brother with another role that week says so, last in the list, until he is taken out of it', async (t) => {
	const server = roster({ platform: 'p-adam' });
	const page = await supportPage(t, { more: server.more, assignments: server.assignments, candidates: () => server.candidates(), save: (request) => server.save(request) });
	const [platform, usher] = [page.picker('Platform'), page.picker('Usher')];
	assert.deepEqual(options(usher), ['Unassigned', 'Ben Beta', 'Dan Delta', 'Adam Alpha — Has another support duty this week']);
	assert.deepEqual([notes(page, platform), notes(page, usher)], [[], []]);
	page.set(platform, '');
	await waitFor(() => textOf(usher, 'p-adam') === 'Adam Alpha', 'the other list');
	page.set(usher, 'p-adam');
	await waitFor(() => values(platform).at(-1) === 'p-adam', 'the first list');
	assert.equal(textOf(platform, 'p-adam'), 'Adam Alpha — Has another support duty this week');
	assert.deepEqual([notes(page, platform), notes(page, usher)], [[], []]);
});

test('the new dates leave a save under way, the focus and an open list as they are', async (t) => {
	const server = roster();
	const held = deferred();
	const page = await supportPage(t, {
		more: server.more, assignments: {}, candidates: () => server.candidates(),
		save: async (request) => {
			if (request.body.meetingWeekId === 'w2') await held.promise;
			return server.save(request);
		}
	});
	const [first, saving, open, focused] = [page.picker('Platform'), page.picker('Platform', week2), page.picker('Usher', week2), page.picker('Usher')];
	page.set(saving, 'p-dan');
	open.focus();
	let isOpen = true;
	open.matches = (selector) => (selector === ':open' ? isOpen : page.window.Element.prototype.matches.call(open, selector));
	page.set(first, 'p-adam');
	await waitFor(() => values(saving).at(-1) === 'p-adam', 'the other lists');
	assert.equal(saving.value, 'p-dan');
	assert.equal(saving.disabled, true, 'still being saved');
	assert.equal(page.document.activeElement, open);
	assert.deepEqual(options(open), ['Unassigned', 'Adam Alpha', 'Ben Beta', 'Dan Delta'], 'an open list stays');
	// Closed without a choice and opened again: now it is up to date.
	isOpen = false;
	open.dispatchEvent(new page.window.Event('pointerdown', { bubbles: true }));
	assert.deepEqual(options(open), ['Unassigned', 'Ben Beta', 'Dan Delta', 'Adam Alpha — Last support duty: 5 Feb 2026']);
	assert.equal(page.document.activeElement, open);
	// Left without a choice: the same.
	isOpen = true;
	page.set(first, '');
	await waitFor(() => values(saving)[0] === 'p-adam', 'the lists without him');
	assert.equal(values(open)[0], 'p-ben');
	focused.focus();
	assert.equal(values(open)[0], 'p-adam');
	held.resolve();
	await waitFor(() => !saving.disabled, 'the held save');
	assert.equal(closed(saving), 'Dan Delta');
});

test('of several saves only the newest answer counts, and a late older one changes nothing', async (t) => {
	const server = roster();
	const late = deferred();
	let asked = 0;
	const page = await supportPage(t, {
		more: server.more, assignments: {}, save: (request) => server.save(request),
		candidates: async () => {
			asked += 1;
			const answer = server.answer();
			if (asked === 2) await late.promise;
			return json(answer);
		}
	});
	const [first, second] = [page.picker('Platform'), page.picker('Platform', week2)];
	page.set(first, 'p-adam');
	await waitFor(() => reads(page) === 2, 'the first answer asked for');
	page.set(first, 'p-ben');
	await waitFor(() => values(second).at(-1) === 'p-ben', 'the newest answer');
	late.resolve();
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(reads(page), 3);
	assert.deepEqual(options(second), ['Unassigned', 'Adam Alpha', 'Dan Delta', 'Ben Beta — Last support duty: 5 Feb 2026']);
});

test('when the dates cannot be read again, no old ones are left', async (t) => {
	const server = roster({ platform: 'p-adam' });
	let refuse = false;
	const page = await supportPage(t, {
		more: server.more, assignments: server.assignments, save: (request) => server.save(request),
		candidates: () => (refuse ? restError('clm_internal', 'No.', 500) : server.candidates())
	});
	const second = page.picker('Platform', week2);
	const helpShown = () => [...page.mount.querySelectorAll('p')].some((line) => line.textContent === contract.support.help && !line.hidden);
	assert.equal(textOf(second, 'p-adam'), 'Adam Alpha — Last support duty: 5 Feb 2026');
	assert.ok(helpShown());
	refuse = true;
	page.set(page.picker('Platform'), 'p-ben');
	await waitFor(() => !helpShown(), 'the help gone');
	assert.deepEqual(options(second), ['Unassigned', 'Adam Alpha', 'Ben Beta', 'Dan Delta']);
	refuse = false;
	page.set(page.picker('Platform'), 'p-dan');
	await waitFor(helpShown, 'the help again');
	assert.equal(textOf(second, 'p-dan'), 'Dan Delta — Last support duty: 5 Feb 2026');
});

test('without the list of candidates every brother is offered, by name and with nothing said of him', async (t) => {
	for (const candidates of [() => restError('clm_internal', 'No.', 500), () => restError('rest_no_route', 'No.', 404)]) {
		const page = await supportPage(t, { candidates });
		const platform = page.picker('Platform');
		assert.deepEqual([...platform.options].map((option) => option.textContent), ['Unassigned', 'Adam Alpha', 'Ben Beta', 'Dan Delta', 'Eli Echo', 'Gus Golf']);
		assert.equal(platform.value, 'p-eli');
		assert.ok(!page.mount.textContent.includes(contract.support.help));
	}
});

test('a refused or a lost save reads the roster again, and Auto-fill does not run over it', async (t) => {
	for (const lost of [false, true]) {
		const answer = deferred();
		let reloads = 0;
		const page = await supportPage(t, {
			candidates: () => { reloads += 1; return json({ weeks: { w1: { platform: offers, usher: offers } } }); },
			save: async () => {
				await answer.promise;
				if (lost) throw new Error('Failed to fetch');
				return restError('clm_support_conflict', 'He already has a support role that week.', 409);
			}
		});
		page.set(page.picker('Platform'), 'p-ben');
		// Asked for while the save is still on its way: it waits for it, and then does nothing.
		const autoFill = [...page.mount.querySelectorAll('button')].find((control) => /^Auto-fill/.test(control.textContent.trim()));
		assert.ok(autoFill, 'the Auto-fill button');
		autoFill.click();
		answer.resolve();
		await waitFor(() => reloads === 2, 'the roster again');
		await waitFor(() => /The roster was reloaded from WordPress\./.test(page.document.body.textContent), 'what happened');
		assert.equal(closed(page.picker('Platform')), 'Eli Echo');
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.deepEqual(page.writes().map(({ method, path }) => `${method} ${path}`), ['PUT support']);
	}
});

const pool = contract.weekend.answer.candidates.map(({ displayName, ...candidate }) => ({ ...candidate, name: displayName }));
const dateless = pool.map(({ id, name }) => ({ id, name }));
const weekendText = (id, name) => [name, contract.weekend.lines[id].join(' · ')].filter(Boolean).join(' — ') + (id === 'p-eli' ? ' — on the support roster this Sunday' : '');

/** Public Talks with one talk; the brothers have dates only for a date, as WordPress answers. */
async function talksPage(t) {
	const talk = {
		id: 't1', date: contract.weekend.date, title: 'A Talk', isLocal: false, speakerName: 'Carlos Visitor', chairmanParticipantId: contract.weekend.currentId, chairmanName: 'Fred Foxtrot',
		status: 'planned', rowVersion: 3, displacedByVisit: false, weekendCancelled: false
	};
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true },
		siteDate: today,
		answer(request) {
			if (request.path === 'talks') return json({ talks: [talk] });
			if (request.path === 'talks/t1') return json(talk);
			if (request.path === 'weekend-meetings') return json({ conductorsEnabled: false, weekends: [] });
			if (request.path === 'public-talk-outlines') return json({ outlines: [], repeatWeeks: 26 });
			if (request.path === 'talk-assignment-candidates') {
				const names = request.query.date ? pool : dateless;
				return json({ localSpeakers: names, sundayChairmen: names, watchtowerReaders: names, hospitalityHosts: names, weekendPrayers: names, hospitalityGroups: [] });
			}
			return null;
		}
	});
	await waitFor(() => page.hasButton('Add talk'), 'the talks');
	return page;
}
const list = (page, name) => page.dialog()?.querySelector(`select[name="${name}"]`);
const help = (page) => [...page.dialog().querySelectorAll('p')].filter((p) => p.textContent === contract.weekend.help && !p.closest('[hidden]')).length;

test('the talk dialog says when each brother last had a weekend duty, and nothing of whoever has it', async (t) => {
	const page = await talksPage(t);
	page.button('Edit').click();
	await waitFor(() => list(page, 'chairmanParticipantId')?.options.length > 2, 'the brothers');
	const chairman = list(page, 'chairmanParticipantId');
	assert.deepEqual([...chairman.options].map((option) => option.textContent), ['Unassigned', ...pool.map(({ id, name }) => weekendText(id, name))]);
	assert.equal(closed(chairman), 'Fred Foxtrot');
	assert.equal(help(page), 1);
	page.set(chairman, 'p-ben');
	assert.equal(closed(chairman), 'Ben Beta', 'the closed list shows the name alone');
	assert.equal(textOf(chairman, 'p-fred'), 'Fred Foxtrot — Last weekend duty: 5 Oct 2025');
});

test('a new talk says nothing of earlier duties before its date is chosen', async (t) => {
	const page = await talksPage(t);
	page.button('Add talk').click();
	await waitFor(() => list(page, 'chairmanParticipantId')?.options.length > 2, 'the brothers');
	const chairman = () => list(page, 'chairmanParticipantId');
	assert.deepEqual([...chairman().options].slice(1).map((option) => option.textContent), dateless.map(({ name }) => name));
	assert.equal(help(page), 0);
	page.set(page.dialog().querySelector('input[type="date"]'), contract.weekend.date);
	await waitFor(() => /Last weekend duty/.test(chairman().textContent), 'the dates for that date');
	assert.equal(help(page), 1);
});
