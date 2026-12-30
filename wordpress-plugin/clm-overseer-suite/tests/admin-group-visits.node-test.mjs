// Node-native tests of Service Overseer group visits in the WordPress console
// (assets/admin-app.js) and Overview parsing (assets/participant-web-core-v1.mjs)
// against contracts/fixtures/mobile-group-visits-v1.json.
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractFixture, json, startConsole, waitFor } from './admin-console-harness.mjs';
import {
	groupVisitDateRangeText,
	groupVisitReminderText,
	groupVisitsSection,
	parseOverviewGroupVisits
} from '../assets/participant-web-core-v1.mjs';

const fixture = contractFixture('mobile-group-visits-v1.json');

function bundle(change = (value) => value) {
	return change(structuredClone(fixture.bundle));
}

test('Service Overseer opens directly on Group visits and never fetches confidential shepherding calls', async (t) => {
	const page = startConsole(t, {
		module: 'shepherding',
		caps: { clm_manage_service_schedule: true },
		canManageGroupVisits: true,
		siteDate: fixture.bundle.today,
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'group-visits') return json(bundle());
			if (request.method !== 'GET') return json({ success: true });
			return null;
		}
	});
	await waitFor(() => page.mount.textContent.includes('Add group visit'), 'group visits page');
	assert.deepEqual(
		page.requests.map((r) => [r.method, r.path]),
		[['GET', 'group-visits']]
	);
	assert.match(page.mount.textContent, /Service Overseer group visits/);
	assert.match(page.mount.textContent, /Group 4/);
	assert.match(page.mount.textContent, /Group 3/);
	assert.ok(!page.hasButton('Shepherding calls'), 'Service Overseer does not see individual calls tab');
});

test('Coordinator sees both tabs and can switch from Shepherding calls to Group visits and generate a schedule', async (t) => {
	const callsFixture = contractFixture('mobile-shepherding-v1.json');
	const page = startConsole(t, {
		module: 'shepherding',
		caps: { clm_manage_shepherding: true, clm_manage_service_schedule: true },
		canManageGroupVisits: true,
		siteDate: fixture.bundle.today,
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'shepherding-calls') return json(callsFixture.bundle);
			if (request.method === 'GET' && request.path === 'group-visits') return json(bundle());
			if (request.method === 'POST' && request.path === 'group-visits/generate') {
				return json(request.body.save ? { ...fixture.generate.response, saved: true } : fixture.generate.response);
			}
			return null;
		}
	});
	await waitFor(() => page.mount.textContent.includes('Add shepherding call'), 'shepherding calls tab');
	assert.ok(page.hasButton('Group visits'));

	page.button('Group visits').click();
	await waitFor(() => page.mount.textContent.includes('Generate future schedule'), 'group visits tab');

	page.button('Generate future schedule').click();
	const dialog = page.dialog();
	const previewBtn = [...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Preview schedule');
	assert.ok(previewBtn);
	// Saving before a preview of these choices is refused, and nothing is sent.
	dialog.querySelector('form').dispatchEvent(new page.window.Event('submit', { cancelable: true }));
	await waitFor(() => page.window.document.body.textContent.includes('Preview the schedule for these choices before saving.'), 'preview-first refusal');
	assert.equal(page.writes().some((w) => w.path === 'group-visits/generate'), false);
	previewBtn.click();
	await waitFor(() => dialog.textContent.includes('Circuit Assembly'), 'preview skipped event');
	assert.match(dialog.textContent, /Group 4/);
	assert.match(dialog.textContent, /Left out, already planned: Group 1/);

	dialog.querySelector('form').dispatchEvent(new page.window.Event('submit', { cancelable: true }));
	await waitFor(() => page.writes().some((w) => w.path === 'group-visits/generate' && w.body.save === true), 'saved generation');
});

test('participant web core parses and renders Overview group visits with role reminders', async (t) => {
	const parsed = parseOverviewGroupVisits(fixture.assignments, fixture.bundle.today);
	assert.equal(parsed.length, 1);
	assert.equal(parsed[0].groupName, 'Group 4');
	assert.deepEqual(parsed[0].reminders, ['group_overseer']);
	assert.match(groupVisitDateRangeText('2026-12-05', '2026-12-06'), /5–6/);
	assert.match(groupVisitReminderText('group_overseer'), /week before the visit/i);
	assert.match(groupVisitReminderText('secretary'), /service records/i);

	// Absent on older plugin -> empty.
	assert.equal(parseOverviewGroupVisits({}, fixture.bundle.today).length, 0);

	const page = startConsole(t, {
		module: 'shepherding',
		caps: { clm_manage_service_schedule: true },
		canManageGroupVisits: true,
		siteDate: fixture.bundle.today,
		answer: () => json(bundle())
	});
	const section = groupVisitsSection(page.document, parsed);
	assert.ok(section);
	assert.match(section.textContent, /Service Overseer group visits/);
	assert.match(section.textContent, /Service Overseer visit · Group 4/);
	assert.match(section.textContent, /week before the visit/i);
});
