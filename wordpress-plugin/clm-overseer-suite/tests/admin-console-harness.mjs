// Shared jsdom harness that runs the WordPress console (assets/admin-app.js)
// for node:test files. Its name matches neither the node:test glob
// (*.node-test.mjs) nor Vitest's (*.test.mjs), so it is never run on its own.
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

const adminSource = readFileSync(new URL('../assets/admin-app.js', import.meta.url), 'utf8');
const adminStyles = readFileSync(new URL('../assets/admin.css', import.meta.url), 'utf8');
const origin = 'https://example.test';

export function contractFixture(name) {
	return JSON.parse(readFileSync(new URL(`../../../contracts/fixtures/${name}`, import.meta.url), 'utf8'));
}

export function json(body, status = 200) {
	return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

/** A WordPress REST error: { code, message, data: { status } }. */
export function restError(code, message, status) {
	return json({ code, message, data: { status } }, status);
}

/**
 * A contract error as both REST namespaces send it: the fixture's code with
 * the clm_ prefix the server adds, and the fixture's status.
 */
export function contractError(errors, code, message) {
	if (!Object.hasOwn(errors, code)) throw new Error(`The contract lists no error ${code}.`);
	return restError(`clm_${code}`, message, errors[code]);
}

export async function waitFor(predicate, description) {
	const started = Date.now();
	while (!predicate()) {
		if (Date.now() - started > 5000) throw new Error(`Timed out waiting for ${description}.`);
		await new Promise((resolve) => setTimeout(resolve, 5));
	}
}

/** A promise with its resolve function, to hold a response back. */
export function deferred() {
	let resolve;
	const promise = new Promise((done) => { resolve = done; });
	return { promise, resolve };
}

/**
 * Starts the console on one module. `answer(request)` replies to every REST
 * request ({ path, method, query, body }) with a Response; each request is
 * recorded in `requests`, each confirm() question in `confirms`. With
 * `styles`, assets/admin.css is loaded so computed styles can be checked.
 * `config` adds to the page's CLM_OVERSEER settings and `globals` to its
 * window before the console starts (for a page's test hooks). `search` is added
 * to the page's address, for example '&month=2026-11'.
 */
export function startConsole(t, { module, search = '', caps = {}, canManageGroupVisits = false, siteDate = '', styles = false, config = {}, globals = {}, answer }) {
	const dom = new JSDOM(
		`<!doctype html><html><body><p class="clm-js-required">JavaScript is required.</p><div id="clm-overseer-app" data-module="${module}"></div></body></html>`,
		{ url: `${origin}/wp-admin/admin.php?page=clm-overseer-${module}${search}`, runScripts: 'outside-only', pretendToBeVisual: true }
	);
	if (styles) {
		const sheet = dom.window.document.createElement('style');
		sheet.textContent = adminStyles;
		dom.window.document.head.append(sheet);
	}
	const { window } = dom;
	const requests = [];
	const confirms = [];
	let confirmAnswer = true;
	window.CLM_OVERSEER = {
		restRoot: `${origin}/wp-json/clm/v1/`,
		nonce: 'test-nonce',
		module,
		locale: 'en_ZA',
		caps,
		canManageGroupVisits,
		siteDate,
		user: { id: 7, displayName: 'Test Coordinator' },
		congregationProfile: {},
		congregationProfileReadable: true,
		...config
	};
	Object.assign(window, globals);
	window.Headers = Headers;
	const document = window.document;
	const handleConfirmDialog = (dialog) => {
		if (!dialog || dialog.dataset.clmHarnessHandled === 'true') return;
		dialog.dataset.clmHarnessHandled = 'true';
		const message = [...dialog.querySelectorAll('.clm-confirm-dialog-body p, .clm-group-builder-safety p')]
			.map((item) => item.textContent.trim())
			.filter(Boolean)
			.join('\n');
		confirms.push(message);
		if (confirmAnswer === null) return;
		const actions = [...dialog.querySelectorAll('.clm-actions button')];
		const target = confirmAnswer ? actions[0] : actions.at(-1);
		if (target) target.click();
	};
	const confirmObserver = new window.MutationObserver(() => {
		for (const dialog of document.querySelectorAll('.clm-dialog.clm-dialog-confirm')) {
			handleConfirmDialog(dialog);
		}
	});
	confirmObserver.observe(document.body, { childList: true });
	let pending = 0;
	let lastActivity = Date.now();
	window.fetch = async (url, init = {}) => {
		const parsed = new URL(String(url));
		const request = {
			path: parsed.pathname.replace(/^\/wp-json\/clm\/v1\//, ''),
			method: String(init.method || 'GET').toUpperCase(),
			credentials: init.credentials || null,
			query: Object.fromEntries(parsed.searchParams),
			body: typeof init.body === 'string' && init.body !== '' ? JSON.parse(init.body) : null,
			formData: init.body instanceof window.FormData ? Object.fromEntries(init.body.entries()) : null
		};
		requests.push(request);
		pending += 1;
		lastActivity = Date.now();
		try {
			const reply = await answer(request);
			if (!reply) throw new Error(`Unexpected console request: ${request.method} ${request.path}`);
			return reply;
		} finally {
			pending -= 1;
			lastActivity = Date.now();
		}
	};
	window.eval(adminSource);
	// A test may end while the page is still being drawn again after a save;
	// let that finish first, so nothing draws into a closed window.
	t.after(async () => {
		confirmObserver.disconnect();
		const started = Date.now();
		while ((pending > 0 || Date.now() - lastActivity < 30) && Date.now() - started < 2000) {
			await new Promise((resolve) => setTimeout(resolve, 5));
		}
		window.close();
	});
	const mount = document.querySelector('#clm-overseer-app');
	const buttons = (root = document) => [...root.querySelectorAll('button')];
	return {
		window,
		document,
		mount,
		requests,
		confirms,
		answerConfirm(value) {
			confirmAnswer = value;
		},
		/** The button whose aria-label (or text when it has none) is exactly `name`. */
		button(name, root = document) {
			const found = buttons(root).find((control) => (control.getAttribute('aria-label') || control.textContent.trim()) === name);
			if (!found) throw new Error(`No button named "${name}". Buttons: ${buttons(root).map((control) => control.getAttribute('aria-label') || control.textContent.trim()).join(' | ')}`);
			return found;
		},
		hasButton(name, root = document) {
			return buttons(root).some((control) => (control.getAttribute('aria-label') || control.textContent.trim()) === name);
		},
		dialog() {
			return document.querySelector('.clm-dialog');
		},
		/** Types into an input, textarea or select and fires input and change. */
		set(control, value) {
			if (!control) throw new Error('No control to set.');
			control.value = value;
			control.dispatchEvent(new window.Event('input', { bubbles: true }));
			control.dispatchEvent(new window.Event('change', { bubbles: true }));
		},
		writes() {
			return requests.filter((request) => request.method !== 'GET');
		}
	};
}
