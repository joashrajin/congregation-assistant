// Node-native JSDOM tests (the filename keeps them out of Vitest) for the request to look at
// the family's emergency information, in the administrator web app: an administrator is a
// publisher too, and a family's contact may well be one. The contract is
// contracts/fixtures/mobile-emergency-info-request-v1.json (since plugin 0.1.336).
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { familyRecordSite } from './support/family-record-site.mjs';
import { countRequests } from './support/open-requests.mjs';
import { coreWithoutSharedUiBuilders } from './support/older-core.mjs';

const origin = 'https://example.test';
const deviceId = 'admin-emergency-request-device';
const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const contract = fixture('mobile-emergency-info-request-v1.json');
const { emergencyInfoRequest: request } = contract.me;
const selfInfo = fixture('mobile-self-emergency-info-v1.json');
// The family's record as it was before the request, which it answers for.
const before = { ...selfInfo.response, updatedAt: contract.confirmRequest.expectedUpdatedAt };
const notice = { id: 'notif-emergency-1', occurrenceDate: null, previousDate: null, month: null, year: null, createdAt: '2030-01-07T08:00:00Z', readAt: null, ...contract.inboxItem };
const inboxWith = (readAt) => ({ items: [{ ...notice, readAt }], unreadCount: readAt ? 0 : 1, version: (readAt ? 'b' : 'a').repeat(32) });
const STYLES = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8');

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

