import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { JSDOM } from 'jsdom';
import {
	dialableNumber,
	emergencyDeletionRequestTitle,
	emergencyInviteBody,
	emergencyRecordPayload,
	renderOpsSection,
	summarizeFieldServiceReports,
} from '../assets/admin-web-ops.mjs';
import { formatWordPressUtcTime } from '../assets/participant-web-core-v1.mjs';

// The emergency management contract shared with the plugin's PHPUnit tests and the Android app.
const emergencyFixture = JSON.parse(
	readFileSync(new URL('../../../contracts/fixtures/mobile-emergency-management-v1.json', import.meta.url), 'utf8'),
);

function setupDom(t) {
	const dom = new JSDOM('<!doctype html><html><body><div id="root"></div></body></html>', { url: 'https://example.test' });
	const prev = {
		window: globalThis.window,
		document: globalThis.document,
		Event: globalThis.Event,
		navigator: globalThis.navigator,
	};
	globalThis.window = dom.window;
	globalThis.document = dom.window.document;
	globalThis.Event = dom.window.Event;
	t.after(() => {
		globalThis.window = prev.window;
		globalThis.document = prev.document;
		globalThis.Event = prev.Event;
		dom.window.close();
	});
	return dom.window.document;
}

function makeCtx(scopes, handlers) {
	const calls = [];
	const messages = [];
	return {
		calls,
		messages,
		ctx: {
			scopes,
			profile: { displayName: 'Secretary Test' },
			request: async (method, path, options = {}) => {
				calls.push({ method, path, options });
				const key = `${method} ${path}`;
				if (handlers[key]) return handlers[key](options);
				if (handlers.fallback) return handlers.fallback(method, path, options);
				throw new Error(`Unexpected request: ${key}`);
			},
			helpers: {
				showMessage: (text, kind) => messages.push({ text, kind }),
			},
		},
	};
}

function flush() {
	return new Promise((resolve) => setTimeout(resolve, 10));
}

function click(el) {
	el.dispatchEvent(new globalThis.Event('click', { bubbles: true }));
}

function change(el, value) {
	if (value !== undefined) el.value = value;
	el.dispatchEvent(new globalThis.Event('change', { bubbles: true }));
}

function inputText(el, value) {
	el.value = value;
	el.dispatchEvent(new globalThis.Event('input', { bubbles: true }));
}

test('summarizeFieldServiceReports computes accurate S-1 breakdown and totals', () => {
	const summary = summarizeFieldServiceReports([
		{ participantId: 'p1', participantActive: true, id: 'r1', ministry: true, pioneerStatus: 'regular', pioneerAux: false, bibleStudies: 4, hours: 50 },
		{ participantId: 'p2', participantActive: true, id: 'r2', ministry: true, pioneerStatus: 'publisher', pioneerAux: true, bibleStudies: 2, hours: 30 },
		{ participantId: 'p3', participantActive: true, id: 'r3', ministry: true, pioneerStatus: 'publisher', pioneerAux: false, bibleStudies: 1, hours: null },
		{ participantId: 'p4', participantActive: true, id: null, ministry: false, pioneerStatus: 'publisher', pioneerAux: false, bibleStudies: 0, hours: null },
		{ participantId: 'p5', participantActive: false, id: 'r5', ministry: true, pioneerStatus: 'publisher', pioneerAux: false, bibleStudies: 0, hours: 10 },
	]);
	assert.equal(summary.activeTotal, 4);
	assert.equal(summary.reportedCount, 3);
	assert.equal(summary.missingCount, 1);
	assert.equal(summary.inactiveReportedCount, 1);
	assert.equal(summary.notSharedCount, 0);
	assert.deepEqual(summary.regularPioneers, { count: 1, hours: 50, studies: 4 });
	assert.deepEqual(summary.auxiliaryPioneers, { count: 1, hours: 30, studies: 2 });
	assert.deepEqual(summary.publishers, { count: 2, studies: 1 });
	assert.equal(summary.totalHours, 90);
	assert.equal(summary.totalStudies, 7);
});

test('summarizeFieldServiceReports counts a saved report that did not share as reported, but in no category', () => {
	const summary = summarizeFieldServiceReports([
		{ participantId: 'p1', participantActive: true, id: 'r1', ministry: true, pioneerStatus: 'publisher', pioneerAux: false, bibleStudies: 1, hours: null },
		// Saved, but the publisher did not share: stray hours and studies must not be added.
		{ participantId: 'p2', participantActive: true, id: 'r2', ministry: false, pioneerStatus: 'regular', pioneerAux: false, bibleStudies: 3, hours: 40 },
		{ participantId: 'p3', participantActive: true, id: 'r3', ministry: false, pioneerStatus: 'publisher', pioneerAux: true, bibleStudies: 2, hours: 15 },
		{ participantId: 'p4', participantActive: true, id: 'r4', ministry: false, pioneerStatus: 'publisher', pioneerAux: false, bibleStudies: 5, hours: null },
		// No ministry flag at all is not "shared" either.
		{ participantId: 'p5', participantActive: false, id: 'r5', pioneerStatus: 'publisher', pioneerAux: false, bibleStudies: 1, hours: 2 },
	]);
	assert.equal(summary.activeTotal, 4);
	assert.equal(summary.reportedCount, 4);
	assert.equal(summary.missingCount, 0);
	assert.equal(summary.inactiveReportedCount, 1);
	assert.equal(summary.notSharedCount, 4);
	assert.deepEqual(summary.regularPioneers, { count: 0, hours: 0, studies: 0 });
	assert.deepEqual(summary.auxiliaryPioneers, { count: 0, hours: 0, studies: 0 });
	assert.deepEqual(summary.publishers, { count: 1, studies: 1 });
	assert.equal(summary.totalHours, 0);
	assert.equal(summary.totalStudies, 1);
});

