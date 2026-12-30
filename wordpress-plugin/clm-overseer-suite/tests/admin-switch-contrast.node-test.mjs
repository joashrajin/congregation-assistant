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

const SURFACE_TOKENS = ['--clm-card', '--clm-bg'];

test('unchecked .clm-switch border and thumb meet WCAG 2.2 SC 1.4.11 (>= 3:1) on card and page surfaces', () => {
	assert.ok(ROOT_RULE, ':root rule must exist in admin.css');

	const switchDecls = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-switch');
	const thumbDecls = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-switch-thumb');

	assert.ok(switchDecls.border && switchDecls.border !== '0', '.clm-switch must define a visible border');
	assert.equal(thumbDecls.width, '16px', '.clm-switch-thumb width must be 16px to fit inside bordered 38x22 box');
	assert.equal(thumbDecls.height, '16px', '.clm-switch-thumb height must be 16px to fit inside bordered 38x22 box');

	const uncheckedBorder = resolveColorValue(switchDecls.border, ROOT_TOKENS);
	const uncheckedTrack = resolveColorValue(switchDecls.background, ROOT_TOKENS);
	const uncheckedThumb = resolveColorValue(thumbDecls.background, ROOT_TOKENS);

	for (const surfaceToken of SURFACE_TOKENS) {
		const surfaceColor = resolveColorValue(`var(${surfaceToken})`, ROOT_TOKENS);
		const borderRatio = contrastRatio(uncheckedBorder, surfaceColor);
		assert.ok(
			borderRatio >= 3,
			`Unchecked .clm-switch border (${uncheckedBorder}) vs ${surfaceToken} (${surfaceColor}) contrast ${borderRatio.toFixed(2)}:1 must be >= 3:1`,
		);
	}

	const thumbVsTrackRatio = contrastRatio(uncheckedThumb, uncheckedTrack);
	assert.ok(
		thumbVsTrackRatio >= 3,
		`Unchecked .clm-switch-thumb (${uncheckedThumb}) vs unchecked track (${uncheckedTrack}) contrast ${thumbVsTrackRatio.toFixed(2)}:1 must be >= 3:1`,
	);
});

test('checked .clm-switch track, border, and thumb meet WCAG 2.2 SC 1.4.11 (>= 3:1) and remain distinct from unchecked state', () => {
	const switchDecls = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-switch');
	const checkedDecls = findRuleDeclarations(TOP_LEVEL_RULES, ".clm-switch[aria-checked='true']");
	const checkedThumbDecls = findRuleDeclarations(
		TOP_LEVEL_RULES,
		".clm-switch[aria-checked='true'] .clm-switch-thumb",
	);

	const uncheckedTrack = resolveColorValue(switchDecls.background, ROOT_TOKENS);
	const checkedTrack = resolveColorValue(checkedDecls.background, ROOT_TOKENS);
	const checkedBorder = resolveColorValue(checkedDecls['border-color'], ROOT_TOKENS);
	const checkedThumb = resolveColorValue(checkedThumbDecls.background, ROOT_TOKENS);

	for (const surfaceToken of SURFACE_TOKENS) {
		const surfaceColor = resolveColorValue(`var(${surfaceToken})`, ROOT_TOKENS);
		const trackRatio = contrastRatio(checkedTrack, surfaceColor);
		const borderRatio = contrastRatio(checkedBorder, surfaceColor);
		assert.ok(
			trackRatio >= 3,
			`Checked .clm-switch track (${checkedTrack}) vs ${surfaceToken} (${surfaceColor}) contrast ${trackRatio.toFixed(2)}:1 must be >= 3:1`,
		);
		assert.ok(
			borderRatio >= 3,
			`Checked .clm-switch border (${checkedBorder}) vs ${surfaceToken} (${surfaceColor}) contrast ${borderRatio.toFixed(2)}:1 must be >= 3:1`,
		);
	}

	const thumbVsTrackRatio = contrastRatio(checkedThumb, checkedTrack);
	assert.ok(
		thumbVsTrackRatio >= 3,
		`Checked .clm-switch-thumb (${checkedThumb}) vs checked track (${checkedTrack}) contrast ${thumbVsTrackRatio.toFixed(2)}:1 must be >= 3:1`,
	);

	const stateDifferenceRatio = contrastRatio(checkedTrack, uncheckedTrack);
	assert.ok(
		stateDifferenceRatio >= 3,
		`Checked track (${checkedTrack}) vs unchecked track (${uncheckedTrack}) contrast ${stateDifferenceRatio.toFixed(2)}:1 must be >= 3:1`,
	);
});

test('.clm-switch preserves visible focus indicator and forced-colors styles', () => {
	const focusDecls = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-switch:focus-visible');
	assert.equal(focusDecls.outline, '2px solid var(--clm-primary)');
	assert.equal(focusDecls['outline-offset'], '2px');

	const forcedColorsMedia = TOP_LEVEL_RULES.find((rule) => rule.header === '@media (forced-colors: active)');
	assert.ok(forcedColorsMedia, '@media (forced-colors: active) rule must exist in admin.css');

	const forcedRules = parseRules(forcedColorsMedia.body);
	const forcedSwitch = findRuleDeclarations(forcedRules, '.clm-switch');
	const forcedThumb = findRuleDeclarations(forcedRules, '.clm-switch-thumb');
	const forcedChecked = findRuleDeclarations(forcedRules, ".clm-switch[aria-checked='true']");
	const forcedCheckedThumb = findRuleDeclarations(
		forcedRules,
		".clm-switch[aria-checked='true'] .clm-switch-thumb",
	);

	assert.equal(forcedSwitch.border, '1px solid ButtonText');
	assert.equal(forcedThumb.background, 'ButtonText');
	assert.equal(forcedChecked['border-color'], 'Highlight');
	assert.equal(forcedChecked.background, 'Highlight');
	assert.equal(forcedCheckedThumb.background, 'HighlightText');
});
