// The WordPress console reads that do not depend on each other go out together.
// Each answer is held back, so sending them one after another times a test out.
import assert from 'node:assert/strict';
import test from 'node:test';
import { deferred, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

function makeParticipant(index, groupId = 1) {
	const id = `p-${String(index).padStart(4, '0')}`;
	return {
		id,
		groupId,
		firstName: 'Member',
		lastName: `Person${String(index).padStart(4, '0')}`,
		gender: 'M',
		active: true,
		isBaptized: true,
		joinDate: '2025-01-01',
		leaveDate: null,
		availabilityReadable: true,
		awayPeriods: [],
		awayPeriodsAddedInApp: []
	};
}

test('renderSchedule with compare view runs in 2 request waves (down from 4) and isolates revision/compare errors', async (t) => {
	// Baseline before parallelization: 4 waves (stage 1 -> weeks -> revisions -> compare).
	// Target after parallelization: 2 waves (stage 1 -> [weeks, revisions, compare]).
	const stage1Prefs = deferred();
	const stage1Groups = deferred();
	const stage1Events = deferred();
	const stage1Months = deferred();
	let stage2Started = false;
	const stage2Weeks = deferred();
	const stage2Revisions = deferred();
	const stage2Compare = deferred();
	const waves = [];
	let currentWave = [];

	const startWave = (path) => {
		currentWave.push(path);
	};
	const finishWave = () => {
		waves.push([...currentWave]);
		currentWave = [];
	};

	const page = startConsole(t, {
		module: 'schedule',
		caps: { clm_manage_meeting_program: true },
		siteDate: '2026-07-15',
		answer: async (request) => {
			if (request.method === 'GET' && request.path === 'ui-preferences') {
				if (!stage2Started) {
					startWave(request.path);
					return stage1Prefs.promise;
				}
				return json({ siteDate: '2026-07-15', scheduleArchivedMonths: [] });
			}
			if (request.method === 'GET' && request.path === 'groups') {
				if (!stage2Started) {
					startWave(request.path);
					return stage1Groups.promise;
				}
				return json([{ id: 1, label: 'Group 1', active: true }]);
			}
			if (request.method === 'GET' && request.path === 'events') {
				if (!stage2Started) {
					startWave(request.path);
					return stage1Events.promise;
				}
				return json([]);
			}
			if (request.method === 'GET' && request.path === 'schedule/months') {
				if (!stage2Started) {
					startWave(request.path);
					return stage1Months.promise;
				}
				return json({ months: ['2026-06', '2026-07'] });
			}
			if (request.method === 'GET' && request.path === 'weeks') {
				if (stage2Started) {
					startWave(request.path);
					return stage2Weeks.promise;
				}
				return json([]);
			}
			if (request.method === 'GET' && request.path === 'schedule/revisions') {
				if (stage2Started) {
					startWave(request.path);
					return stage2Revisions.promise;
				}
				return json({ assignmentCount: 0, stateToken: 'a'.repeat(64), revisions: [] });
			}
			if (request.method === 'GET' && request.path === 'schedule/compare') {
				startWave(request.path);
				return stage2Compare.promise;
			}
			return null;
		}
	});

	// Wave 1: all 4 stage-1 endpoints start concurrently before any resolves.
	await waitFor(() => currentWave.length === 4, 'schedule stage-1 concurrent requests');
	assert.deepEqual(new Set(currentWave), new Set(['ui-preferences', 'groups', 'events', 'schedule/months']));
	finishWave();

	stage1Prefs.resolve(json({ siteDate: '2026-07-15', scheduleArchivedMonths: [] }));
	stage1Groups.resolve(json([{ id: 1, label: 'Group 1', active: true }]));
	stage1Events.resolve(json([]));
	stage1Months.resolve(json({ months: ['2026-06', '2026-07'] }));

	await waitFor(() => page.hasButton('Compare months'), 'initial schedule render');

	// Now enable compare view and verify stage 2 issues weeks, schedule/revisions,
	// and schedule/compare concurrently in a single wave before any resolves.
	stage2Started = true;
	currentWave = [];
	page.button('Compare months').click();

	await waitFor(() => currentWave.length === 3, 'schedule stage-2 concurrent requests (weeks + revisions + compare)');
	assert.deepEqual(new Set(currentWave), new Set(['weeks', 'schedule/revisions', 'schedule/compare']));
	finishWave();

	// Resolve weeks successfully while revisions and compare fail individually.
	stage2Weeks.resolve(json([]));
	stage2Revisions.resolve(restError('clm_revisions_unavailable', 'Revisions temporarily unavailable.', 503));
	stage2Compare.resolve(restError('clm_compare_unavailable', 'Comparison temporarily unavailable.', 503));

	await waitFor(
		() => page.mount.textContent.includes('Month-wide assignment tools are temporarily unavailable.')
			&& page.mount.textContent.includes('The month comparison could not be loaded.'),
		'schedule renders with isolated revision and comparison errors'
	);
	assert.equal(waves.length, 2, 'renderSchedule with compare view completes in 2 waves instead of 4');
});

test('renderGroups issues groups and participant-rosters concurrently in 1 wave (down from 2) and preserves roster fallback', async (t) => {
	const groupsDeferred = deferred();
	const rostersDeferred = deferred();
	const started = [];

	const page = startConsole(t, {
		module: 'groups',
		caps: { clm_manage_access: true },
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'groups') {
				started.push('groups');
				return groupsDeferred.promise;
			}
			if (request.method === 'GET' && request.path === 'groups/participant-rosters') {
				started.push('groups/participant-rosters');
				return rostersDeferred.promise;
			}
			return null;
		}
	});

	// Both requests must be in-flight simultaneously before either resolves.
	await waitFor(() => started.length === 2, 'groups concurrent wave');
	assert.deepEqual(new Set(started), new Set(['groups', 'groups/participant-rosters']));

	groupsDeferred.resolve(json([
		{ id: 1, publicId: 'group-1', label: 'Group 1', active: true, displayOrder: 1 }
	]));
	rostersDeferred.resolve(restError('clm_rosters_unavailable', 'Roster query failed.', 503));

	await waitFor(() => page.mount.textContent.includes('Group 1'), 'group list renders');
	assert.match(page.mount.textContent, /Roster query failed\./, 'roster failure still shows error notice');
});

