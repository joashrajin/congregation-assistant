// @vitest-environment jsdom
// iPhone/iPad web app: a person's own Pioneer hours and application for auxiliary pioneer
// service (since plugin 0.1.240), as both shells draw them through ./admin-ops, checked
// against the shared contracts, and the Auxiliary pioneer tick an approved month starts with.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
	AUXILIARY_PIONEER_WORDING,
	PIONEER_CREDIT_KINDS,
	PIONEER_HOURS_AUXILIARY_WORDING,
	PIONEER_HOURS_MAX_MINUTES,
	PIONEER_HOURS_NOTE_MAX,
	PIONEER_HOURS_WORDING,
	auxiliaryReasonText,
	auxiliaryStatusLabel,
	auxiliaryWithdrawNames,
	buildAuxiliaryPioneerApplication,
	buildPioneerHoursEntry,
	formatMinutes,
	formatMinutesShort,
	opsSectionsForScopes,
	parseAuxiliaryPioneerForm,
	parsePioneerHours,
	parsePioneerHoursChange,
	pioneerCalendarStart,
	pioneerCalendarWeeks,
	pioneerCreditKindLabel,
	pioneerCreditLimitCheck,
	pioneerCreditSummary,
	pioneerDayCreditLimit,
	pioneerDayLabel,
	pioneerDefaultCreditKind,
	pioneerEntryRange,
	pioneerHoursQuery,
	pioneerHoursWithChange,
	pioneerKnownCreditKind,
	pioneerMonthShown,
	pioneerMonthTotalsText,
	pioneerProgressText,
	pioneerRemainingText,
	pioneerRemoveNames,
	pioneerServiceYearLabel,
	renderOpsSection,
	reportUnchanged,
} from '../assets/admin-web-ops.mjs';
import { mountAccessibleModal } from '../assets/participant-web-core-v1.mjs';

const fixture = (name) => JSON.parse(readFileSync(resolve(process.cwd(), `contracts/fixtures/${name}`), 'utf8'));
const hours = fixture('mobile-pioneer-hours-v1.json');
const auxiliary = fixture('mobile-auxiliary-pioneer-v1.json');
const opsSource = readFileSync(resolve(process.cwd(), 'wordpress-plugin/clm-overseer-suite/assets/admin-web-ops.mjs'), 'utf8');

const clone = (value) => structuredClone(value);
const refusal = (entry) => Object.assign(new Error(entry.body.message), { status: entry.status, code: entry.body.code });
const buttonNamed = (root, name) => [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === name);
const dialog = () => document.querySelector('.clm-ops-dialog');
// The section opens on the Calendar; Table and Credit are the other two views.
const showView = (container, name) => buttonNamed(container, name).click();
const calendarDay = (container, date) => container.querySelector(`[data-clm-pioneer-day="${date}"]`);
const type = (input, value) => {
	input.value = value;
	input.dispatchEvent(new Event('input', { bubbles: true }));
};
const tick = (checkbox) => {
	checkbox.checked = !checkbox.checked;
	checkbox.dispatchEvent(new Event('change', { bubbles: true }));
};

/** Mount one of the two sections with requests answered by [answer]; the calls are kept. */
async function mount(name, answer, extra = {}) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const calls = [];
	const said = [];
	const ctx = {
		scopes: [],
		profile: null,
		request: vi.fn(async (method, path, options) => {
			calls.push({ method, path, options });
			return answer({ method, path, options });
		}),
		helpers: { showMessage: (text, kind) => said.push({ text, kind }) },
		...extra,
	};
	await renderOpsSection(name, container, ctx);
	return { container, ctx, calls, said };
}

afterEach(() => {
	vi.restoreAllMocks();
	document.body.replaceChildren();
});

describe('pioneer hours contract', () => {
	it('adds no device scope and no section a scope turns on', () => {
		expect(hours.scope).toBe('assignments:self');
		expect(auxiliary.scopes).toEqual({ publisher: 'assignments:self', approver: 'schedule:read' });
		const everyScope = [
			'schedule:read', 'assignments:self', 'field-service:read', 'field-service:write', 'participants:read',
			'participants:write', 'emergency:read', 'attendance:read', 'attendance:write', 'public-talks:candidates',
		];
		expect(opsSectionsForScopes(everyScope)).toEqual(['field-service', 'directory', 'emergency', 'attendance', 'talk-details']);
		expect(opsSource).not.toMatch(/['"](?:pioneer-hours|auxiliary-pioneer|pioneer|auxiliary):[a-z]+['"]/);
	});

	it('mirrors the server limits and goals', () => {
		expect(PIONEER_HOURS_MAX_MINUTES).toBe(hours.limits.maxMinutes);
		expect(PIONEER_HOURS_NOTE_MAX).toBe(hours.limits.noteMaxLength);
		expect(parsePioneerHours(hours.overview).yearGoalHours).toBe(hours.limits.yearGoalHours);
		expect(parsePioneerHours(hours.overview).monthGoalHours).toBe(hours.limits.monthGoalHours);
		expect(parsePioneerHours(hours.overview).monthCreditLimitHours).toBe(hours.limits.monthCreditLimitHours);
		expect(parsePioneerHours(hours.overviewPreviousYear).monthCreditLimitHours).toBe(hours.limits.monthCreditLimitHours);
	});

	it('reads the service year, the previous one and the answer for someone who is not a regular pioneer', () => {
		const year = parsePioneerHours(hours.overview);
		expect(year.eligible).toBe(true);
		expect(year.serviceYear).toBe(2027);
		expect(year.serviceYears).toEqual([2027, 2026]);
		expect(year.today).toBe(hours.today);
		expect(year.months).toHaveLength(12);
		expect(year.months.map((month) => month.month)).toEqual([9, 10, 11, 12, 1, 2, 3, 4, 5, 6, 7, 8]);
		expect(year.months[0]).toEqual(hours.overview.months[0]);
		expect(year.totalMinutes).toBe(hours.overview.totalMinutes);
		expect(year.totalCreditMinutes).toBe(hours.overview.totalCreditMinutes);
		expect(parsePioneerHours(hours.overviewPreviousYear).serviceYear).toBe(2026);
		expect(parsePioneerHours(hours.notEligible)).toEqual({ eligible: false });
	});

	it('reads the answers to saving and removing a day', () => {
		const saved = parsePioneerHoursChange(hours.saveResponse);
		expect(saved.serviceYear).toBe(2027);
		expect(saved.month).toEqual(hours.saveResponse.month);
		expect(saved.totalMinutes).toBe(hours.saveResponse.totalMinutes);
		expect(parsePioneerHoursChange(hours.deleteResponse).month.entries).toHaveLength(1);
		// Every answer carries the congregation's date, in the contract's place.
		expect(Object.keys(hours.saveResponse)).toEqual(['contractVersion', 'serviceYear', 'today', 'month', 'totalMinutes', 'totalCreditMinutes']);
		expect(Object.keys(hours.deleteResponse)).toEqual(Object.keys(hours.saveResponse));
		expect(saved.today).toBe(hours.today);
		expect(parsePioneerHoursChange(hours.deleteResponse).today).toBe(hours.today);
	});

	it('takes today from the answer to a write, never from what the page held', () => {
		const year = parsePioneerHours(hours.overview);
		const nextDay = parsePioneerHoursChange({ ...clone(hours.saveResponse), today: '2026-12-14' });
		const after = pioneerHoursWithChange(year, nextDay);
		expect(year.today).toBe('2026-12-13');
		expect(after.today).toBe('2026-12-14');
		expect(after.totalMinutes).toBe(hours.saveResponse.totalMinutes);
		expect(after.months.find((month) => month.month === 12)).toEqual(hours.saveResponse.month);
		// An answer without it is not the contract: the section then reads the year again.
		const without = clone(hours.saveResponse);
		delete without.today;
		expect(() => parsePioneerHoursChange(without)).toThrow();
		expect(() => parsePioneerHoursChange({ ...clone(hours.saveResponse), today: '2026-02-30' })).toThrow();
	});

	it('refuses an answer that is not the contract', () => {
		const broken = (change) => {
			const raw = clone(hours.overview);
			change(raw);
			return () => parsePioneerHours(raw);
		};
		expect(broken((raw) => { raw.contractVersion = 2; })).toThrow();
		expect(broken((raw) => { raw.months.pop(); })).toThrow();
		expect(broken((raw) => { raw.months[0].month = 10; })).toThrow();
		expect(broken((raw) => { raw.months[0].entries[0].minutes = 1441; })).toThrow();
		expect(broken((raw) => { raw.months[0].entries[0].date = '2026-10-05'; })).toThrow();
		expect(broken((raw) => { raw.months[0].entries[0].note = null; })).toThrow();
		expect(broken((raw) => { raw.today = '2026-02-30'; })).toThrow();
		expect(broken((raw) => { delete raw.eligible; })).toThrow();
		expect(() => parsePioneerHoursChange({ ...hours.saveResponse, month: null })).toThrow();
	});

	it('shows minutes as hours and minutes', () => {
		expect(formatMinutes(750)).toBe('12 h 30 min');
		expect(formatMinutes(720)).toBe('12 h');
		expect(formatMinutes(45)).toBe('45 min');
		expect(formatMinutes(0)).toBe('0 h');
		expect(pioneerProgressText(1290, 600)).toBe('21 h 30 min of 600 hours');
		expect(pioneerRemainingText(1290, 600)).toBe('578 h 30 min to go');
		expect(pioneerRemainingText(36000, 600)).toBe('Goal reached');
		expect(pioneerServiceYearLabel(2027)).toBe('September 2026 to August 2027');
	});

	it('builds exactly the body the server takes for a day', () => {
		const built = buildPioneerHoursEntry({
			date: hours.saveRequest.date,
			hours: '2',
			minutes: '30',
			creditHours: '',
			creditMinutes: '',
			note: '  Cart   witnessing ',
		}, hours.today, 2027);
		expect(built).toEqual({ date: hours.saveRequest.date, body: hours.saveRequest.body });
		expect(Object.keys(built.body)).toEqual(hours.routes.save.bodyKeys);
	});

	it('says in plain words what is wrong with a day before it is sent', () => {
		const draft = (changes) => buildPioneerHoursEntry({
			date: '2026-12-10', hours: '1', minutes: '', creditHours: '', creditMinutes: '', note: '', ...changes,
		}, hours.today, 2027);
		expect(draft({ date: '' }).error).toBe('Choose the day.');
		expect(draft({ date: '2026-12-14' }).error).toBe(hours.refusals.futureDate.body.message);
		expect(draft({ date: '2026-08-31' }).error).toBe('Choose a day in the service year shown.');
		expect(draft({ hours: '', minutes: '' }).error).toBe(hours.refusals.empty.body.message);
		expect(draft({ hours: '25' }).error).toMatch(/^Enter the time as hours from 0 to 24/);
		expect(draft({ hours: '24', minutes: '1' }).error).toMatch(/at most 24 hours/);
		expect(draft({ minutes: '60' }).error).toMatch(/^Enter the time/);
		expect(draft({ creditMinutes: '75' }).error).toMatch(/^Enter the credit/);
		expect(draft({ hours: '1.5' }).error).toMatch(/^Enter the time/);
		expect(draft({ note: 'x'.repeat(191) }).error).toBe(hours.refusals.noteTooLong.body.message);
		expect(draft({ note: '😀'.repeat(190) }).error).toBeUndefined();
		expect(draft({ hours: '', creditHours: '3', creditKind: 'ldc' }).body)
			.toEqual({ minutes: 0, creditMinutes: 180, creditKind: 'ldc', note: '' });
		expect(draft({ hours: '24' }).body.minutes).toBe(1440);
	});

	it('offers only the days of the year shown, up to today', () => {
		expect(pioneerEntryRange(2027, '2026-12-13')).toEqual({ first: '2026-09-01', last: '2026-12-13' });
		expect(pioneerEntryRange(2026, '2026-12-13')).toEqual({ first: '2025-09-01', last: '2026-08-31' });
	});
});

describe('Pioneer hours section', () => {
	it('shows the year, the progress and the month table, and opens on today\'s month', async () => {
		const { container, calls } = await mount('pioneer-hours', () => clone(hours.overview));
		showView(container, 'Table');
		expect(calls).toEqual([{ method: 'GET', path: '/pioneer-hours', options: { query: {} } }]);
		expect(container.querySelector('.clm-ops-heading').textContent).toBe('Pioneer hours');
		expect(container.textContent).toContain('Only you can see them.');
		expect(container.textContent).toContain('September 2026 to August 2027');
		// 1050 + 240 minutes of hours and credit count together.
		const counted = hours.overview.totalMinutes + hours.overview.totalCreditMinutes;
		expect(container.querySelector('[data-clm-pioneer-year]').textContent).toBe(`${formatMinutes(counted)} of 600 hours`);
		expect(container.textContent).toContain(pioneerRemainingText(counted, 600));
		expect(container.querySelector('[data-clm-pioneer-month]').textContent).toBe('This month: 5 h of 50 hours');
		const rows = [...container.querySelectorAll('.clm-pioneer-table tbody tr')];
		expect(rows).toHaveLength(12);
		expect(rows[0].textContent).toBe('September 20267 h1 h');
		expect(rows[4].textContent).toBe('January 2027——');
		// A month that has not started cannot be opened.
		expect(rows[3].querySelector('button')).not.toBeNull();
		expect(rows[4].querySelector('button')).toBeNull();
		expect(container.querySelector('.clm-pioneer-table tfoot').textContent).toBe(
			`Total${formatMinutes(hours.overview.totalMinutes)}${formatMinutes(hours.overview.totalCreditMinutes)}`
		);
		const days = [...container.querySelectorAll('[data-clm-pioneer-entry]')];
		expect(days.map((day) => day.getAttribute('data-clm-pioneer-entry'))).toEqual(['2026-12-02', '2026-12-05']);
		expect(days[1].textContent).toContain('Credit 3 h');
		expect(days[1].textContent).toContain('Kingdom Hall maintenance');
	});

	it('shows another month\'s days when its row is tapped', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		showView(container, 'Table');
		container.querySelector('[data-clm-pioneer-month-open="2026-9"]').click();
		const days = [...container.querySelectorAll('[data-clm-pioneer-entry]')];
		expect(days.map((day) => day.getAttribute('data-clm-pioneer-entry'))).toEqual(['2026-09-05', '2026-09-19']);
		expect(days[1].textContent).toContain('3 h · Credit 1 h');
		expect(container.querySelector('[data-clm-pioneer-month-open="2026-9"]').getAttribute('aria-expanded')).toBe('true');
		expect(container.querySelector('[data-clm-pioneer-month-open="2026-12"]').getAttribute('aria-expanded')).toBe('false');
		expect(buttonNamed(container, 'Add hours in September')).toBeDefined();
	});

	it('asks for the other service year as a string, as the server signs it', async () => {
		const { container, calls } = await mount('pioneer-hours', ({ options }) => clone(
			options.query.serviceYear === '2026' ? hours.overviewPreviousYear : hours.overview
		));
		showView(container, 'Table');
		buttonNamed(container, 'Last service year').click();
		await vi.waitFor(() => expect(container.textContent).toContain('September 2025 to August 2026'));
		// The view chosen stays when the other year is shown.
		expect(container.querySelector('.clm-pioneer-table')).not.toBeNull();
		expect(calls[1]).toEqual({ method: 'GET', path: '/pioneer-hours', options: { query: { serviceYear: '2026' } } });
		// No month of last year is today's: none is open, and no "This month" line shows.
		expect(container.querySelector('[data-clm-pioneer-month]')).toBeNull();
		expect(container.querySelector('[data-clm-pioneer-entry]')).toBeNull();
	});

	it('saves a day with exactly the contract\'s body and shows the changed month and totals', async () => {
		const { container, calls, said } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveResponse : hours.overview
		));
		showView(container, 'Table');
		container.querySelector('[data-clm-pioneer-add="top"]').click();
		const form = dialog();
		expect(form.querySelector('.clm-ops-dialog-title').textContent).toBe('Add hours');
		const date = form.querySelector('input[type="date"]');
		expect(date.value).toBe(hours.today);
		expect(date.max).toBe(hours.today);
		expect(date.min).toBe('2026-09-01');
		const [hoursBox, minutesBox, , , note] = form.querySelectorAll('input[type="text"]');
		type(hoursBox, '2');
		type(minutesBox, '30');
		type(note, 'Cart witnessing');
		buttonNamed(form, 'Save').click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(calls[1]).toEqual({
			method: 'PUT',
			path: `/pioneer-hours/${hours.saveRequest.date}`,
			options: { body: hours.saveRequest.body },
		});
		expect(said.at(-1)).toEqual({ text: 'Hours saved for 13 December 2026.', kind: 'success' });
		expect(container.querySelectorAll('[data-clm-pioneer-entry]')).toHaveLength(3);
		const counted = hours.saveResponse.totalMinutes + hours.saveResponse.totalCreditMinutes;
		expect(container.querySelector('[data-clm-pioneer-year]').textContent).toBe(`${formatMinutes(counted)} of 600 hours`);
	});

	it('offers the new day once a write\'s answer says the congregation\'s date moved on', async () => {
		// Left open overnight: the first save is answered on the 14th.
		const { container, calls } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? { ...hours.saveResponse, today: '2026-12-14' } : hours.overview
		));
		container.querySelector('[data-clm-pioneer-add="top"]').click();
		expect(dialog().querySelector('input[type="date"]').max).toBe('2026-12-13');
		type(dialog().querySelectorAll('input[type="text"]')[0], '2');
		buttonNamed(dialog(), 'Save').click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		container.querySelector('[data-clm-pioneer-add="top"]').click();
		const date = dialog().querySelector('input[type="date"]');
		expect(date.max).toBe('2026-12-14');
		expect(date.value).toBe('2026-12-14');
		// The new day is not refused before it is sent.
		type(dialog().querySelectorAll('input[type="text"]')[0], '1');
		buttonNamed(dialog(), 'Save').click();
		await vi.waitFor(() => expect(calls.filter((call) => call.method === 'PUT')).toHaveLength(2));
		expect(calls.at(-1).path).toBe('/pioneer-hours/2026-12-14');
	});

	describe('when the page comes back in front', () => {
		const comeBack = (state = 'visible') => {
			vi.spyOn(document, 'visibilityState', 'get').mockReturnValue(state);
			document.dispatchEvent(new Event('visibilitychange'));
		};
		const reads = (calls) => calls.filter((call) => call.method === 'GET');

		it('reads the year again without clearing it, and offers the new day', async () => {
			let today = hours.today;
			const { container, calls } = await mount('pioneer-hours', () => ({ ...clone(hours.overview), today }));
			showView(container, 'Table');
			expect(reads(calls)).toHaveLength(1);
			// Hidden: nothing is asked.
			comeBack('hidden');
			expect(reads(calls)).toHaveLength(1);

			// The form was left open in the evening; the page comes back the next morning.
			container.querySelector('[data-clm-pioneer-add="top"]').click();
			const date = dialog().querySelector('input[type="date"]');
			expect(date.max).toBe('2026-12-13');
			today = '2026-12-14';
			comeBack();
			// The table stays while WordPress is asked.
			expect(container.querySelector('.clm-pioneer-table')).not.toBeNull();
			await vi.waitFor(() => expect(date.max).toBe('2026-12-14'));
			expect(reads(calls)).toHaveLength(2);
			expect(reads(calls)[1].options).toEqual({ query: {} });
			expect(dialog()).not.toBeNull();

			// Today can be saved from the form that was open: it is not refused before it is sent.
			date.value = '2026-12-14';
			type(dialog().querySelectorAll('input[type="text"]')[0], '3');
			buttonNamed(dialog(), 'Save').click();
			await vi.waitFor(() => expect(calls.some((call) => call.method === 'PUT' && call.path === '/pioneer-hours/2026-12-14')).toBe(true));
		});

		it('reads it on a page shown again from the browser\'s memory too, and the year that was shown', async () => {
			const { container, calls } = await mount('pioneer-hours', ({ options }) => clone(
				options.query.serviceYear === '2026' ? hours.overviewPreviousYear : hours.overview
			));
			window.dispatchEvent(new Event('pageshow'));
			await vi.waitFor(() => expect(reads(calls)).toHaveLength(2));
			expect(reads(calls)[1].options).toEqual({ query: {} });
			buttonNamed(container, 'Last service year').click();
			await vi.waitFor(() => expect(container.textContent).toContain('September 2025 to August 2026'));
			window.dispatchEvent(new Event('pageshow'));
			await vi.waitFor(() => expect(reads(calls)).toHaveLength(4));
			expect(reads(calls)[3].options).toEqual({ query: { serviceYear: '2026' } });
			expect(container.textContent).toContain('September 2025 to August 2026');
		});

		it('keeps what is shown when WordPress cannot be reached, and says the person is no longer a pioneer when it says so', async () => {
			let answer = () => clone(hours.overview);
			const { container, calls, ctx } = await mount('pioneer-hours', () => answer(), { onNotEligible: vi.fn() });
			showView(container, 'Table');
			answer = () => { throw new Error('Failed to fetch'); };
			comeBack();
			await vi.waitFor(() => expect(reads(calls)).toHaveLength(2));
			await Promise.resolve();
			expect(container.querySelector('.clm-pioneer-table')).not.toBeNull();
			expect(container.querySelector('.clm-ops-error').hidden).toBe(true);
			answer = () => clone(hours.notEligible);
			comeBack();
			await vi.waitFor(() => expect(container.textContent).toContain(hours.refusals.notEligible.body.message));
			expect(ctx.onNotEligible).toHaveBeenCalledTimes(1);
		});

		it('asks nothing once the section was left', async () => {
			let current = true;
			const { calls } = await mount('pioneer-hours', () => clone(hours.overview), { isCurrent: () => current });
			current = false;
			comeBack();
			comeBack();
			window.dispatchEvent(new Event('pageshow'));
			await Promise.resolve();
			expect(reads(calls)).toHaveLength(1);
			// And not when it is shown again by something else: its listeners are gone.
			current = true;
			comeBack();
			expect(reads(calls)).toHaveLength(1);
		});

		it('drops a re-read that a save overtook', async () => {
			let releaseRead;
			let gets = 0;
			const { container, calls } = await mount('pioneer-hours', ({ method }) => {
				if (method === 'PUT') return clone(hours.saveResponse);
				gets += 1;
				if (gets === 1) return clone(hours.overview);
				return new Promise((resolve) => { releaseRead = () => resolve(clone(hours.overview)); });
			});
			showView(container, 'Table');
			comeBack();
			await vi.waitFor(() => expect(reads(calls)).toHaveLength(2));
			container.querySelector('[data-clm-pioneer-add="top"]').click();
			type(dialog().querySelectorAll('input[type="text"]')[0], '2');
			type(dialog().querySelectorAll('input[type="text"]')[1], '30');
			type(dialog().querySelectorAll('input[type="text"]')[4], 'Cart witnessing');
			buttonNamed(dialog(), 'Save').click();
			await vi.waitFor(() => expect(container.querySelectorAll('[data-clm-pioneer-entry]')).toHaveLength(3));
			// The older answer, from before the save, does not take the new day away again.
			releaseRead();
			await new Promise((resolve) => setTimeout(resolve, 0));
			expect(container.querySelectorAll('[data-clm-pioneer-entry]')).toHaveLength(3);
		});
	});

	it('says in the form what is wrong and sends nothing', async () => {
		const { container, calls } = await mount('pioneer-hours', () => clone(hours.overview));
		showView(container, 'Table');
		container.querySelector('[data-clm-pioneer-add="2026-12"]').click();
		buttonNamed(dialog(), 'Save').click();
		expect(dialog().querySelector('.clm-ops-error').textContent).toBe(hours.refusals.empty.body.message);
		expect(calls).toHaveLength(1);
	});

	it('warns that a day already entered is replaced, and keeps the form open with the server\'s words when it refuses', async () => {
		const { container } = await mount('pioneer-hours', ({ method }) => {
			if (method === 'PUT') throw refusal(hours.refusals.invalidMinutes);
			return clone(hours.overview);
		});
		showView(container, 'Table');
		container.querySelector('[data-clm-pioneer-add="2026-12"]').click();
		const form = dialog();
		const date = form.querySelector('input[type="date"]');
		const warning = [...form.querySelectorAll('p')].find((p) => p.textContent.includes('already has hours'));
		expect(warning.hidden).toBe(true);
		date.value = '2026-12-05';
		date.dispatchEvent(new Event('change', { bubbles: true }));
		expect(warning.hidden).toBe(false);
		type(form.querySelector('input[type="text"]'), '1');
		buttonNamed(form, 'Save').click();
		await vi.waitFor(() => expect(form.querySelector('.clm-ops-error').hidden).toBe(false));
		expect(form.querySelector('.clm-ops-error').textContent).toBe(hours.refusals.invalidMinutes.body.message);
		expect(dialog()).not.toBeNull();
		expect(buttonNamed(form, 'Save').disabled).toBe(false);
	});

	// What the Add form shows: hours, minutes, credit hours, credit minutes, note, and the
	// assignment chosen (null while the choice is hidden, as with no credit time).
	const shownInForm = (form) => {
		const boxes = [...form.querySelectorAll('input[type="text"]')].map((box) => box.value);
		const kinds = form.querySelector('.clm-pioneer-kinds');
		const chosen = [...kinds.querySelectorAll('input[type="radio"]')].find((radio) => radio.checked);
		return [...boxes, kinds.hidden ? null : (chosen ? chosen.value : '')];
	};
	const replacesNote = (form) => [...form.querySelectorAll('p')].find((p) => p.textContent === 'This day already has hours. Saving replaces them.');
	const pickDay = (form, day) => {
		const date = form.querySelector('input[type="date"]');
		date.value = day;
		date.dispatchEvent(new Event('change', { bubbles: true }));
	};

	it('opens Add hours on a day that already has hours with those hours, so saving does not drop them', async () => {
		// Today is 5 December here, a day with 3 hours of LDC credit and a note.
		const { container, calls } = await mount('pioneer-hours', ({ method }) => (
			method === 'PUT' ? clone(hours.saveResponse) : { ...clone(hours.overview), today: '2026-12-05' }
		));
		showView(container, 'Table');
		container.querySelector('[data-clm-pioneer-add="top"]').click();
		const form = dialog();
		expect(form.querySelector('.clm-ops-dialog-title').textContent).toBe('Add hours');
		expect(form.querySelector('input[type="date"]').value).toBe('2026-12-05');
		expect(form.querySelector('input[type="date"]').disabled).toBe(false);
		expect(replacesNote(form).hidden).toBe(false);
		expect(shownInForm(form)).toEqual(['', '', '3', '', 'Kingdom Hall maintenance', 'ldc']);
		// An hour in the ministry is added to the day: the credit, its assignment and the note stay.
		type(form.querySelector('input[type="text"]'), '1');
		buttonNamed(form, 'Save').click();
		await vi.waitFor(() => expect(calls).toHaveLength(2));
		expect(calls[1]).toEqual({
			method: 'PUT',
			path: '/pioneer-hours/2026-12-05',
			options: { body: { minutes: 60, creditMinutes: 180, creditKind: 'ldc', note: 'Kingdom Hall maintenance' } },
		});
	});

	it('shows a day\'s saved hours when it is picked in Add hours, and starts a day with none empty', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		showView(container, 'Table');
		container.querySelector('[data-clm-pioneer-add="2026-12"]').click();
		const form = dialog();
		// Today has no hours: every box is empty and nothing is replaced.
		expect(form.querySelector('input[type="date"]').value).toBe(hours.today);
		expect(shownInForm(form)).toEqual(['', '', '', '', '', null]);
		expect(replacesNote(form).hidden).toBe(true);

		pickDay(form, '2026-12-05');
		expect(shownInForm(form)).toEqual(['', '', '3', '', 'Kingdom Hall maintenance', 'ldc']);
		expect(replacesNote(form).hidden).toBe(false);
		expect(form.querySelector('[data-clm-pioneer-credit-month]').hidden).toBe(false);
		// From one saved day to another: the second day's own, none of the first's.
		pickDay(form, '2026-12-02');
		expect(shownInForm(form)).toEqual(['2', '', '', '', '', null]);
		expect(replacesNote(form).hidden).toBe(false);
		// On to a day with none: what the boxes still showed was the other day's, so it goes.
		pickDay(form, '2026-12-10');
		expect(shownInForm(form)).toEqual(['', '', '', '', '', null]);
		expect(replacesNote(form).hidden).toBe(true);
		expect(buttonNamed(form, 'Save').disabled).toBe(false);

		// What was typed for a day with none stays when another such day is picked…
		const [hoursBox, , , , note] = form.querySelectorAll('input[type="text"]');
		type(hoursBox, '4');
		type(note, 'Cart witnessing');
		pickDay(form, '2026-12-11');
		expect(shownInForm(form)).toEqual(['4', '', '', '', 'Cart witnessing', null]);
		expect(replacesNote(form).hidden).toBe(true);
		// …and a saved day's hours changed in the form stay too when a day with none is picked.
		pickDay(form, '2026-12-05');
		type(form.querySelectorAll('input[type="text"]')[3], '30');
		pickDay(form, '2026-12-12');
		expect(shownInForm(form)).toEqual(['', '', '3', '30', 'Kingdom Hall maintenance', 'ldc']);
		expect(replacesNote(form).hidden).toBe(true);
	});

	it('changes a day without moving it, starting from what is saved', async () => {
		const { container, calls } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveResponse : hours.overview
		));
		showView(container, 'Table');
		const day = container.querySelector('[data-clm-pioneer-entry="2026-12-05"]');
		buttonNamed(day, 'Change').click();
		const form = dialog();
		expect(form.querySelector('.clm-ops-dialog-title').textContent).toBe('Change hours');
		expect(form.querySelector('input[type="date"]').disabled).toBe(true);
		const [hoursBox, minutesBox, creditHours, creditMinutes, note] = form.querySelectorAll('input[type="text"]');
		expect([hoursBox.value, minutesBox.value, creditHours.value, creditMinutes.value, note.value])
			.toEqual(['', '', '3', '', 'Kingdom Hall maintenance']);
		type(creditMinutes, '15');
		buttonNamed(form, 'Save').click();
		await vi.waitFor(() => expect(calls).toHaveLength(2));
		expect(calls[1]).toEqual({
			method: 'PUT',
			path: '/pioneer-hours/2026-12-05',
			options: { body: { minutes: 0, creditMinutes: 195, creditKind: 'ldc', note: 'Kingdom Hall maintenance' } },
		});
	});

	it('removes a day only on the second tap', async () => {
		const { container, calls, said } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'DELETE' ? hours.deleteResponse : hours.overview
		));
		showView(container, 'Table');
		const remove = buttonNamed(container.querySelector(`[data-clm-pioneer-entry="${hours.deleteRequest.date}"]`), 'Remove');
		remove.click();
		expect(remove.textContent).toBe('Confirm remove');
		expect(calls).toHaveLength(1);
		remove.click();
		await vi.waitFor(() => expect(container.querySelectorAll('[data-clm-pioneer-entry]')).toHaveLength(1));
		expect(calls[1]).toEqual({ method: 'DELETE', path: `/pioneer-hours/${hours.deleteRequest.date}`, options: {} });
		expect(said.at(-1).text).toBe('Hours removed for 2 December 2026.');
	});

	it('tells the shell when the person is not a regular pioneer, on a read and on a write', async () => {
		const onNotEligible = vi.fn();
		const first = await mount('pioneer-hours', () => clone(hours.notEligible), { onNotEligible });
		expect(first.container.textContent).toContain(hours.refusals.notEligible.body.message);
		expect(first.container.querySelector('table')).toBeNull();
		expect(onNotEligible).toHaveBeenCalledTimes(1);

		const second = await mount('pioneer-hours', ({ method }) => {
			if (method === 'DELETE') throw refusal(hours.refusals.notEligible);
			return clone(hours.overview);
		}, { onNotEligible });
		showView(second.container, 'Table');
		const remove = buttonNamed(second.container.querySelector('[data-clm-pioneer-entry="2026-12-02"]'), 'Remove');
		remove.click();
		remove.click();
		await vi.waitFor(() => expect(onNotEligible).toHaveBeenCalledTimes(2));
		expect(second.container.querySelector('table')).toBeNull();
		expect(second.container.textContent).toContain(hours.refusals.notEligible.body.message);
	});

	it('says why the hours could not be loaded and offers to try again', async () => {
		let fail = true;
		const { container } = await mount('pioneer-hours', () => {
			if (fail) throw refusal(hours.refusals.noPerson);
			return clone(hours.overview);
		});
		expect(container.querySelector('.clm-ops-error').textContent).toBe(hours.refusals.noPerson.body.message);
		fail = false;
		buttonNamed(container, 'Try again').click();
		await vi.waitFor(() => expect(container.querySelector('table')).not.toBeNull());
		expect(container.querySelector('.clm-ops-error').hidden).toBe(true);
	});

	it('draws nothing from an answer that comes after the page moved on', async () => {
		let current = true;
		let release;
		const held = new Promise((resolve) => { release = resolve; });
		const container = document.createElement('div');
		document.body.appendChild(container);
		const rendered = renderOpsSection('pioneer-hours', container, {
			request: () => held,
			helpers: {},
			isCurrent: () => current,
		});
		current = false;
		release(clone(hours.overview));
		await rendered;
		expect(container.querySelector('table')).toBeNull();
		expect(container.textContent).not.toContain('Kingdom Hall maintenance');
	});

	it('keeps nothing on the device', () => {
		const section = opsSource.slice(opsSource.indexOf('/* 8. A person\'s own pioneer hours'));
		expect(section.length).toBeGreaterThan(1000);
		expect(section).not.toMatch(/localStorage|sessionStorage|indexedDB|caches\./);
		// Only ever emptied: what WordPress sends goes through textContent.
		expect(section).not.toMatch(/innerHTML\s*=(?!\s*'';)/);
		expect(section).not.toMatch(/\.style\.|setAttribute\(\s*'style'/);
	});
});

