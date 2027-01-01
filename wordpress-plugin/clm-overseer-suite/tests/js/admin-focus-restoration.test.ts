import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);
const shepherdingFixture = JSON.parse(
	readFileSync(
		resolve(process.cwd(), "contracts/fixtures/mobile-shepherding-v1.json"),
		"utf8",
	),
) as {
	bundle: {
		today: string;
		from: string;
		to: string;
		calls: Array<Record<string, unknown>>;
		households: Array<Record<string, unknown>>;
		visitors: Array<Record<string, unknown>>;
	};
};

const response = (data: unknown, status = 200): Response => ({
	ok: status >= 200 && status < 300,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

async function waitForElement<T extends Element>(selector: string, root: ParentNode = document): Promise<T> {
	await vi.waitFor(() => expect(root.querySelector(selector)).not.toBeNull());
	return root.querySelector(selector) as T;
}

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")].find((control) => (
		(control.getAttribute("aria-label") || control.textContent?.trim()) === name
		|| control.textContent?.trim() === name
	));
	if (!match) {
		const available = [...root.querySelectorAll("button")]
			.map((control) => control.getAttribute("aria-label") || control.textContent?.trim())
			.join(" | ");
		throw new Error(`Button not found: "${name}". Available: ${available}`);
	}
	return match as HTMLButtonElement;
}

function startShepherdingView(options: {
	calls?: Array<Record<string, unknown>>;
	reloadGate?: () => Promise<void> | undefined;
	onWrite?: (path: string, method: string, body: unknown) => Response | Promise<Response>;
} = {}): { mount: HTMLElement; getCalls: () => Array<Record<string, unknown>> } {
	document.body.innerHTML = '<div class="wrap"><h1>Shepherding</h1><p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="shepherding"></div></div>';
	const bundle = structuredClone(shepherdingFixture.bundle);
	if (options.calls) bundle.calls = structuredClone(options.calls);
	let loadCount = 0;

	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "shepherding",
			locale: "en_ZA",
			siteDate: bundle.today,
			caps: { clm_manage_shepherding: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		const body = typeof init?.body === "string" && init.body !== "" ? JSON.parse(init.body) : null;

		if (path === "shepherding-calls" && method === "GET") {
			loadCount += 1;
			if (loadCount > 1 && options.reloadGate) {
				const gate = options.reloadGate();
				if (gate) await gate;
			}
			return response(bundle);
		}
		if (options.onWrite && method !== "GET") {
			return options.onWrite(path, method, body);
		}
		if ((path === "shepherding-calls" || path.startsWith("shepherding-calls/")) && (method === "PUT" || method === "PATCH")) {
			const id = (body as Record<string, unknown> | null)?.id || path.split("/")[1];
			const row = bundle.calls.find((call) => call.id === id);
			if (row && body && typeof body === "object") {
				Object.assign(row, body);
			}
			return response({ call: row || { id } });
		}
		if (
			(path.startsWith("shepherding-calls/") && method === "DELETE")
			|| (/^shepherding-calls\/[^/]+\/delete$/.test(path) && method === "POST")
		) {
			const id = path.split("/")[1];
			bundle.calls = bundle.calls.filter((call) => call.id !== id);
			return response({ deleted: true });
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));

	window.eval(adminScript);
	return {
		mount: document.querySelector("#clm-overseer-app") as HTMLElement,
		getCalls: () => bundle.calls,
	};
}

function startDashboardWithPublisherNotices(initialNotices: Array<Record<string, unknown>>): HTMLElement {
	document.body.innerHTML = '<div class="wrap"><h1>Overseer Dashboard</h1><p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="dashboard"></div></div>';
	let notices = structuredClone(initialNotices);

	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "dashboard",
			locale: "en_ZA",
			canSeePublisherNotices: true,
			caps: { clm_manage_meeting_program: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { midweekMeetingDay: "thursday", weekendMeetingDay: "sunday" },
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();

		if (path === "me" && method === "GET") {
			return response({ groups: [{ id: 1, label: "North" }], stats: {} });
		}
		if (path === "assignment-notices" && method === "GET") {
			return response({ notices });
		}
		if (/^assignment-notices\/.+\/handled$/.test(path) && method === "POST") {
			const id = decodeURIComponent(path.split("/")[1]);
			notices = notices.filter((item) => String(item.id) !== id);
			return response({ notices });
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));

	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

function startSupportMonthView(): HTMLElement {
	document.body.innerHTML = '<div class="wrap"><h1>Support Roster</h1><p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="support"></div></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "support",
			locale: "en_ZA",
			caps: { clm_manage_support_roster: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { supportRoles: {} },
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		if (path === "ui-preferences") return response({ siteDate: "2026-08-03", supportArchivedMonths: [] });
		if (path === "support") return response({ weeks: [] });
		if (path === "participants/directory") return response({ participants: [] });
		if (path === "groups") return response({ groups: [{ id: 1, label: "North", active: true }] });
		if (path === "support/revisions") {
			return response({ assignmentCount: 0, autoFillCount: 0, stateToken: "state-token", revisions: [] });
		}
		throw new Error(`Unexpected request: ${rawUrl}`);
	}));

	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

type Person = {
	id: string;
	firstName: string;
	lastName: string;
	groupId: number;
	active: boolean;
	isBaptized: boolean;
	rating: number;
	recommendationPercentage: number;
};

function person(id: string, firstName: string, lastName: string, groupId = 1): Person {
	return { id, firstName, lastName, groupId, active: true, isBaptized: true, rating: 3, recommendationPercentage: 100 };
}

const byName = (left: Person, right: Person): number => (
	`${left.lastName} ${left.firstName} ${left.id}`.localeCompare(`${right.lastName} ${right.firstName} ${right.id}`)
);

/** The Participants page: every row's buttons are called only Edit, Deactivate, Mark departed and Delete. */
async function startParticipantsView(people: Person[]): Promise<HTMLElement> {
	document.body.innerHTML = '<div class="wrap"><h1>Participants</h1><p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="participants"></div></div>';
	let participants = structuredClone(people);
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "participants",
			locale: "en_ZA",
			siteDate: "2027-01-10",
			caps: { clm_manage_group_members: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		if (path === "me" && method === "GET") {
			return response({ groups: [{ id: 1, label: "North", active: true }, { id: 2, label: "South", active: true }] });
		}
		if (path === "participants" && method === "GET") return response({ participants: [...participants].sort(byName) });
		const readinessId = /^participants\/([^/]+)\/departure-readiness$/.exec(path)?.[1];
		if (readinessId && method === "GET") {
			return response({
				participantId: readinessId,
				leaveDate: new URL(rawUrl).searchParams.get("leaveDate"),
				leaveDateText: "the last day",
				canDepart: true,
				blockers: [],
				reminders: { items: [], hidden: [] },
				s21: { canExport: false, serviceYears: [] },
			});
		}
		const id = /^participants\/([^/]+)$/.exec(path)?.[1];
		if (id && method === "PUT") {
			const changes = JSON.parse(String(init?.body || "{}")) as Partial<Person>;
			participants = participants.map((item) => (item.id === id ? { ...item, ...changes } : item));
		}
		if (id && method === "DELETE") {
			participants = participants.filter((item) => item.id !== id);
			return response({ deleted: true });
		}
		if (id) return response(participants.find((item) => item.id === id));
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));

	window.eval(adminScript);
	const mount = document.querySelector("#clm-overseer-app") as HTMLElement;
	await vi.waitFor(() => expect(mount.querySelectorAll(".clm-participant-table tbody tr")).toHaveLength(people.length));
	return mount;
}

