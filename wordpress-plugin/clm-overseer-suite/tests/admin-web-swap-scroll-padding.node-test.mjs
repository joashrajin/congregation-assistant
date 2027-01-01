import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const CSS_PATH = new URL('../assets/participant-web-app.css', import.meta.url);
const CSS_TEXT = readFileSync(CSS_PATH, 'utf8');

function stripComments(css) {
	return css.replace(/\/\*[\s\S]*?\*\//g, '');
}

function normalizeSelector(selector) {
	return selector.replace(/\s+/g, ' ').replace(/\s*,\s*/g, ', ').trim();
}

function parseRules(css) {
	const cleaned = stripComments(css);
	const rules = [];
	let index = 0;

	while (index < cleaned.length) {
		while (index < cleaned.length && /\s/.test(cleaned[index])) {
			index += 1;
		}
		if (index >= cleaned.length) {
			break;
		}

		const openBrace = cleaned.indexOf('{', index);
		if (openBrace === -1) {
			break;
		}

		const header = cleaned.slice(index, openBrace).trim();
		let depth = 1;
		let cursor = openBrace + 1;
		while (cursor < cleaned.length && depth > 0) {
			if (cleaned[cursor] === '{') {
				depth += 1;
			} else if (cleaned[cursor] === '}') {
				depth -= 1;
			}
			cursor += 1;
		}

		const body = cleaned.slice(openBrace + 1, cursor - 1);
		rules.push({ header: normalizeSelector(header), body });
		index = cursor;
	}

	return rules;
}

function extractDeclarations(blockBody) {
	const declarations = {};
	const pattern = /([a-z-]+|--[a-z0-9-]+)\s*:\s*([^;]+);/gi;
	let match;
	while ((match = pattern.exec(blockBody)) !== null) {
		declarations[match[1].toLowerCase()] = match[2].trim();
	}
	return declarations;
}

function parseRem(rawValue, label) {
	assert.ok(typeof rawValue === 'string', `Expected ${label} to be defined`);
	const match = /^(\d+(?:\.\d+)?)rem$/i.exec(rawValue.trim());
	assert.ok(match, `Expected ${label} to be a rem length, got "${rawValue}"`);
	return Number.parseFloat(match[1]);
}

function findMergedDeclarations(rules, selector) {
	const matching = rules.filter((entry) => entry.header === selector);
	assert.ok(matching.length > 0, `Expected CSS rule "${selector}" to exist`);
	return matching.reduce(
		(merged, rule) => ({ ...merged, ...extractDeclarations(rule.body) }),
		{},
	);
}

const TOP_LEVEL_RULES = parseRules(CSS_TEXT);
const NARROW_SWAP_MEDIA_RULES = TOP_LEVEL_RULES
	.filter((rule) => /^@media\s*\(max-width:\s*3[04]rem\)$/i.test(rule.header))
	.flatMap((mediaRule) => parseRules(mediaRule.body));

test('.clm-admin-dialog--swap defines rem-based scroll-padding-top to clear sticky .clm-swap-controls', () => {
	const controlsDecls = findMergedDeclarations(TOP_LEVEL_RULES, '.clm-swap-controls');
	assert.equal(controlsDecls.position, 'sticky', 'Expected .clm-swap-controls to remain sticky');

	const dialogDecls = findMergedDeclarations(TOP_LEVEL_RULES, '.clm-admin-dialog--swap');
	assert.equal(
		dialogDecls['scroll-padding-top'],
		'var(--clm-swap-scroll-padding-top)',
		'Expected .clm-admin-dialog--swap to apply scroll-padding-top via --clm-swap-scroll-padding-top',
	);

	const baseOffset = parseRem(
		dialogDecls['--clm-swap-scroll-padding-top'],
		'.clm-admin-dialog--swap --clm-swap-scroll-padding-top',
	);
	assert.ok(
		baseOffset >= 10.5,
		`Expected base --clm-swap-scroll-padding-top >= 10.5rem to clear .clm-swap-controls across text scales, got ${baseOffset}rem`,
	);
});

test('narrow viewport media query increases --clm-swap-scroll-padding-top when .clm-swap-meta wraps', () => {
	const baseDialogDecls = findMergedDeclarations(TOP_LEVEL_RULES, '.clm-admin-dialog--swap');
	const baseOffset = parseRem(
		baseDialogDecls['--clm-swap-scroll-padding-top'],
		'base .clm-admin-dialog--swap --clm-swap-scroll-padding-top',
	);

	const narrowDialogDecls = findMergedDeclarations(NARROW_SWAP_MEDIA_RULES, '.clm-admin-dialog--swap');
	const narrowOffset = parseRem(
		narrowDialogDecls['--clm-swap-scroll-padding-top'],
		'narrow .clm-admin-dialog--swap --clm-swap-scroll-padding-top',
	);

	assert.ok(
		narrowOffset >= 12.5,
		`Expected narrow-viewport --clm-swap-scroll-padding-top >= 12.5rem for wrapped .clm-swap-meta, got ${narrowOffset}rem`,
	);
	assert.ok(
		narrowOffset > baseOffset,
		`Expected narrow-viewport --clm-swap-scroll-padding-top (${narrowOffset}rem) to exceed base (${baseOffset}rem)`,
	);
});
