import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);
const adminCss = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin.css"),
	"utf8",
);

type FieldServiceReport = {
	id: string | null;
	participantId: string;
	groupId: number;
	participant: { firstName: string; lastName: string };
	month: number;
	year: number;
	ministry: boolean;
	bibleStudies: number;
	hours: number | null;
	pioneerAux: boolean;
	remarks: string | null;
	participantActive?: boolean;
	canRemind?: boolean;
	remindStatus?: "ready" | "reminded" | "no_app";
	auxiliaryApproved?: boolean;
	pioneerStatus?: string;
	updatedAt?: string | null;
};

type FieldServiceMutation = {
	participantId: string;
	groupId: number;
	ministry: boolean;
	bibleStudies: number;
	hours: number | null;
	pioneerAux: boolean;
	remarks: string;
	clear: boolean;
	expectedUpdatedAt?: string | null;
};

type FieldServicePutBody = {
	month: number;
	year: number;
	reports: FieldServiceMutation[];
};

type FieldServiceRemindBody = {
	month: number;
	year: number;
	participantIds: string[];
};

const response = (data: unknown): Response => ({
	ok: true,
	status: 200,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

function existingReport(index: number, overrides: Partial<FieldServiceReport> = {}): FieldServiceReport {
	return {
		id: `report-${index + 1}`,
		participantId: `participant-${index + 1}`,
		groupId: 1,
		participant: { firstName: "Publisher", lastName: String(index + 1) },
		month: 8,
		year: 2026,
		ministry: false,
		bibleStudies: 0,
		hours: null,
		pioneerAux: false,
		remarks: null,
		...overrides,
	};
}

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")]
		.find((button) => button.textContent?.trim() === name);
	if (!match) throw new Error(`Button not found: ${name}`);
	return match as HTMLButtonElement;
}

async function startFieldServiceView(
	reports: FieldServiceReport[],
	preferences: Record<string, unknown> = { siteDate: "2026-08-15" },
	options: {
		failPut?: string;
		failRemind?: string;
		/** The refusal WordPress gives; undefined lets the request through. */
		refuseRemind?: (body: FieldServiceRemindBody) => { status: number; code: string; message: string } | undefined;
		/** What the list holds when it is loaded again after a reminder. */
		changedByRemind?: () => FieldServiceReport[];
		/** The reminder's answer waits for this. */
		holdRemind?: Promise<void>;
		changedBeforePut?: () => FieldServiceReport[];
		remindResponse?: Record<string, unknown> | ((body: FieldServiceRemindBody) => Record<string, unknown>);
	} = {},
): Promise<{
	mount: HTMLElement;
	putBodies: FieldServicePutBody[];
	remindBodies: FieldServiceRemindBody[];
	monthsLoaded: string[];
}> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="field-service"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "field-service",
			locale: "en_ZA",
			caps: { clm_manage_field_service: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	const putBodies: FieldServicePutBody[] = [];
	const remindBodies: FieldServiceRemindBody[] = [];
	const monthsLoaded: string[] = [];
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init.method || "GET").toUpperCase();
		if (path === "ui-preferences" && method === "GET") return response(preferences);
		if (path === "groups" && method === "GET") {
			return response({ groups: [{ id: 1, label: "North", active: true }] });
		}
		if (path === "field-service" && method === "GET") {
			monthsLoaded.push(`${url.searchParams.get("year")}-${url.searchParams.get("month")}`);
			return response({ reports });
		}
		if (path === "field-service" && method === "PUT") {
			const body = JSON.parse(String(init.body || "{}")) as FieldServicePutBody;
			putBodies.push(body);
			if (options.changedBeforePut && putBodies.length === 1) {
				reports = options.changedBeforePut();
				const refusal = { code: "clm_report_changed", message: "A report changed.", data: { status: 409 } };
				return {
					ok: false,
					status: 409,
					headers: new Headers({ "content-type": "application/json" }),
					json: async () => refusal,
					text: async () => JSON.stringify(refusal),
				} as Response;
			}
			if (options.failPut) {
				return {
					ok: false,
					status: 500,
					headers: new Headers({ "content-type": "application/json" }),
					json: async () => ({ message: options.failPut }),
					text: async () => JSON.stringify({ message: options.failPut }),
				} as Response;
			}
			return response({
				saved: body.reports.filter((report) => !report.clear).length,
				cleared: body.reports.filter((report) => report.clear).length,
			});
		}
		if (path === "field-service/remind" && method === "POST") {
			const body = JSON.parse(String(init.body || "{}")) as FieldServiceRemindBody;
			remindBodies.push(body);
			if (options.failRemind) {
				return {
					ok: false,
					status: 500,
					headers: new Headers({ "content-type": "application/json" }),
					json: async () => ({ message: options.failRemind }),
					text: async () => JSON.stringify({ message: options.failRemind }),
				} as Response;
			}
			if (options.holdRemind) await options.holdRemind;
			const refusal = options.refuseRemind?.(body);
			if (refusal) {
				const payload = { code: refusal.code, message: refusal.message, data: { status: refusal.status } };
				return {
					ok: false,
					status: refusal.status,
					headers: new Headers({ "content-type": "application/json" }),
					json: async () => payload,
					text: async () => JSON.stringify(payload),
				} as Response;
			}
			if (options.changedByRemind) reports = options.changedByRemind();
			const payload = typeof options.remindResponse === "function"
				? options.remindResponse(body)
				: (options.remindResponse ?? { sent: body.participantIds.length, skipped: 0, rateLimited: 0, results: [] });
			return response(payload);
		}
		throw new Error(`Unexpected request: ${method} ${url.href}`);
	}));

	window.eval(adminScript);
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
	await vi.waitFor(() => {
		expect(mount.querySelectorAll('input[name$="_participantId"]')).toHaveLength(reports.length);
	});
	return { mount, putBodies, remindBodies, monthsLoaded };
}

