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
const rendererRevisionMatch = adminScript.match(/\bconst territoryMapRendererRevision = ([1-9][0-9]*);/);
if (!rendererRevisionMatch) throw new Error("The production territory renderer revision is missing.");
const territoryMapRendererRevision = Number(rendererRevisionMatch[1]);
const originalRequestFullscreen = Object.getOwnPropertyDescriptor(HTMLElement.prototype, "requestFullscreen");
const originalExitFullscreen = Object.getOwnPropertyDescriptor(document, "exitFullscreen");
const originalFullscreenElement = Object.getOwnPropertyDescriptor(document, "fullscreenElement");
const originalCanvasToBlob = Object.getOwnPropertyDescriptor(HTMLCanvasElement.prototype, "toBlob");
const originalCreateObjectURL = Object.getOwnPropertyDescriptor(URL, "createObjectURL");
const originalRevokeObjectURL = Object.getOwnPropertyDescriptor(URL, "revokeObjectURL");

function restoreOwnProperty(target: object, key: PropertyKey, descriptor?: PropertyDescriptor): void {
	if (descriptor) Object.defineProperty(target, key, descriptor);
	else Reflect.deleteProperty(target, key);
}

const response = (data: unknown, status = 200): Response => ({
	ok: status >= 200 && status < 300,
	status,
	headers: new Headers({ "content-type": "application/json" }),
	json: async () => structuredClone(data),
	text: async () => JSON.stringify(data),
} as Response);

type Coordinate = { lat: number; lng: number };

function territoryMapCardFixture(
	boundarySections: Coordinate[][],
	highlights: Array<{ osmWayId: string | null; name: string; points: Coordinate[] }> = [],
): Record<string, unknown> {
	return {
		territoryId: "territory-1",
		groupId: 1,
		renderedImageDataUrl: "data:image/jpeg;base64,/9j/2Q==",
		editorMetadata: {
			version: 4,
			view: { center: { lat: -29.78, lng: 10.86 }, zoom: 17, rotation: 0 },
			boundarySections,
			highlights,
			roadStyle: { color: "#15803d", opacity: 0.35 },
			attribution: "© OpenStreetMap contributors",
		},
		byteSize: 4,
		width: 1600,
		height: 800,
		capturedAt: "2026-08-04T10:30:00Z",
		createdAt: "2026-08-04 10:30:00",
		updatedAt: "2026-08-04 10:30:00",
		createdBy: 7,
		updatedBy: 7,
	};
}

function literalNullTextNodes(root: Node): Text[] {
	const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
	const matches: Text[] = [];
	for (let current = walker.nextNode(); current; current = walker.nextNode()) {
		if (current.textContent?.trim() === "null") matches.push(current as Text);
	}
	return matches;
}

function territoryCanvasContext(): CanvasRenderingContext2D {
	return {
		beginPath: vi.fn(), closePath: vi.fn(), moveTo: vi.fn(), lineTo: vi.fn(),
		fill: vi.fn(), stroke: vi.fn(), clip: vi.fn(), fillRect: vi.fn(), strokeRect: vi.fn(), clearRect: vi.fn(),
		drawImage: vi.fn(), save: vi.fn(), restore: vi.fn(), setLineDash: vi.fn(),
		translate: vi.fn(), rotate: vi.fn(), fillText: vi.fn(), strokeText: vi.fn(),
		measureText: vi.fn(() => ({ width: 42 } as TextMetrics)),
		globalCompositeOperation: "source-over",
		fillStyle: "#000", strokeStyle: "#000", lineWidth: 1, lineJoin: "miter",
		font: "10px sans-serif", textAlign: "start", textBaseline: "alphabetic",
	} as unknown as CanvasRenderingContext2D;
}

type TerritoryViewOptions = {
	boundaryAccess?: boolean;
	congregationBoundaryFails?: boolean;
	territoryCoordinates?: Coordinate[];
	territoryHighlightedRoads?: Array<{
		name: string;
		coordinates: Coordinate[];
	}>;
	territoryMapCard?: Record<string, unknown> | null;
	territoryMapCardFails?: boolean;
	territoryMapEditorBoundaryGate?: Promise<void>;
	territorySecurityGroupId?: number | null;
	territoryAllocationType?: "unassigned" | "service_group" | "midweek_group" | "circuit_overseer";
	territoryAllocationGroupId?: number | null;
	territoryAllocationPurpose?: "field_service" | "convention_campaign" | "memorial_campaign";
	territoryAllocationAssignedDate?: string | null;
	territoryAllocationEstimatedCompletionDate?: string | null;
	territoryAllocationRevision?: string;
	territoryCycleStatus?: "in_progress" | "completed";
	territoryCycleDateCompleted?: string | null;
	territoryCycleRoadCount?: number;
	territoryCycleWorkedRoadCount?: number;
	territoryCycleDetailRoadCount?: number;
	territoryCycleHasMapCard?: boolean;
	territoryCycleSourceBound?: boolean;
	territoryCycleAvailable?: boolean;
	territoryAdditionalCurrentCycles?: Array<Record<string, unknown>>;
	territoryArchivedCycles?: Array<Record<string, unknown>>;
	territoryHistoryTotal?: number;
	territoryHistoryHasMore?: boolean;
	territoryHasHistory?: boolean;
	territoryStatus?: "active" | "retired" | "transferred";
	territoryIsException?: boolean;
	additionalTerritories?: Array<Record<string, unknown>>;
	concurrentCycleReopenAfterTerritoryWrite?: boolean;
	concurrentCycleReplacementAfterTerritoryWrite?: boolean;
	refreshFailuresAfterTerritoryWrite?: number;
	authorizedGroupIds?: number[];
	onExportAuthorize?: (body: Record<string, unknown>) => void;
	onRequest?: (path: string, method: string) => void;
	onTerritoryWrite?: (body: Record<string, unknown>) => void;
	onMapCardWrite?: (body: Record<string, unknown>) => void;
	onCycleComplete?: (body: Record<string, unknown>) => void;
	onCycleReopen?: (body: Record<string, unknown>) => void;
	onRequestApprove?: (body: Record<string, unknown>) => void;
	onRequestDecline?: () => void;
	territoryRequests?: Array<Record<string, unknown>>;
	territoryRequestsFail?: boolean;
	onMapBoundaryRead?: () => void;
	onRequestUrl?: (url: URL, method: string) => void;
	mapCardBoundaryItems?: Array<Record<string, unknown>>;
	roadLookupElements?: Array<Record<string, unknown>>;
	roadLookupCoverageMode?: string;
	roadLookupUnnamedRoadsIncluded?: boolean;
	mapTileUrl?: string;
	rendererRevision?: number;
	exportCardLimit?: number;
};

const defaultTerritoryAllocationRevision = "a".repeat(64);

function startTerritoryView(options: TerritoryViewOptions = {}): HTMLElement {
	document.body.innerHTML = '<p class="clm-js-required">JavaScript required</p><div id="clm-overseer-app" data-module="territories"></div>';
	Object.assign(window, {
		CLM_OVERSEER: {
			restRoot: "https://example.test/wp-json/clm/v1/",
			nonce: "test-nonce",
			module: "territories",
			locale: "en_ZA",
			caps: { clm_manage_territories: true },
			user: { id: 7, displayName: "Test Overseer" },
			congregationProfile: { territoryServiceYearStartMonth: 9 },
			congregationProfileReadable: true,
			territoryMap: {
				rendererRevision: options.rendererRevision ?? territoryMapRendererRevision,
				exportCardLimit: options.exportCardLimit ?? 50,
				roadLookupEnabled: Array.isArray(options.roadLookupElements),
				...(options.mapTileUrl ? { tileUrl: options.mapTileUrl } : {}),
			},
		},
	});

	const territory = {
		id: "territory-1",
		number: 1,
		locality: "Knoll East",
		groupId: Object.hasOwn(options, "territorySecurityGroupId") ? options.territorySecurityGroupId : 1,
		allocationType: options.territoryAllocationType || "service_group",
		allocationGroupId: Object.hasOwn(options, "territoryAllocationGroupId") ? options.territoryAllocationGroupId : 1,
		allocationPurpose: options.territoryAllocationPurpose || "field_service",
		allocationAssignedDate: Object.hasOwn(options, "territoryAllocationAssignedDate") ? options.territoryAllocationAssignedDate : null,
		allocationEstimatedCompletionDate: Object.hasOwn(options, "territoryAllocationEstimatedCompletionDate") ? options.territoryAllocationEstimatedCompletionDate : null,
		allocationRevision: options.territoryAllocationRevision || defaultTerritoryAllocationRevision,
		coordinates: Object.hasOwn(options, "territoryCoordinates")
			? options.territoryCoordinates || []
			: [
				{ lat: -29.79, lng: 10.82 },
				{ lat: -29.78, lng: 10.83 },
				{ lat: -29.80, lng: 10.84 },
			],
		highlightedRoads: options.territoryHighlightedRoads || [],
		hasAssignmentHistory: Boolean(options.territoryHasHistory),
		status: options.territoryStatus || "active",
		isException: Boolean(options.territoryIsException),
	};
	const additionalTerritories = (options.additionalTerritories || []).map((overrides, index) => ({
		id: `territory-${index + 2}`,
		number: index + 2,
		locality: `Territory ${index + 2}`,
		groupId: 1,
		allocationType: "service_group",
		allocationGroupId: 1,
		allocationPurpose: "field_service",
		allocationAssignedDate: null,
		allocationEstimatedCompletionDate: null,
		allocationRevision: String.fromCharCode(98 + index).repeat(64),
		coordinates: [],
		highlightedRoads: [],
		hasAssignmentHistory: false,
		status: "active",
		isException: false,
		...overrides,
	}));
	const territories = [territory, ...additionalTerritories];
	let cycleStatus: "in_progress" | "completed" = options.territoryCycleStatus || "in_progress";
	let cycleDateCompleted: string | null = Object.hasOwn(options, "territoryCycleDateCompleted")
		? options.territoryCycleDateCompleted || null
		: cycleStatus === "completed" ? "2026-08-04" : null;
	let cycleVersion = 1;
	let cycleReplacementPending = false;
	let territoryWriteCommitted = false;
	let refreshFailuresRemaining = Math.max(0, options.refreshFailuresAfterTerritoryWrite || 0);
	const cycleId = "cycle-1";
	const progressRevision = "f".repeat(64);
	const progressRoadIds = [
		`road_${"1".repeat(40)}`,
		`road_${"2".repeat(40)}`,
	];
	const cycleRoadCount = () => options.territoryCycleRoadCount ?? 0;
	const cycleWorkedRoadCount = () => Math.min(cycleRoadCount(), options.territoryCycleWorkedRoadCount ?? 0);
	const allocationCycleToken = () => territory.allocationType !== "unassigned" && territory.status === "active" && !territory.isException
		? { id: cycleId, rowVersion: cycleVersion }
		: null;
	const cycleDetail = () => {
		const roadCount = options.territoryCycleDetailRoadCount ?? cycleRoadCount();
		const workedRoadCount = Math.min(roadCount, options.territoryCycleWorkedRoadCount ?? 0);
		const roads = progressRoadIds.slice(0, roadCount).map((id, index) => ({
			id,
			osmWayId: String(100 + index),
			name: `Progress Road ${index + 1}`,
			points: [
				{ lat: -29.79 + (index * 0.001), lng: 10.82 },
				{ lat: -29.78 + (index * 0.001), lng: 10.83 },
			],
		}));
		return {
			id: cycleId,
			territoryId: territory.id,
			number: territory.number,
			locality: territory.locality,
			allocationType: territory.allocationType,
			allocationGroupId: territory.allocationGroupId,
			allocationPurpose: territory.allocationPurpose,
			assignedDate: territory.allocationAssignedDate,
			estimatedCompletionDate: territory.allocationEstimatedCompletionDate,
			status: cycleStatus,
			dateCompleted: cycleDateCompleted,
			current: true,
			roadCount,
			workedRoadCount,
			progressPercent: roadCount ? Math.round(workedRoadCount * 100 / roadCount) : 0,
			hasMapCard: roadCount > 0,
			sourceBound: roadCount > 0,
			sourceChanged: false,
			rowVersion: cycleVersion,
			sourceRevision: roadCount ? progressRevision : null,
			source: roadCount ? {
				revision: progressRevision,
				capturedAt: "2026-08-04T10:00:00Z",
				view: { center: { lat: -29.785, lng: 10.825 }, zoom: 17, rotation: 0 },
				boundarySections: [[
					{ lat: -29.80, lng: 10.81 },
					{ lat: -29.77, lng: 10.81 },
					{ lat: -29.77, lng: 10.84 },
				]],
				roads,
			} : null,
			workedRoadIds: progressRoadIds.slice(0, workedRoadCount),
		};
	};
	const fetchMock = vi.fn(async (request: string | URL | Request, init?: RequestInit) => {
		const rawUrl = typeof request === "string" ? request : request instanceof URL ? request.href : request.url;
		const requestUrl = new URL(rawUrl);
		const path = requestUrl.pathname.replace(/^\/wp-json\/clm\/v1\//, "");
		const method = String(init?.method || (request instanceof Request ? request.method : "GET")).toUpperCase();
		options.onRequest?.(path, method);
		options.onRequestUrl?.(requestUrl, method);
		if (path === "territories" && method === "POST") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			options.onTerritoryWrite?.(body);
			return response({ ...territory, ...body, id: "territory-new" }, 201);
		}
		if (path === "territories/territory-1" && method === "PATCH") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			options.onTerritoryWrite?.(body);
			const hadAllocation = territory.allocationType !== "unassigned";
			const allocationChanged = [
				"allocationType", "allocationGroupId", "allocationPurpose",
				"allocationAssignedDate", "allocationEstimatedCompletionDate",
			].some((field) => Object.hasOwn(body, field) && body[field] !== territory[field as keyof typeof territory]);
			Object.assign(territory, body);
			territoryWriteCommitted = true;
			if (hadAllocation && allocationChanged) cycleVersion += 1;
			if (options.concurrentCycleReopenAfterTerritoryWrite && cycleStatus === "completed") {
				cycleStatus = "in_progress";
				cycleDateCompleted = null;
				cycleVersion += 1;
			}
			const saved = { ...territory, allocationCycleToken: allocationCycleToken() };
			if (options.concurrentCycleReplacementAfterTerritoryWrite) cycleReplacementPending = true;
			return response(saved);
		}
		if (path === "territories/territory-1/map-card" && method === "GET") {
			if (options.territoryMapCardFails) {
				return response({ code: "clm_map_card_unavailable", message: "The saved S-12 card is temporarily unavailable." }, 503);
			}
			return response(options.territoryMapCard || {
				territoryId: "territory-1",
				groupId: territory.groupId,
				renderedImageDataUrl: null,
				editorMetadata: null,
				byteSize: null,
				width: null,
				height: null,
				capturedAt: null,
				createdAt: null,
				updatedAt: null,
				createdBy: null,
				updatedBy: null,
			});
		}
		if (path === "territories/territory-1/map-card" && method === "PUT") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			options.onMapCardWrite?.(body);
			return response({
				...territoryMapCardFixture(
					((body.editorMetadata as { boundarySections?: Coordinate[][] } | undefined)?.boundarySections || []),
					((body.editorMetadata as { highlights?: Array<{ osmWayId: string | null; name: string; points: Coordinate[] }> } | undefined)?.highlights || []),
				),
				...body,
			});
		}
		if (path === "territories/map-card-boundaries" && method === "GET") {
			await options.territoryMapEditorBoundaryGate;
			options.onMapBoundaryRead?.();
			return response({
				items: options.mapCardBoundaryItems || [{
					territoryId: "territory-1",
					number: 1,
					locality: "Knoll East",
					boundarySections: [[
						{ lat: -29.79, lng: 10.82 },
						{ lat: -29.78, lng: 10.83 },
						{ lat: -29.80, lng: 10.84 },
					]],
				}],
			});
		}
		if (path === "territories/territory-1/road-lookup" && method === "POST") {
			return response({
				elements: options.roadLookupElements || [],
				unnamedRoadsIncluded: options.roadLookupUnnamedRoadsIncluded ?? true,
				coverageMode: options.roadLookupCoverageMode || "named_and_unnamed",
			});
		}
		if (path === "territories/territory-1" && method === "GET") return response(territory);
		if (path === "exports/authorize" && method === "POST") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			options.onExportAuthorize?.(body);
			return response({
				actionUrl: "https://example.test/wp-admin/admin-post.php",
				method: "POST",
				fields: {
					action: "clm_export",
					export_type: "territory-cards-pdf",
					...(body.congregationBatch === true
						? { congregation_batch: "1" }
						: Object.hasOwn(body, "allocationGroupId")
							? { allocation_group_id: String(body.allocationGroupId) }
							: { group_id: body.groupId == null ? "" : String(body.groupId) }),
					territory_ids: JSON.stringify(body.territoryIds),
					_wpnonce: "export-nonce",
				},
			});
		}
		if (path === "territories") {
			if (territoryWriteCommitted && refreshFailuresRemaining > 0) {
				refreshFailuresRemaining -= 1;
				return response({ message: "The refreshed territory list is temporarily unavailable." }, 503);
			}
			return response({ territories });
		}
		if (path === "territories/overview") {
			return response({
				today: "2026-08-04",
				serviceYear: 2026,
				stats: {
					active: 1,
					inProgress: 0,
					needsAttention: 1,
					dueSoon: 0,
					coveredThisServiceYear: 0,
					coveragePercent: 0,
				},
				territories: territories.map((item) => ({ territory: item, status: "never-worked", isCurrentlyAssigned: false })),
			});
		}
		if (path === "territory-assignments") return response({ assignments: [] });
		if (path === "territory-allocation-cycles" && method === "GET") {
			const allocated = territory.allocationType !== "unassigned" && options.territoryCycleAvailable !== false;
			const requestedHistoryLimit = requestUrl.searchParams.get("historyLimit");
			const historyLimit = requestedHistoryLimit === null
				? 100
				: Math.max(0, Number(requestedHistoryLimit) || 0);
			const archivedCycles = requestUrl.searchParams.get("includeHistory") === "1"
				? (options.territoryArchivedCycles || []).slice(0, historyLimit)
				: [];
			const currentCycles = [...(allocated ? [{
				id: cycleId,
				territoryId: territory.id,
				number: territory.number,
				locality: territory.locality,
				allocationType: territory.allocationType,
				allocationGroupId: territory.allocationGroupId,
				allocationPurpose: territory.allocationPurpose,
				assignedDate: territory.allocationAssignedDate,
				estimatedCompletionDate: territory.allocationEstimatedCompletionDate,
				status: cycleStatus,
				dateCompleted: cycleDateCompleted,
				current: true,
				roadCount: cycleRoadCount(),
				workedRoadCount: cycleWorkedRoadCount(),
				progressPercent: cycleRoadCount()
					? Math.round(cycleWorkedRoadCount() * 100 / cycleRoadCount())
					: 0,
				hasMapCard: options.territoryCycleHasMapCard ?? false,
				sourceBound: options.territoryCycleSourceBound ?? false,
				sourceChanged: false,
				rowVersion: cycleVersion,
				updatedAt: "2026-08-04 10:30:00",
			}] : []), ...(options.territoryAdditionalCurrentCycles || [])];
			const historyTotal = Math.max(
				archivedCycles.length,
				options.territoryHistoryTotal ?? (options.territoryArchivedCycles || []).length,
			);
			return response({
				stats: { today: "2026-08-04", currentCount: currentCycles.length, historyCount: historyTotal },
				cycles: [...currentCycles, ...archivedCycles],
				pagination: {
					historyOffset: 0,
					historyLimit,
					historyReturned: archivedCycles.length,
					historyTotal,
					historyHasPrevious: false,
					historyHasMore: options.territoryHistoryHasMore ?? archivedCycles.length < historyTotal,
				},
			});
		}
		if (path === `territory-allocation-cycles/${cycleId}` && method === "GET") {
			if (cycleReplacementPending) {
				cycleReplacementPending = false;
				return response({ ...cycleDetail(), current: false });
			}
			return response(cycleDetail());
		}
		if (path === "territory-allocation-cycles/cycle-1/complete" && method === "POST") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			options.onCycleComplete?.(body);
			cycleStatus = "completed";
			cycleDateCompleted = String(body.dateCompleted || "");
			cycleVersion += 1;
			return response({ id: "cycle-1", status: cycleStatus, dateCompleted: cycleDateCompleted, rowVersion: cycleVersion });
		}
		if (path === "territory-allocation-cycles/cycle-1/reopen" && method === "POST") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			options.onCycleReopen?.(body);
			cycleStatus = "in_progress";
			cycleDateCompleted = null;
			cycleVersion += 1;
			return response({ id: "cycle-1", status: cycleStatus, dateCompleted: null, rowVersion: cycleVersion });
		}
		if (path === "territory-boundaries/boundary-1") {
			if (options.congregationBoundaryFails) {
				return response({ message: "The congregation boundary service is unavailable." }, 503);
			}
			return response({
				id: "boundary-1",
				name: "Northbridge Congregation Boundary",
				coordinates: [
					{ lat: -29.82, lng: 10.79 },
					{ lat: -29.75, lng: 10.79 },
					{ lat: -29.75, lng: 10.87 },
					{ lat: -29.82, lng: 10.87 },
				],
			});
		}
		if (path === "territory-boundaries") {
			if (options.boundaryAccess === false) {
				return response({ code: "clm_congregation_scope_required", message: "Congregation scope required." }, 403);
			}
			return response({
				boundaries: [{
					id: "boundary-1",
					name: "Northbridge Congregation Boundary",
					updatedAt: "2026-08-02 10:49:10",
				}],
			});
		}
		if (path === "groups") {
			return response({
				groups: [
					{ id: 1, label: "Group 1", active: true },
					{ id: 2, label: "Group 2", active: true },
					{ id: 3, label: "Group 3", active: true },
					{ id: 4, label: "Group 4", active: true },
					{ id: 5, label: "Group 5", active: true },
					{ id: 6, label: "Inactive group", active: false },
				].filter((group) => options.authorizedGroupIds == null || options.authorizedGroupIds.includes(group.id)),
			});
		}
		if (path === "territories/overseers") return response({ overseers: [] });
		if (path === "territory-requests") {
			if (options.territoryRequestsFail) {
				return response({ code: "too_many_territory_requests", message: "There are too many territory requests to display safely." }, 413);
			}
			return response({ requests: options.territoryRequests ?? [] });
		}
		if (/^territory-requests\/.+\/approve$/.test(path) && method === "POST") {
			const body = JSON.parse(String(init?.body || "{}")) as Record<string, unknown>;
			options.onRequestApprove?.(body);
			return response({ assignment: { id: "assignment-new", territoryId: "territory-7" } });
		}
		if (/^territory-requests\/.+\/decline$/.test(path) && method === "POST") {
			options.onRequestDecline?.();
			return response({ request: { id: "request-1", status: "declined" } });
		}
		throw new Error(`Unexpected request: ${rawUrl}`);
	});
	vi.stubGlobal("fetch", fetchMock);
	window.eval(adminScript);
	return document.querySelector("#clm-overseer-app") as HTMLElement;
}

