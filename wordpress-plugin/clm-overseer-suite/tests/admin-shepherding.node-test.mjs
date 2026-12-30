// Node-native tests of the WordPress console's Shepherding page
// (assets/admin-app.js) against contracts/fixtures/mobile-shepherding-v1.json.
// The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractError, contractFixture, deferred, json, startConsole, waitFor } from './admin-console-harness.mjs';
import { assertButtonsLabelInName } from './support/label-in-name-guard.mjs';

const fixture = contractFixture('mobile-shepherding-v1.json');
const routes = fixture.routes;
const browserPath = (route) => route.path.replace(/^\/clm\/v1\//, '');

const dateLabel = (value) => {
	const [year, month, day] = value.split('-').map(Number);
	return new Date(Date.UTC(year, month - 1, day)).toLocaleDateString('en-ZA', {
		weekday: 'long', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC'
	});
};

function bundle(change = (value) => value) {
	return change(structuredClone(fixture.bundle));
}

async function openPage(t, { siteDate = fixture.bundle.today, pages = () => bundle(), write = () => json({ success: true }), styles = false } = {}) {
	const page = startConsole(t, {
		module: 'shepherding',
		caps: { clm_manage_shepherding: true },
		siteDate,
		styles,
		answer: (request) => {
			if (request.method === 'GET' && request.path === browserPath(routes.browserBundle)) return json(pages(request));
			if (request.method !== 'GET') return write(request);
			return null;
		}
	});
	await waitFor(() => page.mount.textContent.includes('Add shepherding call'), 'the shepherding page');
	return page;
}

const loads = (page) => page.requests.filter((request) => request.method === 'GET').length;
const doraCall = `the call to Dora Publisher on ${dateLabel('2027-01-14')}`;
const visitorBox = (dialog, name) => {
	const row = [...dialog.querySelectorAll('.clm-visitor-list label')].find((label) => label.textContent.trim().startsWith(name));
	if (!row) throw new Error(`No visitor row for ${name}.`);
	return row.querySelector('input[type="checkbox"]');
};
const householdBox = (dialog, name) => {
	const row = [...dialog.querySelectorAll('.clm-household-list label')].find((label) => label.textContent.trim().startsWith(name));
	if (!row) throw new Error(`No household row for ${name}.`);
	return row.querySelector('input[type="checkbox"]');
};
const tick = (page, box, checked = true) => {
	box.checked = checked;
	box.dispatchEvent(new page.window.Event('change', { bubbles: true }));
};
/** Submits a dialog's form directly, as a browser that skips its own date check would. */
const submit = (page, dialog) => dialog.querySelector('form').dispatchEvent(new page.window.Event('submit', { cancelable: true }));

test('loads a year back and six months ahead of the site’s today, and filters past, upcoming and TBD calls', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			// A call almost a year ago is on the page with the others.
			value.calls.push({
				...structuredClone(value.calls[1]),
				id: 'shep-call-4',
				visitDate: '2026-01-12',
				householdParticipantId: 'participant-household-9',
				householdName: 'Fay Publisher',
				households: [{ participantId: 'participant-household-9', name: 'Fay Publisher' }]
			});
			return value;
		})
	});

	const { defaultPastDays, defaultFutureDays, maxRangeDays } = fixture.limits;
	assert.equal(defaultPastDays, 365);
	assert.ok(defaultPastDays + defaultFutureDays + 1 <= maxRangeDays, 'the page’s range fits the server’s limit');
	assert.deepEqual(page.requests.map((request) => [request.method, request.path, request.query]), [
		// undated=1 adds the Date TBD calls; WordPress leaves them out for older clients.
		['GET', 'shepherding-calls', { from: fixture.bundle.from, to: fixture.bundle.to, undated: '1' }]
	]);
	const list = () => page.document.querySelector('#clm-shepherding-calls');
	const filter = (name) => [...page.mount.querySelectorAll('.clm-chip-filter button')].find((control) => control.textContent.startsWith(name));
	assert.equal(filter('Upcoming').textContent, 'Upcoming (2)');
	assert.equal(filter('Upcoming').getAttribute('aria-pressed'), 'true');
	assert.match(list().textContent, /Date TBD/);
	assert.match(list().textContent, /Dora Publisher and Sam Publisher/);
	assert.ok(list().textContent.indexOf('Date TBD') < list().textContent.indexOf(dateLabel('2027-01-14')), 'Date TBD appears first in Upcoming');
	assertButtonsLabelInName(page.mount, 'shepherding calls view');
	assert.ok(page.hasButton('Edit the call to Dora Publisher and Sam Publisher (Date TBD)'));
	assert.ok(!page.hasButton('Mark done: the call to Dora Publisher and Sam Publisher (Date TBD)'), 'a TBD call is given its date before it is marked done');
	assert.ok(page.hasButton(`Mark done: ${doraCall}`));
	assert.match(list().textContent, /Dora Publisher/);
	assert.match(list().textContent, /Alan Elder \(elder\), Ben Servant \(ministerial servant\)/);
	assert.match(list().textContent, /Planned/);
	assert.doesNotMatch(list().textContent, /Eve Publisher/);
	const notes = list().querySelector('details');
	assert.ok(notes && !notes.open, 'notes stay folded away');

	filter('Past').click();
	assert.equal(filter('Past').textContent, 'Past (2)');
	assert.equal(filter('Past').getAttribute('aria-pressed'), 'true');
	assert.equal(filter('Upcoming').getAttribute('aria-pressed'), 'false');
	assert.match(list().textContent, /Eve Publisher/);
	assert.match(list().textContent, /Fay Publisher/);
	assert.ok(list().textContent.indexOf('Eve Publisher') < list().textContent.indexOf('Fay Publisher'), 'the latest past call comes first');
	assert.match(list().textContent, /Completed/);
	assert.doesNotMatch(list().textContent, /Date TBD/);
	assert.ok(!page.hasButton(`Mark done: the call to Eve Publisher on ${dateLabel('2026-12-02')}`), 'a completed call is not marked done again');

	filter('All').click();
	assert.equal(filter('All').textContent, 'All (4)');
	assert.match(list().textContent, /Dora Publisher/);
	assert.match(list().textContent, /Eve Publisher/);
	assert.match(list().textContent, /Fay Publisher/);
	assert.equal(loads(page), 1, 'filters work without asking the server again');
	assert.doesNotMatch(page.mount.textContent, /participant-|shep-call/);
});

