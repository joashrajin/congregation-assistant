import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

const response = (data: unknown, status = 200): Response => ({
	ok: status >= 200 && status < 300,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement | undefined {
	return [...root.querySelectorAll("button")]
		.find((button) => button.textContent?.trim() === name) as HTMLButtonElement | undefined;
}

type Person = { id: string; groupId: number; firstName: string; lastName: string; active: boolean; isTerritoryServant: boolean; rating: number; recommendationPercentage: number };

function mountParticipants(options: { caps: Record<string, boolean>; canChoose: boolean }) {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="participants"></div>';
	let participants: Person[] = [
		{ id: "person-1", groupId: 1, firstName: "Ada", lastName: "Example", active: true, isTerritoryServant: false, rating: 3, recommendationPercentage: 100 },
		{ id: "person-2", groupId: 1, firstName: "Grace", lastName: "Example", active: true, isTerritoryServant: true, rating: 3, recommendationPercentage: 100 },
		{ id: "person-3", groupId: 1, firstName: "Gone", lastName: "Example", active: false, isTerritoryServant: false, rating: 3, recommendationPercentage: 100 },
	];
	const tickBodies: Array<{ id: string; body: Record<string, unknown> }> = [];
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "participants",
			locale: "en_ZA",
			siteDate: "2030-01-01",
			caps: options.caps,
			canChooseTerritoryServants: options.canChoose,
			user: { id: 7, displayName: "Test Service Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init.method || "GET").toUpperCase();
		if (path === "participants" && method === "GET") return response({ participants });
		if (path === "me" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
		const tick = /^participants\/([^/]+)\/territory-servant$/.exec(path);
		if (tick && method === "PUT") {
			const id = decodeURIComponent(tick[1]);
			const body = JSON.parse(String(init.body || "{}")) as Record<string, unknown>;
			tickBodies.push({ id, body });
			participants = participants.map((person) => person.id === id ? { ...person, isTerritoryServant: body.isTerritoryServant === true } : person);
			return response({ id, isTerritoryServant: body.isTerritoryServant === true });
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));
	window.eval(adminScript);
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
	return { mount, tickBodies };
}

const rowOf = (mount: HTMLElement, name: string): HTMLTableRowElement => {
	const row = [...mount.querySelectorAll("tbody tr")].find((candidate) => candidate.textContent?.includes(name));
	if (!row) throw new Error(`Row not found: ${name}`);
	return row as HTMLTableRowElement;
};

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("territory servant tick in Edit participant", () => {
	it("lets the Service Overseer tick and untick from the read-only list via Edit participant", async () => {
		const { mount, tickBodies } = mountParticipants({
			caps: { clm_access_console: true, clm_view_group_members: true, clm_manage_territories: true },
			canChoose: true,
		});
		await vi.waitFor(() => expect(mount.querySelectorAll("tbody tr")).toHaveLength(3));
		expect(buttonNamed("Make territory servant", mount)).toBeUndefined();
		expect(buttonNamed("Remove territory servant", mount)).toBeUndefined();
		expect(buttonNamed("Edit", rowOf(mount, "Ada Example"))).toBeDefined();
		expect(buttonNamed("Edit", rowOf(mount, "Grace Example"))).toBeDefined();

		// Open Edit participant for Ada and tick Territory servant.
		buttonNamed("Edit", rowOf(mount, "Ada Example"))?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).not.toBeNull());
		let dialog = document.querySelector<HTMLElement>(".clm-dialog") as HTMLElement;
		let checkbox = dialog.querySelector<HTMLInputElement>('input[name="isTerritoryServant"]') as HTMLInputElement;
		expect(checkbox.checked).toBe(false);
		expect(checkbox.disabled).toBe(false);
		checkbox.click();
		buttonNamed("Update", dialog)?.click();
		await vi.waitFor(() => expect(tickBodies).toHaveLength(1));
		expect(tickBodies[0]).toEqual({ id: "person-1", body: { isTerritoryServant: true } });
		await vi.waitFor(() => expect(mount.textContent).toContain("Ada Example is now a territory servant."));
		expect(rowOf(mount, "Ada Example").textContent).toContain("Territory servant");

		// Open Edit participant for Grace and untick Territory servant.
		buttonNamed("Edit", rowOf(mount, "Grace Example"))?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).not.toBeNull());
		dialog = document.querySelector<HTMLElement>(".clm-dialog") as HTMLElement;
		checkbox = dialog.querySelector<HTMLInputElement>('input[name="isTerritoryServant"]') as HTMLInputElement;
		expect(checkbox.checked).toBe(true);
		checkbox.click();
		buttonNamed("Update", dialog)?.click();
		await vi.waitFor(() => expect(tickBodies).toHaveLength(2));
		expect(tickBodies[1]).toEqual({ id: "person-2", body: { isTerritoryServant: false } });
		await vi.waitFor(() => expect(mount.textContent).toContain("Grace Example is no longer a territory servant."));

		// Inactive non-servant opens with Territory servant disabled and sends nothing on Update.
		buttonNamed("Edit", rowOf(mount, "Gone Example"))?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).not.toBeNull());
		dialog = document.querySelector<HTMLElement>(".clm-dialog") as HTMLElement;
		checkbox = dialog.querySelector<HTMLInputElement>('input[name="isTerritoryServant"]') as HTMLInputElement;
		expect(checkbox.checked).toBe(false);
		expect(checkbox.disabled).toBe(true);
		buttonNamed("Update", dialog)?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
		expect(tickBodies).toHaveLength(2);
	});

	it("shows no row button for territory servant in the manager list (only Edit in dialog)", async () => {
		const { mount } = mountParticipants({
			caps: { clm_access_console: true, clm_view_group_members: true, clm_manage_group_members: true, clm_manage_territories: true },
			canChoose: true,
		});
		await vi.waitFor(() => expect(mount.querySelectorAll(".clm-participant-table tbody tr")).toHaveLength(3));
		const ada = rowOf(mount, "Ada Example");
		expect(buttonNamed("Edit", ada)).toBeDefined();
		expect(buttonNamed("Make territory servant", mount)).toBeUndefined();
		expect(buttonNamed("Remove territory servant", mount)).toBeUndefined();
	});

	it("shows no Edit button on read-only rows to anyone who may not choose", async () => {
		const { mount } = mountParticipants({
			caps: { clm_access_console: true, clm_view_group_members: true },
			canChoose: false,
		});
		await vi.waitFor(() => expect(mount.querySelectorAll("tbody tr")).toHaveLength(3));
		expect(buttonNamed("Edit", mount)).toBeUndefined();
		expect(buttonNamed("Make territory servant", mount)).toBeUndefined();
		expect(buttonNamed("Remove territory servant", mount)).toBeUndefined();
		// The badge still shows who is one.
		expect(rowOf(mount, "Grace Example").textContent).toContain("Territory servant");
	});
});

