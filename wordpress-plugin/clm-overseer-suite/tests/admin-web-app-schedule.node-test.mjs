// Node-native contract harness; the filename intentionally avoids Vitest discovery.
// admin-web-app.mjs imports the extensionless "./core" URL that the plugin
// serves, so both modules are copied into a temporary ES-module directory.
import assert from 'node:assert/strict';
import { copyFile, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';

async function loadAdminWebApp(t) {
	const directory = await mkdtemp(join(tmpdir(), 'clm-admin-web-schedule-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	await Promise.all([
		copyFile(new URL('../assets/admin-web-app.mjs', import.meta.url), join(directory, 'admin-web-app.mjs')),
		copyFile(new URL('../assets/participant-web-core-v1.mjs', import.meta.url), join(directory, 'core')),
		writeFile(join(directory, 'package.json'), '{"type":"module"}\n', 'utf8'),
	]);
	return import(pathToFileURL(join(directory, 'admin-web-app.mjs')).href);
}

const scheduleWith = (weekDate) => ({
	contractVersion: 2,
	weeks: [
		{
			id: 'week-1',
			weekDate,
			meetingDate: '2026-11-12',
			bibleReading: 'ISAIAH 1-2',
			parts: [],
			supportAssignments: [],
		},
	],
});

test('the schedule keeps the stored week label the workbook import writes', async (t) => {
	const { parseAdminSchedule } = await loadAdminWebApp(t);
	// Imported labels are "<MONTH> <day>". Every SEPTEMBER label and the
	// two-digit days of NOVEMBER, DECEMBER and FEBRUARY exceed ten characters,
	// which made the whole Schedule tab fail with "Invalid administrator
	// response week date."
	for (const label of ['NOVEMBER 12', 'SEPTEMBER 3', 'DECEMBER 24', 'FEBRUARY 12']) {
		const parsed = parseAdminSchedule(scheduleWith(label));
		assert.equal(parsed.weeks[0].weekDate, label);
		assert.equal(parsed.weeks[0].meetingDate, '2026-11-12');
	}
});

test('a manual week label up to the column size is accepted and a longer one is refused', async (t) => {
	const { parseAdminSchedule } = await loadAdminWebApp(t);
	const manual = 'Monday, January 6-12 (circuit overseer visit week)';
	assert.equal(parseAdminSchedule(scheduleWith(manual)).weeks[0].weekDate, manual);
	assert.equal(parseAdminSchedule(scheduleWith('x'.repeat(100))).weeks[0].weekDate, 'x'.repeat(100));
	assert.throws(() => parseAdminSchedule(scheduleWith('x'.repeat(101))), /Invalid administrator response week date\./);
});

test('a week without a label falls back to its meeting date', async (t) => {
	const { parseAdminSchedule } = await loadAdminWebApp(t);
	assert.equal(parseAdminSchedule(scheduleWith(null)).weeks[0].weekDate, '2026-11-12');
});

test('a visit without the circuit overseer’s name does not refuse the whole schedule', async (t) => {
	const { parseAdminSchedule } = await loadAdminWebApp(t);
	const schedule = scheduleWith('NOVEMBER 12');
	schedule.weeks[0].parts = [{ id: 'service-talk', title: 'Service Talk', circuitVisitRole: 'serviceTalk', externalSpeakerName: '', assignments: [] }];
	assert.equal(parseAdminSchedule(schedule).weeks[0].parts[0].externalSpeakerName, null);
});

test('a schedule whose names and labels carry pasted direction marks loads once the response is cleaned', async (t) => {
	const { parseAdminSchedule } = await loadAdminWebApp(t);
	const { withoutInvisibleMarks } = await import(new URL('../assets/participant-web-core-v1.mjs', import.meta.url).href);
	// Built from code points so no editor can turn an escape into the real,
	// invisible character. WhatsApp and right-to-left keyboards add these.
	const LRM = String.fromCodePoint(0x200e);
	const RLM = String.fromCodePoint(0x200f);
	const schedule = scheduleWith('NOVEMBER 12');
	schedule.weeks[0].bibleReading = `ISAIAH 1-2${LRM}`;
	schedule.weeks[0].supportAssignments = [
		{
			id: 'support-1',
			role: 'rovingMicLeft',
			participantId: 'person-1',
			displayName: `Thandi Mokoena${LRM}`,
			roleLabel: `Roving microphone — left${RLM}`,
			meetingScope: 'both',
		},
	];
	// One such name used to fail the whole Schedule tab for every administrator.
	assert.throws(() => parseAdminSchedule(schedule), /Invalid administrator response/);

	const parsed = parseAdminSchedule(withoutInvisibleMarks(schedule));

	assert.equal(parsed.weeks[0].bibleReading, 'ISAIAH 1-2');
	assert.equal(parsed.weeks[0].supportAssignments[0].displayName, 'Thandi Mokoena');
	assert.equal(parsed.weeks[0].supportAssignments[0].roleLabel, 'Roving microphone — left');
});

// contracts/fixtures/mobile-public-talk-hospitality-v1.json: each device's view of a talk's hospitality.
const hospitalityFixture = JSON.parse(
	await readFile(new URL('../../../contracts/fixtures/mobile-public-talk-hospitality-v1.json', import.meta.url), 'utf8'),
);

const talkWith = (id, hospitality) => ({
	id,
	date: '2030-04-14',
	talkNumber: 12,
	title: 'A Hope for the Future',
	speakerName: 'Vic Visitor',
	isLocal: false,
	speakerParticipantId: null,
	chairmanParticipantId: null,
	chairmanName: null,
	watchtowerReaderParticipantId: null,
	watchtowerReaderName: null,
	songNumber: 32,
	status: 'planned',
	rowVersion: 3,
	hospitality,
});

test('a device that manages talks is told who hosts, or that no one has offered yet; a publisher never', async (t) => {
	const { parseAdminSchedule, talkHospitalityHost } = await loadAdminWebApp(t);
	const views = hospitalityFixture.views;
	assert.deepEqual(talkHospitalityHost(views.manager.states['talk-arranged']), { hostShown: true, hostName: 'Ada Host' });
	assert.deepEqual(talkHospitalityHost(views.manager.states['talk-no-offer']), { hostShown: true, hostName: null });
	for (const view of ['publisher', 'host']) {
		for (const state of Object.values(views[view].states)) {
			assert.deepEqual(talkHospitalityHost(state), { hostShown: false, hostName: null }, view);
		}
	}
	assert.deepEqual(talkHospitalityHost(undefined), { hostShown: false, hostName: null });

	const parsed = parseAdminSchedule({
		contractVersion: 2,
		weeks: [],
		publicTalks: [
			talkWith('talk-arranged', views.manager.states['talk-arranged']),
			talkWith('talk-no-offer', views.manager.states['talk-no-offer']),
			talkWith('talk-publisher', views.publisher.states['talk-arranged']),
		],
	});
	assert.deepEqual(
		parsed.publicTalks.map((talk) => [talk.id, talk.hostShown, talk.hostName]),
		[['talk-arranged', true, 'Ada Host'], ['talk-no-offer', true, null], ['talk-publisher', false, null]],
	);
	// A name with control characters is refused, as every other name in the schedule is.
	assert.throws(() => talkHospitalityHost({ arranged: true, hostName: 'Ada\u0000Host' }));
});

test('a manager is told which groups may offer when no one has yet; a malformed list is refused', async (t) => {
	const { parseAdminSchedule, talkHospitalityGroups, talkHospitalityLine } = await loadAdminWebApp(t);
	const groupsFixture = JSON.parse(await readFile(new URL('../../../contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json', import.meta.url), 'utf8'));
	const manager = groupsFixture.views.manager.states;
	for (const [view, { states }] of Object.entries(groupsFixture.views)) {
		for (const [id, state] of Object.entries(states)) {
			assert.deepEqual(talkHospitalityGroups(state), state.groups ?? [], `${view} ${id}`);
		}
	}
	const parsed = parseAdminSchedule({
		contractVersion: 2,
		today: groupsFixture.today,
		weeks: [],
		publicTalks: [
			{ ...talkWith('talk-two-groups', manager['talk-two-groups']), date: '2030-05-05' },
			{ ...talkWith('talk-group-two', manager['talk-group-two']), date: '2030-04-14' },
			{ ...talkWith('talk-any-group', manager['talk-any-group']), date: '2030-04-21' },
		],
	});
	assert.deepEqual(
		parsed.publicTalks.map((talk) => talkHospitalityLine(talk, parsed.today)),
		[
			'No hospitality offer yet. Group 1 and Group 2 are looking after hospitality for this speaker.',
			'Hospitality is arranged: Ben Early.',
			'No hospitality offer yet.',
		],
	);
	assert.throws(() => talkHospitalityGroups({ groups: [{ id: 0, label: 'Group 0' }] }));
	assert.throws(() => talkHospitalityGroups({ groups: 'Group 2' }));
	assert.throws(() => talkHospitalityGroups({ groups: [{ id: 2, label: 'Bad\u0007' }] }));
});

test('a group label is up to 120 characters as WordPress counts them, and reads as the core says it', async (t) => {
	const { talkHospitalityGroups, hospitalityGroupsText } = await loadAdminWebApp(t);
	// An emoji is one character in WordPress (mb_strlen), but two UTF-16 units here.
	const longest = `${'a'.repeat(119)}😀`;
	assert.deepEqual(talkHospitalityGroups({ groups: [{ id: 2, label: longest }] }), [{ id: 2, label: longest }]);
	const emoji = `Group ${'😀'.repeat(114)}`;
	assert.deepEqual(talkHospitalityGroups({ groups: [{ id: 3, label: emoji }] }), [{ id: 3, label: emoji }]);
	assert.throws(() => talkHospitalityGroups({ groups: [{ id: 2, label: `${'a'.repeat(120)}😀` }] }));
	assert.throws(() => talkHospitalityGroups({ groups: [{ id: 2, label: '' }] }));

	// The shell imports hospitalityGroupsText directly from ./core (exported since 0.1.202)
	// and re-exports it so callers see the exact same sentence as core.
	const core = await import(new URL('../assets/participant-web-core-v1.mjs', import.meta.url).href);
	for (const groups of [
		[{ id: 2, label: 'Group 2' }],
		[{ id: 1, label: 'Group 1' }, { id: 2, label: 'Group 2' }],
		[{ id: 1, label: 'North' }, { id: 2, label: 'South' }, { id: 3, label: 'Hillside' }],
	]) {
		assert.equal(hospitalityGroupsText(groups), core.hospitalityGroupsText(groups));
	}
	const shell = await readFile(new URL('../assets/admin-web-app.mjs', import.meta.url), 'utf8');
	const coreImports = shell.match(/import \{([^}]*)\} from "\.\/core";/)[1];
	assert.match(coreImports, /\bhospitalityGroupsText\b/);
});