test('asks again from the server’s today when the page has no site date', async (t) => {
	const page = await openPage(t, { siteDate: '' });
	assert.deepEqual(page.requests.map((request) => request.query), [
		{ undated: '1' },
		{ from: fixture.bundle.from, to: fixture.bundle.to, undated: '1' }
	]);
});

test('marks a visit done with only the status and row version, once', async (t) => {
	const held = deferred();
	const page = await openPage(t, {
		write: async () => {
			await held.promise;
			return json({ ...fixture.bundle.calls[0], status: 'completed', rowVersion: fixture.saveUpdate.responseRowVersion });
		}
	});
	const markDone = page.button(`Mark done: ${doraCall}`);
	markDone.click();
	markDone.click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.ok(markDone.disabled);
	assert.ok(page.button(`Delete ${doraCall}`).disabled);

	const [write] = page.writes();
	assert.equal(write.method, routes.browserSave.method);
	assert.equal(write.path, browserPath(routes.browserSave));
	assert.deepEqual(write.body, fixture.saveUpdate.request);

	held.resolve();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');
	assert.match(page.mount.querySelector('.notice-success').textContent, /marked as done/);
	assert.equal(page.writes().length, 1);
});

test('deletes a call only after a question, with its row version', async (t) => {
	const page = await openPage(t, { write: () => json(fixture.remove.response) });
	page.answerConfirm(false);
	page.button(`Delete ${doraCall}`).click();
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(page.writes().length, 0);
	assert.match(page.confirms[0], /Delete the call to Dora Publisher .*cannot be undone/);

	page.answerConfirm(true);
	page.button(`Delete ${doraCall}`).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');
	const [write] = page.writes();
	assert.equal(write.method, routes.browserRemove.method);
	assert.equal(`/clm-mobile/v1/${write.path}`, fixture.remove.path);
	assert.deepEqual(write.body, fixture.remove.request);
	assert.deepEqual(Object.keys(write.body), routes.remove.bodyKeys);
});

test('adds a call with the contract’s body', async (t) => {
	const page = await openPage(t);
	page.button('Add shepherding call').click();
	const dialog = page.dialog();
	const rows = [...dialog.querySelectorAll('.clm-household-list label')].map((label) => label.textContent.trim());
	assert.deepEqual(rows, [
		'Publisher family (2)',
		'Dora Publisher — Group 1',
		'Sam Publisher — Group 1',
		'Eve Publisher — Group 2'
	]);
	page.set(dialog.querySelector('input[name="householdSearch"]'), 'eve');
	assert.equal(householdBox(dialog, 'Eve Publisher').closest('label').hidden, false);
	assert.equal(householdBox(dialog, 'Dora Publisher').closest('label').hidden, true);
	tick(page, householdBox(dialog, 'Eve Publisher'));
	const visitDate = dialog.querySelector('[name="visitDate"]');
	assert.equal(visitDate.min, fixture.bundle.from, 'a year back');
	assert.equal(visitDate.max, fixture.bundle.to, 'six months ahead');
	page.set(visitDate, '2027-01-20');
	assert.equal(dialog.querySelector('[name="notes"]').maxLength, 4000);
	assert.match(dialog.textContent, /Ben Servant — Ministerial servant/);
	assert.match(dialog.textContent, /Carl Elder — Elder/);
	tick(page, visitorBox(dialog, 'Carl Elder'));
	tick(page, visitorBox(dialog, 'Ben Servant'));
	assert.match(dialog.textContent, /Going: Ben Servant, Carl Elder\./);
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');

	const [write] = page.writes();
	assert.equal(write.method, routes.browserSave.method);
	assert.equal(write.path, browserPath(routes.browserSave));
	const sortedVisitors = (body) => ({ ...body, visitorParticipantIds: [...body.visitorParticipantIds].sort() });
	assert.deepEqual(sortedVisitors(write.body), sortedVisitors(fixture.saveCreate.request));
	for (const key of Object.keys(write.body)) assert.ok(routes.save.bodyKeys.includes(key), key);
});

