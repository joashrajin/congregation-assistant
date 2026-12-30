/**
 * Automated WCAG 2.2 SC 2.5.3 (Label in Name, failure F96) DOM assertion guard.
 *
 * Works in both JSDOM and lightweight custom DOM harnesses (capability checks only,
 * no `instanceof HTMLElement`).
 */

function normalizeLabelText(value) {
	return String(value ?? "").trim().replace(/\s+/g, " ");
}

function isHiddenFromVisibleLabel(node) {
	if (!node || typeof node.getAttribute !== "function") return false;
	if (node.hidden === true || node.getAttribute("hidden") != null) return true;
	if (node.getAttribute("aria-hidden") === "true") return true;
	const className = typeof node.className === "string"
		? node.className
		: String(node.getAttribute("class") || "");
	return /\b(?:screen-reader-text|clm-sr-only)\b/.test(className);
}

const EMBEDDED_FORM_CONTROL_TAGS = new Set(["INPUT", "TEXTAREA", "SELECT", "BUTTON"]);

function childList(node) {
	if (!node) return [];
	if (node.childNodes && node.childNodes.length) return Array.from(node.childNodes);
	if (Array.isArray(node.children)) return node.children;
	return [];
}

function elementChildren(node) {
	if (!node) return [];
	if (Array.isArray(node.children)) return node.children;
	if (node.childNodes && node.childNodes.length) return Array.from(node.childNodes);
	return [];
}

function tagNameOf(node) {
	return String(node?.tagName || "").toUpperCase();
}

function collectVisibleText(root, skipEmbeddedControls = false) {
	if (!root) return "";
	const parts = [];
	const visit = (node, isRoot = false) => {
		if (!node) return;
		if (typeof node === "string") {
			parts.push(node);
			return;
		}
		if (node.nodeType === 3) {
			parts.push(node.nodeValue ?? node.textContent ?? "");
			return;
		}
		if (!isRoot && skipEmbeddedControls && EMBEDDED_FORM_CONTROL_TAGS.has(tagNameOf(node))) {
			return;
		}
		if (isHiddenFromVisibleLabel(node)) return;
		const children = childList(node);
		if (children.length > 0) {
			for (const child of children) visit(child, false);
			return;
		}
		if (typeof node.textContent === "string") {
			parts.push(node.textContent);
		}
	};
	visit(root, true);
	return normalizeLabelText(parts.join(" "));
}

/**
 * Computes the visible text label inside a button element, excluding `aria-hidden`,
 * `hidden`, `.screen-reader-text`, and `.clm-sr-only` descendants.
 *
 * @param {object} button
 * @returns {string}
 */
export function visibleButtonText(button) {
	return collectVisibleText(button, false);
}

/**
 * Computes the visible text inside a `<label>` element, excluding hidden descendants
 * and embedded form controls (`input`, `textarea`, `select`, `button`).
 *
 * @param {object} label
 * @returns {string}
 */
export function visibleLabelText(label) {
	return collectVisibleText(label, true);
}

function isInspectableFormControl(node) {
	const tag = tagNameOf(node);
	if (tag === "TEXTAREA" || tag === "SELECT") return true;
	if (tag !== "INPUT") return false;
	const rawType = typeof node.getAttribute === "function"
		? (node.getAttribute("type") ?? node.type ?? "text")
		: (node.type ?? "text");
	return String(rawType).trim().toLowerCase() !== "hidden";
}