/** Outlines and speakers: three tables on one page, and every row has one button called only Edit. */
async function startTalkProgrammeView(visitingSpeakers: Array<Record<string, unknown>>): Promise<HTMLElement> {
	document.body.innerHTML = '<div class="wrap"><h1>Public Talks</h1><p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="talks"></div></div>';
	let visiting = structuredClone(visitingSpeakers);
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "talks",
			locale: "en_ZA",
			caps: { clm_manage_public_talks: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		if (path === "talks" && method === "GET") return response({ talks: [] });
		if (path === "public-talk-programme" && method === "GET") {
			return response({
				outlines: [1, 2, 3, 4].map((number) => ({ id: `outline-${number}`, number, title: `Outline ${number}`, active: true })),
				speakers: ["Alan", "Bruce", "Carl"].map((name) => ({ id: `speaker-${name}`, name, approved: true, active: true, outlineIds: [] })),
				visitingSpeakers: [...visiting].sort((left, right) => String(left.name).localeCompare(String(right.name))),
				suggestions: [],
			});
		}
		const id = /^public-talk-visiting-speakers\/([^/]+)$/.exec(path)?.[1];
		if (id && method === "PATCH") {
			const changes = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			visiting = visiting.map((item) => (item.id === id ? { ...item, ...changes } : item));
			return response(visiting.find((item) => item.id === id));
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));

	window.eval(adminScript);
	const mount = document.querySelector("#clm-overseer-app") as HTMLElement;
	(await vi.waitFor(() => buttonNamed("Outlines & speakers", mount))).click();
	await vi.waitFor(() => expect(mount.querySelectorAll("table")).toHaveLength(3));
	return mount;
}

function rowOf(text: string, root: ParentNode): HTMLTableRowElement {
	const match = [...root.querySelectorAll<HTMLTableRowElement>("tbody tr")].find((row) => row.textContent?.includes(text));
	if (!match) throw new Error(`Row not found: ${text}`);
	return match;
}

/** Presses a button the way a keyboard user does: it has the focus first. */
function press(control: HTMLElement): void {
	control.focus();
	expect(document.activeElement).toBe(control);
	control.click();
}

async function saveDialog(title: string, submitLabel: string, values: Record<string, string>): Promise<void> {
	const dialog = await waitForElement<HTMLElement>(`.clm-dialog[aria-label="${title}"]`);
	for (const [name, value] of Object.entries(values)) {
		const control = dialog.querySelector<HTMLInputElement | HTMLSelectElement>(`[name="${name}"]`)!;
		control.value = value;
		control.dispatchEvent(new Event("input", { bubbles: true }));
	}
	await vi.waitFor(() => expect(buttonNamed(submitLabel, dialog).disabled).toBe(false));
	buttonNamed(submitLabel, dialog).click();
	await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
}

