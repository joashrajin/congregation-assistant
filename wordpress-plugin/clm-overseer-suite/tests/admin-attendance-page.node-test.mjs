// Node-native tests of the WordPress console's Meeting attendance page (assets/admin-app.js):
// the count in person and the count online, against contracts/fixtures/mobile-attendance-entry-v1.json
// (the browser route answers the same meetings). The filename avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractFixture, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const fixture = contractFixture('mobile-attendance-entry-v1.json');

async function openPage(t, { month = () => structuredClone(fixture.elderMonth), save = () => json(fixture.elderMonth), memorial = null } = {}) {
	const page = startConsole(t, {
		module: 'records',
		siteDate: '2026-11-15',
		styles: true,
		config: { canManageCongregationRecords: true },
		answer: ({ method, path }) => {
			if (path === 'ui-preferences') return json({ siteDate: '2026-11-15' });
			if (path === 'attendance') return method === 'GET' ? json(month()) : save();
			if (path === 'attendance/memorial' && memorial) return memorial(method);
			if (path === 'attendance/service-year') return json(contractFixture('mobile-attendance-graphs-v1.json').serviceYear);
			return json({});
		}
	});
	await waitFor(() => page.hasButton('Meeting attendance (S-88)'), 'the records page');
	page.button('Meeting attendance (S-88)').click();
	await waitFor(() => page.document.querySelector('[name="a0_inPerson"]'), 'the attendance page');
	const row = (date) => {
		const index = fixture.elderMonth.meetings.findIndex((meeting) => meeting.date === date);
		const field = (name) => page.document.querySelector(`[name="a${index}_${name}"]`);
		return { index, field, tr: field('inPerson').closest('tr'), total: field('inPerson').closest('tr').querySelector('output') };
	};
	const type = (input, value) => {
		input.value = value;
		input.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	};
	const visible = (element) => page.window.getComputedStyle(element).display !== 'none';
	const submit = () => page.document.querySelector('[name="a0_inPerson"]').form
		.dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
	return { page, row, type, visible, submit };
}

test('shows both counts with their total, and says quietly which one is missing', async (t) => {
	const { page, row, type, visible } = await openPage(t);
	const both = row('2026-11-05');
	assert.equal(both.field('inPerson').value, '71');
	assert.equal(both.field('online').value, '9');
	assert.equal(both.total.textContent, '80');
	assert.equal(both.field('total'), null);

	const one = row('2026-11-12');
	assert.match(one.tr.textContent, /Online not entered yet/);
	assert.equal((page.mount.textContent.match(/not entered yet/g) || []).length, 1);
	assert.match(page.mount.textContent, /1 meeting in November 2026 has only one of the two counts, in person or online\./);

	// An old total stays in its own box until a count replaces it, and comes back.
	const old = row('2026-11-08');
	assert.equal(old.field('total').value, '96');
	assert.equal(visible(old.field('total')), true);
	assert.equal(visible(old.total), false);
	type(old.field('inPerson'), '84');
	assert.equal(visible(old.field('total')), false);
	assert.equal(visible(old.total), true);
	assert.equal(old.total.textContent, '84');
	type(old.field('inPerson'), '');
	assert.equal(visible(old.field('total')), true);
});

test('says nothing about missing counts where nobody is counted online', async (t) => {
	const { page } = await openPage(t, {
		month: () => {
			const month = structuredClone(fixture.elderMonth);
			for (const meeting of month.meetings) meeting.onlineExpected = false;
			return month;
		}
	});
	assert.doesNotMatch(page.mount.textContent, /not entered yet|only one of the two counts/);
});

test('says that In person is missing after an Online count on its own, 0 included, wherever it is', async (t) => {
	const { page, row } = await openPage(t, {
		month: () => {
			const month = structuredClone(fixture.elderMonth);
			for (const meeting of month.meetings) meeting.onlineExpected = false;
			const only = (date, online) => Object.assign(month.meetings.find((meeting) => meeting.date === date), {
				attendance: online, inPersonAttendance: null, onlineAttendance: online
			});
			only('2026-11-12', 0);
			only('2026-11-15', 12);
			return month;
		}
	});
	assert.match(row('2026-11-12').tr.textContent, /In person not entered yet/);
	assert.match(row('2026-11-15').tr.textContent, /In person not entered yet/);
	assert.doesNotMatch(page.mount.textContent, /Online not entered yet/);
	assert.match(page.mount.textContent, /2 meetings in November 2026 have only one of the two counts, in person or online\./);
});

