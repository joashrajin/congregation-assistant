// @vitest-environment jsdom
// iPhone/iPad web app: attendance and partakers at the Memorial, opened from the month's
// attendance, against contracts/fixtures/mobile-memorial-attendance-v1.json.
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { renderOpsSection } from '../assets/admin-web-ops.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const read = (name) => JSON.parse(readFileSync(resolve(HERE, '../../../contracts/fixtures', name), 'utf8'));
const MEMORIAL = read('mobile-memorial-attendance-v1.json');
const MONTH = read('mobile-attendance-entry-v1.json');
const ELDER = { canViewAttendance: true, canEditAttendance: true };
// The Coordinator's or the Secretary's answer: only they enter the partakers.
const COORDINATOR = { ...MEMORIAL.elder, canWritePartakers: true };
const ATTENDANT = { ...MONTH.attendantProfile };

const flush = () => new Promise((done) => setTimeout(done, 0));
const named = (name) => [...document.querySelectorAll('button')].find((button) => button.textContent.trim() === name);
const dialog = () => document.querySelector('[role="dialog"]');
const field = (label) => [...dialog().querySelectorAll('.clm-ops-field')]
	.find((wrap) => wrap.querySelector('.clm-ops-field-label').textContent === label)?.querySelector('input');
const type = (input, value) => {
	input.value = value;
	input.dispatchEvent(new Event('input', { bubbles: true }));
};
async function save() {
	named('Save Memorial attendance').click();
	named('Confirm save').click();
	await flush();
	await flush();
}

async function clearRecord() {
	named('Clear Memorial record').click();
	named('Confirm clear').click();
	await flush();
	await flush();
}

const showMessage = vi.fn();

async function mount({ profile = ELDER, month = MEMORIAL.month, answer = () => structuredClone(COORDINATOR) } = {}) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const requests = [];
	const ctx = {
		scopes: [],
		currentProfile: () => profile,
		request: vi.fn(async (method, path, options) => {
			requests.push({ method, path, ...structuredClone(options) });
			if (path === '/attendance/memorial') return answer(method);
			const shown = structuredClone(profile.attendanceEntry ? MONTH.attendantMonth : MONTH.elderMonth);
			if (typeof month === 'function') month(shown, options.query);
			else if (month) shown.memorial = month;
			else delete shown.memorial;
			return shown;
		}),
		helpers: { showMessage: (text, kind) => showMessage(text, kind) },
	};
	await renderOpsSection('attendance', container, ctx);
	return { container, requests, memorial: () => requests.filter((request) => request.path === '/attendance/memorial') };
}

async function open(options) {
	const mounted = await mount(options);
	named('Memorial attendance').click();
	await flush();
	return mounted;
}

afterEach(() => {
	document.body.replaceChildren();
	showMessage.mockClear();
});

