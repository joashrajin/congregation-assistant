// WordPress console (assets/admin-app.js): direct schedule and overseer links on
// Notices from publishers, plus destination screen highlighting, overseer dialog
// launch, reduced-motion handling, and accessible stale-target notices.
// The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';

const today = '2027-01-10';

const fullNavigation = {
	schedule: { hub: 'schedules', page: 'clm-overseer-schedules', tab: 'schedule' },
	support: { hub: 'schedules', page: 'clm-overseer-schedules', tab: 'support' },
	'service-schedule': { hub: 'schedules', page: 'clm-overseer-schedules', tab: 'service-schedule' },
	talks: { hub: 'schedules', page: 'clm-overseer-schedules', tab: 'talks' },
	'field-service-meetings': { hub: 'field-service', page: 'clm-overseer-field-service', tab: 'field-service-meetings' }
};

function sampleNotices() {
	return [
		{
			id: 'n-midweek',
			kind: 'midweek',
			target: 'meeting:assign-1',
			date: '2027-01-14',
			participantId: 'p-1',
			participantName: 'David Mokoena',
			part: 'Bible Reading',
			role: 'Main Hall',
			reason: 'Traveling for work this week',
			sentAt: '2027-01-10T08:00:00Z'
		},
		{
			id: 'n-support',
			kind: 'support',
			target: 'support:sup-1:midweek',
			date: '2027-01-14',
			participantId: 'p-2',
			participantName: 'Samuel Nkosi',
			part: 'Audio & Video',
			role: 'Sound',
			reason: 'Family commitment',
			sentAt: '2027-01-09T14:00:00Z'
		},
		{
			id: 'n-service',
			kind: 'service',
			target: 'service:svc-1',
			date: '2027-01-15',
			participantId: 'p-3',
			participantName: 'Dan Sample',
			part: 'Weekday group lead',
			role: '',
			reason: 'Medical appointment',
			sentAt: '2027-01-09T12:00:00Z'
		},
		{
			id: 'n-talk',
			kind: 'public_talk',
			target: 'talk:talk-1:chairman',
			date: '2027-01-17',
			participantId: 'p-4',
			participantName: 'Ben Sample',
			part: 'Public Talk',
			role: 'Chairman',
			reason: 'Out of town',
			sentAt: '2027-01-08T10:00:00Z'
		},
		{
			id: 'n-fsm',
			kind: 'field_service',
			target: 'fsm:arr-1:2027-01-16',
			date: '2027-01-16',
			participantId: 'p-5',
			participantName: 'Alex Example',
			part: 'Saturday Morning Group 2',
			role: '',
			reason: '',
			sentAt: '2027-01-09T09:00:00Z'
		}
	];
}

function startOverview(t, { notices = sampleNotices(), navigation = fullNavigation } = {}) {
	return startConsole(t, {
		module: 'dashboard',
		siteDate: today,
		config: {
			canSeePublisherNotices: true,
			navigation
		},
		answer(request) {
			if (request.path === 'dashboard') {
				return json({ groups: 3, participants: 64, upcomingWeeks: 4, recentReports: 0 });
			}
			if (request.path === 'assignment-notices') {
				return json({ notices });
			}
			if (request.path === 'schedule-drafts') {
				return json({ months: [] });
			}
			if (request.path === 'announcements') {
				return json({ proposals: { waiting: [] } });
			}
			return json({});
		}
	});
}

