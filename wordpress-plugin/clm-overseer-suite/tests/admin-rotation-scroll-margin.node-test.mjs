import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const CSS_PATH = new URL('../assets/admin.css', import.meta.url);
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

function parsePx(rawValue, label) {
	assert.ok(typeof rawValue === 'string', `Expected ${label} to be defined`);
	const match = /^(\d+(?:\.\d+)?)px$/i.exec(rawValue.trim());
	assert.ok(match, `Expected ${label} to be a pixel length, got "${rawValue}"`);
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
const MOBILE_RULES = TOP_LEVEL_RULES
	.filter((rule) => rule.header === '@media (max-width: 782px)')
	.flatMap((mediaRule) => parseRules(mediaRule.body));

test('.clm-overseer-wrap focusable controls clear #wpadminbar with low specificity', () => {
	const baseSelector = '.clm-overseer-wrap :where(input, select, button, textarea, a, summary, [tabindex]:not([tabindex="-1"]))';
	const decls = findMergedDeclarations(TOP_LEVEL_RULES, baseSelector);
	const topMargin = parsePx(decls['scroll-margin-top'], '.clm-overseer-wrap scroll-margin-top');

	assert.ok(topMargin >= 64, `Expected .clm-overseer-wrap scroll-margin-top >= 64px to clear #wpadminbar, got ${topMargin}px`);
	assert.equal(
		decls['scroll-margin-bottom'],
		undefined,
		'Base .clm-overseer-wrap rule should only set scroll-margin-top so form-specific bottom offsets remain scoped',
	);

	const baseIndex = TOP_LEVEL_RULES.findIndex((rule) => rule.header === baseSelector);
	const settingsIndex = TOP_LEVEL_RULES.findIndex(
		(rule) => rule.header === '.clm-settings-form :is(input, select, button, textarea, a, summary)',
	);
	const rotationIndex = TOP_LEVEL_RULES.findIndex(
		(rule) => rule.header === '.clm-settings-rotations-card .clm-rotation-editor :is(input, select, button, textarea, a, summary)',
	);
	assert.ok(
		baseIndex !== -1 && baseIndex < settingsIndex && baseIndex < rotationIndex,
		'Base .clm-overseer-wrap scroll-margin-top rule should appear before .clm-settings-form and rotation overrides',
	);
});

test('.clm-settings-form focusable controls clear #wpadminbar and bottom sticky save bar', () => {
	const decls = findMergedDeclarations(
		TOP_LEVEL_RULES,
		'.clm-settings-form :is(input, select, button, textarea, a, summary)',
	);

	const topMargin = parsePx(decls['scroll-margin-top'], '.clm-settings-form scroll-margin-top');
	const bottomMargin = parsePx(decls['scroll-margin-bottom'], '.clm-settings-form scroll-margin-bottom');

	assert.ok(topMargin >= 64, `Expected base scroll-margin-top >= 64px to clear #wpadminbar, got ${topMargin}px`);
	assert.equal(bottomMargin, 90, 'Existing scroll-margin-bottom: 90px must remain unchanged');
});

test('desktop rotation controls in .clm-settings-rotations-card clear the sticky .clm-rotation-save-bar', () => {
	const saveBarDecls = findMergedDeclarations(TOP_LEVEL_RULES, '.clm-rotation-save-bar');
	assert.equal(saveBarDecls.position, 'sticky');
	const stickyTop = parsePx(saveBarDecls.top, '.clm-rotation-save-bar top');

	const cardDecls = findMergedDeclarations(TOP_LEVEL_RULES, '.clm-settings-rotations-card');
	const desktopMargin = parsePx(
		cardDecls['--clm-rotation-scroll-margin-top'],
		'.clm-settings-rotations-card --clm-rotation-scroll-margin-top',
	);

	assert.ok(
		desktopMargin >= 136 && desktopMargin > stickyTop + 60,
		`Expected desktop --clm-rotation-scroll-margin-top >= 136px to clear sticky bar at top ${stickyTop}px, got ${desktopMargin}px`,
	);

	const rotationControlDecls = findMergedDeclarations(
		TOP_LEVEL_RULES,
		'.clm-settings-rotations-card .clm-rotation-editor :is(input, select, button, textarea, a, summary)',
	);
	assert.equal(
		rotationControlDecls['scroll-margin-top'],
		'var(--clm-rotation-scroll-margin-top)',
		'Scoped rotation controls must use var(--clm-rotation-scroll-margin-top)',
	);

	const unscopedRule = TOP_LEVEL_RULES.find(
		(rule) => rule.header.startsWith('.clm-rotation-editor :is('),
	);
	assert.equal(
		unscopedRule,
		undefined,
		'Rotation scroll-margin-top must stay scoped to .clm-settings-rotations-card so dialogs are unaffected',
	);
});

test('mobile @media (max-width: 782px) overrides --clm-rotation-scroll-margin-top for the stacked sticky bar', () => {
	const mobileSaveBarDecls = findMergedDeclarations(MOBILE_RULES, '.clm-rotation-save-bar');
	const mobileStickyTop = parsePx(mobileSaveBarDecls.top, 'mobile .clm-rotation-save-bar top');
	assert.equal(mobileSaveBarDecls['flex-direction'], 'column');

	const mobileSaveButtonDecls = findMergedDeclarations(MOBILE_RULES, '.clm-rotation-save-bar .button');
	const mobileButtonMinHeight = parsePx(
		mobileSaveButtonDecls['min-height'],
		'mobile .clm-rotation-save-bar .button min-height',
	);

	const mobileCardDecls = findMergedDeclarations(MOBILE_RULES, '.clm-settings-rotations-card');
	const mobileMargin = parsePx(
		mobileCardDecls['--clm-rotation-scroll-margin-top'],
		'mobile .clm-settings-rotations-card --clm-rotation-scroll-margin-top',
	);

	const desktopCardDecls = findMergedDeclarations(TOP_LEVEL_RULES, '.clm-settings-rotations-card');
	const desktopMargin = parsePx(
		desktopCardDecls['--clm-rotation-scroll-margin-top'],
		'desktop .clm-settings-rotations-card --clm-rotation-scroll-margin-top',
	);

	assert.ok(
		mobileMargin >= 200 && mobileMargin > mobileStickyTop + mobileButtonMinHeight + 60,
		`Expected mobile --clm-rotation-scroll-margin-top >= 200px to clear stacked bar (top ${mobileStickyTop}px + button ${mobileButtonMinHeight}px), got ${mobileMargin}px`,
	);
	assert.ok(
		mobileMargin > desktopMargin,
		`Expected mobile --clm-rotation-scroll-margin-top (${mobileMargin}px) to exceed desktop (${desktopMargin}px)`,
	);
});
