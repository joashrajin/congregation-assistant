// WordPress console Maintenance task cards (assets/admin-app.js, renderMaintenance).
import assert from 'node:assert/strict';
import test from 'node:test';
import { contractFixture, deferred, json, startConsole, waitFor } from './admin-console-harness.mjs';

const fixture = contractFixture('mobile-maintenance-v1.json');

/** Maintenance::console() for the shared fixture's tasks. */
function consoleAnswer(extra = {}) {
	const { overview, candidates } = fixture;
	return {
		year: 2026, today: '2026-12-10', currentMonth: overview.currentMonth, canChooseContacts: true, contacts: overview.contacts,
		categories: overview.categories, congregations: overview.congregations, pdfStorageReady: false, cards: overview.cards,
		dueCards: overview.dueCards, assignments: overview.managedAssignments, openRequests: overview.openRequests,
		yearlySchedule: {
			year: 2026,
			categories: [{ key: 'civil', label: 'Civil', cards: [{ cardId: 'card-gate', title: 'Example gate check', frequencyMonths: 12, scheduledMonths: [12], monthStates: { 12: 'in_progress' }, isHighRisk: true, congregationId: null, currentAssigneeName: 'Alex Example' }] }]
		},
		candidates: candidates.candidates, ...extra
	};
}

async function open(t, answer = () => null, extra = {}, start = {}) {
	const page = startConsole(t, {
		...start,
		module: 'maintenance',
		answer: (request) => (request.method === 'GET' && request.path.startsWith('maintenance') && !request.path.includes('pdf') ? json(consoleAnswer(extra)) : answer(request))
	});
	await waitFor(() => page.hasButton('Yearly plan (2026)'), 'the maintenance page');
	return page;
}

test('every part of the page opens, with the task cards of the shared fixture', async (t) => {
	const page = await open(t);
	assert.match(page.mount.textContent, /Kingdom Hall Contact & Assistant/);
	assert.match(page.mount.textContent, /Due \(2\)/);
	page.button('Assign: Garden tap check (EX-01)').click();
	assert.match(page.mount.textContent, /Main assignee/);
	page.button('Assignments and requests (1)').click();
	assert.match(page.mount.textContent, /Open helper requests \(1\)/);
	page.button('Edit team: Example gate check (EX-02)').click();
	assert.match(page.mount.textContent, /Edit assignment: Example gate check \(EX-02\)/);
	page.button(`Task cards (${fixture.overview.cards.length})`).click();
	page.button('Add a card').click();
	assert.match(page.mount.textContent, /Frequency \(months\)/);
	assert.equal(page.mount.querySelectorAll('input[type="file"]').length, 1);
});

test('ticking an item keeps the notes that are being typed', async (t) => {
	const page = await open(t, (request) => {
		if (!request.path.endsWith('/checklist')) return null;
		const next = structuredClone(fixture.overview.managedAssignments[0]);
		next.checklistState[request.body.itemId] = { status: request.body.status };
		next.progressTicked = 2;
		return json(next);
	});
	page.button('Assignments and requests (1)').click();
	page.button('Open checklist: Example gate check (EX-02)').click();
	const notes = () => page.mount.querySelector('.clm-maint-complete-box textarea');
	page.set(notes(), 'The example gate still squeaks.');
	Array.from(page.mount.querySelectorAll('button')).find((item) => item.textContent === 'Done').click();
	await waitFor(() => page.mount.textContent.includes('2/2 items'), 'the ticked item');
	assert.equal(notes().value, 'The example gate still squeaks.');
	assert.deepEqual(page.writes().map((request) => request.body), [{ itemId: 's1-i2', status: 'done' }]);
});

test('cancelling a task asks first', async (t) => {
	const page = await open(t, () => json(fixture.overview.managedAssignments[0]));
	page.button('Assignments and requests (1)').click();
	page.answerConfirm(false);
	page.button('Cancel assignment: Example gate check (EX-02)').click();
	await waitFor(() => page.confirms.length === 1, 'the question');
	assert.match(JSON.stringify(page.confirms[0]), /Alex Example and the helpers no longer see it\./);
	assert.equal(page.writes().length, 0);
	page.answerConfirm(true);
	page.button('Cancel assignment: Example gate check (EX-02)').click();
	await waitFor(() => page.writes().length === 1, 'the cancelled task');
	assert.match(page.writes()[0].path, /\/cancel$/);
	assert.deepEqual(page.writes()[0].body, fixture.cancel.body);
});

