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

// The congregation's date, a Thursday: this week's midweek meeting is today.
const SITE_DATE = "2026-11-19";

// Leave dates are the inclusive last day. Lou's is today; Wes's is a Sunday meeting.
const directory = [
	{ id: "sam", groupId: 1, firstName: "Sam", lastName: "Staying", gender: "M", active: true, leaveDate: null },
	{ id: "dan", groupId: 1, firstName: "Dan", lastName: "Departed", gender: "M", active: true, leaveDate: "2026-11-10" },
	{ id: "lou", groupId: 1, firstName: "Lou", lastName: "Leaving", gender: "M", active: true, leaveDate: SITE_DATE },
	{ id: "wes", groupId: 1, firstName: "Wes", lastName: "Weekend", gender: "M", active: true, leaveDate: "2026-11-15" },
	{ id: "ann", groupId: 1, firstName: "Ann", lastName: "Sister", gender: "F", active: true, leaveDate: null },
];

const kept = (participantId: string, firstName: string, lastName: string, roleLabel: string) => ({
	participantId,
	participant: { id: participantId, firstName, lastName },
	roleLabel,
	roleEnabled: true,
});

const week = (weekDate: string, meetingDate: string | null, weekendDate: string | null, assignments: Record<string, unknown> = {}) => ({
	id: `w-${weekDate}`,
	weekDate,
	month: 11,
	year: 2026,
	nominalMeetingDate: meetingDate,
	meetingDate,
	weekendDate,
	cancelled: false,
	circuitVisit: false,
	rescheduled: false,
	circuitVisitLabels: [],
	cancellingEventLabels: [],
	assignments,
});

// Midweek meetings on Thursdays, weekend meetings on Sundays.
const weeks = [
	// Dan served before he left: his name is history, not a leftover.
	week("2026-10-26", "2026-10-29", "2026-11-01", { attendant1: kept("dan", "Dan", "Departed", "Attendant") }),
	week("2026-11-02", "2026-11-05", "2026-11-08"),
	// Someone no longer listed (for example no longer active) kept on a week that has passed.
	week("2026-11-09", "2026-11-12", "2026-11-15", { attendant1: kept("old", "Otto", "Older", "Attendant") }),
	// This week: the midweek meeting is today. Lou stays on the midweek-only role he serves at today.
	week("2026-11-16", "2026-11-19", "2026-11-22", {
		attendant1: kept("old", "Otto", "Older", "Attendant"),
		usher: kept("lou", "Lou", "Leaving", "Usher"),
	}),
	week("2026-11-23", "2026-11-26", "2026-11-29"),
	week("2026-11-30", "2026-12-03", "2026-12-06", { attendant1: kept("old", "Otto", "Older", "Attendant") }),
	// No meeting dates (dates to review): today decides.
	week("2026-12-07", null, null),
];

async function startSupportView(): Promise<HTMLElement> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="support"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "support",
			locale: "en_ZA",
			caps: { clm_manage_support_roster: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {
				supportRoles: {
					attendant1: { label: "Attendant", enabled: true, meetingScope: "both" },
					usher: { label: "Usher", enabled: true, meetingScope: "midweek" },
				},
			},
			congregationProfileReadable: true,
		},
	});
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		if (path === "ui-preferences") return response({ siteDate: SITE_DATE, supportArchivedMonths: [] });
		if (path === "support") return response({ weeks });
		if (path === "participants/directory") return response({ participants: directory });
		if (path === "groups") return response({ groups: [{ id: 1, label: "North", active: true }] });
		if (path === "support/revisions") {
			return response({ assignmentCount: 5, autoFillCount: 0, stateToken: "state-token", revisions: [] });
		}
		throw new Error(`Unexpected request: ${rawUrl}`);
	}));
	window.eval(adminScript);
	const mount = document.querySelector("#clm-overseer-app") as HTMLElement;
	await vi.waitFor(() => expect(picker(mount, "Attendant", "2026-11-02")).not.toBeNull());
	return mount;
}

function picker(mount: HTMLElement, role: string, weekDate: string): HTMLSelectElement | null {
	return mount.querySelector<HTMLSelectElement>(`select[aria-label="${role} assignment for ${weekDate}"]`);
}

function offered(mount: HTMLElement, role: string, weekDate: string): string[] {
	const select = picker(mount, role, weekDate) as HTMLSelectElement;
	return [...select.options].filter((option) => !option.disabled).map((option) => option.value);
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("support roster and people who have left", () => {
	it("offers a role serving at both meetings only to brothers still here on both dates", async () => {
		const mount = await startSupportView();

		// Every last day is on or after both meetings.
		expect(offered(mount, "Attendant", "2026-11-02")).toEqual(["", "sam", "dan", "lou", "wes"]);
		// Thursday is after Dan's last day; Sunday is Wes's last day, so Wes still serves.
		expect(offered(mount, "Attendant", "2026-11-09")).toEqual(["", "sam", "lou", "wes"]);
		// Thursday is Lou's last day, but Sunday is after it.
		expect(offered(mount, "Attendant", "2026-11-16")).toEqual(["", "sam"]);
		expect(offered(mount, "Attendant", "2026-11-23")).toEqual(["", "sam"]);
		// A week without dates goes by today: Lou is still here, Dan and Wes are not.
		expect(offered(mount, "Attendant", "2026-12-07")).toEqual(["", "sam", "lou"]);
	});

	it("checks a role set to one meeting against that meeting only", async () => {
		const mount = await startSupportView();

		expect(offered(mount, "Usher", "2026-11-09")).toEqual(["", "sam", "lou", "wes"]);
		// Today's Thursday meeting is Lou's last day, so he is still offered and stays as he is.
		expect(offered(mount, "Usher", "2026-11-16")).toEqual(["", "sam", "lou"]);
		const usher = picker(mount, "Usher", "2026-11-16") as HTMLSelectElement;
		expect(usher.value).toBe("lou");
		expect(usher.selectedOptions[0].disabled).toBe(false);
		expect(usher.selectedOptions[0].textContent).toBe("Lou Leaving");
		expect(offered(mount, "Usher", "2026-11-23")).toEqual(["", "sam"]);
	});

	it("keeps a week someone served before leaving as an ordinary choice", async () => {
		const mount = await startSupportView();

		const served = picker(mount, "Attendant", "2026-10-26") as HTMLSelectElement;
		expect(served.value).toBe("dan");
		expect(served.selectedOptions[0].disabled).toBe(false);
		expect(served.selectedOptions[0].textContent).toBe("Dan Departed");
		expect(served.textContent).not.toContain("retained");
	});

	it("labels a kept name as history only once the role's meetings have all happened", async () => {
		const mount = await startSupportView();

		const label = (weekDate: string) => {
			const select = picker(mount, "Attendant", weekDate) as HTMLSelectElement;
			expect(select.value).toBe("old");
			expect(select.selectedOptions[0].disabled).toBe(true);
			return select.selectedOptions[0].textContent;
		};
		expect(label("2026-11-09")).toBe("Otto Older — retained");
		// This week meets today and on Sunday, so it has not all happened yet.
		expect(label("2026-11-16")).toBe("Otto Older — retained; clear to remove");
		expect(label("2026-11-30")).toBe("Otto Older — retained; clear to remove");
	});
});