describe('pioneer hours calendar and credit contract', () => {
	it('uses the wording both apps share, and the assignments in the server\'s order', () => {
		expect(PIONEER_HOURS_WORDING).toEqual(hours.wording);
		expect(PIONEER_CREDIT_KINDS).toEqual(hours.creditKinds.map((item) => item.kind));
		expect(Object.keys(PIONEER_HOURS_WORDING.creditKinds)).toEqual(PIONEER_CREDIT_KINDS);
		for (const { kind, label } of hours.creditKinds) expect(PIONEER_HOURS_WORDING.creditKinds[kind]).toBe(label);
		// The hint is the server's own refusal, word for word.
		expect(PIONEER_HOURS_WORDING.chooseAssignment).toBe(hours.refusals.creditKindRequired.body.message);
		expect(hours.routes.save.bodyKeys).toEqual(['minutes', 'creditMinutes', 'creditKind', 'note']);
	});

	it('reads the assignments WordPress offers, and falls back to its own list', () => {
		const own = hours.creditKinds;
		expect(parsePioneerHours(hours.overview).creditKinds).toEqual(own);
		expect(parsePioneerHours(hours.overviewPreviousYear).creditKinds).toEqual(own);
		const without = clone(hours.overview);
		delete without.creditKinds;
		expect(parsePioneerHours(without).creditKinds).toEqual(own);
		for (const broken of [null, 'ldc', [], [{ kind: 'LDC', label: 'x' }], [{ kind: 'ldc' }]]) {
			expect(parsePioneerHours({ ...clone(hours.overview), creditKinds: broken }).creditKinds).toEqual(own);
		}
		// A newer plugin's list: its order and labels, a new kind included; what cannot be read is left out.
		const newer = [
			{ kind: 'relief', label: 'Disaster relief' },
			{ kind: 'ldc', label: 'LDC' },
			{ kind: 'ldc', label: 'Twice' },
			{ kind: 'bad kind', label: 'No' },
			{ kind: 'empty', label: ' ' },
			'other',
		];
		const parsed = parsePioneerHours({ ...clone(hours.overview), creditKinds: newer });
		expect(parsed.creditKinds).toEqual([{ kind: 'relief', label: 'Disaster relief' }, { kind: 'ldc', label: 'LDC' }]);
		// The list stays with the year when a write's answer (which has none) is applied.
		expect(pioneerHoursWithChange(parsed, parsePioneerHoursChange(hours.saveResponse)).creditKinds).toBe(parsed.creditKinds);
	});

	it('reads each day\'s assignment, tolerating what it does not know', () => {
		const year = parsePioneerHours(hours.overview);
		const days = year.months.flatMap((month) => month.entries);
		expect(days.map((day) => day.creditKind)).toEqual([null, 'assembly', null, null, null, 'ldc']);
		expect(parsePioneerHoursChange(hours.saveCreditResponse).month.entries.at(-1)).toEqual(hours.saveCreditResponse.month.entries.at(-1));
		const raw = clone(hours.overview);
		// A plugin before the kinds (the form then asks), a newer plugin's kind, something that is
		// no kind at all, and a kind without credit time.
		delete raw.months[0].entries[1].creditKind;
		raw.months[3].entries[1].creditKind = 'relief';
		raw.months[1].entries[0].creditMinutes = 30;
		raw.months[1].entries[0].creditKind = 7;
		raw.months[2].entries[0].creditKind = 'ldc';
		const read = parsePioneerHours(raw);
		expect(read.months[0].entries[1].creditKind).toBeNull();
		expect(read.months[3].entries[1].creditKind).toBe('relief');
		expect(read.months[1].entries[0].creditKind).toBe('other');
		expect(read.months[2].entries[0].creditKind).toBeNull();
		// A kind the list does not offer counts as "other", in its words.
		expect(pioneerKnownCreditKind('relief', read.creditKinds)).toBe('other');
		expect(pioneerKnownCreditKind('hlc', read.creditKinds)).toBe('hlc');
		expect(pioneerKnownCreditKind(null, read.creditKinds)).toBeNull();
		expect(pioneerCreditKindLabel('relief', read.creditKinds)).toBe(hours.wording.unknownCreditKind);
		expect(pioneerCreditKindLabel(null, read.creditKinds)).toBe(hours.wording.unknownCreditKind);
		expect(pioneerCreditKindLabel('hlc', read.creditKinds)).toBe(hours.wording.creditKinds.hlc);
		expect(pioneerCreditKindLabel('hlc', [])).toBe(hours.wording.unknownCreditKind);
		expect(pioneerCreditKindLabel('toString', [])).toBe(hours.wording.unknownCreditKind);
		expect(pioneerCreditKindLabel('relief', [{ kind: 'relief', label: 'Disaster relief' }])).toBe('Disaster relief');
		expect(pioneerCreditKindLabel('later', [{ kind: 'other', label: 'Something else' }])).toBe('Something else');
	});

	it('builds the body for a day with credit, and asks for the assignment first', () => {
		const draft = (changes) => buildPioneerHoursEntry({
			date: hours.saveCreditRequest.date, hours: '1', minutes: '', creditHours: '2', creditMinutes: '',
			creditKind: 'ldc', note: 'Kingdom Hall roof', ...changes,
		}, hours.today, 2027);
		expect(draft({})).toEqual({ date: hours.saveCreditRequest.date, body: hours.saveCreditRequest.body });
		expect(Object.keys(draft({}).body)).toEqual(hours.routes.save.bodyKeys);
		for (const none of ['', null, undefined, 'Not A Kind', 7]) {
			expect(draft({ creditKind: none })).toEqual({ error: hours.wording.chooseAssignment });
		}
		// A kind this app does not list (a newer plugin offered it) is sent as chosen.
		expect(draft({ creditKind: 'relief' }).body.creditKind).toBe('relief');
		// Without credit time nothing is sent for it, whatever the form still held.
		expect(draft({ creditHours: '', creditKind: 'ldc' }).body).toEqual({ minutes: 60, creditMinutes: 0, creditKind: null, note: 'Kingdom Hall roof' });
		// A day of zeros is told to enter time, not to choose an assignment.
		expect(draft({ hours: '', creditHours: '', creditKind: '' }).error).toBe(hours.refusals.empty.body.message);
	});

	it('writes the calendar\'s times, totals and day labels in the shared words', () => {
		expect(formatMinutesShort(150)).toBe('2 h 30');
		expect(formatMinutesShort(120)).toBe('2 h');
		expect(formatMinutesShort(45)).toBe('45 min');
		expect(formatMinutesShort(0)).toBe('');
		expect(pioneerMonthTotalsText({ minutes: 1410, creditMinutes: 480 })).toBe('Hours 23 h 30 min · Credit 8 h');
		expect(pioneerMonthTotalsText({ minutes: 0, creditMinutes: 0 })).toBe('Hours 0 h · Credit 0 h');
		const day = (minutes, creditMinutes) => ({ date: '2026-12-08', minutes, creditMinutes, creditKind: null, note: '' });
		expect(pioneerDayLabel('2026-12-08', day(150, 60))).toBe('Tuesday 8 December, 2 h 30 min, credit 1 h');
		expect(pioneerDayLabel('2026-12-08', day(150, 0))).toBe('Tuesday 8 December, 2 h 30 min');
		expect(pioneerDayLabel('2026-12-08', day(0, 60))).toBe('Tuesday 8 December, credit 1 h');
		expect(pioneerDayLabel('2026-12-08', null)).toBe('Tuesday 8 December, no hours');
		// Each pattern is the fixture's, filled in.
		const fill = (pattern) => pattern.replace('{day}', 'Tuesday 8 December').replace('{hours}', '2 h 30 min').replace('{credit}', '1 h');
		expect(pioneerDayLabel('2026-12-08', day(150, 60))).toBe(fill(hours.wording.dayLabelCredit));
		expect(pioneerDayLabel('2026-12-08', day(150, 0))).toBe(fill(hours.wording.dayLabel));
		expect(pioneerDayLabel('2026-12-08', day(0, 60))).toBe(fill(hours.wording.dayLabelCreditOnly));
		expect(pioneerDayLabel('2026-12-08', null)).toBe(fill(hours.wording.dayLabelEmpty));
	});

	it('lays a month out in weeks from Monday', () => {
		// 1 December 2026 is a Tuesday; the 31st a Thursday.
		const december = pioneerCalendarWeeks(2026, 12);
		expect(december).toHaveLength(5);
		expect(december.every((week) => week.length === 7)).toBe(true);
		expect(december[0]).toEqual([null, '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06']);
		expect(december[4]).toEqual(['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', null, null, null]);
		// February 2027 starts on a Monday and fills four weeks exactly; a leap February has 29 days.
		expect(pioneerCalendarWeeks(2027, 2)).toHaveLength(4);
		expect(pioneerCalendarWeeks(2027, 2)[0][0]).toBe('2027-02-01');
		expect(pioneerCalendarWeeks(2028, 2).flat().filter(Boolean)).toHaveLength(29);
		// A month that starts on a Sunday begins in the last column: 1 November 2026.
		expect(pioneerCalendarWeeks(2026, 11)[0]).toEqual([null, null, null, null, null, null, '2026-11-01']);
		expect(pioneerCalendarWeeks(2026, 11)).toHaveLength(6);
	});

	it('opens the calendar on today\'s month, or on August for last service year', () => {
		expect(pioneerCalendarStart(parsePioneerHours(hours.overview))).toBe(3);
		expect(pioneerCalendarStart(parsePioneerHours(hours.overviewPreviousYear))).toBe(11);
		expect(pioneerCalendarStart(parsePioneerHours({ ...clone(hours.overview), today: '2026-09-01' }))).toBe(0);
		expect(pioneerCalendarStart(parsePioneerHours({ ...clone(hours.overview), today: '2027-08-31' }))).toBe(11);
	});

	it('adds the credit up by assignment from the days, newest day first', () => {
		const summary = pioneerCreditSummary(parsePioneerHours(hours.overview));
		expect(summary.totalMinutes).toBe(hours.overview.totalCreditMinutes);
		expect(summary.kinds).toEqual([
			{ kind: 'ldc', label: hours.wording.creditKinds.ldc, minutes: 180 },
			{ kind: 'assembly', label: hours.wording.creditKinds.assembly, minutes: 60 },
		]);
		expect(summary.entries.map((item) => item.entry.date)).toEqual(['2026-12-05', '2026-09-19']);
		expect(summary.entries.map((item) => item.label)).toEqual([hours.wording.creditKinds.ldc, hours.wording.creditKinds.assembly]);
		// The form starts on the assignment saved last on the page, else on the latest day's.
		expect(pioneerDefaultCreditKind(parsePioneerHours(hours.overview), null)).toBe('ldc');
		expect(pioneerDefaultCreditKind(parsePioneerHours(hours.overviewPreviousYear), null)).toBe('other');
		expect(pioneerDefaultCreditKind(parsePioneerHours(hours.overview), 'hlc')).toBe('hlc');
		expect(pioneerDefaultCreditKind(parsePioneerHours(hours.overview), 'relief')).toBe('other');
		const noOther = { ...clone(hours.overview), creditKinds: hours.creditKinds.filter((item) => item.kind !== 'other' && item.kind !== 'ldc') };
		expect(pioneerDefaultCreditKind(parsePioneerHours(noOther), 'relief')).toBe('assembly');

		// A kind from a newer plugin counts with "Other approved assignment", in one row, and no cap applies.
		const raw = clone(hours.overview);
		raw.months[3].entries[1].creditKind = 'relief';
		raw.months[0].entries[0].creditMinutes = 1440;
		raw.months[0].entries[0].creditKind = 'other';
		const mixed = pioneerCreditSummary(parsePioneerHours(raw));
		expect(mixed.kinds).toEqual([
			{ kind: 'assembly', label: hours.wording.creditKinds.assembly, minutes: 60 },
			{ kind: 'other', label: hours.wording.unknownCreditKind, minutes: 1620 },
		]);
		expect(mixed.totalMinutes).toBe(1680);

		const none = clone(hours.overview);
		for (const month of none.months) for (const entry of month.entries) Object.assign(entry, { creditMinutes: 0, creditKind: null });
		expect(pioneerCreditSummary(parsePioneerHours(none))).toEqual({ totalMinutes: 0, kinds: [], entries: [] });
		expect(pioneerDefaultCreditKind(parsePioneerHours(none), null)).toBeNull();
	});
});