const describedBoxes = (page) => [...page.mount.querySelectorAll('[aria-describedby="clm-attendance-total-only"]')].map((box) => box.name);

test('warns once that counts replace the one number of an older meeting, also at the two boxes of that meeting', async (t) => {
	const { page, row } = await openPage(t);
	const note = page.document.getElementById('clm-attendance-total-only');
	assert.equal(note.textContent, '1 meeting in November 2026 was entered as one number. Counts entered here replace that number, so enter both.');
	assert.ok(note.compareDocumentPosition(note.closest('form').querySelector('table')) & page.window.Node.DOCUMENT_POSITION_FOLLOWING, 'above the table');
	assert.match(page.mount.textContent, /1 meeting in November 2026 has only one of the two counts, in person or online\./);
	const { index } = row('2026-11-08');
	assert.deepEqual(describedBoxes(page), [`a${index}_inPerson`, `a${index}_online`]);
});

test('warns in one line for a month in which several meetings have one number', async (t) => {
	const { page, row } = await openPage(t, {
		month: () => {
			const month = structuredClone(fixture.elderMonth);
			for (const date of ['2026-11-01', '2026-11-05']) {
				Object.assign(month.meetings.find((meeting) => meeting.date === date), { attendance: 81, inPersonAttendance: null, onlineAttendance: null });
			}
			return month;
		}
	});
	assert.equal((page.mount.textContent.match(/entered as one number/g) || []).length, 1);
	assert.match(page.mount.textContent, /3 meetings in November 2026 were entered as one number\. Counts entered here replace that number, so enter both\./);
	assert.deepEqual(describedBoxes(page), ['2026-11-01', '2026-11-05', '2026-11-08']
		.flatMap((date) => [`a${row(date).index}_inPerson`, `a${row(date).index}_online`]));
});

test('does not warn in a month without such meetings', async (t) => {
	const { page } = await openPage(t, {
		month: () => {
			const month = structuredClone(fixture.elderMonth);
			Object.assign(month.meetings.find((meeting) => meeting.date === '2026-11-08'), { attendance: 96, inPersonAttendance: 84, onlineAttendance: 12 });
			return month;
		}
	});
	assert.doesNotMatch(page.mount.textContent, /entered as one number/);
	assert.equal(page.document.getElementById('clm-attendance-total-only'), null);
	assert.deepEqual(describedBoxes(page), []);
});

test('sends only what changed, with what the page showed', async (t) => {
	const { page, row, type, submit } = await openPage(t);
	type(row('2026-11-08').field('inPerson'), '84');
	type(row('2026-11-08').field('online'), '14');
	const skipped = row('2026-11-26');
	skipped.field('skipped').checked = true;
	skipped.field('skipReason').value = 'Power failure';
	submit();
	await waitFor(() => page.writes().length === 1, 'the save');
	// The page writes an empty reason as '' where the apps write null: the server takes both as none.
	const plain = (meeting) => ({ ...meeting, skipReason: meeting.skipReason || null, ...(meeting.expected ? { expected: plain(meeting.expected) } : {}) });
	assert.deepEqual({ ...page.writes()[0].body, meetings: page.writes()[0].body.meetings.map(plain) }, fixture.elderSave);
});

test('corrects or clears an old total', async (t) => {
	const { page, row, type, submit } = await openPage(t);
	type(row('2026-11-08').field('total'), '');
	submit();
	await waitFor(() => page.writes().length === 1, 'the save');
	const [meeting] = page.writes()[0].body.meetings;
	assert.equal(meeting.attendance, null);
	assert.equal(meeting.expected.attendance, 96);
	assert.equal(page.writes()[0].body.meetings.length, 1);
});

test('keeps what was typed when somebody else saved the meeting first', async (t) => {
	const message = 'Someone else changed the attendance of the midweek meeting of 12 November 2026 in the meantime. Refresh to see what is saved now.';
	const { page, row, type, submit } = await openPage(t, { save: () => restError('clm_attendance_changed', message, 409) });
	type(row('2026-11-12').field('online'), '7');
	submit();
	await waitFor(() => page.document.body.textContent.includes(message), 'the refusal');
	assert.equal(row('2026-11-12').field('online').value, '7');
	assert.equal(row('2026-11-12').total.textContent, '75');
});

