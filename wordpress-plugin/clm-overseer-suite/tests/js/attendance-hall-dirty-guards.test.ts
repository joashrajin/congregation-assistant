import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);
const attendanceFixture = JSON.parse(
	readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-attendance-entry-v1.json"), "utf8"),
);
const attendanceSummaryFixture = JSON.parse(
	readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-attendance-graphs-v1.json"), "utf8"),
);
const hallFixture = JSON.parse(
	readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-hall-duties-v2.json"), "utf8"),
);

type CapturedRequest = { path: string; method: string; body: Record<string, unknown> | null };

const jsonResponse = (data: unknown, status = 200): Response => ({
	ok: status < 400,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

const mountNode = (): HTMLElement => {
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app");
	if (!mount) throw new Error("The admin mount was not rendered.");
	return mount;
};

const buttonNamed = (root: ParentNode, text: string): HTMLButtonElement => {
	const found = [...root.querySelectorAll<HTMLButtonElement>("button")]
		.find((button) => button.textContent?.trim() === text);
	if (!found) throw new Error(`Button not found: ${text}`);
	return found;
};

const confirmDialog = (): HTMLElement | null => document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm");

const leavingIsAllowed = (): boolean => window.dispatchEvent(new Event("beforeunload", { cancelable: true }));

function startConsole(
	module: string,
	options: {
		caps?: Record<string, boolean>;
		canManageCongregationRecords?: boolean;
		siteDate?: string;
	},
	handle: (path: string, method: string, body: Record<string, unknown> | null) => Response | Promise<Response>,
): CapturedRequest[] {
	document.body.innerHTML = `<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="${module}"></div>`;
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module,
			locale: "en_ZA",
			caps: options.caps ?? { clm_access_console: true },
			canManageCongregationRecords: options.canManageCongregationRecords ?? false,
			user: { id: 7, displayName: "Test Coordinator" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});
	const requests: CapturedRequest[] = [];
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "") + url.search;
		const method = String(init?.method || "GET").toUpperCase();
		const rawBody = typeof init?.body === "string" ? init.body : "";
		const body = rawBody ? JSON.parse(rawBody) as Record<string, unknown> : null;
		requests.push({ path, method, body });
		if (path === "ui-preferences") {
			return jsonResponse({
				siteDate: options.siteDate ?? "2026-11-15",
				scheduleArchivedMonths: [],
				showPreviousMonthInline: false,
			});
		}
		return handle(path, method, body);
	}));
	window.eval(adminScript);
	return requests;
}

