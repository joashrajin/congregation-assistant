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

function resolveColorValue(rawValue, tokens, seen = new Set()) {
	const value = rawValue.trim();
	const varMatch = /var\(\s*(--[a-z0-9-]+)\s*\)/i.exec(value);
	if (varMatch) {
		const tokenName = varMatch[1];
		assert.ok(tokenName in tokens, `Expected CSS custom property ${tokenName} to be defined`);
		assert.ok(!seen.has(tokenName), `Circular CSS custom property reference detected for ${tokenName}`);
		const nextSeen = new Set(seen);
		nextSeen.add(tokenName);
		return resolveColorValue(tokens[tokenName], tokens, nextSeen);
	}
	const hexMatch = /#([0-9a-f]{3}|[0-9a-f]{6})\b/i.exec(value);
	assert.ok(hexMatch, `Expected hex color in "${rawValue}"`);
	return `#${hexMatch[1]}`;
}

function parseHexColor(hex) {
	const trimmed = hex.trim();
	const shortMatch = /^#([0-9a-f]{3})$/i.exec(trimmed);
	const fullHex = shortMatch
		? shortMatch[1]
				.split('')
				.map((ch) => ch + ch)
				.join('')
		: (() => {
				const longMatch = /^#([0-9a-f]{6})$/i.exec(trimmed);
				assert.ok(longMatch, `Expected 3-digit or 6-digit hex color, got "${hex}"`);
				return longMatch[1];
			})();

	return [
		Number.parseInt(fullHex.slice(0, 2), 16) / 255,
		Number.parseInt(fullHex.slice(2, 4), 16) / 255,
		Number.parseInt(fullHex.slice(4, 6), 16) / 255,
	];
}

function srgbToLinear(channel) {
	return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
}

