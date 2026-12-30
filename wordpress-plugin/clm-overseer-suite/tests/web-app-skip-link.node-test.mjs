// Node-native JSDOM tests for WCAG 2.2 SC 2.4.1 / SC 2.4.6 skip link targeting and focus across web-app modes.
import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const origin = 'https://example.test';
const deviceId = 'admin-skip-link-device-1';
const templateSource = readFileSync(
	new URL('../templates/participant-web-app.php', import.meta.url),
	'utf8'
);
const privacyNoticeFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-privacy-notice-v1.json', import.meta.url),
	'utf8'
));

function renderTemplateHtml() {
	const doctypeIndex = templateSource.indexOf('<!doctype html>');
	assert.notEqual(doctypeIndex, -1, 'template should contain <!doctype html>');
	return templateSource
		.slice(doctypeIndex)
		.replace(/<\?php\s+esc_html_e\(\s*'([^']+)',\s*'clm-overseer-suite'\s*\);\s*\?>/g, '$1')
		.replace(/<\?php\s+esc_attr_e\(\s*'([^']+)',\s*'clm-overseer-suite'\s*\);\s*\?>/g, '$1')
		.replace(/<\?php[\s\S]*?\?>/g, '');
}

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function delay(ms) {
	return new Promise((resolve) => setTimeout(resolve, ms));
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await delay(5);
	}
}

function installDom(t, html, extraGlobals = {}) {
	const dom = new JSDOM(html, { url: `${origin}/clm/app/` });
	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });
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
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		MutationObserver: dom.window.MutationObserver,
		...extraGlobals,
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
	return dom;
}

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-skip-link-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

test('template renders neutral skip link label and post-header/post-topbar focus targets with direct-child toast', (t) => {
	const dom = installDom(t, renderTemplateHtml());
	const doc = dom.window.document;

	const skipLink = doc.querySelector('.clm-app-skip-link');
	const main = doc.querySelector('main.clm-app-shell');
	const appHeader = doc.querySelector('.clm-app-header');
	const disconnectedTarget = doc.querySelector('#clm-participant-content');
	const connectedTopbar = doc.querySelector('#clm-connected-panel .clm-topbar');
	const participantMain = doc.querySelector('#clm-participant-main');
	const adminTopbar = doc.querySelector('#clm-admin-panel .clm-topbar');
	const adminMain = doc.querySelector('#clm-admin-main');
	const toast = doc.querySelector('#clm-app-toast');

	assert.ok(skipLink);
	assert.equal(skipLink.textContent.trim(), 'Skip to main content');
	assert.equal(skipLink.getAttribute('href'), '#clm-participant-content');
	assert.ok(main);
	assert.equal(main.id, '');
	assert.equal(toast?.parentElement, main, '#clm-app-toast must remain a direct child of <main>');

	assert.ok(disconnectedTarget);
	// The click makes the target focusable for as long as it has the focus.
	assert.equal(disconnectedTarget.hasAttribute('tabindex'), false);
	assert.ok(
		appHeader.compareDocumentPosition(disconnectedTarget) & dom.window.Node.DOCUMENT_POSITION_FOLLOWING,
		'#clm-participant-content must follow .clm-app-header'
	);
	assert.equal(disconnectedTarget.contains(appHeader), false);

	assert.ok(participantMain);
	assert.equal(participantMain.hasAttribute('tabindex'), false);
	assert.ok(
		connectedTopbar.compareDocumentPosition(participantMain) & dom.window.Node.DOCUMENT_POSITION_FOLLOWING,
		'#clm-participant-main must follow #clm-connected-panel .clm-topbar'
	);
	assert.equal(participantMain.contains(connectedTopbar), false);

	assert.ok(adminMain);
	assert.equal(adminMain.hasAttribute('tabindex'), false);
	assert.ok(
		adminTopbar.compareDocumentPosition(adminMain) & dom.window.Node.DOCUMENT_POSITION_FOLLOWING,
		'#clm-admin-main must follow #clm-admin-panel .clm-topbar'
	);
	assert.equal(adminMain.contains(adminTopbar), false);
});

