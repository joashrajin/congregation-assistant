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

function startTalksView(options: {
	failFirstExport?: boolean;
	/** Holds the list that is loaded after a talk was deleted until the test lets it through. */
	reloadGate?: Promise<void>;
} = {}): HTMLElement {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="talks"></div>';
	const talk = {
		id: "talk-1",
		date: "2030-04-07",
		talkNumber: 12,
		title: "A public talk",
		isLocal: true,
		speakerParticipantId: "speaker-1",
		speakerName: "Speaker One",
		speakerCongregation: "",
		songNumber: null,
		hasMedia: false,
		mediaNotes: "",
		hospitality: false,
		chairmanParticipantId: null,
		watchtowerReaderParticipantId: null,
		status: "confirmed",
		rowVersion: 7,
		hospitalityGroupIds: [],
		hospitalityGroups: [],
	};
	const candidates = {
		localSpeakers: [
			{ id: "speaker-1", firstName: "Speaker", lastName: "One", groupLabel: "North" },
		],
		sundayChairmen: [],
		watchtowerReaders: [],
		hospitalityGroups: [],
	};
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "talks",
			locale: "en_ZA",
			caps: { clm_manage_public_talks: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { weekendMeetingDay: "sunday", midweekMeetingDay: "thursday" },
			congregationProfileReadable: true,
		},
	});

	vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {});

	let groupsCalls = 0;
	let deleted = false;

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		if (path === "talks" && method === "GET") {
			if (deleted && options.reloadGate) await options.reloadGate;
			return response({ talks: [talk] });
		}
		if (path === "talks/talk-1" && method === "DELETE") {
			deleted = true;
			return response({ deleted: true });
		}
		if (path === "talks/talk-1" && method === "GET") return response(talk);
		if (path === "talk-assignment-candidates" && method === "GET") return response(candidates);
		if (path === "groups" && method === "GET") {
			groupsCalls += 1;
			if (options.failFirstExport && groupsCalls === 1) {
				return response({ groups: [] });
			}
			return response({ groups: [{ id: 1, label: "North", active: true }] });
		}
		if (path === "exports/authorize" && method === "POST") {
			return response({
				actionUrl: "https://example.test/wp-admin/admin-post.php",
				fields: {
					action: "clm_export",
					export_type: "talks-schedule-pdf",
					_wpnonce: "export-nonce",
				},
			});
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));

	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

function startPrivacyNoticeView(): HTMLElement {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="privacy-notice"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "privacy-notice",
			locale: "en_ZA",
			caps: { clm_manage_group_members: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	let currentNotice = {
		enabled: false,
		text: "Congregation privacy notice text.",
		buttonLabel: "I have read and understand",
		revision: 1,
	};

	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || "GET").toUpperCase();
		if (path === "privacy-notice" && method === "GET") {
			return response({
				canSave: true,
				textMax: 4000,
				labelMax: 80,
				notice: currentNotice,
				counts: { read: 0, notRead: 0, total: 0 },
				publishers: [],
			});
		}
		if (path === "privacy-notice" && method === "PUT") {
			const body = JSON.parse(String(init?.body || "{}"));
			currentNotice = {
				enabled: Boolean(body.enabled),
				text: String(body.text || ""),
				buttonLabel: String(body.buttonLabel || "I have read and understand"),
				revision: body.askAgain ? currentNotice.revision + 1 : currentNotice.revision,
			};
			return response({
				canSave: true,
				textMax: 4000,
				labelMax: 80,
				notice: currentNotice,
				counts: { read: 0, notRead: 0, total: 0 },
				publishers: [],
			});
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	}));

	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

