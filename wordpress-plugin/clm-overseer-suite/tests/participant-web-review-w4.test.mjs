// Fixes from the review of the web app parity PRs (#447 to #450) in ./core: the longest names
// WordPress sends, a pioneer's 0 hours in My report, and the family emergency form's rules.
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { describe, expect, it } from "vitest";

import {
	buildSelfEmergencyInfoPayload,
	buildSelfReportPayload,
	parseConnectLinksOverview,
	parseCreatedConnectLink,
	parseFieldServiceMeetingsBundle,
	parsePublisherNotices,
	parsePublisherRequests,
	parseScheduleRevisionHistory,
	parseSelfEmergencyInfo,
	parseSelfReportsOverview,
	parseShepherdingBundle,
	SELF_EMERGENCY_ADDRESS_FIELDS,
	SELF_EMERGENCY_FIELDS,
} from "../assets/participant-web-core-v1.mjs";

function fixture(name) {
	return JSON.parse(readFileSync(resolve(process.cwd(), `contracts/fixtures/${name}`), "utf8"));
}

// A publisher's "first last" at WordPress's 100 characters each, and an account's display
// name at the 250 wp_users.display_name holds: Android takes both.
const personName = `${"F".repeat(100)} ${"L".repeat(100)}`;
const accountName = "A".repeat(250);

function revision(overrides = {}) {
	return {
		id: "revision-1",
		action: "before_assign",
		actorName: "Chris Coordinator",
		createdAt: "2030-01-07 09:00:00",
		assignmentCount: 3,
		restorable: true,
		...overrides,
	};
}

describe("names as long as WordPress sends them", () => {
	it("keeps open and handled notices from a publisher with the longest name, handled by the longest account name", () => {
		const requests = structuredClone(fixture("mobile-publisher-requests-v1.json").requests);
		requests.publisherNotices[0].participantName = personName;
		requests.handledNotices[0].participantName = personName;
		requests.handledNotices[0].handledByName = accountName;

		const parsed = parsePublisherRequests(requests);
		expect(parsed.open.map((notice) => notice.participantName)).toEqual([personName, "Ben Example", "Ben Example"]);
		expect(parsed.handled[0].participantName).toBe(personName);
		expect(parsed.handled[0].handledByName).toBe(accountName);
		// The Schedule's "Notices from publishers" card reads the same open notices.
		expect(parsePublisherNotices(requests.publisherNotices).map((notice) => notice.id)).toEqual(["notice-open-1", "notice-open-2", "notice-open-3"]);
	});

	it("leaves out on its own a handled notice it cannot read, as Android does, and still refuses a duplicate", () => {
		const requests = structuredClone(fixture("mobile-publisher-requests-v1.json").requests);
		requests.handledNotices[0].handledByName = "A".repeat(251);
		const parsed = parsePublisherRequests(requests);
		expect(parsed.handled.map((notice) => notice.id)).toEqual(["notice-handled-2"]);
		expect(parsed.open).toHaveLength(3);

		requests.handledNotices[1].date = "not a date";
		expect(parsePublisherRequests(requests).handled).toEqual([]);

		const duplicated = structuredClone(fixture("mobile-publisher-requests-v1.json").requests);
		duplicated.handledNotices[1] = { ...duplicated.handledNotices[0] };
		expect(() => parsePublisherRequests(duplicated)).toThrow("Duplicate handled notice.");
	});

	it("lists a schedule version saved by an account with the longest display name", () => {
		const history = { stateToken: "b".repeat(64), revisions: [revision({ actorName: accountName })] };
		expect(parseScheduleRevisionHistory(history).revisions[0].actorName).toBe(accountName);
		expect(() => parseScheduleRevisionHistory({ ...history, revisions: [revision({ actorName: `${accountName}A` })] }))
			.toThrow("Invalid schedule version author.");
	});

	it("takes the longest names in Connect, Shepherding, Field service meetings and My report", () => {
		const connect = structuredClone(fixture("mobile-connect-links-v1.json"));
		connect.overview.people[0].displayName = personName;
		connect.overview.links[0].participantName = personName;
		connect.overview.links[0].createdByName = accountName;
		connect.overview.links[0].revokedByName = accountName;
		const links = parseConnectLinksOverview(connect.overview);
		expect(links.people[0].displayName).toBe(personName);
		expect(links.links[0]).toMatchObject({ participantName: personName, createdByName: accountName, revokedByName: accountName });
		expect(parseCreatedConnectLink({ ...connect.created, participantName: personName }).participantName).toBe(personName);

		const shepherding = structuredClone(fixture("mobile-shepherding-v1.json").bundle);
		shepherding.calls[0].householdName = personName;
		shepherding.calls[0].visitors[0].name = personName;
		shepherding.households[0].displayName = personName;
		shepherding.visitors[0].displayName = personName;
		const calls = parseShepherdingBundle(shepherding);
		expect(calls.calls[0].householdName).toBe(personName);
		expect(calls.calls[0].visitors[0].name).toBe(personName);
		expect(calls.households[0].displayName).toBe(personName);
		expect(calls.visitors[0].displayName).toBe(personName);

		const meetings = structuredClone(fixture("mobile-field-service-meetings-v1.json").bundle);
		meetings.arrangements[0].conductorName = personName;
		meetings.arrangements[0].conductorRotation = [
			{ participantId: "participant-long", name: personName },
			{ participantId: "participant-short", name: "Sam Short" },
		];
		meetings.meetings[0].conductorName = personName;
		meetings.candidates[0].displayName = personName;
		const bundle = parseFieldServiceMeetingsBundle(meetings);
		expect(bundle.arrangements[0].conductorName).toBe(personName);
		expect(bundle.arrangements[0].conductorRotation[0].name).toBe(personName);
		expect(bundle.meetings[0].conductorName).toBe(personName);
		expect(bundle.candidates[0].displayName).toBe(personName);

		const reports = structuredClone(fixture("mobile-self-reports-v1.json").overview);
		reports.people[1].displayName = personName;
		expect(parseSelfReportsOverview(reports).people[1].displayName).toBe(personName);
	});
});

