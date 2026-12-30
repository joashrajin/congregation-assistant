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

function resolveTokenValue(rawValue, tokens, seen = new Set()) {
	const value = rawValue.trim();
	const varMatch = /var\(\s*(--[a-z0-9-]+)\s*\)/i.exec(value);
	if (varMatch) {
		const tokenName = varMatch[1];
		assert.ok(tokenName in tokens, `Expected CSS custom property ${tokenName} to be defined`);
		assert.ok(!seen.has(tokenName), `Circular CSS custom property reference detected for ${tokenName}`);
		const nextSeen = new Set(seen);
		nextSeen.add(tokenName);
		return resolveTokenValue(tokens[tokenName], tokens, nextSeen);
	}
	return value;
}

function parseColor(rawValue, tokens) {
	const value = resolveTokenValue(rawValue, tokens);

	const hexMatch = /#([0-9a-f]{3}|[0-9a-f]{6})\b/i.exec(value);
	if (hexMatch) {
		const rawHex = hexMatch[1];
		const fullHex =
			rawHex.length === 3
				? rawHex
						.split('')
						.map((ch) => ch + ch)
						.join('')
				: rawHex;
		return {
			r: Number.parseInt(fullHex.slice(0, 2), 16),
			g: Number.parseInt(fullHex.slice(2, 4), 16),
			b: Number.parseInt(fullHex.slice(4, 6), 16),
			a: 1,
		};
	}

	const modernRgbMatch =
		/rgba?\(\s*(\d+(?:\.\d+)?)\s+(\d+(?:\.\d+)?)\s+(\d+(?:\.\d+)?)(?:\s*\/\s*(\d+(?:\.\d+)?)(%?))?\s*\)/i.exec(
			value,
		);
	if (modernRgbMatch) {
		const alphaRaw = modernRgbMatch[4] !== undefined ? Number.parseFloat(modernRgbMatch[4]) : 1;
		const alpha = modernRgbMatch[5] === '%' ? alphaRaw / 100 : alphaRaw;
		return {
			r: Number.parseFloat(modernRgbMatch[1]),
			g: Number.parseFloat(modernRgbMatch[2]),
			b: Number.parseFloat(modernRgbMatch[3]),
			a: alpha,
		};
	}

	const legacyRgbMatch =
		/rgba?\(\s*(\d+(?:\.\d+)?)\s*,\s*(\d+(?:\.\d+)?)\s*,\s*(\d+(?:\.\d+)?)(?:\s*,\s*(\d+(?:\.\d+)?)(%?))?\s*\)/i.exec(
			value,
		);
	if (legacyRgbMatch) {
		const alphaRaw = legacyRgbMatch[4] !== undefined ? Number.parseFloat(legacyRgbMatch[4]) : 1;
		const alpha = legacyRgbMatch[5] === '%' ? alphaRaw / 100 : alphaRaw;
		return {
			r: Number.parseFloat(legacyRgbMatch[1]),
			g: Number.parseFloat(legacyRgbMatch[2]),
			b: Number.parseFloat(legacyRgbMatch[3]),
			a: alpha,
		};
	}

	assert.fail(`Unsupported color value "${rawValue}" (resolved "${value}")`);
}

function compositeOver(foreground, background) {
	const alpha = foreground.a;
	return {
		r: foreground.r * alpha + background.r * (1 - alpha),
		g: foreground.g * alpha + background.g * (1 - alpha),
		b: foreground.b * alpha + background.b * (1 - alpha),
		a: 1,
	};
}

function roundChannels(color) {
	return {
		r: Math.round(color.r),
		g: Math.round(color.g),
		b: Math.round(color.b),
		a: color.a,
	};
}

function srgbToLinear(channel255) {
	const normalized = channel255 / 255;
	return normalized <= 0.04045 ? normalized / 12.92 : ((normalized + 0.055) / 1.055) ** 2.4;
}

function relativeLuminance(color) {
	const r = srgbToLinear(color.r);
	const g = srgbToLinear(color.g);
	const b = srgbToLinear(color.b);
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrastRatio(colorA, colorB) {
	const lumA = relativeLuminance(colorA);
	const lumB = relativeLuminance(colorB);
	const lighter = Math.max(lumA, lumB);
	const darker = Math.min(lumA, lumB);
	return (lighter + 0.05) / (darker + 0.05);
}

function findRuleDeclarations(rules, selector) {
	const rule = rules.find((entry) => entry.header === selector);
	assert.ok(rule, `Expected CSS rule "${selector}" to exist`);
	return extractDeclarations(rule.body);
}

const TOP_LEVEL_RULES = parseRules(CSS_TEXT);
const ROOT_RULE = TOP_LEVEL_RULES.find((rule) => rule.header === ':root');
const ROOT_TOKENS = ROOT_RULE ? extractDeclarations(ROOT_RULE.body) : {};

test('active .clm-territory-subtab-count meets WCAG 2.2 SC 1.4.3 (>= 4.5:1) when composited over --clm-primary', () => {
	assert.ok(ROOT_RULE, ':root rule must exist in admin.css');

	const activeTabDecls = findRuleDeclarations(
		TOP_LEVEL_RULES,
		".clm-territory-subtab.is-active, .clm-territory-subtab[aria-pressed='true']",
	);
	const activeCountDecls = findRuleDeclarations(
		TOP_LEVEL_RULES,
		".clm-territory-subtab.is-active .clm-territory-subtab-count, .clm-territory-subtab[aria-pressed='true'] .clm-territory-subtab-count",
	);

	const primaryBg = parseColor(activeTabDecls.background ?? activeTabDecls['background-color'], ROOT_TOKENS);
	const activeTabFg = parseColor(activeTabDecls.color, ROOT_TOKENS);
	const activeTabRatio = contrastRatio(activeTabFg, primaryBg);
	assert.ok(
		activeTabRatio >= 4.5,
		`Active .clm-territory-subtab text contrast ${activeTabRatio.toFixed(2)}:1 must be >= 4.5:1`,
	);

	const pillOverlay = parseColor(activeCountDecls.background ?? activeCountDecls['background-color'], ROOT_TOKENS);
	const pillFg = parseColor(activeCountDecls.color, ROOT_TOKENS);

	const exactCompositedBg = compositeOver(pillOverlay, primaryBg);
	const roundedCompositedBg = roundChannels(exactCompositedBg);

	const exactRatio = contrastRatio(pillFg, exactCompositedBg);
	const roundedRatio = contrastRatio(pillFg, roundedCompositedBg);

	assert.ok(
		exactRatio >= 4.5,
		`Active .clm-territory-subtab-count exact contrast ${exactRatio.toFixed(2)}:1 must be >= 4.5:1`,
	);
	assert.ok(
		roundedRatio >= 4.5,
		`Active .clm-territory-subtab-count rounded contrast ${roundedRatio.toFixed(2)}:1 must be >= 4.5:1`,
	);
});

test('inactive .clm-territory-subtab-count meets WCAG 2.2 SC 1.4.3 (>= 4.5:1)', () => {
	const countDecls = findRuleDeclarations(TOP_LEVEL_RULES, '.clm-territory-subtab-count');
	const countBg = parseColor(countDecls.background ?? countDecls['background-color'], ROOT_TOKENS);
	const countFg = parseColor(countDecls.color, ROOT_TOKENS);
	const ratio = contrastRatio(countFg, countBg);

	assert.ok(
		ratio >= 4.5,
		`Inactive .clm-territory-subtab-count contrast ${ratio.toFixed(2)}:1 must be >= 4.5:1`,
	);
});
