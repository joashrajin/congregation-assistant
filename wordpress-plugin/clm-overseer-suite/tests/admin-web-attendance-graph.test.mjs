// @vitest-environment jsdom
// iPhone/iPad web app (admin mode): Attendance has Record | Graph. The graph shows a service
// year's monthly averages (with the S-88 table) or every meeting over the last 3, 6 or 12
// months, each from one request, drawn as inline SVG that the app's CSP allows.
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
	attendanceAxis,
	attendancePath,
	normalizeRecentAttendance,
	normalizeServiceYearSummary,
	placeAxisLabels,
	recentWindowStart,
	renderOpsSection,
	serviceYearChoices,
	serviceYearLabel,
	serviceYearQuery,
	sliceRecent,
} from '../assets/admin-web-ops.mjs';

const SVG_NS = 'http://www.w3.org/2000/svg';
// Paths from this file (jsdom's URL is not one node:fs accepts).
const HERE = dirname(fileURLToPath(import.meta.url));
const SPLIT_FIXTURE = JSON.parse(readFileSync(resolve(HERE, '../../../contracts/fixtures/mobile-attendance-graphs-v1.json'), 'utf8'));
const SPLIT_KEYS = ['inPerson', 'online', 'inPersonAttendance', 'onlineAttendance'];
// The same answers from a plugin before 0.1.311, which has only totals: the single graph, as it always was.
const FIXTURE = JSON.parse(JSON.stringify(SPLIT_FIXTURE, (key, value) => (SPLIT_KEYS.includes(key) ? undefined : value)));
const OPS_SOURCE = readFileSync(resolve(HERE, '../assets/admin-web-ops.mjs'), 'utf8');
const SCOPES = ['attendance:read', 'attendance:write'];

const clone = (value) => JSON.parse(JSON.stringify(value));

function emptyServiceYear(serviceYear) {
	const months = [9, 10, 11, 12, 1, 2, 3, 4, 5, 6, 7, 8].map((month, index) => ({
		month,
		year: index < 4 ? serviceYear - 1 : serviceYear,
		midweek: { meetings: 0, total: 0, average: null },
		weekend: { meetings: 0, total: 0, average: null },
	}));
	return { serviceYear, months, averageAttendanceMonth: { midweek: null, weekend: null }, currentServiceYear: 2027 };
}

function monthAnswer() {
	return {
		month: 11,
		year: 2026,
		meetings: [{
			kind: 'midweek', weekStart: '2026-11-09', date: '2026-11-12', attendance: 101, skipped: false,
			manualSkip: false, skipReason: null, automaticSkip: false, automaticReason: null, circuitVisit: false,
		}],
		graphs: true,
	};
}

function defaultRoutes(method, path, options) {
	if (method === 'GET' && path === '/attendance') return monthAnswer();
	if (method === 'PUT' && path === '/attendance') return monthAnswer();
	if (path === '/attendance/service-year') {
		const asked = options && options.query && options.query.serviceYear;
		if (!asked || asked === '2027') return clone(FIXTURE.serviceYear);
		return emptyServiceYear(Number(asked));
	}
	if (path === '/attendance/recent') return clone(FIXTURE.recent);
	throw new Error('Unexpected request ' + method + ' ' + path);
}

// The shell's own element helper drops a falsy text (participant-web-app.mjs: `if (text)`),
// so a count of 0 must reach it as the string '0'.
function productionElement(tag, className = '', text = '') {
	const node = document.createElement(tag);
	if (className) node.className = className;
	if (text) node.textContent = text;
	return node;
}

async function mount({ scopes = SCOPES, routes = defaultRoutes, helpers = {} } = {}) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const requests = [];
	const ctx = {
		scopes,
		profile: {},
		request: vi.fn(async (method, path, options) => {
			requests.push({ method, path, options });
			return routes(method, path, options);
		}),
		helpers,
	};
	await renderOpsSection('attendance', container, ctx);
	return { container, requests, ctx };
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
const buttonNamed = (root, name) => [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === name);
const graphRequests = (requests) => requests.filter((request) => request.path !== '/attendance');
const averagesPanel = (container) => container.querySelector('select[name="attendanceServiceYear"]').closest('.clm-ops-graph');
const meetingsPanel = (container) => container.querySelector('select[name="attendanceRange"]').closest('.clm-ops-graph');
const rowTexts = (table) => [...table.querySelectorAll('tbody tr')].map((row) => [...row.children].map((cell) => cell.textContent));

async function openGraph(container) {
	buttonNamed(container, 'Graph').click();
	await flush();
}

async function openEveryMeeting(container) {
	await openGraph(container);
	buttonNamed(container, 'Every meeting').click();
	await flush();
}

function choose(select, value) {
	select.value = value;
	select.dispatchEvent(new Event('change'));
}

function deferred() {
	let resolve;
	let reject;
	const promise = new Promise((yes, no) => {
		resolve = yes;
		reject = no;
	});
	return { promise, resolve, reject };
}

afterEach(() => {
	vi.restoreAllMocks();
	document.body.replaceChildren();
});

describe('the shared fixture', () => {
	it('parses as the service year and the recent meetings the graph draws', () => {
		const summary = normalizeServiceYearSummary(FIXTURE.serviceYear, null);
		expect(summary.serviceYear).toBe(2027);
		expect(summary.currentServiceYear).toBe(2027);
		expect(summary.months.map((month) => month.month)).toEqual([9, 10, 11, 12, 1, 2, 3, 4, 5, 6, 7, 8]);
		// Without the keys of plugin 0.1.311 no meeting was counted in person or online.
		const none = { inPerson: { meetings: 0, total: 0, average: null }, online: { meetings: 0, total: 0, average: null } };
		expect(summary.months[0]).toEqual({
			month: 9, year: 2026,
			midweek: { meetings: 4, total: 412, average: 103, ...none },
			weekend: { meetings: 4, total: 520, average: 130, ...none },
		});
		expect(summary.averageAttendanceMonth).toEqual({ midweek: 101, weekend: 130 });

		const recent = normalizeRecentAttendance(FIXTURE.recent);
		expect(recent).toMatchObject({ today: '2026-11-15', from: '2025-11-16', to: '2026-11-15' });
		expect(recent.meetings).toHaveLength(8);
		expect(recent.meetings[4]).toEqual({
			kind: 'midweek', weekStart: '2026-09-28', date: '2026-09-29', attendance: 110, inPerson: null, online: null,
			skipped: false, circuitVisit: true,
		});
		// The server's window rule gives the answer's own start.
		expect(recentWindowStart(FIXTURE.recent.today, 12)).toBe(FIXTURE.recent.from);
	});
});

describe('Record | Graph', () => {
	it('opens on Record with one request for the shown month, and nothing for the graph', async () => {
		const { container, requests } = await mount();
		expect(buttonNamed(container, 'Record').getAttribute('aria-pressed')).toBe('true');
		expect(buttonNamed(container, 'Graph').getAttribute('aria-pressed')).toBe('false');
		expect(container.querySelector('.clm-ops-attendance-graph').hidden).toBe(true);
		expect(requests).toHaveLength(1);
		expect(requests[0].method).toBe('GET');
		expect(requests[0].path).toBe('/attendance');
		expect(typeof requests[0].options.query.month).toBe('string');
		expect(typeof requests[0].options.query.year).toBe('string');
		expect(container.querySelector('svg')).toBeNull();
	});

	it('shows Monthly averages first, from one request with no service year', async () => {
		const { container, requests } = await mount();
		await openGraph(container);
		expect(buttonNamed(container, 'Graph').getAttribute('aria-pressed')).toBe('true');
		expect(buttonNamed(container, 'Monthly averages').getAttribute('aria-pressed')).toBe('true');
		expect(container.querySelector('.clm-ops-attendance-record').hidden).toBe(true);
		expect(graphRequests(requests)).toEqual([
			{ method: 'GET', path: '/attendance/service-year', options: { query: {} } },
		]);
	});

	it('keeps typed counts in the Record view while the graph is shown', async () => {
		const { container } = await mount();
		const input = container.querySelector('.clm-ops-attendance-record input[inputmode="numeric"]');
		input.value = '120';
		await openGraph(container);
		buttonNamed(container, 'Record').click();
		expect(container.querySelector('.clm-ops-attendance-record input[inputmode="numeric"]').value).toBe('120');
	});

	it('never disables a view button to show the choice', async () => {
		const { container } = await mount();
		await openGraph(container);
		const switches = [...container.querySelectorAll('.clm-ops-segmented button')];
		expect(switches.map((button) => button.textContent)).toEqual(['Record', 'Graph', 'Monthly averages', 'Every meeting']);
		expect(switches.every((button) => !button.disabled)).toBe(true);
		expect(container.querySelector('.clm-ops-segmented').getAttribute('role')).toBe('group');
	});

	it('shows nothing and asks nothing without attendance:read', async () => {
		const { container, requests } = await mount({ scopes: ['participants:read'] });
		expect(requests).toHaveLength(0);
		expect(container.querySelector('.clm-ops-readonly').textContent).toContain('may not view meeting attendance');
		expect(buttonNamed(container, 'Graph')).toBeUndefined();
	});
});

