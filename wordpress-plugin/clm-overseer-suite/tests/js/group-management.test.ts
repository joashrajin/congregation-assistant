import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

type Group = {
	id: number;
	publicId: string;
	label: string;
	displayOrder: number;
	active: boolean;
	updatedAt: string;
	overseerParticipantId: string | null;
	assistantParticipantId: string | null;
	proposedOverseerParticipantId?: string | null;
	proposedAssistantParticipantId?: string | null;
	retirementPlanned?: boolean;
};

type PlannedLeadership = Record<string, {
	overseerParticipantId: string | null;
	assistantParticipantId: string | null;
}>;

const response = (data: unknown): Response => ({
	ok: true,
	status: 200,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

const errorResponse = (message: string, code = "group_builder_conflict", status = 409): Response => ({
	ok: false,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => ({ message, code }),
	text: async () => JSON.stringify({ message, code }),
} as Response);

type BuilderTestOptions = {
	initialHasDraft?: boolean;
	initialVersion?: number;
	liveRevision?: string;
	reloadedLiveRevision?: string;
	initialAssignments?: Record<string, number | null>;
	initialLeadership?: PlannedLeadership;
	/** Live leadership per group id, replacing the default overseers and assistants. */
	liveLeadership?: PlannedLeadership;
	initialRetiredGroupIds?: number[];
	retirementPlannedGroupIds?: number[];
	leadershipIssues?: Array<string | Record<string, unknown>>;
	hasLeadershipIssues?: boolean;
	updatedAt?: string;
	updatedBy?: string | number | { displayName?: string };
	conflicts?: Array<string | Record<string, unknown>>;
	conflictCount?: number;
	saveFailure?: { message: string; code?: string; status?: number };
	pushFailure?: { message: string; code?: string; status?: number };
	discardFailure?: { message: string; code?: string; status?: number };
	customGroups?: Group[];
	customParticipants?: Array<{
		id: string;
		groupId: number;
		firstName: string;
		lastName: string;
		active: boolean;
		isElder: boolean;
		isMinisterialServant: boolean;
		isBaptized?: boolean;
		gender?: string;
		leaveDate?: string;
	}>;
};

async function waitForElement<T extends Element>(selector: string, root: ParentNode = document): Promise<T> {
	await vi.waitFor(() => expect(root.querySelector(selector)).not.toBeNull());
	return root.querySelector(selector) as T;
}

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")]
		.find((button) => button.textContent?.trim() === name);
	if (!match) throw new Error(`Button not found: ${name}`);
	return match as HTMLButtonElement;
}

async function startGroupsView(
	canManage = true,
	canExportGroupRoster = canManage,
	groupLabels: [string, string] = ["Group 1", "Group 2"],
	canManageGroupBuilder = false,
	builderOptions: BuilderTestOptions = {},
): Promise<{
	mount: HTMLElement;
	writeRequests: Array<{ path: string; method: string; body: Record<string, unknown> }>;
}> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="groups"></div>';
	let groups: Group[] = builderOptions.customGroups
		? structuredClone(builderOptions.customGroups)
		: [
		{
			id: 1,
			publicId: "north-public",
			label: groupLabels[0],
			displayOrder: 1,
			active: true,
			updatedAt: "2026-08-24 08:00:00",
			overseerParticipantId: "elder-1",
			assistantParticipantId: "servant-1",
		},
		{
			id: 2,
			publicId: "south-public",
			label: groupLabels[1],
			displayOrder: 2,
			active: true,
			updatedAt: "2026-08-24 08:01:00",
			overseerParticipantId: "elder-2",
			assistantParticipantId: null,
		},
	];
	for (const group of groups) Object.assign(group, builderOptions.liveLeadership?.[String(group.id)] ?? {});
	const participants: Array<{
		id: string;
		groupId: number;
		firstName: string;
		lastName: string;
		active: boolean;
		isElder: boolean;
		isMinisterialServant: boolean;
		isBaptized?: boolean;
		gender?: string;
		leaveDate?: string;
	}> = builderOptions.customParticipants
		? structuredClone(builderOptions.customParticipants)
		: [
		{ id: "elder-1", groupId: 1, firstName: "Eli", lastName: "Elder", active: true, isElder: true, isMinisterialServant: false, isBaptized: true },
		{ id: "servant-1", groupId: 1, firstName: "Sam", lastName: "Servant", active: true, isElder: false, isMinisterialServant: true, isBaptized: true },
		{ id: "publisher-1", groupId: 1, firstName: "Una", lastName: "Publisher", active: true, isElder: false, isMinisterialServant: false, isBaptized: false },
		{ id: "legacy-1", groupId: 1, firstName: "Lee", lastName: "Legacy", active: true, isElder: false, isMinisterialServant: false, leaveDate: "2026-08-31" },
		// Past his last day (before the site date) while his Active tick is still on.
		{ id: "departed-elder", groupId: 1, firstName: "Dan", lastName: "Departed", active: true, isElder: true, isMinisterialServant: false, isBaptized: true, leaveDate: "2026-08-15" },
		// His last day is the site date: still current, but group leadership (like the
		// server's check) refuses anyone with a recorded leave date.
		{ id: "leaving-servant", groupId: 1, firstName: "Les", lastName: "Leaving", active: true, isElder: false, isMinisterialServant: true, isBaptized: true, leaveDate: "2026-09-01" },
		{ id: "inactive-elder", groupId: 1, firstName: "Ian", lastName: "Inactive", active: false, isElder: true, isMinisterialServant: false, isBaptized: true },
		{ id: "elder-2", groupId: 2, firstName: "Erin", lastName: "Elsewhere", active: true, isElder: true, isMinisterialServant: false, isBaptized: true },
	];
	const builderParticipants = participants.filter((person) => !person.leaveDate);
	const writeRequests: Array<{ path: string; method: string; body: Record<string, unknown> }> = [];
	let builderHasDraft = builderOptions.initialHasDraft ?? false;
	let builderVersion = builderOptions.initialVersion ?? (builderHasDraft ? 1 : 0);
	let builderLiveRevision = builderOptions.liveRevision || "a".repeat(64);
	let builderGetCount = 0;
	let builderAssignments: Record<string, number | null> = Object.fromEntries(
		builderParticipants.map((person) => [person.id, person.groupId]),
	);
	builderAssignments = { ...builderAssignments, ...(builderOptions.initialAssignments || {}) };
	let builderLeadership: PlannedLeadership = Object.fromEntries(groups.map((group) => [String(group.id), {
		overseerParticipantId: group.overseerParticipantId,
		assistantParticipantId: group.assistantParticipantId,
	}]));
	builderLeadership = { ...builderLeadership, ...(builderOptions.initialLeadership || {}) };
	let builderRetiredGroupIds = [...(builderOptions.initialRetiredGroupIds || [])];
	let builderConflicts = [...(builderOptions.conflicts || [])];
	let builderConflictCount = builderOptions.conflictCount;
	const builderPlan = () => {
		const activeBuilderGroups = groups.filter((group) => group.active !== false);
		return {
		hasDraft: builderHasDraft,
		version: builderVersion,
		liveRevision: builderLiveRevision,
		updatedAt: builderHasDraft ? (builderOptions.updatedAt || "2026-08-24 09:15:00") : null,
		updatedBy: builderHasDraft ? builderOptions.updatedBy : undefined,
		pendingMoves: builderParticipants.filter((person) => builderAssignments[person.id] !== person.groupId).length,
		pendingLeadershipChanges: activeBuilderGroups.filter((group) => {
			if (builderRetiredGroupIds.includes(group.id)) return false;
			const planned = builderLeadership[String(group.id)];
			return planned.overseerParticipantId !== group.overseerParticipantId
				|| planned.assistantParticipantId !== group.assistantParticipantId;
		}).length,
		pendingRetirements: builderRetiredGroupIds.length,
		retiredGroupIds: [...builderRetiredGroupIds],
		hasLeadershipIssues: builderOptions.hasLeadershipIssues ?? Boolean(builderOptions.leadershipIssues?.length),
		leadershipIssues: builderOptions.leadershipIssues || [],
		groups: activeBuilderGroups.map((group) => ({
			...group,
			proposedOverseerParticipantId: builderLeadership[String(group.id)].overseerParticipantId,
			proposedAssistantParticipantId: builderLeadership[String(group.id)].assistantParticipantId,
			retirementPlanned: (builderOptions.retirementPlannedGroupIds ?? builderRetiredGroupIds).includes(group.id),
		})),
		participants: builderParticipants.map((person) => ({
			...person,
			gender: person.gender ?? "M",
			proposedGroupId: builderAssignments[person.id],
		})),
		conflicts: builderConflicts,
		conflictCount: builderConflictCount,
		analysis: { groups: [], totals: { active: builderParticipants.filter((person) => person.active).length } },
		};
	};

	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "groups",
			locale: "en_ZA",
			siteDate: "2026-09-01",
			canExportGroupRoster,
			canManageGroupBuilder,
			caps: { clm_manage_access: canManage },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init.method || "GET").toUpperCase();
		if (path === "groups" && method === "GET") return response({ groups });
		if (path === "groups/participant-rosters" && method === "GET") return response(participants);
		if (path === "groups/builder" && method === "GET") {
			if (builderGetCount > 0 && builderOptions.reloadedLiveRevision) {
				builderLiveRevision = builderOptions.reloadedLiveRevision;
			}
			builderGetCount += 1;
			return response(builderPlan());
		}
		if (path === "groups/builder" && method === "PUT") {
			const body = JSON.parse(String(init.body || "{}")) as Record<string, unknown>;
			writeRequests.push({ path, method, body });
			if (builderOptions.saveFailure) {
				return errorResponse(builderOptions.saveFailure.message, builderOptions.saveFailure.code, builderOptions.saveFailure.status);
			}
			builderAssignments = { ...(body.assignments as Record<string, number | null>) };
			builderLeadership = structuredClone(body.leadership as PlannedLeadership);
			builderRetiredGroupIds = [...(body.retiredGroupIds as number[])];
			builderHasDraft = true;
			builderVersion += 1;
			builderConflicts = [];
			builderConflictCount = 0;
			return response(builderPlan());
		}
		if (path === "groups/builder" && method === "DELETE") {
			const body = JSON.parse(String(init.body || "{}")) as Record<string, unknown>;
			writeRequests.push({ path, method, body });
			if (builderOptions.discardFailure) {
				return errorResponse(builderOptions.discardFailure.message, builderOptions.discardFailure.code, builderOptions.discardFailure.status);
			}
			builderHasDraft = false;
			builderVersion = 0;
			builderAssignments = Object.fromEntries(builderParticipants.map((person) => [person.id, person.groupId]));
			builderLeadership = Object.fromEntries(groups.map((group) => [String(group.id), {
				overseerParticipantId: group.overseerParticipantId,
				assistantParticipantId: group.assistantParticipantId,
			}]));
			builderRetiredGroupIds = [];
			return response(builderPlan());
		}
		if (path === "groups/builder/push" && method === "POST") {
			const body = JSON.parse(String(init.body || "{}")) as Record<string, unknown>;
			writeRequests.push({ path, method, body });
			if (builderOptions.pushFailure) {
				return errorResponse(builderOptions.pushFailure.message, builderOptions.pushFailure.code, builderOptions.pushFailure.status);
			}
			let moved = 0;
			for (const person of builderParticipants) {
				const target = builderAssignments[person.id];
				if (target != null && target !== person.groupId) {
					person.groupId = target;
					moved += 1;
				}
			}
			let leadershipUpdated = 0;
			if (body.applyLeadership === true) {
				groups = groups.map((group) => {
					if (builderRetiredGroupIds.includes(group.id)) return group;
					const planned = builderLeadership[String(group.id)];
					if (planned.overseerParticipantId === group.overseerParticipantId && planned.assistantParticipantId === group.assistantParticipantId) return group;
					leadershipUpdated += 1;
					return { ...group, ...planned };
				});
			}
			let groupsRetired = 0;
			if (body.applyRetirements === true) {
				groups = groups.map((group) => {
					if (!builderRetiredGroupIds.includes(group.id)) return group;
					groupsRetired += 1;
					return { ...group, active: false, overseerParticipantId: null, assistantParticipantId: null };
				});
			}
			builderHasDraft = false;
			builderVersion = 0;
			builderRetiredGroupIds = [];
			return response({ moved, leadershipUpdated, groupsRetired, plan: builderPlan() });
		}
		if (path === "groups/north-public" && method === "PATCH") {
			const body = JSON.parse(String(init.body || "{}")) as Record<string, unknown>;
			writeRequests.push({ path, method, body });
			groups = groups.map((group) => group.publicId === "north-public" ? { ...group, ...body } as Group : group);
			return response(groups[0]);
		}
		if (path === "groups/south-public/combine" && method === "POST") {
			const body = JSON.parse(String(init.body || "{}")) as Record<string, unknown>;
			writeRequests.push({ path, method, body });
			groups = groups.filter((group) => group.publicId !== "south-public");
			return response({ target: groups[0] });
		}
		if (path === "exports/authorize" && method === "POST") {
			const body = JSON.parse(String(init.body || "{}")) as Record<string, unknown>;
			writeRequests.push({ path, method, body });
			if (body.type === "group-roster-builder-draft-pdf") {
				return response({
					actionUrl: "https://example.test/wp-admin/admin-post.php",
					fields: {
						action: "clm_export",
						export_type: "group-roster-builder-draft-pdf",
						builder_version: String(body.builderVersion),
						builder_revision: "a".repeat(64),
						effective_date: String(body.effectiveDate),
						_wpnonce: "draft-export-nonce",
					},
				});
			}
			return new Promise<Response>(() => {});
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));

	window.eval(adminScript);
	const mount = await waitForElement<HTMLElement>("#clm-overseer-app");
	await vi.waitFor(() => expect(mount.querySelectorAll(".clm-group-row")).toHaveLength(groups.length));
	if (canManage) {
		const updateButton = buttonNamed("Update Name/ Overseers", mount);
		expect(updateButton).toBeTruthy();
		expect(updateButton.getAttribute("aria-label")).toBe(`Update Name/ Overseers: ${groupLabels[0]}`);
	}
	return { mount, writeRequests };
}

