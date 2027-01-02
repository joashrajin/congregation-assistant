import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

type CapturedRequest = { path: string; method: string; body: Record<string, unknown> | null };

const response = (data: unknown, status = 200): Response => ({
	ok: status < 400,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

function defaultSettings(overrides: Record<string, unknown> = {}): Record<string, unknown> {
	return {
		congregationName: "Riverside Congregation",
		circuitOverseerName: "Brother Visit",
		hallCongregations: [],
		midweekMeetingDay: "thursday",
		circuitVisitMeetingDay: "tuesday",
		weekendMeetingDay: "sunday",
		midweekStartTime: "19:00",
		defaultCountry: "South Africa",
		serviceCartDay: "saturday",
		territoryServiceYearStartMonth: 9,
		cancellingEventTypes: ["assembly", "convention"],
		talkRemindersEnabled: false,
		talkReminderLeadDays: [7, 1],
		supportDigestLeadDays: 7,
		supportDigestHour: 8,
		supportDigestEnabled: false,
		supportDigestRecipientUserId: 0,
		supportDigestRecipients: [],
		supportDigestSections: ["security", "sound"],
		supportDigestMailReady: true,
		supportRoles: {
			hallAttendant: {
				label: "Hall attendant",
				enabled: true,
				approvalField: "is_approved_hall_attendant",
				kind: "hall",
				section: "security",
				genders: ["M"],
				meetingScope: "both",
				cooldownWeeks: 2,
			},
			soundControl1: {
				label: "Sound operator 1",
				enabled: true,
				approvalField: "is_approved_sound_control",
				kind: "sound",
				section: "sound",
				genders: ["M"],
				meetingScope: "both",
				cooldownWeeks: 1,
			},
		},
		supportSectionLabels: { security: "Security", sound: "Microphones & Sound" },
		serviceScheduleKinds: {
			cart_group: { label: "Cart group", enabled: true },
			weekday_group_lead: { label: "Weekday group lead", enabled: true },
			first_week_afternoon_lead: { label: "First-week afternoon lead", enabled: false },
		},
		partTypeMinRatings: {
			talk: 3,
			cbs: 4,
		},
		chairmanOrder: [],
		cbsConductorOrder: [],
		assignmentRotationCandidates: [],
		assignmentRotationRevision: "a".repeat(64),
		scheduleArchivedMonths: ["2026-01", "2026-02"],
		supportDefaultMonth: "current",
		showPreviousMonthInline: true,
		supportSecurityContact: "",
		supportSecurityPhone: "",
		supportSoundContact: "",
		supportSoundPhone: "",
		emergencyConsentVersion: "emergency-consent-wp-v1",
		participantRetentionDays: 365,
		auditRetentionDays: 365,
		mailMetadataRetentionDays: 90,
		inviteRetentionDays: 30,
		importMetadataRetentionDays: 30,
		keyConfigured: true,
		territoryMapDefaultView: null,
		...overrides,
	};
}

async function mountSettings(
	overrides: Record<string, unknown> = {},
	bootstrapOverrides: Record<string, unknown> = {},
): Promise<{ mount: HTMLElement; requests: CapturedRequest[] }> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="settings"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "settings",
			locale: "en_ZA",
			caps: { clm_manage_security: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
			wordpressComHosted: false,
			privacyUrl: "https://example.test/privacy-policy/",
			territoryMap: { defaultView: { center: { lat: 0, lng: 0 }, zoom: 2 }, defaultViewFiltered: false },
			...bootstrapOverrides,
		},
	});

	let stored = defaultSettings(overrides);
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
			return response({ siteDate: "2026-11-04", scheduleArchivedMonths: [], showPreviousMonthInline: true });
		}
		if (path === "settings" && method === "GET") return response(stored);
		if (path === "settings" && method === "PUT") {
			stored = { ...stored, ...(body || {}) };
			return response(stored);
		}
		throw new Error(`Unexpected request: ${method} ${url.href}`);
	}));

	window.eval(adminScript);
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app");
	if (!mount) throw new Error("The admin mount was not rendered.");
	await vi.waitFor(() => expect(mount.querySelector('[role="tablist"]')).not.toBeNull());
	return { mount, requests };
}

function tabButton(mount: HTMLElement, id: string): HTMLButtonElement {
	const btn = mount.querySelector<HTMLButtonElement>(`#clm-settings-tab-${id}`);
	if (!btn) throw new Error(`Tab button not found: ${id}`);
	return btn;
}

