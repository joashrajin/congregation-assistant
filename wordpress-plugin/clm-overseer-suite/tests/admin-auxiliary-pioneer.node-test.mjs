// WordPress console Field Service page (assets/admin-app.js): the panel
// "Auxiliary pioneer applications" for the Coordinator, Secretary and Service
// Overseer, and the "Auxiliary pioneer" tick for an approved month, against
// contracts/fixtures/mobile-auxiliary-pioneer-v1.json (plugin 0.1.240).
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractFixture, deferred, json, startConsole, waitFor } from './admin-console-harness.mjs';

const fixture = contractFixture('mobile-auxiliary-pioneer-v1.json');
const ANELE = '123e4567-e89b-42d3-a456-426614174001';
const LIST = 'auxiliary-pioneer/applications';

function refusal(key) {
	const { status, body } = fixture.refusals[key];
	return json(body, status);
}

function row(overrides = {}) {
	return { ...structuredClone(fixture.fieldServiceRow), ...overrides };
}

/**
 * Opens Field Service on the fixture's day (`siteDate`, the site's date the
 * page is given). `reports` may be a function of the month asked for;
 * `answer` replies to the applications routes.
 */
function open(t, { canDecide = true, reports = [], period = '2027-01', siteDate = fixture.today, answer = () => null } = {}) {
	return startConsole(t, {
		siteDate,
		module: 'field-service',
		caps: { clm_manage_field_service: true },
		config: { canDecideAuxiliaryPioneer: canDecide },
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'ui-preferences') return json({ siteDate: fixture.today, latestDueReportMonth: period });
			if (request.method === 'GET' && request.path === 'groups') return json({ groups: [{ id: 2, label: 'Group 2', active: true }] });
			if (request.method === 'GET' && request.path === 'field-service') {
				return json({ reports: typeof reports === 'function' ? reports(request.query) : reports });
			}
			if (request.method === 'PUT' && request.path === 'field-service') return json({ saved: request.body.reports.length, cleared: 0 });
			return answer(request);
		}
	});
}

/** A fixture sentence with its {name} and {month} filled in. */
function worded(sentence, name, month) {
	return sentence.replace('{name}', name).replace('{month}', month);
}

function said(page, kind) {
	return page.mount.querySelector(`.notice-${kind}`).textContent.replace('Dismiss this notice.', '');
}

function panel(page) {
	return page.mount.querySelector('.clm-auxiliary-applications');
}

function tables(page) {
	return [...panel(page).querySelectorAll('table')].map((table) => [...table.querySelectorAll('tbody tr')].map((line) => [...line.cells].map((cell) => cell.textContent)));
}

test('the contract names the routes and the page flag the console uses, and adds no scope', () => {
	assert.equal(fixture.wordpressPageFlag, 'canDecideAuxiliaryPioneer');
	assert.deepEqual(fixture.wordpressRoutes, {
		applications: { method: 'GET', path: `/clm/v1/${LIST}` },
		approve: { method: 'POST', path: `/clm/v1/${LIST}/{id}/approve` },
		decline: { method: 'POST', path: `/clm/v1/${LIST}/{id}/decline` }
	});
	assert.deepEqual(fixture.scopes, { publisher: 'assignments:self', approver: 'schedule:read' });
	assert.equal(fixture.wording.approverSection, 'Auxiliary pioneer applications');
	assert.equal(fixture.wording.continuousPending, '“Continuous auxiliary pioneer” will be ticked on {name}’s record when {month} starts.');
	assert.equal(fixture.wording.ownApplication, fixture.refusals.ownApplication.body.message);
	// The answer to a continuous application says one thing or the other, never both.
	assert.deepEqual([fixture.approveResponse.continuousPending, 'continuousSet' in fixture.approveResponse], [true, false]);
	assert.deepEqual([fixture.approveResponseContinuousSet.continuousSet, 'continuousPending' in fixture.approveResponseContinuousSet], [true, false]);
	assert.deepEqual([fixture.approveResponseContinuousNotSet.continuousSet, 'continuousPending' in fixture.approveResponseContinuousNotSet], [false, false]);
	assert.ok(!('continuousPending' in fixture.approveResponseOneMonth) && !('continuousSet' in fixture.approveResponseOneMonth));
	assert.equal(fixture.applicationsOwnItem.own, true);
	assert.ok(fixture.applications.open.every((item) => !('own' in item)));
});