test('a schedule talk says no one has offered only while it is still to come', async (t) => {
	const { parseAdminSchedule, talkHospitalityLine } = await loadAdminWebApp(t);
	const views = hospitalityFixture.views;
	const parsed = parseAdminSchedule({
		contractVersion: 2,
		today: '2030-04-17',
		weeks: [],
		publicTalks: [
			{ ...talkWith('past-no-offer', views.manager.states['talk-no-offer']), date: '2030-04-14' },
			{ ...talkWith('today-no-offer', views.manager.states['talk-no-offer']), date: '2030-04-17' },
			{ ...talkWith('past-hosted', views.manager.states['talk-arranged']), date: '2030-04-14' },
			{ ...talkWith('local', views.manager.states['talk-local']), isLocal: true, date: '2030-04-21' },
			{ ...talkWith('publisher', views.publisher.states['talk-no-offer']), date: '2030-04-21' },
		],
	});
	assert.equal(parsed.today, '2030-04-17');
	assert.deepEqual(
		parsed.publicTalks.map((talk) => [talk.id, talkHospitalityLine(talk, parsed.today)]),
		[
			['past-no-offer', null],
			['today-no-offer', 'No hospitality offer yet.'],
			['past-hosted', 'Hospitality is arranged: Ada Host.'],
			['local', null],
			['publisher', null],
		],
	);
	// Without the congregation's date the line still shows, as Android does.
	assert.equal(talkHospitalityLine(parsed.publicTalks[0], null), 'No hospitality offer yet.');
});

