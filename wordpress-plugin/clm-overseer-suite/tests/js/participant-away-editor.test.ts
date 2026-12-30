import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

// Exercise the shipped admin IIFE as a user would, including its REST payload.
const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

type AwayPeriod = {
	start: string;
	end: string;
	days: string;
	note: string;
};

type Participant = Record<string, unknown> & {
	id: string;
	firstName: string;
	lastName: string;
	isBaptized?: boolean;
	awayPeriods: AwayPeriod[] | null;
	availabilityReadable: boolean;
	privateFieldsReadable: boolean;
};

const participant = (overrides: Partial<Participant> = {}): Participant => ({
	id: "person-1",
	firstName: "Ada",
	lastName: "Example",
	gender: "F",
	groupId: 1,
	groupLabel: "North",
	rating: 3,
	recommendationPercentage: 100,
	active: true,
	isBaptized: true,
	isExcludedFromMeetingParts: false,
	isElder: false,
	isMinisterialServant: false,
	notes: null,
	privateFieldsReadable: true,
	availabilityReadable: true,
	awayPeriods: [],
	...overrides,
});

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

async function waitForButton(name: string, root: ParentNode = document): Promise<HTMLButtonElement> {
	await vi.waitFor(() => expect([...root.querySelectorAll("button")].some((button) => button.textContent?.trim() === name)).toBe(true));
	return buttonNamed(name, root);
}

function setValue(control: HTMLInputElement | HTMLSelectElement, value: string, eventName = "input"): void {
	control.value = value;
	control.dispatchEvent(new Event(eventName, { bubbles: true }));
}

