import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

// The WordPress console's congregation events (plugin 0.1.234): the event
// table names each type as the dialog does, the dialog says titles are public,
// and an event says which of its week's meetings it cancels.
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

const events = [
	{
		id: "event-branch-2",
		type: "branch-visit",
		label: "Zone talk stream",
		startDate: "2026-09-20",
		endDate: "2026-09-20",
		notes: null,
		circuitOverseerName: null,
		serviceTalkTitle: null,
		closingSongNumber: null,
	},
	{
		id: "event-circuit-1",
		type: "circuit-visit",
		label: "CO visit",
		startDate: "2026-09-28",
		endDate: "2026-10-04",
		notes: null,
		circuitOverseerName: "Samuel Ndlovu",
		serviceTalkTitle: null,
		closingSongNumber: null,
	},
];

function stubFetch(routes: (path: string, method: string, body: unknown) => unknown): void {
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		const data = routes(path, method, init?.body ? JSON.parse(String(init.body)) : null);
		if (data === undefined) throw new Error(`Unexpected request: ${method} ${url.href}`);
		return response(data);
	}));
}

function mount(module: string, caps: Record<string, boolean>): HTMLElement {
	document.body.innerHTML = `<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="${module}"></div>`;
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module,
			locale: "en_ZA",
			caps,
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {
				circuitOverseerName: "Samuel Ndlovu",
				cancellingEventTypes: ["assembly", "convention"],
				supportRoles: {
					attendant1: { label: "Attendant", enabled: true, meetingScope: "both" },
					usher: { label: "Usher", enabled: true, meetingScope: "midweek" },
				},
			},
			congregationProfileReadable: true,
		},
	});
	window.eval(adminScript);
	const root = document.querySelector<HTMLElement>("#clm-overseer-app");
	if (!root) throw new Error("The admin mount was not rendered.");
	return root;
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("WordPress console congregation events", () => {
	it("names event types in the table and says titles are shown to publishers", async () => {
		stubFetch((path) => {
			if (path === "ui-preferences") return { siteDate: "2026-09-15", scheduleArchivedMonths: [], showPreviousMonthInline: false };
			if (path === "groups") return [];
			if (path === "events") return events;
			if (path === "schedule/months") return { months: ["2026-09"] };
			if (path === "schedule/revisions") return { assignmentCount: 0, stateToken: "a".repeat(64), revisions: [] };
			if (path === "weeks") return [];
			return undefined;
		});
		const root = mount("schedule", { clm_manage_meeting_program: true });
		await vi.waitFor(() => expect(root.textContent).toContain("Zone talk stream"));
		const cells = [...root.querySelectorAll("td")].map((cell) => cell.textContent);
		expect(cells).toContain("Special branch visit streaming");
		expect(cells).toContain("Circuit visit");
		expect(cells).not.toContain("branch-visit");
		expect(cells).not.toContain("circuit-visit");

		const add = [...root.querySelectorAll("button")].find((button) => button.textContent?.trim() === "Add an event");
		if (!add) throw new Error("Add an event was not rendered.");
		add.click();
		const dialog = await vi.waitFor(() => {
			const found = document.querySelector<HTMLElement>('[role="dialog"]');
			if (!found) throw new Error("No dialog yet.");
			return found;
		});
		const label = dialog.querySelector<HTMLInputElement>('input[name="label"]');
		const hintId = label?.getAttribute("aria-describedby") || "";
		expect(document.getElementById(hintId)?.textContent).toBe("Titles are shown to all publishers in the app.");
		const typeOptions = [...dialog.querySelectorAll<HTMLOptionElement>('select[name="type"] option')]
			.map((option) => [option.value, option.textContent]);
		expect(typeOptions).toContainEqual(["branch-visit", "Special branch visit streaming"]);
		expect(dialog.querySelector('textarea[name="notes"]')?.getAttribute("maxlength")).toBe("2000");
	});

	it("asks which meetings an event cancels, starting from the type's setting, and never for a circuit visit", async () => {
		const sent: { path: string; method: string; body: Record<string, unknown> }[] = [];
		stubFetch((path, method, body) => {
			if (method !== "GET") {
				sent.push({ path, method, body: body as Record<string, unknown> });
				return { id: "event-new", ...(method === "POST" ? { talkNotice: "A public talk is planned for Sunday 27 September 2026." } : {}) };
			}
			if (path === "ui-preferences") return { siteDate: "2026-09-15", scheduleArchivedMonths: [], showPreviousMonthInline: false };
			if (path === "events") return [{ ...events[0], type: "assembly", label: "Circuit assembly", cancelsMidweek: false, cancelsWeekend: true }];
			if (path === "schedule/months") return { months: ["2026-09"] };
			if (path === "schedule/revisions") return { assignmentCount: 0, stateToken: "a".repeat(64), revisions: [] };
			return [];
		});
		const root = mount("schedule", { clm_manage_meeting_program: true });
		await vi.waitFor(() => expect(root.textContent).toContain("Cancels: weekend meeting"));
		const open = async (text: string) => {
			[...root.querySelectorAll("button")].find((button) => button.textContent?.trim() === text)?.click();
			return vi.waitFor(() => {
				const found = document.querySelector<HTMLFormElement>('[role="dialog"] form, form[role="dialog"], [role="dialog"]');
				if (!found) throw new Error("No dialog yet.");
				return found;
			});
		};
		const box = (dialog: HTMLElement, name: string) => dialog.querySelector<HTMLInputElement>(`input[name="${name}"]`) as HTMLInputElement;
		const boxes = (dialog: HTMLElement) => [box(dialog, "cancelsMidweek").checked, box(dialog, "cancelsWeekend").checked];
		const choose = (dialog: HTMLElement, type: string) => {
			const select = dialog.querySelector<HTMLSelectElement>('select[name="type"]') as HTMLSelectElement;
			select.value = type;
			select.dispatchEvent(new Event("change", { bubbles: true }));
		};
		const submit = (dialog: HTMLElement) => {
			box(dialog, "startDate").value = "2026-09-26";
			box(dialog, "endDate").value = "2026-09-26";
			box(dialog, "label").form?.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
		};

		const add = await open("Add an event");
		expect(boxes(add)).toEqual([true, true]);
		choose(add, "memorial");
		expect(boxes(add)).toEqual([false, false]);
		choose(add, "assembly");
		expect(boxes(add)).toEqual([true, true]);
		box(add, "cancelsMidweek").checked = false;
		submit(add);
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0].body).toMatchObject({ type: "assembly", cancelsMidweek: false, cancelsWeekend: true });

		await vi.waitFor(() => expect(document.querySelector('[role="dialog"]')).toBeNull());
		await vi.waitFor(() => expect(root.textContent).toContain("Event added. A public talk is planned for Sunday 27 September 2026."));
		expect(root.textContent).toContain("Cancels: weekend meeting");
		const edit = await open("Edit event");
		expect(boxes(edit)).toEqual([false, true]);
		choose(edit, "circuit-visit");
		expect(box(edit, "cancelsMidweek").closest("fieldset")?.hidden).toBe(true);
		submit(edit);
		await vi.waitFor(() => expect(sent).toHaveLength(2));
		expect(sent[1].body).toMatchObject({ type: "circuit-visit" });
		expect(sent[1].body).not.toHaveProperty("cancelsMidweek");
		expect(sent[1].body).not.toHaveProperty("cancelsWeekend");
	});

	it("closes only the cancelled meeting on the schedule and the support roster", async () => {
		const week = (id: string, midweekCancelled: boolean, weekendCancelled: boolean) => ({
			id, weekDate: id, month: 9, year: 2026, bibleReading: "Genesis 1",
			nominalMeetingDate: "2026-09-24", meetingDate: midweekCancelled ? null : "2026-09-24", weekendDate: "2026-09-27",
			cancelled: midweekCancelled && weekendCancelled, midweekCancelled, weekendCancelled,
			circuitVisit: false, rescheduled: false, assignments: {},
		});
		const weeks = [week("NO MIDWEEK", true, false), week("NO WEEKEND", false, true), week("NEITHER", true, true)];
		stubFetch((path) => {
			if (path === "ui-preferences") return { siteDate: "2026-09-15", scheduleArchivedMonths: [], supportArchivedMonths: [], showPreviousMonthInline: false };
			if (path === "schedule/months") return { months: ["2026-09"] };
			if (path === "schedule/revisions" || path === "support/revisions") return { assignmentCount: 0, autoFillCount: 0, stateToken: "a".repeat(64), revisions: [] };
			if (path === "weeks") return weeks;
			if (path === "support") return { weeks };
			if (path === "participants/directory") return { participants: [{ id: "sam", groupId: 1, firstName: "Sam", lastName: "Staying", gender: "M", active: true, leaveDate: null }] };
			return [];
		});
		const schedule = mount("schedule", { clm_manage_meeting_program: true });
		await vi.waitFor(() => expect(schedule.querySelectorAll(".clm-schedule-week-card")).toHaveLength(3));
		const cards = [...schedule.querySelectorAll(".clm-schedule-week-card")];
		const canAssign = cards.map((card) => ![...card.querySelectorAll("button")].find((button) => button.textContent === "Assign people")?.disabled);
		expect(canAssign).toEqual([false, true, false]);
		expect(cards[0].textContent).toContain("Midweek meeting cancelled — assignments are unavailable for this week.");
		expect(cards[1].textContent).toContain("No weekend meeting this week.");
		expect(cards[2].textContent).toContain("Meeting cancelled — assignments are unavailable for this week.");

		const support = mount("support", { clm_manage_support_roster: true });
		const picker = (role: string, id: string) => support.querySelector(`select[aria-label="${role} assignment for ${id}"]`);
		await vi.waitFor(() => expect(picker("Attendant", "NO WEEKEND")).not.toBeNull());
		// Both duties are open while their meeting is held; the midweek-only one is not without it.
		expect(["NO MIDWEEK", "NO WEEKEND", "NEITHER"].map((id) => [picker("Attendant", id) !== null, picker("Usher", id) !== null]))
			.toEqual([[true, false], [true, true], [false, false]]);
		expect(support.textContent).toContain("Midweek meeting cancelled");
		expect(support.textContent).not.toContain("Date needs review");
	});
});
