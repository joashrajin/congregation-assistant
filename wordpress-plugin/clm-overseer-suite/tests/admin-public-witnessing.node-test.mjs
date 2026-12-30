// Node-native tests of the WordPress console's Public Witnessing page
// (assets/admin-app.js) against tests/fixtures/public-witnessing-page.json,
// which PublicWitnessingTest.php compares with the server's own answers.
// The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { json, restError, startConsole, waitFor } from './admin-console-harness.mjs';
import { assertButtonsLabelInName } from './support/label-in-name-guard.mjs';

const fixture = JSON.parse(readFileSync(new URL('./fixtures/public-witnessing-page.json', import.meta.url), 'utf8'));
const weekly = fixture.bundle.weeklyShifts[0];
const oneOff = fixture.bundle.dates.find((row) => !row.weekly);
const station = fixture.bundle.locations.find((row) => row.name === 'Station Square');
const day = (value) => {
	const [year, month, date] = value.split('-').map(Number);
	return new Date(Date.UTC(year, month - 1, date)).toLocaleDateString('en-ZA', { weekday: 'long', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
};
const first = `Station Square, ${day('2030-04-10')}, 09:30–11:00`;
const second = `Market Hall, ${day('2030-04-12')}, 14:00–16:00`;
const everyWednesday = 'Station Square, every Wednesday, 09:30–11:00';

async function openPage(t, { bundle = fixture.bundle, write = () => json({ saved: true }), styles = false } = {}) {
	const page = startConsole(t, {
		module: 'public-witnessing',
		caps: { clm_manage_service_schedule: true },
		siteDate: fixture.bundle.today,
		styles,
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'public-witnessing') return json(bundle);
			return request.method === 'GET' ? null : write(request);
		}
	});
	await waitFor(() => page.mount.textContent.includes('Weekly shifts'), 'the public witnessing page');
	return page;
}

const asks = (token, line) => (request) => json(request.body.questionToken === token ? { saved: true } : { saved: false, question: { token, lines: [line] } });
const sent = (page) => page.writes().map((request) => [request.method, request.path, request.body]);
const submit = (page) => page.dialog().querySelector('form').requestSubmit();

test('opens with the next four weeks, the weekly shifts and the locations', async (t) => {
	const page = await openPage(t);

	assert.deepEqual(page.requests.map((request) => [request.method, request.path, request.query]), [
		['GET', 'public-witnessing', { from: '2030-04-08', to: '2030-05-06' }]
	]);
	const text = page.mount.textContent;
	for (const words of ['1 of 2 booked', 'Hannah Mercer', 'Away', '1 of 1 booked', 'Daniel Osei', 'Only North', 'Cancelled', 'Every Wednesday', 'Old Library', 'Archived', 'The key is at the kiosk.', 'plan Cart Witnessing under Meetings']) {
		assert.ok(text.includes(words), words);
	}
	assert.doesNotMatch(text, /p-hannah|123e4567|encrypted|2030-04/);
	assert.ok(page.hasButton(`Book someone: ${first}`));
	assert.ok(!page.hasButton(`Book someone: ${second}`), 'It is full.');
	assert.ok(page.hasButton(`Edit: ${second}`), 'A one-off has no weekly row to edit it from.');
	assert.ok(!page.hasButton(`Edit: ${first}`));
	assert.ok(page.hasButton(`Edit weekly shift: ${first}`), 'A weekly row can open its parent weekly shift.');
	assert.equal(page.document.querySelector('[role="tablist"]').querySelectorAll('[role="tab"]').length, 4);
	assert.equal(page.document.querySelector('#clm-witnessing-tab-shifts').getAttribute('aria-selected'), 'true');
	assert.equal(page.document.querySelector('#clm-witnessing-panel-shifts').hidden, false);
	assert.equal(page.document.querySelector('#clm-witnessing-panel-weekly').hidden, true);
	assert.equal(page.document.querySelector('#clm-witnessing-panel-locations').hidden, true);
	assert.equal(page.document.querySelector('#clm-witnessing-panel-approved').hidden, true);
	assertButtonsLabelInName(page.mount);
});

