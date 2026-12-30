// Node-native tests of the WordPress console's Branch report (S-1) page (assets/admin-app.js).
// The filename avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const figures = (reports, bibleStudies, hours) => ({ reports, bibleStudies, hours });

function october(changes = {}) {
	return {
		month: 10, year: 2026, state: 'open', start: { month: 9, year: 2026 }, next: { month: 10, year: 2026 },
		numbers: {
			publishers: figures(40, 12, 0), auxiliaryPioneers: figures(3, 2, 90), regularPioneers: figures(5, 9, 260.5), total: figures(48, 23, 350.5),
			lateReports: 1, fieldMissionaries: 1, notShared: 2, creditHours: 12, missing: 1, activePublishers: 52, weekendAttendance: 91
		},
		late: [{ month: 9, year: 2026, firstName: 'Lars', lastName: 'Example', category: 'auxiliaryPioneers', bibleStudies: 1, hours: 30 }],
		leftOut: [{ firstName: 'Mona', lastName: 'Example', reports: 2, from: { month: 1, year: 2026 }, to: { month: 2, year: 2026 } }],
		missing: [{ firstName: 'Paul', lastName: 'Example', group: 'Group 1' }],
		cameLater: [], changed: [], sentAt: null, sentBy: null,
		canMarkSent: true, canReopen: false, countedReports: ['0123456789abcdef'],
		...changes
	};
}

const sentOctober = () => october({
	state: 'sent', next: { month: 11, year: 2026 }, sentAt: '2026-11-05T09:00:00Z', sentBy: 'Sam Secretary',
	canMarkSent: false, canReopen: true, countedReports: [], leftOut: [],
	changed: [
		{ month: 10, year: 2026, firstName: 'Rita', lastName: 'Example', sent: { category: 'regularPioneers', bibleStudies: 3, hours: 50 }, now: { category: 'regularPioneers', bibleStudies: 3, hours: 55 }, deleted: false },
		{ month: 10, year: 2026, firstName: 'Gus', lastName: 'Example', sent: { category: 'publishers', bibleStudies: 0, hours: null }, now: null, deleted: true }
	],
	cameLater: [{ firstName: 'Paul', lastName: 'Example', countedIn: null }]
});

async function openPage(t, answer) {
	const page = startConsole(t, {
		module: 'records',
		siteDate: '2026-11-15',
		config: { canManageCongregationRecords: true },
		answer: (request) => {
			if (request.path === 'ui-preferences') return json({ siteDate: '2026-11-15' });
			return request.path.startsWith('branch-report') || request.path.startsWith('exports') ? answer(request) : json({});
		}
	});
	await waitFor(() => page.hasButton('Branch report (S-1)'), 'the records page');
	page.button('Branch report (S-1)').click();
	await waitFor(() => page.document.querySelector('[name="branchReportMonth"]'), 'the branch report');
	const text = () => page.mount.textContent;
	const posts = () => page.requests.filter((request) => request.method === 'POST');
	return { page, text, posts };
}

test('shows the numbers, the late reports by name and month, and who is missing', async (t) => {
	const { page, text, posts } = await openPage(t, () => json(october()));
	assert.deepEqual(page.requests.find((request) => request.path === 'branch-report').query, {}, 'the server chooses the month');
	assert.equal(page.document.querySelector('[name="branchReportMonth"]').value, '10');
	const rows = [...page.mount.querySelectorAll('tbody tr')].map((row) => [...row.children].map((cell) => cell.textContent));
	assert.deepEqual(rows.slice(0, 4), [
		['Publishers', '40', '12', '—'],
		['Auxiliary pioneers', '3', '2', '90'],
		['Regular pioneers (and special pioneers)', '5', '9', '260.5'],
		['Total', '48', '23', '350.5']
	]);
	assert.ok(rows.some((row) => row.join('|') === 'Lars Example|September 2026|Auxiliary pioneer, Bible studies: 1, hours: 30'));
	assert.ok(rows.some((row) => row.join('|') === 'Paul Example|Group 1'));
	assert.ok(rows.some((row) => row.join('|') === 'Mona Example|2|January 2026 to February 2026'));
	assert.match(text(), /1 field missionary is counted with the publishers, as in the app\./);
	assert.ok(rows.some((row) => row.join('|') === 'Credit hours (not in the hours above)|12'));
	assert.match(text(), /The Monthly summary \(S-1\) in the app can differ: it leaves out late reports and counts every report of the month\./);
	assert.match(text(), /from another congregation, set the Join date on the publisher record\./);
	assert.match(text(), /If the person already belonged here then, set the right Join date on the publisher record\./);
	assert.doesNotMatch(text(), /Check the pioneer status/);
	assert.equal(posts().length, 0);
});

