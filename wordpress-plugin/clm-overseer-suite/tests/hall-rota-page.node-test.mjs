// Node-native tests for the hall rota's view-only page script; the filename avoids Vitest discovery.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../assets/hall-rota.js', import.meta.url), 'utf8');
const template = readFileSync(new URL('../templates/hall-rota.php', import.meta.url), 'utf8');
const fixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-hall-duties-v2.json', import.meta.url), 'utf8'));
const key = fixture.view.request.key;

function load() {
	const sandbox = { URL, URLSearchParams, Date };
	sandbox.globalThis = sandbox;
	vm.runInNewContext(source, sandbox, { filename: 'assets/hall-rota.js' });
	return sandbox.ClmHallRota;
}

function element(id, attributes = {}) {
	const attrs = {
		'data-endpoint': 'https://example.test/wp-json/clm-mobile/v1/hall-rota',
		'data-not-planned': 'Not planned yet',
		'data-this-week': 'this week',
		'data-status-loading': 'Loading the rota…',
		'data-status-ready': 'Rota loaded.',
		'data-status-invalid': 'This link is incomplete, or it has been turned off or replaced. Ask whoever sent it for the current link.',
		'data-status-unavailable': 'The rota could not be loaded right now. Check your connection and try again later.',
		...attributes
	};
	return {
		id,
		hidden: true,
		disabled: false,
		focused: false,
		textContent: '',
		className: '',
		scope: '',
		colSpan: 1,
		children: [],
		listeners: {},
		focus() { this.focused = true; },
		setAttribute(name, value) { attrs[name] = value; },
		appendChild(child) { this.children.push(child); return child; },
		addEventListener(type, listener) { this.listeners[type] = listener; },
		getAttribute(name) {
			return Object.prototype.hasOwnProperty.call(attrs, name) ? attrs[name] : null;
		}
	};
}

async function page(hash, answer, configAttributes = {}, options = {}) {
	const elements = new Map();
	const byId = (id) => {
		if (!elements.has(id)) elements.set(id, element(id, id === 'clm-rota-config' ? configAttributes : {}));
		return elements.get(id);
	};
	const requests = [];
	const sandbox = {
		URL,
		URLSearchParams,
		Date,
		JSON,
		location: { hash },
		document: {
			getElementById: byId,
			createElement: (tag) => ({ ...element(tag), tag })
		},
		print: () => { sandbox.printed = true; }
	};
	if (options.fetch !== undefined) {
		if (options.fetch !== null) sandbox.fetch = options.fetch;
	} else {
		sandbox.fetch = async (url, requestOptions) => {
			requests.push({ url, options: requestOptions });
			return answer;
		};
	}
	sandbox.globalThis = sandbox;
	vm.runInNewContext(source, sandbox, { filename: 'assets/hall-rota.js' });
	await new Promise((resolve) => setImmediate(resolve));
	await new Promise((resolve) => setImmediate(resolve));
	return { byId, requests, sandbox };
}

test('reads exactly one well-formed key from the fragment', () => {
	const rota = load();
	assert.equal(rota.parseFragment(`#k=${key}`), key);
	for (const bad of ['', '#', `#k=${key.slice(1)}`, `#k=${key}A`, `#k=${key}&x=1`, `#c=${key}`, `#k=${key.slice(0, 42)}+`, `k=${key}`, `#k=${key}`.padEnd(200, 'x')]) {
		assert.equal(rota.parseFragment(bad), null, bad);
	}
});

test('accepts the contract answer and refuses anything else', () => {
	const rota = load();
	const parsed = rota.parseRota(fixture.view.response);
	assert.deepEqual(JSON.parse(JSON.stringify(parsed.congregations)), fixture.view.response.congregations);
	assert.equal(parsed.weeks.length, 4);
	assert.equal(parsed.weeks[3].cleaning, null);
	for (const bad of [
		null,
		[],
		{ ...fixture.view.response, weeks: 'x' },
		{ ...fixture.view.response, weeks: [{ weekStart: '2026-10-13', cleaning: null, gardening: null }] },
		{ ...fixture.view.response, weeks: [{ weekStart: '2026-10-12', cleaning: '', gardening: null }] },
		{ ...fixture.view.response, weeks: [{ weekStart: '2026-10-12', cleaning: 4, gardening: null }] },
		{ ...fixture.view.response, congregations: Array.from({ length: 6 }, () => 'A') }
	]) {
		assert.throws(() => rota.parseRota(bad), /invalid rota/);
	}
	assert.match(rota.weekLabel('2026-10-12', 'en-GB'), /12 Oct.*18 Oct 2026/);
	assert.match(rota.monthLabel('2026-10-12', 'en-GB'), /October 2026/);
});

