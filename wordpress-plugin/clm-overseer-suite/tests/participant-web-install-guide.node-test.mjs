// Node-native behavior tests for the platform-aware participant web app install guide.
import assert from 'node:assert/strict';
import {
	copyFile,
	mkdtemp,
	readFile,
	rm,
	writeFile
} from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';

const ORIGIN = 'https://example.test';
const APP_URL = `${ORIGIN}/clm/app/`;
const ANDROID_STORE_URL = 'https://play.google.com/store/apps/details?id=com.congregation_assistant';

class ClassListStub {
	constructor(initial = []) {
		this.tokens = new Set(initial);
	}

	add(...names) {
		for (const name of names) this.tokens.add(name);
	}

	remove(...names) {
		for (const name of names) this.tokens.delete(name);
	}

	toggle(name, force) {
		if (force === undefined) {
			if (this.tokens.has(name)) {
				this.tokens.delete(name);
				return false;
			}
			this.tokens.add(name);
			return true;
		}
		if (force) {
			this.tokens.add(name);
			return true;
		}
		this.tokens.delete(name);
		return false;
	}

	contains(name) {
		return this.tokens.has(name);
	}
}

class MockElement {
	constructor({ hidden = false, dataset = {}, classes = [] } = {}) {
		this._disabled = false;
		this.attributes = new Map();
		this.children = [];
		this.classList = new ClassListStub(classes);
		this.className = classes.join(' ');
		this.dataset = { ...dataset };
		this.focusCalls = [];
		this.focused = false;
		this.hidden = hidden;
		this.listeners = new Map();
		this.ownerDocument = null;
		this.selected = false;
		this.selectionRange = null;
		this.textContent = '';
	}

	get disabled() {
		return this._disabled;
	}

	set disabled(value) {
		const next = Boolean(value);
		this._disabled = next;
		if (next && this.ownerDocument && this.ownerDocument.activeElement === this) {
			this.ownerDocument.activeElement = this.ownerDocument.body;
		}
	}

	append(...nodes) {
		this.children.push(...nodes);
	}

	replaceChildren(...nodes) {
		this.children = [...nodes];
	}

	contains(node) {
		if (!node) return false;
		if (node === this) return true;
		return this.children.some((child) => child === node || (typeof child.contains === 'function' && child.contains(node)));
	}

	addEventListener(type, listener) {
		const list = this.listeners.get(type) ?? [];
		list.push(listener);
		this.listeners.set(type, list);
	}

	async dispatchEvent(event) {
		const list = this.listeners.get(event.type) ?? [];
		for (const listener of list) {
			await listener(event);
		}
	}

	setAttribute(name, value) {
		this.attributes.set(name, String(value));
	}

	getAttribute(name) {
		return this.attributes.get(name) ?? null;
	}

	focus(options) {
		this.focused = true;
		this.focusCalls.push(options ?? null);
		if (this.ownerDocument) {
			this.ownerDocument.activeElement = this;
		}
	}

	select() {
		this.selected = true;
	}

	setSelectionRange(start, end) {
		this.selectionRange = [start, end];
	}
}

class MockButtonElement extends MockElement {}

class MockInputElement extends MockElement {
	constructor(options = {}) {
		super(options);
		this.value = options.value ?? '';
	}
}