test('Overview pairs primary Show in schedule or Change overseer links beside secondary Mark handled for all five notice kinds', async (t) => {
	const page = startOverview(t);
	await waitFor(() => page.mount.querySelectorAll('.clm-notice-row-actions').length === 5, 'five publisher notice rows');

	const rows = [...page.mount.querySelectorAll('tbody tr')];
	assert.equal(rows.length, 5);

	const expected = [
		{ label: 'Show in schedule', tab: 'schedule', page: 'clm-overseer-schedules', month: '2027-01', date: '2027-01-14', target: 'meeting:assign-1', name: 'David Mokoena', part: 'Bible Reading · Main Hall' },
		{ label: 'Show in schedule', tab: 'support', page: 'clm-overseer-schedules', month: '2027-01', date: '2027-01-14', target: 'support:sup-1:midweek', name: 'Samuel Nkosi', part: 'Audio & Video · Sound' },
		{ label: 'Show in schedule', tab: 'service-schedule', page: 'clm-overseer-schedules', month: '2027-01', date: '2027-01-15', target: 'service:svc-1', name: 'Dan Sample', part: 'Weekday group lead' },
		{ label: 'Show in schedule', tab: 'talks', page: 'clm-overseer-schedules', month: '2027-01', date: '2027-01-17', target: 'talk:talk-1:chairman', name: 'Ben Sample', part: 'Public Talk · Chairman' },
		{ label: 'Change overseer', tab: 'field-service-meetings', page: 'clm-overseer-field-service', month: '2027-01', date: '2027-01-16', target: 'fsm:arr-1:2027-01-16', name: 'Alex Example', part: 'Saturday Morning Group 2' }
	];

	rows.forEach((row, index) => {
		const spec = expected[index];
		const actions = row.querySelector('.clm-notice-row-actions');
		const link = actions.querySelector('a');
		const handled = actions.querySelector('button');
		assert.ok(link, `row ${index} has navigation link`);
		assert.ok(handled, `row ${index} has Mark handled button`);
		assert.equal(link.textContent.trim(), spec.label);
		assert.ok(link.classList.contains('button-primary'), 'navigation link is primary action');
		assert.ok(handled.classList.contains('button') && !handled.classList.contains('button-primary'), 'Mark handled stays secondary action');

		const parsed = new URL(link.getAttribute('href'), 'https://example.test/wp-admin/admin.php');
		assert.equal(parsed.searchParams.get('page'), spec.page);
		assert.equal(parsed.searchParams.get('tab'), spec.tab);
		assert.equal(parsed.searchParams.get('month'), spec.month);
		assert.equal(parsed.searchParams.get('date'), spec.date);
		assert.equal(parsed.searchParams.get('target'), spec.target);

		const linkAria = link.getAttribute('aria-label') || '';
		assert.ok(linkAria.startsWith(`${spec.label}: `), `aria-label starts with visible label: ${linkAria}`);
		assert.ok(linkAria.includes(spec.name), `aria-label includes publisher name: ${linkAria}`);
		assert.ok(linkAria.includes(spec.part), `aria-label includes part label: ${linkAria}`);
		assert.ok(linkAria.includes('January 2027'), `aria-label includes assignment date: ${linkAria}`);

		const handledAria = handled.getAttribute('aria-label') || '';
		assert.ok(handledAria.startsWith('Mark handled: '), `Mark handled aria-label starts with visible label: ${handledAria}`);
		assert.ok(handledAria.includes(spec.name));
		assert.ok(handledAria.includes(spec.part));
	});
});

test('Overview hides the navigation link when hubRouteEntry lacks access to the destination module, while keeping Mark handled', async (t) => {
	const page = startOverview(t, {
		navigation: {
			schedule: fullNavigation.schedule
		}
	});
	await waitFor(() => page.mount.querySelectorAll('.clm-notice-row-actions').length === 5, 'five publisher notice rows');

	const rows = [...page.mount.querySelectorAll('tbody tr')];
	assert.ok(rows[0].querySelector('.clm-notice-row-actions a'), 'midweek link is shown when schedule module is accessible');
	for (let index = 1; index < rows.length; index++) {
		assert.equal(rows[index].querySelector('.clm-notice-row-actions a'), null, `row ${index} hides link without module access`);
		assert.ok(rows[index].querySelector('.clm-notice-row-actions button'), `row ${index} keeps Mark handled`);
	}
});

