// Node-native JSDOM tests for Admin web parity PR 3:
// Public Talks Schedule PDF / Away talks / Programme, plus Admin Overview
// My report & My talk outlines, Field Service My report card, and Family
// emergency info in Admin Settings.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { coreWithoutSharedUiBuilders } from './support/older-core.mjs';

const emergencyFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-self-emergency-info-v1.json', import.meta.url),
	'utf8'
));
const selfReportsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-self-reports-v1.json', import.meta.url),
	'utf8'
));

const origin = 'https://example.test';
const deviceId = 'admin-pt-self-service-device-1';
const PDF_BYTES = new TextEncoder().encode('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n');

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

async function loadAdminWebApp(t, olderCore = false) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-pt-self-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		olderCore
			? writeFile(join(directory, 'core'), await coreWithoutSharedUiBuilders(), 'utf8')
			: copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

async function mountShell(t, { scopes, wpRole = 'clm_coordinator', participant = { participantId: 'part-self-1', displayName: 'Thabo Moyo' }, fetchHandler, shared = [], olderCore = false }) {
	const admin = await loadAdminWebApp(t, olderCore);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-admin-panel" hidden>
			<header><button id="clm-admin-back" type="button" hidden><span>More</span></button><h1 id="clm-admin-title"></h1><p id="clm-admin-status"></p><button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button><button id="clm-admin-refresh" type="button"></button></header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });
	const navMock = {
		share: async (payload) => { shared.push(payload); },
		canShare: () => true,
		clipboard: { writeText: async () => {} },
	};
	const previous = new Map();
	const globals = {
		window: dom.window,
		document: dom.window.document,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		HTMLInputElement: dom.window.HTMLInputElement,
		HTMLSelectElement: dom.window.HTMLSelectElement,
		HTMLTextAreaElement: dom.window.HTMLTextAreaElement,
		Element: dom.window.Element,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		navigator: navMock,
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const body = options.body ? JSON.parse(String(options.body)) : null;
			return fetchHandler({ route, method: options.method || 'GET', query: Object.fromEntries(parsed.searchParams.entries()), body });
		},
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	let session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const messages = [];
	const shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.229',
		helpers: { showMessage: (txt) => messages.push(txt) },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
		wpRole,
		participant,
	});
	t.after(() => {
		try {
			globalThis.document = dom.window.document;
			globalThis.HTMLElement = dom.window.HTMLElement;
			globalThis.CustomEvent = dom.window.CustomEvent;
			shell.unmount();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});
	return {
		admin,
		dom,
		shell,
		messages,
		content: dom.window.document.querySelector('#clm-admin-content'),
		button: (text) => [...dom.window.document.querySelectorAll('button')].find((b) => b.textContent === text && !b.hidden && !b.closest('[hidden]')),
		dialogButtons: () => [...dom.window.document.querySelectorAll('.clm-admin-dialog button, .clm-ops-dialog button')],
		dialogButton: (text) => [...dom.window.document.querySelectorAll('.clm-admin-dialog button, .clm-ops-dialog button')].find((b) => b.textContent === text),
	};
}

// These writes are sent straight from their sections, behind buttons drawn only for the
// route's own scope, so requiredScopeForPath (the check run before a swap or a Schedule,
// Requests or Overview write is sent) does not list them and claims no check for them.
test('requiredScopeForPath lists no PR 3 route, none of whose writes it checks', async (t) => {
	const admin = await loadAdminWebApp(t);
	for (const path of [
		'my-public-talk-outlines',
		'/self-emergency-info',
		'reports',
		'public-talk-outlines',
		'public-talk-speakers/spk-1',
		'public-talk-visiting-speakers',
		'public-talk-away/away-1/delete',
		'public-talk-outline-suggestions/setting',
		'public-talk-outline-suggestions/sug-1/review',
		'public-talk-auto-fill/preview',
		'public-talk-auto-fill/apply',
		'public-talk-import',
	]) {
		assert.equal(admin.requiredScopeForPath(path), null, path);
	}
});

