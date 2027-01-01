import assert from 'node:assert/strict';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import { json, startConsole, waitFor } from './admin-console-harness.mjs';
import { countRequests } from './support/open-requests.mjs';

const origin = 'https://example.test';
const deviceId = 'admin-version-device';

async function loadAdminWebModule(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-web-version-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/admin-web-ops.mjs', import.meta.url), join(directory, 'admin-ops')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

test('createAdminClient sends X-CLM-App-Version when set and omits it when empty without changing the signature', async (t) => {
	const admin = await loadAdminWebModule(t);
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, true, ['sign', 'verify']);
	const session = {
		deviceId,
		mode: 'admin',
		scopes: ['schedule:read'],
		accessToken: 'a'.repeat(43),
		refreshToken: 'r'.repeat(43),
		accessExpiresAt: '2030-01-20 08:00:00',
		refreshExpiresAt: '2030-02-20 08:00:00',
	};
	const originalFetch = globalThis.fetch;
	t.after(() => {
		globalThis.fetch = originalFetch;
	});

	for (const version of ['0.1.319', '', '   ']) {
		const seen = [];
		globalThis.fetch = async (url, options = {}) => {
			seen.push({ url: String(url), headers: { ...(options.headers || {}) } });
			return json({ ok: true });
		};
		const client = admin.createAdminClient({
			restRoot: `${origin}/wp-json/clm-mobile/v1/`,
			origin,
			deviceId,
			privateKey: keys.privateKey,
			appVersion: version,
			getSession: () => session,
			setSession: () => {},
			refreshConnection: async () => session,
		});
		await client.request('GET', 'me');
		assert.equal(seen.length, 1);
		const headers = seen[0].headers;
		if (version.trim()) {
			assert.equal(headers['X-CLM-App-Version'], version.trim());
		} else {
			assert.equal('X-CLM-App-Version' in headers, false);
		}
		assert.equal(headers['X-CLM-Device-ID'], deviceId);
		assert.ok(typeof headers['X-CLM-Signature'] === 'string' && headers['X-CLM-Signature'].length >= 80);
	}
});

