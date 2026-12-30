import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

type MapView = { center: { lat: number; lng: number }; zoom: number };
type StartingView = { lat: number; lng: number; zoom: number } | null;
type CapturedRequest = { path: string; method: string; body: Record<string, unknown> | null };
type TerritoryMapBootstrap = { defaultView: MapView; defaultViewFiltered: boolean };

const worldView: MapView = { center: { lat: 0, lng: 0 }, zoom: 2 };

const response = (data: unknown, status = 200): Response => ({
	ok: status < 400,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

function settingsData(territoryMapDefaultView: StartingView): Record<string, unknown> {
	return {
		congregationName: "Example Congregation",
		circuitOverseerName: "",
		hallCongregations: [],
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
		territoryMapDefaultView,
	};
}

async function startSettings(
	saved: StartingView,
	territoryMap: TerritoryMapBootstrap,
	options: { failSave?: boolean } = {},
): Promise<{ mount: HTMLElement; requests: CapturedRequest[]; bootstrap: { territoryMap: TerritoryMapBootstrap } }> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="settings"></div>';
	const bootstrap = {
		restRoot: "https://example.test/wp-json/clm/v1/",
		nonce: "test-nonce",
		module: "settings",
		locale: "en_ZA",
		caps: { clm_manage_security: true },
		user: { id: 7, displayName: "Test Overseer" },
		congregationProfile: { territoryMapDefaultView: saved },
		congregationProfileReadable: true,
		territoryMap,
	};
	Object.assign(window, { CLM_OVERSEER: bootstrap });

	let stored = settingsData(saved);
	const requests: CapturedRequest[] = [];
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || (request instanceof Request ? request.method : "GET")).toUpperCase();
		const rawBody = typeof init?.body === "string" ? init.body : "";
		const body = rawBody ? JSON.parse(rawBody) as Record<string, unknown> : null;
		requests.push({ path, method, body });
		if (path === "ui-preferences") {
			return response({ siteDate: "2026-11-04", scheduleArchivedMonths: [], showPreviousMonthInline: false });
		}
		if (path === "settings" && method === "GET") return response(stored);
		if (path === "settings" && method === "PUT") {
			if (options.failSave) {
				return response({ code: "clm_internal_error", message: "The request could not be completed.", data: { status: 500 } }, 500);
			}
			stored = { ...stored, ...(body || {}) };
			return response(stored);
		}
		throw new Error(`Unexpected request: ${method} ${url.href}`);
	}));

	window.eval(adminScript);
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app");
	if (!mount) throw new Error("The admin mount was not rendered.");
	await vi.waitFor(() => expect(mount.querySelector('input[name="territoryMapLatitude"]')).not.toBeNull());
	return { mount, requests, bootstrap };
}

function setValue(mount: HTMLElement, name: string, value: string): void {
	const element = mount.querySelector<HTMLInputElement>(`input[name="${name}"]`);
	if (!element) throw new Error(`Input not found: ${name}`);
	element.value = value;
}

function inputValue(mount: HTMLElement, name: string): string {
	return mount.querySelector<HTMLInputElement>(`input[name="${name}"]`)?.value ?? "";
}

function save(mount: HTMLElement): void {
	const form = mount.querySelector<HTMLFormElement>('form input[name="territoryMapLatitude"]')?.form;
	if (!form) throw new Error("The settings form was not rendered.");
	form.requestSubmit();
}