async function confirmDialog(label: string): Promise<void> {
	buttonNamed(label, await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm")).click();
	await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
}

/** What has the focus: the name in its row (after the checkbox to select it) and the words on the button. */
function focusedAction(): string {
	const active = document.activeElement as HTMLElement;
	const name = active.closest("tr")?.querySelector("td:not(:has(input))")?.textContent;
	return `${name ?? "not in a row"} > ${active.textContent}`;
}

afterEach(() => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("Admin Console shared focus-restoration coordinator", () => {
	it("restores focus to the matching row control after a modal dialog save redraws the screen", async () => {
		const { mount } = startShepherdingView();
		await vi.waitFor(() => expect(mount.textContent).toContain("Add shepherding call"));

		const editButton = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.getAttribute("aria-label")?.startsWith("Edit the call to Dora Publisher") && !control.getAttribute("aria-label")?.includes("Date TBD"))!;
		expect(editButton).toBeDefined();
		const expectedLabel = editButton.getAttribute("aria-label")!;
		editButton.focus();
		editButton.click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit shepherding call"]');
		const notes = dialog.querySelector<HTMLTextAreaElement>('textarea[name="notes"]')!;
		notes.value = "Updated visit notes";
		notes.dispatchEvent(new Event("input", { bubbles: true }));
		buttonNamed("Save", dialog).click();

		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
		await vi.waitFor(() => expect(mount.querySelector(".clm-loading")).toBeNull());
		await vi.waitFor(() => {
			expect(document.activeElement).not.toBe(document.body);
			expect(mount.contains(document.activeElement)).toBe(true);
			expect((document.activeElement as HTMLElement).getAttribute("aria-label")).toBe(expectedLabel);
		});
		// Ensure the restored element is the new button instance after redraw.
		expect(document.activeElement).not.toBe(editButton);
	});

	it("restores focus to the next or previous remaining row control after pageButtons().write() deletes a row", async () => {
		const baseCalls = structuredClone(shepherdingFixture.bundle.calls);
		const planned = structuredClone(baseCalls.find((call) => call.status === "planned" && call.visitDate)!);
		const call1 = {
			...structuredClone(planned),
			id: "call-row-1",
			visitDate: "2027-01-14",
			householdName: "Alpha Family",
			households: [{ participantId: "h-1", name: "Alpha Family" }],
		};
		const call2 = {
			...structuredClone(planned),
			id: "call-row-2",
			visitDate: "2027-01-15",
			householdName: "Beta Family",
			households: [{ participantId: "h-2", name: "Beta Family" }],
		};
		const call3 = {
			...structuredClone(planned),
			id: "call-row-3",
			visitDate: "2027-01-16",
			householdName: "Gamma Family",
			households: [{ participantId: "h-3", name: "Gamma Family" }],
		};

		const { mount } = startShepherdingView({ calls: [call1, call2, call3] });
		await vi.waitFor(() => expect(mount.textContent).toContain("Beta Family"));

		// Delete row 1 (Beta Family) via pageButtons().write() with confirmation dialog.
		const deleteBeta = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.getAttribute("aria-label")?.includes("Delete") && control.getAttribute("aria-label")?.includes("Beta Family"))!;
		expect(deleteBeta).toBeDefined();
		deleteBeta.focus();
		deleteBeta.click();

		const confirm = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Delete", confirm).click();

		await vi.waitFor(() => expect(mount.textContent).not.toContain("Beta Family"));
		await vi.waitFor(() => expect(mount.querySelector(".clm-loading")).toBeNull());
		await vi.waitFor(() => {
			expect(document.activeElement).not.toBe(document.body);
			expect(mount.contains(document.activeElement)).toBe(true);
			const activeLabel = (document.activeElement as HTMLElement).getAttribute("aria-label") || "";
			expect(activeLabel).toContain("Delete");
			expect(activeLabel).toContain("Gamma Family");
		});

		// Delete row 1 again (Gamma Family, now the last row) -> focus moves to previous row (Alpha Family).
		(document.activeElement as HTMLButtonElement).click();
		const confirmGamma = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Delete", confirmGamma).click();

		await vi.waitFor(() => expect(mount.textContent).not.toContain("Gamma Family"));
		await vi.waitFor(() => expect(mount.querySelector(".clm-loading")).toBeNull());
		await vi.waitFor(() => {
			const activeLabel = (document.activeElement as HTMLElement).getAttribute("aria-label") || "";
			expect(activeLabel).toContain("Delete");
			expect(activeLabel).toContain("Alpha Family");
		});

		// Delete the final remaining row (Alpha Family) -> focus moves to a deterministic view control inside #clm-overseer-app, never document.body.
		(document.activeElement as HTMLButtonElement).click();
		const confirmAlpha = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Delete", confirmAlpha).click();

		await vi.waitFor(() => expect(mount.textContent).not.toContain("Alpha Family"));
		await vi.waitFor(() => expect(mount.querySelector(".clm-loading")).toBeNull());
		await vi.waitFor(() => {
			expect(document.activeElement).not.toBe(document.body);
			expect(mount.contains(document.activeElement)).toBe(true);
			expect(document.activeElement?.tagName).toBe("BUTTON");
		});
	});

	it("moves focus to the next remaining .notice-dismiss button and then to the first focusable control in #clm-overseer-app", async () => {
		const { mount } = startShepherdingView({
			onWrite: (path, method) => {
				if (method === "PUT" || method === "PATCH") {
					return response({ code: "clm_server_error", message: "First failure.", data: { status: 500 } }, 500);
				}
				return response({ deleted: true });
			},
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Add shepherding call"));

		// Trigger an error notice via Mark done (pageButtons().write() error).
		const markDone = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.getAttribute("aria-label")?.startsWith("Mark done:"))!;
		markDone.focus();
		markDone.click();
		const errorBanner = await waitForElement<HTMLElement>('[data-clm-notice-type="error"]', mount);
		expect(document.activeElement).toBe(errorBanner);

		// Now trigger a success notice (Delete call) so both success and error notices exist.
		const deleteButton = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.getAttribute("aria-label")?.startsWith("Delete"))!;
		deleteButton.focus();
		deleteButton.click();
		const confirm = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Delete", confirm).click();

		const successBanner = await waitForElement<HTMLElement>('[data-clm-notice-type="success"]', mount);
		await vi.waitFor(() => expect(mount.querySelector(".clm-loading")).toBeNull());

		// Add a second dismissible error notice alongside the success banner so two notices are stacked.
		const errorDismiss = document.createElement("button");
		errorDismiss.type = "button";
		errorDismiss.className = "notice-dismiss";
		errorDismiss.setAttribute("aria-label", "Dismiss this notice");
		const secondBanner = document.createElement("div");
		secondBanner.className = "notice notice-error is-dismissible inline";
		secondBanner.setAttribute("data-clm-notice", "true");
		secondBanner.setAttribute("data-clm-notice-type", "error");
		secondBanner.append(errorDismiss);
		successBanner.after(secondBanner);

		// Dismiss the first notice -> focus moves to the remaining notice's .notice-dismiss button.
		const firstDismiss = successBanner.querySelector<HTMLButtonElement>("button.notice-dismiss")!;
		firstDismiss.focus();
		firstDismiss.click();
		expect(mount.contains(successBanner)).toBe(false);
		expect(document.activeElement).toBe(errorDismiss);

		// Now dismiss a real notice when it is the only notice left -> focus moves to first focusable control in #clm-overseer-app.
		secondBanner.remove();
		const markDone2 = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.getAttribute("aria-label")?.startsWith("Mark done:"))!;
		markDone2.focus();
		markDone2.click();
		const soloError = await waitForElement<HTMLElement>('[data-clm-notice-type="error"]', mount);
		const soloDismiss = soloError.querySelector<HTMLButtonElement>("button.notice-dismiss")!;
		soloDismiss.focus();
		soloDismiss.click();

		expect(mount.contains(soloError)).toBe(false);
		expect(document.activeElement).not.toBe(document.body);
		expect(mount.contains(document.activeElement)).toBe(true);
		expect(document.activeElement?.tagName).toBe("BUTTON");
	});

	it("moves focus to same/previous Mark handled button in renderPublisherNotices() and to h2 when empty", async () => {
		const mount = startDashboardWithPublisherNotices([
			{ id: "n-1", kind: "midweek", part: "Bible Reading", participantName: "Alice", date: "2027-01-14", reason: "Away" },
			{ id: "n-2", kind: "midweek", part: "Initial Call", participantName: "Bob", date: "2027-01-14", reason: "Ill" },
			{ id: "n-3", kind: "midweek", part: "Return Visit", participantName: "Carol", date: "2027-01-14", reason: "Work" },
		]);

		const panel = await waitForElement<HTMLElement>(".clm-publisher-notices", mount);
		await vi.waitFor(() => expect(panel.querySelectorAll("tbody tr")).toHaveLength(3));
		const announcer = document.querySelector<HTMLElement>("#clm-overseer-announcer")!;

		// Activate row 1 (Bob) -> focus moves to row 1 (Carol, same index).
		const bobButton = panel.querySelectorAll<HTMLButtonElement>("tbody button")[1];
		bobButton.focus();
		bobButton.click();
		await vi.waitFor(() => expect(panel.querySelectorAll("tbody tr")).toHaveLength(2));
		expect(document.activeElement).not.toBe(document.body);
		expect((document.activeElement as HTMLElement).getAttribute("aria-label")).toContain("Carol");
		await vi.waitFor(() => expect(announcer.textContent).toBe("Notice marked handled."));

		// Activate row 1 (Carol, now last row) -> focus moves to row 0 (Alice, previous index).
		const carolButton = document.activeElement as HTMLButtonElement;
		carolButton.click();
		await vi.waitFor(() => expect(panel.querySelectorAll("tbody tr")).toHaveLength(1));
		expect((document.activeElement as HTMLElement).getAttribute("aria-label")).toContain("Alice");

		// Activate row 0 (Alice, final notice) -> focus moves to the "Notices from publishers" h2 with tabindex="-1".
		const aliceButton = document.activeElement as HTMLButtonElement;
		aliceButton.click();
		await vi.waitFor(() => expect(panel.querySelectorAll("tbody tr")).toHaveLength(0));
		const heading = panel.querySelector("h2")!;
		expect(heading.textContent).toBe("Notices from publishers");
		expect(heading.getAttribute("tabindex")).toBe("-1");
		expect(document.activeElement).toBe(heading);
	});

	it("preserves exact data-clm-refocus month navigation focus on Previous and Next month buttons", async () => {
		const mount = startSupportMonthView();
		const nextMonth = await waitForElement<HTMLButtonElement>('button[data-clm-refocus="next-month"]', mount);
		nextMonth.focus();
		nextMonth.click();

		await vi.waitFor(() => {
			const updatedNext = mount.querySelector<HTMLButtonElement>('button[data-clm-refocus="next-month"]');
			expect(updatedNext).not.toBeNull();
			expect(updatedNext).not.toBe(nextMonth);
			expect(document.activeElement).toBe(updatedNext);
		});

		const prevMonth = mount.querySelector<HTMLButtonElement>('button[data-clm-refocus="previous-month"]')!;
		prevMonth.focus();
		prevMonth.click();

		await vi.waitFor(() => {
			const updatedPrev = mount.querySelector<HTMLButtonElement>('button[data-clm-refocus="previous-month"]');
			expect(updatedPrev).not.toBeNull();
			expect(updatedPrev).not.toBe(prevMonth);
			expect(document.activeElement).toBe(updatedPrev);
		});
	});

	it("never overrides error alerts, stacked confirmation dialogs, or user-initiated focus movement", async () => {
		let releaseReload!: () => void;
		let holdNextReload = false;
		let returnStaleOnPatch = false;

		const { mount } = startShepherdingView({
			reloadGate: () => {
				if (!holdNextReload) return undefined;
				holdNextReload = false;
				return new Promise<void>((resolve) => {
					releaseReload = resolve;
				});
			},
			onWrite: (path, method) => {
				if (returnStaleOnPatch && (method === "PUT" || method === "PATCH")) {
					return response(
						{ code: "clm_stale_row", message: "Someone else changed this.", data: { status: 409 } },
						409,
					);
				}
				return response({ call: { id: path.split("/")[1] || "call-1" } });
			},
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Add shepherding call"));

		// 1. Stacked confirmation dialog (dirty discard) keeps focus in the underneath dialog when cancelled.
		const editButton = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.getAttribute("aria-label")?.startsWith("Edit the call to Dora Publisher") && !control.getAttribute("aria-label")?.includes("Date TBD"))!;
		editButton.focus();
		editButton.click();
		const editDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit shepherding call"]');
		const notes = editDialog.querySelector<HTMLTextAreaElement>('textarea[name="notes"]')!;
		notes.value = "Unsaved edit";
		notes.dispatchEvent(new Event("input", { bubbles: true }));
		buttonNamed("Cancel", editDialog).click();
		const discardDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Keep editing", discardDialog).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());
		expect(editDialog.contains(document.activeElement)).toBe(true);

		// 2. Stale-row 409 error alert from saveFromDialog() keeps focus on the error alert.
		returnStaleOnPatch = true;
		buttonNamed("Save", editDialog).click();
		const staleAlert = await waitForElement<HTMLElement>('[data-clm-notice-type="error"][role="alert"]', mount);
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
		expect(document.activeElement).toBe(staleAlert);
		returnStaleOnPatch = false;

		// 3. User-initiated focus movement outside #clm-overseer-app during an async redraw is never stolen.
		const externalLink = document.createElement("a");
		externalLink.href = "#wp-admin-menu";
		externalLink.textContent = "WP Admin Menu";
		document.body.prepend(externalLink);

		holdNextReload = true;
		const markDone = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.getAttribute("aria-label")?.startsWith("Mark done:"))!;
		markDone.focus();
		markDone.click();

		await waitForElement<HTMLElement>(".clm-loading", mount);
		externalLink.focus();
		expect(document.activeElement).toBe(externalLink);

		releaseReload();
		await vi.waitFor(() => expect(mount.querySelector(".clm-loading")).toBeNull());
		expect(document.activeElement).toBe(externalLink);
	});

	it("keeps showError() focus on the Try again button when redraw fails after a write", async () => {
		let failNextReload = false;
		const { mount } = startShepherdingView({
			reloadGate: () => {
				if (failNextReload) {
					failNextReload = false;
					return Promise.reject(new Error("Reload failed."));
				}
				return undefined;
			},
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Add shepherding call"));

		failNextReload = true;
		const markDone = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.getAttribute("aria-label")?.startsWith("Mark done:"))!;
		markDone.focus();
		markDone.click();

		const retryButton = await vi.waitFor(() => {
			const alert = mount.querySelector<HTMLElement>('[role="alert"]');
			expect(alert).not.toBeNull();
			const button = alert!.querySelector<HTMLButtonElement>("button");
			expect(button).not.toBeNull();
			return button!;
		});
		expect(retryButton.textContent).toBe("Try again");
		expect(document.activeElement).toBe(retryButton);
	});
});

