// @vitest-environment jsdom
// iPhone/iPad web app (admin mode), Public talks: a device that manages public talks sees
// who offered hospitality to each visiting speaker, or that no one has offered yet, even
// when it isn't linked to a publisher and so can't offer itself. A publisher's device is
// never told who. The fixture is the one the plugin's PHP tests and the Android app use.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
	hospitalityFromLine,
	hospitalityGroupList,
	hospitalityGroupsLine,
	NO_OFFER_AFTER_WITHDRAW_TEXT,
	hospitalitySummary,
	hospitalitySummaryLine,
	normalizeTalk,
	renderOpsSection,
	upcomingWeekends,
} from '../assets/admin-web-ops.mjs';

const fixture = JSON.parse(
	readFileSync(resolve(process.cwd(), 'contracts/fixtures/mobile-public-talk-hospitality-v1.json'), 'utf8'),
);
const groupsFixture = JSON.parse(
	readFileSync(resolve(process.cwd(), 'contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json'), 'utf8'),
);

function talk(id, date, hospitality, extra = {}) {
	return {
		id,
		date,
		talkNumber: 12,
		title: 'A Hope for the Future',
		speakerName: 'Vic Visitor',
		isLocal: false,
		speakerParticipantId: null,
		chairmanParticipantId: null,
		chairmanName: 'Riley Example',
		watchtowerReaderParticipantId: null,
		watchtowerReaderName: 'Jamie Example',
		songNumber: 32,
		status: 'planned',
		rowVersion: 3,
		hospitality,
		...extra,
	};
}

function scheduleFor(view) {
	const states = fixture.views[view].states;
	return {
		today: fixture.today,
		from: fixture.today,
		to: '2030-07-09',
		canManagePublicTalks: fixture.views[view].manager,
		publicTalks: [
			talk('talk-arranged', '2030-04-14', states['talk-arranged']),
			talk('talk-no-offer', '2030-04-21', states['talk-no-offer'], { speakerStays: true, speakerName: 'Sam Visitor' }),
			talk('talk-local', '2030-04-28', states['talk-local'], { isLocal: true, speakerName: 'Lee Local' }),
		],
	};
}

async function mount(view, scopes) {
	const container = document.createElement('div');
	document.body.appendChild(container);
	const request = vi.fn(async () => scheduleFor(view));
	await renderOpsSection('talk-details', container, { scopes, profile: {}, request, helpers: {} });
	return container;
}

const texts = (root) => [...root.querySelectorAll('p, li, h3')].map((node) => node.textContent.trim());

afterEach(() => {
	vi.restoreAllMocks();
	document.body.replaceChildren();
});

