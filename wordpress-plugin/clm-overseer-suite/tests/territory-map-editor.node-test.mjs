// Node-native runtime regressions for the production territory-map helpers.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../assets/admin-app.js', import.meta.url), 'utf8');
const roadLookupSource = readFileSync(new URL('../includes/Domain/Territory_Road_Lookup.php', import.meta.url), 'utf8');
const rendererRevisionMatch = source.match(/\bconst territoryMapRendererRevision = ([1-9][0-9]*);/);
assert.ok(rendererRevisionMatch, 'Expected one production renderer revision');
const rendererRevision = Number(rendererRevisionMatch[1]);

function declaration(name) {
	const markers = [`\n\tfunction ${name}(`, `\n\tasync function ${name}(`];
	const starts = markers.map((marker) => source.indexOf(marker)).filter((position) => position >= 0);
	assert.equal(starts.length, 1, `Expected one production declaration for ${name}`);
	const start = starts[0] + 1;
	const next = [
		source.indexOf('\n\tfunction ', start + 10),
		source.indexOf('\n\tasync function ', start + 10)
	].filter((position) => position >= 0);
	assert.ok(next.length, `Expected a declaration after ${name}`);
	return source.slice(start, Math.min(...next));
}

const functionNames = [
	'territoryMapRoadStyle',
	'territoryMapRoadPaintStyle',
	'territoryMapRendererMatchesConfiguration',
	'territoryMapRequireCurrentRenderer',
	'territoryMapSavedRendererNotice',
	'territoryMapRoadLookupWaitSeconds',
	'territoryMapRoadCoverageNotice',
	'territoryMapRotation',
	'territoryMapRotateDelta',
	'territoryMapUnrotateDelta',
	'territoryMapRotatedViewportHalfExtents',
	'territoryMapDrawLines',
	'territoryMapClipToBoundarySections',
	'territoryMapCaptureDateLabel',
	'territoryMapLatLng',
	'territoryMapPoints',
	'territoryMapBoundary',
	'territoryMapBoundaryBounds',
	'territoryMapBoundarySections',
	'territoryMapBoundarySectionsWithBounds',
	'territoryMapSavedBoundaryReferences',
	'territoryMapBoundaryExplorerColor',
	'territoryMapBoundaryExplorerData',
	'territoryMapBoundaryExplorerFitPoints',
	'territoryMapGraphemes',
	'territoryMapBoundaryExplorerLabel',
	'territoryMapBoundaryExplorerLabelLayout',
	'territoryMapBoundaryExplorerLabelCandidates',
	'territoryMapBoundaryExplorerLabelPosition',
	'territoryMapRectanglesOverlap',
	'territoryMapRectangleCollisionIndex',
	'territoryMapAttributionLayout',
	'territoryMapBoundaryExplorerExportAnnotationLayout',
	'territoryMapBoundaryExplorerCardLabelPlacements',
	'territoryMapPaintCoverageGapMask',
	'territoryMapHighlight',
	'territoryMapHighlights',
	'territoryMapInitialHighlights',
	'territoryMapPointInBoundary',
	'territoryMapBoundarySectionIndex',
	'territoryMapPointOnSegment',
	'territoryMapInterpolatePoint',
	'territoryMapPointsEqual',
	'territoryMapSegmentBoundaryParameters',
	'territoryMapClipPolyline',
	'territoryMapClipPolylineToSections',
	'territoryMapRoadJunctionPoints',
	'territoryMapSplitPolylineAtJunctions',
	'territoryMapRoadBlockCandidates',
	'territoryMapSectionIdentity',
	'territoryMapPolylineEdgeIdentity',
	'territoryMapHighlightGeometryIdentity',
	'territoryMapHighlightIdentity',
	'territoryMapHighlightMatchesCandidate',
	'territoryMapCandidateSelectionState',
	'territoryMapApplyCandidateSelection',
	'territoryMapBlockReplacements',
	'territoryMapApplyBlockReplacements',
	'territoryMapStaleRoadHighlights',
	'territoryMapRoadBlockLabels',
	'territoryMapBuildRoadLookup',
	'territoryMapPrepareCardPayload',
	'territoryMapLoadTile'
];

const context = {
	Date,
	Intl,
	Map,
	Math,
	Number,
	Promise,
	Set,
	String
};
context.globalThis = context;
vm.runInNewContext(`
	'use strict';
	const browserLocale = 'en-ZA';
	const territoryMapCardWidth = 1600;
	const territoryMapCardHeight = 800;
	const territoryMapRendererRevision = ${rendererRevision};
	const territoryMapStalePageMessage = 'This Territory Admin page is using an out-of-date S-12 map renderer. Hard-refresh and reopen the card.';
	const territoryMapAttribution = 'Map data © OpenStreetMap contributors · ODbL · https://www.openstreetmap.org/copyright';
	const territoryMapCardRecord = (value) => value && typeof value === 'object' ? value : null;
	const territoryMapImageDataUrl = (value) => /^data:image\\/jpeg;base64,/.test(String(value || '')) ? String(value) : '';
	const territoryMapConfiguration = () => ({ rendererRevision: territoryMapRendererRevision });
	const territoryMapLimits = Object.freeze({
		exportCards: 50,
		boundarySections: 20,
		boundaryPoints: 1000,
		congregationBoundaryPoints: 5000,
		boundaryReferenceCards: 500,
		boundaryReferencePoints: 100000,
		highlights: 500,
		highlightPoints: 5000,
		totalCardPoints: 10000,
		referenceFeatures: 2000,
		referencePoints: 50000
	});
	const territoryMapScreenPoint = (point) => Number.isFinite(point?.x) && Number.isFinite(point?.y)
		? point
		: ({ x: point?.lng, y: point?.lat });
	${functionNames.map(declaration).join('\n')}
	globalThis.territoryMapTestHooks = { ${functionNames.join(', ')} };
`, context, { filename: 'assets/admin-app.js#territory-map-runtime' });

const hooks = context.territoryMapTestHooks;

const masterSourceContext = { Error, JSON, Promise, String };
masterSourceContext.globalThis = masterSourceContext;
vm.runInNewContext(`
	'use strict';
	let territoryMasterMapSource = { fileName: '', features: [] };
	let territoryMasterMapSourceGeneration = 0;
	let territoryMasterMapSourcePending = null;
	const requests = [];
	const territoryMapReadReferenceFile = async (file) => \`data:application/octet-stream;base64,\${file.name}\`;
	const territoryMapReferenceFeatures = (response) => response.features;
	const api = (path, options) => new Promise((resolve, reject) => requests.push({ path, options, resolve, reject }));
	${declaration('territoryMapClearMasterSource')}
	${declaration('territoryMapAwaitMasterSource')}
	${declaration('territoryMapLoadMasterSource')}
	globalThis.masterSourceTestHooks = {
		load: territoryMapLoadMasterSource,
		clear: territoryMapClearMasterSource,
		awaitCurrent: territoryMapAwaitMasterSource,
		requestCount: () => requests.length,
		resolveRequest: (index, fileName) => requests[index].resolve({
			fileName,
			features: [{ id: fileName, type: 'polygon', name: fileName, points: [{ lat: 1, lng: 2 }] }]
		}),
		rejectRequest: (index, message) => requests[index].reject(new Error(message)),
		source: () => ({ fileName: territoryMasterMapSource.fileName, features: [...territoryMasterMapSource.features] }),
		hasPending: () => territoryMasterMapSourcePending !== null
	};
`, masterSourceContext, { filename: 'assets/admin-app.js#territory-master-source-runtime' });
const masterSourceHooks = masterSourceContext.masterSourceTestHooks;

async function waitForMasterSourceRequests(count) {
	for (let attempt = 0; attempt < 10 && masterSourceHooks.requestCount() < count; attempt += 1) {
		await Promise.resolve();
	}
	assert.equal(masterSourceHooks.requestCount(), count);
}

const projectionFunctionNames = [
	'territoryMapClampZoom',
	'territoryMapZoomLabel',
	'territoryMapTileRenderView',
	'territoryMapRotation',
	'territoryMapRotateDelta',
	'territoryMapUnrotateDelta',
	'territoryMapRotatedViewportHalfExtents',
	'territoryMapNormalizeLongitude',
	'territoryMapProject',
	'territoryMapUnproject',
	'territoryMapPanStep',
	'territoryMapScreenPoint',
	'territoryMapTilePlan',
	'territoryMapLatLngAt',
	'territoryMapLatLng',
	'territoryMapPoints',
	'territoryMapProfileDefaultView',
	'territoryMapFitView',
	'territoryMapPaintTiles'
];
const projectionContext = { Map, Math, Number, Promise };
projectionContext.globalThis = projectionContext;
vm.runInNewContext(`
	'use strict';
	const config = {};
	const territoryMapCardWidth = 1600;
	const territoryMapCardHeight = 800;
	const territoryMapTileSize = 256;
	const territoryMapLimits = Object.freeze({ referencePoints: 50000 });
	const territoryMapLoadTile = async (url) => ({ url });
	${projectionFunctionNames.map(declaration).join('\n')}
	globalThis.territoryMapProjectionHooks = { ${projectionFunctionNames.join(', ')} };
`, projectionContext, { filename: 'assets/admin-app.js#territory-map-projection-runtime' });
const projectionHooks = projectionContext.territoryMapProjectionHooks;

// The same fit-view code with a server-provided starting view, as the
// bootstrap sends it once a congregation has saved one.
const configuredViewContext = { Map, Math, Number, Promise };
configuredViewContext.globalThis = configuredViewContext;
vm.runInNewContext(`
	'use strict';
	const config = { territoryMap: { defaultView: { center: { lat: 51.5072, lng: -0.1276 }, zoom: 12 } } };
	const territoryMapCardWidth = 1600;
	const territoryMapCardHeight = 800;
	const territoryMapTileSize = 256;
	const territoryMapLimits = Object.freeze({ referencePoints: 50000 });
	const territoryMapLoadTile = async (url) => ({ url });
	${projectionFunctionNames.map(declaration).join('\n')}
	globalThis.territoryMapConfiguredViewHooks = { territoryMapFitView };
`, configuredViewContext, { filename: 'assets/admin-app.js#territory-map-configured-view-runtime' });
const configuredViewHooks = configuredViewContext.territoryMapConfiguredViewHooks;
const square = [
	{ lat: -29.86, lng: 10.80 },
	{ lat: -29.86, lng: 10.82 },
	{ lat: -29.84, lng: 10.82 },
	{ lat: -29.84, lng: 10.80 }
];
const eastSquare = square.map((point) => ({ ...point, lng: point.lng + 0.04 }));

function circle(pointCount, centerLat, centerLng) {
	return Array.from({ length: pointCount }, (_, index) => {
		const angle = 2 * Math.PI * index / pointCount;
		return {
			lat: centerLat + (0.005 * Math.sin(angle)),
			lng: centerLng + (0.005 * Math.cos(angle))
		};
	});
}

test('save payload executes the production async render path without TDZ shadowing', async () => {
	let renderedState = null;
	const payload = await hooks.territoryMapPrepareCardPayload(
		{
			view: { center: square[0], zoom: 15, rotation: 35 },
			boundarySections: [[...square, square[0]], [...eastSquare, eastSquare[0]]],
			highlights: [],
			roadStyle: { color: '#2E7D32', opacity: 0.45 }
		},
		async (state) => {
			renderedState = state;
			return 'data:image/jpeg;base64,Y2FyZA==';
		},
		(state) => ({
			version: 4,
			view: state.view,
			boundarySections: state.boundarySections,
			highlights: state.highlights,
			roadStyle: state.roadStyle
		}),
		rendererRevision
	);

	assert.equal(payload.renderedImageDataUrl, 'data:image/jpeg;base64,Y2FyZA==');
	assert.equal(renderedState.boundarySections.length, 2);
	assert.equal(renderedState.boundarySections[0].length, 4, 'The first closing duplicate is normalized before rendering');
	assert.equal(renderedState.boundarySections[1].length, 4, 'Every section is normalized before rendering');
	assert.equal(Object.hasOwn(renderedState, 'boundary'), false);
	assert.equal(renderedState.view.zoom, 15);
	assert.equal(renderedState.view.center.lat, square[0].lat);
	assert.equal(renderedState.view.center.lng, square[0].lng);
	assert.equal(renderedState.roadStyle.color, '#2e7d32');
	assert.equal(renderedState.roadStyle.opacity, 0.45);
	assert.equal(renderedState.view.rotation, 35);
	assert.equal(payload.editorMetadata.version, 4);
	assert.equal(payload.editorMetadata.view.zoom, 15);
	assert.equal(payload.editorMetadata.view.center.lat, square[0].lat);
	assert.equal(payload.editorMetadata.view.center.lng, square[0].lng);
	assert.equal(payload.editorMetadata.view.rotation, 35);
	assert.equal(payload.editorMetadata.boundarySections.length, 2);
	assert.equal(payload.editorMetadata.highlights.length, 0);
	assert.equal(payload.editorMetadata.roadStyle.color, '#2e7d32');
	assert.equal(payload.editorMetadata.roadStyle.opacity, 0.45);
	assert.equal(payload.rendererRevision, rendererRevision);
});

