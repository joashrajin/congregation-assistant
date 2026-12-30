// WordPress console (assets/admin-app.js): schedules that stay a draft until they are
// published. The bar and the Draft badges on the four schedule pages, the Publish dialog,
// and the warning on the Overview. The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractFixture, deferred, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const contract = contractFixture('mobile-schedule-drafts-v1.json');
const today = '2026-12-27';
const token = 'a'.repeat(64);
const january = 'January 2027';

/** One month as GET schedule-drafts sends it; the names only with kind and month. */
const month = (kind, extra = {}) => ({
	kind, month: '2027-01', published: false, publishedAt: null, waiting: 0, people: 0, firstDate: null,
	daysLeft: null, urgent: false, archived: false, stateToken: token, picks: [], ...extra
});
const pick = (date, name, label, extra = {}) => ({ date, held: true, participantId: name, name, label, context: '', problem: null, ...extra });
const text = (element) => element.textContent.replace(/\s+/g, ' ').trim();
const bar = (page) => page.mount.querySelector('.clm-draft-bar');
const intro = (page) => page.document.getElementById('clm-publish-intro');
const draftRequests = (page) => page.requests.filter((request) => request.path === 'schedule-drafts');
const publishRequests = (page) => page.requests.filter((request) => request.path === 'schedule-drafts/publish');

/** The Service Schedule for January 2027. `drafts.now` is what WordPress says of the month. */
async function servicePage(t, drafts, { assignments = [], publish = null, ...options } = {}) {
	const page = startConsole(t, {
		module: 'service-schedule',
		search: '&month=2027-01',
		caps: { clm_manage_service_schedule: true },
		siteDate: today,
		answer(request) {
			if (request.path === 'schedule-drafts') return typeof drafts.now === 'function' ? drafts.now(request) : json(drafts.now);
			if (request.path === 'schedule-drafts/publish') return publish(request);
			if (request.path === 'ui-preferences') return json({ siteDate: today });
			if (request.path === 'service-schedule/revisions') return json({ stateToken: 'service-token', revisions: [] });
			if (request.path === 'service-schedule') {
				return json({
					month: Number(request.query.month), year: Number(request.query.year), readOnly: false, stateToken: 'service-token', revisionCount: 0,
					kinds: { cart_group: { label: 'Cart group', enabled: true }, weekday_group_lead: { label: 'Weekday lead', enabled: true } },
					groups: [{ id: 1, label: 'North' }], candidates: {}, adjacentAssignments: [], assignments
				});
			}
			return null;
		},
		...options
	});
	await waitFor(() => page.hasButton('Next month →'), 'the service schedule');
	return page;
}

test('the bar says whether the month is published, how many names wait and when the first is', async (t) => {
	const states = [
		['nothing chosen yet', month('service'), 'notice-info',
			'January 2027 is not published yet. Names you choose stay hidden until you publish.', null],
		['not published', month('service', { waiting: 23, people: 20, firstDate: '2027-01-16', daysLeft: 20 }), 'notice-warning',
			'Draft January 2027 is not published yet. 23 names are hidden from publishers.', 'Publish January…'],
		['not published, one name', month('service', { waiting: 1, people: 1, firstDate: '2027-01-16', daysLeft: 20 }), 'notice-warning',
			'Draft January 2027 is not published yet. 1 name is hidden from publishers.', 'Publish January…'],
		['published, auto-fill after it', month('service', { published: true, publishedAt: '2026-12-20 09:15:00', waiting: 5, people: 5, firstDate: '2027-01-16', daysLeft: 20 }), 'notice-warning',
			'Draft 5 names in January 2027 wait to be published.', 'Publish 5 names…'],
		['published, one name', month('service', { published: true, publishedAt: '2026-12-20 09:15:00', waiting: 1, people: 1, firstDate: '2027-01-16', daysLeft: 20 }), 'notice-warning',
			'Draft 1 name in January 2027 waits to be published.', 'Publish 1 name…'],
		['urgent', month('service', { waiting: 2, people: 2, firstDate: '2027-01-04', daysLeft: 8, urgent: true }), 'notice-error',
			'Draft January 2027 is not published yet. 2 names are hidden from publishers. The first is on Monday 4 January.', 'Publish January…'],
		['tomorrow', month('service', { waiting: 2, people: 2, firstDate: '2026-12-28', daysLeft: 1, urgent: true }), 'notice-error',
			'Draft January 2027 is not published yet. 2 names are hidden from publishers. The first is tomorrow.', 'Publish January…'],
		['today, in a published month', month('service', { published: true, publishedAt: '2026-12-20 09:15:00', waiting: 2, people: 2, firstDate: today, daysLeft: 0, urgent: true }), 'notice-error',
			'Draft 2 names in January 2027 wait to be published. The first is today.', 'Publish 2 names…'],
		['archived with a name', month('service', { waiting: 1, people: 1, archived: true }), 'notice-warning',
			'Draft January 2027 is not published yet. 1 name is hidden from publishers. Restore this month to publish it.', null]
	];
	for (const [name, now, kind, sentence, button] of states) {
		await t.test(name, async (st) => {
			const page = await servicePage(st, { now });
			assert.deepEqual(draftRequests(page).map(({ query }) => query), [{ kind: 'service', month: '2027-01' }]);
			const box = bar(page).querySelector('.clm-draft-notice');
			assert.ok(box.classList.contains(kind), box.className);
			assert.equal(text(box.querySelector('p')), sentence);
			assert.deepEqual([...box.querySelectorAll('button')].map((control) => control.textContent), button ? [button] : []);
			assert.equal(Boolean(box.querySelector('.clm-badge.is-draft')), now.waiting > 0);
		});
	}
	await t.test('published', async (st) => {
		const page = await servicePage(st, { now: month('service', { published: true, publishedAt: '2026-12-20 09:15:00' }) });
		assert.equal(text(bar(page)), 'Published');
		assert.equal(bar(page).querySelector('.notice, button'), null);
	});
	await t.test('over before it was ever published', async (st) => {
		const page = await servicePage(st, { now: month('service', { published: true }) });
		assert.equal(bar(page).childElementCount, 0);
	});
});