describe('Monthly averages', () => {
	it('offers the current service year and the five before it, with WordPress labels', async () => {
		const { container } = await mount();
		await openGraph(container);
		const select = container.querySelector('select[name="attendanceServiceYear"]');
		expect([...select.options].map((option) => [option.value, option.textContent])).toEqual([
			['2027', '2027 (September 2026 – August 2027)'],
			['2026', '2026 (September 2025 – August 2026)'],
			['2025', '2025 (September 2024 – August 2025)'],
			['2024', '2024 (September 2023 – August 2024)'],
			['2023', '2023 (September 2022 – August 2023)'],
			['2022', '2022 (September 2021 – August 2022)'],
		]);
		expect(select.value).toBe('2027');
	});

	it('asks for another year with a string service year', async () => {
		const { container, requests } = await mount();
		await openGraph(container);
		choose(container.querySelector('select[name="attendanceServiceYear"]'), '2026');
		await flush();
		expect(graphRequests(requests).map((request) => request.options.query)).toEqual([{}, { serviceYear: '2026' }]);
		expect(container.querySelector('select[name="attendanceServiceYear"]').value).toBe('2026');
	});

	it('draws an SVG line chart made only of SVG elements, described for VoiceOver', async () => {
		const { container } = await mount();
		await openGraph(container);
		const svg = container.querySelector('svg.clm-ops-chart-svg');
		expect(svg.namespaceURI).toBe(SVG_NS);
		for (const node of svg.querySelectorAll('*')) expect(node.namespaceURI).toBe(SVG_NS);
		for (const node of container.querySelectorAll('.clm-ops-chart-key, .clm-ops-chart-key *')) expect(node.namespaceURI).toBe(SVG_NS);
		expect(svg.getAttribute('role')).toBe('slider');
		expect(svg.getAttribute('tabindex')).toBe('0');
		expect(svg.getAttribute('focusable')).toBeNull();
		expect(svg.getAttribute('aria-valuemin')).toBe('1');
		expect(svg.getAttribute('aria-valuemax')).toBe('12');
		expect(svg.getAttribute('aria-valuenow')).toBe('1');
		expect(svg.getAttribute('aria-valuetext')).toBe('No month chosen');
		expect(svg.getAttribute('aria-label')).toBe(
			'Line graph of average attendance each month, September 2026 to August 2027. ' +
			'Midweek: lowest 99, highest 103. Weekend: lowest 125, highest 135. The numbers are listed below.'
		);
		expect(svg.getAttribute('viewBox')).toBe('0 0 640 320');
		expect(container.querySelector('.clm-ops-graph-lead').textContent).toBe('Average attendance each month: midweek 101, weekend 130.');
	});

	it('breaks a line where a month has no average, and marks only counted months', async () => {
		const { container } = await mount();
		await openGraph(container);
		const svg = container.querySelector('svg.clm-ops-chart-svg');
		const midweek = svg.querySelectorAll('path.clm-ops-chart-line--midweek');
		const weekend = svg.querySelectorAll('path.clm-ops-chart-line--weekend');
		expect(midweek).toHaveLength(1);
		expect(weekend).toHaveLength(1);
		// Midweek: September and November, with October missing between them.
		expect(midweek[0].getAttribute('d').match(/M/g)).toHaveLength(2);
		expect(midweek[0].getAttribute('d')).not.toContain('L');
		// Weekend: September, October and November joined.
		expect(weekend[0].getAttribute('d').match(/M/g)).toHaveLength(1);
		expect(weekend[0].getAttribute('d').match(/L/g)).toHaveLength(2);
		expect(weekend[0].getAttribute('stroke-dasharray')).toBe('8 5');
		expect(weekend[0].getAttribute('fill')).toBe('none');
		// Circles for midweek, squares for weekend, so colour is never the only cue.
		expect(svg.querySelectorAll('circle.clm-ops-chart-point--midweek')).toHaveLength(2);
		expect(svg.querySelectorAll('rect.clm-ops-chart-point--weekend')).toHaveLength(3);
		const xs = [...svg.querySelectorAll('rect.clm-ops-chart-point--weekend')].map((rect) => Number(rect.getAttribute('x')));
		expect(xs).toEqual([...xs].sort((a, b) => a - b));
		// The latest values beside the last points.
		expect([...svg.querySelectorAll('.clm-ops-chart-value')].map((text) => text.textContent)).toEqual(['99', '125']);
	});

	it('has a legend naming both meetings with their line and marker', async () => {
		const { container } = await mount();
		await openGraph(container);
		const items = [...container.querySelectorAll('.clm-ops-chart-legend li')];
		expect(items.map((item) => item.textContent)).toEqual(['Midweek meeting', 'Weekend meeting']);
		expect(items[0].querySelector('svg').getAttribute('aria-hidden')).toBe('true');
		expect(items[0].querySelector('circle')).not.toBeNull();
		expect(items[1].querySelector('rect')).not.toBeNull();
		expect(items[1].querySelector('line').getAttribute('stroke-dasharray')).toBe('8 5');
	});

	it('labels the twelve months along the bottom without overlapping, with the years', async () => {
		const { container } = await mount();
		await openGraph(container);
		const labels = [...container.querySelectorAll('.clm-ops-chart-x text')];
		const months = labels.filter((text) => !text.classList.contains('clm-ops-chart-axis--year')).map((text) => text.textContent);
		expect(months).toEqual(['Sep', 'Oct', 'Nov', 'Dec', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug']);
		expect(labels.filter((text) => text.classList.contains('clm-ops-chart-axis--year')).map((text) => text.textContent))
			.toEqual(['2026', '2027']);
		expect([...container.querySelectorAll('.clm-ops-chart-grid text')].map((text) => text.textContent)).toEqual(['0', '50', '100', '150']);
	});

	it('thins the month labels on a narrow iPhone so none touch', async () => {
		vi.spyOn(Element.prototype, 'clientWidth', 'get').mockReturnValue(311);
		const { container } = await mount();
		await openGraph(container);
		const svg = container.querySelector('svg.clm-ops-chart-svg');
		expect(svg.getAttribute('width')).toBe('311');
		const months = [...container.querySelectorAll('.clm-ops-chart-x text:not(.clm-ops-chart-axis--year)')];
		expect(months.map((text) => text.textContent)).toEqual(['Sep', 'Nov', 'Jan', 'Mar', 'May', 'Jul']);
		const xs = months.map((text) => Number(text.getAttribute('x')));
		const width = 3 * 15 * 0.62;
		for (let i = 1; i < xs.length; i += 1) expect(xs[i] - xs[i - 1]).toBeGreaterThan(width + 8);
	});

	it('shows the S-88 table with WordPress columns, dashes for nothing counted and a recorded 0', async () => {
		const answer = clone(FIXTURE.serviceYear);
		answer.months[1].midweek = { meetings: 1, total: 0, average: 0 };
		const { container } = await mount({
			helpers: { element: productionElement },
			routes: (method, path, options) => (path === '/attendance/service-year' ? answer : defaultRoutes(method, path, options)),
		});
		await openGraph(container);
		const table = container.querySelector('table.clm-ops-table--s88');
		expect([...table.querySelectorAll('caption > span')].map((span) => span.textContent)).toEqual([
			'Congregation Meeting Attendance Record (S-88)',
			'Service year 2027 (September 2026 – August 2027)',
		]);
		const headers = [...table.querySelectorAll('thead th')];
		expect(headers.map((th) => th.textContent)).toEqual([
			'Month', 'Midweek meetings', 'Midweek total', 'Midweek weekly average',
			'Weekend meetings', 'Weekend total', 'Weekend weekly average',
		]);
		expect(headers.every((th) => th.getAttribute('scope') === 'col')).toBe(true);
		const rows = rowTexts(table);
		expect(rows).toHaveLength(12);
		expect(rows[0]).toEqual(['September 2026', '4', '412', '103', '4', '520', '130']);
		expect(rows[1]).toEqual(['October 2026', '1', '0', '0', '4', '540', '135']);
		expect(rows[3]).toEqual(['December 2026', '—', '—', '—', '—', '—', '—']);
		expect(rows[11][0]).toBe('August 2027');
		expect(table.querySelectorAll('tbody th[scope="row"]')).toHaveLength(12);
		const foot = [...table.querySelectorAll('tfoot tr > *')].map((cell) => cell.textContent);
		expect(foot).toEqual(['Average attendance each month', '', '', '101', '', '', '130']);
		const region = table.closest('.clm-ops-table-scroll');
		expect(region.getAttribute('role')).toBe('region');
		expect(region.tabIndex).toBe(0);
		// Production's helper keeps every number too.
		expect(container.querySelector('.clm-ops-graph-lead').textContent).toBe('Average attendance each month: midweek 101, weekend 130.');
		expect([...container.querySelectorAll('.clm-ops-chart-grid text')][0].textContent).toBe('0');
	});

	it('says so instead of drawing an empty chart for a year with nothing recorded', async () => {
		const { container } = await mount();
		await openGraph(container);
		choose(container.querySelector('select[name="attendanceServiceYear"]'), '2023');
		await flush();
		const panel = averagesPanel(container);
		expect(panel.querySelector('svg')).toBeNull();
		expect(panel.querySelector('.clm-ops-graph-empty').textContent).toBe('No attendance has been recorded for this service year yet.');
		expect(rowTexts(panel.querySelector('table'))[0]).toEqual(['September 2022', '—', '—', '—', '—', '—', '—']);
	});

	it('reads out a tapped month below the chart', async () => {
		const { container } = await mount();
		await openGraph(container);
		const svg = container.querySelector('svg.clm-ops-chart-svg');
		const readout = container.querySelector('.clm-ops-chart-readout');
		expect(readout.getAttribute('role')).toBe('status');
		expect(readout.textContent).toBe('Tap the graph to see a month’s figures. With a keyboard, use the arrow keys.');
		svg.getBoundingClientRect = () => ({ left: 0, top: 0, width: 320, height: 160, right: 320, bottom: 160 });
		const october = [...container.querySelectorAll('.clm-ops-chart-x text')].find((text) => text.textContent === 'Oct');
		svg.dispatchEvent(new MouseEvent('click', { bubbles: true, clientX: Number(october.getAttribute('x')) / 2 }));
		expect(readout.textContent).toBe('October 2026. Midweek: no meetings counted. Weekend: average 135 · 4 meetings · 540 in all.');
		expect(svg.getAttribute('aria-valuenow')).toBe('2');
		expect(svg.getAttribute('aria-valuetext')).toBe(readout.textContent);
		expect(svg.querySelector('.clm-ops-chart-crosshair').getAttribute('visibility')).toBe('visible');
	});

	it('operates as a keyboard ARIA slider across all 12 months and avoids duplicate live-region speech while focused', async () => {
		const { container } = await mount();
		await openGraph(container);
		const svg = container.querySelector('svg.clm-ops-chart-svg');
		const readout = container.querySelector('.clm-ops-chart-readout');
		const crosshair = svg.querySelector('.clm-ops-chart-crosshair');

		const press = (key, init = {}) => {
			const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init });
			svg.dispatchEvent(event);
			return event;
		};

		// Focus suppresses live-region chatter while the focused slider announces aria-valuetext.
		expect(readout.getAttribute('aria-live')).toBeNull();
		svg.focus();
		expect(document.activeElement).toBe(svg);
		expect(readout.getAttribute('aria-live')).toBe('off');

		// Escape with nothing chosen is left to the browser and changes nothing.
		expect(press('Escape').defaultPrevented).toBe(false);
		expect(crosshair.getAttribute('visibility')).toBe('hidden');
		expect(svg.getAttribute('aria-valuetext')).toBe('No month chosen');
		expect(readout.textContent).toBe('Tap the graph to see a month’s figures. With a keyboard, use the arrow keys.');

		// First ArrowRight selects the first month (September 2026).
		expect(press('ArrowRight').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('1');
		expect(readout.textContent).toBe(
			'September 2026. Midweek: average 103 · 4 meetings · 412 in all. Weekend: average 130 · 4 meetings · 520 in all.'
		);
		expect(svg.getAttribute('aria-valuetext')).toBe(readout.textContent);
		expect(crosshair.getAttribute('visibility')).toBe('visible');
		const sepX = Number(crosshair.getAttribute('x1'));

		// ArrowUp steps forward; ArrowDown steps back; ArrowLeft clamps at 1.
		expect(press('ArrowUp').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('2');
		expect(readout.textContent).toContain('October 2026.');
		expect(Number(crosshair.getAttribute('x1'))).toBeGreaterThan(sepX);

		expect(press('ArrowDown').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('1');
		expect(press('ArrowLeft').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('1');

		// PageUp / PageDown jump by a quarter (3 months for a 12-month chart), End / Home jump to bounds.
		expect(press('PageUp').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('4');
		expect(readout.textContent).toContain('December 2026.');

		expect(press('End').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('12');
		expect(readout.textContent).toContain('August 2027.');
		expect(press('ArrowRight').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('12');

		expect(press('PageDown').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('9');
		expect(readout.textContent).toContain('May 2027.');

		expect(press('Home').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('1');
		expect(readout.textContent).toContain('September 2026.');

		// Unhandled or modified keys are not intercepted.
		expect(press('Tab').defaultPrevented).toBe(false);
		expect(press('ArrowRight', { altKey: true }).defaultPrevented).toBe(false);
		expect(svg.getAttribute('aria-valuenow')).toBe('1');

		// Escape clears the selection and restores the hint.
		expect(press('Escape').defaultPrevented).toBe(true);
		expect(crosshair.getAttribute('visibility')).toBe('hidden');
		expect(readout.classList.contains('clm-ops-chart-readout--hint')).toBe(true);
		expect(readout.textContent).toBe('Tap the graph to see a month’s figures. With a keyboard, use the arrow keys.');
		expect(svg.getAttribute('aria-valuenow')).toBe('1');
		expect(svg.getAttribute('aria-valuetext')).toBe('No month chosen');

		// A second Escape has nothing left to clear, so it is not taken.
		expect(press('Escape').defaultPrevented).toBe(false);

		// ArrowLeft from unselected starts at the last month.
		expect(press('ArrowLeft').defaultPrevented).toBe(true);
		expect(svg.getAttribute('aria-valuenow')).toBe('12');
		expect(readout.textContent).toContain('August 2027.');

		// Blur restores implicit role="status" announcements for pointer clicks.
		svg.blur();
		expect(readout.getAttribute('aria-live')).toBeNull();
	});

	it('preserves the selected month and focus when the chart redraws at a new width', async () => {
		let currentWidth = 640;
		vi.spyOn(Element.prototype, 'clientWidth', 'get').mockImplementation(() => currentWidth);
		const { container } = await mount();
		await openGraph(container);
		const panel = averagesPanel(container);
		const firstSvg = panel.querySelector('svg.clm-ops-chart-svg');
		firstSvg.focus();
		firstSvg.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true }));
		firstSvg.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true }));
		expect(firstSvg.getAttribute('aria-valuenow')).toBe('2');

		// Switching away and back at a narrower width invokes redrawIfResized().
		buttonNamed(container, 'Every meeting').click();
		await flush();
		currentWidth = 340;
		buttonNamed(container, 'Monthly averages').click();

		const redrawnSvg = panel.querySelector('svg.clm-ops-chart-svg');
		const readout = panel.querySelector('.clm-ops-chart-readout');
		expect(redrawnSvg).not.toBe(firstSvg);
		expect(redrawnSvg.getAttribute('width')).toBe('340');
		expect(redrawnSvg.getAttribute('aria-valuenow')).toBe('2');
		expect(redrawnSvg.getAttribute('aria-valuetext')).toContain('October 2026.');
		expect(readout.textContent).toContain('October 2026.');
		expect(readout.classList.contains('clm-ops-chart-readout--hint')).toBe(false);
		expect(redrawnSvg.querySelector('.clm-ops-chart-crosshair').getAttribute('visibility')).toBe('visible');
	});

	it('does not rewrite the status readout when a redraw restores the same choice, and focuses the new chart without scrolling', async () => {
		let currentWidth = 640;
		vi.spyOn(Element.prototype, 'clientWidth', 'get').mockImplementation(() => currentWidth);
		const { container } = await mount();
		await openGraph(container);
		const panel = averagesPanel(container);
		const readout = panel.querySelector('.clm-ops-chart-readout');
		const observer = new MutationObserver(() => {});
		const textChanges = () => observer.takeRecords().filter((record) => record.type !== 'attributes').length;
		const redrawAt = async (width) => {
			buttonNamed(container, 'Every meeting').click();
			await flush();
			currentWidth = width;
			buttonNamed(container, 'Monthly averages').click();
			return panel.querySelector('svg.clm-ops-chart-svg');
		};
		observer.observe(readout, { childList: true, characterData: true, subtree: true, attributes: true });

		// Nothing chosen: the hint stays as it is.
		const firstSvg = panel.querySelector('svg.clm-ops-chart-svg');
		const hint = readout.textContent;
		const secondSvg = await redrawAt(500);
		expect(secondSvg).not.toBe(firstSvg);
		expect(readout.textContent).toBe(hint);
		expect(textChanges()).toBe(0);

		// A month chosen, focus elsewhere: the same words are not written again.
		secondSvg.focus();
		secondSvg.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true }));
		secondSvg.blur();
		const chosen = readout.textContent;
		expect(chosen).not.toBe(hint);
		expect(textChanges()).toBeGreaterThan(0);
		const thirdSvg = await redrawAt(340);
		expect(thirdSvg.getAttribute('width')).toBe('340');
		expect(thirdSvg.getAttribute('aria-valuetext')).toBe(chosen);
		expect(readout.textContent).toBe(chosen);
		expect(textChanges()).toBe(0);

		// With the chart focused, the new chart takes the focus where it stands.
		thirdSvg.focus();
		const focus = vi.spyOn(window.SVGElement.prototype, 'focus');
		// Away and back at once: a hidden chart loses the focus at the next drawn frame, as in a browser.
		buttonNamed(container, 'Every meeting').click();
		currentWidth = 420;
		buttonNamed(container, 'Monthly averages').click();
		const fourthSvg = panel.querySelector('svg.clm-ops-chart-svg');
		expect(fourthSvg).not.toBe(thirdSvg);
		expect(document.activeElement).toBe(fourthSvg);
		expect(focus).toHaveBeenCalledTimes(1);
		expect(focus).toHaveBeenCalledWith({ preventScroll: true });
		expect(textChanges()).toBe(0);
		observer.disconnect();
	});

	it('drops an answer that arrives after a newer year was chosen', async () => {
		const pending = {};
		const { container } = await mount({
			routes: (method, path, options) => {
				if (path !== '/attendance/service-year') return defaultRoutes(method, path, options);
				const year = (options.query && options.query.serviceYear) || 'current';
				pending[year] = deferred();
				return pending[year].promise;
			},
		});
		await openGraph(container);
		pending.current.resolve(clone(FIXTURE.serviceYear));
		await flush();
		const select = container.querySelector('select[name="attendanceServiceYear"]');
		choose(select, '2026');
		choose(select, '2025');
		pending['2025'].resolve(emptyServiceYear(2025));
		await flush();
		pending['2026'].resolve(emptyServiceYear(2026));
		await flush();
		const caption = averagesPanel(container).querySelector('caption').textContent;
		expect(caption).toContain('Service year 2025 (');
		expect(select.value).toBe('2025');
	});

	it('shows the exact server error, keeps the year choice usable and retries on Refresh', async () => {
		let fail = true;
		const { container, requests } = await mount({
			routes: (method, path, options) => {
				if (path === '/attendance/service-year' && fail) {
					const error = new Error('Meeting attendance requires access to every active group.');
					error.status = 403;
					error.code = 'congregation_scope_required';
					throw error;
				}
				return defaultRoutes(method, path, options);
			},
		});
		await openGraph(container);
		const alert = container.querySelector('[role="alert"]');
		expect(alert.hidden).toBe(false);
		expect(alert.textContent).toBe('Meeting attendance requires access to every active group. (status 403, congregation_scope_required)');
		const panel = averagesPanel(container);
		expect(panel.querySelector('.clm-ops-graph-body .clm-ops-message').textContent).toBe('Monthly averages unavailable. Refresh to try again.');
		expect(panel.querySelector('.clm-ops-graph-body button[data-clm-retry="1"]').textContent).toBe('Try again');

		fail = false;
		buttonNamed(panel, 'Refresh').click();
		await flush();
		expect(alert.hidden).toBe(true);
		expect(panel.querySelector('svg')).not.toBeNull();
		expect(graphRequests(requests)).toHaveLength(2);
	});

	it('refuses figures that are out of shape rather than drawing them', async () => {
		const answer = clone(FIXTURE.serviceYear);
		answer.months.pop();
		const { container } = await mount({
			routes: (method, path, options) => (path === '/attendance/service-year' ? answer : defaultRoutes(method, path, options)),
		});
		await openGraph(container);
		expect(container.querySelector('[role="alert"]').textContent).toBe('WordPress sent the attendance figures in an unexpected form.');
		expect(container.querySelector('svg')).toBeNull();
	});
});

