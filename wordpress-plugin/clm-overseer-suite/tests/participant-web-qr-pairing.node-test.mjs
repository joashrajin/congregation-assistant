// Node-native tests for unified connect-link URL parsing, local QR decoding,
// and the participant web app QR scanner + site confirmation flow.
import assert from 'node:assert/strict';
import { copyFile, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import vm from 'node:vm';
import {
	decodeQrFromImageData,
	parseConnectLinkUrl
} from '../assets/participant-web-core-v1.mjs';

const FIXTURE_PATH = new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url);
const CONNECT_SCRIPT_PATH = new URL('../assets/connect-link.js', import.meta.url);
const APP_SCRIPT_PATH = new URL('../assets/participant-web-app.mjs', import.meta.url);
const APP_TEMPLATE_PATH = new URL('../templates/participant-web-app.php', import.meta.url);

const fixture = JSON.parse(await readFile(FIXTURE_PATH, 'utf8'));
const connectScriptSource = await readFile(CONNECT_SCRIPT_PATH, 'utf8');

function loadConnectLinkApi() {
	const sandbox = { URL };
	vm.runInNewContext(connectScriptSource, sandbox, { filename: 'connect-link.js' });
	return sandbox.ClmConnectLink;
}

function renderQrRgba(qr, { scale = 6, margin = 4, rotate = 0, flipModules = [] } = {}) {
	const n = qr.size;
	const mods = qr.modules.map((row) => row.slice());
	for (const [x, y] of flipModules) {
		mods[y][x] ^= 1;
	}
	const dim = (n + margin * 2) * scale;
	const rgba = new Uint8ClampedArray(dim * dim * 4);
	rgba.fill(255);
	for (let y = 0; y < n; y++) {
		for (let x = 0; x < n; x++) {
			let rx = x;
			let ry = y;
			if (rotate === 90) {
				rx = n - 1 - y;
				ry = x;
			} else if (rotate === 180) {
				rx = n - 1 - x;
				ry = n - 1 - y;
			} else if (rotate === 270) {
				rx = y;
				ry = n - 1 - x;
			}
			const dark = mods[y][x] === 1;
			const v = dark ? 14 : 250;
			for (let dy = 0; dy < scale; dy++) {
				for (let dx = 0; dx < scale; dx++) {
					const px = (rx + margin) * scale + dx;
					const py = (ry + margin) * scale + dy;
					const idx = (py * dim + px) * 4;
					rgba[idx] = v;
					rgba[idx + 1] = v;
					rgba[idx + 2] = v;
					rgba[idx + 3] = 255;
				}
			}
		}
	}
	return { rgba, width: dim, height: dim };
}

test('parseConnectLinkUrl validates same-origin publisher and administrator connect links', () => {
	const origin = 'https://example.test';
	const restPath = '/wp-json/clm-mobile/v1';

	const pub = parseConnectLinkUrl(fixture.link, origin, restPath);
	assert.deepEqual(pub, {
		status: 'valid',
		code: fixture.code,
		host: 'example.test',
		restPath,
		admin: false
	});

	const admin = parseConnectLinkUrl(fixture.combined.createdAdminLink.url, origin, restPath);
	assert.deepEqual(admin, {
		status: 'valid',
		code: fixture.combined.adminCode,
		host: 'example.test',
		restPath,
		admin: true
	});

	// Connect link pasted inside a larger message is extracted cleanly.
	const pastedMessage = `Here is your connection link:\n${fixture.link}\nOpen it in the app.`;
	assert.deepEqual(parseConnectLinkUrl(pastedMessage, origin, restPath), pub);

	// Wrong host is flagged as wrong-site.
	const wrongHost = fixture.link.replace('https://example.test', 'https://other.example');
	assert.deepEqual(parseConnectLinkUrl(wrongHost, origin, restPath), {
		status: 'wrong-site',
		host: 'other.example',
		restPath
	});

	// Same host with a different REST path is flagged as wrong-site.
	const wrongRest = fixture.link.replace(encodeURIComponent(restPath), encodeURIComponent('/sub/wp-json/clm-mobile/v1'));
	assert.deepEqual(parseConnectLinkUrl(wrongRest, origin, restPath), {
		status: 'wrong-site',
		host: 'example.test',
		restPath: '/sub/wp-json/clm-mobile/v1'
	});

	// Tampered mode marker, bad code, or plain 12-char web code return null.
	assert.equal(parseConnectLinkUrl(fixture.combined.createdAdminLink.url.replace('m=a', 'm=x'), origin, restPath), null);
	assert.equal(parseConnectLinkUrl('https://example.test/clm/connect/#c=short&r=%2Fwp-json%2Fclm-mobile%2Fv1', origin, restPath), null);
	assert.equal(parseConnectLinkUrl('ABCD-EFGH-JKLM', origin, restPath), null);
});