describe("focus in lists whose buttons all have the same names", () => {
	const people = [
		person("p-1", "Ada", "Adams"),
		person("p-2", "Ben", "Baker"),
		person("p-3", "Cara", "Clark"),
		person("p-4", "Dan", "Davis"),
		person("p-5", "Eve", "Evans"),
	];

	it("goes back to the edited person's own Edit button, also when a new name moves the row", async () => {
		const mount = await startParticipantsView(people);
		press(buttonNamed("Edit", rowOf("Dan Davis", mount)));
		await saveDialog("Edit participant", "Update", { rating: "4" });
		await vi.waitFor(() => expect(focusedAction()).toBe("Dan Davis > Edit"));

		press(buttonNamed("Edit", rowOf("Dan Davis", mount)));
		await saveDialog("Edit participant", "Update", { lastName: "Aaron" });
		await vi.waitFor(() => expect(focusedAction()).toBe("Dan Aaron > Edit"));
		expect((document.activeElement as HTMLElement).closest("tr")).toBe(mount.querySelector("tbody tr"));
	});

	it("goes to the button that took the place of the one pressed, in the same row", async () => {
		const mount = await startParticipantsView(people);
		press(buttonNamed("Deactivate", rowOf("Dan Davis", mount)));
		await confirmDialog("Deactivate participant");
		await vi.waitFor(() => expect(focusedAction()).toBe("Dan Davis > Reactivate"));

		press(document.activeElement as HTMLElement);
		await confirmDialog("Reactivate participant");
		await vi.waitFor(() => expect(focusedAction()).toBe("Dan Davis > Deactivate"));

		press(buttonNamed("Mark departed", rowOf("Dan Davis", mount)));
		await saveDialog("Mark Dan Davis as departed", "Mark departed", {});
		// Who departed is not in the list any more: the next person takes the place.
		await vi.waitFor(() => expect(focusedAction()).toBe("Eve Evans > Mark departed"));
	});

	it("goes to the next row after a delete, to the previous row at the end, and stays on the page when the list is empty", async () => {
		const mount = await startParticipantsView(people);
		for (const [name, expected] of [
			["Cara Clark", "Dan Davis > Delete"],
			["Eve Evans", "Dan Davis > Delete"],
			["Dan Davis", "Ben Baker > Delete"],
			["Ada Adams", "Ben Baker > Delete"],
		]) {
			press(buttonNamed("Delete", rowOf(name, mount)));
			await confirmDialog("Delete participant");
			await vi.waitFor(() => expect(mount.textContent).not.toContain(name));
			await vi.waitFor(() => expect(focusedAction()).toBe(expected));
		}

		press(document.activeElement as HTMLElement);
		await confirmDialog("Delete participant");
		await vi.waitFor(() => expect(mount.querySelector("tbody tr")).toBeNull());
		await vi.waitFor(() => expect(mount.contains(document.activeElement)).toBe(true));
		expect(document.activeElement?.textContent).not.toBe("Delete");
	});

	it("tells two people with the same name apart, also when the redraw drops the group filter", async () => {
		const mount = await startParticipantsView([
			person("p-1", "John", "Smith", 1),
			person("p-2", "John", "Smith", 2),
			person("p-3", "Tom", "Thomas", 2),
		]);
		press(buttonNamed("Edit", mount.querySelectorAll("tbody tr")[1]));
		await saveDialog("Edit participant", "Update", { rating: "4" });
		await vi.waitFor(() => expect(focusedAction()).toBe("John Smith > Edit"));
		expect((document.activeElement as HTMLElement).closest("tr")).toBe(mount.querySelectorAll("tbody tr")[1]);

		// Only the two people of the group South are shown. The delete leaves two people in all, and
		// everyone is shown again: the other John Smith must not get the focus on his Delete button.
		const filter = mount.querySelector<HTMLSelectElement>('select[name="participantGroupFilter"]')!;
		filter.value = "2";
		filter.dispatchEvent(new Event("change", { bubbles: true }));
		expect(mount.querySelectorAll("tbody tr")).toHaveLength(2);
		press(buttonNamed("Delete", rowOf("John Smith", mount)));
		await confirmDialog("Delete participant");
		await vi.waitFor(() => expect(focusedAction()).toBe("Tom Thomas > Delete"));
		expect(rowOf("John Smith", mount).textContent).toContain("North");
	});

	it("stays in its own table when several tables on the page have the same button", async () => {
		const mount = await startTalkProgrammeView([
			{ id: "v-1", name: "Mark", congregation: "East", contact: "", active: true, outlineIds: [] },
			{ id: "v-2", name: "Noah", congregation: "East", contact: "", active: true, outlineIds: [] },
			{ id: "v-3", name: "Noah", congregation: "West", contact: "", active: true, outlineIds: [] },
			{ id: "v-4", name: "Paul", congregation: "West", contact: "", active: true, outlineIds: [] },
		]);
		const visitingRow = (index: number) => mount.querySelectorAll("table")[2].querySelectorAll("tbody tr")[index];
		const focusedRow = () => (document.activeElement as HTMLElement).closest("tr");

		press(buttonNamed("Edit", visitingRow(2)));
		await saveDialog("Edit visiting speaker", "Save", { congregation: "Harbour" });
		await vi.waitFor(() => expect(mount.textContent).toContain("Harbour"));
		await vi.waitFor(() => expect(focusedRow()).toBe(visitingRow(2)));

		// A new name moves the row to the end of its table.
		press(buttonNamed("Edit", visitingRow(2)));
		await saveDialog("Edit visiting speaker", "Save", { name: "Zack" });
		await vi.waitFor(() => expect(focusedAction()).toBe("Zack > Edit"));
		expect(focusedRow()).toBe(visitingRow(3));
	});
});