/** The administrator shell on its Overview. answer({route, method, body}) answers a request; the rest is stock. */
async function mountShell(t, { answer = () => undefined, me = () => ({ emergencyInfoRequest: request }), olderCore = false, scopes = ['schedule:read', 'assignments:self'] } = {}) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-emergency-request-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		olderCore
			? writeFile(join(directory, 'core'), await coreWithoutSharedUiBuilders(), 'utf8')
			: copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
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
		MutationObserver: dom.window.MutationObserver,
		navigator: {},
		fetch: open.counted(async (url, options = {}) => {
			const route = new URL(String(url)).pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const method = options.method || 'GET';
			const body = options.body ? JSON.parse(String(options.body)) : null;
			calls.push({ route, method, body });
			const special = await answer({ route, method, body });
			if (special !== undefined) return special;
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					scopes,
					wpRole: 'clm_secretary',
					wpRoleLabel: 'Secretary',
					isAdministrator: false,
					participant: { participantId: 'p-alex', displayName: 'Alex Example' },
					...me(),
				});
			}
			if (route === 'self-emergency-info' && method === 'GET') return json(before);
			if (route === 'self-emergency-info/confirm') return json(contract.confirmResponse);
			if (route === 'inbox') return json({ items: [], unreadCount: 0, version: 'a'.repeat(32) });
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
	};
	const previous = new Map(Object.keys(globals).map((name) => [name, Object.getOwnPropertyDescriptor(globalThis, name)]));
	for (const [name, value] of Object.entries(globals)) Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const session = {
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
		appVersion: '0.1.336',
		helpers: { showMessage: () => {} },
		setBusy: () => {},
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => true,
	});
	t.after(async () => {
		try {
			shell.unmount();
			await open.ended();
		} finally {
			for (const [name, descriptor] of previous) {
				if (descriptor) Object.defineProperty(globalThis, name, descriptor);
				else delete globalThis[name];
			}
			dom.window.close();
		}
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	await open.ended();
	const dialog = () => doc.querySelector('.clm-admin-dialog');
	return {
		dom,
		doc,
		content,
		calls,
		ended: () => open.ended(),
		title: () => doc.querySelector('#clm-admin-title').textContent,
		card: () => content.querySelector('[data-clm-emergency-request]'),
		dialog,
		button: (text) => [...(dialog()?.querySelectorAll('button') ?? [])].find((node) => node.textContent === text && !node.closest('[hidden]')) ?? null,
		box: (label) => [...dialog().querySelectorAll('label')].find((node) => node.firstElementChild?.textContent === label).querySelector('input'),
		sent: (method, route) => calls.filter((call) => call.method === method && call.route === route),
		async openCard() {
			content.querySelector('[data-clm-emergency-request] button').click();
			await waitFor(() => dialog()?.querySelector('.clm-app-form'), 'the form');
		},
		refresh() {
			doc.querySelector('#clm-admin-refresh').click();
			return open.ended();
		},
	};
}

function type(shell, box, value) {
	box.value = value;
	box.dispatchEvent(new shell.dom.window.Event('input', { bubbles: true }));
}

function submit(shell) {
	shell.dialog().querySelector('form').dispatchEvent(new shell.dom.window.Event('submit', { bubbles: true, cancelable: true }));
}

test('the Overview shows the elders\' message, and one button opens the family\'s own form', async (t) => {
	const shell = await mountShell(t);
	const card = shell.card();
	assert.ok(card, 'the card is on the Overview');
	assert.equal(card.querySelector('h2').textContent, 'Review family emergency info');
	assert.deepEqual([...card.querySelectorAll('p')].map((node) => node.textContent), [request.message, 'Family: Example family']);
	assert.deepEqual([...card.querySelectorAll('button')].map((node) => node.textContent), ['Review emergency info']);
	const used = new Set([card, ...card.querySelectorAll('[class]')].flatMap((node) => [...node.classList]));
	assert.deepEqual([...used].filter((name) => !new RegExp(`\\.${name}(?![\\w-])`).test(STYLES)), [], 'each class is in the stylesheet');

	await shell.openCard();
	assert.equal(shell.dialog().querySelector('h2').textContent, 'Family emergency info');
	assert.ok(shell.button('Still up to date'));
	shell.button('Close').click();
	assert.equal(shell.doc.activeElement, shell.card().querySelector('button'));
});

test('"Still up to date" takes the card away, and a change saved afterwards names the new version', async (t) => {
	let saved = null;
	let shell = null;
	shell = await mountShell(t, {
		answer: ({ route, method, body }) => {
			// WordPress marks the notice read once the family has answered.
			if (route === 'inbox') return json(inboxWith(shell?.sent('POST', 'self-emergency-info/confirm').length ? '2030-01-07T09:12:44Z' : null));
			if (route !== 'self-emergency-info' || method !== 'PUT') return undefined;
			saved = body;
			// WordPress refuses any version but the one its own answer to the confirmation named.
			if (body.expectedUpdatedAt !== contract.confirmResponse.updatedAt) return json({ code: 'clm_stale_row', message: 'Someone else changed this.' }, 409);
			return json({ ...before, payload: { ...before.payload, contactPhone: body.contactPhone }, updatedAt: '2030-01-07 09:20:00' });
		},
	});
	const unread = () => shell.doc.querySelector('#clm-admin-inbox-badge');
	assert.equal(unread().textContent, '1');
	await shell.openCard();
	shell.button('Still up to date').click();
	await waitFor(() => /confirmed as up to date/.test(shell.dialog().textContent), 'the thanks');
	assert.deepEqual(shell.sent('POST', 'self-emergency-info/confirm').map((call) => call.body), [contract.confirmRequest]);
	assert.equal(shell.card(), null);
	assert.equal(shell.button('Still up to date'), null);
	await shell.ended();
	assert.equal(unread().hidden, true, 'the Inbox was read again');

	type(shell, shell.box('Family contact phone'), '082 555 0000');
	submit(shell);
	await waitFor(() => saved !== null, 'the save');
	await shell.ended();
	assert.equal(saved.expectedUpdatedAt, contract.confirmResponse.updatedAt);
	assert.equal(shell.sent('PUT', 'self-emergency-info').length, 1);
	assert.equal(shell.box('Family contact phone').value, '082 555 0000');
	assert.doesNotMatch(shell.dialog().textContent, /Someone else changed this/);
});

test('"Still up to date" is only there while nothing in the form was changed', async (t) => {
	const shell = await mountShell(t);
	await shell.openCard();
	const phone = shell.box('Family contact phone');
	const asSaved = phone.value;
	type(shell, phone, '082 555 0000');
	assert.equal(shell.button('Still up to date'), null, 'a correction is saved, never dropped');
	type(shell, phone, asSaved);
	assert.ok(shell.button('Still up to date'));
});

test('a save WordPress could not take leaves both buttons working, and saving answers the request', async (t) => {
	let fail = true;
	const shell = await mountShell(t, {
		answer: ({ route, method }) => {
			if (route !== 'self-emergency-info' || method !== 'PUT') return undefined;
			return fail ? json({ code: 'clm_busy', message: 'Try again in a moment.' }, 503) : json({ ...before, updatedAt: '2030-01-07 09:20:00' });
		},
	});
	await shell.openCard();
	submit(shell);
	await waitFor(() => /Try again in a moment|could not/.test(shell.dialog().textContent), 'the refusal');
	await shell.ended();
	assert.equal(shell.button('Still up to date').disabled, false);
	assert.equal(shell.button('Save emergency info').disabled, false);
	assert.ok(shell.card());

	fail = false;
	submit(shell);
	await waitFor(() => shell.card() === null, 'the card to go');
	await shell.ended();
	assert.equal(shell.button('Still up to date'), null);
});

test('a profile asked for before the answer does not bring the card back; a new request does', async (t) => {
	let release = null;
	let current = request;
	let hold = false;
	const shell = await mountShell(t, {
		me: () => (current ? { emergencyInfoRequest: current } : {}),
		answer: async ({ route }) => {
			if (route !== 'me' || !hold) return undefined;
			hold = false;
			await new Promise((resolve) => { release = resolve; });
			return undefined;
		},
	});
	hold = true;
	shell.doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => release !== null, 'the profile to be asked for');
	await waitFor(() => shell.card() !== null, 'the Overview');
	await shell.openCard();
	shell.button('Still up to date').click();
	await waitFor(() => shell.card() === null, 'the card to go');
	release();
	await shell.ended();
	assert.equal(shell.card(), null, 'the older answer still named the request');
	shell.button('Close').click();

	current = null;
	await shell.refresh();
	assert.equal(shell.card(), null);
	current = { ...request, revision: 3, requestedAt: '2030-01-08 08:00:00', message: 'Please look once more.' };
	await shell.refresh();
	await waitFor(() => shell.card() !== null, 'the new request');
	assert.match(shell.card().textContent, /Please look once more\./);
});