describe('Pioneer hours calendar', () => {
	const views = (container) => [...container.querySelectorAll('[aria-label="View"] button')];
	const press = (target, key) => target.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));

	it('opens on the calendar of today\'s month, with the three views to choose from', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		expect(views(container).map((button) => [button.textContent, button.getAttribute('aria-pressed')])).toEqual([
			['Calendar', 'true'], ['Table', 'false'], ['Credit', 'false'],
		]);
		expect(container.querySelector('.clm-pioneer-table')).toBeNull();
		expect(container.querySelector('.clm-pioneer-calendar-title').textContent).toBe('December 2026');
		const grid = container.querySelector('table.clm-pioneer-grid');
		expect(grid.getAttribute('aria-label')).toBe('December 2026');
		const columns = [...grid.querySelectorAll('thead th')];
		expect(columns.map((cell) => cell.getAttribute('scope'))).toEqual(Array(7).fill('col'));
		expect(columns.map((cell) => cell.querySelector('.clm-sr-only').textContent)).toEqual([
			'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday',
		]);
		expect(columns[0].querySelector('[aria-hidden="true"]').textContent).toBe('Mon');
		expect(grid.querySelectorAll('tbody tr')).toHaveLength(5);
		expect([...grid.querySelectorAll('tbody tr')].every((row) => row.children.length === 7)).toBe(true);
		// The year and month lines stay above every view.
		expect(container.querySelector('[data-clm-pioneer-year]')).not.toBeNull();
		expect(container.querySelector('[data-clm-pioneer-month]').textContent).toBe('This month: 5 h of 50 hours');
		expect(container.querySelector('[data-clm-pioneer-totals]').textContent).toBe('Hours 2 h · Credit 3 h');
		expect(container.querySelector('.clm-pioneer-legend').textContent).toBe('◆ Day with credit hours');
	});

	it('shows each day\'s time and credit, marks today, and offers no day that has not come', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		const second = calendarDay(container, '2026-12-02');
		expect(second.tagName).toBe('BUTTON');
		expect(second.getAttribute('aria-label')).toBe('Wednesday 2 December, 2 h');
		expect(second.querySelector('.clm-pioneer-day-number').textContent).toBe('2');
		expect(second.querySelector('.clm-pioneer-day-time').textContent).toBe('2 h');
		expect(second.querySelector('.clm-pioneer-day-credit')).toBeNull();
		const fifth = calendarDay(container, '2026-12-05');
		expect(fifth.getAttribute('aria-label')).toBe('Saturday 5 December, credit 3 h');
		expect(fifth.querySelector('.clm-pioneer-day-time')).toBeNull();
		expect(fifth.querySelector('.clm-pioneer-day-credit').textContent).toBe('◆');
		const empty = calendarDay(container, '2026-12-08');
		expect(empty.getAttribute('aria-label')).toBe('Tuesday 8 December, no hours');
		expect(empty.textContent).toBe('8');
		// Today is the server's (13 December), whatever this device's clock says.
		const marked = [...container.querySelectorAll('[aria-current]')];
		expect(marked).toHaveLength(1);
		expect(marked[0]).toBe(calendarDay(container, hours.today));
		expect(marked[0].getAttribute('aria-current')).toBe('date');
		// 1 to 13 December can be opened; the 14th to the 31st are dimmed text with the same words.
		expect(container.querySelectorAll('[data-clm-pioneer-day]')).toHaveLength(13);
		const later = [...container.querySelectorAll('[data-clm-pioneer-day-off]')];
		expect(later).toHaveLength(18);
		expect(later[0].getAttribute('data-clm-pioneer-day-off')).toBe('2026-12-14');
		expect(later[0].querySelector('button')).toBeNull();
		expect(later[0].querySelector('.clm-sr-only').textContent).toBe('Monday 14 December, no hours');
		expect(later[0].querySelector('[aria-hidden="true"]').textContent).toBe('14');
		expect(calendarDay(container, '2026-12-14')).toBeNull();
	});

	it('takes today from WordPress, not from this device', async () => {
		vi.useFakeTimers({ toFake: ['Date'] });
		try {
			vi.setSystemTime(new Date('2031-03-03T10:00:00Z'));
			const { container } = await mount('pioneer-hours', () => clone(hours.overview));
			expect(container.querySelector('.clm-pioneer-calendar-title').textContent).toBe('December 2026');
			expect(container.querySelector('[aria-current="date"]').getAttribute('data-clm-pioneer-day')).toBe('2026-12-13');
			expect(container.querySelectorAll('[data-clm-pioneer-day]')).toHaveLength(13);
		} finally {
			vi.useRealTimers();
		}
	});

	it('steps month by month within the service year', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		const previous = container.querySelector('[data-clm-pioneer-calendar="previous"]');
		const next = container.querySelector('[data-clm-pioneer-calendar="next"]');
		const title = container.querySelector('.clm-pioneer-calendar-title');
		expect([previous.getAttribute('aria-label'), next.getAttribute('aria-label')]).toEqual(['Previous month', 'Next month']);
		previous.click();
		expect(title.textContent).toBe('November 2026');
		// Every day of a month that is over can be opened, and none is today.
		expect(container.querySelectorAll('[data-clm-pioneer-day]')).toHaveLength(30);
		expect(container.querySelector('[aria-current]')).toBeNull();
		expect(calendarDay(container, '2026-11-07').getAttribute('aria-label')).toBe('Saturday 7 November, 3 h 30 min');
		expect(calendarDay(container, '2026-11-07').querySelector('.clm-pioneer-day-time').textContent).toBe('3 h 30');
		expect(container.querySelector('[data-clm-pioneer-totals]').textContent).toBe('Hours 3 h 30 min · Credit 0 h');
		previous.click();
		previous.click();
		expect(title.textContent).toBe('September 2026');
		expect(calendarDay(container, '2026-09-19').getAttribute('aria-label')).toBe('Saturday 19 September, 3 h, credit 1 h');
		// September is the first month: Previous says it goes no further, and does nothing.
		expect(previous.getAttribute('aria-disabled')).toBe('true');
		expect(previous.disabled).toBe(false);
		previous.click();
		expect(title.textContent).toBe('September 2026');
		expect(next.getAttribute('aria-disabled')).toBe('false');
		for (let step = 0; step < 4; step += 1) next.click();
		// A month still to come is shown with nothing to open.
		expect(title.textContent).toBe('January 2027');
		expect(container.querySelectorAll('[data-clm-pioneer-day]')).toHaveLength(0);
		expect(container.querySelectorAll('[data-clm-pioneer-day-off]')).toHaveLength(31);
		for (let step = 0; step < 12; step += 1) next.click();
		expect(title.textContent).toBe('August 2027');
		expect(next.getAttribute('aria-disabled')).toBe('true');
	});

	it('opens last service year on August, with every day to open', async () => {
		const { container } = await mount('pioneer-hours', ({ options }) => clone(
			options.query.serviceYear === '2026' ? hours.overviewPreviousYear : hours.overview
		));
		container.querySelector('[data-clm-pioneer-calendar="previous"]').click();
		buttonNamed(container, 'Last service year').click();
		await vi.waitFor(() => expect(container.textContent).toContain('September 2025 to August 2026'));
		expect(container.querySelector('.clm-pioneer-calendar-title').textContent).toBe('August 2026');
		expect(container.querySelectorAll('[data-clm-pioneer-day]')).toHaveLength(31);
		expect(container.querySelector('[aria-current]')).toBeNull();
		expect(calendarDay(container, '2026-08-29').getAttribute('aria-label')).toBe('Saturday 29 August, 6 h');
		expect(container.querySelector('[data-clm-pioneer-calendar="next"]').getAttribute('aria-disabled')).toBe('true');
		// Back to this year: today's month again.
		buttonNamed(container, 'This service year').click();
		await vi.waitFor(() => expect(container.textContent).toContain('September 2026 to August 2027'));
		expect(container.querySelector('.clm-pioneer-calendar-title').textContent).toBe('December 2026');
	});

	it('moves between the days with the arrow keys', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		const start = calendarDay(container, '2026-12-08');
		start.focus();
		press(start, 'ArrowRight');
		expect(document.activeElement).toBe(calendarDay(container, '2026-12-09'));
		press(document.activeElement, 'ArrowUp');
		expect(document.activeElement).toBe(calendarDay(container, '2026-12-02'));
		press(document.activeElement, 'ArrowLeft');
		expect(document.activeElement).toBe(calendarDay(container, '2026-12-01'));
		// There is no day before the 1st in this month, and none to open after today.
		press(document.activeElement, 'ArrowLeft');
		expect(document.activeElement).toBe(calendarDay(container, '2026-12-01'));
		press(document.activeElement, 'ArrowDown');
		expect(document.activeElement).toBe(calendarDay(container, '2026-12-08'));
		press(document.activeElement, 'ArrowDown');
		expect(document.activeElement).toBe(calendarDay(container, '2026-12-08'));
	});

	it('adds hours for the day tapped, and comes back to it', async () => {
		const { container, calls, said } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveResponse : hours.overview
		));
		calendarDay(container, hours.saveRequest.date).click();
		const form = dialog();
		expect(form.querySelector('.clm-ops-dialog-title').textContent).toBe('Add hours');
		expect(form.querySelector('input[type="date"]').value).toBe(hours.saveRequest.date);
		expect(buttonNamed(form, 'Remove')).toBeUndefined();
		const [hoursBox, minutesBox, , , note] = form.querySelectorAll('input[type="text"]');
		type(hoursBox, '2');
		type(minutesBox, '30');
		type(note, 'Cart witnessing');
		// No credit time: no assignment is asked for, and null is sent.
		expect(form.querySelector('.clm-pioneer-kinds').hidden).toBe(true);
		expect(form.querySelector('.clm-pioneer-kind-hint').hidden).toBe(true);
		buttonNamed(form, 'Save').click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(calls[1]).toEqual({ method: 'PUT', path: `/pioneer-hours/${hours.saveRequest.date}`, options: { body: hours.saveRequest.body } });
		expect(said.at(-1).text).toBe('Hours saved for 13 December 2026.');
		const saved = calendarDay(container, hours.saveRequest.date);
		expect(saved.getAttribute('aria-label')).toBe('Sunday 13 December, 2 h 30 min');
		expect(saved.querySelector('.clm-pioneer-day-time').textContent).toBe('2 h 30');
		expect(document.activeElement).toBe(saved);
		expect(container.querySelector('[data-clm-pioneer-totals]').textContent).toBe('Hours 4 h 30 min · Credit 3 h');
		// The calendar is still the view shown.
		expect(views(container)[0].getAttribute('aria-pressed')).toBe('true');
	});

	it('opens a day that has hours with what is saved, and removes it on the second tap', async () => {
		const { container, calls, said } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'DELETE' ? hours.deleteResponse : hours.overview
		));
		calendarDay(container, hours.deleteRequest.date).click();
		const form = dialog();
		expect(form.querySelector('.clm-ops-dialog-title').textContent).toBe('Change hours');
		expect(form.querySelector('input[type="date"]').value).toBe(hours.deleteRequest.date);
		expect(form.querySelector('input[type="date"]').disabled).toBe(true);
		expect([...form.querySelectorAll('input[type="text"]')].map((input) => input.value)).toEqual(['2', '', '', '', '']);
		const remove = buttonNamed(form, 'Remove');
		expect(remove.getAttribute('aria-label')).toBe('Remove hours for 2 December 2026');
		remove.click();
		expect(remove.textContent).toBe('Confirm remove');
		expect(calls).toHaveLength(1);
		remove.click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(calls[1]).toEqual({ method: 'DELETE', path: `/pioneer-hours/${hours.deleteRequest.date}`, options: {} });
		expect(said.at(-1)).toEqual({ text: 'Hours removed for 2 December 2026.', kind: 'success' });
		expect(calendarDay(container, hours.deleteRequest.date).getAttribute('aria-label')).toBe('Wednesday 2 December, no hours');
		expect(container.querySelector('[data-clm-pioneer-totals]').textContent).toBe('Hours 0 h · Credit 3 h');
	});

	it('keeps the form open with the server\'s words when a day cannot be removed', async () => {
		const { container } = await mount('pioneer-hours', ({ method }) => {
			if (method === 'DELETE') throw refusal(hours.refusals.dateOutOfRange);
			return clone(hours.overview);
		});
		calendarDay(container, '2026-12-02').click();
		const remove = buttonNamed(dialog(), 'Remove');
		remove.click();
		remove.click();
		await vi.waitFor(() => expect(dialog().querySelector('.clm-ops-error').hidden).toBe(false));
		expect(dialog().querySelector('.clm-ops-error').textContent).toBe(hours.refusals.dateOutOfRange.body.message);
		expect(remove.disabled).toBe(false);
		expect(buttonNamed(dialog(), 'Save').disabled).toBe(false);
		expect(buttonNamed(dialog(), 'Cancel').disabled).toBe(false);
	});
});