test('Field service S-1 card says how many saved reports did not share', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const row = (id, first, extra) => ({
		participantId: id,
		groupId: 1,
		participant: { firstName: first, lastName: 'Example' },
		participantActive: true,
		pioneerStatus: 'publisher',
		id: `rep-${id}`,
		ministry: true,
		bibleStudies: 0,
		hours: null,
		pioneerAux: false,
		remarks: '',
		...extra,
	});
	const { ctx } = makeCtx(['field-service:read', 'field-service:write'], {
		'GET /field-service': () => ({
			month: 11,
			year: 2026,
			groups: [{ id: 1, label: 'Group 1' }],
			reports: [
				row('p1', 'Alex', { bibleStudies: 2 }),
				row('p2', 'Jordan', { ministry: false, bibleStudies: 4, hours: 9 }),
			],
		}),
	});

	await renderOpsSection('field-service', root, ctx);

	assert.match(root.textContent, /Active publishers reported: 2 of 2 \(0 missing, 1 did not share\)/);
	assert.match(root.textContent, /Publishers: 1 · 2 studies/);
	assert.match(root.textContent, /Total hours: 0 · Total Bible studies: 2/);
});

test('emergencyRecordPayload matches the contract and sends coordinates back as revealed', () => {
	const revealed = emergencyFixture.revealedRecord.payload;
	const textOnly = (address) => {
		const text = { ...address };
		delete text.latitude;
		delete text.longitude;
		return text;
	};
	const typed = {
		...revealed,
		currentAddress: textOnly(revealed.currentAddress),
		emergencyAddress: textOnly(revealed.emergencyAddress),
	};
	const payload = emergencyRecordPayload(typed, revealed);
	assert.deepEqual(payload, emergencyFixture.recordWriteRequest.payload);
	assert.deepEqual(Object.keys(emergencyFixture.recordWriteRequest), emergencyFixture.routes.recordWrite.bodyKeys);
	assert.equal(payload.currentAddress.latitude, -26.2041);
	assert.equal(payload.currentAddress.longitude, 28.0473);
	assert.equal(payload.emergencyAddress.latitude, null);
	assert.equal(payload.emergencyAddress.longitude, null);

	// A new record, and half a pair, send null for both.
	const fresh = emergencyRecordPayload(typed, null);
	assert.equal(fresh.currentAddress.latitude, null);
	assert.equal(fresh.currentAddress.longitude, null);
	const half = emergencyRecordPayload(typed, { currentAddress: { latitude: 1.5 } });
	assert.equal(half.currentAddress.latitude, null);
	assert.equal(half.currentAddress.longitude, null);
	// Text is trimmed.
	assert.equal(emergencyRecordPayload({ contactName: '  Alex Example ' }, null).contactName, 'Alex Example');
});

test('emergencyInviteBody matches the contract, sends a plain date and keeps max uses within the limit', () => {
	const request = emergencyFixture.inviteCreateRequest;
	const body = emergencyInviteBody(request.label, request.expiresAt, String(request.maxUses));
	assert.deepEqual(body, request);
	assert.deepEqual(Object.keys(body).sort(), [...emergencyFixture.routes.inviteCreate.bodyKeys].sort());

	assert.deepEqual(emergencyInviteBody('', '', '1'), { label: '', maxUses: 1 });
	assert.equal('expiresAt' in emergencyInviteBody('', '2030-01-23 23:59:59', 1), false);
	const max = emergencyFixture.limits.inviteMaxUses;
	assert.equal(emergencyInviteBody('', '', '99').maxUses, max);
	assert.equal(emergencyInviteBody('', '', String(max)).maxUses, max);
	assert.equal(emergencyInviteBody('', '', '0').maxUses, 1);
	assert.equal(emergencyInviteBody('', '', '-3').maxUses, 1);
	assert.equal(emergencyInviteBody('', '', '').maxUses, 1);
	assert.equal(emergencyInviteBody('', '', '2.7').maxUses, 2);
});

test('emergencyDeletionRequestTitle is "Family" when a request has no family', () => {
	const families = emergencyFixture.families.families;
	const [withFamily, withoutFamily] = emergencyFixture.deletionRequests.requests;
	assert.equal(withoutFamily.familyId, null);
	assert.equal(emergencyDeletionRequestTitle(families, withFamily.familyId), families[0].name);
	assert.equal(emergencyDeletionRequestTitle(families, withoutFamily.familyId), 'Family');
	assert.equal(emergencyDeletionRequestTitle(families, 'not-in-the-list'), 'Family');
	assert.equal(emergencyDeletionRequestTitle([{ id: 'null', name: 'Wrong match' }], null), 'Family');
});

