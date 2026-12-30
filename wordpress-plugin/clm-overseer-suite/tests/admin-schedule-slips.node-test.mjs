// WordPress console Meeting Schedule (assets/admin-app.js): the S-89 slips under a week.
// The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';

const person = (firstName, lastName, hasMobileApp) => ({ id: `p-${firstName}`, firstName, lastName, gender: 'F', hasMobileApp });
const part = (id, partNumber, student) => ({
	id,
	partNumber,
	section: 'ministry',
	partType: 'conversation',
	title: `Conversation ${partNumber}`,
	duration: 3,
	requiresAssistant: false,
	delegated: false,
	assignments: student ? [{ id: `a-${id}`, role: 'student', classroom: 'main', participantId: student.id, participant: student }] : []
});

// It starts on the last Monday of November and meets in December.
const week = {
	id: 'week-1', weekDate: 'NOVEMBER 30-DECEMBER 6', weekStart: '2026-11-30', meetingDate: '2026-12-03',
	month: 12, year: 2026, bibleReading: 'ISAIAH 1', cancelled: false, classroomCount: 1
};

async function openWeek(t, parts, { share, authorize = () => json({ message: 'No.' }, 500) } = {}) {
	const copied = [];
	const page = startConsole(t, {
		module: 'schedule',
		caps: { clm_manage_meeting_program: true },
		siteDate: '2026-11-10',
		answer: (request) => {
			if (request.path === 'exports/authorize') return authorize(request);
			if (request.path === 'weeks') return json({ weeks: [{ ...week, parts }] });
			if (request.path === 'weeks/week-1') return json({ ...week, parts });
			if (request.path === 'schedule/months') return json({ months: ['2026-11'] });
			if (request.path === 'groups') return json({ groups: [] });
			if (request.path === 'events') return json({ events: [] });
			if (request.path === 'ui-preferences') return json({ siteDate: '2026-11-10', scheduleArchivedMonths: [] });
			return json({ revisions: [], assignmentCount: 0, stateToken: null });
		}
	});
	const clipboard = { refuse: false, writeText: async (text) => { if (clipboard.refuse) throw new Error('blocked'); copied.push(text); } };
	Object.defineProperty(page.window.navigator, 'clipboard', { configurable: true, value: clipboard });
	if (share) Object.defineProperty(page.window.navigator, 'share', { configurable: true, value: share });
	await waitFor(() => page.hasButton('Assign people'), 'the month');
	page.button('Assign people').click();
	await waitFor(() => page.mount.querySelector('.clm-schedule-slips') !== null, 'the slips');
	const slips = page.mount.querySelector('.clm-schedule-slips');
	return { page, slips, copied, clipboard, status: () => slips.querySelector('[role="status"]').textContent };
}

test('Copy all copies the slips of assigned students, and shows the text when the clipboard is blocked', async (t) => {
	const { page, slips, copied, clipboard, status } = await openWeek(t, [
		part('one', 4, person('Amy', 'Student', true)),
		part('two', 5, person('Beth', 'Helper', false)),
		part('three', 6, null)
	]);
	const all = page.button('Copy all shown slips', slips);
	all.click();
	await waitFor(() => status() !== '', 'the result');
	assert.match(status(), /^Copied 2 slips\./);
	assert.equal(copied.length, 1);
	assert.ok(copied[0].includes('Name: Sis Amy Student') && copied[0].includes('Name: Sis Beth Helper'));
	assert.equal(copied[0].includes('________'), false, 'a part nobody has is left out');

	const box = slips.querySelector('#clm-schedule-slips-non-app');
	box.checked = true;
	box.dispatchEvent(new page.window.Event('change'));
	all.click();
	await waitFor(() => copied.length === 2, 'the second copy');
	assert.equal(copied[1].includes('Amy'), false);

	clipboard.refuse = true;
	const text = slips.querySelector('[aria-label="All shown S-89 slips"]');
	await waitFor(() => text.hidden, 'the text put away after the copy');
	all.click();
	await waitFor(() => status().includes('Automatic clipboard access was blocked'), 'what to do');
	assert.equal(text.hidden, false);
	assert.equal(page.document.activeElement, text);
	assert.ok(text.value.includes('Sis Beth Helper'));
});

test('a week without students says so instead of that everyone has the app', async (t) => {
	const { page, slips } = await openWeek(t, [part('one', 4, null)]);
	assert.equal(page.button('Copy all shown slips', slips).disabled, true);
	const box = slips.querySelector('#clm-schedule-slips-non-app');
	box.checked = true;
	box.dispatchEvent(new page.window.Event('change'));
	assert.equal(slips.querySelector('.clm-empty').textContent, 'No students are assigned in this week yet.');
});

test('a PDF is asked for in the month of the week\'s Monday', async (t) => {
	const { page, slips } = await openWeek(t, [part('one', 4, person('Amy', 'Student', true))]);
	page.button('Download PDF for Part 4: Conversation 4, Sis Amy Student', slips).click();
	await waitFor(() => page.requests.some(({ path }) => path === 'exports/authorize'), 'the request');
	const { body } = page.requests.find(({ path }) => path === 'exports/authorize');
	assert.deepEqual([body.month, body.year, body.weekId, body.partId, body.classroom], [11, 2026, 'week-1', 'one', 'main']);
});