test('Schedule deep link opens the matching week, highlights the assignment slot, and respects prefers-reduced-motion', async (t) => {
	const scrollCalls = [];
	const page = startConsole(t, {
		module: 'schedule',
		search: '&month=2027-01&date=2027-01-14&target=meeting%3Aassign-1',
		caps: { clm_manage_meeting_program: true },
		siteDate: today,
		globals: {
			matchMedia: (query) => ({ matches: query === '(prefers-reduced-motion: reduce)' })
		},
		answer(request) {
			if (request.path === 'ui-preferences') return json({ siteDate: today });
			if (request.path === 'groups') return json({ groups: [] });
			if (request.path === 'events') return json({ events: [] });
			if (request.path === 'schedule/months') return json({ months: ['2027-01'] });
			if (request.path === 'schedule-drafts') return json({ kind: 'midweek', month: '2027-01', published: true, waiting: 0, people: 0, picks: [] });
			if (request.path === 'schedule/revisions') return json({ assignmentCount: 1, stateToken: 'tok-1', revisions: [] });
			if (request.path === 'weeks') {
				return json({
					weeks: [{
						id: 'week-1',
						weekDate: 'January 11-17, 2027',
						weekStart: '2027-01-11',
						weekEnd: '2027-01-17',
						meetingDate: '2027-01-14',
						bibleReading: 'Isaiah 1-3',
						month: 1,
						year: 2027,
						cancelled: false,
						midweekCancelled: false
					}]
				});
			}
			if (request.path === 'weeks/week-1') {
				return json({
					id: 'week-1',
					weekDate: 'January 11-17, 2027',
					weekStart: '2027-01-11',
					meetingDate: '2027-01-14',
					bibleReading: 'Isaiah 1-3',
					classroomCount: 1,
					parts: [{
						id: 'part-1',
						section: 'treasures',
						partType: 'bibleReading',
						partNumber: 3,
						title: 'Bible Reading',
						durationMinutes: 4,
						assignments: [{
							id: 'assign-1',
							role: 'student',
							classroom: 'main',
							participantId: 'p-1',
							participant: { id: 'p-1', firstName: 'David', lastName: 'Mokoena', gender: 'M' }
						}]
					}]
				});
			}
			if (request.path === 'weeks/week-1/revisions') {
				return json({ assignmentCount: 1, stateToken: 'tok-w1', revisions: [] });
			}
			return null;
		}
	});
	page.window.HTMLElement.prototype.scrollIntoView = function (options) {
		scrollCalls.push(options);
	};

	await waitFor(() => page.mount.querySelector('[data-clm-schedule-anchor="meeting:assign-1"]'), 'highlighted midweek slot');
	const slot = page.mount.querySelector('[data-clm-schedule-anchor="meeting:assign-1"]');
	assert.ok(slot.classList.contains('clm-schedule-highlight'), 'matching assignment slot is highlighted');
	assert.equal(page.document.activeElement, slot, 'matching assignment slot receives focus');
	assert.equal(scrollCalls.at(-1)?.behavior, 'auto', 'reduced motion uses auto scroll behavior');
});

test('Schedule stale deep link shows a focused inline notice without errors', async (t) => {
	const page = startConsole(t, {
		module: 'schedule',
		search: '&month=2027-01&date=2027-01-14&target=meeting%3Amissing-99',
		caps: { clm_manage_meeting_program: true },
		siteDate: today,
		answer(request) {
			if (request.path === 'ui-preferences') return json({ siteDate: today });
			if (request.path === 'groups') return json({ groups: [] });
			if (request.path === 'events') return json({ events: [] });
			if (request.path === 'schedule/months') return json({ months: ['2027-01'] });
			if (request.path === 'schedule-drafts') return json({ kind: 'midweek', month: '2027-01', published: true, waiting: 0, people: 0, picks: [] });
			if (request.path === 'schedule/revisions') return json({ assignmentCount: 0, stateToken: 'tok-1', revisions: [] });
			if (request.path === 'weeks') return json({ weeks: [] });
			return null;
		}
	});

	await waitFor(() => page.mount.querySelector('.clm-schedule-missing'), 'missing assignment notice');
	const banner = page.mount.querySelector('.clm-schedule-missing');
	assert.match(banner.textContent, /no longer on the schedule/);
	assert.equal(banner.getAttribute('role'), 'status');
	assert.equal(page.document.activeElement, banner);
});