test('explains itself when there is nothing yet', async (t) => {
	const page = await openPage(t, { bundle: { ...fixture.bundle, locations: [], weeklyShifts: [], dates: [], people: [] } });
	assert.match(page.mount.textContent, /Add a location first/);
	assert.ok(!page.hasButton('Add shift'));
	page.button('Add location').click();
	page.set(page.dialog().querySelector('[name="name"]'), ' Harbour ');
	page.set(page.dialog().querySelector('[name="notes"]'), 'Park behind it');
	assert.match(page.dialog().textContent, /approved publishers can see this/);
	submit(page);
	await waitFor(() => page.mount.ownerDocument.body.textContent.includes('The location is added.'), 'the notice');
	assert.deepEqual(sent(page), [['POST', 'public-witnessing/locations', { name: 'Harbour', address: '', notes: 'Park behind it' }]]);
});

test('adds a weekly shift and a one-off for a group', async (t) => {
	const page = await openPage(t);
	page.button('Add shift').click();
	let form = page.dialog();
	page.set(form.querySelector('[name="weekday"]'), '3');
	page.set(form.querySelector('[name="startTime"]'), '10:00');
	page.set(form.querySelector('[name="endTime"]'), '09:00');
	submit(page);
	await waitFor(() => form.textContent.includes('The end time must be after the start time.'), 'the refusal');
	page.set(form.querySelector('[name="endTime"]'), '12:00');
	submit(page);
	await waitFor(() => page.writes().length === 1 && !page.dialog(), 'the weekly shift');
	page.button('Add shift').click();
	form = page.dialog();
	page.set(form.querySelector('[name="recurrence"]'), 'one_off');
	assert.equal(form.querySelector('[name="weekday"]').closest('label').hidden, true);
	page.set(form.querySelector('[name="locationId"]'), station.id);
	page.set(form.querySelector('[name="date"]'), '2030-04-20');
	page.set(form.querySelector('[name="startTime"]'), '10:00');
	page.set(form.querySelector('[name="endTime"]'), '12:00');
	page.set(form.querySelector('[name="capacity"]'), '4');
	page.set(form.querySelector('[name="groupId"]'), '2');
	submit(page);
	await waitFor(() => page.writes().length === 2 && !page.dialog(), 'the one-off');
	const market = fixture.bundle.locations.find((row) => row.name === 'Market Hall').id;
	assert.deepEqual(sent(page), [
		['POST', 'public-witnessing/shifts', { locationId: market, recurrence: 'weekly', startTime: '10:00', endTime: '12:00', capacity: 2, groupId: null, notes: null, weekday: 3 }],
		['POST', 'public-witnessing/shifts', { locationId: station.id, recurrence: 'one_off', startTime: '10:00', endTime: '12:00', capacity: 4, groupId: 2, notes: null, date: '2030-04-20' }]
	]);
});

test('a new time shows the server’s question and is sent again with its token', async (t) => {
	const { token, lines } = fixture.question.question;
	const page = await openPage(t, { write: asks(token, lines[0]) });
	page.button(`Edit: ${everyWednesday}`).click();
	assert.match(page.dialog().textContent, /end this shift and add a new shift/);
	page.set(page.dialog().querySelector('[name="startTime"]'), '10:00');
	submit(page);
	await waitFor(() => page.document.body.textContent.includes('The shift is changed.'), 'the notice');
	assert.deepEqual(page.confirms, lines);
	assert.deepEqual(sent(page), [
		['PATCH', `public-witnessing/shifts/${weekly.id}`, { rowVersion: 1, startTime: '10:00' }],
		['PATCH', `public-witnessing/shifts/${weekly.id}`, { rowVersion: 1, startTime: '10:00', questionToken: token }]
	]);
});

test('going back from the question keeps what was typed and changes nothing', async (t) => {
	const page = await openPage(t, { write: asks('t', 'One person is booked.') });
	page.answerConfirm(false);
	page.button(`Edit: ${everyWednesday}`).click();
	const form = page.dialog();
	page.set(form.querySelector('[name="startTime"]'), '10:00');
	submit(page);
	await waitFor(() => form.textContent.includes('Nothing was changed.'), 'the answer in the dialog');
	assert.equal(form.querySelector('[name="startTime"]').value, '10:00');
	assert.equal(page.writes().length, 1);
});