test('renderer provenance blocks stale client snapshots and classifies saved cards conservatively', async () => {
	assert.equal(hooks.territoryMapRendererMatchesConfiguration(rendererRevision), true);
	assert.equal(hooks.territoryMapRendererMatchesConfiguration(rendererRevision + 1), false);
	assert.equal(hooks.territoryMapRendererMatchesConfiguration('1'), false);
	assert.throws(() => hooks.territoryMapRequireCurrentRenderer(null), /out-of-date S-12 map renderer/);

	let renderCalls = 0;
	await assert.rejects(
		hooks.territoryMapPrepareCardPayload(
			{
				view: { center: square[0], zoom: 15, rotation: 0 },
				boundarySections: [square],
				highlights: [],
				roadStyle: { color: '#15803d', opacity: 0.35 }
			},
			async () => {
				renderCalls += 1;
				return 'data:image/jpeg;base64,Y2FyZA==';
			},
			(state) => state,
			rendererRevision + 1
		),
		/out-of-date S-12 map renderer/
	);
	assert.equal(renderCalls, 0, 'A stale page is rejected before it spends time rendering a replacement JPEG');

	const image = 'data:image/jpeg;base64,Y2FyZA==';
	assert.equal(hooks.territoryMapSavedRendererNotice({ renderedImageDataUrl: image, rendererRevision }), '');
	assert.match(
		hooks.territoryMapSavedRendererNotice({ renderedImageDataUrl: image, rendererRevision: null }),
		/does not have verified map-renderer tracking/
	);
	assert.match(
		hooks.territoryMapSavedRendererNotice({ renderedImageDataUrl: image, rendererRevision: rendererRevision + 1 }),
		/different map renderer/
	);
	assert.equal(hooks.territoryMapSavedRendererNotice({ renderedImageDataUrl: null, rendererRevision: null }), '');
});

test('master source ignores stale loads and clear invalidates an in-flight request', async () => {
	const loadA = masterSourceHooks.load({ name: 'a.kmz', size: 100 });
	await waitForMasterSourceRequests(1);
	const loadB = masterSourceHooks.load({ name: 'b.kmz', size: 100 });
	await waitForMasterSourceRequests(2);

	masterSourceHooks.resolveRequest(1, 'b.kmz');
	await loadB;
	masterSourceHooks.resolveRequest(0, 'a.kmz');
	await loadA;
	assert.equal(masterSourceHooks.source().fileName, 'b.kmz', 'An older response cannot replace the newest source');

	const loadC = masterSourceHooks.load({ name: 'c.kmz', size: 100 });
	await waitForMasterSourceRequests(3);
	masterSourceHooks.clear();
	masterSourceHooks.resolveRequest(2, 'c.kmz');
	await loadC;
	assert.equal(masterSourceHooks.source().fileName, '', 'Clear remains authoritative after an older request finishes');
	assert.equal(masterSourceHooks.hasPending(), false);
});

test('card-editor wait follows replacement loads and preserves the last valid source after failure', async () => {
	const loadD = masterSourceHooks.load({ name: 'd.kmz', size: 100 });
	await waitForMasterSourceRequests(4);
	let waitSettled = false;
	const waiting = masterSourceHooks.awaitCurrent().then(() => { waitSettled = true; });
	const loadE = masterSourceHooks.load({ name: 'e.kmz', size: 100 });
	await waitForMasterSourceRequests(5);

	masterSourceHooks.resolveRequest(3, 'd.kmz');
	await loadD;
	await Promise.resolve();
	assert.equal(waitSettled, false, 'The editor keeps waiting when a newer load replaces the first');
	masterSourceHooks.resolveRequest(4, 'e.kmz');
	await Promise.all([loadE, waiting]);
	assert.equal(masterSourceHooks.source().fileName, 'e.kmz');

	const loadF = masterSourceHooks.load({ name: 'f.kmz', size: 100 });
	await waitForMasterSourceRequests(6);
	const failedLoad = assert.rejects(loadF, /parse failed/);
	const failedWait = masterSourceHooks.awaitCurrent();
	masterSourceHooks.rejectRequest(5, 'parse failed');
	await Promise.all([failedLoad, failedWait]);
	assert.equal(masterSourceHooks.source().fileName, 'e.kmz', 'A failed replacement keeps the prior valid source');
	assert.equal(masterSourceHooks.hasPending(), false);
});

test('quarter-level zoom uses integer source tiles without moving projected overlays', () => {
	assert.equal(projectionHooks.territoryMapClampZoom(16), 16);
	assert.equal(projectionHooks.territoryMapClampZoom(16.24), 16.25);
	assert.equal(projectionHooks.territoryMapClampZoom(16.5), 16.5);
	assert.equal(projectionHooks.territoryMapClampZoom(18.76), 18.75);
	assert.equal(projectionHooks.territoryMapClampZoom(1), 2);
	assert.equal(projectionHooks.territoryMapClampZoom(20), 19);
	assert.equal(projectionHooks.territoryMapClampZoom(Number.NaN), 2);
	assert.equal(projectionHooks.territoryMapZoomLabel(17), '17');
	assert.equal(projectionHooks.territoryMapZoomLabel(17.5), '17.5');

	for (const zoom of [13, 13.25, 13.5, 13.75, 14, 16, 16.25, 16.5, 16.75, 17, 17.25, 17.5, 17.75, 18, 18.75, 19]) {
		const tileView = projectionHooks.territoryMapTileRenderView(zoom);
		assert.ok(Number.isInteger(tileView.tileZoom), 'The tile provider must receive an integer zoom');
		assert.ok(tileView.tileZoom >= 2 && tileView.tileZoom <= 19);
		assert.equal(tileView.tileZoom, Math.floor(zoom), 'Source tiles must stay on one level until the next integer zoom');
		assert.ok(tileView.scale >= 1 - 1e-12 && tileView.scale < 2);

		const center = { lat: -29.85, lng: 10.82 };
		const point = { lat: -29.847, lng: 10.826 };
		const displayCenter = projectionHooks.territoryMapProject(center, zoom);
		const displayPoint = projectionHooks.territoryMapProject(point, zoom);
		const sourceCenter = projectionHooks.territoryMapProject(center, tileView.tileZoom);
		const sourcePoint = projectionHooks.territoryMapProject(point, tileView.tileZoom);
		assert.ok(Math.abs(((sourcePoint.x - sourceCenter.x) * tileView.scale) - (displayPoint.x - displayCenter.x)) < 1e-7);
		assert.ok(Math.abs(((sourcePoint.y - sourceCenter.y) * tileView.scale) - (displayPoint.y - displayCenter.y)) < 1e-7);
	}

	assert.equal(projectionHooks.territoryMapTileRenderView(17.25).tileZoom, 17);
	assert.equal(projectionHooks.territoryMapTileRenderView(17.5).tileZoom, 17);
	assert.equal(projectionHooks.territoryMapTileRenderView(17.75).tileZoom, 17);
	assert.equal(projectionHooks.territoryMapTileRenderView(18).tileZoom, 18);
	assert.equal(projectionHooks.territoryMapTileRenderView(13.25).tileZoom, 13);
	assert.equal(projectionHooks.territoryMapTileRenderView(13.5).tileZoom, 13);
	assert.equal(projectionHooks.territoryMapTileRenderView(13.75).tileZoom, 13);
	assert.equal(projectionHooks.territoryMapTileRenderView(14).tileZoom, 14);
	assert.match(source, /tileUrl\(tile\.z, tile\.x, tile\.y\)/, 'Fractional values are never sent in tile URLs');
	assert.doesNotMatch(source, /tileUrl\(zoom, x, y\)/);
});

test('fractional rotated tile plans cover the card and wrap both sides of the antimeridian', () => {
	for (const centerLng of [179.999, -179.999]) {
		const plan = projectionHooks.territoryMapTilePlan({
			center: { lat: 0, lng: centerLng },
			zoom: 16.5,
			rotation: 45
		});
		assert.equal(plan.tileZoom, 16);
		assert.equal(plan.scale, Math.SQRT2);
		assert.ok(plan.tiles.length > 0);
		assert.ok(plan.tiles.every((tile) => tile.z === 16));
		assert.ok(plan.tiles.every((tile) => tile.x >= 0 && tile.x < plan.tileCount));
		assert.ok(plan.tiles.every((tile) => tile.x === ((tile.rawX % plan.tileCount) + plan.tileCount) % plan.tileCount));
		assert.ok(plan.tiles.every((tile) => Math.abs(tile.size - (256 * Math.SQRT2)) < 1e-9));

		if (centerLng > 0) assert.ok(plan.tiles.some((tile) => tile.rawX >= plan.tileCount), 'East-edge tiles must wrap to x=0');
		else assert.ok(plan.tiles.some((tile) => tile.rawX < 0), 'West-edge tiles must wrap to the final x column');

		const corners = [
			[800 - plan.viewportHalfExtents.x, 400 - plan.viewportHalfExtents.y],
			[800 + plan.viewportHalfExtents.x, 400 - plan.viewportHalfExtents.y],
			[800 - plan.viewportHalfExtents.x, 400 + plan.viewportHalfExtents.y],
			[800 + plan.viewportHalfExtents.x, 400 + plan.viewportHalfExtents.y]
		];
		for (const [x, y] of corners) {
			assert.ok(plan.tiles.some((tile) => (
				x >= tile.dx - 1e-8 && x <= tile.dx + tile.size + 1e-8 &&
				y >= tile.dy - 1e-8 && y <= tile.dy + tile.size + 1e-8
			)), `The rotated viewport corner ${x}, ${y} must be covered`);
		}
	}
});

test('shared editor and explorer tile painting keeps quarter zoom on integer source tiles', async () => {
	for (const [label, width, height] of [['editor', 1600, 800], ['explorer', 1200, 700]]) {
		const draws = [];
		const drawingContext = {
			fillRect() {},
			save() {},
			translate() {},
			rotate() {},
			restore() {},
			drawImage(image, x, y, drawnWidth, drawnHeight) {
				draws.push({ url: image.url, x, y, width: drawnWidth, height: drawnHeight });
			}
		};
		const result = await projectionHooks.territoryMapPaintTiles(
			{ getContext: () => drawingContext },
			{ center: { lat: -29.85, lng: 10.81 }, zoom: 16.25, rotation: 15 },
			{ tileUrl: 'https://tiles.example/{z}/{x}/{y}.png' },
			new Map(),
			width,
			height
		);
		assert.equal(result.failed, 0, `${label} painter should load every test tile`);
		assert.ok(draws.length > 0, `${label} painter should draw source tiles`);
		assert.ok(draws.every((draw) => /\/16\/\d+\/\d+\.png$/.test(draw.url)), `${label} painter must request integer level 16`);
		assert.ok(draws.every((draw) => draw.width > 256 && draw.height === draw.width), `${label} painter must scale level-16 tiles for zoom 16.25`);
	}
});