describe('Every meeting', () => {
	it('asks once with no parameters and shows the last 6 months by default', async () => {
		const { container, requests } = await mount();
		await openEveryMeeting(container);
		expect(graphRequests(requests)).toEqual([
			{ method: 'GET', path: '/attendance/service-year', options: { query: {} } },
			{ method: 'GET', path: '/attendance/recent', options: { query: {} } },
		]);
		const select = container.querySelector('select[name="attendanceRange"]');
		expect([...select.options].map((option) => [option.value, option.textContent])).toEqual([
			['3', 'Last 3 months'], ['6', 'Last 6 months'], ['12', 'Last 12 months'],
		]);
		expect(select.value).toBe('6');
		const panel = meetingsPanel(container);
		expect(panel.querySelector('.clm-ops-graph-lead').textContent).toBe('16 May 2026 to 15 November 2026');
		expect(panel.querySelector('svg.clm-ops-chart-svg').getAttribute('aria-label')).toBe(
			'Line graph of attendance at every meeting, 16 May 2026 to 15 November 2026. ' +
			'Midweek: lowest 101, highest 110. Weekend: lowest 142, highest 142. The meetings are listed below.'
		);
	});

	it('lists every meeting newest first, with not held and not recorded', async () => {
		const { container } = await mount();
		await openEveryMeeting(container);
		const panel = meetingsPanel(container);
		const details = panel.querySelector('details.clm-ops-details');
		expect(details.querySelector('summary').textContent).toBe('List of meetings (6)');
		expect([...details.querySelectorAll('caption > span')].map((span) => span.textContent))
			.toEqual(['Every meeting, newest first', '16 May 2026 to 15 November 2026']);
		expect(rowTexts(details.querySelector('table'))).toEqual([
			['15 November 2026', 'Weekend', 'Not recorded'],
			['12 November 2026', 'Midweek', '101'],
			['4 October 2026', 'Weekend', '142'],
			['29 September 2026', 'Midweek (circuit visit week)', '110'],
			['5 July 2026', 'Weekend', 'Not held'],
			['2 July 2026', 'Midweek', 'Not held'],
		]);
		expect([...details.querySelectorAll('thead th')].map((th) => th.textContent)).toEqual(['Date', 'Meeting', 'Attendance']);
		expect(details.querySelectorAll('tbody th[scope="row"]')).toHaveLength(6);
	});

	it('plots counted meetings only, placed by date', async () => {
		const { container } = await mount();
		await openEveryMeeting(container);
		const svg = meetingsPanel(container).querySelector('svg.clm-ops-chart-svg');
		const midweek = [...svg.querySelectorAll('circle.clm-ops-chart-point--midweek')].map((circle) => Number(circle.getAttribute('cx')));
		const weekend = [...svg.querySelectorAll('rect.clm-ops-chart-point--weekend')];
		expect(midweek).toHaveLength(2);
		expect(midweek[0]).toBeLessThan(midweek[1]);
		expect(weekend).toHaveLength(1);
		// 4 October sits between 29 September and 12 November.
		const weekendX = Number(weekend[0].getAttribute('x')) + Number(weekend[0].getAttribute('width')) / 2;
		expect(weekendX).toBeGreaterThan(midweek[0]);
		expect(weekendX).toBeLessThan(midweek[1]);
		// The held-but-uncounted and not-held meetings leave gaps.
		expect(svg.querySelector('path.clm-ops-chart-line--weekend').getAttribute('d')).toMatch(/^M[\d.]+ [\d.]+$/);
		const months = [...svg.querySelectorAll('.clm-ops-chart-x text:not(.clm-ops-chart-axis--year)')].map((text) => text.textContent);
		// On the first of each month; the part-month the window starts in (May) has no label.
		expect(months).toEqual(['Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov']);
		expect([...svg.querySelectorAll('.clm-ops-chart-axis--year')].map((text) => text.textContent)).toEqual(['2026']);
	});

	it('cuts 3 and 12 months from the same answer without asking again', async () => {
		const { container, requests } = await mount();
		await openEveryMeeting(container);
		const select = container.querySelector('select[name="attendanceRange"]');
		const panel = meetingsPanel(container);
		choose(select, '3');
		expect(rowTexts(panel.querySelector('details table')).map((row) => row[0])).toEqual([
			'15 November 2026', '12 November 2026', '4 October 2026', '29 September 2026',
		]);
		expect(panel.querySelector('.clm-ops-graph-lead').textContent).toBe('16 August 2026 to 15 November 2026');
		choose(select, '12');
		expect(rowTexts(panel.querySelector('details table'))).toHaveLength(8);
		expect(panel.querySelector('.clm-ops-graph-lead').textContent).toBe('16 November 2025 to 15 November 2026');
		const years = [...panel.querySelectorAll('.clm-ops-chart-axis--year')].map((text) => text.textContent);
		expect(years).toEqual(['2025', '2026']);
		// A week apart is too crowded for markers on 12 months: only points with no neighbour keep one.
		const svg = panel.querySelector('svg.clm-ops-chart-svg');
		expect(svg.querySelectorAll('circle.clm-ops-chart-point--midweek')).toHaveLength(1);
		expect(svg.querySelectorAll('rect.clm-ops-chart-point--weekend')).toHaveLength(2);
		expect(graphRequests(requests).filter((request) => request.path === '/attendance/recent')).toHaveLength(1);
	});

	it('says so when nothing was counted in the window', async () => {
		const answer = clone(FIXTURE.recent);
		answer.meetings = answer.meetings.map((meeting) => ({ ...meeting, attendance: null }));
		const { container } = await mount({
			routes: (method, path, options) => (path === '/attendance/recent' ? answer : defaultRoutes(method, path, options)),
		});
		await openEveryMeeting(container);
		const panel = meetingsPanel(container);
		expect(panel.querySelector('svg')).toBeNull();
		expect(panel.querySelector('.clm-ops-graph-empty').textContent).toBe('No meetings were counted in the last 6 months.');
		expect(panel.querySelector('details summary').textContent).toBe('List of meetings (6)');
	});

	it('reads out a tapped meeting', async () => {
		const { container } = await mount();
		await openEveryMeeting(container);
		const panel = meetingsPanel(container);
		const svg = panel.querySelector('svg.clm-ops-chart-svg');
		const readout = panel.querySelector('.clm-ops-chart-readout');
		expect(svg.getAttribute('role')).toBe('slider');
		expect(svg.getAttribute('tabindex')).toBe('0');
		expect(svg.getAttribute('focusable')).toBeNull();
		expect(svg.getAttribute('aria-valuemin')).toBe('1');
		expect(svg.getAttribute('aria-valuemax')).toBe('6');
		expect(svg.getAttribute('aria-valuetext')).toBe('No meeting chosen');
		expect(readout.textContent).toBe('Tap the graph to see a meeting’s count. With a keyboard, use the arrow keys.');
		svg.getBoundingClientRect = () => ({ left: 0, top: 0, width: 640, height: 320, right: 640, bottom: 320 });
		const point = svg.querySelector('circle.clm-ops-chart-point--midweek');
		svg.dispatchEvent(new MouseEvent('click', { bubbles: true, clientX: Number(point.getAttribute('cx')) }));
		expect(readout.textContent)
			.toBe('Tuesday, 29 September 2026 · Midweek · 110 (circuit visit week)');
		expect(svg.getAttribute('aria-valuenow')).toBe('3');
		expect(svg.getAttribute('aria-valuetext')).toBe(readout.textContent);
	});

	it('supports keyboard slider navigation on Every meeting and preserves focus on resize', async () => {
		let currentWidth = 640;
		vi.spyOn(Element.prototype, 'clientWidth', 'get').mockImplementation(() => currentWidth);
		const { container } = await mount();
		await openEveryMeeting(container);
		const panel = meetingsPanel(container);
		const svg = panel.querySelector('svg.clm-ops-chart-svg');
		const readout = panel.querySelector('.clm-ops-chart-readout');

		svg.focus();
		expect(document.activeElement).toBe(svg);
		expect(readout.getAttribute('aria-live')).toBe('off');

		svg.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true }));
		expect(svg.getAttribute('aria-valuenow')).toBe('1');
		expect(readout.textContent).toBe('Thursday, 2 July 2026 · Midweek · Not held');

		svg.dispatchEvent(new KeyboardEvent('keydown', { key: 'PageUp', bubbles: true, cancelable: true }));
		expect(svg.getAttribute('aria-valuenow')).toBe('3');
		expect(readout.textContent).toBe('Tuesday, 29 September 2026 · Midweek · 110 (circuit visit week)');

		svg.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true, cancelable: true }));
		expect(svg.getAttribute('aria-valuenow')).toBe('6');
		expect(readout.textContent).toBe('Sunday, 15 November 2026 · Weekend · Not recorded');

		// Redraw while focused keeps both selection and focus on the new SVG.
		currentWidth = 360;
		buttonNamed(container, 'Record').click();
		buttonNamed(container, 'Graph').click();
		await flush();
		const redrawn = panel.querySelector('svg.clm-ops-chart-svg');
		expect(redrawn).not.toBe(svg);
		expect(document.activeElement).toBe(redrawn);
		expect(panel.querySelector('.clm-ops-chart-readout').getAttribute('aria-live')).toBe('off');
		expect(redrawn.getAttribute('width')).toBe('360');
		expect(redrawn.getAttribute('aria-valuenow')).toBe('6');
		expect(redrawn.getAttribute('aria-valuetext')).toBe('Sunday, 15 November 2026 · Weekend · Not recorded');
		expect(panel.querySelector('.clm-ops-chart-readout').textContent)
			.toBe('Sunday, 15 November 2026 · Weekend · Not recorded');

		redrawn.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
		expect(redrawn.querySelector('.clm-ops-chart-crosshair').getAttribute('visibility')).toBe('hidden');
		expect(panel.querySelector('.clm-ops-chart-readout').textContent)
			.toBe('Tap the graph to see a meeting’s count. With a keyboard, use the arrow keys.');
		expect(redrawn.getAttribute('aria-valuetext')).toBe('No meeting chosen');
	});
});