test('supports Date TBD and family group selection, and requires two visitors with an elder', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.visitors.push({ id: 'participant-servant-extra-1', displayName: 'Extra Servant 1', appointment: 'ministerial_servant' });
			return value;
		})
	});
	page.button('Add shepherding call').click();
	const dialog = page.dialog();
	tick(page, householdBox(dialog, 'Publisher family'));
	assert.equal(householdBox(dialog, 'Dora Publisher').checked, true);
	assert.equal(householdBox(dialog, 'Sam Publisher').checked, true);
	tick(page, dialog.querySelector('input[name="visitDateTbd"]'), true);
	assert.equal(dialog.querySelector('[name="visitDate"]').disabled, true);

	tick(page, visitorBox(dialog, 'Alan Elder'));
	page.button('Save', dialog).click();
	await waitFor(() => dialog.querySelector('.clm-dialog-error'), 'the two-visitor error');
	assert.match(dialog.querySelector('.clm-dialog-error').textContent, /Choose two visiting brothers/);

	tick(page, visitorBox(dialog, 'Alan Elder'), false);
	tick(page, visitorBox(dialog, 'Ben Servant'));
	tick(page, visitorBox(dialog, 'Extra Servant 1'));
	page.button('Save', dialog).click();
	await waitFor(() => /At least one of the visiting brothers must be an elder/.test(dialog.querySelector('.clm-dialog-error')?.textContent || ''), 'the elder error');
	assert.equal(page.writes().length, 0);

	tick(page, visitorBox(dialog, 'Alan Elder'));
	page.button('Save', dialog).click();
	await waitFor(() => /Choose two visiting brothers/.test(dialog.querySelector('.clm-dialog-error')?.textContent || ''), 'the three-visitor error');
	assert.equal(page.writes().length, 0);

	tick(page, visitorBox(dialog, 'Extra Servant 1'), false);
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.equal(page.writes()[0].body.visitDate, null);
	assert.deepEqual(page.writes()[0].body.householdParticipantIds, ['participant-household-9', 'participant-household-7']);
	assert.deepEqual([...page.writes()[0].body.visitorParticipantIds].sort(), ['participant-elder-1', 'participant-servant-2']);
});

test('a stored household and visitor no longer offered keep their names, and an edit sends only what changed', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.households = value.households.filter((entry) => entry.id !== 'participant-household-9');
			value.visitors = value.visitors.filter((entry) => entry.id !== 'participant-servant-2');
			return value;
		})
	});
	page.button(`Edit ${doraCall}`).click();
	const dialog = page.dialog();
	const dora = householdBox(dialog, 'Dora Publisher');
	assert.equal(dora.checked, true);
	assert.equal(dora.closest('label').textContent.trim(), 'Dora Publisher (not eligible now)');
	const ben = visitorBox(dialog, 'Ben Servant');
	assert.equal(ben.checked, true);
	assert.equal(ben.closest('label').textContent.trim(), 'Ben Servant — Ministerial servant (not eligible now)');
	assert.equal(visitorBox(dialog, 'Alan Elder').checked, true);
	assert.doesNotMatch(dialog.textContent, /participant-/);
	assert.equal(dialog.querySelector('[name="notes"]').value, 'Bring the new brochure');

	page.set(dialog.querySelector('[name="notes"]'), 'Bring the new brochure — Zoë asked for it');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'shep-call-1', rowVersion: 2, notes: 'Bring the new brochure — Zoë asked for it' });
});

test('clearing the notes and changing the visitors sends null notes and the new visitor list', async (t) => {
	const page = await openPage(t);
	page.button(`Edit ${doraCall}`).click();
	const dialog = page.dialog();
	page.set(dialog.querySelector('[name="notes"]'), '  ');
	tick(page, visitorBox(dialog, 'Ben Servant'), false);
	tick(page, visitorBox(dialog, 'Carl Elder'));
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'shep-call-1', rowVersion: 2, visitorParticipantIds: ['participant-elder-1', 'participant-elder-3'], notes: null });
});

test('a stale row (clm_stale_row, as the server sends it) from the dialog closes it, draws the page again and says so', async (t) => {
	const page = await openPage(t, { write: () => contractError(fixture.errors, 'stale_row', 'Someone else changed this. Refresh and try again.') });
	page.button(`Edit ${doraCall}`).click();
	page.set(page.dialog().querySelector('[name="status"]'), 'postponed');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.dialog() === null && loads(page) === 2 && page.mount.querySelector('.notice-error'), 'the stale notice');
	assert.match(page.mount.querySelector('.notice-error').textContent, /Someone else changed this meanwhile/);
	assert.deepEqual(page.writes()[0].body, { id: 'shep-call-1', rowVersion: 2, status: 'postponed' });
});

