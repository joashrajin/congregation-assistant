import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);

type Json = Record<string, unknown>;

const response = (data: unknown, status = 200): Response => ({
	ok: status < 400,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

const reminder = (key: string, title: string, changes: Json = {}): Json => ({
	key, title, state: "none", lines: [], note: "", routeKey: "", linkLabel: "", ...changes,
});

const checklist = (leaveDate: string, changes: Json = {}): Json => ({
	participantId: "person-1",
	leaveDate,
	leaveDateText: `day ${leaveDate}`,
	canDepart: true,
	blockers: [],
	reminders: { items: [reminder("devices", "Connected phones")], hidden: [] },
	s21: { canExport: true, serviceYears: [2025, 2026] },
	...changes,
});

const talkDuty = { kind: "public_talk", date: "2026-05-17", label: "Weekend chairman — 17 May 2026", linkLabel: "Open public talks", routeKey: "talks" };

const button = (name: string): HTMLButtonElement => {
	const found = [...document.querySelectorAll<HTMLButtonElement>(".clm-dialog button")].find((item) => item.textContent === name);
	if (!found) throw new Error(`No button ${name}`);
	return found;
};
const dialogText = (): string => document.querySelector(".clm-dialog")?.textContent || "";
const status = (): string => document.querySelector(".clm-move-out-status")?.textContent || "";
const chooseDay = (day: string): void => {
	const control = document.querySelector<HTMLInputElement>('.clm-dialog input[name="leaveDate"]')!;
	control.value = day;
	control.dispatchEvent(new Event("change", { bubbles: true }));
};

/** Open the window for David Morales; `readiness` answers each check, `save` the departure. */
async function openMoveOut(
	readiness: (leaveDate: string, turn: number) => Response | Promise<Response>,
	save: () => Response = () => response({ id: "person-1" }),
) {
	const saved: Json[] = [];
	const exported: Json[] = [];
	let turn = 0;
	document.body.innerHTML = '<div id="clm-overseer-app" data-module="participants"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "participants",
			locale: "en_US",
			siteDate: "2026-04-30",
			caps: { clm_access_console: true, clm_manage_group_members: true, clm_manage_field_service: true },
			navigation: { talks: { page: "clm-overseer-meetings", tab: "talks" }, territories: { page: "clm-overseer-territories", tab: "territories" } },
			user: { id: 7, displayName: "Test Secretary" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const url = new URL(String(request instanceof Request ? request.url : request));
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		if (path === "ui-preferences") return response({ siteDate: "2026-04-30" });
		if (path === "me" || path === "groups") return response({ groups: [{ id: 2, label: "Group 2", active: true }] });
		if (path === "participants") {
			return response({ participants: [{ id: "person-1", groupId: 2, firstName: "David", lastName: "Morales", gender: "M", isBaptized: true, pioneerStatus: "none", active: true, rating: 3, recommendationPercentage: 100 }] });
		}
		if (path === "participants/person-1/departure-readiness") return readiness(String(url.searchParams.get("leaveDate")), ++turn);
		if (path === "participants/person-1" && method === "PUT") {
			saved.push(JSON.parse(String(init?.body)) as Json);
			return save();
		}
		if (path === "exports/authorize") {
			exported.push(JSON.parse(String(init?.body)) as Json);
			return response({ actionUrl: `${window.location.origin}/wp-admin/admin-post.php`, fields: { action: "clm_export", include_prior_year: "1", _wpnonce: "nonce" } });
		}
		throw new Error(`Unexpected request: ${method} ${path}`);
	}));
	window.eval(adminScript);
	const open = await vi.waitFor(() => {
		const found = [...document.querySelectorAll<HTMLButtonElement>("button")].find((item) => item.textContent === "Mark departed");
		expect(found).toBeTruthy();
		return found!;
	});
	open.click();
	return { saved, exported, checks: () => turn };
}

