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

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")]
		.find((button) => button.textContent?.trim() === name);
	if (!match) throw new Error(`Button not found: ${name}`);
	return match as HTMLButtonElement;
}

type AuthorizeBody = { type: string; groupId: number; month: number; year: number; months: number };

async function startTalksView(talks: Record<string, unknown>[] = []): Promise<{ mount: HTMLElement; authorizeBodies: AuthorizeBody[]; submitted: FormData[] }> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="talks"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "talks",
			locale: "en_ZA",
			caps: { clm_manage_public_talks: true },
			user: { id: 7, displayName: "Talk Coordinator" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});
	const authorizeBodies: AuthorizeBody[] = [];
	const submitted: FormData[] = [];
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init.method || "GET").toUpperCase();
		if (path === "ui-preferences" && method === "GET") return response({ siteDate: "2026-11-14" });
		if (path === "talks" && method === "GET") return response({ talks });
		if (path === "groups" && method === "GET") {
			return response({ groups: [{ id: 9, label: "Retired", active: false }, { id: 3, label: "Group 3", active: true }, { id: 4, label: "Group 4", active: true }] });
		}
		if (path === "exports/authorize" && method === "POST") {
			const body = JSON.parse(String(init.body || "{}")) as AuthorizeBody;
			authorizeBodies.push(body);
			return response({
				actionUrl: "https://example.test/wp-admin/admin-post.php",
				method: "POST",
				fields: { action: "clm_export", export_type: body.type, _wpnonce: "abc", group_id: String(body.groupId), month: String(body.month), year: String(body.year), months: String(body.months) },
			});
		}
		throw new Error(`Unexpected request: ${method} ${url.href}`);
	}));
	// jsdom does not implement form submission; record what the page would have posted.
	vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(function (this: HTMLFormElement) {
		submitted.push(new FormData(this));
	});
	window.eval(adminScript);
	const mount = document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
	await vi.waitFor(() => expect(buttonNamed("Export PDF schedule", mount)).toBeTruthy());
	return { mount, authorizeBodies, submitted };
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("the public talks list", () => {
	it("marks a talk whose weekend meeting an event cancels", async () => {
		const talk = { id: "talk-1", date: "2026-11-22", talkNumber: 12, title: "A Hope for the Future", speakerName: "Vic Visitor", isLocal: false, status: "confirmed" };
		const { mount } = await startTalksView([
			{ ...talk, weekendCancelled: true },
			{ ...talk, id: "talk-2", date: "2026-11-29", weekendCancelled: false },
			{ ...talk, id: "talk-3", date: "2026-12-06", weekendCancelled: true, status: "cancelled" },
		]);
		const marked = [...mount.querySelectorAll("tbody tr")].map((row) => row.textContent?.includes("Weekend meeting cancelled"));
		expect(marked).toEqual([true, false, false]);
	});
});

describe("public talk schedule export", () => {
	it("starts from a chosen month for 1, 2 or 3 months, no longer the next 1, 3 or 6", async () => {
		const { mount } = await startTalksView();
		const now = new Date();

		buttonNamed("Export PDF schedule", mount).click();
		const dialog = await vi.waitFor(() => {
			const open = document.querySelector("dialog, [role='dialog']") as HTMLElement | null;
			if (!open?.querySelector('select[name="months"]')) throw new Error("The export dialog is not open yet.");
			return open;
		});

		expect(dialog.querySelector<HTMLSelectElement>('select[name="month"]')?.value).toBe(String(now.getMonth() + 1));
		expect(dialog.querySelector<HTMLInputElement>('input[name="year"]')?.value).toBe(String(now.getFullYear()));
		const months = dialog.querySelector<HTMLSelectElement>('select[name="months"]') as HTMLSelectElement;
		expect([...months.options].map((option) => [option.value, option.textContent])).toEqual([
			["1", "1 month"], ["2", "2 months"], ["3", "3 months"],
		]);
		expect(months.value).toBe("1");
		expect(dialog.textContent).not.toContain("Next 6 months");
		expect(dialog.querySelector('select[name="type"], select[name="groupId"]')).toBeNull();
	});

	it("asks for the months chosen, bound to an active group, and posts them", async () => {
		const { mount, authorizeBodies, submitted } = await startTalksView();

		buttonNamed("Export PDF schedule", mount).click();
		const dialog = await vi.waitFor(() => {
			const open = document.querySelector("dialog, [role='dialog']") as HTMLElement | null;
			if (!open?.querySelector('select[name="months"]')) throw new Error("The export dialog is not open yet.");
			return open;
		});
		(dialog.querySelector('select[name="month"]') as HTMLSelectElement).value = "12";
		(dialog.querySelector('input[name="year"]') as HTMLInputElement).value = "2026";
		(dialog.querySelector('select[name="months"]') as HTMLSelectElement).value = "3";
		buttonNamed("Prepare download", dialog).click();
		await vi.waitFor(() => expect(submitted).toHaveLength(1));

		expect(authorizeBodies).toEqual([{ type: "public-talks-pdf", groupId: 3, month: 12, year: 2026, months: 3 }]);
		expect(submitted[0].get("export_type")).toBe("public-talks-pdf");
		expect(submitted[0].get("months")).toBe("3");
		expect(submitted[0].get("month")).toBe("12");
		expect(document.body.textContent).toContain("The PDF download has started.");
	});
});
