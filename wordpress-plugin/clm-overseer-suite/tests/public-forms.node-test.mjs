import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const SCRIPT_PATH = path.resolve(__dirname, '../assets/public-forms.js');
const PUBLIC_FORMS_SCRIPT = fs.readFileSync(SCRIPT_PATH, 'utf8');

function b64url(bytes) {
	return Buffer.from(bytes).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}

function decodeB64url(value) {
	const padded = value.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(value.length / 4) * 4, '=');
	return new Uint8Array(Buffer.from(padded, 'base64'));
}

async function decryptEnvelope(envelope, tokenB64, saltB64, aad) {
	const material = await webcrypto.subtle.importKey('raw', decodeB64url(tokenB64), 'HKDF', false, ['deriveKey']);
	const key = await webcrypto.subtle.deriveKey(
		{
			name: 'HKDF',
			hash: 'SHA-256',
			salt: decodeB64url(saltB64),
			info: new TextEncoder().encode('clm-public-form-transport-v1'),
		},
		material,
		{ name: 'AES-GCM', length: 256 },
		false,
		['decrypt']
	);
	const decrypted = await webcrypto.subtle.decrypt(
		{
			name: 'AES-GCM',
			iv: decodeB64url(envelope.iv),
			additionalData: new TextEncoder().encode(aad),
			tagLength: 128,
		},
		key,
		decodeB64url(envelope.ciphertext)
	);
	return JSON.parse(new TextDecoder().decode(decrypted));
}

function emergencyHtml() {
	return `<!doctype html>
<html>
<body>
<main
	id="clm-form-content"
	class="clm-public-shell"
	data-purpose="emergency"
	data-session-url="https://example.test/wp-json/clm/v1/public/session"
	data-session-extend-url="https://example.test/wp-json/clm/v1/public/session/extend"
	data-emergency-url="https://example.test/wp-json/clm/v1/public/emergency"
	data-deletion-url="https://example.test/wp-json/clm/v1/public/emergency/deletion-request"
	data-talk-url="https://example.test/wp-json/clm/v1/public/talk-confirmation"
>
	<header class="clm-public-header">
		<p id="clm-target-summary">Checking your secure invitation…</p>
	</header>
	<div id="clm-public-message" class="clm-notice" tabindex="-1"></div>
	<p id="clm-public-status-live" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></p>
	<p id="clm-public-alert-live" class="clm-sr-only" role="alert" aria-live="assertive" aria-atomic="true"></p>
	<p id="clm-session-status-live" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></p>
	<p id="clm-session-alert-live" class="clm-sr-only" role="alert" aria-live="assertive" aria-atomic="true"></p>
	<div id="clm-session-warning" class="clm-notice clm-notice--warning clm-session-banner" hidden>
		<p id="clm-session-warning-text" class="clm-session-banner__text"></p>
		<button type="button" id="clm-extend-session" class="clm-secondary-button clm-session-banner__action" hidden>Extend session (+15 min)</button>
	</div>
	<form id="clm-emergency-form" class="clm-public-form" hidden novalidate>
		<input name="contactName" required autocomplete="name">
		<input name="contactPhone" required autocomplete="tel" inputmode="tel">
		<input name="contactEmail" type="email" autocomplete="email">
		<input name="current_line1" required autocomplete="address-line1">
		<input name="current_line2" autocomplete="address-line2">
		<input name="current_unit">
		<input name="current_suburb" autocomplete="address-level3">
		<input name="current_city" required autocomplete="address-level2">
		<input name="current_province" autocomplete="address-level1">
		<input name="current_postalCode" autocomplete="postal-code">
		<input name="current_country" required autocomplete="country-name">
		<input name="current_latitude" type="number" step="any">
		<input name="current_longitude" type="number" step="any">
		<input name="emergencyContactName" required>
		<input name="emergencyContactRelationship">
		<input name="emergencyContactPhone" required inputmode="tel">
		<input name="emergencyContactEmail" type="email">
		<input id="clm-same-as-current-address" name="sameAsCurrentAddress" type="checkbox">
		<span id="clm-same-address-hint"></span>
		<div id="clm-emergency-address-fields">
			<input name="emergency_line1" required>
			<input name="emergency_line2">
			<input name="emergency_unit">
			<input name="emergency_suburb">
			<input name="emergency_city" required>
			<input name="emergency_province">
			<input name="emergency_postalCode">
			<input name="emergency_country" required>
			<input name="emergency_latitude" type="number" step="any">
			<input name="emergency_longitude" type="number" step="any">
		</div>
		<textarea name="additionalNotes"></textarea>
		<p id="clm-consent-text"></p>
		<input name="consentName" required autocomplete="name">
		<input name="consentAccepted" type="checkbox" required disabled>
		<button type="submit" class="clm-primary-button">Submit emergency information securely</button>
	</form>
	<form id="clm-deletion-form" class="clm-public-form" hidden novalidate>
		<input name="requesterName" required autocomplete="name">
		<input name="requesterContact" required>
		<textarea name="reason"></textarea>
		<button type="submit" class="clm-secondary-button">Send deletion request securely</button>
	</form>
</main>
</body>
</html>`;
}

function talkHtml() {
	return `<!doctype html>
<html>
<body>
<main
	id="clm-form-content"
	class="clm-public-shell"
	data-purpose="talk"
	data-session-url="https://example.test/wp-json/clm/v1/public/session"
	data-session-extend-url="https://example.test/wp-json/clm/v1/public/session/extend"
	data-emergency-url="https://example.test/wp-json/clm/v1/public/emergency"
	data-deletion-url="https://example.test/wp-json/clm/v1/public/emergency/deletion-request"
	data-talk-url="https://example.test/wp-json/clm/v1/public/talk-confirmation"
>
	<header class="clm-public-header">
		<p id="clm-target-summary">Checking your secure invitation…</p>
	</header>
	<div id="clm-public-message" class="clm-notice" tabindex="-1"></div>
	<p id="clm-public-status-live" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></p>
	<p id="clm-public-alert-live" class="clm-sr-only" role="alert" aria-live="assertive" aria-atomic="true"></p>
	<p id="clm-session-status-live" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"></p>
	<p id="clm-session-alert-live" class="clm-sr-only" role="alert" aria-live="assertive" aria-atomic="true"></p>
	<div id="clm-session-warning" class="clm-notice clm-notice--warning clm-session-banner" hidden>
		<p id="clm-session-warning-text" class="clm-session-banner__text"></p>
		<button type="button" id="clm-extend-session" class="clm-secondary-button clm-session-banner__action" hidden>Extend session (+15 min)</button>
	</div>
	<form id="clm-talk-form" class="clm-public-form" hidden novalidate>
		<input name="talkNumber" type="number">
		<input name="title" required>
		<input name="songNumber" type="number" required>
		<input name="contact">
		<input name="hasMedia" type="checkbox">
		<div id="clm-media-fields" class="clm-media-fields" hidden>
			<textarea name="mediaNotes"></textarea>
			<label id="clm-media-upload-row" hidden>
				<input name="mediaFile" type="file" disabled>
			</label>
			<p id="clm-media-message"></p>
		</div>
		<input name="hospitality" type="checkbox">
		<textarea name="notes"></textarea>
		<button type="submit" class="clm-primary-button">Confirm talk securely</button>
	</form>
</main>
</body>
</html>`;
}

/** The keys and sealing a page has under way: on a busy machine they take their time. */
let sealing = 0;

/** The browser's own crypto as the script uses it, counted in `sealing`. */
const countedCrypto = {
	getRandomValues: (bytes) => webcrypto.getRandomValues(bytes),
	subtle: Object.fromEntries(['deriveKey', 'encrypt', 'importKey'].map((name) => [name, async (...args) => {
		sealing += 1;
		try {
			return await webcrypto.subtle[name](...args);
		} finally {
			sealing -= 1;
		}
	}])),
};

/** Lets the page go on until it has had nothing to seal for a while. */
async function flush(times = 6) {
	for (let quiet = 0; quiet < times; quiet = sealing === 0 ? quiet + 1 : 0) {
		await new Promise((resolve) => setTimeout(resolve, 10));
	}
}

function createHarness(html, fetchHandler, token = b64url(new Uint8Array(32).fill(0x42)), beforeRun = null) {
	const dom = new JSDOM(html, {
		url: `https://example.test/clm/emergency/#t=${token}`,
		runScripts: 'outside-only',
		pretendToBeVisual: true,
	});
	const { window } = dom;
	Object.defineProperty(window, 'isSecureContext', { value: true, configurable: true });
	Object.defineProperty(window, 'crypto', { value: countedCrypto, configurable: true });
	window.TextEncoder = TextEncoder;
	window.TextDecoder = TextDecoder;
	window.fetch = fetchHandler;
	const blurIfFocused = (element) => {
		const active = window.document.activeElement;
		if (active && (active === element || element.contains(active))) {
			active.blur();
		}
	};
	const buttonDisabledDescriptor = Object.getOwnPropertyDescriptor(window.HTMLButtonElement.prototype, 'disabled');
	if (buttonDisabledDescriptor?.set) {
		Object.defineProperty(window.HTMLButtonElement.prototype, 'disabled', {
			...buttonDisabledDescriptor,
			set(value) {
				buttonDisabledDescriptor.set.call(this, value);
				if (value) blurIfFocused(this);
			},
		});
	}
	const elementHiddenDescriptor = Object.getOwnPropertyDescriptor(window.HTMLElement.prototype, 'hidden');
	if (elementHiddenDescriptor?.set) {
		Object.defineProperty(window.HTMLElement.prototype, 'hidden', {
			...elementHiddenDescriptor,
			set(value) {
				elementHiddenDescriptor.set.call(this, value);
				if (value) blurIfFocused(this);
			},
		});
	}
	const intervals = [];
	const activeIntervals = new Set();
	const intervalCallbacks = new Map();
	const origSetInterval = window.setInterval.bind(window);
	const origClearInterval = window.clearInterval.bind(window);
	window.setInterval = (fn, ms) => {
		const id = origSetInterval(fn, ms);
		intervals.push(id);
		activeIntervals.add(id);
		intervalCallbacks.set(id, fn);
		return id;
	};
	window.clearInterval = (id) => {
		activeIntervals.delete(id);
		origClearInterval(id);
	};
	if (typeof beforeRun === 'function') beforeRun(window);
	vm.runInContext(PUBLIC_FORMS_SCRIPT, dom.getInternalVMContext());
	return {
		dom,
		window,
		token,
		activeIntervals,
		// Run the countdown now instead of waiting 15 seconds for it.
		tickIntervals() {
			for (const id of [...activeIntervals]) intervalCallbacks.get(id)?.();
		},
		cleanup() {
			for (const id of intervals) origClearInterval(id);
			dom.window.close();
		},
	};
}

