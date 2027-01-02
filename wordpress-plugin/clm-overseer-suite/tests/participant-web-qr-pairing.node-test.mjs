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
const phpCodes = JSON.parse(await readFile(new URL('./support/qr-codes-from-php.json', import.meta.url), 'utf8')).codes;
const coreSource = await readFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8');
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

/**
 * A photo of the code as a phone held at an angle sees it: a pinhole camera, 480x640, with the code
 * 300 pixels wide, tilted (degrees) about the two axes and turned in the picture.
 */
function photographQr(qr, { tiltX = 0, tiltY = 0, turn = 0, codeWidth = 300, width = 480, height = 640 } = {}) {
	const radians = (degrees) => (degrees * Math.PI) / 180;
	const distance = 3;
	const focal = codeWidth * distance;
	const inSpace = (x, y) => {
		const c = [Math.cos(radians(turn)), Math.cos(radians(tiltX)), Math.cos(radians(tiltY))];
		const s = [Math.sin(radians(turn)), Math.sin(radians(tiltX)), Math.sin(radians(tiltY))];
		const flatX = x * c[0] - y * s[0];
		const flatY = x * s[0] + y * c[0];
		const depth = flatY * s[1];
		return [flatX * c[2] + depth * s[2], flatY * c[1], depth * c[2] - flatX * s[2]];
	};
	const across = inSpace(1, 0);
	const down = inSpace(0, 1);
	const n = qr.size;
	const rgba = new Uint8ClampedArray(width * height * 4).fill(255);
	const shade = (px, py) => {
		const u = (px - width / 2) / focal;
		const v = (py - height / 2) / focal;
		const a = across[0] - u * across[2];
		const b = down[0] - u * down[2];
		const c = across[1] - v * across[2];
		const d = down[1] - v * down[2];
		const det = a * d - b * c;
		const x = Math.floor((((u * d - b * v) * distance) / det + 0.5) * n);
		const y = Math.floor((((a * v - c * u) * distance) / det + 0.5) * n);
		if (x >= 0 && y >= 0 && x < n && y < n) return qr.modules[y][x] === 1 ? 20 : 245;
		return x >= -4 && y >= -4 && x < n + 4 && y < n + 4 ? 245 : 190;
	};
	for (let y = 0; y < height; y++) {
		for (let x = 0; x < width; x++) {
			const value = (shade(x + 0.25, y + 0.25) + shade(x + 0.75, y + 0.25) + shade(x + 0.25, y + 0.75) + shade(x + 0.75, y + 0.75)) / 4;
			rgba.fill(value, (y * width + x) * 4, (y * width + x) * 4 + 3);
		}
	}
	return { rgba, width, height };
}

test('a phone held at an angle to the screen still reads the code', () => {
	const api = loadConnectLinkApi();
	for (const url of [fixture.link, fixture.combined.createdAdminLink.url]) {
		const qr = api.encodeQr(url);
		for (const tilt of [3, 5, 8, 12, 16, 20]) {
			for (const view of [{ tiltX: tilt }, { tiltX: -tilt }, { tiltY: tilt }, { tiltY: -tilt }, { tiltX: tilt * 0.7, tiltY: -tilt * 0.7, turn: 8 }]) {
				const { rgba, width, height } = photographQr(qr, view);
				assert.equal(decodeQrFromImageData(rgba, width, height), url, JSON.stringify(view));
			}
		}
	}
});

test('a code turned any way in the picture is read', () => {
	const qr = loadConnectLinkApi().encodeQr(fixture.link);
	for (let turn = 0; turn < 360; turn += 9) {
		const { rgba, width, height } = photographQr(qr, { turn, tiltX: 4 });
		assert.equal(decodeQrFromImageData(rgba, width, height), fixture.link, `turned ${turn} degrees`);
	}
});

test('codes drawn by another encoder are read, from the smallest to the largest', () => {
	assert.deepEqual(phpCodes.map((code) => `${code.version}-${code.level}`), ['7-M', '9-Q', '1-L', '15-H']);
	for (const code of phpCodes) {
		const modules = code.rows.map((row) => [...row].flatMap((digit) => [8, 4, 2, 1].map((bit) => (parseInt(digit, 16) & bit ? 1 : 0))).slice(0, code.size));
		const { rgba, width, height } = renderQrRgba({ size: code.size, modules }, { scale: 4 });
		assert.equal(decodeQrFromImageData(rgba, width, height), code.text, `${code.version}-${code.level}`);
	}
});

