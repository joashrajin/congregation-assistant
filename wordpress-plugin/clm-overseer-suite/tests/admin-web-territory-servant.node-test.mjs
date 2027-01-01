// Node-native harness for the administrator shell's territory servant mode; the
// filename intentionally avoids Vitest discovery. admin-web-app.mjs imports the
// extensionless "./core" URL the plugin serves, so both modules are copied into
// a temporary ES-module directory, and the shell runs in a jsdom page.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const fixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-territory-servant-v1.json', import.meta.url),
	'utf8'
));
const origin = 'https://example.test';
const deviceId = 'admin-device-1';

async function loadModules(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-web-servant-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const core = await import(pathToFileURL(join(directory, 'core')).href);
	return { admin, core };
}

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

/**
 * Mount the shell for a Secretary device (schedule:read only, unless `scopes`
 * and `wpRole` say otherwise) whose linked publisher may be a territory
 * servant. `answer` replies to territory requests after GET territory-servant,
 * and `servantAnswer` may replace an answer to GET territory-servant; every
 * request is recorded.
 */
async function mountShell(t, { servant, answer = () => null, servantAnswer = () => null, share = null, scopes = ['schedule:read'], wpRole = 'clm_secretary' }) {
	const { admin } = await loadModules(t);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<section id="clm-admin-panel" hidden>
			<nav id="clm-admin-nav"></nav>
			<p id="clm-admin-status"></p>
			<button id="clm-admin-refresh" type="button">Refresh section</button>
			<button id="clm-admin-disconnect" type="button">Disconnect this device</button>
			<div id="clm-admin-content"></div>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	const shared = [];
	const calls = { servantLoads: 0, writes: [], reads: [] };
	let current = servant;
	const globals = {
		document: dom.window.document,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		CustomEvent: dom.window.CustomEvent,
		navigator: share
			? { canShare: () => true, share: async (data) => { shared.push(data); } }
			: {},
		fetch: async (url, options) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					participant: { participantId: 'p-1', displayName: 'Thandi Test' },
					wpRole,
					wpRoleLabel: null,
					isAdministrator: false,
				});
			}
			if (route === 'schedule') return json({ code: 'unavailable', message: 'Not in this test.' }, 503);
			if (route === 'territory-servant') {
				calls.servantLoads += 1;
				return (await servantAnswer(calls.servantLoads)) ?? json(current);
			}
			// Read in the background after the Overview is drawn (a plugin without the numbers, and no hall plan).
			if (route === 'overview/admin' || route === 'hall-duties') return json({ code: 'rest_no_route', message: 'No route.' }, 404);
			if (options.method === 'POST') {
				calls.writes.push({ route, body: options.body === undefined ? undefined : JSON.parse(options.body) });
			} else {
				calls.reads.push({ route, query: Object.fromEntries(parsed.searchParams) });
			}
			const reply = await answer(route, { setServant: (next) => { current = next; }, method: options.method });
			if (reply) return reply;
			throw new Error(`Unexpected administrator web request: ${route}`);
		},
	};
	// Reads in the background may outlive the test. So the page is taken down first, as on a
	// disconnect, and its last requests end, before the document goes.
	let shell = null;
	let underWay = 0;
	const answerRequest = globals.fetch;
	globals.fetch = async (...request) => {
		underWay += 1;
		try {
			return await answerRequest(...request);
		} finally {
			underWay -= 1;
		}
	};
	const previous = new Map();
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	t.after(async () => {
		shell?.unmount();
		for (let quiet = 0; quiet < 3; quiet = underWay === 0 ? quiet + 1 : 0) {
			await new Promise((resolve) => setTimeout(resolve, 5));
		}
		for (const [name, descriptor] of previous) {
			if (descriptor === null) delete globalThis[name];
			else Object.defineProperty(globalThis, name, descriptor);
		}
		dom.window.close();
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
	const messages = [];
	shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: 'test',
		helpers: { showMessage: (text) => messages.push(text) },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => {},
	});
	const document = dom.window.document;
	const content = document.querySelector('#clm-admin-content');
	const panel = document.querySelector('#clm-admin-panel');
	return {
		calls,
		content,
		messages,
		panel,
		shared,
		tabs: () => [...document.querySelectorAll('#clm-admin-nav button')].map((button) => button.textContent),
		button: (root, text) => [...root.querySelectorAll('button')].filter((node) => node.textContent === text).at(-1),
		openTab: (label) => [...document.querySelectorAll('#clm-admin-nav button')].find((button) => button.textContent === label).click(),
		refresh: () => document.querySelector('#clm-admin-refresh').click(),
		setServant: (next) => { current = next; },
		article: (start) => [...content.querySelectorAll('article')].find((article) => article.textContent.startsWith(start)),
		dialog: () => panel.querySelector('.clm-admin-dialog'),
	};
}

const GROUP_OVERSEER_SCOPES = ['session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write'];

function servantWith(edit) {
	const servant = JSON.parse(JSON.stringify(fixture.servant));
	edit(servant);
	return servant;
}

test('a territory servant gets the Maps tab even without a territory scope', async (t) => {
	const { admin } = await loadModules(t);
	const labels = (tabs) => tabs.map((tab) => tab.label);
	assert.deepEqual(labels(admin.tabsForScopes(['schedule:read'])), ['Overview', 'Schedule', 'Notice board', 'Hall cleaning', 'Settings']);
	assert.deepEqual(labels(admin.tabsForScopes(['schedule:read'], [], { territoryServant: true })), ['Overview', 'Schedule', 'Maps', 'Notice board', 'Hall cleaning', 'Settings']);
	assert.deepEqual(labels(admin.tabsForScopes(['schedule:read'], [], { territoryServant: true, connectPhones: true })), ['Overview', 'Schedule', 'Maps', 'Notice board', 'Hall cleaning', 'Connect phones', 'Settings']);
	// One Maps tab when both say yes.
	assert.deepEqual(labels(admin.tabsForScopes(['schedule:read', 'territories:cards:read'], [], { territoryServant: true })), ['Overview', 'Schedule', 'Maps', 'Notice board', 'Hall cleaning', 'Settings']);
});

