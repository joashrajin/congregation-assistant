// Node-native contract harness; the filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const origin = 'https://example.test';
const restRoot = `${origin}/wp-json/clm/v1/`;
const mobileServer = `${origin}/wp-json/clm-mobile/v1`;
const adminScopes = [
	'schedule:read',
	'schedule:candidates',
	'schedule:swap',
	'service-schedule:candidates',
	'service-schedule:swap',
	'public-talks:candidates',
	'public-talks:swap'
];
const linkedAdminScopes = [
	adminScopes[0],
	'assignments:self',
	...adminScopes.slice(1)
];
const adminSource = readFileSync(
	new URL('../assets/admin-app.js', import.meta.url),
	'utf8'
);
const hooks = {};

class FakeNode {
	constructor(tagName = '#text', text = '') {
		this.tagName = tagName.toUpperCase();
		this.children = [];
		this.attributes = new Map();
		this.listeners = new Map();
		this.parentNode = null;
		this.className = '';
		this.disabled = false;
		this.hidden = false;
		this.tabIndex = 0;
		this._textContent = String(text);
	}

	get isConnected() {
		if (this === fakeBody || this === mount) return true;
		let current = this.parentNode;
		while (current) {
			if (current === fakeBody || current === mount) return true;
			current = current.parentNode;
		}
		return false;
	}

	get parentElement() {
		return this.parentNode;
	}

	get textContent() {
		return this._textContent + this.children.map((child) => child.textContent).join('');
	}

	set textContent(value) {
		this._textContent = String(value);
		this.children = [];
	}

	get classList() {
		const classes = () => new Set(this.className.split(/\s+/).filter(Boolean));
		const save = (values) => { this.className = [...values].join(' '); };
		return {
			add: (...names) => {
				const values = classes();
				for (const name of names) values.add(name);
				save(values);
			},
			remove: (...names) => {
				const values = classes();
				for (const name of names) values.delete(name);
				save(values);
			},
			toggle: (name, force) => {
				const values = classes();
				const enabled = force === undefined ? !values.has(name) : Boolean(force);
				if (enabled) values.add(name);
				else values.delete(name);
				save(values);
				return enabled;
			},
			contains: (name) => classes().has(name)
		};
	}

	setAttribute(name, value) {
		this.attributes.set(name, String(value));
	}

	getAttribute(name) {
		return this.attributes.get(name) ?? null;
	}

	hasAttribute(name) {
		return this.attributes.has(name);
	}

	removeAttribute(name) {
		this.attributes.delete(name);
	}

	addEventListener(type, listener) {
		const listeners = this.listeners.get(type) || [];
		listeners.push(listener);
		this.listeners.set(type, listeners);
	}

	append(...children) {
		for (const child of children) {
			child.parentNode = this;
			this.children.push(child);
		}
	}

	// The script adds its announcer next to the mount when the page has none.
	after() {}

	prepend(...children) {
		for (const child of children) child.parentNode = this;
		this.children = [...children, ...this.children];
	}

	replaceChildren(...children) {
		this._textContent = '';
		this.children = [];
		this.append(...children);
	}

	click() {
		if (this.disabled) return;
		for (const listener of this.listeners.get('click') || []) listener({ type: 'click' });
	}

	requestSubmit() {
		for (const listener of this.listeners.get('submit') || []) listener({ type: 'submit', preventDefault() {} });
	}

	matches(selector) {
		if (selector === ':disabled') return Boolean(this.disabled);
		if (selector === 'summary') return this.tagName === 'SUMMARY';
		if (selector === '[hidden],[inert],[aria-hidden="true"]') {
			return Boolean(this.hidden) || this.hasAttribute('hidden') || this.hasAttribute('inert') || this.getAttribute('aria-hidden') === 'true';
		}
		if (selector === 'details:not([open])') return this.tagName === 'DETAILS' && !this.hasAttribute('open');
		return false;
	}

	closest(selector) {
		if (this.matches(selector)) return this;
		let current = this.parentNode;
		while (current) {
			if (current.matches(selector)) return current;
			current = current.parentNode;
		}
		return null;
	}

	focus() {
		fakeDocument.activeElement = this;
	}

	contains(candidate) {
		return candidate === this || this.children.some((child) => child.contains(candidate));
	}

	querySelector(selector) {
		if (selector === 'button' && this.tagName === 'BUTTON') return this;
		if (selector === '.clm-dialog-error' && this.classList.contains('clm-dialog-error')) return this;
		for (const child of this.children) {
			const match = child.querySelector(selector);
			if (match) return match;
		}
		return null;
	}

	querySelectorAll(selector) {
		if (selector === '[data-clm-notice="true"]:not([data-clm-notice-type="error"]):not([data-clm-notice-type="warning"])') {
			const matches = [];
			const visit = (element) => {
				for (const child of element.children) {
					if (child.getAttribute('data-clm-notice') === 'true' && !['error', 'warning'].includes(child.getAttribute('data-clm-notice-type'))) matches.push(child);
					visit(child);
				}
			};
			visit(this);
			return matches;
		}
		const matches = [];
		const visit = (element) => {
			for (const child of element.children) {
				if (child.tagName === 'BUTTON' && !child.disabled) matches.push(child);
				visit(child);
			}
		};
		visit(this);
		return matches;
	}

	remove() {
		if (!this.parentNode) return;
		this.parentNode.children = this.parentNode.children.filter((child) => child !== this);
		this.parentNode = null;
	}
}

const mount = new FakeNode('main');
const fakeBody = new FakeNode('body');
let confirmDialogHandler = () => true;
const originalBodyAppend = fakeBody.append.bind(fakeBody);
fakeBody.append = (...children) => {
	originalBodyAppend(...children);
	for (const child of children) {
		if (!child?.classList?.contains('clm-dialog-backdrop')) continue;
		const dialog = child.children.find((item) => item?.classList?.contains('clm-dialog-confirm'));
		if (!dialog) continue;
		const collect = (node, out = []) => {
			for (const item of node.children) {
				out.push(item);
				collect(item, out);
			}
			return out;
		};
		const all = collect(dialog);
		const body = all.find((item) => item.classList?.contains('clm-confirm-dialog-body') || item.classList?.contains('clm-group-builder-safety'));
		const message = body
			? body.children.filter((item) => item.tagName === 'P').map((item) => item.textContent.trim()).filter(Boolean).join('\n')
			: '';
		const actions = all.find((item) => item.classList?.contains('clm-actions'));
		const buttons = actions ? actions.children.filter((item) => item.tagName === 'BUTTON') : [];
		const answer = confirmDialogHandler(message, dialog);
		const target = answer ? buttons[0] : buttons.at(-1);
		if (target) target.click();
	}
};
const fakeDocument = {
	activeElement: null,
	body: fakeBody,
	// The script listens here for the page being used; these tests send no such events.
	addEventListener: () => {},
	createElement: (tagName) => new FakeNode(tagName),
	createElementNS: (_namespace, tagName) => new FakeNode(tagName),
	createTextNode: (value) => new FakeNode('#text', value),
	getElementById: () => null,
	querySelector: (selector) => selector === '#clm-overseer-app' ? mount : null
};
const browser = {
	CLM_OVERSEER: {
		caps: {
			clm_manage_meeting_program: true,
			clm_manage_service_schedule: true,
			clm_manage_public_talks: true
		},
		mobileTerritoryAccess: null,
		congregationProfileReadable: true,
		pairingGrantTestHooks: true,
		restRoot
	},
	CLM_OVERSEER_PAIRING_TEST_HOOKS: hooks,
	URL,
	URLSearchParams,
	Intl,
	Node: FakeNode,
	HTMLElement: FakeNode,
	HTMLButtonElement: class extends FakeNode {},
	HTMLInputElement: class extends FakeNode {},
	HTMLSelectElement: class extends FakeNode {},
	HTMLTextAreaElement: class extends FakeNode {},
	MutationObserver: class { observe() {} },
	getComputedStyle: () => ({ display: 'block', visibility: 'visible' }),
	// Every dialog registers its leave warning for unsaved changes here; these tests never leave the page.
	addEventListener: () => {},
	removeEventListener: () => {},
	setTimeout: () => 0,
	atob: (value) => Buffer.from(value, 'base64').toString('binary'),
	btoa: (value) => Buffer.from(value, 'binary').toString('base64'),
	document: fakeDocument,
	location: {
		hash: '',
		href: `${origin}/wp-admin/admin.php?page=clm-overseer-mobile`,
		hostname: 'example.test',
		origin,
		protocol: 'https:'
	}
};
browser.window = browser;
browser.globalThis = browser;
vm.runInNewContext(adminSource, browser, {
	filename: 'assets/admin-app.js'
});

const pairingCode = 'A'.repeat(43);
// Web-app codes since plugin 0.1.221: 12 Crockford base32 characters.
const webPairingCode = 'H0K1M2P3Q4R5';

function scopesFor(mode, clientType) {
	if (clientType === 'web' && mode !== 'admin') return ['session:self', 'assignments:self'];
	if (mode === 'participant') return ['schedule:read', 'assignments:self'];
	return adminScopes;
}

function grant(mode = 'admin', clientType = 'android', overrides = {}) {
	const code = overrides.code ?? (clientType === 'web' ? webPairingCode : pairingCode);
	const payload = {
		version: 2,
		server: mobileServer,
		pairingCode: code,
		mode,
		clientType,
		...(overrides.payload || {})
	};
	return {
		mode,
		clientType,
		scopes: scopesFor(mode, clientType),
		pairingCode: code,
		pairingPayload: JSON.stringify(payload),
		pairingQrSvgDataUri: null,
		...overrides.grant
	};
}

function validate(value, mode = 'admin', clientType = 'android') {
	return hooks.validateMobilePairingGrant(value, mode, clientType, mobileServer);
}

function prepare(value, mode = 'admin', clientType = 'android') {
	return hooks.prepareMobilePairingGrant(value, mode, clientType, mobileServer);
}

