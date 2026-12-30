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

async function waitForElement<T extends Element>(selector: string, root: ParentNode = document): Promise<T> {
	await vi.waitFor(() => expect(root.querySelector(selector)).not.toBeNull());
	return root.querySelector(selector) as T;
}

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")].find((button) => button.textContent?.trim() === name);
	if (!match) throw new Error(`Button not found: ${name}`);
	return match as HTMLButtonElement;
}

function circuitWeek(programOverrides: Record<string, unknown> = {}) {
	const circuitVisitProgram = {
		id: "visit-1",
		type: "circuit-visit",
		label: "Circuit visit",
		startDate: "2026-09-28",
		endDate: "2026-10-04",
		circuitOverseerName: "Snapshotted Overseer",
		serviceTalkTitle: "Remain Spiritually Awake",
		closingSongNumber: null as number | null,
		...programOverrides,
	};
	const serviceTalkTitle = String(circuitVisitProgram.serviceTalkTitle || "").trim();
	const closingSongNumber = circuitVisitProgram.closingSongNumber == null
		? null
		: Number(circuitVisitProgram.closingSongNumber);

	return {
		id: "october-1",
		weekDate: "OCTOBER 1",
		bibleReading: "PROVERBS 1-2",
		month: 10,
		year: 2026,
		scheduleMonth: 9,
		scheduleYear: 2026,
		meetingDate: "2026-09-29",
		nominalMeetingDate: "2026-10-01",
		circuitVisit: true,
		rescheduled: true,
		cancelled: false,
		circuitVisitConflict: false,
		assignmentCount: 0,
		circuitVisitProgram,
		parts: [
			{
				id: "middle-song", section: "living", partNumber: 13, title: "Song 90",
				duration: null, partType: "song", assignments: [],
			},
			{
				id: "local-needs", section: "living", partNumber: 11, title: "Local Needs",
				duration: 15, partType: "discussion", assignments: [],
			},
			{
				id: "concluding", section: "living", partNumber: 12, title: "Concluding Comments",
				duration: 3, partType: "concludingComments", assignments: [],
				circuitVisitManaged: true, circuitVisitRole: "concludingComments",
			},
			{
				id: "cbs", section: "living", partNumber: 14,
				title: serviceTalkTitle || "Service Talk — title TBD",
				duration: 30, partType: "talk", assignments: [], roles: [],
				circuitVisitManaged: true, circuitVisitRole: "serviceTalk",
				externalSpeakerName: String(circuitVisitProgram.circuitOverseerName || ""),
			},
			{
				id: "closing-song", section: "living", partNumber: 15,
				title: closingSongNumber == null ? "Song TBD and Prayer" : `Song ${closingSongNumber} and Prayer`,
				duration: null, partType: "song", songNumber: closingSongNumber, assignments: [],
				circuitVisitManaged: true, circuitVisitRole: "closingSong",
			},
		],
	};
}

type CapturedRequest = {
	path: string;
	method: string;
	body: Record<string, unknown> | null;
};