test('the servant writes need only a scope every device has', async (t) => {
	const { admin } = await loadModules(t);
	for (const path of [
		'territory-servant/cards/terr-3/issue',
		'territory-servant/cards/terr-1/return',
		'/territory-servant/requests/req-1/approve',
		'territory-servant/requests/req-2/decline',
	]) {
		assert.deepEqual(admin.requiredScopeForPath(path), ['schedule:read', 'session:self'], path);
	}
	// The older routes keep their own scopes.
	assert.deepEqual(admin.requiredScopeForPath('territory-requests/req-1/approve'), ['territories:manage']);
	assert.deepEqual(admin.requiredScopeForPath('territory-cards/terr-1/complete'), ['territories:complete']);
	assert.deepEqual(admin.requiredScopeForPath('assignment-slots'), ['schedule:swap']);
	assert.equal(admin.requiredScopeForPath('territory-servant/cards/terr-1/delete'), null);
});

test('the administrator shell and the participant app share one set of territory parsers', async (t) => {
	const { admin, core } = await loadModules(t);
	assert.equal(admin.parseTerritoryPortfolio, core.parseTerritoryPortfolio);
	assert.equal(admin.parseTerritoryCard, core.parseTerritoryCard);
	assert.equal(admin.parseTerritoryRequests, core.parseTerritoryRequests);
});

test('a device that is not a territory servant has no Maps', async (t) => {
	const shell = await mountShell(t, { servant: fixture.notServant });
	assert.deepEqual(shell.tabs(), ['Overview', 'Schedule', 'More']);
	assert.equal(shell.calls.servantLoads, 1);
	assert.deepEqual(shell.calls.writes, []);
});

test('servant mode lists every card with who has it, gives out a card and shares the S-13', async (t) => {
	const pdf = new TextEncoder().encode('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n');
	const shell = await mountShell(t, {
		servant: fixture.servant,
		share: true,
		answer: (route) => {
			if (route === 'territory-servant/cards/terr-3') {
				return json({ ...fixture.card, territoryId: 'terr-3', number: 3, locality: 'Knoll', mapCard: null, highlightedRoads: [] });
			}
			if (route === 'territory-servant/cards/terr-3/issue') return json(fixture.issueResponse);
			if (route === 'territory-servant/record') {
				return new Response(pdf, {
					headers: { 'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="clm-s13-service-year-2030.pdf"' },
				});
			}
			return null;
		},
	});
	assert.deepEqual(shell.tabs(), ['Overview', 'Schedule', 'Maps', 'More']);
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	for (const text of ['Out: Group 1 since 2 Nov 2029', 'Out: circuit overseer Brother Visiting since 15 Dec 2029', 'Available', 'Not given out by a group', 'S-13 territory record']) {
		assert.ok(shell.content.textContent.includes(text), text);
	}
	assert.ok(!shell.content.textContent.includes('Open-ended requests need a specific card chosen in WordPress'));

	shell.button(shell.content, 'Share S-13 PDF').click();
	await waitFor(() => shell.shared.length === 1, 'the share sheet');
	assert.deepEqual(
		shell.calls.reads.filter(({ route }) => route !== 'messages'),
		[{ route: 'territory-servant/record', query: { serviceYear: '2030' } }],
	);
	assert.equal(shell.shared[0].files[0].name, fixture.recordFileName);

	const knoll = [...shell.content.querySelectorAll('article')].find((article) => article.textContent.startsWith('#3'));
	shell.button(knoll, 'View card details').click();
	await waitFor(() => shell.button(shell.content, 'Give out') !== undefined, 'the card');
	shell.button(shell.content, 'Give out').click();
	shell.button(shell.panel.querySelector('.clm-admin-dialog'), 'Give out').click();
	await waitFor(() => shell.messages.includes('Territory 3 is out to Group 2.'), 'the give-out');
	assert.deepEqual(shell.calls.writes, [{ route: 'territory-servant/cards/terr-3/issue', body: fixture.issueGroupRequest }]);
	assert.equal(shell.calls.servantLoads, 3, 'boot, the tab, and the list again after the change');
});

test('an opened card takes the focus to its title, and Back returns to the button of that card', async (t) => {
	let hold = null;
	const shell = await mountShell(t, {
		servant: fixture.servant,
		scopes: ['schedule:read', 'assignments:self'],
		answer: async (route) => {
			const id = /^territory-servant\/cards\/(terr-\d)$/.exec(route)?.[1];
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (!id) return json({ code: 'rest_no_route', message: 'No route.' }, 404);
			await hold;
			return json({ ...fixture.card, territoryId: id, number: Number(id.slice(5)), mapCard: null, highlightedRoads: [] });
		},
	});
	const doc = shell.panel.ownerDocument;
	const scrolled = [];
	doc.defaultView.HTMLElement.prototype.scrollIntoView = function scrollIntoView() {
		scrolled.push(this);
	};
	const cardTitle = () => [...shell.content.querySelectorAll('h2')].find((node) => /^Territory \d$/.test(node.textContent));
	const opener = (start) => shell.button(shell.article(start), 'View card details') ?? shell.button(shell.article(start), 'Preview card');
	const open = async (start) => {
		opener(start).focus();
		opener(start).click();
		await waitFor(() => cardTitle() !== undefined && !shell.button(shell.content, 'Back to territory cards').disabled, 'the card');
	};
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	assert.equal(shell.content.contains(doc.activeElement), false, 'opening Maps itself moves no focus into the list');

	for (const start of ['#3', '#1']) {
		await open(start);
		assert.equal(doc.activeElement, cardTitle());
		assert.equal(scrolled.at(-1), cardTitle());
		shell.button(shell.content, 'Back to territory cards').click();
		assert.equal(doc.activeElement, opener(start));
		assert.equal(scrolled.at(-1), opener(start), 'and it is brought into view');
	}

	// Somebody whose focus is outside the section by the time the card is here keeps it.
	let release;
	hold = new Promise((resolve) => { release = resolve; });
	opener('#3').click();
	const nav = doc.querySelector('#clm-admin-nav button');
	nav.disabled = false;
	nav.focus();
	release();
	await waitFor(() => cardTitle() !== undefined, 'the card');
	assert.equal(doc.activeElement, nav);
	shell.button(shell.content, 'Back to territory cards').click();

	// And who opened the Inbox from an alert meanwhile is not brought back, nor given the card there.
	hold = new Promise((resolve) => { release = resolve; });
	opener('#3').click();
	const scrolls = scrolled.length;
	doc.defaultView.location.hash = '#inbox';
	await waitFor(() => !shell.content.textContent.includes('All territory cards'), 'the Inbox');
	const there = doc.activeElement;
	release();
	await new Promise((resolve) => setTimeout(resolve, 50));
	assert.equal(cardTitle(), undefined);
	assert.equal(doc.activeElement, there);
	assert.equal(scrolled.length, scrolls);
});

