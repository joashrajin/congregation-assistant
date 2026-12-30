import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";

const adminScript = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin-app.js"),
	"utf8",
);
const adminStyles = readFileSync(
	resolve(process.cwd(), "wordpress-plugin/clm-overseer-suite/assets/admin.css"),
	"utf8",
);

const response = (data: unknown, status = 200): Response => ({
	ok: status >= 200 && status < 300,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

type CanvasStroke = { strokeStyle: string; points: Array<{ x: number; y: number }> };

function canvasContext(strokes?: CanvasStroke[], onDrawImage?: (source: unknown) => void): CanvasRenderingContext2D {
	let currentPath: Array<{ x: number; y: number }> = [];
	const context = {
		beginPath: vi.fn(() => { currentPath = []; }), closePath: vi.fn(),
		moveTo: vi.fn((x: number, y: number) => { currentPath.push({ x, y }); }),
		lineTo: vi.fn((x: number, y: number) => { currentPath.push({ x, y }); }),
		fill: vi.fn(), stroke: vi.fn(), fillRect: vi.fn(), clearRect: vi.fn(),
		drawImage: vi.fn((source: unknown) => { onDrawImage?.(source); }), save: vi.fn(), restore: vi.fn(), setLineDash: vi.fn(),
		translate: vi.fn(), rotate: vi.fn(), fillText: vi.fn(),
		measureText: vi.fn(() => ({ width: 42 } as TextMetrics)),
		globalCompositeOperation: "source-over",
		fillStyle: "#000", strokeStyle: "#000", lineWidth: 1, lineJoin: "miter",
		font: "10px sans-serif", textAlign: "start", textBaseline: "alphabetic",
	} as unknown as CanvasRenderingContext2D;
	context.stroke = vi.fn(() => {
		strokes?.push({ strokeStyle: String(context.strokeStyle), points: currentPath.map((point) => ({ ...point })) });
	});
	if (strokes) context.clearRect = vi.fn(() => { strokes.length = 0; });
	return context;
}

function progressStat(mount: HTMLElement, label: string): string {
	const card = [...mount.querySelectorAll<HTMLElement>(".clm-territory-progress-stats .clm-card")]
		.find((candidate) => candidate.querySelector(".clm-muted")?.textContent === label);
	return card?.querySelector(".clm-stat")?.textContent || "";
}

function literalNullTextNodes(root: Node): Text[] {
	const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
	const matches: Text[] = [];
	for (let current = walker.nextNode(); current; current = walker.nextNode()) {
		if (current.textContent?.trim() === "null") matches.push(current as Text);
	}
	return matches;
}

type CycleStatus = "in_progress" | "completed" | "cancelled";

type ProgressViewOptions = {
	current?: boolean;
	progressGate?: Promise<void>;
	progressTransition?: { status?: CycleStatus; current?: boolean };
	additionalCycles?: Array<Record<string, unknown>>;
	pagedHistory?: boolean;
	historyPageLimit?: number;
	historyTotal?: number;
	summaryRoadCount?: number;
	sourceBound?: boolean;
	detailGate?: Promise<void>;
	refreshFailureAfterMutation?: boolean;
	additionalRoads?: Array<Record<string, unknown>>;
	initialRoads?: Array<Record<string, unknown>>;
	sourceChanged?: boolean;
	sourceRefresh?: Record<string, unknown>;
	refreshedRoads?: Array<Record<string, unknown>>;
	refreshSourceGate?: Promise<void>;
	initialWorked?: boolean;
	initialPartial?: boolean;
	sourceRefreshAfterProgress?: Record<string, unknown> | null;
	refreshSourceConflictOnce?: boolean;
	refreshSourceReloadFailureOnce?: boolean;
	refreshSourceFailure?: { status: number; code: string; message: string };
	sourceRotation?: number;
	omitSource?: boolean;
	mapTileUrl?: string;
	onDrawImage?: (source: unknown) => void;
};

function startProgressView(initialStatus: CycleStatus = "in_progress", options: ProgressViewOptions = {}) {
	document.body.innerHTML = '<div id="clm-overseer-app" data-module="territory-progress"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "territory-progress",
			locale: "en_ZA",
			caps: { clm_manage_territories: true },
			user: { id: 7, displayName: "Test Overseer" },
			territoryMap: options.mapTileUrl ? { tileUrl: options.mapTileUrl } : {},
		},
	});
	const revision = "a".repeat(64);
	const roadA = `road_${"a".repeat(40)}`;
	const roadB = `road_${"b".repeat(40)}`;
	const defaultRoads = [
		{ id: roadA, osmWayId: "101", name: "Alpha Road", points: [{ lat: -29.785, lng: 10.855 }, { lat: -29.775, lng: 10.865 }] },
		{ id: roadB, osmWayId: "102", name: "Beta Road", points: [{ lat: -29.785, lng: 10.865 }, { lat: -29.775, lng: 10.855 }] },
		...(options.additionalRoads || []),
	];
	const initialRoads = options.initialRoads || defaultRoads;
	let activeRoads = initialRoads;
	let activeRevision = revision;
	let sourceChanged = options.sourceChanged === true;
	let sourceRefresh = options.sourceRefresh || null;
	let status: CycleStatus = initialStatus;
	let current = options.current ?? initialStatus !== "cancelled";
	let dateCompleted: string | null = initialStatus === "completed" ? "2026-08-04" : null;
	let rowVersion = 1;
	let workedRoadIds = initialStatus === "completed" || options.initialWorked ? [roadA] : [];
	let partialRoadIds: string[] = options.initialPartial ? [roadB] : [];
	const progressWrites: Record<string, unknown>[] = [];
	const completionWrites: Record<string, unknown>[] = [];
	const reopenWrites: Record<string, unknown>[] = [];
	const sourceRefreshWrites: Record<string, unknown>[] = [];
	const historyOffsets: number[] = [];
	let mutationCommitted = false;
	let refreshConflictReturned = false;
	let refreshSourceReloadFailureReturned = false;
	const cycle = () => ({
		id: "cycle-1",
		territoryId: "territory-5",
		number: 5,
		locality: "Ardley North",
		allocationType: "midweek_group",
		allocationGroupId: null,
		allocationPurpose: "convention_campaign",
		assignedDate: "2026-08-05",
		estimatedCompletionDate: "2026-08-19",
		status,
		dateCompleted,
		current,
		roadCount: options.summaryRoadCount ?? activeRoads.length,
		workedRoadCount: Math.min(options.summaryRoadCount ?? activeRoads.length, workedRoadIds.length),
		partialRoadCount: Math.min(
			Math.max(0, (options.summaryRoadCount ?? activeRoads.length) - workedRoadIds.length),
			partialRoadIds.length,
		),
		progressPercent: (options.summaryRoadCount ?? activeRoads.length)
			? Math.round(Math.min(options.summaryRoadCount ?? activeRoads.length, workedRoadIds.length) * 100 / (options.summaryRoadCount ?? activeRoads.length))
			: 0,
		hasMapCard: !options.omitSource,
		sourceBound: options.omitSource ? false : (options.sourceBound ?? true),
		sourceChanged,
		rowVersion,
		updatedAt: "2026-08-05 09:00:00",
	});
	const detail = () => ({
		...cycle(),
		roadCount: activeRoads.length,
		workedRoadCount: workedRoadIds.length,
		partialRoadCount: partialRoadIds.length,
		progressPercent: activeRoads.length ? Math.round(workedRoadIds.length * 100 / activeRoads.length) : 0,
		sourceRevision: options.omitSource ? null : activeRevision,
		sourceRefresh,
		source: options.omitSource
			? null
			: {
				revision: activeRevision,
				capturedAt: "2026-08-05T08:00:00Z",
				view: { center: { lat: -29.78, lng: 10.86 }, zoom: 17, rotation: options.sourceRotation ?? 0 },
				boundarySections: [[
					{ lat: -29.79, lng: 10.85 },
					{ lat: -29.77, lng: 10.85 },
					{ lat: -29.77, lng: 10.87 },
					{ lat: -29.79, lng: 10.87 },
				]],
				roads: activeRoads,
			},
		workedRoadIds,
		partialRoadIds,
	});
	const fetchMock = vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const url = new URL(rawUrl);
		const path = url.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || (request instanceof Request ? request.method : "GET")).toUpperCase();
		if (path === "groups" && method === "GET") return response({ groups: [{ id: 1, label: "Group 1", active: true }] });
		if (path === "territory-allocation-cycles" && method === "GET") {
			if (
				options.refreshSourceReloadFailureOnce &&
				refreshConflictReturned &&
				!refreshSourceReloadFailureReturned
			) {
				refreshSourceReloadFailureReturned = true;
				return response({ message: "The latest S-12 comparison could not be reloaded." }, 503);
			}
			if (options.refreshFailureAfterMutation && mutationCommitted) {
				return response({ message: "The refreshed assignment list is temporarily unavailable." }, 503);
			}
			expect(url.searchParams.get("includeHistory")).toBe("1");
			expect(url.searchParams.get("historyLimit")).toBeNull();
			const rawHistoryOffset = url.searchParams.get("historyOffset");
			expect(rawHistoryOffset).toMatch(/^\d+$/);
			const historyOffset = Number(rawHistoryOffset);
			historyOffsets.push(historyOffset);
			const allCycles = [cycle(), ...(options.additionalCycles || [])];
			const currentCycles = allCycles.filter((item) => item.current !== false);
			const historyPageLimit = options.historyPageLimit ?? 100;
			const historyTotal = options.historyTotal ?? 150;
			const returned = options.pagedHistory
				? Math.max(0, Math.min(historyPageLimit, historyTotal - historyOffset))
				: allCycles.filter((item) => item.current === false).length;
			return response({
				today: "2026-08-05",
				stats: {
					currentCount: currentCycles.length,
					inProgressCount: allCycles.filter((item) => item.status === "in_progress").length,
					completedCount: allCycles.filter((item) => item.status === "completed").length,
					cancelledCount: allCycles.filter((item) => item.status === "cancelled").length,
				},
				pagination: {
					historyOffset,
					historyLimit: historyPageLimit,
					historyReturned: returned,
					historyTotal: options.pagedHistory ? historyTotal : returned,
					historyHasPrevious: historyOffset > 0,
					historyHasMore: Boolean(options.pagedHistory && historyOffset + returned < historyTotal),
				},
				cycles: allCycles,
			});
		}
		if (path === "territory-allocation-cycles/cycle-1" && method === "GET") {
			await options.detailGate;
			return response(detail());
		}
		if (path.startsWith("territory-allocation-cycles/") && method === "GET") {
			const extraId = path.slice("territory-allocation-cycles/".length);
			const extra = (options.additionalCycles || []).find((item) => String(item.id || "") === extraId);
			if (extra) {
				return response({ ...detail(), ...extra });
			}
		}
		if (path === "territory-allocation-cycles/cycle-1/progress" && method === "PUT") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			progressWrites.push(body);
			if (options.progressGate) await options.progressGate;
			workedRoadIds = [...(body.workedRoadIds as string[])];
			partialRoadIds = [...(body.partialRoadIds as string[])];
			if (options.progressTransition?.status) {
				status = options.progressTransition.status;
				dateCompleted = status === "completed" ? "2026-08-05" : null;
			}
			if (typeof options.progressTransition?.current === "boolean") current = options.progressTransition.current;
			if (Object.hasOwn(options, "sourceRefreshAfterProgress")) {
				sourceRefresh = options.sourceRefreshAfterProgress ?? null;
				sourceChanged = sourceRefresh !== null;
			}
			rowVersion += 1;
			return response(detail());
		}
		if (path === "territory-allocation-cycles/cycle-1/refresh-source" && method === "POST") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			sourceRefreshWrites.push(body);
			if (options.refreshSourceGate) await options.refreshSourceGate;
			if (options.refreshSourceConflictOnce && !refreshConflictReturned) {
				refreshConflictReturned = true;
				sourceRefresh = { ...(sourceRefresh || {}), targetSourceRevision: "c".repeat(64) };
				return response({
					code: "progress_latest_source_changed",
					message: "The S-12 card changed again. Reload the allocation before updating its roads.",
				}, 409);
			}
			if (options.refreshSourceFailure) return response(options.refreshSourceFailure, options.refreshSourceFailure.status);
			activeRoads = options.refreshedRoads || activeRoads;
			activeRevision = String(sourceRefresh?.targetSourceRevision || "b".repeat(64));
			sourceChanged = false;
			sourceRefresh = null;
			rowVersion += 1;
			return response(detail());
		}
		if (path === "territory-allocation-cycles/cycle-1/complete" && method === "POST") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			completionWrites.push(body);
			status = "completed";
			dateCompleted = String(body.dateCompleted);
			rowVersion += 1;
			mutationCommitted = true;
			return response(detail());
		}
		if (path === "territory-allocation-cycles/cycle-1/reopen" && method === "POST") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			reopenWrites.push(body);
			status = "in_progress";
			dateCompleted = null;
			rowVersion += 1;
			mutationCommitted = true;
			return response(detail());
		}
		throw new Error(`Unexpected request: ${method} ${rawUrl}`);
	});
	vi.stubGlobal("fetch", fetchMock);
	const canvasStrokes: CanvasStroke[] = [];
	vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockImplementation(() => canvasContext(canvasStrokes, options.onDrawImage));
	window.eval(adminScript);
	return {
		mount: document.querySelector("#clm-overseer-app") as HTMLElement,
		progressWrites,
		completionWrites,
		reopenWrites,
		sourceRefreshWrites,
		historyOffsets,
		canvasStrokes,
	};
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
});