describe("My report on an administrator's device", () => {
	const overview = parseSelfReportsOverview(fixture("mobile-self-reports-v1.json").overview);
	const pioneer = overview.people.find((person) => person.pioneerStatus === "regular");
	const november = pioneer.reports.find((entry) => entry.month === 11);

	it("counts a pioneer's 0 hours with the box unticked as not sharing in the ministry, as WordPress and Android do", () => {
		const zero = buildSelfReportPayload(pioneer, november, { sharedInMinistry: false, bibleStudies: "", auxiliaryPioneer: false, hours: "0", remarks: "" });
		expect(zero.error).toBeNull();
		expect(zero.payload).toMatchObject({ sharedInMinistry: false, bibleStudies: 0, hours: 0 });

		const some = buildSelfReportPayload(pioneer, november, { sharedInMinistry: false, bibleStudies: "", auxiliaryPioneer: false, hours: "0.5", remarks: "" });
		expect(some.payload).toMatchObject({ sharedInMinistry: true, hours: 0.5 });

		const ticked = buildSelfReportPayload(pioneer, november, { sharedInMinistry: true, bibleStudies: "", auxiliaryPioneer: false, hours: "0", remarks: "" });
		expect(ticked.payload?.sharedInMinistry).toBe(true);
	});
});

describe("family emergency info", () => {
	const emergency = fixture("mobile-self-emergency-info-v1.json");
	const info = parseSelfEmergencyInfo(emergency.response);
	const address = { line1: "", line2: "", unit: "", suburb: "", city: "", province: "", postalCode: "", country: "" };
	const filled = () => structuredClone({ ...info.payload });

	it("names, in the form's words, a box WordPress requires before a first save is sent", () => {
		const first = parseSelfEmergencyInfo({ ...emergency.response, hasRecord: false, payload: null, updatedAt: null });
		const draft = {
			contactName: "Ruth Moyo",
			contactPhone: "082 555 0000",
			contactEmail: "",
			currentAddress: { ...address },
			emergencyContactName: "",
			emergencyContactRelationship: "",
			emergencyContactPhone: "",
			emergencyContactEmail: "",
			emergencyAddress: { ...address },
			additionalNotes: "",
		};
		const steps = [];
		for (const [fill, value] of [
			[(d, v) => { d.currentAddress.line1 = v; }, "1 Main Road"],
			[(d, v) => { d.currentAddress.city = v; }, "Dalton"],
			[(d, v) => { d.currentAddress.country = v; }, "South Africa"],
			[(d, v) => { d.emergencyContactName = v; }, "Thabo Moyo"],
			[(d, v) => { d.emergencyContactPhone = v; }, "082 111 1111"],
			[(d, v) => { d.emergencyAddress.line1 = v; }, "2 Side Road"],
			[(d, v) => { d.emergencyAddress.city = v; }, "Riverton"],
			[(d, v) => { d.emergencyAddress.country = v; }, "South Africa"],
		]) {
			const built = buildSelfEmergencyInfoPayload(draft, first);
			expect(built.payload).toBeNull();
			steps.push(built.error);
			fill(draft, value);
		}
		expect(steps).toEqual([
			"Enter the street address under Current address.",
			"Enter the city / town under Current address.",
			"Enter the country under Current address.",
			"Enter the emergency contact name.",
			"Enter the emergency contact phone.",
			"Enter the street address under Emergency contact address.",
			"Enter the city / town under Emergency contact address.",
			"Enter the country under Emergency contact address.",
		]);
		const built = buildSelfEmergencyInfoPayload(draft, first);
		expect(built.error).toBeNull();
		expect(built.payload?.expectedUpdatedAt).toBeNull();
		expect(buildSelfEmergencyInfoPayload({ ...draft, contactName: " " }, first).error).toBe("Enter the family contact name.");
	});

	it("refuses what is longer than WordPress keeps, counted as WordPress counts it", () => {
		const longPhone = "+27 82 555 0000 ext. 1234 (after hours only)";
		expect(longPhone.length).toBeGreaterThan(40);
		expect(buildSelfEmergencyInfoPayload({ ...filled(), contactPhone: longPhone }, info).error)
			.toBe("Family contact phone can be up to 40 characters.");
		const postal = filled();
		postal.currentAddress.postalCode = "1".repeat(21);
		expect(buildSelfEmergencyInfoPayload(postal, info).error).toBe("Current address: Postal code can be up to 20 characters.");
		const suburb = filled();
		suburb.emergencyAddress.suburb = "S".repeat(81);
		expect(buildSelfEmergencyInfoPayload(suburb, info).error).toBe("Emergency contact address: Suburb can be up to 80 characters.");
		expect(buildSelfEmergencyInfoPayload({ ...filled(), additionalNotes: "n".repeat(2001) }, info).error)
			.toBe("Additional notes can be up to 2000 characters.");

		// WordPress joins each run of spaces into one, and removes invisible marks, before it counts.
		const spaced = `${"1".repeat(20)}      ${"2".repeat(19)}`;
		expect(buildSelfEmergencyInfoPayload({ ...filled(), contactPhone: spaced }, info).error).toBeNull();
		const marked = `‎${"1".repeat(40)}‏`;
		expect(buildSelfEmergencyInfoPayload({ ...filled(), contactPhone: marked }, info).error).toBeNull();
		expect(buildSelfEmergencyInfoPayload({ ...filled(), contactName: "N".repeat(120) }, info).error).toBeNull();
		expect(buildSelfEmergencyInfoPayload({ ...filled(), contactName: "N".repeat(121) }, info).error)
			.toBe("Family contact name can be up to 120 characters.");
	});

	// The lengths are WordPress 7.0's own: its sanitize_text_field() run over the same text.
	it("counts a \"<\" and a \"%\" with two hex digits as WordPress keeps them", () => {
		const problem = (changes) => buildSelfEmergencyInfoPayload({ ...filled(), ...changes }, info).error;
		// A "<" with no ">" after it is kept as "&lt;" (122 characters here), and an "&" or quote after it escaped too.
		expect(problem({ contactName: `${"A".repeat(117)} <` })).toBe("Family contact name can be up to 120 characters.");
		expect(problem({ contactName: `${"A".repeat(115)} <` })).toBeNull();
		expect(problem({ contactName: `${"N".repeat(100)} <O'Neil & "Jr"` })).toBe("Family contact name can be up to 120 characters.");
		expect(problem({ additionalNotes: `${"n".repeat(1997)}\n<` })).toBe("Additional notes can be up to 2000 characters.");
		expect(problem({ additionalNotes: `${"n".repeat(1995)}\n<` })).toBeNull();
		// A tag, which WordPress strips, is counted as typed: never fewer characters than it keeps.
		expect(problem({ contactPhone: "082 555 0000 <after 5>" })).toBeNull();
		expect(problem({ contactPhone: `${"1".repeat(30)} <b>ext</b>` })).toBe("Family contact phone can be up to 40 characters.");

		// WordPress takes out each "%" with two hex digits, before it counts and checks an email.
		expect(problem({ contactEmail: "%41@example.com" })).toBe("Family contact email is not a valid email address.");
		expect(problem({ contactEmail: "ruth@example%41.com" })).toBeNull();
		expect(problem({ contactName: "%41" })).toBe("Enter the family contact name.");
		expect(problem({ contactPhone: `${"1".repeat(40)}%2F` })).toBeNull();

		// What is sent is what was typed: WordPress does the rest itself.
		const sent = buildSelfEmergencyInfoPayload({ ...filled(), contactName: `${"A".repeat(115)} <` }, info).payload;
		expect(sent?.contactName).toBe(`${"A".repeat(115)} <`);
	});

	it("says which email WordPress's is_email() would refuse", () => {
		for (const email of ["ruth@localhost", "ruth@@example.com", "ruth@example..com", "ruth moyo@example.com", "r@b.c", "@example.com", "ruth@-example.com", "ruth@example.com."]) {
			expect(buildSelfEmergencyInfoPayload({ ...filled(), contactEmail: email }, info).error, email)
				.toBe("Family contact email is not a valid email address.");
		}
		expect(buildSelfEmergencyInfoPayload({ ...filled(), emergencyContactEmail: "thabo@localhost" }, info).error)
			.toBe("Emergency contact email is not a valid email address.");
		for (const email of ["", "ruth.moyo+home@example.co.za", "r@b.co", "o'brien@mail-1.example.org"]) {
			expect(buildSelfEmergencyInfoPayload({ ...filled(), contactEmail: email }, info).error, email).toBeNull();
		}
	});

	it("reads a saved email as long as WordPress keeps", () => {
		const email = `${"r".repeat(240)}@example.com`;
		const parsed = parseSelfEmergencyInfo({ ...emergency.response, payload: { ...emergency.response.payload, contactEmail: email, emergencyContactEmail: email } });
		expect(parsed.payload?.contactEmail).toBe(email);
		expect(parsed.payload?.emergencyContactEmail).toBe(email);
	});

	it("gives both web forms one list of boxes, labels, limits and required boxes", () => {
		expect(SELF_EMERGENCY_ADDRESS_FIELDS.map((rule) => rule.key)).toEqual(["line1", "line2", "unit", "suburb", "city", "province", "postalCode", "country"]);
		expect(SELF_EMERGENCY_ADDRESS_FIELDS.filter((rule) => rule.required).map((rule) => rule.key)).toEqual(["line1", "city", "country"]);
		expect(Object.entries(SELF_EMERGENCY_FIELDS).filter(([, rule]) => rule.required).map(([key]) => key))
			.toEqual(["contactName", "contactPhone", "emergencyContactName", "emergencyContactPhone"]);
	});
});
