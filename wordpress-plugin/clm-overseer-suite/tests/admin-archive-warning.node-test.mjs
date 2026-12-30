// WordPress console (assets/admin-app.js): the question before a month is archived warns when it
// still has meetings or service dates to come, because an archived month is locked in WordPress and in
// the apps. The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';

const locked = 'While the month is archived nobody can change its names, in WordPress or in the app.';
const week = (id, meetingDate, weekendDate, changes = {}) => ({
	id, weekDate: `WEEK ${id}`, weekStart: meetingDate, month: 12, year: 2026, meetingDate, weekendDate, nominalMeetingDate: meetingDate,
	bibleReading: '', classroomCount: 1, parts: [], assignments: {}, cancelled: false, midweekCancelled: false, weekendCancelled: false,
	circuitVisit: false, rescheduled: false, circuitVisitLabels: [], cancellingEventLabels: [], ...changes
});
/** December 2026: its last week runs into January, as a month owns the weeks that begin in it. */
const december = [
	week('1', '2026-12-17', '2026-12-20'),
	week('2', '2026-12-24', '2026-12-27'),
	week('3', '2026-12-31', '2027-01-03')
];

/** One of the three pages with December 2026 on it, and what its archive question says and is confirmed with. */
async function archiveQuestion(t, module, siteDate, { weeks = december, assignments = [] } = {}) {
	const page = startConsole(t, {
		module,
		search: '&month=2026-12',
		caps: { clm_manage_meeting_program: true, clm_manage_support_roster: true, clm_manage_service_schedule: true },
		siteDate,
		config: { congregationProfile: { supportRoles: { usher: { label: 'Usher', enabled: true, meetingScope: 'midweek' } } } },
		answer(request) {
			if (request.path === 'schedule-drafts') {
				return json({
					kind: request.query.kind, month: request.query.month, published: true, publishedAt: '2026-11-20 09:15:00', waiting: 0, people: 0,
					firstDate: null, daysLeft: null, urgent: false, archived: false, stateToken: 'a'.repeat(64), picks: []
				});
			}
			if (request.path === 'ui-preferences') return json({ siteDate, scheduleArchivedMonths: [], supportArchivedMonths: [], serviceScheduleArchivedMonths: [] });
			if (request.path === 'schedule/archive') return json({ scheduleArchivedMonths: ['2026-12'] });
			if (request.path === 'weeks' || request.path === 'support') return json({ weeks });
			if (request.path === 'schedule/months') return json({ months: ['2026-12'] });
			if (request.path === 'groups') return json({ groups: [{ id: 1, label: 'North', active: true }] });
			if (request.path === 'events') return json({ events: [] });
			if (request.path === 'participants/directory') return json({ participants: [] });
			if (request.path === 'service-schedule') {
				return json({
					month: 12, year: 2026, readOnly: false, stateToken: 'service-token', revisionCount: 0,
					kinds: { weekday_group_lead: { label: 'Weekday lead', enabled: true } }, groups: [{ id: 1, label: 'North' }], candidates: {},
					adjacentAssignments: [], assignments
				});
			}
			if (request.path.endsWith('/revisions')) return json({ assignmentCount: 0, autoFillCount: 0, stateToken: 's'.repeat(64), revisions: [] });
			return null;
		}
	});
	// The question stays open, so that its button can be read; then it is answered with Cancel.
	page.answerConfirm(null);
	await waitFor(() => page.hasButton('Archive completed month'), 'the page');
	page.button('Archive completed month').click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	const confirmLabel = page.dialog().querySelector('.clm-actions button').textContent;
	page.button('Cancel', page.dialog()).click();
	await waitFor(() => !page.dialog(), 'the question to close');
	return { page, lines: page.confirms[0].split('\n'), confirmLabel };
}

