// Node-native tests for the connect-link landing page script; the filename avoids Vitest discovery.
import { createHash } from 'node:crypto';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../assets/connect-link.js', import.meta.url), 'utf8');
const template = readFileSync(new URL('../templates/connect-link.php', import.meta.url), 'utf8');

/** The page's own sentence for a data attribute, so a wrong or missing one fails here. */
function sentence(name) {
	const found = new RegExp(`\\s${name}="<\\?php esc_attr_e\\( '([^']+)', 'clm-overseer-suite' \\); \\?>"`).exec(template);
	assert.ok(found, `connect-link.php has no ${name}`);
	return found[1];
}
const fixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url), 'utf8'));
const code = fixture.code;
const server = fixture.server;
const restPath = new URL(server).pathname;

function load() {
	const sandbox = { URL, URLSearchParams };
	sandbox.globalThis = sandbox;
	vm.runInNewContext(source, sandbox, { filename: 'assets/connect-link.js' });
	return sandbox.ClmConnectLink;
}

function page({ hash, userAgent = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) Chrome/131.0', platform = '', serverAttribute = server, search = '', maxTouchPoints = 5, clipboard = null }) {
	const elements = new Map();
	const makeNode = (tag) => ({
		tagName: tag,
		attrs: {},
		children: [],
		setAttribute(name, value) { this.attrs[name] = String(value); },
		getAttribute(name) { return this.attrs[name] ?? null; },
		appendChild(child) { this.children.push(child); return child; },
		replaceChildren(...nodes) { this.children = nodes; }
	});
	const element = (id) => {
		if (!elements.has(id)) {
			elements.set(id, {
				id,
				hidden: true,
				href: '#',
				value: '',
				textContent: '',
				children: [],
				focused: false,
				selected: false,
				selectionRange: null,
				listeners: {},
				focus() { this.focused = true; },
				select() { this.selected = true; },
				setSelectionRange(start, end) { this.selectionRange = [start, end]; },
				appendChild(child) { this.children.push(child); return child; },
				replaceChildren(...nodes) { this.children = nodes; },
				getAttribute(name) {
					return {
						'data-server': serverAttribute,
						'data-package': 'com.congregation_assistant',
						'data-store': 'https://play.google.com/store/apps/details?id=com.congregation_assistant',
						...Object.fromEntries([
							'data-qr-label', 'data-copied', 'data-copied-forward', 'data-copied-ios',
							'data-copy-fallback', 'data-copy-fallback-forward', 'data-copy-fallback-ios'
						].map((attribute) => [attribute, sentence(attribute)]))
					}[name] ?? null;
				},
				addEventListener(type, listener) { this.listeners[type] = listener; }
			});
		}
		return elements.get(id);
	};
	const history = { calls: [], replaceState(...args) { this.calls.push(args); } };
	const location = {
		hash,
		href: `https://example.test/clm/connect/${search}${hash}`,
		pathname: '/clm/connect/',
		search
	};
	const sandbox = {
		URL,
		URLSearchParams,
		TextEncoder,
		document: {
			getElementById: element,
			createElementNS: (_ns, tag) => makeNode(tag)
		},
		location,
		history,
		navigator: {
			userAgent,
			userAgentData: platform ? { platform } : undefined,
			maxTouchPoints,
			clipboard
		}
	};
	sandbox.globalThis = sandbox;
	vm.runInNewContext(source, sandbox, { filename: 'assets/connect-link.js' });
	return { element, history };
}

test('the shared fixture link carries the code and the site\'s own REST path after "#"', () => {
	const api = load();
	const link = new URL(fixture.link);
	assert.equal(link.pathname, '/clm/connect/');
	assert.equal(link.search, '');
	assert.deepEqual({ ...api.parseFragment(link.hash, restPath) }, { code, restPath, admin: false });
});