test('a profile that answers after the rest of a refresh still brings a new request to the Overview', async (t) => {
	let release = null;
	let current = null;
	const shell = await mountShell(t, {
		me: () => (current ? { emergencyInfoRequest: current } : {}),
		answer: async ({ route }) => {
			if (route === 'me' && current) await new Promise((resolve) => { release = resolve; });
			return undefined;
		},
	});
	assert.equal(shell.card(), null);
	current = request;
	const reads = shell.sent('GET', 'assignments').length;
	shell.doc.querySelector('#clm-admin-refresh').click();
	await waitFor(() => release !== null && shell.sent('GET', 'assignments').length > reads, 'the refresh');
	// The other answers are drawn by now; only the profile is still on its way.
	await new Promise((resolve) => setTimeout(resolve, 200));
	assert.equal(shell.card(), null);
	release();
	await waitFor(() => shell.card() !== null, 'the card');
});

test('a family that answered meanwhile is thanked and shown what is saved', async (t) => {
	let answered = false;
	const shell = await mountShell(t, {
		answer: ({ route, method }) => {
			if (route === 'self-emergency-info/confirm') {
				answered = true;
				return json({ code: 'clm_stale_row', message: 'Someone else changed this.' }, 409);
			}
			if (route === 'self-emergency-info' && method === 'GET' && answered) return json({ ...before, updatedAt: '2030-01-07 08:30:00' });
			return undefined;
		},
	});
	await shell.openCard();
	shell.button('Still up to date').click();
	await waitFor(() => /Your family has answered already/.test(shell.dialog().textContent), 'the explanation');
	assert.equal(shell.card(), null);
	assert.equal(shell.button('Still up to date'), null);
});

