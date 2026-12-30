// Node-native JSDOM tests for the review of the administrator web app's Public talks
// programme, My report and Family emergency info (PRs #447-#450, lane w3): what each
// dialog sends, the two-tap rule, the saving mark, the PDF dialogs' kept file, the privacy
// cover and the section switchers, and the shell's My report, emergency and teardown paths.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import {
	renderOpsSection,
	talkImportProblems,
	validateOutlineDraft,
	validateVisitingSpeakerDraft,
} from '../assets/admin-web-ops.mjs';
import { formatWordPressUtcTime } from '../assets/participant-web-core-v1.mjs';
import { countRequests } from './support/open-requests.mjs';

const origin = 'https://example.test';
const deviceId = 'admin-review-w3-device';
const PDF_BYTES = new TextEncoder().encode('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n');
const STYLES = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');
const emergencyFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-self-emergency-info-v1.json', import.meta.url),
	'utf8'
));
const selfReportsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-self-reports-v1.json', import.meta.url),
	'utf8'
));
const inboxFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-inbox-v1.json', import.meta.url),
	'utf8'
)).inbox;

const settle = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

/** A promise the test settles itself, to hold a request in flight. */
function deferred() {
	let resolve;
	let reject;
	const promise = new Promise((yes, no) => {
		resolve = yes;
		reject = no;
	});
	return { promise, resolve, reject };
}

/** Swap browser globals in; the answer puts the old ones back. */
function useGlobals(globals) {
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	return () => {
		for (const [name, descriptor] of previous) {
			if (descriptor === null) delete globalThis[name];
			else Object.defineProperty(globalThis, name, descriptor);
		}
	};
}

/** Count the document's keydown listeners as they are added and removed. */
function trackKeydownListeners(doc) {
	const live = new Set();
	const add = doc.addEventListener.bind(doc);
	const remove = doc.removeEventListener.bind(doc);
	doc.addEventListener = (type, listener, options) => {
		if (type === 'keydown') live.add(listener);
		return add(type, listener, options);
	};
	doc.removeEventListener = (type, listener, options) => {
		if (type === 'keydown') live.delete(listener);
		return remove(type, listener, options);
	};
	return live;
}

function programmeFixture() {
	return {
		suggestionsEnabled: true,
		outlines: [
			{ id: 'out-1', number: 1, title: 'How Well Do You Know God?', active: true },
			{ id: 'out-2', number: 2, title: 'Is It Later Than You Think?', active: true },
			{ id: 'out-15', number: 15, title: 'Retired Talk', active: false },
			{ id: 'out-16', number: 16, title: 'Another Retired Talk', active: false },
		],
		speakers: [
			{ id: 'spk-1', name: 'Elder One', active: true, elder: true, ministerialServant: false, approved: true, outlineIds: ['out-1', 'out-15'] },
			{ id: 'spk-2', name: 'Servant Two', active: true, elder: false, ministerialServant: true, approved: false, outlineIds: [] },
			{ id: 'spk-gone', name: 'Former Elder', active: false, elder: true, ministerialServant: false, approved: true, outlineIds: ['out-2'] },
		],
		visitingSpeakers: [
			{ id: 'vis-1', name: 'Visitor One', congregation: 'North', contact: '082 000 1111', active: true, outlineIds: ['out-16'] },
		],
		suggestions: [
			{ id: 'sug-1', participantId: 'spk-1', name: 'Elder One', outlineIds: ['out-1', 'out-2'], currentOutlineIds: ['out-1'] },
		],
		awayTalks: [
			{
				id: 'away-retired',
				date: '2030-12-13',
				participantId: 'spk-1',
				speakerName: 'Elder One',
				outlineId: 'out-15',
				talkNumber: 15,
				title: 'Retired Talk',
				customOutline: false,
				destination: 'West Cong',
				notes: '',
				rowVersion: 3,
			},
			{
				id: 'away-later',
				date: '2030-12-20',
				participantId: 'spk-1',
				speakerName: 'Elder One',
				outlineId: null,
				talkNumber: null,
				title: '',
				customOutline: false,
				destination: 'East Cong',
				notes: '',
				rowVersion: 1,
			},
		],
	};
}

/**
 * Render the ops Public talks section on its own, as the shell does, with a fake WordPress.
 * handler({method, path, options}) answers what it knows (a value, or a promise of one);
 * GET /schedule and GET /public-talk-programme have stock answers.
 */
async function mountTalks(t, { handler = () => undefined, programme = programmeFixture(), share } = {}) {
	const dom = new JSDOM('<!doctype html><main class="clm-participant-shell"><div id="host"></div></main>', { url: `${origin}/clm/app/` });
	const shared = [];
	const restore = useGlobals({
		window: dom.window,
		document: dom.window.document,
		navigator: {
			canShare: () => true,
			share: share || (async (payload) => { shared.push(payload); }),
		},
	});
	t.after(() => {
		dom.window.document.body.replaceChildren();
		restore();
		dom.window.close();
	});
	const calls = [];
	const pdfCalls = [];
	const messages = [];
	const request = async (method, path, options = {}) => {
		calls.push({ method, path, body: options.body ?? null, query: options.query ?? null });
		const answer = await handler({ method, path, options });
		if (answer !== undefined) return answer;
		if (method === 'GET' && path === '/schedule') return { from: '2030-01-12', to: '2030-04-12', today: '2030-01-12', publicTalks: [] };
		if (method === 'GET' && path === '/public-talk-programme') return structuredClone(programme);
		return { ok: true };
	};
	const requestPdf = async (path, options = {}) => {
		pdfCalls.push({ path, query: options.query ?? null });
		const answer = await handler({ method: 'PDF', path, options });
		if (answer !== undefined) return answer;
		return { bytes: new Uint8Array(PDF_BYTES), filename: 'clm-public-talks-2030-01.pdf' };
	};
	const doc = dom.window.document;
	const host = doc.querySelector('#host');
	await renderOpsSection('talk-details', host, {
		scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
		profile: {},
		request,
		requestPdf,
		helpers: { showMessage: (text, kind) => messages.push({ text, kind }) },
	});
	const visible = (node) => !node.closest('[hidden]') && !node.hidden;
	const harness = {
		dom,
		doc,
		host,
		calls,
		pdfCalls,
		shared,
		messages,
		button: (text) => [...host.querySelectorAll('button')].find((b) => b.textContent === text && visible(b)),
		dialog: () => doc.querySelector('.clm-ops-dialog-overlay'),
		dialogButton: (text) => [...doc.querySelectorAll('.clm-ops-dialog button')].find((b) => b.textContent === text && visible(b)),
		dialogText: () => doc.querySelector('.clm-ops-dialog')?.textContent ?? '',
		writes: () => calls.filter((call) => call.method !== 'GET'),
		async openView(label, readyText) {
			harness.button(label).click();
			await waitFor(() => host.textContent.includes(readyText), `the ${label} view`);
		},
	};
	return harness;
}

function setValue(input, value) {
	input.value = value;
	input.dispatchEvent(new input.ownerDocument.defaultView.Event('input', { bubbles: true }));
	input.dispatchEvent(new input.ownerDocument.defaultView.Event('change', { bubbles: true }));
}

/* ------------------------------------------------------------------ */
/* Public talks programme (ops module)                                 */
/* ------------------------------------------------------------------ */