test('addTalk runs in 1 wave (down from 2) and editTalk runs in 2 waves (down from 3) with concurrent outlines', async (t) => {
	let addCandidatesDeferred = null;
	let addOutlinesDeferred = null;
	let editDetailDeferred = null;
	let editCandidatesDeferred = null;
	let editOutlinesDeferred = null;
	const addStarted = [];
	const editWave1 = [];
	const editWave2 = [];
	let mode = 'idle';

	const talkSummary = {
		id: 'talk-1',
		date: '2026-07-19',
		title: 'Sample Talk',
		speakerName: 'Local Speaker',
		isLocal: true,
		rowVersion: 1
	};

	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true },
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'talks') {
				return json({ talks: [talkSummary] });
			}
			if (request.method === 'GET' && request.path === 'talk-assignment-candidates') {
				if (mode === 'add') {
					addStarted.push(request.path);
					return addCandidatesDeferred.promise;
				}
				if (mode === 'edit') {
					editWave2.push(request.path);
					return editCandidatesDeferred.promise;
				}
			}
			if (request.method === 'GET' && request.path === 'public-talk-outlines') {
				if (mode === 'add') {
					addStarted.push(request.path);
					return addOutlinesDeferred.promise;
				}
				if (mode === 'edit') {
					editWave1.push(request.path);
					return editOutlinesDeferred.promise;
				}
			}
			if (request.method === 'GET' && request.path === 'talks/talk-1') {
				editWave1.push(request.path);
				return editDetailDeferred.promise;
			}
			return null;
		}
	});

	await waitFor(() => page.hasButton('Add talk') && page.hasButton('Edit'), 'talks list renders');

	// Test addTalk(): 1 wave (talk-assignment-candidates + public-talk-outlines concurrently).
	mode = 'add';
	addCandidatesDeferred = deferred();
	addOutlinesDeferred = deferred();
	page.button('Add talk').click();

	await waitFor(() => addStarted.length === 2, 'addTalk concurrent wave');
	assert.deepEqual(new Set(addStarted), new Set(['talk-assignment-candidates', 'public-talk-outlines']));

	addCandidatesDeferred.resolve(json({ speakers: [], chairmen: [], readers: [], hospitalityGroups: [] }));
	addOutlinesDeferred.resolve(restError('clm_outlines_unavailable', 'Outlines failed.', 503));

	await waitFor(() => page.dialog() !== null, 'addTalk dialog opens despite outlines failure');
	page.button('Cancel', page.dialog()).click();
	await waitFor(() => page.dialog() === null, 'addTalk dialog closes');

	// Test editTalk(): wave 1 (talks/:id + public-talk-outlines concurrently),
	// then wave 2 (talk-assignment-candidates starts as soon as talks/:id resolves).
	mode = 'edit';
	editDetailDeferred = deferred();
	editCandidatesDeferred = deferred();
	editOutlinesDeferred = deferred();
	page.button('Edit').click();

	await waitFor(() => editWave1.length === 2, 'editTalk wave-1 concurrent requests');
	assert.deepEqual(new Set(editWave1), new Set(['talks/talk-1', 'public-talk-outlines']));
	assert.equal(editWave2.length, 0, 'candidates wait for talk detail');

	// Resolve talks/:id while outlines is still pending -> candidates starts immediately.
	editDetailDeferred.resolve(json(talkSummary));
	await waitFor(() => editWave2.length === 1, 'editTalk wave-2 candidates starts while outlines in flight');
	assert.deepEqual(editWave2, ['talk-assignment-candidates']);

	editCandidatesDeferred.resolve(json({ speakers: [], chairmen: [], readers: [], hospitalityGroups: [] }));
	editOutlinesDeferred.resolve(json({ outlines: [] }));

	await waitFor(() => page.dialog() !== null, 'editTalk dialog opens');
});

