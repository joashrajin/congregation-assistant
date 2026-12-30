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

const person = (id, firstName, lastName = "Publisher", gender = "F") => ({
	id,
	firstName,
	lastName,
	gender,
});

const assignment = (id, role, classroom, participant) => ({
	id,
	role,
	classroom,
	participantId: participant.id,
	participant,
});

const weekPayload = () => ({
	id: 7,
	weekDate: "JULY 13-19",
	meetingDate: "2026-07-16",
	classroomCount: 1,
	parts: [
		{
			id: 71,
			section: "treasures",
			partType: "bibleReading",
			partNumber: 3,
			title: "Bible Reading",
			requiresAssistant: false,
			assignments: [],
		},
		{
			id: 72,
			section: "ministry",
			partType: "conversation",
			partNumber: 4,
			title: "Starting a Conversation",
			requiresAssistant: true,
			assignments: [
				assignment("a-student", "student", "main", person("p-sarah", "Sarah", "Student", "F")),
			],
		},
	],
});

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete window.CLM_OVERSEER;
});

async function openWeek(eligibleByRoute) {
	document.body.innerHTML = '<div id="clm-overseer-app"></div>';
	window.CLM_OVERSEER = {
		module: "schedule",
		restRoot: "https://example.test/wp-json/clm/v1/",
		nonce: "test-nonce",
		locale: "en_ZA",
		siteDate: "2026-07-13",
		caps: { clm_manage_schedule: true, clm_manage_groups: true },
	};
	const routes = {
		"ui-preferences": { siteDate: "2026-07-13", scheduleArchivedMonths: [] },
		groups: { groups: [] },
		events: { events: [] },
		"schedule/months": { months: [] },
		weeks: { weeks: [{ id: 7, weekDate: "2026-07-13", meetingDate: "2026-07-16", parts: [] }] },
		"schedule/revisions": { assignmentCount: 0, stateToken: "t", revisions: [] },
		"weeks/7": weekPayload(),
		"weeks/7/revisions": { assignmentCount: 1, stateToken: "t", revisions: [] },
		...eligibleByRoute,
	};
	vi.stubGlobal("fetch", vi.fn(async (rawUrl) => {
		const url = new URL(String(rawUrl));
		const route = url.pathname.replace(/^.*\/wp-json\/clm\/v1\//, "");
		const withQuery = `${route}${url.search}`;
		return jsonResponse(routes[withQuery] ?? routes[route] ?? {});
	}));
	window.eval(adminScript);
	const mount = document.querySelector("#clm-overseer-app");
	await vi.waitFor(() => expect(mount.textContent).toContain("Assign people"));
	[...mount.querySelectorAll("button")].find((btn) => btn.textContent === "Assign people").click();
	await vi.waitFor(() => expect(mount.querySelector(".clm-schedule-summary")).not.toBeNull());
	return mount;
}

describe("What the list of people says about earlier turns", () => {
	it("renders when someone last had this part, and how often with the partner who is on it", async () => {
		const mount = await openWeek({
			"parts/72/eligible?role=assistant": {
				candidates: [
					{
						id: "p-rachel",
						firstName: "Rachel",
						lastName: "Fresh",
						appointment: null,
						sameWeekConflict: false,
						sameWeekConflictToken: null,
						workedPreviousWeek: false,
						recommendationPercentage: 100,
						lastAssignedDate: "2026-06-25 12:00:00",
						lastAssignedForPartType: "2026-05-14",
						lastPairedWithCounterpartDate: null,
						counterpartPairCount: 0,
						assignmentContext: { currentWeek: [], previousWeek: [], nextWeek: [] },
					},
					{
						id: "p-hannah",
						firstName: "Hannah",
						lastName: "Paired",
						appointment: null,
						sameWeekConflict: false,
						sameWeekConflictToken: null,
						workedPreviousWeek: false,
						recommendationPercentage: 100,
						lastAssignedDate: "2026-05-01 12:00:00",
						lastAssignedForPartType: "2026-06-18",
						lastPairedWithCounterpartDate: "2026-06-18",
						counterpartPairCount: 2,
						assignmentContext: { currentWeek: [], previousWeek: [], nextWeek: [] },
					},
				],
			},
		});

		const assistantSlot = [...mount.querySelectorAll("button.clm-assignment-slot")]
			.find((btn) => {
				const label = btn.getAttribute("aria-label") || "";
				return label.includes("Assistant") && label.includes("Starting a Conversation");
			});
		expect(assistantSlot).toBeTruthy();
		assistantSlot.click();

		await vi.waitFor(() => expect(mount.querySelectorAll(".clm-schedule-candidate-button")).toHaveLength(2));
		const buttons = [...mount.querySelectorAll(".clm-schedule-candidate-button")];

		const badges = (button) => [...button.querySelectorAll(".clm-schedule-candidate-context-item")].map((item) => item.textContent);
		expect(badges(buttons[0])).toEqual(["Last on this part · 14 May 2026"]);
		expect(badges(buttons[1])).toEqual(["Last on this part · 18 Jun 2026", "With Sarah Student · 2 times, last 18 Jun 2026"]);
		expect(buttons[1].getAttribute("title")).toContain("With Sarah Student: 2 times, last 18 Jun 2026");
		expect(buttons[1].getAttribute("aria-label")).toContain("With Sarah Student · 2 times, last 18 Jun 2026");
		expect(mount.querySelector(".clm-schedule-candidates").textContent).toContain("“Last on this part” and for the same partner go back six months");

		assertButtonsLabelInName(mount, "candidate drawer with recency and pairing badges");
	});

	it("says nothing of a partner on a part for one", async () => {
		const mount = await openWeek({
			"parts/71/eligible?role=student": {
				candidates: [
					{
						id: "p-daniel",
						firstName: "Daniel",
						lastName: "Reader",
						appointment: null,
						sameWeekConflict: false,
						sameWeekConflictToken: null,
						workedPreviousWeek: false,
						recommendationPercentage: 100,
						lastAssignedDate: "2026-06-18 12:00:00",
						lastAssignedForPartType: "2026-06-18",
						lastPairedWithCounterpartDate: null,
						counterpartPairCount: null,
						assignmentContext: { currentWeek: [], previousWeek: [], nextWeek: [] },
					},
				],
			},
		});

		const readingSlot = [...mount.querySelectorAll("button.clm-assignment-slot")]
			.find((btn) => {
				const label = btn.getAttribute("aria-label") || "";
				return label.includes("Student") && label.includes("Bible Reading");
			});
		expect(readingSlot).toBeTruthy();
		readingSlot.click();

		await vi.waitFor(() => expect(mount.querySelectorAll(".clm-schedule-candidate-button")).toHaveLength(1));
		const btn = mount.querySelector(".clm-schedule-candidate-button");
		expect(btn.querySelector(".clm-schedule-candidate-context-item.is-part-recency")).not.toBeNull();
		expect(btn.querySelector(".clm-schedule-candidate-context-item.is-paired-counterpart")).toBeNull();
		const drawer = mount.querySelector(".clm-schedule-candidates").textContent;
		expect(drawer).toContain("The dates for “Last on this part” go back six months.");
		expect(drawer).not.toContain("same partner");
		assertButtonsLabelInName(mount, "candidate drawer for Bible Reading");
	});
});