test('mobile device view defaults to connected and partitions without reordering', () => {
	const devices = [
		{ id: 'connected-a', connectionStatus: 'connected', revokedAt: null },
		{ id: 'disconnected-a', connectionStatus: 'revoked', revokedAt: '2030-01-01 00:00:00' },
		{ id: 'connected-b', connectionStatus: 'connected', revokedAt: '' },
		{ id: 'inactive', connectionStatus: 'inactive', revokedAt: null },
		{ id: 'expired', connectionStatus: 'expired', revokedAt: null },
		{ id: 'disconnected-b', connectionStatus: 'revoked', revokedAt: '2030-01-02 00:00:00' }
	];
	const model = hooks.mobileDeviceListModel(devices);

	assert.equal(model.selected, 'connected');
	assert.equal(model.connectedCount, 2);
	assert.equal(model.disconnectedCount, 4);
	assert.deepEqual(Array.from(model.devices, (device) => device.id), ['connected-a', 'connected-b']);
	assert.deepEqual(devices.map((device) => device.id), [
		'connected-a',
		'disconnected-a',
		'connected-b',
		'inactive',
		'expired',
		'disconnected-b'
	]);
});

test('mobile device view shows only disconnected devices and fails closed to the default view', () => {
	const devices = [
		{ id: 'connected', connectionStatus: 'connected', revokedAt: null },
		{ id: 'inactive', connectionStatus: 'inactive', revokedAt: null },
		{ id: 'expired', connectionStatus: 'expired', revokedAt: null },
		{ id: 'disconnected', connectionStatus: 'revoked', revokedAt: '2030-01-01 00:00:00' }
	];
	const disconnected = hooks.mobileDeviceListModel(devices, 'disconnected');
	const unexpected = hooks.mobileDeviceListModel(devices, 'all');
	const unknownStatus = hooks.mobileDeviceListModel([
		{ id: 'unknown', connectionStatus: 'future-status', revokedAt: null },
		{ id: 'non-string', connectionStatus: 123, revokedAt: null },
		{ id: 'null-status', connectionStatus: null, revokedAt: null },
		{ id: 'legacy-omitted', revokedAt: null }
	]);

	assert.equal(disconnected.selected, 'disconnected');
	assert.deepEqual(Array.from(disconnected.devices, (device) => device.id), ['inactive', 'expired', 'disconnected']);
	assert.equal(unexpected.selected, 'connected');
	assert.deepEqual(Array.from(unexpected.devices, (device) => device.id), ['connected']);
	assert.equal(unknownStatus.connectedCount, 1);
	assert.equal(unknownStatus.disconnectedCount, 3);
	assert.deepEqual(Array.from(unknownStatus.devices, (device) => device.id), ['legacy-omitted']);
});

test('mobile device status controls switch one stable accessible list without refetching', () => {
	const devices = [
		{
			id: 'connected',
			connectionStatus: 'connected',
			deviceName: 'Living room tablet',
			mode: 'participant',
			participantName: 'Alex Example',
			platform: 'android'
		},
		{
			id: 'inactive',
			connectionStatus: 'inactive',
			deviceName: 'Reassigned phone',
			mode: 'admin',
			platform: 'android'
		},
		{
			id: 'expired',
			connectionStatus: 'expired',
			deviceName: '<img src=x onerror=alert(1)>',
			mode: 'participant',
			participantName: 'Pat Example',
			platform: 'android'
		},
		{
			id: 'revoked',
			connectionStatus: 'revoked',
			deviceName: 'Old phone',
			mode: 'admin',
			platform: 'android',
			revokedAt: '2030-01-01 00:00:00'
		}
	];
	const browserView = hooks.mobileDeviceList(devices);
	const tabs = browserView.children[0];
	const liveStatus = browserView.children[1];
	const list = browserView.children[3];
	const [connectedButton, disconnectedButton] = tabs.children;

	assert.equal(tabs.getAttribute('role'), 'group');
	assert.equal(tabs.getAttribute('aria-label'), 'Filter devices by connection status');
	assert.equal(liveStatus.getAttribute('role'), 'status');
	assert.equal(liveStatus.getAttribute('aria-live'), 'polite');
	assert.equal(liveStatus.getAttribute('aria-atomic'), 'true');
	assert.equal(list.getAttribute('role'), 'region');
	assert.equal(list.getAttribute('aria-live'), null);
	assert.equal(connectedButton.getAttribute('type'), 'button');
	assert.equal(connectedButton.getAttribute('aria-controls'), 'clm-mobile-device-list');
	assert.equal(connectedButton.getAttribute('aria-pressed'), 'true');
	assert.equal(disconnectedButton.getAttribute('aria-pressed'), 'false');
	assert.equal(connectedButton.textContent, 'Connected (1)');
	assert.equal(disconnectedButton.textContent, 'Disconnected (3)');
	assert.equal(liveStatus.textContent, 'Showing 1 connected device.');
	assert.match(list.textContent, /Connected devices/);
	assert.match(list.textContent, /Living room tablet/);
	assert.doesNotMatch(list.textContent, /Old phone|<img/);

	disconnectedButton.click();
	assert.equal(browserView.children[0], tabs);
	assert.equal(browserView.children[1], liveStatus);
	assert.equal(browserView.children[3], list);
	assert.equal(connectedButton.getAttribute('aria-pressed'), 'false');
	assert.equal(disconnectedButton.getAttribute('aria-pressed'), 'true');
	assert.equal(liveStatus.textContent, 'Showing 3 disconnected devices.');
	assert.match(list.textContent, /Disconnected devices/);
	assert.match(list.textContent, /Needs attention/);
	assert.match(list.textContent, /Expired/);
	assert.match(list.textContent, /Disconnected/);
	assert.match(list.textContent, /<img src=x onerror=alert\(1\)>/);
	assert.doesNotMatch(list.textContent, /Living room tablet/);

	const actionButtons = [];
	const collectButtons = (element) => {
		if (element.tagName === 'BUTTON') actionButtons.push(element);
		for (const child of element.children) collectButtons(child);
	};
	collectButtons(list);
	// Three row actions, then Clear for the revoked and expired phones (not the one needing attention).
	assert.equal(actionButtons.length, 4);
	assert.equal(actionButtons[3].textContent, 'Clear 2 disconnected devices');
	assert.equal(actionButtons.filter((control) => control.textContent === 'Disconnect').length, 2);
	assert.ok(actionButtons.filter((control) => control.textContent === 'Disconnect').every((control) => !control.disabled));
	assert.equal(actionButtons.find((control) => control.textContent === 'Disconnected')?.disabled, true);

	const emptyView = hooks.mobileDeviceList([]);
	const emptyTabs = emptyView.children[0];
	const emptyStatus = emptyView.children[1];
	const emptyList = emptyView.children[3];
	emptyTabs.children[0].click();
	assert.equal(emptyStatus.textContent, 'Showing 0 connected devices.');
	assert.match(emptyList.textContent, /No connected devices\. Use one of the options above to connect an app\./);
	emptyTabs.children[1].click();
	assert.equal(emptyStatus.textContent, 'Showing 0 disconnected devices.');
	assert.match(emptyList.textContent, /No disconnected devices\./);
});

test('mobile device list shows Never for a login that lasts until it is disconnected', () => {
	const expiryCells = (view) => Array.from(
		view.children[3].children[1].children[0].children[1].children,
		(row) => row.children[4].textContent
	);
	const device = (id, overrides) => ({
		id,
		connectionStatus: 'connected',
		deviceName: `Phone ${id}`,
		mode: 'participant',
		participantName: 'Alex Example',
		platform: 'android',
		...overrides
	});
	const connectedView = hooks.mobileDeviceList([
		device('endless', { refreshExpiresAt: null }),
		device('older', { refreshExpiresAt: '2026-12-01 00:00:00' })
	]);
	// The page remembers the last view chosen, so choose it.
	connectedView.children[0].children[0].click();
	assert.deepEqual(expiryCells(connectedView), ['Never', '2026-12-01 00:00:00']);

	const disconnectedView = hooks.mobileDeviceList([
		device('revoked', { connectionStatus: 'revoked', refreshExpiresAt: null, revokedAt: '2026-11-15 10:00:00' }),
		device('expired', { connectionStatus: 'expired', refreshExpiresAt: '2026-10-01 00:00:00' })
	]);
	disconnectedView.children[0].children[1].click();
	assert.deepEqual(expiryCells(disconnectedView), ['—', '2026-10-01 00:00:00']);
});

test('mobile device disconnect serializes mutation, marks busy, and restores controls', async () => {
	let releaseMutation;
	const mutation = new Promise((resolve) => { releaseMutation = resolve; });
	let revokeCalls = 0;
	const browserView = hooks.mobileDeviceList([
		{
			id: 'connected',
			connectionStatus: 'connected',
			deviceName: 'Hall tablet',
			mode: 'participant',
			participantName: 'Alex Example',
			platform: 'android'
		}
	], async () => {
		revokeCalls += 1;
		await mutation;
	});
	const tabs = browserView.children[0];
	const liveStatus = browserView.children[1];
	const list = browserView.children[3];
	tabs.children[0].click();
	const actionButton = list.children[1].children[0].children[1].children[0].children[6].children[0];

	actionButton.click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(revokeCalls, 1);
	assert.equal(list.getAttribute('aria-busy'), 'true');
	assert.equal(liveStatus.textContent, 'Disconnecting Hall tablet…');
	assert.ok(tabs.children.every((control) => control.disabled));
	assert.equal(actionButton.disabled, true);

	actionButton.click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(revokeCalls, 1);

	releaseMutation();
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(list.getAttribute('aria-busy'), null);
	assert.equal(liveStatus.textContent, 'Showing 1 connected device.');
	assert.ok(tabs.children.every((control) => !control.disabled));
	assert.equal(actionButton.disabled, false);
});

