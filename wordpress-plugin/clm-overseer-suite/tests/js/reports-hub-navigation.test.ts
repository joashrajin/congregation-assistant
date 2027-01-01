import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

interface ReportsBootOptions {
	module: "records" | "statistics";
	url: string;
	canManageCongregationRecords?: boolean;
	hubTabs?: Array<{ key: string; label: string; page: string }>;
}

const DEFAULT_REPORTS_HUB_TABS = [
	{ key: "records", label: "Congregation Records", page: "clm-overseer-reports" },
	{ key: "analysis", label: "Analysis", page: "clm-overseer-reports" },
	{ key: "statistics", label: "Statistics", page: "clm-overseer-reports" },
];

function bootReportsHub(options: ReportsBootOptions): HTMLElement {
	window.history.replaceState({}, "", options.url);
	document.body.innerHTML = `<div class="wrap clm-overseer-wrap"><h1>Reports &amp; Analysis</h1><p class="clm-js-required">Loading…</p><div id="clm-overseer-app" data-module="${options.module}"></div><div id="clm-overseer-announcer" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></div></div>`;

	vi.stubGlobal("fetch", vi.fn(async (input: RequestInfo | URL) => {
		const url = new URL(typeof input === "string" ? input : input instanceof URL ? input.href : input.url, window.location.origin);
		const restPrefix = "/wp-json/clm/v1/";
		const path = url.pathname.startsWith(restPrefix) ? url.pathname.slice(restPrefix.length) : url.pathname;
		let payload: unknown = {};
		if (path === "ui-preferences") {
			payload = { siteDate: "2026-07-15" };
		} else if (path === "groups") {
			payload = { groups: [{ id: 1, label: "Group 1", active: true }] };
		} else if (path === "publisher-records") {
			payload = { records: [] };
		} else if (path === "branch-report") {
			payload = {
				month: 6,
				year: 2026,
				state: "open",
				start: { month: 5, year: 2026 },
				next: { month: 6, year: 2026 },
				numbers: {
					publishers: { reports: 0, bibleStudies: 0, hours: 0 },
					auxiliaryPioneers: { reports: 0, bibleStudies: 0, hours: 0 },
					regularPioneers: { reports: 0, bibleStudies: 0, hours: 0 },
					total: { reports: 0, bibleStudies: 0, hours: 0 },
					lateReports: 0,
					fieldMissionaries: 0,
					notShared: 0,
					creditHours: 0,
					missing: 0,
					activePublishers: 0,
					weekendAttendance: null,
				},
				late: [],
				leftOut: [],
				checkStatus: [],
				missing: [],
				cameLater: [],
				changed: [],
				sentAt: null,
				sentBy: null,
				canMarkSent: true,
				canReopen: false,
				countedReports: [],
			};
		} else if (path === "attendance") {
			payload = { meetings: [] };
		} else if (path === "attendance/service-year") {
			payload = { months: [] };
		} else if (path === "analysis-report") {
			payload = { computed: {}, overrides: {}, values: {} };
		} else if (path === "report-delegates") {
			payload = { delegates: [] };
		} else if (path === "statistics") {
			payload = { serviceYear: 2026, months: [], pioneers: [], auxiliary: [], activity: null };
		}
		return {
			ok: true,
			status: 200,
			headers: new Headers({ "content-type": "application/json" }),
			json: async () => structuredClone(payload),
			text: async () => JSON.stringify(payload),
		} as Response;
	}));

	(window as Window & { CLM_OVERSEER?: Record<string, unknown> }).CLM_OVERSEER = {
		restRoot: `${window.location.origin}/wp-json/clm/v1/`,
		nonce: "test-nonce",
		siteDate: "2026-07-15",
		module: options.module,
		hub: "reports",
		hubTitle: "Reports & Analysis",
		hubTabs: options.hubTabs ?? DEFAULT_REPORTS_HUB_TABS,
		navigation: {
			records: { hub: "reports", page: "clm-overseer-reports", tab: "records" },
			analysis: { hub: "reports", page: "clm-overseer-reports", tab: "analysis" },
			statistics: { hub: "reports", page: "clm-overseer-reports", tab: "statistics" },
		},
		locale: "en_US",
		allowInsecureLocalDevelopment: true,
		canManageCongregationRecords: options.canManageCongregationRecords ?? true,
		uiPreferences: { siteDate: "2026-07-15" },
		user: { id: 1, displayName: "Secretary" },
		caps: {
			clm_access_console: true,
			clm_view_group_members: true,
			clm_manage_group_members: true,
			clm_manage_field_service: true,
		},
	};

	new Function(adminScript)();
	return document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
}