describe("the row a focus anchor belongs to", () => {
	type Anchor = Record<string, unknown> | null;
	const functions = `(() => {
		${adminScript.slice(adminScript.indexOf("\tconst tabbableSelector = ["), adminScript.indexOf("\tlet pendingLoad = null;"))}
		return { captureFocusAnchor, restoreFocusAnchor };
	})()`;

	function list(names: string[], actions = ["Edit", "Delete"], tag = "table"): string {
		const buttons = (name: string) => actions.map((action) => `<button data-of="${name}">${action}</button>`).join("");
		if (tag !== "table") return `<${tag}>${names.map((name) => `<li><strong>${name}</strong>${buttons(name)}</li>`).join("")}</${tag}>`;
		return `<table><thead><tr><th>Name</th><th>Actions</th></tr></thead><tbody>${names.map((name) => (
			`<tr><td>${name}</td><td>${buttons(name)}</td></tr>`
		)).join("")}</tbody></table>`;
	}

	/** Focuses one button, draws the page again and says which button the focus came to. */
	function redraw(before: string, pressed: [string, string], after: string): string {
		const { captureFocusAnchor, restoreFocusAnchor } = window.eval(functions) as {
			captureFocusAnchor: (container: Element, element: Element) => Anchor;
			restoreFocusAnchor: (container: Element, anchor: Anchor) => boolean;
		};
		document.body.innerHTML = `<div id="page">${before}</div>`;
		const page = document.querySelector("#page")!;
		const control = [...page.querySelectorAll<HTMLElement>("button")]
			.find((item) => item.dataset.of === pressed[0] && item.textContent === pressed[1])!;
		const anchor = captureFocusAnchor(page, control);
		page.innerHTML = after;
		restoreFocusAnchor(page, anchor);
		const active = document.activeElement as HTMLElement;
		return `${active.dataset.of ?? active.tagName}: ${active.textContent}`;
	}

	it("does not go to the same button in another list when its own list is empty now", () => {
		const page = (waiting: string[]) => `<button>Add</button><h2>Waiting</h2>${waiting.length ? list(waiting) : "<p>Nobody</p>"}<h2>Approved</h2>${list(["Cara"])}`;
		expect(redraw(page(["Ada"]), ["Ada", "Delete"], page([]))).toBe("BUTTON: Add");
		expect(redraw(page(["Ada", "Ben"]), ["Ben", "Delete"], page(["Ada"]))).toBe("Ada: Delete");
	});

	it("counts the rows of its own list when two lists look the same", () => {
		const page = (first: string[], second: string[]) => `<h2>Meetings</h2><h4>Group</h4>${list(first)}<h4>Cart</h4>${list(second)}`;
		expect(redraw(page(["Ada", "Ben"], ["Cara", "Dan"]), ["Ben", "Delete"], page(["Ada"], ["Cara", "Dan"]))).toBe("Ada: Delete");
		expect(redraw(page(["Ada", "Ben"], ["Cara", "Dan"]), ["Cara", "Delete"], page(["Ada", "Ben"], ["Dan"]))).toBe("Dan: Delete");
		expect(redraw(page(["Ada", "Ben"], ["Cara", "Dan"]), ["Dan", "Edit"], page(["Ada", "Ben"], ["Cara", "Dan"]))).toBe("Dan: Edit");
	});

	it("stays on the same place when rows with the same name cannot be told apart", () => {
		const page = (note: string) => `<h2>Speakers</h2><table><tbody>${["first", "second"].map((id) => (
			`<tr><td>John Smith</td><td>${note}</td><td><button data-of="${id}">Edit</button></td></tr>`
		)).join("")}</tbody></table>`;
		for (const id of ["first", "second"]) {
			expect(redraw(page("East"), [id, "Edit"], page("East"))).toBe(`${id}: Edit`);
			expect(redraw(page("East"), [id, "Edit"], page("West"))).toBe(`${id}: Edit`);
		}
	});

	it("follows a renamed row, not another row that looked the same", () => {
		const page = (rows: Array<[string, string]>) => `<h2>Speakers</h2><table><tbody>${rows.map(([id, name]) => (
			`<tr><td>${name}</td><td>East</td><td><button data-of="${id}">Edit</button></td></tr>`
		)).join("")}</tbody></table>`;
		const before = page([["mark", "Mark"], ["first", "Noah"], ["second", "Noah"], ["paul", "Paul"]]);
		// Zack goes to the end, and the other Noah takes the place the renamed row had.
		expect(redraw(before, ["first", "Edit"], page([["mark", "Mark"], ["second", "Noah"], ["paul", "Paul"], ["first", "Zack"]]))).toBe("first: Edit");
		expect(redraw(before, ["second", "Edit"], page([["second", "Aaron"], ["mark", "Mark"], ["first", "Noah"], ["paul", "Paul"]]))).toBe("second: Edit");
	});

	it("follows a row in an ordered or unordered list too", () => {
		for (const tag of ["ul", "ol"]) {
			const before = `<h2>Brothers</h2>${list(["Ada", "Ben", "Cara"], ["Edit", "Remove"], tag)}`;
			expect(redraw(before, ["Cara", "Edit"], `<h2>Brothers</h2>${list(["Aaron", "Ada", "Ben"], ["Edit", "Remove"], tag)}`)).toBe("Aaron: Edit");
			expect(redraw(before, ["Ben", "Remove"], `<h2>Brothers</h2>${list(["Ada", "Cara"], ["Edit", "Remove"], tag)}`)).toBe("Cara: Remove");
		}
	});

	it("goes to the first button of its own row when the action is gone, never to a Delete that was there before", () => {
		const row = (actions: string[]) => `<h2>Visits</h2>${list(["Ada"], actions)}`;
		expect(redraw(row(["Edit", "Mark done", "Delete"]), ["Ada", "Mark done"], row(["Edit", "Delete"]))).toBe("Ada: Edit");
	});

	it("does not mix up two buttons of one row that show the same word", () => {
		const row = (duties: string[]) => `<h2>Duties</h2><table><tbody><tr><td>3 January</td><td><button data-of="message">Prepare</button>${duties.map((duty) => (
			`<button data-of="${duty}" aria-label="Clear ${duty}">Clear</button>`
		)).join("")}</td></tr></tbody></table>`;
		expect(redraw(row(["Sound", "Stage"]), ["Stage", "Clear"], row(["Sound", "Stage"]))).toBe("Stage: Clear");
		expect(redraw(row(["Sound", "Stage"]), ["Sound", "Clear"], row(["Stage"]))).toBe("message: Prepare");
	});

	it("still follows a name that only one control has, inside and outside a list", () => {
		const row = (name: string) => `<tr><td>${name}</td><td><button data-of="${name}" aria-label="Open S-21: ${name}">Open S-21</button></td></tr>`;
		const page = (irregular: string[], regular: string[]) => `<button data-of="tab">Regular</button><button data-of="tab-2">All</button>
			<h2>Irregular</h2><table><tbody>${irregular.map(row).join("")}</tbody></table>
			<h2>Regular</h2><table><tbody>${regular.map(row).join("")}</tbody></table>`;
		expect(redraw(page(["Ada", "Ben"], ["Cara"]), ["Ben", "Open S-21"], page(["Ada"], ["Cara", "Ben"]))).toBe("Ben: Open S-21");
		expect(redraw(page(["Ada"], ["Cara"]), ["tab-2", "All"], page(["Ada"], ["Cara"]))).toBe("tab-2: All");
	});

	it("stays on its own slot in the service schedule, whose slots are not table rows", () => {
		const page = (slots: string[]) => `<h2>Cart</h2><div class="clm-service-list">${slots.map((slot) => (
			`<div class="clm-service-entry"><div>${slot}</div><button data-of="${slot}">Edit</button><button data-of="${slot}">Clear</button></div>`
		)).join("")}</div>`;
		expect(redraw(page(["3 January", "10 January", "17 January"]), ["10 January", "Clear"], page(["3 January", "17 January"]))).toBe("17 January: Clear");
	});
});