test('mobile device disconnect cancellation and rejection leave usable controls', async () => {
	let revokeCalls = 0;
	const createView = (revoke) => hooks.mobileDeviceList([
		{
			id: 'connected',
			connectionStatus: 'connected',
			deviceName: 'Hall tablet',
			mode: 'participant',
			participantName: 'Alex Example',
			platform: 'android'
		}
	], revoke);
	const actionFor = (view) => {
		view.children[0].children[0].click();
		return view.children[3].children[1].children[0].children[1].children[0].children[6].children[0];
	};

	confirmDialogHandler = () => false;
	const cancelledView = createView(async () => { revokeCalls += 1; });
	const cancelledAction = actionFor(cancelledView);
	cancelledAction.click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(revokeCalls, 0);
	assert.equal(cancelledView.children[3].getAttribute('aria-busy'), null);
	assert.equal(cancelledAction.disabled, false);

	confirmDialogHandler = () => true;
	const rejectedView = createView(async () => {
		revokeCalls += 1;
		throw new Error('The connection failed.');
	});
	const rejectedAction = actionFor(rejectedView);
	rejectedAction.click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(revokeCalls, 1);
	assert.equal(rejectedView.children[3].getAttribute('aria-busy'), null);
	assert.equal(rejectedAction.disabled, false);
	assert.match(mount.textContent, /The connection failed\./);
});

test('disconnected view clears only phones that can never connect again', async () => {
	const devices = [
		{ id: 'live', connectionStatus: 'connected', deviceName: 'Hall tablet', mode: 'participant', participantName: 'Alex Example', platform: 'android' },
		{ id: 'gone', connectionStatus: 'revoked', deviceName: 'Old phone', mode: 'admin', ownerName: 'Sam Example', platform: 'android', revokedAt: '2026-10-09 13:00:00' },
		{ id: 'stale', connectionStatus: 'expired', deviceName: 'Lost phone', mode: 'participant', participantName: 'Kim Example', platform: 'android' },
		{ id: 'attention', connectionStatus: 'inactive', deviceName: 'Needs attention', mode: 'participant', participantName: 'Lee Example', platform: 'android' }
	];
	assert.deepEqual(devices.map(hooks.mobileDeviceIsClearable), [false, true, true, false]);

	let clears = 0;
	let release;
	const pending = new Promise((resolve) => { release = resolve; });
	const view = hooks.mobileDeviceList(devices, async () => {}, async () => {
		clears += 1;
		await pending;
	});
	const tabs = view.children[0];
	const list = view.children[3];
	// The Clear row follows the table: [heading, table, clear row].
	const clearButton = () => list.children[2]?.children?.[0] ?? null;

	tabs.children[0].click();
	assert.equal(clearButton(), null, 'Connected phones are never offered for clearing.');

	tabs.children[1].click();
	assert.equal(clearButton().textContent, 'Clear 2 disconnected devices');

	confirmDialogHandler = () => false;
	clearButton().click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(clears, 0, 'Nothing is cleared without confirmation.');

	confirmDialogHandler = () => true;
	clearButton().click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(clears, 1);
	assert.equal(list.getAttribute('aria-busy'), 'true');
	clearButton().click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(clears, 1, 'A second click while clearing does nothing.');
	release();
	await new Promise((resolve) => setImmediate(resolve));
	assert.equal(list.getAttribute('aria-busy'), null);
});

test('clearing disconnected devices posts once, refreshes, and reports the count', async () => {
	const calls = [];
	const cleared = await hooks.clearDisconnectedMobileDevices({
		clear: async () => { calls.push('clear'); return { cleared: 2 }; },
		refresh: async () => { calls.push('refresh'); }
	});
	assert.equal(cleared, true);
	assert.deepEqual(calls, ['clear', 'refresh']);
	assert.match(mount.textContent, /Cleared 2 disconnected devices\./);
});

test('latest mobile device render wins and focuses its selected filter after mounting', async () => {
	let resolveOlder;
	let resolveNewer;
	const olderDevices = new Promise((resolve) => { resolveOlder = resolve; });
	const newerDevices = new Promise((resolve) => { resolveNewer = resolve; });
	const viewSelection = hooks.mobileDeviceList([]);
	viewSelection.children[0].children[1].click();

	const olderRender = hooks.renderMobile({
		focusSelectedFilter: true,
		loadDevices: () => olderDevices
	});
	const newerRender = hooks.renderMobile({
		focusSelectedFilter: true,
		loadDevices: () => newerDevices
	});
	resolveNewer([{ id: 'newer', deviceName: 'Newer phone', connectionStatus: 'revoked', mode: 'admin' }]);
	await newerRender;

	const winningBrowser = mount.children[2];
	const winningTabs = winningBrowser.children[0];
	assert.match(mount.textContent, /Newer phone/);
	assert.equal(winningTabs.children[1].getAttribute('aria-pressed'), 'true');
	assert.equal(fakeDocument.activeElement, winningTabs.children[1]);
	assert.equal(fakeDocument.activeElement.parentNode.parentNode.parentNode, mount);

	resolveOlder([{ id: 'older', deviceName: 'Older phone', connectionStatus: 'connected', mode: 'admin' }]);
	await olderRender;
	assert.match(mount.textContent, /Newer phone/);
	assert.doesNotMatch(mount.textContent, /Older phone/);
	assert.equal(mount.children[2], winningBrowser);
	assert.equal(fakeDocument.activeElement, winningTabs.children[1]);
});

test('successful disconnect with failed refresh shows a focused retryable explanation', async () => {
	const result = await hooks.revokeMobileDevice(
		{ id: 'connected', deviceName: 'Hall tablet' },
		{
			disconnect: async () => {},
			refresh: async () => { throw new Error('The server is temporarily unavailable.'); }
		}
	);
	const errorBox = mount.children[0];
	const retryButton = errorBox.querySelector('button');

	assert.equal(result, false);
	assert.equal(errorBox.getAttribute('role'), 'alert');
	assert.match(errorBox.textContent, /The device was disconnected, but the device list could not refresh\./);
	assert.match(errorBox.textContent, /The server is temporarily unavailable\./);
	assert.equal(retryButton.textContent, 'Try again');
	assert.equal(fakeDocument.activeElement, retryButton);
});

test('accepts only the exact version-2 administrator Android payload', () => {
	const payload = validate(grant());

	assert.deepEqual(
		JSON.parse(JSON.stringify(payload)),
		{
			version: 2,
			server: mobileServer,
			pairingCode,
			mode: 'admin',
			clientType: 'android'
		}
	);
	assert.throws(
		() => validate(grant('admin', 'android', { payload: { unexpected: true } })),
		/invalid pairing response/
	);
});

test('accepts the exact linked-administrator scope contract', () => {
	const payload = validate(grant('admin', 'android', {
		grant: { scopes: linkedAdminScopes }
	}));

	assert.equal(payload.mode, 'admin');
	assert.equal(payload.clientType, 'android');
});

test('predicts and validates the exact territory-only Group Overseer contract', () => {
	const previousCaps = browser.CLM_OVERSEER.caps;
	const previousAccess = browser.CLM_OVERSEER.mobileTerritoryAccess;
	browser.CLM_OVERSEER.caps = {
		clm_access_console: true,
		clm_view_group_members: true,
		clm_manage_field_service: true,
		clm_manage_access: true,
		clm_manage_territories: false,
		clm_manage_service_schedule: false,
		clm_manage_meeting_program: false,
		clm_manage_public_talks: false
	};
	browser.CLM_OVERSEER.mobileTerritoryAccess = 'allocated';
	try {
		const groupOverseerScopes = [
			'session:self', 'territories:cards:read', 'territories:request', 'territories:complete',
			'field-service:read', 'field-service:write'
		];
		assert.equal(hooks.mobileTerritoryPairingAccess(), 'allocated');
		assert.deepEqual(Array.from(hooks.expectedMobilePairingScopes('admin', 'android')), groupOverseerScopes);
		const payload = validate(grant('admin', 'android', {
			grant: { scopes: groupOverseerScopes }
		}));
		assert.equal(payload.mode, 'admin');
		for (const invalid of [
			['schedule:read', 'territories:cards:read'],
			['session:self', 'assignments:self', ...groupOverseerScopes.slice(1)],
			['session:self', 'territories:cards:read'],
			['session:self']
		]) {
			assert.throws(
				() => validate(grant('admin', 'android', { grant: { scopes: invalid } })),
				/invalid pairing response/
			);
		}
	} finally {
		browser.CLM_OVERSEER.caps = previousCaps;
		browser.CLM_OVERSEER.mobileTerritoryAccess = previousAccess;
	}
});

test('a Group Overseer who coordinates public talks reads the schedule and his groups\' cards, never managing territories', () => {
	const previousCaps = browser.CLM_OVERSEER.caps;
	const previousAccess = browser.CLM_OVERSEER.mobileTerritoryAccess;
	const previousAssignments = browser.CLM_OVERSEER.specialAssignments;
	browser.CLM_OVERSEER.caps = {
		clm_access_console: true,
		clm_view_group_members: true,
		clm_manage_field_service: true,
		clm_manage_territories: false,
		clm_manage_service_schedule: false,
		clm_manage_meeting_program: false,
		// WordPress reads the duty as the capability (Admin::current_capabilities()).
		clm_manage_public_talks: true
	};
	browser.CLM_OVERSEER.mobileTerritoryAccess = 'allocated';
	browser.CLM_OVERSEER.specialAssignments = ['public_talk_coordinator'];
	try {
		// Mobile::admin_scopes() for that account, in the same order.
		const expected = [
			'schedule:read', 'public-talks:candidates', 'public-talks:swap', 'field-service:read', 'field-service:write',
			'territories:cards:read', 'territories:request', 'territories:complete', 'participants:read'
		];
		assert.equal(hooks.mobilePairingIsTerritoryOnly(), false);
		assert.deepEqual(Array.from(hooks.expectedMobilePairingScopes('admin', 'android')), expected);
		validate(grant('admin', 'android', { grant: { scopes: expected } }));
		validate(grant('admin', 'android', { grant: { scopes: [expected[0], 'assignments:self', ...expected.slice(1)] } }));
		const summary = hooks.mobileAdminScopeSummary();
		assert.match(summary, /minimized congregation schedule and the active territory cards currently allocated to your service groups/);
		assert.match(summary, /public-talk duties/);
		for (const invalid of [
			[...expected.slice(0, 8), 'territories:manage', 'participants:read'],
			['session:self', 'territories:cards:read', 'territories:request', 'territories:complete', 'field-service:read', 'field-service:write']
		]) {
			assert.throws(
				() => validate(grant('admin', 'android', { grant: { scopes: invalid } })),
				/invalid pairing response/
			);
		}
		// Without the duty the phone is territory-only again.
		browser.CLM_OVERSEER.specialAssignments = [];
		assert.equal(hooks.mobilePairingIsTerritoryOnly(), true);
		assert.match(hooks.mobileAdminScopeSummary(), /can read only active territory cards/);
	} finally {
		browser.CLM_OVERSEER.caps = previousCaps;
		browser.CLM_OVERSEER.mobileTerritoryAccess = previousAccess;
		browser.CLM_OVERSEER.specialAssignments = previousAssignments;
	}
});