function setInputValue(input: HTMLInputElement, value: string): void {
	input.value = value;
	input.dispatchEvent(new Event("input", { bubbles: true }));
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("field-service changed-row saves", () => {
	it("omits unchanged existing reports, including an existing empty report", async () => {
		const { mount, putBodies } = await startFieldServiceView([
			existingReport(0, {
				ministry: true,
				bibleStudies: 2,
				hours: 3.5,
				pioneerAux: true,
				remarks: "Return visit",
			}),
			existingReport(1),
		]);

		buttonNamed("Save reports", mount).click();

		expect(putBodies).toHaveLength(0);
		expect(mount.textContent).toContain("No entered or existing reports need saving.");
	});

	it("submits one changed row from a list larger than the 250-row mutation bound", async () => {
		const reports = Array.from({ length: 251 }, (_, index) => existingReport(index));
		const { mount, putBodies } = await startFieldServiceView(reports);
		const studies = mount.querySelector<HTMLInputElement>('input[name="r250_bibleStudies"]') as HTMLInputElement;
		setInputValue(studies, "1");

		const save = buttonNamed("Save reports", mount);
		save.click();

		await vi.waitFor(() => {
			expect(putBodies).toHaveLength(1);
			expect(buttonNamed("Save reports", mount)).not.toBe(save);
		});
		expect(putBodies[0]).toEqual({
			month: 8,
			year: 2026,
			reports: [{
				participantId: "participant-251",
				groupId: 1,
				ministry: false,
				bibleStudies: 1,
				hours: null,
				pioneerAux: false,
				remarks: "",
				clear: false,
			}],
		});
	}, 15_000);

	it("retains an explicit clear when an existing non-empty report becomes empty", async () => {
		const { mount, putBodies } = await startFieldServiceView([
			existingReport(0, {
				ministry: true,
				bibleStudies: 2,
				hours: 3.5,
				pioneerAux: true,
				remarks: "Return visit",
			}),
		]);
		const ministry = mount.querySelector<HTMLInputElement>('input[name="r0_ministry"]') as HTMLInputElement;
		const pioneerAux = mount.querySelector<HTMLInputElement>('input[name="r0_pioneerAux"]') as HTMLInputElement;
		ministry.checked = false;
		ministry.dispatchEvent(new Event("change", { bubbles: true }));
		pioneerAux.checked = false;
		pioneerAux.dispatchEvent(new Event("change", { bubbles: true }));
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r0_bibleStudies"]') as HTMLInputElement, "0");
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r0_hours"]') as HTMLInputElement, "");
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r0_remarks"]') as HTMLInputElement, "");

		const save = buttonNamed("Save reports", mount);
		save.click();

		await vi.waitFor(() => {
			expect(putBodies).toHaveLength(1);
			expect(buttonNamed("Save reports", mount)).not.toBe(save);
		});
		expect(putBodies[0].reports).toEqual([{
			participantId: "participant-1",
			groupId: 1,
			ministry: false,
			bibleStudies: 0,
			hours: null,
			pioneerAux: false,
			remarks: "",
			clear: true,
		}]);
	});
});

describe("a report sent or changed while the page was open", () => {
	it("is shown instead of replaced, and what was typed for the others stays", async () => {
		const ruth = existingReport(0, { id: null, updatedAt: null, pioneerStatus: "regular" });
		const sipho = existingReport(1, { ministry: true, updatedAt: "2026-09-02 08:00:00" });
		const sentByRuth = { ...ruth, id: "report-1", ministry: true, bibleStudies: 3, hours: 31, remarks: "Two weeks away", updatedAt: "2026-09-02 09:30:00" };
		const { mount, putBodies } = await startFieldServiceView([ruth, sipho], undefined, { changedBeforePut: () => [sentByRuth, sipho] });
		const box = (name: string) => mount.querySelector<HTMLInputElement>(`input[name="${name}"]`) as HTMLInputElement;
		box("r0_ministry").checked = true;
		box("r0_ministry").dispatchEvent(new Event("change", { bubbles: true }));
		setInputValue(box("r1_bibleStudies"), "2");
		setInputValue(box("r1_remarks"), "New study");
		buttonNamed("Save reports", mount).click();

		await vi.waitFor(() => expect(mount.textContent).toContain("Nothing was saved."));
		expect(putBodies[0].reports.map((report) => [report.participantId, report.expectedUpdatedAt])).toEqual([
			["participant-1", null],
			["participant-2", "2026-09-02 08:00:00"],
		]);
		expect(mount.textContent).toContain("Meanwhile a report was sent or changed for Publisher 1, and it is shown now. What you typed for the others is still here");
		expect([box("r0_bibleStudies").value, box("r0_hours").value, box("r0_remarks").value]).toEqual(["3", "31", "Two weeks away"]);
		expect([box("r1_bibleStudies").value, box("r1_remarks").value]).toEqual(["2", "New study"]);
		expect(mount.textContent).toContain("1 unsaved change");

		const save = buttonNamed("Save reports", mount);
		save.click();
		await vi.waitFor(() => {
			expect(putBodies).toHaveLength(2);
			expect(buttonNamed("Save reports", mount)).not.toBe(save);
		});
		expect(putBodies[1].reports.map((report) => report.participantId)).toEqual(["participant-2"]);
	});
});

describe("field-service report table columns", () => {
	it("has no Actions column, keeps no empty cells, and still sends each publisher's id", async () => {
		const { mount, putBodies } = await startFieldServiceView([
			existingReport(0),
			existingReport(1, { id: null }),
			existingReport(2, { ministry: true }),
		]);
		const reportTable = mount.querySelector("form table.clm-table") as HTMLTableElement;
		const headers = [...reportTable.querySelectorAll<HTMLTableCellElement>("thead th")];
		expect(headers.map((th) => th.textContent)).toEqual(["Publisher", "Ministry", "Studies", "Hours", "Credit hours", "Pioneer / Aux", "Remarks"]);
		expect(headers[5].querySelector("[title]")).toBeNull();
		const hintButton = headers[5].querySelector<HTMLButtonElement>("button.clm-field-service-col-hint-toggle");
		expect(hintButton).not.toBeNull();
		expect(hintButton?.type).toBe("button");
		expect(hintButton?.getAttribute("aria-label")).toBe("Explain column");
		expect(hintButton?.getAttribute("aria-expanded")).toBe("false");
		const hintId = hintButton?.getAttribute("aria-controls") || "";
		expect(hintId).not.toBe("");
		const hintPopover = document.getElementById(hintId);
		expect(hintPopover).not.toBeNull();
		expect(hintPopover?.hidden).toBe(true);
		expect(hintPopover?.textContent).toBe("Regular or auxiliary pioneer");
		expect(hintButton?.getAttribute("aria-describedby")).toBe(hintId);

		hintButton?.focus();
		hintButton?.click();
		expect(putBodies).toHaveLength(0);
		expect(hintButton?.getAttribute("aria-expanded")).toBe("true");
		expect(hintPopover?.hidden).toBe(false);

		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
		expect(hintButton?.getAttribute("aria-expanded")).toBe("false");
		expect(hintPopover?.hidden).toBe(true);
		expect(document.activeElement).toBe(hintButton);

		// Escape in a box closes the hint and leaves the person in that box.
		hintButton?.click();
		const hoursBox = reportTable.querySelector<HTMLInputElement>('tbody input[type="number"]');
		hoursBox?.focus();
		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
		expect(hintPopover?.hidden).toBe(true);
		expect(hoursBox).not.toBeNull();
		expect(document.activeElement).toBe(hoursBox);

		hintButton?.click();
		expect(hintButton?.getAttribute("aria-expanded")).toBe("true");
		expect(hintPopover?.hidden).toBe(false);
		headers[0].click();
		expect(hintButton?.getAttribute("aria-expanded")).toBe("false");
		expect(hintPopover?.hidden).toBe(true);

		expect(reportTable.querySelector("thead .screen-reader-text")).toBeNull();

		const rows = [...reportTable.querySelectorAll("tbody tr")] as HTMLTableRowElement[];
		expect(rows).toHaveLength(3);
		rows.forEach((row, index) => {
			const cells = [...row.cells];
			expect(cells).toHaveLength(headers.length);
			// A screen reader finds something in every cell it reads out under a header.
			for (const cell of cells) {
				const shown = cell.textContent?.trim() || cell.querySelector('input:not([type="hidden"]), select, textarea, button');
				expect(shown).toBeTruthy();
			}
			// The publisher's id sits in the Remarks cell, after the remarks box.
			const remarksCell = cells[cells.length - 1];
			expect([...remarksCell.querySelectorAll("input")].map((item) => [item.name, item.type])).toEqual([
				[`r${index}_remarks`, "text"],
				[`r${index}_participantId`, "hidden"],
			]);
			expect((remarksCell.querySelector(`input[name="r${index}_participantId"]`) as HTMLInputElement).value)
				.toBe(`participant-${index + 1}`);
		});

		for (let index = 0; index < rows.length; index += 1) {
			setInputValue(mount.querySelector<HTMLInputElement>(`input[name="r${index}_bibleStudies"]`) as HTMLInputElement, "2");
		}
		const save = buttonNamed("Save reports", mount);
		save.click();
		await vi.waitFor(() => {
			expect(putBodies).toHaveLength(1);
			expect(buttonNamed("Save reports", mount)).not.toBe(save);
		});
		expect(putBodies[0].reports.map((report) => [report.participantId, report.bibleStudies])).toEqual([
			["participant-1", 2],
			["participant-2", 2],
			["participant-3", 2],
		]);
	});
});

describe("field-service opening month", () => {
	it("opens on the latest month whose reports are due and still reaches this month", async () => {
		// 17 November: November is still running, so WordPress names October.
		const { mount, putBodies, monthsLoaded } = await startFieldServiceView(
			[existingReport(0, { month: 10, year: 2026 })],
			{ siteDate: "2026-11-17", latestDueReportMonth: "2026-10" },
		);

		expect(monthsLoaded).toEqual(["2026-10"]);
		const month = mount.querySelector<HTMLSelectElement>('select[name="month"]') as HTMLSelectElement;
		const year = mount.querySelector<HTMLInputElement>('input[name="year"]') as HTMLInputElement;
		expect(month.value).toBe("10");
		expect(year.value).toBe("2026");

		// Reports entered now are October's.
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r0_bibleStudies"]') as HTMLInputElement, "2");
		const save = buttonNamed("Save reports", mount);
		save.click();
		await vi.waitFor(() => {
			expect(putBodies).toHaveLength(1);
			expect(buttonNamed("Save reports", mount)).not.toBe(save);
		});
		expect([putBodies[0].month, putBodies[0].year]).toEqual([10, 2026]);

		// The month picker still offers November.
		const reloaded = mount.querySelector<HTMLSelectElement>('select[name="month"]') as HTMLSelectElement;
		reloaded.value = "11";
		reloaded.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(monthsLoaded[monthsLoaded.length - 1]).toBe("2026-11"));
	});

	it("crosses the year with WordPress's month, not the browser's", async () => {
		const { mount, monthsLoaded } = await startFieldServiceView(
			[existingReport(0, { month: 12, year: 2030 })],
			{ siteDate: "2031-01-01", latestDueReportMonth: "2030-12" },
		);

		expect(monthsLoaded).toEqual(["2030-12"]);
		expect((mount.querySelector('select[name="month"]') as HTMLSelectElement).value).toBe("12");
		expect((mount.querySelector('input[name="year"]') as HTMLInputElement).value).toBe("2030");
	});

	it.each([undefined, "", "2026-13", "1999-12", "October"])(
		"opens on this month, as before, when WordPress names no valid month (%s)",
		async (latestDueReportMonth) => {
			const { monthsLoaded } = await startFieldServiceView(
				[existingReport(0)],
				{ siteDate: "2026-08-15", latestDueReportMonth },
			);
			expect(monthsLoaded).toEqual(["2026-8"]);
		},
	);
});

