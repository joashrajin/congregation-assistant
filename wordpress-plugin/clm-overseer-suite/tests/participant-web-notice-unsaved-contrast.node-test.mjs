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

function parseTopLevelRules(css) {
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

function extractCustomProperties(blockBody) {
	const tokens = {};
	const pattern = /(--[a-z0-9-]+)\s*:\s*([^;]+);/gi;
	let match;
	while ((match = pattern.exec(blockBody)) !== null) {
		tokens[match[1]] = match[2].trim();
	}
	return tokens;
}

function resolveToken(name, tokens, seen = new Set()) {
	assert.ok(name in tokens, `Expected CSS custom property ${name} to be defined`);
	assert.ok(!seen.has(name), `Circular CSS custom property reference detected for ${name}`);
	const raw = tokens[name];
	const varMatch = /^var\(\s*(--[a-z0-9-]+)\s*\)$/i.exec(raw);
	if (varMatch) {
		const nextSeen = new Set(seen);
		nextSeen.add(name);
		return resolveToken(varMatch[1], tokens, nextSeen);
	}
	return raw;
}

function parseHexColor(hex) {
	const match = /^#([0-9a-f]{6})$/i.exec(hex.trim());
	assert.ok(match, `Expected 6-digit hex color, got "${hex}"`);
	const value = match[1];
	return [
		Number.parseInt(value.slice(0, 2), 16) / 255,
		Number.parseInt(value.slice(2, 4), 16) / 255,
		Number.parseInt(value.slice(4, 6), 16) / 255,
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

function extractDeclarations(body) {
	const declarations = [];
	const pattern = /(?:^|[;\s])([a-z-]+)\s*:\s*([^;]+);?/gi;
	let match;
	while ((match = pattern.exec(body)) !== null) {
		declarations.push({
			property: match[1].toLowerCase(),
			value: match[2].trim(),
		});
	}
	return declarations;
}

function extractVarTokenName(value) {
	const match = /^var\(\s*(--[a-z0-9-]+)\s*\)$/i.exec(value.trim());
	return match ? match[1] : null;
}

const TOP_LEVEL_RULES = parseTopLevelRules(CSS_TEXT);
const BASE_STYLE_RULES = TOP_LEVEL_RULES.filter((rule) => !rule.header.startsWith('@')).map(
	(rule) => ({ ...rule, selectors: rule.header.split(', ') }),
);
const LIGHT_ROOT_RULE = TOP_LEVEL_RULES.find((rule) => rule.header === ':root');
const DARK_MEDIA_RULE = TOP_LEVEL_RULES.find(
	(rule) => rule.header === '@media (prefers-color-scheme: dark)',
);
const DARK_ROOT_RULE = DARK_MEDIA_RULE
	? parseTopLevelRules(DARK_MEDIA_RULE.body).find((rule) => rule.header === ':root')
	: null;
const FORCED_COLORS_RULES = TOP_LEVEL_RULES.filter(
	(rule) => rule.header === '@media (forced-colors: active)',
);

function getThemeTokens() {
	assert.ok(LIGHT_ROOT_RULE, 'Light :root rule must exist');
	assert.ok(DARK_ROOT_RULE, 'Dark @media (prefers-color-scheme: dark) :root rule must exist');
	const lightTokens = extractCustomProperties(LIGHT_ROOT_RULE.body);
	const darkTokens = {
		...lightTokens,
		...extractCustomProperties(DARK_ROOT_RULE.body),
	};
	return { light: lightTokens, dark: darkTokens };
}

function getBaseDeclaration(selector, property) {
	const matchingRules = BASE_STYLE_RULES.filter((rule) => rule.selectors.includes(selector));
	assert.ok(matchingRules.length > 0, `Expected at least one base rule for "${selector}"`);
	const matchingDecls = matchingRules
		.flatMap((rule) => extractDeclarations(rule.body))
		.filter((decl) => decl.property === property);
	assert.ok(
		matchingDecls.length > 0,
		`Expected "${selector}" to declare ${property}`,
	);
	return matchingDecls[matchingDecls.length - 1];
}

test('notice success and error borders use adaptive theme tokens and meet WCAG 2.2 SC 1.4.11 (>= 3:1) in light and dark modes', () => {
	const themes = getThemeTokens();
	const noticeCases = [
		{
			selector: '.clm-app-notice--success',
			expectedToken: '--clm-app-success',
		},
		{
			selector: '.clm-app-notice--error',
			expectedToken: '--clm-app-error',
		},
	];
	const adjacentBackgrounds = ['--clm-app-surface', '--clm-app-bg'];

	for (const { selector, expectedToken } of noticeCases) {
		const decl = getBaseDeclaration(selector, 'border-left-color');
		const tokenName = extractVarTokenName(decl.value);
		assert.equal(
			tokenName,
			expectedToken,
			`"${selector}" must set border-left-color: var(${expectedToken}) instead of "${decl.value}"`,
		);

		for (const [mode, tokens] of Object.entries(themes)) {
			const borderColor = resolveToken(tokenName, tokens);
			for (const bgToken of adjacentBackgrounds) {
				const bgColor = resolveToken(bgToken, tokens);
				const ratio = contrastRatio(borderColor, bgColor);
				assert.ok(
					ratio >= 3,
					`${mode} "${selector}" ${tokenName} (${borderColor}) vs ${bgToken} (${bgColor}) contrast ${ratio.toFixed(2)}:1 must be >= 3:1`,
				);
			}
		}
	}
});

test('unsaved status dot uses --clm-app-warning-border and meets WCAG 2.2 SC 1.4.11 (>= 3:1) in light and dark modes', () => {
	const themes = getThemeTokens();
	const decl = getBaseDeclaration('.clm-ops-unsaved-dot', 'background');
	const tokenName = extractVarTokenName(decl.value);
	assert.equal(
		tokenName,
		'--clm-app-warning-border',
		`".clm-ops-unsaved-dot" must set background: var(--clm-app-warning-border) instead of "${decl.value}"`,
	);

	const adjacentBackgrounds = [
		'--clm-app-warning-bg',
		'--clm-app-surface',
		'--clm-app-bg',
	];

	for (const [mode, tokens] of Object.entries(themes)) {
		const dotColor = resolveToken(tokenName, tokens);
		for (const bgToken of adjacentBackgrounds) {
			const bgColor = resolveToken(bgToken, tokens);
			const ratio = contrastRatio(dotColor, bgColor);
			assert.ok(
				ratio >= 3,
				`${mode} ".clm-ops-unsaved-dot" ${tokenName} (${dotColor}) vs ${bgToken} (${bgColor}) contrast ${ratio.toFixed(2)}:1 must be >= 3:1`,
			);
		}
	}
});

test('forced-colors mode keeps the unsaved status dot visible with CanvasText', () => {
	assert.ok(FORCED_COLORS_RULES.length > 0, 'Expected @media (forced-colors: active) block');
	const forcedRules = FORCED_COLORS_RULES.flatMap((block) => parseTopLevelRules(block.body));
	const dotRules = forcedRules.filter((rule) =>
		rule.header.split(', ').includes('.clm-ops-unsaved-dot'),
	);
	assert.ok(
		dotRules.length > 0,
		'Expected ".clm-ops-unsaved-dot" inside @media (forced-colors: active)',
	);

	const declarations = dotRules.flatMap((rule) => extractDeclarations(rule.body));
	assert.ok(
		declarations.some((decl) => decl.property === 'background' && decl.value === 'CanvasText'),
		'Expected background: CanvasText for ".clm-ops-unsaved-dot" in forced-colors mode',
	);

	// Both rules are as specific as each other, so the later one wins.
	const base = CSS_TEXT.indexOf('\n.clm-ops-unsaved-dot {');
	const forced = CSS_TEXT.lastIndexOf('\n  .clm-ops-unsaved-dot {');
	assert.ok(base > 0 && forced > base, 'the forced-colors rule must come after the dot\u2019s own rule');
});