test('a bar that cannot be loaded leaves the schedule there and can be asked for again', async (t) => {
	const drafts = { now: () => restError('clm_internal', 'No.', 500) };
	const page = await servicePage(t, drafts);
	assert.match(text(bar(page)), /^It could not be loaded whether this schedule is published\./);
	assert.match(text(page.mount), /Cart group/);
	drafts.now = month('service', { waiting: 2, people: 2 });
	page.button('Try again', bar(page)).focus();
	page.button('Try again', bar(page)).click();
	await waitFor(() => page.hasButton('Publish January…'), 'the bar');
	assert.equal(page.document.activeElement, page.button('Publish January…'), 'the focus is not lost');
});

test('when the bar turns out to be empty after another try, the focus stays on the page', async (t) => {
	const drafts = { now: () => restError('clm_internal', 'No.', 500) };
	const page = await servicePage(t, drafts, { styles: true });
	drafts.now = month('service', { published: true });
	page.button('Try again', bar(page)).focus();
	page.button('Try again', bar(page)).click();
	await waitFor(() => bar(page).childElementCount === 0, 'the empty bar');
	await waitFor(() => page.document.activeElement !== page.document.body, 'the focus');
	assert.equal(page.document.activeElement.tagName, 'BUTTON');
});

test('the dialog lists the names by date with grouped callouts, and Publish tells how many are told', async (t) => {
	const detail = month('service', {
		waiting: 4, people: 3, withoutApp: 1, firstDate: '2027-01-04', daysLeft: 8, urgent: true,
		offlineFollowUp: [{ date: '2027-01-11', participantId: 'Sam Example', name: 'Sam Example', label: 'Weekday lead', context: '' }],
		picks: [
			pick('2027-01-04', 'Jordan Example', 'Weekday lead', { context: 'North' }),
			pick('2027-01-04', 'Robin Example', 'Afternoon lead', { problem: 'away' }),
			pick('2027-01-11', 'Sam Example', 'Weekday lead', { problem: 'left', noApp: true }),
			pick('2027-01-18', 'Kim Example', 'Weekday lead', { held: false })
		]
	});
	const drafts = { now: detail };
	const sent = deferred();
	const page = await servicePage(t, drafts, { publish: () => sent.promise });
	const copied = [];
	Object.defineProperty(page.window.navigator, 'clipboard', {
		configurable: true,
		value: { writeText: async (value) => { copied.push(value); } }
	});
	page.button('Publish January…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	const dialog = page.dialog();
	assert.equal(dialog.querySelector('h2').textContent, `Publish the field service schedule for ${january}?`);
	assert.equal(page.document.activeElement, intro(page));
	assert.equal(text(intro(page)), '2 people will get a notice, and everyone will see these names.');
	const warningCallout = dialog.querySelector('.clm-publish-callout--warning');
	assert.ok(warningCallout, 'Needs a look callout is shown');
	assert.equal(text(warningCallout.querySelector('h3')), 'Needs a look (2)');
	assert.deepEqual([...warningCallout.querySelectorAll('.clm-publish-conflict-reason')].map(text), ['Away on this date', 'No longer in the congregation']);
	const offlineCallout = dialog.querySelector('.clm-publish-callout--offline');
	assert.ok(offlineCallout, 'No app: tell them yourself callout is shown');
	assert.equal(text(offlineCallout.querySelector('h3')), 'No app: tell them yourself (1)');
	assert.match(text(offlineCallout.querySelector('li')), /^Sam Example — .*\(Weekday lead\)$/);
	page.button('Copy list', offlineCallout).click();
	await waitFor(() => text(offlineCallout.querySelector('.clm-publish-copy-status')) === 'The list is copied.', 'clipboard copy status');
	assert.equal(copied.length, 1);
	assert.match(copied[0], /^Sam Example — .*\(Weekday lead\)$/);
	const disclosure = dialog.querySelector('details.clm-publish-disclosure');
	assert.ok(disclosure, 'full date list is inside collapsible disclosure when callouts exist');
	assert.equal(disclosure.open, false);
	assert.equal(text(disclosure.querySelector('summary')), 'Show all 4 names by date');
	assert.deepEqual([...dialog.querySelectorAll('.clm-publish-date')].map(text), [
		'Monday, 4 January 2027Jordan Example — Weekday lead (North)Robin Example — Afternoon leadAway on this date',
		'Monday, 11 January 2027Sam Example — Weekday leadNo longer in the congregationNo app',
		'Monday, 18 January 2027No meeting on this date: nobody is told.Kim Example — Weekday lead'
	]);
	assert.deepEqual([...dialog.querySelectorAll('.clm-publish-date li .clm-publish-problem')].map(text), ['Away on this date', 'No longer in the congregation']);
	assert.match(text(dialog), /You can’t go back to a draft afterwards\./);

	page.button('Publish', dialog).click();
	const pendingButton = await waitFor(() => page.hasButton('Publishing…', dialog), 'the button while it is sent')
		.then(() => page.button('Publishing…', dialog));
	assert.equal(pendingButton.disabled, true);
	assert.equal(page.button('Not now', dialog).disabled, true);
	assert.deepEqual(publishRequests(page).map(({ method, body }) => [method, body]), [['POST', { kind: 'service', month: '2027-01', expectedToken: token }]]);
	drafts.now = month('service', { published: true, publishedAt: '2026-12-27 10:00:00' });
	sent.resolve(json({ ...drafts.now, told: 2, withoutApp: 0, offlineFollowUp: [] }));
	await waitFor(() => !page.dialog(), 'the dialog to close');
	const result = page.mount.querySelector('[data-clm-notice="true"]');
	assert.equal(text(result.querySelector('p')), 'Published. 2 people get a notice.');
	assert.equal(page.document.activeElement, result);
	assert.equal(text(bar(page)), 'Published');
});

test('publishing with offline follow-up keeps the dialog open in Published handoff state after refreshing the schedule', async (t) => {
	const detail = month('service', {
		waiting: 2, people: 2, withoutApp: 1, firstDate: '2027-01-04', daysLeft: 8, urgent: true,
		picks: [
			pick('2027-01-04', 'Jordan Example', 'Weekday lead'),
			pick('2027-01-11', 'Sam Example', 'Weekday lead', { noApp: true })
		]
	});
	const drafts = { now: detail };
	const page = await servicePage(t, drafts, {
		publish: () => {
			drafts.now = month('service', { published: true, publishedAt: '2026-12-27 10:00:00' });
			return json({
				...drafts.now,
				told: 1,
				withoutApp: 1,
				offlineFollowUp: [
					{ date: '2027-01-11', participantId: 'Sam Example', name: 'Sam Example', label: 'Weekday lead', context: '' }
				]
			});
		}
	});
	const copied = [];
	Object.defineProperty(page.window.navigator, 'clipboard', {
		configurable: true,
		value: { writeText: async (value) => { copied.push(value); } }
	});
	page.button('Publish January…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.button('Publish', page.dialog()).click();
	await waitFor(() => page.dialog()?.querySelector('h2')?.textContent === 'Published', 'Published handoff view');
	const dialog = page.dialog();
	// Underlying schedule bar is already refreshed before the handoff is shown.
	assert.equal(text(bar(page)), 'Published');
	assert.equal(page.document.activeElement, intro(page));
	assert.equal(text(intro(page)), '1 person gets a notice, and everyone can see these names.');
	assert.deepEqual([...dialog.querySelectorAll('.clm-actions button')].map(text), ['Done'], 'nothing is left to decline');
	assert.doesNotMatch(text(dialog), /go back to a draft/);
	const offlineCallout = dialog.querySelector('.clm-publish-callout--offline');
	assert.ok(offlineCallout);
	assert.match(text(offlineCallout.querySelector('li')), /^Sam Example — .*\(Weekday lead\)$/);
	page.button('Copy list', offlineCallout).click();
	await waitFor(() => copied.length === 1, 'handoff clipboard copy');
	assert.match(copied[0], /^Sam Example — .*\(Weekday lead\)$/);
	page.button('Done', dialog).click();
	await waitFor(() => !page.dialog(), 'dialog closes on Done');
	const result = page.mount.querySelector('[data-clm-notice="true"]');
	assert.equal(text(result.querySelector('p')), 'Published. 1 person gets a notice.');
});

test('the question before a month is archived says that its names would never go out', async (t) => {
	const drafts = { now: month('service', { waiting: 2, people: 2, firstDate: '2027-01-04', daysLeft: 8 }) };
	const page = await servicePage(t, drafts);
	page.answerConfirm(false);
	const question = async () => {
		const asked = page.confirms.length;
		page.button('Archive completed month').click();
		await waitFor(() => page.confirms.length > asked && !page.dialog(), 'the question');
		return page.confirms.at(-1);
	};
	const warning = /2 names in January 2027 are not published yet\. While it is archived nobody can publish them and nobody is reminded\. Publish the month first\./;
	assert.match(await question(), warning);
	// Asked again each time, as the page may be older: then for a date that is over, and for a published month.
	for (const now of [month('service', { waiting: 2, people: 0 }), month('service', { published: true })]) {
		drafts.now = now;
		const said = await question();
		assert.match(said, /Archive the January 2027 service schedule\?/);
		assert.doesNotMatch(said, /not published/);
	}
	drafts.now = month('service', { waiting: 1, people: 1, firstDate: '2027-01-04', daysLeft: 8 });
	assert.match(await question(), /1 name in January 2027 is not published yet\. While it is archived nobody can publish it and/);
	// When WordPress does not answer, what the page was opened with is still a warning.
	drafts.now = () => restError('clm_internal', 'No.', 500);
	assert.match(await question(), warning);
	assert.equal(page.requests.filter((request) => request.method === 'PUT' || request.method === 'POST').length, 0);
});

test('a second click while the question before archiving is on its way asks nothing twice', async (t) => {
	const drafts = { now: month('service', { waiting: 2, people: 2, firstDate: '2027-01-04', daysLeft: 8 }) };
	const page = await servicePage(t, drafts);
	page.answerConfirm(false);
	const late = deferred();
	const reads = () => page.requests.filter((request) => request.method === 'GET' && request.path.startsWith('schedule-drafts')).length;
	const before = reads();
	drafts.now = () => late.promise;
	const archive = page.button('Archive completed month');
	archive.click();
	archive.click();
	assert.equal(archive.getAttribute('aria-busy'), 'true');
	late.resolve(json(month('service', { waiting: 2, people: 2, firstDate: '2027-01-04', daysLeft: 8 })));
	await waitFor(() => page.confirms.length === 1 && !page.dialog(), 'the question');
	assert.equal(archive.hasAttribute('aria-busy'), false);
	assert.equal(reads(), before + 1);
	// Answered, it asks again.
	archive.click();
	await waitFor(() => page.confirms.length === 2 && !page.dialog(), 'the question again');
});

test('Not now changes nothing and gives the focus back to the button of the bar', async (t) => {
	const page = await servicePage(t, { now: month('service', { waiting: 1, people: 0, picks: [pick('2027-01-04', 'Pat Visitor', 'Weekday lead', { participantId: null })] }) });
	page.button('Publish January…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	assert.equal(text(intro(page)), 'Everyone will see these names. Nobody gets a notice.');
	page.button('Not now', page.dialog()).click();
	await waitFor(() => !page.dialog(), 'the dialog to close');
	assert.equal(page.document.activeElement, page.button('Publish January…'));
	assert.equal(page.button('Publish January…').hasAttribute('aria-busy'), false);
	assert.equal(page.writes().length, 0);
});

test('when the draft changed meanwhile the dialog shows it again, and Publish sends the new token', async (t) => {
	const drafts = { now: month('service', { waiting: 1, people: 1, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] }) };
	const changed = 'b'.repeat(64);
	const page = await servicePage(t, drafts, {
		publish(request) {
			if (request.body.expectedToken !== changed) {
				drafts.now = month('service', { waiting: 2, people: 2, stateToken: changed, picks: [pick('2027-01-04', 'Robin Example', 'Weekday lead'), pick('2027-01-11', 'Sam Example', 'Weekday lead')] });
				return restError('clm_draft_changed', 'The draft changed.', 409);
			}
			drafts.now = month('service', { published: true, publishedAt: '2026-12-27 10:00:00' });
			return json({ ...drafts.now, told: 1 });
		}
	});
	page.button('Publish January…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.button('Publish', page.dialog()).click();
	await waitFor(() => page.dialog().querySelector('[role="alert"]')?.textContent === 'The draft changed. Look at it again.', 'what happened');
	await waitFor(() => page.hasButton('Publish', page.dialog()), 'the button again');
	assert.equal(page.button('Publish', page.dialog()).disabled, false);
	assert.equal(page.document.activeElement, page.dialog().querySelector('[role="alert"]'), 'focus moves to the warning banner');
	assert.match(text(intro(page)), /^2 people will get a notice/);
	assert.deepEqual([...page.dialog().querySelectorAll('li strong')].map(text), ['Robin Example', 'Sam Example']);
	page.button('Publish', page.dialog()).click();
	await waitFor(() => !page.dialog(), 'the dialog to close');
	assert.deepEqual(publishRequests(page).map(({ body }) => body.expectedToken), [token, changed]);
	assert.match(text(page.mount.querySelector('[data-clm-notice="true"]')), /^Published\. 1 person gets a notice\./);
});

test('a month somebody else published meanwhile says so, before the dialog and in it', async (t) => {
	const waits = month('service', { waiting: 1, people: 1, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] });
	const done = month('service', { published: true, publishedAt: '2026-12-27 10:00:00' });
	const drafts = { now: waits };
	const page = await servicePage(t, drafts, {
		publish() {
			drafts.now = done;
			return restError('clm_nothing_to_publish', 'Nothing.', 409);
		}
	});
	const told = () => page.mount.querySelector('[data-clm-notice="true"]');
	page.button('Publish January…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.button('Publish', page.dialog()).click();
	await waitFor(() => !page.dialog(), 'the dialog to close');
	assert.match(text(told()), /^It was published already\./);
	assert.equal(page.document.activeElement, told());
	assert.equal(text(bar(page)), 'Published');

	drafts.now = waits;
	page.button('Next month →').click();
	await waitFor(() => page.requests.some((request) => request.path === 'service-schedule' && request.query.month === '2'), 'February');
	await waitFor(() => page.hasButton('← Previous month'), 'the way back');
	page.button('← Previous month').click();
	await waitFor(() => page.hasButton('Publish January…'), 'January again');
	drafts.now = done;
	page.button('Publish January…').click();
	await waitFor(() => text(bar(page)) === 'Published', 'the bar');
	await waitFor(() => /^It was published already\./.test(text(told() || page.mount)), 'what happened');
	assert.equal(page.dialog(), null);
	assert.equal(publishRequests(page).length, 1);
});

test('another refusal stays in the dialog, and nothing is said to be published', async (t) => {
	const page = await servicePage(t, { now: month('service', { waiting: 1, people: 1, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] }) }, {
		publish: () => restError('clm_forbidden', 'You cannot publish this schedule.', 403)
	});
	page.button('Publish January…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.button('Publish', page.dialog()).click();
	await waitFor(() => /You cannot publish this schedule\./.test(page.dialog().textContent), 'the refusal');
	assert.equal(page.button('Publish', page.dialog()).disabled, false);
	assert.equal(page.mount.querySelector('[data-clm-notice="true"]'), null);
});

test('an archived month disables Publish and shows the archived warning on open, on 409 month_archived, and after draft_changed', async (t) => {
	const archivedCopy = 'This month is archived. Restore it in WordPress before you publish it.';

	// 1. Archived between page load and clicking Publish (initial open of dialog sees archived: true).
	const draftsOpen = { now: month('service', { waiting: 1, people: 1, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] }) };
	const pageOpen = await servicePage(t, draftsOpen);
	draftsOpen.now = month('service', { waiting: 1, people: 1, archived: true, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] });
	pageOpen.button('Publish January…').click();
	await waitFor(() => pageOpen.dialog(), 'the archived dialog');
	assert.equal(pageOpen.button('Publish', pageOpen.dialog()).disabled, true);
	assert.equal(pageOpen.dialog().querySelector('[role="alert"]').textContent, archivedCopy);
	assert.equal(pageOpen.document.activeElement, pageOpen.dialog().querySelector('[role="alert"]'));
	pageOpen.button('Not now', pageOpen.dialog()).click();
	await waitFor(() => !pageOpen.dialog(), 'archived dialog closes');

	// 2. HTTP 409 month_archived during Publish disables Publish and focuses the archived warning.
	const pageRace = await servicePage(t, { now: month('service', { waiting: 1, people: 1, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] }) }, {
		publish: () => restError('clm_month_archived', 'This month is archived. Restore it before publishing.', 409)
	});
	pageRace.button('Publish January…').click();
	await waitFor(() => pageRace.dialog(), 'the dialog');
	pageRace.button('Publish', pageRace.dialog()).click();
	await waitFor(() => pageRace.dialog().querySelector('[role="alert"]')?.textContent === archivedCopy, 'the archived warning');
	assert.equal(pageRace.button('Publish', pageRace.dialog()).disabled, true);
	assert.equal(pageRace.document.activeElement, pageRace.dialog().querySelector('[role="alert"]'));
	assert.equal(pageRace.mount.querySelector('[data-clm-notice="true"]'), null);

	// 3. draft_changed reload returns archived: true -> disables Publish and focuses the archived warning.
	const draftsChanged = { now: month('service', { waiting: 1, people: 1, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] }) };
	const pageChanged = await servicePage(t, draftsChanged, {
		publish() {
			draftsChanged.now = month('service', { waiting: 1, people: 1, archived: true, stateToken: 'c'.repeat(64), picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] });
			return restError('clm_draft_changed', 'The draft changed.', 409);
		}
	});
	pageChanged.button('Publish January…').click();
	await waitFor(() => pageChanged.dialog(), 'the dialog');
	pageChanged.button('Publish', pageChanged.dialog()).click();
	await waitFor(() => pageChanged.dialog().querySelector('[role="alert"]')?.textContent === archivedCopy, 'archived after draft_changed');
	assert.equal(pageChanged.button('Publish', pageChanged.dialog()).disabled, true);
	assert.equal(pageChanged.document.activeElement, pageChanged.dialog().querySelector('[role="alert"]'));
});