test('adds the territory, field-service, and participant scopes to the exact Service Overseer contract', () => {
	const previousCaps = browser.CLM_OVERSEER.caps;
	const previousAccess = browser.CLM_OVERSEER.mobileTerritoryAccess;
	browser.CLM_OVERSEER.caps = {
		clm_access_console: true,
		clm_view_group_members: true,
		clm_manage_field_service: true,
		clm_manage_territories: true,
		clm_manage_service_schedule: true,
		clm_manage_meeting_program: false,
		clm_manage_public_talks: false
	};
	browser.CLM_OVERSEER.mobileTerritoryAccess = 'all';
	try {
		const expected = [
			'schedule:read',
			'service-schedule:candidates',
			'service-schedule:swap',
			'field-service:read',
			'field-service:write',
			'territories:cards:read',
			'territories:request',
			'territories:complete',
			'territories:manage',
			'participants:read'
		];
		assert.equal(hooks.mobileTerritoryPairingAccess(), 'all');
		assert.deepEqual(Array.from(hooks.expectedMobilePairingScopes('admin', 'android')), expected);
		validate(grant('admin', 'android', { grant: { scopes: expected } }));
		validate(grant('admin', 'android', {
			grant: { scopes: [expected[0], 'assignments:self', ...expected.slice(1)] }
		}));
		assert.deepEqual(
			Array.from(hooks.expectedMobilePairingScopes('participant', 'android')),
			['schedule:read', 'assignments:self']
		);
		assert.throws(
			() => validate(grant('participant', 'android', {
				grant: { scopes: ['schedule:read', 'assignments:self', 'territories:cards:read'] }
			}), 'participant', 'android'),
			/invalid pairing response/
		);
	} finally {
		browser.CLM_OVERSEER.caps = previousCaps;
		browser.CLM_OVERSEER.mobileTerritoryAccess = previousAccess;
	}
});

test('accepts the full Coordinator contract the server returns, with and without a linked participant', () => {
	const previousCaps = browser.CLM_OVERSEER.caps;
	const previousAccess = browser.CLM_OVERSEER.mobileTerritoryAccess;
	browser.CLM_OVERSEER.caps = {
		clm_manage_meeting_program: true,
		clm_manage_service_schedule: true,
		clm_manage_public_talks: true,
		clm_manage_support_roster: true,
		clm_manage_field_service: true,
		clm_view_group_members: true,
		clm_manage_group_members: true,
		clm_view_emergency: true
	};
	browser.CLM_OVERSEER.mobileTerritoryAccess = 'all';
	try {
		// The exact list a live Coordinator (also linked to a participant) was given.
		const live = [
			'schedule:read', 'assignments:self', 'schedule:candidates', 'schedule:swap',
			'service-schedule:candidates', 'service-schedule:swap', 'public-talks:candidates', 'public-talks:swap',
			'support-roster:candidates', 'support-roster:swap', 'field-service:read', 'field-service:write',
			'attendance:read', 'attendance:write', 'territories:cards:read', 'territories:request', 'territories:complete', 'territories:manage',
			'participants:read', 'participants:write', 'emergency:read'
		];
		const unlinked = live.filter((scope) => scope !== 'assignments:self');
		assert.deepEqual(Array.from(hooks.expectedMobilePairingScopes('admin', 'android')), unlinked);
		validate(grant('admin', 'android', { grant: { scopes: unlinked } }));
		validate(grant('admin', 'android', { grant: { scopes: live } }));
		// A server answer that grants anything extra, or reorders, is still refused.
		for (const invalid of [
			[...live, 'participants:delete'],
			live.slice(0, -1),
			[live[0], ...live.slice(2), live[1]]
		]) {
			assert.throws(
				() => validate(grant('admin', 'android', { grant: { scopes: invalid } })),
				/invalid pairing response/
			);
		}
	} finally {
		browser.CLM_OVERSEER.caps = previousCaps;
		browser.CLM_OVERSEER.mobileTerritoryAccess = previousAccess;
	}
});

test('a phone paired for another person is checked against that person\'s plan, not the Coordinator\'s own caps', () => {
	const secretaryPlan = [
		'schedule:read', 'schedule:candidates', 'schedule:swap', 'service-schedule:candidates',
		'service-schedule:swap', 'field-service:read', 'field-service:write',
		'participants:read', 'participants:write', 'emergency:read'
	];
	const check = (scopes, plan) => hooks.validateMobilePairingGrant(
		grant('admin', 'android', { grant: { scopes } }), 'admin', 'android', mobileServer, plan
	);

	assert.equal(check(secretaryPlan, secretaryPlan).mode, 'admin');
	for (const invalid of [
		[...secretaryPlan, 'territories:manage'],
		secretaryPlan.slice(0, -1),
		[secretaryPlan[0], ...secretaryPlan.slice(2), secretaryPlan[1]]
	]) {
		assert.throws(() => check(invalid, secretaryPlan), /invalid pairing response/);
	}
	// Without a plan the Coordinator's own caps still decide, so a self pairing cannot be widened.
	assert.throws(() => check(secretaryPlan, null), /invalid pairing response/);
	// A plan never relaxes the participant or web contracts.
	assert.throws(
		() => hooks.validateMobilePairingGrant(
			grant('participant', 'android', { grant: { scopes: secretaryPlan } }), 'participant', 'android', mobileServer, secretaryPlan
		),
		/invalid pairing response/
	);
});

test('describes what a planned phone can read and change in plain language', () => {
	const secretary = hooks.describeMobileScopes([
		'schedule:read', 'schedule:candidates', 'schedule:swap', 'service-schedule:candidates',
		'service-schedule:swap', 'field-service:read', 'field-service:write', 'participants:read',
		'participants:write', 'emergency:read'
	]);
	assert.match(secretary, /read the congregation schedule, the participant directory, emergency contacts/);
	assert.match(secretary, /changes to midweek assignments, service assignments, field-service reports, participants\./);
	assert.doesNotMatch(secretary, /territory/);

	const groupOverseer = hooks.describeMobileScopes([
		'session:self', 'territories:cards:read', 'territories:request', 'territories:complete',
		'field-service:read', 'field-service:write'
	]);
	assert.match(groupOverseer, /territory cards allocated to their groups/);
	assert.match(hooks.describeMobileScopes(['schedule:read']), /cannot make changes/);
});

// Since plugin 0.1.230 one flow makes every code: the person and the device
// are chosen, and WordPress decides the kind. A group overseer connects as a
// publisher, so a territory-only Group Overseer makes no codes here.
test('the Mobile App page offers one Create one-time code flow instead of four kinds', async () => {
	await hooks.renderMobile({ loadDevices: async () => [] });
	const launchers = descendants(mount).filter((child) => child.getAttribute?.('data-mobile-pairing-launcher') === 'true');
	assert.deepEqual(launchers.map((control) => control.textContent), ['Create one-time code']);
	for (const old of ['Participant Android app', 'Participant web app (iPhone/iPad)', 'Administrator Android app', 'Administrator web app (iPhone/iPad)']) {
		assert.ok(!descendants(mount).some((child) => child.tagName === 'BUTTON' && child.textContent === old), old);
	}
	assert.match(mount.textContent, /WordPress decides from the person whether it is an administrator code or a publisher code\./);
});

test('a territory-only Group Overseer is told to ask for a code, and offered none', async () => {
	const previousAccess = browser.CLM_OVERSEER.mobileTerritoryAccess;
	browser.CLM_OVERSEER.mobileTerritoryAccess = 'allocated';
	try {
		await hooks.renderMobile({ loadDevices: async () => [] });
		assert.ok(!descendants(mount).some((child) => child.getAttribute?.('data-mobile-pairing-launcher') === 'true'));
		assert.match(mount.textContent, /A group overseer now connects as a publisher/);
		assert.match(mount.textContent, /Ask the Coordinator or the Secretary for a one-time code or a connect link\./);
	} finally {
		browser.CLM_OVERSEER.mobileTerritoryAccess = previousAccess;
	}
});

test('accepts Android participant grants and preserves safe manual fallback', () => {
	for (const pairingQrSvgDataUri of [null, 'data:image/svg+xml;base64,invalid!']) {
		const prepared = prepare(
			grant('participant', 'android', {
				grant: { pairingQrSvgDataUri }
			}),
			'participant',
			'android'
		);

		assert.equal(prepared.payload.mode, 'participant');
		assert.equal(prepared.payload.clientType, 'android');
		assert.equal(prepared.payload.server, mobileServer);
		assert.equal(prepared.groupedCode, `${'AAAA '.repeat(10)}AAA`);
		assert.equal(prepared.pairingQr, '');
		assert.equal(prepared.manualFallback, true);
	}
});