test('ending, cancelling and archiving show who is booked before anything ends', async (t) => {
	const page = await openPage(t, { write: asks('t', '1 person is booked. The booking will end, and they will be told.') });
	for (const [button, method, path, body, notice] of [
		[`End: ${everyWednesday}`, 'PATCH', `shifts/${weekly.id}`, { rowVersion: 1, ended: true }, 'The weekly shift is ended.'],
		[`Cancel this date: ${first}`, 'POST', `shifts/${weekly.id}/dates`, { date: '2030-04-10', cancelled: true, rowVersion: 1 }, `The shift on ${day('2030-04-10')} is cancelled.`],
		[`Cancel this date: ${second}`, 'POST', `shifts/${oneOff.id}/dates`, { date: '2030-04-12', cancelled: true, rowVersion: 1 }, `The shift on ${day('2030-04-12')} is cancelled.`],
		['Archive: Station Square', 'PATCH', `locations/${station.id}`, { rowVersion: 1, active: false }, 'Station Square is archived.']
	]) {
		const before = page.writes().length;
		page.answerConfirm(false);
		page.button(button).click();
		await waitFor(() => page.confirms.length % 2 === 1 && !page.dialog() && !page.button(button).disabled, 'the question answered with no');
		assert.equal(page.writes().length, before + 1);
		assert.doesNotMatch(page.document.body.textContent, /Nothing was changed/);
		page.answerConfirm(true);
		page.button(button).click();
		await waitFor(() => page.document.body.textContent.includes(notice), notice);
		assert.match(page.confirms.at(-1), /will be told/);
		assert.deepEqual(sent(page).at(-1), [method, `public-witnessing/${path}`, { ...body, questionToken: 't' }]);
	}
});

test('books and removes people, and shows why the server refused', async (t) => {
	let refuse = true;
	const page = await openPage(t, {
		write: () => refuse ? restError('clm_participant_away', 'Daniel Osei is away on Wed 10 Apr 2030.', 409) : json({ saved: true })
	});
	page.button(`Book someone: ${first}`).click();
	const form = page.dialog();
	assert.deepEqual([...form.querySelectorAll('[name="participantId"] option')].map((option) => option.textContent), ['Choose a publisher', 'Miriam Khoury — South', 'Daniel Osei — North'], 'Hannah is on it already.');
	page.set(form.querySelector('[name="participantId"]'), 'p-daniel');
	submit(page);
	await waitFor(() => form.textContent.includes('Daniel Osei is away'), 'the refusal in the dialog');
	refuse = false;
	submit(page);
	await waitFor(() => page.document.body.textContent.includes('Daniel Osei is booked.'), 'the notice');
	page.button(`Remove Hannah Mercer: ${first}`).click();
	await waitFor(() => page.document.body.textContent.includes('Hannah Mercer is removed.'), 'the removal');
	assert.match(page.confirms.at(-1), /They will be told/);
	assert.deepEqual(sent(page).slice(1), [
		['POST', `public-witnessing/shifts/${weekly.id}/people`, { date: '2030-04-10', participantId: 'p-daniel' }],
		['POST', `public-witnessing/shifts/${weekly.id}/people/remove`, { date: '2030-04-10', participantId: 'p-hannah' }]
	]);
});

test('a shift for one group offers only that group', async (t) => {
	const bundle = structuredClone(fixture.bundle);
	const row = bundle.dates.find((entry) => !entry.weekly);
	Object.assign(row, { people: [], freePlaces: 1, cartMeeting: 'Fri 12 Apr 2030, 14:30 (Market gate)' });
	const page = await openPage(t, { bundle });
	assert.match(page.mount.textContent, /North also has Cart Witnessing on Fri 12 Apr 2030, 14:30 \(Market gate\)\./);
	page.button(`Book someone: ${second}`).click();
	assert.deepEqual([...page.dialog().querySelectorAll('[name="participantId"] option')].map((option) => option.textContent), ['Choose a publisher', 'Hannah Mercer — North', 'Daniel Osei — North']);
});