test('decodeQrFromImageData decodes connect-link QR codes across rotations and corrects bit errors', () => {
	const api = loadConnectLinkApi();
	const links = [fixture.link, fixture.combined.createdAdminLink.url];

	for (const url of links) {
		const qr = api.encodeQr(url);
		for (const rotate of [0, 90, 180, 270]) {
			const { rgba, width, height } = renderQrRgba(qr, {
				scale: 5,
				margin: 4,
				rotate,
				flipModules: [
					[14, 14],
					[18, 22],
					[22, 16]
				]
			});
			assert.equal(
				decodeQrFromImageData(rgba, width, height),
				url,
				`Failed to decode ${url.includes('m=a') ? 'admin' : 'publisher'} QR at ${rotate}deg`
			);
		}
	}

	// Non-QR blank image returns null without throwing.
	const blank = new Uint8ClampedArray(120 * 120 * 4).fill(255);
	assert.equal(decodeQrFromImageData(blank, 120, 120), null);
});

test('participant-web-app.php and participant-web-app.mjs expose QR scanner, site confirmation, and zero external dependencies', async () => {
	const template = await readFile(APP_TEMPLATE_PATH, 'utf8');
	const appSource = await readFile(APP_SCRIPT_PATH, 'utf8');

	// Template includes primary Scan pairing QR code button, scanner box, and site confirmation card.
	for (const id of [
		'clm-scan-qr-btn',
		'clm-qr-scanner',
		'clm-qr-video',
		'clm-qr-status',
		'clm-qr-cancel',
		'clm-pairing-confirm',
		'clm-pairing-confirm-title',
		'clm-pairing-confirm-host',
		'clm-pairing-confirm-btn',
		'clm-pairing-confirm-cancel'
	]) {
		assert.ok(template.includes(`id="${id}"`), `Missing #${id} in participant-web-app.php`);
	}

	// Primary button appears before the manual code form in #clm-pairing-panel.
	assert.ok(
		template.indexOf('id="clm-scan-qr-btn"') < template.indexOf('id="clm-pairing-form"'),
		'Scan pairing QR code button should precede the manual code form'
	);

	// Script wires BarcodeDetector, local canvas decoder fallback, camera teardown, and site confirmation.
	assert.ok(appSource.includes('parseConnectLinkUrl'));
	assert.ok(appSource.includes('decodeQrFromImageData'));
	assert.ok(appSource.includes('BarcodeDetector'));
	assert.ok(appSource.includes('getUserMedia'));
	assert.ok(appSource.includes('stopQrScanner'));
	assert.ok(appSource.includes('NotAllowedError'));
	assert.ok(appSource.includes('pagehide'));
	assert.ok(appSource.includes('visibilitychange'));
	// No external CDN URLs or third-party script references.
	assert.ok(!/https?:\/\/[^\s"'`]+(?:cdn|unpkg|jsdelivr|googleapis)/i.test(appSource));
});

function createElementStub({ hidden = false, dataset = {}, value = '' } = {}) {
	const listeners = new Map();
	const attributes = new Map();
	const classes = new Set();
	return {
		hidden,
		dataset: { ...dataset },
		value,
		textContent: '',
		disabled: false,
		srcObject: null,
		videoWidth: 0,
		videoHeight: 0,
		readyState: 0,
		elements: { namedItem: () => null },
		classList: {
			add(...n) { for (const x of n) classes.add(x); },
			remove(...n) { for (const x of n) classes.delete(x); },
			toggle(x, f) { if (f === undefined ? !classes.has(x) : f) classes.add(x); else classes.delete(x); },
			contains(x) { return classes.has(x); }
		},
		setAttribute(k, v) { attributes.set(k, String(v)); },
		getAttribute(k) { return attributes.get(k) ?? null; },
		addEventListener(type, fn) {
			const list = listeners.get(type) ?? [];
			list.push(fn);
			listeners.set(type, list);
		},
		async dispatchEvent(event) {
			for (const fn of listeners.get(event.type) ?? []) {
				await fn(event);
			}
		},
		focus() {},
		select() {},
		setSelectionRange() {},
		play() { return Promise.resolve(); },
		pause() {},
		append() {},
		replaceChildren() {},
		contains() { return false; }
	};
}

function createFakeIndexedDb() {
	const stores = new Map();
	return {
		open() {
			const req = { result: null, onupgradeneeded: null, onsuccess: null, onerror: null };
			queueMicrotask(() => {
				const db = {
					close() {},
					objectStoreNames: { contains: (n) => stores.has(n) },
					createObjectStore: (n) => { stores.set(n, new Map()); },
					transaction(name) {
						const map = stores.get(name) ?? new Map();
						stores.set(name, map);
						const tx = {
							oncomplete: null,
							onerror: null,
							onabort: null,
							objectStore() {
								return {
									get(k) {
										const r = { result: map.get(k), onsuccess: null, onerror: null };
										queueMicrotask(() => r.onsuccess && r.onsuccess());
										return r;
									},
									put(v, k) {
										map.set(k, v);
										queueMicrotask(() => tx.oncomplete && tx.oncomplete());
									},
									delete(k) {
										map.delete(k);
										queueMicrotask(() => tx.oncomplete && tx.oncomplete());
									}
								};
							}
						};
						return tx;
					}
				};
				req.result = db;
				if (req.onupgradeneeded) req.onupgradeneeded();
				if (req.onsuccess) req.onsuccess();
			});
			return req;
		}
	};
}

async function mountPairingApp({
	mediaDevices = undefined,
	barcodeDetector = undefined,
	canvasImageData = null,
	fetchImpl = null
} = {}) {
	const ORIGIN = 'https://example.test';
	const APP_URL = `${ORIGIN}/clm/app/`;
	const root = createElementStub({
		dataset: {
			restRoot: `${ORIGIN}/wp-json/clm-mobile/v1/`,
			appUrl: APP_URL,
			serviceWorkerUrl: `${APP_URL}service-worker`,
			appVersion: '0.1.352'
		}
	});
	const els = {
		root,
		message: createElementStub(),
		installPanel: createElementStub({ hidden: true }),
		pairingPanel: createElementStub({ hidden: true }),
		pairingForm: createElementStub(),
		pairingCode: createElementStub(),
		pairingButton: createElementStub(),
		scanQrBtn: createElementStub(),
		qrScanner: createElementStub({ hidden: true }),
		qrVideo: createElementStub(),
		qrStatus: createElementStub(),
		qrCancel: createElementStub(),
		pairingConfirm: createElementStub({ hidden: true }),
		pairingConfirmTitle: createElementStub(),
		pairingConfirmHost: createElementStub(),
		pairingConfirmBtn: createElementStub(),
		pairingConfirmCancel: createElementStub(),
		connectedPanel: createElementStub({ hidden: true }),
		adminPanel: createElementStub({ hidden: true }),
		appHeader: createElementStub(),
		announcer: createElementStub()
	};
	const formElements = [els.pairingCode, els.pairingButton];
	formElements.namedItem = (name) => (name === 'pairingCode' ? els.pairingCode : null);
	els.pairingForm.elements = formElements;
	const selectors = new Map([
		['.clm-participant-shell', els.root],
		['.clm-app-header', els.appHeader],
		['#clm-app-message', els.message],
		['#clm-install-panel', els.installPanel],
		['#clm-pairing-panel', els.pairingPanel],
		['#clm-pairing-form', els.pairingForm],
		['#clm-pairing-code', els.pairingCode],
		['#clm-pairing-submit', els.pairingButton],
		['#clm-scan-qr-btn', els.scanQrBtn],
		['#clm-qr-scanner', els.qrScanner],
		['#clm-qr-video', els.qrVideo],
		['#clm-qr-status', els.qrStatus],
		['#clm-qr-cancel', els.qrCancel],
		['#clm-pairing-confirm', els.pairingConfirm],
		['#clm-pairing-confirm-title', els.pairingConfirmTitle],
		['#clm-pairing-confirm-host', els.pairingConfirmHost],
		['#clm-pairing-confirm-btn', els.pairingConfirmBtn],
		['#clm-pairing-confirm-cancel', els.pairingConfirmCancel],
		['#clm-connected-panel', els.connectedPanel],
		['#clm-admin-panel', els.adminPanel],
		['#clm-app-announcer', els.announcer]
	]);

	const windowListeners = new Map();
	const docListeners = new Map();
	const rafTimers = [];
	const fakeIdb = createFakeIndexedDb();
	const windowMock = {
		isSecureContext: true,
		location: { href: APP_URL, origin: ORIGIN, protocol: 'https:', hash: '', reload() {} },
		crypto: globalThis.crypto,
		indexedDB: fakeIdb,
		setTimeout: (cb, ms = 0) => {
			const id = setTimeout(cb, Math.min(ms, 10));
			rafTimers.push(id);
			return id;
		},
		clearTimeout: (id) => clearTimeout(id),
		navigator: {
			standalone: true,
			userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) Safari/604.1',
			platform: 'iPhone',
			maxTouchPoints: 5,
			...(mediaDevices !== undefined ? { mediaDevices } : {})
		},
		matchMedia: (q) => ({ matches: q === '(display-mode: standalone)', addEventListener() {} }),
		addEventListener(type, fn) {
			const list = windowListeners.get(type) ?? [];
			list.push(fn);
			windowListeners.set(type, list);
		},
		...(barcodeDetector ? { BarcodeDetector: barcodeDetector } : {})
	};
	const documentMock = {
		visibilityState: 'visible',
		documentElement: { setAttribute() {} },
		querySelector: (sel) => selectors.get(sel) ?? null,
		querySelectorAll: () => [],
		addEventListener(type, fn) {
			const list = docListeners.get(type) ?? [];
			list.push(fn);
			docListeners.set(type, list);
		},
		createElement(tag) {
			if (tag === 'canvas') {
				return {
					width: 0,
					height: 0,
					getContext() {
						return {
							drawImage() {},
							getImageData() {
								return canvasImageData
									? { data: canvasImageData.rgba, width: canvasImageData.width, height: canvasImageData.height }
									: { data: new Uint8ClampedArray(16), width: 2, height: 2 };
							}
						};
					}
				};
			}
			return createElementStub();
		}
	};

	const fetchCalls = [];
	const fakeFetch = async (url, init = {}) => {
		fetchCalls.push({ url: String(url), init });
		if (fetchImpl) return fetchImpl(String(url), init);
		return {
			ok: false,
			status: 401,
			headers: { get: () => 'application/json' },
			json: async () => ({ code: 'invalid_pairing', message: 'Invalid code' })
		};
	};

	const globalsToPatch = {
		isSecureContext: true,
		window: windowMock,
		document: documentMock,
		navigator: windowMock.navigator,
		indexedDB: fakeIdb,
		fetch: fakeFetch,
		requestAnimationFrame: (cb) => {
			const id = setTimeout(() => cb(Date.now()), 5);
			rafTimers.push(id);
			return id;
		},
		cancelAnimationFrame: (id) => clearTimeout(id),
		HTMLElement: Object,
		HTMLButtonElement: Object,
		HTMLInputElement: Object,
		HTMLFormElement: Object,
		HTMLVideoElement: Object,
		...(barcodeDetector ? { BarcodeDetector: barcodeDetector } : {})
	};
	const previousGlobals = new Map();
	for (const [k, v] of Object.entries(globalsToPatch)) {
		previousGlobals.set(k, Object.getOwnPropertyDescriptor(globalThis, k) ?? null);
		Object.defineProperty(globalThis, k, { configurable: true, writable: true, value: v });
	}

	const dir = await mkdtemp(join(tmpdir(), 'clm-qr-pairing-'));
	await Promise.all([
		copyFile(APP_SCRIPT_PATH, join(dir, 'participant-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(dir, 'core')),
		writeFile(join(dir, 'package.json'), '{"type":"module"}\n', 'utf8')
	]);

	await import(pathToFileURL(join(dir, 'participant-web-app.mjs')).href);
	await new Promise((r) => setTimeout(r, 30));

	return {
		els,
		fetchCalls,
		async close() {
			for (const id of rafTimers) clearTimeout(id);
			for (const [k, desc] of previousGlobals.entries()) {
				if (desc) Object.defineProperty(globalThis, k, desc);
				else delete globalThis[k];
			}
			await rm(dir, { recursive: true, force: true });
		}
	};
}

test('pasting a same-origin connect link shows site confirmation and pairs with the right mode; wrong-site links are rejected', async () => {
	const harness = await mountPairingApp();
	try {
		const { els, fetchCalls } = harness;
		assert.equal(els.pairingPanel.hidden, false);

		// Wrong-site connect link is rejected with no /pair request.
		const wrongLink = fixture.link.replace('https://example.test', 'https://other.example');
		await els.pairingCode.dispatchEvent({
			type: 'paste',
			preventDefault() {},
			clipboardData: { getData: () => wrongLink }
		});
		assert.equal(els.pairingConfirm.hidden, true);
		assert.match(els.message.textContent, /different website/i);
		assert.equal(fetchCalls.length, 0);

		// Valid publisher connect link shows confirmation card and pairs in participant mode after confirmation.
		await els.pairingCode.dispatchEvent({
			type: 'paste',
			preventDefault() {},
			clipboardData: { getData: () => fixture.link }
		});
		assert.equal(els.pairingConfirm.hidden, false);
		assert.equal(els.pairingConfirmHost.textContent, 'Connects to example.test');
		assert.equal(els.pairingConfirmTitle.textContent, 'Participant connection');
		assert.equal(fetchCalls.length, 0, 'Must not pair before user confirms');

		await els.pairingConfirmBtn.dispatchEvent({ type: 'click' });
		for (let i = 0; i < 20 && !fetchCalls.some((c) => c.url.endsWith('/pair')); i++) {
			await new Promise((r) => setTimeout(r, 15));
		}
		assert.ok(fetchCalls.some((c) => c.url.endsWith('/pair')), `Expected /pair fetch, message=${els.message.textContent}`);
		const pubBody = JSON.parse(fetchCalls.find((c) => c.url.endsWith('/pair')).init.body);
		assert.equal(pubBody.pairingCode, fixture.code);
		assert.equal(pubBody.mode, 'participant');
	} finally {
		await harness.close();
	}

	// Valid administrator connect link (&m=a) shows admin confirmation and pairs in admin mode first.
	const adminHarness = await mountPairingApp();
	try {
		const { els, fetchCalls } = adminHarness;
		await els.pairingCode.dispatchEvent({
			type: 'paste',
			preventDefault() {},
			clipboardData: { getData: () => fixture.combined.createdAdminLink.url }
		});
		assert.equal(els.pairingConfirm.hidden, false);
		assert.equal(els.pairingConfirmTitle.textContent, 'Administrator connection');
		assert.equal(els.pairingConfirmHost.textContent, 'Connects to example.test');
		await els.pairingConfirmBtn.dispatchEvent({ type: 'click' });
		for (let i = 0; i < 20 && !fetchCalls.some((c) => c.url.endsWith('/pair')); i++) {
			await new Promise((r) => setTimeout(r, 15));
		}
		const adminPairCall = fetchCalls.find((c) => c.url.endsWith('/pair'));
		assert.ok(adminPairCall, `Expected admin /pair fetch, message=${els.message.textContent}`);
		const adminBody = JSON.parse(adminPairCall.init.body);
		assert.equal(adminBody.pairingCode, fixture.combined.adminCode);
		assert.equal(adminBody.mode, 'admin');
	} finally {
		await adminHarness.close();
	}
});

test('QR scanner uses BarcodeDetector when available, stops tracks, and opens site confirmation', async () => {
	let tracksStopped = 0;
	class FakeBarcodeDetector {
		static async getSupportedFormats() { return ['qr_code']; }
		async detect() { return [{ rawValue: fixture.link }]; }
	}
	const harness = await mountPairingApp({
		barcodeDetector: FakeBarcodeDetector,
		mediaDevices: {
			async getUserMedia() {
				return {
					getTracks: () => [{ stop() { tracksStopped += 1; } }]
				};
			}
		}
	});
	try {
		const { els } = harness;
		els.qrVideo.readyState = 4;
		els.qrVideo.videoWidth = 320;
		els.qrVideo.videoHeight = 320;
		await els.scanQrBtn.dispatchEvent({ type: 'click' });
		await new Promise((r) => setTimeout(r, 40));
		assert.equal(tracksStopped, 1, 'Camera track must be stopped immediately after decoding');
		assert.equal(els.qrScanner.hidden, true);
		assert.equal(els.pairingConfirm.hidden, false);
		assert.equal(els.pairingConfirmHost.textContent, 'Connects to example.test');
	} finally {
		await harness.close();
	}
});

test('QR scanner falls back to local canvas decodeQrFromImageData when BarcodeDetector is absent', async () => {
	const api = loadConnectLinkApi();
	const rendered = renderQrRgba(api.encodeQr(fixture.combined.createdAdminLink.url), { scale: 5, margin: 4 });
	let tracksStopped = 0;
	const harness = await mountPairingApp({
		barcodeDetector: undefined,
		canvasImageData: rendered,
		mediaDevices: {
			async getUserMedia() {
				return {
					getTracks: () => [{ stop() { tracksStopped += 1; } }]
				};
			}
		}
	});
	try {
		const { els } = harness;
		els.qrVideo.readyState = 4;
		els.qrVideo.videoWidth = rendered.width;
		els.qrVideo.videoHeight = rendered.height;
		await els.scanQrBtn.dispatchEvent({ type: 'click' });
		await new Promise((r) => setTimeout(r, 60));
		assert.equal(tracksStopped, 1, 'Camera track must be stopped after canvas fallback decode');
		assert.equal(els.qrScanner.hidden, true);
		assert.equal(els.pairingConfirm.hidden, false);
		assert.equal(els.pairingConfirmTitle.textContent, 'Administrator connection');
		assert.equal(els.pairingConfirmHost.textContent, 'Connects to example.test');
	} finally {
		await harness.close();
	}
});

test('QR scanner handles camera permission denial and unsupported browsers with plain messages', async () => {
	const deniedHarness = await mountPairingApp({
		mediaDevices: {
			async getUserMedia() {
				const err = new Error('Permission denied');
				err.name = 'NotAllowedError';
				throw err;
			}
		}
	});
	try {
		await deniedHarness.els.scanQrBtn.dispatchEvent({ type: 'click' });
		await new Promise((r) => setTimeout(r, 20));
		assert.equal(deniedHarness.els.qrScanner.hidden, true);
		assert.match(deniedHarness.els.message.textContent, /Camera access was denied/i);
	} finally {
		await deniedHarness.close();
	}

	const unsupportedHarness = await mountPairingApp({ mediaDevices: undefined });
	try {
		await unsupportedHarness.els.scanQrBtn.dispatchEvent({ type: 'click' });
		await new Promise((r) => setTimeout(r, 20));
		assert.equal(unsupportedHarness.els.qrScanner.hidden, true);
		assert.match(unsupportedHarness.els.message.textContent, /Camera scanning is not available/i);
	} finally {
		await unsupportedHarness.close();
	}
});

