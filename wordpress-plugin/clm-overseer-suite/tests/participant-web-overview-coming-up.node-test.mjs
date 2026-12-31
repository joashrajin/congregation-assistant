import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

import {
	NEW_VISIT_MINUTES,
	COMING_UP_FIRST,
	daysAwayText,
	isNoticeOpened,
	matchBrowserBar,
	monthlyReportPromptText,
	monthlyReportRow,
	moreMenuGroups,
	noticeFingerprint,
	openedNoticesNow,
	overviewComingUp,
	overviewDateLine,
	overviewFirstRows,
	overviewHeaderWithoutPart,
	overviewHero,
	overviewNextPart,
	overviewOwnPart,
	overviewPartDetails,
	overviewRow,
	overviewRowList,
	overviewRowText,
	overviewSection,
	ownHallDutyWeeks,
	parseAssignmentOverview,
	parseCongregationMessages,
	parseHallDuties,
	parseNextPublicTalk,
	parseOverviewFieldServiceMeetings,
	parseOverviewGroupVisits,
	parseOverviewShepherdingVisits,
	parseOverviewSpecialEvents,
	parseOverviewWitnessingShifts,
	parseSelfReportsOverview,
	pioneerMonthText,
	readOpenedNotices,
	siteTimeText,
	TOP_NOTICES,
	standsOpen,
	topNotices,
	topNoticeSnippet,
} from '../assets/participant-web-core-v1.mjs';

const readContract = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));

/** Tuesday 12 January 2027, in the week of 11 to 17 January. */
const TODAY = '2027-01-12';

function part(id, occurrenceDate, title, over = {}) {
	return {
		id, occurrenceDate, title,
		type: 'meeting_part', role: 'student', roleLabel: title, status: 'active', contextLabel: 'Midweek meeting',
		previousDate: null, rescheduled: false, circuitVisit: false,
		bucket: occurrenceDate < TODAY ? 'past' : occurrenceDate === TODAY ? 'today' : occurrenceDate <= '2027-01-17' ? 'thisWeek' : 'upcoming',
		...over,
	};
}

const overviewOf = (...items) => ({ today: TODAY, items });

function talk(over = {}, hospitality = {}) {
	return {
		id: 'talk-9', date: '2027-01-17', talkNumber: 12, title: 'Can You Trust Your Future?', speakerName: 'Carl Speaker', isLocal: false,
		...over,
		hospitality: { arranged: false, mine: false, canOffer: false, groups: [], ...hospitality },
	};
}

const keys = (entries) => entries.map((entry) => entry.key);
const dayText = (date, options) => new Intl.DateTimeFormat(undefined, { ...options, timeZone: 'UTC' }).format(new Date(`${date}T12:00:00Z`));

test('the next part is the first one from today on that goes ahead', () => {
	const later = part('meeting:2', '2027-01-21', 'Prayer');
	const first = part('meeting:1', '2027-01-14', 'Bible Reading');
	assert.equal(overviewNextPart(overviewOf(later, part('meeting:0', '2027-01-11', 'Gone'), part('meeting:3', '2027-01-13', 'Off', { status: 'cancelled' }), first)), first);
	assert.equal(overviewNextPart(overviewOf(part('service:1', '2027-01-13', 'Cart', { status: 'needs_review' }))), null);
	assert.equal(overviewNextPart(overviewOf()), null);
	assert.equal(overviewNextPart(null), null);
});

test('how far off a day is', () => {
	assert.equal(daysAwayText(TODAY, TODAY), 'today');
	assert.equal(daysAwayText(TODAY, '2027-01-13'), 'tomorrow');
	assert.equal(daysAwayText(TODAY, '2027-01-14'), 'in 2 days');
	// Over the change to summer time a day is 23 hours.
	assert.equal(daysAwayText('2027-03-27', '2027-03-29'), 'in 2 days');
	assert.equal(daysAwayText(TODAY, '2027-01-11'), '');
	assert.equal(daysAwayText('', '2027-01-14'), '');
	assert.equal(overviewDateLine(TODAY, '2027-01-14'), `${dayText('2027-01-14', { weekday: 'long', day: 'numeric', month: 'long' })}, in 2 days`);
});