async function openEditDialog(options: { caps: Record<string, boolean>; canChoose: boolean; detail: Record<string, unknown>; open?: string }) {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="participants"></div>';
	const detail = {
		id: "person-2", groupId: 1, groupLabel: "North", firstName: "Grace", lastName: "Example", gender: "F",
		active: true, isBaptized: true, isElder: false, isMinisterialServant: false, isExcludedFromMeetingParts: false,
		isCleaningCoordinator: false, isTerritoryServant: false, rating: 3, recommendationPercentage: 100,
		notes: null, privateFieldsReadable: true, availabilityReadable: true, awayPeriods: [],
		...options.detail,
	};
	const putBodies: Array<Record<string, unknown>> = [];
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "participants",
			locale: "en_ZA",
			siteDate: "2030-01-01",
			caps: options.caps,
			canChooseTerritoryServants: options.canChoose,
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init.method || "GET").toUpperCase();
		if (path === "participants" && method === "GET") return response({ participants: [detail] });
		if (path === "me" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
		if (path === "participants/person-2" && method === "GET") return response(detail);
		if ((path === "participants/person-2" && method === "PUT") || (path === "participants" && method === "POST")) {
			putBodies.push(JSON.parse(String(init.body || "{}")) as Record<string, unknown>);
			return response({ ...detail, ...putBodies.at(-1) });
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));
	window.eval(adminScript);
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
	const open = options.open ?? "Edit";
	await vi.waitFor(() => expect(buttonNamed(open, mount)).toBeDefined());
	buttonNamed(open, mount)?.click();
	await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).not.toBeNull());
	const dialog = document.querySelector<HTMLElement>(".clm-dialog") as HTMLElement;
	const tick = (name: string) => dialog.querySelector<HTMLInputElement>(`input[name="${name}"]`) as HTMLInputElement;
	return { dialog, putBodies, tick };
}