describe("territory progress dashboard", () => {
	it("keeps the repeated road-state action at a mobile-friendly touch size", () => {
		const rule = adminStyles.match(/\.clm-territory-progress-state-control\s*\{([^}]*)\}/)?.[1] || "";
		expect(rule).toContain("width: 44px");
		expect(rule).toContain("height: 44px");
	});

	it("uses allocation terminology and never renders optional children as literal null text", async () => {
		const { mount } = startProgressView();
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));

		expect(mount.querySelector("#clm-territory-progress-list-heading")?.textContent).toBe("Allocations");
		expect(mount.querySelector('input[name="territoryProgressCycleSearch"]')?.closest("label")?.textContent)
			.toContain("Find an allocation");
		expect(mount.querySelector<HTMLSelectElement>('select[name="territoryProgressStatusFilter"]')?.options[0]?.textContent)
			.toBe("All allocations");
		expect(literalNullTextNodes(mount)).toEqual([]);
	});

	it("filters road rows and keeps generated unnamed sections hidden by default", async () => {
		const { mount } = startProgressView("in_progress", {
			additionalRoads: [
				{
					id: `road_${"c".repeat(40)}`, osmWayId: "103", name: "Vincent Road",
					points: [{ lat: -29.784, lng: 10.854 }, { lat: -29.774, lng: 10.864 }],
				},
				{
					id: `road_${"d".repeat(40)}`, osmWayId: "805303602",
					name: "Unnamed residential road (OSM way 805303602)",
					points: [{ lat: -29.783, lng: 10.853 }, { lat: -29.773, lng: 10.863 }],
				},
			],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("0 worked · 0 partial · 4 not worked"));

		const search = mount.querySelector<HTMLInputElement>('input[name="territoryProgressRoadSearch"]');
		const showUnnamed = mount.querySelector<HTMLInputElement>('input[name="territoryProgressShowUnnamedRoads"]');
		const rows = [...mount.querySelectorAll<HTMLElement>(".clm-territory-progress-road-row")];
		if (!search || !showUnnamed || rows.length !== 4) throw new Error("The road filters are missing");
		const visibleRows = () => rows.filter((row) => !row.hidden);

		expect(showUnnamed.checked).toBe(false);
		expect(visibleRows()).toHaveLength(3);
		expect(visibleRows().some((row) => row.textContent?.includes("Unnamed residential road"))).toBe(false);
		expect(mount.querySelector(".clm-territory-progress-road-filter-status")?.textContent)
			.toBe("3 road sections shown · 1 unnamed section hidden");

		search.value = "vincent";
		search.dispatchEvent(new Event("input", { bubbles: true }));
		expect(visibleRows()).toHaveLength(1);
		expect(visibleRows()[0].textContent).toContain("Vincent Road");

		showUnnamed.checked = true;
		showUnnamed.dispatchEvent(new Event("change", { bubbles: true }));
		search.value = "805303602";
		search.dispatchEvent(new Event("input", { bubbles: true }));
		expect(visibleRows()).toHaveLength(1);
		expect(visibleRows()[0].textContent).toContain("Unnamed residential road");
	});

	it("preserves a focused road name across transient hover and updates its worked state", async () => {
		const { mount } = startProgressView();
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		expect(mount.textContent).not.toContain("null");

		const callout = mount.querySelector<HTMLElement>(".clm-territory-progress-road-callout");
		const rows = [...mount.querySelectorAll<HTMLElement>(".clm-territory-progress-road-row")];
		if (!callout || rows.length !== 2) throw new Error("The progress-map road controls are missing");
		expect(callout.hidden).toBe(true);

		[...rows[0].querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Focus")?.click();
		expect(callout.hidden).toBe(false);
		expect(callout.textContent).toBe("Alpha Road · Not worked");

		rows[1].dispatchEvent(new MouseEvent("mouseenter"));
		expect(callout.textContent).toBe("Beta Road · Not worked");
		rows[1].dispatchEvent(new MouseEvent("mouseleave"));
		expect(callout.textContent).toBe("Alpha Road · Not worked");

		const alpha = rows[0].querySelector<HTMLButtonElement>('[role="checkbox"]');
		if (!alpha) throw new Error("The Alpha Road progress control is missing");
		alpha.click();
		expect(callout.textContent).toBe("Alpha Road · Partially worked");
		alpha.click();
		expect(callout.textContent).toBe("Alpha Road · Worked");
		alpha.click();
		expect(callout.textContent).toBe("Alpha Road · Not worked");
	});

	it("labels same-road blocks separately and marks only the selected block as worked", async () => {
		const roadC = `road_${"c".repeat(40)}`;
		const roadD = `road_${"d".repeat(40)}`;
		const { mount, progressWrites, canvasStrokes } = startProgressView("in_progress", {
			additionalRoads: [
				{
					id: roadC, osmWayId: "301", name: "Brackett Road",
					points: [{ lat: -29.785, lng: 10.854 }, { lat: -29.78, lng: 10.86 }],
				},
				{
					id: roadD, osmWayId: "301", name: "Brackett Road",
					points: [
						{ lat: -29.78, lng: 10.86 },
						{ lat: -29.777, lng: 10.863 },
						{ lat: -29.775, lng: 10.866 },
					],
				},
			],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("0 worked · 0 partial · 4 not worked"));

		const first = mount.querySelector<HTMLButtonElement>(
			'[role="checkbox"][aria-label^="Brackett Road · block 1 of 2:"]',
		);
		const second = mount.querySelector<HTMLButtonElement>(
			'[role="checkbox"][aria-label^="Brackett Road · block 2 of 2:"]',
		);
		if (!first || !second) throw new Error("The independently trackable Brackett blocks are missing");
		const focusButtons = [...mount.querySelectorAll<HTMLButtonElement>(
			'.clm-territory-progress-road-row button[aria-label^="Focus Brackett Road"]',
		)];
		expect(focusButtons.map((button) => button.getAttribute("aria-label"))).toEqual([
			"Focus Brackett Road · block 1 of 2 on map",
			"Focus Brackett Road · block 2 of 2 on map",
		]);
		first.click();
		await vi.waitFor(() => {
			expect(canvasStrokes.filter((stroke) => stroke.strokeStyle === "#b45309")).toHaveLength(1);
		});
		canvasStrokes.length = 0;
		first.click();
		expect(first.getAttribute("aria-checked")).toBe("true");
		expect(second.getAttribute("aria-checked")).toBe("false");
		expect(mount.textContent).toContain("1 worked · 0 partial · 3 not worked · 25% fully worked");
		await vi.waitFor(() => {
			const workedStrokes = canvasStrokes.filter((stroke) => stroke.strokeStyle === "#6d28d9");
			expect(workedStrokes).toHaveLength(1);
			expect(workedStrokes[0].points).toHaveLength(2);
			expect(canvasStrokes.filter((stroke) => stroke.strokeStyle === "#15803d")).toHaveLength(3);
			expect(canvasStrokes.some((stroke) => stroke.strokeStyle === "#15803d" && stroke.points.length === 3)).toBe(true);
		});

		const search = mount.querySelector<HTMLInputElement>('input[name="territoryProgressRoadSearch"]');
		if (!search) throw new Error("The road-block search is missing");
		search.value = "block 2";
		search.dispatchEvent(new Event("input", { bubbles: true }));
		const visibleRows = [...mount.querySelectorAll<HTMLElement>(".clm-territory-progress-road-row")]
			.filter((row) => !row.hidden);
		expect(visibleRows).toHaveLength(1);
		expect(visibleRows[0].textContent).toContain("Brackett Road · block 2 of 2");

		const save = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Save road progress");
		save?.click();
		await vi.waitFor(() => expect(progressWrites).toHaveLength(1));
		expect(progressWrites[0]).toMatchObject({
			workedRoadIds: [roadC],
			partialRoadIds: [],
		});
	});


	it("speaks the road counts once when a road is toggled", async () => {
		const { mount } = startProgressView("in_progress");
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		const alpha = mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Alpha Road:"]');
		if (!alpha) throw new Error("Alpha Road control is missing");
		alpha.click();

		const counts = "0 worked · 1 partial · 1 not worked · 0% fully worked";
		const summary = mount.querySelector<HTMLElement>(".clm-territory-progress-summary-text")!;
		const mapCount = mount.querySelector<HTMLElement>(".clm-territory-progress-count")!;
		expect(summary.textContent).toBe(counts);
		expect(mapCount.textContent).toBe(counts);
		// Both lines show the counts; only the one beside the road checklist is a live region.
		const live = [...mount.querySelectorAll<HTMLElement>('[role="status"], [role="alert"], [aria-live]')]
			.filter((region) => region.getAttribute("aria-live") !== "off" && String(region.textContent).includes(counts));
		expect(live).toEqual([mapCount]);
		expect(mapCount.getAttribute("role")).toBe("status");
		expect(mapCount.getAttribute("aria-live")).toBe("polite");
		expect(summary.closest('[role="status"], [role="alert"], [aria-live]')).toBeNull();
		// The road that changed is still named in the map's status line.
		expect(mount.querySelector(".clm-territory-progress-map-status")?.textContent).toBe("Alpha Road marked partially worked.");
	});

	it("saves partial road progress with the exact versioned source contract, then completes with an explicit incomplete-progress acknowledgement", async () => {
		let releaseProgress!: () => void;
		const progressGate = new Promise<void>((resolve) => {
			releaseProgress = resolve;
		});
		const { mount, progressWrites, completionWrites } = startProgressView("in_progress", { progressGate });
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));

		const alpha = mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Alpha Road:"]');
		expect(alpha?.disabled).toBe(false);
		if (!alpha) throw new Error("Alpha Road control is missing");
		alpha.click();
		expect(alpha.getAttribute("aria-checked")).toBe("mixed");
		expect(mount.textContent).toContain("0 worked · 1 partial · 1 not worked · 0% fully worked");
		const save = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Save road progress");
		expect(save?.disabled).toBe(false);
		save?.click();

		await vi.waitFor(() => expect(progressWrites).toHaveLength(1));
		const beta = mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Beta Road:"]');
		expect(alpha.disabled).toBe(true);
		expect(beta?.disabled).toBe(true);
		beta?.click();
		expect(beta?.getAttribute("aria-checked")).toBe("false");
		expect(progressWrites[0]).toEqual({
			workedRoadIds: [],
			partialRoadIds: [`road_${"a".repeat(40)}`],
			expectedVersion: 1,
			sourceRevision: "a".repeat(64),
		});
		releaseProgress();
		await vi.waitFor(() => expect(mount.textContent).toContain("Road progress saved."));
		expect(mount.querySelector(".clm-territory-progress-cycle-meter")?.textContent).toContain("0 worked · 1 partial / 2");
		expect(progressStat(mount, "Current roads worked")).toBe("0 worked · 1 partial / 2");

		const complete = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Complete allocation");
		complete?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Complete allocation"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Complete allocation"]');
		expect(dialog?.textContent).toContain("0 of 2 planned road sections are fully worked; 1 is partially worked.");
		const acknowledgement = dialog?.querySelector<HTMLInputElement>('input[name="confirmIncomplete"]');
		if (!acknowledgement) throw new Error("Partial-progress acknowledgement is missing");
		acknowledgement.checked = true;
		const submit = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Complete allocation");
		submit?.click();

		await vi.waitFor(() => expect(completionWrites).toHaveLength(1));
		expect(completionWrites[0]).toEqual({
			expectedVersion: 2,
			dateCompleted: "2026-08-05",
			confirmIncomplete: true,
			sourceRevision: "a".repeat(64),
		});
	});

	it("updates an open allocation from the latest S-12 while preserving unchanged road progress", async () => {
		let releaseRefresh!: () => void;
		const refreshSourceGate = new Promise<void>((resolve) => {
			releaseRefresh = resolve;
		});
		const roadC = `road_${"c".repeat(40)}`;
		const { mount, sourceRefreshWrites } = startProgressView("in_progress", {
			initialWorked: true,
			initialPartial: true,
			sourceChanged: true,
			refreshSourceGate,
			sourceRefresh: {
				targetSourceRevision: "b".repeat(64),
				currentRoadCount: 2,
				latestRoadCount: 3,
				unchangedRoadCount: 2,
				addedRoadCount: 1,
				removedRoadCount: 0,
				workedRetainedCount: 1,
				workedRemovedCount: 0,
				workedRemovedRoadIds: [],
				partialRetainedCount: 1,
				partialRemovedCount: 0,
				partialRemovedRoadIds: [],
			},
			refreshedRoads: [
				{ id: `road_${"a".repeat(40)}`, osmWayId: "101", name: "Alpha Road", points: [{ lat: -29.785, lng: 10.855 }, { lat: -29.775, lng: 10.865 }] },
				{ id: `road_${"b".repeat(40)}`, osmWayId: "102", name: "Beta Road", points: [{ lat: -29.785, lng: 10.865 }, { lat: -29.775, lng: 10.855 }] },
				{ id: roadC, osmWayId: "103", name: "New Road", points: [{ lat: -29.786, lng: 10.856 }, { lat: -29.776, lng: 10.866 }] },
			],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("This allocation is using an earlier S-12 card"));
		expect(mount.textContent).toContain("1 new or edited · 0 no longer matching · 2 unchanged");
		const complete = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Complete allocation");
		expect(complete?.disabled).toBe(true);
		const update = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Update roads from latest S-12");
		update?.click();

		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Update roads from latest S-12"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Update roads from latest S-12"]');
		expect(dialog?.textContent).toContain("Progress for unchanged road sections will be kept");
		expect(dialog?.textContent).toContain("1 new or edited");
		const submit = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Update road list");
		submit?.click();
		await vi.waitFor(() => expect(sourceRefreshWrites).toHaveLength(1));
		expect(sourceRefreshWrites[0]).toEqual({
			expectedVersion: 1,
			sourceRevision: "a".repeat(64),
			targetSourceRevision: "b".repeat(64),
		});
		expect(submit?.disabled).toBe(true);
		expect(dialog?.querySelector("form")?.getAttribute("aria-busy")).toBe("true");
		releaseRefresh();

		await vi.waitFor(() => expect(mount.textContent).toContain("New Road"));
		expect(mount.textContent).not.toContain("This allocation is using an earlier S-12 card");
		expect(mount.textContent).toContain("1 new or edited road section is now available as Not worked.");
		expect(mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Alpha Road:"]')?.getAttribute("aria-checked")).toBe("true");
		expect(mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Beta Road:"]')?.getAttribute("aria-checked")).toBe("mixed");
		expect(mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="New Road:"]')?.getAttribute("aria-checked")).toBe("false");
		expect([...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Complete allocation")?.disabled).toBe(false);
	});

	it("identifies a removed marked road and refreshes after it is returned to Not worked and saved", async () => {
		const roadB = `road_${"b".repeat(40)}`;
		const roadC = `road_${"c".repeat(40)}`;
		const safeComparison = {
			targetSourceRevision: "b".repeat(64),
			currentRoadCount: 2,
			latestRoadCount: 2,
			unchangedRoadCount: 1,
			addedRoadCount: 1,
			removedRoadCount: 1,
			workedRetainedCount: 0,
			workedRemovedCount: 0,
			workedRemovedRoadIds: [],
			partialRetainedCount: 0,
			partialRemovedCount: 0,
			partialRemovedRoadIds: [],
		};
		const { mount, progressWrites, sourceRefreshWrites } = startProgressView("in_progress", {
			initialWorked: true,
			sourceChanged: true,
			sourceRefreshAfterProgress: safeComparison,
			sourceRefresh: {
				...safeComparison,
				workedRemovedCount: 1,
				workedRemovedRoadIds: [`road_${"a".repeat(40)}`],
			},
			refreshedRoads: [
				{ id: roadB, osmWayId: "102", name: "Beta Road", points: [{ lat: -29.785, lng: 10.865 }, { lat: -29.775, lng: 10.855 }] },
				{ id: roadC, osmWayId: "103", name: "Replacement Road", points: [{ lat: -29.786, lng: 10.856 }, { lat: -29.776, lng: 10.866 }] },
			],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("1 marked road no longer matches"));
		const review = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Review Alpha Road · Worked");
		expect(review).toBeDefined();
		expect(review?.classList.contains("clm-territory-progress-source-review-button")).toBe(true);
		review?.click();
		await vi.waitFor(() => expect(mount.textContent).toContain("Alpha Road · Worked"));
		const update = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Update roads from latest S-12");
		expect(update?.disabled).toBe(true);
		expect(document.querySelector('.clm-dialog[aria-label="Update roads from latest S-12"]')).toBeNull();
		expect(sourceRefreshWrites).toEqual([]);

		mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Alpha Road:"]')?.click();
		const save = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Save road progress");
		expect(save?.disabled).toBe(false);
		save?.click();
		await vi.waitFor(() => expect(progressWrites).toHaveLength(1));
		expect(progressWrites[0]).toMatchObject({ expectedVersion: 1, workedRoadIds: [] });
		await vi.waitFor(() => {
			const refreshedUpdate = [...mount.querySelectorAll<HTMLButtonElement>("button")]
				.find((control) => control.textContent === "Update roads from latest S-12");
			expect(refreshedUpdate?.disabled).toBe(false);
		});
		expect(mount.textContent).not.toContain("Review Alpha Road · Worked");

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Update roads from latest S-12")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Update roads from latest S-12"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Update roads from latest S-12"]');
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Update road list")?.click();
		await vi.waitFor(() => expect(sourceRefreshWrites).toHaveLength(1));
		expect(sourceRefreshWrites[0]).toMatchObject({ expectedVersion: 2, targetSourceRevision: "b".repeat(64) });
		await vi.waitFor(() => expect(mount.textContent).toContain("Replacement Road"));
	});

	it("identifies same-name removed blocks with distinct review and focus controls", async () => {
		const roadA = `road_${"a".repeat(40)}`;
		const roadB = `road_${"b".repeat(40)}`;
		const { mount } = startProgressView("in_progress", {
			initialWorked: true,
			initialPartial: true,
			initialRoads: [
				{
					id: roadA, osmWayId: "301", name: "Brackett Road",
					points: [{ lat: -29.785, lng: 10.854 }, { lat: -29.78, lng: 10.86 }],
				},
				{
					id: roadB, osmWayId: "301", name: "Brackett Road",
					points: [{ lat: -29.78, lng: 10.86 }, { lat: -29.775, lng: 10.866 }],
				},
			],
			sourceChanged: true,
			sourceRefresh: {
				targetSourceRevision: "b".repeat(64),
				currentRoadCount: 2,
				latestRoadCount: 2,
				unchangedRoadCount: 0,
				addedRoadCount: 2,
				removedRoadCount: 2,
				workedRetainedCount: 0,
				workedRemovedCount: 1,
				workedRemovedRoadIds: [roadA],
				partialRetainedCount: 0,
				partialRemovedCount: 1,
				partialRemovedRoadIds: [roadB],
			},
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("2 marked roads no longer match"));

		const workedReview = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Review Brackett Road · block 1 of 2 · Worked");
		const partialReview = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Review Brackett Road · block 2 of 2 · Partially worked");
		expect(workedReview).toBeDefined();
		expect(partialReview).toBeDefined();
		partialReview?.click();
		await vi.waitFor(() => {
			expect(mount.querySelector(".clm-territory-progress-road-callout")?.textContent)
				.toBe("Brackett Road · block 2 of 2 · Partially worked");
		});
	});

	it("reloads a changed latest-card comparison instead of retrying a stale revision", async () => {
		const roadC = `road_${"c".repeat(40)}`;
		const { mount, sourceRefreshWrites } = startProgressView("in_progress", {
			sourceChanged: true,
			refreshSourceConflictOnce: true,
			sourceRefresh: {
				targetSourceRevision: "b".repeat(64),
				currentRoadCount: 2,
				latestRoadCount: 3,
				unchangedRoadCount: 2,
				addedRoadCount: 1,
				removedRoadCount: 0,
				workedRetainedCount: 0,
				workedRemovedCount: 0,
				workedRemovedRoadIds: [],
				partialRetainedCount: 0,
				partialRemovedCount: 0,
				partialRemovedRoadIds: [],
			},
			refreshedRoads: [
				{ id: `road_${"a".repeat(40)}`, osmWayId: "101", name: "Alpha Road", points: [{ lat: -29.785, lng: 10.855 }, { lat: -29.775, lng: 10.865 }] },
				{ id: `road_${"b".repeat(40)}`, osmWayId: "102", name: "Beta Road", points: [{ lat: -29.785, lng: 10.865 }, { lat: -29.775, lng: 10.855 }] },
				{ id: roadC, osmWayId: "103", name: "New Road", points: [{ lat: -29.786, lng: 10.856 }, { lat: -29.776, lng: 10.866 }] },
			],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("This allocation is using an earlier S-12 card"));

		const openRefresh = () => [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Update roads from latest S-12")?.click();
		openRefresh();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Update roads from latest S-12"]')).not.toBeNull());
		let dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Update roads from latest S-12"]');
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Update road list")?.click();
		await vi.waitFor(() => expect(sourceRefreshWrites).toHaveLength(1));
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Update roads from latest S-12"]')).toBeNull());
		await vi.waitFor(() => expect((document.activeElement as HTMLElement)?.dataset.sourceRefreshWarning).toBe("true"));
		expect(sourceRefreshWrites[0]).toMatchObject({ targetSourceRevision: "b".repeat(64) });

		openRefresh();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Update roads from latest S-12"]')).not.toBeNull());
		dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Update roads from latest S-12"]');
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Update road list")?.click();
		await vi.waitFor(() => expect(sourceRefreshWrites).toHaveLength(2));
		expect(sourceRefreshWrites[1]).toMatchObject({ targetSourceRevision: "c".repeat(64) });
		await vi.waitFor(() => expect(mount.textContent).toContain("New Road"));
	});

	it("shows a visible retry when a stale-card comparison cannot be reloaded", async () => {
		const { mount, sourceRefreshWrites } = startProgressView("in_progress", {
			sourceChanged: true,
			refreshSourceConflictOnce: true,
			refreshSourceReloadFailureOnce: true,
			sourceRefresh: {
				targetSourceRevision: "b".repeat(64),
				currentRoadCount: 2,
				latestRoadCount: 3,
				unchangedRoadCount: 2,
				addedRoadCount: 1,
				removedRoadCount: 0,
				workedRetainedCount: 0,
				workedRemovedCount: 0,
				workedRemovedRoadIds: [],
				partialRetainedCount: 0,
				partialRemovedCount: 0,
				partialRemovedRoadIds: [],
			},
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("This allocation is using an earlier S-12 card"));

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Update roads from latest S-12")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Update roads from latest S-12"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Update roads from latest S-12"]');
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Update road list")?.click();

		await vi.waitFor(() => expect(sourceRefreshWrites).toHaveLength(1));
		await vi.waitFor(() => expect(mount.textContent).toContain("The latest S-12 comparison could not be reloaded."));
		expect(mount.textContent).not.toContain("Loading territory progress");
		expect(document.querySelector('.clm-dialog[aria-label="Update roads from latest S-12"]')).toBeNull();
		const retry = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Try again");
		expect(retry).toBeDefined();
		retry?.click();
		await vi.waitFor(() => expect(mount.textContent).toContain("This allocation is using an earlier S-12 card"));
	});

	it("restores refresh controls when the source update fails", async () => {
		const { mount, sourceRefreshWrites } = startProgressView("in_progress", {
			sourceChanged: true,
			refreshSourceFailure: { status: 500, code: "server_error", message: "The latest card could not be loaded." },
			sourceRefresh: {
				targetSourceRevision: "b".repeat(64),
				currentRoadCount: 2,
				latestRoadCount: 2,
				unchangedRoadCount: 2,
				addedRoadCount: 0,
				removedRoadCount: 0,
				workedRetainedCount: 0,
				workedRemovedCount: 0,
				workedRemovedRoadIds: [],
				partialRetainedCount: 0,
				partialRemovedCount: 0,
				partialRemovedRoadIds: [],
			},
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("This allocation is using an earlier S-12 card"));
		const update = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Update roads from latest S-12");
		update?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Update roads from latest S-12"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Update roads from latest S-12"]');
		const submit = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Update road list");
		submit?.click();
		await vi.waitFor(() => expect(sourceRefreshWrites).toHaveLength(1));
		await vi.waitFor(() => expect(dialog?.textContent).toContain("The latest card could not be loaded."));
		expect(submit?.disabled).toBe(false);
		expect(update?.disabled).toBe(false);
	});

	it("keeps superseded allocation history read-only", async () => {
		const { mount, progressWrites } = startProgressView("cancelled");
		await vi.waitFor(() => expect(mount.textContent).toContain("Superseded"));
		const alpha = mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Alpha Road:"]');
		expect(alpha?.disabled).toBe(true);
		expect([...mount.querySelectorAll("button")].some((control) => control.textContent === "Complete allocation")).toBe(false);
		expect([...mount.querySelectorAll("button")].some((control) => control.textContent === "Reopen allocation")).toBe(false);
		expect(progressWrites).toEqual([]);
	});

	it("reopens a completed cycle using its current row version", async () => {
		const { mount, reopenWrites } = startProgressView("completed");
		await vi.waitFor(() => expect(mount.textContent).toContain("Completed"));
		const reopen = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Reopen allocation");
		reopen?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		const confirmDialog = document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		[...(confirmDialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Reopen territory")?.click();
		await vi.waitFor(() => expect(reopenWrites).toHaveLength(1));
		expect(reopenWrites[0]).toEqual({ expectedVersion: 1 });
	});

	it("reports completion as saved when the post-write dashboard refresh fails", async () => {
		const { mount, completionWrites } = startProgressView("in_progress", { refreshFailureAfterMutation: true });
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Complete allocation")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Complete allocation"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Complete allocation"]');
		const acknowledgement = dialog?.querySelector<HTMLInputElement>('input[name="confirmIncomplete"]');
		if (acknowledgement) acknowledgement.checked = true;
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Complete allocation")?.click();

		await vi.waitFor(() => expect(completionWrites).toHaveLength(1));
		await vi.waitFor(() => expect(mount.textContent).toContain("The saved change is complete"));
		expect(mount.textContent).toContain("Territory allocation completed.");
		expect(mount.textContent).toContain("Reloading the view will not repeat the saved change.");
		expect(mount.textContent).not.toContain("allocation could not be completed");
	});

	it("reports reopening as saved when the post-write dashboard refresh fails", async () => {
		const { mount, reopenWrites } = startProgressView("completed", { refreshFailureAfterMutation: true });
		await vi.waitFor(() => expect(mount.textContent).toContain("Completed"));
		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Reopen allocation")?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		const confirmDialog = document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm");
		[...(confirmDialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Reopen territory")?.click();

		await vi.waitFor(() => expect(reopenWrites).toHaveLength(1));
		await vi.waitFor(() => expect(mount.textContent).toContain("The saved change is complete"));
		expect(mount.textContent).toContain("Territory allocation reopened.");
		expect(mount.textContent).not.toContain("allocation could not be reopened");
	});

	it("treats small touch jitter as a road tap in CSS pixels", async () => {
		const { mount } = startProgressView();
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		const canvas = mount.querySelector<HTMLCanvasElement>(".clm-territory-progress-canvas");
		const alpha = mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Alpha Road:"]');
		if (!canvas || !alpha) throw new Error("The progress-map controls are missing");
		vi.spyOn(canvas, "getBoundingClientRect").mockReturnValue({
			x: 0, y: 0, top: 0, left: 0, right: 350, bottom: 175,
			width: 350, height: 175, toJSON: () => ({}),
		} as DOMRect);
		const pointer = (type: string, clientX: number, clientY: number) => {
			const event = new Event(type, { bubbles: true, cancelable: true });
			Object.defineProperties(event, {
				button: { value: 0 }, pointerId: { value: 1 }, pointerType: { value: "touch" },
				clientX: { value: clientX }, clientY: { value: clientY },
			});
			return event;
		};

		expect(alpha.getAttribute("aria-checked")).toBe("false");
		canvas.dispatchEvent(pointer("pointerdown", 175, 87.5));
		canvas.dispatchEvent(pointer("pointermove", 177, 89.5));
		canvas.dispatchEvent(pointer("pointerup", 177, 89.5));
		expect([...mount.querySelectorAll<HTMLButtonElement>('.clm-territory-progress-road-row [role="checkbox"]')]
			.filter((control) => control.getAttribute("aria-checked") === "mixed")).toHaveLength(1);
	});

	it("accumulates a trackpad wheel burst into one zoom step", async () => {
		const { mount } = startProgressView();
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		const canvas = mount.querySelector<HTMLCanvasElement>(".clm-territory-progress-canvas");
		const zoom = mount.querySelector<HTMLElement>(".clm-territory-progress-zoom");
		if (!canvas || !zoom) throw new Error("The progress-map zoom controls are missing");
		vi.useFakeTimers();
		try {
			for (let index = 0; index < 12; index += 1) {
				canvas.dispatchEvent(new WheelEvent("wheel", { deltaY: -100, bubbles: true, cancelable: true }));
			}
			expect(zoom.textContent).toBe("Zoom 17");
			await vi.advanceTimersByTimeAsync(120);
			expect(zoom.textContent).toBe("Zoom 17.5");
		} finally {
			vi.useRealTimers();
		}
	});

	it("waits for trackpad inactivity before applying a spaced wheel burst", async () => {
		const { mount } = startProgressView();
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		const canvas = mount.querySelector<HTMLCanvasElement>(".clm-territory-progress-canvas");
		const zoom = mount.querySelector<HTMLElement>(".clm-territory-progress-zoom");
		if (!canvas || !zoom) throw new Error("The progress-map zoom controls are missing");
		vi.useFakeTimers();
		try {
			canvas.dispatchEvent(new WheelEvent("wheel", { deltaY: -20, bubbles: true, cancelable: true }));
			await vi.advanceTimersByTimeAsync(80);
			canvas.dispatchEvent(new WheelEvent("wheel", { deltaY: -20, bubbles: true, cancelable: true }));
			await vi.advanceTimersByTimeAsync(119);
			expect(zoom.textContent).toBe("Zoom 17");
			await vi.advanceTimersByTimeAsync(1);
			expect(zoom.textContent).toBe("Zoom 17.5");
		} finally {
			vi.useRealTimers();
		}
	});

	it("normalizes line-mode wheel input before applying progress zoom", async () => {
		const { mount } = startProgressView();
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		const canvas = mount.querySelector<HTMLCanvasElement>(".clm-territory-progress-canvas");
		const zoom = mount.querySelector<HTMLElement>(".clm-territory-progress-zoom");
		if (!canvas || !zoom) throw new Error("The progress-map zoom controls are missing");
		vi.useFakeTimers();
		try {
			canvas.dispatchEvent(new WheelEvent("wheel", {
				deltaY: -3, deltaMode: 1, bubbles: true, cancelable: true,
			}));
			await vi.advanceTimersByTimeAsync(120);
			expect(zoom.textContent).toBe("Zoom 17.5");
		} finally {
			vi.useRealTimers();
		}
	});

	it("keeps a historical completed cycle read-only without offering reopen", async () => {
		const { mount, reopenWrites } = startProgressView("completed", { current: false });
		await vi.waitFor(() => expect(mount.textContent).toContain("Past allocation"));
		const alpha = mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Alpha Road:"]');
		expect(alpha?.disabled).toBe(true);
		expect([...mount.querySelectorAll("button")].some((control) => control.textContent === "Reopen allocation")).toBe(false);
		expect(reopenWrites).toEqual([]);
	});

	it("rebuilds contradictory controls when a progress write returns a completed past cycle", async () => {
		const { mount, progressWrites } = startProgressView("in_progress", {
			progressTransition: { status: "completed", current: false },
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		const alpha = mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Alpha Road:"]');
		if (!alpha) throw new Error("Alpha Road control is missing");
		alpha.click();
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Save road progress")?.click();
		await vi.waitFor(() => expect(progressWrites).toHaveLength(1));
		await vi.waitFor(() => expect(mount.textContent).toContain("Past allocation"));
		expect(mount.querySelector<HTMLButtonElement>('[role="checkbox"][aria-label^="Alpha Road:"]')?.disabled).toBe(true);
		expect([...mount.querySelectorAll("button")].some((control) => control.textContent === "Save road progress" && !control.disabled)).toBe(false);
		expect([...mount.querySelectorAll("button")].some((control) => control.textContent === "Complete allocation")).toBe(false);
		expect([...mount.querySelectorAll("button")].some((control) => control.textContent === "Reopen allocation")).toBe(false);
		expect(mount.querySelector(".clm-territory-progress-cycle-button")?.textContent).toContain("Completed");
	});

	it("includes completed current cycles in the Current roads worked aggregate", async () => {
		const { mount } = startProgressView("completed");
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		expect(progressStat(mount, "Current roads worked")).toBe("1 worked / 2");
	});

	it("loads effective roads for an unbound card instead of claiming it has no planned roads", async () => {
		let releaseDetail!: () => void;
		const detailGate = new Promise<void>((resolve) => {
			releaseDetail = resolve;
		});
		const { mount } = startProgressView("in_progress", {
			summaryRoadCount: 0,
			sourceBound: false,
			detailGate,
			additionalCycles: [{
				id: "cycle-2",
				territoryId: "territory-6",
				number: 6,
				locality: "Ardley Central",
				allocationType: "service_group",
				allocationGroupId: 1,
				allocationPurpose: "field_service",
				assignedDate: "2026-08-05",
				estimatedCompletionDate: null,
				status: "in_progress",
				dateCompleted: null,
				current: true,
				roadCount: 3,
				workedRoadCount: 1,
				progressPercent: 33,
				hasMapCard: true,
				sourceBound: true,
				sourceChanged: false,
				rowVersion: 1,
			}],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Open to load planned roads"));
		expect(mount.textContent).not.toContain("No planned roads");
		expect(progressStat(mount, "Current roads worked")).toBe("Partial data: 1 worked / 3 known; open 1 card");
		releaseDetail();
		await vi.waitFor(() => expect(mount.querySelector(".clm-territory-progress-cycle-meter")?.textContent).toContain("0 worked / 2"));
		expect(progressStat(mount, "Current roads worked")).toBe("1 worked / 5");
	});

	it("filters assignments explicitly by campaign purpose", async () => {
		const { mount } = startProgressView("in_progress", {
			additionalCycles: [{
				id: "cycle-2",
				territoryId: "territory-6",
				number: 6,
				locality: "Ardley Central",
				allocationType: "service_group",
				allocationGroupId: 1,
				allocationPurpose: "memorial_campaign",
				assignedDate: "2026-08-05",
				estimatedCompletionDate: null,
				status: "in_progress",
				dateCompleted: null,
				current: true,
				roadCount: 3,
				workedRoadCount: 0,
				progressPercent: 0,
				hasMapCard: true,
				sourceBound: false,
				sourceChanged: false,
				rowVersion: 1,
			}],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Ardley Central"));
		const search = mount.querySelector<HTMLInputElement>('input[name="territoryProgressCycleSearch"]');
		const purpose = mount.querySelector<HTMLSelectElement>('select[name="territoryProgressPurposeFilter"]');
		expect([...purpose?.options || []].map((option) => option.textContent)).toEqual([
			"All purposes", "Field Service", "Convention Campaign", "Memorial Campaign",
		]);
		const rows = [...mount.querySelectorAll<HTMLLIElement>(".clm-territory-progress-cycle-list > li")];
		if (!search) throw new Error("The assignment search is missing");
		search.value = "ardley north";
		search.dispatchEvent(new Event("input", { bubbles: true }));
		expect(rows.filter((row) => !row.hidden)).toHaveLength(1);
		expect(rows.find((row) => !row.hidden)?.textContent).toContain("Ardley North");
		search.value = "";
		search.dispatchEvent(new Event("input", { bubbles: true }));
		if (purpose) {
			purpose.value = "memorial_campaign";
			purpose.dispatchEvent(new Event("change", { bubbles: true }));
		}
		expect(rows.filter((row) => !row.hidden)).toHaveLength(1);
		expect(rows.find((row) => !row.hidden)?.textContent).toContain("Ardley Central");
		expect(mount.textContent).toContain("1 allocation shown");
	});

	it("orders current and past allocation cards deterministically by work state, date, then territory number", async () => {
		const { mount } = startProgressView("in_progress", {
			additionalCycles: [
				{
					id: "cycle-current-completed", territoryId: "territory-3", number: 3, locality: "Knoll West",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "field_service",
					assignedDate: "2026-09-01", estimatedCompletionDate: null,
					status: "completed", dateCompleted: "2026-09-30", current: true,
					roadCount: 1, workedRoadCount: 1, progressPercent: 100,
					hasMapCard: true, sourceBound: true, sourceChanged: false, rowVersion: 2,
				},
				{
					id: "cycle-current-open", territoryId: "territory-4", number: 4, locality: "Meadow Heights",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "field_service",
					assignedDate: "2026-01-01", estimatedCompletionDate: null,
					status: "in_progress", dateCompleted: null, current: true,
					roadCount: 1, workedRoadCount: 0, progressPercent: 0,
					hasMapCard: true, sourceBound: true, sourceChanged: false, rowVersion: 1,
				},
				{
					id: "cycle-past-completed", territoryId: "territory-2", number: 2, locality: "Knoll Central",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "field_service",
					assignedDate: "2026-07-01", estimatedCompletionDate: null,
					status: "completed", dateCompleted: "2026-07-31", current: false,
					roadCount: 1, workedRoadCount: 1, progressPercent: 100,
					hasMapCard: true, sourceBound: true, sourceChanged: false, rowVersion: 2,
				},
				{
					id: "cycle-past-open", territoryId: "territory-7", number: 7, locality: "Ardley Central",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "field_service",
					assignedDate: "2026-01-01", estimatedCompletionDate: null,
					status: "cancelled", dateCompleted: null, current: false,
					roadCount: 1, workedRoadCount: 0, progressPercent: 0,
					hasMapCard: true, sourceBound: true, sourceChanged: false, rowVersion: 1,
				},
			],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Ardley Central"));

		const numbers = [...mount.querySelectorAll<HTMLButtonElement>(".clm-territory-progress-cycle-button")]
			.map((control) => control.textContent?.trim().match(/^#(\d+)/)?.[1]);
		expect(numbers).toEqual(["5", "4", "3", "2", "7"]);
	});

	it("uses the server page size for bounded allocation history while keeping current cycles visible", async () => {
		const { mount, historyOffsets } = startProgressView("in_progress", {
			pagedHistory: true,
			historyPageLimit: 60,
			historyTotal: 90,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Past allocations 1–60 of 90"));
		const newer = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Newer history");
		const older = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Older history");
		expect(newer?.disabled).toBe(true);
		expect(older?.disabled).toBe(false);
		older?.click();
		await vi.waitFor(() => expect(historyOffsets).toEqual([0, 60]));
		await vi.waitFor(() => expect(mount.textContent).toContain("Past allocations 61–90 of 90"));
		const refreshedNewer = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Newer history");
		const refreshedOlder = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Older history");
		expect(refreshedNewer?.disabled).toBe(false);
		expect(refreshedOlder?.disabled).toBe(true);
		expect(mount.textContent).toContain("Territory 5 · Ardley North");
	});

	it("contains Tab focus within the full-screen map and restores the launch control on exit", async () => {
		let fullscreenElement: Element | null = null;
		Object.defineProperty(document, "fullscreenElement", {
			configurable: true,
			get: () => fullscreenElement,
		});
		Object.defineProperty(HTMLElement.prototype, "requestFullscreen", {
			configurable: true,
			value: function requestFullscreen(this: HTMLElement) {
				// The browser Fullscreen API identifies its target from the method receiver.
				// eslint-disable-next-line @typescript-eslint/no-this-alias
				fullscreenElement = this;
				return Promise.resolve();
			},
		});
		Object.defineProperty(document, "exitFullscreen", {
			configurable: true,
			value: () => {
				fullscreenElement = null;
				return Promise.resolve();
			},
		});
		try {
			const { mount } = startProgressView();
			await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
			const launch = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Full screen");
			launch?.focus();
			launch?.click();
			const workspace = mount.querySelector<HTMLElement>(".clm-territory-progress-map");
			await vi.waitFor(() => expect(document.fullscreenElement).toBe(workspace));
			workspace?.dispatchEvent(new Event("fullscreenchange"));
			expect(document.activeElement).toBe(workspace?.querySelector("canvas"));

			const first = [...(workspace?.querySelectorAll<HTMLButtonElement>("button") || [])]
				.find((control) => control.textContent === "Zoom out");
			const last = [...(workspace?.querySelectorAll<HTMLAnchorElement>("a") || [])].at(-1);
			last?.focus();
			workspace?.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", bubbles: true }));
			expect(document.activeElement).toBe(first);
			first?.focus();
			workspace?.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", shiftKey: true, bubbles: true }));
			expect(document.activeElement).toBe(last);

			await document.exitFullscreen();
			workspace?.dispatchEvent(new Event("fullscreenchange"));
			expect(document.activeElement).toBe(launch);
		} finally {
			Reflect.deleteProperty(document, "fullscreenElement");
			Reflect.deleteProperty(document, "exitFullscreen");
			Reflect.deleteProperty(HTMLElement.prototype, "requestFullscreen");
		}
	});

	it("exposes interactive canvas ARIA semantics and rotated single-pointer pan buttons on the progress map", async () => {
		class LoadedTileImage {
			private listeners = new Map<string, EventListener>();
			crossOrigin = "";
			referrerPolicy = "";
			decoding = "";
			addEventListener(type: string, listener: EventListener): void { this.listeners.set(type, listener); }
			set src(_value: string) {
				queueMicrotask(() => this.listeners.get("load")?.call(this, new Event("load")));
			}
		}
		vi.stubGlobal("Image", LoadedTileImage);
		const { mount, canvasStrokes: strokes } = startProgressView("in_progress", {
			sourceRotation: 90,
			mapTileUrl: "https://tiles.example.test/{z}/{x}/{y}.png",
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory 5 · Ardley North"));
		await vi.waitFor(() => expect(strokes.length).toBeGreaterThan(0));

		const canvas = mount.querySelector<HTMLCanvasElement>(".clm-territory-progress-canvas")!;
		expect(canvas.getAttribute("role")).toBe("application");
		expect(canvas.getAttribute("aria-roledescription")).toBe("interactive map");
		expect(canvas.getAttribute("tabindex")).toBe("0");
		expect(canvas.getAttribute("aria-label")).toContain("Territory 5 progress map");
		expect(canvas.getAttribute("aria-keyshortcuts")).toContain("ArrowUp");
		const describedBy = canvas.getAttribute("aria-describedby") || "";
		expect(describedBy).not.toBe("");
		const canvasHelpText = document.getElementById(describedBy)?.textContent || "";
		expect(canvasHelpText).toContain("Pan buttons");
		expect(canvasHelpText).toContain("Shift+Tab to go back to the map buttons, or Tab to leave the map.");
		expect(canvasHelpText).not.toContain("toolbar controls");

		const panGroup = mount.querySelector<HTMLElement>('.clm-territory-progress-map-toolbar [role="group"][aria-label="Map pan controls"]')!;
		expect(panGroup).not.toBeNull();
		const panButton = (label: string) => {
			const control = [...panGroup.querySelectorAll<HTMLButtonElement>("button")]
				.find((item) => item.textContent === label);
			expect(control).toBeDefined();
			expect(control?.disabled).toBe(false);
			expect(control?.getAttribute("aria-controls")).toBe(canvas.id);
			return control!;
		};
		const panUp = panButton("Pan up");
		const panDown = panButton("Pan down");
		const panLeft = panButton("Pan left");
		const panRight = panButton("Pan right");

		const status = mount.querySelector<HTMLElement>(".clm-territory-progress-map-status")!;
		const sampleFirstRoadPoint = () => strokes[0].points[0];
		const baseline = sampleFirstRoadPoint();

		const panAndSample = async (action: () => void) => {
			strokes.length = 0;
			action();
			await vi.waitFor(() => expect(strokes.length).toBeGreaterThan(0));
			return sampleFirstRoadPoint();
		};

		const afterUp = await panAndSample(() => panUp.click());
		expect(status.textContent).toBe("Map panned up.");
		expect(afterUp.y).toBeGreaterThan(baseline.y);
		expect(Math.abs(afterUp.x - baseline.x)).toBeLessThan(1);

		const afterDown = await panAndSample(() => panDown.click());
		expect(status.textContent).toBe("Map panned down.");
		expect(afterDown.y).toBeCloseTo(baseline.y, 1);

		const afterLeft = await panAndSample(() => panLeft.click());
		expect(status.textContent).toBe("Map panned left.");
		expect(afterLeft.x).toBeGreaterThan(baseline.x);

		const afterRight = await panAndSample(() => panRight.click());
		expect(status.textContent).toBe("Map panned right.");
		expect(afterRight.x).toBeCloseTo(baseline.x, 1);

		const afterKeyboard = await panAndSample(() => {
			canvas.dispatchEvent(new KeyboardEvent("keydown", { key: "ArrowLeft", bubbles: true }));
		});
		expect(status.textContent).toBe("Map panned with the keyboard.");
		expect(afterKeyboard.x).toBeGreaterThan(afterRight.x);
	});

	it("shows no map and no pan buttons when no S-12 map source exists", async () => {
		const { mount } = startProgressView("in_progress", { omitSource: true });
		await vi.waitFor(() => expect(mount.querySelector(".clm-territory-progress-no-map")).not.toBeNull());
		expect(mount.querySelector(".clm-territory-progress-no-map")?.textContent).toContain("No saved S-12 map source");
		expect(mount.querySelector(".clm-territory-progress-canvas")).toBeNull();
		expect(mount.querySelector('[aria-label="Map pan controls"]')).toBeNull();
		expect(mount.querySelector(".clm-territory-map-pan-button")).toBeNull();
	});

	it("repaints only the highlight on hover, and the whole map after an abandoned paint or a missing tile", async () => {
		let holdTiles = false;
		let failTiles = false;
		const held: Array<() => void> = [];
		class TileImage {
			private listeners = new Map<string, EventListener>();
			crossOrigin = "";
			referrerPolicy = "";
			decoding = "";
			addEventListener(type: string, listener: EventListener): void { this.listeners.set(type, listener); }
			set src(_value: string) {
				const type = failTiles ? "error" : "load";
				const finish = () => this.listeners.get(type)?.call(this, new Event(type));
				if (holdTiles) held.push(finish);
				else queueMicrotask(finish);
			}
		}
		vi.stubGlobal("Image", TileImage);
		const rafQueue: FrameRequestCallback[] = [];
		vi.stubGlobal("requestAnimationFrame", (callback: FrameRequestCallback) => rafQueue.push(callback));
		vi.stubGlobal("cancelAnimationFrame", () => {});
		const frames = async () => {
			for (let turn = 0; turn < 4; turn += 1) {
				for (const callback of rafQueue.splice(0)) callback(performance.now());
				await new Promise((resolve) => setTimeout(resolve, 0));
			}
		};
		let tileDraws = 0;
		const { mount, canvasStrokes } = startProgressView("in_progress", {
			mapTileUrl: "https://tiles.example.test/{z}/{x}/{y}.png",
			onDrawImage: (source) => { if (source instanceof TileImage) tileDraws += 1; },
		});
		await vi.waitFor(() => expect(mount.querySelector(".clm-territory-progress-canvas")).not.toBeNull());
		await frames();
		const click = (label: string) => [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === label)!.click();
		const row = mount.querySelector<HTMLElement>(".clm-territory-progress-road-row")!;
		const hover = async () => {
			canvasStrokes.length = 0;
			tileDraws = 0;
			row.dispatchEvent(new MouseEvent("mouseenter"));
			await frames();
			return canvasStrokes.map((stroke) => stroke.strokeStyle);
		};

		expect(await hover()).toEqual(["#0369a1"]);
		expect(tileDraws).toBe(0);
		row.dispatchEvent(new MouseEvent("mouseleave"));
		await frames();

		// Zoom out while its tiles are still loading, then straight back: the buffer now holds
		// that abandoned view's tiles, so the first view is painted again, roads and all.
		holdTiles = true;
		click("Zoom out");
		await frames();
		expect(held.length).toBeGreaterThan(0);
		click("Zoom in");
		holdTiles = false;
		canvasStrokes.length = 0;
		held.splice(0).forEach((finish) => finish());
		await frames();
		expect(canvasStrokes.map((stroke) => stroke.strokeStyle)).toContain("#15803d");

		// Tiles that failed are asked for again by the next repaint, as before.
		failTiles = true;
		// Far enough out that these tiles have not been loaded yet.
		for (let step = 0; step < 4; step += 1) click("Zoom out");
		await frames();
		failTiles = false;
		expect(await hover()).toContain("#15803d");
		expect(tileDraws).toBeGreaterThan(0);
		expect(await hover()).toEqual(["#0369a1"]);
	});

	it("renders non-default territory type badges, matches type names in search, and shows the Type filter only when multiple types exist", async () => {
		// Single type (default house_to_house): no Type filter and no type badge.
		const single = startProgressView("in_progress");
		await vi.waitFor(() => expect(single.mount.querySelector("#clm-territory-progress-detail-heading")).not.toBeNull());
		expect(single.mount.querySelector('select[name="territoryProgressTypeFilter"]')).toBeNull();
		expect(single.mount.querySelector(".clm-territory-progress-cycle-button .clm-badge.clm-territory-type")).toBeNull();
		expect(single.mount.querySelector(".clm-territory-progress-detail-header .clm-badge.clm-territory-type")).toBeNull();

		// Mixed types: Type filter appears, badges render on non-default sidebar cards and detail headers, and search/filter work.
		const mixed = startProgressView("in_progress", {
			additionalCycles: [
				{
					id: "cycle-business",
					territoryId: "territory-14",
					number: 14,
					locality: "Main Street Shops",
					territoryType: "business",
					allocationType: "service_group",
					allocationGroupId: 1,
					allocationPurpose: "field_service",
					assignedDate: "2026-08-02",
					estimatedCompletionDate: "2026-10-02",
					status: "in_progress",
					dateCompleted: null,
					current: true,
					sourceBound: true,
					roadCount: 2,
					workedRoadCount: 1,
					partialRoadCount: 0,
					progressPercent: 50,
					rowVersion: 1,
				},
				{
					id: "cycle-letter",
					territoryId: "territory-21",
					number: 21,
					locality: "Pinecrest Apartments",
					territoryType: "letter_writing",
					allocationType: "service_group",
					allocationGroupId: 1,
					allocationPurpose: "field_service",
					assignedDate: "2026-07-15",
					estimatedCompletionDate: "2026-09-15",
					status: "in_progress",
					dateCompleted: null,
					current: true,
					sourceBound: true,
					roadCount: 2,
					workedRoadCount: 0,
					partialRoadCount: 0,
					progressPercent: 0,
					rowVersion: 1,
				},
			],
		});
		await vi.waitFor(() => expect(mixed.mount.querySelectorAll(".clm-territory-progress-cycle-button").length).toBe(3));
		const typeFilter = mixed.mount.querySelector<HTMLSelectElement>('select[name="territoryProgressTypeFilter"]');
		expect(typeFilter).not.toBeNull();
		expect([...typeFilter!.options].map((option) => option.textContent)).toEqual([
			"All types",
			"House-to-house",
			"Business",
			"Letter writing",
		]);

		const buttons = [...mixed.mount.querySelectorAll<HTMLButtonElement>(".clm-territory-progress-cycle-button")];
		const bizButton = buttons.find((button) => button.textContent?.includes("Main Street Shops"))!;
		const letterButton = buttons.find((button) => button.textContent?.includes("Pinecrest Apartments"))!;
		const h2hButton = buttons.find((button) => button.textContent?.includes("Ardley North"))!;
		expect(bizButton.querySelector(".clm-badge.clm-territory-type")?.textContent).toBe("Business");
		expect(letterButton.querySelector(".clm-badge.clm-territory-type")?.textContent).toBe("Letter writing");
		expect(h2hButton.querySelector(".clm-badge.clm-territory-type")).toBeNull();

		// Filtering by Type narrows the sidebar list.
		typeFilter!.value = "business";
		typeFilter!.dispatchEvent(new Event("change"));
		const visibleItems = () => [...mixed.mount.querySelectorAll<HTMLLIElement>(".clm-territory-progress-cycle-list > li")].filter((li) => !li.hidden);
		expect(visibleItems()).toHaveLength(1);
		expect(visibleItems()[0].textContent).toContain("Main Street Shops");

		// Reset Type filter and search by type label.
		typeFilter!.value = "all";
		typeFilter!.dispatchEvent(new Event("change"));
		const searchInput = mixed.mount.querySelector<HTMLInputElement>('input[name="territoryProgressCycleSearch"]')!;
		searchInput.value = "letter writing";
		searchInput.dispatchEvent(new Event("input"));
		expect(visibleItems()).toHaveLength(1);
		expect(visibleItems()[0].textContent).toContain("Pinecrest Apartments");

		// Selecting the Business allocation shows the Business badge in the detail header.
		searchInput.value = "";
		searchInput.dispatchEvent(new Event("input"));
		bizButton.click();
		await vi.waitFor(() => expect(mixed.mount.querySelector(".clm-territory-progress-detail-header .clm-badge.clm-territory-type")?.textContent).toBe("Business"));
	});
});