describe('Pioneer hours credit', () => {
	const kindField = (form) => form.querySelector('fieldset.clm-pioneer-kinds');
	const kindRadios = (form) => [...kindField(form).querySelectorAll('input[type="radio"]')];
	const chosenKind = (form) => kindRadios(form).find((radio) => radio.checked)?.value ?? '';
	const chooseKind = (form, kind) => {
		const radio = kindRadios(form).find((item) => item.value === kind);
		radio.checked = true;
		radio.dispatchEvent(new Event('change', { bubbles: true }));
	};

	it('asks for the assignment once there is credit time, and Save waits for it', async () => {
		// Nothing in the year has credit yet, so no assignment is chosen to start with.
		const bare = clone(hours.overview);
		for (const month of bare.months) for (const entry of month.entries) Object.assign(entry, { creditMinutes: 0, creditKind: null });
		bare.months[3].entries.pop();
		const { container, calls } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveCreditResponse : bare
		));
		calendarDay(container, hours.saveCreditRequest.date).click();
		const form = dialog();
		const field = kindField(form);
		const hint = form.querySelector('.clm-pioneer-kind-hint');
		const save = buttonNamed(form, 'Save');
		expect(field.querySelector('legend').textContent).toBe(hours.wording.assignment);
		expect(kindRadios(form).map((radio) => [radio.value, radio.closest('label').textContent])).toEqual(
			hours.creditKinds.map((item) => [item.kind, item.label])
		);
		expect(new Set(kindRadios(form).map((radio) => radio.name)).size).toBe(1);
		expect(hint.textContent).toBe(hours.wording.chooseAssignment);
		expect([field.hidden, hint.hidden, save.disabled]).toEqual([true, true, false]);
		const [hoursBox, , creditHours, creditMinutes, note] = form.querySelectorAll('input[type="text"]');
		type(hoursBox, '1');
		type(creditMinutes, '30');
		expect([field.hidden, hint.hidden, save.disabled]).toEqual([false, false, true]);
		expect(chosenKind(form)).toBe('');
		// Credit time taken away again: nothing is asked.
		type(creditMinutes, '');
		expect([field.hidden, hint.hidden, save.disabled]).toEqual([true, true, false]);
		type(creditHours, '2');
		expect(save.disabled).toBe(true);
		save.click();
		expect(calls).toHaveLength(1);
		chooseKind(form, 'ldc');
		expect([field.hidden, hint.hidden, save.disabled]).toEqual([false, true, false]);
		type(note, 'Kingdom Hall roof');
		save.click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(calls[1]).toEqual({
			method: 'PUT',
			path: `/pioneer-hours/${hours.saveCreditRequest.date}`,
			options: { body: hours.saveCreditRequest.body },
		});
		const saved = calendarDay(container, hours.saveCreditRequest.date);
		expect(saved.getAttribute('aria-label')).toBe('Saturday 12 December, 1 h, credit 2 h');
		expect(saved.querySelector('.clm-pioneer-day-credit')).not.toBeNull();

		// The next day with credit starts on the assignment just saved.
		calendarDay(container, '2026-12-10').click();
		type(dialog().querySelectorAll('input[type="text"]')[2], '1');
		expect(chosenKind(dialog())).toBe('ldc');
		expect(buttonNamed(dialog(), 'Save').disabled).toBe(false);
	});

	it('starts a new day on the assignment used most recently, and a saved day on its own', async () => {
		const { container, calls } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveResponse : hours.overview
		));
		// The latest day with credit in the year is 5 December, LDC.
		calendarDay(container, '2026-12-10').click();
		expect(chosenKind(dialog())).toBe('ldc');
		expect(kindField(dialog()).hidden).toBe(true);
		buttonNamed(dialog(), 'Cancel').click();
		container.querySelector('[data-clm-pioneer-calendar="previous"]').click();
		container.querySelector('[data-clm-pioneer-calendar="previous"]').click();
		container.querySelector('[data-clm-pioneer-calendar="previous"]').click();
		calendarDay(container, '2026-09-19').click();
		const form = dialog();
		expect(chosenKind(form)).toBe('assembly');
		expect(kindField(form).hidden).toBe(false);
		expect(buttonNamed(form, 'Save').disabled).toBe(false);
		// The credit time is cleared: the assignment goes with it.
		type(form.querySelectorAll('input[type="text"]')[2], '');
		expect(kindField(form).hidden).toBe(true);
		buttonNamed(form, 'Save').click();
		await vi.waitFor(() => expect(calls).toHaveLength(2));
		expect(calls[1].options.body).toEqual({ minutes: 180, creditMinutes: 0, creditKind: null, note: 'Assembly hall cleaning' });
	});

	it('offers the assignments WordPress sends, and counts one it does not know as Other approved assignment', async () => {
		const raw = clone(hours.overview);
		raw.creditKinds = [{ kind: 'relief', label: 'Disaster relief' }, ...raw.creditKinds];
		raw.months[3].entries[1].creditKind = 'later';
		const { container } = await mount('pioneer-hours', () => clone(raw));
		calendarDay(container, '2026-12-05').click();
		expect(kindRadios(dialog()).map((radio) => radio.closest('label').textContent).slice(0, 2))
			.toEqual(['Disaster relief', hours.wording.creditKinds.ldc]);
		// The day's own kind is not one that is offered: it counts as the other approved assignment.
		expect(chosenKind(dialog())).toBe('other');
		expect(buttonNamed(dialog(), 'Save').disabled).toBe(false);
		buttonNamed(dialog(), 'Cancel').click();
		showView(container, 'Credit');
		expect(container.querySelector('[data-clm-pioneer-credit-entry="2026-12-05"]').textContent).toContain(hours.wording.unknownCreditKind);
	});

	it('says the server\'s words when it still asks for the assignment', async () => {
		const { container } = await mount('pioneer-hours', ({ method }) => {
			if (method === 'PUT') throw refusal(hours.refusals.creditKindRequired);
			return clone(hours.overview);
		});
		calendarDay(container, '2026-12-05').click();
		buttonNamed(dialog(), 'Save').click();
		await vi.waitFor(() => expect(dialog().querySelector('.clm-ops-error').hidden).toBe(false));
		expect(dialog().querySelector('.clm-ops-error').textContent).toBe(hours.wording.chooseAssignment);
		expect(buttonNamed(dialog(), 'Save').disabled).toBe(false);
	});

	it('shows the year\'s credit by assignment and its days, newest first', async () => {
		const { container, calls } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveCreditResponse : hours.overview
		));
		showView(container, 'Credit');
		expect(calls).toHaveLength(1);
		expect(container.querySelector('.clm-pioneer-grid')).toBeNull();
		const view = container.querySelector('[data-clm-pioneer-view="credit"]');
		expect(view.querySelector('h3').textContent).toBe(hours.wording.creditHours);
		const table = view.querySelector('.clm-pioneer-credit-table');
		expect([...table.querySelectorAll('thead th')].map((cell) => cell.textContent)).toEqual(['Assignment', 'Credit']);
		// Only the assignments that have time, in the order they are offered.
		expect([...table.querySelectorAll('tbody tr')].map((row) => [...row.children].map((cell) => cell.textContent))).toEqual([
			[hours.wording.creditKinds.ldc, '3 h'],
			[hours.wording.creditKinds.assembly, '1 h'],
		]);
		expect(table.querySelector('tfoot').textContent).toBe(`Total${formatMinutes(hours.overview.totalCreditMinutes)}`);
		const days = [...view.querySelectorAll('[data-clm-pioneer-credit-entry]')];
		expect(days.map((day) => day.getAttribute('data-clm-pioneer-credit-entry'))).toEqual(['2026-12-05', '2026-09-19']);
		expect(days.every((day) => day.tagName === 'BUTTON')).toBe(true);
		expect([...days[0].children].map((line) => line.textContent)).toEqual([
			'Saturday, 5 December 2026', `${hours.wording.creditKinds.ldc} · 3 h`, 'Kingdom Hall maintenance',
		]);
		// The year and month lines stay above this view too.
		expect(container.querySelector('[data-clm-pioneer-year]')).not.toBeNull();
		expect(container.querySelector('[data-clm-pioneer-month]')).not.toBeNull();

		// A day opens its hours, and the view stays on Credit after saving.
		days[1].click();
		const form = dialog();
		expect(form.querySelector('.clm-ops-dialog-title').textContent).toBe('Change hours');
		expect(form.querySelector('input[type="date"]').value).toBe('2026-09-19');
		expect(chosenKind(form)).toBe('assembly');
		buttonNamed(form, 'Save').click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(calls[1].options.body).toEqual({ minutes: 180, creditMinutes: 60, creditKind: 'assembly', note: 'Assembly hall cleaning' });
		expect(container.querySelector('[data-clm-pioneer-view="credit"] .clm-pioneer-credit-table')).not.toBeNull();
		expect(container.querySelector('[data-clm-pioneer-credit-total]').textContent).toBe('6 h');
	});

	it('says so when the year has no credit hours', async () => {
		const bare = clone(hours.overview);
		for (const month of bare.months) for (const entry of month.entries) Object.assign(entry, { creditMinutes: 0, creditKind: null });
		bare.months[3].entries.pop();
		const { container } = await mount('pioneer-hours', () => clone(bare));
		showView(container, 'Credit');
		const view = container.querySelector('[data-clm-pioneer-view="credit"]');
		expect(view.querySelector('h3').textContent).toBe('Credit hours');
		expect(view.textContent).toContain('No credit hours yet. Add them with a day’s hours.');
		expect(view.textContent).toContain(hours.wording.creditEmpty);
		expect(view.querySelector('table')).toBeNull();
		expect(view.querySelector('[data-clm-pioneer-credit-entry]')).toBeNull();
	});

	it('keeps the month table\'s Credit column', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		showView(container, 'Table');
		expect([...container.querySelectorAll('.clm-pioneer-table thead th')].map((cell) => cell.textContent)).toEqual(['Month', 'Hours', 'Credit']);
		expect(container.querySelector('.clm-pioneer-grid')).toBeNull();
		showView(container, 'Calendar');
		expect(container.querySelector('.clm-pioneer-grid')).not.toBeNull();
		expect(container.querySelector('.clm-pioneer-table')).toBeNull();
	});
});

describe('pioneer hours credit limit contract', () => {
	it('puts the limit next to the month goal, and words it as the server refuses', () => {
		const keys = Object.keys(hours.overview);
		expect(keys[keys.indexOf('monthGoalHours') + 1]).toBe('monthCreditLimitHours');
		expect('monthCreditLimitHours' in hours.notEligible).toBe(false);
		expect('monthCreditLimitHours' in hours.saveResponse).toBe(false);
		expect(hours.refusals.creditLimit.status).toBe(409);
		expect(hours.refusals.creditLimit.body.code).toBe('clm_pioneer_hours_credit_limit');
		expect(PIONEER_HOURS_WORDING.creditLimit).toBe(hours.refusals.creditLimit.body.message);
		expect(PIONEER_HOURS_WORDING.creditThisMonth).toContain(`of ${hours.limits.monthCreditLimitHours} hours`);
		expect(PIONEER_HOURS_WORDING.creditLimit).toContain(`${hours.limits.monthCreditLimitHours} hours`);
	});

	it('checks nothing with an answer that carries no limit, and keeps the limit through a write', () => {
		const older = clone(hours.overview);
		delete older.monthCreditLimitHours;
		const year = parsePioneerHours(older);
		expect(year.monthCreditLimitHours).toBeNull();
		expect(pioneerDayCreditLimit(year, '2026-12-10', 1440)).toBeNull();
		// Not a number of hours: read as no limit, as Android does, never as a broken answer.
		for (const limit of [0, -1, 745, 55.5, '55', null, true]) {
			expect(parsePioneerHours({ ...clone(hours.overview), monthCreditLimitHours: limit }).monthCreditLimitHours, String(limit)).toBeNull();
		}
		expect(parsePioneerHours({ ...clone(hours.overview), monthCreditLimitHours: 60 }).monthCreditLimitHours).toBe(60);
		expect(pioneerHoursWithChange(year, parsePioneerHoursChange(hours.saveResponse)).monthCreditLimitHours).toBeNull();
		const now = pioneerHoursWithChange(parsePioneerHours(hours.overview), parsePioneerHoursChange(hours.saveResponse));
		expect(now.monthCreditLimitHours).toBe(hours.limits.monthCreditLimitHours);
	});

	it('works every example out as the fixture does', () => {
		expect(hours.creditLimitExamples).toHaveLength(9);
		for (const example of hours.creditLimitExamples) {
			const check = pioneerCreditLimitCheck(
				example.otherDaysCreditMinutes, example.storedCreditMinutes, example.creditMinutes, hours.limits.monthCreditLimitHours
			);
			expect(check, example.case).toEqual({
				after: example.monthCreditMinutesAfter,
				allowed: example.allowed,
				hint: example.hint,
			});
		}
		// Not a limit, or not a time: nothing to say.
		expect(pioneerCreditLimitCheck(0, 0, 60, null)).toBeNull();
		expect(pioneerCreditLimitCheck(0, 0, 60, undefined)).toBeNull();
		expect(pioneerCreditLimitCheck(0, 0, 1441, 55)).toBeNull();
		expect(pioneerCreditLimitCheck(0, 0, 0.5, 55)).toBeNull();
	});

	it('writes both sentences with the hours WordPress sends', () => {
		expect(pioneerCreditLimitCheck(600, 0, 60, 12).hint).toBe('Credit this month: 11 h of 12 hours.');
		expect(pioneerCreditLimitCheck(700, 0, 60, 12)).toEqual({
			after: 760, allowed: false, hint: 'Credit hours cannot be more than 12 hours in a month.',
		});
	});

	it('counts the other days of the day\'s own calendar month, and what the day holds', () => {
		const year = parsePioneerHours(hours.overview);
		// December 2026 holds 180 minutes of credit, on the 5th.
		expect(pioneerDayCreditLimit(year, '2026-12-10', 120)).toEqual({
			after: 300, allowed: true, hint: hours.creditLimitExamples[0].hint,
		});
		// The 5th itself: its own credit time is replaced, not added.
		expect(pioneerDayCreditLimit(year, '2026-12-05', 120).after).toBe(120);
		// September holds 60 minutes on the 19th; November none.
		expect(pioneerDayCreditLimit(year, '2026-09-30', 0).after).toBe(60);
		expect(pioneerDayCreditLimit(year, '2026-11-30', 30).hint).toBe('Credit this month: 30 min of 55 hours.');
		expect(pioneerDayCreditLimit(year, '2026-10-01', 0).hint).toBe('Credit this month: 0 h of 55 hours.');
		// A day that is not in the year held, or not a day.
		expect(pioneerDayCreditLimit(year, '2026-08-31', 60)).toBeNull();
		expect(pioneerDayCreditLimit(year, '2026-02-30', 60)).toBeNull();
		expect(pioneerDayCreditLimit(year, '', 60)).toBeNull();
		expect(pioneerDayCreditLimit(null, '2026-12-10', 60)).toBeNull();
	});
});