test('renderParticipants availability mode starts availability and ui-preferences concurrently with me in 1 wave', async (t) => {
	let availabilityMode = false;
	const meDeferred = deferred();
	const availabilityDeferred = deferred();
	const prefsDeferred = deferred();
	const availabilityWave = [];

	const page = startConsole(t, {
		module: 'participants',
		caps: { clm_view_group_members: true, clm_manage_group_members: true },
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'participants') {
				return json([makeParticipant(1)], 200, { 'X-WP-Total': '1' });
			}
			if (request.method === 'GET' && request.path === 'me') {
				if (availabilityMode) {
					availabilityWave.push(request.path);
					return meDeferred.promise;
				}
				return json({ groups: [{ id: 1, label: 'Group 1', active: true }] });
			}
			if (request.method === 'GET' && request.path === 'participants/availability') {
				availabilityWave.push(request.path);
				return availabilityDeferred.promise;
			}
			if (request.method === 'GET' && request.path === 'ui-preferences') {
				availabilityWave.push(request.path);
				return prefsDeferred.promise;
			}
			return null;
		}
	});

	await waitFor(() => page.hasButton('Dates & availability'), 'participants list renders');

	availabilityMode = true;
	page.button('Dates & availability').click();

	await waitFor(() => availabilityWave.length === 3, 'availability mode concurrent wave');
	assert.deepEqual(new Set(availabilityWave), new Set(['me', 'participants/availability', 'ui-preferences']));

	meDeferred.resolve(json({ groups: [{ id: 1, label: 'Group 1', active: true }] }));
	availabilityDeferred.resolve(json([makeParticipant(1)], 200, { 'X-WP-Total': '1' }));
	prefsDeferred.resolve(json({ siteDate: '2026-07-15' }));

	await waitFor(() => page.mount.textContent.includes('Member Person0001'), 'availability table renders');
});

/** Answers after a pause and counts the requests waiting for an answer. */
function slowAnswers(reply) {
	const flight = { now: 0, most: 0, atMost: [] };
	const answer = async (request) => {
		flight.now += 1;
		if (flight.now > flight.most) {
			flight.most = flight.now;
			flight.atMost = [request.path];
		}
		try {
			await new Promise((resolve) => setTimeout(resolve, 10));
			return reply(request);
		} finally {
			flight.now -= 1;
		}
	};
	return { flight, answer };
}

test('the screens that read together never have more than four requests in flight', async (t) => {
	const talk = { id: 'talk-1', date: '2026-07-19', title: 'Sample Talk', speakerName: 'Local Speaker', isLocal: true, rowVersion: 1 };
	const reply = (request) => {
		if (request.method !== 'GET') return null;
		switch (request.path) {
			case 'ui-preferences': return json({ siteDate: '2026-07-15', scheduleArchivedMonths: [] });
			case 'groups': return json([{ id: 1, publicId: 'group-1', label: 'Group 1', active: true, displayOrder: 1 }]);
			case 'groups/participant-rosters': return json([]);
			case 'events': return json([]);
			case 'schedule/months': return json({ months: ['2026-06', '2026-07'] });
			case 'weeks': return json([]);
			case 'schedule/revisions': return json({ assignmentCount: 0, stateToken: 'a'.repeat(64), revisions: [] });
			case 'schedule/compare': return restError('clm_compare_unavailable', 'Comparison temporarily unavailable.', 503);
			case 'talks': return json({ talks: [talk] });
			case 'talks/talk-1': return json(talk);
			case 'talk-assignment-candidates': return json({ speakers: [], chairmen: [], readers: [], hospitalityGroups: [] });
			case 'public-talk-outlines': return json({ outlines: [] });
			case 'participants': return json([makeParticipant(1)], 200, { 'X-WP-Total': '1' });
			case 'participants/availability': return json([makeParticipant(1)], 200, { 'X-WP-Total': '1' });
			case 'me': return json({ groups: [{ id: 1, label: 'Group 1', active: true }] });
			default: return null;
		}
	};
	const most = {};

	const schedule = slowAnswers(reply);
	let page = startConsole(t, { module: 'schedule', caps: { clm_manage_meeting_program: true }, siteDate: '2026-07-15', answer: schedule.answer });
	await waitFor(() => page.hasButton('Compare months'), 'the schedule');
	page.button('Compare months').click();
	await waitFor(() => page.mount.textContent.includes('The month comparison could not be loaded.'), 'the comparison view');
	assert.ok(page.requests.some((request) => request.path === 'schedule/compare'));
	most.schedule = schedule.flight.most;

	const groups = slowAnswers(reply);
	page = startConsole(t, { module: 'groups', caps: { clm_manage_access: true }, answer: groups.answer });
	await waitFor(() => page.mount.textContent.includes('Group 1'), 'the groups');
	assert.ok(page.requests.some((request) => request.path === 'groups/participant-rosters'));
	most.groups = groups.flight.most;

	const talks = slowAnswers(reply);
	page = startConsole(t, { module: 'talks', caps: { clm_manage_public_talks: true }, answer: talks.answer });
	await waitFor(() => page.hasButton('Add talk') && page.hasButton('Edit'), 'the talks');
	page.button('Add talk').click();
	await waitFor(() => page.dialog() !== null, 'the Add talk dialog');
	page.button('Cancel', page.dialog()).click();
	await waitFor(() => page.dialog() === null, 'the Add talk dialog closed');
	page.button('Edit').click();
	await waitFor(() => page.dialog() !== null, 'the Edit talk dialog');
	assert.equal(page.requests.filter((request) => request.path === 'public-talk-outlines').length, 2);
	most.talks = talks.flight.most;

	const people = slowAnswers(reply);
	page = startConsole(t, { module: 'participants', caps: { clm_view_group_members: true, clm_manage_group_members: true }, answer: people.answer });
	await waitFor(() => page.hasButton('Dates & availability'), 'the participants');
	page.button('Dates & availability').click();
	await waitFor(() => page.requests.some((request) => request.path === 'participants/availability') && page.mount.textContent.includes('Member Person0001'), 'the availability view');
	most.participants = people.flight.most;

	for (const [screen, count] of Object.entries(most)) {
		assert.ok(count >= 2 && count <= 4, `${screen}: ${count} requests in flight at once`);
	}
});