test('a support role serves at the meeting its scope names, or at both', async (t) => {
	const { supportRoleMeetings } = await loadAdminWebApp(t);
	assert.deepEqual(supportRoleMeetings('midweek'), ['midweek']);
	assert.deepEqual(supportRoleMeetings('weekend'), ['weekend']);
	assert.deepEqual(supportRoleMeetings('both'), ['midweek', 'weekend']);
	// WordPress treats a scope it doesn't know as both meetings, as the app does.
	assert.deepEqual(supportRoleMeetings(''), ['midweek', 'weekend']);
	assert.deepEqual(supportRoleMeetings('special'), ['midweek', 'weekend']);
});

test('a week\'s support follows the support roster\'s own rules, and nothing changes without them', async (t) => {
	const { parseAdminSchedule, parseSupportPolicy } = await loadAdminWebApp(t);
	const closed = { canEdit: false, canClear: false, actionReasonCode: null, actionReason: null };
	// The server's own words: the schedule month is archived, the support month is open.
	const open = scheduleWith('JANUARY 7-13');
	Object.assign(open.weeks[0], {
		archived: true,
		readOnly: true,
		canEdit: false,
		canClear: false,
		supportPolicy: { canEdit: true, canClear: true, actionReasonCode: null, actionReason: null },
	});
	assert.deepEqual({ ...parseAdminSchedule(open).weeks[0].supportPolicy }, { canEdit: true, canClear: true, actionReasonCode: null, actionReason: null });
	assert.deepEqual({ ...parseSupportPolicy({
		canEdit: true,
		supportPolicy: {
			canEdit: false,
			canClear: false,
			actionReasonCode: 'support_month_archived',
			actionReason: 'The support roster for this month is archived, so nobody can change it. To open it again, go to Support Roster in WordPress, choose View archived months, then Restore month.',
		},
	}) }, {
		canEdit: false,
		canClear: false,
		actionReasonCode: 'support_month_archived',
		actionReason: 'The support roster for this month is archived, so nobody can change it. To open it again, go to Support Roster in WordPress, choose View archived months, then Restore month.',
	});
	// A cancelled week can still be cleared.
	assert.deepEqual(
		{ ...parseSupportPolicy({ cancelled: true, supportPolicy: { canEdit: false, canClear: true } }) },
		{ canEdit: false, canClear: true, actionReasonCode: null, actionReason: null }
	);
	// The plugin that serves this page always sends one. Without it, whatever the meeting week
	// says, or with a right that isn't a real boolean or isn't stated, nothing can be changed.
	for (const supportPolicy of [undefined, null, { canEdit: 'true', canClear: true }, { canEdit: true }, 'open', [true, true]]) {
		assert.deepEqual({ ...parseSupportPolicy({ canEdit: true, supportPolicy }) }, closed, JSON.stringify(supportPolicy));
	}
	// Each held role says whether it can still take a new name; a role WordPress disabled can only be cleared.
	const roles = scheduleWith('JANUARY 7-13');
	roles.weeks[0].supportAssignments = [
		{ id: 'support-open', role: 'sound', roleLabel: 'Sound', meetingScope: 'both', participantId: 'participant-1', displayName: 'Sam Sound' },
		{ id: 'support-off', role: 'stage', roleLabel: 'Stage (disabled)', meetingScope: 'both', roleEnabled: false, participantId: 'participant-2', displayName: 'Sipho Stage' },
	];
	assert.deepEqual(parseAdminSchedule(roles).weeks[0].supportAssignments.map((row) => row.roleEnabled), [true, false]);
});

