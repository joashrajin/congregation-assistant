// Node-native JSDOM tests for the iPad administrator web app's Connect section against plugin
// 0.1.230's combined codes (contracts/fixtures/mobile-connect-links-v1.json, combined): the
// person, then the device (Android phone or iPhone or iPad), WordPress deciding the kind;
// administrators shown unavailable with WordPress's reason; {participantId, clientType} once the
// list says webCodes at all and {participantId} before; answers read with exactly the contract's
// keys; links and codes for another site revoked; the code card and its share text; the rows'
// kinds and the revoke wording; and the refusals in plain words. The filename avoids Vitest.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const connectFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url), 'utf8'));
const combined = connectFixture.combined;

const origin = 'https://example.test';
const deviceId = 'admin-connect-combined-device';
const WEB_REASON = "An administrator's code or link is made on an Android administrator phone or on the Mobile App page in WordPress.";

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function refusal(status, code, message) {
	return json({ code: `clm_${code}`, message, data: { status } }, status);
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

/**
 * The list as WordPress sends it to an iPad: plugin 0.1.230's, where every administrator is
 * unavailable to a web device with WordPress's reason (Mobile::administrator_refusal()).
 */
function iPadOverview({ webCodes = true } = {}) {
	const overview = structuredClone(combined.overviewAsSecretary);
	for (const person of overview.people) {
		if (person.kind === 'administrator') Object.assign(person, { available: false, reason: WEB_REASON });
	}
	overview.webCodes = webCodes;
	return overview;
}

/** Today's core without the exports [names]: what a page opened before an update still holds. */
async function coreWithout(names) {
	const today = await readFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8');
	return today.replace(
		/^export ((?:async )?function ([A-Za-z0-9_$]+))/gm,
		(whole, declaration, name) => (names.includes(name) ? declaration : whole)
	);
}

const COMBINED_CORE_EXPORTS = [
	'parseCreatedPublisherLink', 'parseCreatedWebCode', 'connectLinkOnSite', 'webAppAddressOnSite', 'groupedWebCode', 'webCodeShareText',
];

async function loadAdminWebApp(t, coreSource) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-connect-combined-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		coreSource === undefined
			? copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core'))
			: writeFile(join(directory, 'core'), coreSource, 'utf8'),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

/**
 * The Secretary's iPad on the Connect section. [overview] is what GET /connect-links answers
 * (a function, read on every request); [create] answers POST /connect-links ({ body }).
 */
async function openConnect(t, { overview, create, coreSource }) {
	const admin = await loadAdminWebApp(t, coreSource);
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
	const shared = [];
	const copied = [];
	const calls = [];
	const navMock = {
		share: async (payload) => { shared.push(payload); },
		canShare: () => true,
		clipboard: { writeText: async (text) => { copied.push(text); } },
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
			const method = options.method || 'GET';
			calls.push({ route, method, body });
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes: ['schedule:read'], wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'connect-links' && method === 'GET') return json(overview());
			if (route === 'connect-links' && method === 'POST') return create({ body });
			if (/^connect-links\/[^/]+\/revoke$/.test(route) && method === 'POST') return json(overview());
			return json({}, 404);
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
		scopes: ['schedule:read'],
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const notices = [];
	const shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.230',
		helpers: { showMessage: (text, kind) => notices.push({ text, kind }) },
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => true,
	});
	t.after(() => {
		try {
			globalThis.document = dom.window.document;
			globalThis.HTMLElement = dom.window.HTMLElement;
			globalThis.CustomEvent = dom.window.CustomEvent;
			shell.unmount();
		} finally {
			for (const [name, value] of previous) {
				if (value === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, value);
			}
			dom.window.close();
		}
	});
	const doc = dom.window.document;
	const content = doc.querySelector('#clm-admin-content');
	const dialog = () => doc.querySelector('.clm-admin-dialog');
	const within = (root, text) => (root ? [...root.querySelectorAll('button')].find((b) => b.textContent === text && !b.hidden) : undefined);
	const idle = () => [...doc.querySelectorAll('#clm-admin-nav button')].every((button) => !button.disabled);
	const harness = {
		dom,
		calls,
		shared,
		copied,
		notices,
		content,
		dialog,
		idle,
		toast: () => doc.querySelector('[data-clm-admin-toast]')?.textContent ?? '',
		pageButton: (text) => within(content, text),
		dialogButton: (text) => within(dialog(), text),
		dialogTitle: () => dialog()?.querySelector('h2')?.textContent ?? '',
		dialogError: () => {
			const problem = dialog()?.querySelector('.clm-app-notice--error[role="alert"]');
			return problem && !problem.hidden ? problem.textContent : '';
		},
		/** The person radio for [id] in the open dialog. */
		personRadio: (id) => dialog()?.querySelector(`input[name="clm-connect-link-person"][value="${id}"]`) ?? null,
		/** The row (label) of the person [id] in the open dialog. */
		personRow: (id) => dialog()?.querySelector(`input[name="clm-connect-link-person"][value="${id}"]`)?.closest('label') ?? null,
		deviceRadio: (clientType) => dialog()?.querySelector(`input[name="clm-connect-device"][value="${clientType}"]`) ?? null,
		posts: () => calls.filter((call) => call.route === 'connect-links' && call.method === 'POST'),
		revokes: () => calls.filter((call) => /\/revoke$/.test(call.route)),
		cards: () => [...content.querySelectorAll('article.clm-app-card')],
	};
	await shell.showTab('connect');
	await waitFor(() => content.textContent.includes('Recent links') && idle(), 'connect links loaded');
	return harness;
}