describe('the Memorial in Attendance', () => {
	it('is not offered while WordPress leaves it out, and asks nothing before it is opened', async () => {
		// Before the week of the Memorial, in any other month, and by an older WordPress.
		const older = await mount({ month: null });
		expect(named('Memorial attendance')).toBeUndefined();
		older.container.remove();
		const { container, memorial } = await mount();
		expect(container.textContent).toContain('Memorial 2027');
		expect(container.textContent).toContain('22 March 2027');
		expect(memorial()).toEqual([]);
		// It is no meeting of the month: nothing of it counts there.
		const cards = [...container.querySelectorAll('.clm-ops-attendance-counts')];
		expect(cards).toHaveLength(MONTH.elderMonth.meetings.length);
	});

	it('shows an elder the earlier years, and saves what changed with what was shown', async () => {
		const { memorial } = await open();
		expect(memorial()).toEqual([{ method: 'GET', path: '/attendance/memorial', query: { year: '2027' } }]);
		expect(field('Date')).toBeUndefined();
		// A line for each year, never a table that is wider than a phone.
		expect([...dialog().querySelectorAll('[role="list"] > li')].map((line) => line.textContent)).toEqual(MEMORIAL.previousTexts);
		expect(dialog().querySelector('table')).toBeNull();
		type(field('Online'), '17');
		expect(dialog().textContent).toContain('Total: 148');
		type(field('Partakers'), '149');
		await save();
		expect(dialog().textContent).toContain('There cannot be more partakers than people who attended.');
		expect(memorial()).toHaveLength(1);
		type(field('Partakers'), '2');
		await save();
		expect(memorial()[1]).toEqual({ method: 'PUT', path: '/attendance/memorial', body: MEMORIAL.partakersSave });
		expect(dialog()).toBeNull();
		expect(showMessage).toHaveBeenLastCalledWith(MEMORIAL.savedText, 'success');
	});

	it('asks for the date when no event has it', async () => {
		const { memorial } = await open({ month: { year: 2024, date: null }, answer: () => structuredClone(MEMORIAL.withoutDate) });
		type(field('Date'), '2024-03-24');
		type(field('In person'), '125');
		type(field('Online'), '30');
		type(field('Partakers'), '1');
		await save();
		expect(memorial()[1].body).toEqual(MEMORIAL.coordinatorSave);
	});

	it('takes the date from the month that has it when an attendant\'s days span two', async () => {
		const attendanceEntry = { from: '2026-03-23', to: '2026-04-03' };
		const { container, requests } = await mount({
			profile: { ...ATTENDANT, attendanceEntry },
			month: (shown, query) => {
				Object.assign(shown, { attendanceEntry, meetings: [] });
				if (query.month === '4') shown.memorial = { year: 2026, date: '2026-04-02' };
				else delete shown.memorial;
			},
		});
		expect(requests.map((request) => request.query.month)).toEqual(['3', '4']);
		expect(container.textContent).toContain('Memorial 2026');
		expect(container.textContent).toContain('2 April 2026');
	});

	it('saves no date without a count, but clears counts that were there', async () => {
		const empty = await open({ month: { year: 2024, date: null }, answer: () => structuredClone(MEMORIAL.withoutDate) });
		type(field('Date'), '2024-03-24');
		await save();
		expect(dialog().textContent).toContain('Enter at least one count.');
		expect(empty.memorial()).toHaveLength(1);
		document.body.replaceChildren();

		const none = { ...MEMORIAL.elder, inPersonAttendance: null, attendance: null };
		const { memorial } = await open({ answer: (method) => structuredClone(method === 'PUT' ? none : MEMORIAL.elder) });
		const warning = () => dialog().querySelector('.clm-ops-memorial-clear-warning');
		expect(warning().textContent).toBe('');
		expect(named('Save Memorial attendance')).toBeTruthy();
		expect(named('Save Memorial attendance').classList.contains('clm-app-button--danger')).toBe(false);

		type(field('In person'), '');
		expect(warning().textContent).toContain('All counts are empty. Clearing removes the saved Memorial 2027 record.');
		const clearBtn = named('Clear Memorial record');
		expect(clearBtn).toBeTruthy();
		expect(clearBtn.classList.contains('clm-app-button--danger')).toBe(true);
		expect(clearBtn.classList.contains('clm-ops-primary')).toBe(false);

		// Arming shows Confirm clear; changing an input disarms and restores Save Memorial attendance.
		clearBtn.click();
		expect(named('Confirm clear')).toBeTruthy();
		type(field('In person'), '131');
		expect(named('Confirm clear')).toBeUndefined();
		expect(warning().textContent).toBe('');
		expect(named('Save Memorial attendance')).toBeTruthy();
		expect(named('Save Memorial attendance').classList.contains('clm-app-button--danger')).toBe(false);
		expect(named('Save Memorial attendance').classList.contains('clm-ops-primary')).toBe(true);
		expect(memorial()).toHaveLength(1);

		// Clearing again and confirming sends the PUT and announces the cleared record.
		type(field('In person'), '');
		await clearRecord();
		expect(memorial()[1].body).toMatchObject({ inPersonAttendance: null, onlineAttendance: null, partakers: null });
		expect(dialog()).toBeNull();
		expect(showMessage).toHaveBeenLastCalledWith(MEMORIAL.clearedText, 'success');
		document.body.replaceChildren();

		// A number that somebody else entered meanwhile is kept, so the year is not cleared.
		await open({ answer: (method) => structuredClone(method === 'PUT' ? { ...none, partakers: 2 } : MEMORIAL.elder) });
		type(field('In person'), '');
		await clearRecord();
		expect(showMessage).toHaveBeenLastCalledWith(MEMORIAL.savedText, 'success');
	});

	it('does not show a clear warning when a non-Coordinator elder cannot clear saved partakers', async () => {
		await open({ answer: () => ({ ...structuredClone(MEMORIAL.elder), partakers: 2 }) });
		type(field('In person'), '');
		expect(dialog().querySelector('.clm-ops-memorial-clear-warning').textContent).toBe('');
		expect(named('Save Memorial attendance')).toBeTruthy();
		expect(named('Clear Memorial record')).toBeUndefined();
	});

	it('writes an earlier year of which not everything is known', async () => {
		const previous = [
			{ year: 2026, date: '2026-04-02', inPersonAttendance: null, onlineAttendance: null, attendance: null, partakers: 1 },
			{ year: 2025, date: '2025-04-12', inPersonAttendance: null, onlineAttendance: 30, attendance: 30, partakers: null },
		];
		await open({ answer: () => ({ ...structuredClone(MEMORIAL.elder), previous }) });
		expect([...dialog().querySelectorAll('li')].map((line) => line.textContent)).toEqual([
			'Thursday, 2 April 2026: attendance not recorded, 1 partaker',
			'Saturday, 12 April 2025: 30 (30 online), partakers not recorded',
		]);
	});

	it('keeps what was typed when WordPress refuses it', async () => {
		await open({
			answer: (method) => {
				if (method === 'PUT') throw Object.assign(new Error('Someone else changed the Memorial attendance.'), { status: 409, code: 'attendance_changed' });
				return structuredClone(COORDINATOR);
			},
		});
		type(field('Partakers'), '3');
		await save();
		expect(dialog().querySelector('[role="alert"]').textContent).toContain('Someone else changed the Memorial attendance.');
		expect(field('Partakers').value).toBe('3');
	});

	it('locks what somebody else entered for an attendant, without earlier years', async () => {
		const { memorial } = await open({ profile: ATTENDANT, answer: () => structuredClone(MEMORIAL.attendant) });
		expect(field('In person').disabled).toBe(true);
		expect(field('Online').disabled).toBe(false);
		expect(dialog().textContent).toContain('You cannot change a number that someone else entered.');
		expect(dialog().querySelector('ul')).toBeNull();
		// Neither the box nor a word of the partakers.
		expect(dialog().textContent).not.toMatch(/partaker/i);
		type(field('Online'), '17');
		await save();
		expect(memorial()[1].body).toEqual(MEMORIAL.attendantSave);
	});

	it('lets every other elder read the partakers and save the attendance', async () => {
		const { memorial } = await open({ answer: () => ({ ...structuredClone(MEMORIAL.elder), partakers: 2 }) });
		expect(field('Partakers')).toBeUndefined();
		expect(dialog().textContent).toContain('Partakers: 2');
		expect(dialog().textContent).toContain('Only the Coordinator or Secretary can enter the number of partakers.');
		type(field('Online'), '17');
		await save();
		expect(memorial()[1].body).toMatchObject({ onlineAttendance: 17, partakers: 2, expected: { partakers: 2 } });
		document.body.replaceChildren();

		// An answer without the flag is no.
		const unmarked = structuredClone(COORDINATOR);
		delete unmarked.canWritePartakers;
		await open({ answer: () => structuredClone(unmarked) });
		expect(field('Partakers')).toBeUndefined();
		expect(dialog().textContent).toContain('Partakers: not recorded');
	});

	it('only reads for somebody who may not change attendance', async () => {
		await open({ profile: { canViewAttendance: true, canEditAttendance: false } });
		expect([...dialog().querySelectorAll('input')].every((input) => input.disabled)).toBe(true);
		expect(named('Save Memorial attendance')).toBeUndefined();
		named('Close').click();
		expect(dialog()).toBeNull();
	});
});
