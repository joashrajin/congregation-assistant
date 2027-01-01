import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

const response = (data: unknown, status = 200): Response => ({
	ok: status >= 200 && status < 300,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

type BranchReportFixture = {
	month: number;
	year: number;
	state: string;
	start: { month: number; year: number } | null;
	next: { month: number; year: number } | null;
	numbers: {
		publishers: { reports: number; bibleStudies: number; hours: number };
		auxiliaryPioneers: { reports: number; bibleStudies: number; hours: number };
		regularPioneers: { reports: number; bibleStudies: number; hours: number };
		total: { reports: number; bibleStudies: number; hours: number };
		lateReports: number;
		fieldMissionaries: number;
		notShared: number;
		creditHours: number;
		missing: number;
		activePublishers: number;
		weekendAttendance: number | null;
	};
	late: Array<Record<string, unknown>>;
	leftOut: Array<Record<string, unknown>>;
	checkStatus: Array<Record<string, unknown>>;
	missing: Array<Record<string, unknown>>;
	cameLater: Array<Record<string, unknown>>;
	changed: Array<Record<string, unknown>>;
	sentAt: string | null;
	sentBy: string | null;
	canMarkSent: boolean;
	canReopen: boolean;
	countedReports: string[];
};

function makeBranchReport(overrides: Partial<BranchReportFixture> = {}): BranchReportFixture {
	return {
		month: 3,
		year: 2026,
		state: "open",
		start: { month: 2, year: 2026 },
		next: { month: 3, year: 2026 },
		numbers: {
			publishers: { reports: 84, bibleStudies: 42, hours: 618 },
			auxiliaryPioneers: { reports: 7, bibleStudies: 11, hours: 214 },
			regularPioneers: { reports: 12, bibleStudies: 26, hours: 608 },
			total: { reports: 103, bibleStudies: 79, hours: 1440 },
			lateReports: 1,
			fieldMissionaries: 0,
			notShared: 0,
			creditHours: 0,
			missing: 1,
			activePublishers: 104,
			weekendAttendance: 98,
		},
		checkStatus: [
			{
				participantId: "p-check",
				firstName: "Lindiwe",
				lastName: "Khumalo",
				month: 3,
				year: 2026,
				category: "publishers",
				bibleStudies: 1,
				hours: 15,
				reason: "hours",
			},
		],
		late: [
			{
				participantId: "p-late",
				firstName: "Daniel",
				lastName: "Botha",
				month: 10,
				year: 2025,
				category: "publishers",
				bibleStudies: 0,
				hours: null,
			},
		],
		leftOut: [
			{
				participantId: "p-left",
				firstName: "Mona",
				lastName: "Moved",
				reports: 2,
				from: { month: 1, year: 2026 },
				to: { month: 2, year: 2026 },
			},
		],
		missing: [
			{
				participantId: "p-miss",
				firstName: "David",
				lastName: "Mokoena",
				group: "Group 2 — North",
			},
		],
		changed: [
			{
				participantId: "p-changed",
				firstName: "Rita",
				lastName: "Regular",
				month: 3,
				year: 2026,
				sent: { category: "regularPioneers", bibleStudies: 2, hours: 50 },
				now: { category: "regularPioneers", bibleStudies: 2, hours: 55 },
				deleted: false,
			},
		],
		cameLater: [
			{
				participantId: "p-later",
				firstName: "Sam",
				lastName: "Slow",
				countedIn: null,
			},
		],
		sentAt: null,
		sentBy: null,
		canMarkSent: true,
		canReopen: false,
		countedReports: ["0123456789abcdef"],
		...overrides,
	};
}

function flush(): Promise<void> {
	return new Promise((resolvePromise) => setTimeout(resolvePromise, 0));
}

async function waitFor(predicate: () => boolean, label: string): Promise<void> {
	for (let i = 0; i < 60; i += 1) {
		if (predicate()) return;
		await flush();
	}
	throw new Error(`Timed out waiting for: ${label}\nDOM: ${document.body.innerHTML.slice(0, 800)}`);
}

function sectionTableAfterHeading(headingPrefix: string): HTMLTableElement {
	const heading = [...document.querySelectorAll("h2")].find((el) => el.textContent?.startsWith(headingPrefix));
	if (!heading) throw new Error(`Heading not found: ${headingPrefix}`);
	let cursor: Element | null = heading.nextElementSibling;
	while (cursor) {
		if (cursor.tagName === "H2") break;
		const tbl = cursor.querySelector("table");
		if (tbl) return tbl;
		cursor = cursor.nextElementSibling;
	}
	throw new Error(`Table not found after heading: ${headingPrefix}`);
}

async function startBranchReportView(options: {
	caps?: Record<string, boolean>;
	onFetch: (path: string, method: string, url: URL, init: RequestInit) => Promise<Response> | Response;
}) {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="records"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "records",
			locale: "en_ZA",
			canManageCongregationRecords: true,
			caps: options.caps ?? {
				clm_manage_group_members: true,
				clm_manage_field_service: true,
			},
			user: { id: 7, displayName: "Sam Secretary" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init.method || "GET").toUpperCase();
		if (path === "ui-preferences" && method === "GET") return response({ siteDate: "2026-04-05" });
		if (path === "publisher-records" && method === "GET") return response({ records: [] });
		if (path === "groups" && method === "GET") {
			return response({ groups: [{ id: 2, label: "Group 2 — North", active: true }] });
		}
		return options.onFetch(path, method, url, init);
	}));

	window.eval(adminScript);
	await waitFor(() => Boolean([...document.querySelectorAll("button")].find((b) => b.textContent?.trim() === "Branch report (S-1)")), "Branch report tab");
	const branchTab = [...document.querySelectorAll("button")].find((b) => b.textContent?.trim() === "Branch report (S-1)") as HTMLButtonElement;
	branchTab.click();
	await waitFor(() => Boolean(document.querySelector('select[name="branchReportMonth"]')), "Branch report view");
}

