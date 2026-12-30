import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);
const fixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-hall-duties-v2.json"), "utf8"));

type CapturedRequest = { path: string; method: string; body: Record<string, unknown> | null };

const response = (data: unknown, status = 200): Response => ({
	ok: status < 400,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

function settingsData(hallCongregations: Array<{ id: number; name: string }>): Record<string, unknown> {
	return {
		congregationName: "Riverside Demo Congregation",
		circuitOverseerName: "",
		hallCongregations,
		midweekMeetingDay: "thursday",
		circuitVisitMeetingDay: "tuesday",
		weekendMeetingDay: "sunday",
		midweekStartTime: "19:00",
		defaultCountry: "",
		serviceCartDay: "saturday",
		territoryServiceYearStartMonth: 9,
		cancellingEventTypes: ["assembly", "convention"],
		talkReminderLeadDays: [7, 1],
		supportDigestLeadDays: 7,
		supportDigestHour: 6,
		supportDigestEnabled: false,
		supportDigestRecipientUserId: 0,
		supportDigestRecipients: [],
		supportDigestSections: ["security", "sound"],
		supportDigestMailReady: true,
		supportRoles: {},
		supportSectionLabels: { security: "Security", sound: "Microphones & Sound" },
		serviceScheduleKinds: {},
		partTypeMinRatings: {},
		chairmanOrder: [],
		cbsConductorOrder: [],
		assignmentRotationCandidates: [],
		assignmentRotationRevision: "a".repeat(64),
		scheduleArchivedMonths: [],
		emergencyConsentVersion: "2026-01",
		participantRetentionDays: 365,
		auditRetentionDays: 365,
		mailMetadataRetentionDays: 90,
		inviteRetentionDays: 14,
		importMetadataRetentionDays: 30,
		keyConfigured: true,
		territoryMapDefaultView: null,
	};
}

function start(module: string, caps: Record<string, boolean>, handle: (path: string, method: string, body: Record<string, unknown> | null) => Response): CapturedRequest[] {
	document.body.innerHTML = `<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="${module}"></div>`;
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module,
			locale: "en_ZA",
			caps,
			user: { id: 7, displayName: "Test Coordinator" },
			congregationProfile: {},
			congregationProfileReadable: true,
			territoryMap: { defaultView: { center: { lat: 0, lng: 0 }, zoom: 2 }, defaultViewFiltered: false },
		},
	});
	const requests: CapturedRequest[] = [];
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "") + url.search;
		const method = String(init?.method || "GET").toUpperCase();
		const rawBody = typeof init?.body === "string" ? init.body : "";
		const body = rawBody ? JSON.parse(rawBody) as Record<string, unknown> : null;
		requests.push({ path, method, body });
		if (path === "ui-preferences") return response({ siteDate: "2026-10-14", scheduleArchivedMonths: [], showPreviousMonthInline: false });
		return handle(path, method, body);
	}));
	window.eval(adminScript);
	return requests;
}

const mountNode = (): HTMLElement => {
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app");
	if (!mount) throw new Error("The admin mount was not rendered.");
	return mount;
};