test('Emergency dialogs follow the contract fixture: limits, date-only invite expiry, coordinates kept, null familyId', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const fx = emergencyFixture;
	const familyId = fx.familyDetail.id;
	const recordId = fx.familyDetail.record.id;
	const [openRequest, orphanRequest] = fx.deletionRequests.requests;
	const sent = [];
	const { ctx } = makeCtx(['emergency:read'], {
		'GET /emergency-families': () => structuredClone(fx.families),
		'GET /emergency-participants': () => structuredClone(fx.participants),
		[`GET /emergency-families/${familyId}`]: () => structuredClone(fx.familyDetail),
		[`GET /emergency-records/${recordId}`]: () => structuredClone(fx.revealedRecord),
		[`PUT /emergency-families/${familyId}/record`]: (opts) => {
			sent.push({ op: 'record', body: opts.body });
			return structuredClone(fx.recordWritten);
		},
		[`POST /emergency-families/${familyId}/invites`]: (opts) => {
			sent.push({ op: 'invite', body: opts.body });
			return structuredClone(fx.inviteCreated);
		},
		'GET /emergency-deletion-requests': () => structuredClone(fx.deletionRequests),
		[`GET /emergency-deletion-requests/${orphanRequest.id}`]: () => ({
			...structuredClone(fx.deletionRequestDetail),
			id: orphanRequest.id,
			familyId: null,
			groupId: orphanRequest.groupId,
			status: 'resolved',
		}),
	});

	await renderOpsSection('emergency', root, ctx);
	assert.match(root.textContent, /Manage family emergency records/);
	assert.doesNotMatch(root.textContent, /stay in WordPress/);

	const lastOverlay = () => {
		const overlays = [...doc.querySelectorAll('.clm-ops-dialog-overlay')];
		return overlays[overlays.length - 1];
	};
	const fieldControl = (dialog, label) =>
		[...dialog.querySelectorAll('label.clm-ops-field')]
			.find((l) => l.querySelector('.clm-ops-field-label').textContent.startsWith(label))
			.querySelector('input, textarea');
	const button = (scope, text) => [...scope.querySelectorAll('button')].find((b) => b.textContent === text);

	// Family editor: the server's length limits.
	click(button(root, 'Add family'));
	await flush();
	const addDialog = lastOverlay();
	assert.equal(fieldControl(addDialog, 'Family name').maxLength, fx.limits.familyNameMax);
	assert.equal(fieldControl(addDialog, 'Notes').maxLength, fx.limits.familyNotesMax);
	const memberCb = addDialog.querySelector('.clm-ops-check input[type="checkbox"]');
	const membersFieldset = memberCb.closest('fieldset');
	assert.ok(membersFieldset, 'family member checkboxes sit inside a fieldset');
	assert.equal(membersFieldset.className, 'clm-app-fieldset');
	assert.equal(membersFieldset.firstElementChild?.tagName, 'LEGEND');
	assert.equal(membersFieldset.firstElementChild?.className, 'clm-ops-dialog-sub');
	assert.equal(membersFieldset.firstElementChild?.textContent, 'Family members');
	assert.match(membersFieldset.style.minWidth, /^0(px)?$/);
	assert.equal([...addDialog.querySelectorAll('h4')].some((h4) => h4.textContent === 'Family members'), false);

	memberCb.checked = true;
	change(memberCb);
	const relationshipInput = fieldControl(addDialog, 'Relationship');
	assert.equal(relationshipInput.maxLength, fx.limits.relationshipMax);
	const memberDetailFieldset = relationshipInput.closest('fieldset');
	assert.ok(memberDetailFieldset && memberDetailFieldset !== membersFieldset, 'expanded member controls sit in their own fieldset');
	assert.equal(memberDetailFieldset.className, 'clm-ops-member-details');
	assert.equal(memberDetailFieldset.firstElementChild?.tagName, 'LEGEND');
	assert.equal(memberDetailFieldset.firstElementChild?.className, 'clm-sr-only', 'the name above it is not shown twice');
	assert.ok(memberDetailFieldset.firstElementChild.textContent.trim().length > 0, 'member detail legend names the member');
	assert.ok(memberCb.closest('label').textContent.includes(memberDetailFieldset.firstElementChild.textContent.trim()));
	const detailCheckLabels = [...memberDetailFieldset.querySelectorAll('label.clm-ops-check')].map((l) => l.textContent.trim());
	assert.deepEqual(detailCheckLabels, ['Primary contact', 'Can send reports']);
	assert.match(memberDetailFieldset.style.minWidth, /^0(px)?$/);
	click(button(addDialog, 'Cancel'));
	await flush();

	// Family detail: invite form.
	click(button(root, 'Manage'));
	await flush();
	const detailDialog = lastOverlay();
	const invLabel = fieldControl(detailDialog, 'Invite label');
	const invExpires = fieldControl(detailDialog, 'Expires on');
	const invUses = fieldControl(detailDialog, 'Max uses');
	assert.equal(invLabel.maxLength, fx.limits.inviteLabelMax);
	assert.equal(invExpires.type, 'date');
	assert.match(invExpires.min, /^\d{4}-\d{2}-\d{2}$/);
	assert.equal(invUses.min, '1');
	assert.equal(invUses.max, String(fx.limits.inviteMaxUses));
	assert.doesNotMatch(detailDialog.textContent, /Expires at/);

	// Record editor: saving without touching anything sends the contract's request, coordinates included.
	click(button(detailDialog, 'View / Edit record'));
	await flush();
	const recDialog = lastOverlay();
	const saveRec = button(recDialog, 'Save record');
	click(saveRec);
	click(saveRec);
	await flush();
	assert.deepEqual(sent.find((s) => s.op === 'record').body, fx.recordWriteRequest);

	// Invite: the date input's value goes out as it is, and Max uses is kept to the limit.
	const detailNow = lastOverlay();
	inputText(fieldControl(detailNow, 'Invite label'), fx.inviteCreateRequest.label);
	inputText(fieldControl(detailNow, 'Expires on'), fx.inviteCreateRequest.expiresAt);
	inputText(fieldControl(detailNow, 'Max uses'), '25');
	const createInv = button(detailNow, 'Create invite');
	click(createInv);
	click(createInv);
	await flush();
	assert.deepEqual(sent.find((s) => s.op === 'invite').body, {
		...fx.inviteCreateRequest,
		maxUses: fx.limits.inviteMaxUses,
	});
	click(button(lastOverlay(), 'Close'));
	await flush();

	// Deletion requests: a request with no family is titled "Family", with no id after it.
	click(button(root, 'Deletion requests'));
	await flush();
	const titles = [...root.querySelectorAll('.clm-ops-list .clm-ops-card-title')].map((el) => el.textContent);
	assert.deepEqual(titles, [fx.families.families[0].name, 'Family']);
	assert.equal(openRequest.familyId, familyId);
	const orphanCard = [...root.querySelectorAll('.clm-ops-list .clm-ops-card')][1];
	click(button(orphanCard, 'Reveal & resolve'));
	await flush();
	const reqDialog = lastOverlay();
	assert.equal(reqDialog.querySelector('.clm-ops-dialog-sub').textContent, 'Family');
	assert.doesNotMatch(reqDialog.textContent, /null/);
	assert.equal(button(reqDialog, 'Delete record & resolve'), undefined);
});

