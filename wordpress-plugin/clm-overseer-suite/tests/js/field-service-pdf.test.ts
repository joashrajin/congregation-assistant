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

type AuthorizeBody = { type: string; groupId: number | null; month: number; year: number };

async function startFieldServiceView(caps: Record<string, boolean>): Promise<{
	mount: HTMLElement;
	authorizeBodies: AuthorizeBody[];
	submitted: FormData[];
}> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="field-service"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "field-service",
			locale: "en_ZA",
			caps,
			user: { id: 7, displayName: "Test Overseer" },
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
		if (path === "ui-preferences" && method === "GET") return response({ siteDate: "2026-09-15" });
		if (path === "groups" && method === "GET") {
			return response({ groups: [{ id: 3, label: "Group 3", active: true }, { id: 4, label: "Group 4", active: true }, { id: 9, label: "Retired", active: false }] });
		}
		if (path === "field-service" && method === "GET") {
			return response({ reports: [{ id: "r1", participantId: "p1", groupId: 3, participant: { firstName: "A", lastName: "B" }, month: 9, year: 2026, ministry: true, bibleStudies: 1, hours: null, pioneerAux: false, remarks: null }] });
		}
		if (path === "exports/authorize" && method === "POST") {
			const body = JSON.parse(String(init.body || "{}")) as AuthorizeBody;
			authorizeBodies.push(body);
			return response({
				actionUrl: "https://example.test/wp-admin/admin-post.php",
				method: "POST",
				fields: { action: "clm_export", export_type: body.type, _wpnonce: "abc", group_id: body.groupId === null ? "" : String(body.groupId), month: String(body.month), year: String(body.year) },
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
	await vi.waitFor(() => {
		expect(mount.querySelectorAll('input[name$="_participantId"]')).toHaveLength(1);
	});
	return { mount, authorizeBodies, submitted };
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("field-service report PDF download", () => {
	it("offers the PDF to anyone who manages field service, without the export capability", async () => {
		const { mount } = await startFieldServiceView({ clm_manage_field_service: true });

		expect(buttonNamed("Download PDF", mount)).toBeTruthy();
		expect([...mount.querySelectorAll("button")].some((button) => button.textContent?.trim() === "Export XLSX")).toBe(false);
	});

	it("asks for every authorized group by default and posts a null group", async () => {
		const { mount, authorizeBodies, submitted } = await startFieldServiceView({ clm_manage_field_service: true });

		buttonNamed("Download PDF", mount).click();
		const dialog = document.querySelector("dialog, [role='dialog']") as HTMLElement;
		const group = dialog.querySelector<HTMLSelectElement>('select[name="groupId"]') as HTMLSelectElement;
		expect([...group.options].map((option) => option.textContent)).toEqual([
			"All authorized groups (one page each)", "Group 3", "Group 4",
		]);
		expect(group.value).toBe("");
		expect(dialog.querySelector<HTMLSelectElement>('select[name="month"]')?.value).toBe("9");
		expect(dialog.querySelector<HTMLInputElement>('input[name="year"]')?.value).toBe("2026");

		buttonNamed("Prepare download", dialog).click();
		await vi.waitFor(() => expect(submitted).toHaveLength(1));

		expect(authorizeBodies).toEqual([{ type: "field-service-sheets-pdf", groupId: null, month: 9, year: 2026 }]);
		expect(submitted[0].get("export_type")).toBe("field-service-sheets-pdf");
		expect(submitted[0].get("group_id")).toBe("");
		expect(submitted[0].get("_wpnonce")).toBe("abc");
	});

	it("says to send this PDF to the secretary, not to store it in an encrypted location", async () => {
		const { mount, submitted } = await startFieldServiceView({ clm_manage_field_service: true });

		buttonNamed("Download PDF", mount).click();
		const dialog = document.querySelector("dialog, [role='dialog']") as HTMLElement;
		buttonNamed("Prepare download", dialog).click();
		await vi.waitFor(() => expect(submitted).toHaveLength(1));

		expect(document.body.textContent).toContain("Send it only to the secretary");
		expect(document.body.textContent).not.toContain("Store it only in an approved encrypted location");
	});

	it("posts the selected group and period for a single-group sheet", async () => {
		const { mount, authorizeBodies } = await startFieldServiceView({ clm_manage_field_service: true });

		buttonNamed("Download PDF", mount).click();
		const dialog = document.querySelector("dialog, [role='dialog']") as HTMLElement;
		const group = dialog.querySelector<HTMLSelectElement>('select[name="groupId"]') as HTMLSelectElement;
		group.value = "4";
		const month = dialog.querySelector<HTMLSelectElement>('select[name="month"]') as HTMLSelectElement;
		month.value = "8";
		buttonNamed("Prepare download", dialog).click();

		await vi.waitFor(() => expect(authorizeBodies).toHaveLength(1));
		expect(authorizeBodies[0]).toEqual({ type: "field-service-sheets-pdf", groupId: 4, month: 8, year: 2026 });
	});
});