test('the Due list names the overdue month, which can be skipped', async (t) => {
	const page = await open(t, (request) => (request.path.endsWith('/skip-month') ? json({}) : null));
	assert.match(page.mount.textContent, /Overdue: October 2026/);
	assert.match(page.mount.textContent, /Due: December 2026/);
	page.answerConfirm(true);
	page.button('Skip this month: Garden tap check (EX-01), October 2026').click();
	await waitFor(() => page.writes().length === 1, 'the skipped month');
	assert.equal(`/${page.writes()[0].path}`, fixture.skipMonth.path);
	assert.deepEqual(page.writes()[0].body, fixture.skipMonth.body);
});

test('a new site starts empty and offers the two ways to add cards', async (t) => {
	const page = await open(t, () => null, { cards: [], dueCards: [], assignments: [], openRequests: [], yearlySchedule: { year: 2026, categories: [] } });
	assert.match(page.mount.textContent, /The yearly plan is empty/);
	page.button('Add a card').click();
	assert.ok(page.mount.querySelector('.clm-maint-editor'));
	page.button('Import PDF cards').click();
	assert.equal(page.mount.ownerDocument.activeElement.type, 'file');
	assert.equal(page.hasButton('Restore missing standard cards'), false);
});

test('a card that could not be saved keeps what was typed', async (t) => {
	const page = await open(t, (request) => (request.method === 'POST' ? json({ message: 'The database is busy.' }, 500) : null));
	page.button(`Task cards (${fixture.overview.cards.length})`).click();
	page.button('Add a card').click();
	const title = page.mount.querySelector('.clm-maint-editor input[type="text"]');
	page.set(title, 'Made-up bench check');
	page.button('Add card').click();
	await waitFor(() => page.mount.textContent.includes('The database is busy.'), 'the reason');
	assert.equal(title.isConnected, true);
	assert.equal(title.value, 'Made-up bench check');
	assert.equal(page.button('Add card').disabled, false);
});

test('several PDF cards are checked first, and only the ones that were not saved stay, with what was typed', async (t) => {
	let refuse = 'EX-05';
	const page = await open(t, (request) => {
		if (!request.path.endsWith('/import')) return null;
		return request.body.cards[0].code === refuse ? json({ message: 'The database is busy.' }, 500) : json({ created: 1, updated: 0 });
	}, {}, {
		config: { maintenanceAssets: { importerUrl: 'x', pdfJsUrl: 'x', pdfWorkerUrl: 'x' } },
		globals: {
			__clmMaintenanceImporter: {
				parseTaskCardPdfFile: async (file) => {
					if (file.name === 'broken.pdf') throw new Error('No PDF.');
					return { title: 'Made-up card', code: file.name.slice(0, 5), isHighRisk: false, reminders: [], checklist: [{ heading: 'PART', items: [{ id: 's1-i1', text: 'Look at it.' }], notes: [] }], fileName: file.name, sourcePdfBase64: null, sourcePdfTooLarge: false };
				}
			}
		}
	});
	page.button(`Task cards (${fixture.overview.cards.length})`).click();
	const files = page.mount.querySelector('input[type="file"]');
	Object.defineProperty(files, 'files', { value: ['EX-04.pdf', 'EX-05.pdf', 'broken.pdf'].map((name) => ({ name })) });
	files.dispatchEvent(new page.window.Event('change'));
	await waitFor(() => page.hasButton('Save 2 cards'), 'the two cards');
	assert.match(page.mount.textContent, /Could not be read: broken\.pdf/);
	assert.equal(page.writes().length, 0);
	const rows = () => [...page.mount.querySelectorAll('.clm-maint-import-row')];
	page.set(rows()[1].querySelector('input[type="text"]'), 'Made-up card, changed');
	// Another part of the page and back: nothing is lost.
	page.button('Yearly plan (2026)').click();
	page.button(`Task cards (${fixture.overview.cards.length})`).click();
	page.button('Save 2 cards').click();
	await waitFor(() => page.hasButton('Save 1 card'), 'the card that is left');
	assert.match(rows()[0].textContent, /The database is busy/);
	assert.equal(rows()[0].querySelector('input[type="text"]').value, 'Made-up card, changed');
	refuse = '';
	page.button('Save 1 card').click();
	await waitFor(() => page.writes().length === 3 && page.mount.textContent.includes('1 card saved.'), 'the saved card');
	assert.deepEqual(page.writes().map((request) => request.body.cards[0].title), ['Made-up card', 'Made-up card, changed', 'Made-up card, changed']);
});