/** Choose [id] in the person step, then (when codes are offered) Next. */
async function choosePerson(harness, id, next = true) {
	harness.pageButton(harness.pageButton('Connect someone') ? 'Connect someone' : 'Create a link').click();
	await waitFor(() => harness.personRadio(id) !== null, 'person chooser');
	harness.personRadio(id).click();
	if (next) {
		harness.dialogButton('Next').click();
		await waitFor(() => harness.deviceRadio('android') !== null, 'device step');
	}
}

test('a 0.1.230 list: the section offers links and codes, and the rows say what each is', async (t) => {
	const harness = await openConnect(t, { overview: () => iPadOverview(), create: () => null });
	const text = harness.content.textContent;
	assert.ok(text.includes('Send a connect link or code'));
	assert.ok(text.includes('A link is for an Android phone'));
	assert.ok(text.includes('A code is for an iPhone or iPad'));
	assert.ok(text.includes('A publisher can also paste a link there.'));
	assert.ok(text.includes('Each works once and stops working after 24 hours.'));
	assert.ok(harness.pageButton('Connect someone'), 'one action makes either');
	assert.equal(harness.pageButton('Create a link'), undefined);
	assert.ok(text.includes('Recent links and codes'));
	assert.ok(text.includes('Connected devices'), 'the connected devices section is shown');

	const rows = harness.cards().map((card) => [...card.querySelectorAll('p.clm-help')][0]?.textContent);
	assert.deepEqual(rows, [
		'Administrator Android link (Secretary)',
		'Connect link',
		'Connection code',
		'Connect link',
		'Connect link',
		'Connect link',
	]);
	assert.ok(harness.cards()[3].textContent.includes('The device is connected.'));
});

test('administrators and people WordPress refuses are listed but cannot be chosen, each with the reason', async (t) => {
	const overview = iPadOverview();
	// Even one WordPress lists as available: this web app never makes an administrator's.
	overview.people[2] = { ...overview.people[2], available: true };
	delete overview.people[2].reason;
	overview.people.push({ id: 'participant-5', displayName: 'Pat Away', groupLabel: 'Group 3', kind: 'publisher', available: false, reason: 'Pat has left the congregation.' });
	const harness = await openConnect(t, { overview: () => overview, create: () => null });
	harness.pageButton('Connect someone').click();
	await waitFor(() => harness.personRadio('participant-1') !== null, 'person chooser');
	assert.equal(harness.dialogTitle(), 'Who is it for?');
	assert.equal(harness.dialogButton('Next').disabled, true, 'nobody is chosen yet');

	for (const id of ['participant-3', 'participant-4', 'participant-5']) assert.equal(harness.personRadio(id).disabled, true, id);
	assert.equal(harness.personRadio('participant-1').disabled, false);
	assert.ok(harness.personRow('participant-3').textContent.includes('Administrator · Secretary'));
	// No reason from WordPress: this web app's own, in its own typography.
	assert.ok(harness.personRow('participant-3').textContent.includes(WEB_REASON.replace("'", '\u2019')));
	assert.ok(harness.personRow('participant-4').textContent.includes('Administrator · Coordinator'));
	assert.ok(harness.personRow('participant-4').textContent.includes(WEB_REASON));
	assert.ok(harness.personRow('participant-5').textContent.includes('Pat has left the congregation.'));

	// A disabled one can't be chosen, so Next stays off.
	harness.personRadio('participant-3').click();
	assert.equal(harness.dialogButton('Next').disabled, true);
	harness.personRadio('participant-2').click();
	assert.equal(harness.dialogButton('Next').disabled, false);
	assert.equal(harness.posts().length, 0);
});

