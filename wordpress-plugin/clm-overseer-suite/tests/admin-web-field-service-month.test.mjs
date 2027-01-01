// @vitest-environment jsdom
// iPhone/iPad web app (admin mode): Field service opens on the month WordPress names (the
// latest one whose reports are due), never shows or saves an answer it no longer wants,
// always lets Previous and Next reach other months, and saves only the reports that changed.
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
	answeredPeriod,
	estimatedLatestDuePeriod,
	fieldServiceQuery,
	renderOpsSection,
	reportUnchanged,
} from '../assets/admin-web-ops.mjs';

function report(month, index, name, overrides = {}) {
	return {
		id: null,
		participantId: `p-${month}-${index}`,
		groupId: 3,
		participant: { firstName: name, lastName: 'Example' },
		ministry: false,
		bibleStudies: 0,
		hours: null,
		pioneerAux: false,
		remarks: null,
		pioneerStatus: 'none',
		...overrides,
	};
}

function monthAnswer(month, year, names) {
	return {
		month,
		year,
		groups: [{ id: 3, label: 'Group 3' }],
		reports: names.map((name, index) => report(month, index + 1, name)),
	};
}

// Every request waits until the test answers it, so answers can arrive in any order.
function heldRequests() {
	const held = [];
	const request = vi.fn((method, path, options) => new Promise((resolve, reject) => {
		held.push({ method, path, options, resolve, reject });
	}));
	return { held, request };
}

function mount(request) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const ctx = {
		scopes: ['field-service:read', 'field-service:write'],
		profile: {},
		request,
		requestPdf: vi.fn(),
		helpers: {},
	};
	const rendered = renderOpsSection('field-service', container, ctx);
	return { container, ctx, rendered };
}

// The shell (renderOpsTab in admin-web-app.mjs) re-enables every button once a section has rendered.
function shellReEnablesButtons(container) {
	for (const button of container.querySelectorAll('button')) button.disabled = false;
}

// Only Date is faked, so promises and vi.waitFor keep working.
function deviceDate(date) {
	vi.useFakeTimers({ toFake: ['Date'], now: date });
}

const buttonNamed = (root, name) => [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === name);
const period = (root) => root.querySelector('.clm-ops-period').textContent;
const cards = (root) => [...root.querySelectorAll('.clm-ops-list .clm-ops-card')];
const names = (root) => cards(root).map((card) => card.querySelector('.clm-ops-card-title').textContent);
const error = (root) => root.querySelector('.clm-ops-error');
const tick = (checkbox) => {
	checkbox.checked = !checkbox.checked;
	checkbox.dispatchEvent(new Event('change', { bubbles: true }));
};

afterEach(() => {
	vi.useRealTimers();
	vi.restoreAllMocks();
	document.body.replaceChildren();
});

describe('Field service opening month helpers', () => {
	it('asks for no month until one is shown', () => {
		// Every read asks for inactive publishers too: this page labels them (plugin 0.1.223).
		expect(fieldServiceQuery({ year: 0, month: 0 })).toEqual({ query: { includeInactive: '1' } });
		expect(fieldServiceQuery(null)).toEqual({ query: { includeInactive: '1' } });
		expect(fieldServiceQuery({ year: 2026, month: 10 })).toEqual({ query: { month: '10', year: '2026', includeInactive: '1' } });
	});

	it('reads the month an answer is for and refuses anything else', () => {
		expect(answeredPeriod({ month: 10, year: 2026 })).toEqual({ year: 2026, month: 10 });
		expect(answeredPeriod({ month: 12, year: 2200 })).toEqual({ year: 2200, month: 12 });
		for (const bad of [null, undefined, {}, { month: '10', year: 2026 }, { month: 10, year: '2026' }, { month: 0, year: 2026 },
			{ month: 13, year: 2026 }, { month: 10.5, year: 2026 }, { month: 10, year: 1999 }, { month: 10, year: 2201 }]) {
			expect(answeredPeriod(bad), JSON.stringify(bad)).toBeNull();
		}
	});

	it("estimates the latest month due from the device's date: the month before", () => {
		expect(estimatedLatestDuePeriod(new Date(2026, 10, 17, 12))).toEqual({ year: 2026, month: 10 });
		expect(estimatedLatestDuePeriod(new Date(2026, 11, 31, 23, 59))).toEqual({ year: 2026, month: 11 });
		expect(estimatedLatestDuePeriod(new Date(2027, 0, 1, 0, 1))).toEqual({ year: 2026, month: 12 });
	});

	it('tells an untouched report card from an edited one', () => {
		const loaded = { ministry: true, pioneerAux: false, bibleStudies: 2, hours: '3.5', remarks: 'Return visit' };
		const typed = { ministry: true, pioneerAux: false, bibleStudies: '2', hours: '3.50', remarks: ' Return visit ' };
		expect(reportUnchanged(loaded, typed)).toBe(true);
		expect(reportUnchanged(loaded, { ...typed, bibleStudies: '3' })).toBe(false);
		expect(reportUnchanged(loaded, { ...typed, hours: '' })).toBe(false);
		expect(reportUnchanged(loaded, { ...typed, remarks: 'Return visits' })).toBe(false);
		expect(reportUnchanged(loaded, { ...typed, pioneerAux: true })).toBe(false);
		const empty = { ministry: false, pioneerAux: false, bibleStudies: 0, hours: '', remarks: '' };
		expect(reportUnchanged(empty, { ministry: false, pioneerAux: false, bibleStudies: '', hours: '', remarks: '' })).toBe(true);
		expect(reportUnchanged(empty, { ministry: false, pioneerAux: false, bibleStudies: '', hours: '1', remarks: '' })).toBe(false);
	});
});

