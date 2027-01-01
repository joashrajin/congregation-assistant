// @vitest-environment jsdom
// iPhone/iPad web app (admin mode): the Field service section shares the month's report PDF.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { deliverPdf, renderOpsSection, reportPdfQuery } from '../assets/admin-web-ops.mjs';

const PDF = new Uint8Array([...'%PDF-1.7\nreport sheets\n%%EOF'].map((c) => c.charCodeAt(0)));

function monthData() {
	return {
		month: 9,
		year: 2026,
		groups: [{ id: 3, label: 'Group 3' }, { id: 4, label: 'Group 4' }],
		reports: [{
			id: 'r1', participantId: 'p1', groupId: 3, participant: { firstName: 'Zelda', lastName: 'Vernon' },
			ministry: true, bibleStudies: 1, hours: null, pioneerAux: false, remarks: null, pioneerStatus: 'none',
		}],
	};
}

async function mount(overrides = {}) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const calls = { requests: [], pdf: [] };
	const ctx = {
		scopes: ['field-service:read', 'field-service:write'],
		profile: {},
		request: vi.fn(async (method, path, options) => {
			calls.requests.push({ method, path, options });
			return monthData();
		}),
		requestPdf: vi.fn(async (path, options) => {
			calls.pdf.push({ path, options });
			return { bytes: PDF.slice(), filename: 'clm-field-service-2026-09-all-groups.pdf' };
		}),
		helpers: {},
		...overrides,
	};
	await renderOpsSection('field-service', container, ctx);
	return { container, ctx, calls };
}

const buttonNamed = (root, name) => [...root.querySelectorAll('button')].find((b) => b.textContent.trim() === name);
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

beforeEach(() => {
	vi.useRealTimers();
});

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
});

describe('reportPdfQuery', () => {
	it('names the shown month and leaves the group out for every group', () => {
		expect(reportPdfQuery(2026, 9, '')).toEqual({ month: '9', year: '2026' });
		expect(reportPdfQuery(2026, 9, null)).toEqual({ month: '9', year: '2026' });
		expect(reportPdfQuery(2026, 9, '4')).toEqual({ month: '9', year: '2026', groupId: '4' });
		expect(reportPdfQuery(2026, 9, 4)).toEqual({ month: '9', year: '2026', groupId: '4' });
	});
});