test('K15: editing an away talk keeps its retired outline, and one to be announced, as they are', async (t) => {
	const harness = await mountTalks(t);
	await harness.openView('Away talks', 'West Cong');
	harness.button('All').click();
	await waitFor(() => harness.host.textContent.includes('East Cong'), 'every away talk');

	const editButtons = () => [...harness.host.querySelectorAll('button')].filter((b) => b.textContent === 'Edit');
	editButtons()[0].click();
	const select = harness.doc.querySelectorAll('.clm-ops-dialog select')[1];
	// The retired outline the talk has is offered, marked, and chosen; the other retired one is not.
	assert.equal(select.value, 'out-15');
	assert.equal(select.selectedOptions[0].textContent, '15. Retired Talk (retired)');
	assert.equal([...select.options].some((o) => o.value === 'out-16'), false);
	assert.deepEqual([...select.options].slice(0, 2).map((o) => o.textContent), ['To be announced', 'Custom talk title']);
	// Only the congregation changes.
	setValue(harness.doc.querySelectorAll('.clm-ops-dialog input[type="text"]')[1], 'South Cong');
	harness.dialogButton('Save away talk').click();
	assert.equal(harness.writes().length, 0, 'the first tap only arms Save');
	harness.dialogButton('Confirm save').click();
	await waitFor(() => harness.writes().length === 1, 'the away talk saved');
	assert.deepEqual(harness.writes()[0], {
		method: 'PUT',
		path: '/public-talk-away/away-retired',
		query: null,
		body: {
			date: '2030-12-13',
			participantId: 'spk-1',
			outlineId: 'out-15',
			customOutline: false,
			customTitle: null,
			title: '',
			destination: 'South Cong',
			notes: '',
			expectedVersion: 3,
		},
	});

	// An away talk with no outline yet opens on "To be announced" and saves as it is, without a title.
	await waitFor(() => harness.dialog() === null && editButtons().length === 2, 'the list again');
	harness.button('All').click();
	await waitFor(() => editButtons().length === 2, 'every away talk again');
	editButtons()[1].click();
	const laterSelect = harness.doc.querySelectorAll('.clm-ops-dialog select')[1];
	assert.equal(laterSelect.value, '__later__');
	harness.dialogButton('Save away talk').click();
	harness.dialogButton('Confirm save').click();
	await waitFor(() => harness.writes().length === 2, 'the second away talk saved');
	assert.equal(harness.writes()[1].body.outlineId, null);
	assert.equal(harness.writes()[1].body.customOutline, false);
	assert.equal(harness.writes()[1].body.title, '');

	// With nothing chosen in the outline select, nothing is sent.
	await waitFor(() => harness.dialog() === null, 'the dialog closed');
	harness.button('Add away talk').click();
	const addSelects = harness.doc.querySelectorAll('.clm-ops-dialog select');
	addSelects[0].value = 'spk-2';
	addSelects[1].value = 'no-such-outline';
	setValue(harness.doc.querySelectorAll('.clm-ops-dialog input[type="text"]')[1], 'North Cong');
	harness.dialogButton('Add away talk').click();
	harness.dialogButton('Confirm add').click();
	assert.ok(harness.dialogText().includes('Choose an outline, a custom title, or To be announced.'));
	assert.equal(harness.writes().length, 2);
});

test('K18: Edit outlines sends only the outlines; approval is shown and stays in WordPress', async (t) => {
	const harness = await mountTalks(t);
	await harness.openView('Programme', 'Local speakers');
	assert.ok(harness.host.textContent.includes('Approved public speaker · 2 outlines'));
	assert.ok(harness.host.textContent.includes('Not approved yet · 0 outlines'));
	assert.ok(harness.host.textContent.includes('Left or inactive · 1 outline'));
	assert.equal(harness.button('Edit speaker'), undefined);

	harness.button('Edit outlines').click();
	const dialog = harness.doc.querySelector('.clm-ops-dialog');
	assert.equal(
		dialog.querySelectorAll('input[type="checkbox"]').length,
		dialog.querySelectorAll('.clm-talk-outline-item input[type="checkbox"]').length,
		'no approval checkbox'
	);
	assert.ok(dialog.textContent.includes('Approved public speaker'));
	assert.ok(dialog.textContent.includes('Approval as a public speaker is set in WordPress.'));
	// The focus goes to the outline search, not to anything that changes approval.
	assert.equal(harness.doc.activeElement, dialog.querySelector('input[type="search"]'));
	const boxes = [...dialog.querySelectorAll('.clm-talk-outline-item input')];
	boxes.find((box) => box.parentElement.textContent.includes('2. Is It Later')).click();
	harness.dialogButton('Save outlines').click();
	harness.dialogButton('Confirm save').click();
	await waitFor(() => harness.writes().length === 1, 'the outlines saved');
	assert.equal(harness.writes()[0].path, '/public-talk-speakers/spk-1');
	assert.deepEqual(Object.keys(harness.writes()[0].body), ['outlineIds']);
	assert.deepEqual([...harness.writes()[0].body.outlineIds].sort(), ['out-1', 'out-15', 'out-2']);
});

test('K18/K31: a brother who has left keeps only his outlines, which can only be taken away', async (t) => {
	const harness = await mountTalks(t);
	await harness.openView('Programme', 'Local speakers');
	[...harness.host.querySelectorAll('button')].filter((b) => b.textContent === 'Edit outlines')[2].click();
	const dialog = harness.doc.querySelector('.clm-ops-dialog');
	assert.ok(dialog.textContent.includes('Left or inactive: his outlines can only be taken away all together.'));
	const rows = [...dialog.querySelectorAll('.clm-talk-outline-item')];
	assert.deepEqual(rows.map((row) => row.textContent.trim()), ['2. Is It Later Than You Think?']);
	// Saving him with an outline would be refused (409 participant_inactive): it is not sent.
	harness.dialogButton('Save outlines').click();
	harness.dialogButton('Confirm save').click();
	assert.equal(harness.writes().length, 0);
	assert.ok(harness.dialogText().includes('Untick them all to save.'));
	rows[0].querySelector('input').click();
	harness.dialogButton('Save outlines').click();
	harness.dialogButton('Confirm save').click();
	await waitFor(() => harness.writes().length === 1, 'the emptied list saved');
	assert.deepEqual(harness.writes()[0].body, { outlineIds: [] });
});

test('K31: outline pickers leave out retired outlines a speaker does not have, and mark the ones he has', async (t) => {
	const harness = await mountTalks(t);
	await harness.openView('Programme', 'Visiting speakers');
	// Elder One has the retired No. 15, not the retired No. 16.
	harness.button('Edit outlines').click();
	let labels = [...harness.doc.querySelectorAll('.clm-ops-dialog .clm-talk-outline-item')].map((row) => row.textContent.trim());
	assert.deepEqual(labels, ['1. How Well Do You Know God?', '2. Is It Later Than You Think?', '15. Retired Talk (retired)']);
	harness.dialogButton('Cancel').click();

	// The visiting speaker has No. 16; a new one sees only active outlines.
	[...harness.host.querySelectorAll('button')].find((b) => b.textContent === 'Edit' && b.parentElement.textContent.includes('Visitor One')).click();
	labels = [...harness.doc.querySelectorAll('.clm-ops-dialog .clm-talk-outline-item')].map((row) => row.textContent.trim());
	assert.deepEqual(labels, ['1. How Well Do You Know God?', '2. Is It Later Than You Think?', '16. Another Retired Talk (retired)']);
	harness.dialogButton('Cancel').click();
	harness.button('Add visiting speaker').click();
	labels = [...harness.doc.querySelectorAll('.clm-ops-dialog .clm-talk-outline-item')].map((row) => row.textContent.trim());
	assert.deepEqual(labels, ['1. How Well Do You Know God?', '2. Is It Later Than You Think?']);
	harness.dialogButton('Cancel').click();
	// The catalogue says "(retired)" as the pickers do.
	assert.ok(harness.host.textContent.includes('15. Retired Talk (retired)'));
});

test('K31: the visiting speaker and outline dialogs check what WordPress checks', async (t) => {
	assert.equal(validateVisitingSpeakerDraft('', 'North', ''), 'Enter the visiting speaker’s name.');
	assert.equal(validateVisitingSpeakerDraft('Sam', ' ', ''), 'Enter the speaker’s congregation.');
	assert.equal(validateVisitingSpeakerDraft('x'.repeat(121), 'North', ''), 'The speaker’s name can be up to 120 characters.');
	assert.equal(validateVisitingSpeakerDraft('Sam', 'x'.repeat(121), ''), 'The congregation can be up to 120 characters.');
	assert.equal(validateVisitingSpeakerDraft('Sam', 'North', 'x'.repeat(191)), 'Contact details can be up to 190 characters.');
	// Characters, not UTF-16 units, as WordPress counts them.
	assert.equal(validateVisitingSpeakerDraft('\u{1F600}'.repeat(120), 'North', ''), null);
	assert.equal(validateOutlineDraft('1000', 'Title').error, 'Enter an outline number from 1 to 999.');
	assert.equal(validateOutlineDraft('0', 'Title').error, 'Enter an outline number from 1 to 999.');
	assert.equal(validateOutlineDraft('12', ' ').error, 'Enter the outline title.');
	assert.equal(validateOutlineDraft('12', 'x'.repeat(201)).error, 'The outline title can be up to 200 characters.');
	assert.deepEqual(validateOutlineDraft(' 12 ', ' A Title '), { error: null, number: 12, title: 'A Title' });

	const harness = await mountTalks(t);
	await harness.openView('Programme', 'Visiting speakers');
	harness.button('Add visiting speaker').click();
	const [nameInput, congregationInput, contactInput] = harness.doc.querySelectorAll('.clm-ops-dialog input[type="text"]');
	assert.equal(nameInput.maxLength, 120);
	assert.equal(congregationInput.maxLength, 120);
	assert.equal(contactInput.maxLength, 190);
	setValue(nameInput, 'Sam Visitor');
	harness.dialogButton('Add visiting speaker').click();
	harness.dialogButton('Confirm add').click();
	assert.ok(harness.dialogText().includes('Enter the speaker’s congregation.'));
	assert.equal(harness.writes().length, 0, 'WordPress would refuse it: nothing is sent');
	harness.dialogButton('Cancel').click();

	harness.button('Add outline').click();
	const [numberInput, titleInput] = harness.doc.querySelectorAll('.clm-ops-dialog input');
	assert.equal(titleInput.maxLength, 200);
	setValue(numberInput, '1000');
	setValue(titleInput, 'A Title');
	harness.dialogButton('Save outline').click();
	harness.dialogButton('Confirm save').click();
	assert.ok(harness.dialogText().includes('Enter an outline number from 1 to 999.'));
	assert.equal(harness.writes().length, 0);
});

