// Node-native tests of the WordPress console's Field service meetings page
// (assets/admin-app.js) against contracts/fixtures/mobile-field-service-meetings-v1.json.
// The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractError, contractFixture, deferred, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';
import { assertButtonsLabelInName } from './support/label-in-name-guard.mjs';

const fixture = contractFixture('mobile-field-service-meetings-v1.json');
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

/**
 * Opens the page with the fixture's bundle. `write(request)` answers the
 * writes; a GET of the bundle answers `pages()` (the fixture's bundle by
 * default) and any other GET `get(request)`. `hooks` receives the page's
 * pure helpers and its wording.
 */
async function openPage(t, { siteDate = fixture.bundle.today, pages = () => bundle(), write = () => json({ success: true }), get = () => null, hooks = null } = {}) {
	const page = startConsole(t, {
		module: 'field-service-meetings',
		caps: { clm_manage_field_service: true },
		siteDate,
		...(hooks ? { config: { fieldServiceMeetingTestHooks: true }, globals: { CLM_OVERSEER_FIELD_SERVICE_MEETING_TEST_HOOKS: hooks } } : {}),
		answer: (request) => {
			if (request.method === 'GET' && request.path === browserPath(routes.browserBundle)) return json(pages(request));
			if (request.method !== 'GET') return write(request);
			return get(request);
		}
	});
	await waitFor(() => page.mount.textContent.includes('The next six weeks'), 'the meetings page');
	return page;
}

const loads = (page) => page.requests.filter((request) => request.method === 'GET').length;
const redrawn = (page, times) => loads(page) === times && page.mount.textContent.includes('The next six weeks');
const editSaturday = 'Edit: Every Saturday at 08:30, Group 1';
const retireSaturday = 'Retire: Every Saturday at 08:30, Group 1';

test('loads six weeks from the site’s today and lists the bundle without asking for participants', async (t) => {
	const page = await openPage(t);

	assert.deepEqual(page.requests.map((request) => [request.method, request.path, request.query]), [
		['GET', 'field-service-meetings', { from: '2027-01-11', to: '2027-02-21', wholeCongregation: '1', monthly: '1', groupTurns: '1' }]
	]);
	assert.deepEqual(Object.keys(page.requests[0].query), routes.browserBundle.queryKeys);
	assert.deepEqual(page.requests[0].query, { ...fixture.monthly.bundleQuery, ...fixture.groupTurns.bundleQuery }, 'the page always asks for monthly meetings and groups that take turns too');
	const text = page.mount.textContent;
	assert.match(text, /Group 1/);
	assert.match(text, /Saturday/);
	assert.match(text, /Alan Elder/);
	assert.match(text, /Use the back entrance/);
	assert.match(text, /Ben Servant/);
	assert.match(text, /Zoom: https:\/\/zoom\.example\/j\/123/);
	assert.doesNotMatch(text, /participant-|fsm-/);
	assert.match(text, /Places that people book themselves are under Public Witnessing\./);
	assert.equal(page.document.querySelector('[name="territoryId"]'), null);

	const weekly = `the Group 1 meeting on ${dateLabel('2027-01-16')}`;
	const oneOff = `the Group 1 meeting on ${dateLabel('2027-01-19')}`;
	const cancelled = `the Group 1 meeting on ${dateLabel('2027-01-23')}`;
	assert.ok(page.hasButton(`Change this date: ${weekly}`));
	assert.ok(page.hasButton(`Cancel this date: ${weekly}`));
	assert.ok(!page.hasButton(`Restore ${weekly}`));
	assert.ok(page.hasButton(`Cancel this date: ${oneOff}`));
	assert.ok(page.hasButton(`Remove ${oneOff}`));
	assert.ok(page.hasButton(`Restore ${cancelled}`));
	assert.ok(!page.hasButton(`Cancel this date: ${cancelled}`));
	assert.ok(!page.hasButton(`Change this date: ${cancelled}`));
	const cancelledRow = page.button(`Restore ${cancelled}`).closest('tr');
	assert.match(cancelledRow.textContent, /Cancelled/);
});

test('asks again from the server’s today when the page’s date is stale or missing', async (t) => {
	const stale = await openPage(t, { siteDate: '2027-01-10' });
	assert.deepEqual(stale.requests.map((request) => request.query), [
		{ from: '2027-01-10', to: '2027-02-20', wholeCongregation: '1', monthly: '1', groupTurns: '1' },
		{ from: '2027-01-11', to: '2027-02-21', wholeCongregation: '1', monthly: '1', groupTurns: '1' }
	]);

	const missing = await openPage(t, { siteDate: '' });
	assert.deepEqual(missing.requests.map((request) => request.query), [
		{ wholeCongregation: '1', monthly: '1', groupTurns: '1' },
		{ from: '2027-01-11', to: '2027-02-21', wholeCongregation: '1', monthly: '1', groupTurns: '1' }
	]);
});

test('cancels one weekly date with the contract’s body, once, after a question, and notices on the redrawn page', async (t) => {
	const held = deferred();
	const page = await openPage(t, {
		write: async () => {
			await held.promise;
			return json({ status: fixture.cancelDate.responseStatus, changed: fixture.cancelDate.responseChanged });
		}
	});
	const cancel = page.button(`Cancel this date: the Group 1 meeting on ${dateLabel('2027-01-16')}`);
	cancel.click();
	cancel.click();
	await waitFor(() => page.writes().length === 1, 'the cancellation');

	assert.equal(page.confirms.length, 1);
	assert.match(page.confirms[0], /Cancel the Group 1 meeting on .*08:30/);
	const [write] = page.writes();
	assert.equal(write.method, routes.browserSaveDate.method);
	assert.equal(write.path, browserPath(routes.browserSaveDate));
	assert.deepEqual(write.body, fixture.cancelDate.request);
	const pageButtons = [...page.mount.querySelectorAll('button')].filter((control) => !control.classList.contains('notice-dismiss'));
	assert.ok(pageButtons.length > 0);
	assert.ok(pageButtons.every((control) => control.disabled), 'every page button waits for the save');

	held.resolve();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');
	assert.match(page.mount.querySelector('.notice-success').textContent, /is cancelled/);
	assert.ok(page.mount.textContent.includes('The next six weeks'));
	assert.equal(page.writes().length, 1);
});

test('a declined question sends nothing', async (t) => {
	const page = await openPage(t);
	page.answerConfirm(false);
	page.button(retireSaturday).click();
	await waitFor(() => page.confirms.length === 1 && !page.dialog(), 'the retire dialog');
	page.button(`Cancel this date: the Group 1 meeting on ${dateLabel('2027-01-16')}`).click();
	await waitFor(() => page.confirms.length === 2 && !page.dialog(), 'the cancel dialog');
	page.button(`Remove the Group 1 meeting on ${dateLabel('2027-01-19')}`).click();
	await waitFor(() => page.confirms.length === 3 && !page.dialog(), 'the remove dialog');
	await new Promise((resolve) => setTimeout(resolve, 20));

	assert.equal(page.confirms.length, 3);
	assert.equal(page.confirms[0], [fixture.wording.retireQuestion.weekly, 'Every Saturday at 08:30 · Group 1', fixture.wording.retireExplanation].join('\n'));
	assert.equal(page.writes().length, 0);
});

test('restores a cancelled weekly date with no other change by removing its stored change, after saying so', async (t) => {
	const page = await openPage(t, { write: () => json(fixture.restoreDate.response) });
	const restore = `Restore the Group 1 meeting on ${dateLabel('2027-01-23')}`;
	assert.equal(fixture.bundle.meetings[2].detailsChanged, false);
	assert.doesNotMatch(page.button(restore).closest('tr').textContent, /Changed/);

	page.answerConfirm(false);
	page.button(restore).click();
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(page.writes().length, 0, 'a declined restore sends nothing');
	assert.equal(page.confirms.length, 1);
	assert.equal(page.confirms[0], `Restore the Group 1 meeting on ${dateLabel('2027-01-23')}? It takes place again as the weekly meeting does now, with its time, place and conductor.`);
	assert.ok(page.confirms[0].endsWith(fixture.wording.restoreAsNow.replace('{repeat}', 'weekly').replace('{details}', fixture.wording.details.default)));

	page.answerConfirm(true);
	page.button(restore).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');

	const [write] = page.writes();
	assert.equal(write.method, routes.browserRemoveDate.method);
	assert.equal(`/clm-mobile/v1/${write.path}`, fixture.restoreDate.path);
	assert.deepEqual(write.body, fixture.restoreDate.request);
	assert.deepEqual(Object.keys(write.body), routes.removeDate.bodyKeys.filter((key) => key !== 'turnGroupId'), 'no group’s turn on an ordinary date');
	assert.match(page.mount.querySelector('.notice-success').textContent, /is restored/);
});

test('restores a cancelled weekly date that was also changed by saving it as scheduled, keeping that date’s changes', async (t) => {
	const page = await openPage(t, {
		write: () => json({ ...fixture.bundle.meetings[2], status: fixture.restoreChangedDate.responseStatus }),
		pages: () => bundle((value) => {
			Object.assign(value.meetings[2], {
				overrideId: fixture.restoreChangedDate.request.overrideId,
				rowVersion: fixture.restoreChangedDate.request.rowVersion,
				detailsChanged: true,
				startTime: '09:00',
				locationLabel: 'Brother Zoë’s home',
				conductorParticipantId: 'participant-servant-2',
				conductorName: 'Ben Servant'
			});
			return value;
		})
	});
	const restore = `Restore the Group 1 meeting on ${dateLabel('2027-01-23')}`;
	const row = page.button(restore).closest('tr');
	assert.match(row.textContent, /Cancelled/);
	assert.match(row.textContent, /Changed/, 'a cancelled date with its own changes says so');

	page.answerConfirm(false);
	page.button(restore).click();
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(page.writes().length, 0, 'a declined restore sends nothing');
	assert.equal(page.confirms[0], `Restore the Group 1 meeting on ${dateLabel('2027-01-23')}? ${fixture.wording.restoreKeepsChanges}`);

	page.answerConfirm(true);
	page.button(restore).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');
	const [write] = page.writes();
	assert.equal(write.method, routes.browserSaveDate.method);
	assert.equal(write.path, browserPath(routes.browserSaveDate));
	assert.deepEqual(write.body, fixture.restoreChangedDate.request);
	for (const key of Object.keys(write.body)) assert.ok(routes.saveDate.bodyKeys.includes(key), key);
	assert.match(page.mount.querySelector('.notice-success').textContent, /is restored/);
});

test('a cancelled date with its own changes can be changed and restored, for example without its conductor', async (t) => {
	const page = await openPage(t, {
		write: () => json({ ...fixture.bundle.meetings[2], status: 'scheduled' }),
		pages: () => bundle((value) => {
			Object.assign(value.meetings[2], {
				overrideId: fixture.restoreChangedDate.request.overrideId,
				rowVersion: fixture.restoreChangedDate.request.rowVersion,
				detailsChanged: true,
				conductorParticipantId: 'participant-servant-2',
				conductorName: 'Ben Servant'
			});
			return value;
		})
	});
	const what = `the Group 1 meeting on ${dateLabel('2027-01-23')}`;
	page.button(`Change and restore ${what}`).click();
	const dialog = page.dialog();
	assert.match(dialog.textContent, /Change and restore the meeting on/);
	page.set(dialog.querySelector('[name="conductorParticipantId"]'), '');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');

	const [write] = page.writes();
	assert.equal(write.path, browserPath(routes.browserSaveDate));
	assert.equal(write.body.overrideId, fixture.restoreChangedDate.request.overrideId);
	assert.equal(write.body.rowVersion, fixture.restoreChangedDate.request.rowVersion);
	assert.equal(write.body.status, 'scheduled');
	assert.equal(write.body.conductorParticipantId, null);
	for (const key of Object.keys(write.body)) assert.ok(routes.saveDate.bodyKeys.includes(key), key);
});

test('changing the Zoom link or the notes sends both, so an unreadable pair is replaced whole', async (t) => {
	const page = await openPage(t, { write: () => json(fixture.saveArrangementCreate.response) });
	page.button(editSaturday).click();
	const dialog = page.dialog();
	page.set(dialog.querySelector('[name="zoomUrl"]'), 'https://zoom.example/j/999');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');

	const [write] = page.writes();
	assert.equal(write.body.zoomUrl, 'https://zoom.example/j/999');
	assert.equal(write.body.locationNotes, fixture.bundle.arrangements[0].locationNotes);
	assert.ok(!('startTime' in write.body), 'other keys are still sent only when changed');
});

test('retires a weekly meeting with its row version', async (t) => {
	const page = await openPage(t);
	page.button(retireSaturday).click();
	await waitFor(() => redrawn(page, 2), 'the redrawn page');

	const [write] = page.writes();
	assert.equal(write.method, routes.browserRetireArrangement.method);
	assert.equal(write.path, browserPath(routes.browserRetireArrangement).replace('{id}', 'fsm-arr-sat-1'));
	assert.deepEqual(write.body, { rowVersion: 3 });
});

test('a cancelled one-off is restored by saving it as scheduled again, after saying so', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.meetings[1].status = 'cancelled';
			return value;
		})
	});
	const oneOff = `the Group 1 meeting on ${dateLabel('2027-01-19')}`;
	assert.ok(!page.hasButton(`Cancel ${oneOff}`));
	page.button(`Restore ${oneOff}`).click();
	await waitFor(() => redrawn(page, 2), 'the redrawn page');
	assert.equal(page.confirms.length, 1);
	assert.match(page.confirms[0], /^Restore the Group 1 meeting on .*\? It comes back as it was planned \(18:00, Brother Servant's home, conducted by Ben Servant\)\.$/);
	assert.deepEqual(page.writes()[0].body, { overrideId: 'fsm-one-1', rowVersion: 1, status: 'scheduled' });
});

test('editing a weekly meeting sends only the changed keys with the row version', async (t) => {
	const page = await openPage(t, { write: () => json({ ...fixture.saveArrangementCreate.response, rowVersion: fixture.saveArrangementUpdate.responseRowVersion }) });
	page.button(editSaturday).click();
	const dialog = page.dialog();
	assert.ok(dialog, 'the edit dialog opened');
	const zoom = dialog.querySelector('[name="zoomUrl"]');
	assert.equal(zoom.type, 'text', 'Zoom details are free text, not a URL field');
	assert.equal(dialog.querySelector('[name="locationLabel"]').required, true);
	assert.equal(dialog.querySelector('[name="territoryId"]'), null);
	assert.equal(dialog.querySelector('[name="locationNotes"]').value, 'Use the back entrance');

	page.set(dialog.querySelector('[name="startTime"]'), '09:00');
	page.button('Save', dialog).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');

	const [write] = page.writes();
	assert.equal(write.method, routes.browserSaveArrangement.method);
	assert.equal(write.path, browserPath(routes.browserSaveArrangement));
	assert.deepEqual(write.body, fixture.saveArrangementUpdate.request);
	assert.equal(page.dialog(), null);
	assert.equal(page.mount.querySelector('.notice-success p').textContent, fixture.wording.saved.weekly);
});

test('an unchanged edit sends nothing', async (t) => {
	const page = await openPage(t);
	page.button(editSaturday).click();
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 0);
	assert.match(page.mount.textContent, /Nothing was changed/);
});

test('adds a weekly meeting with the contract’s body', async (t) => {
	const page = await openPage(t, { write: () => json(fixture.saveArrangementCreate.response) });
	page.button('Add a repeating meeting').click();
	const dialog = page.dialog();
	page.set(dialog.querySelector('[name="weekday"]'), '3');
	page.set(dialog.querySelector('[name="startTime"]'), '09:15');
	page.set(dialog.querySelector('[name="locationLabel"]'), 'Kingdom Hall');
	page.set(dialog.querySelector('[name="conductorParticipantId"]'), 'participant-servant-2');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');

	const [write] = page.writes();
	assert.equal(write.path, browserPath(routes.browserSaveArrangement));
	assert.deepEqual(write.body, fixture.saveArrangementCreate.request);
	for (const key of Object.keys(write.body)) assert.ok(routes.saveArrangement.bodyKeys.includes(key), key);
});

test('the location is required before anything is sent', async (t) => {
	const page = await openPage(t);
	page.button('Add a repeating meeting').click();
	const dialog = page.dialog();
	page.set(dialog.querySelector('[name="startTime"]'), '09:15');
	page.set(dialog.querySelector('[name="locationLabel"]'), '   ');
	page.button('Save', dialog).click();
	await waitFor(() => dialog.querySelector('.clm-dialog-error'), 'the dialog error');
	assert.match(dialog.querySelector('.clm-dialog-error').textContent, /Enter where the group meets/);
	assert.equal(page.writes().length, 0);
});

test('adds a one-off meeting with the contract’s body', async (t) => {
	const page = await openPage(t);
	page.button('Add one-off meeting').click();
	const dialog = page.dialog();
	assert.equal(dialog.querySelector('[name="date"]').min, '2027-01-11');
	assert.equal(dialog.querySelector('[name="date"]').max, fixture.bundle.to, 'the last day the page lists');
	page.set(dialog.querySelector('[name="date"]'), '2027-01-21');
	page.set(dialog.querySelector('[name="startTime"]'), '18:00');
	page.set(dialog.querySelector('[name="locationLabel"]'), 'Brother Servant\'s home');
	page.set(dialog.querySelector('[name="conductorParticipantId"]'), 'participant-servant-2');
	page.set(dialog.querySelector('[name="zoomUrl"]'), 'https://zoom.example/j/123');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');

	const [write] = page.writes();
	assert.equal(write.method, routes.browserSaveDate.method);
	assert.equal(write.path, browserPath(routes.browserSaveDate));
	assert.deepEqual(write.body, fixture.addOneOff.request);
});

test('a one-off date outside today to the last listed day is refused before anything is sent', async (t) => {
	// The six weeks the page asks for, as the server answers them.
	const page = await openPage(t, { pages: (request) => bundle((value) => ({ ...value, from: request.query.from, to: request.query.to })) });
	assert.match(page.mount.textContent, new RegExp(`to ${dateLabel('2027-02-21')}\\.`));
	page.button('Add one-off meeting').click();
	const dialog = page.dialog();
	const date = dialog.querySelector('[name="date"]');
	assert.equal(date.min, '2027-01-11');
	assert.equal(date.max, '2027-02-21');
	page.set(dialog.querySelector('[name="startTime"]'), '18:00');
	page.set(dialog.querySelector('[name="locationLabel"]'), 'Kingdom Hall');
	// Submitting the form directly, as a browser that skips its own date check would.
	const submit = () => dialog.querySelector('form').dispatchEvent(new page.window.Event('submit', { cancelable: true }));
	const refusal = async (value) => {
		dialog.querySelector('.clm-dialog-error')?.remove();
		page.set(date, value);
		submit();
		await waitFor(() => dialog.querySelector('.clm-dialog-error'), `the refusal of ${value}`);
		return dialog.querySelector('.clm-dialog-error').textContent;
	};

	assert.match(await refusal('2027-02-22'), new RegExp(`Choose a date from today to ${dateLabel('2027-02-21')}, the last day this page lists\\.`));
	assert.match(await refusal('2027-01-10'), /Choose a date from today to/);
	assert.equal(page.writes().length, 0);

	dialog.querySelector('.clm-dialog-error')?.remove();
	page.set(date, '2027-02-21');
	submit();
	await waitFor(() => page.writes().length === 1, 'the save on the last listed day');
	assert.equal(page.writes()[0].body.date, '2027-02-21');
});

