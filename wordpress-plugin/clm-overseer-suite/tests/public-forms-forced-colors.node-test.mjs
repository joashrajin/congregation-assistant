import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const CSS_PATH = new URL('../assets/public-forms.css', import.meta.url);
const CSS_TEXT = readFileSync(CSS_PATH, 'utf8');

function stripComments(css) {
	return css.replace(/\/\*[\s\S]*?\*\//g, '');
}

function parseRules(css) {
	const clean = stripComments(css);
	const rules = [];
	let index = 0;

	while (index < clean.length) {
		const openIndex = clean.indexOf('{', index);
		if (openIndex === -1) {
			break;
		}
		const header = clean.slice(index, openIndex).trim();
		let depth = 1;
		let cursor = openIndex + 1;
		while (cursor < clean.length && depth > 0) {
			if (clean[cursor] === '{') {
				depth += 1;
			} else if (clean[cursor] === '}') {
				depth -= 1;
			}
			cursor += 1;
		}
		const body = clean.slice(openIndex + 1, cursor - 1).trim();
		rules.push({ header, body });
		index = cursor;
	}

	return rules;
}

function extractDeclarations(body) {
	const declarations = {};
	for (const chunk of body.split(';')) {
		const trimmed = chunk.trim();
		if (!trimmed) {
			continue;
		}
		const colonIndex = trimmed.indexOf(':');
		if (colonIndex === -1) {
			continue;
		}
		const prop = trimmed.slice(0, colonIndex).trim().toLowerCase();
		const value = trimmed.slice(colonIndex + 1).trim();
		declarations[prop] = value;
	}
	return declarations;
}

function splitSelectors(header) {
	return header
		.split(',')
		.map((selector) => selector.replace(/\s+/g, ' ').trim())
		.filter(Boolean);
}

function findDeclarationsForSelector(rules, targetSelector) {
	const merged = {};
	let matched = false;
	for (const rule of rules) {
		if (splitSelectors(rule.header).includes(targetSelector)) {
			matched = true;
			Object.assign(merged, extractDeclarations(rule.body));
		}
	}
	assert.ok(matched, `Expected CSS selector "${targetSelector}" to exist`);
	return merged;
}

const TOP_LEVEL_RULES = parseRules(CSS_TEXT);

test('public-forms.css preserves button borders with ButtonBorder under @media (forced-colors: active)', () => {
	const forcedColorsMedia = TOP_LEVEL_RULES.find(
		(rule) => rule.header === '@media (forced-colors: active)',
	);
	assert.ok(forcedColorsMedia, '@media (forced-colors: active) rule must exist in public-forms.css');

	const forcedRules = parseRules(forcedColorsMedia.body);

	for (const selector of ['.clm-primary-button', '.clm-secondary-button']) {
		const decls = findDeclarationsForSelector(forcedRules, selector);
		assert.equal(
			decls['border-color'],
			'ButtonBorder',
			`${selector} must set border-color: ButtonBorder inside @media (forced-colors: active)`,
		);
	}

	const focusDecls = findDeclarationsForSelector(forcedRules, 'button:focus-visible');
	assert.equal(
		focusDecls['outline-color'],
		'Highlight',
		'button:focus-visible must keep outline-color: Highlight inside @media (forced-colors: active)',
	);
});