afterEach(() => {
	vi.unstubAllGlobals();
	vi.restoreAllMocks();
	document.body.replaceChildren();
	delete (window as Window & { CLM_OVERSEER?: unknown }).CLM_OVERSEER;
	restoreOwnProperty(HTMLElement.prototype, "requestFullscreen", originalRequestFullscreen);
	restoreOwnProperty(document, "exitFullscreen", originalExitFullscreen);
	restoreOwnProperty(document, "fullscreenElement", originalFullscreenElement);
	restoreOwnProperty(HTMLCanvasElement.prototype, "toBlob", originalCanvasToBlob);
	restoreOwnProperty(URL, "createObjectURL", originalCreateObjectURL);
	restoreOwnProperty(URL, "revokeObjectURL", originalRevokeObjectURL);
});

function openTerritorySubTab(mount: HTMLElement, label: string): HTMLButtonElement {
	const tab = [...mount.querySelectorAll<HTMLButtonElement>(".clm-territory-subtab")]
		.find((button) => button.textContent?.startsWith(label));
	expect(tab, `Sub-tab "${label}" should exist`).toBeDefined();
	tab?.click();
	return tab!;
}

function openToolbarAssignDialog(mount: HTMLElement): void {
	const toggle = mount.querySelector<HTMLButtonElement>(".clm-territory-action-toggle");
	expect(toggle, "Assign or issue menu toggle should exist").not.toBeNull();
	toggle?.click();
	const item = [...mount.querySelectorAll<HTMLButtonElement>('[role="menuitem"]')]
		.find((button) => button.textContent?.includes("Set group responsibility"));
	expect(item, "Set group responsibility menu item should exist").toBeDefined();
	item?.click();
}