test('changing one weekly date sends the weekly meeting and date with only the changed keys', async (t) => {
	const page = await openPage(t);
	assertButtonsLabelInName(page.mount, 'field-service meetings view');
	page.button(`Change this date: the Group 1 meeting on ${dateLabel('2027-01-16')}`).click();
	const dialog = page.dialog();
	assert.equal(dialog.querySelector('[name="date"]'), null, 'a weekly date keeps its date');
	assert.equal(dialog.querySelector('[name="type"]'), null, 'and its meeting’s type');
	assert.equal(dialog.querySelector('p.clm-muted').textContent, `Group 1, ${dateLabel('2027-01-16')} only. Other weeks stay as they are.`);
	page.set(dialog.querySelector('[name="locationLabel"]'), 'Zoë — back door');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { arrangementId: 'fsm-arr-sat-1', date: '2027-01-16', locationLabel: 'Zoë — back door' });
});

test('a stored change is addressed by its override id and row version, never by a made-up id', async (t) => {
	const changedWeekly = (value) => {
		Object.assign(value.meetings[0], { overrideId: 'fsm-ovr-2', rowVersion: 4, changed: true, startTime: '09:00' });
		return value;
	};
	const page = await openPage(t, { pages: () => bundle(changedWeekly) });
	const weekly = `the Group 1 meeting on ${dateLabel('2027-01-16')}`;
	assert.match(page.button(`Change this date: ${weekly}`).closest('tr').textContent, /Changed/);

	page.button(`Cancel this date: ${weekly}`).click();
	await waitFor(() => redrawn(page, 2), 'the redrawn page');
	assert.deepEqual(page.writes()[0].body, { overrideId: 'fsm-ovr-2', rowVersion: 4, status: 'cancelled' });

	page.answerConfirm(false);
	const back = `${fixture.wording.backLabel.weekly}: ${weekly}`;
	assert.equal(page.button(back).textContent, 'Back to weekly');
	page.button(back).click();
	await waitFor(() => page.confirms.length === 2, 'the back-to-weekly dialog');
	assert.equal(page.confirms.at(-1), 'Back to the weekly meeting?\nThis date goes back to the weekly meeting’s time, place and conductor. What was changed for it is removed.');
	assert.equal(page.writes().length, 1);
	page.answerConfirm(true);
	page.button(back).click();
	await waitFor(() => redrawn(page, 3), 'the redrawn page');
	assert.equal(page.writes()[1].path, 'field-service-meetings/dates/fsm-ovr-2/delete');
	assert.deepEqual(page.writes()[1].body, { rowVersion: 4 });

	page.button(`Change: the Group 1 meeting on ${dateLabel('2027-01-19')}`).click();
	const dialog = page.dialog();
	assert.equal(dialog.querySelector('[name="date"]').value, '2027-01-19');
	assert.equal(dialog.querySelector('[name="zoomUrl"]').value, 'https://zoom.example/j/123');
	page.set(dialog.querySelector('[name="startTime"]'), '18:30');
	page.set(dialog.querySelector('[name="zoomUrl"]'), 'Meeting ID 123 456 789, passcode 4242');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 3, 'the one-off save');
	assert.deepEqual(page.writes()[2].body, {
		overrideId: 'fsm-one-1',
		rowVersion: 1,
		startTime: '18:30',
		zoomUrl: 'Meeting ID 123 456 789, passcode 4242',
		// The notes go with the Zoom link, as shown (empty here), so the pair is saved whole.
		locationNotes: null
	});
});

test('the conductor list: the meeting’s group first, a blank that stays blank, a stored conductor kept by name', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.arrangements[0].conductorParticipantId = 'participant-elder-9';
			value.arrangements[0].conductorName = 'Dan Former';
			return value;
		})
	});
	page.button(editSaturday).click();
	const dialog = page.dialog();
	const conductor = dialog.querySelector('select[name="conductorParticipantId"]');
	const search = dialog.querySelector('input[name="conductorParticipantIdSearch"]');
	const options = () => [...conductor.options].map((option) => option.textContent);

	assert.deepEqual([...conductor.querySelectorAll('optgroup')].map((group) => group.label), ['Group 1', 'Other groups']);
	assert.deepEqual(options(), [
		'No conductor',
		'Alan Elder — Elder',
		'Ben Servant — Ministerial servant',
		'Carl Elder — Elder',
		'Dan Former (not eligible now)'
	]);
	assert.equal(conductor.value, 'participant-elder-9');
	assert.doesNotMatch(dialog.textContent, /participant-/);

	// Typing keeps the chosen person, even one who does not match.
	page.set(search, 'carl');
	assert.equal(conductor.value, 'participant-elder-9');
	assert.deepEqual(options(), ['No conductor', 'Carl Elder — Elder', 'Dan Former (not eligible now)']);

	// A blank choice stays blank while typing.
	page.set(conductor, '');
	page.set(search, 'al');
	assert.equal(conductor.value, '');
	assert.deepEqual(options(), ['No conductor', 'Alan Elder — Elder']);
	page.set(search, 'zzz');
	assert.equal(conductor.value, '');
	assert.deepEqual(options(), ['No conductor']);
	assert.match(dialog.textContent, /0 names match/);
	page.set(search, '');
	assert.equal(conductor.value, '');
	assert.equal(options().at(-1), 'Dan Former (not eligible now)', 'the stored conductor can still be chosen again');

	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'fsm-arr-sat-1', rowVersion: 3, conductorParticipantId: null });
});

test('moving a meeting to another group lists that group’s brothers first and keeps the conductor', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.groups.push({ id: 2, name: 'Group 2' });
			return value;
		})
	});
	page.button(editSaturday).click();
	const dialog = page.dialog();
	const conductor = dialog.querySelector('select[name="conductorParticipantId"]');
	page.set(dialog.querySelector('[name="groupId"]'), '2');

	assert.deepEqual([...conductor.querySelectorAll('optgroup')].map((group) => group.label), ['Group 2', 'Other groups']);
	assert.equal(conductor.options[1].textContent, 'Carl Elder — Elder');
	assert.equal(conductor.value, 'participant-elder-1');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'fsm-arr-sat-1', rowVersion: 3, groupId: 2 });
});

test('a stale row (clm_stale_row, as the server sends it) draws the page again with the latest version and says so', async (t) => {
	let stored = 3;
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.arrangements[0].rowVersion = stored;
			return value;
		}),
		write: (request) => {
			if (request.body.rowVersion !== stored) return contractError(fixture.errors, 'stale_row', 'Someone else changed this. Refresh and try again.');
			return json({ success: true });
		}
	});
	// Someone else saves the weekly meeting after this page was drawn.
	stored = 4;
	const retire = retireSaturday;
	page.button(retire).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-error'), 'the stale notice');
	assert.match(page.mount.querySelector('.notice-error').textContent, /Someone else changed this meanwhile/);
	assert.ok(page.mount.textContent.includes('The next six weeks'));
	assert.deepEqual(page.writes()[0].body, { rowVersion: 3 });

	page.button(retire).click();
	await waitFor(() => loads(page) === 3 && page.mount.querySelector('.notice-success'), 'the retired meeting');
	assert.deepEqual(page.writes()[1].body, { rowVersion: 4 }, 'the redrawn page sends the latest version');
});

test('a stale row from a dialog closes it, draws the page again and says so', async (t) => {
	const page = await openPage(t, { write: () => contractError(fixture.errors, 'stale_row', 'Someone else changed this. Refresh and try again.') });
	page.button(editSaturday).click();
	page.set(page.dialog().querySelector('[name="startTime"]'), '09:00');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.dialog() === null && loads(page) === 2 && page.mount.querySelector('.notice-error'), 'the stale notice');
	assert.match(page.mount.querySelector('.notice-error').textContent, /Someone else changed this meanwhile/);
	assert.equal(page.writes().length, 1);
});

test('a refused write keeps the page, shows the server’s message and gives the buttons back', async (t) => {
	const page = await openPage(t, { write: () => contractError(fixture.errors, 'group_forbidden', 'You cannot plan meetings for this group.') });
	const cancel = page.button(`Cancel this date: the Group 1 meeting on ${dateLabel('2027-01-16')}`);
	cancel.click();
	await waitFor(() => page.mount.querySelector('.notice-error'), 'the error notice');
	assert.match(page.mount.querySelector('.notice-error').textContent, /You cannot plan meetings for this group\./);
	assert.equal(loads(page), 1);
	assert.equal(cancel.disabled, false);
	assert.ok([...page.mount.querySelectorAll('button')].every((control) => !control.disabled));

	// A server refusal inside a dialog stays in the dialog with what was typed.
	page.button(editSaturday).click();
	page.set(page.dialog().querySelector('[name="startTime"]'), '09:00');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.dialog()?.querySelector('.clm-dialog-error'), 'the dialog error');
	assert.match(page.dialog().querySelector('.clm-dialog-error').textContent, /You cannot plan meetings for this group\./);
	assert.equal(page.dialog().querySelector('[name="startTime"]').value, '09:00');
});

test('a manager without an active group is told so and offered nothing to add', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => ({ ...value, groups: [], arrangements: [], meetings: [] }))
	});
	assert.match(page.mount.textContent, /You do not look after any active group/);
	assert.ok(!page.hasButton('Add a repeating meeting'));
	assert.ok(!page.hasButton('Add one-off meeting'));
});

/** The fixture's bundle with one whole-congregation weekly meeting whose brothers take turns. */
function wholeCongregationBundle(canManageAllGroups) {
	return bundle((value) => {
		const created = { ...fixture.wholeCongregation.saveArrangementCreate.response, id: 'fsm-arr-whole-1' };
		value.canManageAllGroups = canManageAllGroups;
		value.arrangements.push(created);
		value.meetings.push({
			...fixture.rotation.meetings[1],
			key: 'fsm-arr-whole-1|2027-01-17',
			arrangementId: 'fsm-arr-whole-1',
			date: '2027-01-17',
			groupId: 0,
			groupName: 'Whole congregation',
			startTime: '09:30'
		});
		return value;
	});
}

test('a Group Overseer sees whole-congregation meetings read-only and cannot choose the whole congregation', async (t) => {
	const page = await openPage(t, { pages: () => wholeCongregationBundle(false) });
	const text = page.mount.textContent;
	assert.match(text, /Whole congregation/);
	assert.match(text, /Taking turns: Alan Elder, Ben Servant, Carl Elder/);
	assert.match(text, new RegExp(`First turn on ${dateLabel('2027-01-17')}`));
	assert.ok(!page.hasButton('Edit: Every Sunday at 09:30, Whole congregation'));
	assert.ok(!page.hasButton('Retire: Every Sunday at 09:30, Whole congregation'));
	const sunday = `the Whole congregation meeting on ${dateLabel('2027-01-17')}`;
	assert.ok(!page.hasButton(`Change this date: ${sunday}`));
	assert.ok(!page.hasButton(`Cancel this date: ${sunday}`));
	assert.match(text, /Only the Coordinator, Service Overseer or Secretary can change it/);
	// His own group's meetings are still his to plan.
	assert.ok(page.hasButton(editSaturday));
	assert.ok(page.hasButton(retireSaturday));
	page.button('Add a repeating meeting').click();
	const options = [...page.dialog().querySelector('[name="groupId"]').options].map((option) => option.textContent);
	assert.deepEqual(options, ['Group 1']);
});

test('the meeting list shows the rotation’s brother and says when he is away', async (t) => {
	const page = await openPage(t, { pages: () => wholeCongregationBundle(true) });
	const sunday = `the Whole congregation meeting on ${dateLabel('2027-01-17')}`;
	const row = page.button(`Change this date: ${sunday}`).closest('tr');
	assert.match(row.textContent, /Ben Servant/);
	assert.ok(row.textContent.includes(fixture.wording.awayBadge));
	assert.doesNotMatch(page.button(`Change this date: the Group 1 meeting on ${dateLabel('2027-01-16')}`).closest('tr').textContent, /Away/);
	page.button(`Change this date: ${sunday}`).click();
	assert.match(page.dialog().textContent, /Ben Servant is away that day\. Choose another brother for this date\./);
	page.set(page.dialog().querySelector('[name="conductorParticipantId"]'), 'participant-elder-3');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { arrangementId: 'fsm-arr-whole-1', date: '2027-01-17', conductorParticipantId: 'participant-elder-3' });
});

test('a cancelled date shows no away warning for the brother whose turn it was', async (t) => {
	const page = await openPage(t, {
		pages: () => {
			const value = wholeCongregationBundle(true);
			const sunday = value.meetings.find((meeting) => meeting.date === '2027-01-17');
			Object.assign(sunday, { status: 'cancelled', changed: true, overrideId: 'fsm-ovr-whole-1', rowVersion: 1 });
			return value;
		}
	});
	const sunday = `the Whole congregation meeting on ${dateLabel('2027-01-17')}`;
	const row = page.button(`Restore ${sunday}`).closest('tr');
	assert.doesNotMatch(row.textContent, /Away/);
});

test('Change overseer on a repeating meeting: choose the date, then the brother, and only that is sent', async (t) => {
	const words = fixture.wording.changeOverseer;
	const { request, requestStored } = fixture.changeOverseer;
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			// The 23rd takes place as planned, and the 30th was already given to nobody.
			Object.assign(value.meetings[2], { status: 'scheduled', changed: false, overrideId: null, rowVersion: null, conductorAway: true });
			value.meetings.push({ ...value.meetings[0], key: 'fsm-arr-sat-1|2027-01-30', date: '2027-01-30', overrideId: 'fsm-ovr-9', rowVersion: 5, conductorParticipantId: null, conductorName: null });
			return value;
		})
	});
	page.button('Change overseer: Every Saturday at 08:30, Group 1').click();
	await waitFor(() => page.dialog() !== null, 'the dialog');
	const dialog = page.dialog();
	assert.equal(dialog.querySelector('h2').textContent, words.title);
	const date = dialog.querySelector('[name="date"]');
	assert.deepEqual([...date.options].map((option) => option.textContent), [
		`${dateLabel('2027-01-16')} — Alan Elder`,
		`${dateLabel('2027-01-23')} — Alan Elder (away)`,
		`${dateLabel('2027-01-30')} — nobody yet`
	], 'this meeting’s coming dates, without the one-off, each with who has it');
	assert.match(dialog.textContent, /Now: Alan Elder/);
	assert.ok(dialog.textContent.includes(words.explanation));
	const brothers = () => [...dialog.querySelectorAll('[name="conductorParticipantId"] option')].map((option) => option.value);
	assert.deepEqual(brothers(), ['', 'participant-servant-2', 'participant-elder-3'], 'the brother who has the date is not offered');

	page.button('Save', dialog).click();
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(page.writes().length, 0, 'nothing is sent without a brother');

	page.set(date, '1');
	assert.match(dialog.textContent, /Now: Alan Elder, who is away that day/);
	page.set(dialog.querySelector('[name="conductorParticipantId"]'), 'participant-elder-3');
	page.set(date, '2');
	assert.match(dialog.textContent, /Now: nobody yet/);
	assert.deepEqual(brothers(), ['', 'participant-elder-1', 'participant-servant-2', 'participant-elder-3']);
	page.set(date, '1');
	assert.equal(dialog.querySelector('[name="conductorParticipantId"]').value, 'participant-elder-3', 'another date keeps the brother chosen');
	page.button('Save', dialog).click();
	await waitFor(() => loads(page) === 3 && page.mount.querySelector('.notice-success'), 'the redrawn page');
	assert.equal(page.writes()[0].path, browserPath(routes.browserSaveDate));
	assert.deepEqual(page.writes()[0].body, request);
	assert.match(page.mount.querySelector('.notice-success').textContent, new RegExp(`Carl Elder takes the meeting on ${dateLabel('2027-01-23')}\\.`));

	// A date with a change of its own is addressed by that change.
	page.button(`Change overseer: the Group 1 meeting on ${dateLabel('2027-01-30')}`).click();
	assert.equal(page.dialog().querySelector('[name="date"]').value, '2', 'the date the button belongs to is chosen');
	page.set(page.dialog().querySelector('[name="conductorParticipantId"]'), 'participant-servant-2');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.deepEqual(page.writes()[1].body, { overrideId: 'fsm-ovr-9', rowVersion: 5, conductorParticipantId: 'participant-servant-2' });
	assert.deepEqual(Object.keys(page.writes()[1].body), Object.keys(requestStored));
});

test('Change overseer says that the order stays, is not on a cancelled or a Cart Witnessing date, and changes a one-off’s brother alone', async (t) => {
	const words = fixture.wording.changeOverseer;
	const page = await openPage(t, {
		pages: () => {
			const value = wholeCongregationBundle(true);
			value.arrangements.push({ ...value.arrangements[0], id: 'fsm-cart-1', type: 'cart_witnessing', conductorParticipantId: null, conductorName: null, startTime: '11:00' });
			value.meetings.push({ ...value.meetings[0], key: 'fsm-cart-1|2027-01-16', arrangementId: 'fsm-cart-1', type: 'cart_witnessing', conductorParticipantId: null, conductorName: null, startTime: '11:00' });
			return value;
		}
	});
	const sunday = `the Whole congregation meeting on ${dateLabel('2027-01-17')}`;
	page.button(`Change overseer: ${sunday}`).click();
	assert.ok(page.dialog().textContent.includes(words.explanationRotation));
	assert.match(page.dialog().textContent, /Now: Ben Servant, who is away that day/);
	page.button('Cancel', page.dialog()).click();

	const named = [...page.mount.querySelectorAll('button')].map((control) => control.getAttribute('aria-label') || '').filter((label) => label.startsWith('Change overseer'));
	assert.ok(!named.some((label) => label.includes('11:00')), 'Cart Witnessing has no conductor to change');
	assert.ok(!named.includes(`Change overseer: the Group 1 meeting on ${dateLabel('2027-01-23')}`), 'a cancelled date needs nobody');
	assert.equal(named.filter((label) => label.includes(dateLabel('2027-01-16'))).length, 1, 'the cart date of that day has no button');

	page.button(`Change overseer: the Group 1 meeting on ${dateLabel('2027-01-19')}`).click();
	assert.equal(page.dialog().querySelector('[name="date"]'), null);
	assert.ok(page.dialog().textContent.includes(words.explanationOneOff));
	page.set(page.dialog().querySelector('[name="conductorParticipantId"]'), 'participant-elder-1');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.writes().length === 1, 'the one-off save');
	assert.deepEqual(page.writes()[0].body, { overrideId: 'fsm-one-1', rowVersion: 1, conductorParticipantId: 'participant-elder-1' });
});

test('Change overseer starts at the first date that has not started, and keeps the date it was opened from', async (t) => {
	const { started, firstOffered } = fixture.changeOverseer.held;
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.meetings = Object.entries(started).map(([date, begun]) => ({ ...value.meetings[0], key: `fsm-arr-sat-1|${date}`, date, started: begun }));
			return value;
		})
	});
	const dates = () => [...page.dialog().querySelector('[name="date"]').options].map((option) => option.textContent);
	const named = (date) => `${dateLabel(date)} — Alan Elder`;
	page.button('Change overseer: Every Saturday at 08:30, Group 1').click();
	await waitFor(() => page.dialog() !== null, 'the dialog');
	assert.deepEqual(dates(), [named(firstOffered)]);
	page.set(page.dialog().querySelector('[name="conductorParticipantId"]'), 'participant-elder-3');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { arrangementId: 'fsm-arr-sat-1', date: firstOffered, conductorParticipantId: 'participant-elder-3' });

	// From this morning's own row, that date is there and chosen.
	await waitFor(() => page.dialog() === null && redrawn(page, 3), 'the redrawn page');
	page.button(`Change overseer: the Group 1 meeting on ${dateLabel('2027-01-16')}`).click();
	assert.deepEqual(dates(), Object.keys(started).map(named));
	assert.equal(page.dialog().querySelector('[name="date"]').value, '0');
});

