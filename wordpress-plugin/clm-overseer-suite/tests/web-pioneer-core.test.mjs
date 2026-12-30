// iPhone/iPad web app core (./core): what GET me, GET reports, the inbox and the approver
// lists carry for Pioneer hours and applications for auxiliary pioneer service (since plugin
// 0.1.240), checked against the shared contracts.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import {
	auxiliaryPioneerAnswerLabel,
	inboxCategoryLabel,
	parseAuxiliaryPioneerApplications,
	parseInbox,
	parseSelfReportsOverview,
	validateAdminProfile,
	validateProfile,
} from '../assets/participant-web-core-v1.mjs';

const fixture = (name) => JSON.parse(readFileSync(resolve(process.cwd(), `contracts/fixtures/${name}`), 'utf8'));
const hours = fixture('mobile-pioneer-hours-v1.json');
const auxiliary = fixture('mobile-auxiliary-pioneer-v1.json');
const selfReports = fixture('mobile-self-reports-v1.json');
const coreSource = readFileSync(resolve(process.cwd(), 'wordpress-plugin/clm-overseer-suite/assets/participant-web-core-v1.mjs'), 'utf8');
const clone = (value) => structuredClone(value);

// The web app's own publisher connection holds exactly these two scopes.
const webProfile = (me) => ({ ...clone(me), scopes: ['session:self', 'assignments:self'] });

describe('GET me flags', () => {
	it('reads pioneerHours only when WordPress sends it as true', () => {
		const eligible = webProfile(hours.meEligible);
		expect(validateProfile(eligible, eligible.deviceId).pioneerHours).toBe(true);
		const other = webProfile(hours.meNotEligible);
		expect('pioneerHours' in hours.meNotEligible).toBe(false);
		expect(validateProfile(other, other.deviceId).pioneerHours).toBe(false);
		for (const value of [false, null, 1, 'true']) {
			expect(validateProfile({ ...other, pioneerHours: value }, other.deviceId).pioneerHours).toBe(false);
		}
	});

	it('reads pioneerHoursAuxiliary as a key of its own, only when true and never together with pioneerHours', () => {
		// Plugin 0.1.269: an approved auxiliary pioneer. Pages from before it read only pioneerHours, which stays absent.
		const auxiliaryMe = webProfile(hours.meAuxiliary);
		expect('pioneerHours' in hours.meAuxiliary).toBe(false);
		const read = validateProfile(auxiliaryMe, auxiliaryMe.deviceId);
		expect(read.pioneerHoursAuxiliary).toBe(true);
		expect(read.pioneerHours).toBe(false);
		const readOnly = webProfile(hours.meAuxiliaryReadOnly);
		expect(validateProfile(readOnly, readOnly.deviceId).pioneerHoursAuxiliary).toBe(true);
		// A regular pioneer and everyone else: false.
		const regular = webProfile(hours.meEligible);
		expect('pioneerHoursAuxiliary' in hours.meEligible).toBe(false);
		expect(validateProfile(regular, regular.deviceId).pioneerHoursAuxiliary).toBe(false);
		const other = webProfile(hours.meNotEligible);
		expect(validateProfile(other, other.deviceId).pioneerHoursAuxiliary).toBe(false);
		for (const value of [false, null, 1, 'true']) {
			expect(validateProfile({ ...other, pioneerHoursAuxiliary: value }, other.deviceId).pioneerHoursAuxiliary).toBe(false);
		}
		// WordPress never sends both; if it did, the regular log wins.
		const both = validateProfile({ ...regular, pioneerHoursAuxiliary: true }, regular.deviceId);
		expect([both.pioneerHours, both.pioneerHoursAuxiliary]).toEqual([true, false]);
		// The administrator connection reads the same key.
		const admin = { ...clone(auxiliary.meApprover), wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false };
		expect(validateAdminProfile(admin, admin.deviceId).pioneerHoursAuxiliary).toBe(false);
		const adminAuxiliary = validateAdminProfile({ ...admin, pioneerHoursAuxiliary: true }, admin.deviceId);
		expect([adminAuxiliary.pioneerHours, adminAuxiliary.pioneerHoursAuxiliary]).toEqual([false, true]);
		const adminBoth = validateAdminProfile({ ...admin, pioneerHours: true, pioneerHoursAuxiliary: true }, admin.deviceId);
		expect([adminBoth.pioneerHours, adminBoth.pioneerHoursAuxiliary]).toEqual([true, false]);
	});

	it('reads the administrator flags, each only when true', () => {
		const approver = { ...clone(auxiliary.meApprover), wpRole: 'clm_secretary', wpRoleLabel: 'Secretary', isAdministrator: false };
		const profile = validateAdminProfile(approver, approver.deviceId);
		expect(profile.canDecideAuxiliaryPioneer).toBe(true);
		expect(profile.pioneerHours).toBe(false);
		const plain = { ...approver };
		delete plain.canDecideAuxiliaryPioneer;
		expect(validateAdminProfile(plain, plain.deviceId).canDecideAuxiliaryPioneer).toBe(false);
		expect(validateAdminProfile({ ...plain, canDecideAuxiliaryPioneer: 'yes' }, plain.deviceId).canDecideAuxiliaryPioneer).toBe(false);
		expect(validateAdminProfile({ ...plain, pioneerHours: true }, plain.deviceId).pioneerHours).toBe(true);
	});

	it('adds no scope for either feature', () => {
		expect(coreSource).not.toMatch(/"[a-z-]*(?:pioneer|auxiliary|hours)[a-z-]*:[a-z:-]+"/);
		const withScope = { ...webProfile(hours.meEligible), scopes: ['session:self', 'assignments:self', 'pioneer-hours:self'] };
		expect(() => validateProfile(withScope, withScope.deviceId)).toThrow();
	});
});