test('Admin Public Talks exports Schedule PDF, manages Away talks + PDF, and Programme CRUD/suggestions/autofill/CSV', async (t) => {
	const calls = [];
	const shared = [];
	const programme = {
		suggestionsEnabled: true,
		outlines: [
			{ id: 'out-1', number: 1, title: 'How Well Do You Know God?', active: true },
			{ id: 'out-2', number: 2, title: 'Is It Later Than You Think?', active: true },
		],
		speakers: [
			{ id: 'spk-1', name: 'Elder One', active: true, elder: true, ministerialServant: false, approved: true, outlineIds: ['out-1'] },
			{ id: 'spk-2', name: 'Servant Two', active: true, elder: false, ministerialServant: true, approved: false, outlineIds: [] },
		],
		visitingSpeakers: [{ id: 'vis-1', name: 'Visitor One', congregation: 'North', contact: '0820001111', active: true, outlineIds: ['out-1'] }],
		suggestions: [{ id: 'sug-1', participantId: 'spk-1', name: 'Elder One', outlineIds: ['out-1'], currentOutlineIds: ['out-2'], createdAt: '2030-01-05 10:00:00' }],
		awayTalks: [
			{
				id: 'away-1',
				date: '2030-01-19',
				participantId: 'spk-1',
				speakerName: 'Elder One',
				outlineId: 'out-1',
				talkNumber: 1,
				title: 'How Well Do You Know God?',
				customOutline: false,
				destination: 'West Cong',
				notes: 'Bring notes',
				rowVersion: 2,
			},
			{
				id: 'away-legacy',
				date: '2030-01-26',
				participantId: 'spk-old',
				speakerName: 'Former Elder',
				outlineId: 'out-1',
				talkNumber: 1,
				title: 'How Well Do You Know God?',
				customOutline: false,
				destination: 'East Cong',
				notes: '',
				rowVersion: 1,
			},
		],
	};
	const harness = await mountShell(t, {
		scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
		shared,
		fetchHandler: async ({ route, method, query, body }) => {
			calls.push({ route, method, query, body });
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: null,
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule' && method === 'GET') {
				return json({
					from: '2030-01-12',
					to: '2030-04-12',
					today: '2030-01-12',
					publicTalks: [{
						id: 'pt-1',
						date: '2030-01-12',
						isLocal: true,
						speakerParticipantId: 'spk-1',
						speakerName: 'Elder One',
						outlineId: 'out-1',
						talkNumber: 1,
						title: 'How Well Do You Know God?',
						customOutline: false,
						theme: 'How Well Do You Know God?',
						chairmanName: 'Chairman One',
						readerName: 'Reader One',
						notes: '',
						hospitality: null,
						rowVersion: 1,
					}],
				});
			}
			if (route === 'public-talks/schedule-pdf' && method === 'GET') {
				return new Response(PDF_BYTES, {
					headers: {
						'Content-Type': 'application/pdf',
						'Content-Disposition': 'attachment; filename="clm-public-talks-2030-01-to-2030-03.pdf"',
					},
				});
			}
			if (route === 'public-talk-programme' && method === 'GET') return json(programme);
			if (route === 'public-talk-away/schedule-pdf' && method === 'GET') {
				return new Response(PDF_BYTES, {
					headers: {
						'Content-Type': 'application/pdf',
						'Content-Disposition': 'attachment; filename="clm-away-talks.pdf"',
					},
				});
			}
			if (route === 'public-talk-away' && method === 'POST') {
				programme.awayTalks.push({
					id: 'away-2',
					date: body.date,
					participantId: body.participantId,
					speakerName: 'Elder One',
					outlineId: body.outlineId,
					talkNumber: 1,
					title: 'How Well Do You Know God?',
					customOutline: false,
					destination: body.destination,
					notes: body.notes || '',
					rowVersion: 1,
				});
				return json({ ok: true }, 201);
			}
			if (route === 'public-talk-away/away-1/delete' && method === 'POST') {
				programme.awayTalks = programme.awayTalks.filter((a) => a.id !== 'away-1');
				return json({ ok: true });
			}
			if (route === 'public-talk-outlines' && method === 'POST') {
				programme.outlines.push({ id: 'out-2', number: body.number, title: body.title, active: true });
				return json({ ok: true }, 201);
			}
			if (route === 'public-talk-outline-suggestions/sug-1/review' && method === 'POST') {
				programme.suggestions = [];
				return json({ ok: true });
			}
			if (route === 'public-talk-auto-fill/preview' && method === 'POST') {
				return json({
					preview: {
						proposals: [{ date: '2030-01-26', participantName: 'Elder One', outlineNumber: 1, title: 'How Well Do You Know God?' }],
						kept: [{ date: '2030-01-12' }],
						unfilled: [{ date: '2030-02-02', reason: 'No free brother' }],
					},
				});
			}
			if (route === 'public-talk-auto-fill/apply' && method === 'POST') {
				return json({ applied: 1 });
			}
			if (route === 'public-talk-import' && method === 'POST') {
				// Public_Talk_Import's own shape: rows of {line, errors, status}.
				if (body.mode === 'preview') {
					return json({
						mode: 'preview',
						conflictPolicy: body.conflictPolicy,
						ready: 1,
						blocked: 0,
						rows: [{ line: 2, errors: [], status: 'ready' }],
					});
				}
				return json({ mode: 'commit', conflictPolicy: body.conflictPolicy, saved: 1, blocked: 0, rows: [{ line: 2, errors: [], status: 'ready' }] });
			}
			return json({}, 404);
		},
	});

	// A change reads the programme again and draws its view anew (showing "Loading public talk
	// programme…" meanwhile), so the next tap waits until that view is drawn with what it needs.
	const programmeReads = () => calls.filter((c) => c.route === 'public-talk-programme' && c.method === 'GET').length;
	const viewDrawnAgain = (readsBefore, ready, description) => waitFor(
		() => programmeReads() > readsBefore && !harness.content.textContent.includes('Loading public talk programme') && ready(),
		description
	);

	await harness.shell.showTab('ops:talk-details');
	await waitFor(() => harness.content.textContent.includes('Elder One'), 'Public Talks schedule rendered');

	// Schedule PDF export.
	harness.button('Export PDF').click();
	await waitFor(() => harness.dialogButton('Share PDF') !== undefined, 'Schedule PDF dialog opened');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => calls.some((c) => c.route === 'public-talks/schedule-pdf'), 'schedule-pdf fetched');
	assert.equal(shared.length, 1);
	harness.dialogButton('Close').click();

	// Switch to Away talks: export Away PDF, then add away talk.
	harness.button('Away talks').click();
	await waitFor(() => harness.content.textContent.includes('West Cong'), 'Away talks list rendered');
	harness.button('Export PDF').click();
	await waitFor(() => harness.dialogButton('Share PDF') !== undefined, 'Away PDF dialog opened');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => calls.some((c) => c.route === 'public-talk-away/schedule-pdf'), 'away schedule-pdf fetched');
	harness.dialogButton('Close').click();

	harness.button('Add away talk').click();
	await waitFor(() => harness.dialogButton('Cancel') !== undefined && harness.dom.window.document.querySelector('.clm-ops-dialog select') !== null, 'Add away talk dialog opened');
	const awayDlg = harness.dom.window.document.querySelector('.clm-ops-dialog');
	const awayInputs = [...awayDlg.querySelectorAll('input')];
	const awaySelects = [...awayDlg.querySelectorAll('select')];
	assert.equal(awaySelects[0].value, '', 'Add away talk starts with empty speaker choice');
	assert.ok([...awaySelects[0].options].some((o) => o.value === 'spk-2' && o.textContent === 'Servant Two'), 'non-approved MS eligible for away talk');
	awayInputs[0].value = '2030-02-02';
	awaySelects[0].value = 'spk-2';
	awaySelects[1].value = 'out-1';
	awayInputs[2].value = 'South Cong';
	assert.equal(awayInputs[2].maxLength, 120);
	// Every change takes a second tap.
	const readsBeforeAdd = programmeReads();
	harness.dialogButton('Add away talk').click();
	harness.dialogButton('Confirm add').click();
	await waitFor(() => calls.some((c) => c.route === 'public-talk-away' && c.method === 'POST'), 'away talk created');

	// Edit legacy away talk whose brother is no longer active/appointed: preserved as (current).
	const awayEditButtons = () => [...harness.content.querySelectorAll('button')].filter((b) => b.textContent === 'Edit' && !b.closest('[hidden]'));
	await viewDrawnAgain(readsBeforeAdd, () => awayEditButtons().length === 3, 'the away talks drawn again with the new one');
	awayEditButtons()[1].click();
	await waitFor(() => harness.dialogButton('Save away talk') !== undefined, 'Edit away talk dialog opened');
	const editAwaySelect = harness.dom.window.document.querySelector('.clm-ops-dialog select');
	assert.equal(editAwaySelect.value, 'spk-old');
	assert.ok([...editAwaySelect.options].some((o) => o.value === 'spk-old' && o.textContent === 'Former Elder (current)'));
	harness.dialogButton('Cancel').click();

	// Switch to Programme: verify diff + search filter + Accept suggestion + Auto-fill + Import CSV.
	harness.button('Programme').click();
	await waitFor(() => harness.content.textContent.includes('Speaker outline suggestions'), 'Programme rendered');
	assert.ok(harness.content.textContent.includes('Add: No. 1 How Well Do You Know God?'));
	assert.ok(harness.content.textContent.includes('Remove: No. 2 Is It Later Than You Think?'));

	harness.button('Edit outlines').click();
	await waitFor(() => harness.dialogButton('Save outlines') !== undefined, 'Edit local speaker dialog opened');
	const spkSearch = harness.dom.window.document.querySelector('.clm-ops-dialog input[type="search"]');
	assert.ok(spkSearch, 'local speaker modal includes outline search');
	spkSearch.value = 'Later';
	spkSearch.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
	const outlineRows = [...harness.dom.window.document.querySelectorAll('.clm-ops-dialog .clm-talk-outline-item')];
	assert.equal(outlineRows[0].hidden, true);
	assert.equal(outlineRows[1].hidden, false);
	harness.dialogButton('Cancel').click();

	const readsBeforeReview = programmeReads();
	harness.button('Accept').click();
	harness.button('Confirm accept').click();
	await waitFor(() => calls.some((c) => c.route === 'public-talk-outline-suggestions/sug-1/review'), 'suggestion review posted');
	const reviewCall = calls.find((c) => c.route === 'public-talk-outline-suggestions/sug-1/review');
	assert.equal(reviewCall.body.decision, 'accept');
	await viewDrawnAgain(readsBeforeReview, () => harness.button('Auto-fill talks') !== undefined, 'the programme drawn again after the review');

	// Auto-fill: validate past date blocks, then preview & apply.
	harness.button('Auto-fill talks').click();
	await waitFor(() => harness.dialogButton('Preview auto-fill') !== undefined, 'Auto-fill dialog opened');
	const afDate = harness.dom.window.document.querySelector('.clm-ops-dialog input[type="date"]');
	afDate.value = '2030-01-01';
	harness.dialogButton('Preview auto-fill').click();
	await waitFor(() => harness.dom.window.document.querySelector('.clm-ops-dialog')?.textContent.includes('Auto-fill starts today or later.'), 'past autofill rejected locally');
	afDate.value = '2030-01-26';
	harness.dialogButton('Preview auto-fill').click();
	await waitFor(() => !harness.dialogButton('Apply proposals').hidden, 'Auto-fill preview shown');
	const afDlgText = harness.dom.window.document.querySelector('.clm-ops-dialog').textContent;
	assert.ok(afDlgText.includes('Proposed: 1 · Kept: 1 · Unfilled: 1'));
	assert.ok(afDlgText.includes('Unfilled 2030-02-02: No free brother'));
	const readsBeforeApply = programmeReads();
	harness.dialogButton('Apply proposals').click();
	harness.dialogButton('Confirm apply').click();
	await waitFor(() => calls.some((c) => c.route === 'public-talk-auto-fill/apply'), 'Auto-fill applied');
	await viewDrawnAgain(readsBeforeApply, () => harness.button('Import CSV') !== undefined, 'the programme drawn again after auto-fill');

	// Import CSV: preview then commit.
	harness.button('Import CSV').click();
	await waitFor(() => harness.dialogButton('Preview import') !== undefined, 'Import CSV dialog opened');
	const csvArea = harness.dom.window.document.querySelector('.clm-ops-dialog textarea');
	csvArea.value = 'type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader\nlocal,2030-02-09,Elder One,,1,,,,,';
	harness.dialogButton('Preview import').click();
	await waitFor(() => !harness.dialogButton('Import ready rows').hidden, 'Import preview shown');
	const readsBeforeImport = programmeReads();
	const scheduleReadsBeforeImport = calls.filter((c) => c.route === 'schedule' && c.method === 'GET').length;
	harness.dialogButton('Import ready rows').click();
	harness.dialogButton('Confirm import').click();
	await waitFor(() => calls.filter((c) => c.route === 'public-talk-import').length === 2, 'Import CSV applied');
	// Nothing is still on its way when the test ends: the programme and the talk list are drawn again.
	await viewDrawnAgain(
		readsBeforeImport,
		() => calls.filter((c) => c.route === 'schedule' && c.method === 'GET').length > scheduleReadsBeforeImport
			&& !harness.content.textContent.includes('Loading public talks')
			&& harness.button('Import CSV') !== undefined,
		'the programme and the talks drawn again after the import'
	);
});