test('Change overseer on a repeating meeting reads the meetings again, so one that began since is not offered', async (t) => {
	const { started, firstOffered } = fixture.changeOverseer.held;
	const saturday = 'Change overseer: Every Saturday at 08:30, Group 1';
	let begun = false;
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.meetings = Object.entries(started).map(([date, now]) => ({ ...value.meetings[0], key: `fsm-arr-sat-1|${date}`, date, started: begun && now }));
			return value;
		})
	});
	const offered = () => [...page.dialog().querySelector('[name="date"]').options].map((option) => option.textContent);

	// The page was loaded before the meeting; by now it has begun. Two taps open one dialog.
	begun = true;
	page.button(saturday).focus();
	page.button(saturday).click();
	page.button(saturday).click();
	await waitFor(() => page.dialog() !== null, 'the dialog');
	assert.deepEqual(offered(), [`${dateLabel(firstOffered)} \u2014 Alan Elder`]);
	assert.equal(loads(page), 2);
	page.button('Cancel', page.dialog()).click();
	assert.equal(page.dialog(), null);
	assert.equal(page.document.activeElement, page.button(saturday), 'the focus is back on its button');

	// Another dialog opened while they are read stays the only one.
	page.button(saturday).click();
	page.button('Add one-off meeting').click();
	const other = page.dialog();
	await waitFor(() => loads(page) === 3 && !page.button(saturday).hasAttribute('aria-busy'), 'the third load');
	assert.equal(page.document.querySelectorAll('.clm-dialog-backdrop').length, 1);
	assert.equal(page.dialog(), other);
});

test('Change overseer on a repeating meeting says so when the meetings can’t be read again', async (t) => {
	let down = false;
	const page = await openPage(t, {
		pages: () => {
			if (down) throw new Error('unreachable');
			return bundle();
		}
	});
	down = true;
	page.button('Change overseer: Every Saturday at 08:30, Group 1').click();
	await waitFor(() => page.mount.querySelector('.notice-error'), 'the message');
	assert.equal(page.dialog(), null, 'not the list from before');
	assert.ok(page.hasButton('Change overseer: Every Saturday at 08:30, Group 1'), 'the page stays');
});

test('Change overseer on a meeting with no date left says so and opens nothing', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			value.meetings = value.meetings.map((meeting) => ({ ...meeting, status: 'cancelled' }));
			return value;
		})
	});
	page.button('Change overseer: Every Saturday at 08:30, Group 1').click();
	await waitFor(() => page.document.body.textContent.includes(fixture.wording.changeOverseer.noDates), 'the message');
	assert.equal(page.dialog(), null);
});

test('Change overseer groups away brothers in a disabled optgroup and clears away selection on date switch without extra requests', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			Object.assign(value.meetings[2], { status: 'scheduled', changed: false, overrideId: null, rowVersion: null });
			value.candidates[1].awayDates = ['2027-01-16'];
			value.candidates[2].awayDates = ['2027-01-23'];
			return value;
		})
	});
	page.button('Change overseer: Every Saturday at 08:30, Group 1').click();
	await waitFor(() => page.dialog() !== null, 'the dialog');
	const dialog = page.dialog();
	const loadsBeforeSwitch = loads(page);
	const selectEl = dialog.querySelector('[name="conductorParticipantId"]');
	const awayGroup = () => [...selectEl.querySelectorAll('optgroup')].find((g) => g.label === 'Away on this date');
	assert.ok(awayGroup(), 'disabled Away on this date optgroup is shown');
	assert.equal(awayGroup().disabled, true);
	assert.deepEqual(
		[...awayGroup().querySelectorAll('option')].map((o) => [o.value, o.disabled, o.textContent.endsWith(' (away)')]),
		[['participant-servant-2', true, true]]
	);
	// Carl Elder is available on 2027-01-16; select him, then switch to 2027-01-23 where he is away.
	page.set(selectEl, 'participant-elder-3');
	assert.equal(selectEl.value, 'participant-elder-3');
	page.set(dialog.querySelector('[name="date"]'), '1');
	assert.equal(loads(page), loadsBeforeSwitch, 'switching dates makes zero extra API calls');
	assert.equal(selectEl.value, '', 'previously selected brother who is away on the new date is cleared');
	assert.deepEqual(
		[...awayGroup().querySelectorAll('option')].map((o) => [o.value, o.disabled, o.textContent.endsWith(' (away)')]),
		[['participant-elder-3', true, true]]
	);
	const benOption = [...selectEl.options].find((o) => o.value === 'participant-servant-2');
	assert.equal(benOption.disabled, false, 'Ben Servant moves back into the selectable list on 2027-01-23');
});

test('adds a whole-congregation weekly meeting whose brothers take turns, with the contract’s body', async (t) => {
	const page = await openPage(t, { pages: () => bundle((value) => ({ ...value, canManageAllGroups: true })), write: () => json(fixture.wholeCongregation.saveArrangementCreate.response) });
	page.button('Add a repeating meeting').click();
	const dialog = page.dialog();
	const group = dialog.querySelector('[name="groupId"]');
	assert.deepEqual([...group.options].map((option) => [option.value, option.textContent]), [['0', 'Whole congregation'], ['1', 'Group 1']]);
	page.set(group, '0');
	page.set(dialog.querySelector('[name="weekday"]'), '7');
	page.set(dialog.querySelector('[name="startTime"]'), '09:30');
	page.set(dialog.querySelector('[name="locationLabel"]'), 'Kingdom Hall');
	const turns = dialog.querySelector('input[name="conductorMode"][value="turns"]');
	turns.checked = true;
	turns.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	const firstTurn = dialog.querySelector('[name="rotationStartDate"]');
	assert.equal(firstTurn.value, '2027-01-17', 'the first turn defaults to the next meeting');
	const add = dialog.querySelector('[name="conductorRotationCandidate"]');
	for (const id of fixture.wholeCongregation.saveArrangementCreate.request.conductorRotation) {
		page.set(add, id);
		page.button('Add brother', dialog).click();
	}
	assert.deepEqual(
		[...dialog.querySelectorAll('.clm-rotation-row')].map((entry) => entry.dataset.rotationParticipantId),
		fixture.wholeCongregation.saveArrangementCreate.request.conductorRotation
	);
	// Moving one down and back up keeps the order.
	assertButtonsLabelInName(dialog, 'conductor rotation dialog');
	page.button('Move down: Alan Elder', dialog).click();
	page.button('Move up: Alan Elder', dialog).click();
	assert.equal(page.document.activeElement, page.button('Move down: Alan Elder', dialog), 'the keyboard stays with the brother who was moved');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');

	const [write] = page.writes();
	assert.deepEqual(write.body, {
		...fixture.wholeCongregation.saveArrangementCreate.request,
		rotationStartDate: fixture.wholeCongregation.saveArrangementCreate.response.rotationStartDate
	});
	for (const key of Object.keys(write.body)) assert.ok(routes.saveArrangement.bodyKeys.includes(key), key);
});

test('taking turns needs two brothers and a first turn on the meeting’s day', async (t) => {
	const page = await openPage(t);
	page.button(editSaturday).click();
	const dialog = page.dialog();
	const turns = dialog.querySelector('input[name="conductorMode"][value="turns"]');
	turns.checked = true;
	turns.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	const submit = async () => {
		dialog.querySelector('.clm-dialog-error')?.remove();
		page.button('Save', dialog).click();
		await waitFor(() => dialog.querySelector('.clm-dialog-error'), 'the dialog error');
		return dialog.querySelector('.clm-dialog-error').textContent;
	};
	page.set(dialog.querySelector('[name="conductorRotationCandidate"]'), 'participant-elder-1');
	page.button('Add brother', dialog).click();
	assert.match(await submit(), /Choose 2 to 12 brothers to take turns\./);
	page.set(dialog.querySelector('[name="conductorRotationCandidate"]'), 'participant-servant-2');
	page.button('Add brother', dialog).click();
	page.set(dialog.querySelector('[name="rotationStartDate"]'), '2027-01-17');
	assert.equal(await submit(), 'The first turn must be on a Saturday.');
	assert.equal(page.writes().length, 0);

	page.set(dialog.querySelector('[name="rotationStartDate"]'), fixture.rotation.saveArrangementRotation.request.rotationStartDate);
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, fixture.rotation.saveArrangementRotation.request);
});

test('choosing one brother again ends the turns', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			Object.assign(value.arrangements[0], {
				conductorParticipantId: null,
				conductorName: null,
				conductorRotation: [
					{ participantId: 'participant-elder-1', name: 'Alan Elder' },
					{ participantId: 'participant-servant-2', name: 'Ben Servant' }
				],
				rotationStartDate: '2027-01-16'
			});
			return value;
		})
	});
	assert.match(page.mount.textContent, /Taking turns: Alan Elder, Ben Servant/);
	page.button(editSaturday).click();
	const dialog = page.dialog();
	assert.equal(dialog.querySelector('input[name="conductorMode"][value="turns"]').checked, true);
	// Saving the turns unchanged sends nothing.
	page.button('Save', dialog).click();
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 0);

	page.button(editSaturday).click();
	const again = page.dialog();
	const one = again.querySelector('input[name="conductorMode"][value="one"]');
	one.checked = true;
	one.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	page.set(again.querySelector('[name="conductorParticipantId"]'), 'participant-elder-3');
	page.button('Save', again).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'fsm-arr-sat-1', rowVersion: 3, conductorParticipantId: 'participant-elder-3' });
});

// ---- Meeting types, monthly meetings and the PDF (plugin 0.1.219) ------------------------

const wording = fixture.wording;
const fill = (template, values) => template.replace(/\{(\w+)\}/g, (whole, key) => (Object.hasOwn(values, key) ? values[key] : whole));

/** The fixture's bundle with its monthly Afternoon Witnessing meeting and a weekly Cart Witnessing one. */
function typesBundle() {
	return bundle((value) => {
		value.canManageAllGroups = true;
		value.arrangements.push({ ...fixture.monthly.saveArrangementCreate.response, id: 'fsm-arr-month-1' });
		value.arrangements.push({ ...fixture.types.saveCartCreate.response, id: 'fsm-arr-cart-1' });
		value.meetings.push(structuredClone(fixture.monthly.meeting));
		value.meetings.push({
			...fixture.bundle.meetings[0],
			key: 'fsm-arr-cart-1|2027-01-16',
			arrangementId: 'fsm-arr-cart-1',
			startTime: '09:00',
			locationLabel: 'Main Road shops',
			conductorParticipantId: null,
			conductorName: null,
			locationNotes: null,
			type: 'cart_witnessing'
		});
		return value;
	});
}

/** The fixture's weekly meeting with two brothers taking turns from 16 January. */
function rotatingBundle() {
	return bundle((value) => {
		Object.assign(value.arrangements[0], {
			conductorParticipantId: null,
			conductorName: null,
			conductorRotation: [
				{ participantId: 'participant-elder-1', name: 'Alan Elder' },
				{ participantId: 'participant-servant-2', name: 'Ben Servant' }
			],
			rotationStartDate: '2027-01-16'
		});
		return value;
	});
}

const fieldOf = (dialog, name) => dialog.querySelector(`[name="${name}"]`);
const isHidden = (control) => control.closest('[hidden]') !== null;
const optionsOf = (control) => [...control.options].map((option) => [option.value, option.textContent]);
const dialogError = async (page, dialog) => {
	dialog.querySelector('.clm-dialog-error')?.remove();
	page.button('Save', dialog).click();
	await waitFor(() => dialog.querySelector('.clm-dialog-error'), 'the dialog error');
	return dialog.querySelector('.clm-dialog-error').textContent;
};

test('what this page says with the Android app is the contract’s wording, word for word', async (t) => {
	const hooks = {};
	await openPage(t, { hooks });
	const shown = hooks.fieldServiceWording;
	const compared = [];
	const walk = (console, contract, path) => {
		for (const [key, value] of Object.entries(console)) {
			const at = [...path, key].join('.');
			assert.ok(Object.hasOwn(contract, key), `the contract has no wording.${at}`);
			if (value && typeof value === 'object' && !Array.isArray(value)) walk(value, contract[key], [...path, key]);
			else {
				// The page's arrays belong to its own window, so they are copied before comparing.
				assert.deepEqual(Array.isArray(value) ? [...value] : value, contract[key], `wording.${at}`);
				compared.push(at);
			}
		}
	};
	walk(shown, wording, []);
	// Every row of the contract is on this page, except the two that are not this page's.
	const rows = [];
	const list = (contract, path) => {
		for (const [key, value] of Object.entries(contract)) {
			if (key === '_comment') continue;
			if (value && typeof value === 'object' && !Array.isArray(value)) list(value, [...path, key]);
			else rows.push([...path, key].join('.'));
		}
	};
	list(wording, []);
	assert.deepEqual(rows.filter((row) => !compared.includes(row)).sort(), ['export.action.android', 'tooMany']);
	assert.ok(compared.length >= 105, `${compared.length} texts were compared`);
	const groupTurnRows = Object.keys(wording.groupTurns).filter((key) => key !== '_comment');
	assert.ok(groupTurnRows.length >= 40);
	assert.deepEqual(compared.filter((at) => at.startsWith('groupTurns.')).sort(), groupTurnRows.map((key) => `groupTurns.${key}`).sort());
	assert.deepEqual(Object.fromEntries(hooks.fieldServiceTypes), fixture.types.labels);
	assert.deepEqual(Array.from(hooks.fieldServiceTypes, ([type]) => type), fixture.limits.types, 'the headings follow the types order');
	assert.deepEqual(Object.fromEntries(Array.from(hooks.fieldServiceMonthWeeks, ([week, label]) => [String(week), label])), fixture.monthly.monthWeekLabels);
	// The placeholders are filled in as the contract describes them.
	assert.equal(hooks.fieldServiceRepeatLabel({ repeat: 'weekly', weekday: 6 }), 'Every Saturday');
	assert.equal(hooks.fieldServiceRepeatLabel({ repeat: 'monthly', weekday: 6, monthWeek: 1 }), 'First Saturday of the month');
	assert.equal(hooks.fieldServiceRepeatLabel({ repeat: 'monthly', weekday: 7, monthWeek: 5 }), 'Last Sunday of the month');
	assert.equal(hooks.fieldServiceRepeatLabel({ repeat: 'monthly', weekday: 6, monthWeek: 9 }), 'Every Saturday', 'a monthly meeting without a week 1 to 5 is read as weekly');
	assert.equal(hooks.fieldServiceFirstTurnProblem({ repeat: 'weekly', weekday: 6, monthWeek: null }, '2027-01-17'), 'The first turn must be on a Saturday.');
	assert.equal(hooks.fieldServiceFirstTurnProblem({ repeat: 'monthly', weekday: 6, monthWeek: 1 }, '2027-02-13'), 'The first turn must be on the first Saturday of a month.');
	assert.equal(hooks.fieldServiceFirstTurnProblem({ repeat: 'monthly', weekday: 5, monthWeek: 5 }, '2027-01-22'), 'The first turn must be on the last Friday of a month.');
	assert.equal(hooks.fieldServiceConsoleWording.phonesNeedNewApp, 'Phones need app 0.59.0 or later to manage monthly meetings and to show the type.');
	assert.equal(hooks.fieldServiceConsoleWording.phonesNeedGroupTurns, 'Phones need app 0.98.0 or later to manage groups that take turns.');
});

test('the console’s dates of a monthly meeting are the contract’s, vector by vector', async (t) => {
	const hooks = {};
	await openPage(t, { hooks });
	const patternOf = (vector) => ({ repeat: vector.repeat, weekday: vector.weekday, monthWeek: vector.monthWeek });
	const shift = (value, days) => {
		const [year, month, day] = value.split('-').map(Number);
		return new Date(Date.UTC(year, month - 1, day + days)).toISOString().slice(0, 10);
	};
	assert.ok(fixture.monthly.occurrences.length >= 14);
	for (const [index, vector] of fixture.monthly.occurrences.entries()) {
		const pattern = patternOf(vector);
		// Walking from one meeting to the next gives the contract's dates...
		const dates = [];
		for (let date = hooks.fieldServiceNextOccurrence(pattern, vector.from); date && date <= vector.to; date = hooks.fieldServiceNextOccurrence(pattern, shift(date, 1))) {
			dates.push(date);
			assert.ok(dates.length <= 200, 'the walk ends');
		}
		assert.deepEqual(dates, vector.dates, `occurrences[${index}]`);
		// ...and the first-turn check accepts exactly those days of the range.
		for (let date = vector.from; date <= vector.to; date = shift(date, 1)) {
			const listed = vector.dates.includes(date);
			assert.equal(hooks.fieldServiceIsOccurrence(pattern, date), listed, `occurrences[${index}] ${date}`);
			assert.equal(hooks.fieldServiceFirstTurnProblem(pattern, date) === '', listed, `occurrences[${index}] ${date} as a first turn`);
		}
	}
	for (const [index, vector] of fixture.monthly.next.entries()) {
		assert.equal(hooks.fieldServiceNextOccurrence(patternOf(vector), vector.from), vector.date, `next[${index}]`);
	}
	const first = fixture.monthly.firstTurnDefault;
	assert.equal(hooks.fieldServiceNextOccurrence(patternOf(first), first.today), first.rotationStartDate);
	// A first turn in a turns vector is itself a date of the meeting.
	for (const vector of fixture.monthly.turns) assert.equal(hooks.fieldServiceIsOccurrence(patternOf(vector), vector.rotationStartDate), true);
	// An incomplete pattern has no dates rather than a wrong one.
	assert.equal(hooks.fieldServiceNextOccurrence({ repeat: 'monthly', weekday: 6, monthWeek: null }, '2027-01-11'), '');
	assert.equal(hooks.fieldServiceNextOccurrence({ repeat: 'weekly', weekday: 0, monthWeek: null }, '2027-01-11'), '');
	assert.equal(hooks.fieldServiceIsOccurrence({ repeat: 'monthly', weekday: 6, monthWeek: 6 }, '2027-02-06'), false);
});