test('an iPhone or iPad gets a code: the request names the device, and the card shows the address, the code and the steps', async (t) => {
	const harness = await openConnect(t, {
		overview: () => iPadOverview(),
		create: () => json(connectFixture.createdWeb, 201),
	});
	await choosePerson(harness, 'participant-1');
	assert.equal(harness.dialogTitle(), 'Connect Jordan Ellis');
	assert.ok(harness.dialog().textContent.includes('Their device'));
	assert.deepEqual([...harness.dialog().querySelectorAll('input[name="clm-connect-device"]')].map((radio) => radio.closest('label').textContent), ['Android phone', 'iPhone or iPad']);
	assert.equal(harness.deviceRadio('android').checked, true, 'Android first');
	assert.ok(harness.dialogButton('Create link'));
	harness.deviceRadio('web').click();
	assert.ok(harness.dialog().textContent.includes('A code to enter in the web app on their iPhone or iPad.'));
	harness.dialogButton('Create code').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'code made');

	assert.deepEqual(harness.posts().map((call) => call.body), [connectFixture.webRequest]);
	assert.equal(harness.toast(), 'Code created.');
	const card = harness.content.querySelector('.clm-connect-code-card');
	assert.equal(card.querySelector('h3').textContent, 'Code for Jordan Ellis is ready');
	assert.equal(card.querySelector('input').value, 'https://example.test/clm/app/');
	assert.equal(card.querySelector('input').readOnly, true);
	const code = card.querySelector('.clm-connect-code');
	// Shown as typed, read a character at a time: a <p> may not carry an aria-label, so the
	// spelled-out code is screen-reader text and the shown code is hidden from screen readers.
	assert.equal(code.tagName, 'P');
	assert.equal(code.getAttribute('aria-label'), null);
	const [shownCode, spokenCode, ...extra] = code.children;
	assert.equal(extra.length, 0);
	assert.equal(shownCode.textContent, '7KQ4-M9X2-B6TD');
	assert.equal(shownCode.getAttribute('aria-hidden'), 'true');
	assert.equal(spokenCode.className, 'clm-sr-only');
	assert.equal(spokenCode.textContent, '7 K Q 4, M 9 X 2, B 6 T D');
	assert.equal(spokenCode.getAttribute('aria-hidden'), null);
	// The visible "Connection code" line right before it names the code once.
	assert.equal(code.previousElementSibling.textContent, 'Connection code');
	assert.deepEqual([...card.querySelectorAll('ol li')].map((step) => step.textContent), [
		'On their iPhone or iPad, open the address in Safari.',
		'Tap Share, then Add to Home Screen.',
		'Open Cong. Assistant from the Home Screen and enter the code. Or copy the message, press and hold in the code box and tap Paste.',
	]);
	assert.match(card.textContent, /Send it only to Jordan Ellis\. Whoever enters it first connects as them\. Works once, until /);
	assert.ok(card.textContent.includes('The web app needs iOS or iPadOS 16.4 or newer.'));

	harness.pageButton('Share').click();
	await waitFor(() => harness.shared.length === 1, 'shared');
	assert.equal(harness.shared[0].text, connectFixture.iphoneShareText);
	harness.pageButton('Copy address and code').click();
	await waitFor(() => harness.copied.length === 1, 'copied');
	assert.equal(harness.copied[0], connectFixture.iphoneShareText);
	await waitFor(() => harness.toast() === 'Copied the address and code.', 'copy said');

	harness.pageButton('Done').click();
	assert.equal(harness.content.querySelector('.clm-connect-code-card'), null);
});

test('an Android phone gets a link: {participantId, clientType: "android"} and the publisher link answer', async (t) => {
	const harness = await openConnect(t, {
		overview: () => iPadOverview(),
		create: () => json(combined.createdPublisherLink, 201),
	});
	await choosePerson(harness, 'participant-1');
	harness.dialogButton('Create link').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'link made');
	assert.deepEqual(harness.posts().map((call) => call.body), [combined.publisherLinkRequest]);
	assert.ok(harness.content.textContent.includes('Link for Jordan Ellis is ready'));
	const linkBox = harness.content.querySelector('.clm-connect-created-card input');
	assert.equal(linkBox.value, combined.createdPublisherLink.url);
	// Named for screen readers; nothing new is printed on the card, and no "URL".
	assert.equal(linkBox.getAttribute('aria-label'), 'Link for Jordan Ellis');
	assert.equal(linkBox.labels.length, 0);
	assert.equal(harness.content.querySelector('.clm-connect-created-card').textContent.includes('URL'), false);
	assert.equal(harness.toast(), 'Connect link created.');
	assert.equal(harness.revokes().length, 0);
});