describe('loading', () => {
	it('reuses what each view loaded when switching, and asks again on that view’s Refresh', async () => {
		const { container, requests } = await mount();
		await openEveryMeeting(container);
		buttonNamed(container, 'Monthly averages').click();
		buttonNamed(container, 'Every meeting').click();
		buttonNamed(container, 'Record').click();
		buttonNamed(container, 'Graph').click();
		await flush();
		expect(graphRequests(requests).map((request) => request.path)).toEqual(['/attendance/service-year', '/attendance/recent']);
		buttonNamed(meetingsPanel(container), 'Refresh').click();
		await flush();
		expect(graphRequests(requests).map((request) => request.path))
			.toEqual(['/attendance/service-year', '/attendance/recent', '/attendance/recent']);
	});

	it('loads the graph afresh after attendance is saved', async () => {
		const { container, requests } = await mount();
		await openGraph(container);
		buttonNamed(container, 'Record').click();
		container.querySelector('.clm-ops-attendance-record input[inputmode="numeric"]').value = '104';
		const save = buttonNamed(container, 'Save attendance');
		save.click();
		save.click();
		await flush();
		expect(requests.filter((request) => request.method === 'PUT')).toHaveLength(1);
		await openGraph(container);
		expect(graphRequests(requests).filter((request) => request.path === '/attendance/service-year')).toHaveLength(2);
	});

	it('reloads a graph on screen when a save lands behind it, and leaves its alert alone', async () => {
		const put = deferred();
		let saved = false;
		const { container, requests } = await mount({
			routes: (method, path, options) => {
				if (method === 'PUT' && path === '/attendance') return put.promise;
				// The Record view's own reload after the save fails, out of sight.
				if (method === 'GET' && path === '/attendance' && saved) throw new Error('Meeting attendance could not be read safely.');
				if (path === '/attendance/service-year' && saved) {
					const answer = clone(FIXTURE.serviceYear);
					answer.averageAttendanceMonth.midweek = 140;
					return answer;
				}
				return defaultRoutes(method, path, options);
			},
		});
		await openGraph(container);
		buttonNamed(container, 'Record').click();
		container.querySelector('.clm-ops-attendance-record input[inputmode="numeric"]').value = '140';
		const save = buttonNamed(container, 'Save attendance');
		save.click();
		save.click();
		await flush();
		// Back on the graph while the save is still on its way: what was loaded shows.
		await openGraph(container);
		const serviceYearRequests = () => graphRequests(requests).filter((request) => request.path === '/attendance/service-year');
		expect(serviceYearRequests()).toHaveLength(1);
		saved = true;
		put.resolve(monthAnswer());
		await flush();
		await flush();
		expect(serviceYearRequests()).toHaveLength(2);
		expect(container.querySelector('.clm-ops-graph-lead').textContent).toBe('Average attendance each month: midweek 140, weekend 130.');
		expect(container.querySelector('[role="alert"]').hidden).toBe(true);
	});

	it('keeps the error to the view it belongs to', async () => {
		const { container } = await mount({
			routes: (method, path, options) => {
				if (path === '/attendance/recent') throw new Error('Meeting attendance could not be read safely.');
				return defaultRoutes(method, path, options);
			},
		});
		await openEveryMeeting(container);
		const alert = container.querySelector('[role="alert"]');
		expect(alert.hidden).toBe(false);
		expect(meetingsPanel(container).querySelector('.clm-ops-graph-body .clm-ops-message').textContent)
			.toBe('Meeting headcounts unavailable. Refresh to try again.');
		expect(meetingsPanel(container).querySelector('.clm-ops-graph-body button[data-clm-retry="1"]').textContent)
			.toBe('Try again');
		buttonNamed(container, 'Monthly averages').click();
		expect(alert.hidden).toBe(true);
		buttonNamed(container, 'Every meeting').click();
		expect(alert.hidden).toBe(false);
	});
});