/** Opens the PDF import with cards as the importer reads them, by file name. */
async function importCards(t, cards, { answer = () => null, extra = {} } = {}) {
	const page = await open(t, answer, extra, {
		config: { maintenanceAssets: { importerUrl: 'x', pdfJsUrl: 'x', pdfWorkerUrl: 'x' } },
		globals: {
			__clmMaintenanceImporter: {
				parseTaskCardPdfFile: async (file) => {
					if (cards[file.name] instanceof Error) throw cards[file.name];
					return { title: 'Made-up card', code: '', isHighRisk: false, reminders: [], checklist: [], fileName: file.name, sourcePdfBase64: null, sourcePdfTooLarge: false, ...cards[file.name] };
				}
			}
		}
	});
	page.button(`Task cards (${(extra.cards || fixture.overview.cards).length})`).click();
	const files = page.mount.querySelector('input[type="file"]');
	Object.defineProperty(files, 'files', { value: Object.keys(cards).map((name) => ({ name })) });
	files.dispatchEvent(new page.window.Event('change'));
	await waitFor(() => !files.disabled && /read\./.test(page.mount.textContent) || /Could not be read/.test(page.mount.textContent), 'the files');
	const row = (index = 0) => page.mount.querySelectorAll('.clm-maint-import-row')[index];
	return { page, row, control: (name, index) => row(index).querySelector(`[name="maintenance-import-${name}"]`), areas: (index) => [...row(index).querySelectorAll('textarea')] };
}

test('a PDF for a card that exists says so, and keeps what the PDF does not say', async (t) => {
	const { page, row, control, areas } = await importCards(t, { 'Example gate check.pdf': { title: 'Example gate checks' } }, {
		answer: (request) => (request.path.endsWith('/import') ? json({ created: 0, updated: 1 }) : null)
	});
	assert.match(row().textContent, /This replaces the reminders and checklist of “Example gate check”\./);
	assert.equal(control('target').value, 'card-gate');
	assert.equal(control('category').value, 'civil');
	assert.match(areas()[0].value, /Made-up reminder/);
	assert.match(areas()[1].value, /Open and close the example gate\./);

	// Another card is chosen: its own category and text, and nothing of the first one.
	page.set(control('target'), 'card-garden-tap');
	assert.match(row().textContent, /checklist of “Garden tap check”/);
	assert.equal(control('category').value, 'building');
	assert.deepEqual(areas().map((area) => area.value), ['', '']);
	page.set(areas()[1], 'Turn the made-up tap.');
	page.set(control('target'), 'card-gate');
	assert.equal(areas()[1].value, 'Turn the made-up tap.', 'what was typed stays');

	page.button('Save 1 card').click();
	await waitFor(() => page.writes().length === 1, 'the saved card');
	const [sent] = page.writes()[0].body.cards;
	assert.equal(sent.targetCardId, 'card-gate');
	assert.equal(sent.category, 'civil');
	assert.equal(sent.isHighRisk, true);
	assert.match(sent.reminders[0], /Made-up reminder/);
});

test('a new card is not said to replace one, and a file that is refused says why', async (t) => {
	const { page, row, control } = await importCards(t, {
		'new.pdf': { title: 'Made-up bench check' },
		'handbook.pdf': Object.assign(new Error('it is larger than 25 MB'), { name: 'TaskCardPdfError' })
	});
	assert.doesNotMatch(row().textContent, /This replaces/);
	assert.equal(control('target').value, 'new');
	assert.equal(control('category').value, 'general');
	assert.match(page.mount.textContent, /Could not be read: handbook\.pdf \(it is larger than 25 MB\)/);
});

test('the high-risk mark follows the card that is chosen, and a tick made by hand stays', async (t) => {
	const { page, row, control } = await importCards(t, { 'Example gate check.pdf': { title: 'Example gate check' } });
	const risk = () => row().querySelector('input[type="checkbox"]');
	assert.equal(control('target').value, 'card-gate');
	assert.equal(risk().checked, true);
	page.set(control('target'), 'new');
	assert.equal(risk().checked, false, 'the mark was of the other card');
	risk().click();
	page.set(control('target'), 'card-garden-tap');
	assert.equal(risk().checked, true);
});

