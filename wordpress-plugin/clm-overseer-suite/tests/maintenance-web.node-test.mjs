// Run with: node --test wordpress-plugin/clm-overseer-suite/tests/maintenance-web.node-test.mjs

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { JSDOM } from 'jsdom';

import {
	createMaintenanceView,
	maintenanceDueText,
	inboxCategoryLabel,
	parseInbox,
	parseMaintenanceAssignment,
	parseMaintenanceCandidates,
	parseMaintenanceOverview,
} from '../assets/participant-web-core-v1.mjs';

const fixture = JSON.parse(
	readFileSync(new URL('../../../contracts/fixtures/mobile-maintenance-v1.json', import.meta.url), 'utf8')
);

async function flush() {
	for (let i = 0; i < 6; i += 1) {
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

function clone(value) {
	return JSON.parse(JSON.stringify(value));
}

function mountView(overviewPayload, { onRequest } = {}) {
	const dom = new JSDOM('<!doctype html><html><body><div id="host"></div></body></html>');
	const doc = dom.window.document;
	const container = doc.getElementById('host');
	const calls = [];
	const notices = [];
	const questions = [];
	const answered = [];
	const view = createMaintenanceView({
		doc,
		container,
		request: async (method, route, body, query = {}) => {
			calls.push({ method, route, body, query });
			if (onRequest) {
				const handled = await onRequest(method, route, body);
				if (handled !== undefined) return handled;
			}
			if (method === 'GET' && route === 'maintenance') return clone(overviewPayload);
			if (method === 'GET' && route === 'maintenance/candidates') return clone(fixture.candidates);
			if (method === 'POST' && route.endsWith('/checklist')) {
				const next = clone(overviewPayload.myAssignments[0]);
				if (body.status) {
					next.checklistState[body.itemId] = { status: body.status, updatedAt: '2026-12-10 11:00:00', participantId: 'p-main' };
				} else {
					delete next.checklistState[body.itemId];
				}
				next.progressTicked = Object.keys(next.checklistState).length;
				return next;
			}
			if (method === 'POST' && route.endsWith('/helper-requests')) {
				return clone(overviewPayload.myAssignments[0]);
			}
			throw new Error(`Unexpected request: ${method} ${route}`);
		},
		fetchPdf: async () => null,
		confirm: (question, proceed) => {
			questions.push(question);
			proceed();
		},
		say: (msg, level) => notices.push({ msg, level }),
		shown: () => true,
		requestsAnswered: () => answered.push(calls.length),
	});
	return { doc, container, calls, notices, questions, answered, view };
}

function findButton(container, label) {
	return Array.from(container.querySelectorAll('button')).find((b) => b.textContent.trim() === label);
}

test('parses maintenance contract fixture and routes all 4 inbox kinds', () => {
	const overview = parseMaintenanceOverview(fixture.overview);
	assert.equal(overview.currentMonth, '2026-12');
	assert.equal(overview.isManager, true);
	assert.equal(overview.canPickHelperNames, true);
	assert.equal(overview.myAssignments.length, 1);
	assert.equal(overview.myAssignments[0].cardCode, 'EX-02');
	assert.equal(overview.myAssignments[0].isHighRisk, true);
	assert.equal(overview.myAssignments[0].progressTicked, 1);
	assert.equal(overview.myAssignments[0].progressTotal, 2);
	assert.deepEqual(overview.dueCards.map(maintenanceDueText), ['Overdue: October 2026', 'Due: December 2026']);
	assert.deepEqual(overview.dueCards.map((card) => card.rowVersion), [1, 1]);
	assert.equal(overview.openRequests.length, 1);

	const candidates = parseMaintenanceCandidates(fixture.candidates);
	assert.deepEqual(
		candidates.map((c) => c.displayName),
		fixture.candidates.candidates.map((person) => person.displayName)
	);

	const assignment = parseMaintenanceAssignment(fixture.overview.myAssignments[0]);
	assert.equal(assignment.helpers[0].displayName, fixture.overview.myAssignments[0].helpers[0].displayName);

	const inbox = parseInbox({
		items: fixture.inbox.kinds.map((kind, i) => ({
			id: `m-${i}`,
			kind,
			category: fixture.inbox.category,
			title: 'Maintenance',
			body: 'Task updated.',
			targetTab: fixture.inbox.targetTab,
			occurrenceDate: '2026-12-10',
			previousDate: null,
			month: null,
			year: null,
			createdAt: '2026-12-10T09:00:00Z',
			readAt: null,
		})),
		unreadCount: 4,
		version: 'b'.repeat(64),
	});
	assert.deepEqual(inbox.items.map((item) => item.kind), fixture.inbox.kinds);
	assert.equal(inboxCategoryLabel('maintenance'), 'Maintenance');
});

test('Elder/MS main assignee loads name picker and ticks checklist items', async () => {
	const { container, calls, view } = mountView(fixture.overview);
	assert.equal(await view.load(), true);

	const openBtn = findButton(container, 'Open task card');
	assert.ok(openBtn);
	openBtn.click();
	await flush();

	assert.ok(
		calls.some((c) => c.method === 'GET' && c.route === 'maintenance/candidates' && c.query.assignmentId === 'asg-1'),
		'the names are asked for this assignment, and the query is signed apart from the path'
	);
	assert.match(container.textContent, /Dana Example/);
	assert.match(container.textContent, /Save & complete card/);

	const checkboxes = Array.from(container.querySelectorAll('input[type="checkbox"]'));
	assert.equal(checkboxes.length, 1, 'somebody already on the team is not offered again');
	checkboxes[0].checked = true;
	checkboxes[0].dispatchEvent(new checkboxes[0].ownerDocument.defaultView.Event('change'));

	const doneBtn = findButton(container, 'Done');
	assert.ok(doneBtn);
	doneBtn.click();
	await flush();

	const tickCall = calls.find((c) => c.method === 'POST' && c.route === 'maintenance/assignments/asg-1/checklist');
	assert.ok(tickCall);
	assert.deepEqual(tickCall.body, { itemId: 's1-i2', status: 'done' });
	assert.match(container.textContent, /2\/2 items/);
});

test('ticking an item keeps what was typed and the keyboard focus', async () => {
	const { container, view } = mountView(fixture.overview);
	await view.load();
	findButton(container, 'Open task card').click();
	await flush();

	const { Event } = container.ownerDocument.defaultView;
	const notes = () => container.querySelector('[data-clm-maint-key="repair-notes"]');
	notes().value = 'The example gate still squeaks.';
	notes().dispatchEvent(new Event('input'));
	const helper = () => container.querySelector('input[type="checkbox"]');
	helper().checked = true;
	helper().dispatchEvent(new Event('change'));

	findButton(container, 'Done').click();
	await flush();
	assert.match(container.textContent, /2\/2 items/);
	assert.equal(notes().value, 'The example gate still squeaks.');
	assert.equal(helper().checked, true);
	assert.equal(container.ownerDocument.activeElement?.dataset.clmMaintKey, 'tick:s1-i2:done');
});

test('non-Elder/MS main assignee never calls /candidates and submits plain-text helper request', async () => {
	const payload = clone(fixture.overview);
	payload.isManager = false;
	payload.canPickHelperNames = false;
	payload.dueCards = [];
	payload.managedAssignments = [];
	payload.openRequests = [];
	payload.cards = [];

	const { container, calls, view } = mountView(payload);
	assert.equal(await view.load(), true);

	findButton(container, 'Open task card').click();
	await flush();

	assert.equal(
		calls.some((c) => c.route.includes('candidates')),
		false,
		'non-Elder/MS publisher must NEVER request /candidates'
	);
	assert.equal(container.querySelectorAll('input[type="checkbox"]').length, 0);

	const textareas = container.querySelectorAll('textarea');
	textareas[0].value = 'Please add someone who knows gates';
	findButton(container, 'Send helper request').click();
	await flush();

	const reqCall = calls.find((c) => c.method === 'POST' && c.route === 'maintenance/assignments/asg-1/helper-requests');
	assert.ok(reqCall);
	assert.deepEqual(reqCall.body, {
		requestedParticipantIds: [],
		note: 'Please add someone who knows gates',
	});
});

test('helper sees checklist ticking but cannot complete card or request helpers', async () => {
	const payload = clone(fixture.overview);
	payload.isManager = false;
	payload.canPickHelperNames = false;
	payload.dueCards = [];
	payload.managedAssignments = [];
	payload.openRequests = [];
	payload.myAssignments[0].canComplete = false;
	payload.myAssignments[0].canRequestHelp = false;
	payload.myAssignments[0].canTickChecklist = true;

	const { container, calls, view } = mountView(payload);
	assert.equal(await view.load(), true);
	findButton(container, 'Open task card').click();
	await flush();

	assert.ok(findButton(container, 'Done'));
	assert.equal(findButton(container, 'Save & complete card'), undefined);
	assert.equal(findButton(container, 'Send helper request'), undefined);
	assert.equal(calls.some((c) => c.route.includes('candidates')), false);
});

test('manager can switch to Manage view and see due cards and open requests', async () => {
	const { container, view } = mountView(fixture.overview);
	assert.equal(await view.load(), true);

	const manageBtn = findButton(container, 'Manage (2 due)');
	assert.ok(manageBtn);
	manageBtn.click();
	await flush();

	assert.match(container.textContent, /Open helper requests \(1\)/);
	assert.match(container.textContent, /Garden tap check \(EX-01\) · Building/);
	assert.match(container.textContent, /All assignments \(1\)/);
	assert.ok(findButton(container, 'Download yearly plan PDF'));
});

/** Every control has a name a screen reader can read. */
function assertNamed(container) {
	for (const control of container.querySelectorAll('input, select, textarea')) {
		assert.ok(control.closest('label')?.querySelector('span')?.textContent.trim(), `${control.tagName} has a label`);
	}
}

function input(control, value) {
	control.value = value;
	control.dispatchEvent(new control.ownerDocument.defaultView.Event('input', { bubbles: true }));
	control.dispatchEvent(new control.ownerDocument.defaultView.Event('change', { bubbles: true }));
}

test('an overdue month can be skipped, and the card then leaves the Due list', async () => {
	let skipped = false;
	const { doc, container, calls, notices, questions, view } = mountView(fixture.overview, {
		onRequest: (method, route) => {
			if (route.endsWith('/skip-month')) {
				skipped = true;
				return {};
			}
			if (route === 'maintenance' && skipped) return { ...clone(fixture.overview), dueCards: clone(fixture.overview.dueCards.slice(1)) };
			return undefined;
		},
	});
	await view.load();
	findButton(container, 'Manage (2 due)').click();
	assert.match(container.textContent, /Overdue: October 2026/);
	assert.match(container.textContent, /Due: December 2026/);
	findButton(container, 'Skip this month').click();
	await flush();
	assert.equal(questions[0].title, 'Skip October 2026?');
	const sent = calls.find((call) => call.method === 'POST');
	assert.equal(`/${sent.route}`, fixture.skipMonth.path);
	assert.deepEqual(sent.body, fixture.skipMonth.body);
	assert.ok(findButton(container, 'Manage (1 due)'));
	assert.doesNotMatch(container.textContent, /Overdue/);
	assert.equal(doc.activeElement.dataset.clmMaintKey, 'due-title');
	assert.deepEqual(notices.at(-1), { msg: 'Skipped October 2026: Garden tap check (EX-01).', level: 'success' });
});

test('an overdue card is assigned for its own month, and a failed save keeps what was typed', async () => {
	let refuse = true;
	const { doc, container, calls, notices, view } = mountView(fixture.overview, {
		onRequest: (method, route) => {
			if (method !== 'POST' || route !== 'maintenance/assignments') return undefined;
			if (refuse) throw new Error('No connection.');
			return {};
		},
	});
	await view.load();
	findButton(container, 'Manage (2 due)').click();
	await flush();
	findButton(container, 'Assign').click();
	await flush();
	assert.equal(doc.activeElement.dataset.clmMaintKey, 'assign-title');
	assertNamed(container);
	const at = (key) => container.querySelector(`[data-clm-maint-key="${key}"]`);
	at('assign-save').click();
	await flush();
	assert.equal(notices.at(-1).msg, 'Choose the main assignee first.');
	input(at('assign-main'), 'p-helper');
	input(at('assign-note'), 'Take the made-up key.');
	at('assign-save').click();
	await flush();
	assert.equal(notices.at(-1).msg, 'No connection.');
	await view.load();
	assert.equal(at('assign-note').value, 'Take the made-up key.');
	assert.equal(at('assign-main').value, 'p-helper');
	refuse = false;
	at('assign-save').click();
	await flush();
	const sent = calls.filter((call) => call.method === 'POST').at(-1);
	assert.equal(sent.body.scheduledMonth, '2026-10');
	assert.equal(sent.body.mainAssigneeId, 'p-helper');
	assert.equal(at('assign-note'), null);
});

test('a request with only a note gets the helpers the manager chooses', async () => {
	const payload = clone(fixture.overview);
	payload.openRequests[0].requestedPeople = [];
	const { container, calls, notices, view } = mountView(payload, { onRequest: (method, route) => (route.endsWith('/handle') ? {} : undefined) });
	await view.load();
	findButton(container, 'Manage (2 due)').click();
	await flush();
	findButton(container, 'Approve & add').click();
	await flush();
	assert.equal(notices.at(-1).msg, 'Choose the helpers to add first.');
	const tick = container.querySelector('[data-clm-maint-key="request:req-1:p-elder-pick"]');
	tick.checked = true;
	tick.dispatchEvent(new container.ownerDocument.defaultView.Event('change'));
	findButton(container, 'Approve & add').click();
	await flush();
	assert.deepEqual(calls.find((call) => call.route.endsWith('/handle')).body, { decision: 'approve', addHelperIds: ['p-elder-pick'] });
});

test('after completion a team member can no longer change ticks; a manager can until it is recorded', async () => {
	const payload = clone(fixture.overview);
	for (const list of [payload.myAssignments, payload.managedAssignments]) list[0].status = 'completed';
	const open = async (overview) => {
		const { container, view } = mountView(overview);
		await view.load();
		findButton(container, 'Open task card').click();
		await flush();
		return container;
	};
	assert.ok(findButton(await open(payload), 'Done'));
	const member = await open({ ...payload, isManager: false, managedAssignments: [] });
	assert.equal(findButton(member, 'Done'), undefined);
	assert.match(member.textContent, /ticks can no longer be changed/);
	for (const list of [payload.myAssignments, payload.managedAssignments]) list[0].status = 'recorded';
	assert.equal(findButton(await open(payload), 'Done'), undefined);
});

test('an empty plan says so, and where cards are added', async () => {
	const { container, view } = mountView({ ...clone(fixture.overview), cards: [], dueCards: [], managedAssignments: [], myAssignments: [], openRequests: [] });
	await view.load();
	assert.match(container.textContent, /You have no task cards right now/);
	findButton(container, 'Manage (0 due)').click();
	assert.match(container.textContent, /The yearly plan is empty/);
	assert.match(container.textContent, /“Add a card”, or “Import PDF cards”/);
	assert.equal(findButton(container, 'Download yearly plan PDF'), undefined);
});

test('the focus goes to the opened card and back to its button, and every control has a label', async () => {
	const { doc, container, view } = mountView(fixture.overview);
	await view.load();
	findButton(container, 'Open task card').click();
	await flush();
	assert.equal(doc.activeElement.textContent, 'Example gate check (EX-02)');
	assertNamed(container);
	findButton(container, 'Back to list').click();
	assert.equal(doc.activeElement.dataset.clmMaintKey, 'open:asg-1');
});

test('after a 409 the cards are read again with their new revision, and what was typed stays', async () => {
	const overview = clone(fixture.overview);
	const { container, calls, notices, view } = mountView(overview, {
		onRequest: async (method, route, body) => {
			if (!route.endsWith('/skip-month') || body.rowVersion === 2) return route.endsWith('/skip-month') ? {} : undefined;
			overview.cards.find((card) => card.id === 'card-garden-tap').rowVersion = 2;
			throw Object.assign(new Error('This task card was updated by someone else.'), { status: 409, code: 'stale_version' });
		},
	});
	await view.load();
	findButton(container, 'Manage (2 due)').click();
	findButton(container, 'Assign').click();
	await flush();
	const note = () => container.querySelector('[data-clm-maint-key="assign-note"]');
	note().value = 'Typed before.';
	note().dispatchEvent(new container.ownerDocument.defaultView.Event('input'));
	const skip = () => container.querySelector('[data-clm-maint-key="skip:card-garden-tap"]').click();
	skip();
	await flush();
	assert.ok(notices.some((notice) => notice.msg.includes('updated by someone else')));
	assert.equal(note().value, 'Typed before.');
	skip();
	await flush();
	assert.deepEqual(calls.filter((call) => call.route.endsWith('/skip-month')).map((call) => call.body.rowVersion), [1, 2]);
});

test('held, nothing of the cards is on the page; the next load brings back the card with what was typed', async () => {
	const { container, view } = mountView(fixture.overview);
	await view.load();
	findButton(container, 'Open task card').click();
	const notes = () => container.querySelector('[data-clm-maint-key="repair-notes"]');
	notes().value = 'The example gate squeaks.';
	notes().dispatchEvent(new container.ownerDocument.defaultView.Event('input'));
	view.hold();
	assert.equal(container.textContent, '');
	await view.load();
	assert.equal(notes().value, 'The example gate squeaks.');
	view.clear();
	await view.load();
	assert.equal(notes(), null);
});

test('an overdue card somebody has names that person, and Open shows the assignment', async () => {
	const payload = clone(fixture.overview);
	payload.dueCards[0] = { ...fixture.dueCardSomebodyHas, cardId: 'card-garden-tap', assignmentId: 'asg-1' };
	const { doc, container, view } = mountView(payload);
	await view.load();
	findButton(container, 'Manage (2 due)').click();
	assert.match(container.textContent, /Alex Example has this card/);
	const at = (key) => container.querySelector(`[data-clm-maint-key="${key}"]`);
	assert.equal(at('assign:card-garden-tap'), null);
	assert.ok(at('skip:card-garden-tap'));
	assert.ok(at('assign:card-notice-frame'));
	at('due-open:card-garden-tap').click();
	assert.equal(doc.activeElement.textContent, 'Example gate check (EX-02)');
});

test('a card given out meanwhile closes its form and says who has it', async () => {
	const overview = clone(fixture.overview);
	const { container, notices, view } = mountView(overview, {
		onRequest: (method, route) => {
			if (method !== 'POST' || route !== 'maintenance/assignments') return undefined;
			Object.assign(overview.dueCards[0], { assignedTo: 'Robin Example', assignmentId: 'asg-1' });
			throw Object.assign(new Error('Robin Example already has this task card.'), { status: 409, code: 'already_assigned' });
		},
	});
	await view.load();
	findButton(container, 'Manage (2 due)').click();
	await flush();
	findButton(container, 'Assign').click();
	await flush();
	input(container.querySelector('[data-clm-maint-key="assign-main"]'), 'p-helper');
	container.querySelector('[data-clm-maint-key="assign-save"]').click();
	await flush();
	assert.equal(notices.at(-1).msg, 'Robin Example already has this task card.');
	assert.match(container.textContent, /Robin Example has this card/);
	assert.equal(container.querySelector('[data-clm-maint-key="assign-save"]'), null);
});

test('a manager cancels an assignment after a question; it leaves My tasks, and a publisher has no such button', async () => {
	const overview = clone(fixture.overview);
	const { container, calls, questions, notices, answered, view } = mountView(overview, {
		onRequest: (method, route) => {
			if (!route.endsWith('/cancel')) return undefined;
			for (const list of [overview.myAssignments, overview.managedAssignments]) Object.assign(list[0], { status: 'cancelled', rowVersion: 3 });
			return clone(overview.managedAssignments[0]);
		},
	});
	await view.load();
	findButton(container, 'Open task card').click();
	findButton(container, 'Cancel assignment').click();
	await flush();
	assert.deepEqual([questions[0].title, questions[0].body, questions[0].confirmLabel], ['Cancel this task card?', 'Alex Example and the helpers no longer see it.', 'Cancel assignment']);
	const sent = calls.find((call) => call.method === 'POST');
	assert.equal(`/${sent.route}`, fixture.cancel.path);
	assert.deepEqual(sent.body, fixture.cancel.body);
	assert.equal(notices.at(-1).msg, 'Assignment cancelled: Example gate check (EX-02).');
	assert.ok(findButton(container, 'My tasks (0)'));
	assert.equal(answered.length, 1);
	findButton(container, 'Manage (2 due)').click();
	findButton(container, 'Open task card').click();
	assert.equal(findButton(container, 'Cancel assignment'), undefined, 'only once');

	const member = mountView({ ...clone(fixture.overview), isManager: false });
	await member.view.load();
	findButton(member.container, 'Open task card').click();
	assert.equal(findButton(member.container, 'Cancel assignment'), undefined);
});

test('completing waits for a tick on its way, and after a 409 keeps what was typed and sends the new revision', async () => {
	const overview = clone(fixture.overview);
	let answerTick;
	const ticked = new Promise((resolve) => { answerTick = resolve; });
	const { container, calls, answered, view } = mountView(overview, {
		onRequest: async (method, route, body) => {
			if (route.endsWith('/checklist')) {
				await ticked;
				return { ...clone(overview.myAssignments[0]), rowVersion: 3 };
			}
			if (!route.endsWith('/complete')) return undefined;
			if (body.rowVersion === 7) return { ...clone(overview.myAssignments[0]), status: 'completed', rowVersion: 8 };
			for (const list of [overview.myAssignments, overview.managedAssignments]) list[0].rowVersion = 7;
			throw Object.assign(new Error('This assignment was updated by someone else.'), { status: 409, code: 'stale_version' });
		},
	});
	await view.load();
	findButton(container, 'Open task card').click();
	const notes = () => container.querySelector('[data-clm-maint-key="repair-notes"]');
	input(notes(), 'The example gate still squeaks.');
	findButton(container, 'Done').click();
	findButton(container, 'Save & complete card').click();
	await flush();
	const completions = () => calls.filter((call) => call.route.endsWith('/complete'));
	assert.equal(completions().length, 0, 'the tick is answered first');
	answerTick();
	await flush();
	assert.equal(notes().value, 'The example gate still squeaks.');
	assert.equal(completions().length, 1);
	findButton(container, 'Save & complete card').click();
	await flush();
	assert.deepEqual(completions().map((call) => call.body.rowVersion), [3, 7]);
	assert.equal(completions()[1].body.repairNotes, 'The example gate still squeaks.');
	assert.equal(answered.length, 2);
});

test('a time that is no number is said, and the card is not completed without it', async () => {
	const overview = clone(fixture.overview);
	overview.myAssignments[0].canComplete = true;
	const { container, calls, notices, view } = mountView(overview);
	await view.load();
	await flush();
	if (!findButton(container, 'Save & complete card')) Array.from(container.querySelectorAll('button')).find((b) => /^Open/.test(b.textContent.trim())).click();
	const minutes = container.querySelector('input[type="number"][max="10080"]');
	Object.defineProperty(minutes, 'validity', { value: { badInput: true } });
	findButton(container, 'Save & complete card').click();
	await flush();
	assert.equal(notices.at(-1).msg, 'Enter the time in minutes as a whole number, or leave it empty.');
	assert.equal(calls.some((call) => call.route.endsWith('/complete')), false);
});

test('a refresh by hand asks for the names again', async () => {
	const { container, calls, view } = mountView(fixture.overview);
	const asked = () => calls.filter((call) => call.route === 'maintenance/candidates').length;
	await view.load();
	await flush();
	findButton(container, 'Open task card')?.click();
	await flush();
	const first = asked();
	assert.ok(first > 0);
	await view.load({ quiet: true });
	await flush();
	assert.equal(asked(), first, 'not after every change');
	await view.load();
	await flush();
	assert.ok(asked() > first);
});

test('somebody asked for who has left the list meanwhile is not sent with the answer', async () => {
	const payload = clone(fixture.overview);
	payload.openRequests[0].requestedPeople = [{ participantId: 'p-gone', displayName: 'Jamie Example' }, { participantId: 'p-helper', displayName: 'Robin Example' }];
	const { container, calls, answered, view } = mountView(payload, { onRequest: (method, route) => (route.endsWith('/handle') ? {} : undefined) });
	await view.load();
	findButton(container, 'Manage (2 due)').click();
	// Also before the names are there.
	findButton(container, 'Approve & add').click();
	await flush();
	assert.deepEqual(calls.find((call) => call.route.endsWith('/handle')).body, { decision: 'approve', addHelperIds: ['p-helper'] });
	assert.equal(answered.length, 1);
});

test('two due cards with one title are told apart by their code, also in the names of their buttons', async () => {
	const payload = clone(fixture.overview);
	payload.dueCards[1].title = payload.dueCards[0].title;
	const { container, view } = mountView(payload);
	await view.load();
	findButton(container, 'Manage (2 due)').click();
	const names = Array.from(container.querySelectorAll('button')).filter((control) => control.textContent === 'Assign').map((control) => control.getAttribute('aria-label'));
	assert.match(container.textContent, /Garden tap check \(EX-01\).*Garden tap check \(EX-03\)/);
	assert.match(names[0], /Garden tap check \(EX-01\), October 2026/);
	assert.match(names[1], /Garden tap check \(EX-03\), December 2026/);
});

test('a card with one item says "1 item"', async () => {
	const payload = clone(fixture.overview);
	Object.assign(payload.myAssignments[0], { progressTicked: 0, progressTotal: 1 });
	const { container, view } = mountView(payload);
	await view.load();
	assert.match(container.textContent, /0\/1 item(?!s)/);
	findButton(container, 'Open task card').click();
	assert.match(container.textContent, /0\/1 item(?!s)/);
});

test('the card an Inbox message is about opens with its heading focused, and what was typed stays', async () => {
	const payload = clone(fixture.overview);
	payload.managedAssignments.push({ ...clone(payload.managedAssignments[0]), id: 'asg-9', cardTitle: 'Example lamp check', cardCode: 'EX-09' });
	const { doc, container, notices, view } = mountView(payload);
	await view.load();
	findButton(container, 'Open task card').click();
	input(container.querySelector('[data-clm-maint-key="repair-notes"]'), 'The example gate squeaks.');
	view.openNext('asg-9');
	assert.equal(container.textContent, '', 'the other card is not shown meanwhile');
	assert.equal(await view.load(), true);
	assert.equal(doc.activeElement.textContent, 'Example lamp check (EX-09)');
	findButton(container, 'Back to list').click();
	assert.ok(findButton(container, 'Download yearly plan PDF'), 'the list it is in');
	view.openNext('asg-1');
	await view.load();
	assert.equal(container.querySelector('[data-clm-maint-key="repair-notes"]').value, 'The example gate squeaks.');
	await view.load();
	assert.equal(notices.length, 0);
});

test('the list shows, with a message, when the card of an Inbox message is gone', async () => {
	const { container, notices, view } = mountView(fixture.overview);
	view.openNext('asg-gone');
	assert.equal(await view.load(), false);
	assert.ok(findButton(container, 'Open task card'));
	assert.deepEqual(notices, [{ msg: 'That task card is not here any more. These are the task cards there are now.', level: 'info' }]);
	assert.equal(await view.load(), true, 'said once');
});

test('an Inbox message keeps the task card it is about; one that cannot be read is left out', () => {
	const item = (id, assignmentId) => ({
		id, kind: 'maintenance_assigned', category: 'maintenance', title: 'Maintenance task assigned', body: 'Example gate check', targetTab: 'assignments',
		createdAt: '2026-12-10T09:00:00Z', readAt: null, ...(assignmentId === undefined ? {} : { assignmentId })
	});
	const inbox = parseInbox({ items: [item('m-1', 'asg-1'), item('m-2'), item('m-3', 'not an id!')], unreadCount: 3, version: 'b'.repeat(64) });
	assert.deepEqual(inbox.items.map((entry) => entry.assignmentId), ['asg-1', undefined, undefined]);
});
