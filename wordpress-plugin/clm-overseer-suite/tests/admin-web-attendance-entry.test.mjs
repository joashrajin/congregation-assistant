// @vitest-environment jsdom
// iPhone/iPad web app: Attendance keeps the count in person and the count online apart, and a
// hall attendant or sound operator enters this week's and last week's counts, checked against
// the shared contract (contracts/fixtures/mobile-attendance-entry-v1.json).
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { opsSectionsForScopes, renderOpsSection } from '../assets/admin-web-ops.mjs';
import { validateAdminProfile, validateProfile } from '../assets/participant-web-core-v1.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const FIXTURE = JSON.parse(readFileSync(resolve(HERE, '../../../contracts/fixtures/mobile-attendance-entry-v1.json'), 'utf8'));
const clone = (value) => structuredClone(value);
const ATTENDANT = { ...FIXTURE.attendantProfile };
const ELDER = { canViewAttendance: true, canEditAttendance: true };

const flush = () => new Promise((done) => setTimeout(done, 0));
const buttonNamed = (root, name) => [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === name);
const type = (input, value) => {
	input.value = value;
	input.dispatchEvent(new Event('input', { bubbles: true }));
};
/** The card's date, written in words, as the ISO date the fixture has. */
const dateOf = (node) => new Date(`${node.querySelector('.clm-ops-card-date').textContent} UTC`).toISOString().slice(0, 10);
const cards = (container) => [...container.querySelectorAll('.clm-ops-attendance-record .clm-ops-card')];
const card = (container, date, kind) => cards(container)
	.find((node) => dateOf(node) === date && node.querySelector('h3').textContent.startsWith(kind));
const box = (node, label) => [...node.querySelectorAll('.clm-ops-attendance-counts label')]
	.find((field) => field.querySelector('.clm-ops-field-label').textContent === label)?.querySelector('input');
const shown = (node) => [...node.querySelectorAll('p')].filter((p) => !p.hidden).map((p) => p.textContent);

/** Both taps on Save attendance. */
async function save(container) {
	buttonNamed(container, 'Save attendance').click();
	buttonNamed(container, 'Confirm save').click();
	await flush();
	await flush();
}

async function mount({ profile = ATTENDANT, scopes = [], answer, extra = {} } = {}) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const requests = [];
	const said = [];
	const ctx = {
		scopes,
		currentProfile: () => profile,
		request: vi.fn(async (method, path, options) => {
			requests.push({ method, path, ...clone(options) });
			return answer ? answer(method, options) : clone(profile === ELDER ? FIXTURE.elderMonth : FIXTURE.attendantMonth);
		}),
		helpers: { showMessage: (text, kind) => said.push({ text, kind }) },
		...extra,
	};
	await renderOpsSection('attendance', container, ctx);
	return { container, requests, said };
}

afterEach(() => {
	vi.useRealTimers();
	document.body.replaceChildren();
});

describe('who gets Attendance', () => {
	const profile = (extra) => ({
		deviceId: 'device-1', mode: 'participant', scopes: ['session:self', 'assignments:self'],
		participant: { participantId: 'participant-1', displayName: 'Thandi Test' }, ...extra,
	});

	it('reads the flags of GET me, and never both an attendant and an elder', () => {
		expect(validateProfile(profile(FIXTURE.attendantProfile), 'device-1')).toMatchObject(FIXTURE.attendantProfile);
		expect(validateProfile(profile({}), 'device-1'))
			.toMatchObject({ canViewAttendance: false, canEditAttendance: false, attendanceEntry: null });
		expect(validateProfile(profile({ ...ELDER, attendanceEntry: FIXTURE.attendantProfile.attendanceEntry }), 'device-1'))
			.toMatchObject({ ...ELDER, attendanceEntry: null });
		for (const days of [true, {}, { from: '2026-11-15', to: '2026-11-02' }, { from: 'x', to: '2026-11-02' }]) {
			expect(validateProfile(profile({ attendanceEntry: days }), 'device-1').attendanceEntry).toBeNull();
		}
		const admin = {
			deviceId: 'device-1', mode: 'admin', scopes: ['schedule:read'], participant: null,
			wpRole: 'clm_service_overseer', wpRoleLabel: 'Service Overseer', isAdministrator: false,
		};
		expect(validateAdminProfile({ ...admin, ...ELDER }, 'device-1')).toMatchObject(ELDER);
		expect(validateAdminProfile({ ...admin, ...FIXTURE.attendantProfile }, 'device-1').attendanceEntry)
			.toEqual(FIXTURE.attendantProfile.attendanceEntry);
	});

	it('shows the section by scope or by those flags', () => {
		expect(opsSectionsForScopes(['attendance:read'])).toEqual(['attendance']);
		expect(opsSectionsForScopes([], ELDER)).toEqual(['attendance']);
		expect(opsSectionsForScopes([], ATTENDANT)).toEqual(['attendance']);
		expect(opsSectionsForScopes([], { canViewAttendance: false, attendanceEntry: null })).toEqual([]);
		expect(opsSectionsForScopes([])).toEqual([]);
	});
});

