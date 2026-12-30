// Node-native check; the filename intentionally avoids Vitest discovery.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const adminSource = readFileSync(new URL('../assets/admin-app.js', import.meta.url), 'utf8');

function brotherOptions() {
	const match = adminSource.match(/\tfunction awayTalkBrotherOptions\(programmeSpeakers, talk\) \{[\s\S]*?\n\t\}\n/);
	assert.ok(match, 'awayTalkBrotherOptions is in admin-app.js');
	return vm.runInNewContext(`(${match[0].trim()})`);
}

const speakers = [
	{ id: '1', name: 'Brother A', active: true, elder: true, ministerialServant: false },
	{ id: '2', name: 'Brother B', active: true, elder: false, ministerialServant: false },
	{ id: '3', name: 'Brother C', active: false, elder: true, ministerialServant: false },
	{ id: '4', name: 'Brother D', active: true, elder: false, ministerialServant: true }
];

test('the away talk Brother list leaves out inactive and unappointed brothers', () => {
	const options = brotherOptions()(speakers, null);
	assert.deepEqual(options.map(([id]) => id), ['1', '4']);
});

test('an edited away talk keeps its brother when he is no longer listed', () => {
	const options = brotherOptions()(speakers, { participantId: '2', speakerName: 'Brother B' });
	assert.deepEqual([...options[0]], ['2', 'Brother B (current)']);
	assert.deepEqual(options.slice(1).map(([id]) => id), ['1', '4']);
});

test('the Brother select starts with an empty choice so required blocks a silent default', () => {
	assert.match(adminSource, /select\('participantId', \[\['', 'Choose a brother'\], \.\.\.speakers\]/);
	assert.match(adminSource, /!talk \|\| participantId !== String\(talk\.participantId\) \? \{ participantId \} : \{\}/);
});