test('a talk whose candidates cannot be read leaves the talk list as it was', async (t) => {
	const talk = { id: 'talk-1', date: '2026-07-19', title: 'Sample Talk', speakerName: 'Local Speaker', isLocal: true, rowVersion: 1 };
	const page = startConsole(t, {
		module: 'talks',
		caps: { clm_manage_public_talks: true },
		answer: (request) => {
			if (request.method !== 'GET') return null;
			if (request.path === 'talks') return json({ talks: [talk] });
			if (request.path === 'talks/talk-1') return json(talk);
			if (request.path === 'public-talk-outlines') return json({ outlines: [] });
			if (request.path === 'talk-assignment-candidates') return restError('clm_candidates_unavailable', 'Candidates could not be read.', 503);
			return null;
		}
	});
	await waitFor(() => page.hasButton('Add talk') && page.hasButton('Edit'), 'the talks');
	const before = page.requests.length;
	page.button('Edit').click();
	await waitFor(() => page.requests.length === before + 3, 'the three reads of an edit');
	await waitFor(() => /Candidates could not be read\./.test(page.window.document.body.textContent), 'the refusal shown');
	assert.equal(page.dialog(), null);
	assert.ok(page.hasButton('Edit'), 'the list is still there');
	assert.ok(page.mount.textContent.includes('Local Speaker'));
});