test('coming up holds everything once, by date, without the next part', () => {
	const next = part('meeting:1', '2027-01-14', 'Bible Reading');
	const entries = overviewComingUp({
		overview: overviewOf(next, part('support:2:weekend', '2027-01-17', 'Sound operator 1', { type: 'support' }), part('meeting:0', '2027-01-11', 'Gone')),
		nextPublicTalk: talk(),
		fieldServiceMeetings: [
			{ key: 'a|2027-01-16', date: '2027-01-16', status: 'scheduled', startTime: '09:30', groupName: 'Group 3', type: 'midweek' },
			{ key: 'a|2027-01-09', date: '2027-01-09', status: 'scheduled', startTime: '09:30', groupName: 'Group 3', type: 'midweek' },
		],
		groupVisits: [{ id: 'gv', groupName: 'Group 3', startDate: '2027-01-11', endDate: '2027-01-13', status: 'planned', reminders: [] }],
		specialEvents: [{ id: 'ev', type: 'assembly', label: 'Circuit assembly', startDate: '2027-01-17', endDate: '2027-01-17' }],
		shepherdingVisits: [
			{ id: 'undated', visitDate: null, status: 'planned', householdName: 'Dora Publisher', otherVisitors: [] },
			{ id: 'dated', visitDate: '2027-01-17', status: 'planned', householdName: 'Eve Publisher', otherVisitors: [] },
		],
		hallDutyWeeks: [
			{ weekStart: '2027-01-11', nextWeek: false, duties: ['cleaning'] },
			{ weekStart: '2027-01-18', nextWeek: true, duties: ['gardening'] },
		],
	});
	assert.deepEqual(keys(entries), [
		'hallDuty:2027-01-11', // began yesterday, like the group visit: they count from today
		'groupVisit:gv',
		'meeting:a|2027-01-16',
		'event:ev',
		'part:support:2:weekend',
		'talk:talk-9',
		'visit:dated',
		'hallDuty:2027-01-18', // from its Monday
		'visit:undated',
	]);
	assert.deepEqual([entries[0].date, entries[1].date], [TODAY, TODAY]);
	assert.equal(entries.at(-1).date, null);
	assert.equal(new Set(keys(entries)).size, entries.length);
});

test('a cancelled part stays in the list, and is never the next part', () => {
	const entries = overviewComingUp({ overview: overviewOf(part('meeting:1', '2027-01-14', 'Bible Reading', { status: 'cancelled' })) });
	assert.deepEqual(keys(entries), ['part:meeting:1']);
	assert.deepEqual(overviewRowText(entries[0], { today: TODAY }).flags, ['Cancelled']);
});

test('his own part in the next public talk is that talk’s row', () => {
	const next = part('meeting:1', '2027-01-14', 'Bible Reading');
	const chairman = part('talk:talk-9:chairman', '2027-01-17', 'Can You Trust Your Future?', { type: 'public_talk', role: 'chairman', roleLabel: 'Chairman', contextLabel: 'Weekend meeting' });
	const reader = { ...chairman, id: 'talk:talk-9:watchtower_reader', role: 'watchtower_reader', roleLabel: 'Watchtower reader' };
	const other = { ...chairman, id: 'talk:talk-10:chairman', occurrenceDate: '2027-01-24', bucket: 'upcoming' };
	const entries = overviewComingUp({ overview: overviewOf(next, chairman, reader, other), nextPublicTalk: talk({}, { canOffer: true }) });
	assert.deepEqual(keys(entries), ['talk:talk-9', 'part:talk:talk-10:chairman']);
	const row = overviewRowText(entries[0], { today: TODAY });
	assert.equal(row.title, 'Public talk: Carl Speaker');
	assert.equal(row.line, 'Your part, Chairman, Watchtower reader, Offer hospitality · Can You Trust Your Future?');
	assert.equal(row.own, true);
	// A saved copy cannot take an offer.
	assert.equal(overviewRowText(entries[0], { today: TODAY, offline: true }).line, 'Your part, Chairman, Watchtower reader · Can You Trust Your Future?');
});

test('the talk in the header stays in the list only for its hospitality', () => {
	const chairman = part('talk:talk-9:chairman', '2027-01-17', 'Can You Trust Your Future?', { type: 'public_talk', role: 'chairman', roleLabel: 'Chairman' });
	const shown = (hospitality) => keys(overviewComingUp({ overview: overviewOf(chairman), nextPublicTalk: talk({}, hospitality) }));
	assert.deepEqual(shown({}), []);
	assert.deepEqual(shown({ canOffer: true }), ['talk:talk-9']);
	assert.deepEqual(shown({ arranged: true }), ['talk:talk-9']);
	assert.deepEqual(shown({ mine: true, arranged: true }), ['talk:talk-9']);
	assert.deepEqual(shown({ groups: [{ id: 3, label: 'Group 3' }] }), ['talk:talk-9']);
	// Somebody else's talk is always there; one that has gone (a saved copy) is not.
	assert.deepEqual(keys(overviewComingUp({ overview: overviewOf(), nextPublicTalk: talk() })), ['talk:talk-9']);
	assert.deepEqual(keys(overviewComingUp({ overview: overviewOf(), nextPublicTalk: talk({ date: '2027-01-10' }) })), []);
});

const comingUpContract = readContract('mobile-overview-coming-up-v1.json');

/** The fixture's names for the kinds of row. */
const CONTRACT_KINDS = {
	part: 'part', talk: 'talk', hallDuty: 'hallDuty', meeting: 'fieldServiceMeeting', event: 'specialEvent', groupVisit: 'groupVisit', visit: 'shepherdingVisit',
	witnessing: 'witnessingShift',
};