test('K20: CSV import shows the real header, names the lines that are not ready, and offers Import only when WordPress takes it', async (t) => {
	const preview = {
		mode: 'preview',
		ready: 2,
		blocked: 2,
		rows: [
			{ line: 2, errors: [], status: 'ready' },
			{ line: 3, errors: ['No publisher matches "J Smith".'], status: 'error' },
			{ line: 4, errors: [], status: 'ready' },
			{ line: 7, errors: ['This congregation already has a talk on that date.'], status: 'error' },
		],
	};
	const harness = await mountTalks(t, {
		handler: ({ method, path, options }) => {
			if (method === 'POST' && path === '/public-talk-import' && options.body.mode === 'preview') return { ...preview, conflictPolicy: options.body.conflictPolicy };
			return undefined;
		},
	});
	assert.deepEqual(talkImportProblems(preview), [
		'Line 3: No publisher matches "J Smith".',
		'Line 7: This congregation already has a talk on that date.',
	]);
	assert.deepEqual(talkImportProblems({ rows: [{ line: 2, status: 'ready' }, null] }), []);

	await harness.openView('Programme', 'Local speakers');
	harness.button('Import CSV').click();
	const csv = harness.doc.querySelector('.clm-ops-dialog textarea');
	const header = 'type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader';
	assert.equal(csv.placeholder, header);
	assert.ok(harness.dialogText().includes(`The first line must be: ${header}.`));
	setValue(csv, `${header}\nlocal,2030-02-09,Elder One,,1,,,,,`);
	const policy = harness.doc.querySelector('.clm-ops-dialog select');
	assert.equal(policy.value, 'skip');
	harness.dialogButton('Preview import').click();
	await waitFor(() => harness.dialogText().includes('Ready: 2 · Blocked: 2'), 'the check');
	const lines = [...harness.doc.querySelectorAll('.clm-ops-dialog li')].map((li) => li.textContent);
	assert.deepEqual(lines, [
		'Line 3: No publisher matches "J Smith".',
		'Line 7: This congregation already has a talk on that date.',
	]);
	assert.ok(harness.dialogButton('Import ready rows'), 'Skip imports the ready rows');

	// Under "Reject if any row fails" WordPress refuses the import (409 import_blocked): not offered.
	policy.value = 'reject';
	policy.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	assert.equal(harness.dialogButton('Import ready rows'), undefined);
	assert.ok(harness.dialogText().includes('With Reject if any row fails, nothing is imported while a line is not ready.'));
	policy.value = 'skip';
	policy.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	assert.ok(harness.dialogButton('Import ready rows'));
	// A changed file is checked again before it can be imported.
	setValue(csv, `${header}\nlocal,2030-02-16,Elder One,,1,,,,,`);
	assert.equal(harness.dialogButton('Import ready rows'), undefined);
});

test('K20: an import that leaves lines out keeps the dialog open and names them', async (t) => {
	const harness = await mountTalks(t, {
		handler: ({ method, path, options }) => {
			if (method !== 'POST' || path !== '/public-talk-import') return undefined;
			if (options.body.mode === 'preview') {
				return { mode: 'preview', ready: 2, blocked: 1, rows: [{ line: 2, errors: [], status: 'ready' }, { line: 3, errors: [], status: 'ready' }, { line: 4, errors: ['Choose a valid date.'], status: 'error' }] };
			}
			return {
				mode: 'commit',
				saved: 1,
				blocked: 2,
				rows: [
					{ line: 2, errors: [], status: 'ready' },
					{ line: 3, errors: ['That brother already has a part that weekend.'], status: 'error' },
					{ line: 4, errors: ['Choose a valid date.'], status: 'error' },
				],
			};
		},
	});
	await harness.openView('Programme', 'Local speakers');
	harness.button('Import CSV').click();
	setValue(harness.doc.querySelector('.clm-ops-dialog textarea'), 'type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader\nlocal,2030-02-09,Elder One,,1,,,,,');
	harness.dialogButton('Preview import').click();
	await waitFor(() => harness.dialogButton('Import ready rows') !== undefined, 'the check');
	harness.dialogButton('Import ready rows').click();
	harness.dialogButton('Confirm import').click();
	await waitFor(() => harness.dialogText().includes('These lines were not imported:'), 'the import');
	assert.ok(harness.dialog(), 'the dialog stays open');
	assert.deepEqual([...harness.doc.querySelectorAll('.clm-ops-dialog li')].map((li) => li.textContent), [
		'Line 3: That brother already has a part that weekend.',
		'Line 4: Choose a valid date.',
	]);
	assert.ok(harness.dialogText().includes('Imported 1 public talk(s).'));
	assert.equal(harness.dialogButton('Import ready rows'), undefined, 'the same file is not imported twice');
	assert.ok(harness.dialogButton('Close'));
	assert.equal(harness.dialog().hasAttribute('data-clm-saving'), false);
	// The programme behind it is read again, as some talks were saved.
	await waitFor(() => harness.calls.filter((call) => call.path === '/public-talk-programme').length === 2, 'the programme read again');
});