afterEach(() => {
	// The address remembers the open records page.
	window.history.replaceState(null, "", "/");
	vi.unstubAllGlobals();
	document.body.innerHTML = "";
	delete (window as unknown as Record<string, unknown>).CLM_OVERSEER;
});

describe("WP Admin Branch report inline exception dialogs and resilient retry", () => {
	it("renders compact row actions for all exception tables and gates them by capabilities", async () => {
		const report = makeBranchReport();
		await startBranchReportView({
			onFetch: (path) => {
				if (path === "branch-report") return response(report);
				throw new Error(`Unexpected path: ${path}`);
			},
		});

		const buttonsIn = (heading: string) =>
			[...sectionTableAfterHeading(heading).querySelectorAll("tbody button")].map((b) => b.textContent?.trim());

		expect(buttonsIn("Check the pioneer status")).toEqual(["Open S-21", "Edit publisher"]);
		expect(buttonsIn("Late reports counted here")).toEqual(["Open S-21", "Edit publisher"]);
		expect(buttonsIn("Not counted")).toEqual(["Open S-21", "Edit publisher"]);
		expect(buttonsIn("Reports still missing")).toEqual(["Enter report"]);
		expect(buttonsIn("Changed after sending")).toEqual(["Open S-21"]);
		expect(buttonsIn("Came in after sending")).toEqual(["Open S-21"]);

		// Without edit permissions, no action buttons or Actions columns are rendered.
		document.body.innerHTML = "";
		await startBranchReportView({
			caps: { clm_manage_group_members: false, clm_manage_field_service: false },
			onFetch: (path) => {
				if (path === "branch-report") return response(report);
				throw new Error(`Unexpected path: ${path}`);
			},
		});
		expect(buttonsIn("Check the pioneer status")).toEqual([]);
		expect(buttonsIn("Late reports counted here")).toEqual([]);
		expect(buttonsIn("Not counted")).toEqual([]);
		expect(buttonsIn("Reports still missing")).toEqual([]);
		expect(buttonsIn("Changed after sending")).toEqual([]);
		expect(buttonsIn("Came in after sending")).toEqual([]);
	});

	it("opens S-21 dialog from Enter report, saves, and refreshes the same Branch report month", async () => {
		let saved = false;
		const requests: string[] = [];
		await startBranchReportView({
			onFetch: (path, method, url, init) => {
				requests.push(`${method} ${path}${url.search}`);
				if (path === "branch-report" && method === "GET") {
					return response(makeBranchReport({
						missing: saved ? [] : [{ participantId: "p-miss", firstName: "David", lastName: "Mokoena", group: "Group 2 — North" }],
						numbers: {
							...makeBranchReport().numbers,
							missing: saved ? 0 : 1,
						},
					}));
				}
				if (path === "publisher-records/p-miss" && method === "GET") {
					expect(url.searchParams.get("serviceYear")).toBe("2026");
					return response({
						serviceYear: 2026,
						totalHours: 0,
						totalCreditHours: 0,
						participant: { id: "p-miss", firstName: "David", lastName: "Mokoena", gender: "M", pioneerStatus: "none" },
						months: [
							{ month: 3, year: 2026, reported: false, restricted: false, editable: true, sharedInMinistry: false, bibleStudies: 0, auxiliaryPioneer: false, hours: null, creditHours: null, remarks: "" },
						],
					});
				}
				if (path === "publisher-records/p-miss" && method === "PUT") {
					const body = JSON.parse(String(init.body || "{}"));
					expect(body.serviceYear).toBe(2026);
					expect(body.months).toHaveLength(1);
					expect(body.months[0].sharedInMinistry).toBe(true);
					saved = true;
					return response({ ok: true });
				}
				throw new Error(`Unexpected ${method} ${path}`);
			},
		});

		const missingTable = sectionTableAfterHeading("Reports still missing");
		const enterBtn = missingTable.querySelector("tbody button") as HTMLButtonElement;
		expect(enterBtn.textContent?.trim()).toBe("Enter report");
		enterBtn.click();

		await waitFor(() => Boolean(document.querySelector(".clm-dialog")), "S-21 dialog");
		const dialog = document.querySelector(".clm-dialog") as HTMLElement;
		const ministryCheckbox = dialog.querySelector('input[name="m0_ministry"]') as HTMLInputElement;
		ministryCheckbox.checked = true;
		ministryCheckbox.dispatchEvent(new Event("input", { bubbles: true }));
		const saveBtn = [...dialog.querySelectorAll("button")].find((b) => b.textContent?.trim() === "Save record") as HTMLButtonElement;
		saveBtn.click();

		await waitFor(() => !document.querySelector(".clm-dialog") && saved, "S-21 dialog closed and saved");
		await waitFor(() => document.body.textContent?.includes("Every active publisher has reported.") === true, "refreshed missing table");
		expect(requests).toContain("GET branch-report?month=3&year=2026");
	});

	it("opens participantDialog from Edit publisher on late/leftOut/checkStatus and refreshes the same month", async () => {
		let updatedJoinDate = "";
		const requests: string[] = [];
		await startBranchReportView({
			onFetch: (path, method, url, init) => {
				requests.push(`${method} ${path}${url.search}`);
				if (path === "branch-report" && method === "GET") {
					return response(makeBranchReport({
						leftOut: updatedJoinDate ? [] : makeBranchReport().leftOut,
					}));
				}
				if (path === "participants/p-left" && method === "GET") {
					return response({
						id: "p-left",
						firstName: "Mona",
						lastName: "Moved",
						gender: "F",
						groupId: 2,
						rating: 1,
						recommendationPercentage: 50,
						active: true,
						isBaptized: true,
						pioneerStatus: "none",
						joinDate: "2026-03-15",
						awayPeriods: [],
					});
				}
				if (path === "participants/p-left" && method === "PUT") {
					const body = JSON.parse(String(init.body || "{}"));
					updatedJoinDate = String(body.joinDate || "");
					return response({ ok: true });
				}
				throw new Error(`Unexpected ${method} ${path}`);
			},
		});

		const leftOutTable = sectionTableAfterHeading("Not counted");
		const editBtn = [...leftOutTable.querySelectorAll("tbody button")].find((b) => b.textContent?.trim() === "Edit publisher") as HTMLButtonElement;
		editBtn.click();

		await waitFor(() => Boolean(document.querySelector(".clm-dialog")), "Edit publisher dialog");
		const dialog = document.querySelector(".clm-dialog") as HTMLElement;
		const joinInput = dialog.querySelector('input[name="joinDate"]') as HTMLInputElement;
		joinInput.value = "2026-01-01";
		const updateBtn = [...dialog.querySelectorAll("button")].find((b) => b.textContent?.trim() === "Update") as HTMLButtonElement;
		updateBtn.click();

		await waitFor(() => updatedJoinDate === "2026-01-01" && !document.querySelector(".clm-dialog"), "participant updated");
		await waitFor(() => ![...document.querySelectorAll("h2")].some((h) => h.textContent?.startsWith("Not counted")), "refreshed leftOut section");
		expect(requests).toContain("GET branch-report?month=3&year=2026");
	});

	it("keeps the Branch report visible on a failed month switch and retries the requested period", async () => {
		let failApril = true;
		const requestedPeriods: string[] = [];
		await startBranchReportView({
			onFetch: (path, method, url) => {
				if (path === "branch-report" && method === "GET") {
					const q = url.search || "(default)";
					requestedPeriods.push(q);
					if (url.searchParams.get("month") === "4" && url.searchParams.get("year") === "2026") {
						if (failApril) return response({ message: "Temporary connection error." }, 503);
						return response(makeBranchReport({ month: 4, year: 2026, state: "running", canMarkSent: false }));
					}
					return response(makeBranchReport({ month: 3, year: 2026 }));
				}
				throw new Error(`Unexpected ${method} ${path}`);
			},
		});

		const monthSelect = document.querySelector('select[name="branchReportMonth"]') as HTMLSelectElement;
		monthSelect.value = "4";
		monthSelect.dispatchEvent(new Event("change", { bubbles: true }));

		await waitFor(() => Boolean(document.querySelector(".clm-inline-retry")), "inline retry notice");
		// Toolbar and previous March 2026 report remain visible.
		expect(document.querySelector('select[name="branchReportMonth"]')).not.toBeNull();
		expect(document.body.textContent).toContain("March 2026");
		const retryBtn = document.querySelector(".clm-inline-retry button") as HTMLButtonElement;
		expect(retryBtn.textContent?.trim()).toBe("Retry April 2026");

		// Clicking Retry retries the exact failed April 2026 period without resetting period to null.
		failApril = false;
		retryBtn.click();
		await waitFor(() => !document.querySelector(".clm-inline-retry") && document.body.textContent?.includes("April 2026") === true, "April 2026 loaded");
		expect(requestedPeriods).toEqual(["(default)", "?month=4&year=2026", "?month=4&year=2026"]);
	});

	it("shows the new numbers, and no Retry, when WordPress refuses S-1 sent because a report changed", async () => {
		let changed = false;
		await startBranchReportView({
			onFetch: (path, method) => {
				if (path === "branch-report" && method === "GET") {
					return response(makeBranchReport(changed
						? { countedReports: ["fedcba9876543210"], numbers: { ...makeBranchReport().numbers, total: { reports: 104, bibleStudies: 79, hours: 1440 } } }
						: {}));
				}
				if (path === "branch-report/sent" && method === "POST") {
					changed = true;
					return response({ code: "clm_branch_report_changed", message: "A report changed while this page was open. Check the numbers again.", data: { status: 409 } }, 409);
				}
				throw new Error(`Unexpected ${method} ${path}`);
			},
		});

		([...document.querySelectorAll("button")].find((b) => b.textContent?.trim() === "S-1 sent") as HTMLButtonElement).click();
		await waitFor(() => Boolean(document.querySelector(".clm-dialog")), "confirm dialog");
		([...document.querySelectorAll(".clm-dialog button")].find((b) => b.textContent?.trim() === "S-1 sent") as HTMLButtonElement).click();

		await waitFor(() => document.body.textContent?.includes("Check the numbers again.") === true, "the refusal");
		expect(document.body.textContent).toContain("104");
		expect(document.querySelector(".clm-inline-retry")).toBeNull();
	});

	it("keeps the focus on Month after another month has loaded", async () => {
		await startBranchReportView({
			onFetch: (path, method, url) => {
				if (path === "branch-report" && method === "GET") return response(makeBranchReport({ month: Number(url.searchParams.get("month") || 3) }));
				throw new Error(`Unexpected ${method} ${path}`);
			},
		});
		const monthSelect = document.querySelector('select[name="branchReportMonth"]') as HTMLSelectElement;
		monthSelect.focus();
		monthSelect.value = "4";
		monthSelect.dispatchEvent(new Event("change", { bubbles: true }));
		await waitFor(() => document.body.textContent?.includes("Loading April 2026…") === true || document.querySelector("h2")?.textContent?.includes("April 2026") === true, "the loading line");
		await waitFor(() => (document.querySelector('select[name="branchReportMonth"]') as HTMLSelectElement | null)?.value === "4" && !monthSelect.isConnected, "April");
		await waitFor(() => (document.activeElement as HTMLSelectElement | null)?.name === "branchReportMonth", "the focus on Month");
	});

	it("shows inline retry without wiping the screen when S-1 sent fails", async () => {
		let failSent = true;
		await startBranchReportView({
			onFetch: (path, method) => {
				if (path === "branch-report" && method === "GET") {
					return response(makeBranchReport({
						month: 3,
						year: 2026,
						state: failSent ? "open" : "sent",
						sentAt: failSent ? null : "2026-04-05T12:00:00Z",
						canMarkSent: failSent,
						canReopen: !failSent,
					}));
				}
				if (path === "branch-report/sent" && method === "POST") {
					if (failSent) return response({ message: "Gateway timeout." }, 504);
					return response({ ok: true });
				}
				throw new Error(`Unexpected ${method} ${path}`);
			},
		});

		const sentBtn = [...document.querySelectorAll("button")].find((b) => b.textContent?.trim() === "S-1 sent") as HTMLButtonElement;
		sentBtn.click();
		await waitFor(() => Boolean(document.querySelector(".clm-dialog")), "confirm dialog");
		const confirmBtn = [...document.querySelectorAll(".clm-dialog button")].find((b) => b.textContent?.trim() === "S-1 sent") as HTMLButtonElement;
		confirmBtn.click();

		await waitFor(() => Boolean(document.querySelector(".clm-inline-retry")), "inline retry for S-1 sent");
		expect(document.querySelector('select[name="branchReportMonth"]')).not.toBeNull();
		expect(document.querySelector(".clm-inline-retry")?.textContent).toContain("Gateway timeout.");

		failSent = false;
		const retryBtn = document.querySelector(".clm-inline-retry button") as HTMLButtonElement;
		retryBtn.click();
		await waitFor(() => !document.querySelector(".clm-inline-retry") && document.body.textContent?.includes("Marked as sent") === true, "S-1 marked as sent after retry");
	});
});
