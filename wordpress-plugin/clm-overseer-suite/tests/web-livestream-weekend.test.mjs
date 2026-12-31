// @vitest-environment jsdom
// A weekend with a livestream from the branch office instead of a public talk (plugin 0.1.337), in
// the web app: how the core reads its row, what the Overview calls it, and Public talks with its
// dialogs. The fixture is the one the plugin's PHP tests and the Android app use. The cards of the
// Schedule are in participant-web-app.node-test.mjs and admin-web-overview-opens-schedule.node-test.mjs.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
	offlineAssignmentsCopy,
	offlineScheduleCopy,
	overviewOwnPart,
	overviewRowText,
	parseNextPublicTalk,
	parseParticipantSchedule,
	parseTalkLivestream,
	publisherNoticeKindLabel,
} from '../assets/participant-web-core-v1.mjs';
import { normalizeTalk, renderOpsSection } from '../assets/admin-web-ops.mjs';

const read = (name) => JSON.parse(readFileSync(resolve(process.cwd(), `contracts/fixtures/${name}`), 'utf8'));
const contract = read('mobile-livestream-weekend-v1.json');
const participantSchedule = read('mobile-schedule-participant-v1.json');
// What the row says to an app that shows it as a talk, and this one never does.
const LEGACY_WORDS = /Not needed|Special program ·|not published yet|\(draft\)/;

const publishersTalk = (row) => parseParticipantSchedule({ ...participantSchedule, publicTalks: [row] }).publicTalks[0];
const nextTalk = (row) => parseNextPublicTalk({ ...row, hospitality: { canOffer: false, arranged: false, mine: false, groups: [] } });

describe('a livestream in the schedule', () => {
	it('is read from its own object, and nothing of what the row says as a talk is kept', () => {
		for (const row of [contract.planner, contract.publisher]) {
			const talk = publishersTalk(row);
			expect(talk.livestream).toEqual(row.livestream);
			expect(talk.draftRoles).toEqual(['closingPrayer']);
			expect(talk).toMatchObject({ title: 'Special program', speakerName: '', chairmanName: null, watchtowerReaderName: null, hospitality: null });
			expect(JSON.stringify(talk)).not.toMatch(LEGACY_WORDS);

			const next = nextTalk(row);
			expect(next.livestream).toEqual(row.livestream);
			expect(next.hospitality).toBeNull();
			expect(JSON.stringify(next)).not.toMatch(LEGACY_WORDS);

			// Public talks reads it with its own copy of the same rules.
			const listed = normalizeTalk(row);
			expect(listed.livestream).toEqual(row.livestream);
			expect(listed).toMatchObject({ title: 'Special program', speakerName: '', chairmanName: null, watchtowerReaderName: null, rowVersion: 4 });
			expect(JSON.stringify(listed)).not.toMatch(LEGACY_WORDS);
		}
	});

	it('loads whatever the row says as a talk: its title holds the names, and can be longer than a talk\'s', () => {
		const row = { ...contract.publisher, title: 'x'.repeat(900), chairmanName: 'y'.repeat(900), speakerName: 'z'.repeat(900) };
		expect(publishersTalk(row).title).toBe('Special program');
		expect(nextTalk(row).title).toBe('Special program');
		expect(() => publishersTalk({ ...row, livestream: undefined })).toThrow();
	});

	it('is a talk without the object, or with one of the wrong shape, and never an error', () => {
		const { livestream } = contract.publisher;
		for (const wrong of [
			undefined, null, 'Special program', [], {}, { ...livestream, title: null }, { ...livestream, title: ' ' },
			{ ...livestream, title: 'x'.repeat(201) }, { ...livestream, openingPrayerName: 5 }, { ...livestream, closingPrayerParticipantId: { id: 'p-ben' } },
		]) {
			expect(parseTalkLivestream(wrong), JSON.stringify(wrong)).toBeNull();
			const talk = publishersTalk({ ...contract.publisher, livestream: wrong });
			expect(talk.livestream).toBeNull();
			expect(talk.title).toBe(contract.publisher.title);
			expect(nextTalk({ ...contract.publisher, livestream: wrong }).livestream).toBeNull();
		}
		// Whoever is not chosen yet may be left out.
		expect(parseTalkLivestream({ title: ' Special program ' })).toEqual({
			title: 'Special program', openingPrayerParticipantId: null, openingPrayerName: null, closingPrayerParticipantId: null, closingPrayerName: null,
		});
		expect(normalizeTalk({ ...contract.planner, livestream: { ...livestream, title: '' } }).livestream).toBeNull();
	});

	it('is in the copies kept for offline', () => {
		expect(offlineScheduleCopy({ ...participantSchedule, publicTalks: [contract.publisher] }).publicTalks).toEqual([contract.publisher]);
		expect(offlineAssignmentsCopy({ nextPublicTalk: contract.publisher }).nextPublicTalk).toEqual(contract.publisher);
	});
});