test('Newer emergency details are never replaced: the editor says so, and the family is read again when it closes', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const fx = emergencyFixture;
	const familyId = fx.familyDetail.id;
	const newer = { ...structuredClone(fx.revealedRecord), updatedAt: '2030-01-10 10:00:00' };
	newer.payload.contactPhone = '+1 555 014 8288';
	let revealed = structuredClone(fx.revealedRecord);
	const sent = [];
	let reads = 0;
	const { ctx } = makeCtx(['emergency:read'], {
		'GET /emergency-families': () => structuredClone(fx.families),
		'GET /emergency-participants': () => structuredClone(fx.participants),
		[`GET /emergency-families/${familyId}`]: () => {
			reads += 1;
			return structuredClone(fx.familyDetail);
		},
		[`GET /emergency-records/${fx.familyDetail.record.id}`]: () => revealed,
		[`PUT /emergency-families/${familyId}/record`]: (opts) => {
			sent.push(opts.body.expectedUpdatedAt);
			throw Object.assign(new Error('The family saved newer emergency details, so nothing was saved.'), { status: 409, code: 'clm_stale_row' });
		},
	});
	await renderOpsSection('emergency', root, ctx);
	const top = () => [...doc.querySelectorAll('.clm-ops-dialog-overlay')].at(-1);
	const button = (scope, text) => [...scope.querySelectorAll('button')].find((b) => b.textContent === text);
	const phone = () => [...top().querySelectorAll('label.clm-ops-field')]
		.find((l) => l.textContent.startsWith('Contact phone')).querySelector('input');
	click(button(root, 'Manage'));
	await flush();
	click(button(top(), 'View / Edit record'));
	await flush();
	inputText(phone(), '+1 555 014 8299');
	click(button(top(), 'Save record'));
	click([...top().querySelectorAll('button')].find((b) => /Confirm save/.test(b.textContent)));
	await flush();
	assert.deepEqual(sent, [fx.revealedRecord.updatedAt]);
	assert.match(top().textContent, /newer emergency details/);
	assert.equal(phone().value, '+1 555 014 8299', 'what was typed can still be copied');
	assert.equal(reads, 1);

	revealed = newer;
	click(button(top(), 'Cancel'));
	await flush();
	assert.equal(reads, 2, 'the family is read again');
	click(button(top(), 'View / Edit record'));
	await flush();
	assert.equal(phone().value, '+1 555 014 8288');
});

test('The S-1 summary of all groups adds the sentence WordPress sends about late reports', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const { late } = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-branch-report-v1.json', import.meta.url), 'utf8'));
	const { note } = late.branchReport;
	const { ctx } = makeCtx(['field-service:read'], { 'GET /field-service': () => late });
	await renderOpsSection('field-service', root, ctx);
	assert.ok(root.textContent.includes(note));
	assert.match(root.textContent, /Publishers: 2 · 2 studies/, 'the numbers of the card stay those of the month');
	const groupSelect = root.querySelector('[data-clm-fs-filter="group"]');
	groupSelect.value = '3';
	change(groupSelect);
	assert.ok(!root.textContent.includes(note), 'it is not about one group');
});