describe("territory administrator layout", () => {
	it("renders compact sections without the long disclosure or a literal null message", async () => {
		const mount = startTerritoryView();
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		const admin = mount.querySelector<HTMLElement>(".clm-territory-admin");
		expect(admin).not.toBeNull();
		expect(admin?.querySelector(".clm-territory-admin-stats")).not.toBeNull();
		const subTabs = admin ? [...admin.querySelectorAll<HTMLButtonElement>(".clm-territory-subtab")] : [];
		expect(subTabs.map((tab) => tab.textContent?.trim())).toEqual(["Inventory", "Card requests", "History", "Boundary & map"]);
		expect(admin?.querySelector("#clm-territory-list-heading")?.textContent).toBe("Territories");
		expect(admin?.querySelector("#clm-territory-requests-heading")).toBeNull();
		expect(admin?.querySelector("#clm-territory-history-heading")).toBeNull();
		expect(admin?.querySelector("#clm-territory-boundary-heading")).toBeNull();
		expect(admin?.textContent).not.toContain("Territory geometry stays encrypted inside this WordPress installation.");
		expect(admin?.textContent).not.toContain("After Find roads is selected, it sends only one computed bounding rectangle per boundary section");
		expect(literalNullTextNodes(mount)).toEqual([]);
		const purposeBadge = admin?.querySelector<HTMLElement>(".clm-territory-purpose");
		expect(purposeBadge?.textContent).toBe("Field Service");
		expect(purposeBadge?.getAttribute("aria-label")).toBe("Purpose: Field Service");

		const buttons = admin ? [...admin.querySelectorAll("button")] : [];
		const addTerritory = buttons
			.find((button) => button.textContent === "Add territory");
		expect(addTerritory?.closest(".clm-territory-admin-section-header")).not.toBeNull();

		openTerritorySubTab(mount, "Card requests");
		expect(admin?.querySelector("#clm-territory-requests-heading")?.textContent).toBe("Card requests");

		openTerritorySubTab(mount, "History");
		expect(admin?.querySelector("#clm-territory-history-heading")?.textContent).toBe("Territory history");

		openTerritorySubTab(mount, "Boundary & map");
		expect(admin?.querySelector("#clm-territory-boundary-heading")?.textContent).toBe("Congregation boundary");
		const boundarySection = admin?.querySelector("#clm-territory-boundary-heading")?.closest(".clm-territory-admin-section");
		const masterReference = boundarySection?.querySelector<HTMLElement>(".clm-territory-map-source");
		expect(masterReference?.querySelector("h3")?.textContent).toBe("Congregation master map reference");
		expect(boundarySection?.lastElementChild).toBe(masterReference);
		expect(admin?.textContent).toContain("Northbridge Congregation Boundary");
		expect([...admin!.querySelectorAll("button")].some((button) => button.textContent === "Add congregation boundary")).toBe(false);
	});

	it("shows open card requests with approve and decline actions", async () => {
		const mount = startTerritoryView({
			territoryRequests: [{
				id: "request-1",
				territoryId: "territory-7",
				territoryNumber: 7,
				territoryLocality: "Umbilo",
				groupId: 1,
				status: "open",
				note: "Please may we work this card?",
				createdAt: "2026-08-01 00:00:00",
				updatedAt: "2026-08-01 00:00:00",
				resolvedAt: null,
			}],
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "Card requests");
		expect(mount.textContent).toContain("#7 · Umbilo");
		expect(mount.textContent).toContain("Please may we work this card?");
		const buttons = [...mount.querySelectorAll<HTMLButtonElement>("button")];
		expect(buttons.some((button) => button.textContent === "Approve")).toBe(true);
		expect(buttons.some((button) => button.textContent === "Decline")).toBe(true);
	});

	it("shows an explicit empty state when no card requests are open", async () => {
		const mount = startTerritoryView();
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "Card requests");
		expect(mount.textContent).toContain("No open card requests.");
	});

	it("approves a card request with group assignment defaults", async () => {
		const requests: string[] = [];
		let approvalBody: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			territoryRequests: [{
				id: "request-1",
				territoryId: "territory-7",
				territoryNumber: 7,
				territoryLocality: "Umbilo",
				groupId: 1,
				status: "open",
				note: null,
				createdAt: "2026-08-01 00:00:00",
				updatedAt: "2026-08-01 00:00:00",
				resolvedAt: null,
			}],
			onRequest: (path, method) => requests.push(`${method} ${path}`),
			onRequestApprove: (body) => { approvalBody = body; },
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "Card requests");

		const approve = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Approve");
		expect(approve).not.toBeUndefined();
		approve?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Approve card request"]');
		expect(dialog).not.toBeNull();
		expect(dialog?.querySelector<HTMLSelectElement>('select[name="assigneeType"]')?.value).toBe("group");
		expect(dialog?.querySelector<HTMLInputElement>('input[name="serviceYear"]')?.value).toBe("2026");
		expect(dialog?.querySelector<HTMLInputElement>('input[name="dateAssigned"]')?.value).toBe("2026-08-04");
		[...dialog!.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Approve request")?.click();
		await vi.waitFor(() => expect(requests).toContain("POST territory-requests/request-1/approve"));
		expect(approvalBody).toEqual({ assigneeType: "group", serviceYear: "2026", dateAssigned: "2026-08-04" });
	});

	it("declines a card request after confirmation", async () => {
		const requests: string[] = [];
		let declined = false;
		const mount = startTerritoryView({
			territoryRequests: [{
				id: "request-1",
				territoryId: "territory-7",
				territoryNumber: 7,
				territoryLocality: "Umbilo",
				groupId: 1,
				status: "open",
				note: null,
				createdAt: "2026-08-01 00:00:00",
				updatedAt: "2026-08-01 00:00:00",
				resolvedAt: null,
			}],
			onRequest: (path, method) => requests.push(`${method} ${path}`),
			onRequestDecline: () => { declined = true; },
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "Card requests");

		const decline = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Decline");
		expect(decline).not.toBeUndefined();
		decline?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		const confirmDialog = document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!;
		[...confirmDialog.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Decline request")?.click();
		await vi.waitFor(() => expect(requests).toContain("POST territory-requests/request-1/decline"));
		expect(declined).toBe(true);
	});

	it("approves an open-ended request with a chosen card", async () => {
		let approvalBody: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			territoryRequests: [{
				id: "request-any",
				territoryId: null,
				territoryNumber: null,
				territoryLocality: null,
				groupId: 1,
				status: "open",
				note: null,
				createdAt: "2026-08-01 00:00:00",
				updatedAt: "2026-08-01 00:00:00",
				resolvedAt: null,
			}],
			onRequestApprove: (body) => { approvalBody = body; },
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "Card requests");
		await vi.waitFor(() => expect(mount.textContent).toContain("Any available card"));
		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Approve")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Approve card request"]');
		const card = dialog?.querySelector<HTMLSelectElement>('select[name="territoryId"]');
		expect(card).not.toBeNull();
		const choice = [...card!.options].find((option) => option.value !== "");
		expect(choice).not.toBeUndefined();
		card!.value = choice!.value;
		[...dialog!.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Approve request")?.click();
		await vi.waitFor(() => expect(approvalBody).not.toBeNull());
		expect(approvalBody).toMatchObject({ assigneeType: "group", territoryId: choice!.value });
	});

	it("keeps the territory screen usable when card requests fail to load", async () => {
		const mount = startTerritoryView({ territoryRequestsFail: true });
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "Card requests");
		await vi.waitFor(() => expect(mount.textContent).toContain("Card requests could not be loaded"));
		expect(mount.textContent).toContain("Card requests");
	});

	it("keeps map actions visible and groups PDF exports in a native disclosure", async () => {
		const mount = startTerritoryView();
		await vi.waitFor(() => expect(mount.textContent).toContain("Export PDFs"));

		const toolbar = mount.querySelector<HTMLElement>(".clm-territory-map-card-toolbar");
		const exportOptions = toolbar?.querySelector<HTMLDetailsElement>("details.clm-territory-map-export-options");
		const summary = exportOptions?.querySelector<HTMLElement>(":scope > summary");
		expect(exportOptions).not.toBeNull();
		expect(exportOptions?.open).toBe(false);
		expect(exportOptions?.firstElementChild).toBe(summary);
		expect(summary?.textContent).toBe("Export PDFs");
		const chevron = summary?.querySelector<HTMLElement>(".clm-territory-map-export-chevron");
		expect(chevron?.getAttribute("aria-hidden")).toBe("true");
		expect(chevron?.textContent).toBe("");
		expect(summary?.getAttribute("role")).toBeNull();
		expect(summary?.hasAttribute("aria-expanded")).toBe(false);
		expect(summary?.tabIndex).toBe(0);
		summary?.focus();
		expect(document.activeElement).toBe(summary);
		summary?.click();
		expect(exportOptions?.open).toBe(true);

		const action = (label: string) => [...(toolbar?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === label);
		for (const label of ["Create or edit S-12 card", "Preview saved card", "Explore all boundaries"]) {
			expect(action(label)?.closest("details")).toBeNull();
		}
		for (const label of ["Export this card PDF", "Export all cards PDF", "Export active group PDF"]) {
			expect(action(label)?.closest("details")).toBe(exportOptions);
		}
		const toolbarActions = toolbar?.querySelector<HTMLElement>(".clm-territory-map-card-toolbar-controls > .clm-toolbar");
		expect([...(toolbarActions?.children || [])].map((control) => {
			if (control.querySelector('select[name="territoryMapCardId"]')) return "Territory";
			if (control instanceof HTMLDetailsElement) return control.querySelector(":scope > summary")?.textContent;
			return control.textContent;
		})).toEqual([
			"Territory",
			"Create or edit S-12 card",
			"Preview saved card",
			"Explore all boundaries",
			"Export PDFs",
		]);
		expect([...exportOptions!.querySelectorAll<HTMLButtonElement>("button")].map((control) => control.textContent)).toEqual([
			"Export this card PDF",
			"Export all cards PDF",
			"Export active group PDF",
		]);
		expect(exportOptions?.querySelector('select[name="territoryMapCardGroupId"]')).not.toBeNull();
		expect(exportOptions?.textContent).toContain("Missing saved snapshots use current geometry");
		summary?.click();
		expect(exportOptions?.open).toBe(false);
	});

	it("explains unavailable group exports inside the compact export disclosure", async () => {
		const mount = startTerritoryView({
			territoryAllocationType: "unassigned",
			territoryAllocationGroupId: null,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Export PDFs"));

		const exportOptions = mount.querySelector<HTMLDetailsElement>("details.clm-territory-map-export-options");
		expect(exportOptions?.querySelector('select[name="territoryMapCardGroupId"]')).toBeNull();
		expect([...exportOptions!.querySelectorAll("button")].some((button) => button.textContent === "Export this card PDF")).toBe(true);
		expect([...exportOptions!.querySelectorAll("button")].some((button) => button.textContent === "Export all cards PDF")).toBe(true);
		expect(exportOptions?.textContent).toContain("Assign at least one active territory to a service group");
	});

	it("uses the server-enforced batch cap for disclosure copy and client-side rejection", async () => {
		let exportPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			exportCardLimit: 2,
			territoryAllocationType: "unassigned",
			territoryAllocationGroupId: null,
			additionalTerritories: [{}, {}],
			onExportAuthorize: (body) => { exportPayload = body; },
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Export PDFs"));

		const exportOptions = mount.querySelector<HTMLDetailsElement>("details.clm-territory-map-export-options");
		expect(exportOptions?.textContent).toContain("up to 2 cards per file");
		[...exportOptions!.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Export all cards PDF")?.click();

		await vi.waitFor(() => expect(mount.textContent).toContain("One PDF can contain at most 2."));
		expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull();
		expect(exportPayload).toBeNull();
	});

	it("keeps a mismatched renderer editor visible but blocks preview and save guidance", async () => {
		vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(territoryCanvasContext());
		const mount = startTerritoryView({ rendererRevision: territoryMapRendererRevision + 1 });
		await vi.waitFor(() => expect(mount.textContent).toContain("Create or edit S-12 card"));

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Create or edit S-12 card")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Create territory 1 S-12 card"]')).not.toBeNull();
		});

		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Create territory 1 S-12 card"]');
		expect(dialog?.querySelector(".clm-territory-map-renderer-error")?.textContent)
			.toContain("Keep this editor open as a reference for any unsaved points");
		const preview = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Preview S-12 card");
		expect(preview?.disabled).toBe(true);
		expect(dialog?.textContent).toContain("This page cannot preview or save a replacement snapshot");
		await new Promise((resolve) => window.setTimeout(resolve, 20));
	});

	it("offers an explicit whole-road replacement with independently selectable junction blocks", async () => {
		vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(territoryCanvasContext());
		vi.spyOn(HTMLCanvasElement.prototype, "toDataURL").mockReturnValue("data:image/jpeg;base64,/9j/2Q==");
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
		const mapCardWrites: Array<Record<string, unknown>> = [];
		const boundary = [
			{ lat: -29.86, lng: 10.80 },
			{ lat: -29.86, lng: 10.82 },
			{ lat: -29.84, lng: 10.82 },
			{ lat: -29.84, lng: 10.80 },
		];
		const west = { lat: -29.85, lng: 10.801 };
		const junction = { lat: -29.85, lng: 10.81 };
		const east = { lat: -29.85, lng: 10.819 };
		const mount = startTerritoryView({
			mapTileUrl: "https://tiles.example.test/{z}/{x}/{y}.png",
			onMapCardWrite: (body) => { mapCardWrites.push(body); },
			territoryMapCard: territoryMapCardFixture([boundary], [
				{ osmWayId: "301", name: "Brackett Road", points: [west, junction, east] },
			]),
			roadLookupElements: [
				{
					id: "301", tags: { name: "Brackett Road" }, nodeIds: ["1", "2", "3"],
					geometry: [
						{ lat: west.lat, lon: west.lng },
						{ lat: junction.lat, lon: junction.lng },
						{ lat: east.lat, lon: east.lng },
					],
				},
				{
					id: "302", tags: { name: "Nelson Road" }, nodeIds: ["4", "2"],
					geometry: [
						{ lat: -29.845, lon: 10.81 },
						{ lat: junction.lat, lon: junction.lng },
					],
				},
			],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Create or edit S-12 card"));
		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Create or edit S-12 card")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1 S-12 card"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1 S-12 card"]');
		const findRoads = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Find roads inside boundary");
		expect(findRoads?.disabled).toBe(false);
		findRoads?.click();

		await vi.waitFor(() => expect(dialog?.textContent).toContain("selected whole-road highlight can be replaced"));
		expect(dialog?.textContent).toContain("Existing Worked or Partial marks on a replaced whole road are never copied");
		const bartlettControls = [...(dialog?.querySelectorAll<HTMLInputElement>('.clm-territory-road-results input[type="checkbox"]') || [])]
			.filter((control) => control.closest("label")?.textContent?.includes("Brackett Road · block"));
		expect(bartlettControls).toHaveLength(2);
		expect(bartlettControls.every((control) => control.disabled)).toBe(true);
		const replace = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Replace with 2 trackable blocks");
		replace?.focus();
		expect(document.activeElement).toBe(replace);
		replace?.click();

		await vi.waitFor(() => expect(dialog?.textContent).not.toContain("selected whole-road highlight can be replaced"));
		const replacedControls = [...(dialog?.querySelectorAll<HTMLInputElement>('.clm-territory-road-results input[type="checkbox"]') || [])]
			.filter((control) => control.closest("label")?.textContent?.includes("Brackett Road · block"));
		expect(replacedControls).toHaveLength(2);
		expect(replacedControls.every((control) => control.checked && !control.disabled)).toBe(true);
		expect(document.activeElement).toBe(replacedControls[0]);
		replacedControls[1].click();
		expect(replacedControls[0].checked).toBe(true);
		expect(replacedControls[1].checked).toBe(false);
		const saveCard = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Save updated card");
		expect(saveCard).toBeDefined();
		await vi.waitFor(() => expect(saveCard?.disabled).toBe(false));
		saveCard?.click();
		await vi.waitFor(() => expect(mapCardWrites).toHaveLength(1));
		const mapCardWrite = mapCardWrites[0];
		const savedHighlights = (mapCardWrite?.editorMetadata as {
			highlights?: Array<{ osmWayId: string | null; name: string; points: Coordinate[] }>;
		} | undefined)?.highlights || [];
		expect(savedHighlights).toEqual([
			{ osmWayId: "301", name: "Brackett Road", points: [west, junction] },
		]);
		expect(savedHighlights.some((highlight) => highlight.points.length === 3)).toBe(false);
		await vi.waitFor(() => expect(dialog?.isConnected).toBe(false));
		await new Promise((resolve) => window.setTimeout(resolve, 20));
	});

	it.each([
		{ savedWayId: "301", source: "an older provider road" },
		{ savedWayId: null, source: "a legacy whole-road trace" },
	])("blocks overlapping replacement blocks from $source until they are explicitly removed", async ({ savedWayId }) => {
		vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(territoryCanvasContext());
		const boundary = [
			{ lat: -29.86, lng: 10.80 },
			{ lat: -29.86, lng: 10.82 },
			{ lat: -29.84, lng: 10.82 },
			{ lat: -29.84, lng: 10.80 },
		];
		const west = { lat: -29.85, lng: 10.801 };
		const oldMiddle = { lat: -29.849, lng: 10.81 };
		const junction = { lat: -29.85, lng: 10.81 };
		const east = { lat: -29.85, lng: 10.819 };
		const mount = startTerritoryView({
			territoryMapCard: territoryMapCardFixture([boundary], [
				{ osmWayId: savedWayId, name: "Brackett Road", points: [west, oldMiddle, east] },
			]),
			roadLookupElements: [
				{
					id: "401", tags: { name: "Brackett Road" }, nodeIds: ["1", "2", "3"],
					geometry: [
						{ lat: west.lat, lon: west.lng },
						{ lat: junction.lat, lon: junction.lng },
						{ lat: east.lat, lon: east.lng },
					],
				},
				{
					id: "402", tags: { name: "Nelson Road" }, nodeIds: ["4", "2"],
					geometry: [{ lat: -29.845, lon: 10.81 }, { lat: junction.lat, lon: junction.lng }],
				},
			],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Create or edit S-12 card"));
		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Create or edit S-12 card")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1 S-12 card"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1 S-12 card"]');
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Find roads inside boundary")?.click();

		await vi.waitFor(() => expect(dialog?.textContent).toContain("selected road highlight no longer matches"));
		let blockControls = [...(dialog?.querySelectorAll<HTMLInputElement>('input[data-road-way-id="401"]') || [])];
		expect(blockControls).toHaveLength(2);
		expect(blockControls.every((control) => control.disabled)).toBe(true);
		const removeOlder = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Remove 1 older road highlight");
		removeOlder?.focus();
		removeOlder?.click();

		await vi.waitFor(() => expect(dialog?.textContent).not.toContain("selected road highlight no longer matches"));
		blockControls = [...(dialog?.querySelectorAll<HTMLInputElement>('input[data-road-way-id="401"]') || [])];
		expect(blockControls.every((control) => !control.disabled && !control.checked)).toBe(true);
		expect(document.activeElement).toBe(blockControls[0]);
	});

	it.each(["named_only_provider_fallback", "named_only_large_boundary"])(
		"preserves saved unnamed roads during incomplete %s lookup coverage",
		async (coverageMode) => {
			vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(territoryCanvasContext());
			const boundary = [
				{ lat: -29.86, lng: 10.80 },
				{ lat: -29.86, lng: 10.82 },
				{ lat: -29.84, lng: 10.82 },
				{ lat: -29.84, lng: 10.80 },
			];
			const savedUnnamed = {
				osmWayId: "777", name: "Unnamed residential road",
				points: [{ lat: -29.858, lng: 10.802 }, { lat: -29.857, lng: 10.803 }],
			};
			const mount = startTerritoryView({
				territoryMapCard: territoryMapCardFixture([boundary], [savedUnnamed]),
				roadLookupCoverageMode: coverageMode,
				roadLookupUnnamedRoadsIncluded: false,
				roadLookupElements: [{
					id: "401", tags: { name: "Brackett Road" }, nodeIds: ["1", "2"],
					geometry: [
						{ lat: -29.85, lon: 10.805 },
						{ lat: -29.85, lon: 10.815 },
					],
				}],
			});
			await vi.waitFor(() => expect(mount.textContent).toContain("Create or edit S-12 card"));
			[...mount.querySelectorAll<HTMLButtonElement>("button")]
				.find((button) => button.textContent === "Create or edit S-12 card")?.click();
			await vi.waitFor(() => {
				expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1 S-12 card"]')).not.toBeNull();
			});
			const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1 S-12 card"]');
			[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
				.find((button) => button.textContent === "Find roads inside boundary")?.click();

			await vi.waitFor(() => expect(dialog?.textContent).toContain("Trackable road blocks found (1)"));
			expect(dialog?.textContent).not.toContain("older road highlight");
			const control = dialog?.querySelector<HTMLInputElement>('input[data-road-way-id="401"]');
			expect(control?.disabled).toBe(false);
			expect(control?.checked).toBe(false);
		},
	);

	it("shows multipart saved S-12 geometry with its closing vertex without copying it into an unrelated territory update", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const closedSection = [
			{ lat: -29.7901, lng: 10.8201 },
			{ lat: -29.7801, lng: 10.8301 },
			{ lat: -29.8001, lng: 10.8401 },
		];
		const boundarySections = [
			[...closedSection, { ...closedSection[0] }],
			[
				{ lat: -29.7501, lng: 10.9001 },
				{ lat: -29.7401, lng: 10.9101 },
				{ lat: -29.7601, lng: 10.9201 },
			],
		];
		const highlightedRoadPoints = [
			{ lat: -29.789, lng: 10.821 },
			{ lat: -29.785, lng: 10.829 },
		];
		const mount = startTerritoryView({
			territoryCoordinates: [],
			territoryHighlightedRoads: [],
			territoryMapCard: territoryMapCardFixture(boundarySections, [
				{ osmWayId: null, name: "Ridge Road", points: highlightedRoadPoints },
			]),
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		expect(dialog?.querySelector(".clm-geometry-editor")).toBeNull();
		expect(dialog?.textContent).toContain("Ridge Road");
		expect(dialog?.querySelector(".clm-territory-map-renderer-warning")?.textContent)
			.toContain("does not have verified map-renderer tracking");
		const boundaryCoordinates = [...(dialog?.querySelectorAll<HTMLTextAreaElement>("textarea[readonly]") || [])]
			.find((textarea) => textarea.getAttribute("aria-label")?.includes("boundary section coordinates"));
		const roadCoordinates = [...(dialog?.querySelectorAll<HTMLTextAreaElement>("textarea[readonly]") || [])]
			.find((textarea) => textarea.getAttribute("aria-label")?.includes("highlighted-road coordinates"));
		const displayedBoundarySections = JSON.parse(boundaryCoordinates?.value || "null") as typeof boundarySections;
		expect(displayedBoundarySections).toEqual(boundarySections);
		expect(displayedBoundarySections[0]).toHaveLength(4);
		expect(displayedBoundarySections[0][3]).toEqual(displayedBoundarySections[0][0]);
		expect(JSON.parse(roadCoordinates?.value || "null")).toEqual([{
			name: "Ridge Road",
			coordinates: highlightedRoadPoints,
		}]);
		expect([...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.some((button) => /edit.*s-12/i.test(button.textContent || ""))).toBe(true);

		const locality = dialog?.querySelector<HTMLInputElement>('input[name="locality"]');
		if (locality) locality.value = "Knoll South";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(writtenPayload).not.toBeNull());
		expect(writtenPayload).toMatchObject({ locality: "Knoll South" });
		expect(writtenPayload).not.toHaveProperty("coordinates");
		expect(writtenPayload).not.toHaveProperty("highlightedRoads");
	});

	it("protects map geometry when the saved S-12 lookup fails while allowing other territory details to update", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			territoryMapCardFails: true,
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		expect(dialog?.querySelector(".clm-territory-saved-map-geometry.is-unavailable")).not.toBeNull();
		expect(dialog?.textContent).toContain("S-12 boundary temporarily unavailable");
		expect(dialog?.querySelector(".clm-geometry-editor")).toBeNull();

		const locality = dialog?.querySelector<HTMLInputElement>('input[name="locality"]');
		if (locality) locality.value = "Knoll North";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(writtenPayload).not.toBeNull());
		expect(writtenPayload).toMatchObject({ locality: "Knoll North" });
		expect(writtenPayload).not.toHaveProperty("coordinates");
		expect(writtenPayload).not.toHaveProperty("highlightedRoads");
	});

	it("keeps legacy snapshot guidance compatible with a retired territory", async () => {
		const mount = startTerritoryView({
			territoryStatus: "retired",
			territoryMapCard: territoryMapCardFixture([[
				{ lat: -29.7901, lng: 10.8201 },
				{ lat: -29.7801, lng: 10.8301 },
				{ lat: -29.8001, lng: 10.8401 },
			]]),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});

		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		expect(dialog?.textContent).toContain("Retired and exception territories cannot have their S-12 card edited");
		expect(dialog?.querySelector(".clm-territory-map-renderer-warning")?.textContent)
			.toContain("If the territory is eligible for card editing");
		expect([...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.some((button) => button.textContent === "Edit S-12 card")).toBe(false);
	});

	it("keeps a dirty Edit territory dialog open when opening the S-12 editor is declined", async () => {
		const requests: string[] = [];
		const mount = startTerritoryView({
			territoryMapCard: territoryMapCardFixture([[
				{ lat: -29.7901, lng: 10.8201 },
				{ lat: -29.7801, lng: 10.8301 },
				{ lat: -29.8001, lng: 10.8401 },
			]]),
			onRequest: (path, method) => { requests.push(`${method} ${path}`); },
		});
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const locality = dialog?.querySelector<HTMLInputElement>('input[name="locality"]');
		if (locality) locality.value = "Unsaved locality";
		const editMapCard = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Edit S-12 card");
		const requestCount = requests.length;
		editMapCard?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		const confirmDialog = document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!;
		expect(confirmDialog.textContent).toContain("Discard unsaved territory detail changes and open the S-12 card editor?");
		[...confirmDialog.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Cancel")?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull());

		expect(dialog?.isConnected).toBe(true);
		expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1 S-12 card"]')).toBeNull();
		expect(requests).toHaveLength(requestCount);
		expect(editMapCard?.disabled).toBe(false);
		expect(editMapCard?.hasAttribute("aria-busy")).toBe(false);
	});

	it("does not open the S-12 editor after the loading Edit territory dialog is cancelled", async () => {
		let releaseBoundaryLookup = () => {};
		const boundaryGate = new Promise<void>((resolve) => { releaseBoundaryLookup = resolve; });
		const mount = startTerritoryView({
			territoryMapCard: territoryMapCardFixture([[
				{ lat: -29.7901, lng: 10.8201 },
				{ lat: -29.7801, lng: 10.8301 },
				{ lat: -29.8001, lng: 10.8401 },
			]]),
			territoryMapEditorBoundaryGate: boundaryGate,
		});
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const editMapCard = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Edit S-12 card");
		editMapCard?.focus();
		editMapCard?.click();
		await vi.waitFor(() => expect(editMapCard?.getAttribute("aria-busy")).toBe("true"));
		expect(editMapCard?.disabled).toBe(false);
		expect(editMapCard?.getAttribute("aria-disabled")).toBe("true");
		expect(document.activeElement).toBe(editMapCard);
		expect([...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Update territory")?.disabled).toBe(true);

		editMapCard?.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
		expect(dialog?.isConnected).toBe(false);
		releaseBoundaryLookup();
		await new Promise((resolve) => window.setTimeout(resolve, 0));
		expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).toBeNull();
		expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1 S-12 card"]')).toBeNull();
	});

	it("opens the congregation-wide boundary explorer lazily and mutes cards without hiding them", async () => {
		let boundaryReads = 0;
		const context = territoryCanvasContext();
		vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(context);
		const mount = startTerritoryView({ onMapBoundaryRead: () => { boundaryReads += 1; } });
		await vi.waitFor(() => expect(mount.textContent).toContain("Explore all boundaries"));

		const launch = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Explore all boundaries");
		expect(boundaryReads).toBe(0);
		expect(document.querySelector(".clm-territory-boundary-explorer-dialog")).toBeNull();
		launch?.focus();
		launch?.click();

		await vi.waitFor(() => {
			expect(document.querySelector(".clm-territory-boundary-explorer-dialog")).not.toBeNull();
		});
		expect(boundaryReads).toBe(1);
		const dialog = document.querySelector<HTMLElement>(".clm-territory-boundary-explorer-dialog");
		expect(dialog?.textContent).not.toContain("Amber hatching marks parts of the congregation boundary");
		expect(dialog?.querySelector("#clm-territory-boundary-explorer-gap-help")).toBeNull();
		expect(dialog?.textContent).toContain("1 of 1 mapped card highlighted");
		const search = dialog?.querySelector<HTMLInputElement>('input[type="search"]');
		if (search) search.value = "Knoll";
		const enter = new KeyboardEvent("keydown", { key: "Enter", bubbles: true, cancelable: true });
		search?.dispatchEvent(enter);
		expect(enter.defaultPrevented).toBe(true);
		expect(document.querySelector(".clm-territory-boundary-explorer-dialog")).toBe(dialog);
		const canvas = dialog?.querySelector<HTMLCanvasElement>(".clm-territory-boundary-explorer-canvas");
		const browserZoom = new WheelEvent("wheel", { deltaY: -100, ctrlKey: true, bubbles: true, cancelable: true });
		canvas?.dispatchEvent(browserZoom);
		expect(browserZoom.defaultPrevented).toBe(false);
		const zoomValue = dialog?.querySelector<HTMLElement>(".clm-territory-boundary-explorer-zoom");
		if (!canvas || !zoomValue) throw new Error("The boundary explorer zoom controls are missing");
		const readZoom = () => Number(String(zoomValue.textContent || "").replace(/^Zoom\s+/, ""));
		const initialZoom = readZoom();
		expect(Number.isFinite(initialZoom)).toBe(true);
		vi.useFakeTimers();
		try {
			const firstMapZoom = new WheelEvent("wheel", { deltaY: -2, deltaMode: 1, bubbles: true, cancelable: true });
			canvas.dispatchEvent(firstMapZoom);
			expect(firstMapZoom.defaultPrevented).toBe(true);
			await vi.advanceTimersByTimeAsync(80);
			canvas.dispatchEvent(new WheelEvent("wheel", { deltaY: -1, deltaMode: 1, bubbles: true, cancelable: true }));
			await vi.advanceTimersByTimeAsync(119);
			expect(readZoom()).toBe(initialZoom);
			await vi.advanceTimersByTimeAsync(1);
			expect(readZoom()).toBeCloseTo(initialZoom + 0.25, 8);

			// A new gesture in the opposite direction must not consume stale
			// deltas left behind by the previous trackpad burst.
			canvas.dispatchEvent(new WheelEvent("wheel", { deltaY: 3, deltaMode: 1, bubbles: true, cancelable: true }));
			await vi.advanceTimersByTimeAsync(120);
			expect(readZoom()).toBe(initialZoom);
		} finally {
			vi.useRealTimers();
		}
		const zoomInButton = [...dialog!.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Zoom in");
		const zoomOutButton = [...dialog!.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Zoom out");
		expect(zoomInButton?.getAttribute("aria-label")).toBe("Zoom in one quarter level");
		expect(zoomOutButton?.getAttribute("aria-label")).toBe("Zoom out one quarter level");
		zoomInButton?.click();
		expect(readZoom()).toBeCloseTo(initialZoom + 0.25, 8);
		zoomOutButton?.click();
		expect(readZoom()).toBe(initialZoom);

		const keyboardZoomIn = new KeyboardEvent("keydown", { key: "+", bubbles: true, cancelable: true });
		canvas.dispatchEvent(keyboardZoomIn);
		expect(keyboardZoomIn.defaultPrevented).toBe(true);
		expect(readZoom()).toBeCloseTo(initialZoom + 0.25, 8);
		const keyboardZoomOut = new KeyboardEvent("keydown", { key: "-", bubbles: true, cancelable: true });
		canvas.dispatchEvent(keyboardZoomOut);
		expect(keyboardZoomOut.defaultPrevented).toBe(true);
		expect(readZoom()).toBe(initialZoom);
		const row = dialog?.querySelector<HTMLElement>(".clm-territory-boundary-explorer-row:not(.is-missing)");
		const toggle = row?.querySelector<HTMLInputElement>('input[type="checkbox"]');
		expect(toggle?.checked).toBe(true);
		toggle?.click();
		expect(row?.classList.contains("is-muted")).toBe(true);
		expect(row?.textContent).toContain("Muted · still shown in grey");
		expect(dialog?.textContent).toContain("0 of 1 mapped card highlighted");
		expect(boundaryReads).toBe(1);

		[...dialog!.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Highlight all")?.click();
		expect(toggle?.checked).toBe(true);
		expect(row?.classList.contains("is-muted")).toBe(false);
		expect(boundaryReads).toBe(1);

		[...dialog!.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Close")?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-territory-boundary-explorer-dialog")).toBeNull());
		expect(document.activeElement).toBe(launch);
	});

	it("keeps the unavailable gap explanation inside the full-screen map panel", async () => {
		const context = territoryCanvasContext();
		vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(context);
		const mount = startTerritoryView({ congregationBoundaryFails: true });
		await vi.waitFor(() => expect(mount.textContent).toContain("Explore all boundaries"));

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Explore all boundaries")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector(".clm-territory-boundary-explorer-dialog")).not.toBeNull();
		});

		const dialog = document.querySelector<HTMLElement>(".clm-territory-boundary-explorer-dialog");
		const mapPanel = dialog?.querySelector<HTMLElement>(".clm-territory-boundary-explorer-map");
		const gapControl = [...(dialog?.querySelectorAll<HTMLInputElement>('input[type="checkbox"]') || [])]
			.find((control) => String(control.getAttribute("aria-label")).startsWith("Highlight possible gaps unavailable."));
		expect(gapControl?.disabled).toBe(true);
		const descriptionId = gapControl?.getAttribute("aria-describedby");
		expect(descriptionId).toBeTruthy();
		const explanation = descriptionId ? dialog?.querySelector<HTMLElement>(`#${descriptionId}`) : null;
		expect(explanation?.textContent).toContain("could not be loaded for gap highlighting");
		expect(mapPanel?.contains(explanation || null)).toBe(true);
		expect(dialog?.textContent).not.toContain("Amber hatching marks parts of the congregation boundary");
		// Left open, this map would also answer the next test's full-screen changes and draw on its canvas.
		[...dialog!.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Close")?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-territory-boundary-explorer-dialog")).toBeNull());
	});

	it("keeps the explorer map scrollable when fixed controls leave a short stage", () => {
		const dialogRules = [...adminStyles.matchAll(/\.clm-territory-boundary-explorer-dialog\s*\{([^}]*)\}/g)]
			.map((match) => match[1]);
		expect(dialogRules).toHaveLength(2);
		expect(dialogRules[0]).toContain("width: min(1800px, 100%)");
		expect(dialogRules[1]).toContain("width: 100%");
		for (const rule of dialogRules) {
			expect(rule).toContain("height: 100%");
			expect(rule).toContain("max-height: 100%");
			expect(rule).not.toMatch(/100[ds]?v[wh]/);
		}
		const mapRule = [...adminStyles.matchAll(/\.clm-territory-boundary-explorer-map\s*\{([^}]*)\}/g)]
			.map((match) => match[1])
			.find((rule) => rule.includes("grid-template-rows")) || "";
		expect(mapRule).toContain("grid-template-rows: auto minmax(260px, 1fr) auto auto");
		expect(mapRule).toContain("overflow: auto");
		expect(mapRule).toContain("overscroll-behavior: contain");
		expect(adminStyles).toMatch(/\.clm-territory-boundary-explorer-toolbar,\s*\.clm-territory-boundary-explorer-toolbar \*\s*\{[^}]*user-select:\s*none;/);
	});

	it("shows compact card names, supports full screen, and exports bounded high-definition PNG shapes", async () => {
		const context = territoryCanvasContext();
		const attributionPaints: Array<{ text: string; font: string; x: number; maxWidth?: number }> = [];
		const exportLegendFonts: string[] = [];
		const fillRectStyles: Array<string | CanvasGradient | CanvasPattern> = [];
		const paintSequence: string[] = [];
		const customRoadLabelPaints: string[] = [];
		const customRoadNames = new Set(["Brackett Road", "Nelson Road", "Richmond Road"]);
		const boundaryRequestUrls: URL[] = [];
		context.fillRect = vi.fn(() => fillRectStyles.push(context.fillStyle));
		context.stroke = vi.fn(() => {
			if (context.strokeStyle === "#172554") paintSequence.push("congregation-boundary");
		});
		context.measureText = vi.fn((text: string) => {
			const fontSize = Number(context.font.match(/([0-9.]+)px/)?.[1]) || 10;
			return { width: String(text).length * fontSize * 0.58 } as TextMetrics;
		});
		context.strokeText = vi.fn((text: string) => {
			if (customRoadNames.has(text)) customRoadLabelPaints.push(`stroke:${text}`);
		});
		context.fillText = vi.fn((text: string, x: number, _y: number, maxWidth?: number) => {
			if (text === "Highlighted card") {
				exportLegendFonts.push(context.font);
				paintSequence.push("export-annotation");
			}
			if (customRoadNames.has(text)) customRoadLabelPaints.push(`fill:${text}`);
			if (/Knoll|East/.test(text)) paintSequence.push("card-label");
			if (text === "Map data © OpenStreetMap contributors · ODbL · https://www.openstreetmap.org/copyright") {
				attributionPaints.push({ text, font: context.font, x, maxWidth });
			}
		});
		vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(context);
		let stageSize = { width: 320, height: 260 };
		vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function getBoundingClientRect(this: HTMLElement) {
			if (this.classList.contains("clm-territory-boundary-explorer-stage")) {
				return {
					x: 0, y: 0, top: 0, left: 0, right: stageSize.width, bottom: stageSize.height,
					width: stageSize.width, height: stageSize.height, toJSON: () => ({}),
				} as DOMRect;
			}
			return { x: 0, y: 0, top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0, toJSON: () => ({}) } as DOMRect;
		});
		class ImmediateResizeObserver {
			constructor(private readonly callback: ResizeObserverCallback) {}
			observe(): void { this.callback([], this as unknown as ResizeObserver); }
			disconnect(): void {}
			unobserve(): void {}
		}
		vi.stubGlobal("ResizeObserver", ImmediateResizeObserver);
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

		let fullscreenElement: Element | null = null;
		Object.defineProperty(document, "fullscreenElement", {
			configurable: true,
			get: () => fullscreenElement,
		});
		Object.defineProperty(HTMLElement.prototype, "requestFullscreen", {
			configurable: true,
			value: vi.fn(async function requestFullscreen() {
				fullscreenElement = document.querySelector(".clm-territory-boundary-explorer-map");
				document.dispatchEvent(new Event("fullscreenchange", { bubbles: true }));
			}),
		});
		const exitFullscreen = vi.fn(async () => {
			fullscreenElement = null;
			document.dispatchEvent(new Event("fullscreenchange", { bubbles: true }));
		});
		Object.defineProperty(document, "exitFullscreen", { configurable: true, value: exitFullscreen });

		const exportedSizes: Array<[number, number]> = [];
		Object.defineProperty(HTMLCanvasElement.prototype, "toBlob", {
			configurable: true,
			value: vi.fn(function toBlob(this: HTMLCanvasElement, callback: BlobCallback) {
				exportedSizes.push([this.width, this.height]);
				callback(new Blob(["png"], { type: "image/png" }));
			}),
		});
		const createObjectURL = vi.fn(() => "blob:territory-coverage-map");
		const revokeObjectURL = vi.fn();
		Object.defineProperty(URL, "createObjectURL", { configurable: true, value: createObjectURL });
		Object.defineProperty(URL, "revokeObjectURL", { configurable: true, value: revokeObjectURL });
		const downloadedNames: string[] = [];
		const downloadClick = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function download(this: HTMLAnchorElement) {
			downloadedNames.push(this.download);
		});

		const mount = startTerritoryView({
			mapTileUrl: "https://tiles.example.test/{z}/{x}/{y}.png",
			onRequestUrl: (url) => {
				if (url.pathname.endsWith("/territories/map-card-boundaries")) boundaryRequestUrls.push(url);
			},
			mapCardBoundaryItems: [{
				territoryId: "territory-1",
				number: 1,
				locality: "Knoll East",
				boundarySections: [[
					{ lat: -29.80, lng: 10.80 },
					{ lat: -29.80, lng: 10.86 },
					{ lat: -29.76, lng: 10.86 },
					{ lat: -29.76, lng: 10.80 },
				]],
				roadLabels: [
					{ name: "Brackett Road", point: { lat: -29.799, lng: 10.801 } },
					{ name: "Nelson Road", point: { lat: -29.799, lng: 10.859 } },
					{ name: "Richmond Road", point: { lat: -29.761, lng: 10.859 } },
				],
			}],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Explore all boundaries"));
		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Explore all boundaries")?.click();
		const dialog = await vi.waitFor(() => {
			const value = document.querySelector<HTMLElement>(".clm-territory-boundary-explorer-dialog");
			expect(value).not.toBeNull();
			return value!;
		});
		const mapPanel = dialog.querySelector<HTMLElement>(".clm-territory-boundary-explorer-map")!;
		const canvas = dialog.querySelector<HTMLCanvasElement>(".clm-territory-boundary-explorer-canvas")!;
		await vi.waitFor(() => expect([canvas.width, canvas.height]).toEqual([320, 260]));
		const cardSearch = dialog.querySelector<HTMLInputElement>('input[name="territoryBoundaryExplorerSearch"]')!;
		const filterStatus = dialog.querySelector<HTMLElement>(".clm-territory-boundary-explorer-filter-status")!;
		expect(filterStatus.getAttribute("role")).toBe("status");
		expect(filterStatus.getAttribute("aria-live")).toBe("polite");
		expect(filterStatus.getAttribute("aria-atomic")).toBe("true");
		expect(filterStatus.textContent).toBe("1 territory card shown.");
		cardSearch.value = "does not exist";
		cardSearch.dispatchEvent(new Event("input", { bubbles: true }));
		expect(filterStatus.textContent).toBe("0 matching territory cards shown.");
		expect(cardSearch.getAttribute("aria-label")).toBeNull();
		cardSearch.value = "";
		cardSearch.dispatchEvent(new Event("input", { bubbles: true }));
		const namesControl = [...dialog.querySelectorAll<HTMLLabelElement>("label")]
			.find((label) => label.textContent === "Show card names")
			?.querySelector<HTMLInputElement>('input[type="checkbox"]');
		expect(namesControl?.checked).toBe(true);
		expect([...dialog.querySelectorAll<HTMLLabelElement>("label")]
			.some((label) => label.textContent === "Show saved road names")).toBe(false);
		expect(boundaryRequestUrls.at(-1)?.searchParams.has("includeRoadLabels")).toBe(false);
		const exportFormatControl = dialog.querySelector<HTMLSelectElement>('select[name="territoryBoundaryExplorerExportFormat"]')!;
		expect([...exportFormatControl.options].map((option) => [option.value, option.textContent])).toEqual([
			["wide", "Wide · 3,200 × 1,600"],
			["landscape", "Landscape · 2,800 × 2,000"],
			["square", "Square · 2,400 × 2,400"],
			["portrait", "Portrait · 2,000 × 2,800"],
		]);
		const exportFitAllControl = [...dialog.querySelectorAll<HTMLLabelElement>("label")]
			.find((label) => label.textContent === "Fit all boundaries in export")
			?.querySelector<HTMLInputElement>('input[type="checkbox"]');
		expect(exportFitAllControl?.checked).toBe(true);

		const fullscreen = [...dialog.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Enter full screen")!;
		fullscreen.focus();
		stageSize = { width: 1920, height: 800 };
		fullscreen.click();
		await vi.waitFor(() => expect(document.fullscreenElement).toBe(mapPanel));
		await vi.waitFor(() => expect([canvas.width, canvas.height]).toEqual([1920, 800]));
		await vi.waitFor(() => {
			const paintedLabels = (context.fillText as ReturnType<typeof vi.fn>).mock.calls
				.map(([text]) => String(text));
			expect(paintedLabels.join(" ")).toContain("Knoll");
			expect(paintedLabels.join(" ")).toContain("East");
		});
		const latestBoundaryPaint = paintSequence.lastIndexOf("congregation-boundary");
		const latestCardPaint = paintSequence.lastIndexOf("card-label");
		expect(latestBoundaryPaint).toBeGreaterThanOrEqual(0);
		expect(latestCardPaint).toBeGreaterThan(latestBoundaryPaint);
		expect(customRoadLabelPaints).toEqual([]);
		expect(fillRectStyles).toContain("rgba(255, 255, 255, .78)");
		expect(fullscreen.textContent).toBe("Exit full screen");
		expect(document.activeElement).toBe(canvas);
		stageSize = { width: 320, height: 260 };
		mapPanel.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true, cancelable: true }));
		await vi.waitFor(() => expect(document.fullscreenElement).toBeNull());
		expect(exitFullscreen).toHaveBeenCalledOnce();
		await vi.waitFor(() => expect(document.activeElement).toBe(fullscreen));

		(context.fillText as ReturnType<typeof vi.fn>).mockClear();
		namesControl?.click();
		expect(namesControl?.checked).toBe(false);
		await vi.waitFor(() => expect((context.fillText as ReturnType<typeof vi.fn>).mock.calls
			.some(([text]) => text === "1")).toBe(true));
		expect((context.fillText as ReturnType<typeof vi.fn>).mock.calls
			.some(([text]) => /Knoll|East/.test(String(text)))).toBe(false);
		namesControl?.click();
		expect(namesControl?.checked).toBe(true);
		await vi.waitFor(() => expect((context.fillText as ReturnType<typeof vi.fn>).mock.calls
			.some(([text]) => /Knoll|East/.test(String(text)))).toBe(true));
		const translucentLabelPaintsBeforeExport = fillRectStyles
			.filter((style) => style === "rgba(255, 255, 255, .78)").length;
		const paintSequenceBeforeExport = paintSequence.length;

		const exportButton = [...dialog.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Export HD PNG")!;
		exportFitAllControl?.click();
		expect(exportFitAllControl?.checked).toBe(false);
		exportButton.click();
		await vi.waitFor(() => expect(downloadClick).toHaveBeenCalledOnce());
		expect(exportedSizes).toEqual([[3200, 1600]]);
		expect(createObjectURL).toHaveBeenCalledOnce();
		expect(downloadedNames).toEqual(["territory-coverage-map-wide-3200x1600.png"]);
		expect(dialog.textContent).toContain("3,200 × 1,600 PNG exported");
		expect(dialog.textContent).toContain("without cropping the current visible area");
		const exportPaintSequence = paintSequence.slice(paintSequenceBeforeExport);
		expect(exportPaintSequence.indexOf("export-annotation")).toBeGreaterThanOrEqual(0);
		expect(exportPaintSequence.indexOf("card-label")).toBeGreaterThan(exportPaintSequence.indexOf("export-annotation"));
		expect(customRoadLabelPaints).toEqual([]);
		expect(Number.parseFloat(exportLegendFonts.at(-1) || "")).toBeCloseTo(28, 6);
		expect(fillRectStyles.filter((style) => style === "rgba(255, 255, 255, .78)").length)
			.toBeGreaterThan(translucentLabelPaintsBeforeExport);
		expect((context.fillText as ReturnType<typeof vi.fn>).mock.calls
			.some(([text]) => text === "Map data © OpenStreetMap contributors · ODbL · https://www.openstreetmap.org/copyright")).toBe(true);
		const staticAttribution = attributionPaints.at(-1);
		expect(staticAttribution).toBeDefined();
		expect(Number.parseFloat(staticAttribution?.font || "")).toBeLessThanOrEqual(28);
		expect(staticAttribution?.x).toBeGreaterThanOrEqual(0);
		expect(staticAttribution?.maxWidth).toBeGreaterThan(3000);
		expect(context.measureText(staticAttribution?.text || "").width).toBeLessThanOrEqual(staticAttribution?.maxWidth || 0);
		expect(revokeObjectURL).not.toHaveBeenCalled();
		exportFitAllControl?.click();
		expect(exportFitAllControl?.checked).toBe(true);
		exportFormatControl.value = "square";
		exportFormatControl.dispatchEvent(new Event("change", { bubbles: true }));
		expect(exportButton.title).toContain("2400 × 2400 square PNG");
		exportButton.click();
		await vi.waitFor(() => expect(downloadClick).toHaveBeenCalledTimes(2));
		await vi.waitFor(() => expect(exportButton.disabled).toBe(false));
		expect(exportedSizes).toEqual([[3200, 1600], [2400, 2400]]);
		expect(downloadedNames).toEqual([
			"territory-coverage-map-wide-3200x1600.png",
			"territory-coverage-map-square-2400x2400.png",
		]);
		expect(dialog.textContent).toContain("2,400 × 2,400 PNG exported with every territory boundary fitted to the image");
		expect(Number.parseFloat(exportLegendFonts.at(-1) || "")).toBeCloseTo(29.7, 1);
		exportFormatControl.value = "portrait";
		exportFormatControl.dispatchEvent(new Event("change", { bubbles: true }));
		expect(exportButton.title).toContain("2000 × 2800 portrait PNG");
		exportButton.click();
		await vi.waitFor(() => expect(downloadClick).toHaveBeenCalledTimes(3));
		await vi.waitFor(() => expect(exportButton.disabled).toBe(false));
		expect(exportFormatControl.disabled).toBe(false);
		expect(exportFitAllControl?.disabled).toBe(false);
		expect(exportedSizes).toEqual([[3200, 1600], [2400, 2400], [2000, 2800]]);
		expect(createObjectURL).toHaveBeenCalledTimes(3);
		expect(downloadedNames).toEqual([
			"territory-coverage-map-wide-3200x1600.png",
			"territory-coverage-map-square-2400x2400.png",
			"territory-coverage-map-portrait-2000x2800.png",
		]);
		expect(dialog.textContent).toContain("2,000 × 2,800 PNG exported with every territory boundary fitted to the image");
		expect(Number.parseFloat(exportLegendFonts.at(-1) || "")).toBeCloseTo(29.28, 2);
		[...dialog.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Close")?.click();
		await vi.waitFor(() => expect(dialog.isConnected).toBe(false));
		expect(revokeObjectURL).not.toHaveBeenCalled();
	});

	it("omits an unavailable congregation boundary section without leaking null text", async () => {
		const mount = startTerritoryView({ boundaryAccess: false });
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		expect(mount.querySelector("#clm-territory-boundary-heading")).toBeNull();
		expect([...mount.querySelectorAll("h3")].some((heading) => heading.textContent === "Congregation master map reference")).toBe(false);
		expect(literalNullTextNodes(mount)).toEqual([]);
		expect(mount.querySelector('select[name="territoryMapCardGroupId"]')).toBeNull();
		const exportOptions = mount.querySelector<HTMLDetailsElement>("details.clm-territory-map-export-options");
		expect(exportOptions).not.toBeNull();
		expect(exportOptions?.open).toBe(false);
		expect([...mount.querySelectorAll("button")].some((button) => button.textContent === "Export active group PDF")).toBe(false);
		expect([...mount.querySelectorAll("button")].some((button) => button.textContent === "Export all cards PDF")).toBe(false);
		expect([...mount.querySelectorAll("button")].some((button) => button.textContent === "Export this card PDF")).toBe(true);
		expect([...exportOptions!.querySelectorAll("button")].map((button) => button.textContent)).toEqual(["Export this card PDF"]);
		expect(exportOptions?.textContent).toContain("Individual card PDFs use the saved snapshot when available");
		expect([...mount.querySelectorAll("button")].some((button) => button.textContent === "Explore all boundaries")).toBe(false);
		expect(mount.textContent).toContain("Group batch export requires access to every active group");
		const assignButton = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Assign territory");
		assignButton?.click();
		const allocationSelect = document.querySelector<HTMLSelectElement>('.clm-dialog[aria-label="Assign territory"] select[name="allocationTarget"]');
		expect([...allocationSelect!.options].map((option) => option.textContent)).toEqual([
			"Group 1", "Group 2", "Group 3", "Group 4", "Group 5",
		]);
	});

	it("pins a restricted new card to its explicitly selected responsible group", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			boundaryAccess: false,
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Add territory")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Add territory"]');
		const responsible = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		expect(responsible?.value).toBe("group:1");
		const assignedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]');
		expect(assignedDate?.value).toBe("2026-08-04");
		expect(assignedDate?.required).toBe(true);
		const number = dialog?.querySelector<HTMLInputElement>('input[name="number"]');
		if (number) number.value = "30";
		const geometryFields = dialog?.querySelectorAll<HTMLTextAreaElement>(".clm-geometry-json-fallback textarea");
		if (geometryFields?.[0]) {
			geometryFields[0].value = JSON.stringify([
				{ lat: -29.79, lng: 10.82 },
				{ lat: -29.78, lng: 10.83 },
				{ lat: -29.80, lng: 10.84 },
			]);
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Add territory")?.click();
		await vi.waitFor(() => expect(writtenPayload).not.toBeNull());
		expect(writtenPayload).toMatchObject({
			groupId: 1,
			allocationType: "service_group",
			allocationGroupId: 1,
			allocationPurpose: "field_service",
			allocationAssignedDate: "2026-08-04",
			allocationEstimatedCompletionDate: null,
			number: 30,
		});
		expect(writtenPayload).not.toHaveProperty("expectedAllocationRevision");
	});

	it("preserves a congregation-only responsible value for a restricted editor", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			boundaryAccess: false,
			territoryAllocationType: "circuit_overseer",
			territoryAllocationGroupId: null,
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.textContent).toContain("Circuit Overseer");
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const responsible = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		expect(responsible?.value).toBe("circuit_overseer");
		expect(responsible?.disabled).toBe(true);
		expect(responsible?.selectedOptions[0]?.disabled).toBe(true);
		expect(responsible?.selectedOptions[0]?.textContent).toBe("Circuit Overseer (requires congregation-wide access)");
		const purpose = dialog?.querySelector<HTMLSelectElement>('select[name="allocationPurpose"]');
		expect(purpose?.disabled).toBe(true);
		const locality = dialog?.querySelector<HTMLInputElement>('input[name="locality"]');
		if (locality) locality.value = "Knoll North";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(writtenPayload).not.toBeNull());
		expect(writtenPayload).toMatchObject({ locality: "Knoll North" });
		expect(writtenPayload).not.toHaveProperty("allocationType");
		expect(writtenPayload).not.toHaveProperty("allocationGroupId");
		expect(writtenPayload).not.toHaveProperty("allocationPurpose");
		expect(writtenPayload).not.toHaveProperty("groupId");
	});

	it("keeps a congregation-only card read-only for a restricted editor", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			boundaryAccess: false,
			territoryAllocationType: "circuit_overseer",
			territoryAllocationGroupId: null,
			additionalTerritories: [{
				id: "territory-2",
				number: 2,
				locality: "Knoll Central",
				allocationType: "service_group",
				allocationGroupId: 1,
			}],
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.textContent).toContain("Circuit Overseer");
		});

		openToolbarAssignDialog(mount);
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const responsible = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		const purpose = dialog?.querySelector<HTMLSelectElement>('select[name="allocationPurpose"]');
		const assignedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]');
		const estimatedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationEstimatedCompletionDate"]');
		expect(responsible?.value).toBe("circuit_overseer");
		expect(responsible?.disabled).toBe(true);
		expect(responsible?.selectedOptions[0]?.disabled).toBe(true);
		expect(purpose?.disabled).toBe(true);
		expect(assignedDate?.disabled).toBe(true);
		expect(estimatedDate?.disabled).toBe(true);
		expect(dialog?.textContent).toContain("outside your access");
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Save assignment")?.click();
		await vi.waitFor(() => {
			expect(dialog?.textContent).toContain("cannot be changed");
		});
		expect(writtenPayload).toBeNull();
	});

	it("keeps an inaccessible service-group allocation read-only for a restricted editor", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			boundaryAccess: false,
			authorizedGroupIds: [1, 2],
			territoryAllocationGroupId: 5,
			additionalTerritories: [{
				id: "territory-2",
				number: 2,
				locality: "Knoll Central",
				allocationType: "service_group",
				allocationGroupId: 1,
			}],
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Group 5"));

		openToolbarAssignDialog(mount);
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const responsible = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		const purpose = dialog?.querySelector<HTMLSelectElement>('select[name="allocationPurpose"]');
		const assignedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]');
		const estimatedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationEstimatedCompletionDate"]');
		expect(responsible?.value).toBe("group:5");
		expect(responsible?.disabled).toBe(true);
		expect(responsible?.selectedOptions[0]?.textContent).toBe("Group 5 (outside your access)");
		expect(purpose?.disabled).toBe(true);
		expect(assignedDate?.disabled).toBe(true);
		expect(estimatedDate?.disabled).toBe(true);
		expect(writtenPayload).toBeNull();
	});

	it("hides Assign territory when a restricted editor has no allocation-editable card", async () => {
		const mount = startTerritoryView({
			boundaryAccess: false,
			authorizedGroupIds: [1, 2],
			territoryAllocationGroupId: 5,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Group 5"));

		expect([...mount.querySelectorAll<HTMLButtonElement>("button")]
			.filter((button) => button.textContent === "Assign territory")).toHaveLength(0);
		expect(document.querySelector('.clm-dialog[aria-label="Assign territory"]')).toBeNull();
	});

	it("does not offer the assignment action when every territory is inactive", async () => {
		const mount = startTerritoryView({ territoryStatus: "retired" });
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		expect([...mount.querySelectorAll("button")].some((button) => button.textContent === "Add territory")).toBe(true);
		expect([...mount.querySelectorAll("button")].some((button) => button.textContent === "Assign territory")).toBe(false);
	});

	it("preserves an inactive current group until a replacement is chosen", async () => {
		const mount = startTerritoryView({ territoryAllocationGroupId: 6 });
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Assign territory")?.click();
		const allocationSelect = document.querySelector<HTMLSelectElement>('.clm-dialog[aria-label="Assign territory"] select[name="allocationTarget"]');
		expect(allocationSelect?.value).toBe("group:6");
		const inactiveOption = allocationSelect?.querySelector<HTMLOptionElement>('option[value="group:6"]');
		expect(inactiveOption?.disabled).toBe(true);
		expect(inactiveOption?.selected).toBe(true);
		expect(inactiveOption?.textContent).toBe("Inactive group (inactive — choose another responsible party)");
	});

	it("keeps an unrelated edit allocation-neutral when the current responsible group is inactive", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			territoryAllocationGroupId: 6,
			territoryAllocationAssignedDate: "2026-07-01",
			territoryAllocationEstimatedCompletionDate: "2026-08-31",
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.textContent).toContain("Inactive group");
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const responsible = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		expect(responsible?.value).toBe("group:6");
		expect(responsible?.selectedOptions[0]?.disabled).toBe(true);
		expect(dialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]')?.value).toBe("2026-07-01");
		expect(dialog?.querySelector<HTMLInputElement>('input[name="allocationEstimatedCompletionDate"]')?.value).toBe("2026-08-31");
		const locality = dialog?.querySelector<HTMLInputElement>('input[name="locality"]');
		if (locality) locality.value = "Knoll South";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(writtenPayload).not.toBeNull());
		expect(writtenPayload).toMatchObject({ locality: "Knoll South" });
		expect(writtenPayload).not.toHaveProperty("allocationType");
		expect(writtenPayload).not.toHaveProperty("allocationGroupId");
		expect(writtenPayload).not.toHaveProperty("allocationPurpose");
		expect(writtenPayload).not.toHaveProperty("allocationAssignedDate");
		expect(writtenPayload).not.toHaveProperty("allocationEstimatedCompletionDate");
		expect(writtenPayload).not.toHaveProperty("groupId");
	});

	it("submits a date-only edit with the observed allocation revision but no replacement identity", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-07-01",
			territoryAllocationEstimatedCompletionDate: "2026-08-31",
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Assigned"));

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const estimatedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationEstimatedCompletionDate"]');
		if (estimatedDate) estimatedDate.value = "2026-09-15";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(writtenPayload).not.toBeNull());

		expect(writtenPayload).toMatchObject({
			allocationAssignedDate: "2026-07-01",
			allocationEstimatedCompletionDate: "2026-09-15",
			expectedAllocationRevision: defaultTerritoryAllocationRevision,
		});
		expect(writtenPayload).not.toHaveProperty("allocationType");
		expect(writtenPayload).not.toHaveProperty("allocationGroupId");
		expect(writtenPayload).not.toHaveProperty("allocationPurpose");
	});

	it("preserves allocation dates when only the purpose changes", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-07-01",
			territoryAllocationEstimatedCompletionDate: "2026-08-31",
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Assigned"));

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const purpose = dialog?.querySelector<HTMLSelectElement>('select[name="allocationPurpose"]');
		const assignedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]');
		const estimatedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationEstimatedCompletionDate"]');
		if (purpose) {
			purpose.value = "memorial_campaign";
			purpose.dispatchEvent(new Event("change", { bubbles: true }));
		}
		expect(assignedDate?.value).toBe("2026-07-01");
		expect(estimatedDate?.value).toBe("2026-08-31");

		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(writtenPayload).not.toBeNull());
		expect(writtenPayload).toMatchObject({
			allocationPurpose: "memorial_campaign",
			allocationAssignedDate: "2026-07-01",
			allocationEstimatedCompletionDate: "2026-08-31",
			expectedAllocationRevision: defaultTerritoryAllocationRevision,
		});
	});

	it("rejects an estimated completion date before the assigned date", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-07-01",
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Assigned"));

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const estimatedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationEstimatedCompletionDate"]');
		if (estimatedDate) estimatedDate.value = "2026-06-30";
		expect(estimatedDate?.min).toBe("2026-07-01");
		expect(estimatedDate?.checkValidity()).toBe(false);
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Update territory")?.click();
		await Promise.resolve();
		expect(writtenPayload).toBeNull();
	});

	it("groups batch controls by responsibility while retaining the card collection for authorization", async () => {
		let exportPayload: Record<string, unknown> | null = null;
		const submit = vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {});
		const mount = startTerritoryView({
			territorySecurityGroupId: 1,
			territoryAllocationType: "service_group",
			territoryAllocationGroupId: 5,
			onExportAuthorize: (body) => { exportPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.querySelector('select[name="territoryMapCardGroupId"]')).not.toBeNull();
		});

		const groupPicker = mount.querySelector<HTMLSelectElement>('select[name="territoryMapCardGroupId"]');
		const exportOptions = mount.querySelector<HTMLDetailsElement>("details.clm-territory-map-export-options");
		exportOptions?.querySelector("summary")?.click();
		expect(exportOptions?.open).toBe(true);
		expect([...groupPicker!.options].map((option) => [option.value, option.textContent])).toEqual([["5", "Group 5"]]);
		[...exportOptions!.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Export active group PDF")?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		[...document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Export PDF")?.click();
		await vi.waitFor(() => expect(exportPayload).not.toBeNull());
		expect(exportPayload).toEqual({ type: "territory-cards-pdf", allocationGroupId: 5, territoryIds: ["territory-1"] });
		await vi.waitFor(() => expect(submit).toHaveBeenCalledOnce());
		const downloadForm = document.querySelector<HTMLFormElement>('form[action="https://example.test/wp-admin/admin-post.php"]');
		expect(downloadForm?.querySelector<HTMLInputElement>('input[name="allocation_group_id"]')?.value).toBe("5");
		expect(downloadForm?.querySelector('input[name="group_id"]')).toBeNull();
		expect(downloadForm?.querySelector('input[name="congregation_batch"]')).toBeNull();
	});

	it("exports every available card through an explicit congregation batch", async () => {
		let exportPayload: Record<string, unknown> | null = null;
		const submit = vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {});
		const mount = startTerritoryView({
			territorySecurityGroupId: null,
			territoryAllocationType: "unassigned",
			territoryAllocationGroupId: null,
			onExportAuthorize: (body) => { exportPayload = body; },
		});
		await vi.waitFor(() => {
			expect([...mount.querySelectorAll("button")].some((button) => button.textContent === "Export all cards PDF")).toBe(true);
		});

		const exportOptions = mount.querySelector<HTMLDetailsElement>("details.clm-territory-map-export-options");
		exportOptions?.querySelector("summary")?.click();
		expect(exportOptions?.open).toBe(true);
		[...exportOptions!.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Export all cards PDF")?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		const confirmDialog = document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!;
		expect(confirmDialog.textContent).toContain("Export all 1 active territory cards?");
		[...confirmDialog.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Export PDF")?.click();
		await vi.waitFor(() => expect(exportPayload).not.toBeNull());

		expect(exportPayload).toEqual({
			type: "territory-cards-pdf",
			congregationBatch: true,
			territoryIds: ["territory-1"],
		});
		await vi.waitFor(() => expect(submit).toHaveBeenCalledOnce());
		const downloadForm = document.querySelector<HTMLFormElement>('form[action="https://example.test/wp-admin/admin-post.php"]');
		expect(downloadForm?.querySelector<HTMLInputElement>('input[name="congregation_batch"]')?.value).toBe("1");
		expect(downloadForm?.querySelector('input[name="group_id"]')).toBeNull();
		expect(downloadForm?.querySelector('input[name="allocation_group_id"]')).toBeNull();
	});

	it("updates responsibility despite dated history without changing static security ownership", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			territoryHasHistory: true,
			territorySecurityGroupId: 4,
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Assign territory")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const allocationSelect = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		expect(allocationSelect?.disabled).toBe(false);
		expect(dialog?.textContent).not.toContain("allocation is locked");
		if (allocationSelect) {
			allocationSelect.value = "group:5";
			allocationSelect.dispatchEvent(new Event("change", { bubbles: true }));
		}
		const purposeSelect = dialog?.querySelector<HTMLSelectElement>('select[name="allocationPurpose"]');
		if (purposeSelect) {
			purposeSelect.value = "memorial_campaign";
			purposeSelect.dispatchEvent(new Event("change", { bubbles: true }));
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Save assignment")?.click();
		await vi.waitFor(() => expect(writtenPayload).not.toBeNull());
		expect(writtenPayload).toEqual({
			allocationType: "service_group",
			allocationGroupId: 5,
			allocationPurpose: "memorial_campaign",
			allocationAssignedDate: "2026-08-04",
			allocationEstimatedCompletionDate: null,
			expectedAllocationRevision: defaultTerritoryAllocationRevision,
		});
		expect(writtenPayload).not.toHaveProperty("groupId");
	});

	it("shows current allocation timing and clears it atomically when unassigned", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-07-01",
			territoryAllocationEstimatedCompletionDate: "2026-08-03",
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.textContent).toContain("Assigned");
			expect(mount.textContent).toContain("Target overdue");
		});

		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Assign territory")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const allocationSelect = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		const assignedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]');
		const estimatedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationEstimatedCompletionDate"]');
		expect(assignedDate?.value).toBe("2026-07-01");
		expect(estimatedDate?.value).toBe("2026-08-03");
		if (allocationSelect) {
			allocationSelect.value = "unassigned";
			allocationSelect.dispatchEvent(new Event("change", { bubbles: true }));
		}
		expect(assignedDate?.value).toBe("");
		expect(assignedDate?.disabled).toBe(true);
		expect(estimatedDate?.value).toBe("");
		expect(estimatedDate?.disabled).toBe(true);
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Save assignment")?.click();
		await vi.waitFor(() => expect(writtenPayload).not.toBeNull());
		expect(writtenPayload).toEqual({
			allocationType: "unassigned",
			allocationGroupId: null,
			allocationPurpose: "field_service",
			allocationAssignedDate: null,
			allocationEstimatedCompletionDate: null,
			expectedAllocationRevision: defaultTerritoryAllocationRevision,
		});
	});

	it("opens the current allocation workflow for a specific card from its row", async () => {
		const requests: string[] = [];
		const mount = startTerritoryView({
			territoryAllocationPurpose: "convention_campaign",
			territoryAllocationAssignedDate: "2026-08-05",
			onRequest: (path, method) => requests.push(`${method} ${path}`),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());

		const rowAction = mount.querySelector<HTMLButtonElement>('button[aria-label="Assign territory: 1 — Knoll East"]');
		expect(rowAction).not.toBeNull();
		expect(rowAction?.textContent).toBe("Assign territory");
		expect(rowAction?.title).toBe("Assign territory: 1 — Knoll East");
		expect(mount.querySelector('button[aria-label="Create / edit S-12 card: territory 1 — Knoll East"]')?.textContent)
			.toBe("Create / edit S-12 card");
		expect(mount.querySelector('button[aria-label="Edit territory: 1 — Knoll East"]')?.getAttribute("title"))
			.toBe("Edit territory: 1 — Knoll East");
		expect(mount.querySelector('button[aria-label="Delete: territory 1 — Knoll East"]')?.getAttribute("title"))
			.toBe("Delete: territory 1 — Knoll East");
		expect([...mount.querySelectorAll<HTMLButtonElement>("button")]
			.filter((control) => control.textContent === "Assign territory")).toHaveLength(1);

		rowAction?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		expect(dialog).not.toBeNull();
		expect(dialog?.querySelector<HTMLSelectElement>('select[name="territoryId"]')?.value).toBe("territory-1");
		expect(dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]')?.value).toBe("group:1");
		expect(dialog?.querySelector<HTMLSelectElement>('select[name="allocationPurpose"]')?.value).toBe("convention_campaign");
		expect(dialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]')?.value).toBe("2026-08-05");
		[...dialog!.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Save assignment")?.click();
		await vi.waitFor(() => expect(requests).toContain("PATCH territories/territory-1"));
		expect(requests).not.toContain("POST territory-assignments");
	});

	it("preselects the exact territory whose row action opened the allocation workflow", async () => {
		const mount = startTerritoryView({
			additionalTerritories: [{
				id: "territory-2",
				number: 22,
				locality: "Pleasant Valley",
				allocationType: "midweek_group",
				allocationGroupId: null,
				allocationPurpose: "memorial_campaign",
				allocationAssignedDate: "2026-08-06",
			}],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Pleasant Valley"));

		const rowAction = mount.querySelector<HTMLButtonElement>('button[aria-label="Assign territory: 22 — Pleasant Valley"]');
		expect(rowAction).not.toBeNull();
		rowAction?.click();

		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		expect(dialog?.querySelector<HTMLSelectElement>('select[name="territoryId"]')?.value).toBe("territory-2");
		expect(dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]')?.value).toBe("midweek_group");
		expect(dialog?.querySelector<HTMLSelectElement>('select[name="allocationPurpose"]')?.value).toBe("memorial_campaign");
		expect(dialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]')?.value).toBe("2026-08-06");
	});

	it("shows current and past allocation cycles separately from issued-territory handovers", async () => {
		const mount = startTerritoryView({
			territoryAllocationType: "midweek_group",
			territoryAllocationGroupId: null,
			territoryAllocationPurpose: "convention_campaign",
			territoryAllocationAssignedDate: "2026-08-05",
			territoryArchivedCycles: [{
				id: "cycle-past",
				territoryId: "territory-1",
				number: 1,
				locality: "Knoll East",
				allocationType: "service_group",
				allocationGroupId: 1,
				allocationPurpose: "memorial_campaign",
				assignedDate: "2026-06-01",
				estimatedCompletionDate: "2026-06-30",
				status: "cancelled",
				dateCompleted: null,
				current: false,
				roadCount: 3,
				workedRoadCount: 1,
				rowVersion: 2,
			}],
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "History");
		await vi.waitFor(() => expect(mount.textContent).toContain("Past allocation"));

		const history = mount.querySelector<HTMLElement>('[aria-labelledby="clm-territory-history-heading"]');
		expect(history).not.toBeNull();
		expect(history?.querySelector("#clm-territory-history-heading")?.textContent).toBe("Territory history");
		const allocationHistory = history?.querySelector<HTMLElement>(
			'section.clm-territory-history-subsection[aria-labelledby="clm-territory-allocation-history-heading"]',
		);
		const issuedHistory = history?.querySelector<HTMLElement>(
			'section.clm-territory-history-subsection[aria-labelledby="clm-territory-issued-history-heading"]',
		);
		expect(allocationHistory?.querySelector("#clm-territory-allocation-history-heading")?.textContent).toBe("Allocation history");
		expect(issuedHistory?.querySelector("#clm-territory-issued-history-heading")?.textContent).toBe("Issued-territory history");
		expect([...history!.querySelectorAll("h3")].map((heading) => heading.textContent)).toEqual([
			"Allocation history",
			"Issued-territory history",
		]);
		expect(history?.textContent).toContain("Current allocation");
		expect(history?.textContent).toContain("Midweek Group");
		expect(history?.textContent).toContain("Convention Campaign");
		expect(history?.textContent).toContain("In progress");
		expect(history?.textContent).toContain("Past allocation");
		expect(history?.textContent).toContain("Group 1");
		expect(history?.textContent).toContain("Memorial Campaign");
		expect(history?.textContent).toContain("Superseded");
		expect(history?.textContent).toContain("No issued-territory handovers have been recorded.");
		expect(allocationHistory?.querySelector(".clm-territory-cycle-status")?.textContent).toContain("In progress");
	});

	it("shows an explicit empty state when no territory allocations exist", async () => {
		const mount = startTerritoryView({
			territoryAllocationType: "unassigned",
			territoryAllocationGroupId: null,
			territoryCycleAvailable: false,
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "History");
		await vi.waitFor(() => expect(mount.textContent).toContain("Territory history"));

		const allocationHistory = mount.querySelector<HTMLElement>(
			'section[aria-labelledby="clm-territory-allocation-history-heading"]',
		);
		expect(allocationHistory?.textContent).toContain("No responsibility or purpose allocations have been recorded.");
		expect(literalNullTextNodes(allocationHistory!)).toEqual([]);
	});

	it("uses server-owned history paging and links to the complete allocation history when results are truncated", async () => {
		let historyRequest: URL | null = null;
		const mount = startTerritoryView({
			territoryArchivedCycles: [
				{
					id: "cycle-past-1", territoryId: "territory-1", number: 1, locality: "Knoll East",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "field_service",
					assignedDate: "2026-07-01", status: "completed", dateCompleted: "2026-07-31",
					current: false, roadCount: 3, workedRoadCount: 3, rowVersion: 2,
				},
				{
					id: "cycle-past-2", territoryId: "territory-1", number: 1, locality: "Knoll East",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "memorial_campaign",
					assignedDate: "2026-06-01", status: "cancelled", dateCompleted: null,
					current: false, roadCount: 2, workedRoadCount: 1, rowVersion: 2,
				},
			],
			territoryHistoryTotal: 237,
			territoryHistoryHasMore: true,
			onRequestUrl: (url) => {
				if (url.pathname.endsWith("/territory-allocation-cycles")) historyRequest = new URL(url.href);
			},
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "History");
		await vi.waitFor(() => expect(mount.textContent).toContain("2 most recent of 237 past allocations"));

		expect(historyRequest).not.toBeNull();
		expect(historyRequest!.searchParams.get("includeHistory")).toBe("1");
		expect(historyRequest!.searchParams.get("historyOffset")).toBe("0");
		expect(historyRequest!.searchParams.get("historyLimit")).toBeNull();
		const historyLink = mount.querySelector<HTMLAnchorElement>(
			'section[aria-labelledby="clm-territory-allocation-history-heading"] a[href="?page=clm-overseer-territories&tab=territory-progress"]',
		);
		expect(historyLink?.textContent).toBe("Open Territory Progress for older allocation history.");
	});

	it("orders current and past allocations deterministically by work state, date, then territory number", async () => {
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-05",
			territoryCycleStatus: "completed",
			territoryCycleDateCompleted: "2026-08-05",
			territoryAdditionalCurrentCycles: [
				{
					id: "cycle-current-completed", territoryId: "territory-3", number: 3, locality: "Knoll West",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "field_service",
					assignedDate: "2026-09-01", status: "completed", dateCompleted: "2026-09-30",
					current: true, roadCount: 1, workedRoadCount: 1, rowVersion: 2,
				},
				{
					id: "cycle-current-open", territoryId: "territory-4", number: 4, locality: "Meadow Heights",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "field_service",
					assignedDate: "2026-01-01", status: "in_progress", dateCompleted: null,
					current: true, roadCount: 1, workedRoadCount: 0, rowVersion: 1,
				},
			],
			territoryArchivedCycles: [
				{
					id: "cycle-past-completed", territoryId: "territory-2", number: 2, locality: "Knoll Central",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "field_service",
					assignedDate: "2026-07-01", status: "completed", dateCompleted: "2026-07-31",
					current: false, roadCount: 1, workedRoadCount: 1, rowVersion: 2,
				},
				{
					id: "cycle-past-open", territoryId: "territory-7", number: 7, locality: "Ardley Central",
					allocationType: "service_group", allocationGroupId: 1, allocationPurpose: "field_service",
					assignedDate: "2026-01-01", status: "cancelled", dateCompleted: null,
					current: false, roadCount: 1, workedRoadCount: 0, rowVersion: 1,
				},
			],
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		openTerritorySubTab(mount, "History");
		await vi.waitFor(() => expect(mount.textContent).toContain("Ardley Central"));

		const rows = [...mount.querySelectorAll<HTMLTableRowElement>(
			'section[aria-labelledby="clm-territory-allocation-history-heading"] tbody tr',
		)];
		expect(rows.map((row) => row.cells[1]?.textContent?.trim())).toEqual(["4", "3", "1", "2", "7"]);
		expect(rows.map((row) => row.cells[0]?.textContent?.trim())).toEqual([
			"Current allocation", "Current allocation", "Current allocation", "Past allocation", "Past allocation",
		]);
	});

	it("assigns an unassigned territory to all requested targets and purposes", async () => {
		let writtenPayload: Record<string, unknown> | null = null;
		let exportPayload: Record<string, unknown> | null = null;
		vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {});
		const mount = startTerritoryView({
			territorySecurityGroupId: null,
			territoryAllocationType: "unassigned",
			territoryAllocationGroupId: null,
			onExportAuthorize: (body) => { exportPayload = body; },
			onTerritoryWrite: (body) => { writtenPayload = body; },
		});
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});

		expect(mount.textContent).toContain("Unassigned (default)");
		const assignButton = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Assign territory");
		expect(assignButton).toBeDefined();
		expect([...mount.querySelectorAll("button")].some((button) => button.textContent === "Issue territory")).toBe(false);
		expect(mount.textContent).toContain("Assign at least one active territory to a service group to enable group batch export.");

		assignButton?.click();
		const assignmentDialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		expect(assignmentDialog).not.toBeNull();
		expect(assignmentDialog?.textContent).toContain("Unassigned is the default");
		const allocationSelect = assignmentDialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		expect([...allocationSelect!.options].map((option) => [option.value, option.textContent])).toEqual([
			["unassigned", "Unassigned (default)"],
			["group:1", "Group 1"],
			["group:2", "Group 2"],
			["group:3", "Group 3"],
			["group:4", "Group 4"],
			["group:5", "Group 5"],
			["circuit_overseer", "Circuit Overseer"],
			["midweek_group", "Midweek Group"],
		]);
		expect(allocationSelect?.value).toBe("unassigned");
		const purposeSelect = assignmentDialog?.querySelector<HTMLSelectElement>('select[name="allocationPurpose"]');
		expect([...purposeSelect!.options].map((option) => [option.value, option.textContent])).toEqual([
			["field_service", "Field Service"],
			["convention_campaign", "Convention Campaign"],
			["memorial_campaign", "Memorial Campaign"],
		]);
		expect(purposeSelect?.value).toBe("field_service");
		expect(assignmentDialog?.querySelectorAll('input[type="checkbox"]')).toHaveLength(0);
		const assignedDate = assignmentDialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]');
		const estimatedDate = assignmentDialog?.querySelector<HTMLInputElement>('input[name="allocationEstimatedCompletionDate"]');
		expect(assignedDate?.disabled).toBe(true);
		expect(estimatedDate?.disabled).toBe(true);
		if (allocationSelect) {
			allocationSelect.value = "midweek_group";
			allocationSelect.dispatchEvent(new Event("change", { bubbles: true }));
		}
		expect(assignedDate?.disabled).toBe(false);
		expect(assignedDate?.value).toBe("2026-08-04");
		if (purposeSelect) {
			purposeSelect.value = "convention_campaign";
			purposeSelect.dispatchEvent(new Event("change", { bubbles: true }));
		}
		const saveAssignment = [...(assignmentDialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Save assignment");
		saveAssignment?.click();
		await vi.waitFor(() => {
			expect(writtenPayload).not.toBeNull();
		});
		expect(writtenPayload).toEqual({
			allocationType: "midweek_group",
			allocationGroupId: null,
			allocationPurpose: "convention_campaign",
			allocationAssignedDate: "2026-08-04",
			allocationEstimatedCompletionDate: null,
			expectedAllocationRevision: defaultTerritoryAllocationRevision,
		});
		expect(writtenPayload).not.toHaveProperty("groupId");

		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Assign territory"]')).toBeNull();
		});
		const exportOptions = mount.querySelector<HTMLDetailsElement>("details.clm-territory-map-export-options");
		exportOptions?.querySelector("summary")?.click();
		expect(exportOptions?.open).toBe(true);
		const exportButton = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Export this card PDF");
		expect(exportButton).toBeDefined();
		exportButton?.click();
		await vi.waitFor(() => {
			expect(exportPayload).not.toBeNull();
		});
		expect(exportPayload).toEqual({ type: "territory-cards-pdf", groupId: null, territoryIds: ["territory-1"] });

		writtenPayload = null;
		const addButton = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((button) => button.textContent === "Add territory");
		addButton?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Add territory"]');
		expect(dialog).not.toBeNull();
		const targetSelect = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		expect(targetSelect).not.toBeNull();
		expect(targetSelect?.value).toBe("unassigned");
		if (targetSelect) {
			targetSelect.value = "group:5";
			targetSelect.dispatchEvent(new Event("change", { bubbles: true }));
		}
		const helpId = targetSelect?.getAttribute("aria-describedby");
		expect(helpId).toBeTruthy();
		expect(document.getElementById(String(helpId))?.textContent).toContain("Worked roads and assignment completion are recorded separately on Territory Progress");

		const number = dialog?.querySelector<HTMLInputElement>('input[name="number"]');
		if (number) number.value = "29";
		const geometryFields = dialog?.querySelectorAll<HTMLTextAreaElement>(".clm-geometry-json-fallback textarea");
		expect(geometryFields).toHaveLength(2);
		if (geometryFields?.[0]) {
			geometryFields[0].value = JSON.stringify([
				{ lat: -29.79, lng: 10.82 },
				{ lat: -29.78, lng: 10.83 },
				{ lat: -29.80, lng: 10.84 },
			]);
		}
		const submit = [...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((button) => button.textContent === "Add territory");
		submit?.click();
		await vi.waitFor(() => {
			expect(writtenPayload).not.toBeNull();
		});
		expect(writtenPayload).toMatchObject({
			allocationType: "service_group",
			allocationGroupId: 5,
			allocationPurpose: "field_service",
			allocationAssignedDate: "2026-08-04",
			allocationEstimatedCompletionDate: null,
			number: 29,
		});
		expect(writtenPayload).not.toHaveProperty("groupId");
	});

	it("keeps card status distinct while completing and reopening the current allocation from the assignment dialog", async () => {
		const completionWrites: Record<string, unknown>[] = [];
		const reopenWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			onCycleComplete: (body) => completionWrites.push(body),
			onCycleReopen: (body) => reopenWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());

		const edit = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Edit territory");
		edit?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull());
		const editDialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		expect(editDialog?.querySelector('select[name="status"]')?.closest("label")?.textContent).toContain("Card status");
		expect(editDialog?.querySelector('select[name="allocationWorkStatus"]')?.closest("label")?.textContent).toContain("Work status");
		[...(editDialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Cancel")?.click();

		const assign = [...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Assign territory");
		assign?.click();
		let dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const workStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		const completionDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationDateCompleted"]');
		expect(workStatus?.value).toBe("in_progress");
		expect(completionDate?.disabled).toBe(true);
		if (workStatus) {
			workStatus.value = "completed";
			workStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		expect(completionDate?.disabled).toBe(false);
		expect(completionDate?.required).toBe(true);
		expect(completionDate?.value).toBe("2026-08-04");
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Save assignment")?.click();

		await vi.waitFor(() => expect(completionWrites).toHaveLength(1));
		expect(completionWrites[0]).toEqual({ dateCompleted: "2026-08-04", expectedVersion: 1, confirmIncomplete: false, sourceRevision: null });
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Assign territory"]')).toBeNull());

		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Assign territory")?.click();
		dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const reopenedStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		const reopenedCompletionDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationDateCompleted"]');
		const reopenedAssignedDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationAssignedDate"]');
		expect(reopenedStatus?.value).toBe("completed");
		if (reopenedAssignedDate) {
			reopenedAssignedDate.value = "2026-08-05";
			reopenedAssignedDate.dispatchEvent(new Event("change", { bubbles: true }));
		}
		expect(reopenedStatus?.value).toBe("in_progress");
		expect(reopenedCompletionDate?.value).toBe("");
		if (reopenedAssignedDate) {
			reopenedAssignedDate.value = "2026-08-04";
			reopenedAssignedDate.dispatchEvent(new Event("change", { bubbles: true }));
		}
		expect(reopenedStatus?.value).toBe("completed");
		if (reopenedStatus) {
			reopenedStatus.value = "in_progress";
			reopenedStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Save assignment")?.click();

		await vi.waitFor(() => expect(reopenWrites).toHaveLength(1));
		expect(reopenWrites[0]).toEqual({ expectedVersion: 2 });
	});

	it("does not sync a completed allocation after the card is retired", async () => {
		const completionWrites: Record<string, unknown>[] = [];
		const reopenWrites: Record<string, unknown>[] = [];
		const territoryWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			territoryCycleStatus: "completed",
			territoryCycleDateCompleted: "2026-08-04",
			onTerritoryWrite: (body) => territoryWrites.push(body),
			onCycleComplete: (body) => completionWrites.push(body),
			onCycleReopen: (body) => reopenWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Edit territory")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const cardStatus = dialog?.querySelector<HTMLSelectElement>('select[name="status"]');
		if (cardStatus) cardStatus.value = "retired";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(territoryWrites).toHaveLength(1));
		expect(completionWrites).toEqual([]);
		expect(reopenWrites).toEqual([]);
	});

	it("does not resync stale completed state when a notes-only save races with a concurrent reopen", async () => {
		const cycleWrites: string[] = [];
		const territoryWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			territoryCycleStatus: "completed",
			territoryCycleDateCompleted: "2026-08-04",
			concurrentCycleReopenAfterTerritoryWrite: true,
			onTerritoryWrite: (body) => territoryWrites.push(body),
			onRequest: (path, method) => {
				if (method === "POST" && path.includes("territory-allocation-cycles/")) cycleWrites.push(path);
			},
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Edit territory")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const notes = dialog?.querySelector<HTMLTextAreaElement>('textarea[name="notes"]');
		if (notes) notes.value = "Notes only";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(territoryWrites).toHaveLength(1));
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).toBeNull());
		expect(cycleWrites).toEqual([]);
	});

	it("updates a completed cycle date atomically without reopening it", async () => {
		const completionWrites: Record<string, unknown>[] = [];
		const reopenWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			territoryCycleStatus: "completed",
			territoryCycleDateCompleted: "2026-08-04",
			onCycleComplete: (body) => completionWrites.push(body),
			onCycleReopen: (body) => reopenWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Edit territory")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const completionDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationDateCompleted"]');
		if (completionDate) completionDate.value = "2026-08-05";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(completionWrites).toHaveLength(1));
		expect(completionWrites[0]).toEqual({ dateCompleted: "2026-08-05", expectedVersion: 1, confirmIncomplete: false, sourceRevision: null });
		expect(reopenWrites).toEqual([]);
		expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).toBeNull();
	});

	it("uses the post-PATCH cycle token when a schedule change and completion are saved together", async () => {
		const completionWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			territoryAllocationEstimatedCompletionDate: "2026-08-19",
			onCycleComplete: (body) => completionWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Edit territory")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const estimate = dialog?.querySelector<HTMLInputElement>('input[name="allocationEstimatedCompletionDate"]');
		if (estimate) {
			estimate.value = "2026-08-20";
			estimate.dispatchEvent(new Event("change", { bubbles: true }));
		}
		const workStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		if (workStatus) {
			workStatus.value = "completed";
			workStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(completionWrites).toHaveLength(1));
		expect(completionWrites[0]).toEqual({
			dateCompleted: "2026-08-04",
			expectedVersion: 2,
			confirmIncomplete: false,
			sourceRevision: null,
		});
		expect(mount.textContent).not.toContain("work status was not overwritten");
	});

	it("uses the new cycle token when a retired card is reactivated and completed together", async () => {
		const completionWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryStatus: "retired",
			territoryAllocationAssignedDate: "2026-08-04",
			territoryCycleAvailable: false,
			onCycleComplete: (body) => completionWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Edit territory")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const cardStatus = dialog?.querySelector<HTMLSelectElement>('select[name="status"]');
		if (cardStatus) {
			cardStatus.value = "active";
			cardStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		const workStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		expect(workStatus?.disabled).toBe(false);
		if (workStatus) {
			workStatus.value = "completed";
			workStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Update territory")?.click();

		await vi.waitFor(() => expect(completionWrites).toHaveLength(1));
		expect(completionWrites[0]).toEqual({
			dateCompleted: "2026-08-04",
			expectedVersion: 1,
			confirmIncomplete: false,
			sourceRevision: null,
		});
		expect(mount.textContent).not.toContain("completion status still needs to be saved");
	});

	it("refuses to overwrite work status when the loaded cycle was concurrently reopened", async () => {
		const completionWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			territoryCycleStatus: "completed",
			territoryCycleDateCompleted: "2026-08-04",
			concurrentCycleReopenAfterTerritoryWrite: true,
			onCycleComplete: (body) => completionWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Edit territory")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const completionDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationDateCompleted"]');
		if (completionDate) completionDate.value = "2026-08-05";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Update territory")?.click();
		await vi.waitFor(() => expect(mount.textContent).toContain("work status was not overwritten"));
		expect(completionWrites).toEqual([]);
	});

	it("keeps the original CAS token for an Assign-dialog date correction", async () => {
		const completionWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			territoryCycleStatus: "completed",
			territoryCycleDateCompleted: "2026-08-04",
			concurrentCycleReopenAfterTerritoryWrite: true,
			onCycleComplete: (body) => completionWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Assign territory")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const completionDate = dialog?.querySelector<HTMLInputElement>('input[name="allocationDateCompleted"]');
		if (completionDate) completionDate.value = "2026-08-05";
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Save assignment")?.click();
		await vi.waitFor(() => expect(mount.textContent).toContain("work status was not overwritten"));
		expect(completionWrites).toEqual([]);
	});

	it("does not complete a replacement allocation created after the territory PATCH", async () => {
		const completionWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationType: "unassigned",
			territoryAllocationGroupId: null,
			concurrentCycleReplacementAfterTerritoryWrite: true,
			onCycleComplete: (body) => completionWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Assign territory")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const responsible = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		if (responsible) {
			responsible.value = "group:1";
			responsible.dispatchEvent(new Event("change", { bubbles: true }));
		}
		const workStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		if (workStatus) {
			workStatus.value = "completed";
			workStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Save assignment")?.click();
		await vi.waitFor(() => expect(mount.textContent).toContain("work status was not overwritten"));
		expect(completionWrites).toEqual([]);
	});

	it("offers a recoverable reload when work-status sync and the post-save refresh both fail", async () => {
		const mount = startTerritoryView({
			territoryAllocationType: "unassigned",
			territoryAllocationGroupId: null,
			concurrentCycleReplacementAfterTerritoryWrite: true,
			refreshFailuresAfterTerritoryWrite: 1,
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Assign territory")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const responsible = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		if (responsible) {
			responsible.value = "group:1";
			responsible.dispatchEvent(new Event("change", { bubbles: true }));
		}
		const workStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		if (workStatus) {
			workStatus.value = "completed";
			workStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])]
			.find((control) => control.textContent === "Save assignment")?.click();

		await vi.waitFor(() => expect(mount.textContent).toContain("The saved change is complete"));
		expect(mount.textContent).toContain("completion status still needs to be saved");
		expect(mount.textContent).toContain("The refreshed territory list is temporarily unavailable.");
		const reload = [...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Reload territory view");
		expect(reload).toBeDefined();
		expect(document.activeElement).toBe(reload);
		reload?.click();

		await vi.waitFor(() => expect(mount.textContent).toContain("Territories"));
		await vi.waitFor(() => expect(mount.textContent).toContain("completion status still needs to be saved"));
		expect(mount.querySelector(".notice-warning")?.textContent).toContain("Retry from Edit territory or Territory Progress");
		expect([...mount.querySelectorAll<HTMLButtonElement>("button")]
			.some((control) => control.textContent === "Reload territory view")).toBe(false);
	});

	it("requires explicit confirmation before completing an assignment with roads still unmarked", async () => {
		const territoryWrites: Record<string, unknown>[] = [];
		const completionWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			territoryCycleRoadCount: 2,
			territoryCycleWorkedRoadCount: 1,
			onTerritoryWrite: (body) => territoryWrites.push(body),
			onCycleComplete: (body) => completionWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Assign territory")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const workStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		if (workStatus) {
			workStatus.value = "completed";
			workStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Save assignment")?.click();
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		const confirmDialog = document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!;
		expect(confirmDialog.textContent).toContain("Only 1 of 2 planned road sections are marked worked. Complete this assignment anyway?");
		[...confirmDialog.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Cancel")?.click();
		await vi.waitFor(() => expect(dialog?.textContent).toContain("Completion was cancelled"));
		expect(territoryWrites).toEqual([]);
		expect(completionWrites).toEqual([]);
	});

	it("rechecks a newly created allocation cycle before allowing incomplete completion", async () => {
		const territoryWrites: Record<string, unknown>[] = [];
		const completionWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationType: "unassigned",
			territoryAllocationGroupId: null,
			territoryCycleRoadCount: 2,
			territoryCycleWorkedRoadCount: 0,
			onTerritoryWrite: (body) => territoryWrites.push(body),
			onCycleComplete: (body) => completionWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Assign territory")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const responsible = dialog?.querySelector<HTMLSelectElement>('select[name="allocationTarget"]');
		if (responsible) {
			responsible.value = "group:1";
			responsible.dispatchEvent(new Event("change", { bubbles: true }));
		}
		const workStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		if (workStatus) {
			workStatus.value = "completed";
			workStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Save assignment")?.click();
		await vi.waitFor(() => expect(territoryWrites).toHaveLength(1));
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		const confirmDialog = document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!;
		expect(confirmDialog.textContent).toContain("Only 0 of 2 planned road sections are marked worked. Complete this assignment anyway?");
		[...confirmDialog.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Cancel")?.click();
		await vi.waitFor(() => expect(mount.textContent).toContain("saved and remains in progress"));
		expect(completionWrites).toEqual([]);
	});

	it("uses full cycle detail to confirm incomplete roads when an unbound summary reports zero", async () => {
		const territoryWrites: Record<string, unknown>[] = [];
		const completionWrites: Record<string, unknown>[] = [];
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			territoryCycleRoadCount: 0,
			territoryCycleDetailRoadCount: 2,
			territoryCycleWorkedRoadCount: 1,
			onTerritoryWrite: (body) => territoryWrites.push(body),
			onCycleComplete: (body) => completionWrites.push(body),
		});
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Assign territory")?.click();
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Assign territory"]');
		const workStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		if (workStatus) {
			workStatus.value = "completed";
			workStatus.dispatchEvent(new Event("change", { bubbles: true }));
		}
		[...(dialog?.querySelectorAll<HTMLButtonElement>("button") || [])].find((control) => control.textContent === "Save assignment")?.click();
		await vi.waitFor(() => expect(territoryWrites).toHaveLength(1));
		await vi.waitFor(() => expect(document.querySelector(".clm-dialog.clm-dialog-confirm")).not.toBeNull());
		const confirmDialog = document.querySelector<HTMLElement>(".clm-dialog.clm-dialog-confirm")!;
		expect(confirmDialog.textContent).toContain("Only 1 of 2 planned road sections are marked worked. Complete this assignment anyway?");
		[...confirmDialog.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Cancel")?.click();
		await vi.waitFor(() => expect(mount.textContent).toContain("saved and remains in progress"));
		expect(completionWrites).toEqual([]);
	});

	it("invites managers to open migrated card progress instead of reporting no planned roads", async () => {
		const mount = startTerritoryView({
			territoryAllocationAssignedDate: "2026-08-04",
			territoryCycleRoadCount: 0,
			territoryCycleHasMapCard: true,
			territoryCycleSourceBound: false,
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Open to load planned roads"));
		expect(mount.textContent).not.toContain("No planned roads");
	});

	it.each([
		["retired card", { territoryStatus: "retired" as const }, "retired or transferred"],
		["exception card", { territoryIsException: true }, "exception territory"],
		["unassigned card", { territoryAllocationType: "unassigned" as const }, "Assign responsibility"],
	])("disables Work status for a %s and explains why", async (_label, options, reason) => {
		const mount = startTerritoryView(options);
		await vi.waitFor(() => expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull());
		[...mount.querySelectorAll<HTMLButtonElement>("button")].find((control) => control.textContent === "Edit territory")?.click();
		await vi.waitFor(() => expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull());
		const dialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]');
		const workStatus = dialog?.querySelector<HTMLSelectElement>('select[name="allocationWorkStatus"]');
		expect(workStatus?.disabled).toBe(true);
		expect(workStatus?.title).toContain(reason);
		expect(dialog?.querySelector(".clm-territory-work-status-help")?.textContent).toContain(reason);
	});

	it("excludes an exception card's row action while keeping another active card assignable", async () => {
		const mount = startTerritoryView({
			territoryIsException: true,
			additionalTerritories: [{
				id: "territory-2",
				number: 2,
				locality: "Knoll Central",
				allocationType: "service_group",
				allocationGroupId: 1,
			}],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Knoll Central"));

		expect(mount.querySelector('button[aria-label="Assign territory: 1 — Knoll East"]')).toBeNull();
		const validRowAction = mount.querySelector<HTMLButtonElement>('button[aria-label="Assign territory: 2 — Knoll Central"]');
		expect(validRowAction).not.toBeNull();
		expect([...mount.querySelectorAll<HTMLButtonElement>("button")]
			.filter((control) => control.textContent === "Assign territory")).toHaveLength(1);

		validRowAction?.click();
		expect(document.querySelector<HTMLSelectElement>(
			'.clm-dialog[aria-label="Assign territory"] select[name="territoryId"]',
		)?.value).toBe("territory-2");
	});

	it("exposes interactive canvas ARIA semantics and rotated single-pointer pan buttons in the S-12 map editor", async () => {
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
		const paintedPoints: Array<{ x: number; y: number }> = [];
		const context = territoryCanvasContext();
		context.moveTo = vi.fn((x: number, y: number) => {
			paintedPoints.push({ x, y });
		});
		vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(context);

		const mount = startTerritoryView({
			mapTileUrl: "https://tiles.example.test/{z}/{x}/{y}.png",
			territoryMapCard: territoryMapCardFixture([[
				{ lat: -29.80, lng: 10.80 },
				{ lat: -29.80, lng: 10.82 },
				{ lat: -29.78, lng: 10.82 },
				{ lat: -29.78, lng: 10.80 },
			]]),
		});
		await vi.waitFor(() => {
			expect(mount.querySelector("#clm-territory-list-heading")).not.toBeNull();
		});
		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Edit territory")?.click();
		await vi.waitFor(() => {
			expect(document.querySelector('.clm-dialog[aria-label="Edit territory 1"]')).not.toBeNull();
		});
		const editDialog = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1"]')!;
		[...editDialog.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Edit S-12 card")?.click();
		const editorDialog = await vi.waitFor(() => {
			const value = document.querySelector<HTMLElement>('.clm-dialog[aria-label="Edit territory 1 S-12 card"]');
			expect(value).not.toBeNull();
			return value!;
		});

		const canvas = editorDialog.querySelector<HTMLCanvasElement>(".clm-territory-map-canvas")!;
		expect(canvas.getAttribute("role")).toBe("application");
		expect(canvas.getAttribute("aria-roledescription")).toBe("interactive map");
		expect(canvas.getAttribute("tabindex")).toBe("0");
		expect(canvas.getAttribute("aria-label")).toContain("Interactive map editor");
		expect(canvas.getAttribute("aria-keyshortcuts")).toContain("ArrowUp");
		const describedBy = canvas.getAttribute("aria-describedby") || "";
		expect(describedBy).not.toBe("");
		const canvasHelpText = document.getElementById(describedBy)?.textContent || "";
		expect(canvasHelpText).toContain("Pan buttons");
		expect(canvasHelpText).toContain("Shift+Tab to go back to the map buttons, or Tab to leave the map.");
		expect(canvasHelpText).not.toContain("toolbar controls");

		const panGroup = editorDialog.querySelector<HTMLElement>('.clm-territory-map-zoom [role="group"][aria-label="Map pan controls"]')!;
		expect(panGroup).not.toBeNull();
		const panButton = (label: string) => {
			const control = [...panGroup.querySelectorAll<HTMLButtonElement>("button")]
				.find((item) => item.textContent === label);
			expect(control).toBeDefined();
			expect(control?.getAttribute("aria-controls")).toBe(canvas.id);
			return control!;
		};
		const panUp = panButton("Pan up");
		const panDown = panButton("Pan down");
		const panLeft = panButton("Pan left");
		const panRight = panButton("Pan right");

		const rotationInput = editorDialog.querySelector<HTMLInputElement>('input[name="territoryMapRotation"]')!;
		rotationInput.value = "90";
		rotationInput.dispatchEvent(new Event("change", { bubbles: true }));
		await vi.waitFor(() => expect(paintedPoints.length).toBeGreaterThan(0));

		const lastPaintedPoint = async (action: () => void) => {
			paintedPoints.length = 0;
			action();
			await vi.waitFor(() => expect(paintedPoints.length).toBeGreaterThan(0));
			return paintedPoints[0];
		};

		const status = editorDialog.querySelector<HTMLElement>(".clm-territory-map-status")!;
		const before = await lastPaintedPoint(() => {
			canvas.dispatchEvent(new KeyboardEvent("keydown", { key: "ArrowRight", bubbles: true }));
		});
		expect(status.textContent).toBe("Map panned with the keyboard.");

		const afterUp = await lastPaintedPoint(() => panUp.click());
		expect(status.textContent).toBe("Map panned up.");
		expect(afterUp.y).toBeGreaterThan(before.y);
		expect(Math.abs(afterUp.x - before.x)).toBeLessThan(1);

		const afterDown = await lastPaintedPoint(() => panDown.click());
		expect(status.textContent).toBe("Map panned down.");
		expect(afterDown.y).toBeCloseTo(before.y, 1);

		const afterLeft = await lastPaintedPoint(() => panLeft.click());
		expect(status.textContent).toBe("Map panned left.");
		expect(afterLeft.x).toBeGreaterThan(afterDown.x);

		const afterRight = await lastPaintedPoint(() => panRight.click());
		expect(status.textContent).toBe("Map panned right.");
		expect(afterRight.x).toBeCloseTo(afterDown.x, 1);
	});

	it("exposes interactive canvas ARIA semantics and single-pointer pan buttons in the boundary explorer", async () => {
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
		const paintedPoints: Array<{ x: number; y: number }> = [];
		const context = territoryCanvasContext();
		context.moveTo = vi.fn((x: number, y: number) => {
			paintedPoints.push({ x, y });
		});
		vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(context);

		const mount = startTerritoryView({
			mapTileUrl: "https://tiles.example.test/{z}/{x}/{y}.png",
			mapCardBoundaryItems: [{
				territoryId: "territory-1",
				number: 1,
				locality: "Knoll East",
				boundarySections: [[
					{ lat: -29.80, lng: 10.80 },
					{ lat: -29.80, lng: 10.86 },
					{ lat: -29.76, lng: 10.86 },
					{ lat: -29.76, lng: 10.80 },
				]],
			}],
		});
		await vi.waitFor(() => expect(mount.textContent).toContain("Explore all boundaries"));
		[...mount.querySelectorAll<HTMLButtonElement>("button")]
			.find((control) => control.textContent === "Explore all boundaries")?.click();
		const dialog = await vi.waitFor(() => {
			const value = document.querySelector<HTMLElement>(".clm-territory-boundary-explorer-dialog");
			expect(value).not.toBeNull();
			return value!;
		});

		const canvas = dialog.querySelector<HTMLCanvasElement>(".clm-territory-boundary-explorer-canvas")!;
		expect(canvas.getAttribute("role")).toBe("application");
		expect(canvas.getAttribute("aria-roledescription")).toBe("interactive map");
		expect(canvas.getAttribute("tabindex")).toBe("0");
		expect(canvas.getAttribute("aria-label")).toContain("Interactive territory coverage map");
		expect(canvas.getAttribute("aria-keyshortcuts")).toContain("ArrowUp");
		const describedBy = canvas.getAttribute("aria-describedby") || "";
		expect(describedBy).not.toBe("");
		const canvasHelpText = document.getElementById(describedBy)?.textContent || "";
		expect(canvasHelpText).toContain("Pan buttons");
		expect(canvasHelpText).toContain("Shift+Tab to go back to the map buttons, or Tab to leave the map.");
		expect(canvasHelpText).not.toContain("toolbar controls");

		const panGroup = dialog.querySelector<HTMLElement>('.clm-territory-boundary-explorer-toolbar [role="group"][aria-label="Map pan controls"]')!;
		expect(panGroup).not.toBeNull();
		const panButton = (label: string) => {
			const control = [...panGroup.querySelectorAll<HTMLButtonElement>("button")]
				.find((item) => item.textContent === label);
			expect(control).toBeDefined();
			expect(control?.getAttribute("aria-controls")).toBe(canvas.id);
			return control!;
		};
		const panUp = panButton("Pan up");
		const panDown = panButton("Pan down");
		const panLeft = panButton("Pan left");
		const panRight = panButton("Pan right");

		await vi.waitFor(() => expect(paintedPoints.length).toBeGreaterThan(0));
		const baseline = paintedPoints[0];
		const status = dialog.querySelector<HTMLElement>(".clm-territory-boundary-explorer-map-status")!;

		const panAndSample = async (control: HTMLButtonElement) => {
			paintedPoints.length = 0;
			control.click();
			await vi.waitFor(() => expect(paintedPoints.length).toBeGreaterThan(0));
			return paintedPoints[0];
		};

		const afterUp = await panAndSample(panUp);
		expect(status.textContent).toBe("Map panned up.");
		expect(afterUp.y).toBeGreaterThan(baseline.y);

		const afterDown = await panAndSample(panDown);
		expect(status.textContent).toBe("Map panned down.");
		expect(afterDown.y).toBeCloseTo(baseline.y, 1);

		const afterLeft = await panAndSample(panLeft);
		expect(status.textContent).toBe("Map panned left.");
		expect(afterLeft.x).toBeGreaterThan(baseline.x);

		const afterRight = await panAndSample(panRight);
		expect(status.textContent).toBe("Map panned right.");
		expect(afterRight.x).toBeCloseTo(baseline.x, 1);
	});
});
