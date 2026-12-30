import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";
import { assertButtonsLabelInName } from "./support/label-in-name-guard.mjs";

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

const person = (id, firstName) => ({ id, firstName, lastName: "Publisher", gender: "M" });
const assignment = (id, role, classroom, participant) => ({
	id, role, classroom, participantId: participant.id, participant,
});

const week = (overrides = {}) => ({
	id: 7,
	weekDate: "DECEMBER 21-27",
	meetingDate: "2026-12-23",
	classroomCount: 1,
	parts: [
		{ id: 70, section: "treasures", partType: "chairman", title: "Chairman", assignments: [
			assignment("a-chairman", "chairman", "main", person("p-1", "Adam")),
			assignment("a-counselor", "counselor", "aux_2", person("p-2", "Ben")),
		] },
		{ id: 71, section: "treasures", partType: "bibleReading", title: "Bible Reading", assignments: [
			assignment("a-main", "student", "main", person("p-3", "Carl")),
			assignment("a-aux", "student", "aux_1", person("p-4", "Dan")),
		] },
	],
	...overrides,
});

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete window.CLM_OVERSEER;
});

async function openWeek(shown, answers = {}) {
	document.body.innerHTML = '<div id="clm-overseer-app"></div>';
	window.CLM_OVERSEER = {
		module: "schedule",
		restRoot: "https://example.test/wp-json/clm/v1/",
		nonce: "test-nonce",
		locale: "en_ZA",
		siteDate: "2026-12-21",
		caps: { clm_manage_schedule: true, clm_manage_groups: true },
	};
	const routes = {
		"ui-preferences": { siteDate: "2026-12-21", scheduleArchivedMonths: [] },
		groups: { groups: [] },
		events: { events: [] },
		"schedule/months": { months: [] },
		weeks: { weeks: [{ id: 7, weekDate: "2026-12-21", meetingDate: "2026-12-23", parts: [] }] },
		"schedule/revisions": { assignmentCount: 0, stateToken: "t", revisions: [] },
		"weeks/7": shown,
		"weeks/7/revisions": { assignmentCount: 4, stateToken: "t", revisions: [] },
		...answers,
	};
	const saves = [];
	vi.stubGlobal("fetch", vi.fn(async (rawUrl, init = {}) => {
		const route = new URL(String(rawUrl)).pathname.replace(/^.*\/wp-json\/clm\/v1\//, "");
		if (init.method === "PUT") {
			saves.push({ route, body: JSON.parse(init.body) });
			return jsonResponse(null);
		}
		return jsonResponse(routes[route] ?? {});
	}));
	window.eval(adminScript);
	const mount = document.querySelector("#clm-overseer-app");
	await vi.waitFor(() => expect(mount.textContent).toContain("Assign people"));
	[...mount.querySelectorAll("button")].find((button) => button.textContent === "Assign people").click();
	await vi.waitFor(() => expect(mount.querySelector(".clm-schedule-summary")).not.toBeNull());
	return { mount, saves };
}

const readOnlyNames = (mount) => [...mount.querySelectorAll(".clm-assignment-slot.is-read-only")]
	.map((slot) => slot.getAttribute("aria-label"));
const status = "No longer part of this schedule — use Clear to remove this name";

describe("Schedule board with names in a classroom that is no longer used", () => {
	it("shows each of them with its classroom and a Clear button that clears that classroom", async () => {
		const { mount, saves } = await openWeek(week());

		expect(readOnlyNames(mount)).toEqual([
			`Auxiliary Classroom Counselor (Auxiliary classroom 2) for Chairman: Ben Publisher. ${status}.`,
			`Student (Auxiliary classroom 1) for Bible Reading: Dan Publisher. ${status}.`,
		]);
		// Nobody new can be chosen there, and they do not count as filled roles.
		expect(mount.querySelectorAll("button.clm-assignment-slot")).toHaveLength(2);
		expect(mount.querySelector(".clm-schedule-summary").textContent).toContain("2 of 2 roles assigned.");
		assertButtonsLabelInName(mount, "schedule board with a leftover classroom");

		const clear = mount.querySelector('[aria-label="Clear Student (Auxiliary classroom 1) assignee for Bible Reading"]');
		clear.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog-confirm")).not.toBeNull());
		const dialog = document.querySelector(".clm-dialog-confirm");
		expect(dialog.textContent).toContain("Clear Dan Publisher from Student (Auxiliary classroom 1)");
		[...dialog.querySelectorAll("button")].find((button) => button.textContent === "Clear assignment").click();
		await vi.waitFor(() => expect(saves).toHaveLength(1));
		expect(saves[0]).toEqual({
			route: "assignments",
			body: {
				meetingPartId: 71,
				role: "student",
				classroom: "aux_1",
				participantId: null,
				expectedAssignmentId: "a-aux",
				expectedParticipantId: "p-4",
			},
		});
	});

	it("still offers Clear while the meeting is cancelled", async () => {
		const { mount } = await openWeek(week({ cancelled: true }));

		expect(readOnlyNames(mount).filter((name) => name.includes("Auxiliary classroom"))).toHaveLength(2);
		expect(mount.querySelector('[aria-label="Clear Student (Auxiliary classroom 1) assignee for Bible Reading"]')).not.toBeNull();
		expect(mount.querySelector(".clm-schedule-summary").textContent).toContain("2 of 2 roles still contain");
	});

	it("shows only ordinary slots while the classrooms are in use", async () => {
		const { mount } = await openWeek(week({ classroomCount: 3 }));

		expect(readOnlyNames(mount)).toEqual([]);
		expect(mount.querySelectorAll("button.clm-assignment-slot")).toHaveLength(6);
		expect(mount.querySelector(".clm-schedule-summary").textContent).toContain("4 of 6 roles assigned.");
	});

	it("names the classroom on every Clear and Replace, so two rooms are never mixed up", async () => {
		const { mount, saves } = await openWeek(week({ classroomCount: 2, parts: [week().parts[1]] }), {
			"parts/71/eligible": [person("p-5", "Eli")],
		});

		const clears = [...mount.querySelectorAll(".clm-schedule-clear")];
		expect(clears.map((button) => button.getAttribute("aria-label"))).toEqual([
			"Clear Student (Main hall) assignee for Bible Reading",
			"Clear Student (Auxiliary classroom 1) assignee for Bible Reading",
		]);
		clears[1].click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog-confirm")).not.toBeNull());
		let dialog = document.querySelector(".clm-dialog-confirm");
		expect(dialog.textContent).toContain("Clear Dan Publisher from Student (Auxiliary classroom 1) for “Bible Reading”?");
		[...dialog.querySelectorAll("button")].find((button) => button.textContent === "Clear assignment").click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Student (Auxiliary classroom 1) assignment cleared."));
		expect(saves[0].body.classroom).toBe("aux_1");

		mount.querySelector("button.clm-assignment-slot").click();
		await vi.waitFor(() => expect(mount.querySelector(".clm-schedule-candidate-button")).not.toBeNull());
		expect(mount.querySelector(".clm-schedule-candidate-button").getAttribute("aria-label")).toContain("as Student (Main hall) for Bible Reading");
		mount.querySelector(".clm-schedule-candidate-button").click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog-confirm")).not.toBeNull());
		dialog = document.querySelector(".clm-dialog-confirm");
		expect(dialog.textContent).toContain("Replace Carl Publisher with Eli Publisher as Student (Main hall) for “Bible Reading”?");
	});

	it("shows the speaker of an old Counselor part, who has no slot any more, with a Clear button", async () => {
		const counselorPart = { id: 72, section: "treasures", partType: "counselor", title: "Counselor", assignments: [
			assignment("a-old", "speaker", "main", person("p-6", "Finn")),
		] };
		const chairmanPart = { ...week().parts[0], assignments: [week().parts[0].assignments[0]] };
		for (const [classroomCount, label, summary] of [
			[1, "Speaker", "1 of 1 roles assigned."],
			[2, "Speaker (Main hall)", "1 of 2 roles assigned."],
		]) {
			const { mount, saves } = await openWeek(week({ classroomCount, parts: [chairmanPart, counselorPart] }));

			expect(readOnlyNames(mount)).toEqual([`${label} for Counselor: Finn Publisher. ${status}.`]);
			expect(mount.querySelector(".clm-schedule-summary").textContent).toContain(summary);
			mount.querySelector(`[aria-label="Clear ${label} assignee for Counselor"]`).click();
			await vi.waitFor(() => expect(document.querySelector(".clm-dialog-confirm")).not.toBeNull());
			const dialog = document.querySelector(".clm-dialog-confirm");
			expect(dialog.textContent).toContain(`Clear Finn Publisher from ${label} for “Counselor”?`);
			[...dialog.querySelectorAll("button")].find((button) => button.textContent === "Clear assignment").click();
			await vi.waitFor(() => expect(saves).toHaveLength(1));
			expect(saves[0].body).toEqual({
				meetingPartId: 72,
				role: "speaker",
				classroom: "main",
				participantId: null,
				expectedAssignmentId: "a-old",
				expectedParticipantId: "p-6",
			});
			await vi.waitFor(() => expect(mount.textContent).toContain(`${label} assignment cleared.`));
		}
	});

	it("shows a name left on a delegated part with a Clear button", async () => {
		const { mount } = await openWeek(week({ parts: [{ ...week().parts[1], delegated: true, assignments: [week().parts[1].assignments[0]] }] }));

		expect(readOnlyNames(mount)).toEqual(["Student for Bible Reading: Carl Publisher. This part is delegated — use Clear to remove this name."]);
		expect(mount.querySelector('[aria-label="Clear Student assignee for Bible Reading"]')).not.toBeNull();
	});

	it("names no classroom while there is only the main hall", async () => {
		const { mount } = await openWeek(week({ parts: [{ ...week().parts[1], assignments: [week().parts[1].assignments[0]] }] }));

		const clear = mount.querySelector(".clm-schedule-clear");
		expect(clear.getAttribute("aria-label")).toBe("Clear Student assignee for Bible Reading");
		clear.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog-confirm")).not.toBeNull());
		expect(document.querySelector(".clm-dialog-confirm").textContent).toContain("Clear Carl Publisher from Student for “Bible Reading”?");
	});
});
