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

function report(participantId: string, pioneerStatus: string | undefined, hours: number | null) {
	return {
		id: null,
		participantId,
		groupId: 1,
		participant: { firstName: participantId, lastName: "Example" },
		...(pioneerStatus === undefined ? {} : { pioneerStatus }),
		month: 7,
		year: 2030,
		ministry: hours !== null,
		bibleStudies: 0,
		hours,
		pioneerAux: false,
		remarks: null,
		submittedBy: null,
	};
}

function startFieldService() {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="field-service"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "field-service",
			locale: "en_ZA",
			caps: { clm_manage_field_service: true },
			user: { id: 7, displayName: "Test Secretary" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});
	vi.stubGlobal("fetch", vi.fn(async (request: string | URL | Request) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const path = new URL(rawUrl).pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		if (path === "ui-preferences") return response({ siteDate: "2030-08-03" });
		if (path === "groups") return response({ groups: [{ id: 1, label: "North", active: true }] });
		if (path === "field-service") {
			return response({
				reports: [
					report("publisher", "none", null),
					report("pioneer", "regular", null),
					report("recorded", "none", 3),
					report("older-plugin", undefined, null),
				],
			});
		}
		throw new Error(`Unexpected request: ${rawUrl}`);
	}));
	window.eval(adminScript);
}

const hours = (index: number) => document.querySelector(`input[name="r${index}_hours"]`) as HTMLInputElement;

describe("field-service hours", () => {
	afterEach(() => {
		vi.unstubAllGlobals();
		document.body.innerHTML = "";
	});

	it("offers Hours only to pioneers, or once P/AP is ticked, and keeps recorded hours", async () => {
		startFieldService();
		await vi.waitFor(() => expect(hours(3)).not.toBeNull());

		expect(hours(0).hidden).toBe(true);
		expect(hours(1).hidden).toBe(false);
		// Hours already recorded stay visible, and a row without a status keeps the box.
		expect(hours(2).hidden).toBe(false);
		expect(hours(3).hidden).toBe(false);

		const auxiliary = document.querySelector('input[name="r0_pioneerAux"]') as HTMLInputElement;
		auxiliary.checked = true;
		auxiliary.dispatchEvent(new Event("change", { bubbles: true }));
		expect(hours(0).hidden).toBe(false);
		auxiliary.checked = false;
		auxiliary.dispatchEvent(new Event("change", { bubbles: true }));
		expect(hours(0).hidden).toBe(true);
	});
});
