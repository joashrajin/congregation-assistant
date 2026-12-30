// Node-native tests for the privacy notice (contracts/fixtures/mobile-privacy-notice-v1.json):
// how ./core reads GET me's privacyNotice, and the step the administrator shell shows before
// its sections. The participant shell's step is tested in participant-web-app.node-test.mjs.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import {
	PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE,
	parsePrivacyNotice,
	pendingPrivacyNotice,
} from '../assets/participant-web-core-v1.mjs';
import { countRequests } from './support/open-requests.mjs';

const fixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-privacy-notice-v1.json', import.meta.url),
	'utf8'
));
const origin = 'https://example.test';
const deviceId = 'admin-notice-device';
const SCOPES = ['schedule:read', 'assignments:self', 'participants:read'];

test('the acknowledgement route is the contract\'s', () => {
	assert.equal(`/clm-mobile/v1/${PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE}`, fixture.routes.acknowledge.path);
});

test('parsePrivacyNotice reads the contract\'s notice and keeps its line breaks', () => {
	const notice = parsePrivacyNotice(fixture.mePending.privacyNotice);
	assert.deepEqual({ ...notice }, fixture.mePending.privacyNotice);
	assert.ok(Object.isFrozen(notice));
	assert.equal(notice.buttonLabel, fixture.defaultButtonLabel);
	// Windows line ends become plain ones; the limits themselves are allowed.
	assert.equal(parsePrivacyNotice({ revision: 1, text: 'One\r\nTwo', buttonLabel: 'OK' }).text, 'One\nTwo');
	const longest = {
		revision: fixture.limits.revisionMax,
		text: 'a'.repeat(fixture.limits.textMaxLength),
		buttonLabel: 'b'.repeat(fixture.limits.buttonLabelMaxLength),
	};
	assert.deepEqual({ ...parsePrivacyNotice(longest) }, longest);
});

test('a missing, null or malformed privacyNotice is no notice', () => {
	const good = fixture.mePending.privacyNotice;
	const bad = [
		undefined,
		null,
		'Read this',
		[],
		[good],
		{},
		{ ...good, revision: '3' },
		{ ...good, revision: 0 },
		{ ...good, revision: 1.5 },
		{ ...good, revision: fixture.limits.revisionMax + 1 },
		{ ...good, text: null },
		{ ...good, text: '' },
		{ ...good, text: ' \n ' },
		{ ...good, text: 'a'.repeat(fixture.limits.textMaxLength + 1) },
		{ ...good, buttonLabel: undefined },
		{ ...good, buttonLabel: '' },
		{ ...good, buttonLabel: 'Two\nlines' },
		{ ...good, buttonLabel: 'b'.repeat(fixture.limits.buttonLabelMaxLength + 1) },
	];
	for (const raw of bad) {
		assert.equal(parsePrivacyNotice(raw), null, JSON.stringify(raw) ?? 'undefined');
	}
});

test('pendingPrivacyNotice needs a person on the device', () => {
	assert.deepEqual({ ...pendingPrivacyNotice(fixture.mePending) }, fixture.mePending.privacyNotice);
	assert.equal(pendingPrivacyNotice(fixture.meAcknowledged), null);
	assert.equal(pendingPrivacyNotice({ ...fixture.mePending, participant: null }), null);
	assert.equal(pendingPrivacyNotice({ ...fixture.mePending, participant: { participantId: null, displayName: null } }), null);
	assert.equal(pendingPrivacyNotice(null), null);
	assert.equal(pendingPrivacyNotice('me'), null);
});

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
 * Start mounting the administrator shell. GET me answers come from `meAnswers` in turn (the
 * last repeats): each gives `participant` (null for an account with no person) and
 * `privacyNotice` (left out when undefined). `acknowledge` answers the POST. `mounted`
 * settles when mountAdminShell does, which is only once the notice step has been passed.
 * `core` rewrites ./core's source (a page that still holds an older one).
 */