test('Support roster deep link highlights the matching week row and handles stale targets', async (t) => {
	const supportAnswer = (assignments) => (request) => {
		if (request.path === 'ui-preferences') return json({ siteDate: today });
		if (request.path === 'participants/directory') {
			return json({ participants: [{ id: 'p-2', firstName: 'Samuel', lastName: 'Nkosi', gender: 'M', active: true }] });
		}
		if (request.path === 'groups') return json({ groups: [{ id: 1, label: 'Group 1' }] });
		if (request.path === 'support/revisions') return json({ assignmentCount: 1, autoFillCount: 0, stateToken: 's-1', revisions: [] });
		if (request.path === 'schedule-drafts') return json({ kind: 'support', month: '2027-01', published: true, waiting: 0, people: 0, picks: [] });
		if (request.path === 'support') {
			return json({
				weeks: [{
					id: 'w-1',
					weekDate: 'January 11-17, 2027',
					meetingDate: '2027-01-14',
					weekendDate: '2027-01-17',
					cancelled: false,
					midweekCancelled: false,
					weekendCancelled: false,
					assignments
				}]
			});
		}
		return null;
	};

	await t.test('highlights matching row', async (st) => {
		const page = startConsole(st, {
			module: 'support',
			search: '&month=2027-01&date=2027-01-14&target=support%3Asup-1%3Amidweek',
			caps: { clm_manage_support_roster: true },
			siteDate: today,
			answer: supportAnswer({
				sound: { id: 'sup-1', role: 'sound', roleLabel: 'Sound', roleEnabled: true, participantId: 'p-2', participant: { id: 'p-2', firstName: 'Samuel', lastName: 'Nkosi' } }
			})
		});
		await waitFor(() => page.mount.querySelector('tr.clm-schedule-highlight'), 'highlighted support row');
		const row = page.mount.querySelector('tr.clm-schedule-highlight');
		assert.equal(row.getAttribute('data-clm-support-week-id'), 'w-1');
		assert.equal(page.document.activeElement, row);
	});

	await t.test('shows focused inline notice when assignment is missing', async (st) => {
		const page = startConsole(st, {
			module: 'support',
			search: '&month=2027-01&date=2027-01-14&target=support%3Amissing%3Amidweek',
			caps: { clm_manage_support_roster: true },
			siteDate: today,
			answer: supportAnswer({})
		});
		await waitFor(() => page.mount.querySelector('.clm-schedule-missing'), 'missing support notice');
		const banner = page.mount.querySelector('.clm-schedule-missing');
		assert.equal(page.document.activeElement, banner);
		assert.match(banner.textContent, /no longer on the schedule/);
	});
});

test('Service schedule deep link highlights the matching entry and handles stale targets', async (t) => {
	const serviceAnswer = (assignments, key = '2027-01') => (request) => {
		if (request.path === 'ui-preferences') return json({ siteDate: today });
		if (request.path === 'schedule-drafts') return json({ kind: 'service', month: '2027-01', published: true, waiting: 0, people: 0, picks: [] });
		if (request.path === 'service-schedule/revisions') return json({ stateToken: 'svc-tok', revisions: [] });
		if (request.path === 'service-schedule') {
			return json({
				month: Number(key.slice(5)),
				year: Number(key.slice(0, 4)),
				readOnly: false,
				stateToken: 'svc-tok',
				revisionCount: 0,
				kinds: { weekday_group_lead: { label: 'Weekday group lead', enabled: true } },
				groups: [{ id: 1, label: 'North' }],
				candidates: { weekday_group_lead: [{ id: 'p-3', name: 'Dan Sample', groupId: 1 }] },
				adjacentAssignments: [],
				assignments
			});
		}
		return null;
	};

	await t.test('highlights matching service entry', async (st) => {
		const page = startConsole(st, {
			module: 'service-schedule',
			search: '&month=2027-01&date=2027-01-15&target=service%3Asvc-1',
			caps: { clm_manage_service_schedule: true },
			siteDate: today,
			answer: serviceAnswer([{
				id: 'svc-1',
				kind: 'weekday_group_lead',
				date: '2027-01-15',
				groupId: 1,
				groupLabel: 'North',
				participantId: 'p-3',
				participantName: 'Dan Sample',
				version: 1
			}])
		});
		await waitFor(() => page.mount.querySelector('.clm-service-entry.clm-schedule-highlight'), 'highlighted service entry');
		const entry = page.mount.querySelector('.clm-service-entry.clm-schedule-highlight');
		assert.equal(entry.getAttribute('data-clm-schedule-anchor'), 'service:svc-1');
		assert.equal(page.document.activeElement, entry);
	});

	await t.test('finds a day of a week that began last month in that month', async (st) => {
		const asked = [];
		const days = {
			'2027-04': [],
			'2027-03': [{ id: 'svc-1', kind: 'weekday_group_lead', date: '2027-04-01', groupId: 1, groupLabel: 'North', participantId: 'p-3', participantName: 'Dan Sample', version: 1 }]
		};
		const page = startConsole(st, {
			module: 'service-schedule',
			search: '&month=2027-04&date=2027-04-01&target=service%3Asvc-1',
			caps: { clm_manage_service_schedule: true },
			siteDate: today,
			answer: (request) => {
				if (request.path !== 'service-schedule') return serviceAnswer([])(request);
				const month = `${request.query.year}-${String(request.query.month).padStart(2, '0')}`;
				asked.push(month);
				return serviceAnswer(days[month] ?? [], month)(request);
			}
		});
		await waitFor(() => page.mount.querySelector('.clm-service-entry.clm-schedule-highlight'), 'the day in March');
		assert.deepEqual(asked, ['2027-04', '2027-03']);
		assert.equal(page.mount.querySelector('.clm-schedule-missing'), null);
	});

	await t.test('shows focused inline notice when service assignment is missing', async (st) => {
		const page = startConsole(st, {
			module: 'service-schedule',
			search: '&month=2027-01&date=2027-01-15&target=service%3Amissing',
			caps: { clm_manage_service_schedule: true },
			siteDate: today,
			answer: serviceAnswer([])
		});
		await waitFor(() => page.mount.querySelector('.clm-schedule-missing'), 'missing service notice');
		assert.equal(page.document.activeElement, page.mount.querySelector('.clm-schedule-missing'));
	});
});