test('what is next and what shows at first, by the cases the Android app has too', async (t) => {
	for (const each of comingUpContract.cases) {
		await t.test(each.name, () => {
			const answer = {
				...comingUpContract.answer,
				...each.replace,
				overview: { ...comingUpContract.answer.overview, items: each.items.map((name) => comingUpContract.items[name]) },
			};
			const overview = parseAssignmentOverview(answer);
			const next = overviewNextPart(overview);
			assert.equal(next?.id ?? null, each.expected.nextPart);

			const publisher = each.page === 'publisher';
			const entries = overviewComingUp({
				overview,
				...(publisher ? {} : { nextPart: null }),
				nextPublicTalk: parseNextPublicTalk(answer.nextPublicTalk),
				fieldServiceMeetings: parseOverviewFieldServiceMeetings(answer, overview.today, overview.to),
				groupVisits: parseOverviewGroupVisits(answer, overview.today),
				specialEvents: parseOverviewSpecialEvents(answer, overview.today),
				shepherdingVisits: parseOverviewShepherdingVisits(answer, overview.today, overview.to),
				hallDutyWeeks: ownHallDutyWeeks(parseHallDuties({ ...comingUpContract.hallDuties, ownGroupId: each.ownGroupId }), overview.today),
				witnessingShifts: parseOverviewWitnessingShifts(answer, overview.today),
			});
			const { rows, leftOut } = overviewFirstRows(entries, overview);
			assert.deepEqual(entries.map((entry) => ({
				kind: CONTRACT_KINDS[entry.kind], id: entry.key.slice(entry.kind.length + 1), date: entry.date, first: rows.includes(entry),
			})), each.expected.rows.map(({ kind, id, date, first }) => ({ kind, id, date, first })));
			assert.equal(leftOut, each.expected.seeAll);
			assert.deepEqual(rows, entries.filter((entry) => rows.includes(entry)), 'the order stays');

			// The words of the next part, as the publisher's header has them.
			if (publisher && next !== null && each.expected.header.title !== undefined) {
				const part = overviewOwnPart(next);
				assert.deepEqual([part.title, overviewPartDetails(part).join(', ')], [each.expected.header.title, each.expected.header.details]);
				assert.equal(part.id, next.id, 'only its words differ');
			}

			each.expected.rows.forEach((expected, index) => {
				if (expected.own !== undefined) assert.equal(overviewRowText(entries[index], { today: overview.today }).own, expected.own, expected.id);
				if (expected.line === undefined) return;
				const words = overviewRowText(entries[index], { today: overview.today, offline: !each.canOffer });
				if (expected.flags !== undefined) assert.deepEqual(words.flags, expected.flags, expected.id);
				// "{09:30}" is that time as the app writes it.
				const line = expected.line.replace(/\{(\d\d:\d\d)\}/g, (_, time) => siteTimeText(time));
				assert.deepEqual([words.title, words.line], [expected.title, line]);
			});
			if (publisher && next === null) assert.deepEqual(overviewHeaderWithoutPart(entries), each.expected.header);
		});
	}
});

test('the shared cases have every kind of part in a talk, in the header and in the rows', () => {
	const { cases, items } = comingUpContract;
	const parts = Object.values(items).filter(({ type }) => type === 'public_talk');
	assert.deepEqual([...new Set(parts.map(({ role }) => role))].sort(), ['away_speaker', 'chairman', 'closing_prayer', 'hospitality_host', 'opening_prayer', 'speaker', 'watchtower_conductor', 'watchtower_reader']);
	const headers = cases.map(({ expected }) => expected.header).filter((header) => header?.title !== undefined && header.part !== undefined);
	assert.ok(headers.some(({ title, details }) => title === 'Chairman' && details === ''), 'a talk without a title');
	assert.ok(headers.some(({ title, details }) => title === 'Watchtower reader' && details === 'Public talk: Why Pray?'));
	assert.ok(headers.some(({ title, details }) => title === 'Why Pray?' && details === 'Speaker'), 'the speaker\'s own');
	assert.ok(headers.some(({ title, details }) => title === 'Watchtower study (30 minutes)' && details === 'Watchtower conductor'));
});