test('posts the key in the body, never in the address, and shows the weeks', async () => {
	const { byId, requests } = await page(`#k=${key}`, { status: 200, ok: true, json: async () => fixture.view.response });
	assert.equal(requests.length, 1);
	assert.equal(requests[0].url, 'https://example.test/wp-json/clm-mobile/v1/hall-rota');
	assert.equal(requests[0].options.method, 'POST');
	assert.equal(requests[0].options.credentials, 'omit');
	assert.equal(requests[0].options.referrerPolicy, 'no-referrer');
	assert.deepEqual(JSON.parse(requests[0].options.body), { key });
	assert.equal(byId('clm-rota-ready').hidden, false);
	assert.equal(byId('clm-rota-loading').hidden, true);
	assert.equal(byId('clm-rota-status').textContent, 'Rota loaded.');
	assert.equal(byId('clm-rota-alert').textContent, '');
	assert.equal(byId('clm-rota-congregations').textContent, fixture.view.response.congregations.join(' · '));
	// One row group per month (October, November), each headed by its own month.
	const groups = byId('clm-rota-weeks').children;
	assert.equal(groups.length, 2);
	assert.deepEqual(groups.map((group) => group.tag), ['tbody', 'tbody']);
	assert.deepEqual(groups.map((group) => group.children.length), [4, 2]);
	for (const group of groups) {
		const band = group.children[0];
		assert.equal(band.className, 'month');
		assert.equal(band.children.length, 1);
		assert.equal(band.children[0].tag, 'th');
		// The month heads the rows of its own group, never a column of the whole table.
		assert.equal(band.children[0].scope, 'rowgroup');
		assert.equal(band.children[0].colSpan, 3);
		assert.equal(group.children.filter((row) => row.className === 'month').length, 1);
	}
	assert.match(groups[0].children[0].children[0].textContent, /October 2026/);
	assert.match(groups[1].children[0].children[0].textContent, /November 2026/);
	assert.doesNotMatch(source, /colgroup/);

	const thisWeekRow = groups[0].children[1];
	assert.equal(thisWeekRow.className, 'this-week');
	assert.equal(thisWeekRow.children[0].tag, 'th');
	assert.equal(thisWeekRow.children[0].scope, 'row');
	assert.equal(thisWeekRow.children[0].className, 'week');
	assert.equal(thisWeekRow.children[0].children.length, 1);
	assert.equal(thisWeekRow.children[0].children[0].tag, 'span');
	assert.equal(thisWeekRow.children[0].children[0].className, 'this-week-label');
	assert.equal(thisWeekRow.children[0].children[0].textContent, ' (this week)');
	assert.equal(thisWeekRow.children[1].tag, 'td');
	assert.equal(thisWeekRow.children[2].tag, 'td');

	const otherWeekRow = groups[0].children[2];
	assert.equal(otherWeekRow.className, '');
	assert.equal(otherWeekRow.children[0].tag, 'th');
	assert.equal(otherWeekRow.children[0].scope, 'row');
	assert.equal(otherWeekRow.children[0].className, 'week');
	assert.equal(otherWeekRow.children[0].children.length, 0);

	const cells = groups[1].children.at(-1).children.map((cell) => cell.textContent);
	assert.deepEqual(cells.slice(1), ['Not planned yet', 'Not planned yet']);
});

test('localizes the current-week label, falls back cleanly, and omits it when not in range', async () => {
	const localized = await page(
		`#k=${key}`,
		{ status: 200, ok: true, json: async () => fixture.view.response },
		{ 'data-this-week': 'cette semaine' }
	);
	const localizedBadge = localized.byId('clm-rota-weeks').children[0].children[1].children[0].children[0];
	assert.equal(localizedBadge.tag, 'span');
	assert.equal(localizedBadge.className, 'this-week-label');
	assert.equal(localizedBadge.textContent, ' (cette semaine)');

	const fallback = await page(
		`#k=${key}`,
		{ status: 200, ok: true, json: async () => fixture.view.response },
		{ 'data-this-week': null }
	);
	assert.equal(fallback.byId('clm-rota-weeks').children[0].children[1].children[0].children[0].textContent, ' (this week)');

	const outside = await page(
		`#k=${key}`,
		{ status: 200, ok: true, json: async () => ({ ...fixture.view.response, thisWeek: '2026-09-28' }) }
	);
	const outsideRows = outside.byId('clm-rota-weeks').children.flatMap((group) => group.children);
	assert.equal(outsideRows.length, 6);
	for (const row of outsideRows) {
		assert.notEqual(row.className, 'this-week');
		assert.equal(row.children[0].children.length, 0);
	}
});

