import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";
import {
	assertButtonsLabelInName,
	assertLabelInName,
	findLabelInNameViolations,
	visibleButtonText,
	visibleLabelText,
} from "./support/label-in-name-guard.mjs";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

const jsonResponse = (data) => ({
	ok: true,
	status: 200,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
});

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete window.CLM_OVERSEER;
});

function bootAdminView(moduleName, routes, extraConfig = {}) {
	document.body.innerHTML = '<div id="clm-overseer-app"></div>';
	window.CLM_OVERSEER = {
		module: moduleName,
		restRoot: "https://example.test/wp-json/clm/v1/",
		nonce: "test-nonce",
		locale: "en_ZA",
		siteDate: "2026-12-21",
		caps: {
			clm_manage_groups: true,
			clm_manage_access: true,
			clm_manage_support: true,
			clm_manage_schedule: true,
			clm_manage_records: true,
			clm_manage_territories: true,
			clm_manage_participants: true,
		},
		...extraConfig,
	};
	vi.stubGlobal("fetch", vi.fn(async (rawUrl) => {
		const url = new URL(String(rawUrl));
		const route = url.pathname.replace(/^.*\/wp-json\/clm\/v1\//, "");
		const withQuery = url.search ? `${route}${url.search}` : route;
		if (Object.prototype.hasOwnProperty.call(routes, withQuery)) {
			return jsonResponse(routes[withQuery]);
		}
		if (Object.prototype.hasOwnProperty.call(routes, route)) {
			return jsonResponse(routes[route]);
		}
		return jsonResponse({});
	}));
	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app");
}

describe("WCAG 2.2 SC 2.5.3 Label in Name DOM guard", () => {
	it("passes on compliant buttons and fails on split or omitted aria-labels (F96)", () => {
		const container = document.createElement("div");
		container.innerHTML = `
			<button type="button" aria-label="Move up: Group 1">Move up</button>
			<button type="button" aria-label="Prepare message: weekly assignments for 2026-12-21">Prepare message</button>
			<button type="button" aria-label="Dismiss"><span aria-hidden="true">&times;</span></button>
			<button type="button">Plain button</button>
		`;
		expect(findLabelInNameViolations(container)).toEqual([]);
		expect(() => assertButtonsLabelInName(container)).not.toThrow();

		const broken = document.createElement("div");
		broken.innerHTML = `
			<button type="button" aria-label="Move Group 1 up">Move up</button>
			<button type="button" aria-label="Send the report for November 2026 early">Send early</button>
		`;
		const violations = findLabelInNameViolations(broken);
		expect(violations).toEqual([
			{ visibleText: "Move up", ariaLabel: "Move Group 1 up" },
			{ visibleText: "Send early", ariaLabel: "Send the report for November 2026 early" },
		]);
		expect(() => assertButtonsLabelInName(broken, "broken fixture")).toThrow(
			/WCAG 2\.2 SC 2\.5\.3 \(Label in Name \/ F96\) violation in broken fixture/,
		);
	});

	it("ignores aria-hidden and screen-reader-text spans when computing visible button text", () => {
		const btn = document.createElement("button");
		btn.innerHTML = `<span aria-hidden="true">*</span> Move up <span class="screen-reader-text">extra</span>`;
		expect(visibleButtonText(btn)).toBe("Move up");
	});
});

describe("admin-app.js rendered views satisfy WCAG 2.2 SC 2.5.3", () => {
	it("enforces Label in Name on Groups view (Move up, Move down, Update Name/ Overseers)", async () => {
		const mount = bootAdminView("groups", {
			groups: {
				groups: [
					{ id: 1, publicId: "grp-1", label: "Group 1", active: true, sortOrder: 1 },
					{ id: 2, publicId: "grp-2", label: "Group 2", active: true, sortOrder: 2 },
				],
			},
			participants: {
				participants: [
					{ id: "p-1", firstName: "Alan", lastName: "Elder", groupId: 1, active: true, appointment: "elder" },
				],
			},
		});
		await vi.waitFor(() => expect(mount.querySelectorAll(".clm-group-move").length).toBe(4));
		assertButtonsLabelInName(mount, "admin groups view");

		const moveButtons = [...mount.querySelectorAll(".clm-group-move")];
		expect(moveButtons.map((btn) => btn.getAttribute("aria-label"))).toEqual([
			"Move up: Group 1",
			"Move down: Group 1",
			"Move up: Group 2",
			"Move down: Group 2",
		]);
	});

	it("enforces Label in Name on Support roster Prepare message and revision history restore buttons", async () => {
		const mount = bootAdminView("support", {
			"ui-preferences": { siteDate: "2026-12-21", supportArchivedMonths: [] },
			support: {
				weeks: [
					{ id: "w-1", weekDate: "2026-12-21", meetingDate: "2026-12-23", weekendDate: "2026-12-27", assignments: {} },
					{ id: "w-2", weekDate: "2026-12-28", meetingDate: "2026-12-30", weekendDate: "2027-01-03", assignments: {} },
				],
			},
			"participants/directory": {
				participants: [
					{ id: "p-1", firstName: "Sam", lastName: "Sound", displayName: "Sam Sound", active: true, groupId: 1, supportRoles: ["sound"] },
				],
			},
			groups: { groups: [{ id: 1, label: "Group 1", active: true }] },
			"support/revisions": {
				assignmentCount: 3,
				autoFillCount: 0,
				stateToken: "state-token",
				revisions: [
					{ id: "rev-1", action: "manual_save", actorName: "Coordinator", createdAt: "2026-12-18 10:00:00", assignmentCount: 3, restorable: true },
					{ id: "rev-2", action: "manual_save", actorName: "Secretary", createdAt: "2026-12-17 09:00:00", assignmentCount: 2, restorable: false },
				],
			},
		}, {
			caps: { clm_manage_support_roster: true },
			congregationProfile: {
				supportRoles: {
					sound: { label: "Sound", enabled: true, meetingScope: "both" },
				},
			},
			congregationProfileReadable: true,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Prepare message"));
		assertButtonsLabelInName(mount, "admin support roster view");

		const prepareButtons = [...mount.querySelectorAll("button")].filter((btn) => btn.textContent === "Prepare message");
		expect(prepareButtons).toHaveLength(2);
		expect(prepareButtons[0].getAttribute("aria-label")).toBe("Prepare message: weekly assignments for 2026-12-21");
		expect(prepareButtons[1].getAttribute("aria-label")).toBe("Prepare message: weekly assignments for 2026-12-28");
		// The tooltip is the same sentence, so it is not read out as a second description.
		expect(prepareButtons[0].title).toBe("Prepare message: weekly assignments for 2026-12-21");

		const historyBtn = [...mount.querySelectorAll("button")].find((btn) => btn.textContent?.includes("Revision history"));
		expect(historyBtn).toBeTruthy();
		historyBtn.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-schedule-revision-history")).not.toBeNull());
		const dialog = document.querySelector(".clm-dialog");
		assertButtonsLabelInName(dialog, "support roster revision history dialog");

		const restoreButtons = [...dialog.querySelectorAll("button")].filter((btn) => btn.textContent === "Restore this version");
		expect(restoreButtons).toHaveLength(2);
		expect(restoreButtons[0].getAttribute("aria-label")).toContain("Restore this version:");
		expect(restoreButtons[1].disabled).toBe(true);
		expect(restoreButtons[1].getAttribute("aria-label")).toContain("Restore this version:");
		const describedBy = restoreButtons[1].getAttribute("aria-describedby");
		expect(describedBy).toBeTruthy();
		expect(dialog.querySelector(`#${describedBy}`)?.textContent).toContain("Unavailable");
	});

	it("enforces Label in Name on Publisher Records (Open S-21 and PDF)", async () => {
		const mount = bootAdminView("records", {
			"ui-preferences": { siteDate: "2026-12-21" },
			groups: { groups: [{ id: 1, label: "Group 1", active: true }] },
			"publisher-records": {
				serviceYear: "2026-2027",
				records: [
					{ id: "p-1", firstName: "Dora", lastName: "Publisher", groupId: 1, active: true, reportedMonths: 4, totalHours: 20 },
				],
			},
		}, {
			canManageCongregationRecords: true,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Open S-21"));
		assertButtonsLabelInName(mount, "admin publisher records view");

		const openBtn = [...mount.querySelectorAll("button")].find((btn) => btn.textContent === "Open S-21");
		const pdfBtn = [...mount.querySelectorAll("button")].find((btn) => btn.textContent === "PDF");
		expect(openBtn?.getAttribute("aria-label")).toBe("Open S-21: publisher record for Dora Publisher");
		expect(pdfBtn?.getAttribute("aria-label")).toBe("PDF: download S-21 for Dora Publisher");
	});

	it("names each assignment slot and each eligible participant by its visible words and then its part", async () => {
		const student = { id: "p-1", firstName: "Dora", lastName: "Publisher" };
		const mount = bootAdminView("schedule", {
			"ui-preferences": { siteDate: "2026-12-21", scheduleArchivedMonths: [] },
			groups: { groups: [{ id: 1, label: "Group 1", active: true }] },
			events: { events: [] },
			"schedule/months": { months: [] },
			weeks: { weeks: [{ id: 7, weekDate: "2026-12-21", meetingDate: "2026-12-23", parts: [] }] },
			"schedule/revisions": { assignmentCount: 0, stateToken: "t", revisions: [] },
			"weeks/7": {
				id: 7,
				weekDate: "2026-12-21",
				meetingDate: "2026-12-23",
				prevMonth: "2026-11",
				prevMonthByParticipant: { "p-1": [{ title: "Bible Reading" }] },
				parts: [
					{ id: 71, section: "ministry", partType: "conversation", title: "Starting a Conversation", requiresAssistant: true, assignments: [
						{ role: "student", participantId: "p-1", participant: student },
					] },
					{ id: 72, section: "ministry", partType: "followUp", title: "Following Up", requiresAssistant: true, assignments: [] },
				],
			},
			"weeks/7/revisions": { assignmentCount: 1, stateToken: "t", revisions: [] },
			"parts/72/eligible": {
				candidates: [
					{
						id: "p-2", firstName: "Alan", lastName: "Elder", appointment: "elder", recommendationPercentage: 100,
						assignmentContext: { previousWeek: [{ title: "Bible Reading", role: "student" }] },
					},
				],
			},
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Assign people"));
		[...mount.querySelectorAll("button")].find((btn) => btn.textContent === "Assign people").click();
		await vi.waitFor(() => expect(mount.querySelectorAll("button.clm-assignment-slot").length).toBe(4));
		assertButtonsLabelInName(mount, "schedule assignment board");

		const slots = [...mount.querySelectorAll("button.clm-assignment-slot")];
		const names = slots.map((slot) => slot.getAttribute("aria-label"));
		// Every slot starts with exactly the words it shows and ends with its part.
		for (const slot of slots) {
			expect(slot.getAttribute("aria-label").startsWith(`${visibleButtonText(slot)}: for `)).toBe(true);
		}
		expect(names[1]).toBe("Assistant Unassigned Choose person: for Starting a Conversation");
		expect(names[2]).toBe("Student Unassigned Choose person: for Following Up");
		expect(names[3]).toBe("Assistant Unassigned Choose person: for Following Up");
		expect(names[0]).toMatch(/^Student Dora Publisher Change person( .+)?: for Starting a Conversation$/);
		// Two parts with the same empty role are still told apart.
		expect(new Set(names).size).toBe(4);
		// Only the shared instructions are a description, and no extra hidden text sits beside a slot.
		for (const slot of slots) {
			const describedBy = slot.getAttribute("aria-describedby");
			expect(describedBy).toMatch(/^clm-schedule-instructions-[A-Za-z0-9_-]+$/);
			expect(document.getElementById(describedBy)).not.toBeNull();
			expect(slot.parentElement.querySelector(".screen-reader-text")).toBeNull();
		}

		slots[2].click();
		await vi.waitFor(() => expect(mount.querySelectorAll("button.clm-schedule-candidate-button").length).toBe(1));
		assertButtonsLabelInName(mount, "schedule eligible participants");
		const candidate = mount.querySelector("button.clm-schedule-candidate-button");
		const candidateName = candidate.getAttribute("aria-label");
		expect(candidateName.startsWith(`${visibleButtonText(candidate)}: `)).toBe(true);
		expect(candidateName.startsWith("Alan Elder Elder ")).toBe(true);
		expect(candidateName).toContain(" Assign ");
		expect(candidateName.endsWith(": as Student for Following Up")).toBe(true);
		expect(candidate.getAttribute("aria-describedby")).toBe(slots[2].getAttribute("aria-describedby"));
		// The list item holds the button and nothing else to be read a second time.
		expect(candidate.parentElement.getAttribute("role")).toBe("listitem");
		expect(candidate.parentElement.children).toHaveLength(1);
	});

	it("checks <label>-wrapped and for-associated input, textarea, and select controls in the Label in Name guard", () => {
		const compliant = document.createElement("div");
		compliant.innerHTML = `
			<label class="clm-field">
				<span>Select month</span>
				<input type="month" aria-label="Select month: YYYY-MM">
				<span id="hint-1" hidden>Format: YYYY-MM</span>
			</label>
			<label for="notes-box">Copy-ready message preview <span class="clm-sr-only">extra</span></label>
			<textarea id="notes-box"></textarea>
			<label for="group-select">Group</label>
			<select id="group-select" aria-label="Group: active list">
				<option value="1">Option text that must not pollute visible label</option>
			</select>
			<label><span>Hidden field</span><input type="hidden" aria-label="Different name"></label>
		`;
		expect(findLabelInNameViolations(compliant)).toEqual([]);
		expect(() => assertLabelInName(compliant, "compliant form controls")).not.toThrow();
		expect(visibleLabelText(compliant.querySelector("label.clm-field"))).toBe("Select month");
		expect(visibleLabelText(compliant.querySelector('label[for="notes-box"]'))).toBe("Copy-ready message preview");

		const broken = document.createElement("div");
		broken.innerHTML = `
			<label class="clm-field"><span>Filter names</span><input type="search" aria-label="Filter participant names"></label>
			<label for="msg-preview">Copy-ready message preview</label>
			<textarea id="msg-preview" aria-label="Weekly assignment message preview"></textarea>
			<label class="clm-field"><span>Group</span><select aria-label="Choose congregation group"><option>One</option></select></label>
		`;
		expect(findLabelInNameViolations(broken)).toEqual([
			{ visibleText: "Filter names", ariaLabel: "Filter participant names" },
			{ visibleText: "Copy-ready message preview", ariaLabel: "Weekly assignment message preview" },
			{ visibleText: "Group", ariaLabel: "Choose congregation group" },
		]);
		expect(() => assertLabelInName(broken, "broken form controls")).toThrow(
			/WCAG 2\.2 SC 2\.5\.3 \(Label in Name \/ F96\) violation in broken form controls/,
		);
	});

	it("hardens admin-app.js field() against conflicting aria-labels and supports describedBy/hint merging", () => {
		const nodeStart = adminScript.indexOf("\tfunction node(tag, attrs = {}, children = []) {");
		const nodeEnd = adminScript.indexOf("\tfunction svgNode(", nodeStart);
		const accessibleStart = adminScript.indexOf("\tfunction accessibleLabel(visibleText, context = '') {");
		const accessibleEnd = adminScript.indexOf("\tconst button =", accessibleStart);
		const fieldStart = adminScript.indexOf("\tlet fieldHintSequence = 0;");
		const fieldEnd = adminScript.indexOf("\tfunction input(name,", fieldStart);
		expect(nodeStart).toBeGreaterThan(-1);
		expect(accessibleStart).toBeGreaterThan(-1);
		expect(fieldStart).toBeGreaterThan(-1);

		const loadField = new Function(
			"document",
			"Node",
			`${adminScript.slice(nodeStart, nodeEnd)}\n${adminScript.slice(accessibleStart, accessibleEnd)}\n${adminScript.slice(fieldStart, fieldEnd)}\nreturn { field };`,
		);
		const { field } = loadField(document, window.Node);

		// Conflicting aria-label is normalized with accessibleLabel() so it starts with the visible label.
		const conflicting = document.createElement("input");
		conflicting.setAttribute("aria-label", "Filter participant names");
		const conflictingLabel = field("Filter names", conflicting);
		expect(conflicting.getAttribute("aria-label")).toBe("Filter names: Filter participant names");
		expect(findLabelInNameViolations(conflictingLabel)).toEqual([]);

		// Redundant aria-label matching visible label is removed so native <label> supplies the name.
		const redundant = document.createElement("input");
		redundant.setAttribute("aria-label", "  Filter   names ");
		field("Filter names", redundant);
		expect(redundant.hasAttribute("aria-label")).toBe(false);

		// Valid prefix aria-label built with accessibleLabel() is preserved.
		const prefixed = document.createElement("input");
		prefixed.setAttribute("aria-label", "Select month: YYYY-MM");
		field("Select month", prefixed);
		expect(prefixed.getAttribute("aria-label")).toBe("Select month: YYYY-MM");

		// Non-alphanumeric / empty labels leave aria-label untouched.
		const iconOnly = document.createElement("input");
		iconOnly.setAttribute("aria-label", "Custom search");
		field("×", iconOnly);
		expect(iconOnly.getAttribute("aria-label")).toBe("Custom search");

		// describedBy and hint merge space-separated IDs without clobbering existing aria-describedby tokens.
		const described = document.createElement("textarea");
		described.setAttribute("aria-describedby", "warn-1 warn-2");
		const describedLabel = field("Copy-ready message preview", described, {
			describedBy: ["warn-2", "status-1"],
			hint: "Format: YYYY-MM",
		});
		const tokens = described.getAttribute("aria-describedby").split(/\s+/);
		expect(tokens.slice(0, 3)).toEqual(["warn-1", "warn-2", "status-1"]);
		expect(tokens).toHaveLength(4);
		const hintEl = describedLabel.querySelector(`#${tokens[3]}`);
		expect(hintEl).not.toBeNull();
		expect(hintEl.hidden).toBe(true);
		expect(hintEl.textContent).toBe("Format: YYYY-MM");
		expect(visibleLabelText(describedLabel)).toBe("Copy-ready message preview");
	});

	it("enforces Label in Name on Group Builder filterInput", async () => {
		const mount = bootAdminView("groups", {
			groups: {
				groups: [
					{ id: 1, publicId: "grp-1", label: "Group 1", active: true, sortOrder: 1 },
				],
			},
			participants: {
				participants: [
					{ id: "p-1", firstName: "Alan", lastName: "Elder", groupId: 1, active: true, appointment: "elder" },
				],
			},
			"groups/builder": {
				hasDraft: false,
				version: 0,
				groups: [
					{ id: 1, publicId: "grp-1", label: "Group 1", active: true, sortOrder: 1 },
				],
				participants: [
					{ id: "p-1", firstName: "Alan", lastName: "Elder", groupId: 1, active: true, appointment: "elder" },
				],
				assignments: { "p-1": 1 },
				leadership: {},
				retiredGroupIds: [],
				conflicts: [],
				leadershipIssues: [],
				totals: { active: 1 },
			},
		}, {
			canManageGroupBuilder: true,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Group builder"));
		const openBuilder = [...mount.querySelectorAll("button")].find((btn) => btn.textContent === "Group builder");
		expect(openBuilder).toBeTruthy();
		openBuilder.click();

		await vi.waitFor(() => expect(mount.querySelector('input[name="groupBuilderFilter"]')).not.toBeNull());
		assertLabelInName(mount, "admin group builder view");

		const filterInput = mount.querySelector('input[name="groupBuilderFilter"]');
		const wrappingLabel = filterInput.closest("label.clm-field");
		expect(wrappingLabel).not.toBeNull();
		expect(visibleLabelText(wrappingLabel)).toBe("Filter names");
		expect(filterInput.hasAttribute("aria-label")).toBe(false);
	});

	it("enforces Label in Name on Support Roster Weekly Assignment Message dialog preview while keeping warning aria-describedby", async () => {
		const mount = bootAdminView("support", {
			"ui-preferences": { siteDate: "2026-12-21", supportArchivedMonths: [] },
			support: {
				weeks: [
					{ id: "w-1", weekDate: "2026-12-21", meetingDate: "2026-12-23", weekendDate: "2026-12-27", assignments: {} },
				],
			},
			"participants/directory": {
				participants: [
					{ id: "p-1", firstName: "Sam", lastName: "Sound", displayName: "Sam Sound", active: true, groupId: 1, supportRoles: ["sound"] },
				],
			},
			groups: { groups: [{ id: 1, label: "Group 1", active: true }] },
			"support/revisions": { assignmentCount: 0, autoFillCount: 0, stateToken: "t", revisions: [] },
			"support/digests/preview": {
				weekDate: "2026-12-21",
				assigned: 0,
				total: 2,
				complete: false,
				cancelled: false,
				message: "Weekly assignments for 2026-12-21",
				sections: [
					{ key: "sound", label: "Sound", message: "Sound: unassigned" },
				],
			},
		}, {
			caps: { clm_manage_support_roster: true },
			congregationProfile: {
				supportRoles: {
					sound: { label: "Sound", enabled: true, meetingScope: "both" },
				},
			},
			congregationProfileReadable: true,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Prepare message"));
		const prepareBtn = [...mount.querySelectorAll("button")].find((btn) => btn.textContent === "Prepare message");
		prepareBtn.click();

		await vi.waitFor(() => expect(document.querySelector('textarea[name="message"]')).not.toBeNull());
		const dialog = document.querySelector(".clm-dialog");
		assertLabelInName(dialog, "support roster weekly assignment message dialog");

		const preview = dialog.querySelector('textarea[name="message"]');
		const wrappingLabel = preview.closest("label.clm-field");
		expect(wrappingLabel).not.toBeNull();
		expect(visibleLabelText(wrappingLabel)).toBe("Copy-ready message preview");
		expect(preview.hasAttribute("aria-label")).toBe(false);
		const describedBy = preview.getAttribute("aria-describedby");
		expect(describedBy).toBeTruthy();
		for (const id of describedBy.split(/\s+/)) {
			expect(dialog.querySelector(`#${id}`)).not.toBeNull();
		}
	});

	it("enforces Label in Name on Territory Progress roadSearch initially and after filtering", async () => {
		const sourceRevision = "a".repeat(64);
		const road1Id = `road_${"1".repeat(40)}`;
		const road2Id = `road_${"2".repeat(40)}`;
		const cycle = {
			id: "cycle-1",
			territoryId: 11,
			number: 11,
			locality: "Oak Ridge",
			status: "in_progress",
			current: true,
			assignedDate: "2026-12-01",
			allocationType: "group",
			allocationGroupId: 1,
			rowVersion: 1,
			sourceRevision,
			roadCount: 2,
			workedRoadIds: [],
			partialRoadIds: [],
			source: {
				revision: sourceRevision,
				view: { center: { lat: -26.2, lng: 28.0 }, zoom: 16, rotation: 0 },
				boundary: [
					{ lat: -26.201, lng: 27.999 },
					{ lat: -26.201, lng: 28.001 },
					{ lat: -26.199, lng: 28.001 },
				],
				roads: [
					{ id: road1Id, name: "Oak Avenue", points: [{ lat: -26.2, lng: 28.0 }, { lat: -26.2005, lng: 28.0005 }] },
					{ id: road2Id, name: "Pine Street", points: [{ lat: -26.2002, lng: 27.9998 }, { lat: -26.2006, lng: 28.0002 }] },
				],
			},
		};
		const mount = bootAdminView("territory-progress", {
			"territory-allocation-cycles?includeHistory=1&historyOffset=0": {
				today: "2026-12-21",
				stats: { currentCount: 1, inProgressCount: 1, completedCount: 0, cancelledCount: 0 },
				pagination: { historyOffset: 0, historyLimit: 20, historyReturned: 0, historyTotal: 0, historyHasPrevious: false, historyHasMore: false },
				cycles: [cycle],
			},
			groups: { groups: [{ id: 1, label: "Group 1", active: true }] },
			"territory-allocation-cycles/cycle-1": cycle,
		});
		await vi.waitFor(() => expect(mount.querySelector('input[name="territoryProgressRoadSearch"]')).not.toBeNull());
		assertLabelInName(mount, "territory progress initial render");

		const roadSearch = mount.querySelector('input[name="territoryProgressRoadSearch"]');
		const wrappingLabel = roadSearch.closest("label.clm-field");
		expect(wrappingLabel).not.toBeNull();
		expect(visibleLabelText(wrappingLabel)).toBe("Find a road");
		expect(roadSearch.hasAttribute("aria-label")).toBe(false);

		const statusId = roadSearch.getAttribute("aria-describedby");
		expect(statusId).toBeTruthy();
		const statusEl = mount.querySelector(`#${statusId}`);
		expect(statusEl).not.toBeNull();
		expect(statusEl.getAttribute("role")).toBe("status");
		expect(statusEl.getAttribute("aria-live")).toBe("polite");
		expect(statusEl.textContent).toContain("2 road sections shown");

		// Typing a filter query updates the polite status region without setting a conflicting aria-label.
		roadSearch.value = "Oak";
		roadSearch.dispatchEvent(new Event("input", { bubbles: true }));
		assertLabelInName(mount, "territory progress after road search");
		expect(roadSearch.hasAttribute("aria-label")).toBe(false);
		expect(statusEl.textContent).toContain("1 matching road section shown");
	});

	it("enforces Label in Name on Settings Archived Schedule Months picker while exposing YYYY-MM format hint", async () => {
		const mount = bootAdminView("settings", {
			"ui-preferences": { siteDate: "2026-12-21", scheduleArchivedMonths: ["2026-11"], showPreviousMonthInline: true },
			settings: {
				congregationName: "Central",
				midweekMeetingDay: "thursday",
				circuitVisitMeetingDay: "tuesday",
				weekendMeetingDay: "sunday",
				midweekStartTime: "19:00",
				serviceCartDay: "saturday",
				territoryServiceYearStartMonth: 9,
				scheduleArchivedMonths: ["2026-11"],
				partTypeMinRatings: {},
				hallCongregations: [],
				supportRoles: {},
				chairmanOrder: [],
				cbsConductorOrder: [],
				assignmentRotationCandidates: [],
				assignmentRotationRevision: "a".repeat(64),
				supportDefaultMonth: "current",
				showPreviousMonthInline: true,
				keyConfigured: true,
				territoryMapDefaultView: null,
			},
		}, {
			caps: { clm_manage_security: true },
			congregationProfile: {},
			congregationProfileReadable: true,
			territoryMap: { defaultView: { center: { lat: 0, lng: 0 }, zoom: 2 }, defaultViewFiltered: false },
		});
		await vi.waitFor(() => expect(mount.querySelector('input[name="scheduleArchivedMonthPicker"]')).not.toBeNull());
		assertLabelInName(mount, "settings archived schedule months");

		const monthInput = mount.querySelector('input[name="scheduleArchivedMonthPicker"]');
		const wrappingLabel = monthInput.closest("label.clm-field");
		expect(wrappingLabel).not.toBeNull();
		expect(visibleLabelText(wrappingLabel)).toBe("Select month");
		expect(monthInput.hasAttribute("aria-label")).toBe(false);

		const describedBy = monthInput.getAttribute("aria-describedby");
		expect(describedBy).toBeTruthy();
		const hintEl = mount.querySelector(`#${describedBy}`);
		expect(hintEl).not.toBeNull();
		expect(hintEl.textContent).toContain("YYYY-MM");
	});
});