test('a part of his own in a talk another gives has the role as its title, and nothing else is changed', () => {
	const chairman = part('talk:one:chairman', '2027-01-24', 'Why Pray?', { type: 'public_talk', role: 'chairman', roleLabel: 'Chairman', contextLabel: 'Sunday meeting' });
	assert.deepEqual({ ...overviewOwnPart(chairman) }, { ...chairman, title: 'Chairman', roleLabel: 'Public talk: Why Pray?' });
	for (const title of ['Public talk', ' ']) {
		assert.deepEqual(overviewPartDetails(overviewOwnPart({ ...chairman, title })), [], 'nothing beside the role while the talk has no title');
	}
	for (const same of [
		part('talk:one:speaker', '2027-01-24', 'Why Pray?', { type: 'public_talk', role: 'speaker', roleLabel: 'Speaker' }),
		part('away-talk:1', '2027-01-24', 'No. 12 · Trust', { type: 'public_talk', role: 'away_speaker', roleLabel: 'Away speaker · Hollybank', contextLabel: null }),
		part('meeting:one:chairman', '2027-01-24', 'Chairman', { type: 'meeting_part', role: 'chairman', roleLabel: 'Chairman' }),
	]) assert.equal(overviewOwnPart(same), same);
	const [row] = overviewComingUp({ overview: overviewOf(chairman), nextPart: null }).map((entry) => overviewRowText(entry, { today: TODAY }));
	assert.match(row.label, /^Chairman, Your part, Public talk: Why Pray\?, /, 'for a screen reader too');
});

test('a day and its month stay together where a line is drawn, and the words themselves are the same', () => {
	const { document } = new JSDOM('').window;
	const day = (iso) => new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(`${iso}T12:00:00Z`));
	const together = (node) => [...node.querySelectorAll('.clm-nowrap')].map((span) => span.textContent);
	const row = (line, flags = []) => overviewRow(document, { title: 'Visit', line, flags, tile: { icon: 'visit' } });

	const moved = `Moved from ${day('2027-01-07')}`;
	const visit = row(`With Marcus Bennett, ${day('2027-01-01')}`, [moved]);
	assert.deepEqual(together(visit), [day('2027-01-01'), day('2027-01-07')]);
	assert.equal(visit.querySelector('.clm-row-line').textContent, `With Marcus Bennett, ${day('2027-01-01')}`);
	assert.ok(!visit.textContent.includes('\u00a0'));
	assert.deepEqual(together(row('Group North, 9–10 January')), ['9–10 January']);
	assert.deepEqual(together(row('Group North, 30 January – 1 February')), ['30 January', '1 February']);
	assert.deepEqual(together(row('Your part, 12 Marchers')), [], 'only a month, not the start of a word');
	assert.equal(row(day('2027-01-01')).querySelector('.clm-row-line').children.length, 0);

	const hero = overviewHero(document, { eyebrow: 'Your next part', title: 'Bible Reading', lines: [`Friday ${day('2027-01-01')}, in 2 days`] });
	assert.deepEqual(together(hero), [day('2027-01-01')]);
	assert.equal(hero.querySelector('.clm-hero-line').textContent, `Friday ${day('2027-01-01')}, in 2 days`);
	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	assert.match(css, /\.clm-nowrap \{\s*white-space: nowrap;\s*\}/);
});

test('the first rows without an answer about the week', () => {
	assert.equal(COMING_UP_FIRST, 5);
	assert.deepEqual(overviewFirstRows([], null), { rows: [], leftOut: false });
	// No date to go by: the first five, and nothing is taken for the next part.
	const weeks = Array.from({ length: 6 }, (_, index) => ({ kind: 'hallDuty', key: `hallDuty:${index}`, date: '2027-01-12', source: {}, ownParts: [] }));
	assert.deepEqual(overviewFirstRows(weeks, null), { rows: weeks.slice(0, 5), leftOut: true });
});

test('a notice is not new while it says what was opened, by the cases the Android app has too', async (t) => {
	const contract = readContract('mobile-overview-notices-v1.json');
	const showing = (list) => parseCongregationMessages({
		messages: list.map(({ notice, change }) => ({ ...contract.notices[notice], ...change })),
	});
	for (const each of contract.cases) {
		await t.test(each.name, () => {
			// Saved and read again between two refreshes, as when the app was closed.
			const saved = (opened) => readOpenedNotices(structuredClone([...opened]));
			let opened = readOpenedNotices(each.savedIds);
			for (const step of each.steps) {
				const messages = showing(step.showing);
				opened = saved(openedNoticesNow(opened, messages));
				assert.deepEqual(messages.filter((message) => !isNoticeOpened(opened, message)).map((message) => message.id), step.toDo);
				assert.deepEqual([...opened.keys()].sort(), [...step.remembered].sort());
				for (const id of step.open) opened.set(id, noticeFingerprint(messages.find((message) => message.id === id)));
			}
		});
	}
});

test('which notices stand at the top of the Overview, by the cases the Android app has too', async (t) => {
	const { notices, top } = readContract('mobile-overview-notices-v1.json');
	assert.equal(TOP_NOTICES, top.limit);
	for (const each of top.cases) {
		await t.test(each.name, () => {
			const messages = parseCongregationMessages({
				messages: top.board.map((entry) => ({ ...notices.memorial, ...entry, isPinned: entry.isPinned || each.pinned.includes(entry.id) })),
			});
			const opened = new Map(messages.filter(({ id }) => each.opened.includes(id)).map((message) => [message.id, noticeFingerprint(message)]));
			assert.deepEqual(topNotices(messages, opened, each.openedHere, each.reading).map((message) => message.id), each.top);
		});
	}
});

