// Node-native JSDOM tests for appendSupportCopy / copyText in admin-web-app.mjs.
import assert from 'node:assert/strict';
import { copyFile, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const origin = 'https://example.test';
const deviceId = 'admin-support-copy-device-1';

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

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-support-copy-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

async function mountScheduleWithSupportCopy(t, navigatorValue) {
	const admin = await loadAdminWebApp(t);
	const messages = [];
	const execCommandCalls = [];
	const appendedTextareas = [];

	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-admin-panel" hidden>
			<header>
				<button id="clm-admin-back" type="button" hidden><span>More</span></button>
				<h2 id="clm-admin-title"></h2>
				<p id="clm-admin-status"></p>
				<button id="clm-admin-inbox-btn" type="button" hidden><span id="clm-admin-inbox-badge" hidden></span></button>
				<button id="clm-admin-refresh" type="button"></button>
			</header>
			<div id="clm-admin-content"></div>
			<section id="clm-admin-settings-actions" hidden><button id="clm-admin-disconnect" type="button"></button></section>
			<nav id="clm-admin-nav"></nav>
		</section>
	</main>`, { url: `${origin}/clm/app/` });

	dom.window.scrollTo = () => {};
	dom.window.Element.prototype.scrollIntoView = () => {};
	dom.window.matchMedia = () => ({ matches: false });
	dom.window.document.execCommand = (...args) => {
		execCommandCalls.push(args);
		return true;
	};

	const originalAppend = dom.window.document.body.append.bind(dom.window.document.body);
	dom.window.document.body.append = (...nodes) => {
		for (const item of nodes) {
			if (item && item.tagName === 'TEXTAREA') appendedTextareas.push(item);
		}
		return originalAppend(...nodes);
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
		Node: dom.window.Node,
		CustomEvent: dom.window.CustomEvent,
		Event: dom.window.Event,
		MutationObserver: dom.window.MutationObserver,
		navigator: navigatorValue,
		fetch: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^\/wp-json\/clm-mobile\/v1\//, '');
			if (route === 'me') {
				return json({
					deviceId,
					mode: 'admin',
					displayName: 'Sam Coordinator',
					wpRole: 'clm_coordinator',
					wpRoleLabel: 'Coordinator',
					isAdministrator: false,
					participant: null,
					scopes: ['schedule:read'],
					contractVersion: 2,
				});
			}
			if (route === 'schedule') {
				return json({
					contractVersion: 2,
					today: '2030-01-08',
					weeks: [
						{
							id: 'week-1',
							weekDate: 'JANUARY 8',
							meetingDate: '2030-01-10',
							weekendDate: '2030-01-13',
							bibleReading: 'GENESIS 1-2',
							parts: [],
							supportAssignments: [],
							supportCopy: {
								complete: true,
								message: 'Security:\nDoor: Jordan Ellis\n\nSound:\nConsole: Alex Mokoena',
								sections: [
									{
										key: 'security',
										label: 'Security',
										message: 'Security:\nDoor: Jordan Ellis',
										assigned: 1,
										total: 1,
									},
									{
										key: 'sound',
										label: 'Sound',
										message: 'Sound:\nConsole: Alex Mokoena',
										assigned: 1,
										total: 1,
									},
								],
							},
						},
					],
				});
			}
			return json({});
		},
	};
	for (const [name, value] of Object.entries(globals)) {
		previous.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
	}
	let shell = null;
	t.after(() => {
		shell?.unmount();
		for (const [name, descriptor] of previous.entries()) {
			if (descriptor) Object.defineProperty(globalThis, name, descriptor);
			else delete globalThis[name];
		}
		dom.window.close();
	});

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

	shell = await admin.mountAdminShell({
		deviceId,
		privateKey: keys.privateKey,
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		appVersion: '0.1.300',
		helpers: {
			showMessage: (text, tone) => {
				messages.push({ text, tone });
			},
		},
		setBusy: () => {},
		getSession: () => session,
		setSession: (next) => { session = next; },
		refreshConnection: async () => session,
		disconnect: async () => {},
		connectionEnded: () => {},
	});

	await waitFor(
		() => [...dom.window.document.querySelectorAll('#clm-admin-nav button')].some((b) => b.textContent.includes('Schedule')),
		'Schedule nav tab',
	);
	const scheduleTab = [...dom.window.document.querySelectorAll('#clm-admin-nav button')]
		.find((b) => b.textContent.includes('Schedule'));
	scheduleTab.click();

	await waitFor(
		() => messages.some((entry) => entry.text === 'Schedule updated.')
			&& [...dom.window.document.querySelectorAll('#clm-admin-content button')].some((b) => b.textContent === 'Copy Security' && !b.disabled),
		'support copy buttons ready',
	);

	// Ignore initial load/navigation status messages before clicking a copy button.
	messages.length = 0;

	return {
		dom,
		messages,
		execCommandCalls,
		appendedTextareas,
		buttonNamed(label) {
			return [...dom.window.document.querySelectorAll('#clm-admin-content button')]
				.find((b) => b.textContent === label);
		},
	};
}

test('appendSupportCopy copies section and combined messages when navigator.clipboard.writeText succeeds', async (t) => {
	const copied = [];
	const { messages, execCommandCalls, appendedTextareas, buttonNamed } = await mountScheduleWithSupportCopy(t, {
		clipboard: {
			writeText: async (text) => {
				copied.push(text);
			},
		},
	});

	const securityButton = buttonNamed('Copy Security');
	assert.ok(securityButton, 'Copy Security button should render');
	securityButton.click();
	await waitFor(() => messages.length === 1, 'section copy result');
	assert.deepEqual(copied, ['Security:\nDoor: Jordan Ellis']);
	assert.deepEqual(messages[0], { text: 'Copied the Security message.', tone: 'info' });

	const allButton = buttonNamed('Copy all sections');
	assert.ok(allButton, 'Copy all sections button should render');
	allButton.click();
	await waitFor(() => messages.length === 2, 'combined copy result');
	assert.deepEqual(copied[1], 'Security:\nDoor: Jordan Ellis\n\nSound:\nConsole: Alex Mokoena');
	assert.deepEqual(messages[1], { text: 'Copied the support team message.', tone: 'info' });
	assert.deepEqual(execCommandCalls, []);
	assert.deepEqual(appendedTextareas, []);
});

test('appendSupportCopy reports a manual-copy error without execCommand when navigator.clipboard.writeText rejects', async (t) => {
	const { messages, execCommandCalls, appendedTextareas, buttonNamed } = await mountScheduleWithSupportCopy(t, {
		clipboard: {
			writeText: async () => {
				throw new Error('NotAllowedError');
			},
		},
	});

	const soundButton = buttonNamed('Copy Sound');
	assert.ok(soundButton, 'Copy Sound button should render');
	soundButton.click();
	await waitFor(() => messages.length === 1, 'rejected copy result');
	assert.deepEqual(messages[0], {
		text: 'Could not copy the Sound message. Copy it by hand instead.',
		tone: 'error',
	});
	assert.deepEqual(execCommandCalls, []);
	assert.deepEqual(appendedTextareas, []);
});

test('appendSupportCopy reports a manual-copy error without execCommand when navigator.clipboard is absent', async (t) => {
	const { messages, execCommandCalls, appendedTextareas, buttonNamed } = await mountScheduleWithSupportCopy(t, {});

	const securityButton = buttonNamed('Copy Security');
	assert.ok(securityButton, 'Copy Security button should render');
	securityButton.click();
	await waitFor(() => messages.length === 1, 'missing clipboard copy result');
	assert.deepEqual(messages[0], {
		text: 'Could not copy the Security message. Copy it by hand instead.',
		tone: 'error',
	});
	assert.deepEqual(execCommandCalls, []);
	assert.deepEqual(appendedTextareas, []);
});