test('does not take a count and a skip together', async (t) => {
	const { page, row, submit } = await openPage(t);
	row('2026-11-08').field('skipped').checked = true;
	submit();
	await waitFor(() => /cannot be both skipped and counted\./.test(page.document.body.textContent), 'the notice');
	assert.equal(page.document.activeElement, row('2026-11-08').field('total'));
	assert.equal(page.writes().length, 0);
});

test('changing Month, Year, or Service year restores keyboard focus to the changed control', async (t) => {
	const { page } = await openPage(t);

	const initialMonth = page.document.querySelector('[name="attendanceMonth"]');
	assert.equal(initialMonth.dataset.clmRefocus, 'attendance-month');
	initialMonth.focus();
	page.set(initialMonth, '10');
	await waitFor(() => page.document.querySelector('[name="attendanceMonth"]') !== initialMonth && page.document.querySelector('[name="attendanceMonth"]')?.value === '10', 'month redraw');
	assert.equal(page.document.activeElement, page.document.querySelector('[name="attendanceMonth"]'));

	const initialYear = page.document.querySelector('[name="attendanceYear"]');
	assert.equal(initialYear.dataset.clmRefocus, 'attendance-year');
	initialYear.focus();
	page.set(initialYear, '2025');
	await waitFor(() => page.document.querySelector('[name="attendanceYear"]') !== initialYear && page.document.querySelector('[name="attendanceYear"]')?.value === '2025', 'year redraw');
	assert.equal(page.document.activeElement, page.document.querySelector('[name="attendanceYear"]'));

	const initialServiceYear = page.document.querySelector('[name="attendanceServiceYear"]');
	assert.equal(initialServiceYear.dataset.clmRefocus, 'attendance-service-year');
	const previousServiceYear = initialServiceYear.options[1].value;
	initialServiceYear.focus();
	page.set(initialServiceYear, previousServiceYear);
	await waitFor(() => page.document.querySelector('[name="attendanceServiceYear"]') !== initialServiceYear && page.document.querySelector('[name="attendanceServiceYear"]')?.value === previousServiceYear, 'service year redraw');
	assert.equal(page.document.activeElement, page.document.querySelector('[name="attendanceServiceYear"]'));
});

test('saving attendance restores focus to Save attendance without dropping to document.body', async (t) => {
	const { page, row, type } = await openPage(t);
	type(row('2026-11-08').field('inPerson'), '84');
	type(row('2026-11-08').field('online'), '14');
	const initialSave = page.button('Save attendance');
	assert.equal(initialSave.dataset.clmRefocus, 'attendance-save');
	initialSave.focus();
	initialSave.click();
	await waitFor(() => page.writes().length === 1 && page.hasButton('Save attendance') && page.button('Save attendance') !== initialSave, 'the save redraw');
	assert.equal(page.document.activeElement, page.button('Save attendance'));
	assert.notEqual(page.document.activeElement, page.document.body);
});

test('async attendance redraw does not steal focus when user moves focus outside the container', async (t) => {
	let releaseReload;
	let attendanceGets = 0;
	const page = startConsole(t, {
		module: 'records',
		siteDate: '2026-11-15',
		styles: true,
		config: { canManageCongregationRecords: true },
		answer: async ({ method, path }) => {
			if (path === 'ui-preferences') return json({ siteDate: '2026-11-15' });
			if (path === 'attendance' && method === 'GET') {
				attendanceGets += 1;
				if (attendanceGets === 2) {
					await new Promise((resolve) => {
						releaseReload = resolve;
					});
				}
				return json(structuredClone(fixture.elderMonth));
			}
			if (path === 'attendance/service-year') return json(contractFixture('mobile-attendance-graphs-v1.json').serviceYear);
			return json({});
		}
	});
	await waitFor(() => page.hasButton('Meeting attendance (S-88)'), 'the records page');
	page.button('Meeting attendance (S-88)').click();
	await waitFor(() => page.document.querySelector('[name="attendanceMonth"]'), 'the attendance page');

	const outside = page.document.createElement('button');
	outside.type = 'button';
	outside.textContent = 'External navigation';
	page.document.body.prepend(outside);

	const monthSelect = page.document.querySelector('[name="attendanceMonth"]');
	monthSelect.focus();
	page.set(monthSelect, '10');
	await waitFor(() => typeof releaseReload === 'function', 'the async reload to start');
	outside.focus();
	assert.equal(page.document.activeElement, outside);
	releaseReload();
	await waitFor(() => page.document.querySelector('[name="attendanceMonth"]')?.value === '10', 'the rebuilt attendance view');
	assert.equal(page.document.activeElement, outside);
});