test('a refused page action shows the server’s message and gives the buttons back', async (t) => {
	const page = await openPage(t, { write: () => contractError(fixture.errors, 'shepherding_forbidden', 'You cannot manage shepherding calls.') });
	page.button(`Mark done: ${doraCall}`).click();
	await waitFor(() => page.mount.querySelector('.notice-error'), 'the error notice');
	assert.match(page.mount.querySelector('.notice-error').textContent, /You cannot manage shepherding calls\./);
	assert.equal(page.button(`Mark done: ${doraCall}`).disabled, false);
	assert.equal(loads(page), 1);
});

test('a stale row on a row button draws the page again with the latest version', async (t) => {
	let stored = 2;
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.calls[0].rowVersion = stored;
			return value;
		}),
		write: (request) => request.body.rowVersion === stored
			? json({ ...fixture.bundle.calls[0], status: 'completed', rowVersion: stored + 1 })
			: contractError(fixture.errors, 'stale_row', 'Someone else changed this. Refresh and try again.')
	});
	stored = 3;
	page.button(`Mark done: ${doraCall}`).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-error'), 'the stale notice');
	assert.match(page.mount.querySelector('.notice-error').textContent, /Someone else changed this meanwhile/);
	assert.equal(page.writes()[0].body.rowVersion, 2);

	page.button(`Mark done: ${doraCall}`).click();
	await waitFor(() => loads(page) === 3 && page.mount.querySelector('.notice-success'), 'the saved call');
	assert.deepEqual(page.writes()[1].body, { id: 'shep-call-1', rowVersion: 3, status: 'completed' });
});

test('a visit date outside a year back to six months ahead is refused before anything is sent', async (t) => {
	const page = await openPage(t);
	/** Opens Add shepherding call with a household and an elder, and submits it on `date`. */
	const addOn = (date) => {
		page.button('Add shepherding call').click();
		const dialog = page.dialog();
		tick(page, householdBox(dialog, 'Eve Publisher'));
		tick(page, visitorBox(dialog, 'Alan Elder'));
		tick(page, visitorBox(dialog, 'Carl Elder'));
		page.set(dialog.querySelector('[name="visitDate"]'), date);
		submit(page, dialog);
		return dialog;
	};

	for (const outside of [fixture.bundle.to.replace(/\d{2}$/, '11'), '2026-01-10']) {
		const dialog = addOn(outside);
		assert.match(dialog.textContent, new RegExp(`The visit date can be from ${dateLabel(fixture.bundle.from)} to ${dateLabel(fixture.bundle.to)}`));
		await waitFor(() => dialog.querySelector('.clm-dialog-error'), `the refusal of ${outside}`);
		assert.match(
			dialog.querySelector('.clm-dialog-error').textContent,
			new RegExp(`Choose a visit date from ${dateLabel(fixture.bundle.from)} to ${dateLabel(fixture.bundle.to)}: a year back to six months ahead\\.`)
		);
		page.button('Cancel', dialog).click();
		// The form was filled in, so closing it asks first; the harness answers "Discard changes".
		await waitFor(() => page.dialog() === null, `the discarded form for ${outside} to close`);
		assert.match(page.confirms.at(-1), /has not been saved/);
	}
	assert.equal(page.writes().length, 0);

	addOn(fixture.bundle.from);
	await waitFor(() => page.dialog() === null && loads(page) === 2, 'the call on the first day');
	addOn(fixture.bundle.to);
	await waitFor(() => page.dialog() === null && loads(page) === 3, 'the call on the last day');
	assert.deepEqual(page.writes().map((write) => write.body.visitDate), [fixture.bundle.from, fixture.bundle.to]);
});

test('editing a call without changing its date does not check the date again', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			// Kept from before the window moved: only its date is outside.
			value.calls[1].visitDate = '2026-01-05';
			return value;
		})
	});
	const eveCall = `the call to Eve Publisher on ${dateLabel('2026-01-05')}`;
	[...page.mount.querySelectorAll('.clm-chip-filter button')].find((control) => control.textContent.startsWith('Past')).click();
	page.button(`Edit ${eveCall}`).click();
	const dialog = page.dialog();
	assert.equal(dialog.querySelector('[name="visitDate"]').min, '2026-01-05', 'its own date stays selectable');
	page.set(dialog.querySelector('[name="notes"]'), 'Zoë — back door');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'shep-call-2', rowVersion: 1, notes: 'Zoë — back door' });
});

const tbdCall = 'the call to Dora Publisher and Sam Publisher (Date TBD)';