test('Give out offers a named publisher when WordPress lists them, and nobody is chosen to begin with', async (t) => {
	const publishers = [{ id: 'p-pub1', name: 'Sam Publisher', groupId: 2 }];
	const shell = await mountShell(t, {
		servant: servantWith((servant) => { servant.publishers = publishers; }),
		answer: (route) => {
			if (route === 'territory-servant/cards/terr-3') {
				return json({ ...fixture.card, territoryId: 'terr-3', number: 3, locality: 'Knoll', mapCard: null, highlightedRoads: [] });
			}
			if (route === 'territory-servant/cards/terr-3/issue') return json(fixture.issueResponse);
			return null;
		},
	});
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	shell.button(shell.article('#3'), 'View card details').click();
	await waitFor(() => shell.button(shell.content, 'Give out') !== undefined, 'the card');
	shell.button(shell.content, 'Give out').click();
	const dialog = shell.dialog();
	const [giveTo, publisher] = dialog.querySelectorAll('select');
	assert.deepEqual([...giveTo.options].map((option) => option.value), ['group', 'publisher', 'circuit_overseer']);
	assert.equal(publisher.closest('label').hidden, true);
	giveTo.value = 'publisher';
	giveTo.dispatchEvent(new shell.panel.ownerDocument.defaultView.Event('change'));
	assert.equal(publisher.closest('label').hidden, false);
	assert.equal(publisher.value, '');

	shell.button(dialog, 'Give out').click();
	await waitFor(() => shell.messages.includes('Choose a publisher.'), 'the missing publisher to be said');
	assert.deepEqual(shell.calls.writes, []);

	publisher.value = 'p-pub1';
	shell.button(shell.dialog(), 'Give out').click();
	await waitFor(() => shell.calls.writes.length === 1, 'the give-out');
	assert.deepEqual(shell.calls.writes, [{
		route: 'territory-servant/cards/terr-3/issue',
		body: { ...fixture.issueGroupRequest, assigneeType: 'publisher', participantId: 'p-pub1' },
	}]);
});

const shownCards = (shell) => [...shell.content.querySelectorAll('article')]
	.filter((article) => article.textContent.startsWith('#') && !article.hidden)
	.map((article) => article.querySelector('h3').textContent);
const typeChips = (shell) => [...shell.content.querySelectorAll('.clm-territory-types button')];

test('a card that is not house-to-house says so, and the list shows one type at a time', async (t) => {
	const shell = await mountShell(t, {
		servant: fixture.servant,
		answer: (route) => route === 'territory-servant/cards/terr-3'
			? json({ ...fixture.card, territoryId: 'terr-3', number: 3, locality: 'Knoll', territoryType: 'business', mapCard: null, highlightedRoads: [] })
			: null,
	});
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	const typeStatus = () => shell.content.querySelector('.clm-territory-types [role="status"]');
	assert.deepEqual([...shell.content.querySelectorAll('article .clm-territory-badge-row')].map((row) => row.textContent), ['Business']);
	assert.deepEqual(typeChips(shell).map((chip) => chip.textContent), ['All 4', 'House-to-house 3', 'Business 1']);
	assert.equal(typeStatus().className, 'clm-sr-only');
	assert.equal(typeStatus().getAttribute('aria-live'), 'polite');
	assert.equal(typeStatus().getAttribute('aria-atomic'), 'true');
	assert.equal(typeStatus().textContent, '');
	assert.equal(shownCards(shell).length, 4);

	typeChips(shell)[2].click();
	assert.deepEqual(shownCards(shell), ['#3 · Knoll']);
	assert.deepEqual(typeChips(shell).map((chip) => chip.getAttribute('aria-pressed')), ['false', 'false', 'true']);
	assert.equal(typeStatus().textContent, '1 Business territory shown.');

	// Clicking the already active chip stays silent.
	typeStatus().textContent = '';
	typeChips(shell)[2].click();
	assert.equal(typeStatus().textContent, '');

	// The card opened from there says its type, and Back keeps what was chosen.
	shell.button(shell.article('#3'), 'View card details').click();
	await waitFor(() => shell.content.textContent.includes('Type: Business'), 'the card');
	shell.button(shell.content, 'Back to territory cards').click();
	assert.deepEqual(shownCards(shell), ['#3 · Knoll']);
	assert.equal(shell.content.ownerDocument.activeElement.textContent, 'View card details');
	assert.equal(typeStatus().textContent, '');

	typeChips(shell)[0].click();
	assert.equal(shownCards(shell).length, 4);
	assert.equal(typeStatus().textContent, '4 territories shown.');
});

test('a type chosen in the list is forgotten once no card has it', async (t) => {
	const shell = await mountShell(t, { servant: fixture.servant });
	shell.openTab('Maps');
	await waitFor(() => typeChips(shell).length === 3, 'the servant list');
	typeChips(shell)[2].click();
	assert.equal(shownCards(shell).length, 1);
	shell.setServant(servantWith((raw) => { raw.portfolio.cards[2].territoryType = 'house_to_house'; }));
	shell.refresh();
	await waitFor(() => typeChips(shell).length === 0, 'the new list');
	assert.equal(shownCards(shell).length, 4);
});

test('with an older plugin every card is house-to-house and nothing about types shows', async (t) => {
	const shell = await mountShell(t, {
		servant: servantWith((raw) => raw.portfolio.cards.forEach((card) => { delete card.territoryType; })),
	});
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	assert.deepEqual(typeChips(shell), []);
	assert.equal(shell.content.querySelector('.clm-territory-badge-row'), null);
	assert.equal(shownCards(shell).length, 4);
	assert.doesNotMatch(shell.content.textContent, /House-to-house/i);
});

test('approving a request for any card sends the chosen card', async (t) => {
	const shell = await mountShell(t, {
		servant: fixture.servant,
		answer: (route) => route === 'territory-servant/requests/req-1/approve' ? json(fixture.approveResponse) : null,
	});
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('Any available card'), 'the requests');
	const anyCard = [...shell.content.querySelectorAll('article')].find((article) => article.textContent.startsWith('Any available card'));
	shell.button(anyCard, 'Approve').click();
	const dialog = shell.panel.querySelector('.clm-admin-dialog');
	assert.deepEqual([...dialog.querySelectorAll('select')[0].options].map((option) => option.value), ['terr-3']);
	assert.deepEqual([...dialog.querySelectorAll('select')[0].options].map((option) => option.textContent), ['#3 · Knoll · Business']);
	shell.button(dialog, 'Approve request').click();
	await waitFor(() => shell.calls.writes.length === 1, 'the approval');
	assert.deepEqual(shell.calls.writes[0], { route: 'territory-servant/requests/req-1/approve', body: fixture.approveOpenEndedRequest });
});