async function mountInstallGuide({
	userAgent,
	platform = '',
	maxTouchPoints = 0,
	userAgentData = undefined,
	standalone = false,
	clipboard = undefined,
	androidStoreUrl = ANDROID_STORE_URL
}) {
	const root = new MockElement({
		dataset: {
			restRoot: `${ORIGIN}/wp-json/clm-mobile/v1/`,
			appUrl: APP_URL,
			androidStoreUrl,
			serviceWorkerUrl: `${APP_URL}service-worker`,
			appVersion: '0.1.299'
		}
	});
	const appHeader = new MockElement();
	const message = new MockElement();
	message.textContent = 'Preparing the secure app…';
	const installPanel = new MockElement({
		dataset: {
			copySuccess: 'App address copied.',
			copySuccessIos: 'App address copied. Open Safari and paste it in the address bar.',
			copyFallback: 'Select and copy the app address below.',
			installDismissed: 'Installation was dismissed. You can still install the app from your browser menu below.',
			installComplete: 'App installed. Open the new Cong. Assistant icon to connect securely.'
		}
	});
	const installTitle = new MockElement();
	installTitle.setAttribute('tabindex', '-1');
	const installPromptActions = new MockElement({ hidden: true });
	const installPromptButton = new MockButtonElement();
	const installPromptStatus = new MockElement({ hidden: true });
	const installCopyActions = new MockElement({ hidden: true });
	const installCopyButton = new MockButtonElement({ classes: ['clm-install-btn', 'clm-install-btn--primary'] });
	const installCopyStatus = new MockElement({ hidden: true });
	const installCopyFallback = new MockElement({ hidden: true });
	const installUrlInput = new MockInputElement({ value: APP_URL });
	const installCompletePanel = new MockElement({ hidden: true });
	const installCompleteMessage = new MockElement();
	installPromptActions.append(installPromptButton);
	installCopyFallback.append(installUrlInput);
	installCopyActions.append(installCopyButton, installCopyStatus, installCopyFallback);
	installCompletePanel.append(installCompleteMessage);
	const installAndroidStoreLink = new MockElement();
	const installDesktopPromptFallback = new MockElement({ hidden: true });
	const installDesktopManualSteps = new MockElement({ hidden: false });
	const pairingPanel = new MockElement({ hidden: true });
	const connectedPanel = new MockElement({ hidden: true });

	const platforms = ['ios-safari', 'ios-other', 'android', 'desktop-chromium', 'desktop-other'];
	const intros = Object.fromEntries(
		platforms.map((key) => [
			key,
			new MockElement({
				hidden: key !== 'ios-safari',
				dataset: { clmInstallIntro: key }
			})
		])
	);
	const details = Object.fromEntries(
		platforms.map((key) => [
			key,
			new MockElement({
				hidden: key !== 'ios-safari',
				dataset: { clmInstallDetails: key }
			})
		])
	);

	const selectors = new Map([
		['.clm-participant-shell', root],
		['.clm-app-header', appHeader],
		['#clm-app-message', message],
		['#clm-install-panel', installPanel],
		['#clm-install-title', installTitle],
		['#clm-install-prompt-actions', installPromptActions],
		['#clm-install-prompt-btn', installPromptButton],
		['#clm-install-prompt-status', installPromptStatus],
		['#clm-install-copy-actions', installCopyActions],
		['#clm-install-copy-btn', installCopyButton],
		['#clm-install-copy-status', installCopyStatus],
		['#clm-install-copy-fallback', installCopyFallback],
		['#clm-install-url-input', installUrlInput],
		['#clm-install-complete-panel', installCompletePanel],
		['#clm-install-complete-message', installCompleteMessage],
		['#clm-install-android-store', installAndroidStoreLink],
		['#clm-install-desktop-prompt-fallback', installDesktopPromptFallback],
		['#clm-install-desktop-manual-steps', installDesktopManualSteps],
		['#clm-pairing-panel', pairingPanel],
		['#clm-connected-panel', connectedPanel]
	]);

	const windowListeners = new Map();
	const windowMock = {
		location: {
			href: APP_URL,
			origin: ORIGIN,
			protocol: 'https:',
			hash: '',
			reloads: 0,
			reload() {
				this.reloads += 1;
			}
		},
		displayModeListeners: [],
		navigator: {
			standalone,
			userAgent,
			platform,
			maxTouchPoints,
			...(userAgentData ? { userAgentData } : {}),
			...(clipboard ? { clipboard } : {})
		},
		matchMedia(query) {
			return {
				matches: query === '(display-mode: standalone)' && standalone,
				addEventListener(type, listener) {
					if (query === '(display-mode: standalone)' && type === 'change') windowMock.displayModeListeners.push(listener);
				}
			};
		},
		addEventListener(type, listener) {
			const list = windowListeners.get(type) ?? [];
			list.push(listener);
			windowListeners.set(type, list);
		},
		async dispatchEvent(event) {
			const list = windowListeners.get(event.type) ?? [];
			for (const listener of list) {
				await listener(event);
			}
		}
	};

	const body = new MockElement();
	const documentMock = {
		activeElement: body,
		body,
		visibilityState: 'visible',
		documentElement: {
			setAttribute() {}
		},
		querySelector(selector) {
			return selectors.get(selector) ?? null;
		},
		querySelectorAll(selector) {
			if (selector === '[data-clm-install-intro]') return Object.values(intros);
			if (selector === '[data-clm-install-details]') return Object.values(details);
			return [];
		},
		addEventListener() {},
		createElement() {
			const node = new MockElement();
			node.ownerDocument = documentMock;
			return node;
		}
	};
	body.ownerDocument = documentMock;
	for (const element of selectors.values()) {
		element.ownerDocument = documentMock;
	}
	for (const element of Object.values(intros)) {
		element.ownerDocument = documentMock;
	}
	for (const element of Object.values(details)) {
		element.ownerDocument = documentMock;
	}

	const globalsToPatch = {
		window: windowMock,
		document: documentMock,
		navigator: windowMock.navigator,
		HTMLElement: MockElement,
		HTMLButtonElement: MockButtonElement,
		HTMLInputElement: MockInputElement,
		HTMLFormElement: class MockFormElement extends MockElement {}
	};
	const previousGlobals = new Map();
	for (const [name, value] of Object.entries(globalsToPatch)) {
		previousGlobals.set(name, Object.getOwnPropertyDescriptor(globalThis, name) ?? null);
		Object.defineProperty(globalThis, name, {
			configurable: true,
			value,
			writable: true
		});
	}

	const temporaryDirectory = await mkdtemp(join(tmpdir(), 'clm-install-guide-'));
	await Promise.all([
		copyFile(
			new URL('../assets/participant-web-app.mjs', import.meta.url),
			join(temporaryDirectory, 'participant-web-app.mjs')
		),
		copyFile(
			new URL('../assets/participant-web-core-v1.mjs', import.meta.url),
			join(temporaryDirectory, 'core')
		),
		writeFile(join(temporaryDirectory, 'package.json'), '{"type":"module"}\n', 'utf8')
	]);

	const moduleExports = await import(pathToFileURL(
		join(temporaryDirectory, 'participant-web-app.mjs')
	).href);
	// Let start() resolve its microtask queue.
	await new Promise((resolve) => setTimeout(resolve, 10));

	return {
		documentMock,
		moduleExports,
		windowMock,
		elements: {
			root,
			message,
			installPanel,
			installTitle,
			installPromptActions,
			installPromptButton,
			installPromptStatus,
			installCopyActions,
			installCopyButton,
			installCopyStatus,
			installCopyFallback,
			installUrlInput,
			installCompletePanel,
			installCompleteMessage,
			installAndroidStoreLink,
			installDesktopPromptFallback,
			installDesktopManualSteps,
			pairingPanel,
			intros,
			details
		},
		async close() {
			await rm(temporaryDirectory, { force: true, recursive: true });
			for (const [name, descriptor] of previousGlobals) {
				if (descriptor === null) {
					delete globalThis[name];
				} else {
					Object.defineProperty(globalThis, name, descriptor);
				}
			}
		}
	};
}