afterEach(() => {
	vi.useRealTimers();
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

const ownNotices = (mount: HTMLElement): HTMLElement[] => [...mount.querySelectorAll<HTMLElement>('[data-clm-notice="true"]')];
const noticeTypes = (mount: HTMLElement): string[] => ownNotices(mount).map((banner) => String(banner.getAttribute("data-clm-notice-type")));

async function savePrivacyNotice(mount: HTMLElement): Promise<HTMLElement> {
	buttonNamed("Save", mount).click();
	return waitForElement<HTMLElement>('[data-clm-notice-type="success"]', mount);
}

async function exportTalks(mount: HTMLElement, previous: HTMLElement | null = null): Promise<HTMLElement> {
	buttonNamed("Export PDF schedule", mount).click();
	const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Export public talk schedule"]');
	buttonNamed("Prepare download", dialog).click();
	await vi.waitFor(() => {
		const latest = mount.querySelector('[data-clm-notice-type="success"]');
		expect(latest).not.toBeNull();
		expect(latest).not.toBe(previous);
	});
	return mount.querySelector<HTMLElement>('[data-clm-notice-type="success"]')!;
}

async function deleteTalk(mount: HTMLElement): Promise<HTMLElement> {
	buttonNamed("Delete", mount).click();
	const dialog = await waitForElement<HTMLElement>(".clm-dialog.clm-dialog-confirm");
	buttonNamed("Delete talk", dialog).click();
	return waitForElement<HTMLElement>('[data-clm-notice-type="success"]', mount);
}

describe("WordPress console messages", () => {
	it("keeps a success message when the action draws the screen again straight after it", async () => {
		const mount = startTalksView();
		await vi.waitFor(() => expect(buttonNamed("Delete", mount)).toBeTruthy());
		const oldDelete = buttonNamed("Delete", mount);
		const announcer = document.querySelector<HTMLElement>("#clm-overseer-announcer")!;
		const spoken: string[] = [];
		const listener = new MutationObserver(() => {
			const text = String(announcer.textContent).trim();
			if (text) spoken.push(text);
		});
		listener.observe(announcer, { childList: true, characterData: true, subtree: true });

		// Deleting a talk shows "Public talk deleted." and then loads the list again.
		const banner = await deleteTalk(mount);
		await vi.waitFor(() => {
			expect(mount.querySelector(".clm-loading")).toBeNull();
			expect(buttonNamed("Delete", mount)).not.toBe(oldDelete);
		});

		expect(mount.firstElementChild).toBe(banner);
		expect(ownNotices(mount)).toEqual([banner]);
		expect(banner.textContent).toContain("Public talk deleted.");
		// It is the same banner, spoken once, and the announcer still says what is on screen.
		await vi.waitFor(() => expect(announcer.textContent).toBe("Public talk deleted."));
		await new Promise((done) => setTimeout(done, 5));
		listener.disconnect();
		expect(spoken.filter((text) => text === "Public talk deleted.")).toHaveLength(1);
		expect(announcer.textContent).toBe("Public talk deleted.");

		// Dismissing it still takes it away for good, also across the next screen.
		banner.querySelector<HTMLButtonElement>("button.notice-dismiss")!.click();
		expect(ownNotices(mount)).toEqual([]);
		expect(announcer.textContent).toBe("");
		buttonNamed("Import CSV", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Back to talks", mount)).toBeTruthy());
		expect(ownNotices(mount)).toEqual([]);
	});

	it("shows the message while the screen is loading, and drops it when another screen is opened afterwards", async () => {
		let release!: () => void;
		const reloadGate = new Promise<void>((resolve) => {
			release = resolve;
		});
		const mount = startTalksView({ reloadGate });
		await vi.waitFor(() => expect(buttonNamed("Delete", mount)).toBeTruthy());

		const banner = await deleteTalk(mount);
		await waitForElement<HTMLElement>(".clm-loading", mount);
		expect(mount.firstElementChild).toBe(banner);

		// A key pressed while the list is still loading does not lose the result.
		document.body.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", bubbles: true }));
		release();
		await vi.waitFor(() => expect(buttonNamed("Delete", mount)).toBeTruthy());
		expect(mount.firstElementChild).toBe(banner);
		expect(ownNotices(mount)).toEqual([banner]);

		// Opening another screen afterwards is a new action: the message does not follow.
		buttonNamed("Import CSV", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Back to talks", mount)).toBeTruthy());
		expect(ownNotices(mount)).toEqual([]);

		// Nor does it come back when the first screen is loaded again.
		buttonNamed("Back to talks", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Delete", mount)).toBeTruthy());
		expect(ownNotices(mount)).toEqual([]);
	});

	it("does not carry an error or a warning into the next screen", async () => {
		const mount = startTalksView({ failFirstExport: true });
		await vi.waitFor(() => expect(buttonNamed("Export PDF schedule", mount)).toBeTruthy());
		buttonNamed("Export PDF schedule", mount).click();
		await waitForElement<HTMLElement>('[data-clm-notice-type="error"]', mount);

		buttonNamed("Import CSV", mount).click();
		await vi.waitFor(() => expect(buttonNamed("Back to talks", mount)).toBeTruthy());
		expect(ownNotices(mount)).toEqual([]);
	});

	it("keeps a success message until it is dismissed, however long that takes", async () => {
		const mount = startPrivacyNoticeView();
		await vi.waitFor(() => expect(buttonNamed("Save", mount)).toBeTruthy());

		vi.useFakeTimers();
		const banner = await savePrivacyNotice(mount);
		expect(banner.textContent).toContain("Privacy notice saved.");
		// The old six-second timer waited while the message had the focus, so move the focus away.
		banner.blur();
		expect(document.activeElement).not.toBe(banner);

		await vi.advanceTimersByTimeAsync(60_000);
		expect(mount.contains(banner)).toBe(true);

		banner.querySelector<HTMLButtonElement>("button.notice-dismiss")!.click();
		expect(mount.contains(banner)).toBe(false);
	});

	it("removes an earlier success message when an error follows on the same view", async () => {
		const mount = startPrivacyNoticeView();
		await vi.waitFor(() => expect(buttonNamed("Save", mount)).toBeTruthy());
		const saved = await savePrivacyNotice(mount);

		// Switching the notice on with no text is refused without redrawing the page.
		mount.querySelector<HTMLTextAreaElement>('textarea[name="text"]')!.value = "";
		mount.querySelector<HTMLInputElement>('input[name="enabled"]')!.checked = true;
		buttonNamed("Save", mount).click();
		const error = await waitForElement<HTMLElement>('[data-clm-notice-type="error"]', mount);

		expect(error.textContent).toContain("Write the notice before you switch it on.");
		expect(mount.contains(saved)).toBe(false);
		expect(noticeTypes(mount)).toEqual(["error"]);
	});

	it("replaces an earlier success message with a newer one, and keeps earlier errors and warnings", async () => {
		const mount = startTalksView({ failFirstExport: true });
		await vi.waitFor(() => expect(buttonNamed("Export PDF schedule", mount)).toBeTruthy());

		// A callout that is part of a view is never touched.
		const unrelated = document.createElement("div");
		unrelated.className = "notice notice-info inline";
		mount.append(unrelated);

		buttonNamed("Export PDF schedule", mount).click();
		const error = await waitForElement<HTMLElement>('[data-clm-notice-type="error"]', mount);

		const first = await exportTalks(mount);
		expect(noticeTypes(mount)).toEqual(["success", "error"]);

		const second = await exportTalks(mount, first);
		expect(mount.contains(first)).toBe(false);
		expect(noticeTypes(mount)).toEqual(["success", "error"]);

		// A warning takes the place of the success message too.
		buttonNamed("Edit", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		dialog.querySelector<HTMLInputElement>('input[name="date"]')!.value = "";
		buttonNamed("Refresh assignment choices", dialog).click();
		const warning = await waitForElement<HTMLElement>('[data-clm-notice-type="warning"]', mount);
		expect(mount.contains(second)).toBe(false);
		expect(noticeTypes(mount)).toEqual(["warning", "error"]);
		buttonNamed("Cancel", dialog).click();

		// A later success message leaves the warning and the error where they are.
		await exportTalks(mount);
		expect(noticeTypes(mount)).toEqual(["success", "warning", "error"]);
		expect(mount.contains(warning)).toBe(true);
		expect(mount.contains(error)).toBe(true);
		expect(mount.contains(unrelated)).toBe(true);
	});

	it("speaks through the announcer only the message that is on screen", async () => {
		const mount = startTalksView();
		await vi.waitFor(() => expect(buttonNamed("Export PDF schedule", mount)).toBeTruthy());
		const announcer = document.querySelector<HTMLElement>("#clm-overseer-announcer")!;
		const bannerText = (banner: HTMLElement): string => String(banner.querySelector("p")?.textContent).trim();

		// A message that does not take the focus is spoken by the announcer, not by its banner.
		const first = await exportTalks(mount);
		expect(first.hasAttribute("role")).toBe(false);
		expect(first.hasAttribute("aria-live")).toBe(false);
		await vi.waitFor(() => expect(announcer.textContent).toBe(bannerText(first)));

		// The message that replaces it is spoken once, in its place.
		const second = await exportTalks(mount, first);
		await vi.waitFor(() => expect(announcer.textContent).toBe(bannerText(second)));

		// A warning that replaces it is what the announcer says next.
		buttonNamed("Edit", mount).click();
		const dialog = await waitForElement<HTMLElement>('.clm-dialog[aria-label="Edit public talk"]');
		dialog.querySelector<HTMLInputElement>('input[name="date"]')!.value = "";
		buttonNamed("Refresh assignment choices", dialog).click();
		const warning = await waitForElement<HTMLElement>('[data-clm-notice-type="warning"]', mount);
		expect(mount.contains(second)).toBe(false);
		await vi.waitFor(() => expect(announcer.textContent).toBe(bannerText(warning)));

		// Dismissing a message takes its words out of the announcer as well.
		warning.querySelector<HTMLButtonElement>("button.notice-dismiss")!.click();
		expect(mount.contains(warning)).toBe(false);
		await new Promise((done) => setTimeout(done, 5));
		expect(announcer.textContent).toBe("");
	});
});
