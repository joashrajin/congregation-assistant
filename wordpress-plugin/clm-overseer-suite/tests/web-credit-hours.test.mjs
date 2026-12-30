// @vitest-environment jsdom
// iPhone/iPad web app: credit hours on the monthly report (schema 1.0.86), kept apart from the
// ministry hours, and Pioneer hours without a goal for a special pioneer or field missionary.
// Contracts: mobile-self-reports-v1.json, mobile-group-leader-v1.json, mobile-pioneer-hours-v1.json.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
	parsePioneerHours,
	pioneerHoursQuery,
	renderOpsSection,
	reportUnchanged,
	summarizeFieldServiceReports,
} from '../assets/admin-web-ops.mjs';
import {
	buildSelfReportPayload,
	parseSelfReportsOverview,
	pioneerMonthText,
	validateAdminProfile,
	validateProfile,
} from '../assets/participant-web-core-v1.mjs';

const fixture = (name) => JSON.parse(readFileSync(resolve(process.cwd(), `contracts/fixtures/${name}`), 'utf8'));
const self = fixture('mobile-self-reports-v1.json');
const leader = fixture('mobile-group-leader-v1.json');
const hours = fixture('mobile-pioneer-hours-v1.json');
const clone = (value) => structuredClone(value);
const CREDIT_LABEL = 'Credit hours, not part of the hours (optional)';

afterEach(() => {
	vi.restoreAllMocks();
	document.body.replaceChildren();
});

const buttonNamed = (root, name) => [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === name);
const boxNamed = (root, name) => [...root.querySelectorAll('label')]
	.find((label) => label.querySelector('.clm-ops-field-label')?.textContent === name)?.querySelector('input') ?? null;
const type = (input, value) => {
	input.value = value;
	input.dispatchEvent(new Event('input', { bubbles: true }));
};

async function mountReports(rows, extra = {}) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const puts = [];
	await renderOpsSection('field-service', container, {
		scopes: ['field-service:read', 'field-service:write'],
		profile: null,
		request: vi.fn(async (method, path, options) => {
			if (method === 'PUT') {
				puts.push(options.body);
				return { saved: options.body.reports.length, cleared: 0 };
			}
			return { ...clone(leader.leaderList), reports: clone(rows) };
		}),
		helpers: { showMessage: () => {} },
		...extra,
	});
	return { container, puts };
}

/** The contract's saved report, as another kind of publisher's. */
const row = (change = {}) => ({ ...clone(leader.leaderList.reports[0]), canEdit: true, pioneerStatus: 'regular', hours: 50, creditHours: 12.5, ...change });

async function save(container, puts) {
	buttonNamed(container, 'Save reports').click();
	buttonNamed(container, 'Confirm save')?.click();
	await vi.waitFor(() => expect(puts).toHaveLength(1));
	return puts[0].reports;
}

describe('credit hours on the Field service list', () => {
	it('has a box for those who report credit, and sends what it holds beside the hours', async () => {
		const { container, puts } = await mountReports([row()]);
		const box = boxNamed(container, CREDIT_LABEL);
		expect(box.value).toBe('12.5');
		type(box, '8');
		expect(await save(container, puts)).toMatchObject([{ hours: '50', creditHours: '8', clear: false }]);
	});

	it('empties saved credit only when the box is emptied', async () => {
		const { container, puts } = await mountReports([row()]);
		type(boxNamed(container, CREDIT_LABEL), '');
		expect(await save(container, puts)).toMatchObject([{ hours: '50', creditHours: null, clear: false }]);
	});

	it('shows saved credit of someone who no longer reports it, so it can be read and corrected', async () => {
		const { container } = await mountReports([row({ pioneerStatus: 'none' })]);
		expect(boxNamed(container, CREDIT_LABEL).value).toBe('12.5');
	});

	it('has no box and sends no key for anyone else, or from an older plugin', async () => {
		const older = row();
		delete older.creditHours;
		for (const raw of [row({ pioneerStatus: 'none', creditHours: null }), older]) {
			const { container, puts } = await mountReports([raw]);
			expect(boxNamed(container, CREDIT_LABEL)).toBeNull();
			type(boxNamed(container, 'Bible studies'), '7');
			expect('creditHours' in (await save(container, puts))[0]).toBe(false);
			document.body.replaceChildren();
		}
	});

	it('refuses more credit than a month holds', async () => {
		const { container, puts } = await mountReports([row()]);
		type(boxNamed(container, CREDIT_LABEL), '745');
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save')?.click();
		expect(container.querySelector('.clm-ops-error').textContent).toContain('Check the credit hours for Thandi Dlamini.');
		expect(puts).toHaveLength(0);
	});

	it('counts a changed credit as a change, and adds credit up apart from the hours', () => {
		const loaded = { ministry: true, pioneerAux: false, bibleStudies: 0, hours: '50', creditHours: '12.5', reportsCredit: true, remarks: '' };
		const values = { ministry: true, pioneerAux: false, bibleStudies: '', hours: '50', creditHours: '12.50', remarks: '' };
		expect(reportUnchanged(loaded, values)).toBe(true);
		expect(reportUnchanged(loaded, { ...values, creditHours: '' })).toBe(false);
		const totals = summarizeFieldServiceReports([
			{ id: '1', participantActive: true, ministry: true, pioneerStatus: 'regular', hours: '50', creditHours: '12.5', bibleStudies: 0 },
			{ id: '2', participantActive: true, ministry: false, pioneerStatus: 'special', hours: '', creditHours: '8', bibleStudies: 0 },
		]);
		expect([totals.totalHours, totals.regularPioneers.hours, totals.totalCredit]).toEqual([50, 50, 20.5]);
	});
});

