// Node-native contract test; the filename avoids Vitest discovery.
//
// Since plugin 0.1.230 (app 0.64.0) the Coordinator's or Secretary's phone
// makes a one-time code for the iPhone/iPad web app and shares it as
// contracts/fixtures/mobile-connect-links-v1.json says: WordPress and the
// administrator web app as iphoneShareText ("Connection code:"), the Android
// app as iphoneShareTextFromAndroid ("One-time code:", which older sites read
// too). The person copies that message and pastes it into the web app's code box,
// which must find the code in both. This reads the box's own pattern from the web app
// and its code reading from the web app's core, and checks them against the
// shared texts.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { normalizePairingCode } from '../assets/participant-web-core-v1.mjs';

const fixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url), 'utf8'));
const webAppSource = readFileSync(new URL('../assets/participant-web-app.mjs', import.meta.url), 'utf8');
const shareText = fixture.iphoneShareText;
const created = fixture.createdWeb;

// The regular expression the code box finds the code line with, as the web app has it
// (the rest of the line; since plugin 0.1.231 the web app first reads the code
// itself after every "Connection code:" or legacy "One-time code:", and this
// reading comes last).
function pasteCodeLinePattern() {
	const literals = [...webAppSource.matchAll(/\/(\(\?:connection\|one-time\) code:[^\n]*?)\/([a-z]*)\.exec\(/gi)];
	assert.equal(literals.length, 1, 'The code box no longer reads a "(?:connection|one-time) code:" line with one pattern: check the phone\'s share text still pastes, then update this test.');
	const [, source, flags] = literals[0];
	return new RegExp(source, flags);
}

// What pasting fills in, read as the web app reads it: the whole text as a code
// first, then the code line; short codes are shown as XXXX-XXXX-XXXX.
function pastedCode(text) {
	const pasted = String(text).trim();
	const line = pasteCodeLinePattern().exec(pasted);
	for (const candidate of [pasted, line?.[1] ?? '']) {
		try {
			const code = normalizePairingCode(candidate);
			return code.length === 12 ? code.match(/.{4}/g).join('-') : code;
		} catch {
			// Not a code; try the next reading.
		}
	}
	return null;
}

test('the web app reads the code line of the shared message with its own pattern', () => {
	const match = pasteCodeLinePattern().exec(shareText);
	assert.ok(match, 'Paste finds no code line in the shared message.');
	assert.match(match[0], /^Connection code: /, 'The first line Paste reads is the code line.');
	assert.equal(match[1], created.code.match(/.{4}/g).join('-'));
	assert.equal(normalizePairingCode(match[1]), created.code);
});

test('Paste fills in the code from the whole message, including legacy One-time code messages', () => {
	// The whole message is not a code by itself, so Paste goes on to its code line.
	assert.throws(() => normalizePairingCode(shareText.trim()));
	assert.equal(pastedCode(shareText), '7KQ4-M9X2-B6TD');
	assert.equal(normalizePairingCode(pastedCode(shareText)), created.code);
	// Legacy share messages prefixed with "One-time code:" remain backward compatible.
	const legacyShareText = shareText.replace('Connection code:', 'One-time code:');
	assert.equal(pastedCode(legacyShareText), '7KQ4-M9X2-B6TD');
	// The same when the messaging app adds space around it or uses Windows line ends.
	assert.equal(pastedCode(`\n  ${shareText.replaceAll('\n', '\r\n')}  \n`), '7KQ4-M9X2-B6TD');
	// The code alone, as the person might copy it from the phone's card.
	assert.equal(pastedCode(created.code), '7KQ4-M9X2-B6TD');
	assert.equal(pastedCode('7kq4 m9x2 b6td'), '7KQ4-M9X2-B6TD');
	// The address alone is no code.
	assert.equal(pastedCode(created.appUrl), null);
});

// The messages the Android app shares, with the code each holds.
const androidMessages = [
	['a publisher\'s', fixture.iphoneShareTextFromAndroid, fixture.iphoneShareText, '7KQ4-M9X2-B6TD'],
	['an administrator\'s', fixture.combined.adminShareTextFromAndroid, fixture.combined.adminShareText, '4HJ8-K2MP-7QRT']
];

// pairingCodeIn as plugin 0.1.299 has it in participant-web-app.mjs. Older
// sites still run it: it knows only "One-time code:".
function pairingCodeInPlugin0_1_299(text) {
	const visible = String(text ?? '').replace(/\p{Cf}/gu, '').trim();
	const marked = [...visible.matchAll(/one-time code:\s*([0-9A-Za-z]{4}\s*[\p{Pd}\u2212]\s*[0-9A-Za-z]{4}\s*[\p{Pd}\u2212]\s*[0-9A-Za-z]{4}|[0-9A-Za-z]{12}(?![0-9A-Za-z])|[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-]))/giu)]
		.map((match) => match[1]);
	const restOfLine = /one-time code:\s*([^\r\n]+)/i.exec(visible)?.[1] ?? '';
	for (const candidate of [visible, ...marked, restOfLine]) {
		try {
			return normalizePairingCode(candidate);
		} catch {
			// Not a code; try the next reading.
		}
	}
	return null;
}

test('Paste reads the code out of the exact message the Android app shares', () => {
	for (const [whose, androidText, pluginText, code] of androidMessages) {
		assert.equal(pastedCode(androidText), code, whose);
		// Only the words before the code differ from the plugin's own message.
		assert.equal(androidText, pluginText.replace(fixture.onboardingCopy.webCodeFieldPrefix, fixture.onboardingCopy.legacyWebCodeFieldPrefix), whose);
	}
});

// The Android app and each site's plugin are updated separately, so a new app
// can share a code for a site that still runs an older plugin. Keep Android's
// "One-time code:" line until every site runs a plugin whose web app reads both.
test('the web app of plugin 0.1.299 reads the Android app\'s message too', () => {
	for (const [whose, androidText, pluginText, code] of androidMessages) {
		const found = code.replaceAll('-', '');
		assert.equal(pairingCodeInPlugin0_1_299(androidText), found, whose);
		// Pasted into the box itself, the message loses its line breaks.
		assert.equal(pairingCodeInPlugin0_1_299(androidText.replaceAll('\n', '')), found, whose);
		// It finds nothing after "Connection code:", so Android can't say that yet.
		assert.equal(pairingCodeInPlugin0_1_299(pluginText), null, whose);
	}
});

test('only the code line of the message names the connection code, under the web app\'s address', () => {
	const lines = shareText.split('\n');
	assert.deepEqual(lines.filter((line) => /(?:connection|one-time) code:/i.test(line)), ['Connection code: 7KQ4-M9X2-B6TD']);
	assert.ok(lines.includes(`Web app address: ${created.appUrl}`));
	assert.equal(lines.indexOf(`Web app address: ${created.appUrl}`) + 1, lines.indexOf('Connection code: 7KQ4-M9X2-B6TD'));
	assert.equal(lines.at(-1), 'It works once and expires in 24 hours.');
	// The steps come first and say where the code goes.
	assert.match(lines[0], /Safari/);
	assert.match(lines[0], /Add to Home Screen/);
	assert.match(lines[0], /press and hold in the code box and tap Paste\.$/);
});
