// Node-native JSDOM tests for Admin Web Field Service inline live publisher search.
import assert from 'node:assert/strict';
import test from 'node:test';
import { JSDOM } from 'jsdom';
import { renderOpsSection } from '../assets/admin-web-ops.mjs';

function setupDom(t) {
	const dom = new JSDOM('<!doctype html><html><body><div id="root"></div></body></html>', {
		url: 'https://example.test/clm/app/',
	});
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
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
		Node: dom.window.Node,
		Event: dom.window.Event,
		MouseEvent: dom.window.MouseEvent,
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	t.after(() => {
		for (const [name, descriptor] of previous.entries()) {
			if (descriptor) Object.defineProperty(globalThis, name, descriptor);
			else delete globalThis[name];
		}
		dom.window.close();
	});
	return dom.window.document;
}

function makeReport(participantId, firstName, lastName, extra = {}) {
	return {
		id: null,
		participantId,
		groupId: 1,
		participant: { firstName, lastName },
		ministry: false,
		bibleStudies: 0,
		hours: '',
		pioneerAux: false,
		remarks: '',
		pioneerStatus: 'none',
		participantActive: true,
		canEdit: true,
		...extra,
	};
}

function sampleMonth(month = 11, year = 2026) {
	return {
		month,
		year,
		groups: [
			{ id: 1, label: 'Group 1' },
			{ id: 2, label: 'Group 2' },
		],
		reports: [
			makeReport('p-1', 'Grace', 'Mokoena', {
				id: 'r-1',
				groupId: 1,
				ministry: true,
				bibleStudies: 3,
				hours: '52',
				pioneerStatus: 'regular',
			}),
			makeReport('p-2', 'David', 'Mokoena', {
				id: null,
				groupId: 2,
			}),
			makeReport('p-3', 'Elena', 'Park', {
				id: 'r-3',
				groupId: 2,
				ministry: true,
				bibleStudies: 1,
			}),
			makeReport('p-4', 'Samuel', 'Nkosi', {
				id: null,
				groupId: 1,
			}),
		],
	};
}

function makeCtx(handlers, extra = {}) {
	const calls = [];
	const messages = [];
	return {
		calls,
		messages,
		ctx: {
			scopes: ['field-service:read', 'field-service:write'],
			profile: { displayName: 'Secretary Test' },
			request: async (method, path, options = {}) => {
				calls.push({ method, path, options });
				const key = `${method} ${path}`;
				if (handlers[key]) return handlers[key](options);
				throw new Error(`Unexpected request: ${key}`);
			},
			helpers: {
				showMessage: (text, kind) => messages.push({ text, kind }),
			},
			...extra,
		},
	};
}

function typeSearch(input, value) {
	input.value = value;
	input.dispatchEvent(new globalThis.Event('input', { bubbles: true }));
}

function visibleCardNames(root) {
	return Array.from(root.querySelectorAll('.clm-ops-list .clm-ops-card:not([hidden]) .clm-ops-card-title')).map((el) => el.textContent);
}

function delay(ms) {
	return new Promise((resolve) => setTimeout(resolve, ms));
}