test('bootstrapped uiPreferences cuts Field Service, Service Schedule, Support Roster, and Records views from 2 waves to 1 wave with zero ui-preferences requests', async (t) => {
	const bootstrappedPreferences = {
		siteDate: '2026-07-15',
		latestDueReportMonth: '2026-06',
		classroomCount: 1,
		supportDefaultMonth: 'current',
		showPreviousMonthInline: true,
		scheduleArchivedMonths: [],
		supportArchivedMonths: [],
		serviceScheduleArchivedMonths: []
	};

	// 1. Field Service: starts field-service + groups in wave 1 with zero ui-preferences calls.
	const fsReports = deferred();
	const fsGroups = deferred();
	const fsWave = [];
	const fsPage = startConsole(t, {
		module: 'field-service',
		caps: { clm_manage_field_service: true },
		siteDate: '2026-07-15',
		config: { uiPreferences: bootstrappedPreferences },
		answer: (request) => {
			assert.notEqual(request.path, 'ui-preferences', 'Field Service must not fetch ui-preferences when bootstrapped');
			if (request.path === 'field-service') {
				fsWave.push(`${request.path}?month=${request.query.month}&year=${request.query.year}`);
				return fsReports.promise;
			}
			if (request.path === 'groups') {
				fsWave.push(request.path);
				return fsGroups.promise;
			}
			return null;
		}
	});
	await waitFor(() => fsWave.length === 2, 'Field Service wave-1 concurrent fetches');
	assert.deepEqual(new Set(fsWave), new Set(['field-service?month=6&year=2026', 'groups']));
	fsReports.resolve(json({ reports: [] }));
	fsGroups.resolve(json({ groups: [{ id: 1, label: 'Group 1', active: true }] }));
	await waitFor(() => fsPage.mount.querySelector('form.clm-field-service-form') !== null, 'Field Service form renders');
	assert.equal(fsPage.requests.filter((r) => r.path === 'ui-preferences').length, 0);

	// 2. Service Schedule: starts service-schedule + revisions in wave 1; month switch also issues zero ui-preferences calls.
	const ssMain = deferred();
	const ssRevisions = deferred();
	const ssWave = [];
	let ssSecondLoad = false;
	const ssPage = startConsole(t, {
		module: 'service-schedule',
		caps: { clm_manage_service_schedule: true },
		siteDate: '2026-07-15',
		config: { uiPreferences: bootstrappedPreferences },
		answer: (request) => {
			assert.notEqual(request.path, 'ui-preferences', 'Service Schedule must not fetch ui-preferences when bootstrapped');
			if (request.path === 'service-schedule') {
				if (!ssSecondLoad) {
					ssWave.push(request.path);
					return ssMain.promise;
				}
				return json({ month: Number(request.query.month), year: Number(request.query.year), kinds: [], groups: [], candidates: {}, assignments: [], adjacentAssignments: [], readOnly: false, stateToken: 'tok-2', revisionCount: 0 });
			}
			if (request.path === 'service-schedule/revisions') {
				if (!ssSecondLoad) {
					ssWave.push(request.path);
					return ssRevisions.promise;
				}
				return json({ stateToken: 'tok-2', revisions: [] });
			}
			return null;
		}
	});
	await waitFor(() => ssWave.length === 2, 'Service Schedule wave-1 concurrent fetches');
	assert.deepEqual(new Set(ssWave), new Set(['service-schedule', 'service-schedule/revisions']));
	ssMain.resolve(json({ month: 7, year: 2026, kinds: [], groups: [], candidates: {}, assignments: [], adjacentAssignments: [], readOnly: false, stateToken: 'tok-1', revisionCount: 0 }));
	ssRevisions.resolve(json({ stateToken: 'tok-1', revisions: [] }));
	await waitFor(() => ssPage.hasButton('Next month →'), 'Service Schedule initial render');
	ssSecondLoad = true;
	ssPage.button('Next month →').click();
	await waitFor(() => ssPage.requests.some((r) => r.path === 'service-schedule' && r.query.month === '8'), 'Service Schedule August switch');
	assert.equal(ssPage.requests.filter((r) => r.path === 'ui-preferences').length, 0);

	// 3. Support Roster: starts support + directory + groups + revisions + candidates in wave 1; month switch issues zero ui-preferences calls.
	const supMain = deferred();
	const supDir = deferred();
	const supGroups = deferred();
	const supRev = deferred();
	const supCandidates = deferred();
	const supWave = [];
	let supSecondLoad = false;
	const supPage = startConsole(t, {
		module: 'support',
		caps: { clm_manage_support_roster: true },
		siteDate: '2026-07-15',
		config: { uiPreferences: bootstrappedPreferences },
		answer: (request) => {
			assert.notEqual(request.path, 'ui-preferences', 'Support Roster must not fetch ui-preferences when bootstrapped');
			if (request.path === 'support') {
				if (!supSecondLoad) { supWave.push(request.path); return supMain.promise; }
				return json({ weeks: [] });
			}
			if (request.path === 'participants/directory') {
				if (!supSecondLoad) { supWave.push(request.path); return supDir.promise; }
				return json({ participants: [] });
			}
			if (request.path === 'groups') {
				if (!supSecondLoad) { supWave.push(request.path); return supGroups.promise; }
				return json({ groups: [{ id: 1, label: 'Group 1', active: true }] });
			}
			if (request.path === 'support/revisions') {
				if (!supSecondLoad) { supWave.push(request.path); return supRev.promise; }
				return json({ assignmentCount: 0, autoFillCount: 0, stateToken: 's'.repeat(64), revisions: [] });
			}
			if (request.path === 'support/candidates') {
				if (!supSecondLoad) { supWave.push(request.path); return supCandidates.promise; }
				return json({ weeks: {} });
			}
			return null;
		}
	});
	await waitFor(() => supWave.length === 5, 'Support Roster wave-1 concurrent fetches');
	assert.deepEqual(new Set(supWave), new Set(['support', 'participants/directory', 'groups', 'support/revisions', 'support/candidates']));
	supCandidates.resolve(json({ weeks: {} }));
	supMain.resolve(json({ weeks: [] }));
	supDir.resolve(json({ participants: [] }));
	supGroups.resolve(json({ groups: [{ id: 1, label: 'Group 1', active: true }] }));
	supRev.resolve(json({ assignmentCount: 0, autoFillCount: 0, stateToken: 's'.repeat(64), revisions: [] }));
	await waitFor(() => supPage.hasButton('Next month →'), 'Support Roster initial render');
	supSecondLoad = true;
	supPage.button('Next month →').click();
	await waitFor(() => supPage.requests.some((r) => r.path === 'support' && r.query.month === '8'), 'Support Roster August switch');
	assert.equal(supPage.requests.filter((r) => r.path === 'ui-preferences').length, 0);

	// 4. Records & all sub-tabs (Publisher Records, Meeting Attendance, Analysis Report, Statistics): zero ui-preferences calls.
	const recPublishers = deferred();
	const recGroups = deferred();
	const recWave = [];
	const recPage = startConsole(t, {
		module: 'records',
		caps: { clm_manage_group_members: true, clm_manage_field_service: true },
		siteDate: '2026-07-15',
		config: {
			canManageCongregationRecords: true,
			uiPreferences: bootstrappedPreferences
		},
		answer: (request) => {
			assert.notEqual(request.path, 'ui-preferences', 'Records sub-tabs must not fetch ui-preferences when bootstrapped');
			if (request.path === 'publisher-records') {
				recWave.push(request.path);
				return recPublishers.promise;
			}
			if (request.path === 'groups') {
				if (recWave.length < 2) {
					recWave.push(request.path);
					return recGroups.promise;
				}
				return json({ groups: [{ id: 1, label: 'Group 1', active: true }] });
			}
			if (request.path === 'attendance') return json({ meetings: [] });
			if (request.path === 'attendance/service-year') return json({ months: [] });
			if (request.path === 'analysis-report') return json({ computed: {}, overrides: {}, values: {} });
			if (request.path === 'statistics') return json({ months: [], totals: {} });
			return null;
		}
	});
	await waitFor(() => recWave.length === 2, 'Publisher Records wave-1 concurrent fetches');
	assert.deepEqual(new Set(recWave), new Set(['publisher-records', 'groups']));
	recPublishers.resolve(json({ records: [] }));
	recGroups.resolve(json({ groups: [{ id: 1, label: 'Group 1', active: true }] }));
	await waitFor(() => recPage.hasButton('Meeting attendance (S-88)'), 'Publisher Records renders');

	recPage.button('Meeting attendance (S-88)').click();
	await waitFor(() => recPage.requests.some((r) => r.path === 'attendance'), 'Attendance sub-tab loads');
	await waitFor(() => recPage.hasButton('Analysis report (S-10)'), 'Attendance renders');
	recPage.button('Analysis report (S-10)').click();
	await waitFor(() => recPage.requests.some((r) => r.path === 'analysis-report'), 'Analysis Report sub-tab loads');
	await waitFor(() => recPage.hasButton('Report for someone else'), 'Analysis Report renders');
	assert.equal(recPage.hasButton('Statistics'), false, 'Statistics is no longer duplicated inside Congregation Records');
	assert.equal(recPage.requests.filter((r) => r.path === 'ui-preferences').length, 0);

	const statsPage = startConsole(t, {
		module: 'statistics',
		caps: { clm_manage_field_service: true },
		siteDate: '2026-07-15',
		config: {
			canManageCongregationRecords: true,
			uiPreferences: bootstrappedPreferences
		},
		answer: (request) => {
			assert.notEqual(request.path, 'ui-preferences', 'Statistics tab must not fetch ui-preferences when bootstrapped');
			if (request.path === 'statistics') return json({ months: [], totals: {} });
			if (request.path === 'groups') return json({ groups: [{ id: 1, label: 'Group 1', active: true }] });
			return null;
		}
	});
	await waitFor(() => statsPage.requests.some((r) => r.path === 'statistics'), 'Statistics hub tab loads');
	assert.equal(statsPage.requests.filter((r) => r.path === 'ui-preferences').length, 0);
});