async function openEditor(
	detailOverrides: Partial<Participant> = {},
	summaryOverrides: Partial<Participant> = {},
): Promise<{ putBodies: Array<Record<string, unknown>>; dialog: HTMLElement }> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="participants"></div>';
	const detail = participant(detailOverrides);
	const summary = {
		...Object.fromEntries(
			Object.entries(detail).filter(([key]) => !["notes", "awayPeriods", "availabilityReadable", "privateFieldsReadable"].includes(key)),
		),
		...summaryOverrides,
	};
	const putBodies: Array<Record<string, unknown>> = [];

	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "participants",
			locale: "en_ZA",
			caps: { clm_manage_group_members: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {
				midweekMeetingDay: "thursday",
				weekendMeetingDay: "sunday",
			},
			congregationProfileReadable: true,
		},
		confirm: vi.fn(() => true),
	});

	const fetchMock = vi.fn(async (request: string | URL | Request, options: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(options.method || "GET").toUpperCase();
		if (path === "me") return response({ groups: [{ id: 1, label: "North" }] });
		if (path === "participants/person-1" && method === "GET") return response(detail);
		if (path === "participants/person-1" && method === "PUT") {
			putBodies.push(JSON.parse(String(options.body || "{}")) as Record<string, unknown>);
			return response({ ...detail, ...putBodies.at(-1) });
		}
		if (path === "participants" && method === "GET") return response([summary]);
		throw new Error(`Unexpected request: ${method} ${url.href}`);
	});
	vi.stubGlobal("fetch", fetchMock);

	window.eval(adminScript);
	(await waitForButton("Edit", await waitForElement<HTMLElement>("#clm-overseer-app"))).click();
	const dialog = await waitForElement<HTMLElement>(".clm-dialog");
	return { putBodies, dialog };
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("participant away-date editor", () => {
	it("defaults a legacy participant to baptized and submits an explicit unbaptized choice", async () => {
		const { dialog, putBodies } = await openEditor({ isBaptized: undefined });
		const baptized = dialog.querySelector<HTMLInputElement>('input[name="isBaptized"]') as HTMLInputElement;
		expect(baptized.checked).toBe(true);
		baptized.click();
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].isBaptized).toBe(false);
	});

	it("shows an explicitly unbaptized participant unchecked and can mark them baptized", async () => {
		const { dialog, putBodies } = await openEditor({ isBaptized: false });
		const baptized = dialog.querySelector<HTMLInputElement>('input[name="isBaptized"]') as HTMLInputElement;
		expect(baptized.checked).toBe(false);
		baptized.click();
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].isBaptized).toBe(true);
	});

	it("adds, rerenders, removes, announces, and serializes a cross-month period", async () => {
		const { dialog, putBodies } = await openEditor();
		buttonNamed("Add away period", dialog).click();
		let row = await waitForElement<HTMLElement>(".clm-away-editor-row", dialog);
		setValue(row.querySelector('input[type="date"]') as HTMLInputElement, "2026-08-04");
		setValue(row.querySelectorAll('input[type="date"]')[1] as HTMLInputElement, "2026-09-01");
		setValue(row.querySelector('input[type="text"]') as HTMLInputElement, "Holiday");

		buttonNamed("Add away period", dialog).click();
		expect(dialog.querySelectorAll(".clm-away-editor-row")).toHaveLength(2);
		buttonNamed("Remove", dialog.querySelectorAll(".clm-away-editor-row")[1]).click();
		await vi.waitFor(() => expect(dialog.querySelector('.clm-away-editor > [role="status"].clm-sr-only')?.textContent).toBe("Away period 2 removed."));

		row = dialog.querySelector(".clm-away-editor-row") as HTMLElement;
		expect((row.querySelectorAll('input[type="date"]')[0] as HTMLInputElement).value).toBe("2026-08-04");
		expect((row.querySelectorAll('input[type="date"]')[1] as HTMLInputElement).value).toBe("2026-09-01");
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].awayPeriods).toEqual([
			{ start: "2026-08-04", end: "2026-09-01", days: "both", note: "Holiday" },
		]);
		expect(putBodies[0]).not.toHaveProperty("notes");
	});

	it("lets users shift a range forward in From-then-To order", async () => {
		const { dialog, putBodies } = await openEditor({
			awayPeriods: [{ start: "2026-08-04", end: "2026-09-01", days: "both", note: "Holiday" }],
		});
		const dates = dialog.querySelectorAll<HTMLInputElement>('.clm-away-editor-row input[type="date"]');
		expect(dates[0].hasAttribute("max")).toBe(false);
		setValue(dates[0], "2026-09-05");
		expect(dates[1].value).toBe("2026-09-05");
		setValue(dates[1], "2026-09-10");
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].awayPeriods).toEqual([
			{ start: "2026-09-05", end: "2026-09-10", days: "both", note: "Holiday" },
		]);
	});

	it("round-trips 200 Unicode characters and rejects the 201st", async () => {
		const validNote = "😀".repeat(200);
		const { dialog, putBodies } = await openEditor({
			awayPeriods: [{ start: "2026-08-04", end: "2026-09-01", days: "both", note: validNote }],
		});
		const note = dialog.querySelector<HTMLInputElement>('.clm-away-editor-row input[type="text"]') as HTMLInputElement;
		expect(note.value).toBe(validNote);
		setValue(note, `${validNote}😀`);
		buttonNamed("Update", dialog).click();
		await vi.waitFor(() => expect(dialog.querySelector(".clm-dialog-error")?.textContent).toContain("no more than 200 characters"));
		expect(putBodies).toHaveLength(0);

		setValue(note, validNote);
		buttonNamed("Update", dialog).click();
		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect((putBodies[0].awayPeriods as AwayPeriod[])[0].note).toBe(validNote);
	});

	it("preserves legacy scope aliases when another field in the period changes", async () => {
		const { dialog, putBodies } = await openEditor({
			awayPeriods: [{ start: "2026-08-04", end: "2026-09-01", days: "thursday", note: "" }],
		});
		expect(dialog.querySelector<HTMLSelectElement>(".clm-away-editor-row select")?.value).toBe("midweek");
		setValue(dialog.querySelector<HTMLInputElement>('.clm-away-editor-row input[type="text"]') as HTMLInputElement, "Conference");
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect((putBodies[0].awayPeriods as AwayPeriod[])[0].days).toBe("thursday");
	});

	it("persists a meeting-scope-only change", async () => {
		const { dialog, putBodies } = await openEditor({
			awayPeriods: [{ start: "2026-08-04", end: "2026-09-01", days: "both", note: "Holiday" }],
		});
		setValue(dialog.querySelector<HTMLSelectElement>(".clm-away-editor-row select") as HTMLSelectElement, "weekend", "change");
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].awayPeriods).toEqual([
			{ start: "2026-08-04", end: "2026-09-01", days: "weekend", note: "Holiday" },
		]);
	});

	it("locks unreadable availability and omits private fields from unrelated updates", async () => {
		const { dialog, putBodies } = await openEditor({ availabilityReadable: false, awayPeriods: null, notes: "Private" });
		const editor = dialog.querySelector<HTMLElement>(".clm-away-editor") as HTMLElement;
		const unavailable = editor.querySelector<HTMLElement>(".clm-away-editor-unavailable") as HTMLElement;
		const addButton = buttonNamed("Add away period", editor);
		expect(unavailable.textContent).toContain("could not be read safely");
		expect(editor.getAttribute("aria-describedby")).toBe(unavailable.id);
		expect(addButton.getAttribute("aria-describedby")).toBe(unavailable.id);
		expect(editor.querySelector("#clm-away-editor-help")).toBeNull();
		expect(addButton.disabled).toBe(true);
		expect((dialog.querySelector('textarea[name="notes"]') as HTMLTextAreaElement).disabled).toBe(false);
		setValue(dialog.querySelector<HTMLInputElement>('input[name="firstName"]') as HTMLInputElement, "Grace");
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0]).not.toHaveProperty("awayPeriods");
		expect(putBodies[0]).not.toHaveProperty("notes");
		expect(putBodies[0].firstName).toBe("Grace");
	});

	it("offers an explicit repair request for unreadable availability", async () => {
		const { dialog, putBodies } = await openEditor({ availabilityReadable: false, awayPeriods: null, notes: "Private" });
		const repair = dialog.querySelector<HTMLInputElement>(".clm-away-editor-repair input") as HTMLInputElement;
		expect(repair).not.toBeNull();
		expect(repair.closest("label")?.textContent).toContain("Reset the unreadable away dates");
		repair.click();
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].repairAvailability).toBe(true);
		expect(putBodies[0]).not.toHaveProperty("resetUnreadablePrivatePayload");
		expect(putBodies[0]).not.toHaveProperty("awayPeriods");
		expect(putBodies[0]).not.toHaveProperty("notes");
	});

	it("locks every private control when the encrypted private payload is unreadable", async () => {
		const { dialog, putBodies } = await openEditor({
			privateFieldsReadable: false,
			availabilityReadable: false,
			awayPeriods: null,
			notes: null,
		});
		const editor = dialog.querySelector<HTMLElement>(".clm-away-editor") as HTMLElement;
		const unavailable = editor.querySelector<HTMLElement>(".clm-away-editor-unavailable") as HTMLElement;
		const notes = dialog.querySelector<HTMLTextAreaElement>('textarea[name="notes"]') as HTMLTextAreaElement;
		expect(unavailable.textContent).toContain("encrypted private details could not be read safely");
		expect(notes.disabled).toBe(true);
		expect(notes.getAttribute("aria-describedby")).toBe(unavailable.id);
		expect(buttonNamed("Add away period", editor).disabled).toBe(true);
		expect(dialog.querySelector(".clm-away-editor-repair")?.textContent).toContain("permanently clear the unreadable private notes");
		setValue(dialog.querySelector<HTMLInputElement>('input[name="firstName"]') as HTMLInputElement, "Grace");
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0]).not.toHaveProperty("awayPeriods");
		expect(putBodies[0]).not.toHaveProperty("notes");
		expect(putBodies[0].firstName).toBe("Grace");
	});

	it("sends separate destructive consent when repairing an unreadable encrypted payload", async () => {
		const { dialog, putBodies } = await openEditor({
			privateFieldsReadable: false,
			availabilityReadable: false,
			awayPeriods: null,
			notes: null,
		});
		(dialog.querySelector<HTMLInputElement>(".clm-away-editor-repair input") as HTMLInputElement).click();
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].repairAvailability).toBe(true);
		expect(putBodies[0].resetUnreadablePrivatePayload).toBe(true);
		expect(putBodies[0]).not.toHaveProperty("awayPeriods");
		expect(putBodies[0]).not.toHaveProperty("notes");
	});

	it("locks an unsupported stored scope instead of silently changing it to both meetings", async () => {
		const { dialog, putBodies } = await openEditor({
			awayPeriods: [{ start: "2026-08-04", end: "2026-09-01", days: "future-scope", note: "Holiday" }],
		});
		expect(dialog.querySelector(".clm-away-editor-unavailable")?.textContent).toContain("could not be read safely");
		expect(buttonNamed("Add away period", dialog).disabled).toBe(true);
		setValue(dialog.querySelector<HTMLInputElement>('input[name="firstName"]') as HTMLInputElement, "Grace");
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0]).not.toHaveProperty("awayPeriods");
		expect(putBodies[0].firstName).toBe("Grace");
	});

	it("omits an untouched valid editor so concurrent availability remains intact", async () => {
		const { dialog, putBodies } = await openEditor({
			awayPeriods: [{ start: "2026-08-04", end: "2026-09-01", days: "sunday", note: "Holiday" }],
		});
		setValue(dialog.querySelector<HTMLInputElement>('input[name="lastName"]') as HTMLInputElement, "Updated");
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0]).not.toHaveProperty("awayPeriods");
		expect(putBodies[0].lastName).toBe("Updated");
	});

	it("omits an untouched private note after textarea line-ending normalization", async () => {
		const { dialog, putBodies } = await openEditor({ notes: "First line\r\nSecond line\rThird line" });
		expect(dialog.querySelector<HTMLTextAreaElement>('textarea[name="notes"]')?.value).toBe("First line\nSecond line\nThird line");
		setValue(dialog.querySelector<HTMLInputElement>('input[name="lastName"]') as HTMLInputElement, "Updated");
		buttonNamed("Update", dialog).click();

		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0]).not.toHaveProperty("notes");
		expect(putBodies[0].lastName).toBe("Updated");
	});
});