test('without webCodes the list offers no codes, but a new plugin is still told the device', async (t) => {
	const harness = await openConnect(t, {
		overview: () => iPadOverview({ webCodes: false }),
		create: () => json(combined.createdPublisherLink, 201),
	});
	const text = harness.content.textContent;
	assert.ok(text.includes('Send a connect link'));
	assert.equal(text.includes('A code is for an iPhone or iPad'), false);
	harness.pageButton('Connect someone').click();
	await waitFor(() => harness.personRadio('participant-1') !== null, 'person chooser');
	assert.equal(harness.dialogTitle(), 'Who is the link for?');
	assert.equal(harness.dialogButton('Next'), undefined, 'no device step');
	harness.personRadio('participant-1').click();
	harness.dialogButton('Create link').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'link made');
	assert.deepEqual(harness.posts().map((call) => call.body), [{ participantId: 'participant-1', clientType: 'android' }]);
});

test('an older plugin (no webCodes) is sent exactly {participantId}, and nothing new is shown', async (t) => {
	const harness = await openConnect(t, {
		overview: () => structuredClone(connectFixture.overview),
		create: () => json(connectFixture.created, 201),
	});
	const text = harness.content.textContent;
	assert.ok(text.includes('Send a connect link'));
	assert.ok(harness.pageButton('Create a link'));
	assert.equal(harness.pageButton('Connect someone'), undefined);
	assert.equal(/Android link|Connect link/.test(text), false, 'rows as before');
	await choosePerson(harness, 'participant-1', false);
	assert.equal(harness.dialogTitle(), 'Who is the link for?');
	harness.dialogButton('Create link').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'link made');
	assert.deepEqual(harness.posts().map((call) => call.body), [{ participantId: 'participant-1' }]);
	assert.ok(harness.content.textContent.includes('Link for Jordan Ellis is ready'));
});

test('a page still holding an older core sends {participantId} to a 0.1.230 plugin and offers no codes', async (t) => {
	const harness = await openConnect(t, {
		coreSource: await coreWithout(COMBINED_CORE_EXPORTS),
		overview: () => iPadOverview(),
		create: () => json(connectFixture.created, 201),
	});
	assert.ok(harness.pageButton('Create a link'), 'the section as before');
	await choosePerson(harness, 'participant-1', false);
	harness.dialogButton('Create link').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'link made');
	assert.deepEqual(harness.posts().map((call) => call.body), [{ participantId: 'participant-1' }]);
	assert.ok(harness.content.textContent.includes('Link for Jordan Ellis is ready'));
});

for (const [label, device, answer, said] of [
	['a link answer without its kind', 'android', connectFixture.created, 'WordPress’s answer couldn’t be read, so the new link was revoked. Try again.'],
	['an administrator\'s link', 'android', combined.createdAdminLink, 'WordPress’s answer couldn’t be read, so the new link was revoked. Try again.'],
	['a code answer with an extra key', 'web', { ...connectFixture.createdWeb, roleLabel: 'Secretary' }, 'WordPress’s answer couldn’t be read, so the new code was revoked. Try again.'],
	['an administrator\'s code', 'web', combined.createdAdminWeb, 'WordPress’s answer couldn’t be read, so the new code was revoked. Try again.'],
	['a link to another site', 'android', { ...combined.createdPublisherLink, url: combined.createdPublisherLink.url.replace('example.test', 'elsewhere.test') }, 'The server returned a connect link for another website.'],
	['a link to another REST path', 'android', { ...combined.createdPublisherLink, url: combined.createdPublisherLink.url.replace('%2Fv1', '%2Fv2') }, 'The server returned a connect link for another website.'],
	['a link marked for an administrator', 'android', { ...combined.createdPublisherLink, url: `${combined.createdPublisherLink.url}&m=a` }, 'The server returned a connect link for another website.'],
	['a web app address on another site', 'web', { ...connectFixture.createdWeb, appUrl: 'https://elsewhere.test/clm/app/' }, 'The server returned a web app address for another website.'],
]) {
	test(`${label} is revoked and not shown`, async (t) => {
		const harness = await openConnect(t, { overview: () => iPadOverview(), create: () => json(answer, 201) });
		await choosePerson(harness, 'participant-1');
		if (device === 'web') harness.deviceRadio('web').click();
		harness.dialogButton(device === 'web' ? 'Create code' : 'Create link').click();
		await waitFor(() => harness.dialogError() === said && harness.idle(), 'refusal shown');
		assert.deepEqual(harness.revokes().map((call) => call.route), [`connect-links/${answer.id}/revoke`]);
		assert.equal(harness.content.querySelector('.clm-connect-created-card'), null, 'nothing to share');
		assert.equal(harness.content.textContent.includes('is ready'), false);
	});
}

