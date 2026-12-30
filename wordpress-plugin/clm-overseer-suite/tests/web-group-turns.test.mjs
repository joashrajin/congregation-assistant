// Groups that take turns on a Cart Witnessing meeting: what ./core reads, sends and says, against the contract.
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { describe, expect, it } from "vitest";
import {
	buildFieldServiceArrangementSavePayload,
	buildFieldServiceDateSavePayload,
	FIELD_SERVICE_GROUP_TURNS_WORDING,
	fieldServiceDateGroup,
	fieldServiceFirstGroupTurn,
	fieldServiceGroupTurnsFrom,
	fieldServiceGroupTurnsText,
	fieldServiceMeetingByKey,
	fieldServiceSkipHint,
	fieldServiceTurnRequest,
	fieldServiceTurnState,
	parseFieldServiceMeetingsBundle,
} from "../assets/participant-web-core-v1.mjs";

const contract = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-field-service-meetings-v1.json"), "utf8"));
const { groupTurns: turns } = contract;
const { requests } = turns;
const TIMES = "field-service-meetings/dates";

/** The bundle of someone who looks after every group, with the contract's meeting; [change] edits it first. */
function raw(change = () => {}) {
	const bundle = structuredClone(contract.bundle);
	const arrangement = structuredClone(turns.arrangement);
	Object.assign(bundle, {
		to: turns.bundleQuery.to,
		canManageAllGroups: true,
		groupTurnsSupported: true,
		now: turns.now,
		groups: [1, 2, 3, 4].map((id) => ({ id, name: `Group ${id}` })),
	});
	bundle.arrangements.push(arrangement);
	bundle.meetings.push(...arrangement.groupTurns.dates.filter((date) => turns.meetingsInBundle.includes(date.key)));
	change(bundle, arrangement);
	return bundle;
}

const bundle = parseFieldServiceMeetingsBundle(raw());
const meeting = bundle.arrangements.find((entry) => entry.groupTurns !== null);
const on = (date, change = {}) => {
	const found = meeting.groupTurns.dates.find((entry) => entry.date === date);
	return { ...found, ...change, groupTurn: { ...found.groupTurn, ...change.groupTurn } };
};

/** The form of [arrangement], or a new meeting's, as the page draws it. */
const form = (change = {}) => ({
	groupId: null,
	weekday: 6,
	startTime: "09:00",
	locationLabel: "Main Road shops",
	conductorParticipantId: null,
	zoomUrl: "",
	locationNotes: "",
	takesTurns: false,
	conductorRotation: [],
	rotationStartDate: null,
	type: "cart_witnessing",
	repeat: "weekly",
	monthWeek: 1,
	groupsTakeTurns: true,
	groupTurns: [2, 3, 4, 1],
	groupTurnsStartDate: "2027-01-16",
	...change,
});
const dateForm = (date, change = {}) => ({
	groupId: fieldServiceDateGroup(date),
	startTime: date.startTime,
	locationLabel: date.locationLabel,
	conductorParticipantId: null,
	zoomUrl: "",
	locationNotes: "",
	type: date.type,
	...change,
});