test('classifyInstallPlatform distinguishes all five install states accurately', async () => {
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1',
		platform: 'iPhone',
		maxTouchPoints: 5
	});
	try {
		const { classifyInstallPlatform } = harness.moduleExports;

		// 1. iOS Safari (iPhone + iPad desktop mode)
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1',
				'iPhone',
				5
			),
			'ios-safari'
		);
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15',
				'MacIntel',
				5
			),
			'ios-safari'
		);

		// 2. iOS non-Safari browsers & in-app webviews
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/123.0.6312.52 Mobile/15E148 Safari/604.1',
				'iPhone',
				5
			),
			'ios-other'
		);
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/124.0 Mobile/15E148 Safari/605.1.15',
				'iPhone',
				5
			),
			'ios-other'
		);
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS;FBAV/455.0]',
				'iPhone',
				5
			),
			'ios-other'
		);
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148',
				'iPhone',
				5
			),
			'ios-other'
		);

		for (const mark of ['OPT/4.5.0', 'Ddg/17.4']) {
			assert.equal(
				classifyInstallPlatform(
					`Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1 ${mark}`,
					'iPhone',
					5
				),
				'ios-other'
			);
		}

		// 3. Android phone & Android tablet in desktop mode
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Mobile Safari/537.36',
				'Linux armv81',
				5
			),
			'android'
		);
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
				'Linux x86_64',
				5
			),
			'android'
		);

		// 4. Desktop Chromium (Chrome, Edge, ChromeOS)
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
				'Win32',
				0
			),
			'desktop-chromium'
		);
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36 Edg/123.0.0.0',
				'MacIntel',
				0
			),
			'desktop-chromium'
		);
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
				'Linux x86_64',
				5
			),
			'desktop-chromium'
		);

		// 5. Other desktop browsers (Firefox, desktop Safari)
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:124.0) Gecko/20100101 Firefox/124.0',
				'Win32',
				0
			),
			'desktop-other'
		);
		assert.equal(
			classifyInstallPlatform(
				'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Safari/605.1.15',
				'MacIntel',
				0
			),
			'desktop-other'
		);
	} finally {
		await harness.close();
	}
});