test('an answer without a readable ID cannot be revoked, and says to revoke it from the list', async (t) => {
	const harness = await openConnect(t, { overview: () => iPadOverview(), create: () => json({ id: 7 }, 201) });
	await choosePerson(harness, 'participant-1');
	harness.dialogButton('Create link').click();
	await waitFor(() => harness.idle() && harness.dialogError() !== '', 'refusal shown');
	assert.equal(harness.dialogError(), 'WordPress’s answer couldn’t be read. If the new link is listed as waiting, revoke it, then try again.');
	assert.equal(harness.revokes().length, 0);
});

test('a site that can no longer serve the web app: the refusal is explained and codes are no longer offered', async (t) => {
	const harness = await openConnect(t, {
		overview: () => iPadOverview(),
		create: () => refusal(409, 'participant_web_configuration_required', 'The web app is not available on this site.'),
	});
	await choosePerson(harness, 'participant-1');
	harness.deviceRadio('web').click();
	harness.dialogButton('Create code').click();
	await waitFor(() => harness.idle() && harness.dialogError() !== '', 'refusal shown');
	assert.equal(harness.dialogError(), 'This site isn’t set up for the iPhone and iPad web app, so no code was made. In WordPress, the site needs HTTPS and a permalink setting other than Plain.');
	// Back on the people, with a link only.
	assert.equal(harness.dialogTitle(), 'Who is the link for?');
	assert.ok(harness.dialogButton('Create link'));
	assert.equal(harness.personRadio('participant-1').checked, true, 'the person stays chosen');
	assert.ok(harness.content.textContent.includes('Send a connect link'));
	assert.equal(harness.content.textContent.includes('A code is for an iPhone or iPad'), false);
});

test('a person who became another administrator meanwhile: the list is read again and shows why', async (t) => {
	let overview = iPadOverview();
	const harness = await openConnect(t, {
		overview: () => overview,
		create: () => {
			overview = iPadOverview();
			Object.assign(overview.people[0], { kind: 'administrator', roleLabel: 'Service Overseer', available: false, reason: WEB_REASON });
			return refusal(403, 'connect_administrator_forbidden', "Only the Coordinator can connect another administrator's app.");
		},
	});
	await choosePerson(harness, 'participant-1');
	harness.dialogButton('Create link').click();
	await waitFor(() => harness.idle() && harness.dialogError() !== '', 'refusal shown');
	assert.equal(harness.dialogError(), 'Nothing was made. Only the Coordinator can connect another administrator’s app.');
	assert.equal(harness.dialogTitle(), 'Who is it for?');
	assert.equal(harness.personRadio('participant-1').disabled, true);
	assert.ok(harness.personRow('participant-1').textContent.includes('Administrator · Service Overseer'));
	assert.equal(harness.calls.filter((call) => call.route === 'connect-links' && call.method === 'GET').length, 2);
});

test('a publisher whom WordPress refuses meanwhile: it says why, and he cannot be chosen any more', async (t) => {
	const { reasons, status, code } = combined.refusals.publisherOpensMore;
	let overview = iPadOverview();
	const harness = await openConnect(t, {
		overview: () => overview,
		create: () => {
			overview = iPadOverview();
			Object.assign(overview.people[0], combined.elderAsServiceOverseer);
			return refusal(status, code, reasons.elder);
		},
	});
	await choosePerson(harness, 'participant-1');
	harness.dialogButton('Create link').click();
	await waitFor(() => harness.idle() && harness.dialogError() !== '', 'refusal shown');
	assert.equal(harness.dialogError(), `Nothing was made. ${reasons.elder}`);
	assert.equal(harness.personRadio('participant-1').disabled, true);
	assert.ok(harness.personRow('participant-1').textContent.includes(reasons.elder));
});