test('the Memorial has its own figures, with earlier years beside them and never more partakers than people', async (t) => {
	const memorial = contractFixture('mobile-memorial-attendance-v1.json');
	const answers = { GET: () => json({ ...memorial.elder, canWritePartakers: true }), PUT: () => restError('attendance_changed', 'Someone else changed the Memorial attendance in the meantime.', 409) };
	const { page, type } = await openPage(t, { memorial: (method) => answers[method]() });
	// Nothing is asked for it until it is opened.
	assert.equal(page.requests.some((request) => request.path === 'attendance/memorial'), false);
	assert.deepEqual([...page.document.querySelectorAll('[name="memorialYear"] option')].slice(0, 2).map((option) => option.value), ['2026', '2025']);
	page.button('Open Memorial attendance for the chosen year').click();
	const field = (name) => page.document.querySelector(`[role="dialog"] [name="${name}"]`);
	await waitFor(() => field('partakers'), 'the Memorial dialog');
	const dialog = page.document.querySelector('[role="dialog"]');
	assert.equal(field('inPersonAttendance').value, '131');
	assert.equal(field('date'), null, 'the event has the date');
	assert.match(dialog.textContent, /Previous years/);
	assert.match(dialog.textContent, /149/);

	const submit = () => field('partakers').form.dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
	const saves = () => page.requests.filter((request) => request.path === 'attendance/memorial' && request.method === 'PUT');
	type(field('onlineAttendance'), '17');
	assert.equal(dialog.querySelector('output').textContent, '148');
	// "Total" is a field like the three beside it, so it stands on their line.
	assert.equal(dialog.querySelector('output').parentElement.className, 'clm-field');
	assert.equal(dialog.querySelector('output').previousElementSibling.textContent, 'Total');
	type(field('partakers'), '149');
	submit();
	await waitFor(() => /more partakers than people/.test(dialog.textContent), 'the refusal');
	assert.equal(saves().length, 0);
	type(field('partakers'), '2');
	submit();
	await waitFor(() => /Someone else changed/.test(page.document.body.textContent), 'the server refusal');
	assert.deepEqual(saves()[0].body, { ...memorial.partakersSave, year: 2026 });
	// A refused save keeps what was typed; the next one closes the dialog.
	assert.equal(field('partakers').value, '2');
	answers.PUT = () => json(memorial.elder);
	submit();
	await waitFor(() => !page.document.querySelector('[role="dialog"]'), 'the dialog to close');
});

test('an account that does not enter the partakers reads the number, and still saves the attendance', async (t) => {
	const memorial = contractFixture('mobile-memorial-attendance-v1.json');
	const { page, type } = await openPage(t, { memorial: () => json({ ...memorial.elder, partakers: 2 }) });
	page.button('Open Memorial attendance for the chosen year').click();
	const field = (name) => page.document.querySelector(`[role="dialog"] [name="${name}"]`);
	await waitFor(() => field('onlineAttendance'), 'the Memorial dialog');
	const dialog = page.document.querySelector('[role="dialog"]');
	assert.equal(field('partakers'), null);
	assert.match(dialog.textContent, /Partakers2/);
	assert.match(dialog.textContent, /Only the Coordinator or Secretary can enter the number of partakers\./);
	type(field('onlineAttendance'), '17');
	field('onlineAttendance').form.dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => !page.document.querySelector('[role="dialog"]'), 'the dialog to close');
	const { body } = page.requests.find((request) => request.path === 'attendance/memorial' && request.method === 'PUT');
	assert.deepEqual([body.onlineAttendance, body.partakers, body.expected.partakers], [17, 2, 2]);
});