test('the meeting schedule warns while the month still has a midweek meeting to come', async (t) => {
	const cases = [
		['one meeting left', '2026-12-28', december, `December 2026 still has a meeting to come, on Thursday 31 December. ${locked}`],
		['the last one is today', '2026-12-31', december, `December 2026 still has a meeting to come, today. ${locked}`],
		['several', '2026-12-18', december, `December 2026 still has 2 meetings to come. The next is on Thursday 24 December. ${locked}`],
		['only a weekend is left, which is not in this schedule', '2027-01-01', december, null],
		['the last one is cancelled', '2026-12-28', [...december.slice(0, 2), week('3', '2026-12-31', '2027-01-03', { midweekCancelled: true })], null],
		['a week without a date', '2026-12-28', [week('3', null, null)], null],
		['the month is over', '2027-01-04', december, null]
	];
	for (const [name, siteDate, weeks, warning] of cases) {
		await t.test(name, async (st) => {
			const { lines, confirmLabel, page } = await archiveQuestion(st, 'schedule', siteDate, { weeks });
			assert.deepEqual(lines, ['Archive December 2026? You can restore it later from archived months.', ...(warning ? [warning] : [])]);
			assert.equal(confirmLabel, warning ? 'Archive anyway' : 'Archive month');
			assert.deepEqual(page.writes(), []);
		});
	}
});

test('the support roster counts the weekend meetings too, also one in the next month', async (t) => {
	const cases = [
		['both meetings of the last week', '2026-12-28', december, `December 2026 still has 2 meetings to come. The next is on Thursday 31 December. ${locked}`],
		['only the last weekend', '2027-01-01', december, `December 2026 still has a meeting to come, on Sunday 3 January. ${locked}`],
		['a cancelled weekend does not count', '2027-01-01', [week('3', '2026-12-31', '2027-01-03', { weekendCancelled: true })], null],
		['the month is over', '2027-01-04', december, null]
	];
	for (const [name, siteDate, weeks, warning] of cases) {
		await t.test(name, async (st) => {
			const { lines, confirmLabel } = await archiveQuestion(st, 'support', siteDate, { weeks });
			assert.match(lines[0], /^Archive the December 2026 support roster\?/);
			assert.deepEqual(lines.slice(1), warning ? [warning] : []);
			assert.equal(confirmLabel, warning ? 'Archive anyway' : 'Archive month');
		});
	}
});

test('the service schedule counts each date once on which somebody is down', async (t) => {
	const duty = (id, date, ownerMonth = '2026-12') => ({ id, kind: 'weekday_group_lead', date, ownerMonth, groupId: 1, groupLabel: 'North', participantId: `p-${id}`, participantName: 'Sam Example' });
	const cases = [
		['two on one date', '2026-12-28', [duty('1', '2026-12-22'), duty('2', '2026-12-30'), duty('3', '2026-12-30')],
			`December 2026 still has a service date to come, on Wednesday 30 December. ${locked}`],
		['two dates', '2026-12-28', [duty('2', '2026-12-30'), duty('1', '2026-12-29')],
			`December 2026 still has 2 service dates to come. The next is on Tuesday 29 December. ${locked}`],
		['one of the last week, in the next month', '2027-01-01', [duty('1', '2027-01-01')],
			`December 2026 still has a service date to come, today. ${locked}`],
		['one of the first week, which belongs to the month before', '2026-12-01', [duty('1', '2026-12-02', '2026-11'), duty('2', '2026-12-09')],
			`December 2026 still has a service date to come, on Wednesday 9 December. ${locked}`],
		['only of the month before', '2026-12-01', [duty('1', '2026-12-02', '2026-11')], null],
		['nobody any more', '2026-12-28', [duty('1', '2026-12-22')], null]
	];
	for (const [name, siteDate, assignments, warning] of cases) {
		await t.test(name, async (st) => {
			const { lines, confirmLabel } = await archiveQuestion(st, 'service-schedule', siteDate, { assignments });
			assert.match(lines[0], /^Archive the December 2026 service schedule\?/);
			assert.deepEqual(lines.slice(1), warning ? [warning] : []);
			assert.equal(confirmLabel, warning ? 'Archive anyway' : 'Archive month');
		});
	}
});

test('Archive anyway archives the month', async (t) => {
	const { page } = await archiveQuestion(t, 'schedule', '2026-12-28');
	page.answerConfirm(true);
	page.button('Archive completed month').click();
	await waitFor(() => page.writes().length === 1, 'the month to be archived');
	assert.deepEqual(page.writes().map(({ path, body }) => [path, body]), [['schedule/archive', { month: '2026-12', archived: true }]]);
});