test('which of them stands open by itself, by the cases the Android app has too', async (t) => {
	const { notices, open } = readContract('mobile-overview-notices-v1.json');
	assert.equal(NEW_VISIT_MINUTES, open.newVisitMinutes);
	for (const each of open.cases) {
		await t.test(each.name, () => {
			const [message] = parseCongregationMessages({ messages: [{ ...notices.memorial, audienceType: 'all', isPinned: false, mine: false, ...each.change }] });
			assert.equal(standsOpen(message), each.open);
		});
	}
});

test('a closed notice says its first words, and one for the elders none', () => {
	const said = (over) => topNoticeSnippet({ audienceType: 'all', audienceLabel: 'Everyone', body: '', ...over });
	assert.equal(said({ body: ' At 18:00\n\nin the  hall. ' }), 'At 18:00 in the hall.');
	assert.equal(said({ body: '\u{1F600}'.repeat(201) }), `${'\u{1F600}'.repeat(200)}\u2026`);
	assert.equal(said({ audienceType: 'elders', audienceLabel: 'Elders', body: 'Private.' }), 'Elders');
	assert.equal(said({ audienceType: 'elders', audienceLabel: '', body: 'Private.' }), 'For the elders');
});

test('a closed notice without a text says what its files are, and one for the elders not even that', () => {
	const files = (...names) => names.map((fileName, index) => ({ id: `file-${index}`, fileName, mimeType: fileName.endsWith('.pdf') ? 'application/pdf' : 'image/png' }));
	const said = (attachments, over) => topNoticeSnippet({ audienceType: 'all', audienceLabel: 'Everyone', body: '', attachments, ...over });
	assert.equal(said(files('Announcements.pdf')), 'PDF document');
	assert.equal(said(files('Announcements.pdf', 'Map.png')), '1 PDF document and 1 picture');
	assert.equal(said(files('Announcements.pdf', 'Map.png', 'List.pdf')), '2 PDF documents and 1 picture');
	assert.equal(said(files('Announcements.pdf'), { body: 'Read it by Sunday.' }), 'Read it by Sunday.');
	assert.equal(said(files('Announcements.pdf'), { audienceType: 'elders', audienceLabel: 'Elders' }), 'Elders');
	assert.equal(said([]), '');
});

test('what is remembered of an opened notice is short, and never what it says', () => {
	const [message] = parseCongregationMessages({ messages: [readContract('mobile-overview-notices-v1.json').notices.letter] });
	assert.match(noticeFingerprint(message), /^[0-9a-f]{8}$/);
	// Moving words from the title to the text is another notice.
	assert.notEqual(noticeFingerprint({ ...message, title: 'AB', body: 'C' }), noticeFingerprint({ ...message, title: 'A', body: 'BC' }));
	const opened = new Map([[message.id, noticeFingerprint(message)]]);
	assert.equal(openedNoticesNow(opened, [message]), opened, 'nothing to save');
	assert.deepEqual([...readOpenedNotices(['old', ['new', '0000abcd'], [7, 'x'], ['y'], null])], [['old', ''], ['new', '0000abcd']]);
	assert.equal(readOpenedNotices(undefined).size, 0);
});

