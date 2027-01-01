// Node-native contract and JSDOM tests for the administrator web app's Connected devices
// list and two-step revoke flow in More > Connect phones, matching
// contracts/fixtures/mobile-app-connections-v1.json. The filename avoids Vitest discovery.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

import { formatWordPressUtcTime, parseAppConnections } from '../assets/participant-web-core-v1.mjs';

const connectionsFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-app-connections-v1.json', import.meta.url), 'utf8'));
const connectLinksFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url), 'utf8'));

const origin = 'https://example.test';
const deviceId = 'device-this-phone';

function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function wpError(status, code, message) {
	return json({ code, message, data: { status } }, status);
}

async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 20_000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-connected-devices-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

async function openConnectShell(t, {
	wpRole = 'clm_group_overseer',
	wpRoleLabel = 'Group Overseer',
	scopes = ['schedule:read'],
	devices = () => json(structuredClone(connectionsFixture.connections)),
	revokeDevice = () => json(structuredClone(connectionsFixture.connections)),
	connectLinks = () => json(structuredClone(connectLinksFixture.overviewSince0_1_230)),
} = {}) {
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
	const calls = [];
	const notices = [];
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
		fetch: async (url, options = {}) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			const method = options.method || 'GET';
			const body = options.body ? JSON.parse(String(options.body)) : null;
			calls.push({ route, method, body });
			if (route === 'me') {
				return json({ deviceId, mode: 'admin', scopes, wpRole, wpRoleLabel, isAdministrator: false, participant: null });
			}
			if (route === 'territory-servant') return json({}, 404);
			if (route === 'schedule') return json({ code: 'internal_error', message: 'Skip' }, 503);
			if (route === 'devices' && method === 'GET') return devices();
			const revokeMatch = /^devices\/([^/]+)\/revoke$/.exec(route);
			if (revokeMatch && method === 'POST') return revokeDevice(decodeURIComponent(revokeMatch[1]), body);
			if (route === 'connect-links' && method === 'GET') return connectLinks();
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
		appVersion: '0.1.345',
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
	const idle = () => [...doc.querySelectorAll('#clm-admin-nav button')].every((button) => !button.disabled);
	const within = (root, text) => (root ? [...root.querySelectorAll('button')].find((b) => b.textContent === text && !b.hidden) : undefined);

	return {
		admin,
		shell,
		dom,
		doc,
		content,
		calls,
		notices,
		dialog,
		idle,
		toast: () => doc.querySelector('[data-clm-admin-toast]')?.textContent ?? '',
		deviceCard: (id) => content.querySelector(`[data-clm-device-id="${id}"]`),
		deviceCards: () => [...content.querySelectorAll('[data-clm-device-id]')],
		toggleButton: () => content.querySelector('[data-clm-devices-toggle="disconnected"]'),
		dialogButton: (text) => within(dialog(), text),
		dialogTitle: () => dialog()?.querySelector('h2')?.textContent ?? '',
		dialogError: () => {
			const problem = dialog()?.querySelector('.clm-app-notice--error[role="alert"]');
			return problem && !problem.hidden ? problem.textContent : '';
		},
		openConnect: async () => {
			await shell.showTab('connect');
			await waitFor(() => content.textContent.includes('Connected devices') && idle(), 'connected devices loaded');
		},
	};
}

test('parseAppConnections parses the shared contract fixture and rejects invalid payloads', () => {
	const parsed = parseAppConnections(connectionsFixture.connections);
	assert.equal(parsed.contractVersion, 1);
	assert.equal(parsed.devices.length, 5);
	assert.deepEqual(parsed.devices.map((d) => d.id), [
		'device-this-phone',
		'device-secretary-ipad',
		'device-jordan',
		'device-alex-web',
		'device-old',
	]);
	assert.equal(parsed.devices[0].thisDevice, true);
	assert.equal(parsed.devices[1].pairedByName, 'Chris Coordinator');
	assert.equal(parsed.devices[2].lastSeenAt, null);
	assert.equal(parsed.devices[4].deviceName, '');

	// Unknown statuses from a newer plugin are skipped individually without breaking the list.
	const withFutureStatus = structuredClone(connectionsFixture.connections);
	withFutureStatus.devices.push({
		...withFutureStatus.devices[1],
		id: 'device-future',
		connectionStatus: 'paused',
	});
	assert.equal(parseAppConnections(withFutureStatus).devices.length, 5);

	// Wrong contract version, duplicate IDs, and multiple thisDevice entries are rejected.
	assert.throws(() => parseAppConnections({ contractVersion: 2, devices: [] }));
	const dup = structuredClone(connectionsFixture.connections);
	dup.devices.push({ ...dup.devices[1] });
	assert.throws(() => parseAppConnections(dup));
	const twoCurrent = structuredClone(connectionsFixture.connections);
	twoCurrent.devices[1].thisDevice = true;
	assert.throws(() => parseAppConnections(twoCurrent));
});

