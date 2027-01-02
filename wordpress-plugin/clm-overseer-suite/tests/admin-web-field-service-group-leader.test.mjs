// @vitest-environment jsdom
// iPhone/iPad web app: the Field service section shown on a group overseer's publisher
// connection (plugin 0.1.226). Saved reports are read-only, only rows with canEdit are
// filled in, only those are sent (in the contract's shape), the PDF is one of his groups,
// and a report someone else sent first loads the month again. Without the group overseer
// options the section behaves exactly as it does in the administrator shell.
// Contract: contracts/fixtures/mobile-group-leader-v1.json.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { groupLeaderMonthFoot, opsSectionsForScopes, renderOpsSection } from '../assets/admin-web-ops.mjs';

const fixture = JSON.parse(readFileSync(resolve(process.cwd(), 'contracts/fixtures/mobile-group-leader-v1.json'), 'utf8'));
const PDF = new Uint8Array([...'%PDF-1.7\ngroup report\n%%EOF'].map((c) => c.charCodeAt(0)));

const clone = (value) => JSON.parse(JSON.stringify(value));

function leaderContext(overrides = {}) {
	const calls = { requests: [], pdf: [], messages: [] };
	const access = { read: true, write: true };
	const ctx = {
		scopes: [],
		profile: null,
		groupLeader: true,
		title: 'Group 2 reports',
		canRead: () => access.read,
		canWrite: () => access.write,
		request: vi.fn(async (method, path, options) => {
			calls.requests.push({ method, path, options });
			if (method === 'PUT') return { saved: options.body.reports.length, cleared: 0 };
			return clone(fixture.leaderList);
		}),
		requestPdf: vi.fn(async (path, options) => {
			calls.pdf.push({ path, options });
			return { bytes: PDF.slice(), filename: 'clm-field-service-2026-11-group-2.pdf' };
		}),
		helpers: { showMessage: (text, kind) => calls.messages.push({ text, kind }) },
		...overrides,
	};
	return { ctx, calls, access };
}

async function mount(ctx) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	await renderOpsSection('field-service', container, ctx);
	return container;
}

const buttonNamed = (root, name) => [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === name);
const cards = (root) => [...root.querySelectorAll('.clm-ops-list .clm-ops-card')];
const cardFor = (root, name) => cards(root).find((card) => card.querySelector('.clm-ops-card-title').textContent === name);
const error = (root) => root.querySelector('.clm-ops-error');
const tick = (checkbox) => {
	checkbox.checked = !checkbox.checked;
	checkbox.dispatchEvent(new Event('change', { bubbles: true }));
};

afterEach(() => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
});