test('the words of each kind of row', () => {
	const text = (input, options = {}) => overviewRowText(overviewComingUp({ overview: overviewOf(), ...input })[0], { today: TODAY, ...options });
	const own = (item) => overviewRowText({ kind: 'part', date: item.occurrenceDate, source: item, ownParts: [] }, { today: TODAY });

	const sound = own(part('support:2:weekend', '2027-01-17', 'Sound operator 1', { type: 'support' }));
	assert.deepEqual([sound.title, sound.line, sound.own], ['Sound operator 1', 'Your part', true]);
	assert.deepEqual(sound.tile, { weekday: dayText('2027-01-17', { weekday: 'short' }), day: '17' });
	assert.equal(own(part('meeting:1', '2027-01-14', 'Starting a Conversation', { roleLabel: 'Assistant', contextLabel: 'Midweek meeting · Auxiliary classroom 1' })).line, 'Your part, Assistant, Auxiliary classroom 1');
	assert.equal(own(part('service:1', '2027-01-16', 'Cart witnessing', { type: 'service', contextLabel: 'Group 3' })).line, 'Your part, Group 3');
	assert.equal(own(part('away-talk:1', '2027-01-16', 'No. 12 · Trust', { type: 'public_talk', role: 'away_speaker', roleLabel: 'Away speaker · Hollybank', contextLabel: null })).line, 'Your part, Away speaker · Hollybank');
	// The tile has no month, so a day in another month says which.
	const far = own(part('meeting:2', '2027-02-04', 'Prayer', { rescheduled: true, previousDate: '2027-02-03', circuitVisit: true }));
	assert.equal(far.line, `Your part, ${dayText('2027-02-04', { day: 'numeric', month: 'long' })}`);
	assert.equal(far.label, `Prayer, Your part, ${far.flags.join(', ')}, ${dayText('2027-02-04', { weekday: 'long', day: 'numeric', month: 'long' })}`, 'the day is said once');
	assert.deepEqual(far.flags, [`Moved from ${dayText('2027-02-03', { day: 'numeric', month: 'long' })}`, 'Circuit overseer visit']);

	const meeting = { key: 'a|1', date: '2027-01-16', status: 'scheduled', startTime: '09:30', groupName: 'Group 3', type: 'midweek' };
	assert.deepEqual(Object.values(text({ fieldServiceMeetings: [meeting] })).slice(0, 2), ['Field service meeting', `${siteTimeText('09:30')}, Group 3`]);
	const cart = text({ fieldServiceMeetings: [{ ...meeting, type: 'cart_witnessing', status: 'cancelled' }] });
	assert.equal(cart.line, `${siteTimeText('09:30')}, Cart Witnessing, Group 3`);
	assert.deepEqual(cart.flags, ['Cancelled']);
	const conducted = text({ fieldServiceMeetings: [{ ...meeting, youConduct: true }] });
	assert.deepEqual([conducted.line, conducted.own], [`You conduct, ${siteTimeText('09:30')}, Group 3`, true]);
	assert.ok(conducted.label.startsWith('Field service meeting, You conduct, '));
	const cancelled = text({ fieldServiceMeetings: [{ ...meeting, youConduct: true, status: 'cancelled' }] });
	assert.deepEqual([cancelled.line, cancelled.own], [`${siteTimeText('09:30')}, Group 3`, false], 'nobody conducts a cancelled one');
	const icons = (...duties) => text({ hallDutyWeeks: [{ weekStart: '2027-01-11', nextWeek: false, duties }] }).tile.icon;
	assert.deepEqual([icons('cleaning'), icons('gardening'), icons('cleaning', 'gardening')], ['cleaning', 'gardening', 'cleaning']);
	const jsdom = new JSDOM('').window.document;
	assert.ok(overviewRow(jsdom, { title: 'Gardening', tile: { icon: 'gardening' } }).querySelector('svg.clm-row-icon path'));

	assert.equal(text({ nextPublicTalk: talk() }).line, 'Can You Trust Your Future?');
	assert.equal(text({ nextPublicTalk: talk({ speakerName: ' ', title: '' }) }).title, 'Public talk');
	assert.equal(text({ nextPublicTalk: talk({}, { canOffer: true }) }).line, 'Offer hospitality');
	assert.equal(text({ nextPublicTalk: talk({}, { mine: true, arranged: true }) }).line, 'You are providing hospitality');
	// An offer another person made first is nothing to do: the talk itself is what is coming up.
	assert.equal(text({ nextPublicTalk: talk({}, { arranged: true }) }).line, 'Can You Trust Your Future?');

	assert.deepEqual(text({ hallDutyWeeks: [{ weekStart: '2027-01-11', nextWeek: false, duties: ['cleaning'] }] }), {
		title: 'Hall cleaning', line: 'Your group, this week', flags: [], own: false, tile: { icon: 'cleaning' }, label: 'Hall cleaning, Your group, this week',
	});
	const both = text({ hallDutyWeeks: [{ weekStart: '2027-01-18', nextWeek: true, duties: ['cleaning', 'gardening'] }] });
	assert.deepEqual([both.title, both.line], ['Hall cleaning and gardening', 'Your group, next week']);
	assert.equal(text({ hallDutyWeeks: [{ weekStart: '2027-01-11', nextWeek: false, duties: ['gardening'] }] }).title, 'Gardening');

	const undated = text({ shepherdingVisits: [{ id: 'v', visitDate: null, status: 'postponed', householdName: 'Dora Publisher', otherVisitors: ['Ben Servant'] }] });
	assert.deepEqual([undated.title, undated.line, undated.flags, undated.tile], ['Visit to Dora Publisher', 'No date yet, With Ben Servant', ['Postponed'], { icon: 'visit' }]);
	const visit = text({ groupVisits: [{ id: 'gv', groupName: 'Group 3', startDate: '2027-01-16', endDate: '2027-01-17', status: 'planned', reminders: [] }] });
	assert.equal(visit.title, 'Service Overseer visit');
	const january = dayText('2027-01-17', { month: 'long' });
	assert.equal(visit.line, `Group 3, 16–17 ${january}`, 'without the year, as every other row');
	const overMonths = text({ specialEvents: [{ id: 'ev', type: 'convention', label: 'Convention', startDate: '2027-01-30', endDate: '2027-02-01' }] });
	assert.equal(overMonths.line, `${dayText('2027-01-30', { day: 'numeric', month: 'long' })} – ${dayText('2027-02-01', { day: 'numeric', month: 'long' })}`);
	const event = text({ specialEvents: [{ id: 'ev', type: 'memorial', label: 'Memorial', startDate: '2027-03-22', endDate: '2027-03-22' }] });
	assert.deepEqual([event.title, event.line], ['Memorial', dayText('2027-03-22', { day: 'numeric', month: 'long' })]);
	const cancelling = { id: 'ev', type: 'assembly', label: 'Circuit assembly', startDate: '2027-01-17', endDate: '2027-01-17', cancelsMidweek: false, cancelsWeekend: true };
	assert.equal(text({ specialEvents: [cancelling] }).line, 'Assembly · Cancels the weekend meeting');
	assert.equal(text({ specialEvents: [{ ...cancelling, type: 'convention', label: 'Convention', cancelsMidweek: true }] }).line, 'Cancels both meetings');
	assert.equal(text({ specialEvents: [{ id: 'ev', type: 'circuit-visit', label: 'Visit of Brother Example', startDate: '2027-01-14', endDate: '2027-01-14' }] }).line, 'Circuit Overseer visit');
});