describe('a hall attendant or sound operator', () => {
	it('sees only the meetings of their days, newest first, without months, reasons or graphs', async () => {
		const { container, requests } = await mount();
		expect(requests).toEqual([{ method: 'GET', path: '/attendance', query: { month: '11', year: '2026' } }]);
		expect(cards(container).map(dateOf))
			.toEqual(['2026-11-15', '2026-11-12', '2026-11-08', '2026-11-05']);
		for (const name of ['Previous', 'Next', 'Graph', 'Record']) expect(buttonNamed(container, name)).toBeUndefined();
		expect(container.querySelector('input[type="checkbox"]')).toBeNull();
		expect(container.textContent).not.toContain('Reason');
		expect(container.textContent).toContain('from the day of the meeting');
	});

	it('opens on their days, whatever month the page behind asks for', async () => {
		const extra = { initialPeriod: { year: 2026, month: 9 } };
		const { requests } = await mount({ extra });
		expect(requests).toEqual([{ method: 'GET', path: '/attendance', query: { month: '11', year: '2026' } }]);
		const elder = await mount({ profile: ELDER, extra });
		expect(elder.requests).toEqual([{ method: 'GET', path: '/attendance', query: { month: '9', year: '2026' } }]);
	});

	it('locks each count somebody else entered on its own, and says why', async () => {
		const { container } = await mount();
		const midweek = card(container, '2026-11-12', 'Midweek');
		expect(box(midweek, 'In person')).toMatchObject({ value: '68', disabled: true });
		expect(box(midweek, 'Online')).toMatchObject({ value: '', disabled: false });
		expect(shown(midweek)).toContain('In person was entered by someone else, so you cannot change it.');
		expect(midweek.querySelector('.clm-ops-card-date').textContent).toBe('Thursday, 12 November 2026');
		expect(shown(midweek)).toContain('Online not entered yet');
		const weekend = card(container, '2026-11-15', 'Weekend');
		expect(box(weekend, 'In person').disabled || box(weekend, 'Online').disabled).toBe(false);
		// Only a total: the whole meeting is closed.
		const total = card(container, '2026-11-08', 'Weekend');
		expect(total.querySelector('input')).toBeNull();
		expect(shown(total)).toEqual(['Sunday, 8 November 2026', 'Total: 96', 'Only an elder, the Secretary or the Coordinator can change this.']);
	});

	it('says that no meeting was held, with no box to fill', async () => {
		const { container } = await mount({
			answer: () => {
				const month = clone(FIXTURE.attendantMonth);
				Object.assign(month.meetings[3], { skipped: true, manualSkip: true, inPersonLocked: true, onlineLocked: true });
				return month;
			},
		});
		const weekend = card(container, '2026-11-15', 'Weekend');
		expect(weekend.querySelector('input')).toBeNull();
		expect(shown(weekend)).toContain('No meeting held.');
	});

	it('sends exactly the contract\'s body, and shows what WordPress has afterwards', async () => {
		const answers = [];
		const { container, requests, said } = await mount({
			answer: (method) => {
				answers.push(method);
				const month = clone(FIXTURE.attendantMonth);
				if (answers.includes('PUT')) {
					Object.assign(month.meetings[2], { attendance: 75, onlineAttendance: 7 });
					Object.assign(month.meetings[3], { attendance: 100, inPersonAttendance: 88, onlineAttendance: 12 });
				}
				return month;
			},
		});
		type(box(card(container, '2026-11-15', 'Weekend'), 'In person'), '88');
		type(box(card(container, '2026-11-15', 'Weekend'), 'Online'), '1a2');
		type(box(card(container, '2026-11-12', 'Midweek'), 'Online'), '7');
		expect(shown(card(container, '2026-11-15', 'Weekend'))).toContain('Total: 100');
		await save(container);
		const put = requests.find((request) => request.method === 'PUT');
		put.body.meetings.sort((a, b) => a.kind.localeCompare(b.kind));
		expect(put).toEqual({ method: 'PUT', path: '/attendance', body: FIXTURE.attendantSave });
		expect(said).toContainEqual({ text: 'Attendance saved.', kind: 'success' });
		expect(shown(card(container, '2026-11-12', 'Midweek'))).toContain('Total: 75');
		expect(container.querySelector('.clm-ops-card--dirty')).toBeNull();
	});

	it('reads both months of days that fall in two, and saves each month on its own', async () => {
		const days = { from: '2026-10-26', to: '2026-11-08' };
		const meeting = (weekStart, date, kind) => ({
			...clone(FIXTURE.attendantMonth.meetings[3]), weekStart, date, kind,
		});
		const months = {
			10: [meeting('2026-10-26', '2026-10-29', 'midweek')],
			11: [meeting('2026-10-26', '2026-11-01', 'weekend'), meeting('2026-11-02', '2026-11-05', 'midweek')],
		};
		let refuse = false;
		const { container, requests } = await mount({
			profile: { attendanceEntry: days },
			answer: (method, options) => {
				const month = Number(options.query?.month ?? options.body.month);
				if (method === 'PUT') {
					if (refuse && month === 11) throw Object.assign(new Error('Someone else changed the attendance.'), { status: 409, code: 'clm_attendance_changed' });
					for (const item of options.body.meetings) {
						Object.assign(months[month].find((row) => row.weekStart === item.weekStart && row.kind === item.kind), {
							attendance: item.attendance, inPersonAttendance: item.inPersonAttendance, onlineAttendance: item.onlineAttendance,
						});
					}
				}
				return { month, year: 2026, meetings: clone(months[month]), graphs: false, split: true, attendanceEntry: days };
			},
		});
		expect(requests.map((request) => request.query.month)).toEqual(['10', '11']);
		expect(cards(container).map(dateOf))
			.toEqual(['2026-11-05', '2026-11-01', '2026-10-29']);
		type(box(card(container, '2026-10-29', 'Midweek'), 'In person'), '60');
		type(box(card(container, '2026-11-01', 'Weekend'), 'In person'), '90');
		refuse = true;
		await save(container);
		expect(requests.filter((request) => request.method === 'PUT').map((request) => request.body.month)).toEqual([10, 11]);
		// October is in: only the refused card still counts as unsaved, with what was typed.
		expect(container.querySelector('.clm-ops-error').textContent).toContain('Someone else changed the attendance.');
		expect([...container.querySelectorAll('.clm-ops-card--dirty')].map(dateOf)).toEqual(['2026-11-01']);
		expect(box(card(container, '2026-11-01', 'Weekend'), 'In person').value).toBe('90');
		expect(shown(card(container, '2026-10-29', 'Midweek'))).toContain('Total: 60');
	});

	it('follows the congregation\'s days when they have moved into another month', async () => {
		const { container, requests } = await mount({
			profile: { attendanceEntry: { from: '2026-10-12', to: '2026-10-25' } },
			answer: (method, options) => (options.query.month === '11'
				? clone(FIXTURE.attendantMonth)
				: { month: 10, year: 2026, meetings: [], attendanceEntry: FIXTURE.attendantProfile.attendanceEntry }),
		});
		expect(requests.map((request) => request.query.month)).toEqual(['10', '11']);
		expect(cards(container)).toHaveLength(4);
	});

	it('says so while there is no meeting to enter yet', async () => {
		const { container } = await mount({ answer: () => ({ ...clone(FIXTURE.attendantMonth), meetings: [] }) });
		expect(container.textContent).toContain('A meeting appears here on the day it is held.');
	});

	it('sends nothing once the access has ended', async () => {
		const profile = { ...ATTENDANT };
		const { container, requests } = await mount({ profile });
		type(box(card(container, '2026-11-15', 'Weekend'), 'In person'), '88');
		profile.attendanceEntry = null;
		await save(container);
		expect(requests).toHaveLength(1);
		expect(container.querySelector('.clm-ops-error').textContent).toContain('no longer allowed');
	});
});