test('an account that may not answer sees no panel and never asks for the applications', async (t) => {
	const page = open(t, { canDecide: false, reports: [row()] });
	await waitFor(() => page.hasButton('Save reports'), 'field service page');
	assert.equal(panel(page), null);
	assert.ok(!page.mount.textContent.includes(fixture.wording.approverSection));
	assert.ok(!page.requests.some((request) => request.path.startsWith('auxiliary-pioneer')));
});

test('the panel lists the waiting applications with Approve and Not approved, and the recent answers below', async (t) => {
	const page = open(t, { answer: (request) => (request.method === 'GET' && request.path === LIST ? json(fixture.applications) : null) });
	await waitFor(() => page.hasButton('Approve: Sipho Zulu, January 2027'), 'the applications');

	const shown = panel(page);
	assert.equal(shown.querySelector('h2').textContent, fixture.wording.approverSection);
	assert.equal(shown, page.mount.firstElementChild, 'the panel is above the reports');
	const [open_, recent] = tables(page);
	assert.equal(open_.length, 2);
	assert.equal(open_[0][0], 'Sipho ZuluGroup 1');
	assert.equal(open_[0][1], 'January 2027');
	assert.match(open_[0][2], /^Sent /);
	assert.equal(open_[1][0], 'Anele DubeGroup 2');
	assert.equal(open_[1][1], 'January 2027And continuously, until further notice');
	assert.equal(page.button('Approve: Anele Dube, January 2027').textContent, fixture.wording.approve);
	assert.equal(page.button('Not approved: Anele Dube, January 2027').textContent, fixture.wording.decline);

	assert.equal(shown.querySelector('h3').textContent, 'Recently answered');
	assert.match(shown.textContent, /Answers from the last 60 days\./);
	assert.equal(recent.length, 1);
	assert.deepEqual(recent[0].slice(0, 3), ['Anele DubeGroup 2', 'November 2026', fixture.wording.statuses.declined]);
	assert.match(recent[0][3], /by Sam Mokoena$/);
	assert.deepEqual(page.writes(), []);
});

test('with nothing waiting and nothing answered the panel says so', async (t) => {
	const page = open(t, { answer: (request) => (request.path === LIST ? json({ contractVersion: 1, recentDays: 60, open: [], recent: [] }) : null) });
	await waitFor(() => panel(page)?.textContent.includes('No application is waiting for an answer.'), 'the empty state');
	assert.equal(panel(page).querySelector('table'), null);
	assert.equal(panel(page).querySelector('h3'), null);
	assert.equal(panel(page).querySelectorAll('button').length, 0);
});