test('accepts only a participant web grant and never prepares a QR code for it', () => {
	const prepared = prepare(
		grant('participant', 'web'),
		'participant',
		'web'
	);

	assert.equal(prepared.payload.mode, 'participant');
	assert.equal(prepared.payload.clientType, 'web');
	assert.equal(prepared.pairingQr, '');
	assert.equal(prepared.manualFallback, true);
	assert.throws(
		() => validate(
			grant('participant', 'web', {
				grant: { pairingQrSvgDataUri: 'data:image/svg+xml;base64,unexpected' }
			}),
			'participant',
			'web'
		),
		/invalid pairing response/
	);
});

test('a web grant carries a 12-character code shown as XXXX-XXXX-XXXX; Android keeps its long code in fours', () => {
	for (const mode of ['participant', 'admin']) {
		const prepared = prepare(grant(mode, 'web'), mode, 'web');
		assert.equal(prepared.payload.pairingCode, webPairingCode);
		assert.equal(prepared.groupedCode, 'H0K1-M2P3-Q4R5');
		// A long code is not a web code any more, nor a short one an Android code.
		assert.throws(() => validate(grant(mode, 'web', { code: pairingCode }), mode, 'web'), /invalid pairing response/);
		assert.throws(() => validate(grant(mode, 'android', { code: webPairingCode }), mode, 'android'), /invalid pairing response/);
	}
	for (const code of ['H0K1M2P3Q4RU', 'h0k1m2p3q4r5', 'H0K1-M2P3-Q4R5', 'H0K1M2P3Q4R', 'H0K1M2P3Q4R5S', 'H0KIM2P3Q4R5', 'H0K1M2P3Q4RL', 'H0K1M2P3Q4RO']) {
		assert.throws(() => validate(grant('participant', 'web', { code }), 'participant', 'web'), /invalid pairing response/, code);
	}
	// The payload must carry the same code as the grant.
	assert.throws(
		() => validate(grant('participant', 'web', { payload: { pairingCode: 'H0K1M2P3Q4R6' } }), 'participant', 'web'),
		/invalid pairing response/
	);
	assert.equal(prepare(grant('admin', 'android'), 'admin', 'android').groupedCode, `${'AAAA '.repeat(10)}AAA`);
});

test('accepts an administrator web grant with Android-identical scopes and never prepares a QR code for it', () => {
	const prepared = prepare(
		grant('admin', 'web'),
		'admin',
		'web'
	);

	assert.equal(prepared.payload.mode, 'admin');
	assert.equal(prepared.payload.clientType, 'web');
	assert.equal(prepared.pairingQr, '');
	assert.equal(prepared.manualFallback, true);
	assert.throws(
		() => validate(
			grant('admin', 'web', {
				grant: { scopes: ['session:self', 'assignments:self'] }
			}),
			'admin',
			'web'
		),
		/invalid pairing response/
	);
	assert.throws(
		() => validate(
			grant('admin', 'web', {
				grant: { pairingQrSvgDataUri: 'data:image/svg+xml;base64,unexpected' }
			}),
			'admin',
			'web'
		),
		/invalid pairing response/
	);
});

test('rejects payload and response mode or client-type mismatches', () => {
	const mismatches = [
		grant('admin', 'android', { payload: { version: 1 } }),
		grant('admin', 'android', { payload: { mode: 'participant' } }),
		grant('admin', 'android', { payload: { clientType: 'web' } }),
		grant('admin', 'android', { grant: { mode: 'participant' } }),
		grant('admin', 'android', { grant: { clientType: 'web' } })
	];

	for (const mismatch of mismatches) {
		assert.throws(() => validate(mismatch), /invalid pairing response/);
	}
	assert.throws(
		() => validate(grant('participant', 'android'), 'admin', 'android'),
		/invalid pairing response/
	);
	assert.throws(
		() => validate(grant('participant', 'web'), 'participant', 'android'),
		/invalid pairing response/
	);
});

test('rejects a different origin, REST path, or URL component', () => {
	for (const server of [
		'https://other.test/wp-json/clm-mobile/v1',
		`${origin}/other/clm-mobile/v1`,
		`${mobileServer}/`,
		`${mobileServer}?code=leak`,
		`${mobileServer}#fragment`
	]) {
		assert.throws(
			() => validate(grant('admin', 'android', { payload: { server } })),
			/invalid pairing response/
		);
	}
});

test('rejects missing, duplicate, extra, or mode-inappropriate scopes', () => {
	const cases = [
		[
			grant('participant', 'android', { grant: { scopes: ['schedule:read'] } }),
			'participant',
			'android'
		],
		[
			grant('participant', 'android', {
				grant: { scopes: ['schedule:read', 'assignments:self', 'assignments:self'] }
			}),
			'participant',
			'android'
		],
		[
			grant('participant', 'web', {
				grant: { scopes: ['session:self', 'assignments:self', 'schedule:read'] }
			}),
			'participant',
			'web'
		],
		[
			grant('admin', 'android', {
				grant: { scopes: ['schedule:read'] }
			}),
			'admin',
			'android'
		],
		[
			grant('admin', 'android', {
				grant: {
					scopes: [
						'assignments:self',
						...adminScopes
					]
				}
			}),
			'admin',
			'android'
		],
		[
			grant('admin', 'android', {
				grant: {
					scopes: [
						'schedule:read',
						'assignments:self',
						'assignments:self',
						...adminScopes.slice(1)
					]
				}
			}),
			'admin',
			'android'
		],
		[
			grant('admin', 'android', {
				grant: {
					scopes: [
						'schedule:read',
						...adminScopes.slice(1),
						'assignments:self'
					]
				}
			}),
			'admin',
			'android'
		]
	];

	for (const [value, mode, clientType] of cases) {
		assert.throws(
			() => validate(value, mode, clientType),
			/invalid pairing response/
		);
	}
});

const connectFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url), 'utf8'));

function descendants(root) {
	const out = [];
	const walk = (current) => {
		for (const child of current.children || []) {
			out.push(child);
			walk(child);
		}
	};
	walk(root);
	return out;
}

test('a created connect link is accepted only in the exact shared-fixture shape', () => {
	assert.equal(hooks.validateCreatedConnectLink(connectFixture.created, connectFixture.server), connectFixture.link);
	const restPath = encodeURIComponent(new URL(connectFixture.server).pathname);
	const code = connectFixture.code;
	for (const url of [
		connectFixture.link.replace('https://example.test', 'https://evil.test'),
		connectFixture.link.replace('https://', 'http://'),
		connectFixture.link.replace('/clm/connect/', '/clm/app/'),
		connectFixture.link.replace('/clm/connect/#', '/clm/connect/?x=1#'),
		`https://example.test/clm/connect/#c=${code}`,
		`https://example.test/clm/connect/#c=${code.slice(1)}&r=${restPath}`,
		`https://example.test/clm/connect/#c=${code}&r=${encodeURIComponent('/elsewhere/clm-mobile/v1')}`,
		`https://example.test/clm/connect/#c=${code}&r=${restPath}&mode=admin`
	]) {
		assert.throws(() => hooks.validateCreatedConnectLink({ ...connectFixture.created, url }, connectFixture.server), /invalid connect link/, url);
	}
	assert.throws(() => hooks.validateCreatedConnectLink({ ...connectFixture.created, expiresAt: 'tomorrow' }, connectFixture.server));
	assert.throws(() => hooks.validateCreatedConnectLink({ ...connectFixture.created, id: 'bad id' }, connectFixture.server));
});

test('the connect-link list reads the shared fixture and fails closed on unknown statuses', () => {
	const model = hooks.connectLinkListModel(connectFixture.overview);
	assert.deepEqual(model.people.map((person) => person.label), ['Jordan Ellis — Group 1', 'Alex Mokoena — Group 2']);
	assert.deepEqual(model.links.map((link) => link.status), ['waiting', 'used', 'revoked', 'expired']);
	assert.equal(model.waitingCount, 1);
	const unknown = hooks.connectLinkListModel({ people: [], links: [{ ...connectFixture.overview.links[0], status: 'surprise' }] });
	assert.equal(unknown.links[0].status, 'expired');
	assert.equal(unknown.waitingCount, 0);
});

test('only a waiting connect link offers Revoke, and Create passes the people WordPress listed', async () => {
	const revoked = [];
	const created = [];
	const section = hooks.connectLinkSection(connectFixture.overview, {
		revoke: async (link) => { revoked.push(link.id); },
		create: (people) => { created.push(people.map((person) => person.id)); }
	});
	const buttons = descendants(section).filter((child) => child.tagName === 'BUTTON');
	const revokeButtons = buttons.filter((child) => child.textContent === 'Revoke');
	assert.equal(revokeButtons.length, 1);
	assert.equal(revokeButtons[0].getAttribute('aria-label'), 'Revoke the connect link for Jordan Ellis');
	revokeButtons[0].click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.deepEqual(revoked, [connectFixture.overview.links[0].id]);
	const createButton = buttons.find((child) => child.getAttribute('data-connect-link-create') === 'true');
	createButton.click();
	assert.deepEqual(created, [['participant-1', 'participant-2']]);
	assert.match(section.textContent, /Used 2030-01-01 09:20:00 UTC/);
	assert.match(section.textContent, /Revoked by Chris Coordinator/);
	assert.doesNotMatch(section.textContent, new RegExp(connectFixture.code));

	const empty = hooks.connectLinkSection({ people: [], links: [] });
	const emptyCreate = descendants(empty).find((child) => child.getAttribute?.('data-connect-link-create') === 'true');
	assert.equal(emptyCreate.disabled, true);
	// The list holds iPhone/iPad codes too (plugin 0.1.230), so an empty one names both.
	assert.match(empty.textContent, /No links or codes in the last day\./);
	assert.match(hooks.connectLinkSection({ error: new Error('Forbidden.') }).textContent, /Connect links could not be loaded\. Forbidden\./);
});