// Plugin 0.1.311: meetings counted in person and online.
function splitRoutes(answers = {}) {
	return (method, path, options) => {
		if (path === '/attendance/service-year' && !(options && options.query && options.query.serviceYear)) {
			return clone(answers.serviceYear || SPLIT_FIXTURE.serviceYear);
		}
		if (path === '/attendance/recent') return clone(answers.recent || SPLIT_FIXTURE.recent);
		return defaultRoutes(method, path, options);
	};
}

const charts = (panel) => [...panel.querySelectorAll('figure.clm-ops-chart')];
const chartTitles = (panel) => [...panel.querySelectorAll('h3.clm-ops-chart-title')].map((title) => title.textContent);
const axisTexts = (figure) => [...figure.querySelectorAll('.clm-ops-chart-grid text')].map((text) => text.textContent);
const linePath = (figure, kind) => {
	const path = figure.querySelector(`path.clm-ops-chart-line--${kind}`);
	return path ? path.getAttribute('d') : null;
};

function pressOn(figure, key) {
	figure.querySelector('svg.clm-ops-chart-svg').dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
	// A number stays on the line of its name, with a space that does not break.
	return figure.querySelector('.clm-ops-chart-readout').textContent.replaceAll('\u00a0', ' ');
}

describe('In person and online', () => {
	it('draws Midweek and Weekend one under the other, each with three lines, on one scale from 0', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openEveryMeeting(container);
		for (const panel of [averagesPanel(container), meetingsPanel(container)]) {
			expect(chartTitles(panel)).toEqual(['Midweek', 'Weekend']);
			const figures = charts(panel);
			expect(figures).toHaveLength(2);
			for (const figure of figures) {
				expect([...figure.querySelectorAll('.clm-ops-chart-legend li')].map((item) => item.textContent)).toEqual(['Total', 'In person', 'Online']);
				expect([...figure.querySelectorAll('.clm-ops-chart-series')].map((group) => group.getAttribute('class').split('--')[1]))
					.toEqual(['total', 'in-person', 'online']);
				expect(axisTexts(figure)).toEqual(['0', '50', '100', '150']);
			}
			expect(panel.querySelector('.clm-ops-chart-series--midweek, .clm-ops-chart-series--weekend')).toBeNull();
		}
	});

	it('tells the three lines apart by dash and marker, not only by colour', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openGraph(container);
		for (const figure of charts(averagesPanel(container))) {
			const keys = [...figure.querySelectorAll('.clm-ops-chart-key')];
			expect(keys.map((key) => key.querySelector('line').getAttribute('stroke-dasharray'))).toEqual([null, '7 4', '2 4']);
			expect(keys.map((key) => key.lastElementChild.tagName)).toEqual(['circle', 'rect', 'path']);
		}
		const weekend = charts(averagesPanel(container))[1].querySelector('svg.clm-ops-chart-svg');
		// September, October and November have a total; the split began in October.
		expect(weekend.querySelectorAll('circle.clm-ops-chart-point--total')).toHaveLength(3);
		expect(weekend.querySelectorAll('rect.clm-ops-chart-point--in-person')).toHaveLength(2);
		expect(weekend.querySelectorAll('path.clm-ops-chart-point--online')).toHaveLength(2);
	});

	it('starts the two lines where the split starts, and draws an entered 0 at the bottom', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openEveryMeeting(container);
		const [midweek, weekend] = charts(meetingsPanel(container));
		const baseline = Number(midweek.querySelector('.clm-ops-chart-gridline--zero').getAttribute('y1'));
		// 29 September has only a total, 12 November 101 in person and nobody online.
		expect(linePath(midweek, 'total').match(/[ML]/g)).toEqual(['M', 'L']);
		expect(linePath(midweek, 'in-person').match(/[ML]/g)).toEqual(['M']);
		expect(Number(linePath(midweek, 'online').split(' ')[1])).toBeCloseTo(baseline, 0);
		expect(linePath(midweek, 'online').match(/[ML]/g)).toEqual(['M']);
		// Weekend: only 4 October was counted. 15 November was not, which is no 0.
		expect(linePath(weekend, 'total').match(/[ML]/g)).toEqual(['M']);
		expect(linePath(weekend, 'online').match(/[ML]/g)).toEqual(['M']);
		expect(Number(linePath(weekend, 'online').split(' ')[1])).toBeLessThan(baseline - 5);
	});

	it('shows a meeting with one of the two counts as that count and its total', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openEveryMeeting(container);
		choose(container.querySelector('select[name="attendanceRange"]'), '12');
		const weekend = charts(meetingsPanel(container))[1];
		// 23 November 2025: 121 in person, online not entered.
		const drawn = weekend.querySelector('svg.clm-ops-chart-svg');
		expect(drawn.querySelectorAll('.clm-ops-chart-point--total')).toHaveLength(2);
		expect(drawn.querySelectorAll('.clm-ops-chart-point--in-person')).toHaveLength(2);
		expect(drawn.querySelectorAll('.clm-ops-chart-point--online')).toHaveLength(1);
		expect(pressOn(weekend, 'ArrowRight')).toBe('Sunday, 23 November 2025 · In person 121 · Online not entered · Total 121');
	});

	it('names all three counts of a meeting, and says when one was not entered or the meeting not held', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openEveryMeeting(container);
		const [midweek, weekend] = charts(meetingsPanel(container));
		expect(pressOn(midweek, 'Home')).toBe('Thursday, 2 July 2026 · Not held');
		expect(pressOn(midweek, 'ArrowRight')).toBe(
			'Tuesday, 29 September 2026 · In person not entered · Online not entered · Total 110 (circuit visit week)'
		);
		expect(pressOn(midweek, 'End')).toBe('Thursday, 12 November 2026 · In person 101 · Online 0 · Total 101');
		expect(midweek.querySelector('svg.clm-ops-chart-svg').getAttribute('aria-valuetext').replaceAll('\u00a0', ' ')).toBe('Thursday, 12 November 2026 · In person 101 · Online 0 · Total 101');
		expect(midweek.querySelector('svg.clm-ops-chart-svg').getAttribute('aria-valuemax')).toBe('3');
		expect(pressOn(weekend, 'End')).toBe('Sunday, 15 November 2026 · Not recorded');
		expect(pressOn(weekend, 'ArrowLeft')).toBe('Sunday, 4 October 2026 · In person 130 · Online 12 · Total 142');
		// Each graph keeps its own choice.
		expect(midweek.querySelector('.clm-ops-chart-readout').textContent).toContain('12 November 2026');
	});

	it('names all three averages of a month', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openGraph(container);
		const [midweek, weekend] = charts(averagesPanel(container));
		expect(pressOn(weekend, 'Home')).toBe('September 2026. In person: not entered. Online: not entered. Total: average 130 · 4 meetings.');
		expect(pressOn(weekend, 'ArrowRight')).toBe(
			'October 2026. In person: average 128 · 2 meetings. Online: average 15 · 1 meeting. Total: average 135 · 4 meetings.'
		);
		expect(pressOn(midweek, 'Home')).toBe('September 2026. In person: not entered. Online: not entered. Total: average 103 · 4 meetings.');
		expect(pressOn(midweek, 'ArrowRight')).toBe('October 2026. No meetings counted.');
	});

	it('describes each graph’s three lines for a screen reader', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openEveryMeeting(container);
		const labels = (panel) => charts(panel).map((figure) => figure.querySelector('svg.clm-ops-chart-svg').getAttribute('aria-label'));
		expect(labels(averagesPanel(container))).toEqual([
			'Line graph of average midweek attendance each month, September 2026 to August 2027. Total: lowest 99, highest 103. ' +
				'In person: lowest 95, highest 95. Online: lowest 5, highest 5. The numbers are listed below.',
			'Line graph of average weekend attendance each month, September 2026 to August 2027. Total: lowest 125, highest 135. ' +
				'In person: lowest 112, highest 128. Online: lowest 14, highest 15. The numbers are listed below.',
		]);
		expect(labels(meetingsPanel(container))).toEqual([
			'Line graph of attendance at every midweek meeting, 16 May 2026 to 15 November 2026. Total: lowest 101, highest 110. ' +
				'In person: lowest 101, highest 101. Online: lowest 0, highest 0. The meetings are listed below.',
			'Line graph of attendance at every weekend meeting, 16 May 2026 to 15 November 2026. Total: lowest 142, highest 142. ' +
				'In person: lowest 130, highest 130. Online: lowest 12, highest 12. The meetings are listed below.',
		]);
	});

	it('keeps the S-88 table as it is, and adds a small table and a line about the averages', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openGraph(container);
		const panel = averagesPanel(container);
		const older = await mount();
		await openGraph(older.container);
		expect(panel.querySelector('.clm-ops-table--s88').outerHTML).toBe(averagesPanel(older.container).querySelector('.clm-ops-table--s88').outerHTML);
		expect(panel.querySelector('.clm-ops-graph-lead').textContent).toBe('Average attendance each month: midweek 101, weekend 130.');

		const table = panel.querySelector('.clm-ops-table--split');
		expect([...table.querySelectorAll('caption > span')].map((span) => span.textContent))
			.toEqual(['In person and online averages', 'Service year 2027 (September 2026 – August 2027)']);
		expect([...table.querySelectorAll('thead tr')].map((row) => [...row.children].map((cell) => `${cell.textContent} ${cell.scope} ${cell.colSpan}`))).toEqual([
			['Month col 1', 'Midweek colgroup 2', 'Weekend colgroup 2'],
			['In person col 1', 'Online col 1', 'In person col 1', 'Online col 1'],
		]);
		// Only the months that have any.
		expect(rowTexts(table)).toEqual([
			['Oct 2026', '—', '—', '128', '15'],
			['Nov 2026', '95', '5', '112', '14'],
		]);
		expect(panel.querySelector('.clm-ops-graph-note').textContent).toBe(
			'In person and Online are averages of only the meetings where that count was entered, so they may not add up to the total.'
		);
		expect(averagesPanel(older.container).querySelector('.clm-ops-graph-note, .clm-ops-table--split, .clm-ops-chart-title')).toBeNull();
	});

	it('lists In person, Online and Total for every meeting', async () => {
		const { container } = await mount({ helpers: { element: productionElement }, routes: splitRoutes() });
		await openEveryMeeting(container);
		const table = meetingsPanel(container).querySelector('details table');
		expect([...table.querySelectorAll('thead th')].map((th) => th.textContent)).toEqual(['Date', 'Meeting', 'In person', 'Online', 'Total']);
		expect(rowTexts(table)).toEqual([
			['15 Nov 2026', 'Weekend', '—', '—', 'Not recorded'],
			['12 Nov 2026', 'Midweek', '101', '0', '101'],
			['4 Oct 2026', 'Weekend', '130', '12', '142'],
			['29 Sep 2026', 'Midweek (circuit visit week)', '—', '—', '110'],
			['5 Jul 2026', 'Weekend', '—', '—', 'Not held'],
			['2 Jul 2026', 'Midweek', '—', '—', 'Not held'],
		]);
	});

	it('goes by the period on screen: one without such a count keeps the single graph and its list', async () => {
		const answer = clone(SPLIT_FIXTURE.recent);
		answer.meetings.forEach((meeting) => {
			if (meeting.date > '2026-08-16') Object.assign(meeting, { inPersonAttendance: null, onlineAttendance: null });
		});
		const { container } = await mount({ routes: splitRoutes({ recent: answer }) });
		await openEveryMeeting(container);
		const panel = meetingsPanel(container);
		// The last 6 months have only totals now; the 12 months still have 23 November 2025.
		expect(chartTitles(panel)).toEqual([]);
		expect(panel.querySelectorAll('.clm-ops-chart-line--midweek, .clm-ops-chart-line--weekend').length).toBeGreaterThan(0);
		expect([...panel.querySelectorAll('thead th')].map((th) => th.textContent)).toEqual(['Date', 'Meeting', 'Attendance']);
		choose(container.querySelector('select[name="attendanceRange"]'), '12');
		expect(chartTitles(panel)).toEqual(['Midweek', 'Weekend']);
		expect([...panel.querySelectorAll('thead th')].map((th) => th.textContent)).toEqual(['Date', 'Meeting', 'In person', 'Online', 'Total']);
	});

	it('gives a meeting without any count a sentence, and the other keeps its graph', async () => {
		const answer = clone(SPLIT_FIXTURE.recent);
		answer.meetings = answer.meetings.map((meeting) => (meeting.kind === 'midweek'
			? { ...meeting, attendance: null, inPersonAttendance: null, onlineAttendance: null } : meeting));
		const { container } = await mount({ routes: splitRoutes({ recent: answer }) });
		await openEveryMeeting(container);
		const panel = meetingsPanel(container);
		expect(chartTitles(panel)).toEqual(['Midweek', 'Weekend']);
		expect(charts(panel)).toHaveLength(1);
		expect(panel.querySelector('.clm-ops-graph-empty').textContent).toBe('No midweek meetings were counted in the last 6 months.');
	});

	it('draws both graphs again at a new width, each with its own choice', async () => {
		let currentWidth = 640;
		vi.spyOn(Element.prototype, 'clientWidth', 'get').mockImplementation(() => currentWidth);
		const { container } = await mount({ routes: splitRoutes() });
		await openGraph(container);
		const [midweek, weekend] = charts(averagesPanel(container));
		pressOn(midweek, 'Home');
		pressOn(weekend, 'ArrowRight');
		pressOn(weekend, 'ArrowRight');
		buttonNamed(container, 'Every meeting').click();
		await flush();
		currentWidth = 286;
		buttonNamed(container, 'Monthly averages').click();
		expect([midweek, weekend].map((figure) => figure.querySelector('svg.clm-ops-chart-svg').getAttribute('width'))).toEqual(['286', '286']);
		expect(midweek.querySelector('.clm-ops-chart-readout').textContent).toContain('September 2026.');
		expect(weekend.querySelector('.clm-ops-chart-readout').textContent).toContain('October 2026.');
	});

	it('prints the last value of each line only where it touches no other', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openEveryMeeting(container);
		const values = (figure) => [...figure.querySelectorAll('.clm-ops-chart-value')].map((text) => text.textContent);
		const [midweek, weekend] = charts(meetingsPanel(container));
		expect(values(weekend)).toEqual(['142', '130', '12']);
		// In person is the total here, so it is said once.
		expect(values(midweek)).toEqual(['101', '0']);
	});

	it('ends a short stretch of In person or Online with its marker, as in the first weeks of the split', async () => {
		vi.spyOn(Element.prototype, 'clientWidth', 'get').mockImplementation(() => 340);
		const markers = async (splitWeeks) => {
			const answer = clone(SPLIT_FIXTURE.recent);
			answer.meetings = [];
			for (let week = 25; week >= 0; week -= 1) {
				const day = (offset) => new Date(Date.UTC(2026, 10, 9 - 7 * week + offset)).toISOString().slice(0, 10);
				const counts = week < splitWeeks ? { inPersonAttendance: 80, onlineAttendance: 10 } : { inPersonAttendance: null, onlineAttendance: null };
				[['midweek', 3], ['weekend', 6]].forEach(([kind, offset]) => {
					answer.meetings.push({ kind, weekStart: day(0), date: day(offset), attendance: 90, skipped: false, circuitVisit: false, ...counts });
				});
			}
			const { container } = await mount({ routes: splitRoutes({ recent: answer }) });
			await openEveryMeeting(container);
			return charts(meetingsPanel(container)).map((figure) => ['total', 'in-person', 'online']
				.map((kind) => figure.querySelectorAll(`svg.clm-ops-chart-svg .clm-ops-chart-point--${kind}`).length));
		};
		expect(await markers(1)).toEqual([[0, 1, 1], [0, 1, 1]]);
		expect(await markers(2)).toEqual([[0, 1, 1], [0, 1, 1]]);
		// Long enough to show its dashes: a marker would only hide part of the line.
		expect(await markers(8)).toEqual([[0, 0, 0], [0, 0, 0]]);
	});

	it('keeps the last values in the order of their lines when they are pushed apart', async () => {
		const lastValues = async (inPerson) => {
			const answer = clone(SPLIT_FIXTURE.serviceYear);
			// One weekend of November was counted in person: 125 is the average of both.
			Object.assign(answer.months[2].weekend.inPerson, { meetings: 1, total: inPerson, average: inPerson });
			const { container } = await mount({ routes: splitRoutes({ serviceYear: answer }) });
			await openGraph(container);
			return [...charts(averagesPanel(container))[1].querySelectorAll('.clm-ops-chart-value')]
				.map((text) => ({ value: text.textContent, y: Number(text.getAttribute('y')) }))
				.filter((label) => label.value !== '14').sort((a, b) => a.y - b.y);
		};
		for (const [inPerson, order] of [[120, ['125', '120']], [130, ['130', '125']]]) {
			const labels = await lastValues(inPerson);
			expect(labels.map((label) => label.value)).toEqual(order);
			expect(labels[1].y - labels[0].y).toBeGreaterThanOrEqual(14.8);
		}
	});

	it('reads the shared fixture, and refuses counts that cannot belong to their total', () => {
		const summary = normalizeServiceYearSummary(clone(SPLIT_FIXTURE.serviceYear), null);
		expect(summary.months[1].weekend).toEqual(SPLIT_FIXTURE.serviceYear.months[1].weekend);
		expect(normalizeRecentAttendance(clone(SPLIT_FIXTURE.recent)).meetings[6]).toMatchObject({ attendance: 101, inPerson: 101, online: 0 });
		const message = 'WordPress sent the attendance figures in an unexpected form.';
		for (const breakIt of [
			(answer) => { answer.months[1].weekend.inPerson.average = null; },
			(answer) => { answer.months[1].weekend.inPerson.meetings = 5; },
			(answer) => { answer.months[1].weekend.online.total = 541; },
			(answer) => { answer.months[1].weekend.online = null; },
			(answer) => { answer.months[0].weekend.online.average = 0; },
		]) {
			const answer = clone(SPLIT_FIXTURE.serviceYear);
			breakIt(answer);
			expect(() => normalizeServiceYearSummary(answer, null)).toThrow(message);
		}
		for (const breakIt of [
			(answer) => { answer.meetings[6].onlineAttendance = '0'; },
			(answer) => { answer.meetings[6].inPersonAttendance = 102; },
			(answer) => { answer.meetings[7].onlineAttendance = 0; },
		]) {
			const answer = clone(SPLIT_FIXTURE.recent);
			breakIt(answer);
			expect(() => normalizeRecentAttendance(answer)).toThrow(message);
		}
	});

	it('keeps a wide table inside its own box, so it cannot widen the page on a phone', () => {
		const css = readFileSync(resolve(HERE, '../assets/participant-web-app.css'), 'utf8');
		expect(css).toMatch(/\.clm-ops-section > \.clm-ops-body \{\s*min-width: 0;/);
		expect(css).toMatch(/\.clm-ops-table-scroll \{\s*overflow-x: auto;/);
	});

	it('uses no style attributes either', async () => {
		const { container } = await mount({ routes: splitRoutes() });
		await openEveryMeeting(container);
		expect(container.querySelectorAll('.clm-ops-attendance-graph [style], .clm-ops-attendance-graph style')).toHaveLength(0);
	});
});