describe('a livestream on the Overview', () => {
	const own = { ...contract.ownPart, occurrenceDate: contract.publisher.date, contextLabel: 'Sunday meeting', status: 'active', rescheduled: false, circuitVisit: false, previousDate: null };

	it('says what the person does first, and then which livestream', () => {
		expect(overviewOwnPart(own)).toMatchObject({ id: own.id, title: 'Opening prayer', roleLabel: 'Branch programme: Special program' });
		expect(overviewOwnPart({ ...own, role: 'closing_prayer', roleLabel: 'Closing prayer' })).toMatchObject({ title: 'Closing prayer', roleLabel: 'Branch programme: Special program' });
		expect(overviewOwnPart({ ...own, role: 'chairman', roleLabel: 'Chairman' }).roleLabel).toBe('Public talk: Special program');
	});

	it('is called a livestream in the row of the next talk, without a speaker', () => {
		const entry = { kind: 'talk', key: 'talk:talk-livestream', date: contract.publisher.date, source: nextTalk(contract.publisher), ownParts: [] };
		expect(overviewRowText(entry)).toMatchObject({ title: 'Branch programme', line: 'Special program' });
		expect(overviewRowText({ ...entry, ownParts: [own] })).toMatchObject({ title: 'Branch programme', line: 'Your part, Opening prayer · Special program' });
	});

	it('is what a request about one of its prayers is under', () => {
		for (const target of contract.noticeTargets) expect(publisherNoticeKindLabel('public_talk', target)).toBe('Branch programme');
		expect(publisherNoticeKindLabel('public_talk', 'talk:talk-livestream:chairman')).toBe('Public talk');
		expect(publisherNoticeKindLabel('public_talk')).toBe('Public talk');
		expect(publisherNoticeKindLabel('midweek', 'meeting:one')).toBe('Midweek meeting');
	});
});