describe('Pioneer hours: the most credit time a month can hold', () => {
	const creditLine = (form) => form.querySelector('[data-clm-pioneer-credit-month]');
	const boxes = (form) => [...form.querySelectorAll('input[type="text"]')];
	const chooseKind = (form, kind) => {
		const radio = [...form.querySelectorAll('fieldset.clm-pioneer-kinds input[type="radio"]')].find((item) => item.value === kind);
		radio.checked = true;
		radio.dispatchEvent(new Event('change', { bubbles: true }));
	};
	/** December 2026 with 48 hours of credit on its 2nd and 5th, as creditLimitExamples has it. */
	const nearlyFull = () => {
		const raw = clone(hours.overview);
		const december = raw.months[3];
		for (const entry of december.entries) Object.assign(entry, { creditMinutes: 1440, creditKind: 'ldc' });
		december.creditMinutes = 2880;
		raw.totalCreditMinutes += 2880 - 180;
		return raw;
	};

	it('shows the month\'s credit time as it would be after saving', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		calendarDay(container, '2026-12-10').click();
		const form = dialog();
		const line = creditLine(form);
		expect(line.getAttribute('aria-live')).toBe('polite');
		expect([line.hidden, line.textContent]).toEqual([false, 'Credit this month: 3 h of 55 hours.']);
		const [, , creditHours, creditMinutes] = boxes(form);
		type(creditHours, '2');
		expect(line.textContent).toBe(hours.creditLimitExamples[0].hint);
		type(creditMinutes, '30');
		expect(line.textContent).toBe('Credit this month: 5 h 30 min of 55 hours.');
		// Not a time: the line waits, and Save says what is wrong.
		type(creditMinutes, '75');
		expect(line.hidden).toBe(true);
		type(creditMinutes, '');
		// Another month has other credit time.
		const date = form.querySelector('input[type="date"]');
		date.value = '2026-09-20';
		date.dispatchEvent(new Event('change', { bubbles: true }));
		expect(line.textContent).toBe('Credit this month: 3 h of 55 hours.');
		date.value = '2026-11-20';
		date.dispatchEvent(new Event('change', { bubbles: true }));
		expect(line.textContent).toBe('Credit this month: 2 h of 55 hours.');
		expect(line.classList.contains('clm-pioneer-credit-over')).toBe(false);
	});

	it('starts a saved day on the month as it is, counting the day once', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		calendarDay(container, '2026-12-05').click();
		expect(creditLine(dialog()).textContent).toBe('Credit this month: 3 h of 55 hours.');
		type(boxes(dialog())[2], '1');
		expect(creditLine(dialog()).textContent).toBe('Credit this month: 1 h of 55 hours.');
	});

	it('allows exactly the limit, and with one minute more says so and sends nothing', async () => {
		const { container, calls } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveCreditResponse : nearlyFull()
		));
		calendarDay(container, '2026-12-10').click();
		const form = dialog();
		const line = creditLine(form);
		const save = buttonNamed(form, 'Save');
		const [, , creditHours, creditMinutes] = boxes(form);
		expect(line.textContent).toBe('Credit this month: 48 h of 55 hours.');
		type(creditHours, '7');
		expect([line.textContent, save.disabled]).toEqual(['Credit this month: 55 h of 55 hours.', false]);
		type(creditMinutes, '1');
		expect([line.hidden, line.textContent, save.disabled]).toEqual([false, hours.wording.creditLimit, true]);
		expect(line.classList.contains('clm-pioneer-credit-over')).toBe(true);
		// The form's own error line is not used for it.
		expect(form.querySelector('.clm-ops-error').hidden).toBe(true);
		save.click();
		expect(calls).toHaveLength(1);
		// Time in the ministry is not limited, and does not lift the refusal.
		type(boxes(form)[0], '24');
		expect(save.disabled).toBe(true);
		type(creditMinutes, '');
		expect([line.textContent, save.disabled]).toEqual(['Credit this month: 55 h of 55 hours.', false]);
		expect(line.classList.contains('clm-pioneer-credit-over')).toBe(false);
		save.click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(calls[1].method).toBe('PUT');
		expect(calls[1].options.body).toMatchObject({ minutes: 1440, creditMinutes: 420, creditKind: 'ldc' });
	});

	it('lets a day in a month that is already over keep or lower its credit time, never raise it', async () => {
		const over = nearlyFull();
		over.months[3].entries.push(
			{ date: '2026-12-08', minutes: 0, creditMinutes: 420, creditKind: 'ldc', note: '' },
			{ date: '2026-12-09', minutes: 0, creditMinutes: 600, creditKind: 'ldc', note: '' }
		);
		over.months[3].creditMinutes = 3900;
		over.totalCreditMinutes += 1020;
		const { container } = await mount('pioneer-hours', () => clone(over));
		calendarDay(container, '2026-12-09').click();
		const form = dialog();
		const line = creditLine(form);
		const save = buttonNamed(form, 'Save');
		const [, , creditHours, creditMinutes] = boxes(form);
		expect([line.textContent, save.disabled]).toEqual(['Credit this month: 65 h of 55 hours.', false]);
		type(creditHours, '5');
		expect([line.textContent, save.disabled]).toEqual(['Credit this month: 60 h of 55 hours.', false]);
		type(creditHours, '10');
		type(creditMinutes, '1');
		expect([line.textContent, save.disabled]).toEqual([hours.wording.creditLimit, true]);
		type(creditHours, '');
		type(creditMinutes, '');
		expect([line.textContent, save.disabled]).toEqual(['Credit this month: 55 h of 55 hours.', false]);
	});

	it('shows no line and checks nothing with a plugin that sends no limit: the server decides, in its words', async () => {
		const older = nearlyFull();
		delete older.monthCreditLimitHours;
		const { container, calls } = await mount('pioneer-hours', ({ method }) => {
			if (method === 'PUT') throw refusal(hours.refusals.creditLimit);
			return clone(older);
		});
		calendarDay(container, '2026-12-10').click();
		const form = dialog();
		const save = buttonNamed(form, 'Save');
		type(boxes(form)[2], '8');
		chooseKind(form, 'ldc');
		expect([creditLine(form).hidden, creditLine(form).textContent, save.disabled]).toEqual([true, '', false]);
		save.click();
		await vi.waitFor(() => expect(form.querySelector('.clm-ops-error').hidden).toBe(false));
		expect(calls[1].options.body.creditMinutes).toBe(480);
		expect(form.querySelector('.clm-ops-error').textContent).toBe(hours.refusals.creditLimit.body.message);
		expect(dialog()).not.toBeNull();
		expect(save.disabled).toBe(false);
	});

	it('shows the server\'s words when another device filled the month meanwhile, and reads the year again', async () => {
		let reads = 0;
		const { container, calls } = await mount('pioneer-hours', ({ method }) => {
			if (method === 'PUT') throw refusal(hours.refusals.creditLimit);
			reads += 1;
			// The other device's two days are there from the second read on.
			return reads === 1 ? clone(hours.overview) : nearlyFull();
		});
		calendarDay(container, '2026-12-10').click();
		const form = dialog();
		const save = buttonNamed(form, 'Save');
		type(boxes(form)[2], '8');
		expect([creditLine(form).textContent, save.disabled]).toEqual(['Credit this month: 11 h of 55 hours.', false]);
		save.click();
		await vi.waitFor(() => expect(form.querySelector('.clm-ops-error').hidden).toBe(false));
		expect(form.querySelector('.clm-ops-error').textContent).toBe(hours.wording.creditLimit);
		expect(dialog()).toBe(form);
		// The form now counts with the days as they are: 48 h and 8 h is too much, 7 h is not.
		await vi.waitFor(() => expect(creditLine(form).textContent).toBe(hours.wording.creditLimit));
		expect(calls.map((call) => call.method)).toEqual(['GET', 'PUT', 'GET']);
		expect(save.disabled).toBe(true);
		type(boxes(form)[2], '7');
		expect([creditLine(form).textContent, save.disabled]).toEqual(['Credit this month: 55 h of 55 hours.', false]);
	});

	it('reads nothing again for another refusal', async () => {
		const { container, calls } = await mount('pioneer-hours', ({ method }) => {
			if (method === 'PUT') throw refusal(hours.refusals.invalidMinutes);
			return clone(hours.overview);
		});
		calendarDay(container, '2026-12-10').click();
		type(boxes(dialog())[2], '2');
		buttonNamed(dialog(), 'Save').click();
		await vi.waitFor(() => expect(dialog().querySelector('.clm-ops-error').hidden).toBe(false));
		await Promise.resolve();
		expect(calls.map((call) => call.method)).toEqual(['GET', 'PUT']);
	});

	it('leaves the Credit view and the calendar\'s totals line as they were', async () => {
		const { container } = await mount('pioneer-hours', () => nearlyFull());
		expect(container.querySelector('[data-clm-pioneer-totals]').textContent).toBe('Hours 2 h \u00b7 Credit 48 h');
		showView(container, 'Credit');
		expect(container.textContent).not.toContain('of 55 hours');
		expect(container.textContent).not.toContain(hours.wording.creditLimit);
	});
});

describe('Pioneer hours: the shared dialog controller leaves the focus to the section', () => {
	// Both shells hand the section ./core's controller; the tests above run without it.
	const withController = { helpers: { showMessage: () => {}, mountAccessibleModal } };
	const press = (key) => document.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
	// An iPhone gives a tapped day no focus: the view button tapped before it still has it.
	const staleButton = (container) => {
		const stale = buttonNamed(container, 'Calendar');
		stale.focus();
		return vi.spyOn(stale, 'focus');
	};

	it('goes to the day saved, never by way of the control that had the focus before', async () => {
		const { container } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveResponse : hours.overview
		), withController);
		const stale = staleButton(container);
		calendarDay(container, hours.saveRequest.date).click();
		expect(dialog().getAttribute('aria-labelledby')).toBe(dialog().querySelector('.clm-ops-dialog-title').id);
		const [hoursBox, minutesBox] = dialog().querySelectorAll('input[type="text"]');
		type(hoursBox, '2');
		type(minutesBox, '30');
		buttonNamed(dialog(), 'Save').click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(document.activeElement).toBe(calendarDay(container, hours.saveRequest.date));
		expect(stale).not.toHaveBeenCalled();
	});

	it('goes to the day removed, and to the day tapped after Cancel, Escape and a tap outside', async () => {
		const { container } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'DELETE' ? hours.deleteResponse : hours.overview
		), withController);
		const stale = staleButton(container);
		const empty = calendarDay(container, '2026-12-08');
		empty.click();
		buttonNamed(dialog(), 'Cancel').click();
		expect(document.activeElement).toBe(empty);
		empty.click();
		press('Escape');
		expect(dialog()).toBeNull();
		expect(document.activeElement).toBe(empty);
		empty.click();
		document.querySelector('.clm-ops-dialog-overlay').dispatchEvent(new MouseEvent('click', { bubbles: true }));
		expect(dialog()).toBeNull();
		expect(document.activeElement).toBe(empty);

		calendarDay(container, '2026-12-02').click();
		const remove = buttonNamed(dialog(), 'Remove');
		remove.click();
		remove.click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(document.activeElement).toBe(calendarDay(container, '2026-12-02'));
		expect(stale).not.toHaveBeenCalled();
	});

	it('moves the focus nowhere when the shell takes the form down', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview), withController);
		const stale = staleButton(container);
		const day = calendarDay(container, '2026-12-08');
		day.click();
		document.querySelector('.clm-ops-dialog-overlay').dispatchEvent(new Event('clm-ops-dialog-dismiss'));
		expect(dialog()).toBeNull();
		expect(document.activeElement).not.toBe(day);
		expect(stale).not.toHaveBeenCalled();
		expect(document.body.querySelector('[inert]')).toBeNull();
	});
});

describe('Pioneer hours: where the focus goes when a form closes', () => {
	const press = (key) => document.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
	const creditDay = (container, date) => container.querySelector(`[data-clm-pioneer-credit-entry="${date}"]`);
	const changeButton = (container, date) => container.querySelector(`[data-clm-pioneer-change="${date}"]`);

	it('goes back to the calendar day when its form is closed without saving', async () => {
		const { container, calls } = await mount('pioneer-hours', () => clone(hours.overview));
		const empty = calendarDay(container, '2026-12-08');
		// Cancel.
		empty.click();
		expect(dialog().contains(document.activeElement)).toBe(true);
		buttonNamed(dialog(), 'Cancel').click();
		expect(dialog()).toBeNull();
		expect(document.activeElement).toBe(empty);
		// Escape.
		const saved = calendarDay(container, '2026-12-02');
		saved.click();
		press('Escape');
		expect(dialog()).toBeNull();
		expect(document.activeElement).toBe(saved);
		// A tap outside a form nothing was typed in.
		empty.click();
		const overlay = document.querySelector('.clm-ops-dialog-overlay');
		overlay.dispatchEvent(new MouseEvent('click', { bubbles: true }));
		expect(dialog()).toBeNull();
		expect(document.activeElement).toBe(empty);
		expect(calls).toHaveLength(1);
	});

	it('goes back to the day drawn in its place when the year was read again under the form', async () => {
		// The page comes back the next morning: the year is drawn again under the open form.
		let today = hours.today;
		const { container, calls } = await mount('pioneer-hours', () => ({ ...clone(hours.overview), today }));
		const before = calendarDay(container, '2026-12-08');
		before.click();
		today = '2026-12-14';
		vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
		document.dispatchEvent(new Event('visibilitychange'));
		await vi.waitFor(() => expect(calendarDay(container, '2026-12-08')).not.toBe(before));
		expect(calls.filter((call) => call.method === 'GET')).toHaveLength(2);
		expect(before.isConnected).toBe(false);
		buttonNamed(dialog(), 'Cancel').click();
		expect(document.activeElement).toBe(calendarDay(container, '2026-12-08'));
	});

	it('leaves the focus alone when the shell takes the form down', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		const day = calendarDay(container, '2026-12-08');
		day.click();
		document.querySelector('.clm-ops-dialog-overlay').dispatchEvent(new Event('clm-ops-dialog-dismiss'));
		expect(dialog()).toBeNull();
		expect(document.activeElement).not.toBe(day);
	});

	it('goes back to the credit entry when its form is closed without saving, and after saving', async () => {
		const { container } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveCreditResponse : hours.overview
		));
		showView(container, 'Credit');
		const entry = creditDay(container, '2026-12-05');
		entry.click();
		buttonNamed(dialog(), 'Cancel').click();
		expect(document.activeElement).toBe(entry);
		entry.click();
		press('Escape');
		expect(document.activeElement).toBe(entry);

		// Saved: the list is drawn again, and the day's new entry has the focus.
		entry.click();
		buttonNamed(dialog(), 'Save').click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		const again = creditDay(container, '2026-12-05');
		expect(again).not.toBe(entry);
		expect(again.isConnected).toBe(true);
		expect(document.activeElement).toBe(again);
	});

	it('goes to the Credit heading when the day saved has no credit left', async () => {
		// 5 December is removed; 19 September still has credit.
		const removed = clone(hours.deleteResponse);
		removed.month.entries = [clone(hours.overview.months[3].entries[0])];
		removed.month.minutes = 120;
		removed.month.creditMinutes = 0;
		removed.totalCreditMinutes = 60;
		const { container } = await mount('pioneer-hours', ({ method }) => clone(method === 'DELETE' ? removed : hours.overview));
		showView(container, 'Credit');
		creditDay(container, '2026-12-05').click();
		const remove = buttonNamed(dialog(), 'Remove');
		remove.click();
		remove.click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(creditDay(container, '2026-12-05')).toBeNull();
		expect(creditDay(container, '2026-09-19')).not.toBeNull();
		const heading = container.querySelector('[data-clm-pioneer-view="credit"] h3');
		expect(heading.textContent).toBe(hours.wording.creditHours);
		expect(document.activeElement).toBe(heading);
	});

	it('goes to the Credit heading when the last day with credit was removed', async () => {
		const only = clone(hours.overview);
		only.months[0].entries[1] = { ...only.months[0].entries[1], creditMinutes: 0, creditKind: null };
		only.months[0].creditMinutes = 0;
		only.totalCreditMinutes = 180;
		const removed = clone(hours.deleteResponse);
		removed.month.entries = [clone(hours.overview.months[3].entries[0])];
		removed.month.minutes = 120;
		removed.month.creditMinutes = 0;
		removed.totalCreditMinutes = 0;
		const { container } = await mount('pioneer-hours', ({ method }) => clone(method === 'DELETE' ? removed : only));
		showView(container, 'Credit');
		creditDay(container, '2026-12-05').click();
		const remove = buttonNamed(dialog(), 'Remove');
		remove.click();
		remove.click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		const view = container.querySelector('[data-clm-pioneer-view="credit"]');
		expect(view.textContent).toContain(hours.wording.creditEmpty);
		expect(document.activeElement).toBe(view.querySelector('h3'));
	});

	it('goes back to the Change or Add button in the Table view, and to the day after saving or removing', async () => {
		const { container } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.saveResponse : method === 'DELETE' ? hours.deleteResponse : hours.overview
		));
		showView(container, 'Table');
		const change = changeButton(container, '2026-12-02');
		expect(change.textContent).toBe('Change');
		change.click();
		buttonNamed(dialog(), 'Cancel').click();
		expect(document.activeElement).toBe(change);
		const add = container.querySelector('[data-clm-pioneer-add="2026-12"]');
		add.click();
		press('Escape');
		expect(document.activeElement).toBe(add);

		// Saved from the form: the day's card is drawn again and its Change button has the focus.
		add.click();
		type(dialog().querySelectorAll('input[type="text"]')[0], '2');
		type(dialog().querySelectorAll('input[type="text"]')[1], '30');
		buttonNamed(dialog(), 'Save').click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(document.activeElement).toBe(changeButton(container, hours.saveRequest.date));

		// Removed from its card: the month's heading has the focus.
		const remove = buttonNamed(container.querySelector(`[data-clm-pioneer-entry="${hours.deleteRequest.date}"]`), 'Remove');
		remove.click();
		remove.click();
		await vi.waitFor(() => expect(changeButton(container, hours.deleteRequest.date)).toBeNull());
		const heading = container.querySelector('.clm-pioneer-month h3');
		expect(heading.textContent).toBe('December 2026');
		expect(document.activeElement).toBe(heading);
	});
});

describe('Pioneer hours: the assignment on a day\'s card in the Table view', () => {
	const cardLines = (container, date) => [...container.querySelectorAll(`[data-clm-pioneer-entry="${date}"] > p`)].map((line) => line.textContent);

	it('shows the assignment under a day\'s credit, in the words the Android app uses', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		showView(container, 'Table');
		const ldc = hours.creditKinds.find((item) => item.kind === 'ldc').label;
		expect(ldc).toBe('LDC (construction or maintenance)');
		expect(ldc).toBe(hours.wording.creditKinds.ldc);
		// Times, then the assignment, then the note: the order of the Android card.
		expect(cardLines(container, '2026-12-05')).toEqual(['Credit 3 h', ldc, 'Kingdom Hall maintenance']);
		// No credit, no assignment line.
		expect(cardLines(container, '2026-12-02')).toEqual(['2 h']);
		container.querySelector('[data-clm-pioneer-month-open="2026-9"]').click();
		expect(cardLines(container, '2026-09-19')).toEqual(['3 h · Credit 1 h', hours.wording.creditKinds.assembly, 'Assembly hall cleaning']);
		expect(cardLines(container, '2026-09-05')).toEqual(['4 h']);
	});

	it('names an assignment a newer plugin sends by its label, and one it cannot read as Other approved assignment', async () => {
		const newer = clone(hours.overview);
		newer.creditKinds.push({ kind: 'relief', label: 'Disaster relief' });
		newer.months[3].entries[1].creditKind = 'relief';
		newer.months[0].entries[1].creditKind = 'not_offered';
		const { container } = await mount('pioneer-hours', () => clone(newer));
		showView(container, 'Table');
		expect(cardLines(container, '2026-12-05')[1]).toBe('Disaster relief');
		container.querySelector('[data-clm-pioneer-month-open="2026-9"]').click();
		expect(cardLines(container, '2026-09-19')[1]).toBe(hours.wording.creditKinds.other);
		expect(cardLines(container, '2026-09-19')[1]).toBe(pioneerCreditKindLabel('not_offered', parsePioneerHours(newer).creditKinds));
	});
});

describe('Pioneer hours: what the Remove button is called once it is armed', () => {
	afterEach(() => {
		vi.useRealTimers();
	});

	it('names the day, and after the first tap that a second one removes', () => {
		const names = pioneerRemoveNames('2026-12-05');
		expect(names).toEqual({
			name: 'Remove hours for 5 December 2026',
			armedName: 'Confirm remove hours for 5 December 2026. Tap again to remove.',
			armedStatus: 'Tap Confirm remove to remove the hours for 5 December 2026.',
		});
		// Each name starts with the words that show on the button, for voice control.
		expect(names.name.startsWith('Remove')).toBe(true);
		expect(names.armedName.startsWith('Confirm remove')).toBe(true);
	});

	const armsAndDisarms = (remove, status, calls) => {
		const names = pioneerRemoveNames('2026-12-02');
		expect(remove.textContent).toBe('Remove');
		expect(remove.getAttribute('aria-label')).toBe(names.name);
		expect(status.getAttribute('role')).toBe('status');
		expect(status.classList.contains('clm-sr-only')).toBe(true);
		expect(status.textContent).toBe('');
		remove.click();
		expect(remove.textContent).toBe('Confirm remove');
		expect(remove.getAttribute('aria-label')).toBe(names.armedName);
		expect(remove.getAttribute('aria-label')).toMatch(/again/);
		expect(status.textContent).toBe(names.armedStatus);
		// No timer takes the first tap back (WCAG 2.2.1).
		vi.advanceTimersByTime(300000);
		expect(remove.textContent).toBe('Confirm remove');
		expect(remove.getAttribute('aria-label')).toBe(names.armedName);
		expect(status.textContent).toBe(names.armedStatus);
		// The control beside it does, and it is not called Cancel.
		const back = remove.nextElementSibling;
		expect(back?.classList.contains('clm-ops-confirm-back')).toBe(true);
		expect(back?.textContent).toBe('Don’t remove');
		back.click();
		expect(remove.textContent).toBe('Remove');
		expect(remove.getAttribute('aria-label')).toBe(names.name);
		expect(remove.nextElementSibling?.classList.contains('clm-ops-confirm-back')).toBeFalsy();
		expect(status.textContent).toBe('Remove not confirmed.');
		// Armed again and the page hidden (the phone locks): it is not armed when they come back.
		remove.click();
		expect(remove.getAttribute('aria-label')).toBe(names.armedName);
		const hidden = vi.spyOn(remove.ownerDocument, 'visibilityState', 'get').mockReturnValue('hidden');
		remove.ownerDocument.dispatchEvent(new remove.ownerDocument.defaultView.Event('visibilitychange'));
		hidden.mockRestore();
		expect(remove.textContent).toBe('Remove');
		expect(remove.getAttribute('aria-label')).toBe(names.name);
		expect(status.textContent).toBe('');
		expect(calls).toHaveLength(1);
	};

	it('says so in the day\'s form', async () => {
		const { container, calls } = await mount('pioneer-hours', () => clone(hours.overview));
		vi.useFakeTimers();
		calendarDay(container, '2026-12-02').click();
		const form = dialog();
		// The Remove button's own line; the dialog's shared line for its other buttons is apart from it.
		const removeLine = '[role="status"]:not([data-clm-confirm-status])';
		armsAndDisarms(buttonNamed(form, 'Remove'), form.querySelector(removeLine), calls);
		// A new day has nothing to remove, and no line for it.
		buttonNamed(form, 'Cancel').click();
		calendarDay(container, '2026-12-08').click();
		expect(dialog().querySelector(removeLine)).toBeNull();
		expect(dialog().querySelectorAll('[role="status"][data-clm-confirm-status="1"]')).toHaveLength(1);
	});

	it('says so on the day\'s card in the Table view', async () => {
		const { container, calls } = await mount('pioneer-hours', () => clone(hours.overview));
		showView(container, 'Table');
		vi.useFakeTimers();
		const panel = container.querySelector('.clm-pioneer-month');
		const statuses = panel.querySelectorAll('[role="status"]');
		expect(statuses).toHaveLength(1);
		const remove = buttonNamed(panel.querySelector('[data-clm-pioneer-entry="2026-12-02"]'), 'Remove');
		armsAndDisarms(remove, statuses[0], calls);
		// The other day's button keeps its own name while this one is armed.
		remove.click();
		const other = buttonNamed(panel.querySelector('[data-clm-pioneer-entry="2026-12-05"]'), 'Remove');
		expect(other.getAttribute('aria-label')).toBe('Remove hours for 5 December 2026');
	});
});