test('dates that started show who was there without any button, and the filter hides full ones', async (t) => {
	const bundle = structuredClone(fixture.bundle);
	bundle.dates[0].started = true;
	const page = await openPage(t, { bundle });
	assert.ok(!page.hasButton(`Remove Hannah Mercer: ${first}`) && !page.hasButton(`Cancel this date: ${first}`));
	const box = page.document.querySelector('[name="witnessingOnlyFree"]');
	box.checked = true;
	box.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	assert.ok(!page.hasButton(`Cancel this date: ${second}`));
	assert.equal(page.mount.querySelectorAll('table')[0].querySelectorAll('tbody tr').length, 2);
	page.set(page.document.querySelector('[name="witnessingView"]'), 'past');
	await waitFor(() => page.requests.length === 2 && page.mount.textContent.includes('Weekly shifts'), 'the past weeks');
	assert.deepEqual(page.requests[1].query, { from: '2030-03-11', to: '2030-04-07' });
});

test('approves a publisher, and takes an approval back after the server’s question', async (t) => {
	const page = await openPage(t, { write: (request) => (request.body.approved ? json({ saved: true }) : asks('t', 'They are booked on 1 coming shift. The booking will end, and they will be told.')(request)) });
	assert.match(page.mount.textContent, /Approved publishers/);
	page.button('Approve someone').click();
	const choices = [...page.dialog().querySelector('[name="participantId"]').options].map((option) => option.textContent);
	assert.deepEqual(choices, ['Choose a publisher', 'Oscar Lind — South', 'Luke Pending — North'], 'only those not approved yet, each with the group');
	page.set(page.dialog().querySelector('[name="participantId"]'), 'p-luke');
	submit(page);
	await waitFor(() => page.document.body.textContent.includes('Luke Pending is approved.'), 'the approval');

	page.answerConfirm(false);
	page.button('Remove approval: Hannah Mercer').click();
	await waitFor(() => page.confirms.length === 1 && !page.button('Remove approval: Hannah Mercer').disabled, 'the question answered with no');
	page.answerConfirm(true);
	page.button('Remove approval: Hannah Mercer').click();
	await waitFor(() => page.document.body.textContent.includes('Hannah Mercer is no longer approved.'), 'the removal');
	assert.match(page.confirms.at(-1), /booked on 1 coming shift/);
	assert.deepEqual(sent(page), [
		['PUT', 'public-witnessing/people/p-luke', { approved: true }],
		['PUT', 'public-witnessing/people/p-hannah', { approved: false }],
		['PUT', 'public-witnessing/people/p-hannah', { approved: false }],
		['PUT', 'public-witnessing/people/p-hannah', { approved: false, questionToken: 't' }]
	]);
});

test('a change made elsewhere draws the page again', async (t) => {
	const page = await openPage(t, { write: () => restError('clm_stale_row', 'Changed meanwhile.', 409) });
	page.button('Edit: Station Square').click();
	page.set(page.dialog().querySelector('[name="address"]'), '2 Rail Road');
	submit(page);
	await waitFor(() => page.requests.filter((request) => request.method === 'GET').length === 2 && !page.dialog(), 'the page drawn again');
	assert.deepEqual(sent(page), [['PATCH', `public-witnessing/locations/${station.id}`, { rowVersion: 1, address: '2 Rail Road' }]]);
});

test('changing Show reloads shifts and restores keyboard focus to the rebuilt Show select', async (t) => {
	const page = await openPage(t);
	const initialSelect = page.document.querySelector('[name="witnessingView"]');
	assert.equal(initialSelect.dataset.clmRefocus, 'public-witnessing-view');
	initialSelect.focus();
	assert.equal(page.document.activeElement, initialSelect);

	page.set(initialSelect, 'past');
	await waitFor(() => page.requests.length === 2 && page.document.querySelector('[name="witnessingView"]') !== initialSelect && page.mount.textContent.includes('Weekly shifts'), 'the past weeks');
	const rebuiltSelect = page.document.querySelector('[name="witnessingView"]');
	assert.equal(rebuiltSelect.value, 'past');
	assert.equal(page.document.activeElement, rebuiltSelect);
});