test('Approve asks first, sends no fields, shows the new lists and says the record is ticked when the month starts', async (t) => {
	const page = open(t, {
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) return json(fixture.applications);
			if (request.method === 'POST' && request.path === `${LIST}/${ANELE}/approve`) return json(fixture.approveResponse);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Approve: Anele Dube, January 2027'), 'the applications');

	page.answerConfirm(false);
	page.button('Approve: Anele Dube, January 2027').click();
	await waitFor(() => page.confirms.length === 1, 'the approval dialog');
	assert.equal(page.confirms.length, 1);
	assert.match(page.confirms[0], /^Approve Anele Dube to auxiliary pioneer in January 2027\? They asked to serve continuously, so “Continuous auxiliary pioneer” will be ticked on their record when January 2027 starts\. They will be told in the app\. This cannot be undone here\.$/);
	assert.ok(!/also be ticked|is now ticked/.test(page.confirms[0]), 'the question does not say the record is ticked on approval');
	assert.deepEqual(page.writes(), [], 'Cancel sends nothing');

	page.answerConfirm(true);
	page.button('Approve: Anele Dube, January 2027').click();
	await waitFor(() => page.mount.querySelector('.notice-success'), 'the confirmation');
	assert.deepEqual(page.writes().map((request) => [request.method, request.path, request.body]), [['POST', `${LIST}/${ANELE}/approve`, {}]]);
	assert.equal(said(page, 'success'), `Application approved. ${worded(fixture.wording.continuousPending, 'Anele Dube', 'January 2027')}`);
	assert.ok(!said(page, 'success').includes('is now ticked'), 'nothing is ticked before the month starts');
	const [open_, recent] = tables(page);
	assert.deepEqual(open_.map((cells) => cells[0]), ['Sipho ZuluGroup 1']);
	assert.deepEqual(recent.map((cells) => [cells[1], cells[2]]), [['January 2027And continuously, until further notice', 'Approved'], ['November 2026', 'Not approved']]);
	assert.ok(!page.hasButton('Approve: Anele Dube, January 2027'));
	assert.equal(page.document.activeElement, panel(page));
});

test('an approval for a month that has begun says the record is ticked now', async (t) => {
	const applications = structuredClone(fixture.applications);
	const item = applications.open.find((entry) => entry.id === ANELE);
	Object.assign(item, { year: fixture.approveResponseContinuousSet.application.year, month: fixture.approveResponseContinuousSet.application.month });
	const page = open(t, {
		period: '2026-12',
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) return json(applications);
			if (request.method === 'POST' && request.path === `${LIST}/${ANELE}/approve`) return json(fixture.approveResponseContinuousSet);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Approve: Anele Dube, December 2026'), 'the applications');
	page.button('Approve: Anele Dube, December 2026').click();
	await waitFor(() => page.confirms.length === 1, 'the approval dialog');
	// The question already says so: WordPress ticks the record at once for a
	// month that has begun, so "when December 2026 starts" would be untrue.
	assert.equal(page.confirms[0], 'Approve Anele Dube to auxiliary pioneer in December 2026? They asked to serve continuously, so Continuous auxiliary pioneer is ticked on their record. They will be told in the app. This cannot be undone here.');
	await waitFor(() => page.mount.querySelector('.notice-success'), 'the confirmation');
	assert.equal(said(page, 'success'), 'Application approved. “Continuous auxiliary pioneer” is now ticked on Anele Dube’s record.');
	assert.equal(page.mount.querySelector('.notice-warning'), null);
});

test('the Approve question for a continuous application follows the site’s date, not the device’s', async (t) => {
	const asked = async (siteDate, year, month, label) => {
		const applications = structuredClone(fixture.applications);
		Object.assign(applications.open.find((entry) => entry.id === ANELE), { year, month });
		const page = open(t, { siteDate, answer: (request) => (request.method === 'GET' && request.path === LIST ? json(applications) : null) });
		await waitFor(() => page.hasButton(`Approve: Anele Dube, ${label}`), 'the applications');
		page.answerConfirm(false);
		page.button(`Approve: Anele Dube, ${label}`).click();
		await waitFor(() => page.confirms.length === 1, 'the approval dialog');
		assert.deepEqual(page.writes(), []);
		return page.confirms[0];
	};
	const now = 'They asked to serve continuously, so Continuous auxiliary pioneer is ticked on their record.';
	const later = (label) => `They asked to serve continuously, so “Continuous auxiliary pioneer” will be ticked on their record when ${label} starts.`;
	const either = (label) => `They asked to serve continuously, so “Continuous auxiliary pioneer” will be ticked on their record once ${label} has started (at once if it already has).`;
	const whole = (label, sentence) => `Approve Anele Dube to auxiliary pioneer in ${label}? ${sentence} They will be told in the app. This cannot be undone here.`;

	// The first and the last day of the month applied for: it has begun.
	assert.equal(await asked('2027-01-01', 2027, 1, 'January 2027'), whole('January 2027', now));
	assert.equal(await asked('2027-01-31', 2027, 1, 'January 2027'), whole('January 2027', now));
	// The day before it begins, and a year boundary the other way round.
	assert.equal(await asked('2026-12-31', 2027, 1, 'January 2027'), whole('January 2027', later('January 2027')));
	assert.equal(await asked('2026-02-10', 2026, 11, 'November 2026'), whole('November 2026', later('November 2026')));
	// No usable site date: the sentence that is true either way.
	assert.equal(await asked('', 2027, 1, 'January 2027'), whole('January 2027', either('January 2027')));
	assert.equal(await asked('2026-02-30', 2027, 1, 'January 2027'), whole('January 2027', either('January 2027')));
});

test('the application of the publisher linked to this account shows the sentence instead of the two buttons', async (t) => {
	const applications = structuredClone(fixture.applications);
	applications.open = [applications.open[0], fixture.applicationsOwnItem];
	const page = open(t, { answer: (request) => (request.method === 'GET' && request.path === LIST ? json(applications) : null) });
	await waitFor(() => page.hasButton('Approve: Sipho Zulu, January 2027'), 'the applications');

	const [open_] = tables(page);
	assert.equal(open_.length, 2, 'the own application is still listed');
	assert.equal(open_[1][0], 'Sam MokoenaGroup 1');
	assert.equal(open_[1][1], 'January 2027And continuously, until further notice');
	assert.equal(open_[1][3], fixture.wording.ownApplication);
	assert.ok(!page.hasButton('Approve: Sam Mokoena, January 2027'));
	assert.ok(!page.hasButton('Not approved: Sam Mokoena, January 2027'));
	assert.equal(panel(page).querySelectorAll('button').length, 2, 'only the other application can be answered');
	assert.equal(open_[0][3], `${fixture.wording.approve}${fixture.wording.decline}`);
	assert.deepEqual(page.writes(), []);
});

for (const key of ['approveNotActive', 'approveNotBaptized', 'approveAlreadyPioneer', 'monthPassed']) {
	test(`a refused approval (${key}) shows WordPress’s sentence, reads the list again and leaves Not approved usable`, async (t) => {
		let reads = 0;
		const page = open(t, {
			answer: (request) => {
				if (request.method === 'GET' && request.path === LIST) {
					reads += 1;
					return json(fixture.applications);
				}
				if (request.method === 'POST' && request.path === `${LIST}/${ANELE}/approve`) return refusal(key);
				if (request.method === 'POST' && request.path === `${LIST}/${ANELE}/decline`) return json(fixture.declineResponse);
				return null;
			}
		});
		await waitFor(() => page.hasButton('Approve: Anele Dube, January 2027'), 'the applications');
		page.button('Approve: Anele Dube, January 2027').click();
		await waitFor(() => page.mount.querySelector('.notice-error'), 'the refusal');
		assert.equal(said(page, 'error'), fixture.refusals[key].body.message);
		assert.equal(page.mount.querySelector('.notice-success'), null, 'nothing says it was approved');
		assert.equal(reads, 2, 'the list is read again');
		assert.equal(page.requests.filter((request) => request.method === 'GET' && request.path === 'field-service').length, 1, 'the reports are not loaded again');
		assert.equal(page.button('Not approved: Anele Dube, January 2027').disabled, false);

		page.button('Not approved: Anele Dube, January 2027').click();
		await waitFor(() => page.mount.querySelector('.notice-success'), 'the answer');
		assert.equal(said(page, 'success'), 'Application answered: not approved.');
	});
}

for (const answer of ['approve', 'decline']) {
	test(`WordPress refusing to ${answer} the account’s own application shows its sentence, not a general one`, async (t) => {
		let reads = 0;
		const page = open(t, {
			answer: (request) => {
				if (request.method === 'GET' && request.path === LIST) {
					reads += 1;
					return json(fixture.applications);
				}
				if (request.method === 'POST' && request.path === `${LIST}/${ANELE}/${answer}`) return refusal('ownApplication');
				return null;
			}
		});
		const label = `${answer === 'approve' ? 'Approve' : 'Not approved'}: Anele Dube, January 2027`;
		await waitFor(() => page.hasButton(label), 'the applications');
		page.button(label).click();
		await waitFor(() => page.mount.querySelector('.notice-error'), 'the refusal');
		assert.equal(fixture.refusals.ownApplication.status, 403);
		assert.equal(said(page, 'error'), fixture.wording.ownApplication);
		assert.equal(page.mount.querySelector('.notice-success'), null);
		assert.equal(reads, 2, 'the list is read again');
	});
}

test('an approval that could not tick the record still approves the month and warns', async (t) => {
	const page = open(t, {
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) return json(fixture.applications);
			if (request.method === 'POST') return json(fixture.approveResponseContinuousNotSet);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Approve: Anele Dube, January 2027'), 'the applications');
	page.button('Approve: Anele Dube, January 2027').click();
	await waitFor(() => page.mount.querySelector('.notice-warning'), 'the warning');
	assert.match(page.mount.querySelector('.notice-warning').textContent, /^Approved for January 2027\. “Continuous auxiliary pioneer” could not be ticked on Anele Dube’s record, because the record does not allow it\. Check the record on the Participants page\./);
	assert.equal(tables(page)[1][0][2], 'Approved');
});

test('a one-month approval asks without the continuous sentence', async (t) => {
	const page = open(t, {
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) return json(fixture.applications);
			if (request.method === 'POST' && request.path === `${LIST}/app-sipho-jan/approve`) return json(fixture.approveResponseOneMonth);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Approve: Sipho Zulu, January 2027'), 'the applications');
	page.button('Approve: Sipho Zulu, January 2027').click();
	await waitFor(() => page.mount.querySelector('.notice-success'), 'the confirmation');
	assert.equal(page.confirms[0], 'Approve Sipho Zulu to auxiliary pioneer in January 2027? They will be told in the app. This cannot be undone here.');
	assert.equal(page.mount.querySelector('.notice-success').textContent.replace('Dismiss this notice.', ''), 'Application approved.');
});

test('Not approved asks first and moves the application to the recent answers', async (t) => {
	const page = open(t, {
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) return json(fixture.applications);
			if (request.method === 'POST' && request.path === `${LIST}/${ANELE}/decline`) return json(fixture.declineResponse);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Not approved: Anele Dube, January 2027'), 'the applications');
	page.button('Not approved: Anele Dube, January 2027').click();
	await waitFor(() => page.mount.querySelector('.notice-success'), 'the confirmation');
	assert.equal(page.confirms[0], 'Answer “Not approved” to Anele Dube’s application for January 2027? They will be told in the app. This cannot be undone here.');
	assert.deepEqual(page.writes().map((request) => [request.method, request.path]), [['POST', `${LIST}/${ANELE}/decline`]]);
	assert.equal(page.mount.querySelector('.notice-success').textContent.replace('Dismiss this notice.', ''), 'Application answered: not approved.');
	assert.deepEqual(tables(page)[1].map((cells) => cells[2]), fixture.declineResponse.recent.map((item) => fixture.wording.statuses[item.status]));
});

test('while an answer is on its way every button in the panel is off', async (t) => {
	const held = deferred();
	const page = open(t, {
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) return json(fixture.applications);
			if (request.method === 'POST') return held.promise;
			return null;
		}
	});
	await waitFor(() => page.hasButton('Approve: Sipho Zulu, January 2027'), 'the applications');
	page.button('Approve: Sipho Zulu, January 2027').click();
	await waitFor(() => page.writes().length === 1, 'the answer to be sent');
	assert.ok([...panel(page).querySelectorAll('button')].every((control) => control.disabled));
	page.button('Not approved: Anele Dube, January 2027').click();
	assert.equal(page.writes().length, 1, 'a second answer is not sent meanwhile');
	held.resolve(json(fixture.approveResponseOneMonth));
	await waitFor(() => page.mount.querySelector('.notice-success'), 'the confirmation');
});

test('a refusal shows the server’s sentence and the lists as they are now', async (t) => {
	let reads = 0;
	const page = open(t, {
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) {
				reads += 1;
				return json(reads === 1 ? fixture.applications : fixture.declineResponse);
			}
			if (request.method === 'POST') return refusal('notOpen');
			return null;
		}
	});
	await waitFor(() => page.hasButton('Approve: Anele Dube, January 2027'), 'the applications');
	page.button('Approve: Anele Dube, January 2027').click();
	await waitFor(() => page.mount.querySelector('.notice-error'), 'the refusal');
	assert.equal(page.mount.querySelector('.notice-error').textContent.replace('Dismiss this notice.', ''), fixture.refusals.notOpen.body.message);
	assert.equal(reads, 2);
	assert.ok(!page.hasButton('Approve: Anele Dube, January 2027'), 'the answered application left the waiting list');
	assert.ok(page.hasButton('Approve: Sipho Zulu, January 2027'));
	assert.equal(page.button('Approve: Sipho Zulu, January 2027').disabled, false);
});

test('a list that cannot be loaded says so, keeps the reports usable and loads on Try again', async (t) => {
	let reads = 0;
	const page = open(t, {
		reports: [row()],
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) {
				reads += 1;
				return reads === 1 ? refusal('forbidden') : json(fixture.applications);
			}
			return null;
		}
	});
	await waitFor(() => panel(page)?.textContent.includes('could not be loaded'), 'the failure');
	assert.match(panel(page).textContent, /Auxiliary pioneer applications could not be loaded\./);
	assert.ok(page.hasButton('Save reports'));
	page.button('Try again').click();
	await waitFor(() => page.hasButton('Approve: Sipho Zulu, January 2027'), 'the applications');
});