test('a Memorial date without a count is not sent, and counts that were there can be cleared', async (t) => {
	const memorial = contractFixture('mobile-memorial-attendance-v1.json');
	let shown = memorial.withoutDate;
	let saved = null;
	const { page, type } = await openPage(t, { memorial: (method) => json(method === 'PUT' && saved ? saved : shown) });
	const field = (name) => page.document.querySelector(`[role="dialog"] [name="${name}"]`);
	const submit = () => field('partakers').form.dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
	const saves = () => page.requests.filter((request) => request.path === 'attendance/memorial' && request.method === 'PUT');
	const open = async () => {
		page.button('Open Memorial attendance for the chosen year').click();
		await waitFor(() => field('partakers'), 'the Memorial dialog');
	};
	await open();
	type(field('date'), '2026-04-02');
	submit();
	await waitFor(() => /Enter at least one count\./.test(page.document.body.textContent), 'the refusal');
	assert.equal(saves().length, 0);
	// Counts make it one to save.
	type(field('inPersonAttendance'), '120');
	submit();
	await waitFor(() => !page.document.querySelector('[role="dialog"]'), 'the dialog to close');
	assert.equal(saves().length, 1);
	await waitFor(() => /Memorial attendance for 2026 saved\./.test(page.document.body.textContent), 'the notice');

	shown = { ...memorial.elder, canWritePartakers: true };
	saved = { ...memorial.elder, inPersonAttendance: null, attendance: null };
	await open();
	const memorialDialog = () => page.document.querySelectorAll('[role="dialog"]')[0];
	const confirmDialog = () => page.document.querySelectorAll('[role="dialog"]')[1];
	const submitButton = () => memorialDialog().querySelector('.clm-actions button');
	const clearWarning = () => memorialDialog().querySelector('.clm-memorial-clear-warning');
	assert.equal(clearWarning().hidden, true);
	assert.equal(submitButton().textContent, 'Save');
	assert.equal(submitButton().classList.contains('clm-button-danger'), false);

	type(field('inPersonAttendance'), '');
	assert.equal(clearWarning().hidden, false);
	assert.match(clearWarning().textContent, /All counts are empty\. Clearing removes the saved Memorial 2026 record\./);
	assert.equal(submitButton().textContent, 'Clear record');
	assert.equal(submitButton().classList.contains('clm-button-danger'), true);

	// Cancelling the confirmation keeps the Memorial dialog open and sends no PUT.
	page.answerConfirm(null);
	submit();
	await waitFor(() => confirmDialog(), 'the clear confirmation dialog');
	assert.match(confirmDialog().textContent, /Clear Memorial 2026 record\?/);
	assert.doesNotMatch(memorialDialog().textContent, /Working…|after it has been sent/, 'nothing has been sent while it asks');
	page.button('Keep record').click();
	await waitFor(() => !confirmDialog() && !submitButton().disabled, 'the confirmation dialog to close and submit button to re-enable');
	assert.ok(memorialDialog(), 'the Memorial dialog stays open');
	assert.equal(saves().length, 1);
	assert.equal(submitButton().textContent, 'Clear record');
	assert.equal(submitButton().classList.contains('clm-button-danger'), true);

	// Re-entering a count hides the warning and restores the Save button.
	type(field('inPersonAttendance'), '131');
	assert.equal(clearWarning().hidden, true);
	assert.equal(submitButton().textContent, 'Save');
	assert.equal(submitButton().classList.contains('clm-button-danger'), false);

	// Clearing again and confirming sends the PUT and announces the cleared record.
	type(field('inPersonAttendance'), '');
	submit();
	await waitFor(() => confirmDialog(), 'the clear confirmation dialog again');
	confirmDialog().querySelector('.clm-actions .clm-button-danger').click();
	await waitFor(() => !page.document.querySelector('[role="dialog"]'), 'the dialog to close');
	assert.equal(saves()[1].body.inPersonAttendance, null);
	assert.equal(saves()[1].body.expected.inPersonAttendance, 131);
	await waitFor(() => /Memorial attendance for 2026 cleared\./.test(page.document.body.textContent), 'the notice');
});

test('a non-Coordinator elder with saved partakers sees no clear warning when emptying attendance counts', async (t) => {
	const memorial = contractFixture('mobile-memorial-attendance-v1.json');
	const { page, type } = await openPage(t, { memorial: () => json({ ...memorial.elder, partakers: 2 }) });
	page.button('Open Memorial attendance for the chosen year').click();
	const field = (name) => page.document.querySelector(`[role="dialog"] [name="${name}"]`);
	await waitFor(() => field('inPersonAttendance'), 'the Memorial dialog');
	const dialog = page.document.querySelector('[role="dialog"]');
	const submitButton = dialog.querySelector('.clm-actions button');
	const clearWarning = dialog.querySelector('.clm-memorial-clear-warning');
	type(field('inPersonAttendance'), '');
	assert.equal(clearWarning.hidden, true);
	assert.equal(submitButton.textContent, 'Save');
	assert.equal(submitButton.classList.contains('clm-button-danger'), false);
});