test('K21: every new Public talks change takes a second tap', async (t) => {
	let reviewGate = null;
	const harness = await mountTalks(t, {
		handler: ({ method, path, options }) => {
			if (method === 'POST' && path === '/public-talk-outline-suggestions/sug-1/review') return reviewGate ? reviewGate.promise : undefined;
			if (method === 'POST' && path === '/public-talk-auto-fill/preview') {
				return { preview: { proposals: [{ date: '2030-01-26', participantName: 'Elder One', outlineNumber: 1, title: 'How Well Do You Know God?' }], kept: [], unfilled: [] } };
			}
			if (method === 'POST' && path === '/public-talk-import' && options.body.mode === 'preview') {
				return { mode: 'preview', ready: 1, blocked: 0, rows: [{ line: 2, errors: [], status: 'ready' }] };
			}
			return undefined;
		},
	});
	const writesTo = (path) => harness.writes().filter((call) => call.path === path);
	const programmeReads = () => harness.calls.filter((call) => call.method === 'GET' && call.path === '/public-talk-programme').length;
	// Each change reads the programme again and draws it anew: wait for that before the next tap.
	const programmeShown = (reads, what) => waitFor(
		() => programmeReads() === reads && harness.host.textContent.includes('Local speakers') && !harness.host.textContent.includes('Loading public talk programme'),
		what
	);
	await harness.openView('Programme', 'Speaker outline suggestions');
	await programmeShown(1, 'the programme');

	// The suggestions setting.
	assert.ok(harness.host.textContent.includes('On: approved local speakers can suggest updates to their prepared outlines from More, Talk outlines.'));
	harness.button('Turn off suggestions').click();
	assert.equal(harness.writes().length, 0, 'one tap sends nothing');
	harness.button('Confirm turn off').click();
	await waitFor(() => harness.writes().length === 1, 'the setting saved');
	assert.deepEqual(harness.writes()[0], { method: 'PUT', path: '/public-talk-outline-suggestions/setting', query: null, body: { enabled: false } });

	// Accept and Reject arm first; while a review is on its way neither can be used.
	await programmeShown(2, 'the programme after the setting');
	reviewGate = deferred();
	const accept = harness.button('Accept');
	const reject = harness.button('Reject');
	reject.click();
	assert.equal(reject.textContent, 'Confirm reject');
	accept.click();
	assert.equal(accept.textContent, 'Confirm accept');
	assert.equal(writesTo('/public-talk-outline-suggestions/sug-1/review').length, 0, 'one tap on each sends nothing');
	accept.click();
	await waitFor(() => writesTo('/public-talk-outline-suggestions/sug-1/review').length === 1, 'the review sent');
	assert.deepEqual(writesTo('/public-talk-outline-suggestions/sug-1/review')[0].body, { decision: 'accept' });
	assert.equal(accept.disabled, true);
	assert.equal(reject.disabled, true);
	assert.equal(reject.textContent, 'Reject', 'Reject is no longer armed');
	reviewGate.resolve({ ok: true });

	// Apply proposals.
	await programmeShown(3, 'the programme after the review');
	harness.button('Auto-fill talks').click();
	harness.dialogButton('Preview auto-fill').click();
	await waitFor(() => harness.dialogButton('Apply proposals') !== undefined, 'the auto-fill preview');
	harness.dialogButton('Apply proposals').click();
	assert.equal(writesTo('/public-talk-auto-fill/apply').length, 0, 'one tap on Apply sends nothing');
	harness.dialogButton('Confirm apply').click();
	await waitFor(() => writesTo('/public-talk-auto-fill/apply').length === 1, 'the plan applied');

	// Import ready rows.
	await programmeShown(4, 'the programme after auto-fill');
	harness.button('Import CSV').click();
	setValue(harness.doc.querySelector('.clm-ops-dialog textarea'), 'type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader\nlocal,2030-02-09,Elder One,,1,,,,,');
	harness.dialogButton('Preview import').click();
	await waitFor(() => harness.dialogButton('Import ready rows') !== undefined, 'the check');
	harness.dialogButton('Import ready rows').click();
	assert.equal(writesTo('/public-talk-import').filter((call) => call.body.mode === 'commit').length, 0, 'one tap on Import sends nothing');
	harness.dialogButton('Confirm import').click();
	await waitFor(() => writesTo('/public-talk-import').some((call) => call.body.mode === 'commit'), 'the import');

	// Save outline.
	await programmeShown(5, 'the programme after the import');
	harness.button('Add outline').click();
	const [numberInput, titleInput] = harness.doc.querySelectorAll('.clm-ops-dialog input');
	setValue(numberInput, '42');
	setValue(titleInput, 'A New Outline');
	harness.dialogButton('Save outline').click();
	assert.equal(writesTo('/public-talk-outlines').length, 0, 'one tap on Save outline sends nothing');
	harness.dialogButton('Confirm save').click();
	await waitFor(() => writesTo('/public-talk-outlines').length === 1, 'the outline saved');
	assert.deepEqual(writesTo('/public-talk-outlines')[0].body, { number: 42, title: 'A New Outline' });

	// Add visiting speaker.
	await programmeShown(6, 'the programme after the outline');
	harness.button('Add visiting speaker').click();
	const [nameInput, congregationInput] = harness.doc.querySelectorAll('.clm-ops-dialog input[type="text"]');
	setValue(nameInput, 'Sam Visitor');
	setValue(congregationInput, 'South');
	harness.dialogButton('Add visiting speaker').click();
	assert.equal(writesTo('/public-talk-visiting-speakers').length, 0, 'one tap on Add visiting speaker sends nothing');
	harness.dialogButton('Confirm add').click();
	await waitFor(() => writesTo('/public-talk-visiting-speakers').length === 1, 'the visiting speaker saved');
});

test('K35: a programme dialog marks itself saving and locks Cancel until WordPress answers', async (t) => {
	const held = deferred();
	const harness = await mountTalks(t, {
		handler: ({ method, path }) => (method === 'POST' && path === '/public-talk-away' ? held.promise : undefined),
	});
	await harness.openView('Away talks', 'West Cong');
	harness.button('Add away talk').click();
	const selects = harness.doc.querySelectorAll('.clm-ops-dialog select');
	selects[0].value = 'spk-1';
	selects[1].value = 'out-1';
	setValue(harness.doc.querySelectorAll('.clm-ops-dialog input[type="text"]')[1], 'South Cong');
	harness.dialogButton('Add away talk').click();
	harness.dialogButton('Confirm add').click();
	await waitFor(() => harness.writes().length === 1, 'the save on its way');
	const overlay = harness.dialog();
	assert.equal(overlay.hasAttribute('data-clm-saving'), true);
	assert.equal(harness.dialogButton('Cancel').disabled, true);
	// Escape waits too.
	harness.doc.dispatchEvent(new harness.dom.window.KeyboardEvent('keydown', { key: 'Escape' }));
	assert.equal(harness.dialog(), overlay);

	held.reject(Object.assign(new Error('This brother already has a part that weekend.'), { status: 409, code: 'clm_local_duty_conflict' }));
	await waitFor(() => !overlay.hasAttribute('data-clm-saving'), 'the refusal');
	assert.equal(harness.dialog(), overlay, 'the dialog stays to say why');
	assert.ok(harness.dialogText().includes('This brother already has a part that weekend. (status 409, clm_local_duty_conflict)'));
	assert.equal(harness.dialogButton('Cancel').disabled, false);
});

test('A programme that could not be loaded offers Try again, which loads it again', async (t) => {
	let offline = true;
	const harness = await mountTalks(t, {
		handler: ({ method, path }) => {
			if (method === 'GET' && path === '/public-talk-programme' && offline) {
				throw Object.assign(new TypeError('This device is offline or could not reach WordPress.'), { code: 'local_network_unavailable' });
			}
			return undefined;
		},
	});
	const reads = () => harness.calls.filter((call) => call.method === 'GET' && call.path === '/public-talk-programme').length;
	harness.button('Programme').click();
	await waitFor(() => harness.button('Try again') !== undefined, 'the load that failed');
	assert.ok(harness.host.textContent.includes('This device is offline or could not reach WordPress.'));
	// A tap on the view already chosen does nothing, and the view's Refresh comes only with the programme.
	harness.button('Programme').click();
	assert.equal(reads(), 1);
	assert.equal(harness.button('Refresh'), undefined);

	offline = false;
	harness.button('Try again').click();
	await waitFor(() => harness.host.textContent.includes('Local speakers'), 'the programme');
	assert.equal(reads(), 2);
	assert.equal(harness.button('Try again'), undefined);
});

test('K13: a PDF kept for a second tap, or still on its way, is dropped when the months or dates change', async (t) => {
	let refuseNext = true;
	let pdfGate = null;
	const sharedFiles = [];
	const harness = await mountTalks(t, {
		share: async (payload) => {
			if (refuseNext) {
				// The PDF took a moment: the browser wants a fresh tap before it opens the share sheet.
				refuseNext = false;
				throw Object.assign(new Error('The request is not allowed.'), { name: 'NotAllowedError' });
			}
			sharedFiles.push(payload.files[0].name);
		},
		handler: async ({ method, path, options }) => {
			if (method !== 'PDF') return undefined;
			if (pdfGate) await pdfGate.promise;
			if (path === '/public-talks/schedule-pdf') {
				return { bytes: new Uint8Array(PDF_BYTES), filename: `clm-public-talks-${options.query.year}-${options.query.month.padStart(2, '0')}.pdf` };
			}
			return { bytes: new Uint8Array(PDF_BYTES), filename: `clm-away-talks-${options.query.from.slice(0, 7)}.pdf` };
		},
	});
	harness.button('Export PDF').click();
	const [startSelect, countSelect] = harness.doc.querySelectorAll('.clm-ops-dialog select');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => harness.dialogButton('Tap to share clm-public-talks-2030-01.pdf') !== undefined, 'the second-tap prompt');
	// Another start month and length: the kept January file is not what is asked for now.
	startSelect.value = '2030-3';
	startSelect.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	countSelect.value = '3';
	countSelect.dispatchEvent(new harness.dom.window.Event('change', { bubbles: true }));
	assert.ok(harness.dialogButton('Share PDF'), 'the button reads Share PDF again');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => sharedFiles.length === 1, 'the new PDF shared');
	assert.equal(harness.pdfCalls.length, 2, 'a new PDF was asked for');
	assert.deepEqual(harness.pdfCalls[1].query, { month: '3', year: '2030', months: '3' });
	assert.deepEqual(sharedFiles, ['clm-public-talks-2030-03.pdf']);
	harness.dialogButton('Close').click();

	// Away talks: dates changed while the PDF is on its way drop that answer.
	await harness.openView('Away talks', 'West Cong');
	harness.button('Export PDF').click();
	const [fromInput] = harness.doc.querySelectorAll('.clm-ops-dialog input[type="date"]');
	pdfGate = deferred();
	harness.dialogButton('Share PDF').click();
	await waitFor(() => harness.pdfCalls.length === 3, 'the away PDF asked for');
	setValue(fromInput, '2030-02-01');
	pdfGate.resolve();
	await waitFor(() => harness.dialogButton('Share PDF') !== undefined && !harness.dialogButton('Share PDF').disabled, 'the old answer settled');
	await settle();
	assert.deepEqual(sharedFiles, ['clm-public-talks-2030-03.pdf'], 'the PDF for the old dates was not shared');
	assert.equal(harness.dialogText().includes('handed to the share sheet'), false);
	pdfGate = null;
	harness.dialogButton('Share PDF').click();
	await waitFor(() => sharedFiles.length === 2, 'the PDF for the new dates shared');
	assert.equal(harness.pdfCalls[3].query.from, '2030-02-01');
	assert.deepEqual(sharedFiles, ['clm-public-talks-2030-03.pdf', 'clm-away-talks-2030-02.pdf']);
});