test('a refused revoke shows the list as it is now before the refusal is explained', async () => {
	const steps = [];
	const refusal = new Error('This link was already used. To remove that phone, disconnect it under Connected devices.');
	await assert.rejects(
		hooks.revokeConnectLink(connectFixture.overview.links[0], {
			revoke: async () => { steps.push('revoke'); throw refusal; },
			refresh: async () => { steps.push('refresh'); }
		}),
		refusal
	);
	assert.deepEqual(steps, ['revoke', 'refresh']);

	const failedRefresh = [];
	await assert.rejects(
		hooks.revokeConnectLink(connectFixture.overview.links[0], {
			revoke: async () => { throw refusal; },
			refresh: async () => { failedRefresh.push('refresh'); throw new Error('offline'); }
		}),
		refusal
	);
	assert.deepEqual(failedRefresh, ['refresh']);
});

test('the Mobile App page shows connect links beside the pairing options only when asked to load them', async () => {
	await hooks.renderMobile({ loadDevices: async () => [], loadConnectLinks: async () => connectFixture.overview });
	assert.match(mount.children[1].textContent, /^Connect links/);
	assert.match(mount.children[2].textContent, /^Device safety/);

	await hooks.renderMobile({ loadDevices: async () => [], loadConnectLinks: async () => { throw new Error('Offline.'); } });
	assert.match(mount.children[1].textContent, /Connect links could not be loaded\. Offline\./);

	await hooks.renderMobile({ loadDevices: async () => [] });
	assert.doesNotMatch(mount.textContent, /Connect links/);
});

// Since plugin 0.1.230 the list also holds the iPhone/iPad codes made on the
// Coordinator's or Secretary's phone, each row saying which it is.
test('the connect-link list tells an Android link from an iPhone/iPad code', () => {
	const model = hooks.connectLinkListModel(connectFixture.overviewSince0_1_230);
	assert.deepEqual(model.links.map((link) => link.clientType), ['android', 'web', 'android', 'android', 'android']);
	assert.equal(model.waitingCount, 2);
	// A plugin before 0.1.230 sends no clientType, and an unknown one is not a code: both read as links.
	assert.deepEqual(hooks.connectLinkListModel(connectFixture.overview).links.map((link) => link.clientType), ['android', 'android', 'android', 'android']);
	const unknown = hooks.connectLinkListModel({ people: [], links: [{ ...connectFixture.overviewSince0_1_230.links[1], clientType: 'ios' }] });
	assert.equal(unknown.links[0].clientType, 'android');
});

test('each row names its type, and a waiting iPhone/iPad code offers Revoke as a code', async () => {
	const revoked = [];
	const section = hooks.connectLinkSection(connectFixture.overviewSince0_1_230, {
		revoke: async (link) => { revoked.push(link.id); },
		create: () => {}
	});
	const all = descendants(section);
	assert.deepEqual(
		all.filter((child) => child.tagName === 'TH').map((child) => child.textContent),
		['For', 'Type', 'Made by', 'Made', 'Expires or used', 'Status', 'Action']
	);
	const rows = all.filter((child) => child.tagName === 'TR').slice(1);
	assert.deepEqual(
		rows.map((row) => row.children[1].textContent),
		['Android link', 'Connection code', 'Android link', 'Android link', 'Android link']
	);
	const revokeButtons = all.filter((child) => child.tagName === 'BUTTON' && child.textContent === 'Revoke');
	assert.deepEqual(
		revokeButtons.map((control) => control.getAttribute('aria-label')),
		['Revoke the connect link for Jordan Ellis', 'Revoke the connection code for Alex Mokoena']
	);
	revokeButtons[1].click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.deepEqual(revoked, ['code-waiting']);
	assert.match(section.textContent, /Connection codes made on the Coordinator’s or Secretary’s phone are listed here too\./);
	assert.match(section.textContent, /Links and codes leave this list about a day after they were made\./);
	assert.doesNotMatch(section.textContent, new RegExp(connectFixture.createdWeb.code));
});

test('revoking asks about the code for an iPhone/iPad code and about the link for a link', async () => {
	const [link, code] = hooks.connectLinkListModel(connectFixture.overviewSince0_1_230).links;
	const asked = [];
	const originalConfirm = confirmDialogHandler;
	confirmDialogHandler = (message) => { asked.push(message); return false; };
	try {
		const steps = [];
		for (const row of [link, code, connectFixture.overviewSince0_1_230.links[1]]) {
			assert.equal(await hooks.revokeConnectLink(row, { revoke: async () => { steps.push('revoke'); }, refresh: async () => {} }), false);
		}
		assert.deepEqual(steps, []);
		assert.deepEqual(asked, [
			'Revoke the connect link for Jordan Ellis? It stops working at once.',
			'Revoke the connection code for Alex Mokoena? It stops working at once.',
			'Revoke the connection code for Alex Mokoena? It stops working at once.'
		]);
	} finally {
		confirmDialogHandler = originalConfirm;
	}

	assert.equal(await hooks.revokeConnectLink(code, { revoke: async () => {}, refresh: async () => {} }), true);
	assert.match(mount.children[0].textContent, /^The connection code for Alex Mokoena was revoked\./);
	assert.equal(await hooks.revokeConnectLink(link, { revoke: async () => {}, refresh: async () => {} }), true);
	assert.match(mount.children[0].textContent, /^The connect link for Jordan Ellis was revoked\./);
});

test('a refused revoke of an iPhone/iPad code says the code could not be revoked when WordPress gives no reason', async () => {
	const section = hooks.connectLinkSection(connectFixture.overviewSince0_1_230, {
		revoke: async () => { throw new Error(''); },
		create: () => {}
	});
	const revokeButtons = descendants(section).filter((child) => child.tagName === 'BUTTON' && child.textContent === 'Revoke');
	revokeButtons[1].click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.match(mount.children[0].textContent, /^The code could not be revoked\./);
	revokeButtons[0].click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.match(mount.children[0].textContent, /^The link could not be revoked\./);
});

const codesFixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-pairing-codes-v1.json', import.meta.url), 'utf8'));

test('the waiting-code list reads the shared fixture and names who and which app each code is for', () => {
	const model = hooks.pairingCodeListModel(codesFixture.list);
	assert.equal(model.waitingCount, 2);
	assert.deepEqual(model.codes.map((code) => code.forLabel), ['Jordan Ellis — Group 1', 'Pat Elder']);
	assert.deepEqual(model.codes.map((code) => code.appLabel), ['Participant web app (iPhone/iPad)', 'Administrator Android app']);
	// A row WordPress did not shape is left out rather than guessed.
	assert.equal(hooks.pairingCodeListModel({ codes: [{ id: 'x', mode: 'link' }, { mode: 'participant' }] }).codes.length, 0);
	assert.equal(hooks.pairingCodeListModel(null).codes.length, 0);
});

test('every waiting code offers Revoke and the list never shows a code', async () => {
	const revoked = [];
	const section = hooks.pairingCodeSection(codesFixture.list, {
		revoke: async (code) => { revoked.push(code.id); }
	});
	const revokeButtons = descendants(section).filter((child) => child.tagName === 'BUTTON' && child.textContent === 'Revoke');
	assert.equal(revokeButtons.length, 2);
	assert.equal(revokeButtons[0].getAttribute('aria-label'), 'Revoke the one-time code for Jordan Ellis (Participant web app (iPhone/iPad))');
	revokeButtons[1].click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.deepEqual(revoked, ['code-admin-android']);
	assert.match(section.textContent, /^Waiting one-time codes/);
	assert.match(section.textContent, /Chris Coordinator/);
	assert.match(section.textContent, /2030-01-02 12:00:00 UTC/);
	assert.match(section.textContent, /never shown again/);
	assert.doesNotMatch(section.textContent, /pairingCode|token/i);

	assert.match(hooks.pairingCodeSection({ codes: [] }).textContent, /No one-time codes are waiting to be used\./);
	assert.match(hooks.pairingCodeSection({ error: new Error('Forbidden.') }).textContent, /Waiting one-time codes could not be loaded\. Forbidden\./);
});

test('revoking a code asks first, and a refused revoke shows the list as it is now', async () => {
	const code = hooks.pairingCodeListModel(codesFixture.list).codes[0];
	const asked = [];
	const originalConfirm = confirmDialogHandler;
	confirmDialogHandler = (message) => { asked.push(message); return false; };
	try {
		const steps = [];
		assert.equal(await hooks.revokePairingCode(code, { revoke: async () => { steps.push('revoke'); }, refresh: async () => {} }), false);
		assert.deepEqual(steps, []);
		assert.deepEqual(asked, ['Revoke the one-time code for Jordan Ellis (Participant web app (iPhone/iPad))? It stops working at once.']);
	} finally {
		confirmDialogHandler = originalConfirm;
	}

	const steps = [];
	assert.equal(await hooks.revokePairingCode(code, {
		revoke: async () => { steps.push('revoke'); },
		refresh: async () => { steps.push('refresh'); }
	}), true);
	assert.deepEqual(steps, ['revoke', 'refresh']);

	const refusal = new Error('This code was already used. To remove that phone, disconnect it under Connected devices.');
	const refusedSteps = [];
	await assert.rejects(
		hooks.revokePairingCode(code, {
			revoke: async () => { refusedSteps.push('revoke'); throw refusal; },
			refresh: async () => { refusedSteps.push('refresh'); }
		}),
		refusal
	);
	assert.deepEqual(refusedSteps, ['revoke', 'refresh']);
});

test('the Mobile App page lists waiting codes under the pairing options only when asked to load them', async () => {
	await hooks.renderMobile({
		loadDevices: async () => [],
		loadPairingCodes: async () => codesFixture.list,
		loadConnectLinks: async () => connectFixture.overview
	});
	assert.match(mount.children[1].textContent, /^Waiting one-time codes/);
	assert.match(mount.children[2].textContent, /^Connect links/);
	assert.match(mount.children[3].textContent, /^Device safety/);
	assert.match(mount.children[0].textContent, /works once and expires 24 hours after it is made/);

	await hooks.renderMobile({ loadDevices: async () => [], loadPairingCodes: async () => { throw new Error('Offline.'); } });
	assert.match(mount.children[1].textContent, /Waiting one-time codes could not be loaded\. Offline\./);
	assert.match(mount.children[2].textContent, /^Device safety/);

	await hooks.renderMobile({ loadDevices: async () => [] });
	assert.doesNotMatch(mount.textContent, /Waiting one-time codes/);
});