test('mountAdminShell forwards appVersion into createAdminClient requests', async (t) => {
	const admin = await loadAdminWebModule(t);
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, true, ['sign', 'verify']);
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
			<div id="clm-admin-settings-actions" hidden></div>
			<div id="clm-admin-content"></div>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/wordpress/clm/app/` });
	const { window } = dom;
	const seenHeaders = [];
	const open = countRequests(t);
	const globals = {
		document: window.document,
		window,
		HTMLElement: window.HTMLElement,
		HTMLButtonElement: window.HTMLButtonElement,
		CustomEvent: window.CustomEvent,
		FileReader: window.FileReader,
		fetch: async (url, options = {}) => {
			const { pathname } = new URL(String(url));
			const route = pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				seenHeaders.push({ ...(options.headers || {}) });
				return json({
					deviceId,
					mode: 'admin',
					scopes: ['schedule:read'],
					participant: null,
					wpRole: 'clm_coordinator',
					wpRoleLabel: null,
					isAdministrator: false,
				});
			}
			return json({ code: 'unavailable', message: 'Not in this test.' }, 503);
		},
	};
	const previous = Object.keys(globals).map((key) => [key, Object.getOwnPropertyDescriptor(globalThis, key)]);
	for (const [key, value] of Object.entries(globals)) {
		Object.defineProperty(globalThis, key, { configurable: true, writable: true, value });
	}
	t.after(async () => {
		// The shell goes on reading in the background: what it draws last still needs this document.
		await open.ended();
		for (const [key, descriptor] of previous) {
			if (descriptor) Object.defineProperty(globalThis, key, descriptor);
			else delete globalThis[key];
		}
		window.close();
	});
	const session = {
		deviceId,
		mode: 'admin',
		scopes: ['schedule:read'],
		accessToken: 'a'.repeat(43),
		refreshToken: 'r'.repeat(43),
		accessExpiresAt: '2030-01-20 08:00:00',
		refreshExpiresAt: '2030-02-20 08:00:00',
	};
	await admin.mountAdminShell({
		root: window.document.querySelector('.clm-participant-shell'),
		deviceId,
		session,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.319',
		helpers: { showMessage: () => {} },
		getSession: () => session,
		setSession: () => {},
		refreshConnection: async () => session,
		disconnect: async () => {},
	});
	await waitFor(() => seenHeaders.length >= 1, 'admin /me request');
	assert.equal(seenHeaders[0]['X-CLM-App-Version'], '0.1.319');
});

test('connected devices table shows appVersionLabel under app type as plain text without adding a column', async (t) => {
	const harness = startConsole(t, {
		module: 'mobile',
		caps: { clm_manage_security: true },
		answer: ({ path }) => {
			if (path === 'mobile/devices') {
				return json({
					items: [
						{
							id: 'dev-android-old',
							mode: 'participant',
							participantName: 'Amahle Khumalo',
							deviceName: 'Pixel 7',
							platform: 'android',
							appVersion: '0.87.2',
							appVersionLabel: 'Older than 0.88.0',
							lastSeenAt: '2026-12-23 10:00:00',
							refreshExpiresAt: null,
							revokedAt: null,
							connectionStatus: 'connected',
						},
						{
							id: 'dev-web-xss',
							mode: 'admin',
							ownerName: 'Jordan Ellis',
							deviceName: 'iPad',
							platform: 'web',
							appVersion: '<b>0.1.319</b>',
							appVersionLabel: '<b>Unknown</b>',
							lastSeenAt: '2026-12-23 11:00:00',
							refreshExpiresAt: null,
							revokedAt: null,
							connectionStatus: 'connected',
						},
					],
				});
			}
			return json({});
		},
	});
	await waitFor(() => harness.window.document.querySelector('#clm-mobile-device-list table'), 'connected devices table');
	const table = harness.window.document.querySelector('#clm-mobile-device-list table');
	const headings = [...table.querySelectorAll('thead th')].map((cell) => cell.textContent);
	assert.deepEqual(headings, ['Device', 'App', 'Linked to', 'Last used', 'Connection expires', 'Status', 'Action']);
	const rows = [...table.querySelectorAll('tbody tr')];
	assert.equal(rows.length, 2);
	const firstAppCell = rows[0].querySelectorAll('td')[1];
	assert.deepEqual([...firstAppCell.querySelectorAll('span')].map((el) => el.textContent), ['Android app', 'Older than 0.88.0']);
	const secondAppCell = rows[1].querySelectorAll('td')[1];
	assert.equal(secondAppCell.querySelector('b'), null);
	assert.deepEqual([...secondAppCell.querySelectorAll('span')].map((el) => el.textContent), ['Administrator web app', '<b>Unknown</b>']);
});

test('privacy notice screen appends latest participant device and version after Not yet read', async (t) => {
	const harness = startConsole(t, {
		module: 'privacy-notice',
		caps: { clm_manage_participants: true },
		answer: ({ path }) => {
			if (path === 'privacy-notice') {
				return json({
					notice: { enabled: true, text: 'Notice text', buttonLabel: 'I have read and understand', revision: 1 },
					defaultButtonLabel: 'I have read and understand',
					limits: { textMaxLength: 6000, buttonLabelMaxLength: 40 },
					canSave: true,
					counts: { read: 1, notRead: 5, total: 6 },
					publishers: [
						{ participantId: 'p1', name: 'Read Person', groupLabel: 'Group 1', readAt: '2026-12-20 09:00:00', platform: 'android', connectedDevice: null },
						{ participantId: 'p2', name: 'Android Old', groupLabel: 'Group 1', readAt: null, platform: null, connectedDevice: { platform: 'android', appVersionLabel: 'Older than 0.88.0' } },
						{ participantId: 'p3', name: 'Android Current', groupLabel: 'Group 1', readAt: null, platform: null, connectedDevice: { platform: 'android', appVersionLabel: '0.88.0' } },
						{ participantId: 'p4', name: 'Web Old', groupLabel: 'Group 1', readAt: null, platform: null, connectedDevice: { platform: 'web', appVersionLabel: 'Not opened since the last update' } },
						{ participantId: 'p5', name: 'Android Unknown', groupLabel: 'Group 1', readAt: null, platform: null, connectedDevice: { platform: 'android', appVersionLabel: 'Unknown' } },
						{ participantId: 'p6', name: 'No App', groupLabel: 'Group 1', readAt: null, platform: null, connectedDevice: null },
					],
				});
			}
			return json({});
		},
	});
	await waitFor(() => harness.window.document.querySelector('table tbody tr'), 'privacy notice table');
	const labels = [...harness.window.document.querySelectorAll('table tbody tr')].map((row) => row.querySelectorAll('td')[2].textContent);
	assert.match(labels[0], /^Read on /);
	assert.equal(labels[1], 'Not yet read (Android, older than 0.88.0)');
	assert.equal(labels[2], 'Not yet read (Android, 0.88.0)');
	assert.equal(labels[3], 'Not yet read (iPhone or iPad, not opened since the last update)');
	assert.equal(labels[4], 'Not yet read (Android, version unknown)');
	assert.equal(labels[5], 'Not yet read (no app connected)');
});

test('the administrator app opens an original PDF as WordPress stored it, and still refuses what is no PDF', async (t) => {
	const admin = await loadAdminWebModule(t);
	const keys = await crypto.subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign', 'verify']);
	const session = { deviceId, accessToken: 'a'.repeat(64), refreshToken: 'r'.repeat(64), accessExpiresAt: '2099-01-01T00:00:00Z' };
	const originalFetch = globalThis.fetch;
	t.after(() => {
		globalThis.fetch = originalFetch;
	});
	let body = '';
	globalThis.fetch = async () => new Response(Buffer.from(body, 'latin1'), { headers: { 'Content-Type': 'application/pdf' } });
	const client = admin.createAdminClient({
		restRoot: `${origin}/wp-json/clm-mobile/v1/`, origin, deviceId, privateKey: keys.privateKey, appVersion: '',
		getSession: () => session, setSession: () => {}, refreshConnection: async () => session,
	});
	const original = () => client.requestPdf('maintenance/cards/card-1/pdf', { asStored: true });
	body = `%PDF-1.4 made up %%EOF${'x%'.repeat(3000)}`;
	assert.equal((await original()).bytes.length, body.length);
	await assert.rejects(client.requestPdf('maintenance/cards/card-1/pdf'), /not a valid PDF/, 'a report the plugin makes ends with its mark');
	for (const wrong of ['%PDF-1.4 cut off here, no end', '<html>%PDF- %%EOF</html>', '']) {
		body = wrong;
		await assert.rejects(original(), /not a valid PDF/);
	}
});
