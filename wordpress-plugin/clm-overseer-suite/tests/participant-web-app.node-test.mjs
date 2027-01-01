// Node-native browser harness; the filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFileSync } from 'node:fs';
import {
	copyFile,
	mkdtemp,
	rm,
	writeFile
} from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { performance } from 'node:perf_hooks';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { formatOfflineBytes, shouldFallbackToOffline } from '../assets/participant-web-core-v1.mjs';

const origin = 'https://example.test';
const pairingCode = 'A'.repeat(43);
// The pairing answer for a browser too old to send Sec-Fetch-Site, shared with Mobile.php.
const oldBrowserRefusal = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-web-pairing-codes-v1.json', import.meta.url),
	'utf8'
)).oldBrowserRefusal;
// The territory servant contract shared with the plugin and Android.
const territoryFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-territory-servant-v1.json', import.meta.url),
	'utf8'
));

test('extensionless module and service-worker URLs retain the exact app scope', () => {
	const appUrl = new URL(`${origin}/wordpress/clm/app/`);
	const scriptUrl = new URL(`${origin}/wordpress/clm/app/app`);
	const legacyScriptUrl = new URL(`${origin}/wordpress/clm/app/app.js?ver=0.1.63`);
	const coreUrl = new URL('./core', scriptUrl);
	const workerUrl = new URL(`${origin}/wordpress/clm/app/service-worker`);

	assert.equal(coreUrl.href, `${origin}/wordpress/clm/app/core`);
	assert.equal(new URL('./core', legacyScriptUrl).href, `${origin}/wordpress/clm/app/core`);
	assert.equal(new URL('./', workerUrl).pathname, appUrl.pathname);
	assert.equal(workerUrl.pathname.startsWith(appUrl.pathname), true);
});

class TestElement {
	constructor() {
		this.attributes = new Map();
		this.children = [];
		this.className = '';
		this.dataset = {};
		this.disabled = false;
		this.focused = false;
		this.hidden = false;
		this.listeners = new Map();
		this.textContent = '';
	}

	append(...nodes) {
		// Words with spans in them are one line of text, as textContent is in a real page.
		if (nodes.some((node) => typeof node === 'string')) {
			this.textContent += nodes.map((node) => (typeof node === 'string' ? node : node.textContent)).join('');
			return;
		}
		this.children.push(...nodes);
	}

	replaceChildren(...nodes) {
		this.children = [...nodes];
	}

	prepend(...nodes) {
		this.children = [...nodes, ...this.children.filter((child) => !nodes.includes(child))];
	}

	addEventListener(type, listener) {
		this.listeners.set(type, listener);
	}

	dispatchEvent(event) {
		this.listeners.get(event.type)?.(event);
	}

	setAttribute(name, value) {
		this.attributes.set(name, String(value));
	}

	getAttribute(name) {
		return this.attributes.get(name) ?? null;
	}

	focus() {
		this.focused = true;
	}
}

class TestButtonElement extends TestElement {}

/** The line under the page's title: its words, whether in the element itself or in spans in it. */
class TestSubtitleElement extends TestElement {
	#own = '';

	get textContent() {
		return this.children.length > 0 ? this.children.map((child) => child.textContent).join('') : this.#own;
	}

	set textContent(text) {
		this.children = [];
		// TestElement's constructor sets it before this class has its fields.
		if (#own in this) this.#own = text;
	}
}

class TestInputElement extends TestElement {
	constructor(value = '') {
		super();
		this.value = value;
	}
}

class TestFormElement extends TestElement {
	constructor(input) {
		super();
		this.elements = [input];
		this.elements.namedItem = (name) => name === 'pairingCode' ? input : null;
	}
}

function createIndexedDb(initialValue, { transformPut = null } = {}) {
	const storesByDb = new Map();
	const primaryDb = 'clm-participant-web-v1';
	const primaryStore = 'state';
	const primaryKey = 'connection';

	function ensureStore(dbName, storeName) {
		let dbStores = storesByDb.get(dbName);
		if (!dbStores) {
			dbStores = new Map();
			storesByDb.set(dbName, dbStores);
		}
		if (!dbStores.has(storeName)) {
			dbStores.set(storeName, new Map());
		}
		return dbStores.get(storeName);
	}

	if (initialValue !== undefined) {
		ensureStore(primaryDb, primaryStore).set(primaryKey, initialValue);
	}

	function database(dbName) {
		let dbStores = storesByDb.get(dbName);
		if (!dbStores) {
			dbStores = new Map();
			storesByDb.set(dbName, dbStores);
		}
		return {
			close() {},
			createObjectStore(name) {
				ensureStore(dbName, name);
			},
			objectStoreNames: {
				contains(name) {
					return dbStores.has(name);
				}
			},
			transaction(storeNames) {
				const names = Array.isArray(storeNames) ? storeNames : [storeNames];
				for (const name of names) ensureStore(dbName, name);
				let completeScheduled = false;
				const transaction = {
					onabort: null,
					oncomplete: null,
					onerror: null,
					objectStore(name = names[0]) {
						const records = ensureStore(dbName, name);
						const finish = () => {
							if (completeScheduled) return;
							completeScheduled = true;
							queueMicrotask(() => {
								queueMicrotask(() => transaction.oncomplete?.());
							});
						};
						return {
							clear() {
								records.clear();
								finish();
							},
							delete(key = primaryKey) {
								records.delete(key);
								finish();
							},
							get(key = primaryKey) {
								const request = {
									result: undefined,
									onsuccess: null,
									onerror: null
								};
								queueMicrotask(() => {
									request.result = records.get(key);
									request.onsuccess?.();
									finish();
								});
								return request;
							},
							getAllKeys() {
								const request = {
									result: [],
									onsuccess: null,
									onerror: null
								};
								queueMicrotask(() => {
									request.result = [...records.keys()];
									request.onsuccess?.();
									finish();
								});
								return request;
							},
							put(value, key = primaryKey) {
								const prev = records.get(key);
								const next = typeof transformPut === 'function'
									? transformPut(value, prev)
									: value;
								records.set(key, next);
								finish();
							}
						};
					}
				};
				return transaction;
			}
		};
	}

	return {
		open(dbName = primaryDb) {
			const existed = storesByDb.has(dbName);
			const request = {
				result: null,
				onblocked: null,
				onerror: null,
				onsuccess: null,
				onupgradeneeded: null
			};
			queueMicrotask(() => {
				request.result = database(dbName);
				if (!existed) request.onupgradeneeded?.();
				request.onsuccess?.();
			});
			return request;
		},
		storedValue() {
			return storesByDb.get(primaryDb)?.get(primaryStore)?.get(primaryKey);
		},
		setStoredValue(value) {
			ensureStore(primaryDb, primaryStore).set(primaryKey, value);
		},
		dumpStore(dbName, storeName) {
			return new Map(storesByDb.get(dbName)?.get(storeName) ?? []);
		}
	};
}

async function waitFor(predicate, description) {
	const deadline = performance.now() + 20_000;
	// Late in this file the whole process can stand still for longer than that on a busy machine
	// (one page after another fills its memory): it then looks some more before it gives up.
	let looksLeft = 200;
	while (!predicate()) {
		looksLeft -= 1;
		if (performance.now() >= deadline && looksLeft <= 0) {
			throw new Error(`Timed out waiting for ${description}.`);
		}
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

test('waitFor uses a monotonic clock when the application clock jumps', async () => {
	const originalDateNow = Date.now;
	const actualNow = originalDateNow();
	let syntheticCalls = 0;
	let ready = false;
	const timer = setTimeout(() => {
		ready = true;
	}, 20);

	try {
		Date.now = () => actualNow + (++syntheticCalls * 10_000);
		await waitFor(() => ready, 'the monotonic-clock regression fixture');
		assert.equal(syntheticCalls, 0);
	} finally {
		clearTimeout(timer);
		Date.now = originalDateNow;
	}
});

function assertRecoveryTombstone(record, reason) {
	assert.deepEqual(Object.keys(record).sort(), [
		'origin',
		'recoveryCreatedAt',
		'recoveryId',
		'recoveryReason',
		'schema',
		'state'
	]);
	assert.equal(record.schema, 1);
	assert.equal(record.state, 'recovery-required');
	assert.equal(record.origin, origin);
	assert.equal(record.recoveryReason, reason);
	assert.match(record.recoveryId, /^[A-Za-z0-9_-]{24}$/);
	assert.equal(new Date(record.recoveryCreatedAt).toISOString(), record.recoveryCreatedAt);
	assert.equal(
		Object.values(record).some((value) => value instanceof CryptoKey),
		false
	);
	assert.doesNotMatch(JSON.stringify(record), /accessToken|refreshToken|privateKey|storageKey|sessionEnvelope/);
}

function recoveryTombstone(reason, recoveryId = 'R'.repeat(24)) {
	return {
		schema: 1,
		state: 'recovery-required',
		origin,
		recoveryReason: reason,
		recoveryCreatedAt: '2030-01-10T08:30:00.000Z',
		recoveryId
	};
}

function pairingSession() {
	return {
		deviceId: 'paired-device',
		mode: 'participant',
		scopes: ['session:self', 'assignments:self'],
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00'
	};
}

function refreshedSession() {
	return {
		deviceId: 'new-device',
		mode: 'participant',
		scopes: ['session:self', 'assignments:self'],
		accessToken: 'E'.repeat(43),
		accessExpiresAt: '2030-01-11 09:00:00',
		refreshToken: 'F'.repeat(43),
		refreshExpiresAt: '2030-02-11 09:00:00'
	};
}

test('ships the exact participant/web pairing request and visible stale-app guidance', async () => {
	const input = new TestInputElement(pairingCode);
	const form = new TestFormElement(input);
	const message = new TestElement();
	const root = new TestElement();
	root.dataset = {
		appUrl: `${origin}/wordpress/clm/app/`,
		appVersion: '0.1.69',
		restRoot: `${origin}/wp-json/clm-mobile/v1/`,
		serviceWorkerUrl: `${origin}/wordpress/clm/app/service-worker`
	};
	const indexedDb = createIndexedDb();
	const fetchCalls = [];
	const serviceWorkerRegistrations = [];
	let pairingJournalWindow = null;
	const originalDateNow = Date.now;
	const elements = new Map([
		['.clm-participant-shell', root],
		['#clm-app-message', message],
		['#clm-pairing-form', form]
	]);
	const browserDocument = {
		addEventListener() {},
		createElement() {
			return new TestElement();
		},
		querySelector(selector) {
			return elements.get(selector) ?? null;
		},
		querySelectorAll() {
			return [];
		},
		visibilityState: 'visible'
	};
	const browserNavigator = {
		standalone: true,
		serviceWorker: {
			async register(url, options) {
				serviceWorkerRegistrations.push({ options, url: String(url) });
			}
		}
	};
	const browserWindow = {
		addEventListener() {},
		clearTimeout,
		confirm() {
			return false;
		},
		crypto: webcrypto,
		indexedDB: indexedDb,
		location: new URL(`${origin}/wordpress/clm/app/`),
		matchMedia() {
			return { matches: true };
		},
		navigator: browserNavigator,
		setTimeout
	};
	const previousGlobals = new Map();
	const globals = {
		crypto: webcrypto,
		document: browserDocument,
		fetch: async (url, options) => {
			fetchCalls.push({ options, url: String(url) });
			const provisional = indexedDb.storedValue();
			pairingJournalWindow = (
				provisional.enrollmentLeaseUntil -
				Date.parse(provisional.enrollmentStartedAt)
			);
			return new Response(JSON.stringify({
				code: 'clm_mobile_client_update_required',
				message: 'Update the Android app before pairing.'
			}), {
				headers: { 'Content-Type': 'application/json' },
				status: 426
			});
		},
		HTMLButtonElement: TestButtonElement,
		HTMLElement: TestElement,
		HTMLFormElement: TestFormElement,
		HTMLInputElement: TestInputElement,
		indexedDB: indexedDb,
		navigator: browserNavigator,
		window: browserWindow
	};

	for (const [name, value] of Object.entries(globals)) {
		previousGlobals.set(
			name,
			Object.prototype.hasOwnProperty.call(globalThis, name)
				? Object.getOwnPropertyDescriptor(globalThis, name)
				: null
		);
		Object.defineProperty(globalThis, name, {
			configurable: true,
			value,
			writable: true
		});
	}

	const temporaryDirectory = await mkdtemp(join(tmpdir(), 'clm-participant-web-'));
	try {
		await Promise.all([
			copyFile(
				new URL('../assets/participant-web-app.mjs', import.meta.url),
				join(temporaryDirectory, 'participant-web-app.mjs')
			),
			copyFile(
				new URL('../assets/participant-web-core-v1.mjs', import.meta.url),
				join(temporaryDirectory, 'core')
			),
			writeFile(
				join(temporaryDirectory, 'package.json'),
				'{"type":"module"}\n',
				'utf8'
			)
		]);

		await import(pathToFileURL(
			join(temporaryDirectory, 'participant-web-app.mjs')
		).href);
		await waitFor(
			() => message.textContent.includes('connection code from your administrator'),
			'the participant app to become ready'
		);

		assert.deepEqual(serviceWorkerRegistrations, [{
			options: {
				scope: '/wordpress/clm/app/',
				updateViaCache: 'none'
			},
			url: `${origin}/wordpress/clm/app/service-worker`
		}]);
		const shiftedNow = originalDateNow() + 2_000;
		Date.now = () => shiftedNow;
		form.dispatchEvent({
			preventDefault() {},
			type: 'submit'
		});
		await waitFor(
			() => message.textContent.includes('This web app is out of date.'),
			'the stale-app response to be displayed'
		);

		assert.equal(fetchCalls.length, 1);
		const [{ options, url }] = fetchCalls;
		assert.equal(url, `${origin}/wp-json/clm-mobile/v1/pair`);
		assert.equal(options.method, 'POST');
		assert.equal(options.credentials, 'omit');
		assert.equal(options.cache, 'no-store');
		assert.equal(options.redirect, 'error');
		assert.equal(options.referrerPolicy, 'no-referrer');
		assert.deepEqual(options.headers, { 'Content-Type': 'application/json' });
		assert.equal(pairingJournalWindow, 60_000);

		const body = JSON.parse(options.body);
		assert.deepEqual(Object.keys(body), [
			'pairingCode',
			'pairingVersion',
			'mode',
			'publicKey',
			'deviceName',
			'platform',
			'appVersion'
		]);
		assert.equal(body.pairingCode, pairingCode);
		assert.equal(body.pairingVersion, 2);
		assert.equal(body.mode, 'participant');
		assert.match(body.publicKey, /^[A-Za-z0-9+/]+={0,2}$/);
		assert.equal(Buffer.from(body.publicKey, 'base64').length, 91);
		assert.equal(body.deviceName, 'Participant web app');
		assert.equal(body.platform, 'web');
		assert.equal(body.appVersion, '0.1.69');

		assert.equal(
			message.textContent,
			'This web app is out of date. Close it completely and reopen it, or refresh this page, then try again.'
		);
		assert.equal(message.hidden, false);
		assert.equal(message.getAttribute('role'), 'alert');
		assert.equal(message.focused, true);
		assert.equal(indexedDb.storedValue(), undefined);
	} finally {
		Date.now = originalDateNow;
		await rm(temporaryDirectory, { force: true, recursive: true });
		for (const [name, descriptor] of previousGlobals) {
			if (descriptor === null) {
				delete globalThis[name];
			} else {
				Object.defineProperty(globalThis, name, descriptor);
			}
		}
	}
});

test('a malformed successful pairing response gives explicit server-device recovery guidance', async () => {
	const fetchCalls = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: undefined,
		fetchImpl: async (url, options) => {
			fetchCalls.push({ options, pathname: new URL(String(url)).pathname });
			return new Response(JSON.stringify({
				deviceId: 'possibly-created-device',
				mode: 'participant',
				scopes: ['session:self', 'assignments:self'],
				accessToken: 'malformed',
				accessExpiresAt: '2030-01-10 09:00:00',
				refreshToken: 'D'.repeat(43),
				refreshExpiresAt: '2030-02-10 09:00:00'
			}), {
				headers: { 'Content-Type': 'application/json' },
				status: 201
			});
		},
		ready: ({ message }) => message.textContent.includes(
			'connection code from your administrator'
		),
		readyDescription: 'the participant pairing form',
		temporaryPrefix: 'clm-participant-web-malformed-pair-'
	});
	try {
		harness.input.value = pairingCode;
		harness.form.dispatchEvent({
			preventDefault() {},
			type: 'submit'
		});
		await waitFor(
			() => harness.message.textContent.includes(
				'connection attempt may have reached WordPress'
			),
			'the possibly consumed pairing warning'
		);

		assert.equal(fetchCalls.length, 1, 'an invalid response cannot trigger unsigned cleanup');
		assert.match(fetchCalls[0].pathname, /\/pair$/);
		assertRecoveryTombstone(harness.indexedDb.storedValue(), 'pairing');
		assert.equal(harness.pairingPanel.hidden, false);
		assert.equal(harness.connectedPanel.hidden, true);
		assert.equal(harness.form.hidden, true);
		assert.equal(harness.recoveryPanel.hidden, false);
		assert.doesNotMatch(harness.message.textContent, /Invalid connection credentials/);
	} finally {
		await harness.close();
	}
});

test('pairing accepts only HTTP 201 before persisting returned credentials', async (t) => {
	for (const status of [200, 202, 299]) {
		await t.test(`HTTP ${status}`, async () => {
			let pairRequests = 0;
			const harness = await openStoredConnectionHarness({
				initialRecord: undefined,
				fetchImpl: async (url) => {
					const pathname = new URL(String(url)).pathname;
					assert.match(pathname, /\/pair$/);
					pairRequests += 1;
					return new Response(JSON.stringify(pairingSession()), {
						headers: { 'Content-Type': 'application/json' },
						status
					});
				},
				ready: ({ message }) => message.textContent.includes(
					'connection code from your administrator'
				),
				readyDescription: 'the participant pairing form',
				temporaryPrefix: `clm-participant-web-pair-status-${status}-`
			});
			try {
				harness.input.value = pairingCode;
				harness.form.dispatchEvent({
					preventDefault() {},
					type: 'submit'
				});
				await waitFor(
					() => harness.indexedDb.storedValue()?.recoveryReason === 'pairing',
					`the HTTP ${status} pairing recovery warning`
				);

				assert.equal(pairRequests, 1);
				assertRecoveryTombstone(harness.indexedDb.storedValue(), 'pairing');
				assert.equal(harness.form.hidden, true);
				assert.equal(harness.recoveryPanel.hidden, false);
			} finally {
				await harness.close();
			}
		});
	}
});

test('pairing settles only exact allowlisted WordPress 4xx rejections', async (t) => {
	await t.test('the exact invalid-pairing response is a definite rejection', async () => {
		const harness = await openStoredConnectionHarness({
			initialRecord: undefined,
			fetchImpl: async () => new Response(JSON.stringify({
				code: 'clm_invalid_pairing',
				message: 'The pairing code is invalid or expired.'
			}), {
				headers: { 'Content-Type': 'application/json' },
				status: 401
			}),
			ready: ({ message }) => message.textContent.includes(
				'connection code from your administrator'
			),
			readyDescription: 'the participant pairing form',
			temporaryPrefix: 'clm-participant-web-definite-pair-rejection-'
		});
		try {
			harness.input.value = pairingCode;
			harness.form.dispatchEvent({
				preventDefault() {},
				type: 'submit'
			});
			await waitFor(
				() => harness.message.textContent.includes(
					'pairing code is invalid or expired'
				),
				'the definite invalid-pairing response'
			);

			assert.equal(harness.indexedDb.storedValue(), undefined);
			assert.equal(harness.form.hidden, false);
			assert.equal(harness.recoveryPanel.hidden, true);
		} finally {
			await harness.close();
		}
	});

	await t.test('a browser too old to send fetch metadata is told to update, without an administrator retry', async () => {
		let pairRequests = 0;
		const harness = await openStoredConnectionHarness({
			initialRecord: undefined,
			fetchImpl: async () => {
				pairRequests += 1;
				return new Response(JSON.stringify({
					code: oldBrowserRefusal.code,
					message: oldBrowserRefusal.message
				}), {
					headers: { 'Content-Type': 'application/json' },
					status: oldBrowserRefusal.status
				});
			},
			ready: ({ message }) => message.textContent.includes(
				'connection code from your administrator'
			),
			readyDescription: 'the participant pairing form',
			temporaryPrefix: 'clm-participant-web-old-browser-pair-rejection-'
		});
		try {
			harness.input.value = pairingCode;
			harness.form.dispatchEvent({
				preventDefault() {},
				type: 'submit'
			});
			await waitFor(
				() => harness.message.textContent.includes(oldBrowserRefusal.message),
				'the old-browser refusal'
			);

			assert.equal(pairRequests, 1);
			assert.equal(harness.indexedDb.storedValue(), undefined);
			assert.equal(harness.form.hidden, false);
			assert.equal(harness.recoveryPanel.hidden, true);
		} finally {
			await harness.close();
		}
	});

	for (const [name, response] of [
		[
			'unknown proxy 4xx',
			() => new Response(JSON.stringify({
				code: 'proxy_denied',
				message: 'A proxy rejected the request.'
			}), {
				headers: { 'Content-Type': 'application/json' },
				status: 418
			})
		],
		[
			'malformed 403',
			() => new Response('', { status: 403 })
		]
	]) {
		await t.test(name, async () => {
			const harness = await openStoredConnectionHarness({
				initialRecord: undefined,
				fetchImpl: async () => response(),
				ready: ({ message }) => message.textContent.includes(
					'connection code from your administrator'
				),
				readyDescription: 'the participant pairing form',
				temporaryPrefix: 'clm-participant-web-unknown-pair-rejection-'
			});
			try {
				harness.input.value = pairingCode;
				harness.form.dispatchEvent({
					preventDefault() {},
					type: 'submit'
				});
				await waitFor(
					() => harness.indexedDb.storedValue()?.recoveryReason === 'pairing',
					'the uncertain 4xx pairing warning'
				);

				assertRecoveryTombstone(harness.indexedDb.storedValue(), 'pairing');
				assert.equal(harness.form.hidden, true);
				assert.equal(harness.recoveryPanel.hidden, false);
			} finally {
				await harness.close();
			}
		});
	}
});

test('an uncertain dispatched pairing outcome requires a server-device check', async (t) => {
	const cases = [
		[
			'network response lost',
			async () => {
				throw new TypeError('Load failed after dispatch.');
			}
		],
		[
			'redirect rejected',
			async () => {
				throw new TypeError('A redirect was rejected.');
			}
		],
		[
			'request timed out',
			async () => {
				const error = new Error('The request was aborted.');
				error.name = 'AbortError';
				throw error;
			}
		],
		[
			'server error',
			async () => new Response(JSON.stringify({
				code: 'clm_internal_error',
				message: 'The server could not finish pairing.'
			}), {
				headers: { 'Content-Type': 'application/json' },
				status: 503
			})
		]
	];

	for (const [name, pairResponse] of cases) {
		await t.test(name, async () => {
			const fetchCalls = [];
			const harness = await openStoredConnectionHarness({
				initialRecord: undefined,
				fetchImpl: async (url, options) => {
					fetchCalls.push({ options, pathname: new URL(String(url)).pathname });
					return pairResponse();
				},
				ready: ({ message }) => message.textContent.includes(
					'connection code from your administrator'
				),
				readyDescription: 'the participant pairing form',
				temporaryPrefix: 'clm-participant-web-uncertain-pair-'
			});
			try {
				harness.input.value = pairingCode;
				harness.form.dispatchEvent({
					preventDefault() {},
					type: 'submit'
				});
				await waitFor(
					() => harness.message.textContent.includes(
						'connection attempt may have reached WordPress'
					),
					'the uncertain pairing warning'
				);

				assert.deepEqual(fetchCalls.map(({ pathname }) => pathname), [
					'/wp-json/clm-mobile/v1/pair'
				]);
				assertRecoveryTombstone(harness.indexedDb.storedValue(), 'pairing');
				assert.equal(harness.pairingPanel.hidden, false);
				assert.equal(harness.connectedPanel.hidden, true);
				assert.equal(harness.form.hidden, true);
				assert.equal(harness.recoveryPanel.hidden, false);
				assert.doesNotMatch(
					harness.message.textContent,
					/Load failed|redirect was rejected|could not finish pairing/
				);
			} finally {
				await harness.close();
			}
		});
	}
});

test('a pairing tombstone survives reload and requires explicit Reset before another code', async () => {
	let fetchCount = 0;
	const first = await openStoredConnectionHarness({
		initialRecord: undefined,
		fetchImpl: async () => {
			fetchCount += 1;
			throw new TypeError('The pairing response was lost.');
		},
		ready: ({ message }) => message.textContent.includes(
			'connection code from your administrator'
		),
		readyDescription: 'the participant pairing form',
		temporaryPrefix: 'clm-participant-web-pair-reload-first-'
	});
	const sharedIndexedDb = first.indexedDb;
	try {
		first.input.value = pairingCode;
		first.form.dispatchEvent({
			preventDefault() {},
			type: 'submit'
		});
		await waitFor(
			() => sharedIndexedDb.storedValue()?.state === 'recovery-required',
			'the pairing recovery tombstone'
		);
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'pairing');
	} finally {
		await first.close();
	}

	const second = await openStoredConnectionHarness({
		initialRecord: undefined,
		sharedIndexedDb,
		fetchImpl: async () => {
			fetchCount += 1;
			throw new Error('A recovery barrier must block another pairing request.');
		},
		ready: ({ message }) => message.textContent.includes(
			'connection attempt may have reached WordPress'
		),
		readyDescription: 'the durable pairing recovery warning',
		temporaryPrefix: 'clm-participant-web-pair-reload-second-'
	});
	try {
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'pairing');
		assert.equal(second.form.hidden, true);
		assert.equal(second.recoveryPanel.hidden, false);

		second.input.value = pairingCode;
		second.form.dispatchEvent({
			preventDefault() {},
			type: 'submit'
		});
		await settle();
		assert.equal(fetchCount, 1);
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'pairing');

		second.resetButton.dispatchEvent({ type: 'click' });
		second.confirmDialog('Reset saved connection');
		await waitFor(
			() => sharedIndexedDb.storedValue() === undefined,
			'the explicit recovery acknowledgement'
		);
		assert.equal(second.form.hidden, false);
	} finally {
		await second.close();
	}
});

test('pairing recovery cannot overwrite a newer provisional enrollment', async () => {
	const fetchCalls = [];
	const replacement = await provisionalRecord({
		enrollmentOwner: 'B'.repeat(24)
	});
	const session = {
		deviceId: 'possibly-active-device',
		mode: 'participant',
		scopes: ['session:self', 'assignments:self'],
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00'
	};
	const harness = await openStoredConnectionHarness({
		initialRecord: undefined,
		fetchImpl: async (url, options, indexedDb) => {
			const pathname = new URL(String(url)).pathname;
			fetchCalls.push({ options, pathname });
			if (pathname.endsWith('/pair')) {
				indexedDb.setStoredValue(replacement);
				return new Response(JSON.stringify(session), {
					headers: { 'Content-Type': 'application/json' },
					status: 201
				});
			}
			if (pathname.endsWith('/disconnect')) {
				return new Response(JSON.stringify({
					code: 'clm_internal_error',
					message: 'Disconnect failed.'
				}), {
					headers: { 'Content-Type': 'application/json' },
					status: 500
				});
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ message }) => message.textContent.includes(
			'connection code from your administrator'
		),
		readyDescription: 'the participant pairing form',
		temporaryPrefix: 'clm-participant-web-failed-pair-cleanup-'
	});
	try {
		harness.input.value = pairingCode;
		harness.form.dispatchEvent({
			preventDefault() {},
			type: 'submit'
		});
		await waitFor(
			() => harness.message.textContent.includes(
				'recovery warning could not be saved'
			),
			'the pairing recovery ownership warning'
		);

		assert.deepEqual(fetchCalls.map(({ pathname }) => pathname), [
			'/wp-json/clm-mobile/v1/pair'
		]);
		assert.equal(harness.indexedDb.storedValue(), replacement);
		assert.equal(harness.pairingPanel.hidden, false);
		assert.equal(harness.connectedPanel.hidden, true);
		assert.doesNotMatch(harness.message.textContent, /connection changed while/);
	} finally {
		await harness.close();
	}
});

test('post-pair cleanup requires both HTTP 200 and the exact disconnect confirmation', async (t) => {
	const cases = [
		[
			'extra field at HTTP 200',
			200,
			{ success: true, extra: 'an upstream response must not clear local recovery' }
		],
		['exact body at HTTP 201', 201, { success: true }],
		['exact body at HTTP 202', 202, { success: true }],
		['exact body at HTTP 299', 299, { success: true }]
	];

	for (const [name, disconnectStatus, disconnectBody] of cases) {
		await t.test(name, async () => {
			const fetchCalls = [];
			const session = {
				...pairingSession(),
				deviceId: 'possibly-active-device'
			};
			const harness = await openStoredConnectionHarness({
				initialRecord: undefined,
				transformStoredPut(value) {
					if (value?.state !== 'connected' || !value.sessionEnvelope?.ciphertext) {
						return value;
					}
					const ciphertext = value.sessionEnvelope.ciphertext;
					return {
						...value,
						sessionEnvelope: {
							...value.sessionEnvelope,
							ciphertext: `${ciphertext.slice(0, -1)}${ciphertext.endsWith('A') ? 'B' : 'A'}`
						}
					};
				},
				fetchImpl: async (url) => {
					const pathname = new URL(String(url)).pathname;
					fetchCalls.push(pathname);
					if (pathname.endsWith('/pair')) {
						return new Response(JSON.stringify(session), {
							headers: { 'Content-Type': 'application/json' },
							status: 201
						});
					}
					if (pathname.endsWith('/disconnect')) {
						return new Response(JSON.stringify(disconnectBody), {
							headers: { 'Content-Type': 'application/json' },
							status: disconnectStatus
						});
					}
					throw new Error(`Unexpected participant web request: ${pathname}`);
				},
				ready: ({ message }) => message.textContent.includes(
					'connection code from your administrator'
				),
				readyDescription: 'the participant pairing form',
				temporaryPrefix: `clm-participant-web-pair-cleanup-${disconnectStatus}-`
			});
			try {
				harness.input.value = pairingCode;
				harness.form.dispatchEvent({
					preventDefault() {},
					type: 'submit'
				});
				await waitFor(
					() => (
						harness.indexedDb.storedValue()?.recoveryReason === 'pairing' &&
						harness.message.textContent.includes('connection attempt may have reached WordPress')
					),
					'the retained post-pair recovery warning'
				);

				assert.deepEqual(fetchCalls, [
					'/wp-json/clm-mobile/v1/pair',
					'/wp-json/clm-mobile/v1/disconnect'
				]);
				assertRecoveryTombstone(harness.indexedDb.storedValue(), 'pairing');
				assert.equal(harness.form.hidden, true);
				assert.equal(harness.recoveryPanel.hidden, false);
			} finally {
				await harness.close();
			}
		});
	}
});

function unusableConnectedRecord() {
	return {
		schema: 0,
		state: 'connected',
		origin,
		deviceId: 'legacy-device',
		publicKeySpki: 'legacy-public-key',
		sessionEnvelope: {
			iv: 'legacy-iv',
			ciphertext: 'legacy-ciphertext'
		},
		sessionVersion: 1,
		refreshStartedAt: null,
		refreshOwner: null,
		refreshLeaseUntil: 0,
		connectionOwner: 'legacy-owner',
		enrollmentStartedAt: null,
		enrollmentOwner: null,
		enrollmentLeaseUntil: 0
	};
}

async function validConnectedRecord(sessionOverrides = {}) {
	const signingKeys = await webcrypto.subtle.generateKey(
		{ name: 'ECDSA', namedCurve: 'P-256' },
		false,
		['sign', 'verify']
	);
	const storageKey = await webcrypto.subtle.generateKey(
		{ name: 'AES-GCM', length: 256 },
		false,
		['encrypt', 'decrypt']
	);
	const deviceId = 'new-device';
	const session = {
		deviceId,
		mode: 'participant',
		scopes: ['session:self', 'assignments:self'],
		accessToken: 'C'.repeat(43),
		accessExpiresAt: '2030-01-10 09:00:00',
		refreshToken: 'D'.repeat(43),
		refreshExpiresAt: '2030-02-10 09:00:00',
		...sessionOverrides
	};
	const iv = webcrypto.getRandomValues(new Uint8Array(12));
	const ciphertext = await webcrypto.subtle.encrypt(
		{
			name: 'AES-GCM',
			iv,
			additionalData: new TextEncoder().encode(
				`clm-participant-web-session-v1\u0000${origin}\u0000${deviceId}`
			),
			tagLength: 128
		},
		storageKey,
		new TextEncoder().encode(JSON.stringify(session))
	);
	return {
		schema: 1,
		state: 'connected',
		origin,
		deviceId,
		privateKey: signingKeys.privateKey,
		storageKey,
		publicKeySpki: Buffer.from(
			await webcrypto.subtle.exportKey('spki', signingKeys.publicKey)
		).toString('base64'),
		sessionEnvelope: {
			iv: Buffer.from(iv).toString('base64url'),
			ciphertext: Buffer.from(ciphertext).toString('base64url')
		},
		sessionVersion: 1,
		refreshStartedAt: null,
		refreshOwner: null,
		refreshLeaseUntil: 0,
		connectionOwner: 'new-owner',
		enrollmentStartedAt: null,
		enrollmentOwner: null,
		enrollmentLeaseUntil: 0
	};
}

async function provisionalRecord(overrides = {}) {
	const signingKeys = await webcrypto.subtle.generateKey(
		{ name: 'ECDSA', namedCurve: 'P-256' },
		false,
		['sign', 'verify']
	);
	const storageKey = await webcrypto.subtle.generateKey(
		{ name: 'AES-GCM', length: 256 },
		false,
		['encrypt', 'decrypt']
	);
	const startedAt = Date.now();
	return {
		schema: 1,
		state: 'provisional',
		origin,
		deviceId: '',
		privateKey: signingKeys.privateKey,
		storageKey,
		publicKeySpki: Buffer.from(
			await webcrypto.subtle.exportKey('spki', signingKeys.publicKey)
		).toString('base64'),
		sessionEnvelope: null,
		sessionVersion: 0,
		refreshStartedAt: null,
		refreshOwner: null,
		refreshLeaseUntil: 0,
		connectionOwner: null,
		enrollmentStartedAt: new Date(startedAt).toISOString(),
		enrollmentOwner: 'A'.repeat(24),
		enrollmentLeaseUntil: startedAt + 60_000,
		...overrides
	};
}

/** Waits until the page last opened has nothing under way (see openStoredConnectionHarness). */
let pageEnded = async () => {};

// Empties what was last said, so a wait for the next words cannot pass on the old ones.
function forgetSaid(harness) {
	for (const node of [harness.message, harness.subtitle, harness.toastText]) node.textContent = '';
}

async function openStoredConnectionHarness({
	initialRecord,
	sharedIndexedDb = null,
	transformStoredPut = null,
	fetchImpl,
	ready,
	readyDescription,
	temporaryPrefix,
	extraElements = [],
	navigatorExtras = {},
	// The page's [data-clm-view] buttons, for tests that switch views.
	viewButtons = [],
	// More modules next to the app, by file name (such as the administrator shell, "admin").
	extraFiles = {},
	// Replaces or adds window properties (such as location and sessionStorage).
	windowExtras = {},
	// Optional data-app-version attribute on the root shell element.
	appVersion = undefined
}) {
	const input = new TestInputElement();
	const form = new TestFormElement(input);
	const message = new TestElement();
	const pairingPanel = new TestElement();
	const connectedPanel = new TestElement();
	const recoveryPanel = new TestElement();
	const resetButton = new TestButtonElement();
	const disconnectButton = new TestButtonElement();
	const overviewContent = new TestElement();
	const defaultSubtitle = new TestSubtitleElement();
	const toast = new TestElement();
	toast.hidden = true;
	const toastText = new TestElement();
	const toastDismiss = new TestButtonElement();
	toastDismiss.hidden = true;
	recoveryPanel.hidden = true;
	const root = new TestElement();
	root.dataset = {
		restRoot: `${origin}/wp-json/clm-mobile/v1/`
	};
	if (appVersion !== undefined) {
		root.dataset.appVersion = appVersion;
	}
	const indexedDb = sharedIndexedDb ?? createIndexedDb(initialRecord, {
		transformPut: transformStoredPut
	});
	const confirmationPrompts = [];
	// The page's document listeners, so a test can bring the app back to the front.
	const documentListeners = [];
	const elements = new Map([
		['.clm-participant-shell', root],
		['#clm-app-message', message],
		['#clm-app-toast', toast],
		['#clm-app-toast-text', toastText],
		['#clm-app-toast-dismiss', toastDismiss],
		['#clm-participant-subtitle', defaultSubtitle],
		['#clm-pairing-panel', pairingPanel],
		['#clm-connected-panel', connectedPanel],
		['#clm-pairing-form', form],
		['#clm-connection-recovery', recoveryPanel],
		['#clm-reset-unusable-connection', resetButton],
		['#clm-disconnect', disconnectButton],
		['#clm-overview-content', overviewContent],
		...extraElements
	]);
	const subtitle = elements.get('#clm-participant-subtitle');
	const resolvedRoot = elements.get('.clm-participant-shell');
	const resolvedConnectedPanel = elements.get('#clm-connected-panel');
	const openDialog = () => (
		descendants(resolvedConnectedPanel).find((node) => node.getAttribute?.('role') === 'dialog')
		?? descendants(resolvedRoot).find((node) => node.getAttribute?.('role') === 'dialog')
		?? null
	);
	const confirmDialog = (label) => {
		const dialog = openDialog();
		assert.ok(dialog, `in-app confirmation dialog is open (${label})`);
		const bodyText = descendants(dialog)
			.filter((node) => node.className === 'clm-help')
			.map((node) => node.textContent)
			.join('\n\n');
		confirmationPrompts.push(bodyText);
		const button = descendants(dialog).find((node) => node.textContent === label);
		assert.ok(button, `confirmation button "${label}" is present`);
		button.dispatchEvent({ type: 'click' });
		return bodyText;
	};
	const browserDocument = {
		addEventListener(type, listener) {
			documentListeners.push({ type, listener });
		},
		createElement() {
			return new TestElement();
		},
		createTextNode(text) {
			const node = new TestElement();
			node.textContent = text;
			return node;
		},
		querySelector(selector) {
			return elements.get(selector) ?? null;
		},
		querySelectorAll(selector) {
			return selector === '[data-clm-view]' ? viewButtons : [];
		},
		visibilityState: 'visible'
	};
	const browserNavigator = {
		standalone: true,
		...navigatorExtras
	};
	// What the page does by itself (signing, sealing and opening, reading an answer) always ends.
	let working = 0;
	const browserWindow = {
		addEventListener() {},
		clearTimeout,
		confirm() {
			throw new Error('window.confirm() must not be called in participant-web-app.mjs');
		},
		crypto: webcrypto,
		indexedDB: indexedDb,
		location: new URL(`${origin}/clm/app/`),
		matchMedia() {
			return { matches: true };
		},
		navigator: browserNavigator,
		// The page looks again after 250 ms while another request of its own renews the login.
		setTimeout(callback, delay, ...args) {
			if (delay !== 250) return setTimeout(callback, delay, ...args);
			working += 1;
			return setTimeout(() => {
				working -= 1;
				callback(...args);
			}, delay);
		},
		...windowExtras
	};
	const previousGlobals = new Map();
	let unanswered = 0;
	const counted = (work) => async (...args) => {
		working += 1;
		try {
			return await work(...args);
		} finally {
			working -= 1;
		}
	};
	const browserCrypto = {
		getRandomValues: (bytes) => webcrypto.getRandomValues(bytes),
		subtle: Object.fromEntries(['decrypt', 'digest', 'encrypt', 'exportKey', 'generateKey', 'sign'].map(
			(name) => [name, counted((...args) => webcrypto.subtle[name](...args))]
		))
	};
	browserWindow.crypto = browserCrypto;
	/**
	 * Waits until the page has nothing on its way to WordPress, and nothing to sign, read or draw.
	 * A request that a test never answers is not waited for long.
	 */
	const ended = async () => {
		const deadline = performance.now() + 20_000;
		for (let quiet = 0, held = 0; quiet < 5 && held < 60 && performance.now() < deadline;) {
			await new Promise((resolve) => setTimeout(resolve, 2));
			const waits = unanswered > 0 || resolvedRoot.getAttribute('aria-busy') === 'true';
			quiet = working === 0 && !waits ? quiet + 1 : 0;
			held = working === 0 && waits ? held + 1 : 0;
		}
	};
	pageEnded = ended;
	const globals = {
		crypto: browserCrypto,
		document: browserDocument,
		fetch: async (...args) => {
			unanswered += 1;
			try {
				const response = await fetchImpl(...args, indexedDb);
				for (const name of ['arrayBuffer', 'json']) {
					response[name] = counted(() => Response.prototype[name].call(response));
				}
				return response;
			} finally {
				unanswered -= 1;
			}
		},
		HTMLButtonElement: TestButtonElement,
		HTMLElement: TestElement,
		HTMLFormElement: TestFormElement,
		HTMLInputElement: TestInputElement,
		indexedDB: indexedDb,
		navigator: browserNavigator,
		window: browserWindow
	};
	for (const [name, value] of Object.entries(globals)) {
		previousGlobals.set(
			name,
			Object.prototype.hasOwnProperty.call(globalThis, name)
				? Object.getOwnPropertyDescriptor(globalThis, name)
				: null
		);
		Object.defineProperty(globalThis, name, {
			configurable: true,
			value,
			writable: true
		});
	}

	const temporaryDirectory = await mkdtemp(join(tmpdir(), temporaryPrefix));
	await Promise.all([
		copyFile(
			new URL('../assets/participant-web-app.mjs', import.meta.url),
			join(temporaryDirectory, 'participant-web-app.mjs')
		),
		copyFile(
			new URL('../assets/participant-web-core-v1.mjs', import.meta.url),
			join(temporaryDirectory, 'core')
		),
		writeFile(
			join(temporaryDirectory, 'package.json'),
			'{"type":"module"}\n',
			'utf8'
		),
		...Object.entries(extraFiles).map(([name, source]) => writeFile(join(temporaryDirectory, name), source, 'utf8'))
	]);
	await import(pathToFileURL(
		join(temporaryDirectory, 'participant-web-app.mjs')
	).href);
	await waitFor(
		() => ready({ indexedDb, message, subtitle, toast, toastText }),
		readyDescription
	);

	return {
		confirmDialog,
		asksToErase: () => descendants(openDialog() ?? {}).some((node) => node.textContent === 'Turn off and erase'),
		confirmationPrompts,
		connectedPanel,
		disconnectButton,
		openDialog,
		// The app goes to the background (for example to the Settings app) and comes back.
		leaveAndComeBack(whileAway = () => {}) {
			// The page marks itself obscured while it is away.
			root.classList ??= { add() {}, remove() {}, toggle() {} };
			const fire = () => {
				for (const { type, listener } of documentListeners) {
					if (type === 'visibilitychange') listener({ type });
				}
			};
			browserDocument.visibilityState = 'hidden';
			fire();
			whileAway();
			browserDocument.visibilityState = 'visible';
			fire();
		},
		form,
		input,
		indexedDb,
		message,
		overviewContent,
		pairingPanel,
		recoveryPanel,
		resetButton,
		subtitle,
		toast,
		toastDismiss,
		toastText,
		async close() {
			// What the page still does with an answer needs the globals, and would fail in another
			// test without them.
			await ended();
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

async function openRecoveryHarness(initialRecord = unusableConnectedRecord()) {
	return openStoredConnectionHarness({
		initialRecord,
		fetchImpl: async () => {
			throw new Error('Recovery must not contact the server.');
		},
		ready: ({ message }) => (
			message.textContent.includes('saved secure connection cannot be opened') ||
			message.textContent.includes('saved connection attempt is damaged') ||
			message.textContent.includes('connection attempt may have reached WordPress') ||
			message.textContent.includes('secure connection refresh was interrupted') ||
			message.textContent.includes('may still list it')
		),
		readyDescription: 'the unusable-connection recovery warning',
		temporaryPrefix: 'clm-participant-web-recovery-'
	});
}

/**
 * The page while WordPress refuses every request and the refresh gets an answer that says nothing
 * about this device. It is ready once the connection was kept and the page says to try again.
 */
async function openUnusableRefreshHarness(initialRecord, refreshAnswer) {
	const refreshCredentials = [];
	const harness = await openStoredConnectionHarness({
		initialRecord,
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) return authFailedResponse();
			if (pathname.endsWith('/token/refresh')) {
				refreshCredentials.push(options.headers.Authorization);
				return refreshAnswer();
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ indexedDb, toastText }) => (
			refreshCredentials.length > 0 &&
			indexedDb.storedValue()?.refreshStartedAt === null &&
			/could not refresh the secure connection right now.*try again/.test(toastText.textContent)
		),
		readyDescription: 'the kept connection and what to do',
		temporaryPrefix: 'clm-participant-web-unusable-refresh-'
	});
	return { ...harness, refreshCredentials };
}

/** The next start sends the same refresh credential, and stores and uses the login it gets. */
async function assertNextStartRecovers(sharedIndexedDb, original) {
	const refreshCredentials = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: undefined,
		sharedIndexedDb,
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/token/refresh')) {
				refreshCredentials.push(options.headers.Authorization);
				return jsonResponse(refreshedSession());
			}
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) {
				return options.headers.Authorization === `Bearer ${'E'.repeat(43)}`
					? new Response('', { status: 503 })
					: authFailedResponse(new Date().toUTCString());
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ indexedDb }) => indexedDb.storedValue()?.sessionVersion === original.sessionVersion + 1,
		readyDescription: 'the connection to be refreshed',
		temporaryPrefix: 'clm-participant-web-next-start-'
	});
	try {
		assert.equal(harness.indexedDb.storedValue().state, 'connected');
		assert.notDeepEqual(harness.indexedDb.storedValue().sessionEnvelope, original.sessionEnvelope);
		assert.deepEqual(refreshCredentials, [`Bearer ${'D'.repeat(43)}`]);
	} finally {
		await harness.close();
	}
}

/**
 * Such an answer stores nothing, keeps the login and is not repeated on its own; the next start
 * tries the same refresh credential again and recovers.
 */
async function assertUnusableRefreshKeepsConnection(refreshAnswer) {
	const original = await validConnectedRecord();
	const harness = await openUnusableRefreshHarness(original, refreshAnswer);
	try {
		await new Promise((resolve) => setTimeout(resolve, 50));
		assertRetainedOriginalConnection(harness.indexedDb.storedValue(), original);
		// The two requests of a start, refused together, share one refresh.
		assert.deepEqual(harness.refreshCredentials, [`Bearer ${'D'.repeat(43)}`]);
		assert.equal(harness.pairingPanel.hidden, true);
		assert.equal(harness.connectedPanel.hidden, false);
		assert.equal(harness.recoveryPanel.hidden, true);
		assert.ok(descendants(harness.overviewContent).some((node) => node.textContent === 'Try again'));
		assert.doesNotMatch(harness.message.textContent + harness.toastText.textContent, /revoke|new code|Reset/);
	} finally {
		await harness.close();
	}
	await assertNextStartRecovers(harness.indexedDb, original);
}

// As on Android: WordPress never gives a prior credential back, so such an answer is not from it
// (or is an old one). Its credentials are never stored.
test('a successful refresh response cannot reuse either prior credential', async (t) => {
	const priorAccess = 'C'.repeat(43);
	const priorRefresh = 'D'.repeat(43);
	for (const [name, field, credential] of [
		['access reuses access', 'accessToken', priorAccess],
		['access reuses refresh', 'accessToken', priorRefresh],
		['refresh reuses access', 'refreshToken', priorAccess],
		['refresh reuses refresh', 'refreshToken', priorRefresh]
	]) {
		await t.test(name, () => assertUnusableRefreshKeepsConnection(
			() => jsonResponse({ ...refreshedSession(), [field]: credential })
		));
	}
});

/** [date] is the answer's Date header; without it there is none. */
function authFailedResponse(date = null) {
	return new Response(JSON.stringify({
		code: 'clm_mobile_auth_failed',
		message: 'Mobile authentication failed.'
	}), {
		headers: { 'Content-Type': 'application/json', ...(date === null ? {} : { Date: date }) },
		status: 401
	});
}

function assertRetainedOriginalConnection(stored, original) {
	assert.equal(stored.state, 'connected');
	assert.equal(stored.deviceId, original.deviceId);
	assert.equal(stored.sessionVersion, original.sessionVersion);
	assert.deepEqual(stored.sessionEnvelope, original.sessionEnvelope);
	assert.equal(stored.privateKey, original.privateKey);
	assert.equal(stored.storageKey, original.storageKey);
	assert.equal(stored.refreshStartedAt, null);
	assert.equal(stored.refreshOwner, null);
	assert.equal(stored.refreshLeaseUntil, 0);
}

// WordPress may have rotated before the answer was lost, but this copy never
// stored (or used) the new login, so it keeps the refresh credential it holds
// and tries again with it; WordPress accepts that once while the issued login
// is unused.
test('a refresh without a usable answer keeps the connection to try again', async (t) => {
	const cases = [
		[
			'network response lost',
			/did not answer/,
			async () => {
				throw new TypeError('Refresh response was lost.');
			}
		],
		[
			'request timed out',
			/did not answer/,
			async () => {
				const error = new Error('The refresh request was aborted.');
				error.name = 'AbortError';
				throw error;
			}
		],
		[
			'server error',
			/could not refresh the secure connection right now/,
			async () => new Response(JSON.stringify({
				code: 'clm_internal_error',
				message: 'The refresh result is unavailable.'
			}), {
				headers: { 'Content-Type': 'application/json' },
				status: 500
			})
		],
		[
			'gateway timeout without a body',
			/could not refresh the secure connection right now/,
			async () => new Response('', { status: 504 })
		]
	];

	for (const [name, expectedMessage, refreshResponse] of cases) {
		await t.test(name, async () => {
			const original = await validConnectedRecord();
			const refreshCredentials = [];
			const harness = await openStoredConnectionHarness({
				initialRecord: original,
				fetchImpl: async (url, options) => {
					const pathname = new URL(String(url)).pathname;
					if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) {
						return authFailedResponse();
					}
					if (pathname.endsWith('/token/refresh')) {
						refreshCredentials.push(options.headers.Authorization);
						return refreshResponse();
					}
					throw new Error(`Unexpected participant web request: ${pathname}`);
				},
				ready: ({ indexedDb, toastText }) => (
					refreshCredentials.length > 0 &&
					indexedDb.storedValue()?.state === 'connected' &&
					indexedDb.storedValue()?.refreshStartedAt === null &&
					expectedMessage.test(toastText.textContent)
				),
				readyDescription: 'the retained connection and its retry guidance',
				temporaryPrefix: 'clm-participant-web-retained-refresh-'
			});
			try {
				assertRetainedOriginalConnection(harness.indexedDb.storedValue(), original);
				assert.ok(refreshCredentials.every((value) => value === `Bearer ${'D'.repeat(43)}`));
				assert.doesNotMatch(harness.message.textContent, /revoke the old device/);
				assert.equal(harness.recoveryPanel.hidden, true);
			} finally {
				await harness.close();
			}
		});
	}
});

test('the next attempt recovers with the same refresh credential and stores the new login', async () => {
	const original = await validConnectedRecord();
	const first = await openStoredConnectionHarness({
		initialRecord: original,
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) {
				return authFailedResponse();
			}
			if (pathname.endsWith('/token/refresh')) {
				throw new TypeError('Refresh response was lost.');
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ toastText }) => /did not answer/.test(toastText.textContent),
		readyDescription: 'the first refresh to lose its answer',
		temporaryPrefix: 'clm-participant-web-recover-first-'
	});
	const sharedIndexedDb = first.indexedDb;
	try {
		assertRetainedOriginalConnection(sharedIndexedDb.storedValue(), original);
	} finally {
		await first.close();
	}

	const refreshCredentials = [];
	const retriedAccess = [];
	const second = await openStoredConnectionHarness({
		initialRecord: undefined,
		sharedIndexedDb,
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/token/refresh')) {
				refreshCredentials.push(options.headers.Authorization);
				return new Response(JSON.stringify(refreshedSession()), {
					headers: { 'Content-Type': 'application/json' },
					status: 200
				});
			}
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) {
				if (options.headers.Authorization === `Bearer ${'E'.repeat(43)}`) {
					retriedAccess.push(pathname);
					return new Response(JSON.stringify({
						code: 'clm_internal_error',
						message: 'Stop after the recovered login is used.'
					}), {
						headers: { 'Content-Type': 'application/json' },
						status: 500
					});
				}
				return authFailedResponse();
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ indexedDb }) => (
			indexedDb.storedValue()?.sessionVersion === original.sessionVersion + 1 &&
			retriedAccess.length > 0
		),
		readyDescription: 'the recovered login to be stored and used',
		temporaryPrefix: 'clm-participant-web-recover-second-'
	});
	try {
		const stored = second.indexedDb.storedValue();
		assert.equal(stored.state, 'connected');
		assert.equal(stored.refreshStartedAt, null);
		assert.notDeepEqual(stored.sessionEnvelope, original.sessionEnvelope);
		assert.deepEqual(refreshCredentials, [`Bearer ${'D'.repeat(43)}`]);
	} finally {
		await second.close();
	}
});

test('a refresh journal left by a closed page is retried with the same credential', async () => {
	const original = await validConnectedRecord();
	const startedAt = Date.now() - 40_000;
	const refreshCredentials = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: {
			...original,
			refreshStartedAt: new Date(startedAt).toISOString(),
			refreshOwner: 'J'.repeat(24),
			refreshLeaseUntil: startedAt + 30_000
		},
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/token/refresh')) {
				refreshCredentials.push(options.headers.Authorization);
				return new Response(JSON.stringify(refreshedSession()), {
					headers: { 'Content-Type': 'application/json' },
					status: 200
				});
			}
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) {
				return options.headers.Authorization === `Bearer ${'E'.repeat(43)}`
					? new Response('', { status: 503 })
					: authFailedResponse();
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ indexedDb }) => (
			indexedDb.storedValue()?.sessionVersion === original.sessionVersion + 1
		),
		readyDescription: 'the abandoned refresh to be retried',
		temporaryPrefix: 'clm-participant-web-abandoned-refresh-'
	});
	try {
		const stored = harness.indexedDb.storedValue();
		assert.equal(stored.state, 'connected');
		assert.equal(stored.refreshStartedAt, null);
		assert.deepEqual(refreshCredentials, [`Bearer ${'D'.repeat(43)}`]);
	} finally {
		await harness.close();
	}
});

const WRONG_CLOCK = /^The date and time of this device look wrong, .*Switch on automatic date and time/;
const HOUR = 3_600_000;

/**
 * The page while WordPress refuses everything. [siteTime] is its Date header, and [onRefresh] runs
 * as the refresh arrives there. It is ready once the connection was kept, or was ended.
 */
async function openRefusedRefreshHarness({ siteTime, onRefresh = () => {}, initialRecord, sharedIndexedDb, ended = false }) {
	const refreshCredentials = [];
	const harness = await openStoredConnectionHarness({
		initialRecord,
		sharedIndexedDb,
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) return authFailedResponse(siteTime());
			if (pathname.endsWith('/token/refresh')) {
				refreshCredentials.push(options.headers.Authorization);
				onRefresh();
				return authFailedResponse(siteTime());
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ indexedDb, message, toastText }) => (ended
			? indexedDb.storedValue()?.recoveryReason === 'ended' && message.textContent.startsWith('WordPress no longer accepts this device')
			: refreshCredentials.length > 0 && indexedDb.storedValue()?.refreshStartedAt === null && WRONG_CLOCK.test(toastText.textContent)),
		readyDescription: ended ? 'the refused refresh to end the connection' : 'the kept connection, and what is wrong',
		temporaryPrefix: 'clm-participant-web-clock-'
	});
	return { ...harness, refreshCredentials };
}

test('a refresh refused while the clock of the device is wrong keeps the connection, and the next one works', async (t) => {
	for (const [name, difference] of [
		['clock behind', HOUR],
		['clock ahead', -HOUR],
		['a day ahead', -24 * HOUR],
		['just enough for WordPress to refuse it on the way', 241_000]
	]) {
		await t.test(name, async () => {
			const original = await validConnectedRecord();
			const first = await openRefusedRefreshHarness({
				initialRecord: original,
				siteTime: () => new Date(Date.now() + difference).toUTCString()
			});
			try {
				assertRetainedOriginalConnection(first.indexedDb.storedValue(), original);
				assert.equal(first.recoveryPanel.hidden, true);
				assert.equal(first.connectedPanel.hidden, false);
			} finally {
				await first.close();
			}

			// The clock is right again: the same credential, which was never used, still works.
			await assertNextStartRecovers(first.indexedDb, original);
		});
	}
});

test('a clock that is corrected while the refresh is on its way keeps the connection', async (t) => {
	const clock = Date.now;
	t.after(() => { Date.now = clock; });
	for (const difference of [HOUR, -HOUR]) {
		const original = await validConnectedRecord();
		Date.now = () => clock() + difference;
		const harness = await openRefusedRefreshHarness({
			initialRecord: original,
			siteTime: () => new Date(clock()).toUTCString(),
			onRefresh: () => { Date.now = clock; }
		});
		try {
			assertRetainedOriginalConnection(harness.indexedDb.storedValue(), original);
			assert.equal(harness.recoveryPanel.hidden, true);
		} finally {
			await harness.close();
		}
	}
});

test('a device that was disconnected learns it when its clock agrees, or when the answer has no time', async (t) => {
	for (const [name, siteTime] of [
		['the same time', () => new Date().toUTCString()],
		['less than four minutes apart', () => new Date(Date.now() + 200_000).toUTCString()],
		['no Date header', () => null],
		['a Date header that cannot be read', () => 'yesterday']
	]) {
		await t.test(name, async () => {
			const harness = await openRefusedRefreshHarness({ initialRecord: await validConnectedRecord(), siteTime, ended: true });
			try {
				assertRecoveryTombstone(harness.indexedDb.storedValue(), 'ended');
				assert.equal(harness.refreshCredentials.length, 1);
				assert.equal(harness.recoveryPanel.hidden, false);
			} finally {
				await harness.close();
			}
		});
	}

	await t.test('with a wrong clock, as soon as that is right', async () => {
		const original = await validConnectedRecord();
		const wrong = await openRefusedRefreshHarness({ initialRecord: original, siteTime: () => new Date(Date.now() - HOUR).toUTCString() });
		await wrong.close();
		assertRetainedOriginalConnection(wrong.indexedDb.storedValue(), original);
		const right = await openRefusedRefreshHarness({
			initialRecord: undefined, sharedIndexedDb: wrong.indexedDb, siteTime: () => new Date().toUTCString(), ended: true
		});
		try {
			assertRecoveryTombstone(right.indexedDb.storedValue(), 'ended');
		} finally {
			await right.close();
		}
	});
});

test('a refresh begun before the clock was put back is tried again, and does not end the connection', async () => {
	const original = await validConnectedRecord();
	// The page was closed, or another tab still waits, with the time of a clock that was an hour ahead.
	const startedAt = Date.now() + HOUR;
	const refreshCredentials = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: { ...original, refreshStartedAt: new Date(startedAt).toISOString(), refreshOwner: 'J'.repeat(24), refreshLeaseUntil: startedAt + 30_000 },
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/token/refresh')) {
				refreshCredentials.push(options.headers.Authorization);
				return new Response(JSON.stringify(refreshedSession()), { headers: { 'Content-Type': 'application/json' }, status: 200 });
			}
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) {
				return options.headers.Authorization === `Bearer ${'E'.repeat(43)}` ? new Response('', { status: 503 }) : authFailedResponse();
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ indexedDb }) => indexedDb.storedValue()?.sessionVersion === original.sessionVersion + 1,
		readyDescription: 'the refresh to be tried again',
		temporaryPrefix: 'clm-participant-web-clock-put-back-'
	});
	try {
		assert.equal(harness.indexedDb.storedValue().state, 'connected');
		assert.deepEqual(refreshCredentials, [`Bearer ${'D'.repeat(43)}`]);
	} finally {
		await harness.close();
	}
});

function participantProfile() {
	return {
		deviceId: 'new-device',
		mode: 'participant',
		scopes: ['session:self', 'assignments:self'],
		participant: { participantId: 'participant-1', displayName: 'Thandi Test' }
	};
}

function overviewItem(overrides = {}) {
	return {
		id: 'meeting:one:reader',
		occurrenceDate: '2030-01-10',
		type: 'meeting_part',
		title: 'Bible reading',
		role: 'reader',
		roleLabel: 'Reader',
		status: 'active',
		contextLabel: null,
		previousDate: null,
		rescheduled: false,
		circuitVisit: false,
		bucket: 'today',
		revision: 'a'.repeat(64),
		...overrides
	};
}

function overviewResponse(items) {
	return {
		from: '2030-01-01',
		to: '2030-04-30',
		overview: {
			contractVersion: 1,
			generatedAt: '2030-01-10T08:30:00+02:00',
			timezone: 'Africa/Johannesburg',
			from: '2030-01-01',
			to: '2030-04-30',
			today: '2030-01-10',
			weekStart: '2030-01-07',
			weekEnd: '2030-01-13',
			revision: 'a'.repeat(64),
			items
		}
	};
}

function descendants(node) {
	return (node.children ?? []).flatMap((child) => [child, ...descendants(child)]);
}

async function openLoadedOverviewHarness(items, temporaryPrefix) {
	return openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			const body = pathname.endsWith('/me')
				? participantProfile()
				: pathname.endsWith('/assignments')
					? overviewResponse(items)
					: pathname.endsWith('/messages')
						? { messages: [] }
						: pathname.endsWith('/territory-servant')
							? territoryFixture.notServant
							: null;
			if (body === null) throw new Error(`Unexpected participant web request: ${pathname}`);
			return new Response(JSON.stringify(body), {
				headers: { 'Content-Type': 'application/json' },
				status: 200
			});
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix
	});
}

function sectionTitles(content) {
	return descendants(content)
		.filter((node) => ['clm-section-title', 'clm-overview-heading'].includes(node.className))
		.map((node) => node.textContent);
}

/** The words of the Overview's header, one entry a line. */
function heroTexts(overviewContent) {
	assert.equal(overviewContent.children[0]?.className, 'clm-hero', 'the header comes first');
	return descendants(overviewContent.children[0]).map((node) => node.textContent).filter(Boolean);
}

/** A control of the Overview by the words on it. */
function overviewControl(overviewContent, text) {
	return descendants(overviewContent).find((node) => (
		node.dataset?.clmOverviewControl && (node.textContent === text || nodeWithText(node, text) !== undefined)
	));
}

/** The rows under a heading, each as its title, its line and what is different about it. */
function overviewRows(overviewContent, heading = 'Coming up') {
	const section = sectionNamed(overviewContent, heading);
	return (section ? descendants(section) : [])
		.filter((node) => node.className === 'clm-row')
		.map((row) => descendants(row)
			.filter((node) => ['clm-row-title', 'clm-row-line', 'clm-row-flag'].includes(node.className))
			.map((node) => node.textContent));
}

/** Taps a row and gives the dialog it opens. */
function openRow(harness, title) {
	click(overviewControl(harness.overviewContent, title), title);
	const dialog = harness.openDialog();
	assert.ok(dialog, `${title} opens a dialog`);
	return dialog;
}

const dialogTexts = (dialog) => descendants(dialog).map((node) => node.textContent).filter(Boolean);

/** A day as the page writes it, in this machine's language. */
const siteDay = (iso, options = { weekday: 'long', day: 'numeric', month: 'long' }) => (
	new Intl.DateTimeFormat(undefined, { ...options, timeZone: 'UTC' }).format(new Date(`${iso}T12:00:00Z`))
);

test('the Overview starts with the next part and lists the rest under Coming up', async (t) => {
	await t.test('a part in two days, and nothing else', async () => {
		const harness = await openLoadedOverviewHarness(
			[overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' })],
			'clm-participant-web-next-part-'
		);
		try {
			assert.deepEqual(heroTexts(harness.overviewContent), [
				'Your next part', 'Bible reading', `${siteDay('2030-01-12')}, in 2 days`, 'Reader', 'See schedule'
			]);
			assert.deepEqual(sectionTitles(harness.overviewContent), [], 'no heading over nothing');
			assert.ok(overviewControl(harness.overviewContent, 'See the full schedule'));
		} finally {
			await harness.close();
		}
	});

	await t.test('a part today, one that is over and one that was called off', async () => {
		const harness = await openLoadedOverviewHarness([
			overviewItem({ id: 'meeting:past:reader', occurrenceDate: '2030-01-08', title: 'Part of Tuesday', bucket: 'past' }),
			overviewItem({ id: 'meeting:off:reader', title: 'Part called off', status: 'cancelled' }),
			overviewItem()
		], 'clm-participant-web-today-');
		try {
			assert.deepEqual(heroTexts(harness.overviewContent).slice(0, 3), ['Your next part', 'Bible reading', `${siteDay('2030-01-10')}, today`]);
			assert.deepEqual(sectionTitles(harness.overviewContent), ['Coming up']);
			assert.deepEqual(overviewRows(harness.overviewContent), [['Part called off', 'Your part, Reader', 'Cancelled']]);
		} finally {
			await harness.close();
		}
	});

	await t.test('nothing at all', async () => {
		const harness = await openLoadedOverviewHarness([], 'clm-participant-web-nothing-');
		try {
			assert.deepEqual(heroTexts(harness.overviewContent), [
				'Your next part',
				'Nothing coming up',
				'Nothing is assigned to you so far. Later weeks may not be scheduled yet.'
			]);
			assert.deepEqual(sectionTitles(harness.overviewContent), []);
		} finally {
			await harness.close();
		}
	});
});

// The Overview items of the field service meetings and shepherding contracts, moved
// into this harness's weeks (its congregation's today is 10 January 2030).
const fieldServiceMeetingsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-field-service-meetings-v1.json', import.meta.url),
	'utf8'
));
const shepherdingFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-shepherding-v1.json', import.meta.url),
	'utf8'
));
const overviewMeetings = fieldServiceMeetingsFixture.assignments.fieldServiceMeetings.map((meeting, index) => ({
	...meeting,
	date: ['2030-01-12', '2030-01-19'][index]
}));
const overviewVisits = shepherdingFixture.assignments.shepherdingVisits.map((visit) => ({ ...visit, visitDate: visit.visitDate === null ? null : '2030-01-15' }));

async function openOverviewExtrasHarness(extras, temporaryPrefix) {
	return openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			const body = pathname.endsWith('/me')
				? participantProfile()
				: pathname.endsWith('/assignments')
					? {
						...overviewResponse([overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' })]),
						...extras
					}
					: pathname.endsWith('/messages')
						? { messages: [] }
						: pathname.endsWith('/territory-servant')
							? territoryFixture.notServant
							: null;
			if (body === null) throw new Error(`Unexpected participant web request: ${pathname}`);
			return new Response(JSON.stringify(body), {
				headers: { 'Content-Type': 'application/json' },
				status: 200
			});
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix
	});
}

function sectionNamed(content, title) {
	return content.children.find((section) => descendants(section).some((node) => (
		['clm-section-title', 'clm-overview-heading'].includes(node.className) && node.textContent === title
	)));
}

test('the overview has the group\'s field service meetings and the person\'s shepherding visits under Coming up', async () => {
	const harness = await openOverviewExtrasHarness({
		fieldServiceMeetings: [
			overviewMeetings[0],
			// One malformed meeting is left out on its own.
			{ ...overviewMeetings[0], key: 'fsm-bad|2030-01-13', date: '2030-01-13', status: 'moved' },
			overviewMeetings[1]
		],
		shepherdingVisits: [
			...overviewVisits,
			{ ...overviewVisits[0], id: 'shep-call-7', householdName: 'Fay Publisher', otherVisitors: 'Ben Servant' }
		]
	}, 'clm-participant-web-overview-extras-');
	try {
		assert.deepEqual(sectionTitles(harness.overviewContent), ['Coming up']);
		const rows = overviewRows(harness.overviewContent);
		assert.deepEqual(rows.map(([title]) => title), [
			'Field service meeting',
			'Visit to Dora Publisher',
			'Field service meeting',
			'Visit to Dora Publisher and Sam Publisher'
		]);
		assert.match(rows[0][1], /8:30.*, Group 1$/);
		assert.deepEqual(rows[2].slice(2), ['Cancelled']);
		assert.equal(rows[3][1], 'No date yet, With Ben Servant');

		const meeting = dialogTexts(openRow(harness, 'Field service meeting'));
		for (const text of ['Kingdom Hall', 'Conductor: Alan Elder', 'Use the back entrance']) assert.ok(meeting.includes(text), text);
		const undated = 'Visit to Dora Publisher and Sam Publisher';
		const visit = dialogTexts(openRow(harness, undated));
		assert.ok(visit.includes('Date TBD'));
		assert.equal(visit.filter((text) => text === undated).length, 1, 'its title once');
	} finally {
		await harness.close();
	}
});

const witnessingFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-public-witnessing-v1.json', import.meta.url),
	'utf8'
));

test('every coming public witnessing shift the person booked is a row of Coming up, with its place in the dialog', async () => {
	const own = witnessingFixture.witnessingShifts[0];
	const harness = await openOverviewExtrasHarness({
		witnessingShifts: [
			own,
			{ ...own, date: '2030-04-17', away: true },
			// One this page cannot read is left out on its own.
			{ ...own, date: '2030-04-18', startTime: '9.30' },
			...['2030-04-24', '2030-05-01'].map((date) => ({ ...own, date }))
		]
	}, 'clm-participant-web-overview-witnessing-');
	try {
		assert.deepEqual(sectionTitles(harness.overviewContent), ['Coming up']);
		const rows = overviewRows(harness.overviewContent);
		assert.deepEqual(rows.map(([title]) => title), Array(4).fill('Public witnessing'));
		assert.match(rows[0][1], /9:30.*\u2013.*11:00.*, Station Square/);
		assert.deepEqual(rows.map((row) => row.slice(2)), [[], ['During your away dates'], [], []]);
		assert.equal(rows.flat().some((text) => /2030-0/.test(text)), false, 'no raw dates');

		const shift = dialogTexts(openRow(harness, 'Public witnessing'));
		for (const text of ['Station Square', '1 Rail Road']) assert.ok(shift.includes(text), text);
		assert.match(shift.join(''), /April.*9:30.*11:00/, 'a readable date and both times');
		// Not approved (any more), so there is no page to open.
		assert.equal(shift.includes('See all shifts'), false);
	} finally {
		await harness.close();
	}
});

test('the overview has no Coming up when the server sends nothing for it', async () => {
	const harness = await openOverviewExtrasHarness({ fieldServiceMeetings: [], shepherdingVisits: null }, 'clm-participant-web-overview-no-extras-');
	try {
		assert.deepEqual(sectionTitles(harness.overviewContent), []);
	} finally {
		await harness.close();
	}
});

// GET /assignments sends Date TBD shepherding visits only to clients that ask with undated=1
// (plugin 0.1.232); this page's core reads them, so it always asks.
test('the overview asks GET /assignments for the Date TBD shepherding visits with undated=1', async () => {
	const assignmentQueries = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url) => {
			const parsed = new URL(String(url));
			const pathname = parsed.pathname;
			if (pathname.endsWith('/assignments')) assignmentQueries.push(Object.fromEntries(parsed.searchParams.entries()));
			const body = pathname.endsWith('/me')
				? participantProfile()
				: pathname.endsWith('/assignments')
					? { ...overviewResponse([]), shepherdingVisits: overviewVisits }
					: pathname.endsWith('/messages')
						? { messages: [] }
						: pathname.endsWith('/territory-servant')
							? territoryFixture.notServant
							: null;
			if (body === null) throw new Error(`Unexpected participant web request: ${pathname}`);
			return new Response(JSON.stringify(body), {
				headers: { 'Content-Type': 'application/json' },
				status: 200
			});
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix: 'clm-participant-web-overview-undated-'
	});
	try {
		assert.ok(assignmentQueries.length > 0);
		for (const query of assignmentQueries) {
			assert.deepEqual(Object.keys(query).sort(), ['compact', 'from', 'to', 'undated']);
			assert.equal(query.undated, shepherdingFixture.routes.assignments.undatedQuery.value);
			assert.equal(query.compact, shepherdingFixture.routes.assignments.compactQuery.value);
		}
		assert.deepEqual(overviewRows(harness.overviewContent).at(-1), ['Visit to Dora Publisher and Sam Publisher', 'No date yet, With Ben Servant']);
	} finally {
		await harness.close();
	}
});

// A brother's away talks at other congregations (GET /assignments since plugin 0.1.208);
// the fixture's dates fall in this harness's weeks too.
const awayTalkFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-away-talk-assignments-v1.json', import.meta.url),
	'utf8'
));

test('the overview shows an away public talk as "Away public talk"', async () => {
	const items = awayTalkFixture.response.overview.items;
	const harness = await openLoadedOverviewHarness(items, 'clm-participant-web-away-talks-');
	try {
		const [next, ...rest] = [...items].sort((left, right) => left.occurrenceDate.localeCompare(right.occurrenceDate));
		const hero = heroTexts(harness.overviewContent);
		assert.equal(hero[1], next.title);
		assert.ok(hero.includes(next.roleLabel));
		// The congregation's own schedule has no row for a talk somewhere else.
		assert.equal(hero.includes('See schedule'), false);
		assert.ok(rest.length > 0);
		assert.deepEqual(overviewRows(harness.overviewContent).map(([title]) => title), rest.map((entry) => entry.title));
		for (const entry of rest) {
			const texts = dialogTexts(openRow(harness, entry.title));
			assert.ok(texts.includes(awayTalkFixture.limits.categoryLabel));
			assert.ok(texts.includes(entry.roleLabel));
			assert.equal(texts.includes('See schedule'), false);
		}
	} finally {
		await harness.close();
	}
});

function visitingTalk(hospitality) {
	return {
		id: 'talk-9',
		date: '2030-01-13',
		talkNumber: null,
		title: '',
		speakerName: 'Vic Visitor',
		isLocal: false,
		hospitality
	};
}

/** The host's own assignment on the Overview, as GET /assignments sends it. */
function hostItem() {
	return overviewItem({
		id: 'public_talk:talk-9:hospitality_host',
		occurrenceDate: '2030-01-13',
		type: 'public_talk',
		title: 'Public talk',
		role: 'hospitality_host',
		roleLabel: 'Hospitality host',
		bucket: 'thisWeek'
	});
}

async function openNextTalkHarness({
	answerOffer,
	temporaryPrefix,
	initialHospitality = { canOffer: true, arranged: false, mine: false },
	// Runs before each GET assignments is answered, with its number.
	beforeAssignments = async () => {},
	windowExtras = {}
}) {
	const calls = { all: [], assignments: 0, offers: [] };
	let hospitality = initialHospitality;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			const json = (body, status = 200) => new Response(JSON.stringify(body), {
				headers: { 'Content-Type': 'application/json' },
				status
			});
			calls.all.push(pathname.split('/clm-mobile/v1/')[1]);
			if (pathname.endsWith('/me')) return json(participantProfile());
			if (pathname.endsWith('/messages')) return json({ messages: [] });
			if (pathname.endsWith('/assignments')) {
				calls.assignments += 1;
				const answer = {
					...overviewResponse([
						overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' }),
						...(hospitality.mine ? [hostItem()] : [])
					]),
					nextPublicTalk: visitingTalk(hospitality)
				};
				await beforeAssignments(calls.assignments);
				return json(answer);
			}
			if (pathname.endsWith('/territory-servant')) return json(territoryFixture.notServant);
			if (pathname.endsWith('/public-talks/talk-9/hospitality') && options.method === 'POST') {
				calls.offers.push(JSON.parse(options.body));
				const answer = answerOffer();
				hospitality = answer.hospitalityAfter;
				return json(answer.body, answer.status);
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview with the next public talk',
		temporaryPrefix,
		windowExtras
	});
	return { ...harness, calls };
}

function nodeWithText(root, text) {
	return descendants(root).find((node) => node.textContent === text);
}

const TALK_ROW = 'Public talk: Vic Visitor';

test('the next public talk is under Coming up, and its visiting speaker can be offered hospitality', async () => {
	const arranged = { canOffer: true, arranged: true, mine: true };
	const harness = await openNextTalkHarness({
		answerOffer: () => ({ status: 200, body: { hospitality: arranged }, hospitalityAfter: arranged }),
		temporaryPrefix: 'clm-participant-web-next-talk-'
	});
	try {
		assert.deepEqual(overviewRows(harness.overviewContent), [[TALK_ROW, 'Offer hospitality']]);
		const dialog = openRow(harness, TALK_ROW);
		assert.ok(nodeWithText(dialog, 'Title to be announced'));
		assert.ok(nodeWithText(dialog, 'Visiting speaker'), 'his name is in the title already');
		assert.equal(descendants(dialog).some((node) => node.textContent.startsWith('Speaker:')), false);
		assert.ok(nodeWithText(dialog, 'Would you like to take the speaker for coffee or a meal?'));

		click(nodeWithText(dialog, 'Provide hospitality'), 'Provide hospitality');
		harness.confirmDialog('Offer hospitality');
		await waitFor(() => harness.calls.offers.length === 1, 'the hospitality offer');
		assert.deepEqual(harness.calls.offers, [{ offer: true }]);
		assert.match(harness.confirmationPrompts.at(-1), /The coordinator will see your name/);
		await waitFor(
			() => overviewRows(harness.overviewContent)[0][1] !== 'Offer hospitality',
			'the offer to show as the host'
		);
		assert.match(harness.toastText.textContent, /The coordinator can see that you'll provide hospitality/);
		const after = openRow(harness, TALK_ROW);
		assert.ok(nodeWithText(after, 'You are providing hospitality. Thank you!'));
		assert.ok(nodeWithText(after, 'Withdraw hospitality'));
		assert.equal(nodeWithText(after, 'Provide hospitality'), undefined);
	} finally {
		await harness.close();
	}
});

test('a livestream under Coming up is one row with the own prayer, without a speaker or hospitality', async () => {
	const prayer = overviewItem({ ...livestreamContract.ownPart, occurrenceDate: '2030-01-13', contextLabel: 'Sunday meeting', bucket: 'thisWeek' });
	for (const [own, line] of [[true, 'Your part, Opening prayer \u00b7 Special program'], [false, 'Special program']]) {
		const harness = await openStoredConnectionHarness({
			initialRecord: await validConnectedRecord(),
			fetchImpl: async (url) => {
				const pathname = new URL(String(url)).pathname;
				if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
				if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
				if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
				if (pathname.endsWith('/assignments')) {
					return jsonResponse({
						...overviewResponse([overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' }), ...(own ? [prayer] : [])]),
						nextPublicTalk: { ...livestreamContract.publisher, date: '2030-01-13', hospitality: { canOffer: false, arranged: false, mine: false, groups: [] } }
					});
				}
				return jsonResponse({}, 404);
			},
			ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
			readyDescription: 'the overview with the livestream',
			temporaryPrefix: 'clm-participant-web-livestream-'
		});
		try {
			assert.deepEqual(overviewRows(harness.overviewContent), [['Branch programme', line]]);
			const texts = dialogTexts(openRow(harness, 'Branch programme'));
			assert.ok(texts.includes('Special program'));
			assert.equal(texts.includes('Your part: Opening prayer'), own);
			assert.equal(texts.some((text) => LIVESTREAM_AS_A_TALK.test(text) || /hospitality/i.test(text)), false, texts.join('|'));
		} finally {
			await harness.close();
		}
	}
});

test('offering or withdrawing hospitality brings the person\'s own assignments up to date, quietly', async () => {
	const states = [{ canOffer: true, arranged: true, mine: true }, { canOffer: true, arranged: false, mine: false }];
	const harness = await openNextTalkHarness({
		answerOffer: () => {
			const hospitality = states.shift();
			return { status: 200, body: { hospitality }, hospitalityAfter: hospitality };
		},
		temporaryPrefix: 'clm-participant-web-hospitality-own-'
	});
	// As a browser does: a control that is drawn again loses the focus with the old one.
	const focused = () => descendants(harness.overviewContent).filter((node) => node.focused);
	Object.defineProperty(globalThis.document, 'activeElement', { configurable: true, get: () => focused().at(-1) ?? null });
	try {
		await waitFor(() => harness.calls.all.includes('reports'), 'the first load to end');
		await settle();
		assert.deepEqual(overviewRows(harness.overviewContent), [[TALK_ROW, 'Offer hospitality']]);
		const before = harness.calls.all.length;
		overviewControl(harness.overviewContent, TALK_ROW).focus();
		click(nodeWithText(openRow(harness, TALK_ROW), 'Provide hospitality'), 'Provide hospitality');
		harness.confirmDialog('Offer hospitality');
		const hosting = () => overviewRows(harness.overviewContent)[0][1] === 'Your part, Hospitality host';
		await waitFor(hosting, 'the new assignment to show');
		assert.equal(overviewRows(harness.overviewContent).length, 1, 'in the row of the talk, not beside it');
		assert.deepEqual(harness.calls.all.slice(before), ['public-talks/talk-9/hospitality', 'assignments'], 'one read, not a whole refresh');
		assert.equal(harness.toastText.textContent, "Thank you. The coordinator can see that you'll provide hospitality.");
		assert.equal(harness.toast.hidden, false);
		const onScreen = () => focused().map((node) => node.dataset.clmOverviewControl);
		assert.deepEqual(onScreen(), ['row-talk:talk-9'], 'the focus is on the row that took its place');

		// The person moves on to another control before the answer comes.
		click(nodeWithText(openRow(harness, TALK_ROW), 'Withdraw hospitality'), 'Withdraw hospitality');
		harness.confirmDialog('Withdraw offer');
		focused().forEach((node) => { node.focused = false; });
		overviewControl(harness.overviewContent, 'See the full schedule').focus();
		await waitFor(() => !hosting(), 'the assignment to go');
		await waitFor(() => harness.calls.assignments === 3, 'the read after the withdrawal');
		assert.equal(harness.toastText.textContent, 'You are no longer providing hospitality.');
		assert.deepEqual(onScreen(), ['full-schedule']);
	} finally {
		await harness.close();
	}
});

test('own assignments that cannot be read after an offer leave the thanks and the page as they are', async () => {
	const mine = { canOffer: true, arranged: true, mine: true };
	const harness = await openNextTalkHarness({
		answerOffer: () => ({ status: 200, body: { hospitality: mine }, hospitalityAfter: mine }),
		beforeAssignments: async (number) => {
			if (number > 1) throw new TypeError('Failed to fetch');
		},
		temporaryPrefix: 'clm-participant-web-hospitality-own-failed-'
	});
	try {
		click(nodeWithText(openRow(harness, TALK_ROW), 'Provide hospitality'), 'Provide hospitality');
		harness.confirmDialog('Offer hospitality');
		await waitFor(() => harness.calls.assignments === 2, 'the read after the offer');
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.equal(harness.toastText.textContent, "Thank you. The coordinator can see that you'll provide hospitality.");
		assert.deepEqual(overviewRows(harness.overviewContent), [[TALK_ROW, 'You are providing hospitality']]);
	} finally {
		await harness.close();
	}
});

test('a late answer from before a withdrawal does not bring the host assignment back', async () => {
	const states = [{ canOffer: true, arranged: true, mine: true }, { canOffer: true, arranged: false, mine: false }];
	let answerFirst = null;
	const harness = await openNextTalkHarness({
		answerOffer: () => {
			const hospitality = states.shift();
			return { status: 200, body: { hospitality }, hospitalityAfter: hospitality };
		},
		beforeAssignments: async (number) => {
			if (number === 2) await new Promise((resolve) => { answerFirst = resolve; });
		},
		temporaryPrefix: 'clm-participant-web-hospitality-own-late-'
	});
	try {
		click(nodeWithText(openRow(harness, TALK_ROW), 'Provide hospitality'), 'Provide hospitality');
		harness.confirmDialog('Offer hospitality');
		await waitFor(() => answerFirst !== null, 'the read after the offer');
		click(nodeWithText(openRow(harness, TALK_ROW), 'Withdraw hospitality'), 'Withdraw hospitality');
		harness.confirmDialog('Withdraw offer');
		await waitFor(() => harness.calls.assignments === 3, 'the read after the withdrawal');
		const offered = () => overviewRows(harness.overviewContent)[0][1] === 'Offer hospitality';
		await waitFor(offered, 'the withdrawal');
		answerFirst();
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.ok(offered());
	} finally {
		await harness.close();
	}
});

test('when someone else offered first the web app says so and shows hospitality as arranged', async () => {
	const arrangedBySomeoneElse = { canOffer: true, arranged: true, mine: false };
	const harness = await openNextTalkHarness({
		answerOffer: () => ({
			status: 409,
			body: { code: 'hospitality_arranged', message: 'Someone has already offered hospitality for this speaker.' },
			hospitalityAfter: arrangedBySomeoneElse
		}),
		temporaryPrefix: 'clm-participant-web-next-talk-taken-'
	});
	try {
		click(nodeWithText(openRow(harness, TALK_ROW), 'Provide hospitality'), 'Provide hospitality');
		harness.confirmDialog('Offer hospitality');
		await waitFor(
			() => overviewRows(harness.overviewContent)[0]?.[1] === 'Title to be announced',
			'the overview to reload with hospitality arranged'
		);
		assert.equal(harness.calls.assignments, 2);
		const dialog = openRow(harness, TALK_ROW);
		assert.ok(nodeWithText(dialog, 'Hospitality is arranged.'));
		assert.equal(nodeWithText(dialog, 'Provide hospitality'), undefined);
		await waitFor(
			() => harness.toastText.textContent === 'Someone has already offered hospitality for this speaker.',
			'the reason to stay on screen after the reload'
		);
	} finally {
		await harness.close();
	}
});

const groupTwo = [{ id: 2, label: 'Group 2' }];

test('a publisher of another group is told which group looks after hospitality and gets no offer button', async () => {
	const harness = await openNextTalkHarness({
		answerOffer: () => { throw new Error('No offer can be made.'); },
		temporaryPrefix: 'clm-participant-web-next-talk-other-group-',
		initialHospitality: { canOffer: false, arranged: false, mine: false, groups: groupTwo }
	});
	try {
		assert.deepEqual(overviewRows(harness.overviewContent), [[TALK_ROW, 'Title to be announced']]);
		const dialog = openRow(harness, TALK_ROW);
		assert.ok(nodeWithText(dialog, 'Group 2 is looking after hospitality for this speaker.'));
		assert.equal(nodeWithText(dialog, 'Provide hospitality'), undefined);
		assert.equal(nodeWithText(dialog, 'Would you like to take the speaker for coffee or a meal?'), undefined);
	} finally {
		await harness.close();
	}
});

test('a publisher of the named group is asked, and a refusal after the groups changed shows what is current', async () => {
	const harness = await openNextTalkHarness({
		answerOffer: () => ({
			status: 403,
			body: { code: 'clm_hospitality_group_only', message: 'Only publishers in Group 2 can offer hospitality for this speaker.' },
			hospitalityAfter: { canOffer: false, arranged: false, mine: false, groups: groupTwo }
		}),
		temporaryPrefix: 'clm-participant-web-next-talk-own-group-',
		initialHospitality: { canOffer: true, arranged: false, mine: false, groups: groupTwo }
	});
	try {
		const asked = openRow(harness, TALK_ROW);
		assert.ok(nodeWithText(asked, 'Your group is looking after hospitality for this speaker.'));
		assert.ok(nodeWithText(asked, 'Would you like to take the speaker for coffee or a meal?'));
		click(nodeWithText(asked, 'Provide hospitality'), 'Provide hospitality');
		harness.confirmDialog('Offer hospitality');
		await waitFor(
			() => overviewRows(harness.overviewContent)[0]?.[1] === 'Title to be announced',
			'the overview to reload after the groups changed'
		);
		assert.equal(harness.calls.assignments, 2);
		const after = openRow(harness, TALK_ROW);
		assert.ok(nodeWithText(after, 'Group 2 is looking after hospitality for this speaker.'));
		assert.equal(nodeWithText(after, 'Provide hospitality'), undefined);
		await waitFor(
			() => harness.toastText.textContent === 'Only publishers in Group 2 can offer hospitality for this speaker.',
			'the reason to stay on screen after the reload'
		);
	} finally {
		await harness.close();
	}
});

test('a host outside the named groups is told before withdrawing that they could not offer again', async () => {
	const withdrawn = { canOffer: false, arranged: false, mine: false, groups: groupTwo };
	const harness = await openNextTalkHarness({
		answerOffer: () => ({ status: 200, body: { hospitality: withdrawn }, hospitalityAfter: withdrawn }),
		temporaryPrefix: 'clm-participant-web-next-talk-withdraw-outside-',
		// Ben offered before the coordinator named Group 2.
		initialHospitality: { canOffer: false, arranged: true, mine: true, groups: groupTwo }
	});
	try {
		click(nodeWithText(openRow(harness, TALK_ROW), 'Withdraw hospitality'), 'Withdraw hospitality');
		harness.confirmDialog('Withdraw offer');
		await waitFor(() => harness.calls.offers.length === 1, 'the withdrawal');
		assert.deepEqual(harness.calls.offers, [{ offer: false }]);
		assert.equal(
			harness.confirmationPrompts.at(-1),
			"Withdraw from providing hospitality? Group 2 is looking after hospitality for this speaker. If you withdraw, you can't offer again."
		);
		await waitFor(
			() => overviewRows(harness.overviewContent)[0]?.[1] === 'Title to be announced',
			'the withdrawal to show'
		);
		const dialog = openRow(harness, TALK_ROW);
		assert.ok(nodeWithText(dialog, 'Group 2 is looking after hospitality for this speaker.'));
		assert.equal(nodeWithText(dialog, 'Provide hospitality'), undefined);
	} finally {
		await harness.close();
	}
});

/** More and one of its pages: open() goes there as a tap on its row in More does. */
function morePage(target, idOfPage = target) {
	const content = new TestElement();
	const moreContent = new TestElement();
	const moreButton = new TestButtonElement();
	moreButton.dataset = { clmView: 'more' };
	moreButton.classList = { toggle() {} };
	const row = () => descendants(moreContent).find((node) => node.dataset?.clmMoreTarget === target);
	return {
		content,
		moreContent,
		row,
		elements: {
			extraElements: [[`#clm-${idOfPage}-content`, content], ['#clm-more-content', moreContent]],
			viewButtons: [moreButton]
		},
		openMore: () => moreButton.dispatchEvent({ type: 'click' }),
		open() {
			moreButton.dispatchEvent({ type: 'click' });
			click(row(), `${target} on More`);
			return content;
		}
	};
}

function hallPlan(overrides = {}) {
	return {
		canEdit: false,
		ownGroupId: 1,
		thisWeek: '2030-01-07',
		from: '2030-01-07',
		sharedCongregation: 'Riverton South',
		groups: [{ id: 1, label: 'Group 1' }, { id: 2, label: 'Group 2' }],
		weeks: [
			{
				weekStart: '2030-01-07',
				cleaning: { groupId: 1, shared: false, label: 'Group 1' },
				gardening: { groupId: 2, shared: false, label: 'Group 2' }
			},
			{
				weekStart: '2030-01-14',
				cleaning: { groupId: null, shared: true, label: 'Riverton South' },
				gardening: null
			}
		],
		...overrides
	};
}

async function openHallDutyHarness(plan, temporaryPrefix) {
	const calls = { saves: [], planReads: 0 };
	let current = plan;
	const hallCleaning = morePage('hall-cleaning');
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		...hallCleaning.elements,
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			const json = (body, status = 200) => new Response(JSON.stringify(body), {
				headers: { 'Content-Type': 'application/json' },
				status
			});
			if (pathname.endsWith('/me')) return json(participantProfile());
			if (pathname.endsWith('/messages')) return json({ messages: [] });
			if (pathname.endsWith('/assignments')) {
				return json(overviewResponse([overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' })]));
			}
			if (pathname.endsWith('/hall-duties') && options.method === 'PUT') {
				calls.saves.push(JSON.parse(options.body));
				current = {
					...current,
					weeks: [{ ...current.weeks[0], cleaning: { groupId: 2, shared: false, label: 'Group 2' } }, current.weeks[1]]
				};
				return json(current);
			}
			if (pathname.endsWith('/hall-duties')) {
				calls.planReads += 1;
				return json(current);
			}
			if (pathname.endsWith('/territory-servant')) return json(territoryFixture.notServant);
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview with the hall cleaning plan',
		temporaryPrefix
	});
	return { ...harness, calls, hallCleaning };
}

/** The rows of the hall's cleaning and gardening under Coming up. */
const hallDutyRows = (harness) => overviewRows(harness.overviewContent)
	.filter(([title]) => /cleaning|Gardening/i.test(title));

test('the overview says when the person\'s group cleans the hall this week', async () => {
	const harness = await openHallDutyHarness(hallPlan(), 'clm-participant-web-hall-duty-');
	try {
		assert.deepEqual(hallDutyRows(harness), [['Hall cleaning', 'Your group, this week']]);
		const dialog = openRow(harness, 'Hall cleaning');
		assert.ok(nodeWithText(dialog, 'Your group cleans the hall this week.'));
		assert.ok(nodeWithText(dialog, '7–13 January 2030'));
		// Someone who cannot edit gets no planner.
		harness.hallCleaning.openMore();
		assert.ok(harness.hallCleaning.moreContent.children.length > 0);
		assert.equal(harness.hallCleaning.row(), undefined);
	} finally {
		await harness.close();
	}
});

test('the overview already has next week\'s hall duty, which a reminder on the Sunday is about', async () => {
	const shared = { groupId: null, shared: true, label: 'Riverton South' };
	const own = { groupId: 1, shared: false, label: 'Group 1' };
	const harness = await openHallDutyHarness(hallPlan({
		weeks: [
			{ weekStart: '2030-01-07', cleaning: shared, gardening: null },
			{ weekStart: '2030-01-14', cleaning: own, gardening: own }
		]
	}), 'clm-participant-web-hall-next-');
	try {
		assert.deepEqual(hallDutyRows(harness), [['Hall cleaning and gardening', 'Your group, next week']], 'this week is another congregation\'s');
		const dialog = openRow(harness, 'Hall cleaning and gardening');
		assert.ok(nodeWithText(dialog, 'Your group does the hall cleaning and the gardening next week.'));
		assert.ok(nodeWithText(dialog, '14–20 January 2030'));
	} finally {
		await harness.close();
	}
});

/** Group 1 has nothing in the week of 7 January 2030 and the cleaning in the week after. */
function nextWeekHallPlan(overrides = {}) {
	return hallPlan({
		weeks: [
			{ weekStart: '2030-01-07', cleaning: { groupId: null, shared: true, label: 'Riverton South' }, gardening: null },
			{ weekStart: '2030-01-14', cleaning: { groupId: 1, shared: false, label: 'Group 1' }, gardening: null }
		],
		...overrides
	});
}

test('an overview left open since the week before says this week once the week has come', async () => {
	const harness = await openHallDutyHarness(nextWeekHallPlan(), 'clm-participant-web-hall-left-open-');
	const actualNow = Date.now;
	const comeBackAt = (utc) => {
		Date.now = () => Date.parse(utc);
		try {
			harness.leaveAndComeBack();
		} finally {
			Date.now = actualNow;
		}
	};
	try {
		assert.deepEqual(hallDutyRows(harness), [['Hall cleaning', 'Your group, next week']]);
		assert.equal(heroTexts(harness.overviewContent)[1], 'Bible reading');
		// Sunday evening in the congregation, then its Monday, which starts at 22:00 UTC.
		comeBackAt('2030-01-13T21:59:00Z');
		assert.deepEqual(hallDutyRows(harness), [['Hall cleaning', 'Your group, next week']]);
		assert.deepEqual(
			heroTexts(harness.overviewContent).slice(0, 3),
			['Coming up for you', 'Hall cleaning', 'Your group, next week'],
			'the part of Saturday is over, and the header has the cleaning instead of "Nothing coming up"'
		);
		comeBackAt('2030-01-13T22:00:00Z');
		assert.deepEqual(hallDutyRows(harness), [['Hall cleaning', 'Your group, this week']]);
		// The same day again: nothing is drawn.
		const page = harness.overviewContent.children.slice();
		comeBackAt('2030-01-14T06:00:00Z');
		assert.deepEqual(harness.overviewContent.children.map((node, index) => node === page[index]), page.map(() => true));
		// The week after, it is over.
		comeBackAt('2030-01-21T06:00:00Z');
		assert.deepEqual(hallDutyRows(harness), []);
		// Nothing was read again (a request is signed first).
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.equal(harness.calls.planReads, 1);
	} finally {
		await harness.close();
	}
});

test('no hall cleaning row shows when the person\'s group has nothing this week or next', async () => {
	const own = { groupId: 2, shared: false, label: 'Group 2' };
	const harness = await openHallDutyHarness(hallPlan({
		ownGroupId: 2,
		weeks: [
			{ weekStart: '2030-01-07', cleaning: { groupId: null, shared: true, label: 'Riverton South' }, gardening: null },
			{ weekStart: '2030-01-14', cleaning: null, gardening: { groupId: 1, shared: false, label: 'Group 1' } },
			{ weekStart: '2030-01-21', cleaning: own, gardening: own }
		]
	}), 'clm-participant-web-hall-none-');
	try {
		assert.deepEqual(hallDutyRows(harness), []);
	} finally {
		await harness.close();
	}
});

test('a cleaning coordinator saves only the weeks they changed', async () => {
	const harness = await openHallDutyHarness(hallPlan({ canEdit: true }), 'clm-participant-web-hall-plan-');
	try {
		harness.hallCleaning.openMore();
		assert.ok(nodeWithText(harness.hallCleaning.row(), 'Group 1'), 'whose turn it is this week');
		const page = harness.hallCleaning.open();
		const selects = descendants(page).filter((node) => node.className === 'clm-hall-plan-select');
		assert.equal(selects.length, 4);
		assert.deepEqual(selects.map((select) => select.value), ['1', '2', 'shared', '']);
		selects[0].value = '2';
		click(nodeWithText(page, 'Save hall cleaning plan'), 'Save hall cleaning plan');
		await waitFor(() => harness.calls.saves.length === 1, 'the plan to be saved');
		assert.deepEqual(harness.calls.saves, [{ weeks: [{ weekStart: '2030-01-07', cleaning: 2, gardening: 2 }] }]);
		await waitFor(() => harness.toastText.textContent === 'Saved 1 week of the hall cleaning plan.', 'the saved note');
		assert.equal(page.hidden, false, 'the plan stays open');
		assert.deepEqual(
			descendants(page).filter((node) => node.className === 'clm-hall-plan-select').map((select) => select.value),
			['2', '2', 'shared', '']
		);
		// Group 1 no longer cleans this week, so its row is gone.
		assert.deepEqual(hallDutyRows(harness), []);
	} finally {
		await harness.close();
	}
});

const hallFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-hall-duties-v2.json', import.meta.url), 'utf8'));

async function openHallFixtureHarness(temporaryPrefix) {
	const calls = { saves: [], fills: [] };
	// The fixture's weeks, moved to the harness's "this week".
	const shift = (weekStart) => ({ '2026-10-12': '2030-01-07', '2026-10-19': '2030-01-14', '2026-10-26': '2030-01-21', '2026-11-02': '2030-01-28' })[weekStart] ?? weekStart;
	const plan = {
		...hallFixture.plan,
		thisWeek: '2030-01-07',
		from: '2030-01-07',
		weeks: hallFixture.plan.weeks.map((week) => ({ ...week, weekStart: shift(week.weekStart) }))
	};
	const hallCleaning = morePage('hall-cleaning');
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		...hallCleaning.elements,
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) {
				return jsonResponse(overviewResponse([overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' })]));
			}
			if (pathname.endsWith('/hall-duties/fill') && options.method === 'POST') {
				calls.fills.push(JSON.parse(options.body));
				return jsonResponse({ ...plan, filled: hallFixture.fill.filled });
			}
			if (pathname.endsWith('/hall-duties') && options.method === 'PUT') {
				calls.saves.push(JSON.parse(options.body));
				return jsonResponse(plan);
			}
			if (pathname.endsWith('/hall-duties')) return jsonResponse(plan);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview with the hall cleaning plan',
		temporaryPrefix
	});
	return { ...harness, calls, hallCleaning };
}

test('a cleaning coordinator gives weeks to the hall\'s other congregations and fills a pattern', async () => {
	const harness = await openHallFixtureHarness('clm-participant-web-hall-v2-');
	try {
		// Group 1 cleans this week; a congregation's week is never the group's.
		assert.deepEqual(hallDutyRows(harness), [['Hall cleaning', 'Your group, this week']]);
		const page = harness.hallCleaning.open();
		const selects = descendants(page).filter((node) => node.className === 'clm-hall-plan-select');
		assert.equal(selects.length, 8);
		assert.deepEqual(selects.map((select) => select.value), ['1', 'c:1', 'c:2', 'c:2', '3', '', '', '']);
		assert.deepEqual(
			descendants(selects[6]).map((option) => [option.value, option.textContent]),
			[['', 'Not planned'], ['1', 'Group 1'], ['2', 'Group 2'], ['c:1', 'Lakeside Demo Congregation'], ['c:2', 'Hillview Demo Congregation']]
		);
		selects[6].value = '2';
		selects[7].value = 'c:2';
		click(nodeWithText(page, 'Save hall cleaning plan'), 'Save hall cleaning plan');
		await waitFor(() => harness.calls.saves.length === 1, 'the plan to be saved');
		assert.deepEqual(harness.calls.saves, [{ weeks: [{ weekStart: '2030-01-28', cleaning: 2, gardening: { congregationId: 2 } }] }]);

		const fillSelects = descendants(page).filter((node) => node.className === 'clm-hall-fill-select');
		// First week, how many weeks, duties, then two turns.
		assert.equal(fillSelects.length, 5);
		assert.equal(fillSelects[0].value, '2030-01-21');
		fillSelects[1].value = '4';
		fillSelects[3].value = '2';
		fillSelects[4].value = 'c:1';
		click(nodeWithText(page, 'Fill unplanned weeks'), 'Fill unplanned weeks');
		await waitFor(() => harness.calls.fills.length === 1, 'the pattern to be sent');
		assert.deepEqual(harness.calls.fills, [{ ...hallFixture.fill.request, from: '2030-01-21' }]);
		await waitFor(() => harness.toastText.textContent === `Filled ${hallFixture.fill.filled} duties. Weeks already planned kept their choice.`, 'the filled note');
	} finally {
		await harness.close();
	}
});

function jsonResponse(body, status = 200) {
	return new Response(JSON.stringify(body), {
		headers: { 'Content-Type': 'application/json' },
		status
	});
}

function servantWith(edit) {
	const servant = JSON.parse(JSON.stringify(territoryFixture.servant));
	edit(servant);
	return servant;
}

/**
 * A connected publisher's app, with Territories. Every territory request is
 * recorded; `answer` replies to the ones after GET territory-servant.
 */
async function openTerritoryHarness({ servant = territoryFixture.servant, answer = () => null, servantAnswer = () => null, navigatorExtras = {}, temporaryPrefix }) {
	const calls = { servantLoads: 0, writes: [], reads: [] };
	let current = servant;
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const territoriesNav = new TestElement();
	territoriesNav.hidden = true;
	const refreshButton = new TestButtonElement();
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['#clm-territories-content', territoriesContent],
			['#clm-territories-nav', territoriesNav],
			['#clm-refresh', refreshButton]
		],
		navigatorExtras,
		fetchImpl: async (url, options) => {
			const parsed = new URL(String(url));
			const pathname = parsed.pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse([]));
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/inbox') || pathname.endsWith('/reports')) return jsonResponse({}, 404);
			const route = pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'territory-servant') {
				calls.servantLoads += 1;
				return (await servantAnswer(calls.servantLoads)) ?? jsonResponse(current);
			}
			if (options.method === 'POST') {
				calls.writes.push({ route, body: options.body === undefined ? undefined : JSON.parse(options.body) });
			} else {
				calls.reads.push({ route, query: Object.fromEntries(parsed.searchParams) });
			}
			const reply = await answer(route, { setServant: (next) => { current = next; } });
			if (reply) return reply;
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ subtitle }) => (
			subtitle.textContent.includes('Updated')
			&& calls.servantLoads > 0
			&& (servant?.isTerritoryServant ? !territoriesNav.hidden && territoriesContent.children.length > 0 : true)
		),
		readyDescription: 'the overview with the territory servant tools',
		temporaryPrefix
	});
	return {
		...harness,
		calls,
		territoriesContent,
		territoriesNav,
		refresh: () => refreshButton.dispatchEvent({ type: 'click' })
	};
}

function articlesWithTitle(root, title) {
	return descendants(root).filter((node) => (
		node.className?.startsWith('clm-territory-item') &&
		node.children?.[0]?.textContent === title
	));
}

/** The first request or card with this title; requests come first. */
function articleWithTitle(root, title) {
	return articlesWithTitle(root, title)[0];
}

/** The card (not the request) with this title. */
function cardArticle(root, title) {
	return articlesWithTitle(root, title).find((node) => nodeWithText(node, 'Open card') !== undefined);
}

/** The select that offers this value. */
function selectOffering(root, value) {
	return descendants(root).find((node) => (
		node.children?.length > 0 &&
		node.children.every((child) => typeof child.value === 'string') &&
		node.children.some((child) => child.value === value)
	));
}

function click(node, description) {
	assert.ok(node, `${description} is on screen`);
	node.dispatchEvent({ type: 'click' });
}

test('a publisher who is not a territory servant gets no Territories', async () => {
	const harness = await openTerritoryHarness({
		servant: territoryFixture.notServant,
		temporaryPrefix: 'clm-participant-web-not-servant-'
	});
	try {
		assert.equal(harness.calls.servantLoads, 1);
		assert.equal(harness.territoriesNav.hidden, true);
		assert.equal(harness.territoriesContent.hidden, true);
		assert.deepEqual(harness.territoriesContent.children, []);
	} finally {
		await harness.close();
	}
});

test('a territory servant sees the requests, every card with who has it, and the S-13', async () => {
	const harness = await openTerritoryHarness({ temporaryPrefix: 'clm-participant-web-servant-' });
	try {
		const content = harness.territoriesContent;
		assert.equal(harness.territoriesNav.hidden, false);
		assert.deepEqual(sectionTitles(content), ['Card requests', 'All cards', 'S-13 territory record']);
		for (const text of [
			'Out: Group 1 since 2 Nov 2029',
			'Out: circuit overseer Brother Visiting since 15 Dec 2029',
			'Available',
			'Not given out by a group',
			'For Group 2',
			'Asked on 30 Dec 2029',
			'Decided recently (1)',
			'Territory 1 · Hollybank for Group 1: Declined on 20 Dec 2029',
			'Service year 2030'
		]) {
			assert.ok(nodeWithText(content, text), text);
		}
		// A note keeps its line break; the style shows it on two lines.
		assert.equal(nodeWithText(content, 'Note: Need a card for Saturday\nNorth side please')?.className, 'clm-territory-note');
		// Open requests come first; the declined one is only in the summary.
		const anyCard = articleWithTitle(content, 'Any free card');
		assert.ok(nodeWithText(anyCard, 'Approve'));
		assert.ok(nodeWithText(anyCard, 'Decline'));
		assert.equal(cardArticle(content, 'Territory 1 · Hollybank')?.children[1].textContent, 'Out: Group 1 since 2 Nov 2029');
	} finally {
		await harness.close();
	}
});

test('a request for any card with no free card of that group says to choose one in WordPress', async () => {
	const servant = servantWith((raw) => {
		raw.cardStates[2].issuable = false;
		raw.cardStates[2].holder = { type: 'group', name: 'Group 2', since: '2029-12-31', isYou: false };
	});
	const harness = await openTerritoryHarness({ servant, temporaryPrefix: 'clm-participant-web-no-free-card-' });
	try {
		const anyCard = articleWithTitle(harness.territoriesContent, 'Any free card');
		assert.ok(nodeWithText(anyCard, 'No free card for this group. Choose one in WordPress.'));
		assert.equal(nodeWithText(anyCard, 'Approve'), undefined);
		assert.ok(nodeWithText(anyCard, 'Decline'));
	} finally {
		await harness.close();
	}
});

test('a publisher\'s own request offers a free card of another group', async () => {
	// The publisher is in Group 1, whose only card is out; Group 2's card is free.
	const servant = servantWith((raw) => {
		raw.requests[0] = { ...raw.requests[0], groupId: 1, participantId: 'p-pub1', requesterName: 'Publisher One' };
	});
	const harness = await openTerritoryHarness({
		servant,
		answer: (route) => (route.endsWith('/approve') ? jsonResponse(territoryFixture.approveResponse) : null),
		temporaryPrefix: 'clm-participant-web-own-request-any-group-'
	});
	try {
		const content = harness.territoriesContent;
		const anyCard = articleWithTitle(content, 'Any free card');
		assert.equal(nodeWithText(anyCard, 'No free card for this group. Choose one in WordPress.'), undefined);
		click(nodeWithText(anyCard, 'Approve'), 'Approve');
		const picker = selectOffering(articleWithTitle(content, 'Any free card'), 'terr-3');
		assert.deepEqual(picker.children.map((option) => option.value), ['terr-3']);
		click(descendants(articleWithTitle(content, 'Any free card')).filter((node) => node.textContent === 'Approve').at(-1), 'the form\'s Approve');
		await waitFor(() => harness.calls.writes.length === 1, 'the approval');
		assert.equal(harness.calls.writes[0].route, 'territory-servant/requests/req-1/approve');
		assert.equal(harness.calls.writes[0].body.territoryId, 'terr-3');
	} finally {
		await harness.close();
	}
});

test('a publisher\'s own request with every card out does not blame the group', async () => {
	const servant = servantWith((raw) => {
		raw.requests[0] = { ...raw.requests[0], groupId: 1, participantId: 'p-pub1', requesterName: 'Publisher One' };
		raw.cardStates[2].issuable = false;
		raw.cardStates[2].holder = { type: 'group', name: 'Group 2', since: '2029-12-31', isYou: false };
	});
	const harness = await openTerritoryHarness({ servant, temporaryPrefix: 'clm-participant-web-own-request-no-card-' });
	try {
		const anyCard = articleWithTitle(harness.territoriesContent, 'Any free card');
		assert.ok(nodeWithText(anyCard, 'No free card to give out. Choose one in WordPress.'));
		assert.equal(nodeWithText(anyCard, 'Approve'), undefined);
		assert.ok(nodeWithText(anyCard, 'Decline'));
	} finally {
		await harness.close();
	}
});

test('approving and declining send the exact contract bodies to the servant routes', async () => {
	const harness = await openTerritoryHarness({
		answer: (route) => {
			if (route.endsWith('/approve')) return jsonResponse(territoryFixture.approveResponse);
			if (route.endsWith('/decline')) return jsonResponse(territoryFixture.declineResponse);
			return null;
		},
		temporaryPrefix: 'clm-participant-web-servant-requests-'
	});
	try {
		const content = harness.territoriesContent;
		click(nodeWithText(articleWithTitle(content, 'Any free card'), 'Approve'), 'Approve');
		const picker = selectOffering(articleWithTitle(content, 'Any free card'), 'terr-3');
		assert.equal(picker.value, 'terr-3');
		click(descendants(articleWithTitle(content, 'Any free card')).filter((node) => node.textContent === 'Approve').at(-1), 'the form\'s Approve');
		await waitFor(() => harness.toastText.textContent === 'Request approved. Territory 3 is out to Group 2.', 'the approval');
		assert.deepEqual(harness.calls.writes, [{ route: 'territory-servant/requests/req-1/approve', body: territoryFixture.approveOpenEndedRequest }]);
		assert.equal(harness.calls.servantLoads, 2, 'The list is loaded again after a change.');

		click(nodeWithText(articleWithTitle(content, 'Territory 3 · Knoll · Business'), 'Approve'), 'Approve');
		click(descendants(articleWithTitle(content, 'Territory 3 · Knoll · Business')).filter((node) => node.textContent === 'Approve').at(-1), 'the form\'s Approve');
		await waitFor(() => harness.calls.writes.length === 2 && harness.calls.servantLoads === 3, 'the second approval');
		await waitFor(() => nodeWithText(articleWithTitle(content, 'Territory 3 · Knoll · Business'), 'Decline') !== undefined, 'the list drawn again');
		assert.deepEqual(harness.calls.writes[1], { route: 'territory-servant/requests/req-2/approve', body: territoryFixture.approveSpecificCardRequest });

		click(nodeWithText(articleWithTitle(content, 'Territory 3 · Knoll · Business'), 'Decline'), 'Decline');
		assert.ok(nodeWithText(content, 'Decline this request? The group can ask again.'));
		click(descendants(articleWithTitle(content, 'Territory 3 · Knoll · Business')).filter((node) => node.textContent === 'Decline').at(-1), 'the form\'s Decline');
		await waitFor(() => harness.toastText.textContent === 'Request declined.', 'the decline');
		assert.deepEqual(harness.calls.writes[2], { route: 'territory-servant/requests/req-2/decline', body: undefined });
	} finally {
		await harness.close();
	}
});

test('a card opens with its checked map, and Give out and Mark returned send the exact contract bodies', async () => {
	const jpeg = new Uint8Array(64);
	jpeg.set([0xff, 0xd8], 0);
	jpeg.set([0xff, 0xd9], 62);
	const revision = Buffer.from(await webcrypto.subtle.digest('SHA-256', jpeg)).toString('hex');
	const cards = {
		'terr-1': { ...territoryFixture.card, mapCard: { ...territoryFixture.card.mapCard, byteSize: jpeg.length, revision } },
		'terr-3': { ...territoryFixture.card, territoryId: 'terr-3', number: 3, locality: 'Knoll', hasPreview: false, mapCard: null, highlightedRoads: [] }
	};
	const harness = await openTerritoryHarness({
		answer: (route) => {
			const card = /^territory-servant\/cards\/([^/]+)$/.exec(route);
			if (card) return jsonResponse(cards[card[1]]);
			if (route === 'territory-servant/cards/terr-1/preview') {
				return new Response(jpeg, { headers: { 'Content-Type': 'image/jpeg' } });
			}
			if (route.endsWith('/issue')) return jsonResponse(territoryFixture.issueResponse);
			if (route.endsWith('/return')) return jsonResponse(territoryFixture.returnResponse);
			return null;
		},
		temporaryPrefix: 'clm-participant-web-servant-cards-'
	});
	try {
		const content = harness.territoriesContent;
		click(nodeWithText(cardArticle(content, 'Territory 1 · Hollybank'), 'Open card'), 'Open card');
		await waitFor(() => descendants(content).some((node) => node.className === 'clm-territory-map'), 'the map');
		const map = descendants(content).find((node) => node.className === 'clm-territory-map');
		assert.match(map.src, /^blob:/);
		assert.equal(map.alt, 'Map of territory 1');
		assert.ok(nodeWithText(content, 'Knoll Falls Road'));
		assert.deepEqual(harness.calls.reads.map((read) => read.route), ['territory-servant/cards/terr-1', 'territory-servant/cards/terr-1/preview']);

		click(nodeWithText(content, 'Mark returned'), 'Mark returned');
		const returned = descendants(content).find((node) => node.type === 'date');
		assert.equal(returned.value, '2030-01-01');
		assert.equal(returned.min, '2029-11-02');
		click(descendants(content).filter((node) => node.textContent === 'Mark returned').at(-1), 'the form\'s Mark returned');
		await waitFor(() => harness.toastText.textContent === 'Territory 1 is marked returned.', 'the return');
		assert.deepEqual(harness.calls.writes, [{ route: 'territory-servant/cards/terr-1/return', body: territoryFixture.returnRequest }]);

		click(nodeWithText(content, 'Back to all cards'), 'Back');
		click(nodeWithText(cardArticle(content, 'Territory 3 · Knoll'), 'Open card'), 'Open card');
		await waitFor(() => nodeWithText(content, 'This card has no saved map yet. Save one in WordPress.') !== undefined, 'the card without a map');
		click(nodeWithText(content, 'Give out'), 'Give out');
		const giveTo = selectOffering(content, 'circuit_overseer');
		assert.deepEqual(giveTo.children.map((option) => option.textContent), ['Group 2', 'Circuit overseer']);
		click(descendants(content).filter((node) => node.textContent === 'Give out').at(-1), 'the form\'s Give out');
		await waitFor(() => harness.calls.writes.length === 2 && harness.toastText.textContent === 'Territory 3 is out to Group 2.', 'the group give-out');
		assert.deepEqual(harness.calls.writes[1], { route: 'territory-servant/cards/terr-3/issue', body: territoryFixture.issueGroupRequest });

		click(nodeWithText(content, 'Give out'), 'Give out');
		const again = selectOffering(content, 'circuit_overseer');
		again.value = 'circuit_overseer';
		again.dispatchEvent({ type: 'change' });
		descendants(content).find((node) => node.type === 'text').value = 'Brother Visiting';
		click(descendants(content).filter((node) => node.textContent === 'Give out').at(-1), 'the form\'s Give out');
		await waitFor(() => harness.calls.writes.length === 3, 'the circuit overseer give-out');
		assert.deepEqual(harness.calls.writes[2], { route: 'territory-servant/cards/terr-3/issue', body: territoryFixture.issueCircuitOverseerRequest });
	} finally {
		await harness.close();
	}
});

// WordPress's REST routes send every code with the clm_ prefix; the contract leaves it out.
for (const code of ['clm_territory_servant_required', 'territory_servant_required']) {
	test(`when the territory servant tick is removed the tools go away on the next request (${code})`, async () => {
		const harness = await openTerritoryHarness({
			answer: (route) => route.endsWith('/decline')
				? jsonResponse({ code, message: 'Only territory servants can do this.' }, 403)
				: null,
			temporaryPrefix: `clm-participant-web-servant-removed-${code}-`
		});
		try {
			click(nodeWithText(articleWithTitle(harness.territoriesContent, 'Any free card'), 'Decline'), 'Decline');
			click(descendants(articleWithTitle(harness.territoriesContent, 'Any free card')).filter((node) => node.textContent === 'Decline').at(-1), 'the form\'s Decline');
			await waitFor(() => harness.toastText.textContent === 'This device can no longer manage territories.', 'the end of the tools');
			assert.equal(harness.territoriesNav.hidden, true);
			assert.deepEqual(harness.territoriesContent.children, []);
			assert.equal(harness.toast.getAttribute('role'), 'alert');
		} finally {
			await harness.close();
		}
	});
}

test('a change someone else made first refreshes the list and says so', async () => {
	const harness = await openTerritoryHarness({
		answer: (route, { setServant }) => {
			if (!route.endsWith('/approve')) return null;
			setServant(servantWith((raw) => {
				raw.requests[1].status = 'approved';
				raw.requests[1].resolvedAt = '2030-01-01 11:00:00';
			}));
			return jsonResponse({ code: 'request_not_open', message: 'This request was already answered.' }, 409);
		},
		temporaryPrefix: 'clm-participant-web-servant-conflict-'
	});
	try {
		click(nodeWithText(articleWithTitle(harness.territoriesContent, 'Territory 3 · Knoll · Business'), 'Approve'), 'Approve');
		click(descendants(articleWithTitle(harness.territoriesContent, 'Territory 3 · Knoll · Business')).filter((node) => node.textContent === 'Approve').at(-1), 'the form\'s Approve');
		await waitFor(() => harness.toastText.textContent === 'This request was already answered. The list was refreshed.', 'the refreshed list');
		assert.equal(harness.calls.servantLoads, 2);
		// Only the card is left; the request is no longer open.
		assert.deepEqual(articlesWithTitle(harness.territoriesContent, 'Territory 3 · Knoll'), [cardArticle(harness.territoriesContent, 'Territory 3 · Knoll')]);
		assert.ok(nodeWithText(harness.territoriesContent, 'Decided recently (2)'));
	} finally {
		await harness.close();
	}
});

test('a request for a card that is out offers only Decline and says why', async () => {
	const servant = servantWith((raw) => {
		raw.cardStates[2] = { territoryId: 'terr-3', groupId: 2, issuable: false, holder: { type: 'group', name: 'Group 2', since: '2029-12-31', isYou: false } };
	});
	const harness = await openTerritoryHarness({ servant, temporaryPrefix: 'clm-participant-web-named-card-out-' });
	try {
		const named = articleWithTitle(harness.territoriesContent, 'Territory 3 · Knoll · Business');
		assert.ok(nodeWithText(named, 'Territory 3 is out. Decline it, or mark the card returned first.'));
		assert.equal(nodeWithText(named, 'Approve'), undefined);
		assert.ok(nodeWithText(named, 'Decline'));
	} finally {
		await harness.close();
	}
});

test('WordPress\'s reason for a refused change is shown, and the list is loaded again', async () => {
	const refusals = [
		// As WordPress sends it, and as the contract names it.
		{ code: 'clm_slot_conflict', message: 'Territory is already assigned.' },
		{ code: 'request_group_mismatch', message: 'This card belongs to another group.' },
		{ code: 'some_other_conflict', message: 'Not shown.' }
	];
	let refused = 0;
	const harness = await openTerritoryHarness({
		answer: (route) => route.endsWith('/approve') ? jsonResponse(refusals[refused++], 409) : null,
		temporaryPrefix: 'clm-participant-web-servant-refused-'
	});
	try {
		const approveNamed = async (expected, loads) => {
			const named = articleWithTitle(harness.territoriesContent, 'Territory 3 · Knoll · Business');
			click(nodeWithText(named, 'Approve'), 'Approve');
			click(descendants(named).filter((node) => node.textContent === 'Approve').at(-1), 'the form\'s Approve');
			await waitFor(() => harness.calls.servantLoads === loads && harness.toastText.textContent === expected, expected);
		};
		await approveNamed('Territory is already assigned. The list was refreshed.', 2);
		await approveNamed('This card belongs to another group. The list was refreshed.', 3);
		await approveNamed('Something changed, so the list was refreshed.', 4);
		assert.equal(harness.toast.getAttribute('role'), 'alert');
	} finally {
		await harness.close();
	}
});

test('request times are shown as the site\'s dates', async () => {
	const servant = servantWith((raw) => {
		// UTC+2: 23:30 UTC is 01:30 the next morning at the congregation.
		raw.requests[0].createdAt = '2029-12-29 23:30:00';
		raw.requests[2].resolvedAt = '2029-12-19 22:30:00';
	});
	const harness = await openTerritoryHarness({ servant, temporaryPrefix: 'clm-participant-web-servant-dates-' });
	try {
		assert.ok(nodeWithText(articleWithTitle(harness.territoriesContent, 'Any free card'), 'Asked on 30 Dec 2029'));
		assert.ok(nodeWithText(harness.territoriesContent, 'Territory 1 · Hollybank for Group 1: Declined on 20 Dec 2029'));
	} finally {
		await harness.close();
	}
});

test('a card and its map arriving later leave an open Mark returned form as it is', async () => {
	const jpeg = new Uint8Array(64);
	jpeg.set([0xff, 0xd8], 0);
	jpeg.set([0xff, 0xd9], 62);
	const revision = Buffer.from(await webcrypto.subtle.digest('SHA-256', jpeg)).toString('hex');
	let releaseCard;
	let releaseMap;
	const cardArrives = new Promise((resolve) => { releaseCard = resolve; });
	const mapArrives = new Promise((resolve) => { releaseMap = resolve; });
	const harness = await openTerritoryHarness({
		answer: async (route) => {
			if (route === 'territory-servant/cards/terr-1') {
				await cardArrives;
				return jsonResponse({ ...territoryFixture.card, mapCard: { ...territoryFixture.card.mapCard, byteSize: jpeg.length, revision } });
			}
			if (route === 'territory-servant/cards/terr-1/preview') {
				await mapArrives;
				return new Response(jpeg, { headers: { 'Content-Type': 'image/jpeg' } });
			}
			if (route.endsWith('/return')) return jsonResponse(territoryFixture.returnResponse);
			return null;
		},
		temporaryPrefix: 'clm-participant-web-servant-map-later-'
	});
	try {
		const content = harness.territoriesContent;
		click(nodeWithText(cardArticle(content, 'Territory 1 · Hollybank'), 'Open card'), 'Open card');
		assert.ok(nodeWithText(content, 'Loading the card…'));
		click(nodeWithText(content, 'Mark returned'), 'Mark returned');
		const date = descendants(content).find((node) => node.type === 'date');
		date.value = '2029-12-31';

		releaseCard();
		await waitFor(() => nodeWithText(content, 'Knoll Falls Road') !== undefined && harness.calls.reads.length === 2, 'the card');
		assert.equal(descendants(content).find((node) => node.type === 'date'), date, 'The form is still open.');
		releaseMap();
		await waitFor(() => descendants(content).some((node) => node.className === 'clm-territory-map'), 'the map');
		assert.equal(descendants(content).find((node) => node.type === 'date'), date, 'The form is still open.');
		assert.equal(date.value, '2029-12-31');
		assert.equal(descendants(content).filter((node) => node.textContent === 'Mark returned').length, 1, 'Only the form\'s button is there.');

		click(descendants(content).filter((node) => node.textContent === 'Mark returned').at(-1), 'the form\'s Mark returned');
		await waitFor(() => harness.toastText.textContent === 'Territory 1 is marked returned.', 'the return');
		assert.deepEqual(harness.calls.writes, [{ route: 'territory-servant/cards/terr-1/return', body: { dateCompleted: '2029-12-31' } }]);
	} finally {
		await harness.close();
	}
});

test('a refresh that cannot load the territory tools keeps the last list; only WordPress\'s "no" removes it', async () => {
	const answers = {
		2: () => jsonResponse({ code: 'internal_error', message: 'Try again.' }, 503),
		3: () => jsonResponse({ contractVersion: 1, isTerritoryServant: true }),
		4: () => jsonResponse({ code: 'rest_no_route', message: 'No route was found.' }, 404)
	};
	const harness = await openTerritoryHarness({
		servantAnswer: (load) => answers[load]?.() ?? null,
		temporaryPrefix: 'clm-participant-web-servant-refresh-'
	});
	try {
		const kept = /^Updated .+\. The territory tools could not be refreshed, so they show the last list\.$/;
		for (const load of [2, 3]) {
			harness.refresh();
			await waitFor(() => harness.calls.servantLoads === load && kept.test(harness.toastText.textContent), `refresh ${load}`);
			assert.equal(harness.territoriesNav.hidden, false);
			assert.ok(nodeWithText(harness.territoriesContent, 'All cards'));
			assert.equal(harness.toast.getAttribute('role'), 'status');
		}
		// The route is missing (an older plugin): the tools go.
		harness.refresh();
		await waitFor(() => harness.calls.servantLoads === 4 && harness.territoriesNav.hidden, 'the tools to go');
		assert.deepEqual(harness.territoriesContent.children, []);
		assert.match(harness.subtitle.textContent, /Updated [^.]+\.$/);
		assert.equal(harness.toastText.textContent, '', 'and no warning about the territory tools');
		// And back when WordPress answers again.
		harness.refresh();
		await waitFor(() => harness.calls.servantLoads === 5 && !harness.territoriesNav.hidden, 'the tools to return');
	} finally {
		await harness.close();
	}
});

for (const code of ['clm_territory_servant_required', 'territory_servant_required']) {
	test(`a refused territory servant request at refresh removes the tools (${code})`, async () => {
		const harness = await openTerritoryHarness({
			servantAnswer: (load) => load === 2 ? jsonResponse({ code, message: 'Only territory servants can do this.' }, 403) : null,
			temporaryPrefix: `clm-participant-web-servant-refresh-refused-${code}-`
		});
		try {
			assert.equal(harness.territoriesNav.hidden, false);
			harness.refresh();
			await waitFor(() => harness.calls.servantLoads === 2 && harness.territoriesNav.hidden, 'the tools to go');
			assert.deepEqual(harness.territoriesContent.children, []);
		} finally {
			await harness.close();
		}
	});
}

test('Share S-13 PDF fetches the signed record and hands the named PDF to the share sheet', async () => {
	const shared = [];
	const pdf = new TextEncoder().encode('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF\n');
	const harness = await openTerritoryHarness({
		navigatorExtras: {
			canShare: ({ files }) => files.length === 1,
			share: async (data) => {
				shared.push(data);
			}
		},
		answer: (route) => route === 'territory-servant/record'
			? new Response(pdf, {
				headers: {
					'Content-Type': 'application/pdf',
					'Content-Disposition': 'attachment; filename="clm-s13-service-year-2029.pdf"'
				}
			})
			: null,
		temporaryPrefix: 'clm-participant-web-servant-s13-'
	});
	try {
		const content = harness.territoriesContent;
		const year = selectOffering(content, '2029');
		assert.equal(year.value, '2030');
		year.value = '2029';
		year.dispatchEvent({ type: 'change' });
		click(nodeWithText(content, 'Share S-13 PDF'), 'Share S-13 PDF');
		await waitFor(() => shared.length === 1, 'the share sheet');
		assert.deepEqual(harness.calls.reads, [{ route: 'territory-servant/record', query: { serviceYear: '2029' } }]);
		const [{ files, title }] = shared;
		assert.equal(title, 'clm-s13-service-year-2029.pdf');
		assert.equal(files[0].name, 'clm-s13-service-year-2029.pdf');
		assert.equal(files[0].type, 'application/pdf');
		assert.equal(new TextDecoder().decode(await files[0].arrayBuffer()), new TextDecoder().decode(pdf));
		await waitFor(() => nodeWithText(content, 'The PDF was handed to the share sheet.') !== undefined, 'the shared note');
	} finally {
		await harness.close();
	}
});

test('a request the hosting provider refused is sent again and the overview still loads', async () => {
	const seen = { me: 0, headers: [] };
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			const json = (body, status = 200) => new Response(JSON.stringify(body), {
				headers: { 'Content-Type': 'application/json' },
				status
			});
			if (pathname.endsWith('/me')) {
				seen.me += 1;
				seen.headers.push(JSON.stringify(options.headers));
				// WordPress.com's own refusal page, before WordPress runs.
				if (seen.me === 1) {
					return new Response('<!DOCTYPE html><title>429 Too Many Requests</title>', {
						headers: { 'Content-Type': 'text/html' },
						status: 429
					});
				}
				return json(participantProfile());
			}
			if (pathname.endsWith('/messages')) return json({ messages: [] });
			if (pathname.endsWith('/assignments')) return json(overviewResponse([]));
			if (pathname.endsWith('/hall-duties')) return json({}, 404);
			if (pathname.endsWith('/territory-servant')) return json(territoryFixture.notServant);
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview after one refused request',
		temporaryPrefix: 'clm-participant-web-edge-refusal-'
	});
	try {
		assert.equal(seen.me, 2);
		// The refused copy never reached WordPress, so the same signed request is sent again.
		assert.equal(seen.headers[0], seen.headers[1]);
	} finally {
		await harness.close();
	}
});

test('a refresh WordPress refuses says the device was disconnected there, now and after a reload', async () => {
	const ended = 'WordPress no longer accepts this device: it was probably disconnected in WordPress, or your access changed.';
	let refreshRequests = 0;
	const first = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) return authFailedResponse();
			if (pathname.endsWith('/token/refresh')) {
				refreshRequests += 1;
				// What WordPress answers once the device was revoked there.
				return authFailedResponse();
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ indexedDb, message }) => (
			indexedDb.storedValue()?.recoveryReason === 'ended' &&
			message.textContent.startsWith(ended)
		),
		readyDescription: 'the refused refresh to end the connection',
		temporaryPrefix: 'clm-participant-web-refresh-refused-'
	});
	const sharedIndexedDb = first.indexedDb;
	try {
		assert.equal(refreshRequests, 1);
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'ended');
		assert.equal(first.connectedPanel.hidden, true);
		assert.equal(first.recoveryPanel.hidden, false);
		// Not the advice for an interrupted refresh.
		assert.doesNotMatch(first.message.textContent, /revoke the old device|was interrupted/);
		assert.match(first.message.textContent, /new one-time code/);
	} finally {
		await first.close();
	}

	const second = await openStoredConnectionHarness({
		initialRecord: undefined,
		sharedIndexedDb,
		fetchImpl: async () => {
			throw new Error('An ended connection must not use the network.');
		},
		ready: ({ message }) => message.textContent.startsWith(ended),
		readyDescription: 'the same explanation after a reload',
		temporaryPrefix: 'clm-participant-web-refresh-refused-reload-'
	});
	try {
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'ended');
		assert.equal(second.form.hidden, true);
		assert.match(second.message.textContent, /Reset below/);
	} finally {
		await second.close();
	}
});

test('a refresh answer from something in front of WordPress keeps the connection', async (t) => {
	for (const [name, answer] of [
		// For example a password prompt from the hosting in front of WordPress.
		['a 401 that is not WordPress\'s own refusal', () => new Response('Unauthorized', { status: 401 })],
		['a 401 from another plugin', () => jsonResponse({ code: 'rest_not_logged_in', message: 'You are not currently logged in.' }, 401)],
		['a 403 from a firewall', () => new Response('<html>Forbidden</html>', { headers: { 'Content-Type': 'text/html' }, status: 403 })],
		['a 408', () => new Response('', { status: 408 })],
		['a page of its own', () => new Response('<html>Sign in</html>', { headers: { 'Content-Type': 'text/html' }, status: 200 })]
	]) {
		await t.test(name, () => assertUnusableRefreshKeepsConnection(answer));
	}
});

test('a misleading refresh answer is not taken over, and keeps the connection', async (t) => {
	for (const status of [201, 202, 299]) {
		await t.test(`valid credentials at HTTP ${status}`, () => assertUnusableRefreshKeepsConnection(
			() => jsonResponse(refreshedSession(), status)
		));
	}
});

test('a saved copy shows when the refresh gets an answer that says nothing about the device, and stays saved', async () => {
	let refused = false;
	let blocked = true;
	const harness = await openOfflineStoreHarness({
		answer: (route) => {
			if (route === 'token/refresh') return blocked ? new Response('Unauthorized', { status: 401 }) : jsonResponse(refreshedSession());
			return refused && blocked ? authFailedResponse() : undefined;
		},
		temporaryPrefix: 'clm-participant-web-blocked-refresh-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments'), 'the saved copy to be written');
		refused = true;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'Offline — showing saved copy.', 'the saved copy');
		assert.equal(harness.connectedPanel.hidden, false);
		assert.equal(harness.recoveryPanel.hidden, true);
		assert.ok(descendants(harness.overviewContent).some((node) => String(node.className).startsWith('clm-offline-banner')));
		assert.equal(harness.snapshots().has('assignments'), true);
		assert.equal(harness.sharedIndexedDb.storedValue().state, 'connected');

		blocked = false;
		harness.refresh();
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the overview from WordPress again');
	} finally {
		await harness.close();
	}
});

// The warning is still made for a damaged journal, and a device may have one from an older version.
test('an uncertain refresh tombstone remains visible after a cold reload', async () => {
	const openWithoutNetwork = (options) => openStoredConnectionHarness({
		...options,
		fetchImpl: async () => {
			throw new Error('A refresh recovery barrier must not use the network.');
		},
		ready: ({ indexedDb, message }) => (
			indexedDb.storedValue()?.recoveryReason === 'refresh' &&
			message.textContent.includes('secure connection refresh was interrupted')
		),
		readyDescription: 'the refresh recovery tombstone',
		temporaryPrefix: 'clm-participant-web-refresh-reload-'
	});
	const first = await openWithoutNetwork({
		initialRecord: {
			...await validConnectedRecord(),
			refreshStartedAt: '2030-01-10T08:30:00.000Z',
			refreshOwner: 'damaged',
			refreshLeaseUntil: 0
		}
	});
	const sharedIndexedDb = first.indexedDb;
	try {
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'refresh');
		assert.match(first.message.textContent, /revoke the old device in WordPress.*Reset/);
	} finally {
		await first.close();
	}

	const second = await openWithoutNetwork({ initialRecord: undefined, sharedIndexedDb });
	try {
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'refresh');
		assert.equal(second.form.hidden, true);
		assert.equal(second.recoveryPanel.hidden, false);
	} finally {
		await second.close();
	}
});

test('a cancelled disconnect leaves a key-free warning across reload until Reset', async () => {
	const fetchCalls = [];
	const first = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			fetchCalls.push(pathname);
			if (pathname.endsWith('/disconnect')) {
				const error = new Error('The disconnect response was lost.');
				error.name = 'AbortError';
				throw error;
			}
			return new Response(JSON.stringify({
				code: 'clm_internal_error',
				message: 'The server is temporarily unavailable.'
			}), {
				headers: { 'Content-Type': 'application/json' },
				status: 500
			});
		},
		ready: ({ toast }) => (
			fetchCalls.length >= 2 &&
			toast.getAttribute('role') === 'alert'
		),
		readyDescription: 'the connected app controls',
		temporaryPrefix: 'clm-participant-web-disconnect-first-'
	});
	const sharedIndexedDb = first.indexedDb;
	try {
		first.disconnectButton.dispatchEvent({ type: 'click' });
		first.confirmDialog('Disconnect');
		await waitFor(
			() => sharedIndexedDb.storedValue()?.recoveryReason === 'disconnect'
				// The warning is journaled before the request goes out.
				&& fetchCalls.some((pathname) => pathname.endsWith('/disconnect')),
			'the disconnect recovery tombstone'
		);
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'disconnect');
		assert.equal(
			fetchCalls.filter((pathname) => pathname.endsWith('/disconnect')).length,
			1
		);
	} finally {
		await first.close();
	}

	const second = await openStoredConnectionHarness({
		initialRecord: undefined,
		sharedIndexedDb,
		fetchImpl: async () => {
			throw new Error('A disconnect recovery barrier must not use the network.');
		},
		ready: ({ message }) => message.textContent.includes('may still list it'),
		readyDescription: 'the disconnect warning after reload',
		temporaryPrefix: 'clm-participant-web-disconnect-second-'
	});
	try {
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'disconnect');
		assert.equal(second.form.hidden, true);
		second.resetButton.dispatchEvent({ type: 'click' });
		second.confirmDialog('Reset saved connection');
		await waitFor(
			() => sharedIndexedDb.storedValue() === undefined,
			'the disconnect recovery acknowledgement'
		);
	} finally {
		await second.close();
	}
});

test('disconnect retains its recovery barrier for every malformed or misleading 2xx response', async (t) => {
	const cases = [
		[
			'empty body',
			() => new Response('', { status: 200 })
		],
		[
			'malformed JSON',
			() => new Response('{', {
				headers: { 'Content-Type': 'application/json' },
				status: 200
			})
		],
		[
			'false confirmation',
			() => new Response(JSON.stringify({ success: false }), {
				headers: { 'Content-Type': 'application/json' },
				status: 200
			})
		],
		[
			'extra response field',
			() => new Response(JSON.stringify({ success: true, extra: 'not allowed' }), {
				headers: { 'Content-Type': 'application/json' },
				status: 200
			})
		],
		[
			'exact body at HTTP 201',
			() => new Response(JSON.stringify({ success: true }), {
				headers: { 'Content-Type': 'application/json' },
				status: 201
			})
		],
		[
			'exact body at HTTP 202',
			() => new Response(JSON.stringify({ success: true }), {
				headers: { 'Content-Type': 'application/json' },
				status: 202
			})
		],
		[
			'exact body at HTTP 299',
			() => new Response(JSON.stringify({ success: true }), {
				headers: { 'Content-Type': 'application/json' },
				status: 299
			})
		]
	];

	for (const [name, disconnectResponse] of cases) {
		await t.test(name, async () => {
			const fetchCalls = [];
			const harness = await openStoredConnectionHarness({
				initialRecord: await validConnectedRecord(),
				fetchImpl: async (url) => {
					const pathname = new URL(String(url)).pathname;
					fetchCalls.push(pathname);
					if (pathname.endsWith('/disconnect')) {
						return disconnectResponse();
					}
					return new Response(JSON.stringify({
						code: 'clm_internal_error',
						message: 'The server is temporarily unavailable.'
					}), {
						headers: { 'Content-Type': 'application/json' },
						status: 500
					});
				},
				ready: ({ toast }) => (
					fetchCalls.some((pathname) => pathname.endsWith('/me')) &&
					fetchCalls.some((pathname) => pathname.endsWith('/assignments')) &&
					toast.getAttribute('role') === 'alert'
				),
				readyDescription: 'the connected app controls',
				temporaryPrefix: 'clm-participant-web-disconnect-confirmation-'
			});
			try {
				harness.disconnectButton.dispatchEvent({ type: 'click' });
				harness.confirmDialog('Disconnect');
				await waitFor(
					() => (
						harness.indexedDb.storedValue()?.recoveryReason === 'disconnect' &&
						harness.message.textContent.includes('could not confirm disconnection')
					),
					'the retained disconnect recovery warning'
				);

				assertRecoveryTombstone(harness.indexedDb.storedValue(), 'disconnect');
				assert.equal(
					fetchCalls.filter((pathname) => pathname.endsWith('/disconnect')).length,
					1
				);
				assert.equal(harness.form.hidden, true);
				assert.equal(harness.recoveryPanel.hidden, false);
			} finally {
				await harness.close();
			}
		});
	}
});

test('disconnect clears its exact recovery barrier only after the exact success response', async () => {
	const fetchCalls = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			fetchCalls.push(pathname);
			if (pathname.endsWith('/disconnect')) {
				return new Response(JSON.stringify({ success: true }), {
					headers: { 'Content-Type': 'application/json' },
					status: 200
				});
			}
			return new Response(JSON.stringify({
				code: 'clm_internal_error',
				message: 'The server is temporarily unavailable.'
			}), {
				headers: { 'Content-Type': 'application/json' },
				status: 500
			});
		},
		ready: ({ toast }) => (
			fetchCalls.some((pathname) => pathname.endsWith('/me')) &&
			fetchCalls.some((pathname) => pathname.endsWith('/assignments')) &&
			toast.getAttribute('role') === 'alert'
		),
		readyDescription: 'the connected app controls',
		temporaryPrefix: 'clm-participant-web-disconnect-success-'
	});
	try {
		harness.disconnectButton.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Disconnect');
		await waitFor(
			() => (
				harness.indexedDb.storedValue() === undefined &&
				harness.message.textContent === 'This web app has been disconnected.'
			),
			'the confirmed disconnect completion'
		);

		assert.equal(
			fetchCalls.filter((pathname) => pathname.endsWith('/disconnect')).length,
			1
		);
		assert.equal(harness.form.hidden, false);
		assert.equal(harness.recoveryPanel.hidden, true);
	} finally {
		await harness.close();
	}
});

test('a refresh claim derives its ISO timestamp and lease from one clock reading', async () => {
	const originalDateNow = Date.now;
	const actualNow = originalDateNow();
	let syntheticCalls = 0;
	let syntheticClockInstalled = false;
	let journalWindow = null;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url, options, indexedDb) => {
			void options;
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) {
				if (!syntheticClockInstalled) {
					syntheticClockInstalled = true;
					Date.now = () => actualNow + (++syntheticCalls * 2_000);
				}
				return new Response(JSON.stringify({
					code: 'clm_mobile_auth_failed',
					message: 'Mobile authentication failed.'
				}), {
					headers: { 'Content-Type': 'application/json' },
					status: 401
				});
			}
			if (pathname.endsWith('/token/refresh')) {
				const journal = indexedDb.storedValue();
				journalWindow = (
					journal.refreshLeaseUntil -
					Date.parse(journal.refreshStartedAt)
				);
				Date.now = originalDateNow;
				return new Response(JSON.stringify({
					code: 'clm_mobile_refresh_not_rotated',
					message: 'Refresh did not rotate.'
				}), {
					headers: { 'Content-Type': 'application/json' },
					status: 503
				});
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ toastText }) => (
			journalWindow !== null &&
			toastText.textContent.includes('could not refresh this device\'s secure connection right now')
		),
		readyDescription: 'the bounded refresh journal to settle',
		temporaryPrefix: 'clm-participant-web-refresh-clock-'
	});
	try {
		assert.equal(journalWindow, 30_000);
		assert.ok(syntheticCalls >= 1);
	} finally {
		Date.now = originalDateNow;
		await harness.close();
	}
});

test('a far-future or corrupt provisional journal offers a local reset', async (t) => {
	const now = Date.now();
	const cases = [
		[
			'far-future lease',
			await provisionalRecord({
				enrollmentLeaseUntil: now + 86_400_000
			})
		],
		[
			'non-canonical timestamp',
			await provisionalRecord({
				enrollmentStartedAt: new Date(now).toUTCString()
			})
		],
		[
			'invalid owner',
			await provisionalRecord({
				enrollmentOwner: 'not-a-canonical-owner'
			})
		]
	];
	for (const [name, record] of cases) {
		await t.test(name, async () => {
			const harness = await openRecoveryHarness(record);
			try {
				assert.equal(harness.form.hidden, true);
				assert.equal(harness.recoveryPanel.hidden, false);
				assert.match(harness.message.textContent, /connection attempt may have reached WordPress/);
				assertRecoveryTombstone(harness.indexedDb.storedValue(), 'pairing');

				harness.resetButton.dispatchEvent({ type: 'click' });
				harness.confirmDialog('Reset saved connection');
				await waitFor(
					() => harness.indexedDb.storedValue() === undefined,
					'the corrupt provisional journal to be erased'
				);
				assert.equal(harness.confirmationPrompts.length, 1);
			} finally {
				await harness.close();
			}
		});
	}
});

test('a valid active provisional lease cannot be reset or overwritten', async () => {
	const record = await provisionalRecord();
	let fetchCount = 0;
	const harness = await openStoredConnectionHarness({
		initialRecord: record,
		fetchImpl: async () => {
			fetchCount += 1;
			throw new Error('An active provisional journal must block a second request.');
		},
		ready: ({ message }) => (
			message.textContent.includes('connection code from your administrator')
		),
		readyDescription: 'the active enrollment journal to remain pending',
		temporaryPrefix: 'clm-participant-web-active-enrollment-'
	});
	try {
		assert.equal(harness.form.hidden, false);
		assert.equal(harness.recoveryPanel.hidden, true);
		assert.equal(harness.indexedDb.storedValue(), record);

		harness.resetButton.dispatchEvent({ type: 'click' });
		assert.equal(harness.openDialog(), null);
		assert.equal(harness.confirmationPrompts.length, 0);
		assert.equal(harness.indexedDb.storedValue(), record);

		harness.input.value = pairingCode;
		harness.form.dispatchEvent({
			preventDefault() {},
			type: 'submit'
		});
		await waitFor(
			() => harness.message.textContent.includes(
				'Another copy of this web app is connecting'
			),
			'the active enrollment journal to reject a second pairing'
		);
		assert.equal(fetchCount, 0);
		assert.equal(harness.indexedDb.storedValue(), record);
	} finally {
		await harness.close();
	}
});

test('an open page converts an expired enrollment to recovery instead of overwriting it', async () => {
	const originalDateNow = Date.now;
	const startedAt = originalDateNow();
	const record = await provisionalRecord({
		enrollmentStartedAt: new Date(startedAt).toISOString(),
		enrollmentLeaseUntil: startedAt + 60_000
	});
	let fetchCount = 0;
	const first = await openStoredConnectionHarness({
		initialRecord: record,
		fetchImpl: async () => {
			fetchCount += 1;
			throw new Error('An orphaned enrollment must block network pairing.');
		},
		ready: ({ message }) => message.textContent.includes(
			'connection code from your administrator'
		),
		readyDescription: 'the active enrollment page',
		temporaryPrefix: 'clm-participant-web-expired-open-page-'
	});
	const sharedIndexedDb = first.indexedDb;
	try {
		Date.now = () => startedAt + 60_001;
		first.input.value = pairingCode;
		first.form.dispatchEvent({
			preventDefault() {},
			type: 'submit'
		});
		await waitFor(
			() => sharedIndexedDb.storedValue()?.state === 'recovery-required',
			'the expired enrollment recovery barrier'
		);
		assert.equal(fetchCount, 0);
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'pairing');
	} finally {
		Date.now = originalDateNow;
		await first.close();
	}

	const coldStart = await openStoredConnectionHarness({
		initialRecord: undefined,
		sharedIndexedDb,
		fetchImpl: async () => {
			throw new Error('Cold recovery must not contact WordPress.');
		},
		ready: ({ message }) => message.textContent.includes(
			'connection attempt may have reached WordPress'
		),
		readyDescription: 'the expired enrollment recovery after reload',
		temporaryPrefix: 'clm-participant-web-expired-cold-start-'
	});
	try {
		assertRecoveryTombstone(sharedIndexedDb.storedValue(), 'pairing');
		assert.equal(coldStart.form.hidden, true);
	} finally {
		await coldStart.close();
	}
});

test('cold start converts an expired provisional journal to a key-free barrier', async () => {
	const now = Date.now();
	const startedAt = now - 60_001;
	const expired = await provisionalRecord({
		enrollmentStartedAt: new Date(startedAt).toISOString(),
		enrollmentLeaseUntil: startedAt + 60_000
	});
	const harness = await openStoredConnectionHarness({
		initialRecord: expired,
		fetchImpl: async () => {
			throw new Error('Expired enrollment recovery must not use the network.');
		},
		ready: ({ indexedDb, message }) => (
			indexedDb.storedValue()?.recoveryReason === 'pairing' &&
			message.textContent.includes('connection attempt may have reached WordPress')
		),
		readyDescription: 'the cold-start enrollment barrier',
		temporaryPrefix: 'clm-participant-web-expired-cold-convert-'
	});
	try {
		assertRecoveryTombstone(harness.indexedDb.storedValue(), 'pairing');
		assert.equal(harness.form.hidden, true);
	} finally {
		await harness.close();
	}
});

test('recovery covers arbitrary corrupt values without deleting a valid replacement', async (t) => {
	for (const [name, record] of [
		['primitive', 'damaged-connection-record'],
		['array', ['damaged-connection-record']],
		['unexpected state', { state: 'unexpected', marker: 1 }]
	]) {
		await t.test(name, async () => {
			const harness = await openRecoveryHarness(record);
			try {
				assert.equal(harness.form.hidden, true);
				assert.equal(harness.recoveryPanel.hidden, false);
				harness.resetButton.dispatchEvent({ type: 'click' });
				harness.confirmDialog('Reset saved connection');
				await waitFor(
					() => harness.indexedDb.storedValue() === undefined,
					'the arbitrary corrupt connection record to be erased'
				);
			} finally {
				await harness.close();
			}
		});
	}

	await t.test('valid replacement', async () => {
		const harness = await openRecoveryHarness('damaged-connection-record');
		try {
			const replacement = await validConnectedRecord();
			harness.indexedDb.setStoredValue(replacement);
			harness.resetButton.dispatchEvent({ type: 'click' });
			harness.confirmDialog('Reset saved connection');
			await waitFor(
				() => harness.toastText.textContent.includes(
					'newer working connection was kept'
				),
				'the valid replacement to be preserved'
			);
			assert.equal(harness.indexedDb.storedValue(), replacement);
		} finally {
			await harness.close();
		}
	});
});

test('a provisional recovery confirmation cannot erase a newer active enrollment', async () => {
	const damaged = await provisionalRecord({
		enrollmentLeaseUntil: Date.now() + 86_400_000
	});
	const harness = await openRecoveryHarness(damaged);
	try {
		const replacement = await provisionalRecord({
			enrollmentOwner: 'B'.repeat(24)
		});
		harness.indexedDb.setStoredValue(replacement);
		harness.resetButton.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Reset saved connection');
		await waitFor(
			() => harness.message.textContent.includes(
				'in-progress connection was kept'
			),
			'the newer active enrollment to be preserved'
		);
		assert.equal(harness.indexedDb.storedValue(), replacement);
	} finally {
		await harness.close();
	}
});

test('offers an explicit local reset for an unusable connected record', async () => {
	const harness = await openRecoveryHarness();
	try {
		assert.equal(harness.form.hidden, true);
		assert.equal(harness.recoveryPanel.hidden, false);
		assert.equal(harness.pairingPanel.hidden, false);
		assert.match(harness.message.textContent, /revoke the old device in WordPress/);

		harness.resetButton.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Reset saved connection');
		await waitFor(
			() => harness.indexedDb.storedValue() === undefined,
			'the unusable local connection to be erased'
		);
		await waitFor(
			() => harness.message.textContent.includes('removed from this device'),
			'the local-reset result'
		);

		assert.equal(harness.confirmationPrompts.length, 1);
		assert.match(harness.confirmationPrompts[0], /server device may still exist/);
		assert.equal(harness.form.hidden, false);
		assert.equal(harness.recoveryPanel.hidden, true);
		assert.match(harness.message.textContent, /revoke the old device in WordPress/);
	} finally {
		await harness.close();
	}
});

test('a corrupt far-future refresh lease cannot suppress local recovery', async () => {
	const harness = await openRecoveryHarness({
		...unusableConnectedRecord(),
		refreshStartedAt: new Date().toISOString(),
		refreshOwner: 'E'.repeat(24),
		refreshLeaseUntil: Date.now() + 86_400_000
	});
	try {
		assert.equal(harness.form.hidden, true);
		assert.equal(harness.recoveryPanel.hidden, false);
		assert.match(harness.message.textContent, /revoke the old device in WordPress/);
	} finally {
		await harness.close();
	}
});

test('a parseable non-ISO refresh timestamp cannot suppress local recovery', async () => {
	const harness = await openRecoveryHarness({
		...unusableConnectedRecord(),
		refreshStartedAt: new Date().toUTCString(),
		refreshOwner: 'F'.repeat(24),
		refreshLeaseUntil: Date.now() + 20_000
	});
	try {
		assert.equal(harness.form.hidden, true);
		assert.equal(harness.recoveryPanel.hidden, false);
		assert.match(harness.message.textContent, /revoke the old device in WordPress/);
	} finally {
		await harness.close();
	}
});

test('a refresh lease must begin at its journal timestamp and stay within one lease window', async (t) => {
	const now = Date.now();
	const cases = [
		[
			'lease before start',
			{
				refreshStartedAt: new Date(now + 10_000).toISOString(),
				refreshOwner: 'G'.repeat(24),
				refreshLeaseUntil: now + 5_000
			}
		],
		[
			'lease beyond start window',
			{
				refreshStartedAt: new Date(now - 10_000).toISOString(),
				refreshOwner: 'H'.repeat(24),
				refreshLeaseUntil: now + 20_001
			}
		]
	];
	for (const [name, journal] of cases) {
		await t.test(name, async () => {
			const harness = await openRecoveryHarness({
				...await validConnectedRecord(),
				...journal
			});
			try {
				assert.equal(harness.form.hidden, true);
				assert.equal(harness.recoveryPanel.hidden, false);
				assert.match(harness.message.textContent, /revoke the old device in WordPress/);
			} finally {
				await harness.close();
			}
		});
	}
});

test('a recovery confirmation cannot erase a newer valid connection', async () => {
	const harness = await openRecoveryHarness();
	try {
		const replacement = await validConnectedRecord();
		harness.indexedDb.setStoredValue(replacement);
		harness.resetButton.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Reset saved connection');
		await waitFor(
			() => harness.toastText.textContent.includes('newer working connection was kept'),
			'the newer-connection result'
		);

		assert.equal(harness.indexedDb.storedValue(), replacement);
		assert.equal(harness.recoveryPanel.hidden, true);
		assert.equal(harness.pairingPanel.hidden, true);
		assert.equal(harness.connectedPanel.hidden, false);
	} finally {
		await harness.close();
	}
});

test('a stale Reset cannot erase a newer same-millisecond recovery barrier', async () => {
	const original = recoveryTombstone('pairing', 'A'.repeat(24));
	const replacement = {
		...original,
		recoveryId: 'B'.repeat(24)
	};
	const harness = await openRecoveryHarness(original);
	try {
		harness.indexedDb.setStoredValue(replacement);
		harness.resetButton.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Reset saved connection');
		await waitFor(
			() => harness.message.textContent.includes(
				'saved connection changed and was not reset'
			),
			'the newer recovery barrier to be preserved'
		);
		assert.equal(harness.indexedDb.storedValue(), replacement);
		assert.equal(harness.recoveryPanel.hidden, false);
		assertRecoveryTombstone(harness.indexedDb.storedValue(), 'pairing');
	} finally {
		await harness.close();
	}
});

test('a recovery confirmation cannot erase a provisional enrollment', async () => {
	const harness = await openRecoveryHarness();
	try {
		const replacement = await provisionalRecord({
			enrollmentOwner: 'B'.repeat(24)
		});
		harness.indexedDb.setStoredValue(replacement);
		harness.resetButton.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Reset saved connection');
		await waitFor(
			() => harness.message.textContent.includes('in-progress connection was kept'),
			'the provisional-connection result'
		);

		assert.equal(harness.indexedDb.storedValue(), replacement);
		assert.equal(harness.recoveryPanel.hidden, true);
		assert.equal(harness.form.hidden, false);
	} finally {
		await harness.close();
	}
});

// The monthly report contract shared with the plugin and Android.
const selfReportFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-self-reports-v1.json', import.meta.url),
	'utf8'
));

async function openReportHarness({ overview = selfReportFixture.overview, temporaryPrefix }) {
	const reportContent = new TestElement();
	reportContent.hidden = true;
	const reportNav = new TestButtonElement();
	reportNav.dataset = { clmView: 'report' };
	reportNav.classList = { toggle() {} };
	const puts = [];
	let current = structuredClone(overview);
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['#clm-report-content', reportContent]],
		viewButtons: [reportNav],
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse([]));
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/inbox')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/reports') && options.method === 'GET') return jsonResponse(current);
			if (pathname.endsWith('/reports') && options.method === 'PUT') {
				const body = JSON.parse(options.body);
				puts.push(body);
				// WordPress answers with the whole form again, with that month now sent.
				current = structuredClone(current);
				const entry = current.people
					.find((person) => person.participantId === body.participantId)
					.reports.find((month) => month.month === body.month && month.year === body.year);
				entry.report = {
					sharedInMinistry: body.sharedInMinistry,
					bibleStudies: body.bibleStudies,
					auxiliaryPioneer: body.auxiliaryPioneer,
					hours: body.hours,
					remarks: body.remarks || null,
					sentBy: 'you',
					locked: false
				};
				return jsonResponse(current);
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix
	});
	reportNav.dispatchEvent({ type: 'click' });
	await waitFor(
		() => harness.toastText.textContent === 'Report form ready.' || harness.toastText.textContent.includes('could not be read'),
		'the report view to load'
	);
	return { ...harness, puts, reportContent };
}

/**
 * The Overview's own quiet GET /reports, held until the test lets it go. The Report view opened
 * meanwhile waits for the same answer, so how many are sent does not depend on how fast the machine is.
 */
function quietReportsHeld() {
	let release;
	const held = new Promise((resolve) => {
		release = resolve;
	});
	return { held, release };
}

/** The report card for one person, by its heading. */
function reportCard(reportContent, title) {
	return reportContent.children.find((card) => card.className === 'clm-settings-card clm-report-card' && card.children[0]?.textContent === title);
}

/** One month inside a person's report card, by its heading ("October 2026"). */
function reportMonth(card, label) {
	assert.ok(card, `the card for ${label} is on screen`);
	return card.children.find((month) => month.className === 'clm-report-month' && month.children[0]?.textContent === label);
}

function reportFormIn(month) {
	return month.children.find((node) => node.className === 'clm-app-form clm-report-form');
}

function helpTexts(month) {
	return month.children.filter((node) => node.className === 'clm-help').map((node) => node.textContent);
}

test('the report view asks only for due months: last month unsent, never the month still running', async () => {
	const harness = await openReportHarness({ temporaryPrefix: 'clm-participant-web-report-due-' });
	try {
		const content = harness.reportContent;
		assert.equal(content.hidden, false);
		assert.equal(content.children[0].textContent, 'Each month’s report is due from the 1st of the next month. Ask the secretary to change an older month.');
		const notYetDue = 'Due from 1 December 2026. You can send it early.';

		// Ruth sent October, so only her running November shows, and it is not asked for.
		const ruth = reportCard(content, 'My field service report');
		const ruthOctober = reportMonth(ruth, 'October 2026');
		assert.equal(reportFormIn(ruthOctober).hidden, false);
		assert.ok(nodeWithText(ruthOctober, 'Update report'));
		assert.deepEqual(helpTexts(ruthOctober), ['Sent by you. You can still correct it.']);
		const ruthNovember = reportMonth(ruth, 'November 2026');
		assert.deepEqual(helpTexts(ruthNovember), [notYetDue]);
		assert.equal(reportFormIn(ruthNovember).hidden, true, 'This month\'s form waits behind Send early.');
		const early = ruthNovember.children.find((node) => node.className === 'clm-report-early');
		assert.equal(early.textContent, 'Send early');
		assert.equal(early.getAttribute('aria-label'), 'Send early: report for November 2026');
		assert.equal(nodeWithText(ruthNovember, 'Not sent yet.'), undefined);

		// The secretary recorded Sipho's October.
		const sipho = reportCard(content, 'Report for Sipho Dlamini');
		assert.equal(reportFormIn(reportMonth(sipho, 'October 2026')), undefined);
		assert.ok(nodeWithText(reportMonth(sipho, 'October 2026'), 'Recorded by the secretary. Ask the secretary if it needs to change.'));
		assert.deepEqual(helpTexts(reportMonth(sipho, 'November 2026')), [notYetDue]);

		// Anele's October was never sent: that is the one month asked for.
		const anele = reportCard(content, 'Report for Anele Moyo');
		const aneleOctober = reportMonth(anele, 'October 2026');
		assert.equal(reportFormIn(aneleOctober).hidden, false);
		assert.ok(nodeWithText(aneleOctober, 'Send report'));
		assert.deepEqual(helpTexts(aneleOctober), ['Not sent yet.']);
		assert.equal(aneleOctober.children.find((node) => node.className === 'clm-report-early'), undefined);

		// Thabo joined in November, so no October report is expected and none can be sent.
		const thabo = reportCard(content, 'Report for Thabo Nkosi');
		const thaboOctober = reportMonth(thabo, 'October 2026');
		assert.equal(reportFormIn(thaboOctober), undefined);
		assert.deepEqual(helpTexts(thaboOctober), ['No report is needed for this month: it was before joining the congregation.']);
		assert.deepEqual(helpTexts(reportMonth(thabo, 'November 2026')), [notYetDue]);

		const asked = descendants(content).filter((node) => node.textContent === 'Not sent yet.');
		assert.equal(asked.length, 1, 'Only Anele\'s October says it was not sent.');
	} finally {
		await harness.close();
	}
});

test('Send early opens the running month\'s form and sends that month', async () => {
	const harness = await openReportHarness({ temporaryPrefix: 'clm-participant-web-report-early-' });
	try {
		const november = reportMonth(reportCard(harness.reportContent, 'My field service report'), 'November 2026');
		const early = november.children.find((node) => node.className === 'clm-report-early');
		const form = reportFormIn(november);
		click(early, 'Send early');
		assert.equal(form.hidden, false);
		assert.equal(early.hidden, true);
		assert.ok(descendants(form).some((node) => node.focused), 'The form\'s first control has focus.');

		form.dispatchEvent({ preventDefault() {}, type: 'submit' });
		await waitFor(() => harness.toastText.textContent === 'Your report for November 2026 sent.', 'the early report to be sent');

		assert.deepEqual(harness.puts.map(({ participantId, month, year }) => ({ participantId, month, year })), [
			{ participantId: 'p-ruth', month: 11, year: 2026 }
		]);
		const sent = reportMonth(reportCard(harness.reportContent, 'My field service report'), 'November 2026');
		assert.deepEqual(helpTexts(sent), ['Sent by you. You can still correct it.']);
		assert.equal(reportFormIn(sent).hidden, false);
	} finally {
		await harness.close();
	}
});

test('a report form without WordPress\'s due months is refused rather than guessed', async () => {
	const older = structuredClone(selfReportFixture.overview);
	for (const person of older.people) {
		for (const month of person.reports) {
			delete month.due;
			delete month.dueFrom;
		}
	}
	const harness = await openReportHarness({ overview: older, temporaryPrefix: 'clm-participant-web-report-older-' });
	try {
		assert.equal(harness.toastText.textContent, 'The report form could not be read. Refresh to try again.');
		assert.equal(reportCard(harness.reportContent, 'My field service report'), undefined);
		const errorCard = harness.reportContent.children.find((node) => node.className === 'clm-settings-card clm-load-error-card');
		assert.ok(errorCard, 'an inline error recovery card is shown instead of a blank screen');
		assert.equal(errorCard.children[0]?.textContent, 'Report could not be loaded');
	} finally {
		await harness.close();
	}
});

test('a failed GET /reports shows an error recovery card with Try again, and retrying recovers without duplicate requests', async () => {
	const reportContent = new TestElement();
	reportContent.hidden = true;
	const reportNav = new TestButtonElement();
	reportNav.dataset = { clmView: 'report' };
	reportNav.classList = { toggle() {} };
	const quiet = quietReportsHeld();
	let reportCalls = 0;
	let assignmentCalls = 0;
	let failReports = true;
	let holdRetry = false;
	let releaseRetry = null;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['#clm-report-content', reportContent]],
		viewButtons: [reportNav],
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) {
				assignmentCalls += 1;
				return jsonResponse(overviewResponse([]));
			}
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/inbox')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/reports') && options.method === 'GET') {
				reportCalls += 1;
				if (reportCalls === 1) await quiet.held;
				if (failReports) return jsonResponse({ message: 'Temporary server error.' }, 500);
				if (holdRetry) {
					return new Promise((resolve) => {
						releaseRetry = () => resolve(jsonResponse(structuredClone(selfReportFixture.overview)));
					});
				}
				return jsonResponse(structuredClone(selfReportFixture.overview));
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix: 'clm-participant-web-report-error-retry-'
	});
	try {
		const assignmentsBefore = assignmentCalls;
		await waitFor(() => reportCalls === 1, 'the quiet reports read');
		reportNav.dispatchEvent({ type: 'click' });
		await settle();
		assert.equal(harness.toastText.textContent, 'Loading your report…');
		quiet.release();
		await waitFor(
			() => harness.toast.className.endsWith('clm-app-notice--error') && reportContent.children.length === 1,
			'the report failure error card'
		);
		assert.equal(reportCalls, 1, 'the Report view waits for the read already on its way');
		assert.equal(reportContent.children.length, 1);
		const errorCard = reportContent.children[0];
		assert.equal(errorCard.className, 'clm-settings-card clm-load-error-card');
		assert.equal(errorCard.children[0]?.textContent, 'Report could not be loaded');
		assert.equal(errorCard.children[1]?.textContent, 'Your field service report could not be loaded right now. Check your connection and try again.');
		assert.equal(errorCard.children[1]?.getAttribute('role'), 'alert');
		const retryButton = errorCard.children[2];
		assert.equal(retryButton?.className, 'clm-button clm-button--primary clm-load-error-retry');
		assert.equal(retryButton?.textContent, 'Try again');
		assert.equal(retryButton?.disabled, false);
		assert.equal(retryButton?.getAttribute('aria-disabled'), 'false');
		const statusLine = errorCard.children[3];
		assert.equal(statusLine?.getAttribute('role'), 'status');
		assert.equal(statusLine?.getAttribute('aria-live'), 'polite');
		assert.equal(statusLine?.getAttribute('aria-atomic'), 'true');
		assert.equal(statusLine?.textContent, '');

		failReports = false;
		holdRetry = true;
		retryButton.dispatchEvent({ type: 'click' });
		assert.equal(retryButton.disabled, false, 'Try again stays focusable while reload is in flight');
		assert.equal(retryButton.getAttribute('aria-disabled'), 'true', 'Try again sets aria-disabled while reload is in flight');
		assert.equal(retryButton.getAttribute('aria-busy'), 'true', 'Try again sets aria-busy while reload is in flight');
		assert.equal(statusLine.textContent, '', 'the card does not repeat it');
		assert.equal(harness.toastText.textContent, 'Loading your report…');
		retryButton.dispatchEvent({ type: 'click' });
		await waitFor(() => typeof releaseRetry === 'function', 'retry GET /reports to be sent');
		assert.equal(reportCalls, 2, 'duplicate taps do not send extra GET /reports requests');
		assert.equal(assignmentCalls, assignmentsBefore, 'retrying reports does not call loadAssignments()');

		releaseRetry();
		await waitFor(() => harness.toastText.textContent === 'Report form ready.', 'the report retry to succeed');
		assert.equal(
			reportContent.children.find((node) => node.className === 'clm-settings-card clm-load-error-card'),
			undefined,
			'the error recovery card is cleared once reports load'
		);
		assert.ok(reportCard(reportContent, 'My field service report'));
	} finally {
		await harness.close();
	}
});

test('topbar Refresh on the Report tab reads GET me and GET reports again and clears the error card', async () => {
	const reportContent = new TestElement();
	reportContent.hidden = true;
	const refreshButton = new TestButtonElement();
	const reportNav = new TestButtonElement();
	reportNav.dataset = { clmView: 'report' };
	reportNav.classList = { toggle() {} };
	const quiet = quietReportsHeld();
	let reportCalls = 0;
	let assignmentCalls = 0;
	let meCalls = 0;
	let failReports = true;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['#clm-report-content', reportContent],
			['#clm-refresh', refreshButton]
		],
		viewButtons: [reportNav],
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) {
				meCalls += 1;
				return jsonResponse(participantProfile());
			}
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) {
				assignmentCalls += 1;
				return jsonResponse(overviewResponse([]));
			}
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/inbox')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/reports') && options.method === 'GET') {
				reportCalls += 1;
				if (reportCalls === 1) await quiet.held;
				if (failReports) return jsonResponse({ message: 'Service unavailable.' }, 503);
				return jsonResponse(structuredClone(selfReportFixture.overview));
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix: 'clm-participant-web-report-refresh-'
	});
	try {
		await waitFor(() => reportCalls === 1, 'the quiet reports read');
		reportNav.dispatchEvent({ type: 'click' });
		quiet.release();
		await waitFor(
			() => harness.toast.className.endsWith('clm-app-notice--error') && reportContent.children.length === 1,
			'the report failure error card'
		);
		assert.ok(reportContent.children.find((node) => node.className === 'clm-settings-card clm-load-error-card'));

		const assignmentsBefore = assignmentCalls;
		const meBefore = meCalls;
		failReports = false;
		forgetSaid(harness);
		refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => reportCard(reportContent, 'My field service report'), 'topbar Refresh to reload reports');
		assert.equal(reportCalls, 2);
		assert.equal(assignmentCalls, assignmentsBefore + 1);
		assert.equal(meCalls, meBefore + 1, 'Refresh still reads GET me');
		assert.match(harness.subtitle.textContent, /Updated/);
		assert.equal(
			reportContent.children.find((node) => node.className === 'clm-settings-card clm-load-error-card'),
			undefined
		);
		assert.ok(reportCard(reportContent, 'My field service report'));

		// A later Refresh that cannot read the reports keeps the forms on screen.
		failReports = true;
		forgetSaid(harness);
		refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.toastText.textContent === 'The congregation server could not complete the request. Try again.', 'the failed report refresh');
		assert.equal(reportCalls, 3);
		assert.ok(reportCard(reportContent, 'My field service report'), 'the forms stay');
		assert.equal(reportContent.children.find((node) => node.className === 'clm-settings-card clm-load-error-card'), undefined);
	} finally {
		await harness.close();
	}
});

test('topbar Refresh on the Report tab keeps figures typed but not sent, and drops them once WordPress shows the month sent or closed', async () => {
	const reportContent = new TestElement();
	reportContent.hidden = true;
	const refreshButton = new TestButtonElement();
	const reportNav = new TestButtonElement();
	reportNav.dataset = { clmView: 'report' };
	reportNav.classList = { toggle() {} };
	let current = structuredClone(selfReportFixture.overview);
	const quiet = quietReportsHeld();
	let reportCalls = 0;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['#clm-report-content', reportContent],
			['#clm-refresh', refreshButton]
		],
		viewButtons: [reportNav],
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse([]));
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/inbox')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/reports') && options.method === 'GET') {
				reportCalls += 1;
				if (reportCalls === 1) await quiet.held;
				return jsonResponse(structuredClone(current));
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix: 'clm-participant-web-report-refresh-unsent-'
	});
	const field = (name) => descendants(reportContent).find((node) => node.id === `clm-report-${name}`);
	const refresh = async (calls) => {
		forgetSaid(harness);
		refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => reportCalls === calls && harness.subtitle.textContent.includes('Updated') && refreshButton.disabled === false, `Refresh to read the reports (${calls})`);
	};
	try {
		await waitFor(() => reportCalls === 1, 'the quiet reports read');
		reportNav.dispatchEvent({ type: 'click' });
		quiet.release();
		await waitFor(() => harness.toastText.textContent === 'Report form ready.', 'the report view to load');
		assert.equal(reportCalls, 1);

		// A correction to her own sent month, a month not yet sent for a family member, and a
		// month opened with "Send early": all typed, none sent.
		const ownStudies = field('p-ruth-2026-10-studies');
		assert.equal(ownStudies.value, '2');
		ownStudies.value = '4';
		const ownRemarks = field('p-ruth-2026-10-remarks');
		ownRemarks.value = 'Pioneer school week, and a new study';
		const familyStudies = field('p-anele-2026-10-studies');
		assert.equal(familyStudies.value, '');
		familyStudies.value = '3';
		const ownNovember = reportMonth(reportCard(reportContent, 'My field service report'), 'November 2026');
		const early = ownNovember.children.find((node) => node.className === 'clm-report-early');
		early.dispatchEvent({ type: 'click' });
		const earlyStudies = field('p-ruth-2026-11-studies');
		earlyStudies.value = '1';
		// A month nobody typed in is simply drawn again.
		const untouched = field('p-sipho-2026-11-studies');

		// Refresh while WordPress says the same: everything typed is still there.
		await refresh(2);
		assert.equal(field('p-ruth-2026-10-studies'), ownStudies, 'the form she was typing in is the one still on screen');
		assert.equal(ownStudies.value, '4');
		assert.equal(ownRemarks.value, 'Pioneer school week, and a new study');
		assert.equal(field('p-anele-2026-10-studies'), familyStudies);
		assert.equal(familyStudies.value, '3');
		assert.equal(field('p-ruth-2026-11-studies'), earlyStudies);
		assert.equal(earlyStudies.value, '1');
		assert.equal(reportFormIn(reportMonth(reportCard(reportContent, 'My field service report'), 'November 2026')).hidden, false, 'the form opened with Send early stays open');
		assert.notEqual(field('p-sipho-2026-11-studies'), untouched, 'a month with nothing typed is drawn from the fresh answer');

		// A second Refresh keeps them as well: nothing was sent in between.
		await refresh(3);
		assert.equal(ownStudies.value, '4');
		assert.equal(field('p-anele-2026-10-studies'), familyStudies);

		// Meanwhile Anele sent his own October from his phone, and the secretary closed Ruth's.
		current = structuredClone(current);
		const person = (id) => current.people.find((entry) => entry.participantId === id);
		person('p-anele').reports[0].report = {
			sharedInMinistry: true,
			bibleStudies: 1,
			auxiliaryPioneer: false,
			hours: null,
			remarks: null,
			sentBy: 'publisher',
			locked: false
		};
		person('p-ruth').reports[0].report = { ...person('p-ruth').reports[0].report, sentBy: 'congregation', locked: true };
		await refresh(4);
		const sentStudies = field('p-anele-2026-10-studies');
		assert.notEqual(sentStudies, familyStudies, 'the month sent from another phone is drawn again');
		assert.equal(sentStudies.value, '1', 'it shows what was sent, not the figure typed here');
		const closed = reportMonth(reportCard(reportContent, 'My field service report'), 'October 2026');
		assert.equal(reportFormIn(closed), undefined, 'a month the secretary closed has no form any more');
		assert.equal(field('p-ruth-2026-10-studies'), undefined);
		assert.ok(helpTexts(closed).includes('Recorded by the secretary. Ask the secretary if it needs to change.'));
		// The month still open and unsent keeps its figure through that same Refresh.
		assert.equal(field('p-ruth-2026-11-studies'), earlyStudies);
		assert.equal(earlyStudies.value, '1');
	} finally {
		await harness.close();
	}
});

test('sending one report keeps what is typed in the other forms, and says whose report was sent', async () => {
	const reportContent = new TestElement();
	const reportNav = new TestButtonElement();
	reportNav.dataset = { clmView: 'report' };
	reportNav.classList = { toggle() {} };
	let current = structuredClone(selfReportFixture.overview);
	const sent = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['#clm-report-content', reportContent]],
		viewButtons: [reportNav],
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse([]));
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/reports') && options.method === 'GET') return jsonResponse(structuredClone(current));
			if (pathname.endsWith('/reports') && options.method === 'PUT') {
				const body = JSON.parse(String(options.body));
				sent.push(body);
				current = structuredClone(current);
				current.people.find((person) => person.participantId === body.participantId)
					.reports.find((entry) => entry.month === body.month)
					.report = {
						sharedInMinistry: body.sharedInMinistry,
						bibleStudies: body.bibleStudies,
						auxiliaryPioneer: body.auxiliaryPioneer,
						hours: body.hours,
						remarks: body.remarks || null,
						sentBy: 'you',
						locked: false
					};
				return jsonResponse(structuredClone(current));
			}
			return jsonResponse({}, 404);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix: 'clm-participant-web-report-send-keeps-'
	});
	const field = (name) => descendants(reportContent).find((node) => node.id === `clm-report-${name}`);
	const send = (card, month) => reportFormIn(reportMonth(reportCard(reportContent, card), month)).dispatchEvent({ preventDefault() {}, type: 'submit' });
	try {
		reportNav.dispatchEvent({ type: 'click' });
		await waitFor(() => field('p-anele-2026-10-studies') !== undefined, 'the report forms');
		const own = field('p-ruth-2026-10-studies');
		own.value = '4';
		const family = field('p-anele-2026-10-studies');
		family.value = '3';
		const familyRemarks = field('p-anele-2026-10-remarks');
		familyRemarks.value = 'A new study';

		send('My field service report', 'October 2026');
		await waitFor(() => harness.toastText.textContent === 'Your report for October 2026 sent.', 'her own report to be sent');
		assert.equal(sent.length, 1);
		assert.equal(field('p-anele-2026-10-studies'), family, 'the other form is the one that was being filled in');
		assert.equal(family.value, '3');
		assert.equal(familyRemarks.value, 'A new study');
		assert.notEqual(field('p-ruth-2026-10-studies'), own, 'the form just sent is drawn from the answer');
		assert.equal(field('p-ruth-2026-10-studies').value, '4');

		send('Report for Anele Moyo', 'October 2026');
		await waitFor(() => harness.toastText.textContent === 'Anele Moyo’s report for October 2026 sent.', 'his report to be sent');
		assert.deepEqual([sent[1].participantId, sent[1].bibleStudies, sent[1].remarks], ['p-anele', 3, 'A new study']);
	} finally {
		await harness.close();
	}
});

test('a 401 during GET /reports clears private views without leaving the report error card behind', async () => {
	const reportContent = new TestElement();
	reportContent.hidden = true;
	const reportNav = new TestButtonElement();
	reportNav.dataset = { clmView: 'report' };
	reportNav.classList = { toggle() {} };
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['#clm-report-content', reportContent]],
		viewButtons: [reportNav],
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse([]));
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/inbox')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/reports') && options.method === 'GET') {
				return authFailedResponse();
			}
			if (pathname.endsWith('/token/refresh')) {
				return authFailedResponse();
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix: 'clm-participant-web-report-401-'
	});
	try {
		reportNav.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.connectedPanel.hidden === true, 'disconnected state after 401');
		assert.deepEqual(reportContent.children, [], 'no error card remains after connection ends');
	} finally {
		await harness.close();
	}
});

/*
 * The administrator shell (./admin) is loaded only once the connection turns out to be an
 * administrator one, and it links against the ./core this page loaded at the start. A page
 * opened before an update still holds the older core, and a newer shell that imports
 * something that core lacks fails to link (a SyntaxError). This stand-in fails the same way.
 */
const SHELL_NEEDING_A_NEWER_CORE = 'import { exportOnlyANewerCoreHas } from "./core";\n'
	+ 'export async function mountAdminShell() {\n\treturn exportOnlyANewerCoreHas;\n}\n';
const WORKING_SHELL = 'export async function mountAdminShell(options) {\n'
	+ '\toptions.helpers.showMessage(`Administrator shell for ${options.deviceId}.`);\n}\n';
const ADMIN_SHELL_RELOAD_KEY = 'clm-admin-shell-reloaded';
const ADMIN_SHELL_UNAVAILABLE = 'The administrator sections could not be loaded. Close this web app completely and open it again.';

function memorySessionStorage(initial = {}) {
	const values = new Map(Object.entries(initial));
	return {
		values,
		getItem: (key) => values.has(key) ? values.get(key) : null,
		setItem: (key, value) => {
			values.set(key, String(value));
		},
		removeItem: (key) => {
			values.delete(key);
		}
	};
}

/** The card with the form for a code, and what the app puts above it. */
class PairingPanelElement extends TestElement {
	above = [];

	before(card) {
		this.above.push(card);
		card.remove = () => {
			this.above = this.above.filter((other) => other !== card);
		};
	}
}

/** A saved administrator connection opening with `shell` as ./admin (none when null). */
async function openAdminHandOverHarness({ shell, sessionStorage, ready, readyDescription, temporaryPrefix, windowExtras = {}, answer = null }) {
	const reloads = [];
	const requests = [];
	const pairingPanel = new PairingPanelElement();
	const location = Object.assign(new URL(`${origin}/clm/app/`), {
		reload: () => reloads.push('reload')
	});
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord({
			mode: 'admin',
			scopes: ['session:self', 'schedule:read', 'assignments:self']
		}),
		fetchImpl: async (url) => {
			requests.push(String(url));
			const answered = answer?.(new URL(String(url)).pathname);
			if (answered) return answered;
			throw new Error('The hand-over asks WordPress for nothing.');
		},
		extraElements: [['#clm-pairing-panel', pairingPanel]],
		extraFiles: shell === null ? {} : { admin: shell },
		windowExtras: { location, sessionStorage, ...windowExtras },
		ready: ({ message }) => ready(message, reloads),
		readyDescription,
		temporaryPrefix
	});
	return { ...harness, pairingPanel, reloads, requests };
}

test('a newer administrator shell that cannot link against this page\'s core reloads the page once', async () => {
	const sessionStorage = memorySessionStorage();
	const harness = await openAdminHandOverHarness({
		shell: SHELL_NEEDING_A_NEWER_CORE,
		sessionStorage,
		ready: (message, reloads) => reloads.length === 1 && message.textContent === 'Updating the web app…',
		readyDescription: 'the page to reload',
		temporaryPrefix: 'clm-participant-web-admin-reload-'
	});
	try {
		// The tab remembers it reloaded, and nothing else.
		assert.deepEqual([...sessionStorage.values], [[ADMIN_SHELL_RELOAD_KEY, '1']]);
		assert.deepEqual(harness.requests, []);
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.deepEqual(harness.reloads, ['reload']);
		assert.equal(harness.message.getAttribute('role'), 'status');
	} finally {
		await harness.close();
	}
});

test('a shell that still cannot link after that reload is reported instead of reloading again', async () => {
	const sessionStorage = memorySessionStorage({ [ADMIN_SHELL_RELOAD_KEY]: '1' });
	const harness = await openAdminHandOverHarness({
		shell: SHELL_NEEDING_A_NEWER_CORE,
		sessionStorage,
		ready: (message) => message.textContent === ADMIN_SHELL_UNAVAILABLE,
		readyDescription: 'the shell to be reported unavailable',
		temporaryPrefix: 'clm-participant-web-admin-reloaded-'
	});
	try {
		assert.deepEqual(harness.reloads, []);
		assert.equal(harness.message.getAttribute('role'), 'alert');
		assert.equal(sessionStorage.values.get(ADMIN_SHELL_RELOAD_KEY), '1');
	} finally {
		await harness.close();
	}
});

test('a tab that cannot remember the reload reports the shell rather than risk reloading over and over', async () => {
	const harness = await openAdminHandOverHarness({
		shell: SHELL_NEEDING_A_NEWER_CORE,
		// As Safari's private browsing once refused every write.
		sessionStorage: {
			getItem: () => null,
			setItem: () => {
				throw new Error('QuotaExceededError');
			},
			removeItem() {}
		},
		ready: (message) => message.textContent === ADMIN_SHELL_UNAVAILABLE,
		readyDescription: 'the shell to be reported unavailable',
		temporaryPrefix: 'clm-participant-web-admin-no-storage-'
	});
	try {
		assert.deepEqual(harness.reloads, []);
	} finally {
		await harness.close();
	}
});

test('an administrator whose app did not start is still connected: Try again, and the form for a code once it is disconnected', async () => {
	let tell;
	const told = new Promise((resolve) => { tell = resolve; });
	const harness = await openAdminHandOverHarness({
		shell: 'export async function mountAdminShell() {\n\tthrow new Error("The date and time of this device look wrong.");\n}\n',
		sessionStorage: memorySessionStorage(),
		ready: (message) => message.getAttribute('role') === 'alert',
		readyDescription: 'the reason to be shown',
		temporaryPrefix: 'clm-participant-web-admin-start-again-',
		answer: (pathname) => (pathname.endsWith('/disconnect') ? told : null)
	});
	try {
		const { pairingPanel } = harness;
		assert.equal(harness.message.textContent, 'The date and time of this device look wrong.');
		assert.equal(pairingPanel.hidden, true, 'the connection is not lost');
		assert.equal(pairingPanel.above.length, 1);
		const [heading, again, leave] = pairingPanel.above[0].children;
		assert.deepEqual([heading, again, leave].map((node) => node.textContent), ['This device is still connected', 'Try again', 'Disconnect this device']);
		again.dispatchEvent({ type: 'click' });
		assert.deepEqual(harness.reloads, ['reload']);

		// A code is refused while a connection is saved, so that one is ended first, and only after a question.
		const saved = harness.indexedDb.storedValue();
		leave.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Close');
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.equal(harness.indexedDb.storedValue(), saved);
		assert.deepEqual([pairingPanel.hidden, pairingPanel.above.length], [true, 1]);

		leave.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Disconnect');
		// The card goes with the saved connection, however long WordPress takes to answer.
		await waitFor(() => harness.requests.some((url) => url.endsWith('/disconnect')), 'WordPress to be told');
		assert.deepEqual(pairingPanel.above, []);
		assert.equal(harness.message.textContent, 'Disconnecting…');
		assertRecoveryTombstone(harness.indexedDb.storedValue(), 'disconnect');
		tell(jsonResponse({ success: true }));
		await waitFor(() => harness.message.textContent === 'This web app has been disconnected.', 'the answer');
		assert.equal(harness.requests.filter((url) => url.endsWith('/disconnect')).length, 1);
		assert.equal(harness.indexedDb.storedValue(), undefined);
		assert.deepEqual([pairingPanel.hidden, harness.form.hidden, harness.recoveryPanel.hidden], [false, false, true], 'the form takes a new code');
	} finally {
		await harness.close();
	}
});

test('a shell that cannot be downloaded never reloads the page', async () => {
	const sessionStorage = memorySessionStorage();
	const harness = await openAdminHandOverHarness({
		// Not a link failure: in a browser a failed download is a TypeError, here a missing file.
		shell: null,
		sessionStorage,
		ready: (message) => message.getAttribute('role') === 'alert',
		readyDescription: 'the failure to be shown',
		temporaryPrefix: 'clm-participant-web-admin-missing-'
	});
	try {
		assert.deepEqual(harness.reloads, []);
		assert.deepEqual([...sessionStorage.values], []);
		assert.notEqual(harness.message.textContent, ADMIN_SHELL_UNAVAILABLE);
	} finally {
		await harness.close();
	}
});

test('a shell that loads forgets the reload, so a later update can reload once again', async () => {
	const sessionStorage = memorySessionStorage({ [ADMIN_SHELL_RELOAD_KEY]: '1' });
	const harness = await openAdminHandOverHarness({
		shell: WORKING_SHELL,
		sessionStorage,
		ready: (message) => message.textContent === 'Administrator shell for new-device.',
		readyDescription: 'the administrator shell',
		temporaryPrefix: 'clm-participant-web-admin-loaded-'
	});
	try {
		assert.deepEqual(harness.reloads, []);
		assert.deepEqual([...sessionStorage.values], []);
	} finally {
		await harness.close();
	}
});

/*
 * The administrator shell's Disconnect button calls the page's disconnect() and takes
 * itself down only when the saved connection is gone. This stand-in keeps what it was handed.
 */
const SHELL_KEEPING_DISCONNECT = 'export async function mountAdminShell(options) {\n'
	+ '\tglobalThis.clmTestAdminDisconnect = options.disconnect;\n'
	+ '\toptions.helpers.showMessage("Administrator shell ready.");\n}\n';

test('a cancelled disconnect tells the administrator shell that the connection stays', async (t) => {
	t.after(() => {
		delete globalThis.clmTestAdminDisconnect;
	});
	const harness = await openAdminHandOverHarness({
		shell: SHELL_KEEPING_DISCONNECT,
		sessionStorage: memorySessionStorage(),
		ready: (message) => message.textContent === 'Administrator shell ready.',
		readyDescription: 'the administrator shell',
		temporaryPrefix: 'clm-participant-web-admin-disconnect-'
	});
	try {
		const saved = harness.indexedDb.storedValue();
		const cancelled = globalThis.clmTestAdminDisconnect();
		harness.confirmDialog('Close');
		assert.equal(await cancelled, false);
		assert.equal(harness.confirmationPrompts.length, 1);
		assert.equal(harness.indexedDb.storedValue(), saved);
		assert.deepEqual(harness.requests, []);
		assert.equal(harness.message.textContent, 'Administrator shell ready.');

		// Agreed to: the saved connection is erased even though WordPress could not be told.
		const confirmed = globalThis.clmTestAdminDisconnect();
		harness.confirmDialog('Disconnect');
		assert.equal(await confirmed, true);
		assertRecoveryTombstone(harness.indexedDb.storedValue(), 'disconnect');
		assert.equal(harness.requests.filter((url) => url.endsWith('/disconnect')).length, 1);
	} finally {
		await harness.close();
	}
});

/*
 * When WordPress refuses the administrator shell's refresh, the shell takes its sections
 * down and hands the error to the page. This stand-in keeps what it was handed.
 */
const SHELL_KEEPING_REFRESH = 'export async function mountAdminShell(options) {\n'
	+ '\tglobalThis.clmTestAdminRefresh = { refresh: options.refreshConnection, ended: options.connectionEnded };\n'
	+ '\toptions.helpers.showMessage("Administrator shell ready.");\n}\n';

/* The shell's notes are the page's own toast, so the page decides what takes one away. */
const SHELL_KEEPING_TOASTS = 'export async function mountAdminShell(options) {\n'
	+ '\tglobalThis.clmTestAdminToasts = options.helpers;\n'
	+ '\toptions.helpers.showMessage("Administrator shell ready.");\n}\n';

test('a note the administrator shell keeps outlasts a refresh and another section, until Dismiss or a newer note', async (t) => {
	t.after(() => {
		delete globalThis.clmTestAdminToasts;
	});
	const harness = await openAdminHandOverHarness({
		shell: SHELL_KEEPING_TOASTS,
		sessionStorage: memorySessionStorage(),
		ready: (message) => message.textContent === 'Administrator shell ready.',
		readyDescription: 'the administrator shell',
		temporaryPrefix: 'clm-participant-web-admin-toasts-'
	});
	try {
		const helpers = globalThis.clmTestAdminToasts;
		const { toast, toastText, toastDismiss } = harness;
		const warn = (text) => helpers.showToast(text, 'warning');
		warn('Offline.');
		helpers.announce('Loading…');
		assert.equal(toast.hidden, true, 'any other warning goes with the next refresh');

		warn('A talk is still planned.');
		helpers.keepToast();
		helpers.announce('Loading…');
		helpers.hideToast();
		assert.equal(toast.hidden, false);
		assert.match(toastText.textContent, /A talk is still planned\./);
		toastDismiss.dispatchEvent({ type: 'click', stopPropagation() {} });
		assert.equal(toast.hidden, true);

		warn('A talk is still planned.');
		helpers.keepToast();
		helpers.showToast('Report saved.', 'success');
		assert.match(toastText.textContent, /Report saved\./);
		helpers.hideToast();
		assert.equal(toast.hidden, true, 'the newer note is an ordinary one');
	} finally {
		await harness.close();
	}
});

test('a refresh WordPress refuses for the administrator shell ends the connection on the page at once', async (t) => {
	t.after(() => {
		delete globalThis.clmTestAdminRefresh;
	});
	const harness = await openAdminHandOverHarness({
		shell: SHELL_KEEPING_REFRESH,
		sessionStorage: memorySessionStorage(),
		answer: (pathname) => (pathname.endsWith('/token/refresh') ? authFailedResponse() : null),
		ready: (message) => message.textContent === 'Administrator shell ready.',
		readyDescription: 'the administrator shell',
		temporaryPrefix: 'clm-participant-web-admin-ended-'
	});
	try {
		assert.equal(typeof globalThis.clmTestAdminRefresh.ended, 'function');
		const error = await globalThis.clmTestAdminRefresh.refresh().then(
			() => assert.fail('The refused refresh must not resolve.'),
			(refused) => refused
		);
		// The shell knows to take its sections down, and never treats it as being offline.
		assert.equal(error.connectionEnded, true);
		assert.equal(error.status, 401);
		assertRecoveryTombstone(harness.indexedDb.storedValue(), 'ended');

		await globalThis.clmTestAdminRefresh.ended(error);
		assert.match(harness.message.textContent, /^WordPress no longer accepts this device/);
		assert.equal(harness.recoveryPanel.hidden, false);
		assert.equal(harness.connectedPanel.hidden, true);
	} finally {
		await harness.close();
	}
});

test('a refresh answered by something in front of WordPress leaves the administrator shell and the connection', async (t) => {
	t.after(() => {
		delete globalThis.clmTestAdminRefresh;
	});
	const harness = await openAdminHandOverHarness({
		shell: SHELL_KEEPING_REFRESH,
		sessionStorage: memorySessionStorage(),
		answer: (pathname) => (pathname.endsWith('/token/refresh') ? new Response('Unauthorized', { status: 401 }) : null),
		ready: (message) => message.textContent === 'Administrator shell ready.',
		readyDescription: 'the administrator shell',
		temporaryPrefix: 'clm-participant-web-admin-blocked-'
	});
	try {
		const error = await globalThis.clmTestAdminRefresh.refresh().then(
			() => assert.fail('The refused refresh must not resolve.'),
			(refused) => refused
		);
		assert.equal(error.connectionEnded, undefined);
		assert.equal(error.status, undefined);
		// The shell then shows its saved sections, as when it is offline.
		assert.equal(shouldFallbackToOffline(error), true);
		const stored = harness.indexedDb.storedValue();
		assert.deepEqual([stored.state, stored.refreshStartedAt], ['connected', null]);
	} finally {
		await harness.close();
	}
});

test('a refresh refused for the wrong clock of an administrator\'s device leaves the shell and the connection', async (t) => {
	t.after(() => {
		delete globalThis.clmTestAdminRefresh;
	});
	const harness = await openAdminHandOverHarness({
		shell: SHELL_KEEPING_REFRESH,
		sessionStorage: memorySessionStorage(),
		answer: (pathname) => (pathname.endsWith('/token/refresh') ? authFailedResponse(new Date(Date.now() + HOUR).toUTCString()) : null),
		ready: (message) => message.textContent === 'Administrator shell ready.',
		readyDescription: 'the administrator shell',
		temporaryPrefix: 'clm-participant-web-admin-clock-'
	});
	try {
		const error = await globalThis.clmTestAdminRefresh.refresh().then(
			() => assert.fail('The refused refresh must not resolve.'),
			(refused) => refused
		);
		// The shell shows these words, and takes nothing down: that needs connectionEnded or a 401 or 403.
		assert.match(error.message, WRONG_CLOCK);
		assert.equal(error.connectionEnded, undefined);
		assert.equal(error.status, undefined);
		const stored = harness.indexedDb.storedValue();
		assert.deepEqual([stored.state, stored.refreshStartedAt], ['connected', null]);
	} finally {
		await harness.close();
	}
});

test('an administrator refresh after another request ended the connection ends the shell too', async (t) => {
	t.after(() => {
		delete globalThis.clmTestAdminRefresh;
	});
	const harness = await openAdminHandOverHarness({
		shell: SHELL_KEEPING_REFRESH,
		sessionStorage: memorySessionStorage(),
		ready: (message) => message.textContent === 'Administrator shell ready.',
		readyDescription: 'the administrator shell',
		temporaryPrefix: 'clm-participant-web-admin-ended-elsewhere-'
	});
	try {
		// The Notifications card (or another tab) saw WordPress refuse the refresh first.
		const ended = recoveryTombstone('ended');
		harness.indexedDb.setStoredValue(ended);
		const error = await globalThis.clmTestAdminRefresh.refresh().then(
			() => assert.fail('A refresh of an ended connection must not resolve.'),
			(refused) => refused
		);
		// Not "The connection changed while it was refreshing.": the shell ends the connection.
		assert.equal(error.connectionEnded, true);
		assert.equal(error.status, 401);
		assert.match(error.message, /^WordPress no longer accepts this device/);
		assert.deepEqual(harness.requests, []);
		assert.equal(harness.indexedDb.storedValue(), ended);
	} finally {
		await harness.close();
	}
});

test('a participant request after another tab ended the connection still shows the warning with Reset', async () => {
	const ended = 'WordPress no longer accepts this device: it was probably disconnected in WordPress, or your access changed.';
	let refreshRequests = 0;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		fetchImpl: async (url, _options, indexedDb) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me') || pathname.endsWith('/assignments')) {
				// Another tab saw WordPress refuse the refresh while this request was on its way.
				indexedDb.setStoredValue(recoveryTombstone('ended'));
				return authFailedResponse();
			}
			if (pathname.endsWith('/token/refresh')) {
				refreshRequests += 1;
				return authFailedResponse();
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ message }) => message.textContent.startsWith(ended),
		readyDescription: 'the ended-connection warning',
		temporaryPrefix: 'clm-participant-web-ended-elsewhere-'
	});
	try {
		assert.equal(refreshRequests, 0);
		assertRecoveryTombstone(harness.indexedDb.storedValue(), 'ended');
		assert.equal(harness.connectedPanel.hidden, true);
		assert.equal(harness.recoveryPanel.hidden, false);
		assert.doesNotMatch(harness.message.textContent, /connection changed while/);
	} finally {
		await harness.close();
	}
});

/*
 * The administrator shell's Settings turn the saved copy on and off through the helpers the
 * page hands over. This stand-in keeps them, so the test works on the page's real store.
 */
const SHELL_KEEPING_OFFLINE = 'export async function mountAdminShell(options) {\n'
	+ '\tglobalThis.clmTestAdminOffline = options.helpers.offline;\n'
	+ '\toptions.helpers.showMessage("Administrator shell ready.");\n}\n';

test('turning the saved copy off from the administrator shell erases the saved copy and the downloaded maps', async (t) => {
	t.after(() => {
		delete globalThis.clmTestAdminOffline;
	});
	const harness = await openAdminHandOverHarness({
		shell: SHELL_KEEPING_OFFLINE,
		sessionStorage: memorySessionStorage(),
		windowExtras: { localStorage: offlineMemoryStorage() },
		ready: (message) => message.textContent === 'Administrator shell ready.',
		readyDescription: 'the administrator shell',
		temporaryPrefix: 'clm-participant-web-admin-opt-out-'
	});
	try {
		const offline = globalThis.clmTestAdminOffline;
		const store = (name) => harness.indexedDb.dumpStore('clm-participant-offline-v1', name);
		const jpeg = new Uint8Array(64);
		jpeg.set([0xff, 0xd8], 0);
		jpeg.set([0xff, 0xd9], 62);
		const revision = Buffer.from(await webcrypto.subtle.digest('SHA-256', jpeg)).toString('hex');
		const detail = { ...territoryFixture.card, mapCard: { ...territoryFixture.card.mapCard, byteSize: jpeg.length, revision } };

		assert.equal(await offline.saveSnapshot('schedule', { weeks: [] }), true);
		assert.equal(await offline.saveMap(detail, jpeg), true);
		assert.deepEqual([...store('snapshots').keys()], ['schedule']);
		assert.deepEqual([...store('maps').keys()].sort(), ['index', `map:${detail.territoryId}`]);
		assert.equal((await offline.listMaps()).length, 1);

		assert.equal(await offline.setEnabled(false), false);
		assert.equal(store('snapshots').size, 0);
		assert.equal(store('maps').size, 0, 'the downloaded maps go with the saved copy');
		assert.deepEqual(await offline.listMaps(), []);

		// Turning it on again brings nothing back.
		assert.equal(await offline.setEnabled(true), true);
		assert.deepEqual(await offline.listMaps(), []);
	} finally {
		await harness.close();
	}
});

test('choosing a text size marks it in place, so the tapped button keeps the focus', async () => {
	const settingsContent = new TestElement();
	settingsContent.hidden = true;
	const settingsNav = new TestButtonElement();
	settingsNav.dataset = { clmView: 'settings' };
	settingsNav.classList = { toggle() {} };
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['#clm-settings-content', settingsContent]],
		viewButtons: [settingsNav],
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse([]));
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/inbox')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			throw new Error(`Unexpected participant web request: ${options.method} ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix: 'clm-participant-web-text-size-'
	});
	try {
		settingsNav.dispatchEvent({ type: 'click' });
		const switcher = () => settingsContent.children
			.flatMap((card) => card.children)
			.find((node) => node.className === 'clm-text-scale-switcher');
		const first = switcher();
		const pressed = () => first.children.map((button) => [button.dataset.clmTextScale, button.getAttribute('aria-pressed')]);
		assert.deepEqual(pressed(), [['small', 'false'], ['default', 'true'], ['large', 'false'], ['extra_large', 'false']]);

		first.children[2].dispatchEvent({ type: 'click' });
		assert.equal(switcher(), first, 'the same buttons stay on the page');
		assert.deepEqual(pressed(), [['small', 'false'], ['default', 'false'], ['large', 'true'], ['extra_large', 'false']]);

		first.children[0].dispatchEvent({ type: 'click' });
		assert.equal(switcher(), first);
		assert.deepEqual(pressed(), [['small', 'true'], ['default', 'false'], ['large', 'false'], ['extra_large', 'false']]);
	} finally {
		await harness.close();
	}
});

function offlineMemoryStorage(initial = {}) {
	const values = new Map(Object.entries(initial));
	return {
		getItem(key) {
			return values.has(key) ? values.get(key) : null;
		},
		setItem(key, value) {
			values.set(key, String(value));
		},
		removeItem(key) {
			values.delete(key);
		},
		values
	};
}

test('encrypted offline overview snapshot saves online, renders read-only offline, and wipes on 401 or opt-out', async () => {
	const sharedIndexedDb = createIndexedDb(await validConnectedRecord());
	const localStorage = offlineMemoryStorage();
	const refreshButton = new TestButtonElement();
	const settingsContent = new TestElement();
	const settingsActions = new TestElement();
	const overviewBtn = new TestButtonElement();
	overviewBtn.dataset = { clmView: 'overview' };
	const settingsBtn = new TestButtonElement();
	settingsBtn.dataset = { clmView: 'settings' };
	let failOffline = false;
	let failUnauthorized = false;

	const harness = await openStoredConnectionHarness({
		sharedIndexedDb,
		extraElements: [
			['#clm-refresh', refreshButton],
			['#clm-settings-content', settingsContent],
			['#clm-settings-actions', settingsActions]
		],
		viewButtons: [overviewBtn, settingsBtn],
		windowExtras: { localStorage },
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/refresh')) {
				if (failUnauthorized) return authFailedResponse();
			}
			if (pathname.endsWith('/assignments')) {
				if (failUnauthorized) return authFailedResponse();
				if (failOffline) throw new TypeError('Failed to fetch');
				return jsonResponse(overviewResponse([overviewItem({ title: 'Midweek Bible Reading' })]));
			}
			throw new Error(`Unexpected request: ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'initial online overview render',
		temporaryPrefix: 'clm-participant-offline-'
	});

	try {
		await waitFor(
			() => sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments'),
			'encrypted assignments snapshot in IndexedDB'
		);
		const rawEntry = sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').get('assignments');
		assert.equal(typeof rawEntry?.envelope?.iv, 'string');
		assert.equal(typeof rawEntry?.envelope?.ciphertext, 'string');
		assert.ok(rawEntry.envelope.ciphertext.length > 0);
		assert.equal(JSON.stringify(rawEntry).includes('Midweek Bible Reading'), false);

		failOffline = true;
		refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(
			() => descendants(harness.overviewContent).some((n) => String(n.className).startsWith('clm-offline-banner')),
			'offline banner in overview'
		);
		assert.ok(descendants(harness.overviewContent).some((n) => n.textContent === 'Midweek Bible Reading'));

		settingsBtn.dispatchEvent({ type: 'click' });
		await waitFor(
			() => descendants(settingsContent).some((n) => n.className === 'clm-storage-toggle'),
			'Settings offline toggle rendered'
		);
		const toggleCheckbox = descendants(settingsContent).find((n) => n.className === 'clm-storage-toggle')?.children?.[0];
		assert.ok(toggleCheckbox, 'Settings offline toggle should be rendered');
		toggleCheckbox.checked = false;
		toggleCheckbox.dispatchEvent({ type: 'change' });
		await waitFor(() => harness.asksToErase(), 'the question before erasing');
		harness.confirmDialog('Turn off and erase');
		await waitFor(
			() => !sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments'),
			'snapshots wiped after unchecking Keep saved copy'
		);
		assert.equal(localStorage.getItem('clm-app-keep-offline-copy'), '0');

		toggleCheckbox.checked = true;
		toggleCheckbox.dispatchEvent({ type: 'change' });
		overviewBtn.dispatchEvent({ type: 'click' });
		failOffline = false;
		refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(
			() => sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments'),
			're-cached assignments snapshot after re-enabling offline copy'
		);

		failUnauthorized = true;
		refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(
			() => sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').size === 0,
			'offline cache wiped after 401 revocation'
		);
	} finally {
		await harness.close();
	}
});

/**
 * A connected publisher's app over the real encrypted offline store. `net`
 * cuts the connection (`offline`) or makes GET /assignments fail (`assignmentsStatus`);
 * every request is recorded in `net.requests` with whether it could be cut short.
 * `answer` can reply first to a request that gets through; undefined falls back to the usual answers.
 */
async function openOfflineStoreHarness({
	answer = () => undefined,
	assignments = () => overviewResponse([overviewItem()]),
	instrument = (indexedDb) => indexedDb,
	ready,
	servant = territoryFixture.notServant,
	temporaryPrefix,
	windowExtras = {}
}) {
	const jpeg = new Uint8Array(64);
	jpeg.set([0xff, 0xd8], 0);
	jpeg.set([0xff, 0xd9], 62);
	const revision = Buffer.from(await webcrypto.subtle.digest('SHA-256', jpeg)).toString('hex');
	const net = { offline: false, assignmentsStatus: 200, requests: [] };
	const sharedIndexedDb = createIndexedDb(await validConnectedRecord());
	const localStorage = offlineMemoryStorage();
	const viewButton = (view) => {
		const button = new TestButtonElement();
		button.dataset = { clmView: view };
		button.classList = { toggle() {} };
		return button;
	};
	const territoriesNav = viewButton('territories');
	territoriesNav.hidden = true;
	const moreNav = viewButton('more');
	const moreContent = new TestElement();
	const settingsNav = viewButton('settings');
	const overviewNav = viewButton('overview');
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const settingsContent = new TestElement();
	const refreshButton = new TestButtonElement();
	const subtitle = new TestSubtitleElement();
	const harness = await openStoredConnectionHarness({
		sharedIndexedDb: instrument(sharedIndexedDb),
		extraElements: [
			['#clm-refresh', refreshButton],
			['#clm-settings-content', settingsContent],
			['#clm-territories-content', territoriesContent],
			['#clm-territories-nav', territoriesNav],
			['#clm-more-content', moreContent],
			['#clm-participant-subtitle', subtitle]
		],
		viewButtons: [overviewNav, settingsNav, territoriesNav, moreNav],
		windowExtras: { localStorage, ...windowExtras },
		fetchImpl: async (url, options) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			net.requests.push({ route, method: options.method, canBeCutShort: options.signal instanceof AbortSignal });
			if (net.offline) throw new TypeError('Failed to fetch');
			const special = await answer(route, options);
			if (special !== undefined) return special;
			if (route === 'me') return jsonResponse(participantProfile());
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'assignments') {
				return net.assignmentsStatus === 200
					? jsonResponse(assignments())
					: jsonResponse({ code: 'clm_bad_request', message: 'WordPress could not answer that.' }, net.assignmentsStatus);
			}
			if (route === 'territory-servant') return jsonResponse(servant);
			if (route === 'territory-servant/cards/terr-1') {
				return jsonResponse({ ...territoryFixture.card, mapCard: { ...territoryFixture.card.mapCard, byteSize: jpeg.length, revision } });
			}
			if (route === 'territory-servant/cards/terr-1/preview') {
				return new Response(jpeg, { headers: { 'Content-Type': 'image/jpeg' } });
			}
			throw new Error(`Unexpected participant web request: ${route}`);
		},
		ready: ready ?? (({ subtitle }) => (
			subtitle.textContent.includes('Updated')
			&& (!servant?.isTerritoryServant || territoriesContent.children.length > 0)
		)),
		readyDescription: 'the overview to load',
		temporaryPrefix
	});
	const store = (name) => sharedIndexedDb.dumpStore('clm-participant-offline-v1', name);
	return {
		...harness,
		net,
		sharedIndexedDb,
		localStorage,
		subtitle,
		settingsContent,
		territoriesContent,
		territoriesNav,
		moreContent,
		refreshButton,
		snapshots: () => store('snapshots'),
		maps: () => store('maps'),
		refresh: () => refreshButton.dispatchEvent({ type: 'click' }),
		show: (view) => ({ overview: overviewNav, settings: settingsNav, territories: territoriesNav, more: moreNav })[view].dispatchEvent({ type: 'click' }),
		async goOffline() {
			await waitFor(() => store('snapshots').has('assignments'), 'the saved copy to be written');
			net.offline = true;
			refreshButton.dispatchEvent({ type: 'click' });
			await waitFor(() => harness.toastText.textContent === 'Offline — showing saved copy.', 'the saved copy');
		},
		async saveMaps() {
			click(nodeWithText(territoriesContent, 'Save maps for offline use'), 'Save maps for offline use');
			await waitFor(() => nodeWithText(territoriesContent, 'Saved 1 map for offline use.') !== undefined, 'the map saved');
		},
		keepCopyToggle: () => descendants(settingsContent).find((node) => node.className === 'clm-storage-toggle').children[0]
	};
}

test('a counselor\'s own assignment on the Overview has his title and his room', async () => {
	const harness = await openOfflineStoreHarness({
		assignments: () => classroomsFixture.counselorAssignments,
		temporaryPrefix: 'clm-participant-counselor-'
	});
	try {
		const texts = heroTexts(harness.overviewContent);
		assert.equal(texts[1], 'Auxiliary Classroom Counselor');
		assert.ok(texts.includes('Auxiliary classroom 1'));
		assert.equal(texts.some((text) => text.includes('Chairman')), false);
	} finally {
		await harness.close();
	}
});

test('a student sees the study point in the header, and in the saved copy', async () => {
	const harness = await openOfflineStoreHarness({
		assignments: () => classroomsFixture.studentAssignments,
		temporaryPrefix: 'clm-participant-study-point-'
	});
	try {
		const line = 'Speaker, Auxiliary classroom 1, Study point: th study 7';
		assert.ok(heroTexts(harness.overviewContent).includes(line));
		await harness.goOffline();
		assert.ok(heroTexts(harness.overviewContent).includes(line), 'offline too');
	} finally {
		await harness.close();
	}
});

test('the saved copy keeps the Overview but never the shepherding visits', async () => {
	const harness = await openOfflineStoreHarness({
		assignments: () => ({
			...overviewResponse([overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' })]),
			fieldServiceMeetings: [overviewMeetings[0]],
			shepherdingVisits: overviewVisits,
			selfService: { notices: [{ id: 'notice-1', text: 'Private notice' }], publicTalkOutlines: { enabled: true, approved: true } }
		}),
		temporaryPrefix: 'clm-participant-offline-allow-list-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments'), 'the saved copy');
		const titles = () => overviewRows(harness.overviewContent).map(([title]) => title);
		assert.ok(titles().some((title) => title.startsWith('Visit to')), 'shown while connected');
		assert.ok(titles().includes('Field service meeting'));

		await harness.goOffline();
		assert.ok(harness.overviewContent.children[0].children[0].className.includes('clm-offline-banner--hero'), 'said in the header');
		assert.deepEqual(titles(), ['Field service meeting'], 'the group\'s meetings are part of the saved copy; who is visited is not');
		assert.equal(descendants(harness.overviewContent).some((node) => node.textContent.includes('Dora Publisher')), false);
	} finally {
		await harness.close();
	}
});

test('the reads behind the saved copy give up on a silent network; nothing else is cut short', async () => {
	const harness = await openOfflineStoreHarness({ temporaryPrefix: 'clm-participant-offline-read-timeout-' });
	try {
		// The inbox and the territories are read on their own once the other four have answered, the reports after the inbox.
		const asked = (route) => harness.net.requests.some((request) => request.route === route);
		await waitFor(() => asked('reports') && asked('territory-servant'), 'the inbox, territory and report reads');
		const reads = harness.net.requests.filter((request) => request.method === 'GET');
		assert.deepEqual(reads.slice(0, 4).map((request) => request.route).sort(), ['assignments', 'hall-duties', 'me', 'messages']);
		assert.deepEqual(reads.slice(4).map((request) => request.route).sort(), ['inbox', 'reports', 'territory-servant']);
		assert.equal(reads.every((request) => request.canBeCutShort), true);
	} finally {
		await harness.close();
	}
});

test('a saved Overview opened days later is sorted for today, not for the day it was saved', async () => {
	// Saved three days ago in the congregation's time zone (UTC here); opened today.
	const iso = (date) => date.toISOString().slice(0, 10);
	const shift = (day, days) => iso(new Date(Date.parse(`${day}T00:00:00Z`) + days * 86_400_000));
	const today = iso(new Date());
	const savedDay = shift(today, -3);
	const weekStart = shift(savedDay, -((new Date(`${savedDay}T00:00:00Z`).getUTCDay() + 6) % 7));
	const weekEnd = shift(weekStart, 6);
	const harness = await openOfflineStoreHarness({
		assignments: () => ({
			from: shift(savedDay, -10),
			to: shift(savedDay, 100),
			overview: {
				contractVersion: 1,
				generatedAt: `${savedDay}T08:30:00Z`,
				timezone: 'UTC',
				from: shift(savedDay, -10),
				to: shift(savedDay, 100),
				today: savedDay,
				weekStart,
				weekEnd,
				revision: 'a'.repeat(64),
				items: [
					overviewItem({ id: 'meeting:saved-day', occurrenceDate: savedDay, title: 'Part on the saved day', bucket: 'today' }),
					overviewItem({ id: 'meeting:opened-day', occurrenceDate: today, title: 'Part on the day it is opened', bucket: today <= weekEnd ? 'thisWeek' : 'upcoming' })
				]
			}
		}),
		temporaryPrefix: 'clm-participant-offline-rebase-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments'), 'the saved copy');
		assert.deepEqual(heroTexts(harness.overviewContent).slice(1, 3), ['Part on the saved day', `${siteDay(savedDay)}, today`]);
		assert.deepEqual(overviewRows(harness.overviewContent).map(([title]) => title), ['Part on the day it is opened']);

		await harness.goOffline();
		assert.deepEqual(heroTexts(harness.overviewContent).slice(2, 4), ['Part on the day it is opened', `${siteDay(today)}, today`], 'after the note that it is a saved copy');
		assert.deepEqual(overviewRows(harness.overviewContent), [], 'an earlier part is past');
	} finally {
		await harness.close();
	}
});

test('the offline notice stays until it is dismissed or a refresh succeeds, and VoiceOver hears it once', async () => {
	// The notes' 5-second timers, kept here and fired by hand.
	const expiries = [];
	const harness = await openOfflineStoreHarness({
		temporaryPrefix: 'clm-participant-offline-notice-stays-',
		windowExtras: {
			setTimeout: (callback, delay, ...args) => {
				if (delay !== 5000) return setTimeout(callback, delay, ...args);
				const expiry = { callback, cleared: false };
				expiries.push(expiry);
				return expiry;
			},
			clearTimeout: (timer) => {
				if (expiries.includes(timer)) timer.cleared = true;
				else clearTimeout(timer);
			}
		}
	});
	const pending = () => expiries.filter((expiry) => !expiry.cleared);
	const shown = () => harness.toast.hidden === false && harness.toastText.textContent === 'Offline — showing saved copy.';
	try {
		await harness.goOffline();
		assert.ok(shown());
		assert.equal(harness.toast.className, 'clm-app-toast clm-admin-toast clm-app-notice--warning');
		// Said once, politely, by the note itself: the page message is empty and hidden.
		assert.equal(harness.toast.getAttribute('role'), 'status');
		assert.equal(harness.toast.getAttribute('aria-live'), 'polite');
		assert.equal(harness.message.hidden, true);
		assert.equal(harness.message.textContent, '');
		assert.equal(harness.toastDismiss.hidden, false, 'it can be dismissed');
		assert.equal(harness.toastDismiss.textContent, 'Dismiss');
		// No timer takes it away, and one left from an earlier note does not either.
		assert.deepEqual(pending(), []);
		for (const expiry of expiries) expiry.callback();
		assert.ok(shown(), 'still there after 5 seconds');
		// A tap on the note itself does not close it: only Dismiss does.
		harness.toast.dispatchEvent({ type: 'click' });
		assert.ok(shown());
		harness.toastDismiss.dispatchEvent({ type: 'click', stopPropagation() {} });
		assert.equal(harness.toast.hidden, true, 'Dismiss takes it away');
		assert.equal(harness.toastText.textContent, '');

		// Still offline: the next Refresh says it again, and it stays again.
		await harness.goOffline();
		assert.ok(shown());
		assert.deepEqual(pending(), []);

		// The next load that succeeds takes it away.
		harness.net.offline = false;
		harness.subtitle.textContent = '';
		harness.refresh();
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the refresh that succeeds');
		assert.equal(harness.toast.hidden, true, 'gone once WordPress answered');
		assert.equal(harness.toastText.textContent, '');
	} finally {
		await harness.close();
	}
});

test('offline, the Maps button opens the downloaded cards', async () => {
	const harness = await openOfflineStoreHarness({ servant: territoryFixture.servant, temporaryPrefix: 'clm-participant-offline-territories-' });
	try {
		await harness.saveMaps();
		assert.ok(harness.maps().has('index'));
		assert.ok(harness.maps().has('map:terr-1'));

		await harness.goOffline();
		assert.equal(harness.territoriesNav.hidden, false);
		harness.show('territories');
		assert.equal(harness.territoriesContent.hidden, false, 'Maps opens');
		assert.equal(harness.overviewContent.hidden, true);
		assert.ok(nodeWithText(harness.territoriesContent, 'Downloaded cards'));

		click(nodeWithText(harness.territoriesContent, 'Open saved map'), 'Open saved map');
		await waitFor(() => descendants(harness.territoriesContent).some((node) => node.className === 'clm-territory-map'), 'the saved map');
	} finally {
		await harness.close();
	}
});

test('saving maps updates only its own line, so the rest of Territories is left as it is', async () => {
	const harness = await openOfflineStoreHarness({ servant: territoryFixture.servant, temporaryPrefix: 'clm-participant-offline-batch-' });
	try {
		const before = [...harness.territoriesContent.children];
		assert.ok(before.length > 0);
		await harness.saveMaps();
		assert.equal(harness.territoriesContent.children.length, before.length);
		assert.equal(harness.territoriesContent.children.every((node, index) => node === before[index]), true, 'nothing was drawn again');
		const button = nodeWithText(harness.territoriesContent, 'Save maps for offline use');
		assert.equal(button.disabled, false);
	} finally {
		await harness.close();
	}
});

test('turning the saved copy off erases the downloaded maps too, in the same Settings card', async () => {
	const harness = await openOfflineStoreHarness({ servant: territoryFixture.servant, temporaryPrefix: 'clm-participant-offline-opt-out-' });
	try {
		await harness.saveMaps();
		await waitFor(() => harness.snapshots().has('assignments'), 'the saved copy');
		harness.show('settings');
		const cards = [...harness.settingsContent.children];
		const toggle = harness.keepCopyToggle();
		toggle.checked = false;
		toggle.dispatchEvent({ type: 'change' });
		await waitFor(() => harness.asksToErase(), 'the question');
		assert.ok(harness.snapshots().size > 0, 'nothing is erased before the answer');
		harness.confirmDialog('Turn off and erase');
		await waitFor(() => harness.maps().size === 0 && harness.snapshots().size === 0, 'everything saved erased');
		await waitFor(() => harness.toastText.textContent !== '', 'what was done');
		assert.equal(harness.toastText.textContent, 'Offline copy turned off. Saved copy and downloaded maps erased.');
		// The card was brought up to date where it stands: the control just used is still there.
		assert.equal(harness.settingsContent.children.every((node, index) => node === cards[index]), true);
		assert.equal(harness.keepCopyToggle(), toggle);
		// No maps are saved while it is off.
		assert.equal(nodeWithText(harness.territoriesContent, 'Save maps for offline use'), undefined);
	} finally {
		await harness.close();
	}
});

test('Refresh on Settings loads everything again and saves the copy just turned on', async () => {
	const harness = await openOfflineStoreHarness({ temporaryPrefix: 'clm-participant-offline-settings-refresh-' });
	const asked = (route) => harness.net.requests.filter((request) => request.route === route).length;
	try {
		await waitFor(() => harness.snapshots().has('participant'), 'the saved copy');
		harness.show('settings');
		const toggle = harness.keepCopyToggle();
		toggle.checked = false;
		toggle.dispatchEvent({ type: 'change' });
		await waitFor(() => harness.asksToErase(), 'the question');
		assert.ok(harness.snapshots().size > 0, 'nothing is erased before the answer');
		harness.confirmDialog('Turn off and erase');
		await waitFor(() => harness.snapshots().size === 0, 'the saved copy erased');
		toggle.checked = true;
		toggle.dispatchEvent({ type: 'change' });
		assert.equal(harness.toastText.textContent, 'Offline copy will update on next refresh.');
		await waitFor(() => nodeWithText(harness.settingsContent, 'No saved copy yet') !== undefined, 'the storage line');

		const firstCard = harness.settingsContent.children[0];
		harness.net.requests.length = 0;
		harness.refresh();
		const busy = harness.refreshButton.disabled;
		await waitFor(() => harness.refreshButton.disabled === false, 'the refresh to end');
		await waitFor(
			() => harness.snapshots().has('assignments') && harness.snapshots().has('participant'),
			'the copy is saved, as Settings said',
		);
		assert.equal(busy, true, 'busy meanwhile, as on the other views');
		assert.equal(asked('me'), 1);
		assert.equal(asked('assignments'), 1);
		assert.equal(harness.toast.hidden, true, 'nothing left to say');

		assert.equal(harness.settingsContent.hidden, false, 'Settings stays open');
		assert.notEqual(harness.settingsContent.children[0], firstCard, 'Settings is drawn again');
		await waitFor(() => descendants(harness.settingsContent).some((node) => node.textContent.startsWith('Saved copy: ')), 'the size of the saved copy');
	} finally {
		await harness.close();
	}
});

test('Refresh on Settings without a connection shows the saved copy, and one WordPress refuses empties Settings', async () => {
	const harness = await openOfflineStoreHarness({ temporaryPrefix: 'clm-participant-offline-settings-failed-refresh-' });
	const firstCard = () => harness.settingsContent.children[0];
	try {
		await waitFor(() => harness.snapshots().has('participant'), 'the saved copy');
		harness.show('settings');
		const connected = firstCard();
		assert.ok(connected);
		await harness.goOffline();
		assert.equal(harness.settingsContent.hidden, false, 'Settings stays open');
		assert.notEqual(firstCard(), connected, 'and is drawn again');

		harness.net.offline = false;
		harness.net.assignmentsStatus = 400;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'WordPress could not answer that.', 'the refusal');
		assert.deepEqual(harness.settingsContent.children, []);
		assert.equal(harness.settingsContent.hidden, true);
		assert.equal(harness.refreshButton.disabled, false);
	} finally {
		await harness.close();
	}
});

test('a downloaded map is deleted once it is more than 30 days old', async () => {
	const harness = await openOfflineStoreHarness({ servant: territoryFixture.servant, temporaryPrefix: 'clm-participant-offline-map-age-' });
	const realNow = Date.now;
	try {
		await harness.saveMaps();
		assert.ok(harness.maps().has('map:terr-1'));
		Date.now = () => realNow() + 31 * 86_400_000;
		harness.refresh();
		await waitFor(() => harness.maps().size === 0, 'the old map deleted');
	} finally {
		Date.now = realNow;
		await harness.close();
	}
});

test('a refresh WordPress refuses empties the name in the header along with the views', async () => {
	const harness = await openOfflineStoreHarness({ temporaryPrefix: 'clm-participant-offline-refused-' });
	try {
		assert.match(harness.subtitle.textContent, /^Thandi Test · Updated /);
		harness.net.assignmentsStatus = 400;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'WordPress could not answer that.', 'the refusal');
		await waitFor(() => nodeWithText(harness.overviewContent, 'Try again') !== undefined, 'a way to try again');
		assert.equal(descendants(harness.overviewContent).some((node) => /Bible Reading|Thandi/.test(node.textContent)), false, 'nothing private is left');
		assert.equal(harness.subtitle.textContent, '');
		assert.equal(harness.subtitle.hidden, true);
	} finally {
		await harness.close();
	}
});

// --- Notifications (Web Push) on this device ---

function pushServerKey(fill) {
	const bytes = new Uint8Array(65).fill(fill);
	bytes[0] = 4;
	return bytes;
}

/**
 * The connected app with a browser that supports Web Push. `browser` is what the
 * browser holds, `server` is what WordPress holds, and `net` says how the next
 * request is answered.
 */
async function openNotificationsHarness({ existingKey = null, serverSubscribed = false, requestAnswer = 'granted', workerReady = true, reportRemindersAvailable, temporaryPrefix }) {
	const serverKey = pushServerKey(7);
	const browser = { subscription: null, subscribed: [], unsubscribed: 0, made: 0, permission: 'default', requestAnswer };
	const makeSubscription = (keyBytes) => {
		browser.made += 1;
		const endpoint = `https://web.push.apple.com/subscription-${browser.made}`;
		const subscription = {
			endpoint,
			options: { applicationServerKey: Uint8Array.from(keyBytes).buffer },
			toJSON: () => ({ endpoint, keys: { p256dh: 'p'.repeat(87), auth: 'a'.repeat(22) } }),
			async unsubscribe() {
				browser.unsubscribed += 1;
				if (browser.subscription === subscription) browser.subscription = null;
				return true;
			}
		};
		return subscription;
	};
	if (existingKey) browser.subscription = makeSubscription(existingKey);
	const registration = {
		getNotifications: async () => {
			if (!browser.shown) throw new Error('This browser does not tell.');
			return browser.shown;
		},
		pushManager: {
			getSubscription: async () => browser.subscription,
			async subscribe(options) {
				browser.subscribed.push(options);
				browser.subscription = makeSubscription(new Uint8Array(options.applicationServerKey));
				return browser.subscription;
			}
		}
	};
	const server = { subscribed: serverSubscribed, puts: [], deletes: 0 };
	const net = { putStatus: 200, deleteStatus: 200 };
	const status = () => ({
		vapidPublicKey: Buffer.from(serverKey).toString('base64url'),
		subscribed: server.subscribed,
		notifyMessages: true,
		notifyAssignments: true,
		notifyInbox: true,
		// Left out unless a test sets it, as an older plugin leaves it out.
		...(reportRemindersAvailable === undefined ? {} : { reportRemindersAvailable })
	});
	const settingsContent = new TestElement();
	settingsContent.hidden = true;
	const settingsNav = new TestButtonElement();
	settingsNav.dataset = { clmView: 'settings' };
	settingsNav.classList = { toggle() {} };
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['#clm-settings-content', settingsContent]],
		viewButtons: [settingsNav],
		navigatorExtras: {
			// A worker stuck installing (or never registered) leaves ready unsettled for ever.
			serviceWorker: { ready: workerReady ? Promise.resolve(registration) : new Promise(() => {}), register: async () => registration }
		},
		windowExtras: {
			// The 5-second wait for a ready service worker is cut short here.
			...(workerReady ? {} : { setTimeout: (callback, delay, ...args) => setTimeout(callback, delay === 5000 ? 5 : delay, ...args) }),
			Notification: {
				get permission() {
					return browser.permission;
				},
				async requestPermission() {
					browser.permission = browser.requestAnswer;
					return browser.requestAnswer;
				}
			},
			PushManager: function PushManager() {}
		},
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse([]));
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/inbox')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/web-push/subscription')) {
				if (options.method === 'PUT') {
					if (net.putStatus !== 200) return jsonResponse({ code: 'untrusted_push_endpoint', message: 'Push subscription service host is not recognized.' }, net.putStatus);
					server.puts.push(JSON.parse(options.body));
					server.subscribed = true;
				} else if (options.method === 'DELETE') {
					server.deletes += 1;
					if (net.deleteStatus !== 200) return jsonResponse({ code: 'rate_limited', message: 'Too many requests. Try again later.' }, net.deleteStatus);
					server.subscribed = false;
					return jsonResponse({ deleted: true });
				}
				return jsonResponse(status());
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix
	});
	settingsNav.dispatchEvent({ type: 'click' });
	const control = (name) => descendants(settingsContent).find((node) => node.dataset?.[name] === '1');
	await waitFor(() => control('clmPushEnable') || control('clmPushDisable'), 'the Notifications card');
	return { ...harness, browser, server, net, serverKey, settingsContent, control };
}

test('the Notifications card stops waiting for a service worker that never becomes ready', async () => {
	const notReady = 'Notifications are not ready on this device yet. Close this app completely (swipe it away in the app switcher), open it again from the Home Screen icon, then try again.';
	const harness = await openNotificationsHarness({ serverSubscribed: true, workerReady: false, temporaryPrefix: 'clm-participant-push-not-ready-' });
	try {
		// Not "Checking notification status…" for ever: the card says what to do.
		assert.ok(descendants(harness.settingsContent).some((node) => node.textContent === notReady));
		click(harness.control('clmPushEnable'), 'Enable notifications');
		await waitFor(() => harness.toastText.textContent === notReady, 'the not-ready message');
		assert.equal(harness.browser.subscribed.length, 0);
		assert.equal(harness.server.puts.length, 0);
	} finally {
		await harness.close();
	}
});

test('the Notifications card says when the congregation has not turned report reminders on', async () => {
	const offLine = 'Your congregation has not turned on report reminders, so none are sent for now.';
	for (const [name, reportRemindersAvailable, expected] of [['switched off', false, offLine], ['switched on', true, null], ['an answer without the key', undefined, null]]) {
		const harness = await openNotificationsHarness({ existingKey: pushServerKey(7), serverSubscribed: true, reportRemindersAvailable, temporaryPrefix: 'clm-participant-push-reports-off-' });
		try {
			await waitFor(() => harness.control('clmPushReports'), `the report tick box (${name})`);
			// The device's choice is shown as it is stored either way.
			assert.equal(harness.control('clmPushReports').checked, true, name);
			const note = harness.control('clmPushReportsOff');
			assert.equal(note ? note.textContent : null, expected, name);
		} finally {
			await harness.close();
		}
	}
});

test('Enable notifications replaces a browser subscription made for another server key', async () => {
	// The site's key changed (the plugin's data was removed and set up again), but the Home Screen app kept its subscription.
	const harness = await openNotificationsHarness({ existingKey: pushServerKey(9), temporaryPrefix: 'clm-participant-push-key-' });
	try {
		const old = harness.browser.subscription;
		click(harness.control('clmPushEnable'), 'Enable notifications');
		await waitFor(() => harness.server.puts.length === 1, 'the subscription to reach WordPress');
		assert.equal(harness.browser.unsubscribed, 1, 'the old subscription is given up');
		assert.equal(harness.browser.subscribed.length, 1);
		assert.deepEqual([...new Uint8Array(harness.browser.subscribed[0].applicationServerKey)], [...harness.serverKey]);
		assert.equal(harness.browser.subscribed[0].userVisibleOnly, true);
		assert.notEqual(harness.server.puts[0].endpoint, old.endpoint);
		assert.equal(harness.server.puts[0].endpoint, harness.browser.subscription.endpoint);
		await waitFor(() => harness.control('clmPushMessages'), 'the tick boxes');
		// The Enable button is gone; the focus is on the control that took its place.
		assert.equal(harness.control('clmPushMessages').focused, true);
	} finally {
		await harness.close();
	}
});

test('Enable notifications replaces a browser subscription WordPress no longer has', async () => {
	// WordPress dropped the subscription (the push service said it was gone, or kept refusing it), so the card
	// says notifications are off. The browser still holds that subscription, made for this same server key.
	const harness = await openNotificationsHarness({ existingKey: pushServerKey(7), temporaryPrefix: 'clm-participant-push-dropped-' });
	try {
		const old = harness.browser.subscription;
		click(harness.control('clmPushEnable'), 'Enable notifications');
		await waitFor(() => harness.server.puts.length === 1, 'the subscription to reach WordPress');
		assert.equal(harness.browser.unsubscribed, 1, 'the dropped subscription is given up');
		assert.equal(harness.browser.subscribed.length, 1);
		assert.deepEqual([...new Uint8Array(harness.browser.subscribed[0].applicationServerKey)], [...harness.serverKey]);
		assert.notEqual(harness.server.puts[0].endpoint, old.endpoint);
		assert.equal(harness.server.puts[0].endpoint, harness.browser.subscription.endpoint);
	} finally {
		await harness.close();
	}
});

test('Enable notifications keeps a browser subscription that WordPress has and that was made for this server key', async () => {
	const harness = await openNotificationsHarness({ existingKey: pushServerKey(7), temporaryPrefix: 'clm-participant-push-same-key-' });
	try {
		const kept = harness.browser.subscription;
		// The card was drawn while WordPress had no subscription; by the time of the tap it has this one.
		harness.server.subscribed = true;
		click(harness.control('clmPushEnable'), 'Enable notifications');
		await waitFor(() => harness.server.puts.length === 1, 'the subscription to reach WordPress');
		assert.equal(harness.browser.unsubscribed, 0);
		assert.deepEqual(harness.browser.subscribed, []);
		assert.equal(harness.server.puts[0].endpoint, kept.endpoint);
	} finally {
		await harness.close();
	}
});

test('a subscription WordPress refuses is not kept in the browser', async () => {
	const harness = await openNotificationsHarness({ temporaryPrefix: 'clm-participant-push-refused-' });
	try {
		harness.net.putStatus = 400;
		click(harness.control('clmPushEnable'), 'Enable notifications');
		await waitFor(() => harness.toastText.textContent === 'Push subscription service host is not recognized.', 'the refusal');
		assert.equal(harness.browser.subscribed.length, 1);
		assert.equal(harness.browser.subscription, null);
		assert.equal(harness.browser.unsubscribed, 1);
		assert.ok(harness.control('clmPushEnable'), 'Enable is still offered');
	} finally {
		await harness.close();
	}
});

test('Turn off notifications asks WordPress first, and a failure leaves them on to try again', async () => {
	const harness = await openNotificationsHarness({ existingKey: pushServerKey(7), serverSubscribed: true, temporaryPrefix: 'clm-participant-push-off-' });
	try {
		harness.net.deleteStatus = 429;
		click(harness.control('clmPushDisable'), 'Turn off notifications');
		await waitFor(() => harness.toastText.textContent === 'Too many requests. Try again later.', 'the failed turn-off');
		assert.equal(harness.server.deletes, 1);
		assert.equal(harness.browser.unsubscribed, 0, 'the browser keeps its subscription while WordPress still has it');
		const closed = [];
		harness.browser.shown = [{ close: () => closed.push('New assignment') }];
		assert.ok(harness.control('clmPushDisable'), 'the card still says notifications are on');

		harness.net.deleteStatus = 200;
		click(harness.control('clmPushDisable'), 'Turn off notifications');
		await waitFor(() => harness.control('clmPushEnable'), 'the card to say notifications are off');
		assert.equal(harness.server.subscribed, false);
		assert.equal(harness.browser.unsubscribed, 1);
		assert.deepEqual(closed, [], 'the same person still uses this device, so the alerts stay');
		assert.equal(harness.control('clmPushEnable').focused, true);
		assert.equal(harness.toastText.textContent, 'Notifications turned off for this device.');
	} finally {
		await harness.close();
	}
});

test('a closed permission question can be asked again, and a refusal shows how to allow notifications', async () => {
	const harness = await openNotificationsHarness({ requestAnswer: 'default', temporaryPrefix: 'clm-participant-push-permission-' });
	try {
		click(harness.control('clmPushEnable'), 'Enable notifications');
		await waitFor(() => harness.toastText.textContent === 'Notifications were not allowed. Tap Enable notifications to try again.', 'the not-allowed message');
		assert.ok(harness.control('clmPushEnable'), 'Enable is still offered');
		assert.deepEqual(harness.server.puts, []);

		harness.browser.requestAnswer = 'denied';
		click(harness.control('clmPushEnable'), 'Enable notifications');
		await waitFor(() => harness.control('clmPushEnable') === undefined, 'the Enable button to go');
		const blocked = 'Notifications are blocked for this app. Re-enable them in your device Settings app under Notifications.';
		assert.equal(harness.toastText.textContent, blocked);
		assert.ok(nodeWithText(harness.settingsContent, blocked), 'the card says how to allow notifications');
		assert.deepEqual(harness.browser.subscribed, []);
	} finally {
		await harness.close();
	}
});

test('Participant Inbox view renders updates, updates badge, and marks notifications read', async () => {
	const inboxContent = new TestElement();
	inboxContent.hidden = true;
	const inboxBadge = new TestElement();
	inboxBadge.hidden = true;
	const inboxNav = new TestButtonElement();
	inboxNav.dataset = { clmView: 'inbox' };
	inboxNav.classList = { toggle() {} };
	const overviewNav = new TestButtonElement();
	overviewNav.dataset = { clmView: 'overview' };
	overviewNav.classList = { toggle() {} };
	let inboxState = {
		items: [
			{
				id: 'notif-1',
				kind: 'report_submitted',
				category: 'field_service_report',
				title: 'Field service report',
				body: 'Jane Smith sent her report for November 2026.',
				targetTab: 'field_service',
				occurrenceDate: null,
				previousDate: null,
				month: 11,
				year: 2026,
				createdAt: '2026-12-01T08:15:00Z',
				readAt: null
			},
			{
				id: 'notif-2',
				kind: 'assignment_assigned',
				category: 'midweek_part',
				title: 'New assignment',
				body: 'Bible Reading on Thu 10 Dec 2026.',
				targetTab: 'assignments',
				occurrenceDate: '2026-12-10',
				previousDate: null,
				month: null,
				year: null,
				createdAt: '2026-12-01T09:00:00Z',
				readAt: null
			}
		],
		unreadCount: 2,
		version: 'a'.repeat(64),
		versionToken: 'b'.repeat(64)
	};
	const postedRoutes = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['#clm-inbox-content', inboxContent],
			['#clm-inbox-badge', inboxBadge],
		],
		viewButtons: [overviewNav, inboxNav],
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse([]));
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/inbox')) return jsonResponse(inboxState);
			if (pathname.endsWith('/inbox/read-all') && options.method === 'POST') {
				postedRoutes.push('read-all');
				inboxState = {
					...inboxState,
					items: inboxState.items.map((item) => ({ ...item, readAt: '2026-12-02T09:00:00Z' })),
					unreadCount: 0,
					version: 'c'.repeat(64)
				};
				return jsonResponse(inboxState);
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix: 'clm-participant-inbox-'
	});
	try {
		await waitFor(() => inboxBadge.textContent === '2' && inboxBadge.hidden === false, 'inbox badge updated');
		inboxNav.dispatchEvent({ type: 'click' });
		await waitFor(() => descendants(inboxContent).some((n) => n.dataset?.clmInboxMarkAll === '1'), 'inbox rendered');
		assert.ok(nodeWithText(inboxContent, 'Jane Smith sent her report for November 2026.'));
		assert.ok(nodeWithText(inboxContent, 'Bible Reading on Thu 10 Dec 2026.'));
		click(descendants(inboxContent).find((n) => n.dataset?.clmInboxMarkAll === '1'), 'Mark all read');
		await waitFor(() => postedRoutes.includes('read-all') && inboxBadge.hidden === true, 'all inbox items marked read');
	} finally {
		await harness.close();
	}
});

/*
 * The inbox is read on its own, after the Overview's reads have answered, and
 * opening it (also from an alert) reuses a copy that has only just arrived.
 */
const inboxFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-inbox-v1.json', import.meta.url),
	'utf8'
)).inbox;
const personalTerritoriesFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-personal-territories-v1.json', import.meta.url),
	'utf8'
));
const OVERVIEW_BURST = ['assignments', 'hall-duties', 'me', 'messages'];

function inboxViewButton(view) {
	const button = new TestButtonElement();
	button.dataset = { clmView: view };
	button.classList = { toggle() {} };
	return button;
}

/**
 * A connected publisher with an Inbox tab. `answer(route, options)` may answer a
 * route instead of the stock answer; every request is kept in `requests`.
 */
async function openInboxHarness({ temporaryPrefix, hash = '', answer = () => undefined, ready, readyDescription, serviceWorker = null, extraElements = [], extraViewButtons = [], navigatorExtras = {} }) {
	const inboxContent = new TestElement();
	inboxContent.hidden = true;
	const inboxBadge = new TestElement();
	const title = new TestElement();
	const refreshButton = new TestButtonElement();
	const overviewNav = inboxViewButton('overview');
	const inboxNav = inboxViewButton('inbox');
	const notices = morePage('notices');
	const requests = [];
	let inbox = structuredClone(inboxFixture);
	const location = Object.assign(new URL(`${origin}/clm/app/${hash}`), { reload() {} });
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['#clm-inbox-content', inboxContent],
			['#clm-inbox-badge', inboxBadge],
			['#clm-participant-title', title],
			['#clm-refresh', refreshButton],
			...notices.elements.extraElements,
			...extraElements
		],
		viewButtons: [overviewNav, inboxNav, ...notices.elements.viewButtons, ...extraViewButtons],
		navigatorExtras: serviceWorker === null ? navigatorExtras : { ...navigatorExtras, serviceWorker },
		windowExtras: { location },
		fetchImpl: async (url, options) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			requests.push({ route, search: new URL(String(url)).search, method: options.method, canBeCutShort: options.signal instanceof AbortSignal });
			const special = await answer(route, options);
			if (special !== undefined) return special;
			if (route === 'me') return jsonResponse(participantProfile());
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'assignments') return jsonResponse(overviewResponse([]));
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'territory-servant') return jsonResponse(territoryFixture.notServant);
			if (route === 'inbox') return jsonResponse(inbox);
			if (route === 'inbox/read-all' && options.method === 'POST') {
				inbox = {
					...inbox,
					items: inbox.items.map((item) => ({ ...item, readAt: item.readAt ?? '2026-12-02T09:00:00Z' })),
					unreadCount: 0,
					version: 'c'.repeat(32)
				};
				return jsonResponse(inbox);
			}
			if (route.startsWith('inbox/') && route.endsWith('/read') && options.method === 'POST') {
				const id = decodeURIComponent(route.slice('inbox/'.length, -'/read'.length));
				inbox = {
					...inbox,
					items: inbox.items.map((item) => (item.id === id ? { ...item, readAt: '2026-12-02T09:00:00Z' } : item)),
					unreadCount: Math.max(0, inbox.unreadCount - 1),
					version: 'd'.repeat(32)
				};
				return jsonResponse(inbox);
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${route}`);
		},
		ready: ready ?? (({ subtitle }) => subtitle.textContent.includes('Updated')),
		readyDescription: readyDescription ?? 'the overview to load',
		temporaryPrefix
	});
	const inboxReads = () => requests.filter((request) => request.method === 'GET' && request.route === 'inbox');
	const rows = () => descendants(inboxContent).filter((node) => node.dataset?.clmInboxId);
	return {
		...harness,
		requests,
		inboxReads,
		rows,
		inboxContent,
		inboxBadge,
		title,
		refreshButton,
		overviewNav,
		inboxNav,
		notices,
		markAll: () => descendants(inboxContent).find((node) => node.dataset?.clmInboxMarkAll === '1'),
		summary: () => descendants(inboxContent).find((node) => node.dataset?.clmInboxSummary === '1')
	};
}

/** Long enough for what is under way on the page last opened to have been taken in, when it must change nothing. */
async function settle() {
	await new Promise((resolve) => setTimeout(resolve, 40));
	await pageEnded();
}

/** An approved publisher's page with its More button and its Public witnessing view. */
async function openWitnessingHarness({ temporaryPrefix, approved = () => true, answer = () => undefined }) {
	const content = new TestElement();
	content.hidden = true;
	const moreContent = new TestElement();
	moreContent.hidden = true;
	const moreNav = inboxViewButton('more');
	const bodies = [];
	let assignmentReads = 0;
	const harness = await openInboxHarness({
		temporaryPrefix,
		extraElements: [
			['#clm-public-witnessing-content', content],
			['#clm-more-content', moreContent],
			['#clm-more-nav', moreNav]
		],
		extraViewButtons: [moreNav],
		answer: async (route, options) => {
			const special = await answer(route, options);
			if (special !== undefined) return special;
			if (route === 'me') return jsonResponse({ ...participantProfile(), ...(approved() ? { publicWitnessing: true } : {}) });
			if (route === 'public-witnessing') return jsonResponse(witnessingFixture.list);
			// The app opened before the shift was booked; every later read has it.
			if (route === 'assignments') {
				assignmentReads += 1;
				return jsonResponse({
					...overviewResponse([]),
					witnessingShifts: assignmentReads === 1 ? [] : witnessingFixture.witnessingShifts
				});
			}
			if (route.startsWith('public-witnessing/shifts/')) {
				bodies.push({ route, body: JSON.parse(options.body) });
				return jsonResponse(route.endsWith('/book') ? witnessingFixture.booked : witnessingFixture.cancelled);
			}
			return undefined;
		}
	});
	const buttons = () => descendants(content).filter((node) => node.dataset?.clmPwShift);
	const press = (button) => button.dispatchEvent({ type: 'click' });
	/** Its row on More, which opens here first; undefined when it is not there. */
	const moreRow = () => {
		press(moreNav);
		return descendants(moreContent).find((node) => node.dataset?.clmMoreTarget === 'public-witnessing');
	};
	const open = () => {
		const entry = moreRow();
		assert.ok(entry, 'More lists Public witnessing');
		press(entry);
	};
	/**
	 * Waits until the page has sent these after its start-up reads. A request still on its way
	 * when the page is closed goes out in the next test, which then sees one read too many.
	 */
	const allSent = async (routes = []) => {
		const wanted = [...OVERVIEW_BURST, 'inbox', 'territory-servant', 'reports', ...routes].sort();
		const sent = () => harness.requests.map((request) => request.route).sort();
		await waitFor(() => sent().length >= wanted.length, 'the last requests of the page');
		assert.deepEqual(sent(), wanted);
		await settle();
	};
	return { ...harness, content, moreContent, moreNav, bodies, buttons, press, moreRow, open, allSent };
}

test('an approved publisher finds Public witnessing under More, with days and times to read', async () => {
	const harness = await openWitnessingHarness({ temporaryPrefix: 'clm-participant-witnessing-more-' });
	try {
		assert.equal(harness.moreRow().getAttribute('aria-label'), null, 'nothing is booked yet, so the row says nothing about it');
		harness.open();
		await waitFor(() => harness.buttons().length > 0, 'the shifts');
		assert.equal(harness.content.hidden, false);
		assert.equal(harness.title.textContent, 'Public witnessing');
		const texts = descendants(harness.content).map((node) => node.textContent);
		assert.equal(texts.some((text) => /2030-0/.test(text)), false, 'no raw dates');
		assert.ok(texts.includes('With Daniel Osei'));
		// The Overview has the shift it now knows of, and is read once more for its saved copy.
		const ownShifts = () => overviewRows(harness.overviewContent).map(([title, line]) => `${title}, ${line}`);
		const reads = () => harness.requests.filter((request) => request.route === 'assignments').length;
		assert.equal(ownShifts().length, 1);
		assert.match(ownShifts()[0], /^Public witnessing, .*9:30.*11:00.*, Station Square/);
		await waitFor(() => reads() === 2, 'the assignments to be read again');
		assert.equal(ownShifts().length, 1);
		assert.match(ownShifts()[0], /^Public witnessing, .*9:30.*11:00.*, Station Square/);
		// The same shifts again change nothing, so nothing more is read.
		assert.equal(harness.moreRow().getAttribute('aria-label'), 'Public witnessing, 1 shift booked');
		harness.open();
		await waitFor(() => harness.requests.filter((request) => request.route === 'public-witnessing').length === 2, 'the list again');
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.equal(reads(), 2);

		// From the shift's row on the Overview, and back there.
		harness.press(harness.overviewNav);
		const seeAll = descendants(openRow(harness, 'Public witnessing')).find((node) => node.textContent === 'See all shifts');
		harness.press(seeAll);
		assert.equal(harness.title.textContent, 'Public witnessing');
		await waitFor(() => harness.requests.filter((request) => request.route === 'public-witnessing').length === 3, 'the list once more');
		await settle();
	} finally {
		await harness.close();
	}
});

test('somebody who is not approved has no Public witnessing, and losing the approval ends it', async () => {
	const without = await openWitnessingHarness({ temporaryPrefix: 'clm-participant-witnessing-none-', approved: () => false });
	try {
		assert.equal(without.moreRow(), undefined);
		// Nothing but the start-up reads: the shifts are not asked for.
		await without.allSent();
	} finally {
		await without.close();
	}

	const refusal = witnessingFixture.errors.find((error) => error.code === 'clm_public_witnessing_not_approved');
	const lost = await openWitnessingHarness({
		temporaryPrefix: 'clm-participant-witnessing-lost-',
		answer: (route) => (route === 'public-witnessing' ? jsonResponse(refusal, refusal.status) : undefined)
	});
	try {
		lost.open();
		await waitFor(() => lost.title.textContent === 'Overview', 'the page to close');
		assert.equal(lost.content.hidden, true);
		assert.equal(lost.content.children.length, 0);
		assert.equal(lost.toastText.textContent, refusal.message);
		assert.equal(lost.moreRow(), undefined, 'its row goes from More');
	} finally {
		await lost.close();
	}
});

test('a booking answered after the page was left, and one made while a refresh was on its way, stay', async () => {
	const freeShift = witnessingFixture.list.shifts.find((shift) => shift.canBook && !shift.away);
	const [own] = witnessingFixture.witnessingShifts;
	let release = () => {};
	let held = '';
	let booked = false;
	const harness = await openWitnessingHarness({
		temporaryPrefix: 'clm-participant-witnessing-late-',
		answer: async (route) => {
			const answer = () => {
				if (route === 'assignments') return jsonResponse({ ...overviewResponse([]), witnessingShifts: booked ? [own] : [] });
				if (route === 'public-witnessing') {
					const shifts = witnessingFixture.list.shifts.map((shift) => ({ ...shift, booked: booked && shift.shiftId === own.shiftId && shift.date === own.date }));
					return jsonResponse({ ...witnessingFixture.list, shifts });
				}
				if (route.endsWith('/book')) booked = true;
				return undefined;
			};
			// What WordPress answers is settled when it is asked, however late it comes.
			const now = answer();
			if (route === held) await new Promise((resolve) => { release = resolve; });
			return now;
		}
	});
	const status = () => harness.moreRow().getAttribute('aria-label');
	const bookOne = async () => {
		await waitFor(() => harness.buttons().length > 0, 'the shifts');
		harness.press(harness.buttons().find((button) => button.dataset.clmPwShift === `${freeShift.shiftId}|${freeShift.date}`));
	};
	const rows = () => overviewRows(harness.overviewContent).map(([title]) => title);
	try {
		held = `public-witnessing/shifts/${encodeURIComponent(freeShift.shiftId)}/book`;
		harness.open();
		await bookOne();
		assert.equal(status(), null);
		release();
		held = '';
		// More is open and stays open: its row says so by itself.
		const shown = () => descendants(harness.moreContent).find((node) => node.dataset?.clmMoreTarget === 'public-witnessing').getAttribute('aria-label');
		await waitFor(() => shown() === 'Public witnessing, 1 shift booked', 'the count on More');
		await settle();

		// The refresh asks for everything before the booking, and its last answer comes after it.
		booked = false;
		harness.press(harness.refreshButton);
		await waitFor(() => shown() === null, 'a refresh without the shift');
		await settle();
		held = 'hall-duties';
		harness.press(harness.refreshButton);
		await settle();
		const finishRefresh = release;
		held = '';
		harness.open();
		await waitFor(() => harness.buttons().length > 0, 'the shifts');
		await settle();
		await bookOne();
		await waitFor(() => rows().includes('Public witnessing'), 'the shift on the Overview');
		await settle();
		finishRefresh();
		await settle();
		assert.deepEqual(rows(), ['Public witnessing'], 'the older answer does not take it away');
		assert.equal(status(), 'Public witnessing, 1 shift booked');
		await settle();
	} finally {
		await harness.close();
	}
});

test('an Inbox item about the person\'s own shift opens Public witnessing, one for the overseers does not', async () => {
	const item = (id, kind) => ({
		...inboxFixture.items[0], id, kind, category: 'public_witnessing', targetTab: 'field_service',
		title: 'Public witnessing', body: 'A shift changed.', readAt: null
	});
	const harness = await openWitnessingHarness({
		temporaryPrefix: 'clm-participant-witnessing-inbox-',
		answer: (route) => (route === 'inbox'
			? jsonResponse({ ...inboxFixture, items: [item('w-1', 'public_witnessing_changed'), item('w-2', 'public_witnessing_late_cancel')], unreadCount: 2 })
			: undefined)
	});
	try {
		harness.press(harness.inboxNav);
		await waitFor(() => harness.rows().length === 2, 'the Inbox');
		assert.ok(descendants(harness.inboxContent).some((node) => node.textContent === 'Public witnessing' && node.className === 'clm-inbox-category'));
		harness.press(harness.rows()[1]);
		assert.equal(harness.title.textContent, 'Overview');
		harness.press(harness.inboxNav);
		await waitFor(() => harness.rows().length === 2, 'the Inbox again');
		harness.press(harness.rows()[0]);
		assert.equal(harness.title.textContent, 'Public witnessing');
		await harness.allSent(['inbox/w-2/read', 'inbox/w-1/read', 'public-witnessing', 'assignments']);
	} finally {
		await harness.close();
	}
});

test('a refresh sends its four core reads together and reads territories and inbox only once they have all answered', async () => {
	const held = [];
	let inFlight = 0;
	const inFlightAtSecondary = [];
	const harness = await openInboxHarness({
		temporaryPrefix: 'clm-participant-inbox-after-burst-',
		answer: async (route) => {
			if (route === 'inbox' || route === 'territory-servant') {
				inFlightAtSecondary.push({ route, inFlight });
				return undefined;
			}
			if (!OVERVIEW_BURST.includes(route)) return undefined;
			// Each core read is held until all four are out, so they are seen in flight together.
			inFlight += 1;
			await new Promise((resolve) => {
				held.push(resolve);
				if (held.length === OVERVIEW_BURST.length) for (const release of held) release();
			});
			inFlight -= 1;
			return undefined;
		}
	});
	try {
		await waitFor(() => harness.inboxBadge.textContent === '3', 'the inbox badge');
		for (const route of ['territory-servant', 'reports']) {
			await waitFor(() => harness.requests.some((request) => request.route === route), `the ${route} read`);
		}
		const routes = harness.requests.map((request) => request.route);
		assert.deepEqual(routes.slice(0, 4).sort(), OVERVIEW_BURST);
		// The reports wait for the Inbox only, so they may go before a territory read that is signed late.
		assert.ok(routes.indexOf('reports') > routes.indexOf('inbox'), 'the reports are read after the Inbox');
		const secondary = routes.slice(4).filter((route) => route !== 'reports').slice(0, 2);
		assert.deepEqual(secondary.sort(), ['inbox', 'territory-servant'], 'secondary reads come after the four core reads');
		assert.deepEqual(inFlightAtSecondary.map((entry) => entry.inFlight), [0, 0], 'none of the four core reads is still in flight');
		assert.equal(harness.inboxReads()[0].canBeCutShort, true, 'the inbox read gives up on a silent network');
		await settle();
		assert.equal(harness.inboxReads().length, 1);
	} finally {
		await harness.close();
	}
});

test('opened from an inbox alert, the app reads the inbox once, and opening the tab again soon reads nothing', async () => {
	const harness = await openInboxHarness({
		temporaryPrefix: 'clm-participant-inbox-hash-',
		hash: '#inbox',
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load'
	});
	try {
		await waitFor(() => harness.inboxContent.hidden === false && harness.rows().length === 4, 'the inbox shown');
		await settle();
		assert.equal(harness.inboxReads().length, 1, 'the start-up read is the only one');

		click(harness.overviewNav, 'Overview');
		click(harness.inboxNav, 'Inbox');
		await settle();
		assert.equal(harness.inboxContent.hidden, false);
		assert.equal(harness.rows().length, 4);
		assert.equal(harness.inboxReads().length, 1, 'a copy that has just arrived is shown as it is');

		// Refresh on the Inbox always asks again.
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.toastText.textContent === 'Inbox updated.', 'the inbox refresh');
		assert.equal(harness.inboxReads().length, 2);
	} finally {
		await harness.close();
	}
});

test('opened from an inbox alert when the refresh fails, the app does not read the inbox', async () => {
	const harness = await openInboxHarness({
		temporaryPrefix: 'clm-participant-inbox-hash-failed-',
		hash: '#inbox',
		answer: (route) => (route === 'assignments'
			? jsonResponse({ code: 'clm_bad_request', message: 'WordPress could not answer that.' }, 400)
			: undefined),
		ready: ({ toast }) => toast.getAttribute('role') === 'alert',
		readyDescription: 'the refresh to fail'
	});
	try {
		await settle();
		assert.deepEqual(harness.inboxReads(), []);
		assert.equal(harness.inboxContent.hidden, true);
	} finally {
		await harness.close();
	}
});

test('the Inbox keeps the focus where it was when it is drawn again, marked read, or a row is opened', async () => {
	const harness = await openInboxHarness({ temporaryPrefix: 'clm-participant-inbox-focus-' });
	try {
		await waitFor(() => harness.inboxBadge.textContent === '3', 'the inbox badge');
		click(harness.inboxNav, 'Inbox');
		await waitFor(() => harness.rows().length === 4, 'the inbox rows');

		// A VoiceOver user on the third row while a newer copy arrives.
		const third = harness.rows()[2];
		globalThis.document.activeElement = third;
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.inboxReads().length === 2 && harness.rows()[2] !== third, 'the inbox drawn again');
		const redrawn = harness.rows()[2];
		assert.equal(redrawn.dataset.clmInboxId, third.dataset.clmInboxId);
		assert.equal(redrawn.focused, true, 'the same row has the focus again');

		// Mark all read takes its own button away: the summary line takes the focus.
		const markAll = harness.markAll();
		globalThis.document.activeElement = markAll;
		click(markAll, 'Mark all read');
		await waitFor(() => harness.markAll() === undefined, 'all marked read');
		assert.equal(harness.summary().textContent, 'All caught up');
		assert.equal(harness.summary().focused, true);
		assert.equal(harness.summary().getAttribute('tabindex'), '-1');

		// Opening a row hides the Inbox: the title of the section it opens takes the focus.
		const row = harness.rows()[1];
		globalThis.document.activeElement = row;
		click(row, 'an inbox row');
		assert.equal(harness.inboxContent.hidden, true);
		assert.equal(harness.title.textContent, 'Overview');
		assert.equal(harness.title.focused, true);
		assert.equal(harness.title.getAttribute('tabindex'), '-1');
	} finally {
		delete globalThis.document?.activeElement;
		await harness.close();
	}
});

const ENDED_PREFIX = 'WordPress no longer accepts this device: it was probably disconnected in WordPress, or your access changed.';

/** What a connection that ended leaves: the warning with Reset, and nothing private on screen. */
function assertInboxConnectionEnded(harness) {
	assert.ok(harness.message.textContent.startsWith(ENDED_PREFIX), harness.message.textContent);
	assert.equal(harness.recoveryPanel.hidden, false, 'Reset is shown');
	assert.equal(harness.connectedPanel.hidden, true);
	assert.deepEqual(harness.overviewContent.children, []);
	assert.deepEqual(harness.inboxContent.children, []);
	assert.equal(harness.inboxContent.hidden, true);
	assert.equal(harness.inboxBadge.hidden, true);
	assert.equal(harness.inboxNav.getAttribute('aria-label'), 'Inbox');
}

test('Refresh on the Inbox after another tab ended the connection shows Reset and removes every view', async () => {
	const harness = await openInboxHarness({ temporaryPrefix: 'clm-participant-inbox-ended-refresh-' });
	try {
		await waitFor(() => harness.inboxBadge.textContent === '3', 'the inbox badge');
		click(harness.inboxNav, 'Inbox');
		await waitFor(() => harness.rows().length === 4, 'the inbox rows');
		harness.indexedDb.setStoredValue(recoveryTombstone('ended'));
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.recoveryPanel.hidden === false, 'the Reset panel');
		await settle();
		assertInboxConnectionEnded(harness);
		assert.notEqual(harness.toastText.textContent, 'Inbox updated.');
	} finally {
		await harness.close();
	}
});

test('opening the Inbox when WordPress refuses the connection shows Reset and removes every view', async () => {
	let refused = false;
	const harness = await openInboxHarness({
		temporaryPrefix: 'clm-participant-inbox-ended-open-',
		answer: (route) => {
			// Until then an older server: the start-up read leaves no copy to show.
			if (route === 'inbox') return refused ? authFailedResponse() : jsonResponse({}, 404);
			if (route === 'token/refresh') return authFailedResponse();
			return undefined;
		}
	});
	try {
		await waitFor(() => harness.inboxReads().length === 1, 'the start-up inbox read');
		await settle();
		refused = true;
		// As an inbox alert opens it.
		click(harness.inboxNav, 'Inbox');
		await waitFor(() => harness.recoveryPanel.hidden === false, 'the Reset panel');
		await settle();
		assertInboxConnectionEnded(harness);
		assertRecoveryTombstone(harness.indexedDb.storedValue(), 'ended');
	} finally {
		await harness.close();
	}
});

for (const how of ['a row', 'Mark all read']) {
	test(`marking read (${how}) after the connection ended shows Reset and removes every view`, async () => {
		const harness = await openInboxHarness({ temporaryPrefix: 'clm-participant-inbox-ended-read-' });
		try {
			await waitFor(() => harness.inboxBadge.textContent === '3', 'the inbox badge');
			click(harness.inboxNav, 'Inbox');
			await waitFor(() => harness.rows().length === 4, 'the inbox rows');
			harness.indexedDb.setStoredValue(recoveryTombstone('ended'));
			if (how === 'a row') {
				const unread = harness.rows().find((row) => row.className.includes('clm-inbox-item--unread'));
				click(unread, 'an unread row');
			} else {
				click(harness.markAll(), 'Mark all read');
			}
			await waitFor(() => harness.recoveryPanel.hidden === false, 'the Reset panel');
			await settle();
			assertInboxConnectionEnded(harness);
			assert.notEqual(harness.message.textContent, 'All inbox updates marked as read.');
		} finally {
			await harness.close();
		}
	});
}

test('the Inbox button\'s name says how many updates are unread; the badge is not read out', async () => {
	const harness = await openInboxHarness({ temporaryPrefix: 'clm-participant-inbox-label-' });
	try {
		await waitFor(() => harness.inboxBadge.textContent === '3', 'the inbox badge');
		assert.equal(harness.inboxNav.getAttribute('aria-label'), 'Inbox, 3 unread updates');
		click(harness.inboxNav, 'Inbox');
		await waitFor(() => harness.markAll() !== undefined, 'the inbox');
		click(harness.markAll(), 'Mark all read');
		await waitFor(() => harness.inboxBadge.hidden === true, 'all marked read');
		assert.equal(harness.inboxNav.getAttribute('aria-label'), 'Inbox');
	} finally {
		await harness.close();
	}
	const template = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
	assert.match(template, /<span id="clm-inbox-badge" class="clm-topbar-badge" aria-hidden="true" hidden><\/span>/);
});

/*
 * The administrator shell's Disconnect returns this page to pairing without a
 * reload. A participant connected afterwards in the same page still opens the
 * Inbox from an alert.
 */
const SHELL_KEEPING_DISCONNECT_FOR_INBOX = 'export async function mountAdminShell(options) {\n'
	+ '\tglobalThis.clmTestAdminDisconnectForInbox = options.disconnect;\n'
	+ '\toptions.helpers.showMessage("Administrator shell ready.");\n}\n';

test('after the administrator sections disconnect, a participant connection in the same page opens the Inbox from an alert', async (t) => {
	t.after(() => {
		delete globalThis.clmTestAdminDisconnectForInbox;
	});
	const swListeners = new Map();
	const serviceWorker = {
		ready: Promise.resolve({ pushManager: { getSubscription: async () => null } }),
		register: async () => ({}),
		addEventListener(type, listener) {
			swListeners.set(type, listener);
		}
	};
	const inboxContent = new TestElement();
	inboxContent.hidden = true;
	const refreshButton = new TestButtonElement();
	let mode = 'admin';
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord({ mode: 'admin', scopes: ['session:self', 'schedule:read', 'assignments:self'] }),
		extraElements: [
			['#clm-inbox-content', inboxContent],
			['#clm-refresh', refreshButton]
		],
		viewButtons: [inboxViewButton('overview'), inboxViewButton('inbox')],
		navigatorExtras: { serviceWorker },
		extraFiles: { admin: SHELL_KEEPING_DISCONNECT_FOR_INBOX },
		windowExtras: {
			location: Object.assign(new URL(`${origin}/clm/app/`), { reload() {} }),
			sessionStorage: memorySessionStorage()
		},
		fetchImpl: async (url, options) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (mode === 'admin') throw new Error('WordPress cannot be reached.');
			if (route === 'me') return jsonResponse(participantProfile());
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'assignments') return jsonResponse(overviewResponse([]));
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'territory-servant') return jsonResponse(territoryFixture.notServant);
			if (route === 'inbox') return jsonResponse(inboxFixture);
			throw new Error(`Unexpected participant web request: ${options.method} ${route}`);
		},
		ready: ({ message }) => message.textContent === 'Administrator shell ready.',
		readyDescription: 'the administrator shell',
		temporaryPrefix: 'clm-participant-inbox-after-admin-'
	});
	try {
		const disconnected = globalThis.clmTestAdminDisconnectForInbox();
		harness.confirmDialog('Disconnect');
		assert.equal(await disconnected, true);
		// A publisher's connection made in the same open page.
		mode = 'participant';
		harness.indexedDb.setStoredValue(await validConnectedRecord());
		click(refreshButton, 'Refresh');
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the participant overview');

		swListeners.get('message')?.({ data: { type: 'clm-open-inbox' } });
		assert.equal(inboxContent.hidden, false, 'the alert opens the Inbox');
	} finally {
		await harness.close();
	}
});

/* Coming up: its first rows, and all of them once See all is tapped, which the device remembers. */

const SEE_ALL_KEY = 'clm-app-overview-later-open';

/** The button beside Coming up, by its control name, and the titles of the rows shown. */
function comingUp(overviewContent) {
	return {
		toggle: descendants(overviewContent).find((node) => node.dataset?.clmOverviewControl === 'coming-up-all'),
		titles: overviewRows(overviewContent).map(([title]) => title)
	};
}

// The next part is in the header, so six are left for the list. The last was called off and stays in it.
const manyParts = (day = (days) => `2030-01-${17 + days}`) => [2, 3, 4, 5, 6, 7, 8].map((days) => overviewItem({
	id: `meeting:part-${days}`,
	occurrenceDate: day(days),
	bucket: 'upcoming',
	status: days === 8 ? 'cancelled' : 'active',
	title: `Part ${days}`
}));

async function openSeeAllHarness(localStorage, temporaryPrefix) {
	const refreshButton = new TestButtonElement();
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['#clm-refresh', refreshButton]],
		windowExtras: localStorage === undefined ? {} : { localStorage },
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse(manyParts()));
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix
	});
	return {
		...harness,
		async redraw() {
			const { toggle } = comingUp(harness.overviewContent);
			refreshButton.dispatchEvent({ type: 'click' });
			await waitFor(() => comingUp(harness.overviewContent).toggle !== toggle, 'the Overview drawn again');
		}
	};
}

const FIRST_ROWS = ['Part 3', 'Part 4', 'Part 5', 'Part 6', 'Part 7'];
const ALL_ROWS = [...FIRST_ROWS, 'Part 8'];

test('Coming up starts with five rows; See all shows the rest and is remembered', async () => {
	const localStorage = offlineMemoryStorage();
	const harness = await openSeeAllHarness(localStorage, 'clm-participant-web-see-all-');
	try {
		assert.equal(heroTexts(harness.overviewContent)[1], 'Part 2');
		const { toggle, titles } = comingUp(harness.overviewContent);
		assert.deepEqual(titles, FIRST_ROWS);
		assert.equal(toggle.type, 'button');
		assert.equal(toggle.textContent, 'See all');
		assert.equal(toggle.getAttribute('aria-label'), 'See all: coming up');
		assert.equal(overviewControl(harness.overviewContent, 'See the full schedule'), undefined, 'not while rows are left out');
		assert.equal(localStorage.getItem(SEE_ALL_KEY), null, 'nothing is stored until it is tapped');

		globalThis.document.activeElement = toggle;
		toggle.dispatchEvent({ type: 'click' });
		const opened = comingUp(harness.overviewContent);
		assert.deepEqual(opened.titles, ALL_ROWS);
		assert.equal(opened.toggle.textContent, 'Show less');
		assert.equal(opened.toggle.focused, true, 'the focus stays on it');
		assert.ok(overviewControl(harness.overviewContent, 'See the full schedule'));
		assert.equal(localStorage.getItem(SEE_ALL_KEY), '1');

		// Drawn again after a refresh, it stays open.
		await harness.redraw();
		assert.deepEqual(comingUp(harness.overviewContent).titles, ALL_ROWS);

		comingUp(harness.overviewContent).toggle.dispatchEvent({ type: 'click' });
		assert.deepEqual(comingUp(harness.overviewContent).titles, FIRST_ROWS);
		assert.equal(localStorage.getItem(SEE_ALL_KEY), '0');
	} finally {
		delete globalThis.document?.activeElement;
		await harness.close();
	}
});

test('after a reload Coming up is as the device left it; anything but "1" is the first rows', async (t) => {
	for (const [stored, rows] of [['1', ALL_ROWS], ['0', FIRST_ROWS], ['true', FIRST_ROWS]]) {
		await t.test(`stored ${stored}`, async () => {
			const harness = await openSeeAllHarness(offlineMemoryStorage({ [SEE_ALL_KEY]: stored }), 'clm-participant-web-see-all-reload-');
			try {
				assert.deepEqual(comingUp(harness.overviewContent).titles, rows);
			} finally {
				await harness.close();
			}
		});
	}
});

test('storage that throws, or none at all, means the first rows, and See all still works for the session', async (t) => {
	const throwing = {
		getItem() {
			throw new Error('SecurityError');
		},
		setItem() {
			throw new Error('QuotaExceededError');
		}
	};
	for (const [name, storage] of [['throws', throwing], ['missing', undefined]]) {
		await t.test(name, async () => {
			const harness = await openSeeAllHarness(storage, 'clm-participant-web-see-all-storage-');
			try {
				const { toggle, titles } = comingUp(harness.overviewContent);
				assert.deepEqual(titles, FIRST_ROWS);
				toggle.dispatchEvent({ type: 'click' });
				assert.deepEqual(comingUp(harness.overviewContent).titles, ALL_ROWS);
				await harness.redraw();
				assert.deepEqual(comingUp(harness.overviewContent).titles, ALL_ROWS);
			} finally {
				await harness.close();
			}
		});
	}
});

test('the saved copy has the same Coming up offline, and nothing on it that needs WordPress', async () => {
	// Dates around the device's real day, so the saved copy sorts them the same way offline.
	const iso = (date) => date.toISOString().slice(0, 10);
	const shift = (day, days) => iso(new Date(Date.parse(`${day}T00:00:00Z`) + days * 86_400_000));
	const today = iso(new Date());
	const weekStart = shift(today, -((new Date(`${today}T00:00:00Z`).getUTCDay() + 6) % 7));
	const items = manyParts((days) => shift(today, 7 + days));
	const harness = await openOfflineStoreHarness({
		assignments: () => ({
			from: shift(today, -2),
			to: shift(today, 100),
			overview: {
				contractVersion: 1,
				generatedAt: `${today}T08:30:00Z`,
				timezone: 'UTC',
				from: shift(today, -2),
				to: shift(today, 100),
				today,
				weekStart,
				weekEnd: shift(weekStart, 6),
				revision: 'a'.repeat(64),
				items
			},
			selfService: {
				today, awayDates: true, noticeMinDays: 0, reasonMaxLength: 200, notices: [],
				noticeTargets: Object.fromEntries(items.slice(0, 2).map((item) => [item.id, { until: item.occurrenceDate }]))
			},
			nextPublicTalk: { ...visitingTalk({ canOffer: true, arranged: false, mine: false }), date: shift(today, 10) }
		}),
		temporaryPrefix: 'clm-participant-offline-see-all-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments'), 'the saved copy');
		const online = comingUp(harness.overviewContent);
		assert.deepEqual(online.titles, ['Part 3', TALK_ROW, 'Part 4', 'Part 5', 'Part 6']);
		assert.ok(heroTexts(harness.overviewContent).includes('Can’t do this part?'));
		assert.ok(overviewRows(harness.overviewContent)[1][1].startsWith('Offer hospitality'));

		await harness.goOffline();
		assert.ok(harness.overviewContent.children[0].children[0].className.includes('clm-offline-banner--hero'), 'said in the header');
		const offline = comingUp(harness.overviewContent);
		assert.notEqual(offline.toggle, online.toggle, 'drawn from the saved copy');
		assert.deepEqual(offline.titles, online.titles);
		assert.equal(heroTexts(harness.overviewContent).includes('Can’t do this part?'), false);
		assert.ok(overviewRows(harness.overviewContent)[1][1].startsWith('Title to be announced'), 'it does not ask for hospitality');
		assert.equal(nodeWithText(openRow(harness, 'Part 3'), 'Can’t do this part?'), undefined);
		assert.equal(nodeWithText(openRow(harness, TALK_ROW), 'Provide hospitality'), undefined);
		// More has only what works without WordPress.
		harness.show('more');
		assert.deepEqual(
			descendants(harness.moreContent).map((node) => node.dataset?.clmMoreTarget).filter(Boolean),
			['notices', 'reminders', 'text-size', 'settings']
		);

		offline.toggle.dispatchEvent({ type: 'click' });
		assert.equal(comingUp(harness.overviewContent).titles.length, 7);
		assert.equal(harness.localStorage.getItem(SEE_ALL_KEY), '1');
		// Drawn from the saved copy again, it stays open.
		const { toggle } = comingUp(harness.overviewContent);
		harness.refresh();
		await waitFor(() => comingUp(harness.overviewContent).toggle !== toggle, 'the saved copy drawn again');
		assert.equal(comingUp(harness.overviewContent).titles.length, 7);
	} finally {
		await harness.close();
	}
});

/* Short one-time codes (since plugin 0.1.221) and pasting them. */

async function openPairingHarness({ clipboard = undefined, extraElements = [], temporaryPrefix }) {
	const pairBodies = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: undefined,
		extraElements,
		navigatorExtras: clipboard === undefined ? {} : { clipboard },
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (!pathname.endsWith('/pair')) throw new Error(`Unexpected participant web request: ${pathname}`);
			pairBodies.push(JSON.parse(options.body));
			return jsonResponse({ code: 'clm_mobile_client_update_required', message: 'Update the app.' }, 426);
		},
		ready: ({ message }) => message.textContent.includes('connection code from your administrator'),
		readyDescription: 'the pairing form',
		temporaryPrefix
	});
	return {
		...harness,
		pairBodies,
		// As iOS pastes (press and hold, then Paste): the box is told first, and what
		// it leaves to the browser arrives as a one-line box takes it.
		paste(text) {
			let prevented = false;
			harness.input.dispatchEvent({
				clipboardData: { getData: (type) => type === 'text/plain' ? text : '' },
				preventDefault() { prevented = true; },
				type: 'paste'
			});
			if (!prevented) harness.input.value = pastedIntoCodeBox(harness.input.value + text);
			return prevented;
		},
		submit() {
			harness.form.dispatchEvent({ preventDefault() {}, type: 'submit' });
		}
	};
}

test('a short code is sent in its canonical form however it was typed', async (t) => {
	for (const typed of ['h0k1-m2p3-q4r5', ' H0KI M2P3 Q4R5 ', 'hok1‑m2p3‑q4r5']) {
		await t.test(JSON.stringify(typed), async () => {
			const harness = await openPairingHarness({ temporaryPrefix: 'clm-participant-web-short-code-' });
			try {
				harness.input.value = typed;
				harness.submit();
				await waitFor(() => harness.pairBodies.length > 0, 'the pairing request');
				assert.equal(harness.pairBodies[0].pairingCode, 'H0K1M2P3Q4R5');
				assert.equal(harness.pairBodies[0].platform, 'web');
			} finally {
				await harness.close();
			}
		});
	}
});

test('something that cannot be a code is refused on the device, before any request', async () => {
	const harness = await openPairingHarness({ temporaryPrefix: 'clm-participant-web-bad-code-' });
	try {
		harness.input.value = 'H0K1-M2P3-Q4RU';
		harness.submit();
		await waitFor(() => harness.message.textContent === 'Enter the 12-character code from your administrator.', 'the refusal');
		assert.equal(harness.message.getAttribute('role'), 'alert');
		assert.equal(harness.pairBodies.length, 0);
	} finally {
		await harness.close();
	}
});

// What iOS puts in the code box when a whole message is pasted into it (press
// and hold, then Paste): a one-line box drops the line breaks, and keeps at
// most its maxlength characters (participant-web-app.php).
function pastedIntoCodeBox(text) {
	const template = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
	const maxLength = Number(/id="clm-pairing-code"[\s\S]*?maxlength="(\d+)"/.exec(template)[1]);
	return text.replace(/[\r\n]/g, '').slice(0, maxLength);
}

test('a whole message left in the box is read when connecting (plugin 0.1.231)', async (t) => {
	const connectFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url), 'utf8'));
	const cases = [
		// The message the Coordinator's or Secretary's phone shares, pasted whole: the Android app's, then the administrator web app's.
		['the Android phone\'s whole message', pastedIntoCodeBox(connectFixture.iphoneShareTextFromAndroid), connectFixture.createdWeb.code],
		['the administrator web app\'s whole message', pastedIntoCodeBox(connectFixture.iphoneShareText), connectFixture.createdWeb.code],
		// WordPress's "Copy address and code", pasted whole.
		['WordPress\'s whole message', pastedIntoCodeBox('Web app address: https://example.test/clm/app/\nOne-time code: H0K1-M2P3-Q4R5\n\nIt works once and expires in 24 hours.'), 'H0K1M2P3Q4R5'],
		['only the code line', 'One-time code: h0k1-m2p3-q4r5', 'H0K1M2P3Q4R5'],
		['canonical Connection code line', 'Connection code: h0k1-m2p3-q4r5', 'H0K1M2P3Q4R5'],
		// Direction marks a messaging app may add around copied text.
		['left-to-right marks', '\u200eH0K1-M2P3-Q4R5\u200e', 'H0K1M2P3Q4R5'],
		['direction isolates in the message', pastedIntoCodeBox(connectFixture.iphoneShareText.replace('7KQ4-M9X2-B6TD', '\u20687KQ4-M9X2-B6TD\u2069')), connectFixture.createdWeb.code],
		// Wording added above the message that also says "one-time code:" is passed over.
		['wording added above the message', pastedIntoCodeBox(`Your one-time code: copy this message and tap Paste\n${connectFixture.iphoneShareText}`), connectFixture.createdWeb.code],
		// A code joined straight to a long token is not read as an older 43-character code.
		['a code joined to a long token', 'One-time code: 7KQ4-M9X2-B6TD0f7c1b2a-5d4e-4c3b-9a8f-7e6d5c4b3a21', connectFixture.createdWeb.code],
		// A code typed without dashes after the label, then a space.
		['a code without dashes after the label', 'One-time code: 7kq4m9x2b6td please', connectFixture.createdWeb.code]
	];
	for (const [name, boxValue, sent] of cases) {
		await t.test(name, async () => {
			const harness = await openPairingHarness({ temporaryPrefix: 'clm-participant-web-box-paste-' });
			try {
				harness.input.value = boxValue;
				harness.submit();
				await waitFor(() => harness.pairBodies.length > 0, 'the pairing request');
				assert.equal(harness.pairBodies[0].pairingCode, sent);
			} finally {
				await harness.close();
			}
		});
	}
});

test('a pasted message with no code in it says so, before any request (plugin 0.1.231)', async () => {
	const harness = await openPairingHarness({ temporaryPrefix: 'clm-participant-web-box-no-code-' });
	try {
		harness.input.value = 'Web app address: https://example.test/clm/app/';
		harness.submit();
		await waitFor(() => harness.message.textContent === 'No one-time code was found in what was pasted. Copy the whole message and paste it again, or type the 12 characters.', 'the refusal');
		assert.equal(harness.message.getAttribute('role'), 'alert');
		assert.equal(harness.pairBodies.length, 0);
	} finally {
		await harness.close();
	}
});

test('pasting fills in the code alone, also from a whole message (plugin 0.1.327)', async (t) => {
	const connectFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url), 'utf8'));
	const cases = [
		['the code alone', ' h0k1m2p3q4r5\n', 'H0K1-M2P3-Q4R5'],
		['the message WordPress and the administrator web app make', connectFixture.iphoneShareText, '7KQ4-M9X2-B6TD'],
		['the message the Android app makes', connectFixture.iphoneShareTextFromAndroid, '7KQ4-M9X2-B6TD'],
		['invisible direction marks around the code', 'Web app address: https://example.test/clm/app/\nOne-time code: \u2068H0K1-M2P3-Q4R5\u2069\n', 'H0K1-M2P3-Q4R5'],
		['an older 43-character code, left as it is', pairingCode, pairingCode]
	];
	for (const [name, text, expected] of cases) {
		await t.test(name, async () => {
			const harness = await openPairingHarness({ temporaryPrefix: 'clm-participant-web-paste-' });
			try {
				// What was typed before is replaced, not added to.
				harness.input.value = 'H0K1';
				assert.equal(harness.paste(text), true);
				assert.equal(harness.input.value, expected);
				assert.equal(harness.message.textContent, 'Code pasted.');
				assert.equal(harness.message.getAttribute('role'), 'status');
				assert.equal(harness.message.hidden, false);
				assert.equal(harness.message.focused, false, 'focus stays in the box');
				assert.equal(harness.pairBodies.length, 0, 'pasting does not connect by itself');
				harness.submit();
				await waitFor(() => harness.pairBodies.length > 0, 'the pairing request');
				assert.equal(harness.pairBodies[0].pairingCode, expected.length === 14 ? expected.replaceAll('-', '') : expected);
			} finally {
				await harness.close();
			}
		});
	}
});

test('pasted text without a code is left to the browser, and Connect says what is wrong', async (t) => {
	const cases = [
		// The app address, still on the clipboard from opening it in Safari.
		['https://example.test/clm/app/', 'No one-time code was found in what was pasted. Copy the whole message and paste it again, or type the 12 characters.'],
		['not a code', 'Enter the 12-character code from your administrator.']
	];
	for (const [text, refusal] of cases) {
		await t.test(text, async () => {
			const harness = await openPairingHarness({ temporaryPrefix: 'clm-participant-web-paste-no-code-' });
			try {
				const before = harness.message.textContent;
				assert.equal(harness.paste(text), false);
				assert.equal(harness.input.value, text);
				assert.equal(harness.message.textContent, before);
				harness.submit();
				await waitFor(() => harness.message.textContent === refusal, 'the refusal');
				assert.equal(harness.pairBodies.length, 0);
			} finally {
				await harness.close();
			}
		});
	}
	await t.test('half a code goes on from what was typed', async () => {
		const harness = await openPairingHarness({ temporaryPrefix: 'clm-participant-web-paste-half-' });
		try {
			harness.input.value = 'H0K1-';
			assert.equal(harness.paste('M2P3-Q4R5'), false);
			harness.submit();
			await waitFor(() => harness.pairBodies.length > 0, 'the pairing request');
			assert.equal(harness.pairBodies[0].pairingCode, 'H0K1M2P3Q4R5');
		} finally {
			await harness.close();
		}
	});
});

// When a page reads text copied in another app, iOS first shows a Paste button of
// its own, so ours took two taps. An older saved page still has the button, hidden.
test('the page never reads the clipboard, nor shows an older page\'s Paste button (plugin 0.1.327)', async () => {
	let reads = 0;
	const pasteButton = new TestButtonElement();
	pasteButton.hidden = true;
	const harness = await openPairingHarness({
		clipboard: { readText: async () => { reads += 1; return 'H0K1-M2P3-Q4R5'; } },
		extraElements: [['#clm-pairing-paste', pasteButton]],
		temporaryPrefix: 'clm-participant-web-no-paste-button-'
	});
	try {
		assert.equal(pasteButton.hidden, true);
		assert.equal(pasteButton.listeners.size, 0);
		harness.paste('H0K1-M2P3-Q4R5');
		assert.equal(harness.input.value, 'H0K1-M2P3-Q4R5');
		assert.equal(reads, 0);
	} finally {
		await harness.close();
	}
});

/* The read-only Schedule tab (since plugin 0.1.221). */

const participantScheduleFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-schedule-participant-v1.json', import.meta.url),
	'utf8'
));

const classroomsFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-schedule-classrooms-v1.json', import.meta.url),
	'utf8'
));

function participantSchedule(edit = () => {}) {
	const schedule = JSON.parse(JSON.stringify(participantScheduleFixture));
	edit(schedule);
	return schedule;
}

/**
 * A connected publisher (linked to participant-self) with the Schedule tab.
 * `net.schedule` answers GET schedule; `net.offline` cuts the connection;
 * every request is recorded in `net.requests`.
 */
async function openScheduleHarness({
	schedule = () => jsonResponse(participantSchedule()),
	hospitalityAnswer = (body) => jsonResponse({
		hospitality: body.offer
			? { canOffer: true, arranged: true, mine: true }
			: { canOffer: true, arranged: false, mine: false }
	}),
	keepCopy = true,
	// Holds GET me back until it settles, as a slow cold start does.
	profileGate = null,
	ready = ({ subtitle }) => subtitle.textContent.includes('Updated'),
	temporaryPrefix
}) {
	const net = { offline: false, unauthorized: false, schedule, requests: [], offers: [] };
	const sharedIndexedDb = createIndexedDb(await validConnectedRecord());
	const localStorage = offlineMemoryStorage(keepCopy ? {} : { 'clm-app-keep-offline-copy': '0' });
	const viewButton = (view) => {
		const button = new TestButtonElement();
		button.dataset = { clmView: view };
		button.classList = { toggle() {} };
		return button;
	};
	const overviewNav = viewButton('overview');
	const scheduleNav = viewButton('schedule');
	const settingsNav = viewButton('settings');
	const scheduleContent = new TestElement();
	scheduleContent.hidden = true;
	const scheduleAnnouncer = new TestElement();
	const settingsContent = new TestElement();
	const refreshButton = new TestButtonElement();
	const title = new TestElement();
	const harness = await openStoredConnectionHarness({
		sharedIndexedDb,
		extraElements: [
			['#clm-refresh', refreshButton],
			['#clm-schedule-content', scheduleContent],
			['#clm-schedule-nav', scheduleNav],
			['#clm-schedule-announcer', scheduleAnnouncer],
			['#clm-settings-content', settingsContent],
			['#clm-participant-title', title]
		],
		viewButtons: [overviewNav, scheduleNav, settingsNav],
		windowExtras: { localStorage },
		fetchImpl: async (url, options) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			net.requests.push({ route, method: options.method, query: Object.fromEntries(parsed.searchParams), canBeCutShort: options.signal instanceof AbortSignal });
			if (net.offline) throw new TypeError('Failed to fetch');
			if (net.unauthorized && route !== 'me') return jsonResponse({ code: 'clm_mobile_auth_failed', message: 'Mobile authentication failed.' }, 401);
			if (route === 'me') {
				if (profileGate) await profileGate;
				return jsonResponse({ ...participantProfile(), participant: { participantId: 'participant-self', displayName: 'Thandi Test' } });
			}
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'assignments') {
				return jsonResponse(overviewResponse([
					overviewItem({ title: 'Midweek Bible Reading' }),
					...(net.offers.at(-1)?.offer ? [hostItem()] : [])
				]));
			}
			if (route === 'territory-servant') return jsonResponse(territoryFixture.notServant);
			if (route === 'schedule') return net.schedule();
			if (/^public-talks\/[^/]+\/hospitality$/.test(route) && options.method === 'POST') {
				const body = JSON.parse(options.body);
				net.offers.push(body);
				return hospitalityAnswer(body, route);
			}
			throw new Error(`Unexpected participant web request: ${route}`);
		},
		ready: (state) => ready({ ...state, net }),
		readyDescription: 'the overview to load',
		temporaryPrefix
	});
	const snapshots = () => sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots');
	return {
		...harness,
		net,
		scheduleContent,
		scheduleAnnouncer,
		scheduleNav,
		settingsContent,
		title,
		snapshots,
		refresh: () => refreshButton.dispatchEvent({ type: 'click' }),
		show: (view) => ({ overview: overviewNav, schedule: scheduleNav, settings: settingsNav })[view].dispatchEvent({ type: 'click' }),
		async openSchedule(expected = 'Schedule updated.') {
			scheduleNav.dispatchEvent({ type: 'click' });
			await waitFor(() => harness.toastText.textContent === expected, `the schedule (${expected})`);
		},
		scheduleRequests: () => net.requests.filter((request) => request.route === 'schedule')
	};
}

function scheduleSectionTitles(scheduleContent) {
	return scheduleContent.children
		.filter((node) => node.className.includes('clm-schedule-section'))
		.map((section) => section.children[0].textContent);
}

function scheduleRowFor(root, label) {
	return descendants(root).find((node) => node.className.includes('clm-schedule-row')
		&& node.children.some((child) => child.textContent === label));
}

function rowIsMine(row) {
	return row.className.includes('clm-schedule-own')
		&& row.children[0]?.className === 'clm-schedule-you-chip'
		&& descendants(row.children[0]).some((node) => node.textContent === 'Your assignment');
}

test('the Schedule tab loads once with one signed GET schedule, apart from the Overview\'s own reads', async () => {
	const harness = await openScheduleHarness({ temporaryPrefix: 'clm-participant-schedule-load-' });
	try {
		// The inbox is read on its own, just after the other five, and the reports after it.
		await waitFor(() => harness.net.requests.some((request) => request.route === 'reports'), 'the reports read');
		// The territories, signed beside the inbox, may be asked for last.
		await settle();
		const overviewReads = harness.net.requests.filter((request) => request.method === 'GET').map((request) => request.route).sort();
		assert.deepEqual(overviewReads, ['assignments', 'hall-duties', 'inbox', 'me', 'messages', 'reports', 'territory-servant'], 'the schedule waits for its tab');
		assert.equal(harness.scheduleContent.hidden, true);

		await harness.openSchedule();
		assert.equal(harness.scheduleContent.hidden, false);
		assert.equal(harness.overviewContent.hidden, true);
		assert.equal(harness.title.textContent, 'Schedule');
		assert.equal(harness.scheduleNav.getAttribute('aria-current'), 'page');
		const [request, ...others] = harness.scheduleRequests();
		assert.equal(others.length, 0);
		assert.equal(request.method, 'GET');
		assert.equal(request.canBeCutShort, true, 'the read gives up on a silent network');
		const today = new Date();
		const iso = (days) => {
			const date = new Date(today.getFullYear(), today.getMonth(), today.getDate() + days);
			return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
		};
		assert.deepEqual(request.query, { from: iso(-2), to: iso(106), classrooms: '1', meetings: '1', drafts: '1' });

		// Refresh on the Schedule tab reloads the schedule, not the Overview.
		const before = harness.net.requests.length;
		harness.refresh();
		await waitFor(() => harness.scheduleRequests().length === 2, 'the schedule reloaded');
		await waitFor(() => harness.toastText.textContent === 'Schedule updated.', 'the reload to finish');
		assert.deepEqual(harness.net.requests.slice(before).map((r) => r.route), ['schedule']);
	} finally {
		await harness.close();
	}
});

test('the Schedule tab shows the site\'s week in Android\'s order, read-only, with the person\'s own rows', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			// The server's policies never put a change button on this tab.
			for (const part of schedule.weeks[0].parts) {
				for (const slot of part.assignmentSlots) {
					slot.canChange = true;
					slot.canClear = true;
				}
			}
			Object.assign(schedule.weeks[0], { canEdit: true, canClear: true, readOnly: false });
			Object.assign(schedule.serviceAssignments[0], { canEdit: true, canClear: true });
			schedule.canManagePublicTalks = true;
			// Someone else with the person's name is not them.
			schedule.weeks[0].parts[0].assignmentSlots[0].assignment.displayName = 'Thandi Test';
		})),
		temporaryPrefix: 'clm-participant-schedule-render-'
	});
	try {
		await harness.openSchedule();
		const content = harness.scheduleContent;
		assert.ok(nodeWithText(content, '7–13 January 2030'), 'the site\'s week, from Monday');
		assert.ok(nodeWithText(content, 'This week'));
		assert.deepEqual(scheduleSectionTitles(content), [
			'Thursday meeting',
			'Support team',
			'Sunday meeting — Public talk',
			'Service schedule'
		]);
		assert.ok(nodeWithText(content, 'Bible reading: Genesis 1-2'));
		assert.ok(nodeWithText(content, 'APPLY YOURSELF TO THE FIELD MINISTRY'));
		assert.equal(nodeWithText(content, 'TREASURES FROM GOD\'S WORD') !== undefined, true, 'shown once, on the first non-opening part');
		assert.equal(descendants(content).filter((node) => node.textContent === 'TREASURES FROM GOD\'S WORD').length, 1);
		assert.equal(nodeWithText(content, 'Chairman') !== undefined, true);
		assert.equal(descendants(content).filter((node) => node.className === 'clm-assignment-title' && node.textContent === 'Chairman').length, 0, 'a title that only repeats its role is left out');
		assert.ok(nodeWithText(content, '15 min • Starts at 20:05'));
		assert.ok(nodeWithText(content, 'Not assigned'), 'the empty assistant slot');

		// "You" by linked publisher, never by name.
		assert.equal(rowIsMine(scheduleRowFor(content, 'Student')), true, 'the Bible reading is the person\'s');
		const caseyRow = descendants(content).find((node) => node.className?.includes?.('clm-schedule-row')
			&& node.children.some((child) => child.textContent === 'Casey Example'));
		assert.equal(rowIsMine(caseyRow), false);
		const ownRows = descendants(content).filter((node) => node.className?.includes?.('clm-schedule-own'));
		assert.deepEqual(ownRows.map((row) => row.children.find((child) => child.className === 'clm-schedule-name')?.textContent), [
			'Thandi Test', // Bible reading
			'Thandi Test', // Platform
			'Thandi Test', // Watchtower reader
			'Assigned to: Thandi Test'
		]);
		assert.ok(ownRows.every(rowIsMine));
		const chairmanRow = scheduleRowFor(content, 'Chairman');
		assert.equal(rowIsMine(chairmanRow), false, 'the same name on another publisher is not "You"');

		// Support: one card, a weekend-only role says so.
		assert.ok(nodeWithText(content, 'Sunday meeting only'));
		// Public talk and service cards.
		assert.ok(nodeWithText(content, 'Talk 12 — A Hope for the Future'));
		assert.ok(nodeWithText(content, 'Taylor Visitor (visiting)'));
		assert.ok(nodeWithText(content, 'Group: Group Two'));
		// Nothing to change, whatever the server said.
		const buttons = descendants(content).filter((node) => node.type === 'button').map((node) => node.textContent);
		assert.ok(buttons.includes('Show all dates'), 'the buttons on the tab are found');
		assert.deepEqual(buttons.filter((text) => /Assign|Change|Clear|Edit/.test(text)), []);
		assert.ok(buttons.includes('Provide hospitality'), 'a visiting speaker can still be offered hospitality');
	} finally {
		await harness.close();
	}
});

test('the schedule says which one meeting of a week is cancelled', async () => {
	const loads = [
		{ midweekCancelled: true, weekendCancelled: false },
		{ midweekCancelled: false, weekendCancelled: true }
	];
	for (const flags of loads) {
		const harness = await openScheduleHarness({
			schedule: () => jsonResponse(participantSchedule((schedule) => {
				Object.assign(schedule.weeks[0], { cancelled: false, rescheduled: false, circuitVisit: false, ...flags });
			})),
			temporaryPrefix: 'clm-participant-schedule-half-'
		});
		try {
			await harness.openSchedule();
			const content = harness.scheduleContent;
			const says = (text) => nodeWithText(content, text) !== undefined;
			assert.equal(says('Meetings cancelled'), false);
			const cancelled = descendants(content)
				.filter((node) => node.className?.includes?.('clm-schedule-card') && nodeWithText(node, 'Meeting cancelled') !== undefined)
				.map((card) => card.children[0].textContent);
			assert.deepEqual(cancelled, [flags.midweekCancelled ? 'Thursday meeting' : 'Sunday meeting']);
			// The talk of a cancelled weekend does not take place, whatever a saved copy still says.
			assert.equal(says('Talk 12 — A Hope for the Future'), !flags.weekendCancelled);
			// Somebody is still assigned in the programme, so it stays.
			assert.equal(says('Bible reading: Genesis 1-2'), true);
			// The support team serves at the meeting that is held.
			assert.equal(says('Midweek meeting cancelled'), flags.midweekCancelled);
			assert.equal(says('Weekend meeting cancelled'), flags.weekendCancelled);
		} finally {
			await harness.close();
		}
	}
	// "Today" on the team's card is the day of the meeting that is held: Thursday the 10th or Sunday the 13th.
	for (const [today, flags, expected] of [
		['2030-01-10', loads[0], false],
		['2030-01-13', loads[0], true],
		['2030-01-10', loads[1], true],
		['2030-01-13', loads[1], false]
	]) {
		const harness = await openScheduleHarness({
			schedule: () => jsonResponse(participantSchedule((schedule) => {
				schedule.today = today;
				Object.assign(schedule.weeks[0], { cancelled: false, rescheduled: false, circuitVisit: false, ...flags });
			})),
			temporaryPrefix: 'clm-participant-schedule-half-today-'
		});
		try {
			await harness.openSchedule();
			const team = descendants(harness.scheduleContent).find((node) => node.children[0]?.textContent === 'Support team');
			assert.ok(team);
			assert.equal(nodeWithText(team, 'Today') !== undefined, expected, `${today} ${JSON.stringify(flags)}`);
		} finally {
			await harness.close();
		}
	}
});

test('a week with both meetings cancelled says so for each, and a programme nobody is in is left out', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			const [week] = schedule.weeks;
			Object.assign(week, { cancelled: true, midweekCancelled: true, weekendCancelled: true, rescheduled: false, circuitVisit: false, supportAssignments: [] });
			for (const part of week.parts) {
				part.assignments = [];
				for (const slot of part.assignmentSlots) slot.assignment = null;
			}
			schedule.publicTalks = [];
			schedule.specialEvents = [
				{ id: 'event-convention', type: 'convention', label: 'Convention 2030', startDate: '2030-01-11', endDate: '2030-01-13', cancelsMidweek: true, cancelsWeekend: true }
			];
		})),
		temporaryPrefix: 'clm-participant-schedule-both-'
	});
	try {
		await harness.openSchedule();
		const content = harness.scheduleContent;
		assert.ok(nodeWithText(content, 'Cancels both meetings'), 'the event says it');
		assert.deepEqual(scheduleSectionTitles(content), ['Thursday meeting', 'Sunday meeting — Public talk', 'Service schedule']);
		assert.equal(descendants(content).filter((node) => node.textContent === 'Meeting cancelled').length, 2);
		assert.equal(nodeWithText(content, 'Bible reading: Genesis 1-2'), undefined);
		assert.equal(nodeWithText(content, 'Not assigned'), undefined);
	} finally {
		await harness.close();
	}
});

test('the schedule shows cancelled, moved and circuit overseer weeks, and moves between weeks', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			const week = schedule.weeks[0];
			Object.assign(week, { cancelled: false, rescheduled: true, circuitVisit: true, meetingDate: '2030-01-08' });
			week.parts.push({
				id: 'part-service-talk',
				section: 'living',
				partNumber: 9,
				title: 'Service Talk',
				duration: 30,
				partType: 'cbs',
				requiresAssistant: false,
				delegated: false,
				songNumber: null,
				startTimeOverride: null,
				circuitVisitRole: 'serviceTalk',
				externalSpeakerName: 'Morgan Example',
				assignments: [],
				assignmentSlots: []
			});
			const next = JSON.parse(JSON.stringify(week));
			Object.assign(next, { id: 'week-fixture-2', cancelled: true, rescheduled: false, circuitVisit: false, meetingDate: '2030-01-17', nominalMeetingDate: '2030-01-17', weekendDate: '2030-01-20', sundayDate: '2030-01-20' });
			schedule.weeks.push(next);
			schedule.publicTalks[0].status = 'cancelled';
		})),
		temporaryPrefix: 'clm-participant-schedule-states-'
	});
	try {
		await harness.openSchedule();
		const content = harness.scheduleContent;
		assert.ok(descendants(content).some((node) => node.textContent?.startsWith?.('Meeting moved from ')));
		assert.ok(nodeWithText(content, 'Circuit overseer visit this week.'));
		assert.ok(nodeWithText(content, 'Circuit overseer'));
		assert.ok(nodeWithText(content, 'Morgan Example'));
		assert.ok(nodeWithText(content, 'Public talk cancelled'));
		assert.equal(nodeWithText(content, 'Provide hospitality'), undefined, 'no offer for a cancelled talk');
		assert.equal(nodeWithText(content, 'Meeting cancelled'), undefined, 'next week\'s cancellation is not this week\'s');

		const next = descendants(content).find((node) => node.dataset?.clmScheduleWeek === 'next');
		assert.equal(next.getAttribute('aria-label'), 'Next week, 14–20 January 2030');
		click(next, 'Next week');
		assert.ok(nodeWithText(harness.scheduleContent, '14–20 January 2030'));
		assert.ok(nodeWithText(harness.scheduleContent, 'Not this week'));
		assert.ok(nodeWithText(harness.scheduleContent, 'Meeting cancelled'));
		assert.ok(nodeWithText(harness.scheduleContent, 'Meetings cancelled'), 'its support team too');
		const focused = descendants(harness.scheduleContent).find((node) => node.focused);
		assert.equal(focused?.dataset.clmScheduleWeek, 'next', 'the focus stays on the button just used');

		click(nodeWithText(harness.scheduleContent, 'Show all dates'), 'Show all dates');
		assert.ok(nodeWithText(harness.scheduleContent, 'All loaded dates'));
		assert.equal(descendants(harness.scheduleContent).filter((node) => node.className === 'clm-schedule-date').length >= 4, true);
		click(nodeWithText(harness.scheduleContent, 'This week'), 'This week');
		assert.ok(nodeWithText(harness.scheduleContent, '7–13 January 2030'));

		// The weeks end with what was loaded.
		for (let index = 0; index < 10; index += 1) {
			const button = descendants(harness.scheduleContent).find((node) => node.dataset?.clmScheduleWeek === 'next');
			if (button.disabled) break;
			click(button, 'Next week');
		}
		assert.equal(descendants(harness.scheduleContent).find((node) => node.dataset?.clmScheduleWeek === 'next').disabled, true);
		assert.ok(nodeWithText(harness.scheduleContent, 'No schedule items for this week.'));
		click(nodeWithText(harness.scheduleContent, 'Back to this week'), 'Back to this week');
		assert.ok(nodeWithText(harness.scheduleContent, 'This week'));
	} finally {
		await harness.close();
	}
});

test('a long special event neither stretches the weeks past the loaded dates nor hides the empty-week text', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			// Loaded 2030-01-01..2030-01-31; the campaign runs for months either side.
			schedule.specialEvents = [{ id: 'event-campaign', type: 'other', label: 'Special campaign', startDate: '2029-10-01', endDate: '2030-09-30' }];
		})),
		temporaryPrefix: 'clm-participant-schedule-special-event-'
	});
	try {
		await harness.openSchedule();
		const banner = descendants(harness.scheduleContent).find((node) => node.dataset?.clmSpecialEventId === 'event-campaign');
		assert.ok(banner, 'the event shows on this week');
		// Named by its title (the element types are checked in participant-web-core-v1.test.mjs).
		const title = descendants(banner).find((node) => node.id && node.id === banner.getAttribute('aria-labelledby'));
		assert.equal(title?.textContent, 'Special campaign');
		let steps = 0;
		for (; steps < 60; steps += 1) {
			const button = descendants(harness.scheduleContent).find((node) => node.dataset?.clmScheduleWeek === 'next');
			if (button.disabled) break;
			click(button, 'Next week');
		}
		assert.ok(steps < 6, `the weeks end with the loaded dates, not the event (${steps} steps)`);
		assert.ok(nodeWithText(harness.scheduleContent, '28 January – 3 February 2030'));
		assert.ok(descendants(harness.scheduleContent).some((node) => node.dataset?.clmSpecialEventId === 'event-campaign'));
		assert.ok(nodeWithText(harness.scheduleContent, 'No schedule items for this week.'), 'a banner does not hide the empty-week text');
	} finally {
		await harness.close();
	}
});

test('hospitality offered from the Schedule tab updates the talk there', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			schedule.today = schedule.publicTalks[0].date;
		})),
		temporaryPrefix: 'clm-participant-schedule-hospitality-'
	});
	try {
		await harness.openSchedule();
		await waitFor(() => harness.snapshots().has('assignments'), 'the saved assignments');
		const savedBefore = JSON.stringify(harness.snapshots().get('assignments'));
		assert.equal(nodeWithText(harness.scheduleContent, 'Provide hospitality').className, 'clm-button', 'the app\'s own button');
		click(nodeWithText(harness.scheduleContent, 'Provide hospitality'), 'Provide hospitality');
		harness.confirmDialog('Offer hospitality');
		await waitFor(() => harness.net.offers.length === 1, 'the offer');
		assert.deepEqual(harness.net.offers, [{ offer: true }]);
		await waitFor(
			() => nodeWithText(harness.scheduleContent, 'You are providing hospitality. Thank you!') !== undefined,
			'the schedule to show the offer'
		);
		assert.ok(nodeWithText(harness.scheduleContent, 'Withdraw hospitality'));

		// The Overview behind it, and its saved copy, get the new assignment without leaving this tab.
		await waitFor(() => overviewRows(harness.overviewContent)[0]?.join(': ') === 'Hospitality host: Your part', 'the own assignment on the Overview');
		await waitFor(() => JSON.stringify(harness.snapshots().get('assignments')) !== savedBefore, 'the saved copy');
		assert.equal(harness.scheduleContent.hidden, false);
		assert.equal(harness.overviewContent.hidden, true);
		assert.equal(harness.scheduleRequests().length, 1);
		assert.equal(harness.toastText.textContent, "Thank you. The coordinator can see that you'll provide hospitality.");
	} finally {
		await harness.close();
	}
});

test('Schedule hospitality updates keep focus on the replacement button without announcing a week change', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			schedule.today = schedule.publicTalks[0].date;
		})),
		temporaryPrefix: 'clm-participant-schedule-hospitality-focus-'
	});
	const focusedInSchedule = () => descendants(harness.scheduleContent).filter((node) => node.focused);
	Object.defineProperty(globalThis.document, 'activeElement', {
		configurable: true,
		get: () => (harness.title.focused ? harness.title : focusedInSchedule().at(-1) ?? null)
	});
	try {
		await harness.openSchedule();
		const offerButton = nodeWithText(harness.scheduleContent, 'Provide hospitality');
		assert.equal(offerButton.dataset.clmScheduleControl, 'hospitality:talk-fixture-1');
		assert.match(offerButton.getAttribute('aria-label'), /^Provide hospitality: /);
		offerButton.focus();
		click(offerButton, 'Provide hospitality');
		harness.confirmDialog('Offer hospitality');
		await waitFor(() => nodeWithText(harness.scheduleContent, 'Withdraw hospitality') !== undefined, 'the withdraw button');
		const withdrawButton = nodeWithText(harness.scheduleContent, 'Withdraw hospitality');
		assert.equal(withdrawButton.focused, true, 'focus moves to the replacement Withdraw button');
		assert.equal(withdrawButton.dataset.clmScheduleControl, 'hospitality:talk-fixture-1');
		assert.match(withdrawButton.getAttribute('aria-label'), /^Withdraw hospitality: /);
		await new Promise((resolve) => setTimeout(resolve, 75));
		assert.equal(harness.scheduleAnnouncer.textContent, '', 'hospitality redraw does not announce a week change');

		click(withdrawButton, 'Withdraw hospitality');
		harness.confirmDialog('Withdraw offer');
		await waitFor(() => nodeWithText(harness.scheduleContent, 'Provide hospitality') !== undefined, 'the offer button to return');
		const replacementOffer = nodeWithText(harness.scheduleContent, 'Provide hospitality');
		assert.equal(replacementOffer.focused, true, 'focus moves back to the replacement Provide button');
		assert.equal(replacementOffer.dataset.clmScheduleControl, 'hospitality:talk-fixture-1');
		assert.equal(harness.scheduleAnnouncer.textContent, '');
	} finally {
		await harness.close();
	}
});

test('Schedule hospitality withdrawal falls back to the view title when no replacement button renders', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			schedule.today = schedule.publicTalks[0].date;
			schedule.publicTalks[0].hospitality = {
				canOffer: false,
				arranged: true,
				mine: true,
				groups: [{ id: 2, label: 'Group 2' }]
			};
		})),
		hospitalityAnswer: () => jsonResponse({
			hospitality: {
				canOffer: false,
				arranged: false,
				mine: false,
				groups: [{ id: 2, label: 'Group 2' }]
			}
		}),
		temporaryPrefix: 'clm-participant-schedule-hospitality-fallback-'
	});
	const focusedInSchedule = () => descendants(harness.scheduleContent).filter((node) => node.focused);
	Object.defineProperty(globalThis.document, 'activeElement', {
		configurable: true,
		get: () => (harness.title.focused ? harness.title : focusedInSchedule().at(-1) ?? null)
	});
	try {
		await harness.openSchedule();
		harness.title.focused = false;
		const withdrawButton = nodeWithText(harness.scheduleContent, 'Withdraw hospitality');
		withdrawButton.focus();
		click(withdrawButton, 'Withdraw hospitality');
		harness.confirmDialog('Withdraw offer');
		await waitFor(
			() => nodeWithText(harness.scheduleContent, 'Withdraw hospitality') === undefined,
			'the withdraw button to disappear'
		);
		assert.equal(nodeWithText(harness.scheduleContent, 'Provide hospitality'), undefined);
		assert.equal(harness.title.focused, true, 'focus falls back to the view title when no button renders');
		assert.equal(harness.title.getAttribute('tabindex'), '-1');
		assert.equal(harness.scheduleAnnouncer.textContent, '');
	} finally {
		await harness.close();
	}
});

test('Schedule hospitality buttons carry distinct contextual aria-labels across visiting-speaker cards', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			const first = schedule.publicTalks[0];
			schedule.today = first.date;
			first.speakerName = 'David Example';
			const second = {
				...first,
				id: 'talk-fixture-2',
				date: '2030-01-20',
				speakerName: '',
				title: 'Second visiting talk',
				hospitality: { canOffer: true, arranged: false, mine: false, groups: [] }
			};
			schedule.publicTalks.push(second);
		})),
		temporaryPrefix: 'clm-participant-schedule-hospitality-labels-'
	});
	try {
		await harness.openSchedule();
		click(nodeWithText(harness.scheduleContent, 'Show all dates'), 'Show all dates');
		const buttons = descendants(harness.scheduleContent).filter(
			(node) => node.dataset?.clmScheduleControl?.startsWith('hospitality:')
		);
		assert.equal(buttons.length, 2);
		assert.deepEqual(buttons.map((button) => button.textContent), ['Provide hospitality', 'Provide hospitality']);
		assert.deepEqual(
			buttons.map((button) => button.dataset.clmScheduleControl),
			['hospitality:talk-fixture-1', 'hospitality:talk-fixture-2']
		);
		const [firstLabel, secondLabel] = buttons.map((button) => button.getAttribute('aria-label'));
		assert.notEqual(firstLabel, secondLabel);
		const expectedDate1 = new Intl.DateTimeFormat(undefined, {
			weekday: 'long',
			day: 'numeric',
			month: 'long',
			timeZone: 'UTC'
		}).format(new Date('2030-01-13T12:00:00Z'));
		const expectedDate2 = new Intl.DateTimeFormat(undefined, {
			weekday: 'long',
			day: 'numeric',
			month: 'long',
			timeZone: 'UTC'
		}).format(new Date('2030-01-20T12:00:00Z'));
		assert.equal(firstLabel, `Provide hospitality: David Example, ${expectedDate1}`);
		assert.equal(secondLabel, `Provide hospitality: ${expectedDate2}`);
	} finally {
		await harness.close();
	}
});

test('a site without the schedule for the web app hides the tab and keeps the Overview\'s saved copy', async (t) => {
	const refusals = [
		['an older plugin (404)', () => jsonResponse({ code: 'rest_no_route', message: 'No route was found matching the URL and request method.' }, 404)],
		['a scope refusal (403)', () => jsonResponse({ code: 'clm_mobile_scope_forbidden', message: 'This device is not allowed to perform that action.' }, 403)]
	];
	for (const [name, answer] of refusals) {
		await t.test(name, async () => {
			let refuse = false;
			const harness = await openScheduleHarness({
				schedule: () => (refuse ? answer() : jsonResponse(participantSchedule())),
				temporaryPrefix: 'clm-participant-schedule-refused-'
			});
			try {
				await harness.openSchedule();
				await waitFor(() => harness.snapshots().has('schedule'), 'a saved schedule');
				refuse = true;
				harness.refresh();
				await waitFor(() => harness.toastText.textContent === 'Schedule isn’t available on this site yet.', 'the not-available note');
				assert.equal(harness.scheduleNav.hidden, true);
				assert.equal(harness.scheduleContent.hidden, true);
				assert.equal(harness.overviewContent.hidden, false);
				assert.deepEqual(harness.scheduleContent.children, []);
				assert.equal(harness.snapshots().has('schedule'), false, 'only the schedule copy goes');
				assert.equal(harness.snapshots().has('assignments'), true, 'the Overview\'s copy stays');
				assert.ok(descendants(harness.overviewContent).some((node) => node.textContent === 'Midweek Bible Reading'));
				// The tab stays closed.
				harness.show('schedule');
				assert.equal(harness.scheduleContent.hidden, true);
				assert.equal(harness.scheduleRequests().length, 2);
			} finally {
				await harness.close();
			}
		});
	}
});

test('a 401 on the Schedule tab clears the views and everything saved', async () => {
	const harness = await openScheduleHarness({ temporaryPrefix: 'clm-participant-schedule-401-' });
	try {
		await harness.openSchedule();
		await waitFor(() => harness.snapshots().has('schedule'), 'a saved schedule');
		harness.net.unauthorized = true;
		harness.refresh();
		await waitFor(() => harness.snapshots().size === 0, 'every saved copy erased');
		await waitFor(() => harness.scheduleContent.hidden === true, 'back on the Overview');
		assert.deepEqual(harness.scheduleContent.children, []);
		assert.deepEqual(harness.overviewContent.children, []);
	} finally {
		await harness.close();
	}
});

test('offline, the Schedule tab shows the saved schedule, which keeps only the schedule itself', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			schedule.publisherNotices = [{ id: 'notice-1', text: 'Private notice' }];
			schedule.hospitalityGroupChoices = [{ id: 1, label: 'Secret group' }];
			schedule.weeks[0].supportCopy = { sections: [], message: 'Private support message', assigned: 0, total: 0, complete: true };
		})),
		temporaryPrefix: 'clm-participant-schedule-offline-'
	});
	try {
		await harness.openSchedule();
		await waitFor(() => harness.snapshots().has('schedule'), 'the saved schedule');
		const record = harness.snapshots().get('schedule');
		assert.equal(typeof record.envelope.ciphertext, 'string');
		assert.equal(JSON.stringify(record).includes('Thandi Test'), false, 'encrypted');

		harness.net.offline = true;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'Offline — showing the saved schedule.', 'the saved schedule');
		const content = harness.scheduleContent;
		assert.ok(descendants(content).some((node) => node.className === 'clm-offline-banner'));
		assert.ok(nodeWithText(content, 'Talk 12 — A Hope for the Future'));
		assert.equal(nodeWithText(content, 'Provide hospitality'), undefined, 'no offers offline');
		assert.ok(descendants(content).some((node) => node.className?.includes?.('clm-schedule-own')), 'the person\'s rows are still marked');

		// What was saved is only the schedule.
		const saved = await webcrypto.subtle.decrypt(
			{
				name: 'AES-GCM',
				iv: Buffer.from(record.envelope.iv, 'base64url'),
				additionalData: new TextEncoder().encode(`clm-participant-web-offline-snapshot-v1\u0000${origin}\u0000new-device\u0000schedule`),
				tagLength: 128
			},
			harness.indexedDb.storedValue().storageKey,
			Buffer.from(record.envelope.ciphertext, 'base64url')
		);
		const text = new TextDecoder().decode(saved);
		assert.ok(text.includes('A Hope for the Future'));
		for (const secret of ['Private notice', 'Secret group', 'Private support message', 'publisherNotices', 'hospitalityGroupChoices', 'supportCopy']) {
			assert.equal(text.includes(secret), false, `${secret} is not saved`);
		}
	} finally {
		await harness.close();
	}
});

/** Seals the saved schedule again as a page from before auxiliary classrooms left it, holding [payload]. */
async function saveScheduleAsOlderPage(harness, payload) {
	const record = harness.snapshots().get('schedule');
	const { storageKey } = harness.indexedDb.storedValue();
	const additionalData = new TextEncoder().encode(`clm-participant-web-offline-snapshot-v1\u0000${origin}\u0000new-device\u0000schedule`);
	const copy = JSON.parse(new TextDecoder().decode(await webcrypto.subtle.decrypt(
		{ name: 'AES-GCM', iv: Buffer.from(record.envelope.iv, 'base64url'), additionalData, tagLength: 128 },
		storageKey,
		Buffer.from(record.envelope.ciphertext, 'base64url')
	)));
	delete copy.classrooms;
	copy.payload = payload;
	const iv = webcrypto.getRandomValues(new Uint8Array(12));
	const sealed = await webcrypto.subtle.encrypt(
		{ name: 'AES-GCM', iv, additionalData, tagLength: 128 },
		storageKey,
		new TextEncoder().encode(JSON.stringify(copy))
	);
	record.envelope = { iv: Buffer.from(iv).toString('base64url'), ciphertext: Buffer.from(sealed).toString('base64url') };
}

test('a schedule with auxiliary classrooms names each row\'s room, online and from the saved copy', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(classroomsFixture.schedule),
		temporaryPrefix: 'clm-participant-schedule-classrooms-'
	});
	const nameIn = (label) => scheduleRowFor(harness.scheduleContent, label)?.children.find((child) => child.className === 'clm-schedule-name')?.textContent;
	const assertRooms = () => {
		assert.equal(nameIn('Counselor (Auxiliary classroom 1)'), 'Jordan Example');
		assert.equal(nameIn('Speaker (Main hall)'), 'Casey Example');
		assert.equal(nameIn('Speaker (Auxiliary classroom 1)'), 'Riley Example');
		assert.equal(nameIn('Student (Auxiliary classroom 1)'), 'Not assigned');
		assert.equal(nameIn('Student (Auxiliary classroom 2)'), 'Morgan Example');
		assert.equal(nameIn('Speaker'), 'Not assigned', 'a part only in the main hall names no room');
	};
	try {
		await harness.openSchedule();
		assertRooms();
		await waitFor(() => harness.snapshots().has('schedule'), 'the saved schedule');
		harness.net.offline = true;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'Offline — showing the saved schedule.', 'the saved schedule');
		assertRooms();
	} finally {
		await harness.close();
	}
});

test('an older page\'s saved schedule is erased only when it is not what this page asks for', async () => {
	const older = structuredClone(classroomsFixture.schedule);
	older.weeks[0].parts = classroomsFixture.olderAppParts;
	const harness = await openScheduleHarness({ temporaryPrefix: 'clm-participant-schedule-older-copy-' });
	try {
		await harness.openSchedule();
		await waitFor(() => harness.snapshots().has('schedule'), 'the saved schedule');
		harness.net.offline = true;

		// With one classroom both pages get the same answer.
		await saveScheduleAsOlderPage(harness, participantSchedule());
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'Offline — showing the saved schedule.', 'the older copy');
		assert.ok(nodeWithText(harness.scheduleContent, 'Talk 12 — A Hope for the Future'));

		await saveScheduleAsOlderPage(harness, older);
		harness.refresh();
		await waitFor(() => harness.snapshots().has('schedule') === false, 'the older copy erased');
		assert.equal(nodeWithText(harness.scheduleContent, 'Riley Example (Auxiliary classroom 1)'), undefined);
	} finally {
		await harness.close();
	}
});

/* Schedules that stay a draft until they are published (since plugin 0.1.329). */

const NOTHING_UNPUBLISHED = { midweek: [], support: [], service: [], publicTalks: [] };

/** The texts of the Schedule's lines, in order. */
function scheduleTexts(harness) {
	return descendants(harness.scheduleContent).map((node) => node.textContent).filter(Boolean);
}

test('names of a month that is not published are said once for each section, not in every row', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			schedule.unpublishedMonths = { midweek: ['2030-01'], support: ['2030-01'], service: ['2030-01'], publicTalks: ['2030-01'] };
			const [week] = schedule.weeks;
			for (const part of week.parts) {
				part.assignments = [];
				for (const slot of part.assignmentSlots ?? []) slot.assignment = null;
			}
			// What was published one by one stays: one duty of the team, and the chairman of the talk.
			week.supportAssignments = week.supportAssignments.slice(0, 1);
			schedule.serviceAssignments = [{ ...schedule.serviceAssignments[0], participantId: null, participantName: null }];
			Object.assign(schedule.publicTalks[0], {
				talkNumber: null, title: '', songNumber: null, speakerName: '', speakerParticipantId: null, watchtowerReaderName: null, watchtowerReaderParticipantId: null, draftRoles: ['speaker'],
			});
		})),
		temporaryPrefix: 'clm-participant-schedule-unpublished-'
	});
	try {
		await harness.openSchedule();
		const texts = scheduleTexts(harness);
		assert.equal(texts.filter((text) => text === 'Names not published yet').length, 1);
		assert.equal(texts.includes('Not assigned'), false);
		assert.equal(scheduleRowFor(harness.scheduleContent, 'Reader'), undefined, 'the programme stands without its empty rows');
		assert.equal(texts.filter((text) => text === 'The rest is not published yet').length, 1);
		assert.ok(texts.includes('Assigned to: Not published yet'));
		for (const role of ['Speaker', 'Watchtower reader']) {
			assert.ok(descendants(scheduleRowFor(harness.scheduleContent, role)).some((node) => node.textContent === 'Not published yet'), role);
		}
		assert.equal(descendants(scheduleRowFor(harness.scheduleContent, 'Chairman')).some((node) => node.textContent === 'Not published yet'), false);
		assert.equal(texts.some((text) => text.includes('announced')), false, 'the talk has no title yet, and that is no news');
		assert.equal(texts.some((text) => /hospitality/i.test(text)), false, 'nor is a host looked for');
	} finally {
		await harness.close();
	}
});

test('a section of which nothing is published keeps its heading with one line; elsewhere a place is not assigned', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			schedule.unpublishedMonths = { ...NOTHING_UNPUBLISHED, publicTalks: ['2030-01'], service: ['2030-02'] };
			// The talk of another week is published, so talks are used here; this week's is not sent.
			schedule.publicTalks[0].date = '2030-01-27';
			schedule.serviceAssignments[0].participantName = null;
			schedule.serviceAssignments[0].participantId = null;
		})),
		temporaryPrefix: 'clm-participant-schedule-unpublished-section-'
	});
	try {
		await harness.openSchedule();
		const section = harness.scheduleContent.children.find((node) => node.className.includes('clm-schedule-section') && node.children[0].textContent.includes('Public talk'));
		assert.ok(section, scheduleSectionTitles(harness.scheduleContent).join('|'));
		assert.equal(section.children.length, 2);
		assert.equal(section.children[1].textContent, 'Not published yet');
		assert.ok(scheduleTexts(harness).includes('Assigned to: Not assigned'), 'January\u2019s service schedule is published');
	} finally {
		await harness.close();
	}
});

const livestreamContract = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-livestream-weekend-v1.json', import.meta.url),
	'utf8'
));

/** The schedule with the contract's livestream in place of its talk, on that talk's date. */
function livestreamSchedule(changes = {}, edit = () => {}) {
	return jsonResponse(participantSchedule((schedule) => {
		const [{ date }] = schedule.publicTalks;
		schedule.publicTalks = [{ ...structuredClone(livestreamContract.publisher), date, ...changes }];
		edit(schedule);
	}));
}
// What the row says to an app that shows it as a talk.
const LIVESTREAM_AS_A_TALK = /Not needed|Special program \u00b7|Speaker|Public talk/;

test('a livestream from the branch office has its title and two prayers, and nothing of a talk', async () => {
	const { livestream } = livestreamContract.publisher;
	const harness = await openScheduleHarness({
		schedule: () => livestreamSchedule({ livestream: { ...livestream, openingPrayerParticipantId: 'participant-self', openingPrayerName: 'Thandi Test' } }),
		temporaryPrefix: 'clm-participant-schedule-livestream-'
	});
	try {
		await harness.openSchedule();
		assert.ok(scheduleSectionTitles(harness.scheduleContent).includes('Sunday meeting \u2014 Branch programme'), scheduleSectionTitles(harness.scheduleContent).join('|'));
		const section = harness.scheduleContent.children.find((node) => node.className.includes('clm-schedule-section') && node.children[0].textContent.includes('Branch programme'));
		const texts = descendants(section).map((node) => node.textContent).filter(Boolean);
		assert.ok(texts.includes('Branch programme'));
		assert.ok(texts.includes('Special program'));
		assert.equal(texts.some((text) => LIVESTREAM_AS_A_TALK.test(text) || /hospitality|Song|Watchtower|Chairman/.test(text)), false, texts.join('|'));

		const rows = descendants(section).filter((node) => node.className?.includes?.('clm-schedule-row'));
		assert.deepEqual(rows.map((row) => row.dataset.clmScheduleAnchor), livestreamContract.noticeTargets);
		const [opening, closing] = rows;
		assert.equal(rowIsMine(opening), true);
		assert.ok(nodeWithText(opening, 'Opening prayer') && nodeWithText(opening, 'Thandi Test'));
		assert.equal(rowIsMine(closing), false);
		assert.ok(nodeWithText(closing, 'Closing prayer') && nodeWithText(closing, 'Not published yet'));
	} finally {
		await harness.close();
	}
});

test('in All dates mode, each active section interleaves month-labeled unpublished notices without duplicating midweek programme cards', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			schedule.to = '2030-03-31';
			schedule.unpublishedMonths = {
				midweek: ['2030-02'],
				support: ['2030-02', '2030-03'],
				service: ['2030-02'],
				publicTalks: ['2030-02'],
			};
			const [janWeek] = schedule.weeks;
			// February midweek programme is loaded with unpublished names (no support team yet).
			const febWeek = structuredClone(janWeek);
			febWeek.id = 'week-2030-02';
			febWeek.meetingDate = '2030-02-07';
			febWeek.nominalMeetingDate = '2030-02-07';
			febWeek.weekendDate = '2030-02-10';
			febWeek.scheduleMonth = '2030-02';
			febWeek.supportAssignments = [];
			for (const part of febWeek.parts) {
				part.assignments = [];
				for (const slot of part.assignmentSlots ?? []) slot.assignment = null;
			}
			schedule.weeks = [janWeek, febWeek];
			// Service schedule is not used by this congregation: zero items across loaded dates.
			schedule.serviceAssignments = [];
		})),
		temporaryPrefix: 'clm-participant-schedule-all-dates-unpublished-'
	});
	try {
		await harness.openSchedule();
		click(nodeWithText(harness.scheduleContent, 'Show all dates'), 'Show all dates');
		const sections = harness.scheduleContent.children.filter((node) => node.className.includes('clm-schedule-section'));
		const byTitle = (needle) => sections.find((section) => section.children[0].textContent.includes(needle));
		// Midweek already renders February's meeting card with "Names not published yet": no duplicate month card.
		const midweek = byTitle('Thursday meeting');
		assert.ok(midweek);
		assert.equal(descendants(midweek).filter((node) => node.dataset?.clmNotPublished).length, 0);
		assert.equal(descendants(midweek).filter((node) => node.textContent === 'Names not published yet').length, 1);
		// Support team shows January card followed by February and March unpublished month cards.
		const support = byTitle('Support team');
		assert.ok(support);
		const supportCards = support.children.slice(1);
		assert.equal(supportCards.length, 3);
		assert.equal(supportCards[1].dataset.clmNotPublished, 'support:2030-02');
		assert.ok(descendants(supportCards[1]).some((node) => node.textContent === 'Not published yet'));
		assert.ok(descendants(supportCards[1]).some((node) => node.textContent === 'The names for February 2030 will show here once they are published.'));
		assert.equal(supportCards[2].dataset.clmNotPublished, 'support:2030-03');
		assert.ok(descendants(supportCards[2]).some((node) => node.textContent === 'The names for March 2030 will show here once they are published.'));
		// Public talks shows January talk followed by February unpublished month card.
		const talks = byTitle('Public talk');
		assert.ok(talks);
		const talkCards = talks.children.slice(1);
		assert.equal(talkCards.length, 2);
		assert.equal(talkCards[1].dataset.clmNotPublished, 'publicTalks:2030-02');
		assert.ok(descendants(talkCards[1]).some((node) => node.textContent === 'The public talks for February 2030 will show here once they are published.'));
		// Unused Service schedule is omitted.
		assert.equal(byTitle('Service schedule'), undefined);
	} finally {
		await harness.close();
	}
});

test('a prayer nobody has is not assigned, a cancelled livestream says so, and the saved copy has both', async () => {
	const { livestream } = livestreamContract.publisher;
	const harness = await openScheduleHarness({
		schedule: () => livestreamSchedule({ status: 'cancelled', draftRoles: [], livestream: { ...livestream, openingPrayerParticipantId: null, openingPrayerName: null } }),
		temporaryPrefix: 'clm-participant-schedule-livestream-cancelled-'
	});
	const check = () => {
		const texts = scheduleTexts(harness);
		assert.ok(texts.includes('Branch programme cancelled'), texts.join('|'));
		for (const role of ['Opening prayer', 'Closing prayer']) assert.ok(nodeWithText(scheduleRowFor(harness.scheduleContent, role), 'Not assigned'), role);
		assert.equal(texts.some((text) => /Not needed|Special program \u00b7/.test(text)), false);
	};
	try {
		await harness.openSchedule();
		check();
		await waitFor(() => harness.snapshots().has('schedule'), 'the saved schedule');
		harness.net.offline = true;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'Offline \u2014 showing the saved schedule.', 'the saved copy');
		check();
	} finally {
		await harness.close();
	}
});

test('in All dates mode, when all loaded months of an active schedule are unpublished, notices show instead of the empty state', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			schedule.unpublishedMonths = { ...NOTHING_UNPUBLISHED, service: ['2030-01'] };
			schedule.weeks = [];
			schedule.publicTalks = [];
			schedule.weekends = [];
			schedule.serviceAssignments = [{ ...schedule.serviceAssignments[0], participantId: null, participantName: null }];
		})),
		temporaryPrefix: 'clm-participant-schedule-all-dates-all-unpublished-'
	});
	try {
		await harness.openSchedule();
		click(nodeWithText(harness.scheduleContent, 'Show all dates'), 'Show all dates');
		const texts = scheduleTexts(harness);
		assert.equal(texts.includes('No schedules have been added for these dates.'), false);
		assert.ok(texts.includes('The names for January 2030 will show here once they are published.'));
		assert.equal(texts.includes('Assigned to: Not published yet'), false, 'unnamed service rows are replaced by the month notice');
	} finally {
		await harness.close();
	}
});

test('a host can withdraw while the talk itself waits, and nobody else is asked to offer', async () => {
	const waiting = (hospitality) => jsonResponse(participantSchedule((schedule) => {
		schedule.today = schedule.publicTalks[0].date;
		Object.assign(schedule.publicTalks[0], {
			isLocal: false, talkNumber: null, title: '', songNumber: null, speakerName: '', speakerParticipantId: null, draftRoles: ['speaker'], hospitality,
		});
	}));
	for (const [hospitality, mine] of [[{ canOffer: false, arranged: true, mine: true }, true], [{ canOffer: false, arranged: true, mine: false }, false], [{ canOffer: true, arranged: false, mine: false }, false]]) {
		const harness = await openScheduleHarness({
			schedule: () => waiting(hospitality),
			hospitalityAnswer: () => jsonResponse({ hospitality: { canOffer: false, arranged: false, mine: false } }),
			temporaryPrefix: 'clm-participant-schedule-waiting-host-'
		});
		try {
			await harness.openSchedule();
			assert.equal(nodeWithText(harness.scheduleContent, 'You are providing hospitality. Thank you!') !== undefined, mine);
			assert.equal(scheduleTexts(harness).some((text) => /hospitality/i.test(text)), mine);
			if (!mine) continue;
			click(nodeWithText(harness.scheduleContent, 'Withdraw hospitality'), 'Withdraw hospitality');
			harness.confirmDialog('Withdraw offer');
			await waitFor(() => harness.net.offers.length === 1, 'the withdrawal');
			assert.deepEqual(harness.net.offers, [{ offer: false }]);
			await waitFor(() => nodeWithText(harness.scheduleContent, 'Withdraw hospitality') === undefined, 'the card without the button');
			assert.equal(scheduleTexts(harness).some((text) => /hospitality/i.test(text)), false);
		} finally {
			await harness.close();
		}
	}
});

test('a schedule saved before the drafts says "Not assigned", as it did', async () => {
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			delete schedule.unpublishedMonths;
			schedule.serviceAssignments[0].participantName = null;
			schedule.serviceAssignments[0].participantId = null;
		})),
		temporaryPrefix: 'clm-participant-schedule-before-drafts-'
	});
	try {
		await harness.openSchedule();
		await waitFor(() => harness.snapshots().has('schedule'), 'the saved schedule');
		harness.net.offline = true;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'Offline \u2014 showing the saved schedule.', 'the saved copy');
		assert.ok(scheduleTexts(harness).includes('Assigned to: Not assigned'));
		assert.equal(scheduleTexts(harness).some((text) => text.includes('ublished yet')), false);
	} finally {
		await harness.close();
	}
});

test('with Keep a saved copy off, the schedule is never saved', async () => {
	const harness = await openScheduleHarness({ keepCopy: false, temporaryPrefix: 'clm-participant-schedule-no-copy-' });
	try {
		await harness.openSchedule();
		assert.equal(harness.snapshots().size, 0);
		harness.net.offline = true;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent !== 'Loading the schedule…' && harness.toastText.textContent !== 'Schedule updated.', 'the failed reload');
		assert.ok(nodeWithText(harness.scheduleContent, 'The schedule isn’t available right now. Check your connection and try again.'));
		assert.ok(nodeWithText(harness.scheduleContent, 'Try again'));
	} finally {
		await harness.close();
	}
});

test('a saved schedule opened offline days later shows the current week as this week', async () => {
	const core = await import(new URL('../assets/participant-web-core-v1.mjs', import.meta.url));
	// The fixture's site is in Africa/Johannesburg.
	const siteDate = (ms) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Johannesburg' }).format(new Date(ms));
	const clockToday = siteDate(Date.now());
	const savedToday = siteDate(Date.now() - 7 * 86_400_000);
	const savedWeek = core.scheduleWeekRangeLabel(core.scheduleWeekStart(savedToday));
	const clockWeek = core.scheduleWeekRangeLabel(core.scheduleWeekStart(clockToday));
	const harness = await openScheduleHarness({
		schedule: () => jsonResponse(participantSchedule((schedule) => {
			schedule.today = savedToday;
			schedule.from = siteDate(Date.now() - 9 * 86_400_000);
			schedule.to = siteDate(Date.now() + 30 * 86_400_000);
		})),
		temporaryPrefix: 'clm-participant-schedule-offline-today-'
	});
	try {
		await harness.openSchedule();
		assert.ok(nodeWithText(harness.scheduleContent, savedWeek), 'online, the week of the answer\'s today');
		await waitFor(() => harness.snapshots().has('schedule'), 'the saved schedule');

		harness.net.offline = true;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'Offline — showing the saved schedule.', 'the saved schedule');
		const content = harness.scheduleContent;
		assert.ok(nodeWithText(content, clockWeek), 'offline, the week by the clock');
		assert.ok(nodeWithText(content, 'This week'));
		assert.equal(nodeWithText(content, 'Not this week'), undefined);
		assert.equal(nodeWithText(content, 'Back to this week'), undefined, 'already on this week');
		const previous = descendants(content).find((node) => node.dataset?.clmScheduleWeek === 'previous');
		click(previous, 'Previous week');
		assert.ok(nodeWithText(harness.scheduleContent, savedWeek));
		assert.ok(nodeWithText(harness.scheduleContent, 'Not this week'), 'the week of the save is no longer this week');
	} finally {
		await harness.close();
	}
});

test('moving between weeks tells VoiceOver which week now shows, through a region that stays on the page', async () => {
	const harness = await openScheduleHarness({ temporaryPrefix: 'clm-participant-schedule-announce-' });
	try {
		await harness.openSchedule();
		assert.equal(harness.scheduleAnnouncer.textContent, '', 'nothing said on opening');
		assert.equal(
			descendants(harness.scheduleContent).some((node) => node.getAttribute?.('aria-live')),
			false,
			'the redrawn week row holds no live region'
		);
		click(descendants(harness.scheduleContent).find((node) => node.dataset?.clmScheduleWeek === 'next'), 'Next week');
		await waitFor(() => harness.scheduleAnnouncer.textContent !== '', 'the announcement');
		assert.equal(harness.scheduleAnnouncer.textContent, 'Showing 14–20 January 2030, not this week');

		click(nodeWithText(harness.scheduleContent, 'Back to this week'), 'Back to this week');
		await waitFor(() => harness.scheduleAnnouncer.textContent === 'Showing 7–13 January 2030, this week', 'back to this week');
		click(nodeWithText(harness.scheduleContent, 'Show all dates'), 'Show all dates');
		await waitFor(() => harness.scheduleAnnouncer.textContent === 'Showing all loaded dates', 'all dates');
	} finally {
		await harness.close();
	}
});

test('a schedule loaded before the profile gets its "You" marks once the profile arrives', async () => {
	let releaseProfile;
	const profileGate = new Promise((resolve) => {
		releaseProfile = resolve;
	});
	const harness = await openScheduleHarness({
		profileGate,
		ready: ({ net }) => net.requests.some((request) => request.route === 'me'),
		temporaryPrefix: 'clm-participant-schedule-cold-start-'
	});
	try {
		await harness.openSchedule();
		const ownRows = () => descendants(harness.scheduleContent).filter((node) => node.className?.includes?.('clm-schedule-own'));
		assert.equal(ownRows().length, 0, 'not known yet whose rows they are');
		releaseProfile();
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the Overview to load');
		await waitFor(() => ownRows().length > 0, 'the person\'s rows marked');
		assert.ok(ownRows().every(rowIsMine));
		assert.equal(harness.scheduleContent.hidden, false, 'still on the Schedule tab');
	} finally {
		await harness.close();
	}
});

test('a schedule refused after the person moved to another tab leaves them there', async () => {
	let answer;
	const harness = await openScheduleHarness({
		schedule: () => new Promise((resolve) => {
			answer = resolve;
		}),
		temporaryPrefix: 'clm-participant-schedule-refused-elsewhere-'
	});
	try {
		harness.show('schedule');
		await waitFor(() => typeof answer === 'function', 'the schedule request');
		harness.show('settings');
		assert.equal(harness.settingsContent.hidden, false);
		answer(jsonResponse({ code: 'rest_no_route', message: 'No route was found matching the URL and request method.' }, 404));
		await waitFor(() => harness.toastText.textContent === 'Schedule isn’t available on this site yet.', 'the not-available note');
		assert.equal(harness.settingsContent.hidden, false, 'Settings stays open');
		assert.equal(harness.overviewContent.hidden, true);
		assert.equal(harness.scheduleNav.hidden, true);
	} finally {
		await harness.close();
	}
});

test('Settings says the web app shows the congregation\'s schedule as well as the person\'s own assignments', async () => {
	const harness = await openScheduleHarness({ temporaryPrefix: 'clm-participant-schedule-settings-text-' });
	try {
		harness.show('settings');
		const texts = descendants(harness.settingsContent).map((node) => node.textContent);
		assert.ok(texts.includes('This web app shows your own assignments and the congregation’s schedule (read-only), and sends your monthly field service report. It cannot change the schedule or view participant directories.'));
		assert.equal(texts.some((text) => text?.includes?.('shows only your own assignments')), false);
	} finally {
		await harness.close();
	}
});

test('standalone launch hides install and pairing panels until startup resolves and keeps pairing hidden during admin handover', async () => {
	const installPanel = new TestElement();
	installPanel.hidden = false;
	const pairingPanel = new TestElement();
	pairingPanel.hidden = true;
	let pairingHidden = true;
	Object.defineProperty(pairingPanel, 'hidden', {
		configurable: true,
		get: () => pairingHidden,
		set(value) {
			pairingHidden = Boolean(value);
		}
	});
	let resolveServiceWorker;
	const swReady = new Promise((resolve) => {
		resolveServiceWorker = resolve;
	});
	let swCalled = false;

	const harness = await openStoredConnectionHarness({
		initialRecord: null,
		extraElements: [
			['#clm-install-panel', installPanel],
			['#clm-pairing-panel', pairingPanel]
		],
		navigatorExtras: {
			serviceWorker: {
				async register() {
					swCalled = true;
					await swReady;
				}
			}
		},
		fetchImpl: async () => {
			throw new Error('Unexpected fetch during unpaired standalone launch test.');
		},
		ready: () => swCalled,
		readyDescription: 'standalone startup to enter service worker registration',
		temporaryPrefix: 'clm-participant-standalone-launch-'
	});
	try {
		assert.equal(installPanel.hidden, true, 'install card must hide immediately on standalone launch');
		assert.equal(pairingPanel.hidden, true, 'pairing card must stay hidden while startup checks connection');
		resolveServiceWorker();
		await waitFor(
			() => harness.message.textContent.includes('connection code from your administrator'),
			'unpaired standalone startup to finish checking connection'
		);
		assert.equal(pairingPanel.hidden, false, 'pairing card reveals only after no saved connection is found');
	} finally {
		await harness.close();
	}

	const adminPairingPanel = new TestElement();
	adminPairingPanel.hidden = true;
	const adminPairingStates = [];
	let adminPairingHidden = true;
	Object.defineProperty(adminPairingPanel, 'hidden', {
		configurable: true,
		get: () => adminPairingHidden,
		set(value) {
			adminPairingHidden = Boolean(value);
			adminPairingStates.push(adminPairingHidden);
		}
	});
	const adminHarness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord({
			mode: 'admin',
			scopes: ['session:self', 'schedule:read', 'assignments:self']
		}),
		extraElements: [
			['#clm-install-panel', new TestElement()],
			['#clm-pairing-panel', adminPairingPanel]
		],
		extraFiles: { admin: WORKING_SHELL },
		fetchImpl: async () => {
			throw new Error('Unexpected fetch during admin handover');
		},
		ready: ({ message }) => message.textContent.startsWith('Administrator shell for '),
		readyDescription: 'administrator shell handover to finish',
		temporaryPrefix: 'clm-participant-admin-launch-'
	});
	try {
		assert.ok(adminPairingStates.length > 0);
		assert.equal(adminPairingStates.some((hidden) => hidden === false), false, 'pairing card must never flash during standalone admin handover');
		assert.equal(adminPairingPanel.hidden, true);
	} finally {
		await adminHarness.close();
	}
});

// --- Group reports for a group overseer on his publisher connection (plugin 0.1.226) ---

// The contract shared with the plugin and Android.
const groupLeaderFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-group-leader-v1.json', import.meta.url),
	'utf8'
));
const GROUP_REPORT_PDF = new TextEncoder().encode('%PDF-1.7\nGroup 2 report sheets\n%%EOF\n');

/** The fixture's GET me for this harness's device; a web connection holds session:self, not schedule:read. */
function webProfileFrom(profile) {
	return { ...structuredClone(profile), deviceId: 'new-device', scopes: ['session:self', 'assignments:self'] };
}

// Stands in for ./admin-ops: records what the publisher shell hands the Field service
// section (admin-web-field-service-group-leader.test.mjs tests the section itself), and
// counts the times the shell asks it to load its month again.
const RECORDING_OPS = 'export async function renderOpsSection(name, container, ctx) {\n'
	+ '\tconst section = { name, container, ctx, reloads: 0, periods: [] };\n'
	+ '\tglobalThis.__clmGroupReportSections.push(section);\n'
	+ '\tif (typeof ctx.registerReload === "function") ctx.registerReload((period) => { section.reloads += 1; section.periods.push(period ?? null); });\n'
	+ '}\n';

/**
 * A connected publisher whose GET me says `profile`, with Report and Inbox tabs.
 * `answer(route, options, state)` may answer any request first; `state.offline`
 * makes every request fail as a lost network does.
 */
async function openGroupLeaderHarness({ profile = webProfileFrom(groupLeaderFixture.meLeader), answer = () => undefined, temporaryPrefix }) {
	globalThis.__clmGroupReportSections = [];
	const sharedIndexedDb = createIndexedDb(await validConnectedRecord());
	const localStorage = offlineMemoryStorage();
	const sessionStorage = memorySessionStorage();
	const reportContent = new TestElement();
	reportContent.hidden = true;
	const inboxContent = new TestElement();
	inboxContent.hidden = true;
	const refreshButton = new TestButtonElement();
	const overviewNav = inboxViewButton('overview');
	const reportNav = inboxViewButton('report');
	const inboxNav = inboxViewButton('inbox');
	const state = { profile, offline: false, requests: [] };
	const shell = new TestElement();
	shell.dataset = { restRoot: `${origin}/wp-json/clm-mobile/v1/` };
	const title = new TestElement();
	const harness = await openStoredConnectionHarness({
		sharedIndexedDb,
		extraElements: [
			['.clm-participant-shell', shell],
			['#clm-report-content', reportContent],
			['#clm-inbox-content', inboxContent],
			['#clm-inbox-badge', new TestElement()],
			['#clm-participant-title', title],
			['#clm-refresh', refreshButton]
		],
		viewButtons: [overviewNav, reportNav, inboxNav],
		windowExtras: { localStorage, sessionStorage },
		extraFiles: { 'admin-ops': RECORDING_OPS },
		fetchImpl: async (url, options) => {
			const parsed = new URL(String(url));
			const route = parsed.pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			state.requests.push({
				route,
				method: options.method,
				query: Object.fromEntries(parsed.searchParams),
				body: typeof options.body === 'string' ? JSON.parse(options.body) : undefined
			});
			if (state.offline) throw new TypeError('Failed to fetch');
			const special = await answer(route, options, state);
			if (special !== undefined) return special;
			if (route === 'me') return jsonResponse(state.profile);
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'assignments') return jsonResponse(overviewResponse([]));
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'territory-servant') return jsonResponse(territoryFixture.notServant);
			if (route === 'inbox') return jsonResponse(inboxFixture);
			if (route.startsWith('inbox/')) return jsonResponse(inboxFixture);
			if (route === 'reports') return jsonResponse(selfReportFixture.overview);
			if (route === 'disconnect') return jsonResponse({ success: true });
			if (route === 'field-service' && options.method === 'GET') return jsonResponse(groupLeaderFixture.leaderList);
			if (route === 'field-service' && options.method === 'PUT') return jsonResponse({ saved: 1, cleared: 0 });
			if (route === 'field-service/report') {
				return new Response(GROUP_REPORT_PDF, {
					headers: {
						'Content-Type': 'application/pdf',
						'Content-Disposition': 'attachment; filename="clm-field-service-2026-11-group-2.pdf"'
					}
				});
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${route}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix
	});
	// The Overview's own read of the reports ends with their row in To do: from here on, each one is the test's.
	await waitFor(
		() => descendants(harness.overviewContent).some((node) => node.dataset?.clmOverviewControl === 'report'),
		'the quiet reports read'
	);
	await pageEnded();
	const sections = () => globalThis.__clmGroupReportSections;
	const groupCard = () => reportContent.children.find((node) => node.dataset?.clmGroupReports === '1');
	return {
		...harness,
		state,
		shell,
		title,
		sharedIndexedDb,
		localStorage,
		sessionStorage,
		reportContent,
		inboxContent,
		sections,
		groupCard,
		groupRequests: () => state.requests.filter((request) => request.route.startsWith('field-service')),
		refresh: () => refreshButton.dispatchEvent({ type: 'click' }),
		openOverview: () => overviewNav.dispatchEvent({ type: 'click' }),
		/** The Report tab, without waiting for it to load. */
		tapReport: () => reportNav.dispatchEvent({ type: 'click' }),
		async openReport() {
			// A Refresh says "Updated" and may then read the reports without a word: a tap meanwhile says nothing.
			await waitFor(() => shell.getAttribute('aria-busy') !== 'true', 'an earlier load to finish');
			reportNav.dispatchEvent({ type: 'click' });
			await waitFor(() => harness.toastText.textContent === 'Report form ready.', 'the report view to load');
		},
		async openInbox() {
			inboxNav.dispatchEvent({ type: 'click' });
			await waitFor(() => descendants(inboxContent).some((node) => node.dataset?.clmInboxId), 'the inbox rows');
		},
		async mounted(count = 1) {
			await waitFor(() => sections().length >= count, 'the group reports section to load');
			return sections()[count - 1];
		}
	};
}

test('a group overseer gets "Group 2 reports" in the Report view, from the Field service section', async () => {
	const harness = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-' });
	try {
		// Nothing about the group is asked for until the Report view opens.
		assert.equal(harness.groupRequests().length, 0);
		assert.equal(harness.sections().length, 0);

		await harness.openReport();
		const section = await harness.mounted();
		assert.equal(section.name, 'field-service');
		const card = harness.groupCard();
		assert.ok(card, 'the group card is on screen');
		assert.equal(card.getAttribute('aria-label'), 'Group 2 reports');
		assert.equal(harness.reportContent.children.at(-1), card, 'after the person\'s own report');
		assert.ok(reportCard(harness.reportContent, 'My field service report'), 'the person\'s own report stays');

		const { ctx } = section;
		assert.equal(ctx.groupLeader, true);
		assert.equal(ctx.title, 'Group 2 reports');
		assert.deepEqual(ctx.scopes, [], 'a publisher connection holds no field-service scope');
		assert.equal(ctx.canRead(), true);
		assert.equal(ctx.canWrite(), true);

		// The section's reads and writes are signed requests to the contract's routes.
		const list = await ctx.request('GET', '/field-service', { query: { includeInactive: '1' } });
		assert.deepEqual(list, groupLeaderFixture.leaderList);
		await ctx.request('PUT', '/field-service', { body: groupLeaderFixture.leaderSave.body });
		const pdf = await ctx.requestPdf('/field-service/report', { query: { month: '11', year: '2026', groupId: '3' } });
		assert.equal(pdf.filename, 'clm-field-service-2026-11-group-2.pdf');
		assert.deepEqual([...pdf.bytes], [...GROUP_REPORT_PDF]);
		assert.deepEqual(harness.groupRequests().map(({ route, method, query, body }) => ({ route, method, query, body })), [
			{ route: 'field-service', method: 'GET', query: { includeInactive: '1' }, body: undefined },
			{ route: 'field-service', method: 'PUT', query: {}, body: groupLeaderFixture.leaderSave.body },
			{ route: 'field-service/report', method: 'GET', query: { month: '11', year: '2026', groupId: '3' }, body: undefined }
		]);

		// Nothing else can be asked for through it.
		const before = harness.state.requests.length;
		await assert.rejects(ctx.request('GET', '/participants', {}), /not part of the group reports/);
		await assert.rejects(ctx.request('DELETE', '/field-service', {}), /not part of the group reports/);
		await assert.rejects(ctx.requestPdf('/territory-servant/record', {}), /not part of the group reports/);
		assert.equal(harness.state.requests.length, before);

		// Switching tabs keeps the card as it is: nothing is loaded again.
		forgetSaid(harness);
		harness.reportContent.hidden = true;
		await harness.openReport();
		assert.equal(harness.sections().length, 1);
		assert.equal(harness.groupCard(), card);
	} finally {
		await harness.close();
	}
});

test('a month list WordPress did not answer as for a group overseer is not shown', async () => {
	const harness = await openGroupLeaderHarness({
		answer: (route, options) => (route === 'field-service' && options.method === 'GET'
			? jsonResponse({ ...groupLeaderFixture.leaderList, groupLeaderAccess: undefined })
			: undefined),
		temporaryPrefix: 'clm-participant-group-reports-access-'
	});
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		await assert.rejects(ctx.request('GET', '/field-service', { query: {} }), /did not answer as for a group overseer/);
	} finally {
		await harness.close();
	}
});

test('a publisher who leads no group, or an older plugin, sees nothing new', async () => {
	for (const profile of [webProfileFrom(groupLeaderFixture.meNotLeader), participantProfile()]) {
		const harness = await openGroupLeaderHarness({ profile, temporaryPrefix: 'clm-participant-group-reports-none-' });
		try {
			await harness.openReport();
			await settle();
			assert.equal(harness.groupCard(), undefined);
			assert.equal(harness.sections().length, 0, 'the Field service section is never loaded');
			assert.equal(harness.groupRequests().length, 0);
			assert.ok(reportCard(harness.reportContent, 'My field service report'));
		} finally {
			await harness.close();
		}
	}
});

test('WordPress\'s 403 group_leader_required takes the group card away', async () => {
	let refuse = false;
	const harness = await openGroupLeaderHarness({
		answer: (route) => (refuse && route.startsWith('field-service')
			? jsonResponse({
				code: `clm_${groupLeaderFixture.errors.notLeader.code}`,
				message: 'Only a group overseer can see these reports.'
			}, groupLeaderFixture.errors.notLeader.status)
			: undefined),
		temporaryPrefix: 'clm-participant-group-reports-refused-'
	});
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		refuse = true;
		await assert.rejects(ctx.request('GET', '/field-service', { query: {} }), (error) => error.status === 403);
		assert.equal(harness.groupCard(), undefined);
		assert.equal(harness.toastText.textContent, 'This device can no longer show your group\'s reports.');
		assert.equal(ctx.canRead(), false);
		assert.equal(ctx.canWrite(), false);
		assert.ok(reportCard(harness.reportContent, 'My field service report'), 'the person\'s own report stays');

		// The section's later requests are not sent.
		const before = harness.state.requests.length;
		await assert.rejects(ctx.request('GET', '/field-service', { query: {} }), /closed/);
		assert.equal(harness.state.requests.length, before);
	} finally {
		await harness.close();
	}
});

test('a refresh whose GET me no longer names a group takes the card away', async () => {
	const harness = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-ended-' });
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		harness.state.profile = webProfileFrom(groupLeaderFixture.meNotLeader);
		harness.subtitle.textContent = '';
		harness.refresh();
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the refresh');
		assert.equal(harness.groupCard(), undefined);
		assert.equal(ctx.canRead(), false);
		assert.ok(reportCard(harness.reportContent, 'My field service report'));
	} finally {
		await harness.close();
	}
});

test('topbar Refresh on the Report tab reloads GET /reports and the active group overseer card', async () => {
	const harness = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-refresh-' });
	try {
		await harness.openReport();
		const group = await harness.mounted();
		const reportsBefore = harness.state.requests.filter((r) => r.route === 'reports' && r.method === 'GET').length;
		const assignmentsBefore = harness.state.requests.filter((r) => r.route === 'assignments').length;
		const meBefore = harness.state.requests.filter((r) => r.route === 'me').length;
		const reloadsBefore = group.reloads;
		harness.message.textContent = '';
		harness.refresh();
		await waitFor(
			() => harness.state.requests.filter((r) => r.route === 'reports' && r.method === 'GET').length === reportsBefore + 1,
			'Report tab Refresh to read the reports'
		);
		assert.equal(group.reloads, reloadsBefore + 1, 'active group overseer card reloads alongside GET /reports');
		assert.equal(harness.state.requests.filter((r) => r.route === 'assignments').length, assignmentsBefore + 1);
		assert.equal(harness.state.requests.filter((r) => r.route === 'me').length, meBefore + 1);
	} finally {
		await harness.close();
	}
});

test('nothing about the group is saved on this device', async () => {
	const harness = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-memory-' });
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		await ctx.request('GET', '/field-service', { query: { includeInactive: '1' } });
		await ctx.requestPdf('/field-service/report', { query: { month: '11', year: '2026', groupId: '3' } });
		await waitFor(() => harness.sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments'), 'the saved copy');
		const saved = harness.sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots');
		assert.deepEqual([...saved.keys()].sort(), ['assignments', 'messages', 'participant']);
		const storageKey = harness.sharedIndexedDb.storedValue().storageKey;
		for (const [kind, record] of saved) {
			const plain = new TextDecoder().decode(await webcrypto.subtle.decrypt(
				{
					name: 'AES-GCM',
					iv: Buffer.from(record.envelope.iv, 'base64url'),
					additionalData: new TextEncoder().encode(`clm-participant-web-offline-snapshot-v1\u0000${origin}\u0000new-device\u0000${kind}`),
					tagLength: 128
				},
				storageKey,
				Buffer.from(record.envelope.ciphertext, 'base64url')
			));
			for (const secret of ['groupLeader', 'Group 2', 'Sipho', 'Thandi Dlamini', 'canEnterMissingReports']) {
				assert.equal(plain.includes(secret), false, `${secret} is not in the saved ${kind}`);
			}
		}
		assert.equal(harness.sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'maps').size, 0);
		const stored = JSON.stringify(harness.sharedIndexedDb.storedValue());
		assert.equal(stored.includes('Group 2') || stored.includes('Sipho'), false, 'nor in the saved connection');
		assert.equal(harness.sessionStorage.values.size, 0);
		for (const value of harness.localStorage.values.values()) {
			assert.equal(value.includes('Group 2') || value.includes('Sipho'), false);
		}
	} finally {
		await harness.close();
	}
});

test('offline, the saved copy shows no group card', async () => {
	const harness = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-offline-' });
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		await waitFor(() => harness.sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments'), 'the saved copy');
		harness.state.offline = true;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'Offline — showing saved copy.', 'the saved copy');
		assert.equal(harness.groupCard(), undefined);
		assert.equal(ctx.canRead(), false);
	} finally {
		await harness.close();
	}
});

test('a refresh whose GET me fails keeps the group card and its section, hidden until a refresh succeeds', async () => {
	for (const [status, code, shown] of [
		// WordPress could not read his leadership: the saved copy shows meanwhile.
		[500, 'clm_internal_error', 'Offline — showing saved copy.'],
		// Any other failed answer: the private views are emptied meanwhile.
		[429, 'clm_rate_limited', 'Too many requests.']
	]) {
		let failMe = false;
		const harness = await openGroupLeaderHarness({
			answer: (route) => (failMe && route === 'me' ? jsonResponse({ code, message: 'Too many requests.' }, status) : undefined),
			temporaryPrefix: 'clm-participant-group-reports-me-failed-'
		});
		try {
			await harness.openReport();
			const section = await harness.mounted();
			const card = harness.groupCard();
			await waitFor(() => harness.sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments'), 'the saved copy');
			// He fills in a missing row (the recording section stands in for its form).
			const shared = new TestInputElement('');
			shared.checked = true;
			const studies = new TestInputElement('4');
			const typedRow = new TestElement();
			typedRow.dataset.participantId = '402';
			typedRow.append(shared, studies);
			section.container.append(typedRow);
			assert.ok(descendants(card).includes(typedRow), 'the section draws inside the group card');

			failMe = true;
			forgetSaid(harness);
			harness.refresh();
			await waitFor(() => harness.toastText.textContent === shown, `the failed refresh (${status})`);
			assert.equal(harness.groupCard(), undefined, `the card is not shown after a ${status}`);
			assert.equal(section.ctx.canRead(), false, 'nor can it send anything meanwhile');
			assert.equal(section.ctx.canWrite(), false);

			failMe = false;
			forgetSaid(harness);
			harness.refresh();
			await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the next refresh');
			// The reports are read after it: opening the tab again meanwhile would join that read.
			await waitFor(() => harness.shell.getAttribute('aria-busy') === 'false', 'the report read after the refresh');
			forgetSaid(harness);
			await harness.openReport();
			assert.equal(harness.groupCard(), card, `the same card is back after a ${status}`);
			assert.ok(descendants(card).includes(typedRow), `what he typed is still on the card after a ${status}`);
			assert.equal(shared.checked, true, 'Shared in the ministry is still ticked');
			assert.equal(studies.value, '4', 'the Bible studies he entered are still there');
			assert.equal(section.container.children.at(-1), typedRow, 'the section body was not drawn again');
			assert.equal(harness.sections().length, 1, 'its section was not loaded again');
			assert.equal(section.ctx.canRead(), true);
			assert.equal(section.ctx.canWrite(), true);
			assert.equal(harness.groupRequests().length, 0, 'nothing about the group was asked for again');
		} finally {
			await harness.close();
		}
	}
});

test('a privacy notice found by a refresh keeps what the group overseer typed, and comes before the saved copy', async () => {
	const notice = privacyNoticeFixture.mePending.privacyNotice;
	for (const assignmentsFail of [false, 'after GET me', 'before GET me']) {
		let noticeOn = false;
		const refused = held();
		const harness = await openGroupLeaderHarness({
			answer: (route, options, state) => {
				if (route === 'me' && noticeOn) {
					const profile = jsonResponse({ ...state.profile, privacyNotice: notice });
					return assignmentsFail === 'before GET me' ? refused.released.then(() => profile) : profile;
				}
				if (route === 'assignments' && noticeOn && assignmentsFail) {
					const busy = () => jsonResponse({ code: 'clm_internal_error', message: 'Busy.' }, 500);
					if (assignmentsFail === 'after GET me') return pageEnded().then(busy);
					// GET me answers well after this refusal has been read.
					setTimeout(refused.release, 100);
					return busy();
				}
				if (route === 'privacy-notice/acknowledgement') {
					noticeOn = false;
					return jsonResponse(privacyNoticeFixture.acknowledged);
				}
				return undefined;
			},
			temporaryPrefix: 'clm-participant-group-reports-privacy-notice-'
		});
		const step = () => harness.shell.children.find((node) => node.dataset?.clmPrivacyNotice === '1') ?? null;
		try {
			await harness.openReport();
			const section = await harness.mounted();
			const card = harness.groupCard();
			await waitFor(() => harness.sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments'), 'the saved copy');
			const studies = new TestInputElement('4');
			const typedRow = new TestElement();
			typedRow.dataset.participantId = '402';
			typedRow.append(studies);
			section.container.append(typedRow);

			// The secretary switches the notice on (or sends it out again); he taps Refresh.
			noticeOn = true;
			forgetSaid(harness);
			harness.refresh();
			await waitFor(() => step() !== null, `the privacy notice (assignments ${assignmentsFail ? `failed ${assignmentsFail}` : 'answered'})`);
			assert.notEqual(harness.toastText.textContent, 'Offline — showing saved copy.', 'WordPress was reached and asked for the notice');
			assert.equal(harness.connectedPanel.hidden, true);
			assert.equal(harness.groupCard(), undefined, 'nothing else shows behind the notice');
			assert.equal(section.ctx.canRead(), false, 'nor can the card send anything meanwhile');
			assert.equal(section.ctx.canWrite(), false);

			const button = descendants(step()).find((node) => node.className === 'clm-button clm-button--primary');
			harness.title.focused = false;
			click(button, 'the notice button');
			await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the app after the notice');
			assert.equal(step(), null);
			assert.equal(harness.title.focused, true, 'the focus the removed button had goes to the page title');
			assert.equal(harness.title.getAttribute('tabindex'), '-1');
			forgetSaid(harness);
			await harness.openReport();
			assert.equal(harness.groupCard(), card, 'the same card is back');
			assert.ok(descendants(card).includes(typedRow), 'what he typed is still on the card');
			assert.equal(studies.value, '4');
			assert.equal(harness.sections().length, 1, 'its section was not loaded again');
			assert.equal(section.ctx.canWrite(), true);
		} finally {
			await harness.close();
		}
	}
});

test('a GET me sent before WordPress\'s 403 group_leader_required does not bring the group back', async () => {
	let holdMe = false;
	let releaseMe = null;
	let refuse = false;
	const harness = await openGroupLeaderHarness({
		answer: (route, _options, state) => {
			if (route === 'me' && holdMe) {
				holdMe = false;
				// Answered as it was read before the refusal: still naming the group.
				const stale = structuredClone(state.profile);
				return new Promise((resolve) => {
					releaseMe = () => resolve(jsonResponse(stale));
				});
			}
			if (refuse && route.startsWith('field-service')) {
				return jsonResponse({
					code: `clm_${groupLeaderFixture.errors.notLeader.code}`,
					message: 'Only a group overseer can see these reports.'
				}, groupLeaderFixture.errors.notLeader.status);
			}
			return undefined;
		},
		temporaryPrefix: 'clm-participant-group-reports-stale-me-'
	});
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();

		holdMe = true;
		forgetSaid(harness);
		harness.refresh();
		await waitFor(() => typeof releaseMe === 'function', 'GET me to be sent');
		refuse = true;
		await assert.rejects(ctx.request('GET', '/field-service', { query: {} }), (error) => error.status === 403);
		assert.equal(harness.toastText.textContent, 'This device can no longer show your group\'s reports.');
		assert.equal(harness.groupCard(), undefined);

		releaseMe();
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the refresh');
		assert.equal(harness.groupCard(), undefined, 'the stale GET me does not draw the card again');
		assert.equal(harness.sections().length, 1, 'nor load the section again');
		assert.equal(ctx.canRead(), false);
		forgetSaid(harness);
		await harness.openReport();
		assert.equal(harness.groupCard(), undefined);
		assert.equal(harness.sections().length, 1);
		assert.equal(harness.groupRequests().length, 1, 'no second leader request is sent');

		// The next refresh reads GET me again, and a group WordPress still names comes back.
		refuse = false;
		forgetSaid(harness);
		harness.refresh();
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the next refresh');
		forgetSaid(harness);
		await harness.openReport();
		await harness.mounted(2);
		assert.ok(harness.groupCard());
	} finally {
		await harness.close();
	}
});

test('disconnecting clears the group card with the other private views', async () => {
	const harness = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-disconnect-' });
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		harness.disconnectButton.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Disconnect');
		await waitFor(() => harness.message.textContent === 'This web app has been disconnected.', 'the disconnect');
		assert.deepEqual(harness.reportContent.children, []);
		assert.equal(ctx.canRead(), false);
		const before = harness.state.requests.length;
		await assert.rejects(ctx.request('GET', '/field-service', { query: {} }), /closed/);
		await assert.rejects(ctx.requestPdf('/field-service/report', { query: {} }), /closed/);
		assert.equal(harness.state.requests.length, before);
	} finally {
		await harness.close();
	}
});

test('a group reports request after WordPress ended the connection clears every view', async () => {
	let ended = false;
	const harness = await openGroupLeaderHarness({
		answer: (route) => {
			if (!ended) return undefined;
			// WordPress refuses the request and then the refresh: the device was disconnected there.
			if (route === 'token/refresh' || route.startsWith('field-service')) return authFailedResponse();
			return undefined;
		},
		temporaryPrefix: 'clm-participant-group-reports-ended-connection-'
	});
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		ended = true;
		await assert.rejects(ctx.request('GET', '/field-service', { query: {} }));
		await waitFor(() => harness.reportContent.children.length === 0, 'the views cleared');
		assert.equal(ctx.canRead(), false);
		assert.equal(harness.overviewContent.children.length, 0);
	} finally {
		await harness.close();
	}
});

test('an Inbox report alert opens the Report view on the group card', async () => {
	const harness = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-inbox-' });
	try {
		await harness.openInbox();
		const alert = descendants(harness.inboxContent).find((node) => node.dataset?.clmInboxId === 'notif-report-1');
		assert.equal(inboxFixture.items.find((item) => item.id === 'notif-report-1').targetTab, 'field_service');
		click(alert, 'the report alert');
		await harness.mounted();
		await waitFor(() => harness.groupCard()?.focused === true, 'the group card to take the focus');
		assert.equal(harness.reportContent.hidden, false);
		assert.equal(harness.inboxContent.hidden, true);
		assert.equal(harness.groupCard().getAttribute('tabindex'), '-1');
	} finally {
		await harness.close();
	}
});

test('a reminder of his own missing report opens the Report view at the top, not on the group card', async () => {
	const nudge = {
		...inboxFixture.items.find((item) => item.id === 'notif-report-1'),
		id: 'notif-nudge-1', kind: 'report_reminder_nudge', title: 'Field service report reminder'
	};
	const harness = await openGroupLeaderHarness({
		answer: (route) => (route === 'inbox' || route.startsWith('inbox/')
			? jsonResponse({ items: [nudge], unreadCount: 1, version: 'a'.repeat(64) })
			: undefined),
		temporaryPrefix: 'clm-participant-report-nudge-leader-'
	});
	try {
		await harness.openInbox();
		click(descendants(harness.inboxContent).find((node) => node.dataset?.clmInboxId === nudge.id), 'the reminder');
		const { periods } = await harness.mounted();
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.equal(harness.reportContent.hidden, false);
		assert.ok(harness.groupCard(), 'the group card is drawn under his own report');
		assert.notEqual(harness.groupCard().focused, true, 'but does not take the focus');
		assert.deepEqual(periods, [], 'nor the month');
	} finally {
		await harness.close();
	}
});

test('an Inbox report alert reads the month of a group card already drawn again', async () => {
	const harness = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-alert-reload-' });
	try {
		// The card was drawn before the publisher sent his report.
		await harness.openReport();
		const section = await harness.mounted();
		const card = harness.groupCard();
		assert.equal(section.reloads, 0);

		await harness.openInbox();
		const alert = descendants(harness.inboxContent).find((node) => node.dataset?.clmInboxId === 'notif-report-1');
		click(alert, 'the report alert');
		await waitFor(() => harness.groupCard()?.focused === true, 'the group card to take the focus');
		assert.equal(section.reloads, 1, 'the shown month is read again');
		assert.equal(harness.groupCard(), card, 'the same card, on the month it shows');
		assert.equal(harness.sections().length, 1);
	} finally {
		await harness.close();
	}
});

test('a group overseer\'s own report sent above reads the group card\'s month again', async () => {
	const harness = await openGroupLeaderHarness({
		answer: (route, options) => (route === 'reports' && options.method === 'PUT'
			? jsonResponse(selfReportFixture.overview)
			: undefined),
		temporaryPrefix: 'clm-participant-group-reports-own-report-'
	});
	try {
		await harness.openReport();
		const section = await harness.mounted();
		const october = reportMonth(reportCard(harness.reportContent, 'My field service report'), 'October 2026');
		reportFormIn(october).dispatchEvent({ preventDefault() {}, type: 'submit' });
		await waitFor(() => harness.toastText.textContent === 'Your report for October 2026 sent.', 'his own report to be sent');
		assert.equal(section.reloads, 1, 'his group\'s month is read again');
		assert.ok(harness.groupCard(), 'the group card stays after his own report');
		assert.equal(harness.reportContent.children.at(-1), harness.groupCard());
	} finally {
		await harness.close();
	}
});

test('leaving the Report view before an alert\'s report loads ends the jump to the group card', async () => {
	let releaseReports = null;
	const reportsHeld = new Promise((resolve) => {
		releaseReports = resolve;
	});
	let holdReports = false;
	const harness = await openGroupLeaderHarness({
		answer: async (route, options) => {
			if (route !== 'reports' || options.method !== 'GET' || !holdReports) return undefined;
			holdReports = false;
			await reportsHeld;
			return jsonResponse(selfReportFixture.overview);
		},
		temporaryPrefix: 'clm-participant-group-reports-alert-left-'
	});
	try {
		await harness.openInbox();
		const reportReads = () => harness.state.requests.filter((request) => request.route === 'reports').length;
		const before = reportReads();
		holdReports = true;
		const alert = descendants(harness.inboxContent).find((node) => node.dataset?.clmInboxId === 'notif-report-1');
		click(alert, 'the report alert');
		await waitFor(() => reportReads() > before, 'the report view to ask for the reports');
		// He goes to the Overview before the reports answer.
		harness.openOverview();
		assert.equal(harness.reportContent.hidden, true);
		releaseReports();
		await waitFor(() => harness.toastText.textContent === 'Report form ready.', 'the held reports to arrive');

		// Later he opens the Report view himself: it opens at the top, not on the group card.
		forgetSaid(harness);
		await harness.openReport();
		await harness.mounted();
		assert.ok(harness.groupCard(), 'the group card is drawn');
		assert.notEqual(harness.groupCard().focused, true, 'the group card does not take the focus');
		assert.equal(harness.groupCard().getAttribute('tabindex'), null);
	} finally {
		await harness.close();
	}
});

test('an Inbox report alert reads the alert\'s month, in a card already drawn or one drawn for it', async () => {
	const alertItem = inboxFixture.items.find((item) => item.id === 'notif-report-1');
	const alertPeriod = { year: alertItem.year, month: alertItem.month };
	const drawn = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-alert-month-' });
	try {
		await drawn.openReport();
		const section = await drawn.mounted();
		assert.equal(section.ctx.initialPeriod, null, 'opened from the tab: the latest month due');
		await drawn.openInbox();
		click(descendants(drawn.inboxContent).find((node) => node.dataset?.clmInboxId === 'notif-report-1'), 'the report alert');
		await waitFor(() => section.reloads === 1, 'the month to be read again');
		assert.deepEqual(section.periods, [alertPeriod], 'the alert\'s month');
	} finally {
		await drawn.close();
	}

	const fresh = await openGroupLeaderHarness({ temporaryPrefix: 'clm-participant-group-reports-alert-month-new-' });
	try {
		await fresh.openInbox();
		click(descendants(fresh.inboxContent).find((node) => node.dataset?.clmInboxId === 'notif-report-1'), 'the report alert');
		const section = await fresh.mounted();
		assert.deepEqual(section.ctx.initialPeriod, alertPeriod, 'the card opens on the alert\'s month');
		assert.equal(section.reloads, 0);
	} finally {
		await fresh.close();
	}
});

test('reports sent from the group card for someone shown above read his own report cards again, quietly', async () => {
	// After the send, WordPress has Anele's October report, sent from this device's group card.
	let anelesOctoberSent = false;
	const afterSend = structuredClone(selfReportFixture.overview);
	afterSend.people.find((person) => person.participantId === 'p-anele').reports.find((entry) => entry.month === 10).report = {
		sharedInMinistry: true,
		bibleStudies: 0,
		auxiliaryPioneer: false,
		hours: null,
		remarks: null,
		sentBy: 'you',
		locked: false
	};
	const harness = await openGroupLeaderHarness({
		answer: (route, options) => (route === 'reports' && options.method === 'GET' && anelesOctoberSent
			? jsonResponse(afterSend)
			: undefined),
		temporaryPrefix: 'clm-participant-group-reports-sent-own-'
	});
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		const reportReads = () => harness.state.requests.filter((request) => request.route === 'reports' && request.method === 'GET').length;
		const before = reportReads();
		const card = harness.groupCard();
		harness.message.textContent = 'Sent 1 report for November 2026.';

		// Only publishers who are not on his Report view: nothing to read again.
		ctx.onReportsSent(['p-elsewhere'], { year: 2026, month: 10 });
		await settle();
		assert.equal(reportReads(), before);

		// Unsent typing in his own forms, and a form opened with Send early.
		const ruth = reportCard(harness.reportContent, 'My field service report');
		const ruthOctober = reportMonth(ruth, 'October 2026');
		const studies = descendants(ruthOctober).find((node) => node.id === 'clm-report-p-ruth-2026-10-studies');
		studies.value = '4';
		const ruthNovember = reportMonth(ruth, 'November 2026');
		click(ruthNovember.children.find((node) => node.className === 'clm-report-early'), 'Send early');
		const anele = reportCard(harness.reportContent, 'Report for Anele Moyo');
		const aneleOctober = reportMonth(anele, 'October 2026');
		const aneleNovember = reportMonth(anele, 'November 2026');
		const aneleNovemberForm = reportFormIn(aneleNovember);
		assert.equal(descendants(reportFormIn(aneleOctober)).find((node) => node.type === 'submit').textContent, 'Send report');

		// A family member's report (Anele's October) was among them.
		anelesOctoberSent = true;
		ctx.onReportsSent(['p-elsewhere', 'p-anele'], { year: 2026, month: 10 });
		await waitFor(() => reportReads() === before + 1, 'GET /reports again');
		await settle();
		assert.equal(harness.message.textContent, 'Sent 1 report for November 2026.', 'no message of its own');
		// Only Anele's October is drawn again, and now says it was sent.
		assert.equal(reportMonth(anele, 'October 2026'), aneleOctober);
		assert.equal(descendants(reportFormIn(aneleOctober)).find((node) => node.type === 'submit').textContent, 'Update report');
		assert.deepEqual(helpTexts(aneleOctober), ['Sent by you. You can still correct it.']);
		assert.equal(reportFormIn(aneleNovember), aneleNovemberForm, 'another month of hers is left as it is');
		// What he typed but did not send, and the form he opened early, are as they were.
		assert.equal(reportCard(harness.reportContent, 'My field service report'), ruth);
		assert.equal(descendants(ruthOctober).find((node) => node.id === 'clm-report-p-ruth-2026-10-studies'), studies);
		assert.equal(studies.value, '4');
		assert.equal(reportFormIn(ruthNovember).hidden, false);
		assert.equal(harness.groupCard(), card, 'the group card stays as it is');
		assert.equal(harness.reportContent.children.at(-1), card);
	} finally {
		await harness.close();
	}
});

test('a report sent from the group card takes its row from To do, also when his own cards could not be loaded', async () => {
	let reports = () => undefined;
	const harness = await openGroupLeaderHarness({
		answer: (route, options) => (route === 'reports' && options.method === 'GET' ? reports() : undefined),
		temporaryPrefix: 'clm-participant-group-reports-sent-to-do-'
	});
	const row = () => descendants(harness.overviewContent).find((node) => node.dataset?.clmOverviewControl === 'report');
	try {
		assert.ok(nodeWithText(row(), 'Anele Moyo, not sent yet'));
		reports = () => jsonResponse({ code: 'clm_internal', message: 'No.' }, 500);
		harness.tapReport();
		const { ctx } = await harness.mounted();
		await waitFor(() => harness.toast.className.endsWith('clm-app-notice--error'), 'his own reports to fail');
		assert.equal(reportCard(harness.reportContent, 'My field service report'), undefined);

		const sent = structuredClone(selfReportFixture.overview);
		for (const person of sent.people) for (const entry of person.reports) entry.due = false;
		reports = () => jsonResponse(sent);
		ctx.onReportsSent(['p-anele'], { year: 2026, month: 10 });
		await waitFor(() => row() === undefined, 'the row to go');
	} finally {
		await harness.close();
	}
});

test('reports sent from the group card draw every card again when his own months have changed meanwhile', async () => {
	let monthMoved = false;
	const later = structuredClone(selfReportFixture.overview);
	for (const person of later.people) person.reports = person.reports.filter((entry) => entry.month === 11);
	const harness = await openGroupLeaderHarness({
		answer: (route, options) => (route === 'reports' && options.method === 'GET' && monthMoved ? jsonResponse(later) : undefined),
		temporaryPrefix: 'clm-participant-group-reports-sent-own-moved-'
	});
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		const ruth = reportCard(harness.reportContent, 'My field service report');
		monthMoved = true;
		ctx.onReportsSent(['p-anele'], { year: 2026, month: 11 });
		await waitFor(() => reportCard(harness.reportContent, 'My field service report') !== ruth, 'the cards to be drawn again');
		assert.equal(reportMonth(reportCard(harness.reportContent, 'My field service report'), 'October 2026'), undefined);
		assert.ok(harness.groupCard());
	} finally {
		await harness.close();
	}
});

test('a Report view whose GET /reports finds the connection ended clears the group card with every view', async () => {
	let ended = false;
	const harness = await openGroupLeaderHarness({
		answer: (route) => (ended && (route === 'reports' || route === 'token/refresh') ? authFailedResponse() : undefined),
		temporaryPrefix: 'clm-participant-group-reports-report-ended-'
	});
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		assert.ok(harness.groupCard());
		ended = true;
		// He goes to the Overview (nothing is asked) and back to Report, which reads his reports.
		harness.openOverview();
		harness.tapReport();
		await waitFor(() => harness.groupCard() === undefined && harness.reportContent.children.length === 0, 'the views cleared');
		assert.equal(ctx.canRead(), false);
		assert.equal(harness.overviewContent.children.length, 0);
	} finally {
		await harness.close();
	}
});

test('his own report sent when the connection has ended clears the group card with every view', async () => {
	let ended = false;
	const harness = await openGroupLeaderHarness({
		answer: (route, options) => (ended && ((route === 'reports' && options.method === 'PUT') || route === 'token/refresh')
			? authFailedResponse()
			: undefined),
		temporaryPrefix: 'clm-participant-group-reports-own-ended-'
	});
	try {
		await harness.openReport();
		const { ctx } = await harness.mounted();
		ended = true;
		const october = reportMonth(reportCard(harness.reportContent, 'My field service report'), 'October 2026');
		reportFormIn(october).dispatchEvent({ preventDefault() {}, type: 'submit' });
		await waitFor(() => harness.groupCard() === undefined && harness.reportContent.children.length === 0, 'the views cleared');
		assert.equal(ctx.canRead(), false);
		assert.equal(harness.overviewContent.children.length, 0);
	} finally {
		await harness.close();
	}
});

// --- "Turn on notifications" on the Overview (plugin 0.1.226) ---

const OFFER_KEY = 'clm-app-notification-offer-dismissed';
const OFFER_TURNED_ON = 'Notifications are on for this device. You can choose which alerts you get in Settings.';
const OFFER_BLOCKED = 'Notifications are blocked for this app. Re-enable them in your device Settings app under Notifications.';
const OFFER_PAUSE_MS = 7 * 24 * 60 * 60 * 1000;

/** Moves the app's clock (Date.now) ahead by `ms` until the returned function puts it back. */
function clockAhead(ms) {
	const realNow = Date.now;
	Date.now = () => realNow() + ms;
	return () => {
		Date.now = realNow;
	};
}

/** The time kept for Not now: milliseconds, within [from, to]. */
function assertRestStartedBetween(value, from, to) {
	assert.match(String(value), /^\d+$/, 'a time, not a yes/no');
	assert.ok(Number(value) >= from && Number(value) <= to, `${value} is between ${from} and ${to}`);
}

/**
 * A Home Screen app with Web Push. `browser.permission` is what the device allows, `browser.asked`
 * counts the device's questions, `server` is what WordPress holds. With `pairInPage` the page
 * starts unpaired and is paired with a code, so the connection is made in this page.
 */
async function openOfferHarness({
	permission = 'default',
	requestAnswer = 'granted',
	serverSubscribed = false,
	browserSubscribed = false,
	subscribeError = null,
	pairInPage = false,
	supported = true,
	// False: an installed browser app on a computer or Android (no navigator.standalone).
	appleDevice = true,
	localStorage = offlineMemoryStorage(),
	sharedIndexedDb = null,
	temporaryPrefix
}) {
	const serverKey = pushServerKey(7);
	const browser = { permission, requestAnswer, asked: 0, subscription: null, subscribed: [], unsubscribed: 0, subscribeError };
	const makeSubscription = (keyBytes, index) => {
		const endpoint = `https://web.push.apple.com/offer-${index}`;
		const subscription = {
			endpoint,
			options: { applicationServerKey: Uint8Array.from(keyBytes).buffer },
			toJSON: () => ({ endpoint, keys: { p256dh: 'p'.repeat(87), auth: 'a'.repeat(22) } }),
			async unsubscribe() {
				browser.unsubscribed += 1;
				if (browser.subscription === subscription) browser.subscription = null;
				return true;
			}
		};
		return subscription;
	};
	if (browserSubscribed) browser.subscription = makeSubscription(serverKey, 0);
	const registration = {
		getNotifications: async () => {
			if (!browser.shown) throw new Error('This browser does not tell.');
			return browser.shown;
		},
		pushManager: {
			getSubscription: async () => browser.subscription,
			async subscribe(options) {
				if (browser.subscribeError) throw browser.subscribeError;
				browser.subscribed.push(options);
				browser.subscription = makeSubscription(new Uint8Array(options.applicationServerKey), browser.subscribed.length);
				return browser.subscription;
			}
		}
	};
	// `holdNextStatus`: a promise the next status read waits for, answering what WordPress held
	// when it was asked (a slow answer); `statusHeld` says it has been asked.
	const server = { subscribed: serverSubscribed, puts: [], deletes: 0, offline: false, holdNextStatus: null, statusHeld: false };
	const refreshButton = new TestButtonElement();
	const settingsContent = new TestElement();
	settingsContent.hidden = true;
	const title = new TestElement();
	const settingsNav = new TestButtonElement();
	settingsNav.dataset = { clmView: 'settings' };
	settingsNav.classList = { toggle() {} };
	const overviewNav = new TestButtonElement();
	overviewNav.dataset = { clmView: 'overview' };
	overviewNav.classList = { toggle() {} };
	const session = { ...pairingSession(), deviceId: 'new-device' };
	const harness = await openStoredConnectionHarness({
		initialRecord: pairInPage ? undefined : await validConnectedRecord(),
		sharedIndexedDb,
		extraElements: [['#clm-refresh', refreshButton], ['#clm-settings-content', settingsContent], ['#clm-participant-title', title]],
		viewButtons: [overviewNav, settingsNav],
		navigatorExtras: {
			...(appleDevice ? {} : { standalone: undefined }),
			serviceWorker: { ready: Promise.resolve(registration), register: async () => registration }
		},
		windowExtras: {
			localStorage,
			...(supported
				? {
					Notification: {
						get permission() {
							return browser.permission;
						},
						async requestPermission() {
							browser.asked += 1;
							browser.permission = browser.requestAnswer;
							return browser.requestAnswer;
						}
					},
					PushManager: function PushManager() {}
				}
				: {})
		},
		fetchImpl: async (url, options) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/pair')) return jsonResponse(session, 201);
			if (pathname.endsWith('/disconnect')) return jsonResponse({ success: true });
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/assignments')) {
				if (server.offline) throw new TypeError('Failed to fetch');
				return jsonResponse(overviewResponse([]));
			}
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/inbox')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/web-push/subscription')) {
				if (options.method === 'PUT') {
					server.puts.push(JSON.parse(options.body));
					server.subscribed = true;
				} else if (options.method === 'DELETE') {
					server.deletes += 1;
					server.subscribed = false;
					return jsonResponse({ deleted: true });
				}
				const subscribed = server.subscribed;
				if (server.holdNextStatus) {
					const gate = server.holdNextStatus;
					server.holdNextStatus = null;
					server.statusHeld = true;
					await gate;
				}
				return jsonResponse({
					vapidPublicKey: Buffer.from(serverKey).toString('base64url'),
					subscribed,
					notifyMessages: true,
					notifyAssignments: true,
					notifyInbox: true
				});
			}
			throw new Error(`Unexpected participant web request: ${options.method} ${pathname}`);
		},
		ready: ({ message, subtitle }) => pairInPage
			? message.textContent.includes('connection code from your administrator')
			: subtitle.textContent.includes('Updated'),
		readyDescription: pairInPage ? 'the pairing form' : 'the overview to load',
		temporaryPrefix
	});
	if (pairInPage) {
		harness.input.value = pairingCode;
		harness.form.dispatchEvent({ preventDefault() {}, type: 'submit' });
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the new connection to load');
	}
	const offerCard = () => harness.overviewContent.children.find((node) => node.dataset?.clmNotificationOffer === '1' && !node.hidden);
	const offerButton = (name) => descendants(offerCard() ?? new TestElement()).find((node) => node.dataset?.[name] === '1');
	const settingsControl = (name) => descendants(settingsContent).find((node) => node.dataset?.[name] === '1');
	return { ...harness, browser, server, localStorage, refreshButton, settingsContent, settingsNav, overviewNav, title, offerCard, offerButton, settingsControl, settle };
}

test('a connected Home Screen app that has not been asked offers notifications under the Overview\'s header, and asks only on a tap', async () => {
	const harness = await openOfferHarness({ temporaryPrefix: 'clm-participant-offer-shown-' });
	try {
		await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
		const card = harness.offerCard();
		assert.equal(harness.overviewContent.children[0].className, 'clm-hero');
		assert.equal(harness.overviewContent.children[1], card, 'the card comes right after the header');
		const heading = descendants(card).find((node) => node.className === 'clm-section-title');
		assert.equal(heading.textContent, 'Notifications');
		assert.equal(card.getAttribute('aria-labelledby'), heading.id);
		const turnOn = harness.offerButton('clmNotificationOfferEnable');
		const notNow = harness.offerButton('clmNotificationOfferLater');
		assert.equal(turnOn.textContent, 'Turn on notifications');
		assert.equal(turnOn.type, 'button');
		assert.equal(notNow.textContent, 'Not now');
		assert.equal(notNow.type, 'button');
		// It appears without taking the focus, and nothing was asked or sent for it.
		assert.equal(descendants(card).some((node) => node.focused), false);
		assert.equal(harness.message.focused, false);
		assert.equal(harness.browser.asked, 0);
		assert.deepEqual(harness.server.puts, []);
		// A refresh of the Overview keeps it there.
		forgetSaid(harness);
		harness.refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.subtitle.textContent.includes('Updated') && harness.overviewContent.children[1] === card, 'the refreshed Overview');

		click(turnOn, 'Turn on notifications');
		// Asked inside the tap itself, before anything was awaited, as iOS requires.
		assert.equal(harness.browser.asked, 1, 'the question is asked synchronously from the tap');
		await waitFor(() => harness.server.puts.length === 1, 'the subscription to reach WordPress');
		assert.equal(harness.browser.asked, 1, 'the tap asks the device once');
		assert.deepEqual(
			{ notifyMessages: harness.server.puts[0].notifyMessages, notifyAssignments: harness.server.puts[0].notifyAssignments, notifyInbox: harness.server.puts[0].notifyInbox },
			{ notifyMessages: true, notifyAssignments: true, notifyInbox: true }
		);
		await waitFor(() => harness.toastText.textContent === OFFER_TURNED_ON, 'the turned-on message');
		assert.equal(harness.offerCard(), undefined, 'the card goes');
		assert.equal(harness.title.focused, true, 'the focus goes to the page\'s title, not to the top of the page');
		assert.equal(harness.toast.focused, false, 'a note with the focus would never go away by itself');
		assert.equal(harness.localStorage.getItem(OFFER_KEY), null);

		// Settings now says they are on.
		harness.settingsNav.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.settingsControl('clmPushDisable'), 'the Notifications card saying on');
		assert.equal(harness.settingsControl('clmPushMessages').checked, true);
		assert.equal(harness.settingsControl('clmPushAssignments').checked, true);
		assert.equal(harness.settingsControl('clmPushInbox').checked, true);
	} finally {
		await harness.close();
	}
});

test('Not now rests the card on this device until it is disconnected', async () => {
	const localStorage = offlineMemoryStorage();
	const first = await openOfferHarness({ localStorage, temporaryPrefix: 'clm-participant-offer-not-now-' });
	try {
		await waitFor(() => first.offerCard(), 'the Turn on notifications card');
		const before = Date.now();
		click(first.offerButton('clmNotificationOfferLater'), 'Not now');
		assert.equal(first.offerCard(), undefined, 'the card goes');
		assertRestStartedBetween(localStorage.getItem(OFFER_KEY), before, Date.now());
		assert.equal(first.toastText.textContent, 'You can turn on notifications later in Settings.');
		assert.equal(first.title.focused, true);
		assert.equal(first.toast.focused, false, 'a note with the focus would never go away by itself');
		assert.equal(first.browser.asked, 0);
		assert.deepEqual(first.server.puts, []);
	} finally {
		await first.close();
	}

	const second = await openOfferHarness({ localStorage, temporaryPrefix: 'clm-participant-offer-not-now-again-' });
	try {
		await second.settle();
		assert.equal(second.offerCard(), undefined, 'not offered again on the next start within 7 days');
		assert.equal(second.browser.asked, 0);

		let closed = 0;
		second.browser.shown = [{ close: () => { closed += 1; } }];
		second.disconnectButton.dispatchEvent({ type: 'click' });
		second.confirmDialog('Disconnect');
		await waitFor(() => second.message.textContent === 'This web app has been disconnected.', 'the disconnect');
		assert.equal(closed, 1, 'an alert that names a part is not left for whoever gets the device next');
		assert.equal(localStorage.getItem(OFFER_KEY), null, 'a new connection asks again');
	} finally {
		await second.close();
	}
});

test('a new connection made here asks again after Not now', async () => {
	const localStorage = offlineMemoryStorage({ [OFFER_KEY]: '1' });
	const harness = await openOfferHarness({ localStorage, pairInPage: true, temporaryPrefix: 'clm-participant-offer-new-connection-' });
	try {
		await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
		assert.equal(localStorage.getItem(OFFER_KEY), null);
		assert.equal(harness.browser.asked, 0);
	} finally {
		await harness.close();
	}
});

test('no card where it could do nothing: no Web Push, or subscribed already', async (t) => {
	for (const [name, options] of [
		['a browser without Web Push', { supported: false }],
		['allowed and subscribed already', { permission: 'granted', serverSubscribed: true, browserSubscribed: true }]
	]) {
		await t.test(name, async () => {
			const harness = await openOfferHarness({ ...options, temporaryPrefix: 'clm-participant-offer-none-' });
			try {
				await harness.settle();
				assert.equal(harness.offerCard(), undefined);
				assert.equal(harness.browser.asked, 0);
				assert.deepEqual(harness.server.puts, []);
			} finally {
				await harness.close();
			}
		});
	}
});

test('a refusal on the card shows why, and Settings stays the place to try again', async (t) => {
	for (const [answer, text] of [
		['denied', OFFER_BLOCKED],
		['default', 'Notifications were not allowed. You can turn them on later in Settings.']
	]) {
		await t.test(answer, async () => {
			const harness = await openOfferHarness({ requestAnswer: answer, temporaryPrefix: `clm-participant-offer-refused-${answer}-` });
			try {
				await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
				const before = Date.now();
				click(harness.offerButton('clmNotificationOfferEnable'), 'Turn on notifications');
				// Asked inside the tap itself, before anything was awaited, as iOS requires.
				assert.equal(harness.browser.asked, 1, 'the question is asked synchronously from the tap');
				await waitFor(() => harness.toastText.textContent === text, 'the refusal');
				assert.equal(harness.toast.getAttribute('role'), 'alert');
				assert.equal(harness.toastDismiss.hidden, false);
				assert.equal(harness.toast.focused, true);
				assert.equal(harness.offerCard(), undefined);
				assert.deepEqual(harness.server.puts, []);
				if (answer === 'denied') {
					// Don't Allow rests the card for 7 days, as Not now does.
					assertRestStartedBetween(harness.localStorage.getItem(OFFER_KEY), before, Date.now());
				} else {
					assert.equal(harness.localStorage.getItem(OFFER_KEY), null, 'a question closed without an answer starts no rest');
				}
				harness.settingsNav.dispatchEvent({ type: 'click' });
				if (answer === 'denied') {
					assert.ok(nodeWithText(harness.settingsContent, OFFER_BLOCKED), 'Settings says how to allow notifications');
				} else {
					await waitFor(() => harness.settingsControl('clmPushEnable'), 'Enable notifications in Settings');
				}
			} finally {
				await harness.close();
			}
		});
	}
});

test('a device that allows notifications but is not subscribed gets the card, never a question', async () => {
	const harness = await openOfferHarness({ permission: 'granted', temporaryPrefix: 'clm-participant-offer-granted-' });
	try {
		await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
		assert.equal(harness.browser.asked, 0);
		assert.deepEqual(harness.server.puts, [], 'a connection not made in this page is not subscribed unasked');
		click(harness.offerButton('clmNotificationOfferEnable'), 'Turn on notifications');
		await waitFor(() => harness.server.puts.length === 1, 'the subscription to reach WordPress');
		assert.equal(harness.browser.asked, 0, 'an allowed device is not asked again');
		assert.equal(harness.server.puts[0].notifyInbox, true);
	} finally {
		await harness.close();
	}
});

test('a connection made here on a device that allows notifications is subscribed once with every kind on, with no card and no question', async () => {
	const harness = await openOfferHarness({ permission: 'granted', pairInPage: true, temporaryPrefix: 'clm-participant-offer-auto-' });
	try {
		await waitFor(() => harness.server.puts.length === 1, 'the subscription to reach WordPress');
		const [put] = harness.server.puts;
		assert.deepEqual(
			{ notifyMessages: put.notifyMessages, notifyAssignments: put.notifyAssignments, notifyInbox: put.notifyInbox },
			{ notifyMessages: true, notifyAssignments: true, notifyInbox: true }
		);
		assert.equal(harness.browser.asked, 0);
		assert.equal(harness.browser.subscribed.length, 1);
		await harness.settle();
		assert.equal(harness.offerCard(), undefined);

		// Once: a refresh sends nothing more.
		forgetSaid(harness);
		harness.refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the refresh');
		await harness.settle();
		assert.equal(harness.server.puts.length, 1);
		assert.equal(harness.browser.subscribed.length, 1);
	} finally {
		await harness.close();
	}
});

test('when the browser will not subscribe without a tap, the new connection gets the card instead', async () => {
	const harness = await openOfferHarness({
		permission: 'granted',
		pairInPage: true,
		subscribeError: Object.assign(new Error('The request is not allowed.'), { name: 'NotAllowedError' }),
		temporaryPrefix: 'clm-participant-offer-auto-refused-'
	});
	try {
		await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
		assert.equal(harness.browser.asked, 0);
		assert.deepEqual(harness.server.puts, []);
		assert.ok(harness.subtitle.textContent.includes('Updated'), 'no error is shown for it');
	} finally {
		await harness.close();
	}
});

test('the saved copy never shows the card', async () => {
	const harness = await openOfferHarness({ temporaryPrefix: 'clm-participant-offer-offline-' });
	try {
		await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
		await waitFor(
			() => harness.indexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments'),
			'the saved copy'
		);
		harness.server.offline = true;
		harness.refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.toastText.textContent === 'Offline — showing saved copy.', 'the saved copy');
		assert.ok(harness.overviewContent.children[0].children[0].className.includes('clm-offline-banner--hero'));
		assert.equal(harness.overviewContent.children.some((node) => node.dataset?.clmNotificationOffer === '1'), false);
	} finally {
		await harness.close();
	}
});

test('turning them on in Settings takes the card away, and turning them off there rests the card for 7 days', async () => {
	const localStorage = offlineMemoryStorage();
	const harness = await openOfferHarness({ localStorage, temporaryPrefix: 'clm-participant-offer-settings-' });
	try {
		await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
		harness.settingsNav.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.settingsControl('clmPushEnable'), 'Enable notifications in Settings');
		click(harness.settingsControl('clmPushEnable'), 'Enable notifications');
		await waitFor(() => harness.settingsControl('clmPushDisable'), 'notifications on');
		assert.equal(harness.offerCard(), undefined, 'the Overview no longer offers them');

		const before = Date.now();
		click(harness.settingsControl('clmPushDisable'), 'Turn off notifications');
		await waitFor(() => harness.settingsControl('clmPushEnable'), 'notifications off');
		assertRestStartedBetween(localStorage.getItem(OFFER_KEY), before, Date.now());
	} finally {
		await harness.close();
	}

	const again = await openOfferHarness({ localStorage, permission: 'granted', temporaryPrefix: 'clm-participant-offer-turned-off-' });
	try {
		await again.settle();
		assert.equal(again.offerCard(), undefined);
		assert.deepEqual(again.server.puts, []);
		assert.equal(again.browser.asked, 0);
	} finally {
		await again.close();
	}

	// A week later the card is back (asked again, never subscribed unasked).
	const restoreClock = clockAhead(OFFER_PAUSE_MS + 60_000);
	try {
		const weekLater = await openOfferHarness({ localStorage, permission: 'granted', temporaryPrefix: 'clm-participant-offer-turned-off-later-' });
		try {
			await waitFor(() => weekLater.offerCard(), 'the Turn on notifications card');
			assert.equal(weekLater.offerCard().dataset.clmNotificationOfferKind, 'offer');
			assert.deepEqual(weekLater.server.puts, []);
			assert.equal(weekLater.browser.asked, 0);
		} finally {
			await weekLater.close();
		}
	} finally {
		restoreClock();
	}
});

test('every open of an existing connection that is not subscribed offers notifications again, and Not now rests the card for 7 days', async () => {
	const localStorage = offlineMemoryStorage();
	// Opened and left alone: offered again on the next open.
	for (const prefix of ['clm-participant-offer-every-open-1-', 'clm-participant-offer-every-open-2-']) {
		const harness = await openOfferHarness({ localStorage, temporaryPrefix: prefix });
		try {
			await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
			assert.equal(harness.browser.asked, 0);
		} finally {
			await harness.close();
		}
	}

	const tapped = await openOfferHarness({ localStorage, temporaryPrefix: 'clm-participant-offer-rest-' });
	try {
		await waitFor(() => tapped.offerCard(), 'the Turn on notifications card');
		click(tapped.offerButton('clmNotificationOfferLater'), 'Not now');
	} finally {
		await tapped.close();
	}

	for (const [ahead, shown] of [
		[6 * 24 * 60 * 60 * 1000, false],
		[OFFER_PAUSE_MS - 60_000, false],
		[OFFER_PAUSE_MS + 60_000, true]
	]) {
		const restoreClock = clockAhead(ahead);
		try {
			const harness = await openOfferHarness({ localStorage, temporaryPrefix: 'clm-participant-offer-rest-later-' });
			try {
				if (shown) {
					await waitFor(() => harness.offerCard(), 'the card after 7 days');
				} else {
					await harness.settle();
					assert.equal(harness.offerCard(), undefined, `resting ${ahead} ms after Not now`);
				}
				assert.equal(harness.browser.asked, 0);
			} finally {
				await harness.close();
			}
		} finally {
			restoreClock();
		}
	}
});

test('the 7 days ending while the app stays open show the card when it comes back to the front', async () => {
	const localStorage = offlineMemoryStorage({ [OFFER_KEY]: String(Date.now()) });
	const harness = await openOfferHarness({ localStorage, temporaryPrefix: 'clm-participant-offer-rest-ends-open-' });
	let restoreClock = () => {};
	try {
		await harness.settle();
		assert.equal(harness.offerCard(), undefined);
		restoreClock = clockAhead(OFFER_PAUSE_MS + 60_000);
		harness.leaveAndComeBack();
		await waitFor(() => harness.offerCard(), 'the card once the 7 days are over');
		assert.equal(harness.browser.asked, 0);
	} finally {
		restoreClock();
		await harness.close();
	}
});

test('a kept value that is not a time counts as Not now tapped when it is read, and rests the card 7 days from then', async () => {
	const localStorage = offlineMemoryStorage({ [OFFER_KEY]: '1' });
	const before = Date.now();
	const harness = await openOfferHarness({ localStorage, temporaryPrefix: 'clm-participant-offer-migrate-' });
	try {
		await harness.settle();
		assert.equal(harness.offerCard(), undefined, 'not offered at once');
		assertRestStartedBetween(localStorage.getItem(OFFER_KEY), before, Date.now());
		assert.equal(harness.browser.asked, 0);
	} finally {
		await harness.close();
	}

	const restoreClock = clockAhead(OFFER_PAUSE_MS + 60_000);
	try {
		const later = await openOfferHarness({ localStorage, temporaryPrefix: 'clm-participant-offer-migrate-later-' });
		try {
			await waitFor(() => later.offerCard(), 'the card 7 days after the migration');
		} finally {
			await later.close();
		}
	} finally {
		restoreClock();
	}
});

test('blocked notifications get a card saying how to allow them in the Settings app, which never asks the device', async () => {
	const localStorage = offlineMemoryStorage();
	const harness = await openOfferHarness({ localStorage, permission: 'denied', temporaryPrefix: 'clm-participant-offer-blocked-' });
	try {
		await waitFor(() => harness.offerCard(), 'the blocked card');
		const card = harness.offerCard();
		assert.equal(card.dataset.clmNotificationOfferKind, 'blocked');
		assert.equal(harness.overviewContent.children[1], card, 'in the same place, under the header');
		const texts = descendants(card).map((node) => node.textContent);
		assert.ok(texts.some((text) => text.startsWith('Notifications are blocked for this app')), 'says they are blocked');
		assert.ok(texts.includes('Open the Settings app on this iPhone or iPad.'));
		assert.ok(texts.includes('Tap Notifications, then Cong. Assistant (or the name you gave this app on your Home Screen).'));
		assert.ok(texts.includes('Turn on Allow Notifications.'));
		assert.ok(texts.some((text) => text.startsWith('Come back to this app')));
		assert.equal(harness.offerButton('clmNotificationOfferEnable'), undefined, 'nothing on it asks the device');
		assert.equal(descendants(card).some((node) => node.focused), false);
		assert.equal(harness.message.focused, false);
		assert.equal(harness.browser.asked, 0);
		assert.deepEqual(harness.server.puts, []);

		const before = Date.now();
		click(harness.offerButton('clmNotificationOfferLater'), 'Not now');
		assert.equal(harness.offerCard(), undefined);
		assertRestStartedBetween(localStorage.getItem(OFFER_KEY), before, Date.now());
		assert.equal(harness.toastText.textContent, 'You can allow notifications later in the Settings app on this device.');
		assert.equal(harness.title.focused, true);
		assert.equal(harness.toast.focused, false);
		assert.equal(harness.browser.asked, 0);
	} finally {
		await harness.close();
	}

	const again = await openOfferHarness({ localStorage, permission: 'denied', temporaryPrefix: 'clm-participant-offer-blocked-again-' });
	try {
		await again.settle();
		assert.equal(again.offerCard(), undefined, 'Not now rests the blocked card too');
	} finally {
		await again.close();
	}
});

test('on a computer or Android, the blocked card gives the browser\'s steps, not the iPhone\'s', async () => {
	const localStorage = offlineMemoryStorage();
	const harness = await openOfferHarness({ localStorage, permission: 'denied', appleDevice: false, temporaryPrefix: 'clm-participant-offer-blocked-browser-' });
	try {
		await waitFor(() => harness.offerCard(), 'the blocked card');
		const card = harness.offerCard();
		assert.equal(card.dataset.clmNotificationOfferKind, 'blocked');
		const texts = descendants(card).map((node) => node.textContent);
		assert.ok(texts.includes('Open this browser’s settings for this site (Site settings, or Permissions).'));
		assert.ok(texts.includes('Set Notifications to Allow.'));
		assert.ok(texts.includes('Come back to this app and tap Turn on notifications.'));
		assert.equal(texts.some((text) => text.includes('iPhone or iPad')), false, 'no iPhone or iPad steps');

		// Settings says where to allow them too.
		harness.settingsNav.dispatchEvent({ type: 'click' });
		assert.ok(nodeWithText(harness.settingsContent, 'Notifications are blocked for this app. Allow them for this site in your browser’s settings.'));
		harness.overviewNav.dispatchEvent({ type: 'click' });

		click(harness.offerButton('clmNotificationOfferLater'), 'Not now');
		assert.equal(harness.toastText.textContent, 'You can allow notifications later in this browser’s settings for this site.');
		assert.notEqual(localStorage.getItem(OFFER_KEY), null);
	} finally {
		await harness.close();
	}
});

test('"Don\'t Allow" answered from Settings rests the card for 7 days, as from the card', async () => {
	const localStorage = offlineMemoryStorage();
	const harness = await openOfferHarness({ localStorage, requestAnswer: 'denied', temporaryPrefix: 'clm-participant-offer-settings-deny-' });
	try {
		await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
		harness.settingsNav.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.settingsControl('clmPushEnable'), 'Enable notifications in Settings');
		const before = Date.now();
		click(harness.settingsControl('clmPushEnable'), 'Enable notifications');
		await waitFor(() => harness.toastText.textContent === OFFER_BLOCKED, 'the refusal');
		assertRestStartedBetween(localStorage.getItem(OFFER_KEY), before, Date.now());
		assert.equal(harness.offerCard(), undefined, 'the Overview\'s card goes');

		// Back on the Overview, refreshed: no card (not the blocked one either).
		harness.overviewNav.dispatchEvent({ type: 'click' });
		forgetSaid(harness);
		harness.refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the refreshed Overview');
		await harness.settle();
		assert.equal(harness.offerCard(), undefined);
	} finally {
		await harness.close();
	}

	const again = await openOfferHarness({ localStorage, permission: 'denied', temporaryPrefix: 'clm-participant-offer-settings-deny-again-' });
	try {
		await again.settle();
		assert.equal(again.offerCard(), undefined, 'the next open shows no card');
	} finally {
		await again.close();
	}
});

test('Not now or Turn on tapped while a look on coming back is waiting for WordPress keeps the card away', async (t) => {
	for (const answer of ['Not now', 'Turn on notifications']) {
		await t.test(answer, async () => {
			const harness = await openOfferHarness({ permission: 'granted', temporaryPrefix: 'clm-participant-offer-race-' });
			try {
				await waitFor(() => harness.offerCard(), 'the Turn on notifications card');
				let release = () => {};
				harness.server.holdNextStatus = new Promise((resolve) => {
					release = resolve;
				});
				// Back in front with the card on screen: the page asks WordPress again, slowly.
				harness.leaveAndComeBack();
				await waitFor(() => harness.server.statusHeld, 'the look to ask WordPress');
				if (answer === 'Not now') {
					click(harness.offerButton('clmNotificationOfferLater'), 'Not now');
					assert.equal(harness.toastText.textContent, 'You can turn on notifications later in Settings.');
				} else {
					click(harness.offerButton('clmNotificationOfferEnable'), 'Turn on notifications');
					await waitFor(() => harness.toastText.textContent === OFFER_TURNED_ON, 'the turned-on message');
				}
				assert.equal(harness.offerCard(), undefined, 'the card goes');
				// WordPress answers what it held before the tap ("not subscribed").
				release();
				await harness.settle();
				assert.equal(harness.offerCard(), undefined, 'the out-of-date answer does not bring the card back');
				assert.equal(harness.server.puts.length, answer === 'Not now' ? 0 : 1);
				assert.equal(harness.browser.asked, 0);
			} finally {
				await harness.close();
			}
		});
	}
});

test('back from the Settings app with notifications allowed, the blocked card becomes the one-tap card', async () => {
	const harness = await openOfferHarness({ permission: 'denied', temporaryPrefix: 'clm-participant-offer-blocked-allowed-' });
	try {
		await waitFor(() => harness.offerCard()?.dataset.clmNotificationOfferKind === 'blocked', 'the blocked card');
		// Still blocked when it comes back: the same card stays.
		const blocked = harness.offerCard();
		harness.leaveAndComeBack();
		await harness.settle();
		assert.equal(harness.offerCard(), blocked);

		harness.leaveAndComeBack(() => {
			harness.browser.permission = 'granted';
		});
		await waitFor(() => harness.offerCard()?.dataset.clmNotificationOfferKind === 'offer', 'the Turn on notifications card');
		assert.equal(harness.overviewContent.children[1], harness.offerCard());
		assert.equal(harness.browser.asked, 0, 'coming back asks nothing');
		assert.deepEqual(harness.server.puts, [], 'nor subscribes unasked');

		click(harness.offerButton('clmNotificationOfferEnable'), 'Turn on notifications');
		await waitFor(() => harness.server.puts.length === 1, 'the subscription to reach WordPress');
		assert.equal(harness.browser.asked, 0, 'allowed already, so not asked again');
		await waitFor(() => harness.toastText.textContent === OFFER_TURNED_ON, 'the turned-on message');
		assert.equal(harness.offerCard(), undefined);

		// Subscribed now: coming back again shows nothing.
		harness.leaveAndComeBack();
		await harness.settle();
		assert.equal(harness.offerCard(), undefined);
		assert.equal(harness.server.puts.length, 1);
	} finally {
		await harness.close();
	}
});

test('More offers Away dates, and the Overview Can\'t do this part? / Withdraw, when online', async () => {
	const connectedPanel = new TestElement();
	const awayDates = morePage('away-dates');
	const requests = [];
	let notices = [];
	const itemId = 'meeting:part-self-1';
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['#clm-connected-panel', connectedPanel], ...awayDates.elements.extraElements],
		viewButtons: awayDates.elements.viewButtons,
		fetchImpl: async (url, options = {}) => {
			const pathname = new URL(String(url)).pathname;
			const body = options.body ? JSON.parse(String(options.body)) : null;
			requests.push({ pathname, method: options.method || 'GET', body });
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/inbox')) return jsonResponse({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (pathname.endsWith('/assignments')) {
				return jsonResponse({
					from: '2030-01-05',
					to: '2030-04-30',
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-07T08:30:00+02:00',
						from: '2030-01-05',
						to: '2030-04-30',
						today: '2030-01-07',
						weekStart: '2030-01-07',
						weekEnd: '2030-01-13',
						timezone: 'Africa/Johannesburg',
						revision: 'b'.repeat(64),
						items: [{
							id: itemId,
							occurrenceDate: '2030-01-10',
							type: 'meeting_part',
							title: 'Bible reading',
							role: 'reader',
							roleLabel: 'Reader',
							status: 'active',
							contextLabel: null,
							previousDate: null,
							rescheduled: false,
							circuitVisit: false,
							bucket: 'thisWeek',
							revision: 'b'.repeat(64),
						}],
					},
					selfService: {
						today: '2030-01-07',
						awayDates: true,
						noticeMinDays: 3,
						reasonMaxLength: 200,
						noticeTargets: { [itemId]: { until: '2030-01-07' } },
						notices,
					},
				});
			}
			if (pathname.endsWith('/away-dates')) {
				return jsonResponse({ today: '2030-01-07', latestStart: '2032-01-07', maxLengthDays: 366, noteMaxLength: 200, canAdd: true, periods: [] });
			}
			if (pathname.endsWith('/assignment-notices')) {
				notices = [{ id: 'p-notice-1', target: itemId, date: '2030-01-10', status: 'sent', sentAt: '2030-01-07T09:00:00Z', withdrawUntil: '2030-01-10' }];
				return jsonResponse({ notices });
			}
			if (pathname.endsWith('/assignment-notices/p-notice-1/withdraw')) {
				notices = [];
				return jsonResponse({ notices });
			}
			throw new Error(`Unexpected request: ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'participant overview with self-service',
		temporaryPrefix: 'clm-participant-self-service-'
	});
	try {
		awayDates.open();
		assert.equal(awayDates.moreContent.hidden, false, 'over More, which stays');
		await waitFor(() => requests.some((r) => r.pathname.endsWith('/away-dates')), 'away-dates GET requested');
		await waitFor(() => descendants(connectedPanel).some((n) => n.textContent === 'Close'), 'participant away dialog rendered');
		click(descendants(connectedPanel).find((n) => n.textContent === 'Close'), 'Close');

		const cantDoBtn = descendants(harness.overviewContent).find((n) => n.textContent === 'Can’t do this part?');
		assert.ok(cantDoBtn, 'Can\'t do this part? button rendered');
		click(cantDoBtn, 'Can’t do this part?');
		await waitFor(() => descendants(connectedPanel).some((n) => n.textContent === 'Tell the scheduler'), 'participant notice dialog opened');
		const form = descendants(connectedPanel).find((n) => n.className === 'clm-app-form');
		form.dispatchEvent({ type: 'submit', preventDefault() {} });
		await waitFor(() => descendants(harness.overviewContent).some((n) => n.textContent === 'I can do it after all'), 'withdraw button shown');
		assert.ok(heroTexts(harness.overviewContent).includes('Notice sent to scheduler.'));

		click(descendants(harness.overviewContent).find((n) => n.textContent === 'I can do it after all'), 'I can do it after all');
		harness.confirmDialog('Withdraw notice');
		await waitFor(() => requests.some((r) => r.pathname.endsWith('/assignment-notices/p-notice-1/withdraw')), 'withdraw requested');
		await waitFor(() => descendants(harness.overviewContent).some((n) => n.textContent === 'Can’t do this part?'), 'notice removed from card');
	} finally {
		await harness.close();
	}
});

test('More views and saves Family emergency info when online', async () => {
	const connectedPanel = new TestElement();
	const emergencyInfo = morePage('emergency-info');
	const emergencyFixture = JSON.parse(readFileSync(
		new URL('../../../contracts/fixtures/mobile-self-emergency-info-v1.json', import.meta.url),
		'utf8'
	));
	let emergencyState = structuredClone(emergencyFixture.response);
	const requests = [];
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['#clm-connected-panel', connectedPanel],
			...emergencyInfo.elements.extraElements,
		],
		viewButtons: emergencyInfo.elements.viewButtons,
		fetchImpl: async (url, options = {}) => {
			const pathname = new URL(String(url)).pathname;
			const method = options.method || 'GET';
			const body = options.body ? JSON.parse(String(options.body)) : null;
			requests.push({ pathname, method, body });
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/hall-duties')) return jsonResponse({}, 404);
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			if (pathname.endsWith('/inbox')) return jsonResponse({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (pathname.endsWith('/assignments')) {
				return jsonResponse({
					from: '2030-01-05',
					to: '2030-04-30',
					overview: {
						contractVersion: 1,
						generatedAt: '2030-01-07T08:30:00+02:00',
						from: '2030-01-05',
						to: '2030-04-30',
						today: '2030-01-07',
						weekStart: '2030-01-07',
						weekEnd: '2030-01-13',
						timezone: 'Africa/Johannesburg',
						revision: 'b'.repeat(64),
						items: [],
					},
				});
			}
			if (pathname.endsWith('/self-emergency-info') && method === 'GET') {
				return jsonResponse(emergencyState);
			}
			if (pathname.endsWith('/self-emergency-info') && method === 'PUT') {
				emergencyState = {
					...emergencyState,
					updatedAt: '2030-01-08 10:00:00',
					payload: { ...emergencyState.payload, ...body },
				};
				return jsonResponse(emergencyState);
			}
			throw new Error(`Unexpected request: ${method} ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'participant overview before opening More',
		temporaryPrefix: 'clm-participant-emergency-'
	});
	try {
		emergencyInfo.open();
		await waitFor(
			() => descendants(connectedPanel).some((n) => n.textContent === 'Save emergency info'),
			'emergency info dialog loaded'
		);
		const form = descendants(connectedPanel).find((n) => n.className === 'clm-app-form');
		const telInput = descendants(form).find((n) => n.type === 'tel');
		telInput.value = '082 555 0000';
		form.dispatchEvent({ type: 'submit', preventDefault() {} });
		await waitFor(
			() => requests.some((r) => r.pathname.endsWith('/self-emergency-info') && r.method === 'PUT'),
			'PUT /self-emergency-info submitted'
		);
		const putReq = requests.find((r) => r.pathname.endsWith('/self-emergency-info') && r.method === 'PUT');
		assert.equal(putReq.body.contactPhone, '082 555 0000');
		assert.equal(putReq.body.expectedUpdatedAt, emergencyFixture.response.updatedAt);
		// Said inside the dialog, which stays open: the page's message is behind its backdrop.
		await waitFor(
			() => descendants(connectedPanel).some((n) => n.textContent === 'Family emergency info saved.' && n.focused),
			'the save confirmed inside the dialog'
		);
		assert.notEqual(harness.message.textContent, 'Family emergency info saved.');
	} finally {
		await harness.close();
	}
});

/* ------------------------------------------------------------------ */
/* Privacy notice (contracts/fixtures/mobile-privacy-notice-v1.json).  */
/* ------------------------------------------------------------------ */

const privacyNoticeFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-privacy-notice-v1.json', import.meta.url),
	'utf8'
));

/**
 * A connected participant page whose GET me answers are taken from `meAnswers` in turn (the
 * last one repeats), each the privacyNotice to add or undefined for none. `acknowledge`
 * answers the POST; every request is kept in `requests`.
 */
async function openPrivacyNoticeHarness({ meAnswers, acknowledge, ready, readyDescription, temporaryPrefix, windowExtras = {} }) {
	const root = new TestElement();
	root.dataset = { restRoot: `${origin}/wp-json/clm-mobile/v1/` };
	const requests = [];
	let meReads = 0;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['.clm-participant-shell', root]],
		windowExtras,
		fetchImpl: async (url, options = {}) => {
			const pathname = new URL(String(url)).pathname;
			const method = options.method ?? 'GET';
			const body = typeof options.body === 'string' ? options.body : null;
			requests.push({ pathname, method, body });
			const json = (payload, status = 200) => new Response(JSON.stringify(payload), {
				headers: { 'Content-Type': 'application/json' },
				status
			});
			if (pathname.endsWith('/me')) {
				const notice = meAnswers[Math.min(meReads, meAnswers.length - 1)];
				meReads += 1;
				return json(notice === undefined ? participantProfile() : { ...participantProfile(), privacyNotice: notice });
			}
			if (pathname.endsWith('/assignments')) return json(overviewResponse([overviewItem()]));
			if (pathname.endsWith('/messages')) return json({ messages: [] });
			if (pathname.endsWith('/territory-servant')) return json(territoryFixture.notServant);
			if (pathname.endsWith(`/${privacyNoticeFixture.routes.acknowledge.path.split('/v1/')[1]}`)) {
				return acknowledge({ json, body, requests });
			}
			if (pathname.endsWith('/disconnect')) return json({ success: true });
			// The hall cleaning plan and the inbox are extras: none here.
			if (pathname.endsWith('/hall-duties') || pathname.endsWith('/inbox')) return json({ code: 'rest_no_route', message: 'No route.' }, 404);
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: (state) => ready({ ...state, root }),
		readyDescription,
		temporaryPrefix
	});
	const step = () => root.children.find((node) => node.dataset?.clmPrivacyNotice === '1') ?? null;
	const inStep = (match) => descendants(step() ?? new TestElement()).find(match) ?? null;
	return {
		...harness,
		root,
		requests,
		step,
		heading: () => inStep((node) => node.className === 'clm-section-title'),
		noticeText: () => inStep((node) => node.className === 'clm-message-body')?.textContent ?? null,
		readButton: () => inStep((node) => node.className === 'clm-button clm-button--primary'),
		disconnectInStep: () => inStep((node) => node.textContent === 'Disconnect this device'),
		problem: () => inStep((node) => node.className.startsWith('clm-app-notice')),
		acknowledgements: () => requests.filter((request) => request.method === 'POST' && request.pathname.endsWith('/acknowledgement'))
	};
}

const privacyNoticeUp = ({ root }) => root.children.some((node) => node.dataset?.clmPrivacyNotice === '1');

test('a privacy notice not yet read is all the participant app shows until its button is pressed', async () => {
	const notice = privacyNoticeFixture.mePending.privacyNotice;
	const harness = await openPrivacyNoticeHarness({
		meAnswers: [notice, undefined],
		acknowledge: ({ json }) => json(privacyNoticeFixture.acknowledged),
		ready: privacyNoticeUp,
		readyDescription: 'the privacy notice',
		temporaryPrefix: 'clm-participant-web-privacy-notice-'
	});
	try {
		assert.equal(harness.heading().textContent, 'Privacy notice');
		assert.equal(harness.heading().focused, true);
		assert.equal(harness.noticeText(), notice.text);
		assert.ok(harness.noticeText().includes('\n\n'), 'the line breaks are kept');
		assert.equal(harness.readButton().textContent, privacyNoticeFixture.defaultButtonLabel);
		assert.ok(harness.disconnectInStep());
		// No way round it: no Close, the tabs and the pairing form stay hidden, nothing is drawn.
		assert.equal(descendants(harness.step()).some((node) => node.textContent === 'Close'), false);
		assert.equal(harness.connectedPanel.hidden, true);
		assert.equal(harness.pairingPanel.hidden, true);
		assert.deepEqual(harness.overviewContent.children, []);
		assert.equal(harness.message.textContent, '');
		assert.deepEqual(harness.acknowledgements(), []);

		click(harness.readButton(), 'the notice button');
		assert.equal(harness.readButton().disabled, true, 'the button waits while it is sent');
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the overview after the notice');
		assert.deepEqual(harness.acknowledgements().map((request) => JSON.parse(request.body)), [privacyNoticeFixture.acknowledgeRequest]);
		assert.equal(harness.step(), null);
		assert.equal(harness.connectedPanel.hidden, false);
		assert.ok(descendants(harness.overviewContent).some((node) => node.textContent === 'Bible reading'));
	} finally {
		await harness.close();
	}
});

test('a privacy notice that changed meanwhile (409) is read again from GET me', async (t) => {
	await t.test('a newer notice is shown and its own revision is sent', async () => {
		const first = privacyNoticeFixture.mePending.privacyNotice;
		const second = { revision: 4, text: 'A newer notice.', buttonLabel: 'I have read this' };
		const harness = await openPrivacyNoticeHarness({
			meAnswers: [first, second, undefined],
			acknowledge: ({ json, body }) => (JSON.parse(body).revision === 4
				? json({ acknowledged: true, revision: 4 })
				: json(privacyNoticeFixture.changedRefusal.body, privacyNoticeFixture.changedRefusal.status)),
			ready: privacyNoticeUp,
			readyDescription: 'the privacy notice',
			temporaryPrefix: 'clm-participant-web-privacy-notice-409-'
		});
		try {
			click(harness.readButton(), 'the notice button');
			await waitFor(() => harness.noticeText() === 'A newer notice.', 'the newer notice');
			assert.equal(harness.readButton().textContent, 'I have read this');
			assert.equal(harness.readButton().disabled, false);
			assert.equal(harness.problem().textContent, 'The privacy notice has changed. Please read the new one.');
			assert.equal(harness.connectedPanel.hidden, true);

			click(harness.readButton(), 'the newer notice button');
			await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the overview after the newer notice');
			assert.deepEqual(harness.acknowledgements().map((request) => JSON.parse(request.body)), [{ revision: 3 }, { revision: 4 }]);
			assert.equal(harness.step(), null);
		} finally {
			await harness.close();
		}
	});

	await t.test('a notice switched off lets the app load', async () => {
		const harness = await openPrivacyNoticeHarness({
			meAnswers: [privacyNoticeFixture.mePending.privacyNotice, undefined],
			acknowledge: ({ json }) => json(privacyNoticeFixture.changedRefusal.body, privacyNoticeFixture.changedRefusal.status),
			ready: privacyNoticeUp,
			readyDescription: 'the privacy notice',
			temporaryPrefix: 'clm-participant-web-privacy-notice-off-'
		});
		try {
			click(harness.readButton(), 'the notice button');
			await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the overview');
			assert.equal(harness.step(), null);
			assert.equal(harness.connectedPanel.hidden, false);
			assert.equal(harness.acknowledgements().length, 1);
		} finally {
			await harness.close();
		}
	});
});

test('a privacy notice that cannot be sent stays up with a reason, and the button sends again', async () => {
	let attempts = 0;
	const harness = await openPrivacyNoticeHarness({
		meAnswers: [privacyNoticeFixture.mePending.privacyNotice, undefined],
		acknowledge: ({ json }) => {
			attempts += 1;
			if (attempts === 1) throw new TypeError('Load failed');
			return json(privacyNoticeFixture.acknowledged);
		},
		ready: privacyNoticeUp,
		readyDescription: 'the privacy notice',
		temporaryPrefix: 'clm-participant-web-privacy-notice-offline-'
	});
	try {
		click(harness.readButton(), 'the notice button');
		await waitFor(() => harness.problem().hidden === false, 'the reason');
		assert.equal(harness.problem().textContent, 'This could not be sent. Check your connection, then try again.');
		assert.equal(harness.problem().getAttribute('role'), 'alert');
		assert.equal(harness.readButton().disabled, false);
		assert.equal(harness.connectedPanel.hidden, true);
		assert.ok(harness.step());

		click(harness.readButton(), 'the notice button again');
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the overview after the second try');
		assert.equal(attempts, 2);
		assert.equal(harness.step(), null);
	} finally {
		await harness.close();
	}
});

test('a missing or malformed privacy notice never keeps the participant app closed', async (t) => {
	const good = privacyNoticeFixture.mePending.privacyNotice;
	const cases = {
		'no key (an older server, or already read)': undefined,
		'null': null,
		'a string': 'Read this',
		'no revision': { text: good.text, buttonLabel: good.buttonLabel },
		'a revision of 0': { ...good, revision: 0 },
		'an empty text': { ...good, text: '   ' },
		'a text over the limit': { ...good, text: 'a'.repeat(privacyNoticeFixture.limits.textMaxLength + 1) },
		'a button label over the limit': { ...good, buttonLabel: 'b'.repeat(privacyNoticeFixture.limits.buttonLabelMaxLength + 1) }
	};
	for (const [name, notice] of Object.entries(cases)) {
		await t.test(name, async () => {
			const harness = await openPrivacyNoticeHarness({
				meAnswers: [notice],
				acknowledge: () => {
					throw new Error('Nothing is sent without a notice.');
				},
				ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
				readyDescription: 'the overview to load',
				temporaryPrefix: 'clm-participant-web-privacy-notice-none-'
			});
			try {
				assert.equal(harness.step(), null);
				assert.equal(harness.connectedPanel.hidden, false);
				assert.deepEqual(harness.acknowledgements(), []);
			} finally {
				await harness.close();
			}
		});
	}
});

test('the privacy notice offers Disconnect, which asks first and returns to pairing', async () => {
	const harness = await openPrivacyNoticeHarness({
		meAnswers: [privacyNoticeFixture.mePending.privacyNotice],
		acknowledge: () => {
			throw new Error('The notice is not acknowledged by disconnecting.');
		},
		ready: privacyNoticeUp,
		readyDescription: 'the privacy notice',
		temporaryPrefix: 'clm-participant-web-privacy-notice-disconnect-'
	});
	try {
		click(harness.disconnectInStep(), 'Disconnect in the notice');
		harness.confirmDialog('Disconnect');
		await waitFor(() => harness.message.textContent === 'This web app has been disconnected.', 'the disconnect');
		assert.equal(harness.confirmationPrompts.length, 1);
		assert.equal(harness.step(), null);
		assert.equal(harness.pairingPanel.hidden, false);
		assert.equal(harness.connectedPanel.hidden, true);
		assert.deepEqual(harness.acknowledgements(), []);
	} finally {
		await harness.close();
	}
});

test('an inbox alert does not open the inbox past the privacy notice', async () => {
	const windowListeners = new Map();
	const harness = await openPrivacyNoticeHarness({
		meAnswers: [privacyNoticeFixture.mePending.privacyNotice],
		acknowledge: () => {
			throw new Error('Nothing is sent here.');
		},
		ready: privacyNoticeUp,
		readyDescription: 'the privacy notice',
		temporaryPrefix: 'clm-participant-web-privacy-notice-inbox-',
		windowExtras: {
			location: new URL(`${origin}/clm/app/#inbox`),
			addEventListener: (type, listener) => windowListeners.set(type, listener)
		}
	});
	try {
		assert.equal(typeof windowListeners.get('hashchange'), 'function');
		windowListeners.get('hashchange')({ type: 'hashchange' });
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.ok(harness.step());
		assert.equal(harness.connectedPanel.hidden, true);
		assert.equal(harness.requests.some((request) => request.pathname.endsWith('/inbox')), false);
	} finally {
		await harness.close();
	}
});

// --- A person's own Pioneer hours and application for auxiliary pioneer service (plugin 0.1.240) ---

const pioneerHoursFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-pioneer-hours-v1.json', import.meta.url),
	'utf8'
));
const auxiliaryPioneerFixture = JSON.parse(readFileSync(
	new URL('../../../contracts/fixtures/mobile-auxiliary-pioneer-v1.json', import.meta.url),
	'utf8'
));

/** GET reports with the person's own record saying `pioneerStatus`; `change(self)` may edit it. */
function ownReports(pioneerStatus, change = () => {}) {
	const overview = structuredClone(selfReportFixture.overview);
	const self = overview.people.find((person) => person.isSelf);
	self.pioneerStatus = pioneerStatus;
	change(self);
	return overview;
}

/** The buttons at the top of the Report view, by the section each opens. */
function ownSectionButtons(reportContent) {
	return descendants(reportContent).filter((node) => node.dataset?.clmOwnSection);
}

function openOwnSectionNode(reportContent) {
	return reportContent.children.find((node) => node.dataset?.clmOwnSectionOpen);
}

/** A connected publisher whose GET me and GET reports say what the test needs. */
function openOwnSectionHarness({ me, reports, answer = () => undefined, temporaryPrefix }) {
	return openGroupLeaderHarness({
		profile: webProfileFrom(me),
		answer: (route, options, state) => {
			const special = answer(route, options, state);
			if (special !== undefined) return special;
			if (route === 'reports' && options.method === 'GET') return jsonResponse(reports);
			if (route === 'pioneer-hours' && options.method === 'GET') return jsonResponse(pioneerHoursFixture.overview);
			if (route.startsWith('pioneer-hours/goal/') && options.method === 'PUT') return jsonResponse(pioneerHoursFixture.auxiliarySaveGoalResponse);
			if (route.startsWith('pioneer-hours/') && options.method === 'PUT') return jsonResponse(pioneerHoursFixture.saveResponse);
			if (route.startsWith('pioneer-hours/') && options.method === 'DELETE') return jsonResponse(pioneerHoursFixture.deleteResponse);
			if (route === 'auxiliary-pioneer' && options.method === 'GET') return jsonResponse(auxiliaryPioneerFixture.form);
			if (route === 'auxiliary-pioneer' && options.method === 'POST') return jsonResponse(auxiliaryPioneerFixture.applyResponse, 201);
			if (/^auxiliary-pioneer\/[^/]+\/withdraw$/.test(route)) return jsonResponse(auxiliaryPioneerFixture.withdrawResponse);
			return undefined;
		},
		temporaryPrefix
	});
}

test('a regular pioneer gets Pioneer hours at the top of the Report view, opened over the report cards', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports: ownReports('regular'),
		temporaryPrefix: 'clm-participant-pioneer-hours-'
	});
	try {
		// Nothing about the hours is asked for at start-up, or when the Report view opens.
		await harness.openReport();
		assert.equal(harness.state.requests.some((request) => request.route.startsWith('pioneer-hours')), false);
		assert.equal(harness.sections().length, 0);
		const buttons = ownSectionButtons(harness.reportContent);
		assert.deepEqual(buttons.map((button) => [button.dataset.clmOwnSection, button.textContent]), [['pioneer-hours', 'Pioneer hours']]);
		assert.equal(harness.reportContent.children[0].className, 'clm-overview-actions clm-report-actions', 'above the report cards');

		buttons[0].dispatchEvent({ type: 'click' });
		const section = await harness.mounted();
		assert.equal(section.name, 'pioneer-hours');
		assert.equal(harness.reportContent.children.length, 1, 'the report cards are covered');
		const open = openOwnSectionNode(harness.reportContent);
		assert.equal(open.dataset.clmOwnSectionOpen, 'pioneer-hours');
		assert.equal(open.getAttribute('aria-label'), 'Pioneer hours');
		assert.equal(open.children[0].textContent, 'Back to my report');
		assert.equal(open.children[1], section.container);

		const { ctx } = section;
		assert.deepEqual(ctx.scopes, [], 'no scope decides this: WordPress goes by the linked publisher');
		assert.equal(ctx.isCurrent(), true);

		// Its requests are signed requests to the contract's routes, and nothing else.
		assert.deepEqual(await ctx.request('GET', '/pioneer-hours', { query: { serviceYear: '2026' } }), pioneerHoursFixture.overview);
		const { date, body } = pioneerHoursFixture.saveRequest;
		assert.deepEqual(await ctx.request('PUT', `/pioneer-hours/${date}`, { body }), pioneerHoursFixture.saveResponse);
		assert.deepEqual(await ctx.request('DELETE', `/pioneer-hours/${pioneerHoursFixture.deleteRequest.date}`, {}), pioneerHoursFixture.deleteResponse);
		const goal = pioneerHoursFixture.auxiliarySaveGoalRequest;
		assert.deepEqual(await ctx.request('PUT', `/pioneer-hours/goal/${goal.period}`, { body: goal.body }), pioneerHoursFixture.auxiliarySaveGoalResponse);
		assert.deepEqual(
			harness.state.requests.filter((request) => request.route.startsWith('pioneer-hours'))
				.map(({ route, method, query, body: sent }) => ({ route, method, query, body: sent })),
			[
				{ route: 'pioneer-hours', method: 'GET', query: { serviceYear: '2026' }, body: undefined },
				{ route: `pioneer-hours/${date}`, method: 'PUT', query: {}, body },
				{ route: `pioneer-hours/${pioneerHoursFixture.deleteRequest.date}`, method: 'DELETE', query: {}, body: undefined },
				{ route: `pioneer-hours/goal/${goal.period}`, method: 'PUT', query: {}, body: goal.body }
			]
		);
		const before = harness.state.requests.length;
		// A regular pioneer's section is not told to ask for the auxiliary answer, and cannot.
		assert.equal(ctx.pioneerHoursAuxiliary, false);
		await assert.rejects(ctx.request('GET', '/pioneer-hours', { query: { auxiliary: '1' } }), /not part of this section/);
		await assert.rejects(ctx.request('GET', '/pioneer-hours', { query: { serviceYear: '2026', participantId: 'p-ruth' } }), /not part of this section/);
		await assert.rejects(ctx.request('GET', '/pioneer-hours', { query: { serviceYear: '26' } }), /not part of this section/);
		await assert.rejects(ctx.request('PUT', `/pioneer-hours/${date}`, { query: { serviceYear: '2026' }, body }), /not part of this section/);
		await assert.rejects(ctx.request('GET', '/reports', {}), /not part of this section/);
		await assert.rejects(ctx.request('POST', '/pioneer-hours/2026-12-13', { body }), /not part of this section/);
		await assert.rejects(ctx.request('PUT', '/pioneer-hours/yesterday', { body }), /not part of this section/);
		await assert.rejects(ctx.request('PUT', '/pioneer-hours/goal/2026-12-01', { body: { goalHours: 15 } }), /not part of this section/);
		await assert.rejects(ctx.request('GET', '/auxiliary-pioneer', {}), /not part of this section/);
		await assert.rejects(ctx.request('POST', '/auxiliary-pioneer/applications/app-1/approve', {}), /not part of this section/);
		assert.equal(harness.state.requests.length, before);

		// Back shows the report cards again; the section's late requests are dropped unsent.
		open.children[0].dispatchEvent({ type: 'click' });
		assert.equal(openOwnSectionNode(harness.reportContent), undefined);
		assert.ok(reportCard(harness.reportContent, 'My field service report'));
		assert.equal(ctx.isCurrent(), false);
		await assert.rejects(ctx.request('GET', '/pioneer-hours', {}), /closed/);
		assert.equal(harness.state.requests.length, before);
	} finally {
		await harness.close();
	}
});

test('the button goes when WordPress says the person is no longer a regular pioneer', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports: ownReports('regular'),
		temporaryPrefix: 'clm-participant-pioneer-hours-ended-'
	});
	try {
		await harness.openReport();
		ownSectionButtons(harness.reportContent)[0].dispatchEvent({ type: 'click' });
		const section = await harness.mounted();
		// The section met eligible false, or 403 pioneer_hours_forbidden.
		section.ctx.onNotEligible();
		openOwnSectionNode(harness.reportContent).children[0].dispatchEvent({ type: 'click' });
		assert.deepEqual(ownSectionButtons(harness.reportContent), []);
		assert.ok(reportCard(harness.reportContent, 'My field service report'));
	} finally {
		await harness.close();
	}
});

test('an approved auxiliary pioneer gets both Pioneer hours and Auxiliary pioneer, and asks with auxiliary=1', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meAuxiliary,
		reports: ownReports('none'),
		answer: (route, options) => (route === 'pioneer-hours' && options.method === 'GET'
			? jsonResponse(pioneerHoursFixture.auxiliaryOverview)
			: undefined),
		temporaryPrefix: 'clm-participant-pioneer-hours-auxiliary-'
	});
	try {
		await harness.openReport();
		assert.equal(harness.state.requests.some((request) => request.route.startsWith('pioneer-hours')), false);
		const buttons = ownSectionButtons(harness.reportContent);
		assert.deepEqual(
			buttons.map((button) => [button.dataset.clmOwnSection, button.textContent]),
			[['pioneer-hours', 'Pioneer hours'], ['auxiliary-pioneer', 'Auxiliary pioneer']]
		);

		buttons[0].dispatchEvent({ type: 'click' });
		const { name, ctx } = await harness.mounted();
		assert.equal(name, 'pioneer-hours');
		// The section is told to ask for the auxiliary answer, and the request goes out with exactly that query.
		assert.equal(ctx.pioneerHoursAuxiliary, true);
		assert.deepEqual(pioneerHoursFixture.routes.read.query, ['serviceYear', 'auxiliary', 'totals']);
		assert.deepEqual(await ctx.request('GET', '/pioneer-hours', pioneerHoursFixture.auxiliaryReadRequest), pioneerHoursFixture.auxiliaryOverview);
		assert.deepEqual(await ctx.request('GET', '/pioneer-hours', { query: { serviceYear: '2027', auxiliary: '1' } }), pioneerHoursFixture.auxiliaryOverview);
		const goal = pioneerHoursFixture.auxiliarySaveGoalRequest;
		assert.deepEqual(await ctx.request('PUT', `/pioneer-hours/goal/${goal.period}`, { body: goal.body }), pioneerHoursFixture.auxiliarySaveGoalResponse);
		assert.deepEqual(
			harness.state.requests.filter((request) => request.route.startsWith('pioneer-hours'))
				.map(({ route, method, query, body }) => ({ route, method, query, body })),
			[
				{ route: 'pioneer-hours', method: 'GET', query: { auxiliary: '1' }, body: undefined },
				{ route: 'pioneer-hours', method: 'GET', query: { serviceYear: '2027', auxiliary: '1' }, body: undefined },
				{ route: `pioneer-hours/goal/${goal.period}`, method: 'PUT', query: {}, body: goal.body }
			]
		);
		// Nothing wider than the contract's query, and none on a write.
		const before = harness.state.requests.length;
		for (const query of [
			{ auxiliary: 'true' }, { auxiliary: '0' }, { auxiliary: 1 }, { auxiliary: '1', participantId: 'p-ruth' },
			{ auxiliary: '1', serviceYear: 'this' }, { period: '2026-12' }
		]) {
			await assert.rejects(ctx.request('GET', '/pioneer-hours', { query }), /not part of this section/, JSON.stringify(query));
		}
		await assert.rejects(ctx.request('PUT', `/pioneer-hours/goal/${goal.period}`, { query: { auxiliary: '1' }, body: goal.body }), /not part of this section/);
		await assert.rejects(ctx.request('DELETE', '/pioneer-hours/2026-12-05', { query: { auxiliary: '1' } }), /not part of this section/);
		assert.equal(harness.state.requests.length, before);

		// No longer approved (eligible false, 403, or an answer this page does not know): Pioneer
		// hours goes, and the application form stays.
		ctx.onNotEligible();
		openOwnSectionNode(harness.reportContent).children[0].dispatchEvent({ type: 'click' });
		assert.deepEqual(ownSectionButtons(harness.reportContent).map((button) => button.dataset.clmOwnSection), ['auxiliary-pioneer']);
	} finally {
		await harness.close();
	}
});

test('the application form of an auxiliary pioneer never asks with auxiliary=1', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meAuxiliary,
		reports: ownReports('none'),
		temporaryPrefix: 'clm-participant-auxiliary-form-query-'
	});
	try {
		await harness.openReport();
		ownSectionButtons(harness.reportContent)[1].dispatchEvent({ type: 'click' });
		const { name, ctx } = await harness.mounted();
		assert.equal(name, 'auxiliary-pioneer');
		assert.equal(ctx.pioneerHoursAuxiliary, false);
		const before = harness.state.requests.length;
		await assert.rejects(ctx.request('GET', '/auxiliary-pioneer', { query: { auxiliary: '1' } }), /not part of this section/);
		await assert.rejects(ctx.request('GET', '/pioneer-hours', pioneerHoursFixture.auxiliaryReadRequest), /not part of this section/);
		assert.equal(harness.state.requests.length, before);
	} finally {
		await harness.close();
	}
});

test('a publisher who is not a pioneer gets Auxiliary pioneer and never Pioneer hours', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meNotEligible,
		reports: ownReports('none'),
		temporaryPrefix: 'clm-participant-auxiliary-pioneer-'
	});
	try {
		await harness.openReport();
		assert.equal(harness.state.requests.some((request) => request.route.startsWith('auxiliary-pioneer')), false);
		const buttons = ownSectionButtons(harness.reportContent);
		assert.deepEqual(buttons.map((button) => [button.dataset.clmOwnSection, button.textContent]), [['auxiliary-pioneer', 'Auxiliary pioneer']]);

		buttons[0].dispatchEvent({ type: 'click' });
		const { name, ctx } = await harness.mounted();
		assert.equal(name, 'auxiliary-pioneer');
		assert.deepEqual(await ctx.request('GET', '/auxiliary-pioneer', {}), auxiliaryPioneerFixture.form);
		assert.deepEqual(await ctx.request('POST', '/auxiliary-pioneer', { body: auxiliaryPioneerFixture.applyRequest }), auxiliaryPioneerFixture.applyResponse);
		const id = auxiliaryPioneerFixture.applyResponse.application.id;
		assert.deepEqual(await ctx.request('POST', `/auxiliary-pioneer/${id}/withdraw`, { body: {} }), auxiliaryPioneerFixture.withdrawResponse);
		assert.deepEqual(
			harness.state.requests.filter((request) => request.route.startsWith('auxiliary-pioneer'))
				.map(({ route, method, body }) => ({ route, method, body })),
			[
				{ route: 'auxiliary-pioneer', method: 'GET', body: undefined },
				{ route: 'auxiliary-pioneer', method: 'POST', body: auxiliaryPioneerFixture.applyRequest },
				{ route: `auxiliary-pioneer/${id}/withdraw`, method: 'POST', body: {} }
			]
		);
		// Not the other section's requests, and never an approver's.
		const before = harness.state.requests.length;
		await assert.rejects(ctx.request('GET', '/pioneer-hours', {}), /not part of this section/);
		await assert.rejects(ctx.request('GET', '/auxiliary-pioneer/applications', {}), /not part of this section/);
		await assert.rejects(ctx.request('POST', `/auxiliary-pioneer/applications/${id}/approve`, {}), /not part of this section/);
		assert.equal(harness.state.requests.length, before);

		// The Report tab again shows the report cards, and closes the section.
		await harness.openReport();
		assert.equal(openOwnSectionNode(harness.reportContent), undefined);
		assert.equal(ctx.isCurrent(), false);
	} finally {
		await harness.close();
	}
});

test('a special pioneer is offered neither Pioneer hours nor the application', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meNotEligible,
		reports: ownReports('special'),
		temporaryPrefix: 'clm-participant-own-sections-special-'
	});
	try {
		await harness.openReport();
		assert.deepEqual(ownSectionButtons(harness.reportContent), []);
		assert.equal(harness.reportContent.children[0].className, 'clm-help');
	} finally {
		await harness.close();
	}
});

test('an approved auxiliary pioneer month starts with Auxiliary pioneer ticked, and nothing is sent for it', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meNotEligible,
		reports: ownReports('none', (self) => {
			// November 2026 is still running and not sent; its application was approved.
			self.reports[1].auxiliaryApproved = true;
		}),
		temporaryPrefix: 'clm-participant-auxiliary-approved-'
	});
	try {
		await harness.openReport();
		const auxiliaryTick = (person, label) => reportFormIn(reportMonth(reportCard(harness.reportContent, person), label))
			.children.find((row) => row.className === 'clm-report-check' && row.children[1]?.textContent === ' Auxiliary pioneer this month')
			.children[0];
		assert.equal(auxiliaryTick('My field service report', 'November 2026').checked, true);
		// A sent month says what was sent; another publisher's unsent month is not ticked.
		assert.equal(auxiliaryTick('My field service report', 'October 2026').checked, false);
		assert.equal(auxiliaryTick('Report for Anele Moyo', 'November 2026').checked, false);
		assert.equal(harness.state.requests.some((request) => request.route === 'reports' && request.method === 'PUT'), false);
	} finally {
		await harness.close();
	}
});

test('the answer to an application opens the application from the inbox', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meNotEligible,
		reports: ownReports('none'),
		answer: (route) => (route === 'inbox'
			? jsonResponse({ items: [auxiliaryPioneerFixture.inbox.approved], unreadCount: 0, version: 'a'.repeat(64) })
			: undefined),
		temporaryPrefix: 'clm-participant-auxiliary-inbox-'
	});
	try {
		await harness.openInbox();
		const alert = descendants(harness.inboxContent).find((node) => node.dataset?.clmInboxId === 'notif-auxiliary-approved');
		assert.ok(alert, 'the web app shows the new kind');
		assert.ok(nodeWithText(alert, 'Auxiliary pioneer'), 'under its own category');
		alert.dispatchEvent({ type: 'click' });
		const { name } = await harness.mounted();
		assert.equal(name, 'auxiliary-pioneer');
		assert.equal(harness.reportContent.hidden, false);
		assert.equal(openOwnSectionNode(harness.reportContent).dataset.clmOwnSectionOpen, 'auxiliary-pioneer');
	} finally {
		await harness.close();
	}
});

test('an alert about an auxiliary pioneer application is not a report alert for a group overseer', async () => {
	const { waiting, approved } = auxiliaryPioneerFixture.inbox;
	// Each names the month applied for, which is not a month any report is due for.
	for (const item of [waiting, approved]) {
		assert.equal(item.targetTab, 'field_service');
		assert.deepEqual([item.year, item.month], [2027, 1]);
	}
	const inbox = (route) => (route === 'inbox' || route.startsWith('inbox/')
		? jsonResponse({ items: [waiting, approved], unreadCount: 0, version: 'a'.repeat(64) })
		: undefined);
	const tap = (harness, id) => click(descendants(harness.inboxContent).find((node) => node.dataset?.clmInboxId === id), id);

	// His group's card is already drawn, on the month it opened on.
	const drawn = await openGroupLeaderHarness({ answer: inbox, temporaryPrefix: 'clm-participant-auxiliary-alert-leader-' });
	try {
		await drawn.openReport();
		const group = await drawn.mounted();
		assert.equal(group.name, 'field-service');
		const card = drawn.groupCard();
		const asked = drawn.groupRequests().length;

		await drawn.openInbox();
		tap(drawn, waiting.id);
		assert.equal(drawn.reportContent.hidden, false, 'the Report view opens');
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.equal(group.reloads, 0, 'the group card is not read again');
		assert.deepEqual(group.periods, [], 'and not moved to the month applied for');
		assert.equal(drawn.groupCard(), card);
		assert.notEqual(card.focused, true, 'nor does it take the focus');

		// The answer to his own application opens the application; Back leaves the card as it was.
		await drawn.openInbox();
		tap(drawn, approved.id);
		const own = await drawn.mounted(2);
		assert.equal(own.name, 'auxiliary-pioneer');
		openOwnSectionNode(drawn.reportContent).children[0].dispatchEvent({ type: 'click' });
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.equal(drawn.groupCard(), card);
		assert.equal(group.reloads, 0);
		assert.deepEqual(group.periods, []);
		assert.notEqual(card.focused, true);
		assert.equal(drawn.groupRequests().length, asked, 'nothing about the group was asked for again');
	} finally {
		await drawn.close();
	}

	// A card drawn for that visit opens on the latest month due, not on January 2027.
	const fresh = await openGroupLeaderHarness({ answer: inbox, temporaryPrefix: 'clm-participant-auxiliary-alert-leader-new-' });
	try {
		await fresh.openInbox();
		tap(fresh, waiting.id);
		const group = await fresh.mounted();
		assert.equal(group.name, 'field-service');
		assert.equal(group.ctx.initialPeriod, null);
		await new Promise((resolve) => setTimeout(resolve, 20));
		assert.notEqual(fresh.groupCard().focused, true);
	} finally {
		await fresh.close();
	}
});

test('the answer in the inbox opens the application for someone the Report view offers no button', async () => {
	// Recorded as a regular pioneer since applying: the button is Pioneer hours, not Auxiliary pioneer.
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports: ownReports('regular'),
		answer: (route) => (route === 'inbox' || route.startsWith('inbox/')
			? jsonResponse({ items: [auxiliaryPioneerFixture.inbox.declined], unreadCount: 0, version: 'a'.repeat(64) })
			: undefined),
		temporaryPrefix: 'clm-participant-auxiliary-inbox-pioneer-'
	});
	try {
		await harness.openReport();
		assert.deepEqual(ownSectionButtons(harness.reportContent).map((button) => button.dataset.clmOwnSection), ['pioneer-hours']);
		await harness.openInbox();
		descendants(harness.inboxContent).find((node) => node.dataset?.clmInboxId === 'notif-auxiliary-declined').dispatchEvent({ type: 'click' });
		const { name, ctx } = await harness.mounted();
		assert.equal(name, 'auxiliary-pioneer');
		assert.equal(openOwnSectionNode(harness.reportContent).dataset.clmOwnSectionOpen, 'auxiliary-pioneer');
		// Their applications are read, and one still waiting could be withdrawn.
		assert.deepEqual(await ctx.request('GET', '/auxiliary-pioneer', {}), auxiliaryPioneerFixture.form);
		const id = auxiliaryPioneerFixture.applyResponse.application.id;
		assert.deepEqual(await ctx.request('POST', `/auxiliary-pioneer/${id}/withdraw`, { body: {} }), auxiliaryPioneerFixture.withdrawResponse);
	} finally {
		await harness.close();
	}
});

test('Refresh reads an open Pioneer hours again, in place', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports: ownReports('regular'),
		temporaryPrefix: 'clm-participant-pioneer-hours-refresh-'
	});
	try {
		await harness.openReport();
		ownSectionButtons(harness.reportContent)[0].dispatchEvent({ type: 'click' });
		const first = await harness.mounted();
		const meBefore = harness.state.requests.filter((request) => request.route === 'me').length;
		forgetSaid(harness);
		harness.refresh();
		// WordPress is asked again who this is, and then the section is mounted afresh.
		const second = await harness.mounted(2);
		assert.equal(second.name, 'pioneer-hours');
		assert.ok(harness.state.requests.filter((request) => request.route === 'me').length > meBefore);
		assert.equal(first.ctx.isCurrent(), false, 'what the old one still had on its way is dropped');
		assert.equal(second.ctx.isCurrent(), true);
		assert.equal(harness.reportContent.children.length, 1, 'still over the report cards');
		assert.equal(openOwnSectionNode(harness.reportContent).children[1], second.container);
		assert.equal(harness.sections().length, 2, 'once');
	} finally {
		await harness.close();
	}
});

test('a refresh that falls back to the saved copy closes Pioneer hours', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports: ownReports('regular'),
		temporaryPrefix: 'clm-participant-pioneer-hours-offline-'
	});
	try {
		await harness.openReport();
		ownSectionButtons(harness.reportContent)[0].dispatchEvent({ type: 'click' });
		const { ctx } = await harness.mounted();
		await waitFor(() => harness.sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments'), 'the saved copy');
		harness.state.offline = true;
		harness.refresh();
		await waitFor(() => harness.toastText.textContent === 'Offline — showing saved copy.', 'the saved copy');
		// Left on screen it could send, but never show how that went.
		assert.equal(openOwnSectionNode(harness.reportContent), undefined);
		assert.deepEqual(ownSectionButtons(harness.reportContent), [], 'nor is it offered over the saved copy');
		assert.equal(ctx.isCurrent(), false);
		const before = harness.state.requests.length;
		await assert.rejects(ctx.request('PUT', `/pioneer-hours/${pioneerHoursFixture.saveRequest.date}`, { body: pioneerHoursFixture.saveRequest.body }), /closed/);
		assert.equal(harness.state.requests.length, before, 'nothing is sent from it any more');
		assert.equal(harness.sections().length, 1, 'and it is not opened again');
	} finally {
		await harness.close();
	}
});

test('a section takes its own error note down, and no other note', async () => {
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports: ownReports('regular'),
		temporaryPrefix: 'clm-participant-pioneer-hours-withdraw-'
	});
	try {
		await harness.openReport();
		ownSectionButtons(harness.reportContent)[0].dispatchEvent({ type: 'click' });
		const { ctx } = await harness.mounted();
		const failed = 'Pioneer hours could not be loaded.';
		ctx.helpers.showMessage(failed, 'error', false);
		assert.equal(harness.toast.hidden, false);
		ctx.helpers.withdrawMessage('Another error.');
		assert.equal(harness.toastText.textContent, failed, 'another text is not this note');
		ctx.helpers.withdrawMessage(failed);
		assert.equal(harness.toast.hidden, true);
		assert.equal(harness.toastText.textContent, '');
		// A confirmation shown since is not the error: it stays.
		ctx.helpers.showMessage(failed, 'error', false);
		ctx.helpers.showMessage('Saved.', 'success', false);
		ctx.helpers.withdrawMessage(failed);
		assert.equal(harness.toast.hidden, false);
		assert.equal(harness.toastText.textContent, 'Saved.');
	} finally {
		await harness.close();
	}
});

test('a connection that has ended takes Pioneer hours away with every view', async () => {
	let ended = false;
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports: ownReports('regular'),
		answer: (route) => (ended && (route.startsWith('pioneer-hours') || route === 'token/refresh') ? authFailedResponse() : undefined),
		temporaryPrefix: 'clm-participant-pioneer-hours-401-'
	});
	try {
		await harness.openReport();
		ownSectionButtons(harness.reportContent)[0].dispatchEvent({ type: 'click' });
		const { ctx } = await harness.mounted();
		ended = true;
		await assert.rejects(ctx.request('GET', '/pioneer-hours', {}));
		await waitFor(() => harness.reportContent.children.length === 0, 'the views cleared');
		assert.equal(ctx.isCurrent(), false);
		assert.equal(harness.overviewContent.children.length, 0);
		await assert.rejects(ctx.request('GET', '/pioneer-hours', {}), /closed/);
	} finally {
		await harness.close();
	}
});

test('the publisher shell keeps neither section on the device and adds no start-up read', () => {
	const source = readFileSync(new URL('../assets/participant-web-app.mjs', import.meta.url), 'utf8');
	// Every private view is cleared together, the open section and its late answers with them.
	const clear = source.slice(source.indexOf('function clearPrivateViews('), source.indexOf('function formatInboxTimestamp('));
	assert.match(clear, /closeOwnSection\(\);/);
	assert.match(clear, /reportSelfPioneerStatus = null;/);
	const close = source.slice(source.indexOf('function closeOwnSection()'), source.indexOf('function openOwnSection('));
	assert.match(close, /ownSectionGeneration \+= 1;/);
	assert.match(close, /clm-ops-dialog-dismiss/);
	// The start-up burst is still the same five reads.
	const load = source.slice(source.indexOf('async function loadAssignments('), source.indexOf('function showConnectionState(') > source.indexOf('async function loadAssignments(') ? source.indexOf('function showConnectionState(') : undefined);
	assert.doesNotMatch(load.slice(0, 4000), /pioneer-hours|auxiliary-pioneer/);
	// Never the offline store.
	assert.doesNotMatch(source, /saveOfflineSnapshot\([^)]*(?:pioneer|auxiliary)/i);
	const own = source.slice(source.indexOf('function ownSectionsAvailable()'), source.indexOf('function groupReportsSection('));
	assert.doesNotMatch(own, /localStorage|indexedDB|saveOfflineSnapshot|\.style\./);
});

test('openParticipantDialog exposes accessible names, traps Tab/Shift+Tab, toggles inert, and restores focus', async (t) => {
	const { JSDOM } = await import('jsdom');
	const { mountAccessibleModal } = await import('../assets/participant-web-core-v1.mjs');
	const directory = await mkdtemp(join(tmpdir(), 'clm-participant-modal-a11y-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/participant-web-app.mjs', import.meta.url), join(directory, 'participant-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	const dom = new JSDOM(`<!doctype html><main class="clm-participant-shell">
		<p id="clm-app-message" role="status"></p>
		<section id="clm-connected-panel">
			<div id="clm-overview-content"><button id="opener-btn" type="button">Away dates</button></div>
			<div id="clm-schedule-content" hidden></div>
		</section>
	</main>`, { url: `${origin}/clm/app/` });
	const doc = dom.window.document;
	const panel = doc.getElementById('clm-connected-panel');
	const overview = doc.getElementById('clm-overview-content');
	const opener = doc.getElementById('opener-btn');
	opener.focus();

	const backdrop = doc.createElement('div');
	backdrop.className = 'clm-ops-dialog-overlay';
	const dialog = doc.createElement('div');
	dialog.className = 'clm-app-card clm-admin-dialog';
	const heading = doc.createElement('h2');
	heading.textContent = 'Away dates';
	const dateInput = doc.createElement('input');
	dateInput.type = 'date';
	const saveBtn = doc.createElement('button');
	saveBtn.type = 'button';
	saveBtn.textContent = 'Save';
	const closeBtn = doc.createElement('button');
	closeBtn.type = 'button';
	closeBtn.textContent = 'Close';
	dialog.append(heading, dateInput, saveBtn, closeBtn);
	backdrop.append(dialog);
	panel.append(backdrop);

	let saving = false;
	const controller = mountAccessibleModal({
		overlay: backdrop,
		dialog,
		host: panel,
		opener,
		canDismiss: () => !saving,
	});

	assert.equal(dialog.getAttribute('role'), 'dialog');
	assert.equal(dialog.getAttribute('aria-modal'), 'true');
	assert.equal(dialog.getAttribute('aria-labelledby'), heading.id);
	assert.ok(heading.id.length > 0);
	assert.equal(overview.hasAttribute('inert'), true, 'background sibling is inert while modal is open');
	assert.equal(doc.activeElement, heading);

	// Shift+Tab from heading wraps to last control; Tab from last wraps to first.
	doc.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, cancelable: true }));
	assert.equal(doc.activeElement, closeBtn);
	doc.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Tab', shiftKey: false, cancelable: true }));
	assert.equal(doc.activeElement, dateInput);

	// Save lock blocks Escape and backdrop dismissal.
	saving = true;
	doc.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));
	backdrop.dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true }));
	assert.equal(controller.isOpen(), true);

	// Programmatic post-save close restores inert and returns focus to opener.
	saving = false;
	controller.close();
	assert.equal(overview.hasAttribute('inert'), false);
	assert.equal(doc.activeElement, opener);

	// Verify participant-web-app.mjs wires mountAccessibleModal and defaults closeParticipantDialog to restoreFocus = true.
	const source = readFileSync(new URL('../assets/participant-web-app.mjs', import.meta.url), 'utf8');
	assert.match(source, /import\s*\{[\s\S]*\bmountAccessibleModal\b[\s\S]*\}\s*from\s*"\.\/core"/);
	assert.match(source, /function closeParticipantDialog\(\{\s*restoreFocus = true\s*\}\s*=\s*\{\}\)/);
	assert.match(source, /participantDialogController = mountAccessibleModal\(/);
});

test('showConnectionState hides .clm-app-header when connected and restores it during privacy notice and disconnect', async () => {
	const notice = privacyNoticeFixture.mePending.privacyNotice;
	const root = new TestElement();
	root.dataset = { restRoot: `${origin}/wp-json/clm-mobile/v1/` };
	const appHeader = new TestElement();
	const participantTitle = new TestElement();
	const disconnectButton = new TestButtonElement();
	let meReads = 0;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['.clm-participant-shell', root],
			['.clm-app-header', appHeader],
			['#clm-participant-title', participantTitle],
			['#clm-disconnect', disconnectButton]
		],
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			const json = (payload, status = 200) => new Response(JSON.stringify(payload), {
				headers: { 'Content-Type': 'application/json' },
				status
			});
			if (pathname.endsWith('/me')) {
				meReads += 1;
				return json(meReads === 1 ? { ...participantProfile(), privacyNotice: notice } : participantProfile());
			}
			if (pathname.endsWith('/assignments')) return json(overviewResponse([overviewItem()]));
			if (pathname.endsWith('/messages')) return json({ messages: [] });
			if (pathname.endsWith('/territory-servant')) return json(territoryFixture.notServant);
			if (pathname.endsWith(`/${privacyNoticeFixture.routes.acknowledge.path.split('/v1/')[1]}`)) {
				return json(privacyNoticeFixture.acknowledged);
			}
			if (pathname.endsWith('/disconnect')) return json({ success: true });
			if (pathname.endsWith('/hall-duties') || pathname.endsWith('/inbox')) return json({ code: 'rest_no_route', message: 'No route.' }, 404);
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: () => root.children.some((node) => node.dataset?.clmPrivacyNotice === '1'),
		readyDescription: 'the privacy notice',
		temporaryPrefix: 'clm-participant-web-header-h1-'
	});
	try {
		// Privacy notice state: disconnected header is visible, connected panel is hidden.
		assert.equal(appHeader.hidden, false);
		assert.equal(harness.connectedPanel.hidden, true);
		const step = root.children.find((node) => node.dataset?.clmPrivacyNotice === '1');
		const readButton = descendants(step).find((node) => node.className === 'clm-button clm-button--primary');
		click(readButton, 'the notice button');

		// Connected participant state: disconnected header is hidden, connected panel is visible, focus lands on #clm-participant-title.
		await waitFor(() => harness.connectedPanel.hidden === false && participantTitle.focused === true, 'connected participant shell after privacy notice');
		assert.equal(appHeader.hidden, true);
		assert.equal(participantTitle.getAttribute('tabindex'), '-1');
		assert.equal(participantTitle.focused, true);

		// Disconnect returns to disconnected state: header is visible again, connected panel is hidden.
		click(disconnectButton, 'Disconnect this device');
		harness.confirmDialog('Disconnect');
		await waitFor(() => harness.connectedPanel.hidden === true && harness.pairingPanel.hidden === false, 'disconnected pairing shell');
		assert.equal(appHeader.hidden, false);
	} finally {
		await harness.close();
	}
});

test('showConnectionState retargets .clm-app-skip-link and clicking it focuses the active post-header target', async () => {
	const notice = privacyNoticeFixture.mePending.privacyNotice;
	const root = new TestElement();
	root.dataset = { restRoot: `${origin}/wp-json/clm-mobile/v1/` };
	const skipLink = new TestElement();
	skipLink.setAttribute('href', '#clm-participant-content');
	const disconnectedTarget = new TestElement();
	disconnectedTarget.setAttribute('tabindex', '-1');
	const participantMain = new TestElement();
	participantMain.setAttribute('tabindex', '-1');
	const disconnectButton = new TestButtonElement();
	let meReads = 0;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['.clm-participant-shell', root],
			['.clm-app-skip-link', skipLink],
			['#clm-participant-content', disconnectedTarget],
			['#clm-participant-main', participantMain],
			['#clm-disconnect', disconnectButton]
		],
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			const json = (payload, status = 200) => new Response(JSON.stringify(payload), {
				headers: { 'Content-Type': 'application/json' },
				status
			});
			if (pathname.endsWith('/me')) {
				meReads += 1;
				return json(meReads === 1 ? { ...participantProfile(), privacyNotice: notice } : participantProfile());
			}
			if (pathname.endsWith('/assignments')) return json(overviewResponse([overviewItem()]));
			if (pathname.endsWith('/messages')) return json({ messages: [] });
			if (pathname.endsWith('/territory-servant')) return json(territoryFixture.notServant);
			if (pathname.endsWith(`/${privacyNoticeFixture.routes.acknowledge.path.split('/v1/')[1]}`)) {
				return json(privacyNoticeFixture.acknowledged);
			}
			if (pathname.endsWith('/disconnect')) return json({ success: true });
			if (pathname.endsWith('/hall-duties') || pathname.endsWith('/inbox')) return json({ code: 'rest_no_route', message: 'No route.' }, 404);
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: () => root.children.some((node) => node.dataset?.clmPrivacyNotice === '1'),
		readyDescription: 'the privacy notice',
		temporaryPrefix: 'clm-participant-web-skip-link-'
	});
	try {
		// Privacy notice (launching: true): skip link points to #clm-participant-content and focuses it on click.
		assert.equal(skipLink.getAttribute('href'), '#clm-participant-content');
		click(skipLink, 'Skip to main content during privacy notice');
		assert.equal(disconnectedTarget.focused, true);
		assert.equal(participantMain.focused, false);

		const step = root.children.find((node) => node.dataset?.clmPrivacyNotice === '1');
		const readButton = descendants(step).find((node) => node.className === 'clm-button clm-button--primary');
		click(readButton, 'the notice button');

		// Connected participant state: skip link retargets to #clm-participant-main and focuses it on click.
		await waitFor(() => harness.connectedPanel.hidden === false, 'connected participant shell');
		assert.equal(skipLink.getAttribute('href'), '#clm-participant-main');
		disconnectedTarget.focused = false;
		click(skipLink, 'Skip to main content in participant mode');
		assert.equal(participantMain.focused, true);
		assert.equal(disconnectedTarget.focused, false);

		// Disconnected state: skip link returns to #clm-participant-content and focuses it on click.
		click(disconnectButton, 'Disconnect this device');
		harness.confirmDialog('Disconnect');
		await waitFor(() => harness.connectedPanel.hidden === true && harness.pairingPanel.hidden === false, 'disconnected pairing shell');
		assert.equal(skipLink.getAttribute('href'), '#clm-participant-content');
		participantMain.focused = false;
		click(skipLink, 'Skip to main content after disconnect');
		assert.equal(disconnectedTarget.focused, true);
		assert.equal(participantMain.focused, false);
	} finally {
		await harness.close();
	}
});

test('regular pioneer can opt in to prefill report hours and carry forward leftover minutes without leaking to delegated reports', async () => {
	const reports = ownReports('regular', (self) => {
		self.reports = [
			{ year: 2026, month: 11, due: true, dueFrom: '2026-12-01', report: null },
			{ year: 2026, month: 12, due: false, dueFrom: '2027-01-01', report: null }
		];
	});
	// Add a delegated person to confirm prefill is strictly gated to person.isSelf.
	reports.people.push({
		participantId: 'p-family',
		displayName: 'Grace Moyo',
		isSelf: false,
		pioneerStatus: 'regular',
		isContinuousAuxiliary: false,
		reports: [
			{ year: 2026, month: 11, due: true, dueFrom: '2026-12-01', report: null }
		]
	});

	const overview = structuredClone(pioneerHoursFixture.overview);
	// Give December 165 min (2 h 45 min) and 180 min credit to test the credit box + early-report carry-forward gating.
	const dec = overview.months.find((m) => m.year === 2026 && m.month === 12);
	dec.minutes = 165;
	dec.creditMinutes = 180;

	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports,
		answer: (route, options) => {
			if (route === 'pioneer-hours' && options.method === 'GET') return jsonResponse(overview);
			if (route === 'pioneer-hours/carry-forward' && options.method === 'POST') return jsonResponse(pioneerHoursFixture.carryForwardResponse);
			return undefined;
		},
		temporaryPrefix: 'clm-participant-pioneer-prefill-'
	});
	try {
		await harness.openReport();
		// Opening the Report view never eagerly reads pioneer hours.
		assert.equal(harness.state.requests.some((request) => request.route.startsWith('pioneer-hours')), false);

		const selfCard = reportCard(harness.reportContent, 'My field service report');
		const familyCard = reportCard(harness.reportContent, 'Report for Grace Moyo');
		assert.ok(selfCard);
		assert.ok(familyCard);

		// Delegated card never shows the prefill button.
		assert.equal(descendants(familyCard).filter((node) => node.dataset?.clmPioneerPrefill).length, 0);

		const selfPrefillButtons = descendants(selfCard).filter((node) => node.dataset?.clmPioneerPrefill);
		assert.equal(selfPrefillButtons.length, 2, 'one prefill button per own report month');

		// 1. November 2026 (due: true, 210 min -> 3 h, 30 min leftover).
		const novSection = selfCard.children.find((node) => node.className === 'clm-report-month' && node.children[0]?.textContent === 'November 2026');
		assert.ok(novSection);
		const novHours = descendants(novSection).find((node) => node.id?.endsWith('-hours'));
		const novShared = descendants(novSection).find((node) => node.type === 'checkbox');
		const novRemarks = descendants(novSection).find((node) => node.id?.endsWith('-remarks'));
		const novPrefill = descendants(novSection).find((node) => node.dataset?.clmPioneerPrefill);
		const novCarry = descendants(novSection).find((node) => node.dataset?.clmPioneerCarryForward);
		const novNote = descendants(novSection).find((node) => node.className?.includes('clm-report-pioneer-note'));

		novRemarks.value = 'Keep my note';
		assert.equal(novCarry.hidden, true);
		// The note is on the page, empty, before its first words, or VoiceOver does not read them.
		assert.equal(novNote.getAttribute('role'), 'status');
		assert.equal(novNote.hidden, false);
		assert.equal(novNote.textContent, '');

		novPrefill.dispatchEvent({ type: 'click' });
		await waitFor(() => novHours.value === '3', 'November hours prefilled from pioneer log');
		assert.equal(novShared.checked, true, 'sync() ticked shared in ministry');
		assert.equal(novRemarks.value, 'Keep my note', 'remarks must not be overwritten');
		assert.equal(novNote.hidden, false);
		assert.match(novNote.textContent, /3 hours.*30 min left over/);
		assert.equal(novCarry.hidden, false, 'Carry forward shown when leftover > 0 and due is true');

		const getReq = harness.state.requests.find((request) => request.route === 'pioneer-hours' && request.method === 'GET');
		assert.deepEqual(getReq.query, { serviceYear: '2027' });

		// Click Carry forward -> POST /pioneer-hours/carry-forward.
		novCarry.dispatchEvent({ type: 'click' });
		await waitFor(() => novCarry.hidden === true && novNote.textContent.includes('Carried 30 min forward to 1 December 2026.'), 'carry forward confirmation');
		// Said once, by the note beside the buttons: no second copy in the note by the bottom bar.
		assert.doesNotMatch(harness.toastText.textContent, /Carried/);
		assert.equal(novPrefill.focused, true, 'the focus goes from the button that left to the one beside the note');
		const postReq = harness.state.requests.find((request) => request.route === 'pioneer-hours/carry-forward' && request.method === 'POST');
		// The credit time has its own box, so WordPress is told not to count it among what is left over.
		assert.deepEqual(postReq.body, { year: 2026, month: 11, separateCredit: true });

		// 2. December 2026 (due: false, 165 min -> 2 h, 45 min leftover; 180 min credit -> its own box).
		const decSection = selfCard.children.find((node) => node.className === 'clm-report-month' && node.children[0]?.textContent === 'December 2026');
		assert.ok(decSection);
		const decHours = descendants(decSection).find((node) => node.id?.endsWith('-hours'));
		const decPrefill = descendants(decSection).find((node) => node.dataset?.clmPioneerPrefill);
		const decCarry = descendants(decSection).find((node) => node.dataset?.clmPioneerCarryForward);
		const decNote = descendants(decSection).find((node) => node.className?.includes('clm-report-pioneer-note'));

		decPrefill.dispatchEvent({ type: 'click' });
		await waitFor(() => decHours.value === '2', 'December hours prefilled from pioneer log');
		assert.equal(descendants(decSection).find((node) => node.id?.endsWith('-credit')).value, '3');
		assert.match(decNote.textContent, /Filled in 2 hours and 3 credit hours from your pioneer log\./);
		assert.match(decNote.textContent, /45 min left over/);
		assert.equal(decCarry.hidden, true, 'Carry forward stays hidden on early reports (due === false)');
	} finally {
		await harness.close();
	}
});

test('pioneer log prefill and carry-forward buttons restore keyboard focus across success, error, and toast dismissal', async () => {
	const overview = structuredClone(pioneerHoursFixture.overview);
	const novMonth = overview.months.find((month) => month.year === 2026 && month.month === 11);
	novMonth.minutes = 210; // 3 h 30 min -> 30 min leftover
	novMonth.creditMinutes = 0;

	let failPrefill = false;
	let failCarry = false;
	let prefillGate = null;
	let carryGate = null;

	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports: ownReports('regular', novemberOnly),
		answer: (route, options) => {
			if (route === 'pioneer-hours' && options.method === 'GET') {
				const gate = prefillGate;
				const shouldFail = failPrefill;
				return Promise.resolve(gate).then(() => (shouldFail
					? jsonResponse({ code: 'clm_internal', message: 'Log unavailable.' }, 409)
					: jsonResponse(overview)));
			}
			if (route === 'pioneer-hours/carry-forward' && options.method === 'POST') {
				const gate = carryGate;
				const shouldFail = failCarry;
				return Promise.resolve(gate).then(() => (shouldFail
					? jsonResponse({ code: 'clm_internal', message: 'Carry failed.' }, 409)
					: jsonResponse(pioneerHoursFixture.carryForwardResponse)));
			}
			return undefined;
		},
		temporaryPrefix: 'clm-participant-pioneer-prefill-focus-'
	});

	const body = new TestElement();
	let activeElement = body;
	const trackFocusAndDisableBlur = (el) => {
		el.isConnected = true;
		let disabled = el.disabled;
		Object.defineProperty(el, 'disabled', {
			configurable: true,
			get: () => disabled,
			set: (value) => {
				disabled = Boolean(value);
				if (disabled && activeElement === el) {
					activeElement = body;
				}
			}
		});
		el.focus = () => {
			el.focused = true;
			activeElement = el;
		};
	};
	globalThis.document.body = body;
	Object.defineProperty(globalThis.document, 'activeElement', {
		configurable: true,
		get: () => activeElement,
		set: (value) => { activeElement = value; }
	});
	trackFocusAndDisableBlur(harness.toast);
	trackFocusAndDisableBlur(harness.toastDismiss);

	try {
		await harness.openReport();
		const selfCard = reportCard(harness.reportContent, 'My field service report');
		const novSection = selfCard.children.find((node) => node.className === 'clm-report-month' && node.children[0]?.textContent === 'November 2026');
		const novPrefill = descendants(novSection).find((node) => node.dataset?.clmPioneerPrefill);
		const novCarry = descendants(novSection).find((node) => node.dataset?.clmPioneerCarryForward);
		const novNote = descendants(novSection).find((node) => node.className?.includes('clm-report-pioneer-note'));
		trackFocusAndDisableBlur(novPrefill);
		trackFocusAndDisableBlur(novCarry);

		// 1. prefillBtn error: focus drops to body while disabled, restores before focusToast(), and toast dismiss returns focus to prefillBtn.
		failPrefill = true;
		let releasePrefillError;
		prefillGate = new Promise((resolve) => { releasePrefillError = resolve; });
		novPrefill.focus();
		assert.equal(globalThis.document.activeElement, novPrefill);
		novPrefill.dispatchEvent({ type: 'click' });
		await waitFor(() => novPrefill.disabled === true, 'prefill error request enters busy state');
		assert.equal(globalThis.document.activeElement, body, 'disabling focused prefill button drops focus to body');
		releasePrefillError();
		await waitFor(() => harness.toastText.textContent === 'Log unavailable.' && !novPrefill.disabled, 'prefill error toast');
		assert.equal(globalThis.document.activeElement, harness.toast, 'error toast receives focus');
		harness.toastDismiss.dispatchEvent({ type: 'click', stopPropagation() {} });
		assert.equal(globalThis.document.activeElement, novPrefill, 'dismissing prefill error toast returns focus to prefillBtn');

		// 2. prefillBtn success: focus drops to body while disabled, then restores to prefillBtn.
		failPrefill = false;
		let releasePrefillSuccess;
		prefillGate = new Promise((resolve) => { releasePrefillSuccess = resolve; });
		novPrefill.focus();
		novPrefill.dispatchEvent({ type: 'click' });
		await waitFor(() => novPrefill.disabled === true, 'prefill success request enters busy state');
		assert.equal(globalThis.document.activeElement, body, 'disabling focused prefill button drops focus to body');
		releasePrefillSuccess();
		await waitFor(() => !novCarry.hidden && !novPrefill.disabled, 'prefill success completes');
		assert.equal(globalThis.document.activeElement, novPrefill, 'focus returns to prefillBtn on success');

		// 3. carryBtn error: focus drops to body while disabled, restores before focusToast(), and toast dismiss returns focus to carryBtn.
		failCarry = true;
		let releaseCarryError;
		carryGate = new Promise((resolve) => { releaseCarryError = resolve; });
		novCarry.focus();
		assert.equal(globalThis.document.activeElement, novCarry);
		novCarry.dispatchEvent({ type: 'click' });
		await waitFor(() => novCarry.disabled === true, 'carry error request enters busy state');
		assert.equal(globalThis.document.activeElement, body, 'disabling focused carry button drops focus to body');
		releaseCarryError();
		await waitFor(() => harness.toastText.textContent === 'Carry failed.' && !novCarry.disabled, 'carry error toast');
		assert.equal(globalThis.document.activeElement, harness.toast, 'carry error toast receives focus');
		assert.equal(novCarry.hidden, false);
		harness.toastDismiss.dispatchEvent({ type: 'click', stopPropagation() {} });
		assert.equal(globalThis.document.activeElement, novCarry, 'dismissing carry error toast returns focus to carryBtn');

		// 4. carryBtn success: hides carryBtn and moves focus to prefillBtn without pulling it back.
		failCarry = false;
		let releaseCarrySuccess;
		carryGate = new Promise((resolve) => { releaseCarrySuccess = resolve; });
		novCarry.focus();
		novCarry.dispatchEvent({ type: 'click' });
		await waitFor(() => novCarry.disabled === true, 'carry success request enters busy state');
		assert.equal(globalThis.document.activeElement, body, 'disabling focused carry button drops focus to body');
		releaseCarrySuccess();
		await waitFor(() => novCarry.hidden && novNote.textContent.includes('Carried 30 min forward'), 'carry success completes');
		assert.equal(globalThis.document.activeElement, novPrefill, 'focus moves to prefillBtn when carryBtn disappears');
	} finally {
		delete globalThis.document?.activeElement;
		delete globalThis.document?.body;
		await harness.close();
	}
});

/** The report form of one month on a person's card. */
function reportMonthForm(card, label) {
	const section = card.children.find((node) => node.className === 'clm-report-month' && node.children[0]?.textContent === label);
	return { section, box: (name) => descendants(section).find((node) => node.id?.endsWith(`-${name}`)) };
}

const novemberOnly = (self) => {
	self.reports = [{ year: 2026, month: 11, due: true, dueFrom: '2026-12-01', report: null }];
};

test('credit hours have a box of their own only when WordPress says so, and are sent only from it', async () => {
	for (const reportsCredit of [true, false]) {
		const reports = ownReports('regular', (self) => {
			novemberOnly(self);
			// An older plugin leaves the key out.
			if (!reportsCredit) delete self.reportsCredit;
		});
		assert.equal(reports.people.find((person) => person.isSelf).reportsCredit, reportsCredit ? true : undefined);
		const harness = await openOwnSectionHarness({
			me: pioneerHoursFixture.meNotEligible,
			reports,
			answer: (route, options) => (route === 'reports' && options.method === 'PUT' ? jsonResponse(reports) : undefined),
			temporaryPrefix: 'clm-participant-credit-box-'
		});
		try {
			await harness.openReport();
			const { section, box } = reportMonthForm(reportCard(harness.reportContent, 'My field service report'), 'November 2026');
			assert.equal(Boolean(box('credit')), reportsCredit);
			box('hours').value = '52';
			if (reportsCredit) box('credit').value = '12.5';
			const form = descendants(section).find((node) => node.className === 'clm-app-form clm-report-form');
			form.dispatchEvent({ type: 'submit', preventDefault() {} });
			const sent = () => harness.state.requests.find((request) => request.route === 'reports' && request.method === 'PUT');
			await waitFor(() => sent() !== undefined, 'the report to be sent');
			assert.equal(sent().body.hours, 52);
			if (reportsCredit) assert.equal(sent().body.creditHours, 12.5);
			else assert.equal('creditHours' in sent().body, false);
		} finally {
			await harness.close();
		}
	}
});

test('a special pioneer fills the report in from a log without a goal, asked for with totals=1', async () => {
	const overview = structuredClone(pioneerHoursFixture.totalsOverview);
	const november = overview.months.find((month) => month.year === 2026 && month.month === 11);
	november.minutes = 600;
	november.creditMinutes = 450;
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meTotals,
		reports: ownReports('special', novemberOnly),
		answer: (route, options) => (route === 'pioneer-hours' && options.method === 'GET' ? jsonResponse(overview) : undefined),
		temporaryPrefix: 'clm-participant-totals-prefill-'
	});
	try {
		await harness.openReport();
		assert.deepEqual(ownSectionButtons(harness.reportContent).map((node) => node.dataset.clmOwnSection), ['pioneer-hours']);
		const { section, box } = reportMonthForm(reportCard(harness.reportContent, 'My field service report'), 'November 2026');
		descendants(section).find((node) => node.dataset?.clmPioneerPrefill).dispatchEvent({ type: 'click' });
		await waitFor(() => box('hours').value === '10', 'the hours to be filled in');
		assert.equal(box('credit').value, '7.5');
		const read = harness.state.requests.find((request) => request.route === 'pioneer-hours' && request.method === 'GET');
		assert.deepEqual(read.query, { serviceYear: '2027', totals: '1' });
	} finally {
		await harness.close();
	}
});

test('with the credit box both boxes become what the log holds, and the note says which was emptied', async () => {
	const cases = [
		// Credit that was changed to ministry time in the log after the report was sent.
		{ saved: [45, 5], log: [3000, 0], boxes: ['50', ''], note: 'Filled in 50 hours from your pioneer log. No credit hours are logged, so that box was emptied.' },
		// An older version put the credit time into the hours: it comes out of them again.
		{ saved: [8, null], log: [0, 480], boxes: ['', '8'], note: 'Filled in 8 credit hours from your pioneer log. No ministry hours are logged, so that box was emptied.' },
		// A box that was empty already is not mentioned.
		{ saved: [45, null], log: [3000, 0], boxes: ['50', ''], note: 'Filled in 50 hours from your pioneer log.' },
		// Nothing logged at all is not a report of 0 hours.
		{ saved: [45, 5], log: [0, 0], boxes: ['45', '5'], note: 'No pioneer hours are logged for November 2026.' }
	];
	for (const { saved, log, boxes, note } of cases) {
		const overview = structuredClone(pioneerHoursFixture.overview);
		const november = overview.months.find((month) => month.year === 2026 && month.month === 11);
		[november.minutes, november.creditMinutes] = log;
		const reports = ownReports('regular', (self) => {
			novemberOnly(self);
			self.reports[0].report = {
				sharedInMinistry: true,
				bibleStudies: 0,
				auxiliaryPioneer: false,
				hours: saved[0],
				creditHours: saved[1],
				remarks: null,
				sentBy: 'you',
				locked: false
			};
		});
		const harness = await openOwnSectionHarness({
			me: pioneerHoursFixture.meEligible,
			reports,
			answer: (route, options) => {
				if (route === 'pioneer-hours' && options.method === 'GET') return jsonResponse(overview);
				if (route === 'reports' && options.method === 'PUT') return jsonResponse(reports);
				return undefined;
			},
			temporaryPrefix: 'clm-participant-both-boxes-'
		});
		try {
			await harness.openReport();
			const { section, box } = reportMonthForm(reportCard(harness.reportContent, 'My field service report'), 'November 2026');
			descendants(section).find((node) => node.dataset?.clmPioneerPrefill).dispatchEvent({ type: 'click' });
			const said = descendants(section).find((node) => node.className?.includes('clm-report-pioneer-note'));
			await waitFor(() => said.textContent !== '', 'the note');
			assert.equal(said.textContent, note);
			assert.deepEqual([box('hours').value, box('credit').value], boxes);
			// An emptied box is sent as none, openly, so WordPress empties it too.
			descendants(section).find((node) => node.className === 'clm-app-form clm-report-form').dispatchEvent({ type: 'submit', preventDefault() {} });
			const sent = () => harness.state.requests.find((request) => request.route === 'reports' && request.method === 'PUT');
			await waitFor(() => sent() !== undefined, 'the report to be sent');
			assert.deepEqual([sent().body.hours, sent().body.creditHours], boxes.map((value) => (value === '' ? null : Number(value))));
		} finally {
			await harness.close();
		}
	}
});

test('without the credit box, credit time from the log is never put into the hours', async () => {
	const overview = structuredClone(pioneerHoursFixture.overview);
	const november = overview.months.find((month) => month.year === 2026 && month.month === 11);
	november.minutes = 630;
	november.creditMinutes = 180;
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports: ownReports('regular', (self) => {
			novemberOnly(self);
			delete self.reportsCredit;
		}),
		answer: (route, options) => (route === 'pioneer-hours' && options.method === 'GET' ? jsonResponse(overview) : undefined),
		temporaryPrefix: 'clm-participant-older-credit-prefill-'
	});
	try {
		await harness.openReport();
		const { section, box } = reportMonthForm(reportCard(harness.reportContent, 'My field service report'), 'November 2026');
		descendants(section).find((node) => node.dataset?.clmPioneerPrefill).dispatchEvent({ type: 'click' });
		await waitFor(() => box('hours').value === '10', 'the hours to be filled in');
		assert.match(descendants(section).find((node) => node.className?.includes('clm-report-pioneer-note')).textContent, /Your credit time \(3 h\) is not included\./);
		// An older plugin counts the credit time among what is left over, so nothing is carried.
		assert.equal(descendants(section).find((node) => node.dataset?.clmPioneerCarryForward).hidden, true);
	} finally {
		await harness.close();
	}
});

test('non-pioneer never sees pioneer log prefill and August queries the previous service year', async () => {
	// 1. Non-pioneer sees no prefill button.
	const nonPioneer = await openOwnSectionHarness({
		me: pioneerHoursFixture.meNotEligible,
		reports: ownReports('none'),
		temporaryPrefix: 'clm-participant-non-pioneer-prefill-'
	});
	try {
		await nonPioneer.openReport();
		assert.equal(descendants(nonPioneer.reportContent).filter((node) => node.dataset?.clmPioneerPrefill).length, 0);
	} finally {
		await nonPioneer.close();
	}

	// 2. August 2026 in September queries serviceYear=2026.
	const reports = ownReports('regular', (self) => {
		self.reports = [
			{ year: 2026, month: 8, due: true, dueFrom: '2026-09-01', report: null }
		];
	});
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meEligible,
		reports,
		answer: (route, options) => {
			if (route === 'pioneer-hours' && options.method === 'GET') return jsonResponse(pioneerHoursFixture.overviewPreviousYear);
			return undefined;
		},
		temporaryPrefix: 'clm-participant-aug-service-year-'
	});
	try {
		await harness.openReport();
		const augPrefill = descendants(harness.reportContent).find((node) => node.dataset?.clmPioneerPrefill);
		const augHours = descendants(harness.reportContent).find((node) => node.id?.endsWith('-hours'));
		const augCarry = descendants(harness.reportContent).find((node) => node.dataset?.clmPioneerCarryForward);
		augPrefill.dispatchEvent({ type: 'click' });
		await waitFor(() => augHours.value === '6', 'August 2026 hours (360 min = 6 h) prefilled');
		const getReq = harness.state.requests.find((request) => request.route === 'pioneer-hours' && request.method === 'GET');
		assert.deepEqual(getReq.query, { serviceYear: '2026' });
		assert.equal(augCarry.hidden, true, 'No leftover minutes (360 % 60 === 0), so Carry forward stays hidden');
	} finally {
		await harness.close();
	}
});

test('an auxiliary pioneer fills in time in the ministry only, and nothing logged leaves the typed hours', async () => {
	const reports = ownReports('none', (self) => {
		self.isContinuousAuxiliary = true;
		self.reports = [
			{ year: 2026, month: 12, due: false, dueFrom: '2027-01-01', report: null },
			{ year: 2026, month: 11, due: true, dueFrom: '2026-12-01', report: null }
		];
	});
	const overview = structuredClone(pioneerHoursFixture.auxiliaryOverview);
	const harness = await openOwnSectionHarness({
		me: pioneerHoursFixture.meAuxiliary,
		reports,
		answer: (route, options) => {
			if (route === 'pioneer-hours' && options.method === 'GET') return jsonResponse(overview);
			return undefined;
		},
		temporaryPrefix: 'clm-participant-auxiliary-prefill-'
	});
	try {
		await harness.openReport();
		const sections = descendants(harness.reportContent).filter((node) => node.className === 'clm-report-month');
		const section = (title) => sections.find((node) => node.children[0]?.textContent === title);
		const hoursIn = (title) => descendants(section(title)).find((node) => node.id?.endsWith('-hours'));
		const prefillIn = (title) => descendants(section(title)).find((node) => node.dataset?.clmPioneerPrefill);
		const noteIn = (title) => descendants(section(title)).find((node) => node.className?.includes('clm-report-pioneer-note'));

		prefillIn('December 2026').dispatchEvent({ type: 'click' });
		await waitFor(() => hoursIn('December 2026').value === '6', 'December hours from the auxiliary log');
		const getReq = harness.state.requests.find((request) => request.route === 'pioneer-hours' && request.method === 'GET');
		assert.deepEqual(getReq.query, { serviceYear: '2027', auxiliary: '1' });

		hoursIn('November 2026').value = '7';
		prefillIn('November 2026').dispatchEvent({ type: 'click' });
		await waitFor(() => noteIn('November 2026').textContent === 'No pioneer hours are logged for November 2026.', 'nothing logged');
		assert.equal(hoursIn('November 2026').value, '7', 'nothing logged is never written as 0');
	} finally {
		await harness.close();
	}
});

test('a refresh announces its result without showing a note', async () => {
	const announcer = new TestElement();
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [['#clm-app-announcer', announcer]],
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			if (pathname.endsWith('/me')) return jsonResponse(participantProfile());
			if (pathname.endsWith('/assignments')) return jsonResponse(overviewResponse([]));
			if (pathname.endsWith('/messages')) return jsonResponse({ messages: [] });
			if (pathname.endsWith('/territory-servant')) return jsonResponse(territoryFixture.notServant);
			return jsonResponse({ code: 'clm_not_found', message: 'Not in this test.' }, 404);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'the overview to load',
		temporaryPrefix: 'clm-participant-web-announcer-'
	});
	try {
		assert.match(announcer.textContent, /^Updated /);
		assert.equal(harness.toast.hidden, true);
	} finally {
		await harness.close();
	}
});

/**
 * An Inbox with the two notices about waiting requests, on a publisher connection. `servant(load)`
 * answers each GET territory-servant, as an object or a Response. `state` can be changed meanwhile.
 */
function requestNoticeAnswers({ servant = null, readStatus = 200, extra = () => undefined } = {}) {
	const { items, unreadCount } = JSON.parse(readFileSync(
		new URL('../../../contracts/fixtures/mobile-inbox-v1.json', import.meta.url),
		'utf8'
	)).requestNotices;
	const state = { inbox: { ...inboxFixture, items, unreadCount }, servantLoads: 0 };
	const answer = (route, options) => {
		const special = extra(route, options, state);
		if (special !== undefined) return special;
		if (route === 'inbox') return jsonResponse(state.inbox);
		if (route.startsWith('inbox/') && options.method === 'POST' && readStatus === 404) {
			state.inbox = { ...state.inbox, items: [], unreadCount: 0, version: 'e'.repeat(32) };
			return jsonResponse({ code: 'clm_not_found', message: 'Notification not found.' }, 404);
		}
		if (route === 'territory-servant' && servant !== null) {
			state.servantLoads += 1;
			return Promise.resolve(servant(state.servantLoads)).then((body) => (body instanceof Response ? body : jsonResponse(body)));
		}
		return undefined;
	};
	return Object.assign(answer, { state });
}

const NOT_ANSWERED_HERE = 'This request cannot be answered on this connection. Answer it in WordPress, or in the app connected as an administrator.';
const CARD_REQUESTS_NOT_LOADED = 'The card requests could not be loaded. Check your connection and try again.';

/** An Inbox open on the two request notices, with a Territories view beside it. */
async function openRequestNotices(temporaryPrefix, answer) {
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const harness = await openInboxHarness({
		temporaryPrefix,
		extraElements: [['#clm-territories-content', territoriesContent]],
		answer
	});
	await waitFor(() => harness.inboxBadge.textContent === '2', 'the inbox badge');
	await waitFor(
		() => harness.requests.some((request) => request.route === 'territory-servant'),
		'the start-up territory-servant read'
	);
	await settle();
	const openInbox = async () => {
		harness.inboxNav.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.rows().length === 2, 'both notices');
	};
	await openInbox();
	return {
		...harness,
		territoriesContent,
		openInbox,
		openCardNotice: () => harness.rows()[1].dispatchEvent({ type: 'click' }),
		heading: () => descendants(territoriesContent).find((node) => node.id === 'clm-territory-requests-title'),
		servantReads: () => harness.requests.filter((request) => request.route === 'territory-servant').length,
		markedRead: () => harness.requests.filter((request) => request.method === 'POST' && request.route.startsWith('inbox/')).length
	};
}

test('a notice about a territory request opens the territory servant\'s Card requests, read again', async () => {
	let release = null;
	const harness = await openRequestNotices('clm-participant-inbox-card-request-', requestNoticeAnswers({
		// The request arrived after the start-up read: the first answer does not have it yet.
		servant: async (load) => {
			if (load === 2) await new Promise((resolve) => { release = resolve; });
			return { ...territoryFixture.servant, requests: load === 1 ? [] : territoryFixture.servant.requests };
		}
	}));
	try {
		assert.ok(nodeWithText(harness.inboxContent, 'Group 1 asked for Territory 11 (Oak Ridge).'));
		harness.openCardNotice();
		assert.equal(harness.title.textContent, 'Maps');
		assert.equal(harness.territoriesContent.hidden, false);
		assert.equal(harness.heading().focused, true, 'the focus is on Card requests, not at the top of the page');
		// Until WordPress answers, the list does not say that there are none.
		await waitFor(() => release !== null, 'the list read again');
		assert.ok(nodeWithText(harness.territoriesContent, 'Loading the card requests…'));
		assert.equal(nodeWithText(harness.territoriesContent, 'No open requests.'), undefined);
		release();
		await waitFor(() => articleWithTitle(harness.territoriesContent, 'Any free card') !== undefined, 'the new request');
		assert.equal(nodeWithText(harness.territoriesContent, 'Loading the card requests…'), undefined);
		await settle();
		assert.equal(harness.servantReads(), 2);
		assert.equal(harness.markedRead(), 1);
		assert.equal(harness.toastText.textContent, '', 'nothing needs saying');
	} finally {
		await harness.close();
	}
});

test('the reminder of a schedule that is not published opens the Schedule at its week and says where to publish it', async () => {
	const scheduleContent = new TestElement();
	scheduleContent.hidden = true;
	const draft = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-schedule-drafts-v1.json', import.meta.url), 'utf8')).inbox;
	const harness = await openInboxHarness({
		temporaryPrefix: 'clm-participant-inbox-schedule-draft-',
		extraElements: [['#clm-schedule-content', scheduleContent]],
		answer: (route) => {
			if (route === 'inbox') {
				return jsonResponse({ ...inboxFixture, unreadCount: 1, items: [{ ...inboxFixture.items[0], ...draft }] });
			}
			return route === 'schedule' ? jsonResponse(participantSchedule()) : undefined;
		}
	});
	try {
		await waitFor(() => harness.inboxBadge.textContent === '1', 'the inbox badge');
		harness.inboxNav.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.rows().length === 1, 'the reminder');
		harness.rows()[0].dispatchEvent({ type: 'click' });
		await waitFor(() => harness.toastText.textContent === 'A schedule cannot be published on this connection. Publish it in WordPress, or in the app connected as an administrator.', 'where to publish it');
		assert.equal(scheduleContent.hidden, false);
		assert.equal(harness.title.textContent, 'Schedule');
		assert.ok(descendants(scheduleContent).some((node) => node.textContent.includes('14') && node.textContent.includes('20')), 'the week of 15 January');
	} finally {
		await harness.close();
	}
});

test('a notice about a territory request closes the card that was open, and leads past the person\'s own cards', async () => {
	const answer = requestNoticeAnswers({
		servant: () => territoryFixture.servant,
		extra: (route) => {
			if (route === 'me') return jsonResponse({ ...participantProfile(), personalTerritories: true });
			if (route === 'my-territories') return jsonResponse(personalTerritoriesFixture.list);
			if (route === 'territory-servant/cards/terr-1') return jsonResponse({ ...territoryFixture.card, mapCard: null });
			return undefined;
		}
	});
	const harness = await openRequestNotices('clm-participant-inbox-card-open-', answer);
	try {
		const content = harness.territoriesContent;
		// Territory 1's map is open in Territories when the Inbox is opened over it.
		click(nodeWithText(cardArticle(content, 'Territory 1 · Hollybank'), 'Open card'), 'Open card');
		await waitFor(() => nodeWithText(content, 'Back to all cards') !== undefined, 'the open card');
		assert.equal(harness.heading(), undefined);
		await harness.openInbox();
		harness.openCardNotice();
		assert.equal(nodeWithText(content, 'Back to all cards'), undefined, 'the card makes way');
		assert.ok(nodeWithText(content, 'My territories'), 'her own cards are on the page too');
		assert.equal(harness.heading().focused, true, 'and the focus is on Card requests below them');
		globalThis.document.activeElement = harness.heading();
		const before = harness.heading();
		await waitFor(() => harness.heading() !== undefined && harness.heading() !== before, 'the list drawn again');
		assert.equal(harness.heading().focused, true, 'which keeps the focus when the list is drawn again');
		assert.ok(articleWithTitle(content, 'Any free card'));
		assert.equal(nodeWithText(content, 'Back to all cards'), undefined);
	} finally {
		delete globalThis.document?.activeElement;
		await harness.close();
	}
});

test('card requests that could not be read again say so instead of "No open requests."', async () => {
	const harness = await openRequestNotices('clm-participant-inbox-card-failed-', requestNoticeAnswers({
		servant: (load) => (load === 2 ? jsonResponse({ code: 'clm_internal', message: 'No.' }, 500) : { ...territoryFixture.servant, requests: [] })
	}));
	try {
		harness.openCardNotice();
		await waitFor(() => nodeWithText(harness.territoriesContent, CARD_REQUESTS_NOT_LOADED) !== undefined, 'the failure');
		assert.equal(nodeWithText(harness.territoriesContent, 'No open requests.'), undefined);
		assert.equal(harness.toastText.textContent, CARD_REQUESTS_NOT_LOADED);
		// The next refresh reads them, and only then is there nothing to answer.
		harness.refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => nodeWithText(harness.territoriesContent, 'No open requests.') !== undefined, 'the refreshed list');
		assert.equal(nodeWithText(harness.territoriesContent, CARD_REQUESTS_NOT_LOADED), undefined);
	} finally {
		await harness.close();
	}
});

test('a territory servant the page does not know yet is asked about first, and then gets the requests', async () => {
	// Ticked since the app started, or the start-up read failed.
	for (const [prefix, atStart] of [['ticked', () => territoryFixture.notServant], ['unread', () => jsonResponse({ code: 'clm_internal', message: 'No.' }, 500)]]) {
		const harness = await openRequestNotices(`clm-participant-inbox-card-${prefix}-`, requestNoticeAnswers({
			servant: (load) => (load === 1 ? atStart() : territoryFixture.servant)
		}));
		try {
			harness.openCardNotice();
			assert.equal(harness.title.textContent, 'Inbox', 'nothing is decided before WordPress has answered');
			assert.equal(harness.toastText.textContent, 'Loading the card requests…');
			await waitFor(() => harness.title.textContent === 'Maps', 'Maps');
			assert.ok(articleWithTitle(harness.territoriesContent, 'Any free card'));
			assert.equal(harness.heading().focused, true);
			assert.equal(harness.toastText.textContent, '');
			assert.equal(harness.servantReads(), 2);
			await waitFor(() => harness.markedRead() === 1, 'the notice marked read');
		} finally {
			await harness.close();
		}
	}
});

test('when WordPress cannot be asked, a card request notice stays unread and says to try again', async () => {
	let online = false;
	const harness = await openRequestNotices('clm-participant-inbox-card-offline-', requestNoticeAnswers({
		servant: () => (online ? territoryFixture.servant : jsonResponse({ code: 'clm_internal', message: 'No.' }, 500))
	}));
	try {
		harness.openCardNotice();
		await waitFor(() => harness.toastText.textContent === CARD_REQUESTS_NOT_LOADED, 'the failure');
		assert.equal(harness.title.textContent, 'Inbox');
		assert.equal(harness.markedRead(), 0);
		online = true;
		harness.openCardNotice();
		await waitFor(() => harness.title.textContent === 'Maps', 'Maps');
		await waitFor(() => harness.markedRead() === 1, 'the notice marked read');
	} finally {
		await harness.close();
	}
});

test('someone who left the Inbox while WordPress was asked stays where they went', async () => {
	let release = null;
	const harness = await openRequestNotices('clm-participant-inbox-card-left-', requestNoticeAnswers({
		servant: async (load) => {
			if (load === 1) return territoryFixture.notServant;
			await new Promise((resolve) => { release = resolve; });
			return territoryFixture.servant;
		}
	}));
	try {
		harness.openCardNotice();
		await waitFor(() => release !== null, 'the question');
		harness.overviewNav.dispatchEvent({ type: 'click' });
		release();
		await waitFor(() => harness.toastText.textContent === '', 'the answer');
		assert.equal(harness.title.textContent, 'Overview');
		assert.ok(articleWithTitle(harness.territoriesContent, 'Any free card'), 'Territories has the list for later');
	} finally {
		await harness.close();
	}
});

test('a notice a publisher connection cannot answer opens the Overview and says where to answer it', async () => {
	for (const [index, prefix] of [[0, 'part'], [1, 'card']]) {
		const harness = await openRequestNotices(`clm-participant-inbox-request-${prefix}-`, requestNoticeAnswers({ readStatus: 404 }));
		try {
			harness.rows()[index].dispatchEvent({ type: 'click' });
			await waitFor(() => harness.toastText.textContent === NOT_ANSWERED_HERE, 'where to answer it');
			assert.equal(harness.title.textContent, 'Overview');
			// The card's is asked about first: an overseer's second device is told only what WordPress says.
			assert.equal(harness.servantReads(), index === 0 ? 1 : 2);
			// Answered meanwhile: WordPress no longer has the notice, so the Inbox is read again.
			await waitFor(() => harness.inboxBadge.hidden === true, 'the badge to go');
		} finally {
			await harness.close();
		}
	}
});

test('answering a card request takes its unread notice off the badge, also when it was answered already', async () => {
	for (const [prefix, status] of [['declined', 200], ['late', 409]]) {
		const harness = await openRequestNotices(`clm-participant-inbox-badge-${prefix}-`, requestNoticeAnswers({
			servant: () => territoryFixture.servant,
			extra: (route, options, state) => {
				if (route !== 'territory-servant/requests/req-1/decline' || options.method !== 'POST') return undefined;
				// WordPress deletes the notices nobody has read, this person's too.
				state.inbox = { ...state.inbox, items: state.inbox.items.slice(0, 1), unreadCount: 1, version: 'e'.repeat(32) };
				return status === 200
					? jsonResponse(territoryFixture.declineResponse)
					: jsonResponse({ code: 'clm_request_not_open', message: 'This request was already answered.' }, 409);
			}
		}));
		try {
			const reads = harness.inboxReads().length;
			const request = articleWithTitle(harness.territoriesContent, 'Any free card');
			click(nodeWithText(request, 'Decline'), 'Decline');
			click(descendants(request).filter((node) => node.textContent === 'Decline').at(-1), 'the form\'s Decline');
			await waitFor(() => harness.inboxBadge.textContent === '1', 'the badge to follow');
			assert.equal(harness.inboxReads().length, reads + 1);
		} finally {
			await harness.close();
		}
	}
});

async function seedOfflineMapsInDb(indexedDb, connectionRecord, territoryIds, { includeByteSize = false } = {}) {
	const encoder = new TextEncoder();
	const encodeBase64url = (bytes) => Buffer.from(bytes).toString('base64url');
	const encrypt = async (keyName, plainBytes) => {
		const iv = webcrypto.getRandomValues(new Uint8Array(12));
		const aad = encoder.encode(`clm-participant-web-offline-map-v1\u0000${origin}\u0000${connectionRecord.deviceId}\u0000${keyName}`);
		const ciphertext = await webcrypto.subtle.encrypt(
			{ name: 'AES-GCM', iv, additionalData: aad, tagLength: 128 },
			connectionRecord.storageKey,
			plainBytes
		);
		return {
			iv: encodeBase64url(iv),
			ciphertext: encodeBase64url(new Uint8Array(ciphertext))
		};
	};
	const savedAt = Date.now();
	const cards = [];
	let mapPayloadBytes = 0;
	const openDb = () => new Promise((resolve, reject) => {
		const req = indexedDb.open('clm-participant-offline-v1', 2);
		req.onupgradeneeded = () => {
			const db = req.result;
			if (!db.objectStoreNames.contains('snapshots')) db.createObjectStore('snapshots');
			if (!db.objectStoreNames.contains('maps')) db.createObjectStore('maps');
		};
		req.onsuccess = () => resolve(req.result);
		req.onerror = () => reject(new Error('Failed to open offline DB'));
	});
	const putRecord = async (db, key, value) => new Promise((resolve) => {
		const tx = db.transaction('maps', 'readwrite');
		tx.oncomplete = () => resolve();
		tx.objectStore('maps').put(value, key);
	});
	const db = await openDb();
	try {
		for (const territoryId of territoryIds) {
			const jpeg = new Uint8Array(64);
			jpeg.set([0xff, 0xd8], 0);
			jpeg.set([0xff, 0xd9], 62);
			const revision = Buffer.from(await webcrypto.subtle.digest('SHA-256', jpeg)).toString('hex');
			const detail = {
				...territoryFixture.card,
				territoryId,
				code: territoryId.toUpperCase(),
				name: `Territory ${territoryId}`,
				mapCard: { ...territoryFixture.card.mapCard, byteSize: jpeg.length, revision }
			};
			const mapEnvelope = await encrypt(`map:${territoryId}`, jpeg);
			const byteSize = mapEnvelope.ciphertext.length + mapEnvelope.iv.length;
			mapPayloadBytes += byteSize;
			await putRecord(db, `map:${territoryId}`, {
				schema: 1,
				deviceId: connectionRecord.deviceId,
				territoryId,
				savedAt,
				byteSize,
				envelope: mapEnvelope
			});
			cards.push(includeByteSize ? { detail, savedAt, byteSize } : { detail, savedAt });
		}
		const indexBytes = encoder.encode(JSON.stringify({
			schema: 1,
			deviceId: connectionRecord.deviceId,
			cards
		}));
		const indexEnvelope = await encrypt('index', indexBytes);
		const indexByteSize = indexEnvelope.ciphertext.length + indexEnvelope.iv.length;
		await putRecord(db, 'index', {
			schema: 1,
			deviceId: connectionRecord.deviceId,
			savedAt,
			byteSize: indexByteSize,
			envelope: indexEnvelope
		});
		return { indexByteSize, mapPayloadBytes, totalMapBytes: indexByteSize + mapPayloadBytes };
	} finally {
		db.close();
	}
}

function instrumentIndexedDb(baseDb, hooks = {}) {
	return {
		...baseDb,
		open(dbName, version) {
			hooks.onOpen?.({ dbName, version });
			const req = baseDb.open(dbName, version);
			const wrapped = {
				result: null,
				onblocked: null,
				onerror: null,
				onsuccess: null,
				onupgradeneeded: null
			};
			const wrapDb = (db) => ({
				...db,
				transaction(storeNames, mode) {
					const tx = db.transaction(storeNames, mode);
					const fallbackStore = Array.isArray(storeNames) ? storeNames[0] : storeNames;
					return {
						get onabort() { return tx.onabort; },
						set onabort(fn) { tx.onabort = fn; },
						get oncomplete() { return tx.oncomplete; },
						set oncomplete(fn) { tx.oncomplete = fn; },
						get onerror() { return tx.onerror; },
						set onerror(fn) { tx.onerror = fn; },
						objectStore(name) {
							const storeName = name ?? fallbackStore;
							const store = tx.objectStore(storeName);
							return {
								...store,
								get(key) {
									if (hooks.onGet) {
										const gate = hooks.onGet({ dbName, storeName, key });
										if (gate && typeof gate.then === 'function') {
											const delayedReq = { result: undefined, onsuccess: null, onerror: null };
											gate.then(() => {
												const inner = store.get(key);
												inner.onsuccess = () => {
													delayedReq.result = inner.result;
													delayedReq.onsuccess?.();
												};
												inner.onerror = () => delayedReq.onerror?.();
											});
											return delayedReq;
										}
									}
									return store.get(key);
								},
								put(value, key) {
									if (hooks.onPut) {
										const gate = hooks.onPut({ dbName, storeName, key, value });
										if (gate && typeof gate.then === 'function') {
											gate.then(() => store.put(value, key));
											return;
										}
									}
									return store.put(value, key);
								},
								clear() {
									const gate = hooks.onClear?.({ dbName, storeName });
									if (gate && typeof gate.then === 'function') {
										gate.then(() => store.clear());
										return;
									}
									store.clear();
								},
								delete(key) {
									if (hooks.onDelete) {
										const gate = hooks.onDelete({ dbName, storeName, key });
										if (gate && typeof gate.then === 'function') {
											gate.then(() => store.delete(key));
											return;
										}
									}
									return store.delete(key);
								}
							};
						}
					};
				}
			});
			req.onupgradeneeded = () => {
				wrapped.result = wrapDb(req.result);
				wrapped.onupgradeneeded?.();
			};
			req.onsuccess = () => {
				wrapped.result = wrapped.result ?? wrapDb(req.result);
				wrapped.onsuccess?.();
			};
			req.onerror = () => wrapped.onerror?.();
			req.onblocked = () => wrapped.onblocked?.();
			return wrapped;
		}
	};
}

test('Overview renders and shows connected state while GET territory-servant and GET my-territories are held pending', async () => {
	let releaseServant = null;
	let releasePersonal = null;
	let servantStarted = false;
	let personalStarted = false;
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const territoriesNav = new TestElement();
	territoriesNav.hidden = true;
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['#clm-territories-content', territoriesContent],
			['#clm-territories-nav', territoriesNav]
		],
		fetchImpl: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') return jsonResponse({ ...participantProfile(), personalTerritories: true });
			if (route === 'assignments') {
				return jsonResponse(overviewResponse([
					overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' })
				]));
			}
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'inbox') return jsonResponse({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'territory-servant') {
				servantStarted = true;
				return new Promise((resolve) => {
					releaseServant = () => resolve(jsonResponse(territoryFixture.servant));
				});
			}
			if (route === 'my-territories') {
				personalStarted = true;
				return new Promise((resolve) => {
					releasePersonal = () => resolve(jsonResponse(personalTerritoriesFixture.list));
				});
			}
			throw new Error(`Unexpected participant web request: ${route}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'Overview to render while territory endpoints are pending',
		temporaryPrefix: 'clm-participant-overview-decoupled-territories-'
	});
	try {
		assert.equal(harness.connectedPanel.hidden, false, 'showConnectionState(true) already ran');
		assert.ok(harness.overviewContent.children.length > 0, 'renderOverview already ran');
		await waitFor(() => servantStarted && personalStarted, 'background territory requests to start');
		assert.equal(typeof releaseServant, 'function', 'territory-servant is still pending');
		assert.equal(typeof releasePersonal, 'function', 'my-territories is still pending');
		assert.equal(territoriesContent.children.length, 0, 'territories have not rendered before background requests settle');

		releaseServant();
		releasePersonal();
		await waitFor(
			() => territoriesNav.hidden === false && nodeWithText(territoriesContent, 'All cards') !== undefined,
			'Maps to update once background requests settle'
		);
	} finally {
		releaseServant?.();
		releasePersonal?.();
		await harness.close();
	}
});

test('Overview renders and shows connected state while IndexedDB snapshot writes and offline map pruning are delayed', async () => {
	const initialRecord = await validConnectedRecord();
	const baseDb = createIndexedDb(initialRecord);
	await seedOfflineMapsInDb(baseDb, initialRecord, ['terr-1', 'terr-stale']);
	const snapshotPutReleases = [];
	const mapPruneReleases = [];
	const delayedDb = instrumentIndexedDb(baseDb, {
		onPut({ dbName, storeName }) {
			if (dbName === 'clm-participant-offline-v1' && storeName === 'snapshots') {
				return new Promise((resolve) => snapshotPutReleases.push(resolve));
			}
			return null;
		},
		onDelete({ dbName, storeName, key }) {
			if (dbName === 'clm-participant-offline-v1' && storeName === 'maps' && key === 'map:terr-stale') {
				return new Promise((resolve) => mapPruneReleases.push(resolve));
			}
			return null;
		}
	});
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const territoriesNav = new TestElement();
	territoriesNav.hidden = true;
	const harness = await openStoredConnectionHarness({
		sharedIndexedDb: delayedDb,
		extraElements: [
			['#clm-territories-content', territoriesContent],
			['#clm-territories-nav', territoriesNav]
		],
		fetchImpl: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') return jsonResponse(participantProfile());
			if (route === 'assignments') {
				return jsonResponse(overviewResponse([
					overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' })
				]));
			}
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'inbox') return jsonResponse({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'territory-servant') return jsonResponse(territoryFixture.servant);
			throw new Error(`Unexpected participant web request: ${route}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'Overview to render before delayed IndexedDB writes complete',
		temporaryPrefix: 'clm-participant-overview-decoupled-idb-'
	});
	try {
		assert.equal(harness.connectedPanel.hidden, false, 'showConnectionState(true) ran before IndexedDB finished');
		assert.ok(harness.overviewContent.children.length > 0, 'renderOverview ran before IndexedDB finished');
		await waitFor(
			() => snapshotPutReleases.length === 3 && mapPruneReleases.length >= 1,
			'background snapshot writes and map pruning to block on IndexedDB'
		);
		assert.equal(baseDb.dumpStore('clm-participant-offline-v1', 'snapshots').size, 0, 'snapshots not yet committed');
		assert.equal(baseDb.dumpStore('clm-participant-offline-v1', 'maps').has('map:terr-stale'), true, 'stale map not yet deleted');

		for (const release of snapshotPutReleases) release();
		for (const release of mapPruneReleases) release();
		await waitFor(
			() => baseDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('assignments')
				&& baseDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('participant')
				&& baseDb.dumpStore('clm-participant-offline-v1', 'snapshots').has('messages')
				&& !baseDb.dumpStore('clm-participant-offline-v1', 'maps').has('map:terr-stale'),
			'background IndexedDB writes and map pruning to finish'
		);
	} finally {
		for (const release of snapshotPutReleases) release();
		for (const release of mapPruneReleases) release();
		await harness.close();
	}
});

test('the Overview renders before slow territory fetches and 10 offline maps finish', async () => {
	const initialRecord = await validConnectedRecord();
	const baseDb = createIndexedDb(initialRecord);
	const tenMapIds = Array.from({ length: 10 }, (_, index) => (index === 0 ? 'terr-1' : `terr-old-${index}`));
	await seedOfflineMapsInDb(baseDb, initialRecord, tenMapIds);
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const territoriesNav = new TestElement();
	territoriesNav.hidden = true;
	let territoryRequestsFinishedAt = 0;
	// Slower than any Overview, on however busy a machine: they answer once it has rendered.
	const territoryRequests = held();
	const harness = await openStoredConnectionHarness({
		sharedIndexedDb: baseDb,
		extraElements: [
			['#clm-territories-content', territoriesContent],
			['#clm-territories-nav', territoriesNav]
		],
		fetchImpl: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') return jsonResponse({ ...participantProfile(), personalTerritories: true });
			if (route === 'assignments') {
				return jsonResponse(overviewResponse([
					overviewItem({ id: 'service:one', occurrenceDate: '2030-01-12', type: 'service', bucket: 'thisWeek' })
				]));
			}
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'inbox') return jsonResponse({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'territory-servant') {
				await territoryRequests.released;
				territoryRequestsFinishedAt = performance.now();
				return jsonResponse(territoryFixture.servant);
			}
			if (route === 'my-territories') {
				await territoryRequests.released;
				territoryRequestsFinishedAt = performance.now();
				return jsonResponse(personalTerritoriesFixture.list);
			}
			throw new Error(`Unexpected participant web request: ${route}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'Overview to render before the territory requests finish',
		temporaryPrefix: 'clm-participant-overview-benchmark-'
	});
	const overviewRenderedAt = performance.now();
	try {
		assert.equal(territoryRequestsFinishedAt, 0, 'Overview rendered before the territory requests completed');
		assert.equal(baseDb.dumpStore('clm-participant-offline-v1', 'maps').has('map:terr-old-9'), true, 'and before the maps were pruned');

		territoryRequests.release();
		await waitFor(
			() => territoryRequestsFinishedAt > 0
				&& territoriesNav.hidden === false
				&& !baseDb.dumpStore('clm-participant-offline-v1', 'maps').has('map:terr-old-9')
				&& baseDb.dumpStore('clm-participant-offline-v1', 'maps').has('map:terr-1'),
			'background territory fetches and 10-map pruning to complete'
		);
		assert.ok(
			overviewRenderedAt < territoryRequestsFinishedAt,
			'Overview rendered strictly before territory requests settled'
		);
	} finally {
		territoryRequests.release();
		await harness.close();
	}
});

test('syncAllowedOfflineMaps calls readOfflineMapIndex once instead of twice when retaining maps', async () => {
	const initialRecord = await validConnectedRecord();
	const baseDb = createIndexedDb(initialRecord);
	await seedOfflineMapsInDb(baseDb, initialRecord, ['terr-1', 'terr-stale']);
	let mapIndexReads = 0;
	const countedDb = instrumentIndexedDb(baseDb, {
		onGet({ dbName, storeName, key }) {
			if (dbName === 'clm-participant-offline-v1' && storeName === 'maps' && key === 'index') {
				mapIndexReads += 1;
			}
			return null;
		}
	});
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const territoriesNav = new TestElement();
	territoriesNav.hidden = true;
	const harness = await openStoredConnectionHarness({
		sharedIndexedDb: countedDb,
		extraElements: [
			['#clm-territories-content', territoriesContent],
			['#clm-territories-nav', territoriesNav]
		],
		fetchImpl: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') return jsonResponse(participantProfile());
			if (route === 'assignments') return jsonResponse(overviewResponse([]));
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'inbox') return jsonResponse({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'territory-servant') return jsonResponse(territoryFixture.servant);
			throw new Error(`Unexpected participant web request: ${route}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated') && territoriesContent.children.length > 0,
		readyDescription: 'territories and offline map sync to settle',
		temporaryPrefix: 'clm-participant-offline-map-single-decrypt-'
	});
	try {
		await waitFor(
			() => !baseDb.dumpStore('clm-participant-offline-v1', 'maps').has('map:terr-stale'),
			'stale map to be pruned'
		);
		await settle();
		assert.equal(mapIndexReads, 1, 'syncAllowedOfflineMaps should read and decrypt the offline map index only once');
		assert.equal(baseDb.dumpStore('clm-participant-offline-v1', 'maps').has('map:terr-1'), true);
	} finally {
		await harness.close();
	}
});

test('disconnecting while background territory and snapshot tasks are in flight prevents stale mutations', async () => {
	const initialRecord = await validConnectedRecord();
	const baseDb = createIndexedDb(initialRecord);
	const subtitle = new TestSubtitleElement();
	const snapshotCheckReleases = [];
	const delayedDb = instrumentIndexedDb(baseDb, {
		onGet({ dbName, storeName, key }) {
			if (
				subtitle.textContent.includes('Updated')
				&& snapshotCheckReleases.length === 0
				&& dbName === 'clm-participant-web-v1'
				&& storeName === 'state'
				&& key === 'connection'
			) {
				return new Promise((resolve) => snapshotCheckReleases.push(resolve));
			}
			return null;
		}
	});
	let releaseServant = null;
	let releasePersonal = null;
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const territoriesNav = new TestElement();
	territoriesNav.hidden = true;
	const harness = await openStoredConnectionHarness({
		sharedIndexedDb: delayedDb,
		extraElements: [
			['#clm-participant-subtitle', subtitle],
			['#clm-territories-content', territoriesContent],
			['#clm-territories-nav', territoriesNav]
		],
		fetchImpl: async (url, options) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') return jsonResponse({ ...participantProfile(), personalTerritories: true });
			if (route === 'assignments') return jsonResponse(overviewResponse([]));
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'inbox') return jsonResponse({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'disconnect' && options.method === 'POST') return jsonResponse({ success: true });
			if (route === 'territory-servant') {
				return new Promise((resolve) => {
					releaseServant = () => resolve(jsonResponse(territoryFixture.servant));
				});
			}
			if (route === 'my-territories') {
				return new Promise((resolve) => {
					releasePersonal = () => resolve(jsonResponse(personalTerritoriesFixture.list));
				});
			}
			throw new Error(`Unexpected participant web request: ${route}`);
		},
		ready: ({ subtitle: readySubtitle }) => readySubtitle.textContent.includes('Updated'),
		readyDescription: 'Overview to render before disconnect',
		temporaryPrefix: 'clm-participant-disconnect-stale-bg-'
	});
	try {
		await waitFor(
			() => typeof releaseServant === 'function'
				&& typeof releasePersonal === 'function'
				&& snapshotCheckReleases.length === 1,
			'background territory and snapshot tasks to be in flight'
		);
		harness.disconnectButton.dispatchEvent({ type: 'click' });
		harness.confirmDialog('Disconnect');
		await waitFor(() => harness.message.textContent === 'This web app has been disconnected.', 'disconnect to complete');

		releaseServant();
		releasePersonal();
		for (const release of snapshotCheckReleases) release();
		await settle();

		assert.equal(territoriesNav.hidden, true, 'stale territory response must not restore Territories nav');
		assert.deepEqual(territoriesContent.children, [], 'stale territory response must not render Territories');
		assert.equal(baseDb.dumpStore('clm-participant-offline-v1', 'snapshots').size, 0, 'snapshots store remains empty');
		assert.equal(baseDb.dumpStore('clm-participant-offline-v1', 'maps').size, 0, 'maps store remains empty');
	} finally {
		releaseServant?.();
		releasePersonal?.();
		for (const release of snapshotCheckReleases) release();
		await harness.close();
	}
});

test('starting a second refresh prevents stale background territory responses from overwriting newer state', async () => {
	let servantCalls = 0;
	let personalCalls = 0;
	let releaseFirstServant = null;
	let releaseFirstPersonal = null;
	const firstServant = {
		...territoryFixture.servant,
		portfolio: {
			...territoryFixture.servant.portfolio,
			cards: territoryFixture.servant.portfolio.cards.map((card, index) => (
				index === 0 ? { ...card, locality: 'Stale Refresh Locality' } : card
			))
		}
	};
	const secondServant = {
		...territoryFixture.servant,
		portfolio: {
			...territoryFixture.servant.portfolio,
			cards: territoryFixture.servant.portfolio.cards.map((card, index) => (
				index === 0 ? { ...card, locality: 'Fresh Refresh Locality' } : card
			))
		}
	};
	const firstPersonal = {
		...personalTerritoriesFixture.list,
		cards: personalTerritoriesFixture.list.cards.map((card, index) => (
			index === 0 ? { ...card, locality: 'Stale Personal Locality' } : card
		))
	};
	const secondPersonal = {
		...personalTerritoriesFixture.list,
		cards: personalTerritoriesFixture.list.cards.map((card, index) => (
			index === 0 ? { ...card, locality: 'Fresh Personal Locality' } : card
		))
	};
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const territoriesNav = new TestElement();
	territoriesNav.hidden = true;
	const refreshButton = new TestButtonElement();
	const hasText = (text) => descendants(territoriesContent).some((node) => node.textContent.includes(text));
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['#clm-territories-content', territoriesContent],
			['#clm-territories-nav', territoriesNav],
			['#clm-refresh', refreshButton]
		],
		fetchImpl: async (url) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') return jsonResponse({ ...participantProfile(), personalTerritories: true });
			if (route === 'assignments') return jsonResponse(overviewResponse([]));
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'hall-duties') return jsonResponse({}, 404);
			if (route === 'inbox') return jsonResponse({ items: [], unreadCount: 0, version: 'a'.repeat(64) });
			if (route === 'territory-servant') {
				servantCalls += 1;
				if (servantCalls === 1) {
					return new Promise((resolve) => {
						releaseFirstServant = () => resolve(jsonResponse(firstServant));
					});
				}
				return jsonResponse(secondServant);
			}
			if (route === 'my-territories') {
				personalCalls += 1;
				if (personalCalls === 1) {
					return new Promise((resolve) => {
						releaseFirstPersonal = () => resolve(jsonResponse(firstPersonal));
					});
				}
				return jsonResponse(secondPersonal);
			}
			throw new Error(`Unexpected participant web request: ${route}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'first Overview to render',
		temporaryPrefix: 'clm-participant-second-refresh-stale-bg-'
	});
	try {
		await waitFor(
			() => typeof releaseFirstServant === 'function' && typeof releaseFirstPersonal === 'function',
			'first refresh territory requests to be in flight'
		);
		refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(
			() => hasText('Fresh Refresh Locality') && hasText('Fresh Personal Locality'),
			'second refresh territories to render'
		);

		releaseFirstServant();
		releaseFirstPersonal();
		await settle();

		assert.equal(hasText('Fresh Refresh Locality'), true, 'newer servant state is preserved');
		assert.equal(hasText('Fresh Personal Locality'), true, 'newer personal territories state is preserved');
		assert.equal(hasText('Stale Refresh Locality'), false, 'stale servant response was ignored');
		assert.equal(hasText('Stale Personal Locality'), false, 'stale personal response was ignored');
	} finally {
		releaseFirstServant?.();
		releaseFirstPersonal?.();
		await harness.close();
	}
});

/** An answer, or a write, that waits until release() is called. */
function held() {
	let release;
	const released = new Promise((resolve) => {
		release = resolve;
	});
	return { released, release };
}

function mapIn(root) {
	return descendants(root).find((node) => node.className === 'clm-territory-map');
}

/** Offline, with the downloaded map of terr-1 open in Territories; `state.answer` answers the next refresh. */
async function openSavedMapHarness(temporaryPrefix, me = participantProfile()) {
	const state = { answer: () => undefined };
	const harness = await openOfflineStoreHarness({
		servant: territoryFixture.servant,
		answer: (route, options) => state.answer(route, options) ?? (route === 'me' ? jsonResponse(me) : undefined),
		temporaryPrefix
	});
	await harness.saveMaps();
	await harness.goOffline();
	harness.show('territories');
	click(nodeWithText(harness.territoriesContent, 'Open saved map'), 'Open saved map');
	await waitFor(() => mapIn(harness.territoriesContent) !== undefined, 'the saved map');
	harness.net.offline = false;
	harness.net.requests.length = 0;
	return Object.assign(harness, {
		state,
		asked: (route) => harness.net.requests.filter((request) => request.route === route).length
	});
}

test('a saved map open when a refresh works again stays open until WordPress answers which cards there are', async () => {
	const servantRead = held();
	const harness = await openSavedMapHarness('clm-participant-saved-map-kept-');
	const content = harness.territoriesContent;
	try {
		harness.state.answer = (route) => (route === 'territory-servant'
			? servantRead.released.then(() => jsonResponse(territoryFixture.servant))
			: undefined);
		const map = mapIn(content);
		harness.refresh();
		await waitFor(() => harness.asked('territory-servant') === 1, 'the Overview to be refreshed');
		assert.match(harness.subtitle.textContent, /Updated/);
		assert.equal(content.hidden, false, 'Territories stays open');
		assert.equal(harness.overviewContent.hidden, true);
		assert.equal(harness.territoriesNav.hidden, false);
		assert.equal(mapIn(content), map, 'the card stays as it is');

		// The saved maps still work meanwhile, from this device.
		click(nodeWithText(content, 'Back to downloaded cards'), 'Back to downloaded cards');
		click(nodeWithText(content, 'Open saved map'), 'Open saved map');
		await waitFor(() => mapIn(content) !== undefined, 'the saved map opened again');
		assert.equal(harness.net.requests.some((request) => request.route.startsWith('territory-servant/cards/')), false);

		servantRead.release();
		await waitFor(() => nodeWithText(content, 'Back to all cards') !== undefined, 'the servant tools');
		assert.equal(content.hidden, false);
		assert.ok(mapIn(content), 'on the same card, with its map');
		assert.ok(nodeWithText(content, 'Mark returned'));
		assert.equal(harness.maps().has('map:terr-1'), true);
	} finally {
		servantRead.release();
		await harness.close();
	}
});

test('a saved map goes, with its page, once WordPress answers that there are no cards for this person', async () => {
	const harness = await openSavedMapHarness('clm-participant-saved-map-ended-');
	try {
		harness.state.answer = (route) => (route === 'territory-servant' ? jsonResponse(territoryFixture.notServant) : undefined);
		harness.refresh();
		await waitFor(() => harness.territoriesContent.hidden === true, 'Territories to be left');
		assert.equal(harness.overviewContent.hidden, false);
		assert.equal(harness.territoriesNav.hidden, true);
		assert.deepEqual(harness.territoriesContent.children, []);
		await waitFor(() => harness.maps().size === 0, 'the saved maps to be erased');
	} finally {
		await harness.close();
	}
});

test('a saved map stays when the refresh could not ask which cards there are', async () => {
	const harness = await openSavedMapHarness('clm-participant-saved-map-unanswered-');
	try {
		harness.state.answer = (route) => (route === 'territory-servant'
			? jsonResponse({ code: 'internal_error', message: 'Try again.' }, 500)
			: undefined);
		const map = mapIn(harness.territoriesContent);
		harness.refresh();
		await waitFor(() => harness.asked('territory-servant') === 1, 'the Overview to be refreshed');
		await settle();
		assert.equal(harness.territoriesContent.hidden, false);
		assert.equal(mapIn(harness.territoriesContent), map);
		assert.equal(harness.maps().has('map:terr-1'), true);
	} finally {
		await harness.close();
	}
});

test('a saved map stays open until both lists are here, and opening Territories sends no second read', async () => {
	const servantRead = held();
	const harness = await openSavedMapHarness('clm-participant-saved-map-both-lists-', { ...participantProfile(), personalTerritories: true });
	const content = harness.territoriesContent;
	try {
		harness.state.answer = (route) => {
			if (route === 'territory-servant') return servantRead.released.then(() => jsonResponse(territoryFixture.servant));
			if (route === 'my-territories') return jsonResponse(personalTerritoriesFixture.list);
			return undefined;
		};
		const map = mapIn(content);
		harness.refresh();
		await waitFor(() => harness.asked('my-territories') === 1, 'the Overview to be refreshed');
		harness.show('territories');
		await settle();
		assert.equal(mapIn(content), map, 'the card stays as it is');
		assert.equal(nodeWithText(content, 'Loading your territory cards…'), undefined);
		servantRead.release();
		await waitFor(() => nodeWithText(content, 'Back to all cards') !== undefined, 'the servant tools');
		assert.ok(mapIn(content), 'on the same card, with its map');
		assert.equal(harness.asked('my-territories'), 1);
	} finally {
		servantRead.release();
		await harness.close();
	}
});

test('the own cards read again after being offline do not erase the servant\'s saved maps', async () => {
	const servantRead = held();
	const harness = await openSavedMapHarness('clm-participant-saved-map-own-cards-', { ...participantProfile(), personalTerritories: true });
	try {
		// The refresh could not read the own cards, so the tab does; whether this is the territory servant is not known yet.
		harness.state.answer = (route) => {
			if (route === 'territory-servant') return servantRead.released.then(() => jsonResponse(territoryFixture.servant));
			if (route === 'my-territories') {
				return harness.asked(route) === 1
					? jsonResponse({ code: 'internal_error', message: 'Try again.' }, 500)
					: jsonResponse({ ...personalTerritoriesFixture.list, cards: [], requests: [] });
			}
			return undefined;
		};
		harness.show('overview');
		harness.refresh();
		await waitFor(() => harness.asked('territory-servant') === 1, 'the Overview to be refreshed');
		await waitFor(() => {
			harness.show('territories');
			return harness.asked('my-territories') === 2;
		}, 'the tab to ask for the own cards');
		await waitFor(() => nodeWithText(harness.territoriesContent, 'My territories') !== undefined, 'the own cards');
		await settle();
		assert.equal(harness.maps().has('map:terr-1'), true);
		servantRead.release();
		await waitFor(() => nodeWithText(harness.territoriesContent, 'Mark returned') !== undefined, 'the servant tools, on the card that was open');
		assert.equal(harness.maps().has('map:terr-1'), true);
	} finally {
		servantRead.release();
		await harness.close();
	}
});

test('a background answer from before a change does not undo the change, and saved maps follow the newer list', async () => {
	const lateRead = held();
	const initialRecord = await validConnectedRecord();
	const sharedIndexedDb = createIndexedDb(initialRecord);
	const territoriesContent = new TestElement();
	territoriesContent.hidden = true;
	const refreshButton = new TestButtonElement();
	let servantLoads = 0;
	const given = servantWith((servant) => {
		servant.cardStates[2] = { ...servant.cardStates[2], issuable: false, holder: { type: 'group', name: 'Group 2', since: '2030-01-01', isYou: false } };
	});
	const harness = await openStoredConnectionHarness({
		sharedIndexedDb,
		extraElements: [['#clm-territories-content', territoriesContent], ['#clm-refresh', refreshButton]],
		fetchImpl: async (url, options) => {
			const route = new URL(String(url)).pathname.replace(/^.*\/clm-mobile\/v1\//, '');
			if (route === 'me') return jsonResponse(participantProfile());
			if (route === 'assignments') return jsonResponse(overviewResponse([]));
			if (route === 'messages') return jsonResponse({ messages: [] });
			if (route === 'territory-servant/requests/req-2/approve' && options.method === 'POST') return jsonResponse(territoryFixture.approveResponse);
			if (route === 'territory-servant') {
				const load = ++servantLoads;
				// The second refresh gets no answer, so what WordPress last said is not known; the third is late.
				if (load === 2) return jsonResponse({ code: 'internal_error', message: 'Try again.' }, 503);
				if (load === 3) await lateRead.released;
				return jsonResponse(load === 4 ? given : territoryFixture.servant);
			}
			return jsonResponse({}, 404);
		},
		ready: () => territoriesContent.children.length > 0,
		readyDescription: 'the territory servant tools',
		temporaryPrefix: 'clm-participant-late-servant-answer-'
	});
	const maps = () => sharedIndexedDb.dumpStore('clm-participant-offline-v1', 'maps');
	try {
		refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.toastText.textContent.includes('so they show the last list'), 'the refresh without an answer');
		await seedOfflineMapsInDb(sharedIndexedDb, initialRecord, ['terr-1', 'terr-stale']);
		refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => servantLoads === 3, 'the late read to be asked for');

		click(nodeWithText(articleWithTitle(territoriesContent, 'Territory 3 · Knoll · Business'), 'Approve'), 'Approve');
		click(descendants(articleWithTitle(territoriesContent, 'Territory 3 · Knoll · Business')).filter((node) => node.textContent === 'Approve').at(-1), 'the form\'s Approve');
		await waitFor(() => servantLoads === 4 && nodeWithText(territoriesContent, 'Out: Group 2 since 1 Jan 2030') !== undefined, 'the card given out');

		lateRead.release();
		await waitFor(() => !maps().has('map:terr-stale'), 'the saved map of a card no longer listed to go');
		await settle();
		assert.ok(nodeWithText(territoriesContent, 'Out: Group 2 since 1 Jan 2030'), 'the card stays given out');
		assert.equal(maps().has('map:terr-1'), true);
	} finally {
		lateRead.release();
		await harness.close();
	}
});

test('a background answer from before the servant tools ended does not bring them back', async () => {
	const lateRead = held();
	const harness = await openTerritoryHarness({
		answer: () => jsonResponse({ code: 'clm_territory_servant_required', message: 'Only territory servants can do this.' }, 403),
		servantAnswer: (load) => (load === 2 ? lateRead.released.then(() => null) : null),
		temporaryPrefix: 'clm-participant-late-servant-ended-'
	});
	try {
		harness.refresh();
		await waitFor(() => harness.calls.servantLoads === 2, 'the late read to be asked for');
		click(nodeWithText(cardArticle(harness.territoriesContent, 'Territory 1 · Hollybank'), 'Open card'), 'Open card');
		await waitFor(() => harness.toastText.textContent === 'This device can no longer manage territories.', 'the end of the tools');
		lateRead.release();
		await settle();
		assert.equal(harness.territoriesNav.hidden, true);
		assert.deepEqual(harness.territoriesContent.children, []);
	} finally {
		lateRead.release();
		await harness.close();
	}
});

test('a background "not a servant" from before a card request notice was opened does not take the requests away', async () => {
	const lateRead = held();
	const harness = await openRequestNotices('clm-participant-late-not-servant-', requestNoticeAnswers({
		servant: async (load) => {
			if (load > 1) return territoryFixture.servant;
			await lateRead.released;
			return territoryFixture.notServant;
		}
	}));
	try {
		harness.openCardNotice();
		await waitFor(() => articleWithTitle(harness.territoriesContent, 'Any free card') !== undefined, 'the card requests');
		lateRead.release();
		await settle();
		assert.equal(harness.title.textContent, 'Maps');
		assert.ok(articleWithTitle(harness.territoriesContent, 'Any free card'));
	} finally {
		lateRead.release();
		await harness.close();
	}
});

test('turning the saved copy off while the app is still loading keeps what WordPress then answers', async () => {
	const firstRead = held();
	const harness = await openOfflineStoreHarness({
		servant: territoryFixture.servant,
		answer: (route) => (route === 'me' ? firstRead.released.then(() => jsonResponse(participantProfile())) : undefined),
		ready: () => true,
		temporaryPrefix: 'clm-participant-opt-out-while-loading-'
	});
	try {
		await waitFor(() => harness.net.requests.some((request) => request.route === 'me'), 'the app to load');
		harness.show('settings');
		const toggle = harness.keepCopyToggle();
		toggle.checked = false;
		toggle.dispatchEvent({ type: 'change' });
		// Nothing is saved yet, so there is nothing to ask about.
		await waitFor(() => harness.toastText.textContent === 'Offline copy turned off.', 'the saved copy to be turned off');

		firstRead.release();
		await waitFor(() => harness.subtitle.textContent.includes('Updated'), 'the Overview');
		assert.ok(harness.overviewContent.children.length > 0, 'the Overview is drawn');
		await waitFor(() => harness.territoriesNav.hidden === false, 'Maps in the bottom bar');
		assert.ok(nodeWithText(harness.territoriesContent, 'All cards'));
		await settle();
		assert.equal(harness.snapshots().size, 0, 'and nothing is saved');
		assert.equal(harness.maps().size, 0);
	} finally {
		firstRead.release();
		await harness.close();
	}
});

test('a saved copy or a list of maps still being written when everything is erased is not kept', async () => {
	const writes = [];
	const hold = { on: false };
	const harness = await openOfflineStoreHarness({
		servant: territoryFixture.servant,
		instrument: (indexedDb) => instrumentIndexedDb(indexedDb, {
			onPut({ dbName, storeName, key }) {
				if (!hold.on || dbName !== 'clm-participant-offline-v1' || !['assignments', 'participant', 'index'].includes(key)) return null;
				const write = held();
				writes.push({ storeName, key, ...write });
				return write.released;
			}
		}),
		assignments: () => overviewResponse([overviewItem({ title: hold.on ? 'A new part' : 'Bible Reading' })]),
		temporaryPrefix: 'clm-participant-erase-while-saving-'
	});
	try {
		await waitFor(() => harness.snapshots().has('participant') && harness.snapshots().has('assignments'), 'the first saved copy');
		await seedOfflineMapsInDb(harness.sharedIndexedDb, harness.sharedIndexedDb.storedValue(), ['terr-1', 'terr-stale']);
		hold.on = true;
		harness.refresh();
		// The refresh saves the new Overview, and writes the list again without the map of a card no longer listed.
		await waitFor(() => ['assignments', 'index'].every((key) => writes.some((write) => write.key === key)), 'both writes to be on their way');
		harness.show('settings');
		const toggle = harness.keepCopyToggle();
		toggle.checked = false;
		toggle.dispatchEvent({ type: 'change' });
		await waitFor(() => harness.asksToErase(), 'the question');
		assert.ok(harness.snapshots().size > 0, 'nothing is erased before the answer');
		harness.confirmDialog('Turn off and erase');
		await waitFor(() => harness.toastText.textContent === 'Offline copy turned off. Saved copy and downloaded maps erased.', 'everything to be erased');

		for (const write of writes) write.release();
		await waitFor(() => harness.snapshots().size === 0 && harness.maps().size === 0, 'what was still being written to go');
		await settle();
		assert.equal(harness.snapshots().size, 0);
		assert.equal(harness.maps().size, 0);
	} finally {
		for (const write of writes) write.release();
		await harness.close();
	}
});

test('a refresh still running when WordPress refuses the connection is not shown or saved', async () => {
	const lateRead = held();
	const erase = held();
	let refused = false;
	const harness = await openInboxHarness({
		answer: (route) => {
			if (!refused) return undefined;
			if (route === 'me') return lateRead.released.then(() => jsonResponse(participantProfile()));
			if (route === 'assignments') return jsonResponse(overviewResponse([overviewItem({ title: 'A new part' })]));
			if (route === 'token/refresh') return jsonResponse(refreshedSession());
			if (route === 'inbox') return authFailedResponse();
			return undefined;
		},
		temporaryPrefix: 'clm-participant-refused-while-refreshing-'
	});
	const snapshots = () => harness.indexedDb.dumpStore('clm-participant-offline-v1', 'snapshots');
	try {
		await waitFor(() => harness.inboxBadge.textContent === '3' && snapshots().size === 3, 'the app and its saved copy');
		let erasing = false;
		harness.indexedDb.open = instrumentIndexedDb({ ...harness.indexedDb }, {
			onClear({ storeName }) {
				if (storeName !== 'snapshots') return null;
				erasing = true;
				return erase.released;
			}
		}).open;
		refused = true;
		harness.requests.length = 0;
		harness.refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.requests.some((request) => request.route === 'me'), 'the refresh to be asked for');
		// The Inbox, read again meanwhile, is refused.
		harness.inboxNav.dispatchEvent({ type: 'click' });
		harness.refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => erasing, 'the saved copy to be erased');

		lateRead.release();
		await settle();
		assert.equal(nodeWithText(harness.overviewContent, 'A new part'), undefined, 'the refresh draws nothing');
		erase.release();
		await waitFor(() => snapshots().size === 0, 'the saved copy to be gone');
		await settle();
		assert.equal(snapshots().size, 0);
		assert.deepEqual(harness.overviewContent.children, []);
	} finally {
		lateRead.release();
		erase.release();
		await harness.close();
	}
});

test('activating a More menu item hides the More view and moves focus to #clm-participant-title', async () => {
	const participantTitle = new TestElement();
	const moreContent = new TestElement();
	moreContent.hidden = true;
	const settingsContent = new TestElement();
	settingsContent.hidden = true;
	const settingsActions = new TestElement();
	settingsActions.hidden = true;
	const moreNav = new TestButtonElement();
	moreNav.dataset = { clmView: 'more' };
	const overviewNav = new TestButtonElement();
	overviewNav.dataset = { clmView: 'overview' };
	const harness = await openStoredConnectionHarness({
		initialRecord: await validConnectedRecord(),
		extraElements: [
			['#clm-participant-title', participantTitle],
			['#clm-more-content', moreContent],
			['#clm-settings-content', settingsContent],
			['#clm-settings-actions', settingsActions],
		],
		viewButtons: [overviewNav, moreNav],
		fetchImpl: async (url) => {
			const pathname = new URL(String(url)).pathname;
			const json = (payload, status = 200) => new Response(JSON.stringify(payload), {
				headers: { 'Content-Type': 'application/json' },
				status,
			});
			if (pathname.endsWith('/me')) return json({ ...participantProfile(), canManageShepherding: true });
			if (pathname.endsWith('/assignments')) return json(overviewResponse([overviewItem()]));
			if (pathname.endsWith('/messages')) return json({ messages: [] });
			if (pathname.endsWith('/territory-servant')) return json(territoryFixture.notServant);
			if (pathname.endsWith('/hall-duties') || pathname.endsWith('/inbox') || pathname.endsWith('/away-dates')) {
				return json({ code: 'rest_no_route', message: 'No route.' }, 404);
			}
			throw new Error(`Unexpected participant web request: ${pathname}`);
		},
		ready: ({ subtitle }) => subtitle.textContent.includes('Updated'),
		readyDescription: 'connected participant shell with More navigation',
		temporaryPrefix: 'clm-participant-more-focus-',
	});
	try {
		await waitFor(() => harness.overviewContent.children.length > 0, 'initial overview render');
		click(moreNav, 'More nav');
		assert.equal(moreContent.hidden, false);
		assert.equal(participantTitle.textContent, 'More');

		const settingsItem = descendants(moreContent).find((node) => node.className === 'clm-more-item' && nodeWithText(node, 'Settings') !== undefined);
		assert.ok(settingsItem, 'Settings item is rendered in More menu');
		participantTitle.focused = false;
		globalThis.document.activeElement = settingsItem;
		click(settingsItem, 'Settings from More');

		assert.equal(moreContent.hidden, true);
		assert.equal(settingsContent.hidden, false);
		assert.equal(participantTitle.textContent, 'Settings');
		assert.equal(participantTitle.getAttribute('tabindex'), '-1');
		assert.equal(participantTitle.focused, true);
	} finally {
		delete globalThis.document?.activeElement;
		await harness.close();
	}
});

function boardNotice(overrides = {}) {
	return {
		id: 'notice-1',
		title: 'Accounts',
		body: 'The accounts report was read.',
		category: 'accounts',
		isPinned: false,
		isStanding: false,
		audienceType: 'all',
		audienceGroupId: null,
		audienceLabel: 'All publishers',
		authorName: 'Josh Rowan',
		createdAt: '2026-12-01 09:00:00',
		updatedAt: null,
		expiresAt: '2100-01-01 09:00:00',
		mine: false,
		attachments: [],
		...overrides
	};
}

test('the saved copy has the notices still showing, never one for the elders', async () => {
	let offline = false;
	const soon = new Date(Date.now() + 60_000).toISOString().slice(0, 19).replace('T', ' ');
	const harness = await openInboxHarness({
		answer: (route) => {
			if (offline) throw new TypeError('Failed to fetch');
			if (route !== 'messages') return undefined;
			return jsonResponse({
				messages: [
					boardNotice(),
					boardNotice({ id: 'notice-2', title: 'Elders only', body: 'A private matter', audienceType: 'elders', audienceLabel: 'Elders' }),
					boardNotice({ id: 'notice-3', title: 'Ending', body: 'Until a moment from now', expiresAt: soon }),
					boardNotice({ id: 'notice-4', title: 'Standing', body: 'Always here', isStanding: true, expiresAt: '9999-12-31 23:59:59' })
				],
				canSend: false,
				version: 'a'.repeat(32)
			});
		},
		temporaryPrefix: 'clm-participant-board-saved-'
	});
	const snapshots = () => harness.indexedDb.dumpStore('clm-participant-offline-v1', 'snapshots');
	let restoreClock = () => {};
	try {
		assert.equal(harness.requests.find((request) => request.route === 'messages').search, '?board=1', 'without it WordPress sends the shortened list for older apps');
		const board = harness.notices.open();
		for (const title of ['Accounts', 'Elders only', 'Ending', 'Standing']) {
			assert.ok(nodeWithText(board, title), title);
		}
		await waitFor(() => snapshots().size === 3, 'the saved copy');
		const record = snapshots().get('messages');
		const plain = new TextDecoder().decode(await webcrypto.subtle.decrypt(
			{
				name: 'AES-GCM',
				iv: Buffer.from(record.envelope.iv, 'base64url'),
				additionalData: new TextEncoder().encode(`clm-participant-web-offline-snapshot-v1\u0000${origin}\u0000new-device\u0000messages`),
				tagLength: 128
			},
			harness.indexedDb.storedValue().storageKey,
			Buffer.from(record.envelope.ciphertext, 'base64url')
		));
		assert.ok(plain.includes('The accounts report was read.'));
		assert.ok(!plain.includes('A private matter'), 'a notice for the elders stays off the device');

		restoreClock = clockAhead(61_000);
		offline = true;
		harness.refreshButton.dispatchEvent({ type: 'click' });
		await waitFor(() => harness.toastText.textContent === 'Offline — showing saved copy.', 'the saved copy to show');
		assert.equal(board.hidden, false, 'the Notice board stays open');
		assert.ok(descendants(board).some((node) => node.className === 'clm-offline-banner'));
		assert.ok(nodeWithText(board, 'Accounts'));
		assert.ok(nodeWithText(board, 'Standing'));
		assert.equal(nodeWithText(board, 'Elders only'), undefined);
		assert.equal(nodeWithText(board, 'Ending'), undefined, 'its last day has passed');
		assert.deepEqual(
			descendants(harness.overviewContent).filter((node) => node.className === 'clm-top-notice-title').map((node) => node.textContent),
			['Accounts', 'Standing']
		);
	} finally {
		restoreClock();
		await harness.close();
	}
});

test('choosing a category of the notice board keeps the focus on it', async () => {
	const harness = await openInboxHarness({
		answer: (route) => (route === 'messages'
			? jsonResponse({
				messages: [boardNotice(), boardNotice({ id: 'notice-2', title: 'A letter', body: 'A letter was read.', category: 'letters' })],
				canSend: false,
				version: 'a'.repeat(32)
			})
			: undefined),
		temporaryPrefix: 'clm-participant-board-chips-'
	});
	const chip = () => descendants(harness.notices.content).find((node) => node.dataset?.clmOverviewControl === 'notices-letters');
	try {
		harness.notices.open();
		const before = chip();
		assert.ok(before, 'the categories');
		globalThis.document.activeElement = before;
		before.dispatchEvent({ type: 'click' });
		assert.notEqual(chip(), before, 'the board is drawn again');
		assert.equal(chip().focused, true, 'someone using a keyboard or VoiceOver stays where they were');
		assert.equal(nodeWithText(harness.notices.content, 'The accounts report was read.'), undefined);
		assert.ok(nodeWithText(harness.notices.content, 'A letter'));
	} finally {
		delete globalThis.document?.activeElement;
		await harness.close();
	}
});

test('a notice opens with its files, and a file goes to the share sheet', async () => {
	const shared = [];
	const pdf = new TextEncoder().encode('%PDF-1.7 letter');
	const long = 'All of this long letter. '.repeat(20).trim();
	let refuseShare = true;
	const harness = await openInboxHarness({
		answer: (route) => {
			if (route === 'messages') {
				return jsonResponse({
					messages: [
						boardNotice({ body: long, attachments: [{ id: 'file-1', fileName: 'Letter März.pdf', mimeType: 'application/pdf', byteSize: pdf.length, createdAt: '2026-12-01 09:00:00' }] }),
						boardNotice({ id: 'notice-2', title: 'Short', body: 'All of it is here.' })
					],
					canSend: false,
					version: 'a'.repeat(32)
				});
			}
			if (route === 'messages/notice-1/attachments/file-1') return new Response(pdf.slice(), { headers: { 'Content-Type': 'application/pdf' } });
			return undefined;
		},
		navigatorExtras: {
			canShare: ({ files }) => files.length === 1,
			share: async ({ files }) => {
				if (refuseShare) {
					refuseShare = false;
					throw Object.assign(new Error('Needs a tap'), { name: 'NotAllowedError' });
				}
				shared.push({ name: files[0].name, type: files[0].type, text: await files[0].text() });
			}
		},
		temporaryPrefix: 'clm-participant-board-file-'
	});
	try {
		const board = harness.notices.open();
		assert.equal(descendants(board).filter((node) => node.className === 'clm-board-open-btn').length, 1, 'a short notice has nothing more to open');
		click(nodeWithText(board, 'Open notice and files'), 'Open notice and files');
		assert.ok(nodeWithText(harness.connectedPanel, long), 'the whole text');
		assert.ok(nodeWithText(harness.connectedPanel, 'PDF document (15 B)'));

		const fileReads = () => harness.requests.filter((request) => request.route.includes('/attachments/')).length;
		const openBtn = nodeWithText(harness.connectedPanel, 'Open');
		openBtn.focused = false;
		globalThis.document.activeElement = openBtn;
		openBtn.dispatchEvent({ type: 'click' });
		// Simulate browser dropping focus to body when the button disables while fetching.
		globalThis.document.activeElement = globalThis.document.body ?? null;
		await waitFor(() => nodeWithText(harness.connectedPanel, 'The file is ready. Tap to open.') && !openBtn.disabled, 'the second tap to be asked for');
		assert.equal(openBtn.focused, true, 'focus returns to Open after async fetch resolves');
		assert.equal(openBtn.textContent, 'Tap to open');
		assert.equal(openBtn.getAttribute('aria-label'), 'Tap to open PDF document');
		assert.match(openBtn.className, /\bclm-button--primary\b/);
		openBtn.dispatchEvent({ type: 'click' });
		await waitFor(() => shared.length === 1, 'the share sheet');
		assert.deepEqual(shared, [{ name: 'Letter März.pdf', type: 'application/pdf', text: '%PDF-1.7 letter' }]);
		assert.equal(fileReads(), 1, 'the second tap uses the file already here');
		await waitFor(() => openBtn.textContent === 'Open', 'the button to reset after the second tap');
		assert.equal(openBtn.getAttribute('aria-label'), 'Open PDF document');
		assert.equal(openBtn.className, 'clm-notice-attachment-btn');
	} finally {
		delete globalThis.document?.activeElement;
		await harness.close();
	}
});

test('participant noticeFileButton restores focus on fetch failure, respects moved focus, and skips restoration if dialog closed', async () => {
	const pdf = Buffer.from('%PDF-1.7 letter', 'utf8');
	let resolveFetch = null;
	const harness = await openInboxHarness({
		answer: (route) => {
			if (route === 'messages') {
				return jsonResponse({
					messages: [
						boardNotice({
							body: 'Body text',
							attachments: [{ id: 'file-1', fileName: 'Fail.pdf', mimeType: 'application/pdf', byteSize: pdf.length, createdAt: '2026-12-01 09:00:00' }]
						})
					],
					canSend: false,
					version: 'a'.repeat(32)
				});
			}
			if (route === 'messages/notice-1/attachments/file-1') {
				return new Promise((resolve) => { resolveFetch = resolve; });
			}
			return undefined;
		},
		temporaryPrefix: 'clm-participant-board-file-focus-'
	});
	try {
		const board = harness.notices.open();
		click(nodeWithText(board, 'Open notice and files'), 'Open notice and files');
		const openBtn = nodeWithText(harness.connectedPanel, 'Open');
		const closeBtn = nodeWithText(harness.connectedPanel, 'Close');

		// 1. Fetch failure restores focus to Open when focus dropped to body.
		resolveFetch = null;
		openBtn.focused = false;
		globalThis.document.activeElement = openBtn;
		openBtn.dispatchEvent({ type: 'click' });
		globalThis.document.activeElement = globalThis.document.body ?? null;
		await waitFor(() => typeof resolveFetch === 'function', 'first fetch started');
		resolveFetch(jsonResponse({ code: 'unavailable', message: 'Download failed.' }, 500));
		await waitFor(() => !openBtn.disabled, 'fetch failure');
		assert.equal(openBtn.textContent, 'Open');
		assert.equal(openBtn.focused, true, 'focus returns to Open after fetch fails');

		// 2. User moving focus to Close while fetching is not stolen back.
		resolveFetch = null;
		openBtn.focused = false;
		globalThis.document.activeElement = openBtn;
		openBtn.dispatchEvent({ type: 'click' });
		globalThis.document.activeElement = closeBtn;
		await waitFor(() => typeof resolveFetch === 'function', 'second fetch started');
		resolveFetch(jsonResponse({ code: 'unavailable', message: 'Download failed.' }, 500));
		await waitFor(() => !openBtn.disabled, 'second fetch failure');
		assert.equal(openBtn.focused, false, 'focus moved to Close is not stolen');

		// 3. Closing the dialog while fetching prevents restoring focus to the detached Open button.
		resolveFetch = null;
		openBtn.focused = false;
		globalThis.document.activeElement = openBtn;
		openBtn.dispatchEvent({ type: 'click' });
		globalThis.document.activeElement = globalThis.document.body ?? null;
		await waitFor(() => typeof resolveFetch === 'function', 'third fetch started');
		closeBtn.dispatchEvent({ type: 'click' });
		resolveFetch(jsonResponse({ code: 'unavailable', message: 'Download failed.' }, 500));
		await waitFor(() => !openBtn.disabled, 'third fetch failure after dialog close');
		assert.equal(openBtn.focused, false, 'focus is not restored to Open after dialog closes');
	} finally {
		delete globalThis.document?.activeElement;
		await harness.close();
	}
});

function servantWithCards(territoryIds) {
	return {
		...territoryFixture.servant,
		portfolio: {
			...territoryFixture.servant.portfolio,
			cards: territoryIds.map((territoryId, index) => ({
				...territoryFixture.servant.portfolio.cards[0],
				territoryId,
				number: index + 1
			}))
		},
		cardStates: territoryIds.map((territoryId) => ({
			...territoryFixture.servant.cardStates[0],
			territoryId
		})),
		requests: []
	};
}

test('offlineStorageStats reads 0 map blobs and opens offline DB once when index entries contain byteSize', async () => {
	let offlineOpens = 0;
	let mapBlobReads = 0;
	let indexReads = 0;
	const territoryIds = Array.from({ length: 12 }, (_, index) => `terr-${index + 1}`);
	const harness = await openOfflineStoreHarness({
		servant: servantWithCards(territoryIds),
		instrument: (indexedDb) => instrumentIndexedDb(indexedDb, {
			onOpen({ dbName }) {
				if (dbName === 'clm-participant-offline-v1') offlineOpens += 1;
			},
			onGet({ dbName, storeName, key }) {
				if (dbName !== 'clm-participant-offline-v1' || storeName !== 'maps') return null;
				if (key === 'index') indexReads += 1;
				if (typeof key === 'string' && key.startsWith('map:')) mapBlobReads += 1;
				return null;
			}
		}),
		temporaryPrefix: 'clm-participant-offline-stats-indexed-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments') && harness.snapshots().has('participant'), 'initial snapshots');
		await settle();
		const seeded = await seedOfflineMapsInDb(harness.sharedIndexedDb, harness.sharedIndexedDb.storedValue(), territoryIds, { includeByteSize: true });
		offlineOpens = 0;
		mapBlobReads = 0;
		indexReads = 0;

		harness.show('settings');
		const expectedMapsText = `Downloaded maps (12): ${formatOfflineBytes(seeded.totalMapBytes)}`;
		await waitFor(
			() => descendants(harness.settingsContent).some((node) => node.textContent.includes(expectedMapsText)),
			`storage summary to include ${expectedMapsText}`
		);
		await settle();
		assert.equal(mapBlobReads, 0, 'offlineStorageStats must not read any map:<territoryId> blob records');
		assert.equal(indexReads, 1, 'offlineStorageStats must read the map index record only once');
		assert.ok(offlineOpens <= 1, `expected at most 1 offline IndexedDB open, saw ${offlineOpens}`);
	} finally {
		await harness.close();
	}
});

test('saveOfflineMap and refreshOfflineMapDetail persist byteSize in index so Settings stats skip map blobs', async () => {
	let offlineOpens = 0;
	let mapBlobReads = 0;
	const harness = await openOfflineStoreHarness({
		servant: territoryFixture.servant,
		instrument: (indexedDb) => instrumentIndexedDb(indexedDb, {
			onOpen({ dbName }) {
				if (dbName === 'clm-participant-offline-v1') offlineOpens += 1;
			},
			onGet({ dbName, storeName, key }) {
				if (dbName === 'clm-participant-offline-v1' && storeName === 'maps' && typeof key === 'string' && key.startsWith('map:')) {
					mapBlobReads += 1;
				}
				return null;
			}
		}),
		temporaryPrefix: 'clm-participant-offline-stats-save-refresh-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments'), 'initial snapshot');
		// First save exercises saveOfflineMap; second save exercises refreshOfflineMapDetail for the unchanged revision.
		await harness.saveMaps();
		await harness.saveMaps();
		await settle();

		const mapsStore = harness.maps();
		const expectedMapBytes = (mapsStore.get('index')?.byteSize ?? 0) + (mapsStore.get('map:terr-1')?.byteSize ?? 0);
		assert.ok(expectedMapBytes > 0);
		offlineOpens = 0;
		mapBlobReads = 0;

		harness.show('settings');
		const expectedMapsText = `Downloaded maps (1): ${formatOfflineBytes(expectedMapBytes)}`;
		await waitFor(
			() => descendants(harness.settingsContent).some((node) => node.textContent.includes(expectedMapsText)),
			`storage summary to include ${expectedMapsText}`
		);
		await settle();
		assert.equal(mapBlobReads, 0, 'renewed map index entry should retain byteSize and avoid blob reads');
		assert.ok(offlineOpens <= 1, `expected at most 1 offline IndexedDB open, saw ${offlineOpens}`);
	} finally {
		await harness.close();
	}
});

test('offlineStorageStats computes exact totals for legacy index entries without byteSize and backfills them', async () => {
	let offlineOpens = 0;
	let mapBlobReads = 0;
	let indexWrites = 0;
	const territoryIds = ['terr-1', 'terr-2', 'terr-3'];
	const harness = await openOfflineStoreHarness({
		servant: servantWithCards(territoryIds),
		instrument: (indexedDb) => instrumentIndexedDb(indexedDb, {
			onOpen({ dbName }) {
				if (dbName === 'clm-participant-offline-v1') offlineOpens += 1;
			},
			onGet({ dbName, storeName, key }) {
				if (dbName === 'clm-participant-offline-v1' && storeName === 'maps' && typeof key === 'string' && key.startsWith('map:')) {
					mapBlobReads += 1;
				}
				return null;
			},
			onPut({ dbName, storeName, key }) {
				if (dbName === 'clm-participant-offline-v1' && storeName === 'maps' && key === 'index') {
					indexWrites += 1;
				}
				return null;
			}
		}),
		temporaryPrefix: 'clm-participant-offline-stats-legacy-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments') && harness.snapshots().has('participant'), 'initial snapshots');
		await settle();
		const seeded = await seedOfflineMapsInDb(harness.sharedIndexedDb, harness.sharedIndexedDb.storedValue(), territoryIds);
		offlineOpens = 0;
		mapBlobReads = 0;
		indexWrites = 0;

		harness.show('settings');
		const expectedMapsText = `Downloaded maps (3): ${formatOfflineBytes(seeded.totalMapBytes)}`;
		await waitFor(
			() => descendants(harness.settingsContent).some((node) => node.textContent.includes(expectedMapsText)),
			`legacy storage summary to include ${expectedMapsText}`
		);
		assert.equal(mapBlobReads, 3, 'legacy index entries without byteSize fall back to reading map records once');
		await waitFor(() => indexWrites >= 1, 'legacy byteSize backfill to write updated index');
		await settle();

		// Subsequent Settings open uses the backfilled byteSize with 0 map blob reads and 1 IndexedDB open.
		offlineOpens = 0;
		mapBlobReads = 0;
		harness.show('overview');
		harness.show('settings');
		const updatedIndexBytes = harness.maps().get('index')?.byteSize ?? 0;
		const postBackfillText = `Downloaded maps (3): ${formatOfflineBytes(updatedIndexBytes + seeded.mapPayloadBytes)}`;
		await waitFor(
			() => descendants(harness.settingsContent).some((node) => node.textContent.includes(postBackfillText)),
			`post-backfill storage summary to include ${postBackfillText}`
		);
		await settle();
		assert.equal(mapBlobReads, 0, 'backfilled index entries should skip map blob reads on subsequent stats calls');
		assert.ok(offlineOpens <= 1, `expected at most 1 offline IndexedDB open after backfill, saw ${offlineOpens}`);
	} finally {
		await harness.close();
	}
});

test('a map list the storage totals cannot read is read again in its turn, so maps saved since then stay', async () => {
	let indexReads = 0;
	let onSecondIndexRead = null;
	const territoryIds = ['terr-1', 'terr-2', 'terr-3'];
	const harness = await openOfflineStoreHarness({
		servant: servantWithCards(territoryIds),
		instrument: (indexedDb) => instrumentIndexedDb(indexedDb, {
			onGet({ dbName, storeName, key }) {
				if (dbName !== 'clm-participant-offline-v1' || storeName !== 'maps' || key !== 'index') return null;
				indexReads += 1;
				return indexReads === 2 ? onSecondIndexRead?.() ?? null : null;
			}
		}),
		temporaryPrefix: 'clm-participant-offline-stats-new-pairing-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments') && harness.snapshots().has('participant'), 'initial snapshots');
		await settle();
		const seeded = await seedOfflineMapsInDb(harness.sharedIndexedDb, harness.sharedIndexedDb.storedValue(), territoryIds, { includeByteSize: true });
		const list = harness.maps().get('index');
		const saveList = (value) => new Promise((resolve) => {
			const request = harness.sharedIndexedDb.open('clm-participant-offline-v1', 2);
			request.onsuccess = () => {
				const transaction = request.result.transaction('maps', 'readwrite');
				transaction.oncomplete = () => resolve();
				transaction.objectStore('maps').put(value, 'index');
			};
		});
		// The totals read the list of the pairing before this one; the new list is there a moment later.
		await saveList({ ...list, deviceId: 'the-pairing-before' });
		onSecondIndexRead = () => saveList(list);
		indexReads = 0;

		harness.show('settings');
		const expectedMapsText = `Downloaded maps (3): ${formatOfflineBytes(seeded.totalMapBytes)}`;
		await waitFor(
			() => descendants(harness.settingsContent).some((node) => node.textContent.includes(expectedMapsText)),
			`storage summary to include ${expectedMapsText}`
		);
		await settle();
		assert.deepEqual([...harness.maps().keys()].sort(), ['index', 'map:terr-1', 'map:terr-2', 'map:terr-3']);

		// One that still cannot be read is deleted, as before.
		await saveList({ ...list, deviceId: 'the-pairing-before' });
		onSecondIndexRead = null;
		harness.show('overview');
		harness.show('settings');
		await waitFor(() => harness.maps().size === 0, 'the unreadable maps to go');
	} finally {
		await harness.close();
	}
});

test('loadAssignments while off Settings performs 0 offlineStorageStats calls and showView("settings") renders accurate totals', async () => {
	let snapshotStatsReads = 0;
	let offlineOpens = 0;
	let mapBlobReads = 0;
	const territoryIds = ['terr-1', 'terr-2'];
	const harness = await openOfflineStoreHarness({
		servant: servantWithCards(territoryIds),
		instrument: (indexedDb) => instrumentIndexedDb(indexedDb, {
			onOpen({ dbName }) {
				if (dbName === 'clm-participant-offline-v1') offlineOpens += 1;
			},
			onGet({ dbName, storeName, key }) {
				if (dbName !== 'clm-participant-offline-v1') return null;
				if (storeName === 'snapshots' && key === 'schedule') snapshotStatsReads += 1;
				if (storeName === 'maps' && typeof key === 'string' && key.startsWith('map:')) mapBlobReads += 1;
				return null;
			}
		}),
		temporaryPrefix: 'clm-participant-offline-gate-hidden-settings-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments') && harness.snapshots().has('participant'), 'initial snapshots');
		await settle();
		const seeded = await seedOfflineMapsInDb(harness.sharedIndexedDb, harness.sharedIndexedDb.storedValue(), territoryIds, { includeByteSize: true });
		assert.equal(harness.settingsContent.children.length, 0, 'Settings was not rendered while hidden on boot');

		snapshotStatsReads = 0;
		mapBlobReads = 0;
		harness.net.requests.length = 0;
		harness.refresh();
		await waitFor(() => harness.refreshButton.disabled === false, 'off-tab refresh to finish');
		await waitFor(() => harness.net.requests.some((request) => request.route === 'territory-servant'), 'background territories to finish');
		await settle();

		assert.equal(harness.settingsContent.children.length, 0, 'Settings stays unrendered while activeView !== "settings"');
		assert.equal(snapshotStatsReads, 0, 'off-tab loadAssignments must perform 0 offlineStorageStats calls');
		assert.equal(mapBlobReads, 0, 'off-tab loadAssignments must read 0 map blobs');

		offlineOpens = 0;
		snapshotStatsReads = 0;
		mapBlobReads = 0;
		harness.show('settings');
		const expectedMapsText = `Downloaded maps (2): ${formatOfflineBytes(seeded.totalMapBytes)}`;
		await waitFor(
			() => descendants(harness.settingsContent).some((node) => node.textContent.startsWith('Saved copy: ') && node.textContent.includes(expectedMapsText)),
			`Settings to render accurate totals (${expectedMapsText})`
		);
		await settle();
		assert.equal(snapshotStatsReads, 1, 'opening Settings runs offlineStorageStats once');
		assert.equal(mapBlobReads, 0, 'opening Settings reads 0 map blobs');
		assert.ok(offlineOpens <= 1, `expected at most 1 offline IndexedDB open, saw ${offlineOpens}`);
	} finally {
		await harness.close();
	}
});

test('refreshing while activeView === "settings" redraws Settings and updates storage summary after snapshots and territories finish', async () => {
	const harness = await openOfflineStoreHarness({
		servant: servantWithCards(['terr-1']),
		temporaryPrefix: 'clm-participant-offline-on-settings-refresh-'
	});
	try {
		await waitFor(() => harness.snapshots().has('assignments') && harness.snapshots().has('participant'), 'initial snapshots');
		await settle();
		// Seed 2 maps, one of which ('terr-stale') will be pruned when refreshTerritoriesInBackground finishes.
		await seedOfflineMapsInDb(harness.sharedIndexedDb, harness.sharedIndexedDb.storedValue(), ['terr-1', 'terr-stale'], { includeByteSize: true });

		harness.show('settings');
		await waitFor(
			() => descendants(harness.settingsContent).some((node) => node.textContent.includes('Downloaded maps (2):')),
			'initial Settings summary with 2 maps'
		);

		const beforeCard = harness.settingsContent.children[0];
		harness.refresh();
		await waitFor(() => harness.refreshButton.disabled === false, 'refresh to complete');
		await waitFor(
			() => !harness.maps().has('map:terr-stale')
				&& descendants(harness.settingsContent).some((node) => node.textContent.startsWith('Saved copy: ') && node.textContent.includes('Downloaded maps (1):')),
			'Settings storage summary to update after snapshots and territory pruning finish'
		);
		assert.notEqual(harness.settingsContent.children[0], beforeCard, 'Settings is redrawn on activeView === "settings" refresh');
	} finally {
		await harness.close();
	}
});

test('signed participant web app requests send X-CLM-App-Version when set and omit it when empty', async () => {
	for (const version of ['0.1.319', '']) {
		const seenHeaders = [];
		const harness = await openStoredConnectionHarness({
			initialRecord: await validConnectedRecord(),
			appVersion: version,
			temporaryPrefix: 'clm-participant-app-version-header-',
			ready: () => seenHeaders.length >= 1,
			readyDescription: 'signed /me request',
			fetchImpl: async (url, options = {}) => {
				const parsed = new URL(String(url));
				if (parsed.pathname.endsWith('/me')) {
					seenHeaders.push({ ...(options.headers || {}) });
					return new Response(JSON.stringify({
						mode: 'participant',
						scopes: ['session:self', 'assignments:self'],
						participant: { participantId: 'p-1', displayName: 'Jordan Ellis' },
						device: { id: 'device-1', platform: 'web' }
					}), { headers: { 'Content-Type': 'application/json' } });
				}
				return new Response(JSON.stringify({ weeks: [] }), { headers: { 'Content-Type': 'application/json' } });
			}
		});
		try {
			const headers = seenHeaders[0];
			if (version) {
				assert.equal(headers['X-CLM-App-Version'], version);
			} else {
				assert.equal('X-CLM-App-Version' in headers, false);
			}
		} finally {
			await harness.close();
		}
	}
});

test('setBusy restores keyboard focus to #clm-refresh after loading ends', async () => {
	let gate = null;
	const harness = await openInboxHarness({
		answer: (route) => {
			if ((route === 'assignments' || route === 'inbox') && gate) {
				const pending = gate;
				gate = null;
				return pending.then(() => undefined);
			}
			return undefined;
		},
		temporaryPrefix: 'clm-participant-setbusy-focus-restore-'
	});
	const body = new TestElement();
	let activeElement = body;
	const focusCalls = [];
	let disabled = harness.refreshButton.disabled;
	harness.refreshButton.isConnected = true;
	Object.defineProperty(harness.refreshButton, 'disabled', {
		configurable: true,
		get: () => disabled,
		set: (value) => {
			disabled = Boolean(value);
			// Simulate the browser dropping focus to document.body when the focused control is disabled.
			if (disabled && activeElement === harness.refreshButton) {
				activeElement = body;
			}
		}
	});
	harness.refreshButton.focus = (options) => {
		harness.refreshButton.focused = true;
		activeElement = harness.refreshButton;
		focusCalls.push(options);
	};
	globalThis.document.body = body;
	Object.defineProperty(globalThis.document, 'activeElement', {
		configurable: true,
		get: () => activeElement,
		set: (value) => { activeElement = value; }
	});
	try {
		await waitFor(() => harness.inboxBadge.textContent === '3', 'the inbox badge');

		// Overview refresh path (loadAssignments -> setBusy(true) ... finally setBusy(false)).
		let releaseOverview;
		gate = new Promise((resolve) => { releaseOverview = resolve; });
		harness.refreshButton.focus();
		focusCalls.length = 0;
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.refreshButton.disabled === true, 'overview refresh to enter busy state');
		assert.equal(globalThis.document.activeElement, body, 'disabling #clm-refresh drops focus to document.body');
		releaseOverview();
		await waitFor(() => harness.refreshButton.disabled === false, 'overview refresh to finish');
		assert.equal(globalThis.document.activeElement, harness.refreshButton, 'focus returns to #clm-refresh after overview refresh');
		assert.deepEqual(focusCalls.at(-1), { preventScroll: true });

		// Inbox refresh path (direct setBusy(true) -> loadInbox -> finally setBusy(false)).
		click(harness.inboxNav, 'Inbox');
		await waitFor(() => harness.rows().length === 4, 'the inbox rows');
		let releaseInbox;
		gate = new Promise((resolve) => { releaseInbox = resolve; });
		harness.refreshButton.focus();
		focusCalls.length = 0;
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.refreshButton.disabled === true, 'inbox refresh to enter busy state');
		assert.equal(globalThis.document.activeElement, body, 'disabling #clm-refresh on inbox drops focus to document.body');
		releaseInbox();
		await waitFor(() => harness.refreshButton.disabled === false, 'inbox refresh to finish');
		assert.equal(globalThis.document.activeElement, harness.refreshButton, 'focus returns to #clm-refresh after inbox refresh');
		assert.deepEqual(focusCalls.at(-1), { preventScroll: true });
	} finally {
		delete globalThis.document?.activeElement;
		delete globalThis.document?.body;
		await harness.close();
	}
});

test('setBusy does not steal focus when an error focuses the alert or when focus moves during loading', async () => {
	let failNextInbox = false;
	let gate = null;
	const harness = await openInboxHarness({
		answer: (route) => {
			if (route === 'inbox' && failNextInbox) {
				failNextInbox = false;
				return jsonResponse({ code: 'clm_server_error', message: 'Inbox could not be refreshed.' }, 500);
			}
			if (route === 'inbox' && gate) {
				const pending = gate;
				gate = null;
				return pending.then(() => undefined);
			}
			return undefined;
		},
		temporaryPrefix: 'clm-participant-setbusy-focus-preserve-'
	});
	const body = new TestElement();
	let activeElement = body;
	let disabled = harness.refreshButton.disabled;
	harness.refreshButton.isConnected = true;
	Object.defineProperty(harness.refreshButton, 'disabled', {
		configurable: true,
		get: () => disabled,
		set: (value) => {
			disabled = Boolean(value);
			if (disabled && activeElement === harness.refreshButton) {
				activeElement = body;
			}
		}
	});
	for (const node of [harness.refreshButton, harness.toast, harness.inboxNav]) {
		node.focus = () => {
			node.focused = true;
			activeElement = node;
		};
	}
	globalThis.document.body = body;
	Object.defineProperty(globalThis.document, 'activeElement', {
		configurable: true,
		get: () => activeElement,
		set: (value) => { activeElement = value; }
	});
	try {
		await waitFor(() => harness.inboxBadge.textContent === '3', 'the inbox badge');
		click(harness.inboxNav, 'Inbox');
		await waitFor(() => harness.rows().length === 4, 'the inbox rows');

		// Error path: setMessage(error.message, "error", true) focuses the alert toast; setBusy(false) must not steal it.
		failNextInbox = true;
		harness.refreshButton.focus();
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.refreshButton.disabled === false && harness.toast.getAttribute('role') === 'alert', 'error alert to show');
		assert.equal(globalThis.document.activeElement, harness.toast, 'focus stays on the error alert');

		// Manual user focus change while loading: setBusy(false) must leave focus where the user moved it.
		let releaseInbox;
		gate = new Promise((resolve) => { releaseInbox = resolve; });
		harness.refreshButton.focus();
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.refreshButton.disabled === true, 'inbox refresh to start');
		harness.inboxNav.focus();
		assert.equal(globalThis.document.activeElement, harness.inboxNav);
		releaseInbox();
		await waitFor(() => harness.refreshButton.disabled === false, 'inbox refresh to settle');
		assert.equal(globalThis.document.activeElement, harness.inboxNav, 'focus stays on the manually focused control');
	} finally {
		delete globalThis.document?.activeElement;
		delete globalThis.document?.body;
		await harness.close();
	}
});

test('setBusy does not restore focus when a dialog opens or the saved control becomes hidden or disconnected', async () => {
	let gate = null;
	let opsDialogOverlay = null;
	const harness = await openInboxHarness({
		answer: (route) => {
			if (route === 'inbox' && gate) {
				const pending = gate;
				gate = null;
				return pending.then(() => undefined);
			}
			return undefined;
		},
		temporaryPrefix: 'clm-participant-setbusy-focus-guards-'
	});
	const body = new TestElement();
	let activeElement = body;
	let disabled = harness.refreshButton.disabled;
	harness.refreshButton.isConnected = true;
	Object.defineProperty(harness.refreshButton, 'disabled', {
		configurable: true,
		get: () => disabled,
		set: (value) => {
			disabled = Boolean(value);
			if (disabled && activeElement === harness.refreshButton) {
				activeElement = body;
			}
		}
	});
	harness.refreshButton.focus = () => {
		harness.refreshButton.focused = true;
		activeElement = harness.refreshButton;
	};
	const originalQuerySelector = globalThis.document.querySelector.bind(globalThis.document);
	globalThis.document.querySelector = (selector) => (
		selector === '.clm-ops-dialog-overlay' ? opsDialogOverlay : originalQuerySelector(selector)
	);
	globalThis.document.body = body;
	Object.defineProperty(globalThis.document, 'activeElement', {
		configurable: true,
		get: () => activeElement,
		set: (value) => { activeElement = value; }
	});
	try {
		await waitFor(() => harness.inboxBadge.textContent === '3', 'the inbox badge');
		click(harness.inboxNav, 'Inbox');
		await waitFor(() => harness.rows().length === 4, 'the inbox rows');

		// Guard 1: open dialog prevents restoring focus to #clm-refresh.
		let release;
		gate = new Promise((resolve) => { release = resolve; });
		harness.refreshButton.focus();
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.refreshButton.disabled === true, 'busy state for dialog guard');
		opsDialogOverlay = new TestElement();
		release();
		await waitFor(() => harness.refreshButton.disabled === false, 'refresh finish with open dialog');
		assert.equal(globalThis.document.activeElement, body, 'does not steal focus when a dialog is open');
		opsDialogOverlay = null;

		// Guard 2: hidden control is not focused.
		gate = new Promise((resolve) => { release = resolve; });
		harness.refreshButton.focus();
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.refreshButton.disabled === true, 'busy state for hidden guard');
		harness.refreshButton.hidden = true;
		release();
		await waitFor(() => harness.refreshButton.disabled === false, 'refresh finish with hidden button');
		assert.equal(globalThis.document.activeElement, body, 'does not focus a hidden control');
		harness.refreshButton.hidden = false;

		// Guard 3: control inside a [hidden] ancestor is not focused.
		gate = new Promise((resolve) => { release = resolve; });
		harness.refreshButton.focus();
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.refreshButton.disabled === true, 'busy state for hidden ancestor guard');
		harness.refreshButton.closest = (selector) => (selector === '[hidden]' ? harness.connectedPanel : null);
		release();
		await waitFor(() => harness.refreshButton.disabled === false, 'refresh finish with hidden ancestor');
		assert.equal(globalThis.document.activeElement, body, 'does not focus a control inside a hidden ancestor');
		delete harness.refreshButton.closest;

		// Guard 4: disconnected control is not focused.
		gate = new Promise((resolve) => { release = resolve; });
		harness.refreshButton.focus();
		click(harness.refreshButton, 'Refresh');
		await waitFor(() => harness.refreshButton.disabled === true, 'busy state for disconnected guard');
		harness.refreshButton.isConnected = false;
		release();
		await waitFor(() => harness.refreshButton.disabled === false, 'refresh finish with disconnected button');
		assert.equal(globalThis.document.activeElement, body, 'does not focus a disconnected control');
	} finally {
		globalThis.document.querySelector = originalQuerySelector;
		delete globalThis.document?.activeElement;
		delete globalThis.document?.body;
		await harness.close();
	}
});