describe("the checklist before a publisher is marked as departed", () => {
	afterEach(() => {
		vi.restoreAllMocks();
		vi.unstubAllGlobals();
		document.body.innerHTML = "";
	});

	it("lists the duties to reassign first and allows the departure once a day has none", async () => {
		const { saved } = await openMoveOut((day) => response(day === "2026-04-30"
			? checklist(day, { canDepart: false, blockers: [talkDuty, { ...talkDuty, label: "Group assistant — Group 2", routeKey: "groups", linkLabel: "Open groups" }] })
			: checklist(day)));
		await vi.waitFor(() => expect(status()).toBe("2 duties to reassign first"));
		expect(document.querySelector(".clm-dialog")?.getAttribute("aria-label")).toBe("Mark David Morales as departed");
		expect(dialogText()).toContain("Reassign these first");
		expect(dialogText()).toContain("Weekend chairman — 17 May 2026");
		expect(button("Mark departed").disabled).toBe(true);
		// The page opens beside the checklist; one the reader may not open has no link.
		const links = [...document.querySelectorAll<HTMLAnchorElement>(".clm-move-out-link")];
		expect(links.map((link) => [link.textContent, link.target])).toEqual([["Open public talks (opens in a new tab)", "_blank"]]);

		chooseDay("2026-04-20");
		await vi.waitFor(() => expect(status()).toBe("Nothing stops the departure"));
		expect(dialogText()).toContain("No duties were found after day 2026-04-20 in: group overseer and assistant, midweek meeting parts, the support roster, the service schedule, public talks (speaker, chairman, Watchtower reader and the prayers at a branch programme) and hosting visiting speakers.");
		expect(dialogText()).toContain("removed from current selection and connected participant devices will be revoked, while reports, assignments, and other history remain available");
		button("Mark departed").click();
		await vi.waitFor(() => expect(saved).toEqual([{ active: false, leaveDate: "2026-04-20" }]));
	});

	it("shows reminders without stopping, and says what failed and what was not looked at", async () => {
		await openMoveOut((day) => response(checklist(day, {
			reminders: {
				items: [
					reminder("watchtower_conductor", "Watchtower conductor", { state: "found", lines: ["Regular conductor"], note: "Choose another conductor.", routeKey: "settings", linkLabel: "Open Settings" }),
					reminder("territories", "Territory cards", { state: "found", lines: ["Territory 14"], note: "The territory servant is told automatically.", routeKey: "territories", linkLabel: "Open Territories" }),
					reminder("emergency", "Emergency family record", { state: "unknown", note: "This could not be checked." }),
					reminder("login", "WordPress login"),
					reminder("devices", "Connected phones"),
				],
				hidden: ["shepherding visits"],
			},
		})));
		await vi.waitFor(() => expect(button("Mark departed").disabled).toBe(false));
		const rows = [...document.querySelectorAll(".clm-move-out-list li")].map((row) => row.textContent);
		expect(rows).toEqual([
			"Watchtower conductorRegular conductorChoose another conductor.",
			"Territory cardsTerritory 14The territory servant is told automatically.Open Territories (opens in a new tab)",
			"Emergency family recordThis could not be checked.",
		]);
		expect(dialogText()).toContain("Nothing found: WordPress login, Connected phones.");
		expect(dialogText()).toContain("Not checked, because your account cannot see them: shepherding visits.");
	});

	it("keeps the departure off when the check fails and tries again", async () => {
		const { checks } = await openMoveOut((day, turn) => turn === 1
			? response({ code: "clm_internal_error", message: "Something went wrong." }, 500)
			: response(checklist(day)));
		await vi.waitFor(() => expect(status()).toContain("The duties could not be checked."));
		expect(dialogText()).not.toContain("Nothing");
		expect(button("Mark departed").disabled).toBe(true);
		button("Try again").click();
		await vi.waitFor(() => expect(button("Mark departed").disabled).toBe(false));
		expect(checks()).toBe(2);
		expect(button("Check again")).toBeTruthy();
	});

	it("does not take an incomplete answer for a clear one", async () => {
		await openMoveOut(() => response({ canDepart: true }));
		await vi.waitFor(() => expect(status()).toContain("The duties could not be checked."));
		expect(button("Mark departed").disabled).toBe(true);
	});

	it("ignores the late answer for a day that is no longer chosen", async () => {
		let answerFirst: (value: Response) => void = () => {};
		await openMoveOut((day, turn) => turn === 1
			? new Promise<Response>((done) => { answerFirst = done; })
			: response(checklist(day, { canDepart: false, blockers: [talkDuty] })));
		await vi.waitFor(() => expect(status()).toBe("Checking…"));
		chooseDay("2026-04-01");
		await vi.waitFor(() => expect(status()).toBe("1 duty to reassign first"));
		answerFirst(response(checklist("2026-04-30")));
		await new Promise((done) => setTimeout(done, 20));
		expect(status()).toBe("1 duty to reassign first");
		expect(button("Mark departed").disabled).toBe(true);
	});

	it("shows a duty that was given in the meantime when the departure is refused", async () => {
		await openMoveOut(
			(day, turn) => response(turn === 1 ? checklist(day) : checklist(day, { canDepart: false, blockers: [talkDuty] })),
			() => response({ code: "clm_participant_has_future_assignments", message: "Reassign every duty first." }, 409),
		);
		await vi.waitFor(() => expect(button("Mark departed").disabled).toBe(false));
		button("Mark departed").click();
		await vi.waitFor(() => expect(status()).toBe("1 duty to reassign first"));
		expect(dialogText()).toContain("Reassign every duty first.");
		expect(button("Mark departed").disabled).toBe(true);
	});

	it("downloads the S-21 of two service years, or of one for somebody who has just joined", async () => {
		const submit = vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {});
		const { exported } = await openMoveOut((day) => response(checklist(day, day === "2026-04-30" ? {} : { s21: { canExport: true, serviceYears: [2026] } })));
		await vi.waitFor(() => expect(dialogText()).toContain("Download 2-year S-21 PDF (2025 and 2026)"));
		button("Download 2-year S-21 PDF (2025 and 2026)").click();
		await vi.waitFor(() => expect(submit).toHaveBeenCalledTimes(1));
		expect(exported).toEqual([{ type: "publisher-record-pdf", serviceYear: 2026, participantId: "person-1", includePriorYear: true }]);
		chooseDay("2026-04-20");
		await vi.waitFor(() => expect(dialogText()).toContain("Download S-21 PDF (2026)"));
		expect(dialogText()).not.toContain("2-year");
	});

	it("has no S-21 button for an account without that right", async () => {
		await openMoveOut((day) => response(checklist(day, { s21: { canExport: false, serviceYears: [] } })));
		await vi.waitFor(() => expect(status()).toBe("Nothing stops the departure"));
		expect(dialogText()).not.toContain("S-21");
	});

	it("offers the two-year PDF only in this window, not on the rows of Congregation Records", () => {
		expect(adminScript.match(/2-year S-21/g)).toHaveLength(1);
	});
});