test('S1: the Public talks views and the away filter say which one is chosen', async (t) => {
	const harness = await mountTalks(t);
	const bar = harness.host.querySelector('.clm-ops-segmented--fit');
	assert.equal(bar.getAttribute('role'), 'group');
	assert.equal(bar.getAttribute('aria-label'), 'Public talks');
	const pressed = (root) => [...root.querySelectorAll('button')].map((b) => `${b.textContent}:${b.getAttribute('aria-pressed')}`);
	assert.deepEqual(pressed(bar), ['Schedule:true', 'Away talks:false', 'Programme:false']);
	assert.equal(harness.host.querySelector('.is-active'), null);
	await harness.openView('Away talks', 'West Cong');
	assert.deepEqual(pressed(bar), ['Schedule:false', 'Away talks:true', 'Programme:false']);
	const filter = harness.host.querySelector('[aria-label="Away talks"]');
	assert.equal(filter.getAttribute('role'), 'group');
	assert.deepEqual(pressed(filter), ['Upcoming:true', 'All:false']);
	harness.button('All').click();
	await waitFor(() => harness.host.textContent.includes('East Cong'), 'every away talk');
	assert.deepEqual(pressed(harness.host.querySelector('[aria-label="Away talks"]')), ['Upcoming:false', 'All:true']);
	await harness.openView('Programme', 'Local speakers');
	assert.deepEqual(pressed(bar), ['Schedule:false', 'Away talks:false', 'Programme:true']);

	// The stylesheet shows the chosen one by aria-pressed, side by side where they fit: the one
	// rule Shepherding's Upcoming, Past and All use too.
	assert.match(STYLES, /\.clm-ops-segmented button\[aria-pressed="true"\]\s*\{/);
	assert.equal(STYLES.includes('clm-ops-segmented--three'), false, 'no second rule for the same layout');
	const fitButtons = STYLES.match(/\n\.clm-ops-segmented--fit button\s*\{([^}]*)\}/);
	assert.ok(fitButtons, 'the rule for choices side by side');
	assert.match(fitButtons[1], /flex:\s*1 1 0;/);
	// As wide as the words, but never wider than the row: a longer one goes over two lines.
	assert.match(fitButtons[1], /min-width:\s*fit-content;/);
});

test('a choice whose words do not fit half the row takes a row of its own, on every page with these buttons', () => {
	const rule = (selector) => {
		const found = STYLES.match(new RegExp(`\\n${selector.replace(/[.()]/g, '\\$&')}\\s*\\{([^}]*)\\}`));
		assert.ok(found, `the rule for ${selector}`);
		return found[1];
	};
	const bar = rule('.clm-ops-segmented');
	assert.match(bar, /display:\s*flex;/);
	assert.match(bar, /flex-wrap:\s*wrap;/);
	assert.doesNotMatch(bar, /grid/, 'a grid of two halves lets a long word out of its button');
	const buttons = rule('.clm-ops-segmented button');
	assert.match(buttons, /flex:\s*1 1 calc\(50% - 0\.25rem - 0\.5px\);/);
	assert.match(buttons, /min-width:\s*min-content;/);
	// Special events has three: the third keeps to its half at the normal text size.
	assert.match(rule('.clm-ops-segmented:not(.clm-ops-segmented--fit) button:nth-child(odd):last-child'), /flex-grow:\s*0;/);
});

test('S0: the privacy cover hides a section dialog that sits on the page itself', async (t) => {
	const harness = await mountTalks(t);
	await harness.openView('Programme', 'Visiting speakers');
	[...harness.host.querySelectorAll('button')].find((b) => b.textContent === 'Edit' && b.parentElement.textContent.includes('Visitor One')).click();
	const overlay = harness.dialog();
	assert.equal(overlay.parentElement, harness.doc.body, 'the dialog is a child of body, beside the shell');
	const rule = STYLES.match(/\.clm-participant-shell--obscured ~ \.clm-ops-dialog-overlay\s*\{([^}]*)\}/);
	assert.ok(rule, 'the cover reaches the section dialogs');
	assert.match(rule[1], /visibility:\s*hidden;/);
	// The rule comes after the overlay's own (ParticipantWebAppTest reads the first one).
	assert.ok(STYLES.indexOf('.clm-ops-dialog-overlay {') < STYLES.indexOf('.clm-participant-shell--obscured ~ .clm-ops-dialog-overlay'));
	const style = harness.doc.createElement('style');
	style.textContent = `.clm-participant-shell--obscured { visibility: hidden; }\n.clm-participant-shell--obscured ~ .clm-ops-dialog-overlay {${rule[1]}}`;
	harness.doc.head.append(style);
	const shell = harness.doc.querySelector('.clm-participant-shell');
	const view = harness.dom.window;
	assert.equal(view.getComputedStyle(overlay).visibility, 'visible');
	shell.classList.add('clm-participant-shell--obscured');
	assert.equal(view.getComputedStyle(overlay).visibility, 'hidden');
	assert.equal(view.getComputedStyle(overlay.querySelector('input')).visibility, 'hidden', 'and the contact in it');
	shell.classList.remove('clm-participant-shell--obscured');
	assert.equal(view.getComputedStyle(overlay).visibility, 'visible');
});

test('K39: a section dialog the shell takes down runs its own close, key listener included', async (t) => {
	const harness = await mountTalks(t);
	const listeners = trackKeydownListeners(harness.doc);
	await harness.openView('Programme', 'Visiting speakers');
	[...harness.host.querySelectorAll('button')].find((b) => b.textContent === 'Edit' && b.parentElement.textContent.includes('Visitor One')).click();
	const overlay = harness.dialog();
	assert.equal(listeners.size, 1);
	overlay.dispatchEvent(new harness.dom.window.CustomEvent('clm-ops-dialog-dismiss'));
	assert.equal(listeners.size, 0, 'the Escape listener went with the dialog');
	assert.equal(harness.dialog(), null);
	assert.equal(harness.doc.documentElement.classList.contains('clm-dialog-open'), false);
});

/* ------------------------------------------------------------------ */
/* The administrator shell                                             */
/* ------------------------------------------------------------------ */

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-review-w3-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

/**
 * Mount the administrator shell. answer({route, method, query, body}) answers a request (or a
 * promise of one); anything it leaves is answered from the stock routes below.
 */