/** The Public talks section of a Coordinator's phone, with one local talk to edit; `programme` answers the catalogue. */
async function openTalks(t, programme, answerSave = () => json({ ok: true }), people = () => json({ candidates: [{ id: 'spk-1', displayName: 'Elder One' }], chairmen: [], readers: [] })) {
	const calls = [];
	const talk = {
		id: 'talk-planned', date: '2027-03-07', isLocal: true, speakerParticipantId: 'spk-1', speakerName: 'Elder One', talkNumber: 12,
		title: 'God Respects Authority', chairmanName: 'Chairman One', hospitality: null, status: 'planned', rowVersion: 1,
	};
	const shell = await mountShell(t, {
		scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
		fetchHandler: async ({ route, method, body }) => {
			calls.push({ route, method, body });
			if (route === 'me') return json({ deviceId, mode: 'admin', scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false, participant: null });
			if (route === 'schedule') return json({ from: '2026-12-23', to: '2027-03-23', today: '2026-12-23', publicTalks: [talk] });
			if (route === 'public-talk-programme') return programme();
			if (route === 'public-talks/speakers') return people();
			if (route === 'public-talks/talk-planned/details' && method === 'PUT') return answerSave();
			return json({}, 404);
		},
	});
	const doc = shell.dom.window.document;
	await waitFor(() => shell.button('Public talks') || shell.button('More'), 'the navigation');
	if (!shell.button('Public talks')) shell.button('More').click();
	await waitFor(() => [...doc.querySelectorAll('button')].some((b) => b.textContent.startsWith('Public talks')), 'the Public talks row');
	[...doc.querySelectorAll('button')].find((b) => b.textContent.startsWith('Public talks')).click();
	await waitFor(() => shell.button('Edit talk details'), 'the talks');
	const dialog = () => doc.querySelector('.clm-ops-dialog');
	const field = (label) => [...dialog().querySelectorAll('.clm-ops-field')].find((entry) => entry.firstChild.textContent === label).querySelector('input');
	return {
		...shell,
		calls,
		dialog,
		field,
		type(label, value, event = 'input') {
			field(label).value = value;
			field(label).dispatchEvent(new shell.dom.window.Event(event, { bubbles: true }));
		},
		press: (text) => [...dialog().querySelectorAll('button')].find((b) => b.textContent === text).click(),
		history: () => [...dialog().querySelectorAll('#clm-talk-outline-history:not([hidden])')].map((p) => p.textContent)[0] ?? '',
		note: () => dialog().querySelector('[role="status"] > .clm-outline-repeat-note')?.textContent ?? null,
		choices: () => [...dialog().querySelectorAll('.clm-talk-outline-choice:not([hidden])')],
	};
}

const outlineFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-outline-and-part-history-v1.json', import.meta.url), 'utf8'));

test('the words for an outline are the ones WordPress and Android show', async () => {
	const { outlineHistoryText, outlineRepeatBadgeText, outlineRepeatNote } = await import('../assets/admin-web-ops.mjs');
	const { programme, outlineHistory, repeatNotes } = outlineFixture;
	const byNumber = (number) => programme.outlines.find((outline) => outline.number === number);
	for (const { number, talkId, text } of outlineHistory) assert.equal(outlineHistoryText(byNumber(number), talkId), text);
	for (const { number, date, talkId, text } of repeatNotes) {
		assert.equal(outlineRepeatNote(byNumber(number), date, programme.repeatWeeks, talkId), text ?? '');
		assert.equal(outlineRepeatBadgeText(byNumber(number), date, programme.repeatWeeks, talkId), text ? `Within ${programme.repeatWeeks} weeks` : '');
	}
	// A plugin older than 0.1.316 sends no uses: nothing is said, not "no record".
	assert.equal(outlineHistoryText({ number: 12, title: 'God Respects Authority' }, null), '');
	assert.equal(outlineRepeatNote({ number: 12, title: 'God Respects Authority' }, '2027-01-10', 26, null), '');
	assert.equal(outlineRepeatBadgeText({ number: 12, title: 'God Respects Authority' }, '2027-01-10', 26, null), '');
	assert.equal(outlineRepeatNote(byNumber(12), '', 26, null), '', 'no date chosen');
	assert.equal(outlineRepeatBadgeText(byNumber(12), '', 26, null), '', 'no date chosen');
});