test('Admin Web Field Service filters live by publisher name, keeps input focus, announces counts, and keeps S-1 summary group-scoped', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const { ctx } = makeCtx({
		'GET /field-service': () => sampleMonth(),
	});

	await renderOpsSection('field-service', root, ctx);

	const searchInput = root.querySelector('[data-clm-fs-filter="search"]');
	const clearBtn = root.querySelector('[data-clm-fs-clear-search="1"]');
	const countLine = root.querySelector('.clm-fs-count');
	assert.ok(searchInput, 'search input should render in admin view');
	assert.equal(searchInput.getAttribute('aria-label'), 'Search publishers');
	assert.equal(clearBtn.hidden, true, 'clear button starts hidden');
	assert.equal(countLine.getAttribute('role'), 'status');
	assert.equal(countLine.getAttribute('aria-live'), 'polite');
	assert.equal(countLine.getAttribute('aria-atomic'), 'true');
	assert.equal(countLine.textContent, 'Showing 4 of 4 publishers');
	assert.deepEqual(visibleCardNames(root), ['Grace Mokoena', 'David Mokoena', 'Elena Park', 'Samuel Nkosi']);

	// Type a case-insensitive substring while focused; focus must remain on the same input node.
	searchInput.focus();
	typeSearch(searchInput, 'mokoena');
	assert.equal(doc.activeElement, searchInput, 'search input must keep focus while typing');
	assert.equal(clearBtn.hidden, false, 'clear button shows when query is non-empty');
	assert.deepEqual(visibleCardNames(root), ['Grace Mokoena', 'David Mokoena']);

	// Monthly summary (S-1) stays scoped to All groups (2 reported of 4 active, 52 hrs, 4 studies).
	assert.match(root.textContent, /Monthly summary \(S-1\) — All groups/);
	assert.match(root.textContent, /Active publishers reported: 2 of 4 \(2 missing\)/);
	assert.match(root.textContent, /Total hours: 52 · Total Bible studies: 4/);

	// Count announcement debounces on typing and then updates politely.
	await delay(320);
	assert.equal(countLine.textContent, 'Showing 2 of 4 publishers');

	// Combine search with Missing status filter.
	const missingBtn = root.querySelector('[data-clm-fs-status="missing"]');
	missingBtn.click();
	assert.deepEqual(visibleCardNames(root), ['David Mokoena']);
	assert.equal(countLine.textContent, 'Showing 1 of 4 publishers');

	// Clear button resets only search and returns focus to searchInput.
	clearBtn.click();
	assert.equal(searchInput.value, '');
	assert.equal(clearBtn.hidden, true);
	assert.equal(doc.activeElement, searchInput);
	assert.deepEqual(visibleCardNames(root), ['David Mokoena', 'Samuel Nkosi']);
	assert.equal(countLine.textContent, 'Showing 2 of 4 publishers');
});

test('Admin Web Field Service preserves unsaved edits across search, clear, and zero-match empty states', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const savedPayloads = [];
	const { ctx } = makeCtx({
		'GET /field-service': () => sampleMonth(),
		'PUT /field-service': (opts) => {
			savedPayloads.push(opts.body);
			return { saved: opts.body.reports.length };
		},
	});

	await renderOpsSection('field-service', root, ctx);

	const searchInput = root.querySelector('[data-clm-fs-filter="search"]');
	const clearBtn = root.querySelector('[data-clm-fs-clear-search="1"]');

	// Narrow to David Mokoena and edit his report.
	typeSearch(searchInput, 'David');
	assert.deepEqual(visibleCardNames(root), ['David Mokoena']);
	const davidMinistry = root.querySelector('.clm-ops-list .clm-ops-card:not([hidden]) input[type="checkbox"]');
	davidMinistry.checked = true;
	davidMinistry.dispatchEvent(new globalThis.Event('change', { bubbles: true }));
	assert.match(root.textContent, /1 unsaved change/);

	// Search for a non-existent publisher while David's edit is unsaved.
	typeSearch(searchInput, 'Zzzzz');
	assert.deepEqual(visibleCardNames(root), []);
	assert.match(root.textContent, /No publishers match "Zzzzz"\./);
	assert.match(root.textContent, /1 unsaved change/);

	// Click empty-state Clear search; David's edit must still be intact.
	const emptyClearBtn = root.querySelector('[data-clm-fs-empty-clear="1"]');
	assert.ok(emptyClearBtn, 'empty state should offer Clear search button');
	emptyClearBtn.click();
	assert.equal(searchInput.value, '');
	assert.equal(doc.activeElement, searchInput);
	assert.deepEqual(visibleCardNames(root), ['Grace Mokoena', 'David Mokoena', 'Elena Park', 'Samuel Nkosi']);
	assert.match(root.textContent, /1 unsaved change/);

	// Narrow to Samuel Nkosi and edit his report too.
	typeSearch(searchInput, 'Samuel');
	assert.deepEqual(visibleCardNames(root), ['Samuel Nkosi']);
	const samuelMinistry = root.querySelector('.clm-ops-list .clm-ops-card:not([hidden]) input[type="checkbox"]');
	samuelMinistry.checked = true;
	samuelMinistry.dispatchEvent(new globalThis.Event('change', { bubbles: true }));
	assert.match(root.textContent, /2 unsaved changes/);

	// Clear search and verify both cards still show their unsaved edits.
	clearBtn.click();
	assert.match(root.textContent, /2 unsaved changes/);
	const cards = Array.from(root.querySelectorAll('.clm-ops-list .clm-ops-card'));
	const davidCard = cards.find((c) => c.textContent.includes('David Mokoena'));
	const samuelCard = cards.find((c) => c.textContent.includes('Samuel Nkosi'));
	assert.equal(davidCard.querySelector('input[type="checkbox"]').checked, true);
	assert.equal(samuelCard.querySelector('input[type="checkbox"]').checked, true);
});