test('Field service multi-group view shows S-1 summary outside list, group filter, status chips, and preserves unsaved edits', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const fsPayload = {
		month: 11,
		year: 2026,
		groups: [
			{ id: 1, label: 'Group 1' },
			{ id: 2, label: 'Group 2' },
		],
		reports: [
			{
				participantId: 'p1',
				groupId: 1,
				participant: { firstName: 'Thandi', lastName: 'Dlamini' },
				participantActive: true,
				pioneerStatus: 'regular',
				id: 'rep-1',
				ministry: true,
				bibleStudies: 3,
				hours: 52,
				pioneerAux: false,
				remarks: '',
			},
			{
				participantId: 'p2',
				groupId: 2,
				participant: { firstName: 'Sipho', lastName: 'Zulu' },
				participantActive: true,
				pioneerStatus: 'publisher',
				id: null,
				ministry: false,
				bibleStudies: 0,
				hours: null,
				pioneerAux: false,
				remarks: '',
			},
		],
	};
	const savedPuts = [];
	const { ctx } = makeCtx(['field-service:read', 'field-service:write'], {
		'GET /field-service': () => structuredClone(fsPayload),
		'PUT /field-service': (opts) => {
			savedPuts.push(opts.body);
			return { saved: opts.body.reports.length, cleared: 0 };
		},
	});

	await renderOpsSection('field-service', root, ctx);

	const summaryText = root.textContent;
	assert.match(summaryText, /Monthly summary \(S-1\)/);
	assert.match(summaryText, /Active publishers reported: 1 of 2 \(1 missing\)/);
	assert.match(summaryText, /Total hours: 52/);
	assert.match(summaryText, /Total Bible studies: 3/);

	// Monthly summary must NOT sit inside .clm-ops-list so .clm-ops-list .clm-ops-card remains only publisher cards.
	const listCards = [...root.querySelectorAll('.clm-ops-list .clm-ops-card')];
	assert.equal(listCards.length, 2);
	assert.match(listCards[0].textContent, /Group 1/);
	assert.match(listCards[1].textContent, /Group 2/);

	// Edit Sipho Zulu's ministry checkbox before filtering away.
	const siphoCard = listCards.find((c) => c.textContent.includes('Sipho Zulu'));
	const siphoCheckbox = siphoCard.querySelector('input[type="checkbox"]');
	siphoCheckbox.checked = true;
	change(siphoCheckbox);

	// Filter to Missing -> only Sipho Zulu appears, with unsaved checkbox preserved.
	const missingBtn = [...root.querySelectorAll('button')].find((b) => b.textContent.startsWith('Missing (1)'));
	assert.ok(missingBtn, 'Missing filter chip rendered with count');
	click(missingBtn);
	const afterMissing = [...root.querySelectorAll('.clm-ops-list .clm-ops-card:not([hidden])')];
	assert.equal(afterMissing.length, 1);
	assert.match(afterMissing[0].textContent, /Sipho Zulu/);
	assert.equal(afterMissing[0].querySelector('input[type="checkbox"]').checked, true);

	// Filter by Group 1 -> only Thandi appears and S-1 summary scopes to Group 1.
	const groupSelect = root.querySelector('select[aria-label="Filter field-service reports by group"]');
	const allBtn = [...root.querySelectorAll('button')].find((b) => b.textContent.startsWith('All ('));
	click(allBtn);
	change(groupSelect, '1');
	const group1Cards = [...root.querySelectorAll('.clm-ops-list .clm-ops-card:not([hidden])')];
	assert.equal(group1Cards.length, 1);
	assert.match(group1Cards[0].textContent, /Thandi Dlamini/);
	assert.match(root.textContent, /Active publishers reported: 1 of 1 \(0 missing\)/);

	// Switch back to All groups -> Sipho's unsaved edit is still checked.
	change(groupSelect, '0');
	const restoredSipho = [...root.querySelectorAll('.clm-ops-list .clm-ops-card')].find((c) => c.textContent.includes('Sipho Zulu'));
	assert.equal(restoredSipho.querySelector('input[type="checkbox"]').checked, true);

	// Filter to Group 1 (hiding Sipho) and Save reports -> Sipho's hidden edit is still sent.
	change(groupSelect, '1');
	const saveBtn = [...root.querySelectorAll('button')].find((b) => b.textContent === 'Save reports');
	click(saveBtn);
	click(saveBtn);
	await flush();
	assert.equal(savedPuts.length, 1);
	assert.ok(savedPuts[0].reports.some((r) => r.participantId === 'p2' && r.ministry === true));
});

test('Emergency section keeps read-only contacts view when canManageEmergency is false', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const { ctx, calls } = makeCtx(['emergency:read'], {
		'GET /emergency-families': () => ({
			canManageEmergency: false,
			groups: [{ id: 1, label: 'Group 1' }],
			families: [
				{ id: 'fam-1', groupId: 1, name: 'Example family', memberCount: 3, hasRecord: true, hasActiveInvite: false },
				{ id: 'fam-empty', groupId: 1, name: 'Family with no record', memberCount: 1, hasRecord: false, hasActiveInvite: false },
			],
		}),
		'GET /emergency-families/fam-1/contacts': () => ({
			familyId: 'fam-1',
			familyName: 'Example family',
			household: { name: 'Bongani Ndlovu', phone: '0820001111' },
			emergency: { name: 'Grace Ndlovu', relationship: 'Sister', phone: '0830002222' },
			updatedAt: '2026-11-01 10:00:00',
		}),
	});

	await renderOpsSection('emergency', root, ctx);

	const buttons = [...root.querySelectorAll('button')].map((b) => b.textContent);
	assert.ok(buttons.includes('Contacts'));
	assert.ok(!buttons.includes('Add family'));
	assert.ok(!buttons.includes('Manage'));
	assert.ok(!buttons.includes('Deletion requests'));

	const familyCards = [...root.querySelectorAll('.clm-ops-list .clm-ops-card')];
	const noRecordCard = familyCards.find((c) => c.textContent.includes('Family with no record'));
	assert.equal([...noRecordCard.querySelectorAll('button')].filter((b) => b.textContent === 'Contacts').length, 0);

	click([...root.querySelectorAll('button')].find((b) => b.textContent === 'Contacts'));
	await flush();
	assert.ok(calls.some((c) => c.method === 'GET' && c.path === '/emergency-families/fam-1/contacts'));
	assert.match(doc.body.textContent, /Bongani Ndlovu/);
	assert.match(doc.body.textContent, /Grace Ndlovu \(Sister\)/);
});