test('changing Show does not steal focus back when focus moves outside during async reload', async (t) => {
	let releaseReload;
	let getCount = 0;
	const page = startConsole(t, {
		module: 'public-witnessing',
		caps: { clm_manage_service_schedule: true },
		siteDate: fixture.bundle.today,
		answer: async (request) => {
			if (request.method === 'GET' && request.path === 'public-witnessing') {
				getCount += 1;
				if (getCount === 2) {
					await new Promise((resolve) => {
						releaseReload = resolve;
					});
				}
				return json(fixture.bundle);
			}
			return null;
		}
	});
	await waitFor(() => page.mount.textContent.includes('Weekly shifts'), 'the public witnessing page');

	const outside = page.document.createElement('button');
	outside.type = 'button';
	outside.textContent = 'External navigation';
	page.document.body.prepend(outside);

	const initialSelect = page.document.querySelector('[name="witnessingView"]');
	initialSelect.focus();
	page.set(initialSelect, 'past');
	await waitFor(() => typeof releaseReload === 'function', 'the async reload to start');
	outside.focus();
	assert.equal(page.document.activeElement, outside);
	releaseReload();
	await waitFor(() => page.document.querySelector('[name="witnessingView"]')?.value === 'past', 'the rebuilt view');
	assert.equal(page.document.activeElement, outside);
});