test('a report typed while a save is on its way is kept when a search then puts its card away', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const sent = [];
	let answerSave = null;
	const { ctx } = makeCtx({
		'GET /field-service': () => sampleMonth(),
		'PUT /field-service': (opts) => {
			sent.push(opts.body.reports.map((row) => row.participantId));
			return new Promise((resolve) => { answerSave = () => resolve({ saved: opts.body.reports.length, cleared: 0 }); });
		},
	});
	await renderOpsSection('field-service', root, ctx);
	const searchInput = root.querySelector('[data-clm-fs-filter="search"]');
	const ministry = (name) => [...root.querySelectorAll('.clm-ops-list .clm-ops-card')]
		.find((card) => card.textContent.includes(name)).querySelector('input[type="checkbox"]');
	const tick = (name) => {
		ministry(name).checked = true;
		ministry(name).dispatchEvent(new globalThis.Event('change', { bubbles: true }));
	};
	const press = (label) => [...root.querySelectorAll('.clm-ops-list button')].find((button) => button.textContent === label).click();

	tick('David Mokoena');
	press('Save reports');
	press('Confirm save');
	tick('Samuel Nkosi');
	typeSearch(searchInput, 'Elena');
	assert.deepEqual(visibleCardNames(root), ['Elena Park']);
	answerSave();
	await delay(20);
	typeSearch(searchInput, '');
	assert.match(root.textContent, /1 unsaved change/);
	assert.equal(ministry('Samuel Nkosi').checked, true);

	// Only his is sent next: the other is saved.
	press('Save reports');
	press('Confirm save');
	assert.equal(sent.length, 2);
	assert.equal(sent[1].length, 1);
	assert.notDeepEqual(sent[1], sent[0]);
});

for (const outcome of ['saved', 'refused']) {
	test(`"Refresh list" while a save is on its way keeps what was typed on a card the search put away (${outcome})`, async (t) => {
		const doc = setupDom(t);
		const root = doc.getElementById('root');
		let answerSave = null;
		const { ctx } = makeCtx({
			'GET /field-service': () => ({
				...sampleMonth(),
				reports: [
					makeReport('p-1', 'Ann', 'Example'),
					makeReport('p-2', 'Ben', 'Example'),
					makeReport('p-3', 'Cat', 'Example', { canRemind: true, remindStatus: 'ready' }),
				],
			}),
			'PUT /field-service': () => new Promise((resolve, reject) => {
				answerSave = () => (outcome === 'saved'
					? resolve({ saved: 1, cleared: 0 })
					: reject(Object.assign(new Error('Not saved.'), { status: 500 })));
			}),
			'POST /field-service/remind': () => ({ sent: 0, results: [{ status: 'already_reported' }] }),
		});
		await renderOpsSection('field-service', root, ctx);
		const card = (name) => Array.from(root.querySelectorAll('.clm-ops-list .clm-ops-card'))
			.find((node) => node.querySelector('.clm-ops-card-title').textContent === `${name} Example`);
		const type = (name, text) => {
			const remarks = card(name).querySelector('textarea');
			remarks.value = text;
			remarks.dispatchEvent(new globalThis.Event('input', { bubbles: true }));
		};
		const searchInput = root.querySelector('[data-clm-fs-filter="search"]');

		type('Ann', 'Sent');
		const save = root.querySelector('.clm-ops-sticky-save');
		save.click();
		save.click();
		await delay(0);
		assert.ok(answerSave, 'the save is on its way');
		type('Ben', 'Typed meanwhile');
		typeSearch(searchInput, 'Cat');
		card('Cat').querySelector('.clm-ops-remind-btn').click();
		await delay(0);
		root.querySelector('.clm-ops-refresh-notice-action').click();
		await delay(0);
		answerSave();
		await delay(0);
		typeSearch(searchInput, '');

		assert.equal(card('Ben').querySelector('textarea').value, 'Typed meanwhile');
		assert.equal(
			root.querySelector('.clm-ops-sticky-bar-count').textContent,
			outcome === 'saved' ? '1 unsaved change' : '2 unsaved changes'
		);
	});
}