test('a new talk: an outline is chosen from the list with its dates, and a repeat is noted for the date chosen', async (t) => {
	const page = await openTalks(t, () => json(outlineFixture.programme));
	page.button('Add talk').click();
	await waitFor(() => page.dialog()?.textContent.includes('Choose from outline catalogue') && page.dialog().querySelector('.clm-talk-outline-choice'), 'the catalogue');
	const toggle = [...page.dialog().querySelectorAll('button')].find((b) => b.textContent === 'Choose from outline catalogue');
	assert.equal(toggle.hidden, false);
	assert.equal(toggle.getAttribute('aria-expanded'), 'false');
	toggle.click();
	assert.equal(toggle.getAttribute('aria-expanded'), 'true');
	assert.deepEqual(page.choices().map((row) => ({
		title: row.firstElementChild.textContent,
		history: row.querySelector('small')?.textContent ?? '',
		badge: row.querySelector('.clm-talk-outline-repeat-badge:not([hidden])')?.textContent ?? '',
	})), [
		{ title: '12. God Respects Authority', history: 'Last given here 4 Oct 2026, planned here 7 Mar 2027', badge: 'Within 26 weeks' },
		{ title: '18. Make Jehovah Your Stronghold', history: 'No record of it here', badge: '' },
	], 'a retired outline is not offered and repeating outlines show an inline warning badge before selection');
	// Changing the date updates inline repeat badges across chooser rows immediately without reopening.
	page.type('Date', '2028-01-09', 'input');
	assert.equal(page.choices()[0].querySelector('.clm-talk-outline-repeat-badge:not([hidden])'), null);
	page.type('Date', '2026-12-23', 'input');
	assert.equal(page.choices()[0].querySelector('.clm-talk-outline-repeat-badge:not([hidden])')?.textContent, 'Within 26 weeks');
	page.type('Search by number or title', 'stronghold');
	assert.equal(page.choices().length, 1);
	page.type('Search by number or title', 'nothing like it');
	assert.equal(page.choices().length, 0);
	assert.ok([...page.dialog().querySelectorAll('p:not([hidden])')].some((p) => p.textContent === 'No outlines match.'));
	page.type('Search by number or title', '12');
	page.choices()[0].click();
	assert.equal(toggle.getAttribute('aria-expanded'), 'false');
	assert.equal(page.dom.window.document.activeElement, toggle);
	assert.equal(page.field('Talk number (optional)').value, '12');
	assert.equal(page.field('Title (optional)').value, 'God Respects Authority');
	assert.equal(page.history(), 'Last given here 4 Oct 2026, planned here 7 Mar 2027');
	assert.equal(page.dom.window.document.getElementById(page.field('Talk number (optional)').getAttribute('aria-describedby')).textContent, page.history());

	const overlay = page.dom.window.document.querySelector('.clm-ops-dialog-overlay');
	// Escape in the list closes only the list.
	toggle.click();
	const escape = new page.dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
	page.field('Search by number or title').dispatchEvent(escape);
	assert.equal(toggle.getAttribute('aria-expanded'), 'false');
	assert.equal(overlay.isConnected, true);
	assert.equal(page.dom.window.document.activeElement, toggle);

	page.type('Date', '2027-01-10', 'change');
	assert.equal(page.note(), outlineFixture.repeatNotes[0].text);
	page.type('Date', '2028-01-09', 'change');
	assert.equal(page.note(), null);
	page.type('Date', '2027-01-10', 'change');
	// Typed by hand it is the same, a retired one too; a number that is in no catalogue says nothing.
	page.type('Talk number (optional)', '99');
	assert.equal(page.history(), 'Planned here 27 Dec 2026');
	assert.match(page.note(), /^Outline 99 is also planned here for 27 Dec 2026/);
	page.type('Talk number (optional)', '777');
	assert.equal(page.history(), '');
	assert.equal(page.note(), null);
	assert.equal(page.field('Talk number (optional)').hasAttribute('aria-describedby'), false);
});

test('a new talk: the lists say when each brother last had a weekend duty, and the note under them does not repeat it', async (t) => {
	const { weekend } = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-recent-duties-v1.json', import.meta.url), 'utf8'));
	const rows = weekend.answer.candidates;
	let people = { candidates: rows, chairmen: rows, readers: rows };
	const page = await openTalks(t, () => json({ outlines: [] }), undefined, () => json(people));
	const open = async () => {
		page.button('Add talk').click();
		await waitFor(() => page.dialog()?.querySelector('option[value="p-ben"]'), 'the brothers');
	};
	const shown = () => [...page.dialog().querySelectorAll('p')].filter((p) => !p.closest('[hidden]')).map((p) => p.textContent);
	await open();
	const lists = [...page.dialog().querySelectorAll('select')].filter((select) => select.querySelector('option[value="p-ben"]'));
	assert.equal(lists.length, 3);
	// Nobody has the duty yet, so Fred's last one is said too.
	const text = { ...weekend.lines, 'p-fred': ['Last weekend duty: 5 Oct 2025'] };
	for (const select of lists) {
		assert.deepEqual(
			[...select.options].filter((option) => option.value).map((option) => option.textContent),
			rows.map(({ id, displayName }) => [displayName, text[id].join(' · ')].filter(Boolean).join(' — '))
		);
	}
	assert.equal(shown().filter((line) => line === weekend.help).length, 1);
	assert.deepEqual(shown().filter((line) => line.includes('Eli Echo')), ['Eli Echo — On the support roster this Sunday']);
	page.press('Cancel');

	// An older plugin sends no dates: the names alone, and nothing to explain.
	people = { candidates: [{ id: 'p-ben', displayName: 'Ben Beta' }], chairmen: [], readers: [] };
	await open();
	assert.equal(page.dialog().querySelector('option[value="p-ben"]').textContent, 'Ben Beta');
	assert.ok(!shown().includes(weekend.help));
});