/** From August, one month back is June once the page knows that July was archived. */
async function backPastJuly(page, route) {
	const months = () => page.requests.filter((r) => r.method === 'GET' && r.path === route && r.query.month).map((r) => r.query.month);
	await waitFor(() => page.hasButton('← Previous month'), 'the months');
	const before = months().length;
	page.button('← Previous month').click();
	await waitFor(() => months().length > before, 'the month before');
	assert.equal(months()[before], '6', 'July is in the archive');
}

test('archive mutations patch cached uiPreferences immediately without re-fetching ui-preferences', async (t) => {
	const bootstrappedPreferences = {
		siteDate: '2026-07-15',
		scheduleArchivedMonths: [],
		serviceScheduleArchivedMonths: [],
		supportArchivedMonths: []
	};

	// Meeting Schedule archive mutation
	const schedulePage = startConsole(t, {
		module: 'schedule',
		caps: { clm_manage_meeting_program: true },
		siteDate: '2026-07-15',
		config: { uiPreferences: bootstrappedPreferences },
		answer: (request) => {
			assert.notEqual(request.path, 'ui-preferences', 'Schedule archive must update cache without fetching ui-preferences');
			if (request.method === 'GET' && request.path === 'groups') return json([{ id: 1, label: 'Group 1', active: true }]);
			if (request.method === 'GET' && request.path === 'events') return json([]);
			if (request.method === 'GET' && request.path === 'schedule/months') return json({ months: ['2026-07'] });
			if (request.method === 'GET' && request.path === 'weeks') return json([]);
			if (request.method === 'GET' && request.path === 'schedule/revisions') return json({ assignmentCount: 0, stateToken: 'a'.repeat(64), revisions: [] });
			if (request.method === 'PUT' && request.path === 'schedule/archive') {
				return json({ scheduleArchivedMonths: ['2026-07'] });
			}
			return null;
		}
	});
	await waitFor(() => schedulePage.hasButton('Archive completed month'), 'Schedule renders Archive completed month button');
	schedulePage.button('Archive completed month').click();
	await waitFor(
		() => schedulePage.requests.some((r) => r.path === 'weeks' && r.query.month === '8' && r.query.year === '2026')
			&& schedulePage.mount.textContent.includes('August 2026'),
		'Schedule advances to August 2026 after archiving July'
	);
	await backPastJuly(schedulePage, 'weeks');
	assert.equal(schedulePage.requests.filter((r) => r.path === 'ui-preferences').length, 0);

	// Service Schedule archive mutation
	const servicePage = startConsole(t, {
		module: 'service-schedule',
		caps: { clm_manage_service_schedule: true },
		siteDate: '2026-07-15',
		config: { uiPreferences: bootstrappedPreferences },
		answer: (request) => {
			assert.notEqual(request.path, 'ui-preferences', 'Service Schedule archive must update cache without fetching ui-preferences');
			if (request.method === 'GET' && request.path === 'service-schedule') {
				return json({ month: Number(request.query.month), year: Number(request.query.year), kinds: [], groups: [], candidates: {}, assignments: [], adjacentAssignments: [], readOnly: false, stateToken: 'tok', revisionCount: 0 });
			}
			if (request.method === 'GET' && request.path === 'service-schedule/revisions') return json({ stateToken: 'tok', revisions: [] });
			if (request.method === 'PUT' && request.path === 'service-schedule/archive') {
				return json({ serviceScheduleArchivedMonths: ['2026-07'] });
			}
			return null;
		}
	});
	await waitFor(() => servicePage.hasButton('Archive completed month'), 'Service Schedule renders Archive completed month button');
	servicePage.button('Archive completed month').click();
	await waitFor(
		() => servicePage.requests.some((r) => r.path === 'service-schedule' && r.query.month === '8' && r.query.year === '2026')
			&& servicePage.mount.textContent.includes('August 2026'),
		'Service Schedule advances to August 2026 after archiving July'
	);
	await backPastJuly(servicePage, 'service-schedule');
	assert.equal(servicePage.requests.filter((r) => r.path === 'ui-preferences').length, 0);

	// Support Roster archive mutation
	const supportPage = startConsole(t, {
		module: 'support',
		caps: { clm_manage_support_roster: true },
		siteDate: '2026-07-15',
		config: { uiPreferences: bootstrappedPreferences },
		answer: (request) => {
			assert.notEqual(request.path, 'ui-preferences', 'Support Roster archive must update cache without fetching ui-preferences');
			if (request.method === 'GET' && request.path === 'support') return json({ weeks: [] });
			if (request.method === 'GET' && request.path === 'participants/directory') return json({ participants: [] });
			if (request.method === 'GET' && request.path === 'groups') return json({ groups: [{ id: 1, label: 'Group 1', active: true }] });
			if (request.method === 'GET' && request.path === 'support/revisions') return json({ assignmentCount: 0, autoFillCount: 0, stateToken: 's'.repeat(64), revisions: [] });
			if (request.method === 'PUT' && request.path === 'support/archive') {
				return json({ supportArchivedMonths: ['2026-07'] });
			}
			return null;
		}
	});
	await waitFor(() => supportPage.hasButton('Archive completed month'), 'Support Roster renders Archive completed month button');
	supportPage.button('Archive completed month').click();
	await waitFor(
		() => supportPage.requests.some((r) => r.path === 'support' && r.query.month === '8' && r.query.year === '2026')
			&& supportPage.mount.textContent.includes('August 2026'),
		'Support Roster advances to August 2026 after archiving July'
	);
	await backPastJuly(supportPage, 'support');
	assert.equal(supportPage.requests.filter((r) => r.path === 'ui-preferences').length, 0);
});

