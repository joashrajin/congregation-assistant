// Node-native contract test verifying shared onboarding copy parity across
// WordPress admin, templates, participant web app, and admin web app against
// contracts/fixtures/mobile-connect-links-v1.json.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

import { webCodeShareText } from '../assets/participant-web-core-v1.mjs';

const fixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url), 'utf8'));
const copy = fixture.onboardingCopy;

const adminAppSource = readFileSync(new URL('../assets/admin-app.js', import.meta.url), 'utf8');
const participantWebAppSource = readFileSync(new URL('../assets/participant-web-app.mjs', import.meta.url), 'utf8');
const adminWebAppSource = readFileSync(new URL('../assets/admin-web-app.mjs', import.meta.url), 'utf8');
const participantTemplateSource = readFileSync(new URL('../templates/participant-web-app.php', import.meta.url), 'utf8');
const connectLinkTemplateSource = readFileSync(new URL('../templates/connect-link.php', import.meta.url), 'utf8');

function loadAdminPairingHooks() {
	const hooks = {};
	const makeEl = () => ({
		setAttribute: () => {},
		appendChild: () => {},
		append: () => {},
		replaceChildren: () => {},
		addEventListener: () => {},
		querySelector: () => null,
		querySelectorAll: () => [],
		after: () => {},
		style: {},
		classList: { add: () => {}, remove: () => {}, toggle: () => {} }
	});
	const mount = makeEl();
	const stub = {
		getElementById: (id) => (id === 'clm-overseer-announcer' ? { textContent: '' } : null),
		querySelector: (sel) => (sel === '#clm-overseer-app' ? mount : null),
		querySelectorAll: () => [],
		addEventListener: () => {},
		createElement: () => makeEl(),
		createTextNode: (text) => ({ textContent: String(text) }),
		body: makeEl()
	};
	const sandbox = {
		CLM_OVERSEER: {
			caps: {
				clm_manage_meeting_program: true,
				clm_manage_service_schedule: true,
				clm_manage_public_talks: true
			},
			pairingGrantTestHooks: true,
			restRoot: 'https://example.test/wp-json/clm/v1/',
			mobileRestUrl: 'https://example.test/wp-json/clm-mobile/v1',
			participantWebAppUrl: 'https://example.test/clm/app/',
			nonce: 'test-nonce'
		},
		CLM_OVERSEER_PAIRING_TEST_HOOKS: hooks,
		location: {
			hash: '',
			href: 'https://example.test/wp-admin/admin.php?page=clm-overseer-mobile',
			hostname: 'example.test',
			origin: 'https://example.test',
			protocol: 'https:'
		},
		addEventListener: () => {},
		removeEventListener: () => {},
		setTimeout: () => 0,
		MutationObserver: class { observe() {} },
		getComputedStyle: () => ({ display: 'block', visibility: 'visible' }),
		document: stub,
		URL,
		URLSearchParams,
		Intl,
		Object,
		Array,
		String,
		Number,
		Boolean,
		RegExp,
		Error,
		Map,
		Set,
		Date,
		Math,
		JSON,
		Promise,
		console
	};
	sandbox.window = sandbox;
	sandbox.globalThis = sandbox;
	vm.runInNewContext(adminAppSource, sandbox, { filename: 'admin-app.js' });
	return hooks;
}

test('WordPress admin web-code copy helper matches the shared onboarding contract fixture', () => {
	const hooks = loadAdminPairingHooks();
	assert.equal(hooks.WEB_CODE_HOW_TO, copy.webCodeHowTo);
	assert.equal(hooks.mobileAppConnectionType('admin'), copy.adminModeLabel);
	assert.equal(hooks.mobileAppConnectionType('participant'), copy.participantModeLabel);
	assert.equal(hooks.connectLinkTypeLabel({ clientType: 'web', kind: 'publisher' }), copy.webCodeLabel);
	assert.equal(hooks.connectLinkTypeLabel({ clientType: 'web', kind: 'administrator' }), `${copy.adminModeLabel} ${copy.webCodeLabel}`);

	const groupedPublisherCode = fixture.createdWeb.code.match(/.{4}/g).join('-');
	const publisherShare = hooks.mobilePairingCodeMessage(
		copy.webCodeAddressLabel,
		fixture.createdWeb.appUrl,
		groupedPublisherCode,
		hooks.WEB_CODE_HOW_TO
	);
	assert.equal(publisherShare, fixture.iphoneShareText);
	assert.equal(webCodeShareText(fixture.createdWeb), fixture.iphoneShareText);

	const groupedAdminCode = fixture.combined.createdAdminWeb.code.match(/.{4}/g).join('-');
	const adminShare = hooks.mobilePairingCodeMessage(
		copy.webCodeAddressLabel,
		fixture.combined.createdAdminWeb.appUrl,
		groupedAdminCode,
		hooks.WEB_CODE_HOW_TO
	);
	assert.equal(adminShare, fixture.combined.adminShareText);
	assert.equal(webCodeShareText(fixture.combined.createdAdminWeb), fixture.combined.adminShareText);
});

test('both administrator and participant web-code copy calls in admin-app.js pass WEB_CODE_HOW_TO', () => {
	const webCopyCalls = [...adminAppSource.matchAll(/mobilePairingCodeMessage\(\s*'Web app address',\s*participantWebAppUrl,\s*groupedCode,\s*WEB_CODE_HOW_TO\s*\)/g)];
	assert.equal(webCopyCalls.length, 2, 'Both administrator and participant web-code copy calls must pass WEB_CODE_HOW_TO.');
});

test('Admin Web App and WordPress templates standardize on Connection code', () => {
	assert.ok(adminWebAppSource.includes(`link.clientType === "web" ? "${copy.webCodeLabel}"`));
	assert.ok(adminWebAppSource.includes(`element("p", "clm-help", "${copy.webCodeLabel}")`));
	assert.ok(participantTemplateSource.includes(`esc_html_e( '${copy.webCodeLabel}', 'clm-overseer-suite' )`));
	// An administrator's link can't connect an iPhone or iPad: the page sends them for a code.
	assert.ok(connectLinkTemplateSource.includes('For an iPhone or iPad, ask whoever sent it for a connection code.'));
	assert.ok(!connectLinkTemplateSource.includes('iPhone/iPad code'));
});

test('participant web app uses canonical unpaired prompt and plain-language recovery copy without internal jargon', () => {
	assert.ok(participantWebAppSource.includes(`setMessage("${copy.unpairedPrompt}")`));
	assert.ok(participantWebAppSource.includes(copy.recovery.refreshNotRotated));
	assert.ok(participantWebAppSource.includes(copy.recovery.provisionalDamaged));

	const stripJsComments = (src) => src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
	const participantWebAppCode = stripJsComments(participantWebAppSource);
	const adminAppCode = stripJsComments(adminAppSource);

	for (const forbidden of copy.forbiddenTerms) {
		assert.ok(
			!participantWebAppCode.toLowerCase().includes(forbidden.toLowerCase()),
			`participant-web-app.mjs must not contain forbidden term "${forbidden}"`
		);
		assert.ok(
			!adminAppCode.toLowerCase().includes(forbidden.toLowerCase()),
			`admin-app.js must not contain forbidden term "${forbidden}"`
		);
		assert.ok(
			!participantTemplateSource.toLowerCase().includes(forbidden.toLowerCase()),
			`participant-web-app.php must not contain forbidden term "${forbidden}"`
		);
		assert.ok(
			!connectLinkTemplateSource.toLowerCase().includes(forbidden.toLowerCase()),
			`connect-link.php must not contain forbidden term "${forbidden}"`
		);
	}
});