test('the notice in the Inbox opens the form over the Overview, also when the request came after the start', async (t) => {
	let known = false;
	const shell = await mountShell(t, {
		me: () => (known ? { emergencyInfoRequest: request } : {}),
		answer: ({ route }) => (route.startsWith('inbox') ? json(inboxWith(null)) : undefined),
	});
	assert.equal(shell.card(), null);
	known = true;
	shell.doc.querySelector('#clm-admin-inbox-btn').click();
	await waitFor(() => shell.content.querySelector('.clm-inbox-item'), 'the Inbox');
	const row = shell.content.querySelector('.clm-inbox-item');
	assert.equal(row.querySelector('.clm-inbox-category').textContent, 'Emergency');
	assert.match(row.textContent, /Update family emergency details/);
	row.click();
	await waitFor(() => shell.dialog()?.querySelector('.clm-app-form'), 'the form');
	assert.ok(shell.button('Still up to date'), 'the request was looked up too');
	await shell.ended();
	assert.ok(shell.card());
	shell.button('Close').click();
	assert.equal(shell.doc.activeElement, shell.card().querySelector('button'));
});

for (const [name, me] of [
	['no request', {}],
	['a request that is not the contract\'s', { emergencyInfoRequest: { ...request, requestedAt: 'yesterday' } }],
]) {
	test(`with ${name} there is no card, and the form has nothing to confirm`, async (t) => {
		const shell = await mountShell(t, { me: () => me });
		assert.equal(shell.card(), null);
		[...shell.doc.querySelectorAll('#clm-admin-nav button')].find((node) => node.textContent === 'More').click();
		const row = shell.content.querySelector('[data-clm-more-target="emergency-info"]');
		assert.match(row.textContent, /Your family/);
		row.click();
		await waitFor(() => shell.dialog()?.querySelector('.clm-app-form'), 'the form');
		assert.equal(shell.button('Still up to date'), null);
	});
}

test('a family without a record is asked to enter one, not to confirm it', async (t) => {
	const shell = await mountShell(t, {
		me: () => ({ emergencyInfoRequest: { ...request, hasRecord: false } }),
		answer: ({ route, method }) => (route === 'self-emergency-info' && method === 'GET'
			? json({ ...before, hasRecord: false, payload: null, updatedAt: null })
			: undefined),
	});
	assert.equal(shell.card().querySelector('h2').textContent, 'Enter family emergency info');
	assert.equal(shell.card().querySelector('button').textContent, 'Enter emergency info');
	await shell.openCard();
	assert.equal(shell.button('Still up to date'), null);
	assert.ok(shell.button('Save emergency info'));
});

test('on a page opened before the update, whose ./core cannot draw the card, the form still works', async (t) => {
	const site = familyRecordSite(before);
	const shell = await mountShell(t, {
		olderCore: true,
		answer: (sent) => {
			if (sent.route !== 'self-emergency-info') return undefined;
			const { body, status } = site.answer(sent);
			return json(body, status);
		},
	});
	assert.equal(shell.card(), null);
	[...shell.doc.querySelectorAll('#clm-admin-nav button')].find((node) => node.textContent === 'More').click();
	shell.content.querySelector('[data-clm-more-target="emergency-info"]').click();
	await waitFor(() => shell.dialog()?.querySelector('.clm-app-form'), 'the form');
	assert.equal(shell.button('Still up to date'), null);
	assert.ok(shell.button('Save emergency info'));

	// It cannot compare the saved record with the form either: that is drawn, with WordPress's own words.
	site.confirm();
	submit(shell);
	await waitFor(() => /Someone else changed this/.test(shell.dialog().textContent), 'the refusal');
	await shell.ended();
	submit(shell);
	await shell.ended();
	assert.equal(site.saves.length, 2);
	assert.equal(site.saves[1] > before.updatedAt, true, 'the next save names the version that was read');
	assert.doesNotMatch(shell.dialog().textContent, /Someone else changed this/);
});