test('a network timeout after publish verifies via GET schedule-drafts and closes when published', async (t) => {
	const drafts = { now: month('service', { waiting: 1, people: 1, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] }) };
	const page = await servicePage(t, drafts, {
		publish() {
			drafts.now = month('service', { published: true, publishedAt: '2026-12-27 10:00:00' });
			return Promise.reject(new TypeError('Network timeout'));
		}
	});
	page.button('Publish January…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.button('Publish', page.dialog()).click();
	await waitFor(() => !page.dialog(), 'dialog closes after verification');
	assert.equal(publishRequests(page).length, 1, 'no second automatic POST');
	assert.match(text(page.mount.querySelector('[data-clm-notice="true"]')), /^Published\./);
	assert.equal(text(bar(page)), 'Published');
});

test('a publish without an answer that did not go through says so in our words, not the browser\u2019s', async (t) => {
	const page = await servicePage(t, { now: month('service', { waiting: 1, people: 1, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] }) }, {
		publish: () => Promise.reject(new TypeError('Failed to fetch'))
	});
	page.button('Publish January…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	page.button('Publish', page.dialog()).click();
	await waitFor(() => page.dialog().querySelector('[role="alert"]')?.textContent, 'what happened');
	assert.equal(page.dialog().querySelector('[role="alert"]').textContent, 'The draft is still waiting to be published. Look at it again.');
	await waitFor(() => page.hasButton('Publish', page.dialog()), 'Publish again');
	assert.equal(publishRequests(page).length, 1);
});