async function startAdminShell(t, { meAnswers, acknowledge = () => json(fixture.acknowledged), disconnect = async () => true, core = (source) => source }) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-web-privacy-notice-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		writeFile(join(directory, 'core'), core(await readFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8')), 'utf8'),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<header class="clm-app-header"><h1>My assignments</h1></header>
		<p id="clm-app-message" tabindex="-1"></p>
		<section id="clm-admin-panel" hidden>
			<header class="clm-topbar">
				<button id="clm-admin-back" class="clm-topbar-back" type="button" hidden>More</button>
				<div class="clm-topbar-heading">
					<h1 id="clm-admin-title" class="clm-topbar-title">Congregation Assistant</h1>
					<p id="clm-admin-status" class="clm-topbar-sub"></p>
				</div>
				<button id="clm-admin-refresh" class="clm-topbar-refresh" type="button">Refresh section</button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden>
				<button id="clm-admin-disconnect" type="button">Disconnect this device</button>
			</section>
			<nav id="clm-admin-nav" class="clm-app-nav clm-bottom-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	const doc = dom.window.document;
	const requests = [];
	const messages = [];
	const open = countRequests(t);
	let meReads = 0;
	const globals = {
		document: doc,
		window: dom.window,
		HTMLElement: dom.window.HTMLElement,
		HTMLButtonElement: dom.window.HTMLButtonElement,
		CustomEvent: dom.window.CustomEvent,
		navigator: {},
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			const method = options.method ?? 'GET';
			const headers = new Headers(options.headers ?? {});
			requests.push({ route, method, body: typeof options.body === 'string' ? options.body : null, signed: headers.has('X-CLM-Signature') });
			if (route === 'me') {
				const answer = meAnswers[Math.min(meReads, meAnswers.length - 1)];
				meReads += 1;
				return json({
					deviceId,
					mode: 'admin',
					scopes: answer.scopes ?? SCOPES,
					participant: answer.participant === undefined ? { participantId: 'p-1', displayName: 'Jordan Overseer' } : answer.participant,
					wpRole: 'clm_secretary',
					wpRoleLabel: null,
					isAdministrator: false,
					...(answer.privacyNotice === undefined ? {} : { privacyNotice: answer.privacyNotice }),
				});
			}
			if (route === PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE && method === 'POST') return acknowledge({ body: options.body });
			if (route === 'territory-servant') return json({ isTerritoryServant: false });
			if (route === 'assignments') {
				return json({
					from: '2030-01-01',
					to: '2030-04-30',
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-10T08:00:00+02:00',
						timezone: 'Africa/Johannesburg',
						from: '2030-01-01',
						to: '2030-04-30',
						today: '2030-01-10',
						weekStart: '2030-01-07',
						weekEnd: '2030-01-13',
						revision: 'a'.repeat(64),
						items: [],
					},
				});
			}
			if (route === 'participants') return json({ groups: [], participants: [] });
			if (route === 'messages') return json({ messages: [], canSend: false, version: 'v1' });
			throw new Error(`Unexpected request: ${route}`);
		},
	};
	const previous = new Map();
	for (const [key, value] of Object.entries(globals)) {
		previous.set(key, Object.getOwnPropertyDescriptor(globalThis, key));
		Object.defineProperty(globalThis, key, { value, configurable: true, writable: true });
	}
	t.after(async () => {
		// The shell goes on reading in the background: what it draws last still needs this document.
		await open.ended();
		for (const [key, descriptor] of previous.entries()) {
			if (descriptor) Object.defineProperty(globalThis, key, descriptor);
			else delete globalThis[key];
		}
		dom.window.close();
	});

	const admin = await import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const session = {
		deviceId,
		mode: 'admin',
		scopes: SCOPES,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const root = doc.querySelector('.clm-participant-shell');
	const disconnects = [];
	let settled = false;
	const mounted = admin.mountAdminShell({
		root,
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.239',
		helpers: { showMessage: (text, kind) => messages.push({ text, kind }) },
		setBusy: (busy) => root.setAttribute('aria-busy', busy ? 'true' : 'false'),
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => {
			disconnects.push(1);
			return disconnect();
		},
	}).finally(() => { settled = true; });
	// A test that ends with the step still up leaves it waiting: nothing to report.
	mounted.catch(() => {});
	const step = () => doc.querySelector('[data-clm-privacy-notice]');
	const visibleH1s = () => [...doc.querySelectorAll('h1')].filter((heading) => !heading.closest('[hidden]'));
	return {
		doc,
		root,
		appHeader: doc.querySelector('.clm-app-header'),
		panel: doc.querySelector('#clm-admin-panel'),
		title: doc.querySelector('#clm-admin-title'),
		visibleH1s,
		refresh: () => doc.querySelector('#clm-admin-refresh').click(),
		nav: doc.querySelector('#clm-admin-nav'),
		mounted,
		isSettled: () => settled,
		requests,
		ended: open.ended,
		messages,
		disconnects,
		step,
		readButton: () => step()?.querySelector('.clm-button--primary') ?? null,
		disconnectInStep: () => [...(step()?.querySelectorAll('button') ?? [])].find((button) => button.textContent === 'Disconnect this device') ?? null,
		problem: () => step()?.querySelector('.clm-app-notice') ?? null,
		acknowledgements: () => requests.filter((request) => request.route === PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE),
		window: dom.window,
	};
}