describe('large text', () => {
	/** The page's text at this many pixels (18 is the app's normal size), in a graph this wide. */
	function showAt(textSize, width) {
		const shown = { textSize, width };
		const view = document.defaultView;
		const real = view.getComputedStyle.bind(view);
		vi.spyOn(view, 'getComputedStyle').mockImplementation((...args) => new Proxy(real(...args), {
			get: (style, name) => (name === 'fontSize' ? shown.textSize + 'px' : Reflect.get(style, name, style)),
		}));
		vi.spyOn(Element.prototype, 'clientWidth', 'get').mockImplementation(() => shown.width);
		return shown;
	}

	/** Every month counted, in person and online too when split. */
	function fullYear(split) {
		const answer = clone(split ? SPLIT_FIXTURE.serviceYear : FIXTURE.serviceYear);
		answer.months.forEach((month, index) => {
			[['midweek', 95], ['weekend', 125]].forEach(([kind, usual]) => {
				const average = usual + (index % 5);
				month[kind] = { meetings: 4, total: average * 4, average };
				if (!split) return;
				month[kind].inPerson = { meetings: 4, total: (average - 14) * 4, average: average - 14 };
				month[kind].online = { meetings: 4, total: 14 * 4, average: 14 };
			});
		});
		return answer;
	}

	async function graphs(split) {
		const recent = clone(split ? SPLIT_FIXTURE.recent : FIXTURE.recent);
		const { container } = await mount({ routes: splitRoutes({ serviceYear: fullYear(split), recent }) });
		await openEveryMeeting(container);
		return { container, svgs: [...container.querySelectorAll('svg.clm-ops-chart-svg')] };
	}

	const fontOf = (svg) => Number(svg.getAttribute('font-size'));

	/** Where each number and month stands: its text, and the box of its figures (wider and higher than they are). */
	function textBoxes(svg) {
		const font = fontOf(svg);
		return [...svg.querySelectorAll('text')].map((node) => {
			const width = node.textContent.length * font * 0.62;
			const x = Number(node.getAttribute('x'));
			const left = node.getAttribute('text-anchor') === 'end' ? x - width : x - width / 2;
			// A number of the scale is centred on its line; every other text stands on its y.
			const bottom = Number(node.getAttribute('y')) + (node.getAttribute('dy') ? font * 0.35 : 0);
			return { text: node.textContent, left, right: left + width, top: bottom - font * 0.72, bottom };
		});
	}

	it('makes the numbers as large as the text around them, up to a tenth of the graph’s width', async () => {
		for (const [textSize, width, font, drawnAt] of [
			// Normal and small text: as it always was, scaled down a little below 280.
			[18, 262, 15, '280'], [15.3, 262, 15, '280'], [18, 640, 15, '640'],
			// The app's own Large and Extra large on the narrowest phone, drawn at its true width.
			[20.7, 257, 17.3, '257'], [23.4, 253, 19.5, '253'],
			// Text at 200% on a narrow phone, a wider one and a tablet.
			[36, 234, 23.4, '234'], [36, 304, 30, '304'], [36, 700, 30, '700'], [72, 700, 30, '700'],
		]) {
			showAt(textSize, width);
			for (const split of [false, true]) {
				const { svgs } = await graphs(split);
				expect(svgs).toHaveLength(split ? 4 : 2);
				for (const svg of svgs) {
					expect([textSize, width, fontOf(svg), svg.getAttribute('width')]).toEqual([textSize, width, font, drawnAt]);
				}
			}
			vi.restoreAllMocks();
			document.body.replaceChildren();
		}
	});

	it('keeps every number clear of the others and inside the graph, one graph or two', async () => {
		for (const [textSize, width] of [[18, 262], [20.7, 257], [23.4, 253], [36, 234], [36, 304], [36, 700]]) {
			showAt(textSize, width);
			for (const split of [false, true]) {
				const { svgs } = await graphs(split);
				for (const svg of svgs) {
					const boxes = textBoxes(svg);
					const [, , fullWidth, fullHeight] = svg.getAttribute('viewBox').split(' ').map(Number);
					const at = `${textSize}px in ${width}, ${split ? 'two graphs' : 'one graph'}: `;
					for (const [index, box] of boxes.entries()) {
						expect(box.left >= 0 && box.right <= fullWidth && box.top >= 0 && box.bottom <= fullHeight, at + box.text + ' is inside').toBe(true);
						for (const other of boxes.slice(index + 1)) {
							const touch = box.left < other.right && other.left < box.right && box.top < other.bottom && other.top < box.bottom;
							expect(touch, at + box.text + ' touches ' + other.text).toBe(false);
						}
					}
					// Thinned, not gone.
					expect(svg.querySelectorAll('.clm-ops-chart-x text:not(.clm-ops-chart-axis--year)').length).toBeGreaterThanOrEqual(2);
				}
				const [averages] = svgs;
				expect([...averages.querySelectorAll('.clm-ops-chart-axis--year')].map((text) => text.textContent)).toEqual(['2026', '2027']);
			}
			vi.restoreAllMocks();
			document.body.replaceChildren();
		}
	});

	it('keeps the height of the lines, and has fewer numbers on the scale when five have no room', async () => {
		const plotHeight = (svg) => {
			const lines = [...svg.querySelectorAll('.clm-ops-chart-grid line[x1]')].map((line) => Number(line.getAttribute('y1')));
			return Math.max(...lines) - Math.min(...lines);
		};
		const answer = fullYear(false);
		answer.months.forEach((month) => { month.weekend = { meetings: 4, total: 87 * 4, average: 87 }; month.midweek = { ...month.weekend }; });
		const scale = async (textSize) => {
			showAt(textSize, 304);
			const { container } = await mount({ routes: splitRoutes({ serviceYear: answer }) });
			await openGraph(container);
			const figure = charts(averagesPanel(container))[0];
			const drawn = { ticks: axisTexts(figure), height: plotHeight(figure.querySelector('svg.clm-ops-chart-svg')) };
			vi.restoreAllMocks();
			document.body.replaceChildren();
			return drawn;
		};
		const normal = await scale(18);
		const large = await scale(36);
		expect(normal.ticks).toEqual(['0', '20', '40', '60', '80', '100']);
		expect(large.ticks).toEqual(['0', '50', '100']);
		expect(large.height).toBe(normal.height);
	});

	it('draws the graph again when the text size was changed meanwhile, with its choice', async () => {
		const shown = showAt(18, 304);
		const { container } = await mount({ routes: splitRoutes() });
		await openEveryMeeting(container);
		buttonNamed(container, 'Monthly averages').click();
		const [midweek] = charts(averagesPanel(container));
		pressOn(midweek, 'Home');
		buttonNamed(container, 'Every meeting').click();
		shown.textSize = 23.4;
		buttonNamed(container, 'Monthly averages').click();
		expect(fontOf(midweek.querySelector('svg.clm-ops-chart-svg'))).toBe(19.5);
		expect(midweek.querySelector('.clm-ops-chart-readout').textContent).toContain('September 2026.');
		// Shown again at the same size, it is left alone.
		const same = midweek.querySelector('svg.clm-ops-chart-svg');
		buttonNamed(container, 'Every meeting').click();
		buttonNamed(container, 'Monthly averages').click();
		expect(midweek.querySelector('svg.clm-ops-chart-svg')).toBe(same);
	});
});