test('the repeating meetings are listed under the three types, and the dated list says each date’s type and repeat', async (t) => {
	const page = await openPage(t, { pages: () => typesBundle() });
	assert.deepEqual([...page.mount.querySelectorAll('h3')].map((heading) => heading.textContent), [wording.repeatingHeading, 'The next six weeks']);
	const headings = [...page.mount.querySelectorAll('h4')];
	assert.deepEqual(headings.map((heading) => heading.textContent), Object.values(fixture.types.labels));
	assert.match(page.mount.querySelector('p.clm-muted').textContent, /Phones need app 0\.59\.0 or later to manage monthly meetings and to show the type\.$/);
	const section = (label) => headings.find((heading) => heading.textContent === label).nextElementSibling;
	const headers = (label) => [...section(label).querySelectorAll('th')].map((header) => header.textContent);

	assert.deepEqual(headers('Midweek'), ['Group', 'Repeats', 'Time', 'Location', 'Conductor', 'Actions']);
	assert.deepEqual(headers('Cart Witnessing'), ['Group', 'Repeats', 'Time', 'Location', 'Actions'], 'Cart Witnessing has no conductor column');
	assert.deepEqual(headers('Afternoon Witnessing'), ['Group', 'Repeats', 'Time', 'Location', 'Conductor', 'Actions']);
	assert.match(section('Midweek').textContent, /Group 1Every Saturday08:30/);
	assert.match(section('Cart Witnessing').textContent, /Group 1Every Saturday09:00Main Road shops/);
	assert.doesNotMatch(section('Cart Witnessing').textContent, /No conductor/);
	const afternoon = section('Afternoon Witnessing').textContent;
	assert.match(afternoon, /Whole congregationFirst Saturday of the month14:00Kingdom Hall/);
	assert.match(afternoon, /Taking turns: Alan Elder, Ben Servant, Carl Elder/);
	assert.ok(afternoon.includes(fill(wording.rotationLine.monthly, { date: dateLabel('2027-02-06') })), 'the first turn and "one each month"');
	assert.ok(page.hasButton('Edit: First Saturday of the month at 14:00, Whole congregation'));
	assert.ok(page.hasButton('Retire: Every Saturday at 09:00, Group 1'));

	// The dated list is one list in date order, with a Type column.
	const dated = [...page.mount.querySelectorAll('table')].at(-1);
	assert.deepEqual([...dated.querySelectorAll('th')].map((header) => header.textContent), ['Date', 'Time', 'Type', 'Group', 'Location', 'Conductor', 'Status', 'Actions']);
	const rowOf = (name) => page.button(name).closest('tr');
	const cells = (row) => [...row.querySelectorAll('td')].map((cell) => cell.textContent);
	const monthly = cells(rowOf(`Change this date: the Whole congregation meeting on ${dateLabel('2027-02-06')}`));
	assert.deepEqual([monthly[2], monthly[3], monthly[5], monthly[6]], ['Afternoon Witnessing', 'Whole congregation', 'Alan Elder', 'Monthly']);
	const [weekly, cart] = [...dated.querySelectorAll('tbody tr')].filter((row) => row.textContent.includes(dateLabel('2027-01-16'))).map(cells);
	assert.deepEqual([weekly[2], weekly[5], weekly[6]], ['Midweek', 'Alan Elder', 'Weekly']);
	assert.deepEqual([cart[1], cart[2], cart[5], cart[6]], ['09:00', 'Cart Witnessing', '—', 'Weekly'], 'a cart date shows a dash where a conductor would be');
	assert.match(cells(rowOf(`Remove the Group 1 meeting on ${dateLabel('2027-01-19')}`))[6], /One-off/);
});

test('a type with no repeating meeting says "None yet.", and a bundle from before the types reads as Midweek and weekly', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			for (const row of [...value.arrangements, ...value.meetings]) {
				delete row.type;
				delete row.repeat;
				delete row.monthWeek;
			}
			return value;
		})
	});
	const headings = [...page.mount.querySelectorAll('h4')];
	assert.deepEqual(headings.map((heading) => heading.nextElementSibling.textContent === wording.emptySection), [false, true, true]);
	assert.ok(page.hasButton('Edit: Every Saturday at 08:30, Group 1'));
	const row = page.button(`Change this date: the Group 1 meeting on ${dateLabel('2027-01-16')}`).closest('tr');
	assert.match(row.textContent, /Midweek/);
	assert.match(row.textContent, /Weekly/);
	assert.match(page.button(`Remove the Group 1 meeting on ${dateLabel('2027-01-19')}`).closest('tr').textContent, /MidweekGroup 1/);
});

test('adds a monthly meeting whose brothers take turns, with the contract’s body', async (t) => {
	const example = fixture.monthly.saveArrangementCreate;
	const page = await openPage(t, { pages: () => bundle((value) => ({ ...value, canManageAllGroups: true })), write: () => json(example.response) });
	page.button(wording.addRepeating).click();
	const dialog = page.dialog();
	assert.equal(dialog.querySelector('h2').textContent, wording.addRepeating);
	assert.deepEqual(
		[...dialog.querySelectorAll('.clm-form-grid')[0].querySelectorAll('.clm-field > span')].map((label) => label.textContent),
		['Type', 'Group', 'Repeats', 'Week of the month', 'Day', 'Start time', 'Location (required)']
	);
	assert.deepEqual(optionsOf(fieldOf(dialog, 'type')), Object.entries(fixture.types.labels));
	assert.equal(fieldOf(dialog, 'type').value, fixture.types.default, 'a new meeting is Midweek');
	assert.deepEqual(optionsOf(fieldOf(dialog, 'repeat')), Object.entries(wording.repeats));
	assert.equal(fieldOf(dialog, 'repeat').value, 'weekly');
	const week = fieldOf(dialog, 'monthWeek');
	assert.equal(isHidden(week), true, 'the week of the month is shown only for Monthly');

	page.set(fieldOf(dialog, 'type'), example.request.type);
	page.set(fieldOf(dialog, 'groupId'), '0');
	page.set(fieldOf(dialog, 'repeat'), 'monthly');
	assert.equal(isHidden(week), false);
	assert.deepEqual(optionsOf(week), Object.entries(fixture.monthly.monthWeekLabels));
	assert.equal(week.value, '1', 'First is chosen as soon as Monthly is');
	page.set(fieldOf(dialog, 'weekday'), '6');
	page.set(fieldOf(dialog, 'startTime'), '14:00');
	page.set(fieldOf(dialog, 'locationLabel'), 'Kingdom Hall');
	const turns = dialog.querySelector('input[name="conductorMode"][value="turns"]');
	turns.checked = true;
	turns.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	assert.equal(fieldOf(dialog, 'rotationStartDate').value, fixture.monthly.firstTurnDefault.rotationStartDate, 'the first turn is the next first Saturday');
	assert.ok(dialog.textContent.includes(wording.rotationExplanation.monthly));
	assert.ok(!dialog.textContent.includes(wording.rotationExplanation.weekly));
	for (const id of example.request.conductorRotation) {
		page.set(fieldOf(dialog, 'conductorRotationCandidate'), id);
		page.button('Add brother', dialog).click();
	}
	// A first turn on another Saturday is refused before anything is sent.
	page.set(fieldOf(dialog, 'rotationStartDate'), '2027-02-13');
	assert.equal(await dialogError(page, dialog), fill(wording.firstTurnProblem.monthly, { position: 'first', weekday: 'Saturday' }));
	assert.equal(page.writes().length, 0);
	page.set(fieldOf(dialog, 'rotationStartDate'), example.response.rotationStartDate);
	page.button('Save', dialog).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');

	const [write] = page.writes();
	assert.deepEqual(write.body, { ...example.request, rotationStartDate: example.response.rotationStartDate });
	for (const key of Object.keys(write.body)) assert.ok(routes.saveArrangement.bodyKeys.includes(key), key);
	assert.equal(page.mount.querySelector('.notice-success p').textContent, wording.added.monthly);
});

test('a new Midweek weekly meeting is sent without type and repeat, as every app sends it', async (t) => {
	const page = await openPage(t, { write: () => json(fixture.saveArrangementCreate.response) });
	page.button(wording.addRepeating).click();
	const dialog = page.dialog();
	// Looking at Monthly and at another type, and going back, leaves a plain weekly Midweek meeting.
	page.set(fieldOf(dialog, 'repeat'), 'monthly');
	page.set(fieldOf(dialog, 'monthWeek'), '3');
	page.set(fieldOf(dialog, 'repeat'), 'weekly');
	page.set(fieldOf(dialog, 'type'), 'afternoon_witnessing');
	page.set(fieldOf(dialog, 'type'), 'midweek');
	page.set(fieldOf(dialog, 'weekday'), '3');
	page.set(fieldOf(dialog, 'startTime'), '09:15');
	page.set(fieldOf(dialog, 'locationLabel'), 'Kingdom Hall');
	page.set(fieldOf(dialog, 'conductorParticipantId'), 'participant-servant-2');
	page.button('Save', dialog).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');

	const [write] = page.writes();
	assert.deepEqual(write.body, fixture.saveArrangementCreate.request);
	for (const key of ['type', 'repeat', 'monthWeek']) assert.ok(!(key in write.body), `${key} is not sent for a Midweek weekly meeting`);
	assert.equal(page.mount.querySelector('.notice-success p').textContent, wording.added.weekly);
	// The week chosen while Monthly was shown comes back with Monthly.
	page.button(wording.addRepeating).click();
	const again = page.dialog();
	page.set(fieldOf(again, 'repeat'), 'monthly');
	page.set(fieldOf(again, 'monthWeek'), '3');
	page.set(fieldOf(again, 'repeat'), 'weekly');
	page.set(fieldOf(again, 'repeat'), 'monthly');
	assert.equal(fieldOf(again, 'monthWeek').value, '3');
});

test('adds a Cart Witnessing meeting with the contract’s body: no conductor, and no whole congregation', async (t) => {
	const example = fixture.types.saveCartCreate;
	const page = await openPage(t, { pages: () => bundle((value) => ({ ...value, canManageAllGroups: true })), write: () => json(example.response) });
	page.button(wording.addRepeating).click();
	const dialog = page.dialog();
	const conductor = dialog.querySelector('select[name="conductorParticipantId"]');
	assert.deepEqual(optionsOf(fieldOf(dialog, 'groupId')), [['0', 'Whole congregation'], ['1', 'Group 1']]);
	assert.equal(isHidden(conductor), false);
	assert.ok(![...dialog.querySelectorAll('p')].some((line) => line.textContent === wording.cartLine && !isHidden(line)));
	// A conductor chosen before the type is not sent for a cart meeting.
	page.set(conductor, 'participant-elder-1');
	page.set(fieldOf(dialog, 'type'), example.request.type);

	assert.deepEqual(optionsOf(fieldOf(dialog, 'groupId')), [['1', 'Group 1']], '"Whole congregation" is not offered for Cart Witnessing');
	assert.equal(isHidden(conductor), true);
	assert.equal(isHidden(dialog.querySelector('input[name="conductorMode"]')), true);
	assert.equal(isHidden(fieldOf(dialog, 'rotationStartDate')), true);
	assert.ok([...dialog.querySelectorAll('p')].some((line) => line.textContent === wording.cartLine && !isHidden(line)), 'the cart line is shown instead');
	page.set(fieldOf(dialog, 'weekday'), String(example.request.weekday));
	page.set(fieldOf(dialog, 'startTime'), example.request.startTime);
	page.set(fieldOf(dialog, 'locationLabel'), example.request.locationLabel);
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');

	assert.deepEqual(page.writes()[0].body, example.request);
	for (const key of ['conductorParticipantId', 'conductorRotation', 'rotationStartDate', 'repeat']) assert.ok(!(key in page.writes()[0].body), key);
});

test('a whole-congregation meeting switched to Cart Witnessing shows no group, is never moved unasked, and gets its group back with another type', async (t) => {
	const page = await openPage(t, { pages: () => wholeCongregationBundle(true), write: () => json(fixture.types.saveCartCreate.response) });
	page.button('Edit: Every Sunday at 09:30, Whole congregation').click();
	const dialog = page.dialog();
	const group = fieldOf(dialog, 'groupId');
	const type = fieldOf(dialog, 'type');
	assert.equal(dialog.querySelector('h2').textContent, wording.editTitle.weekly);
	assert.equal(group.value, '0');

	page.set(type, 'cart_witnessing');
	assert.deepEqual(optionsOf(group), [['', 'Choose a group'], ['1', 'Group 1']]);
	assert.equal(group.value, '', 'no group is chosen: it is not moved to Group 1');
	assert.equal(group.required, false, 'so the page can say why, in its own words');
	assert.equal(await dialogError(page, dialog), wording.cartGroupProblem);
	assert.equal(page.writes().length, 0);

	// Another type offers "Whole congregation" again and chooses it again.
	page.set(type, 'afternoon_witnessing');
	assert.deepEqual(optionsOf(group), [['0', 'Whole congregation'], ['1', 'Group 1']]);
	assert.equal(group.value, '0');
	assert.equal(group.required, true);
	page.set(type, 'midweek');
	dialog.querySelector('.clm-dialog-error')?.remove();
	page.button('Save', dialog).click();
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 0, 'choosing a type by mistake and going back changes nothing');
	assert.match(page.mount.textContent, /Nothing was changed/);

	// With a group chosen it is saved as Cart Witnessing: the type and the group, and no conductor key.
	page.button('Edit: Every Sunday at 09:30, Whole congregation').click();
	const again = page.dialog();
	page.set(fieldOf(again, 'type'), 'cart_witnessing');
	page.set(fieldOf(again, 'groupId'), '1');
	// A group chosen meanwhile stays when the type changes again.
	page.set(fieldOf(again, 'type'), 'midweek');
	assert.equal(fieldOf(again, 'groupId').value, '1');
	page.set(fieldOf(again, 'type'), 'cart_witnessing');
	assert.deepEqual(optionsOf(fieldOf(again, 'groupId')), [['1', 'Group 1']]);
	page.button('Save', again).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'fsm-arr-whole-1', rowVersion: 1, type: 'cart_witnessing', groupId: 1 });
});

test('choosing Cart Witnessing and going back keeps the conductor and sends nothing about him', async (t) => {
	const page = await openPage(t, { write: () => json(fixture.saveArrangementCreate.response) });
	page.button('Edit: Every Saturday at 08:30, Group 1').click();
	const dialog = page.dialog();
	const conductor = dialog.querySelector('select[name="conductorParticipantId"]');
	assert.equal(conductor.value, 'participant-elder-1');
	page.set(fieldOf(dialog, 'type'), 'cart_witnessing');
	assert.equal(isHidden(conductor), true);
	page.set(fieldOf(dialog, 'type'), 'midweek');
	assert.equal(isHidden(conductor), false);
	assert.equal(conductor.value, 'participant-elder-1', 'the hidden control kept its value');
	page.set(fieldOf(dialog, 'startTime'), '09:00');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, fixture.saveArrangementUpdate.request, 'the time only');

	// Saved as Cart Witnessing it sends the type alone: WordPress clears the conductor.
	await waitFor(() => redrawn(page, 2) && page.dialog() === null, 'the redrawn page');
	page.button('Edit: Every Saturday at 08:30, Group 1').click();
	page.set(fieldOf(page.dialog(), 'type'), 'cart_witnessing');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.deepEqual(page.writes()[1].body, { id: 'fsm-arr-sat-1', rowVersion: 3, type: 'cart_witnessing' });
});

test('looking at Monthly or at another day and going back changes nothing and sends no rotation', async (t) => {
	const page = await openPage(t, { pages: () => rotatingBundle(), write: () => json(fixture.saveArrangementCreate.response) });
	const edit = 'Edit: Every Saturday at 08:30, Group 1';
	assert.ok(page.mount.textContent.includes(fill(wording.rotationLine.weekly, { date: dateLabel('2027-01-16') })));

	page.button(edit).click();
	let dialog = page.dialog();
	const firstTurn = () => fieldOf(dialog, 'rotationStartDate');
	assert.equal(firstTurn().value, '2027-01-16');
	assert.ok(dialog.textContent.includes(wording.rotationExplanation.weekly));
	page.set(fieldOf(dialog, 'repeat'), 'monthly');
	assert.equal(firstTurn().value, '2027-02-06', 'the next first Saturday is filled in');
	assert.ok(dialog.textContent.includes(wording.rotationExplanation.monthly));
	page.set(fieldOf(dialog, 'monthWeek'), '5');
	assert.equal(firstTurn().value, '2027-01-30', 'the last Saturday of January');
	page.set(fieldOf(dialog, 'monthWeek'), '1');
	page.set(fieldOf(dialog, 'repeat'), 'weekly');
	assert.equal(firstTurn().value, '2027-01-16', 'the stored first turn is put back');
	page.button('Save', dialog).click();
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 0);
	assert.match(page.mount.textContent, /Nothing was changed/);

	// The same for the day.
	page.button(edit).click();
	dialog = page.dialog();
	page.set(fieldOf(dialog, 'weekday'), '7');
	assert.equal(firstTurn().value, '2027-01-17');
	page.set(fieldOf(dialog, 'weekday'), '6');
	assert.equal(firstTurn().value, '2027-01-16');
	page.button('Save', dialog).click();
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 0);

	// Left on Monthly with the first turn untouched, the brothers' turns are left to WordPress.
	page.button(edit).click();
	dialog = page.dialog();
	assert.equal(dialog.querySelector('h2').textContent, wording.editTitle.weekly);
	page.set(fieldOf(dialog, 'repeat'), 'monthly');
	assert.equal(dialog.querySelector('h2').textContent, wording.editTitle.weekly, 'the title follows the stored repeat');
	page.button('Save', dialog).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');
	const request = fixture.monthly.patternChangeKeepsFittingDates.request;
	assert.deepEqual(page.writes()[0].body, { ...request, rowVersion: 3 });
	assert.equal(page.mount.querySelector('.notice-success p').textContent, wording.saved.monthly, 'the notice names the repeat as saved');

	// A first turn chosen by hand is sent, with the list.
	page.button(edit).click();
	dialog = page.dialog();
	page.set(fieldOf(dialog, 'repeat'), 'monthly');
	page.set(firstTurn(), '2027-03-06');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.deepEqual(page.writes()[1].body, {
		...request,
		rowVersion: 3,
		conductorRotation: ['participant-elder-1', 'participant-servant-2'],
		rotationStartDate: '2027-03-06'
	});
});

test('a monthly meeting opens with its week, and going back to Weekly sends repeat weekly and no week', async (t) => {
	const page = await openPage(t, { pages: () => typesBundle(), write: () => json(fixture.saveArrangementCreate.response) });
	const edit = 'Edit: First Saturday of the month at 14:00, Whole congregation';
	page.button(edit).click();
	let dialog = page.dialog();
	assert.equal(dialog.querySelector('h2').textContent, wording.editTitle.monthly);
	assert.deepEqual([fieldOf(dialog, 'type').value, fieldOf(dialog, 'repeat').value, fieldOf(dialog, 'monthWeek').value, fieldOf(dialog, 'weekday').value], ['afternoon_witnessing', 'monthly', '1', '6']);
	assert.equal(isHidden(fieldOf(dialog, 'monthWeek')), false);
	assert.equal(fieldOf(dialog, 'rotationStartDate').value, '2027-02-06');
	page.button('Save', dialog).click();
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 0, 'opened and saved unchanged');

	page.button(edit).click();
	dialog = page.dialog();
	page.set(fieldOf(dialog, 'repeat'), 'weekly');
	assert.equal(isHidden(fieldOf(dialog, 'monthWeek')), true);
	assert.equal(fieldOf(dialog, 'rotationStartDate').value, '2027-01-16', 'the next Saturday');
	page.button('Save', dialog).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');
	assert.deepEqual(page.writes()[0].body, { id: 'fsm-arr-month-1', rowVersion: 1, repeat: 'weekly', monthWeek: null });
	assert.equal(page.mount.querySelector('.notice-success p').textContent, wording.saved.weekly);

	// Another week of the month sends the week alone.
	page.button(edit).click();
	dialog = page.dialog();
	page.set(fieldOf(dialog, 'monthWeek'), '5');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.deepEqual(page.writes()[1].body, { id: 'fsm-arr-month-1', rowVersion: 1, monthWeek: 5 });
});