test('Admin Web Field Service empty state offers Reset filters when search and status filter yield zero matches', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const { ctx } = makeCtx({
		'GET /field-service': () => sampleMonth(),
	});

	await renderOpsSection('field-service', root, ctx);

	// Grace Mokoena already reported, so Missing + "Grace" yields zero matches.
	root.querySelector('[data-clm-fs-status="missing"]').click();
	const searchInput = root.querySelector('[data-clm-fs-filter="search"]');
	typeSearch(searchInput, 'Grace');
	assert.deepEqual(visibleCardNames(root), []);
	assert.match(root.textContent, /No publishers match "Grace" with the active filters\./);

	const resetBtn = root.querySelector('[data-clm-fs-empty-reset="1"]');
	assert.ok(resetBtn, 'empty state should offer Reset filters when other filters are active');
	resetBtn.click();
	assert.equal(searchInput.value, '');
	assert.equal(root.querySelector('[data-clm-fs-status="all"]').getAttribute('aria-pressed'), 'true');
	assert.deepEqual(visibleCardNames(root), ['Grace Mokoena', 'David Mokoena', 'Elena Park', 'Samuel Nkosi']);
});

test('Admin Web Field Service resets search query when switching months and hides search in group-leader view', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const { ctx } = makeCtx({
		'GET /field-service': (opts) => {
			const m = opts && opts.query && opts.query.month ? Number(opts.query.month) : 11;
			const y = opts && opts.query && opts.query.year ? Number(opts.query.year) : 2026;
			return sampleMonth(m, y);
		},
	});

	await renderOpsSection('field-service', root, ctx);
	const searchInput = root.querySelector('[data-clm-fs-filter="search"]');
	typeSearch(searchInput, 'Mokoena');
	assert.deepEqual(visibleCardNames(root), ['Grace Mokoena', 'David Mokoena']);

	// Switch to Previous month -> search resets.
	const prevBtn = Array.from(root.querySelectorAll('button')).find((b) => b.textContent === 'Previous');
	prevBtn.click();
	await delay(20);
	assert.equal(searchInput.value, '');
	assert.deepEqual(visibleCardNames(root), ['Grace Mokoena', 'David Mokoena', 'Elena Park', 'Samuel Nkosi']);

	// Group-leader view must not render the admin publisher search control.
	const leaderRoot = doc.createElement('div');
	doc.body.appendChild(leaderRoot);
	const { ctx: leaderCtx } = makeCtx(
		{ 'GET /field-service': () => sampleMonth() },
		{ groupLeader: true },
	);
	await renderOpsSection('field-service', leaderRoot, leaderCtx);
	assert.equal(leaderRoot.querySelector('[data-clm-fs-filter="search"]'), null);
});