test('map rotation normalizes signed turns and round-trips projected points at fractional zoom', () => {
	assert.equal(hooks.territoryMapRotation(0), 0);
	assert.equal(hooks.territoryMapRotation(195), -165);
	assert.equal(hooks.territoryMapRotation(-195), 165);
	assert.equal(hooks.territoryMapRotation(Number.POSITIVE_INFINITY), 0);

	for (const rotation of [0, 45, 90, -90, 179]) {
		const view = { center: square[0], zoom: 17.25, rotation };
		const center = projectionHooks.territoryMapScreenPoint(square[0], view);
		assert.ok(Math.abs(center.x - 800) < 1e-8);
		assert.ok(Math.abs(center.y - 400) < 1e-8);
		const screen = projectionHooks.territoryMapScreenPoint(square[2], view);
		const roundTrip = projectionHooks.territoryMapLatLngAt(screen.x, screen.y, view);
		assert.ok(Math.abs(roundTrip.lat - square[2].lat) < 1e-8, `Latitude must round-trip at ${rotation} degrees`);
		assert.ok(Math.abs(roundTrip.lng - square[2].lng) < 1e-8, `Longitude must round-trip at ${rotation} degrees`);
	}

	// The round trip above cannot pin the matrix: territoryMapUnrotateDelta is
	// defined as territoryMapRotateDelta(-rotation), so R(-t)R(t) is the identity
	// for any angle mapping, including a flipped sign or a doubled angle. Assert
	// the direction and magnitude the canvas is rotated by, so the drawn overlay
	// cannot drift away from the tiles beneath it.
	const north = { lat: square[0].lat + 0.02, lng: square[0].lng };
	const at45 = projectionHooks.territoryMapScreenPoint(north, { center: square[0], zoom: 17, rotation: 45 });
	assert.ok(at45.x - 800 > 1, 'Rotation must turn map north clockwise on screen, matching context.rotate');
	assert.ok(
		Math.abs((at45.x - 800) - (400 - at45.y)) < 1e-6,
		'A 45 degree card must split the northward offset equally into +x and -y'
	);
	const at90 = projectionHooks.territoryMapScreenPoint(north, { center: square[0], zoom: 17, rotation: 90 });
	assert.ok(at90.x - 800 > 1, 'A quarter turn must put map north to the right of centre');
	assert.ok(Math.abs(at90.y - 400) < 1e-6, 'A quarter turn must leave no vertical offset');
});

test('rotated tile coverage contains the full 1600 by 800 viewport', () => {
	const northUp = projectionHooks.territoryMapRotatedViewportHalfExtents(0);
	assert.ok(Math.abs(northUp.x - 800) < 1e-8);
	assert.ok(Math.abs(northUp.y - 400) < 1e-8);

	const quarterTurn = projectionHooks.territoryMapRotatedViewportHalfExtents(90);
	assert.ok(Math.abs(quarterTurn.x - 400) < 1e-8);
	assert.ok(Math.abs(quarterTurn.y - 800) < 1e-8);

	const diagonal = projectionHooks.territoryMapRotatedViewportHalfExtents(45);
	const expected = (1600 + 800) * Math.SQRT1_2 / 2;
	assert.ok(Math.abs(diagonal.x - expected) < 1e-8);
	assert.ok(Math.abs(diagonal.y - expected) < 1e-8);
});

test('an empty map with no saved starting view opens on the whole world, not a built-in place', () => {
	const view = projectionHooks.territoryMapFitView([]);

	assert.deepEqual({ ...view.center }, { lat: 0, lng: 0 });
	assert.equal(view.zoom, 2);
	assert.equal(view.rotation, 0);
	assert.doesNotMatch(source, /-29\.83|30\.84/, 'The admin bundle must not build in one congregation\'s map area');
});

test('an empty map opens on the saved starting view, and fitted points still win', () => {
	const empty = configuredViewHooks.territoryMapFitView([]);
	assert.deepEqual({ ...empty.center }, { lat: 51.5072, lng: -0.1276 });
	assert.equal(empty.zoom, 12);

	const fitted = configuredViewHooks.territoryMapFitView(square);
	assert.ok(Math.abs(fitted.center.lat - -29.85) < 0.01, 'Territory points must override the starting view');
	assert.ok(Math.abs(fitted.center.lng - 10.81) < 0.01, 'Territory points must override the starting view');
});

test('profile starting views fall back to the world view unless complete and in range', () => {
	const world = { center: { lat: 0, lng: 0 }, zoom: 2 };
	const view = (value) => JSON.parse(JSON.stringify(projectionHooks.territoryMapProfileDefaultView(value)));

	assert.deepEqual(view({ lat: -33.9249, lng: 18.4241, zoom: 14 }), { center: { lat: -33.9249, lng: 18.4241 }, zoom: 14 });
	assert.deepEqual(view({ lat: -85, lng: 180, zoom: 19 }), { center: { lat: -85, lng: 180 }, zoom: 19 });
	for (const invalid of [
		null,
		undefined,
		'51.5,-0.1',
		{ lat: 86, lng: 0, zoom: 12 },
		{ lat: 0, lng: 181, zoom: 12 },
		{ lat: 0, lng: 0, zoom: 1 },
		{ lat: 0, lng: 0, zoom: 12.5 },
		{ lat: 0, zoom: 12 },
		{ lat: Number.NaN, lng: 0, zoom: 12 }
	]) {
		assert.deepEqual(view(invalid), world, `Expected ${JSON.stringify(invalid)} to fall back to the world view`);
	}
});

test('fit view preserves rotation and gives a tall territory more usable zoom after a quarter turn', () => {
	const tallTerritory = [
		{ lat: -29.88, lng: 10.80 },
		{ lat: -29.84, lng: 10.801 },
		{ lat: -29.80, lng: 10.80 }
	];
	const northUp = projectionHooks.territoryMapFitView(tallTerritory, { rotation: 0 });
	const rotated = projectionHooks.territoryMapFitView(tallTerritory, { rotation: 90 });

	assert.equal(rotated.rotation, 90);
	assert.ok(rotated.zoom > northUp.zoom, 'Turning a tall extent into the wide card should permit a closer fit');
});

test('fit view frames a diagonal corridor by its own orientation, not its bounding box', () => {
	// A quarter turn is the one angle family where rotating an axis-aligned
	// bounding box happens to be exact, so it cannot detect a fit that ignores
	// the territory's orientation. A diagonal corridor can: aligning it with the
	// long axis of the card must frame it more tightly than leaving it north up.
	const corridor = [];
	for (let step = 0; step <= 20; step += 1) {
		const along = (step / 20 - 0.5) * 0.02;
		for (const side of [-0.0006, 0.0006]) {
			corridor.push({
				lat: -29.87 + (along - side) * Math.SQRT1_2,
				lng: 10.82 + (along + side) * Math.SQRT1_2
			});
		}
	}

	const northUp = projectionHooks.territoryMapFitView(corridor, { rotation: 0 });
	const aligned = projectionHooks.territoryMapFitView(corridor, { rotation: 45 });
	const crossed = projectionHooks.territoryMapFitView(corridor, { rotation: -45 });

	assert.ok(aligned.zoom > northUp.zoom, 'Aligning a diagonal corridor with the card must permit a closer fit');
	assert.notEqual(aligned.zoom, crossed.zoom, 'Opposite rotations must not fit identically');

	// The tighter fit must still show the whole boundary.
	const center = projectionHooks.territoryMapProject(aligned.center, aligned.zoom);
	for (const point of corridor) {
		const projected = projectionHooks.territoryMapProject(point, aligned.zoom);
		const offset = projectionHooks.territoryMapRotateDelta(
			projected.x - center.x,
			projected.y - center.y,
			aligned.rotation
		);
		assert.ok(Math.abs(offset.x) <= 800 + 1e-6, 'A fitted corridor must not overflow the card horizontally');
		assert.ok(Math.abs(offset.y) <= 400 + 1e-6, 'A fitted corridor must not overflow the card vertically');
	}
});

test('road highlights default to readable translucent green and accept a card colour', () => {
	const defaults = hooks.territoryMapRoadStyle();
	assert.equal(defaults.color, '#15803d');
	assert.equal(defaults.opacity, 0.35);

	const custom = hooks.territoryMapRoadStyle({ color: '#2E7D32', opacity: 0.5 });
	assert.equal(custom.color, '#2e7d32');
	assert.equal(custom.opacity, 0.5);

	assert.equal(hooks.territoryMapRoadStyle({ color: 'red', opacity: 0.14 }).color, '#15803d');
	assert.equal(hooks.territoryMapRoadStyle({ color: '#123456', opacity: 0.14 }).opacity, 0.15);
	assert.equal(hooks.territoryMapRoadStyle({ color: '#123456', opacity: 0.71 }).opacity, 0.7);
});

