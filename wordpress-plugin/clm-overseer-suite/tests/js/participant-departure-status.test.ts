import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

type Participant = {
	id: string;
	groupId: number;
	firstName: string;
	lastName: string;
	active: boolean;
	joinDate?: string | null;
	leaveDate?: string | null;
	isBaptized: boolean;
	rating: number;
	recommendationPercentage: number;
};

const response = (data: unknown): Response => ({
	ok: true,
	status: 200,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")]
		.find((button) => button.textContent?.trim() === name);
	if (!match) throw new Error(`Button not found: ${name}`);
	return match as HTMLButtonElement;
}

function participantRow(name: string, root: ParentNode): HTMLTableRowElement {
	const match = [...root.querySelectorAll<HTMLTableRowElement>(".clm-participant-table tbody tr")]
		.find((row) => row.textContent?.includes(name));
	if (!match) throw new Error(`Participant row not found: ${name}`);
	return match;
}

async function startParticipantsView(options: {
	canManageCongregationRecords?: boolean;
	navigation?: Record<string, { page: string; tab?: string }>;
	readiness?: (id: string, leaveDate: string | null) => Record<string, unknown>;
} = {}): Promise<{
	mount: HTMLElement;
	updates: Array<{ id: string; body: Record<string, unknown> }>;
	readinessCalls: Array<{ id: string; leaveDate: string | null }>;
	exportRequests: Array<Record<string, unknown>>;
}> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="participants"></div>';
	let participants: Participant[] = [
		{ id: "active", groupId: 1, firstName: "Alice", lastName: "Active", active: true, isBaptized: true, rating: 3, recommendationPercentage: 100 },
		{ id: "inactive", groupId: 1, firstName: "Ian", lastName: "Inactive", active: false, isBaptized: true, rating: 3, recommendationPercentage: 100 },
		{ id: "departed", groupId: 1, firstName: "Jeremiah", lastName: "Woodfield", active: false, leaveDate: "2026-08-23", isBaptized: true, rating: 3, recommendationPercentage: 100 },
		{ id: "departure-due", groupId: 1, firstName: "Taylor", lastName: "Departure", active: true, leaveDate: "2026-08-23", isBaptized: true, rating: 3, recommendationPercentage: 100 },
		{ id: "future", groupId: 1, firstName: "Freya", lastName: "Future", active: true, joinDate: "2026-08-25", isBaptized: true, rating: 3, recommendationPercentage: 100 },
		{ id: "leaving", groupId: 1, firstName: "Leah", lastName: "Leaving", active: true, leaveDate: "2026-08-30", isBaptized: true, rating: 3, recommendationPercentage: 100 },
	];
	const updates: Array<{ id: string; body: Record<string, unknown> }> = [];
	const readinessCalls: Array<{ id: string; leaveDate: string | null }> = [];
	const exportRequests: Array<Record<string, unknown>> = [];
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "participants",
			locale: "en_ZA",
			siteDate: "2026-08-24",
			canManageCongregationRecords: options.canManageCongregationRecords === true,
			navigation: options.navigation ?? {},
			caps: { clm_manage_group_members: true },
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
		if (path === "ui-preferences") return response({ siteDate: "2026-08-24" });
		if (path === "participants/availability" && method === "GET") return response({ participants, siteDate: "2026-08-24" });
		if (path === "participants/bulk" && method === "POST") {
			const { ids, patch } = JSON.parse(String(init.body)) as { ids: string[]; patch: Partial<Participant> };
			participants = participants.map((participant) => ids.includes(participant.id) ? { ...participant, ...patch } : participant);
			return response({ updated: ids.length });
		}
		if (path === "me" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
		if (path === "exports/authorize" && method === "POST") {
			exportRequests.push(JSON.parse(String(init.body || "{}")) as Record<string, unknown>);
			return response({ actionUrl: `${window.location.origin}/wp-admin/admin-post.php`, fields: { action: "clm_export", include_prior_year: "1", _wpnonce: "nonce" } });
		}
		const readinessMatch = /^participants\/([^/]+)\/departure-readiness$/.exec(path);
		if (readinessMatch && method === "GET") {
			const id = decodeURIComponent(readinessMatch[1]);
			const leaveDate = new URL(rawUrl).searchParams.get("leaveDate");
			readinessCalls.push({ id, leaveDate });
			if (options.readiness) return response(options.readiness(id, leaveDate));
			return response({
				leaveDate,
				leaveDateText: "the last day",
				canDepart: true,
				blockers: [],
				reminders: { items: [], hidden: [] },
				s21: { canExport: false, serviceYears: [] },
			});
		}
		const match = /^participants\/([^/]+)$/.exec(path);
		if (match && method === "GET") return response(participants.find((participant) => participant.id === match[1]));
		if (match && method === "PUT") {
			const id = decodeURIComponent(match[1]);
			const body = JSON.parse(String(init.body || "{}")) as Record<string, unknown>;
			updates.push({ id, body });
			participants = participants.map((participant) => participant.id === id ? { ...participant, ...body } as Participant : participant);
			return response(participants.find((participant) => participant.id === id));
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));

	window.eval(adminScript);
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
	// Six people, and the one who departed is not in the list.
	await vi.waitFor(() => expect(mount.querySelectorAll(".clm-participant-table tbody tr")).toHaveLength(5));
	return { mount, updates, readinessCalls, exportRequests };
}