// Since plugin 0.1.230 WordPress decides from the person whether a link is an
// administrator's, and marks it with m=a after "#".
test('an administrator\'s link carries m=a once, and its app link asks for mode=admin', () => {
	const api = load();
	const link = new URL(fixture.combined.createdAdminLink.url);
	assert.equal(link.pathname, '/clm/connect/');
	assert.equal(link.search, '');
	assert.deepEqual(
		{ ...api.parseFragment(link.hash, restPath) },
		{ code: fixture.combined.adminCode, restPath, admin: true }
	);
	const intent = api.intentUrl(server, fixture.combined.adminCode, 'com.congregation_assistant', 'https://play.google.com/store/apps/details?id=com.congregation_assistant', true);
	assert.ok(intent.includes('&mode=admin#Intent;scheme=congregation-assistant;package=com.congregation_assistant;'));
	// Chrome turns the part before "#Intent" into the app's data URI.
	const data = intent.slice(0, intent.indexOf('#Intent')).replace(/^intent:/, 'congregation-assistant:');
	assert.equal(data, fixture.combined.adminAppLink);
	// A publisher's link never asks for it, however it is called.
	for (const admin of [false, undefined, 'true', 1]) {
		const publisher = api.intentUrl(server, code, 'com.congregation_assistant', '', admin);
		assert.ok(!publisher.includes('mode='), String(admin));
	}
	// The created publisher link in the combined fixture is a publisher's.
	assert.equal(api.parseFragment(new URL(fixture.combined.createdPublisherLink.url).hash, restPath).admin, false);
});

test('a changed, incomplete or padded fragment is refused', () => {
	const api = load();
	const encodedPath = encodeURIComponent(restPath);
	for (const hash of [
		'',
		'#',
		`#c=${code}`,
		`#r=${encodedPath}`,
		`#c=${code.slice(1)}&r=${encodedPath}`,
		`#c=${code}!&r=${encodedPath}`,
		`#c=${code}&r=${encodeURIComponent('/other/clm-mobile/v1')}`,
		`#c=${code}&r=${encodedPath}&extra=1`,
		`#c=${code}&c=${code}&r=${encodedPath}`,
		`#c=${code}&r=${encodedPath}&m=b`,
		`#c=${code}&r=${encodedPath}&m=`,
		`#c=${code}&r=${encodedPath}&m=A`,
		`#c=${code}&r=${encodedPath}&m=a&m=a`,
		`#c=${code}&r=${encodedPath}&mode=admin`,
		`#c=${code}&r=${encodedPath}&m=a&extra=1`,
		`#m=a&r=${encodedPath}`,
		`c=${code}&r=${encodedPath}`,
		`#c=${code}&r=${encodedPath}${'x'.repeat(600)}`
	]) {
		assert.equal(api.parseFragment(hash, restPath), null, hash);
	}
	assert.equal(api.parseFragment(`#c=${code}&r=${encodedPath}`, null), null);
});

test('the intent link names only this app and carries the exact app link from the fixture', () => {
	const api = load();
	const intent = api.intentUrl(server, code, 'com.congregation_assistant', 'https://play.google.com/store/apps/details?id=com.congregation_assistant');
	assert.ok(intent.startsWith('intent://connect?'));
	assert.ok(intent.includes('#Intent;scheme=congregation-assistant;package=com.congregation_assistant;S.browser_fallback_url=https%3A%2F%2Fplay.google.com%2F'));
	assert.ok(intent.endsWith(';end'));
	// Chrome turns the part before "#Intent" into the app's data URI.
	const data = intent.slice(0, intent.indexOf('#Intent')).replace(/^intent:/, 'congregation-assistant:');
	assert.equal(data, fixture.appLink);
	assert.throws(() => api.intentUrl('http://example.test/wp-json/clm-mobile/v1', code, 'com.congregation_assistant', ''));
	assert.throws(() => api.intentUrl(server, 'short', 'com.congregation_assistant', ''));
	assert.throws(() => api.intentUrl(server, code, 'evil;component=x', ''));
});

test('on an Android phone the page offers the app and clears the code from the address bar', () => {
	const hash = new URL(fixture.link).hash;
	const { element, history } = page({ hash });
	assert.equal(element('clm-connect-ready').hidden, false);
	assert.equal(element('clm-connect-invalid').hidden, true);
	assert.ok(element('clm-connect-open').href.startsWith('intent://connect?server='));
	assert.ok(!element('clm-connect-open').href.includes('mode=admin'));
	assert.equal(element('clm-connect-admin').hidden, true, 'A publisher\'s link says nothing about administrators.');
	assert.deepEqual(history.calls, [[null, '', '/clm/connect/']]);
});