test('when both publish and verification fail, the dialog shows Check status and redraws on dismiss', async (t) => {
	const uncertainCopy = 'WordPress did not answer, so it is not certain that this was published. Check your connection and try again.';
	const drafts = { now: month('service', { waiting: 1, people: 1, picks: [pick('2027-01-04', 'Jordan Example', 'Weekday lead')] }) };
	const page = await servicePage(t, drafts, {
		publish: () => restError('clm_internal', 'Gateway timeout', 504)
	});
	page.button('Publish January…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	drafts.now = () => Promise.reject(new TypeError('Offline'));
	page.button('Publish', page.dialog()).click();
	await waitFor(() => page.dialog().querySelector('[role="alert"]')?.textContent === uncertainCopy, 'uncertain banner');
	await waitFor(() => page.hasButton('Check status', page.dialog()), 'Check status button');
	assert.equal(page.document.activeElement, page.dialog().querySelector('[role="alert"]'));
	assert.equal(publishRequests(page).length, 1);

	// Check status runs read-only GET schedule-drafts and restores Publish when names still wait.
	const answer = deferred();
	drafts.now = () => answer.promise;
	const asked = draftRequests(page).length;
	page.button('Check status', page.dialog()).click();
	await waitFor(() => draftRequests(page).length > asked, 'the question');
	assert.equal(page.button('Check status', page.dialog()).disabled, true);
	assert.doesNotMatch(page.dialog().textContent, /Publishing/, 'nothing is published while it asks');
	answer.resolve(json(month('service', { waiting: 1, people: 1, stateToken: 'd'.repeat(64), picks: [pick('2027-01-04', 'Casey Example', 'Weekday lead')] })));
	await waitFor(() => page.dialog().textContent.includes('Casey Example'), 'updated draft list');
	await waitFor(() => page.hasButton('Publish', page.dialog()), 'Publish restored');
	assert.equal(publishRequests(page).length, 1, 'Check status never sends POST');

	// Dismissing after an uncertain outcome triggers redraw().
	drafts.now = month('service', { published: true, publishedAt: '2026-12-27 10:00:00' });
	page.button('Not now', page.dialog()).click();
	await waitFor(() => !page.dialog(), 'dialog closes');
	await waitFor(() => bar(page) && text(bar(page)) === 'Published', 'page redraws on dismiss');
});

test('a waiting name of the service schedule has the badge, and the message to copy says that it is a draft', async (t) => {
	const page = await servicePage(t, { now: month('service', { waiting: 1, people: 1 }) }, {
		assignments: [
			{ id: 'a1', kind: 'weekday_group_lead', date: '2027-01-04', participantId: 'p1', participantName: 'Jordan Example', groupId: 1, groupLabel: 'North', rowVersion: 1, draft: true },
			{ id: 'a2', kind: 'weekday_group_lead', date: '2027-01-11', participantId: 'p2', participantName: 'Sam Example', groupId: 1, groupLabel: 'North', rowVersion: 1 }
		]
	});
	const names = [...page.mount.querySelectorAll('.clm-service-entry p')].map(text);
	assert.ok(names.includes('Jordan Example · North Draft'), names.join(' | '));
	assert.ok(names.includes('Sam Example · North'), names.join(' | '));
	const message = [...page.mount.querySelectorAll('textarea')].find((area) => area.value.startsWith('Service schedule'));
	assert.match(message.value, /^Service schedule — January 2027\nDraft, not published yet\n/);
});

const person = (id, firstName, lastName) => ({ id, groupId: 1, firstName, lastName, gender: 'M', active: true, leaveDate: null });
const brothers = [person('sam', 'Sam', 'Example'), person('kim', 'Kim', 'Example')];
const supportWeek = (assignments) => ({
	id: 'w1', weekDate: 'JANUARY 4-10', month: 1, year: 2027, meetingDate: '2027-01-07', weekendDate: '2027-01-10', nominalMeetingDate: '2027-01-07',
	cancelled: false, circuitVisit: false, rescheduled: false, circuitVisitLabels: [], cancellingEventLabels: [], assignments
});

test('the support roster marks a name when it is saved, and only the newest answer of the bar counts', async (t) => {
	const answers = [];
	let held = false;
	const page = startConsole(t, {
		module: 'support',
		search: '&month=2027-01',
		caps: { clm_manage_support_roster: true },
		siteDate: today,
		config: { congregationProfile: { supportRoles: {
			attendant1: { label: 'Attendant', enabled: true, meetingScope: 'both' }, usher: { label: 'Usher', enabled: true, meetingScope: 'midweek' }
		} } },
		answer(request) {
			if (request.path === 'schedule-drafts') {
				if (!held) return json(month('support', { waiting: 1, people: 1 }));
				answers.push(deferred());
				return answers.at(-1).promise;
			}
			if (request.path === 'ui-preferences') return json({ siteDate: today, supportArchivedMonths: [] });
			if (request.path === 'support' && request.method === 'PUT') {
				const { participantId, role } = request.body;
				return json({ success: true, stateToken: 's'.repeat(64), assignment: participantId ? { id: `a-${role}`, participantId, ...(role === 'usher' ? { draft: true } : {}) } : null });
			}
			if (request.path === 'support') return json({ weeks: [supportWeek({ attendant1: { id: 'a-1', participantId: 'sam', participant: brothers[0], draft: true } })] });
			if (request.path === 'participants/directory') return json({ participants: brothers });
			if (request.path === 'groups') return json({ groups: [{ id: 1, label: 'North', active: true }] });
			if (request.path === 'support/revisions') return json({ assignmentCount: 1, autoFillCount: 0, stateToken: 's'.repeat(64), revisions: [] });
			return null;
		}
	});
	const picker = (role) => page.mount.querySelector(`select[aria-label="${role} assignment for JANUARY 4-10"]`);
	await waitFor(() => picker('Attendant'), 'the roster');
	const badgeOf = (role) => page.document.getElementById(picker(role).getAttribute('aria-describedby') || '');
	assert.equal(text(badgeOf('Attendant')), 'Draft');
	assert.equal(badgeOf('Usher'), null);
	assert.match(text(bar(page)), /1 name is hidden from publishers\./);
	assert.match(text(page.mount), /The names it chooses stay a draft until you publish them\./);

	held = true;
	page.set(picker('Usher'), 'kim');
	await waitFor(() => badgeOf('Usher') !== null, 'the badge of the new name');
	page.set(picker('Attendant'), '');
	await waitFor(() => badgeOf('Attendant') === null, 'the badge that is gone');
	await waitFor(() => answers.length === 2, 'both answers of the bar');
	answers[1].resolve(json(month('support', { waiting: 3, people: 3 })));
	await waitFor(() => /3 names are hidden/.test(bar(page).textContent), 'the newest answer');
	answers[0].resolve(json(month('support', { waiting: 9, people: 9 })));
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.match(text(bar(page)), /3 names are hidden from publishers\./);
	assert.equal(page.requests.filter((request) => request.path === 'support' && request.method === 'GET').length, 1, 'the roster itself is not loaded again');
});

const midweekPart = (assignment) => ({
	id: 'part-1', partNumber: 4, section: 'ministry', partType: 'conversation', title: 'Conversation', duration: 3, requiresAssistant: false, delegated: false,
	assignments: [assignment]
});
// A week belongs to the month of its Monday, whatever month its own row names.
const midweek = {
	id: 'week-1', weekDate: 'DECEMBER 28-JANUARY 3', weekStart: '2026-12-28', meetingDate: '2026-12-31',
	month: 1, year: 2027, bibleReading: 'ISAIAH 1', cancelled: false, classroomCount: 1
};

test('the meeting schedule has the bar on the month and on a week, badges on the board and words on the slip', async (t) => {
	const student = { id: 'p-amy', firstName: 'Amy', lastName: 'Student', gender: 'F', hasMobileApp: true };
	const parts = [midweekPart({ id: 'a-1', role: 'student', classroom: 'main', participantId: student.id, participant: student, draft: true })];
	const page = startConsole(t, {
		module: 'schedule',
		search: '&month=2026-12',
		caps: { clm_manage_meeting_program: true },
		siteDate: '2026-11-10',
		answer(request) {
			if (request.path === 'schedule-drafts') return json(month('midweek', { month: request.query.month, waiting: 1, people: 1 }));
			if (request.path === 'weeks') return json({ weeks: [{ ...midweek, parts }] });
			if (request.path === 'weeks/week-1') return json({ ...midweek, parts });
			if (request.path === 'weeks/week-1/auto-assign') return json({ assigned: 1, skipped: 0 });
			if (request.path === 'schedule/months') return json({ months: ['2026-12'] });
			if (request.path === 'groups') return json({ groups: [] });
			if (request.path === 'events') return json({ events: [] });
			if (request.path === 'ui-preferences') return json({ siteDate: '2026-11-10', scheduleArchivedMonths: [] });
			return json({ revisions: [], assignmentCount: 0, stateToken: null });
		}
	});
	await waitFor(() => page.hasButton('Assign people'), 'the month');
	assert.equal(page.requests.find((request) => request.path === 'weeks').query.month, '12', 'the month of the address is opened');
	assert.ok(page.hasButton('Publish December…'));
	assert.match(text(page.mount), /Existing manual assignments are kept\. The names stay a draft until you publish them\./);

	page.button('Assign people').click();
	await waitFor(() => page.mount.querySelector('.clm-schedule-slips'), 'the week');
	assert.deepEqual(draftRequests(page).map(({ query }) => query), [{ kind: 'midweek', month: '2026-12' }, { kind: 'midweek', month: '2026-12' }]);
	assert.ok(page.hasButton('Publish December…'));
	const slot = [...page.mount.querySelectorAll('.clm-assignment-slot')].find((item) => item.textContent.includes('Amy Student'));
	assert.equal(text(slot.querySelector('.clm-badge.is-draft')), 'Draft');
	assert.match(slot.getAttribute('aria-label'), /^Student Amy Student Draft Change person: /);
	const slips = page.mount.querySelector('.clm-schedule-slips');
	assert.equal(text(slips.querySelector('.clm-schedule-slip-header .is-draft')), 'Draft');
	const slip = [...slips.querySelectorAll('.clm-schedule-slip-preview')].find((area) => !area.hidden);
	assert.match(slip.value, /\(S-89\)\nDraft, not published yet\n/);

	page.button('Auto-fill assignments').click();
	await waitFor(() => /1 slot assigned; 0 left unassigned\. The names stay a draft until you publish them\./.test(page.mount.textContent), 'the result');
	assert.equal(draftRequests(page).length, 3, 'the bar is asked for again after auto-fill');
});

test('public talks have a bar for each month with waiting talks, and a badge for each of the names that wait', async (t) => {
	const talk = (id, date, extra) => ({
		id, date, title: 'A Talk', talkNumber: 12, isLocal: true, speakerName: 'Sam Speaker', chairmanName: 'Cal Chairman', watchtowerReaderName: 'Rob Reader',
		status: 'planned', rowVersion: 1, ...extra
	});
	const later = month('publicTalks', { month: '2027-02', waiting: 2, people: 2 });
	const sooner = month('publicTalks', { waiting: 4, people: 4, firstDate: '2027-01-03', daysLeft: 7, urgent: true });
	const drafts = { now: [month('midweek', { waiting: 7 }), sooner, later] };
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true },
		siteDate: today,
		answer(request) {
			if (request.path === 'schedule-drafts') {
				return json(request.query.kind
					? { ...drafts.now.find((item) => item.kind === request.query.kind && item.month === request.query.month), picks: [pick('2027-02-07', 'Pat Visitor', 'Public talk', { context: 'No. 12 — A Talk', participantId: null }), pick('2027-02-07', '', 'Public talk')] }
					: { drafts: drafts.now });
			}
			if (request.path === 'talks') {
				return json({ talks: [
					talk('t1', '2027-01-03', { draftRoles: ['speaker', 'watchtowerReader'] }),
					talk('t2', '2027-01-10', { draftRoles: ['chairman', 'host'], isLocal: false, hospitalityHost: 'Hal Host' }),
					talk('t3', '2027-01-17', {})
				] });
			}
			if (request.path === 'weekend-meetings') {
				return json({ conductorsEnabled: true, weekends: ['2027-01-03', '2027-01-10'].map((date, index) => ({
					date, circuitVisit: null, conductor: { participantId: 'con', name: 'Con Ductor', regular: false, needed: false, reason: null, version: 'v1', ...(index === 0 ? { draft: true } : {}) }
				})) });
			}
			return null;
		}
	});
	await waitFor(() => page.hasButton('Add talk'), 'the talks');
	assert.deepEqual(draftRequests(page).map(({ query }) => query), [{}]);
	const notices = [...bar(page).querySelectorAll('.clm-draft-notice')];
	assert.equal(notices.length, 2, 'only the public talks, not the midweek schedule');
	assert.match(text(notices[0]), /^Draft January 2027 is not published yet\. 4 names are hidden from publishers\. The first is on Sunday 3 January\. ?Publish January…$/);
	assert.match(text(notices[1]), /^Draft February 2027 is not published yet\. 2 names .* ?Publish February…$/);
	const rows = [...page.mount.querySelectorAll('tbody tr')].map((row) => [...row.children].slice(3, 7).map(text));
	assert.match(rows[0][0], /^Sam Speaker Draft/);
	assert.deepEqual(rows[0].slice(1), ['Cal Chairman', 'Con Ductor Draft', 'Rob Reader Draft']);
	assert.match(rows[1][0], /^Sam Speaker(?! Draft).*Hosted by Hal Host Draft$/);
	assert.deepEqual(rows[1].slice(1), ['Cal Chairman Draft', 'Con Ductor', 'Rob Reader']);
	assert.equal(page.mount.querySelectorAll('tbody tr:nth-child(3) .is-draft').length, 0);

	page.button('Publish February…').click();
	await waitFor(() => page.dialog(), 'the dialog');
	assert.equal(page.dialog().querySelector('h2').textContent, 'Publish the public talks for February 2027?');
	assert.deepEqual([...page.dialog().querySelectorAll('li')].map(text), ['Pat Visitor — Public talk (No. 12 — A Talk)', 'No speaker yet — Public talk']);
});