function relativeLuminance(hex) {
	const [r, g, b] = parseHexColor(hex).map(srgbToLinear);
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrastRatio(hexA, hexB) {
	const lumA = relativeLuminance(hexA);
	const lumB = relativeLuminance(hexB);
	const lighter = Math.max(lumA, lumB);
	const darker = Math.min(lumA, lumB);
	return (lighter + 0.05) / (darker + 0.05);
}

const TOP_LEVEL_RULES = parseRules(CSS_TEXT);
const ROOT_RULE = TOP_LEVEL_RULES.find((rule) => rule.header === ':root');
const ROOT_TOKENS = ROOT_RULE ? extractDeclarations(ROOT_RULE.body) : {};

function findRuleDeclarations(rules, selector) {
	const rule = rules.find((entry) => entry.header === selector);
	assert.ok(rule, `Expected CSS rule "${selector}" to exist`);
	return extractDeclarations(rule.body);
}

test(':root defines semantic high-contrast control border tokens while preserving --clm-border', () => {
	assert.ok(ROOT_RULE, ':root rule must exist in admin.css');
	assert.equal(ROOT_TOKENS['--clm-border'], '#dcdcde');
	assert.equal(ROOT_TOKENS['--clm-control-border'], '#8c8f94');
	assert.equal(ROOT_TOKENS['--clm-control-border-warning'], 'var(--clm-warn)');
	assert.equal(ROOT_TOKENS['--clm-control-border-hover'], '#2271b1');

	const neutralBorder = resolveColorValue('var(--clm-control-border)', ROOT_TOKENS);
	const warningBorder = resolveColorValue('var(--clm-control-border-warning)', ROOT_TOKENS);
	const hoverBorder = resolveColorValue('var(--clm-control-border-hover)', ROOT_TOKENS);

	assert.equal(neutralBorder, '#8c8f94');
	assert.equal(warningBorder, '#996800');
	assert.equal(hoverBorder, '#2271b1');

	assert.ok(contrastRatio(neutralBorder, '#fff') >= 3.0);
	assert.ok(contrastRatio(neutralBorder, '#f6f7f7') >= 3.0);
	assert.ok(contrastRatio(warningBorder, '#fff') >= 3.0);
	assert.ok(contrastRatio(warningBorder, '#fffaf0') >= 3.0);
	assert.ok(contrastRatio(warningBorder, '#fcf9e8') >= 3.0);
	assert.ok(contrastRatio(warningBorder, '#fcf0c8') >= 3.0);
	assert.ok(contrastRatio(hoverBorder, '#fff') >= 3.0);
	assert.ok(contrastRatio(hoverBorder, '#f6f7f7') >= 3.0);
});

test('resting interactive buttons and selectable controls use --clm-control-border with >= 3:1 contrast', () => {
	const restingSelectors = [
		'.clm-schedule-candidate-button',
		'.clm-territory-progress-cycle-button',
		'.clm-assignment-slot',
		'.clm-group-builder-person',
		'.clm-role-option',
		'.clm-field-service-filter-toggle',
		'.clm-field-service-progress-track',
	];

	for (const selector of restingSelectors) {
		const decls = findRuleDeclarations(TOP_LEVEL_RULES, selector);
		assert.ok(
			decls.border && decls.border.includes('var(--clm-control-border)'),
			`${selector} must reference var(--clm-control-border) in its border declaration`,
		);
		const borderColor = resolveColorValue(decls.border, ROOT_TOKENS);
		const innerBg = resolveColorValue(decls.background, ROOT_TOKENS);

		for (const surface of [innerBg, '#fff', '#f6f7f7']) {
			const ratio = contrastRatio(borderColor, surface);
			assert.ok(
				ratio >= 3.0,
				`${selector} border (${borderColor}) vs ${surface} contrast ${ratio.toFixed(2)}:1 must be >= 3.0:1`,
			);
		}
	}
});

test('warning-state interactive buttons use --clm-control-border-warning with >= 3:1 contrast', () => {
	const potentialToggle = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-schedule-potential-toggle.button');
	assert.equal(potentialToggle['border-color'], 'var(--clm-control-border-warning)');
	const potentialBorder = resolveColorValue(potentialToggle['border-color'], ROOT_TOKENS);
	for (const surface of ['#fcf9e8', '#fcf0c8', '#f6f7f7', '#fff']) {
		const ratio = contrastRatio(potentialBorder, surface);
		assert.ok(
			ratio >= 3.0,
			`.clm-schedule-potential-toggle.button border (${potentialBorder}) vs ${surface} contrast ${ratio.toFixed(2)}:1 must be >= 3.0:1`,
		);
	}

	const conflictCandidate = findRuleDeclarations(
		TOP_LEVEL_RULES,
		'.clm-schedule-candidate-button.is-same-week-conflict',
	);
	assert.equal(conflictCandidate['border-color'], 'var(--clm-control-border-warning)');
	const conflictBorder = resolveColorValue(conflictCandidate['border-color'], ROOT_TOKENS);
	const conflictBg = resolveColorValue(conflictCandidate.background, ROOT_TOKENS);
	for (const surface of [conflictBg, '#fff']) {
		const ratio = contrastRatio(conflictBorder, surface);
		assert.ok(
			ratio >= 3.0,
			`.clm-schedule-candidate-button.is-same-week-conflict border (${conflictBorder}) vs ${surface} contrast ${ratio.toFixed(2)}:1 must be >= 3.0:1`,
		);
	}
});

test('territory cycle button hover uses --clm-control-border-hover and keeps focus/selected rings distinct', () => {
	const hoverDecls = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-territory-progress-cycle-button:hover');
	assert.equal(hoverDecls['border-color'], 'var(--clm-control-border-hover)');
	const hoverBorder = resolveColorValue(hoverDecls['border-color'], ROOT_TOKENS);
	const hoverBg = resolveColorValue(hoverDecls.background, ROOT_TOKENS);

	for (const surface of [hoverBg, '#fff']) {
		const ratio = contrastRatio(hoverBorder, surface);
		assert.ok(
			ratio >= 3.0,
			`.clm-territory-progress-cycle-button:hover border (${hoverBorder}) vs ${surface} contrast ${ratio.toFixed(2)}:1 must be >= 3.0:1`,
		);
	}

	const focusSelectedDecls = findRuleDeclarations(
		TOP_LEVEL_RULES,
		'.clm-territory-progress-cycle-button:focus-visible, .clm-territory-progress-cycle-button.is-selected',
	);
	assert.ok(
		focusSelectedDecls['box-shadow'] && focusSelectedDecls['box-shadow'].includes('2px'),
		'Territory cycle button focus/selected state must keep its distinct 2px box-shadow ring',
	);
	assert.equal(focusSelectedDecls.outline, '1px solid transparent');
	assert.equal(hoverDecls['box-shadow'], undefined, 'Hover state must not duplicate the 2px focus/selected ring');
});

test('structural card borders retain --clm-border and control state overrides remain intact', () => {
	const cardDecls = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-card');
	assert.equal(cardDecls.border, '1px solid var(--clm-border)');

	const groupSelected = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-group-builder-person.is-selected');
	assert.equal(groupSelected['border-color'], 'var(--clm-primary)');
	const groupConflict = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-group-builder-person.has-conflict');
	assert.equal(groupConflict['border-color'], 'var(--clm-danger)');
	const groupInactive = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-group-builder-person.is-inactive');
	assert.equal(groupInactive['border-style'], 'dashed');

	const roleChecked = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-role-option:has(input:checked)');
	assert.equal(roleChecked['border-color'], 'var(--clm-primary)');
});