describe('Public talks with livestreams', () => {
	const PLANNER = ['schedule:read', 'public-talks:candidates', 'public-talks:swap'];
	const TALK = {
		id: 'talk-9', date: contract.change.create.date, talkNumber: 12, title: 'A Hope for the Future', speakerName: 'Vic Visitor', speakerCongregation: 'Hollybank',
		isLocal: false, speakerParticipantId: null, chairmanParticipantId: 'p-cal', chairmanName: 'Cal Elder', watchtowerReaderParticipantId: null,
		watchtowerReaderName: null, songNumber: 32, status: 'planned', rowVersion: 4, hospitality: { canOffer: false, arranged: false, mine: false, hostName: null },
	};
	const BROTHERS = [{ id: 'p-adam', displayName: 'Adam Example', onSupportRoster: true }, { id: 'p-ben', displayName: 'Ben Sample' }, { id: 'p-dan', displayName: 'Dan Sample' }];
	const people = (prayers) => ({ candidates: [{ id: 'p-sam', displayName: 'Sam Speaker' }], chairmen: [], readers: [], hospitalityHosts: [], ...(prayers ? { prayers } : {}) });

	/** Public talks over a WordPress that answers people() with [prayers]; null is a plugin from before the livestreams. */
	async function open(publicTalks, { prayers = BROTHERS, scopes = PLANNER } = {}) {
		const container = document.createElement('div');
		document.body.appendChild(container);
		const sent = [];
		const asked = [];
		const request = vi.fn(async (method, path, options) => {
			if (method !== 'GET') {
				sent.push({ method, path, body: options.body });
				return { talk: {} };
			}
			asked.push({ path, query: options?.query });
			if (path === '/public-talks/speakers') return people(prayers);
			if (path === '/public-talk-programme') return { outlines: [] };
			return { today: '2027-01-04', from: '2027-01-04', to: '2027-04-20', canManagePublicTalks: true, publicTalks };
		});
		await renderOpsSection('talk-details', container, { scopes, profile: {}, request, helpers: {} });
		return { container, sent, asked };
	}
	const buttonNames = (root) => [...root.querySelectorAll('button')].map((button) => button.textContent);
	const press = (root, label) => [...root.querySelectorAll('button')].find((button) => button.textContent === label).click();
	const dialog = () => document.querySelector('.clm-ops-dialog');
	const loaded = async (asked) => {
		await vi.waitFor(() => expect(asked.some(({ path }) => path === '/public-talks/speakers')).toBe(true));
		await new Promise((done) => setTimeout(done, 0));
	};
	const texts = (root) => [...root.querySelectorAll('p, h3')].map((node) => node.textContent.trim());
	/** Whether a node is on the page: neither it nor what it stands in is hidden. */
	const shown = (node) => node.closest('[hidden]') === null;
	/** The input or select under a label, among the fields that are shown. */
	const field = (label) => [...dialog().querySelectorAll('.clm-ops-field')]
		.find((node) => shown(node) && node.querySelector('.clm-ops-field-label')?.textContent === label)
		?.querySelector('input, select, textarea') ?? null;
	const labels = () => [...dialog().querySelectorAll('.clm-ops-field')].filter(shown).map((node) => node.querySelector('.clm-ops-field-label')?.textContent);
	const optionsOf = (select) => [...select.options].map((option) => option.textContent);
	const choose = (select, value) => {
		select.value = value;
		expect(select.value).toBe(value);
		select.dispatchEvent(new Event('change', { bubbles: true }));
	};

	beforeEach(() => {
		vi.useFakeTimers({ toFake: ['Date'], now: new Date('2027-01-04T10:00:00Z') });
	});
	afterEach(() => {
		vi.useRealTimers();
		document.body.replaceChildren();
	});

	it('lists a livestream with its title and who prays, and nothing of a talk', async () => {
		const { container } = await open([contract.planner, { ...TALK, date: '2027-01-17' }]);
		const card = [...container.querySelectorAll('.clm-ops-card')].find((node) => node.querySelector('h3')?.textContent === 'Special program');
		expect(texts(card)).toEqual(['2027-01-10', 'Special program', 'Branch programme', 'Opening prayer: Adam Example', 'Closing prayer: Ben Sample']);
		expect(buttonNames(card)).toEqual(['Edit branch programme', 'Delete branch programme']);
		expect(container.textContent).toContain('1 upcoming talk and 1 upcoming branch programme');
		expect(container.textContent).not.toMatch(LEGACY_WORDS);
		// A speaker of a livestream is nobody to be a host for.
		expect(texts(container)).toContain('The visiting speaker has no host yet.');
	});

	it('says who is not chosen yet, and has no buttons for somebody who only looks', async () => {
		const { container } = await open([{ ...contract.planner, draftRoles: [], livestream: { ...contract.planner.livestream, closingPrayerParticipantId: null, closingPrayerName: null } }], { scopes: ['schedule:read', 'public-talks:candidates'] });
		expect(texts(container)).toContain('Closing prayer: Not chosen yet');
		expect(container.textContent).toContain('1 upcoming branch programme');
		expect(container.textContent).not.toContain('upcoming talk');
		expect(buttonNames(container).filter((name) => /livestream/.test(name))).toEqual([]);
	});

	it('adds one with exactly what the contract sends, and asks for nothing of a talk', async () => {
		const { container, sent, asked } = await open([]);
		press(container, 'Add talk');
		const date = field('Date');
		choose(date, contract.change.create.date);
		await loaded(asked);
		expect(labels().slice(0, 2)).toEqual(['Date', 'Programme']);
		expect(optionsOf(field('Programme'))).toEqual(['Public talk', 'Branch programme (livestream or recording)']);
		expect(labels()).toContain('Chairman (optional)');

		choose(field('Programme'), 'livestream');
		expect(labels()).toEqual(['Date', 'Programme', 'Title', 'Opening prayer', 'Closing prayer']);
		const notes = [...dialog().querySelectorAll('p')].filter((node) => shown(node) && node.textContent !== '').map((node) => node.textContent);
		expect(notes).toEqual(['Left empty, it is called like the special event of that day.', 'Adam Example — On the support roster this Sunday']);
		expect(field('Title').getAttribute('aria-describedby')).toBe('clm-livestream-title-hint');
		expect(optionsOf(field('Opening prayer'))).toEqual(['Not chosen yet', 'Adam Example', 'Ben Sample', 'Dan Sample']);

		choose(field('Opening prayer'), 'p-adam');
		choose(field('Closing prayer'), 'p-adam');
		press(dialog(), 'Add branch programme');
		press(dialog(), 'Confirm add');
		expect(dialog().textContent).toContain('Choose two different brothers for the opening and the closing prayer.');
		expect(sent).toEqual([]);

		choose(field('Closing prayer'), 'p-ben');
		press(dialog(), 'Add branch programme');
		press(dialog(), 'Confirm add');
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0]).toEqual({ method: 'POST', path: '/public-talks', body: contract.change.create });
		await vi.waitFor(() => expect(dialog()).toBeNull());
	});

	it('goes back to a talk with everything it had', async () => {
		const { container, asked } = await open([]);
		press(container, 'Add talk');
		choose(field('Date'), contract.change.create.date);
		await loaded(asked);
		const before = labels();
		choose(field('Programme'), 'livestream');
		choose(field('Programme'), 'talk');
		expect(labels()).toEqual(before);
		expect(buttonNames(dialog())).toContain('Add talk');
		expect(buttonNames(dialog())).not.toContain('Add branch programme');
	});

	it('offers no livestream while a plugin from before them names nobody who may pray', async () => {
		const { container, asked } = await open([TALK], { prayers: null });
		press(container, 'Add talk');
		choose(field('Date'), contract.change.create.date);
		await loaded(asked);
		expect(labels()).toContain('Chairman (optional)');
		expect(labels()).not.toContain('Programme');
		expect(labels()).not.toContain('Opening prayer');
		press(dialog(), 'Cancel');

		asked.length = 0;
		press(container, 'Edit talk details');
		await loaded(asked);
		expect(labels()).not.toContain('Programme');
		expect(labels()).not.toContain('Opening prayer');
	});

	it('makes a livestream of a talk, after saying what that removes', async () => {
		const { container, sent, asked } = await open([TALK]);
		press(container, 'Edit talk details');
		await loaded(asked);
		expect(asked.find(({ path }) => path === '/public-talks/speakers').query).toEqual({ date: TALK.date, talkId: TALK.id });
		expect(labels()[0]).toBe('Programme');
		const removes = 'Saving removes the speaker, chairman, Watchtower reader and hospitality of this talk. Tell a visiting speaker yourself.';
		expect(dialog().textContent).not.toContain(removes);

		choose(field('Programme'), 'livestream');
		expect(labels()).toEqual(['Programme', 'Title', 'Opening prayer', 'Closing prayer']);
		expect(field('Title').value).toBe('');
		const warning = [...dialog().querySelectorAll('p')].find((node) => node.textContent === removes);
		expect(shown(warning)).toBe(true);
		expect(warning.parentElement.getAttribute('role')).toBe('status');
		const save = [...dialog().querySelectorAll('button')].find((button) => button.textContent === 'Save changes');
		expect(warning.compareDocumentPosition(save) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
		// Cal is the talk's chairman, so WordPress does not list him.

		choose(field('Programme'), 'talk');
		expect(dialog().textContent).not.toContain(removes);
		choose(field('Programme'), 'livestream');
		field('Title').value = ' Special program ';
		choose(field('Opening prayer'), 'p-adam');
		press(dialog(), 'Save changes');
		press(dialog(), 'Confirm');
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0]).toEqual({ method: 'PUT', path: '/public-talks/talk-9/details', body: contract.change.details });
	});

	it('edits one, and keeps the two who pray in the lists that leave them out', async () => {
		const { container, sent, asked } = await open([contract.planner], { prayers: [BROTHERS[2]] });
		press(container, 'Edit branch programme');
		expect(dialog().querySelector('h2, h3').textContent).toBe('Edit branch programme');
		expect(labels()).toEqual(['Title', 'Opening prayer', 'Closing prayer']);
		await loaded(asked);
		expect(field('Title').value).toBe('Special program');
		for (const [label, id] of [['Opening prayer', 'p-adam'], ['Closing prayer', 'p-ben']]) {
			expect(field(label).value).toBe(id);
			expect(optionsOf(field(label))).toEqual(['Not chosen yet', 'Adam Example', 'Ben Sample', 'Dan Sample']);
		}
		expect(dialog().textContent).toContain('To plan a public talk instead, delete this branch programme and add the talk.');
		expect(dialog().textContent).not.toContain('Whoever has a part in this talk');

		field('Title').value = '😀'.repeat(201);
		press(dialog(), 'Save changes');
		press(dialog(), 'Confirm');
		expect(dialog().textContent).toContain('The title can be up to 200 characters.');
		expect(sent).toEqual([]);

		field('Title').value = 'Special program';
		choose(field('Closing prayer'), '');
		press(dialog(), 'Save changes');
		press(dialog(), 'Confirm');
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0]).toEqual({ method: 'PUT', path: '/public-talks/talk-livestream/details', body: contract.change.details });
	});

	it('deletes one only after asking', async () => {
		const { container, sent } = await open([contract.planner]);
		press(container, 'Delete branch programme');
		expect(dialog().querySelector('h2, h3').textContent).toBe('Delete branch programme?');
		expect(dialog().textContent).toContain('“Special program”');
		expect(sent).toEqual([]);
		press(dialog(), 'Delete branch programme');
		await vi.waitFor(() => expect(sent).toHaveLength(1));
		expect(sent[0]).toEqual({ method: 'POST', path: '/public-talks/talk-livestream/delete', body: { expectedVersion: 4 } });
		await vi.waitFor(() => expect(dialog()).toBeNull());
	});
});