test('a talk being edited does not count itself, the note stops no save, and the catalogue is read again each time', async (t) => {
	let saved = () => {};
	const page = await openTalks(t, () => json(outlineFixture.programme), () => new Promise((resolve) => { saved = () => resolve(json({ ok: true })); }));
	const reads = () => page.calls.filter((call) => call.route === 'public-talk-programme').length;
	page.button('Edit talk details').click();
	await waitFor(() => page.history() !== '', 'the outline of the talk');
	assert.equal(page.history(), 'Last given here 4 Oct 2026');
	assert.equal(page.note(), 'Outline 12 was given here on 4 Oct 2026 by Carlos Visitor. That is less than 26 weeks from this talk. You can still save it.');
	assert.equal(reads(), 1);
	// What is chosen from the list is kept as what is typed: a tap outside no longer closes the window.
	page.press('Choose from outline catalogue');
	page.choices()[0].click();
	const overlay = page.dom.window.document.querySelector('.clm-ops-dialog-overlay');
	overlay.dispatchEvent(new page.dom.window.MouseEvent('click', { bubbles: true }));
	assert.equal(overlay.isConnected, true);
	page.press('Choose from outline catalogue');
	page.press('Save changes');
	page.press('Confirm');
	await waitFor(() => page.calls.some((call) => call.method === 'PUT'), 'the talk to be saved');
	// Nothing is chosen while it saves: the window closes with what was sent.
	assert.deepEqual(page.choices().map((row) => row.disabled), [true, true]);
	assert.equal([...page.dialog().querySelectorAll('button')].find((b) => b.textContent === 'Choose from outline catalogue').disabled, true);
	saved();
	assert.equal(page.calls.find((call) => call.method === 'PUT').body.talkNumber, 12);
	await waitFor(() => page.dialog() === null && page.button('Edit talk details'), 'the talks again');
	page.button('Edit talk details').click();
	await waitFor(() => reads() === 2, 'the catalogue again');
});

test('without the catalogue the window says so, and the number and title are typed as before', async (t) => {
	const page = await openTalks(t, () => json({ code: 'clm_failed', message: 'Not now.' }, 500));
	page.button('Edit talk details').click();
	await waitFor(() => page.dialog()?.textContent.includes('The outline catalogue could not be loaded. You can still enter the talk number and title.'), 'what went wrong');
	assert.equal([...page.dialog().querySelectorAll('button')].find((b) => b.textContent === 'Choose from outline catalogue').hidden, true);
	assert.equal(page.field('Talk number (optional)').value, '12');
	assert.equal(page.history(), '');
	assert.equal(page.note(), null);
});

