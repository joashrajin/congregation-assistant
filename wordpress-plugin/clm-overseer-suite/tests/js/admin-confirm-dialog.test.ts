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

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const found = [...root.querySelectorAll<HTMLButtonElement>("button")]
		.find((button) => button.textContent?.trim() === name);
	if (!found) throw new Error(`Button not found: ${name}`);
	return found;
}

async function waitForElement<T extends Element>(selector: string, root: ParentNode = document): Promise<T> {
	let found: T | null = null;
	await vi.waitFor(() => {
		found = root.querySelector<T>(selector);
		expect(found).not.toBeNull();
	});
	if (!found) throw new Error(`Element not found: ${selector}`);
	return found;
}

function bootAdmin(module: string, caps: Record<string, boolean>, fetcher: (path: string, method: string, body: unknown) => Response | Promise<Response>) {
	document.body.innerHTML = `<div id="clm-overseer-app" data-module="${module}"></div>`;
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module,
			locale: "en_ZA",
			siteDate: "2026-08-04",
			caps,
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { congregationName: "Example Congregation" },
			congregationProfileReadable: true,
		},
	});
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = `${url.pathname.replace(/^\/wp-json\/clm\/v1\//, "")}${url.search}`;
		const method = String(init.method || "GET").toUpperCase();
		const body = init.body ? JSON.parse(String(init.body)) : null;
		return fetcher(path, method, body);
	}));
	window.eval(adminScript);
	return document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("in-app confirmation dialogs", () => {
	it("contains no native window.confirm or window.prompt calls in admin-app.js", () => {
		expect(adminScript).not.toMatch(/\bwindow\.(confirm|prompt)\s*\(/);
	});

	it("renders danger confirmation dialogs with Cancel focused and supports Cancel, Escape, backdrop click, and Confirm", async () => {
		const deleted: string[] = [];
		const talks = [{
			id: "talk-1",
			date: "2026-08-16",
			title: "Building Peace",
			speakerName: "Alex Speaker",
			congregation: "North",
			status: "confirmed",
			outlineNumber: 12,
			groupIds: [1],
		}];
		const mount = bootAdmin("talks", { clm_access_console: true, clm_manage_public_talks: true }, (path, method) => {
			if (path === "talks" && method === "GET") return response({ talks });
			if (path === "talks/candidates" && method === "GET") return response({ candidates: [] });
			if (path === "talks/outlines" && method === "GET") return response({ outlines: [] });
			if (path === "groups" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
			if (path === "talks/talk-1" && method === "DELETE") {
				deleted.push(path);
				talks.splice(0, 1);
				return response({ deleted: true });
			}
			throw new Error(`Unexpected request: ${method} ${path}`);
		});

		await vi.waitFor(() => expect(mount.textContent).toContain("Building Peace"));
		const trigger = buttonNamed("Delete", mount);

		// 1. Cancel button closes without deleting and restores focus.
		trigger.focus();
		trigger.click();
		let dialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(dialog.getAttribute("role")).toBe("dialog");
		expect(dialog.getAttribute("aria-modal")).toBe("true");
		const describedBy = dialog.getAttribute("aria-describedby");
		expect(describedBy).toBeTruthy();
		expect(dialog.querySelector(`#${describedBy}`)?.classList.contains("clm-group-builder-safety")).toBe(true);
		const cancelBtn = buttonNamed("Cancel", dialog);
		const confirmBtn = buttonNamed("Delete talk", dialog);
		expect(confirmBtn.classList.contains("clm-button-danger")).toBe(true);
		expect(document.activeElement).toBe(cancelBtn);
		cancelBtn.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());
		expect(document.activeElement).toBe(trigger);
		expect(deleted).toEqual([]);

		// 2. Escape key cancels without deleting and restores focus.
		trigger.click();
		dialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		dialog.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());
		expect(document.activeElement).toBe(trigger);
		expect(deleted).toEqual([]);

		// 3. Backdrop click cancels without deleting and restores focus.
		trigger.click();
		dialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		const backdrop = dialog.closest(".clm-dialog-backdrop") as HTMLElement;
		backdrop.dispatchEvent(new MouseEvent("click", { bubbles: true }));
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());
		expect(document.activeElement).toBe(trigger);
		expect(deleted).toEqual([]);

		// 4. Confirm button sends DELETE.
		trigger.click();
		dialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Delete talk", dialog).click();
		await vi.waitFor(() => expect(deleted).toEqual(["talks/talk-1"]));
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());
	});

	it("preserves stacking and focus restoration when confirming over the invite link dialog", async () => {
		const family = {
			id: "fam-1",
			name: "Example Family",
			groupId: 1,
			primaryParticipantId: "p-1",
			members: [{ participantId: "p-1", firstName: "Ada", lastName: "Example", isPrimaryContact: true }],
			invites: [],
		};
		const mount = bootAdmin("emergency", { clm_access_console: true, clm_manage_emergency: true }, (path, method) => {
			if (path === "emergency/families" && method === "GET") return response({ families: [family] });
			if (path === "emergency/families/fam-1" && method === "GET") return response(family);
			if (path === "emergency/participants" && method === "GET") {
				return response({
					participants: [{ id: "p-1", groupId: 1, firstName: "Ada", lastName: "Example", active: true }],
				});
			}
			if (path === "groups" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
			if (path === "emergency/deletion-requests" && method === "GET") return response({ requests: [] });
			if (path === "emergency/families/fam-1/invites" && method === "POST") {
				return response({
					id: "inv-1",
					url: "https://example.test/clm/emergency/?token=secret-token",
					recipientName: "Ada Example",
				});
			}
			throw new Error(`Unexpected request: ${method} ${path}`);
		});

		await vi.waitFor(() => expect(mount.textContent).toContain("Example Family"));
		buttonNamed("Invite primary contact", mount).click();
		const createDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Invite Ada Example"]');
		buttonNamed("Create secure link", createDialog).click();

		const inviteDialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Invite ready for Ada Example"]');
		const manualClose = buttonNamed("I copied it manually", inviteDialog);
		manualClose.focus();
		manualClose.click();

		// Both dialogs are stacked.
		let confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(document.querySelectorAll(".clm-dialog-backdrop")).toHaveLength(2);
		expect(document.activeElement).toBe(buttonNamed("Cancel", confirmDialog));

		// Cancelling closes only the confirmation dialog and restores focus inside inviteDialog.
		buttonNamed("Cancel", confirmDialog).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());
		expect(inviteDialog.isConnected).toBe(true);
		expect(document.activeElement).toBe(manualClose);

		// Confirming closes both dialogs cleanly.
		manualClose.click();
		confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Close invitation", confirmDialog).click();
		await vi.waitFor(() => expect(document.querySelectorAll(".clm-dialog-backdrop")).toHaveLength(0));
		expect(mount.textContent).toContain("Invite link copied for Ada Example.");
	});

	it("completes a legacy territory assignment using a single-step date-picker dialog with inline validation", async () => {
		const patches: Array<{ path: string; body: unknown }> = [];
		const mount = bootAdmin("territories", { clm_access_console: true, clm_manage_territories: true }, (path, method, body) => {
			if (path === "territories" && method === "GET") {
				return response({
					territories: [{
						id: "t-1",
						number: 14,
						locality: "Greenoak",
						status: "active",
						allocationType: "unassigned",
						allocationGroupId: null,
					}],
				});
			}
			if (path === "territories/overview" && method === "GET") {
				return response({ today: "2026-08-04", territories: [] });
			}
			if (path === "territories/overseers" && method === "GET") {
				return response({ overseers: [] });
			}
			if (path === "territory-boundaries" && method === "GET") {
				return response({ boundaries: [] });
			}
			if (path === "territory-assignments" && method === "GET") {
				return response({
					assignments: [{
						id: "assign-1",
						territoryId: "t-1",
						territoryNumber: 14,
						territoryLocality: "Greenoak",
						assigneeLabel: "Group 1",
						serviceYear: "2026",
						dateAssigned: "2026-07-01",
						dateCompleted: null,
					}],
				});
			}
			if (path.startsWith("territory-allocation-cycles") && method === "GET") {
				return response({ cycles: [], pagination: { total: 0, limit: 25, offset: 0 } });
			}
			if (path.startsWith("territory-requests") && method === "GET") return response({ requests: [] });
			if (path === "territory-campaigns" && method === "GET") return response({ campaigns: [] });
			if (path === "groups" && method === "GET") return response({ groups: [{ id: 1, label: "Group 1", active: true }] });
			if (path === "me" && method === "GET") return response({ groups: [{ id: 1, label: "Group 1", active: true }] });
			if (path === "territory-assignments/assign-1" && method === "PATCH") {
				patches.push({ path, body });
				return response({ id: "assign-1", dateCompleted: (body as Record<string, unknown>).dateCompleted });
			}
			throw new Error(`Unexpected request: ${method} ${path}`);
		});

		// Issued-territory handovers are listed under Territory Admin's History section.
		const historyTab = await vi.waitFor(() => {
			const tab = [...mount.querySelectorAll<HTMLButtonElement>(".clm-territory-subtab")]
				.find((button) => button.textContent?.startsWith("History"));
			expect(tab).toBeDefined();
			return tab as HTMLButtonElement;
		});
		historyTab.click();
		await vi.waitFor(() => expect(mount.textContent).toContain("In progress"));
		buttonNamed("Complete", mount).click();

		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Complete territory assignment"]');
		const dateInput = dialog.querySelector<HTMLInputElement>('input[name="dateCompleted"]')!;
		expect(dateInput.type).toBe("date");
		expect(dateInput.value).toBe("2026-08-04");

		// Empty date fails inline validation without calling PATCH.
		dateInput.value = "";
		dateInput.required = false;
		buttonNamed("Complete assignment", dialog).click();
		await vi.waitFor(() => expect(dialog.textContent).toContain("Choose a completion date."));
		expect(patches).toEqual([]);

		// Valid date submits PATCH in one step.
		dateInput.value = "2026-08-03";
		buttonNamed("Complete assignment", dialog).click();
		await vi.waitFor(() => expect(patches).toEqual([{
			path: "territory-assignments/assign-1",
			body: { dateCompleted: "2026-08-03" },
		}]));
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog")).toBeNull());
	});

	it("reverts the field-service month select cleanly on cancel without losing unsaved edits", async () => {
		const loadedMonths: string[] = [];
		const mount = bootAdmin("field-service", { clm_access_console: true, clm_manage_field_service: true }, (path, method) => {
			if (path === "ui-preferences" && method === "GET") return response({ preferences: {} });
			if (path.startsWith("field-service?") && method === "GET") {
				loadedMonths.push(path);
				return response({
					reports: [{
						participantId: "p-1",
						participantName: "Ada Example",
						ministry: true,
						bibleStudies: 1,
						hours: 10,
						remarks: "Initial note",
					}],
				});
			}
			if (path === "groups" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
			if (path.startsWith("auxiliary-pioneer-applications") && method === "GET") return response({ applications: [] });
			throw new Error(`Unexpected request: ${method} ${path}`);
		});

		await vi.waitFor(() => expect(mount.querySelector('select[name="month"]')).not.toBeNull());
		const monthSelect = mount.querySelector<HTMLSelectElement>('select[name="month"]')!;
		const initialMonth = monthSelect.value;
		const nextMonth = initialMonth === "1" ? "2" : "1";
		const remarks = mount.querySelector<HTMLInputElement>('input[name$="_remarks"]')!;
		remarks.value = "Unsaved edit";
		remarks.dispatchEvent(new Event("input", { bubbles: true }));

		// Attempt to change month -> cancel reverts select and preserves unsaved remarks.
		monthSelect.value = nextMonth;
		monthSelect.dispatchEvent(new Event("change", { bubbles: true }));
		let confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		expect(confirmDialog.textContent).toContain("Discard unsaved field-service changes");
		buttonNamed("Cancel", confirmDialog).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());
		await vi.waitFor(() => expect(monthSelect.value).toBe(initialMonth));
		expect(remarks.value).toBe("Unsaved edit");
		expect(loadedMonths).toHaveLength(1);

		// Attempt again -> confirm discards and loads the new month.
		monthSelect.value = nextMonth;
		monthSelect.dispatchEvent(new Event("change", { bubbles: true }));
		confirmDialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Discard changes", confirmDialog).click();
		await vi.waitFor(() => expect(loadedMonths).toHaveLength(2));
		expect(loadedMonths[1]).toContain(`month=${nextMonth}`);
	});

	const talkView = async (remove: () => Response | Promise<Response>) => {
		const talks = [{ id: "talk-1", date: "2026-08-16", title: "Building Peace", speakerName: "Alex Speaker", congregation: "North", status: "confirmed", outlineNumber: 12, groupIds: [1] }];
		const mount = bootAdmin("talks", { clm_access_console: true, clm_manage_public_talks: true }, (path, method) => {
			if (path === "talks" && method === "GET") return response({ talks });
			if (path === "talks/candidates" && method === "GET") return response({ candidates: [] });
			if (path === "talks/outlines" && method === "GET") return response({ outlines: [] });
			if (path === "groups" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
			if (path === "talks/talk-1" && method === "DELETE") return remove();
			throw new Error(`Unexpected request: ${method} ${path}`);
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Building Peace"));
		return buttonNamed("Delete", mount);
	};

	it("does not let the second click of a double-click or a held Enter key answer", async () => {
		const remove = vi.fn(() => response({ deleted: true }));
		const trigger = await talkView(remove);
		trigger.click();
		const dialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		const confirm = buttonNamed("Delete talk", dialog);
		confirm.dispatchEvent(new MouseEvent("click", { bubbles: true, detail: 2 }));
		const held = new KeyboardEvent("keydown", { key: "Enter", repeat: true, bubbles: true, cancelable: true });
		expect(confirm.dispatchEvent(held)).toBe(false);
		await new Promise((done) => setTimeout(done, 20));
		expect(remove).not.toHaveBeenCalled();
		confirm.dispatchEvent(new MouseEvent("click", { bubbles: true, detail: 1 }));
		await vi.waitFor(() => expect(remove).toHaveBeenCalledOnce());
	});

	it("leaves full screen before asking, so the question can be seen", async () => {
		const trigger = await talkView(() => response({ deleted: true }));
		const exitFullscreen = vi.fn(async () => {});
		Object.defineProperty(document, "fullscreenElement", { configurable: true, get: () => document.body });
		Object.defineProperty(document, "exitFullscreen", { configurable: true, value: exitFullscreen });
		try {
			trigger.click();
			await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
			expect(exitFullscreen).toHaveBeenCalledOnce();
		} finally {
			delete (document as { fullscreenElement?: unknown }).fullscreenElement;
			delete (document as { exitFullscreen?: unknown }).exitFullscreen;
		}
	});

	it("keeps the focus in the dialog underneath when a question asked while it saves is declined", async () => {
		const writes: string[] = [];
		const mount = bootAdmin("emergency", { clm_access_console: true, clm_manage_emergency: true }, (path, method) => {
			if (path === "emergency/families" && method === "GET") return response({ families: [] });
			if (path === "emergency/info-request" && method === "GET") return response({ request: { enabled: false, revision: 0, message: "", requestedAt: "" }, counts: {}, families: [] });
			if (path === "emergency/participants" && method === "GET") return response({ participants: [] });
			if (path === "groups" && method === "GET") return response({ groups: [] });
			if (path === "emergency/deletion-requests" && method === "GET") {
				return response({ requests: [{ id: "req-1", familyId: "fam-1", status: "open", createdAt: "2026-08-01" }] });
			}
			if (path === "emergency/deletion-requests/req-1" && method === "GET") {
				return response({ id: "req-1", familyId: "fam-1", status: "open", payload: {} });
			}
			writes.push(`${method} ${path}`);
			return response({});
		});
		await vi.waitFor(() => expect([...mount.querySelectorAll("button")].some((item) => item.textContent === "Reveal and resolve")).toBe(true));
		buttonNamed("Reveal and resolve", mount).click();
		const parent = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Emergency deletion request"]');
		const resolve = buttonNamed("Resolve request", parent);
		// A browser drops the focus of a button that is disabled; jsdom does not.
		resolve.focus();
		parent.querySelector("form")!.addEventListener("submit", () => resolve.blur());
		resolve.click();
		const question = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		buttonNamed("Cancel", question).click();
		expect(parent.contains(document.activeElement)).toBe(true);
		await vi.waitFor(() => expect(parent.textContent).toContain("Resolution cancelled."));
		expect(document.activeElement).toBe(resolve);
		expect(writes).toEqual([]);
	});
});