afterEach(() => {
	window.history.replaceState(null, "", "/");
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("Meeting Attendance dirty guards and save lock", () => {
	async function openAttendance(
		saveHandler?: (body: Record<string, unknown> | null) => Response | Promise<Response>,
		monthHandler?: () => Response,
	) {
		const requests = startConsole(
			"records",
			{ caps: { clm_access_console: true }, canManageCongregationRecords: true, siteDate: "2026-11-15" },
			(path, method, body) => {
				if (path.startsWith("publisher-records")) return jsonResponse({ records: [] });
				if (path === "groups") return jsonResponse({ groups: [] });
				if (path.startsWith("attendance/service-year")) return jsonResponse(attendanceSummaryFixture.serviceYear);
				if (path.startsWith("attendance?") && method === "GET") return monthHandler ? monthHandler() : jsonResponse(attendanceFixture.elderMonth);
				if (path === "exports/authorize") {
					return jsonResponse({
						actionUrl: `${window.location.origin}/wp-admin/admin-post.php`,
						fields: { action: "clm_export", export_type: "attendance-record-pdf", service_year: "2027", _wpnonce: "test" },
					});
				}
				if (path === "attendance" && method === "PUT") {
					return saveHandler ? saveHandler(body) : jsonResponse(attendanceFixture.elderMonth);
				}
				return jsonResponse({});
			},
		);
		const mount = mountNode();
		await vi.waitFor(() => expect(() => buttonNamed(mount, "Meeting attendance (S-88)")).not.toThrow());
		buttonNamed(mount, "Meeting attendance (S-88)").click();
		await vi.waitFor(() => expect(mount.querySelector('[name="a0_inPerson"]')).not.toBeNull());
		return { mount, requests };
	}

	it("tracks beforeunload dirty state for counts and skip fields, and clears it on revert or save", async () => {
		const { mount, requests } = await openAttendance();
		expect(leavingIsAllowed()).toBe(true);

		const inPerson = mount.querySelector<HTMLInputElement>('[name="a0_inPerson"]') as HTMLInputElement;
		const initialValue = inPerson.value;
		inPerson.value = "99";
		inPerson.dispatchEvent(new Event("input", { bubbles: true }));
		expect(leavingIsAllowed()).toBe(false);

		// Reverting back to the loaded value clears dirty state without saving.
		inPerson.value = initialValue;
		inPerson.dispatchEvent(new Event("input", { bubbles: true }));
		expect(leavingIsAllowed()).toBe(true);

		// Editing skip checkbox also activates the guard.
		const skipBox = mount.querySelector<HTMLInputElement>('[name="a7_skipped"]') as HTMLInputElement;
		skipBox.checked = true;
		skipBox.dispatchEvent(new Event("change", { bubbles: true }));
		expect(leavingIsAllowed()).toBe(false);

		// Saving clears dirty state and releases the unload guard.
		buttonNamed(mount, "Save attendance").click();
		await vi.waitFor(() => expect(requests.some((req) => req.path === "attendance" && req.method === "PUT")).toBe(true));
		await vi.waitFor(() => expect(leavingIsAllowed()).toBe(true));
	});

	it("switches month, year, service year, and records tabs with no prompt when clean", async () => {
		const { mount, requests } = await openAttendance();

		const monthSelect = mount.querySelector<HTMLSelectElement>('[name="attendanceMonth"]') as HTMLSelectElement;
		monthSelect.value = "10";
		monthSelect.dispatchEvent(new Event("change", { bubbles: true }));
		expect(confirmDialog()).toBeNull();
		await vi.waitFor(() => {
			expect(requests.some((req) => req.path === "attendance?month=10&year=2026")).toBe(true);
			expect(mount.querySelector<HTMLInputElement>('[name="attendanceYear"]')).not.toBeNull();
		});

		const yearInput = mount.querySelector<HTMLInputElement>('[name="attendanceYear"]') as HTMLInputElement;
		yearInput.value = "2025";
		yearInput.dispatchEvent(new Event("change", { bubbles: true }));
		expect(confirmDialog()).toBeNull();
		await vi.waitFor(() => {
			expect(requests.some((req) => req.path === "attendance?month=10&year=2025")).toBe(true);
			expect(mount.querySelector<HTMLSelectElement>('[name="attendanceServiceYear"]')).not.toBeNull();
		});

		const serviceYearSelect = mount.querySelector<HTMLSelectElement>('[name="attendanceServiceYear"]') as HTMLSelectElement;
		const previousServiceYear = serviceYearSelect.options[1].value;
		serviceYearSelect.value = previousServiceYear;
		serviceYearSelect.dispatchEvent(new Event("change", { bubbles: true }));
		expect(confirmDialog()).toBeNull();
		await vi.waitFor(() => {
			expect(requests.some((req) => req.path === `attendance/service-year?serviceYear=${previousServiceYear}`)).toBe(true);
			expect(() => buttonNamed(mount, "Analysis report (S-10)")).not.toThrow();
		});

		buttonNamed(mount, "Analysis report (S-10)").click();
		expect(confirmDialog()).toBeNull();
		await vi.waitFor(() => expect(requests.some((req) => req.path.startsWith("analysis-report?"))).toBe(true));
	});

	it("prompts before discarding dirty edits on month, year, service year, and recordsTabs, restoring selectors on cancel", async () => {
		const { mount, requests } = await openAttendance();

		const inPerson = mount.querySelector<HTMLInputElement>('[name="a1_inPerson"]') as HTMLInputElement;
		inPerson.value = "111";
		inPerson.dispatchEvent(new Event("input", { bubbles: true }));

		// Month change: cancel keeps value and restores select.
		const monthSelect = mount.querySelector<HTMLSelectElement>('[name="attendanceMonth"]') as HTMLSelectElement;
		monthSelect.value = "10";
		monthSelect.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Cancel").click();
		await vi.waitFor(() => expect(monthSelect.value).toBe("11"));
		expect(confirmDialog()).toBeNull();
		expect(inPerson.value).toBe("111");
		expect(requests.some((req) => req.path === "attendance?month=10&year=2026")).toBe(false);

		// Year change: cancel restores yearInput.
		const yearInput = mount.querySelector<HTMLInputElement>('[name="attendanceYear"]') as HTMLInputElement;
		yearInput.value = "2025";
		yearInput.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Cancel").click();
		await vi.waitFor(() => expect(yearInput.value).toBe("2026"));
		expect(confirmDialog()).toBeNull();
		expect(inPerson.value).toBe("111");

		// Service year change: cancel restores yearSelect.
		const serviceYearSelect = mount.querySelector<HTMLSelectElement>('[name="attendanceServiceYear"]') as HTMLSelectElement;
		const originalServiceYear = serviceYearSelect.value;
		const nextServiceYear = serviceYearSelect.options[1].value;
		serviceYearSelect.value = nextServiceYear;
		serviceYearSelect.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Cancel").click();
		await vi.waitFor(() => expect(serviceYearSelect.value).toBe(originalServiceYear));
		expect(confirmDialog()).toBeNull();
		expect(inPerson.value).toBe("111");

		// Records tab switch: cancel stays on attendance; confirm leaves and releases unload guard.
		buttonNamed(mount, "Analysis report (S-10)").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Cancel").click();
		await vi.waitFor(() => expect(confirmDialog()).toBeNull());
		expect(mount.querySelector<HTMLInputElement>('[name="a1_inPerson"]')?.value).toBe("111");
		expect(leavingIsAllowed()).toBe(false);

		buttonNamed(mount, "Analysis report (S-10)").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Discard changes").click();
		await vi.waitFor(() => expect(requests.some((req) => req.path.startsWith("analysis-report?"))).toBe(true));
		expect(leavingIsAllowed()).toBe(true);
	});

	it("disables Save attendance with aria-busy during PUT, blocks duplicate submits, and restores on error", async () => {
		let resolvePut: ((value: Response) => void) | null = null;
		const { mount, requests } = await openAttendance(
			() => new Promise<Response>((resolve) => {
				resolvePut = resolve;
			}),
		);

		const inPerson = mount.querySelector<HTMLInputElement>('[name="a1_inPerson"]') as HTMLInputElement;
		inPerson.value = "105";
		inPerson.dispatchEvent(new Event("input", { bubbles: true }));

		const saveButton = buttonNamed(mount, "Save attendance");
		saveButton.click();
		await vi.waitFor(() => expect(typeof resolvePut).toBe("function"));
		expect(saveButton.disabled).toBe(true);
		expect(saveButton.getAttribute("aria-busy")).toBe("true");

		// Second click and programmatic submit while in flight must not send a second PUT.
		saveButton.click();
		inPerson.form?.dispatchEvent(new Event("submit", { bubbles: true, cancelable: true }));
		expect(requests.filter((req) => req.path === "attendance" && req.method === "PUT")).toHaveLength(1);

		// Failure re-enables the button, clears aria-busy, and preserves typed inputs.
		resolvePut!(jsonResponse({ message: "Temporary failure" }, 500));
		await vi.waitFor(() => expect(saveButton.disabled).toBe(false));
		expect(saveButton.getAttribute("aria-busy")).toBeNull();
		expect(inPerson.value).toBe("105");
		expect(leavingIsAllowed()).toBe(false);
	});

	it("locks the counts, the month and the tabs while it saves, and gives the focus back after a refusal", async () => {
		let resolvePut: ((value: Response) => void) | null = null;
		const { mount } = await openAttendance(() => new Promise<Response>((resolve) => {
			resolvePut = resolve;
		}));
		const inPerson = mount.querySelector<HTMLInputElement>('[name="a1_inPerson"]') as HTMLInputElement;
		inPerson.value = "105";
		inPerson.focus();
		inPerson.form?.requestSubmit();
		await vi.waitFor(() => expect(typeof resolvePut).toBe("function"));
		const locked = [
			inPerson,
			mount.querySelector<HTMLSelectElement>('[name="attendanceMonth"]')!,
			mount.querySelector<HTMLInputElement>('[name="attendanceYear"]')!,
			mount.querySelector<HTMLSelectElement>('[name="attendanceServiceYear"]')!,
			buttonNamed(mount, "Analysis report (S-10)"),
		];
		expect(locked.map((control) => control.disabled)).toEqual([true, true, true, true, true]);
		// A browser takes the focus away from a control that is disabled. jsdom does not, so it is moved and removed here.
		const elsewhere = document.body.appendChild(document.createElement("button"));
		elsewhere.focus();
		elsewhere.remove();
		expect(document.activeElement).toBe(document.body);

		resolvePut!(jsonResponse({ code: "clm_attendance_changed", message: "Someone else changed it." }, 409));
		await vi.waitFor(() => expect(mount.textContent).toContain("Someone else changed it."));
		expect(locked.map((control) => control.disabled)).toEqual([false, false, false, false, false]);
		expect(document.activeElement).toBe(inPerson);
		expect(inPerson.value).toBe("105");
	});

	it("says that the counts were saved when only the page could not be loaded again, and offers another try", async () => {
		let down = false;
		const { mount, requests } = await openAttendance(
			() => {
				down = true;
				return jsonResponse(attendanceFixture.elderMonth);
			},
			() => (down ? jsonResponse({ message: "Temporary failure" }, 500) : jsonResponse(attendanceFixture.elderMonth)),
		);
		mount.querySelector<HTMLInputElement>('[name="a1_inPerson"]')!.value = "105";
		buttonNamed(mount, "Save attendance").click();
		await vi.waitFor(() => expect(mount.textContent).toContain("The attendance was saved, but the page could not be loaded again. Temporary failure"));
		down = false;
		buttonNamed(mount, "Try again").click();
		await vi.waitFor(() => expect(buttonNamed(mount, "Save attendance").disabled).toBe(false));
		expect(requests.filter((req) => req.method === "PUT")).toHaveLength(1);
	});

	it("loads the other month after Discard changes, with the focus back on Month", async () => {
		const { mount, requests } = await openAttendance();
		mount.querySelector<HTMLInputElement>('[name="a1_inPerson"]')!.value = "105";
		const monthSelect = mount.querySelector<HTMLSelectElement>('[name="attendanceMonth"]') as HTMLSelectElement;
		monthSelect.focus();
		monthSelect.value = "10";
		monthSelect.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Discard changes").click();
		await vi.waitFor(() => expect(requests.some((req) => req.path === "attendance?month=10&year=2026")).toBe(true));
		await vi.waitFor(() => expect(mount.querySelector<HTMLSelectElement>('[name="attendanceMonth"]')?.value).toBe("10"));
		expect(document.activeElement).toBe(mount.querySelector('[name="attendanceMonth"]'));
		expect(leavingIsAllowed()).toBe(true);
	});

	it("loads the page again from its own tab, and asks first when something was typed", async () => {
		const { mount, requests } = await openAttendance();
		const loads = () => requests.filter((req) => req.path.startsWith("attendance?")).length;
		buttonNamed(mount, "Meeting attendance (S-88)").click();
		await vi.waitFor(() => expect(loads()).toBe(2));
		await vi.waitFor(() => expect(mount.querySelector('[name="a1_inPerson"]')).not.toBeNull());
		mount.querySelector<HTMLInputElement>('[name="a1_inPerson"]')!.value = "105";
		buttonNamed(mount, "Meeting attendance (S-88)").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		expect(loads()).toBe(2);
	});

	const view = (): string | null => new URLSearchParams(window.location.search).get("view");
	const typeCount = (mount: HTMLElement): HTMLInputElement => {
		const inPerson = mount.querySelector<HTMLInputElement>('[name="a1_inPerson"]') as HTMLInputElement;
		inPerson.value = "105";
		return inPerson;
	};

	it("asks once when Back would lose unsaved counts, and Cancel keeps the counts, the page and its address", async () => {
		const { mount, requests } = await openAttendance();
		const inPerson = typeCount(mount);
		const entries = window.history.length;
		window.history.back();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Cancel").click();
		await vi.waitFor(() => expect(view()).toBe("attendance"));
		expect(confirmDialog()).toBeNull();
		expect(inPerson.isConnected).toBe(true);
		expect(inPerson.value).toBe("105");
		expect(window.history.length).toBe(entries);
		expect(leavingIsAllowed()).toBe(false);

		const lists = () => requests.filter((req) => req.path.startsWith("publisher-records")).length;
		const before = lists();
		window.history.back();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Discard changes").click();
		await vi.waitFor(() => expect(lists()).toBe(before + 1));
		expect(view()).toBeNull();
		expect(confirmDialog()).toBeNull();
		expect(leavingIsAllowed()).toBe(true);
	});

	it("stays on the attendance, without a question, when Back is pressed while the counts are saved", async () => {
		let resolvePut: ((value: Response) => void) | null = null;
		const { mount } = await openAttendance(() => new Promise<Response>((resolve) => {
			resolvePut = resolve;
		}));
		typeCount(mount);
		buttonNamed(mount, "Save attendance").click();
		await vi.waitFor(() => expect(typeof resolvePut).toBe("function"));
		const left = new Promise((resolve) => window.addEventListener("popstate", resolve, { once: true }));
		window.history.back();
		await left;
		await vi.waitFor(() => expect(view()).toBe("attendance"));
		expect(confirmDialog()).toBeNull();
		resolvePut!(jsonResponse(attendanceFixture.elderMonth));
		await vi.waitFor(() => expect(mount.textContent).toContain("Meeting attendance saved."));
		await vi.waitFor(() => expect(mount.querySelector('[name="a1_inPerson"]')).not.toBeNull());
		expect(view()).toBe("attendance");
	});

	it("stays when Back is pressed under an open question of the page", async () => {
		const { mount } = await openAttendance();
		typeCount(mount);
		buttonNamed(mount, "Branch report (S-1)").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		const left = new Promise((resolve) => window.addEventListener("popstate", resolve, { once: true }));
		window.history.back();
		await left;
		await vi.waitFor(() => expect(view()).toBe("attendance"));
		expect(document.querySelectorAll(".clm-dialog-confirm")).toHaveLength(1);
	});

	it("asks before the S-88 leaves out unsaved counts, and the download itself is not taken for leaving", async () => {
		const { mount, requests } = await openAttendance();
		// A browser fires beforeunload for a form that turns out to be a download.
		const allowed: boolean[] = [];
		vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {
			allowed.push(leavingIsAllowed());
		});
		const inPerson = mount.querySelector<HTMLInputElement>('[name="a1_inPerson"]') as HTMLInputElement;
		inPerson.value = "105";
		buttonNamed(mount, "Download S-88 (PDF)").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Cancel").click();
		await vi.waitFor(() => expect(confirmDialog()).toBeNull());
		expect(requests.some((req) => req.path === "exports/authorize")).toBe(false);

		buttonNamed(mount, "Download S-88 (PDF)").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Download PDF").click();
		await vi.waitFor(() => expect(allowed).toEqual([true]));
		// Really leaving is still asked about.
		expect(leavingIsAllowed()).toBe(false);
		expect(inPerson.value).toBe("105");
	});
});

describe("Hall Cleaning dirty guards and PDF export warning", () => {
	const plan = (viewLink: { url: string; createdAt: string } | null, canManageViewLink: boolean) => {
		const rest: Record<string, unknown> = { ...hallFixture.plan };
		delete rest.canEdit;
		delete rest.ownGroupId;
		return { ...rest, viewLink, canManageViewLink };
	};

	async function openHallDuties(options: {
		viewLink?: { url: string; createdAt: string } | null;
		canManageViewLink?: boolean;
		answerWrite?: () => Promise<Response>;
	} = {}) {
		let currentLink = options.viewLink ?? null;
		const canManageViewLink = options.canManageViewLink ?? true;
		const createObjectURL = vi.fn(() => "blob:hall-rota");
		const revokeObjectURL = vi.fn();
		vi.stubGlobal("URL", Object.assign(URL, { createObjectURL, revokeObjectURL }));
		vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(() => {});

		const requests = startConsole(
			"hall-duties",
			{ caps: { clm_access_console: true, clm_manage_support_roster: true }, siteDate: "2026-10-14" },
			(path, method) => {
				if (options.answerWrite && method !== "GET") return options.answerWrite();
				if (path.startsWith("hall-duties/rota-pdf")) {
					return jsonResponse({ pdf: btoa("%PDF-1.4"), fileName: "clm-hall-rota-26-weeks.pdf" });
				}
				if (path === "hall-duties/fill" && method === "POST") {
					return jsonResponse({ filled: hallFixture.fill.filled });
				}
				if (path === "hall-duties/view-link" && method === "POST") {
					currentLink = { url: "https://example.test/clm/hall-rota/#k=demo", createdAt: "2026-10-14 08:00:00" };
					return jsonResponse(currentLink);
				}
				if (path === "hall-duties/view-link" && method === "DELETE") {
					currentLink = null;
					return jsonResponse({ viewLink: null });
				}
				if (path === "hall-duties" && method === "PUT") {
					return jsonResponse({ saved: 1 });
				}
				if (path.startsWith("hall-duties") && method === "GET") {
					return jsonResponse(plan(currentLink, canManageViewLink));
				}
				throw new Error(`Unexpected request: ${method} ${path}`);
			},
		);
		const mount = mountNode();
		await vi.waitFor(() => expect(mount.querySelector('select[name="gardening-2026-11-02"]')).not.toBeNull());
		return { mount, requests };
	}

	it("activates beforeunload when a dropdown changes and clears it on revert or save", async () => {
		const { mount, requests } = await openHallDuties();
		expect(leavingIsAllowed()).toBe(true);

		const gardening = mount.querySelector<HTMLSelectElement>('select[name="gardening-2026-11-02"]') as HTMLSelectElement;
		const original = gardening.value;
		gardening.value = "c:2";
		gardening.dispatchEvent(new Event("change"));
		expect(leavingIsAllowed()).toBe(false);

		gardening.value = original;
		gardening.dispatchEvent(new Event("change"));
		expect(leavingIsAllowed()).toBe(true);

		gardening.value = "c:2";
		gardening.dispatchEvent(new Event("change"));
		expect(leavingIsAllowed()).toBe(false);

		buttonNamed(mount, "Save changes").click();
		await vi.waitFor(() => expect(requests.some((req) => req.path === "hall-duties" && req.method === "PUT")).toBe(true));
		await vi.waitFor(() => expect(leavingIsAllowed()).toBe(true));
	});

	it.each(["Save changes", "Fill unplanned weeks", "Turn on the view-only link"])("locks the weeks while “%s” is sent, and unlocks them after a refusal", async (label) => {
		let answer: ((value: Response) => void) | null = null;
		const { mount, requests } = await openHallDuties({
			answerWrite: () => new Promise<Response>((resolve) => {
				answer = resolve;
			}),
		});
		const gardening = mount.querySelector<HTMLSelectElement>('select[name="gardening-2026-11-02"]') as HTMLSelectElement;
		if (label === "Save changes") gardening.value = "c:2";
		mount.querySelector<HTMLSelectElement>('select[name="rotationStep1"]')!.value = "2";
		const typed = gardening.value;
		const pressed = buttonNamed(mount, label);
		pressed.click();
		await vi.waitFor(() => expect(typeof answer).toBe("function"));
		expect([gardening.disabled, buttonNamed(mount, "Later weeks").disabled, pressed.disabled]).toEqual([true, true, true]);
		pressed.click();
		expect(requests.filter((req) => req.method !== "GET")).toHaveLength(1);

		answer!(jsonResponse({ message: "Temporary failure" }, 500));
		await vi.waitFor(() => expect(mount.textContent).toContain("Temporary failure"));
		expect([gardening.disabled, buttonNamed(mount, "Later weeks").disabled, pressed.disabled]).toEqual([false, false, false]);
		expect(pressed.hasAttribute("aria-busy")).toBe(false);
		expect(gardening.value).toBe(typed);
	});

	it("runs week shifts and PDF download with no prompt when clean", async () => {
		const { mount, requests } = await openHallDuties();

		buttonNamed(mount, "Download rota (PDF)").click();
		expect(confirmDialog()).toBeNull();
		await vi.waitFor(() => expect(requests.some((req) => req.path.startsWith("hall-duties/rota-pdf"))).toBe(true));

		buttonNamed(mount, "Later weeks").click();
		expect(confirmDialog()).toBeNull();
		await vi.waitFor(() => expect(requests.filter((req) => req.path.startsWith("hall-duties") && !req.path.startsWith("hall-duties/") && req.method === "GET")).toHaveLength(2));
	});

	it("warns before week shifts, Fill unplanned weeks, view-only link updates, and PDF download when dirty", async () => {
		const { mount, requests } = await openHallDuties();

		const gardening = mount.querySelector<HTMLSelectElement>('select[name="gardening-2026-11-02"]') as HTMLSelectElement;
		gardening.value = "c:2";
		gardening.dispatchEvent(new Event("change"));

		// Earlier weeks, This week, Later weeks all warn and cancel cleanly.
		for (const label of ["Earlier weeks", "This week", "Later weeks"]) {
			buttonNamed(mount, label).click();
			await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
			buttonNamed(confirmDialog()!, "Cancel").click();
			await vi.waitFor(() => expect(confirmDialog()).toBeNull());
			expect(gardening.value).toBe("c:2");
		}
		expect(requests.filter((req) => req.path.startsWith("hall-duties") && req.method === "GET")).toHaveLength(1);

		// Fill unplanned weeks warns and cancels cleanly.
		const first = mount.querySelector<HTMLSelectElement>('select[name="rotationStep1"]') as HTMLSelectElement;
		first.value = "2";
		buttonNamed(mount, "Fill unplanned weeks").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Cancel").click();
		await vi.waitFor(() => expect(confirmDialog()).toBeNull());
		expect(requests.some((req) => req.path === "hall-duties/fill")).toBe(false);
		expect(gardening.value).toBe("c:2");

		// View-only link update warns and cancels cleanly.
		buttonNamed(mount, "Turn on the view-only link").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Cancel").click();
		await vi.waitFor(() => expect(confirmDialog()).toBeNull());
		expect(requests.some((req) => req.path === "hall-duties/view-link")).toBe(false);
		expect(gardening.value).toBe("c:2");

		// PDF download warns; cancel aborts; confirm downloads while keeping edits intact.
		buttonNamed(mount, "Download rota (PDF)").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		expect(confirmDialog()!.textContent).toContain("Continue without unsaved changes?");
		buttonNamed(confirmDialog()!, "Cancel").click();
		await vi.waitFor(() => expect(confirmDialog()).toBeNull());
		expect(requests.some((req) => req.path.startsWith("hall-duties/rota-pdf"))).toBe(false);

		buttonNamed(mount, "Download rota (PDF)").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Download PDF").click();
		await vi.waitFor(() => expect(requests.some((req) => req.path.startsWith("hall-duties/rota-pdf"))).toBe(true));
		expect(gardening.value).toBe("c:2");

		// Confirming a week shift discards edits and releases the unload guard.
		buttonNamed(mount, "Later weeks").click();
		await vi.waitFor(() => expect(confirmDialog()).not.toBeNull());
		buttonNamed(confirmDialog()!, "Discard changes").click();
		await vi.waitFor(() => expect(requests.filter((req) => req.path.startsWith("hall-duties") && !req.path.startsWith("hall-duties/") && req.method === "GET")).toHaveLength(2));
		await vi.waitFor(() => expect(leavingIsAllowed()).toBe(true));
	});
});