function collectControlsAndLabels(root) {
	const buttons = [];
	const formControls = [];
	const labelsByFor = new Map();
	if (!root || typeof root !== "object") {
		return { buttons, formControls, labelsByFor };
	}

	const walk = (node, enclosingLabel) => {
		if (!node || typeof node !== "object") return;
		const tag = tagNameOf(node);
		const role = typeof node.getAttribute === "function" ? node.getAttribute("role") : "";
		if (tag === "BUTTON" || role === "button") {
			buttons.push(node);
		}
		let nextLabel = enclosingLabel;
		if (tag === "LABEL") {
			nextLabel = node;
			const htmlFor = typeof node.getAttribute === "function"
				? (node.getAttribute("for") ?? node.htmlFor ?? "")
				: (node.htmlFor ?? "");
			const trimmedFor = String(htmlFor || "").trim();
			if (trimmedFor) {
				const existing = labelsByFor.get(trimmedFor) || [];
				existing.push(node);
				labelsByFor.set(trimmedFor, existing);
			}
		} else if (isInspectableFormControl(node)) {
			formControls.push({ control: node, enclosingLabel });
		}
		for (const child of elementChildren(node)) {
			walk(child, nextLabel);
		}
	};

	walk(root, null);
	return { buttons, formControls, labelsByFor };
}

function checkControlViolation(control, visibleText, violations) {
	if (typeof control.getAttribute !== "function") return;
	const rawAriaLabel = control.getAttribute("aria-label");
	if (rawAriaLabel == null) return;
	const ariaLabel = normalizeLabelText(rawAriaLabel);
	if (!ariaLabel) return;
	// Icon-only or non-alphanumeric symbol controls have no visible text label under SC 2.5.3.
	if (!visibleText || !/[\p{L}\p{N}]/u.test(visibleText)) return;
	if (!ariaLabel.toLowerCase().startsWith(visibleText.toLowerCase())) {
		violations.push({ visibleText, ariaLabel });
	}
}

/**
 * Finds all buttons and `<label>`-associated form controls (`input`, `textarea`, `select`)
 * under `root` whose explicit `aria-label` fails WCAG 2.2 SC 2.5.3 (Label in Name) or
 * best-practice prefix ordering (visible text at the start of the accessible name).
 *
 * @param {object} root
 * @returns {Array<{ visibleText: string, ariaLabel: string }>}
 */
export function findLabelInNameViolations(root) {
	const violations = [];
	const { buttons, formControls, labelsByFor } = collectControlsAndLabels(root);

	for (const control of buttons) {
		checkControlViolation(control, visibleButtonText(control), violations);
	}

	for (const { control, enclosingLabel } of formControls) {
		const associatedLabels = [];
		const id = typeof control.getAttribute === "function"
			? String(control.getAttribute("id") ?? control.id ?? "").trim()
			: String(control.id ?? "").trim();
		if (id && labelsByFor.has(id)) {
			for (const label of labelsByFor.get(id)) {
				if (!associatedLabels.includes(label)) associatedLabels.push(label);
			}
		}
		if (enclosingLabel && !associatedLabels.includes(enclosingLabel)) {
			associatedLabels.push(enclosingLabel);
		}
		if (associatedLabels.length === 0) continue;
		const visibleText = normalizeLabelText(
			associatedLabels.map((label) => visibleLabelText(label)).filter(Boolean).join(" "),
		);
		checkControlViolation(control, visibleText, violations);
	}

	return violations;
}

/**
 * Throws if any button or `<label>`-associated form control under `root` sets an
 * `aria-label` that splits or omits its visible text (WCAG 2.2 SC 2.5.3 / failure F96).
 *
 * @param {object} root
 * @param {string} [contextLabel]
 */
export function assertLabelInName(root, contextLabel = "rendered DOM") {
	const violations = findLabelInNameViolations(root);
	if (violations.length === 0) return;
	const detail = violations
		.map((item) => `  - visible "${item.visibleText}" vs aria-label "${item.ariaLabel}"`)
		.join("\n");
	throw new Error(`WCAG 2.2 SC 2.5.3 (Label in Name / F96) violation in ${contextLabel}:\n${detail}`);
}

/**
 * Alias retained for existing callers; validates both buttons and `<label>`-associated
 * form controls under `root` against WCAG 2.2 SC 2.5.3 (Label in Name / failure F96).
 *
 * @param {object} root
 * @param {string} [contextLabel]
 */
export function assertButtonsLabelInName(root, contextLabel = "rendered DOM") {
	assertLabelInName(root, contextLabel);
}