describe('Who offered hospitality', () => {
	it('only a manager view says who hosts or that no one has offered', () => {
		for (const [view, expected] of Object.entries(fixture.views)) {
			for (const [id, state] of Object.entries(expected.states)) {
				const normalized = normalizeTalk(talk(id, '2030-04-14', state));
				expect(normalized.hospitality.hostShown, `${view} ${id}`).toBe(expected.manager);
				if (!expected.manager) expect(normalized.hospitality.hostName).toBeNull();
			}
		}
		expect(normalizeTalk(talk('a', '2030-04-14', fixture.views.manager.states['talk-arranged'])).hospitality.hostName).toBe('Ada Host');
	});

	it('sums up the visiting speakers still to come and who hosts each', () => {
		const talks = scheduleFor('manager').publicTalks.map(normalizeTalk);
		const summary = hospitalitySummary(talks);
		expect(summary).toEqual({
			visiting: 2,
			hosted: 1,
			rows: [
				{ date: '2030-04-14', speaker: 'Vic Visitor', host: 'Ada Host', stays: false, groups: [] },
				{ date: '2030-04-21', speaker: 'Sam Visitor', host: null, stays: true, groups: [] },
			],
		});
		expect(hospitalitySummaryLine(summary)).toBe('1 of 2 visiting speakers has a host.');
		expect(hospitalitySummaryLine({ visiting: 3, hosted: 2 })).toBe('2 of 3 visiting speakers have a host.');
		expect(hospitalitySummaryLine({ visiting: 2, hosted: 2 })).toBe('All 2 visiting speakers have a host.');
		expect(hospitalitySummaryLine({ visiting: 1, hosted: 0 })).toBe('The visiting speaker has no host yet.');
		expect(hospitalitySummary(scheduleFor('publisher').publicTalks.map(normalizeTalk))).toBeNull();
	});

	it('marks a talk whose weekend meeting is cancelled, and asks nobody to host its speaker', async () => {
		const answer = scheduleFor('manager');
		for (const entry of answer.publicTalks) entry.weekendCancelled = true;
		expect(hospitalitySummary(answer.publicTalks.map(normalizeTalk))).toBeNull();
		const container = document.createElement('div');
		document.body.appendChild(container);
		await renderOpsSection('talk-details', container, {
			scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap', 'assignments:self'],
			profile: {},
			request: vi.fn(async () => answer),
			helpers: {},
		});
		const shown = texts(container);
		expect(shown.filter((text) => text === 'Weekend meeting cancelled').length).toBe(container.querySelectorAll('h3').length);
		expect(shown).toContain('Move the talk to another date.');
		expect(shown).toContain('Hospitality is arranged: Ada Host.');
		expect(shown).not.toContain('No hospitality offer yet.');
		expect([...container.querySelectorAll('button')].map((button) => button.textContent)).toContain('Edit talk details');
		expect([...container.querySelectorAll('button')].map((button) => button.textContent)).not.toContain('Provide hospitality');
	});

	it('shows a visit weekend and the conductor, and asks to move a talk the visit takes the place of', async () => {
		const answer = scheduleFor('manager');
		const [first] = answer.publicTalks;
		first.displacedByVisit = true;
		answer.weekends = [
			{ date: first.date, circuitVisit: { overseerName: 'Tomas Berg', publicTalkTitle: null, concludingTalkTitle: 'Keep Strong', closingSongNumber: 54, watchtowerMinutes: 30, talkId: null }, conductor: { participantId: null, name: null, regular: true, needed: true, reason: 'Ben Regular is away that day.', version: 'v' } },
		];
		const container = document.createElement('div');
		document.body.appendChild(container);
		await renderOpsSection('talk-details', container, {
			scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request: vi.fn(async () => answer), helpers: {},
		});
		const shown = texts(container);
		for (const text of ['Public talk: Title to be announced \u2014 Tomas Berg', 'Watchtower study: 30 minutes', 'Concluding talk: Keep Strong \u2014 Tomas Berg', 'Closing song: 54',
			'Circuit Overseer visit: move this talk', 'The circuit overseer gives the talk this weekend, so move this talk to another date. Its chairman and reader move with it, so choose them again for the visit weekend. If it is the circuit overseer\u2019s own talk, change its speaker to \u201cCircuit overseer\u201d instead.', 'Conductor needed', 'Ben Regular is away that day. Choose a conductor on the Schedule.']) expect(shown).toContain(text);
		// The host of a speaker who has to move is not thanked for this weekend.
		first.hospitality = { ...first.hospitality, arranged: true, mine: true };
		container.replaceChildren();
		await renderOpsSection('talk-details', container, {
			scopes: ['schedule:read', 'public-talks:candidates', 'assignments:self'], profile: {}, request: vi.fn(async () => answer), helpers: {},
		});
		expect(texts(container)).toContain('You offered to provide hospitality.');
	});

	it('preserves conductorVersion and renders an inline Choose Watchtower conductor button on talk and visit cards when permitted', async () => {
		const visit = { overseerName: 'Tomas Berg', publicTalkTitle: 'Is God Real?', concludingTalkTitle: null, closingSongNumber: null, watchtowerMinutes: 30, talkId: null };
		const answer = scheduleFor('manager');
		const [first] = answer.publicTalks;
		const visitDate = '2030-05-12';
		answer.weekends = [
			{ date: visitDate, circuitVisit: visit, conductor: { participantId: null, name: null, regular: true, needed: true, reason: 'Ben Regular is away that day.', version: 'v-visit' } },
			{ date: first.date, circuitVisit: null, conductor: { participantId: null, name: null, regular: true, needed: true, reason: 'Ben Regular is away.', version: 'v-talk' } },
			{ date: '2030-05-19', circuitVisit: null, conductor: { participantId: 'p-ben', name: 'Ben Regular', regular: true, needed: false, reason: null, version: 'v-assigned' } },
		];
		const normalized = upcomingWeekends(answer, answer.today);
		expect(normalized.map((weekend) => weekend.conductorVersion)).toEqual(['v-visit', 'v-talk', 'v-assigned']);

		const chosen = [];
		const container = document.createElement('div');
		document.body.appendChild(container);
		await renderOpsSection('talk-details', container, {
			scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
			profile: {},
			request: vi.fn(async () => answer),
			chooseConductor: (weekend) => chosen.push(weekend),
			helpers: {},
		});
		const shown = texts(container);
		expect(shown).toContain('Conductor needed');
		expect(shown).toContain('Ben Regular is away that day.');
		expect(shown).toContain('Ben Regular is away.');
		expect(shown.some((text) => text.includes('Choose a conductor on the Schedule.'))).toBe(false);
		const conductorButtons = [...container.querySelectorAll('button')].filter((button) => button.textContent === 'Choose Watchtower conductor');
		expect(conductorButtons).toHaveLength(2);
		expect(conductorButtons.every((button) => button.className === 'clm-ops-primary')).toBe(true);
		conductorButtons[0].click();
		conductorButtons[1].click();
		expect(chosen.map((weekend) => [weekend.date, weekend.conductorVersion])).toEqual([
			[visitDate, 'v-visit'],
			[first.date, 'v-talk'],
		]);

		// Read-only devices and weekends missing conductor version never see the inline picker button.
		const readOnlyContainer = document.createElement('div');
		document.body.appendChild(readOnlyContainer);
		await renderOpsSection('talk-details', readOnlyContainer, {
			scopes: ['schedule:read', 'public-talks:candidates'],
			profile: {},
			request: vi.fn(async () => answer),
			chooseConductor: (weekend) => chosen.push(weekend),
			helpers: {},
		});
		expect([...readOnlyContainer.querySelectorAll('button')].filter((button) => button.textContent === 'Choose Watchtower conductor')).toHaveLength(0);
		expect(texts(readOnlyContainer)).toContain('Conductor needed');
		expect(texts(readOnlyContainer)).toContain('Ben Regular is away that day.');
		expect(texts(readOnlyContainer).some((text) => text.includes('Choose a conductor on the Schedule.'))).toBe(false);

		const noVersionAnswer = {
			...answer,
			weekends: [{ date: first.date, circuitVisit: null, conductor: { participantId: null, name: null, regular: true, needed: true, reason: 'No version.' } }],
		};
		const noVersionContainer = document.createElement('div');
		document.body.appendChild(noVersionContainer);
		await renderOpsSection('talk-details', noVersionContainer, {
			scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
			profile: {},
			request: vi.fn(async () => noVersionAnswer),
			chooseConductor: (weekend) => chosen.push(weekend),
			helpers: {},
		});
		expect([...noVersionContainer.querySelectorAll('button')].filter((button) => button.textContent === 'Choose Watchtower conductor')).toHaveLength(0);
	});

	it('a visit weekend without a talk: only a device that adds talks gets the button, and nobody reads that nothing is planned', async () => {
		const visit = { overseerName: 'Tomas Berg', publicTalkTitle: 'Is God Real?', concludingTalkTitle: null, closingSongNumber: null, watchtowerMinutes: 30, talkId: null };
		const answer = { ...scheduleFor('manager'), publicTalks: [], weekends: [{ date: '2030-04-14', circuitVisit: visit, conductor: null }] };
		const show = async (scopes) => {
			const container = document.createElement('div');
			document.body.appendChild(container);
			await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', ...scopes], profile: {}, request: vi.fn(async () => answer), helpers: {} });
			expect(texts(container)).not.toContain('No upcoming public talks are scheduled.');
			return container;
		};
		const button = (root) => [...root.querySelectorAll('button')].find((node) => node.textContent === 'Choose chairman and reader');
		expect(button(await show([]))).toBeUndefined();
		button(await show(['public-talks:swap'])).click();
		const dialog = document.querySelector('.clm-ops-dialog');
		expect(dialog.querySelectorAll('input, textarea')).toHaveLength(0);
		expect(dialog.querySelectorAll('select')).toHaveLength(2);
		const summary = dialog.querySelector('.clm-ops-visit-summary').textContent;
		expect(summary).toContain('Public talk: Is God Real?');
		expect(summary).toContain('Speaker: Tomas Berg (Circuit overseer)');
		expect(summary).toContain('Watchtower study: 30 minutes');
	});

	it('the focused visit modal displays titles over 200 chars in full, prevents duplicate chairman/reader, and submits safely', async () => {
		const longTitle = 'x'.repeat(201);
		const visit = { overseerName: 'Tomas Berg', publicTalkTitle: longTitle, concludingTalkTitle: null, closingSongNumber: null, watchtowerMinutes: 30, talkId: null };
		const answer = { ...scheduleFor('manager'), publicTalks: [], weekends: [{ date: '2030-04-14', circuitVisit: visit, conductor: { name: 'Ben Regular', needed: false, draft: true } }] };
		const posts = [];
		const request = vi.fn(async (method, path, opts) => {
			if (method === 'POST') {
				posts.push(opts.body);
				return { talk: { id: 'own' } };
			}
			if (path === '/public-talks/speakers') {
				return {
					candidates: [],
					chairmen: [{ id: 'p-cal', displayName: 'Cal Elder' }, { id: 'p-ben', displayName: 'Ben Regular', conductsWatchtower: true }],
					readers: [{ id: 'p-cal', displayName: 'Cal Elder' }, { id: 'p-abe', displayName: 'Abe Elder' }],
				};
			}
			return answer;
		});
		const container = document.createElement('div');
		document.body.appendChild(container);
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request, helpers: {} });
		const press = (root, label) => [...root.querySelectorAll('button')].find((node) => node.textContent === label).click();
		press(container, 'Choose chairman and reader');
		const dialog = document.querySelector('.clm-ops-dialog');
		await vi.waitFor(() => expect(dialog.querySelector('option[value="p-cal"]')).not.toBeNull());
		expect(dialog.querySelector('.clm-ops-visit-summary').textContent).toContain(longTitle);
		expect(dialog.querySelector('option[value="p-ben"]').disabled).toBe(true);
		expect(dialog.querySelector('.clm-ops-visit-summary').textContent).toContain('Conductor: Ben Regular (draft)');
		expect([...dialog.querySelectorAll('.clm-ops-note')].find((note) => note.textContent.startsWith('The conductor cannot')).hidden).toBe(false);
		const [chairmanSelect, readerSelect] = [...dialog.querySelectorAll('select')];
		chairmanSelect.value = 'p-cal';
		readerSelect.value = 'p-cal';
		press(dialog, 'Save');
		press(dialog, 'Confirm save');
		expect(dialog.textContent).toContain('Chairman and Watchtower reader must be different people.');
		expect(posts).toHaveLength(0);

		readerSelect.value = 'p-abe';
		press(dialog, 'Save');
		press(dialog, 'Confirm save');
		await vi.waitFor(() => expect(posts).toHaveLength(1));
		expect(posts[0]).toMatchObject({
			date: '2030-04-14',
			title: '',
			speaker: { name: 'Circuit overseer', congregation: '' },
			chairmanParticipantId: 'p-cal',
			watchtowerReaderParticipantId: 'p-abe',
		});
	});

	it('the circuit overseer\u2019s own talk lacks no title when Special events has it', async () => {
		const answer = scheduleFor('manager');
		answer.publicTalks = [talk('own', '2030-04-14', null, { title: '', speakerName: 'Circuit overseer', hospitality: { canOffer: false, arranged: false, mine: false, hostName: null } })];
		const visit = { overseerName: 'Tomas Berg', publicTalkTitle: 'Is God Real?', concludingTalkTitle: null, closingSongNumber: null, watchtowerMinutes: 30, talkId: 'own' };
		answer.weekends = [{ date: '2030-04-14', circuitVisit: visit, conductor: null }];
		const attention = async () => {
			const container = document.createElement('div');
			await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request: vi.fn(async () => answer), helpers: {} });
			return texts(container).filter((text) => text.startsWith('Needs attention'));
		};
		expect(await attention()).toEqual([]);
		visit.publicTalkTitle = null;
		expect(await attention()).toEqual(['Needs attention: title not set.']);
		// His name comes from Special events too, on the card and among the speakers to host; beside his, a talk to move moves with its people.
		answer.publicTalks.push(talk('other', '2030-04-14', null, { displacedByVisit: true }));
		const container = document.createElement('div');
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request: vi.fn(async () => answer), helpers: {} });
		const shown = texts(container);
		expect(shown.filter((text) => text.startsWith('Speaker: Tomas Berg'))).toHaveLength(1);
		expect(shown.some((text) => text.startsWith('2030-04-14 \u00b7 Tomas Berg'))).toBe(true);
		expect(shown).toContain('The circuit overseer gives the talk this weekend, so move this talk to another date. Its chairman and reader move with it.');
	});

	it('when somebody else planned a talk for the visit meanwhile, the talks are loaded again and it says why', async () => {
		const visit = { overseerName: 'Tomas Berg', publicTalkTitle: null, concludingTalkTitle: null, closingSongNumber: null, watchtowerMinutes: 30, talkId: null };
		const answer = { ...scheduleFor('manager'), publicTalks: [], weekends: [{ date: '2030-04-14', circuitVisit: visit, conductor: null }] };
		const request = vi.fn(async (method, path) => {
			if (method === 'POST') {
				answer.publicTalks = [talk('own', '2030-04-14', null, { speakerName: 'Circuit overseer' })];
				visit.talkId = 'own';
				throw Object.assign(new Error('This date already has a public talk. Edit that talk instead.'), { status: 409, code: 'clm_talk_date_taken' });
			}
			return path === '/public-talks/speakers' ? { candidates: [], chairmen: [], readers: [] } : answer;
		});
		const container = document.createElement('div');
		document.body.appendChild(container);
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request, helpers: {} });
		const press = (root, label) => [...root.querySelectorAll('button')].find((node) => node.textContent === label).click();
		press(container, 'Choose chairman and reader');
		press(document.querySelector('.clm-ops-dialog'), 'Save');
		press(document.querySelector('.clm-ops-dialog'), 'Confirm save');
		await vi.waitFor(() => expect(container.textContent).toContain('This date already has a public talk.'));
		expect(document.querySelector('.clm-ops-dialog')).toBeNull();
		expect(texts(container).filter((text) => text.startsWith('Speaker: Tomas Berg'))).toHaveLength(1);
		expect([...container.querySelectorAll('button')].map((node) => node.textContent)).not.toContain('Choose chairman and reader');
	});

	it("a talk coordinator's device that can't offer still sees who hosts", async () => {
		// No assignments:self: the device isn't linked to a publisher, so it can't offer.
		const root = await mount('manager', ['schedule:read', 'public-talks:candidates', 'public-talks:swap']);
		const shown = texts(root);
		expect(shown).toContain('Hospitality');
		expect(shown).toContain('1 of 2 visiting speakers has a host.');
		expect(shown).toContain('Hospitality is arranged: Ada Host.');
		expect(shown).toContain('No hospitality offer yet.');
		expect(shown.some((text) => text.includes('2030-04-21 · Sam Visitor') && text.includes('No offer yet') && text.includes('stays for hospitality'))).toBe(true);
		expect(shown.some((text) => text.includes('Lee Local') && text.includes('offer'))).toBe(false);
		expect([...root.querySelectorAll('button')].map((button) => button.textContent)).not.toContain('Provide hospitality');
	});

	it('reads which groups may offer, as every device sees them in the shared fixture', () => {
		for (const [view, expected] of Object.entries(groupsFixture.views)) {
			for (const [id, state] of Object.entries(expected.states)) {
				expect(normalizeTalk(talk(id, '2030-04-14', state)).hospitality.groups, `${view} ${id}`).toEqual(state.groups ?? []);
			}
		}
		// The editor's choices, and each talk's stored groups (managers only); none from an older plugin.
		expect(hospitalityGroupList(groupsFixture.editor.hospitalityGroupChoices)).toEqual([{ id: 1, label: 'Group 1' }, { id: 2, label: 'Group 2' }]);
		expect(hospitalityGroupList([{ id: 0, label: 'x' }, { id: 2 }, 'Group 3', { id: 4, label: ' ' }])).toEqual([]);
		expect(normalizeTalk(talk('a', '2030-04-14', null, { hospitalityGroupIds: [2, 3] })).hospitalityGroupIds).toEqual([2, 3]);
		expect(normalizeTalk(talk('a', '2030-04-14', null)).hospitalityGroupIds).toBeNull();
		expect(hospitalityGroupsLine([{ id: 2, label: 'Group 2' }])).toBe('Group 2 is looking after hospitality for this speaker.');
		expect(hospitalityGroupsLine([{ id: 1, label: 'Group 1' }, { id: 2, label: 'Group 2' }, { id: 4, label: 'Group 4' }])).toBe(
			'Group 1, Group 2 and Group 4 are looking after hospitality for this speaker.',
		);
	});

	it('a publisher of another group is told who looks after hospitality; one of the group is asked', async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		const states = (view) => groupsFixture.views[view].states;
		const request = vi.fn(async () => ({
			today: groupsFixture.today,
			from: groupsFixture.today,
			to: '2030-07-09',
			publicTalks: [
				talk('talk-two-groups', '2030-05-05', states('publisherWithoutAGroup')['talk-two-groups']),
				talk('talk-cara', '2030-05-12', states('groupTwoPublisher')['talk-two-groups']),
			],
		}));
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'assignments:self', 'public-talks:candidates'], profile: {}, request, helpers: {} });
		const shown = texts(container);
		expect(shown).toContain('Group 1 and Group 2 are looking after hospitality for this speaker.');
		expect(shown).toContain('Your group is looking after hospitality for this speaker.');
		// Only the talk the device's publisher may offer for has the button.
		expect([...container.querySelectorAll('button')].filter((button) => button.textContent === 'Provide hospitality')).toHaveLength(1);
	});

	it('the talk editor names the groups that may offer, and leaves them alone without choices', async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		const managerState = groupsFixture.views.manager.states['talk-two-groups'];
		const schedule = (choices) => ({
			today: groupsFixture.today,
			from: groupsFixture.today,
			to: '2030-07-09',
			canManagePublicTalks: true,
			...(choices ? { hospitalityGroupChoices: choices } : {}),
			publicTalks: [talk('talk-two-groups', '2030-05-05', managerState, { hospitalityGroupIds: [1, 2, 3], speakerCongregation: 'Hollybank' })],
		});
		const sent = [];
		let choices = groupsFixture.editor.hospitalityGroupChoices;
		const request = vi.fn(async (method, path, options) => {
			if (method === 'GET') return schedule(choices);
			sent.push({ method, path, body: options.body });
			return { talk: {} };
		});
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request, helpers: {} });
		expect(texts(container)).toContain('No hospitality offer yet.');
		expect(texts(container)).toContain('Group 1 and Group 2 are looking after hospitality for this speaker.');

		const edit = [...container.querySelectorAll('button')].find((button) => button.textContent === 'Edit talk details');
		edit.click();
		const field = document.querySelector('.clm-ops-hospitality-groups');
		expect(field.querySelector('legend').textContent).toBe('Hospitality from');
		expect(field.textContent).toContain('Tick none to let anyone offer. An offer already made stays.');
		const boxes = [...field.querySelectorAll('input[type="checkbox"]')];
		// The stored groups that are still choices are ticked (Old Group 3 is no longer one).
		expect(boxes.map((box) => box.checked)).toEqual([true, true]);
		boxes[0].click();
		const save = [...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Save changes');
		save.click();
		[...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Confirm').click();
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0].path).toBe('/public-talks/talk-two-groups/details');
		expect(sent[0].body.hospitalityGroupIds).toEqual([2]);

		// From a plugin without choices the field isn't shown and the key isn't sent.
		document.body.replaceChildren();
		const plain = document.createElement('div');
		document.body.appendChild(plain);
		choices = null;
		await renderOpsSection('talk-details', plain, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request, helpers: {} });
		[...plain.querySelectorAll('button')].find((button) => button.textContent === 'Edit talk details').click();
		expect(document.querySelector('.clm-ops-hospitality-groups')).toBeNull();
		[...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Save changes').click();
		[...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Confirm').click();
		await vi.waitFor(() => expect(sent).toHaveLength(2));
		expect(sent[1].body).not.toHaveProperty('hospitalityGroupIds');
	});

	it('a corrected visiting speaker keeps his host, and the save says so', async () => {
		const open = async (extra) => {
			document.body.replaceChildren();
			const container = document.createElement('div');
			document.body.appendChild(container);
			const sent = [];
			const showMessage = vi.fn();
			const request = vi.fn(async (method, path, options) => {
				if (method === 'GET') {
					return {
						today: '2030-04-01', from: '2030-04-01', to: '2030-07-01', canManagePublicTalks: true,
						publicTalks: [talk('talk-1', '2030-05-05', { canOffer: false, arranged: true, mine: false, hostName: 'Hanna Host' }, { speakerCongregation: 'Hollybank', ...extra })],
					};
				}
				sent.push(options.body);
				return { talk: {} };
			});
			await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request, helpers: { showMessage } });
			[...container.querySelectorAll('button')].find((button) => button.textContent === 'Edit talk details').click();
			const input = (label) => [...document.querySelectorAll('.clm-ops-dialog label')].find((node) => node.textContent === label).querySelector('input');
			const save = async () => {
				[...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Save changes').click();
				[...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Confirm').click();
				await vi.waitFor(() => expect(sent).toHaveLength(1));
				return sent[0];
			};
			return { showMessage, input, save };
		};

		const named = await open({ hospitalityHostId: 'host-1' });
		named.input('Visiting speaker').value = 'Victor Visitor';
		expect(await named.save()).toMatchObject({ speaker: { name: 'Victor Visitor', congregation: 'Hollybank' }, hospitalityHostId: 'host-1' });
		await vi.waitFor(() => expect(named.showMessage).toHaveBeenCalledWith('Public talk saved. Hanna Host still hosts the speaker.', 'success', false, undefined));

		// The same speaker keeps his host without the key, and so does a talk whose host WordPress did not send.
		const same = await open({ hospitalityHostId: 'host-1' });
		expect(await same.save()).not.toHaveProperty('hospitalityHostId');
		const older = await open({});
		older.input('Congregation').value = 'Hollybank North';
		expect(await older.save()).not.toHaveProperty('hospitalityHostId');
	});

	it('the summary says which groups may offer, next to each host or open offer', async () => {
		const states = groupsFixture.views.manager.states;
		const publicTalks = [
			talk('talk-group-two', '2030-04-14', states['talk-group-two']),
			talk('talk-two-groups', '2030-05-05', states['talk-two-groups'], { speakerName: 'Sam Visitor' }),
			talk('talk-any-group', '2030-05-12', states['talk-any-group'], { speakerName: 'Ray Visitor' }),
		];
		const summary = hospitalitySummary(publicTalks.map(normalizeTalk));
		expect(summary.rows.map((row) => [row.host, hospitalityFromLine(row.groups)])).toEqual([
			['Ben Early', 'Hospitality from Group 2'],
			[null, 'Hospitality from Group 1, Group 2'],
			[null, null],
		]);

		const container = document.createElement('div');
		document.body.appendChild(container);
		const request = vi.fn(async () => ({ today: groupsFixture.today, from: groupsFixture.today, to: '2030-07-09', canManagePublicTalks: true, publicTalks }));
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request, helpers: {} });
		const rows = [...container.querySelectorAll('.clm-ops-hospitality-list li')].map((item) => item.textContent);
		expect(rows[0]).toContain('Host: Ben Early · Hospitality from Group 2');
		expect(rows[1]).toContain('No offer yet · Hospitality from Group 1, Group 2');
		expect(rows[2]).not.toContain('Hospitality from');
	});

	it("the talk editor starts with the shared fixture's groups ticked", async () => {
		const managerStates = groupsFixture.views.manager.states;
		const choices = groupsFixture.editor.hospitalityGroupChoices;
		for (const [id, expected] of Object.entries(groupsFixture.editor.talks)) {
			document.body.replaceChildren();
			const container = document.createElement('div');
			document.body.appendChild(container);
			const request = vi.fn(async () => ({
				today: groupsFixture.today,
				from: groupsFixture.today,
				to: '2030-07-09',
				canManagePublicTalks: true,
				hospitalityGroupChoices: choices,
				publicTalks: [talk(id, '2030-05-05', managerStates[id], { hospitalityGroupIds: expected.hospitalityGroupIds, speakerCongregation: 'Hollybank' })],
			}));
			await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request, helpers: {} });
			[...container.querySelectorAll('button')].find((button) => button.textContent === 'Edit talk details').click();
			const boxes = [...document.querySelectorAll('.clm-ops-hospitality-groups input[type="checkbox"]')];
			expect(boxes, id).toHaveLength(choices.length);
			expect(choices.filter((_, index) => boxes[index].checked).map((group) => group.id), id).toEqual(expected.preselected);
		}
	});

	it('a host outside the named groups is told they could not offer again', async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		const states = groupsFixture.views.groupOnePublisher.states;
		const request = vi.fn(async () => ({
			today: groupsFixture.today,
			from: groupsFixture.today,
			to: '2030-07-09',
			publicTalks: [
				// Ben (Group 1) offered before the coordinator named Group 2.
				talk('talk-group-two', '2030-04-14', states['talk-group-two']),
				// A host of a named group could offer again: nothing more is said.
				talk('talk-two-groups', '2030-05-05', { ...states['talk-two-groups'], arranged: true, mine: true }),
			],
		}));
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'assignments:self', 'public-talks:candidates'], profile: {}, request, helpers: {} });
		const shown = texts(container);
		expect(shown).toContain(`Group 2 is looking after hospitality for this speaker. ${NO_OFFER_AFTER_WITHDRAW_TEXT}`);
		expect(shown.filter((text) => text.includes(NO_OFFER_AFTER_WITHDRAW_TEXT))).toHaveLength(1);
		expect([...container.querySelectorAll('button')].filter((button) => button.textContent === 'Withdraw my offer')).toHaveLength(2);
	});

	it('a refused offer shows what is current, then the reason', async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		const cara = groupsFixture.views.groupTwoPublisher.states['talk-two-groups'];
		let loads = 0;
		const request = vi.fn(async (method) => {
			if (method === 'GET') {
				loads += 1;
				// Meanwhile the talk was limited to Group 1, so Cara (Group 2) may no longer offer.
				const state = loads === 1 ? cara : { canOffer: false, arranged: false, mine: false, groups: [{ id: 1, label: 'Group 1' }] };
				return { today: groupsFixture.today, from: groupsFixture.today, to: '2030-07-09', publicTalks: [talk('talk-two-groups', '2030-05-05', state)] };
			}
			throw Object.assign(new Error('Only publishers in Group 1 can offer hospitality for this speaker.'), { status: 403, code: 'clm_hospitality_group_only' });
		});
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'assignments:self', 'public-talks:candidates'], profile: {}, request, helpers: {} });
		expect(texts(container)).toContain('Your group is looking after hospitality for this speaker.');
		const offer = () => [...container.querySelectorAll('button')].find((button) => ['Provide hospitality', 'Confirm offer'].includes(button.textContent));
		offer().click();
		offer().click();
		await vi.waitFor(() => expect(texts(container)).toContain('Group 1 is looking after hospitality for this speaker.'));
		expect(offer()).toBeUndefined();
		expect(texts(container)).not.toContain('Your group is looking after hospitality for this speaker.');
		await vi.waitFor(() => expect(container.textContent).toContain(
			'Only publishers in Group 1 can offer hospitality for this speaker. (status 403, clm_hospitality_group_only)',
		));
		expect(loads).toBe(2);
	});

	it("an edit that doesn't change the groups leaves them as WordPress has them", async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		const sent = [];
		const request = vi.fn(async (method, path, options) => {
			if (method === 'GET') {
				return {
					today: groupsFixture.today,
					from: groupsFixture.today,
					to: '2030-07-09',
					canManagePublicTalks: true,
					hospitalityGroupChoices: groupsFixture.editor.hospitalityGroupChoices,
					// Old Group 3 is retired: the talk still names it, and an untouched save mustn't send it or drop it.
					publicTalks: [talk('talk-two-groups', '2030-05-05', groupsFixture.views.manager.states['talk-two-groups'], { hospitalityGroupIds: [1, 2, 3], speakerCongregation: 'Hollybank' })],
				};
			}
			sent.push(options.body);
			return { talk: {} };
		});
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request, helpers: {} });
		[...container.querySelectorAll('button')].find((button) => button.textContent === 'Edit talk details').click();
		// Unticked and ticked again: no change.
		const boxes = [...document.querySelectorAll('.clm-ops-hospitality-groups input[type="checkbox"]')];
		boxes[0].click();
		boxes[0].click();
		[...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Save changes').click();
		[...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Confirm').click();
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0]).not.toHaveProperty('hospitalityGroupIds');
	});

	it('the talk editor is marked as saving until WordPress answers, so the Inbox leaves it in place', async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		let refuse = () => {};
		const request = vi.fn(async (method) => {
			if (method === 'GET') {
				return {
					today: groupsFixture.today,
					from: groupsFixture.today,
					to: '2030-07-09',
					canManagePublicTalks: true,
					publicTalks: [talk('talk-two-groups', '2030-05-05', groupsFixture.views.manager.states['talk-two-groups'], { speakerCongregation: 'Hollybank' })],
				};
			}
			return new Promise((resolve, reject) => {
				refuse = () => reject(new Error('Someone else changed this talk.'));
			});
		});
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'], profile: {}, request, helpers: {} });
		[...container.querySelectorAll('button')].find((button) => button.textContent === 'Edit talk details').click();
		const overlay = document.querySelector('.clm-ops-dialog-overlay');
		expect(overlay.hasAttribute('data-clm-saving')).toBe(false);
		[...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Save changes').click();
		[...document.querySelectorAll('.clm-ops-dialog button')].find((button) => button.textContent === 'Confirm').click();
		// The window reads the outline catalogue too; only the save counts here.
		await vi.waitFor(() => expect(request.mock.calls.filter(([method]) => method !== 'GET')).toHaveLength(1));
		expect(overlay.hasAttribute('data-clm-saving')).toBe(true);
		refuse();
		await vi.waitFor(() => expect(overlay.textContent).toContain('Someone else changed this talk.'));
		expect(overlay.hasAttribute('data-clm-saving')).toBe(false);
		expect(document.body.contains(overlay)).toBe(true);
	});

	it('a refused offer keeps the reason the talks could not be loaded', async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		let loads = 0;
		const request = vi.fn(async (method) => {
			if (method === 'GET') {
				loads += 1;
				if (loads > 1) throw new Error('The network connection was lost.');
				return { today: groupsFixture.today, from: groupsFixture.today, to: '2030-07-09', publicTalks: [talk('talk-any-group', '2030-04-21', { canOffer: true, arranged: false, mine: false })] };
			}
			throw Object.assign(new Error('Someone has already offered hospitality for this speaker.'), { status: 409, code: 'clm_hospitality_arranged' });
		});
		await renderOpsSection('talk-details', container, { scopes: ['schedule:read', 'assignments:self', 'public-talks:candidates'], profile: {}, request, helpers: {} });
		const offer = () => [...container.querySelectorAll('button')].find((button) => ['Provide hospitality', 'Confirm offer'].includes(button.textContent));
		offer().click();
		offer().click();
		await vi.waitFor(() => expect(texts(container)).toContain('Public talks unavailable. Refresh to try again.'));
		await vi.waitFor(() => expect(loads).toBe(2));
		// Give the refusal's handler its turn: it must not replace the load's own error.
		await new Promise((done) => setTimeout(done, 0));
		expect(container.textContent).toContain('The network connection was lost.');
		expect(container.textContent).not.toContain('Someone has already offered hospitality for this speaker.');
	});

	it("a device WordPress doesn't tell who hosts shows no names and no summary", async () => {
		const root = await mount('publisher', ['schedule:read', 'assignments:self', 'public-talks:candidates']);
		const shown = texts(root);
		expect(shown).not.toContain('Hospitality');
		expect(shown).not.toContain('No hospitality offer yet.');
		expect(shown).toContain('Hospitality is arranged.');
		expect(shown.join(' ')).not.toContain('Ada');
		expect([...root.querySelectorAll('button')].map((button) => button.textContent)).toContain('Provide hospitality');
	});

	it('the talk editor sanitizes numeric inputs, toggles local-to-visiting fields, and uses Don’t save on confirm', async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		const request = vi.fn(async (method) => {
			if (method === 'GET') {
				return {
					today: groupsFixture.today,
					from: groupsFixture.today,
					to: '2030-07-09',
					canManagePublicTalks: true,
					hospitalityGroupChoices: groupsFixture.editor.hospitalityGroupChoices,
					publicTalks: [
						talk('talk-local', '2030-04-28', groupsFixture.views.manager.states['talk-group-two'], {
							isLocal: true,
							speakerName: 'Lee Local',
							hasMedia: true,
							speakerStays: true,
							hospitalityGroupIds: [],
						}),
					],
				};
			}
			return { talk: {} };
		});
		await renderOpsSection('talk-details', container, {
			scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
			profile: {},
			request,
			helpers: {},
		});
		[...container.querySelectorAll('button')].find((button) => button.textContent === 'Edit talk details').click();

		const dialog = document.querySelector('.clm-ops-dialog');
		const fieldByLabel = (labelText) =>
			[...dialog.querySelectorAll('label.clm-ops-field')].find(
				(label) => label.querySelector('.clm-ops-field-label')?.textContent === labelText,
			);

		const numberInput = fieldByLabel('Talk number (optional)').querySelector('input');
		const songInput = fieldByLabel('Song (optional)').querySelector('input');
		const visitingNameWrap = fieldByLabel('Visiting speaker');
		const congregationWrap = fieldByLabel('Congregation');
		const groupsWrap = dialog.querySelector('.clm-ops-hospitality-groups');

		expect(visitingNameWrap).toBeTruthy();
		expect(visitingNameWrap.style.display).toBe('none');
		expect(congregationWrap.style.display).toBe('none');
		expect(groupsWrap.style.display).toBe('none');

		numberInput.value = 'ab12345';
		numberInput.dispatchEvent(new Event('input'));
		expect(numberInput.value).toBe('1234');

		songInput.value = 'x98y765';
		songInput.dispatchEvent(new Event('input'));
		expect(songInput.value).toBe('9876');

		const checkboxByLabel = (labelText) =>
			[...dialog.querySelectorAll('label.clm-ops-check')].find((label) => label.textContent.includes(labelText)).querySelector('input');

		const useVisiting = checkboxByLabel('Use a visiting speaker instead');
		const media = checkboxByLabel('Brings media');
		const stays = checkboxByLabel('Stays for hospitality');
		expect(media.checked).toBe(true);
		expect(stays.checked).toBe(true);

		useVisiting.click();
		expect(visitingNameWrap.style.display).toBe('');
		expect(congregationWrap.style.display).toBe('');
		expect(groupsWrap.style.display).toBe('');
		expect(media.checked).toBe(false);
		expect(stays.checked).toBe(false);

		useVisiting.click();
		expect(visitingNameWrap.style.display).toBe('none');
		expect(media.checked).toBe(true);
		expect(stays.checked).toBe(true);

		const saveButton = [...dialog.querySelectorAll('button')].find((button) => button.textContent === 'Save changes');
		saveButton.click();
		expect([...dialog.querySelectorAll('button')].map((button) => button.textContent)).toContain('Don’t save');
	});

	it('the add talk dialog loads candidates, toggles Visiting speaker name, sanitizes numbers, and posts expected keys', async () => {
		const container = document.createElement('div');
		document.body.appendChild(container);
		const sent = [];
		const request = vi.fn(async (method, path, options) => {
			if (method === 'GET' && path === '/public-talks/speakers') {
				return {
					candidates: [{ id: 'p-1', displayName: 'Ben Local', onSupportRoster: false, workedPreviousWeek: false }],
					chairmen: [{ id: 'p-2', displayName: 'Carl Chair' }],
					readers: [{ id: 'p-3', displayName: 'Dan Reader' }],
				};
			}
			if (method === 'GET') {
				return {
					today: groupsFixture.today,
					from: groupsFixture.today,
					to: '2030-07-09',
					canManagePublicTalks: true,
					hospitalityGroupChoices: groupsFixture.editor.hospitalityGroupChoices,
					publicTalks: [],
				};
			}
			sent.push({ method, path, body: options.body });
			return { talk: {} };
		});
		await renderOpsSection('talk-details', container, {
			scopes: ['schedule:read', 'public-talks:candidates', 'public-talks:swap'],
			profile: {},
			request,
			helpers: {},
		});

		const addButton = [...container.querySelectorAll('button')].find((button) => button.textContent === 'Add talk');
		expect(addButton).toBeTruthy();
		addButton.click();

		await vi.waitFor(() =>
			expect(request).toHaveBeenCalledWith('GET', '/public-talks/speakers', expect.objectContaining({ query: expect.objectContaining({ date: expect.any(String) }) })),
		);

		const dialog = document.querySelector('.clm-ops-dialog');
		const fieldByLabel = (labelText) =>
			[...dialog.querySelectorAll('label.clm-ops-field')].find(
				(label) => label.querySelector('.clm-ops-field-label')?.textContent === labelText,
			);

		const numberInput = fieldByLabel('Talk number (optional)').querySelector('input');
		const titleInput = fieldByLabel('Title (optional)').querySelector('input');
		const songInput = fieldByLabel('Song (optional)').querySelector('input');
		const visitingNameWrap = fieldByLabel('Visiting speaker name');
		const congregationWrap = fieldByLabel('Congregation');
		const localSpeakerWrap = fieldByLabel('Local speaker');
		const groupsWrap = dialog.querySelector('.clm-ops-hospitality-groups');

		expect(visitingNameWrap).toBeTruthy();
		expect(visitingNameWrap.style.display).toBe('none');
		expect(congregationWrap.style.display).toBe('none');
		expect(localSpeakerWrap.style.display).toBe('');
		expect(groupsWrap.style.display).toBe('none');

		numberInput.value = 'no.42';
		numberInput.dispatchEvent(new Event('input'));
		expect(numberInput.value).toBe('42');

		songInput.value = 's105';
		songInput.dispatchEvent(new Event('input'));
		expect(songInput.value).toBe('105');

		titleInput.value = 'Good News';

		const visitingToggle = [...dialog.querySelectorAll('label.clm-ops-check')]
			.find((label) => label.textContent.includes('Visiting speaker'))
			.querySelector('input');
		visitingToggle.click();

		expect(visitingNameWrap.style.display).toBe('');
		expect(congregationWrap.style.display).toBe('');
		expect(localSpeakerWrap.style.display).toBe('none');
		expect(groupsWrap.style.display).toBe('');

		visitingNameWrap.querySelector('input').value = 'Vic Guest';
		congregationWrap.querySelector('input').value = 'Hollybank';
		const groupBoxes = [...groupsWrap.querySelectorAll('input[type="checkbox"]')];
		groupBoxes[1].click();

		[...dialog.querySelectorAll('button')].find((button) => button.textContent === 'Add talk').click();
		[...dialog.querySelectorAll('button')].find((button) => button.textContent === 'Confirm add').click();

		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0].method).toBe('POST');
		expect(sent[0].path).toBe('/public-talks');
		expect(sent[0].body).toEqual({
			date: expect.stringMatching(/^\d{4}-\d{2}-\d{2}$/),
			talkNumber: 42,
			title: 'Good News',
			songNumber: 105,
			speakerParticipantId: null,
			speaker: { name: 'Vic Guest', congregation: 'Hollybank' },
			hasMedia: false,
			speakerStays: false,
			chairmanParticipantId: null,
			watchtowerReaderParticipantId: null,
			hospitalityGroupIds: [2],
		});
	});
});