test('leaving the page clears typed details, and a page brought back from the cache stays cleared', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x11));
	const requests = [];
	const harness = createHarness(emergencyHtml(), async (url, init) => {
		requests.push({ url, body: JSON.parse(init.body) });
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-1',
						transportSalt: salt,
						aad: 'clm-aad-1',
						expiresIn: 900,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved emergency notice' },
					};
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document } = harness.window;
		const form = document.querySelector('#clm-emergency-form');
		assert.equal(form.hidden, false);
		form.elements.namedItem('contactName').value = 'Jane Smith';
		form.elements.namedItem('contactPhone').value = '0412 555 019';

		form.elements.namedItem('current_line1').value = '14 Oak Street';
		const sameBox = form.elements.namedItem('sameAsCurrentAddress');
		sameBox.checked = true;
		sameBox.dispatchEvent(new harness.window.Event('change'));
		assert.match(document.querySelector('#clm-same-address-hint').textContent, /14 Oak Street/);

		// Switching apps only changes visibility: everything stays.
		document.dispatchEvent(new harness.window.Event('visibilitychange'));
		assert.equal(form.elements.namedItem('contactName').value, 'Jane Smith');

		harness.window.dispatchEvent(new harness.window.Event('pagehide'));

		assert.equal(form.elements.namedItem('contactName').value, '');
		assert.equal(form.elements.namedItem('contactPhone').value, '');
		assert.equal(form.elements.namedItem('current_line1').value, '');
		assert.equal(document.querySelector('#clm-same-address-hint').textContent, '');
		assert.doesNotMatch(document.body.textContent, /Oak Street|Smith Household/);
		assert.equal(form.hidden, true);
		assert.match(document.querySelector('#clm-public-message').textContent, /Reopen your invitation link/);
	} finally {
		harness.cleanup();
	}
});

test('Same as current address copies/hides duplicate inputs and submits matching emergencyAddress with busy state', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x22));
	const aad = 'clm-aad-emergency';
		let releaseSubmit;
	let submittedEnvelope = null;

	const harness = createHarness(emergencyHtml(), async (url, init) => {
		const body = JSON.parse(init.body);
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-2',
						transportSalt: salt,
						aad,
						expiresIn: 900,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved emergency notice' },
					};
				},
			};
		}
		submittedEnvelope = body.envelope;
		await new Promise((resolve) => {
			releaseSubmit = resolve;
		});
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document, Event } = harness.window;
		const form = document.querySelector('#clm-emergency-form');
		const message = document.querySelector('#clm-public-message');
		const sameBox = form.elements.namedItem('sameAsCurrentAddress');
		const emergencyFields = document.querySelector('#clm-emergency-address-fields');
		const hint = document.querySelector('#clm-same-address-hint');
		const button = form.querySelector("button[type='submit']");

		form.elements.namedItem('contactName').value = 'Jane Smith';
		form.elements.namedItem('contactPhone').value = '0412 555 010';
		form.elements.namedItem('current_line1').value = '14 Oak Street';
		form.elements.namedItem('current_city').value = 'Springfield';
		form.elements.namedItem('current_country').value = 'Australia';
		form.elements.namedItem('emergencyContactName').value = 'David Chen';
		form.elements.namedItem('emergencyContactPhone').value = '0412 555 019';
		form.elements.namedItem('consentName').value = 'Jane Smith';
		form.elements.namedItem('consentAccepted').checked = true;

		sameBox.checked = true;
		sameBox.dispatchEvent(new Event('change'));

		assert.equal(emergencyFields.hidden, true);
		assert.equal(form.elements.namedItem('emergency_line1').disabled, true);
		assert.equal(form.elements.namedItem('emergency_latitude').disabled, true);
		assert.equal(form.checkValidity(), true);

		// An address typed for somewhere else comes back when the box is unticked.
		sameBox.checked = false;
		sameBox.dispatchEvent(new Event('change'));
		form.elements.namedItem('emergency_line1').value = '9 Pine Road';
		form.elements.namedItem('emergency_latitude').value = '200';
		sameBox.checked = true;
		sameBox.dispatchEvent(new Event('change'));
		sameBox.checked = false;
		sameBox.dispatchEvent(new Event('change'));
		assert.equal(form.elements.namedItem('emergency_line1').value, '9 Pine Road');
		sameBox.checked = true;
		sameBox.dispatchEvent(new Event('change'));
		assert.match(hint.textContent, /14 Oak Street, Springfield/);

		// Live sync when current address changes after checking.
		form.elements.namedItem('current_line1').value = '22 Maple Avenue';
		form.elements.namedItem('current_line1').dispatchEvent(new Event('input'));
		assert.match(hint.textContent, /22 Maple Avenue, Springfield/);

		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush(3);

		assert.equal(button.disabled, true);
		assert.equal(button.getAttribute('aria-busy'), 'true');
		assert.match(button.textContent, /Encrypting and submitting…/);
		assert.match(message.textContent, /Encrypting and submitting/);

		releaseSubmit();
		await flush();

		assert.ok(submittedEnvelope, 'Expected encrypted emergency submission');
		const payload = await decryptEnvelope(submittedEnvelope, harness.token, salt, aad);
		assert.deepEqual(payload.emergencyAddress, payload.currentAddress);
		assert.equal(payload.emergencyAddress.line1, '22 Maple Avenue');
		assert.equal(payload.emergencyAddress.city, 'Springfield');
		assert.equal(Object.prototype.hasOwnProperty.call(payload, 'sameAsCurrentAddress'), false);
		assert.match(message.textContent, /submitted securely/);
	} finally {
		harness.cleanup();
	}
});

test('Talk Confirmation hides media fields until checked and sends the file again on submit retry', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x33));
	const aad = 'clm-aad-talk';
		let uploadCalls = 0;
	let talkSubmitCalls = 0;

	const harness = createHarness(talkHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'talk',
						csrf: 'csrf-token-3',
						transportSalt: salt,
						aad,
						expiresIn: 900,
						target: { date: '2030-05-05', speakerName: 'Bro. Lee', talkNumber: 42, title: 'Faith in Action' },
						media: {
							enabled: true,
							uploadUrl: 'https://example.test/wp-json/clm/v1/public/talk-media',
							maxBytes: 8 * 1024 * 1024,
							acceptedTypes: ['image/png'],
							message: 'Upload PNG images up to 8 MiB.',
						},
					};
				},
			};
		}
		if (url.endsWith('/talk-media')) {
			uploadCalls += 1;
			return {
				ok: true,
				async json() {
					return { ok: true, mediaId: 'media-abc-123', byteSize: 4 };
				},
			};
		}
		talkSubmitCalls += 1;
		if (talkSubmitCalls === 1) {
			return {
				ok: false,
				async json() {
					return { message: 'Temporary network error.' };
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document, Event, File } = harness.window;
		const form = document.querySelector('#clm-talk-form');
		const hasMedia = form.elements.namedItem('hasMedia');
		const mediaFields = document.querySelector('#clm-media-fields');
		const mediaNotes = form.elements.namedItem('mediaNotes');
		const mediaFile = form.elements.namedItem('mediaFile');
		const button = form.querySelector("button[type='submit']");

		// Hidden until checked.
		assert.equal(mediaFields.hidden, true);
		assert.equal(mediaNotes.required, false);
		assert.equal(mediaFile.disabled, true);

		hasMedia.checked = true;
		hasMedia.dispatchEvent(new Event('change'));
		assert.equal(mediaFields.hidden, false);
		assert.equal(mediaNotes.required, true);
		assert.equal(mediaFile.disabled, false);

		form.elements.namedItem('songNumber').value = '15';
		mediaNotes.value = 'Slide deck image';

		const mockFile = new File([new Uint8Array([1, 2, 3, 4])], 'slides.png', {
			type: 'image/png',
			lastModified: 1700000000000,
		});
		mockFile.arrayBuffer = async () => new Uint8Array([1, 2, 3, 4]).buffer;
		Object.defineProperty(mediaFile, 'files', { value: [mockFile], configurable: true });

		// First submit: uploads file, then talk confirmation fails transiently.
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();
		assert.equal(uploadCalls, 1);
		assert.equal(talkSubmitCalls, 1);
		assert.equal(button.disabled, false);
		assert.equal(button.hasAttribute('aria-busy'), false);
		assert.equal(button.textContent, 'Confirm talk securely');

		// Retry: the file is sent again, because the pending copy may have been replaced.
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();
		assert.equal(uploadCalls, 2);
		assert.equal(talkSubmitCalls, 2);
	} finally {
		harness.cleanup();
	}
});

test('leaving during a media upload sends no confirmation and keeps the cleared notice', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x55));
	let releaseUpload;
	let talkSubmits = 0;
	const harness = createHarness(talkHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						csrf: 'csrf-token-6',
						transportSalt: salt,
						aad: 'clm-aad-6',
						expiresIn: 900,
						target: { speakerName: 'Bro. Lee', title: 'Faith in Action' },
						media: { enabled: true, uploadUrl: 'https://example.test/wp-json/clm/v1/public/talk-media', maxBytes: 1024, acceptedTypes: ['image/png'] },
					};
				},
			};
		}
		if (url.endsWith('/talk-media')) {
			await new Promise((resolve) => {
				releaseUpload = resolve;
			});
			return { ok: true, async json() { return { ok: true }; } };
		}
		talkSubmits += 1;
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document, Event, File } = harness.window;
		const form = document.querySelector('#clm-talk-form');
		const hasMedia = form.elements.namedItem('hasMedia');
		hasMedia.checked = true;
		hasMedia.dispatchEvent(new Event('change'));
		form.elements.namedItem('songNumber').value = '15';
		form.elements.namedItem('mediaNotes').value = 'One image';
		const file = new File([new Uint8Array([1])], 'a.png', { type: 'image/png' });
		file.arrayBuffer = async () => new Uint8Array([1]).buffer;
		Object.defineProperty(form.elements.namedItem('mediaFile'), 'files', { value: [file], configurable: true });

		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush(3);
		harness.window.dispatchEvent(new Event('pagehide'));
		releaseUpload();
		await flush();

		assert.equal(talkSubmits, 0);
		assert.match(document.querySelector('#clm-public-message').textContent, /form was cleared/);
	} finally {
		harness.cleanup();
	}
});

test('Session countdown uses the lifetime, not the device clock, and leaves acceptance to the server', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x44));
	let submits = 0;
	const harness = createHarness(emergencyHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-4',
						transportSalt: salt,
						aad: 'clm-aad-4',
						// Long past by this device's clock, which must not matter.
						expiresAt: '2000-01-01T00:00:00Z',
						expiresIn: 240,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		submits += 1;
		return { ok: false, async json() { return { message: 'This secure link is unavailable.' }; } };
	});

	try {
		await flush();
		const { document, Event } = harness.window;
		const banner = document.querySelector('#clm-session-warning');
		assert.equal(banner.hidden, false);
		assert.match(banner.className, /clm-notice--warning/);
		assert.match(banner.textContent, /expires in 4 minutes/i);

		const form = document.querySelector('#clm-deletion-form');
		form.elements.namedItem('requesterName').value = 'Jane Smith';
		form.elements.namedItem('requesterContact').value = '0412 555 019';
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();
		assert.equal(submits, 1);
		assert.equal(document.querySelector('#clm-public-message').textContent, 'This secure link is unavailable.');

		// Once the lifetime has passed, a refusal is explained.
		const now = harness.window.Date.now();
		harness.window.Date.now = () => now + 5 * 60 * 1000;
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();
		assert.equal(submits, 2);
		assert.match(document.querySelector('#clm-public-message').textContent, /session has expired.*Reopen your invitation link/i);
		assert.equal(form.elements.namedItem('requesterName').value, 'Jane Smith');
	} finally {
		harness.cleanup();
	}
});