test('Admin More My report & Talk outlines, Field Service My report card, and Family emergency info under More', async (t) => {
	const calls = [];
	let emergencyState = structuredClone(emergencyFixture.response);
	let reportState = structuredClone(selfReportsFixture.overview);
	const harness = await mountShell(t, {
		scopes: ['schedule:read', 'assignments:self', 'field-service:read', 'field-service:write'],
		wpRole: 'clm_group_overseer',
		fetchHandler: async ({ route, method, query, body }) => {
			calls.push({ route, method, query, body });
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: ['schedule:read', 'assignments:self', 'field-service:read', 'field-service:write'],
					wpRole: 'clm_group_overseer',
					wpRoleLabel: 'Group Overseer',
					isAdministrator: false,
					participant: { participantId: 'part-self-1', displayName: 'Thabo Moyo' },
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'assignments') {
				return json({
					from: '2030-01-05',
					to: '2030-04-30',
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-07T08:30:00+02:00',
						from: '2030-01-05',
						to: '2030-04-30',
						today: '2030-01-07',
						weekStart: '2030-01-07',
						weekEnd: '2030-01-13',
						timezone: 'Africa/Johannesburg',
						revision: 'b'.repeat(64),
						counts: { today: 0, thisWeek: 0, upcoming: 0 },
						items: [],
					},
					selfService: {
						today: '2030-01-07',
						awayDates: true,
						noticeMinDays: 3,
						reasonMaxLength: 200,
						noticeTargets: {},
						notices: [],
						publicTalkOutlines: { enabled: true, approved: true },
					},
				});
			}
			if (route === 'reports' && method === 'GET') return json(reportState);
			if (route === 'reports' && method === 'PUT') {
				reportState = structuredClone(reportState);
				reportState.people[0].reports[1].report = {
					sharedInMinistry: body.sharedInMinistry,
					bibleStudies: body.bibleStudies,
					auxiliaryPioneer: body.auxiliaryPioneer,
					hours: body.hours,
					remarks: body.remarks || '',
					sentBy: 'you',
					locked: false,
				};
				return json(reportState);
			}
			if (route === 'my-public-talk-outlines' && method === 'GET') {
				return json({
					enabled: true,
					approved: true,
					outlines: [
						{ id: 'out-1', number: 1, title: 'Outline One', active: true },
						{ id: 'out-2', number: 2, title: 'Outline Two', active: true },
					],
					selected: ['out-1'],
					pending: null,
				});
			}
			if (route === 'my-public-talk-outlines' && method === 'POST') {
				return json({ pending: body.outlineIds });
			}
			if (route === 'field-service' && method === 'GET') {
				return json({
					month: 12,
					year: 2026,
					groups: [{ id: 1, name: 'Group 1' }],
					rows: [],
				});
			}
			if (route === 'self-emergency-info' && method === 'GET') return json(emergencyState);
			if (route === 'self-emergency-info' && method === 'PUT') {
				if (body.contactPhone === '409-conflict') {
					return json({ code: 'clm_stale_row', message: 'Someone else changed this. Refresh and try again.' }, 409);
				}
				emergencyState = {
					...emergencyState,
					updatedAt: '2030-01-08 12:00:00',
					payload: { ...emergencyState.payload, ...body },
				};
				return json(emergencyState);
			}
			return json({}, 404);
		},
	});

	await waitFor(() => harness.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'Overview rendered');
	assert.equal(harness.content.querySelector('.clm-overview-actions'), null, 'Overview has no static utility strip');

	// Open More -> For you and verify Talk outlines and My report.
	harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	const outlinesRow = () => harness.content.querySelector('[data-clm-more-target="outlines"]');
	const reportRow = () => harness.content.querySelector('[data-clm-more-target="my-report"]');
	await waitFor(() => outlinesRow() !== null && reportRow() !== null, 'More For you self-service rows shown');
	assert.equal(outlinesRow().querySelector('.clm-more-item-label').textContent, 'Talk outlines');
	assert.equal(reportRow().querySelector('.clm-more-item-label').textContent, 'My report');

	// Open Talk outlines from More and submit suggestion.
	outlinesRow().click();
	await waitFor(() => harness.dialogButton('Send to overseer') !== undefined, 'My talk outlines dialog opened');
	const boxes = [...harness.dom.window.document.querySelectorAll('.clm-admin-dialog input[type="checkbox"]')];
	boxes[1].checked = true;
	harness.dialogButton('Send to overseer').click();
	await waitFor(() => calls.some((c) => c.route === 'my-public-talk-outlines' && c.method === 'POST'), 'my-public-talk-outlines POST sent');
	const outlinePost = calls.find((c) => c.route === 'my-public-talk-outlines' && c.method === 'POST');
	assert.deepEqual(outlinePost.body.outlineIds, ['out-1', 'out-2']);
	harness.dialogButton('Close').click();

	// Open My report from More and submit an update.
	reportRow().click();
	await waitFor(() => harness.dom.window.document.querySelectorAll('.clm-admin-dialog .clm-report-form').length > 0, 'My report dialog rendered');
	const form = harness.dom.window.document.querySelectorAll('.clm-admin-dialog .clm-report-form')[1];
	const studiesInput = form.querySelector('input[type="number"]');
	studiesInput.value = '3';
	form.dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => calls.some((c) => c.route === 'reports' && c.method === 'PUT'), 'PUT /reports sent');
	harness.dialogButton('Close').click();

	// Navigate to ops:field-service: a report sent from its My report card reloads the month shown below
	// (the same month, not the whole section), and closing the dialog reloads nothing more.
	await harness.shell.showTab('ops:field-service');
	await waitFor(() => harness.content.textContent.includes('My report') && harness.button('Open my report') !== undefined, 'My report card shown inside Field service');
	const fsCountBeforeSave = calls.filter((c) => c.route === 'field-service' && c.method === 'GET').length;
	harness.button('Open my report').click();
	await waitFor(() => harness.dom.window.document.querySelectorAll('.clm-admin-dialog .clm-report-form').length > 0, 'My report dialog opened from Field service');
	const opsForm = harness.dom.window.document.querySelectorAll('.clm-admin-dialog .clm-report-form')[1];
	opsForm.querySelector('input[type="number"]').value = '4';
	const putCountBefore = calls.filter((c) => c.route === 'reports' && c.method === 'PUT').length;
	opsForm.dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => calls.filter((c) => c.route === 'reports' && c.method === 'PUT').length > putCountBefore, 'PUT /reports from Field service completed');
	await waitFor(() => calls.filter((c) => c.route === 'field-service' && c.method === 'GET').length > fsCountBeforeSave, 'field-service reloads its month once the report is sent');
	const fsReload = calls.filter((c) => c.route === 'field-service' && c.method === 'GET').at(-1);
	assert.equal(fsReload.query.month, '12', 'the reload asks for the month shown');
	assert.equal(fsReload.query.year, '2026');
	const fsCountAfterSave = calls.filter((c) => c.route === 'field-service' && c.method === 'GET').length;
	harness.dialogButton('Close').click();
	await new Promise((resolve) => setTimeout(resolve, 30));
	assert.equal(calls.filter((c) => c.route === 'field-service' && c.method === 'GET').length, fsCountAfterSave, 'closing the dialog reloads nothing');

	// Open More and verify Family emergency info save + 409 conflict handling.
	harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	const emergencyRow = () => harness.content.querySelector('[data-clm-more-target="emergency-info"]');
	await waitFor(() => emergencyRow() !== null, 'Emergency info shown under More');
	emergencyRow().click();
	await waitFor(() => harness.dialogButton('Save emergency info') !== undefined, 'Emergency info dialog opened');
	const emForm = harness.dom.window.document.querySelector('.clm-admin-dialog .clm-app-form');
	const emTel = emForm.querySelector('input[type="tel"]');
	emTel.value = '409-conflict';
	emForm.dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => calls.filter((c) => c.route === 'self-emergency-info' && c.method === 'GET').length >= 2, 'reloaded on 409 conflict');
	const emFormFresh = harness.dom.window.document.querySelector('.clm-admin-dialog .clm-app-form');
	const emTelFresh = emFormFresh.querySelector('input[type="tel"]');
	emTelFresh.value = '082 777 8888';
	emFormFresh.dispatchEvent(new harness.dom.window.Event('submit', { bubbles: true, cancelable: true }));
	await waitFor(() => calls.filter((c) => c.route === 'self-emergency-info' && c.method === 'PUT').length >= 2, 'PUT /self-emergency-info succeeded after conflict reload');
});