test('a publisher\'s own request offers a free card of another group', async (t) => {
	// The publisher is in Group 1, whose only card is out; Group 2's card is free.
	const shell = await mountShell(t, {
		servant: servantWith((raw) => {
			raw.requests[0] = { ...raw.requests[0], groupId: 1, participantId: 'p-pub1', requesterName: 'Publisher One' };
		}),
		answer: (route) => route === 'territory-servant/requests/req-1/approve' ? json(fixture.approveResponse) : null,
	});
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('Any available card'), 'the requests');
	const anyCard = [...shell.content.querySelectorAll('article')].find((article) => article.textContent.startsWith('Any available card'));
	assert.equal(anyCard.textContent.includes('No free card'), false);
	shell.button(anyCard, 'Approve').click();
	const dialog = shell.panel.querySelector('.clm-admin-dialog');
	assert.deepEqual([...dialog.querySelectorAll('select')[0].options].map((option) => option.value), ['terr-3']);
	shell.button(dialog, 'Approve request').click();
	await waitFor(() => shell.calls.writes.length === 1, 'the approval');
	assert.equal(shell.calls.writes[0].route, 'territory-servant/requests/req-1/approve');
	assert.equal(shell.calls.writes[0].body.territoryId, 'terr-3');
});

// WordPress's REST routes send every code with the clm_ prefix; the contract leaves it out.
for (const code of ['clm_territory_servant_required', 'territory_servant_required']) {
	test(`when the tick is removed the Maps tab goes away on the next request (${code})`, async (t) => {
		const shell = await mountShell(t, {
			servant: fixture.servant,
			answer: (route) => route.endsWith('/decline')
				? json({ code, message: 'Only territory servants can do this.' }, 403)
				: null,
		});
		shell.openTab('Maps');
		await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
		const knoll = [...shell.content.querySelectorAll('article')].find((article) => article.textContent.startsWith('Territory 3'));
		shell.button(knoll, 'Decline').click();
		shell.button(shell.panel.querySelector('.clm-admin-dialog'), 'Decline request').click();
		await waitFor(() => shell.messages.at(-1) === 'This device can no longer manage territories.', 'the end of servant mode');
		assert.deepEqual(shell.calls.writes, [{ route: 'territory-servant/requests/req-2/decline', body: undefined }]);
		assert.deepEqual(shell.tabs(), ['Overview', 'Schedule', 'More']);
	});
}

test('a request note keeps its line break, and request times are the site\'s dates', async (t) => {
	const shell = await mountShell(t, {
		servant: servantWith((raw) => {
			// UTC+2: 23:30 UTC is 01:30 the next morning at the congregation.
			raw.requests[0].createdAt = '2029-12-29 23:30:00';
		}),
	});
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	const note = [...shell.content.querySelectorAll('p')].find((node) => node.textContent.startsWith('Note:'));
	assert.equal(note.textContent, 'Note: Need a card for Saturday\nNorth side please');
	assert.equal(note.className, 'clm-territory-note');
	const siteDate = new Intl.DateTimeFormat(undefined, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date('2029-12-30T12:00:00Z'));
	assert.ok(shell.article('Any available card').textContent.includes(`Requested: ${siteDate}`));
	assert.deepEqual([...shell.content.querySelectorAll('option')].map((option) => option.textContent).slice(0, 2), ['Service year 2030', 'Service year 2029']);
});

test('a request for a card that is out offers only Decline and says why', async (t) => {
	const shell = await mountShell(t, {
		servant: servantWith((raw) => {
			raw.cardStates[2] = { territoryId: 'terr-3', groupId: 2, issuable: false, holder: { type: 'group', name: 'Group 2', since: '2029-12-31', isYou: false } };
		}),
	});
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	const named = shell.article('Territory 3');
	assert.ok(named.textContent.includes('Territory 3 is out. Decline it, or mark the card returned first.'));
	assert.equal(shell.button(named, 'Approve'), undefined);
	assert.ok(shell.button(named, 'Decline'));
});

for (const code of ['clm_slot_conflict', 'slot_conflict']) {
	test(`WordPress's reason for a refused servant change is shown inline in the dialog, and the list is loaded again (${code})`, async (t) => {
		const shell = await mountShell(t, {
			servant: fixture.servant,
			answer: (route) => route === 'territory-servant/requests/req-2/approve'
				? json({ code, message: 'Territory is already assigned.' }, 409)
				: null,
		});
		shell.openTab('Maps');
		await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
		shell.button(shell.article('Territory 3'), 'Approve').click();
		const dialog = shell.dialog();
		shell.button(dialog, 'Approve request').click();
		// The reason stays inside the open dialog with inputs disabled and only Close visible,
		// while the list behind it refreshes and the page keeps the post-Close note.
		const note = 'Territory is already assigned. The list now shows the latest.';
		const dialogNote = 'Territory is already assigned. Close this to see the latest list.';
		await waitFor(() => shell.messages.at(-1) === note, 'the reason');
		assert.equal(shell.calls.servantLoads, 3, 'boot, the tab, and the list again after the refusal');
		assert.equal(shell.dialog(), dialog, 'dialog stays open for the inline conflict message');
		const alert = dialog.querySelector('[role="alert"]');
		assert.equal(alert.hidden, false);
		assert.equal(alert.textContent, dialogNote);
		assert.equal(shell.button(dialog, 'Approve request').hidden, true);
		assert.equal(shell.button(dialog, 'Close').disabled, false);
		assert.equal([...dialog.querySelectorAll('input, select, textarea')].every((field) => field.disabled), true);
		shell.button(dialog, 'Close').click();
		assert.equal(shell.dialog(), null);
	});
}