test('Public talks deep link highlights matching talk row, Watchtower conductor row, and degrades cleanly when cancelled or missing', async (t) => {
	const talksAnswer = (talks, weekends = []) => (request) => {
		if (request.path === 'talks') return json({ talks });
		if (request.path === 'weekend-meetings') return json({ enabled: true, weekends });
		if (request.path === 'schedule-drafts') return json({ months: [] });
		return null;
	};

	await t.test('highlights matching talk row', async (st) => {
		const page = startConsole(st, {
			module: 'talks',
			search: '&month=2027-01&date=2027-01-17&target=talk%3Atalk-1%3Achairman',
			caps: { clm_manage_public_talks: true },
			siteDate: today,
			answer: talksAnswer([{
				id: 'talk-1',
				date: '2027-01-17',
				talkNumber: 12,
				title: 'Faith in Action',
				speakerName: 'Visiting Speaker',
				chairmanName: 'Ben Sample',
				watchtowerReaderName: 'Paul Botha',
				status: 'confirmed'
			}])
		});
		await waitFor(() => page.mount.querySelector('tr.clm-schedule-highlight'), 'highlighted talk row');
		const row = page.mount.querySelector('tr.clm-schedule-highlight');
		assert.equal(row.getAttribute('data-clm-talk-id'), 'talk-1');
		assert.equal(page.document.activeElement, row);
	});

	await t.test('shows focused inline notice when talk is cancelled', async (st) => {
		const page = startConsole(st, {
			module: 'talks',
			search: '&month=2027-01&date=2027-01-17&target=talk%3Atalk-1%3Achairman',
			caps: { clm_manage_public_talks: true },
			siteDate: today,
			answer: talksAnswer([{
				id: 'talk-1',
				date: '2027-01-17',
				talkNumber: 12,
				title: 'Faith in Action',
				speakerName: 'Visiting Speaker',
				chairmanName: 'Ben Sample',
				watchtowerReaderName: 'Paul Botha',
				status: 'cancelled'
			}])
		});
		await waitFor(() => page.mount.querySelector('.clm-schedule-missing'), 'cancelled talk notice');
		const banner = page.mount.querySelector('.clm-schedule-missing');
		assert.equal(page.document.activeElement, banner);
		assert.match(banner.textContent, /cancelled/);
	});
});