async function mountShell(t, { scopes, answer = () => undefined }) {
	const admin = await loadAdminWebApp(t);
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
	const calls = [];
	const open = countRequests(t);
	const restore = useGlobals({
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
		MutationObserver: dom.window.MutationObserver,
		navigator: { share: async () => {}, canShare: () => true, clipboard: { writeText: async () => {} } },
		fetch: open.counted(async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const method = options.method || 'GET';
			const query = Object.fromEntries(parsed.searchParams.entries());
			const body = options.body ? JSON.parse(String(options.body)) : null;
			calls.push({ route, method, query, body });
			const special = await answer({ route, method, query, body });
			if (special !== undefined) return special;
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: { participantId: 'p-ruth', displayName: 'Ruth Moyo' },
				});
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'inbox') return json(inboxFixture);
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
				});
			}
			return json({ code: 'rest_no_route', message: 'Not here.' }, 404);
		}),
	});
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
	const shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.229',
		helpers: { showMessage: () => {} },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
		wpRole: 'clm_coordinator',
		participant: { participantId: 'p-ruth', displayName: 'Ruth Moyo' },
	});
	let unmounted = false;
	t.after(async () => {
		try {
			if (!unmounted) shell.unmount();
			await open.ended();
		} finally {
			restore();
			dom.window.close();
		}
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const visible = (node) => !node.closest('[hidden]') && !node.hidden;
	return {
		dom,
		doc,
		shell,
		calls,
		content,
		/** Nothing is on its way to WordPress any more. */
		ended: () => open.ended(),
		unmount() {
			unmounted = true;
			shell.unmount();
		},
		title: () => doc.querySelector('#clm-admin-title').textContent,
		button: (text) => [...doc.querySelectorAll('button')].find((b) => b.textContent === text && visible(b)),
		dialog: () => doc.querySelector('.clm-admin-dialog'),
		dialogButton: (text) => [...doc.querySelectorAll('.clm-admin-dialog button, .clm-ops-dialog button')].find((b) => b.textContent === text && visible(b)),
		gets: (route) => calls.filter((call) => call.route === route && call.method === 'GET'),
	};
}

/** A month of Field service reports in WordPress's shape (GET /field-service). */
function fieldServiceMonth(month, year, ruthStudies) {
	const report = (participantId, firstName, lastName, saved) => ({
		id: saved ? `rep-${participantId}` : null,
		participantId,
		groupId: 1,
		participant: { firstName, lastName },
		ministry: Boolean(saved),
		bibleStudies: saved ? saved.bibleStudies : 0,
		hours: saved ? saved.hours : null,
		pioneerAux: false,
		remarks: saved ? saved.remarks : '',
		pioneerStatus: participantId === 'p-ruth' ? 'regular' : 'none',
		participantActive: true,
		canEdit: true,
		submittedBy: saved ? 'self' : null,
	});
	return {
		month,
		year,
		groups: [{ id: 1, name: 'Group 1' }],
		reports: [
			report('p-ruth', 'Ruth', 'Moyo', { bibleStudies: ruthStudies, hours: 50.5, remarks: 'Pioneer school week' }),
			report('p-sipho', 'Sipho', 'Dlamini', null),
			report('p-anele', 'Anele', 'Moyo', null),
		],
	};
}

function reportCard(content, name) {
	return [...content.querySelectorAll('.clm-ops-card')].find((card) => card.querySelector('.clm-ops-card-title')?.textContent === name);
}

const FIELD_SERVICE_SCOPES = ['schedule:read', 'assignments:self', 'field-service:read', 'field-service:write'];

/**
 * The shell's stock Field service: Ruth's own report is in the list, and a report sent from My
 * report changes it there. Nothing answers GET /field-service while reads.fail is set (offline).
 */
function fieldServiceAnswer({ holdPut = null, reads = { fail: false } } = {}) {
	let ruthStudies = 2;
	let overview = structuredClone(selfReportsFixture.overview);
	return async ({ route, method, query, body }) => {
		if (route === 'field-service' && method === 'GET') {
			if (reads.fail) throw new TypeError('Failed to fetch');
			return json(query.month ? fieldServiceMonth(Number(query.month), Number(query.year), ruthStudies) : fieldServiceMonth(11, 2026, ruthStudies));
		}
		if (route === 'reports' && method === 'GET') return json(overview);
		if (route === 'reports' && method === 'PUT') {
			if (holdPut) await holdPut.promise;
			ruthStudies = body.bibleStudies;
			overview = structuredClone(overview);
			overview.people[0].reports[0].report = { ...overview.people[0].reports[0].report, bibleStudies: body.bibleStudies };
			return json(overview);
		}
		return undefined;
	};
}

/** The shell on Field service, on the latest month due (November 2026). */
async function fieldServiceShell(t, options = {}) {
	const harness = await mountShell(t, { scopes: FIELD_SERVICE_SCOPES, answer: fieldServiceAnswer(options) });
	await harness.shell.showTab('ops:field-service');
	await waitFor(() => harness.content.textContent.includes('November 2026') && harness.button('Open my report') !== undefined, 'Field service');
	return harness;
}

/** A report card's Bible studies box (the second text box, after Hours). */
function studiesBox(content, name) {
	return [...reportCard(content, name).querySelectorAll('input[type="text"]')][1];
}

/** What stands in that box; undefined while the month is being read again and shows no cards. */
function studiesShown(content, name) {
	return reportCard(content, name) && studiesBox(content, name).value;
}

/** The shell on Field service, moved to October 2026, with Sipho's and Anele's reports typed and not saved. */
async function fieldServiceWithTypedReports(t, options = {}) {
	const harness = await fieldServiceShell(t, options);
	harness.button('Previous').click();
	await waitFor(() => harness.content.textContent.includes('October 2026') && reportCard(harness.content, 'Sipho Dlamini'), 'October');
	const sipho = reportCard(harness.content, 'Sipho Dlamini');
	const siphoStudies = [...sipho.querySelectorAll('input[type="text"]')][1];
	setValue(siphoStudies, '3');
	const anele = reportCard(harness.content, 'Anele Moyo');
	setValue(anele.querySelector('textarea'), 'Was ill');
	return harness;
}

async function sendMyReport(harness, studies) {
	harness.button('Open my report').click();
	await waitFor(() => harness.doc.querySelectorAll('.clm-admin-dialog .clm-report-form').length > 0, 'My report');
	const form = harness.doc.querySelector('.clm-admin-dialog .clm-report-form');
	setValue(form.querySelector('input[type="number"]'), String(studies));
	form.querySelector('button[type="submit"]').click();
}

function unsavedButton(harness, label) {
	return [...harness.doc.querySelectorAll('.clm-unsaved-modal-actions button')].find((button) => button.textContent === label);
}

function shownMonth(harness) {
	return harness.content.querySelector('.clm-ops-period')?.textContent;
}

test('K17: sending my report keeps the Field service month and what was typed there', async (t) => {
	const harness = await fieldServiceWithTypedReports(t);
	const readsBefore = harness.gets('field-service').length;
	await sendMyReport(harness, 4);
	await waitFor(() => harness.gets('field-service').length === readsBefore + 1, 'the month read again');
	const reload = harness.gets('field-service').at(-1);
	assert.equal(reload.query.month, '10', 'the month shown, not the latest one due');
	assert.equal(reload.query.year, '2026');
	await waitFor(() => studiesShown(harness.content, 'Ruth Moyo') === '4', 'her report as WordPress has it');
	assert.equal(shownMonth(harness), 'October 2026');
	assert.equal([...reportCard(harness.content, 'Sipho Dlamini').querySelectorAll('input[type="text"]')][1].value, '3');
	assert.equal(reportCard(harness.content, 'Anele Moyo').querySelector('textarea').value, 'Was ill');
	assert.equal(harness.content.querySelectorAll('.clm-self-report-ops-card').length, 1);

	// Closing the dialog reloads nothing more, and keeps all of it.
	harness.dialogButton('Close').click();
	await harness.ended();
	assert.equal(harness.gets('field-service').length, readsBefore + 1);
	assert.equal(shownMonth(harness), 'October 2026');
	assert.equal([...reportCard(harness.content, 'Sipho Dlamini').querySelectorAll('input[type="text"]')][1].value, '3');
});

test('K29: a report answered after Close still reloads the list; an Inbox alert gets nothing drawn under it', async (t) => {
	const held = deferred();
	const harness = await fieldServiceWithTypedReports(t, { holdPut: held });
	const readsBefore = harness.gets('field-service').length;
	await sendMyReport(harness, 5);
	await waitFor(() => harness.calls.some((call) => call.route === 'reports' && call.method === 'PUT'), 'the report on its way');
	harness.dialogButton('Close').click();
	assert.equal(harness.dialog(), null);
	held.resolve();
	await waitFor(() => harness.gets('field-service').length === readsBefore + 1, 'the month read again after the answer');
	await waitFor(() => studiesShown(harness.content, 'Ruth Moyo') === '5', 'her row as WordPress has it');
	assert.equal([...reportCard(harness.content, 'Sipho Dlamini').querySelectorAll('input[type="text"]')][1].value, '3');

	// With the dialog open after a send, an alert opens the Inbox: nothing of Field service is drawn under it.
	await sendMyReport(harness, 6);
	await waitFor(() => harness.gets('field-service').length === readsBefore + 2, 'the second reload');
	await harness.ended();
	harness.dom.window.location.hash = '#inbox';
	// What was typed is not saved, so the alert asks first.
	await waitFor(() => unsavedButton(harness, 'Discard changes'), 'the question');
	unsavedButton(harness, 'Discard changes').click();
	await waitFor(() => harness.title() === 'Inbox' && harness.content.querySelector('.clm-inbox-list') !== null, 'the Inbox');
	await harness.ended();
	assert.equal(harness.content.querySelector('.clm-self-report-ops-card'), null);
	assert.equal(reportCard(harness.content, 'Sipho Dlamini'), undefined);
	assert.equal(harness.gets('field-service').length, readsBefore + 2, 'and nothing is read for it');
});

test('K17: a reload after My report that cannot reach WordPress keeps what was typed for the Refresh after it', async (t) => {
	const reads = { fail: false };
	const harness = await fieldServiceWithTypedReports(t, { reads });
	const readsBefore = harness.gets('field-service').length;
	reads.fail = true;
	await sendMyReport(harness, 4);
	await waitFor(() => harness.content.textContent.includes('Reports unavailable. Refresh to try again.'), 'the reload that failed');
	assert.equal(harness.gets('field-service').length, readsBefore + 1);
	assert.equal(reportCard(harness.content, 'Sipho Dlamini'), undefined);
	harness.dialogButton('Close').click();

	// The topbar Refresh reloads the month in place, with what was typed on it.
	assert.equal(harness.button('Refresh'), undefined);
	reads.fail = false;
	harness.dom.window.document.querySelector('#clm-admin-refresh').click();
	await waitFor(() => reportCard(harness.content, 'Sipho Dlamini') !== undefined, 'October again');
	assert.equal(harness.gets('field-service').at(-1).query.month, '10');
	assert.equal(shownMonth(harness), 'October 2026');
	assert.equal(studiesBox(harness.content, 'Sipho Dlamini').value, '3');
	assert.equal(reportCard(harness.content, 'Anele Moyo').querySelector('textarea').value, 'Was ill');
	assert.equal(studiesBox(harness.content, 'Ruth Moyo').value, '4', 'her own report as WordPress has it');

	// Another topbar Refresh reloads the month in place, without asking, and keeps the unsaved edits.
	harness.dom.window.document.querySelector('#clm-admin-refresh').click();
	assert.equal(unsavedButton(harness, 'Discard changes'), undefined, 'nothing would be lost, so nothing is asked');
	await waitFor(() => harness.gets('field-service').length === readsBefore + 3, 'October read once more');
	await waitFor(() => reportCard(harness.content, 'Sipho Dlamini') !== undefined, 'October drawn once more');
	assert.equal(studiesBox(harness.content, 'Sipho Dlamini').value, '3');
});

test('K17: after a reload that could not reach WordPress, moving to another month forgets what was typed, as any month switch does', async (t) => {
	const reads = { fail: false };
	const harness = await fieldServiceWithTypedReports(t, { reads });
	reads.fail = true;
	await sendMyReport(harness, 4);
	await waitFor(() => harness.content.textContent.includes('Reports unavailable. Refresh to try again.'), 'the reload that failed');
	harness.dialogButton('Close').click();
	reads.fail = false;

	harness.button('Previous').click();
	// No cards are on screen to save from, so only Discard or Stay here are offered.
	assert.equal(unsavedButton(harness, 'Save and continue'), undefined);
	unsavedButton(harness, 'Discard changes').click();
	await waitFor(() => shownMonth(harness) === 'September 2026' && reportCard(harness.content, 'Sipho Dlamini') !== undefined, 'September');
	harness.button('Next').click();
	await waitFor(() => shownMonth(harness) === 'October 2026' && reportCard(harness.content, 'Sipho Dlamini') !== undefined, 'October again');
	assert.equal(studiesBox(harness.content, 'Sipho Dlamini').value, '');
	assert.equal(reportCard(harness.content, 'Anele Moyo').querySelector('textarea').value, '');
	assert.equal(studiesBox(harness.content, 'Ruth Moyo').value, '4', 'her own report as WordPress has it');
});

test('K17: a row typed on that WordPress has changed since shows what WordPress has after My report', async (t) => {
	const harness = await fieldServiceWithTypedReports(t);
	// Her own row in the list, changed and not saved; then her report goes from My report.
	setValue(studiesBox(harness.content, 'Ruth Moyo'), '9');
	const rowBefore = reportCard(harness.content, 'Ruth Moyo');
	const readsBefore = harness.gets('field-service').length;
	await sendMyReport(harness, 4);
	await waitFor(() => harness.gets('field-service').length === readsBefore + 1, 'the month read again');
	await waitFor(() => reportCard(harness.content, 'Ruth Moyo') !== undefined && reportCard(harness.content, 'Ruth Moyo') !== rowBefore, 'the month drawn again');
	assert.equal(studiesBox(harness.content, 'Ruth Moyo').value, '4', 'what WordPress has now, not the 9 typed before it changed');
	assert.equal(studiesBox(harness.content, 'Sipho Dlamini').value, '3', 'a row WordPress did not change keeps what was typed');
});

test('K29: after a refresh that could not reach WordPress, My report reloads the list on the page', async (t) => {
	const reads = { fail: false };
	const harness = await fieldServiceShell(t, { reads });
	const listShown = harness.content.querySelector('.clm-ops-list');
	assert.equal(studiesBox(harness.content, 'Ruth Moyo').value, '2');

	// Field service again, offline: what was loaded earlier stays on the page.
	reads.fail = true;
	await harness.shell.showTab('ops:field-service');
	assert.equal(harness.content.querySelector('.clm-ops-list'), listShown, 'the list loaded earlier is back');

	// Online again, her report goes from that page's My report card: that list shows it.
	reads.fail = false;
	const readsBefore = harness.gets('field-service').length;
	await sendMyReport(harness, 7);
	await waitFor(() => harness.gets('field-service').length === readsBefore + 1, 'the month read again');
	await waitFor(() => studiesShown(harness.content, 'Ruth Moyo') === '7', 'her row on the page as WordPress has it');
	assert.equal(harness.content.querySelector('.clm-ops-list'), listShown);
});

test('K29: Field service asked for while the Inbox or another section takes the page draws nothing there', async (t) => {
	const harness = await mountShell(t, { scopes: FIELD_SERVICE_SCOPES, answer: fieldServiceAnswer() });
	const fieldServiceReads = () => harness.calls.filter((call) => call.method === 'GET' && (call.route === 'field-service' || call.route === 'reports')).length;
	const before = fieldServiceReads();

	// An alert opens the Inbox before the section's module has loaded.
	const opening = harness.shell.showTab('ops:field-service');
	harness.dom.window.location.hash = '#inbox';
	harness.dom.window.dispatchEvent(new harness.dom.window.Event('hashchange'));
	await opening;
	await waitFor(() => harness.title() === 'Inbox' && harness.content.querySelector('.clm-inbox-list') !== null, 'the Inbox');
	await harness.ended();
	assert.equal(harness.content.querySelector('.clm-self-report-ops-card'), null);
	assert.equal(harness.content.querySelector('.clm-ops-section'), null);
	assert.equal(fieldServiceReads(), before, 'nothing is read for Field service');

	// Another section the same way.
	const again = harness.shell.showTab('ops:field-service');
	await harness.shell.showTab('settings');
	await again;
	await waitFor(() => harness.content.textContent.includes('Secure connection'), 'Settings');
	await harness.ended();
	assert.equal(harness.content.querySelector('.clm-self-report-ops-card'), null);
	assert.equal(harness.content.querySelector('.clm-ops-section'), null);
	assert.equal(fieldServiceReads(), before);

	// Asked for twice before it is drawn: it is drawn once.
	const first = harness.shell.showTab('ops:field-service');
	await harness.shell.showTab('ops:field-service');
	await first;
	await waitFor(() => reportCard(harness.content, 'Ruth Moyo') !== undefined, 'Field service');
	await harness.ended();
	assert.equal(harness.content.querySelectorAll('.clm-self-report-ops-card').length, 1);
	assert.equal(harness.content.querySelectorAll('.clm-ops-section').length, 1);
});

test('K36: My report takes hours with two decimals, as WordPress and Android do', async (t) => {
	const overview = structuredClone(selfReportsFixture.overview);
	overview.people[0].reports[0].report.hours = 12.3;
	const harness = await mountShell(t, {
		scopes: FIELD_SERVICE_SCOPES,
		answer: ({ route, method, query }) => {
			if (route === 'field-service' && method === 'GET') return json(fieldServiceMonth(query.month ? Number(query.month) : 11, 2026, 2));
			if (route === 'reports' && method === 'GET') return json(overview);
			if (route === 'reports' && method === 'PUT') return json(overview);
			return undefined;
		},
	});
	await harness.shell.showTab('ops:field-service');
	await waitFor(() => harness.button('Open my report') !== undefined, 'Field service');
	harness.button('Open my report').click();
	await waitFor(() => harness.doc.querySelector('.clm-admin-dialog .clm-report-form') !== null, 'My report');
	const form = harness.doc.querySelector('.clm-admin-dialog .clm-report-form');
	const hours = [...form.querySelectorAll('input[type="number"]')].find((input) => input.max === '744');
	assert.equal(hours.step, '0.01');
	assert.equal(hours.value, '12.3');
	assert.equal(hours.checkValidity(), true, 'a saved 12.3 hours is not refused by the browser');
	setValue(hours, '7.15');
	assert.equal(hours.checkValidity(), true);
	// Update report goes through the browser's own check, and is sent.
	form.querySelector('button[type="submit"]').click();
	await waitFor(() => harness.calls.some((call) => call.route === 'reports' && call.method === 'PUT'), 'the report sent');
	assert.equal(harness.calls.find((call) => call.route === 'reports' && call.method === 'PUT').body.hours, 7.15);
});

test('K37/K32/K19: Family emergency info shows the local time, asks for what WordPress requires, and tells others whether a record is on file', async (t) => {
	let answer = emergencyFixture.response;
	const harness = await mountShell(t, {
		scopes: ['schedule:read', 'assignments:self'],
		answer: ({ route, method }) => (route === 'self-emergency-info' && method === 'GET' ? json(answer) : undefined),
	});
	harness.doc.querySelector('[data-clm-admin-view="slot:more"]').click();
	const open = () => harness.content.querySelector('[data-clm-more-target="emergency-info"]').click();
	open();
	await waitFor(() => harness.doc.querySelector('.clm-admin-dialog .clm-app-form') !== null, 'the family form');
	const dialog = harness.dialog();
	const header = [...dialog.querySelectorAll('p.clm-help')].find((p) => p.textContent.startsWith('Moyo family'));
	assert.equal(header.textContent, `Moyo family · Updated ${formatWordPressUtcTime(emergencyFixture.response.updatedAt)}`);
	assert.equal(header.textContent.includes(emergencyFixture.response.updatedAt), false, 'not the raw UTC database time');

	// The ten fields WordPress requires, at its lengths (Emergency::overseer_payload).
	const fieldByLabel = (root, label) => [...root.querySelectorAll('label')].find((wrap) => wrap.firstElementChild?.textContent === label)?.querySelector('input');
	const form = dialog.querySelector('.clm-app-form');
	const expectations = [
		['Family contact name', true, 120],
		['Family contact phone', true, 40],
		['Family contact email', false, 254],
		['Emergency contact name', true, 120],
		['Relationship', false, 80],
		['Emergency contact phone', true, 40],
		['Emergency contact email', false, 254],
	];
	for (const [label, required, maxLength] of expectations) {
		const input = fieldByLabel(form, label);
		assert.ok(input, label);
		assert.equal(input.required, required, `${label} required`);
		assert.equal(input.maxLength, maxLength, `${label} length`);
	}
	for (const fieldset of form.querySelectorAll('fieldset')) {
		for (const [label, required, maxLength] of [
			['Street address', true, 160],
			['Address line 2', false, 160],
			['Unit / apartment', false, 80],
			['Suburb', false, 80],
			['City / town', true, 80],
			['Province / state', false, 80],
			['Postal code', false, 20],
			['Country', true, 80],
		]) {
			const input = fieldByLabel(fieldset, label);
			assert.equal(input.required, required, `${label} required`);
			assert.equal(input.maxLength, maxLength, `${label} length`);
		}
	}
	assert.equal(form.querySelectorAll('input[required]').length, 10);
	// An empty street address is not sent: the browser asks for it first.
	const street = fieldByLabel(form.querySelector('fieldset'), 'Street address');
	setValue(street, '');
	const puts = () => harness.calls.filter((call) => call.route === 'self-emergency-info' && call.method === 'PUT').length;
	form.querySelector('button[type="submit"]').click();
	await settle();
	assert.equal(puts(), 0);
	harness.dialogButton('Close').click();

	// Someone else in the family: WordPress sends no record, only whether there is one.
	answer = emergencyFixture.responseNotPrimary;
	open();
	await waitFor(() => harness.dialog()?.textContent.includes('Your family has a record on file.'), 'the record line');
	// Android's words (selfEmergencyNotPrimaryText), as the publisher web app says them.
	const notice = () => harness.dialog().querySelector('.clm-app-notice:not(.clm-app-notice--error)').textContent;
	assert.equal(notice(), 'Only your family’s primary contact can see and change this. Your family has a record on file.');
	assert.equal(harness.dialog().querySelector('dl'), null, 'no field list of dashes');
	assert.equal(harness.dialog().textContent.includes('—'), false);
	harness.dialogButton('Close').click();
	answer = { ...emergencyFixture.responseNotPrimary, hasRecord: false };
	open();
	await waitFor(() => harness.dialog()?.textContent.includes('Your family has no record on file yet.'), 'the no-record line');
	assert.equal(notice(), 'Only your family’s primary contact can see and change this. Your family has no record on file yet.');
});

test('K39/K35: the shell takes section dialogs down with their key listeners, and an alert waits for one that is saving', async (t) => {
	const held = deferred();
	const harness = await mountShell(t, {
		scopes: ['schedule:read', 'assignments:self', 'public-talks:candidates', 'public-talks:swap'],
		answer: async ({ route, method }) => {
			if (route === 'schedule' && method === 'GET') return json({ from: '2030-01-12', to: '2030-04-12', today: '2030-01-12', publicTalks: [] });
			if (route === 'public-talk-programme' && method === 'GET') return json(programmeFixture());
			if (route === 'public-talk-visiting-speakers' && method === 'POST') {
				await held.promise;
				return json({ code: 'clm_invalid_request', message: 'congregation is required.' }, 400);
			}
			return undefined;
		},
	});
	const listeners = trackKeydownListeners(harness.doc);
	await harness.shell.showTab('ops:talk-details');
	await waitFor(() => harness.button('Programme') !== undefined, 'Public talks');
	harness.button('Programme').click();
	await waitFor(() => harness.button('Add visiting speaker') !== undefined, 'the programme');
	const baseline = listeners.size;

	// Saving: an alert leaves the dialog be until it closes.
	harness.button('Add visiting speaker').click();
	const overlay = harness.doc.querySelector('.clm-ops-dialog-overlay');
	const [nameInput, congregationInput] = overlay.querySelectorAll('input[type="text"]');
	setValue(nameInput, 'Sam Visitor');
	setValue(congregationInput, 'South');
	harness.dialogButton('Add visiting speaker').click();
	harness.dialogButton('Confirm add').click();
	await waitFor(() => overlay.hasAttribute('data-clm-saving'), 'the save on its way');
	harness.dom.window.location.hash = '#inbox';
	await settle();
	assert.equal(overlay.isConnected, true, 'the saving dialog stays');
	assert.notEqual(harness.title(), 'Inbox');
	held.resolve();
	await waitFor(() => overlay.textContent.includes('congregation is required.'), 'the refusal in the dialog');
	assert.notEqual(harness.title(), 'Inbox', 'the Inbox waits until the dialog closes');
	harness.dialogButton('Cancel').click();
	await waitFor(() => harness.title() === 'Inbox', 'the Inbox once the dialog closed');
	assert.equal(listeners.size, baseline, 'Cancel took its key listener away');

	// Not saving: an alert takes the dialog down, and its key listener with it.
	await harness.shell.showTab('ops:talk-details');
	await waitFor(() => harness.button('Programme') !== undefined, 'Public talks again');
	harness.button('Programme').click();
	await waitFor(() => harness.button('Add visiting speaker') !== undefined, 'the programme again');
	const atRest = listeners.size;
	harness.button('Add visiting speaker').click();
	assert.equal(listeners.size, atRest + 1);
	harness.dom.window.location.hash = '';
	await settle();
	harness.dom.window.location.hash = '#inbox';
	await waitFor(() => harness.doc.querySelector('.clm-ops-dialog-overlay') === null, 'the dialog taken down');
	assert.equal(listeners.size, atRest, 'its key listener went with it');

	// A disconnect does the same for a dialog holding a visiting speaker's contact.
	await harness.shell.showTab('ops:talk-details');
	await waitFor(() => harness.button('Programme') !== undefined, 'Public talks a third time');
	harness.button('Programme').click();
	await waitFor(() => harness.button('Edit outlines') !== undefined, 'the programme a third time');
	const beforeEdit = listeners.size;
	[...harness.content.querySelectorAll('button')].find((b) => b.textContent === 'Edit' && b.parentElement.textContent.includes('Visitor One')).click();
	assert.equal(listeners.size, beforeEdit + 1);
	harness.unmount();
	assert.equal(harness.doc.querySelector('.clm-ops-dialog-overlay'), null);
	assert.ok(listeners.size <= beforeEdit, 'no key listener is left holding the dialog');
});