test('iOS Safari clears #clm-app-message and shows only Safari Home Screen steps', async () => {
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1',
		platform: 'iPhone',
		maxTouchPoints: 5
	});
	try {
		const { elements } = harness;
		assert.equal(elements.installPanel.hidden, false);
		assert.equal(elements.installPanel.dataset.installPlatform, 'ios-safari');
		assert.equal(elements.message.hidden, true, 'top status banner must be hidden during install gate');
		assert.equal(elements.message.textContent, '', 'top status banner must not repeat install directive');
		assert.equal(elements.intros['ios-safari'].hidden, false);
		assert.equal(elements.details['ios-safari'].hidden, false);
		assert.equal(elements.intros['ios-other'].hidden, true);
		assert.equal(elements.details['ios-other'].hidden, true);
		assert.equal(elements.details.android.hidden, true);
		assert.equal(elements.installCopyActions.hidden, false);
		assert.equal(elements.installCopyButton.classList.contains('clm-install-btn--secondary'), true);
		assert.equal(elements.installPromptActions.hidden, true);
	} finally {
		await harness.close();
	}
});

test('an Android phone is sent to the Android app and is never offered the web app install', async () => {
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Mobile Safari/537.36',
		platform: 'Android',
		maxTouchPoints: 5
	});
	try {
		const { elements, windowMock } = harness;
		assert.equal(elements.installPanel.dataset.installPlatform, 'android');
		assert.equal(elements.message.hidden, true);
		assert.equal(elements.intros.android.hidden, false);
		assert.equal(elements.details.android.hidden, false);
		assert.equal(elements.details['desktop-chromium'].hidden, true);
		assert.equal(elements.installAndroidStoreLink.getAttribute('href'), ANDROID_STORE_URL);

		// Chrome's own install banner is held back and no button replaces it:
		// a code made for an Android phone works only in the Android app.
		let prevented = false;
		await windowMock.dispatchEvent({
			type: 'beforeinstallprompt',
			preventDefault() {
				prevented = true;
			},
			async prompt() {},
			userChoice: Promise.resolve({ outcome: 'accepted' })
		});
		assert.equal(prevented, true);
		assert.equal(elements.installPromptActions.hidden, true);
		assert.equal(elements.details.android.hidden, false);
	} finally {
		await harness.close();
	}
});

test('a touch-screen Linux laptop gets the computer steps besides the Android ones', async () => {
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
		platform: 'Linux x86_64',
		maxTouchPoints: 10
	});
	try {
		const { elements, windowMock } = harness;
		assert.equal(elements.details.android.hidden, false);
		assert.equal(elements.details['desktop-chromium'].hidden, false);
		assert.equal(elements.details['desktop-other'].hidden, true);
		await windowMock.dispatchEvent({ type: 'beforeinstallprompt', preventDefault() {}, async prompt() {}, userChoice: Promise.resolve({ outcome: 'dismissed' }) });
		assert.equal(elements.installPromptActions.hidden, false);
	} finally {
		await harness.close();
	}
});

test('the page starts again when the browser moves it into the new app window', async () => {
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
		platform: 'Win32',
		maxTouchPoints: 0
	});
	try {
		const { windowMock } = harness;
		assert.equal(windowMock.displayModeListeners.length, 1);
		windowMock.displayModeListeners[0]({ matches: false });
		assert.equal(windowMock.location.reloads, 0);
		windowMock.displayModeListeners[0]({ matches: true });
		assert.equal(windowMock.location.reloads, 1);
	} finally {
		await harness.close();
	}
});

