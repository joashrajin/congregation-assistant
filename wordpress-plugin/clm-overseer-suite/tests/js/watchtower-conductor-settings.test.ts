import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// Settings > Schedules: the one regular Watchtower conductor, saved by a button of its own.
const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

type Conductor = { enabled: boolean; participantId: string | null; name: string | null; note: string | null; candidates: { id: string; name: string }[] };
type Save = { participantId: string | null; expectedParticipantId: string | null; allowNeeded: boolean };

const candidates = [{ id: "p-ben", name: "Ben Regular" }, { id: "p-cal", name: "Cal Elder" }];

const baseSettingsPayload = () => ({
	congregationName: "Central Congregation",
	midweekMeetingDay: "thursday",
	circuitVisitMeetingDay: "tuesday",
	weekendMeetingDay: "sunday",
	midweekStartTime: "19:00",
	serviceCartDay: "saturday",
	territoryServiceYearStartMonth: 9,
	classroomCount: 1,
	supportDefaultMonth: "current",
	showPreviousMonthInline: true,
	supportRoles: {},
	supportSectionLabels: { security: "Security", sound: "Microphones & Sound" },
	serviceScheduleKinds: {},
	talkRemindersEnabled: false,
	talkReminderLeadDays: [7, 1],
	reportRemindersEnabled: false,
	reportReminderDays: [1, 5],
	reportReminderHour: 9,
	supportDigestEnabled: false,
	supportDigestRecipientUserId: 0,
	supportDigestLeadDays: 3,
	supportDigestHour: 8,
	supportDigestSections: ["security", "sound"],
	auditRetentionDays: 365,
	mailMetadataRetentionDays: 90,
	inviteRetentionDays: 30,
	importMetadataRetentionDays: 30,
	participantRetentionDays: 365,
	emergencyConsentVersion: "emergency-consent-wp-v1",
	assignmentRotationCandidates: [],
	assignmentRotationRevision: "a".repeat(64),
});

function mount(
	initialConductor: Conductor,
	onSave: (save: Save) => { status?: number; body: unknown },
	options: { onSettingsSave?: (payload: Record<string, unknown>) => { status?: number; body: unknown } } = {},
): { saves: Save[]; settingsSaves: Record<string, unknown>[]; requests: string[] } {
	let currentConductor = structuredClone(initialConductor);
	let currentSettings = baseSettingsPayload();
	const saves: Save[] = [];
	const settingsSaves: Record<string, unknown>[] = [];
	const requests: string[] = [];
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const path = new URL(String(request)).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		requests.push(`${method} ${path}`);
		let status = 200;
		let body: unknown = currentSettings;
		if (path === "settings" && method === "PUT") {
			const payload = JSON.parse(String(init?.body)) as Record<string, unknown>;
			settingsSaves.push(payload);
			if (options.onSettingsSave) {
				({ status = 200, body } = options.onSettingsSave(payload));
			} else {
				currentSettings = { ...currentSettings, ...payload };
				body = currentSettings;
			}
		} else if (path === "settings/watchtower-conductor") {
			body = currentConductor;
			if (method !== "GET") {
				const save = JSON.parse(String(init?.body)) as Save;
				saves.push(save);
				({ status = 200, body } = onSave(save));
				if (status < 400) {
					currentConductor = structuredClone(body as Conductor);
				}
			}
		}
		return {
			ok: status < 400,
			status,
			headers: new Headers({ "content-type": "application/json" }),
			json: async () => structuredClone(body),
			text: async () => JSON.stringify(body),
		} as Response;
	}));
	document.body.innerHTML = '<div id="clm-overseer-app" data-module="settings"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "settings",
			locale: "en_ZA",
			caps: { clm_manage_settings: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { supportRoles: {} },
			congregationProfileReadable: true,
		},
	});
	window.eval(adminScript);
	return { saves, settingsSaves, requests };
}

const card = (): HTMLElement => {
	const found = document.querySelector<HTMLElement>(".clm-watchtower-conductor-card");
	if (!found) throw new Error("There is no Watchtower conductor card." + document.body.innerHTML.slice(0, 900));
	return found;
};
const select = (): HTMLSelectElement => {
	const found = card().querySelector("select");
	if (!found) throw new Error("The brothers have not loaded.");
	return found;
};
const press = (label: string): void => {
	const found = [...document.querySelectorAll("button")].find((button) => button.textContent === label);
	if (!found) throw new Error(`There is no button ${label}.`);
	found.click();
};
const selectConductor = (id: string): void => {
	select().value = id;
	select().dispatchEvent(new Event("change", { bubbles: true }));
};
const choose = (id: string): void => {
	selectConductor(id);
	press("Save conductor");
};