test('Mark returned always sends the date', async (t) => {
	const shell = await mountShell(t, {
		servant: fixture.servant,
		answer: (route) => {
			if (route === 'territory-servant/cards/terr-1') return json({ ...fixture.card, mapCard: null });
			if (route === 'territory-servant/cards/terr-1/return') return json(fixture.returnResponse);
			return null;
		},
	});
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	shell.button(shell.article('#1'), 'Preview card').click();
	await waitFor(() => shell.button(shell.content, 'Mark returned') !== undefined, 'the card');
	shell.button(shell.content, 'Mark returned').click();
	shell.button(shell.dialog(), 'Mark returned').click();
	await waitFor(() => shell.messages.includes('Territory 1 is marked returned.'), 'the return');
	assert.deepEqual(shell.calls.writes, [{ route: 'territory-servant/cards/terr-1/return', body: fixture.returnRequest }]);
});

test('a Group Overseer who is also a servant asks only for a card for their own group', async (t) => {
	const shell = await mountShell(t, {
		servant: fixture.servant,
		scopes: GROUP_OVERSEER_SCOPES,
		wpRole: 'clm_group_overseer',
		answer: (route) => {
			if (route === 'territory-requests') {
				return json({ groups: [{ id: 1, label: 'Group 1' }], requests: [{ ...fixture.servant.requests[2], note: 'First line\r\nsecond line' }] });
			}
			return null;
		},
	});
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	shell.button(shell.content, 'Request a territory card').click();
	assert.deepEqual([...shell.dialog().querySelectorAll('option')].map((option) => option.textContent), ['Group 1']);
	// The choice is named by a label, not by a heading that nothing ties to it.
	const picker = shell.dialog().querySelector('select');
	assert.equal(picker.labels.length, 1);
	assert.equal(picker.labels[0].querySelector('span').textContent, 'Group');
	assert.equal([...shell.dialog().querySelectorAll('h3')].some((heading) => heading.textContent === 'Group'), false);
});

test('a servant whose own request groups are refused keeps the servant list and tools', async (t) => {
	// A Group Overseer phone that became territory-only after a duty lapsed:
	// GET territory-servant still answers, GET territory-requests is refused.
	for (const status of [401, 403]) {
		await t.test(`HTTP ${status}`, async (t) => {
			const shell = await mountShell(t, {
				servant: fixture.servant,
				scopes: GROUP_OVERSEER_SCOPES,
				wpRole: 'clm_group_overseer',
				answer: (route) => {
					if (route === 'territory-requests') {
						return json({ code: status === 401 ? 'mobile_auth_failed' : 'clm_mobile_scope_forbidden', message: 'Refused.' }, status);
					}
					if (route === 'territory-servant/requests/req-2/decline') return json(fixture.declineResponse);
					return null;
				},
			});
			await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
			assert.ok(shell.calls.reads.some((read) => read.route === 'territory-requests'), 'the own groups were asked for');
			assert.equal(shell.button(shell.content, 'Request a territory card'), undefined);
			for (const text of ['Out: Group 1 since 2 Nov 2029', 'Any available card', 'S-13 territory record']) {
				assert.ok(shell.content.textContent.includes(text), text);
			}
			assert.ok(shell.button(shell.article('Territory 3'), 'Approve'));
			assert.ok(shell.button(shell.content, 'Share S-13 PDF'));
			assert.ok(shell.tabs().includes('Maps'));
			assert.ok(!shell.messages.includes('Your responsibilities changed in WordPress. The available sections were updated.'));

			// Refresh and a servant write load the list again, still without the refused groups.
			// Until the new list is drawn, the old one stays on screen with its buttons
			// disabled (a 401 is retried after a login refresh first), so wait for a new
			// card with Decline usable, not for text the old list has too.
			const redrawn = (previous) => {
				const card = shell.article('Territory 3');
				const decline = card === undefined ? undefined : shell.button(card, 'Decline');
				return card !== previous && decline !== undefined && !decline.disabled;
			};
			const loads = shell.calls.servantLoads;
			const listed = shell.article('Territory 3');
			shell.refresh();
			await waitFor(() => shell.calls.servantLoads === loads + 1 && redrawn(listed), 'the list again');
			const refreshed = shell.article('Territory 3');
			shell.button(refreshed, 'Decline').click();
			shell.button(shell.dialog(), 'Decline request').click();
			await waitFor(() => shell.calls.servantLoads === loads + 2 && redrawn(refreshed), 'the list after the decline');
			assert.deepEqual(shell.calls.writes, [{ route: 'territory-servant/requests/req-2/decline', body: undefined }]);
			assert.ok(shell.button(shell.article('Territory 3'), 'Decline'));
			assert.ok(!shell.messages.includes('Your responsibilities changed in WordPress. The available sections were updated.'));
		});
	}
});

for (const code of ['clm_group_scope_required', 'group_scope_required']) {
	test(`a refused group is said as WordPress says it, not as a change of role (${code})`, async (t) => {
		const shell = await mountShell(t, {
			servant: fixture.notServant,
			scopes: GROUP_OVERSEER_SCOPES,
			wpRole: 'clm_group_overseer',
			answer: (route, { method }) => {
				if (route === 'territory-cards') return json({ ...fixture.servant.portfolio, accessMode: 'allocated' });
				// WordPress refuses the group (it changed since the list was loaded).
				if (route === 'territory-requests' && method === 'POST') {
					return json({ code, message: 'You can ask for a card only for your own group.' }, 403);
				}
				if (route === 'territory-requests') return json({ groups: [{ id: 1, label: 'Group 1' }], requests: [] });
				return null;
			},
		});
		await waitFor(() => shell.content.textContent.includes('Allocated territory cards'), 'the card list');
		shell.button(shell.content, 'Request a territory card').click();
		shell.button(shell.dialog(), 'Send request').click();
		await waitFor(() => shell.messages.at(-1) === 'You can ask for a card only for your own group.', 'the refusal');
		assert.deepEqual(shell.calls.writes, [{ route: 'territory-requests', body: { territoryId: null, groupId: 1, note: '' } }]);
		assert.ok(!shell.messages.includes('Your responsibilities changed in WordPress. The available sections were updated.'));
	});
}

test('a failed first GET territory-servant is asked again on Refresh', async (t) => {
	const shell = await mountShell(t, {
		servant: fixture.servant,
		servantAnswer: (load) => load === 1 ? json({ code: 'internal_error', message: 'Try again.' }, 503) : null,
	});
	assert.deepEqual(shell.tabs(), ['Overview', 'Schedule', 'More']);
	shell.refresh();
	await waitFor(() => shell.tabs().includes('Maps'), 'the Maps tab');
	assert.equal(shell.calls.servantLoads, 2);
});