describe('GET reports', () => {
	it('carries auxiliaryApproved for an approved month and false everywhere else', () => {
		const overview = {
			periods: [{ month: 12, year: 2026 }, { month: 1, year: 2027 }],
			people: [{
				participantId: 'p-anele',
				displayName: 'Anele Dube',
				isSelf: true,
				pioneerStatus: 'none',
				isContinuousAuxiliary: false,
				reports: [
					{ month: 12, year: 2026, due: false, dueFrom: '2027-01-01', report: null },
					clone(auxiliary.reportsMonth),
				],
			}],
		};
		const parsed = parseSelfReportsOverview(overview);
		expect(parsed.people[0].reports.map((entry) => entry.auxiliaryApproved)).toEqual([false, true]);
		// An answer without the key (every other month, and a plugin before 0.1.240) reads as not approved.
		const earlier = parseSelfReportsOverview(clone(selfReports.overview));
		expect(earlier.people.length).toBeGreaterThan(0);
		for (const person of earlier.people) {
			for (const entry of person.reports) expect(entry.auxiliaryApproved).toBe(false);
		}
	});
});

describe('inbox', () => {
	it('shows the three auxiliary pioneer kinds', () => {
		const items = [auxiliary.inbox.waiting, auxiliary.inbox.approved, auxiliary.inbox.declined];
		const inbox = parseInbox({ items: clone(items), unreadCount: 3, version: 'a'.repeat(64) });
		expect(inbox.items.map((item) => item.kind)).toEqual([
			'auxiliary_pioneer_application',
			'auxiliary_pioneer_approved',
			'auxiliary_pioneer_declined',
		]);
		for (const item of inbox.items) {
			expect(item.category).toBe('auxiliary_pioneer');
			expect(item.targetTab).toBe('field_service');
			expect(item.month).toBe(1);
			expect(item.year).toBe(2027);
		}
		expect(inboxCategoryLabel('auxiliary_pioneer')).toBe('Auxiliary pioneer');
	});
});