function parseHexColor(hex) {
	const clean = hex.trim().replace(/^#/, '');
	const expanded = clean.length === 3
		? clean.split('').map((ch) => ch + ch).join('')
		: clean;
	assert.match(expanded, /^[0-9a-f]{6}$/i, `Expected 3- or 6-digit hex color, got ${hex}`);
	return [
		parseInt(expanded.slice(0, 2), 16),
		parseInt(expanded.slice(2, 4), 16),
		parseInt(expanded.slice(4, 6), 16),
	];
}

function contrastRatio(hexA, hexB) {
	const luminance = (hex) => {
		const [r, g, b] = parseHexColor(hex).map((channel) => {
			const srgb = channel / 255;
			return srgb <= 0.03928 ? srgb / 12.92 : ((srgb + 0.055) / 1.055) ** 2.4;
		});
		return 0.2126 * r + 0.7152 * g + 0.0722 * b;
	};
	const l1 = luminance(hexA);
	const l2 = luminance(hexB);
	return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
}

test('public-forms input border token meets WCAG 2.2 SC 1.4.11 non-text contrast against form and media-field surfaces', () => {
	const css = fs.readFileSync(path.resolve(__dirname, '../assets/public-forms.css'), 'utf8');
	const rootMatch = css.match(/:root\s*\{([^}]+)\}/);
	assert.ok(rootMatch, 'Expected :root block in public-forms.css');

	const readToken = (name) => {
		const match = rootMatch[1].match(new RegExp(`${name}:\\s*(#[0-9a-f]{3,6})`, 'i'));
		assert.ok(match, `Expected token ${name}`);
		return match[1];
	};

	const inputBorder = readToken('--clm-public-input-border');
	const cardSurface = readToken('--clm-public-card');
	const mediaFieldsMatch = css.match(/\.clm-media-fields\s*\{[^}]*background:\s*(#[0-9a-f]{3,6});/i);
	assert.ok(mediaFieldsMatch, 'Expected .clm-media-fields background color');
	const mediaSurface = mediaFieldsMatch[1];

	assert.ok(
		contrastRatio(inputBorder, cardSurface) >= 3.0,
		`--clm-public-input-border (${inputBorder}) vs --clm-public-card (${cardSurface}) must be >= 3.0:1`
	);
	assert.ok(
		contrastRatio(inputBorder, mediaSurface) >= 3.0,
		`--clm-public-input-border (${inputBorder}) vs .clm-media-fields (${mediaSurface}) must be >= 3.0:1`
	);

	assert.match(
		css,
		/input:not\(\[type="checkbox"\]\),\s*textarea\s*\{[^}]*border:\s*1px solid var\(--clm-public-input-border\);/
	);
	assert.match(css, /input:focus-visible,\s*textarea:focus-visible[\s\S]*?outline:\s*3px solid var\(--clm-public-focus\);/);
	assert.match(css, /input:user-invalid,\s*textarea:user-invalid\s*\{[^}]*border-color:\s*var\(--clm-public-danger\);/);
	assert.doesNotMatch(css, /forced-color-adjust:\s*none/i);
});

test('Session extension resets countdown, preserves typed inputs, keeps focus in the banner, and keeps transport encryption valid', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x66));
	const aad = 'clm-aad-extend';
	const extendRequests = [];
	let submittedEnvelope = null;

	const harness = createHarness(emergencyHtml(), async (url, init) => {
		const body = JSON.parse(init.body);
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-extend',
						transportSalt: salt,
						aad,
						expiresIn: 240,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		if (url.endsWith('/session/extend')) {
			extendRequests.push({ headers: init.headers, body });
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						expiresAt: '2030-04-11T00:00:00Z',
						expiresIn: 900,
						extensionsRemaining: 9,
					};
				},
			};
		}
		submittedEnvelope = body.envelope;
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document, Event } = harness.window;
		const banner = document.querySelector('#clm-session-warning');
		const statusText = document.querySelector('#clm-session-warning-text');
		const statusLive = document.querySelector('#clm-session-status-live');
		const alertLive = document.querySelector('#clm-session-alert-live');
		const extendButton = document.querySelector('#clm-extend-session');
		const form = document.querySelector('#clm-emergency-form');

		assert.equal(banner.hidden, false);
		assert.equal(extendButton.hidden, false);
		assert.equal(statusText.getAttribute('role'), null);
		assert.equal(statusText.getAttribute('aria-live'), null);
		assert.equal(statusLive.getAttribute('role'), 'status');
		assert.equal(statusLive.getAttribute('aria-live'), 'polite');
		assert.equal(statusLive.textContent, statusText.textContent);
		assert.equal(alertLive.textContent, '');

		form.elements.namedItem('contactName').value = 'Jane Smith';
		form.elements.namedItem('contactPhone').value = '0412 555 010';
		form.elements.namedItem('current_line1').value = '14 Oak Street';
		form.elements.namedItem('current_city').value = 'Springfield';
		form.elements.namedItem('current_country').value = 'Australia';
		form.elements.namedItem('emergencyContactName').value = 'David Chen';
		form.elements.namedItem('emergencyContactPhone').value = '0412 555 019';
		form.elements.namedItem('consentName').value = 'Jane Smith';
		form.elements.namedItem('consentAccepted').checked = true;
		form.elements.namedItem('sameAsCurrentAddress').checked = true;
		form.elements.namedItem('sameAsCurrentAddress').dispatchEvent(new Event('change'));

		extendButton.focus();
		extendButton.click();
		await flush();

		assert.equal(extendRequests.length, 1);
		assert.equal(extendRequests[0].headers['X-CLM-CSRF'], 'csrf-token-extend');
		assert.deepEqual(extendRequests[0].body, { purpose: 'emergency' });
		assert.equal(document.querySelector('#clm-extend-session'), extendButton);
		// With 15 minutes left another extension would add nothing, so the
		// button is hidden and keyboard focus moves to the message.
		assert.equal(extendButton.hidden, true);
		assert.equal(document.activeElement, statusText);
		assert.equal(statusText.getAttribute('role'), null);
		assert.match(statusText.textContent, /Session extended.*15 minutes remaining/i);
		assert.equal(statusLive.textContent, statusText.textContent);
		assert.equal(alertLive.textContent, '');

		// Typed inputs and checkboxes remain intact.
		assert.equal(form.elements.namedItem('contactName').value, 'Jane Smith');
		assert.equal(form.elements.namedItem('sameAsCurrentAddress').checked, true);

		// Encrypted submission succeeds with original key and AAD.
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();
		assert.ok(submittedEnvelope);
		const payload = await decryptEnvelope(submittedEnvelope, harness.token, salt, aad);
		assert.equal(payload.contactName, 'Jane Smith');
	} finally {
		harness.cleanup();
	}
});

test('after an extension, Extend is offered again only in the last five minutes', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x67));
	const extendReplies = [9, 8];
	let extendCalls = 0;
	let submits = 0;
	const harness = createHarness(emergencyHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-again',
						transportSalt: salt,
						aad: 'clm-aad-again',
						expiresIn: 240,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		if (url.endsWith('/session/extend')) {
			const extensionsRemaining = extendReplies[extendCalls];
			extendCalls += 1;
			return {
				ok: true,
				async json() {
					return { ok: true, expiresAt: '2030-04-11T00:00:00Z', expiresIn: 900, extensionsRemaining };
				},
			};
		}
		submits += 1;
		return { ok: false, async json() { return { message: 'The submitted information was invalid.' }; } };
	});
	try {
		await flush();
		const { document, Event } = harness.window;
		const extendButton = document.querySelector('#clm-extend-session');
		const statusText = document.querySelector('#clm-session-warning-text');
		extendButton.click();
		await flush();
		assert.equal(extendCalls, 1);
		assert.equal(extendButton.hidden, true);

		// Clicking again straight away (or by keyboard on the hidden button)
		// sends nothing, so no extension is used for no extra time.
		extendButton.click();
		await flush();
		assert.equal(extendCalls, 1);

		// A failed submission does not bring the button back early either.
		const form = document.querySelector('#clm-deletion-form');
		form.elements.namedItem('requesterName').value = 'Jane Smith';
		form.elements.namedItem('requesterContact').value = '0412 555 019';
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();
		assert.equal(submits, 1);
		assert.equal(extendButton.hidden, true);
		assert.equal(extendButton.disabled, false);
		assert.match(statusText.textContent, /Session extended/);

		// Six minutes later more than five minutes are still left.
		const now = harness.window.Date.now();
		harness.window.Date.now = () => now + 6 * 60 * 1000;
		harness.tickIntervals();
		assert.equal(extendButton.hidden, true);
		extendButton.click();
		await flush();
		assert.equal(extendCalls, 1);

		// Once the last five minutes start, the warning offers it again.
		harness.window.Date.now = () => now + 11 * 60 * 1000;
		harness.tickIntervals();
		assert.equal(extendButton.hidden, false);
		assert.match(statusText.textContent, /expires in 4 minutes.*Extend your session/);
		extendButton.click();
		await flush();
		assert.equal(extendCalls, 2);
		assert.equal(extendButton.hidden, true);
		assert.match(statusText.textContent, /Session extended.*15 minutes remaining/i);
	} finally {
		harness.cleanup();
	}
});

test('Session extension retries after transient error and hides button at the 10-extension cap', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x77));
	let extendAttempt = 0;

	const harness = createHarness(talkHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'talk',
						csrf: 'csrf-token-cap',
						transportSalt: salt,
						aad: 'clm-aad-cap',
						expiresIn: 240,
						target: { speakerName: 'Bro. Lee', title: 'Faith in Action' },
						media: { enabled: false, message: 'Unavailable' },
					};
				},
			};
		}
		if (url.endsWith('/session/extend')) {
			extendAttempt += 1;
			if (extendAttempt === 1) {
				return {
					ok: false,
					async json() {
						return { message: 'Temporary network error.' };
					},
				};
			}
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						expiresAt: '2030-04-11T00:00:00Z',
						expiresIn: 900,
						extensionsRemaining: 0,
					};
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document } = harness.window;
		const statusText = document.querySelector('#clm-session-warning-text');
		const statusLive = document.querySelector('#clm-session-status-live');
		const alertLive = document.querySelector('#clm-session-alert-live');
		const extendButton = document.querySelector('#clm-extend-session');

		// First attempt fails transiently: shows alert and keeps button enabled for retry.
		extendButton.click();
		await flush();
		assert.equal(statusText.getAttribute('role'), null);
		assert.equal(statusText.getAttribute('aria-live'), null);
		assert.match(statusText.textContent, /Temporary network error/);
		assert.equal(alertLive.getAttribute('role'), 'alert');
		assert.equal(alertLive.getAttribute('aria-live'), 'assertive');
		assert.equal(alertLive.textContent, statusText.textContent);
		assert.equal(statusLive.textContent, '');
		assert.equal(extendButton.hidden, false);
		assert.equal(extendButton.disabled, false);

		// Retry reaches the 10-extension cap: hides button and announces final time window.
		extendButton.click();
		await flush();
		assert.equal(extendAttempt, 2);
		assert.equal(statusText.getAttribute('role'), null);
		assert.match(statusText.textContent, /final time window/i);
		assert.equal(statusLive.textContent, statusText.textContent);
		assert.equal(alertLive.textContent, '');
		assert.equal(extendButton.hidden, true);
	} finally {
		harness.cleanup();
	}
});

function lateExtendHarness(extendReply) {
	const salt = b64url(new Uint8Array(32).fill(0x88));
	const calls = { extend: 0, submit: 0 };
	const gates = {};
	const harness = createHarness(emergencyHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-late',
						transportSalt: salt,
						aad: 'clm-aad-late',
						expiresIn: 240,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		if (url.endsWith('/session/extend')) {
			calls.extend += 1;
			await new Promise((resolve) => {
				gates.extend = resolve;
			});
			return extendReply;
		}
		calls.submit += 1;
		await new Promise((resolve) => {
			gates.submit = resolve;
		});
		return { ok: true, async json() { return { ok: true }; } };
	});
	return { harness, calls, gates };
}