test('desktop Chromium triggers install acceptance cleanly when beforeinstallprompt is accepted', async () => {
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
		platform: 'Win32',
		maxTouchPoints: 0
	});
	try {
		const { elements, windowMock } = harness;
		assert.equal(elements.installPanel.dataset.installPlatform, 'desktop-chromium');
		assert.equal(elements.details['desktop-chromium'].hidden, false);
		assert.equal(elements.installDesktopManualSteps.hidden, false);

		await windowMock.dispatchEvent({
			type: 'beforeinstallprompt',
			preventDefault() {},
			async prompt() {},
			userChoice: Promise.resolve({ outcome: 'accepted' })
		});
		assert.equal(elements.installPromptActions.hidden, false);
		assert.equal(elements.installDesktopPromptFallback.hidden, false);
		assert.equal(elements.installDesktopManualSteps.hidden, true);

		// Accepted is not installed yet: the steps stay until the browser says it is.
		await elements.installPromptButton.dispatchEvent({ type: 'click' });
		assert.equal(elements.installCompletePanel.hidden, true);
		assert.match(elements.installPromptStatus.textContent, /^Installing/);
		assert.equal(elements.installPromptActions.hidden, true);
		assert.equal(elements.installDesktopManualSteps.hidden, false);

		await windowMock.dispatchEvent({ type: 'appinstalled' });
		assert.equal(elements.installCompletePanel.hidden, false);
		assert.equal(elements.installPromptStatus.hidden, true);
		assert.equal(elements.details['desktop-chromium'].hidden, true);
	} finally {
		await harness.close();
	}
});

test('iOS non-Safari copies canonical app URL via clipboard API and announces confirmation', async () => {
	const copied = [];
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/123.0.6312.52 Mobile/15E148 Safari/604.1',
		platform: 'iPhone',
		maxTouchPoints: 5,
		clipboard: {
			async writeText(text) {
				copied.push(text);
			}
		}
	});
	try {
		const { elements } = harness;
		assert.equal(elements.installPanel.dataset.installPlatform, 'ios-other');
		assert.equal(elements.message.hidden, true);
		assert.equal(elements.intros['ios-other'].hidden, false);
		assert.equal(elements.details['ios-other'].hidden, false);
		assert.equal(elements.installCopyActions.hidden, false);
		assert.equal(elements.installCopyButton.classList.contains('clm-install-btn--primary'), true);

		await elements.installCopyButton.dispatchEvent({ type: 'click' });
		assert.deepEqual(copied, [APP_URL]);
		assert.equal(elements.installCopyFallback.hidden, true);
		assert.equal(elements.installCopyStatus.hidden, false);
		assert.match(elements.installCopyStatus.textContent, /Safari/i);
	} finally {
		await harness.close();
	}
});

test('iOS non-Safari falls back to selectable read-only input when clipboard write fails or is unavailable', async () => {
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS;FBAV/455.0]',
		platform: 'iPhone',
		maxTouchPoints: 5,
		clipboard: {
			async writeText() {
				throw new Error('Clipboard permission denied');
			}
		}
	});
	try {
		const { elements } = harness;
		assert.equal(elements.installPanel.dataset.installPlatform, 'ios-other');
		assert.equal(elements.installCopyFallback.hidden, true);

		await elements.installCopyButton.dispatchEvent({ type: 'click' });
		assert.equal(elements.installCopyFallback.hidden, false);
		assert.equal(elements.installUrlInput.value, APP_URL);
		assert.equal(elements.installUrlInput.focused, true);
		assert.equal(elements.installUrlInput.selected, true);
		assert.deepEqual(elements.installUrlInput.selectionRange, [0, APP_URL.length]);
		assert.equal(elements.installCopyStatus.hidden, false);
		assert.match(elements.installCopyStatus.textContent, /copy/i);
	} finally {
		await harness.close();
	}
});

test('other desktop browsers show secondary copy utility without breaking fallback', async () => {
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:124.0) Gecko/20100101 Firefox/124.0',
		platform: 'Win32',
		maxTouchPoints: 0
	});
	try {
		const { elements } = harness;
		assert.equal(elements.installPanel.dataset.installPlatform, 'desktop-other');
		assert.equal(elements.details['desktop-other'].hidden, false);
		assert.equal(elements.installCopyActions.hidden, false);
		assert.equal(elements.installCopyButton.classList.contains('clm-install-btn--secondary'), true);

		// Clipboard unavailable: reveals selectable fallback input.
		await elements.installCopyButton.dispatchEvent({ type: 'click' });
		assert.equal(elements.installCopyFallback.hidden, false);
		assert.equal(elements.installUrlInput.value, APP_URL);
	} finally {
		await harness.close();
	}
});