test('an administrator\'s link opens the app in administrator mode and says so', () => {
	const hash = new URL(fixture.combined.createdAdminLink.url).hash;
	const { element, history } = page({ hash });
	assert.equal(element('clm-connect-ready').hidden, false);
	assert.equal(element('clm-connect-admin').hidden, false);
	const intent = element('clm-connect-open').href;
	assert.ok(intent.includes(`&code=${fixture.combined.adminCode}&mode=admin#Intent;`));
	assert.deepEqual(history.calls, [[null, '', '/clm/connect/']]);

	// A changed marker is a changed link: no app link at all.
	const changed = page({ hash: hash.replace('m=a', 'm=x') });
	assert.equal(changed.element('clm-connect-invalid').hidden, false);
	assert.equal(changed.element('clm-connect-open').href, '#');
	assert.equal(changed.element('clm-connect-admin').hidden, true);
});

test('desktop browsers get a local QR code, copyable link input, and no Android app intent', async () => {
	const hash = new URL(fixture.link).hash;
	const copied = [];
	const clipboard = { writeText: (text) => { copied.push(text); return Promise.resolve(); } };
	const desktop = page({
		hash,
		userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) Safari/605.1',
		maxTouchPoints: 0,
		search: '?utm_source=email',
		clipboard
	});
	assert.equal(desktop.element('clm-connect-desktop').hidden, false);
	assert.equal(desktop.element('clm-connect-desktop-publisher').hidden, false);
	assert.equal(desktop.element('clm-connect-desktop-admin').hidden, true);
	assert.equal(desktop.element('clm-connect-ready').hidden, true);
	assert.equal(desktop.element('clm-connect-ios').hidden, true);
	assert.equal(desktop.element('clm-connect-open').href, '#');
	assert.equal(desktop.element('clm-connect-qr-frame').hidden, false);
	assert.equal(desktop.element('clm-connect-qr').children.length, 1);
	const svg = desktop.element('clm-connect-qr').children[0];
	assert.equal(svg.tagName, 'svg');
	assert.equal(svg.getAttribute('role'), 'img');
	assert.ok(svg.children.some((node) => node.tagName === 'path' && node.getAttribute('d').length > 100));
	assert.equal(desktop.element('clm-connect-desktop-input').value, `https://example.test/clm/connect/${hash}`);
	assert.deepEqual(desktop.history.calls, [[null, '', '/clm/connect/?utm_source=email']]);

	desktop.element('clm-connect-desktop-copy').listeners.click();
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(copied, [`https://example.test/clm/connect/${hash}`]);
	assert.equal(desktop.element('clm-connect-desktop-status').textContent, 'Link copied. Send it to the device you want to connect.');

	// An administrator's link works only on an Android phone, and the page says so.
	const adminHash = new URL(fixture.combined.createdAdminLink.url).hash;
	const adminDesktop = page({ hash: adminHash, userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0', maxTouchPoints: 0 });
	assert.equal(adminDesktop.element('clm-connect-desktop').hidden, false);
	assert.equal(adminDesktop.element('clm-connect-desktop-admin').hidden, false);
	assert.equal(adminDesktop.element('clm-connect-desktop-publisher').hidden, true);
});

test('iPhone and iPad browsers get the steps to paste the link in the web app', async () => {
	const api = load();
	assert.equal(api.detectPlatform('Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1', '', 5), 'ios');
	assert.equal(api.detectPlatform('Mozilla/5.0 (iPad; CPU OS 17_4 like Mac OS X) AppleWebKit/605.1.15 Safari/604.1', '', 5), 'ios');
	// iPadOS 13+ desktop mode reports Macintosh with multi-touch.
	assert.equal(api.detectPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Safari/605.1.15', '', 5), 'ios');
	assert.equal(api.detectPlatform('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Safari/605.1.15', '', 0), 'desktop');
	assert.equal(api.detectPlatform('Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) Chrome/131.0', '', 10), 'desktop');

	const hash = new URL(fixture.link).hash;
	const iphone = page({
		hash,
		userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) Safari/604.1',
		maxTouchPoints: 5,
		clipboard: null
	});
	assert.equal(iphone.element('clm-connect-ios').hidden, false);
	assert.equal(iphone.element('clm-connect-desktop').hidden, true);
	assert.equal(iphone.element('clm-connect-ready').hidden, true);
	assert.equal(iphone.element('clm-connect-qr').children.length, 0);
	assert.equal(iphone.element('clm-connect-ios-input').value, `https://example.test/clm/connect/${hash}`);
	assert.deepEqual(iphone.history.calls, [[null, '', '/clm/connect/']]);

	// When clipboard is unavailable on iOS, clicking Copy link selects the read-only input.
	await iphone.element('clm-connect-ios-copy').listeners.click();
	assert.equal(iphone.element('clm-connect-ios-input').selected, true);
	assert.equal(iphone.element('clm-connect-ios-status').textContent, 'Select and copy the link above, then open Cong. Assistant from your Home Screen.');
	assert.equal(iphone.element('clm-connect-ios-admin').hidden, true);

	// The web app refuses an administrator's link, so the page doesn't offer to copy it.
	const adminHash = new URL(fixture.combined.createdAdminLink.url).hash;
	const adminIphone = page({
		hash: adminHash,
		userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) Safari/604.1',
		maxTouchPoints: 5,
		clipboard: null
	});
	assert.equal(adminIphone.element('clm-connect-ios').hidden, true);
	assert.equal(adminIphone.element('clm-connect-ios-input').value, '');
	assert.equal(adminIphone.element('clm-connect-ios-admin').hidden, false);
	assert.deepEqual(adminIphone.history.calls, [[null, '', '/clm/connect/']]);
});