test('administrator shell updates .clm-app-skip-link across connected, privacy notice, and disconnected states and focuses past .clm-topbar', async (t) => {
	const keyPair = await webcrypto.subtle.generateKey(
		{ name: 'ECDSA', namedCurve: 'P-256' },
		true,
		['sign', 'verify']
	);
	const notice = privacyNoticeFixture.mePending.privacyNotice;
	let meReads = 0;
	const scopes = ['schedule:read', 'participants:read'];
	const profile = {
		deviceId,
		mode: 'admin',
		scopes,
		participant: { participantId: 'p-1', displayName: 'Alex Overseer' },
		wpRole: 'clm_coordinator',
		wpRoleLabel: null,
		isAdministrator: false,
	};
	const fetchImpl = async (url) => {
		const pathname = new URL(String(url)).pathname;
		if (pathname.endsWith('/me')) {
			meReads += 1;
			return json(meReads === 1 ? { ...profile, privacyNotice: notice } : profile);
		}
		if (pathname.endsWith(`/${privacyNoticeFixture.routes.acknowledge.path.split('/v1/')[1]}`)) {
			return json(privacyNoticeFixture.acknowledged);
		}
		if (pathname.endsWith('/schedule')) {
			return json({
				from: '2030-01-01',
				to: '2030-04-30',
				today: '2030-01-10',
				weeks: [],
				publicTalks: [],
			});
		}
		if (pathname.endsWith('/participants')) return json({ participants: [], groups: [] });
		if (pathname.endsWith('/territory-servant')) return json({ isTerritoryServant: false });
		if (pathname.endsWith('/messages')) return json({ messages: [], canSend: true, version: 'v1' });
		if (pathname.endsWith('/inbox')) return json({ items: [], unreadCount: 0 });
		if (pathname.endsWith('/disconnect')) return json({ success: true });
		return json({ code: 'rest_no_route', message: 'No route.' }, 404);
	};

	const dom = installDom(t, renderTemplateHtml(), { fetch: fetchImpl, navigator: {} });
	const doc = dom.window.document;
	const root = doc.querySelector('main.clm-app-shell');
	const skipLink = doc.querySelector('.clm-app-skip-link');
	const adminTopbar = doc.querySelector('#clm-admin-panel .clm-topbar');
	const adminMain = doc.querySelector('#clm-admin-main');
	const disconnectedTarget = doc.querySelector('#clm-participant-content');

	// The page's own click handler, taken from participant-web-app.mjs (which starts the whole app).
	const appSource = readFileSync(new URL('../assets/participant-web-app.mjs', import.meta.url), 'utf8');
	const handler = /\n\tskipLink\?\.addEventListener\("click", \(\) => \{\n[\s\S]*?\n\t\}\);\n/.exec(appSource)?.[0];
	assert.ok(handler, 'the skip link handler in participant-web-app.mjs');
	new Function('skipLink', 'document', 'HTMLElement', handler)(skipLink, doc, dom.window.HTMLElement);

	const session = {
		deviceId,
		mode: 'admin',
		scopes,
		accessToken: 'A'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'B'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
	};
	const { mountAdminShell } = await loadAdminWebApp(t);
	const mountPromise = mountAdminShell({
		root,
		deviceId,
		session,
		privateKey: keyPair.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.306',
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => true,
		helpers: { showMessage: () => {} },
	});

	// While the privacy notice is open, setConnectedShell(false) keeps skip link on #clm-participant-content.
	await waitFor(() => Boolean(root.querySelector('[data-clm-privacy-notice="1"]')), 'admin privacy notice');
	assert.equal(skipLink.getAttribute('href'), '#clm-participant-content');
	skipLink.click();
	assert.equal(doc.activeElement, disconnectedTarget);

	// Acknowledge the privacy notice so administrator mode connects.
	const acknowledgeBtn = root.querySelector('[data-clm-privacy-notice="1"] .clm-button--primary');
	assert.ok(acknowledgeBtn);
	acknowledgeBtn.click();

	await mountPromise;
	assert.equal(skipLink.getAttribute('href'), '#clm-admin-main');
	skipLink.click();
	assert.equal(doc.activeElement, adminMain);
	assert.equal(disconnectedTarget.hasAttribute('tabindex'), false, 'the earlier target is an ordinary wrapper again');
	// Focus that goes to another window comes back; focus that moves on ends the special treatment.
	adminMain.dispatchEvent(new dom.window.FocusEvent('blur'));
	assert.equal(adminMain.getAttribute('tabindex'), '-1');
	doc.querySelector('#clm-admin-refresh').focus();
	assert.equal(adminMain.hasAttribute('tabindex'), false);
	skipLink.click();
	assert.equal(doc.activeElement, adminMain);
	assert.ok(
		adminTopbar.compareDocumentPosition(doc.activeElement) & dom.window.Node.DOCUMENT_POSITION_FOLLOWING,
		'focused admin skip target must follow .clm-topbar'
	);

	// Unmounting / disconnecting restores #clm-participant-content.
	const disconnectBtn = doc.querySelector('#clm-admin-disconnect');
	assert.ok(disconnectBtn);
	disconnectBtn.click();
	await waitFor(() => skipLink.getAttribute('href') === '#clm-participant-content', 'disconnected skip link href');
	skipLink.click();
	assert.equal(doc.activeElement, disconnectedTarget);
});