describe('Field service report PDF sharing', () => {
	it('offers every group or one, from the groups the server returned', async () => {
		const { container } = await mount();
		const select = container.querySelector('select[name="reportGroup"]');
		expect([...select.options].map((o) => [o.value, o.textContent])).toEqual([
			['', 'All groups (one page each)'], ['3', 'Group 3'], ['4', 'Group 4'],
		]);
		expect(select.value).toBe('');
		expect(buttonNamed(container, 'Share PDF')).toBeTruthy();
	});

	it('requests the shown month for all groups and hands the file to the share sheet', async () => {
		const share = vi.fn(async () => {});
		vi.stubGlobal('navigator', { canShare: (data) => data.files.length === 1, share });
		const { container, calls } = await mount();

		buttonNamed(container, 'Share PDF').click();
		await vi.waitFor(() => expect(share).toHaveBeenCalledTimes(1));

		// The month WordPress opened the section on (its answer says September 2026), not the device's.
		expect(calls.requests[0]).toEqual({ method: 'GET', path: '/field-service', options: { query: { includeInactive: '1' } } });
		expect(calls.pdf).toEqual([{
			path: '/field-service/report',
			options: { query: { month: '9', year: '2026' } },
		}]);
		const shared = share.mock.calls[0][0];
		expect(shared.files).toHaveLength(1);
		expect(shared.files[0].name).toBe('clm-field-service-2026-09-all-groups.pdf');
		expect(shared.files[0].type).toBe('application/pdf');
		expect(shared.files[0].size).toBe(PDF.length);
		await vi.waitFor(() => expect(container.textContent).toContain('handed to the share sheet'));
	});

	it('asks for the chosen group only', async () => {
		vi.stubGlobal('navigator', { canShare: () => true, share: vi.fn(async () => {}) });
		const { container, calls } = await mount();
		const select = container.querySelector('select[name="reportGroup"]');
		select.value = '4';
		select.dispatchEvent(new Event('change', { bubbles: true }));

		buttonNamed(container, 'Share PDF').click();
		await vi.waitFor(() => expect(calls.pdf).toHaveLength(1));

		expect(calls.pdf[0].options.query.groupId).toBe('4');
	});

	it('downloads the PDF when the browser cannot share files', async () => {
		vi.stubGlobal('navigator', {});
		const createObjectURL = vi.fn(() => 'blob:report');
		const revokeObjectURL = vi.fn();
		vi.stubGlobal('URL', Object.assign(function URLStub(...args) { return new globalThis.URL(...args); }, { createObjectURL, revokeObjectURL }));
		let clicked = null;
		vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () { clicked = { href: this.href, download: this.download }; });
		const { container } = await mount();

		buttonNamed(container, 'Share PDF').click();
		await vi.waitFor(() => expect(clicked).not.toBeNull());

		expect(clicked.download).toBe('clm-field-service-2026-09-all-groups.pdf');
		expect(clicked.href).toBe('blob:report');
		await vi.waitFor(() => expect(container.textContent).toContain('downloaded'));
	});

	it('is not an error when the person closes the share sheet', async () => {
		const abort = Object.assign(new Error('closed'), { name: 'AbortError' });
		vi.stubGlobal('navigator', { canShare: () => true, share: vi.fn(async () => { throw abort; }) });
		const { container } = await mount();

		buttonNamed(container, 'Share PDF').click();

		await vi.waitFor(() => expect(container.textContent).toContain('Sharing was cancelled.'));
		expect(container.querySelector('.clm-ops-error').hidden).toBe(true);
	});

	it('keeps the prepared PDF for a second tap when the browser wants a fresh gesture', async () => {
		const refused = Object.assign(new Error('gesture'), { name: 'NotAllowedError' });
		const share = vi.fn()
			.mockRejectedValueOnce(refused)
			.mockResolvedValueOnce(undefined);
		vi.stubGlobal('navigator', { canShare: () => true, share });
		const { container, calls } = await mount();

		buttonNamed(container, 'Share PDF').click();
		await vi.waitFor(() => expect(buttonNamed(container, 'Tap to share clm-field-service-2026-09-all-groups.pdf')).toBeTruthy());
		expect(calls.pdf).toHaveLength(1);

		buttonNamed(container, 'Tap to share clm-field-service-2026-09-all-groups.pdf').click();
		await vi.waitFor(() => expect(share).toHaveBeenCalledTimes(2));

		expect(calls.pdf, 'The second tap shares the prepared file; it does not download it again.').toHaveLength(1);
		await vi.waitFor(() => expect(buttonNamed(container, 'Share PDF')).toBeTruthy());
	});

	it('drops a prepared PDF when the month changes', async () => {
		const refused = Object.assign(new Error('gesture'), { name: 'NotAllowedError' });
		vi.stubGlobal('navigator', { canShare: () => true, share: vi.fn(async () => { throw refused; }) });
		const { container } = await mount();
		buttonNamed(container, 'Share PDF').click();
		await vi.waitFor(() => expect(buttonNamed(container, 'Tap to share clm-field-service-2026-09-all-groups.pdf')).toBeTruthy());

		buttonNamed(container, 'Previous').click();

		await vi.waitFor(() => expect(buttonNamed(container, 'Share PDF')).toBeTruthy());
	});

	it('drops a report that finishes after the month changed', async () => {
		const share = vi.fn(async () => {});
		vi.stubGlobal('navigator', { canShare: () => true, share });
		let release;
		const gate = new Promise((resolve) => { release = resolve; });
		const requestPdf = vi.fn(async () => {
			await gate;
			return { bytes: PDF.slice(), filename: 'clm-field-service-2026-09-all-groups.pdf' };
		});
		const { container } = await mount({ requestPdf });
		buttonNamed(container, 'Share PDF').click();
		await vi.waitFor(() => expect(requestPdf).toHaveBeenCalledTimes(1));

		buttonNamed(container, 'Previous').click();
		release();

		await vi.waitFor(() => expect(buttonNamed(container, 'Share PDF').disabled).toBe(false));
		expect(share, 'The old month is not sent while another month is on screen.').not.toHaveBeenCalled();
		expect(container.textContent).not.toContain('handed to the share sheet');
		expect(container.querySelector('.clm-ops-error').hidden).toBe(true);
	});

	it('drops a report that finishes after another group was chosen', async () => {
		const share = vi.fn(async () => {});
		vi.stubGlobal('navigator', { canShare: () => true, share });
		let release;
		const gate = new Promise((resolve) => { release = resolve; });
		const requestPdf = vi.fn(async () => {
			await gate;
			return { bytes: PDF.slice(), filename: 'clm-field-service-2026-09-all-groups.pdf' };
		});
		const { container } = await mount({ requestPdf });
		buttonNamed(container, 'Share PDF').click();
		await vi.waitFor(() => expect(requestPdf).toHaveBeenCalledTimes(1));

		const select = container.querySelector('select[name="reportGroup"]');
		select.value = '4';
		select.dispatchEvent(new Event('change', { bubbles: true }));
		release();

		await vi.waitFor(() => expect(buttonNamed(container, 'Share PDF').disabled).toBe(false));
		expect(share).not.toHaveBeenCalled();
	});

	it('still shares a report when nothing changed while it was prepared', async () => {
		const share = vi.fn(async () => {});
		vi.stubGlobal('navigator', { canShare: () => true, share });
		let release;
		const gate = new Promise((resolve) => { release = resolve; });
		const requestPdf = vi.fn(async () => {
			await gate;
			return { bytes: PDF.slice(), filename: 'clm-field-service-2026-09-all-groups.pdf' };
		});
		const { container } = await mount({ requestPdf });
		buttonNamed(container, 'Share PDF').click();
		await vi.waitFor(() => expect(requestPdf).toHaveBeenCalledTimes(1));

		release();

		await vi.waitFor(() => expect(share).toHaveBeenCalledTimes(1));
	});

	it('shows the server error and no file when the report cannot be prepared', async () => {
		const share = vi.fn();
		vi.stubGlobal('navigator', { canShare: () => true, share });
		const failure = Object.assign(new Error('You are not allowed to access this group.'), { status: 403, code: 'group_forbidden' });
		const { container } = await mount({ requestPdf: vi.fn(async () => { throw failure; }) });

		buttonNamed(container, 'Share PDF').click();

		await vi.waitFor(() => expect(container.querySelector('.clm-ops-error').textContent).toContain('not allowed to access this group'));
		expect(container.querySelector('.clm-ops-error').textContent).toContain('status 403');
		expect(share).not.toHaveBeenCalled();
		expect(buttonNamed(container, 'Share PDF').disabled).toBe(false);
	});

	it('shows nothing for a device without the field-service read scope', async () => {
		const { container, ctx } = await mount({ scopes: ['schedule:read'] });

		expect(container.textContent).toContain('This device may not view field-service reports.');
		expect(buttonNamed(container, 'Share PDF')).toBeUndefined();
		expect(ctx.requestPdf).not.toHaveBeenCalled();
	});

	it('fails closed if the scope is gone when the button is tapped', async () => {
		vi.stubGlobal('navigator', { canShare: () => true, share: vi.fn() });
		const { container, ctx } = await mount();
		ctx.scopes.splice(0, ctx.scopes.length);

		buttonNamed(container, 'Share PDF').click();
		await flush();

		expect(ctx.requestPdf).not.toHaveBeenCalled();
		expect(container.querySelector('.clm-ops-error').textContent).toContain('no longer allowed');
	});

	it('fallbackPdfShareController restores keyboard focus across outcomes and delegates to ctx.helpers.runWithBusyButtonFocus when provided', async () => {
		const shareMock = vi.fn(async () => {});
		vi.stubGlobal('navigator', { canShare: () => true, share: shareMock });

		// Without ctx.helpers.runWithBusyButtonFocus (built-in fallback guards)
		{
			const { container, ctx } = await mount({
				requestPdf: vi.fn(async () => {
					const btn = buttonNamed(container, 'Share PDF');
					btn.blur();
					return { bytes: PDF.slice(), filename: 'clm-field-service-2026-09-all-groups.pdf' };
				}),
			});
			const btn = buttonNamed(container, 'Share PDF');
			const other = container.querySelector('select[name="reportGroup"]');
			btn.focus();
			expect(document.activeElement).toBe(btn);
			btn.click();
			await vi.waitFor(() => expect(container.textContent).toContain('handed to the share sheet'));
			expect(btn.disabled).toBe(false);
			expect(document.activeElement).toBe(btn);

			// Does not steal focus when user moves focus elsewhere during export.
			ctx.requestPdf.mockImplementationOnce(async () => {
				other.focus();
				return { bytes: PDF.slice(), filename: 'clm-field-service-2026-09-all-groups.pdf' };
			});
			btn.focus();
			btn.click();
			await vi.waitFor(() => expect(ctx.requestPdf).toHaveBeenCalledTimes(2));
			await flush();
			expect(document.activeElement).toBe(other);

			// Does not restore focus when container is hidden during export.
			ctx.requestPdf.mockImplementationOnce(async () => {
				btn.blur();
				container.hidden = true;
				return { bytes: PDF.slice(), filename: 'clm-field-service-2026-09-all-groups.pdf' };
			});
			btn.focus();
			btn.click();
			await vi.waitFor(() => expect(ctx.requestPdf).toHaveBeenCalledTimes(3));
			await flush();
			expect(document.activeElement).toBe(document.body);
		}

		// With ctx.helpers.runWithBusyButtonFocus provided (delegates to it)
		{
			const busyCalls = [];
			const runWithBusyButtonFocus = vi.fn(async (button, task) => {
				busyCalls.push(button);
				button.disabled = true;
				try {
					return await task();
				} finally {
					button.disabled = false;
					button.focus();
				}
			});
			const { container } = await mount({
				helpers: { runWithBusyButtonFocus },
			});
			const btn = buttonNamed(container, 'Share PDF');
			btn.focus();
			btn.click();
			await vi.waitFor(() => expect(container.textContent).toContain('handed to the share sheet'));
			expect(runWithBusyButtonFocus).toHaveBeenCalledTimes(1);
			expect(busyCalls[0]).toBe(btn);
			expect(btn.disabled).toBe(false);
			expect(document.activeElement).toBe(btn);
		}
	});
});