test('a failed first GET territory-servant is asked again when Territory opens', async (t) => {
	// A Group Overseer device has Territory anyway; opening it asks again.
	const overseer = await mountShell(t, {
		servant: fixture.servant,
		scopes: GROUP_OVERSEER_SCOPES,
		wpRole: 'clm_group_overseer',
		servantAnswer: (load) => load === 1 ? json({ code: 'internal_error', message: 'Try again.' }, 503) : null,
		answer: (route) => route === 'territory-requests' ? json({ groups: [{ id: 1, label: 'Group 1' }], requests: [] }) : null,
	});
	await waitFor(() => overseer.content.textContent.includes('All territory cards'), 'the servant list');
	assert.equal(overseer.calls.servantLoads, 2, 'boot, then once when Territory opened');
	assert.ok(overseer.content.textContent.includes('Out: Group 1 since 2 Nov 2029'));
});

test('pending territory requests show non-default card types and stay clean for house-to-house or older servers', async (t) => {
	const mixed = structuredClone(fixture.servant);
	mixed.requests = [
		...mixed.requests,
		{
			id: 'req-4',
			territoryId: 'terr-2',
			territoryNumber: 2,
			territoryLocality: 'Westbrook',
			groupId: 2,
			status: 'open',
			note: null,
			createdAt: '2029-12-31 10:00:00',
			updatedAt: '2029-12-31 10:00:00',
			resolvedAt: null,
		},
	];
	const shell = await mountShell(t, { servant: mixed });
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('Card requests'), 'the servant requests');
	const headings = [...shell.content.querySelectorAll('h3.clm-assignment-title')].map((heading) => heading.textContent);
	assert.ok(headings.includes('Territory 3 · Knoll · Business'));
	assert.ok(headings.includes('Any available card'));
	assert.ok(headings.includes('Territory 2 · Westbrook'));
	assert.ok(!headings.some((title) => title.includes('House-to-house')));
});