describe('Field service opening month', () => {
	it('opens on the month WordPress names and then asks for the months chosen', async () => {
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);

		// Asked for no month: WordPress names it.
		await vi.waitFor(() => expect(held).toHaveLength(1));
		expect(held[0]).toEqual(expect.objectContaining({ method: 'GET', path: '/field-service', options: { query: { includeInactive: '1' } } }));
		expect(period(container)).toBe('Latest month due');

		// 17 November: November is still running, so WordPress names October.
		held[0].resolve(monthAnswer(10, 2026, ['Zelda']));
		await rendered;
		expect(period(container)).toBe('October 2026');
		expect(names(container)).toEqual(['Zelda Example']);

		// This month is still one tap away, and asked for by name.
		buttonNamed(container, 'Next').click();
		await vi.waitFor(() => expect(held).toHaveLength(2));
		expect(held[1].options).toEqual({ query: { month: '11', year: '2026', includeInactive: '1' } });
		expect(period(container)).toBe('November 2026');
	});

	it('shows and saves only the month last asked for when answers arrive out of order', async () => {
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);
		await vi.waitFor(() => expect(held).toHaveLength(1));
		held[0].resolve(monthAnswer(10, 2026, ['October']));
		await rendered;

		buttonNamed(container, 'Next').click();
		buttonNamed(container, 'Previous').click();
		await vi.waitFor(() => expect(held).toHaveLength(3));
		expect(held.slice(1).map((call) => call.options.query.month)).toEqual(['11', '10']);

		// October's answer comes first, then November's late one, which is dropped.
		held[2].resolve(monthAnswer(10, 2026, ['October']));
		await vi.waitFor(() => expect(names(container)).toEqual(['October Example']));
		held[1].resolve(monthAnswer(11, 2026, ['November']));
		await new Promise((resolve) => setTimeout(resolve, 0));
		expect(period(container)).toBe('October 2026');
		expect(names(container)).toEqual(['October Example']);

		tick(cards(container)[0].querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		await vi.waitFor(() => expect(held).toHaveLength(4));
		expect(held[3].method).toBe('PUT');
		expect(held[3].options.body.month).toBe(10);
		expect(held[3].options.body.year).toBe(2026);
		expect(held[3].options.body.reports.map((row) => row.participantId)).toEqual(['p-10-1']);
	});

	it("steps from the device's estimate when the answer names no month, never January 2000", async () => {
		deviceDate(new Date(2026, 10, 17, 12));
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);
		await vi.waitFor(() => expect(held).toHaveLength(1));
		held[0].resolve({ ...monthAnswer(10, 2026, ['Zelda']), month: undefined });
		await rendered;

		expect(error(container).hidden).toBe(false);
		expect(error(container).textContent).toContain('WordPress did not say which month these reports are for.');
		expect(names(container)).toEqual([]);
		expect(period(container)).toBe('Latest month due');

		// The shell turns every button back on; Next then goes to the month after October: November.
		shellReEnablesButtons(container);
		buttonNamed(container, 'Next').click();
		await vi.waitFor(() => expect(held).toHaveLength(2));
		expect(held[1].options).toEqual({ query: { month: '11', year: '2026', includeInactive: '1' } });
		expect(period(container)).toBe('November 2026');
		held[1].resolve(monthAnswer(11, 2026, ['Zelda']));
		await vi.waitFor(() => expect(names(container)).toEqual(['Zelda Example']));
		expect(error(container).hidden).toBe(true);
	});

	it('after a failed first load, Refresh asks WordPress again and Previous still reaches other months', async () => {
		deviceDate(new Date(2026, 10, 17, 12));
		const { held, request } = heldRequests();
		const { container, ctx, rendered } = mount(request);
		await vi.waitFor(() => expect(held).toHaveLength(1));
		held[0].reject(new Error('The network is unavailable.'));
		await rendered;

		expect(container.textContent).toContain('Reports unavailable. Refresh to try again.');
		expect(period(container)).toBe('Latest month due');

		// No month yet, so no report PDF either.
		buttonNamed(container, 'Share PDF').click();
		expect(error(container).textContent).toContain('The month has not loaded yet.');
		expect(ctx.requestPdf).not.toHaveBeenCalled();

		shellReEnablesButtons(container);
		buttonNamed(container, 'Refresh').click();
		await vi.waitFor(() => expect(held).toHaveLength(2));
		expect(held[1].options).toEqual({ query: { includeInactive: '1' } });
		held[1].reject(new Error('That month cannot be read.'));
		await vi.waitFor(() => expect(container.textContent).toContain('Reports unavailable.'));

		// Previous goes to the month before October (this device's estimate of the month due).
		buttonNamed(container, 'Previous').click();
		await vi.waitFor(() => expect(held).toHaveLength(3));
		expect(held[2].options).toEqual({ query: { month: '9', year: '2026', includeInactive: '1' } });
		expect(period(container)).toBe('September 2026');
	});

	it("falls back to the device's month when a plugin before 0.1.186 needs one, and only then", async () => {
		deviceDate(new Date(2026, 10, 17, 12));
		const needsMonth = Object.assign(new Error('month must be between 1 and 12.'), { status: 400, code: 'clm_invalid_request' });
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);
		await vi.waitFor(() => expect(held).toHaveLength(1));
		held[0].reject(needsMonth);

		await vi.waitFor(() => expect(held).toHaveLength(2));
		expect(held[1].options).toEqual({ query: { month: '11', year: '2026', includeInactive: '1' } });
		held[1].resolve(monthAnswer(11, 2026, ['Zelda']));
		await rendered;
		expect(period(container)).toBe('November 2026');
		expect(error(container).hidden).toBe(true);

		// Any other refusal is shown, not retried.
		document.body.replaceChildren();
		const other = heldRequests();
		const second = mount(other.request);
		await vi.waitFor(() => expect(other.held).toHaveLength(1));
		other.held[0].reject(Object.assign(new Error('You may not view that group.'), { status: 403, code: 'clm_group_forbidden' }));
		await second.rendered;
		expect(other.held).toHaveLength(1);
		expect(error(second.container).textContent).toContain('You may not view that group.');
	});

	it('saves only the reports that changed, so publishers keep the reports they sent', async () => {
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);
		await vi.waitFor(() => expect(held).toHaveLength(1));
		held[0].resolve({
			...monthAnswer(10, 2026, []),
			reports: [
				// Sent from Ruth's own app: untouched, so it must stay hers.
				report(10, 1, 'Ruth', { id: 'r-1', ministry: true, bibleStudies: 2, remarks: 'Thanks' }),
				// A saved report with nothing in it: untouched, so it must not be cleared.
				report(10, 2, 'Sipho', { id: 'r-2' }),
				// No report yet: the one the overseer fills in.
				report(10, 3, 'Anele'),
			],
		});
		await rendered;

		// Nothing typed yet: there is nothing to send.
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		expect(error(container).textContent).toContain('Nothing to save: no report was changed.');
		expect(held).toHaveLength(1);

		tick(cards(container)[2].querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		await vi.waitFor(() => expect(held).toHaveLength(2));
		expect(held[1].method).toBe('PUT');
		expect(held[1].options.body).toEqual({
			month: 10,
			year: 2026,
			reports: [{
				participantId: 'p-10-3',
				groupId: 3,
				ministry: true,
				bibleStudies: 0,
				hours: null,
				pioneerAux: false,
				remarks: '',
				clear: false,
			}],
		});
	});

	it('sends the version each card was loaded with, and shows a report sent meanwhile instead of replacing it', async () => {
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);
		await vi.waitFor(() => expect(held).toHaveLength(1));
		const answer = (reports) => ({ ...monthAnswer(10, 2026, []), reports });
		const zelda = report(10, 1, 'Zelda', { updatedAt: null });
		const yusuf = report(10, 2, 'Yusuf', { id: 'r-2', ministry: true, updatedAt: '2026-11-02 08:00:00' });
		held[0].resolve(answer([zelda, yusuf]));
		await rendered;
		const studies = (index) => cards(container)[index].querySelector('input[inputmode="numeric"]');
		const write = (input, value) => {
			input.value = value;
			input.dispatchEvent(new Event('input', { bubbles: true }));
		};
		write(studies(0), '1');
		write(studies(1), '2');
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		await vi.waitFor(() => expect(held).toHaveLength(2));
		expect(held[1].options.body.reports.map((row) => [row.participantId, row.expectedUpdatedAt])).toEqual([
			['p-10-1', null],
			['p-10-2', '2026-11-02 08:00:00'],
		]);

		// Zelda sent hers from the app in the meantime.
		held[1].reject(Object.assign(new Error('A report changed.'), { status: 409, code: 'clm_report_changed' }));
		await vi.waitFor(() => expect(held).toHaveLength(3));
		held[2].resolve(answer([{ ...zelda, id: 'r-1', ministry: true, bibleStudies: 3, hours: 31, updatedAt: '2026-11-02 09:30:00' }, yusuf]));
		await vi.waitFor(() => expect(error(container).hidden).toBe(false));
		expect(error(container).textContent).toContain('Nothing was saved. Meanwhile a report for October 2026 was sent or changed for Zelda Example, and it is shown now. What you typed for the others is kept');
		expect(studies(0).value).toBe('3');
		expect(studies(1).value).toBe('2');
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		await vi.waitFor(() => expect(held).toHaveLength(4));
		expect(held[3].options.body.reports.map((row) => row.participantId)).toEqual(['p-10-2']);
	});

	it('keeps what is typed on other cards while a save is on its way, and closes the cards being saved', async () => {
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);
		await vi.waitFor(() => expect(held).toHaveLength(1));
		held[0].resolve(monthAnswer(10, 2026, ['Zelda', 'Yusuf']));
		await rendered;
		const studies = (index) => cards(container)[index].querySelector('input[inputmode="numeric"]');
		const write = (input, value) => {
			input.value = value;
			input.dispatchEvent(new Event('input', { bubbles: true }));
		};
		write(studies(0), '1');
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		await vi.waitFor(() => expect(held).toHaveLength(2));
		expect(studies(0).disabled).toBe(true);
		expect(studies(1).disabled).toBe(false);
		write(studies(1), '5');

		held[1].resolve({ saved: 1, cleared: 0 });
		await vi.waitFor(() => expect(held).toHaveLength(3));
		const saved = monthAnswer(10, 2026, ['Zelda', 'Yusuf']);
		Object.assign(saved.reports[0], { id: 'r-1', bibleStudies: 1 });
		held[2].resolve(saved);
		await vi.waitFor(() => expect(cards(container)).toHaveLength(2));
		expect(studies(0).value).toBe('1');
		expect(studies(0).disabled).toBe(false);
		expect(studies(1).value).toBe('5');

		// A save that fails opens the card again, with what was typed.
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		await vi.waitFor(() => expect(held).toHaveLength(4));
		expect(held[3].options.body.reports.map((row) => [row.participantId, row.bibleStudies])).toEqual([['p-10-2', 5]]);
		expect(studies(1).disabled).toBe(true);
		held[3].reject(Object.assign(new Error('Not now.'), { status: 503 }));
		await vi.waitFor(() => expect(studies(1).disabled).toBe(false));
		expect(studies(1).value).toBe('5');
	});

	it('names the month when no publisher is in scope', async () => {
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);
		await vi.waitFor(() => expect(held).toHaveLength(1));
		held[0].resolve(monthAnswer(10, 2026, []));
		await rendered;
		expect(container.textContent).toContain('No publishers were found in your groups for October 2026.');
	});

	it('places inactive publishers at the end of the list with an Inactive label', async () => {
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);
		await vi.waitFor(() => expect(held).toHaveLength(1));
		held[0].resolve({
			month: 10,
			year: 2026,
			groups: [{ id: 3, label: 'Group 3' }],
			reports: [
				report(10, 1, 'Inactive', { participantActive: false }),
				report(10, 2, 'Active', { participantActive: true }),
			],
		});
		await rendered;
		const cards = Array.from(container.querySelectorAll('.clm-ops-card'))
			.filter((card) => card.querySelector('input[type="checkbox"]'));
		expect(cards.map((card) => card.querySelector('.clm-ops-card-title')?.textContent)).toEqual([
			'Active Example',
			'Inactive Example',
		]);
		expect(cards[0].querySelector('.clm-ops-badge')).toBeNull();
		expect(cards[1].querySelector('.clm-ops-badge')?.textContent).toBe('Inactive');
	});

	it('preserves keyboard focus across group and status filter redraws without stealing focus on load', async () => {
		const { held, request } = heldRequests();
		const { container, rendered } = mount(request);
		const outsideButton = document.createElement('button');
		outsideButton.type = 'button';
		outsideButton.textContent = 'Outside';
		document.body.appendChild(outsideButton);
		outsideButton.focus();

		await vi.waitFor(() => expect(held).toHaveLength(1));
		held[0].resolve({
			month: 10,
			year: 2026,
			groups: [
				{ id: 3, label: 'Group 3' },
				{ id: 4, label: 'Group 4' },
			],
			reports: [
				report(10, 1, 'Ruth', { id: 'r-1', groupId: 3, ministry: true }),
				report(10, 2, 'Anele', { id: null, groupId: 4 }),
			],
		});
		await rendered;
		// Initial load must not steal focus from outside the filter bar.
		expect(document.activeElement).toBe(outsideButton);

		// Changing the group select keeps focus on the rebuilt select.
		const initialSelect = container.querySelector('[data-clm-fs-filter="group"]');
		expect(initialSelect).not.toBeNull();
		initialSelect.focus();
		initialSelect.value = '4';
		initialSelect.dispatchEvent(new Event('change', { bubbles: true }));
		const rebuiltSelect = container.querySelector('[data-clm-fs-filter="group"]');
		expect(rebuiltSelect).not.toBe(initialSelect);
		expect(document.activeElement).toBe(rebuiltSelect);
		expect(rebuiltSelect.value).toBe('4');

		// Clicking a status filter button (including one that yields an empty list) keeps focus on the rebuilt button.
		const reportedBtn = container.querySelector('[data-clm-fs-status="reported"]');
		reportedBtn.focus();
		reportedBtn.click();
		const rebuiltReportedBtn = container.querySelector('[data-clm-fs-status="reported"]');
		expect(rebuiltReportedBtn).not.toBe(reportedBtn);
		expect(rebuiltReportedBtn.getAttribute('aria-pressed')).toBe('true');
		expect(document.activeElement).toBe(rebuiltReportedBtn);
		expect(cards(container)).toHaveLength(0);

		// If groupSelect disappears on reload (<= 1 group), focus falls back to the first button in filtersBar.
		const currentSelect = container.querySelector('[data-clm-fs-filter="group"]');
		currentSelect.focus();
		const refreshBtn = buttonNamed(container, 'Refresh');
		// Trigger a reload without moving focus away from currentSelect.
		refreshBtn.dispatchEvent(new MouseEvent('click', { bubbles: true }));
		await vi.waitFor(() => expect(held).toHaveLength(2));
		held[1].resolve({
			month: 10,
			year: 2026,
			groups: [{ id: 3, label: 'Group 3' }],
			reports: [report(10, 1, 'Ruth', { id: 'r-1', groupId: 3, ministry: true })],
		});
		await vi.waitFor(() => expect(container.querySelector('[data-clm-fs-filter="group"]')).toBeNull());
		expect(document.activeElement).toBe(container.querySelector('[data-clm-fs-status="all"]'));
	});
});