const buttonNamed = (mount: HTMLElement, text: string): HTMLButtonElement => {
	const found = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((button) => button.textContent === text);
	if (!found) throw new Error(`Button not found: ${text}`);
	return found;
};

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("Settings: other congregations at the Kingdom Hall", () => {
	it("keeps each congregation's ID, adds new ones without one, and stops at four", async () => {
		let stored = settingsData([{ id: 1, name: "Lakeside Demo Congregation" }]);
		const requests = start("settings", { clm_manage_security: true }, (path, method, body) => {
			if (path === "settings" && method === "GET") return response(stored);
			if (path === "settings" && method === "PUT") {
				stored = { ...stored, ...(body || {}) };
				return response(stored);
			}
			throw new Error(`Unexpected request: ${method} ${path}`);
		});
		const mount = mountNode();
		await vi.waitFor(() => expect(mount.querySelector(".clm-hall-congregation")).not.toBeNull());

		const names = () => [...mount.querySelectorAll<HTMLInputElement>("[data-hall-congregation-name]")];
		expect(names().map((input) => input.value)).toEqual(["Lakeside Demo Congregation"]);
		expect(names()[0].getAttribute("aria-label")).toBe("Other congregation 1");
		names()[0].value = "  Lakeside Congregation ";
		const add = buttonNamed(mount, "Add a congregation");
		add.click();
		names()[1].value = "Hillview Demo Congregation";
		add.click();
		add.click();
		expect(names()).toHaveLength(4);
		expect(add.disabled).toBe(true);
		// A blank new row is left out of the save.
		names()[3].value = "Valley Demo Congregation";

		const form = names()[0].form;
		if (!form) throw new Error("The settings form was not rendered.");
		form.requestSubmit();
		await vi.waitFor(() => expect(requests.some((request) => request.path === "settings" && request.method === "PUT")).toBe(true));
		const put = requests.find((request) => request.path === "settings" && request.method === "PUT");
		expect(put?.body?.hallCongregations).toEqual([
			{ id: 1, name: "Lakeside Congregation" },
			{ id: null, name: "Hillview Demo Congregation" },
			{ id: null, name: "Valley Demo Congregation" },
		]);
		expect(put?.body).not.toHaveProperty("hallSharedCongregation");
	});

	it("leaves an unchanged list out of the save, so another administrator's change stays", async () => {
		const stored = settingsData([{ id: 1, name: "Lakeside Demo Congregation" }]);
		const requests = start("settings", { clm_manage_security: true }, (path, method) => {
			if (path === "settings" && method === "GET") return response(stored);
			if (path === "settings" && method === "PUT") return response(stored);
			throw new Error(`Unexpected request: ${method} ${path}`);
		});
		const mount = mountNode();
		await vi.waitFor(() => expect(mount.querySelector(".clm-hall-congregation")).not.toBeNull());
		const name = mount.querySelector<HTMLInputElement>("[data-hall-congregation-name]");
		const form = name?.form;
		if (!name || !form) throw new Error("The settings form was not rendered.");

		// A listed congregation with its name cleared is not taken as a removal.
		name.value = " ";
		form.requestSubmit();
		await vi.waitFor(() => expect(document.body.textContent).toContain("Give each congregation at the Kingdom Hall a name, or remove it."));
		expect(requests.some((request) => request.method === "PUT")).toBe(false);

		name.value = "Lakeside Demo Congregation";
		form.requestSubmit();
		await vi.waitFor(() => expect(requests.some((request) => request.path === "settings" && request.method === "PUT")).toBe(true));
		expect(requests.find((request) => request.method === "PUT")?.body).not.toHaveProperty("hallCongregations");
	});
});

describe("Settings: unsaved changes", () => {
	const leavingIsAllowed = () => window.dispatchEvent(new Event("beforeunload", { cancelable: true }));

	it("warns before leaving after an edit, and stops warning once saved", async () => {
		const stored = settingsData([]);
		start("settings", { clm_manage_security: true }, (path) => {
			if (path === "settings") return response(stored);
			throw new Error(`Unexpected request: ${path}`);
		});
		const mount = mountNode();
		await vi.waitFor(() => expect(mount.querySelector('input[name="congregationName"]')).not.toBeNull());
		expect(leavingIsAllowed()).toBe(true);
		const name = mount.querySelector<HTMLInputElement>('input[name="congregationName"]') as HTMLInputElement;
		name.value = "Riverside";
		name.dispatchEvent(new Event("input", { bubbles: true }));
		expect(leavingIsAllowed()).toBe(false);
		name.form?.requestSubmit();
		await vi.waitFor(() => expect(leavingIsAllowed()).toBe(true));
	});

	it("leaves the rotation editors to their own autosave flag", async () => {
		const stored = settingsData([]);
		start("settings", { clm_manage_security: true }, (path) => {
			if (path === "settings") return response(stored);
			throw new Error(`Unexpected request: ${path}`);
		});
		const mount = mountNode();
		await vi.waitFor(() => expect(mount.querySelector('select[name="chairmanOrderCandidate"]')).not.toBeNull());
		const candidate = mount.querySelector<HTMLSelectElement>('select[name="chairmanOrderCandidate"]') as HTMLSelectElement;
		candidate.dispatchEvent(new Event("change", { bubbles: true }));
		// Choosing a name without adding it changes no order, so nothing is unsaved.
		expect(leavingIsAllowed()).toBe(true);
	});
});