test('Field service meetings deep link launches Change overseer dialog preselected to the matching date and handles edge cases', async (t) => {
	const fsmBundle = (meetings) => ({
		today,
		from: '2027-01-10',
		to: '2027-02-20',
		canManageAllGroups: true,
		groups: [{ id: 2, label: 'Group 2' }],
		arrangements: [{
			id: 'arr-1',
			groupId: 2,
			groupName: 'Group 2',
			type: 'field_service',
			repeat: 'weekly',
			weekday: 6,
			startTime: '09:00',
			locationLabel: 'Kingdom Hall',
			conductorParticipantId: 'p-5',
			conductorName: 'Alex Example',
			rotation: [],
			manageable: true,
			rowVersion: 1
		}],
		meetings,
		candidates: [
			{ id: 'p-5', name: 'Alex Example', groupId: 2, awayDates: [] },
			{ id: 'p-6', name: 'Andrew Mthembu', groupId: 2, awayDates: [] }
		]
	});

	await t.test('opens Change overseer dialog preselected to the matching date', async (st) => {
		const page = startConsole(st, {
			module: 'field-service-meetings',
			search: '&month=2027-01&date=2027-01-16&target=fsm%3Aarr-1%3A2027-01-16',
			caps: { clm_manage_field_service: true },
			siteDate: today,
			answer(request) {
				if (request.path === 'field-service-meetings') {
					return json(fsmBundle([
						{
							key: 'arr-1:2027-01-16',
							arrangementId: 'arr-1',
							overrideId: null,
							date: '2027-01-16',
							startTime: '09:00',
							type: 'field_service',
							repeat: 'weekly',
							groupId: 2,
							groupName: 'Group 2',
							locationLabel: 'Kingdom Hall',
							conductorParticipantId: 'p-5',
							conductorName: 'Alex Example',
							status: 'scheduled',
							started: false,
							manageable: true,
							rowVersion: 1
						},
						{
							key: 'arr-1:2027-01-23',
							arrangementId: 'arr-1',
							overrideId: null,
							date: '2027-01-23',
							startTime: '09:00',
							type: 'field_service',
							repeat: 'weekly',
							groupId: 2,
							groupName: 'Group 2',
							locationLabel: 'Kingdom Hall',
							conductorParticipantId: 'p-5',
							conductorName: 'Alex Example',
							status: 'scheduled',
							started: false,
							manageable: true,
							rowVersion: 1
						}
					]));
				}
				return null;
			}
		});
		await waitFor(() => page.dialog(), 'Change overseer dialog');
		const dialog = page.dialog();
		assert.match(dialog.querySelector('h2').textContent, /Change overseer/i);
		const dateSelect = dialog.querySelector('select[name="date"]');
		assert.ok(dateSelect, 'date select is shown in repeating meeting dialog');
		assert.equal(dateSelect.value, '0', 'matching date is preselected');
		assert.match(dateSelect.selectedOptions[0].textContent, /16 Jan|16 January/i);
	});

	const edgeCases = [
		['missing or outside six-week window', [], /outside the next six weeks/],
		['cancelled meeting', [{
			key: 'arr-1:2027-01-16', arrangementId: 'arr-1', overrideId: null, date: '2027-01-16',
			startTime: '09:00', type: 'field_service', repeat: 'weekly', groupId: 2, groupName: 'Group 2',
			status: 'cancelled', started: false, manageable: true, rowVersion: 1
		}], /has been cancelled/],
		['already started meeting', [{
			key: 'arr-1:2027-01-16', arrangementId: 'arr-1', overrideId: null, date: '2027-01-16',
			startTime: '09:00', type: 'field_service', repeat: 'weekly', groupId: 2, groupName: 'Group 2',
			status: 'scheduled', started: true, manageable: true, rowVersion: 1
		}], /already started/]
	];

	for (const [name, meetings, pattern] of edgeCases) {
		await t.test(`shows focused inline notice for ${name}`, async (st) => {
			const page = startConsole(st, {
				module: 'field-service-meetings',
				search: '&month=2027-01&date=2027-01-16&target=fsm%3Aarr-1%3A2027-01-16',
				caps: { clm_manage_field_service: true },
				siteDate: today,
				answer(request) {
					if (request.path === 'field-service-meetings') return json(fsmBundle(meetings));
					return null;
				}
			});
			await waitFor(() => page.mount.querySelector('.clm-schedule-missing'), `inline notice for ${name}`);
			assert.equal(page.dialog(), null, 'dialog is not opened');
			const banner = page.mount.querySelector('.clm-schedule-missing');
			assert.match(banner.textContent, pattern);
			assert.equal(page.document.activeElement, banner);
		});
	}
});
