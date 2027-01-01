// Run with: node --test wordpress-plugin/clm-overseer-suite/tests/maintenance-shared-hall.node-test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import {
	parseMaintenanceAssignment,
	parseMaintenanceOverview,
} from '../assets/participant-web-core-v1.mjs';

const fixture = JSON.parse(
	readFileSync(new URL('../../../contracts/fixtures/mobile-maintenance-v1.json', import.meta.url), 'utf8')
);

test('parseMaintenanceOverview reads shared-hall congregations and defaults empty when absent', () => {
	const parsed = parseMaintenanceOverview(fixture.overview);
	assert.deepEqual(parsed.congregations, fixture.overview.congregations);
	assert.equal(parsed.myAssignments[0].congregationId, null);
	assert.equal(parsed.myAssignments[0].congregationName, null);

	const withoutCongs = { ...fixture.overview };
	delete withoutCongs.congregations;
	assert.deepEqual(parseMaintenanceOverview(withoutCongs).congregations, []);
});

test('parseMaintenanceAssignment preserves other-congregation assignment details', () => {
	const base = fixture.overview.managedAssignments[0];
	const other = parseMaintenanceAssignment({
		...base,
		mainAssigneeId: '',
		mainAssigneeName: 'Example East',
		congregationId: 1,
		congregationName: 'Example East',
		helpers: [],
		canRequestHelp: false,
	});
	assert.equal(other.congregationId, 1);
	assert.equal(other.congregationName, 'Example East');
	assert.equal(other.mainAssigneeId, '');
	assert.equal(other.mainAssigneeName, 'Example East');
	assert.equal(other.canRequestHelp, false);
});