test('a PDF that says high risk keeps its mark with every card', async (t) => {
	const { page, row, control } = await importCards(t, { 'Example gate check.pdf': { title: 'Example gate check', isHighRisk: true } });
	page.set(control('target'), 'new');
	assert.equal(row().querySelector('input[type="checkbox"]').checked, true);
});

test('a card is assigned for the month it waits for, also from the list of cards', async (t) => {
	const page = await open(t);
	page.button(`Task cards (${fixture.overview.cards.length})`).click();
	page.button('Assign: Garden tap check (EX-01)').click();
	assert.equal(page.mount.querySelector('.clm-maint-editor input[type="month"]').value, '2026-10');
	page.button('Assign: Example gate check (EX-02)').click();
	assert.equal(page.mount.querySelector('.clm-maint-editor input[type="month"]').value, '2026-12');
});

test('a time that is no number is said, and the card is not completed without it', async (t) => {
	const page = await open(t);
	page.button('Assignments and requests (1)').click();
	const box = () => page.mount.querySelector('.clm-maint-complete-box');
	if (!box()) page.mount.querySelector('[data-clm-maint-key^="expand:"]').click();
	const [minutes] = box().querySelectorAll('input[type="number"]');
	Object.defineProperty(minutes, 'validity', { value: { badInput: true } });
	page.button('Save & complete card').click();
	assert.match(page.mount.ownerDocument.body.textContent, /Enter the time in minutes as a whole number, or leave it empty\./);
	assert.equal(page.writes().length, 0);
	assert.equal(page.mount.ownerDocument.activeElement, minutes);
});

test('a note of a PDF keeps its own prefix, through the text box and back', async (t) => {
	const { page, areas } = await importCards(t, {
		'new.pdf': { title: 'Made-up bench check', checklist: [{ heading: 'PART', items: [{ id: 's1-i1', text: 'Look at it.' }], notes: ['NOTE: Close it again.', 'Made-up note.'] }] }
	}, { answer: (request) => (request.path.endsWith('/import') ? json({ created: 1, updated: 0 }) : null) });
	assert.equal(areas()[1].value, '[PART]\nLook at it.\nNOTE: Close it again.\nNote: Made-up note.');
	page.button('Save 1 card').click();
	await waitFor(() => page.writes().length === 1, 'the saved card');
	assert.deepEqual(page.writes()[0].body.cards[0].checklist[0].notes, ['NOTE: Close it again.', 'Note: Made-up note.']);
});

test('the helpers chosen for a request stay when the page is drawn again', async (t) => {
	const page = await open(t, () => json({}));
	page.button('Assignments and requests (1)').click();
	const tick = (id) => page.mount.querySelector(`.clm-maint-request-box input[value="${id}"]`);
	tick('p-elder-pick').click();
	tick('p-helper').click();
	page.button('Open checklist: Example gate check (EX-02)').click();
	assert.deepEqual([tick('p-elder-pick').checked, tick('p-helper').checked], [false, true]);
	page.button('Approve & add').click();
	await waitFor(() => page.writes().length === 1, 'the answer');
	assert.deepEqual(page.writes()[0].body, { decision: 'approve', addHelperIds: ['p-helper'] });
});

test('after a 409 the page is read again, so the next try sends the new revision, and an open form stays', async (t) => {
	const cards = structuredClone(fixture.overview.cards);
	const page = await open(t, (request) => {
		if (!request.path.endsWith('/skip-month')) return null;
		const card = cards.find((item) => item.id === 'card-garden-tap');
		if (request.body.rowVersion === 2) return json({});
		card.rowVersion = 2;
		return json({ message: 'This task card was updated by someone else. Reload and try again.', code: 'stale_version' }, 409);
	}, { cards });
	page.button('Assign: Garden tap check (EX-01)').click();
	const note = page.mount.querySelector('.clm-maint-editor textarea');
	page.set(note, 'Typed before.');
	page.answerConfirm(true);
	const skip = () => page.button('Skip this month: Garden tap check (EX-01), October 2026');
	const first = skip();
	first.click();
	await waitFor(() => page.mount.textContent.includes('updated by someone else') && !first.isConnected, 'the page to be read again');
	assert.equal(note.isConnected, true);
	assert.equal(note.value, 'Typed before.');
	skip().click();
	await waitFor(() => page.writes().length === 2, 'the second try');
	assert.deepEqual(page.writes().map((request) => request.body.rowVersion), [1, 2]);
});