test('a link that was turned off or changed shows no rota', async () => {
	const off = await page(`#k=${key}`, { status: 404, ok: false, json: async () => ({}) });
	assert.equal(off.byId('clm-rota-invalid').hidden, false);
	assert.equal(off.byId('clm-rota-ready').hidden, true);
	assert.equal(off.byId('clm-rota-status').textContent, '');
	assert.equal(
		off.byId('clm-rota-alert').textContent,
		'This link is incomplete, or it has been turned off or replaced. Ask whoever sent it for the current link.'
	);
	const changed = await page('#k=short', { status: 200, ok: true, json: async () => fixture.view.response });
	assert.equal(changed.requests.length, 0);
	assert.equal(changed.byId('clm-rota-invalid').hidden, false);
	assert.equal(changed.byId('clm-rota-status').textContent, '');
	assert.equal(
		changed.byId('clm-rota-alert').textContent,
		'This link is incomplete, or it has been turned off or replaced. Ask whoever sent it for the current link.'
	);
	const down = await page(`#k=${key}`, { status: 500, ok: false, json: async () => ({}) });
	assert.equal(down.byId('clm-rota-unavailable').hidden, false);
	assert.equal(down.byId('clm-rota-status').textContent, '');
	assert.equal(
		down.byId('clm-rota-alert').textContent,
		'The rota could not be loaded right now. Check your connection and try again later.'
	);
	const noFetch = await page(`#k=${key}`, null, {}, { fetch: null });
	assert.equal(noFetch.byId('clm-rota-unavailable').hidden, false);
	assert.equal(noFetch.byId('clm-rota-retry').hidden, true);
	assert.equal(noFetch.byId('clm-rota-status').textContent, '');
	assert.equal(
		noFetch.byId('clm-rota-alert').textContent,
		'The rota could not be loaded right now. Check your connection and try again later.'
	);
	const noEndpoint = await page(`#k=${key}`, null, { 'data-endpoint': '' });
	assert.equal(noEndpoint.byId('clm-rota-unavailable').hidden, false);
	assert.equal(noEndpoint.byId('clm-rota-retry').hidden, true);
	assert.equal(noEndpoint.requests.length, 0);
	const networkError = await page(`#k=${key}`, null, {}, { fetch: async () => { throw new Error('offline'); } });
	assert.equal(networkError.byId('clm-rota-unavailable').hidden, false);
	assert.equal(networkError.byId('clm-rota-retry').disabled, false);
	assert.equal(networkError.byId('clm-rota-status').textContent, '');
	assert.equal(
		networkError.byId('clm-rota-alert').textContent,
		'The rota could not be loaded right now. Check your connection and try again later.'
	);
});

async function flushMicrotasks() {
	await new Promise((resolve) => setImmediate(resolve));
	await new Promise((resolve) => setImmediate(resolve));
}

