import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

// "Do not use for meeting parts" keeps the auto-assignment frequency at 0%.
const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

type Row = { id: string; firstName: string; isExcludedFromMeetingParts: boolean; recommendationPercentage: number } & Record<string, unknown>;

const response = (data: unknown): Response => ({
	ok: true,
	status: 200,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

const person = (id: string, firstName: string, isExcludedFromMeetingParts: boolean, recommendationPercentage: number): Row => ({
	id, groupId: 1, groupLabel: "North", firstName, lastName: "Example", gender: "F",
	active: true, isBaptized: true, isElder: false, isMinisterialServant: false, isExcludedFromMeetingParts,
	isCleaningCoordinator: false, isTerritoryServant: false, rating: 3, recommendationPercentage,
	notes: null, privateFieldsReadable: true, availabilityReadable: true, awayPeriods: [],
});

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")].find((button) => button.textContent?.trim() === name);
	if (!match) throw new Error(`Button not found: ${name}`);
	return match as HTMLButtonElement;
}

async function mountParticipants(participants: Row[]) {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="participants"></div>';
	const sent: Array<Record<string, unknown>> = [];
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "participants",
			locale: "en_ZA",
			siteDate: "2030-01-01",
			caps: { clm_access_console: true, clm_view_group_members: true, clm_manage_group_members: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init.method || "GET").toUpperCase();
		if (path === "participants" && method === "GET") return response({ participants });
		if (path === "me" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
		const one = participants.find((row) => path === `participants/${row.id}`);
		if (one && method === "GET") return response(one);
		if (method === "PUT" || method === "POST") {
			sent.push(JSON.parse(String(init.body || "{}")) as Record<string, unknown>);
			return response(path === "participants/bulk" ? { updated: (sent.at(-1)?.ids as string[]).length } : { ...one, ...sent.at(-1) });
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));
	window.eval(adminScript);
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
	await vi.waitFor(() => expect(mount.querySelectorAll(".clm-participant-table tbody tr")).toHaveLength(participants.length));
	return { mount, sent };
}

async function openForm(row: Row | null) {
	const { mount, sent } = await mountParticipants([row ?? person("person-1", "Ada", false, 100)]);
	buttonNamed(row ? "Edit" : "Add participant", mount).click();
	await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).not.toBeNull());
	const dialog = document.querySelector<HTMLElement>(".clm-dialog") as HTMLElement;
	const tick = dialog.querySelector<HTMLInputElement>('input[name="isExcludedFromMeetingParts"]') as HTMLInputElement;
	const frequency = dialog.querySelector<HTMLSelectElement>('select[name="recommendationPercentage"]') as HTMLSelectElement;
	return { dialog, frequency, sent, tick };
}

async function bulk(participants: Row[], names: string[], value: string) {
	const { mount, sent } = await mountParticipants(participants);
	for (const name of names) (mount.querySelector(`input[aria-label="Select ${name} Example"]`) as HTMLInputElement).click();
	const action = mount.querySelector<HTMLSelectElement>('select[name="participantBulkAction"]') as HTMLSelectElement;
	action.value = value;
	action.dispatchEvent(new Event("change", { bubbles: true }));
	buttonNamed("Apply", mount).click();
	return { sent };
}

const confirmation = async () => {
	await vi.waitFor(() => expect(document.querySelector(".clm-dialog-confirm")).not.toBeNull());
	return document.querySelector<HTMLElement>(".clm-dialog-confirm") as HTMLElement;
};

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("Do not use for meeting parts and the auto-assignment frequency", () => {
	it("goes to 0% with the tick, cannot be changed meanwhile, and is saved as 0", async () => {
		const { dialog, frequency, sent, tick } = await openForm(person("person-1", "Ada", false, 50));
		expect(frequency.value).toBe("50");
		expect(frequency.disabled).toBe(false);
		tick.click();
		expect(frequency.value).toBe("0");
		expect(frequency.disabled).toBe(true);
		buttonNamed("Update", dialog).click();
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0]).toMatchObject({ isExcludedFromMeetingParts: true, recommendationPercentage: 0 });
	});

	it("brings back the frequency from before when the tick is taken back in the same form", async () => {
		for (const before of [25, 0]) {
			const { frequency, tick } = await openForm(person("person-1", "Ada", false, before));
			tick.click();
			tick.click();
			expect(frequency.value).toBe(String(before));
			expect(frequency.disabled).toBe(false);
			document.body.replaceChildren();
		}
	});

	it("opens at 0% for somebody who has the tick, and goes to normal when it is cleared", async () => {
		const { dialog, frequency, sent, tick } = await openForm(person("person-1", "Ada", true, 0));
		expect(frequency.value).toBe("0");
		expect(frequency.disabled).toBe(true);
		tick.click();
		expect(frequency.value).toBe("100");
		expect(frequency.disabled).toBe(false);
		buttonNamed("Update", dialog).click();
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0]).toMatchObject({ isExcludedFromMeetingParts: false, recommendationPercentage: 100 });
	});

	it("starts a new publisher at normal", async () => {
		const { frequency } = await openForm(null);
		expect(frequency.value).toBe("100");
		expect(frequency.disabled).toBe(false);
	});

	it("says what a bulk change does to the frequency", async () => {
		await bulk([person("person-1", "Ada", false, 100)], ["Ada"], "meeting_parts_exclude");
		expect((await confirmation()).textContent).toContain("Auto-assignment frequency is set to 0%, also for the support roster.");
		document.body.replaceChildren();
		await bulk([person("person-1", "Ada", true, 0)], ["Ada"], "meeting_parts_allow");
		expect((await confirmation()).textContent).toContain("goes back to the normal auto-assignment frequency (100%)");
	});

	it("names how many stay at 0% in a bulk frequency change", async () => {
		const people = [person("person-1", "Ada", false, 100), person("person-2", "Grace", true, 0), person("person-3", "Ruth", true, 0)];
		const { sent } = await bulk(people, ["Ada", "Grace"], "frequency_50");
		const one = await confirmation();
		expect(one.textContent).toContain("1 of them has “Do not use for meeting parts” and stays at 0%.");
		buttonNamed("Apply change", one).click();
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0]).toMatchObject({ ids: ["person-1", "person-2"], patch: { recommendationPercentage: 50 } });
		document.body.replaceChildren();
		await bulk(people, ["Ada", "Grace", "Ruth"], "frequency_50");
		expect((await confirmation()).textContent).toContain("2 of them have “Do not use for meeting parts” and stay at 0%.");
	});

	it("does not send a frequency that nobody selected can get, but does set 0%", async () => {
		const people = [person("person-1", "Ada", true, 0)];
		const { sent } = await bulk(people, ["Ada"], "frequency_75");
		await vi.waitFor(() => expect(document.body.textContent).toContain("Choose “Allow meeting parts” first."));
		expect(document.querySelector(".clm-dialog-confirm")).toBeNull();
		expect(sent).toHaveLength(0);
		document.body.replaceChildren();
		await bulk(people, ["Ada"], "frequency_0");
		expect((await confirmation()).textContent).not.toContain("of them");
	});
});