describe('approver lists', () => {
	it('reads the applications waiting and those answered lately', () => {
		const lists = parseAuxiliaryPioneerApplications(auxiliary.applications);
		expect(lists.recentDays).toBe(auxiliary.limits.recentDays);
		expect(lists.open).toEqual(auxiliary.applications.open);
		expect(lists.recent).toEqual(auxiliary.applications.recent);
		expect(lists.application).toBeNull();
		expect(lists.continuousSet).toBeNull();
		expect(lists.continuousPending).toBe(false);
		// Nobody's own: the key is left out, as WordPress leaves it out.
		expect(lists.open.every((entry) => !('own' in entry))).toBe(true);
	});

	it('marks the reading approver\'s own application, only among those waiting and only when true', () => {
		const raw = clone(auxiliary.applications);
		raw.open[1] = clone(auxiliary.applicationsOwnItem);
		// Never on an answered one, and never from anything but true.
		raw.open[0].own = 'yes';
		raw.recent[0].own = true;
		const lists = parseAuxiliaryPioneerApplications(raw);
		expect(lists.open[1]).toEqual(auxiliary.applicationsOwnItem);
		expect(lists.open[1].own).toBe(true);
		expect('own' in lists.open[0]).toBe(false);
		expect('own' in lists.recent[0]).toBe(false);
		const answered = parseAuxiliaryPioneerApplications({ ...clone(auxiliary.declineResponse), application: { ...clone(auxiliary.declineResponse.application), own: true } });
		expect('own' in answered.application).toBe(false);
	});

	it('reads each answer to Approve and Not approved', () => {
		const approved = parseAuxiliaryPioneerApplications(auxiliary.approveResponse);
		expect(approved.application).toEqual(auxiliary.approveResponse.application);
		// A month still to come: nothing is ticked now, and the answer says so on its own.
		expect(approved.continuousPending).toBe(true);
		expect(approved.continuousSet).toBeNull();
		expect(approved.open.map((entry) => entry.id)).toEqual(['app-sipho-jan']);
		const ticked = parseAuxiliaryPioneerApplications(auxiliary.approveResponseContinuousSet);
		expect(ticked.continuousSet).toBe(true);
		expect(ticked.continuousPending).toBe(false);
		const notTicked = parseAuxiliaryPioneerApplications(auxiliary.approveResponseContinuousNotSet);
		expect(notTicked.continuousSet).toBe(false);
		expect(notTicked.continuousPending).toBe(false);
		// Only true counts, as WordPress never sends anything else.
		expect(parseAuxiliaryPioneerApplications({ ...clone(auxiliary.approveResponseOneMonth), continuousPending: 'yes' }).continuousPending).toBe(false);
		const oneMonth = parseAuxiliaryPioneerApplications(auxiliary.approveResponseOneMonth);
		expect(oneMonth.continuousSet).toBeNull();
		expect(oneMonth.continuousPending).toBe(false);
		const declined = parseAuxiliaryPioneerApplications(auxiliary.declineResponse);
		expect(declined.continuousSet).toBeNull();
		expect(declined.continuousPending).toBe(false);
		expect(declined.application.status).toBe('declined');
	});

	it('leaves out one it cannot read, and refuses a list that is not the contract', () => {
		const raw = clone(auxiliary.applications);
		raw.open[0].month = 13;
		raw.recent[0].status = 'withdrawn';
		const lists = parseAuxiliaryPioneerApplications(raw);
		expect(lists.open.map((entry) => entry.id)).toEqual([auxiliary.applications.open[1].id]);
		expect(lists.recent).toEqual([]);
		expect(() => parseAuxiliaryPioneerApplications({ ...auxiliary.applications, contractVersion: 2 })).toThrow();
		expect(() => parseAuxiliaryPioneerApplications({ ...auxiliary.applications, open: null })).toThrow();
		expect(() => parseAuxiliaryPioneerApplications({ ...auxiliary.applications, recentDays: 0 })).toThrow();
		const twice = clone(auxiliary.applications);
		twice.open.push(clone(twice.open[0]));
		expect(() => parseAuxiliaryPioneerApplications(twice)).toThrow();
	});

	it('names an answer in the words both apps use', () => {
		expect(auxiliaryPioneerAnswerLabel('approved')).toBe(auxiliary.wording.statuses.approved);
		expect(auxiliaryPioneerAnswerLabel('declined')).toBe(auxiliary.wording.statuses.declined);
		expect(auxiliaryPioneerAnswerLabel('declined')).toBe(auxiliary.wording.decline);
		expect(auxiliaryPioneerAnswerLabel('open')).toBe('');
	});
});