async function submitDeletionWhileExtending(harness, calls) {
	const { document, Event } = harness.window;
	const extendButton = document.querySelector('#clm-extend-session');
	assert.equal(extendButton.hidden, false);
	extendButton.click();
	await flush(2);
	assert.equal(calls.extend, 1);

	const form = document.querySelector('#clm-deletion-form');
	form.elements.namedItem('requesterName').value = 'Jane Smith';
	form.elements.namedItem('requesterContact').value = '0412 555 019';
	form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
	await flush(3);
	assert.equal(calls.submit, 1);
	// A submission may consume the session, so it cannot be extended meanwhile.
	assert.equal(extendButton.hidden, true);
	assert.equal(extendButton.disabled, true);
}

function assertNothingAfterSubmission(harness) {
	const { document } = harness.window;
	assert.equal(document.querySelector('#clm-session-warning').hidden, true);
	assert.equal(document.querySelector('#clm-session-warning-text').textContent, '');
	assert.equal(document.querySelector('#clm-session-status-live').textContent, '');
	assert.equal(document.querySelector('#clm-session-alert-live').textContent, '');
	assert.equal(document.querySelector('#clm-extend-session').hidden, true);
	assert.match(document.querySelector('#clm-public-message').textContent, /deletion request was sent securely/);
	assert.doesNotMatch(document.body.textContent, /secure link is unavailable|Session extended|session has expired/i);
	// No countdown was restarted to announce an expiry later.
	assert.equal(harness.activeIntervals.size, 0);
}

test('a submission that finishes before a late extension refusal shows no stale error', async () => {
	const { harness, calls, gates } = lateExtendHarness({
		ok: false,
		async json() {
			return { code: 'clm_link_unavailable', message: 'This secure link is unavailable.' };
		},
	});
	try {
		await flush();
		await submitDeletionWhileExtending(harness, calls);
		gates.submit();
		await flush();
		assertNothingAfterSubmission(harness);

		gates.extend();
		await flush();
		assertNothingAfterSubmission(harness);
	} finally {
		harness.cleanup();
	}
});

test('a submission that finishes before a late extension success does not restart the countdown', async () => {
	const { harness, calls, gates } = lateExtendHarness({
		ok: true,
		async json() {
			return { ok: true, expiresAt: '2030-04-11T00:00:00Z', expiresIn: 900, extensionsRemaining: 9 };
		},
	});
	try {
		await flush();
		await submitDeletionWhileExtending(harness, calls);
		gates.submit();
		await flush();
		assertNothingAfterSubmission(harness);

		gates.extend();
		await flush();
		assertNothingAfterSubmission(harness);
		// Even long after, nothing announces that the finished session expired.
		const now = harness.window.Date.now();
		harness.window.Date.now = () => now + 20 * 60 * 1000;
		await flush();
		assertNothingAfterSubmission(harness);
	} finally {
		harness.cleanup();
	}
});

test('a failed submission gives the Extend button back', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x99));
	let releaseSubmit;
	let extendCalls = 0;
	const harness = createHarness(emergencyHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-retry',
						transportSalt: salt,
						aad: 'clm-aad-retry',
						expiresIn: 240,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		if (url.endsWith('/session/extend')) {
			extendCalls += 1;
			return {
				ok: true,
				async json() {
					return { ok: true, expiresAt: '2030-04-11T00:00:00Z', expiresIn: 900, extensionsRemaining: 9 };
				},
			};
		}
		await new Promise((resolve) => {
			releaseSubmit = resolve;
		});
		return { ok: false, async json() { return { message: 'The submitted information was invalid.' }; } };
	});
	try {
		await flush();
		const { document, Event } = harness.window;
		const extendButton = document.querySelector('#clm-extend-session');
		const statusText = document.querySelector('#clm-session-warning-text');
		const form = document.querySelector('#clm-deletion-form');
		form.elements.namedItem('requesterName').value = 'Jane Smith';
		form.elements.namedItem('requesterContact').value = '0412 555 019';
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush(3);
		assert.equal(extendButton.hidden, true);
		assert.equal(extendButton.disabled, true);
		extendButton.click();
		await flush(2);
		assert.equal(extendCalls, 0);

		releaseSubmit();
		await flush();
		assert.equal(document.querySelector('#clm-public-message').textContent, 'The submitted information was invalid.');
		assert.equal(extendButton.hidden, false);
		assert.equal(extendButton.disabled, false);
		assert.match(statusText.textContent, /Extend your session or submit soon/);
		assert.doesNotMatch(statusText.textContent, /final time window/);

		extendButton.click();
		await flush();
		assert.equal(extendCalls, 1);
		assert.match(statusText.textContent, /Session extended/);
	} finally {
		harness.cleanup();
	}
});

test('public notice routes announcements through static polite and assertive live regions and re-announces repeated validation errors', async () => {
	const salt = b64url(new Uint8Array(32).fill(0xaa));
	let submitAttempts = 0;
	const harness = createHarness(emergencyHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-live-region',
						transportSalt: salt,
						aad: 'clm-aad-live-region',
						expiresIn: 900,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		submitAttempts += 1;
		if (submitAttempts === 1) {
			return { ok: false, async json() { return { message: 'The submitted information was invalid.' }; } };
		}
		return { ok: true, async json() { return { ok: true }; } };
	});
	try {
		await flush();
		const { document, Event, Node } = harness.window;
		const notice = document.querySelector('#clm-public-message');
		const statusLive = document.querySelector('#clm-public-status-live');
		const alertLive = document.querySelector('#clm-public-alert-live');

		assert.equal(notice.getAttribute('role'), null);
		assert.equal(notice.getAttribute('aria-live'), null);
		assert.equal(statusLive.getAttribute('role'), 'status');
		assert.equal(statusLive.getAttribute('aria-live'), 'polite');
		assert.equal(statusLive.getAttribute('aria-atomic'), 'true');
		assert.equal(alertLive.getAttribute('role'), 'alert');
		assert.equal(alertLive.getAttribute('aria-live'), 'assertive');
		assert.equal(alertLive.getAttribute('aria-atomic'), 'true');
		// Focus moved to the notice, which reads it out: the live region must not say it again.
		assert.match(notice.textContent, /Your invitation is ready/);
		assert.equal(document.activeElement, notice);
		assert.equal(statusLive.textContent, '');
		assert.equal(alertLive.textContent, '');

		const textContentDesc = Object.getOwnPropertyDescriptor(Node.prototype, 'textContent');
		const alertWrites = [];
		Object.defineProperty(alertLive, 'textContent', {
			configurable: true,
			get() {
				return textContentDesc.get.call(this);
			},
			set(value) {
				alertWrites.push(value);
				textContentDesc.set.call(this, value);
			},
		});

		const form = document.querySelector('#clm-deletion-form');
		// Repeated invalid submits repeat VALIDATION_SUMMARY_MESSAGE and force a clear + next-tick re-announce.
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		assert.equal(notice.getAttribute('role'), null);
		assert.equal(notice.getAttribute('aria-live'), null);
		assert.equal(alertLive.textContent, 'Please review the highlighted fields and try again.');
		assert.equal(statusLive.textContent, '');

		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		assert.equal(alertLive.textContent, '');
		await flush(2);
		assert.equal(alertLive.textContent, 'Please review the highlighted fields and try again.');
		assert.deepEqual(alertWrites.slice(-3), [
			'Please review the highlighted fields and try again.',
			'',
			'Please review the highlighted fields and try again.',
		]);

		// A newer announcement before the deferred repeat timer fires cancels the stale write.
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		assert.equal(alertLive.textContent, '');
		form.elements.namedItem('requesterName').value = 'Jane Smith';
		form.elements.namedItem('requesterContact').value = '0412 555 019';
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();

		assert.equal(notice.textContent, 'The submitted information was invalid.');
		assert.equal(notice.getAttribute('role'), null);
		assert.equal(notice.getAttribute('aria-live'), null);
		assert.equal(alertLive.textContent, 'The submitted information was invalid.');
		assert.equal(statusLive.textContent, '');
		assert.notEqual(alertWrites.at(-1), 'Please review the highlighted fields and try again.');

		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();

		assert.match(notice.textContent, /deletion request was sent securely/);
		assert.equal(notice.getAttribute('role'), null);
		assert.equal(notice.getAttribute('aria-live'), null);
		assert.equal(statusLive.textContent, notice.textContent);
		assert.equal(alertLive.textContent, '');
	} finally {
		harness.cleanup();
	}
});

test('an older cached page without the public live regions still announces its messages', async () => {
	const salt = b64url(new Uint8Array(32).fill(0xab));
	const htmlWithoutPublicLiveRegions = emergencyHtml()
		.replace(/<p id="clm-public-status-live"[^>]*><\/p>\s*/, '')
		.replace(/<p id="clm-public-alert-live"[^>]*><\/p>\s*/, '');
	const harness = createHarness(htmlWithoutPublicLiveRegions, async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-no-public-live',
						transportSalt: salt,
						aad: 'clm-aad-no-public-live',
						expiresIn: 900,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});
	try {
		await flush();
		const { document, Event } = harness.window;
		const notice = document.querySelector('#clm-public-message');
		assert.equal(document.querySelector('#clm-public-status-live'), null);
		assert.equal(document.querySelector('#clm-public-alert-live'), null);
		assert.match(notice.textContent, /Your invitation is ready/);

		const form = document.querySelector('#clm-deletion-form');
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		assert.equal(notice.textContent, 'Please review the highlighted fields and try again.');
		assert.equal(notice.getAttribute('role'), 'alert');
		assert.equal(notice.getAttribute('aria-live'), 'assertive');
	} finally {
		harness.cleanup();
	}
});

test('Session extension returns focus to Extend button on retryable error and moves to status text on expiry', async () => {
	const salt = b64url(new Uint8Array(32).fill(0xa1));
	let extendAttempt = 0;
	let releaseExtend = null;
	const harness = createHarness(emergencyHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-focus-retry',
						transportSalt: salt,
						aad: 'clm-aad-focus-retry',
						expiresIn: 240,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		if (url.endsWith('/session/extend')) {
			extendAttempt += 1;
			await new Promise((resolve) => {
				releaseExtend = resolve;
			});
			if (extendAttempt === 1) {
				return {
					ok: false,
					async json() {
						return { message: 'Temporary network error.' };
					},
				};
			}
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						expiresAt: '2030-04-11T00:00:00Z',
						expiresIn: 0,
						extensionsRemaining: 8,
					};
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document } = harness.window;
		const extendButton = document.querySelector('#clm-extend-session');
		const statusText = document.querySelector('#clm-session-warning-text');
		const statusLive = document.querySelector('#clm-session-status-live');
		const alertLive = document.querySelector('#clm-session-alert-live');

		// 1. Retryable error: busy state blurs to body, settlement returns focus to Extend button.
		extendButton.focus();
		assert.equal(document.activeElement, extendButton);
		extendButton.click();
		await flush(2);
		assert.equal(extendButton.disabled, true);
		assert.equal(document.activeElement, document.body);

		releaseExtend();
		await flush();
		assert.equal(extendButton.hidden, false);
		assert.equal(extendButton.disabled, false);
		assert.equal(statusText.getAttribute('role'), null);
		assert.match(statusText.textContent, /Temporary network error/);
		assert.equal(alertLive.textContent, statusText.textContent);
		assert.equal(statusLive.textContent, '');
		assert.equal(document.activeElement, extendButton);

		// 2. Immediate expiry (expiresIn <= 0): button hides and focus moves to status text.
		extendButton.click();
		await flush(2);
		assert.equal(document.activeElement, document.body);

		releaseExtend();
		await flush();
		assert.equal(extendButton.hidden, true);
		assert.equal(statusText.getAttribute('role'), null);
		assert.match(statusText.textContent, /session has expired/i);
		assert.equal(alertLive.textContent, statusText.textContent);
		assert.equal(statusLive.textContent, '');
		assert.equal(statusText.tabIndex, -1);
		assert.equal(document.activeElement, statusText);
	} finally {
		harness.cleanup();
	}
});

