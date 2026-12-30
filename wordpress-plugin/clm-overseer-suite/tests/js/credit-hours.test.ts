import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

const response = (data: unknown): Response => ({
	ok: true,
	status: 200,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

type Saved = { path: string; body: Record<string, unknown> };

function report(participantId: string, pioneerStatus: string, creditHours: number | null, saved = true) {
	return {
		id: saved ? `r-${participantId}` : null,
		participantId,
		groupId: 1,
		participant: { firstName: participantId, lastName: "Example" },
		pioneerStatus,
		month: 7,
		year: 2030,
		ministry: saved,
		bibleStudies: 0,
		hours: null,
		creditHours,
		pioneerAux: false,
		remarks: null,
		submittedBy: null,
	};
}

const monthOf = (month: number, creditHours: number | null) => ({
	month,
	year: month > 8 ? 2029 : 2030,
	reported: creditHours !== null,
	restricted: false,
	editable: true,
	sharedInMinistry: creditHours !== null,
	bibleStudies: 0,
	auxiliaryPioneer: false,
	hours: creditHours === null ? null : 50,
	creditHours,
	remarks: null,
});

function start(module: string, config: Record<string, unknown> = {}): Saved[] {
	const saved: Saved[] = [];
	document.body.innerHTML = `<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="${module}"></div>`;
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module,
			locale: "en_ZA",
			caps: { clm_manage_field_service: true, clm_manage_group_members: true, clm_view_group_members: true },
			canManageCongregationRecords: true,
			user: { id: 7, displayName: "Test Secretary" },
			congregationProfile: {},
			congregationProfileReadable: true,
			...config,
		},
	});
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		if (init?.method === "PUT") {
			saved.push({ path, body: JSON.parse(String(init.body)) });
			return response({ saved: 1, cleared: 0 });
		}
		if (path === "ui-preferences") return response({ siteDate: "2030-08-03" });
		if (path === "groups") return response({ groups: [{ id: 1, label: "North", active: true }] });
		if (path === "field-service") {
			return response({
				reports: [
					report("regular", "regular", 12.5),
					report("special", "special", null),
					report("missionary", "field_missionary", null, false),
					report("publisher", "none", null),
					report("stopped", "none", 3),
				],
			});
		}
		if (path === "publisher-records") {
			return response({ records: [{ id: "p-1", firstName: "Ruth", lastName: "Example", groupId: 1, active: true, reportedMonths: 1, totalHours: 50, totalCreditHours: 12.5 }] });
		}
		if (path === "publisher-records/p-1") {
			return response({
				serviceYear: 2030,
				participant: { id: "p-1", firstName: "Ruth", lastName: "Example", pioneerStatus: "regular" },
				months: [monthOf(9, 12.5), ...[10, 11, 12, 1, 2, 3, 4, 5, 6, 7, 8].map((month) => monthOf(month, null))],
				totalHours: 50,
				totalCreditHours: 12.5,
			});
		}
		if (path === "statistics") {
			return response({
				months: [],
				pioneers: [
					{ id: "a", firstName: "Ruth", lastName: "Example", groupId: 1, status: "regular", totalHours: 300, totalCreditHours: 60, monthsReported: 6, averageHours: 50, monthsRemaining: 6 },
					{ id: "b", firstName: "Sipho", lastName: "Example", groupId: 1, status: "special", totalHours: 600, totalCreditHours: 0, monthsReported: 6, averageHours: 100, monthsRemaining: 6 },
				],
				auxiliary: [],
				activity: null,
			});
		}
		throw new Error(`Unexpected request: ${rawUrl}`);
	}));
	window.eval(adminScript);
	return saved;
}

const box = (name: string) => document.querySelector(`input[name="${name}"]`) as HTMLInputElement;
const type = (name: string, value: string) => {
	box(name).value = value;
	box(name).dispatchEvent(new Event("input", { bubbles: true }));
};
const submit = (from: Element) => from.closest("form")!.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
const button = (text: string) => [...document.querySelectorAll("button")].find((one) => one.textContent === text)!;