test('tab bar supports click and keyboard navigation and preserves active tab after mutations', async (t) => {
	const page = await openPage(t);
	const shiftsTab = page.document.querySelector('#clm-witnessing-tab-shifts');
	const weeklyTab = page.document.querySelector('#clm-witnessing-tab-weekly');
	const locationsTab = page.document.querySelector('#clm-witnessing-tab-locations');
	const approvedTab = page.document.querySelector('#clm-witnessing-tab-approved');

	assert.equal(weeklyTab.textContent, 'Weekly shifts (1)');
	assert.equal(locationsTab.textContent, 'Locations (3)');
	assert.equal(approvedTab.textContent, 'Approved publishers (3)');

	const press = (target, key) => target.dispatchEvent(new page.window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
	shiftsTab.focus();
	press(shiftsTab, 'ArrowRight');
	assert.equal(weeklyTab.getAttribute('aria-selected'), 'true');
	assert.equal(page.document.activeElement, weeklyTab);
	assert.equal(page.document.querySelector('#clm-witnessing-panel-weekly').hidden, false);
	assert.equal(page.document.querySelector('#clm-witnessing-panel-shifts').hidden, true);

	press(weeklyTab, 'End');
	assert.equal(approvedTab.getAttribute('aria-selected'), 'true');
	assert.equal(page.document.activeElement, approvedTab);

	press(approvedTab, 'ArrowLeft');
	assert.equal(locationsTab.getAttribute('aria-selected'), 'true');
	assert.equal(page.document.activeElement, locationsTab);

	press(locationsTab, 'Home');
	assert.equal(shiftsTab.getAttribute('aria-selected'), 'true');
	assert.equal(page.document.activeElement, shiftsTab);

	locationsTab.click();
	assert.equal(page.document.querySelector('#clm-witnessing-panel-locations').hidden, false);
	page.button('Edit: Station Square').click();
	page.set(page.dialog().querySelector('[name="address"]'), '3 Rail Road');
	submit(page);
	await waitFor(() => page.document.body.textContent.includes('The location is changed.'), 'the location update');
	assert.equal(page.document.querySelector('#clm-witnessing-tab-locations').getAttribute('aria-selected'), 'true');
	assert.equal(page.document.querySelector('#clm-witnessing-panel-locations').hidden, false);
	assert.equal(page.document.querySelector('#clm-witnessing-panel-shifts').hidden, true);
});

test('filters shifts by location, group, weekday and free places, clears filters, and persists across refreshes', async (t) => {
	const page = await openPage(t);
	const rows = () => page.document.querySelectorAll('#clm-witnessing-panel-shifts tbody tr').length;
	const countText = () => page.document.querySelector('.clm-witnessing-filter-count').textContent;
	const clearBtn = () => page.document.querySelector('.clm-witnessing-clear-filters');

	assert.equal(rows(), 5);
	assert.equal(countText(), 'Showing 5 of 5 shifts');
	assert.equal(clearBtn().disabled, true);

	page.set(page.document.querySelector('[name="witnessingLocation"]'), station.id);
	assert.equal(rows(), 4);
	assert.equal(countText(), 'Showing 4 of 5 shifts');
	assert.equal(clearBtn().disabled, false);

	const box = page.document.querySelector('[name="witnessingOnlyFree"]');
	box.checked = true;
	box.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	assert.equal(rows(), 3);
	assert.equal(countText(), 'Showing 3 of 5 shifts');

	page.set(page.document.querySelector('[name="witnessingWeekday"]'), '5');
	assert.equal(rows(), 0, 'No shift rows when no shift matches.');
	assert.equal(countText(), 'Showing 0 of 5 shifts');
	assert.match(page.document.querySelector('#clm-witnessing-panel-shifts').textContent, /No shifts match the current filters\./);

	clearBtn().click();
	assert.equal(rows(), 5);
	assert.equal(countText(), 'Showing 5 of 5 shifts');
	assert.equal(clearBtn().disabled, true);

	page.set(page.document.querySelector('[name="witnessingGroup"]'), '1');
	assert.equal(rows(), 1);
	assert.equal(countText(), 'Showing 1 of 5 shifts');

	clearBtn().click();
	page.set(page.document.querySelector('[name="witnessingLocation"]'), station.id);
	page.set(page.document.querySelector('[name="witnessingWeekday"]'), '3');
	assert.equal(countText(), 'Showing 4 of 5 shifts');

	// Booking refreshes the page and preserves the active client-side filters.
	page.button(`Book someone: ${first}`).click();
	page.set(page.dialog().querySelector('[name="participantId"]'), 'p-daniel');
	submit(page);
	await waitFor(() => page.document.body.textContent.includes('Daniel Osei is booked.'), 'booking refresh');
	assert.equal(page.document.querySelector('[name="witnessingLocation"]').value, station.id);
	assert.equal(page.document.querySelector('[name="witnessingWeekday"]').value, '3');
	assert.equal(countText(), 'Showing 4 of 5 shifts');
});

test('Edit weekly shift on a Shifts row opens the parent weekly template', async (t) => {
	const page = await openPage(t);
	page.button(`Edit weekly shift: ${first}`).click();
	const form = page.dialog();
	assert.match(form.textContent, /every Wednesday/);
	assert.match(form.textContent, /end this shift and add a new shift/);
	page.set(form.querySelector('[name="capacity"]'), '3');
	submit(page);
	await waitFor(() => page.document.body.textContent.includes('The shift is changed.'), 'the weekly edit');
	assert.deepEqual(sent(page), [['PATCH', `public-witnessing/shifts/${weekly.id}`, { rowVersion: 1, capacity: 3 }]]);
});

test('Book someone groups available and unavailable publishers with exact conflict reasons and inline warning', async (t) => {
	const bundle = structuredClone(fixture.bundle);
	// Add a same-day overlapping shift at Market Hall where Daniel is already booked,
	// and mark Miriam as away on 2030-04-10, plus add an approved publisher leaving before 2030-04-10.
	bundle.dates.push({
		...bundle.dates[1],
		id: '123e4567-e89b-42d3-a456-426614174099',
		date: '2030-04-10',
		startTime: '10:00',
		endTime: '12:00',
		groupId: null,
		groupName: null,
		people: [{ participantId: 'p-daniel', name: 'Daniel Osei', away: false }]
	});
	bundle.people.find((person) => person.participantId === 'p-miriam').awayDates = ['2030-04-10'];
	bundle.people.push(
		{ participantId: 'p-claire', name: 'Claire Bennett', groupId: 2, awayDates: [] },
		{ participantId: 'p-sam', name: 'Sam Turner', groupId: 1, awayDates: [], leaveDate: '2030-04-09' }
	);
	const page = await openPage(t, { bundle });
	page.button(`Book someone: ${first}`).click();
	const form = page.dialog();
	const selectEl = form.querySelector('[name="participantId"]');
	const groups = [...selectEl.querySelectorAll('optgroup')];
	assert.deepEqual(groups.map((group) => group.label), ['Available', 'Unavailable']);
	assert.deepEqual([...groups[0].querySelectorAll('option')].map((option) => option.textContent), [
		'Claire Bennett — South'
	]);
	assert.deepEqual([...groups[1].querySelectorAll('option')].map((option) => option.textContent), [
		'Miriam Khoury — South (Away on this date)',
		'Daniel Osei — North (Booked 10:00–12:00 at Market Hall)',
		`Sam Turner — North (Leaving ${day('2030-04-09')})`
	]);

	const warning = form.querySelector('.clm-witnessing-booking-warning');
	assert.equal(warning.hidden, true);
	page.set(selectEl, 'p-daniel');
	assert.equal(warning.hidden, false);
	assert.match(warning.textContent, /Booked 10:00–12:00 at Market Hall/);
	page.set(selectEl, 'p-claire');
	assert.equal(warning.hidden, true);
});