describe("groups that take turns: reading them", () => {
	it("reads the contract's meeting: its groups in order, its thirteen dates and whose turn each is", () => {
		expect(bundle.groupTurnsSupported).toBe(true);
		expect(bundle.now).toBe(turns.now);
		expect(meeting).toMatchObject({ groupId: 0, groupName: turns.groupName });
		expect(meeting.groupTurns.startDate).toBe("2027-01-16");
		expect(meeting.groupTurns.groups).toEqual(turns.arrangement.groupTurns.groups);
		expect(meeting.groupTurns.dates).toHaveLength(turns.dateCounts.weekly);
		expect(meeting.groupTurns.dates[1].groupTurn).toEqual({
			turnGroupId: 3,
			turnGroupName: "Group 3",
			chosen: true,
			skipped: "none",
			movesOn: false,
			specialWeek: false,
			events: [],
		});
		expect(meeting.groupTurns.dates[3].groupTurn).toMatchObject({ skipped: "special_week", specialWeek: true, events: ["Assembly with Branch Representative"] });
		// The six weeks and the thirteen dates are the same dates.
		expect(bundle.meetings.filter((entry) => entry.groupTurn !== null)).toEqual(meeting.groupTurns.dates.slice(0, 6));
		expect(bundle.meetings.find((entry) => entry.arrangementId === "fsm-arr-sat-1").groupTurn).toBeNull();
	});

	it("reads a Group Overseer's bundle, with the names of groups that are not theirs", () => {
		const own = parseFieldServiceMeetingsBundle(raw((entry) => Object.assign(entry, {
			canManageAllGroups: turns.groupOverseer.canManageAllGroups,
			groups: turns.groupOverseer.groups,
		})));
		expect(own.canManageAllGroups).toBe(false);
		expect(own.groups).toEqual([{ id: 1, name: "Group 1" }]);
		expect(own.arrangements[1].groupTurns.dates.map((date) => date.groupName)).toEqual(turns.arrangement.groupTurns.dates.map((date) => date.groupName));
	});

	it("reads a WordPress that says nothing of turns, and one that says null", () => {
		const older = parseFieldServiceMeetingsBundle(contract.bundle);
		expect(older.groupTurnsSupported).toBe(false);
		expect(older.now).toBeNull();
		expect(older.arrangements[0].groupTurns).toBeNull();
		expect(older.meetings.every((entry) => entry.groupTurn === null)).toBe(true);
		const said = structuredClone(contract.bundle);
		said.arrangements[0].groupTurns = null;
		for (const entry of said.meetings) entry.groupTurn = null;
		expect(parseFieldServiceMeetingsBundle(said)).toEqual(older);
	});

	it("takes a time of day it cannot read for one it does not know", () => {
		for (const now of [null, 900, "9 o\u2019clock"]) expect(parseFieldServiceMeetingsBundle(raw((entry) => { entry.now = now; })).now).toBeNull();
	});

	it("reads a list whose groups are all deactivated: no groups and no dates", () => {
		const empty = parseFieldServiceMeetingsBundle(raw((entry, arrangement) => Object.assign(arrangement.groupTurns, { groups: [], dates: [] })));
		expect(empty.arrangements[1].groupTurns).toEqual({ startDate: "2027-01-16", groups: [], dates: [] });
	});

	it.each([
		["turns that are a list", (list) => { list.arrangement.groupTurns = []; }],
		["no first turn", (list) => { delete list.arrangement.groupTurns.startDate; }],
		["a first turn that is no date", (list) => { list.arrangement.groupTurns.startDate = "2027-02-30"; }],
		["no groups", (list) => { delete list.arrangement.groupTurns.groups; }],
		["the whole congregation in the list", (list) => { list.arrangement.groupTurns.groups[0].id = 0; }],
		["a group twice", (list) => { list.arrangement.groupTurns.groups[0].id = 3; }],
		["a group without a name", (list) => { list.arrangement.groupTurns.groups[0].name = " "; }],
		["more than twelve groups", (list) => { list.arrangement.groupTurns.groups = Array.from({ length: 13 }, (_, index) => ({ id: index + 1, name: `Group ${index + 1}` })); }],
		["no dates", (list) => { delete list.arrangement.groupTurns.dates; }],
		["a date without its turn", (list) => { list.date.groupTurn = null; }],
		["a date of another meeting", (list) => { list.date.arrangementId = "fsm-arr-sat-1"; }],
		["a date that is no date", (list) => { list.date.date = "soon"; }],
		["a turn that is a word", (list) => { list.date.groupTurn = "Group 2"; }],
		["a turn without its group", (list) => { delete list.date.groupTurn.turnGroupId; }],
		["a turn of the whole congregation", (list) => { list.date.groupTurn.turnGroupId = 0; }],
		["a turn without its group's name", (list) => { list.date.groupTurn.turnGroupName = ""; }],
		["a skip it does not know", (list) => { list.date.groupTurn.skipped = "rained_out"; }],
		["no events", (list) => { delete list.date.groupTurn.events; }],
		["an event without a name", (list) => { list.date.groupTurn.events = [{ type: "assembly" }]; }],
	])("refuses %s", (name, change) => {
		expect(() => parseFieldServiceMeetingsBundle(raw((entry, arrangement) => change({ arrangement, date: arrangement.groupTurns.dates[0] })))).toThrow(/^Invalid /);
	});

	it("finds a date by its key beyond the six weeks too", () => {
		expect(bundle.meetings.some((entry) => entry.key === "fsm-arr-turns-1|2027-04-10")).toBe(false);
		expect(fieldServiceMeetingByKey(bundle, "fsm-arr-turns-1|2027-04-10")).toMatchObject({ date: "2027-04-10", groupName: "Group 4" });
		expect(fieldServiceMeetingByKey(bundle, "fsm-one-1")).toMatchObject({ repeat: "once" });
		expect(fieldServiceMeetingByKey(bundle, "fsm-arr-turns-1|2027-04-17")).toBeNull();
	});
});