test('a Date TBD call cannot be saved as completed or cancelled', async (t) => {
	const page = await openPage(t);
	for (const status of ['completed', 'cancelled']) {
		page.button(`Edit ${tbdCall}`).click();
		const dialog = page.dialog();
		assert.equal(dialog.querySelector('input[name="visitDateTbd"]').checked, true);
		page.set(dialog.querySelector('[name="status"]'), status);
		page.button('Save', dialog).click();
		await waitFor(() => dialog.querySelector('.clm-dialog-error'), `the refusal of ${status}`);
		assert.match(dialog.querySelector('.clm-dialog-error').textContent, /Choose the visit date before marking the call done or cancelled\./);
		page.button('Cancel', dialog).click();
		// The changed form asks before it closes; the harness answers "Discard changes".
		await waitFor(() => page.dialog() === null, 'the discarded form to close');
	}
	assert.equal(page.writes().length, 0);

	// Given a date, it may be.
	page.button(`Edit ${tbdCall}`).click();
	const dialog = page.dialog();
	page.set(dialog.querySelector('[name="status"]'), 'completed');
	tick(page, dialog.querySelector('input[name="visitDateTbd"]'), false);
	page.set(dialog.querySelector('[name="visitDate"]'), '2027-01-10');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'shep-call-3', rowVersion: 1, visitDate: '2027-01-10', status: 'completed' });
});

test('unticking Date TBD gives the call its own date back, never today', async (t) => {
	const page = await openPage(t);
	page.button(`Edit ${doraCall}`).click();
	let dialog = page.dialog();
	const tbd = dialog.querySelector('input[name="visitDateTbd"]');
	const visitDate = dialog.querySelector('[name="visitDate"]');
	tick(page, tbd, true);
	assert.equal(visitDate.value, '');
	tick(page, tbd, false);
	assert.equal(visitDate.value, '2027-01-14', 'the stored date, not today');
	page.set(dialog.querySelector('[name="notes"]'), 'Bring two brochures');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'shep-call-1', rowVersion: 2, notes: 'Bring two brochures' });
	await waitFor(() => page.dialog() === null && loads(page) === 2, 'the redrawn page');

	// A call with no date yet gets today's.
	page.button(`Edit ${tbdCall}`).click();
	dialog = page.dialog();
	tick(page, dialog.querySelector('input[name="visitDateTbd"]'), false);
	assert.equal(dialog.querySelector('[name="visitDate"]').value, fixture.bundle.today);
});

test('the same brothers on another date or Date TBD: the count is not checked again, the elder rule is', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			// shep-call-2 has Carl Elder alone, from before two were required.
			value.calls[1].status = 'postponed';
			// shep-call-1 has two ministerial servants: Alan Elder is now listed as one.
			value.calls[0].visitors[0].appointment = 'ministerial_servant';
			value.visitors[0].appointment = 'ministerial_servant';
			return value;
		})
	});
	const eveCall = `the call to Eve Publisher on ${dateLabel('2026-12-02')}`;
	const show = (name) => [...page.mount.querySelectorAll('.clm-chip-filter button')].find((control) => control.textContent.startsWith(name)).click();
	const showPast = () => show('Past');
	showPast();
	page.button(`Edit ${eveCall}`).click();
	let dialog = page.dialog();
	page.set(dialog.querySelector('[name="visitDate"]'), '2027-02-01');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the moved call');
	assert.deepEqual(page.writes()[0].body, { id: 'shep-call-2', rowVersion: 1, visitDate: '2027-02-01' });
	await waitFor(() => page.dialog() === null && loads(page) === 2, 'the redrawn page');

	showPast();
	page.button(`Edit ${eveCall}`).click();
	dialog = page.dialog();
	tick(page, dialog.querySelector('input[name="visitDateTbd"]'), true);
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 2, 'the call set to Date TBD');
	assert.deepEqual(page.writes()[1].body, { id: 'shep-call-2', rowVersion: 1, visitDate: null });
	await waitFor(() => page.dialog() === null && loads(page) === 3, 'the redrawn page again');

	// No elder goes: a date change alone is refused, as WordPress refuses it (elder_required).
	show('Upcoming');
	for (const change of ['date', 'tbd']) {
		page.button(`Edit ${doraCall}`).click();
		dialog = page.dialog();
		if (change === 'date') page.set(dialog.querySelector('[name="visitDate"]'), '2027-01-20');
		else tick(page, dialog.querySelector('input[name="visitDateTbd"]'), true);
		page.button('Save', dialog).click();
		await waitFor(() => dialog.querySelector('.clm-dialog-error'), `the elder refusal (${change})`);
		assert.match(dialog.querySelector('.clm-dialog-error').textContent, /At least one of the visiting brothers must be an elder\./);
		page.button('Cancel', dialog).click();
		// The changed form asks before it closes; the harness answers "Discard changes".
		await waitFor(() => page.dialog() === null, 'the discarded form to close');
	}
	// The notes alone are still saved as they are.
	page.button(`Edit ${doraCall}`).click();
	dialog = page.dialog();
	page.set(dialog.querySelector('[name="notes"]'), 'Back door');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 3, 'the notes');
	assert.deepEqual(page.writes()[2].body, { id: 'shep-call-1', rowVersion: 2, notes: 'Back door' });
});