describe("field-service remarks with line breaks", () => {
	it("leaves a remark written over several lines alone unless that report is changed", async () => {
		const { mount, putBodies } = await startFieldServiceView([
			existingReport(0, { ministry: true, remarks: "Line one\nLine two" }),
			existingReport(1),
		]);
		// Browsers (and jsdom) drop the line break from a one-line box.
		const remarks = mount.querySelector<HTMLInputElement>('input[name="r0_remarks"]') as HTMLInputElement;
		expect(remarks.value).toBe("Line oneLine two");

		// Saving another report does not send this one, so it is not taken over from the publisher.
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r1_bibleStudies"]') as HTMLInputElement, "1");
		const save = buttonNamed("Save reports", mount);
		save.click();
		await vi.waitFor(() => {
			expect(putBodies).toHaveLength(1);
			expect(buttonNamed("Save reports", mount)).not.toBe(save);
		});
		expect(putBodies[0].reports.map((report) => report.participantId)).toEqual(["participant-2"]);

		// Changing something else in that report keeps the line break in what is saved.
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r0_bibleStudies"]') as HTMLInputElement, "3");
		const again = buttonNamed("Save reports", mount);
		again.click();
		await vi.waitFor(() => expect(putBodies).toHaveLength(2));
		expect(putBodies[1].reports).toEqual([expect.objectContaining({
			participantId: "participant-1",
			bibleStudies: 3,
			remarks: "Line one\nLine two",
		})]);
	});

	it("marks inactive publishers with an Inactive badge in the publisher list", async () => {
		const { mount } = await startFieldServiceView([
			existingReport(0, { id: null, participantActive: true }),
			existingReport(1, { id: null, participantActive: false }),
		]);

		const badges = Array.from(mount.querySelectorAll(".clm-badge")).map((el) => el.textContent);
		expect(badges).toEqual(["Inactive"]);
		const rows = Array.from(mount.querySelectorAll("tbody tr"));
		expect(rows).toHaveLength(2);
		expect(rows[0].textContent).not.toContain("Inactive");
		expect(rows[1].textContent).toContain("Inactive");
	});
});