test('an overdue card somebody has names that person, and Open shows the assignment', async (t) => {
	const dueCards = structuredClone(fixture.overview.dueCards);
	Object.assign(dueCards[0], { assignedTo: 'Alex Example', assignmentId: 'asg-1' });
	const page = await open(t, () => null, { dueCards });
	assert.match(page.mount.textContent, /Alex Example has this card/);
	assert.equal(page.hasButton('Assign: Garden tap check (EX-01)'), false);
	assert.equal(page.hasButton('Assign: Example frame dusting (EX-03)'), true);
	page.button('Open: Garden tap check (EX-01)').click();
	assert.ok(page.mount.querySelector('.clm-maint-complete-box'));
	assert.equal(page.mount.ownerDocument.activeElement.dataset.clmMaintKey, 'expand:asg-1');
});

test('an archived card can be restored, not assigned', async (t) => {
	const cards = structuredClone(fixture.overview.cards);
	cards[0].active = false;
	const page = await open(t, () => null, { cards });
	page.button(`Task cards (${cards.length})`).click();
	assert.equal(page.hasButton('Assign: Example gate check (EX-02)'), false);
	assert.equal(page.hasButton('Restore: Example gate check (EX-02)'), true);
	assert.equal(page.hasButton('Assign: Garden tap check (EX-01)'), true);
});

test('the contacts are saved over what the page showed; a change made meanwhile is shown instead', async (t) => {
	const extra = { contacts: { ...fixture.overview.contacts, khcId: 'p-helper', assistantId: null } };
	const page = await open(t, (request) => {
		if (request.path !== 'maintenance/contacts') return null;
		extra.contacts = { ...extra.contacts, assistantId: 'p-elder-pick', updatedAt: '2026-12-10 12:00:00' };
		return json({ message: 'Somebody else changed the Kingdom Hall Contact or the Assistant.', code: 'stale_version' }, 409);
	}, extra);
	const assistant = () => page.mount.querySelector('[name="maintenance-assistant"]');
	page.button('Save contacts').click();
	await waitFor(() => assistant().value === 'p-elder-pick', 'the people chosen meanwhile');
	assert.deepEqual(page.writes()[0].body, { khcId: 'p-helper', assistantId: null, expectedUpdatedAt: '2026-12-01 09:00:00' });
	assert.match(page.mount.textContent, /Somebody else changed/);
	page.button('Save contacts').click();
	await waitFor(() => page.writes().length === 2, 'the second try');
	assert.equal(page.writes()[1].body.expectedUpdatedAt, '2026-12-10 12:00:00');
});

test('completing waits for a tick on its way, and after a 409 keeps what was typed and sends the new revision', async (t) => {
	const assignments = structuredClone(fixture.overview.managedAssignments);
	const tick = deferred();
	const page = await open(t, async (request) => {
		if (request.path.endsWith('/checklist')) {
			await tick.promise;
			return json({ ...structuredClone(assignments[0]), rowVersion: 3 });
		}
		if (!request.path.endsWith('/complete')) return null;
		if (request.body.rowVersion === 7) return json(assignments[0]);
		assignments[0].rowVersion = 7;
		return json({ message: 'This assignment was updated by someone else.', code: 'stale_version' }, 409);
	}, { assignments });
	page.button('Assignments and requests (1)').click();
	page.button('Open checklist: Example gate check (EX-02)').click();
	const notes = () => page.mount.querySelector('.clm-maint-complete-box textarea');
	page.set(notes(), 'The example gate still squeaks.');
	Array.from(page.mount.querySelectorAll('button')).find((item) => item.textContent === 'Done').click();
	page.button('Save & complete card').click();
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(page.writes().length, 1, 'the tick is answered first');
	tick.resolve();
	await waitFor(() => page.mount.textContent.includes('updated by someone else'), 'the refusal');
	await new Promise((resolve) => setTimeout(resolve, 20));
	assert.equal(notes().value, 'The example gate still squeaks.');
	page.button('Save & complete card').click();
	await waitFor(() => page.writes().length === 3, 'the second try');
	assert.deepEqual(page.writes().slice(1).map((request) => request.body.rowVersion), [3, 7]);
	assert.equal(page.writes()[2].body.repairNotes, 'The example gate still squeaks.');
});