test('changed links and unavailable sites get a plain explanation without rendering a QR code or copy field', () => {
	const hash = new URL(fixture.link).hash;
	const desktopUa = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) Safari/605.1';

	const changed = page({ hash: hash.replace(/c=./, 'c=!'), userAgent: desktopUa, maxTouchPoints: 0 });
	assert.equal(changed.element('clm-connect-invalid').hidden, false);
	assert.equal(changed.element('clm-connect-desktop').hidden, true);
	assert.equal(changed.element('clm-connect-ios').hidden, true);
	assert.equal(changed.element('clm-connect-open').href, '#');
	assert.equal(changed.element('clm-connect-qr').children.length, 0);
	assert.equal(changed.element('clm-connect-desktop-input').value, '');

	const unavailable = page({ hash, serverAttribute: '', userAgent: desktopUa, maxTouchPoints: 0 });
	assert.equal(unavailable.element('clm-connect-unavailable').hidden, false);
	assert.equal(unavailable.element('clm-connect-desktop').hidden, true);
	assert.equal(unavailable.element('clm-connect-qr').children.length, 0);
	assert.equal(unavailable.element('clm-connect-desktop-input').value, '');
	assert.deepEqual(unavailable.history.calls, [[null, '', '/clm/connect/']]);
});

test('Chrome on an Android tablet, which asks for the desktop site, still gets the app link', () => {
	const api = load();
	const tabletDesktopSite = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
	assert.equal(api.isAndroid(tabletDesktopSite, '', 10), true);
	assert.equal(api.isAndroid(tabletDesktopSite, 'Android', 0), true);
	assert.equal(api.isAndroid(tabletDesktopSite, '', 0), false);
	assert.equal(api.isAndroid('Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) Chrome/131.0', '', 10), false);
	assert.equal(api.isAndroid('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) Safari/604.1', '', 5), false);

	const hash = new URL(fixture.link).hash;
	const tablet = page({ hash, userAgent: tabletDesktopSite, maxTouchPoints: 10 });
	assert.equal(tablet.element('clm-connect-ready').hidden, false);
	assert.equal(tablet.element('clm-connect-desktop').hidden, false);
	assert.ok(tablet.element('clm-connect-open').href.startsWith('intent://connect?server='));
});

test('the copied link leaves out a query a messaging app added, so the app accepts it when pasted', async () => {
	const api = load();
	const hash = new URL(fixture.link).hash;
	assert.equal(api.linkToCopy(`https://example.test/clm/connect/?fbclid=abc${hash}`), `https://example.test/clm/connect/${hash}`);

	const copied = [];
	const clipboard = { writeText: (text) => { copied.push(text); return Promise.resolve(); } };
	const tracked = page({ hash, search: '?utm_source=whatsapp', clipboard });
	assert.equal(tracked.element('clm-connect-ready').hidden, false);
	await tracked.element('clm-connect-copy').listeners.click();
	assert.deepEqual(copied, [`https://example.test/clm/connect/${hash}`]);
	assert.equal(tracked.element('clm-connect-copy-fallback').hidden, true);
	assert.deepEqual(tracked.history.calls, [[null, '', '/clm/connect/?utm_source=whatsapp']]);
});