describe("accessibleElementName and preserveFocusAcrossRedraw", () => {
	function loadHelpers(mountEl: HTMLElement): {
		accessibleElementName: (element: Element) => string;
		preserveFocusAcrossRedraw: <T>(
			container: Element,
			redrawFn: () => T,
			options?: { fallback?: HTMLElement | ((ctx: { container: Element; anchor: unknown }) => HTMLElement | null); preferFallback?: boolean },
		) => T;
		runWithBusyButtonFocus: <T>(
			buttonEl: Element | null,
			actionFn: () => T,
			options?: {
				container?: Element;
				fallback?: HTMLElement | ((ctx: { container: Element | null; anchor: unknown }) => HTMLElement | null);
				preferFallback?: boolean;
				restoreIfBlurred?: boolean;
			},
		) => T;
	} {
		const sliceStart = adminScript.indexOf("\tconst tabbableSelector = [");
		const sliceEnd = adminScript.indexOf("\t// A success or info message belongs to the action");
		const factory = window.eval(`((mount) => {
			${adminScript.slice(sliceStart, sliceEnd)}
			return { accessibleElementName, preserveFocusAcrossRedraw, runWithBusyButtonFocus };
		})`) as (el: HTMLElement) => {
			accessibleElementName: (element: Element) => string;
			preserveFocusAcrossRedraw: <T>(
				container: Element,
				redrawFn: () => T,
				options?: { fallback?: HTMLElement | ((ctx: { container: Element; anchor: unknown }) => HTMLElement | null); preferFallback?: boolean },
			) => T;
			runWithBusyButtonFocus: <T>(
				buttonEl: Element | null,
				actionFn: () => T,
				options?: {
					container?: Element;
					fallback?: HTMLElement | ((ctx: { container: Element | null; anchor: unknown }) => HTMLElement | null);
					preferFallback?: boolean;
					restoreIfBlurred?: boolean;
				},
			) => T;
		};
		return factory(mountEl);
	}

	it("resolves associated <label> text for <input> and <select> controls without option text", () => {
		document.body.innerHTML = `
			<div id="mount">
				<label class="clm-field"><span>Show</span><select name="view"><option value="coming">Next four weeks</option><option value="past">Past four weeks</option></select><span hidden>Hidden hint</span></label>
				<label class="clm-field"><span>Year</span><input type="number" name="year" value="2026"></label>
				<label for="ext-month">Month</label><select id="ext-month"><option>November</option></select>
				<label><input type="checkbox" name="free"> Only shifts with a free place</label>
			</div>
		`;
		const mountEl = document.querySelector("#mount") as HTMLElement;
		const { accessibleElementName } = loadHelpers(mountEl);

		expect(accessibleElementName(mountEl.querySelector('select[name="view"]')!)).toBe("Show");
		expect(accessibleElementName(mountEl.querySelector('input[name="year"]')!)).toBe("Year");
		expect(accessibleElementName(mountEl.querySelector("#ext-month")!)).toBe("Month");
		expect(accessibleElementName(mountEl.querySelector('input[name="free"]')!)).toBe("Only shifts with a free place");
	});

	it("restores focus across synchronous and asynchronous redraws and respects external focus moves", async () => {
		document.body.innerHTML = `
			<button id="outside" type="button">Outside</button>
			<div id="mount">
				<label class="clm-field"><span>Show</span><select name="view" data-clm-refocus="show-view"><option value="a">A</option></select></label>
			</div>
		`;
		const mountEl = document.querySelector("#mount") as HTMLElement;
		const outside = document.querySelector("#outside") as HTMLButtonElement;
		const { preserveFocusAcrossRedraw } = loadHelpers(mountEl);

		const initialSelect = mountEl.querySelector("select") as HTMLSelectElement;
		initialSelect.focus();
		preserveFocusAcrossRedraw(mountEl, () => {
			mountEl.innerHTML = '<label class="clm-field"><span>Show</span><select name="view" data-clm-refocus="show-view"><option value="b">B</option></select></label>';
		});
		const rebuiltSelect = mountEl.querySelector("select") as HTMLSelectElement;
		expect(rebuiltSelect).not.toBe(initialSelect);
		expect(document.activeElement).toBe(rebuiltSelect);

		// Async redraw where user moves focus outside the container before completion.
		let release!: () => void;
		const gate = new Promise<void>((resolve) => {
			release = resolve;
		});
		rebuiltSelect.focus();
		const pending = preserveFocusAcrossRedraw(mountEl, async () => {
			mountEl.innerHTML = '<div class="clm-loading">Loading…</div>';
			await gate;
			mountEl.innerHTML = '<label class="clm-field"><span>Show</span><select name="view" data-clm-refocus="show-view"><option value="c">C</option></select></label>';
		});
		outside.focus();
		release();
		await pending;
		expect(document.activeElement).toBe(outside);
	});

	it("uses the optional fallback target resolver when the originating control is removed", () => {
		document.body.innerHTML = `
			<div id="mount">
				<input id="file-picker" type="file">
				<div id="staged"><button type="button" aria-label="Remove: one.pdf">Remove</button></div>
			</div>
		`;
		const mountEl = document.querySelector("#mount") as HTMLElement;
		const staged = document.querySelector("#staged") as HTMLElement;
		const filePicker = document.querySelector("#file-picker") as HTMLInputElement;
		const { preserveFocusAcrossRedraw } = loadHelpers(mountEl);

		const removeBtn = staged.querySelector("button") as HTMLButtonElement;
		removeBtn.focus();
		preserveFocusAcrossRedraw(staged, () => {
			staged.replaceChildren();
		}, {
			fallback: () => filePicker,
		});
		expect(document.activeElement).toBe(filePicker);
	});

	it("restores focus to a re-enabled button after async work in runWithBusyButtonFocus", async () => {
		document.body.innerHTML = `
			<div id="mount">
				<button id="busy-btn" type="button">Download</button>
			</div>
		`;
		const mountEl = document.querySelector("#mount") as HTMLElement;
		const busyBtn = document.querySelector("#busy-btn") as HTMLButtonElement;
		const { runWithBusyButtonFocus } = loadHelpers(mountEl);

		busyBtn.focus();
		expect(document.activeElement).toBe(busyBtn);

		await runWithBusyButtonFocus(busyBtn, async () => {
			busyBtn.disabled = true;
			busyBtn.blur();
			expect(document.activeElement).toBe(document.body);
			await Promise.resolve();
			busyBtn.disabled = false;
		});

		expect(document.activeElement).toBe(busyBtn);
	});

	it("moves focus to the supplied fallback when a busy button stays disabled or disconnects", async () => {
		document.body.innerHTML = `
			<div id="mount">
				<button id="remind-btn" type="button">Remind</button>
				<input id="next-control" type="checkbox">
				<div id="list-host">
					<article class="clm-card">
						<h3>Accounts</h3>
						<button id="edit-btn" type="button">Edit</button>
						<button id="add-file-btn" type="button">Add file</button>
					</article>
				</div>
			</div>
		`;
		const mountEl = document.querySelector("#mount") as HTMLElement;
		const remindBtn = document.querySelector("#remind-btn") as HTMLButtonElement;
		const nextControl = document.querySelector("#next-control") as HTMLInputElement;
		const listHost = document.querySelector("#list-host") as HTMLElement;
		const editBtn = document.querySelector("#edit-btn") as HTMLButtonElement;
		const addFileBtn = document.querySelector("#add-file-btn") as HTMLButtonElement;
		const { runWithBusyButtonFocus } = loadHelpers(mountEl);

		remindBtn.focus();
		await runWithBusyButtonFocus(remindBtn, async () => {
			remindBtn.disabled = true;
			remindBtn.blur();
			await Promise.resolve();
		}, {
			fallback: () => nextControl,
		});
		expect(document.activeElement).toBe(nextControl);

		// Native file picker drops focus to document.body before change fires, and redraw removes Add file.
		nextControl.blur();
		expect(document.activeElement).toBe(document.body);
		await runWithBusyButtonFocus(addFileBtn, async () => {
			addFileBtn.disabled = true;
			await Promise.resolve();
			addFileBtn.remove();
		}, {
			container: listHost,
			restoreIfBlurred: true,
		});
		expect(document.activeElement).toBe(editBtn);
	});

	it("skips busy-button focus restoration when the user moves focus elsewhere during the request", async () => {
		document.body.innerHTML = `
			<div id="mount">
				<button id="busy-btn" type="button">Download</button>
				<button id="other-btn" type="button">Other</button>
			</div>
		`;
		const mountEl = document.querySelector("#mount") as HTMLElement;
		const busyBtn = document.querySelector("#busy-btn") as HTMLButtonElement;
		const otherBtn = document.querySelector("#other-btn") as HTMLButtonElement;
		const { runWithBusyButtonFocus } = loadHelpers(mountEl);

		let release!: () => void;
		const gate = new Promise<void>((resolve) => {
			release = resolve;
		});

		busyBtn.focus();
		const pending = runWithBusyButtonFocus(busyBtn, async () => {
			busyBtn.disabled = true;
			busyBtn.blur();
			await gate;
			busyBtn.disabled = false;
		});

		otherBtn.focus();
		expect(document.activeElement).toBe(otherBtn);
		release();
		await pending;
		expect(document.activeElement).toBe(otherBtn);
	});
});