test('a PDF with another code is a new card, also with the title of one there is', async (t) => {
	const { page, control } = await importCards(t, { 'gate.pdf': { title: 'Example gate check', code: 'EX-22' } }, {
		answer: (request) => (request.path.endsWith('/import') ? json({ created: 1, updated: 0 }) : null)
	});
	assert.equal(control('target').value, 'new');
	assert.doesNotMatch(page.mount.textContent, /This replaces/);
	page.button('Save 1 card').click();
	await waitFor(() => page.writes().length === 1, 'the saved card');
	const [sent] = page.writes()[0].body.cards;
	assert.equal(sent.createNew, true);
	assert.equal('targetCardId' in sent, false);
});

test('the match follows the code until the manager chooses, and a code that is taken is said before and after saving', async (t) => {
	const { page, row, control } = await importCards(t, { 'new.pdf': { title: 'Made-up bench check' } }, {
		answer: (request) => (request.path.endsWith('/import') ? json({ message: '“Garden tap check” already has the code EX-01.', code: 'card_exists' }, 409) : null)
	});
	page.set(row().querySelectorAll('input[type="text"]')[1], 'ex \u2013 01');
	assert.equal(control('target').value, 'card-garden-tap');
	page.set(control('target'), 'new');
	assert.match(row().textContent, /“Garden tap check” already has this code/);
	page.button('Save 1 card').click();
	await waitFor(() => /already has the code EX-01/.test(row().textContent), 'the reason');
	assert.equal(page.writes()[0].body.cards[0].createNew, true);
	assert.equal(control('target').value, 'new', 'nothing is replaced unless the manager says so');
});

test('files that seem to be the same card are marked before they are saved', async (t) => {
	const { page, row, control } = await importCards(t, {
		'first.pdf': { title: 'Made-up bench check', code: 'EX-30' },
		'second.pdf': { title: 'Another title', code: 'EX-30' },
		'third.pdf': { title: 'Something else', code: 'EX-31' }
	});
	assert.match(row(0).textContent, /The same code or title: “second\.pdf”/);
	assert.match(row(1).textContent, /The same code or title: “first\.pdf”/);
	assert.doesNotMatch(row(2).textContent, /The same code or title/);
	page.set(row(1).querySelectorAll('input[type="text"]')[1], 'EX-32');
	assert.doesNotMatch(row(0).textContent, /The same code or title/);
	page.set(control('target', 0), 'card-gate');
	page.set(control('target', 2), 'card-gate');
	assert.match(row(0).textContent, /Saved as the same card: “third\.pdf”\. Only the last one stays\./);
	assert.equal(page.writes().length, 0);
});

test('a card is saved without its PDF when the site refuses the size, and the page says so', async (t) => {
	const { page } = await importCards(t, { 'large.pdf': { title: 'Made-up bench check', sourcePdfBase64: 'JVBERg==' } }, {
		answer: (request) => {
			if (!request.path.endsWith('/import')) return null;
			return request.body.cards[0].sourcePdfBase64 ? json({}, 413) : json({ created: 1, updated: 0 });
		}
	});
	page.button('Save 1 card').click();
	await waitFor(() => /1 card saved\. “Made-up bench check” was saved without its PDF/.test(page.mount.textContent), 'the saved card');
	assert.equal(page.writes().length, 2);
});

test('nothing that is missing is written as a word', async (t) => {
	const assignments = structuredClone(fixture.overview.managedAssignments);
	assignments[0].instructionsNote = '';
	const page = await open(t, () => null, { assignments });
	const clean = () => assert.doesNotMatch(page.mount.textContent, /null|undefined|false/);
	clean();
	page.button('Assignments and requests (1)').click();
	page.button('Open checklist: Example gate check (EX-02)').click();
	clean();
	page.button(`Task cards (${fixture.overview.cards.length})`).click();
	clean();
});

