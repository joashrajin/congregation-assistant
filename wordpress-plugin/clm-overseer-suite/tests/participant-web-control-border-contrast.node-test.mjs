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

const TOP_LEVEL_RULES = parseTopLevelRules(CSS_TEXT);
const LIGHT_ROOT_RULE = TOP_LEVEL_RULES.find((rule) => rule.header === ':root');
const DARK_MEDIA_RULE = TOP_LEVEL_RULES.find((rule) =>
	rule.header === '@media (prefers-color-scheme: dark)',
);
const DARK_ROOT_RULE = DARK_MEDIA_RULE
	? parseTopLevelRules(DARK_MEDIA_RULE.body).find((rule) => rule.header === ':root')
	: null;

const SURFACE_TOKENS = [
	'--clm-app-surface',
	'--clm-app-bg',
	'--clm-app-surface-low',
	'--clm-app-surface-high',
];

// Controls that are styled by a class name instead of an element name.
const CLASS_NAMED_CONTROLS = [
	'.clm-topbar-back',
	'.clm-more-item',
	'.clm-button',
	'.clm-schedule-week-button',
	'.clm-inbox-item',
];

// Containers that keep the softer outline.
const SOFT_OUTLINE_CONTAINERS = ['.clm-app-card', '.clm-ops-card'];

const CONTROL_ELEMENTS = /(?:^|[\s>+~])(?:button|input|select|textarea|summary)(?![\w-])[^\s>+~]*$/;
const BORDER_DECLARATION = /(?:^|[;\s])border(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?(?:-color)?\s*:([^;]*)/g;

function styleRules(rules = TOP_LEVEL_RULES) {
	const flat = [];
	for (const rule of rules) {
		if (rule.header.startsWith('@media') || rule.header.startsWith('@supports')) {
			flat.push(...styleRules(parseTopLevelRules(rule.body)));
		} else if (!rule.header.startsWith('@')) {
			flat.push({ ...rule, selectors: rule.header.split(', ') });
		}
	}
	return flat;
}

function borderValues(body) {
	return [...body.matchAll(BORDER_DECLARATION)].map((match) => match[1].trim());
}

const STYLE_RULES = styleRules();

test('light-mode --clm-app-control-border resolves to --clm-app-outline and meets WCAG 2.2 SC 1.4.11 (>= 3:1) on all surfaces', () => {
	assert.ok(LIGHT_ROOT_RULE, 'Light :root rule must exist');
	const lightTokens = extractCustomProperties(LIGHT_ROOT_RULE.body);
	assert.equal(lightTokens['--clm-app-control-border'], 'var(--clm-app-outline)');

	const controlBorder = resolveToken('--clm-app-control-border', lightTokens);

	for (const surfaceToken of SURFACE_TOKENS) {
		const surfaceColor = resolveToken(surfaceToken, lightTokens);
		const ratio = contrastRatio(controlBorder, surfaceColor);
		assert.ok(
			ratio >= 3,
			`Light --clm-app-control-border (${controlBorder}) vs ${surfaceToken} (${surfaceColor}) contrast ${ratio.toFixed(2)}:1 must be >= 3:1`,
		);
	}
});

test('dark-mode --clm-app-control-border resolves to dark --clm-app-outline and meets WCAG 2.2 SC 1.4.11 (>= 3:1) on all surfaces', () => {
	assert.ok(LIGHT_ROOT_RULE, 'Light :root rule must exist');
	assert.ok(DARK_ROOT_RULE, 'Dark @media (prefers-color-scheme: dark) :root rule must exist');

	const darkTokens = {
		...extractCustomProperties(LIGHT_ROOT_RULE.body),
		...extractCustomProperties(DARK_ROOT_RULE.body),
	};

	const controlBorder = resolveToken('--clm-app-control-border', darkTokens);

	for (const surfaceToken of SURFACE_TOKENS) {
		const surfaceColor = resolveToken(surfaceToken, darkTokens);
		const ratio = contrastRatio(controlBorder, surfaceColor);
		assert.ok(
			ratio >= 3,
			`Dark --clm-app-control-border (${controlBorder}) vs ${surfaceToken} (${surfaceColor}) contrast ${ratio.toFixed(2)}:1 must be >= 3:1`,
		);
	}
});

test('no rule for a button, text field, drop-down list or summary uses the soft --clm-app-border outline', () => {
	let checked = 0;
	for (const rule of STYLE_RULES) {
		if (!rule.selectors.some((selector) => CONTROL_ELEMENTS.test(selector))) {
			continue;
		}
		for (const value of borderValues(rule.body)) {
			checked += 1;
			assert.doesNotMatch(
				value,
				/var\(\s*--clm-app-border\s*\)/,
				`"${rule.header}" must use var(--clm-app-control-border), not var(--clm-app-border)`,
			);
		}
	}
	assert.ok(checked > 0, 'Expected at least one control rule with a border');
});

test('controls styled by a class name use --clm-app-control-border', () => {
	for (const selector of CLASS_NAMED_CONTROLS) {
		const values = STYLE_RULES.filter((rule) => rule.selectors.includes(selector)).flatMap((rule) =>
			borderValues(rule.body),
		);
		assert.ok(
			values.some((value) => value.includes('var(--clm-app-control-border)')),
			`"${selector}" must have a border that uses var(--clm-app-control-border)`,
		);
		assert.ok(
			!values.some((value) => /var\(\s*--clm-app-border\s*\)/.test(value)),
			`"${selector}" must not use var(--clm-app-border)`,
		);
	}
});

test('cards keep the softer --clm-app-border outline', () => {
	for (const selector of SOFT_OUTLINE_CONTAINERS) {
		const values = STYLE_RULES.filter((rule) => rule.selectors.includes(selector)).flatMap((rule) =>
			borderValues(rule.body),
		);
		assert.ok(
			values.some((value) => /var\(\s*--clm-app-border\s*\)/.test(value)),
			`"${selector}" must keep var(--clm-app-border)`,
		);
		assert.ok(
			!values.some((value) => value.includes('var(--clm-app-control-border)')),
			`"${selector}" must not use var(--clm-app-control-border)`,
		);
	}
});