test('every error-correction entry adds up to its version’s codewords', () => {
	const table = vm.runInNewContext(/const QR_ECC_BLOCKS = (\[[\s\S]*?\n\]);/.exec(coreSource)[1]);
	const codewords = [0, 26, 44, 70, 100, 134, 172, 196, 242, 292, 346, 404, 466, 532, 581, 655];
	for (let version = 1; version <= 15; version++) {
		for (const [ecPerBlock, count1, data1, count2, data2] of table[version]) {
			assert.equal((count1 + count2) * ecPerBlock + count1 * data1 + count2 * data2, codewords[version], `version ${version}`);
		}
	}
});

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

	// Template includes the Scan pairing QR code button, scanner box, and site confirmation card.
	for (const id of [
		'clm-scan-qr-btn',
		'clm-qr-scanner',
		'clm-qr-video',
		'clm-qr-status',
		'clm-qr-cancel',
		'clm-pairing-confirm',
		'clm-pairing-confirm-title',
		'clm-pairing-confirm-help',
		'clm-pairing-confirm-host',
		'clm-pairing-confirm-btn',
		'clm-pairing-confirm-cancel'
	]) {
		assert.ok(template.includes(`id="${id}"`), `Missing #${id} in participant-web-app.php`);
	}

	// People are sent a code or a link, so the box for it comes first and scanning after it.
	assert.ok(template.indexOf('id="clm-pairing-form"') < template.indexOf('id="clm-scan-qr-btn"'));
	// VoiceOver reads what is being confirmed with the button, which gets the focus.
	assert.ok(template.includes('role="group" aria-labelledby="clm-pairing-confirm-title"'));
	assert.ok(template.includes('aria-describedby="clm-pairing-confirm-title clm-pairing-confirm-host clm-pairing-confirm-help"'));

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
		focus() { globalThis.document.activeElement = this; },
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
			appVersion: '0.1.351'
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
		scanActions: createElementStub(),
		qrScanner: createElementStub({ hidden: true }),
		qrVideo: createElementStub(),
		qrStatus: createElementStub(),
		qrCancel: createElementStub(),
		pairingConfirm: createElementStub({ hidden: true }),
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
		['#clm-qr-scan-actions', els.scanActions],
		['#clm-qr-scanner', els.qrScanner],
		['#clm-qr-video', els.qrVideo],
		['#clm-qr-status', els.qrStatus],
		['#clm-qr-cancel', els.qrCancel],
		['#clm-pairing-confirm', els.pairingConfirm],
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
		assert.equal(els.pairingForm.hidden, true, 'Connect securely would skip the confirmation');
		assert.equal(els.scanActions.hidden, true);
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

});

/** Wait until [done], at most about a second. */
async function until(done) {
	for (let i = 0; i < 60 && !done(); i++) await new Promise((resolve) => setTimeout(resolve, 15));
}

function pasteInto(els, text) {
	return els.pairingCode.dispatchEvent({
		type: 'paste',
		preventDefault() {},
		clipboardData: { getData: () => text }
	});
}

// An administrator's link is made for an Android phone with a screen lock, and WordPress refuses it here.
test('an administrator’s link is refused in the web app and its code is never sent', async () => {
	const harness = await mountPairingApp();
	try {
		const { els, fetchCalls } = harness;
		const refused = 'This connect link is for an administrator’s Android phone. For an iPhone or iPad, ask for a connection code.';
		await pasteInto(els, fixture.combined.createdAdminLink.url);
		assert.equal(els.message.textContent, refused);
		assert.equal(els.pairingConfirm.hidden, true);
		assert.equal(els.pairingCode.value, '');

		// Typed, or put in the box without a paste event: the same answer.
		els.message.textContent = '';
		els.pairingCode.value = fixture.combined.createdAdminLink.url;
		await els.pairingForm.dispatchEvent({ type: 'submit', preventDefault() {} });
		await new Promise((resolve) => setTimeout(resolve, 40));
		assert.equal(els.message.textContent, refused);
		assert.equal(els.pairingConfirm.hidden, true);
		assert.equal(fetchCalls.length, 0);
	} finally {
		await harness.close();
	}
});

test('while the device connects, Confirm and Cancel do nothing, and a dead link goes back to the code box', async () => {
	let answer;
	const answered = new Promise((resolve) => { answer = resolve; });
	const harness = await mountPairingApp({ fetchImpl: () => answered });
	try {
		const { els, fetchCalls } = harness;
		const pairCalls = () => fetchCalls.filter((call) => call.url.endsWith('/pair')).length;
		await pasteInto(els, fixture.link);
		const controls = [els.scanQrBtn, els.pairingConfirmBtn, els.pairingConfirmCancel];
		await els.pairingConfirmBtn.dispatchEvent({ type: 'click' });
		assert.deepEqual(controls.map((control) => control.disabled), [true, true, true]);
		await els.pairingConfirmBtn.dispatchEvent({ type: 'click' });
		await els.pairingConfirmCancel.dispatchEvent({ type: 'click' });
		await until(() => pairCalls() > 0);
		await new Promise((resolve) => setTimeout(resolve, 60));
		assert.equal(pairCalls(), 1);
		assert.equal(els.message.textContent, 'Connecting securely…');
		assert.equal(els.pairingConfirm.hidden, false);

		answer({ ok: false, status: 401, headers: { get: () => 'application/json' }, json: async () => ({ code: 'clm_invalid_pairing', message: 'The pairing code is invalid or expired.' }) });
		await until(() => !els.pairingConfirmBtn.disabled);
		assert.deepEqual(controls.map((control) => control.disabled), [false, false, false]);
		assert.equal(els.pairingConfirm.hidden, true);
		assert.equal(els.pairingForm.hidden, false);
		assert.equal(els.message.textContent, 'The pairing code is invalid or expired.');

		// Cancel works again once nothing is under way.
		await pasteInto(els, fixture.link);
		assert.equal(els.pairingConfirm.hidden, false);
		await els.pairingConfirmCancel.dispatchEvent({ type: 'click' });
		assert.equal(els.message.textContent, 'Connection cancelled.');
		assert.equal(els.pairingConfirm.hidden, true);
		assert.equal(els.pairingForm.hidden, false);
	} finally {
		await harness.close();
	}
});