test('Admin Web Field Service toggles card visibility in place with strict DOM identity, group badge updates, and hidden bottom Save button on empty filter', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const savedPayloads = [];
	const { ctx } = makeCtx({
		'GET /field-service': () => sampleMonth(),
		'PUT /field-service': (opts) => {
			savedPayloads.push(opts.body);
			return { saved: opts.body.reports.length, cleared: 0 };
		},
	});

	await renderOpsSection('field-service', root, ctx);

	const initialCards = Array.from(root.querySelectorAll('.clm-ops-list .clm-ops-card'));
	assert.equal(initialCards.length, 4);
	const davidCard = initialCards.find((card) => card.querySelector('.clm-ops-card-title').textContent === 'David Mokoena');
	const davidCheckbox = davidCard.querySelector('input[type="checkbox"]');
	const davidRemarks = davidCard.querySelector('textarea');
	const davidGroupBadge = davidCard.querySelector('.clm-ops-badge');
	const bottomSaveBtn = Array.from(root.querySelectorAll('.clm-ops-list button')).find((btn) => btn.textContent === 'Save reports');
	assert.ok(davidGroupBadge, 'multi-group view should render a group badge on each card');
	assert.equal(davidGroupBadge.hidden, false);
	assert.ok(bottomSaveBtn, 'bottom Save reports button should render');
	assert.equal(bottomSaveBtn.hidden, false);

	// Make unsaved edits on David's card.
	davidCheckbox.checked = true;
	davidCheckbox.dispatchEvent(new globalThis.Event('change', { bubbles: true }));
	davidRemarks.value = 'Reported by phone';
	davidRemarks.dispatchEvent(new globalThis.Event('input', { bubbles: true }));

	const searchInput = root.querySelector('[data-clm-fs-filter="search"]');
	for (const query of ['g', 'gr', 'grace', 'zzzz', '']) {
		typeSearch(searchInput, query);
		const currentCards = Array.from(root.querySelectorAll('.clm-ops-list .clm-ops-card'));
		assert.equal(currentCards.length, 4);
		for (let i = 0; i < initialCards.length; i += 1) {
			assert.equal(currentCards[i], initialCards[i], `card ${i} must keep strict DOM identity for query "${query}"`);
		}
		assert.equal(davidCard.querySelector('input[type="checkbox"]'), davidCheckbox);
		assert.equal(davidCard.querySelector('textarea'), davidRemarks);
	}

	// Unsaved edits survive hiding and unhiding without rebuilding the card.
	assert.equal(davidCheckbox.checked, true);
	assert.equal(davidRemarks.value, 'Reported by phone');

	// Switching to a single group hides group badges in place without rebuilding cards.
	const groupSelect = root.querySelector('[data-clm-fs-filter="group"]');
	groupSelect.value = '2';
	groupSelect.dispatchEvent(new globalThis.Event('change', { bubbles: true }));
	assert.equal(davidCard.hidden, false);
	assert.equal(davidGroupBadge.hidden, true, 'group badge hides when filtered to a single group');
	assert.equal(Array.from(root.querySelectorAll('.clm-ops-list .clm-ops-card'))[1], initialCards[1]);

	// Zero-match filter hides the bottom Save button, while the sticky save bar can still save hidden edits.
	typeSearch(searchInput, 'NoSuchPublisher');
	assert.deepEqual(visibleCardNames(root), []);
	assert.equal(bottomSaveBtn.hidden, true, 'bottom Save button hides when zero cards match');
	const stickySaveBtn = root.querySelector('.clm-ops-sticky-save');
	assert.ok(stickySaveBtn, 'sticky save bar button should be available for hidden unsaved edits');
	stickySaveBtn.click();
	stickySaveBtn.click();
	await delay(20);
	assert.equal(savedPayloads.length, 1);
	assert.equal(savedPayloads[0].reports.length, 1);
	assert.equal(savedPayloads[0].reports[0].participantId, 'p-2');
	assert.equal(savedPayloads[0].reports[0].remarks, 'Reported by phone');
});

test('Admin Web Field Service filters 150 publishers in place across keystrokes without rebuilding cards', async (t) => {
	const doc = setupDom(t);
	const root = doc.getElementById('root');
	const groups = [
		{ id: 1, label: 'Group 1' },
		{ id: 2, label: 'Group 2' },
		{ id: 3, label: 'Group 3' },
	];
	const reports = Array.from({ length: 150 }, (_, i) => makeReport(
		`p-${i + 1}`,
		'Publisher',
		`Member ${String(i + 1).padStart(3, '0')}`,
		{ id: i % 2 === 0 ? `r-${i + 1}` : null, groupId: (i % 3) + 1, ministry: i % 2 === 0 },
	));
	const { ctx } = makeCtx({
		'GET /field-service': () => ({ month: 11, year: 2026, groups, reports }),
	});

	await renderOpsSection('field-service', root, ctx);

	const initialCards = Array.from(root.querySelectorAll('.clm-ops-list .clm-ops-card'));
	assert.equal(initialCards.length, 150);
	const searchInput = root.querySelector('[data-clm-fs-filter="search"]');

	const queries = ['m', 'me', 'mem', 'member 1', 'member 14', 'member 149', 'zzzz', ''];
	for (const query of queries) {
		typeSearch(searchInput, query);
	}

	assert.equal(visibleCardNames(root).length, 150);
	const finalCards = Array.from(root.querySelectorAll('.clm-ops-list .clm-ops-card'));
	for (let i = 0; i < initialCards.length; i += 1) {
		assert.equal(finalCards[i], initialCards[i], `150-publisher card ${i} must keep strict DOM identity`);
	}
});
