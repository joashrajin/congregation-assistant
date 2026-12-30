// How the administrators' pages look: the buttons and fields drawn without a class of their own, the
// space between blocks, the choice of a name, and the narrowest phones. Read from the stylesheet the
// plugin ships, and matched against the page with jsdom. The filename intentionally avoids Vitest.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { JSDOM } from 'jsdom';

const styles = readFileSync(new URL('../assets/participant-web-app.css', import.meta.url), 'utf8')
	.replace(/\/\*[\s\S]*?\*\//g, '');

/** The rules as { selector, body, media }, in the order of the file. */
function rulesOf(css, media = null) {
	const rules = [];
	let index = 0;
	while (index < css.length) {
		const open = css.indexOf('{', index);
		if (open === -1) break;
		const selector = css.slice(index, open).trim().replace(/\s+/g, ' ');
		let depth = 1;
		let end = open + 1;
		for (; depth > 0; end += 1) {
			if (css[end] === '{') depth += 1;
			if (css[end] === '}') depth -= 1;
		}
		const body = css.slice(open + 1, end - 1);
		if (selector.startsWith('@media')) rules.push(...rulesOf(body, selector));
		else if (!selector.startsWith('@')) rules.push({ selector, media, body: body.trim().replace(/\s+/g, ' ') });
		index = end;
	}
	return rules;
}
const RULES = rulesOf(styles);

/** The body of the rule with exactly this selector, in this media query or outside any. */
function rule(selector, media = null) {
	const found = RULES.filter((entry) => entry.selector.split(/,\s*(?![^(]*\))/).includes(selector) && entry.media === media);
	assert.ok(found.length > 0, `${media ?? 'outside a media query'}: ${selector}`);
	return found.map(({ body }) => body).join(' ');
}
const NARROWEST = '@media (max-width: 22.5rem)';

const page = (html) => new JSDOM(`<!doctype html><div id="clm-admin-content">${html}</div>`).window.document;
const matched = (document, selector) => [...document.querySelectorAll(selector)].map((node) => node.id);

test('a button without a class has the look of the others on the administrators\' pages, and every button with one keeps its own', () => {
	const selector = '#clm-admin-content button:not([class])';
	const body = rule(`:where(${selector})`);
	for (const declaration of [
		'color: var(--clm-app-text)', 'background: var(--clm-app-surface)', 'border: 2px solid var(--clm-app-control-border)', 'border-radius: 0.65rem',
	]) assert.ok(body.includes(declaration), declaration);
	const document = page('<button id="plain"></button><button id="primary" class="clm-button clm-button--primary"></button><button id="danger" class="clm-app-button--danger"></button>');
	document.body.insertAdjacentHTML('beforeend', '<button id="elsewhere"></button>');
	assert.deepEqual(matched(document, selector), ['plain']);

	// Red letters in a red line, not a grey button; filled only in the dialog that asks.
	const danger = rule(':where(#clm-admin-content button.clm-app-button--danger)');
	assert.ok(danger.includes('color: var(--clm-app-error)'));
	assert.ok(danger.includes('border: 2px solid'));

	// The button inside a file field is the browser's as well.
	assert.ok(rule(':where(#clm-admin-content input[type="file"])::file-selector-button').includes('border: 2px solid var(--clm-app-control-border)'));
});

test('the looks for elements without a class weigh nothing, so no other rule is beaten by them', () => {
	const ofPages = RULES.filter(({ selector }) => selector.includes('#clm-admin-content') && /button:not\(\[class\]\)|\.clm-app-button--danger|\.clm-notice-form|> \* \+/.test(selector));
	assert.ok(ofPages.length >= 6);
	for (const { selector } of ofPages) {
		assert.match(selector, /^:where\((?:[^()]|\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\))*\)/, selector);
		assert.equal(/#clm-admin-content/.test(selector.replace(/:where\((?:[^()]|\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\))*\)/g, '')), false, selector);
	}
});

test('the fields of a new notice are 16px at least, so that an iPhone does not zoom into them, and as high as a finger needs', () => {
	const selector = '#clm-admin-content :is(.clm-notice-form, .clm-territory-field) :is(input:not([type="checkbox"]), select, textarea)';
	const body = rule(`:where(${selector})`);
	assert.ok(body.includes('font-size: max(16px, 1rem)'));
	assert.ok(body.includes('min-height: 52px'));
	assert.ok(body.includes('border: 2px solid var(--clm-app-control-border)'));
	const document = page('<form class="clm-notice-form"><input id="title"><textarea id="text"></textarea><select id="until"></select><input id="pin" type="checkbox"></form><input id="other">');
	assert.deepEqual(matched(document, selector), ['title', 'text', 'until']);
});

test('the blocks of an administrators\' page stand apart, a heading further than what belongs to it', () => {
	assert.ok(rule(':where(#clm-admin-content > * + :is(section, article, div, button))').includes('margin-top: 1rem'));
	assert.ok(rule(':where(#clm-admin-content :is(.clm-ops-body, .clm-ops-attendance-record) > * + :is(div, select, button))').includes('margin-top: 0.75rem'));
	assert.ok(rule(':where(#clm-admin-content) > :where(section, article, div, p, button) + .clm-section-title').includes('margin-top: 1.25rem'));
	// The Notifications card is a section like the others: what follows it stands apart too.
	const document = page('<section id="offer"></section><div id="next"></div><p id="line"></p><h2 id="heading"></h2><button id="more"></button>');
	assert.deepEqual(matched(document, '#clm-admin-content > * + :is(section, article, div, button)'), ['next', 'more']);
});

test('a name to choose is one line, 44px high, with a radio button that can be hit', () => {
	const line = rule('.clm-choice');
	assert.ok(line.includes('display: flex'));
	assert.ok(line.includes('min-height: 44px'));
	const radio = rule('.clm-choice input');
	assert.ok(radio.includes('width: 1.35rem'));
	assert.ok(radio.includes('height: 1.35rem'));
	assert.ok(rule('.clm-choice span').includes('overflow-wrap: anywhere'));
});

test('the Text size buttons in Settings take another row when their words do not fit, two or four in a row otherwise', () => {
	const switcher = rule('.clm-text-scale-switcher');
	assert.ok(switcher.includes('display: flex') && switcher.includes('flex-wrap: wrap'));
	assert.ok(switcher.includes('gap: 0.5rem'));
	const button = rule('.clm-text-scale-switcher button');
	// Never narrower than its longest word, so "Default" cannot run out of it at 200% text.
	assert.ok(button.includes('min-width: min-content'));
	// Half of the row or a quarter of it, less a share of the gap: one of 0.5rem, or three.
	assert.ok(button.includes('flex: 1 1 calc(50% - 0.25rem - 0.5px)'));
	assert.ok(rule('.clm-text-scale-switcher button', '@media (min-width: 48rem)').includes('flex-basis: calc(25% - 0.375rem - 0.5px)'));
	assert.equal(RULES.some(({ selector, body }) => selector.includes('.clm-text-scale-switcher') && body.includes('grid')), false);
});

test('on the narrowest phones the back button is a circle and the month keeps to one line', () => {
	const back = rule('.clm-topbar-back', NARROWEST);
	assert.match(back, /(^|\s)width: 44px/);
	assert.ok(back.includes('min-height: 44px'));
	assert.ok(back.includes('padding-block: 0'));
	assert.ok(rule('.clm-ops-toolbar:has(> .clm-ops-period)', NARROWEST).includes('flex-wrap: wrap'));
	const month = rule('.clm-ops-toolbar > .clm-ops-period', NARROWEST);
	assert.ok(month.includes('flex-basis: 0'));
	// Its name never breaks in the middle: with large text it stands above the buttons instead.
	assert.ok(month.includes('min-width: min-content') && month.includes('overflow-wrap: normal'));
	const large = rule(':root:is([data-text-scale="large"], [data-text-scale="extra_large"]) .clm-ops-toolbar > .clm-ops-period', NARROWEST);
	assert.ok(large.includes('order: -1') && large.includes('flex-basis: 100%'));
	// A long choice ("All groups (one page each)") takes the width there is, and not the other way round.
	assert.ok(rule(':where(#clm-admin-content .clm-ops-field > select)').includes('width: 100%'));
});

test('the group and the name of the last visits look like the other filters, and no iPhone zooms into them', () => {
	for (const selector of ['.clm-last-visits input', '.clm-last-visits select']) {
		const body = rule(selector);
		for (const declaration of [
			'min-height: 52px', 'font-size: max(16px, 1rem)', 'color: var(--clm-app-text)', 'background: var(--clm-app-surface)', 'border: 2px solid var(--clm-app-control-border)',
		]) assert.ok(body.includes(declaration), `${selector}: ${declaration}`);
	}
	const core = readFileSync(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), 'utf8');
	assert.ok(core.includes('"clm-dialog-stack clm-last-visits"'));
});

test('the boxes of a dialog are never wider than the dialog, and a box to tick is as big as elsewhere', () => {
	assert.ok(rule('.clm-ops-dialog').includes('grid-template-columns: minmax(0, 1fr)'));
	assert.ok(rule('.clm-ops-dialog .clm-ops-field > :is(input, select, textarea)').includes('min-width: 0'));
	assert.ok(rule('.clm-ops-dialog button').includes('overflow-wrap: anywhere'));
	for (const size of ['width: 1.35rem', 'height: 1.35rem']) {
		assert.ok(rule('.clm-ops-check input').includes(size));
		assert.ok(rule('.clm-talk-outline-item input').includes(size));
	}
});