test('asks before it marks the month as sent, and sends exactly the reports it showed', async (t) => {
	let sent = false;
	const { page, text, posts } = await openPage(t, ({ method }) => {
		if (method === 'POST') sent = true;
		return json(sent ? sentOctober() : october());
	});
	page.answerConfirm(null);
	page.button('S-1 sent').click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	const asked = page.document.querySelector('.clm-dialog-confirm table');
	[...page.document.querySelectorAll('.clm-dialog-confirm button')].find((item) => item.textContent === 'Cancel').click();
	await waitFor(() => !page.document.querySelector('.clm-dialog-confirm'), 'the page again');
	assert.match(page.confirms[0], /Are these the numbers you typed into the branch’s form\?/);
	assert.match(asked.textContent, /Publishers4012—Auxiliary pioneers3290Regular pioneers \(and special pioneers\)59260\.5Total4823350\.5/);
	assert.match(page.confirms[0], /1 late report from an earlier month is in these numbers\.\n1 report is still missing\. What comes in later counts in the next S-1\./);
	assert.equal(posts().length, 0);

	page.answerConfirm(true);
	page.button('S-1 sent').click();
	await waitFor(() => /The S-1 for October 2026 is marked as sent\./.test(text()), 'the confirmation');
	assert.deepEqual(posts().map(({ path, body }) => [path, body]), [['branch-report/sent', { month: 10, year: 2026, reports: ['0123456789abcdef'] }]]);
	assert.match(page.document.activeElement.textContent, /marked as sent/);
	assert.match(text(), /by Sam Secretary\. The numbers stay as they were sent\./);
	assert.match(text(), /Regular pioneer, Bible studies: 3, hours: 50Regular pioneer, Bible studies: 3, hours: 55/);
	assert.match(text(), /Gus ExampleOctober 2026Publisher, Bible studies: 0, hours: —Deleted/);
	assert.match(text(), /Paul ExampleNext S-1 \(November 2026\)/);
	assert.equal(page.hasButton('S-1 sent'), false);

	page.button('Open this S-1 again').click();
	await waitFor(() => posts().length === 2, 'the reopening');
	assert.deepEqual([posts()[1].path, posts()[1].body], ['branch-report/reopen', { month: 10, year: 2026 }]);
	assert.match(page.confirms.at(-1), /Late reports that came in since then count in this S-1 again\./);
});

test('opening the first S-1 again says where the reports for earlier months go', async (t) => {
	const { page } = await openPage(t, () => json({ ...sentOctober(), start: { month: 10, year: 2026 } }));
	page.answerConfirm(false);
	page.button('Open this S-1 again').click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	assert.match(page.confirms[0], /Reports for October 2026 that came in since then count in it too\. Reports for earlier months that came in since then count in the next S-1\./);
});

test('names the reports to check for a pioneer status that changed, above the button, and still lets it be sent', async (t) => {
	const { page, text } = await openPage(t, () => json(october({
		checkStatus: [
			{ month: 10, year: 2026, firstName: 'Nora', lastName: 'Example', category: 'regularPioneers', bibleStudies: 0, hours: null, reason: 'noHours' },
			{ month: 10, year: 2026, firstName: 'Axel', lastName: 'Example', category: 'regularPioneers', bibleStudies: 0, hours: 30, reason: 'auxiliary' },
			{ month: 9, year: 2026, firstName: 'Stan', lastName: 'Example', category: 'publishers', bibleStudies: 0, hours: 45, reason: 'hours' }
		]
	})));
	assert.match(text(), /Check the pioneer status for this month.*Nora ExampleOctober 2026Regular pioneerA pioneer, but the report has no hours.*Axel Example.*the report says auxiliary pioneer.*Stan ExampleSeptember 2026PublisherNot a pioneer, but the report has hours.*S-1 sent/);
	assert.equal(page.hasButton('S-1 sent'), true);
	page.answerConfirm(false);
	page.button('S-1 sent').click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	assert.match(page.confirms[0], /counted in another row because of the pioneer status/);
});

test('shows the new numbers when a report changed meanwhile', async (t) => {
	let reads = 0;
	const { page, text } = await openPage(t, ({ method }) => {
		if (method === 'POST') return restError('clm_branch_report_changed', 'A report changed while this page was open. Check the numbers again.', 409);
		reads += 1;
		return json(october());
	});
	page.button('S-1 sent').click();
	await waitFor(() => /A report changed while this page was open/.test(text()), 'the refusal');
	assert.equal(reads, 2);
	assert.ok(page.document.querySelector('[role="alert"]'));
});

test('says what the first S-1 means, and offers no button to someone else', async (t) => {
	const { page, text } = await openPage(t, () => json(october({ start: null, next: null, late: [], leftOut: [], canMarkSent: false, countedReports: [] })));
	assert.match(text(), /This is the first S-1 marked here\. September 2026 and every month before it will count as sent/);
	assert.match(text(), /Only the Coordinator or Secretary can mark it as sent\./);
	assert.equal(page.hasButton('S-1 sent'), false);
});

test('leads from a month that has to wait to the one before it', async (t) => {
	const { page, text } = await openPage(t, ({ query }) => json(query.month === '10' ? october() : october({ month: 11, state: 'waiting', late: [], canMarkSent: false })));
	assert.match(text(), /Mark the S-1 for October 2026 as sent first\./);
	page.button('Open October 2026').click();
	await waitFor(() => page.hasButton('S-1 sent'), 'October');
	const select = page.document.querySelector('[name="branchReportMonth"]');
	assert.equal(select.value, '10');
	assert.equal(select.closest('label').textContent.startsWith('Month'), true);
});

test('a month that answers after the page was left does not cover the page that is open now', async (t) => {
	for (const failed of [false, true]) {
		let release = null;
		const { page } = await openPage(t, ({ query }) => {
			if (query.month !== '9') return json(october());
			return new Promise((resolve) => {
				release = () => resolve(failed ? restError('clm_error', 'Not now.', 500) : json(october({ month: 9 })));
			});
		});
		page.set(page.document.querySelector('[name="branchReportMonth"]'), '9');
		await waitFor(() => release !== null, 'the other month to be asked for');
		const elsewhere = page.document.createElement('p');
		elsewhere.textContent = 'Another page';
		page.mount.replaceChildren(elsewhere);
		release();
		await new Promise((resolve) => setTimeout(resolve, 40));
		assert.equal(page.mount.textContent, 'Another page');
	}
});