test('the household cannot also be one of the visiting brothers, on any save', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.households.push({ id: 'participant-servant-2', displayName: 'Ben Servant', firstName: 'Ben', lastName: 'Servant', groupName: 'Group 1', familyId: null, familyName: null });
			return value;
		})
	});
	// Adding Ben Servant as a visited publisher on a call he already visits.
	page.button(`Edit ${doraCall}`).click();
	let dialog = page.dialog();
	tick(page, householdBox(dialog, 'Ben Servant'));
	page.button('Save', dialog).click();
	await waitFor(() => dialog.querySelector('.clm-dialog-error'), 'the household refusal');
	assert.match(dialog.querySelector('.clm-dialog-error').textContent, /Ben Servant is among those being visited, so he cannot also be one of the visiting brothers\./);
	assert.equal(page.writes().length, 0);
	page.button('Cancel', dialog).click();
	// The changed form asks before it closes; the harness answers "Discard changes".
	await waitFor(() => page.dialog() === null, 'the discarded form to close');

	// Adding a call that names him both ways.
	page.button('Add shepherding call').click();
	dialog = page.dialog();
	tick(page, householdBox(dialog, 'Ben Servant'));
	page.set(dialog.querySelector('[name="visitDate"]'), '2027-01-20');
	tick(page, visitorBox(dialog, 'Alan Elder'));
	tick(page, visitorBox(dialog, 'Ben Servant'));
	page.button('Save', dialog).click();
	await waitFor(() => dialog.querySelector('.clm-dialog-error'), 'the household refusal');
	assert.match(dialog.querySelector('.clm-dialog-error').textContent, /Ben Servant is among those being visited/);
	assert.equal(page.writes().length, 0);

	tick(page, visitorBox(dialog, 'Ben Servant'), false);
	tick(page, visitorBox(dialog, 'Carl Elder'));
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body.visitorParticipantIds, ['participant-elder-1', 'participant-elder-3']);
	assert.deepEqual(page.writes()[0].body.householdParticipantIds, ['participant-servant-2']);
});

test('the name filter really hides the brothers who do not match, keeping those ticked', async (t) => {
	const page = await openPage(t, { styles: true });
	page.button(`Edit ${doraCall}`).click();
	const dialog = page.dialog();
	const shown = (name) => page.window.getComputedStyle(visitorBox(dialog, name).closest('label')).display !== 'none';
	assert.ok(shown('Alan Elder') && shown('Ben Servant') && shown('Carl Elder'));

	tick(page, visitorBox(dialog, 'Ben Servant'), false);
	page.set(dialog.querySelector('input[name="visitorSearch"]'), 'carl');
	assert.equal(shown('Carl Elder'), true);
	assert.equal(shown('Ben Servant'), false, 'a brother who does not match is hidden');
	assert.equal(shown('Alan Elder'), true, 'a ticked brother stays shown');

	page.set(dialog.querySelector('input[name="visitorSearch"]'), '');
	assert.ok(shown('Alan Elder') && shown('Ben Servant') && shown('Carl Elder'));
});

const overviewFixture = contractFixture('mobile-shepherding-overview-v1.json');

/** The page with the last visits opened; `overview` may change between reads. */
async function openLastVisits(t, { overview = () => structuredClone(overviewFixture.overview), write } = {}) {
	const page = startConsole(t, {
		module: 'shepherding',
		caps: { clm_manage_shepherding: true },
		siteDate: fixture.bundle.today,
		answer: (request) => {
			if (request.method !== 'GET') return write(request);
			if (request.path === browserPath(overviewFixture.routes.browserOverview)) return json(overview());
			if (request.path === browserPath(routes.browserBundle)) return json(bundle());
			return null;
		}
	});
	await waitFor(() => page.mount.textContent.includes('Add shepherding call'), 'the shepherding page');
	assert.ok(!page.requests.some((request) => request.path.endsWith('/overview')), 'read only when it is opened');
	page.button('Last visits').click();
	await waitFor(() => page.document.querySelector('#clm-last-visits') !== null, 'the last visits');
	const rows = () => [...page.document.querySelectorAll('#clm-last-visits tbody tr:not([hidden])')].map((row) => [...row.cells].slice(0, 4).map((cell) => cell.textContent.trim()));
	return { page, rows, count: () => page.mount.querySelector('p[role="status"]')?.textContent };
}