const toldNow = 'This month is published, so everyone who loses a coming assignment they could already see gets a notice now. Names that Auto-fill chooses after this wait until you publish them.';
const perhapsTold = toldNow.replace('This month is published, so', 'If this month is published,');
/** What the question says, by what WordPress answered for the bar. */
const removals = [
	['a published month', () => json(month('support', { published: true, publishedAt: '2026-12-20 09:15:00' })), toldNow],
	['a draft month', () => json(month('support', { waiting: 2, people: 2 })), null],
	['a month of which nothing is known', () => restError('clm_internal', 'No.', 500), perhapsTold]
];

test('Reset auto-fill says that people are told now, in a month that is published', async (t) => {
	for (const [name, answer, note] of removals) {
		await t.test(name, async (st) => {
			const page = startConsole(st, {
				module: 'support',
				search: '&month=2027-01',
				caps: { clm_manage_support_roster: true },
				siteDate: today,
				config: { congregationProfile: { supportRoles: { usher: { label: 'Usher', enabled: true, meetingScope: 'midweek' } } } },
				answer(request) {
					if (request.path === 'schedule-drafts') return answer();
					if (request.path === 'ui-preferences') return json({ siteDate: today, supportArchivedMonths: [] });
					if (request.path === 'support') return json({ weeks: [supportWeek({ usher: { id: 'a-1', participantId: 'sam', participant: brothers[0], source: 'auto_fill' } })] });
					if (request.path === 'participants/directory') return json({ participants: brothers });
					if (request.path === 'groups') return json({ groups: [{ id: 1, label: 'North', active: true }] });
					if (request.path === 'support/revisions') return json({ assignmentCount: 1, autoFillCount: 1, stateToken: 's'.repeat(64), revisions: [] });
					return null;
				}
			});
			page.answerConfirm(false);
			await waitFor(() => page.hasButton('Reset auto-fill'), 'the roster');
			page.button('Reset auto-fill').click();
			await waitFor(() => page.confirms.length === 1, 'the question');
			const lines = page.confirms[0].split('\n');
			assert.match(lines[0], /^Only assignments still identified as Auto-fill choices/);
			assert.deepEqual(lines.slice(2), note ? [note] : []);
			assert.deepEqual(page.writes(), []);
		});
	}
});

