import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

/*
 * The navy header of the Overview, the amber tiles and the More headings, in
 * the light and the dark colours. Many of the people who read these pages are
 * older, so the words keep 7:1, not the usual 4.5:1.
 */
const CSS = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8')
	.replace(/\/\*[\s\S]*?\*\//g, '');

function tokensOf(block) {
	return Object.fromEntries([...block.matchAll(/(--clm-app-[a-z-]+):\s*([^;]+);/g)].map((match) => [match[1], match[2].trim()]));
}

const light = tokensOf(CSS.match(/^:root \{([^}]*)\}/m)[1]);
const dark = { ...light, ...tokensOf(CSS.match(/@media \(prefers-color-scheme: dark\) \{\s*:root \{([^}]*)\}/)[1]) };

function luminance(hex) {
	assert.match(hex, /^#[0-9a-f]{6}$/i);
	const [r, g, b] = [1, 3, 5].map((at) => Number.parseInt(hex.slice(at, at + 2), 16) / 255)
		.map((channel) => (channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4));
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function ratio(tokens, text, background) {
	const [high, low] = [luminance(tokens[text]), luminance(tokens[background])].sort((a, b) => b - a);
	return (high + 0.05) / (low + 0.05);
}

/** The colours a rule sets, as token names. */
function ruleColours(selector) {
	const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
	const body = CSS.match(new RegExp(`(?:^|\\n)${escaped} \\{([^}]*)\\}`))?.[1];
	assert.ok(body, `${selector} is styled`);
	return {
		color: body.match(/(?:^|\s)color: var\((--[a-z-]+)\);/)?.[1] ?? null,
		background: body.match(/(?:^|\s)background: var\((--[a-z-]+)\);/)?.[1] ?? null,
	};
}

for (const [mode, tokens] of [['light', light], ['dark', dark]]) {
	test(`the Overview's header, tiles and pills keep 7:1 in the ${mode} colours`, () => {
		for (const selector of [
			'.clm-hero-button--filled',
			'.clm-row-tile',
			'.clm-row-tile--own',
			'.clm-row-tile--amber',
			'.clm-pill',
			'.clm-more-status--amber',
		]) {
			const { color, background } = ruleColours(selector);
			const found = ratio(tokens, color, background);
			assert.ok(found >= 7, `${selector}: ${color} on ${background} is ${found.toFixed(2)}:1`);
		}
		// The header's words lie on the navy of its ::before.
		assert.equal(ruleColours('.clm-hero').color, '--clm-app-on-hero');
		assert.equal(ruleColours('.clm-hero::before').background, '--clm-app-hero');
		const found = ratio(tokens, '--clm-app-on-hero', '--clm-app-hero');
		assert.ok(found >= 7, `the header is ${found.toFixed(2)}:1`);
	});

	test(`words on the bars, the cards and the page keep 7:1 in the ${mode} colours`, () => {
		for (const [text, background] of [
			['--clm-app-text', '--clm-app-surface-high'],
			['--clm-app-muted', '--clm-app-surface-high'],
			['--clm-app-muted', '--clm-app-surface'],
			['--clm-app-muted', '--clm-app-bg'],
			['--clm-app-accent', '--clm-app-bg'],
			['--clm-app-amber-text', '--clm-app-surface'],
			['--clm-app-amber-text', '--clm-app-bg'],
		]) {
			const found = ratio(tokens, text, background);
			assert.ok(found >= 7, `${text} on ${background} is ${found.toFixed(2)}:1`);
		}
	});
}

test('the top bar is navy only above the navy header, and nothing in the header names a colour of its own', () => {
	const [, selector, above] = CSS.match(/^(\.clm-app-connected:has\([^{]*\.clm-hero\) > \.clm-topbar) \{([^}]*)\}/m) ?? [];
	assert.ok(above, 'the bar follows the header of the page that shows');
	// On the page itself, as WordPress sends it: a header in the page that shows, then in one that is hidden.
	const { document } = new JSDOM(readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8').replace(/<\?php[\s\S]*?\?>/g, '')).window;
	for (const [panelId, contentId] of [['clm-connected-panel', 'clm-overview-content'], ['clm-admin-panel', 'clm-admin-content']]) {
		const bar = document.querySelector(`#${panelId} > .clm-topbar`);
		const content = document.getElementById(contentId);
		assert.equal(bar.matches(selector), false, `${panelId} without the header`);
		content.append(document.createElement('header'));
		content.firstElementChild.className = 'clm-hero';
		assert.equal(bar.matches(selector), true, `${panelId} with the header`);
		content.hidden = true;
		assert.equal(bar.matches(selector), false, `${panelId} while another page shows`);
	}
	assert.match(above, /color: var\(--clm-app-on-hero\);/);
	assert.match(above, /background: var\(--clm-app-hero\);/);
	// The focus ring is orange elsewhere: on the navy it is the header's own light colour.
	assert.match(above, /--clm-app-focus: var\(--clm-app-on-hero\);/);
	assert.match(CSS, /\.clm-hero \{[^}]*--clm-app-focus: var\(--clm-app-on-hero\);/);
	for (const name of ['.clm-hero-eyebrow', '.clm-hero-title', '.clm-hero-line']) {
		const rules = [...CSS.matchAll(new RegExp(`\\${name}[^{]*\\{([^}]*)\\}`, 'g'))].map((match) => match[1]).join('\n');
		assert.doesNotMatch(rules, /(?:^|\s)(?:color|opacity):/, `${name} keeps the header's colour`);
	}
});