describe("Statistics pioneer goal and service year focus restoration", () => {
	function startStatisticsView(): { mount: HTMLElement; requestedYears: string[] } {
		const requestedYears: string[] = [];
		document.body.innerHTML = '<div class="wrap"><h1>Statistics</h1><p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="statistics"></div></div>';
		Object.assign(window, {
			CLM_OVERSEER: {
				restRoot: "https://example.test/wp-json/clm/v1/",
				nonce: "test-nonce",
				module: "statistics",
				locale: "en_ZA",
				caps: { clm_manage_field_service: true, clm_manage_group_members: true, clm_view_group_members: true },
				canManageCongregationRecords: true,
				user: { id: 7, displayName: "Test Service Overseer" },
				congregationProfile: {},
				congregationProfileReadable: true,
			},
		});
		vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request) => {
			const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
			const parsed = new URL(rawUrl);
			const path = parsed.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
			if (path === "ui-preferences") return response({ siteDate: "2030-08-03" });
			if (path === "groups") return response({ groups: [{ id: 1, label: "North", active: true }] });
			if (path === "statistics") {
				const year = parsed.searchParams.get("serviceYear") || "";
				requestedYears.push(year);
				return response({
					months: [],
					pioneers: [
						{ id: "a", firstName: "Ruth", lastName: "Example", groupId: 1, status: "regular", totalHours: 300, totalCreditHours: 60, monthsReported: 6, averageHours: 50, monthsRemaining: 6 },
					],
					auxiliary: [],
					activity: null,
				});
			}
			throw new Error(`Unexpected request: ${rawUrl}`);
		}));
		window.eval(adminScript);
		return {
			mount: document.querySelector("#clm-overseer-app") as HTMLElement,
			requestedYears,
		};
	}

	it("keeps focus on pioneerGoal input and updates Pioneer progress when the goal changes", async () => {
		const { mount } = startStatisticsView();
		const initialGoalInput = await waitForElement<HTMLInputElement>('input[name="pioneerGoal"]', mount);
		expect(initialGoalInput.getAttribute("data-clm-refocus")).toBe("statistics-pioneer-goal");
		expect(mount.textContent).toContain("40 h a month");

		initialGoalInput.focus();
		expect(document.activeElement).toBe(initialGoalInput);

		initialGoalInput.value = "450";
		initialGoalInput.dispatchEvent(new Event("change", { bubbles: true }));

		const rebuiltGoalInput = mount.querySelector('input[name="pioneerGoal"]') as HTMLInputElement;
		expect(rebuiltGoalInput).not.toBeNull();
		expect(rebuiltGoalInput).not.toBe(initialGoalInput);
		expect(rebuiltGoalInput.value).toBe("450");
		expect(mount.textContent).toContain("15 h a month");
		expect(mount.textContent).not.toContain("40 h a month");
		expect(document.activeElement).toBe(rebuiltGoalInput);
	});

	it("does not redraw the screen when pioneerGoal is invalid or non-positive", async () => {
		const { mount } = startStatisticsView();
		const initialGoalInput = await waitForElement<HTMLInputElement>('input[name="pioneerGoal"]', mount);
		initialGoalInput.focus();

		for (const invalidValue of ["0", "-25", ""]) {
			initialGoalInput.value = invalidValue;
			initialGoalInput.dispatchEvent(new Event("change", { bubbles: true }));
			expect(mount.querySelector('input[name="pioneerGoal"]')).toBe(initialGoalInput);
			expect(document.activeElement).toBe(initialGoalInput);
			expect(mount.textContent).toContain("40 h a month");
		}
	});

	it("restores focus to statisticsServiceYear select after reloading another service year", async () => {
		const { mount, requestedYears } = startStatisticsView();
		const initialYearSelect = await waitForElement<HTMLSelectElement>('select[name="statisticsServiceYear"]', mount);
		expect(initialYearSelect.getAttribute("data-clm-refocus")).toBe("statistics-service-year");
		expect(initialYearSelect.value).toBe("2030");

		initialYearSelect.focus();
		expect(document.activeElement).toBe(initialYearSelect);

		initialYearSelect.value = "2029";
		initialYearSelect.dispatchEvent(new Event("change", { bubbles: true }));

		await vi.waitFor(() => {
			const currentSelect = mount.querySelector('select[name="statisticsServiceYear"]') as HTMLSelectElement | null;
			expect(currentSelect).not.toBeNull();
			expect(currentSelect).not.toBe(initialYearSelect);
			expect(currentSelect?.value).toBe("2029");
			expect(document.activeElement).toBe(currentSelect);
		});
		expect(requestedYears).toContain("2029");
	});
});