const count = (mount: HTMLElement) => mount.querySelector(".clm-directory-filter-summary")?.textContent;

function chooseStatus(mount: HTMLElement, value: string) {
	const status = mount.querySelector<HTMLSelectElement>('select[name="participantStatusFilter"]') as HTMLSelectElement;
	status.value = value;
	status.dispatchEvent(new Event("change", { bubbles: true }));
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("participant departure lifecycle", () => {
	it("shows departed separately from inactive and filters each state", async () => {
		const { mount } = await startParticipantsView();
		chooseStatus(mount, "all");
		expect(mount.querySelectorAll(".clm-participant-table tbody tr")).toHaveLength(6);
		expect(count(mount)).toBe("Showing 6 of 6 participants");
		expect(participantRow("Alice Active", mount).textContent).toContain("Active");
		expect(participantRow("Ian Inactive", mount).textContent).toContain("Inactive");
		expect(participantRow("Jeremiah Woodfield", mount).textContent).toContain("Departed");
		expect(participantRow("Taylor Departure", mount).textContent).toContain("Departure overdue");
		expect(participantRow("Freya Future", mount).textContent).toContain("Not joined yet");
		expect([...participantRow("Freya Future", mount).querySelectorAll("button")].map((button) => button.textContent?.trim())).not.toContain("Mark departed");

		const status = mount.querySelector<HTMLSelectElement>('select[name="participantStatusFilter"]') as HTMLSelectElement;
		status.value = "departed";
		status.dispatchEvent(new Event("change", { bubbles: true }));
		expect(mount.querySelectorAll(".clm-participant-table tbody tr")).toHaveLength(1);
		expect(mount.textContent).toContain("Jeremiah Woodfield");
		expect(mount.textContent).not.toContain("Ian Inactive");
		// The redrawn table is not read aloud; a screen reader is told how many people the filter left.
		await vi.waitFor(() => expect(document.querySelector("#clm-overseer-announcer")?.textContent).toBe("1 participant shown."));

		status.value = "departure-overdue";
		status.dispatchEvent(new Event("change", { bubbles: true }));
		expect(mount.querySelectorAll(".clm-participant-table tbody tr")).toHaveLength(1);
		expect(mount.textContent).toContain("Taylor Departure");
		expect(mount.textContent).not.toContain("Jeremiah Woodfield");

		status.value = "inactive";
		status.dispatchEvent(new Event("change", { bubbles: true }));
		expect(mount.querySelectorAll(".clm-participant-table tbody tr")).toHaveLength(1);
		expect(mount.textContent).toContain("Ian Inactive");
		expect(mount.textContent).not.toContain("Jeremiah Woodfield");
	});

	it("leaves departed people out of the list until somebody asks for them", async () => {
		const { mount } = await startParticipantsView();
		const names = () => [...mount.querySelectorAll(".clm-participant-table tbody tr")].map((row) => row.textContent);
		expect(names().join()).not.toContain("Jeremiah Woodfield");
		// Still listed: inactive, and a departure that still has to be completed.
		expect(names().join()).toContain("Ian Inactive");
		expect(names().join()).toContain("Taylor Departure");
		expect(count(mount)).toBe("Showing 5 participants (1 departed not listed)");
		expect((mount.querySelector(".clm-directory-clear-filters") as HTMLElement).hidden).toBe(true);

		const search = mount.querySelector<HTMLInputElement>('input[name="participantSearch"]') as HTMLInputElement;
		const type = (value: string) => { search.value = value; search.dispatchEvent(new Event("input", { bubbles: true })); };
		type("woodfield");
		expect(count(mount)).toBe("Showing 0 of 5 participants (1 departed not listed)");
		chooseStatus(mount, "departed");
		expect(names().join()).toContain("Jeremiah Woodfield");
		expect(count(mount)).toBe("Showing 1 of 6 participants");
		buttonNamed("Clear filters", mount).click();
		expect(count(mount)).toBe("Showing 5 participants (1 departed not listed)");
		type("alice");
		expect(count(mount)).toBe("Showing 1 of 5 participants");
	});

	it("stays on Departed after an edit, so the person does not vanish", async () => {
		const { mount, updates } = await startParticipantsView();
		chooseStatus(mount, "departed");
		buttonNamed("Edit", participantRow("Jeremiah Woodfield", mount)).click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit participant"]')).not.toBeNull());
		buttonNamed("Update", document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit participant"]')!).click();
		await vi.waitFor(() => expect(updates).toHaveLength(1));
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
		expect(participantRow("Jeremiah Woodfield", mount).textContent).toContain("Departed");
		expect(mount.querySelector<HTMLSelectElement>('select[name="participantStatusFilter"]')?.value).toBe("departed");
		expect(document.body.textContent).not.toContain("To see this person again");
	});

	it("leaves Departed when an edit brings the person back", async () => {
		const { mount, updates } = await startParticipantsView();
		chooseStatus(mount, "departed");
		buttonNamed("Edit", participantRow("Jeremiah Woodfield", mount)).click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit participant"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit participant"]')!;
		dialog.querySelector<HTMLInputElement>('input[name="leaveDate"]')!.value = "";
		dialog.querySelector<HTMLInputElement>('input[name="active"]')!.checked = true;
		buttonNamed("Update", dialog).click();
		await vi.waitFor(() => expect(updates).toHaveLength(1));
		await vi.waitFor(() => expect(count(mount)).toBe("Showing 6 participants"));
		expect(participantRow("Jeremiah Woodfield", mount).textContent).toContain("Active");
	});

	it("says where people went whom a bulk deactivation turned into departed", async () => {
		const { mount } = await startParticipantsView();
		for (const name of ["Taylor Departure", "Alice Active"]) (participantRow(name, mount).querySelector('input[type="checkbox"]') as HTMLInputElement).click();
		const action = mount.querySelector<HTMLSelectElement>('select[name="participantBulkAction"]') as HTMLSelectElement;
		action.value = "deactivate";
		action.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Apply", mount).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		buttonNamed("Apply change", document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!).click();
		await vi.waitFor(() => expect(document.body.textContent).toContain("2 participants updated. 1 of them has departed: choose “Departed” under Status to see this person again."));
		expect(count(mount)).toBe("Showing 4 participants (2 departed not listed)");
	});

	it("says under Dates & availability how many departed people are left out", async () => {
		const { mount } = await startParticipantsView();
		buttonNamed("Dates & availability", mount).click();
		await vi.waitFor(() => expect(count(mount)).toBe("Showing 5 participants (1 departed not listed)"));
		const row = [...mount.querySelectorAll("tr")].find((item) => item.textContent?.includes("Alice Active"))!;
		buttonNamed("Quick edit", row).click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit participant"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit participant"]')!;
		dialog.querySelector<HTMLInputElement>('input[name="leaveDate"]')!.value = "2026-08-20";
		dialog.querySelector<HTMLInputElement>('input[name="active"]')!.checked = false;
		buttonNamed("Update", dialog).click();
		// This view has no Status filter.
		await vi.waitFor(() => expect(document.body.textContent).toContain("Alice Active has departed. To see this person again, open “Participant list” and choose “Departed” under Status."));
		expect(count(mount)).toBe("Showing 4 participants (2 departed not listed)");
		buttonNamed("Participant list", mount).click();
		await vi.waitFor(() => expect(mount.querySelector(".clm-participant-table")).not.toBeNull());
	});

	it("starts an early-departure action on today instead of an invalid future date", async () => {
		const { mount } = await startParticipantsView();
		buttonNamed("Mark departed", participantRow("Leah Leaving", mount)).click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Mark Leah Leaving as departed"]') as HTMLElement;
		const lastDay = dialog.querySelector<HTMLInputElement>('input[name="leaveDate"]') as HTMLInputElement;
		expect(lastDay.value).toBe("2026-08-24");
		expect(lastDay.max).toBe("2026-08-24");
	});

	it("blocks bulk activation from bypassing an existing departure date", async () => {
		const { mount, updates } = await startParticipantsView();
		chooseStatus(mount, "departed");
		const row = participantRow("Jeremiah Woodfield", mount);
		(row.querySelector('input[type="checkbox"]') as HTMLInputElement).click();
		const action = mount.querySelector<HTMLSelectElement>('select[name="participantBulkAction"]') as HTMLSelectElement;
		action.value = "activate";
		action.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Apply", mount).click();

		expect(updates).toHaveLength(0);
		expect(document.body.textContent).toContain("Departed participants cannot be bulk activated");
	});

	it("completes a past dated departure through the move-out checklist", async () => {
		const { mount, updates, readinessCalls } = await startParticipantsView();
		const row = participantRow("Taylor Departure", mount);
		expect(row.textContent).toContain("Departure overdue");
		expect([...row.querySelectorAll("button")].map((button) => button.textContent?.trim())).toEqual([
			"Edit",
			"Complete departure",
			"Clear departure",
			"Delete",
		]);

		buttonNamed("Complete departure", row).click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog.clm-dialog-move-out[aria-label="Complete departure — Taylor Departure"]') as HTMLElement;
		expect(dialog).not.toBeNull();
		const lastDay = dialog.querySelector<HTMLInputElement>('input[name="leaveDate"]') as HTMLInputElement;
		expect(lastDay.value).toBe("2026-08-23");
		expect(lastDay.max).toBe("2026-08-24");
		await vi.waitFor(() => expect(readinessCalls).toEqual([{ id: "departure-due", leaveDate: "2026-08-23" }]));
		await vi.waitFor(() => expect(buttonNamed("Complete departure", dialog).disabled).toBe(false));
		buttonNamed("Complete departure", dialog).click();
		await vi.waitFor(() => expect(updates).toHaveLength(1));
		expect(updates[0]).toEqual({ id: "departure-due", body: { active: false, leaveDate: "2026-08-23" } });
		await vi.waitFor(() => expect(count(mount)).toBe("Showing 4 participants (2 departed not listed)"));
		await vi.waitFor(() => expect(document.body.textContent).toContain("To see this person again, choose “Departed” under Status."));
		chooseStatus(mount, "departed");
		expect(participantRow("Taylor Departure", mount).textContent).toContain("Departed");
		expect([...participantRow("Taylor Departure", mount).querySelectorAll("button")].map((button) => button.textContent?.trim())).toEqual([
			"Edit",
			"Restore as active",
			"Delete",
		]);
	});

	it("blocks overdue departure when duties remain and shows reminders and 2-year S-21 export", async () => {
		const submitSpy = vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {});
		const { mount, exportRequests } = await startParticipantsView({
			canManageCongregationRecords: true,
			navigation: {
				groups: { page: "clm-overseer-people", tab: "groups" },
				territories: { page: "clm-overseer-territories", tab: "territories" },
			},
			readiness: (_id, leaveDate) => ({
				leaveDate,
				leaveDateText: "Aug 23, 2026",
				canDepart: false,
				blockers: [
					{ label: "Group overseer — North", routeKey: "groups", linkLabel: "Open groups" },
				],
				reminders: {
					items: [
						{
							key: "territories",
							title: "Territory cards",
							state: "found",
							lines: ["2 cards checked out (T-14, T-22)"],
							note: "Return or reassign before moving.",
							routeKey: "territories",
							linkLabel: "Open territories",
						},
						{
							key: "watchtower_conductor",
							title: "Watchtower conductor",
							state: "none",
							lines: [],
							note: "",
						},
					],
					hidden: [],
				},
				s21: { canExport: true, serviceYears: [2025, 2026] },
			}),
		});

		buttonNamed("Complete departure", participantRow("Taylor Departure", mount)).click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog.clm-dialog-move-out[aria-label="Complete departure — Taylor Departure"]') as HTMLElement;
		await vi.waitFor(() => expect(dialog.textContent).toContain("1 duty to reassign first"));
		expect(buttonNamed("Complete departure", dialog).disabled).toBe(true);
		const blockerLink = dialog.querySelector<HTMLAnchorElement>(".clm-move-out-section.is-blocked a.clm-move-out-link");
		expect(blockerLink?.textContent).toContain("Open groups");
		expect(blockerLink?.getAttribute("target")).toBe("_blank");
		expect(dialog.textContent).toContain("Territory cards");
		expect(dialog.textContent).toContain("2 cards checked out (T-14, T-22)");
		expect(dialog.textContent).toContain("Nothing found: Watchtower conductor.");

		buttonNamed("Download 2-year S-21 PDF (2025 and 2026)", dialog).click();
		await vi.waitFor(() => expect(submitSpy).toHaveBeenCalledTimes(1));
		expect(exportRequests).toEqual([
			{ type: "publisher-record-pdf", serviceYear: 2026, participantId: "departure-due", includePriorYear: true },
		]);
	});

	it("marks a departure atomically and restores both activity and membership", async () => {
		const { mount, updates } = await startParticipantsView();
		buttonNamed("Mark departed", participantRow("Alice Active", mount)).click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Mark Alice Active as departed"]') as HTMLElement;
		const lastDay = dialog.querySelector<HTMLInputElement>('input[name="leaveDate"]') as HTMLInputElement;
		expect(lastDay.value).toBe("2026-08-24");
		expect(lastDay.max).toBe("2026-08-24");
		await vi.waitFor(() => expect(buttonNamed("Mark departed", dialog).disabled).toBe(false));
		lastDay.value = "2026-08-20";
		lastDay.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(buttonNamed("Mark departed", dialog).disabled).toBe(false));
		buttonNamed("Mark departed", dialog).click();

		await vi.waitFor(() => expect(updates).toHaveLength(1));
		expect(updates[0]).toEqual({ id: "active", body: { active: false, leaveDate: "2026-08-20" } });
		await vi.waitFor(() => expect(count(mount)).toBe("Showing 4 participants (2 departed not listed)"));
		await vi.waitFor(() => expect(document.body.textContent).toContain("To see this person again, choose “Departed” under Status."));
		chooseStatus(mount, "departed");
		expect(participantRow("Alice Active", mount).textContent).toContain("Departed");

		buttonNamed("Restore as active", participantRow("Alice Active", mount)).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		buttonNamed("Restore participant", document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!).click();
		await vi.waitFor(() => expect(updates).toHaveLength(2));
		expect(updates[1]).toEqual({ id: "active", body: { active: true, leaveDate: null } });
		await vi.waitFor(() => expect(participantRow("Alice Active", mount).textContent).toContain("Active"));
		await vi.waitFor(() => expect(document.body.textContent).toContain("must pair their participant device again"));
	});
});