test('Session extension moves focus to status text when session expires during a failed extend request', async () => {
	const salt = b64url(new Uint8Array(32).fill(0xa2));
	let releaseExtend = null;
	const harness = createHarness(emergencyHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-focus-expire',
						transportSalt: salt,
						aad: 'clm-aad-focus-expire',
						expiresIn: 120,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		if (url.endsWith('/session/extend')) {
			await new Promise((resolve) => {
				releaseExtend = resolve;
			});
			return {
				ok: false,
				async json() {
					return { message: 'Session expired.' };
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document } = harness.window;
		const extendButton = document.querySelector('#clm-extend-session');
		const statusText = document.querySelector('#clm-session-warning-text');
		const statusLive = document.querySelector('#clm-session-status-live');
		const alertLive = document.querySelector('#clm-session-alert-live');

		extendButton.focus();
		extendButton.click();
		await flush(2);
		assert.equal(document.activeElement, document.body);

		const now = harness.window.Date.now();
		harness.window.Date.now = () => now + 5 * 60 * 1000;
		releaseExtend();
		await flush();

		assert.equal(extendButton.hidden, true);
		assert.equal(statusText.getAttribute('role'), null);
		assert.match(statusText.textContent, /session has expired/i);
		assert.equal(alertLive.textContent, statusText.textContent);
		assert.equal(statusLive.textContent, '');
		assert.equal(statusText.tabIndex, -1);
		assert.equal(document.activeElement, statusText);
	} finally {
		harness.cleanup();
	}
});

test('Session extension does not steal focus when the user tabs into a form field during the request', async () => {
	const salt = b64url(new Uint8Array(32).fill(0xa3));
	let extendAttempt = 0;
	let releaseExtend = null;
	const harness = createHarness(emergencyHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-no-steal',
						transportSalt: salt,
						aad: 'clm-aad-no-steal',
						expiresIn: 240,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		if (url.endsWith('/session/extend')) {
			extendAttempt += 1;
			await new Promise((resolve) => {
				releaseExtend = resolve;
			});
			if (extendAttempt === 1) {
				return {
					ok: false,
					async json() {
						return { message: 'Temporary network error.' };
					},
				};
			}
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						expiresAt: '2030-04-11T00:00:00Z',
						expiresIn: 900,
						extensionsRemaining: 9,
					};
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document } = harness.window;
		const extendButton = document.querySelector('#clm-extend-session');
		const statusText = document.querySelector('#clm-session-warning-text');
		const statusLive = document.querySelector('#clm-session-status-live');
		const alertLive = document.querySelector('#clm-session-alert-live');
		const contactName = document.querySelector('#clm-emergency-form').elements.namedItem('contactName');

		// 1. User tabs to contactName while a retryable error request is in flight.
		extendButton.focus();
		extendButton.click();
		await flush(2);
		assert.equal(document.activeElement, document.body);
		contactName.focus();
		assert.equal(document.activeElement, contactName);

		releaseExtend();
		await flush();
		assert.equal(extendButton.hidden, false);
		assert.equal(statusText.getAttribute('role'), null);
		assert.equal(alertLive.textContent, statusText.textContent);
		assert.equal(statusLive.textContent, '');
		assert.equal(document.activeElement, contactName);

		// 2. User tabs to contactName while a successful extend request is in flight.
		extendButton.focus();
		extendButton.click();
		await flush(2);
		assert.equal(document.activeElement, document.body);
		contactName.focus();
		assert.equal(document.activeElement, contactName);

		releaseExtend();
		await flush();
		assert.equal(extendButton.hidden, true);
		assert.equal(statusText.getAttribute('role'), null);
		assert.match(statusText.textContent, /Session extended/);
		assert.equal(statusLive.textContent, statusText.textContent);
		assert.equal(alertLive.textContent, '');
		assert.equal(document.activeElement, contactName);
	} finally {
		harness.cleanup();
	}
});

test('client validation rejects invalid phone, partial coordinates, and whitespace-only text before encryption, opens details, scrolls, clears on edit, and scrubs on pagehide', async () => {
	const salt = b64url(new Uint8Array(32).fill(0xaa));
	let submitCalls = 0;
	const html = emergencyHtml()
		.replace(
			'<input name="contactPhone" required autocomplete="tel" inputmode="tel">',
			'<input name="contactPhone" required autocomplete="tel" inputmode="tel" aria-describedby="clm-contact-phone-hint"><span id="clm-contact-phone-hint" class="clm-field-hint">Example: +1 (555) 014-8200</span>'
		)
		.replace(
			'<input name="current_latitude" type="number" step="any">\n\t\t<input name="current_longitude" type="number" step="any">',
			'<details class="clm-details"><summary>Optional coordinates</summary><input name="current_latitude" type="number" step="any" min="-90" max="90"><input name="current_longitude" type="number" step="any" min="-180" max="180"></details>'
		);

	const harness = createHarness(html, async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-val',
						transportSalt: salt,
						aad: 'clm-aad-val',
						expiresIn: 900,
						target: { label: 'Ramirez Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		submitCalls += 1;
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document, Event } = harness.window;
		const scrolled = [];
		harness.window.HTMLElement.prototype.scrollIntoView = function scrollIntoView(options) {
			scrolled.push({ element: this, options });
		};
		let reducedMotion = false;
		harness.window.matchMedia = (query) => ({
			matches: query === '(prefers-reduced-motion: reduce)' ? reducedMotion : false,
		});

		const form = document.querySelector('#clm-emergency-form');
		const details = form.querySelector('details.clm-details');
		assert.equal(details.open, false);

		form.elements.namedItem('contactName').value = '   ';
		form.elements.namedItem('contactPhone').value = '555-0148 (cell)';
		form.elements.namedItem('current_line1').value = '14 Oak Street';
		form.elements.namedItem('current_city').value = 'Springfield';
		form.elements.namedItem('current_country').value = 'Australia';
		form.elements.namedItem('current_latitude').value = '34.0522';
		form.elements.namedItem('current_longitude').value = '';
		form.elements.namedItem('emergencyContactName').value = 'David Chen';
		form.elements.namedItem('emergencyContactPhone').value = '0412 555 019';
		form.elements.namedItem('sameAsCurrentAddress').checked = true;
		form.elements.namedItem('sameAsCurrentAddress').dispatchEvent(new Event('change'));
		form.elements.namedItem('consentName').value = 'Elena Ramirez';
		form.elements.namedItem('consentAccepted').checked = true;

		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();

		assert.equal(submitCalls, 0, 'Client validation must stop before encryption and network submission');
		const contactName = form.elements.namedItem('contactName');
		const contactPhone = form.elements.namedItem('contactPhone');
		const currentLongitude = form.elements.namedItem('current_longitude');

		assert.equal(contactName.getAttribute('aria-invalid'), 'true');
		assert.equal(contactPhone.getAttribute('aria-invalid'), 'true');
		assert.equal(currentLongitude.getAttribute('aria-invalid'), 'true');
		assert.equal(details.open, true, 'Collapsed Optional coordinates must open automatically');

		const phoneDescribedBy = contactPhone.getAttribute('aria-describedby') || '';
		assert.match(phoneDescribedBy, /clm-contact-phone-hint/, 'Original helper hint aria-describedby must be preserved');
		const phoneErrorId = phoneDescribedBy.split(/\s+/).find((id) => id !== 'clm-contact-phone-hint');
		assert.ok(phoneErrorId);
		assert.match(document.getElementById(phoneErrorId).textContent, /5 to 40 characters/);
		assert.match(
			document.getElementById(currentLongitude.getAttribute('aria-describedby')).textContent,
			/both latitude and longitude/i
		);

		assert.equal(document.activeElement, contactName);
		assert.equal(scrolled.at(-1).element, contactName);
		assert.equal(scrolled.at(-1).options.behavior, 'smooth');
		assert.equal(scrolled.at(-1).options.block, 'center');

		// Editing an input immediately clears its inline error and restores aria-describedby.
		contactPhone.value = '+1 (555) 014-8200';
		contactPhone.dispatchEvent(new Event('input', { bubbles: true }));
		assert.equal(contactPhone.hasAttribute('aria-invalid'), false);
		assert.equal(contactPhone.getAttribute('aria-describedby'), 'clm-contact-phone-hint');
		assert.equal(document.getElementById(phoneErrorId), null);

		// Respects prefers-reduced-motion: reduce.
		reducedMotion = true;
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();
		assert.equal(scrolled.at(-1).options.behavior, 'auto');
		assert.equal(scrolled.at(-1).options.block, 'center');

		// pagehide scrubs inline error text as well as form values.
		harness.window.dispatchEvent(new Event('pagehide'));
		assert.equal(form.querySelectorAll('.clm-field-error').length, 0);
		assert.equal(contactName.hasAttribute('aria-invalid'), false);
	} finally {
		harness.cleanup();
	}
});

test('talk confirmation catches whitespace-only mediaNotes client-side without consuming a session attempt', async () => {
	const salt = b64url(new Uint8Array(32).fill(0xab));
	let talkSubmits = 0;

	const harness = createHarness(talkHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'talk',
						csrf: 'csrf-token-media-trim',
						transportSalt: salt,
						aad: 'clm-aad-media-trim',
						expiresIn: 900,
						target: { speakerName: 'Bro. Lee', title: 'Faith in Action' },
						media: { enabled: false, message: 'Unavailable' },
					};
				},
			};
		}
		talkSubmits += 1;
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document, Event } = harness.window;
		const form = document.querySelector('#clm-talk-form');
		const hasMedia = form.elements.namedItem('hasMedia');
		const mediaNotes = form.elements.namedItem('mediaNotes');

		form.elements.namedItem('songNumber').value = '15';
		hasMedia.checked = true;
		hasMedia.dispatchEvent(new Event('change'));
		mediaNotes.value = '   \n\t  ';

		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();

		assert.equal(talkSubmits, 0);
		assert.equal(mediaNotes.getAttribute('aria-invalid'), 'true');
		assert.equal(document.activeElement, mediaNotes);
		const errorId = mediaNotes.getAttribute('aria-describedby');
		assert.ok(errorId);
		assert.match(document.getElementById(errorId).textContent, /media/i);
	} finally {
		harness.cleanup();
	}
});