const pending = { privacyNotice: fixture.mePending.privacyNotice };

test('a privacy notice not yet read comes before the administrator sections', async (t) => {
	const shell = await startAdminShell(t, { meAnswers: [pending, {}] });
	await waitFor(() => shell.step() !== null, 'the privacy notice');

	const step = shell.step();
	const heading = step.querySelector('h2');
	assert.equal(heading.textContent, 'Privacy notice');
	assert.equal(step.getAttribute('aria-labelledby'), heading.id);
	assert.equal(shell.doc.activeElement, heading);
	const text = step.querySelector('.clm-message-body');
	assert.equal(text.textContent, fixture.mePending.privacyNotice.text);
	assert.equal(text.children.length, 0, 'the notice is plain text');
	assert.equal(shell.readButton().textContent, fixture.defaultButtonLabel);
	assert.ok(shell.disconnectInStep());
	// Nothing else is in reach: the sections are hidden, and there is no Close.
	assert.equal(shell.panel.hidden, true);
	assert.equal(shell.nav.children.length, 0);
	assert.deepEqual([...step.querySelectorAll('button')].map((button) => button.textContent), [fixture.defaultButtonLabel, 'Disconnect this device']);
	assert.equal(shell.root.getAttribute('aria-busy'), 'false');

	// Escape, a tap beside it, an inbox alert and #inbox leave it where it is.
	shell.doc.dispatchEvent(new shell.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
	shell.root.dispatchEvent(new shell.window.MouseEvent('click', { bubbles: true }));
	shell.window.location.hash = '#inbox';
	shell.window.dispatchEvent(new shell.window.Event('hashchange'));
	await shell.ended();
	assert.ok(shell.step());
	assert.equal(shell.panel.hidden, true);
	assert.equal(shell.appHeader.hidden, false);
	assert.deepEqual(shell.visibleH1s().map((heading) => heading.textContent), ['My assignments']);
	assert.equal(shell.isSettled(), false);
	assert.deepEqual(shell.requests.map((request) => request.route).sort(), ['assignments', 'me', 'territory-servant']);
	assert.equal(shell.doc.querySelector('#clm-admin-content').children.length, 0);

	shell.readButton().click();
	assert.equal(shell.readButton().disabled, true, 'the button waits while it is sent');
	await shell.mounted;
	assert.deepEqual(shell.acknowledgements().map((request) => [request.method, JSON.parse(request.body), request.signed]), [
		['POST', fixture.acknowledgeRequest, true],
	]);
	assert.equal(shell.step(), null);
	assert.equal(shell.panel.hidden, false);
	assert.ok(shell.nav.children.length > 0);
	assert.equal(shell.root.classList.contains('clm-app-shell--connected'), true);
	assert.equal(shell.appHeader.hidden, true);
	assert.deepEqual(shell.visibleH1s(), [shell.title]);
	// The button that had the focus is gone: the sections' title has it now.
	assert.equal(shell.doc.activeElement, shell.title);
	assert.equal(shell.title.tagName, 'H1');
});

test('Refresh shows a notice that was switched on while the administrator page stayed open', async (t) => {
	// No notice at the start; the secretary then switches it on (or sends it out again).
	const shell = await startAdminShell(t, { meAnswers: [{}, pending, {}] });
	await shell.mounted;
	assert.equal(shell.step(), null);
	assert.equal(shell.panel.hidden, false);
	assert.equal(shell.requests.filter((request) => request.route === 'me').length, 1);

	shell.refresh();
	await waitFor(() => shell.step() !== null, 'the privacy notice after Refresh');
	assert.equal(shell.panel.hidden, true);
	assert.equal(shell.root.classList.contains('clm-app-shell--connected'), false);
	assert.equal(shell.appHeader.hidden, false);
	assert.deepEqual(shell.visibleH1s().map((heading) => heading.textContent), ['My assignments']);
	assert.equal(shell.step().querySelector('.clm-message-body').textContent, fixture.mePending.privacyNotice.text);

	shell.readButton().click();
	await waitFor(() => shell.step() === null, 'the sections after the notice');
	assert.deepEqual(shell.acknowledgements().map((request) => JSON.parse(request.body)), [fixture.acknowledgeRequest]);
	assert.equal(shell.panel.hidden, false);
	assert.equal(shell.root.classList.contains('clm-app-shell--connected'), true);
	assert.equal(shell.appHeader.hidden, true);
	assert.deepEqual(shell.visibleH1s(), [shell.title]);
	assert.equal(shell.doc.activeElement, shell.title);

	// A Refresh with nothing to read just refreshes.
	shell.refresh();
	await waitFor(() => shell.requests.filter((request) => request.route === 'me').length === 3, 'the next GET me');
	await shell.ended();
	assert.equal(shell.step(), null);
	assert.equal(shell.panel.hidden, false);
});

test('a GET me this device may not use, read after a 409, gives its own reason and not "check your connection"', async (t) => {
	const shell = await startAdminShell(t, {
		// The notice changed and, meanwhile, WordPress answers with scopes this connection never had.
		meAnswers: [pending, { privacyNotice: { revision: 4, text: 'A newer notice.', buttonLabel: 'Read' }, scopes: [...SCOPES, 'participants:write'] }],
		acknowledge: () => json(fixture.changedRefusal.body, fixture.changedRefusal.status),
	});
	await waitFor(() => shell.step() !== null, 'the privacy notice');
	shell.readButton().click();
	await waitFor(() => shell.problem().hidden === false, 'the reason');
	assert.match(shell.problem().textContent, /^The administrator profile expanded the device scopes\. Disconnect this device and connect it again if this stays\.$/);
	assert.doesNotMatch(shell.problem().textContent, /Check your connection/);
	assert.equal(shell.readButton().disabled, false);
	assert.ok(shell.disconnectInStep());
	assert.equal(shell.panel.hidden, true);
});

test('the administrator shell reads GET me again when the notice changed meanwhile (409)', async (t) => {
	const newer = { revision: 4, text: 'A newer notice.', buttonLabel: 'I have read this' };
	const shell = await startAdminShell(t, {
		meAnswers: [pending, { privacyNotice: newer }, {}],
		acknowledge: ({ body }) => (JSON.parse(body).revision === 4
			? json({ acknowledged: true, revision: 4 })
			: json(fixture.changedRefusal.body, fixture.changedRefusal.status)),
	});
	await waitFor(() => shell.step() !== null, 'the privacy notice');
	shell.readButton().click();
	await waitFor(() => shell.step().querySelector('.clm-message-body').textContent === 'A newer notice.', 'the newer notice');
	assert.equal(shell.readButton().textContent, 'I have read this');
	assert.equal(shell.readButton().disabled, false);
	assert.equal(shell.problem().textContent, 'The privacy notice has changed. Please read the new one.');
	assert.equal(shell.panel.hidden, true);
	assert.equal(shell.isSettled(), false);

	shell.readButton().click();
	await shell.mounted;
	assert.deepEqual(shell.acknowledgements().map((request) => JSON.parse(request.body)), [{ revision: 3 }, { revision: 4 }]);
	assert.equal(shell.step(), null);
	assert.equal(shell.panel.hidden, false);
});

test('a notice switched off meanwhile (409, then no key) lets the administrator sections load', async (t) => {
	const shell = await startAdminShell(t, {
		meAnswers: [pending, {}],
		acknowledge: () => json(fixture.changedRefusal.body, fixture.changedRefusal.status),
	});
	await waitFor(() => shell.step() !== null, 'the privacy notice');
	shell.readButton().click();
	await shell.mounted;
	assert.equal(shell.step(), null);
	assert.equal(shell.panel.hidden, false);
	assert.equal(shell.acknowledgements().length, 1);
});

test('a notice that cannot be sent stays up in the administrator shell, and the button sends again', async (t) => {
	let attempts = 0;
	const shell = await startAdminShell(t, {
		meAnswers: [pending, {}],
		acknowledge: () => {
			attempts += 1;
			if (attempts === 1) throw new TypeError('Load failed');
			if (attempts === 2) return json({ code: 'clm_internal_error', message: 'The server is busy.' }, 500);
			return json(fixture.acknowledged);
		},
	});
	await waitFor(() => shell.step() !== null, 'the privacy notice');
	shell.readButton().click();
	await waitFor(() => shell.problem().hidden === false, 'the reason');
	assert.equal(shell.problem().textContent, 'This could not be sent. Check your connection, then try again.');
	assert.equal(shell.problem().getAttribute('role'), 'alert');
	assert.equal(shell.readButton().disabled, false);
	assert.equal(shell.panel.hidden, true);

	shell.readButton().click();
	await waitFor(() => shell.problem().textContent === 'The server is busy.', 'the server\'s reason');
	assert.equal(shell.isSettled(), false);

	shell.readButton().click();
	await shell.mounted;
	assert.equal(attempts, 3);
	assert.equal(shell.step(), null);
});

test('no notice for an administrator account with no person, a missing key or a malformed one', async (t) => {
	const good = fixture.mePending.privacyNotice;
	const cases = {
		'no person and no key': { participant: null },
		'no person, though a notice came': { participant: null, privacyNotice: good },
		'a person and no key': {},
		'null': { privacyNotice: null },
		'no button label': { privacyNotice: { revision: good.revision, text: good.text } },
		'a revision that is not a number': { privacyNotice: { ...good, revision: 'three' } },
	};
	for (const [name, answer] of Object.entries(cases)) {
		await t.test(name, async (t2) => {
			const shell = await startAdminShell(t2, { meAnswers: [answer] });
			await shell.mounted;
			assert.equal(shell.step(), null);
			assert.equal(shell.panel.hidden, false);
			assert.deepEqual(shell.acknowledgements(), []);
		});
	}
});

test('Disconnect in the notice uses the page\'s own disconnect and takes the shell down', async (t) => {
	await t.test('cancelled: the notice stays', async (t2) => {
		const shell = await startAdminShell(t2, { meAnswers: [pending], disconnect: async () => false });
		await waitFor(() => shell.step() !== null, 'the privacy notice');
		shell.disconnectInStep().click();
		await waitFor(() => shell.disconnects.length === 1 && shell.disconnectInStep().disabled === false, 'the answer');
		assert.ok(shell.step());
		assert.equal(shell.isSettled(), false);
		assert.equal(shell.panel.hidden, true);
	});

	await t.test('disconnected: nothing is left, and nothing more is said', async (t2) => {
		const shell = await startAdminShell(t2, { meAnswers: [pending], disconnect: async () => true });
		await waitFor(() => shell.step() !== null, 'the privacy notice');
		const saidBefore = shell.messages.length;
		shell.disconnectInStep().click();
		await shell.mounted;
		assert.equal(shell.disconnects.length, 1);
		assert.equal(shell.step(), null);
		assert.equal(shell.panel.hidden, true);
		assert.equal(shell.nav.children.length, 0);
		assert.equal(shell.root.classList.contains('clm-app-shell--connected'), false);
		assert.equal(shell.appHeader.hidden, false);
		assert.deepEqual(shell.visibleH1s().map((heading) => heading.textContent), ['My assignments']);
		assert.deepEqual(shell.messages.slice(saidBefore), []);
		assert.deepEqual(shell.acknowledgements(), []);
		assert.ok(shell.requests.some((request) => request.route === 'me'));
		assert.deepEqual(
			shell.requests.filter((request) => !['me', 'territory-servant', 'assignments'].includes(request.route)),
			[]
		);
		assert.equal(shell.doc.querySelector('#clm-admin-content').children.length, 0);
	});
});

test('a page that still holds a ./core from before the notice starts without it', async (t) => {
	const olderCore = (source) => {
		const stripped = source.replace(/^export ((?:function|const) (?:parsePrivacyNotice|pendingPrivacyNotice|openPrivacyNoticeStep|PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE)\b)/gm, '$1');
		assert.notEqual(stripped, source);
		return stripped;
	};
	const shell = await startAdminShell(t, { meAnswers: [pending], core: olderCore });
	await shell.mounted;
	assert.equal(shell.step(), null);
	assert.equal(shell.panel.hidden, false);
	assert.deepEqual(shell.acknowledgements(), []);
});