test('cards with one title are told apart by their code in the Due list and the yearly plan', async (t) => {
	const dueCards = structuredClone(fixture.overview.dueCards);
	dueCards[1].title = dueCards[0].title;
	const row = { title: 'Garden tap check', frequencyMonths: 12, scheduledMonths: [], monthStates: {}, isHighRisk: false, congregationId: null, currentAssigneeName: '' };
	const page = await open(t, () => null, {
		dueCards,
		yearlySchedule: { year: 2026, categories: [{ key: 'general', label: 'General', cards: [{ ...row, cardId: 'card-garden-tap', code: 'EX-01' }, { ...row, cardId: 'card-notice-frame', code: 'EX-03' }] }] }
	});
	assert.equal(page.hasButton('Assign: Garden tap check (EX-01)'), true);
	assert.equal(page.hasButton('Assign: Garden tap check (EX-03)'), true);
	assert.deepEqual([...page.mount.querySelectorAll('strong')].map((item) => item.textContent), ['Garden tap check (EX-01)', 'Garden tap check (EX-03)']);
	assert.deepEqual([...page.mount.querySelectorAll('.clm-maint-grid tbody button')].map((item) => item.textContent), ['Garden tap check (EX-01)', 'Garden tap check (EX-03)']);
});

test('a skipped month has its own mark, with a word and in the legend', async (t) => {
	const page = await open(t, () => null, {
		yearlySchedule: {
			year: 2026,
			categories: [{ key: 'civil', label: 'Civil', cards: [{ cardId: 'card-gate', code: 'EX-02', title: 'Example gate check', frequencyMonths: 12, scheduledMonths: [2, 5, 8], skippedMonths: [2, 5, 11], monthStates: { 5: 'completed' }, isHighRisk: false, congregationId: null, currentAssigneeName: '' }] }]
		}
	});
	const months = [...page.mount.querySelectorAll('.clm-maint-grid tbody td.clm-maint-mcol')].map((cell) => cell.querySelector('.screen-reader-text')?.textContent || '');
	assert.deepEqual(months, ['', 'skipped', '', '', 'done', '', '', 'planned', '', '', 'skipped', '']);
	assert.match(page.mount.textContent, /– skipped/);
});

test('one item is "1 item"', async (t) => {
	const cards = structuredClone(fixture.overview.cards);
	cards[0].checklist = [{ heading: 'PART', items: [{ id: 's1-i1', text: 'Look at it.' }], notes: [] }];
	const assignments = structuredClone(fixture.overview.managedAssignments);
	Object.assign(assignments[0], { progressTicked: 1, progressTotal: 1 });
	const page = await open(t, () => null, { cards, assignments });
	page.button(`Task cards (${cards.length})`).click();
	assert.ok([...page.mount.querySelectorAll('td')].some((cell) => cell.textContent === '1 item'));
	page.button('Assignments and requests (1)').click();
	assert.ok([...page.mount.querySelectorAll('.clm-badge')].some((item) => item.textContent === '1/1 item'));
});

for (const [status, code, text] of [
	['completed', 'clm_assignment_completed', 'Somebody else already reported this task card as done. The newest version is shown.'],
	['cancelled', 'clm_assignment_cancelled', 'This assignment was cancelled meanwhile. The newest version is shown.']
]) {
	test(`completing a card that was ${status} meanwhile keeps it in the Open list, with the reason and what was typed`, async (t) => {
		const extra = { assignments: structuredClone(fixture.overview.managedAssignments) };
		const page = await open(t, (request) => {
			if (!request.path.endsWith('/complete')) return null;
			Object.assign(extra.assignments[0], { status, rowVersion: 9, canComplete: status === 'completed' });
			return json({ message: text, code }, 409);
		}, extra);
		page.button('Assignments and requests (1)').click();
		page.button('Open checklist: Example gate check (EX-02)').click();
		page.set(page.mount.querySelector('.clm-maint-complete-box textarea'), 'The example gate still squeaks.');
		page.button('Save & complete card').click();
		const reason = () => page.mount.querySelector('.clm-maint-assignment .clm-maint-refused');
		await waitFor(() => reason() !== null, 'the reason on the card');
		await waitFor(() => page.mount.ownerDocument.activeElement === reason(), 'the focus on the reason');
		assert.equal(reason().textContent, text);
		assert.ok(reason().closest('.clm-maint-complete-box'), 'beside what was typed, not above a long checklist');
		assert.equal(page.mount.querySelector('.clm-maint-detail textarea').value, 'The example gate still squeaks.');
		assert.equal(page.mount.querySelector('.clm-maint-detail textarea').readOnly, status === 'cancelled');
		page.button('Open: assignments').click();
		assert.equal(page.mount.querySelector('.clm-maint-assignment'), null, 'the list is the plain one again once it is chosen');
	});
}