test('clearing a month of the meeting schedule says that people are told now, in a month that is published', async (t) => {
	for (const [name, answer, note] of removals) {
		await t.test(name, async (st) => {
			const page = startConsole(st, {
				module: 'schedule',
				search: '&month=2026-12',
				caps: { clm_manage_meeting_program: true },
				siteDate: '2026-11-10',
				answer(request) {
					// The bar asks for the month that is shown.
					if (request.path === 'schedule-drafts') {
						const reply = answer();
						return reply.ok ? reply.json().then((detail) => json({ ...detail, kind: 'midweek', month: request.query.month })) : reply;
					}
					if (request.path === 'weeks') return json({ weeks: [{ ...midweek, parts: [] }] });
					if (request.path === 'schedule/months') return json({ months: ['2026-12'] });
					if (request.path === 'groups') return json({ groups: [] });
					if (request.path === 'events') return json({ events: [] });
					if (request.path === 'ui-preferences') return json({ siteDate: '2026-11-10', scheduleArchivedMonths: [] });
					return json({ revisions: [], assignmentCount: 3, stateToken: 's'.repeat(64) });
				}
			});
			page.answerConfirm(false);
			await waitFor(() => page.hasButton('Clear this month’s assignments'), 'the month');
			page.button('Clear this month’s assignments').click();
			await waitFor(() => page.confirms.length === 1, 'the question');
			assert.deepEqual(page.confirms[0].split('\n').slice(2), note ? [note] : []);
			assert.deepEqual(page.writes(), []);
		});
	}
});