function tabPanel(mount: HTMLElement, id: string): HTMLElement {
	const panel = mount.querySelector<HTMLElement>(`#clm-settings-panel-${id}`);
	if (!panel) throw new Error(`Tab panel not found: ${id}`);
	return panel;
}

function clickSave(mount: HTMLElement): void {
	const btn = [...mount.querySelectorAll<HTMLButtonElement>(".clm-settings-save-bar button")]
		.find((item) => item.textContent === "Save settings");
	if (!btn) throw new Error("Save settings button not found.");
	btn.click();
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("Settings domain tabs and structured editors", () => {
	it("renders five domain tabs with keyboard navigation, zero raw JSON textareas, and preserves draft edits across tab switches", async () => {
		const { mount } = await mountSettings();

		const tabs = [...mount.querySelectorAll<HTMLButtonElement>('[role="tab"]')];
		expect(tabs.map((tab) => tab.querySelector(".clm-settings-tab-label")?.textContent)).toEqual([
			"General & Calendar",
			"Schedules & Ratings",
			"Support & Service",
			"Email & Contacts",
			"Privacy & Security",
		]);
		expect(mount.querySelectorAll("textarea")).toHaveLength(0);

		// Keyboard navigation across tabs
		const generalTab = tabButton(mount, "general");
		generalTab.focus();
		generalTab.dispatchEvent(new KeyboardEvent("keydown", { key: "ArrowRight", bubbles: true }));
		expect(tabButton(mount, "schedules").getAttribute("aria-selected")).toBe("true");
		expect(document.activeElement).toBe(tabButton(mount, "schedules"));

		tabButton(mount, "schedules").dispatchEvent(new KeyboardEvent("keydown", { key: "End", bubbles: true }));
		expect(tabButton(mount, "privacy").getAttribute("aria-selected")).toBe("true");
		expect(document.activeElement).toBe(tabButton(mount, "privacy"));

		tabButton(mount, "privacy").dispatchEvent(new KeyboardEvent("keydown", { key: "Home", bubbles: true }));
		expect(tabButton(mount, "general").getAttribute("aria-selected")).toBe("true");

		// Edit in General, switch to Support & Service, switch back -> draft preserved & dirty indicator shown
		const nameInput = mount.querySelector<HTMLInputElement>('input[name="congregationName"]')!;
		nameInput.value = "Updated Congregation";
		nameInput.dispatchEvent(new Event("input", { bubbles: true }));

		expect(tabButton(mount, "general").classList.contains("is-dirty")).toBe(true);
		expect(mount.querySelector(".clm-settings-save-status")?.textContent).toContain("Unsaved changes in General & Calendar");

		tabButton(mount, "support").click();
		expect(tabPanel(mount, "general").hidden).toBe(true);
		expect(tabPanel(mount, "support").hidden).toBe(false);

		tabButton(mount, "general").click();
		expect(nameInput.value).toBe("Updated Congregation");
	});

	it("edits structured ratings (all 13 part types) and archived month chips and saves valid payloads", async () => {
		const { mount, requests } = await mountSettings();
		tabButton(mount, "schedules").click();

		const ratingSelects = [...mount.querySelectorAll<HTMLSelectElement>("select[data-part-type-rating]")];
		expect(ratingSelects).toHaveLength(13);

		const talkSelect = mount.querySelector<HTMLSelectElement>('select[data-part-type-rating="talk"]')!;
		expect(talkSelect.value).toBe("3");
		talkSelect.value = "5";
		talkSelect.dispatchEvent(new Event("change", { bubbles: true }));

		// Archived month chips: remove 2026-01, add 2026-03
		const removeJan = mount.querySelector<HTMLButtonElement>('button[aria-label="Remove archived month 2026-01"]')!;
		removeJan.click();
		const monthPicker = mount.querySelector<HTMLInputElement>('input[name="scheduleArchivedMonthPicker"]')!;
		monthPicker.value = "2026-03";
		const addMonthBtn = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((btn) => btn.textContent === "Add month")!;
		addMonthBtn.click();

		clickSave(mount);
		await vi.waitFor(() => expect(requests.some((r) => r.path === "settings" && r.method === "PUT")).toBe(true));
		const putBody = requests.find((r) => r.path === "settings" && r.method === "PUT")!.body!;
		const ratings = putBody.partTypeMinRatings as Record<string, number>;
		expect(ratings).toEqual({ talk: 5, cbs: 4 });
		expect(putBody.scheduleArchivedMonths).toEqual(["2026-02", "2026-03"]);
	});

	it("edits support roles, adds a custom role with lowercase stable ID and genders:['M'], and edits service presets", async () => {
		const { mount, requests } = await mountSettings();
		tabButton(mount, "support").click();

		// Disable hallAttendant via toggle switch
		const hallRow = mount.querySelector<HTMLTableRowElement>('tr[data-support-role-id="hallAttendant"]')!;
		const hallSwitch = hallRow.querySelector<HTMLButtonElement>('button[role="switch"]')!;
		expect(hallSwitch.getAttribute("aria-checked")).toBe("true");
		hallSwitch.click();
		expect(hallSwitch.getAttribute("aria-checked")).toBe("false");

		// Add custom role
		const addRoleBtn = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((btn) => btn.textContent === "+ Add custom role")!;
		addRoleBtn.click();

		const customRow = mount.querySelector<HTMLTableRowElement>('tr[data-support-role-id="customrole1"]')!;
		expect(customRow).not.toBeNull();
		const customLabel = customRow.querySelector<HTMLInputElement>('input[data-support-role-label="customrole1"]')!;
		customLabel.value = "Lobby usher";
		customLabel.dispatchEvent(new Event("input", { bubbles: true }));

		// Increment cooldown stepper
		const incBtn = customRow.querySelector<HTMLButtonElement>('button[aria-label^="Increase cooldown"]')!;
		incBtn.click();

		// Rename and toggle a service preset
		const presetRow = mount.querySelector<HTMLTableRowElement>('tr[data-service-preset-row="first_week_afternoon_lead"]')!;
		const presetInput = presetRow.querySelector<HTMLInputElement>("input")!;
		presetInput.value = "Afternoon group lead";
		presetInput.dispatchEvent(new Event("input", { bubbles: true }));
		const presetSwitch = presetRow.querySelector<HTMLButtonElement>('button[role="switch"]')!;
		presetSwitch.click();

		clickSave(mount);
		await vi.waitFor(() => expect(requests.some((r) => r.path === "settings" && r.method === "PUT")).toBe(true));
		const putBody = requests.find((r) => r.path === "settings" && r.method === "PUT")!.body!;

		const roles = putBody.supportRoles as Record<string, Record<string, unknown>>;
		expect(roles.hallAttendant.enabled).toBe(false);
		expect(roles.hallAttendant.genders).toEqual(["M"]);
		expect(roles.customrole1).toEqual({
			label: "Lobby usher",
			enabled: true,
			approvalField: "is_approved_hall_attendant",
			kind: "hall",
			section: "security",
			genders: ["M"],
			meetingScope: "both",
			cooldownWeeks: 2,
		});

		const presets = putBody.serviceScheduleKinds as Record<string, { label: string; enabled: boolean }>;
		expect(presets).toEqual({
			cart_group: { label: "Cart group", enabled: true },
			weekday_group_lead: { label: "Weekday group lead", enabled: true },
			first_week_afternoon_lead: { label: "Afternoon group lead", enabled: true },
		});
	});

	it("extracts #map=zoom/lat/lng from a pasted OpenStreetMap link into numeric inputs", async () => {
		const { mount } = await mountSettings();
		const linkInput = mount.querySelector<HTMLInputElement>('input[name="territoryMapLinkHelper"]')!;
		linkInput.value = "https://www.openstreetmap.org/#map=15/-33.9249/18.4241";
		linkInput.dispatchEvent(new Event("input", { bubbles: true }));

		expect(mount.querySelector<HTMLInputElement>('input[name="territoryMapLatitude"]')?.value).toBe("-33.9249");
		expect(mount.querySelector<HTMLInputElement>('input[name="territoryMapLongitude"]')?.value).toBe("18.4241");
		expect(mount.querySelector<HTMLInputElement>('input[name="territoryMapZoom"]')?.value).toBe("15");
		expect(mount.querySelector(".clm-map-link-feedback")?.textContent).toContain("Coordinates filled");
	});

	it("keeps developer jargon out of primary banners and tucks PHP constants inside Technical details disclosures", async () => {
		const { mount } = await mountSettings({ keyConfigured: false }, { wordpressComHosted: false });

		// Clone mount and remove <details> bodies to inspect primary visible copy
		const clone = mount.cloneNode(true) as HTMLElement;
		for (const body of clone.querySelectorAll(".clm-settings-details-body")) body.remove();
		const primaryText = clone.textContent || "";

		expect(primaryText).not.toContain("CLM_DATA_KEY");
		expect(primaryText).not.toContain("CLM_HOSTED_ON_WORDPRESS_COM");
		expect(primaryText).not.toContain("Role IDs are stable database identifiers");
		expect(primaryText).not.toContain("genders field");

		// Constants remain available inside collapsible Technical details disclosures
		const detailsText = [...mount.querySelectorAll(".clm-settings-details-body")].map((el) => el.textContent).join(" ");
		expect(detailsText).toContain("CLM_DATA_KEY");
		expect(detailsText).toContain("CLM_HOSTED_ON_WORDPRESS_COM");
	});

	it("validates inline before PUT, switches to the failing tab, shows inline error, and focuses the failing control", async () => {
		const { mount, requests } = await mountSettings();

		// Put an invalid value in Email & Contacts (equal reminder lead days), then switch away to Privacy & Security
		tabButton(mount, "email").click();
		const farInput = mount.querySelector<HTMLInputElement>('input[name="talkReminderLeadFar"]')!;
		const nearInput = mount.querySelector<HTMLInputElement>('input[name="talkReminderLeadNear"]')!;
		farInput.value = "5";
		nearInput.value = "5";
		nearInput.dispatchEvent(new Event("input", { bubbles: true }));

		tabButton(mount, "privacy").click();
		expect(tabPanel(mount, "privacy").hidden).toBe(false);

		clickSave(mount);

		await vi.waitFor(() => expect(tabButton(mount, "email").getAttribute("aria-selected")).toBe("true"));
		expect(tabPanel(mount, "email").hidden).toBe(false);
		expect(nearInput.getAttribute("aria-invalid")).toBe("true");
		expect(document.activeElement).toBe(nearInput);
		expect(nearInput.closest(".clm-field")?.querySelector(".clm-field-error")?.textContent).toContain("must be different");
		expect(requests.some((r) => r.path === "settings" && r.method === "PUT")).toBe(false);
	});

	const putBodies = (requests: CapturedRequest[]) =>
		requests.filter((r) => r.path === "settings" && r.method === "PUT").map((r) => r.body!);
	const type = (control: HTMLInputElement, value: string) => {
		control.value = value;
		control.dispatchEvent(new Event("input", { bubbles: true }));
	};

	it("keeps the report reminders under Email & Contacts, checks the days there, and saves them parsed", async () => {
		const { mount, requests } = await mountSettings({ reportRemindersEnabled: false, reportReminderDays: [1, 8, 15], reportReminderHour: 19 });
		const days = mount.querySelector<HTMLInputElement>('input[name="reportReminderDays"]')!;
		const enabled = mount.querySelector<HTMLInputElement>('input[name="reportRemindersEnabled"]')!;
		expect(tabPanel(mount, "email").contains(days)).toBe(true);
		expect(tabPanel(mount, "email").contains(enabled)).toBe(true);

		days.value = "0, 40";
		days.dispatchEvent(new Event("input", { bubbles: true }));
		tabButton(mount, "general").click();
		clickSave(mount);
		await vi.waitFor(() => expect(tabButton(mount, "email").getAttribute("aria-selected")).toBe("true"));
		expect(days.getAttribute("aria-invalid")).toBe("true");
		expect(document.activeElement).toBe(days);
		expect(requests.some((request) => request.method === "PUT")).toBe(false);

		days.value = "15 1,8, 8";
		days.dispatchEvent(new Event("input", { bubbles: true }));
		enabled.click();
		clickSave(mount);
		await vi.waitFor(() => expect(requests.some((request) => request.method === "PUT")).toBe(true));
		expect(requests.find((request) => request.method === "PUT")?.body).toMatchObject({
			reportRemindersEnabled: true,
			reportReminderDays: [1, 8, 15],
			reportReminderHour: 19,
		});
	});

	it("offers who is told about requests beside the report reminders, with how many that is, and saves the ticks", async () => {
		const everyone = {
			publisherRequests: ["coordinator", "serviceOverseer"],
			territoryRequests: ["coordinator", "serviceOverseer", "territoryServant"],
		};
		const { mount, requests } = await mountSettings({
			requestNotices: everyone,
			requestNoticeRecipients: {
				publisherRequests: { coordinator: 1, serviceOverseer: 0 },
				territoryRequests: { coordinator: 1, serviceOverseer: 0, territoryServant: 2 },
			},
		});
		const headings = [...tabPanel(mount, "email").querySelectorAll("h2")].map((heading) => heading.textContent);
		expect(headings.indexOf("Request notices")).toBe(headings.indexOf("Monthly field-service report reminders") + 1);
		const card = [...tabPanel(mount, "email").querySelectorAll<HTMLElement>(".clm-settings-card")]
			.find((item) => item.querySelector("h2")?.textContent === "Request notices")!;
		const rows = () => [...card.querySelectorAll<HTMLFieldSetElement>("fieldset")].map((fieldset) => [
			fieldset.querySelector("legend")?.textContent,
			...[...fieldset.querySelectorAll("label")].map((label) => `${label.querySelector("input")!.checked ? "[x]" : "[ ]"}${label.textContent}`),
		]);
		expect(rows()).toEqual([
			["Publisher requests (can’t do a part)", "[x] Coordinator (1 person)", "[x] Service Overseer (nobody at present)"],
			["Territory requests (a group or a publisher asks for a card)", "[x] Coordinator (1 person)", "[x] Service Overseer (nobody at present)", "[x] Territory servants (2 people)"],
		]);
		// Says who gets nothing, and what this card leaves alone.
		expect(card.textContent).toContain("a WordPress account that is not linked to a publisher record gets no notice");
		expect(card.textContent).toContain("Away dates need no answer");
		expect(card.textContent).toContain("A publisher who already has a part on those days is asked to send “Can’t do this part?” for it.");
		expect(card.textContent).toContain("Auxiliary pioneer applications always tell the Coordinator, Secretary and Service Overseer");
		expect(card.querySelector(".notice-warning")).toBeNull();

		const box = (name: string) => card.querySelector<HTMLInputElement>(`input[name="requestNotice_${name}"]`)!;
		box("publisherRequests_coordinator").click();
		expect(mount.querySelector(".clm-settings-save-status")?.textContent).toBe("Unsaved changes in Email & Contacts");
		box("publisherRequests_coordinator").click();
		expect(mount.querySelector(".clm-settings-save-status")?.textContent).toBe("All changes saved");

		// No box at all is a choice too, and needs no confirming.
		box("publisherRequests_coordinator").click();
		box("publisherRequests_serviceOverseer").click();
		box("territoryRequests_serviceOverseer").click();
		clickSave(mount);
		await vi.waitFor(() => expect(requests.some((request) => request.method === "PUT")).toBe(true));
		expect(requests.find((request) => request.method === "PUT")?.body?.requestNotices).toEqual({
			publisherRequests: [],
			territoryRequests: ["coordinator", "territoryServant"],
		});
		// The page comes back as WordPress saved it.
		await vi.waitFor(() => expect(mount.querySelector(".clm-settings-save-status")?.textContent).toBe("All changes saved"));
		expect([...mount.querySelectorAll<HTMLInputElement>('input[name^="requestNotice_"]')].map((input) => input.checked)).toEqual([false, false, true, false, true]);
	});

	it("warns when nobody ticked for a kind of request can be told, and shows no number it was not given", async () => {
		const chosen = { publisherRequests: ["serviceOverseer"], territoryRequests: [] };
		const { mount } = await mountSettings({
			requestNotices: chosen,
			requestNoticeRecipients: {
				publisherRequests: { coordinator: 1, serviceOverseer: 0 },
				territoryRequests: { coordinator: 0, serviceOverseer: 0, territoryServant: 0 },
			},
		});
		const warnings = () => [...mount.querySelectorAll('input[name^="requestNotice_"]')]
			.map((input) => input.closest("fieldset")!)
			.filter((fieldset, index, all) => all.indexOf(fieldset) === index)
			.map((fieldset) => fieldset.querySelector(".notice-warning")?.textContent ?? null);
		// The Service Overseer is not linked; territory requests are off on purpose, so nothing is wrong there.
		expect(warnings()).toEqual([
			"Nobody ticked here can be told at present. Link their WordPress account to their publisher record under Roles & Access.",
			null,
		]);

		const unread = await mountSettings({ requestNotices: chosen, requestNoticeRecipients: null });
		expect([...unread.mount.querySelectorAll('input[name^="requestNotice_"]')].map((input) => input.closest("label")!.textContent)).toEqual([
			" Coordinator", " Service Overseer", " Coordinator", " Service Overseer", " Territory servants",
		]);
		expect(unread.mount.querySelector('input[name="requestNotice_publisherRequests_serviceOverseer"]')!.closest("fieldset")!.querySelector(".notice-warning")).toBeNull();
	});

	it("saves no minimum ratings the congregation never set, and offers the importer's defaults", async () => {
		const { mount, requests } = await mountSettings({ partTypeMinRatings: [] });
		const chairman = mount.querySelector<HTMLSelectElement>('select[data-part-type-rating="chairman"]')!;
		expect(chairman.value).toBe("");
		expect(chairman.selectedOptions[0].textContent).toContain("Default (4");

		type(mount.querySelector<HTMLInputElement>('input[name="congregationName"]')!, "Hillside");
		clickSave(mount);
		await vi.waitFor(() => expect(putBodies(requests)).toHaveLength(1));
		expect(putBodies(requests)[0].partTypeMinRatings).toEqual({});
	});

	it("shows the same default ratings as the workbook importer", () => {
		const parser = readFileSync(
			resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/includes/Workbook_Parser.php"),
			"utf8",
		);
		const parserBlock = parser.split("DEFAULT_RATINGS = array(")[1].split(");")[0];
		const parserDefaults = Object.fromEntries(
			[...parserBlock.matchAll(/'(\w+)'\s*=>\s*(\d)/g)].map((m) => [m[1], Number(m[2])]),
		);
		const scriptBlock = adminScript.split("const settingsPartTypeDefaultRatings = {")[1].split("};")[0];
		const scriptDefaults = [...scriptBlock.matchAll(/(\w+):\s*(\d)/g)];
		expect(scriptDefaults).toHaveLength(13);
		for (const [, partType, rating] of scriptDefaults) expect(Number(rating)).toBe(parserDefaults[partType]);
	});

	it("stops a save that would drop a picked month, without putting the error in the field's name", async () => {
		const { mount, requests } = await mountSettings();
		const picker = mount.querySelector<HTMLInputElement>('input[name="scheduleArchivedMonthPicker"]')!;
		type(picker, "2026-03");
		clickSave(mount);

		await vi.waitFor(() => expect(tabButton(mount, "schedules").getAttribute("aria-selected")).toBe("true"));
		expect(document.activeElement).toBe(picker);
		const error = picker.closest(".clm-field")!.querySelector(".clm-field-error")!;
		expect(error.getAttribute("aria-hidden")).toBe("true");
		expect(picker.getAttribute("aria-describedby")).toContain(error.id);
		expect(putBodies(requests)).toHaveLength(0);
	});

	it("does not clear the starting view when a coordinate cannot be read", async () => {
		const { mount, requests } = await mountSettings({ territoryMapDefaultView: { lat: 1, lng: 2, zoom: 13 } });
		for (const name of ["territoryMapLatitude", "territoryMapLongitude"]) {
			const control = mount.querySelector<HTMLInputElement>(`input[name="${name}"]`)!;
			control.value = "";
			Object.defineProperty(control, "validity", { value: { badInput: true } });
		}
		clickSave(mount);
		await vi.waitFor(() => expect(mount.textContent).toContain("latitude and longitude as numbers"));
		expect(putBodies(requests)).toHaveLength(0);
	});

	it("marks General unsaved when a hall congregation is removed", async () => {
		const { mount } = await mountSettings({ hallCongregations: [{ id: 1, name: "Parkside" }] });
		[...mount.querySelectorAll<HTMLButtonElement>(".clm-hall-congregation button")]
			.find((item) => item.textContent === "Remove")!
			.click();
		await vi.waitFor(() => expect(tabButton(mount, "general").classList.contains("is-dirty")).toBe(true));
	});

	it("warns before leaving after a change that fires no input event (a month chip or a switch), and stops once saved", async () => {
		const leavingIsAllowed = () => window.dispatchEvent(new Event("beforeunload", { cancelable: true }));
		const { mount, requests } = await mountSettings();
		expect(leavingIsAllowed()).toBe(true);

		// A removed month chip is a plain button click: no input or change event reaches the form.
		tabButton(mount, "schedules").click();
		mount.querySelector<HTMLButtonElement>('button[aria-label="Remove archived month 2026-01"]')!.click();
		expect(tabButton(mount, "schedules").classList.contains("is-dirty")).toBe(true);
		expect(leavingIsAllowed()).toBe(false);

		clickSave(mount);
		await vi.waitFor(() => expect(requests.some((r) => r.path === "settings" && r.method === "PUT")).toBe(true));
		await vi.waitFor(() => expect(leavingIsAllowed()).toBe(true));

		// The page drawn after the save guards again, and a switch counts as a change too.
		const toggle = mount.querySelector<HTMLButtonElement>('button[role="switch"]:not([disabled])')!;
		tabButton(mount, toggle.closest<HTMLElement>("[data-settings-tab]")!.dataset.settingsTab!).click();
		toggle.click();
		expect(leavingIsAllowed()).toBe(false);
		// Putting it back leaves nothing unsaved, so nothing is asked.
		toggle.click();
		expect(leavingIsAllowed()).toBe(true);
	});

	it("warns before leaving as soon as a hall congregation is removed", async () => {
		const { mount } = await mountSettings({ hallCongregations: [{ id: 1, name: "Parkside" }] });
		[...mount.querySelectorAll<HTMLButtonElement>(".clm-hall-congregation button")]
			.find((item) => item.textContent === "Remove")!
			.click();
		expect(window.dispatchEvent(new Event("beforeunload", { cancelable: true }))).toBe(false);
	});

	it("removes a role added by mistake, keeps saved roles, and keeps focus after removing a month", async () => {
		const { mount, requests } = await mountSettings();
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((b) => b.textContent === "+ Add custom role")!.click();
		const savedRow = mount.querySelector('tr[data-support-role-id="hallAttendant"]')!;
		expect([...savedRow.querySelectorAll("button")].some((b) => b.textContent === "Remove")).toBe(false);
		[...mount.querySelectorAll<HTMLButtonElement>('tr[data-support-role-id="customrole1"] button')]
			.find((b) => b.textContent === "Remove")!
			.click();
		expect(mount.querySelector('tr[data-support-role-id="customrole1"]')).toBeNull();
		expect(tabButton(mount, "support").classList.contains("is-dirty")).toBe(false);

		tabButton(mount, "schedules").click();
		mount.querySelector<HTMLButtonElement>('button[aria-label="Remove archived month 2026-01"]')!.click();
		expect(document.activeElement?.getAttribute("aria-label")).toBe("Remove archived month 2026-02");

		clickSave(mount);
		await vi.waitFor(() => expect(putBodies(requests)).toHaveLength(1));
		expect(Object.keys(putBodies(requests)[0].supportRoles as object)).toEqual(["hallAttendant", "soundControl1"]);
	});

	it("leaves Alt+Arrow on a tab to the browser", async () => {
		const { mount } = await mountSettings();
		const event = new KeyboardEvent("keydown", { key: "ArrowRight", altKey: true, bubbles: true, cancelable: true });
		tabButton(mount, "general").dispatchEvent(event);
		expect(event.defaultPrevented).toBe(false);
		expect(tabButton(mount, "general").getAttribute("aria-selected")).toBe("true");
	});

	it("exposes aria-invalid and aria-describedby on map link errors and clears them on valid input or clearing", async () => {
		const { mount } = await mountSettings();
		const linkInput = mount.querySelector<HTMLInputElement>('input[name="territoryMapLinkHelper"]')!;
		const feedback = mount.querySelector<HTMLElement>(".clm-map-link-feedback")!;
		const applyBtn = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((btn) => btn.textContent === "Apply map link")!;

		expect(feedback.id).toMatch(/^clm-field-error-\d+$/);
		expect(feedback.getAttribute("role")).toBe("status");
		expect(feedback.getAttribute("aria-live")).toBe("polite");
		expect(linkInput.getAttribute("aria-invalid")).toBeNull();
		expect(linkInput.getAttribute("aria-describedby")).toBeNull();

		// Empty explicit apply sets error state and associates feedback
		applyBtn.click();
		expect(linkInput.getAttribute("aria-invalid")).toBe("true");
		expect(linkInput.getAttribute("aria-describedby")?.split(/\s+/)).toContain(feedback.id);
		expect(feedback.classList.contains("clm-map-link-feedback")).toBe(true);
		expect(feedback.classList.contains("clm-field-error")).toBe(true);
		expect(feedback.textContent).toContain("Paste a map link first.");

		// Invalid URL keeps error state and associates feedback
		linkInput.value = "https://example.test/not-a-map";
		applyBtn.click();
		expect(linkInput.getAttribute("aria-invalid")).toBe("true");
		expect(linkInput.getAttribute("aria-describedby")?.split(/\s+/)).toContain(feedback.id);
		expect(feedback.classList.contains("clm-field-error")).toBe(true);

		// Clearing the input removes aria-invalid and feedback association
		type(linkInput, "");
		expect(linkInput.getAttribute("aria-invalid")).toBeNull();
		expect(linkInput.getAttribute("aria-describedby")).toBeNull();
		expect(feedback.classList.contains("clm-field-error")).toBe(false);
		expect(feedback.classList.contains("clm-muted")).toBe(true);

		// Error followed by valid map link clears aria-invalid and restores success state
		applyBtn.click();
		expect(linkInput.getAttribute("aria-invalid")).toBe("true");
		type(linkInput, "https://www.openstreetmap.org/#map=15/-33.9249/18.4241");
		expect(linkInput.getAttribute("aria-invalid")).toBeNull();
		expect(linkInput.getAttribute("aria-describedby")).toBeNull();
		expect(feedback.classList.contains("clm-map-link-feedback")).toBe(true);
		expect(feedback.classList.contains("clm-success")).toBe(true);
		expect(feedback.textContent).toContain("Coordinates filled");
	});

	it("exposes aria-invalid and preserves the format hint in aria-describedby for archived schedule month errors", async () => {
		const { mount } = await mountSettings();
		tabButton(mount, "schedules").click();
		const monthPicker = mount.querySelector<HTMLInputElement>('input[name="scheduleArchivedMonthPicker"]')!;
		const addMonthBtn = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((btn) => btn.textContent === "Add month")!;
		const initialDescribedBy = monthPicker.getAttribute("aria-describedby")?.split(/\s+/).filter(Boolean) || [];
		expect(initialDescribedBy).toHaveLength(1);
		const hintId = initialDescribedBy[0];
		expect(mount.querySelector(`#${hintId}`)?.textContent).toBe("Format: YYYY-MM");

		const card = monthPicker.closest<HTMLElement>(".clm-settings-card")!;
		const feedback = card.querySelector<HTMLElement>('[role="status"][aria-live="polite"]')!;
		expect(feedback.id).toMatch(/^clm-field-error-\d+$/);
		expect(monthPicker.getAttribute("aria-invalid")).toBeNull();

		// Invalid YYYY-MM sets aria-invalid, focuses input, and appends feedback ID without dropping hintId
		monthPicker.value = "2026-13";
		addMonthBtn.click();
		expect(monthPicker.getAttribute("aria-invalid")).toBe("true");
		expect(document.activeElement).toBe(monthPicker);
		expect(monthPicker.getAttribute("aria-describedby")?.split(/\s+/)).toEqual([hintId, feedback.id]);
		expect(feedback.classList.contains("clm-field-error")).toBe(true);
		expect(feedback.textContent).toContain("YYYY-MM");

		// Editing the field clears aria-invalid and removes feedback ID while retaining hintId
		type(monthPicker, "2026-04");
		expect(monthPicker.getAttribute("aria-invalid")).toBeNull();
		expect(monthPicker.getAttribute("aria-describedby")?.split(/\s+/)).toEqual([hintId]);
		expect(feedback.classList.contains("clm-field-error")).toBe(false);

		// Invalid again then adding a valid month clears aria-invalid and preserves hintId
		monthPicker.value = "1999-01";
		addMonthBtn.click();
		expect(monthPicker.getAttribute("aria-invalid")).toBe("true");
		monthPicker.value = "2026-04";
		addMonthBtn.click();
		expect(monthPicker.getAttribute("aria-invalid")).toBeNull();
		expect(monthPicker.getAttribute("aria-describedby")?.split(/\s+/)).toEqual([hintId]);
		expect(feedback.classList.contains("clm-success")).toBe(true);
		expect(feedback.textContent).toContain("Added 2026-04.");

		// Exceeding 120 archived months sets aria-invalid and links feedback alongside hintId; removing a chip clears it
		const maxMonths = Array.from({ length: 120 }, (_, i) => {
			const year = 2010 + Math.floor(i / 12);
			const month = String((i % 12) + 1).padStart(2, "0");
			return `${year}-${month}`;
		});
		const maxMounted = await mountSettings({ scheduleArchivedMonths: maxMonths });
		tabButton(maxMounted.mount, "schedules").click();
		const maxPicker = maxMounted.mount.querySelector<HTMLInputElement>('input[name="scheduleArchivedMonthPicker"]')!;
		const maxAddBtn = [...maxMounted.mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((btn) => btn.textContent === "Add month")!;
		const maxHintId = maxPicker.getAttribute("aria-describedby")!;
		const maxFeedback = maxPicker.closest<HTMLElement>(".clm-settings-card")!.querySelector<HTMLElement>('[role="status"][aria-live="polite"]')!;

		maxPicker.value = "2030-01";
		maxAddBtn.click();
		expect(maxPicker.getAttribute("aria-invalid")).toBe("true");
		expect(maxPicker.getAttribute("aria-describedby")?.split(/\s+/)).toEqual([maxHintId, maxFeedback.id]);
		expect(maxFeedback.classList.contains("clm-field-error")).toBe(true);
		expect(maxFeedback.textContent).toContain("120 months");

		maxMounted.mount.querySelector<HTMLButtonElement>('button[aria-label="Remove archived month 2010-01"]')!.click();
		expect(maxPicker.getAttribute("aria-invalid")).toBeNull();
		expect(maxPicker.getAttribute("aria-describedby")?.split(/\s+/)).toEqual([maxHintId]);
		expect(maxFeedback.classList.contains("clm-field-error")).toBe(false);
		expect(maxFeedback.textContent).toContain("Removed 2010-01");
	});
});
