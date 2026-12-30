import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const CSS_PATH = new URL('../assets/admin.css', import.meta.url);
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
const ROOT_RULE = TOP_LEVEL_RULES.find((rule) => rule.header === ':root');
const ROOT_TOKENS = ROOT_RULE ? extractDeclarations(ROOT_RULE.body) : {};

const TARGET_FOCUS_SELECTORS = [
	'.clm-geometry-marker:focus-visible',
	'button.clm-assignment-slot:focus-visible',
	'.clm-schedule-candidate-button:focus-visible',
	'.clm-schedule-candidate-button.is-same-week-conflict:focus-visible',
	'.button.button-primary.clm-button-danger:focus-visible',
];

test(':root defines shared focus outline custom properties', () => {
	assert.ok(ROOT_RULE, ':root rule must exist in admin.css');
	assert.equal(ROOT_TOKENS['--clm-focus-outline-width'], '2px');
	assert.equal(ROOT_TOKENS['--clm-focus-outline-offset'], '2px');
});

test('.clm-geometry-marker does not suppress outlines with outline: none (WCAG F78)', () => {
	const markerDecls = findDeclarationsForSelector(TOP_LEVEL_RULES, '.clm-geometry-marker');
	assert.notEqual(markerDecls.outline, 'none');
	assert.notEqual(markerDecls.outline, '0');
});

test('all four admin control groups define transparent :focus-visible outlines using shared tokens', () => {
	for (const selector of TARGET_FOCUS_SELECTORS) {
		const decls = findDeclarationsForSelector(TOP_LEVEL_RULES, selector);
		assert.equal(
			decls.outline,
			'var(--clm-focus-outline-width) solid transparent',
			`${selector} must set a transparent outline for forced-colors resilience`,
		);
		assert.equal(
			decls['outline-offset'],
			'var(--clm-focus-outline-offset)',
			`${selector} must use the shared focus outline offset`,
		);
	}

	const dangerFocusDecls = findDeclarationsForSelector(
		TOP_LEVEL_RULES,
		'.button.button-primary.clm-button-danger:focus',
	);
	assert.equal(
		dangerFocusDecls['box-shadow'],
		'0 0 0 1px #fff, 0 0 0 3px #8a2424',
		'.button.button-primary.clm-button-danger:focus must keep its standard-mode box-shadow fallback',
	);
});

test('.clm-schedule-candidate-list provides enough padding to avoid clipping outward focus outlines', () => {
	const listDecls = findDeclarationsForSelector(TOP_LEVEL_RULES, '.clm-schedule-candidate-list');
	const paddingPx = Number.parseFloat(listDecls.padding);
	assert.ok(
		Number.isFinite(paddingPx) && paddingPx >= 4,
		`.clm-schedule-candidate-list padding (${listDecls.padding}) must be >= 4px so a 2px outline with 2px offset is not clipped`,
	);
});

test('@media (forced-colors: active) defines consolidated Highlight focus outlines and SVG marker stroke', () => {
	const forcedColorsMedia = TOP_LEVEL_RULES.find((rule) => rule.header === '@media (forced-colors: active)');
	assert.ok(forcedColorsMedia, '@media (forced-colors: active) rule must exist in admin.css');

	const forcedRules = parseRules(forcedColorsMedia.body);

	const sharedFocusRule = forcedRules.find((rule) => {
		const selectors = splitSelectors(rule.header);
		return TARGET_FOCUS_SELECTORS.every((selector) => selectors.includes(selector));
	});
	assert.ok(
		sharedFocusRule,
		'@media (forced-colors: active) must consolidate all four control groups into a shared Highlight focus rule',
	);

	const sharedDecls = extractDeclarations(sharedFocusRule.body);
	assert.equal(sharedDecls.outline, 'var(--clm-focus-outline-width) solid Highlight');
	assert.equal(sharedDecls['outline-offset'], 'var(--clm-focus-outline-offset)');

	const markerVisualDecls = findDeclarationsForSelector(
		forcedRules,
		'.clm-geometry-marker:focus-visible .clm-geometry-marker-visual',
	);
	assert.equal(markerVisualDecls.stroke, 'Highlight');

	const actionItemDecls = findDeclarationsForSelector(
		forcedRules,
		'.clm-territory-action-dropdown .clm-territory-action-item:focus-visible',
	);
	assert.equal(actionItemDecls.outline, '2px solid Highlight');
	assert.equal(actionItemDecls['outline-offset'], '-2px');
});