test('what a part’s title leaves out', () => {
	assert.deepEqual(overviewPartDetails(part('meeting:1', '2027-01-14', 'Bible Reading', { roleLabel: 'Student' })), ['Student']);
	assert.deepEqual(overviewPartDetails(part('meeting:1', '2027-01-14', 'Chairman', { roleLabel: 'chairman' })), []);
});

test('a study point that cannot be read is left out, never the Overview', () => {
	const { answer, items } = comingUpContract;
	for (const studyPoint of [null, 10, '', '  ', 'x'.repeat(121), { text: 'th study 10' }]) {
		const overview = parseAssignmentOverview({ ...answer, overview: { ...answer.overview, items: [{ ...items.reading, studyPoint }] } });
		assert.equal(overview.items[0].studyPoint, null);
		assert.deepEqual(overviewPartDetails(overview.items[0]), ['Student']);
	}
});

test('the reports still to be sent read as on Android, and as one short row', () => {
	const fixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-self-reports-v1.json', import.meta.url), 'utf8'));
	const overview = parseSelfReportsOverview(fixture.overview);
	const withPeople = (...people) => ({ ...overview, people });
	const [ruth, , anele] = overview.people;
	const notSent = (person, ...dueMonths) => ({
		...person,
		reports: person.reports.map((entry) => (dueMonths.includes(entry.month) ? { ...entry, due: true, report: null } : entry)),
	});
	assert.equal(monthlyReportPromptText(overview), 'Anele Moyo’s report for October 2026 has not been sent yet.');
	assert.deepEqual(monthlyReportRow(overview), {
		title: 'October report', line: 'Anele Moyo, not sent yet', label: 'October report: Anele Moyo’s report for October 2026 has not been sent yet.',
	});
	assert.equal(monthlyReportPromptText(withPeople(notSent(ruth, 10))), 'Your report for October 2026 has not been sent yet.');
	assert.deepEqual(monthlyReportRow(withPeople(notSent(ruth, 10))), {
		title: 'October report', line: 'Not sent yet', label: 'October report: Your report for October 2026 has not been sent yet.',
	});
	const twoMonths = withPeople(notSent(ruth, 10, 11));
	assert.equal(monthlyReportPromptText(twoMonths), 'Your reports for October 2026 and November 2026 have not been sent yet.');
	assert.deepEqual(monthlyReportRow(twoMonths).title, 'October and November reports');
	const household = withPeople(notSent(ruth, 10), anele);
	assert.equal(monthlyReportPromptText(household), '2 reports for October 2026 have not been sent yet.');
	assert.equal(monthlyReportRow(household).line, '2 not sent yet');
	// Sent, or not due yet: nothing. Not answered: nothing, never "none missing".
	assert.equal(monthlyReportRow(withPeople(ruth)), null);
	assert.equal(monthlyReportPromptText(null), null);
	assert.equal(monthlyReportRow(null), null);
});

test('a pioneer’s hours this month are counted as on their own page, and never guessed', () => {
	const fixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-pioneer-hours-v1.json', import.meta.url), 'utf8'));
	const { overview, auxiliaryOverview } = fixture;
	const month = (answer, change) => ({
		...answer,
		months: answer.months.map((entry) => (entry.year === 2026 && entry.month === 12 ? { ...entry, ...change } : entry)),
	});
	assert.equal(overview.today, '2026-12-13');
	// A regular pioneer's credit time counts, and whole hours are shown.
	assert.equal(pioneerMonthText(month(overview, { minutes: 1799, creditMinutes: 180 })), '32 of 50');
	assert.equal(pioneerMonthText(month(overview, { minutes: 0, creditMinutes: 0 })), '0 of 50', 'known to be none');
	// An auxiliary pioneer's does not, and the goal is the one chosen for the month.
	assert.equal(pioneerMonthText(month(auxiliaryOverview, { minutes: 600, creditMinutes: 120, approved: true, goalHours: 15 })), '10 of 15');
	assert.equal(pioneerMonthText(month(auxiliaryOverview, { approved: false })), '');
	for (const unknown of [null, {}, fixture.notEligible, { ...overview, months: [] }, { ...overview, today: '2028-01-01' }, month(overview, { minutes: '12' }), { ...overview, monthGoalHours: null }]) {
		assert.equal(pioneerMonthText(unknown), '');
	}
});