/** Scan [text] with the phone's own detector and return the page's elements. */
async function scanned(text, check) {
	let stopped = 0;
	class Detector {
		static async getSupportedFormats() { return ['qr_code']; }
		async detect() { return [{ rawValue: text }]; }
	}
	const harness = await mountPairingApp({
		barcodeDetector: Detector,
		mediaDevices: { getUserMedia: async () => ({ getTracks: () => [{ stop() { stopped += 1; } }] }) }
	});
	try {
		harness.els.qrVideo.readyState = 4;
		await harness.els.scanQrBtn.dispatchEvent({ type: 'click' });
		await new Promise((resolve) => setTimeout(resolve, 60));
		check({ ...harness, stopped });
	} finally {
		await harness.close();
	}
}

test('a scanned code this web app can’t use says what to ask for, and the camera stops', async () => {
	// The square WordPress shows with a one-time code for an Android phone (Mobile.php's payload).
	const payload = { version: 2, server: fixture.server, pairingCode: fixture.code, mode: 'participant', clientType: 'android' };
	for (const [text, expected] of [
		[JSON.stringify(payload), 'This QR code works only in the Android app. For an iPhone or iPad, ask for a connection code.'],
		[JSON.stringify({ ...payload, server: 'https://other.example/wp-json/clm-mobile/v1' }), 'This QR code is for a different website and cannot be used here.'],
		[fixture.combined.createdAdminLink.url, 'This QR code is for an administrator’s Android phone. For an iPhone or iPad, ask for a connection code.']
	]) {
		await scanned(text, ({ els, fetchCalls, stopped }) => {
			assert.equal(els.message.textContent, expected);
			assert.equal(stopped, 1);
			assert.equal(els.qrScanner.hidden, true);
			assert.equal(els.pairingConfirm.hidden, true);
			assert.equal(els.pairingForm.hidden, false);
			assert.equal(fetchCalls.length, 0);
		});
	}
	// Somebody else's code: the camera stays on, and only the camera is shown.
	await scanned('https://example.org/menu', ({ els, stopped }) => {
		assert.match(els.qrStatus.textContent, /^That is not a pairing QR code\./);
		assert.equal(stopped, 0);
		assert.equal(els.qrScanner.hidden, false);
		assert.equal(els.pairingForm.hidden, true);
		assert.equal(els.scanActions.hidden, true);
	});
});

test('Cancel while the phone asks about the camera stays cancelled, whatever the answer', async () => {
	for (const allowed of [true, false]) {
		let answer;
		let stopped = 0;
		const harness = await mountPairingApp({
			mediaDevices: { getUserMedia: () => new Promise((resolve, reject) => { answer = allowed ? resolve : reject; }) }
		});
		try {
			const { els } = harness;
			els.scanQrBtn.dispatchEvent({ type: 'click' });
			assert.equal(els.qrScanner.hidden, false);
			await els.qrCancel.dispatchEvent({ type: 'click' });
			answer(allowed
				? { getTracks: () => [{ stop() { stopped += 1; } }] }
				: Object.assign(new Error('Permission denied'), { name: 'NotAllowedError' }));
			await new Promise((resolve) => setTimeout(resolve, 20));
			assert.equal(stopped, allowed ? 1 : 0);
			assert.equal(els.qrScanner.hidden, true);
			assert.equal(els.pairingForm.hidden, false);
			assert.equal(els.message.textContent, '');
		} finally {
			await harness.close();
		}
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
	const rendered = renderQrRgba(api.encodeQr(fixture.link), { scale: 5, margin: 4 });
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
		assert.equal(deniedHarness.els.pairingForm.hidden, false);
		assert.match(deniedHarness.els.message.textContent, /The camera isn’t allowed/);
	} finally {
		await deniedHarness.close();
	}

	const unsupportedHarness = await mountPairingApp({ mediaDevices: undefined });
	try {
		await unsupportedHarness.els.scanQrBtn.dispatchEvent({ type: 'click' });
		await new Promise((r) => setTimeout(r, 20));
		assert.equal(unsupportedHarness.els.qrScanner.hidden, true);
		assert.match(unsupportedHarness.els.message.textContent, /The camera can’t be used here/);
	} finally {
		await unsupportedHarness.close();
	}
});