test('retiring asks with the contract’s question, names the meeting, and says what goes', async (t) => {
	const page = await openPage(t, { pages: () => typesBundle() });
	page.answerConfirm(false);
	page.button('Retire: Every Saturday at 08:30, Group 1').click();
	await waitFor(() => page.confirms.length === 1 && !page.dialog(), 'the weekly retire dialog');
	page.button('Retire: First Saturday of the month at 14:00, Whole congregation').click();
	await waitFor(() => page.confirms.length === 2 && !page.dialog(), 'the monthly retire dialog');
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.deepEqual(page.confirms, [
		[wording.retireQuestion.weekly, 'Every Saturday at 08:30 · Group 1', wording.retireExplanation].join('\n'),
		[wording.retireQuestion.monthly, 'First Saturday of the month at 14:00 · Whole congregation', wording.retireExplanation].join('\n')
	]);
	assert.equal(page.writes().length, 0);

	page.answerConfirm(true);
	page.button('Retire: First Saturday of the month at 14:00, Whole congregation').click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');
	assert.equal(page.writes()[0].path, browserPath(routes.browserRetireArrangement).replace('{id}', 'fsm-arr-month-1'));
	assert.deepEqual(page.writes()[0].body, { rowVersion: 1 });
	assert.equal(page.mount.querySelector('.notice-success p').textContent, wording.retired.monthly);
});

test('a changed date goes "Back to weekly" or "Back to monthly", and a cart date’s wording leaves the conductor out', async (t) => {
	const page = await openPage(t, {
		write: () => json(fixture.restoreDate.response),
		pages: () => {
			const value = typesBundle();
			const monthly = value.meetings.find((meeting) => meeting.arrangementId === 'fsm-arr-month-1');
			Object.assign(monthly, { overrideId: 'fsm-ovr-month-1', rowVersion: 2, changed: true, detailsChanged: true, startTime: '15:00' });
			const cart = value.meetings.find((meeting) => meeting.arrangementId === 'fsm-arr-cart-1');
			Object.assign(cart, { overrideId: 'fsm-ovr-cart-1', rowVersion: 1, changed: true, detailsChanged: true, status: 'cancelled', startTime: '10:00' });
			return value;
		}
	});
	const monthly = `the Whole congregation meeting on ${dateLabel('2027-02-06')}`;
	const back = `${wording.backLabel.monthly}: ${monthly}`;
	assert.equal(page.button(back).textContent, wording.backLabel.monthly);
	assert.ok(!page.hasButton(`Restore ${monthly}`));
	page.answerConfirm(false);
	page.button(back).click();
	await waitFor(() => page.confirms.length === 1, 'the back-to-monthly dialog');
	assert.equal(page.confirms.at(-1), [
		fill(wording.backQuestion, { repeat: 'monthly' }),
		fill(wording.backExplanation, { repeat: 'monthly', details: wording.details.default })
	].join('\n'));
	assert.equal(page.writes().length, 0);

	// A cancelled cart date that kept its own time: no conductor in the sentence.
	const cart = [...page.mount.querySelectorAll('button')].filter((control) => control.getAttribute('aria-label') === `Restore the Group 1 meeting on ${dateLabel('2027-01-16')}`);
	assert.equal(cart.length, 1);
	cart[0].click();
	await waitFor(() => page.confirms.length === 2, 'the restore cart dialog');
	assert.equal(page.confirms.at(-1), `Restore the Group 1 meeting on ${dateLabel('2027-01-16')}? ${wording.restoreKeepsChangesCart}`);
	assert.doesNotMatch(page.confirms.at(-1), /conductor/i);

	page.answerConfirm(true);
	page.button(back).click();
	await waitFor(() => loads(page) === 2 && page.mount.querySelector('.notice-success'), 'the redrawn page');
	assert.equal(page.writes()[0].path, 'field-service-meetings/dates/fsm-ovr-month-1/delete');
	assert.deepEqual(page.writes()[0].body, { rowVersion: 2 });
	assert.equal(page.mount.querySelector('.notice-success p').textContent, fill(wording.backNotice, { repeat: 'monthly' }));
});

test('a cancelled cart date with no other change is restored "as the weekly meeting does now, with its time and place"', async (t) => {
	const page = await openPage(t, {
		pages: () => {
			const value = typesBundle();
			Object.assign(value.meetings.find((meeting) => meeting.arrangementId === 'fsm-arr-cart-1'), { overrideId: 'fsm-ovr-cart-1', rowVersion: 1, changed: true, detailsChanged: false, status: 'cancelled' });
			value.meetings = value.meetings.filter((meeting) => meeting.key !== 'fsm-arr-sat-1|2027-01-16');
			return value;
		}
	});
	page.answerConfirm(false);
	page.button(`Restore the Group 1 meeting on ${dateLabel('2027-01-16')}`).click();
	await waitFor(() => page.confirms.length === 1, 'the restore cart dialog');
	assert.equal(page.confirms[0], `Restore the Group 1 meeting on ${dateLabel('2027-01-16')}? ${fill(wording.restoreAsNow, { repeat: 'weekly', details: wording.details.cart })}`);
});

test('a one-off has its own type, and a date of a repeating meeting keeps its meeting’s', async (t) => {
	const example = fixture.types.addOneOffCart;
	const page = await openPage(t, { pages: () => typesBundle(), write: () => json({ success: true }) });
	page.button('Add one-off meeting').click();
	let dialog = page.dialog();
	assert.equal(dialog.querySelector('.clm-field > span').textContent, 'Type', 'the type comes first');
	assert.equal(fieldOf(dialog, 'type').value, 'midweek');
	assert.equal(fieldOf(dialog, 'repeat'), null);
	page.set(fieldOf(dialog, 'type'), example.request.type);
	assert.equal(isHidden(dialog.querySelector('select[name="conductorParticipantId"]')), true);
	assert.deepEqual(optionsOf(fieldOf(dialog, 'groupId')), [['1', 'Group 1']], 'no whole congregation for a cart one-off');
	assert.ok([...dialog.querySelectorAll('p')].some((line) => line.textContent === wording.cartLine && !isHidden(line)));
	page.set(fieldOf(dialog, 'date'), example.request.date);
	page.set(fieldOf(dialog, 'startTime'), example.request.startTime);
	page.set(fieldOf(dialog, 'locationLabel'), example.request.locationLabel);
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, example.request);
	for (const key of Object.keys(page.writes()[0].body)) assert.ok(routes.saveDate.bodyKeys.includes(key), key);

	// A stored one-off sends its type only when it changed.
	await waitFor(() => redrawn(page, 2) && page.dialog() === null, 'the redrawn page');
	page.button(`Change: the Group 1 meeting on ${dateLabel('2027-01-19')}`).click();
	dialog = page.dialog();
	page.set(fieldOf(dialog, 'type'), 'afternoon_witnessing');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.deepEqual(page.writes()[1].body, { overrideId: 'fsm-one-1', rowVersion: 1, type: 'afternoon_witnessing' });

	// One date of a weekly meeting: no Type field, and the sentence says "weeks".
	await waitFor(() => redrawn(page, 3) && page.dialog() === null, 'the redrawn page');
	const cartRow = [...page.mount.querySelectorAll('tbody tr')].find((row) => row.textContent.includes('Cart Witnessing') && row.textContent.includes(dateLabel('2027-01-16')));
	page.button(`Change this date: the Group 1 meeting on ${dateLabel('2027-01-16')}`, cartRow).click();
	dialog = page.dialog();
	assert.equal(fieldOf(dialog, 'type'), null);
	assert.equal(dialog.querySelector('p.clm-muted').textContent, `Group 1, ${fill(wording.oneDate, { date: dateLabel('2027-01-16'), weeks: 'weeks' })}`);
	assert.equal(isHidden(dialog.querySelector('select[name="conductorParticipantId"]')), true, 'a cart date has no conductor to choose');
	page.set(fieldOf(dialog, 'startTime'), '10:00');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 3, 'the third save');
	assert.deepEqual(page.writes()[2].body, { arrangementId: 'fsm-arr-cart-1', date: '2027-01-16', startTime: '10:00' });

	// One date of a monthly meeting says "months".
	await waitFor(() => redrawn(page, 4) && page.dialog() === null, 'the redrawn page');
	page.button(`Change this date: the Whole congregation meeting on ${dateLabel('2027-02-06')}`).click();
	dialog = page.dialog();
	assert.equal(dialog.querySelector('p.clm-muted').textContent, `Whole congregation, ${fill(wording.oneDate, { date: dateLabel('2027-02-06'), weeks: 'months' })}`);
	assert.equal(isHidden(dialog.querySelector('select[name="conductorParticipantId"]')), false);
});

test('"Change and restore" says what happens to this date only', async (t) => {
	const page = await openPage(t, {
		pages: () => bundle((value) => {
			Object.assign(value.meetings[2], { detailsChanged: true });
			return value;
		})
	});
	page.button(`Change and restore the Group 1 meeting on ${dateLabel('2027-01-23')}`).click();
	assert.equal(page.dialog().querySelector('p.clm-muted').textContent, `Group 1, ${fill(wording.oneDateRestore, { date: dateLabel('2027-01-23'), weeks: 'weeks' })}`);
});

/** Records what the page downloads: jsdom has neither object URLs nor navigation. */
function captureDownloads(page) {
	const downloads = [];
	const revokedUrls = [];
	const revokeTimers = [];
	const originalSetTimeout = page.window.setTimeout.bind(page.window);
	page.window.setTimeout = (fn, delay, ...args) => {
		if (delay === 60000) {
			revokeTimers.push({ fn, delay });
			return revokeTimers.length;
		}
		return originalSetTimeout(fn, delay, ...args);
	};
	page.window.URL.createObjectURL = (blob) => {
		downloads.push({ blob });
		return 'blob:https://example.test/fsm';
	};
	page.window.URL.revokeObjectURL = (url) => {
		revokedUrls.push(url);
	};
	page.window.HTMLAnchorElement.prototype.click = function click() {
		Object.assign(downloads.at(-1), {
			fileName: this.download,
			href: this.href,
			ariaHidden: this.getAttribute('aria-hidden'),
			tabIndex: this.getAttribute('tabindex'),
			connectedDuringClick: this.isConnected
		});
	};
	downloads.revokedUrls = revokedUrls;
	downloads.revokeTimers = revokeTimers;
	return downloads;
}

test('Export PDF offers this month and the next five, asks for the chosen months and downloads the file', async (t) => {
	const example = fixture.schedulePdf;
	const pdf = Buffer.from('%PDF-1.7\nfield service meetings\n%%EOF', 'latin1');
	const page = await openPage(t, { get: () => json({ fileName: example.fileName, mimeType: 'application/pdf', pdf: pdf.toString('base64') }) });
	const downloads = captureDownloads(page);
	assert.equal(page.button(wording.export.button).textContent, 'Export PDF');
	page.button(wording.export.button).click();
	const dialog = page.dialog();
	assert.equal(dialog.querySelector('h2').textContent, wording.export.title);
	assert.deepEqual([...dialog.querySelectorAll('.clm-field > span')].map((label) => label.textContent), [wording.export.starting, wording.export.months]);
	const starting = fieldOf(dialog, 'starting');
	assert.deepEqual([...starting.options].map((option) => option.textContent), ['January 2027', 'February 2027', 'March 2027', 'April 2027', 'May 2027', 'June 2027'], 'this month and the next five; no past month');
	assert.equal(starting.selectedIndex, 0, 'this month is chosen');
	assert.deepEqual(optionsOf(fieldOf(dialog, 'months')), [['1', '1 month'], ['2', '2 months'], ['3', '3 months']]);
	assert.equal(fieldOf(dialog, 'months').value, '1');
	assert.ok(dialog.textContent.includes(wording.export.explanation));
	assert.equal(dialog.querySelector('input[type="number"], input[name="year"]'), null, 'no free year field');
	assert.ok(page.hasButton(wording.export.action.console, dialog));

	page.set(fieldOf(dialog, 'months'), example.query.months);
	page.button(wording.export.action.console, dialog).click();
	await waitFor(() => page.dialog() === null && page.mount.querySelector('.notice-success'), 'the download');
	const request = page.requests.at(-1);
	assert.deepEqual([request.method, request.path], [routes.browserSchedulePdf.method, browserPath(routes.browserSchedulePdf)]);
	assert.deepEqual(request.query, example.query);
	assert.deepEqual(Object.keys(request.query), routes.browserSchedulePdf.queryKeys);
	assert.equal(downloads.length, 1);
	assert.equal(downloads[0].fileName, example.fileName);
	assert.equal(downloads[0].blob.type, 'application/pdf');
	assert.equal(downloads[0].blob.size, pdf.length);
	assert.equal(downloads[0].ariaHidden, 'true');
	assert.equal(downloads[0].tabIndex, '-1');
	assert.equal(downloads[0].connectedDuringClick, true);
	assert.equal(page.document.body.querySelector('a[download]'), null, 'temporary anchor is removed after click');
	assert.equal(downloads.revokeTimers.length, 1);
	assert.equal(downloads.revokeTimers[0].delay, 60000);
	assert.deepEqual(downloads.revokedUrls, []);
	downloads.revokeTimers[0].fn();
	assert.deepEqual(downloads.revokedUrls, ['blob:https://example.test/fsm']);
	assert.equal(page.mount.querySelector('.notice-success p').textContent, 'The field service meetings PDF has been downloaded.');
	assert.equal(page.writes().length, 0, 'an export changes nothing');
	assert.equal(loads(page), 2, 'the page is not loaded again: only the PDF was asked for');
});

test('the months offered follow the site’s today across a year end, not this computer’s clock', async (t) => {
	const hooks = {};
	const page = await openPage(t, {
		hooks,
		siteDate: '2027-11-15',
		pages: (request) => bundle((value) => ({ ...value, today: '2027-11-15', from: request.query.from, to: request.query.to })),
		get: () => json({ fileName: 'clm-field-service-meetings-2028-01-to-2028-02.pdf', mimeType: 'application/pdf', pdf: Buffer.from('%PDF-1.7').toString('base64') })
	});
	const downloads = captureDownloads(page);
	page.button(wording.export.button).click();
	const dialog = page.dialog();
	assert.deepEqual([...fieldOf(dialog, 'starting').options].map((option) => option.textContent), ['November 2027', 'December 2027', 'January 2028', 'February 2028', 'March 2028', 'April 2028']);
	page.set(fieldOf(dialog, 'starting'), '2');
	page.set(fieldOf(dialog, 'months'), '2');
	page.button(wording.export.action.console, dialog).click();
	await waitFor(() => downloads.length === 1 && page.dialog() === null, 'the download');
	assert.deepEqual(page.requests.at(-1).query, { month: '1', year: '2028', months: '2' });
	assert.deepEqual(Array.from(hooks.fieldServiceExportMonths('2027-01-31'), (entry) => [entry.month, entry.year]), [[1, 2027], [2, 2027], [3, 2027], [4, 2027], [5, 2027], [6, 2027]], 'from the 31st the next month is February, not March');
	assert.equal(hooks.fieldServiceExportMonths('').length, 0);
});

test('a PDF that cannot be prepared says so in the dialog, with the server’s sentence when it has one', async (t) => {
	const past = 'That period is already past. Choose this month or a later one.';
	let reply = () => restError('clm_invalid_period', past, fixture.schedulePdf.errors.invalid_period);
	const page = await openPage(t, { get: () => reply() });
	const downloads = captureDownloads(page);
	page.button(wording.export.button).click();
	const dialog = page.dialog();
	const refusal = async () => {
		dialog.querySelector('.clm-dialog-error')?.remove();
		page.button(wording.export.action.console, dialog).click();
		await waitFor(() => dialog.querySelector('.clm-dialog-error'), 'the dialog error');
		return dialog.querySelector('.clm-dialog-error').textContent;
	};
	assert.equal(await refusal(), past);
	// A file that is not this PDF, or no file at all, is never downloaded.
	const failed = 'The field service meetings PDF could not be prepared.';
	reply = () => json({ fileName: 'clm-public-talks-2027-01.pdf', mimeType: 'application/pdf', pdf: 'JVBERi0=' });
	assert.equal(await refusal(), failed);
	reply = () => json({ fileName: fixture.schedulePdf.fileNameOneMonth, mimeType: 'application/pdf' });
	assert.equal(await refusal(), failed);
	reply = () => json({ fileName: '../clm-field-service-meetings-2027-01.pdf', mimeType: 'application/pdf', pdf: 'JVBERi0=' });
	assert.equal(await refusal(), failed);
	reply = () => json({ fileName: fixture.schedulePdf.fileNameOneMonth, mimeType: 'application/pdf', pdf: '%%%not-valid-base64%%%' });
	assert.equal(await refusal(), failed);
	reply = () => new Response('gateway timeout', { status: 504 });
	assert.equal(await refusal(), failed);
	assert.equal(downloads.length, 0);
	assert.equal(page.mount.querySelector('.notice-success'), null);
	for (const name of [fixture.schedulePdf.fileName, fixture.schedulePdf.fileNameOneMonth]) assert.match(name, new RegExp(fixture.schedulePdf.fileNamePattern));
});

// ---- Groups that take turns (plugin 0.1.334) ---------------------------------------------

const turns = fixture.groupTurns;
const turnWords = wording.groupTurns;
const turnsId = turns.arrangement.id;
const turnsName = `Every Saturday at ${turns.arrangement.startTime}, ${turns.groupName}`;
const editTurns = `Edit: ${turnsName}`;
const whoseTurn = `${turnWords.button}: ${turnsName}`;

/**
 * The fixture's bundle with its Cart Witnessing meeting whose groups take turns: the dates the
 * contract puts in the bundle, and Groups 1 to 4. `change(dates, arrangement)` alters them first.
 */
function turnsBundle(change = () => {}) {
	return bundle((value) => {
		const arrangement = structuredClone(turns.arrangement);
		change(arrangement.groupTurns.dates, arrangement);
		value.canManageAllGroups = true;
		value.groupTurnsSupported = turns.groupTurnsSupported;
		value.groups = [1, 2, 3, 4].map((id) => ({ id, name: `Group ${id}` }));
		value.arrangements.push(arrangement);
		value.meetings.push(...structuredClone(arrangement.groupTurns.dates.filter((date) => turns.meetingsInBundle.includes(date.key))));
		return value;
	});
}

const dateOf = (dates, date) => dates.find((entry) => entry.date === date);
/** The dialog in front: a question lies on top of the dialog it was asked from. */
const front = (page) => [...page.document.querySelectorAll('.clm-dialog')].at(-1) || null;
const dialogs = (page) => page.document.querySelectorAll('.clm-dialog').length;
const titleOf = (dialog) => dialog.querySelector('h2').textContent;
const lastTable = (root) => [...root.querySelectorAll('table')].at(-1);
const rowsOf = (table) => [...table.querySelectorAll('tbody tr')];
const cellsOf = (row) => [...row.querySelectorAll('td')].map((cell) => cell.textContent);
const buttonTexts = (row) => [...row.querySelectorAll('button')].map((control) => control.textContent);
/** The Cart Witnessing row of a date in the list of the next six weeks. */
const listedCart = (page, date) => rowsOf(lastTable(page.mount)).find((row) => cellsOf(row)[0] === dateLabel(date) && cellsOf(row)[2] === 'Cart Witnessing');
const turnRow = (dialog, date) => rowsOf(lastTable(dialog)).find((row) => cellsOf(row)[0] === dateLabel(date));
const inRow = (row, text) => [...row.querySelectorAll('button')].find((control) => control.textContent === text);
const pick = (page, control) => {
	control.checked = true;
	control.dispatchEvent(new page.window.Event('input', { bubbles: true }));
	control.dispatchEvent(new page.window.Event('change', { bubbles: true }));
};
const radio = (dialog, name, value) => dialog.querySelector(`input[name="${name}"][value="${value}"]`);
const listedGroups = (dialog) => [...dialog.querySelectorAll('[data-turn-group-id]')].map((entry) => Number(entry.dataset.turnGroupId));
/** "Whose turn" of the fixture's meeting, opened from its row. */
const openTurns = (page) => {
	page.button(whoseTurn).focus();
	page.button(whoseTurn).click();
	return page.dialog();
};
const closeTurns = async (page) => {
	page.button('Close', page.dialog()).click();
	await waitFor(() => page.dialog() === null, '"Whose turn" to close');
};
const pause = () => new Promise((resolve) => setTimeout(resolve, 20));