test('sendServantWrite keeps Give out dialog open with inputs intact on failure and closes on retry', async (t) => {
	let releaseIssue = null;
	let issueAttempt = 0;
	const shell = await mountShell(t, {
		servant: fixture.servant,
		answer: async (route) => {
			if (route === 'territory-servant/cards/terr-3') {
				return json({ ...fixture.card, territoryId: 'terr-3', number: 3, locality: 'Knoll', mapCard: null, highlightedRoads: [] });
			}
			if (route === 'territory-servant/cards/terr-3/issue') {
				issueAttempt += 1;
				if (releaseIssue) {
					const wait = releaseIssue;
					releaseIssue = null;
					await wait;
				}
				if (issueAttempt === 1) {
					return json({ code: 'clm_unavailable', message: 'Temporary connection drop.' }, 503);
				}
				return json(fixture.issueResponse);
			}
			return null;
		},
	});
	const doc = shell.panel.ownerDocument;
	shell.openTab('Maps');
	await waitFor(() => shell.content.textContent.includes('All territory cards'), 'the servant list');
	shell.button(shell.article('#3'), 'View card details').click();
	await waitFor(() => shell.button(shell.content, 'Give out') !== undefined, 'the card');
	shell.button(shell.content, 'Give out').click();

	const dialog = shell.dialog();
	const giveTo = dialog.querySelector('select');
	giveTo.value = 'circuit_overseer';
	giveTo.dispatchEvent(new doc.defaultView.Event('change'));
	const [nameInput, dateInput] = dialog.querySelectorAll('input');
	nameInput.value = 'Brother Example';
	dateInput.value = '2029-12-30';

	let resolveIssue;
	releaseIssue = new Promise((resolve) => { resolveIssue = resolve; });
	shell.button(dialog, 'Give out').click();

	await waitFor(() => shell.button(dialog, 'Give out').disabled, 'in-flight give-out');
	assert.equal(shell.dialog(), dialog);
	assert.equal(giveTo.disabled, true);
	assert.equal(nameInput.disabled, true);
	assert.equal(dateInput.disabled, true);
	assert.equal(shell.button(dialog, 'Close').disabled, true);
	doc.dispatchEvent(new doc.defaultView.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
	shell.panel.querySelector('.clm-ops-dialog-overlay').click();
	assert.equal(shell.dialog(), dialog, 'dismiss blocked while saving');

	resolveIssue();
	const alert = dialog.querySelector('[role="alert"]');
	await waitFor(() => !alert.hidden && alert.textContent.includes('Temporary connection drop.'), 'inline error');
	assert.equal(shell.dialog(), dialog);
	assert.equal(giveTo.value, 'circuit_overseer');
	assert.equal(nameInput.value, 'Brother Example');
	assert.equal(dateInput.value, '2029-12-30');
	assert.equal(nameInput.disabled, false);
	assert.equal(dateInput.disabled, false);
	assert.equal(shell.button(dialog, 'Give out').disabled, false);

	shell.button(dialog, 'Give out').click();
	await waitFor(() => shell.dialog() === null, 'dialog closed after retry');
	await waitFor(() => shell.messages.includes('Territory 3 is out to Group 2.'), 'saved confirmation');
});

test('territory request dialog keeps group and note on failure, shows 409 conflict inline, and closes on success', async (t) => {
	let releasePost = null;
	let postAttempt = 0;
	const shell = await mountShell(t, {
		servant: fixture.notServant,
		scopes: GROUP_OVERSEER_SCOPES,
		wpRole: 'clm_group_overseer',
		answer: async (route, { method }) => {
			if (route === 'territory-cards') return json({ ...fixture.servant.portfolio, accessMode: 'allocated' });
			if (route === 'territory-requests' && method === 'POST') {
				postAttempt += 1;
				if (releasePost) {
					const wait = releasePost;
					releasePost = null;
					await wait;
				}
				if (postAttempt === 1) return json({ code: 'clm_unavailable', message: 'Network hiccup.' }, 503);
				if (postAttempt === 2) return json({ code: 'clm_version_conflict', message: 'Already changed.' }, 409);
				return json({ id: 'req-new', status: 'open' }, 201);
			}
			if (route === 'territory-requests') {
				return json({ groups: [{ id: 1, label: 'Group 1' }, { id: 2, label: 'Group 2' }], requests: [] });
			}
			return null;
		},
	});
	const doc = shell.panel.ownerDocument;
	await waitFor(() => shell.content.textContent.includes('Allocated territory cards'), 'the card list');
	shell.button(shell.content, 'Request a territory card').click();
	const dialog = shell.dialog();
	const picker = dialog.querySelector('select');
	const note = dialog.querySelector('textarea');
	picker.value = '2';
	picker.dispatchEvent(new doc.defaultView.Event('change'));
	note.value = 'Need a flat street map for Saturday morning.';

	let resolvePost;
	releasePost = new Promise((resolve) => { resolvePost = resolve; });
	shell.button(dialog, 'Send request').click();
	await waitFor(() => shell.button(dialog, 'Send request').disabled, 'in-flight request');
	assert.equal(picker.disabled, true);
	assert.equal(note.disabled, true);
	assert.equal(shell.button(dialog, 'Close').disabled, true);
	doc.dispatchEvent(new doc.defaultView.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
	assert.equal(shell.dialog(), dialog);

	resolvePost();
	const alert = dialog.querySelector('[role="alert"]');
	await waitFor(() => !alert.hidden && alert.textContent.includes('Network hiccup.'), 'inline request error');
	assert.equal(shell.dialog(), dialog);
	assert.equal(picker.value, '2');
	assert.equal(note.value, 'Need a flat street map for Saturday morning.');
	assert.equal(picker.disabled, false);
	assert.equal(note.disabled, false);

	// 409 stale conflict keeps dialog open with inline conflict guidance and disabled fields.
	shell.button(dialog, 'Send request').click();
	await waitFor(() => alert.textContent.includes('Someone else changed this first. Close this to see the latest list.'), 'inline 409 conflict');
	assert.equal(shell.dialog(), dialog);
	assert.equal(shell.button(dialog, 'Send request').hidden, true);
	assert.equal(picker.disabled, true);
	assert.equal(note.disabled, true);
	assert.equal(shell.button(dialog, 'Close').disabled, false);
	shell.button(dialog, 'Close').click();
	assert.equal(shell.dialog(), null);

	// Fresh attempt succeeds and closes dialog.
	shell.button(shell.content, 'Request a territory card').click();
	const retryDialog = shell.dialog();
	retryDialog.querySelector('textarea').value = 'Second try';
	shell.button(retryDialog, 'Send request').click();
	await waitFor(() => shell.dialog() === null, 'dialog closed after request success');
	await waitFor(() => shell.messages.includes('Territory request sent.'), 'request sent confirmation');
});

test('territory complete dialog keeps date on failure, shows 409 conflict inline, and closes on success', async (t) => {
	let completeAttempt = 0;
	const shell = await mountShell(t, {
		servant: fixture.notServant,
		scopes: GROUP_OVERSEER_SCOPES,
		wpRole: 'clm_group_overseer',
		answer: async (route, { method }) => {
			if (route === 'territory-cards') return json({ ...fixture.servant.portfolio, accessMode: 'allocated' });
			if (route === 'territory-requests') return json({ groups: [{ id: 1, label: 'Group 1' }], requests: [] });
			if (route === 'territory-cards/terr-1') return json({ ...fixture.card, mapCard: null });
			if (route === 'territory-cards/terr-1/complete' && method === 'POST') {
				completeAttempt += 1;
				if (completeAttempt === 1) return json({ code: 'clm_unavailable', message: 'Could not save completion.' }, 503);
				if (completeAttempt === 2) return json({ code: 'clm_version_conflict', message: 'Stale.' }, 409);
				return json({ ok: true });
			}
			return null;
		},
	});
	await waitFor(() => shell.content.textContent.includes('Allocated territory cards'), 'the card list');
	shell.button(shell.article('#1'), 'Preview card').click();
	await waitFor(() => shell.button(shell.content, 'Mark complete') !== undefined, 'card detail');
	shell.button(shell.content, 'Mark complete').click();
	const dialog = shell.dialog();
	const dateInput = dialog.querySelector('input');
	dateInput.value = '2029-12-28';

	shell.button(dialog, 'Mark complete').click();
	const alert = dialog.querySelector('[role="alert"]');
	await waitFor(() => !alert.hidden && alert.textContent.includes('Could not save completion.'), 'inline complete error');
	assert.equal(shell.dialog(), dialog);
	assert.equal(dateInput.value, '2029-12-28');
	assert.equal(dateInput.disabled, false);

	shell.button(dialog, 'Mark complete').click();
	await waitFor(() => alert.textContent.includes('Someone else changed this first. Close this to see the latest list.'), 'inline complete 409');
	assert.equal(shell.dialog(), dialog);
	assert.equal(shell.button(dialog, 'Mark complete').hidden, true);
	assert.equal(dateInput.disabled, true);
	assert.equal(shell.button(dialog, 'Close').disabled, false);
	shell.button(dialog, 'Close').click();

	await waitFor(() => shell.article('#1') !== undefined, 'refreshed list after conflict');
	shell.button(shell.article('#1'), 'Preview card').click();
	await waitFor(() => shell.button(shell.content, 'Mark complete') !== undefined, 'card detail again');
	shell.button(shell.content, 'Mark complete').click();
	shell.dialog().querySelector('input').value = '2029-12-28';
	shell.button(shell.dialog(), 'Mark complete').click();
	await waitFor(() => shell.dialog() === null, 'dialog closed after complete success');
	await waitFor(() => shell.messages.includes('Territory marked complete.'), 'complete confirmation');
});

test('territory approve dialog keeps inputs on failure, shows 409 conflict inline, and closes on success', async (t) => {
	let approveAttempt = 0;
	const managerScopes = ['schedule:read', 'territories:cards:read', 'territories:request', 'territories:manage'];
	const shell = await mountShell(t, {
		servant: fixture.notServant,
		scopes: managerScopes,
		wpRole: 'clm_service_overseer',
		answer: async (route, { method }) => {
			if (route === 'territory-cards') return json(fixture.servant.portfolio);
			if (route === 'territory-requests' && method !== 'POST') {
				return json({ groups: [{ id: 1, label: 'Group 1' }], requests: [fixture.servant.requests[1]] });
			}
			if (route === 'territory-requests/req-2/approve' && method === 'POST') {
				approveAttempt += 1;
				if (approveAttempt === 1) return json({ code: 'clm_unavailable', message: 'Could not approve request.' }, 503);
				if (approveAttempt === 2) return json({ code: 'clm_version_conflict', message: 'Stale.' }, 409);
				return json({ ok: true });
			}
			return null;
		},
	});
	const doc = shell.panel.ownerDocument;
	shell.openTab('Maps');
	await waitFor(() => shell.article('Territory 3') !== undefined, 'manager requests');
	shell.button(shell.article('Territory 3'), 'Approve').click();
	const dialog = shell.dialog();
	const [, overseerRadio, nameInput, dateInput] = dialog.querySelectorAll('input');
	overseerRadio.checked = true;
	overseerRadio.dispatchEvent(new doc.defaultView.Event('change'));
	nameInput.value = 'Brother Visiting';
	dateInput.value = '2029-12-27';

	shell.button(dialog, 'Approve request').click();
	const alert = dialog.querySelector('[role="alert"]');
	await waitFor(() => !alert.hidden && alert.textContent.includes('Could not approve request.'), 'inline approve error');
	assert.equal(shell.dialog(), dialog);
	assert.equal(overseerRadio.checked, true);
	assert.equal(nameInput.value, 'Brother Visiting');
	assert.equal(dateInput.value, '2029-12-27');
	assert.equal(nameInput.disabled, false);
	assert.equal(dateInput.disabled, false);

	shell.button(dialog, 'Approve request').click();
	await waitFor(() => alert.textContent.includes('Someone else changed this first. Close this to see the latest list.'), 'inline approve 409');
	assert.equal(shell.dialog(), dialog);
	assert.equal(shell.button(dialog, 'Approve request').hidden, true);
	assert.equal(overseerRadio.disabled, true);
	assert.equal(nameInput.disabled, true);
	assert.equal(dateInput.disabled, true);
	assert.equal(shell.button(dialog, 'Close').disabled, false);
	shell.button(dialog, 'Close').click();

	await waitFor(() => shell.article('Territory 3') !== undefined, 'refreshed requests');
	shell.button(shell.article('Territory 3'), 'Approve').click();
	shell.dialog().querySelectorAll('input')[3].value = '2029-12-27';
	shell.button(shell.dialog(), 'Approve request').click();
	await waitFor(() => shell.dialog() === null, 'dialog closed after approve success');
	await waitFor(() => shell.messages.includes('Request approved.'), 'approve confirmation');
});

test('a request for a group WordPress refuses keeps its note, and the focus goes back to the button drawn again', async (t) => {
	const refusals = [
		json({ code: 'clm_group_scope_required', message: 'This group is outside the authorized scope.' }, 403),
		json({ code: 'clm_version_conflict', message: 'Already changed.' }, 409),
	];
	const shell = await mountShell(t, {
		servant: fixture.notServant,
		scopes: GROUP_OVERSEER_SCOPES,
		wpRole: 'clm_group_overseer',
		answer: (route, { method }) => {
			if (route === 'territory-cards') return json({ ...fixture.servant.portfolio, accessMode: 'allocated' });
			if (route === 'territory-requests' && method === 'POST') return refusals.shift() ?? json({ id: 'req-new', status: 'open' }, 201);
			if (route === 'territory-requests') return json({ groups: [{ id: 1, label: 'Group 1' }, { id: 2, label: 'Group 2' }], requests: [] });
			return null;
		},
	});
	const doc = shell.panel.ownerDocument;
	await waitFor(() => shell.content.textContent.includes('Allocated territory cards'), 'the card list');
	const ask = () => shell.button(shell.content, 'Request a territory card');
	const open = () => {
		ask().focus();
		ask().click();
		return shell.dialog();
	};
	const send = (dialog) => {
		shell.button(dialog, 'Send request').focus();
		shell.button(dialog, 'Send request').click();
	};
	const dialog = open();
	const first = ask();
	const alert = dialog.querySelector('[role="alert"]');
	dialog.querySelector('textarea').value = 'For Saturday.';
	send(dialog);
	await waitFor(() => alert.textContent === 'This group is outside the authorized scope.', 'the refusal in the dialog');
	assert.equal(shell.dialog(), dialog);
	assert.equal(doc.activeElement, alert);
	assert.equal(dialog.querySelector('textarea').value, 'For Saturday.');

	// Changed meanwhile: the list is drawn again under the dialog, with another button.
	send(dialog);
	await waitFor(() => alert.textContent.includes('Close this to see the latest list.') && !shell.button(dialog, 'Close').disabled, 'the conflict');
	assert.equal(first.isConnected, false);
	shell.button(dialog, 'Close').click();
	assert.equal(doc.activeElement, ask());

	const second = ask();
	send(open());
	await waitFor(() => shell.messages.includes('Territory request sent.'), 'the confirmation');
	assert.equal(shell.dialog(), null);
	assert.equal(second.isConnected, false);
	assert.equal(doc.activeElement, ask());
});

test('non-servant territory approve dialog groups assignee type radios in a native fieldset and legend', async (t) => {
	const shell = await mountShell(t, {
		servant: null,
		scopes: ['schedule:read', 'territories:cards:read', 'territories:request', 'territories:manage'],
		wpRole: 'clm_service_overseer',
		servantAnswer: () => json({ code: 'clm_territory_servant_required', message: 'Not a territory servant.' }, 403),
		answer: (route) => {
			if (route === 'territory-cards') return json(fixture.servant.portfolio);
			if (route === 'territory-requests') {
				return json({
					groups: [{ id: 1, label: 'Group 1' }],
					requests: [
						{
							id: 'req-9',
							territoryId: 'terr-2',
							territoryNumber: 2,
							territoryLocality: 'Westbrook',
							groupId: 1,
							status: 'open',
							note: null,
							createdAt: '2029-12-31 10:00:00',
							updatedAt: '2029-12-31 10:00:00',
							resolvedAt: null,
						},
					],
				});
			}
			return null;
		},
	});
	shell.openTab('Maps');
	await waitFor(() => shell.button(shell.content, 'Approve') !== undefined, 'territory approve button');
	shell.button(shell.content, 'Approve').click();
	const dialog = shell.panel.querySelector('.clm-admin-dialog');
	assert.ok(dialog, 'approve dialog opened');
	const radios = [...dialog.querySelectorAll('input[name="clm-assignee-type"]')];
	assert.equal(radios.length, 2);
	const fieldset = radios[0].closest('fieldset');
	assert.ok(fieldset, 'assignee type radios sit inside a fieldset');
	assert.equal(fieldset.className, 'clm-app-fieldset');
	assert.equal(fieldset.firstElementChild?.tagName, 'LEGEND');
	assert.equal(fieldset.firstElementChild?.textContent, 'Assign territory to');
	assert.equal(radios[1].closest('fieldset'), fieldset);
	assert.match(fieldset.style.minWidth, /^0(px)?$/);
});