async function startCircuitSchedule(
	programOverrides: Record<string, unknown> = {},
	weekOverrides: Partial<ReturnType<typeof circuitWeek>> = {},
): Promise<{
	mount: HTMLElement;
	requests: CapturedRequest[];
}> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="schedule"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "schedule",
			locale: "en_ZA",
			caps: { clm_manage_meeting_program: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { circuitOverseerName: "New Settings Overseer" },
			congregationProfileReadable: true,
		},
	});

	const week = { ...circuitWeek(programOverrides), ...weekOverrides };
	let event = { ...week.circuitVisitProgram, notes: "Private coordinator note" };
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
			return response({ siteDate: "2026-09-15", scheduleArchivedMonths: [], showPreviousMonthInline: false });
		}
		if (path === "groups" || path === "events") return response([]);
		if (path === "schedule/months") return response({ months: ["2026-09"] });
		if (path === "schedule/revisions") {
			return response({ assignmentCount: 0, stateToken: "a".repeat(64), revisions: [] });
		}
		if (path === "weeks") return response([week]);
		if (path === "weeks/october-1") return response(week);
		if (path === "weeks/october-1/revisions") {
			return response({ assignmentCount: 0, stateToken: "b".repeat(64), revisions: [] });
		}
		if (path === "events/visit-1") {
			if (method === "PATCH") {
				event = { ...event, ...(body || {}) };
				week.circuitVisitProgram = { ...week.circuitVisitProgram, ...(body || {}) };
				const parts = week.parts as Array<Record<string, unknown>>;
				const serviceTalk = parts.find((part) => part.circuitVisitRole === "serviceTalk");
				if (serviceTalk) {
					serviceTalk.title = String(event.serviceTalkTitle || "").trim() || "Service Talk — title TBD";
					serviceTalk.externalSpeakerName = String(event.circuitOverseerName || "");
				}
				const closingSong = parts.find((part) => part.circuitVisitRole === "closingSong");
				if (closingSong) {
					const songNumber = event.closingSongNumber == null
						? null
						: Number(event.closingSongNumber);
					closingSong.songNumber = songNumber;
					closingSong.title = songNumber == null ? "Song TBD and Prayer" : `Song ${songNumber} and Prayer`;
				}
				return response(event);
			}
			return response(event);
		}
		if (["parts/reading", "parts/ministry"].includes(path) && method === "PATCH") return response({});
		throw new Error(`Unexpected request: ${url.href}`);
	}));

	window.eval(adminScript);
	const mount = await waitForElement<HTMLElement>("#clm-overseer-app");
	await vi.waitFor(() => expect(buttonNamed("Assign people", mount)).toBeTruthy());
	buttonNamed("Assign people", mount).click();
	await vi.waitFor(() => expect(mount.querySelector("h2")?.textContent).toBe("OCTOBER 1"));
	return { mount, requests };
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("circuit-visit meeting program", () => {
	it("renders focused Part settings for the event-backed Service Talk and closing song", async () => {
		const { mount } = await startCircuitSchedule();
		const serviceHeading = [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === "Remain Spiritually Awake");
		expect(serviceHeading).toBeTruthy();
		const serviceCard = serviceHeading?.closest("article");
		expect(serviceCard?.textContent).toContain("Circuit overseer");
		expect(serviceCard?.textContent).toContain("Snapshotted Overseer");
		expect(serviceCard?.textContent).toContain("not a service-group participant");
		expect(serviceCard?.querySelector("summary")?.textContent).toBe("Part settings");
		expect(serviceCard?.querySelector("details")?.hasAttribute("open")).toBe(false);
		expect(buttonNamed("Edit Service Talk details", serviceCard as HTMLElement)).toBeTruthy();
		expect(serviceCard?.querySelectorAll("button")).toHaveLength(1);
		expect(serviceCard?.textContent).not.toContain("Delete entire part");
		expect(serviceCard?.textContent).not.toContain("Edit part details");

		const closingHeading = [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === "Song TBD and Prayer");
		const closingCard = closingHeading?.closest("article");
		const board = mount.querySelector(".clm-schedule-board");
		const literalNullNodes = [...(board?.childNodes || [])].filter((child) => (
			child.nodeType === Node.TEXT_NODE && child.textContent?.trim() === "null"
		));
		expect(literalNullNodes).toHaveLength(0);
		expect(closingCard?.querySelector("summary")?.textContent).toBe("Part settings");
		expect(closingCard?.querySelector("details")?.hasAttribute("open")).toBe(true);
		expect(buttonNamed("Edit closing song number", closingCard as HTMLElement)).toBeTruthy();
		expect(closingCard?.querySelectorAll("button")).toHaveLength(1);
		expect(closingCard?.textContent).not.toContain("Delete entire part");
		expect(closingCard?.textContent).not.toContain("Edit part details");
		expect(mount.textContent).not.toContain("Congregation Bible Study");
		expect(mount.textContent).toContain("Song number TBD");
	});

	it("saves only the Service Talk fields and rerenders the event-backed card", async () => {
		const { mount, requests } = await startCircuitSchedule();
		const serviceHeading = [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === "Remain Spiritually Awake");
		const serviceCard = serviceHeading?.closest("article");
		const serviceDetails = serviceCard?.querySelector("details");
		const serviceSummary = serviceDetails?.querySelector("summary");
		if (!serviceDetails || !serviceSummary) throw new Error("Service Talk settings were not rendered.");
		serviceSummary.click();
		expect(serviceDetails.open).toBe(true);
		buttonNamed("Edit Service Talk details", serviceCard as HTMLElement).click();
		const dialog = await waitForElement<HTMLElement>('[role="dialog"]');
		const overseer = dialog.querySelector<HTMLInputElement>('input[name="circuitOverseerName"]');
		const title = dialog.querySelector<HTMLInputElement>('input[name="serviceTalkTitle"]');
		expect(overseer?.value).toBe("Snapshotted Overseer");
		expect(overseer?.value).not.toBe("New Settings Overseer");
		expect(title?.value).toBe("Remain Spiritually Awake");
		expect(document.activeElement).toBe(title);
		expect(dialog.querySelector('[name="closingSongNumber"]')).toBeNull();
		expect(dialog.querySelector('[name="label"]')).toBeNull();
		expect(dialog.querySelector('[name="startDate"]')).toBeNull();
		expect(dialog.querySelector('[name="endDate"]')).toBeNull();
		expect(dialog.querySelector('[name="notes"]')).toBeNull();
		expect(requests).toContainEqual({ path: "events/visit-1", method: "GET", body: null });

		if (!overseer || !title) throw new Error("Service Talk controls were not rendered.");
		overseer.value = "Updated Circuit Overseer";
		title.value = "Strengthen Your Faith";
		dialog.querySelector<HTMLFormElement>("form")?.requestSubmit();

		await vi.waitFor(() => {
			expect(requests).toContainEqual({
				path: "events/visit-1",
				method: "PATCH",
				body: {
					circuitOverseerName: "Updated Circuit Overseer",
					serviceTalkTitle: "Strengthen Your Faith",
				},
			});
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Strengthen Your Faith"));
		expect(mount.textContent).toContain("Updated Circuit Overseer");
		expect(mount.textContent).not.toContain("Remain Spiritually Awake");
		expect(document.activeElement?.textContent).toBe("Part settings");
	});

	it("shows a student part's study point, and offers the field for student parts only", async () => {
		const reading = {
			id: "reading", section: "treasures", partNumber: 3, title: "Bible Reading",
			duration: 4, partType: "bibleReading", studyPoint: "th study 10", assignments: [],
		};
		const { mount, requests } = await startCircuitSchedule({}, {
			parts: [reading, ...circuitWeek().parts] as ReturnType<typeof circuitWeek>["parts"],
		});
		const card = (title: string) => [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === title)?.closest("article") as HTMLElement;
		expect(card("Bible Reading").textContent).toContain("4 min · bibleReading · Study point: th study 10");
		expect(card("Local Needs").textContent).not.toContain("Study point");

		buttonNamed("Edit part details", card("Bible Reading")).click();
		const dialog = await waitForElement<HTMLElement>('[role="dialog"]');
		const point = dialog.querySelector<HTMLInputElement>('input[name="studyPoint"]')!;
		const type = dialog.querySelector<HTMLSelectElement>('select[name="partType"]')!;
		const section = dialog.querySelector<HTMLSelectElement>('select[name="section"]')!;
		const choose = (control: HTMLSelectElement, value: string) => {
			control.value = value;
			control.dispatchEvent(new Event("change", { bubbles: true }));
		};
		const hidden = () => point.closest("label")!.hidden;
		expect(point.value).toBe("th study 10");
		expect(point.maxLength).toBe(120);
		expect(hidden()).toBe(false);
		choose(type, "talk");
		expect(hidden()).toBe(true);
		choose(section, "ministry");
		expect(hidden()).toBe(false);
		choose(type, "whatWouldYouSay");
		expect(hidden()).toBe(true);
		choose(section, "treasures");
		choose(type, "bibleReading");
		point.value = "th study 11";
		dialog.querySelector<HTMLFormElement>("form")?.requestSubmit();
		await vi.waitFor(() => expect(requests).toContainEqual({
			path: "parts/reading",
			method: "PATCH",
			body: expect.objectContaining({ partType: "bibleReading", studyPoint: "th study 11" }),
		}));
	});

	it("sets the title and the assistant when a part becomes a talk by the chairman, whose name nobody chooses", async () => {
		const part = {
			id: "ministry", section: "ministry", partNumber: 8, title: "Making Disciples",
			duration: 2, partType: "makingDisciples", requiresAssistant: true, assignments: [] as unknown[],
		};
		const { mount, requests } = await startCircuitSchedule({}, {
			parts: [part, { ...part, id: "talk", title: "Talk by chairman", partType: "chairmanTalk", requiresAssistant: false }, ...circuitWeek().parts] as ReturnType<typeof circuitWeek>["parts"],
		});
		const card = (title: string) => [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === title)?.closest("article") as HTMLElement;
		expect(card("Making Disciples").querySelectorAll(".clm-schedule-role")).toHaveLength(2);
		expect(card("Talk by chairman").querySelectorAll(".clm-schedule-role")).toHaveLength(1);
		expect(card("Talk by chairman").querySelector(".clm-assignment-slot.is-derived")?.getAttribute("aria-label")).toContain("Set the meeting chairman first");

		buttonNamed("Edit part details", card("Making Disciples")).click();
		const dialog = await waitForElement<HTMLElement>('[role="dialog"]');
		const type = dialog.querySelector<HTMLSelectElement>('select[name="partType"]')!;
		const choose = (value: string) => { type.value = value; type.dispatchEvent(new Event("change", { bubbles: true })); };
		const fields = () => [
			dialog.querySelector<HTMLInputElement>('input[name="title"]')!.value,
			dialog.querySelector<HTMLInputElement>('input[name="requiresAssistant"]')!.checked,
		];
		choose("chairmanTalk");
		expect(fields()).toEqual(["Talk by chairman", false]);
		// Chosen by mistake: the part's own title and assistant come back.
		choose("makingDisciples");
		expect(fields()).toEqual(["Making Disciples", true]);
		choose("chairmanTalk");
		dialog.querySelector<HTMLFormElement>("form")?.requestSubmit();
		await vi.waitFor(() => expect(requests.find(({ method }) => method === "PATCH")).toMatchObject({
			path: "parts/ministry",
			body: { title: "Talk by chairman", partType: "chairmanTalk", requiresAssistant: false },
		}));
	});

	it("allows a known Service Talk title to be saved while the circuit overseer is still TBD", async () => {
		const { mount, requests } = await startCircuitSchedule({
			circuitOverseerName: "",
			serviceTalkTitle: "",
			closingSongNumber: 151,
		});
		const serviceHeading = [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === "Service Talk — title TBD");
		const serviceCard = serviceHeading?.closest("article");
		expect(serviceCard?.querySelector("details")?.open).toBe(true);
		buttonNamed("Edit Service Talk details", serviceCard as HTMLElement).click();
		const dialog = await waitForElement<HTMLElement>('[role="dialog"]');
		const overseer = dialog.querySelector<HTMLInputElement>('input[name="circuitOverseerName"]');
		const title = dialog.querySelector<HTMLInputElement>('input[name="serviceTalkTitle"]');
		expect(overseer?.value).toBe("");
		expect(overseer?.required).toBe(false);
		expect(title?.value).toBe("");
		expect(document.activeElement).toBe(title);

		if (!title) throw new Error("Service Talk title control was not rendered.");
		title.value = "Keep On the Watch";
		dialog.querySelector<HTMLFormElement>("form")?.requestSubmit();

		await vi.waitFor(() => {
			expect(requests).toContainEqual({
				path: "events/visit-1",
				method: "PATCH",
				body: {
					circuitOverseerName: "",
					serviceTalkTitle: "Keep On the Watch",
				},
			});
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Keep On the Watch"));
		expect(mount.textContent).toContain("Name TBD");
	});

	it("saves only the closing song number, rerenders it, and can restore TBD", async () => {
		const { mount, requests } = await startCircuitSchedule();
		const closingHeading = [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === "Song TBD and Prayer");
		const closingCard = closingHeading?.closest("article");
		buttonNamed("Edit closing song number", closingCard as HTMLElement).click();
		const dialog = await waitForElement<HTMLElement>('[role="dialog"]');
		const song = dialog.querySelector<HTMLInputElement>('input[name="closingSongNumber"]');
		expect(song?.value).toBe("");
		expect(document.activeElement).toBe(song);
		expect(dialog.querySelector('[name="circuitOverseerName"]')).toBeNull();
		expect(dialog.querySelector('[name="serviceTalkTitle"]')).toBeNull();
		expect(dialog.querySelector('[name="label"]')).toBeNull();
		expect(dialog.querySelector('[name="notes"]')).toBeNull();
		expect(requests).toContainEqual({ path: "events/visit-1", method: "GET", body: null });

		if (!song) throw new Error("Closing song control was not rendered.");
		song.value = "151";
		dialog.querySelector<HTMLFormElement>("form")?.requestSubmit();

		await vi.waitFor(() => {
			expect(requests).toContainEqual({
				path: "events/visit-1",
				method: "PATCH",
				body: { closingSongNumber: 151 },
			});
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Song 151 and Prayer"));
		expect(mount.textContent).not.toContain("Song number TBD");
		expect(document.activeElement?.textContent).toBe("Part settings");
		await vi.waitFor(() => expect(document.querySelector('[role="dialog"]')).toBeNull());

		const updatedHeading = [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === "Song 151 and Prayer");
		const updatedCard = updatedHeading?.closest("article");
		const updatedDetails = updatedCard?.querySelector("details");
		if (!updatedDetails) throw new Error("Updated closing song settings were not rendered.");
		updatedDetails.open = true;
		buttonNamed("Edit closing song number", updatedCard as HTMLElement).click();
		const resetDialog = await waitForElement<HTMLElement>('[role="dialog"]');
		const resetSong = resetDialog.querySelector<HTMLInputElement>('input[name="closingSongNumber"]');
		if (!resetSong) throw new Error("Closing song reset control was not rendered.");
		resetSong.value = "";
		resetDialog.querySelector<HTMLFormElement>("form")?.requestSubmit();

		await vi.waitFor(() => {
			expect(requests).toContainEqual({
				path: "events/visit-1",
				method: "PATCH",
				body: { closingSongNumber: null },
			});
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Song TBD and Prayer"));
		expect(mount.textContent).toContain("Song number TBD");
	});

	const missingServiceSettingsCases: Array<[string, Record<string, unknown>, string]> = [
		["talk title", { serviceTalkTitle: "", circuitOverseerName: "Snapshotted Overseer" }, "Service Talk — title TBD"],
		["circuit overseer", { serviceTalkTitle: "Remain Spiritually Awake", circuitOverseerName: "" }, "Remain Spiritually Awake"],
	];
	it.each(missingServiceSettingsCases)("opens the Service Talk settings when its %s is missing", async (
		_missingField: string,
		overrides: Record<string, unknown>,
		heading: string,
	) => {
		const { mount } = await startCircuitSchedule({ ...overrides, closingSongNumber: 151 });
		const serviceHeading = [...mount.querySelectorAll("h4")]
			.find((candidate) => candidate.textContent === heading);
		const serviceCard = serviceHeading?.closest("article");
		const closingHeading = [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === "Song 151 and Prayer");
		const closingCard = closingHeading?.closest("article");

		expect(serviceCard?.querySelector("details")?.hasAttribute("open")).toBe(true);
		expect(closingCard?.querySelector("details")?.hasAttribute("open")).toBe(false);
	});

	it("does not attach inline event editors when circuit-visit events conflict", async () => {
		const { mount } = await startCircuitSchedule({}, { circuitVisitConflict: true });
		const serviceHeading = [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === "Remain Spiritually Awake");
		const closingHeading = [...mount.querySelectorAll("h4")]
			.find((heading) => heading.textContent === "Song TBD and Prayer");
		expect(serviceHeading?.closest("article")?.querySelector("details")).toBeNull();
		expect(closingHeading?.closest("article")?.querySelector("details")).toBeNull();
		expect(mount.textContent).toContain("More than one circuit visit is saved for this meeting week.");
	});
});