test('retry recovers from a transient failure, handles 404 on retry, and suppresses duplicate clicks', async () => {
	// 1. Transient 500 followed by successful retry recovery.
	let attempts = 0;
	let resolveSecond;
	const secondPromise = new Promise((resolve) => { resolveSecond = resolve; });
	const recoveryRequests = [];
	const recovery = await page(`#k=${key}`, null, {}, {
		fetch: (url, requestOptions) => {
			attempts += 1;
			recoveryRequests.push({ url, options: requestOptions });
			if (attempts === 1) {
				return Promise.resolve({ status: 500, ok: false, json: async () => ({}) });
			}
			return secondPromise;
		}
	});
	assert.equal(recoveryRequests.length, 1);
	assert.equal(recovery.byId('clm-rota-unavailable').hidden, false);
	assert.equal(recovery.byId('clm-rota-retry').disabled, false);

	// Clicking Try again hides unavailable, shows loading, announces loading, and disables the button.
	recovery.byId('clm-rota-retry').listeners.click();
	assert.equal(recoveryRequests.length, 2);
	assert.equal(recovery.byId('clm-rota-retry').disabled, true);
	assert.equal(recovery.byId('clm-rota-unavailable').hidden, true);
	assert.equal(recovery.byId('clm-rota-loading').hidden, false);
	assert.equal(recovery.byId('clm-rota-status').textContent, 'Loading the rota…');
	assert.equal(recovery.byId('clm-rota-alert').textContent, '');

	// Duplicate click while in flight is suppressed.
	recovery.byId('clm-rota-retry').listeners.click();
	assert.equal(recoveryRequests.length, 2);

	// Resolve the retry with valid rota data.
	resolveSecond({ status: 200, ok: true, json: async () => fixture.view.response });
	await flushMicrotasks();
	assert.equal(recovery.byId('clm-rota-loading').hidden, true);
	assert.equal(recovery.byId('clm-rota-unavailable').hidden, true);
	assert.equal(recovery.byId('clm-rota-ready').hidden, false);
	assert.equal(recovery.byId('clm-rota-status').textContent, 'Rota loaded.');
	assert.equal(recovery.byId('clm-rota-alert').textContent, '');
	assert.equal(recovery.byId('clm-rota-weeks').children.length, 2);
	assert.equal(recovery.byId('clm-rota-ready').focused, true, 'the pressed button is gone, so the rota takes the focus');
	assert.equal(recoveryRequests[1].options.referrerPolicy, 'no-referrer');
	assert.deepEqual(JSON.parse(recoveryRequests[1].options.body), { key });

	// 2. Retry returning 404 switches to #clm-rota-invalid.
	let notFoundAttempts = 0;
	const onRetry404 = await page(`#k=${key}`, null, {}, {
		fetch: async () => {
			notFoundAttempts += 1;
			if (notFoundAttempts === 1) throw new Error('offline');
			return { status: 404, ok: false, json: async () => ({}) };
		}
	});
	assert.equal(onRetry404.byId('clm-rota-unavailable').hidden, false);
	onRetry404.byId('clm-rota-retry').listeners.click();
	await flushMicrotasks();
	assert.equal(notFoundAttempts, 2);
	assert.equal(onRetry404.byId('clm-rota-loading').hidden, true);
	assert.equal(onRetry404.byId('clm-rota-unavailable').hidden, true);
	assert.equal(onRetry404.byId('clm-rota-invalid').hidden, false);
	assert.equal(onRetry404.byId('clm-rota-invalid').focused, true);
	assert.equal(
		onRetry404.byId('clm-rota-alert').textContent,
		'This link is incomplete, or it has been turned off or replaced. Ask whoever sent it for the current link.'
	);

	// 3. Repeated failure re-enables #clm-rota-retry, restores focus, and allows a later retry to succeed.
	let multiAttempts = 0;
	const multiFail = await page(`#k=${key}`, null, { 'data-status-loading': 'Chargement…' }, {
		fetch: async () => {
			multiAttempts += 1;
			if (multiAttempts < 3) return { status: 503, ok: false, json: async () => ({}) };
			return { status: 200, ok: true, json: async () => fixture.view.response };
		}
	});
	assert.equal(multiFail.byId('clm-rota-retry').focused, false);
	multiFail.byId('clm-rota-retry').listeners.click();
	assert.equal(multiFail.byId('clm-rota-status').textContent, 'Chargement…');
	await flushMicrotasks();
	assert.equal(multiFail.byId('clm-rota-unavailable').hidden, false);
	assert.equal(multiFail.byId('clm-rota-retry').disabled, false);
	assert.equal(multiFail.byId('clm-rota-retry').focused, true);

	multiFail.byId('clm-rota-retry').listeners.click();
	await flushMicrotasks();
	assert.equal(multiAttempts, 3);
	assert.equal(multiFail.byId('clm-rota-ready').hidden, false);
	assert.equal(multiFail.byId('clm-rota-unavailable').hidden, true);
});

