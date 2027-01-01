// Node-native accessibility tests for shared focus preservation in openDialog
// (closeOnSubmit: false, setControlDisabled, runControlAction) and live regions
// in generateGroupVisitsDialog, territoryMapCardEditor, and editTerritoryMapCard.
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractFixture, deferred, json, restError, startConsole, waitFor } from './admin-console-harness.mjs';

function dispatchKey(target, window, key, extra = {}) {
	const event = new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...extra });
	target.dispatchEvent(event);
	return event;
}

function stubCanvas2d(window) {
	const noop = () => {};
	const ctx = {
		fillStyle: '',
		strokeStyle: '',
		lineWidth: 1,
		lineCap: 'round',
		lineJoin: 'round',
		globalAlpha: 1,
		globalCompositeOperation: 'source-over',
		font: '',
		textAlign: 'left',
		textBaseline: 'alphabetic',
		fillRect: noop,
		clearRect: noop,
		strokeRect: noop,
		drawImage: noop,
		save: noop,
		restore: noop,
		translate: noop,
		rotate: noop,
		scale: noop,
		beginPath: noop,
		moveTo: noop,
		lineTo: noop,
		closePath: noop,
		stroke: noop,
		fill: noop,
		arc: noop,
		rect: noop,
		clip: noop,
		setLineDash: noop,
		fillText: noop,
		strokeText: noop,
		measureText: () => ({ width: 20 })
	};
	window.HTMLCanvasElement.prototype.getContext = () => ctx;
}

test('supportDigestDialog preserves focus during closeOnSubmit: false copy, restores focus, and keeps Tab/Escape working', async (t) => {
	let pendingCopy = null;
	const copiedTexts = [];

	const consolePage = startConsole(t, {
		module: 'support',
		caps: { clm_manage_support_roles: true },
		config: {
			congregationProfile: { midweekMeetingDay: 'thursday', weekendMeetingDay: 'sunday' }
		},
		answer: ({ path, method }) => {
			if (path === 'ui-preferences') return json({ siteDate: '2026-11-15', supportArchivedMonths: [] });
			if (path === 'support') {
				return json({
					weeks: [{
						id: 'week-1',
						weekDate: 'November 2–8',
						meetingDate: '2026-11-05',
						assignments: {}
					}]
				});
			}
			if (path === 'participants/directory') return json({ participants: [] });
			if (path === 'groups') return json({ groups: [] });
			if (path === 'support/revisions') return json({ revisions: [], assignmentCount: 0, autoFillCount: 0 });
			if (path === 'support/digests/preview' && method === 'POST') {
				return json({
					assigned: 2,
					total: 2,
					complete: true,
					cancelled: false,
					message: 'Combined weekly assignments',
					sections: [
						{ key: 'security', label: 'Attendants', message: 'Attendants assignments' },
						{ key: 'sound', label: 'Sound', message: 'Sound assignments' }
					]
				});
			}
			return null;
		}
	});

	Object.defineProperty(consolePage.window.navigator, 'clipboard', {
		configurable: true,
		value: {
			writeText: async (text) => {
				if (pendingCopy) await pendingCopy.promise;
				copiedTexts.push(text);
			}
		}
	});

	await waitFor(() => consolePage.hasButton('Prepare message: weekly assignments for November 2–8'), 'support roster');
	consolePage.button('Prepare message: weekly assignments for November 2–8').click();
	await waitFor(() => consolePage.dialog() !== null, 'support digest dialog');

	const dialog = consolePage.dialog();
	const combinedBtn = consolePage.button('Copy combined message (shares both blocks)', dialog);
	const attendantsBtn = consolePage.button('Copy Attendants only', dialog);

	// 1. Activating combined copy keeps focus inside .clm-dialog while running, then restores to the button.
	pendingCopy = deferred();
	combinedBtn.focus();
	assert.equal(consolePage.document.activeElement, combinedBtn);
	combinedBtn.click();
	await waitFor(() => combinedBtn.disabled === true, 'combined copy submitting');
	assert.ok(dialog.contains(consolePage.document.activeElement), 'focus must stay inside .clm-dialog while submitting');
	assert.notEqual(consolePage.document.activeElement, consolePage.document.body);

	pendingCopy.resolve();
	await waitFor(() => combinedBtn.disabled === false, 'combined copy finished');
	assert.equal(consolePage.document.activeElement, combinedBtn, 'focus must restore to combined copy button');
	assert.deepEqual(copiedTexts, ['Combined weekly assignments']);

	// Tab containment still works from the restored button.
	const cancelBtn = consolePage.button('Cancel', dialog);
	cancelBtn.focus();
	dispatchKey(cancelBtn, consolePage.window, 'Tab');
	assert.ok(dialog.contains(consolePage.document.activeElement), 'Tab must remain trapped inside .clm-dialog');

	// 2. If the user tabs to another control while copy is running, focus is not hijacked back.
	pendingCopy = deferred();
	combinedBtn.focus();
	combinedBtn.click();
	await waitFor(() => combinedBtn.disabled === true, 'second combined copy submitting');
	attendantsBtn.focus();
	assert.equal(consolePage.document.activeElement, attendantsBtn);
	pendingCopy.resolve();
	await waitFor(() => combinedBtn.disabled === false, 'second combined copy finished');
	assert.equal(consolePage.document.activeElement, attendantsBtn, 'focus must stay on user-selected control');

	// Escape dismissal still works after closeOnSubmit: false completes.
	dispatchKey(attendantsBtn, consolePage.window, 'Escape');
	await waitFor(() => consolePage.dialog() === null, 'dialog dismissed by Escape');
});