test('an approved month is ticked for a report not saved yet, and the tick alone writes nothing', async (t) => {
	const page = open(t, {
		canDecide: false,
		reports: [
			row(),
			row({ participantId: 'p-sipho', participant: { firstName: 'Sipho', lastName: 'Zulu' }, auxiliaryApproved: undefined }),
			row({ participantId: 'p-saved', participant: { firstName: 'Saved', lastName: 'Report' }, id: 'report-1', ministry: true }),
			row({ participantId: 'p-pioneer', participant: { firstName: 'Regular', lastName: 'Pioneer' }, pioneerStatus: 'regular' })
		]
	});
	await waitFor(() => page.hasButton('Save reports'), 'field service page');
	const box = (index) => page.mount.querySelector(`input[name="r${index}_pioneerAux"]`);
	assert.equal(box(0).checked, true, 'approved month, no report yet');
	assert.equal(box(1).checked, false, 'no approved application');
	assert.equal(box(2).checked, false, 'a saved report shows what was saved');
	assert.equal(box(3).checked, false, 'a pioneer needs no auxiliary tick');
	assert.equal(page.mount.querySelector('input[name="r0_hours"]').hidden, false, 'hours can be entered for the approved month');
	assert.equal(page.mount.querySelector('input[name="r1_hours"]').hidden, true);
	assert.deepEqual([...page.mount.querySelectorAll('.clm-badge')].map((item) => item.textContent), ['Approved auxiliary pioneer']);

	page.button('Save reports').click();
	await waitFor(() => page.mount.textContent.includes('No entered or existing reports need saving.'), 'the nothing-to-save message');
	assert.deepEqual(page.writes(), [], 'no report is written for the tick alone');

	page.set(page.mount.querySelector('input[name="r0_hours"]'), '31');
	page.mount.querySelector('input[name="r0_ministry"]').click();
	page.button('Save reports').click();
	await waitFor(() => page.writes().length === 1, 'the save');
	assert.deepEqual(page.writes()[0].body, {
		month: 1,
		year: 2027,
		reports: [{ participantId: 'p-anele', groupId: 2, ministry: true, bibleStudies: 0, hours: 31, pioneerAux: true, remarks: '', clear: false, expectedUpdatedAt: null }]
	});
});