describe('an elder, the Secretary or the Coordinator', () => {
	it('edits every meeting, with a word on the counts still missing', async () => {
		const { container } = await mount({ profile: ELDER });
		expect(buttonNamed(container, 'Graph')).toBeDefined();
		expect(shown(card(container, '2026-11-12', 'Midweek'))).toContain('Online not entered yet');
		// A meeting with nothing entered yet, or with a total only, is not nagged about.
		expect(container.textContent.match(/not entered yet/g)).toHaveLength(1);
		expect(container.textContent).not.toContain('entered by someone else');
		type(box(card(container, '2026-11-12', 'Midweek'), 'Online'), '0');
		expect(container.textContent).not.toContain('Online not entered yet');
		type(box(card(container, '2026-11-15', 'Weekend'), 'Online'), '12');
		expect(shown(card(container, '2026-11-15', 'Weekend'))).toContain('In person not entered yet');
	});

	it('never asks for a count online where nobody is counted online', async () => {
		const { container } = await mount({
			profile: ELDER,
			answer: () => {
				const month = clone(FIXTURE.elderMonth);
				for (const meeting of month.meetings) meeting.onlineExpected = false;
				return month;
			},
		});
		expect(container.textContent).not.toContain('not entered yet');
		// An Online 0 on its own makes a total of 0, so In person is asked for there too.
		const weekend = card(container, '2026-11-15', 'Weekend');
		type(box(weekend, 'Online'), '0');
		expect(shown(weekend)).toContain('In person not entered yet');
		type(box(weekend, 'In person'), '88');
		expect(container.textContent).not.toContain('not entered yet');
	});

	it('replaces an old total by the counts, and gets it back when they are erased', async () => {
		const { container, requests } = await mount({ profile: ELDER });
		const weekend = card(container, '2026-11-08', 'Weekend');
		expect(shown(weekend)).toContain('Total: 96. It was entered as one number. Counts entered here replace it.');
		type(box(weekend, 'In person'), '8');
		expect(shown(weekend)).toContain('Total: 8');
		type(box(weekend, 'In person'), '');
		expect(container.querySelector('.clm-ops-card--dirty')).toBeNull();
		type(box(weekend, 'In person'), '84');
		type(box(weekend, 'Online'), '14');
		const midweek = card(container, '2026-11-26', 'Midweek');
		midweek.querySelector('input[type="checkbox"]').click();
		type([...midweek.querySelectorAll('input[type="text"]')].at(-1), 'Power failure');
		await save(container);
		expect(requests.find((request) => request.method === 'PUT').body).toEqual(FIXTURE.elderSave);
	});

	it('gives the counts back when "No meeting held" is ticked by mistake', async () => {
		const { container } = await mount({ profile: ELDER });
		const midweek = card(container, '2026-11-05', 'Midweek');
		const skip = midweek.querySelector('input[type="checkbox"]');
		skip.click();
		expect(box(midweek, 'In person')).toMatchObject({ value: '', disabled: true });
		expect(midweek.classList.contains('clm-ops-card--dirty')).toBe(true);
		skip.click();
		expect(box(midweek, 'In person')).toMatchObject({ value: '71', disabled: false });
		expect(box(midweek, 'Online').value).toBe('9');
		expect(midweek.classList.contains('clm-ops-card--dirty')).toBe(false);
	});

	it('clears a meeting when both counts are erased', async () => {
		const { container, requests } = await mount({ profile: ELDER });
		const midweek = card(container, '2026-11-05', 'Midweek');
		type(box(midweek, 'In person'), '');
		type(box(midweek, 'Online'), '');
		await save(container);
		expect(requests.find((request) => request.method === 'PUT').body.meetings).toEqual([{
			kind: 'midweek', weekStart: '2026-11-02', attendance: null, inPersonAttendance: null, onlineAttendance: null,
			skipped: false, skipReason: null,
			expected: { attendance: 80, inPersonAttendance: 71, onlineAttendance: 9, skipped: false, skipReason: null },
		}]);
	});

	it('keeps a count typed for another meeting while a save is on its way', async () => {
		let answerSave;
		const { container, requests, said } = await mount({
			profile: ELDER,
			answer: (method) => (method === 'PUT'
				? new Promise((done) => { answerSave = () => done({ meetings: [] }); })
				: clone(FIXTURE.elderMonth)),
		});
		const first = card(container, '2026-11-05', 'Midweek');
		const second = card(container, '2026-11-12', 'Midweek');
		type(box(first, 'In person'), '75');
		await save(container);
		expect(requests.filter(({ method }) => method === 'PUT')).toHaveLength(1);
		type(box(second, 'In person'), '95');
		answerSave();
		await vi.waitFor(() => expect(said.map(({ text }) => text)).toContain('Attendance saved.'));
		await flush();
		expect(container.contains(second)).toBe(true);
		expect(box(second, 'In person').value).toBe('95');

		// It is saved with the next Save, and the first meeting is not sent again.
		await save(container);
		const puts = requests.filter(({ method }) => method === 'PUT');
		expect(puts).toHaveLength(2);
		expect(puts[1].body.meetings.map((meeting) => meeting.inPersonAttendance)).toEqual([95]);
	});

	it('refuses two counts that are too high together', async () => {
		const { container, requests } = await mount({ profile: ELDER });
		const midweek = card(container, '2026-11-12', 'Midweek');
		type(box(midweek, 'In person'), '9000');
		type(box(midweek, 'Online'), '1000');
		await save(container);
		expect(requests).toHaveLength(1);
		expect(container.querySelector('.clm-ops-error').textContent).toContain('cannot be more than 9999');
	});

	it('only reads with a view that may not edit', async () => {
		const { container } = await mount({ profile: { canViewAttendance: true, canEditAttendance: false }, answer: () => clone(FIXTURE.elderMonth) });
		expect([...container.querySelectorAll('.clm-ops-card input')].every((input) => input.disabled)).toBe(true);
		expect(buttonNamed(container, 'Save attendance')).toBeUndefined();
	});
});
