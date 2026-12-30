import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

interface HubBootOptions {
	module?: string;
	hub?: string;
	hubTitle?: string;
	hubTabs?: Array<{ key: string; label: string; page: string }>;
	navigation?: Record<string, { hub: string; page: string; tab: string }>;
	caps?: Record<string, boolean>;
	url?: string;
	apiHandler?: (path: string, init?: RequestInit) => unknown;
}

function bootAdminConsole(options: HubBootOptions = {}): HTMLElement {
	const moduleKey = options.module ?? "dashboard";
	window.history.replaceState({}, "", options.url ?? "/wp-admin/admin.php?page=clm-overseer");
	document.body.innerHTML = `<div class="wrap clm-overseer-wrap"><h1>${options.hubTitle ?? "Overview"}</h1><p class="clm-js-required">Loading…</p><div id="clm-overseer-app" data-module="${moduleKey}"></div><div id="clm-overseer-announcer" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></div></div>`;

	const apiHandler = options.apiHandler ?? ((path: string) => {
		if (path === "me") {
			return {
				groups: [{ id: 1, label: "Group 1" }],
				stats: { participants: 42, weeks: 6, privacyRequests: 2, talks: 4, territoriesInProgress: 5 },
			};
		}
		if (path === "territories") {
			return {
				territories: [{
					id: "t-1",
					number: 1,
					locality: "Oakridge North",
					status: "active",
					isException: false,
					allocationType: "service_group",
					allocationGroupId: 1,
					allocationPurpose: "field_service",
					boundariesDrawn: true,
				}],
			};
		}
		if (path.startsWith("territories/overview")) {
			return {
				today: "2026-08-04",
				serviceYear: "2026",
				stats: { active: 1, inProgress: 1, needsAttention: 0, dueSoon: 0, coveredThisServiceYear: 0, coverageEligible: 1, coveragePercent: 0, exceptions: 0 },
				territories: [{ territory: { id: "t-1", number: 1, locality: "Oakridge North", status: "active" }, status: "never-worked", isCurrentlyAssigned: false, coverageEligible: true }],
				recentlyCompleted: [],
			};
		}
		if (path === "territory-assignments") return { assignments: [] };
		if (path === "territory-boundaries") return { boundaries: [] };
		if (path === "groups") return { groups: [{ id: 1, label: "Group 1", active: true }] };
		if (path === "territories/overseers") return { overseers: [{ id: 10, displayName: "R. Kim" }] };
		if (path.startsWith("territory-allocation-cycles")) return { cycles: [], pagination: { historyOffset: 0, historyReturned: 0, historyTotal: 0, historyHasMore: false } };
		if (path.startsWith("territory-requests")) return { requests: [{ id: "req-1", territoryId: "t-1", territoryNumber: 1, territoryLocality: "Oakridge North", groupId: 1, status: "open", note: "Needed for weekend", createdAt: "2026-08-01 00:00:00" }] };
		if (path === "ui-preferences") return { fieldServiceMonth: 7, fieldServiceYear: 2026 };
		if (path.startsWith("field-service")) {
			return {
				reports: [{
					participantId: "p-1",
					groupId: 1,
					firstName: "A.",
					lastName: "Publisher",
					ministry: false,
					bibleStudies: 0,
					hours: null,
					pioneerAux: false,
					remarks: "",
				}],
			};
		}
		if (path.startsWith("field-service-meetings")) return { meetings: [], groups: [{ id: 1, label: "Group 1", active: true }], conductors: [], today: "2026-08-04" };
		if (path === "privacy-notice") return { notice: { enabled: false, revision: 0, text: "", buttonLabel: "I have read this" }, counts: { read: 0, notRead: 0, total: 0 }, publishers: [], canSave: true };
		if (path === "audit") return { logs: [] };
		return {};
	});

	vi.stubGlobal("fetch", vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
		const url = new URL(typeof input === "string" ? input : input instanceof URL ? input.href : input.url, window.location.origin);
		const restPrefix = "/wp-json/clm/v1/";
		const path = url.pathname.startsWith(restPrefix)
			? `${url.pathname.slice(restPrefix.length)}${url.search}`
			: url.pathname;
		const payload = apiHandler(path, init);
		return {
			ok: true,
			status: 200,
			headers: new Headers({ "content-type": "application/json" }),
			json: async () => payload,
			text: async () => JSON.stringify(payload),
		} as Response;
	}));

	(window as Window & { CLM_OVERSEER?: Record<string, unknown> }).CLM_OVERSEER = {
		restRoot: `${window.location.origin}/wp-json/clm/v1/`,
		nonce: "test-nonce",
		siteDate: "2026-08-04",
		module: moduleKey,
		hub: options.hub ?? moduleKey,
		hubTitle: options.hubTitle ?? "Overview",
		hubTabs: options.hubTabs ?? [],
		navigation: options.navigation ?? {},
		locale: "en_US",
		allowInsecureLocalDevelopment: true,
		user: { id: 1, displayName: "Coordinator" },
		caps: options.caps ?? {
			clm_access_console: true,
			clm_manage_territories: true,
			clm_manage_field_service: true,
			clm_manage_security: true,
			clm_view_audit: true,
		},
		territoryMap: { tileUrl: "", roadLookupEnabled: false, exportCardLimit: 50, defaultView: { center: { lat: 0, lng: 0 }, zoom: 2 } },
	};

	new Function(adminScript)();
	return document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("domain hubs navigation and territory admin UX", () => {
	it("renders Overview stat cards as links when authorized and read-only divs when unauthorized", async () => {
		const mount = bootAdminConsole({
			module: "dashboard",
			hub: "dashboard",
			hubTitle: "Overview",
			navigation: {
				groups: { hub: "people", page: "clm-overseer-people", tab: "groups" },
				participants: { hub: "people", page: "clm-overseer-people", tab: "participants" },
				settings: { hub: "privacy", page: "clm-overseer-privacy", tab: "settings" },
				"territory-dashboard": { hub: "territories", page: "clm-overseer-territories", tab: "territory-dashboard" },
			},
		});

		await vi.waitFor(() => expect(mount.textContent).toContain("Your groups"));

		const links = [...mount.querySelectorAll<HTMLAnchorElement>("a.clm-stat-card-link")];
		expect(links.map((link) => link.getAttribute("href"))).toEqual([
			"?page=clm-overseer-people&tab=groups",
			"?page=clm-overseer-people&tab=participants",
			"?page=clm-overseer-privacy&tab=settings",
			"?page=clm-overseer-territories&tab=territory-dashboard",
		]);
		// Upcoming weeks and Upcoming talks are not in navigation -> remain read-only divs.
		const readOnlyCards = [...mount.querySelectorAll<HTMLElement>("div.clm-grid > div.clm-card")];
		expect(readOnlyCards).toHaveLength(2);
		expect(readOnlyCards.map((card) => card.textContent)).toEqual([
			expect.stringContaining("Upcoming weeks"),
			expect.stringContaining("Upcoming talks"),
		]);
	});

	it("renders hub tabs as ordinary links that mark the current page", async () => {
		const mount = bootAdminConsole({
			module: "territory-dashboard",
			hub: "territories",
			hubTitle: "Territories",
			hubTabs: [
				{ key: "territory-dashboard", label: "Dashboard", page: "clm-overseer-territories" },
				{ key: "territories", label: "Admin", page: "clm-overseer-territories" },
			],
		});

		await vi.waitFor(() => expect(mount.textContent).toContain("Needs attention"));

		const tabBar = document.querySelector<HTMLElement>("nav#clm-overseer-hub-tabs")!;
		expect(tabBar.getAttribute("aria-label")).toBe("Territories sections");
		expect([...tabBar.querySelectorAll("a")].map((link) => [link.textContent, link.getAttribute("href"), link.getAttribute("aria-current")])).toEqual([
			["Dashboard", "?page=clm-overseer-territories&tab=territory-dashboard", "page"],
			["Admin", "?page=clm-overseer-territories&tab=territories", null],
		]);
	});

	it("asks once, through the browser's leave warning, before a tab discards unsaved Field Service monthly reports", async () => {
		const confirmSpy = vi.spyOn(window, "confirm").mockReturnValue(false);
		const mount = bootAdminConsole({
			module: "field-service",
			hub: "field-service",
			hubTitle: "Field Service",
			hubTabs: [
				{ key: "field-service", label: "Monthly Reports", page: "clm-overseer-field-service" },
				{ key: "field-service-meetings", label: "Meetings", page: "clm-overseer-field-service" },
			],
		});

		await vi.waitFor(() => expect(mount.querySelector('input[name="r0_remarks"]')).not.toBeNull());
		const meetingsTab = document.querySelector<HTMLAnchorElement>('#clm-overseer-hub-tabs a[data-tab="field-service-meetings"]')!;
		const follow = () => {
			const click = new MouseEvent("click", { bubbles: true, cancelable: true });
			// jsdom cannot navigate, so stop it after the console has had its say.
			let blocked = false;
			document.addEventListener("click", (event) => { blocked = event.defaultPrevented; event.preventDefault(); }, { once: true });
			meetingsTab.dispatchEvent(click);
			return !blocked;
		};

		const leavingIsAllowed = () => window.dispatchEvent(new Event("beforeunload", { cancelable: true }));
		expect(follow()).toBe(true);
		expect(leavingIsAllowed()).toBe(true);
		expect(confirmSpy).not.toHaveBeenCalled();

		const remarks = mount.querySelector<HTMLInputElement>('input[name="r0_remarks"]')!;
		remarks.value = "Draft remark";
		remarks.dispatchEvent(new Event("input", { bubbles: true }));

		// A hub tab is a full page load, so the leave warning is the one question. The tab adds
		// no question of its own, or the person would be asked twice.
		expect(follow()).toBe(true);
		expect(confirmSpy).not.toHaveBeenCalled();
		expect(document.querySelector('[role="alertdialog"]')).toBeNull();
		expect(leavingIsAllowed()).toBe(false);
	});

	it("splits Territory Admin into focused sub-tabs and separates group responsibility from handover in Assign or issue", async () => {
		const mount = bootAdminConsole({
			module: "territories",
			hub: "territories",
			hubTitle: "Territories",
			url: "/wp-admin/admin.php?page=clm-overseer-territories&tab=territories",
			hubTabs: [
				{ key: "territory-dashboard", label: "Dashboard", page: "clm-overseer-territories" },
				{ key: "territories", label: "Admin", page: "clm-overseer-territories" },
			],
		});

		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());

		// Default Inventory sub-tab shows Territories table and hides Card requests / History / Boundary.
		expect(mount.querySelector("#clm-territory-requests-heading")).toBeNull();
		expect(mount.querySelector("#clm-territory-history-heading")).toBeNull();
		expect(mount.querySelector("#clm-territory-boundary-heading")).toBeNull();

		// Unified Assign or issue dropdown separates Group responsibility and Field Service handover.
		const toggle = mount.querySelector<HTMLButtonElement>(".clm-territory-action-toggle");
		expect(toggle?.textContent).toContain("Assign or issue");
		expect(toggle?.getAttribute("aria-expanded")).toBe("false");
		toggle?.click();
		expect(toggle?.getAttribute("aria-expanded")).toBe("true");
		const items = [...mount.querySelectorAll<HTMLButtonElement>('[role="menuitem"]')];
		expect(items.map((item) => item.querySelector(".clm-territory-action-item-title")?.textContent)).toEqual([
			"Set group responsibility",
			"Record Field Service handover",
		]);
		items[1]?.click();
		const issueDialog = document.querySelector(".clm-dialog");
		expect(issueDialog).not.toBeNull();
		expect(issueDialog?.textContent).toContain("Issue territory");
		// Closing the dialog puts the keyboard back on the menu button, not on the page body.
		issueDialog?.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
		expect(document.activeElement).toBe(toggle);

		// Tab leaves the open menu instead of stranding it open.
		toggle?.click();
		items[0]?.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", bubbles: true }));
		expect(toggle?.getAttribute("aria-expanded")).toBe("false");

		// Switch to Card requests sub-tab (shows badge count 1).
		const subTabs = [...mount.querySelectorAll<HTMLButtonElement>(".clm-territory-subtab")];
		const requestsSubTab = subTabs.find((button) => button.textContent?.includes("Card requests"));
		expect(requestsSubTab?.querySelector(".clm-territory-subtab-count")?.textContent).toBe("1");
		requestsSubTab?.click();
		expect(mount.querySelector("#clm-territory-requests-heading")).not.toBeNull();
		expect(mount.querySelector("#clm-territory-list-heading")).toBeNull();
	});
});
