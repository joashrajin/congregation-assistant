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

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("participant publisher status", () => {
	it("bulk marks only the selected participants unbaptized and explains the export marker", async () => {
		document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="participants"></div>';
		let participants = [
			{ id: "person-1", groupId: 1, firstName: "Ada", lastName: "Example", active: true, isBaptized: true, rating: 3, recommendationPercentage: 100 },
			{ id: "person-2", groupId: 1, firstName: "Grace", lastName: "Example", active: true, isBaptized: true, rating: 3, recommendationPercentage: 100 },
		];
		const bulkBodies: Array<Record<string, unknown>> = [];
		Object.assign(window, {
			CLM_OVERSEER: {
				restRoot: "https://example.test/wp-json/clm/v1/",
				nonce: "test-nonce",
				module: "participants",
				locale: "en_ZA",
				caps: { clm_manage_group_members: true },
				user: { id: 7, displayName: "Test Overseer" },
				congregationProfile: {},
				congregationProfileReadable: true,
			},
		});
		vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request, init: RequestInit = {}) => {
			const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
			const url = new URL(rawUrl);
			const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
			const method = String(init.method || "GET").toUpperCase();
			if (path === "participants" && method === "GET") return response({ participants });
			if (path === "me" && method === "GET") return response({ groups: [{ id: 1, label: "North", active: true }] });
			if (path === "participants/bulk" && method === "POST") {
				const body = JSON.parse(String(init.body || "{}")) as Record<string, unknown>;
				bulkBodies.push(body);
				const ids = new Set(body.ids as string[]);
				participants = participants.map((participant) => ids.has(participant.id)
					? { ...participant, ...(body.patch as Record<string, unknown>) }
					: participant);
				return response({ updated: ids.size });
			}
			throw new Error(`Unexpected request: ${method} ${rawUrl}`);
		}));

		window.eval(adminScript);
		const mount = document.querySelector<HTMLElement>("#clm-overseer-app") as HTMLElement;
		await vi.waitFor(() => expect(mount.querySelectorAll(".clm-participant-table tbody tr")).toHaveLength(2));
		(mount.querySelector<HTMLInputElement>('input[aria-label="Select Ada Example"]') as HTMLInputElement).click();
		const action = mount.querySelector<HTMLSelectElement>('select[name="participantBulkAction"]') as HTMLSelectElement;
		action.value = "unbaptized";
		action.dispatchEvent(new Event("change", { bubbles: true }));
		buttonNamed("Apply", mount).click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		const confirmDialog = document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!;
		expect(confirmDialog.textContent).toContain("marked UBP on the group-list export");
		buttonNamed("Apply change", confirmDialog).click();

		await vi.waitFor(() => expect(bulkBodies).toHaveLength(1));
		expect(bulkBodies[0]).toEqual({
			ids: ["person-1"],
			operation: "update",
			patch: { isBaptized: false },
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("1 participant updated."));
		const rows = mount.querySelectorAll(".clm-participant-table tbody tr");
		expect(rows[0].textContent).toContain("Unbaptized");
		expect(rows[1].textContent).toContain("Baptized");
	});
});