describe("territory servant and cleaning coordinator ticks in the participant form", () => {
	const coordinator = { clm_access_console: true, clm_view_group_members: true, clm_manage_group_members: true, clm_manage_support_roster: true, clm_manage_territories: true };

	it("leaves out ticks the form did not change, so a tick changed from the list meanwhile is kept", async () => {
		const { dialog, putBodies, tick } = await openEditDialog({ caps: coordinator, canChoose: true, detail: { isTerritoryServant: true, isCleaningCoordinator: true } });
		expect(tick("isTerritoryServant").checked).toBe(true);
		expect(tick("isTerritoryServant").disabled).toBe(false);
		expect(tick("isCleaningCoordinator").checked).toBe(true);
		expect(tick("isCleaningCoordinator").disabled).toBe(false);
		buttonNamed("Update", dialog)?.click();
		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0]).not.toHaveProperty("isTerritoryServant");
		expect(putBodies[0]).not.toHaveProperty("isCleaningCoordinator");
		expect(putBodies[0].firstName).toBe("Grace");
	});

	it("leaves out the public witnessing approval it did not change, which the Public Witnessing page may have given meanwhile", async () => {
		const secretary = { clm_access_console: true, clm_view_group_members: true, clm_manage_group_members: true };
		const untouched = await openEditDialog({ caps: secretary, canChoose: false, detail: { isApprovedPublicWitnessing: false, isApprovedHallAttendant: false } });
		buttonNamed("Update", untouched.dialog)?.click();
		await vi.waitFor(() => expect(untouched.putBodies).toHaveLength(1));
		expect(untouched.putBodies[0]).not.toHaveProperty("isApprovedPublicWitnessing");
		expect(untouched.putBodies[0].isApprovedHallAttendant).toBe(false);

		const changed = await openEditDialog({ caps: secretary, canChoose: false, detail: { isApprovedPublicWitnessing: true } });
		changed.tick("isApprovedPublicWitnessing").click();
		buttonNamed("Update", changed.dialog)?.click();
		await vi.waitFor(() => expect(changed.putBodies).toHaveLength(1));
		expect(changed.putBodies[0].isApprovedPublicWitnessing).toBe(false);
	});

	it("sends a tick the form changed", async () => {
		const { dialog, putBodies, tick } = await openEditDialog({ caps: coordinator, canChoose: true, detail: { isTerritoryServant: true, isCleaningCoordinator: false } });
		tick("isTerritoryServant").click();
		tick("isCleaningCoordinator").click();
		buttonNamed("Update", dialog)?.click();
		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].isTerritoryServant).toBe(false);
		expect(putBodies[0].isCleaningCoordinator).toBe(true);
	});

	it("never sends a tick its user may not change", async () => {
		const secretary = { clm_access_console: true, clm_view_group_members: true, clm_manage_group_members: true };
		const { dialog, putBodies, tick } = await openEditDialog({ caps: secretary, canChoose: false, detail: { isTerritoryServant: true, isCleaningCoordinator: true } });
		expect(tick("isTerritoryServant").disabled).toBe(true);
		expect(tick("isCleaningCoordinator").disabled).toBe(true);
		buttonNamed("Update", dialog)?.click();
		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0]).not.toHaveProperty("isTerritoryServant");
		expect(putBodies[0]).not.toHaveProperty("isCleaningCoordinator");
	});

	it("still sends both ticks when adding a publisher", async () => {
		const { dialog, putBodies, tick } = await openEditDialog({ caps: coordinator, canChoose: true, detail: {}, open: "Add participant" });
		expect(dialog.getAttribute("aria-label")).toBe("Add participant");
		(dialog.querySelector('input[name="firstName"]') as HTMLInputElement).value = "New";
		(dialog.querySelector('input[name="lastName"]') as HTMLInputElement).value = "Publisher";
		tick("isTerritoryServant").click();
		buttonNamed("Add", dialog)?.click();
		await vi.waitFor(() => expect(putBodies).toHaveLength(1));
		expect(putBodies[0].isTerritoryServant).toBe(true);
		expect(putBodies[0].isCleaningCoordinator).toBe(false);
	});
});