describe("field-service sticky save bar, live dirty counter, and progress filters", () => {
	it("renders Save reports inside the sticky save bar, updates live dirty counts, and clears reportDirty on revert", async () => {
		const { mount, monthsLoaded } = await startFieldServiceView([
			existingReport(0, { id: null, participant: { firstName: "Hannah", lastName: "Brooks" } }),
			existingReport(1, { id: null, participant: { firstName: "Daniel", lastName: "Carter" } }),
		]);

		const toolbar = mount.querySelector(".clm-toolbar") as HTMLElement;
		expect([...toolbar.querySelectorAll("button")].map((btn) => btn.textContent?.trim())).not.toContain("Save reports");

		const stickyBar = mount.querySelector("form.clm-field-service-form .clm-settings-save-bar") as HTMLElement;
		expect(stickyBar).not.toBeNull();
		expect(buttonNamed("Save reports", stickyBar)).toBeTruthy();

		const statusText = stickyBar.querySelector(".clm-settings-save-status") as HTMLElement;
		expect(statusText.textContent).toBe("All changes saved");
		expect(statusText.classList.contains("is-dirty")).toBe(false);

		const row0Studies = mount.querySelector<HTMLInputElement>('input[name="r0_bibleStudies"]') as HTMLInputElement;
		const row1Remarks = mount.querySelector<HTMLInputElement>('input[name="r1_remarks"]') as HTMLInputElement;
		setInputValue(row0Studies, "2");
		expect(statusText.textContent).toBe("1 unsaved change");
		expect(statusText.classList.contains("is-dirty")).toBe(true);

		setInputValue(row1Remarks, "Late report");
		expect(statusText.textContent).toBe("2 unsaved changes");

		// Revert both rows back to their loaded values.
		setInputValue(row0Studies, "0");
		setInputValue(row1Remarks, "");
		expect(statusText.textContent).toBe("All changes saved");
		expect(statusText.classList.contains("is-dirty")).toBe(false);

		// Because reportDirty is cleared, changing month does not trigger a discard confirmation dialog.
		const monthSelect = mount.querySelector<HTMLSelectElement>('select[name="month"]') as HTMLSelectElement;
		monthSelect.value = "9";
		monthSelect.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(monthsLoaded[monthsLoaded.length - 1]).toBe("2026-9"));
		expect(document.querySelector(".clm-dialog-confirm")).toBeNull();
	});

	it("does not count an unedited auxiliary-pioneer default tick as reported or unsaved", async () => {
		const { mount } = await startFieldServiceView([
			existingReport(0, {
				id: null,
				participant: { firstName: "Grace", lastName: "Patel" },
				auxiliaryApproved: true,
				pioneerStatus: "none",
			}),
			existingReport(1, {
				id: "report-2",
				participant: { firstName: "Hannah", lastName: "Brooks" },
				ministry: true,
			}),
		]);

		const stickyStatus = mount.querySelector(".clm-settings-save-bar .clm-settings-save-status") as HTMLElement;
		const progressText = mount.querySelector(".clm-field-service-progress-text") as HTMLElement;
		expect(stickyStatus.textContent).toBe("All changes saved");
		expect(progressText.textContent).toBe("1 of 2 reported");

		const auxCheckbox = mount.querySelector<HTMLInputElement>('input[name="r0_pioneerAux"]') as HTMLInputElement;
		expect(auxCheckbox.checked).toBe(true);

		// Entering hours makes it both reported and an unsaved change.
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r0_hours"]') as HTMLInputElement, "30");
		expect(stickyStatus.textContent).toBe("1 unsaved change");
		expect(progressText.textContent).toBe("2 of 2 reported");

		// Clearing hours reverts back to the unedited approved auxiliary default.
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r0_hours"]') as HTMLInputElement, "");
		expect(stickyStatus.textContent).toBe("All changes saved");
		expect(progressText.textContent).toBe("1 of 2 reported");
	});

	it("shows save errors inside the sticky save bar with alert semantics, moves focus, and keeps retry available", async () => {
		const { mount } = await startFieldServiceView(
			[existingReport(0, { id: null, participant: { firstName: "Daniel", lastName: "Carter" } })],
			{ siteDate: "2026-08-15" },
			{ failPut: "Database unavailable." },
		);

		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r0_bibleStudies"]') as HTMLInputElement, "1");
		const stickyBar = mount.querySelector(".clm-settings-save-bar") as HTMLElement;
		const saveBtn = buttonNamed("Save reports", stickyBar);
		saveBtn.click();

		await vi.waitFor(() => {
			const feedback = stickyBar.querySelector(".clm-field-service-save-feedback") as HTMLElement;
			expect(feedback.hidden).toBe(false);
			expect(feedback.getAttribute("role")).toBe("alert");
			expect(feedback.getAttribute("aria-live")).toBe("polite");
			expect(feedback.textContent).toBe("Database unavailable.");
		});

		const feedback = stickyBar.querySelector(".clm-field-service-save-feedback") as HTMLElement;
		expect(document.activeElement).toBe(feedback);
		expect(saveBtn.disabled).toBe(false);
		expect(saveBtn.hidden).toBe(false);
	});

	it("filters by Not yet reported and publisher name using hidden rows without losing hidden edits on save", async () => {
		const { mount, putBodies } = await startFieldServiceView([
			existingReport(0, { id: "report-1", participant: { firstName: "Hannah", lastName: "Brooks" }, ministry: true }),
			existingReport(1, { id: null, participant: { firstName: "Miriam", lastName: "Chen" } }),
			existingReport(2, { id: null, participant: { firstName: "Nathan", lastName: "Alvarez" } }),
		]);

		const progressText = mount.querySelector(".clm-field-service-progress-text") as HTMLElement;
		expect(progressText.textContent).toBe("1 of 3 reported");

		// Edit Hannah (already reported) before enabling Not yet reported.
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r0_remarks"]') as HTMLInputElement, "Updated remark");

		const toggle = buttonNamed("Not yet reported", mount);
		expect(toggle.getAttribute("aria-pressed")).toBe("false");
		toggle.click();
		expect(toggle.getAttribute("aria-pressed")).toBe("true");

		const rows = [...mount.querySelectorAll<HTMLTableRowElement>("form tbody tr")];
		expect(rows).toHaveLength(3);
		expect(rows[0].hidden).toBe(true);
		expect(rows[1].hidden).toBe(false);
		expect(rows[2].hidden).toBe(false);

		// Combine case-insensitive publisher search with Not yet reported.
		const search = mount.querySelector<HTMLInputElement>('input[placeholder="Filter by publisher"]') as HTMLInputElement;
		setInputValue(search, "alvar");
		expect(rows[0].hidden).toBe(true);
		expect(rows[1].hidden).toBe(true);
		expect(rows[2].hidden).toBe(false);

		// Edit visible row (Nathan) and save — both Hannah's hidden edit and Nathan's visible edit must submit.
		const nathanMinistry = mount.querySelector<HTMLInputElement>('input[name="r2_ministry"]') as HTMLInputElement;
		nathanMinistry.checked = true;
		nathanMinistry.dispatchEvent(new Event("change", { bubbles: true }));
		expect(progressText.textContent).toBe("2 of 3 reported");

		buttonNamed("Save reports", mount).click();
		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].reports.map((item) => item.participantId)).toEqual(["participant-1", "participant-3"]);
		expect(putBodies[0].reports[0].remarks).toBe("Updated remark");
		expect(putBodies[0].reports[1].ministry).toBe(true);
	});

	it("clears the filters when a hidden row holds a number the browser refuses, so saving is never blocked silently", async () => {
		const { mount, putBodies } = await startFieldServiceView([
			existingReport(0, { id: "report-1", participant: { firstName: "Hannah", lastName: "Brooks" }, ministry: true }),
			existingReport(1, { id: null, participant: { firstName: "Miriam", lastName: "Chen" }, pioneerStatus: "regular" }),
			existingReport(2, { id: null, participant: { firstName: "Nathan", lastName: "Alvarez" }, pioneerStatus: "regular" }),
		]);
		const rows = [...mount.querySelectorAll<HTMLTableRowElement>("form tbody tr")];
		const search = mount.querySelector<HTMLInputElement>('input[placeholder="Filter by publisher"]') as HTMLInputElement;
		const toggle = buttonNamed("Not yet reported", mount);
		const emptyNotice = mount.querySelector(".clm-field-service-filter-empty") as HTMLElement;
		const miriamHours = mount.querySelector<HTMLInputElement>('input[name="r1_hours"]') as HTMLInputElement;
		const miriamStudies = mount.querySelector<HTMLInputElement>('input[name="r1_bibleStudies"]') as HTMLInputElement;
		// The browser points at the first of these that is on screen once every "invalid" event has run.
		const refused: string[] = [];
		mount.querySelector("form")?.addEventListener("invalid", (event) => refused.push((event.target as HTMLInputElement).name), true);

		// Two numbers over their limits for Miriam, then on to Nathan with both filters in use.
		toggle.click();
		setInputValue(search, "chen");
		setInputValue(miriamStudies, "1000");
		setInputValue(miriamHours, "1200");
		setInputValue(search, "alvarez");
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r2_hours"]') as HTMLInputElement, "30");
		expect(rows.map((row) => row.hidden)).toEqual([true, true, false]);

		buttonNamed("Save reports", mount).click();
		expect(putBodies).toHaveLength(0);
		expect(refused).toEqual(["r1_bibleStudies", "r1_hours"]);
		expect(rows.map((row) => row.hidden)).toEqual([false, false, false]);
		expect(search.value).toBe("");
		expect(toggle.getAttribute("aria-pressed")).toBe("false");
		expect(emptyNotice.hidden).toBe(true);
		// Nothing typed is lost, and the button filters afresh: Miriam and Nathan now count as reported.
		expect(miriamHours.value).toBe("1200");
		toggle.click();
		expect(toggle.getAttribute("aria-pressed")).toBe("true");
		expect(rows.map((row) => row.hidden)).toEqual([true, true, true]);
		expect(emptyNotice.hidden).toBe(false);

		// Too many decimals are refused the same way, also when the filters leave no row at all.
		setInputValue(miriamStudies, "1");
		setInputValue(miriamHours, "2.555");
		buttonNamed("Save reports", mount).click();
		expect(putBodies).toHaveLength(0);
		expect(rows.map((row) => row.hidden)).toEqual([false, false, false]);
		expect(emptyNotice.hidden).toBe(true);

		setInputValue(miriamHours, "2.55");
		buttonNamed("Save reports", mount).click();
		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].reports.map((item) => [item.participantId, item.hours])).toEqual([
			["participant-2", 2.55],
			["participant-3", 30],
		]);
	});

	it("leaves the filters alone when the number the browser refuses is in a row on screen", async () => {
		const { mount, putBodies } = await startFieldServiceView([
			existingReport(0, { id: null, participant: { firstName: "Miriam", lastName: "Chen" }, pioneerStatus: "regular" }),
			existingReport(1, { id: null, participant: { firstName: "Nathan", lastName: "Alvarez" }, pioneerStatus: "regular" }),
		]);
		const rows = [...mount.querySelectorAll<HTMLTableRowElement>("form tbody tr")];
		const search = mount.querySelector<HTMLInputElement>('input[placeholder="Filter by publisher"]') as HTMLInputElement;
		const toggle = buttonNamed("Not yet reported", mount);
		toggle.click();
		setInputValue(search, "alvarez");
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r1_hours"]') as HTMLInputElement, "1200");

		buttonNamed("Save reports", mount).click();
		expect(putBodies).toHaveLength(0);
		expect(rows.map((row) => row.hidden)).toEqual([true, false]);
		expect(search.value).toBe("alvarez");
		expect(toggle.getAttribute("aria-pressed")).toBe("true");
	});

	it("applies scroll-margin-bottom: 90px to focusable controls inside the Field Service form", () => {
		expect(adminCss).toMatch(/\.clm-field-service-form\s+:is\([^)]+\)\s*\{\s*scroll-margin-bottom:\s*90px;/);
	});

	it("shows server-authoritative Remind, Reminded, and No app states and transitions on POST field-service/remind", async () => {
		const { mount, remindBodies } = await startFieldServiceView([
			existingReport(0, { id: "r-1", participantId: "p-reported", participant: { firstName: "Thandi", lastName: "Dlamini" }, ministry: true }),
			existingReport(1, { id: null, participantId: "p-missing", participant: { firstName: "Sipho", lastName: "Zulu" }, canRemind: true, remindStatus: "ready" }),
			existingReport(2, { id: null, participantId: "p-cooled", participant: { firstName: "Samuel", lastName: "Okafor" }, remindStatus: "reminded" }),
			existingReport(3, { id: null, participantId: "p-offline", participant: { firstName: "Martha", lastName: "Lindqvist" }, remindStatus: "no_app" }),
			existingReport(4, { id: null, participantId: "p-other-month", participant: { firstName: "Naledi", lastName: "Khoza" } }),
			existingReport(5, { id: null, participantId: "p-inactive", participant: { firstName: "Old", lastName: "Member" }, participantActive: false }),
		]);

		expect(mount.querySelector('[data-clm-remind="p-reported"]')).toBeNull();
		expect(mount.querySelector('[data-clm-remind="p-inactive"]')).toBeNull();
		expect(mount.querySelector('[data-clm-remind="p-other-month"]')).toBeNull();
		expect(mount.querySelector('[data-clm-remind="p-cooled"]')).toBeNull();
		expect(mount.querySelector('[data-clm-reminded="p-cooled"]')?.textContent?.trim()).toBe("Reminded");
		expect(mount.querySelector('[data-clm-remind="p-offline"]')).toBeNull();
		expect(mount.querySelector('[data-clm-remind-participant="p-offline"][data-clm-remind-status="no_app"]')?.textContent?.trim()).toBe("No app");

		const remindBtn = mount.querySelector<HTMLButtonElement>('[data-clm-remind="p-missing"]');
		expect(remindBtn).not.toBeNull();
		expect(remindBtn?.textContent?.trim()).toBe("Remind");
		expect(remindBtn?.disabled).toBe(false);

		remindBtn?.click();
		await vi.waitFor(() => expect(remindBodies).toHaveLength(1));
		expect(remindBodies[0]).toEqual({ month: 8, year: 2026, participantIds: ["p-missing"] });
		await vi.waitFor(() => expect(mount.querySelector('[data-clm-reminded="p-missing"]')?.textContent?.trim()).toBe("Reminded"));
		expect(mount.querySelector('[data-clm-remind="p-missing"]')).toBeNull();
		expect(mount.querySelector('[data-clm-reminded="p-missing"]')?.getAttribute("aria-label")).toBe("Reminded: Sipho Zulu");
		expect(mount.querySelector(".clm-field-service-save-feedback")?.textContent).toContain("Reminder sent to Sipho Zulu.");
	});

	it("retires Remind to passive No app when a publisher disconnects before remind is clicked", async () => {
		const { mount } = await startFieldServiceView(
			[existingReport(0, { id: null, participantId: "p-missing", participant: { firstName: "Sipho", lastName: "Zulu" }, canRemind: true, remindStatus: "ready" })],
			undefined,
			{ remindResponse: { sent: 0, skipped: 1, rateLimited: 0, results: [{ participantId: "p-missing", status: "no_app" }] } },
		);
		const remindBtn = mount.querySelector<HTMLButtonElement>('[data-clm-remind="p-missing"]');
		remindBtn?.click();
		await vi.waitFor(() => expect(mount.querySelector(".clm-field-service-save-feedback")?.textContent).toBe("Sipho Zulu does not use the app, so no reminder was sent."));
		expect(mount.querySelector('[data-clm-remind="p-missing"]')).toBeNull();
		expect(mount.querySelector('[data-clm-remind-participant="p-missing"][data-clm-remind-status="no_app"]')?.textContent?.trim()).toBe("No app");
	});

	it("retires Remind to Report received on already_reported, preserving unsaved edits with a Refresh list notice when dirty", async () => {
		const { mount } = await startFieldServiceView(
			[
				existingReport(0, { id: null, participantId: "p-david", participant: { firstName: "David", lastName: "Chen" }, canRemind: true, remindStatus: "ready" }),
				existingReport(1, { id: null, participantId: "p-elena", participant: { firstName: "Elena", lastName: "Morales" }, canRemind: true, remindStatus: "ready" }),
			],
			undefined,
			{ remindResponse: { sent: 0, skipped: 1, rateLimited: 0, results: [{ participantId: "p-david", status: "already_reported" }] } },
		);
		// Make an unsaved edit on Elena's row.
		const elenaMinistry = mount.querySelector<HTMLInputElement>('input[name="r1_ministry"]');
		expect(elenaMinistry).not.toBeNull();
		if (elenaMinistry) {
			elenaMinistry.checked = true;
			elenaMinistry.dispatchEvent(new Event("change", { bubbles: true }));
		}

		const remindBtn = mount.querySelector<HTMLButtonElement>('[data-clm-remind="p-david"]');
		remindBtn?.click();
		await vi.waitFor(() => expect(mount.querySelector('[data-clm-remind-participant="p-david"][data-clm-remind-status="already_reported"]')?.textContent?.trim()).toBe("Report received"));
		expect(mount.querySelector('[data-clm-remind="p-david"]')).toBeNull();
		// Unsaved edit on Elena's row is preserved.
		expect(mount.querySelector<HTMLInputElement>('input[name="r1_ministry"]')?.checked).toBe(true);
		const notice = mount.querySelector<HTMLElement>(".clm-field-service-refresh-notice");
		expect(notice?.hidden).toBe(false);
		expect(notice?.textContent).toContain("David Chen's report is already in. Your unsaved edits on other rows are kept.");
		expect(notice?.querySelector(".clm-field-service-refresh-notice-action")?.textContent?.trim()).toBe("Refresh list");
	});

	it("keeps the keyboard focus where the Remind button was, whatever comes of the reminder", async () => {
		const row = (participantId: string) => existingReport(0, { id: null, participantId, participant: { firstName: "Sipho", lastName: "Zulu" }, canRemind: true });
		const press = (mount: HTMLElement, participantId: string) => {
			const button = mount.querySelector<HTMLButtonElement>(`[data-clm-remind="${participantId}"]`) as HTMLButtonElement;
			button.focus();
			button.click();
			// A browser drops the focus of a button that is disabled while the reminder is sent.
			button.blur();
			return button;
		};
		const feedback = (mount: HTMLElement) => mount.querySelector<HTMLElement>(".clm-field-service-save-feedback") as HTMLElement;

		// 1. Sent, and 2. already reminded today: the "Reminded" label that takes the button's place has the focus.
		for (const [participantId, options] of [
			["p-success", {}],
			["p-rate", { remindResponse: { sent: 0, skipped: 0, rateLimited: 1, results: [] } }],
		] as const) {
			const { mount } = await startFieldServiceView([row(participantId)], undefined, options);
			press(mount, participantId);
			await vi.waitFor(() => expect(mount.querySelector(`[data-clm-reminded="${participantId}"]`)?.textContent?.trim()).toBe("Reminded"));
			await vi.waitFor(() => expect(document.activeElement).toBe(mount.querySelector(`[data-clm-reminded="${participantId}"]`)));
			expect(mount.querySelector(`[data-clm-remind="${participantId}"]`)).toBeNull();
		}

		// 3. No app: the label that says so has the focus.
		{
			const { mount } = await startFieldServiceView([row("p-noop")], undefined, { remindResponse: { sent: 0, skipped: 1, rateLimited: 0, results: [{ participantId: "p-noop", status: "no_app" }] } });
			press(mount, "p-noop");
			await vi.waitFor(() => expect(feedback(mount)?.textContent).toContain("does not use the app"));
			await vi.waitFor(() => expect(document.activeElement).toBe(mount.querySelector('[data-clm-remind-status="no_app"]')));
		}

		// 4. Error: Remind is re-enabled and the error has the focus.
		{
			const { mount } = await startFieldServiceView([row("p-err")], undefined, { failRemind: "Could not reach reminder service." });
			const button = press(mount, "p-err");
			await vi.waitFor(() => expect(feedback(mount)?.textContent).toBe("Could not reach reminder service."));
			expect(button.disabled).toBe(false);
			expect(feedback(mount).getAttribute("role")).toBe("alert");
			expect(document.activeElement).toBe(feedback(mount));
		}

		// 5. Nothing takes the button's place: the row's first control has the focus, or the message when there is none.
		for (const usable of [true, false]) {
			const { mount } = await startFieldServiceView([row("p-self")], undefined, { remindResponse: { sent: 0, skipped: 1, rateLimited: 0, results: [{ participantId: "p-self", status: "self" }] } });
			const ministry = mount.querySelector<HTMLInputElement>('input[name="r0_ministry"]') as HTMLInputElement;
			if (!usable) for (const control of (ministry.closest("tr") as HTMLTableRowElement).querySelectorAll<HTMLInputElement>("input")) control.disabled = true;
			press(mount, "p-self");
			await vi.waitFor(() => expect(mount.querySelector('[data-clm-remind="p-self"]')).toBeNull());
			await vi.waitFor(() => expect(document.activeElement).toBe(usable ? ministry : feedback(mount)));
		}
	});

	it("sends bulk reminders for visible ready rows after confirmation, handles mixed results, and preserves unsaved edits", async () => {
		const { mount, remindBodies } = await startFieldServiceView(
			[
				existingReport(0, { id: null, participantId: "p-1", participant: { firstName: "Sipho", lastName: "Zulu" }, canRemind: true, remindStatus: "ready" }),
				existingReport(1, { id: null, participantId: "p-2", participant: { firstName: "Naledi", lastName: "Khoza" }, canRemind: true, remindStatus: "ready" }),
				existingReport(2, { id: null, participantId: "p-3", participant: { firstName: "David", lastName: "Chen" }, canRemind: true, remindStatus: "ready" }),
				existingReport(3, { id: null, participantId: "p-4", participant: { firstName: "Elena", lastName: "Morales" }, canRemind: true, remindStatus: "ready" }),
				existingReport(4, { id: null, participantId: "p-cooled", participant: { firstName: "Samuel", lastName: "Okafor" }, remindStatus: "reminded" }),
				existingReport(5, { id: null, participantId: "p-offline", participant: { firstName: "Martha", lastName: "Lindqvist" }, remindStatus: "no_app" }),
			],
			undefined,
			{
				remindResponse: {
					sent: 1,
					skipped: 2,
					rateLimited: 1,
					results: [
						{ participantId: "p-1", status: "sent" },
						{ participantId: "p-2", status: "rate_limited" },
						{ participantId: "p-3", status: "already_reported" },
						{ participantId: "p-4", status: "no_app" },
					],
				},
			},
		);

		const bulkBtn = mount.querySelector<HTMLButtonElement>("[data-clm-bulk-remind]");
		const copyBtn = mount.querySelector<HTMLButtonElement>("[data-clm-copy-no-app]");
		expect(bulkBtn?.hidden).toBe(false);
		expect(bulkBtn?.textContent?.trim()).toBe("Remind all missing (4)");
		expect(copyBtn?.hidden).toBe(false);
		expect(copyBtn?.textContent?.trim()).toBe("Copy no-app list (1)");

		// Make an unsaved edit on Martha's row before bulk reminding.
		const marthaMinistry = mount.querySelector<HTMLInputElement>('input[name="r5_ministry"]');
		expect(marthaMinistry).not.toBeNull();
		if (marthaMinistry) {
			marthaMinistry.checked = true;
			marthaMinistry.dispatchEvent(new Event("change", { bubbles: true }));
		}

		bulkBtn?.click();
		await vi.waitFor(() => expect(buttonNamed("Send reminders", document)).toBeTruthy());
		buttonNamed("Send reminders", document).click();

		await vi.waitFor(() => expect(remindBodies).toHaveLength(1));
		expect(remindBodies[0]).toEqual({
			month: 8,
			year: 2026,
			participantIds: ["p-1", "p-2", "p-3", "p-4"],
		});

		await vi.waitFor(() => expect(mount.querySelector(".clm-field-service-save-feedback")?.textContent).toBe(
			"Reminder sent to 1 publisher, 1 already reminded in the last 24 hours, 1 already reported, 1 without the app.",
		));
		expect(mount.querySelector('[data-clm-reminded="p-1"]')?.textContent?.trim()).toBe("Reminded");
		expect(mount.querySelector('[data-clm-reminded="p-2"]')?.textContent?.trim()).toBe("Reminded");
		expect(mount.querySelector('[data-clm-remind-participant="p-3"][data-clm-remind-status="already_reported"]')?.textContent?.trim()).toBe("Report received");
		expect(mount.querySelector('[data-clm-remind-participant="p-4"][data-clm-remind-status="no_app"]')?.textContent?.trim()).toBe("No app");
		// Unsaved edit is preserved and refresh notice is shown for concurrent already_reported.
		expect(mount.querySelector<HTMLInputElement>('input[name="r5_ministry"]')?.checked).toBe(true);
		const notice = mount.querySelector<HTMLElement>(".clm-field-service-refresh-notice");
		expect(notice?.hidden).toBe(false);
		expect(notice?.textContent).toContain("1 publisher's report is already in. Your unsaved edits on other rows are kept.");
		// Bulk remind button hides when no ready rows remain. Martha's report is typed, so only Elena is left to ask.
		expect(bulkBtn?.hidden).toBe(true);
		expect(copyBtn?.textContent?.trim()).toBe("Copy no-app list (1)");
	});

	it("chunks bulk remind requests into batches of 250 IDs when more than 250 publishers are eligible", async () => {
		const manyReports = Array.from({ length: 260 }, (_, index) => existingReport(index, {
			id: null,
			participantId: `p-${index + 1}`,
			participant: { firstName: "Publisher", lastName: String(index + 1) },
			canRemind: true,
			remindStatus: "ready",
		}));
		const { mount, remindBodies } = await startFieldServiceView(manyReports, undefined, {
			remindResponse: (body) => ({
				sent: body.participantIds.length,
				skipped: 0,
				rateLimited: 0,
				results: body.participantIds.map((participantId) => ({ participantId, status: "sent" })),
			}),
		});

		const bulkBtn = mount.querySelector<HTMLButtonElement>("[data-clm-bulk-remind]");
		expect(bulkBtn?.textContent?.trim()).toBe("Remind all missing (260)");
		bulkBtn?.click();
		await vi.waitFor(() => expect(buttonNamed("Send reminders", document)).toBeTruthy());
		buttonNamed("Send reminders", document).click();

		await vi.waitFor(() => expect(remindBodies).toHaveLength(2));
		expect(remindBodies[0].participantIds).toHaveLength(250);
		expect(remindBodies[1].participantIds).toHaveLength(10);
		await vi.waitFor(() => expect(mount.querySelector(".clm-field-service-save-feedback")?.textContent).toBe("Reminders sent to 260 publishers."));
	});

	it("copies plain-text no-app list to clipboard and falls back to manual copy when clipboard is unavailable", async () => {
		const copiedTexts: string[] = [];
		const writeText = vi.fn(async (text: string) => { copiedTexts.push(text); });
		Object.defineProperty(navigator, "clipboard", { value: { writeText }, configurable: true });
		const { mount } = await startFieldServiceView([
			existingReport(0, { id: null, participantId: "p-off-1", participant: { firstName: "Martha", lastName: "Lindqvist" }, remindStatus: "no_app" }),
			existingReport(1, { id: null, participantId: "p-off-2", participant: { firstName: "Peter", lastName: "Ndlovu" }, remindStatus: "no_app" }),
			existingReport(2, { id: null, participantId: "p-ready", participant: { firstName: "Sipho", lastName: "Zulu" }, canRemind: true, remindStatus: "ready" }),
		]);

		const copyBtn = mount.querySelector<HTMLButtonElement>("[data-clm-copy-no-app]");
		expect(copyBtn?.textContent?.trim()).toBe("Copy no-app list (2)");
		copyBtn?.click();

		await vi.waitFor(() => expect(writeText).toHaveBeenCalledTimes(1));
		const copied = copiedTexts[0];
		expect(copied).toBe("No report yet for August 2026, and no app: ask them yourself.\n- Martha Lindqvist\n- Peter Ndlovu");
		expect(mount.querySelector(".clm-field-service-save-feedback")?.textContent).toBe("Copied no-app list (2).");

		// Fallback when clipboard write rejects.
		writeText.mockRejectedValueOnce(new Error("Clipboard denied"));
		copyBtn?.click();
		await vi.waitFor(() => expect(mount.querySelector<HTMLElement>("[data-clm-no-app-fallback]")?.hidden).toBe(false));
		const textarea = mount.querySelector<HTMLTextAreaElement>("[data-clm-no-app-fallback] textarea");
		expect(textarea?.value).toBe(copied);
		expect(mount.querySelector(".clm-field-service-save-feedback")?.textContent).toBe("Automatic copying is unavailable. Copy the list manually.");

		// Closing it puts the focus back on the button, or on the filter when that button is gone.
		const close = mount.querySelector<HTMLButtonElement>("[data-clm-no-app-fallback] .clm-field-service-manual-copy-close") as HTMLButtonElement;
		close.focus();
		close.click();
		expect(mount.querySelector<HTMLElement>("[data-clm-no-app-fallback]")?.hidden).toBe(true);
		expect(document.activeElement).toBe(copyBtn);
		writeText.mockRejectedValueOnce(new Error("Clipboard denied"));
		copyBtn?.click();
		await vi.waitFor(() => expect(mount.querySelector<HTMLElement>("[data-clm-no-app-fallback]")?.hidden).toBe(false));
		for (const row of [0, 1]) setInputValue(mount.querySelector<HTMLInputElement>(`input[name="r${row}_bibleStudies"]`) as HTMLInputElement, "1");
		expect(copyBtn?.hidden).toBe(true);
		close.focus();
		close.click();
		expect(document.activeElement).toBe(mount.querySelector('input[aria-label="Filter by publisher"]'));
	});

	const readyRow = (index: number, participantId: string, firstName: string, lastName: string) => existingReport(index, {
		id: null, participantId, participant: { firstName, lastName }, canRemind: true, remindStatus: "ready",
	});
	const bulkButton = (mount: HTMLElement) => mount.querySelector<HTMLButtonElement>("[data-clm-bulk-remind]") as HTMLButtonElement;
	const feedbackText = (mount: HTMLElement) => mount.querySelector(".clm-field-service-save-feedback")?.textContent;
	const refreshNotice = (mount: HTMLElement) => mount.querySelector<HTMLElement>(".clm-field-service-refresh-notice") as HTMLElement;
	const sendToAll = async (mount: HTMLElement) => {
		bulkButton(mount).click();
		await vi.waitFor(() => expect(buttonNamed("Send reminders", document)).toBeTruthy());
		buttonNamed("Send reminders", document).click();
	};

	it("hides the bulk buttons in the stylesheet too, as their display would otherwise show them", () => {
		expect(adminCss).toMatch(/\.clm-field-service-bulk-actions\[hidden\],\s*\.clm-field-service-bulk-actions \[hidden\]\s*\{\s*display:\s*none\s*!important;/);
	});

	it("leaves out whose report is typed but not saved yet, as the progress does", async () => {
		const { mount, remindBodies } = await startFieldServiceView([
			readyRow(0, "p-1", "Sipho", "Zulu"),
			readyRow(1, "p-2", "Naledi", "Khoza"),
			existingReport(2, { id: null, participantId: "p-3", participant: { firstName: "Martha", lastName: "Lindqvist" }, remindStatus: "no_app" }),
		]);
		expect(bulkButton(mount).textContent).toBe("Remind all missing (2)");
		const studies = mount.querySelector<HTMLInputElement>('input[name="r0_bibleStudies"]') as HTMLInputElement;
		setInputValue(studies, "2");
		expect(bulkButton(mount).textContent).toBe("Remind all missing (1)");
		setInputValue(mount.querySelector<HTMLInputElement>('input[name="r2_bibleStudies"]') as HTMLInputElement, "1");
		expect(mount.querySelector<HTMLElement>("[data-clm-copy-no-app]")?.hidden).toBe(true);

		await sendToAll(mount);
		await vi.waitFor(() => expect(feedbackText(mount)).toBe("Reminder sent to 1 publisher."));
		expect(remindBodies.map((body) => body.participantIds)).toEqual([["p-2"]]);

		// Taken back, he is missing again.
		setInputValue(studies, "0");
		expect(bulkButton(mount).textContent).toBe("Remind all missing (1)");
	});

	it("loads the list again after already reported when nothing is typed, and keeps the focus on the answer", async () => {
		const before = [readyRow(0, "p-1", "Sipho", "Zulu"), readyRow(1, "p-2", "Naledi", "Khoza")];
		const { mount, monthsLoaded } = await startFieldServiceView(before, undefined, {
			changedByRemind: () => [existingReport(0, { participantId: "p-1", ministry: true }), before[1]],
			remindResponse: { sent: 1, skipped: 1, rateLimited: 0, results: [{ participantId: "p-1", status: "already_reported" }, { participantId: "p-2", status: "sent" }] },
		});
		bulkButton(mount).focus();
		await sendToAll(mount);
		await vi.waitFor(() => expect(monthsLoaded).toHaveLength(2));
		await vi.waitFor(() => expect(feedbackText(mount)).toBe("Reminder sent to 1 publisher, 1 already reported."));
		expect(mount.querySelector<HTMLInputElement>('input[name="r0_ministry"]')?.checked).toBe(true);
		expect(refreshNotice(mount).hidden).toBe(true);
		await vi.waitFor(() => expect(document.activeElement).toBe(mount.querySelector(".clm-field-service-save-feedback")));
	});

	it("puts the focus on the answer once the bulk button is gone", async () => {
		const { mount } = await startFieldServiceView([readyRow(0, "p-1", "Sipho", "Zulu")]);
		bulkButton(mount).focus();
		await sendToAll(mount);
		await vi.waitFor(() => expect(feedbackText(mount)).toBe("Reminder sent to 1 publisher."));
		await vi.waitFor(() => expect(document.activeElement).toBe(mount.querySelector(".clm-field-service-save-feedback")));
	});

	it("says that nobody was reminded, and to refresh, when somebody on the list was deleted or moved", async () => {
		for (const [status, code] of [[404, "clm_participant_not_found"], [403, "clm_group_forbidden"]] as const) {
			const { mount } = await startFieldServiceView([readyRow(0, "p-1", "Sipho", "Zulu")], undefined, {
				refuseRemind: () => ({ status, code, message: "Refused." }),
			});
			await sendToAll(mount);
			await vi.waitFor(() => expect(feedbackText(mount)).toMatch(/^No reminder was sent\. /));
			expect(refreshNotice(mount).hidden).toBe(false);
			expect(refreshNotice(mount).textContent).toContain("The list has changed. Refresh it, then try again.");
			expect(bulkButton(mount).textContent).toBe("Remind all missing (1)");
			expect(bulkButton(mount).disabled).toBe(false);
		}
	});

	it("still says what the first batch did when a later one fails", async () => {
		const many = Array.from({ length: 251 }, (_, index) => readyRow(index, `p-${index + 1}`, "Publisher", String(index + 1)));
		const { mount, remindBodies } = await startFieldServiceView(many, undefined, {
			refuseRemind: (body) => (body.participantIds.length === 1 ? { status: 404, code: "clm_participant_not_found", message: "Refused." } : undefined),
		});
		await sendToAll(mount);
		await vi.waitFor(() => expect(feedbackText(mount)).toMatch(/^Reminders sent to 250 publishers\. /));
		expect(remindBodies).toHaveLength(2);
		expect(feedbackText(mount)).not.toContain("No reminder was sent");
		expect(bulkButton(mount).textContent).toBe("Remind all missing (1)");
	}, 15_000);

	it("shows who was reminded on a list that was drawn again while the reminders were on their way", async () => {
		let answer = () => {};
		const { mount, remindBodies, monthsLoaded } = await startFieldServiceView([
			readyRow(0, "p-1", "Sipho", "Zulu"),
			readyRow(1, "p-2", "Naledi", "Khoza"),
		], undefined, {
			holdRemind: new Promise<void>((done) => { answer = done; }),
			remindResponse: { sent: 1, skipped: 1, rateLimited: 0, results: [{ participantId: "p-1", status: "sent" }, { participantId: "p-2", status: "no_app" }] },
		});
		await sendToAll(mount);
		await vi.waitFor(() => expect(remindBodies).toHaveLength(1));
		const group = mount.querySelector<HTMLSelectElement>('select[name="fieldServiceGroupFilter"]') as HTMLSelectElement;
		group.value = "1";
		group.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(monthsLoaded).toHaveLength(2));
		await vi.waitFor(() => expect(bulkButton(mount).textContent).toBe("Remind all missing (2)"));
		const naledi = mount.querySelector<HTMLButtonElement>('[data-clm-remind="p-2"]') as HTMLButtonElement;
		naledi.focus();
		answer();
		await vi.waitFor(() => expect(bulkButton(mount).textContent).toBe("Remind all missing (1)"));
		expect(mount.querySelector('[data-clm-remind="p-1"]')).toBeNull();
		expect(mount.querySelector('[data-clm-reminded="p-1"]')?.textContent?.trim()).toBe("Reminded");
		expect(document.activeElement).toBe(naledi);
	});

	it("sends every batch for the month it was asked for, and names that month when another one is shown", async () => {
		const many = Array.from({ length: 251 }, (_, index) => readyRow(index, `p-${index + 1}`, "Publisher", String(index + 1)));
		let answer = () => {};
		const { mount, remindBodies, monthsLoaded } = await startFieldServiceView(many, undefined, {
			holdRemind: new Promise<void>((done) => { answer = done; }),
		});
		await sendToAll(mount);
		await vi.waitFor(() => expect(remindBodies).toHaveLength(1));
		const month = mount.querySelector<HTMLSelectElement>('select[name="month"]') as HTMLSelectElement;
		month.value = "7";
		month.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(monthsLoaded).toHaveLength(2));
		answer();
		await vi.waitFor(() => expect(remindBodies).toHaveLength(2));
		expect(remindBodies.map((body) => `${body.year}-${body.month}`)).toEqual(["2026-8", "2026-8"]);
		await vi.waitFor(() => expect(mount.textContent).toContain("August 2026: Reminders sent to 251 publishers."));
	}, 15_000);
});