describe("Hall Cleaning in WordPress", () => {
	const plan = (viewLink: { url: string; createdAt: string } | null, canManageViewLink: boolean) => {
		// WordPress's own route sends no device fields.
		const rest: Record<string, unknown> = { ...fixture.plan };
		delete rest.canEdit;
		delete rest.ownGroupId;
		return { ...rest, viewLink, canManageViewLink };
	};

	it("offers groups and the hall's congregations, and saves a congregation week as its ID", async () => {
		const requests = start("hall-duties", { clm_access_console: true }, (path, method) => {
			if (path.startsWith("hall-duties") && method === "GET" && !path.startsWith("hall-duties/")) return response(plan(null, false));
			if (path === "hall-duties" && method === "PUT") return response({ saved: 1 });
			throw new Error(`Unexpected request: ${method} ${path}`);
		});
		const mount = mountNode();
		await vi.waitFor(() => expect(mount.querySelector('select[name="gardening-2026-11-02"]')).not.toBeNull());

		const gardening = mount.querySelector<HTMLSelectElement>('select[name="gardening-2026-11-02"]');
		if (!gardening) throw new Error("No gardening select.");
		expect([...gardening.options].map((option) => [option.value, option.textContent])).toEqual([
			["", "Not planned"],
			["1", "Group 1"],
			["2", "Group 2"],
			["c:1", "Lakeside Demo Congregation"],
			["c:2", "Hillview Demo Congregation"],
		]);
		// Saved weeks show who has them; a closed group stays while chosen.
		expect(mount.querySelector<HTMLSelectElement>('select[name="gardening-2026-10-12"]')?.value).toBe("c:1");
		expect(mount.querySelector<HTMLSelectElement>('select[name="cleaning-2026-10-26"]')?.selectedOptions[0]?.textContent).toBe("Old group (closed)");
		// The view-only link is off, and only the Coordinator can turn it on.
		expect(mount.textContent).toContain("The link is off. The Coordinator can turn it on.");

		gardening.value = "c:2";
		gardening.dispatchEvent(new Event("change"));
		const cleaning = mount.querySelector<HTMLSelectElement>('select[name="cleaning-2026-11-02"]');
		if (!cleaning) throw new Error("No cleaning select.");
		cleaning.value = "2";
		buttonNamed(mount, "Save changes").click();
		await vi.waitFor(() => expect(requests.some((request) => request.method === "PUT")).toBe(true));
		expect(requests.find((request) => request.method === "PUT")?.body).toEqual({ weeks: [fixture.save.weeks[0]] });
	});

	it("fills unplanned weeks with a pattern of turns", async () => {
		const requests = start("hall-duties", { clm_access_console: true }, (path, method) => {
			if (method === "GET" && !path.startsWith("hall-duties/")) return response(plan(null, false));
			if (path === "hall-duties/fill" && method === "POST") return response({ filled: fixture.fill.filled });
			throw new Error(`Unexpected request: ${method} ${path}`);
		});
		const mount = mountNode();
		await vi.waitFor(() => expect(mount.querySelector('select[name="rotationFrom"]')).not.toBeNull());
		const from = mount.querySelector<HTMLSelectElement>('select[name="rotationFrom"]');
		// It starts at the first week with a duty nobody planned.
		expect(from?.value).toBe("2026-10-26");
		const weeks = mount.querySelector<HTMLInputElement>('input[name="rotationWeeks"]');
		if (!weeks) throw new Error("No weeks input.");
		weeks.value = "4";
		const first = mount.querySelector<HTMLSelectElement>('select[name="rotationStep1"]');
		const second = mount.querySelector<HTMLSelectElement>('select[name="rotationStep2"]');
		if (!first || !second) throw new Error("No pattern selects.");
		first.value = "2";
		second.value = "c:1";
		buttonNamed(mount, "Fill unplanned weeks").click();
		await vi.waitFor(() => expect(requests.some((request) => request.path === "hall-duties/fill")).toBe(true));
		expect(requests.find((request) => request.path === "hall-duties/fill")?.body).toEqual(fixture.fill.request);
	});

	it("lets the Coordinator turn the view-only link on, renew it and turn it off", async () => {
		let link: { url: string; createdAt: string } | null = null;
		const url = `https://example.test/clm/hall-rota/#k=${fixture.view.request.key}`;
		const requests = start("hall-duties", { clm_access_console: true, clm_manage_support_roster: true }, (path, method) => {
			if (method === "GET" && !path.startsWith("hall-duties/")) return response(plan(link, true));
			if (path === "hall-duties/view-link" && method === "POST") {
				link = { url, createdAt: "2026-10-14 08:00:00" };
				return response(link);
			}
			if (path === "hall-duties/view-link" && method === "DELETE") {
				link = null;
				return response({ viewLink: null });
			}
			throw new Error(`Unexpected request: ${method} ${path}`);
		});
		const mount = mountNode();
		await vi.waitFor(() => expect(() => buttonNamed(mount, "Turn on the view-only link")).not.toThrow());
		buttonNamed(mount, "Turn on the view-only link").click();
		await vi.waitFor(() => expect(mount.querySelector<HTMLInputElement>('input[aria-label="View-only link"]')?.value).toBe(url));
		buttonNamed(mount, "Renew link").click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		buttonNamed(document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!, "Renew link").click();
		await vi.waitFor(() => expect(requests.filter((request) => request.path === "hall-duties/view-link" && request.method === "POST")).toHaveLength(2));
		await vi.waitFor(() => expect(() => buttonNamed(mount, "Turn off")).not.toThrow());
		buttonNamed(mount, "Turn off").click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		buttonNamed(document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!, "Turn off link").click();
		await vi.waitFor(() => expect(requests.some((request) => request.method === "DELETE")).toBe(true));
		await vi.waitFor(() => expect(() => buttonNamed(mount, "Turn on the view-only link")).not.toThrow());
	});
});
