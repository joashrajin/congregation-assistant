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

function styleRules(rules) {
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

const TOP_LEVEL_RULES = parseTopLevelRules(CSS_TEXT);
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

const STYLE_RULES = styleRules(TOP_LEVEL_RULES);

const SURFACE_TOKENS = [
	'--clm-app-surface-low',
	'--clm-app-surface',
	'--clm-app-bg',
	'--clm-app-surface-high',
];

const DAY_OFF_SELECTOR = '.clm-pioneer-grid td.clm-pioneer-day-off';
const DAY_OFF_NUMBER_SELECTOR = '.clm-pioneer-grid td.clm-pioneer-day-off .clm-pioneer-day-number';

test('light-mode --clm-app-muted-subtle meets WCAG 2.2 SC 1.4.3 (>= 4.5:1) on all surfaces', () => {
	assert.ok(LIGHT_ROOT_RULE, 'Light :root rule must exist');
	const lightTokens = extractCustomProperties(LIGHT_ROOT_RULE.body);
	const subtleColor = resolveToken('--clm-app-muted-subtle', lightTokens);

	for (const surfaceToken of SURFACE_TOKENS) {
		const surfaceColor = resolveToken(surfaceToken, lightTokens);
		const ratio = contrastRatio(subtleColor, surfaceColor);
		assert.ok(
			ratio >= 4.5,
			`Light --clm-app-muted-subtle (${subtleColor}) vs ${surfaceToken} (${surfaceColor}) contrast ${ratio.toFixed(2)}:1 must be >= 4.5:1`,
		);
	}
});

test('dark-mode --clm-app-muted-subtle meets WCAG 2.2 SC 1.4.3 (>= 4.5:1) on all surfaces', () => {
	assert.ok(LIGHT_ROOT_RULE, 'Light :root rule must exist');
	assert.ok(DARK_ROOT_RULE, 'Dark @media (prefers-color-scheme: dark) :root rule must exist');

	const darkTokens = {
		...extractCustomProperties(LIGHT_ROOT_RULE.body),
		...extractCustomProperties(DARK_ROOT_RULE.body),
	};
	const subtleColor = resolveToken('--clm-app-muted-subtle', darkTokens);

	for (const surfaceToken of SURFACE_TOKENS) {
		const surfaceColor = resolveToken(surfaceToken, darkTokens);
		const ratio = contrastRatio(subtleColor, surfaceColor);
		assert.ok(
			ratio >= 4.5,
			`Dark --clm-app-muted-subtle (${subtleColor}) vs ${surfaceToken} (${surfaceColor}) contrast ${ratio.toFixed(2)}:1 must be >= 4.5:1`,
		);
	}
});

test('pioneer day-off cells do not use opacity below 1 and use --clm-app-muted-subtle on --clm-app-surface-low', () => {
	const matchingRules = STYLE_RULES.filter((rule) => rule.selectors.includes(DAY_OFF_SELECTOR));
	assert.ok(matchingRules.length > 0, `Expected at least one rule for "${DAY_OFF_SELECTOR}"`);

	const declarations = matchingRules.flatMap((rule) => extractDeclarations(rule.body));

	for (const decl of declarations) {
		if (decl.property === 'opacity') {
			const parsed = Number.parseFloat(decl.value);
			assert.ok(
				!Number.isNaN(parsed) && parsed >= 1,
				`"${DAY_OFF_SELECTOR}" must not set opacity below 1 (found opacity: ${decl.value})`,
			);
		}
	}

	assert.ok(
		declarations.some(
			(decl) => decl.property === 'color' && decl.value === 'var(--clm-app-muted-subtle)',
		),
		`"${DAY_OFF_SELECTOR}" must set color: var(--clm-app-muted-subtle)`,
	);
	assert.ok(
		declarations.some(
			(decl) => decl.property === 'background' && decl.value === 'var(--clm-app-surface-low)',
		),
		`"${DAY_OFF_SELECTOR}" must set background: var(--clm-app-surface-low)`,
	);
	assert.ok(
		declarations.some((decl) => decl.property === 'border-radius'),
		`"${DAY_OFF_SELECTOR}" must set border-radius`,
	);
});

test('pioneer day-off day number uses regular font weight to distinguish from interactive day buttons', () => {
	const matchingRules = STYLE_RULES.filter((rule) =>
		rule.selectors.includes(DAY_OFF_NUMBER_SELECTOR),
	);
	assert.ok(
		matchingRules.length > 0,
		`Expected a rule for "${DAY_OFF_NUMBER_SELECTOR}"`,
	);

	const declarations = matchingRules.flatMap((rule) => extractDeclarations(rule.body));
	assert.ok(
		declarations.some((decl) => decl.property === 'font-weight' && decl.value === '400'),
		`"${DAY_OFF_NUMBER_SELECTOR}" must set font-weight: 400`,
	);
});

test('forced-colors mode preserves GrayText for pioneer day-off cells without redundant opacity', () => {
	assert.ok(FORCED_COLORS_RULES.length > 0, 'Expected @media (forced-colors: active) block');
	const forcedRules = FORCED_COLORS_RULES.flatMap((block) => parseTopLevelRules(block.body));
	const dayOffRules = forcedRules.filter((rule) =>
		rule.header.split(', ').includes(DAY_OFF_SELECTOR),
	);
	assert.ok(dayOffRules.length > 0, `Expected "${DAY_OFF_SELECTOR}" inside @media (forced-colors: active)`);

	const declarations = dayOffRules.flatMap((rule) => extractDeclarations(rule.body));
	assert.ok(
		declarations.some((decl) => decl.property === 'color' && decl.value === 'GrayText'),
		'Expected color: GrayText in forced-colors mode',
	);
	assert.ok(
		!declarations.some((decl) => decl.property === 'opacity'),
		'Did not expect redundant opacity override in forced-colors mode',
	);
});