test('unticking the approved month for an unsaved report writes nothing either', async (t) => {
	const page = open(t, { canDecide: false, reports: [row()] });
	await waitFor(() => page.hasButton('Save reports'), 'field service page');
	page.mount.querySelector('input[name="r0_pioneerAux"]').click();
	page.button('Save reports').click();
	await waitFor(() => page.mount.textContent.includes('No entered or existing reports need saving.'), 'the nothing-to-save message');
	assert.deepEqual(page.writes(), []);
});

test('approving an application for the month shown loads the reports again, so the tick appears', async (t) => {
	let approved = false;
	const page = open(t, {
		reports: () => [row(approved ? {} : { auxiliaryApproved: undefined })],
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) return json(fixture.applications);
			if (request.method === 'POST' && request.path === `${LIST}/${ANELE}/approve`) {
				approved = true;
				return json(fixture.approveResponse);
			}
			return null;
		}
	});
	await waitFor(() => page.hasButton('Approve: Anele Dube, January 2027'), 'the applications');
	assert.equal(page.mount.querySelector('input[name="r0_pioneerAux"]').checked, false);
	page.button('Approve: Anele Dube, January 2027').click();
	await waitFor(() => page.mount.querySelector('.notice-success'), 'the confirmation');
	assert.equal(page.requests.filter((request) => request.method === 'GET' && request.path === 'field-service').length, 2);
	assert.equal(page.mount.querySelector('input[name="r0_pioneerAux"]').checked, true);
	assert.equal(page.requests.filter((request) => request.path === LIST).length, 1, 'the panel is not asked for again');
	assert.equal(panel(page), page.mount.querySelector('.notice-success').nextElementSibling, 'the panel is still above the reports');
});