test('when clipboard writing fails or is unavailable on Android, Copy link reveals and selects a read-only input', async () => {
	const hash = new URL(fixture.link).hash;
	const expected = `https://example.test/clm/connect/${hash}`;

	// Unavailable clipboard (e.g. restricted WebView).
	const noClipboard = page({ hash, search: '?fbclid=123', clipboard: null });
	assert.equal(noClipboard.element('clm-connect-copy-fallback').hidden, true);
	await noClipboard.element('clm-connect-copy').listeners.click();
	assert.equal(noClipboard.element('clm-connect-copy-fallback').hidden, false);
	assert.equal(noClipboard.element('clm-connect-link-input').value, expected);
	assert.equal(noClipboard.element('clm-connect-link-input').selected, true);
	assert.deepEqual(noClipboard.element('clm-connect-link-input').selectionRange, [0, expected.length]);
	assert.equal(noClipboard.element('clm-connect-copied').textContent, 'Select and copy the link below, then paste it in the app under Advanced.');

	// Rejected writeText promise.
	const failingClipboard = { writeText: () => Promise.reject(new Error('NotAllowedError')) };
	const rejected = page({ hash, clipboard: failingClipboard });
	rejected.element('clm-connect-copy').listeners.click();
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.equal(rejected.element('clm-connect-copy-fallback').hidden, false);
	assert.equal(rejected.element('clm-connect-link-input').value, expected);
	assert.equal(rejected.element('clm-connect-link-input').selected, true);
});

test('encodeQr builds valid ISO/IEC 18004 matrices with finder and timing patterns for connect links', () => {
	const api = load();
	for (const url of [fixture.link, fixture.combined.createdAdminLink.url]) {
		const qr = api.encodeQr(url);
		assert.ok(qr && qr.size >= 21 && (qr.size - 17) % 4 === 0);
		// Verify top-left, top-right, and bottom-left 7x7 finder outer borders are dark.
		for (const [ox, oy] of [[0, 0], [qr.size - 7, 0], [0, qr.size - 7]]) {
			for (let i = 0; i < 7; i++) {
				assert.equal(qr.modules[oy][ox + i], 1);
				assert.equal(qr.modules[oy + 6][ox + i], 1);
				assert.equal(qr.modules[oy + i][ox], 1);
				assert.equal(qr.modules[oy + i][ox + 6], 1);
			}
			// Center 3x3 is dark.
			assert.equal(qr.modules[oy + 3][ox + 3], 1);
		}
		// Timing patterns alternate between finders.
		for (let t = 8; t < qr.size - 8; t++) {
			assert.equal(qr.modules[6][t], t % 2 === 0 ? 1 : 0);
			assert.equal(qr.modules[t][6], t % 2 === 0 ? 1 : 0);
		}
	}
});

test('encodeQr draws exactly the symbol ZXing, the Android app\'s scanner library, draws', () => {
	// Taken from matrices compared module for module with ZXing 3.5.4 (same version, level and
	// mask) and read back with its decoder. Finder patterns alone would pass with wrong data.
	const api = load();
	const digest = (url) => createHash('sha256').update(api.encodeQr(url).modules.map((row) => row.join('')).join('\n')).digest('hex');
	assert.equal(digest(fixture.link), '46e21064e87f72bc1f1b7fd5536bb01bf644198307d6b58ea47d81707f393181');
	assert.equal(digest(fixture.combined.createdAdminLink.url), 'fd7bff9c1b2173aa13f450120e7f8a81d334398d57ba37d624a5af12808f5947');
});