test('Emergency section supports full CRUD (families, records, invites, deletion requests) when canManageEmergency is true', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const sent = [];

	const { ctx } = makeCtx(['emergency:read'], {
		'GET /emergency-families': () => ({
			canManageEmergency: true,
			groups: [
				{ id: 1, label: 'Group 1' },
				{ id: 2, label: 'Group 2' },
			],
			families: [
				{ id: 'fam-1', groupId: 1, name: 'Example family', memberCount: 1, hasRecord: true, hasActiveInvite: true },
			],
		}),
		'GET /emergency-participants': () => ({
			participants: [
				{ id: 'p1', groupId: 1, firstName: 'Bongani', lastName: 'Ndlovu', active: true },
				{ id: 'p2', groupId: 2, firstName: 'Grace', lastName: 'Dlamini', active: true },
			],
		}),
		'POST /emergency-families': (opts) => {
			sent.push({ op: 'create-family', body: opts.body });
			return { id: 'fam-2', groupId: opts.body.groupId, name: opts.body.name, members: opts.body.members };
		},
		'GET /emergency-families/fam-1': () => ({
			id: 'fam-1',
			groupId: 1,
			name: 'Example family',
			notes: 'Gate code 1234',
			members: [
				{ id: 'm1', participantId: 'p1', firstName: 'Bongani', lastName: 'Ndlovu', relationship: 'head', isPrimaryContact: true, canReportForFamily: true },
			],
			record: { id: 'rec-1', source: 'admin_manual', consentVersion: null, consentHash: null, updatedAt: '2026-11-10 09:00:00' },
			invites: [
				{ id: 'inv-1', label: 'Family form', expiresAt: '2026-12-31 23:59:59', disabled: false, maxUses: 1, useCount: 0 },
			],
		}),
		'GET /emergency-records/rec-1': () => ({
			id: 'rec-1',
			familyId: 'fam-1',
			groupId: 1,
			source: 'admin_manual',
			consentHash: null,
			payload: {
				contactName: 'Bongani Ndlovu',
				contactPhone: '0820001111',
				contactEmail: 'b@example.test',
				currentAddress: { line1: '10 Main Rd', line2: '', unit: '', suburb: '', city: 'Dalton', province: '', postalCode: '', country: 'South Africa' },
				emergencyContactName: 'Grace Ndlovu',
				emergencyContactRelationship: 'Sister',
				emergencyContactPhone: '0830002222',
				emergencyContactEmail: '',
				emergencyAddress: { line1: '20 Oak Ave', line2: '', unit: '', suburb: '', city: 'Riverton', province: '', postalCode: '', country: 'South Africa' },
				additionalNotes: '',
			},
		}),
		'PUT /emergency-families/fam-1/record': (opts) => {
			sent.push({ op: 'upsert-record', body: opts.body });
			return { id: 'rec-1' };
		},
		'POST /emergency-families/fam-1/invites': (opts) => {
			sent.push({ op: 'create-invite', body: opts.body });
			return { id: 'inv-2', token: 'tok', link: 'https://example.test/invite/tok', expiresAt: '2026-12-31', maxUses: opts.body.maxUses };
		},
		'POST /emergency-invites/inv-1/revoke': () => {
			sent.push({ op: 'revoke-invite' });
			return { success: true };
		},
		'GET /emergency-deletion-requests': () => ({
			requests: [{ id: 'del-1', familyId: 'fam-1', groupId: 1, status: 'pending', requestedAt: '2026-11-15 12:00:00' }],
		}),
		'GET /emergency-deletion-requests/del-1': () => ({
			id: 'del-1',
			familyId: 'fam-1',
			groupId: 1,
			status: 'pending',
			requestedAt: '2026-11-15 12:00:00',
			payload: { requestedBy: 'Bongani Ndlovu', reason: 'Moving congregation' },
		}),
		'POST /emergency-deletion-requests/del-1/resolve': (opts) => {
			sent.push({ op: 'resolve-deletion', body: opts.body });
			return { success: true, recordDeleted: true };
		},
	});

	await renderOpsSection('emergency', root, ctx);

	// 1. Add family workflow
	click([...root.querySelectorAll('button')].find((b) => b.textContent === 'Add family'));
	await flush();
	const overlays = [...doc.querySelectorAll('.clm-ops-dialog-overlay')];
	const addDialog = overlays[overlays.length - 1];
	const nameInput = [...addDialog.querySelectorAll('label.clm-ops-field')].find((l) => l.textContent.includes('Family name')).querySelector('input');
	inputText(nameInput, 'Sample family');
	const firstMemberCb = addDialog.querySelector('.clm-ops-check input[type="checkbox"]');
	firstMemberCb.checked = true;
	change(firstMemberCb);
	const createFamBtn = [...addDialog.querySelectorAll('button')].find((b) => b.textContent === 'Create family');
	click(createFamBtn);
	click(createFamBtn);
	await flush();
	assert.equal(sent[0].op, 'create-family');
	assert.equal(sent[0].body.name, 'Sample family');
	assert.equal(sent[0].body.members.length, 1);

	// 2. Manage family: View/Edit record, Create invite, Revoke invite
	click([...root.querySelectorAll('button')].find((b) => b.textContent === 'Manage'));
	await flush();
	const detailDialog = doc.querySelector('.clm-ops-dialog-overlay:last-of-type');
	assert.match(detailDialog.textContent, /Bongani Ndlovu/);

	click([...detailDialog.querySelectorAll('button')].find((b) => b.textContent === 'View / Edit record'));
	await flush();
	const recDialog = doc.querySelector('.clm-ops-dialog-overlay:last-of-type');
	const phoneInput = [...recDialog.querySelectorAll('label.clm-ops-field')].find((l) => l.textContent.includes('Contact phone')).querySelector('input');
	inputText(phoneInput, '0829998888');
	const saveRecBtn = [...recDialog.querySelectorAll('button')].find((b) => b.textContent === 'Save record');
	click(saveRecBtn);
	click(saveRecBtn);
	await flush();
	assert.equal(sent.find((s) => s.op === 'upsert-record').body.payload.contactPhone, '0829998888');

	const createInvBtn = [...detailDialog.querySelectorAll('button')].find((b) => b.textContent === 'Create invite');
	click(createInvBtn);
	click(createInvBtn);
	await flush();
	assert.equal(sent.filter((s) => s.op === 'create-invite').length, 1);
	assert.match(detailDialog.textContent, /https:\/\/example\.test\/invite\/tok/);

	const revokeBtn = [...detailDialog.querySelectorAll('button')].find((b) => b.textContent === 'Revoke invite');
	click(revokeBtn);
	click(revokeBtn);
	await flush();
	assert.equal(sent.filter((s) => s.op === 'revoke-invite').length, 1);

	click([...detailDialog.querySelectorAll('button')].find((b) => b.textContent === 'Close'));
	await flush();

	// 3. Deletion requests workflow
	click([...root.querySelectorAll('button')].find((b) => b.textContent === 'Deletion requests'));
	await flush();
	click([...root.querySelectorAll('button')].find((b) => b.textContent === 'Reveal & resolve'));
	await flush();
	const reqDialog = doc.querySelector('.clm-ops-dialog-overlay:last-of-type');
	assert.match(reqDialog.textContent, /Moving congregation/);
	const delResolveBtn = [...reqDialog.querySelectorAll('button')].find((b) => b.textContent === 'Delete record & resolve');
	click(delResolveBtn);
	click(delResolveBtn);
	await flush();
	assert.deepEqual(sent.find((s) => s.op === 'resolve-deletion').body, { deleteRecord: true });
});