test('a meeting whose groups take turns shows their order, who is next and "Whose turn", and says which app phones need', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle() });
	const row = page.button(whoseTurn).closest('tr');
	assert.equal(row.querySelector('td span').textContent, 'Groups take turns: Group 2, Group 3, Group 4, Group 1');
	assert.equal(row.querySelector('td p').textContent, fill(turnWords.next, { goes: 'Group 2', date: dateLabel('2027-01-16') }));
	assert.deepEqual(buttonTexts(row), [turnWords.button, 'Edit', 'Retire']);
	assertButtonsLabelInName(page.mount, 'groups that take turns');
	const intro = page.mount.querySelector('p.clm-muted').textContent;
	assert.ok(intro.endsWith('Phones need app 0.59.0 or later to manage monthly meetings and to show the type. Phones need app 0.98.0 or later to manage groups that take turns.'));

	// Without such a meeting the page says nothing about it.
	const plain = await openPage(t, { pages: () => ({ ...typesBundle(), groupTurnsSupported: true }) });
	assert.doesNotMatch(plain.mount.textContent, /0\.98\.0|Whose turn|Groups take turns/);
});

test('"Next" is the first date that is held and has not begun', async (t) => {
	const page = await openPage(t, {
		pages: () => turnsBundle((dates) => {
			dates[0].started = true;
			Object.assign(dates[1], { status: 'cancelled' });
			Object.assign(dates[1].groupTurn, { skipped: 'cancelled', movesOn: true });
		})
	});
	assert.equal(page.button(whoseTurn).closest('tr').querySelector('td p').textContent, `Next: Group 4 on ${dateLabel('2027-01-30')}`);
});

test('the coming dates and "Whose turn" say who goes, what is skipped, the week’s events and a chosen group', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle((dates) => Object.assign(dateOf(dates, '2027-02-13'), {
		overrideId: 'fsm-turns-date-3', rowVersion: 1, changed: true, status: 'cancelled',
		groupTurn: { ...dateOf(dates, '2027-02-13').groupTurn, skipped: 'cancelled', movesOn: false, events: [{ type: 'other', label: 'Hall repairs' }] }
	})) });
	const event = 'Assembly with Branch Representative';
	const expected = {
		'2027-01-16': ['Group 2', 'Weekly'],
		'2027-01-23': [`Group 4${fill(turnWords.chosenNote, { group: 'Group 3', chosen: 'Group 4' })}`, 'Changed'],
		'2027-02-06': [fill(turnWords.skippedEvent, { events: event, group: 'Group 1' }), 'Skipped'],
		'2027-02-13': [`${fill(turnWords.skippedMisses, { group: 'Group 1' })}${fill(turnWords.events, { events: 'Hall repairs' })}`, 'Skipped'],
		'2027-02-20': [fill(turnWords.skippedMovesOn, { group: 'Group 2' }), 'Skipped']
	};
	for (const [date, [who, status]] of Object.entries(expected)) {
		const cells = cellsOf(listedCart(page, date));
		assert.deepEqual([cells[1], cells[3], cells[5], cells[6]], ['09:00', who, '—', status], date);
	}
	const dialog = openTurns(page);
	assert.equal(titleOf(dialog), turnWords.title);
	assert.ok(dialog.textContent.includes(fill(turnWords.titleHelp, { week: 'week' })));
	assert.ok(dialog.textContent.includes('Every Saturday at 09:00 · Groups take turns: Group 2, Group 3, Group 4, Group 1'));
	assert.deepEqual([...dialog.querySelectorAll('th')].map((header) => header.textContent), ['Date', 'Group', 'Status', 'Actions']);
	assert.deepEqual(rowsOf(lastTable(dialog)).map((row) => cellsOf(row)[0]), turns.arrangement.groupTurns.dates.map((entry) => dateLabel(entry.date)));
	assert.equal(rowsOf(lastTable(dialog)).length, turns.dateCounts.weekly);
	for (const [date, [who, status]] of Object.entries(expected)) assert.deepEqual(cellsOf(turnRow(dialog, date)).slice(1, 3), [who, status], date);
	// A circuit visit cancels nothing, but it is named so that the planner can skip that week.
	assert.equal(cellsOf(turnRow(dialog, '2027-03-06'))[1], 'Group 3This week: Circuit Visit Week');
	assertButtonsLabelInName(dialog, 'Whose turn');
	await closeTurns(page);
	assert.equal(page.document.activeElement, page.button(whoseTurn), 'the focus is back on its button');
});

test('each state of a date offers the contract’s buttons, in the list and in "Whose turn" alike', async (t) => {
	const samples = {
		'skipped is special_week': ['2027-02-06'],
		'skipped is cancelled': ['2027-02-20', '2027-02-27'],
		'detailsChanged and not specialWeek': ['2027-01-23'],
		'detailsChanged and specialWeek': ['2027-01-30'],
		'anything else (also a stored date that changes nothing)': ['2027-01-16', '2027-02-13']
	};
	const change = (dates) => {
		Object.assign(dateOf(dates, '2027-01-30'), { overrideId: 'fsm-turns-date-4', rowVersion: 1, changed: true, detailsChanged: true, startTime: '10:00' });
		dateOf(dates, '2027-01-30').groupTurn.specialWeek = true;
		// Held anyway in a special week: stored, and nothing about it differs from the meeting.
		Object.assign(dateOf(dates, '2027-02-13'), { overrideId: 'fsm-turns-date-5', rowVersion: 1, changed: true });
		Object.assign(dateOf(dates, '2027-02-13').groupTurn, { specialWeek: true, events: [{ type: 'assembly', label: 'Assembly' }] });
		// Skipped by hand in a special week, with a time of its own.
		Object.assign(dateOf(dates, '2027-02-27'), { overrideId: 'fsm-turns-date-6', rowVersion: 1, changed: true, detailsChanged: true, status: 'cancelled' });
		Object.assign(dateOf(dates, '2027-02-27').groupTurn, { specialWeek: true, skipped: 'cancelled', movesOn: true });
	};
	const names = { change: 'Change this date', skip: fill(turnWords.skip, { week: 'week' }), hold: turnWords.hold, undoSkip: turnWords.undo, back: wording.backLabel.weekly };
	const badges = { skipped: turnWords.skippedBadge, changed: 'Changed' };
	const page = await openPage(t, { pages: () => turnsBundle(change) });
	const dialog = openTurns(page);
	assert.deepEqual(turns.buttons.states.map((state) => state.when), Object.keys(samples), 'every state has a sample');
	for (const state of turns.buttons.states) {
		for (const date of samples[state.when]) {
			const expected = state.buttons.map((name) => names[name]);
			const status = badges[state.badge] || 'Weekly';
			const inDialog = turnRow(dialog, date);
			assert.deepEqual(buttonTexts(inDialog), expected, `${state.when}, ${date} in Whose turn`);
			assert.equal(cellsOf(inDialog)[2], status);
			const listed = listedCart(page, date);
			if (!listed) continue;
			assert.deepEqual(buttonTexts(listed), expected, `${state.when}, ${date} in the list`);
			assert.equal(cellsOf(listed)[6], status);
		}
	}
});

test('each action sends the contract’s request, from the list and from "Whose turn"', async (t) => {
	const datePath = browserPath(routes.browserSaveDate);
	const skip = fill(turnWords.skip, { week: 'week' });
	const undoPath = turns.requests.undoSkip.path.replace('/clm-mobile/v1/', '');
	const cases = [
		{ name: 'skip, the turn moves on', date: '2027-01-30', button: skip, ...turns.requests.skipMovesOn, said: `${dateLabel('2027-01-30')} is skipped.` },
		{ name: 'skip, the group misses its turn', date: '2027-01-30', button: skip, misses: true, ...turns.requests.skipMissesTurn, said: `${dateLabel('2027-01-30')} is skipped.` },
		{ name: 'skip a stored date', date: '2027-01-23', button: skip, ...turns.requests.skipStoredDate, said: `${dateLabel('2027-01-23')} is skipped.` },
		{ name: 'hold a special week', date: '2027-02-06', button: turnWords.hold, ...turns.requests.hold, said: `Group 1 goes on ${dateLabel('2027-02-06')}.`, title: `Hold the meeting on ${dateLabel('2027-02-06')} anyway?`, asked: fill(turnWords.holdExplanation, { goes: 'Group 1', week: 'week' }) },
		{ name: 'undo a skip', date: '2027-02-20', button: turnWords.undo, method: 'POST', path: undoPath, request: turns.requests.undoSkip.request, said: `Group 2 goes on ${dateLabel('2027-02-20')}.`, title: `Hold the meeting on ${dateLabel('2027-02-20')} after all?`, asked: fill(turnWords.undoExplanation, { goes: 'Group 2', week: 'week' }) },
		{ name: 'undo a skip in a special week', date: '2027-02-20', change: (dates) => { dateOf(dates, '2027-02-20').groupTurn.specialWeek = true; }, button: turnWords.undo, ...turns.requests.undoSkipKeeping, said: `Group 2 goes on ${dateLabel('2027-02-20')}.` },
		{ name: 'undo a skip of a date with its own time', date: '2027-02-20', change: (dates) => { dateOf(dates, '2027-02-20').detailsChanged = true; }, button: turnWords.undo, ...turns.requests.undoSkipKeeping, said: `Group 2 goes on ${dateLabel('2027-02-20')}.` },
		{ name: 'back to weekly', date: '2027-01-23', button: wording.backLabel.weekly, method: 'POST', path: 'field-service-meetings/dates/fsm-turns-date-1/delete', request: { rowVersion: 1 }, said: fill(wording.backNotice, { repeat: 'weekly' }), asked: [fill(wording.backQuestion, { repeat: 'weekly' }), fill(wording.backExplanation, { repeat: 'weekly', details: wording.details.cart })].join('\n') }
	];
	for (const place of ['the list', 'Whose turn']) {
		for (const { name, date, change, button, misses = false, method = 'PUT', path = datePath, request, said, title, asked } of cases) {
			const page = await openPage(t, { pages: () => turnsBundle(change) });
			const row = place === 'the list' ? listedCart(page, date) : turnRow(openTurns(page), date);
			const open = dialogs(page);
			if (title) page.answerConfirm(null);
			inRow(row, button).click();
			if (button === skip) {
				await waitFor(() => dialogs(page) === open + 1, `${name}: the question`);
				if (misses) pick(page, radio(front(page), 'turnMovesOn', 'no'));
				page.button(skip, front(page)).click();
			} else if (title) {
				await waitFor(() => page.confirms.length === 1, `${name}: the question`);
				assert.equal(titleOf(front(page)), title);
				page.button(button, front(page)).click();
			}
			await waitFor(() => page.writes().length === 1 && loads(page) === 2, `${place}: ${name}`);
			const [write] = page.writes();
			assert.deepEqual([write.method, write.path], [method, path], `${place}: ${name}`);
			assert.deepEqual(write.body, request, `${place}: ${name}`);
			for (const key of Object.keys(write.body)) assert.ok(routes[method === 'PUT' ? 'saveDate' : 'removeDate'].bodyKeys.includes(key), key);
			if (asked) assert.deepEqual(page.confirms, [asked], `${place}: ${name}`);
			assert.doesNotMatch(page.confirms.join(), /Other weeks stay/);
			if (place === 'the list') {
				await waitFor(() => page.mount.querySelector('.notice-success'), `${name}: the notice`);
				assert.equal(page.mount.querySelector('.notice-success p').textContent, said);
				assert.equal(page.dialog(), null);
			} else {
				await waitFor(() => page.dialog()?.querySelector('[role="status"].notice-success')?.textContent === said, `${name}: the message in the dialog`);
				assert.equal(titleOf(page.dialog()), turnWords.title);
				assert.equal(dialogs(page), 1);
				assert.equal(page.mount.querySelector('.notice-success'), null, 'said once, in the dialog');
			}
		}
	}
});

test('the skip question offers both choices, says when a chosen group still goes next, and Cancel sends nothing', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle() });
	const skip = fill(turnWords.skip, { week: 'week' });
	const button = page.button(`${skip}: the Group 2 meeting on ${dateLabel('2027-01-16')}`);
	button.focus();
	button.click();
	let dialog = front(page);
	assert.equal(titleOf(dialog), `Skip ${dateLabel('2027-01-16')}?`);
	assert.equal(dialog.querySelector('legend').textContent, turnWords.skipWho);
	const [first, second] = dialog.querySelectorAll('input[type="radio"]');
	assert.deepEqual([first.value, first.checked, second.value, second.checked], ['yes', true, 'no', false], 'the turn moves on unless the planner says otherwise');
	assert.equal(page.document.activeElement, first);
	assert.equal(first.closest('label').textContent.trim(), 'Group 2 goes next time instead. Every later turn comes one week later.');
	assert.equal(second.closest('label').textContent.trim(), 'Group 2 misses this turn. The later turns stay as they are.');
	// 23 January was given to Group 4, so Group 2 would not go then either.
	const chosenNext = fill(turnWords.skipChosenNext, { chosen: 'Group 4', date: dateLabel('2027-01-23'), group: 'Group 2' });
	const note = page.document.getElementById(first.getAttribute('aria-describedby'));
	assert.equal(note.textContent, chosenNext);
	assert.ok(note.compareDocumentPosition(second) & page.window.Node.DOCUMENT_POSITION_FOLLOWING, 'it stands under the first choice');
	assert.ok(dialog.textContent.includes('Publishers in Group 2 see it as cancelled.'));
	assert.doesNotMatch(dialog.textContent, /Other weeks stay/);
	page.button('Cancel', dialog).click();
	await pause();
	assert.equal(page.dialog(), null);
	assert.equal(page.writes().length, 0);
	assert.equal(page.document.activeElement, button);

	// The next held date after 30 January is 13 February, which nobody was chosen for.
	page.button(`${skip}: the Group 4 meeting on ${dateLabel('2027-01-30')}`).click();
	dialog = front(page);
	assert.equal(dialog.querySelector('[aria-describedby]'), null);
	assert.doesNotMatch(dialog.textContent, /would still not go/);
	page.button('Cancel', dialog).click();
	await pause();

	// On a date with a chosen group the turn is still that of the group whose turn it is.
	page.button(`${skip}: the Group 4 meeting on ${dateLabel('2027-01-23')}`).click();
	dialog = front(page);
	assert.match(dialog.textContent, /Group 3 goes next time instead\./);
	assert.match(dialog.textContent, /Group 3 misses this turn\./);
	assert.match(dialog.textContent, /Publishers in Group 4 see it as cancelled\./);
});

test('the skip question says what becomes of the turn on the date that takes it, case by case', async (t) => {
	const { date } = turns.arrangement.groupTurns.dates[0];
	for (const { name, group, later, hint, on } of turns.skipHint.cases) {
		const shown = [];
		const page = await openPage(t, {
			pages: () => turnsBundle((dates, arrangement) => {
				Object.assign(dates[0], { groupId: group, groupName: `Group ${group}` });
				Object.assign(dates[0].groupTurn, { turnGroupId: group, turnGroupName: `Group ${group}` });
				shown.splice(0, shown.length, ...later.map(({ groupId, ...turn }, index) => ({
					...dates[index + 1],
					groupId,
					groupName: `Group ${groupId}`,
					status: turn.skipped === 'none' ? 'scheduled' : 'cancelled',
					groupTurn: { ...dates[index + 1].groupTurn, ...turn }
				})));
				arrangement.groupTurns.dates = [dates[0], ...shown];
			})
		});
		inRow(turnRow(openTurns(page), date), fill(turnWords.skip, { week: 'week' })).click();
		const dialog = front(page);
		assert.equal(titleOf(dialog), `Skip ${dateLabel(date)}?`);
		const first = radio(dialog, 'turnMovesOn', 'yes');
		const said = page.document.getElementById(first.getAttribute('aria-describedby'))?.textContent ?? null;
		const expected = hint === null ? null : fill(turnWords[hint], { chosen: shown[on].groupName, date: dateLabel(shown[on].date), group: `Group ${group}` });
		assert.equal(said, expected, name);
		assert.equal(dialog.querySelectorAll('.clm-warning').length, hint === null ? 0 : 1, name);
	}
});

test('a skip, hold or undo of a date that is another group’s turn by now is refused, and nobody is said to go', async (t) => {
	const seen = turns.requests.turnSeenHasChanged;
	const skip = fill(turnWords.skip, { week: 'week' });
	const cases = [
		{ button: skip, misses: true, request: seen.request },
		{ button: turnWords.hold, skipped: 'special_week', request: { arrangementId: turnsId, date: seen.request.date, status: 'scheduled', turnGroupId: 1 } },
		{ button: turnWords.undo, skipped: 'cancelled', overrideId: 'fsm-turns-date-3', request: { rowVersion: 1, turnGroupId: 1 } }
	];
	for (const place of ['the list', 'Whose turn']) {
		for (const { button, misses = false, skipped = 'none', overrideId = null, request } of cases) {
			let moved = false;
			const page = await openPage(t, {
				pages: () => turnsBundle((dates) => {
					const date = dateOf(dates, seen.request.date);
					const group = moved ? 4 : seen.request.turnGroupId;
					Object.assign(date, { groupId: group, groupName: `Group ${group}`, status: skipped === 'none' ? 'scheduled' : 'cancelled', overrideId, rowVersion: overrideId && 1 });
					Object.assign(date.groupTurn, { turnGroupId: group, turnGroupName: `Group ${group}`, skipped, movesOn: skipped !== 'none', specialWeek: skipped === 'special_week' });
				}),
				write: () => {
					moved = true;
					return contractError({ [seen.code]: seen.status }, seen.code, 'Someone else changed this. Refresh and try again.');
				}
			});
			const dialog = place === 'Whose turn' ? openTurns(page) : null;
			const row = () => (dialog ? turnRow(dialog, seen.request.date) : listedCart(page, seen.request.date));
			const where = dialog || page.mount;
			inRow(row(), button).click();
			if (button === skip) {
				if (misses) pick(page, radio(front(page), 'turnMovesOn', 'no'));
				page.button(skip, front(page)).click();
			}
			await waitFor(() => where.querySelector('.notice-error'), `${place}: ${button}`);
			assert.deepEqual(page.writes().map((write) => write.body), [request], `${place}: ${button}`);
			assert.match(where.querySelector('.notice-error').textContent, /Someone else changed this meanwhile/);
			assert.equal(loads(page), 2, 'the list is loaded again');
			assert.match(cellsOf(row())[dialog ? 1 : 3], /Group 4/, 'and shows whose turn it is now');
			assert.equal(page.document.querySelector('.notice-success'), null);
			assert.doesNotMatch(page.document.body.textContent, /goes on |is skipped\./);
		}
	}
});