test('install guide template and stylesheet keep live regions mounted and title focusable', async () => {
	const [template, stylesheet] = await Promise.all([
		readFile(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8'),
		readFile(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8')
	]);

	assert.match(template, /<h2 id="clm-install-title" tabindex="-1">/);
	assert.match(
		template,
		/<p id="clm-install-prompt-status" class="clm-install-status" role="status" aria-live="polite" aria-atomic="true" hidden><\/p>/
	);
	assert.match(
		template,
		/<p id="clm-install-copy-status" class="clm-install-status" role="status" aria-live="polite" aria-atomic="true" hidden><\/p>/
	);
	assert.match(
		template,
		/<p id="clm-install-complete-message" role="status" aria-live="polite" aria-atomic="true"><\/p>/
	);

	const hiddenRuleMatch = stylesheet.match(
		/\.clm-install-status\[hidden\],\s*\.clm-install-complete\[hidden\]\s*\{([^}]*)\}/
	);
	assert.ok(hiddenRuleMatch, 'expected visually-hidden rule for .clm-install-status[hidden] and .clm-install-complete[hidden]');
	const declarations = hiddenRuleMatch[1];
	assert.match(declarations, /display:\s*block\s*!important;/);
	assert.match(declarations, /width:\s*1px;/);
	assert.match(declarations, /height:\s*1px;/);
	assert.match(declarations, /overflow:\s*hidden;/);
	assert.match(declarations, /clip-path:\s*inset\(50%\);/);
	assert.match(declarations, /pointer-events:\s*none;/);
});

test('install prompt restores focus to #clm-install-title after acceptance, dismissal, and prompt errors', async () => {
	const scenarios = [
		{
			name: 'accepted',
			event: {
				type: 'beforeinstallprompt',
				preventDefault() {},
				async prompt() {},
				userChoice: Promise.resolve({ outcome: 'accepted' })
			},
			expectedStatus: /^Installing/
		},
		{
			name: 'dismissed',
			event: {
				type: 'beforeinstallprompt',
				preventDefault() {},
				async prompt() {},
				userChoice: Promise.resolve({ outcome: 'dismissed' })
			},
			expectedStatus: /dismissed/i
		},
		{
			name: 'prompt error',
			event: {
				type: 'beforeinstallprompt',
				preventDefault() {},
				async prompt() {
					throw new Error('Prompt rejected');
				},
				userChoice: Promise.resolve({ outcome: 'dismissed' })
			},
			expectedStatus: null
		}
	];

	for (const scenario of scenarios) {
		const harness = await mountInstallGuide({
			userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
			platform: 'Win32',
			maxTouchPoints: 0
		});
		try {
			const { documentMock, elements, windowMock } = harness;
			await windowMock.dispatchEvent(scenario.event);
			assert.equal(elements.installPromptActions.hidden, false, scenario.name);

			elements.installPromptButton.focus();
			assert.equal(documentMock.activeElement, elements.installPromptButton, scenario.name);

			await elements.installPromptButton.dispatchEvent({ type: 'click' });
			assert.equal(elements.installPromptActions.hidden, true, scenario.name);
			assert.equal(documentMock.activeElement, elements.installTitle, `${scenario.name}: focus should move to #clm-install-title`);
			assert.deepEqual(elements.installTitle.focusCalls.at(-1), { preventScroll: true }, scenario.name);
			assert.equal(elements.installTitle.getAttribute('tabindex'), '-1', scenario.name);
			if (scenario.expectedStatus) {
				assert.equal(elements.installPromptStatus.hidden, false, scenario.name);
				assert.match(elements.installPromptStatus.textContent, scenario.expectedStatus, scenario.name);
			}
		} finally {
			await harness.close();
		}
	}
});

test('appinstalled restores focus to #clm-install-title when prompt or copy actions held focus', async () => {
	// 1. appinstalled fires while #clm-install-prompt-btn is disabled mid-prompt.
	{
		const harness = await mountInstallGuide({
			userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
			platform: 'Win32',
			maxTouchPoints: 0
		});
		try {
			const { documentMock, elements, windowMock } = harness;
			let resolveChoice;
			const userChoice = new Promise((resolve) => {
				resolveChoice = resolve;
			});
			await windowMock.dispatchEvent({
				type: 'beforeinstallprompt',
				preventDefault() {},
				async prompt() {},
				userChoice
			});
			elements.installPromptButton.focus();
			const clickPromise = elements.installPromptButton.dispatchEvent({ type: 'click' });
			await Promise.resolve();
			assert.equal(elements.installPromptButton.disabled, true);
			assert.equal(documentMock.activeElement, documentMock.body);

			await windowMock.dispatchEvent({ type: 'appinstalled' });
			resolveChoice({ outcome: 'accepted' });
			await clickPromise;

			assert.equal(elements.installCompletePanel.hidden, false);
			assert.match(elements.installCompleteMessage.textContent, /App installed/);
			assert.equal(documentMock.activeElement, elements.installTitle);
			assert.deepEqual(elements.installTitle.focusCalls.at(-1), { preventScroll: true });
		} finally {
			await harness.close();
		}
	}

	// 2. appinstalled fires while #clm-install-copy-btn holds focus.
	{
		const harness = await mountInstallGuide({
			userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:124.0) Gecko/20100101 Firefox/124.0',
			platform: 'Win32',
			maxTouchPoints: 0
		});
		try {
			const { documentMock, elements, windowMock } = harness;
			assert.equal(elements.installCopyActions.hidden, false);
			elements.installCopyButton.focus();
			assert.equal(documentMock.activeElement, elements.installCopyButton);

			await windowMock.dispatchEvent({ type: 'appinstalled' });
			assert.equal(elements.installCopyActions.hidden, true);
			assert.equal(elements.installCopyStatus.hidden, true);
			assert.equal(elements.installCopyStatus.textContent, '');
			assert.equal(elements.installCompletePanel.hidden, false);
			assert.equal(documentMock.activeElement, elements.installTitle);
			assert.deepEqual(elements.installTitle.focusCalls.at(-1), { preventScroll: true });
		} finally {
			await harness.close();
		}
	}

	// 3. appinstalled does not steal focus when focus is elsewhere.
	{
		const harness = await mountInstallGuide({
			userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/123.0.0.0 Safari/537.36',
			platform: 'Win32',
			maxTouchPoints: 0
		});
		try {
			const { documentMock, elements, windowMock } = harness;
			const outsideElement = new MockElement();
			outsideElement.ownerDocument = documentMock;
			outsideElement.focus();

			await windowMock.dispatchEvent({
				type: 'beforeinstallprompt',
				preventDefault() {},
				async prompt() {},
				userChoice: Promise.resolve({ outcome: 'accepted' })
			});
			await windowMock.dispatchEvent({ type: 'appinstalled' });

			assert.equal(documentMock.activeElement, outsideElement);
			assert.equal(elements.installTitle.focusCalls.length, 0);
		} finally {
			await harness.close();
		}
	}
});

test('repeated copy clicks clear and rewrite #clm-install-copy-status for screen-reader re-announcement', async () => {
	const harness = await mountInstallGuide({
		userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/123.0.6312.52 Mobile/15E148 Safari/604.1',
		platform: 'iPhone',
		maxTouchPoints: 5,
		clipboard: {
			async writeText() {}
		}
	});
	try {
		const { elements } = harness;
		const writes = [];
		let currentText = '';
		Object.defineProperty(elements.installCopyStatus, 'textContent', {
			configurable: true,
			get() {
				return currentText;
			},
			set(value) {
				currentText = String(value);
				writes.push(currentText);
			}
		});

		await elements.installCopyButton.dispatchEvent({ type: 'click' });
		const expected = 'App address copied. Open Safari and paste it in the address bar.';
		assert.deepEqual(writes, [expected]);

		await elements.installCopyButton.dispatchEvent({ type: 'click' });
		await Promise.resolve();
		assert.deepEqual(writes, [expected, '', expected]);
		assert.equal(elements.installCopyStatus.hidden, false);
		assert.equal(elements.installCopyStatus.textContent, expected);
	} finally {
		await harness.close();
	}
});
