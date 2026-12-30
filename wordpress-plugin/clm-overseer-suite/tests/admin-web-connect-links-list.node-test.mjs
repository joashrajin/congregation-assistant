// Node-native contract test; the filename avoids Vitest discovery.
//
// Since plugin 0.1.230 GET /clm-mobile/v1/connect-links (and the answer to a
// revoke) also lists the iPhone/iPad codes made on the Coordinator's or
// Secretary's phone: each row carries clientType, and the list carries
// webCodes (contracts/fixtures/mobile-connect-links-v1.json,
// overviewSince0_1_230). The iPhone/iPad administrator web app reads that list
// with the web app core's parseConnectLinksOverview, and a new link with
// parseCreatedConnectLink, whose answer is unchanged. If either stops reading
// them, its Connect section fails against plugin 0.1.230.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { parseConnectLinksOverview, parseCreatedConnectLink } from '../assets/participant-web-core-v1.mjs';

const fixture = JSON.parse(readFileSync(new URL('../../../contracts/fixtures/mobile-connect-links-v1.json', import.meta.url), 'utf8'));

test('the administrator web app reads plugin 0.1.230\'s connect-links list, with its iPhone/iPad code', () => {
	const sent = fixture.overviewSince0_1_230;
	assert.equal(sent.webCodes, true);
	assert.ok(sent.links.every((link) => typeof link.clientType === 'string'), 'The fixture is the list with clientType on every row.');

	const overview = parseConnectLinksOverview(sent);
	assert.equal(overview.people.length, 2);
	assert.deepEqual(overview.people.map((person) => person.id), ['participant-1', 'participant-2']);
	assert.equal(overview.links.length, 5);
	assert.deepEqual(overview.links.map((link) => link.id), sent.links.map((link) => link.id));
	assert.deepEqual(overview.links.map((link) => link.status), ['waiting', 'waiting', 'used', 'revoked', 'expired']);
	// The iPhone/iPad code is read as any other row: who it is for, who made it and until when.
	const code = overview.links[sent.links.findIndex((link) => link.clientType === 'web')];
	assert.equal(code.id, 'code-waiting');
	assert.equal(code.participantId, 'participant-2');
	assert.equal(code.participantName, 'Alex Mokoena');
	assert.equal(code.createdByName, 'Sam Secretary');
	assert.equal(code.expiresAt, '2030-01-02 11:00:00');
});

test('the administrator web app still reads a created connect link, whose answer kept its four keys', () => {
	assert.deepEqual(Object.keys(fixture.created), ['id', 'url', 'expiresAt', 'participantName']);
	const created = parseCreatedConnectLink(fixture.created);
	assert.equal(created.id, fixture.created.id);
	assert.equal(created.url, fixture.created.url);
	assert.equal(created.expiresAt, fixture.created.expiresAt);
	assert.equal(created.participantName, 'Jordan Ellis');
});