test('localizes live region announcements and falls back to English when attributes are omitted', async () => {
	const localizedReady = await page(
		`#k=${key}`,
		{ status: 200, ok: true, json: async () => fixture.view.response },
		{ 'data-status-ready': 'Programme chargé.' }
	);
	assert.equal(localizedReady.byId('clm-rota-status').textContent, 'Programme chargé.');
	assert.equal(localizedReady.byId('clm-rota-alert').textContent, '');

	const localizedInvalid = await page(
		'#k=short',
		{ status: 200, ok: true, json: async () => fixture.view.response },
		{ 'data-status-invalid': 'Lien invalide.' }
	);
	assert.equal(localizedInvalid.byId('clm-rota-alert').textContent, 'Lien invalide.');
	assert.equal(localizedInvalid.byId('clm-rota-status').textContent, '');

	const localizedUnavailable = await page(
		`#k=${key}`,
		{ status: 500, ok: false, json: async () => ({}) },
		{ 'data-status-unavailable': 'Programme indisponible.' }
	);
	assert.equal(localizedUnavailable.byId('clm-rota-alert').textContent, 'Programme indisponible.');
	assert.equal(localizedUnavailable.byId('clm-rota-status').textContent, '');

	const fallbackReady = await page(
		`#k=${key}`,
		{ status: 200, ok: true, json: async () => fixture.view.response },
		{ 'data-status-ready': null }
	);
	assert.equal(fallbackReady.byId('clm-rota-status').textContent, 'Rota loaded.');

	const fallbackInvalid = await page(
		'#k=short',
		{ status: 200, ok: true, json: async () => fixture.view.response },
		{ 'data-status-invalid': null }
	);
	assert.equal(
		fallbackInvalid.byId('clm-rota-alert').textContent,
		'This link is incomplete, or it has been turned off or replaced. Ask whoever sent it for the current link.'
	);

	const fallbackUnavailable = await page(
		`#k=${key}`,
		{ status: 500, ok: false, json: async () => ({}) },
		{ 'data-status-unavailable': null }
	);
	assert.equal(
		fallbackUnavailable.byId('clm-rota-alert').textContent,
		'The rota could not be loaded right now. Check your connection and try again later.'
	);

	const fallbackLoading = await page(
		`#k=${key}`,
		{ status: 500, ok: false, json: async () => ({}) },
		{ 'data-status-loading': null }
	);
	fallbackLoading.byId('clm-rota-retry').listeners.click();
	assert.equal(fallbackLoading.byId('clm-rota-status').textContent, 'Loading the rota…');
	await flushMicrotasks();
});

test('the page is private, noindex and keeps the key out of logs and referrers', () => {
	assert.match(template, /<meta name="robots" content="noindex,nofollow,noarchive,nosnippet">/);
	assert.match(template, /<meta name="referrer" content="no-referrer">/);
	assert.doesNotMatch(template, /wp_head\(\);|wp_footer\(\);/);
	assert.doesNotMatch(template, /::after/);
	assert.match(template, /thead th \{/);
	assert.match(template, /tr\.month th \{/);
	// The script adds one <tbody> per month to the table, so the template ships none.
	assert.match(template, /<table id="clm-rota-weeks">/);
	assert.doesNotMatch(template, /<tbody/);
	assert.doesNotMatch(template, /colgroup/);
	assert.match(template, /th\.week \{/);
	assert.match(template, /\.this-week-label \{/);
	assert.match(template, /\.sr-only \{/);
	assert.match(template, /<p id="clm-rota-status" class="sr-only no-print" role="status" aria-live="polite" aria-atomic="true"><\/p>/);
	assert.match(template, /<p id="clm-rota-alert" class="sr-only no-print" role="alert" aria-atomic="true"><\/p>/);
	assert.match(template, /<section id="clm-rota-unavailable" class="card" hidden>[\s\S]*?<p class="actions"><button id="clm-rota-retry" class="button" type="button"><\?php esc_html_e\( 'Try again', 'clm-overseer-suite' \); \?><\/button><\/p>[\s\S]*?<\/section>/);
	assert.match(template, /data-this-week="<\?php esc_attr_e\( 'this week', 'clm-overseer-suite' \); \?>"/);
	assert.match(template, /data-status-loading="<\?php esc_attr_e\( 'Loading the rota…', 'clm-overseer-suite' \); \?>"/);
	assert.match(template, /data-status-ready="<\?php esc_attr_e\( 'Rota loaded\.', 'clm-overseer-suite' \); \?>"/);
	assert.match(template, /data-status-invalid="<\?php esc_attr_e\( 'This link is incomplete, or it has been turned off or replaced\. Ask whoever sent it for the current link\.', 'clm-overseer-suite' \); \?>"/);
	assert.match(template, /data-status-unavailable="<\?php esc_attr_e\( 'The rota could not be loaded right now\. Check your connection and try again later\.', 'clm-overseer-suite' \); \?>"/);
	assert.ok(source.length < 16384);
	assert.doesNotMatch(source, /<\/script/i);
	assert.doesNotMatch(source, /history\.replaceState/);
});