test('the refusals a web device can get are said in plain words', async (t) => {
	const { connectCreateFailureMessage } = await loadAdminWebApp(t);
	const refused = (status, code, serverMessage = 'WordPress words.') => Object.assign(new Error(serverMessage), { status, code: `clm_${code}`, serverMessage });
	assert.equal(
		connectCreateFailureMessage(refused(403, 'forbidden', WEB_REASON)),
		`Nothing was made. ${WEB_REASON}`
	);
	assert.equal(
		connectCreateFailureMessage(refused(403, 'forbidden', '')),
		'Nothing was made. Only the Coordinator or the Secretary can make connect links and codes, for publishers their account looks after.'
	);
	assert.equal(
		connectCreateFailureMessage(refused(403, 'connect_administrator_forbidden')),
		'Nothing was made. Only the Coordinator can connect another administrator’s app.'
	);
	assert.match(connectCreateFailureMessage(refused(409, 'participant_web_configuration_required')), /^This site isn’t set up for the iPhone and iPad web app, so no code was made\./);
	assert.match(connectCreateFailureMessage(refused(409, 'mobile_connection_configuration_required')), /^This site isn’t set up for connect links, so no link was made\./);
	assert.equal(
		connectCreateFailureMessage(refused(combined.refusals.olderAppForAdministrator.status, combined.refusals.olderAppForAdministrator.code)),
		'WordPress was updated since this page opened, so nothing was made. Close the web app completely and open it again, then try again.'
	);
	assert.equal(connectCreateFailureMessage(refused(426, 'mobile_client_update_required')), 'This web app is out of date. Close it completely and reopen it, then try again.');
	assert.match(connectCreateFailureMessage(refused(429, 'rate_limited')), /^Nothing new was made\. If you have 50 links and codes waiting/);
	assert.match(connectCreateFailureMessage(refused(404, 'not_found')), /^That publisher is no longer listed as active/);
	// Others keep WordPress's own words.
	assert.equal(connectCreateFailureMessage(refused(400, 'invalid_request')), null);
	assert.equal(connectCreateFailureMessage(new Error('offline')), null);
});

test('a 429 in the dialog says what to do, and keeps the device chosen', async (t) => {
	const harness = await openConnect(t, {
		overview: () => iPadOverview(),
		create: () => refusal(429, 'rate_limited', 'Too many.'),
	});
	await choosePerson(harness, 'participant-1');
	harness.deviceRadio('web').click();
	harness.dialogButton('Create code').click();
	await waitFor(() => harness.idle() && harness.dialogError() !== '', 'refusal shown');
	assert.match(harness.dialogError(), /^Nothing new was made\./);
	assert.equal(harness.dialogTitle(), 'Connect Jordan Ellis');
	assert.equal(harness.deviceRadio('web').checked, true);
	assert.equal(harness.dialogButton('Create code').disabled, false, 'ready to try again');
});

test('revoking a waiting code says code, and an administrator\'s link says so', async (t) => {
	const harness = await openConnect(t, { overview: () => iPadOverview(), create: () => null });
	const revokeOf = (name) => harness.cards().find((card) => card.querySelector('h3').textContent === name && card.textContent.includes('Not used yet'))
		.querySelector('button');

	revokeOf('Alex Mokoena').click();
	await waitFor(() => harness.dialogButton('Continue') !== undefined, 'warning');
	assert.equal(harness.dialogTitle(), 'Revoke the code for Alex Mokoena?');
	assert.ok(harness.dialog().textContent.includes('To connect, they will need a new code.'));
	harness.dialogButton('Continue').click();
	await waitFor(() => harness.dialogButton('Revoke code') !== undefined, 'typed-name step');
	assert.ok(harness.dialog().textContent.includes('To revoke the code, type'));
	assert.ok(harness.dialog().textContent.includes('Revoke code stays off until the name matches.'));
	const input = harness.dialog().querySelector('input[type="text"]');
	input.value = 'Alex Mokoena';
	input.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
	harness.dialogButton('Revoke code').click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'revoked');
	assert.equal(harness.toast(), 'Code revoked.');
	assert.deepEqual(harness.revokes().map((call) => call.route), ['connect-links/code-waiting/revoke']);

	revokeOf('Sam Secretary').click();
	await waitFor(() => harness.dialogButton('Continue') !== undefined, 'warning');
	assert.equal(harness.dialogTitle(), 'Revoke the administrator link for Sam Secretary?');
	harness.dialogButton('Continue').click();
	await waitFor(() => harness.dialogButton('Revoke administrator link') !== undefined, 'typed-name step');
});