describe('Field service on a group overseer\'s publisher connection', () => {
	it('is titled for his group and asks for the same list as the administrator section', async () => {
		const { ctx, calls } = leaderContext();
		const container = await mount(ctx);
		expect(container.querySelector('.clm-ops-heading').textContent).toBe('Group 2 reports');
		expect(container.querySelector('.clm-ops-description').textContent).toContain('Saved reports are read-only here');
		expect(container.textContent).not.toContain('Clearing every field');
		expect(calls.requests).toEqual([{ method: 'GET', path: '/field-service', options: { query: { includeInactive: '1' } } }]);
		expect(container.querySelector('.clm-ops-period').textContent).toBe('November 2026');
	});

	it('shows saved reports read-only and offers the form only for rows with canEdit', async () => {
		const { ctx } = leaderContext();
		const container = await mount(ctx);
		const saved = cardFor(container, 'Thandi Dlamini');
		const missing = cardFor(container, 'Sipho Zulu');
		expect(fixture.leaderList.reports.map((row) => row.canEdit)).toEqual([false, true]);

		expect(saved.getAttribute('data-clm-report-readonly')).toBe('1');
		expect(saved.textContent).toContain('Sent by Thandi Dlamini. Ask the secretary to change it.');
		expect([...saved.querySelectorAll('input, textarea')].every((control) => control.disabled)).toBe(true);
		expect(saved.querySelector('input[type="checkbox"]').checked).toBe(true);

		expect(missing.getAttribute('data-clm-report-readonly')).toBeNull();
		expect([...missing.querySelectorAll('input, textarea')].every((control) => !control.disabled)).toBe(true);
		expect(buttonNamed(container, 'Send reports')).toBeTruthy();
		expect(buttonNamed(container, 'Save reports')).toBeUndefined();
	});

	it('sends only the rows he filled in, exactly as the contract\'s leaderSave body', async () => {
		const { ctx, calls } = leaderContext();
		const container = await mount(ctx);

		// Nothing filled in yet: nothing is sent.
		buttonNamed(container, 'Send reports').click();
		buttonNamed(container, 'Confirm send').click();
		expect(error(container).textContent).toContain('Nothing to send: no report was filled in.');
		expect(calls.requests.filter((call) => call.method === 'PUT')).toHaveLength(0);

		tick(cardFor(container, 'Sipho Zulu').querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Send reports').click();
		buttonNamed(container, 'Confirm send').click();
		await vi.waitFor(() => expect(calls.requests.filter((call) => call.method === 'PUT')).toHaveLength(1));
		const put = calls.requests.find((call) => call.method === 'PUT');
		expect(put.path).toBe('/field-service');
		expect(put.options.body).toEqual(fixture.leaderSave.body);
		// The saved report is never sent, and nothing is ever cleared.
		expect(JSON.stringify(put.options.body)).not.toContain('clear');
		await vi.waitFor(() => expect(calls.messages).toContainEqual({ text: 'Sent 1 report for November 2026.', kind: 'success' }));
		// The month is loaded again after sending.
		await vi.waitFor(() => expect(calls.requests.filter((call) => call.method === 'GET')).toHaveLength(2));
	});

	it('says when every report is in, with nothing to send', async () => {
		const list = clone(fixture.leaderList);
		list.reports = list.reports.filter((row) => row.canEdit === false);
		const { ctx } = leaderContext({ request: vi.fn(async () => clone(list)) });
		const container = await mount(ctx);
		expect(container.textContent).toContain('All reports sent');
		expect(container.textContent).toContain('Every publisher listed has a report for November 2026.');
		expect(buttonNamed(container, 'Send reports')).toBeUndefined();
	});

	it('is read-only when WordPress does not let him fill in reports', async () => {
		const { ctx, access } = leaderContext();
		access.write = false;
		const container = await mount(ctx);
		expect([...container.querySelectorAll('.clm-ops-list input')].every((control) => control.disabled)).toBe(true);
		expect(buttonNamed(container, 'Send reports')).toBeUndefined();
		expect(container.textContent).toContain('Read-only');
	});

	it('checks again when sending, so a leader who lost the group sends nothing', async () => {
		const { ctx, calls, access } = leaderContext();
		const container = await mount(ctx);
		tick(cardFor(container, 'Sipho Zulu').querySelector('input[type="checkbox"]'));
		access.write = false;
		buttonNamed(container, 'Send reports').click();
		buttonNamed(container, 'Confirm send').click();
		expect(error(container).textContent).toContain('no longer allowed to save');
		expect(calls.requests.filter((call) => call.method === 'PUT')).toHaveLength(0);
	});

	it('shows nothing when the page no longer lets him read the reports', async () => {
		const { ctx, calls, access } = leaderContext();
		access.read = false;
		const container = await mount(ctx);
		expect(container.textContent).toContain('This device may not view field-service reports.');
		expect(calls.requests).toHaveLength(0);
	});

	it('loads the month again with a clear message when a report was already sent (409 report_already_sent)', async () => {
		const { ctx, calls } = leaderContext();
		const refused = Object.assign(new Error('A report for this month is already saved.'), {
			status: fixture.errors.alreadySent.status,
			code: `clm_${fixture.errors.alreadySent.code}`,
		});
		const afterwards = clone(fixture.leaderList);
		afterwards.reports[1] = { ...afterwards.reports[1], id: 'r-sipho', ministry: true, submittedBy: 'Sipho Zulu', canEdit: false };
		let gets = 0;
		ctx.request = vi.fn(async (method, path, options) => {
			calls.requests.push({ method, path, options });
			if (method === 'PUT') throw refused;
			gets += 1;
			return gets === 1 ? clone(fixture.leaderList) : clone(afterwards);
		});
		const container = await mount(ctx);
		tick(cardFor(container, 'Sipho Zulu').querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Send reports').click();
		buttonNamed(container, 'Confirm send').click();

		await vi.waitFor(() => expect(error(container).hidden).toBe(false));
		await vi.waitFor(() => expect(error(container).textContent).toContain('was already sent for one of these publishers'));
		expect(calls.requests.map((call) => call.method)).toEqual(['GET', 'PUT', 'GET']);
		expect(calls.requests[2].options).toEqual({ query: { month: '11', year: '2026', includeInactive: '1' } });
		// Sipho's report is now shown as saved, and there is nothing left to fill in.
		expect(cardFor(container, 'Sipho Zulu').getAttribute('data-clm-report-readonly')).toBe('1');
		expect(container.textContent).toContain('All reports sent');
	});

	it('shares one of his groups as a PDF, never every group', async () => {
		const share = vi.fn(async () => {});
		vi.stubGlobal('navigator', { canShare: () => true, share });
		const { ctx, calls } = leaderContext();
		const container = await mount(ctx);
		const select = container.querySelector('select[name="reportGroup"]');
		expect([...select.options].map((o) => [o.value, o.textContent])).toEqual([['3', 'Group 2']]);
		expect(select.value).toBe('3');

		buttonNamed(container, 'Share PDF').click();
		await vi.waitFor(() => expect(share).toHaveBeenCalledTimes(1));
		expect(calls.pdf).toEqual([{ path: '/field-service/report', options: { query: { month: '11', year: '2026', groupId: '3' } } }]);
		expect(share.mock.calls[0][0].files[0].name).toBe('clm-field-service-2026-11-group-2.pdf');
	});

	it('shares nothing once he no longer leads the group', async () => {
		const { ctx, calls, access } = leaderContext();
		const container = await mount(ctx);
		access.read = false;
		buttonNamed(container, 'Share PDF').click();
		expect(error(container).textContent).toContain('no longer allowed to export');
		expect(calls.pdf).toHaveLength(0);
	});
});

describe('Group overseer review fixes', () => {
	const refusal = (entry) => Object.assign(new Error('Refused.'), { status: entry.status, code: `clm_${entry.code}` });

	it('labels a report sent from another publisher\'s app neutrally, as his own fill-in reads the same', async () => {
		const list = clone(fixture.leaderList);
		list.reports[1] = { ...list.reports[1], id: 'r-sipho', ministry: true, submittedBy: 'someone-else', canEdit: false };
		const { ctx } = leaderContext({ request: vi.fn(async () => clone(list)) });
		const container = await mount(ctx);
		const sipho = cardFor(container, 'Sipho Zulu');
		expect(sipho.textContent).toContain('Sent for Sipho Zulu. Ask the secretary to change it.');
		expect(sipho.textContent).not.toContain('someone else');
	});

	it('loads the month again and explains a publisher who left his group (403 group_leader_outside_group)', async () => {
		const { ctx, calls } = leaderContext();
		ctx.request = vi.fn(async (method, path, options) => {
			calls.requests.push({ method, path, options });
			if (method === 'PUT') throw refusal(fixture.errors.outsideGroups);
			return clone(fixture.leaderList);
		});
		const container = await mount(ctx);
		tick(cardFor(container, 'Sipho Zulu').querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Send reports').click();
		buttonNamed(container, 'Confirm send').click();

		await vi.waitFor(() => expect(error(container).textContent).toContain('A publisher is no longer in your group'));
		expect(error(container).hidden).toBe(false);
		expect(error(container).textContent).not.toContain('Refused.');
		expect(calls.requests.map((call) => call.method)).toEqual(['GET', 'PUT', 'GET']);
		expect(calls.requests[2].options).toEqual({ query: { month: '11', year: '2026', includeInactive: '1' } });
	});

	it('names the month that was sent, even when Previous was tapped before the answer', async () => {
		const { ctx, calls } = leaderContext();
		let answerPut;
		ctx.request = vi.fn(async (method, path, options) => {
			calls.requests.push({ method, path, options });
			if (method === 'PUT') return new Promise((resolve) => { answerPut = resolve; });
			return clone(fixture.leaderList);
		});
		const container = await mount(ctx);
		tick(cardFor(container, 'Sipho Zulu').querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Send reports').click();
		buttonNamed(container, 'Confirm send').click();
		await vi.waitFor(() => expect(answerPut).toBeTypeOf('function'));
		buttonNamed(container, 'Previous').click();
		expect(container.querySelector('.clm-ops-period').textContent).toBe('October 2026');
		answerPut({ saved: 1, cleared: 0 });
		await vi.waitFor(() => expect(calls.messages).toContainEqual({ text: 'Sent 1 report for November 2026.', kind: 'success' }));
	});

	it('names the month that was sent in a 409, even when Previous was tapped before the answer', async () => {
		const { ctx, calls } = leaderContext();
		let refusePut;
		ctx.request = vi.fn(async (method, path, options) => {
			calls.requests.push({ method, path, options });
			if (method === 'PUT') return new Promise((resolve, reject) => { refusePut = reject; });
			return clone(fixture.leaderList);
		});
		const container = await mount(ctx);
		tick(cardFor(container, 'Sipho Zulu').querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Send reports').click();
		buttonNamed(container, 'Confirm send').click();
		await vi.waitFor(() => expect(refusePut).toBeTypeOf('function'));
		buttonNamed(container, 'Previous').click();
		refusePut(refusal(fixture.errors.alreadySent));
		await vi.waitFor(() => expect(error(container).textContent).toContain('A report for November 2026 was already sent'));
	});

	it('hands the publisher shell a reload of the month it shows', async () => {
		let reload = null;
		const { ctx, calls } = leaderContext({ registerReload: (fn) => { reload = fn; } });
		const container = await mount(ctx);
		expect(reload).toBeTypeOf('function');
		buttonNamed(container, 'Previous').click();
		await vi.waitFor(() => expect(container.querySelector('.clm-ops-period').textContent).toBe('October 2026'));
		await reload();
		expect(calls.requests.at(-1)).toEqual({
			method: 'GET',
			path: '/field-service',
			options: { query: { month: '10', year: '2026', includeInactive: '1' } },
		});
		expect(calls.requests.filter((call) => call.method === 'GET')).toHaveLength(3);
	});
});

describe('Group overseer: what he typed, the app-report rules and closed months', () => {
	const refusal = (status, code, message = 'Refused.') => Object.assign(new Error(message), { status, code: `clm_${code}` });
	const input = (card, label) => [...card.querySelectorAll('.clm-ops-field')]
		.find((field) => field.querySelector('.clm-ops-field-label').textContent === label)
		.querySelector('input, textarea');
	const check = (card, label) => [...card.querySelectorAll('.clm-ops-check')]
		.find((row) => row.textContent === label)
		.querySelector('input');
	const type = (control, value) => {
		control.value = value;
		control.dispatchEvent(new Event('input', { bubbles: true }));
	};
	const valuesOf = (card) => ({
		ministry: check(card, 'Shared in the ministry').checked,
		studies: input(card, 'Bible studies').value,
		auxiliary: check(card, 'Auxiliary pioneer').checked,
	});
	const send = (container) => {
		buttonNamed(container, 'Send reports').click();
		buttonNamed(container, 'Confirm send').click();
	};
	const puts = (calls) => calls.requests.filter((call) => call.method === 'PUT');
	const gets = (calls) => calls.requests.filter((call) => call.method === 'GET');

	/** The contract's month with a second publisher still missing, Bongani. */
	function twoMissing() {
		const list = clone(fixture.leaderList);
		list.reports.push({
			...clone(fixture.leaderList.reports[1]),
			participantId: 'p-bongani',
			participant: { firstName: 'Bongani', lastName: 'Khumalo' },
		});
		return list;
	}

	function answering(ctx, calls, answer) {
		ctx.request = vi.fn(async (method, path, options) => {
			calls.requests.push({ method, path, options });
			return answer(method, path, options);
		});
	}

	function typeForBoth(container) {
		const sipho = cardFor(container, 'Sipho Zulu');
		const bongani = cardFor(container, 'Bongani Khumalo');
		type(input(sipho, 'Bible studies'), '2');
		type(input(bongani, 'Bible studies'), '3');
		tick(check(bongani, 'Auxiliary pioneer'));
	}

	it('keeps what he typed for a publisher still missing when a 409 loads the month again', async () => {
		const { ctx, calls } = leaderContext();
		const afterwards = twoMissing();
		afterwards.reports[1] = { ...afterwards.reports[1], id: 'r-sipho', ministry: true, submittedBy: 'self', canEdit: false };
		let loads = 0;
		answering(ctx, calls, (method) => {
			if (method === 'PUT') throw refusal(409, 'report_already_sent');
			loads += 1;
			return loads === 1 ? twoMissing() : clone(afterwards);
		});
		const container = await mount(ctx);
		typeForBoth(container);
		send(container);

		await vi.waitFor(() => expect(error(container).textContent).toContain('what you typed for the others is kept'));
		expect(calls.requests.map((call) => call.method)).toEqual(['GET', 'PUT', 'GET']);
		// Sipho sent his own meanwhile: his card shows what WordPress saved.
		expect(cardFor(container, 'Sipho Zulu').getAttribute('data-clm-report-readonly')).toBe('1');
		expect(input(cardFor(container, 'Sipho Zulu'), 'Bible studies').value).toBe('');
		// Bongani still has no report: what was typed for him is back.
		expect(valuesOf(cardFor(container, 'Bongani Khumalo'))).toEqual({ ministry: true, studies: '3', auxiliary: true });

		// Sending again sends only Bongani's report, as typed.
		answering(ctx, calls, (method) => (method === 'PUT' ? { saved: 1, cleared: 0 } : clone(afterwards)));
		send(container);
		await vi.waitFor(() => expect(puts(calls)).toHaveLength(2));
		expect(puts(calls)[1].options.body.reports).toEqual([{
			participantId: 'p-bongani', ministry: true, bibleStudies: 3, hours: null, pioneerAux: true, remarks: '',
		}]);
	});

	it('keeps what he typed across the shell\'s reloads and Refresh, and after a month that failed to load', async () => {
		let reload = null;
		const { ctx, calls } = leaderContext({ registerReload: (fn) => { reload = fn; } });
		let failNext = false;
		answering(ctx, calls, (method) => {
			if (method === 'GET' && failNext) {
				failNext = false;
				throw refusal(500, 'internal_error', 'The request could not be completed.');
			}
			return twoMissing();
		});
		const container = await mount(ctx);
		typeForBoth(container);

		// He sent his own report above, or opened a report alert.
		await reload();
		expect(valuesOf(cardFor(container, 'Sipho Zulu'))).toEqual({ ministry: true, studies: '2', auxiliary: false });
		expect(valuesOf(cardFor(container, 'Bongani Khumalo'))).toEqual({ ministry: true, studies: '3', auxiliary: true });

		buttonNamed(container, 'Refresh').click();
		await vi.waitFor(() => expect(gets(calls)).toHaveLength(3));
		await vi.waitFor(() => expect(cardFor(container, 'Bongani Khumalo')).toBeTruthy());
		expect(valuesOf(cardFor(container, 'Bongani Khumalo')).studies).toBe('3');

		// WordPress could not answer: the card stays and says so; Refresh brings the typed rows back.
		failNext = true;
		buttonNamed(container, 'Refresh').click();
		await vi.waitFor(() => expect(container.textContent).toContain('Reports unavailable.'));
		expect(error(container).textContent).toContain('status 500');
		buttonNamed(container, 'Refresh').click();
		await vi.waitFor(() => expect(cardFor(container, 'Bongani Khumalo')).toBeTruthy());
		expect(valuesOf(cardFor(container, 'Sipho Zulu')).studies).toBe('2');
		expect(valuesOf(cardFor(container, 'Bongani Khumalo')).auxiliary).toBe(true);
	});

	it('puts typed values back only on rows of the same month, group and publisher that are still missing', async () => {
		let reload = null;
		const { ctx, calls } = leaderContext({ registerReload: (fn) => { reload = fn; } });
		let answer = twoMissing();
		answering(ctx, calls, () => clone(answer));
		const container = await mount(ctx);
		typeForBoth(container);

		// Sipho's report is saved meanwhile, and Bongani moved to another of his groups.
		answer = twoMissing();
		answer.reports[1] = { ...answer.reports[1], id: 'r-sipho', ministry: true, submittedBy: 'self', canEdit: false };
		answer.reports[2] = { ...answer.reports[2], groupId: 4 };
		await reload();
		expect(input(cardFor(container, 'Sipho Zulu'), 'Bible studies').value).toBe('');
		expect(valuesOf(cardFor(container, 'Bongani Khumalo'))).toEqual({ ministry: false, studies: '', auxiliary: false });

		// What was forgotten stays forgotten when he is back in the group.
		answer = twoMissing();
		await reload();
		expect(valuesOf(cardFor(container, 'Bongani Khumalo'))).toEqual({ ministry: false, studies: '', auxiliary: false });
		expect(calls.requests.every((call) => call.method === 'GET')).toBe(true);
	});

	it('ticks Shared in the ministry for studies, hours or auxiliary pioneering, as the publisher\'s own form does', async () => {
		const list = twoMissing();
		list.reports[2].pioneerStatus = 'regular';
		const { ctx } = leaderContext({ request: vi.fn(async () => clone(list)) });
		const container = await mount(ctx);
		const sipho = cardFor(container, 'Sipho Zulu');
		const bongani = cardFor(container, 'Bongani Khumalo');

		// Hours only from a pioneer, or in an auxiliary month.
		expect(input(sipho, 'Hours (optional)').closest('label').hidden).toBe(true);
		expect(input(bongani, 'Hours (optional)').closest('label').hidden).toBe(false);

		type(input(sipho, 'Bible studies'), '1');
		expect(check(sipho, 'Shared in the ministry').checked).toBe(true);
		type(input(bongani, 'Hours (optional)'), '12');
		expect(check(bongani, 'Shared in the ministry').checked).toBe(true);

		const thandiList = clone(fixture.leaderList);
		const other = leaderContext({ request: vi.fn(async () => clone(thandiList)) });
		document.body.replaceChildren();
		const second = await mount(other.ctx);
		const row = cardFor(second, 'Sipho Zulu');
		tick(check(row, 'Auxiliary pioneer'));
		expect(check(row, 'Shared in the ministry').checked).toBe(true);
		expect(input(row, 'Hours (optional)').closest('label').hidden).toBe(false);
		type(input(row, 'Hours (optional)'), '30');
		// Unticked again, the hours box goes and takes its hours with it.
		tick(check(row, 'Auxiliary pioneer'));
		expect(input(row, 'Hours (optional)').closest('label').hidden).toBe(true);
		expect(input(row, 'Hours (optional)').value).toBe('');
	});

	it('checks each row against the app-report rules before sending, naming the publisher', async () => {
		const list = twoMissing();
		list.reports[2].pioneerStatus = 'regular';
		const { ctx, calls } = leaderContext();
		answering(ctx, calls, () => clone(list));
		const container = await mount(ctx);
		const sipho = cardFor(container, 'Sipho Zulu');
		const bongani = cardFor(container, 'Bongani Khumalo');

		type(input(bongani, 'Hours (optional)'), '800');
		send(container);
		expect(error(container).textContent).toBe('The hours for Bongani Khumalo can be at most 744.');

		type(input(bongani, 'Hours (optional)'), '70');
		type(input(sipho, 'Bible studies'), '2');
		tick(check(sipho, 'Shared in the ministry'));
		send(container);
		expect(error(container).textContent).toBe('Tick “Shared in the ministry” for Sipho Zulu when reporting Bible studies, hours, or auxiliary pioneering.');
		expect(puts(calls)).toHaveLength(0);

		tick(check(sipho, 'Shared in the ministry'));
		send(container);
		await vi.waitFor(() => expect(puts(calls)).toHaveLength(1));
		expect(puts(calls)[0].options.body.reports).toEqual([
			{ participantId: 'p-sipho', ministry: true, bibleStudies: 2, hours: null, pioneerAux: false, remarks: '' },
			{ participantId: 'p-bongani', ministry: true, bibleStudies: 0, hours: '70', creditHours: null, pioneerAux: false, remarks: '' },
		]);
	});

	it('empties hours a publisher who reports none could not send, so they are never sent', async () => {
		const list = clone(fixture.leaderList);
		// Hours loaded for a publisher who reports none are not offered, and not sent.
		list.reports[1] = { ...list.reports[1], hours: 5, canEdit: true };
		const { ctx, calls } = leaderContext();
		answering(ctx, calls, () => clone(list));
		const container = await mount(ctx);
		const sipho = cardFor(container, 'Sipho Zulu');
		expect(input(sipho, 'Hours (optional)').value).toBe('');
		tick(check(sipho, 'Shared in the ministry'));
		send(container);
		await vi.waitFor(() => expect(puts(calls)).toHaveLength(1));
		expect(puts(calls)[0].options.body.reports[0].hours).toBeNull();
	});

	it.each([
		[400, 'report_needs_ministry', 'Tick “Shared in the ministry” when reporting Bible studies, hours, or auxiliary pioneering.'],
		[400, 'hours_not_reported', 'Only pioneers and auxiliary pioneers report hours.'],
		[400, 'invalid_request', 'The request is invalid.'],
		[409, 'report_month_closed', 'Reports can be sent only for last month or this month. Ask the secretary to change an older month.'],
		[400, 'remarks_not_allowed', 'Comments can\'t be added to a report you fill in. Tell the secretary directly.'],
	])('shows WordPress\'s message for %s %s and keeps what he typed', async (status, code, message) => {
		const { ctx, calls } = leaderContext();
		answering(ctx, calls, (method) => {
			if (method === 'PUT') throw refusal(status, code, message);
			return twoMissing();
		});
		const container = await mount(ctx);
		typeForBoth(container);
		send(container);
		await vi.waitFor(() => expect(error(container).hidden).toBe(false));
		expect(error(container).textContent).toContain(message);
		expect(calls.requests.map((call) => call.method)).toEqual(['GET', 'PUT']);
		expect(valuesOf(cardFor(container, 'Bongani Khumalo'))).toEqual({ ministry: true, studies: '3', auxiliary: true });
		expect(buttonNamed(container, 'Send reports')).toBeTruthy();
	});

	it('keeps the card and what he typed when WordPress fails (500), and says to try again', async () => {
		const { ctx, calls } = leaderContext();
		let fail = true;
		answering(ctx, calls, (method) => {
			if (method === 'PUT' && fail) throw refusal(500, 'internal_error', 'The request could not be completed.');
			if (method === 'PUT') return { saved: 2, cleared: 0 };
			return twoMissing();
		});
		const container = await mount(ctx);
		typeForBoth(container);
		send(container);
		await vi.waitFor(() => expect(error(container).textContent).toBe(
			'WordPress could not take the reports just now, so nothing was sent. What you typed is kept: try again.'
		));
		expect(calls.requests.map((call) => call.method)).toEqual(['GET', 'PUT']);
		expect(valuesOf(cardFor(container, 'Sipho Zulu')).studies).toBe('2');

		fail = false;
		send(container);
		await vi.waitFor(() => expect(calls.messages).toContainEqual({ text: 'Sent 2 reports for November 2026.', kind: 'success' }));
	});

	/** The contract's month moved to (year, month), with nothing he may fill in. */
	function closedMonth(year, month) {
		const list = clone(fixture.leaderList);
		list.year = year;
		list.month = month;
		list.reports = list.reports.map((row) => ({ ...row, year, month, canEdit: false }));
		return list;
	}

	it('shows a closed month read-only, in Android\'s words, with a missing report as "Not sent."', async () => {
		vi.useFakeTimers({ toFake: ['Date'] });
		vi.setSystemTime(new Date(2026, 11, 4, 10, 0, 0));
		const { ctx } = leaderContext({ request: vi.fn(async () => closedMonth(2026, 9)) });
		const container = await mount(ctx);
		const sipho = cardFor(container, 'Sipho Zulu');
		expect(sipho.textContent).toBe('Sipho ZuluNot sent.');
		expect(sipho.querySelectorAll('input, textarea')).toHaveLength(0);
		expect(cardFor(container, 'Thandi Dlamini').textContent).toContain('Sent by Thandi Dlamini.');
		expect(buttonNamed(container, 'Send reports')).toBeUndefined();
		expect(container.querySelector('.clm-ops-readonly-title').textContent).toBe('This month is closed');
		expect(container.querySelector('.clm-ops-readonly-message').textContent).toBe(
			'Only last month\'s and this month\'s reports can be filled in here. Ask the secretary about any still missing.'
		);
		expect(container.textContent).not.toContain('All reports sent');
		expect(container.textContent).not.toContain('has not started');
	});

	it.each([
		['this month, before WordPress has opened it', 2026, 12],
		['a month still to come', 2027, 1],
	])('says %s has not started, as Android does', async (_label, year, month) => {
		vi.useFakeTimers({ toFake: ['Date'] });
		vi.setSystemTime(new Date(2026, 11, 4, 10, 0, 0));
		const { ctx } = leaderContext({ request: vi.fn(async () => closedMonth(year, month)) });
		const container = await mount(ctx);
		expect(container.querySelector('.clm-ops-readonly-title').textContent).toBe('This month has not started');
		expect(container.querySelector('.clm-ops-readonly-message').textContent).toBe('Reports for this month can be filled in from the 1st.');
		expect(container.textContent).not.toContain('Ask the secretary about');
		expect(buttonNamed(container, 'Send reports')).toBeUndefined();
	});

	it('picks the month\'s wording from this device\'s month, as Android\'s groupLeaderPageFoot does', () => {
		const today = new Date(2026, 11, 31, 23, 30, 0);
		expect(groupLeaderMonthFoot({ year: 2026, month: 11 }, today).kind).toBe('closed');
		expect(groupLeaderMonthFoot({ year: 2025, month: 12 }, today).kind).toBe('closed');
		expect(groupLeaderMonthFoot({ year: 2026, month: 12 }, today).kind).toBe('not-started');
		expect(groupLeaderMonthFoot({ year: 2027, month: 1 }, today).kind).toBe('not-started');
		// A month this section cannot name reads as closed.
		expect(groupLeaderMonthFoot({ year: 0, month: 0 }, today).kind).toBe('closed');
	});

	it('offers no comments box on a row he fills in, sends remarks "", and shows a saved row\'s remarks as WordPress sends them', async () => {
		const list = clone(fixture.leaderList);
		list.reports[0] = { ...list.reports[0], remarks: 'Sent from my phone' };
		const { ctx, calls } = leaderContext();
		answering(ctx, calls, (method) => (method === 'PUT' ? { saved: 1, cleared: 0 } : clone(list)));
		const container = await mount(ctx);
		const sipho = cardFor(container, 'Sipho Zulu');
		expect(sipho.querySelector('textarea')).toBeNull();
		expect(sipho.textContent).not.toContain('Remarks');
		const thandi = cardFor(container, 'Thandi Dlamini');
		expect(input(thandi, 'Remarks (optional)').value).toBe('Sent from my phone');
		expect(input(thandi, 'Remarks (optional)').disabled).toBe(true);
		expect(container.querySelector('.clm-ops-description').textContent)
			.toContain('Comments can\'t be added to a report you fill in. Tell the secretary directly.');

		tick(check(sipho, 'Shared in the ministry'));
		send(container);
		await vi.waitFor(() => expect(puts(calls)).toHaveLength(1));
		expect(puts(calls)[0].options.body).toEqual(fixture.leaderSave.body);
		expect(puts(calls)[0].options.body.reports.every((row) => row.remarks === '')).toBe(true);
	});

	it('shows no comments box on a missing row even when this device may not fill it in', async () => {
		const { ctx, access } = leaderContext();
		access.write = false;
		const container = await mount(ctx);
		expect(cardFor(container, 'Sipho Zulu').querySelector('textarea')).toBeNull();
	});

	it('opens on the month the shell asks for, and a reload for an alert\'s month shows that month', async () => {
		let reload = null;
		const { ctx, calls } = leaderContext({
			initialPeriod: { year: 2026, month: 12 },
			registerReload: (fn) => { reload = fn; },
		});
		const container = await mount(ctx);
		expect(calls.requests[0].options).toEqual({ query: { month: '12', year: '2026', includeInactive: '1' } });
		expect(container.querySelector('.clm-ops-period').textContent).toBe('December 2026');

		await reload({ year: 2026, month: 10 });
		expect(calls.requests.at(-1).options).toEqual({ query: { month: '10', year: '2026', includeInactive: '1' } });
		expect(container.querySelector('.clm-ops-period').textContent).toBe('October 2026');
	});

	it('keeps the shown month and what he typed when an alert for another month is opened', async () => {
		let reload = null;
		const { ctx, calls } = leaderContext({ registerReload: (fn) => { reload = fn; } });
		answering(ctx, calls, () => twoMissing());
		const container = await mount(ctx);
		typeForBoth(container);
		await reload({ year: 2026, month: 10 });
		expect(calls.requests.at(-1).options).toEqual({ query: { month: '11', year: '2026', includeInactive: '1' } });
		expect(container.querySelector('.clm-ops-period').textContent).toBe('November 2026');
		expect(valuesOf(cardFor(container, 'Bongani Khumalo')).auxiliary).toBe(true);

		// Emptied again, nothing is held: the next alert's month shows.
		type(input(cardFor(container, 'Sipho Zulu'), 'Bible studies'), '');
		tick(check(cardFor(container, 'Sipho Zulu'), 'Shared in the ministry'));
		const bongani = cardFor(container, 'Bongani Khumalo');
		type(input(bongani, 'Bible studies'), '');
		tick(check(bongani, 'Auxiliary pioneer'));
		tick(check(bongani, 'Shared in the ministry'));
		await reload({ year: 2026, month: 10 });
		expect(calls.requests.at(-1).options).toEqual({ query: { month: '10', year: '2026', includeInactive: '1' } });
	});

	it('forgets what was sent even when the reload after it fails, so an alert\'s month still opens', async () => {
		let reload = null;
		const { ctx, calls } = leaderContext({ registerReload: (fn) => { reload = fn; } });
		let failGet = false;
		answering(ctx, calls, (method) => {
			if (method === 'PUT') return { saved: 2, cleared: 0 };
			if (failGet) throw refusal(500, 'internal_error', 'The request could not be completed.');
			return twoMissing();
		});
		const container = await mount(ctx);
		typeForBoth(container);
		failGet = true;
		send(container);
		await vi.waitFor(() => expect(container.textContent).toContain('Reports unavailable.'));
		expect(puts(calls)).toHaveLength(1);

		// Both were sent: nothing unsent holds November, so the alert's month opens.
		failGet = false;
		await reload({ year: 2026, month: 10 });
		expect(calls.requests.at(-1).options).toEqual({ query: { month: '10', year: '2026', includeInactive: '1' } });
	});

	it('forgets what was typed for a month that no longer lists anyone', async () => {
		let reload = null;
		const { ctx, calls } = leaderContext({ registerReload: (fn) => { reload = fn; } });
		let answer = twoMissing();
		answering(ctx, calls, () => clone(answer));
		const container = await mount(ctx);
		typeForBoth(container);

		answer = { ...twoMissing(), reports: [] };
		await reload();
		expect(container.textContent).toContain('No publishers were found in your groups for November 2026.');

		// Nothing typed is held for November any more: the alert's month opens.
		answer = twoMissing();
		await reload({ year: 2026, month: 10 });
		expect(calls.requests.at(-1).options).toEqual({ query: { month: '10', year: '2026', includeInactive: '1' } });
	});

	it('tells the shell which reports were sent, and for which month', async () => {
		const sent = [];
		const { ctx } = leaderContext({ onReportsSent: (ids, period) => sent.push([ids, period]) });
		const container = await mount(ctx);
		tick(check(cardFor(container, 'Sipho Zulu'), 'Shared in the ministry'));
		send(container);
		await vi.waitFor(() => expect(sent).toEqual([[['p-sipho'], { year: 2026, month: 11 }]]));
	});
});

describe('Field service in the administrator shell is unchanged', () => {
	function adminContext(answer) {
		const calls = [];
		return {
			calls,
			ctx: {
				scopes: ['field-service:read', 'field-service:write'],
				profile: {},
				request: vi.fn(async (method, path, options) => {
					calls.push({ method, path, options });
					return method === 'PUT' ? { saved: 1, cleared: 0 } : clone(answer);
				}),
				requestPdf: vi.fn(),
				helpers: {},
			},
		};
	}

	it('still lists the section by scope only', () => {
		expect(opsSectionsForScopes(['field-service:read'])).toEqual(['field-service']);
		expect(opsSectionsForScopes(fixture.meLeader.scopes)).toEqual([]);
		expect(opsSectionsForScopes(['session:self', 'assignments:self'])).toEqual([]);
	});

	it('keeps its title, every group in the PDF, Save reports, and the administrator body', async () => {
		// The administrator path's rows all carry canEdit: true since plugin 0.1.226.
		const answer = clone(fixture.leaderList);
		delete answer.groupLeaderAccess;
		answer.reports = answer.reports.map((row) => ({ ...row, canEdit: true }));
		const { ctx, calls } = adminContext(answer);
		const container = await mount(ctx);
		expect(container.querySelector('.clm-ops-heading').textContent).toBe('Field service');
		expect(container.textContent).toContain('Clearing every field on a saved report removes it.');
		expect([...container.querySelector('select[name="reportGroup"]').options].map((o) => o.value)).toEqual(['', '3']);
		expect(container.querySelector('[data-clm-report-readonly]')).toBeNull();
		expect([...container.querySelectorAll('.clm-ops-list input')].every((control) => !control.disabled)).toBe(true);

		tick(cardFor(container, 'Sipho Zulu').querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		await vi.waitFor(() => expect(calls.filter((call) => call.method === 'PUT')).toHaveLength(1));
		expect(calls.find((call) => call.method === 'PUT').options.body.reports).toEqual([{
			...fixture.leaderSave.body.reports[0],
			groupId: 3,
			clear: false,
			// The card showed no report.
			expectedUpdatedAt: null,
		}]);
	});

	it('shows a 409 as it is, without loading the month again or emptying the cards', async () => {
		const answer = clone(fixture.leaderList);
		delete answer.groupLeaderAccess;
		answer.reports = answer.reports.map((row) => ({ ...row, canEdit: true }));
		const { ctx, calls } = adminContext(answer);
		ctx.request = vi.fn(async (method, path, options) => {
			calls.push({ method, path, options });
			if (method === 'PUT') throw Object.assign(new Error('Already saved.'), { status: 409, code: 'clm_report_already_sent' });
			return clone(answer);
		});
		const container = await mount(ctx);
		const sipho = cardFor(container, 'Sipho Zulu');
		tick(sipho.querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		await vi.waitFor(() => expect(error(container).textContent).toBe('Already saved. (status 409, clm_report_already_sent)'));
		expect(calls.map((call) => call.method)).toEqual(['GET', 'PUT']);
		expect(cardFor(container, 'Sipho Zulu')).toBe(sipho);
		expect(sipho.querySelector('input[type="checkbox"]').checked).toBe(true);
		// The administrator's form never ticks anything for him.
		const studies = [...sipho.querySelectorAll('input')].find((control) => control.inputMode === 'numeric');
		studies.value = '4';
		studies.dispatchEvent(new Event('input', { bubbles: true }));
		const thandi = cardFor(container, 'Thandi Dlamini');
		const thandiMinistry = thandi.querySelector('input[type="checkbox"]');
		tick(thandiMinistry);
		const thandiStudies = [...thandi.querySelectorAll('input')].find((control) => control.inputMode === 'numeric');
		thandiStudies.value = '2';
		thandiStudies.dispatchEvent(new Event('input', { bubbles: true }));
		expect(thandiMinistry.checked).toBe(false);
	});

	it('keeps the Remarks box on every row and sends what the administrator types', async () => {
		const answer = clone(fixture.leaderList);
		delete answer.groupLeaderAccess;
		answer.reports = answer.reports.map((row) => ({ ...row, canEdit: true }));
		const { ctx, calls } = adminContext(answer);
		const container = await mount(ctx);
		expect(cards(container).every((card) => card.querySelector('textarea'))).toBe(true);
		const sipho = cardFor(container, 'Sipho Zulu');
		tick(sipho.querySelector('input[type="checkbox"]'));
		const remarks = sipho.querySelector('textarea');
		remarks.value = 'Phoned in';
		remarks.dispatchEvent(new Event('input', { bubbles: true }));
		buttonNamed(container, 'Save reports').click();
		buttonNamed(container, 'Confirm save').click();
		await vi.waitFor(() => expect(calls.filter((call) => call.method === 'PUT')).toHaveLength(1));
		expect(calls.find((call) => call.method === 'PUT').options.body.reports[0].remarks).toBe('Phoned in');
	});

	it('reads a missing canEdit (an older plugin) as editable', async () => {
		const answer = clone(fixture.leaderList);
		answer.reports = answer.reports.map((row) => {
			const older = { ...row };
			delete older.canEdit;
			return older;
		});
		const { ctx } = adminContext(answer);
		const container = await mount(ctx);
		expect(container.querySelector('[data-clm-report-readonly]')).toBeNull();
		expect([...cardFor(container, 'Thandi Dlamini').querySelectorAll('input, textarea')].every((control) => !control.disabled)).toBe(true);
	});

	it('without the scope or the publisher shell\'s checks, shows nothing', async () => {
		const { ctx, calls } = adminContext(fixture.leaderList);
		ctx.scopes = [];
		const container = await mount(ctx);
		expect(container.textContent).toContain('This device may not view field-service reports.');
		expect(calls).toHaveLength(0);
	});
});

describe('Group overseer: the save bar never sends by surprise', () => {
	it('keeps typing across months without asking, and offers no send when leaving', async () => {
		let guard = null;
		const { ctx, calls } = leaderContext({ registerDirtyGuard: (value) => { guard = value; } });
		const container = await mount(ctx);
		tick(cardFor(container, 'Sipho Zulu').querySelector('input[type="checkbox"]'));
		buttonNamed(container, 'Previous').click();
		await vi.waitFor(() => expect(container.querySelector('.clm-ops-period').textContent).toBe('October 2026'));
		expect(document.querySelector('.clm-ops-dialog-overlay')).toBeNull();
		expect(calls.requests.every((call) => call.method === 'GET')).toBe(true);
		expect(guard.save).toBeNull();
		// Leaving the section would lose November's typing, so it still counts.
		expect(guard.getDirtyCount()).toBeGreaterThan(0);
	});
});

describe('Group overseer: one-tap Remind action', () => {
	it('shows Remind only for active unreported non-self rows and transitions to Reminded on success', async () => {
		const list = clone(fixture.leaderList);
		list.reports.push(
			{
				...clone(fixture.leaderList.reports[1]),
				participantId: 'p-philip',
				participant: { firstName: 'Philip', lastName: 'Palmer' },
				canRemind: undefined,
				remindStatus: undefined,
			},
			{
				...clone(fixture.leaderList.reports[1]),
				participantId: 'p-inactive',
				canRemind: undefined,
				remindStatus: undefined,
				participant: { firstName: 'Old', lastName: 'Publisher' },
				participantActive: false,
			},
			{
				...clone(fixture.leaderList.reports[1]),
				participantId: 'p-cooled',
				canRemind: undefined,
				remindStatus: 'reminded',
				participant: { firstName: 'Samuel', lastName: 'Okafor' },
			},
			{
				...clone(fixture.leaderList.reports[1]),
				participantId: 'p-offline',
				canRemind: undefined,
				remindStatus: 'no_app',
				participant: { firstName: 'Martha', lastName: 'Lindqvist' },
			}
		);
		const { ctx, calls } = leaderContext({
			request: vi.fn(async (method, path, options) => {
				calls.requests.push({ method, path, options });
				if (method === 'POST' && path === '/field-service/remind') {
					return { sent: 1, skipped: 0, rateLimited: 0, results: [{ participantId: options.body.participantIds[0], status: 'sent' }] };
				}
				return clone(list);
			}),
		});
		const container = await mount(ctx);

		expect(cardFor(container, 'Thandi Dlamini').querySelector('[data-clm-remind]')).toBeNull();
		expect(cardFor(container, 'Philip Palmer').querySelector('[data-clm-remind]')).toBeNull();
		expect(cardFor(container, 'Old Publisher').querySelector('[data-clm-remind]')).toBeNull();
		expect(cardFor(container, 'Samuel Okafor').querySelector('[data-clm-remind]')).toBeNull();
		expect(cardFor(container, 'Samuel Okafor').querySelector('[data-clm-reminded="p-cooled"]')?.textContent.trim()).toBe('Reminded');
		expect(cardFor(container, 'Martha Lindqvist').querySelector('[data-clm-remind]')).toBeNull();
		expect(cardFor(container, 'Martha Lindqvist').querySelector('[data-clm-remind-status="no_app"]')?.textContent.trim()).toBe('No app');

		const siphoCard = cardFor(container, 'Sipho Zulu');
		const remindBtn = siphoCard.querySelector('[data-clm-remind="p-sipho"]');
		expect(remindBtn).toBeTruthy();
		expect(remindBtn.textContent.trim()).toBe('Remind');

		remindBtn.click();
		await vi.waitFor(() => expect(calls.requests.filter((c) => c.method === 'POST')).toHaveLength(1));
		expect(calls.requests.find((c) => c.method === 'POST')).toEqual({
			method: 'POST',
			path: '/field-service/remind',
			options: { body: { month: 11, year: 2026, participantIds: ['p-sipho'] } },
		});
		await vi.waitFor(() => expect(siphoCard.querySelector('[data-clm-reminded="p-sipho"]')?.textContent.trim()).toBe('Reminded'));
		expect(siphoCard.querySelector('[data-clm-remind="p-sipho"]')).toBeNull();
		expect(calls.messages).toContainEqual({ text: 'Reminder sent to Sipho Zulu.', kind: 'success' });
	});

	it('retires Remind to No app on no_app and to Report received with auto-refresh when clean on already_reported', async () => {
		let answer = 'no_app';
		const { ctx, calls } = leaderContext({
			request: vi.fn(async (method, path, options) => {
				calls.requests.push({ method, path, options });
				if (path === fixture.routes.remind.path.replace('/clm-mobile/v1', '')) {
					expect(options.body).toEqual(fixture.leaderRemind.body);
					return { sent: 0, skipped: 1, rateLimited: 0, results: [{ participantId: 'p-sipho', status: answer }] };
				}
				return clone(fixture.leaderList);
			}),
		});
		const container = await mount(ctx);
		const button = cardFor(container, 'Sipho Zulu').querySelector('[data-clm-remind="p-sipho"]');
		button.click();
		await vi.waitFor(() => expect(calls.messages).toContainEqual({ text: 'Sipho Zulu does not use the app, so no reminder was sent.', kind: 'info' }));
		expect(cardFor(container, 'Sipho Zulu').querySelector('[data-clm-remind="p-sipho"]')).toBeNull();
		expect(cardFor(container, 'Sipho Zulu').querySelector('[data-clm-remind-status="no_app"]')?.textContent.trim()).toBe('No app');
		expect(calls.requests.filter((c) => c.method === 'GET')).toHaveLength(1);

		// Clean already_reported triggers automatic refresh.
		answer = 'already_reported';
		const container2 = await mount(ctx);
		const getBefore = calls.requests.filter((c) => c.method === 'GET').length;
		cardFor(container2, 'Sipho Zulu').querySelector('[data-clm-remind="p-sipho"]').click();
		await vi.waitFor(() => expect(calls.requests.filter((c) => c.method === 'GET').length).toBe(getBefore + 1));
	});

	it('preserves unsaved edits and shows Refresh list notice on already_reported when dirty', async () => {
		const list = clone(fixture.leaderList);
		list.reports.push({
			...clone(fixture.leaderList.reports[1]),
			participantId: 'p-elena',
			participant: { firstName: 'Elena', lastName: 'Morales' },
		});
		const { ctx, calls } = leaderContext({
			request: vi.fn(async (method, path, options) => {
				calls.requests.push({ method, path, options });
				if (method === 'POST' && path === '/field-service/remind') {
					return { sent: 0, skipped: 1, rateLimited: 0, results: [{ participantId: 'p-sipho', status: 'already_reported' }] };
				}
				return clone(list);
			}),
		});
		const container = await mount(ctx);
		const elenaCheckbox = cardFor(container, 'Elena Morales').querySelector('input[type="checkbox"]');
		elenaCheckbox.checked = true;
		elenaCheckbox.dispatchEvent(new Event('change', { bubbles: true }));

		cardFor(container, 'Sipho Zulu').querySelector('[data-clm-remind="p-sipho"]').click();
		await vi.waitFor(() => expect(cardFor(container, 'Sipho Zulu').querySelector('[data-clm-remind-status="already_reported"]')?.textContent.trim()).toBe('Report received'));
		expect(calls.requests.filter((c) => c.method === 'GET')).toHaveLength(1);
		expect(cardFor(container, 'Elena Morales').querySelector('input[type="checkbox"]').checked).toBe(true);
		const notice = container.querySelector('.clm-ops-refresh-notice');
		expect(notice.hidden).toBe(false);
		expect(notice.textContent).toContain("Sipho Zulu's report is already in. Your unsaved edits on other rows are kept.");
	});

	it('offers Remind again once the last reminder is a day old, on a page that stayed open', async () => {
		vi.useFakeTimers({ toFake: ['Date'] });
		try {
			vi.setSystemTime(new Date('2026-12-02T08:00:00Z'));
			let reload = null;
			const { ctx } = leaderContext({
				registerReload: (fn) => { reload = fn; },
				request: vi.fn(async (method, path) => (method === 'POST' && path === '/field-service/remind'
					? { sent: 1, skipped: 0, rateLimited: 0, results: [{ participantId: 'p-sipho', status: 'sent' }] }
					: clone(fixture.leaderList))),
			});
			const container = await mount(ctx);
			const card = () => cardFor(container, 'Sipho Zulu');
			card().querySelector('[data-clm-remind="p-sipho"]').click();
			await vi.waitFor(() => expect(card().querySelector('[data-clm-reminded="p-sipho"]')).toBeTruthy());
			for (const [now, again] of [['2026-12-03T07:59:00Z', false], ['2026-12-03T08:01:00Z', true]]) {
				vi.setSystemTime(new Date(now));
				const before = card();
				await reload();
				await vi.waitFor(() => expect(card()).not.toBe(before));
				expect(card().querySelector('[data-clm-remind="p-sipho"]') !== null).toBe(again);
				expect(card().querySelector('[data-clm-reminded="p-sipho"]') === null).toBe(again);
			}
		} finally {
			vi.useRealTimers();
		}
	});

	it('offers no Remind where WordPress does not say so (another month, or an older plugin)', async () => {
		const list = clone(fixture.leaderList);
		delete list.reports[1].canRemind;
		delete list.reports[1].remindStatus;
		const { ctx } = leaderContext({ request: vi.fn(async () => clone(list)) });
		const container = await mount(ctx);
		expect(cardFor(container, 'Sipho Zulu').querySelector('[data-clm-remind]')).toBeNull();
	});

	it('transitions to Reminded and informs the overseer when rate-limited', async () => {
		const { ctx, calls } = leaderContext({
			request: vi.fn(async (method, path, options) => {
				calls.requests.push({ method, path, options });
				if (method === 'POST' && path === '/field-service/remind') {
					return { sent: 0, skipped: 0, rateLimited: 1, results: [{ participantId: 'p-sipho', status: 'rate_limited' }] };
				}
				return clone(fixture.leaderList);
			}),
		});
		const container = await mount(ctx);
		const siphoCard = cardFor(container, 'Sipho Zulu');
		siphoCard.querySelector('[data-clm-remind="p-sipho"]').click();
		await vi.waitFor(() => expect(siphoCard.querySelector('[data-clm-reminded="p-sipho"]')).toBeTruthy());
		expect(calls.messages).toContainEqual({ text: 'Sipho Zulu was already reminded in the last 24 hours.', kind: 'info' });
	});

	it('sends bulk reminders after confirmation, updates badges for mixed results, and preserves unsaved edits', async () => {
		const list = clone(fixture.leaderList);
		list.reports.push(
			{
				...clone(fixture.leaderList.reports[1]),
				participantId: 'p-naledi',
				canRemind: true,
				remindStatus: 'ready',
				participant: { firstName: 'Naledi', lastName: 'Khoza' },
			},
			{
				...clone(fixture.leaderList.reports[1]),
				participantId: 'p-david',
				canRemind: true,
				remindStatus: 'ready',
				participant: { firstName: 'David', lastName: 'Chen' },
			},
			{
				...clone(fixture.leaderList.reports[1]),
				participantId: 'p-elena',
				canRemind: true,
				remindStatus: 'ready',
				participant: { firstName: 'Elena', lastName: 'Morales' },
			},
			{
				...clone(fixture.leaderList.reports[1]),
				participantId: 'p-offline',
				canRemind: false,
				remindStatus: 'no_app',
				participant: { firstName: 'Martha', lastName: 'Lindqvist' },
			},
		);
		const { ctx, calls } = leaderContext({
			request: vi.fn(async (method, path, options) => {
				calls.requests.push({ method, path, options });
				if (method === 'POST' && path === '/field-service/remind') {
					return {
						sent: 1,
						skipped: 2,
						rateLimited: 1,
						results: [
							{ participantId: 'p-sipho', status: 'sent' },
							{ participantId: 'p-naledi', status: 'rate_limited' },
							{ participantId: 'p-david', status: 'already_reported' },
							{ participantId: 'p-elena', status: 'no_app' },
						],
					};
				}
				return clone(list);
			}),
		});
		const container = await mount(ctx);
		const bulkBtn = container.querySelector('[data-clm-bulk-remind="1"]');
		const copyBtn = container.querySelector('[data-clm-copy-no-app="1"]');
		expect(bulkBtn?.hidden).toBe(false);
		expect(bulkBtn?.textContent.trim()).toBe('Remind all missing (4)');
		expect(copyBtn?.hidden).toBe(false);
		expect(copyBtn?.textContent.trim()).toBe('Copy no-app list (1)');

		// Unsaved edit on Martha's card must be preserved.
		const marthaCheckbox = cardFor(container, 'Martha Lindqvist').querySelector('input[type="checkbox"]');
		marthaCheckbox.checked = true;
		marthaCheckbox.dispatchEvent(new Event('change', { bubbles: true }));

		bulkBtn.click();
		const confirmBtn = document.querySelector('[data-clm-bulk-remind-confirm="1"]');
		expect(confirmBtn).toBeTruthy();
		expect(document.body.textContent).toContain('Send a field-service report reminder to 4 publishers for November 2026?');
		confirmBtn.click();

		await vi.waitFor(() => expect(calls.requests.filter((c) => c.method === 'POST')).toHaveLength(1));
		expect(calls.requests.find((c) => c.method === 'POST')).toEqual({
			method: 'POST',
			path: '/field-service/remind',
			options: {
				body: {
					month: 11,
					year: 2026,
					participantIds: ['p-sipho', 'p-naledi', 'p-david', 'p-elena'],
				},
			},
		});

		await vi.waitFor(() => expect(cardFor(container, 'Sipho Zulu').querySelector('[data-clm-reminded="p-sipho"]')).toBeTruthy());
		expect(cardFor(container, 'Naledi Khoza').querySelector('[data-clm-reminded="p-naledi"]')).toBeTruthy();
		expect(cardFor(container, 'David Chen').querySelector('[data-clm-remind-status="already_reported"]')?.textContent.trim()).toBe('Report received');
		expect(cardFor(container, 'Elena Morales').querySelector('[data-clm-remind-status="no_app"]')?.textContent.trim()).toBe('No app');
		expect(cardFor(container, 'Martha Lindqvist').querySelector('input[type="checkbox"]').checked).toBe(true);
		const notice = container.querySelector('.clm-ops-refresh-notice');
		expect(notice.hidden).toBe(false);
		expect(notice.textContent).toContain("1 publisher's report is already in. Your unsaved edits on other rows are kept.");
		expect(calls.messages).toContainEqual({
			text: 'Reminder sent to 1 publisher, 1 already reminded in the last 24 hours, 1 already reported, 1 without the app.',
			kind: 'success',
		});
		expect(bulkBtn.hidden).toBe(true);
		// Martha's report is typed, so only Elena is left to ask.
		expect(copyBtn.textContent.trim()).toBe('Copy no-app list (1)');
	});

	it('copies plain-text no-app list and shows manual copy fallback when clipboard fails', async () => {
		const writeText = vi.fn(async () => {});
		Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
		const list = clone(fixture.leaderList);
		list.reports.push({
			...clone(fixture.leaderList.reports[1]),
			participantId: 'p-offline',
			canRemind: false,
			remindStatus: 'no_app',
			participant: { firstName: 'Martha', lastName: 'Lindqvist' },
		});
		const { ctx, calls } = leaderContext({ request: vi.fn(async () => clone(list)) });
		const container = await mount(ctx);

		const copyBtn = container.querySelector('[data-clm-copy-no-app="1"]');
		expect(copyBtn?.textContent.trim()).toBe('Copy no-app list (1)');
		copyBtn.click();

		await vi.waitFor(() => expect(writeText).toHaveBeenCalledTimes(1));
		const copied = writeText.mock.calls[0][0];
		expect(copied).toBe('No report yet for November 2026, and no app: ask them yourself.\n- Martha Lindqvist');
		expect(calls.messages).toContainEqual({ text: 'Copied no-app list (1).', kind: 'success' });

		writeText.mockRejectedValueOnce(new Error('denied'));
		copyBtn.click();
		await vi.waitFor(() => expect(container.querySelector('[data-clm-no-app-fallback="1"]').hidden).toBe(false));
		expect(container.querySelector('[data-clm-no-app-fallback="1"] textarea').value).toBe(copied);
		expect(calls.messages).toContainEqual({ text: 'Automatic copying is unavailable. Copy the list manually.', kind: 'info' });

		// Closing it puts the focus back on the button, or on the heading when the bar is gone.
		const close = container.querySelector('.clm-ops-manual-copy-close');
		close.focus();
		close.click();
		expect(container.querySelector('[data-clm-no-app-fallback="1"]').hidden).toBe(true);
		expect(document.activeElement).toBe(copyBtn);
		writeText.mockRejectedValueOnce(new Error('denied'));
		copyBtn.click();
		await vi.waitFor(() => expect(container.querySelector('[data-clm-no-app-fallback="1"]').hidden).toBe(false));
		container.querySelector('.clm-ops-bulk-remind-bar').hidden = true;
		close.focus();
		close.click();
		expect(document.activeElement).toBe(container.querySelector('.clm-ops-heading'));
	});

	const missingRow = (participantId, firstName, lastName, remindStatus = 'ready') => ({
		...clone(fixture.leaderList.reports[1]),
		participantId,
		canRemind: remindStatus === 'ready',
		remindStatus,
		participant: { firstName, lastName },
	});
	/** His list with these missing rows; onRemind answers POST /field-service/remind, onList each read after the first. */
	async function mountMissing(rows, onRemind, onList = null, overrides = {}) {
		const list = clone(fixture.leaderList);
		list.reports = [list.reports[0], ...rows];
		let reads = 0;
		const made = leaderContext({
			request: vi.fn(async (method, path, options) => {
				made.calls.requests.push({ method, path, options });
				if (method === 'POST') return onRemind(options.body);
				reads += 1;
				if (reads > 1 && onList) return onList(options);
				return clone(list);
			}),
			...overrides,
		});
		const container = await mount(made.ctx);
		return {
			container,
			calls: made.calls,
			list,
			bulk: container.querySelector('[data-clm-bulk-remind="1"]'),
			copy: container.querySelector('[data-clm-copy-no-app="1"]'),
			bar: container.querySelector('.clm-ops-bulk-remind-bar'),
			posts: () => made.calls.requests.filter((call) => call.method === 'POST').map((call) => call.options.body),
			reads: () => made.calls.requests.filter((call) => call.method === 'GET').length,
		};
	}
	function sendToAll(page) {
		page.bulk.click();
		document.querySelector('[data-clm-bulk-remind-confirm="1"]').click();
	}
	const answerAll = (status) => (body) => ({
		sent: status === 'sent' ? body.participantIds.length : 0,
		skipped: 0,
		rateLimited: 0,
		results: body.participantIds.map((participantId) => ({ participantId, status })),
	});

	it('leaves out whose report is typed but not sent yet', async () => {
		const page = await mountMissing(
			[missingRow('p-sipho', 'Sipho', 'Zulu'), missingRow('p-naledi', 'Naledi', 'Khoza'), missingRow('p-martha', 'Martha', 'Lindqvist', 'no_app')],
			answerAll('sent'),
		);
		expect(page.bulk.textContent).toBe('Remind all missing (2)');
		const sipho = cardFor(page.container, 'Sipho Zulu').querySelector('input[type="checkbox"]');
		tick(sipho);
		expect(page.bulk.textContent).toBe('Remind all missing (1)');
		tick(cardFor(page.container, 'Martha Lindqvist').querySelector('input[type="checkbox"]'));
		expect(page.copy.hidden).toBe(true);

		sendToAll(page);
		await vi.waitFor(() => expect(page.calls.messages).toContainEqual({ text: 'Reminder sent to 1 publisher.', kind: 'success' }));
		expect(page.posts().map((body) => body.participantIds)).toEqual([['p-naledi']]);

		// Taken back, he is missing again.
		tick(sipho);
		expect(page.bulk.textContent).toBe('Remind all missing (1)');
	});

	it('loads the month again after already reported when nothing is typed', async () => {
		const page = await mountMissing([missingRow('p-sipho', 'Sipho', 'Zulu')], answerAll('already_reported'), () => {
			const list = clone(fixture.leaderList);
			list.reports[1] = { ...list.reports[1], id: 'r-sipho', ministry: true, submittedBy: 'self', canEdit: false, canRemind: undefined, remindStatus: undefined };
			return list;
		});
		sendToAll(page);
		await vi.waitFor(() => expect(page.reads()).toBe(2));
		await vi.waitFor(() => expect(cardFor(page.container, 'Sipho Zulu').textContent).toContain('Saved'));
		expect(page.calls.messages).toContainEqual({ text: '1 already reported.', kind: 'info' });
		expect(page.container.querySelector('.clm-ops-refresh-notice').hidden).toBe(true);
	});

	it('says that nobody was reminded and loads the month again when somebody left the group or was deleted', async () => {
		for (const [status, code] of [[403, 'clm_group_leader_outside_group'], [404, 'clm_participant_not_found']]) {
			const page = await mountMissing(
				[missingRow('p-sipho', 'Sipho', 'Zulu'), missingRow('p-gone', 'Naledi', 'Khoza'), missingRow('p-elena', 'Elena', 'Morales')],
				() => { throw Object.assign(new Error('Refused.'), { status, code }); },
				() => {
					const list = clone(fixture.leaderList);
					list.reports = [list.reports[0], missingRow('p-sipho', 'Sipho', 'Zulu'), missingRow('p-elena', 'Elena', 'Morales')];
					return list;
				},
			);
			tick(cardFor(page.container, 'Elena Morales').querySelector('input[type="checkbox"]'));
			sendToAll(page);
			await vi.waitFor(() => expect(error(page.container).textContent).toBe('The list has changed, so no reminder was sent. Check it and try again.'));
			expect(page.reads()).toBe(2);
			expect(cardFor(page.container, 'Naledi Khoza')).toBeUndefined();
			expect(cardFor(page.container, 'Elena Morales').querySelector('input[type="checkbox"]').checked).toBe(true);
			await vi.waitFor(() => expect(page.bulk.textContent).toBe('Remind all missing (1)'));
			expect(page.bulk.disabled).toBe(false);
		}
	});

	it('still says what the first batch did when a later one fails, and never that nobody was reminded after a lost answer', async () => {
		const many = Array.from({ length: 251 }, (_, index) => missingRow(`p-${index + 1}`, 'Publisher', String(index + 1)));
		const page = await mountMissing(many, (body) => {
			if (body.participantIds.length === 1) throw Object.assign(new Error('WordPress could not answer.'), { status: 500, code: 'clm_internal_error' });
			return answerAll('sent')(body);
		});
		sendToAll(page);
		await vi.waitFor(() => expect(error(page.container).textContent).toContain('Reminders sent to 250 publishers. WordPress could not answer.'));

		const lost = await mountMissing([missingRow('p-sipho', 'Sipho', 'Zulu')], () => { throw new TypeError('The connection was lost.'); });
		sendToAll(lost);
		await vi.waitFor(() => expect(error(lost.container).textContent).toBe('The connection was lost.'));

		const refused = await mountMissing([missingRow('p-sipho', 'Sipho', 'Zulu')], () => { throw Object.assign(new Error('WordPress could not answer.'), { status: 500 }); });
		sendToAll(refused);
		await vi.waitFor(() => expect(error(refused.container).textContent).toContain('No reminder was sent. WordPress could not answer.'));
	}, 15_000);

	it('puts an answer that comes after another month was picked under the month it is for', async () => {
		let answer = null;
		const page = await mountMissing(
			[missingRow('p-sipho', 'Sipho', 'Zulu')],
			() => new Promise((done) => { answer = done; }),
			() => {
				const list = clone(fixture.leaderList);
				list.month = 10;
				list.reports.forEach((row) => { row.month = 10; });
				return list;
			},
		);
		sendToAll(page);
		await vi.waitFor(() => expect(answer).not.toBeNull());
		buttonNamed(page.container, 'Previous').click();
		await vi.waitFor(() => expect(page.container.querySelector('.clm-ops-period').textContent).toBe('October 2026'));
		await vi.waitFor(() => expect(cardFor(page.container, 'Sipho Zulu')).toBeTruthy());
		answer({ sent: 0, skipped: 1, rateLimited: 0, results: [{ participantId: 'p-sipho', status: 'already_reported' }] });
		await vi.waitFor(() => expect(page.calls.messages).toContainEqual({ text: 'November 2026: 1 already reported.', kind: 'info' }));
		expect(cardFor(page.container, 'Sipho Zulu').querySelector('[data-clm-remind-status="already_reported"]')).toBeNull();
		expect(page.container.querySelector('.clm-ops-refresh-notice').hidden).toBe(true);
		expect(page.reads()).toBe(2);
	});

	it('marks the cards of the month loaded again meanwhile, not the ones taken off the page', async () => {
		let answer = null;
		let reload = null;
		const page = await mountMissing(
			[missingRow('p-sipho', 'Sipho', 'Zulu')],
			() => new Promise((done) => { answer = done; }),
			null,
			{ registerReload: (fn) => { reload = fn; } },
		);
		sendToAll(page);
		await vi.waitFor(() => expect(answer).not.toBeNull());
		await reload();
		answer({ sent: 1, skipped: 0, rateLimited: 0, results: [{ participantId: 'p-sipho', status: 'sent' }] });
		await vi.waitFor(() => expect(cardFor(page.container, 'Sipho Zulu').querySelector('[data-clm-reminded="p-sipho"]')).toBeTruthy());
		expect(page.bar.hidden).toBe(true);
	});

	it('has the buttons back after a Refresh without a connection', async () => {
		let reload = null;
		const page = await mountMissing(
			[missingRow('p-sipho', 'Sipho', 'Zulu'), missingRow('p-martha', 'Martha', 'Lindqvist', 'no_app')],
			answerAll('sent'),
			() => { throw new TypeError('Failed to fetch'); },
			{ registerReload: (fn) => { reload = fn; } },
		);
		await reload({ preserveOnNetworkError: true });
		expect(page.reads()).toBe(2);
		expect(page.bar.hidden).toBe(false);
		expect(page.bulk.textContent).toBe('Remind all missing (1)');
		expect(page.copy.textContent).toBe('Copy no-app list (1)');
	});

	it('keeps the focus in the section once the bulk button is gone', async () => {
		const page = await mountMissing([missingRow('p-sipho', 'Sipho', 'Zulu'), missingRow('p-martha', 'Martha', 'Lindqvist', 'no_app')], answerAll('sent'));
		page.bulk.focus();
		sendToAll(page);
		await vi.waitFor(() => expect(page.bulk.hidden).toBe(true));
		expect(document.activeElement).toBe(page.copy);

		const alone = await mountMissing([missingRow('p-sipho', 'Sipho', 'Zulu')], answerAll('sent'));
		alone.bulk.focus();
		sendToAll(alone);
		await vi.waitFor(() => expect(alone.bar.hidden).toBe(true));
		expect(document.activeElement).toBe(alone.container.querySelector('.clm-ops-heading'));
	});
});
