// WordPress console Territory Dashboard (assets/admin-app.js & assets/admin.css):
// summary panels render h2 headings directly under the page h1, matching the
// sibling All active cards h2 disclosure, and admin.css styles
// .clm-territory-summary-title h2 to preserve margin and font size.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';

const ADMIN_CSS = readFileSync(new URL('../assets/admin.css', import.meta.url), 'utf8');

const GROUPS = [
	{ id: 1, label: 'North Group', active: true }
];

const OVERSEERS = [
	{ id: 10, displayName: 'Brother North', groupIds: [1] }
];

const TERRITORIES = [
	{ id: 't-01', number: 1, locality: 'Cedar Lane', status: 'active', isException: false, allocationType: 'service_group', allocationGroupId: 1 },
	{ id: 't-02', number: 2, locality: 'Maple Court', status: 'active', isException: false, allocationType: 'service_group', allocationGroupId: 1 }
];

const OVERVIEW = {
	today: '2026-12-20',
	serviceYear: '2027',
	stats: { active: 2, inProgress: 1, needsAttention: 1, dueSoon: 0, exceptions: 0, coverageEligible: 2, coveredThisServiceYear: 1, coveragePercent: 50 },
	territories: [
		{
			territory: TERRITORIES[0],
			status: 'never-worked',
			isCurrentlyAssigned: false,
			coverageEligible: true
		},
		{
			territory: TERRITORIES[1],
			status: 'in-progress',
			isCurrentlyAssigned: true,
			currentAssignee: 'Brother North',
			coverageEligible: true
		}
	],
	recentlyCompleted: [
		{
			territoryNumber: 2,
			locality: 'Maple Court',
			completedDate: '2026-11-15',
			overseerName: 'Brother North'
		}
	]
};

test('Territory Dashboard summary panels render h2 headings with aria-labelledby and matching admin.css styles', async (t) => {
	const page = startConsole(t, {
		module: 'territory-dashboard',
		caps: { clm_manage_territories: true },
		styles: true,
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'territories') return json({ territories: TERRITORIES });
			if (request.method === 'GET' && request.path === 'territories/overview') return json(OVERVIEW);
			if (request.method === 'GET' && request.path === 'groups') return json({ groups: GROUPS });
			if (request.method === 'GET' && request.path === 'territories/overseers') return json({ overseers: OVERSEERS });
			return null;
		}
	});

	await waitFor(() => page.mount.querySelectorAll('section.clm-territory-summary-card').length === 3, 'territory dashboard panels');

	const panels = [...page.mount.querySelectorAll('section.clm-territory-summary-card')];
	assert.equal(panels.length, 3);
	assert.equal(page.mount.querySelectorAll('h3').length, 0, 'dashboard should not skip heading levels with h3');

	const expected = [
		['clm-territory-needs-attention', 'Needs attention'],
		['clm-territory-currently-out', 'Currently out'],
		['clm-territory-recently-completed', 'Recently completed']
	];
	for (const [index, [id, title]] of expected.entries()) {
		const panel = panels[index];
		assert.equal(panel.getAttribute('aria-labelledby'), id);
		const heading = panel.querySelector('.clm-territory-summary-title > h2');
		assert.ok(heading, `panel "${title}" renders an h2 heading`);
		assert.equal(heading.id, id);
		assert.equal(heading.textContent, title);
		const computed = page.window.getComputedStyle(heading);
		assert.equal(computed.marginTop, '0px');
		assert.equal(computed.fontSize, '17px');
	}

	const disclosureHeading = page.mount.querySelector('#clm-territory-dashboard-all-cards-heading');
	assert.equal(disclosureHeading?.tagName, 'H2');

	assert.match(ADMIN_CSS, /\.clm-territory-summary-title\s+h2\s*\{[^}]*margin:\s*0;[^}]*font-size:\s*17px;/s);
	assert.doesNotMatch(ADMIN_CSS, /\.clm-territory-summary-title\s+h3\b/);
});