describe('auxiliary pioneer application contract', () => {
	it('uses the wording both apps share', () => {
		for (const key of ['title', 'continuous', 'declaration', 'send', 'withdraw']) {
			expect(AUXILIARY_PIONEER_WORDING[key]).toBe(auxiliary.wording[key]);
		}
		expect(AUXILIARY_PIONEER_WORDING.statuses).toEqual(auxiliary.wording.statuses);
		expect(Object.keys(AUXILIARY_PIONEER_WORDING.statuses)).toEqual(auxiliary.statuses);
		for (const status of auxiliary.statuses) expect(auxiliaryStatusLabel(status)).toBe(auxiliary.wording.statuses[status]);
		expect(auxiliaryStatusLabel('paused')).toBe('');
	});

	it('says each reason in the server\'s words', () => {
		expect(auxiliaryReasonText('not_baptized')).toBe(auxiliary.refusals.notEligibleNotBaptized.body.message);
		expect(auxiliaryReasonText('already_pioneer')).toBe(auxiliary.refusals.notEligibleAlreadyPioneer.body.message);
		expect(auxiliaryReasonText('already_continuous')).toBe(auxiliary.refusals.notEligibleAlreadyContinuous.body.message);
		for (const reason of auxiliary.reasons) expect(auxiliaryReasonText(reason)).not.toBe(auxiliaryReasonText('other'));
		expect(auxiliaryReasonText('other')).toBe('You cannot apply to auxiliary pioneer now.');
	});

	it('reads every example of the form', () => {
		const form = parseAuxiliaryPioneerForm(auxiliary.form);
		expect(form.eligible).toBe(true);
		expect(form.reason).toBeNull();
		expect(form.openMonths).toEqual(auxiliary.form.openMonths);
		expect(form.applicantName).toBe('Anele Dube');
		expect(form.today).toBe(auxiliary.today);
		expect(form.applications).toEqual(auxiliary.form.applications);
		expect(parseAuxiliaryPioneerForm(auxiliary.formFirstWeek).openMonths).toHaveLength(2);
		for (const reason of auxiliary.reasons) {
			const refused = parseAuxiliaryPioneerForm(auxiliary.formNotEligible[reason]);
			expect(refused).toMatchObject({ eligible: false, reason, openMonths: [] });
		}
		for (const name of ['applyResponse', 'formWaiting', 'withdrawResponse', 'formApproved', 'formDeclined']) {
			expect(parseAuxiliaryPioneerForm(auxiliary[name]).applications).toEqual(auxiliary[name].applications);
		}
	});

	it('leaves out an application it cannot read and refuses a form that is not the contract', () => {
		const raw = clone(auxiliary.formWaiting);
		raw.applications[0].status = 'paused';
		expect(parseAuxiliaryPioneerForm(raw).applications.map((entry) => entry.id)).toEqual(['app-declined-nov']);
		expect(() => parseAuxiliaryPioneerForm({ ...auxiliary.form, contractVersion: 2 })).toThrow();
		expect(() => parseAuxiliaryPioneerForm({ ...auxiliary.form, openMonths: [{ year: 2027, month: 13 }] })).toThrow();
		expect(() => parseAuxiliaryPioneerForm({ ...auxiliary.form, today: 'today' })).toThrow();
	});

	it('builds exactly the body the server takes, and only with the declaration ticked', () => {
		const built = buildAuxiliaryPioneerApplication({ year: 2027, month: 1 }, true, true);
		expect(built).toEqual({ body: auxiliary.applyRequest });
		expect(Object.keys(built.body)).toEqual(auxiliary.routes.apply.bodyKeys);
		expect(buildAuxiliaryPioneerApplication({ year: 2027, month: 1 }, false, false).error)
			.toBe(auxiliary.refusals.declarationRequired.body.message);
		expect(buildAuxiliaryPioneerApplication(null, false, true).error).toBe('Choose the month.');
	});
});

describe('Application for auxiliary pioneer service section', () => {
	const declaration = (container) => [...container.querySelectorAll('.clm-ops-check')]
		.find((label) => label.textContent === auxiliary.wording.declaration).querySelector('input');
	const continuous = (container) => [...container.querySelectorAll('.clm-ops-check')]
		.find((label) => label.textContent === auxiliary.wording.continuous).querySelector('input');

	it('shows the form with the month, both ticks, the name and today\'s date', async () => {
		const { container, calls } = await mount('auxiliary-pioneer', () => clone(auxiliary.form));
		expect(calls).toEqual([{ method: 'GET', path: '/auxiliary-pioneer', options: {} }]);
		expect(container.querySelector('.clm-ops-heading').textContent).toBe(auxiliary.wording.title);
		const form = container.querySelector('[data-clm-auxiliary-form]');
		expect(form.textContent).toContain('Month: January 2027');
		expect(form.querySelector('input[type="radio"]')).toBeNull();
		expect(continuous(container).checked).toBe(false);
		expect(declaration(container).checked).toBe(false);
		expect(form.textContent).toContain('Name: Anele Dube');
		expect(form.textContent).toContain('Date: 13 December 2026');
		expect(buttonNamed(form, auxiliary.wording.send)).toBeDefined();
		// The earlier answer is listed below.
		const earlier = container.querySelector('[data-clm-auxiliary-application="app-declined-nov"]');
		expect(earlier.textContent).toContain('November 2026');
		expect(earlier.textContent).toContain('Not approved');
		expect(buttonNamed(earlier, auxiliary.wording.withdraw)).toBeUndefined();
	});

	it('does not send without the declaration', async () => {
		const { container, calls } = await mount('auxiliary-pioneer', () => clone(auxiliary.form));
		buttonNamed(container, auxiliary.wording.send).click();
		expect(container.querySelector('[data-clm-auxiliary-form] .clm-ops-error').textContent)
			.toBe(auxiliary.refusals.declarationRequired.body.message);
		expect(calls).toHaveLength(1);
	});

	it('sends exactly the contract\'s body and then shows the application as waiting', async () => {
		const { container, calls, said } = await mount('auxiliary-pioneer', ({ method }) => clone(
			method === 'POST' ? auxiliary.applyResponse : auxiliary.form
		));
		tick(continuous(container));
		tick(declaration(container));
		buttonNamed(container, auxiliary.wording.send).click();
		await vi.waitFor(() => expect(container.querySelector('[data-clm-auxiliary-form]')).toBeNull());
		expect(calls[1]).toEqual({ method: 'POST', path: '/auxiliary-pioneer', options: { body: auxiliary.applyRequest } });
		expect(said.at(-1)).toEqual({ text: 'Application sent. It is waiting for approval.', kind: 'success' });
		const sent = container.querySelector(`[data-clm-auxiliary-application="${auxiliary.applyResponse.application.id}"]`);
		expect(sent.textContent).toContain('January 2027');
		expect(sent.textContent).toContain(auxiliary.wording.statuses.open);
		expect(sent.textContent).toContain('Continuously, until further notice');
		expect(container.textContent).toContain('Your application is waiting for an answer.');
	});

	it('offers both months in the first week and asks which', async () => {
		const { container, calls } = await mount('auxiliary-pioneer', ({ method }) => clone(
			method === 'POST' ? auxiliary.applyResponse : auxiliary.formFirstWeek
		));
		const radios = [...container.querySelectorAll('input[type="radio"]')];
		expect(radios.map((radio) => radio.parentElement.textContent)).toEqual(['December 2026', 'January 2027']);
		tick(declaration(container));
		buttonNamed(container, auxiliary.wording.send).click();
		expect(container.querySelector('[data-clm-auxiliary-form] .clm-ops-error').textContent).toBe('Choose the month.');
		expect(calls).toHaveLength(1);
		radios[0].checked = true;
		buttonNamed(container, auxiliary.wording.send).click();
		await vi.waitFor(() => expect(calls).toHaveLength(2));
		expect(calls[1].options.body).toEqual({ year: 2026, month: 12, continuous: false, declared: true });
	});

	it('names the application to withdraw, and after the first tap that a second one withdraws it', async () => {
		const status = document.createElement('p');
		const names = auxiliaryWithdrawNames('January 2027', status);
		expect(names).toEqual({
			name: 'Withdraw the application for January 2027',
			armedName: 'Confirm withdraw the application for January 2027. Tap again to withdraw.',
			armedStatus: 'Tap Confirm withdraw to withdraw the application for January 2027.',
			status,
		});
		// Each name starts with the words that show on the button, for voice control.
		expect(names.name.startsWith(auxiliary.wording.withdraw)).toBe(true);
		expect(names.armedName.startsWith('Confirm withdraw')).toBe(true);

		const { container, calls } = await mount('auxiliary-pioneer', () => clone(auxiliary.formWaiting));
		vi.useFakeTimers();
		try {
			const card = container.querySelector(`[data-clm-auxiliary-application="${auxiliary.withdrawResponse.application.id}"]`);
			const withdraw = buttonNamed(card, auxiliary.wording.withdraw);
			const said = card.querySelector('[role="status"]');
			expect(said.classList.contains('clm-sr-only')).toBe(true);
			expect(withdraw.getAttribute('aria-label')).toBe(names.name);
			expect(said.textContent).toBe('');
			withdraw.click();
			expect(withdraw.textContent).toBe('Confirm withdraw');
			expect(withdraw.getAttribute('aria-label')).toBe(names.armedName);
			expect(withdraw.getAttribute('aria-label')).toMatch(/again/);
			expect(said.textContent).toBe(names.armedStatus);
			// No timer takes the first tap back (WCAG 2.2.1), and nothing was sent.
			vi.advanceTimersByTime(300000);
			expect(withdraw.textContent).toBe('Confirm withdraw');
			expect(withdraw.getAttribute('aria-label')).toBe(names.armedName);
			expect(said.textContent).toBe(names.armedStatus);
			// The control beside it does, and it is not called Cancel.
			const back = withdraw.nextElementSibling;
			expect(back?.classList.contains('clm-ops-confirm-back')).toBe(true);
			expect(back?.textContent).toBe('Don’t withdraw');
			back.click();
			expect(withdraw.textContent).toBe(auxiliary.wording.withdraw);
			expect(withdraw.getAttribute('aria-label')).toBe(names.name);
			expect(withdraw.nextElementSibling?.classList.contains('clm-ops-confirm-back')).toBeFalsy();
			expect(said.textContent).toBe(`${auxiliary.wording.withdraw} not confirmed.`);
			expect(calls).toHaveLength(1);
		} finally {
			vi.useRealTimers();
		}
	});

	it('withdraws a waiting application only on the second tap', async () => {
		const { container, calls, said } = await mount('auxiliary-pioneer', ({ method }) => clone(
			method === 'POST' ? auxiliary.withdrawResponse : auxiliary.formWaiting
		));
		const id = auxiliary.withdrawResponse.application.id;
		const withdraw = buttonNamed(container.querySelector(`[data-clm-auxiliary-application="${id}"]`), auxiliary.wording.withdraw);
		expect(withdraw.getAttribute('aria-label')).toBe('Withdraw the application for January 2027');
		withdraw.click();
		expect(withdraw.textContent).toBe('Confirm withdraw');
		expect(withdraw.getAttribute('aria-label')).toBe('Confirm withdraw the application for January 2027. Tap again to withdraw.');
		expect(calls).toHaveLength(1);
		withdraw.click();
		await vi.waitFor(() => expect(container.querySelector('[data-clm-auxiliary-form]')).not.toBeNull());
		expect(calls[1]).toEqual({ method: 'POST', path: `/auxiliary-pioneer/${id}/withdraw`, options: { body: {} } });
		expect(said.at(-1).text).toBe('Application withdrawn.');
		expect(container.querySelector(`[data-clm-auxiliary-application="${id}"]`).textContent).toContain(auxiliary.wording.statuses.withdrawn);
	});

	it('says why someone cannot apply and offers no form', async () => {
		for (const reason of auxiliary.reasons) {
			const { container } = await mount('auxiliary-pioneer', () => clone(auxiliary.formNotEligible[reason]));
			expect(container.querySelector('[data-clm-auxiliary-form]')).toBeNull();
			expect(container.textContent).toContain(auxiliaryReasonText(reason));
			document.body.replaceChildren();
		}
		const approved = await mount('auxiliary-pioneer', () => clone(auxiliary.formApproved));
		expect(approved.container.textContent).toContain(auxiliary.wording.statuses.approved);
		expect(approved.container.querySelector('[data-clm-auxiliary-form]')).toBeNull();
	});

	it('offers no month, and promises none, once WordPress leaves the month out', async () => {
		// Approved already, or applied for three times: eligible, with no month offered.
		const { container } = await mount('auxiliary-pioneer', () => clone(auxiliary.formApproved));
		expect(auxiliary.formApproved.eligible).toBe(true);
		expect(auxiliary.formApproved.openMonths).toEqual([]);
		expect(container.querySelector('[data-clm-auxiliary-form]')).toBeNull();
		expect(container.textContent).toContain('There is no month you can apply for right now.');
		expect(container.textContent).not.toContain('You can apply for next month');
		// The months offered are WordPress's, never worked out from the applications listed:
		// a month whose applications were all withdrawn or declined is still not offered.
		const capped = clone(auxiliary.formDeclined);
		capped.openMonths = [];
		const second = await mount('auxiliary-pioneer', () => capped);
		expect(second.container.querySelector('[data-clm-auxiliary-form]')).toBeNull();
		expect(opsSource).not.toMatch(/openMonths\s*=(?!=)/);
	});

	it('shows the server\'s words and the form as it is now when the month was applied for too often', async () => {
		expect(auxiliary.limits.maxPerMonth).toBe(3);
		let posted = false;
		const { container, calls } = await mount('auxiliary-pioneer', ({ method }) => {
			if (method === 'POST') {
				posted = true;
				throw refusal(auxiliary.refusals.tooMany);
			}
			// Read again, WordPress no longer offers the month.
			return posted ? { ...clone(auxiliary.formDeclined), openMonths: [] } : clone(auxiliary.form);
		});
		tick(declaration(container));
		buttonNamed(container, auxiliary.wording.send).click();
		await vi.waitFor(() => expect(container.querySelector('.clm-ops-error').hidden).toBe(false));
		expect(container.querySelector('.clm-ops-error').textContent).toBe('You have applied for this month too many times. Speak to the secretary.');
		expect(container.querySelector('.clm-ops-error').textContent).toBe(auxiliary.refusals.tooMany.body.message);
		expect(calls.filter((call) => call.method === 'GET')).toHaveLength(2);
		expect(container.querySelector('[data-clm-auxiliary-form]')).toBeNull();
	});

	it('shows the form as it is now, and the server\'s words, when the month closed meanwhile', async () => {
		let posted = false;
		const { container } = await mount('auxiliary-pioneer', ({ method }) => {
			if (method === 'POST') {
				posted = true;
				throw refusal(auxiliary.refusals.monthClosed);
			}
			return clone(posted ? auxiliary.formWaiting : auxiliary.form);
		});
		tick(declaration(container));
		buttonNamed(container, auxiliary.wording.send).click();
		await vi.waitFor(() => expect(container.querySelector('.clm-ops-error').hidden).toBe(false));
		expect(container.querySelector('.clm-ops-error').textContent).toBe(auxiliary.refusals.monthClosed.body.message);
		expect(container.querySelector('[data-clm-auxiliary-form]')).toBeNull();
	});

	it('asks for an update when the plugin has no such route', async () => {
		const { container } = await mount('auxiliary-pioneer', () => {
			throw Object.assign(new Error('No route was found matching the URL and request method.'), { status: 404, code: 'rest_no_route' });
		});
		expect(container.querySelector('.clm-ops-error').textContent).toBe('Update the WordPress plugin to apply from this web app.');
	});
});

describe('an approved auxiliary pioneer month in the Field service list', () => {
	const row = (overrides = {}) => ({ ...clone(auxiliary.fieldServiceRow), ...overrides });
	const answer = (reports) => ({ month: 1, year: 2027, groups: [{ id: 2, label: 'Group 2' }], reports });
	const mountList = async (reports) => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		const calls = [];
		await renderOpsSection('field-service', container, {
			scopes: ['field-service:read', 'field-service:write'],
			profile: {},
			request: vi.fn(async (method, path, options) => {
				calls.push({ method, path, options });
				return method === 'GET' ? answer(reports) : { saved: 1, cleared: 0 };
			}),
			requestPdf: vi.fn(),
			helpers: {},
		});
		await vi.waitFor(() => expect(container.querySelector('.clm-ops-list .clm-ops-card')).not.toBeNull());
		return { container, calls };
	};
	const auxiliaryBox = (card) => [...card.querySelectorAll('.clm-ops-check')]
		.find((label) => label.textContent === 'Auxiliary pioneer').querySelector('input');
	const ministryBox = (card) => [...card.querySelectorAll('.clm-ops-check')]
		.find((label) => label.textContent === 'Shared in the ministry').querySelector('input');

	it('ticks Auxiliary pioneer for a row with no saved report, and sends nothing for a row nobody touched', async () => {
		const { container, calls } = await mountList([row()]);
		const card = container.querySelector('.clm-ops-list .clm-ops-card');
		expect(auxiliaryBox(card).checked).toBe(true);
		expect(card.textContent).toContain('Approved as an auxiliary pioneer for this month.');
		const save = buttonNamed(container, 'Save reports');
		save.click();
		save.click();
		expect(container.querySelector('.clm-ops-error').textContent).toContain('Nothing to save');
		expect(calls.filter((call) => call.method === 'PUT')).toHaveLength(0);
	});

	it('sends the tick with the report once the row is filled in', async () => {
		const { container, calls } = await mountList([row()]);
		const card = container.querySelector('.clm-ops-list .clm-ops-card');
		tick(ministryBox(card));
		const save = buttonNamed(container, 'Save reports');
		save.click();
		save.click();
		await vi.waitFor(() => expect(calls.some((call) => call.method === 'PUT')).toBe(true));
		const sent = calls.find((call) => call.method === 'PUT').options.body.reports;
		expect(sent).toEqual([{
			participantId: 'p-anele', groupId: 2, ministry: true, bibleStudies: 0, hours: null, pioneerAux: true, remarks: '', clear: false, expectedUpdatedAt: null,
		}]);
	});

	it('leaves the tick as the saved report says, and never ticks it for a pioneer or without the flag', async () => {
		const { container } = await mountList([
			row({ id: 'report-1', ministry: true }),
			row({ participantId: 'p-ruth', pioneerStatus: 'regular' }),
			row({ participantId: 'p-plain', auxiliaryApproved: undefined }),
		]);
		const cards = [...container.querySelectorAll('.clm-ops-list .clm-ops-card')];
		expect(cards.map((card) => auxiliaryBox(card).checked)).toEqual([false, false, false]);
		expect(container.textContent).not.toContain('Approved as an auxiliary pioneer');
	});

	it('counts an unticked approved row as changed, but not as a report to save', () => {
		const loaded = { ministry: false, pioneerAux: true, bibleStudies: 0, hours: '', remarks: '' };
		expect(reportUnchanged(loaded, { ministry: false, pioneerAux: true, bibleStudies: '', hours: '', remarks: '' })).toBe(true);
		expect(reportUnchanged(loaded, { ministry: false, pioneerAux: false, bibleStudies: '', hours: '', remarks: '' })).toBe(false);
	});
});