test('the last visits show who is due first, and no record is never called never visited', async (t) => {
	const { page, rows, count } = await openLastVisits(t);
	assert.equal(count(), overviewFixture.countText);
	assert.deepEqual(rows(), [
		['Alan Elder', 'Group 1', overviewFixture.noRecordText, '—'],
		['Sam Publisher', 'Group 1', overviewFixture.noRecordText, 'Date TBD'],
		['Dora Publisher', 'Group 1', `${dateLabel('2026-01-10')} Due`, dateLabel('2027-01-14')]
	]);
	page.button('Everyone').click();
	assert.deepEqual(rows().at(-1), ['Eve Publisher', 'Group 2', dateLabel('2026-01-11'), '—']);
	page.set(page.mount.querySelector('select[name="lastVisitsGroup"]'), '1');
	assert.deepEqual(rows().map((row) => row[0]), ['Eve Publisher']);
	assert.equal(count(), '0 of 1 due');
	page.button('Due').click();
	assert.match(page.document.querySelector('#clm-last-visits').textContent, /No one is due for a visit\./);
	page.set(page.mount.querySelector('select[name="lastVisitsGroup"]'), '');
	page.set(page.mount.querySelector('input[name="lastVisitsSearch"]'), 'dóra');
	assert.deepEqual(rows().map((row) => row[0]), ['Dora Publisher']);
	assert.equal(count(), overviewFixture.countText, 'a name search does not change the count');
	assert.doesNotMatch(page.mount.textContent, /never visited|participant-/i);
	assertButtonsLabelInName(page.mount, 'last visits view');
});

test('a call is added from the last visits for that publisher, and the dates are read again', async (t) => {
	const { page, rows } = await openLastVisits(t, {
		write: () => json({ ...structuredClone(fixture.bundle.calls[0]), id: 'shep-call-new' })
	});
	page.button('Add call: Alan Elder').click();
	await waitFor(() => page.dialog() !== null, 'the call form');
	page.button('Cancel', page.dialog()).click();
	page.button('Add call: Dora Publisher').click();
	await waitFor(() => page.dialog() !== null, 'the call form');
	const dialog = page.dialog();
	assert.equal(householdBox(dialog, 'Dora Publisher').checked, true);
	assert.equal(householdBox(dialog, 'Sam Publisher').checked, false);
	page.set(dialog.querySelector('[name="visitDate"]'), '2027-01-20');
	tick(page, visitorBox(dialog, 'Alan Elder'));
	tick(page, visitorBox(dialog, 'Ben Servant'));
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body.householdParticipantIds, ['participant-household-9']);
	assert.ok(!('id' in page.writes()[0].body));
	await waitFor(() => page.requests.filter((request) => request.path.endsWith('/overview')).length === 2 && rows().length > 0, 'the last visits read again');
	assert.equal(page.button('Last visits').getAttribute('aria-pressed'), 'true');
});

/** The last visits after the fixture's skip, in the order WordPress then sends. */
function skippedOverview(before = overviewFixture.overview) {
	const { publisherId, publisher, order } = overviewFixture.skip;
	const byId = new Map(before.publishers.map((person) => [person.id, person.id === publisherId ? { ...person, ...publisher } : person]));
	return { ...before, publishers: order.map((id) => byId.get(id)) };
}

test('a publisher who is due is skipped after a question, and the skip is undone', async (t) => {
	const { skip } = overviewFixture;
	let overview = structuredClone(overviewFixture.overview);
	let refuse = false;
	const { page, rows, count } = await openLastVisits(t, {
		overview: () => overview,
		write: (request) => {
			if (refuse) return json({ code: 'clm_stale_row', message: 'Someone else changed this. Refresh and try again.' }, 409);
			overview = request.body.skip ? skippedOverview() : structuredClone(overviewFixture.overview);
			return json(overview);
		}
	});
	const name = 'Sam Publisher';
	const path = browserPath(overviewFixture.routes.browserSkip).replace('{id}', skip.publisherId);
	const words = (text) => text.replaceAll('11 Jan 2028', dateLabel('2028-01-11'));
	page.button('Everyone').click();
	assert.ok(!page.hasButton(`${skip.buttonText}: Eve Publisher`), 'not due, so nothing to skip');
	page.button('Due').click();
	page.answerConfirm(null);
	page.button(`${skip.buttonText}: ${name}`).click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	assert.ok(page.dialog().textContent.includes(skip.questionTitle));
	assert.equal(page.confirms[0], words(skip.questionText));
	page.button('Cancel', page.dialog()).click();
	await waitFor(() => page.dialog() === null, 'the question to close');
	assert.equal(page.writes().length, 0);
	page.answerConfirm(true);
	page.button(`${skip.buttonText}: ${name}`).click();
	await waitFor(() => count() === skip.countText, 'the skipped publisher');
	assert.deepEqual(page.writes().map(({ method, path: sent, body }) => ({ method, path: sent, body })), [{ method: 'PUT', path, body: skip.request }]);
	assert.deepEqual(rows().map((row) => row[0]), ['Alan Elder', 'Dora Publisher']);
	assert.ok(page.document.body.textContent.includes(words(skip.savedText)));

	page.button('Everyone').click();
	assert.deepEqual(rows().map((row) => row[0]), ['Alan Elder', 'Dora Publisher', name, 'Eve Publisher']);
	assert.equal(rows()[2][2], `${overviewFixture.noRecordText}${words(skip.skippedText)}`);
	assertButtonsLabelInName(page.mount, 'last visits view with a skip');
	page.button(`${skip.undoText}: ${name}`).click();
	await waitFor(() => count() === overviewFixture.countText, 'due again');
	assert.equal(page.confirms.length, 2, 'undoing asks nothing');
	assert.deepEqual(page.writes()[1].body, skip.undoRequest);
	assert.ok(page.document.body.textContent.includes(skip.undoneText));

	// Somebody else was first: the list is read again.
	refuse = true;
	overview = skippedOverview();
	page.button(`${skip.buttonText}: ${name}`).click();
	await waitFor(() => count() === skip.countText, 'the latest list');
	assert.match(page.document.body.textContent, /Someone else changed this meanwhile/);
});