/** The shell with a WordPress that keeps the family's record, and the version of it that a save must name. */
async function mountSite(t, options = {}) {
	const site = familyRecordSite(before);
	// The request whose answer is lost once, whether the record can be read, and what GET me waits for.
	const network = { lost: null, readable: true, profile: null };
	const shell = await mountShell(t, {
		...options,
		answer: async (sent) => {
			if (sent.route === 'me') await network.profile;
			if (sent.route === 'inbox') return json(inboxWith(site.answered ? '2030-01-07T09:12:44Z' : null));
			if (!sent.route.startsWith('self-emergency-info')) return undefined;
			if (sent.method === 'GET' && !network.readable) throw new TypeError('Failed to fetch');
			const { body, status } = site.answer(sent);
			if (sent.method === network.lost) {
				network.lost = null;
				throw new TypeError('Failed to fetch');
			}
			return json(body, status);
		},
	});
	const badge = shell.doc.querySelector('#clm-admin-inbox-badge');
	assert.equal(badge.textContent, '1', 'the bell counts the notice');
	return Object.assign(shell, {
		site,
		network,
		badge,
		phone: () => shell.box('Family contact phone'),
		notes: () => shell.dialog().querySelector('textarea'),
		email: () => shell.dialog().querySelector('input[type="email"]'),
		said: () => shell.dialog().querySelector('.clm-app-notice[tabindex="-1"]').textContent,
		async save() {
			submit(shell);
			await shell.ended();
		},
	});
}

test('a save that went through takes the card and the notice in the bell away', async (t) => {
	const shell = await mountSite(t);
	await shell.openCard();
	type(shell, shell.phone(), '082 555 0000');
	await shell.save();
	assert.deepEqual(shell.site.saves, [before.updatedAt]);
	assert.equal(shell.card(), null);
	assert.equal(shell.badge.hidden, true);
});

for (const refreshed of [false, true]) {
	test(`what was typed is saved when somebody else in the family only confirmed the record meanwhile${refreshed ? ', also when a refresh took the card away' : ''}`, async (t) => {
		let current = request;
		const shell = await mountSite(t, { me: () => (current ? { emergencyInfoRequest: current } : {}) });
		let release = null;
		if (refreshed) {
			const asked = shell.sent('GET', 'me').length;
			shell.network.profile = new Promise((resolve) => { release = resolve; });
			shell.doc.querySelector('#clm-admin-refresh').click();
			await waitFor(() => shell.sent('GET', 'me').length > asked && shell.card() !== null, 'the refresh');
		}
		await shell.openCard();
		type(shell, shell.phone(), '082 555 0000');
		type(shell, shell.notes(), 'The spare key is at number 9.');
		shell.site.confirm();
		if (refreshed) {
			current = null;
			release();
			await waitFor(() => shell.card() === null, 'the card to go');
			assert.equal(shell.phone().value, '082 555 0000');
		}
		const confirmed = shell.site.record().updatedAt;
		await shell.save();
		assert.deepEqual(shell.site.saves, [before.updatedAt, confirmed], 'sent once more, under the new version');
		assert.equal(shell.site.record().payload.contactPhone, '082 555 0000');
		assert.equal(shell.site.record().payload.additionalNotes, 'The spare key is at number 9.');
		assert.deepEqual([shell.phone().value, shell.notes().value], ['082 555 0000', 'The spare key is at number 9.']);
		assert.equal(shell.said(), 'Family emergency info saved.', 'no refusal is left in the form');
		assert.equal(shell.card(), null);
		assert.equal(shell.badge.hidden, true, 'the bell no longer counts the notice');
	});
}

test('details that somebody else really changed are never written over: they are shown, and it is said that the typing is gone', async (t) => {
	const shell = await mountSite(t);
	await shell.openCard();
	type(shell, shell.phone(), '082 555 0000');
	shell.site.change({ contactPhone: '082 555 0111' });
	await shell.save();
	assert.match(shell.said(), /changed meanwhile, so what you typed was not saved\. The form now shows the saved details\./);
	assert.equal(shell.phone().value, '082 555 0111');
	assert.deepEqual(shell.site.saves, [before.updatedAt], 'sent once');
	assert.equal(shell.site.record().payload.contactPhone, '082 555 0111');
	assert.equal(shell.card(), null, 'the family has answered');

	// Typed again, it is saved over what the form shows.
	type(shell, shell.phone(), '082 555 0000');
	await shell.save();
	assert.equal(shell.said(), 'Family emergency info saved.');
	assert.equal(shell.site.record().payload.contactPhone, '082 555 0000');
});