afterEach(() => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("service-group management", () => {
	it("makes renaming discoverable and limits leadership choices to eligible people in the group", async () => {
		const { mount, writeRequests } = await startGroupsView();
		expect(mount.textContent).toContain("Group overseer");
		expect(mount.textContent).toContain("Group assistant");
		expect(mount.textContent).toContain("Unbaptized publisher");
		expect(mount.textContent?.match(/Unbaptized publisher/g)).toHaveLength(1);
		// Lee's own roster row, not just any row (the departed elder's row says it too).
		const leeEntry = [...mount.querySelectorAll<HTMLElement>(".clm-group-participant-entry")]
			.find((entry) => entry.querySelector(".clm-group-participant-name")?.textContent === "Lee Legacy");
		expect(leeEntry?.textContent).toContain("Departure overdue");

		buttonNamed("Update Name/ Overseers", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit group"]');
		const overseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		const assistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		// The departed elder and the servant leaving today are active and appointed in
		// this group, but neither is offered: both have a recorded leave date.
		expect([...overseer.options].map((option) => option.value)).toEqual(["", "elder-1", "servant-1"]);
		expect([...assistant.options].map((option) => option.value)).toEqual(["", "elder-1", "servant-1"]);

		assistant.value = "elder-1";
		assistant.dispatchEvent(new Event("change", { bubbles: true }));
		expect(assistant.validationMessage).toContain("different people");
		expect(dialog.querySelector('[role="status"]')?.textContent).toContain("different people");
		overseer.value = "servant-1";
		overseer.dispatchEvent(new Event("change", { bubbles: true }));
		assistant.value = "elder-1";
		assistant.dispatchEvent(new Event("change", { bubbles: true }));
		(dialog.querySelector<HTMLInputElement>('input[name="label"]') as HTMLInputElement).value = "North Hope";
		buttonNamed("Update group", dialog).click();

		await vi.waitFor(() => expect(writeRequests).toHaveLength(1));
		expect(writeRequests[0]).toEqual({
			path: "groups/north-public",
			method: "PATCH",
			body: {
				label: "North Hope",
				active: true,
				expectedUpdatedAt: "2026-08-24 08:00:00",
				expectedOverseerParticipantId: "elder-1",
				expectedAssistantParticipantId: "servant-1",
				expectedActive: true,
				overseerParticipantId: "servant-1",
				assistantParticipantId: "elder-1",
			},
		});
	});

	it("exposes aria-invalid and preserves leadership aria-describedby on duplicate overseer and assistant in Edit group", async () => {
		const { mount } = await startGroupsView();
		buttonNamed("Update Name/ Overseers", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit group"]');
		const overseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]')!;
		const assistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]')!;
		const status = dialog.querySelector<HTMLElement>("#clm-group-leadership-north-public")!;

		expect(status).not.toBeNull();
		expect(status.getAttribute("role")).toBe("status");
		expect(status.getAttribute("aria-live")).toBe("polite");
		expect(overseer.getAttribute("aria-invalid")).toBeNull();
		expect(assistant.getAttribute("aria-invalid")).toBeNull();
		expect(overseer.getAttribute("aria-describedby")).toBe(status.id);
		expect(assistant.getAttribute("aria-describedby")).toBe(status.id);
		expect(status.classList.contains("clm-muted")).toBe(true);

		assistant.value = "elder-1";
		assistant.dispatchEvent(new Event("change", { bubbles: true }));
		expect(overseer.getAttribute("aria-invalid")).toBe("true");
		expect(assistant.getAttribute("aria-invalid")).toBe("true");
		expect(overseer.getAttribute("aria-describedby")?.split(/\s+/)).toEqual([status.id]);
		expect(assistant.getAttribute("aria-describedby")?.split(/\s+/)).toEqual([status.id]);
		expect(status.classList.contains("clm-field-error")).toBe(true);
		expect(status.textContent).toContain("Choose different people for group overseer and assistant.");

		overseer.value = "servant-1";
		overseer.dispatchEvent(new Event("change", { bubbles: true }));
		expect(overseer.getAttribute("aria-invalid")).toBeNull();
		expect(assistant.getAttribute("aria-invalid")).toBeNull();
		expect(overseer.getAttribute("aria-describedby")?.split(/\s+/)).toEqual([status.id]);
		expect(assistant.getAttribute("aria-describedby")?.split(/\s+/)).toEqual([status.id]);
		expect(status.classList.contains("clm-field-error")).toBe(false);
		expect(status.classList.contains("clm-muted")).toBe(true);
		expect(status.textContent).toContain("One person cannot fill both roles.");
	});

	it("does not list or count people who have departed, except an overseer who still has to be replaced", async () => {
		const person = (id: string, firstName: string, groupId: number, departed: boolean) => ({
			id, groupId, firstName, lastName: "Example", active: !departed, isElder: true, isMinisterialServant: false, isBaptized: true,
			...(departed ? { leaveDate: "2026-08-15" } : {}),
		});
		const { mount } = await startGroupsView(true, true, ["Group 1", "Group 2"], false, {
			liveLeadership: { "1": { overseerParticipantId: "lead", assistantParticipantId: null }, "2": { overseerParticipantId: null, assistantParticipantId: null } },
			customParticipants: [person("lead", "Leo", 1, true), person("here", "Hugo", 1, false), person("gone", "Gus", 1, true), person("only", "Otto", 2, true)],
		});
		const [first, second] = [...mount.querySelectorAll<HTMLElement>(".clm-group-roster")];
		expect([...first.querySelectorAll(".clm-group-participant-name")].map((name) => name.textContent)).toEqual(["Hugo Example", "Leo Example"]);
		expect(first.querySelector(".clm-group-roster-heading")?.textContent).toBe("Participants2 people1 departed not listed");
		expect(second.textContent).toBe("Participants0 people1 departed not listedEveryone in this group has departed.");
	});

	it("keeps a departed current overseer selected for review without offering him or anyone leaving to another role", async () => {
		const { mount } = await startGroupsView(true, true, ["Group 1", "Group 2"], false, {
			liveLeadership: { "1": { overseerParticipantId: "departed-elder", assistantParticipantId: "servant-1" } },
		});
		// The fixture's dates are what the console itself reads: one past his last day, one leaving today.
		const rosterEntry = (name: string) => [...mount.querySelectorAll<HTMLElement>(".clm-group-participant-entry")]
			.find((entry) => entry.querySelector(".clm-group-participant-name")?.textContent === name);
		expect(rosterEntry("Dan Departed")?.textContent).toContain("Group overseer");
		expect(rosterEntry("Dan Departed")?.textContent).toContain("Departure overdue");
		expect(rosterEntry("Les Leaving")?.textContent).toContain("Leaves today");

		buttonNamed("Update Name/ Overseers", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit group"]');
		const overseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		const assistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		expect(overseer.value).toBe("departed-elder");
		expect(overseer.selectedOptions[0].textContent).toContain("Dan Departed");
		expect(overseer.selectedOptions[0].textContent).toContain("(current selection needs review)");
		expect([...overseer.options]
			.filter((option) => option.textContent?.includes("(current selection needs review)"))
			.map((option) => option.value)).toEqual(["departed-elder"]);
		expect([...overseer.options].map((option) => option.value)).toEqual(["", "departed-elder", "elder-1", "servant-1"]);
		expect(assistant.value).toBe("servant-1");
		expect([...assistant.options].map((option) => option.value)).toEqual(["", "elder-1", "servant-1"]);
	});

	it("requires a warning acknowledgement and sends the stale-write combine contract", async () => {
		const { mount, writeRequests } = await startGroupsView();
		const launcher = buttonNamed("Combine groups", mount);
		launcher.focus();
		launcher.click();
		let dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Combine service groups"]');
		expect(dialog.textContent).toContain("Position 2 — Group 2 will be removed from the group list");
		expect(dialog.textContent).toContain("later default-numbered groups will shift up one position");
		buttonNamed("Cancel", dialog).click();
		expect(document.activeElement).toBe(launcher);

		launcher.click();
		dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Combine service groups"]');
		const submit = buttonNamed("Combine groups", dialog);
		const acknowledgement = dialog.querySelector<HTMLInputElement>('input[name="combineAcknowledged"]') as HTMLInputElement;
		expect(acknowledgement.required).toBe(true);
		expect(submit.classList.contains("button-primary")).toBe(true);
		expect(submit.classList.contains("clm-button-danger")).toBe(true);
		expect(submit.getAttribute("aria-describedby")).toBe("clm-group-combine-warning");
		submit.click();
		await Promise.resolve();
		expect(writeRequests).toHaveLength(0);

		acknowledgement.click();
		submit.click();
		await vi.waitFor(() => expect(writeRequests).toHaveLength(1));
		expect(writeRequests[0]).toEqual({
			path: "groups/south-public/combine",
			method: "POST",
			body: {
				targetPublicId: "north-public",
				confirmed: true,
				expectedSourceUpdatedAt: "2026-08-24 08:01:00",
				expectedTargetUpdatedAt: "2026-08-24 08:00:00",
			},
		});
		await vi.waitFor(() => expect(mount.querySelectorAll(".clm-group-row")).toHaveLength(1));
		await vi.waitFor(() => expect(document.activeElement).toBe(mount.querySelector(".clm-group-row")));
	});

	it("disambiguates duplicate group names before a destructive combine", async () => {
		const { mount } = await startGroupsView(true, true, ["North", "North"]);
		buttonNamed("Combine groups", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Combine service groups"]');
		const options = [...dialog.querySelectorAll<HTMLSelectElement>("select")]
			.flatMap((control) => [...control.options].map((option) => option.textContent));
		expect(options).toContain("Position 1 — North");
		expect(options).toContain("Position 2 — North");
		expect(dialog.textContent).toContain("Position 2 — North will move to Position 1 — North");
		expect(dialog.textContent).toContain("Position 2 — North will be removed from the group list");
	});

	it("shows both scoped roster exports only when authorized and binds the notice-board date", async () => {
		const { mount, writeRequests } = await startGroupsView(false, true);
		expect(mount.querySelectorAll("button")).toHaveLength(2);
		buttonNamed("Export notice-board PDF", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Export notice-board group list"]');
		const effectiveDate = dialog.querySelector<HTMLInputElement>('input[name="effectiveDate"]') as HTMLInputElement;
		expect(effectiveDate.value).toBe("2026-09-01");
		effectiveDate.value = "2026-10-01";
		buttonNamed("Prepare PDF", dialog).click();

		await vi.waitFor(() => expect(writeRequests).toHaveLength(1));
		expect(writeRequests[0]).toEqual({
			path: "exports/authorize",
			method: "POST",
			body: { type: "group-roster-pdf", effectiveDate: "2026-10-01" },
		});
		expect(dialog.textContent).toContain("unbaptized publishers are marked UBP");
		expect(dialog.textContent).toContain("confidential");
	});

	it("closes an export dialog with changed options without asking to discard anything", async () => {
		const { mount } = await startGroupsView(false, true);
		const confirm = vi.spyOn(window, "confirm").mockReturnValue(false);
		buttonNamed("Export notice-board PDF", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Export notice-board group list"]');
		const effectiveDate = dialog.querySelector<HTMLInputElement>('input[name="effectiveDate"]') as HTMLInputElement;
		effectiveDate.value = "2026-10-01";
		effectiveDate.dispatchEvent(new Event("change", { bubbles: true }));
		// Nothing to lose, so the download's form post and leaving the page are never held up.
		expect(window.dispatchEvent(new Event("beforeunload", { cancelable: true }))).toBe(true);
		buttonNamed("Cancel", dialog).click();
		expect(confirm).not.toHaveBeenCalled();
		expect(document.querySelector(".clm-dialog")).toBeNull();
	});

	it("asks once in the console's own dialog before a changed form is closed, and keeps what was typed until discarded", async () => {
		const { mount, writeRequests } = await startGroupsView();
		const nativeConfirm = vi.spyOn(window, "confirm").mockReturnValue(true);
		const opener = buttonNamed("Update Name/ Overseers", mount);
		opener.focus();
		opener.click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit group"]');
		const assistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		const questions = () => [...document.querySelectorAll<HTMLElement>(".clm-dialog.clm-dialog-confirm")];
		const escape = (target: Element) => target.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true, cancelable: true }));

		// Unchanged: Cancel just closes.
		buttonNamed("Cancel", dialog).click();
		expect(document.querySelector(".clm-dialog")).toBeNull();

		opener.click();
		const changed = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit group"]');
		const changedAssistant = changed.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		expect(changedAssistant.value).toBe(assistant.value);
		changedAssistant.value = "elder-1";
		changedAssistant.dispatchEvent(new Event("change", { bubbles: true }));

		buttonNamed("Cancel", changed).click();
		expect(questions()).toHaveLength(1);
		const question = questions()[0];
		expect(question.getAttribute("aria-label")).toBe("Discard unsaved changes?");
		expect(question.textContent).toContain("has not been saved");
		// The safe answer has the focus, and the form underneath is still there.
		expect(document.activeElement).toBe(buttonNamed("Keep editing", question));
		expect(changed.isConnected).toBe(true);
		// Cancel, Escape or the backdrop of the form underneath must not stack a second question.
		buttonNamed("Cancel", changed).click();
		escape(changed);
		(changed.parentElement as HTMLElement).click();
		expect(questions()).toHaveLength(1);

		buttonNamed("Keep editing", question).click();
		await vi.waitFor(() => expect(questions()).toHaveLength(0));
		expect(changed.isConnected).toBe(true);
		expect(changedAssistant.value).toBe("elder-1");
		// Still unsaved, so leaving the page is still warned about.
		expect(window.dispatchEvent(new Event("beforeunload", { cancelable: true }))).toBe(false);

		// Escape asks again; Escape on the question keeps editing.
		escape(changedAssistant);
		expect(questions()).toHaveLength(1);
		escape(questions()[0]);
		await vi.waitFor(() => expect(questions()).toHaveLength(0));
		expect(changed.isConnected).toBe(true);

		buttonNamed("Cancel", changed).click();
		buttonNamed("Discard changes", questions()[0]).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
		expect(document.activeElement).toBe(opener);
		expect(window.dispatchEvent(new Event("beforeunload", { cancelable: true }))).toBe(true);
		expect(nativeConfirm).not.toHaveBeenCalled();
		expect(writeRequests).toEqual([]);
	});

	it("prepares the separately labelled elders copy with the exact export type", async () => {
		const { mount, writeRequests } = await startGroupsView(false, true);
		buttonNamed("Export all for elders", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Export all current participants for elders"]');
		expect(dialog.textContent).toContain("active and inactive participants");
		expect(dialog.textContent).toContain("last day is before the selected effective date");
		expect(dialog.textContent).toContain("not for the notice board");
		const effectiveDate = dialog.querySelector<HTMLInputElement>('input[name="effectiveDate"]') as HTMLInputElement;
		effectiveDate.value = "2026-10-01";
		buttonNamed("Prepare PDF", dialog).click();

		await vi.waitFor(() => expect(writeRequests).toHaveLength(1));
		expect(writeRequests[0]).toEqual({
			path: "exports/authorize",
			method: "POST",
			body: { type: "group-roster-elders-pdf", effectiveDate: "2026-10-01" },
		});
	});

	it("shows the saved-draft roster action only with both export and builder access", async () => {
		const { mount } = await startGroupsView(false, true, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 7,
		});
		const launcher = buttonNamed("Download draft roster", mount);
		launcher.focus();
		launcher.click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Download saved draft roster"]');
		expect((dialog.querySelector('input[name="effectiveDate"]') as HTMLInputElement).value).toBe("2026-09-01");
		expect(dialog.textContent).toContain("saved shared draft version 7");
		expect(dialog.textContent).toContain("planned placements and planned group leadership");
		expect(dialog.textContent).toContain("Inactive participants who have not departed are included");
		expect(dialog.textContent).toContain("Groups staged for retirement are omitted");
		expect(dialog.textContent).toContain("confidential");
		expect(dialog.textContent).toContain("DRAFT — NOT LIVE");
		buttonNamed("Cancel", dialog).click();
		expect(document.activeElement).toBe(launcher);
	});

	it("does not expose draft-roster download without roster-export permission", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
		});
		expect([...mount.querySelectorAll("button")].map((button) => button.textContent?.trim())).not.toContain("Download draft roster");
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		expect([...mount.querySelectorAll("button")].map((button) => button.textContent?.trim())).not.toContain("Download draft roster");
	});

	it("keeps all group mutations unavailable to read-only users", async () => {
		const { mount } = await startGroupsView(false);
		expect(mount.querySelectorAll("button")).toHaveLength(0);
		expect(mount.textContent).toContain("Group 1");
		expect(mount.textContent).toContain("Group 2");
	});

	it("hides the group builder unless congregation-wide membership access is proven", async () => {
		const { mount } = await startGroupsView(true, true);
		const labels = [...mount.querySelectorAll("button")].map((button) => button.textContent?.trim());
		expect(labels).not.toContain("Group builder");
		expect(labels).not.toContain("Download draft roster");
	});

	it("keeps draft-roster download focusable but unavailable until a shared draft is saved", async () => {
		const { mount, writeRequests } = await startGroupsView(true, true, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		const download = buttonNamed("Download draft roster", mount);
		expect(download.disabled).toBe(false);
		expect(download.getAttribute("aria-disabled")).toBe("true");
		expect(download.getAttribute("aria-describedby")).toBe("clm-group-builder-draft-roster-reason");
		expect(mount.querySelector("#clm-group-builder-draft-roster-reason")?.textContent).toBe("Save the shared draft before downloading its roster.");
		download.focus();
		download.click();
		expect(mount.querySelector('[role="alert"]')?.textContent).toContain("Save the shared draft before downloading its roster.");
		expect(document.activeElement).toBe(mount.querySelector('[data-builder-focus="status"]'));
		expect(writeRequests.some((request) => request.path === "exports/authorize")).toBe(false);
	});

	it("blocks ambiguous draft-roster downloads until conflicts are resolved", async () => {
		const { mount, writeRequests } = await startGroupsView(true, true, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 3,
			conflicts: ["A saved placement is stale."],
			conflictCount: 1,
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		const download = buttonNamed("Download draft roster", mount);
		expect(download.getAttribute("aria-disabled")).toBe("true");
		const reasonId = download.getAttribute("aria-describedby");
		expect(reasonId).toBe("clm-group-builder-draft-roster-reason");
		expect(mount.querySelector(`#${reasonId}`)?.textContent).toBe("Resolve and save the shared-draft conflicts before downloading its roster.");
		download.click();
		expect(mount.querySelector('[role="alert"]')?.textContent).toContain("Resolve and save the shared-draft conflicts");
		expect(writeRequests.some((request) => request.path === "exports/authorize")).toBe(false);
	});

	it("exports only the newly saved Builder version after unsaved changes are resolved", async () => {
		const submittedFields: Record<string, string> = {};
		const submit = vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(function (this: HTMLFormElement) {
			for (const control of this.querySelectorAll<HTMLInputElement>('input[type="hidden"]')) {
				submittedFields[control.name] = control.value;
			}
		});
		const { mount, writeRequests } = await startGroupsView(true, true, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 4,
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		(mount.querySelector('[data-builder-focus="person-publisher-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 2", mount).click();
		let download = buttonNamed("Download draft roster", mount);
		expect(download.getAttribute("aria-disabled")).toBe("true");
		expect(mount.querySelector("#clm-group-builder-draft-roster-reason")?.textContent).toBe("Save or discard unsaved changes before downloading the saved draft roster.");
		download.click();
		expect(writeRequests.some((request) => request.path === "exports/authorize")).toBe(false);

		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Shared group builder draft saved."));
		download = buttonNamed("Download draft roster", mount);
		expect(download.getAttribute("aria-disabled")).toBeNull();
		download.click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Download saved draft roster"]');
		expect(dialog.textContent).toContain("saved shared draft version 5");
		buttonNamed("Prepare draft PDF", dialog).click();

		await vi.waitFor(() => expect(writeRequests.some((request) => request.path === "exports/authorize")).toBe(true));
		expect(writeRequests.find((request) => request.path === "exports/authorize")?.body).toEqual({
			type: "group-roster-builder-draft-pdf",
			builderVersion: 5,
			builderRevision: "a".repeat(64),
			effectiveDate: "2026-09-01",
		});
		await vi.waitFor(() => expect(submit).toHaveBeenCalledTimes(1));
		expect(submittedFields).toEqual({
			action: "clm_export",
			export_type: "group-roster-builder-draft-pdf",
			builder_version: "5",
			builder_revision: "a".repeat(64),
			effective_date: "2026-09-01",
			_wpnonce: "draft-export-nonce",
		});
	});

	it("places a name in the builder and pushes the saved draft", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["North", "South"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		const una = [...mount.querySelectorAll("button")].find((button) => button.textContent?.includes("Una Publisher"));
		expect(una).toBeTruthy();
		una?.click();
		buttonNamed("Place in South", mount).click();
		expect(buttonNamed("Push changes", mount).disabled).toBe(true);
		vi.useFakeTimers();
		await vi.advanceTimersByTimeAsync(1500);
		expect(writeRequests.some((request) => request.path === "groups/builder" && request.method === "PUT")).toBe(false);
		vi.useRealTimers();
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.path === "groups/builder" && request.method === "PUT")).toBe(true));
		await vi.waitFor(() => expect(buttonNamed("Push changes", mount).disabled).toBe(false));
		buttonNamed("Push changes", mount).click();
		const pushDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Push to live groups", pushDialog).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.path === "groups/builder/push")).toBe(true));
		const push = writeRequests.find((request) => request.path === "groups/builder/push");
		expect(push?.body).toEqual({ expectedVersion: 1, confirm: true, applyLeadership: false, applyRetirements: false });
		const save = writeRequests.find((request) => request.path === "groups/builder" && request.method === "PUT");
		expect(save?.body).toEqual({
			assignments: expect.any(Object),
			leadership: {
				"1": { overseerParticipantId: "elder-1", assistantParticipantId: "servant-1" },
				"2": { overseerParticipantId: "elder-2", assistantParticipantId: null },
			},
			retiredGroupIds: [],
			expectedVersion: 0,
			expectedLiveRevision: "a".repeat(64),
		});
	});

	it("keeps retirement unavailable until the proposed group is empty and explains why", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		const groupTwoCard = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		const retire = buttonNamed("Retire group", groupTwoCard);
		const planLeadership = buttonNamed("Plan leadership", groupTwoCard);
		const actionGroup = retire.closest(".clm-group-builder-card-actions");
		expect(retire.disabled).toBe(false);
		expect(retire.getAttribute("aria-disabled")).toBe("true");
		expect(retire.getAttribute("aria-label")).toBe("Retire group: Group 2");
		expect(actionGroup).not.toBeNull();
		expect(planLeadership.closest(".clm-group-builder-card-actions")).toBe(actionGroup);
		const describedBy = retire.getAttribute("aria-describedby");
		expect(describedBy).toBe("clm-group-builder-retirement-reason-south-public");
		expect(groupTwoCard.querySelector(`#${describedBy}`)?.textContent).toBe("Move all 1 planned participant out before retiring this group.");
		retire.focus();
		retire.click();
		expect(document.querySelector('.clm-dialog[aria-label="Retire Group 2 from active groups?"]')).toBeNull();
		expect(mount.querySelector('[role="alert"]')?.textContent).toContain("Move all 1 planned participant out of Group 2 before retiring it.");
		expect(document.activeElement).toBe(mount.querySelector('[data-builder-focus="status"]'));
		expect(writeRequests).toHaveLength(0);
	});

	it("warns, stages, saves, and pushes a named empty-group retirement while suppressing its leadership requirement", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2, English"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		(mount.querySelector('[data-builder-focus="person-elder-2"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 1", mount).click();
		let groupTwoCard = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		const retire = buttonNamed("Retire group", groupTwoCard);
		expect(retire.disabled).toBe(false);
		retire.focus();
		retire.click();

		let dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Retire Group 2, English from active groups?"]');
		expect(document.activeElement).toBe(buttonNamed("Cancel", dialog));
		expect(dialog.getAttribute("aria-describedby")).toBe("clm-group-builder-retire-south-public");
		expect(dialog.textContent).toContain("Nothing live changes until you save the shared draft and push it.");
		expect(dialog.textContent).toContain("not deleted or renumbered");
		expect(dialog.textContent).toContain("remains listed as Inactive on the Groups page");
		expect(dialog.textContent).toContain("can be reactivated separately");
		expect(dialog.textContent).toContain("Historical reports and assignments remain linked to it.");
		expect(dialog.textContent).toContain("can block the entire push without applying partial changes");
		expect(dialog.textContent).toContain("departed participant record");
		const stage = buttonNamed("Stage retirement", dialog);
		expect(stage.classList.contains("button-primary")).toBe(true);
		expect(stage.classList.contains("clm-button-danger")).toBe(true);
		expect(stage.getAttribute("aria-describedby")).toBe("clm-group-builder-retire-south-public");

		buttonNamed("Cancel", dialog).click();
		expect(document.activeElement).toBe(retire);
		expect(writeRequests).toHaveLength(0);

		retire.click();
		dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Retire Group 2, English from active groups?"]');
		buttonNamed("Stage retirement", dialog).click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Retire Group 2, English from active groups?"]')).toBeNull());

		groupTwoCard = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		const keep = buttonNamed("Keep group", groupTwoCard);
		expect(document.activeElement).toBe(keep);
		expect(groupTwoCard.textContent).toContain("Retires on push");
		expect(groupTwoCard.textContent).toContain("Leadership is not required.");
		expect(groupTwoCard.textContent).not.toContain("Planned leadership needs review");
		expect([...groupTwoCard.querySelectorAll("button")].map((button) => button.textContent?.trim())).not.toContain("Plan leadership");
		expect([...mount.querySelectorAll(".clm-group-builder-column h2")].map((heading) => heading.textContent)).toEqual(["Unassigned", "Group 1"]);
		expect(mount.textContent).toContain("Groups to retire1");
		expect((mount.querySelector('[data-builder-focus="person-elder-2"]') as HTMLElement).textContent).toContain("Current overseer role ends when group retires");
		expect(buttonNamed("Push changes", mount).disabled).toBe(true);

		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Shared group builder draft saved."));
		expect(writeRequests.some((request) => request.method === "PUT")).toBe(true);
		const save = writeRequests.find((request) => request.method === "PUT");
		expect(save?.body.retiredGroupIds).toEqual([2]);
		expect(save?.body.leadership).toEqual({
			"1": { overseerParticipantId: "elder-1", assistantParticipantId: "servant-1" },
			"2": { overseerParticipantId: "elder-2", assistantParticipantId: null },
		});
		await vi.waitFor(() => expect(buttonNamed("Push changes", mount).disabled).toBe(false));

		buttonNamed("Push changes", mount).click();
		const pushDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(document.activeElement).toBe(buttonNamed("Cancel", pushDialog));
		const pushConfirm = buttonNamed("Push to live groups", pushDialog);
		expect(pushConfirm.classList.contains("clm-button-danger")).toBe(true);
		expect(pushDialog.querySelectorAll(".clm-group-builder-safety p").length).toBeGreaterThanOrEqual(5);
		expect(pushDialog.textContent).toContain("1 group retirement (Group 2, English)");
		expect(pushDialog.textContent).not.toContain("Group 2, and English");
		expect(pushDialog.textContent).toContain("Group 2, English will leave active views and remain listed as Inactive rather than being deleted or renumbered");
		expect(pushDialog.textContent).toContain("admin mobile devices revoked and their other browser sessions ended");
		expect(pushDialog.textContent).toContain("Historical reports and assignments stay with their original groups");
		pushConfirm.click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.path === "groups/builder/push")).toBe(true));
		expect(writeRequests.find((request) => request.path === "groups/builder/push")?.body).toEqual({
			expectedVersion: 1,
			confirm: true,
			applyLeadership: false,
			applyRetirements: true,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("1 participant moved. 1 group retired."));
		expect(mount.textContent).toContain("Inactive");
	});

	it("treats an explicit empty retirement list as authoritative over stale per-group flags", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialRetiredGroupIds: [],
			retirementPlannedGroupIds: [2],
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		const groupTwoCard = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		expect(mount.textContent).toContain("Groups to retire0");
		expect(groupTwoCard.textContent).not.toContain("Retires on push");
		expect(buttonNamed("Retire group", groupTwoCard)).toBeTruthy();
		expect([...mount.querySelectorAll(".clm-group-builder-column h2")].map((heading) => heading.textContent)).toEqual(["Unassigned", "Group 1", "Group 2"]);
	});

	it("keeps a staged group and restores its preserved leadership plan", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		(mount.querySelector('[data-builder-focus="person-elder-2"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 1", mount).click();

		let groupTwoCard = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		buttonNamed("Retire group", groupTwoCard).click();
		let dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Retire Group 2 from active groups?"]');
		buttonNamed("Stage retirement", dialog).click();
		await vi.waitFor(() => expect(buttonNamed("Keep group", mount).isConnected).toBe(true));
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Shared group builder draft saved."));
		expect(writeRequests.some((request) => request.method === "PUT")).toBe(true);

		groupTwoCard = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		buttonNamed("Keep group", groupTwoCard).click();
		groupTwoCard = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		const retire = buttonNamed("Retire group", groupTwoCard);
		expect(document.activeElement).toBe(retire);
		expect(groupTwoCard.textContent).not.toContain("Retires on push");
		expect(groupTwoCard.textContent).toContain("Planned leadership needs review");
		expect(mount.textContent).toContain("Groups to retire0");
		expect([...mount.querySelectorAll(".clm-group-builder-column h2")].map((heading) => heading.textContent)).toEqual(["Unassigned", "Group 1", "Group 2"]);

		buttonNamed("Plan leadership", groupTwoCard).click();
		dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 2"]');
		const overseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		expect(overseer.value).toBe("elder-2");
		expect(overseer.getAttribute("aria-invalid")).toBe("true");
	});

	it("preserves a saved retirement for membership-only managers without exposing lifecycle controls", async () => {
		const { mount, writeRequests } = await startGroupsView(false, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 4,
			initialAssignments: { "elder-2": 1 },
			initialRetiredGroupIds: [2],
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		const groupTwoCard = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		expect(groupTwoCard.textContent).toContain("Retires on push");
		expect(groupTwoCard.textContent).toContain("An access manager must keep or push this retired-group proposal.");
		expect([...mount.querySelectorAll("button")].map((button) => button.textContent?.trim())).not.toContain("Retire group");
		expect([...mount.querySelectorAll("button")].map((button) => button.textContent?.trim())).not.toContain("Keep group");
		expect([...mount.querySelectorAll("button")].map((button) => button.textContent?.trim())).not.toContain("Plan leadership");
		expect([...mount.querySelectorAll(".clm-group-builder-column h2")].map((heading) => heading.textContent)).toEqual(["Unassigned", "Group 1"]);
		expect(buttonNamed("Push changes", mount).disabled).toBe(true);
		const discard = buttonNamed("Discard draft", mount);
		expect(discard.getAttribute("aria-disabled")).toBe("true");
		expect(mount.querySelector("#clm-group-builder-discard-reason")?.textContent).toContain("Only an access manager");
		discard.click();
		expect(writeRequests.some((request) => request.method === "DELETE")).toBe(false);
		expect(mount.querySelector('[role="alert"]')?.textContent).toContain("An access manager must discard this shared draft");

		buttonNamed("Unassign Una Publisher", mount).click();
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.method === "PUT")).toBe(true));
		const save = writeRequests.find((request) => request.method === "PUT");
		expect(save?.body.retiredGroupIds).toEqual([2]);
		expect(save?.body.leadership).toEqual({
			"1": { overseerParticipantId: "elder-1", assistantParticipantId: "servant-1" },
			"2": { overseerParticipantId: "elder-2", assistantParticipantId: null },
		});
		expect(writeRequests.some((request) => request.path === "groups/builder/push")).toBe(false);
		expect(buttonNamed("Push changes", mount).disabled).toBe(true);
	});

	it("never renders absent builder sections as literal null text", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		const literalNullNodes = () => [...mount.childNodes]
			.filter((child) => child.nodeType === Node.TEXT_NODE && child.textContent?.trim() === "null");
		expect(literalNullNodes()).toHaveLength(0);

		(mount.querySelector('[data-builder-focus="person-publisher-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 2", mount).click();
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Shared group builder draft saved."));
		expect(literalNullNodes()).toHaveLength(0);
	});

	it("stages an incoming ministerial servant, saves the exact plan, and leaves live leadership unchanged until push", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["North", "South"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		(mount.querySelector('[data-builder-focus="person-servant-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in South", mount).click();

		const groupTwoCard = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		const groupTwoLauncher = buttonNamed("Plan leadership", groupTwoCard);
		groupTwoLauncher.focus();
		groupTwoLauncher.click();
		let dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — South"]');
		expect(dialog.textContent).toContain("Save draft shares it");
		expect(dialog.textContent).toContain("applies membership and leadership together");
		const incomingOverseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		const incomingAssistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		expect([...incomingOverseer.options].map((option) => option.value)).toEqual(["", "elder-2", "servant-1"]);
		expect([...incomingOverseer.options].find((option) => option.value === "servant-1")?.textContent).toContain("Ministerial servant — incoming from North");
		expect([...incomingOverseer.options].some((option) => option.textContent?.includes("Group 1"))).toBe(false);
		incomingOverseer.value = "servant-1";
		incomingOverseer.dispatchEvent(new Event("change", { bubbles: true }));
		incomingAssistant.value = "elder-2";
		incomingAssistant.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Stage planned leadership", dialog).click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Plan leadership — South"]')).toBeNull());
		expect(document.activeElement).toBe(mount.querySelector('[data-builder-focus="leadership-2"]'));
		expect(writeRequests).toHaveLength(0);

		buttonNamed("Plan leadership", mount.querySelector('[data-builder-group-id="1"]') as HTMLElement).click();
		dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — North"]');
		const currentAssistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		expect(currentAssistant.getAttribute("aria-invalid")).toBe("true");
		currentAssistant.value = "";
		currentAssistant.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Stage planned leadership", dialog).click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Plan leadership — North"]')).toBeNull());

		const stagedGroupTwo = mount.querySelector<HTMLElement>('[data-builder-group-id="2"]') as HTMLElement;
		expect(stagedGroupTwo.textContent).toContain("Live overseer: Erin Elsewhere · Live assistant: Not assigned");
		expect(stagedGroupTwo.textContent).toContain("Planned overseer: Sam Servant · Planned assistant: Erin Elsewhere");
		expect(stagedGroupTwo.textContent).toContain("Unsaved planned leadership");
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.method === "PUT")).toBe(true));
		const save = writeRequests.find((request) => request.method === "PUT");
		expect(save?.body.leadership).toEqual({
			"1": { overseerParticipantId: "elder-1", assistantParticipantId: null },
			"2": { overseerParticipantId: "servant-1", assistantParticipantId: "elder-2" },
		});
		expect(writeRequests.some((request) => request.path === "groups/north-public" && request.method === "PATCH")).toBe(false);
		await vi.waitFor(() => expect((mount.querySelector('[data-builder-group-id="2"]') as HTMLElement).textContent).toContain("Saved in shared draft"));
		expect((mount.querySelector('[data-builder-group-id="2"]') as HTMLElement).textContent).toContain("Live overseer: Erin Elsewhere");

		buttonNamed("Push changes", mount).click();
		const pushDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(pushDialog.textContent).toContain("1 participant move");
		expect(pushDialog.textContent).toContain("2 groups with leadership changes");
		buttonNamed("Push to live groups", pushDialog).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.path === "groups/builder/push")).toBe(true));
		expect(writeRequests.find((request) => request.path === "groups/builder/push")?.body).toEqual({
			expectedVersion: 1,
			confirm: true,
			applyLeadership: true,
			applyRetirements: false,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Leadership updated for 2 groups"));
	});

	it("labels same-role transfers and same-group role swaps accurately", async () => {
		let view = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", view.mount).click();
		await vi.waitFor(() => expect(view.mount.textContent).toContain("Proposed group balance"));

		(view.mount.querySelector('[data-builder-focus="person-elder-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 2", view.mount).click();
		buttonNamed("Plan leadership", view.mount.querySelector('[data-builder-group-id="1"]') as HTMLElement).click();
		let dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 1"]');
		const oldOverseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		oldOverseer.value = "";
		oldOverseer.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Stage planned leadership", dialog).click();
		await vi.waitFor(() => expect(dialog.isConnected).toBe(false));
		buttonNamed("Plan leadership", view.mount.querySelector('[data-builder-group-id="2"]') as HTMLElement).click();
		dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 2"]');
		const incomingOverseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		incomingOverseer.value = "elder-1";
		incomingOverseer.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Stage planned leadership", dialog).click();
		await vi.waitFor(() => expect(dialog.isConnected).toBe(false));
		const transferred = view.mount.querySelector('[data-builder-focus="person-elder-1"]') as HTMLElement;
		expect(transferred.textContent).toContain("Current group overseer");
		expect(transferred.textContent).toContain("Planned group overseer");
		expect(transferred.textContent).toContain("Current overseer role ends on push");

		view = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", view.mount).click();
		await vi.waitFor(() => expect(view.mount.textContent).toContain("Proposed group balance"));
		buttonNamed("Plan leadership", view.mount.querySelector('[data-builder-group-id="1"]') as HTMLElement).click();
		dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 1"]');
		const swappedOverseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		const swappedAssistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		swappedOverseer.value = "servant-1";
		swappedOverseer.dispatchEvent(new Event("change", { bubbles: true }));
		swappedAssistant.value = "elder-1";
		swappedAssistant.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Stage planned leadership", dialog).click();
		await vi.waitFor(() => expect(dialog.isConnected).toBe(false));
		const swappedElder = view.mount.querySelector('[data-builder-focus="person-elder-1"]') as HTMLElement;
		const swappedServant = view.mount.querySelector('[data-builder-focus="person-servant-1"]') as HTMLElement;
		expect(swappedElder.textContent).toContain("Planned group assistant");
		expect(swappedElder.textContent).toContain("Current overseer role ends on push");
		expect(swappedServant.textContent).toContain("Planned group overseer");
		expect(swappedServant.textContent).toContain("Current assistant role ends on push");
	});

	it("supports a saved leadership-only push", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		buttonNamed("Plan leadership", mount.querySelector('[data-builder-group-id="1"]') as HTMLElement).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 1"]');
		const overseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		const assistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		overseer.value = "servant-1";
		overseer.dispatchEvent(new Event("change", { bubbles: true }));
		assistant.value = "elder-1";
		assistant.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Stage planned leadership", dialog).click();
		await vi.waitFor(() => expect(buttonNamed("Save draft", mount).disabled).toBe(false));
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Push changes", mount).disabled).toBe(false));
		expect(mount.textContent).toContain("Groups with leadership changes1");
		buttonNamed("Push changes", mount).click();
		const pushDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(pushDialog.textContent).toContain("1 group with leadership changes");
		buttonNamed("Push to live groups", pushDialog).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.path === "groups/builder/push")).toBe(true));
		expect(writeRequests.find((request) => request.path === "groups/builder/push")?.body).toEqual({
			expectedVersion: 1,
			confirm: true,
			applyLeadership: true,
			applyRetirements: false,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Leadership updated for 1 group."));
	});

	it("keeps duplicate and moved-away planned leaders accessible for correction and blocks push", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		const groupOneCard = mount.querySelector<HTMLElement>('[data-builder-group-id="1"]') as HTMLElement;
		const launcher = buttonNamed("Plan leadership", groupOneCard);
		launcher.focus();
		launcher.click();
		let dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 1"]');
		const assistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		assistant.value = "elder-1";
		assistant.dispatchEvent(new Event("change", { bubbles: true }));
		expect(assistant.validationMessage).toContain("different people");
		expect(assistant.getAttribute("aria-invalid")).toBe("true");
		buttonNamed("Stage planned leadership", dialog).click();
		await Promise.resolve();
		expect(dialog.isConnected).toBe(true);
		expect(writeRequests).toHaveLength(0);
		buttonNamed("Cancel", dialog).click();
		// The choice was changed but never staged, so closing asks first.
		const discardQuestion = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(discardQuestion.getAttribute("aria-label")).toBe("Discard unsaved changes?");
		buttonNamed("Discard changes", discardQuestion).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
		expect(document.activeElement).toBe(launcher);

		(mount.querySelector('[data-builder-focus="person-elder-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 2", mount).click();
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.method === "PUT")).toBe(true));
		await vi.waitFor(() => expect(buttonNamed("Plan leadership", mount.querySelector('[data-builder-group-id="1"]') as HTMLElement).disabled).toBe(false));
		expect(mount.textContent).toContain("planned leadership issue");
		expect(buttonNamed("Push changes", mount).disabled).toBe(true);
		buttonNamed("Plan leadership", mount.querySelector('[data-builder-group-id="1"]') as HTMLElement).click();
		dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 1"]');
		const invalidOverseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		expect(invalidOverseer.value).toBe("elder-1");
		expect(invalidOverseer.selectedOptions[0].textContent).toContain("planned selection is not eligible");
		expect(invalidOverseer.getAttribute("aria-invalid")).toBe("true");
		const describedBy = String(invalidOverseer.getAttribute("aria-describedby") || "").split(" ");
		expect(describedBy.every((id) => Boolean(dialog.querySelector(`#${id}`)))).toBe(true);
	});

	it("does not label a retained invalid leader as incoming after their planned placement moves away", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		(mount.querySelector('[data-builder-focus="person-servant-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 2", mount).click();
		buttonNamed("Plan leadership", mount.querySelector('[data-builder-group-id="2"]') as HTMLElement).click();
		let dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 2"]');
		const assistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		assistant.value = "servant-1";
		assistant.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Stage planned leadership", dialog).click();
		await vi.waitFor(() => expect(dialog.isConnected).toBe(false));

		(mount.querySelector('[data-builder-focus="person-servant-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 1", mount).click();
		buttonNamed("Plan leadership", mount.querySelector('[data-builder-group-id="2"]') as HTMLElement).click();
		dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 2"]');
		const retained = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		expect(retained.value).toBe("servant-1");
		expect(retained.selectedOptions[0].textContent).toContain("planned selection is not eligible");
		expect(retained.selectedOptions[0].textContent).not.toContain("incoming");
		expect(retained.getAttribute("aria-invalid")).toBe("true");
	});

	it("preserves staged leadership when a membership-only manager saves placements and blocks their push", async () => {
		const { mount, writeRequests } = await startGroupsView(false, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 3,
			initialLeadership: {
				"1": { overseerParticipantId: "servant-1", assistantParticipantId: "elder-1" },
				"2": { overseerParticipantId: "elder-2", assistantParticipantId: null },
			},
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		expect([...mount.querySelectorAll("button")].map((button) => button.textContent?.trim())).not.toContain("Plan leadership");
		expect(mount.textContent).toContain("access manager must resolve and push planned leadership or group-retirement changes");
		expect(buttonNamed("Push changes", mount).disabled).toBe(true);

		(mount.querySelector('[data-builder-focus="person-publisher-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 2", mount).click();
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.method === "PUT")).toBe(true));
		expect(writeRequests.find((request) => request.method === "PUT")?.body.leadership).toEqual({
			"1": { overseerParticipantId: "servant-1", assistantParticipantId: "elder-1" },
			"2": { overseerParticipantId: "elder-2", assistantParticipantId: null },
		});
		expect(buttonNamed("Push changes", mount).disabled).toBe(true);
		expect(writeRequests.some((request) => request.path === "groups/builder/push")).toBe(false);
	});

	it("lets a membership-only manager save and push a membership-only draft", async () => {
		const { mount, writeRequests } = await startGroupsView(false, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		expect(mount.textContent).toContain("Place names into groups");
		expect(mount.textContent).toContain("Existing planned leadership and retirements are preserved");
		expect(mount.textContent).not.toContain("Place names and plan leadership");

		(mount.querySelector('[data-builder-focus="person-publisher-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 2", mount).click();
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Push changes", mount).disabled).toBe(false));
		buttonNamed("Push changes", mount).click();
		const pushDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Push to live groups", pushDialog).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.path === "groups/builder/push")).toBe(true));
		expect(writeRequests.find((request) => request.path === "groups/builder/push")?.body).toEqual({
			expectedVersion: 1,
			confirm: true,
			applyLeadership: false,
			applyRetirements: false,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("1 participant moved."));
		expect(mount.textContent).not.toContain("Leadership updated for 0 groups.");
	});

	it("keeps dirty planned leadership until reload is confirmed and restores toolbar focus", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 2,
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		buttonNamed("Plan leadership", mount.querySelector('[data-builder-group-id="1"]') as HTMLElement).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Plan leadership — Group 1"]');
		const overseer = dialog.querySelector<HTMLSelectElement>('select[name="overseerParticipantId"]') as HTMLSelectElement;
		const assistant = dialog.querySelector<HTMLSelectElement>('select[name="assistantParticipantId"]') as HTMLSelectElement;
		overseer.value = "servant-1";
		overseer.dispatchEvent(new Event("change", { bubbles: true }));
		assistant.value = "elder-1";
		assistant.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Stage planned leadership", dialog).click();
		await vi.waitFor(() => expect((mount.querySelector('[data-builder-group-id="1"]') as HTMLElement).textContent).toContain("Unsaved planned leadership"));

		const reload = buttonNamed("Reload shared draft", mount);
		reload.focus();
		reload.click();
		let confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Cancel", confirmDialog).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());
		expect((mount.querySelector('[data-builder-group-id="1"]') as HTMLElement).textContent).toContain("Planned overseer: Sam Servant · Planned assistant: Eli Elder");
		expect(writeRequests).toHaveLength(0);

		buttonNamed("Reload shared draft", mount).click();
		confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Reload draft", confirmDialog).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("The latest shared draft was loaded."));
		const restoredCard = mount.querySelector('[data-builder-group-id="1"]') as HTMLElement;
		expect(restoredCard.textContent).toContain("Planned overseer: Eli Elder · Planned assistant: Sam Servant");
		expect(restoredCard.textContent).toContain("Planned leadership matches live");
		expect(document.activeElement).toBe(mount.querySelector('[data-builder-focus="reload"]'));
		expect(buttonNamed("Draft saved", mount).disabled).toBe(true);
	});

	it("keeps current leadership visible after a proposed move and preserves a failed-save status", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			saveFailure: { message: "Another manager changed this shared draft.", code: "group_builder_conflict" },
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		const leader = mount.querySelector<HTMLButtonElement>('[data-builder-focus="person-elder-1"]') as HTMLButtonElement;
		expect(leader.textContent).toContain("Current group overseer");
		leader.click();
		buttonNamed("Place in Group 2", mount).click();

		const movedLeader = mount.querySelector<HTMLButtonElement>('[data-builder-focus="person-elder-1"]') as HTMLButtonElement;
		expect(movedLeader.textContent).toContain("Current group overseer");
		expect(movedLeader.textContent).toContain("Update planned overseer");
		expect(movedLeader.textContent).not.toContain("Current overseer role ends on push");
		expect(mount.textContent).toContain("planned leadership issue");
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(mount.querySelector('[role="alert"]')?.textContent).toContain("Another manager changed"));
		expect(document.activeElement).toBe(mount.querySelector('[data-builder-focus="status"]'));

		const filter = mount.querySelector<HTMLInputElement>('input[name="groupBuilderFilter"]') as HTMLInputElement;
		filter.value = "Eli";
		filter.dispatchEvent(new Event("input", { bubbles: true }));
		expect(mount.querySelector('[data-builder-focus="status"]')?.textContent).toContain("Another manager changed");
	});

	it("clears a selection when filtering hides it", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		(mount.querySelector('[data-builder-focus="person-publisher-1"]') as HTMLButtonElement).click();
		expect(mount.textContent).toContain("Place in Group 2");

		const filter = mount.querySelector<HTMLInputElement>('input[name="groupBuilderFilter"]') as HTMLInputElement;
		filter.value = "Eli";
		filter.dispatchEvent(new Event("input", { bubbles: true }));
		expect(mount.textContent).not.toContain("Place in Group 2");
		expect(mount.textContent).toContain("Select a participant to show placement controls.");
		expect(document.activeElement).toBe(mount.querySelector('input[name="groupBuilderFilter"]'));
	});

	it("warns before leaving dirty work and restores focus after unassigning", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		const unassign = mount.querySelector<HTMLButtonElement>('[aria-label="Unassign Una Publisher from Group 1"]') as HTMLButtonElement;
		expect(unassign).toBeTruthy();
		expect(unassign.textContent?.trim()).toBe("Unassign Una Publisher");
		unassign.click();
		expect(document.activeElement).toBe(mount.querySelector('[data-builder-focus="person-publisher-1"]'));
		expect(window.dispatchEvent(new Event("beforeunload", { cancelable: true }))).toBe(false);

		buttonNamed("Back to groups", mount).click();
		let confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(confirmDialog.textContent).toContain("Leave the group builder without saving your membership, leadership, and group-retirement changes?");
		buttonNamed("Cancel", confirmDialog).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());
		expect(mount.textContent).toContain("Proposed group balance");

		buttonNamed("Back to groups", mount).click();
		confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Leave without saving", confirmDialog).click();
		await vi.waitFor(() => expect(mount.querySelectorAll(".clm-group-row")).toHaveLength(2));
	});

	it("sends a confirmed versioned discard and explains that the draft is shared", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 4,
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Shared draft version 4"));
		buttonNamed("Discard draft", mount).click();
		const confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(confirmDialog.textContent).toContain("for every manager");
		expect(confirmDialog.textContent).toContain("planned membership, leadership, and group-retirement changes will be discarded");
		expect(confirmDialog.textContent).toContain("live membership, leadership, and active groups will stay unchanged");
		buttonNamed("Discard draft", confirmDialog).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.method === "DELETE")).toBe(true));
		expect(writeRequests.find((request) => request.method === "DELETE")).toEqual({
			path: "groups/builder",
			method: "DELETE",
			body: { expectedVersion: 4, confirm: true },
		});
	});

	it("shows shared draft metadata and blocks push while backend conflicts remain", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 3,
			initialAssignments: { "publisher-1": 2 },
			updatedAt: "2026-08-24 10:30:00",
			updatedBy: { displayName: "Alex Manager" },
			conflicts: [{
				type: "participant_changed",
				participantId: "publisher-1",
				baseGroupId: 1,
				liveGroupId: 1,
				proposedGroupId: 2,
				message: "Live membership and the saved proposal changed this participant differently.",
			}],
			conflictCount: 3,
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Shared draft version 3"));
		expect(mount.textContent).toContain("updated 2026-08-24 10:30:00");
		expect(mount.textContent).toContain("by Alex Manager");
		expect(mount.textContent).toContain("3 shared-draft conflicts");
		expect(mount.textContent).toContain("Una Publisher: Live membership and the saved proposal changed this participant differently.");
		expect(mount.textContent).toContain("saved: Group 1; live: Group 1; proposed: Group 2");
		expect(mount.querySelector('[data-builder-focus="person-publisher-1"]')?.textContent).toContain("Draft conflict");
		expect(buttonNamed("Push changes", mount).disabled).toBe(true);
		buttonNamed("Push changes", mount).click();
		expect(writeRequests.some((request) => request.path === "groups/builder/push")).toBe(false);
	});

	it("keeps a failed-push error through repaint and explains the safety prerequisites", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 7,
			initialAssignments: { "publisher-1": 2 },
			pushFailure: { message: "Choose a different group overseer before moving this person.", code: "participant_is_group_primary" },
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Push changes", mount).disabled).toBe(false));
		expect(mount.textContent).toContain("Push applies saved membership, leadership, and retirements together");
		expect(mount.textContent).toContain("The members of a family must stay together");
		buttonNamed("Push changes", mount).click();
		const pushDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(pushDialog.textContent).toContain("The members of a family must stay together");
		buttonNamed("Push to live groups", pushDialog).click();
		await vi.waitFor(() => expect(mount.querySelector('[role="alert"]')?.textContent).toContain("Choose a different group overseer"));

		const filter = mount.querySelector<HTMLInputElement>('input[name="groupBuilderFilter"]') as HTMLInputElement;
		filter.value = "Una";
		filter.dispatchEvent(new Event("input", { bubbles: true }));
		expect(mount.querySelector('[data-builder-focus="status"]')?.textContent).toContain("Choose a different group overseer");
	});

	it("reloads the live revision after a stale-save conflict and uses it on the next save", async () => {
		const oldRevision = "1".repeat(64);
		const newRevision = "2".repeat(64);
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			liveRevision: oldRevision,
			reloadedLiveRevision: newRevision,
			saveFailure: { message: "Live group membership changed. Reload the builder and review it before saving.", code: "group_builder_live_conflict" },
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		(mount.querySelector('[data-builder-focus="person-publisher-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 2", mount).click();
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(mount.querySelector('[role="alert"]')?.textContent).toContain("Live group membership changed"));
		expect(writeRequests.at(-1)?.body.expectedLiveRevision).toBe(oldRevision);

		buttonNamed("Reload shared draft", mount).click();
		const reloadDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Reload draft", reloadDialog).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("The latest shared draft was loaded."));
		(mount.querySelector('[data-builder-focus="person-publisher-1"]') as HTMLButtonElement).click();
		buttonNamed("Place in Group 2", mount).click();
		buttonNamed("Save draft", mount).click();
		await vi.waitFor(() => expect(writeRequests.filter((request) => request.method === "PUT")).toHaveLength(2));
		expect(writeRequests.at(-1)?.body.expectedLiveRevision).toBe(newRevision);
	});

	it("lets a manager explicitly rebase a conflicted shared draft without manufacturing a local edit", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 5,
			conflicts: [{ type: "group_added", groupId: 2, message: "A new active group was added after this draft was saved." }],
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Resolve and save draft", mount).disabled).toBe(false));

		buttonNamed("Resolve and save draft", mount).click();
		const resolveDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(resolveDialog.textContent).toContain("new shared baseline");
		buttonNamed("Save baseline", resolveDialog).click();
		await vi.waitFor(() => expect(writeRequests.some((request) => request.method === "PUT")).toBe(true));
		await vi.waitFor(() => expect(mount.textContent).not.toContain("shared-draft conflict"));
	});

	it("keeps a participant with a removed proposed target visible for reassignment", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 2,
			initialAssignments: { "publisher-1": 99 },
			conflicts: [{
				type: "target_inactive",
				participantId: "publisher-1",
				baseGroupId: 1,
				liveGroupId: 1,
				proposedGroupId: 99,
				message: "The proposed target group is no longer active.",
			}],
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("The proposed target group is no longer active."));
		const person = mount.querySelector<HTMLButtonElement>('[data-builder-focus="person-publisher-1"]') as HTMLButtonElement;
		expect(person).toBeTruthy();
		expect(person.closest(".clm-group-builder-column")?.querySelector("h2")?.textContent).toBe("Unassigned");
		person.click();
		buttonNamed("Place in Group 2", mount).click();
		expect(buttonNamed("Resolve and save draft", mount).disabled).toBe(false);
	});

	it("keeps a failed versioned discard visible and leaves the shared draft open", async () => {
		const { mount, writeRequests } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 8,
			discardFailure: { message: "Another manager replaced this draft.", code: "group_builder_conflict" },
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Discard draft", mount).disabled).toBe(false));
		buttonNamed("Discard draft", mount).click();
		const discardDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Discard draft", discardDialog).click();
		await vi.waitFor(() => expect(mount.querySelector('[role="alert"]')?.textContent).toContain("Another manager replaced"));
		expect(mount.textContent).toContain("Proposed group balance");
		expect(writeRequests.find((request) => request.method === "DELETE")?.body).toEqual({ expectedVersion: 8, confirm: true });
	});

	it("warns when a proposed group has elders but none of them is active", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			initialHasDraft: true,
			initialVersion: 3,
			initialAssignments: { "elder-1": 2 },
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));
		const groupOneCard = [...mount.querySelectorAll<HTMLElement>(".clm-grid .clm-card")]
			.find((card) => card.textContent?.includes("Group 1") && card.textContent?.includes("active"));
		expect(groupOneCard?.textContent).toContain("1 elder (0 active)");
		expect(groupOneCard?.textContent).toContain("No active elder");
	});

	it("keeps the filter input node, mid-string caret, and balance cards intact while filtering", async () => {
		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true);
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Proposed group balance"));

		const filter = mount.querySelector<HTMLInputElement>('input[name="groupBuilderFilter"]') as HTMLInputElement;
		const balanceCardsBefore = [...mount.querySelectorAll(".clm-group-builder-analysis-card")];
		expect(balanceCardsBefore).toHaveLength(2);

		filter.focus();
		filter.value = "Eld";
		filter.setSelectionRange(1, 1);
		filter.dispatchEvent(new Event("input", { bubbles: true }));

		expect(mount.querySelector('input[name="groupBuilderFilter"]')).toBe(filter);
		expect(document.activeElement).toBe(filter);
		expect(filter.selectionStart).toBe(1);
		expect(filter.selectionEnd).toBe(1);
		const balanceCardsAfterFirst = [...mount.querySelectorAll(".clm-group-builder-analysis-card")];
		expect(balanceCardsAfterFirst).toHaveLength(balanceCardsBefore.length);
		balanceCardsAfterFirst.forEach((card, index) => expect(card).toBe(balanceCardsBefore[index]));
		expect(mount.querySelector('[data-builder-focus="person-elder-1"]')).not.toBeNull();
		expect(mount.querySelector('[data-builder-focus="person-servant-1"]')).toBeNull();

		filter.value = "Eil";
		filter.setSelectionRange(2, 2);
		filter.dispatchEvent(new Event("input", { bubbles: true }));

		expect(mount.querySelector('input[name="groupBuilderFilter"]')).toBe(filter);
		expect(filter.selectionStart).toBe(2);
		expect(filter.selectionEnd).toBe(2);
		expect(mount.querySelector('[data-builder-focus="person-elder-1"]')).toBeNull();

		filter.value = "";
		filter.dispatchEvent(new Event("input", { bubbles: true }));
		expect(mount.querySelector('[data-builder-focus="person-servant-1"]')).not.toBeNull();
		const balanceCardsAfterClear = [...mount.querySelectorAll(".clm-group-builder-analysis-card")];
		balanceCardsAfterClear.forEach((card, index) => expect(card).toBe(balanceCardsBefore[index]));
	});

	it("filters a large roster in place without rebuilding balance cards", async () => {
		const groupCount = 24;
		const participantCount = 360;
		const customGroups: Group[] = Array.from({ length: groupCount }, (_, index) => ({
			id: index + 1,
			publicId: `group-${index + 1}`,
			label: `Group ${index + 1}`,
			displayOrder: index + 1,
			active: true,
			updatedAt: "2026-08-24 08:00:00",
			overseerParticipantId: `p-${index * 15 + 1}`,
			assistantParticipantId: `p-${index * 15 + 2}`,
		}));
		const customParticipants = Array.from({ length: participantCount }, (_, index) => {
			const groupId = Math.floor(index / 15) + 1;
			return {
				id: `p-${index + 1}`,
				groupId,
				firstName: index === 187 ? "Zara" : `Member${index % 25}`,
				lastName: index === 187 ? "UniqueTarget" : `Family${index + 1}`,
				active: index % 15 !== 14,
				isElder: index % 15 === 0,
				isMinisterialServant: index % 15 === 1,
				isBaptized: index % 10 !== 0,
				gender: index % 2 === 0 ? "M" : "F",
			};
		});

		const { mount } = await startGroupsView(true, false, ["Group 1", "Group 2"], true, {
			customGroups,
			customParticipants,
		});
		buttonNamed("Group builder", mount).click();
		await vi.waitFor(() => expect(mount.querySelectorAll(".clm-group-builder-analysis-card")).toHaveLength(groupCount));

		const filter = mount.querySelector<HTMLInputElement>('input[name="groupBuilderFilter"]') as HTMLInputElement;
		const cardsBefore = [...mount.querySelectorAll(".clm-group-builder-analysis-card")];
		filter.focus();

		const start = performance.now();
		filter.value = "UniqueTarget";
		filter.dispatchEvent(new Event("input", { bubbles: true }));
		const elapsedMs = performance.now() - start;

		expect(mount.querySelector('input[name="groupBuilderFilter"]')).toBe(filter);
		expect(mount.querySelectorAll(".clm-group-builder-person")).toHaveLength(1);
		expect(mount.querySelector('[data-builder-focus="person-p-188"]')?.textContent).toContain("Zara UniqueTarget");
		const cardsAfter = [...mount.querySelectorAll(".clm-group-builder-analysis-card")];
		expect(cardsAfter).toHaveLength(groupCount);
		cardsAfter.forEach((card, index) => expect(card).toBe(cardsBefore[index]));
		expect(elapsedMs).toBeLessThan(250);
	});
});