test('generateGroupVisitsDialog preserves focus during Preview schedule and announces results and errors via live regions', async (t) => {
	const fixture = contractFixture('mobile-group-visits-v1.json');
	let pendingPreview = null;
	let failPreview = false;

	const consolePage = startConsole(t, {
		module: 'shepherding',
		caps: { clm_manage_service_schedule: true },
		canManageGroupVisits: true,
		siteDate: fixture.bundle.today,
		styles: true,
		answer: async (request) => {
			if (request.method === 'GET' && request.path === 'group-visits') {
				return json(structuredClone(fixture.bundle));
			}
			if (request.method === 'POST' && request.path === 'group-visits/generate') {
				if (pendingPreview) await pendingPreview.promise;
				if (failPreview) {
					return restError('clm_preview_failed', 'Could not calculate visit dates.', 503);
				}
				return json(fixture.generate.response);
			}
			return null;
		}
	});

	await waitFor(() => consolePage.hasButton('Generate future schedule'), 'group visits page');
	consolePage.button('Generate future schedule').click();
	await waitFor(() => consolePage.dialog() !== null, 'generate group visits dialog');

	const dialog = consolePage.dialog();
	const previewBtn = consolePage.button('Preview schedule', dialog);
	const statusRegion = dialog.querySelector('.clm-dialog-live-status');
	const alertRegion = dialog.querySelector('.clm-dialog-live-alert');
	assert.ok(statusRegion && alertRegion, 'polite and assertive live regions must be mounted');
	assert.equal(statusRegion.getAttribute('role'), 'status');
	assert.equal(statusRegion.getAttribute('aria-live'), 'polite');
	assert.equal(statusRegion.getAttribute('aria-atomic'), 'true');
	assert.equal(alertRegion.getAttribute('role'), 'alert');
	assert.equal(alertRegion.getAttribute('aria-live'), 'assertive');
	assert.equal(alertRegion.getAttribute('aria-atomic'), 'true');

	const attrMutations = [];
	const observer = new consolePage.window.MutationObserver((records) => {
		for (const record of records) {
			if (record.attributeName === 'role' || record.attributeName === 'hidden') {
				attrMutations.push({ target: record.target, attr: record.attributeName });
			}
		}
	});
	observer.observe(statusRegion, { attributes: true });
	observer.observe(alertRegion, { attributes: true });
	t.after(() => observer.disconnect());

	// 1. Success path: focus stays in dialog while pending, restores to Preview schedule, polite status announces summary.
	pendingPreview = deferred();
	previewBtn.focus();
	previewBtn.click();
	await waitFor(() => previewBtn.disabled === true, 'preview button disabled');
	assert.ok(dialog.contains(consolePage.document.activeElement), 'focus must stay inside .clm-dialog while preview runs');
	assert.notEqual(consolePage.document.activeElement, consolePage.document.body);
	assert.match(statusRegion.textContent, /Generating schedule preview/);

	pendingPreview.resolve();
	await waitFor(() => previewBtn.disabled === false, 'preview completed');
	assert.equal(consolePage.document.activeElement, previewBtn, 'focus must restore to Preview schedule');
	assert.match(statusRegion.textContent, /Preview ready:.*group visit/i);
	assert.equal(alertRegion.textContent, '');

	// 2. Error path: focus stays in dialog while pending, restores to Preview schedule, alert announces error.
	failPreview = true;
	pendingPreview = deferred();
	previewBtn.focus();
	previewBtn.click();
	await waitFor(() => previewBtn.disabled === true, 'failing preview disabled');
	assert.ok(dialog.contains(consolePage.document.activeElement), 'focus must stay inside .clm-dialog during failing preview');

	pendingPreview.resolve();
	await waitFor(() => previewBtn.disabled === false && alertRegion.textContent.includes('Could not calculate visit dates.'), 'preview error announced');
	assert.equal(consolePage.document.activeElement, previewBtn, 'focus must restore to Preview schedule after error');
	assert.equal(statusRegion.textContent, '');

	// 3. Respects user navigation if user moves focus to another control while preview is running.
	failPreview = false;
	pendingPreview = deferred();
	const countInput = dialog.querySelector('input[name="count"]');
	previewBtn.focus();
	previewBtn.click();
	await waitFor(() => previewBtn.disabled === true, 'third preview disabled');
	countInput.focus();
	assert.equal(consolePage.document.activeElement, countInput);

	pendingPreview.resolve();
	await waitFor(() => previewBtn.disabled === false, 'third preview finished');
	assert.equal(consolePage.document.activeElement, countInput, 'focus must not be hijacked from user-focused input');
	assert.deepEqual(attrMutations, [], 'live regions must not toggle hidden or mutate role');

	// Tab & Escape remain operational.
	dispatchKey(countInput, consolePage.window, 'Escape');
	await waitFor(() => consolePage.dialog() === null, 'generate dialog closed by Escape');
});