// Since plugin 0.1.230 "Create one-time code" lists people with the kind
// WordPress decides; the page only shows it, and checks the answer against it.
const createFixture = codesFixture.createSince0_1_230;

test('the one-time code people list reads the shared fixture: publishers, administrators and unlinked accounts', () => {
	// The page's arrays come from its own realm: copy them before comparing.
	const people = [...hooks.mobilePairingPeopleModel(createFixture.people)];
	assert.deepEqual(people.map((person) => person.value), ['p:participant-1', 'p:participant-2', 'p:participant-3', 'p:participant-4', 'u:21', 'u:22']);
	assert.deepEqual(people.map((person) => person.kind), ['publisher', 'publisher', 'administrator', 'administrator', 'administrator', 'administrator']);
	assert.deepEqual(people.map((person) => person.label), [
		'Jordan Ellis — Group 1',
		'Alex Mokoena — Group 2',
		'Sam Secretary — Group 1 · Administrator (Secretary)',
		'Chris Coordinator — Group 2 · Administrator (Coordinator)',
		'Kim Overseer · Administrator (Service Overseer)',
		'Pat Former · Administrator (Secretary) (unavailable)'
	]);
	assert.deepEqual(people.map((person) => person.available), [true, true, true, true, true, false]);
	assert.equal(people[5].reason, 'Unlink or repair the unavailable participant before pairing this administrator phone.');
	assert.equal(people[5].title, 'Pat Former · Administrator (Secretary)', 'The option\'s words without the availability.');
	assert.deepEqual([...people[2].scopes], createFixture.people.people[2].scopes);
	assert.equal(people[0].scopes, null, 'A publisher carries no plan.');
	assert.deepEqual([people[4].userId, people[4].participantId], [21, null]);
	assert.equal(people[2].recipientLabel, 'Sam Secretary — Secretary');
	assert.equal(people[0].recipientLabel, 'Jordan Ellis — Group 1');

	// An administrator without the plan WordPress listed cannot be chosen, and junk entries are left out.
	const unplanned = hooks.mobilePairingPeopleModel({
		people: [{ ...createFixture.people.people[2], scopes: undefined }, { id: 'bad id', displayName: 'X' }, null],
		accounts: [{ userId: 0 }, { userId: 'x' }]
	});
	assert.equal(unplanned.length, 1);
	assert.equal(unplanned[0].available, false);
	assert.deepEqual([...hooks.mobilePairingPeopleModel(null)], []);
});

test('the code summary says the kind and what the code can do, in the page\'s existing words', () => {
	const [jordan, , sam] = hooks.mobilePairingPeopleModel(createFixture.people);
	assert.equal(
		hooks.mobilePairingCodeSummary(jordan, 'android'),
		'Publisher code for Jordan Ellis — Group 1. The Android app can read the minimized congregation schedule and only this participant’s own assignments. It cannot make changes.'
	);
	assert.equal(
		hooks.mobilePairingCodeSummary(jordan, 'web'),
		'Publisher code for Jordan Ellis — Group 1. The participant web app can read the minimized congregation schedule (read-only) and only this participant’s own assignments. It cannot make changes.'
	);
	const administrator = hooks.mobilePairingCodeSummary(sam, 'android');
	assert.match(administrator, /^Administrator code for Sam Secretary \(Secretary\)\. This phone will act as Sam Secretary\. /);
	assert.ok(administrator.endsWith(hooks.describeMobileScopes(sam.scopes)));
	assert.match(hooks.mobilePairingCodeSummary(sam, 'web'), /This web app will act as Sam Secretary\./);
});

test('a code made for a person is checked against its listed kind and plan, on Android and the web app', () => {
	const people = hooks.mobilePairingPeopleModel(createFixture.people);
	const sam = people[2];
	assert.equal(hooks.validateMobilePairingGrant(createFixture.createdAdministrator, 'admin', 'web', mobileServer, sam.scopes).mode, 'admin');
	assert.equal(hooks.validateMobilePairingGrant(createFixture.createdPublisher, 'participant', 'android', mobileServer).mode, 'participant');
	for (const [grant, mode, clientType, plan] of [
		// The listed kind and the answer's kind must agree.
		[{ ...createFixture.createdAdministrator, kind: 'publisher' }, 'admin', 'web', sam.scopes],
		[{ ...createFixture.createdPublisher, kind: 'administrator' }, 'participant', 'android', null],
		[{ ...createFixture.createdPublisher, kind: 'surprise' }, 'participant', 'android', null],
		// A publisher's code where an administrator was listed, and the reverse.
		[createFixture.createdPublisher, 'admin', 'android', sam.scopes],
		[createFixture.createdAdministrator, 'participant', 'web', null],
		// Not the plan listed for that person.
		[createFixture.createdAdministrator, 'admin', 'web', people[3].scopes],
		[{ ...createFixture.createdAdministrator, scopes: [...sam.scopes, 'territories:manage'] }, 'admin', 'web', sam.scopes]
	]) {
		assert.throws(() => hooks.validateMobilePairingGrant(grant, mode, clientType, mobileServer, plan), /invalid pairing response/);
	}
	// An explicit body's answer has no kind, as before.
	const { kind, ...explicit } = createFixture.createdPublisher;
	assert.equal(kind, 'publisher');
	assert.equal(hooks.validateMobilePairingGrant(explicit, 'participant', 'android', mobileServer).mode, 'participant');
});

test('the connect-link list reads each person\'s and each row\'s kind from the combined fixture', () => {
	const model = hooks.connectLinkListModel(connectFixture.combined.overviewAsSecretary);
	assert.deepEqual(model.people.map((person) => person.label), [
		'Jordan Ellis — Group 1',
		'Alex Mokoena — Group 2',
		'Sam Secretary — Group 1 · Administrator (Secretary)',
		'Chris Coordinator — Group 2 · Administrator (Coordinator) (unavailable)'
	]);
	assert.deepEqual(model.people.map((person) => person.available), [true, true, true, false]);
	assert.equal(model.people[3].reason, "Only the Coordinator can connect another administrator's app.");
	assert.equal(model.people[3].title, 'Chris Coordinator — Group 2 · Administrator (Coordinator)');
	assert.deepEqual(model.people.map((person) => person.who), ['Jordan Ellis — Group 1', 'Alex Mokoena — Group 2', 'Sam Secretary — Group 1', 'Chris Coordinator — Group 2']);
	assert.deepEqual(model.links.map((link) => link.kind), ['administrator', 'publisher', 'publisher', 'publisher', 'publisher', 'publisher']);
	assert.deepEqual(model.links.map(hooks.connectLinkTypeLabel), ['Administrator Android link', 'Android link', 'Connection code', 'Android link', 'Android link', 'Android link']);
	assert.equal(hooks.connectLinkNoun(model.links[0]), 'administrator link');
	assert.equal(hooks.connectLinkNoun({ kind: 'administrator', clientType: 'web' }), 'administrator connection code');
	assert.equal(hooks.connectLinkTypeLabel({ kind: 'administrator', clientType: 'web' }), 'Administrator Connection code');
	// A plugin before 0.1.230 sends no kind: everyone is a publisher anyone here may connect.
	const older = hooks.connectLinkListModel(connectFixture.overview);
	assert.deepEqual(older.people.map((person) => [person.kind, person.available]), [['publisher', true], ['publisher', true]]);
	assert.deepEqual(older.links.map((link) => link.kind), ['publisher', 'publisher', 'publisher', 'publisher']);
});

test('an administrator\'s created link is accepted only with m=a, and a publisher\'s only without it', () => {
	const combined = connectFixture.combined;
	assert.equal(hooks.validateCreatedConnectLink(combined.createdAdminLink, connectFixture.server), combined.createdAdminLink.url);
	assert.equal(hooks.validateCreatedConnectLink(combined.createdPublisherLink, connectFixture.server), combined.createdPublisherLink.url);
	const publisherUrl = combined.createdPublisherLink.url;
	const adminUrl = combined.createdAdminLink.url;
	for (const created of [
		{ ...combined.createdPublisherLink, url: `${publisherUrl}&m=a` },
		{ ...combined.createdAdminLink, url: adminUrl.replace('&m=a', '') },
		{ ...combined.createdAdminLink, url: adminUrl.replace('m=a', 'm=b') },
		{ ...combined.createdAdminLink, url: `${adminUrl}&m=a` },
		{ ...combined.createdAdminLink, kind: 'surprise' },
		{ ...combined.createdAdminLink, clientType: 'web' },
		{ ...connectFixture.created, url: `${connectFixture.link}&m=a` }
	]) {
		assert.throws(() => hooks.validateCreatedConnectLink(created, connectFixture.server), /invalid connect link/, created.url);
	}
});