const settingsPuts = (requests: CapturedRequest[]) => requests.filter((request) => request.path === "settings" && request.method === "PUT");

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("territory map starting view setting", () => {
	it("starts blank for a new congregation and saves a chosen view that the map uses at once", async () => {
		const { mount, requests, bootstrap } = await startSettings(null, { defaultView: worldView, defaultViewFiltered: false });

		expect(inputValue(mount, "territoryMapLatitude")).toBe("");
		expect(inputValue(mount, "territoryMapLongitude")).toBe("");
		expect(inputValue(mount, "territoryMapZoom")).toBe("13");
		expect(mount.textContent).not.toContain("A site filter can change");

		setValue(mount, "territoryMapLatitude", "-33.9249");
		setValue(mount, "territoryMapLongitude", "18.4241");
		setValue(mount, "territoryMapZoom", "14");
		save(mount);

		await vi.waitFor(() => expect(settingsPuts(requests)).toHaveLength(1));
		expect(settingsPuts(requests)[0].body?.territoryMapDefaultView).toEqual({ lat: -33.9249, lng: 18.4241, zoom: 14 });
		await vi.waitFor(() => expect(bootstrap.territoryMap.defaultView).toEqual({ center: { lat: -33.9249, lng: 18.4241 }, zoom: 14 }));
		// The Save settings button is at the foot of a long page and the notice
		// is at its head, so the notice takes focus to scroll into view.
		// Assert on the focused element itself: with nothing focused, jsdom reports
		// document.body, whose text also contains the notice.
		await vi.waitFor(() => {
			const focused = document.activeElement;
			expect(focused).not.toBe(document.body);
			expect(focused?.getAttribute("role")).toBe("status");
			expect(focused?.textContent).toContain("Settings saved.");
		});
	});

	it("brings a failed save's message into view instead of leaving it above the page", async () => {
		const { mount, requests } = await startSettings(null, { defaultView: worldView, defaultViewFiltered: false }, { failSave: true });

		setValue(mount, "territoryMapLatitude", "-29.8255");
		setValue(mount, "territoryMapLongitude", "10.846");
		save(mount);

		await vi.waitFor(() => expect(settingsPuts(requests)).toHaveLength(1));
		await vi.waitFor(() => expect(document.activeElement?.getAttribute("role")).toBe("alert"));
		expect(document.activeElement?.textContent).toContain("The request could not be completed.");
		expect(inputValue(mount, "territoryMapLatitude")).toBe("-29.8255");
	});

	it("clears a saved view back to the world view when both coordinates are emptied", async () => {
		const saved = { lat: 51.5072, lng: -0.1276, zoom: 12 };
		const { mount, requests, bootstrap } = await startSettings(saved, {
			defaultView: { center: { lat: saved.lat, lng: saved.lng }, zoom: saved.zoom },
			defaultViewFiltered: false,
		});

		expect(inputValue(mount, "territoryMapLatitude")).toBe("51.5072");
		expect(inputValue(mount, "territoryMapLongitude")).toBe("-0.1276");
		expect(inputValue(mount, "territoryMapZoom")).toBe("12");

		setValue(mount, "territoryMapLatitude", "");
		setValue(mount, "territoryMapLongitude", "");
		save(mount);

		await vi.waitFor(() => expect(settingsPuts(requests)).toHaveLength(1));
		expect(settingsPuts(requests)[0].body).toHaveProperty("territoryMapDefaultView", null);
		await vi.waitFor(() => expect(bootstrap.territoryMap.defaultView).toEqual(worldView));
	});

	it("keeps the server's starting view on page load instead of recomputing it", async () => {
		const serverView = { center: { lat: 12.5, lng: -70 }, zoom: 9 };
		const { bootstrap } = await startSettings(null, { defaultView: serverView, defaultViewFiltered: false });

		expect(bootstrap.territoryMap.defaultView).toEqual(serverView);
	});

	it("refuses a half-entered view instead of saving a guess", async () => {
		const { mount, requests } = await startSettings(null, { defaultView: worldView, defaultViewFiltered: false });

		setValue(mount, "territoryMapLatitude", "-1.2921");
		save(mount);

		await vi.waitFor(() => expect(document.body.textContent).toContain("Enter both a latitude and a longitude"));
		expect(settingsPuts(requests)).toHaveLength(0);
		expect(document.activeElement?.getAttribute("name")).toBe("territoryMapLongitude");
	});

	it("says when a site filter overrides the view and leaves the filtered view in place after saving", async () => {
		const filtered = { center: { lat: 40.7128, lng: -74.006 }, zoom: 11 };
		const { mount, requests, bootstrap } = await startSettings(null, { defaultView: filtered, defaultViewFiltered: true });

		expect(mount.textContent).toContain("A site filter can change the territory map starting view");
		expect(bootstrap.territoryMap.defaultView).toEqual(filtered);

		setValue(mount, "territoryMapLatitude", "6.5244");
		setValue(mount, "territoryMapLongitude", "3.3792");
		save(mount);

		await vi.waitFor(() => expect(settingsPuts(requests)).toHaveLength(1));
		await vi.waitFor(() => expect(document.body.textContent).toContain("Settings saved."));
		expect(bootstrap.territoryMap.defaultView).toEqual(filtered);
	});

	it("says a cancelling event type is the default, and the rule for events without a choice of their own", async () => {
		const { mount } = await startSettings(null, { defaultView: worldView, defaultViewFiltered: false });
		const legend = [...mount.querySelectorAll("legend")]
			.find((node) => node.textContent === "Event types that cancel both meetings by default");
		const fieldset = legend?.closest("fieldset");
		expect(fieldset?.textContent).toContain("a selected type cancels both meetings of the Monday–Sunday week, even for a one-day event.");
		expect(fieldset?.querySelector('input[name="cancelEventMemorial"]')).not.toBeNull();
	});
});