test('after a save that was refused, or whose answer got lost, the display settings are read again', async (t) => {
	for (const lost of [
		() => { throw new TypeError('Failed to fetch'); },
		() => json({ code: 'support_month_archived', message: 'Restore this support roster month from the archive before changing it.' }, 409),
		() => json({ message: 'Gateway Timeout' }, 504)
	]) {
		let archived = [];
		const page = startConsole(t, {
			module: 'support',
			caps: { clm_manage_support_roster: true },
			siteDate: '2026-07-15',
			config: { uiPreferences: { siteDate: '2026-07-15', supportArchivedMonths: [] } },
			answer: (request) => {
				if (request.path === 'ui-preferences') return json({ siteDate: '2026-07-15', supportArchivedMonths: archived });
				if (request.path === 'support/archive') {
					archived = ['2026-07'];
					return lost();
				}
				if (request.path === 'support') return json({ weeks: [] });
				if (request.path === 'participants/directory') return json({ participants: [] });
				if (request.path === 'groups') return json({ groups: [{ id: 1, label: 'Group 1', active: true }] });
				if (request.path === 'support/revisions') return json({ assignmentCount: 0, autoFillCount: 0, stateToken: 's'.repeat(64), revisions: [] });
				return null;
			}
		});
		const asked = () => page.requests.filter((r) => r.path === 'ui-preferences').length;
		await waitFor(() => page.hasButton('Archive completed month'), 'the roster of July');
		assert.equal(asked(), 0);
		page.button('Archive completed month').click();
		await waitFor(() => page.writes().length === 1, 'the archive request');
		// The roster stays until the answer is there; then the page says what went wrong.
		await waitFor(() => page.hasButton('Try again'), 'the page after it');
		page.button('Try again').click();
		await waitFor(() => asked() === 1, 'the settings to be read again');
		await waitFor(() => page.mount.textContent.includes('August 2026'), 'the page to leave July, which is archived');
	}
});