test('dialableNumber matches Android EmergencyScreen extraction rules', () => {
	assert.equal(dialableNumber('082 555 0100'), '0825550100');
	assert.equal(dialableNumber('+27 (82) 555-0100'), '+27825550100');
	assert.equal(dialableNumber('+27\u00A082\u00A0555\u00A00100 ext. 42'), '+27825550100');
	assert.equal(dialableNumber('Ext 1: 082-555-0199 (home)'), '0825550199');
	assert.equal(dialableNumber('911'), '911');
	assert.equal(dialableNumber('12345678901234567890'), '12345678901234567890');
	assert.equal(dialableNumber('12'), null);
	assert.equal(dialableNumber('123456789012345678901'), null);
	assert.equal(dialableNumber('Call congregation office'), null);
	assert.equal(dialableNumber(''), null);
	assert.equal(dialableNumber(null), null);
});

test('Emergency contacts dialog renders raw phone text, tel: buttons, and formatted updated timestamp', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const updatedAt = '2026-11-01 10:00:00';
	const { ctx } = makeCtx(['emergency:read'], {
		'GET /emergency-families': () => ({
			canManageEmergency: false,
			groups: [{ id: 1, label: 'Group 1' }],
			families: [
				{ id: 'fam-1', groupId: 1, name: 'Example family', memberCount: 2, hasRecord: true, hasActiveInvite: false },
				{ id: 'fam-2', groupId: 1, name: 'Nameless phone family', memberCount: 1, hasRecord: true, hasActiveInvite: false },
			],
		}),
		'GET /emergency-families/fam-1/contacts': () => ({
			familyId: 'fam-1',
			familyName: 'Example family',
			household: { name: 'Thabo Mokoena', phone: '+27 (82) 555-0100 ext. 12' },
			emergency: { name: 'Nomsa Mokoena', relationship: 'Sister', phone: 'No phone on file (12)' },
			updatedAt,
		}),
		'GET /emergency-families/fam-2/contacts': () => ({
			familyId: 'fam-2',
			familyName: 'Nameless phone family',
			household: { name: '', phone: '083-555-0199' },
			emergency: null,
			updatedAt,
		}),
	});
	ctx.helpers.formatWordPressUtcTime = formatWordPressUtcTime;

	await renderOpsSection('emergency', root, ctx);

	const contactButtons = [...root.querySelectorAll('button')].filter((b) => b.textContent === 'Contacts');
	click(contactButtons[0]);
	await flush();

	const dialog = doc.querySelector('.clm-ops-dialog');
	const blocks = [...dialog.querySelectorAll('.clm-ops-contact-block')];
	assert.equal(blocks.length, 2);

	// Household block keeps original phone text (including extension) above the tel: call button.
	assert.match(blocks[0].textContent, /Thabo Mokoena/);
	assert.match(blocks[0].textContent, /\+27 \(82\) 555-0100 ext\. 12/);
	const hhLink = blocks[0].querySelector('a.clm-ops-call-button');
	assert.ok(hhLink);
	assert.equal(hhLink.getAttribute('href'), 'tel:+27825550100');
	assert.equal(hhLink.textContent, 'Call Thabo Mokoena');
	const hhMessages = [...blocks[0].querySelectorAll('p.clm-ops-message')];
	assert.equal(hhMessages[hhMessages.length - 1].nextElementSibling, hhLink);

	// Emergency block with non-dialable phone (< 3 digits) renders plain text and no tel: button.
	assert.match(blocks[1].textContent, /Nomsa Mokoena \(Sister\)/);
	assert.match(blocks[1].textContent, /No phone on file \(12\)/);
	assert.equal(blocks[1].querySelector('a[href^="tel:"]'), null);

	// Updated timestamp is formatted with formatWordPressUtcTime.
	const note = dialog.querySelector('.clm-ops-note');
	assert.equal(note.textContent, 'Updated ' + formatWordPressUtcTime(updatedAt));

	// Close first dialog and open second dialog where contact name is empty -> Call <phone>.
	click([...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Close'));
	await flush();

	click(contactButtons[1]);
	await flush();
	const dialog2 = doc.querySelector('.clm-ops-dialog');
	const fallbackCallLink = dialog2.querySelector('a.clm-ops-call-button');
	assert.ok(fallbackCallLink);
	assert.equal(fallbackCallLink.getAttribute('href'), 'tel:0835550199');
	assert.equal(fallbackCallLink.textContent, 'Call 083-555-0199');
});

test('Emergency contacts dialog falls back to raw updatedAt when formatWordPressUtcTime helper is unavailable', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const { ctx } = makeCtx(['emergency:read'], {
		'GET /emergency-families': () => ({
			canManageEmergency: false,
			groups: [{ id: 1, label: 'Group 1' }],
			families: [
				{ id: 'fam-1', groupId: 1, name: 'Example family', memberCount: 1, hasRecord: true, hasActiveInvite: false },
			],
		}),
		'GET /emergency-families/fam-1/contacts': () => ({
			familyId: 'fam-1',
			familyName: 'Example family',
			household: { name: 'Sipho Dlamini', phone: '082 555 0144' },
			emergency: null,
			updatedAt: '2026-11-01 10:00:00',
		}),
	});

	await renderOpsSection('emergency', root, ctx);
	click([...root.querySelectorAll('button')].find((b) => b.textContent === 'Contacts'));
	await flush();

	const note = doc.querySelector('.clm-ops-dialog .clm-ops-note');
	assert.equal(note.textContent, 'Updated 2026-11-01 10:00:00');
});