describe("credit hours in the WordPress console", () => {
	afterEach(() => {
		vi.unstubAllGlobals();
		document.body.innerHTML = "";
	});

	it("has a box only for those who report credit hours, or whose report holds some", async () => {
		start("field-service");
		await vi.waitFor(() => expect(box("r4_creditHours")).not.toBeNull());
		expect([0, 1, 2, 3, 4].map((index) => box(`r${index}_creditHours`).hidden)).toEqual([false, false, false, true, false]);
		expect(box("r0_creditHours").value).toBe("12.5");
		expect(box("r0_hours").value).toBe("");
		expect(box("r0_creditHours").getAttribute("aria-label")).toBe("Credit hours for regular Example");
	});

	it("saves the credit hours on their own, and leaves them out where the box is not shown", async () => {
		const saved = start("field-service");
		await vi.waitFor(() => expect(box("r4_creditHours")).not.toBeNull());
		type("r0_creditHours", "0");
		type("r1_creditHours", "7.25");
		type("r3_bibleStudies", "1");
		submit(box("r0_creditHours"));
		await vi.waitFor(() => expect(saved).toHaveLength(1));
		const reports = saved[0].body.reports as Record<string, unknown>[];
		expect(reports.map((one) => one.participantId)).toEqual(["regular", "special", "publisher"]);
		expect(reports[0]).toMatchObject({ creditHours: null, hours: null, clear: false });
		expect(reports[1]).toMatchObject({ creditHours: 7.25, hours: null });
		expect(reports[2]).not.toHaveProperty("creditHours");
	});

	it("clears a report only when its credit hours are emptied too", async () => {
		const saved = start("field-service");
		await vi.waitFor(() => expect(box("r4_creditHours")).not.toBeNull());
		box("r0_ministry").checked = false;
		submit(box("r0_ministry"));
		await vi.waitFor(() => expect(saved).toHaveLength(1));
		expect(saved[0].body.reports).toMatchObject([{ participantId: "regular", creditHours: 12.5, clear: false }]);
	});

	it("shows and saves them on the S-21 record, with a total of their own", async () => {
		const saved = start("records");
		await vi.waitFor(() => expect(button("Open S-21")).toBeTruthy());
		button("Open S-21").click();
		await vi.waitFor(() => expect(box("m0_creditHours")).not.toBeNull());
		const text = () => box("m0_creditHours").closest("form")!.textContent;
		expect(text()).toContain("Total hours: 50");
		expect(text()).toContain("Total credit hours, not in the hours above: 12.5");
		type("m1_creditHours", "4");
		expect(text()).toContain("Total hours: 50");
		expect(text()).toContain("Total credit hours, not in the hours above: 16.5");
		submit(box("m0_creditHours"));
		await vi.waitFor(() => expect(saved).toHaveLength(1));
		expect(saved[0].body.months).toMatchObject([{ month: 10, hours: null, creditHours: 4, clear: false }]);
	});

	it("counts hours and credit together only towards a regular pioneer's goal", async () => {
		start("records");
		await vi.waitFor(() => expect(button("Statistics")).toBeTruthy());
		button("Statistics").click();
		await vi.waitFor(() => expect(document.body.textContent).toContain("Pioneer progress"));
		const row = (name: string) => [...document.querySelectorAll("tr")].find((one) => one.textContent?.includes(name))!;
		const cells = (name: string) => [...row(name).querySelectorAll("td")].map((one) => one.textContent);
		// 600 − 300 − 60 = 240 over six months.
		expect(cells("Ruth Example").slice(3)).toEqual(["300", "60", "360", "6 of 12", "50", "40 h a month"]);
		expect(cells("Sipho Example").slice(3)).toEqual(["600", "—", "600", "6 of 12", "100", "—"]);
	});

	it("opens the statistics alone on the Service Overseer's tab", async () => {
		start("statistics", { canManageCongregationRecords: false, caps: { clm_manage_field_service: true, clm_view_group_members: true } });
		await vi.waitFor(() => expect(document.body.textContent).toContain("Pioneer progress"));
		expect(document.body.textContent).toContain("Ruth Example");
		expect(document.querySelector(".clm-records-tabs")).toBeNull();
		expect(button("Branch report (S-1)")).toBeUndefined();
		const asked = vi.mocked(fetch).mock.calls.map(([request]) => String(request));
		expect(asked.some((url) => url.includes("publisher-records") || url.includes("branch-report"))).toBe(false);
	});
});