describe("groups that take turns: the words", () => {
	it("are the contract's, word for word", () => {
		const { _comment: comment, ...words } = contract.wording.groupTurns;
		expect(comment).toBeTruthy();
		expect(FIELD_SERVICE_GROUP_TURNS_WORDING).toEqual(words);
	});

	it("name the week or the month, and what is filled in", () => {
		expect(fieldServiceGroupTurnsText("skip")).toBe("Skip this week");
		expect(fieldServiceGroupTurnsText("skip", {}, "monthly")).toBe("Skip this month");
		expect(fieldServiceGroupTurnsText("explanation", {}, "monthly")).toMatch(/^One group each month, in this order\. A month that /);
		expect(fieldServiceGroupTurnsText("skipMoveOn", { group: "Group 2" })).toBe("Group 2 goes next time instead. Every later turn comes one week later.");
		expect(fieldServiceGroupTurnsText("next", { goes: "Group 2" })).toBe("Next: Group 2 on {date}");
	});
});

describe("groups that take turns: a date's buttons and what they send", () => {
	const states = {
		"skipped is special_week": on("2027-02-06"),
		"skipped is cancelled": on("2027-02-20"),
		"detailsChanged and not specialWeek": on("2027-01-23"),
		"detailsChanged and specialWeek": on("2027-01-23", { groupTurn: { specialWeek: true } }),
		"anything else (also a stored date that changes nothing)": on("2027-01-30"),
	};

	it.each(turns.buttons.states)("offers what the contract says when $when", ({ when, buttons, badge }) => {
		expect(Object.keys(states)).toEqual(turns.buttons.states.map((state) => state.when));
		expect(fieldServiceTurnState(states[when])).toEqual({ badge, buttons });
	});

	it("treats a special week that is held anyway, and a stored date that changes nothing, as any other date", () => {
		const held = on("2027-02-06", { overrideId: "fsm-held", rowVersion: 1, status: "scheduled", changed: true, groupTurn: { skipped: "none", movesOn: false } });
		expect(fieldServiceTurnState(held)).toEqual({ badge: null, buttons: ["change", "skip"] });
	});

	it("sends the contract's requests", () => {
		const put = (body) => ({ method: "PUT", path: TIMES, body });
		const open = on("2027-01-30");
		expect(fieldServiceTurnRequest(open, "skip", true)).toEqual(put(requests.skipMovesOn.request));
		expect(fieldServiceTurnRequest(open, "skip", false)).toEqual(put(requests.skipMissesTurn.request));
		expect(fieldServiceTurnRequest(on("2027-01-23"), "skip", true)).toEqual(put(requests.skipStoredDate.request));
		expect(fieldServiceTurnRequest(on("2027-02-06"), "hold")).toEqual(put(requests.hold.request));
		const skipped = on("2027-02-20");
		const remove = { method: "POST", path: requests.undoSkip.path.replace("/clm-mobile/v1/", ""), body: requests.undoSkip.request };
		expect(fieldServiceTurnRequest(skipped, "undoSkip")).toEqual(remove);
		expect(fieldServiceTurnRequest({ ...skipped, detailsChanged: true }, "undoSkip")).toEqual(put(requests.undoSkipKeeping.request));
		expect(fieldServiceTurnRequest(on("2027-02-20", { groupTurn: { specialWeek: true } }), "undoSkip")).toEqual(put(requests.undoSkipKeeping.request));
	});

	it("says whose turn was shown with a skip, a hold and an undo, not who was chosen for the date", () => {
		const chosen = on("2027-01-23");
		expect([chosen.groupId, chosen.groupTurn.turnGroupId]).toEqual([4, 3]);
		for (const change of [{}, { detailsChanged: false }]) {
			for (const [action, movesOn] of [["skip", true], ["skip", false], ["hold"], ["undoSkip"]]) {
				expect(fieldServiceTurnRequest({ ...chosen, ...change }, action, movesOn).body.turnGroupId).toBe(3);
			}
		}
		expect(buildFieldServiceDateSavePayload(dateForm(chosen, { groupId: 2, startTime: "09:30" }), chosen).payload).not.toHaveProperty("turnGroupId");
	});

	it.each(turns.skipHint.cases)("warns in the skip question as the contract does: $name", ({ group, later, hint, on: place }) => {
		const asked = { date: "2027-01-16", groupId: group, groupTurn: { turnGroupId: group } };
		const dates = later.map(({ groupId, ...groupTurn }, index) => ({ date: `2027-02-0${index + 1}`, groupId, groupTurn }));
		// The date itself and the ones before it are listed too, and say nothing of the turns after it.
		const before = { date: "2027-01-09", groupId: 4, groupTurn: { chosen: true, skipped: "none", movesOn: false } };
		const itself = { ...asked, groupTurn: { ...before.groupTurn, ...asked.groupTurn } };
		expect(fieldServiceSkipHint(asked, [before, itself, ...dates])).toEqual(hint === null ? null : { key: hint, next: dates[place] });
	});

	it("changes one date's group: 0 is whoever's turn it is, so the turn's own group can be chosen on purpose", () => {
		const open = on("2027-01-30");
		expect(fieldServiceDateGroup(open)).toBe(0);
		expect(buildFieldServiceDateSavePayload(dateForm(open), open)).toEqual({ error: null, payload: null });
		expect(buildFieldServiceDateSavePayload(dateForm(open, { groupId: 1 }), open)).toEqual({ error: null, payload: requests.chooseGroup.request });
		expect(buildFieldServiceDateSavePayload(dateForm(open, { groupId: open.groupId }), open).payload).toEqual({ arrangementId: open.arrangementId, date: open.date, groupId: 4 });
		const chosen = on("2027-01-23");
		expect(fieldServiceDateGroup(chosen)).toBe(4);
		expect(buildFieldServiceDateSavePayload(dateForm(chosen, { groupId: 0 }), chosen)).toEqual({ error: null, payload: requests.whoeversTurn.request });
		// Another time leaves whoever's turn it is alone.
		expect(buildFieldServiceDateSavePayload(dateForm(open, { startTime: "09:30" }), open).payload).toEqual({ arrangementId: open.arrangementId, date: open.date, startTime: "09:30" });
	});

	it("still refuses the whole congregation on an ordinary Cart Witnessing date and one-off", () => {
		const ordinary = { ...on("2027-01-30"), groupTurn: null };
		for (const original of [ordinary, null]) {
			expect(buildFieldServiceDateSavePayload(dateForm(ordinary, { groupId: 0, date: "2027-01-30" }), original).error).toBe(contract.wording.cartGroupProblem);
		}
	});
});