test('the form’s first turn is the contract’s, case by case, and goes with a new list only', async (t) => {
	const { today, cases } = turns.formFirstTurn;
	for (const { name, now, form, stored, shows } of cases) {
		const page = await openPage(t, {
			siteDate: today,
			pages: () => {
				const value = { ...turnsBundle(), today, now };
				value.meetings = value.meetings.filter((row) => row.arrangementId !== turnsId);
				if (!stored) return value;
				const { repeat, weekday, monthWeek, startTime, groupTurnsStartDate, todayStarted } = stored;
				const arrangement = value.arrangements.find((row) => row.id === turnsId);
				const [meeting] = arrangement.groupTurns.dates;
				Object.assign(arrangement, { repeat, weekday, monthWeek, startTime });
				if (groupTurnsStartDate) {
					arrangement.groupTurns.startDate = groupTurnsStartDate;
				} else {
					Object.assign(arrangement, { groupId: 1, groupName: 'Group 1', groupTurns: null });
					Object.assign(meeting, { groupId: 1, groupName: 'Group 1', groupTurn: null });
				}
				if (todayStarted !== null) value.meetings.push({ ...meeting, date: today, started: todayStarted });
				return value;
			}
		});
		if (stored) inRow(rowsOf(page.mount.querySelectorAll('table')[1]).find((row) => row.textContent.includes('Main Road shops')), 'Edit').click();
		else page.button(wording.addRepeating).click();
		const dialog = page.dialog();
		if (!stored) {
			page.set(fieldOf(dialog, 'type'), 'cart_witnessing');
			page.set(fieldOf(dialog, 'locationLabel'), 'Main Road shops');
		}
		if (!stored?.groupTurnsStartDate) pick(page, radio(dialog, 'groupTurnsMode', 'turns'));
		for (const key of ['repeat', 'weekday', 'monthWeek', 'startTime']) {
			if (form[key] !== null && fieldOf(dialog, key).value !== String(form[key])) page.set(fieldOf(dialog, key), String(form[key]));
		}
		const firstTurn = fieldOf(dialog, 'groupTurnsStartDate');
		assert.equal(firstTurn.value, shows, name);
		assert.ok(firstTurn.min >= today && firstTurn.min <= shows, `${name}: the calendar offers ${shows}`);
		if (!form.startTime) continue;
		page.button('Save', dialog).click();
		await waitFor(() => page.dialog() === null, `${name}: the save`);
		const [body = {}] = page.writes().map((write) => write.body);
		const sent = stored?.groupTurnsStartDate ? [undefined, undefined] : [[1, 2, 3, 4], shows];
		assert.deepEqual([body.groupTurns, body.groupTurnsStartDate], sent, name);
	}
});

test('the first turn follows the start time, and its calendar begins on the day counted from', async (t) => {
	const page = await openPage(t, { siteDate: '2027-01-16', pages: () => ({ ...turnsBundle(), today: '2027-01-16', now: '14:00' }) });
	page.button(wording.addRepeating).click();
	const dialog = page.dialog();
	const firstTurn = fieldOf(dialog, 'groupTurnsStartDate');
	const shown = () => [firstTurn.min, firstTurn.value];
	page.set(fieldOf(dialog, 'type'), 'cart_witnessing');
	pick(page, radio(dialog, 'groupTurnsMode', 'turns'));
	page.set(fieldOf(dialog, 'locationLabel'), 'Main Road shops');
	assert.deepEqual(shown(), ['2027-01-16', '2027-01-16'], 'without a time yet');
	page.set(fieldOf(dialog, 'startTime'), '09:00');
	assert.deepEqual(shown(), ['2027-01-17', '2027-01-23']);
	page.set(fieldOf(dialog, 'startTime'), '15:00');
	assert.deepEqual(shown(), ['2027-01-16', '2027-01-16']);
	// The brothers' first turn stays what it was: the next date, today included.
	page.set(fieldOf(dialog, 'startTime'), '09:00');
	assert.equal(fieldOf(dialog, 'rotationStartDate').value, '2027-01-16');

	// A chosen date stays, and one that is over is not sent.
	page.set(firstTurn, '2027-01-16');
	page.set(fieldOf(dialog, 'startTime'), '09:30');
	assert.deepEqual(shown(), ['2027-01-17', '2027-01-16']);
	page.button('Save', dialog).click();
	await pause();
	assert.equal(firstTurn.validity.rangeUnderflow, true);
	assert.equal(page.writes().length, 0);
	// Nor does it stand in the way once one group goes.
	pick(page, radio(dialog, 'groupTurnsMode', 'one'));
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the meeting of one group');
	assert.equal(page.writes()[0].body.groupId, 1);
	assert.equal(Object.hasOwn(page.writes()[0].body, 'groupTurnsStartDate'), false);
});

test('a first turn chosen for another pattern is sent, also when it is the stored date', async (t) => {
	const page = await openPage(t, {
		pages: () => turnsBundle((dates, arrangement) => {
			Object.assign(arrangement, { repeat: 'monthly', monthWeek: 1 });
			arrangement.groupTurns.startDate = '2027-02-06';
		})
	});
	const edit = () => {
		inRow(page.button(`${turnWords.button}: First Saturday of the month at 09:00, ${turns.groupName}`).closest('tr'), 'Edit').click();
		return page.dialog();
	};
	let dialog = edit();
	// On its own pattern the stored date is no change.
	page.set(fieldOf(dialog, 'groupTurnsStartDate'), '2027-02-06');
	page.button('Save', dialog).click();
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 0);

	dialog = edit();
	page.set(fieldOf(dialog, 'repeat'), 'weekly');
	assert.equal(fieldOf(dialog, 'groupTurnsStartDate').value, '2027-01-16');
	page.set(fieldOf(dialog, 'groupTurnsStartDate'), '2027-02-06');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1 && redrawn(page, 2) && page.dialog() === null, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: turnsId, rowVersion: 4, repeat: 'weekly', monthWeek: null, groupTurns: [2, 3, 4, 1], groupTurnsStartDate: '2027-02-06' });

	// So it is checked against the new days too.
	dialog = edit();
	page.set(fieldOf(dialog, 'monthWeek'), '5');
	page.set(fieldOf(dialog, 'groupTurnsStartDate'), '2027-02-06');
	assert.equal(await dialogError(page, dialog), fill(wording.firstTurnProblem.monthly, { position: 'last', weekday: 'Saturday' }));
	assert.equal(page.writes().length, 1);
});

test('on another day the form shows the first turn WordPress will take, also when the turns start later on', async (t) => {
	const { otherDay } = turns.requests;
	for (const [stored, expected] of [
		[turns.arrangement.groupTurns.startDate, otherDay.responseStartDate],
		[otherDay.firstTurnAhead.stored, otherDay.firstTurnAhead.responseStartDate]
	]) {
		const page = await openPage(t, {
			pages: () => {
				const bundle = turnsBundle();
				bundle.arrangements.find((row) => row.id === turnsId).groupTurns.startDate = stored;
				return bundle;
			}
		});
		inRow(page.button(whoseTurn).closest('tr'), 'Edit').click();
		const dialog = page.dialog();
		assert.equal(fieldOf(dialog, 'groupTurnsStartDate').value, stored);
		page.set(fieldOf(dialog, 'weekday'), String(otherDay.request.weekday));
		assert.equal(fieldOf(dialog, 'groupTurnsStartDate').value, expected);
		page.button('Save', dialog).click();
		await waitFor(() => page.writes().length === 1, 'the day');
		assert.deepEqual(page.writes()[0].body, otherDay.request, 'the turns themselves are left to WordPress');
	}
});

test('undoing a skip that missed the turn says that the later turns stay', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle((dates) => { dateOf(dates, '2027-02-20').groupTurn.movesOn = false; }) });
	page.answerConfirm(false);
	inRow(listedCart(page, '2027-02-20'), turnWords.undo).click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	assert.equal(page.confirms[0], fill(turnWords.undoExplanationMisses, { goes: 'Group 2' }));
	await pause();
	assert.equal(page.writes().length, 0);
});

test('"Whose turn" stays open after an action with the new turns, and the keyboard goes back to the same row', async (t) => {
	let skipped = false;
	const held = deferred();
	const page = await openPage(t, {
		pages: () => turnsBundle((dates) => {
			if (!skipped) return;
			// 13 March is skipped: Group 4 goes on the 20th instead, and so on.
			Object.assign(dateOf(dates, '2027-03-13'), { status: 'cancelled', overrideId: 'fsm-turns-date-9', rowVersion: 1, changed: true });
			Object.assign(dateOf(dates, '2027-03-13').groupTurn, { skipped: 'cancelled', movesOn: true });
			Object.assign(dateOf(dates, '2027-03-20'), { groupId: 4, groupName: 'Group 4' });
			Object.assign(dateOf(dates, '2027-03-20').groupTurn, { turnGroupId: 4, turnGroupName: 'Group 4' });
		}),
		write: async () => {
			await held.promise;
			skipped = true;
			return json({ success: true });
		}
	});
	const dialog = openTurns(page);
	assert.equal(listedCart(page, '2027-03-13'), undefined, 'this date is beyond the six weeks of the page');
	const skip = inRow(turnRow(dialog, '2027-03-13'), fill(turnWords.skip, { week: 'week' }));
	skip.focus();
	skip.click();
	page.button(fill(turnWords.skip, { week: 'week' }), front(page)).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	const actions = () => [...lastTable(dialog).querySelectorAll('button')];
	assert.ok(actions().every((control) => control.disabled), 'every button of the list waits for the save');
	assert.equal(page.document.activeElement, dialog, 'the keyboard waits on the dialog');
	held.resolve();
	await waitFor(() => dialog.querySelector('.notice-success'), 'the result');

	assert.equal(page.dialog(), dialog, 'the same dialog is still open');
	assert.deepEqual(page.writes()[0].body, { arrangementId: turnsId, date: '2027-03-13', status: 'cancelled', turnMovesOn: true, turnGroupId: 4 });
	assert.equal(loads(page), 2, 'the page and the dialog are drawn from one answer');
	assert.equal(cellsOf(turnRow(dialog, '2027-03-13'))[1], fill(turnWords.skippedMovesOn, { group: 'Group 4' }));
	assert.equal(cellsOf(turnRow(dialog, '2027-03-20'))[1], 'Group 4');
	assert.ok(actions().every((control) => !control.disabled));
	assert.equal(page.document.activeElement, inRow(turnRow(dialog, '2027-03-13'), turnWords.undo), 'on what the button became');
	const live = dialog.querySelector('[role="status"].notice-success');
	assert.equal(live.textContent, `${dateLabel('2027-03-13')} is skipped.`);
	assert.equal(live.getAttribute('aria-live'), 'polite');

	await closeTurns(page);
	assert.equal(page.document.activeElement, page.button(whoseTurn), 'the page was drawn again: its new button has the focus');
});

test('a stale row draws "Whose turn" again and says so in it; another refusal keeps it as it is', async (t) => {
	let version = 1;
	let reply = null;
	const page = await openPage(t, {
		pages: () => turnsBundle((dates) => { dateOf(dates, '2027-01-23').rowVersion = version; }),
		write: (request) => reply?.() || (request.body.rowVersion === version
			? json({ success: true })
			: contractError(fixture.errors, 'stale_row', 'Someone else changed this. Refresh and try again.'))
	});
	const dialog = openTurns(page);
	version = 2;
	const back = () => inRow(turnRow(dialog, '2027-01-23'), wording.backLabel.weekly);
	back().click();
	await waitFor(() => dialog.querySelector('.notice-error'), 'the stale message');
	const alert = dialog.querySelector('[role="alert"].notice-error');
	assert.match(alert.textContent, /Someone else changed this meanwhile/);
	assert.equal(page.document.activeElement, alert, 'as on the page, an error has the focus');
	assert.equal(page.dialog(), dialog);
	assert.equal(loads(page), 2);
	assert.equal(page.mount.querySelector('.notice-error'), null);

	back().click();
	await waitFor(() => dialog.querySelector('.notice-success'), 'the second try');
	assert.deepEqual(page.writes().map((write) => write.body), [{ rowVersion: 1 }, { rowVersion: 2 }], 'the row drawn again sends the latest version');
	assert.equal(dialog.querySelector('.notice-error'), null);

	// The server's own sentence for a date that is over, on a page left open overnight.
	const over = turns.requests.dateIsOver;
	reply = () => contractError({ [over.code]: over.status }, over.code, over.message);
	inRow(turnRow(dialog, '2027-02-06'), turnWords.hold).click();
	await waitFor(() => dialog.querySelector('.notice-error'), 'the refusal');
	assert.equal(dialog.querySelector('.notice-error').textContent, over.message);
	assert.equal(loads(page), 3, 'nothing is read again');
	assert.ok([...lastTable(dialog).querySelectorAll('button')].every((control) => !control.disabled), 'the buttons are back');
});

test('a date that someone else took away meanwhile draws the page again too, on the page and from its form', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle(), write: () => contractError({ not_found: 404 }, 'not_found', 'That meeting date no longer exists.') });
	const dialog = openTurns(page);
	inRow(turnRow(dialog, '2027-01-23'), wording.backLabel.weekly).click();
	await waitFor(() => dialog.querySelector('.notice-error'), 'the message in Whose turn');
	assert.match(dialog.querySelector('.notice-error').textContent, /Someone else changed this meanwhile/);
	assert.equal(loads(page), 2);
	await closeTurns(page);
	inRow(listedCart(page, '2027-01-23'), 'Change this date').click();
	page.set(page.dialog().querySelector('[name="startTime"]'), '10:00');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.dialog() === null && loads(page) === 3 && page.mount.querySelector('.notice-error'), 'the message on the page');
	assert.match(page.mount.querySelector('.notice-error').textContent, /Someone else changed this meanwhile/);
});

test('"Whose turn" closes when its meeting is gone or the page cannot be read again, and the page says what happened', async (t) => {
	let gone = false;
	const page = await openPage(t, {
		pages: () => {
			const value = turnsBundle();
			if (gone) {
				value.arrangements = value.arrangements.filter((row) => row.id !== turnsId);
				value.meetings = value.meetings.filter((row) => row.arrangementId !== turnsId);
			}
			return value;
		},
		write: () => contractError(fixture.errors, 'stale_row', 'Someone else changed this. Refresh and try again.')
	});
	const dialog = openTurns(page);
	gone = true;
	inRow(turnRow(dialog, '2027-02-06'), turnWords.hold).click();
	await waitFor(() => page.dialog() === null && page.mount.querySelector('.notice-error'), 'the message on the page');
	assert.match(page.mount.querySelector('.notice-error').textContent, /Someone else changed this meanwhile/);

	let down = false;
	const broken = await openPage(t, {
		pages: () => {
			if (down) throw new Error('unreachable');
			return turnsBundle();
		}
	});
	const open = openTurns(broken);
	down = true;
	inRow(turnRow(open, '2027-02-06'), turnWords.hold).click();
	await waitFor(() => broken.dialog() === null && broken.mount.querySelector('[role="alert"]'), 'the error on the page');
	assert.match(broken.mount.textContent, /Group 1 goes on .* The page could not be loaded again: unreachable/);
	assert.ok(broken.hasButton('Try again'));
});

test('"Change this date" offers whoever’s turn it is and every group, and sends a group only when it was chosen', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle() });
	const change = (date) => inRow(listedCart(page, date), 'Change this date');
	change('2027-01-30').click();
	let dialog = page.dialog();
	const group = () => fieldOf(dialog, 'groupId');
	assert.equal(titleOf(dialog), `Change the meeting on ${dateLabel('2027-01-30')}`);
	assert.equal(dialog.querySelector('p.clm-muted').textContent, turnWords.changeExplanation);
	assert.doesNotMatch(dialog.textContent, /Other weeks stay/);
	assert.deepEqual([...dialog.querySelectorAll('.clm-form-grid')[0].querySelectorAll('.clm-field > span')].map((label) => label.textContent), [turnWords.groupForDate, 'Start time', 'Location (required)']);
	assert.deepEqual(optionsOf(group()), [['0', 'Whoever’s turn it is (Group 4)'], ['1', 'Group 1'], ['2', 'Group 2'], ['3', 'Group 3'], ['4', 'Group 4']]);
	assert.equal(group().value, '0');
	page.button('Save', dialog).click();
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 0);
	assert.match(page.mount.textContent, /Nothing was changed/);

	change('2027-01-30').click();
	dialog = page.dialog();
	page.set(group(), '1');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1 && redrawn(page, 2) && page.dialog() === null, 'the chosen group');
	assert.deepEqual(page.writes()[0].body, turns.requests.chooseGroup.request);

	// The group whose turn it is can be chosen on purpose: then it goes whatever moves before it.
	change('2027-01-30').click();
	dialog = page.dialog();
	page.set(group(), '4');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 2 && redrawn(page, 3) && page.dialog() === null, 'the turn’s own group');
	assert.deepEqual(page.writes()[1].body, { ...turns.requests.chooseGroup.request, groupId: 4 });

	// A date with a chosen group opens on it, and goes back to whoever's turn it is.
	change('2027-01-23').click();
	dialog = page.dialog();
	assert.equal(group().value, '4');
	assert.equal(group().options[0].textContent, 'Whoever’s turn it is (Group 3)');
	page.set(group(), '0');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 3 && redrawn(page, 4) && page.dialog() === null, 'whoever’s turn it is');
	assert.deepEqual(page.writes()[2].body, turns.requests.whoeversTurn.request);

	// Only the time: no group is sent.
	change('2027-01-23').click();
	dialog = page.dialog();
	page.set(fieldOf(dialog, 'startTime'), '10:00');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 4, 'the time');
	assert.deepEqual(page.writes()[3].body, { overrideId: 'fsm-turns-date-1', rowVersion: 1, startTime: '10:00' });
});

test('a date given back to whoever’s turn it is is no longer stored, and is then skipped as such', async (t) => {
	const { request, responseChanged, responseDetailsChanged } = turns.requests.whoeversTurn;
	const { date } = dateOf(turns.arrangement.groupTurns.dates, '2027-01-23');
	const plain = { groupId: 3, groupName: 'Group 3', overrideId: null, rowVersion: null, changed: responseChanged, detailsChanged: responseDetailsChanged };
	let givenBack = false;
	const giveBack = (dates) => {
		Object.assign(dateOf(dates, date), plain);
		dateOf(dates, date).groupTurn.chosen = false;
	};
	const page = await openPage(t, {
		pages: () => turnsBundle((dates) => { if (givenBack) giveBack(dates); }),
		write: () => {
			givenBack = true;
			const { dates } = structuredClone(turns.arrangement.groupTurns);
			giveBack(dates);
			return json(dateOf(dates, date));
		}
	});
	const dialog = openTurns(page);
	inRow(turnRow(dialog, date), 'Change this date').click();
	page.set(fieldOf(front(page), 'groupId'), '0');
	page.button('Save', front(page)).click();
	await waitFor(() => dialogs(page) === 1 && dialog.querySelector('.notice-success'), 'back in Whose turn');
	assert.deepEqual(page.writes()[0].body, request);
	assert.equal(cellsOf(turnRow(dialog, date))[1], 'Group 3');
	const skip = fill(turnWords.skip, { week: 'week' });
	assert.deepEqual(buttonTexts(turnRow(dialog, date)), ['Change this date', skip]);
	inRow(turnRow(dialog, date), skip).click();
	page.button(skip, front(page)).click();
	await waitFor(() => page.writes().length === 2, 'the skip');
	assert.deepEqual(page.writes()[1].body, { arrangementId: turnsId, date, status: 'cancelled', turnMovesOn: true, turnGroupId: 3 });
});

