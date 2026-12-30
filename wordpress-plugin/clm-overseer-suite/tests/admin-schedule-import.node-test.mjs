// WordPress console (assets/admin-app.js): the year of a Meeting Workbook that is
// imported. The filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import test from 'node:test';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';

/** The import window, opened from an empty month of the meeting schedule. */
async function importWindow(t) {
	const page = startConsole(t, {
		module: 'schedule',
		search: '&month=2027-01',
		caps: { clm_manage_meeting_program: true },
		siteDate: '2026-12-27',
		answer(request) {
			if (request.path === 'schedule/import') return json({ weeks: [], conflicts: [], canCommit: false });
			if (request.path === 'weeks') return json({ weeks: [] });
			if (request.path === 'schedule/months') return json({ months: [] });
			if (request.path === 'groups') return json({ groups: [] });
			if (request.path === 'events') return json({ events: [] });
			if (request.path === 'ui-preferences') return json({ siteDate: '2026-12-27', scheduleArchivedMonths: [] });
			return json({ revisions: [], assignmentCount: 0, stateToken: null });
		}
	});
	await waitFor(() => page.hasButton('Import EPUB workbook'), 'the empty month');
	page.button('Import EPUB workbook').click();
	await waitFor(() => page.dialog(), 'the import window');
	const field = (name) => page.dialog().querySelector(`input[name="${name}"]`);
	return {
		page,
		year: () => field('year').value,
		type: (value) => page.set(field('year'), value),
		choose(name) {
			const file = new page.window.File(['epub'], name, { type: 'application/epub+zip' });
			Object.defineProperty(field('file'), 'files', { configurable: true, value: name ? [file] : [] });
			field('file').dispatchEvent(new page.window.Event('change', { bubbles: true }));
		}
	};
}

const thisYear = String(new Date().getFullYear());

test('the year of a workbook comes from its file name, and is this year without one', async (t) => {
	for (const [name, expected] of [
		['mwb_E_203101.epub', '2031'],
		['mwb_E_203111 (1).epub', '2031'],
		['203103.epub', '2031'],
		['MWB-AF-203105-print.EPUB', '2031'],
		['workbook.epub', thisYear],
		['mwb_E_203113.epub', thisYear],
		['scan-20310104.epub', thisYear],
		['mwb_E_1203101.epub', thisYear],
		['scan-150612.epub', thisYear]
	]) {
		const dialog = await importWindow(t);
		assert.equal(dialog.year(), thisYear);
		dialog.choose(name);
		assert.equal(dialog.year(), expected, name);
	}
});

test('the import window says where the year comes from', async (t) => {
	const { page } = await importWindow(t);
	assert.ok(page.dialog().textContent.includes('The year comes from the file name when it has one, such as mwb_E_202701.epub. Otherwise it is this year, so check it.'));
});

test('a year typed after the file was chosen stays, and is the one that is sent', async (t) => {
	const dialog = await importWindow(t);
	dialog.choose('mwb_E_203101.epub');
	dialog.type('2032');
	// The picker was opened again and closed without a file.
	dialog.choose('');
	assert.equal(dialog.year(), '2032');
	dialog.choose('mwb_E_203103.epub');
	assert.equal(dialog.year(), '2031');
	// jsdom does not count the file above as chosen, and would keep the form back.
	dialog.page.dialog().querySelector('form').noValidate = true;
	dialog.page.button('Preview').click();
	await waitFor(() => dialog.page.requests.some(({ path }) => path === 'schedule/import'), 'the preview');
	assert.equal(dialog.page.requests.find(({ path }) => path === 'schedule/import').formData.year, '2031');
});