test('a cancel that is refused says why on the card, which stays in the list', async (t) => {
	const extra = { assignments: structuredClone(fixture.overview.managedAssignments) };
	const page = await open(t, (request) => {
		if (!request.path.endsWith('/cancel')) return null;
		Object.assign(extra.assignments[0], { status: 'completed', rowVersion: 9 });
		return json({ message: 'This task card was reported as done meanwhile.', code: 'clm_assignment_completed' }, 409);
	}, extra);
	page.button('Assignments and requests (1)').click();
	page.answerConfirm(true);
	page.button('Cancel assignment: Example gate check (EX-02)').click();
	await waitFor(() => page.mount.querySelector('.clm-maint-assignment .clm-maint-refused')?.textContent === 'This task card was reported as done meanwhile.', 'the reason on the card');
});

test('a skip that is refused says why in the Due list, also when the card has left it', async (t) => {
	const extra = { dueCards: structuredClone(fixture.overview.dueCards) };
	const page = await open(t, (request) => {
		if (!request.path.endsWith('/skip-month')) return null;
		if (request.path.includes('card-garden-tap')) extra.dueCards = extra.dueCards.slice(1);
		return json({ message: 'This task card is not waiting for that month any more.', code: 'clm_month_not_due' }, 409);
	}, extra);
	page.answerConfirm(true);
	page.button('Skip this month: Garden tap check (EX-01), October 2026').click();
	const reasons = () => [...page.mount.querySelectorAll('.clm-maint-refused')];
	await waitFor(() => reasons().length === 1, 'the reason');
	assert.equal(reasons()[0].textContent, 'Garden tap check (EX-01): This task card is not waiting for that month any more.');
	page.button('Skip this month: Example frame dusting (EX-03), December 2026').click();
	await waitFor(() => reasons().length === 2, 'the second reason');
	assert.ok(reasons()[1].closest('td'), 'on the card itself');
});

test('a code another card has is said at the code, with everything typed kept', async (t) => {
	const text = 'Another card already has this code. Change the code.';
	const page = await open(t, (request) => (request.method === 'POST' ? json({ message: text, code: 'clm_card_exists' }, 409) : null));
	page.button(`Task cards (${fixture.overview.cards.length})`).click();
	page.button('Add a card').click();
	const [title, code] = page.mount.querySelectorAll('.clm-maint-editor input[type="text"]');
	page.set(title, 'Made-up bench check');
	page.set(code, 'ex-01');
	page.button('Add card').click();
	await waitFor(() => code.getAttribute('aria-invalid') === 'true', 'the reason at the code');
	assert.equal(page.mount.querySelector('.clm-maint-editor .clm-field-error').hidden, false);
	assert.equal(page.mount.ownerDocument.getElementById(code.getAttribute('aria-describedby')).textContent, text);
	assert.equal(page.mount.ownerDocument.activeElement, code);
	assert.deepEqual([title.value, code.value], ['Made-up bench check', 'ex-01']);
	assert.equal(page.button('Add card').disabled, false);
	page.set(code, 'EX-77');
	assert.equal(code.hasAttribute('aria-invalid'), false);
});

test('a card changed in another window is saved over its newest version on the next try', async (t) => {
	const cards = structuredClone(fixture.overview.cards);
	const page = await open(t, (request) => {
		if (request.method !== 'PATCH') return null;
		if (request.body.rowVersion === 5) return json(cards[0]);
		cards[0].rowVersion = 5;
		return json({ message: 'This task card was updated by someone else. The newest version is shown.', code: 'clm_stale_version' }, 409);
	}, { cards });
	page.button(`Task cards (${cards.length})`).click();
	page.button('Edit: Example gate check (EX-02)').click();
	const title = page.mount.querySelector('.clm-maint-editor input[type="text"]');
	page.set(title, 'Example gate check, changed');
	page.button('Save card').click();
	await waitFor(() => page.mount.textContent.includes('updated by someone else'), 'the reason');
	assert.equal(title.isConnected, true);
	assert.equal(title.value, 'Example gate check, changed');
	page.button('Save card').click();
	await waitFor(() => page.writes().length === 2, 'the second try');
	assert.deepEqual(page.writes().map((request) => request.body.rowVersion), [fixture.overview.cards[0].rowVersion, 5]);
});