test('territoryMapCardEditor Retry map tiles and editTerritoryMapCard Delete saved S-12 card preserve and restore focus', async (t) => {
	let tileOutcome = 'error';
	let pendingTiles = null;
	let pendingDelete = null;

	const territory = {
		id: 't-1',
		number: 1,
		locality: 'North',
		territoryType: 'house_to_house',
		status: 'active',
		isException: false,
		allocationType: 'service_group',
		allocationGroupId: 1,
		allocationPurpose: 'field_service',
		coordinates: [],
		highlightedRoads: [],
		notes: '',
		exceptionReason: ''
	};
	const savedMapCard = {
		territoryId: 't-1',
		capturedAt: '2026-12-01',
		updatedAt: '2026-12-01 10:00:00',
		renderedImageDataUrl: 'data:image/jpeg;base64,/9j/4AAQSkZJRg==',
		editorMetadata: {
			rendererRevision: 2,
			view: { center: { lat: -29.85, lng: 30.81 }, zoom: 15, rotation: 0 },
			boundarySections: [[
				{ lat: -29.86, lng: 30.80 },
				{ lat: -29.86, lng: 30.82 },
				{ lat: -29.84, lng: 30.82 },
				{ lat: -29.84, lng: 30.80 }
			]],
			highlights: []
		}
	};

	const consolePage = startConsole(t, {
		module: 'territories',
		caps: { clm_manage_territories: true },
		config: {
			territoryMap: {
				tileUrl: 'https://tiles.example.test/{z}/{x}/{y}.png',
				rendererRevision: 2,
				roadLookupEnabled: false
			}
		},
		answer: async (request) => {
			if (request.method === 'DELETE' && request.path === 'territories/t-1/map-card') {
				if (pendingDelete) await pendingDelete.promise;
				return restError('clm_delete_failed', 'Could not delete the saved S-12 card.', 500);
			}
			if (request.path === 'territories/t-1/map-card') return json(savedMapCard);
			if (request.path === 'territories/map-card-boundaries') return json({ boundaries: [] });
			if (request.path === 'territories/t-1') return json(territory);
			return {
				territories: () => json({ territories: [territory] }),
				'territories/overview': () => json({
					today: '2026-12-20',
					serviceYear: '2027',
					stats: { active: 1, inProgress: 0, needsAttention: 0, dueSoon: 0, coveredThisServiceYear: 0, coveragePercent: 0 },
					territories: [{ territory, status: 'never-worked', isCurrentlyAssigned: false, coverageEligible: true }]
				}),
				'territory-assignments': () => json({ assignments: [] }),
				'territory-boundaries': () => json({ boundaries: [] }),
				groups: () => json({ groups: [{ id: 1, label: 'North Group', active: true }] }),
				'territories/overseers': () => json({ overseers: [] }),
				'territory-allocation-cycles': () => json({ cycles: [], pagination: {} }),
				'territory-requests': () => json({ requests: [] }),
				'territory-publishers': () => json({ publishers: [] })
			}[request.path]?.() ?? null;
		}
	});

	stubCanvas2d(consolePage.window);
	class StubTileImage {
		constructor() {
			this.listeners = { load: [], error: [] };
		}
		addEventListener(type, fn) {
			if (this.listeners[type]) this.listeners[type].push(fn);
		}
		set src(_value) {
			const finish = () => {
				const list = this.listeners[tileOutcome] || [];
				for (const fn of list) fn();
			};
			if (pendingTiles) {
				pendingTiles.promise.then(finish);
			} else {
				setTimeout(finish, 0);
			}
		}
	}
	consolePage.window.Image = StubTileImage;

	await waitFor(() => consolePage.hasButton('Create / edit S-12 card: territory 1 — North'), 'territories list');
	consolePage.button('Create / edit S-12 card: territory 1 — North').click();
	await waitFor(() => consolePage.dialog() !== null, 'S-12 card editor dialog');

	const dialog = consolePage.dialog();
	const retryBtn = consolePage.button('Retry map tiles', dialog);
	const canvas = dialog.querySelector('canvas.clm-territory-map-canvas');
	const zoomInput = dialog.querySelector('input[name="territoryMapZoom"]');
	const deleteBtn = consolePage.button('Delete saved S-12 card', dialog);
	const deleteError = dialog.querySelector('.clm-territory-map-delete-error');

	// Wait for initial tile load failure to enable Retry map tiles without stealing focus.
	await waitFor(() => retryBtn.disabled === false, 'Retry map tiles enabled after initial failure');

	// 1. Clicking Retry map tiles shifts focus to canvas BEFORE disabling retryBtn.
	pendingTiles = deferred();
	retryBtn.focus();
	assert.equal(consolePage.document.activeElement, retryBtn);
	retryBtn.click();
	assert.equal(retryBtn.disabled, true, 'Retry map tiles should disable on click');
	assert.equal(consolePage.document.activeElement, canvas, 'focus must shift to map canvas before disabling Retry map tiles');
	assert.notEqual(consolePage.document.activeElement, consolePage.document.body);

	// When tiles fail again while focus stays on canvas, focus restores to Retry map tiles.
	pendingTiles.resolve();
	await waitFor(() => retryBtn.disabled === false, 'Retry map tiles re-enabled after second failure');
	assert.equal(consolePage.document.activeElement, retryBtn, 'focus must restore to Retry map tiles when retry fails while on canvas');

	// 2. If user moves focus away from canvas during retry, focus is not hijacked on failure.
	pendingTiles = deferred();
	retryBtn.focus();
	retryBtn.click();
	assert.equal(consolePage.document.activeElement, canvas);
	zoomInput.focus();
	assert.equal(consolePage.document.activeElement, zoomInput);
	pendingTiles.resolve();
	await waitFor(() => retryBtn.disabled === false, 'Retry map tiles re-enabled while user on zoomInput');
	assert.equal(consolePage.document.activeElement, zoomInput, 'focus must stay on zoomInput');

	// 3. When retry succeeds, Retry map tiles stays disabled and focus stays on canvas.
	tileOutcome = 'load';
	pendingTiles = deferred();
	retryBtn.focus();
	retryBtn.click();
	assert.equal(consolePage.document.activeElement, canvas);
	pendingTiles.resolve();
	await waitFor(() => dialog.querySelector('.clm-territory-map-status').textContent.includes('Retrying') === false || retryBtn.disabled === true, 'tiles loaded');
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(retryBtn.disabled, true);
	assert.equal(consolePage.document.activeElement, canvas, 'focus stays on canvas after successful tile retry');

	// 4. Failed Delete saved S-12 card keeps focus inside .clm-dialog during DELETE and restores to deleteBtn after error alert renders.
	pendingDelete = deferred();
	deleteBtn.focus();
	deleteBtn.click();
	await waitFor(() => deleteBtn.disabled === true && deleteBtn.getAttribute('aria-busy') === 'true', 'delete in progress');
	assert.ok(dialog.contains(consolePage.document.activeElement), 'focus must stay inside .clm-dialog during DELETE');
	assert.notEqual(consolePage.document.activeElement, consolePage.document.body);

	pendingDelete.resolve();
	await waitFor(() => deleteBtn.disabled === false && deleteError.textContent.includes('Could not delete the saved S-12 card.'), 'delete error rendered');
	assert.equal(deleteError.getAttribute('role'), 'alert');
	assert.equal(deleteBtn.hasAttribute('aria-busy'), false);
	assert.equal(consolePage.document.activeElement, deleteBtn, 'focus must restore to Delete saved S-12 card after error alert renders');

	// 5. If user moves focus elsewhere during DELETE, failure does not hijack focus.
	pendingDelete = deferred();
	deleteBtn.focus();
	deleteBtn.click();
	await waitFor(() => deleteBtn.disabled === true, 'second delete in progress');
	zoomInput.focus();
	assert.equal(consolePage.document.activeElement, zoomInput);
	pendingDelete.resolve();
	await waitFor(() => deleteBtn.disabled === false, 'second delete finished');
	assert.equal(consolePage.document.activeElement, zoomInput, 'focus must stay on zoomInput after failed DELETE');

	// Escape dismissal still works.
	dispatchKey(zoomInput, consolePage.window, 'Escape');
	await waitFor(() => consolePage.dialog() === null, 'S-12 editor dialog closed by Escape');
});