test('the display settings of a page that stays open are read again after five minutes', async (t) => {
	let siteDate = '2026-08-31';
	const page = startConsole(t, {
		module: 'service-schedule',
		caps: { clm_manage_service_schedule: true },
		siteDate,
		config: { uiPreferences: { siteDate, serviceScheduleArchivedMonths: [] } },
		answer: (request) => {
			if (request.path === 'ui-preferences') return json({ siteDate, serviceScheduleArchivedMonths: ['2026-07'] });
			if (request.path === 'service-schedule') {
				return json({ month: Number(request.query.month), year: Number(request.query.year), kinds: [], groups: [], candidates: {}, assignments: [], adjacentAssignments: [], readOnly: false, stateToken: 'tok', revisionCount: 0 });
			}
			if (request.path === 'service-schedule/revisions') return json({ stateToken: 'tok', revisions: [] });
			return null;
		}
	});
	const clock = page.mount.ownerDocument.defaultView.Date;
	const now = clock.now.bind(clock);
	const asked = () => page.requests.filter((request) => request.path === 'ui-preferences').length;
	const showMonth = async (button, month) => {
		await waitFor(() => page.hasButton(button), `the button ${button}`);
		const before = page.requests.filter((request) => request.path === 'service-schedule' && request.query.month === month).length;
		page.button(button).click();
		await waitFor(() => page.requests.filter((request) => request.path === 'service-schedule' && request.query.month === month).length > before, `month ${month}`);
	};

	await showMonth('Next month →', '9');
	clock.now = () => now() + 4 * 60 * 1000;
	await showMonth('Next month →', '10');
	assert.equal(asked(), 0, 'four minutes later the page still has them');

	siteDate = '2026-09-01';
	clock.now = () => now() + 6 * 60 * 1000;
	await showMonth('Next month →', '11');
	assert.equal(asked(), 1, 'after five minutes they are read again');
	await showMonth('Next month →', '12');
	assert.equal(asked(), 1, 'and kept for the next five');

	// A clock that was set back says nothing about their age.
	clock.now = () => now() - 60 * 60 * 1000;
	await showMonth('Next month →', '1');
	assert.equal(asked(), 2);
});

test('missing bootstrap uiPreferences fails closed on GET error without caching the rejection, then caches on retry', async (t) => {
	let prefAttempts = 0;
	const page = startConsole(t, {
		module: 'service-schedule',
		caps: { clm_manage_service_schedule: true },
		siteDate: '2026-07-15',
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'ui-preferences') {
				prefAttempts += 1;
				if (prefAttempts === 1) {
					return restError('clm_preferences_unreadable', 'Service schedule archive setting is invalid.', 500);
				}
				return json({ siteDate: '2026-07-15', serviceScheduleArchivedMonths: [] });
			}
			if (request.method === 'GET' && request.path === 'service-schedule') {
				return json({ month: Number(request.query.month), year: Number(request.query.year), kinds: [], groups: [], candidates: {}, assignments: [], adjacentAssignments: [], readOnly: false, stateToken: 'tok', revisionCount: 0 });
			}
			if (request.method === 'GET' && request.path === 'service-schedule/revisions') return json({ stateToken: 'tok', revisions: [] });
			return null;
		}
	});

	await waitFor(
		() => page.mount.textContent.includes('Service schedule archive setting is invalid.') && page.hasButton('Try again'),
		'fail-closed error state rendered with Try again button'
	);
	assert.equal(prefAttempts, 1);

	// Retrying must not reuse the rejected promise; it must issue a fresh GET /ui-preferences.
	page.button('Try again').click();
	await waitFor(() => page.hasButton('Next month →'), 'Service Schedule recovers on retry');
	assert.equal(prefAttempts, 2);

	// Subsequent month switch must reuse the cached preferences without another GET /ui-preferences.
	page.button('Next month →').click();
	await waitFor(() => page.requests.some((r) => r.path === 'service-schedule' && r.query.month === '8'), 'month switch succeeds');
	assert.equal(prefAttempts, 2, 'cached preferences reused after successful fallback fetch');
});