test('the preview of auto-fill for talks says that a replaced speaker is told now', async (t) => {
	const note = 'A speaker whose published talk goes to somebody else is told now. The new speaker waits until you publish.';
	for (const [replacesTalkId, said] of [['t1', true], [null, false]]) {
		const page = startConsole(t, {
			module: 'talks',
			caps: { clm_manage_public_talks: true },
			siteDate: today,
			answer(request) {
				if (request.path === 'schedule-drafts') return json({ drafts: [] });
				if (request.path === 'talks') return json({ talks: [] });
				if (request.path === 'weekend-meetings') return json({ conductorsEnabled: false, weekends: [] });
				if (request.path === 'public-talk-auto-fill/preview') {
					return json({ preview: { proposals: [{ date: '2027-01-10', participantId: 'sam', participantName: 'Sam Example', outlineNumber: 12, title: 'A Talk', replacesTalkId }], kept: [], unfilled: [] } });
				}
				return null;
			}
		});
		await waitFor(() => page.hasButton('Auto-fill'), 'the talks');
		page.button('Auto-fill').click();
		await waitFor(() => page.hasButton('Preview'), 'the auto-fill screen');
		page.button('Preview').click();
		await waitFor(() => page.hasButton('Save this plan'), 'the preview');
		assert.equal(text(page.document.getElementById('clm-talk-autofill-result')).includes(note), said);
		// Nothing was left out or kept, so the preview has no line about it: not the word "null" either.
		assert.doesNotMatch(page.document.getElementById('clm-talk-autofill-result').textContent, /null/);
	}
});