test('My public talk outlines says how many a search shows, and searches without saying so on an older ./core', async (t) => {
	for (const olderCore of [false, true]) {
		await t.test(olderCore ? 'older ./core' : 'current ./core', async (t) => {
			const scopes = ['schedule:read', 'assignments:self'];
			const harness = await mountShell(t, {
				scopes,
				olderCore,
				fetchHandler: async ({ route }) => {
					if (route === 'me') return json({ deviceId, mode: 'admin', scopes, wpRole: 'clm_coordinator', wpRoleLabel: 'Coordinator', isAdministrator: false, participant: { participantId: 'part-self-1', displayName: 'Thabo Moyo' } });
					if (route === 'assignments') {
						return json({
							from: '2030-01-05',
							to: '2030-04-30',
							overview: { contractVersion: 1, generatedAt: '2030-01-07T08:30:00+02:00', from: '2030-01-05', to: '2030-04-30', today: '2030-01-07', weekStart: '2030-01-07', weekEnd: '2030-01-13', timezone: 'Africa/Johannesburg', revision: 'b'.repeat(64), counts: { today: 0, thisWeek: 0, upcoming: 0 }, items: [] },
							selfService: { today: '2030-01-07', awayDates: false, noticeMinDays: 3, reasonMaxLength: 200, noticeTargets: {}, notices: [], publicTalkOutlines: { enabled: true, approved: true } },
						});
					}
					if (route === 'my-public-talk-outlines') {
						return json({ enabled: true, approved: true, outlines: [{ id: 'out-1', number: 1, title: 'Outline One', active: true }, { id: 'out-2', number: 2, title: 'Outline Two', active: true }], selected: [], pending: null });
					}
					return json({}, 404);
				},
			});
			const doc = harness.dom.window.document;
			doc.querySelector('[data-clm-admin-view="slot:more"]').click();
			const row = () => harness.content.querySelector('[data-clm-more-target="outlines"]')
				|| [...harness.content.querySelectorAll('button')].find((button) => /talk outlines/i.test(button.textContent));
			await waitFor(() => row(), 'Talk outlines on More');
			row().click();
			await waitFor(() => harness.dialogButton('Send to overseer') !== undefined, 'the outlines');
			const dialog = doc.querySelector('.clm-admin-dialog');
			const search = dialog.querySelector('input[type="search"]');
			const status = dialog.querySelector('p.clm-sr-only[role="status"]');
			assert.equal(status === null, olderCore);
			t.mock.timers.enable({ apis: ['setTimeout'] });
			for (const [typed, rows, said] of [['two', 1, '1 outline matches.'], ['zzz', 0, 'No outlines match.'], ['', 2, '2 outlines shown.']]) {
				search.value = typed;
				search.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
				t.mock.timers.tick(275);
				assert.equal([...dialog.querySelectorAll('input[type="checkbox"]')].filter((box) => !box.closest('label').hidden).length, rows);
				if (status) assert.equal(status.textContent, said);
			}
			assert.doesNotMatch(dialog.textContent, /No outlines match/, 'no new words in sight');
			t.mock.timers.reset();
			harness.dialogButton('Close').click();
			if (status) assert.equal(status.textContent, '');
		});
	}
});

test('Admin More hides Talk outlines when publicTalkOutlines is disabled or unapproved', async (t) => {
	const harness = await mountShell(t, {
		scopes: ['schedule:read', 'assignments:self'],
		wpRole: 'clm_group_overseer',
		fetchHandler: async ({ route }) => {
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes: ['schedule:read', 'assignments:self'],
					wpRole: 'clm_group_overseer',
					wpRoleLabel: 'Group Overseer',
					isAdministrator: false,
					participant: { participantId: 'part-self-1', displayName: 'Thabo Moyo' },
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'assignments') {
				return json({
					from: '2030-01-05',
					to: '2030-04-30',
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-07T08:30:00+02:00',
						from: '2030-01-05',
						to: '2030-04-30',
						today: '2030-01-07',
						weekStart: '2030-01-07',
						weekEnd: '2030-01-13',
						timezone: 'Africa/Johannesburg',
						revision: 'b'.repeat(64),
						counts: { today: 0, thisWeek: 0, upcoming: 0 },
						items: [],
					},
					selfService: {
						today: '2030-01-07',
						awayDates: false,
						noticeMinDays: 3,
						reasonMaxLength: 200,
						noticeTargets: {},
						notices: [],
						publicTalkOutlines: { enabled: true, approved: false },
					},
				});
			}
			return json({}, 404);
		},
	});
	await waitFor(() => harness.content.querySelector('[data-clm-overview-part="own-week"]') !== null, 'Overview rendered');
	harness.dom.window.document.querySelector('[data-clm-admin-view="slot:more"]').click();
	await waitFor(() => harness.content.querySelector('[data-clm-more-target="my-report"]') !== null, 'More My report row shown');
	assert.equal(harness.content.querySelector('[data-clm-more-target="outlines"]'), null, 'Talk outlines hidden for non-approved speaker');
});