test('Emergency contacts dialog shows Try again on failure, guards in-flight retries, and recovers on success', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	let attempt = 0;
	let resolveRetry = null;

	const { ctx, calls } = makeCtx(['emergency:read'], {
		'GET /emergency-families': () => ({
			canManageEmergency: false,
			groups: [{ id: 1, label: 'Group 1' }],
			families: [
				{ id: 'fam-1', groupId: 1, name: 'Example family', memberCount: 1, hasRecord: true, hasActiveInvite: false },
			],
		}),
		'GET /emergency-families/fam-1/contacts': () => {
			attempt += 1;
			if (attempt === 1) {
				return Promise.reject(new Error('Network timeout'));
			}
			return new Promise((resolve) => {
				resolveRetry = resolve;
			});
		},
	});

	await renderOpsSection('emergency', root, ctx);
	click([...root.querySelectorAll('button')].find((b) => b.textContent === 'Contacts'));
	await flush();

	const dialog = doc.querySelector('.clm-ops-dialog');
	const alertEl = dialog.querySelector('[role="alert"]');
	assert.ok(alertEl);
	assert.match(alertEl.textContent, /Network timeout/);

	const retryBtn = [...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Try again');
	assert.ok(retryBtn);

	// Rapid double-tap on Try again fires only one retry request.
	click(retryBtn);
	click(retryBtn);
	await flush();

	const contactCalls = calls.filter((c) => c.method === 'GET' && c.path === '/emergency-families/fam-1/contacts');
	assert.equal(contactCalls.length, 2);
	assert.match(dialog.textContent, /Loading emergency contacts/);

	resolveRetry({
		familyId: 'fam-1',
		familyName: 'Example family',
		household: { name: 'Lindiwe Khumalo', phone: '082 555 0177' },
		emergency: null,
		updatedAt: '2026-11-02 08:30:00',
	});
	await flush();

	assert.equal(dialog.querySelector('[role="alert"]'), null);
	const callLink = dialog.querySelector('a.clm-ops-call-button');
	assert.ok(callLink);
	assert.equal(callLink.getAttribute('href'), 'tel:0825550177');
	assert.equal(callLink.textContent, 'Call Lindiwe Khumalo');
});

test('Emergency contacts dialog ignores late responses after the dialog is closed', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	let resolveContacts = null;

	const { ctx } = makeCtx(['emergency:read'], {
		'GET /emergency-families': () => ({
			canManageEmergency: false,
			groups: [{ id: 1, label: 'Group 1' }],
			families: [
				{ id: 'fam-1', groupId: 1, name: 'Example family', memberCount: 1, hasRecord: true, hasActiveInvite: false },
			],
		}),
		'GET /emergency-families/fam-1/contacts': () => new Promise((resolve) => {
			resolveContacts = resolve;
		}),
	});

	await renderOpsSection('emergency', root, ctx);
	click([...root.querySelectorAll('button')].find((b) => b.textContent === 'Contacts'));
	await flush();

	const dialog = doc.querySelector('.clm-ops-dialog');
	const bodyBeforeClose = dialog.querySelector('.clm-ops-contact-body');
	click([...dialog.querySelectorAll('button')].find((b) => b.textContent === 'Close'));
	await flush();

	assert.equal(doc.querySelector('.clm-ops-dialog'), null);

	// Late response arrives after close: must not throw or populate detached body.
	resolveContacts({
		familyId: 'fam-1',
		familyName: 'Example family',
		household: { name: 'Late Contact', phone: '082 555 0188' },
		emergency: null,
		updatedAt: '2026-11-03 12:00:00',
	});
	await flush();

	assert.equal(bodyBeforeClose.querySelector('a[href^="tel:"]'), null);
	assert.doesNotMatch(bodyBeforeClose.textContent, /Late Contact/);
});