/** The Overview, with every schedule in the navigation. */
function overview(t, caps, answer) {
	return startConsole(t, {
		module: 'dashboard',
		caps,
		siteDate: today,
		config: { navigation: {
			schedule: { hub: 'meetings', page: 'clm-overseer-meetings', tab: 'schedule' },
			support: { hub: 'meetings', page: 'clm-overseer-meetings', tab: 'support' }
		} },
		answer(request) {
			if (request.path === 'me') return json({ stats: {} });
			if (request.path === 'schedule-drafts') return answer(request);
			return json({});
		}
	});
}

test('the Overview warns of each urgent month, with a link that opens that schedule on that month', async (t) => {
	const page = overview(t, { clm_manage_support_roster: true }, () => json({ drafts: [
		{ ...contract.drafts.find((item) => item.kind === 'support') },
		month('midweek', { waiting: 23, people: 20, firstDate: '2027-01-14', daysLeft: 18 })
	] }));
	const panel = () => page.mount.querySelector('.clm-urgent-drafts');
	await waitFor(() => panel() && !panel().hidden, 'the warning');
	const warnings = [...panel().querySelectorAll('.notice')];
	assert.equal(warnings.length, 1, 'only what is urgent');
	assert.ok(warnings[0].classList.contains('notice-error'));
	assert.equal(text(warnings[0].querySelector('p')), 'Support roster: January 2030 is not published yet. 2 names are hidden from publishers. The first is tomorrow.');
	const link = warnings[0].querySelector('a');
	assert.equal(link.textContent, 'Open the support roster');
	assert.equal(link.getAttribute('aria-label'), 'Open the support roster: January 2030');
	assert.equal(link.getAttribute('href'), '?page=clm-overseer-meetings&tab=support&month=2030-01');
	assert.deepEqual(draftRequests(page).map(({ query }) => query), [{}]);
});

test('the Overview shows nothing when nothing is urgent, and asks nothing for who plans no schedule', async (t) => {
	const calm = overview(t, { clm_manage_meeting_program: true }, () => json({ drafts: [month('midweek', { waiting: 3 })] }));
	await waitFor(() => draftRequests(calm).length === 1 && calm.mount.querySelector('.clm-urgent-drafts'), 'the answer');
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(calm.mount.querySelector('.clm-urgent-drafts').hidden, true);

	const other = overview(t, { clm_view_participants: true }, () => json({ drafts: [] }));
	await waitFor(() => /Signed in as/.test(other.mount.textContent), 'the Overview');
	assert.equal(draftRequests(other).length, 0);
	assert.equal(other.mount.querySelector('.clm-urgent-drafts'), null);
});

test('the Overview says when the drafts cannot be loaded, and asks again', async (t) => {
	let fail = true;
	const page = overview(t, { clm_manage_support_roster: true }, () => (fail ? restError('clm_internal', 'No.', 500) : json({ drafts: [] })));
	await waitFor(() => /It could not be loaded whether a schedule still waits to be published\./.test(page.mount.textContent), 'the message');
	fail = false;
	page.button('Try again').click();
	await waitFor(() => page.mount.querySelector('.clm-urgent-drafts').hidden, 'no warning');
});