function recordsSubTabButtons(mount: HTMLElement): HTMLButtonElement[] {
	return [...mount.querySelectorAll<HTMLButtonElement>(".clm-records-tabs button")];
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("Reports hub Statistics tab and Congregation Records URL sync", () => {
	it("shows only the top-level Statistics hub tab as active with no recordsTabs bar", async () => {
		const mount = bootReportsHub({
			module: "statistics",
			url: "/wp-admin/admin.php?page=clm-overseer-reports&tab=statistics",
			canManageCongregationRecords: true,
		});

		await vi.waitFor(() => expect(mount.textContent).toContain("Monthly totals"));

		const hubLinks = [...document.querySelectorAll<HTMLAnchorElement>("#clm-overseer-hub-tabs a")];
		expect(hubLinks.map((link) => [link.textContent, link.getAttribute("aria-current")])).toEqual([
			["Congregation Records", null],
			["Analysis", null],
			["Statistics", "page"],
		]);
		expect(mount.querySelector(".clm-records-tabs")).toBeNull();
	});

	it("renders exactly five Congregation Records sub-tabs without a duplicate Statistics button", async () => {
		const mount = bootReportsHub({
			module: "records",
			url: "/wp-admin/admin.php?page=clm-overseer-reports&tab=records",
		});

		await vi.waitFor(() => expect(recordsSubTabButtons(mount)).toHaveLength(5));

		expect(recordsSubTabButtons(mount).map((btn) => btn.textContent)).toEqual([
			"Publisher records (S-21)",
			"Branch report (S-1)",
			"Meeting attendance (S-88)",
			"Analysis report (S-10)",
			"Report for someone else",
		]);
		expect(recordsSubTabButtons(mount).some((btn) => btn.textContent === "Statistics")).toBe(false);
	});

	it("syncs sub-tab switches to the view query parameter and keeps Congregation Records hub tab active", async () => {
		const pushStateSpy = vi.spyOn(window.history, "pushState");
		const mount = bootReportsHub({
			module: "records",
			url: "/wp-admin/admin.php?page=clm-overseer-reports&tab=records",
		});

		await vi.waitFor(() => expect(recordsSubTabButtons(mount)).toHaveLength(5));

		const clickSubTab = (label: string) => {
			const target = recordsSubTabButtons(mount).find((btn) => btn.textContent === label);
			expect(target, `Expected sub-tab "${label}"`).toBeTruthy();
			target!.click();
		};

		clickSubTab("Branch report (S-1)");
		await vi.waitFor(() => expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records&view=branch"));
		await vi.waitFor(() => expect(recordsSubTabButtons(mount).find((b) => b.textContent === "Branch report (S-1)")?.getAttribute("aria-pressed")).toBe("true"));

		clickSubTab("Meeting attendance (S-88)");
		await vi.waitFor(() => expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records&view=attendance"));
		await vi.waitFor(() => expect(recordsSubTabButtons(mount).find((b) => b.textContent === "Meeting attendance (S-88)")?.getAttribute("aria-pressed")).toBe("true"));

		clickSubTab("Analysis report (S-10)");
		await vi.waitFor(() => expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records&view=analysis"));
		await vi.waitFor(() => expect(recordsSubTabButtons(mount).find((b) => b.textContent === "Analysis report (S-10)")?.getAttribute("aria-pressed")).toBe("true"));

		clickSubTab("Report for someone else");
		await vi.waitFor(() => expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records&view=delegates"));
		await vi.waitFor(() => expect(recordsSubTabButtons(mount).find((b) => b.textContent === "Report for someone else")?.getAttribute("aria-pressed")).toBe("true"));

		clickSubTab("Publisher records (S-21)");
		await vi.waitFor(() => expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records&view=publishers"));
		await vi.waitFor(() => expect(recordsSubTabButtons(mount).find((b) => b.textContent === "Publisher records (S-21)")?.getAttribute("aria-pressed")).toBe("true"));

		expect(pushStateSpy).toHaveBeenCalledTimes(5);
		const activeHubTab = document.querySelector<HTMLAnchorElement>('#clm-overseer-hub-tabs a[aria-current="page"]');
		expect(activeHubTab?.getAttribute("data-tab")).toBe("records");
	});

	it("opens Meeting attendance (S-88) directly when loaded with view=attendance", async () => {
		const mount = bootReportsHub({
			module: "records",
			url: "/wp-admin/admin.php?page=clm-overseer-reports&tab=records&view=attendance",
		});

		await vi.waitFor(() => expect(recordsSubTabButtons(mount).find((b) => b.textContent === "Meeting attendance (S-88)")?.getAttribute("aria-pressed")).toBe("true"));
		expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records&view=attendance");
		const fetchedUrls = vi.mocked(fetch).mock.calls.map(([req]) => String(req));
		expect(fetchedUrls.some((url) => url.includes("/attendance"))).toBe(true);
		expect(fetchedUrls.some((url) => url.includes("/publisher-records"))).toBe(false);
	});

	it("falls back safely to publishers for unknown or unauthorized view query parameters", async () => {
		const mountUnknown = bootReportsHub({
			module: "records",
			url: "/wp-admin/admin.php?page=clm-overseer-reports&tab=records&view=statistics",
			canManageCongregationRecords: true,
		});

		await vi.waitFor(() => expect(recordsSubTabButtons(mountUnknown).find((b) => b.textContent === "Publisher records (S-21)")?.getAttribute("aria-pressed")).toBe("true"));
		expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records&view=publishers");

		// Clean up before booting unauthorized group-scoped user.
		document.body.replaceChildren();
		const mountUnauthorized = bootReportsHub({
			module: "records",
			url: "/wp-admin/admin.php?page=clm-overseer-reports&tab=records&view=attendance",
			canManageCongregationRecords: false,
		});

		await vi.waitFor(() => expect(mountUnauthorized.querySelector('select[name="serviceYear"]')).not.toBeNull());
		expect(mountUnauthorized.querySelector(".clm-records-tabs")).toBeNull();
		expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records");
	});

	it("restores previously visited sub-views on browser Back and Forward (popstate)", async () => {
		const mount = bootReportsHub({
			module: "records",
			url: "/wp-admin/admin.php?page=clm-overseer-reports&tab=records",
		});

		await vi.waitFor(() => expect(recordsSubTabButtons(mount)).toHaveLength(5));

		recordsSubTabButtons(mount).find((btn) => btn.textContent === "Branch report (S-1)")!.click();
		await vi.waitFor(() => expect(recordsSubTabButtons(mount).find((b) => b.textContent === "Branch report (S-1)")?.getAttribute("aria-pressed")).toBe("true"));

		recordsSubTabButtons(mount).find((btn) => btn.textContent === "Meeting attendance (S-88)")!.click();
		await vi.waitFor(() => expect(recordsSubTabButtons(mount).find((b) => b.textContent === "Meeting attendance (S-88)")?.getAttribute("aria-pressed")).toBe("true"));

		const pressed = () => recordsSubTabButtons(mount).find((btn) => btn.getAttribute("aria-pressed") === "true")?.textContent;
		window.history.back();
		await vi.waitFor(() => expect(pressed()).toBe("Branch report (S-1)"));
		expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records&view=branch");

		window.history.back();
		await vi.waitFor(() => expect(pressed()).toBe("Publisher records (S-21)"));
		expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records");

		const pushState = vi.spyOn(window.history, "pushState");
		window.history.go(2);
		await vi.waitFor(() => expect(pressed()).toBe("Meeting attendance (S-88)"));
		expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records&view=attendance");
		expect(pushState).not.toHaveBeenCalled();
	});

	it("keeps the other values of the address, and adds no entry when the open page is loaded again", async () => {
		const mount = bootReportsHub({
			module: "records",
			url: "/wp-admin/admin.php?page=clm-overseer-reports&tab=records&group=3#top",
		});
		await vi.waitFor(() => expect(recordsSubTabButtons(mount)).toHaveLength(5));
		const pushState = vi.spyOn(window.history, "pushState");
		const lists = () => vi.mocked(fetch).mock.calls.filter(([req]) => String(req).includes("/publisher-records")).length;
		recordsSubTabButtons(mount)[0].click();
		await vi.waitFor(() => expect(lists()).toBe(2));
		await vi.waitFor(() => expect(recordsSubTabButtons(mount)).toHaveLength(5));
		expect(pushState).not.toHaveBeenCalled();

		recordsSubTabButtons(mount)[1].click();
		expect(window.location.search + window.location.hash).toBe("?page=clm-overseer-reports&tab=records&group=3&view=branch#top");
		await vi.waitFor(() => expect(recordsSubTabButtons(mount)[1]?.getAttribute("aria-pressed")).toBe("true"));
	});

	it("shows the page of the address when Back is pressed while the next page is still loading", async () => {
		const mount = bootReportsHub({
			module: "records",
			url: "/wp-admin/admin.php?page=clm-overseer-reports&tab=records",
		});
		await vi.waitFor(() => expect(recordsSubTabButtons(mount)).toHaveLength(5));

		const answerNow = vi.mocked(fetch).getMockImplementation()!;
		let answerLate: (() => void) | null = null;
		vi.mocked(fetch).mockImplementation(async (input, init) => {
			if (String(input).includes("/analysis-report")) await new Promise<void>((resolve) => { answerLate = resolve; });
			return answerNow(input, init);
		});
		recordsSubTabButtons(mount).find((btn) => btn.textContent === "Analysis report (S-10)")!.click();
		await vi.waitFor(() => expect(answerLate).not.toBeNull());
		const left = new Promise((resolve) => window.addEventListener("popstate", resolve, { once: true }));
		window.history.back();
		await left;
		answerLate!();
		await vi.waitFor(() => expect(mount.querySelector('input[name="recordsSearch"]')).not.toBeNull());
		await new Promise((resolve) => setTimeout(resolve, 20));
		expect(recordsSubTabButtons(mount)[0].getAttribute("aria-pressed")).toBe("true");
		expect(window.location.search).toBe("?page=clm-overseer-reports&tab=records");
	});
});