test('structured server 400 data.fields errors map nested fields inline and non-field errors scroll #clm-public-message into view', async () => {
	const salt = b64url(new Uint8Array(32).fill(0xac));
	let submitAttempt = 0;
	const html = emergencyHtml().replace(
		'<input name="current_latitude" type="number" step="any">\n\t\t<input name="current_longitude" type="number" step="any">',
		'<details class="clm-details"><summary>Optional coordinates</summary><input name="current_latitude" type="number" step="any" min="-90" max="90"><input name="current_longitude" type="number" step="any" min="-180" max="180"></details>'
	);

	const harness = createHarness(html, async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-server-err',
						transportSalt: salt,
						aad: 'clm-aad-server-err',
						expiresIn: 900,
						target: { label: 'Ramirez Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		submitAttempt += 1;
		if (submitAttempt === 1) {
			return {
				ok: false,
				async json() {
					return {
						code: 'clm_validation_failed',
						message: 'Please review the highlighted fields and try again.',
						data: {
							status: 400,
							fields: {
								contactPhone: 'Use digits, spaces, or + ( ) . - only (5 to 40 characters).',
								'currentAddress.longitude': 'Enter both latitude and longitude, or leave both blank.',
							},
						},
					};
				},
			};
		}
		return {
			ok: false,
			async json() {
				return {
					code: 'clm_invalid_request',
					message: 'The submitted information was invalid.',
				};
			},
		};
	});

	try {
		await flush();
		const { document, Event } = harness.window;
		const scrolled = [];
		harness.window.HTMLElement.prototype.scrollIntoView = function scrollIntoView(options) {
			scrolled.push({ element: this, options });
		};

		const form = document.querySelector('#clm-emergency-form');
		const message = document.querySelector('#clm-public-message');
		const details = form.querySelector('details.clm-details');
		form.elements.namedItem('contactName').value = 'Elena Ramirez';
		form.elements.namedItem('contactPhone').value = '+1 (555) 014-8200';
		form.elements.namedItem('current_line1').value = '14 Oak Street';
		form.elements.namedItem('current_city').value = 'Springfield';
		form.elements.namedItem('current_country').value = 'Australia';
		form.elements.namedItem('emergencyContactName').value = 'David Chen';
		form.elements.namedItem('emergencyContactPhone').value = '0412 555 019';
		form.elements.namedItem('sameAsCurrentAddress').checked = true;
		form.elements.namedItem('sameAsCurrentAddress').dispatchEvent(new Event('change'));
		form.elements.namedItem('consentName').value = 'Elena Ramirez';
		form.elements.namedItem('consentAccepted').checked = true;

		// First submit: structured 400 with nested field key.
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();

		const contactPhone = form.elements.namedItem('contactPhone');
		const currentLongitude = form.elements.namedItem('current_longitude');
		assert.equal(contactPhone.getAttribute('aria-invalid'), 'true');
		assert.equal(currentLongitude.getAttribute('aria-invalid'), 'true');
		assert.equal(details.open, true);
		assert.equal(document.activeElement, contactPhone);
		assert.equal(scrolled.at(-1).element, contactPhone);

		// Second submit: non-field error scrolls #clm-public-message into view and focuses it.
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();

		assert.equal(message.textContent, 'The submitted information was invalid.');
		assert.equal(document.activeElement, message);
		assert.equal(scrolled.at(-1).element, message);
	} finally {
		harness.cleanup();
	}
});

test('public-forms stylesheet pins #clm-session-warning as sticky and template includes phone format hints', () => {
	const css = fs.readFileSync(path.resolve(__dirname, '../assets/public-forms.css'), 'utf8');
	const template = fs.readFileSync(path.resolve(__dirname, '../templates/public-form.php'), 'utf8');

	assert.match(css, /\.clm-session-banner\s*\{[^}]*position:\s*sticky;[^}]*top:\s*0;/s);
	assert.match(css, /\.clm-sr-only\s*\{[^}]*position:\s*absolute;[^}]*clip:\s*rect\(0 0 0 0\);/s);
	assert.match(css, /input\[aria-invalid="true"\]:not\(\[type="checkbox"\]\)/);
	assert.match(css, /\.clm-field-error\s*\{/);
	assert.match(template, /id="clm-contact-phone-hint"/);
	assert.match(template, /id="clm-emergency-contact-phone-hint"/);
	assert.match(
		template,
		/<input id="clm-emergency-contact-phone" name="emergencyContactPhone" autocomplete="off" required maxlength="40" inputmode="tel" aria-describedby="clm-emergency-contact-phone-hint">/
	);
	assert.match(template, /<input id="clm-consent-name" name="consentName" required maxlength="120" autocomplete="name">/);
	assert.match(template, /<input id="clm-requester-name" name="requesterName" required maxlength="120" autocomplete="name">/);
	assert.doesNotMatch(template, /<input[^>]*name="requesterContact"[^>]*autocomplete=/);
	assert.match(
		template,
		/<div id="clm-public-message" class="clm-notice" tabindex="-1">/
	);
	assert.doesNotMatch(
		template,
		/<div id="clm-public-message"[^>]*(role=|aria-live=)/
	);
	assert.match(
		template,
		/<p id="clm-public-status-live" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"><\/p>/
	);
	assert.match(
		template,
		/<p id="clm-public-alert-live" class="clm-sr-only" role="alert" aria-live="assertive" aria-atomic="true"><\/p>/
	);
	assert.match(
		template,
		/<p id="clm-session-status-live" class="clm-sr-only" role="status" aria-live="polite" aria-atomic="true"><\/p>/
	);
	assert.match(
		template,
		/<p id="clm-session-alert-live" class="clm-sr-only" role="alert" aria-live="assertive" aria-atomic="true"><\/p>/
	);
	assert.match(
		template,
		/<p id="clm-session-warning-text" class="clm-session-banner__text"><\/p>/
	);
	assert.ok(
		template.indexOf('id="clm-public-status-live"') > template.indexOf('id="clm-public-message"'),
		'Public status live region must mount beside #clm-public-message.'
	);
	assert.ok(
		template.indexOf('id="clm-public-alert-live"') > template.indexOf('id="clm-public-message"'),
		'Public alert live region must mount beside #clm-public-message.'
	);
	assert.ok(
		template.indexOf('id="clm-session-status-live"') < template.indexOf('id="clm-session-warning"'),
		'Status live region must mount outside #clm-session-warning.'
	);
	assert.ok(
		template.indexOf('id="clm-session-alert-live"') < template.indexOf('id="clm-session-warning"'),
		'Alert live region must mount outside #clm-session-warning.'
	);
});

test('session live regions mount outside [hidden], route warning and error updates, suppress duplicate writes, and clear on scrubForms', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x91));
	const harness = createHarness(emergencyHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-live',
						transportSalt: salt,
						aad: 'clm-aad-live',
						expiresIn: 900,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document, Event } = harness.window;
		const banner = document.querySelector('#clm-session-warning');
		const statusText = document.querySelector('#clm-session-warning-text');
		const statusLive = document.querySelector('#clm-session-status-live');
		const alertLive = document.querySelector('#clm-session-alert-live');

		// Both live regions are permanently mounted outside [hidden] on load.
		assert.equal(banner.hidden, true);
		assert.equal(statusLive.closest('[hidden]'), null);
		assert.equal(alertLive.closest('[hidden]'), null);
		assert.equal(statusLive.getAttribute('role'), 'status');
		assert.equal(statusLive.getAttribute('aria-live'), 'polite');
		assert.equal(statusLive.getAttribute('aria-atomic'), 'true');
		assert.equal(alertLive.getAttribute('role'), 'alert');
		assert.equal(alertLive.getAttribute('aria-live'), 'assertive');
		assert.equal(alertLive.getAttribute('aria-atomic'), 'true');
		assert.equal(statusLive.textContent, '');
		assert.equal(alertLive.textContent, '');

		// Spy on textContent writes to verify unchanged ticks suppress duplicate writes.
		const textContentDescriptor = Object.getOwnPropertyDescriptor(
			harness.window.Node.prototype,
			'textContent'
		);
		let statusWrites = 0;
		Object.defineProperty(statusLive, 'textContent', {
			configurable: true,
			get() {
				return textContentDescriptor.get.call(this);
			},
			set(value) {
				statusWrites += 1;
				return textContentDescriptor.set.call(this, value);
			},
		});

		const baseNow = harness.window.Date.now();
		// Advance into the 5-minute warning window (4 minutes remaining).
		harness.window.Date.now = () => baseNow + 11 * 60 * 1000;
		harness.tickIntervals();

		assert.equal(banner.hidden, false);
		assert.match(statusText.textContent, /expires in 4 minutes/i);
		assert.equal(statusLive.textContent, statusText.textContent);
		assert.equal(alertLive.textContent, '');
		assert.equal(statusWrites, 1);

		// Another tick 15 seconds later still formats as 4 minutes: no duplicate write.
		harness.window.Date.now = () => baseNow + 11 * 60 * 1000 + 15000;
		harness.tickIntervals();
		assert.equal(statusWrites, 1);

		// Advance past expiration: routes to alert live region and clears status live region.
		harness.window.Date.now = () => baseNow + 16 * 60 * 1000;
		harness.tickIntervals();
		assert.match(statusText.textContent, /secure session has expired/i);
		assert.equal(alertLive.textContent, statusText.textContent);
		assert.equal(statusLive.textContent, '');

		// Leaving the page triggers scrubForms(), clearing both live regions and hiding the banner.
		harness.window.dispatchEvent(new Event('pagehide'));
		assert.equal(banner.hidden, true);
		assert.equal(statusText.textContent, '');
		assert.equal(statusLive.textContent, '');
		assert.equal(alertLive.textContent, '');
	} finally {
		harness.cleanup();
	}
});

test('setSessionWarning degrades gracefully when live region nodes are absent', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x92));
	const htmlWithoutLiveRegions = emergencyHtml()
		.replace(/<p id="clm-session-status-live"[^>]*><\/p>\s*/, '')
		.replace(/<p id="clm-session-alert-live"[^>]*><\/p>\s*/, '');

	const harness = createHarness(htmlWithoutLiveRegions, async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-fallback',
						transportSalt: salt,
						aad: 'clm-aad-fallback',
						expiresIn: 240,
						target: { label: 'Smith Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		if (url.endsWith('/session/extend')) {
			return {
				ok: true,
				async json() {
					return { ok: true, expiresAt: '2030-04-11T00:00:00Z', expiresIn: 900, extensionsRemaining: 9 };
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document } = harness.window;
		const banner = document.querySelector('#clm-session-warning');
		const statusText = document.querySelector('#clm-session-warning-text');
		const extendButton = document.querySelector('#clm-extend-session');

		assert.equal(document.querySelector('#clm-session-status-live'), null);
		assert.equal(document.querySelector('#clm-session-alert-live'), null);
		assert.equal(banner.hidden, false);
		assert.match(statusText.textContent, /expires in 4 minutes/i);

		extendButton.focus();
		extendButton.click();
		await flush();

		assert.equal(extendButton.hidden, true);
		assert.equal(document.activeElement, statusText);
		assert.match(statusText.textContent, /Session extended.*15 minutes remaining/i);
	} finally {
		harness.cleanup();
	}
});