test('an administrator\'s row names its kind and role, and offers Revoke as an administrator link', async () => {
	const revoked = [];
	const created = [];
	const section = hooks.connectLinkSection(connectFixture.combined.overviewAsSecretary, {
		revoke: async (link) => { revoked.push(link.id); },
		create: (people) => { created.push(people.map((person) => [person.id, person.available])); }
	});
	const all = descendants(section);
	const rows = all.filter((child) => child.tagName === 'TR').slice(1);
	assert.equal(rows[0].children[0].textContent, 'Sam Secretary — Group 1 (Secretary)');
	assert.equal(rows[0].children[1].textContent, 'Administrator Android link');
	const revokeButtons = all.filter((child) => child.tagName === 'BUTTON' && child.textContent === 'Revoke');
	assert.equal(revokeButtons[0].getAttribute('aria-label'), 'Revoke the administrator link for Sam Secretary');
	revokeButtons[0].click();
	await new Promise((resolve) => setImmediate(resolve));
	assert.deepEqual(revoked, ['admin-link-waiting']);
	const createButton = all.find((child) => child.getAttribute?.('data-connect-link-create') === 'true');
	assert.equal(createButton.disabled, false);
	createButton.click();
	assert.deepEqual(created, [[['participant-1', true], ['participant-2', true], ['participant-3', true], ['participant-4', false]]]);
	assert.match(section.textContent, /WordPress decides from the person what the link is/);
	// Nobody this account may connect: nothing to create.
	const nobody = hooks.connectLinkSection({ people: [connectFixture.combined.overviewAsSecretary.people[3]], links: [] });
	assert.equal(descendants(nobody).find((child) => child.getAttribute?.('data-connect-link-create') === 'true').disabled, true);
});

test('revoking an administrator\'s link or code asks about it by its kind', async () => {
	const asked = [];
	const originalConfirm = confirmDialogHandler;
	confirmDialogHandler = (message) => { asked.push(message); return false; };
	try {
		const [link] = hooks.connectLinkListModel(connectFixture.combined.overviewAsSecretary).links;
		for (const row of [link, { ...link, clientType: 'web' }]) {
			assert.equal(await hooks.revokeConnectLink(row, { revoke: async () => {}, refresh: async () => {} }), false);
		}
		assert.deepEqual(asked, [
			'Revoke the administrator link for Sam Secretary? It stops working at once.',
			'Revoke the administrator connection code for Sam Secretary? It stops working at once.'
		]);
	} finally {
		confirmDialogHandler = originalConfirm;
	}
});

// A disabled option cannot be chosen, and keyboards and screen readers skip
// it, so the dialogs group unavailable people inside a collapsed disclosure
// under the list and point aria-describedby only at the concise <summary>.
test('unavailable people are collapsed into a disclosure grouped by reason, and omitted when everyone is available', () => {
	const links = hooks.connectLinkListModel(connectFixture.combined.overviewAsSecretary);
	const note = hooks.unavailablePeopleNote(links.people, 'clm-connect-link-unavailable-people', 'WordPress offers no link for this person.');
	assert.equal(note.tagName, 'DETAILS');
	assert.equal(note.className, 'clm-unavailable-people');
	assert.equal(note.hasAttribute('open'), false);
	assert.equal(note.getAttribute('id'), null);
	const summary = note.children[0];
	assert.equal(summary.tagName, 'SUMMARY');
	assert.equal(summary.getAttribute('id'), 'clm-connect-link-unavailable-people');
	assert.equal(summary.textContent, '1 person is not available here');
	const groups = note.children[1].children;
	assert.equal(groups.length, 1);
	assert.equal(groups[0].children[0].textContent, "Only the Coordinator can connect another administrator's app.");
	assert.equal(groups[0].children[1].textContent, 'Chris Coordinator — Group 2 · Administrator (Coordinator)');
	assert.equal(hooks.unavailablePeopleNote(links.people.filter((person) => person.available), 'unused', 'unused'), null);

	// An elder is a publisher the Service Overseer may not connect. People sharing a reason are grouped under it.
	const elder = connectFixture.combined.elderAsServiceOverseer;
	const withElders = hooks.connectLinkListModel({ people: [elder, { ...elder, id: 'participant-9', displayName: 'Ben Elder', groupLabel: 'Group 2' }, ...connectFixture.combined.overviewAsSecretary.people.slice(1)] });
	assert.deepEqual([withElders.people[0].kind, withElders.people[0].available, withElders.people[0].label], ['publisher', false, 'Jordan Ellis — Group 1 (unavailable)']);
	const groupedNote = hooks.unavailablePeopleNote(withElders.people, 'id', 'unused');
	assert.equal(groupedNote.tagName, 'DETAILS');
	assert.equal(groupedNote.hasAttribute('open'), false);
	assert.equal(groupedNote.children[0].textContent, '3 people are not available here');
	assert.deepEqual(
		groupedNote.children[1].children.map((group) => [group.children[0].textContent, group.children[1].textContent]),
		[
			[connectFixture.combined.refusals.publisherOpensMore.reasons.elder, 'Jordan Ellis — Group 1, Ben Elder — Group 2'],
			["Only the Coordinator can connect another administrator's app.", 'Chris Coordinator — Group 2 · Administrator (Coordinator)']
		]
	);

	// 20+ unavailable people stay collapsed behind a single count summary and list every excluded name inside.
	const twentyElders = Array.from({ length: 20 }, (_, index) => ({
		...elder,
		id: `elder-${index + 1}`,
		displayName: `Elder ${index + 1}`,
		groupLabel: `Group ${(index % 3) + 1}`
	}));
	const manyModel = hooks.connectLinkListModel({ people: [connectFixture.combined.overviewAsSecretary.people[0], ...twentyElders] });
	const manyNote = hooks.unavailablePeopleNote(manyModel.people, 'many-id', 'unused');
	assert.equal(manyNote.hasAttribute('open'), false);
	assert.equal(manyNote.children[0].textContent, '20 people are not available here');
	assert.equal(manyNote.children[1].children[0].children[1].textContent.split(', ').length, 20);

	const codes = hooks.mobilePairingPeopleModel(createFixture.people);
	const codeNote = hooks.unavailablePeopleNote(codes, 'clm-pairing-unavailable-people', 'WordPress offers no code for this person.');
	assert.equal(codeNote.children[0].getAttribute('id'), 'clm-pairing-unavailable-people');
	assert.equal(codeNote.children[0].textContent, '1 person is not available here');
	assert.equal(
		codeNote.children[1].children[0].children[0].textContent,
		'Unlink or repair the unavailable participant before pairing this administrator phone.'
	);
	assert.equal(codeNote.children[1].children[0].children[1].textContent, 'Pat Former · Administrator (Secretary)');
	// A person WordPress gave no reason for still gets one.
	const [unexplained] = hooks.mobilePairingPeopleModel({ people: [], accounts: [{ userId: 9, displayName: 'Kim', kind: 'administrator', available: false }] });
	const fallbackNote = hooks.unavailablePeopleNote([unexplained], 'id', 'WordPress offers no code for this person.');
	assert.equal(fallbackNote.children[1].children[0].children[0].textContent, 'WordPress offers no code for this person.');
	assert.equal(fallbackNote.children[1].children[0].children[1].textContent, 'Kim · Administrator');
});

test('both pairing dialogs bind aria-describedby only to the disclosure summary and omit it when everyone is available', () => {
	const inspectDialog = (openFn) => {
		const before = fakeBody.children.length;
		openFn();
		const backdrop = fakeBody.children[before];
		assert.ok(backdrop?.classList?.contains('clm-dialog-backdrop'), 'dialog backdrop should be appended');
		const all = descendants(backdrop);
		const personSelect = all.find((item) => item.tagName === 'SELECT' && (item.getAttribute('name') === 'person' || item.getAttribute('name') === 'participantId'));
		const details = all.find((item) => item.tagName === 'DETAILS' && item.classList.contains('clm-unavailable-people'));
		const summary = all.find((item) => item.tagName === 'SUMMARY' && item.classList.contains('clm-unavailable-people-summary'));
		const list = all.find((item) => item.tagName === 'UL' && item.classList.contains('clm-unavailable-people-list'));
		backdrop.remove();
		return { personSelect, details, summary, list };
	};

	// One-time code dialog with unavailable people
	const pairingWithUnavailable = inspectDialog(() => hooks.mobilePairingDialog(createFixture.people, () => {}));
	assert.ok(pairingWithUnavailable.details);
	assert.equal(pairingWithUnavailable.details.hasAttribute('open'), false);
	assert.equal(pairingWithUnavailable.details.getAttribute('id'), null);
	assert.equal(pairingWithUnavailable.personSelect.getAttribute('aria-describedby'), 'clm-pairing-unavailable-people');
	assert.equal(pairingWithUnavailable.summary.getAttribute('id'), 'clm-pairing-unavailable-people');
	assert.equal(pairingWithUnavailable.summary.textContent, '1 person is not available here');
	assert.notEqual(pairingWithUnavailable.list.getAttribute('id'), 'clm-pairing-unavailable-people');

	// One-time code dialog when everyone is available
	const availableOnlyPayload = {
		people: createFixture.people.people.filter((person) => person.available !== false),
		accounts: createFixture.people.accounts.filter((account) => account.available !== false)
	};
	const pairingAllAvailable = inspectDialog(() => hooks.mobilePairingDialog(availableOnlyPayload, () => {}));
	assert.equal(pairingAllAvailable.details, undefined);
	assert.equal(pairingAllAvailable.personSelect.getAttribute('aria-describedby'), null);

	// Connect link dialog with unavailable people
	const connectModel = hooks.connectLinkListModel(connectFixture.combined.overviewAsSecretary);
	const linkWithUnavailable = inspectDialog(() => hooks.launchConnectLink(connectModel.people));
	assert.ok(linkWithUnavailable.details);
	assert.equal(linkWithUnavailable.details.hasAttribute('open'), false);
	assert.equal(linkWithUnavailable.details.getAttribute('id'), null);
	assert.equal(linkWithUnavailable.personSelect.getAttribute('aria-describedby'), 'clm-connect-link-unavailable-people');
	assert.equal(linkWithUnavailable.summary.getAttribute('id'), 'clm-connect-link-unavailable-people');
	assert.equal(linkWithUnavailable.summary.textContent, '1 person is not available here');
	assert.notEqual(linkWithUnavailable.list.getAttribute('id'), 'clm-connect-link-unavailable-people');

	// Connect link dialog when everyone is available
	const linkAllAvailable = inspectDialog(() => hooks.launchConnectLink(connectModel.people.filter((person) => person.available !== false)));
	assert.equal(linkAllAvailable.details, undefined);
	assert.equal(linkAllAvailable.personSelect.getAttribute('aria-describedby'), null);
});