test('tabsForScopes includes Connect phones for schedule:read or session:self and keeps it under More', async (t) => {
	const admin = await loadAdminWebApp(t);
	for (const scopes of [['schedule:read'], ['session:self']]) {
		const tabs = admin.tabsForScopes(scopes);
		assert.ok(tabs.some((tab) => tab.id === 'connect'), `connect tab shown for ${scopes.join(',')}`);
		const slots = admin.groupedAdminNavSlots(tabs);
		assert.ok(slots.length <= 5);
		const moreSlot = slots.at(-1);
		assert.equal(moreSlot.id, 'slot:more');
		assert.ok(moreSlot.tabs.some((tab) => tab.id === 'connect'), 'connect stays in More');
	}
	assert.equal(admin.tabsForScopes(['assignments:self']).some((tab) => tab.id === 'connect'), false);
});

test('administrator without connect-links permission sees Connect phones, active devices first, This device protected, and collapsible inactive devices', async (t) => {
	const harness = await openConnectShell(t, {
		wpRole: 'clm_group_overseer',
		wpRoleLabel: 'Group Overseer',
		scopes: ['session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write'],
	});
	await harness.openConnect();

	// Connect links are never requested or rendered for a role without connectLinks permission.
	assert.equal(harness.calls.some((call) => call.route === 'connect-links'), false);
	assert.equal(harness.content.textContent.includes('Send a connect link'), false);
	assert.equal(harness.content.textContent.includes('Recent links'), false);

	// Only active (connected) devices render initially.
	assert.deepEqual(harness.deviceCards().map((el) => el.dataset.clmDeviceId), [
		'device-this-phone',
		'device-secretary-ipad',
	]);

	// Current device shows "This device" label and has no Disconnect button.
	const currentCard = harness.deviceCard('device-this-phone');
	assert.ok(currentCard.textContent.includes('This device'));
	assert.equal(currentCard.querySelector('button'), null);
	assert.ok(currentCard.textContent.includes(formatWordPressUtcTime('2030-01-09 08:15:00')));

	// Other active device shows owner, platform, paired-by, last seen, and Disconnect button.
	const otherCard = harness.deviceCard('device-secretary-ipad');
	assert.ok(otherCard.textContent.includes('Sam Secretary'));
	assert.ok(otherCard.textContent.includes('Administrator · web app · iPad'));
	assert.ok(otherCard.textContent.includes('Paired by Chris Coordinator'));
	assert.ok(otherCard.textContent.includes(formatWordPressUtcTime('2030-01-08 19:02:00')));
	assert.equal(otherCard.querySelector('button')?.textContent, 'Disconnect');

	// Disconnected/expired/inactive devices stay collapsed until toggled open.
	const toggle = harness.toggleButton();
	assert.ok(toggle);
	assert.equal(toggle.getAttribute('aria-expanded'), 'false');
	assert.equal(toggle.textContent, 'Show disconnected or expired (3)');
	toggle.click();

	assert.equal(harness.toggleButton().getAttribute('aria-expanded'), 'true');
	assert.equal(harness.toggleButton().textContent, 'Hide disconnected or expired (3)');
	assert.deepEqual(harness.deviceCards().map((el) => el.dataset.clmDeviceId), [
		'device-this-phone',
		'device-secretary-ipad',
		'device-jordan',
		'device-alex-web',
		'device-old',
	]);
	assert.ok(harness.deviceCard('device-jordan').textContent.includes('Not used yet'));
	assert.equal(harness.deviceCard('device-alex-web').querySelector('button'), null, 'revoked device has no Disconnect button');
});