test('the header, the rows and the More groups are named for a screen reader by the words on them', () => {
	const doc = new JSDOM('<!doctype html><body></body>').window.document;
	const button = doc.createElement('button');
	const hero = overviewHero(doc, { eyebrow: 'Your next part', title: 'Bible Reading', lines: ['Thursday 14 January, in 2 days', ''], actions: [button] });
	assert.equal(hero.className, 'clm-hero');
	assert.equal(hero.querySelector(`#${hero.getAttribute('aria-labelledby')}`).textContent, 'Your next part');
	assert.equal(hero.querySelector('.clm-hero-title').textContent, 'Bible Reading');
	assert.equal(hero.querySelector('.clm-hero-actions').firstChild, button);
	assert.equal(overviewHero(doc, { eyebrow: 'Needs you', title: 'Nothing waiting' }).querySelector('.clm-hero-actions'), null);

	let opened = null;
	const count = overviewRow(doc, { title: 'Requests', line: 'From publishers', tile: { count: 2 }, tone: 'amber', onClick: (row) => { opened = row; } });
	assert.equal(count.getAttribute('aria-label'), 'Requests, 2, From publishers');
	assert.equal(count.querySelector('.clm-row-tile--amber').textContent, '2');
	count.click();
	assert.equal(opened, count);
	const day = overviewRow(doc, { title: 'Sound operator 1', line: 'Your part', flags: ['Cancelled'], tile: { weekday: 'Sun', day: '17' }, tone: 'own', label: 'Sound operator 1, Your part' });
	assert.equal(day.querySelector('.clm-row-tile--own').textContent, 'Sun17');
	assert.equal(day.querySelector('.clm-row-flag').textContent, 'Cancelled');
	assert.ok(overviewRow(doc, { title: 'Notice', tile: { icon: 'notice' } }).querySelector('svg.clm-row-icon path'));

	const list = overviewRowList(doc, [count, [day, button]]);
	assert.equal(list.getAttribute('role'), 'list');
	assert.deepEqual([...list.children].map((item) => item.children.length), [1, 2]);
	const section = overviewSection(doc, { id: 'coming', title: 'Coming up', beside: button, children: [list] });
	assert.equal(section.querySelector('#coming').tagName, 'H2');
	assert.equal(section.querySelector('.clm-overview-head').lastChild, button);

	const more = moreMenuGroups(doc, [
		{ title: 'For you', rows: [] },
		{ title: 'Congregation', rows: [
			{ target: 'notices', label: 'Notice board', status: '2 up now', onClick: () => {} },
			{ target: 'shepherding', label: 'Shepherding', status: null, onClick: () => {} },
		] },
	]);
	assert.deepEqual([...more.querySelectorAll('.clm-more-heading')].map((heading) => heading.textContent), ['Congregation'], 'a group without rows has no heading');
	const [board, shepherding] = more.querySelectorAll('.clm-more-item');
	assert.equal(board.dataset.clmMoreTarget, 'notices');
	assert.equal(board.getAttribute('aria-label'), 'Notice board, 2 up now');
	assert.equal(shepherding.querySelector('.clm-more-status'), null, 'an unknown status is left out');
	assert.equal(shepherding.hasAttribute('aria-label'), false);
});

test('the phone’s own bar takes the colour of the bar at the top of the page', () => {
	const css = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
	const [light, dark] = [css.match(/^:root \{([^}]*)\}/m)[1], css.match(/@media \(prefers-color-scheme: dark\) \{\s*:root \{([^}]*)\}/)[1]];
	const token = (block, name) => block.match(new RegExp(`${name}: (#[0-9a-f]{6});`))[1];
	const doc = new JSDOM(`<!doctype html><head>
		<meta name="theme-color" content="#f4f7fc" media="(prefers-color-scheme: light)">
		<meta name="theme-color" content="#0b1420" media="(prefers-color-scheme: dark)"></head>`).window.document;
	const colours = () => [...doc.querySelectorAll('meta[name="theme-color"]')].map((meta) => meta.getAttribute('content'));
	matchBrowserBar(doc, 'navy');
	assert.deepEqual(colours(), [token(light, '--clm-app-hero'), token(dark, '--clm-app-hero')]);
	matchBrowserBar(doc, 'bar');
	assert.deepEqual(colours(), [token(light, '--clm-app-surface-high'), token(dark, '--clm-app-surface-high')]);
	matchBrowserBar(doc, '');
	assert.deepEqual(colours(), ['#f4f7fc', '#0b1420']);
	matchBrowserBar({}, 'navy');
});