test('road lookup cooldown starts after completion and the client covers both bounded provider attempts', () => {
	assert.equal(hooks.territoryMapRoadLookupWaitSeconds(11000, 1000), 10);
	assert.equal(hooks.territoryMapRoadLookupWaitSeconds(11000, 10001), 1);
	assert.equal(hooks.territoryMapRoadLookupWaitSeconds(11000, 11000), 0);
	assert.equal(hooks.territoryMapRoadLookupWaitSeconds(11000, 12000), 0);
	const request = source.indexOf('data = await api(`territories/${encodeURIComponent(territory.id)}/road-lookup`');
	const cooldown = source.indexOf('nextRoadLookupAt = Date.now() + territoryMapRoadLookupCooldownMs;');
	assert.ok(request >= 0);
	assert.ok(cooldown > request, 'A slow lookup must not consume the cooldown before it completes');
	assert.match(
		source,
		/finally \{\s*nextRoadLookupAt = Date\.now\(\) \+ territoryMapRoadLookupCooldownMs;/,
		'The cooldown must cover successes, server failures, and client aborts'
	);
	assert.doesNotMatch(source, /nextRoadLookupAt = startedAt \+ territoryMapRoadLookupCooldownMs;/);
	const clientTimeout = Number(/territoryMapRoadLookupClientTimeoutMs = (\d+);/.exec(source)?.[1]);
	const phpSeconds = (name) => Number(new RegExp(`private const ${name}\\s*=\\s*(\\d+);`).exec(roadLookupSource)?.[1]);
	const twoAttemptMaximum = (
		phpSeconds('EXPANDED_HTTP_TIMEOUT_SECONDS') +
		phpSeconds('FALLBACK_HTTP_TIMEOUT_SECONDS') +
		(2 * phpSeconds('REQUEST_LOCK_TIMEOUT_SECONDS')) +
		3
	) * 1000;
	const legacyAttemptMaximum = (
		phpSeconds('LEGACY_HTTP_TIMEOUT_SECONDS') +
		phpSeconds('REQUEST_LOCK_TIMEOUT_SECONDS') +
		3
	) * 1000;
	const serverMaximum = Math.max(twoAttemptMaximum, legacyAttemptMaximum);
	assert.equal(clientTimeout, 35000);
	assert.ok(
		serverMaximum < clientTimeout,
		'The client deadline must cover every HTTP attempt, durable-lock wait, and three seconds of response overhead'
	);
	assert.match(source, /window\.setTimeout\(\(\) => controller\.abort\(\), territoryMapRoadLookupClientTimeoutMs\)/);
});

test('road coverage notices distinguish provider fallback from large-boundary named-only searches', () => {
	assert.equal(hooks.territoryMapRoadCoverageNotice('named_and_unnamed', true), '');
	assert.equal(
		hooks.territoryMapRoadCoverageNotice('named_only_provider_fallback', false),
		' The unnamed-road search was temporarily unavailable, so named roads were returned. Try Find roads again later or use Trace roads for anything missing.'
	);
	assert.equal(
		hooks.territoryMapRoadCoverageNotice('named_only_large_boundary', false),
		' This search returned named roads only. Split larger boundary sections into smaller sections to include unnamed mapped streets.'
	);
	assert.equal(
		hooks.territoryMapRoadCoverageNotice('unknown-mode', false),
		' This search returned named roads only. Split larger boundary sections into smaller sections to include unnamed mapped streets.'
	);
	assert.match(
		source,
		/territoryMapRoadCoverageNotice\(data\?\.coverageMode, unnamedRoadsIncluded\)/
	);
});

test('road paint uses a solid, translucent multiply-blended stroke', () => {
	const paint = hooks.territoryMapRoadPaintStyle({ color: '#2e7d32', opacity: 0.4 });
	assert.equal(paint.stroke, '#2e7d32');
	assert.equal(paint.opacity, 0.4);
	assert.equal(paint.width, 16);
	assert.equal(paint.composite, 'multiply');
	assert.equal(Object.hasOwn(paint, 'dash'), false);
});

test('overlapping highlighted polylines are composited as one canvas stroke', () => {
	let strokes = 0;
	let moves = 0;
	let segments = 0;
	let dashChanges = 0;
	const context = {
		save() {},
		beginPath() {},
		moveTo() { moves += 1; },
		lineTo() { segments += 1; },
		closePath() {},
		fill() {},
		setLineDash() { dashChanges += 1; },
		stroke() { strokes += 1; },
		restore() {}
	};
	hooks.territoryMapDrawLines(
		context,
		[
			[{ x: 1, y: 1 }, { x: 5, y: 5 }],
			[{ x: 5, y: 5 }, { x: 9, y: 1 }]
		],
		{},
		hooks.territoryMapRoadPaintStyle()
	);

	assert.equal(moves, 2);
	assert.equal(segments, 2);
	assert.equal(strokes, 1, 'All road subpaths must share one alpha-composited stroke');
	assert.equal(dashChanges, 0, 'Selected roads must remain solid');
	assert.equal(context.lineCap, 'round');
	assert.equal(context.lineJoin, 'round');
	assert.equal(context.globalCompositeOperation, 'multiply');
	assert.equal(context.globalAlpha, 0.35);
});

test('compound canvas clipping gives opposite-winding boundary sections union semantics', () => {
	const first = [
		{ x: 0, y: 0 },
		{ x: 10, y: 0 },
		{ x: 10, y: 10 },
		{ x: 0, y: 10 }
	];
	const second = [
		{ x: 5, y: 5 },
		{ x: 5, y: 15 },
		{ x: 15, y: 15 },
		{ x: 15, y: 5 }
	];
	const paths = [];
	let currentPath = null;
	let clips = 0;
	const context = {
		beginPath() {},
		moveTo(x, y) {
			currentPath = [{ x, y }];
			paths.push(currentPath);
		},
		lineTo(x, y) { currentPath.push({ x, y }); },
		closePath() {},
		clip() { clips += 1; }
	};

	assert.equal(hooks.territoryMapClipToBoundarySections(context, [first, second], {}), true);
	assert.equal(clips, 1, 'Every section must be applied by one compound nonzero clip');
	assert.equal(paths.length, 2);
	const winding = (points) => points.reduce((area, point, index) => {
		const next = points[(index + 1) % points.length];
		return area + (point.x * next.y) - (next.x * point.y);
	}, 0);
	assert.ok(winding(paths[0]) > 0);
	assert.ok(winding(paths[1]) > 0, 'Opposite input winding is reversed so overlap cannot cancel into a hole');
	assert.match(
		source,
		/territoryMapClipToBoundarySections\(context, renderBoundarySections, renderState\.view\);[\s\S]*?territoryMapDrawLines\(context, roadLines/,
		'Editor paint and saved JPEG capture must clip road highlights through the normalized compound path'
	);
});

test('boundary normalization removes adjacent/closing duplicates and rejects repeated vertices', () => {
	const normalized = hooks.territoryMapBoundary(
		[square[0], square[0], square[1], square[2], square[3], square[0]],
		'Test boundary'
	);
	assert.equal(normalized.points.length, 4);
	assert.equal(normalized.removedAdjacent, 1);
	assert.equal(normalized.removedClosingPoint, true);

	assert.throws(
		() => hooks.territoryMapBoundary([square[0], square[1], square[2], square[1], square[3]], 'Test boundary'),
		/repeats point 2 at point 4/
	);
});

test('boundary sections accept a legacy ring and enforce section and aggregate point limits', () => {
	const legacy = hooks.territoryMapBoundarySections([...square, square[0]], 'Legacy boundary');
	assert.equal(legacy.sections.length, 1);
	assert.equal(legacy.sections[0].length, 4);
	assert.equal(legacy.normalizedPointCount, 1);

	const twenty = Array.from({ length: 20 }, (_, index) =>
		circle(3, -40 + (index * 0.05), 30)
	);
	assert.equal(hooks.territoryMapBoundarySections(twenty).sections.length, 20);
	assert.throws(
		() => hooks.territoryMapBoundarySections([...twenty, circle(3, -38.9, 30)]),
		/more than 20 sections/
	);

	const exact = [circle(500, -30, 30), circle(500, -29.9, 30)];
	assert.equal(hooks.territoryMapBoundarySections(exact).sections.flat().length, 1000);
	assert.throws(
		() => hooks.territoryMapBoundarySections([circle(500, -30, 30), circle(501, -29.9, 30)]),
		/more than 1,000 points across all sections/
	);
});

test('road lookup sends one box per section while union clipping leaves the gap empty', () => {
	const sections = [square, eastSquare];
	const lookup = hooks.territoryMapBuildRoadLookup(sections);
	assert.equal(
		JSON.stringify(lookup.bounds),
		'[{"south":-29.86,"west":10.8,"north":-29.84,"east":10.82},{"south":-29.86,"west":10.84,"north":-29.84,"east":10.86}]'
	);
	assert.equal(lookup.boundarySections.length, 2);
	assert.equal(Object.hasOwn(lookup, 'query'), false);

	const clipped = hooks.territoryMapClipPolylineToSections([
		{ lat: -29.85, lng: 10.79 },
		{ lat: -29.85, lng: 10.87 }
	], lookup.boundarySections);
	assert.equal(clipped.length, 2);
	assert.equal(clipped[0][0].lng.toFixed(6), '10.800000');
	assert.equal(clipped[0][1].lng.toFixed(6), '10.820000');
	assert.equal(clipped[1][0].lng.toFixed(6), '10.840000');
	assert.equal(clipped[1][1].lng.toFixed(6), '10.860000');
	assert.equal(hooks.territoryMapBoundarySectionIndex({ lat: -29.85, lng: 10.81 }, sections), 0);
	assert.equal(hooks.territoryMapBoundarySectionIndex({ lat: -29.85, lng: 10.85 }, sections), 1);
	assert.equal(hooks.territoryMapBoundarySectionIndex({ lat: -29.85, lng: 10.83 }, sections), -1);
});

test('road blocks retain the correct legacy parent across disjoint boundary sections', () => {
	const west = { lat: -29.85, lng: 10.801 };
	const westJunction = { lat: -29.85, lng: 10.81 };
	const gap = { lat: -29.85, lng: 10.83 };
	const eastJunction = { lat: -29.85, lng: 10.85 };
	const east = { lat: -29.85, lng: 10.859 };
	const result = hooks.territoryMapRoadBlockCandidates([
		{
			osmWayId: '91', name: 'Multipart Road', nodeIds: ['1', '2', '3', '4', '5'],
			points: [west, westJunction, gap, eastJunction, east]
		},
		{
			osmWayId: '92', name: 'West Side Road', nodeIds: ['6', '2'],
			points: [{ lat: -29.845, lng: 10.81 }, westJunction]
		},
		{
			osmWayId: '93', name: 'East Side Road', nodeIds: ['7', '4'],
			points: [{ lat: -29.845, lng: 10.85 }, eastJunction]
		}
	], [square, eastSquare]);

	const legacy = result.legacyCandidates.filter((road) => road.name === 'Multipart Road');
	const blocks = result.candidates.filter((road) => road.name === 'Multipart Road');
	assert.equal(legacy.length, 2);
	assert.equal(blocks.length, 4);
	const westParent = hooks.territoryMapHighlightGeometryIdentity(
		legacy.find((road) => Math.max(...road.points.map((point) => point.lng)) <= 10.82 + 1e-9)
	);
	const eastParent = hooks.territoryMapHighlightGeometryIdentity(
		legacy.find((road) => Math.min(...road.points.map((point) => point.lng)) >= 10.84 - 1e-9)
	);
	assert.ok(westParent);
	assert.ok(eastParent);
	for (const block of blocks) {
		const identity = hooks.territoryMapHighlightIdentity(block);
		const minimum = Math.min(...block.points.map((point) => point.lng));
		const maximum = Math.max(...block.points.map((point) => point.lng));
		assert.equal(
			result.candidateParents.get(identity),
			maximum <= 10.82 + 1e-9 ? westParent : eastParent
		);
		assert.ok(maximum <= 10.82 + 1e-9 || minimum >= 10.84 - 1e-9, 'No block spans the gap');
	}
});

test('road lookup creates independent blocks only at real topology junctions', () => {
	const west = { lat: -29.85, lng: 10.801 };
	const junction = { lat: -29.85, lng: 10.81 };
	const east = { lat: -29.85, lng: 10.819 };
	const north = { lat: -29.845, lng: 10.81 };
	const result = hooks.territoryMapRoadBlockCandidates([
		{ osmWayId: '101', name: 'Brackett Road', nodeIds: ['1', '2', '3'], points: [west, junction, east] },
		{ osmWayId: '102', name: 'Nelson Road', nodeIds: ['4', '2'], points: [north, junction] }
	], [square]);

	assert.equal(result.legacyCandidates.length, 2);
	assert.equal(result.candidates.length, 3);
	const brackett = result.candidates.filter((road) => road.name === 'Brackett Road');
	assert.equal(brackett.length, 2);
	assert.equal(JSON.stringify(brackett[0].points), JSON.stringify([west, junction]));
	assert.equal(JSON.stringify(brackett[1].points), JSON.stringify([junction, east]));
	assert.equal(
		JSON.stringify(result.candidates.find((road) => road.name === 'Nelson Road').points),
		JSON.stringify([north, junction])
	);

	const labels = hooks.territoryMapRoadBlockLabels(result.candidates);
	assert.equal(labels.get(hooks.territoryMapHighlightIdentity(brackett[0])), 'Brackett Road · block 1 of 2');
	assert.equal(labels.get(hooks.territoryMapHighlightIdentity(brackett[1])), 'Brackett Road · block 2 of 2');
	assert.equal(
		labels.get(hooks.territoryMapHighlightIdentity(result.candidates.find((road) => road.name === 'Nelson Road'))),
		'Nelson Road'
	);
	const reversedLabels = hooks.territoryMapRoadBlockLabels([...result.candidates].reverse());
	assert.equal(reversedLabels.get(hooks.territoryMapHighlightIdentity(brackett[0])), 'Brackett Road · block 1 of 2');
	assert.equal(reversedLabels.get(hooks.territoryMapHighlightIdentity(brackett[1])), 'Brackett Road · block 2 of 2');
});

test('curve vertices, duplicate edges, and non-node crossings do not create false road blocks', () => {
	const west = { lat: -29.85, lng: 10.801 };
	const centre = { lat: -29.85, lng: 10.81 };
	const east = { lat: -29.85, lng: 10.819 };
	const north = { lat: -29.845, lng: 10.81 };
	const south = { lat: -29.855, lng: 10.81 };
	const curveOnly = hooks.territoryMapRoadBlockCandidates([
		{ osmWayId: '201', name: 'Curve Road', nodeIds: ['11', '12', '13'], points: [west, centre, east] }
	], [square]);
	assert.equal(curveOnly.candidates.length, 1);

	const bridgeCrossing = hooks.territoryMapRoadBlockCandidates([
		{ osmWayId: '202', name: 'Lower Road', nodeIds: ['21', '22', '23'], points: [west, centre, east] },
		{ osmWayId: '203', name: 'Upper Road', nodeIds: ['31', '32', '33'], points: [north, centre, south] }
	], [square]);
	assert.equal(bridgeCrossing.candidates.length, 2, 'Coincident coordinates with different OSM nodes do not imply a junction');

	const junctionWithCoincidentBridge = hooks.territoryMapRoadBlockCandidates([
		{ osmWayId: '207', name: 'Main Road', nodeIds: ['51', '52', '53'], points: [west, centre, east] },
		{ osmWayId: '208', name: 'Side Road', nodeIds: ['54', '52'], points: [north, centre] },
		{ osmWayId: '209', name: 'Bridge Road', nodeIds: ['61', '62', '63'], points: [north, centre, south] }
	], [square]);
	assert.equal(
		junctionWithCoincidentBridge.candidates.filter((road) => road.name === 'Main Road').length,
		2,
		'The real shared OSM junction splits its own way'
	);
	assert.equal(
		junctionWithCoincidentBridge.candidates.filter((road) => road.name === 'Bridge Road').length,
		1,
		'A coincident bridge with a different node ID remains one block'
	);

	const duplicateEdges = hooks.territoryMapRoadBlockCandidates([
		{ osmWayId: '204', name: 'Original Road', nodeIds: ['41', '42', '43'], points: [west, centre, east] },
		{ osmWayId: '205', name: 'Duplicate Road', nodeIds: ['43', '42', '41'], points: [east, centre, west] }
	], [square]);
	assert.equal(duplicateEdges.candidates.length, 2, 'Reversed duplicate edges do not inflate node degree');

	const legacyResponse = hooks.territoryMapRoadBlockCandidates([
		{ osmWayId: '206', name: 'Legacy Road', points: [west, centre, east] }
	], [square]);
	assert.equal(legacyResponse.candidates.length, 1, 'An older server without node IDs retains whole-road behavior');
});

test('road topology rejects one provider node at inconsistent coordinates', () => {
	assert.throws(
		() => hooks.territoryMapRoadJunctionPoints([
			{ nodeIds: ['1', '2'], points: [{ lat: -29.85, lng: 10.80 }, { lat: -29.85, lng: 10.81 }] },
			{ nodeIds: ['2', '3'], points: [{ lat: -29.84, lng: 10.81 }, { lat: -29.84, lng: 10.82 }] }
		]),
		/inconsistent junction geometry/
	);
});

test('explicit whole-road replacement preserves unrelated highlights and never transfers progress state', () => {
	const west = { lat: -29.85, lng: 10.801 };
	const junction = { lat: -29.85, lng: 10.81 };
	const east = { lat: -29.85, lng: 10.819 };
	const result = hooks.territoryMapRoadBlockCandidates([
		{ osmWayId: '301', name: 'Brackett Road', nodeIds: ['1', '2', '3'], points: [west, junction, east] },
		{ osmWayId: '302', name: 'Cross Road', nodeIds: ['4', '2'], points: [{ lat: -29.845, lng: 10.81 }, junction] }
	], [square]);
	const wholeRoad = { ...result.legacyCandidates.find((road) => road.name === 'Brackett Road'), points: [east, junction, west] };
	const manual = {
		osmWayId: '999', name: 'Manual trace',
		points: [{ lat: -29.858, lng: 10.802 }, { lat: -29.857, lng: 10.803 }]
	};
	const replacements = hooks.territoryMapBlockReplacements(
		result.legacyCandidates, result.candidates, result.candidateParents, [wholeRoad, manual]
	);
	assert.equal(replacements.length, 1);
	assert.equal(replacements[0].blocks.length, 2);
	const replaced = hooks.territoryMapApplyBlockReplacements(replacements, [wholeRoad, manual], square.length);
	assert.equal(replaced.length, 3);
	assert.equal(replaced.some((road) => hooks.territoryMapHighlightGeometryIdentity(road) === hooks.territoryMapHighlightGeometryIdentity(wholeRoad)), false);
	assert.equal(replaced.some((road) => hooks.territoryMapHighlightGeometryIdentity(road) === hooks.territoryMapHighlightGeometryIdentity(manual)), true);
	assert.equal(replaced.filter((road) => road.name === 'Brackett Road').length, 2);

	const sameBoundsDifferentCurve = {
		...wholeRoad,
		points: [east, { lat: -29.849, lng: 10.81 }, west]
	};
	assert.notEqual(
		hooks.territoryMapHighlightGeometryIdentity(sameBoundsDifferentCurve),
		hooks.territoryMapHighlightGeometryIdentity(wholeRoad),
		'Replacement matching includes every geometry point, not only endpoints and bounds'
	);
	assert.deepEqual(
		hooks.territoryMapStaleRoadHighlights(result.candidates, result.legacyCandidates, [sameBoundsDifferentCurve]),
		[sameBoundsDifferentCurve],
		'Changed saved geometry on the same OSM way must be resolved before blocks can be selected'
	);
	const replacedProviderWay = { ...wholeRoad, osmWayId: '9999' };
	assert.deepEqual(
		hooks.territoryMapStaleRoadHighlights(result.candidates, result.legacyCandidates, [replacedProviderWay]),
		[replacedProviderWay],
		'An old provider way must be reviewed even when OpenStreetMap replaced its way ID'
	);
	const legacyWholeRoad = { ...wholeRoad, osmWayId: null };
	assert.deepEqual(
		hooks.territoryMapStaleRoadHighlights(result.candidates, result.legacyCandidates, [legacyWholeRoad]),
		[legacyWholeRoad],
		'A legacy whole-road trace must be reviewed before its new blocks can be selected'
	);
	const unavailableProviderRoad = {
		osmWayId: '8080', name: 'Unnamed residential road',
		points: [{ lat: -29.858, lng: 10.817 }, { lat: -29.857, lng: 10.818 }]
	};
	assert.deepEqual(
		hooks.territoryMapStaleRoadHighlights(result.candidates, result.legacyCandidates, [unavailableProviderRoad]),
		[],
		'A partial provider response must not classify an unrelated saved road as changed geometry'
	);
	const firstJunction = result.candidates[0].points[0];
	const secondJunction = result.candidates.find((road) => road.osmWayId === '302').points[0];
	const connector = { osmWayId: null, name: 'Connector', points: [firstJunction, secondJunction] };
	assert.deepEqual(
		hooks.territoryMapStaleRoadHighlights(result.candidates, result.legacyCandidates, [connector]),
		[],
		'A trace sharing one endpoint with each of two different roads is not a stale version of either road'
	);
	assert.deepEqual(
		hooks.territoryMapStaleRoadHighlights(
			result.candidates,
			result.legacyCandidates,
			[wholeRoad, result.candidates.find((road) => road.name === 'Brackett Road')]
		),
		[],
		'Exact whole-road replacements and already-current blocks are not treated as stale geometry'
	);
});

test('road-block discovery deduplicates before enforcing its post-split card limit', () => {
	const duplicate = {
		osmWayId: '401', name: 'Repeated Road', nodeIds: ['1', '2'],
		points: [{ lat: -29.85, lng: 10.801 }, { lat: -29.85, lng: 10.819 }]
	};
	const deduplicated = hooks.territoryMapRoadBlockCandidates(
		Array.from({ length: 501 }, () => duplicate),
		[square]
	);
	assert.equal(deduplicated.candidates.length, 1);

	const mainPoints = [];
	const mainNodeIds = [];
	const elements = [];
	for (let index = 0; index < 253; index += 1) {
		const lng = 10.8005 + (index * 0.000075);
		mainPoints.push({ lat: -29.85, lng });
		mainNodeIds.push(String(1000 + index));
		if (index === 0 || index === 252) continue;
		elements.push({
			osmWayId: String(2000 + index), name: `Side Road ${index}`,
			nodeIds: [String(5000 + index), String(1000 + index)],
			points: [{ lat: -29.849, lng }, { lat: -29.85, lng }]
		});
	}
	elements.unshift({ osmWayId: '402', name: 'Long Road', nodeIds: mainNodeIds, points: mainPoints });
	assert.throws(
		() => hooks.territoryMapRoadBlockCandidates(elements, [square]),
		/more than 500 trackable blocks/
	);
});

test('saved boundary overlays exclude the active territory and retain every read-only section', () => {
	const sourcePoint = { ...square[0] };
	const references = hooks.territoryMapSavedBoundaryReferences({
		items: [
			{ territoryId: 'territory-1', number: 1, boundarySections: [square] },
			{
				territoryId: 'territory-2', number: 2, locality: 'East', boundarySections: [square, eastSquare],
				roadLabels: [{ name: 'Brackett Road', point: { lat: -29.785, lng: 10.825 } }]
			},
			{ territoryId: 'territory-3', number: 3, boundary: [sourcePoint, square[1], square[2], square[3]] },
			{ territoryId: 'territory-empty', number: 4, boundarySections: [] }
		]
	}, 'territory-1');

	assert.equal(references.length, 2);
	assert.equal(references[0].territoryId, 'territory-2');
	assert.equal(references[0].boundarySections.length, 2);
	assert.equal(Object.hasOwn(references[0], 'roadLabels'), false, 'Legacy custom road-label fields are ignored');
	assert.equal(references[1].territoryId, 'territory-3');
	assert.equal(references[1].boundarySections.length, 1, 'Legacy singular overlays remain readable');
	assert.notEqual(references[1].boundarySections[0][0], sourcePoint, 'Reference coordinates are cloned into read-only editor state');
});

test('coverage card-label planner keeps badges apart and handles off-screen sections', () => {
	const card = (territoryId, number, left, top, right, bottom) => ({
		territoryId,
		number,
		locality: `Card ${number}`,
		boundarySections: [[
			{ lat: top, lng: left }, { lat: top, lng: right },
			{ lat: bottom, lng: right }, { lat: bottom, lng: left }
		]]
	});
	const cards = [
		card('card-1', 1, 10, 10, 100, 80),
		card('card-2', 2, 50, 50, 140, 120)
	];
	const measure = (text, fontSize) => [...String(text)].length * fontSize * 0.52;
	const cardLabels = hooks.territoryMapBoundaryExplorerCardLabelPlacements(
		cards, {}, 220, 190, 1, true, measure
	);
	const named = cardLabels.filter((placement) => placement.showName);
	assert.equal(named.length, 2, 'Every card retains one named badge');
	assert.equal(
		hooks.territoryMapRectanglesOverlap(named[0].rectangle, named[1].rectangle, 5),
		false,
		'Adjacent cards choose alternate interior scanlines instead of overlapping badges'
	);
	const withOffscreenCard = hooks.territoryMapBoundaryExplorerCardLabelPlacements(
		[...cards, card('offscreen', 3, 300, 300, 380, 380)], {}, 220, 190, 1, true, measure
	);
	assert.equal(
		withOffscreenCard.some((placement) => placement.card.territoryId === 'offscreen'),
		false,
		'Panning must not clamp labels for fully off-screen cards onto a canvas edge'
	);
	const multipart = {
		...card('multipart', 4, 30, 30, 100, 100),
		boundarySections: [
			card('hidden', 4, 300, 300, 380, 380).boundarySections[0],
			card('visible', 4, 30, 30, 100, 100).boundarySections[0]
		]
	};
	const multipartLabels = hooks.territoryMapBoundaryExplorerCardLabelPlacements(
		[multipart], {}, 220, 190, 1, true, measure
	);
	assert.equal(multipartLabels.length, 1);
	assert.equal(multipartLabels[0].showName, true, 'The visible multipart section retains the card name when a wider section is off screen');
});

test('coverage export reservations move card badges clear of the legend and attribution', () => {
	const scale = Math.sqrt((2400 * 2400) / (1600 * 800));
	const measure = (text, fontSize) => [...String(text)].length * fontSize * 0.52;
	const annotationLayout = hooks.territoryMapBoundaryExplorerExportAnnotationLayout(
		0,
		true,
		true,
		2400,
		scale,
		measure
	);
	const attributionLayout = hooks.territoryMapAttributionLayout(
		2400,
		2400,
		scale,
		'Map data © OpenStreetMap contributors',
		true,
		measure
	);
	const reserved = [...annotationLayout.rectangles, attributionLayout.rectangle];
	const card = {
		territoryId: 'top-right',
		number: 19,
		locality: 'Mapleby Heights',
		boundarySections: [[
			{ x: 1700, y: 20 }, { x: 2380, y: 20 },
			{ x: 2380, y: 400 }, { x: 1700, y: 400 }
		]]
	};
	const unreserved = hooks.territoryMapBoundaryExplorerCardLabelPlacements(
		[card], {}, 2400, 2400, scale, true, measure
	);
	const placements = hooks.territoryMapBoundaryExplorerCardLabelPlacements(
		[card], {}, 2400, 2400, scale, true, measure, reserved
	);

	assert.equal(unreserved.length, 1);
	assert.equal(
		hooks.territoryMapRectanglesOverlap(unreserved[0].rectangle, annotationLayout.legend, 5 * scale),
		true,
		'The fixture must reproduce a badge under the unreserved top-right legend'
	);
	assert.equal(placements.length, 1, 'The card number and locality remain present');
	for (const rectangle of reserved) {
		assert.equal(
			hooks.territoryMapRectanglesOverlap(placements[0].rectangle, rectangle, 5 * scale),
			false,
			'The planned badge must avoid every static annotation rectangle'
		);
	}
});

test('coverage label planning suppresses a badge when every position is reserved for attribution', () => {
	const measure = (text, fontSize) => [...String(text)].length * fontSize * 0.52;
	const card = {
		territoryId: 'bottom-right',
		number: 20,
		locality: 'Northbridge',
		boundarySections: [[
			{ x: 1180, y: 760 }, { x: 1540, y: 760 },
			{ x: 1540, y: 795 }, { x: 1180, y: 795 }
		]]
	};
	const attribution = { x: 1000, y: 740, width: 600, height: 60 };
	const unreserved = hooks.territoryMapBoundaryExplorerCardLabelPlacements(
		[card], {}, 1600, 800, 1, true, measure
	);
	const reserved = hooks.territoryMapBoundaryExplorerCardLabelPlacements(
		[card], {}, 1600, 800, 1, true, measure, [attribution]
	);

	assert.equal(unreserved.length, 1, 'The cropped card would otherwise receive a badge');
	assert.equal(
		hooks.territoryMapRectanglesOverlap(unreserved[0].rectangle, attribution, 5),
		true,
		'The fixture must reproduce the hard-reservation collision'
	);
	assert.equal(reserved.length, 0, 'No badge may fall back across a hard attribution reservation');
});

test('coverage label candidates stay bounded and deterministic for a deeply indented polygon', () => {
	const toothCount = 249;
	const comb = [
		{ x: 0, y: 0 },
		{ x: toothCount * 4, y: 0 },
		{ x: toothCount * 4, y: 100 }
	];
	for (let tooth = toothCount - 1; tooth >= 0; tooth -= 1) {
		comb.push(
			{ x: (tooth * 4) + 3, y: 100 },
			{ x: (tooth * 4) + 3, y: 20 },
			{ x: (tooth * 4) + 2, y: 20 },
			{ x: (tooth * 4) + 2, y: 100 }
		);
	}
	comb.push({ x: 0, y: 100 });

	const first = hooks.territoryMapBoundaryExplorerLabelCandidates(comb);
	const second = hooks.territoryMapBoundaryExplorerLabelCandidates(comb);
	assert.equal(comb.length, 1000, 'The regression exercises the per-card boundary-point limit');
	assert.equal(first.length, 96, 'Only the strongest bounded candidate set is retained');
	assert.deepEqual(
		JSON.parse(JSON.stringify(first)),
		JSON.parse(JSON.stringify(second)),
		'Candidate trimming must remain deterministic'
	);
});

test('coverage explorer keeps active cards, multipart sections, stable colours, and missing-card warnings together', () => {
	const territories = [
		{ id: 'territory-3', number: 3, locality: 'West', status: 'active', isException: false },
		{ id: 'territory-1', number: 1, locality: 'East', status: 'active', isException: false },
		{ id: 'territory-2', number: 2, locality: 'Central', status: 'active', isException: false },
		{ id: 'retired', number: 4, locality: 'Old', status: 'retired', isException: false },
		{ id: 'exception', number: 5, locality: 'Special', status: 'active', isException: true }
	];
	const response = { items: [
		{ territoryId: 'territory-3', number: 999, locality: 'Stale', boundarySections: [square, eastSquare] },
		{ territoryId: 'territory-1', number: 999, locality: 'Stale', boundarySections: [square] },
		{ territoryId: 'retired', number: 4, locality: 'Old', boundarySections: [square] },
		{ territoryId: 'exception', number: 5, locality: 'Special', boundarySections: [square] }
	] };
	const model = hooks.territoryMapBoundaryExplorerData(response, territories);

	assert.deepEqual(Array.from(model.cards, (card) => card.territoryId), ['territory-1', 'territory-3']);
	assert.equal(model.cards[0].number, 1, 'Live territory labels replace stale card projection labels');
	assert.equal(model.cards[1].boundarySections.length, 2, 'Every section stays under one card toggle');
	assert.deepEqual(Array.from(model.missing, (card) => card.territoryId), ['territory-2']);
	assert.equal(
		model.cards[0].color,
		hooks.territoryMapBoundaryExplorerColor('territory-1'),
		'The same territory ID receives the same colour independent of response order'
	);
	assert.equal(hooks.territoryMapSavedBoundaryReferences(response).length, 4, 'A blank current-card ID includes every saved reference');
});

test('coverage explorer fits outlying cards together with the congregation boundary', () => {
	const outlier = eastSquare.map((point) => ({ lat: point.lat + 0.2, lng: point.lng + 0.2 }));
	const points = hooks.territoryMapBoundaryExplorerFitPoints([
		{ boundarySections: [square] },
		{ boundarySections: [outlier] }
	], square);
	assert.equal(points.length, square.length * 3);
	const fitted = projectionHooks.territoryMapFitView(points, null, points.length);
	for (const point of [...square, ...outlier]) {
		const screen = projectionHooks.territoryMapScreenPoint(point, fitted);
		assert.ok(screen.x >= 0 && screen.x <= 1600, `Expected ${screen.x} inside the fitted width`);
		assert.ok(screen.y >= 0 && screen.y <= 800, `Expected ${screen.y} inside the fitted height`);
	}
	const responsiveFit = projectionHooks.territoryMapFitView(points, null, points.length, 1200, 650);
	for (const point of [...square, ...outlier]) {
		const screen = projectionHooks.territoryMapScreenPoint(point, responsiveFit, 1200, 650);
		assert.ok(screen.x >= 0 && screen.x <= 1200, `Expected ${screen.x} inside the responsive fitted width`);
		assert.ok(screen.y >= 0 && screen.y <= 650, `Expected ${screen.y} inside the responsive fitted height`);
	}
	const legacyBaselines = {
		wide: { zoom: 12.5, minX: 1064.5045776409097, maxX: 2135.4954223592067, minY: 278.1011401147116, maxY: 1321.8988598852884 },
		landscape: { zoom: 12.75, minX: 763.1850336791249, maxX: 2036.814966320875, minY: 379.35416251257993, maxY: 1620.64583748742 },
		portrait: { zoom: 13, minX: 242.6951111110393, maxX: 1757.3048888889607, minY: 661.9235541631933, maxY: 2138.0764458368067 }
	};
	const legacyExportZooms = [];
	for (const [label, width, height] of [
		['wide', 3200, 1600],
		['landscape', 2800, 2000],
		['square', 2400, 2400],
		['portrait', 2000, 2800]
	]) {
		const exportFit = label === 'square'
			? projectionHooks.territoryMapFitView(points, null, points.length, width, height, 0, 0.88, 0.81, 0.05)
			: projectionHooks.territoryMapFitView(points, null, points.length, width, height, 0.25);
		const screens = [];
		for (const point of [...square, ...outlier]) {
			const screen = projectionHooks.territoryMapScreenPoint(point, exportFit, width, height);
			screens.push(screen);
			assert.ok(screen.x >= 0 && screen.x <= width, `Expected ${label} export x ${screen.x} inside ${width}`);
			assert.ok(screen.y >= 0 && screen.y <= height, `Expected ${label} export y ${screen.y} inside ${height}`);
		}
		const usedWidth = Math.max(...screens.map((point) => point.x)) - Math.min(...screens.map((point) => point.x));
		const usedHeight = Math.max(...screens.map((point) => point.y)) - Math.min(...screens.map((point) => point.y));
		if (label === 'square') {
			const minX = Math.min(...screens.map((point) => point.x));
			const maxX = Math.max(...screens.map((point) => point.x));
			const minY = Math.min(...screens.map((point) => point.y));
			const maxY = Math.max(...screens.map((point) => point.y));
			assert.ok(minX >= width * 0.06 - 1e-6, `Expected square left gutter, received ${minX}`);
			assert.ok(maxX <= width * 0.94 + 1e-6, `Expected square right gutter, received ${maxX}`);
			assert.ok(minY >= height * 0.145 - 1e-6, `Expected square top gutter, received ${minY}`);
			assert.ok(maxY <= height * 0.955 + 1e-6, `Expected square bottom gutter, received ${maxY}`);
			assert.ok(
				Math.max(usedWidth / width, usedHeight / height) >= 0.81 - 1e-6,
				'Expected the square fit to use at least 81% of its limiting axis'
			);
			assert.ok(
				Math.abs(exportFit.zoom * 4 - Math.round(exportFit.zoom * 4)) > 1e-6,
				'Expected the square export to retain an exact non-quarter zoom'
			);
			const staticScale = Math.sqrt((width * height) / (1600 * 800));
			const maximumNamedLabelHalfHeight = (22 + 0.75) * staticScale;
			const maximumLegendBottom = (136 + 0.5) * staticScale;
			const attributionTop = height - 44;
			assert.ok(
				minY - maximumNamedLabelHalfHeight > maximumLegendBottom,
				'Expected a top-edge three-line card label to clear the four-row legend and its border'
			);
			assert.ok(
				maxY + maximumNamedLabelHalfHeight < attributionTop,
				'Expected a bottom-edge three-line card label to clear the static attribution bar'
			);
			const tilePlan = projectionHooks.territoryMapTilePlan(exportFit, width, height, exportFit.zoom, true);
			assert.equal(tilePlan.zoom, exportFit.zoom, 'The export keeps its exact logical zoom while painting tiles');
			assert.ok(tilePlan.tiles.every((tile) => tile.z <= 19), 'Export source tiles stay at or below zoom 19');
		} else {
			const baseline = legacyBaselines[label];
			legacyExportZooms.push(exportFit.zoom);
			assert.ok(
				Math.max(usedWidth / width, usedHeight / height) >= 0.59,
				`Expected ${label} fit to use the available canvas instead of falling back a whole zoom level`
			);
			assert.equal(exportFit.zoom, baseline.zoom, `Expected ${label} to keep its legacy quarter-step zoom`);
			assert.ok(Math.abs(exportFit.center.lat - (-29.750060351150807)) < 1e-10, `Expected ${label} legacy latitude`);
			assert.ok(Math.abs(exportFit.center.lng - 10.92999999999995) < 1e-10, `Expected ${label} legacy longitude`);
			assert.ok(Math.abs(Math.min(...screens.map((point) => point.x)) - baseline.minX) < 1e-6, `Expected ${label} legacy left extent`);
			assert.ok(Math.abs(Math.max(...screens.map((point) => point.x)) - baseline.maxX) < 1e-6, `Expected ${label} legacy right extent`);
			assert.ok(Math.abs(Math.min(...screens.map((point) => point.y)) - baseline.minY) < 1e-6, `Expected ${label} legacy top extent`);
			assert.ok(Math.abs(Math.max(...screens.map((point) => point.y)) - baseline.maxY) < 1e-6, `Expected ${label} legacy bottom extent`);
		}
	}
	assert.deepEqual(legacyExportZooms, [12.5, 12.75, 13], 'Legacy exports retain useful quarter-level zooms');
});

test('fitted vertical offsets move the map down in screen space at any rotation', () => {
	const width = 2400;
	const height = 2400;
	const fallback = { rotation: 37 };
	const centered = projectionHooks.territoryMapFitView(square, fallback, square.length, width, height, 0, 0.88, 0.81, 0);
	const shifted = projectionHooks.territoryMapFitView(square, fallback, square.length, width, height, 0, 0.88, 0.81, 0.05);
	assert.equal(shifted.zoom, centered.zoom);
	for (const point of square) {
		const before = projectionHooks.territoryMapScreenPoint(point, centered, width, height);
		const after = projectionHooks.territoryMapScreenPoint(point, shifted, width, height);
		assert.ok(Math.abs(after.x - before.x) < 1e-6, 'The export offset must remain vertical after rotation');
		assert.ok(Math.abs((after.y - before.y) - (height * 0.05)) < 1e-6, 'The export offset must move geometry down by 5%');
	}
});

test('coverage labels choose an interior point for a concave territory', () => {
	const concave = [
		{ x: 0, y: 0 }, { x: 100, y: 0 }, { x: 100, y: 20 },
		{ x: 20, y: 20 }, { x: 20, y: 100 }, { x: 0, y: 100 }
	];
	const label = hooks.territoryMapBoundaryExplorerLabelPosition(concave);
	const pointInPolygon = (point, polygon) => {
		let inside = false;
		for (let current = 0, previous = polygon.length - 1; current < polygon.length; previous = current++) {
			const start = polygon[current];
			const end = polygon[previous];
			if ((start.y > point.y) !== (end.y > point.y) &&
				point.x < ((end.x - start.x) * (point.y - start.y) / ((end.y - start.y) || Number.EPSILON)) + start.x) {
				inside = !inside;
			}
		}
		return inside;
	};
	assert.equal(pointInPolygon(label, concave), true);
	assert.equal(pointInPolygon({ x: 50, y: 50 }, concave), false, 'The old bounding-box midpoint is outside the L shape');
});

test('coverage labels append a bounded locality while retaining the territory number', () => {
	assert.equal(hooks.territoryMapBoundaryExplorerLabel({ number: 5, locality: 'Ardley North' }), '5 · Ardley North');
	assert.equal(hooks.territoryMapBoundaryExplorerLabel({ number: 5, locality: '' }), '5');
	const label = hooks.territoryMapBoundaryExplorerLabel({ number: 12, locality: 'x'.repeat(80) });
	assert.equal([...label.split(' · ')[1]].length, 48);
	assert.match(label, /^12 · x+…$/);
	const family = '👨‍👩‍👧‍👦';
	const unicodeLabel = hooks.territoryMapBoundaryExplorerLabel({ number: 8, locality: family.repeat(60) });
	const unicodeLocality = unicodeLabel.split(' · ')[1];
	assert.equal(hooks.territoryMapGraphemes(unicodeLocality).length, 48);
	assert.equal(unicodeLocality.endsWith(`${family}…`), true, 'The label cap must preserve a complete grapheme before its ellipsis');
});

test('coverage labels retain a compact locality inside a narrow overview badge', () => {
	const measure = (text, fontSize) => [...String(text)].length * fontSize * 0.56;
	const layout = hooks.territoryMapBoundaryExplorerLabelLayout(
		{ number: 12, locality: 'Clearview Glen West' }, 58, true, measure
	);
	assert.equal(layout.width <= 58, true);
	assert.equal(layout.lines.length <= 3, true);
	assert.equal(layout.lines[0].text, '12');
	assert.equal(layout.lines.slice(1).map((line) => line.text).join(' '), 'Clearview Glen West');
	assert.notDeepEqual(layout.lines.map((line) => line.text), ['12']);
	const longName = hooks.territoryMapBoundaryExplorerLabelLayout(
		{ number: 8, locality: 'Pneumonoultramicroscopicsilicovolcanoconiosis' }, 58, true, measure
	);
	assert.equal(longName.lines[0].text, '8');
	assert.match(longName.lines[1].text, /^.+…$/, 'A long locality should be measured and ellipsized, not removed');

	const hidden = hooks.territoryMapBoundaryExplorerLabelLayout(
		{ number: 12, locality: 'Clearview Glen West' }, 58, false, measure
	);
	assert.deepEqual(Array.from(hidden.lines, (line) => line.text), ['12']);
	const repeated = hooks.territoryMapBoundaryExplorerLabelLayout(
		{ number: 12, locality: 'Clearview Glen West' }, 58, true, measure
	);
	assert.deepEqual(repeated, layout, 'Logical badge layout must remain stable when the HD canvas applies its scale later');
});

test('two-times coverage export keeps the current geographic viewport using z19 source tiles', () => {
	const normal = projectionHooks.territoryMapTilePlan({
		center: { lat: -29.78, lng: 10.84 }, zoom: 19, rotation: 0
	}, 1600, 800);
	const highDefinition = projectionHooks.territoryMapTilePlan({
		center: { lat: -29.78, lng: 10.84 }, zoom: 20, rotation: 0
	}, 3200, 1600, 20);
	assert.equal(highDefinition.zoom, 20);
	assert.equal(highDefinition.tileZoom, 19, 'The export must not request unsupported z20 provider tiles');
	assert.equal(highDefinition.scale, 2);
	assert.deepEqual(
		Array.from(highDefinition.tiles, (tile) => [tile.z, tile.x, tile.y]),
		Array.from(normal.tiles, (tile) => [tile.z, tile.x, tile.y]),
		'The HD export must cover the same source tiles as the live map'
	);
	for (let index = 0; index < normal.tiles.length; index += 1) {
		assert.ok(Math.abs(highDefinition.tiles[index].dx - (normal.tiles[index].dx * 2)) < 1e-8);
		assert.ok(Math.abs(highDefinition.tiles[index].dy - (normal.tiles[index].dy * 2)) < 1e-8);
		assert.equal(highDefinition.tiles[index].size, normal.tiles[index].size * 2);
	}
});

test('every coverage export shape expands one axis rather than cropping a responsive live viewport', () => {
	const liveWidth = 1200;
	const liveHeight = 650;
	const liveView = { center: { lat: -29.78, lng: 10.84 }, zoom: 19, rotation: 0 };
	const liveCorners = [
		projectionHooks.territoryMapLatLngAt(0, 0, liveView, liveWidth, liveHeight),
		projectionHooks.territoryMapLatLngAt(liveWidth, 0, liveView, liveWidth, liveHeight),
		projectionHooks.territoryMapLatLngAt(liveWidth, liveHeight, liveView, liveWidth, liveHeight),
		projectionHooks.territoryMapLatLngAt(0, liveHeight, liveView, liveWidth, liveHeight)
	];
	const livePlan = projectionHooks.territoryMapTilePlan(liveView, liveWidth, liveHeight);
	for (const [label, width, height] of [
		['wide', 3200, 1600],
		['landscape', 2800, 2000],
		['square', 2400, 2400],
		['portrait', 2000, 2800]
	]) {
		const exportScale = Math.min(width / liveWidth, height / liveHeight);
		const exportView = { ...liveView, zoom: liveView.zoom + Math.log2(exportScale) };
		for (const point of liveCorners) {
			const screen = projectionHooks.territoryMapScreenPoint(point, exportView, width, height);
			assert.ok(screen.x >= -1e-7 && screen.x <= width + 1e-7, `${label} export cropped x ${screen.x}`);
			assert.ok(screen.y >= -1e-7 && screen.y <= height + 1e-7, `${label} export cropped y ${screen.y}`);
		}
		const exportPlan = projectionHooks.territoryMapTilePlan(
			exportView, width, height, exportView.zoom, true
		);
		assert.ok(exportView.zoom > liveView.zoom, `The ${label} export must increase logical zoom with its larger raster`);
		assert.ok(Math.abs(exportPlan.zoom - exportView.zoom) < 1e-12, 'Export tile scaling must retain the exact non-quarter logical zoom');
		assert.equal(exportPlan.tileZoom, 19, 'Logical export scaling must never request source tiles above z19');
		assert.ok(Math.abs(exportPlan.scale - exportScale) < 1e-12);
		const offsetX = (width - (liveWidth * exportScale)) / 2;
		const offsetY = (height - (liveHeight * exportScale)) / 2;
		for (const liveTile of livePlan.tiles) {
			const exportTile = exportPlan.tiles.find((tile) => tile.rawX === liveTile.rawX && tile.y === liveTile.y);
			assert.ok(exportTile, `Expected ${label} source tile ${liveTile.rawX}/${liveTile.y} in the export plan`);
			assert.ok(Math.abs(exportTile.dx - ((liveTile.dx * exportScale) + offsetX)) < 1e-7);
			assert.ok(Math.abs(exportTile.dy - ((liveTile.dy * exportScale) + offsetY)) < 1e-7);
			assert.ok(Math.abs(exportTile.size - (liveTile.size * exportScale)) < 1e-7);
		}
	}
});

test('coverage gap mask fully clears covered pixels and keeps true gaps amber', () => {
	const polygonContains = (point, polygon) => {
		let inside = false;
		for (let current = 0, previous = polygon.length - 1; current < polygon.length; previous = current++) {
			const start = polygon[current];
			const end = polygon[previous];
			if ((start.y > point.y) !== (end.y > point.y) &&
				point.x < ((end.x - start.x) * (point.y - start.y) / ((end.y - start.y) || Number.EPSILON)) + start.x) {
				inside = !inside;
			}
		}
		return inside;
	};
	const sampledContext = (samples) => {
		let path = [];
		let fillStyle = '#000';
		let composite = 'source-over';
		const alpha = new Map(samples.map((sample) => [sample.name, 0]));
		const stack = [];
		const sourceAlpha = () => {
			if (fillStyle.startsWith('rgba')) return Number(fillStyle.match(/,\s*([\d.]+)\)$/)?.[1] || 1);
			return 1;
		};
		return {
			alpha,
			beginPath() { path = []; },
			moveTo(x, y) { path.push({ x, y }); },
			lineTo(x, y) { path.push({ x, y }); },
			closePath() {},
			clearRect() { for (const sample of samples) alpha.set(sample.name, 0); },
			save() { stack.push({ fillStyle, composite }); },
			restore() {
				const saved = stack.pop();
				if (!saved) return;
				fillStyle = saved.fillStyle;
				composite = saved.composite;
			},
			fill() {
				const source = sourceAlpha();
				for (const sample of samples) {
					if (!polygonContains(sample, path)) continue;
					const destination = alpha.get(sample.name);
					alpha.set(sample.name, composite === 'destination-out'
						? destination * (1 - source)
						: source + (destination * (1 - source)));
				}
			},
			get fillStyle() { return fillStyle; },
			set fillStyle(value) { fillStyle = value; },
			get globalCompositeOperation() { return composite; },
			set globalCompositeOperation(value) { composite = value; }
		};
	};
	const outer = [{ x: 0, y: 0 }, { x: 10, y: 0 }, { x: 10, y: 10 }, { x: 0, y: 10 }];
	const fullContext = sampledContext([{ name: 'center', x: 5, y: 5 }]);
	hooks.territoryMapPaintCoverageGapMask(
		fullContext, outer,
		[{ territoryId: 'full', boundarySections: [outer] }],
		new Set(['full']), {}, 10, 10
	);
	assert.equal(fullContext.alpha.get('center'), 0, 'A card equal to the congregation polygon must remove the amber center completely');

	const leftHalf = [{ x: 0, y: 0 }, { x: 5, y: 0 }, { x: 5, y: 10 }, { x: 0, y: 10 }];
	const gapContext = sampledContext([
		{ name: 'covered', x: 2, y: 5 },
		{ name: 'gap', x: 8, y: 5 }
	]);
	hooks.territoryMapPaintCoverageGapMask(
		gapContext, outer,
		[{ territoryId: 'left', boundarySections: [leftHalf] }],
		new Set(['left']), {}, 10, 10
	);
	assert.equal(gapContext.alpha.get('covered'), 0);
	assert.ok(Math.abs(gapContext.alpha.get('gap') - 0.34) < 1e-12, 'A genuine uncovered pixel must keep the amber alpha');
});

test('coverage gap parsing accepts a bounded legacy congregation boundary above the card limit', () => {
	const legacy = Array.from({ length: 1001 }, (_, index) => {
		const radians = index * Math.PI * 2 / 1001;
		return { lat: -29.8 + (Math.sin(radians) * 0.04), lng: 10.8 + (Math.cos(radians) * 0.04) };
	});
	assert.throws(() => hooks.territoryMapBoundaryBounds(legacy), /more than 1,000 points/);
	const normalized = hooks.territoryMapBoundaryBounds(legacy, 'Congregation boundary', 5000);
	assert.equal(normalized.points.length, 1001);
});

test('a zero-length boundary segment matches only its own coordinate', () => {
	const vertex = { lat: -29.85, lng: 10.81 };
	assert.equal(hooks.territoryMapPointOnSegment(vertex, vertex, vertex), true);
	assert.equal(
		hooks.territoryMapPointOnSegment({ lat: -29.80, lng: 10.90 }, vertex, vertex),
		false
	);
});

test('road identity dedupes a rerun by OSM way and stable clipped section', () => {
	const original = {
		osmWayId: '1234',
		points: [
			{ lat: -29.85, lng: 10.80 },
			{ lat: -29.845, lng: 10.81 },
			{ lat: -29.84, lng: 10.82 }
		]
	};
	const rerun = {
		osmWayId: '1234',
		points: [
			{ lat: -29.84, lng: 10.82 },
			{ lat: -29.847, lng: 10.807 },
			{ lat: -29.85, lng: 10.80 }
		]
	};
	const otherSection = {
		osmWayId: '1234',
		points: [
			{ lat: -29.83, lng: 10.83 },
			{ lat: -29.82, lng: 10.84 }
		]
	};

	assert.equal(hooks.territoryMapHighlightMatchesCandidate(original, rerun), true);
	assert.equal(hooks.territoryMapHighlightMatchesCandidate(original, otherSection), false);
});

test('unnamed road fallback labels remain distinct selectable highlights', () => {
	const first = hooks.territoryMapHighlight({
		osmWayId: '103',
		name: 'Unnamed service road (OSM way 103)',
		points: [square[0], square[1]]
	});
	const second = hooks.territoryMapHighlight({
		osmWayId: '105',
		name: 'Unnamed service road (OSM way 105)',
		points: [square[0], square[1]]
	});

	assert.ok(first);
	assert.ok(second);
	assert.notEqual(hooks.territoryMapHighlightIdentity(first), hooks.territoryMapHighlightIdentity(second));
	const selected = hooks.territoryMapApplyCandidateSelection([first, second], [], true, square.length);
	assert.equal(selected.length, 2);
	assert.equal(hooks.territoryMapCandidateSelectionState([first, second], selected).all, true);
});

test('bulk road selection reports none, mixed, and all while deduping rerun candidates', () => {
	const first = {
		osmWayId: '1001',
		name: 'First Road',
		points: [square[0], square[1]]
	};
	const renamedRerun = { ...first, name: 'First Road renamed by OpenStreetMap' };
	const second = {
		osmWayId: '1002',
		name: 'Second Road',
		points: [square[1], square[2]]
	};
	const candidates = [first, renamedRerun, second];

	assert.deepEqual(
		{ ...hooks.territoryMapCandidateSelectionState(candidates, []) },
		{ selected: 0, total: 2, all: false, some: false }
	);
	assert.deepEqual(
		{ ...hooks.territoryMapCandidateSelectionState(candidates, [first]) },
		{ selected: 1, total: 2, all: false, some: true }
	);
	const selected = hooks.territoryMapApplyCandidateSelection(candidates, [], true, square.length);
	assert.equal(selected.length, 2, 'A rerun duplicate must not add the same clipped OSM section twice');
	assert.deepEqual(
		{ ...hooks.territoryMapCandidateSelectionState(candidates, selected) },
		{ selected: 2, total: 2, all: true, some: false }
	);
});

test('bulk road clearing affects only current candidates and preserves manual or unmatched roads', () => {
	const current = {
		osmWayId: '2001',
		name: 'Current result',
		points: [square[0], square[1]]
	};
	const manual = {
		osmWayId: null,
		name: 'Manual trace 1',
		points: [square[1], square[2]]
	};
	const unmatched = {
		osmWayId: '2002',
		name: 'Previous result',
		points: [square[2], square[3]]
	};
	const remaining = hooks.territoryMapApplyCandidateSelection([current], [manual, current, unmatched], false, 0);

	assert.equal(remaining.length, 2);
	assert.equal(remaining[0], manual);
	assert.equal(remaining[1], unmatched);
	assert.equal(hooks.territoryMapCandidateSelectionState([current], remaining).selected, 0);
});

test('bulk road selection enforces count and point limits atomically', () => {
	const candidate = {
		osmWayId: '3001',
		name: 'Limit Road',
		points: [square[0], square[1], square[2]]
	};
	const manualHighlights = Array.from({ length: 499 }, (_, index) => ({
		osmWayId: null,
		name: `Manual trace ${index + 1}`,
		points: [square[0], square[1]]
	}));
	assert.equal(
		hooks.territoryMapApplyCandidateSelection([candidate], manualHighlights, true, 0).length,
		500,
		'The exact highlight limit remains valid'
	);

	const atCountLimit = [...manualHighlights, { ...manualHighlights[0], name: 'Manual trace 500' }];
	assert.throws(
		() => hooks.territoryMapApplyCandidateSelection([candidate], atCountLimit, true, 0),
		/exceed the maximum 500 highlighted roads/
	);
	assert.equal(atCountLimit.length, 500, 'A rejected batch must not partially mutate existing highlights');

	assert.equal(
		hooks.territoryMapApplyCandidateSelection([candidate], [], true, 9997).length,
		1,
		'The exact aggregate point limit remains valid'
	);
	assert.throws(
		() => hooks.territoryMapApplyCandidateSelection([candidate], [], true, 9998),
		/exceed the 10,000-point card limit/
	);
});

test('a saved explicit empty highlight list stays empty instead of reviving territory roads', () => {
	const existing = [{ osmWayId: null, name: 'Old territory road', points: [square[0], square[1]] }];
	assert.equal(hooks.territoryMapInitialHighlights({ highlights: [] }, existing).length, 0);
	assert.equal(hooks.territoryMapInitialHighlights({}, existing), existing);
});

test('failed tiles leave the cache and can be retried without recreating the editor', async () => {
	class FakeImage {
		listeners = new Map();
		addEventListener(type, listener) { this.listeners.set(type, listener); }
		emit(type) { this.listeners.get(type)?.(); }
	}

	const cache = new Map();
	const images = [];
	const createImage = () => {
		const image = new FakeImage();
		images.push(image);
		return image;
	};
	const first = hooks.territoryMapLoadTile('https://tiles.example/1.png', cache, createImage);
	assert.equal(cache.size, 1);
	assert.equal(images[0].referrerPolicy, 'no-referrer');
	images[0].emit('error');
	assert.equal(await first, null);
	assert.equal(cache.size, 0, 'A failed promise is not permanently cached');

	const retry = hooks.territoryMapLoadTile('https://tiles.example/1.png', cache, createImage);
	assert.equal(images.length, 2, 'The same URL creates a fresh request after failure');
	images[1].emit('load');
	assert.equal(await retry, images[1]);
});

test('capture date accepts canonical UTC and renders a clear date only', () => {
	assert.equal(hooks.territoryMapCaptureDateLabel('2030-01-02T23:45:00Z'), '2 January 2030');
	assert.equal(hooks.territoryMapCaptureDateLabel('2030-02-30T00:00:00Z'), '');
	assert.equal(hooks.territoryMapCaptureDateLabel('2030-01-02 23:45:00'), '');
});

test('territoryMapPanStep pans in screen space for north-up and rotated maps', () => {
	const baseView = { center: { lat: -29.85, lng: 10.81 }, zoom: 16, rotation: 0 };
	const pannedUp = projectionHooks.territoryMapPanStep(baseView, 0, -1, 80, true);
	const pannedDown = projectionHooks.territoryMapPanStep(baseView, 0, 1, 80, true);
	const pannedLeft = projectionHooks.territoryMapPanStep(baseView, -1, 0, 80, true);
	const pannedRight = projectionHooks.territoryMapPanStep(baseView, 1, 0, 80, true);
	assert.ok(pannedUp.lat > baseView.center.lat, 'North-up pan up moves north');
	assert.ok(pannedDown.lat < baseView.center.lat, 'North-up pan down moves south');
	assert.ok(pannedLeft.lng < baseView.center.lng, 'North-up pan left moves west');
	assert.ok(pannedRight.lng > baseView.center.lng, 'North-up pan right moves east');

	const rotatedView = { center: { lat: -29.85, lng: 10.81 }, zoom: 16, rotation: 90 };
	const rotatedUp = projectionHooks.territoryMapPanStep(rotatedView, 0, -1, 80, true);
	const rotatedRight = projectionHooks.territoryMapPanStep(rotatedView, 1, 0, 80, true);
	assert.ok(rotatedUp.lng < rotatedView.center.lng, 'At 90° clockwise rotation, screen up moves west');
	assert.ok(Math.abs(rotatedUp.lat - rotatedView.center.lat) < 1e-6);
	assert.ok(rotatedRight.lat > rotatedView.center.lat, 'At 90° clockwise rotation, screen right moves north');
	assert.ok(Math.abs(rotatedRight.lng - rotatedView.center.lng) < 1e-6);

	const unrotatedStep = projectionHooks.territoryMapPanStep(rotatedView, 0, -1, 80, false);
	assert.ok(unrotatedStep.lat > rotatedView.center.lat, 'Unrotated pan ignores rotation');
});

test('shared canvas semantics and pan controls helpers enforce WCAG roles and button wiring', () => {
	class FakeElement {
		constructor(tagName) {
			this.tagName = tagName.toUpperCase();
			this.attrs = new Map();
			this.children = [];
			this.disabled = false;
			this.textContent = '';
			this.onclick = null;
			this.id = '';
			this.classes = new Set();
			this.classList = {
				add: (...names) => names.forEach((name) => this.classes.add(name)),
				contains: (name) => this.classes.has(name)
			};
		}
		setAttribute(name, value) { this.attrs.set(name, String(value)); }
		getAttribute(name) { return this.attrs.has(name) ? this.attrs.get(name) : null; }
		hasAttribute(name) { return this.attrs.has(name); }
		removeAttribute(name) { this.attrs.delete(name); }
		click(event = {}) { if (!this.disabled && typeof this.onclick === 'function') this.onclick(event); }
	}
	const uiContext = { Object, String, Boolean };
	uiContext.globalThis = uiContext;
	vm.runInNewContext(`
		'use strict';
		const node = (tag, attrs = {}, children = []) => {
			const el = new FakeElement(tag);
			for (const [key, value] of Object.entries(attrs || {})) {
				if (key === 'text') el.textContent = String(value);
				else if (key === 'onclick') el.onclick = value;
				else if (key === 'class') String(value).split(/\\s+/).filter(Boolean).forEach((name) => el.classList.add(name));
				else el.setAttribute(key, value);
			}
			el.children = Array.isArray(children) ? children.filter(Boolean) : [children].filter(Boolean);
			return el;
		};
		const div = (attrs, children) => node('div', attrs, children);
		const button = (text, onClick, secondary = false) => node('button', {
			type: 'button', class: secondary ? 'button' : 'button button-primary', text, onclick: onClick
		});
		${declaration('territoryMapConfigureCanvasSemantics')}
		${declaration('territoryMapPanControls')}
		globalThis.uiHooks = { territoryMapConfigureCanvasSemantics, territoryMapPanControls };
	`, Object.assign(uiContext, { FakeElement }), { filename: 'assets/admin-app.js#map-a11y-helpers' });

	const { territoryMapConfigureCanvasSemantics, territoryMapPanControls } = uiContext.uiHooks;
	const interactiveCanvas = new FakeElement('canvas');
	territoryMapConfigureCanvasSemantics(interactiveCanvas, {
		id: 'map-canvas-1',
		interactive: true,
		label: 'Territory 1 map',
		describedBy: 'map-help-1',
		keyshortcuts: 'ArrowUp ArrowDown ArrowLeft ArrowRight'
	});
	assert.equal(interactiveCanvas.id, 'map-canvas-1');
	assert.equal(interactiveCanvas.getAttribute('role'), 'application');
	assert.equal(interactiveCanvas.getAttribute('aria-roledescription'), 'interactive map');
	assert.equal(interactiveCanvas.getAttribute('tabindex'), '0');
	assert.equal(interactiveCanvas.getAttribute('aria-label'), 'Territory 1 map');
	assert.equal(interactiveCanvas.getAttribute('aria-describedby'), 'map-help-1');
	assert.equal(interactiveCanvas.getAttribute('aria-keyshortcuts'), 'ArrowUp ArrowDown ArrowLeft ArrowRight');

	territoryMapConfigureCanvasSemantics(interactiveCanvas, {
		id: 'map-canvas-1',
		interactive: false,
		label: 'No source map',
		describedBy: 'map-help-1',
		keyshortcuts: 'ArrowUp'
	});
	assert.equal(interactiveCanvas.getAttribute('role'), 'img');
	assert.equal(interactiveCanvas.hasAttribute('aria-roledescription'), false);
	assert.equal(interactiveCanvas.getAttribute('tabindex'), '-1');
	assert.equal(interactiveCanvas.hasAttribute('aria-keyshortcuts'), false);

	const pans = [];
	const controls = territoryMapPanControls({
		canvasId: 'map-canvas-1',
		onPan: (dx, dy, meta) => pans.push({ dx, dy, direction: meta.direction, shiftKey: meta.shiftKey })
	});
	assert.equal(controls.getAttribute('role'), 'group');
	assert.equal(controls.getAttribute('aria-label'), 'Map pan controls');
	assert.equal(controls.classList.contains('clm-territory-map-pan-controls'), true);
	assert.deepEqual(
		Array.from(controls.children, (child) => child.textContent),
		['Pan left', 'Pan up', 'Pan down', 'Pan right']
	);
	for (const child of controls.children) {
		assert.equal(child.tagName, 'BUTTON');
		assert.equal(child.getAttribute('type'), 'button');
		assert.equal(child.getAttribute('aria-controls'), 'map-canvas-1');
		assert.equal(child.classList.contains('button'), true);
		assert.equal(child.disabled, false);
	}
	controls.children[1].click();
	controls.children[3].click({ shiftKey: true });
	assert.deepEqual(pans, [
		{ dx: 0, dy: -1, direction: 'up', shiftKey: false },
		{ dx: 1, dy: 0, direction: 'right', shiftKey: true }
	]);

	const disabledControls = territoryMapPanControls({
		canvasId: 'map-canvas-1',
		disabled: true,
		onPan: (dx, dy) => pans.push({ dx, dy })
	});
	assert.equal(disabledControls.children.length, 4);
	for (const child of disabledControls.children) {
		assert.equal(child.disabled, true);
		// Call the handler directly: a disabled button must not pan even if a click reaches it.
		child.onclick({});
	}
	assert.equal(pans.length, 2, 'Disabled pan buttons must not invoke onPan');
});