test('configured support roles are kept, and only an enabled role nobody holds is a placeholder', async (t) => {
	const { parseAdminSchedule, parseSupportRoles, supportTeamSlots } = await loadAdminWebApp(t);
	const schedule = scheduleWith('JANUARY 7-13');
	assert.deepEqual(parseAdminSchedule(schedule).supportRoles, {});
	assert.throws(() => parseSupportRoles([]), /Invalid support roles/);
	assert.throws(() => parseSupportRoles({ 'Sound operator': { label: 'Sound', enabled: true } }), /Invalid support role/);

	schedule.supportRoles = {
		hallAttendant: { label: 'Welcome attendant', enabled: true, meetingScope: 'both' },
		sound: { label: 'Sound', enabled: true, meetingScope: 'midweek' },
		platform: { label: 'Platform', enabled: false, meetingScope: 'weekend' },
		parking: { label: '', enabled: true },
	};
	schedule.weeks[0].supportAssignments = [
		{ id: 'support-1', role: 'hallAttendant', roleLabel: 'Welcome attendant', meetingScope: 'both', participantId: 'participant-1', displayName: 'Jordan Example' },
	];
	const parsed = parseAdminSchedule(schedule);
	assert.equal(parsed.supportRoles.parking.label, 'Support assignment');
	assert.equal(parsed.supportRoles.parking.meetingScope, 'both');
	assert.equal(parsed.supportRoles.platform.enabled, false);

	const week = parsed.weeks[0];
	assert.deepEqual(
		supportTeamSlots(week, parsed.supportRoles, true).map((row) => [row.role, row.displayName, row.id]),
		[
			['hallAttendant', 'Jordan Example', 'support-1'],
			['sound', 'Unassigned', ''],
			['parking', 'Unassigned', ''],
		]
	);
	// A device that is not filling roles, or a week that takes nobody new, lists only holders.
	assert.equal(supportTeamSlots(week, parsed.supportRoles, false).length, 1);
});