test('public-forms stylesheet scopes invalid checkbox outline to unfocused state so focus-visible indicators remain visible', () => {
	const css = fs.readFileSync(path.resolve(__dirname, '../assets/public-forms.css'), 'utf8');

	assert.match(
		css,
		/input\[type="checkbox"\]\[aria-invalid="true"\]:not\(:focus-visible\)\s*\{[^}]*outline:\s*2px solid var\(--clm-public-danger\);[^}]*outline-offset:\s*2px;/s
	);
	assert.doesNotMatch(
		css,
		/input\[type="checkbox"\]\[aria-invalid="true"\]\s*\{/
	);
	assert.match(
		css,
		/input:focus-visible,\s*textarea:focus-visible[\s\S]*?outline:\s*3px solid var\(--clm-public-focus\);\s*outline-offset:\s*2px;/
	);
	assert.match(
		css,
		/@media\s*\(forced-colors:\s*active\)\s*\{[\s\S]*?input:focus-visible,[\s\S]*?outline-color:\s*Highlight;/
	);
});

test('public-forms stylesheet applies dynamic root scroll-padding-top with 720px fallback and removes incomplete scroll-margin-top', () => {
	const css = fs.readFileSync(path.resolve(__dirname, '../assets/public-forms.css'), 'utf8');

	assert.match(css, /:root\s*\{[^}]*--clm-session-banner-offset:\s*0px;/s);
	assert.match(css, /html\s*\{[^}]*scroll-padding-top:\s*var\(--clm-session-banner-offset,\s*0px\);/s);
	assert.match(css, /html\.clm-has-session-banner\s*\{[^}]*--clm-session-banner-offset:\s*160px;/s);
	assert.match(
		css,
		/@media\s*\(max-width:\s*720px\)\s*\{[^}]*html\.clm-has-session-banner\s*\{[^}]*--clm-session-banner-offset:\s*210px;/s
	);
	assert.doesNotMatch(css, /scroll-margin-top\s*:/);
});

test('session banner syncs --clm-session-banner-offset on warning, extension, ResizeObserver updates, and clears on scrub', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x55));
	let bannerHeight = 112.2;
	let observedElement = null;
	let resizeCallback = null;

	const harness = createHarness(
		emergencyHtml(),
		async (url) => {
			if (url.endsWith('/session')) {
				return {
					ok: true,
					async json() {
						return {
							ok: true,
							purpose: 'emergency',
							csrf: 'csrf-banner-1',
							transportSalt: salt,
							aad: 'clm-aad-banner-1',
							expiresIn: 240,
							target: { label: 'Ramirez Household' },
							consent: { text: 'Approved emergency notice' },
						};
					},
				};
			}
			if (url.endsWith('/session/extend')) {
				bannerHeight = 84;
				return {
					ok: true,
					async json() {
						return {
							ok: true,
							expiresIn: 900,
							extensionsRemaining: 9,
						};
					},
				};
			}
			return { ok: true, async json() { return { ok: true }; } };
		},
		undefined,
		(win) => {
			const banner = win.document.querySelector('#clm-session-warning');
			banner.getBoundingClientRect = () => ({ height: bannerHeight });
			win.ResizeObserver = class {
				constructor(cb) {
					resizeCallback = cb;
				}
				observe(el) {
					observedElement = el;
				}
				disconnect() {}
			};
		}
	);

	try {
		await flush();
		const { document } = harness.window;
		const rootEl = document.documentElement;
		const banner = document.querySelector('#clm-session-warning');
		const extendButton = document.querySelector('#clm-extend-session');

		assert.equal(observedElement, banner);
		assert.equal(banner.hidden, false);
		assert.equal(rootEl.classList.contains('clm-has-session-banner'), true);
		assert.equal(rootEl.style.getPropertyValue('--clm-session-banner-offset'), '185px');

		// Simulate wrapping or browser zoom increasing banner height.
		bannerHeight = 145.6;
		resizeCallback([{ target: banner }]);
		assert.equal(rootEl.style.getPropertyValue('--clm-session-banner-offset'), '218px');

		// Extending the session keeps the confirmation banner visible and updates the offset.
		extendButton.click();
		await flush();
		assert.equal(banner.hidden, false);
		assert.equal(rootEl.classList.contains('clm-has-session-banner'), true);
		assert.equal(rootEl.style.getPropertyValue('--clm-session-banner-offset'), '156px');

		// Scrubbing on pagehide hides the banner and clears both class and custom property.
		harness.window.dispatchEvent(new harness.window.Event('pagehide'));
		assert.equal(banner.hidden, true);
		assert.equal(rootEl.classList.contains('clm-has-session-banner'), false);
		assert.equal(rootEl.style.getPropertyValue('--clm-session-banner-offset'), '');
	} finally {
		harness.cleanup();
	}
});

test('session banner keeps CSS fallback when layout height is 0, tracks window resize, and clears after submission scrub', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x66));
	const harness = createHarness(talkHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'talk',
						csrf: 'csrf-banner-2',
						transportSalt: salt,
						aad: 'clm-aad-banner-2',
						expiresIn: 240,
						target: { label: 'Sunday Public Talk' },
						media: { enabled: false },
					};
				},
			};
		}
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document } = harness.window;
		const rootEl = document.documentElement;
		const banner = document.querySelector('#clm-session-warning');
		const form = document.querySelector('#clm-talk-form');

		// Default JSDOM getBoundingClientRect().height is 0: class is present, inline property omitted for CSS fallback.
		assert.equal(banner.hidden, false);
		assert.equal(rootEl.classList.contains('clm-has-session-banner'), true);
		assert.equal(rootEl.style.getPropertyValue('--clm-session-banner-offset'), '');

		// Window resize fallback recalculates offset when height becomes measurable.
		banner.getBoundingClientRect = () => ({ height: 130 });
		harness.window.dispatchEvent(new harness.window.Event('resize'));
		assert.equal(rootEl.style.getPropertyValue('--clm-session-banner-offset'), '202px');

		// Submitting the form runs scrubForms(true), hiding the banner and resetting root state.
		form.elements.namedItem('title').value = 'Maintain a Good Conscience';
		form.elements.namedItem('songNumber').value = '42';
		form.dispatchEvent(new harness.window.Event('submit', { bubbles: true, cancelable: true }));
		await flush();

		assert.equal(banner.hidden, true);
		assert.equal(rootEl.classList.contains('clm-has-session-banner'), false);
		assert.equal(rootEl.style.getPropertyValue('--clm-session-banner-offset'), '');
	} finally {
		harness.cleanup();
	}
});

test('public-form.php keeps all hints and non-checkbox controls outside labels with explicit for/id pairing', () => {
	const template = fs.readFileSync(path.resolve(__dirname, '../templates/public-form.php'), 'utf8');
	const html = template
		.replace(/<\?php\s+esc_html_e\(\s*'([^']+)'[^?]*\?>/g, '$1')
		.replace(/<\?php[\s\S]*?\?>/g, '');
	const dom = new JSDOM(html);
	const { document } = dom.window;

	const forms = Array.from(document.querySelectorAll('form.clm-public-form'));
	assert.equal(forms.length, 3);

	const seenIds = new Set();
	let nonCheckboxCount = 0;
	for (const form of forms) {
		for (const control of form.querySelectorAll('input, textarea, select')) {
			if (control.type === 'checkbox') {
				continue;
			}
			nonCheckboxCount += 1;
			assert.equal(control.closest('label'), null, `Non-checkbox control ${control.name} must not sit inside a <label>`);
			assert.ok(control.closest('.clm-field'), `Non-checkbox control ${control.name} must sit inside .clm-field`);
			assert.ok(control.id, `Non-checkbox control ${control.name} must have an id`);
			assert.equal(seenIds.has(control.id), false, `Duplicate control id: ${control.id}`);
			seenIds.add(control.id);
			const explicitLabel = form.querySelector(`label[for="${control.id}"]`);
			assert.ok(explicitLabel, `Control #${control.id} must have a matching <label for="${control.id}">`);
			assert.equal(
				explicitLabel.querySelector('input, textarea, select'),
				null,
				`Explicit label for #${control.id} must not wrap a form control`
			);
		}
	}
	assert.equal(nonCheckboxCount, 39);

	for (const hint of document.querySelectorAll('.clm-field-hint, #clm-same-address-hint')) {
		assert.equal(hint.closest('label'), null, `Hint #${hint.id} must not sit inside a <label>`);
	}

	const sameAddressCheckbox = document.querySelector('#clm-same-as-current-address');
	assert.ok(sameAddressCheckbox);
	assert.equal(sameAddressCheckbox.getAttribute('aria-describedby'), 'clm-same-address-hint');
	assert.equal(sameAddressCheckbox.closest('label'), null);
	assert.equal(sameAddressCheckbox.closest('.clm-checkbox-card')?.tagName, 'DIV');
	const sameAddressLabel = document.querySelector('label[for="clm-same-as-current-address"]');
	assert.ok(sameAddressLabel);
	assert.equal(sameAddressLabel.querySelector('#clm-same-address-hint'), null);

	const mediaUploadRow = document.querySelector('#clm-media-upload-row');
	assert.ok(mediaUploadRow);
	assert.equal(mediaUploadRow.tagName, 'DIV');
	assert.equal(mediaUploadRow.classList.contains('clm-field'), true);
	assert.equal(mediaUploadRow.hidden, true);
});

test('field errors stay outside labels and preserve phone and address hint aria-describedby during error injection and clearing', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x7c));
	const html = emergencyHtml()
		.replace(
			'<input name="contactPhone" required autocomplete="tel" inputmode="tel">',
			'<div class="clm-field"><label for="clm-contact-phone">Contact phone<span aria-hidden="true"> *</span></label><input id="clm-contact-phone" name="contactPhone" required autocomplete="tel" inputmode="tel" aria-describedby="clm-contact-phone-hint"><span id="clm-contact-phone-hint" class="clm-field-hint">Example: +1 (555) 014-8200</span></div>'
		)
		.replace(
			'<input id="clm-same-as-current-address" name="sameAsCurrentAddress" type="checkbox">\n\t\t<span id="clm-same-address-hint"></span>',
			'<div class="clm-checkbox-card"><input id="clm-same-as-current-address" name="sameAsCurrentAddress" type="checkbox" aria-describedby="clm-same-address-hint"><div class="clm-checkbox-card__body"><label class="clm-checkbox-card__title" for="clm-same-as-current-address">Same as current address</label><span id="clm-same-address-hint" class="clm-checkbox-card__hint">Check this box to use your current address as your emergency address.</span></div></div>'
		);

	const harness = createHarness(html, async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'emergency',
						csrf: 'csrf-token-a11y',
						transportSalt: salt,
						aad: 'clm-aad-a11y',
						expiresIn: 900,
						target: { label: 'Ramirez Household' },
						consent: { text: 'Approved notice' },
					};
				},
			};
		}
		return {
			ok: false,
			status: 400,
			async json() {
				return {
					message: 'Please fix the highlighted fields.',
					data: {
						fields: {
							sameAsCurrentAddress: 'Confirm whether your emergency address matches your current address.',
						},
					},
				};
			},
		};
	});

	try {
		await flush();
		const { document, Event } = harness.window;
		const form = document.querySelector('#clm-emergency-form');
		const contactPhone = form.elements.namedItem('contactPhone');
		const sameAddressBox = form.elements.namedItem('sameAsCurrentAddress');
		const sameAddressLabel = document.querySelector('label[for="clm-same-as-current-address"]');
		const sameAddressHint = document.querySelector('#clm-same-address-hint');

		// Client validation error on contactPhone inserts outside <label> and keeps base hint in aria-describedby.
		form.elements.namedItem('contactName').value = 'Elena Ramirez';
		contactPhone.value = '123';
		form.elements.namedItem('current_line1').value = '14 Oak Street';
		form.elements.namedItem('current_city').value = 'Springfield';
		form.elements.namedItem('current_country').value = 'Australia';
		form.elements.namedItem('emergencyContactName').value = 'David Chen';
		form.elements.namedItem('emergencyContactPhone').value = '+1 (555) 014-8200';
		sameAddressBox.checked = true;
		sameAddressBox.dispatchEvent(new Event('change'));
		form.elements.namedItem('consentName').value = 'Elena Ramirez';
		form.elements.namedItem('consentAccepted').checked = true;

		assert.equal(sameAddressLabel.textContent, 'Same as current address');
		assert.match(sameAddressHint.textContent, /14 Oak Street, Springfield/);

		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();

		const phoneError = document.querySelector('#clm-error-clm-emergency-form-contactPhone');
		assert.ok(phoneError);
		assert.equal(phoneError.closest('label'), null);
		assert.ok(phoneError.closest('.clm-field'));
		assert.equal(contactPhone.getAttribute('aria-invalid'), 'true');
		assert.equal(
			contactPhone.getAttribute('aria-describedby'),
			'clm-error-clm-emergency-form-contactPhone clm-contact-phone-hint'
		);

		// Fixing contactPhone clears error and restores base aria-describedby.
		contactPhone.value = '+1 (555) 014-8200';
		contactPhone.dispatchEvent(new Event('input', { bubbles: true }));
		assert.equal(document.querySelector('#clm-error-clm-emergency-form-contactPhone'), null);
		assert.equal(contactPhone.getAttribute('aria-describedby'), 'clm-contact-phone-hint');

		// Server error targeting sameAsCurrentAddress inserts after .clm-checkbox-card and preserves #clm-same-address-hint.
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush();

		const sameAddressError = document.querySelector('#clm-error-clm-emergency-form-sameAsCurrentAddress');
		assert.ok(sameAddressError);
		assert.equal(sameAddressError.closest('label'), null);
		assert.equal(sameAddressError.closest('.clm-checkbox-card'), null);
		assert.equal(sameAddressError.previousElementSibling, sameAddressBox.closest('.clm-checkbox-card'));
		assert.equal(sameAddressBox.getAttribute('aria-invalid'), 'true');
		assert.equal(
			sameAddressBox.getAttribute('aria-describedby'),
			'clm-error-clm-emergency-form-sameAsCurrentAddress clm-same-address-hint'
		);

		// Toggling sameAsCurrentAddress clears error and restores #clm-same-address-hint.
		sameAddressBox.checked = false;
		sameAddressBox.dispatchEvent(new Event('change', { bubbles: true }));
		assert.equal(document.querySelector('#clm-error-clm-emergency-form-sameAsCurrentAddress'), null);
		assert.equal(sameAddressBox.hasAttribute('aria-invalid'), false);
		assert.equal(sameAddressBox.getAttribute('aria-describedby'), 'clm-same-address-hint');
	} finally {
		harness.cleanup();
	}
});