test('unsaved report entries are kept when an application is approved', async (t) => {
	const page = open(t, {
		reports: [row({ auxiliaryApproved: undefined })],
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) return json(fixture.applications);
			if (request.method === 'POST') return json(fixture.approveResponse);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Approve: Anele Dube, January 2027'), 'the applications');
	page.set(page.mount.querySelector('input[name="r0_remarks"]'), 'Was away');
	page.button('Approve: Anele Dube, January 2027').click();
	await waitFor(() => page.mount.querySelector('.notice-success'), 'the confirmation');
	assert.equal(page.requests.filter((request) => request.method === 'GET' && request.path === 'field-service').length, 1);
	assert.equal(page.mount.querySelector('input[name="r0_remarks"]').value, 'Was away');
});

test('an application for another month does not load the reports again', async (t) => {
	const page = open(t, {
		period: '2026-12',
		reports: [row({ month: 12, year: 2026, auxiliaryApproved: undefined })],
		answer: (request) => {
			if (request.method === 'GET' && request.path === LIST) return json(fixture.applications);
			if (request.method === 'POST') return json(fixture.approveResponse);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Approve: Anele Dube, January 2027'), 'the applications');
	page.button('Approve: Anele Dube, January 2027').click();
	await waitFor(() => page.mount.querySelector('.notice-success'), 'the confirmation');
	assert.equal(page.requests.filter((request) => request.method === 'GET' && request.path === 'field-service').length, 1);
});