describe('auxiliary pioneer hours contract', () => {
	it('reads the auxiliary answer: no year goal, no credit, and every month says whether it is approved', () => {
		const year = parsePioneerHours(clone(hours.auxiliaryOverview));
		expect(year.eligible).toBe(true);
		expect(year.mode).toBe('auxiliary');
		expect(year.yearGoalHours).toBeNull();
		expect(year.allowCredit).toBe(false);
		expect(year.monthGoalHours).toBe(hours.limits.auxiliaryMonthGoalHours);
		expect(year.monthGoalOptions).toEqual(hours.limits.auxiliaryMonthGoalOptions);
		expect(year.months.filter((month) => month.approved).map((month) => `${month.year}-${month.month}`)).toEqual(['2026-12', '2027-4']);
		expect(year.months.every((month) => typeof month.approved === 'boolean')).toBe(true);
		expect(year.months.some((month) => 'readOnly' in month)).toBe(false);
		// A regular pioneer's answer is read as before: no mode key, the year goal, credit.
		const regular = parsePioneerHours(clone(hours.overview));
		expect('mode' in hours.overview).toBe(false);
		expect(regular.mode).toBe('regular');
		expect(regular.allowCredit).toBe(true);
		expect(regular.monthGoalOptions).toEqual([]);
		// An auxiliary answer whose month does not say approved is not the contract.
		const broken = clone(hours.auxiliaryOverview);
		delete broken.months[0].approved;
		expect(() => parsePioneerHours(broken)).toThrow();
	});

	it('reads a read-only month: not approved, with its days, and shown', () => {
		const year = parsePioneerHours(clone(hours.auxiliaryReadOnlyOverview));
		const november = year.months[2];
		const december = year.months[3];
		expect(november.approved).toBe(true);
		expect('readOnly' in november).toBe(false);
		expect(december).toEqual(hours.auxiliaryReadOnlyOverview.months[3]);
		expect(december.approved).toBe(false);
		expect(december.readOnly).toBe(true);
		expect(december.entries).toHaveLength(1);
		expect(year.months.filter((month) => pioneerMonthShown(year, month))).toEqual([november, december]);
		expect(year.totalMinutes).toBe(november.minutes + december.minutes);
		// It opens on today's month, read-only or not, and a regular pioneer's months are all shown.
		expect(pioneerCalendarStart(year)).toBe(3);
		const regular = parsePioneerHours(clone(hours.overview));
		expect(regular.months.every((month) => pioneerMonthShown(regular, month))).toBe(true);
		// Once its last day is removed the month is no longer shown.
		const gone = parsePioneerHoursChange(clone(hours.auxiliaryReadOnlyDeleteResponse)).month;
		expect(pioneerMonthShown(year, gone)).toBe(false);
	});

	it('treats a mode it does not know as not available, without an error', () => {
		for (const mode of ['special', '', 'AUXILIARY', 7, null]) {
			const answer = { ...clone(hours.auxiliaryOverview), mode };
			expect(parsePioneerHours(answer)).toEqual({ eligible: false, unknownMode: true });
		}
	});

	it('asks with auxiliary=1 only when GET me said pioneerHoursAuxiliary', () => {
		expect(hours.routes.read.query).toEqual(['serviceYear', 'auxiliary', 'totals']);
		expect(hours.meAuxiliary.pioneerHoursAuxiliary).toBe(true);
		expect('pioneerHours' in hours.meAuxiliary).toBe(false);
		expect(pioneerHoursQuery(null, true)).toEqual(hours.auxiliaryReadRequest.query);
		expect(pioneerHoursQuery(2026, true)).toEqual({ serviceYear: '2026', auxiliary: '1' });
		expect(pioneerHoursQuery(null, false)).toEqual({});
		expect(pioneerHoursQuery(2026, false)).toEqual({ serviceYear: '2026' });
		for (const loose of [undefined, null, 1, '1', 'true']) expect(pioneerHoursQuery(null, loose)).toEqual({});
	});

	it('uses the words both apps share for a day with no time and for a read-only month', () => {
		expect(PIONEER_HOURS_AUXILIARY_WORDING).toEqual(hours.auxiliaryWording);
		expect(hours.refusals.emptyAuxiliary.body.message).toBe(hours.auxiliaryWording.emptyDay);
		expect(hours.auxiliaryWording.emptyDay).not.toMatch(/credit/i);
	});

	it('refuses, before sending, a month that is not approved, credit hours and a day with no time', () => {
		const data = parsePioneerHours(clone(hours.auxiliaryOverview));
		const draft = (fields) => buildPioneerHoursEntry({
			date: '2026-12-06', hours: '', minutes: '', creditHours: '', creditMinutes: '', note: '', ...fields,
		}, data.today, data.serviceYear, data);
		expect(draft({ date: '2026-11-05', hours: '2' }).error).toBe(hours.refusals.monthNotApproved.body.message);
		expect(draft({ hours: '1', creditHours: '1' }).error).toBe(hours.refusals.creditNotAllowed.body.message);
		// The sentence does not ask for credit hours, which an auxiliary pioneer cannot enter.
		expect(draft({}).error).toBe(hours.refusals.emptyAuxiliary.body.message);
		const { date, body } = hours.auxiliarySaveRequest;
		expect(draft({ date, hours: '1', minutes: '30', note: body.note })).toEqual({ date, body });
		// A read-only month takes no new day and no changed one.
		const readOnly = parsePioneerHours(clone(hours.auxiliaryReadOnlyOverview));
		for (const refused of hours.auxiliaryReadOnlyRefused.filter((entry) => entry.route === 'save')) {
			expect(buildPioneerHoursEntry({ date: refused.date, hours: '1', minutes: '', creditHours: '', creditMinutes: '', note: '' },
				readOnly.today, readOnly.serviceYear, readOnly).error).toBe(hours.refusals[refused.refusal].body.message);
		}
		// A regular pioneer's sentence is unchanged.
		const regular = parsePioneerHours(clone(hours.overview));
		expect(buildPioneerHoursEntry({ date: '2026-12-06', hours: '', minutes: '', creditHours: '', creditMinutes: '', note: '' },
			regular.today, regular.serviceYear, regular).error).toBe(hours.refusals.empty.body.message);
	});
});