test('"Change this date" from "Whose turn" also works for a date beyond the page, and goes back to it', async (t) => {
	let stale = false;
	const page = await openPage(t, {
		pages: () => turnsBundle(),
		write: () => (stale ? contractError(fixture.errors, 'stale_row', 'Someone else changed this. Refresh and try again.') : json({ success: true }))
	});
	const dialog = openTurns(page);
	const change = () => inRow(turnRow(dialog, '2027-03-20'), 'Change this date');
	change().focus();
	change().click();
	assert.equal(dialogs(page), 2);
	page.button('Cancel', front(page)).click();
	assert.equal(dialogs(page), 1);
	assert.equal(page.document.activeElement, change());

	change().click();
	page.set(fieldOf(front(page), 'groupId'), '3');
	page.button('Save', front(page)).click();
	await waitFor(() => dialogs(page) === 1 && dialog.querySelector('.notice-success'), 'back in Whose turn');
	assert.deepEqual(page.writes()[0].body, { arrangementId: turnsId, date: '2027-03-20', groupId: 3 });
	assert.equal(dialog.querySelector('.notice-success').textContent, `The meeting on ${dateLabel('2027-03-20')} is changed.`);
	assert.equal(page.document.activeElement, change());
	assert.equal(page.mount.querySelector('.notice-success'), null);

	stale = true;
	change().click();
	page.set(fieldOf(front(page), 'groupId'), '3');
	page.button('Save', front(page)).click();
	await waitFor(() => dialogs(page) === 1 && dialog.querySelector('.notice-error'), 'the stale message');
	assert.equal(page.document.activeElement, dialog.querySelector('[role="alert"].notice-error'));
	assert.equal(loads(page), 3);
});

test('adds a Cart Witnessing meeting whose groups take turns, with the contract’s body', async (t) => {
	const example = turns.requests.create.request;
	const page = await openPage(t, { pages: () => turnsBundle(), write: () => json(turns.arrangement) });
	page.button(wording.addRepeating).click();
	const dialog = page.dialog();
	const mode = (value) => radio(dialog, 'groupTurnsMode', value);
	assert.equal(isHidden(mode('one')), true, 'only Cart Witnessing asks who goes');
	page.set(fieldOf(dialog, 'type'), 'cart_witnessing');
	assert.equal(isHidden(mode('one')), false);
	assert.equal(mode('one').closest('fieldset').querySelector('legend').textContent, turnWords.whoGoes);
	assert.deepEqual([...mode('one').closest('fieldset').querySelectorAll('label')].map((label) => label.textContent.trim()), [turnWords.oneGroup, turnWords.takeTurns]);
	assert.equal(mode('one').checked, true);
	assert.equal(isHidden(fieldOf(dialog, 'groupId')), false);
	assert.equal(isHidden(fieldOf(dialog, 'groupTurnsStartDate')), true);

	pick(page, mode('turns'));
	assert.equal(isHidden(fieldOf(dialog, 'groupId')), true, 'the list says who goes');
	const firstTurn = fieldOf(dialog, 'groupTurnsStartDate');
	assert.equal(isHidden(firstTurn), false);
	assert.equal(firstTurn.closest('label').querySelector('span').textContent, turnWords.firstTurn);
	assert.equal(page.document.getElementById(firstTurn.getAttribute('aria-describedby')).textContent, fill(turnWords.firstTurnHelp, { week: 'week' }));
	assert.ok(dialog.textContent.includes(fill(turnWords.explanation, { week: 'week' })));
	assert.equal(dialog.querySelector('.clm-rotation-editor:has([data-turn-group-id]) legend').textContent, turnWords.order);
	assert.deepEqual(listedGroups(dialog), [1, 2, 3, 4], 'a new list starts with every group');
	const candidate = fieldOf(dialog, 'groupTurnsCandidate');
	assert.equal(candidate.getAttribute('aria-label'), turnWords.addGroup);
	assert.equal(candidate.disabled, true, 'nothing is left to add');

	// Remove Group 1 and add it again: it is now last, as in the example.
	page.button('Remove: Group 1', dialog).click();
	assert.deepEqual(listedGroups(dialog), [2, 3, 4]);
	assert.equal(page.document.activeElement, page.button('Remove: Group 2', dialog), 'the keyboard stays in the list');
	assert.deepEqual(optionsOf(candidate), [['', 'Choose a group'], ['1', 'Group 1']]);
	page.set(candidate, '1');
	page.button('Add group', dialog).click();
	assert.deepEqual(listedGroups(dialog), example.groupTurns);
	assert.ok(dialog.contains(page.document.activeElement) && !page.document.activeElement.disabled);
	page.button('Move up: Group 1', dialog).click();
	assert.deepEqual(listedGroups(dialog), [2, 3, 1, 4]);
	assert.equal(page.document.activeElement, page.button('Move up: Group 1', dialog), 'the keyboard follows the group');
	page.button('Move down: Group 1', dialog).click();
	assert.equal(page.document.activeElement, page.button('Move up: Group 1', dialog), 'at the end only Move up is left');
	assertButtonsLabelInName(dialog, 'the groups that take turns');

	page.set(fieldOf(dialog, 'weekday'), String(example.weekday));
	assert.equal(firstTurn.value, example.groupTurnsStartDate, 'the first turn is the next date');
	page.set(fieldOf(dialog, 'startTime'), example.startTime);
	page.set(fieldOf(dialog, 'locationLabel'), example.locationLabel);
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, example);
	for (const key of Object.keys(page.writes()[0].body)) assert.ok(routes.saveArrangement.bodyKeys.includes(key), key);
});

test('the list and its first turn are checked before anything is sent', async (t) => {
	const page = await openPage(t, { pages: () => {
		const value = turnsBundle();
		for (let id = 5; id <= 13; id++) value.groups.push({ id, name: `Group ${id}` });
		return value;
	} });
	page.button(wording.addRepeating).click();
	const dialog = page.dialog();
	page.set(fieldOf(dialog, 'type'), 'cart_witnessing');
	pick(page, radio(dialog, 'groupTurnsMode', 'turns'));
	page.set(fieldOf(dialog, 'startTime'), '09:00');
	page.set(fieldOf(dialog, 'locationLabel'), 'Main Road shops');
	assert.equal(listedGroups(dialog).length, 13);
	assert.equal(await dialogError(page, dialog), turnWords.listProblem, 'more than 12');
	for (const id of [13, 12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2]) page.button(`Remove: Group ${id}`, dialog).click();
	assert.equal(await dialogError(page, dialog), turnWords.listProblem, 'only one');
	page.button('Remove: Group 1', dialog).click();
	assert.equal(dialog.querySelector('.clm-rotation-editor:not([hidden]) .clm-rotation-empty') !== null, true);
	assert.equal(await dialogError(page, dialog), turnWords.listProblem, 'none');
	for (const id of ['2', '3']) {
		page.set(fieldOf(dialog, 'groupTurnsCandidate'), id);
		page.button('Add group', dialog).click();
	}
	page.set(fieldOf(dialog, 'groupTurnsStartDate'), turns.requests.wrongDay.request.groupTurnsStartDate);
	assert.equal(await dialogError(page, dialog), fill(wording.firstTurnProblem.weekly, { weekday: 'Saturday' }));
	page.set(fieldOf(dialog, 'groupTurnsStartDate'), '');
	assert.equal(await dialogError(page, dialog), 'Choose the date of the first turn.');
	assert.equal(page.writes().length, 0);
});

test('one group to turns sends the list with its first turn, and no group', async (t) => {
	const page = await openPage(t, {
		pages: () => {
			const value = turnsBundle();
			value.arrangements.push({ ...fixture.types.saveCartCreate.response, id: 'fsm-arr-cart-1', rowVersion: 5 });
			return value;
		}
	});
	page.button('Edit: Every Saturday at 09:00, Group 1').click();
	const dialog = page.dialog();
	assert.equal(radio(dialog, 'groupTurnsMode', 'one').checked, true);
	pick(page, radio(dialog, 'groupTurnsMode', 'turns'));
	assert.equal(fieldOf(dialog, 'groupTurnsStartDate').value, '2027-01-16');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, { id: 'fsm-arr-cart-1', rowVersion: 5, groupTurns: [1, 2, 3, 4], groupTurnsStartDate: '2027-01-16' });

	// A Midweek meeting of one group becomes Cart Witnessing with turns in one save.
	await waitFor(() => redrawn(page, 2) && page.dialog() === null, 'the redrawn page');
	page.button(editSaturday).click();
	page.set(fieldOf(page.dialog(), 'type'), 'cart_witnessing');
	pick(page, radio(page.dialog(), 'groupTurnsMode', 'turns'));
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.deepEqual(page.writes()[1].body, { id: 'fsm-arr-sat-1', rowVersion: 3, type: 'cart_witnessing', groupTurns: [1, 2, 3, 4], groupTurnsStartDate: '2027-01-16' });
});

test('turns to one group names the group, and nothing is chosen for the planner', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle() });
	page.button(editTurns).click();
	const dialog = page.dialog();
	const group = fieldOf(dialog, 'groupId');
	assert.equal(radio(dialog, 'groupTurnsMode', 'turns').checked, true);
	assert.equal(isHidden(group), true);
	pick(page, radio(dialog, 'groupTurnsMode', 'one'));
	assert.equal(isHidden(group), false);
	assert.deepEqual(optionsOf(group), [['', 'Choose a group'], ['1', 'Group 1'], ['2', 'Group 2'], ['3', 'Group 3'], ['4', 'Group 4']]);
	assert.equal(group.value, '');
	assert.equal(await dialogError(page, dialog), wording.cartGroupProblem);
	page.set(group, '2');
	page.button('Save', dialog).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, turns.requests.turnOff.request);

	// Another type ends the turns too: the group is chosen on purpose, the whole congregation included.
	await waitFor(() => redrawn(page, 2) && page.dialog() === null, 'the redrawn page');
	page.button(editTurns).click();
	const again = page.dialog();
	page.set(fieldOf(again, 'type'), 'midweek');
	assert.equal(isHidden(radio(again, 'groupTurnsMode', 'turns')), true);
	assert.equal(isHidden(fieldOf(again, 'groupId')), false);
	assert.equal(fieldOf(again, 'groupId').value, '');
	assert.equal(await dialogError(page, again), 'Choose the group.');
	page.set(fieldOf(again, 'groupId'), '0');
	page.button('Save', again).click();
	await waitFor(() => page.writes().length === 2, 'the second save');
	assert.deepEqual(page.writes()[1].body, { id: turnsId, rowVersion: 4, type: 'midweek', groupId: 0 });
});

test('an unchanged list is not sent; a changed one goes with its first turn', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle(), write: () => json(turns.arrangement) });
	const edit = async (change, times) => {
		await waitFor(() => redrawn(page, times) && page.dialog() === null, 'the page');
		page.button(editTurns).click();
		change(page.dialog());
		page.button('Save', page.dialog()).click();
	};
	page.button(editTurns).click();
	assert.deepEqual(listedGroups(page.dialog()), [2, 3, 4, 1]);
	assert.equal(fieldOf(page.dialog(), 'groupTurnsStartDate').value, '2027-01-16');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 0);
	assert.match(page.mount.textContent, /Nothing was changed/);

	await edit((dialog) => page.set(fieldOf(dialog, 'startTime'), '08:30'), 1);
	await waitFor(() => page.writes().length === 1, 'the time');
	assert.deepEqual(page.writes()[0].body, turns.requests.changeTimeOnly.request);

	await edit((dialog) => page.button('Move up: Group 3', dialog).click(), 2);
	await waitFor(() => page.writes().length === 2, 'the new order');
	assert.deepEqual(page.writes()[1].body, turns.requests.reorder.request);

	await edit((dialog) => page.set(fieldOf(dialog, 'groupTurnsStartDate'), '2027-01-23'), 3);
	await waitFor(() => page.writes().length === 3, 'the first turn');
	assert.deepEqual(page.writes()[2].body, { id: turnsId, rowVersion: 4, groupTurns: [2, 3, 4, 1], groupTurnsStartDate: '2027-01-23' });

	// Another day alone is left to WordPress, which keeps the group due next; the form shows the next such day.
	await edit((dialog) => {
		page.set(fieldOf(dialog, 'weekday'), '7');
		assert.equal(fieldOf(dialog, 'groupTurnsStartDate').value, '2027-01-17');
	}, 4);
	await waitFor(() => page.writes().length === 4, 'the day');
	assert.deepEqual(page.writes()[3].body, { id: turnsId, rowVersion: 4, weekday: 7 });

	// Looked at and put back: nothing.
	await edit((dialog) => {
		page.set(fieldOf(dialog, 'repeat'), 'monthly');
		assert.ok(dialog.textContent.includes(fill(turnWords.explanation, { week: 'month' })));
		assert.equal(fieldOf(dialog, 'groupTurnsStartDate').value, '2027-02-06');
		page.set(fieldOf(dialog, 'repeat'), 'weekly');
		assert.equal(fieldOf(dialog, 'groupTurnsStartDate').value, '2027-01-16');
		pick(page, radio(dialog, 'groupTurnsMode', 'one'));
		pick(page, radio(dialog, 'groupTurnsMode', 'turns'));
	}, 5);
	await waitFor(() => page.dialog() === null, 'the dialog to close');
	assert.equal(page.writes().length, 4);
});

test('a list with one active group left stays when only the time changes', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle((dates, arrangement) => { arrangement.groupTurns.groups = [{ id: 2, name: 'Group 2' }]; }) });
	page.button(editTurns).click();
	page.set(fieldOf(page.dialog(), 'startTime'), '08:30');
	page.button('Save', page.dialog()).click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, turns.requests.changeTimeOnly.request);
});

test('a list whose groups are all gone says so, and is not filled in unasked', async (t) => {
	const page = await openPage(t, { pages: () => turnsBundle((dates, arrangement) => { arrangement.groupTurns = { ...arrangement.groupTurns, groups: [], dates: [] }; }) });
	const row = page.button(whoseTurn).closest('tr');
	assert.ok(row.textContent.startsWith(`${turnWords.takeTurns}${turnWords.none}`));
	const dialog = openTurns(page);
	assert.equal(dialog.querySelector('.clm-empty').textContent, turnWords.none);
	await closeTurns(page);
	page.button(editTurns).click();
	assert.deepEqual(listedGroups(page.dialog()), []);
});

test('a Group Overseer sees every date and group name of the turns, and can change nothing of them', async (t) => {
	const overseer = turns.groupOverseer;
	const page = await openPage(t, { pages: () => ({ ...turnsBundle(), canManageAllGroups: overseer.canManageAllGroups, groups: overseer.groups }) });
	const row = page.button(whoseTurn).closest('tr');
	assert.ok(row.textContent.includes('Groups take turns: Group 2, Group 3, Group 4, Group 1'));
	assert.ok(row.textContent.includes(turnWords.readOnly));
	assert.deepEqual(buttonTexts(row), [turnWords.button]);
	for (const key of turns.meetingsInBundle) {
		const listed = listedCart(page, key.split('|')[1]);
		assert.deepEqual(buttonTexts(listed), [], `${key}, his own group’s too`);
		assert.equal(cellsOf(listed).at(-1), turnWords.readOnly);
	}
	assert.equal(cellsOf(listedCart(page, '2027-01-30'))[3], 'Group 4');
	const dialog = openTurns(page);
	assert.ok(dialog.textContent.includes(turnWords.readOnly));
	assert.deepEqual([...dialog.querySelectorAll('th')].map((header) => header.textContent), ['Date', 'Group', 'Status']);
	assert.equal(rowsOf(lastTable(dialog)).length, 13);
	assert.deepEqual([...dialog.querySelectorAll('button')].map((control) => control.textContent), ['Close']);
	await closeTurns(page);
	// His own group's meetings are his, and a Cart Witnessing meeting of his is for one group.
	assert.ok(page.hasButton(editSaturday));
	page.button(wording.addRepeating).click();
	page.set(fieldOf(page.dialog(), 'type'), 'cart_witnessing');
	assert.equal(radio(page.dialog(), 'groupTurnsMode', 'turns'), null);
});

test('an answer without groupTurnsSupported offers no turns, and a Cart Witnessing meeting for one group is as before', async (t) => {
	const page = await openPage(t, { pages: () => typesBundle() });
	page.button('Edit: Every Saturday at 09:00, Group 1').click();
	const dialog = page.dialog();
	assert.equal(radio(dialog, 'groupTurnsMode', 'turns'), null);
	assert.equal(fieldOf(dialog, 'groupTurnsStartDate'), null);
	assert.doesNotMatch(dialog.textContent, /Who goes|Groups take turns/);
	page.button('Cancel', dialog).click();

	// With a plugin that knows turns, the meeting for one group still sends and offers what it did.
	const other = await openPage(t, { pages: () => ({ ...typesBundle(), groupTurnsSupported: true }) });
	const listed = listedCart(other, '2027-01-16');
	assert.deepEqual([cellsOf(listed)[3], cellsOf(listed)[6]], ['Group 1', 'Weekly']);
	assert.deepEqual(buttonTexts(listed), ['Change this date', 'Cancel this date']);
	inRow(listed, 'Change this date').click();
	assert.equal(isHidden(fieldOf(other.dialog(), 'startTime')), false);
	assert.equal(fieldOf(other.dialog(), 'groupId'), null);
	assert.ok(other.dialog().textContent.includes(fill(wording.oneDate, { date: dateLabel('2027-01-16'), weeks: 'weeks' })));
	other.button('Cancel', other.dialog()).click();
	other.button('Edit: Every Saturday at 09:00, Group 1').click();
	other.set(fieldOf(other.dialog(), 'startTime'), '10:00');
	assert.ok([...other.dialog().querySelectorAll('p')].some((line) => line.textContent === wording.cartLine && !isHidden(line)));
	other.button('Save', other.dialog()).click();
	await waitFor(() => other.writes().length === 1, 'the save');
	assert.deepEqual(other.writes()[0].body, { id: 'fsm-arr-cart-1', rowVersion: 1, startTime: '10:00' });
});

test('a monthly meeting whose groups take turns says "month" and goes back to monthly', async (t) => {
	const page = await openPage(t, {
		pages: () => turnsBundle((dates, arrangement) => {
			Object.assign(arrangement, { repeat: 'monthly', monthWeek: 1 });
			arrangement.groupTurns.dates = [dateOf(dates, '2027-02-06'), dateOf(dates, '2027-03-06'), dateOf(dates, '2027-04-03')].map((date) => ({ ...date, repeat: 'monthly' }));
			Object.assign(arrangement.groupTurns.dates[1], { overrideId: 'fsm-turns-month-1', rowVersion: 1, changed: true, detailsChanged: true, startTime: '10:00' });
		})
	});
	const name = `First Saturday of the month at 09:00, ${turns.groupName}`;
	page.button(`${turnWords.button}: ${name}`).click();
	const dialog = page.dialog();
	assert.ok(dialog.textContent.includes(fill(turnWords.titleHelp, { week: 'month' })));
	assert.deepEqual(buttonTexts(turnRow(dialog, '2027-02-06')), [turnWords.hold]);
	assert.deepEqual(buttonTexts(turnRow(dialog, '2027-03-06')), ['Change this date', 'Skip this month', wording.backLabel.monthly]);
	assert.equal(cellsOf(turnRow(dialog, '2027-04-03'))[2], 'Monthly');
	inRow(turnRow(dialog, '2027-04-03'), 'Skip this month').click();
	assert.match(front(page).textContent, /Every later turn comes one month later\./);
});