test('the page\'s hidden parts stay hidden and its copy messages point the right way', () => {
	const template = readFileSync(new URL('../templates/connect-link.php', import.meta.url), 'utf8');
	// The QR frame and buttons set "display", which beats the browser's own rule for "hidden".
	assert.match(template, /\[hidden\] \{ display: none !important; \}/);
	const at = (id) => template.indexOf(`id="${id}"`);
	// "…the link below" on Android, "…the link above" elsewhere.
	assert.ok(at('clm-connect-copied') < at('clm-connect-link-input'));
	assert.ok(at('clm-connect-desktop-input') < at('clm-connect-desktop-status'));
	assert.ok(at('clm-connect-ios-input') < at('clm-connect-ios-status'));
	// The browser must not keep a field's value, which holds the one-time code, to restore later.
	assert.equal(template.match(/readonly autocomplete="off"/g).length, 3);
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
		parseInt(expanded.slice(4, 6), 16)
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

test('connect-link input border tokens meet WCAG 2.2 SC 1.4.11 non-text contrast in light and dark modes', () => {
	const template = readFileSync(new URL('../templates/connect-link.php', import.meta.url), 'utf8');
	const lightRootMatch = template.match(/^\s*:root\s*\{([^}]+)\}/m);
	const darkRootMatch = template.match(/@media\s*\(prefers-color-scheme:\s*dark\)\s*\{\s*:root\s*\{([^}]+)\}\s*\}/);
	assert.ok(lightRootMatch, 'Expected light mode :root block');
	assert.ok(darkRootMatch, 'Expected dark mode :root block');

	const readToken = (block, name) => {
		const match = block.match(new RegExp(`${name}:\\s*(#[0-9a-f]{3,6})`, 'i'));
		assert.ok(match, `Expected token ${name}`);
		return match[1];
	};

	const lightSurface = readToken(lightRootMatch[1], '--surface');
	const lightInputBorder = readToken(lightRootMatch[1], '--input-border');
	const darkSurface = readToken(darkRootMatch[1], '--surface');
	const darkInputBorder = readToken(darkRootMatch[1], '--input-border');

	assert.ok(
		contrastRatio(lightInputBorder, lightSurface) >= 3.0,
		`Light mode --input-border (${lightInputBorder}) vs --surface (${lightSurface}) must be >= 3.0:1`
	);
	assert.ok(
		contrastRatio(darkInputBorder, darkSurface) >= 3.0,
		`Dark mode --input-border (${darkInputBorder}) vs --surface (${darkSurface}) must be >= 3.0:1`
	);

	assert.match(template, /\.link-input\s*\{[^}]*border:\s*1px solid var\(--input-border\);/);
	assert.match(template, /\.card\s*\{[^}]*border:\s*1px solid var\(--border\);/);
	assert.match(template, /input:focus-visible[^{]*\{[^}]*outline:\s*3px solid var\(--focus\);/);
	assert.doesNotMatch(template, /forced-color-adjust:\s*none/i);
});

test('connect-link primary buttons preserve boundaries and focus rings in forced-colors mode', () => {
	const template = readFileSync(new URL('../templates/connect-link.php', import.meta.url), 'utf8');
	assert.match(template, /\.button\s*\{[^}]*border:\s*2px solid transparent;/);
	assert.match(template, /\.button\.secondary\s*\{[^}]*border:\s*1\.5px solid var\(--accent\);/);

	const forcedColorsMatch = template.match(/@media\s*\(forced-colors:\s*active\)\s*\{([\s\S]*?)\}\s*(?:\n\s*<\/style>)/);
	assert.ok(forcedColorsMatch, 'Expected @media (forced-colors: active) block in connect-link.php');
	const forcedColorsBlock = forcedColorsMatch[1];

	assert.match(forcedColorsBlock, /\.button(?:,\s*\.button\.secondary)?\s*\{[^}]*border-color:\s*ButtonBorder;/);
	assert.match(forcedColorsBlock, /a\.button\s*\{[^}]*border-color:\s*LinkText;/);
	assert.match(forcedColorsBlock, /a\.button:hover,\s*a\.button:focus-visible\s*\{[^}]*text-decoration:\s*underline;/);
	assert.match(
		forcedColorsBlock,
		/a:focus-visible,\s*button:focus-visible,\s*input:focus-visible,\s*summary:focus-visible\s*\{[^}]*outline-color:\s*Highlight;/
	);
	assert.doesNotMatch(template, /forced-color-adjust:\s*none/i);
});