describe('deliverPdf', () => {
	const file = () => new File([PDF], 'report.pdf', { type: 'application/pdf' });

	it('reports a refused share as needing a tap only when asked to, else downloads', async () => {
		const refused = Object.assign(new Error('gesture'), { name: 'NotAllowedError' });
		const env = (clicks) => ({
			navigator: { canShare: () => true, share: async () => { throw refused; } },
			document: { createElement: () => ({ click: () => clicks.push(1), remove() {}, set hidden(v) {} }), body: { appendChild() {} } },
			URL: { createObjectURL: () => 'blob:x', revokeObjectURL() {} },
		});
		const first = [];
		expect(await deliverPdf(file(), env(first), true)).toBe('needs-tap');
		expect(first).toHaveLength(0);
		const second = [];
		expect(await deliverPdf(file(), env(second), false)).toBe('downloaded');
		expect(second).toHaveLength(1);
	});

	it('downloads when the share API rejects the file type', async () => {
		const clicks = [];
		const env = {
			navigator: { canShare: () => false, share: async () => { throw new Error('must not be called'); } },
			document: { createElement: () => ({ click: () => clicks.push(1), remove() {} }), body: { appendChild() {} } },
			URL: { createObjectURL: () => 'blob:x', revokeObjectURL() {} },
		};
		expect(await deliverPdf(file(), env, true)).toBe('downloaded');
		expect(clicks).toHaveLength(1);
	});
});

describe('the Overview counts', () => {
	it('say "No assignments" for none, as the rest of the web app does', async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		await renderOpsSection('my-assignments', container, {
			scopes: ['assignments:self'],
			profile: {},
			request: vi.fn(async () => ({ overview: { counts: { today: 0, restOfWeek: 1, upcoming: 2 }, items: [] } })),
			helpers: {},
		});
		expect(container.textContent).toContain('No assignments today \u00b7 1 assignment rest of week \u00b7 2 assignments upcoming');
	});
});