describe('Pioneer hours for an auxiliary pioneer', () => {
	const auxiliaryCtx = { pioneerHoursAuxiliary: true };
	const reads = (calls) => calls.filter((call) => call.method === 'GET');
	const puts = (calls) => calls.filter((call) => call.method === 'PUT');
	const goalGroups = (container) => [...container.querySelectorAll('[data-clm-pioneer-goal]')];
	const goalButton = (container, name) => buttonNamed(goalGroups(container)[0], name);
	const pressed = (container) => goalGroups(container).map((group) => [...group.querySelectorAll('button')]
		.filter((button) => button.getAttribute('aria-pressed') === 'true').map((button) => button.textContent));
	const summary = (container) => container.querySelector('.clm-pioneer-summary');
	const alertText = (container) => {
		const alert = container.querySelector('.clm-ops-section > [role="alert"]');
		return alert.hidden ? '' : alert.textContent;
	};
	/** A promise the test settles when it wants the answer to arrive. */
	const held = () => {
		let resolve;
		let reject;
		const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
		return { promise, resolve, reject };
	};

	it('asks for the auxiliary answer with auxiliary=1, and never for a regular pioneer', async () => {
		const asked = await mount('pioneer-hours', ({ options }) => clone(
			options.query.auxiliary === '1' ? hours.auxiliaryOverview : hours.olderClients.readWithoutAuxiliary
		), auxiliaryCtx);
		expect(asked.calls[0]).toEqual({ method: 'GET', path: '/pioneer-hours', options: hours.auxiliaryReadRequest });
		expect(summary(asked.container).textContent).toContain('December 2026');
		// The page in front again reads with it too.
		document.dispatchEvent(new Event('visibilitychange'));
		await vi.waitFor(() => expect(reads(asked.calls)).toHaveLength(2));
		expect(asked.calls[1].options).toEqual(hours.auxiliaryReadRequest);

		// Without the shell's word nothing is added, and WordPress answers as it always did.
		const onNotEligible = vi.fn();
		const plain = await mount('pioneer-hours', ({ options }) => clone(
			options.query.auxiliary === '1' ? hours.auxiliaryOverview : hours.olderClients.readWithoutAuxiliary
		), { onNotEligible });
		expect(plain.calls[0].options).toEqual({ query: {} });
		expect(onNotEligible).toHaveBeenCalledTimes(1);
		const regular = await mount('pioneer-hours', () => clone(hours.overview));
		buttonNamed(regular.container, 'Last service year').click();
		await vi.waitFor(() => expect(regular.calls).toHaveLength(2));
		expect(regular.calls.map((call) => call.options)).toEqual([{ query: {} }, { query: { serviceYear: '2026' } }]);
	});

	it('says Pioneer hours is not available, with no error, for a mode it does not know', async () => {
		const onNotEligible = vi.fn();
		const { container } = await mount('pioneer-hours', () => ({ ...clone(hours.auxiliaryOverview), mode: 'special' }), {
			...auxiliaryCtx, onNotEligible,
		});
		expect(onNotEligible).toHaveBeenCalledTimes(1);
		expect(container.querySelector('.clm-ops-readonly-title').textContent).toBe('Not available');
		expect(container.querySelector('.clm-ops-readonly-message').textContent).toMatch(/cannot be shown in this version/);
		expect(alertText(container)).toBe('');
		expect(container.querySelector('table')).toBeNull();
		expect(buttonNamed(container, 'Try again')).toBeUndefined();
	});

	it('shows the month, its goal and only the approved months, with no credit anywhere', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.auxiliaryOverview), auxiliaryCtx);
		expect([...container.querySelectorAll('.clm-pioneer-views button')].map((button) => button.textContent)).toEqual(['Calendar', 'Table']);
		expect(summary(container).querySelector('h3').textContent).toBe('December 2026');
		expect(summary(container).textContent).toContain('6 h of 15 hours');
		expect(summary(container).textContent).toContain('9 h to go');
		expect(container.textContent).not.toContain('of 600 hours');
		expect(pressed(container)).toEqual([['15 hours']]);
		expect(goalGroups(container)[0].getAttribute('aria-label')).toBe('Goal for December 2026');

		calendarDay(container, '2026-12-05').click();
		expect(dialog().textContent).not.toContain('Credit');
		// A day with no time: the sentence does not mention credit hours.
		type(dialog().querySelectorAll('input[type="text"]')[0], '');
		buttonNamed(dialog(), 'Save').click();
		expect(dialog().querySelector('.clm-ops-error').textContent).toBe(hours.auxiliaryWording.emptyDay);
		buttonNamed(dialog(), 'Cancel').click();

		showView(container, 'Table');
		const tableText = container.querySelector('.clm-pioneer-table').textContent;
		expect(tableText).toContain('December 2026');
		expect(tableText).toContain('April 2027');
		expect(tableText).not.toContain('November 2026');
		expect(tableText).toContain('Goal');
		expect(tableText).not.toContain('Credit');
		expect(tableText).not.toContain('Total');
	});

	it('saves and removes a day with the contract\'s requests', async () => {
		const { container, calls } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? hours.auxiliarySaveResponse : method === 'DELETE' ? hours.auxiliaryDeleteResponse : hours.auxiliaryOverview
		), auxiliaryCtx);
		const { date, body } = hours.auxiliarySaveRequest;
		calendarDay(container, date).click();
		type(dialog().querySelectorAll('input[type="text"]')[0], '1');
		type(dialog().querySelectorAll('input[type="text"]')[1], '30');
		type(dialog().querySelectorAll('input[type="text"]')[2], body.note);
		buttonNamed(dialog(), 'Save').click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		// No query on a write: only the read asks with auxiliary=1.
		expect(calls[1]).toEqual({ method: 'PUT', path: `/pioneer-hours/${date}`, options: { body } });
		expect(summary(container).textContent).toContain('7 h 30 min of 15 hours');
		calendarDay(container, hours.auxiliaryDeleteRequest.date).click();
		const remove = buttonNamed(dialog(), 'Remove');
		remove.click();
		remove.click();
		await vi.waitFor(() => expect(dialog()).toBeNull());
		expect(calls[2]).toEqual({ method: 'DELETE', path: `/pioneer-hours/${hours.auxiliaryDeleteRequest.date}`, options: {} });
		expect(summary(container).textContent).toContain('0 h of 15 hours');
	});

	describe('the goal choice', () => {
		const goalAnswers = (onGoal) => ({ method, path }) => {
			if (method === 'PUT' && path.startsWith('/pioneer-hours/goal/')) return onGoal();
			if (method === 'PUT') return clone(hours.auxiliarySaveResponse);
			return clone(hours.auxiliaryOverview);
		};

		it('marks nothing before WordPress answers, takes one change at a time, and gives the focus back', async () => {
			const answer = held();
			const { container, calls, said } = await mount('pioneer-hours', goalAnswers(() => answer.promise), auxiliaryCtx);
			const group = goalGroups(container)[0];
			goalButton(container, '30 hours').focus();
			goalButton(container, '30 hours').click();
			expect(puts(calls)).toHaveLength(1);
			const { period, body } = hours.auxiliarySaveGoalRequest;
			expect(puts(calls)[0]).toEqual({ method: 'PUT', path: `/pioneer-hours/goal/${period}`, options: { body } });
			// Still the stored goal, and the choice says it is waiting. No button is disabled.
			expect(pressed(container)).toEqual([['15 hours']]);
			expect(summary(container).textContent).toContain('6 h of 15 hours');
			expect(group.getAttribute('aria-busy')).toBe('true');
			expect([...group.querySelectorAll('button')].map((button) => [button.disabled, button.getAttribute('aria-disabled')]))
				.toEqual([[false, 'true'], [false, 'true']]);
			// Taps while it is on its way do nothing.
			goalButton(container, '15 hours').click();
			goalButton(container, '30 hours').click();
			expect(puts(calls)).toHaveLength(1);
			expect(pressed(container)).toEqual([['15 hours']]);

			answer.resolve(clone(hours.auxiliarySaveGoalResponse));
			await vi.waitFor(() => expect(pressed(container)).toEqual([['30 hours']]));
			expect(summary(container).textContent).toContain('6 h of 30 hours');
			expect(said.at(-1)).toEqual({ text: 'Goal set to 30 hours for December 2026.', kind: 'success' });
			const again = goalGroups(container)[0];
			expect(again).not.toBe(group);
			expect(again.hasAttribute('aria-busy')).toBe(false);
			expect(document.activeElement).toBe(goalButton(container, '30 hours'));
			// The goal now stored is the one that does nothing; the other can be chosen.
			goalButton(container, '30 hours').click();
			expect(puts(calls)).toHaveLength(1);
		});

		it('leaves the calendar and the focus where they are when its answer arrives after another month was opened', async () => {
			const answer = held();
			const { container, said } = await mount('pioneer-hours', goalAnswers(() => answer.promise), auxiliaryCtx);
			const nextButton = () => container.querySelector('[data-clm-pioneer-calendar="next"]');
			const title = () => container.querySelector('.clm-pioneer-calendar-title').textContent;
			goalButton(container, '30 hours').click();
			// On to April while December's goal is on its way.
			nextButton().focus();
			nextButton().click();
			expect(title()).toBe('April 2027');

			answer.resolve(clone(hours.auxiliarySaveGoalResponse));
			await vi.waitFor(() => expect(said.at(-1)).toEqual({ text: 'Goal set to 30 hours for December 2026.', kind: 'success' }));
			// Still April, and Next still has the focus; the choice can be used again.
			expect(title()).toBe('April 2027');
			expect(summary(container).querySelector('h3').textContent).toBe('April 2027');
			expect(goalGroups(container)[0].getAttribute('aria-label')).toBe('Goal for April 2027');
			expect(goalGroups(container)[0].hasAttribute('aria-busy')).toBe(false);
			expect(document.activeElement).toBe(nextButton());
			// December holds the new goal when it is opened again.
			container.querySelector('[data-clm-pioneer-calendar="previous"]').click();
			expect(title()).toBe('December 2026');
			expect(pressed(container)).toEqual([['30 hours']]);
			expect(summary(container).textContent).toContain('6 h of 30 hours');
		});

		it('leaves the Table view on the month opened meanwhile when its answer arrives', async () => {
			const answer = held();
			const { container, said } = await mount('pioneer-hours', goalAnswers(() => answer.promise), auxiliaryCtx);
			const monthButton = (key) => container.querySelector(`[data-clm-pioneer-month-open="${key}"]`);
			showView(container, 'Table');
			goalButton(container, '30 hours').click();
			monthButton('2027-4').click();
			expect(document.activeElement).toBe(container.querySelector('.clm-pioneer-month h3'));

			answer.resolve(clone(hours.auxiliarySaveGoalResponse));
			await vi.waitFor(() => expect(said.at(-1)).toEqual({ text: 'Goal set to 30 hours for December 2026.', kind: 'success' }));
			// April's panel is still the open one, and its heading still has the focus.
			expect(container.querySelector('[data-clm-pioneer-view]').getAttribute('data-clm-pioneer-view')).toBe('table');
			expect(monthButton('2027-4').getAttribute('aria-expanded')).toBe('true');
			expect(monthButton('2026-12').getAttribute('aria-expanded')).toBe('false');
			expect(summary(container).querySelector('h3').textContent).toBe('April 2027');
			expect(goalGroups(container)[0].getAttribute('aria-label')).toBe('Goal for April 2027');
			expect(document.activeElement).toBe(container.querySelector('.clm-pioneer-month h3'));
			monthButton('2026-12').click();
			expect(pressed(container)).toEqual([['30 hours']]);
		});

		it('keeps the stored goal and says so when the change fails, and the same goal can be tried again', async () => {
			let attempts = 0;
			const { container, calls } = await mount('pioneer-hours', goalAnswers(() => {
				attempts += 1;
				if (attempts === 1) throw new Error('You appear to be offline.');
				return clone(hours.auxiliarySaveGoalResponse);
			}), auxiliaryCtx);
			const group = goalGroups(container)[0];
			const thirty = goalButton(container, '30 hours');
			thirty.focus();
			thirty.click();
			await vi.waitFor(() => expect(alertText(container)).toContain('You appear to be offline.'));
			expect(pressed(container)).toEqual([['15 hours']]);
			expect(summary(container).textContent).toContain('6 h of 15 hours');
			// Nothing was drawn again: the button tapped is still there, with the focus, and takes a tap.
			expect(goalGroups(container)[0]).toBe(group);
			expect(group.hasAttribute('aria-busy')).toBe(false);
			expect(thirty.hasAttribute('aria-disabled')).toBe(false);
			expect(document.activeElement).toBe(thirty);
			expect(reads(calls)).toHaveLength(1);
			thirty.click();
			expect(puts(calls)).toHaveLength(2);
			await vi.waitFor(() => expect(pressed(container)).toEqual([['30 hours']]));
			expect(alertText(container)).toBe('');
		});

		it('drops an answer that the page has moved on from, and reads the year again', async () => {
			const answer = held();
			const afterBoth = clone(hours.auxiliaryOverview);
			afterBoth.months[3] = { ...clone(hours.auxiliarySaveResponse.month), goalHours: 30 };
			afterBoth.totalMinutes = hours.auxiliarySaveResponse.totalMinutes;
			let gets = 0;
			const { container, calls } = await mount('pioneer-hours', ({ method, path }) => {
				if (method === 'PUT' && path.startsWith('/pioneer-hours/goal/')) return answer.promise;
				if (method === 'PUT') return clone(hours.auxiliarySaveResponse);
				gets += 1;
				return clone(gets === 1 ? hours.auxiliaryOverview : afterBoth);
			}, auxiliaryCtx);
			goalButton(container, '30 hours').click();
			// A day is saved while the goal is on its way: its answer is newer than the goal's.
			calendarDay(container, hours.auxiliarySaveRequest.date).click();
			type(dialog().querySelectorAll('input[type="text"]')[0], '1');
			type(dialog().querySelectorAll('input[type="text"]')[1], '30');
			buttonNamed(dialog(), 'Save').click();
			await vi.waitFor(() => expect(summary(container).textContent).toContain('7 h 30 min of 15 hours'));
			// The switcher drawn meanwhile still waits.
			expect(goalGroups(container)[0].getAttribute('aria-busy')).toBe('true');

			// The goal's answer holds December without the new day: it is not shown.
			answer.resolve(clone(hours.auxiliarySaveGoalResponse));
			await vi.waitFor(() => expect(reads(calls)).toHaveLength(2));
			expect(reads(calls)[1].options).toEqual(hours.auxiliaryReadRequest);
			await vi.waitFor(() => expect(summary(container).textContent).toContain('7 h 30 min of 30 hours'));
			expect(container.textContent).not.toContain('6 h of 30 hours');
			expect(pressed(container)).toEqual([['30 hours']]);
			expect(goalGroups(container)[0].hasAttribute('aria-busy')).toBe(false);
		});
	});

	it('keeps the focus on Previous and Next, and moves the summary with the calendar', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.auxiliaryOverview), auxiliaryCtx);
		const next = container.querySelector('[data-clm-pioneer-calendar="next"]');
		const previous = container.querySelector('[data-clm-pioneer-calendar="previous"]');
		const title = container.querySelector('.clm-pioneer-calendar-title');
		const host = summary(container);
		const views = container.querySelector('.clm-pioneer-views');
		expect(title.textContent).toBe('December 2026');
		next.focus();
		next.click();
		// The same buttons, still on the page and still with the focus: only the grid and the summary were drawn again.
		expect(next.isConnected).toBe(true);
		expect(document.activeElement).toBe(next);
		expect(container.querySelector('[data-clm-pioneer-calendar="next"]')).toBe(next);
		expect(summary(container)).toBe(host);
		expect(container.querySelector('.clm-pioneer-views')).toBe(views);
		expect(title.textContent).toBe('April 2027');
		expect(host.querySelector('h3').textContent).toBe('April 2027');
		expect(host.textContent).toContain('0 h of 30 hours');
		expect(goalGroups(container)).toHaveLength(1);
		expect(goalGroups(container)[0].getAttribute('aria-label')).toBe('Goal for April 2027');
		expect(pressed(container)).toEqual([['30 hours']]);
		// April is the last approved month.
		expect(next.getAttribute('aria-disabled')).toBe('true');
		previous.focus();
		previous.click();
		expect(document.activeElement).toBe(previous);
		expect(previous.isConnected).toBe(true);
		expect(title.textContent).toBe('December 2026');
		expect(host.querySelector('h3').textContent).toBe('December 2026');
		expect(pressed(container)).toEqual([['15 hours']]);
	});

	it('shows one goal choice in the Table view, and a summary that follows the month opened', async () => {
		const answer = clone(hours.auxiliarySaveGoalResponse);
		const { container, calls } = await mount('pioneer-hours', ({ method }) => clone(
			method === 'PUT' ? answer : hours.auxiliaryOverview
		), auxiliaryCtx);
		// Calendar: the choice is in the summary.
		expect(goalGroups(container)).toHaveLength(1);
		expect(summary(container).contains(goalGroups(container)[0])).toBe(true);

		showView(container, 'Table');
		const panel = container.querySelector('.clm-pioneer-month');
		expect(summary(container).querySelector('h3').textContent).toBe('December 2026');
		expect(goalGroups(container)).toHaveLength(1);
		expect(panel.contains(goalGroups(container)[0])).toBe(true);
		expect(goalGroups(container)[0].getAttribute('data-clm-pioneer-goal')).toBe('2026-12');

		const april = container.querySelector('[data-clm-pioneer-month-open="2027-4"]');
		april.click();
		expect(summary(container).querySelector('h3').textContent).toBe('April 2027');
		expect(summary(container).textContent).toContain('0 h of 30 hours');
		expect(summary(container).textContent).not.toContain('December 2026');
		expect(goalGroups(container)).toHaveLength(1);
		expect(panel.contains(goalGroups(container)[0])).toBe(true);
		expect(goalGroups(container)[0].getAttribute('aria-label')).toBe('Goal for April 2027');
		expect(document.activeElement).toBe(panel.querySelector('h3'));

		// December again: its goal is changed from the panel, and the focus comes back to it there.
		container.querySelector('[data-clm-pioneer-month-open="2026-12"]').click();
		expect(summary(container).querySelector('h3').textContent).toBe('December 2026');
		goalButton(container, '30 hours').click();
		await vi.waitFor(() => expect(pressed(container)).toEqual([['30 hours']]));
		expect(puts(calls)).toHaveLength(1);
		expect(puts(calls)[0].path).toBe(`/pioneer-hours/goal/${hours.auxiliarySaveGoalRequest.period}`);
		expect(goalGroups(container)).toHaveLength(1);
		expect(container.querySelector('.clm-pioneer-month').contains(document.activeElement)).toBe(true);
		expect(document.activeElement).toBe(goalButton(container, '30 hours'));
		expect(summary(container).textContent).toContain('6 h of 30 hours');

		// Back on the calendar the summary carries the choice again.
		showView(container, 'Calendar');
		expect(goalGroups(container)).toHaveLength(1);
		expect(summary(container).contains(goalGroups(container)[0])).toBe(true);
	});

	describe('a month that is no longer approved but still holds hours', () => {
		const afterRemoval = () => {
			const overview = clone(hours.auxiliaryReadOnlyOverview);
			overview.months[3] = clone(hours.auxiliaryReadOnlyDeleteResponse.month);
			overview.totalMinutes = hours.auxiliaryReadOnlyDeleteResponse.totalMinutes;
			return overview;
		};
		const readOnlyAnswers = () => {
			let removed = false;
			return ({ method }) => {
				if (method === 'DELETE') {
					removed = true;
					return clone(hours.auxiliaryReadOnlyDeleteResponse);
				}
				return removed ? afterRemoval() : clone(hours.auxiliaryReadOnlyOverview);
			};
		};

		it('is shown read-only on the calendar: its days can be opened and removed, nothing added or changed', async () => {
			const { container, calls } = await mount('pioneer-hours', readOnlyAnswers(), auxiliaryCtx);
			expect(container.querySelector('.clm-pioneer-calendar-title').textContent).toBe('December 2026');
			expect(summary(container).querySelector('h3').textContent).toBe('December 2026');
			expect(summary(container).textContent).toContain('4 h of 15 hours');
			expect(summary(container).querySelector('[data-clm-pioneer-read-only]').textContent).toBe(hours.auxiliaryWording.readOnlyMonth);
			expect(goalGroups(container)).toHaveLength(0);
			// Only the day that holds hours can be opened.
			expect([...container.querySelectorAll('[data-clm-pioneer-day]')].map((day) => day.getAttribute('data-clm-pioneer-day')))
				.toEqual([hours.auxiliaryReadOnlyDeleteRequest.date]);
			expect(container.querySelectorAll('[data-clm-pioneer-day-off]')).toHaveLength(30);
			expect(container.querySelector('.clm-pioneer-calendar .clm-ops-description').textContent).toBe('Tap a day with hours to see or remove them.');

			const day = calendarDay(container, hours.auxiliaryReadOnlyDeleteRequest.date);
			day.click();
			const shown = dialog();
			expect(shown.querySelector('.clm-ops-dialog-title').textContent).toBe('Hours for Saturday, 5 December 2026');
			expect(shown.textContent).toContain('4 h');
			expect(shown.textContent).toContain('Cart witnessing');
			expect(shown.textContent).toContain(hours.auxiliaryWording.readOnlyMonth);
			expect(shown.querySelectorAll('input, select, textarea')).toHaveLength(0);
			expect([...shown.querySelectorAll('button')].map((button) => button.textContent)).toEqual(['Close', 'Remove']);
			buttonNamed(shown, 'Close').click();
			expect(dialog()).toBeNull();
			expect(document.activeElement).toBe(day);

			// The approved month beside it works as usual.
			container.querySelector('[data-clm-pioneer-calendar="previous"]').click();
			expect(summary(container).querySelector('h3').textContent).toBe('November 2026');
			expect(summary(container).querySelector('[data-clm-pioneer-read-only]')).toBeNull();
			expect(goalGroups(container)).toHaveLength(1);
			expect(container.querySelectorAll('[data-clm-pioneer-day]')).toHaveLength(30);
			expect(container.querySelector('.clm-pioneer-calendar .clm-ops-description').textContent).toBe('Tap a day to add or change its hours.');
			container.querySelector('[data-clm-pioneer-calendar="next"]').click();

			// Removed on the second tap; the month then holds nothing and is read again without it.
			calendarDay(container, hours.auxiliaryReadOnlyDeleteRequest.date).click();
			const remove = buttonNamed(dialog(), 'Remove');
			remove.click();
			expect(calls.some((call) => call.method === 'DELETE')).toBe(false);
			remove.click();
			await vi.waitFor(() => expect(dialog()).toBeNull());
			expect(calls.find((call) => call.method === 'DELETE')).toEqual({
				method: 'DELETE', path: `/pioneer-hours/${hours.auxiliaryReadOnlyDeleteRequest.date}`, options: {},
			});
			await vi.waitFor(() => expect(container.querySelector('.clm-pioneer-calendar-title')?.textContent).toBe('November 2026'));
			expect(reads(calls)).toHaveLength(2);
			expect(reads(calls)[1].options).toEqual(hours.auxiliaryReadRequest);
			expect(container.textContent).not.toContain(hours.auxiliaryWording.readOnlyMonth);
			expect(document.activeElement).toBe(summary(container).querySelector('h3'));
		});

		it('is shown read-only in the Table view: Remove only, no Add, no goal choice', async () => {
			const { container } = await mount('pioneer-hours', readOnlyAnswers(), auxiliaryCtx);
			showView(container, 'Table');
			expect([...container.querySelectorAll('[data-clm-pioneer-month-open]')].map((button) => button.textContent))
				.toEqual(['November 2026', 'December 2026']);
			const panel = container.querySelector('.clm-pioneer-month');
			expect(panel.querySelector('h3').textContent).toBe('December 2026');
			expect(panel.querySelector('[data-clm-pioneer-read-only]').textContent).toBe(hours.auxiliaryWording.readOnlyMonth);
			const card = panel.querySelector(`[data-clm-pioneer-entry="${hours.auxiliaryReadOnlyDeleteRequest.date}"]`);
			expect([...card.querySelectorAll('button')].map((button) => button.textContent)).toEqual(['Remove']);
			expect(container.querySelector('[data-clm-pioneer-add="2026-12"]')).toBeNull();
			expect(container.querySelector('[data-clm-pioneer-change]')).toBeNull();
			expect(goalGroups(container)).toHaveLength(0);
			// "Add hours" at the top offers the approved month's last day, never the read-only month.
			container.querySelector('[data-clm-pioneer-add="top"]').click();
			expect(dialog().querySelector('input[type="date"]').value).toBe('2026-11-30');
			buttonNamed(dialog(), 'Cancel').click();

			// November is approved: its panel has Change, Add and the goal choice.
			container.querySelector('[data-clm-pioneer-month-open="2026-11"]').click();
			expect(panel.querySelector('[data-clm-pioneer-read-only]')).toBeNull();
			expect(panel.querySelector('[data-clm-pioneer-change="2026-11-07"]')).not.toBeNull();
			expect(panel.querySelector('[data-clm-pioneer-add="2026-11"]')).not.toBeNull();
			expect(goalGroups(container)).toHaveLength(1);

			container.querySelector('[data-clm-pioneer-month-open="2026-12"]').click();
			const remove = buttonNamed(panel.querySelector('[data-clm-pioneer-entry]'), 'Remove');
			remove.click();
			remove.click();
			await vi.waitFor(() => expect([...container.querySelectorAll('[data-clm-pioneer-month-open]')].map((button) => button.textContent))
				.toEqual(['November 2026']));
		});
	});

	describe('when WordPress refuses what the page still offered', () => {
		const saveDay = (container, date) => {
			calendarDay(container, date).click();
			type(dialog().querySelectorAll('input[type="text"]')[0], '1');
			buttonNamed(dialog(), 'Save').click();
		};

		it('reads the section again after "month not approved", so the month is no longer offered', async () => {
			const withoutDecember = clone(hours.auxiliaryOverview);
			withoutDecember.months[3] = { year: 2026, month: 12, minutes: 360, creditMinutes: 0, entries: clone(hours.auxiliaryOverview.months[3].entries), approved: false, readOnly: true, goalHours: 15 };
			let refusedOnce = false;
			const { container, calls } = await mount('pioneer-hours', ({ method }) => {
				if (method === 'PUT') {
					refusedOnce = true;
					throw refusal(hours.refusals.monthNotApproved);
				}
				return clone(refusedOnce ? withoutDecember : hours.auxiliaryOverview);
			}, auxiliaryCtx);
			saveDay(container, '2026-12-06');
			await vi.waitFor(() => expect(reads(calls)).toHaveLength(2));
			await vi.waitFor(() => expect(container.querySelector('.clm-pioneer-grid')).not.toBeNull());
			// The form is gone, WordPress's words stay, and December is now read-only.
			expect(dialog()).toBeNull();
			expect(alertText(container)).toBe(hours.refusals.monthNotApproved.body.message);
			expect(calendarDay(container, '2026-12-06')).toBeNull();
			expect(summary(container).querySelector('[data-clm-pioneer-read-only]')).not.toBeNull();
			expect(goalGroups(container)).toHaveLength(0);
			expect(document.activeElement).toBe(summary(container).querySelector('h3'));
		});

		it('reads the section again when the goal of a month can no longer be chosen', async () => {
			for (const code of ['monthNotApproved', 'goalNotChangeable']) {
				let refusedOnce = false;
				const onNotEligible = vi.fn();
				const { container, calls } = await mount('pioneer-hours', ({ method }) => {
					if (method === 'PUT') {
						refusedOnce = true;
						throw refusal(hours.refusals[code]);
					}
					// A regular pioneer by now: the regular answer, whatever was asked.
					return clone(refusedOnce ? hours.overview : hours.auxiliaryOverview);
				}, { ...auxiliaryCtx, onNotEligible });
				buttonNamed(goalGroups(container)[0], '30 hours').click();
				await vi.waitFor(() => expect(reads(calls)).toHaveLength(2));
				await vi.waitFor(() => expect(container.querySelector('[data-clm-pioneer-year]')).not.toBeNull());
				expect(alertText(container)).toBe(hours.refusals[code].body.message);
				expect(goalGroups(container)).toHaveLength(0);
				expect(summary(container)).toBeNull();
				expect(onNotEligible).not.toHaveBeenCalled();
				document.body.replaceChildren();
			}
		});

		it('reads the section again after "credit hours are for regular pioneers only"', async () => {
			// The page still showed the regular log; the record says not a pioneer by now.
			const onNotEligible = vi.fn();
			let refusedOnce = false;
			const { container, calls } = await mount('pioneer-hours', ({ method }) => {
				if (method === 'PUT') {
					refusedOnce = true;
					throw refusal(hours.refusals.creditNotAllowed);
				}
				return clone(refusedOnce ? hours.notEligible : hours.overview);
			}, { onNotEligible });
			saveDay(container, '2026-12-06');
			await vi.waitFor(() => expect(reads(calls)).toHaveLength(2));
			await vi.waitFor(() => expect(onNotEligible).toHaveBeenCalledTimes(1));
			expect(dialog()).toBeNull();
			expect(container.querySelector('.clm-pioneer-grid')).toBeNull();
			expect(container.textContent).toContain(hours.refusals.notEligible.body.message);
		});

		it('keeps the form open for any other refusal, and reads nothing again', async () => {
			const { container, calls } = await mount('pioneer-hours', ({ method }) => {
				if (method === 'PUT') throw refusal(hours.refusals.futureDate);
				return clone(hours.auxiliaryOverview);
			}, auxiliaryCtx);
			saveDay(container, '2026-12-06');
			await vi.waitFor(() => expect(dialog().querySelector('.clm-ops-error').hidden).toBe(false));
			expect(dialog().querySelector('.clm-ops-error').textContent).toBe(hours.refusals.futureDate.body.message);
			expect(reads(calls)).toHaveLength(1);
		});
	});

	it('leaves a regular pioneer\'s section as it was: no summary of its own, no goal choice, no read-only words', async () => {
		const { container } = await mount('pioneer-hours', () => clone(hours.overview));
		expect(summary(container)).toBeNull();
		expect(goalGroups(container)).toHaveLength(0);
		expect(container.querySelector('[data-clm-pioneer-read-only]')).toBeNull();
		expect(container.querySelector('[data-clm-pioneer-year]').textContent).toBe('21 h 30 min of 600 hours');
		expect([...container.querySelectorAll('.clm-pioneer-views button')].map((button) => button.textContent)).toEqual(['Calendar', 'Table', 'Credit']);
		expect(container.querySelector('.clm-pioneer-calendar .clm-ops-description').textContent).toBe('Tap a day to add or change its hours.');
		// A step in the calendar keeps its buttons, as before.
		const previous = container.querySelector('[data-clm-pioneer-calendar="previous"]');
		previous.focus();
		previous.click();
		expect(document.activeElement).toBe(previous);
		expect(container.querySelector('.clm-pioneer-calendar-title').textContent).toBe('November 2026');
	});
});
