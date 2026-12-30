// Node-native JSDOM tests for what merging the review lanes of #450 must keep: the shell's
// dialogs (lane w3) and the PDF exports that open in them (lane w2). Closing an export dialog,
// however it is closed, stops a PDF still being prepared: it is neither shared nor said to have failed.
// The harness is the one in admin-web-review-w2.node-test.mjs.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const fixture = (name) => JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
const fsmFixture = fixture('mobile-field-service-meetings-v1.json');
const visitsFixture = fixture('mobile-group-visits-v1.json');

const origin = 'https://example.test';
const deviceId = 'admin-review-merge-device';
const PDF_BYTES = new TextEncoder().encode('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n');

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function refusal(status, code, message) {
	return json({ code: `clm_${code}`, message, data: { status } }, status);
}

function pdf(filename) {
	return new Response(PDF_BYTES, {
		headers: { 'Content-Type': 'application/pdf', 'Content-Disposition': `attachment; filename="${filename}"` },
	});
}

function deferred() {
	let resolve;
	const promise = new Promise((done) => { resolve = done; });
	return { promise, resolve };
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

/** Lets a late answer run through everything it would do. */
async function settle() {
	await new Promise((resolve) => setTimeout(resolve, 50));
}

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-review-merge-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

/**
 * The administrator shell with [wpRole], answering /me, the territory servant and the schedule
 * itself; [handler] answers everything else ({ route, method, query, body }).
 */
async function mountShell(t, { scopes = ['schedule:read'], wpRole, wpRoleLabel, handler, share = null }) {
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
	const shared = [];
	const calls = [];
	const navMock = {
		share: async (payload) => {
			if (share) await share(payload);
			shared.push(payload);
		},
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
			const method = options.method || 'GET';
			const query = Object.fromEntries(parsed.searchParams.entries());
			calls.push({ route, method, query, body });
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes, wpRole, wpRoleLabel, isAdministrator: false, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			return (await handler({ route, method, query, body })) ?? json({}, 404);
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
	// The same, with how each was posted.
	const notices = [];
	const shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.229',
		helpers: {
			showMessage: (text, kind, focus) => {
				messages.push(text);
				notices.push({ text, kind, focus: Boolean(focus) });
			},
		},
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
			for (const [name, descriptor] of previous) {
				if (descriptor === null) delete globalThis[name];
				else Object.defineProperty(globalThis, name, descriptor);
			}
			dom.window.close();
		}
	});
	const doc = dom.window.document;
	const dialog = () => doc.querySelector('.clm-admin-dialog');
	const within = (root, text) => (root ? [...root.querySelectorAll('button')].find((b) => b.textContent === text && !b.hidden) : undefined);
	return {
		dom,
		shell,
		calls,
		shared,
		messages,
		notices,
		content: doc.querySelector('#clm-admin-content'),
		title: () => doc.querySelector('#clm-admin-title')?.textContent ?? '',
		dialog,
		toast: () => doc.querySelector('[data-clm-admin-toast]'),
		/** A button on the page itself, behind any dialog. */
		pageButton: (text) => within(doc.querySelector('#clm-admin-content'), text),
		dialogButton: (text) => within(dialog(), text),
		/** The open dialog's control under [label]. */
		field: (label) => {
			const wrap = [...(dialog()?.querySelectorAll('label.clm-app-field') ?? [])]
				.find((node) => node.querySelector('span')?.textContent === label);
			return wrap?.querySelector('input, select, textarea') ?? null;
		},
		dialogError: () => {
			const problem = dialog()?.querySelector('.clm-app-notice--error[role="alert"]');
			return problem && !problem.hidden ? problem.textContent : '';
		},
		set: (control, value, kind = control.tagName === 'SELECT' ? 'change' : 'input') => {
			control.value = value;
			control.dispatchEvent(new dom.window.Event(kind, { bubbles: true }));
		},
		idle: () => [...doc.querySelectorAll('#clm-admin-nav button')].every((button) => !button.disabled),
	};
}

const fsmScopes = ['schedule:read', 'field-service:read', 'field-service:write'];

async function openFsm(t, handler, options = {}) {
	const harness = await mountShell(t, { scopes: fsmScopes, wpRole: 'clm_group_overseer', wpRoleLabel: 'Group Overseer', handler, ...options });
	await harness.shell.showTab('field-service-meetings');
	await waitFor(() => harness.content.textContent.includes('Repeating meetings') && harness.idle(), 'field service meetings drawn');
	return harness;
}

const inboxFixture = fixture('mobile-inbox-v1.json').inbox;