describe("groups that take turns: saving the repeating meeting", () => {
	const save = (change, original = null) => buildFieldServiceArrangementSavePayload(form(change), original, bundle);

	it("adds one, with the first turn the form shows", () => {
		expect(save({})).toEqual({ error: null, payload: requests.create.request });
		expect(save({ groupTurnsStartDate: null })).toEqual({ error: null, payload: requests.create.request });
		expect(save({ groupId: 2 }).payload.groupId).toBe(0);
		const monthly = save({ repeat: "monthly", monthWeek: 1, groupTurnsStartDate: null }).payload;
		expect(monthly).toMatchObject({ repeat: "monthly", monthWeek: 1, groupTurns: [2, 3, 4, 1], groupTurnsStartDate: "2027-02-06" });
	});

	it("sends the list only when it or its first turn changed, always with the first turn", () => {
		expect(save({}, meeting)).toEqual({ error: null, payload: null });
		expect(save({ startTime: "08:30" }, meeting).payload).toEqual(requests.changeTimeOnly.request);
		expect(save({ groupTurns: [3, 2, 4, 1] }, meeting).payload).toEqual(requests.reorder.request);
		expect(save({ groupTurnsStartDate: "2027-01-23" }, meeting).payload).toEqual({ id: meeting.id, rowVersion: 4, groupTurns: [2, 3, 4, 1], groupTurnsStartDate: "2027-01-23" });
		// Emptied by hand, the stored first turn stays.
		expect(save({ groupTurnsStartDate: null }, meeting).payload).toBeNull();
	});

	it("sends a first turn that was chosen for another pattern, also when it is the stored one", () => {
		const monthly = { ...meeting, repeat: "monthly", monthWeek: 1, groupTurns: { ...meeting.groupTurns, startDate: "2027-02-06" } };
		const stored = { repeat: "monthly", monthWeek: 1, groupTurnsStartDate: "2027-02-06" };
		expect(save(stored, monthly)).toEqual({ error: null, payload: null });
		expect(save({ groupTurnsStartDate: "2027-02-06" }, monthly).payload).toEqual({
			id: meeting.id,
			rowVersion: 4,
			repeat: "weekly",
			monthWeek: null,
			groupTurns: [2, 3, 4, 1],
			groupTurnsStartDate: "2027-02-06",
		});
		expect(save({ ...stored, monthWeek: 5 }, monthly).error).toBe(
			contract.wording.firstTurnProblem.monthly.replace("{position}", "last").replace("{weekday}", "Saturday")
		);
	});

	it("leaves the turns to WordPress on another day, unless the list or the first turn was changed too", () => {
		const monthly = { repeat: "monthly", monthWeek: 3 };
		expect(save({ weekday: 7, groupTurnsStartDate: null }, meeting).payload).toEqual({ id: meeting.id, rowVersion: 4, weekday: 7 });
		expect(save({ ...monthly, groupTurnsStartDate: null }, meeting).payload).toEqual({ id: meeting.id, rowVersion: 4, ...monthly });
		expect(save({ weekday: 7, groupTurnsStartDate: null, groupTurns: [3, 2, 4, 1] }, meeting).payload).toEqual({
			id: meeting.id,
			rowVersion: 4,
			weekday: 7,
			groupTurns: [3, 2, 4, 1],
			groupTurnsStartDate: "2027-01-17",
		});
		expect(save({ weekday: 7, groupTurnsStartDate: "2027-01-24" }, meeting).payload).toMatchObject({ weekday: 7, groupTurns: [2, 3, 4, 1], groupTurnsStartDate: "2027-01-24" });
	});

	it("checks two to twelve different groups and the first turn's day before anything is sent", () => {
		const { listProblem } = contract.wording.groupTurns;
		for (const groupTurns of [[], [2], [2, 3, 2], Array.from({ length: 13 }, (_, index) => index + 1)]) {
			expect(save({ groupTurns })).toEqual({ error: listProblem, payload: null });
			expect(save({ groupTurns }, meeting)).toEqual({ error: listProblem, payload: null });
		}
		expect(save({ groupTurnsStartDate: requests.wrongDay.request.groupTurnsStartDate }).error).toBe(contract.wording.firstTurnProblem.weekly.replace("{weekday}", "Saturday"));
		expect(save({ repeat: "monthly", monthWeek: 5, groupTurnsStartDate: "2027-01-16" }).error).toBe(
			contract.wording.firstTurnProblem.monthly.replace("{position}", "last").replace("{weekday}", "Saturday")
		);
	});

	it("keeps a list a deactivated group left with one group, when only the time is changed", () => {
		const one = { ...meeting, groupTurns: { ...meeting.groupTurns, groups: [{ id: 2, name: "Group 2" }] } };
		expect(save({ groupTurns: [2], startTime: "08:30" }, one)).toEqual({ error: null, payload: requests.changeTimeOnly.request });
		expect(save({ groupTurns: [2], groupTurnsStartDate: "2027-01-23" }, one).error).toBe(contract.wording.groupTurns.listProblem);
	});

	it("starts and ends the turns of a stored meeting, always saying whose meeting it is afterwards", () => {
		expect(save({ groupsTakeTurns: false, groupId: 2 }, meeting).payload).toEqual(requests.turnOff.request);
		expect(save({ groupsTakeTurns: false, groupId: null }, meeting).error).toBe("Choose the group.");
		expect(save({ groupsTakeTurns: false, groupId: 0 }, meeting).error).toBe(contract.wording.cartGroupProblem);
		// The turns were kept in the form while another type was chosen: they end with the type.
		expect(save({ type: "midweek", groupId: 0 }, meeting).payload).toEqual({ id: meeting.id, rowVersion: 4, type: "midweek", groupId: 0 });
		expect(save({ type: "midweek", groupId: null }, meeting).error).toBe("Choose the group.");

		const single = { ...meeting, groupId: 2, groupName: "Group 2", groupTurns: null };
		expect(save({ groupTurnsStartDate: null }, single).payload).toEqual({ id: meeting.id, rowVersion: 4, groupId: 0, groupTurns: [2, 3, 4, 1], groupTurnsStartDate: "2027-01-16" });
		expect(save({ groupsTakeTurns: false, groupId: 2 }, single).payload).toBeNull();
	});

	describe("the first turn while none was chosen", () => {
		const { today, cases } = turns.formFirstTurn;
		/** The contract's case as the page has it: the form, the stored meeting (null for a new one) and its bundle. */
		const given = ({ now, form: shown, stored }) => {
			const parsed = parseFieldServiceMeetingsBundle(raw((entry, arrangement) => {
				Object.assign(entry, { today, from: today, to: "2027-02-26", now });
				if (now === null) delete entry.now;
				if (stored === null) return;
				const { groupTurnsStartDate, todayStarted, ...pattern } = stored;
				Object.assign(arrangement, pattern);
				if (groupTurnsStartDate === null) Object.assign(arrangement, { groupId: 2, groupName: "Group 2", groupTurns: null });
				else arrangement.groupTurns.startDate = groupTurnsStartDate;
				entry.meetings = entry.meetings.filter((date) => date.arrangementId !== arrangement.id || date.date !== today);
				// Another meeting's date says nothing of this one's.
				entry.meetings.push({ ...structuredClone(turns.arrangement.groupTurns.dates[0]), key: "other", arrangementId: "fsm-arr-sat-1", groupTurn: null, started: todayStarted !== true });
				if (todayStarted !== null) entry.meetings.push({ ...structuredClone(turns.arrangement.groupTurns.dates[0]), started: todayStarted });
			}));
			return { draft: { ...shown, monthWeek: shown.monthWeek ?? 1 }, original: stored && parsed.arrangements.find((entry) => entry.id === meeting.id), parsed };
		};

		it.each(cases)("is the contract's, in the form and in what is sent: $name", ({ shows, ...entry }) => {
			const { draft, original, parsed } = given(entry);
			expect(fieldServiceFirstGroupTurn(draft, original, parsed)).toBe(shows);
			// Never before the first day the calendar offers.
			expect(fieldServiceGroupTurnsFrom(draft, original, parsed) <= shows).toBe(true);
			if (draft.startTime === "") return;
			const changed = form({ ...draft, groupTurns: [4, 3, 2, 1], groupTurnsStartDate: null });
			expect(buildFieldServiceArrangementSavePayload(changed, original, parsed).payload).toMatchObject({ groupTurns: [4, 3, 2, 1], groupTurnsStartDate: shows });
			if (!original?.groupTurns) return;
			// An order left as it is stays with WordPress.
			const { payload } = buildFieldServiceArrangementSavePayload(form({ ...draft, groupTurnsStartDate: null }), original, parsed);
			expect(payload ?? {}).not.toHaveProperty("groupTurns");
			expect(payload ?? {}).not.toHaveProperty("groupTurnsStartDate");
		});

		it("counts from tomorrow once today's meeting is over", () => {
			const from = (name) => {
				const { draft, original, parsed } = given(cases.find((entry) => entry.name === name));
				return fieldServiceGroupTurnsFrom(draft, original, parsed);
			};
			expect(from("a new meeting before its time")).toBe(today);
			expect(from("a new meeting that begins this minute")).toBe("2027-01-17");
			expect(from("one group so far, today\u2019s meeting is over")).toBe("2027-01-17");
			expect(from("one group so far, today\u2019s meeting was moved to later today")).toBe(today);
		});

		it("is on another day what WordPress takes itself", () => {
			const other = form({ weekday: requests.otherDay.request.weekday });
			expect(fieldServiceFirstGroupTurn(other, meeting, bundle)).toBe(requests.otherDay.responseStartDate);
			const { stored, responseStartDate } = requests.otherDay.firstTurnAhead;
			const ahead = { ...meeting, groupTurns: { ...meeting.groupTurns, startDate: stored } };
			expect(fieldServiceFirstGroupTurn(other, ahead, bundle)).toBe(responseStartDate);
		});

		it("leaves the turns alone in a form opened once today's meeting has begun", () => {
			const begun = turns.arrangementOnceBegun;
			const parsed = parseFieldServiceMeetingsBundle(raw((entry, arrangement) => {
				Object.assign(entry, { today: begun.today, from: begun.today, now: begun.now });
				Object.assign(arrangement.groupTurns, { startDate: begun.startDate, groups: begun.groups.map((id) => ({ id, name: `Group ${id}` })) });
				for (const date of [...arrangement.groupTurns.dates, ...entry.meetings]) date.started = date.date === begun.firstDate;
			}));
			const original = parsed.arrangements.find((entry) => entry.groupTurns !== null);
			expect(original.groupTurns.dates[0].date).toBe(begun.firstDate);
			const opened = form({ groupTurns: begun.groups, groupTurnsStartDate: begun.startDate });
			expect(buildFieldServiceArrangementSavePayload(opened, original, parsed).payload).toBeNull();
			expect(buildFieldServiceArrangementSavePayload({ ...opened, groupTurns: [4, 3, 1, 2] }, original, parsed).payload).toEqual({
				id: original.id,
				rowVersion: 4,
				groupTurns: [4, 3, 1, 2],
				groupTurnsStartDate: begun.startDate,
			});
		});
	});
});