test('a tap anywhere on the same-address card still reaches its label', () => {
	const css = fs.readFileSync(path.resolve(__dirname, '../assets/public-forms.css'), 'utf8');
	const rule = (selector) => css.split(`\n${selector} {\n`)[1]?.split('}')[0] ?? '';
	// The hint is outside the label, so the label is stretched over the whole card,
	// and the card itself must be the box it is stretched to.
	assert.match(rule('.clm-checkbox-card'), /position: relative;/);
	assert.doesNotMatch(rule('.clm-checkbox-card__title'), /position:/);
	assert.doesNotMatch(rule('.clm-checkbox-card__body'), /position:/);
	const stretched = rule('.clm-checkbox-card__title::after');
	assert.match(stretched, /position: absolute;/);
	assert.match(stretched, /inset: 0;/);
	assert.match(stretched, /content: "";/);
});

test('talk form validates oversized and unsupported mediaFile selections inline before submission and clears errors when media is unchecked', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x71));
	let uploadCalls = 0;
	let talkSubmitCalls = 0;
	const harness = createHarness(talkHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'talk',
						csrf: 'csrf-token-media-validate',
						transportSalt: salt,
						aad: 'clm-aad-media-validate',
						expiresIn: 900,
						target: { date: '2030-05-05', speakerName: 'Bro. Lee', talkNumber: 42, title: 'Faith in Action' },
						media: {
							enabled: true,
							uploadUrl: 'https://example.test/wp-json/clm/v1/public/talk-media',
							maxBytes: 1024,
							acceptedTypes: ['image/png', 'image/jpeg'],
							message: 'Upload PNG or JPEG images up to 8 MiB.',
						},
					};
				},
			};
		}
		if (url.endsWith('/talk-media')) {
			uploadCalls += 1;
			return { ok: true, async json() { return { ok: true }; } };
		}
		talkSubmitCalls += 1;
		return { ok: true, async json() { return { ok: true }; } };
	});

	try {
		await flush();
		const { document, Event, File } = harness.window;
		const form = document.querySelector('#clm-talk-form');
		const hasMedia = form.elements.namedItem('hasMedia');
		const mediaNotes = form.elements.namedItem('mediaNotes');
		const mediaFile = form.elements.namedItem('mediaFile');
		const alertLive = document.querySelector('#clm-public-alert-live');

		hasMedia.checked = true;
		hasMedia.dispatchEvent(new Event('change'));
		form.elements.namedItem('songNumber').value = '15';
		mediaNotes.value = 'Slide deck image';

		// Oversized file fails in requireValid() before any network call.
		const oversizedFile = new File([new Uint8Array(2048)], 'too-big.png', { type: 'image/png' });
		Object.defineProperty(mediaFile, 'files', { value: [oversizedFile], configurable: true });

		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush(2);

		assert.equal(uploadCalls, 0);
		assert.equal(talkSubmitCalls, 0);
		assert.equal(mediaFile.getAttribute('aria-invalid'), 'true');
		assert.equal(mediaFile.getAttribute('aria-describedby'), 'clm-error-clm-talk-form-mediaFile');
		assert.equal(document.activeElement, mediaFile);
		const sizeErrorEl = form.querySelector('#clm-error-clm-talk-form-mediaFile.clm-field-error');
		assert.ok(sizeErrorEl);
		assert.equal(sizeErrorEl.textContent, 'Choose a file no larger than 8 MiB.');
		assert.equal(alertLive.textContent, 'Please review the highlighted fields and try again.');

		// Unsupported MIME type also fails in requireValid() with inline error and focus.
		const badTypeFile = new File([new Uint8Array([1, 2, 3])], 'notes.pdf', { type: 'application/pdf' });
		Object.defineProperty(mediaFile, 'files', { value: [badTypeFile], configurable: true });
		mediaFile.dispatchEvent(new Event('change', { bubbles: true }));
		assert.equal(mediaFile.getAttribute('aria-invalid'), null);
		assert.equal(form.querySelector('#clm-error-clm-talk-form-mediaFile'), null);

		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		await flush(2);

		assert.equal(uploadCalls, 0);
		assert.equal(talkSubmitCalls, 0);
		assert.equal(mediaFile.getAttribute('aria-invalid'), 'true');
		assert.equal(mediaFile.getAttribute('aria-describedby'), 'clm-error-clm-talk-form-mediaFile');
		assert.equal(document.activeElement, mediaFile);
		const typeErrorEl = form.querySelector('#clm-error-clm-talk-form-mediaFile.clm-field-error');
		assert.ok(typeErrorEl);
		assert.equal(typeErrorEl.textContent, 'Choose one of the listed image, audio, or video file types.');

		// Unchecking hasMedia clears the inline error and aria-invalid state on mediaFile.
		hasMedia.checked = false;
		hasMedia.dispatchEvent(new Event('change'));
		assert.equal(mediaFile.disabled, true);
		assert.equal(mediaFile.getAttribute('aria-invalid'), null);
		assert.equal(mediaFile.getAttribute('aria-describedby'), null);
		assert.equal(form.querySelector('#clm-error-clm-talk-form-mediaFile'), null);
	} finally {
		harness.cleanup();
	}
});

test('only an upload failure about the file itself is shown on the file field', async () => {
	const salt = b64url(new Uint8Array(32).fill(0x72));
	const plain = 'The submitted information was invalid.';
	const unavailable = 'This secure link is unavailable.';
	const summary = 'Please review the highlighted fields and try again.';
	const reply = (status, message) => () => ({ ok: false, status, async json() { return { message }; } });
	let uploadReply = null;
	let uploadCalls = 0;
	const harness = createHarness(talkHtml(), async (url) => {
		if (url.endsWith('/session')) {
			return {
				ok: true,
				async json() {
					return {
						ok: true,
						purpose: 'talk',
						csrf: 'csrf-token-media-runtime',
						transportSalt: salt,
						aad: 'clm-aad-media-runtime',
						expiresIn: 900,
						target: { date: '2030-05-05', speakerName: 'Example speaker', talkNumber: 42, title: 'Example title' },
						media: {
							enabled: true,
							uploadUrl: 'https://example.test/wp-json/clm/v1/public/talk-media',
							maxBytes: 1024,
							acceptedTypes: ['image/png'],
							message: 'Upload PNG images up to 8 MiB.',
						},
					};
				},
			};
		}
		assert.ok(url.endsWith('/talk-media'), 'The talk must not be submitted after a failed upload.');
		uploadCalls += 1;
		return uploadReply();
	});

	try {
		await flush();
		const { document, Event, File } = harness.window;
		const form = document.querySelector('#clm-talk-form');
		const hasMedia = form.elements.namedItem('hasMedia');
		const mediaFile = form.elements.namedItem('mediaFile');
		const notice = document.querySelector('#clm-public-message');
		const alertLive = document.querySelector('#clm-public-alert-live');
		const inlineError = () => form.querySelector('#clm-error-clm-talk-form-mediaFile')?.textContent ?? null;
		const submitWith = async (arrayBuffer) => {
			const file = new File([new Uint8Array([1, 2, 3, 4])], 'slides.png', { type: 'image/png' });
			file.arrayBuffer = arrayBuffer;
			Object.defineProperty(mediaFile, 'files', { value: [file], configurable: true });
			form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
			await flush();
		};
		const readable = async () => new Uint8Array([1, 2, 3, 4]).buffer;

		hasMedia.checked = true;
		hasMedia.dispatchEvent(new Event('change'));
		form.elements.namedItem('songNumber').value = '15';
		form.elements.namedItem('mediaNotes').value = 'Slide deck image';

		// About the file: on the field, with a general summary so nothing is read out twice.
		const aboutTheFile = [
			[async () => new Uint8Array([1, 2]).buffer, null, 'The selected file changed while it was being read.'],
			[
				async () => { throw new Error('NotReadableError: technical browser text'); },
				null,
				'The selected file could not be read. Choose it again or choose another file.',
			],
			[readable, reply(413, plain), 'The selected file is too large.'],
		];
		for (const [arrayBuffer, answer, expected] of aboutTheFile) {
			uploadReply = answer;
			await submitWith(arrayBuffer);
			assert.equal(inlineError(), expected);
			assert.equal(mediaFile.getAttribute('aria-invalid'), 'true');
			assert.equal(mediaFile.getAttribute('aria-describedby'), 'clm-error-clm-talk-form-mediaFile');
			assert.equal(document.activeElement, mediaFile);
			assert.equal(notice.textContent, summary);
			assert.equal(alertLive.textContent, summary);
		}
		assert.equal(uploadCalls, 1);

		// Anything else: the general message, and the chosen file is not blamed.
		const notAboutTheFile = [
			[reply(400, plain), plain],
			[reply(403, unavailable), unavailable],
			[reply(409, plain), plain],
			[reply(429, unavailable), unavailable],
			[reply(503, unavailable), unavailable],
			[
				() => { throw new harness.window.TypeError('Connection lost'); },
				'This device is offline or could not reach WordPress. Check the connection, then try again.',
			],
		];
		for (const [answer, expected] of notAboutTheFile) {
			uploadReply = answer;
			await submitWith(readable);
			assert.equal(inlineError(), null);
			assert.equal(mediaFile.hasAttribute('aria-invalid'), false);
			assert.equal(mediaFile.hasAttribute('aria-describedby'), false);
			assert.equal(notice.textContent, expected);
			assert.equal(document.activeElement, notice);
			assert.equal(form.querySelector('button[type="submit"]').disabled, false);
		}
		assert.equal(uploadCalls, 1 + notAboutTheFile.length);
	} finally {
		harness.cleanup();
	}
});