describe('credit hours on one\'s own report', () => {
	it('reads who has the box and what is saved, from this plugin and an older one', () => {
		const own = parseSelfReportsOverview(clone(self.overview)).people.find((person) => person.isSelf);
		expect(own.reportsCredit).toBe(true);
		expect(own.reports.some((entry) => entry.report?.creditHours === 12.5)).toBe(true);
		const older = clone(self.overview);
		older.people.forEach((person) => {
			delete person.reportsCredit;
			person.reports.forEach((entry) => { if (entry.report) delete entry.report.creditHours; });
		});
		const read = parseSelfReportsOverview(older).people.find((person) => person.isSelf);
		expect(read.reportsCredit).toBe(false);
		expect(read.reports.every((entry) => !entry.report || entry.report.creditHours === null)).toBe(true);
	});

	it('sends the key only for a person with the box, and null for an emptied one', () => {
		const person = parseSelfReportsOverview(clone(self.overview)).people.find((entry) => entry.isSelf);
		const draft = { sharedInMinistry: true, bibleStudies: '1', auxiliaryPioneer: false, hours: '50', remarks: '' };
		const built = (who, change) => buildSelfReportPayload(who, { year: 2026, month: 11 }, { ...draft, ...change });
		expect(built(person, { creditHours: '12.5' }).payload).toMatchObject({ hours: 50, creditHours: 12.5 });
		expect(built(person, { creditHours: '' }).payload.creditHours).toBeNull();
		expect(built(person, { creditHours: '745' }).error).toContain('0 to 744');
		expect('creditHours' in built({ ...person, reportsCredit: false }, { creditHours: '12.5' }).payload).toBe(false);
		// A page loaded before the update has no box: the saved credit stays.
		expect('creditHours' in built(person, {}).payload).toBe(false);
	});
});

describe('Pioneer hours without a goal', () => {
	it('is offered by a key of its own', () => {
		// The web app's own publisher connection holds exactly these two scopes.
		const read = (raw) => validateProfile({ ...clone(raw), scopes: ['session:self', 'assignments:self'] }, raw.deviceId);
		expect(read(hours.meTotals)).toMatchObject({ pioneerHours: false, pioneerHoursAuxiliary: false, pioneerHoursTotals: true });
		expect(read({ ...hours.meTotals, pioneerHours: true }).pioneerHoursTotals).toBe(false);
		expect(read(hours.meEligible).pioneerHoursTotals).toBe(false);
		// The administrator connection reads the same key.
		const approver = fixture('mobile-auxiliary-pioneer-v1.json').meApprover;
		const admin = { ...approver, wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false };
		expect(validateAdminProfile(admin, admin.deviceId).pioneerHoursTotals).toBe(false);
		expect(validateAdminProfile({ ...admin, pioneerHoursTotals: true }, admin.deviceId).pioneerHoursTotals).toBe(true);
	});

	it('asks with totals=1, and says this month\'s hours without a goal on More', () => {
		expect(pioneerHoursQuery(null, false, true)).toEqual(hours.totalsReadRequest.query);
		expect(pioneerHoursQuery(2026, false, true)).toEqual({ serviceYear: '2026', totals: '1' });
		expect(pioneerHoursQuery(null, true, true)).toEqual({ auxiliary: '1' });
		expect(pioneerMonthText(hours.totalsOverview)).toBe('6 h, credit 8 h');
	});

	it('shows hours and credit for the year and each month, and no goal anywhere', async () => {
		const data = parsePioneerHours(hours.totalsOverview);
		expect([data.mode, data.yearGoalHours, data.monthGoalHours, data.monthCreditLimitHours]).toEqual(['totals', null, null, null]);
		const container = document.createElement('div');
		document.body.appendChild(container);
		const queries = [];
		await renderOpsSection('pioneer-hours', container, {
			scopes: [],
			profile: null,
			pioneerHoursTotals: true,
			request: vi.fn(async (method, path, options) => {
				queries.push(options.query);
				return clone(hours.totalsOverview);
			}),
			helpers: { showMessage: () => {} },
		});
		expect(queries).toEqual([{ totals: '1' }]);
		expect(container.querySelector('[data-clm-pioneer-year]').textContent).toBe('Hours 16 h 30 min \u00b7 Credit 8 h');
		expect(container.querySelector('[data-clm-pioneer-month]').textContent).toBe('This month: Hours 6 h 30 min \u00b7 Credit 8 h');
		expect(container.textContent).toContain('Together: 24 h 30 min');
		const noGoal = () => expect(container.textContent).not.toMatch(/goal| of \d+ hours|to go|left|55/i);
		noGoal();
		// Every month is there, as a regular pioneer has it, with hours, credit and the year's total.
		buttonNamed(container, 'Table').click();
		noGoal();
		expect([...container.querySelectorAll('thead th')].map((cell) => cell.textContent)).toEqual(['Month', 'Hours', 'Credit']);
		expect(container.querySelectorAll('tbody tr')).toHaveLength(12);
		expect([...container.querySelectorAll('tfoot td')].map((cell) => cell.textContent)).toEqual(['16 h 30 min', '8 h']);
		buttonNamed(container, 'Credit').click();
		noGoal();
		// The form takes credit, and says nothing of a monthly limit.
		buttonNamed(container, 'Add hours').click();
		const form = document.querySelector('.clm-ops-dialog');
		expect(form.textContent).toContain('Credit hours');
		expect(form.textContent).not.toContain('55');
	});
});