beforeEach(() => {
	vi.spyOn(window, "scrollTo").mockImplementation(() => undefined);
});

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("the regular Watchtower conductor in Settings", () => {
	it("is nobody until one is chosen, and is saved with who was there before", async () => {
		const { saves } = mount({ enabled: false, participantId: null, name: null, note: null, candidates }, () => ({
			body: { enabled: true, participantId: "p-ben", name: "Ben Regular", note: null, candidates },
		}));
		await vi.waitFor(() => expect(select().selectedOptions[0]?.textContent).toBe("No regular conductor"));
		choose("p-ben");
		await vi.waitFor(() => expect(card().textContent).toContain("Saved. Ben Regular conducts the Watchtower study every weekend."));
		expect(saves).toEqual([{ participantId: "p-ben", expectedParticipantId: null, allowNeeded: false }]);
		expect(select().value).toBe("p-ben");
	});

	it("asks once more when he is already the chairman on a coming weekend", async () => {
		const message = "Cal Elder is already the weekend chairman on 11 October 2026.";
		const { saves } = mount({ enabled: true, participantId: "p-ben", name: "Ben Regular", note: null, candidates }, (save) => (save.allowNeeded
			? { body: { enabled: true, participantId: "p-cal", name: "Cal Elder", note: null, candidates } }
			: { status: 409, body: { code: "clm_conductor_is_chairman", message, data: { status: 409 } } }));
		await vi.waitFor(() => expect(select().value).toBe("p-ben"));
		choose("p-cal");
		await vi.waitFor(() => expect(document.body.textContent).toContain(message));
		press("Cancel");
		await vi.waitFor(() => expect(card().textContent).toContain("Not saved."));
		expect(saves.length).toBe(1);

		choose("p-cal");
		await vi.waitFor(() => press("Save him anyway"));
		await vi.waitFor(() => expect(card().textContent).toContain("Saved. Cal Elder conducts"));
		expect(saves.map((save) => save.allowNeeded)).toEqual([false, false, true]);
	});

	it("says that a brother who was deleted has to be replaced, and can still be switched off", async () => {
		const { saves } = mount({ enabled: true, participantId: null, name: null, note: "The regular conductor was deleted.", candidates }, () => ({
			body: { enabled: false, participantId: null, name: null, note: null, candidates },
		}));
		await vi.waitFor(() => expect(select().selectedOptions[0]?.textContent).toBe("Nobody — choose a conductor"));
		expect(card().textContent).toContain("Until then the coming weekends show “Conductor needed”.");
		choose("");
		await vi.waitFor(() => expect(card().textContent).toContain("Saved. There is no regular conductor."));
		expect(saves).toEqual([{ participantId: null, expectedParticipantId: null, allowNeeded: false }]);
	});

	it("marks Schedules & Ratings dirty, updates the sticky save bar, and triggers beforeunload until reverted or saved", async () => {
		mount({ enabled: true, participantId: "p-ben", name: "Ben Regular", note: null, candidates }, () => ({
			body: { enabled: true, participantId: "p-cal", name: "Cal Elder", note: null, candidates },
		}));
		await vi.waitFor(() => expect(select().value).toBe("p-ben"));

		const schedulesTab = document.getElementById("clm-settings-tab-schedules");
		const dirtyDot = schedulesTab?.querySelector<HTMLElement>(".clm-settings-tab-dirty");
		const saveStatus = document.querySelector<HTMLElement>(".clm-settings-save-status");
		expect(schedulesTab?.classList.contains("is-dirty")).toBe(false);
		expect(dirtyDot?.hidden).toBe(true);
		expect(saveStatus?.textContent).toBe("All changes saved");

		selectConductor("p-cal");
		expect(schedulesTab?.classList.contains("is-dirty")).toBe(true);
		expect(dirtyDot?.hidden).toBe(false);
		expect(saveStatus?.textContent).toBe("Unsaved changes in Schedules & Ratings");
		expect(card().textContent).toContain("Unsaved change — saves with Save settings or Save conductor.");

		const unloadDirty = new Event("beforeunload", { cancelable: true });
		window.dispatchEvent(unloadDirty);
		expect(unloadDirty.defaultPrevented).toBe(true);

		selectConductor("p-ben");
		expect(schedulesTab?.classList.contains("is-dirty")).toBe(false);
		expect(dirtyDot?.hidden).toBe(true);
		expect(saveStatus?.textContent).toBe("All changes saved");

		const unloadClean = new Event("beforeunload", { cancelable: true });
		window.dispatchEvent(unloadClean);
		expect(unloadClean.defaultPrevented).toBe(false);
	});

	it("saves a pending regular conductor change before saving Settings when clicking Save settings", async () => {
		const { saves, settingsSaves, requests } = mount(
			{ enabled: true, participantId: "p-ben", name: "Ben Regular", note: null, candidates },
			() => ({
				body: { enabled: true, participantId: "p-cal", name: "Cal Elder", note: null, candidates },
			}),
		);
		await vi.waitFor(() => expect(select().value).toBe("p-ben"));

		selectConductor("p-cal");
		const classroomSelect = document.querySelector<HTMLSelectElement>('select[name="classroomCount"]');
		if (!classroomSelect) throw new Error("Missing classroomCount select.");
		classroomSelect.value = "2";
		classroomSelect.dispatchEvent(new Event("change", { bubbles: true }));

		press("Save settings");
		await vi.waitFor(() => expect(settingsSaves.length).toBe(1));
		await vi.waitFor(() => expect(select().value).toBe("p-cal"));

		expect(saves).toEqual([{ participantId: "p-cal", expectedParticipantId: "p-ben", allowNeeded: false }]);
		expect(settingsSaves[0]?.classroomCount).toBe(2);
		expect(requests.indexOf("PUT settings/watchtower-conductor")).toBeLessThan(requests.indexOf("PUT settings"));
		expect(document.querySelector(".clm-settings-save-status")?.textContent).toBe("All changes saved");
	});

	it("aborts Save settings without re-rendering when the chairman confirmation dialog is cancelled", async () => {
		const message = "Cal Elder is already the weekend chairman on 11 October 2026.";
		const { saves, settingsSaves } = mount(
			{ enabled: true, participantId: "p-ben", name: "Ben Regular", note: null, candidates },
			(save) => (save.allowNeeded
				? { body: { enabled: true, participantId: "p-cal", name: "Cal Elder", note: null, candidates } }
				: { status: 409, body: { code: "clm_conductor_is_chairman", message, data: { status: 409 } } }),
		);
		await vi.waitFor(() => expect(select().value).toBe("p-ben"));

		selectConductor("p-cal");
		press("Save settings");
		await vi.waitFor(() => expect(document.body.textContent).toContain(message));
		press("Cancel");
		await vi.waitFor(() => expect(card().textContent).toContain("Not saved."));

		expect(saves).toEqual([{ participantId: "p-cal", expectedParticipantId: "p-ben", allowNeeded: false }]);
		expect(settingsSaves).toEqual([]);
		expect(select().value).toBe("p-cal");
		expect(document.getElementById("clm-settings-tab-schedules")?.classList.contains("is-dirty")).toBe(true);
		expect(document.querySelector(".clm-settings-save-status")?.textContent).toBe("Unsaved changes in Schedules & Ratings");
	});

	it("aborts Save settings without re-rendering when saving the regular conductor fails", async () => {
		const { saves, settingsSaves } = mount(
			{ enabled: true, participantId: "p-ben", name: "Ben Regular", note: null, candidates },
			() => ({ status: 500, body: { code: "clm_internal", message: "Could not save conductor." } }),
		);
		await vi.waitFor(() => expect(select().value).toBe("p-ben"));

		selectConductor("p-cal");
		press("Save settings");
		await vi.waitFor(() => expect(card().textContent).toContain("Could not save conductor."));
		await vi.waitFor(() => expect(document.body.textContent).toContain("The settings were not saved, because the regular Watchtower conductor was not saved."));

		expect(saves.length).toBe(1);
		expect(settingsSaves).toEqual([]);
		expect(select().value).toBe("p-cal");
		expect(document.getElementById("clm-settings-tab-schedules")?.classList.contains("is-dirty")).toBe(true);
	});
});