test('two-step disconnect dialog confirms name, calls POST /devices/{id}/revoke, and refreshes the list', async (t) => {
	let payload = structuredClone(connectionsFixture.connections);
	const harness = await openConnectShell(t, {
		wpRole: 'clm_coordinator',
		wpRoleLabel: 'Coordinator',
		scopes: ['schedule:read'],
		devices: () => json(payload),
		revokeDevice: (id) => {
			payload = {
				...payload,
				devices: payload.devices.map((d) => (d.id === id ? { ...d, connectionStatus: 'revoked' } : d)),
			};
			return json(payload);
		},
	});
	await harness.openConnect();

	// Both connect links and connected devices render for Coordinator.
	assert.ok(harness.content.textContent.includes('Send a connect link'));
	assert.ok(harness.content.textContent.includes('Connected devices'));

	// Step 1 warning dialog.
	harness.deviceCard('device-secretary-ipad').querySelector('button').click();
	await waitFor(() => harness.dialog() !== null, 'disconnect step 1');
	assert.equal(harness.dialogTitle(), 'Disconnect Sam Secretary’s web app?');
	harness.dialogButton('Continue').click();

	// Step 2 name confirmation.
	await waitFor(() => harness.dialogTitle() === 'Are you sure?', 'disconnect step 2');
	const input = harness.dialog().querySelector('input[type="text"]');
	const confirmBtn = harness.dialogButton('Disconnect');
	assert.equal(confirmBtn.disabled, true);

	// Non-matching name keeps Disconnect disabled.
	input.value = 'Wrong Name';
	input.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
	assert.equal(confirmBtn.disabled, true);

	// Case/whitespace-insensitive match enables Disconnect.
	input.value = '  sam   secretary ';
	input.dispatchEvent(new harness.dom.window.Event('input', { bubbles: true }));
	assert.equal(confirmBtn.disabled, false);

	confirmBtn.click();
	await waitFor(() => harness.dialog() === null && harness.idle(), 'disconnect completed');

	const revokeCall = harness.calls.find((call) => call.route === 'devices/device-secretary-ipad/revoke' && call.method === 'POST');
	assert.ok(revokeCall, 'called POST /devices/{id}/revoke');
	assert.deepEqual(revokeCall.body, {});
	assert.equal(harness.deviceCard('device-secretary-ipad'), null, 'revoked device moved out of active list');
	assert.equal(harness.toggleButton().textContent, 'Show disconnected or expired (4)');
	assert.ok(harness.toast().includes('Disconnected Sam Secretary’s web app.'));
});

test('connect-links error does not block live connected devices', async (t) => {
	const harness = await openConnectShell(t, {
		wpRole: 'clm_secretary',
		wpRoleLabel: 'Secretary',
		scopes: ['schedule:read'],
		connectLinks: () => wpError(500, 'clm_internal', 'Connect links temporarily unavailable.'),
	});
	await harness.openConnect();

	assert.ok(harness.content.textContent.includes('Connect links temporarily unavailable.'));
	assert.deepEqual(harness.deviceCards().map((el) => el.dataset.clmDeviceId), [
		'device-this-phone',
		'device-secretary-ipad',
	]);
});

test('404 rest_no_route, 403, and 409 clm_current_device show plain messages', async (t) => {
	// 404 rest_no_route (older plugin).
	const older = await openConnectShell(t, {
		devices: () => wpError(404, 'rest_no_route', 'No route was found matching the URL and request method.'),
	});
	await older.openConnect();
	assert.ok(older.content.textContent.includes('update the WordPress plugin'));

	// 403 forbidden.
	const forbidden = await openConnectShell(t, {
		devices: () => wpError(403, 'clm_forbidden', 'Forbidden'),
	});
	await forbidden.openConnect();
	assert.ok(forbidden.content.textContent.includes('WordPress doesn’t let this account manage connected devices.'));

	// 409 clm_current_device during revoke.
	const selfConflict = await openConnectShell(t, {
		revokeDevice: () => wpError(409, 'clm_current_device', 'This is the phone you are using.'),
	});
	await selfConflict.openConnect();
	selfConflict.deviceCard('device-secretary-ipad').querySelector('button').click();
	await waitFor(() => selfConflict.dialog() !== null, 'step 1');
	selfConflict.dialogButton('Continue').click();
	await waitFor(() => selfConflict.dialogTitle() === 'Are you sure?', 'step 2');
	const input = selfConflict.dialog().querySelector('input[type="text"]');
	input.value = 'Sam Secretary';
	input.dispatchEvent(new selfConflict.dom.window.Event('input', { bubbles: true }));
	selfConflict.dialogButton('Disconnect').click();
	await waitFor(() => selfConflict.dialogError().includes('Settings → Disconnect'), '409 current_device message');
});