test('last visits search toggles prebuilt rows in place without rebuilding the table or formatter', async (t) => {
	const OrigDateTimeFormat = Intl.DateTimeFormat;
	let dtfConstructions = 0;
	function CountingDateTimeFormat(...args) {
		dtfConstructions += 1;
		return new OrigDateTimeFormat(...args);
	}
	CountingDateTimeFormat.prototype = OrigDateTimeFormat.prototype;
	CountingDateTimeFormat.supportedLocalesOf = OrigDateTimeFormat.supportedLocalesOf;
	const { page, rows, count } = await openLastVisits(t, {
		write: () => json({ ...structuredClone(fixture.bundle.calls[0]), id: 'shep-call-in-place' })
	});
	// Verify cached Intl.DateTimeFormat reuse by opening Last visits on a fresh console with CountingDateTimeFormat installed.
	const listRegion = page.document.querySelector('#clm-last-visits');
	const tableWrap = listRegion.querySelector('.clm-table-wrap');
	const emptyState = listRegion.querySelector('.clm-empty');
	const initialRows = [...listRegion.querySelectorAll('tbody tr')];
	assert.equal(initialRows.length, overviewFixture.overview.publishers.length, 'all publisher rows are prebuilt once');
	assert.equal(tableWrap.hidden, false);
	assert.equal(emptyState.hidden, true);

	let replaceCalls = 0;
	const origReplace = listRegion.replaceChildren.bind(listRegion);
	listRegion.replaceChildren = (...args) => {
		replaceCalls += 1;
		return origReplace(...args);
	};

	const search = page.mount.querySelector('input[name="lastVisitsSearch"]');
	page.set(search, 'dóra');
	assert.equal(replaceCalls, 0, 'search input does not replace listRegion children');
	assert.deepEqual(rows().map((row) => row[0]), ['Dora Publisher']);
	assert.equal(tableWrap.hidden, false);
	assert.equal(emptyState.hidden, true);
	assert.deepEqual([...listRegion.querySelectorAll('tbody tr')], initialRows, 'row DOM nodes are preserved in place');
	assert.equal(count(), overviewFixture.countText);

	// Non-matching search shows the single empty-state element and hides the table.
	page.set(search, 'zzzz-no-match');
	assert.equal(replaceCalls, 0);
	assert.deepEqual(rows(), []);
	assert.equal(tableWrap.hidden, true);
	assert.equal(emptyState.hidden, false);
	assert.equal(emptyState.textContent, 'No publishers match.');

	// Clearing search restores visible rows and keeps action buttons wired.
	page.set(search, '');
	assert.equal(replaceCalls, 0);
	assert.equal(tableWrap.hidden, false);
	assert.equal(emptyState.hidden, true);
	assert.equal(rows().length, 3);
	page.button('Add call: Dora Publisher').click();
	await waitFor(() => page.dialog() !== null, 'the call form opens from a preserved row button');
	page.button('Cancel', page.dialog()).click();

	// Verify scheduleMeetingDateLabel constructs Intl.DateTimeFormat at most once across all formatted dates.
	const freshPage = startConsole(t, {
		module: 'shepherding',
		caps: { clm_manage_shepherding: true },
		siteDate: fixture.bundle.today,
		answer: (request) => {
			if (request.path === browserPath(overviewFixture.routes.browserOverview)) return json(structuredClone(overviewFixture.overview));
			if (request.path === browserPath(routes.browserBundle)) return json(bundle());
			return null;
		}
	});
	freshPage.window.Intl.DateTimeFormat = CountingDateTimeFormat;
	await waitFor(() => freshPage.mount.textContent.includes('Add shepherding call'), 'fresh shepherding page');
	dtfConstructions = 0;
	freshPage.button('Last visits').click();
	await waitFor(() => freshPage.document.querySelector('#clm-last-visits') !== null, 'fresh last visits');
	assert.ok(dtfConstructions <= 1, `expected at most 1 Intl.DateTimeFormat construction, got ${dtfConstructions}`);
	const doraRow = [...freshPage.document.querySelectorAll('#clm-last-visits tbody tr:not([hidden])')]
		.find((tr) => tr.cells[0].textContent.trim() === 'Dora Publisher');
	assert.equal(doraRow.cells[2].textContent.trim(), `${dateLabel('2026-01-10')} Due`);
	assert.equal(doraRow.cells[3].textContent.trim(), dateLabel('2027-01-14'));
});