test('a record that was deleted meanwhile is not saved again by itself, and it is said that the typing is gone', async (t) => {
	const shell = await mountSite(t);
	await shell.openCard();
	type(shell, shell.phone(), '082 555 0000');
	shell.site.remove();
	await shell.save();
	assert.equal(shell.said(), 'The saved details were deleted meanwhile, so what you typed was not saved. Enter the details again if they are still needed.');
	assert.equal(shell.phone().value, '');
	assert.deepEqual(shell.site.saves, [before.updatedAt], 'sent once');
	assert.equal(shell.site.record().hasRecord, false);
	assert.ok(shell.card(), 'the elders still ask');
});

test('a change typed after a confirmation whose answer was lost is saved', async (t) => {
	const shell = await mountSite(t);
	await shell.openCard();
	shell.network.lost = 'POST';
	shell.button('Still up to date').click();
	await shell.ended();
	assert.ok(shell.site.answered);
	assert.notEqual(shell.said(), '');

	type(shell, shell.phone(), '082 555 0000');
	await shell.save();
	assert.equal(shell.said(), 'Family emergency info saved.');
	assert.equal(shell.site.record().payload.contactPhone, '082 555 0000');
	assert.equal(shell.phone().value, '082 555 0000');
	assert.equal(shell.card(), null);
});

test('a save whose answer was lost is not called unsaved when it is sent again', async (t) => {
	const shell = await mountSite(t);
	await shell.openCard();
	// WordPress keeps both in its own way, and that is no change by somebody else.
	type(shell, shell.phone(), '082  555 0000');
	type(shell, shell.email(), 'Family@Example.com');
	shell.network.lost = 'PUT';
	await shell.save();
	assert.notEqual(shell.said(), '');
	await shell.save();
	assert.equal(shell.said(), 'Family emergency info saved.');
	assert.deepEqual([shell.phone().value, shell.email().value], ['082 555 0000', 'family@example.com']);
	assert.equal(shell.card(), null);
	assert.equal(shell.badge.hidden, true);
});

test('what is typed after a save whose answer was lost is saved too', async (t) => {
	const shell = await mountSite(t);
	await shell.openCard();
	type(shell, shell.phone(), '082 555 0000');
	shell.network.lost = 'PUT';
	await shell.save();
	type(shell, shell.notes(), 'The spare key is at number 9.');
	await shell.save();
	assert.equal(shell.said(), 'Family emergency info saved.');
	assert.equal(shell.site.record().payload.contactPhone, '082 555 0000');
	assert.equal(shell.site.record().payload.additionalNotes, 'The spare key is at number 9.');
	assert.equal(shell.notes().value, 'The spare key is at number 9.');
});

test('"Still up to date" after a save whose answer was lost shows what is saved, not the form as it was', async (t) => {
	const shell = await mountSite(t);
	await shell.openCard();
	const known = shell.phone().value;
	type(shell, shell.phone(), '082 555 0000');
	shell.network.lost = 'PUT';
	await shell.save();
	type(shell, shell.phone(), known);
	shell.button('Still up to date').click();
	await shell.ended();
	assert.match(shell.said(), /This is what is saved now/);
	assert.equal(shell.phone().value, '082 555 0000');
});

test('when the saved record cannot be read after a refusal, the typing stays and Save works again', async (t) => {
	const shell = await mountSite(t);
	await shell.openCard();
	type(shell, shell.phone(), '082 555 0000');
	shell.site.confirm();
	shell.network.readable = false;
	await shell.save();
	assert.equal(shell.said(), 'This save did not go through. What you typed is still here. Press Save emergency info again.');
	assert.equal(shell.phone().value, '082 555 0000');

	shell.network.readable = true;
	await shell.save();
	assert.equal(shell.said(), 'Family emergency info saved.');
	assert.equal(shell.site.record().payload.contactPhone, '082 555 0000');
});
