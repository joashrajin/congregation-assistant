// WordPress console Participants page (assets/admin-app.js): Import CSV toolbar
// button, preview table rendering, expectedSha256 forwarding on commit, and
// error display.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

const SAMPLE_SHA256 = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

function openParticipants(t, { caps = { clm_manage_group_members: true, clm_manage_access: true }, groups = [{ id: 1, label: 'Group 1' }], answer = () => null } = {}) {
	return startConsole(t, {
		module: 'participants',
		caps,
		answer: (request) => {
			if (request.method === 'GET' && request.path === 'participants') return json([]);
			if (request.method === 'GET' && request.path === 'me') return json({ groups });
			return answer(request);
		}
	});
}

function attachCsvFile(page, content, name = 'roster.csv') {
	const fileInput = page.mount.querySelector('input[type="file"][name="file"]');
	assert.ok(fileInput, 'CSV file input exists');
	const fakeFile = {
		name,
		type: 'text/csv',
		async text() {
			return content;
		}
	};
	Object.defineProperty(fileInput, 'files', {
		configurable: true,
		value: [fakeFile]
	});
	fileInput.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	return fileInput;
}

test('Participants toolbar shows Import CSV beside Add participant and opens import view', async (t) => {
	const page = openParticipants(t);
	await waitFor(() => page.hasButton('Import CSV'), 'participants toolbar');

	assert.ok(page.hasButton('Add participant'));
	assert.ok(page.hasButton('Import CSV'));

	page.button('Import CSV').click();
	await waitFor(() => page.hasButton('Download sample CSV'), 'import view');

	assert.ok(page.hasButton('Back to participants'));
	assert.ok(page.hasButton('Preview'));
	assert.ok(page.hasButton('Import'));
	assert.equal(page.button('Import').disabled, true, 'Import stays disabled until preview succeeds');
	assert.ok(page.mount.querySelector('input[name="createMissingGroups"]'), 'Secretary sees createMissingGroups option');
});

test('Group overseer without clm_manage_access does not see createMissingGroups checkbox', async (t) => {
	const page = openParticipants(t, { caps: { clm_manage_group_members: true } });
	await waitFor(() => page.hasButton('Import CSV'), 'participants toolbar');

	page.button('Import CSV').click();
	await waitFor(() => page.hasButton('Preview'), 'import view');

	assert.equal(page.mount.querySelector('input[name="createMissingGroups"]'), null);
});

test('Preview renders status table and missing groups, and commit forwards expectedSha256', async (t) => {
	const csv = 'first_name,last_name,gender,group_label\nAda,Lovelace,F,Group 3\nBad,Row,X,Group 1\n';
	const page = openParticipants(t, {
		answer: (request) => {
			if (request.method === 'POST' && request.path === 'participants/import') {
				if (request.body.mode === 'preview') {
					return json({
						mode: 'preview',
						sha256: SAMPLE_SHA256,
						conflictPolicy: request.body.conflictPolicy,
						createMissingGroups: request.body.createMissingGroups,
						ready: 1,
						blocked: 1,
						missingGroups: ['Group 3'],
						rows: [
							{ line: 2, firstName: 'Ada', lastName: 'Lovelace', groupLabel: 'Group 3', status: 'ready', errors: [] },
							{ line: 3, firstName: 'Bad', lastName: 'Row', groupLabel: 'Group 1', status: 'error', errors: ['Invalid gender.'] }
						]
					});
				}
				return json({
					mode: 'commit',
					sha256: SAMPLE_SHA256,
					conflictPolicy: request.body.conflictPolicy,
					createMissingGroups: request.body.createMissingGroups,
					saved: 1,
					createdGroups: 1,
					skipped: 1,
					blocked: 1,
					missingGroups: ['Group 3'],
					rows: [
						{ line: 2, firstName: 'Ada', lastName: 'Lovelace', groupLabel: 'Group 3', status: 'ready', errors: [] },
						{ line: 3, firstName: 'Bad', lastName: 'Row', groupLabel: 'Group 1', status: 'error', errors: ['Invalid gender.'] }
					]
				});
			}
			return null;
		}
	});
	await waitFor(() => page.hasButton('Import CSV'), 'participants toolbar');
	page.button('Import CSV').click();
	await waitFor(() => page.hasButton('Preview'), 'import view');

	attachCsvFile(page, csv);
	page.set(page.mount.querySelector('select[name="conflictPolicy"]'), 'skip');
	const createGroupsBox = page.mount.querySelector('input[name="createMissingGroups"]');
	createGroupsBox.checked = true;

	page.button('Preview').click();
	await waitFor(() => page.mount.querySelector('#clm-participant-import-result table'), 'preview table');

	assert.match(page.mount.textContent, /Missing service groups referenced in CSV: Group 3/);
	assert.match(page.mount.textContent, /Ada Lovelace/);
	assert.match(page.mount.textContent, /Invalid gender\./);
	assert.equal(page.button('Import').disabled, false, 'Import unlocks after preview returns sha256');

	page.button('Import').click();
	await waitFor(() => page.writes().length === 2, 'commit request');

	const [previewReq, commitReq] = page.writes();
	assert.equal(previewReq.path, 'participants/import');
	assert.equal(previewReq.body.mode, 'preview');
	assert.equal(previewReq.body.expectedSha256, undefined);
	assert.equal(commitReq.path, 'participants/import');
	assert.equal(commitReq.body.mode, 'commit');
	assert.equal(commitReq.body.expectedSha256, SAMPLE_SHA256);
	assert.equal(commitReq.body.conflictPolicy, 'skip');
	assert.equal(commitReq.body.createMissingGroups, true);

	await waitFor(() => /Imported 1 participant and created 1 service group\. Skipped 1 row\./.test(page.mount.textContent), 'commit notice');

	createGroupsBox.checked = false;
	createGroupsBox.dispatchEvent(new page.window.Event('change', { bubbles: true }));
	assert.equal(page.button('Import').disabled, true, 'Changing group creation needs a new preview');
});

test('Server errors from preview or commit are displayed in an error notice', async (t) => {
	const page = openParticipants(t, {
		answer: (request) => {
			if (request.method === 'POST' && request.path === 'participants/import') {
				return restError('clm_import_header', 'The CSV header must include: first_name, last_name, gender, group_label.', 400);
			}
			return null;
		}
	});
	await waitFor(() => page.hasButton('Import CSV'), 'participants toolbar');
	page.button('Import CSV').click();
	await waitFor(() => page.hasButton('Preview'), 'import view');

	attachCsvFile(page, 'wrong_header\nfoo\n');
	page.button('Preview').click();
	await waitFor(() => page.mount.querySelector('.notice-error'), 'error notice');

	assert.match(page.mount.querySelector('.notice-error').textContent, /first_name, last_name, gender, group_label/);
	assert.equal(page.button('Import').disabled, true);
});