describe('page policy', () => {
	it('uses no style attributes or style elements, so the CSP (style-src \'self\') never blocks the chart', async () => {
		const { container } = await mount();
		await openEveryMeeting(container);
		buttonNamed(container, 'Monthly averages').click();
		const graph = container.querySelector('.clm-ops-attendance-graph');
		expect(graph.querySelectorAll('svg.clm-ops-chart-svg')).toHaveLength(2);
		for (const svg of graph.querySelectorAll('svg.clm-ops-chart-svg')) {
			svg.focus();
			svg.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true }));
			svg.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true, cancelable: true }));
			svg.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
		}
		expect(graph.querySelectorAll('[style]')).toHaveLength(0);
		expect(graph.querySelectorAll('style')).toHaveLength(0);
	});

	it('never writes style attributes or non-empty innerHTML in the ops module', () => {
		expect(OPS_SOURCE).not.toMatch(/setAttribute\(\s*'style'/);
		expect(OPS_SOURCE).not.toMatch(/innerHTML\s*=(?!\s*'';)/);
		// Graph figures stay in memory: no browser storage is ever touched (the header comment names it).
		expect(OPS_SOURCE).not.toMatch(/\b(localStorage|sessionStorage|indexedDB|caches)\s*[.[]/);
	});
});

describe('pure helpers', () => {
	it('labels and offers service years as WordPress does', () => {
		expect(serviceYearLabel(2026)).toBe('2026 (September 2025 – August 2026)');
		expect(serviceYearChoices(2027)).toEqual([2027, 2026, 2025, 2024, 2023, 2022]);
		expect(serviceYearChoices(2027, 2020)).toEqual([2027, 2026, 2025, 2024, 2023, 2022, 2020]);
		expect(serviceYearChoices(2027, 2025)).toEqual([2027, 2026, 2025, 2024, 2023, 2022]);
		expect(serviceYearQuery(null)).toEqual({});
		expect(serviceYearQuery(2026)).toEqual({ serviceYear: '2026' });
	});

	it('starts a window the way the server does, the day clamped to the month', () => {
		expect(recentWindowStart('2026-11-15', 12)).toBe('2025-11-16');
		expect(recentWindowStart('2026-11-15', 6)).toBe('2026-05-16');
		expect(recentWindowStart('2026-11-15', 3)).toBe('2026-08-16');
		expect(recentWindowStart('2026-05-31', 3)).toBe('2026-03-01');
		expect(recentWindowStart('2028-02-29', 12)).toBe('2027-03-01');
		expect(recentWindowStart('2027-03-31', 1)).toBe('2027-03-01');
		expect(recentWindowStart('2026-01-15', 3)).toBe('2025-10-16');
		expect(recentWindowStart('2026-02-30', 3)).toBeNull();
		const window = sliceRecent(normalizeRecentAttendance(FIXTURE.recent), 3);
		expect(window).toMatchObject({ months: 3, from: '2026-08-16', to: '2026-11-15' });
		expect(window.meetings.map((meeting) => meeting.date)).toEqual(['2026-09-29', '2026-10-04', '2026-11-12', '2026-11-15']);
	});

	it('builds a zero-based axis with round steps', () => {
		expect(attendanceAxis(0)).toEqual({ max: 10, step: 5, ticks: [0, 5, 10] });
		expect(attendanceAxis(135)).toEqual({ max: 150, step: 50, ticks: [0, 50, 100, 150] });
		expect(attendanceAxis(87)).toEqual({ max: 100, step: 20, ticks: [0, 20, 40, 60, 80, 100] });
		expect(attendanceAxis(412)).toEqual({ max: 500, step: 100, ticks: [0, 100, 200, 300, 400, 500] });
		expect(attendanceAxis(1)).toEqual({ max: 1, step: 1, ticks: [0, 1] });
		// Fewer intervals where large numbers need the room.
		expect(attendanceAxis(87, 3)).toEqual({ max: 100, step: 50, ticks: [0, 50, 100] });
		expect(attendanceAxis(412, 3)).toEqual({ max: 600, step: 200, ticks: [0, 200, 400, 600] });
		expect(attendanceAxis(135, 1)).toEqual({ max: 200, step: 200, ticks: [0, 200] });
		for (const top of [3, 17, 103, 999, 9999]) {
			const axis = attendanceAxis(top);
			expect(axis.ticks[0]).toBe(0);
			expect(axis.max).toBeGreaterThanOrEqual(top);
			expect(axis.ticks.length).toBeLessThanOrEqual(6);
			expect(axis.ticks.every(Number.isInteger)).toBe(true);
		}
	});

	it('lifts the pen at every gap', () => {
		expect(attendancePath([])).toBe('');
		expect(attendancePath([{ x: 1, y: null }])).toBe('');
		expect(attendancePath([{ x: 1, y: 2 }, { x: 3, y: 4 }])).toBe('M1 2L3 4');
		expect(attendancePath([{ x: 1, y: 2 }, { x: 3, y: null }, { x: 5.04, y: 6 }, { x: 7, y: 8.25 }])).toBe('M1 2M5 6L7 8.3');
	});

	it('keeps axis labels that fit and never lets two touch', () => {
		const labels = Array.from({ length: 12 }, (_, index) => ({ x: 20 + index * 20, width: 28 }));
		const placed = placeAxisLabels(labels, { min: 0, max: 260, gap: 8, spacing: 20, anchor: 'start' });
		expect(placed.map((label) => label.x)).toEqual([20, 60, 100, 140, 180, 220]);
		const fromEnd = placeAxisLabels(labels, { min: 0, max: 260, gap: 8, spacing: 20, anchor: 'end' });
		expect(fromEnd[fromEnd.length - 1].x).toBe(240);
		const everyFourth = placeAxisLabels(labels, { min: 0, max: 260, gap: 8, spacing: 20, anchor: 'start', every: 4 });
		expect(everyFourth.map((label) => label.x)).toEqual([20, 100, 180]);
		const crowded = placeAxisLabels([{ x: 10, width: 40 }, { x: 30, width: 40 }, { x: 200, width: 40 }], {
			min: 0, max: 260, gap: 8, spacing: 0, anchor: 'start',
		});
		expect(crowded.map((label) => label.x)).toEqual([20, 200]);
		for (let i = 1; i < crowded.length; i += 1) expect(crowded[i].left).toBeGreaterThanOrEqual(crowded[i - 1].right + 8);
	});

	it('refuses a service year that is out of shape', () => {
		const bad = [
			(answer) => answer.months.pop(),
			(answer) => answer.months.reverse(),
			(answer) => { answer.months[0].year = 2027; },
			(answer) => { answer.months[0].midweek.average = -1; },
			(answer) => { answer.months[0].midweek.average = 103.5; },
			(answer) => { answer.months[0].midweek.average = '103'; },
			(answer) => { answer.months[0].midweek.average = null; },
			(answer) => { answer.months[1].midweek.average = 0; },
			(answer) => { answer.months[0].midweek.meetings = 32; },
			(answer) => { answer.months[0].midweek.total = 4 * 9999 + 1; },
			(answer) => { delete answer.months[0].weekend; },
			(answer) => { answer.averageAttendanceMonth.weekend = 10000; },
			(answer) => { delete answer.averageAttendanceMonth; },
			(answer) => { answer.serviceYear = 1999; },
			(answer) => { delete answer.currentServiceYear; },
		];
		for (const breakIt of bad) {
			const answer = clone(FIXTURE.serviceYear);
			breakIt(answer);
			expect(() => normalizeServiceYearSummary(answer, null)).toThrow('WordPress sent the attendance figures in an unexpected form.');
		}
		expect(() => normalizeServiceYearSummary(clone(FIXTURE.serviceYear), 2026)).toThrow();
		expect(() => normalizeServiceYearSummary(null, null)).toThrow();
		const extra = clone(FIXTURE.serviceYear);
		extra.somethingNew = true;
		expect(normalizeServiceYearSummary(extra, 2027).serviceYear).toBe(2027);
	});

	it('refuses recent meetings that are out of shape', () => {
		const bad = [
			(answer) => { answer.today = '2026-02-30'; },
			(answer) => { answer.from = '2026-12-01'; },
			(answer) => { answer.from = '2024-01-01'; },
			(answer) => { answer.meetings[0].date = '2025-11-01'; },
			(answer) => { answer.meetings[0].kind = 'special'; },
			(answer) => { answer.meetings[0].attendance = 10000; },
			(answer) => { answer.meetings[0].attendance = '98'; },
			(answer) => { delete answer.meetings[0].attendance; },
			(answer) => { answer.meetings[0].weekStart = 'soon'; },
			(answer) => { answer.meetings.push({ ...answer.meetings[0] }); },
			(answer) => { answer.meetings = Array.from({ length: 131 }, () => answer.meetings[0]); },
			(answer) => { answer.meetings = {}; },
		];
		for (const breakIt of bad) {
			const answer = clone(FIXTURE.recent);
			breakIt(answer);
			expect(() => normalizeRecentAttendance(answer)).toThrow('WordPress sent the attendance figures in an unexpected form.');
		}
		const shuffled = clone(FIXTURE.recent);
		shuffled.meetings.reverse();
		expect(normalizeRecentAttendance(shuffled).meetings.map((meeting) => meeting.date))
			.toEqual(FIXTURE.recent.meetings.map((meeting) => meeting.date));
	});
});