/** The Overview and the Inbox, for a device that may read its own assignments. */
function inboxAnswer(route) {
	if (route === 'inbox') return json(inboxFixture);
	if (route === 'messages') return json({ messages: [], canSend: false, version: 'v1' });
	if (route === 'assignments') {
		const range = { from: '2030-01-01', to: '2030-04-30' };
		return json({
			...range,
			overview: {
				contractVersion: 1,
				generatedAt: '2030-01-10T08:00:00+02:00',
				timezone: 'Africa/Johannesburg',
				...range,
				today: '2030-01-10',
				weekStart: '2030-01-07',
				weekEnd: '2030-01-13',
				revision: 'a'.repeat(64),
				items: [],
			},
		});
	}
	return null;
}

/** Opens the Inbox as a tapped alert does (the service worker's message, or an #inbox link). */
async function alertOpensInbox(harness) {
	harness.dom.window.location.hash = '#inbox';
	await waitFor(() => harness.title() === 'Inbox' && harness.content.querySelector('[data-clm-inbox-id]') !== null, 'the Inbox');
}

/* ------------------------------------------------------------------ */
/* Closing a PDF export dialog stops its PDF.                          */
/* ------------------------------------------------------------------ */

const fsmPdfScopes = ['schedule:read', 'assignments:self', 'field-service:read', 'field-service:write'];

/** The ways a dialog goes while its PDF is prepared: Close, Escape, a tap beside it, an alert. */
const closings = {
	Close: async (harness) => harness.dialogButton('Close').click(),
	Escape: async (harness) => {
		harness.dom.window.document.dispatchEvent(new harness.dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
	},
	'a tap beside it': async (harness) => harness.dom.window.document.querySelector('.clm-ops-dialog-overlay').click(),
	'an Inbox alert': (harness) => alertOpensInbox(harness),
};

for (const [how, close] of Object.entries(closings)) {
	test(`a meetings PDF still being prepared when ${how} closes its dialog is neither shared nor said to have failed`, async (t) => {
		let late = deferred();
		let fails = false;
		const harness = await openFsm(t, ({ route, method }) => {
			if (route === 'field-service-meetings' && method === 'GET') return json(structuredClone(fsmFixture.bundle));
			if (route === 'field-service-meetings/schedule-pdf') {
				return late.promise.then(() => (fails
					? refusal(503, 'internal_error', 'The schedule PDF could not be made.')
					: pdf('clm-field-service-meetings-2027-01.pdf')));
			}
			return inboxAnswer(route);
		}, { scopes: fsmPdfScopes });
		const prepareThenClose = async () => {
			if (how === 'an Inbox alert' && harness.title() === 'Inbox') {
				harness.dom.window.location.hash = '';
				await harness.shell.showTab('field-service-meetings');
				await waitFor(() => harness.content.textContent.includes('Repeating meetings') && harness.idle(), 'meetings again');
			}
			const asked = harness.calls.filter((c) => c.route === 'field-service-meetings/schedule-pdf').length;
			harness.pageButton('Export PDF').click();
			await waitFor(() => harness.dialogButton('Share PDF') !== undefined, 'export dialog');
			harness.dialogButton('Share PDF').click();
			await waitFor(() => harness.calls.filter((c) => c.route === 'field-service-meetings/schedule-pdf').length === asked + 1, 'PDF asked for');
			await close(harness);
			assert.equal(harness.dialog(), null, 'the dialog went');
		};

		await prepareThenClose();
		let posted = harness.notices.length;
		late.resolve();
		await settle();
		assert.deepEqual(harness.shared, [], 'nothing shared');
		assert.deepEqual(harness.notices.slice(posted), [], 'nothing said');

		// One that fails after the dialog went says nothing on the page now shown.
		late = deferred();
		fails = true;
		await prepareThenClose();
		posted = harness.notices.length;
		late.resolve();
		await settle();
		assert.deepEqual(harness.notices.slice(posted), [], 'no failure said');
		assert.deepEqual(harness.shared, []);
	});
}

test('a group visits PDF still being prepared when its dialog is closed is not shared', async (t) => {
	const late = deferred();
	const harness = await mountShell(t, {
		wpRole: 'clm_service_overseer',
		wpRoleLabel: 'Service Overseer',
		handler: ({ route, method }) => {
			if (route === 'group-visits' && method === 'GET') return json(visitsFixture.bundle);
			if (route === 'group-visits/schedule-pdf') return late.promise.then(() => pdf('clm-group-visits-2026-11.pdf'));
			return null;
		},
	});
	await harness.shell.showTab('shepherding');
	await waitFor(() => harness.content.textContent.includes('Group 4') && harness.idle(), 'group visits drawn');
	harness.pageButton('Export PDF').click();
	await waitFor(() => harness.dialogButton('Share PDF') !== undefined, 'export dialog');
	harness.dialogButton('Share PDF').click();
	await waitFor(() => harness.calls.some((c) => c.route === 'group-visits/schedule-pdf'), 'PDF asked for');
	const posted = harness.notices.length;
	harness.dialogButton('Close').click();
	late.resolve();
	await settle();
	assert.deepEqual(harness.shared, [], 'nothing shared');
	assert.deepEqual(harness.notices.slice(posted), [], 'nothing said');
});
