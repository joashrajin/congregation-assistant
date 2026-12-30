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

async function waitForElement<T extends Element>(selector: string, root: ParentNode = document): Promise<T> {
	await vi.waitFor(() => expect(root.querySelector(selector)).not.toBeNull());
	return root.querySelector(selector) as T;
}

function buttonNamed(name: string, root: ParentNode = document): HTMLButtonElement {
	const match = [...root.querySelectorAll("button")].find((button) => button.textContent?.trim() === name);
	if (!match) throw new Error(`Button not found: ${name}`);
	return match as HTMLButtonElement;
}

function monthLabel(key: string): string {
	return ({
		"2026-06": "June 2026",
		"2026-07": "July 2026",
		"2026-08": "August 2026",
		"2026-09": "September 2026",
	} as Record<string, string>)[key] || key;
}

async function startSchedule(
	archivedMonths: string[],
	monthResponses: Array<string[] | Error> = [["2026-08", "2026-09"]],
): Promise<{
	mount: HTMLElement;
	comparisonRequests: URL[];
}> {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="schedule"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "schedule",
			locale: "en_ZA",
			caps: { clm_manage_meeting_program: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: {},
			congregationProfileReadable: true,
		},
	});

	const comparisonRequests: URL[] = [];
	let monthRequestIndex = 0;
	const fetchMock = vi.fn(async (request: string | URL | Request, options: RequestInit = {}) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(options.method || "GET").toUpperCase();
		if (path === "ui-preferences") {
			return response({ siteDate: "2026-09-15", scheduleArchivedMonths: archivedMonths });
		}
		if (path === "groups" || path === "events") return response([]);
		if (path === "schedule/months") {
			const configuredResponse = monthResponses[Math.min(monthRequestIndex, monthResponses.length - 1)];
			monthRequestIndex += 1;
			if (configuredResponse instanceof Error) throw configuredResponse;
			return response({ months: configuredResponse });
		}
		if (path === "weeks" && method === "GET") return response([]);
		if (path === "schedule/revisions" && method === "GET") {
			return response({ assignmentCount: 0, stateToken: "schedule-state", revisions: [] });
		}
		if (path === "schedule/compare" && method === "GET") {
			comparisonRequests.push(url);
			const left = String(url.searchParams.get("left") || "");
			const right = String(url.searchParams.get("right") || "");
			return response({
				left: { key: left, label: monthLabel(left), archived: archivedMonths.includes(left) },
				right: { key: right, label: monthLabel(right), archived: archivedMonths.includes(right) },
				participants: [],
			});
		}
		throw new Error(`Unexpected request: ${method} ${url.href}`);
	});
	vi.stubGlobal("fetch", fetchMock);

	window.eval(adminScript);
	const mount = await waitForElement<HTMLElement>("#clm-overseer-app");
	await vi.waitFor(() => expect(buttonNamed("Compare months", mount)).toBeTruthy());
	return { mount, comparisonRequests };
}

async function openComparison(mount: HTMLElement): Promise<{
	left: HTMLSelectElement;
	right: HTMLSelectElement;
}> {
	buttonNamed("Compare months", mount).click();
	const left = await waitForElement<HTMLSelectElement>('select[name="scheduleCompareLeft"]', mount);
	const right = await waitForElement<HTMLSelectElement>('select[name="scheduleCompareRight"]', mount);
	return { left, right };
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("meeting schedule month comparison", () => {
	it("compares two loaded active months before either month is archived", async () => {
		const { mount, comparisonRequests } = await startSchedule([]);
		const { left, right } = await openComparison(mount);

		expect(left.value).toBe("2026-08");
		expect(right.value).toBe("2026-09");
		await vi.waitFor(() => expect(comparisonRequests).toHaveLength(1));
		expect(comparisonRequests[0].searchParams.get("left")).toBe("2026-08");
		expect(comparisonRequests[0].searchParams.get("right")).toBe("2026-09");
	});

	it("keeps an unarchived August alongside older archives while September is open", async () => {
		const { mount } = await startSchedule(["2026-06", "2026-07"]);
		const { left, right } = await openComparison(mount);

		expect([...left.options].map((option) => option.textContent)).toEqual([
			"June 2026 (archived)",
			"July 2026 (archived)",
			"August 2026 (active)",
		]);
		expect([...right.options].map((option) => option.textContent)).toEqual([
			"June 2026 (archived)",
			"July 2026 (archived)",
			"September 2026 (active)",
		]);
	});

	it("keeps loaded active months available when a later refresh fails", async () => {
		const { mount } = await startSchedule([], [
			["2026-08", "2026-09"],
			new Error("Month index temporarily unavailable"),
		]);
		const { left, right } = await openComparison(mount);

		expect(left.value).toBe("2026-08");
		expect(right.value).toBe("2026-09");
		expect(buttonNamed("Close comparison", mount)).toBeTruthy();
		expect(buttonNamed("Try loading comparison months again", mount)).toBeTruthy();
	});

	it("restores focus after comparison month retries", async () => {
		const { mount } = await startSchedule([], [
			["2026-08", "2026-09"],
			new Error("Month index temporarily unavailable"),
			new Error("Month index still unavailable"),
			["2026-08", "2026-09"],
		]);
		await openComparison(mount);

		let retry = buttonNamed("Try loading comparison months again", mount);
		retry.focus();
		retry.click();
		await vi.waitFor(() => {
			const replacement = buttonNamed("Try loading comparison months again", mount);
			expect(replacement).not.toBe(retry);
			expect(document.activeElement).toBe(replacement);
		});

		retry = buttonNamed("Try loading comparison months again", mount);
		retry.click();
		await vi.waitFor(() => {
			expect(document.activeElement).toBe(buttonNamed("Close comparison", mount));
		});
	});
});
